# 安全设计

## 1. 鉴权链路

系统只有一套认证机制：**Laravel Sanctum 个人访问令牌**（Bearer）。不使用 Cookie、Session 或 CSRF。

```
Authorization: Bearer {id}|{plainTextToken}
        │
        ▼
auth:sanctum ──> PersonalAccessToken 查找 + 哈希比对
        │
        ▼
Sanctum::authenticateAccessTokensUsing()   ← AppServiceProvider::boot()
        │   自定义二次校验（见 1.2）
        ▼
RequireMemberToken / RequirePlatformPermission
        │
        ▼
Controller
```

### 1.1 令牌类型

| `name` | 使用者 | 有效期 | `abilities` |
| --- | --- | --- | --- |
| `platform` | 平台员工 | 8 小时 | 该员工角色的权限数组 |
| `remit-local` | 本地联调会员 | 2 小时 | `[]` |
| `remit-local-sms` | 本地短信登录会员 | 2 小时 | `[]` |
| `remit-test-sms` | 沙箱测试会员 | 2 小时 | `[]` |

### 1.2 每次请求的令牌复验

`AppServiceProvider::boot()` 注册的闭包在**每个请求**执行：

| 条件 | 结果 |
| --- | --- |
| 令牌本身无效 / 过期 | 拒绝 |
| 令牌持有人是会员且 `member_closed_at ≠ null` | 拒绝（注销后立即失效） |
| `name = 'platform'` 且持有人非员工 | 拒绝 |
| `name = 'platform'` 且 `abilities = ['*']` 但员工已分配角色 | 拒绝 |
| `name = 'platform'` 且令牌权限不是当前角色权限的子集 | 拒绝（角色变更后旧令牌失效） |
| `name = 'remit-local-sms'` 且本地短信登录已关闭 | 拒绝 |
| `name = 'remit-local-sms'` 且持有人无手机号 | 拒绝 |
| `name = 'remit-test-sms'` 且测试登录配置已关闭或号码不匹配 | 拒绝 |
| `name = 'remit-local'` 且配置邮箱为空或不匹配 | 拒绝 |

效果：**关闭测试配置后，已签发的测试令牌立即失效**，无需等待过期。

### 1.3 会员令牌中间件

`RequireMemberToken`：

1. 要求 `$user instanceof User && ! $user->is_platform_staff`。
2. 要求 `currentAccessToken()` 是 `PersonalAccessToken` 且 `name ≠ 'platform'`。
3. 若令牌是 `remit-test-sms`，额外拦截写操作：
   - `POST app/kyc/idv`
   - `POST app/kyc/profile`
   - `POST app/remittance/quotes`
   - `POST app/remittance/orders`
   - 任意 `app/remittance/materials/*`
   - `GET app/remittance/payout-accounts`

   以上返回 403「测试账号暂不支持实名认证或真实资金操作」。

### 1.4 后台权限中间件

`RequirePlatformPermission:remit:xxx` 要求：

```php
$token instanceof PersonalAccessToken
    && $token->name === 'platform'
    && $token->can($permission)
    && in_array($permission, PlatformRoles::abilities($user), true)
```

第三项是关键：即使令牌里残留旧权限，只要当前角色不再包含该权限，请求依然被拒绝。

## 2. 角色与能力

### 2.1 管理员判定

```php
PlatformRoles::administrator($user) =
    $user->is_platform_staff
    && in_array(strtolower($user->email), config('remit.platform_admin_emails'), true)
```

管理员身份**只能通过部署配置授予**，接口无法分配（`PUT /staff/{id}/role` 对管理员返回 409）。

### 2.2 能力来源

