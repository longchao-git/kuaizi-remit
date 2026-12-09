# HTTP 接口参考

所有接口同时支持根路径与 `/api` 前缀（例如 `GET /health` 与 `GET /api/health` 等价）。下文只写规范路径。

统一响应：`{"code":0,"msg":"操作成功","data":{}}`。分页响应 `data` 为 `{list,total,page,page_size,total_pages}`。

鉴权头：`Authorization: Bearer {token}`。

## 1. 公共接口

| 方法 | 路径 | 鉴权 | 说明 |
| --- | --- | --- | --- |
| GET | `/` | 无 | 健康检查（同 `/health`） |
| GET | `/health` | 无 | 返回 `{"status":"ok"}`，不查数据库 |
| GET | `/app/agreements/{kind}` | 无 | `kind` ∈ `terms`、`privacy`；返回最新发布版本 |
| POST | `/callbacks/yaband/remit/{event}` | 上游签名 | `event` ∈ `transaction`、`kyc`；详见 [flows/06-callback.md](flows/06-callback.md) |

`GET /app/agreements/{kind}` 响应：

```json
{ "code": 0, "msg": "操作成功", "data": { "document": { "version": "3", "body": "...", "published_at": "2026-11-17T09:00:00.000000Z" } } }
```

未发布过时 `document` 为 `null`。

## 2. 后台会话

### POST `/user/login`

限流：`10 次/分钟`（按 IP）。

```json
{ "username": "admin@example.com", "password": "..." }
```

`username` 支持 `username` 字段或 `email`，两者都必须是 `is_platform_staff = true`。

响应：`{"code":0,"msg":"操作成功","data":{"token":"1|..."}}`。失败返回 `{"code":1001,"msg":"账号或密码错误"}`（HTTP 200）。

### 其他

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| GET | `/user/current` | 返回 `{id, username, nickname}` |
| GET | `/user/menus` | 按权限过滤的菜单树 |
| GET | `/user/permissions` | 当前令牌权限数组 |
| POST | `/user/logout` | 撤销当前令牌 |

菜单项结构：`{id, name, path, component, permission, menuType:"MENU", visible:true, children?}`。

## 3. 会员会话

### POST `/app/auth/sms-code`

限流：手机号 1/分钟、5/小时、10/天；IP 5/分钟。

```json
{ "mobile": "+34612345678" }
```

- 仅当 `REMIT_LOCAL_SMS_LOGIN=true`（local 环境）或专用测试号码开启时可用，否则 404。
- 测试号码返回 `msg="测试验证码已准备，请输入约定测试码"`。
- 本地且 `REMIT_SMS_TEST_AUTOFILL=true` 时 `data.test_code` 返回明文验证码。

### POST `/app/auth/sms-login`

限流：手机号 5/分钟、IP 10/分钟。

```json
{ "mobile": "+34612345678", "code": "123456" }
```

响应：`{"token":"2|...","member":{"memberId":"12","userName":"会员 5678"}}`。

- 首次登录自动创建会员（邮箱为内部生成值）。
- 已注销会员返回 HTTP 403 + `{"code":403,"msg":"账号已注销，无法登录"}`。

### POST `/app/auth/local-login`

限流：10/分钟。仅 `APP_ENV=local` 且配置了 `REMIT_LOCAL_LOGIN_EMAIL` 时存在，否则 404。

```json
{ "email": "...", "password": "..." }
```

### 会员受保护接口

| 方法 | 路径 | 限流 | 说明 |
| --- | --- | --- | --- |
| GET | `/app/auth/current` | — | 当前会员 `{memberId,userName}` |
| POST | `/app/auth/logout` | — | 撤销令牌 |

## 4. 实名认证与补件

