# 运维与测试

## 1. 首次部署

```bash
cd backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
# 编辑 .env：数据库、缓存、队列、雅本与推送配置
php artisan migrate --force
php artisan config:cache
php artisan route:cache
```

创建管理员：

```bash
php artisan remit:create-admin admin@example.com --name='平台管理员'
# 或在 REMIT_PLATFORM_ADMIN_EMAILS 中放第一个邮箱后省略参数
```

> 管理员**权限**由 `REMIT_PLATFORM_ADMIN_EMAILS` 决定，仅创建账号不会自动获得全量权限。修改该变量后需 `config:cache` 并让员工重新登录。

## 2. 常驻进程

| 进程 | 命令 | 说明 |
| --- | --- | --- |
| Web | `php artisan serve`（开发）/ Nginx + PHP-FPM（生产） | |
| 队列 | `php artisan queue:work --queue=member-push,default` | 推送任务 |
| WebSocket | `php artisan reverb:start` | 需反向代理 WSS |
| 调度 | crontab：`* * * * * php /path/artisan schedule:run` | 见第 3 节 |

生产建议用 Supervisor 管理队列与 Reverb，并设置 `--max-time` 定期重启以释放内存。

## 3. 调度任务

`routes/console.php`：

```php
Schedule::command('remit:send-due-reminders')->everyMinute()->withoutOverlapping(30);

if (config('yaband_remit.order_sync.enabled') === true) {
    Schedule::command('remit:sync-orders')->everyMinute()->withoutOverlapping(60);
}
```

| 任务 | 频率 | 前置条件 |
| --- | --- | --- |
| `remit:send-due-reminders` | 每分钟 | 无（无启用计划时为空转） |
| `remit:sync-orders` | 每分钟 | `YABAND_REMIT_ORDER_SYNC_ENABLED=true` |

`withoutOverlapping` 依赖缓存锁，因此多机部署必须共享缓存。

## 4. 命令清单

### `remit:check-yaband`

验证雅本 Token 鉴权并打印组件状态：

```bash
php artisan remit:check-yaband
```

输出示例：

```
雅本 Token 鉴权通过。
签名密钥：已配置
请求签名：已注册
回调验签：未启用或配置不完整
```

失败时返回非零退出码，错误信息只包含固定话术，不含凭据。

### `remit:sync-orders`

```bash
php artisan remit:sync-orders --limit=10
```

- `--limit` 范围 1–100，省略时取 `YABAND_REMIT_ORDER_SYNC_BATCH_SIZE`。
- 只查询**已有 `provider_trade_id`** 且未结清的订单。
- 不创建支付、不执行下发或退款。
- 失败订单也记录 `provider_sync_attempted_at`，参与退避与排序。
- 有失败时返回非零退出码，并写 `Log::warning('雅本订单补偿查询失败', ['reference'=>..., 'code'=>...])`。

### `remit:send-due-reminders`

```bash
php artisan remit:send-due-reminders
```

为到时的首单提醒计划生成站内消息，输出「已为 N 名计划收件人保存站内提醒」。

### `remit:create-local-account`

仅 `APP_ENV=local` 且配置 `REMIT_LOCAL_LOGIN_EMAIL` 时可用；已存在同邮箱账号时拒绝覆盖。

### `remit:create-admin`

| 参数 | 说明 |
| --- | --- |
| `email?` | 省略时取 `REMIT_PLATFORM_ADMIN_EMAILS` 第一项 |
| `--name=` | 显示名，默认「平台管理员」 |
| `--password=` | 省略时交互输入；长度 8–72 字节 |
| `--force` | 邮箱已存在时重置密码并恢复员工标记，同时撤销旧后台令牌 |

## 5. 队列运维

```bash
# 查看失败任务
php artisan queue:failed

# 重试
php artisan queue:retry all

# 清空
php artisan queue:flush
```

`SendMemberPush` 参数：`tries=3`、`timeout=15`、`backoff=[30,120]`。最终失败时 `failed()` 回调把 `push_reminder_deliveries.status` 置为 `failed`。

投递前的跳过条件（任务会正常结束，不重试）：

- 推送功能关闭
- 设备已解绑或令牌失效
- 消息不存在、已读、或创建超过 1 小时

## 6. 日志

