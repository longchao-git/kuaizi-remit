# 项目概览

## 1. 业务定位

筷子闪汇（Kuaizi Remit）是一个面向西班牙华人市场的跨境汇款产品。用户在移动 App 内完成实名认证后，用欧元付款，收款方在中国以人民币到账。

后端承担四类职责：

1. **会员 App 服务**：登录、实名认证、报价、下单、订单查询、优惠券、站内消息、客服、协议阅读、账号注销。
2. **运营后台服务**：经营仪表盘、订单管理、规则与费率配置、补件管理、优惠券发放、Push 提醒、客服工单、对账结算、员工角色与审计。
3. **上游通道适配**：封装雅本汇款（Yaband）的 KYC、身份验证、资料提交、补件、支付下单、交易查询、注销接口，并对所有上游返回做严格校验。
4. **资金与合规控制**：报价锁汇、优惠券核销、状态对账、账号注销资金门禁。

## 2. 系统边界

```
┌────────────────────┐        ┌────────────────────┐
│  App（uni-app）     │        │  Admin（Vue 3）     │
│  ../app            │        │  ../admin          │
└─────────┬──────────┘        └─────────┬──────────┘
          │ HTTPS + Bearer              │ HTTPS + Bearer
          └──────────────┬──────────────┘
                         ▼
              ┌──────────────────────┐
              │  backend（Laravel）   │
              │  /        /api        │
              └───┬──────────┬────────┘
                  │          │
      ┌───────────▼──┐   ┌───▼─────────────┐
      │ MySQL/SQLite │   │ 雅本汇款 API      │
      │ Cache / Queue│   │ remittestv2.*    │
      └──────────────┘   └─────────────────┘
                  │
      ┌───────────▼──────────────┐
      │ UniPush 转发服务（可选）    │
      │ REmit_PUSH_BRIDGE_URL     │
      └───────────────────────────┘
```

本仓库是 monorepo，与后端同级的目录：

| 目录 | 说明 |
| --- | --- |
| `../app` | uni-app（Vue 3 + TypeScript）移动端，调用本后端 App 接口 |
| `../admin` | Vue 3 管理后台，调用本后端 `/user/*` 与 `/admin/remittance/*` 接口 |
| `../deploy` | 独立测试环境部署配置 |

## 3. 上下游依赖

### 3.1 上游：雅本汇款

通过 `config/yaband_remit.php` 配置，`app/Service/Remittance/Yaband/` 封装。使用到的上游接口：

| 上游路径 | 用途 | 本地入口 |
| --- | --- | --- |
| `POST /api/auth/login` | 获取 Bearer Token | `YabandTransport::token()` |
| `POST /api/kyc/new` | 创建汇款用户，返回 UID | `YabandRemitClient::createMember()` |
| `POST /api/kyc/query` | 查询 KYC / 汇款资格状态 | `YabandRemitClient::queryKyc()` |
| `POST /api/kyc/idv` | 获取身份验证（IDV）跳转地址 | `YabandRemitClient::startIdv()` |
| `POST /api/kyc/profile` | 提交身份资料 | `YabandRemitClient::submitProfile()` |
| `POST /api/materials/update` | 回复补件问卷 | `YabandRemitClient::submitMaterials()` |
| `POST /api/kyc/close_account` | 注销上游账号 | `YabandRemitClient::closeAccount()` |
| `POST /api/transaction/payment` | 机构模式下单 | `YabandRemitClient::submitPayment()` |
| `POST /api/whitelable/transaction/payment` | 白标模式下单 | 同上（`$whiteLabel = true`） |
| `POST /api/transaction/query` | 机构模式查单 | `YabandRemitClient::queryTransaction()` |
| `POST /api/whitelable/transaction/query` | 白标模式查单 | 同上 |
| `POST /api/whitelable/transaction/queryExchangeRate` | EUR→CNY 参考汇率 | `YabandRemitClient::queryReferenceRate()` |

