# 架构设计

## 1. 分层模型

```
HTTP Request
    │
    ▼
routes/api.php ──── 中间件（auth:sanctum / RequireMemberToken / RequirePlatformPermission / throttle）
    │
    ▼
Controller（app/Controller/**）
    │  · 只做参数校验（$request->validate）与 HTTP 状态码映射
    │  · 继承 AbstractController，用 success() / fail() 输出
    ▼
Service（app/Service/**）
    │  · 业务规则、事务、锁、幂等、上游调用编排
    │  · 返回 App\Common\Result，不抛业务异常
    ▼
Repository（app/Repository/**）
    │  · 纯数据访问，继承 AbstractRepository
    │  · 返回 Model / Collection / LengthAwarePaginator
    ▼
Model（app/Model/**）
    │  · Eloquent，仅声明表名、$casts、$fillable
    ▼
Database
```

**分层铁律**（从代码实际约束归纳）：

- Controller 不写业务判断，只做 `validate` 和结果映射。
- Service 不直接拼 SQL，全部经由 Repository。
- Repository 不包含业务分支判断（对账的 `matchLine` 例外，它属于纯映射）。
- 跨表事务由 Service 通过 `DatabaseManager::transaction()` 开启。
- 上游 HTTP 调用只出现在 `Service/Remittance/Yaband/` 内。

## 2. 路由挂载（双前缀）

`bootstrap/app.php`：

```php
->withRouting(
    api: __DIR__.'/../routes/api.php',
    commands: __DIR__.'/../routes/console.php',
    health: '/up',
    apiPrefix: '',
    then: function (): void {
        Route::middleware('api')->prefix('api')->name('legacy.')->group(__DIR__.'/../routes/api.php');
        Broadcast::routes(['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']]);
    },
)
```

结果：**同一份路由被注册两次**。

| 访问方式 | 路由名 | 说明 |
| --- | --- | --- |
| `GET /health` | `api.health` | 规范路径（无前缀） |
| `GET /api/health` | `legacy.api.health` | 兼容旧客户端 |
| `POST /user/login` | 无命名 | 规范路径 |
| `POST /api/user/login` | `legacy.*` | 兼容旧客户端 |

代码中判断「当前是会员侧还是员工侧」时，会同时检查 `routeIs('support.member.*')` 与 `routeIs('legacy.support.member.*')`，新增路由时若依赖路由名分支，必须同样处理。

## 3. 统一响应

### 3.1 数据结构

`app/Common/Result.php`：

```php
Result::success(mixed $data = null, string $msg = '操作成功')   // code = 0
Result::fail(string $msg, int $code, mixed $data = null)       // code 必须非 0
```

`app/Common/ResponseResult.php` 序列化为：

```json
{ "code": 0, "msg": "操作成功", "data": {} }
```

- `data` 为 `null` 时输出 `{}`（空对象），不是 `null`。
- `code` 为业务码；`0` 表示成功。部分接口直接用 HTTP 状态码作为业务码（400/403/404/409/422/502/503）。

### 3.2 HTTP 状态码映射

不同 Controller 的映射策略不同，归纳如下：

| 场景 | HTTP 状态 |
| --- | --- |
| 成功 | 200 |
| 参数校验失败 | 422（HTTP 保持 422，业务 `code=400`） |
| 会员令牌缺失 / 失效 | 401 |
| 越权 / 令牌类型不符 | 403 |
| 资源不存在 | 404 |
| 业务冲突（状态不允许、版本过期、锁冲突） | 409 |
| 上游不可用 / 未开通 | 503 |
| 上游返回与本地不一致 | 502 |
| 限流 | 429 |

多数 Controller 使用 `ResponseResult::json($result, $result->getCode())`，即业务码直接作为 HTTP 状态；少数（如 `MemberQuoteController`）显式映射为 409 / 503。

### 3.3 分页

`app/Common/PaginationPayload.php`：

```json
{
  "list": [],
  "total": 0,
  "page": 1,
  "page_size": 20,
  "total_pages": 0
}
```

- 每页条数由 Repository 固定：大多数列表 `20`，对账明细 `30`。
- `page` 参数统一校验 `between:1,1000000`。

## 4. 异常渲染

`bootstrap/app.php` 的 `withExceptions`：

1. `shouldRenderJsonWhen(fn () => true)`：**所有**异常都以 JSON 返回。
2. `respond()` 拦截所有 `>= 400` 的响应，重写为统一结构：

| 场景 | HTTP 状态 | `code` |
| --- | --- | --- |
| 401 | 401 | 401 |
| 403 | 403 | 403 |
| 404 | 404 | 404 |
| 405 | 405 | 405 |
| 429 | 429 | 429 |
| ≥500 | 原状态码 | 原状态码 |
| 其他 | 原状态码 | 原状态码 |
| `ValidationException` | **422**（原状态码） | **400**（`data` 为字段错误表） |