| 方法 | 路径 | 限流 | 说明 |
| --- | --- | --- | --- |
| GET | `/app/kyc/status` | 20/分 | 查询上游 KYC 状态并保存快照 |
| POST | `/app/kyc/idv` | 6/分 | 获取身份验证跳转地址 |
| POST | `/app/kyc/profile` | 6/分 | 提交身份资料 |
| GET | `/app/remittance/materials` | — | 本人补件任务列表 |
| GET | `/app/remittance/materials/{reference}` | — | 本人补件详情 |
| POST | `/app/remittance/materials/{reference}` | 12/分 | 提交补件回复（multipart） |
| GET | `/app/account/data-export` | 3/分 | 下载本人账户摘要及订单 JSON |

`GET /app/kyc/status` 响应：

```json
{
  "registered": true,
  "server_date": "2026-11-24",
  "user_status_code": "1001",
  "remit_status_code": "4001",
  "kyc_status_code": "5004",
  "idv_status_code": "2006",
  "profile_status_code": "3002",
  "can_start_idv": false,
  "can_submit_profile": false,
  "guidance": null,
  "kyc_passed": true,
  "remittance_enabled": true
}
```

未开户时只返回 `{"registered":false,"server_date":"..."}`。

`POST /app/kyc/idv` 响应：`{"url":"https://..."}`。

`POST /app/kyc/profile` 请求体：

```json
{
  "first_name": "Wei",
  "last_name": "Zhang",
  "nationality": "CN",
  "id_type": "passport",
  "id_number": "E12345678",
  "expiry_date": "2030-01-01",
  "birthday": "1990-01-01",
  "gender": "M",
  "address": { "country": "ES", "address_line1": "...", "address_line2": "...", "post_code": "28001", "city": "Madrid" }
}
```

`id_type` ∈ `national_id`、`passport`、`residence_permit`；`gender` ∈ `M`、`F`；`nationality` / `address.country` 为两位大写字母。

`POST /app/remittance/materials/{reference}`（multipart）：

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `reply` | string ≤6000 | 回复正文 |
| `document` | file ≤74KB | 可选附件，支持 JPEG/PNG/PDF |

响应包含 `{reference, order_reference, instruction, deadline_at, status, can_submit, server_now}`。`status` ∈ `6001`（待提交）、`6002`（已完成）、`6003`（已过期）。

## 5. 报价

### POST `/app/remittance/quotes`

限流：30/分钟。

```json
{
  "principal_minor": 100000,
  "payment_method": "sepa",
  "payout_method": "wechat",
  "coupon_id": 7
}
```

| 字段 | 约束 |
| --- | --- |
| `principal_minor` | 整数欧分，`10`–`99999999900`（€0.10–€999,999,999） |
| `payment_method` | `sepa` / `applePay` / `card` |
| `payout_method` | `wechat` / `bank` |
| `coupon_id` | 可选，本人可用券 |
| `rate_ten_thousandths` | **禁止传入** |
| `simulate_first_order` | **禁止传入** |

响应：

```json
{
  "principal_minor": 100000,
  "funding_currency": "EUR",
  "payout_minor": 805400,
  "payout_currency": "CNY",
  "rate_ten_thousandths": 80540,
  "base_fee_minor": 300,
  "discount_minor": 0,
  "channel_fee_basis_points": 0,
  "channel_fee_minor": 0,
  "total_payable_minor": 100300,
  "eta": "当日到账",
  "payment_notice": "本渠道费率 0%",
  "rule_revision_id": "12",
  "payment_method": "sepa",
  "payout_method": "wechat",
  "mode": "locked",
  "can_submit": true,
  "coupon_id": 7,
  "record_no": "0f1c...uuid"
}
```

- `source_rate_ten_thousandths`、`spread_basis_points`、`provider_lock_reference` **不会**返回给会员。
- `mode=local_estimate` 时 `can_submit=false`，只能保存草稿。
- 汇率不可用时返回 `{"code":50301,"msg":"当前无法获取汇率，请稍后再试。"}`（HTTP 503）。

### GET `/app/remittance/announcement`

```json
{ "announcement": "国庆假期到账时间可能延迟" }
```

未启用时为 `null`。