| 场景 | 级别 | 内容 |
| --- | --- | --- |
| 短信验证码（`log` 渠道） | `info` | `sms.code`，手机号脱敏 |
| Twilio 发送日志 | `info` / `warning` | `sms.twilio.send`：`outcome`（`requested` / `sent` / `failed`）、`trace_id`、脱敏手机号、场景、`duration_ms`、`http_status`、`sid`、`twilio_code`；正文与凭据不记录 |
| 订单补偿查单失败 | `warning` | `reference` + 业务码 |
| 推送分发异常 | `error` | 异常堆栈（`report()`） |
| 短信发送失败 | `error` | 异常堆栈 |

**不记录**：上游响应体、凭据、证件信息、完整账号、付款链接。

## 7. 数据库迁移注意事项

| 迁移 | 注意 |
| --- | --- |
| `2026_11_14_000022_keep_push_send_plan_name` | 会回填 `plan_name`，大表需评估锁表时间 |
| `2026_11_24_000002_link_material_notifications` | 回滚前检查是否存在 >500 字符的 `instruction` |
| `2026_11_24_000003_store_remittance_declarations_and_payout_drafts` | 回滚前检查是否存在声明或草稿数据 |

所有迁移的 `down()` 都**不删除业务数据**（除结构回滚外），资金与订单记录保留。

## 8. 故障处理手册

### 8.1 报价返回 503「当前无法获取汇率」

排查顺序：

1. `php artisan remit:check-yaband` 是否通过。
2. `YABAND_REMIT_SECRET_KEY` 是否配置（未配置则报价走本地逻辑，非 local 环境直接 503）。
3. `YABAND_REMIT_REFERENCE_RATE_ENABLED` 与上游汇率接口是否可用。
4. 缓存锁 `yaband-remit:reference-rate:*` 是否被长时间占用。

### 8.2 下单返回 409「原支付请求尚未确认」

含义：该报价已生成订单与 `payment_request_id`，但上次上游调用结果未知，且适配器未声明 `replay_safe`。

处理：让会员在 App 查询订单；若订单仍无 `trade_id`，用后台 `/orders/{ref}/refresh` 查询；确认上游无此单后再人工处理。**禁止直接改库或重复调用支付接口**。

### 8.3 订单状态长期不变

1. 后台「汇款订单」按 `reference` 查单，点击刷新。
2. 若返回 502「交易与订单不匹配」，核对 `provider_trade_id` 是否被人工改错。
3. 若返回 503，检查上游连通性与 Token。
4. 若返回 409「订单正在更新」，说明有并发查单，稍后重试。
5. 确认 `provider_sync_attempted_at` 是否在推进：不推进说明调度未运行。

### 8.4 回调一直失败

| 返回 | 原因 |
| --- | --- |
| 503 | 未开启 `YABAND_REMIT_CALLBACK_VERIFICATION_ENABLED` 或配置不完整 |
| 415 | 请求不是 `application/json` |
| 413 | 正文超过 256KB |
| 422 | 缺少 `sign`，或 `order_id`/`trade_id`/`uid` 缺失 |
| 403 | 验签失败，或 `mid` 不匹配 |
| 404 | 交易尚未关联本地订单（`provider_trade_id` 不匹配） |
| 409 | 会员锁被占用 |

上游会重试非 200 响应，因此本地失败不应伪装成 200。

### 8.5 推送全部 `skipped`

检查三项：`REMIT_PUSH_ENABLED=true`、URL 为 HTTPS 且无凭据、`SECRET` 满足 `[A-Za-z0-9_-]{32,128}`。任一不满足即整体视为关闭。

### 8.6 员工登录后看不到菜单

1. 确认 `is_platform_staff = true`。
2. 确认 `platform_role` 已分配；`null` 时只有运营 + 客服权限。
3. 管理员邮箱必须在 `REMIT_PLATFORM_ADMIN_EMAILS` 中，且已 `config:cache`。
4. 角色变更后必须重新登录（旧令牌会被删除）。

### 8.7 会员无法登录（403 账号已注销）

`users.member_closed_at` 非空。这是预期行为：注销不可逆，历史订单与财务记录保留。

### 8.8 短信验证码发送失败

