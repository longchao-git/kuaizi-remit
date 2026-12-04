# 短信验证码

## 1. 职责

- 生成、发送、校验 6 位短信验证码。
- 验证码只存哈希，单次消费，限制尝试次数与有效期。
- 通过可替换渠道发送（日志、空实现、Twilio）。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/System/SmsCodeService` | 生成、发送、校验 |
| `Service/Sms/SmsChannel` | 渠道接口 |
| `Service/Sms/LogSmsChannel` | 写日志，不真正发送 |
| `Service/Sms/TwilioSmsChannel` | 调用 Twilio Messages API 发送 |
| `Service/Sms/TwilioSmsException` | Twilio 渠道固定错误信息 + 上游错误码 |
| `Service/Sms/NullSmsChannel` | 空实现 |
| `Repository/System/SmsCodeRepository` | 验证码读写 |
| `Controller/Common/MemberSessionController` | HTTP 入口 |

## 3. 渠道选择

`AppServiceProvider::register()`：

```php
SmsChannel::class => match (config('remit.sms.channel')) {
    'log'    => new LogSmsChannel,
    'twilio' => new TwilioSmsChannel,
    default  => new NullSmsChannel,
}
```

| 配置值 | 行为 |
| --- | --- |
| `log` | 写 `Log::info('sms.code', [...])`，手机号脱敏为 `+34****78` |
| `twilio` | 调用 Twilio Messages API，统一写 `sms.twilio.send` 发送日志 |
| 其他 | 不发送（但仍会保存验证码，因此可以走测试回填流程） |

Twilio 渠道的配置全部来自 `config/remit.php` 的 `sms.twilio`：

| 配置项 / 环境变量 | 默认 | 说明 |
| --- | --- | --- |
| `TWILIO_ACCOUNT_SID` | 空 | `AC` + 32 位十六进制；用于请求路径 |
| `TWILIO_API_KEY_SID` | 空 | `SK` + 32 位十六进制；推荐鉴权方式 |
| `TWILIO_API_KEY_SECRET` | 空 | API Key Secret，与 API Key SID 组成 Basic Auth |
| `TWILIO_AUTH_TOKEN` | 空 | 兼容旧配置：未配置 API Key 时与 Account SID 组成 Basic Auth |
| `TWILIO_FROM` | 空 | 发送号码，E.164 |
| `TWILIO_MESSAGING_SERVICE_SID` | 空 | `MG` + 32 位十六进制；配置后优先于 `From` |
| `TWILIO_BASE_URL` | `https://api.twilio.com` | 必须 HTTPS，无凭据 / query / fragment |
| `TWILIO_CONNECT_TIMEOUT` | `5` | 连接超时（秒，1–60） |
| `TWILIO_TIMEOUT` | `10` | 总超时（秒，1–60） |
| `TWILIO_SMS_TEMPLATE_LOGIN` | 空 | 登录正文模板，支持 `{code}`、`{minutes}`、`{scene}` |

请求固定为 `POST {base_url}/2010-04-01/Accounts/{AccountSid}/Messages.json`，`application/x-www-form-urlencoded` + Basic Auth。鉴权优先使用 `API Key SID:API Key Secret`（用户名是 `SK` 开头的 Key SID）；只有完全未配置 API Key 时才回退到 `Account SID:Auth Token`，只配一半会直接失败，不会静默回退。`From` 与 `MessagingServiceSid` 至少配置一个，否则抛 `TwilioSmsException`，接口返回 503。

模板缺少 `{code}`、正文超过 1600 字符、手机号不是 E.164、账号凭据或超时配置无效时都会在发请求前直接失败。渠道不重试：短信不可幂等，重放会造成重复计费，失败由 `SmsCodeService` 回滚验证码并提示用户重试。

### 3.1 发送日志

每次发送固定写一条成功/失败前的过程记录和一条结果记录，事件名都是 `sms.twilio.send`，用 `outcome` 区分阶段。两条记录共享 `trace_id`，可据此把「发起」与「结果」串起来。