## 6. 订单

### GET `/app/remittance/orders?page=1`

分页 20 条。订单项：

```json
{
  "reference": "uuid",
  "can_refresh": true,
  "declaration": { "source_of_funds": "01", "purpose": "01", "explanation": "" },
  "principal_minor": 100000,
  "income_code": "00",
  "outgoing_code": "05",
  "refund_code": "00",
  "status_label": "已下发",
  "provider_checked_at": "2026-11-24T12:00:00.000000Z",
  "created_at": "2026-11-24T11:00:00.000000Z",
  "quote": {
    "payout_minor": 805400,
    "rate_ten_thousandths": 80540,
    "base_fee_minor": 300,
    "discount_minor": 0,
    "channel_fee_minor": 0,
    "total_payable_minor": 100300,
    "eta": "当日到账"
  }
}
```

### GET `/app/remittance/orders/{reference}`

同上，另含 `payment_url`。`payment_url` 仅在以下条件全部满足时返回，否则为 `null`：

- `income_code` ∈ `02`、`03`
- `refund_code = '00'`
- `quote_snapshot.expires_at > now`

### 电子回单

本人订单详情通过 `can_view_receipt` 声明入口是否可用。`GET /app/remittance/orders/{reference}/receipt` 返回 `reference`、`title`、`status` 和按显示顺序排列的 `fields`。`GET /app/remittance/orders/{reference}/receipt.pdf` 以附件返回内容一致的 PDF。两条路由共用 12 次/分钟限流，要求会员会话。订单不存在或不属于当前会员时返回 404，当前状态无法出具回单时返回 409。

回单要求订单已由雅本确认下发、入账成功且无退款。字段来自已核实状态与订单快照。状态确认时间对应最近的订单状态核对时间。

### POST `/app/remittance/orders`

限流：10/分钟。

```json
{
  "quote_reference": "uuid",
  "payout_account": "uuid",
  "declaration": { "source_of_funds": "01", "purpose": "01", "explanation": "" }
}
```

白标银行卡报价带 `bank_recipient_at_checkout=true` 时，以 `bank_recipient` 对象提交本笔收款资料。对象含 `first_name`、`last_name`、`account`、`phone`、`platform` 及 `relationship`。关系值为本人 `01`、父母 `04`、子女 `03`、配偶 `02`、朋友 `12`。明确传入关系的请求在雅本确认受理后保存到常用收款人。旧版省略关系时继续按本人提交。Apple Pay 同时提交 `apple_pay_token`，值为 PassKit `paymentData` 的 Base64 编码。服务器按该商户配置转换并校验最终发送给雅本的 Token。

使用常用收款人时，`bank_recipient` 传 `reference`、`revision` 和 `platform`。服务端按当前会员和版本读取加密资料及关系，并提交雅本逐笔核验。两种对象格式互斥，付款卡凭据独立提交。

白标借记卡或信用卡付款报价同时提交 `funding_card`，包含 `card_holder`、`card_number`、`expiration_month`、`expiration_year` 和 `cvc`。正式与沙箱的启用配置相互独立。付款卡资料只随本次签名请求发送。回跳后从订单查询结果读取入账状态。

成功响应包含 `reference`、可空的 `payment_url` 和 `income_code`。Apple Pay 以核实后的 `income_code=00` 确认入账成功。

SEPA 使用 `payment_method=sepa` 的有效报价、`bank_recipient` 和用途声明建单。成功建单后从订单详情读取 `sepa_transfer`，包括付款人本人名下账户的 `beneficiary`、`iban` 和欧分单位的 `amount_minor`。字段仅在本人订单待付款、无退款且未超时的时候返回。雅本限额拒绝以 HTTP 422 返回明确的错误提示。