| 角色 | 能力集合 |
| --- | --- |
| `administrator` | `OPERATIONS` ∪ `{SUPPORT, MANAGE_RECONCILIATION, MANAGE_ACCESS}` |
| `operations` | `OPERATIONS`（10 项） |
| `finance` | `VIEW_ORDERS`、`MANAGE_RECONCILIATION` |
| `support` | `VIEW_MEMBERS`、`VIEW_ORDERS`、`SUPPORT`、`VIEW_STATUS_REASONS` |
| `read_only` | `VIEW_MEMBERS`、`VIEW_ORDERS`、`VIEW_STATUS_REASONS` |
| `null`（legacy） | `OPERATIONS` ∪ `{SUPPORT}` |

`OPERATIONS` = `MANAGE_CLOSURES`、`MANAGE_PUSH_PLANS`、`MANAGE_RULES`、`VIEW_MEMBERS`、`VIEW_ORDERS`、`SYNC_ORDERS`、`MANAGE_MATERIALS`、`SEND_NOTIFICATION`、`MANAGE_COUPONS`、`VIEW_STATUS_REASONS`。

## 3. 权限矩阵

| 权限 | 接口范围 | admin | operations | finance | support | read_only |
| --- | --- | :-: | :-: | :-: | :-: | :-: |
| `remit:orders:view` | 仪表盘、订单列表/详情 | ✓ | ✓ | ✓ | ✓ | ✓ |
| `remit:orders:sync` | 主动查单 | ✓ | ✓ | | | |
| `remit:rules:manage` | 规则、报价记录、试算、毛利、协议、运营配置 | ✓ | ✓ | | | |
| `remit:members:view` | 会员查询 | ✓ | ✓ | | ✓ | ✓ |
| `remit:notifications:send` | 发送站内通知 | ✓ | ✓ | | | |
| `remit:materials:manage` | 补件管理 | ✓ | ✓ | | | |
| `remit:coupons:manage` | 优惠券 | ✓ | ✓ | | | |
| `remit:push-plans:manage` | Push 提醒 | ✓ | ✓ | | | |
| `remit:closures:manage` | 注销管理 | ✓ | ✓ | | | |
| `remit:status-reasons:view` | 状态原因 | ✓ | ✓ | | ✓ | ✓ |
| `remit:support:reply` | 客服消息与工单 | ✓ | ✓ | | ✓ | |
| `remit:reconciliation:manage` | 对账 | ✓ | | ✓ | | |
| `remit:staff:manage` | 员工角色、操作审计 | ✓ | | | | |

> `GET/PUT /admin/remittance/rules` 未挂中间件，改由 `RemittanceRuleController::authorizeRules()` 在控制器内校验同一权限。

## 4. 限流

### 4.1 命名限流器

| 名称 | 维度 | 限制 |
| --- | --- | --- |
| `sms-send` | 手机号 | 1/分钟、5/小时、10/天 |
| `sms-send` | IP | 5/分钟 |
| `sms-login` | 手机号 | 5/分钟 |
| `sms-login` | IP | 10/分钟 |

双维度设计：只换 IP 或只换号码都无法绕过。

### 4.2 路由级限流

