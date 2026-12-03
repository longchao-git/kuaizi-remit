# 会员会话与认证

## 1. 职责

- 为 App 会员签发和撤销访问令牌。
- 为平台员工签发带权限的访问令牌。
- 管理三种会员登录方式：本地账号密码、本地短信、沙箱固定验证码。
- 在每次请求复验令牌有效性（停用、角色变更、配置关闭）。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/System/MemberSessionService` | 会员登录、令牌签发、资料返回 |
| `Service/System/PlatformSessionService` | 员工登录、登出 |
| `Service/System/TestSmsLogin` | 沙箱测试登录策略 |
| `Service/System/SmsCodeService` | 验证码生成与校验（见 [13-sms.md](13-sms.md)） |
| `Repository/System/UserRepository` | 用户查询、令牌签发与撤销、会员关闭 |
| `Controller/Common/MemberSessionController` | 会员接口 |
| `Controller/Admin/Platform/SessionController` | 员工接口、菜单、权限 |
| `Middleware/RequireMemberToken` | 会员令牌类型与写操作限制 |
| `Permission/PlatformRoles` | 员工角色能力 |

## 3. 会员登录方式

### 3.1 本地账号密码（仅 local）

**前置条件**：`APP_ENV=local` 且 `REMIT_LOCAL_LOGIN_EMAIL` 是合法邮箱。

```php
MemberSessionService::localLoginEmail()
  → app()->isLocal() && filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : null
```

未满足时 `POST /app/auth/local-login` 直接 404（路由存在但主动拒绝）。

校验规则：

| 检查 | 失败结果 |
| --- | --- |
| 邮箱必须等于配置值（忽略大小写） | `code=1001 账号或密码错误` |
| 账号必须存在 | 同上 |
| 不能是员工账号 | 同上 |
| 密码 ≤72 字节且不含 `\0` | 同上 |
| `Hash::check` 通过 | 同上 |

失败信息统一，避免账号枚举。

### 3.2 本地短信验证码

**前置条件**：`app()->isLocal() && REMIT_LOCAL_SMS_LOGIN === true`。

手机号必须匹配 `^\+34[67][0-9]{8}$`。

首次登录自动创建会员：

```php
UserRepository::findOrRegisterMobile($mobile)
  → firstOrCreate(['phone_e164' => $mobile], [
        'name' => '会员 '.substr($mobile, -4),
        'email' => Str::uuid().'@mobile.invalid',
        'password' => Str::random(64),
    ])
```

### 3.3 沙箱固定验证码

**前置条件**（全部满足）：

1. `REMIT_TEST_SMS_LOGIN_ENABLED === true`
2. `YABAND_REMIT_BASE_URL` 精确等于 `https://remittestv2.yabandpay.com`
3. `REMIT_TEST_SMS_LOGIN_MOBILE` 匹配 `^\+34[67][0-9]{8}$`
4. `REMIT_TEST_SMS_LOGIN_CODE` 匹配 `^[0-9]{6}$`

只对唯一配置的号码生效。创建的会员邮箱为 `test-sms-{sha256(mobile)}@members.invalid`，与同号普通会员隔离。

`TestSmsLogin::allowsMember()` 要求：

- 非员工
- 手机号等于配置号码
- 邮箱等于上述派生邮箱

### 3.4 令牌签发

`MemberSessionService::start()` 在**数据库事务**内：

1. `UserRepository::lockMember($id)` 加行锁并重查。
2. 若 `member_closed_at !== null` 返回 403「账号已注销，无法登录」。
3. `createToken($name, [], now()->addHours(2))`。

行锁的作用：与注销收尾（`closeMember()`）串行化，避免「注销完成的同时签发新令牌」。

## 4. 员工登录

```php
UserRepository::findPlatformStaff($login)
  → where('is_platform_staff', true)
    ->where(fn($q) => $q->where('username', $login)->orWhere('email', $login))
```

登录成功后：

```php
$abilities = PlatformRoles::abilities($user);
$token = $user->createToken('platform', $abilities, now()->addHours(8));
```

- `abilities` 是登录时刻的角色权限快照。
- 管理员令牌的 `abilities` 不是 `['*']`，而是显式权限数组，便于逐项校验。
- 角色变更时 `saveStaffRole()` 会删除所有 `name='platform'` 的令牌，强制重新登录。

## 5. 菜单与权限接口

### `GET /user/menus`

菜单为**代码内静态定义**，按权限过滤：

| 分组 | 菜单项 | 权限 |
| --- | --- | --- |
| （顶级） | 经营仪表盘 | `remit:orders:view` |
| 汇款管理 | 汇款订单 / 补件管理 | `remit:orders:view` / `remit:materials:manage` |
| 用户与认证 | 会员中心 / 注销申请 | `remit:members:view` / `remit:closures:manage` |
| 报价与规则 | 付款与到账规则 / 报价记录 | `remit:rules:manage` |
| 营销与通知 | 汇款优惠券 / Push 提醒 | `remit:coupons:manage` / `remit:push-plans:manage` |
| 客服与财务 | 客服消息 / 客服工单 / 状态原因码 / 对账与结算 | `remit:support:reply` / `remit:support:reply` / `remit:status-reasons:view` / `remit:reconciliation:manage` |
| 系统管理 | 运营配置 / 协议管理 / 员工角色 / 操作审计 | `remit:rules:manage` ×2 / `remit:staff:manage` ×2 |

空分组不返回。菜单 `path` 形如 `/system/remittance/orders`。

### `GET /user/permissions`

返回 13 个权限中当前令牌实际拥有的子集，顺序固定。

## 6. 登出

| 端 | 行为 |
| --- | --- |
| 会员 | `PersonalAccessToken::delete()`，仅当前令牌 |
| 员工 | 同上，仅当前令牌 |

不会撤销其他设备的令牌。

## 7. 关键规则

1. **员工与会员共用表**：所有会员业务查询都必须带 `is_platform_staff = false` 条件，例如 `lockMember()`、`memberExists()`、`memberPage()`。
2. **令牌类型即身份**：`platform` 令牌不能访问会员接口（`RequireMemberToken` 拒绝），会员令牌不能访问后台接口（`RequirePlatformPermission` 要求 `name === 'platform'`）。
3. **注销即失效**：`member_closed_at` 非空时，Sanctum 的复验闭包直接拒绝所有令牌。
4. **测试配置关闭即失效**：`remit-local`、`remit-local-sms`、`remit-test-sms` 令牌在配置关闭后立即不可用，无需等待过期。
5. **密码不重置**：系统没有密码重置流程，`password_reset_tokens` 表未使用。

## 8. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 账号或密码错误 | `1001` | 200 |
| 验证码错误 | `1001` | 200 |
| 账号已注销 | `403` | 403 |
| 短信登录未开放 | `404` | 404 |
| 仅开放专用测试手机号 | `403` | 403 |
| 令牌无效 / 过期 | `401` | 401 |
| 越权（员工调会员接口等） | `403` | 403 |
