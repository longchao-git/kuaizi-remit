# 筷子闪汇后端（kuaizi-remit / backend）

Laravel 13 + PHP 8.3 实现的跨境汇款 API。为西班牙的欧元（EUR）汇款到中国人民币（CNY）业务提供会员 App 接口、运营后台接口，并封装上游雅本（Yaband）汇款通道。

## 技术栈

| 项 | 版本 / 说明 |
| --- | --- |
| PHP | `^8.3`（`composer.json` 的 `config.platform` 固定为 `8.3.0`） |
| Laravel Framework | `^13.17` |
| 鉴权 | `laravel/sanctum ^4.4`，纯 Bearer Token（不使用 Cookie / Session 鉴权） |
| WebSocket | `laravel/reverb ^1.13`（私有频道广播） |
| 队列 | Laravel Queue，默认 `database` 驱动，队列名 `member-push` |
| 缓存 / 锁 | Laravel Cache，默认 `database` 驱动，用于分布式锁与上游 Token 缓存 |
| 测试 | PHPUnit `^12.5`，内存 SQLite |
| 代码风格 | Laravel Pint |

## 目录速览

```
backend/
├── app/
│   ├── Common/            统一响应封装（Result / ResponseResult / PaginationPayload）
│   ├── Console/Commands/  artisan 命令（创建账号、查单补偿）
│   ├── Constants/         错误码、状态原因字典
│   ├── Controller/        HTTP 入口（Admin/Platform 后台、Common 会员与公共）
│   ├── Jobs/              队列任务
│   ├── Middleware/        会员令牌、后台权限中间件
│   ├── Model/             Eloquent 模型（System / Remittance / Notification / Support）
│   ├── Permission/        权限常量与角色能力表
│   ├── Providers/         容器绑定、令牌校验、限流器
│   ├── Repository/        数据访问层
│   └── Service/           业务逻辑（Remittance / Notification / Support / System / Sms）
├── bootstrap/app.php      路由挂载、异常渲染、中间件配置
├── config/                应用配置（remit / yaband_remit / member_push 为业务配置）
├── database/migrations/   39 个迁移，定义全部表结构
├── routes/api.php         全部 API 路由
└── tests/                 单元测试与功能测试
```

## 文档索引

| 文档 | 内容 |
| --- | --- |
| [01-overview.md](01-overview.md) | 业务定位、系统边界、上下游依赖、运行时拓扑 |
| [02-architecture.md](02-architecture.md) | 分层架构、请求生命周期、响应约定、异常渲染、并发控制 |
| [03-structure.md](03-structure.md) | 目录与类职责映射、命名约定、新增功能落点 |
| [04-data-model.md](04-data-model.md) | 全部数据表字段、索引、外键、数据关系图 |
| [05-api-reference.md](05-api-reference.md) | 全部 HTTP 接口清单与请求/响应结构 |
| [06-state-machines.md](06-state-machines.md) | 订单状态码、KYC 状态、补件状态、注销与对账状态机 |
| [07-security.md](07-security.md) | 鉴权链路、权限矩阵、限流、数据加密与脱敏 |
| [08-configuration.md](08-configuration.md) | 环境变量与配置项说明 |
| [09-operations.md](09-operations.md) | 部署、队列、调度、运维命令、故障处理 |
| [modules/](modules/README.md) | 各业务模块功能说明 |
| [flows/](flows/README.md) | 关键数据流转设计（含时序图） |

## 快速开始

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8688
```

健康检查：`GET /health`（同时兼容 `GET /api/health`），返回 `{"code":0,"msg":"操作成功","data":{"status":"ok"}}`。

## 重要事实速记

- 路由同时挂载在根路径与 `/api` 前缀下（见 [02-architecture.md](02-architecture.md#2-路由挂载双前缀)）。
- 所有响应统一为 `{code, msg, data}`，`code = 0` 表示成功。
- 金额一律使用「最小货币单位整数」（欧分 / 分），汇率使用「万分位整数」，全程不使用浮点数。
- 会员令牌有效期 2 小时，员工令牌 8 小时；角色变更后旧员工令牌立即失效。
- 上游雅本的能力通过 `Contract/` 下的接口注入，未绑定接口时对应功能返回 503，不会伪造成功。