已确认退款的本人订单详情可包含 `refund_details`。该对象由已匹配的财务对账数据提供可用的 `refund_amount_minor`（欧分）、`refund_completed_at`（UTC）和 `refund_reference`，不存在可用明细时省略。财务 CSV 继续兼容 `order_id,amount_eur[,status]`。扩展列为 `provider_trade_id`、`settlement_eur`、`net_revenue_eur`、`actual_cost_eur`、`refund_amount_eur`、`refund_completed_at` 和 `refund_reference`。填写扩展字段时须填写雅本交易编号及 `paid_out` 或 `refunded` 状态。退款字段限于 `refunded`，完成时间格式如 `2026-11-25T14:00:00Z`。

### POST `/app/remittance/orders/{reference}/refresh`

限流：6/分钟。主动查单并返回最新会员视图。

### GET `/app/remittance/payout-accounts?payout_method=wechat`

限流：30/分钟。返回本人已核验收款账户：`[{reference,label}]`。未接入结算适配器时 503。

### GET `/app/remittance/payout-account-drafts`

返回本人收款资料草稿（脱敏）：`{reference,revision,payout_method,first_name,last_name,masked_account,status,can_pay,updated_at}`。

传 `saved_bank=1` 分页读取当前会员的常用收款人。列表来自雅本在建单过程中确认受理的银联卡订单，并返回该笔提交的 `relationship`。卡号仅返回脱敏值，手机号不返回。

### PUT `/app/remittance/payout-account-drafts/{reference}`

限流：20/分钟。

```json
{
  "payout_method": "bank",
  "first_name": "Wei",
  "last_name": "Zhang",
  "account": "ES9121000418450200051332",
  "revision": "uuid 或 null"
}
```

`status` 固定为 `pending_verification`，`can_pay` 固定为 `false`（尚未接入核验）。

旧版保存本人银联卡草稿时，传 `relationship: "01"`、12 至 25 位数字的 `account` 及 11 位中国内地手机号 `phone`，收款方式为 `bank`。草稿的账号和手机号加密存储，两者原文均不返回。已经通过建单加入常用列表的资料须通过新单提交更新后的资料。

## 7. 草稿

| 方法 | 路径 | 限流 | 说明 |
| --- | --- | --- | --- |
| GET | `/app/remittance/drafts` | — | 已保存草稿列表 |
| PUT | `/app/remittance/drafts/{reference}` | 30/分 | 保存草稿（可带 `declaration`） |
| POST | `/app/remittance/drafts/{reference}/remove` | 30/分 | 取消草稿标记 |

只有 `mode=local_estimate` 的报价能保存为草稿。

## 8. 优惠券

| 方法 | 路径 | 限流 | 说明 |
| --- | --- | --- | --- |
| GET | `/app/coupons` | — | 本人券列表 |
| POST | `/app/coupons/claim` | 12/分 | 兑换码领取 `{code:"20位大写字母数字"}` |
| GET | `/app/coupons/home-offer` | — | 首页待领取弹窗券 |
| POST | `/app/coupons/{coupon}/claim` | 12/分 | 领取首页弹窗券 |

券对象：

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

`status` ∈ `unclaimed`、`pending_claim`、`available`、`reserved`、`redeemed`、`revoked`、`expired`。

## 9. 站内消息与推送设备

| 方法 | 路径 | 限流 | 说明 |
| --- | --- | --- | --- |
| GET | `/app/notifications` | — | 列表 + `unread_count` |
| GET | `/app/notifications/unread` | — | `{unread_count}` |
| GET | `/app/notifications/{notice}` | — | 单条详情 |
| POST | `/app/notifications/{notice}/read` | 60/分 | 标记已读，`{through:true}` 表示标记到该条为止 |
| PUT | `/app/notifications/device` | 12/分 | 注册推送设备 `{client_id}` |
| DELETE | `/app/notifications/device` | 12/分 | 注销当前会话设备 |

消息对象：`{id,reference,title,body,support_ticket_id,order_reference,material_reference,read_at,created_at}`。

## 10. 客服

### 会员侧