注意：`ValidationException` 的 `code` 固定为 `ErrorCode::INVALID_PARAMS = 400`，但 **HTTP 状态仍为 422**。

业务代码中 `abort(409, '...')` 抛出的 `HttpException` 也会被渲染为 `{"code":409,"msg":"...","data":{}}`，自定义消息会被覆盖为「请求失败」，因此需要保留业务文案时必须返回 `Result`。

## 5. 并发控制

系统使用三类并发保护：**缓存锁**、**数据库行锁**、**数据库唯一约束**。

### 5.1 缓存锁（`Cache::lock`）

| 锁名 | TTL | 获取方式 | 保护对象 |
| --- | --- | --- | --- |
| `remittance-checkout:{quoteReference}` | 75s | `get()` 立即失败 | 同一报价的重复下单 |
| `remittance-order:{reference}` | 40s | `get()` 立即失败 | 同一订单的并发查单 |
| `yaband-remit:kyc:{memberId}` | 75s | `get()` / `block(3)` | 开户、IDV、资料提交、补件、注销的会员级串行化 |
| `yaband-remit:materials:{reference}` | 45s | `get()` 立即失败 | 同一补件任务的并发提交 |
| `yaband-remit:bearer:{sha256(base_url\|mid)}` | 20s | `block(12)` | 雅本 Token 刷新 |
| `yaband-remit:reference-rate:{sha256(base_url\|mid)}` | 45s | `block(3)` | 参考汇率刷新 |

锁获取失败统一返回 409，提示「正在处理 / 请稍后重试」，**不排队重试业务动作**。

### 5.2 数据库行锁（`lockForUpdate`）

| 位置 | 锁定对象 | 目的 |
| --- | --- | --- |
| `RemittanceCouponRepository::lockMember()` | `users` 行 | 会员级串行化：下单、优惠券、Push 提醒、注销 |
| `MemberClosureRepository::lock()` | 注销申请行 | 审核 / 执行的状态迁移 |
| `UserRepository::lockMember()` | `users` 行 | 登录与注销收尾串行化 |
| `AgreementDraftRepository::lock()` | 协议草稿行 | 修订号比对 |
| `ReconciliationRepository::lockLine()` | 对账明细行 | 复核幂等 |
| `PushReminderPlanRepository::lock()` | 提醒计划行 | 启停与投递判定 |
| `SupportTicketRepository::find(..., lock: true)` | 工单行 | 版本号比对 |

**固定加锁顺序**（避免死锁）：申请行 → 会员行。`MemberClosureExecutionService::prepare()` 与 `complete()` 均遵循此顺序。

### 5.3 唯一约束与 `createOrFirst`

幂等写入统一使用 Laravel 的 `createOrFirst()`：

| 表 | 唯一键 | 幂等语义 |
| --- | --- | --- |
| `remittance_orders` | `quote_reference` | 一份锁汇报价只产生一个订单 |
| `remittance_coupons` | `request_id` | 同一发放请求只产生一张券 |
| `member_notifications` | `request_id` | 同一发送请求只产生一条消息 |
| `support_messages` | `(member_id, sender_id, client_id)` | 客户端重发不重复落库 |
| `support_tickets` | `(member_id, client_id)` | 会员重复提交只保留一张工单 |
| `support_ticket_updates` | `(ticket_id, version)` / `(ticket_id, client_id)` | 员工回复幂等 + 乐观锁 |
| `remittance_reconciliation_batches` | `digest` | 相同内容不重复建批次 |
| `yaband_material_requests` | `question_id` | 同一 qno 只建一个任务 |
| `push_reminder_sends` | `(plan_id, member_id)` | 每人每计划只发一次 |
| `member_push_devices` | `client_hash` / `token_id` | 设备与会话一对一 |

写入后必须**回读并比对**关键字段，若与本次请求不一致则返回 409（表示该幂等键已被其他请求占用）。示例见 `MemberNotificationService::send()`、`SupportTicketService::create()`。

### 5.4 乐观锁

- 规则配置：`remittance_rules.revision_id` 与请求 `revision_id` 比对。
- 协议草稿：`remit_agreement_drafts.revision`（UUID）。
- 收款资料草稿：`member_payout_account_drafts.revision`（UUID）。
- 工单：`support_tickets.version` 递增。
- 补件提交：`yaband_material_requests.submission_hash`。

## 6. 事务边界

