# 数据模型

所有表结构来自 `database/migrations/`。时间字段除特别说明外为 UTC 时间戳；金额字段为整数最小单位。

## 1. 实体关系总览

```
users (会员 / 员工共用)
 ├─1:1─ yaband_remit_members          上游身份绑定
 ├─1:N─ remittance_quote_records      报价记录（含草稿）
 │        └─1:1─ remittance_orders    锁汇报价 → 订单
 ├─1:N─ remittance_orders             汇款订单
 │        ├─1:N─ yaband_material_requests   补件任务
 │        ├─1:1─ remittance_coupons         核销的优惠券
 │        ├─1:N─ support_tickets            关联工单
 │        └─1:N─ member_notifications       订单消息
 ├─1:N─ remittance_coupons            会员持有的优惠券
 ├─1:N─ member_notifications          站内消息
 ├─1:N─ member_push_devices           推送设备
 ├─1:N─ member_closure_requests       注销申请
 ├─1:N─ member_payout_account_drafts  收款资料草稿
 ├─1:N─ support_messages              客服会话消息
 ├─1:N─ support_tickets               客服工单
 ├─1:N─ support_read_cursors          客服已读游标
 ├─1:N─ sms_codes                     短信验证码
 └─1:N─ personal_access_tokens        访问令牌

remittance_rules ──N:1── remittance_rule_revisions   当前规则 → 版本快照
remittance_coupon_templates ──1:N── remittance_coupons
remittance_reconciliation_batches ──1:N── remittance_reconciliation_lines
push_reminder_plans ──1:N── push_reminder_sends ──1:N── push_reminder_deliveries
remit_agreement_versions / remit_agreement_drafts    协议（按 kind 区分）
```

## 2. 系统与鉴权

### 2.1 `users`

会员与平台员工共用。

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `id` | bigint PK | |
| `name` | string | 显示名 |
| `email` | string unique | 会员可能是内部生成值（`@mobile.invalid`、`@members.invalid`） |
| `username` | string(64) nullable unique | 后台专用登录名，会员资料接口不返回 |
| `phone_e164` | string(16) nullable unique | 西班牙手机号 `+34[67]xxxxxxxx` |
| `email_verified_at` | timestamp nullable | 未使用 |
| `password` | string | `hashed` cast |
| `remember_token` | string nullable | 未使用 |
| `is_platform_staff` | boolean default false | 员工标记 |
| `platform_role` | string(24) nullable | `operations` / `finance` / `support` / `read_only` / null（legacy） |
| `member_closed_at` | timestamp nullable | 非空表示会员已注销，禁止登录 |
| `created_at` / `updated_at` | timestamp | |

索引：`email` unique、`username` unique、`phone_e164` unique。

### 2.2 `personal_access_tokens`（Sanctum）

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `tokenable_type` / `tokenable_id` | 多态，指向 `users` |
| `name` | 令牌类型：`platform`、`remit-local`、`remit-local-sms`、`remit-test-sms` |
| `token` | SHA-256 哈希，unique |
| `abilities` | JSON；员工令牌存权限数组，会员令牌为空数组 |
| `last_used_at` | |
| `expires_at` | 会员 2 小时，员工 8 小时 |

### 2.3 `sms_codes`

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `id` | bigint PK | |
| `mobile_e164` | string(16) | 手机号 |
| `scene` | string(20) | 当前只有 `login` |
| `code_hash` | string(64) | `hash_hmac('sha256', code, APP_KEY)` |
| `attempts` | tinyint default 0 | 已尝试次数 |
| `expires_at` | timestamp | 默认 5 分钟后 |
| `sent_at` | timestamp | |
| `ip` | string(45) nullable | |
| `created_at` / `updated_at` | timestamp | |

唯一键：`(mobile_e164, scene)`；索引：`expires_at`。

### 2.4 `platform_role_audits`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `operator_id` / `target_id` | 操作人 / 目标员工，`nullOnDelete` |
| `operator_name` / `target_name` | 冗余姓名快照 |
| `before_role` / `after_role` | 角色变化 |
| `created_at` | |