| 字段 | 出现阶段 | 说明 |
| --- | --- | --- |
| `trace_id` | 全部 | 本次发送的 UUID |
| `outcome` | 全部 | `requested` 已发起请求、`sent` 成功、`failed` 失败 |
| `mobile` | 全部 | 脱敏手机号，如 `+34****33` |
| `scene` | 全部 | 验证码场景，当前为 `login` |
| `from` / `messaging_service_sid` | 全部 | 实际使用的发送号码或服务 SID |
| `auth` | 全部 | 实际鉴权方式：`api_key` 或 `auth_token` |
| `body_length` | 全部 | 正文长度；**正文本身不记录**，因为包含验证码 |
| `duration_ms` | 结果 | 从进入渠道到拿到结果的耗时 |
| `http_status` | 结果 | Twilio 返回的 HTTP 状态码 |
| `sid` | 结果 | Twilio 消息 SID，可在 Twilio Console 反查 |
| `twilio_status` | 结果 | Twilio 消息状态，如 `queued`、`accepted` |
| `twilio_code` | 结果 | Twilio 数值错误码，如 `21211` |
| `segments` | 结果 | Twilio 返回的 `num_segments`，用于估算计费段数 |
| `reason` | 失败 | `invalid_mobile`、`config_error`、`connection_error`、`http_error`、`invalid_response` |
| `error` | 失败 | 仅限本地固定文案或连接异常信息，不含 Twilio 响应原文 |

结果日志级别：`sent` 为 `info`，失败为 `warning`。`SmsCodeService` 会在失败时 `report()` 异常（`error` 级堆栈），因此排查时先按 `trace_id` 找到 `reason`，再看同一条链路的上游异常。

> `.env` 中的中文模板含空格，必须用双引号包裹，否则 Dotenv 解析会失败：`TWILIO_SMS_TEMPLATE_LOGIN="筷子闪汇验证码：{code}，..."`。

常见 `twilio_code`：

| 错误码 | 含义 | 处理 |
| --- | --- | --- |
| `572006` | 试用账号使用了自定义正文 | 试用账号只允许 `sms_2fa`、`sms_appointment_reminders` 等预定义模板名作为 `body`，且模板里的验证码不是本项目生成的码，无法完成登录；需升级账号后才能发送自定义正文 |
| `21660` | `From` 号码不属于当前凭据对应的账号（换账号/子账号后仍用旧号码） | 用当前账号 Console 里的号码，或改用 `TWILIO_MESSAGING_SERVICE_SID` |
| `21606` | 发送号码不属于该账号或未验证 | 在 Twilio Console 购买/验证 `From` 号码，或改用 `TWILIO_MESSAGING_SERVICE_SID` |
| `21608` | 收件号码未验证 / 合规档案未通过 | 试用账号只能发给已验证号码（最多 5 个）；升级后还需通过 primary compliance profile |
| `21211` | `To` 不是有效号码 | 检查 E.164 格式 |
| `21610` | 收件人回复退订 | 用户已 STOP，需换号码或人工处理 |

## 4. 发送（`send()`）

```
1. test = TestSmsLogin::allows(mobile)
2. code = test ? 配置的固定码 : random_int(100000, 999999)
3. ttl = REMIT_SMS_CODE_TTL（默认 300 秒）
4. codes->purgeExpired()                     // 清理历史
5. codes->replace(mobile, 'login', hash(code), now()->addSeconds(ttl), ip)
   → 同一 (mobile, scene) 覆盖旧记录
6. 非测试号码时调用 channel->send()
   → 抛异常则 forget(mobile) 并抛 RuntimeException
7. 本地 + REMIT_SMS_TEST_AUTOFILL=true 时返回 test_code
```

响应：

```json
{ "sent": true, "test_code": "123456" }
```

`test_code` 仅在 local 环境、启用 `REMIT_SMS_TEST_AUTOFILL`、关闭真实短信登录且未使用固定码时返回。

## 5. 哈希

```php
hash_hmac('sha256', $code, (string) config('app.key'))
```

- 不使用 `Hash::make()`（bcrypt 太慢，验证码只需防彩虹表）。
- 密钥为 `APP_KEY`，更换后所有未使用验证码失效。

## 6. 校验（`verify()`）

事务内（`attempts: 3`）：

