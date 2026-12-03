# 目录结构与代码约定

## 1. 顶层结构

```
backend/
├── app/                    应用代码（PSR-4: App\ → app/）
├── bootstrap/app.php       应用引导：路由、异常、中间件
├── config/                 配置
├── database/
│   ├── factories/          测试工厂
│   ├── migrations/         39 个迁移
│   └── seeders/
├── docker/                 apply-env.php、entrypoint.sh
├── public/                 入口目录
├── resources/              Vite 资源（仅欢迎页使用）
├── routes/                 api.php / console.php / channels.php / web.php
├── storage/                日志、缓存、上传
├── tests/                  Feature / Unit / Support
├── Dockerfile
├── composer.json
└── phpunit.xml
```

## 2. app/ 目录职责

### 2.1 Common（统一返回）

| 类 | 职责 |
| --- | --- |
| `Result` | 只读值对象，承载 `data` / `msg` / `code`；`code=0` 成功 |
| `ResponseResult` | 把 `Result` 序列化为 `JsonResponse` |
| `PaginationPayload` | 构造 `{list,total,page,page_size,total_pages}`，校验分页参数 |

### 2.2 Constants

| 类 | 内容 |
| --- | --- |
| `Common/ErrorCode` | `INVALID_PARAMS=400`、`INVALID_CREDENTIALS=1001`、`USER_NOT_FOUND=40401`、`QUOTE_UNAVAILABLE=50301` |
| `Remittance/StatusReason` | 内置状态原因字典（3 条），供后台查询 |

### 2.3 Controller

```
Controller/
├── AbstractController.php         success() / fail() 快捷方法
├── Admin/Platform/                后台接口（13 个）
└── Common/                        会员与公共接口（17 个）
```

| 后台 Controller | 职责 |
| --- | --- |
| `SessionController` | 员工登录、当前用户、菜单、权限、登出 |
| `RemittanceDashboardController` | 经营仪表盘（1/7/30 天） |
| `RemittanceOrderController` | 订单列表、详情、主动查单 |
| `RemittanceQuoteRecordController` | 报价记录查询 |
| `RemittanceMarginController` | 毛利试算 |
| `RemittanceRuleController` | 规则读取/保存、运营配置、版本记录、试算预览 |
| `MemberClosureController` | 注销申请列表、审核、执行、核实 |
| `PlatformMemberController` | 会员查询、发送站内通知 |
| `PushReminderController` | 提醒计划与投递记录 |
| `ReconciliationController` | 对账导入、明细、复核、导出 |
| `PlatformRoleController` | 员工列表、角色分配、角色审计 |
| `PlatformAuditController` | 操作审计时间线 |
| `StatusReasonController` | 状态原因字典查询 |

| 会员 Controller | 职责 |
| --- | --- |
| `MemberSessionController` | 短信登录、本地登录、当前会话、登出 |
| `MemberKycController` | 认证状态、发起 IDV、提交资料 |
| `MemberMaterialController` | 补件列表/详情/提交（会员）、登记（员工） |
| `MemberQuoteController` | 报价试算 |
| `MemberOrderController` | 订单列表、详情、下单、查单、收款账户 |
| `MemberDraftController` | 试算草稿增删查 |
| `MemberPayoutAccountDraftController` | 收款资料草稿（脱敏） |
| `MemberNotificationController` | 站内消息列表、未读、已读 |
| `MemberPushDeviceController` | 推送设备注册/注销 |
| `MemberClosureController` | 注销申请提交与查询 |
| `RemittanceCouponController` | 优惠券（会员侧 + 员工侧复用） |
| `RemittanceAnnouncementController` | 公告 |
| `SupportMessageController` | 客服会话（会员 + 员工） |
| `SupportTicketController` | 工单（会员 + 员工） |
| `AgreementController` | 协议读取（公开）、编辑、保存草稿、发布 |
| `YabandRemitCallbackController` | 雅本回调（transaction / kyc / question） |
| `HealthController` | 健康检查 |

