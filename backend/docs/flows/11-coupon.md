# 流程：优惠券生命周期

## 1. 全生命周期

```mermaid
stateDiagram-v2
    [*] --> unclaimed: 发放为兑换码
    [*] --> pending_claim: 发放为首页弹窗
    [*] --> available: 定向发放
    unclaimed --> available: 会员兑换
    pending_claim --> available: 会员领取
    available --> reserved: 下单占用
    reserved --> redeemed: 付款成功或进入退款
    reserved --> available: 付款确认失败且无退款
    available --> expired: 到期
    pending_claim --> expired: 到期
    unclaimed --> expired: 到期
    available --> revoked: 员工撤销
    pending_claim --> revoked: 员工撤销
    redeemed --> [*]
    expired --> [*]
    revoked --> [*]
```

## 2. 发放时序

```mermaid
sequenceDiagram
    participant Staff
    participant C as RemittanceCouponController
    participant S as RemittanceCouponService
    participant T as CouponTemplateRepository
    participant U as UserRepository
    participant R as RemittanceCouponRepository
    participant DB as 数据库
    participant BC as Reverb

    Staff->>C: POST /admin/remittance/coupons
    C->>S: issue(input, staff)
    S->>DB: begin
    S->>S: 计算 identity 与 fingerprint
    S->>R: issuedFor(request_id)
    alt 已存在
        S->>S: 比对指纹
        alt 一致
            S-->>Staff: 原券
        else 不一致
            S-->>Staff: 409
        end
    else 不存在
        opt 使用模板
            S->>T: find(template_id, lock)
            S->>S: 校验 enabled
        end
        opt 定向/弹窗
            S->>U: memberExists(member_id)
        end
        S->>R: issue(request_id, attributes)
        R->>DB: createOrFirst remittance_coupons
        S-->>Staff: 新券
    end
    DB-->>S: commit
    opt home_popup 且新建
        S->>BC: users.{member} coupons.changed
    end
```

## 3. 领取

### 3.1 兑换码

```mermaid
sequenceDiagram
    participant App
    participant S as RemittanceCouponService
    participant R as RemittanceCouponRepository
    participant DB as 数据库

    App->>S: POST /app/coupons/claim {code}
    S->>R: claim(strtoupper(code), member)
    R->>DB: UPDATE ... SET member_id, claimed_at WHERE code AND member_id IS NULL AND active
    R->>DB: SELECT ... WHERE code AND member_id = member AND active
    alt 查不到
        S-->>App: 409 优惠码不可用
    else 查到
        S-->>App: 券视图
    end
```

条件更新抵御并发：两个会员同时兑换，只有一个能成功。

### 3.2 首页弹窗

```mermaid
sequenceDiagram
    participant App
    participant S as RemittanceCouponService
    participant R as RemittanceCouponRepository

    App->>S: GET /app/coupons/home-offer
    S->>R: homeOffer(member)
    R-->>S: 最近一张待领取券或 null
    S-->>App: {offer}

    App->>S: POST /app/coupons/{id}/claim
    S->>R: claimHomeOffer(id, member)
    R->>R: UPDATE claimed_at WHERE 待领取
    R-->>S: 券
    S-->>App: 券视图
```

重复领取保留最初的 `claimed_at`。

## 4. 在报价中使用

```mermaid
sequenceDiagram
    participant App
    participant Q as MemberQuoteService
    participant R as RemittanceCouponRepository
    participant O as RemittanceOrderRepository
    participant Rule as RemittanceRuleService

    App->>Q: 报价 {principal, coupon_id}
    Q->>R: ownedActive(coupon_id, member)
    alt 不可用
        Q-->>App: 409 该优惠券不可用
    end
    alt 渠道不匹配
        Q-->>App: 409 不适用于所选收款渠道
    end
    alt 首单券且已有订单
        Q->>O: hasPaidOrPending(member)
        Q-->>App: 409 仅适用于首笔汇款
    end
    Q->>Rule: calculate(input, rate, discountBps=coupon.discount_bps)
    Rule-->>Q: 含 discount_minor 的报价
    Q-->>App: 报价 + coupon_id
```

**报价不占用券**，只把 `coupon_id` 写入报价快照。

## 5. 下单占用

```mermaid
sequenceDiagram
    participant S as MemberCheckoutService
    participant DB as 数据库事务
    participant R as RemittanceCouponRepository
    participant O as RemittanceOrderRepository

    S->>DB: begin
    DB->>R: lockMember(member)
    DB->>O: getForQuote
    alt 订单已存在
        DB-->>S: 复用，不重复占用
    else 新建
        DB->>R: firstOrderHeld(member)
        alt 已有首单券占用
            DB-->>S: 409
        end
        DB->>R: ownedActive(coupon_id, member, lock)
        alt 不可用
            DB-->>S: 409
        end
        DB->>O: reserve
        DB->>R: hold(coupon_id, member, order)
        alt 影响行数 != 1
            DB-->>S: 抛异常回滚
        end
    end
    DB-->>S: commit
```