```
1. codes->lockActive(mobile, 'login')        // 行锁
2. 不存在或已过期：
   · 存在则删除
   · 返回 false
3. attempts >= REMIT_SMS_MAX_ATTEMPTS（默认 5）：
   · 删除记录
   · 返回 false
4. attempts += 1 并保存
5. hash_equals(record.code_hash, hash(code)) 为假 → false（记录保留，继续消耗次数）
6. 匹配 → 删除记录 → true
```

设计要点：

- **单次消费**：成功后立即删除，不能重复使用。
- **失败也计数**：每次失败都写入 `attempts`，防止暴力枚举。
- **超限即销毁**：达到上限后删除记录，必须重新发送。
- **常量时间比较**：`hash_equals()` 防时序攻击。

## 7. 数据表

`sms_codes`：

| 字段 | 说明 |
| --- | --- |
| `mobile_e164` | 手机号 |
| `scene` | `login-real` 用于真实短信登录，`login` 用于本地及固定码联调 |
| `code_hash` | HMAC-SHA256 |
| `attempts` | 已尝试次数 |
| `expires_at` | 过期时间 |
| `sent_at` | 发送时间 |
| `ip` | 请求 IP |

唯一键 `(mobile_e164, scene)`：同一号码同一场景只保留最新一条。

## 8. 限流

`AppServiceProvider::configureRateLimiting()`：

```php
RateLimiter::for('sms-send', [
    Limit::perMinute(1)->by('sms-send:phone:'.$mobile),
    Limit::perHour(5)->by('sms-send:phone:'.$mobile),
    Limit::perDay(10)->by('sms-send:phone:'.$mobile),
    Limit::perMinute(5)->by('sms-send:ip:'.$ip),
]);

RateLimiter::for('sms-login', [
    Limit::perMinute(5)->by('sms-login:phone:'.$mobile),
    Limit::perMinute(10)->by('sms-login:ip:'.$ip),
]);
```

手机号与 IP 双维度，只换其一会触发另一维度。

## 9. 开放条件

`MemberSessionService::smsEnabled()`：

```php
realSmsEnabled() || localSmsEnabled() || testLogin->enabled()
```

| 条件 | 说明 |
| --- | --- |
| `realSmsEnabled()` | `REMIT_REAL_SMS_LOGIN_ENABLED=true` 且 `REMIT_SMS_CHANNEL=twilio`。普通会员使用 Twilio 送达的验证码。 |
| `localSmsEnabled()` | `APP_ENV=local` 且 `REMIT_LOCAL_SMS_LOGIN=true` |
| `testLogin->enabled()` | 见 [01-auth.md](01-auth.md#33-沙箱固定验证码) |

都不满足时 `/app/auth/sms-code` 与 `/app/auth/sms-login` 返回 404「短信登录暂未开放」。

发送和校验均接受欧元区 21 个成员国及中国大陆 `+86` 的手机号码，服务端要求规范 E.164。只启用固定码模式时，仍只接受配置的唯一测试号码，其他合法号码返回 403「当前仅开放专用测试手机号」。

开启真实短信登录会禁用旧固定码路径及已有固定码会话。真实验证码单独存储在 `login-real` 场景，切换前签发的验证记录无法用于真实注册。客户端响应只返回发送状态，验证码由 Twilio 送达。

## 10. 关键规则

1. **只存哈希**：数据库泄露无法还原验证码。
2. **单次消费**：成功即删除。
3. **次数上限**：5 次失败后必须重发。
4. **发送失败回滚**：渠道异常时删除记录，避免用户拿到一个永远不会到达的验证码。
5. **显式开通**：真实短信登录默认关闭，需启用真实通道与登录开关。
6. **日志脱敏**：`LogSmsChannel` / `TwilioSmsChannel` 只记录 `+34****78` 形式，不记录正文、验证码或凭据。
7. **不落上游原文**：Twilio 失败只保留数值错误码（如 `21211`），响应消息可能含手机号，不写入日志或异常消息。
8. **不重试**：短信发送失败直接回滚验证码，避免重复计费。

## 11. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 短信登录未开放 | 404 | 404 |
| 仅开放专用测试手机号 | 403 | 403 |
| 短信发送失败 | 503 | 503 |
| 验证码错误 / 过期 / 超限 | 1001 | 200 |
| 请求过于频繁 | 429 | 429 |
