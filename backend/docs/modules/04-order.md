# 下单与订单

## 1. 职责

- 把锁汇报价转换为正式汇款订单，并调用上游创建支付。
- 查询订单状态（会员主动、员工主动、通知触发、定时补偿）。
- 提供会员草稿与收款资料草稿。
- 保证「一份报价一个订单」与「重复请求不重复扣款」。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/Remittance/Yaband/MemberCheckoutService` | 下单编排、支付参数校验、订单预留 |
| `Service/Remittance/RemittanceOrderService` | 订单查询、视图格式化、状态同步 |
| `Service/Remittance/RemittanceOrderSyncService` | 批量补偿查单 |
| `Service/Remittance/MemberDraftService` | 试算草稿 |
| `Service/Remittance/MemberPayoutAccountDraftService` | 收款资料草稿 |
| `Service/Remittance/RemittanceDeclaration` | 用途声明校验 |
| `Repository/Remittance/RemittanceOrderRepository` | 订单数据访问与状态写入 |
| `Controller/Common/MemberOrderController` | 会员订单接口 |
| `Controller/Admin/Platform/RemittanceOrderController` | 后台订单接口 |

## 3. 下单前置条件

`MemberCheckoutService::submit()` 按顺序校验：

| # | 校验 | 失败结果 |
| --- | --- | --- |
| 1 | 报价存在且属于当前会员 | 404 报价不存在 |
| 2 | `snapshot.mode === 'locked'` 且 `can_submit === true` | 409 试算报价不能用于正式下单 |
| 3 | 容器已绑定 `YabandCheckoutTerms` 与 `YabandRemitSigner` | 503 正式汇款通道尚未开通 |
| 4 | 获取锁 `remittance-checkout:{quote}`（75s） | 409 订单正在提交 |
| 5 | 用途声明合法（`RemittanceDeclaration::validate`） | 422 |
| 6 | 若订单已存在且声明不同 | 409 用途声明与原订单不一致 |
| 7 | 报价未过期 | 409 锁汇已过期（已有交易号时返回成功 + `payment_url=null`） |
| 8 | 绑定存在且 `uid` 非空 | 409 请先完成身份认证并开通汇款 |
| 9 | 若订单尚无 `trade_id`：重新查询 KYC | 上游错误 |
| 10 | `kyc_passed && remittance_enabled` | 409 |
| 11 | 报价未过期（第 2 次） | 409 |
| 12 | `YabandCheckoutTerms::prepare()` 返回合法结构 | 502 |
| 13 | 报价未过期（第 3 次） | 409 |
| 14 | 适配器返回的用途字段与用户声明一致 | 502 |
| 15 | 订单归属与 `payment_request_hash` 一致 | 409 支付请求与原订单不一致 |
| 16 | 已有 `trade_id` | 直接返回成功 |
| 17 | 新建订单且适配器未声明 `replay_safe` | 409 原支付请求尚未确认 |
| 18 | 报价未过期（第 4 次，出网前） | 409 |

**报价有效期被检查 4 次**，分别在：拿到锁后、KYC 查询后、收款信息准备后、实际出网前。原因：等待数据库锁与上游查询都可能跨越有效期。

## 4. 支付参数组装

```
fields = { ...prepared.fields, uid: link.uid, currency: 'EUR' }
移除 order_id / request_id / type / pay_method（由后端统一写入）
fields.amount = decimal(snapshot.principal_minor)
按 prepared.white_label 选择字段表校验器：
    false → YabandInstitutionPaymentRequest::prepareFields()
    true  → YabandWhiteLabelPaymentRequest::prepareFields()
```

字段表校验在**订单预留之前**执行，避免非法参数占用订单与优惠券资源。

`payment_request_hash`：

```php
hash_hmac('sha256',
    json_encode([$account, $prepared['white_label'], $fields], JSON_THROW_ON_ERROR),
    config('app.key'))
```

用途声明的三字段必须与 `payee` 中对应字段一致：

| 声明字段 | 上游字段 |
| --- | --- |
| `source_of_funds` | `payee.source_of_funds` |
| `purpose` | `payee.purpose_and_explanation_of_the_transfer` |
| `explanation` | `payee.explanation` |

不一致时抛 `YabandException`，不创建订单。

## 5. 订单预留（`reserve()`）

在数据库事务内（`attempts: 3`）：

```
1. coupons->lockMember(member)           // users 行锁
2. getForQuote(member, quote)             // 已存在直接返回
3. closures->approved(member)             // 已通过注销 → 409
4. coupons->firstOrderHeld(member)        // 已有首单券占用 → 409
5. 若快照带 coupon_id：
   a. ownedActive(coupon_id, member, lock: true)
   b. 渠道匹配校验
   c. 首单券 + hasPaidOrPending → 409
   否则若 discount_minor > 0 → 409「优惠报价缺少关联券」
