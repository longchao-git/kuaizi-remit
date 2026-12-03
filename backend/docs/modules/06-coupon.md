# 优惠券

## 1. 职责

- 员工发放优惠券：定向发放、兑换码、首页弹窗投放。
- 会员领取、查看、在报价中使用。
- 下单时占用，付款或退款时核销或释放。
- 维护券模板，减少重复配置。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/Remittance/RemittanceCouponService` | 发放、领取、撤销、格式化 |
| `Repository/Remittance/RemittanceCouponRepository` | 券读写、占用、核销、会员行锁 |
| `Repository/Remittance/RemittanceCouponTemplateRepository` | 模板 |
| `Controller/Common/RemittanceCouponController` | 会员与员工共用接口 |
| `Model/Remittance/RemittanceCoupon` | `FIRST_ORDER_BPS = 10000`、类型映射 |

## 3. 三种投放方式

| `delivery` | `member_id` | `code` | `home_popup` | 初始状态 |
| --- | --- | --- | --- | --- |
| `direct` | 必填 | `null` | `false` | `available` |
| `code` | 禁止 | 20 位随机大写字母数字 | `false` | `unclaimed` |
| `home_popup` | 必填 | `null` | `true` | `pending_claim` |

`delivery` 省略时：有 `member_id` 视为 `direct`，否则视为 `code`。

## 4. 发放（`issue()`）

### 4.1 幂等

```php
$requestId = strtolower($input['request_id']);

$identity = $templateId === null
    ? [$staff, $memberId, $title, $discount_bps, $valid_days]
    : [$staff, $memberId, 'template', $templateId];
if ($homePopup) { $identity[] = 'home_popup'; }

$fingerprint = hash('sha256', json_encode($identity));
```

- 若 `request_id` 已存在：比对 `issue_fingerprint`，一致返回原券，不一致返回 409「发放编号已用于其他请求」。
- 若不存在：创建券并保存指纹。

### 4.2 校验

| 校验 | 失败 |
| --- | --- |
| `member_id` 非空时必须是真实会员（非员工） | 404 会员不存在 |
| 使用模板时模板必须 `enabled` | 409 优惠券模板不可用 |
| `discount_bps` 1–10000 | 422 |
| `valid_days` 1–365 | 422 |

### 4.3 模板优先

使用模板时，`title`、`discount_bps`、`valid_days`、`payout_method` 全部取模板值，请求中的同名字段被忽略（校验规则要求 `prohibits:template_id`）。

### 4.4 首页弹窗通知

仅当 `home_popup = true` 且券是新建时，事务提交后广播：

```php
Broadcast::private('users.'.$memberId)->as('coupons.changed')->with([])->sendNow();
```

## 5. 领取

### 5.1 兑换码（`claim()`）

```php
$coupon = $coupons->claim(strtoupper($code), $member);
```

`claim()` 的实现：

```php
// 先更新（条件更新抵御并发）
$this->active()->where('code', $code)->whereNull('member_id')
     ->update(['member_id' => $member, 'claimed_at' => now()]);
// 再读取
return $this->active()->where('code', $code)->where('member_id', $member)->first();
```

- `active()` = 未撤销、未占用、未过期。
- 同一账号重复领取返回原券。
- 已被他人领取返回 `null` → 409「优惠码不可用」。

### 5.2 首页弹窗（`claimHomeOffer()`）

```php
$coupon = active()->where('home_popup', true)->where('member_id', $member)->whereKey($id);
(clone $coupon)->whereNull('claimed_at')->update(['claimed_at' => now()]);
return $coupon->first();
```

重复领取保留最初 `claimed_at`。

### 5.3 首页展示（`homeOffer()`）

```php
active()->where('home_popup', true)->where('member_id', $member)
        ->whereNull('claimed_at')->orderByDesc('id')->first()