| 方法 | 路径 | 限流 | 说明 |
| --- | --- | --- | --- |
| GET | `/app/support/messages?after_id=` | — | 增量拉取，最多 50 条 |
| POST | `/app/support/messages` | 30/分 | 发送消息 `{client_id,body}` |
| POST | `/app/support/read` | — | 标记已读 `{message_id}` |
| GET | `/app/support/status` | — | `{unread_count}` |
| GET | `/app/support/tickets` | — | 工单列表，可带 `status` |
| GET | `/app/support/tickets/{ticket}` | — | 工单详情（含 `updates`） |
| POST | `/app/support/tickets` | 15/分 | 创建工单 |

会话历史响应：

```json
{
  "list": [{ "id": 12, "sender": "member", "client_id": "uuid", "body": "...", "created_at": "..." }],
  "next_after_id": 12,
  "has_more": false
}
```

### 员工侧

| 方法 | 路径 | 权限 | 说明 |
| --- | --- | --- | --- |
| GET | `/admin/support/conversations` | `remit:support:reply` | 会话列表，`unread_only` 可选 |
| GET | `/admin/support/members/{member}/messages` | 同上 | 指定会员会话 |
| POST | `/admin/support/members/{member}/messages` | 同上 | 回复消息 |
| POST | `/admin/support/members/{member}/read` | 同上 | 标记已读 |
| GET | `/admin/support/tickets` | 同上 | 工单列表 |
| GET | `/admin/support/tickets/{ticket}` | 同上 | 工单详情 |
| PUT | `/admin/support/tickets/{ticket}` | 同上 | 回复工单 |

工单回复请求：

```json
{ "client_id": "uuid", "version": 0, "status": "processing", "reply": "..." }
```

`status` ∈ `processing`、`resolved`；`version` 必须等于当前工单版本，否则 409。

## 11. 注销

| 方法 | 路径 | 限流 | 说明 |
| --- | --- | --- | --- |
| GET | `/app/account/closures` | — | 本人申请列表 |
| POST | `/app/account/closures` | 6/分 | 提交申请 `{reason?}` |

已存在未拒绝的申请时返回原申请，不重复创建。

## 12. 后台汇款管理

> 下表「权限」列对应 `RequirePlatformPermission` 中间件。

### 12.1 仪表盘与订单

| 方法 | 路径 | 权限 | 说明 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/dashboard?days=7` | `remit:orders:view` | `days` ∈ `1`、`7`、`30` |
| GET | `/admin/remittance/orders` | `remit:orders:view` | 支持 `reference`、`member_id`、`payment_method`、`payout_method`、`status` |
| GET | `/admin/remittance/orders/{reference}` | `remit:orders:view` | 员工视图（含 `trade_id`、`member_id`） |
| POST | `/admin/remittance/orders/{reference}/refresh` | `remit:orders:sync` | 限流 15/分 |

仪表盘响应：

```json
{
  "start_date": "2026-11-18",
  "end_date": "2026-11-24",
  "timezone": "Europe/Madrid",
  "metrics": { "order_count": 12, "paid_count": 9, "paid_principal_minor": 900000, "paid_out_count": 7, "refunded_count": 1 },
  "trend": [{ "date": "2026-11-18", "order_count": 2, "paid_out_count": 1 }],
  "exceptions": { "payment_failed_count": 1, "payout_failed_count": 1, "refund_failed_count": 0 },
  "recent": [{ "reference": "uuid", "principal_minor": 100000, "status_label": "已下发", "created_at": "..." }]
}
```

订单列表额外返回 `summary`：`{total, pending_payment, processing, paid_out, refunding, refunded, exception}`。

### 12.2 规则与报价

| 方法 | 路径 | 权限 | 说明 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/rules` | `remit:rules:manage`（控制器内校验） | 当前规则 |
| PUT | `/admin/remittance/rules` | 同上 | 完整保存规则 |
| PUT | `/admin/remittance/operations` | 同上，限流 30/分 | 只改公告与支付提示 |
| GET | `/admin/remittance/rules/revisions` | 同上 | 规则版本分页 |
| POST | `/admin/remittance/quote-preview` | 同上 | 指定汇率试算 |
| GET | `/admin/remittance/quote-records` | 同上 | 报价记录查询 |
| POST | `/admin/remittance/margin-preview` | 同上 | 毛利试算 |