### 2.5 框架表

| 表 | 用途 |
| --- | --- |
| `password_reset_tokens` | 未使用（无密码重置流程） |
| `sessions` | 未使用（无状态 Bearer） |
| `cache` / `cache_locks` | 缓存与并发锁（`CACHE_STORE=database` 时） |
| `jobs` / `job_batches` / `failed_jobs` | 队列 |

## 3. 规则与报价

### 3.1 `remittance_rules`

单行配置表，`key = 'quote'`。

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `id` | bigint PK | |
| `key` | string unique | 固定 `quote` |
| `settings` | json | 完整规则（见下） |
| `revision_id` | bigint nullable FK → `remittance_rule_revisions.id` | 当前版本 |
| `created_at` / `updated_at` | | |

`settings` 结构：

```json
{
  "base_fee_minor": 300,
  "first_order_free": true,
  "spread_basis_points": 100,
  "payment": {
    "sepa":     { "basis_points": 0, "notice": "...", "notice_enabled": true },
    "applePay": { "basis_points": 150, "notice": "...", "notice_enabled": true },
    "card":     { "basis_points": 200, "notice": "...", "notice_enabled": true }
  },
  "eta": {
    "wechat": {
      "threshold_minor": 50000,
      "below": "1-2 个工作日",
      "at_or_above": "当日到账",
      "bands": [
        { "from_minor": 10000, "until_minor": 50000, "label": "1-2 个工作日", "enabled": true }
      ]
    },
    "bank": { "...": "同上" }
  },
  "announcement": { "enabled": true, "text": "..." }
}
```

约束：

- `payment` 必须包含 `sepa` / `applePay` / `card` 三个键。
- `eta` 必须包含 `wechat` / `bank` 两个键。
- `bands` 同一渠道内**启用区间不能重叠**，`until_minor` 必须大于 `from_minor`；保存时按 `from_minor` 排序。
- `announcement` 只能通过「运营配置」接口修改，完整规则保存时会被保留。

### 3.2 `remittance_rule_revisions`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `staff_id` | 保存人，`nullOnDelete` |
| `staff_name` | 冗余姓名 |
| `settings` | json 快照 |
| `created_at` | 无 `updated_at`（`UPDATED_AT = null`） |

每次保存规则或运营配置都会追加一行，用于版本回溯与报价记录关联。

### 3.3 `remittance_quote_records`

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `id` | bigint PK | |
| `reference` | uuid unique | 报价编号，下单时使用 |
| `member_id` | FK → `users` cascade | |
| `revision_id` | FK → `remittance_rule_revisions` nullOnDelete | 试算时使用的规则版本 |
| `snapshot` | json | 完整试算结果 |
| `declaration` | text nullable | 用途声明，`encrypted:array` |
| `draft_saved_at` | timestamp nullable | 非空表示已保存为草稿 |
| `created_at` / `updated_at` | | |

索引：`(member_id, id)`、`(member_id, draft_saved_at, id)`。