```

只展示最近一张待领取券。响应：`{offer: {...} | null}`。

## 6. 在报价与下单中的使用

### 6.1 报价阶段（`MemberQuoteService::estimate()`）

只校验不占用：

| 校验 | 失败 |
| --- | --- |
| `ownedActive(coupon_id, member)` 存在 | 409 该优惠券不可用 |
| `payout_method` 为空或等于请求渠道 | 409 不适用于所选收款渠道 |
| 首单券要求 `hasPaidOrPending === false` | 409 新人首单券仅适用于首笔汇款 |

`ownedActive()` 的额外条件：`home_popup = false` 或 `claimed_at IS NOT NULL`（未领取的弹窗券不能使用）。

### 6.2 下单阶段（`reserve()`）

在会员行锁内重新校验并占用：

```php
$coupons->ownedActive($couponId, $member, lock: true);   // 加行锁
$coupons->hold($couponId, $member, $order->reference);   // 条件更新
```

`hold()` 条件：`id = coupon AND member_id = member AND order_reference IS NULL`，必须恰好更新 1 行，否则抛异常回滚整个事务。

首单券额外限制：`firstOrderHeld()` 为真时拒绝（同一会员不能同时有两张首单券被订单占用）。

## 7. 核销与释放（`syncOrder()`）

订单状态同步时调用：

```php
if ($income === '00' || in_array($refund, ['01','02','03','04'], true)) {
    // 付款成功或进入退款流程 → 核销
    $coupon->update(['redeemed_at' => now()]);
} elseif (in_array($income, ['05','06','07','08'], true) && $refund === '00') {
    // 付款确认失败且无退款 → 释放
    $coupon->update(['order_reference' => null]);
}
```

设计要点：

- **退款不退还优惠券**：已核销的券在退款后仍是 `redeemed`。
- **只有明确付款失败才释放**，未知状态保持占用，避免券被重复使用。

## 8. 撤销

```php
$this->query()->whereKey($id)
    ->whereNull('revoked_at')
    ->whereNull('order_reference')
    ->update(['revoked_at' => now(), 'revoked_by' => $staff]);
```

- 已关联订单的券不能撤销（返回 409）。
- 重复撤销保留原记录。

## 9. 模板

| 字段 | 约束 |
| --- | --- |
| `title` | ≤80 |
| `discount_bps` | 1–10000 |
| `valid_days` | 1–365 |
| `payout_method` | `null` / `wechat` / `bank`（必须出现该键） |
| `enabled` | bool |

模板列表支持 `enabled_only`。模板停用后不能再用于发放。

## 10. 视图

### 会员视图

```json
{
  "id": "7",
  "title": "首单免手续费",
  "coupon_type": "first_order_free",
  "discount_bps": 10000,
  "status": "available",
  "expires_at": "...",
  "payout_method": null
}
```

### 员工视图

额外字段：`member_id`、`delivery`（`home_popup` / `direct` / `code`）、`code`（仅 `unclaimed` 时返回）、`issued_by`、`revoked_by`、`claimed_at`、`revoked_at`、`created_at`、`order_reference`。

## 11. 关键规则

1. **一请求一券**：`request_id` 唯一 + 指纹校验。
2. **条件更新防并发**：领取与占用都用 `UPDATE ... WHERE 条件` 而非先读后写。
3. **会员行锁串行化**：下单与券占用共用 `users` 行锁，防止并发超发。
4. **首单券全局唯一占用**：`firstOrderHeld()` 保证同一会员只有一张首单券处于占用态。
5. **券类型由 `discount_bps` 推导**，不单独存字段。
6. **过期即不可用**：所有查询都带 `expires_at > now()`。

## 12. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 发放编号已用于其他请求 | 409 | 409 |
| 会员不存在 | 404 | 404 |
| 模板不可用 / 不存在 | 409 / 404 | 409 / 404 |
| 优惠码不可用 | 409 | 409 |
| 该券已无法领取 | 409 | 409 |
| 优惠券已关联订单，无法撤销 | 409 | 409 |
| 优惠券不存在 | 404 | 404 |