`PUT /admin/remittance/rules` 请求体：

```json
{
  "revision_id": "12",
  "base_fee_minor": 300,
  "first_order_free": true,
  "spread_basis_points": 100,
  "payment": {
    "sepa": { "basis_points": 0, "notice": "...", "notice_enabled": true },
    "applePay": { "basis_points": 150, "notice": "...", "notice_enabled": true },
    "card": { "basis_points": 200, "notice": "...", "notice_enabled": true }
  },
  "eta": {
    "wechat": { "threshold_minor": 50000, "below": "...", "at_or_above": "...", "bands": [] },
    "bank": { "threshold_minor": 50000, "below": "...", "at_or_above": "...", "bands": [] }
  }
}
```

`revision_id` 可选；提供时必须与当前版本一致，否则 409。

`POST /admin/remittance/quote-preview`：

```json
{ "principal_minor": 100000, "rate_ten_thousandths": 80540, "payment_method": "sepa", "payout_method": "wechat", "simulate_first_order": false }
```

`principal_minor` 与会员报价使用同一范围，最小值为 10 欧分（€0.10）。

`POST /admin/remittance/margin-preview`：

```json
{ "record_no": "uuid", "fx_income_minor": 200, "cost_minor": 100 }
```

响应：`{funding_currency, fee_income_minor, fx_income_minor, cost_minor, gross_margin_minor, gross_margin_percent_of_principal}`。

### 12.3 会员与通知

| 方法 | 路径 | 权限 | 说明 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/members?keyword=` | `remit:members:view` | 按编号/姓名/邮箱/手机号查询 |
| POST | `/admin/remittance/members/{member}/notifications` | `remit:notifications:send`，限流 30/分 | 发送站内通知 |
| GET | `/admin/remittance/status-reasons?keyword=` | `remit:status-reasons:view` | 状态原因字典 |

会员列表项：`{id,name,email,masked_phone,kyc_registered,kyc_code,created_at}`。内部生成的邮箱返回 `null`。

发送通知请求：`{request_id:"uuid", title:"...", body:"..."}`。

### 12.4 补件管理

| 方法 | 路径 | 权限 | 限流 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/materials` | `remit:materials:manage` | — |
| GET | `/admin/remittance/materials/{reference}` | 同上 | — |
| POST | `/admin/remittance/materials` | 同上 | 20/分 |

筛选参数：`member_id`、`question_id`、`status`（`6001`/`6002`/`6003`）。

登记请求：

```json
{ "member_id": 12, "order_reference": "uuid 或 null", "question_id": "qno", "instruction": "...", "deadline_at": 1764000000 }
```

### 12.5 优惠券

| 方法 | 路径 | 权限 | 说明 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/coupons` | `remit:coupons:manage` | 券台账 |
| POST | `/admin/remittance/coupons` | 同上，限流 30/分 | 发放 |
| GET | `/admin/remittance/coupons/templates` | 同上 | 模板列表 |
| POST | `/admin/remittance/coupons/templates` | 同上 | 新建模板 |
| PUT | `/admin/remittance/coupons/templates/{template}` | 同上 | 修改模板 |
| POST | `/admin/remittance/coupons/{coupon}/revoke` | 同上 | 撤销 |

发放请求（三种模式）：

```json
{ "request_id": "uuid", "delivery": "direct", "member_id": 12, "title": "首单免手续费", "discount_bps": 10000, "valid_days": 30 }
```

```json
{ "request_id": "uuid", "delivery": "code", "title": "...", "discount_bps": 500, "valid_days": 30 }
```

```json
{ "request_id": "uuid", "delivery": "home_popup", "member_id": 12, "template_id": 3 }
```

`discount_bps` 范围 1–10000；`valid_days` 1–365。

### 12.6 注销管理

| 方法 | 路径 | 权限 | 限流 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/closures` | `remit:closures:manage` | — |
| PUT | `/admin/remittance/closures/{closure}` | 同上 | 30/分 |
| POST | `/admin/remittance/closures/{closure}/execute` | 同上 | 6/分 |
| POST | `/admin/remittance/closures/{closure}/verify` | 同上 | 12/分 |