### 2.4 Model

按业务域分目录，**模型内不写业务方法**（`RemittanceCoupon::typeForDiscount()` 是唯一的静态映射）。

```
Model/
├── System/         User、SmsCode
├── Remittance/     RemittanceRule、RemittanceRuleRevision、RemittanceQuoteRecord、
│                   RemittanceOrder、RemittanceCoupon、RemittanceCouponTemplate、
│                   YabandRemitMember、YabandMaterialRequest、MemberClosureRequest、
│                   MemberPayoutAccountDraft、AgreementVersion、AgreementDraft、
│                   ReconciliationBatch、ReconciliationLine
├── Notification/   MemberNotification、MemberPushDevice、PushReminderPlan、
│                   PushReminderSend、PushReminderDelivery
└── Support/        SupportTicket、SupportMessage
```

`User` 使用 PHP 8 属性声明 `#[Fillable]`、`#[Hidden]`、`#[UseFactory]`（Laravel 13 新写法），其他模型混用 `$fillable` / `$casts` / `casts()` 方法。

### 2.5 Repository

```
Repository/
├── AbstractRepository.php         model() + query() 模板方法
├── System/                        User、SmsCode、PlatformAudit
├── Remittance/                    Rule、RuleRevision、QuoteRecord、Order、Coupon、
│                                  CouponTemplate、YabandRemitMember、MaterialRequest、
│                                  MemberClosure、PayoutAccountDraft、Agreement、
│                                  AgreementDraft、Reconciliation
├── Notification/                  Notification、PushDevice、PushReminderPlan/Send/Delivery
└── Support/                       SupportMessage、SupportTicket
```

约定：

- 类声明为 `final`，继承 `AbstractRepository`。
- `model()` 返回 `new Xxx` 实例。
- 需要 `lockForUpdate` 的方法显式提供 `bool $lock` 参数或独立方法名（`lock()`）。
- 分页方法返回 `LengthAwarePaginator`，页大小写死在 Repository 内。

### 2.6 Service

```
Service/
├── Remittance/                    汇款主域（16 个）
│   ├── QuoteCalculator            纯计算，无 IO
│   ├── RemittanceRuleService      规则读写 + 试算
│   ├── MemberQuoteService         会员报价 + 记录 + 毛利
│   ├── RemittanceOrderService     订单查询/格式化/状态同步
│   ├── RemittanceOrderSyncService 补偿查单
│   ├── MemberDraftService         试算草稿
│   ├── MemberPayoutAccountDraftService 收款资料草稿
│   ├── RemittanceDeclaration      用途声明校验
│   ├── RemittanceCouponService    优惠券
│   ├── AgreementService           协议
│   ├── MemberClosureService       注销审核
│   ├── MemberClosureExecutionService 注销执行
│   ├── ReconciliationService      对账
│   ├── ReconciliationCsv          CSV 解析
│   ├── RemittanceDashboardService 仪表盘
│   ├── StatusReasonService        状态原因
│   └── Yaband/                    雅本适配层（见下）
├── Notification/                  MemberNotification、MemberPush、PushReminder
├── Support/                       SupportMessage、SupportTicket
├── System/                        MemberSession、PlatformSession、SmsCode、
│                                  PlatformMember、PlatformRole、PlatformAudit、
│                                  Health、TestSmsLogin
└── Sms/                           SmsChannel 接口 + Log / Null 实现
```

雅本适配层：