`hold()`：

```sql
UPDATE remittance_coupons
SET order_reference = ?
WHERE id = ? AND member_id = ? AND order_reference IS NULL
```

必须影响 1 行。

## 6. 核销与释放

```mermaid
sequenceDiagram
    participant O as RemittanceOrderService
    participant DB as 数据库事务
    participant R as RemittanceCouponRepository

    O->>DB: begin saveState
    DB->>R: lockMember(member)
    DB->>R: syncOrder(order, income, refund)
    alt income = '00' 或 refund ∈ {01,02,03,04}
        R->>R: redeemed_at = now
    else income ∈ {05,06,07,08} 且 refund = '00'
        R->>R: order_reference = null
    else 其他
        R->>R: 不变
    end
    DB-->>O: commit
```

### 6.1 状态矩阵

| `income` | `refund` | 券动作 | 理由 |
| --- | --- | --- | --- |
| `00` | 任意 | 核销 | 已付款 |
| `01`–`04` | 任意 | 不变 | 付款未确认 |
| `05`–`08` | `00` | 释放 | 明确付款失败 |
| `05`–`08` | `01`–`04` | 核销 | 已进入退款 |
| 任意 | `05`–`07` | 不变 | 退款异常，保持占用 |

## 7. 撤销

```mermaid
sequenceDiagram
    participant Staff
    participant S as RemittanceCouponService
    participant R as RemittanceCouponRepository

    Staff->>S: POST /{coupon}/revoke
    S->>R: revoke(id, staff)
    R->>R: UPDATE revoked_at, revoked_by WHERE revoked_at IS NULL AND order_reference IS NULL
    R->>R: find(id)
    alt 券已关联订单
        S-->>Staff: 409 已关联汇款订单，无法撤销
    else
        S-->>Staff: 券视图
    end
```

## 8. 模板

```mermaid
sequenceDiagram
    participant Staff
    participant S as RemittanceCouponService
    participant T as CouponTemplateRepository

    Staff->>S: POST /templates
    S->>T: create(input)
    S-->>Staff: 模板视图

    Staff->>S: PUT /templates/{id}
    S->>T: find(id)
    S->>T: update(template, input)
    S-->>Staff: 模板视图

    Staff->>S: GET /templates?enabled_only=true
    S->>T: page(page, enabledOnly)
    S-->>Staff: 模板列表
```

模板被发放引用后仍可修改，但**已发放的券保存的是副本**（`title`、`discount_bps`、`payout_method` 在发放时复制）。

## 9. 数据变化

| 时机 | 表 | 字段 |
| --- | --- | --- |
| 发放 | `remittance_coupons` | insert 全部字段 |
| 领取 | `remittance_coupons` | `member_id`、`claimed_at` |
| 下单 | `remittance_coupons` | `order_reference` |
| 核销 | `remittance_coupons` | `redeemed_at` |
| 释放 | `remittance_coupons` | `order_reference = null` |
| 撤销 | `remittance_coupons` | `revoked_at`、`revoked_by` |

## 10. 关键规则汇总

1. **一请求一券**：`request_id` 唯一 + 指纹。
2. **条件更新**：领取与占用都用 `UPDATE ... WHERE`。
3. **会员行锁**：下单与占用串行化。
4. **首单券唯一占用**：`firstOrderHeld` 保证。
5. **退款不退还**：核销后即使退款也不恢复。
6. **失败才释放**：只有明确付款失败才释放。
7. **模板值快照**：发放时复制，后续改模板不影响已发券。

## 11. 失败排查

| 现象 | 原因 |
| --- | --- |
| 发放 409 | `request_id` 已用于不同参数 |
| 发放 404 | `member_id` 不是真实会员（可能是员工） |
| 兑换 409 | 码不存在、已过期、已撤销、已被占用 |
| 报价 409 不可用 | 券属于他人、已过期、已占用、未领取弹窗券 |
| 报价 409 渠道不匹配 | `payout_method` 与请求不一致 |
| 报价 409 仅首单 | `hasPaidOrPending` 为真 |
| 下单 409 缺少关联券 | 报价有折扣但无 `coupon_id` |
| 下单 409 首单券 | 已有首单券处于占用态 |
| 撤销 409 | 券已关联订单 |