| 业务 | 事务内容 | 事务外 |
| --- | --- | --- |
| 规则保存 | 写 `remittance_rules` + 追加 `remittance_rule_revisions` | — |
| 下单 | 会员行锁、订单 `createOrFirst`、优惠券 `hold` | 上游支付请求、保存交易号 |
| 状态同步 | 会员行锁、更新订单三状态、同步优惠券、写站内通知 | 广播刷新 |
| 通知发送 | 写 `member_notifications` | 广播、推送入队（`afterCommit`） |
| 注销执行 | 申请行锁 + 会员行锁 + 关闭登录 + 撤令牌 + 写完成状态 | 上游 `close_account` |
| 对账导入 | 建批次 + 匹配 + 批量插明细 | — |
| 工单回复 | 工单行锁 + 版本校验 + 写更新 + 写通知 | 广播 |

**外部 HTTP 调用一律在数据库事务之外**，或至少在事务内最后一步。原因：上游超时（10s）会长时间占用行锁。

例外：`MemberMaterialService::record()` 在上游调用之后仍需写状态，但它把「预留 submission_id」与「保存结果」拆成两次事务。

## 7. 幂等策略汇总

| 场景 | 幂等键来源 | 行为 |
| --- | --- | --- |
| 会员下单 | `quote_reference` | 同一报价返回原订单，不重复请求支付 |
| 支付请求 | `payment_request_hash` | 参数变化则 409；相同则复用 `payment_request_id` |
| 通知发送 | `request_id`（客户端/服务端 UUID） | 相同请求返回原消息 |
| 客服消息 | `client_id`（客户端 UUID） | 相同 client_id 返回原消息 |
| 工单创建 | `client_id` | 相同 client_id 返回原工单 |
| 工单回复 | `client_id` + `version` | 重复提交返回当前详情 |
| 优惠券发放 | `request_id` + `issue_fingerprint` | 指纹不符则 409 |
| 补件提交 | `submission_id` + `submission_hash` | 内容变化则 409，要求原样重试 |
| 对账导入 | `sha256(settlement_date + entries)` | 相同内容复用原批次 |
| 注销执行 | `execution_request_id`（首次固定 UUID） | 已有请求只能「核实」，不能重发 |
| 雅本开户 | `create_request_id`（首次固定 UUID） | 重试复用同一请求编号 |
| 查单 | `provider_trade_id` + 订单锁 | 只查询，不创建资金动作 |

## 8. 时间与金额约定

### 8.1 金额

- 所有金额字段为 **整数最小单位**：`principal_minor`（欧分）、`payout_minor`（人民币分）、`base_fee_minor`、`channel_fee_minor`、`total_payable_minor`。
- 向上游发送时转换为两位小数字符串：`sprintf('%d.%02d', intdiv($minor, 100), $minor % 100)`。
- 上游返回的金额用**字符串精确比较**，绝不转 float。
- 汇率使用「万分位整数」`rate_ten_thousandths`：`80540` 表示 `8.0540`。

### 8.2 舍入

`QuoteCalculator` 与 `RemittanceRuleService` 统一使用「加 5000 再整除 10000」实现四舍五入：

```php
$payout      = intdiv($principalMinor * $rateTenThousandths + 5_000, 10_000);
$channelFee  = intdiv($principalMinor * $channelFeeBasisPoints + 5_000, 10_000);
$customerRate= intdiv($rate * (10_000 - $spread) + 5_000, 10_000);
$discount    = intdiv($baseFee * $discountBps + 5_000, 10_000);
```

### 8.3 时间

- 数据库存 UTC；`config/app.php` 的 `timezone` 硬编码为 `UTC`。
- 仪表盘按 **Europe/Madrid** 自然日切分，再转换为应用时区做区间查询。
- 对外输出统一 `toISOString()`（UTC，带 `Z`）。
- 上游时间戳（`deadline_at`、`expires_at`）为 Unix 秒。

## 9. 配置注入与单例

- Service 使用 `#[Singleton]` 属性（`Illuminate\Container\Attributes\Singleton`）注册为容器单例。
- 需要外部实现的适配器通过接口绑定（`AppServiceProvider::register()`）。
- 配置读取集中在 `config/remit.php`、`config/yaband_remit.php`、`config/member_push.php`，代码内不直接读 `env()`。

## 10. 已知的设计取舍

| 取舍 | 原因 |
| --- | --- |
| 不做自动重试上游支付 | 上游可能已受理，重放会重复扣款；改为「查询 + 人工核实」 |
| 状态以主动查询为准，通知只作触发信号 | 通知签名算法首次与重发可能不同，且可能漏发 |
| 会员与员工共用 `users` 表 | 用 `is_platform_staff` 区分；令牌名 `platform` 隔离权限 |
| 上游返回的未知状态码拒绝落库 | 避免把未知状态误判为成功或失败 |
| 所有列表接口返回 `{list,...}` | 前端统一分页组件 |