| 路由 | 限制 |
| --- | --- |
| `POST /user/login` | 10/分钟（按 IP） |
| `POST /app/auth/local-login` | 10/分钟 |
| `GET /app/kyc/status` | 20/分钟 |
| `POST /app/kyc/idv`、`/app/kyc/profile` | 各 6/分钟 |
| `POST /app/remittance/quotes` | 30/分钟 |
| `POST /app/remittance/orders` | 10/分钟 |
| `POST /app/remittance/orders/{ref}/refresh` | 6/分钟 |
| `POST /app/account/closures` | 6/分钟 |
| `POST /app/remittance/materials/{ref}` | 12/分钟 |
| `PUT /app/remittance/drafts/{ref}` | 30/分钟 |
| `PUT /app/remittance/payout-account-drafts/{ref}` | 20/分钟 |
| `PUT/DELETE /app/notifications/device` | 各 12/分钟 |
| `POST /app/notifications/{notice}/read` | 60/分钟 |
| `POST /app/support/messages` | 30/分钟 |
| `POST /app/support/tickets` | 15/分钟 |
| `POST /app/coupons/claim` | 12/分钟 |
| `POST /admin/remittance/orders/{ref}/refresh` | 15/分钟 |
| `PUT /admin/remittance/closures/{id}` | 30/分钟 |
| `POST /admin/remittance/closures/{id}/execute` | 6/分钟 |
| `POST /admin/remittance/closures/{id}/verify` | 12/分钟 |
| `POST /admin/remittance/reconciliation` | 12/分钟 |
| `PUT /admin/remittance/reconciliation/{b}/lines/{l}` | 30/分钟 |
| `GET /admin/remittance/reconciliation/{b}/export` | 30/分钟 |
| `POST /admin/remittance/coupons` | 30/分钟 |
| `POST /admin/remittance/members/{id}/notifications` | 30/分钟 |
| `POST /admin/remittance/materials` | 20/分钟 |
| `POST /admin/remittance/push/plans`（及 PUT） | 30/分钟 |
| `PUT /admin/remittance/operations` | 30/分钟 |
| `PUT /admin/remittance/agreements/{kind}/draft` | 30/分钟 |
| `POST /admin/remittance/agreements/{kind}` | 15/分钟 |
| `PUT /admin/support/tickets/{ticket}` | 30/分钟 |
| `POST /admin/support/members/{id}/messages` | 30/分钟 |

## 5. 数据保护

### 5.1 加密字段

