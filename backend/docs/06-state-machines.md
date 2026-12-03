# 状态码与状态机

## 1. 订单状态（三码模型）

订单的资金状态由三个**独立**的上游状态码表示，不合并为单一枚举：

| 字段 | 含义 | 取值 |
| --- | --- | --- |
| `income_code` | 付款（入账）状态 | `00`–`08` |
| `outgoing_code` | 下发状态 | `01`–`07` |
| `refund_code` | 退款状态 | `00`–`07` |

`RemittanceOrderService::supportedState()` 只接受上表范围；任一码超出范围时**不落库**，返回 502「无法识别雅本返回的订单状态，请查询核实」。

初始值：`income_code='02'`、`outgoing_code='01'`、`refund_code='00'`。

### 1.1 面向会员的展示标签

`RemittanceOrderService::statusLabel()` 按以下优先级匹配（自上而下，先命中先返回）：

| 条件 | 标签 |
| --- | --- |
| 状态码超出支持范围 | 等待核对状态 |
| `refund_code = '04'` | 已退款 |
| `refund_code ∈ {01,02,03}` | 退款处理中 |
| `refund_code ∈ {05,06}` | 退款异常 |
| `refund_code = '07'` | 退款已取消 |
| `outgoing_code = '05'` 且 `income_code = '00'` | 已下发 |
| `outgoing_code ∈ {03,06,07}` 且 `income_code = '00'` | 下发异常 |
| `income_code = '00'` | 已付款，汇款处理中 |
| `income_code = '04'` | 付款审核中 |
| `income_code ∈ {05,06,07,08}` | 付款未完成 |
| `income_code ∈ {01,02,03}` | 待确认付款 |
| 其他 | 等待核对状态 |

设计要点：**退款状态优先于付款与下发状态**，因此退款中的订单不会显示为「已下发」。

### 1.2 后台筛选口径

`RemittanceOrderRepository::STAFF_STATES`：

| 筛选项 | SQL 条件 |
| --- | --- |
| `pending_payment` | `refund_code='00' AND income_code IN ('01','02','03','04')` |
| `processing` | `refund_code='00' AND income_code='00' AND outgoing_code NOT IN ('03','05','06','07')` |
| `paid_out` | `refund_code='00' AND income_code='00' AND outgoing_code='05'` |
| `refunding` | `refund_code IN ('01','02','03')` |
| `refunded` | `refund_code='04'` |
| `exception` | `refund_code IN ('05','06') OR (refund_code='00' AND (income_code IN ('05','06','07','08') OR (income_code='00' AND outgoing_code IN ('03','06','07'))))` |

### 1.3 对账口径

`ReconciliationService::orderStatus()` 把三码压缩为对账枚举：

| 条件 | 值 |
| --- | --- |
| `refund_code='04'` | `refunded` |
| `refund_code ∈ {01,02,03}` | `refunding` |
| `refund_code ∈ {05,06}` | `refund_failed` |
| `refund_code ≠ '00'` | `unknown` |
| `income='00' AND outgoing='05'` | `paid_out` |
| `income='00' AND outgoing ∈ {03,06,07}` | `failed` |
| `income='00'` | `paid` |
| `income ∈ {05,06,07,08}` | `failed` |
| `income ∈ {01,02,03,04}` | `pending` |
| 其他 | `unknown` |

### 1.4 业务资格判定

| 方法 | 条件 | 用途 |
| --- | --- | --- |
| `hasPaidOrPending()` | `NOT IN income(05,06,07,08)` 或 `refund_code ≠ '00'` | 首单券资格、首单提醒排除 |
| `hasUnsettled()` | `refund_code NOT IN ('00','04')` 或 (`refund_code='00'` 且 `income NOT IN (05,06,07,08)` 且 (`income≠'00'` 或 `outgoing≠'05'`)) | 注销审核 / 执行的资金门禁 |

### 1.5 状态迁移触发

| 迁移 | 触发点 |
| --- | --- |
| 初始 `02/01/00` | `RemittanceOrderRepository::reserve()` |
| 任意状态 | `refresh()`（后台/会员主动查单）、`refreshNotified()`（交易回调）、`refreshIfDue()`（补偿任务） |

**没有任何本地代码直接写入状态码**，全部经由 `saveProviderState()`，且必须先通过订单号、交易号、UID、金额、币种五项核对。