上游能力采用**接口注入**策略（`app/Service/Remittance/Yaband/Contract/`）：

| 接口 | 作用 | 未绑定时的行为 |
| --- | --- | --- |
| `YabandRemitSigner` | 请求签名 | 所有出网调用抛 `YabandException`，接口返回 503 |
| `YabandRemitCallbackVerifier` | 回调验签 | 回调入口 `abort(503)` |
| `YabandRateLock` | 真实锁汇 | 报价降级为 `local_estimate`，`can_submit=false` |
| `YabandCheckoutTerms` | 本人收款账户与结算参数 | 账户列表与下单返回 503 |

当前默认注册的签名实现是 `YabandRemitHmacSigner`（当 `YABAND_REMIT_SECRET_KEY` 非空时）；回调验签实现 `YabandRemitHmacCallbackVerifier` 需要额外开启 `YABAND_REMIT_CALLBACK_VERIFICATION_ENABLED=true`。

### 3.2 下游：推送转发服务

`config/member_push.php` 配置。`MemberPushService::deliver()` 向 `REMIT_PUSH_BRIDGE_URL` 发送：

```json
{ "cid": "...", "notice_id": "123", "request_id": "32位十六进制" }
```

要求返回 `{"accepted": true}`。该服务由外部提供（UniPush 转发），后端不直接对接厂商 SDK。

### 3.3 实时通知：Reverb

`BROADCAST_CONNECTION=reverb` 时启用。后端只广播「有变化」的信号，不广播业务正文：

| 频道 | 授权规则 | 事件 |
| --- | --- | --- |
| `users.{id}` | 令牌持有人 ID 等于频道 ID | `notifications.changed`、`support.message`、`support.read`、`coupons.changed` |
| `support.staff` | 拥有 `remit:support:reply` 权限的员工 | `support.message`、`support.read` |

客户端通过 `POST /api/broadcasting/auth` 申请私有频道签名（`Broadcast::routes` 已挂在 `/api` 前缀下）。

## 4. 运行时拓扑

| 组件 | 生产建议 | 本地默认 |
| --- | --- | --- |
| Web 服务 | Nginx + PHP-FPM / Octane | `php artisan serve` |
| 数据库 | MySQL 8 | SQLite |
| 缓存 | Redis 或数据库 | `database` |
| 队列 | Redis + `queue:work` 常驻 | `database` + 手动 `queue:work` |
| 调度 | crontab 执行 `schedule:run` 每分钟 | 手动执行命令 |
| WebSocket | Reverb 常驻进程 + WSS 反向代理 | `php artisan reverb:start` |

> 关键约束：所有并发锁（订单锁、会员锁、雅本 Token 锁）依赖 Cache。多进程部署必须使用**共享持久化缓存**（Redis 或数据库），不能使用 `array` 驱动。

## 5. 关键业务概念

| 概念 | 含义 |
| --- | --- |
| 报价（Quote） | 一次 EUR→CNY 试算结果快照，保存为 `remittance_quote_records`，有 UUID `reference` |
| 锁汇（Rate Lock） | 上游确认的汇率锁定；只有 `mode=locked && can_submit=true` 的报价能下单 |
| 草稿（Draft） | 会员保存的试算记录，仅 `mode=local_estimate` 可保存 |
| 订单（Order） | 一次正式汇款，`reference` 同时作为雅本的 `order_id` |
| 交易号（Trade ID） | 雅本返回的 `trade_id`，订单成功下单后写入 |
| 补件（Material / Question） | 雅本要求会员补充资料的任务，用 `question_id`（qno）标识 |
| 用途声明（Declaration） | 资金来源 `source_of_funds` + 用途 `purpose` + 说明 `explanation`，加密存储 |
| 结算批次（Reconciliation Batch） | 一次对账 CSV 导入，按内容摘要去重 |
| 注销申请（Closure） | 会员提交 → 员工审核 → 单独执行上游停用 → 关闭本地登录 |
