# 流程：订单状态同步

## 1. 触发方式

| 方式 | 入口 | 频率限制 |
| --- | --- | --- |
| 会员主动查单 | `POST /app/remittance/orders/{ref}/refresh` | 6/分钟 |
| 员工主动查单 | `POST /admin/remittance/orders/{ref}/refresh` | 15/分钟 |
| 交易回调 | `POST /callbacks/yaband/remit/transaction` | 上游控制 |
| 定时补偿 | `remit:sync-orders` | 每分钟，按间隔与批量 |

四条路径**共用同一套核心逻辑** `refreshOrder()`，保证状态口径一致。

## 2. 核心时序

```mermaid
sequenceDiagram
    participant Caller as 调用方
    participant S as RemittanceOrderService
    participant Lock as 缓存锁
    participant Order as RemittanceOrderRepository
    participant Member as YabandRemitMemberRepository
    participant Client as YabandRemitClient
    participant Up as 雅本 API
    participant DB as 数据库
    participant Coupon as RemittanceCouponRepository
    participant Notice as MemberNotificationService

    Caller->>S: refresh(reference)
    S->>Lock: get remittance-order:reference 40s
    alt 获取失败
        S-->>Caller: 409 订单正在更新
    end
    S->>Order: find(reference, null)
    alt 不存在
        S-->>Caller: 404
    end
    opt 补偿模式
        S->>Order: isSyncDue(order, before)
        alt 未到期
            S-->>Caller: null（跳过）
        end
    end
    S->>Order: markSyncAttempt(order)
    S->>Client: queryTransaction(uuid, trade_id, white_label)
    Client->>Up: POST /api/transaction/query
    Up-->>Client: transaction_info
    Client->>Client: 校验 order_id 与 trade_id
    S->>Member: findFor(member) 若响应带 uid
    S->>S: matchesPaymentTerms
    S->>S: supportedState 三码白名单
    S->>DB: saveState 事务
    DB->>Coupon: lockMember
    DB->>Order: saveProviderState
    DB->>Coupon: syncOrder
    DB->>Notice: send 若关键状态变化
    S->>Notice: refreshInbox 事务外
    S-->>Caller: 订单视图
```

## 3. 前置校验

| # | 校验 | 失败 |
| --- | --- | --- |
| 1 | 缓存锁 | 409 订单正在更新，请稍后重试 |
| 2 | 订单存在 | 404 订单不存在 |
| 3 | 补偿模式下 `isSyncDue` | 返回 `null`（不报错） |
| 4 | `provider_trade_id` 非空 | 409 订单尚未取得雅本交易编号 |

## 4. 上游调用

```php
$this->orders->markSyncAttempt($order);   // 先记录尝试，失败也算
$reply = $this->yaband->queryTransaction((string) Str::uuid(), $order->provider_trade_id, $order->white_label);
```

`markSyncAttempt()` 在任何上游调用之前执行，保证：

- 失败订单也会进入退避队列，不会无限重试。
- `provider_sync_attempted_at` 与 `provider_checked_at` 语义分离：
  - `provider_sync_attempted_at`：尝试时间（含失败）
  - `provider_checked_at`：成功核实时间

## 5. 响应核对

### 5.1 结构

```php
$transaction = $reply['transaction_info'] ?? null;
if (! is_array($transaction)) return 502;
```

### 5.2 归属

| 检查 | 失败 |
| --- | --- |
| `order_id === order.reference` | 502 雅本返回的交易与订单不匹配 |
| `trade_id === order.provider_trade_id` | 同上 |
| `uid`（若存在）=== 绑定 UID | 502 雅本返回的用户与订单不匹配 |

### 5.3 金额

```php
$amount = sprintf('%d.%02d', intdiv($principal, 100), $principal % 100);
if (array_key_exists('amount', $transaction) && $transaction['amount'] !== $amount) return false;
if (array_key_exists('currency', $transaction) && $transaction['currency'] !== 'EUR') return false;
```

字段缺失时跳过（兼容历史响应），存在时必须精确匹配。

### 5.4 状态白名单

```php
in_array($income,   ['00'..'08'], true)
in_array($outgoing, ['01'..'07'], true)
in_array($refund,   ['00'..'07'], true)
```

任一不符 → 502「无法识别雅本返回的订单状态，请查询核实」，**不落库**。

## 6. 状态保存（`saveState()`）

```mermaid
sequenceDiagram
    participant S as RemittanceOrderService
    participant DB as 数据库事务
    participant Coupon as RemittanceCouponRepository
    participant Order as RemittanceOrderRepository
    participant Notice as MemberNotificationService
    participant BC as Reverb

    S->>S: 计算 title（关键状态变化）
    S->>DB: begin
    DB->>Coupon: lockMember(member)
    DB->>Order: saveProviderState(income, outgoing, refund, checked_at)
    DB->>Coupon: syncOrder(order, income, refund)
    opt title 非空
        DB->>Notice: send(request_id, title, body, order_reference, broadcast false)
    end
    DB-->>S: commit
    opt title 非空
        S->>BC: users.{member} notifications.changed
    end
```

