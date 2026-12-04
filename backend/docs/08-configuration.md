# 配置项

所有业务配置集中在三个文件，代码内不直接调用 `env()`。

## 1. `config/remit.php`

| 环境变量 | 默认 | 说明 |
| --- | --- | --- |
| `REMIT_PLATFORM_ADMIN_EMAILS` | 空 | 逗号分隔的管理员邮箱；命中即获得全部权限。比较前统一转小写并 trim |
| `REMIT_LOCAL_LOGIN_EMAIL` | 空 | 本地联调账号邮箱；为空时 `/app/auth/local-login` 返回 404 |
| `REMIT_LOCAL_RATE_TEN_THOUSANDTHS` | 空 | 本地试算汇率（万分位整数，`80540` = 8.0540）；仅 `APP_ENV=local` 且无上游汇率时使用 |
| `REMIT_LOCAL_SMS_LOGIN` | `false` | 本地短信登录总开关（仅 local 环境生效） |
| `REMIT_REAL_SMS_LOGIN_ENABLED` | `false` | 公网真实 SMS 登录开关，需同时选择 `twilio`。开启时禁用固定码登录。 |
| `REMIT_TEST_SMS_LOGIN_ENABLED` | `false` | 沙箱固定验证码登录开关 |
| `REMIT_TEST_SMS_LOGIN_MOBILE` | 空 | 唯一允许的测试手机号，格式 `+34[67]xxxxxxxx` |
| `REMIT_TEST_SMS_LOGIN_CODE` | 空 | 6 位固定验证码 |
| `REMIT_SMS_CHANNEL` | `log` | `log` 写日志；`twilio` 走 Twilio Messages API；其他值使用 `NullSmsChannel`（不发送） |
| `REMIT_SMS_CODE_TTL` | `300` | 验证码有效期（秒） |
| `REMIT_SMS_MAX_ATTEMPTS` | `5` | 最大尝试次数，超过即作废 |
| `REMIT_SMS_TEST_AUTOFILL` | `false` | 本地环境下在响应中返回明文验证码 |
| `TWILIO_ACCOUNT_SID` | 空 | `channel=twilio` 时必填，`AC` + 32 位十六进制；用于请求路径 |
| `TWILIO_API_KEY_SID` | 空 | `SK` + 32 位十六进制；推荐鉴权方式 |
| `TWILIO_API_KEY_SECRET` | 空 | 与 API Key SID 组成 Basic Auth，两项需同时配置 |
| `TWILIO_AUTH_TOKEN` | 空 | 兼容旧配置：完全未配置 API Key 时与 Account SID 组成 Basic Auth |
| `TWILIO_FROM` | 空 | 发送号码（E.164）；与 `TWILIO_MESSAGING_SERVICE_SID` 至少配置一个 |
| `TWILIO_MESSAGING_SERVICE_SID` | 空 | `MG` + 32 位十六进制，配置后优先于 `TWILIO_FROM` |
| `TWILIO_BASE_URL` | `https://api.twilio.com` | Twilio API 源站，必须 HTTPS、无凭据、无 query/fragment |
| `TWILIO_CONNECT_TIMEOUT` | `5` | 连接超时（秒，1–60） |
| `TWILIO_TIMEOUT` | `10` | 总超时（秒，1–60） |
| `TWILIO_SMS_TEMPLATE_LOGIN` | 空 | 登录验证码正文模板；支持 `{code}`、`{minutes}`、`{scene}`，留空用内置模板 |

> `TestSmsLogin::enabled()` 还额外要求 `YABAND_REMIT_BASE_URL` 精确等于 `https://remittestv2.yabandpay.com`。指向生产地址时测试登录自动关闭。

## 2. `config/yaband_remit.php`

| 环境变量 | 默认 | 说明 |
| --- | --- | --- |
| `YABAND_REMIT_BASE_URL` | 空 | 雅本 API 源站，必须 HTTPS、无凭据、无 query/fragment |
| `YABAND_REMIT_MID` | 空 | 商户号，≤64 字符；用于请求与缓存隔离 |
| `YABAND_REMIT_PASSWORD` | 空 | 登录密码，≤64 字符 |
| `YABAND_REMIT_SECRET_KEY` | 空 | 签名密钥。非空时注册 `YabandRemitHmacSigner` |
| `YABAND_REMIT_CALLBACK_VERIFICATION_ENABLED` | `false` | 为 `true` 且 `MID` 存在时注册 `YabandRemitHmacCallbackVerifier` |
| `YABAND_REMIT_KYC_REDIRECT_URL` | 空 | IDV 完成后的回跳地址（HTTPS，≤200） |
| `YABAND_REMIT_KYC_NOTIFY_URL` | 空 | 上游 KYC 通知地址（HTTPS，≤200） |
| `YABAND_REMIT_EXTERNAL_UID_PREFIX` | 空 | 外部会员编号前缀，`^[A-Za-z0-9_-]{1,40}$`；实际值为 `{prefix}-{memberId}` |
| `YABAND_REMIT_REFERENCE_RATE_ENABLED` | `false` | 启用 EUR→CNY 参考汇率试算 |
| `YABAND_REMIT_ORDER_SYNC_ENABLED` | `false` | 启用每分钟补偿查单调度 |
| `YABAND_REMIT_ORDER_SYNC_INTERVAL_SECONDS` | `300` | 同笔订单最小查询间隔（60–86400） |
| `YABAND_REMIT_ORDER_SYNC_BATCH_SIZE` | `10` | 每批订单数（1–100） |