---

## 2. KYC 状态

上游返回 5 个状态码，`YabandKycStatus::fromQuery()` 解析为派生布尔值。

| 字段 | 关键值 | 含义 |
| --- | --- | --- |
| `user_status_code` | `1001` | 账户正常 |
| | `1002` | 账户已停用（注销核实依据） |
| `remit_status_code` | `4001` | 汇款功能已开通 |
| `kyc_status_code` | `5001`、`5003` | 可发起 / 可重新发起 IDV |
| | `5004` | KYC 已通过 |
| `idv_status_code` | `2006`、`2010` | 可提交身份资料 |
| | `2002`、`2008` | 身份验证失效 |
| | `2005`、`2007`、`2009` | 身份验证未通过 |
| `profile_status_code` | `3002` | 资料已批准 |
| | `3003` | 资料未获批准 |
| | `3004` | 证件已过期 |

派生规则：

| 派生字段 | 条件 |
| --- | --- |
| `can_start_idv` | `kyc_status_code ∈ {5001, 5003}` |
| `can_submit_profile` | `idv_status_code ∈ {2006, 2010}` 且 `kyc_status_code ≠ 5004` 且 `profile_status_code ≠ 3002` |
| `kyc_passed` | `kyc_status_code = 5004` |
| `remittance_enabled` | `user_status_code = 1001` 且 `remit_status_code = 4001` |

`guidance` 文案（只使用固定话术，不转发上游自由文本）：

| 条件 | 文案 |
| --- | --- |
| `kyc_status_code = 5004` | `null` |
| `profile_status_code = 3004` | 证件已过期，请更新身份资料并查询认证进度。 |
| `profile_status_code = 3003` | 身份资料未获批准，请核对证件信息与居住地址，仍无法提交时请联系客服。 |
| `idv_status_code ∈ {2002, 2008}` | 身份验证已失效，请重新完成身份验证。 |
| `idv_status_code ∈ {2005, 2007, 2009}` | 请核对证件有效期与个人资料，重新完成身份验证；仍未通过时请联系客服。 |
| `profile_status_code = 3002` | 身份资料已批准，请查询完整认证进度。 |

「资料需更新」判定（用于发送提醒，只发一次）：

```
kyc_status_code = 5003 AND remit_status_code = 4002 AND idv_status_code = 2002
```

### 下单前置条件

`MemberCheckoutService::submit()` 要求绑定状态同时满足：

- `uid` 非空
- `statuses.kyc_passed === true`
- `statuses.remittance_enabled === true`

---

## 3. 补件任务状态

| 状态 | 含义 | 可提交 |
| --- | --- | --- |
| `6001` | 待提交 | 是（且 `deadline_at > now`） |
| `6002` | 已完成 | 否 |
| `6003` | 已过期 | 否 |

展示时的派生规则：`status='6001'` 且 `deadline_at <= now` 时对外显示为 `6003`。

上游错误码映射：

| 上游码 | 落库状态 | 返回 |
| --- | --- | --- |
| `-1032` | `6003` | 409「雅本补件任务已过期」 |
| `-1033` | `6002` | 409「雅本补件任务已完成，请刷新查看」 |
| 响应 `qno_status_code='6002'` | `6002` | 200 |
| 响应 `qno_status_code='6003'` | `6003` | 409 |

---

## 4. 注销状态机

### 4.1 审核状态 `status`

```
pending ──审核通过──> approved
   │
   └──审核拒绝──> rejected ──会员重新提交──> pending（新建一行）
```

- 会员提交时若已存在非 `rejected` 的申请，直接返回原申请。
- 审核通过前检查 `hasUnsettled()`，有未结清订单则 409。

### 4.2 执行状态 `execution_status`

```
not_started ──execute()──> processing ──上游确认 inactive──> completed
                                │
                                └──上游异常/未确认──> pending_confirmation
                                                            │
                                            verify() 确认 ──> completed
```

| 状态 | 含义 | 后续动作 |
| --- | --- | --- |
| `not_started` | 未执行 | 可 `execute` |
| `processing` | 已发出注销请求，结果未知 | 只能 `verify` |
| `pending_confirmation` | 明确未确认，等待核实 | 只能 `verify` |
| `completed` | 已完成，本地登录已关闭 | 幂等返回成功 |