6. orders->reserve(member, quote, snapshot, whiteLabel, hash, declaration)
7. coupons->hold(coupon_id, member, order.reference) 失败则抛异常回滚
```

`orders->reserve()`：

```php
createOrFirst(['quote_reference' => $quote], [
    'reference' => uuid,
    'member_id' => $member,
    'white_label' => $whiteLabel,
    'quote_snapshot' => $snapshot,
    'principal_minor' => $snapshot['principal_minor'],
    'payment_request_id' => uuid,
    'payment_request_hash' => $hash,
    'income_code' => '02',
    'outgoing_code' => '01',
    'refund_code' => '00',
])
```

`declaration` 因需要加密 cast，用 `forceFill()->saveOrFail()` 单独写入。

## 6. 支付请求

```php
$result = $yaband->submitPayment([
    ...$fields,
    'order_id' => $order->reference,
    'request_id' => $order->payment_request_id,
], $order->white_label);
```

响应校验（`paymentMatches()`）：

| 检查 | 规则 |
| --- | --- |
| `order_id` | 必须等于本地 `reference` |
| `trade_id` | 非空字符串，≤64 |
| `uid`（若存在） | 必须等于绑定的 UID |
| `amount`（若存在） | 必须精确等于两位小数字符串 |
| `currency`（若存在） | 必须为 `EUR` |

`payment_url` 额外校验：≤2048、合法 URL、`https`、无 URL 凭据；不合法时保存为 `null`（订单仍成功）。

保存：`savePayment(order, trade, url)`。

成功响应：`{reference, payment_url}`。`payment_url` 只在 `income_code ∈ {02,03}` 且 `refund_code='00'` 时返回。

## 7. 订单视图

### 7.1 会员视图

| 字段 | 说明 |
| --- | --- |
| `reference` | 订单号 |
| `can_refresh` | 是否已有 `trade_id` |
| `declaration` | 用途声明（解密后） |
| `principal_minor` | 本金 |
| `income_code` / `outgoing_code` / `refund_code` | 三码 |
| `status_label` | 中文标签 |
| `provider_checked_at` | 最近成功核实时间 |
| `created_at` | |
| `quote` | 从快照裁剪：`payout_minor`、`rate_ten_thousandths`、`base_fee_minor`、`discount_minor`、`channel_fee_minor`、`total_payable_minor`、`eta` |
| `payment_url` | 仅详情接口且满足条件时返回 |

### 7.2 员工视图

会员视图基础上增加 `member_id`、`trade_id`、`payment_method`、`payout_method`，**不返回 `payment_url`**。

## 8. 查单（`refresh()`）

锁 `remittance-order:{reference}`（40s，`get()` 立即失败 → 409）。

```
1. 查订单（不带会员条件）
2. 若传入 before 时间（补偿任务）：isSyncDue 不满足则返回 null
3. 无 trade_id → 409
4. markSyncAttempt(order)              // 记录尝试时间（含失败）
5. queryTransaction(uuid, trade_id, white_label)
6. 校验 transaction_info 是数组
7. order_id 与 trade_id 必须匹配
8. 若返回 uid：必须等于绑定 UID
9. matchesPaymentTerms()：amount / currency 校验
10. 三个状态码必须都在白名单内
11. saveState()
```

### 8.1 `saveState()`

```
在事务内：
  lockMember(member)
  saveProviderState(order, income, outgoing, refund)   // 同时更新 provider_checked_at
  coupons->syncOrder(order, income, refund)
  若命中关键状态变化 → 写 member_notifications（broadcast: false）
事务外：
  若有通知 → 广播 notifications.changed