`snapshot` 结构：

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
  "source_rate_ten_thousandths": 80600,
  "spread_basis_points": 100,
  "rule_revision_id": "12",
  "payment_method": "sepa",
  "payout_method": "wechat",
  "mode": "locked",
  "can_submit": true,
  "coupon_id": 7,
  "rate_source": "yaband_reference",
  "reference_rate_observed_at": 1764000000,
  "provider_lock_reference": "LOCK-xxx",
  "expires_at": 1764000300
}
```

`mode` 取值：

| 值 | 含义 | `can_submit` |
| --- | --- | --- |
| `locked` | 上游真实锁汇 | `true` |
| `local_estimate` | 本地规则试算（含参考汇率） | `false` |

## 4. 订单与资金

### 4.1 `remittance_orders`

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `id` | bigint PK | |
| `reference` | uuid unique | 本地订单号，同时作为上游 `order_id` |
| `member_id` | FK → `users` restrictOnDelete | |
| `quote_reference` | uuid nullable unique FK → `remittance_quote_records.reference` | 一报价一订单 |
| `quote_snapshot` | json nullable | 下单时的报价快照副本 |
| `declaration` | text nullable | 用途声明，`encrypted:array` |
| `provider_trade_id` | string(64) nullable unique | 雅本 `trade_id` |
| `white_label` | boolean | 机构 / 白标模式 |
| `principal_minor` | bigint | 汇款本金（欧分） |
| `income_code` | string(8) | 付款状态码 |
| `outgoing_code` | string(8) | 下发状态码 |
| `refund_code` | string(8) | 退款状态码 |
| `payment_request_id` | uuid nullable unique | 上游支付请求编号 |
| `payment_request_hash` | string(64) nullable | 支付参数 HMAC，用于幂等比对 |
| `payment_url` | text nullable | 付款链接，`encrypted` |
| `provider_checked_at` | timestamp nullable | 最近一次**成功核实**时间 |
| `provider_sync_attempted_at` | timestamp nullable indexed | 最近一次**尝试**查单时间（含失败） |
| `created_at` / `updated_at` | | |

索引：`reference` unique、`quote_reference` unique、`provider_trade_id` unique、`payment_request_id` unique、`(member_id, id)`、`provider_sync_attempted_at`。

初始状态：`income_code='02'`（待确认付款）、`outgoing_code='01'`、`refund_code='00'`。

### 4.2 `remittance_coupons`

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `id` | bigint PK | |
| `request_id` | uuid unique | 发放幂等键 |
| `issue_fingerprint` | char(64) | 发放参数指纹（sha256） |
| `member_id` | FK → `users` cascade nullable | 空表示未领取的兑换码 |
| `home_popup` | boolean default false | 首页弹窗投放 |
| `issued_by` / `revoked_by` | FK → `users` nullOnDelete | |
| `code` | string(32) nullable unique | 20 位随机兑换码 |
| `title` | string(80) | |
| `discount_bps` | smallint | 折扣基点；`10000` = 首单免基础费 |
| `template_id` | FK → `remittance_coupon_templates` nullable | |
| `payout_method` | string(12) nullable | `wechat` / `bank`，空表示通用 |
| `expires_at` | timestamp | |
| `claimed_at` | timestamp nullable | 领取时间 |
| `revoked_at` | timestamp nullable | 撤销时间 |
| `order_reference` | uuid nullable unique FK → `remittance_orders` | 已被订单占用 |
| `redeemed_at` | timestamp nullable | 已核销 |
| `created_at` / `updated_at` | | |

索引：`(member_id, id)`、`(member_id, home_popup, claimed_at, id)`。

### 4.3 `remittance_coupon_templates`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `title` | string(80) |
| `discount_bps` | smallint |
| `valid_days` | smallint（1–365） |
| `payout_method` | string(12) nullable |
| `enabled` | boolean |
| `created_at` / `updated_at` | |

### 4.4 `remittance_reconciliation_batches`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `settlement_date` | date，索引 |
| `filename` | string(180) |
| `digest` | char(64) unique，`sha256(settlement_date + entries)` |
| `imported_by` | FK → `users` nullOnDelete |
| `created_at` / `updated_at` | |

### 4.5 `remittance_reconciliation_lines`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `batch_id` | FK → batches restrictOnDelete |
| `order_reference` | uuid（不设外键，允许缺失订单） |
| `imported_minor` | bigint，CSV 中的金额 |
| `expected_minor` | bigint nullable，本地订单本金 |
| `imported_status` | string(12) nullable |
| `expected_status` | string(12) nullable |
| `result` | string(16)：`matched` / `amount` / `status` / `amount_status` / `missing` |
| `reviewed_by` | FK → `users` nullOnDelete |
| `review_note` | string(300) nullable |
| `reviewed_at` | timestamp nullable |

唯一键：`(batch_id, order_reference)`；索引：`(order_reference, batch_id)`。

## 5. 上游身份与补件

### 5.1 `yaband_remit_members`

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `id` | bigint PK | |
| `member_id` | FK → `users` unique cascade | 一会员一绑定 |
| `create_request_id` | uuid unique | 开户幂等键，首次生成后固定 |
| `uid` | string(64) nullable unique | 雅本用户编号 |
| `external_uid` | string(64) nullable | 创建身份时提交的外部编号（`{prefix}-{memberId}`） |
| `statuses` | json nullable | 最近一次 KYC 状态快照 |
| `created_at` / `updated_at` | | |

`statuses` 结构：

```json
{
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

### 5.2 `yaband_material_requests`

主键为 `reference`（uuid，非自增）。

| 字段 | 说明 |
| --- | --- |
| `reference` | uuid PK |
| `member_id` | FK → `users` restrictOnDelete |
| `order_reference` | uuid nullable FK → orders.reference restrictOnDelete |
| `question_id` | string(200) unique，上游 qno |
| `instruction` | text，问卷正文 |
| `deadline_at` | timestamp |
| `status` | string(4) default `6001` |
| `submission_id` | uuid nullable，提交幂等键 |
| `submission_hash` | string(64) nullable，提交内容摘要 |
| `created_at` / `updated_at` | |

### 5.3 `member_payout_account_drafts`

| 字段 | 说明 |
| --- | --- |
| `reference` | uuid PK |
| `member_id` | FK → `users` |
| `payout_method` | string(10)：`bank` / `wechat` |
| `details` | text，`encrypted:array`，含 `first_name` / `last_name` / `account` |
| `revision` | uuid，乐观锁 |
| `created_at` / `updated_at` | |

索引：`(member_id, updated_at)`。

## 6. 协议

### 6.1 `remit_agreement_versions`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `kind` | string(16)，`terms` / `privacy`，索引 |
| `body` | mediumText，纯文本 |
| `published_by` | bigint（不设外键，保留历史） |
| `published_at` | timestamp |

只追加，不更新、不删除。

### 6.2 `remit_agreement_drafts`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `kind` | string(16) unique |
| `body` | mediumText |
| `revision` | uuid，乐观锁 |
| `updated_by` | FK → `users` |
| `created_at` / `updated_at` | |

## 7. 通知与推送

### 7.1 `member_notifications`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `member_id` | FK → `users` cascade |
| `sender_id` | FK → `users` nullOnDelete，空表示系统消息 |
| `request_id` | uuid unique，幂等键 |
| `title` | string(80) |
| `body` | string(500) |
| `support_ticket_id` | FK → `support_tickets` nullOnDelete |
| `order_reference` | uuid nullable FK → orders.reference nullOnDelete |
| `material_reference` | uuid nullable FK → material_requests.reference nullOnDelete |
| `read_at` | timestamp nullable |
| `created_at` | 无 `updated_at` |

索引：`(member_id, id)`、`(member_id, read_at, id)`。

### 7.2 `member_push_devices`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `client_hash` | char(64) unique，`sha256(cid)` |
| `token_id` | FK → `personal_access_tokens` unique cascade |
| `member_id` | FK → `users` cascade |
| `client_id` | text，`encrypted`，UniPush 客户端标识 |
| `created_at` / `updated_at` | |

### 7.3 `push_reminder_plans`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `name` | string(80)，计划名 |
| `title` / `body` | 消息标题 / 正文 |
| `send_time` | string(5)，`HH:MM` |
| `timezone` | string(64)，IANA 时区 |
| `status` | string(12)：`draft` / `active` / `paused` |
| `active_from` | timestamp nullable，启用时刻 |
| `created_at` / `updated_at` | |

### 7.4 `push_reminder_sends`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `plan_id` | FK → plans restrictOnDelete |
| `plan_name` | string(80)，快照 |
| `member_id` | FK → `users` cascade |
| `notice_id` | FK → `member_notifications` unique cascade |
| `push_status` | string(16)：`preparing` / `processed` / `no_device` / `disabled` / `dispatch_failed` |
| `created_at` | |

唯一键：`(plan_id, member_id)`。

### 7.5 `push_reminder_deliveries`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `send_id` | FK → sends cascade |
| `device_id` / `token_id` | 设备与会话标识（不设外键） |
| `status` | string(16)：`preparing` / `accepted` / `failed` / `skipped` |
| `created_at` / `updated_at` | |

唯一键：`(send_id, device_id, token_id)`。

## 8. 客服

### 8.1 `support_messages`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `member_id` | FK → `users` cascade |
| `sender_id` | FK → `users` cascade |
| `client_id` | uuid |
| `body` | string(500) |
| `created_at` | 无 `updated_at` |

唯一键：`(member_id, sender_id, client_id)`；索引：`(member_id, id)`。

`sender_id == member_id` 判定为会员消息，否则为客服消息。

### 8.2 `support_read_cursors`

| 字段 | 说明 |
| --- | --- |
| `member_id` | FK → `users` cascade |
| `side` | string(6)：`member` / `staff` |
| `last_read_id` | bigint |

主键：`(member_id, side)`。

### 8.3 `support_tickets`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `member_id` | FK → `users` cascade |
| `client_id` | uuid，幂等键 |
| `subject` | string(80) |
| `body` | string(500) |
| `status` | string(20)：`open` / `processing` / `resolved` |
| `order_reference` | uuid nullable FK → orders.reference restrictOnDelete |
| `version` | int default 0，乐观锁 |
| `created_at` / `updated_at` | |

唯一键：`(member_id, client_id)`；索引：`(member_id, id)`、`(status, id)`。

### 8.4 `support_ticket_updates`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `ticket_id` | FK → tickets cascade |
| `staff_id` | FK → `users` nullOnDelete |
| `client_id` | uuid |
| `version` | int |
| `status` | string(20) |
| `reply` | string(500) |
| `created_at` | |

唯一键：`(ticket_id, version)`、`(ticket_id, client_id)`。

## 9. 注销

### 9.1 `member_closure_requests`

| 字段 | 说明 |
| --- | --- |
| `id` | PK |
| `member_id` | FK → `users` restrictOnDelete |
| `status` | string(24)：`pending` / `approved` / `rejected` |
| `reason` | string(300) nullable，会员填写 |
| `reviewed_by` | FK → `users` nullOnDelete |
| `review_note` | string(300) nullable |
| `reviewed_at` | timestamp nullable |
| `execution_status` | string(32) default `not_started`：`not_started` / `processing` / `pending_confirmation` / `completed` |
| `execution_request_id` | uuid nullable unique，首次执行时固定 |
| `execution_uid` | string(64) nullable，执行时的上游 UID 快照 |
| `execution_note` | string(300) nullable |
| `execution_started_at` | timestamp nullable |
| `executed_at` | timestamp nullable |
| `executed_by` | FK → `users` nullOnDelete |
| `last_checked_at` | timestamp nullable |
| `last_checked_by` | FK → `users` nullOnDelete |
| `created_at` / `updated_at` | |

索引：`(member_id, id)`、`(status, id)`。

## 10. 字段加密清单

使用 Laravel `Crypt`（AES-256-CBC，密钥来自 `APP_KEY`）：

| 表.字段 | Cast | 内容 |
| --- | --- | --- |
| `remittance_orders.payment_url` | `encrypted` | 上游付款链接 |
| `remittance_orders.declaration` | `encrypted:array` | 用途声明 |
| `remittance_quote_records.declaration` | `encrypted:array` | 用途声明 |
| `member_payout_account_drafts.details` | `encrypted:array` | 收款姓名与账号 |
| `member_push_devices.client_id` | `encrypted` | UniPush cid |

> 更换 `APP_KEY` 会导致以上字段无法解密，必须同时迁移数据或保留旧密钥。

## 11. 迁移顺序要点

- `2026_11_14_000008` 给 `remittance_rules` 加 `revision_id`，因此 `remittance_rule_revisions` 必须已存在（`000002`）。
- `2026_11_14_000017` 把 `remittance_orders.provider_trade_id` 改为可空并加 `quote_reference`。
- `2026_11_14_000022` 为 `push_reminder_sends` 回填 `plan_name` 后改为非空。
- `2026_11_24_000002` 把 `yaband_material_requests.instruction` 改为 `text`，回滚前会检查是否存在超长正文。
- `2026_11_24_000003` 增加加密字段与收款草稿表，回滚前会检查是否存在数据。