见 [04-data-model.md](04-data-model.md#10-字段加密清单)。使用 `APP_KEY` 派生的 AES-256-CBC 密钥，数据库泄露时无法直接读取付款链接、用途声明、收款账号与设备标识。

### 5.2 脱敏输出

| 场景 | 脱敏方式 |
| --- | --- |
| 会员列表手机号 | `+34 ••••• 5678` |
| 会员列表内部邮箱 | 返回 `null` |
| 收款草稿账号 | `****` + 末四位；长度 ≤4 时全遮盖 |
| 上游错误 | 只返回固定中文话术，不返回上游原文 |
| 日志中的手机号 | `+34****78` |

### 5.3 敏感信息不落库

- 卡号、CVC、支付 Token 仅在内存中校验格式，**不持久化**。
- 上游回调原文不写业务表，只保留核对后的状态。
- 身份证件图片直传上游，业务库只保存 `submission_id` 与摘要。
- `YabandException` 只携带 `upstreamCode`（数值）与 `upstreamPath`（固定路径白名单），不携带上游响应体。

### 5.4 员工与会员视图隔离

| 视图 | 额外字段 | 隐藏字段 |
| --- | --- | --- |
| 会员视图 | `payment_url`（仅本人且有效期内） | `trade_id`、`member_id`、`payment_method`、`payout_method` |
| 员工视图 | `member_id`、`trade_id`、`payment_method`、`payout_method` | `payment_url` |

`format()` 的 `staff` 与 `paymentDetails` 参数互斥使用，避免员工拿到付款链接。

## 6. WebSocket 频道授权

| 频道 | 授权条件 |
| --- | --- |
| `users.{id}` | 当前令牌是 `PersonalAccessToken` 且 `user->id === id` |
| `support.staff` | `PlatformRoles::allows($user, $token, RemittancePermission::SUPPORT)` |

频道只广播「数据已变化」信号（`notifications.changed` 等），不广播消息正文，因此即使订阅成功也拿不到其他会员的数据。

## 7. 上游通信安全

| 措施 | 实现 |
| --- | --- |
| 强制 HTTPS | `YabandTransport::baseUrl()` 要求 `scheme === 'https'` |
| 禁止 URL 凭据 | 拒绝 `parse_url($url, PHP_URL_USER)` 非空 |
| 禁止重定向 | `withoutRedirecting()` |
| 超时 | 连接 4s，总 10s |
| Token 加密缓存 | `Crypt::encryptString()`，TTL = `min(expires_in, expires_at - now) - 30` |
| Token 失效只清缓存不重放 | 收到 401 / `code=401 && message=Invalid Token` 时清除缓存，本次请求原样失败 |
| 响应商户校验 | 携带 `mid` 时必须匹配 |
| 响应 UID 校验 | 开户、IDV、KYC、资料、注销、支付均核对 UID |
| 响应订单校验 | `order_id` 与 `trade_id` 必须匹配本地记录 |
| 响应金额校验 | `amount` 用两位小数字符串精确比较；`currency` 必须为 `EUR` |
| 状态码白名单 | 未知状态码拒绝落库 |
| 回调验签 | HMAC-SHA256，校验 `mid`、`type`、签名格式（64 位小写十六进制） |
| 回调大小限制 | 262144 字节，非 JSON 返回 415 |

### 7.1 请求签名

`YabandRemitHmacSigner::sign()`：

1. 取 `payload['data']`，移除 `payload['sign']`、`payload['data']`、`payload['s']`。
2. `data` 内的布尔值转 `'true'` / `'false'`；数组 / 对象用 `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` 序列化后把 `:null` 替换为 `:""`。
3. 与顶层参数合并（`array_replace`），`ksort` 排序。
4. 拼接 `k1=v1&k2=v2`，`hash_hmac('sha256', $string, $secretKey)`。

### 7.2 回调验签

`YabandRemitHmacCallbackVerifier::verifies()` 与请求签名**规则不同**：

- 基于原始 JSON 重新解析，必须与传入数组完全一致（防止参数污染）。
- 签名必须匹配 `/\A[a-f0-9]{64}\z/`。
- 校验 `data.mid` 与 `data.type`（`kyc` / `question` / `transaction`）。
- 嵌套数组用**默认** `json_encode`（保留 `null`，不转义斜杠）。
- 使用 `hash_equals()` 比较。

## 8. 输入校验策略

- 所有 Controller 使用 `$request->validate()`，规则集中声明。
- 金额使用 `integer:strict`（拒绝 `"100"` 字符串）。
- UUID 路径参数使用 `whereUuid()` 或 `[1-9][0-9]{0,17}` 正则限制。
- CSV 导入：校验 UTF-8、无 NUL 字节、表头精确匹配、行数上限 5000、订单号去重、金额格式 `^\d{1,9}(\.\d{1,2})?$`。
- 导出 CSV 时对以 `= + - @` 开头的备注加前缀 `'`，防止 Excel 公式注入。
- 上游字段表使用白名单（`knownFields()`），出现未声明字段直接拒绝。
- 文本字段校验 `mb_check_encoding(..., 'UTF-8')` 与长度上限。

## 9. CORS

`config/cors.php`：

| 项 | 值 |
| --- | --- |
| `paths` | `['*']` |
| `allowed_origins` | `REMIT_CORS_ALLOWED_ORIGINS`，默认含 `admin.kzremit.com`、`api.kzremit.com`、本地 10099 / 5173 |
| `allowed_headers` | `*` |
| `exposed_headers` | `Content-Disposition` |
| `supports_credentials` | `false` |

因为不使用 Cookie，`supports_credentials=false` 即可；令牌通过 `Authorization` 头传递。

## 10. 安全相关的运维要求

1. `APP_KEY` 必须备份：丢失将导致加密字段不可恢复。
2. `YABAND_REMIT_SECRET_KEY` 只存在于服务端环境变量，不写入代码库。
3. `REMIT_PUSH_BRIDGE_SECRET` 长度 32–128，字符集 `[A-Za-z0-9_-]`，否则推送功能视为未开启。
4. 多进程部署必须使用共享缓存（Redis / 数据库），否则锁失效。
5. `YABAND_REMIT_CALLBACK_VERIFICATION_ENABLED` 默认 `false`，未开启时回调入口返回 503（不会跳过验签）。
6. 生产环境不得开启 `REMIT_LOCAL_SMS_LOGIN`、`REMIT_TEST_SMS_LOGIN_ENABLED`、`REMIT_SMS_TEST_AUTOFILL`。