先在 `storage/logs/laravel.log` 找 `sms.twilio.send`，按 `trace_id` 串联发起与结果，重点看 `reason`、`http_status`、`twilio_code`。

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| `twilio_code=572006` | Twilio 试用账号不允许自定义正文，只接受预定义模板名 | 本地联调把 `REMIT_SMS_CHANNEL` 改为 `log`；要发真实短信需升级 Twilio 账号 |
| `twilio_code=21660` | `From` 号码不属于当前账号 | 用当前账号下的号码，或把号码加入 Messaging Service 后用 `TWILIO_MESSAGING_SERVICE_SID` |
| `twilio_code=21606` | `From` 号码不属于该账号或未验证 | Console 购买/验证号码，或配置 `TWILIO_MESSAGING_SERVICE_SID` |
| `twilio_code=21608` | 试用账号向未验证号码发送，或合规档案未通过 | 在 Console 验证收件号码；升级后提交 primary compliance profile |
| `reason=config_error` | 账号凭据、`From`、超时或模板配置不合法 | 按 `error` 文案补齐 `.env` |
| `reason=connection_error` | 连接 Twilio 超时或网络不通 | 检查出网、`TWILIO_CONNECT_TIMEOUT` / `TWILIO_TIMEOUT` |

本地不需要真实短信时：`REMIT_SMS_CHANNEL=log`，验证码写入 `sms.code` 日志；配合 `REMIT_SMS_TEST_AUTOFILL=true`，`POST /app/auth/sms-code` 响应会返回 `test_code`。

## 9. 测试

### 9.1 运行

```bash
composer test                  # config:clear + php artisan test
php vendor/bin/pint --test     # 仅检查格式
php vendor/bin/pint            # 自动修复
```

`phpunit.xml` 固定：

```xml
<env name="DB_CONNECTION" value="sqlite"/>
<env name="DB_DATABASE" value=":memory:"/>
```

测试不连接本地 MySQL。

### 9.2 测试覆盖分布

| 目录 | 内容 |
| --- | --- |
| `tests/Unit/` | `PaginationPayload`、`QuoteCalculator`、请求签名、回调验签、支付字段表、错误码文案 |
| `tests/Feature/` | 会员会话、报价、下单、订单同步、回调、补件通知、优惠券、推送、客服、工单、协议、注销执行、对账、角色、审计 |
| `tests/Support/` | `InstitutionPaymentFixture` 等上游响应夹具 |

重点安全测试文件：

| 文件 | 验证点 |
| --- | --- |
| `YabandResponseSafetyTest` | 上游返回 UID / 金额 / 币种 / 状态不匹配时拒绝落库 |
| `RemittanceQuerySafetyTest` | 查单的归属校验与状态白名单 |
| `YabandCheckoutReadinessTest` | 未配置适配器时下单返回 503，不产生订单 |
| `YabandTokenRecoveryTest` | 401 只清缓存，不自动重放 |
| `MemberClosureExecutionTest` | 注销的资金门禁与幂等 |
| `TestSmsLoginTest` | 测试登录的开关与令牌失效 |

### 9.3 本地联调流程

1. `php artisan migrate`
2. `.env` 设置 `APP_ENV=local`、`REMIT_LOCAL_SMS_LOGIN=true`、`REMIT_SMS_CHANNEL=log`、`REMIT_SMS_TEST_AUTOFILL=true`
3. `php artisan serve --port=8688`
4. `POST /app/auth/sms-code` 拿 `test_code`
5. `POST /app/auth/sms-login` 换令牌
6. 后台配置规则（`PUT /admin/remittance/rules`），否则报价返回 409「请先配置汇款规则」
7. 无雅本配置时报价为 `local_estimate`，只能存草稿；下单需要 `YabandRateLock` 与 `YabandCheckoutTerms`

## 10. 备份与恢复

| 对象 | 频率 | 说明 |
| --- | --- | --- |
| 数据库 | 每日全量 + binlog | 含资金记录，必须可恢复到任意时间点 |
| `APP_KEY` | 变更时立即备份 | 丢失则加密字段永久不可读 |
| `.env` | 变更时备份 | 含上游凭据 |
| `storage/logs` | 按保留策略 | 审计与排障 |

恢复顺序：数据库 → `APP_KEY` → `.env` → `config:cache` → 重启队列与 Reverb。
