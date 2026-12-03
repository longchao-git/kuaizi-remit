# 业务模块说明

按业务域拆分，每个模块说明「负责什么、由哪些类实现、关键规则、与谁协作」。

| 模块 | 文档 | 核心类 | 主要表 |
| --- | --- | --- | --- |
| 会员会话与认证 | [01-auth.md](01-auth.md) | `MemberSessionService`、`PlatformSessionService`、`TestSmsLogin` | `users`、`personal_access_tokens` |
| 实名认证与补件 | [02-kyc.md](02-kyc.md) | `MemberKycService`、`MemberMaterialService`、`MemberMaterialNoticeService` | `yaband_remit_members`、`yaband_material_requests` |
| 报价与汇率规则 | [03-quote.md](03-quote.md) | `RemittanceRuleService`、`MemberQuoteService`、`QuoteCalculator`、`YabandReferenceRateService` | `remittance_rules`、`remittance_rule_revisions`、`remittance_quote_records` |
| 下单与订单 | [04-order.md](04-order.md) | `MemberCheckoutService`、`RemittanceOrderService`、`RemittanceOrderSyncService`、`MemberDraftService`、`MemberPayoutAccountDraftService` | `remittance_orders`、`member_payout_account_drafts` |
| 雅本对接层 | [05-yaband.md](05-yaband.md) | `YabandTransport`、`YabandRemitClient`、签名 / 验签 / 字段表 | — |
| 优惠券 | [06-coupon.md](06-coupon.md) | `RemittanceCouponService` | `remittance_coupons`、`remittance_coupon_templates` |
| 站内消息与推送 | [07-notification.md](07-notification.md) | `MemberNotificationService`、`MemberPushService`、`PushReminderService`、`SendMemberPush` | `member_notifications`、`member_push_devices`、`push_reminder_*` |
| 客服 | [08-support.md](08-support.md) | `SupportMessageService`、`SupportTicketService` | `support_messages`、`support_tickets`、`support_ticket_updates`、`support_read_cursors` |
| 协议管理 | [09-agreement.md](09-agreement.md) | `AgreementService` | `remit_agreement_versions`、`remit_agreement_drafts` |
| 账号注销 | [10-closure.md](10-closure.md) | `MemberClosureService`、`MemberClosureExecutionService` | `member_closure_requests`、`users.member_closed_at` |
| 对账与结算 | [11-reconciliation.md](11-reconciliation.md) | `ReconciliationService`、`ReconciliationCsv` | `remittance_reconciliation_*` |
| 后台与权限 | [12-platform.md](12-platform.md) | `PlatformRoles`、`PlatformMemberService`、`PlatformRoleService`、`PlatformAuditService`、`RemittanceDashboardService` | `platform_role_audits` |
| 短信验证码 | [13-sms.md](13-sms.md) | `SmsCodeService`、`SmsChannel`、`LogSmsChannel`、`NullSmsChannel` | `sms_codes` |

## 模块依赖关系

```
auth ──> sms
  │
  ├──> kyc ──> yaband
  │      │
  │      └──> notification（认证结果、补件提醒）
  │
  ├──> quote ──> yaband（锁汇 / 参考汇率）
  │      │
  │      └──> coupon（折扣）
  │
  ├──> order ──> quote
  │      │  ├──> coupon（占用与核销）
  │      │  ├──> yaband（下单与查单）
  │      │  ├──> notification（状态变化）
  │      │  └──> closure（下单资金门禁）
  │
  ├──> notification ──> support（工单回复）
  │                 └──> order / material（关联跳转）
  │
  ├──> support
  ├──> agreement
  ├──> closure ──> order（未结清检查）、yaband（停用）
  └──> reconciliation ──> order（金额与状态比对）

platform ──> 全部模块（只读或管理）
```

## 阅读顺序建议

1. 先读 [01-auth.md](01-auth.md) 理解令牌与角色。
2. 再读 [03-quote.md](03-quote.md) 与 [04-order.md](04-order.md) 理解资金主链路。
3. [05-yaband.md](05-yaband.md) 解释上游的所有校验约束。
4. 其余模块按需查阅。