关键约束：

- `execution_request_id` 首次执行时生成后**永不改变**，防止重复注销。
- `verify()` 只查询上游，不重发注销请求。
- 只有上游 `user_status_code = 1002` 才允许关闭本地登录。
- 专用回归测试账号（`TestSmsLogin::allowsMember()`）拒绝注销（403）。

---

## 5. 优惠券状态

展示状态由字段推导（`RemittanceCouponService::format()`），优先级自上而下：

| 条件 | `status` |
| --- | --- |
| `redeemed_at ≠ null` | `redeemed` |
| `order_reference ≠ null` | `reserved` |
| `revoked_at ≠ null` | `revoked` |
| `expires_at <= now` | `expired` |
| `member_id = null` | `unclaimed` |
| `home_popup = true` 且 `claimed_at = null` | `pending_claim` |
| 其他 | `available` |

### 5.1 生命周期

```
[发放]
  delivery=code        → member_id=null, code=20位随机, status=unclaimed
  delivery=direct      → member_id=会员,   status=available
  delivery=home_popup  → member_id=会员,   claimed_at=null, status=pending_claim
        │
        ├─ 会员领取（code / home_popup） → claimed_at=now, status=available
        │
        ├─ 试算引用 coupon_id → 仅校验，不占用
        │
        ├─ 下单 reserve() → order_reference=订单号, status=reserved
        │       │
        │       ├─ income='00' 或 refund ∈ {01,02,03,04} → redeemed_at=now, status=redeemed
        │       └─ income ∈ {05,06,07,08} 且 refund='00' → order_reference=null，释放回 available
        │
        └─ 员工撤销 → revoked_at=now, status=revoked（已关联订单时拒绝）
```

### 5.2 特殊券种

| `discount_bps` | `coupon_type` | 规则 |
| --- | --- | --- |
| `10000` | `first_order_free` | 仅首笔汇款可用；已存在「已付款或待付款」订单时拒绝；同一会员同时只能有一张被订单占用 |
| 其他（1–9999） | `discount` | 按比例抵扣基础手续费 |

---

## 6. 对账结果

| `result` | 含义 |
| --- | --- |
| `matched` | 金额与状态一致 |
| `amount` | 仅金额不一致 |
| `status` | 仅状态不一致 |
| `amount_status` | 金额与状态都不一致 |
| `missing` | 本地找不到该订单 |

批次统计派生字段：`line_count`、`matched_count = line_count - difference_count`、`difference_count`、`pending_count`（差异且未复核）。

复核规则：`matched` 或已有 `reviewed_at` 的明细不允许再次复核（409）。

---

## 7. 推送状态

### 7.1 `push_reminder_sends.push_status`

| 值 | 含义 |
| --- | --- |
| `preparing` | 初始值 |
| `processed` | 已分发到至少一个设备 |
| `no_device` | 会员无有效设备 |
| `disabled` | 推送功能未开启 |
| `dispatch_failed` | 分发异常 |

### 7.2 `push_reminder_deliveries.status`

| 值 | 含义 |
| --- | --- |
| `preparing` | 待投递 |
| `accepted` | 转发服务已接受 |
| `failed` | 任务失败（`failed()` 回调或分发异常） |
| `skipped` | 跳过（功能关闭、消息已读、超过 1 小时、设备失效） |

---

## 8. 员工角色

| 角色 | 说明 |
| --- | --- |
| `administrator` | 由 `REMIT_PLATFORM_ADMIN_EMAILS` 决定，不可通过接口分配 |
| `operations` | 运营 |
| `finance` | 财务 |
| `support` | 客服 |
| `read_only` | 只读 |
| `legacy`（`platform_role = null`） | 未分配角色的存量员工，保留运营 + 客服权限 |

角色权限矩阵见 [07-security.md](07-security.md#3-权限矩阵)。

---

## 9. 报价模式

| `mode` | `can_submit` | 触发条件 |
| --- | --- | --- |
| `locked` | `true` | 容器已绑定 `YabandRateLock` 且上游锁汇成功 |
| `local_estimate` | `false` | 未绑定 `YabandRateLock`（使用参考汇率或本地配置汇率） |

只有 `locked` 报价能下单；`local_estimate` 只能保存为草稿。
