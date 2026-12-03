# 后台与权限

## 1. 职责

- 员工角色与权限的分配、撤销与审计。
- 会员信息查询（脱敏）。
- 操作审计时间线（跨模块汇总）。
- 经营仪表盘与异常统计。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Permission/PlatformRoles` | 角色 → 能力映射、管理员判定、`allows()` |
| `Permission/RemittancePermission` | 12 个权限常量 |
| `Service/System/PlatformRoleService` | 员工列表、角色分配、角色审计 |
| `Service/System/PlatformMemberService` | 会员查询 |
| `Service/System/PlatformAuditService` | 审计时间线 |
| `Service/Remittance/RemittanceDashboardService` | 仪表盘 |
| `Middleware/RequirePlatformPermission` | 路由级权限校验 |
| `Controller/Admin/Platform/SessionController` | 登录、菜单、权限 |

## 3. 权限常量

| 常量 | 值 |
| --- | --- |
| `MANAGE_RECONCILIATION` | `remit:reconciliation:manage` |
| `MANAGE_CLOSURES` | `remit:closures:manage` |
| `MANAGE_PUSH_PLANS` | `remit:push-plans:manage` |
| `MANAGE_RULES` | `remit:rules:manage` |
| `SUPPORT` | `remit:support:reply` |
| `VIEW_MEMBERS` | `remit:members:view` |
| `VIEW_ORDERS` | `remit:orders:view` |
| `SYNC_ORDERS` | `remit:orders:sync` |
| `MANAGE_MATERIALS` | `remit:materials:manage` |
| `SEND_NOTIFICATION` | `remit:notifications:send` |
| `MANAGE_COUPONS` | `remit:coupons:manage` |
| `VIEW_STATUS_REASONS` | `remit:status-reasons:view` |
| `PlatformRoles::MANAGE_ACCESS` | `remit:staff:manage` |

## 4. 角色分配

### 4.1 可分配角色

`PlatformRoles::ASSIGNABLE = ['operations', 'support', 'read_only', 'finance']`

`administrator` 不在列表中，只能由 `REMIT_PLATFORM_ADMIN_EMAILS` 授予。

### 4.2 分配（`assign()`）

事务内：

```
1. users->lockStaff(id)                      // 员工行锁
2. 不存在 → 404
3. PlatformRoles::administrator(target) → 409「管理员角色由部署配置管理」
4. 若角色变化：
   a. saveStaffRole(target, role)            // 更新 platform_role + 删除所有 platform 令牌
   b. recordRoleChange(operator, target, before, after)