审核请求：`{decision:"approved"|"rejected", note:"..."}`。
执行请求：`{confirm:true}`（必须为真值）。
核实请求：无请求体。

### 12.7 对账

| 方法 | 路径 | 权限 | 限流 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/reconciliation` | `remit:reconciliation:manage` | — |
| POST | `/admin/remittance/reconciliation` | 同上 | 12/分 |
| GET | `/admin/remittance/reconciliation/{batch}/lines` | 同上 | — |
| GET | `/admin/remittance/reconciliation/{batch}/export` | 同上 | 30/分 |
| PUT | `/admin/remittance/reconciliation/{batch}/lines/{line}` | 同上 | 30/分 |

导入：`multipart/form-data`，字段 `settlement_date`（`Y-m-d`）+ `file`（`.csv`，≤1MB）。

CSV 表头：`order_id,amount_eur` 或 `order_id,amount_eur,status`；最多 5000 行；金额格式 `123` 或 `123.45`。

明细筛选：`filter` ∈ `all`、`differences`、`pending`。
复核请求：`{note:"..."}`。

导出返回 `text/csv`（带 BOM），列：`order_id,imported_eur,expected_eur,imported_status,expected_status,result,reviewed_by,reviewed_at,review_note`。

### 12.8 Push 提醒

| 方法 | 路径 | 权限 | 限流 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/push/plans` | `remit:push-plans:manage` | — |
| GET | `/admin/remittance/push/records` | 同上 | — |
| POST | `/admin/remittance/push/plans` | 同上 | 30/分 |
| PUT | `/admin/remittance/push/plans/{plan}` | 同上 | 30/分 |
| PUT | `/admin/remittance/push/plans/{plan}/status` | 同上 | 30/分 |

计划请求：`{name,title,body,send_time:"HH:MM",timezone:"Europe/Madrid"}`。
状态请求：`{active:true|false}`。启用中的计划不能直接编辑，需先暂停（409）。

### 12.9 协议管理

| 方法 | 路径 | 权限 | 限流 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/agreements/{kind}` | `remit:rules:manage` | — |
| PUT | `/admin/remittance/agreements/{kind}/draft` | 同上 | 30/分 |
| POST | `/admin/remittance/agreements/{kind}` | 同上 | 15/分 |

保存草稿：`{body:"...", draft_revision:"uuid 或 null"}`。
发布：`{body:"...", draft_revision:"uuid"（可选）}`。

### 12.10 员工与审计

| 方法 | 路径 | 权限 | 说明 |
| --- | --- | --- | --- |
| GET | `/admin/remittance/staff` | `remit:staff:manage` | 员工列表 |
| PUT | `/admin/remittance/staff/{staff}/role` | 同上 | 分配角色 `{role}` |
| GET | `/admin/remittance/staff/role-audits` | 同上 | 角色变更记录 |
| GET | `/admin/remittance/audit` | 同上 | 操作审计时间线 |

`role` ∈ `operations`、`support`、`read_only`、`finance`。

审计 `action` ∈ `rules_saved`、`role_changed`、`coupon_issued`、`coupon_revoked`、`notice_sent`、`reconciliation_imported`、`reconciliation_reviewed`。

## 13. WebSocket 鉴权

`POST /api/broadcasting/auth`，请求体遵循 Pusher 协议，使用会员或员工 Bearer 令牌。私有频道授权规则见 [07-security.md](07-security.md#6-websocket-频道授权)。
