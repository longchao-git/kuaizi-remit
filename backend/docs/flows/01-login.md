# 流程：会员登录

## 1. 触发

App 首次打开、令牌过期、用户主动切换账号。

## 2. 短信登录时序

```mermaid
sequenceDiagram
    participant App
    participant API as MemberSessionController
    participant Codes as SmsCodeService
    participant Repo as SmsCodeRepository
    participant DB as 数据库
    participant Users as UserRepository
    participant Sanctum

    App->>API: POST /app/auth/sms-code {mobile}
    API->>API: 校验手机号格式 +34[67]xxxxxxxx
    API->>API: smsEnabled() 与 allowsSmsMobile()
    API->>Codes: send(mobile, ip)
    Codes->>Repo: purgeExpired()
    Codes->>Codes: code = random 或测试固定码
    Codes->>Repo: replace(mobile, login, hash, expires_at, ip)
    Repo->>DB: upsert sms_codes
    Codes-->>API: {sent: true, test_code?}
    API-->>App: 200

    App->>API: POST /app/auth/sms-login {mobile, code}
    API->>Codes: verify(mobile, code)
    Codes->>Repo: lockActive(mobile, login)
    Repo->>DB: SELECT ... FOR UPDATE
    Codes->>Codes: 校验过期、次数、哈希
    Codes->>Repo: forget(mobile, login)
    Codes-->>API: true
    API->>Users: findOrRegisterMobile(mobile)
    Users->>DB: firstOrCreate users
    API->>Users: startMemberSession(user, tokenName)
    Users->>Sanctum: createToken(name, [], 2h)
    Sanctum->>DB: INSERT personal_access_tokens
    API-->>App: {token, member}
```

## 3. 数据写入

| 步骤 | 表 | 操作 |
| --- | --- | --- |
| 发送验证码 | `sms_codes` | upsert `(mobile, scene)` |
| 校验成功 | `sms_codes` | delete |
| 首次登录 | `users` | insert（内部生成 email、随机 password） |
| 签发令牌 | `personal_access_tokens` | insert（`expires_at = now + 2h`） |

## 4. 关键校验

### 4.1 发送阶段

| 校验 | 结果 |
| --- | --- |
| 手机号格式 | 422 |
| 短信登录未开启 | 404 |
| 号码不在允许范围 | 403 |
| 手机号 1/分钟、5/小时、10/天 | 429 |
| IP 5/分钟 | 429 |
| 渠道发送失败 | 503，并删除已保存的验证码 |

### 4.2 校验阶段

| 校验 | 结果 |
| --- | --- |
| 记录不存在 | `code=1001 验证码错误` |
| 已过期 | 删除记录，`code=1001` |
| 尝试次数 ≥5 | 删除记录，`code=1001` |
| 哈希不匹配 | 次数 +1，`code=1001` |
| 手机号 5/分钟 | 429 |
| IP 10/分钟 | 429 |

### 4.3 会话阶段

| 校验 | 结果 |
| --- | --- |
| 账号是员工 | `code=1001 无法登录此账号` |
| 测试号码但邮箱不匹配 | `code=1001` |
| `member_closed_at` 非空 | 403 账号已注销，无法登录 |

## 5. 令牌签发细节

```php
transaction(function () use ($member, $name) {
    $current = $users->lockMember($member->id);       // SELECT ... FOR UPDATE
    if ($current === null || $current->member_closed_at !== null) {
        return Result::fail('账号已注销，无法登录', 403);
    }
    $token = $users->startMemberSession($current, $name);
    return Result::success(['token' => $token->plainTextToken, 'member' => profile($current)]);
});
```

**为什么加行锁**：注销收尾（`closeMember()`）也锁同一行。若不锁，可能出现「注销检查通过 → 注销完成 → 签发令牌」的竞态，导致已注销会员拿到有效令牌。

## 6. 后续请求的复验

每个受保护请求都会经过 `Sanctum::authenticateAccessTokensUsing()`：

```
1. 令牌哈希匹配且未过期
2. 持有人不是已注销会员
3. 令牌类型对应的配置仍然有效
   · platform          → 员工 + 角色权限子集
   · remit-local       → 配置邮箱匹配
   · remit-local-sms   → 本地短信登录开启
   · remit-test-sms    → 测试登录配置有效且会员匹配
```

任一项失败 → 401。

## 7. 员工登录差异

```mermaid
sequenceDiagram
    participant Admin
    participant API as SessionController
    participant Svc as PlatformSessionService
    participant Roles as PlatformRoles
    participant Users as UserRepository

    Admin->>API: POST /user/login {username, password}
    API->>Svc: login(username, password)
    Svc->>Users: findPlatformStaff(username)
    Users-->>Svc: user 或 null
    Svc->>Svc: Hash::check(password)
    Svc->>Roles: abilities(user)
    Roles-->>Svc: 权限数组
    Svc->>Users: startStaffSession(user, abilities)
    Users-->>Svc: token 8h
    Svc-->>API: {token}
    API-->>Admin: 200
```

| 差异 | 会员 | 员工 |
| --- | --- | --- |
| 有效期 | 2 小时 | 8 小时 |
| `abilities` | `[]` | 角色权限数组 |
| 失败响应 | HTTP 200 + `code=1001` | 同 |
| 角色变更 | — | 删除所有 `platform` 令牌 |

## 8. 失败排查

| 现象 | 原因 |
| --- | --- |
| 发送验证码 404 | `REMIT_LOCAL_SMS_LOGIN` 与测试登录均未开启 |
| 发送验证码 403 | 非本地模式且号码不是配置的测试号码 |
| 登录 403 账号已注销 | `users.member_closed_at` 非空 |
| 登录后立即 401 | 令牌类型对应配置被关闭 |
| 员工登录成功但无菜单 | `platform_role` 为空或权限不足 |