5. 返回 {id, role}
```

角色未变化时不写库、不删令牌。

### 4.3 角色列表

`GET /admin/remittance/staff` 返回 `{id, name, email, role}`，其中 `role`：

- 管理员 → `administrator`
- 已分配 → `platform_role`
- 未分配 → `legacy`

### 4.4 角色审计

`GET /admin/remittance/staff/role-audits` 返回 `{id, operator_name, target_name, before_role, after_role, created_at}`，按 ID 倒序。

## 5. 会员查询

`GET /admin/remittance/members?keyword=`

### 5.1 搜索规则

| `keyword` | 行为 |
| --- | --- |
| 纯数字 | 按 `id` 精确匹配（`min_range: 1`） |
| 其他非空 | `name` / `email` / `phone_e164` 模糊匹配（不区分大小写） |
| 空 | 返回全部 |

模糊匹配使用 `LIKE` 并转义 `!`、`%`、`_`，配合 `ESCAPE '!'`，防止通配符注入。

### 5.2 输出

```json
{
  "id": "12",
  "name": "会员 5678",
  "email": "user@example.com",
  "masked_phone": "+34 ••••• 5678",
  "kyc_registered": true,
  "kyc_code": "5004",
  "created_at": "..."
}
```

- 内部生成的邮箱（`@mobile.invalid`、`test-sms-*@members.invalid`）返回 `null`。
- 手机号只保留后四位。
- `kyc_registered` 表示是否已有上游 `uid`。

只查 `is_platform_staff = false`，员工不会出现在会员列表。

## 6. 操作审计

`GET /admin/remittance/audit?action=`

### 6.1 数据来源

审计是**7 个来源的实时 UNION**，不写独立审计表：

| `action` | 来源表 | 操作人 | 时间 |
| --- | --- | --- | --- |
| `rules_saved` | `remittance_rule_revisions` | `staff_id` | `created_at` |
| `role_changed` | `platform_role_audits` | `operator_id` | `created_at` |
| `coupon_issued` | `remittance_coupons` | `issued_by` | `created_at` |
| `coupon_revoked` | `remittance_coupons` | `revoked_by` | `revoked_at` |
| `notice_sent` | `member_notifications` | `sender_id` | `created_at` |
| `reconciliation_imported` | `remittance_reconciliation_batches` | `imported_by` | `created_at` |
| `reconciliation_reviewed` | `remittance_reconciliation_lines` | `reviewed_by` | `reviewed_at` |

### 6.2 输出

```json
{
  "action": "rules_saved",
  "reference_id": "12",
  "operator_id": "1",
  "operator_name": "平台管理员",
  "occurred_at": "..."
}
```

按 `occurred_at DESC, action ASC, reference_id DESC` 排序，每页 20 条。

`reference_id` 指向对应业务记录，详细变更需到相应模块查看。

### 6.3 设计取舍

- **不建独立审计表**：避免双写不一致；业务表本身已含操作人与时间。
- **只做索引**：审计视图用于发现异常与追溯，不承担合规存证职责。
- **操作人可能为空**：历史数据或系统动作导致 `operator_id = null`。

## 7. 经营仪表盘

`GET /admin/remittance/dashboard?days=7`

### 7.1 时间窗口

```php
$today = now('Europe/Madrid')->startOfDay();
$start = $today->copy()->subDays($days - 1);
$end   = $today->copy()->addDay();
```

按**马德里自然日**切分，再转换为应用时区（默认 UTC）做区间查询。每个自然日一个窗口。

### 7.2 指标

| 指标 | 条件 |
| --- | --- |
| `order_count` | 窗口内全部订单 |
| `paid_count` | `income_code = '00'` |
| `paid_principal_minor` | `income_code = '00'` 的本金合计 |
| `paid_out_count` | `income_code='00' AND outgoing_code='05' AND refund_code='00'` |
| `refunded_count` | `refund_code = '04'` |

### 7.3 异常

| 指标 | 条件 |
| --- | --- |
| `payment_failed_count` | `refund_code='00' AND income_code IN ('05','06','07','08')` |
| `payout_failed_count` | `refund_code='00' AND income_code='00' AND outgoing_code IN ('03','06','07')` |
| `refund_failed_count` | `refund_code IN ('05','06')` |

### 7.4 趋势与最近订单

- `trend`：按自然日返回 `{date, order_count, paid_out_count}`。
- `recent`：窗口内最近 10 笔，返回 `{reference, principal_minor, status_label, created_at}`。

### 7.5 实现要点

单条 SQL 用 `CASE WHEN created_at < ? THEN ?` 动态构造日期分桶，绑定参数按天展开，避免 N 次查询。

## 8. 菜单生成

菜单在 `SessionController::menus()` 内静态定义，按权限过滤。新增后台页面时需要同步修改：

1. `SessionController` 的 `$groups` 数组。
2. `routes/api.php` 的路由与中间件。
3. 前端 `../admin` 的路由与组件。

## 9. 关键规则

1. **权限双重校验**：路由中间件 + `PlatformRoles::allows()` 内的当前角色比对。
2. **角色变更即踢线**：删除所有 `platform` 令牌。
3. **管理员不可分配**：接口层拒绝。
4. **员工不进入会员视图**：所有会员查询带 `is_platform_staff = false`。
5. **审计只读**：无写入接口，数据来自业务表。
6. **仪表盘按业务时区**：马德里自然日，避免跨时区统计偏差。

## 10. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 员工不存在 | 404 | 404 |
| 管理员角色由部署配置管理 | 409 | 409 |
| 无权限 | 403 | 403 |
| 参数不合法 | 400 | 400 |