```

关键状态变化与通知标题：

| 条件 | 标题 |
| --- | --- |
| `refund='04'` 且之前不是 `04` | 汇款订单已退款 |
| `outgoing='05'` 且之前不是 `05` 且 `income='00'` 且 `refund='00'` | 汇款已下发 |
| `income='00'` 且之前不是 `00` 且 `refund='00'` | 已确认收到汇款付款 |

消息正文统一为「请在汇款订单查看详情。订单编号 {reference}」，并写入 `order_reference` 供 App 跳转。

### 8.2 四种查单入口

| 入口 | 方法 | 归属校验 | 锁 |
| --- | --- | --- | --- |
| 会员主动 | `refreshForMember()` | 先按会员查，再查单 | 有 |
| 员工主动 | `refresh()` | 不校验会员 | 有 |
| 交易回调 | `refreshNotified(reference, trade)` | `trade` 必须等于本地 `provider_trade_id` | 有 |
| 定时补偿 | `refreshIfDue(reference, before)` | 不校验会员 | 有 |

## 9. 补偿查单

`RemittanceOrderSyncService::run($limit)`：

```
batchSize = limit ?? YABAND_REMIT_ORDER_SYNC_BATCH_SIZE   (1–100)
interval  = YABAND_REMIT_ORDER_SYNC_INTERVAL_SECONDS      (60–86400)
before    = now()->subSeconds(interval)
candidates = dueForSync(before, batchSize)
```

`dueForSync()` 的筛选条件（`syncDueQuery`）：

- 有 `provider_trade_id`
- 未结清（与 `hasUnsettled` 同口径）
- `COALESCE(provider_sync_attempted_at, provider_checked_at, created_at) <= before`

排序：`COALESCE(...) ASC, id ASC`，即最久未尝试的优先。

结果统计：`selected`、`synced`、`failed`、`skipped`。

失败时写 `Log::warning('雅本订单补偿查询失败', ['reference'=>..., 'code'=>...])`，命令返回非零。

## 10. 试算草稿

### 10.1 保存（`MemberDraftService::save()`）

```
1. 若带 declaration：RemittanceDeclaration::validate(complete: false)
2. 事务：
   records->saveDraft(member, reference, declaration)
   → 条件：member_id = member AND reference = ref AND snapshot->mode = 'local_estimate'
   → 首次保存才写 draft_saved_at（保留第一次时间）
   → 若带声明则覆盖 declaration
3. 记录不存在 → 404
```

**只有 `local_estimate` 能保存为草稿**，`locked` 报价不能。

### 10.2 列表与删除

- 列表按 `draft_saved_at DESC, id DESC`。
- 删除只是把 `draft_saved_at` 置 `null`，不删除报价记录。

## 11. 收款资料草稿

`MemberPayoutAccountDraftService` 只收集待核验资料，**不创建上游账户、不开通支付能力**。

### 11.1 保存（`save()`）

事务内：

```
1. users->lockMember(member)
   → 账号已注销或注销审核通过 → 409
2. drafts->lock(reference)
   → 存在但不属于本人 → 404
3. 修订号校验：
   → 草稿不存在但传了 revision → 409
   → 草稿存在但 revision 不匹配 → 409
4. 账号字段：
   → 传空且切换了 payout_method → 422 请重新填写收款账号
   → 传空则沿用原账号
   → 仍为空 → 422 请填写收款账号
5. 保存（details 为 encrypted:array），revision 换新 UUID
```

### 11.2 输出脱敏

```
masked_account = 长度 > 4 ? '****' + 末四位 : '****'
status = 'pending_verification'
can_pay = false
```

响应中**永不返回原始账号**。

## 12. 关键规则

1. **一报价一订单**：`quote_reference` 唯一，重试返回原订单。
2. **不自动重放支付**：新建订单且适配器未声明 `replay_safe` 时返回 409，要求人工核实。
3. **支付参数不可变**：`payment_request_hash` 变化即 409。
4. **优惠券与订单同事务**：订单预留与券占用要么都成功，要么都回滚。
5. **状态只由查询写入**：没有本地代码直接设置状态码。
6. **金额字符串比较**：不使用 float。
7. **会员查单先验归属**：`refreshForMember()` 先按会员查订单，避免越权触发上游查询。

## 13. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 报价不存在 | 404 | 404 |
| 试算报价不能下单 | 409 | 409 |
| 正式通道未开通 | 503 | 503 |
| 订单正在提交 / 更新 | 409 | 409 |
| 锁汇已过期 | 409 | 409 |
| 请先完成身份认证 | 409 | 409 |
| 用途声明不一致 | 409 | 409 |
| 支付请求与原订单不一致 | 409 | 409 |
| 原支付请求尚未确认 | 409 | 409 |
| 上游响应不匹配 | 502 | 502 |
| 上游不可用 | 503 | 503 |
| 订单不存在 | 404 | 404 |
| 订单尚未取得交易编号 | 409 | 409 |