```
Service/Remittance/Yaband/
├── Contract/
│   ├── YabandRemitSigner.php              请求签名接口
│   ├── YabandRemitCallbackVerifier.php    回调验签接口
│   ├── YabandRateLock.php                 锁汇接口
│   └── YabandCheckoutTerms.php            收款账户与结算参数接口
├── YabandTransport.php                    HTTP 传输 + Token 缓存 + 响应解析
├── YabandRemitClient.php                  业务接口封装 + 响应归属校验
├── YabandRemitHmacSigner.php              请求 HMAC-SHA256 实现
├── YabandRemitHmacCallbackVerifier.php    回调 HMAC-SHA256 实现
├── YabandKycStatus.php                    KYC 状态解析与引导文案
├── YabandPaymentRequest.php               支付字段表校验基类
├── YabandInstitutionPaymentRequest.php    机构模式
├── YabandWhiteLabelPaymentRequest.php     白标模式
├── YabandReferenceRateService.php         参考汇率缓存
├── YabandFailureMessage.php               上游错误码 → 固定中文提示
├── YabandException.php                    只携带接口路径与数值码
├── MemberKycService.php                   开户 / IDV / 资料 / 状态
├── MemberCheckoutService.php              下单编排
├── MemberMaterialService.php              补件任务
├── MemberMaterialNoticeService.php        补件通知落库
└── MemberMaterialReminder.php             补件提醒消息
```

### 2.7 Permission

| 类 | 内容 |
| --- | --- |
| `RemittancePermission` | 12 个权限字符串常量 |
| `PlatformRoles` | 角色 → 权限映射、管理员判定、`allows()` 校验 |

### 2.8 Middleware

| 类 | 作用 |
| --- | --- |
| `RequireMemberToken` | 要求非员工会员令牌；测试令牌禁止写资金类接口 |
| `RequirePlatformPermission` | 要求员工令牌且具备指定权限 |

### 2.9 Jobs

`SendMemberPush`：队列 `member-push`，`tries=3`，`timeout=15`，退避 `[30,120]` 秒。

### 2.10 Console Commands

| 命令 | 作用 |
| --- | --- |
| `remit:create-local-account` | 本地环境创建联调会员 |
| `remit:create-admin` | 创建 / 重置后台管理员 |
| `remit:sync-orders` | 补偿查询漏通知订单 |

`routes/console.php` 另注册了 `remit:check-yaband`、`remit:send-due-reminders` 与调度。

## 3. 命名约定

| 对象 | 约定 | 示例 |
| --- | --- | --- |
| Controller | 名词 + `Controller` | `MemberOrderController` |
| Service | 名词 + `Service` | `RemittanceOrderService` |
| Repository | 名词 + `Repository` | `RemittanceCouponRepository` |
| 模型 | 单数名词 | `RemittanceOrder` |
| 表名 | 复数蛇形 | `remittance_orders` |
| 权限常量 | `remit:资源:动作` | `remit:orders:view` |
| 令牌名 | 固定字符串 | `platform`、`remit-local`、`remit-local-sms`、`remit-test-sms` |
| 缓存锁 | `域:资源:标识` | `remittance-order:{uuid}` |

## 4. 新增功能的落点

| 需求 | 修改位置 |
| --- | --- |
| 新增 App 接口 | `routes/api.php` + `Controller/Common/` + `Service/` |
| 新增后台接口 | `routes/api.php`（`admin/remittance` 组）+ `Controller/Admin/Platform/` + 权限常量 |
| 新增表 | `database/migrations/` + `Model/` + `Repository/` |
| 新增上游接口 | `YabandRemitClient` + `YabandTransport` 复用 |
| 新增权限 | `RemittancePermission` 常量 + `PlatformRoles` 角色映射 + 路由中间件 |
| 新增队列任务 | `Jobs/` + `MemberPushService` 或独立调度 |
| 新增配置项 | `config/remit.php` 等 + `.env.example` + [08-configuration.md](08-configuration.md) |

## 5. 测试结构

```
tests/
├── Feature/    端到端 HTTP 测试（34 个文件）
├── Unit/       纯函数测试（8 个文件：PaginationPayload、QuoteCalculator、签名、字段表）
├── Support/    InstitutionPaymentFixture 等测试夹具
└── TestCase.php
```

`phpunit.xml` 将 `DB_CONNECTION` 覆盖为 `sqlite`、`DB_DATABASE=:memory:`，不连接本地 MySQL。

运行：

```bash
composer test                 # config:clear + artisan test
php vendor/bin/pint --test    # 代码风格
```