### 6.1 关键状态变化

| 条件 | 标题 |
| --- | --- |
| `refund='04'` 且旧值不是 `04` | 汇款订单已退款 |
| `outgoing='05'` 且旧值不是 `05` 且 `income='00'` 且 `refund='00'` | 汇款已下发 |
| `income='00'` 且旧值不是 `00` 且 `refund='00'` | 已确认收到汇款付款 |

消息正文：`请在汇款订单查看详情。订单编号 {reference}`。

### 6.2 优惠券同步

```php
if ($income === '00' || in_array($refund, ['01','02','03','04'], true)) {
    // 核销
} elseif (in_array($income, ['05','06','07','08'], true) && $refund === '00') {
    // 释放
}
```

## 7. 补偿任务

```mermaid
sequenceDiagram
    participant Sched as 调度器
    participant Cmd as remit:sync-orders
    participant Svc as RemittanceOrderSyncService
    participant Repo as RemittanceOrderRepository
    participant Order as RemittanceOrderService

    Sched->>Cmd: 每分钟
    Cmd->>Svc: run(limit)
    Svc->>Svc: 校验 interval 与 batchSize
    Svc->>Repo: dueForSync(before, limit)
    Repo-->>Svc: 订单引用列表
    loop 每笔
        Svc->>Order: refreshIfDue(reference, before)
        alt null
            Svc->>Svc: skipped++
        else success
            Svc->>Svc: synced++
        else fail
            Svc->>Svc: failed++ 并写 warning 日志
        end
    end
    Svc-->>Cmd: {selected, synced, failed, skipped}
    Cmd-->>Sched: 退出码（failed>0 时非零）
```

### 7.1 候选查询

```sql
WHERE provider_trade_id IS NOT NULL
  AND (未结清条件)
  AND COALESCE(provider_sync_attempted_at, provider_checked_at, created_at) <= before
ORDER BY COALESCE(...) ASC, id ASC
LIMIT batchSize
```

「未结清」口径与 `hasUnsettled()` 一致：除已退款与「付款失败且无退款」外的全部状态。

### 7.2 配置校验

| 配置 | 范围 | 非法行为 |
| --- | --- | --- |
| `batch_size` / `--limit` | 1–100 | 抛 `InvalidArgumentException`，命令返回 `INVALID` |
| `interval_seconds` | 60–86400 | 同上 |

### 7.3 锁内二次确认

批次选出后，订单可能已被回调或其他进程更新。`refreshIfDue()` 在拿到订单锁后重新执行 `isSyncDue()`，不满足则返回 `null`（计入 `skipped`）。

## 8. 数据变化

| 表 | 字段 | 变化 |
| --- | --- | --- |
| `remittance_orders` | `provider_sync_attempted_at` | 每次尝试都更新 |
| `remittance_orders` | `income_code` / `outgoing_code` / `refund_code` | 校验通过后更新 |
| `remittance_orders` | `provider_checked_at` | 成功核实后更新 |
| `remittance_coupons` | `redeemed_at` / `order_reference` | 按规则核销或释放 |
| `member_notifications` | 新行 | 关键状态变化时 |

## 9. 状态码语义速查

| 场景 | 三码 | 会员看到 |
| --- | --- | --- |
| 刚下单 | `02/01/00` | 待确认付款 |
| 付款审核 | `04/01/00` | 付款审核中 |
| 已付款 | `00/01/00` | 已付款，汇款处理中 |
| 已下发 | `00/05/00` | 已下发 |
| 付款失败 | `05/01/00` | 付款未完成 |
| 下发失败 | `00/03/00` | 下发异常 |
| 退款中 | `00/05/02` | 退款处理中 |
| 已退款 | `00/05/04` | 已退款 |
| 退款失败 | `00/05/05` | 退款异常 |

## 10. 失败排查

| 返回 | 原因 | 处理 |
| --- | --- | --- |
| 409 订单正在更新 | 并发查单 | 稍后重试 |
| 409 订单尚未取得交易编号 | 下单未成功 | 检查下单流程 |
| 502 交易与订单不匹配 | 上游返回错误订单 | 人工核对 `trade_id` |
| 502 用户与订单不匹配 | UID 不一致 | 人工核对绑定 |
| 502 金额或币种不匹配 | 上游数据异常 | 人工核对，勿改库 |
| 502 无法识别状态 | 上游新增状态码 | 更新白名单后再查 |
| 503 暂无法查询 | 上游不可用 | 检查连通性与 Token |

## 11. 监控建议

| 指标 | 含义 |
| --- | --- |
| `provider_sync_attempted_at` 停滞 | 调度未运行或队列堵塞 |
| `failed` 计数持续 >0 | 上游异常或状态码变更 |
| `skipped` 占比高 | 并发查单过多或间隔配置过小 |
| `provider_checked_at` 与 `updated_at` 差距大 | 订单长期未核实 |