配置校验失败时的行为：

| 缺失项 | 影响 |
| --- | --- |
| `BASE_URL` / `MID` / `PASSWORD` | 所有上游调用抛 `YabandException`，接口返回 503 |
| `SECRET_KEY` | 未注册签名器 → KYC、下单、查单、注销均 503 |
| `CALLBACK_VERIFICATION_ENABLED` 未开 | 回调入口 `abort(503)` |
| `KYC_REDIRECT_URL` / `KYC_NOTIFY_URL` / `EXTERNAL_UID_PREFIX` | `/app/kyc/idv` 返回 503「身份验证暂未开放」 |

## 3. `config/member_push.php`

| 环境变量 | 默认 | 说明 |
| --- | --- | --- |
| `REMIT_PUSH_ENABLED` | `false` | 推送总开关 |
| `REMIT_PUSH_BRIDGE_URL` | 空 | 转发服务地址，必须 HTTPS 且无凭据 |
| `REMIT_PUSH_BRIDGE_SECRET` | 空 | Bearer 密钥，`^[A-Za-z0-9_-]{32,128}$` |

三项任一不满足即视为推送未开启：站内消息正常落库，推送跳过（`skipped` / `disabled`）。

## 4. 框架配置要点

### `config/app.php`

| 项 | 说明 |
| --- | --- |
| `timezone` | 硬编码 `UTC`（不读环境变量）；仪表盘按 `Europe/Madrid` 另行换算 |
| `key` | `APP_KEY`，用于加密字段与验证码 HMAC |

### `config/database.php`

| 项 | 本地 | 生产 |
| --- | --- | --- |
| `DB_CONNECTION` | `sqlite` | `mysql` |
| 数据库名 | `database/database.sqlite` | `kuaizi_remit` |

### `config/cache.php`

`CACHE_STORE=database` 是本地默认值。**多进程部署必须改为 `redis`**，否则 `Cache::lock` 无法跨进程生效。

### `config/queue.php`

`QUEUE_CONNECTION=database`。推送任务在 `member-push` 队列，需要单独 worker：

```bash
php artisan queue:work --queue=member-push,default
```

### `config/broadcasting.php` + `config/reverb.php`

| 环境变量 | 说明 |
| --- | --- |
| `BROADCAST_CONNECTION` | `reverb` 启用；`log` 时广播写入日志（本地默认） |
| `REVERB_APP_ID` / `REVERB_APP_KEY` / `REVERB_APP_SECRET` | 应用凭据；`APP_KEY` 下发给客户端，`SECRET` 留在服务端 |
| `REVERB_HOST` / `REVERB_PORT` / `REVERB_SCHEME` | 客户端连接地址；生产使用 `https` / `wss` |
| `REVERB_ALLOWED_ORIGINS` | 允许的 Origin，逗号分隔 |

### `config/cors.php`

| 环境变量 | 说明 |
| --- | --- |
| `REMIT_CORS_ALLOWED_ORIGINS` | 逗号分隔的允许来源 |

### `config/logging.php`

默认 `stack` → `single`（`storage/logs/laravel.log`）。生产建议改为每日轮转或集中采集。

## 5. 环境差异对照

| 配置 | local | 测试服务器 | 生产 |
| --- | --- | --- | --- |
| `APP_ENV` | `local` | `testing` / `staging` | `production` |
| `APP_DEBUG` | `true` | `false` | `false` |
| `REMIT_LOCAL_SMS_LOGIN` | 可开 | 关 | 关 |
| `REMIT_TEST_SMS_LOGIN_ENABLED` | 可开 | 按需 | 关 |
| `REMIT_SMS_TEST_AUTOFILL` | 可开 | 关 | 关 |
| `REMIT_SMS_CHANNEL` | `log` | `twilio`（未联调时 `log`） | `twilio` |
| `YABAND_REMIT_BASE_URL` | 沙箱 | 沙箱 | 生产 |
| `CACHE_STORE` | `database` | `redis` | `redis` |
| `QUEUE_CONNECTION` | `database` | `redis` | `redis` |

## 6. 本地沙箱专用文件

`.env.yaband-sandbox`（被 `.gitignore` 忽略）用于保存沙箱地址、MID、密码与密钥。使用方式：

```bash
APP_KEY=base64:... CACHE_STORE=array php artisan remit:check-yaband --env=yaband-sandbox
```

该命令验证 Token 鉴权，并打印三个组件的配置状态：签名密钥、请求签名、回调验签。
