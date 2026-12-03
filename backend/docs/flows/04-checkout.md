# 流程：下单支付

这是系统最复杂、风险最高的流程。核心目标：**同一份报价只产生一个订单，同一订单不重复扣款**。

## 1. 时序总览

```mermaid
sequenceDiagram
    participant App
    participant C as MemberOrderController
    participant S as MemberCheckoutService
    participant Lock as 缓存锁
    participant Q as QuoteRepository
    participant KYC as MemberKycService
    participant Terms as YabandCheckoutTerms
    participant Field as PaymentRequest
    participant DB as 数据库
    participant Client as YabandRemitClient
    participant Up as 雅本 API

    App->>C: POST /app/remittance/orders
    C->>C: 校验 quote_reference / payout_account / declaration
    C->>S: submit(member, quote, account, ip, declaration)
    S->>Q: findByReference(quote)
    S->>S: 归属 + mode=locked + can_submit
    S->>S: 签名器与结算适配器已绑定
    S->>Lock: get remittance-checkout:quote
    S->>DB: getForQuote(member, quote)
    S->>S: 校验用途声明
    S->>S: 报价有效期检查 #1
    S->>DB: findFor(member) 绑定
    alt 订单尚无 trade_id
        S->>KYC: status(member) 强制刷新
        KYC-->>S: 最新状态
    end
    S->>S: 要求 kyc_passed 与 remittance_enabled
    S->>S: 报价有效期检查 #2
    S->>Terms: prepare(member, snapshot, account, ip)
    Terms-->>S: {white_label, fields, replay_safe?}
    S->>S: 报价有效期检查 #3
    S->>S: 组装 fields + 校验声明一致性
    S->>Field: prepareFields(fields)
    Field-->>S: 规范化 fields
    S->>S: 计算 payment_request_hash
    S->>DB: reserve 事务
    S->>S: 报价有效期检查 #4
    S->>Client: submitPayment(fields, order_id, request_id)
    Client->>Up: POST /api/transaction/payment
    Up-->>Client: {trade_id, url, amount, currency, uid}
    Client->>Client: paymentMatches 五项核对
    S->>DB: savePayment(order, trade, url)
    S-->>C: {reference, payment_url}
    C-->>App: 200
```

## 2. 阶段拆解

### 阶段 A：报价与身份校验（锁外）

| # | 动作 | 失败 |
| --- | --- | --- |
| A1 | 报价存在且 `member_id` 匹配 | 404 |
| A2 | `mode='locked'` 且 `can_submit=true` | 409 |
| A3 | `YabandCheckoutTerms` 与 `YabandRemitSigner` 已绑定 | 503 |

### 阶段 B：加锁与基础校验

```php
$lock = Cache::lock('remittance-checkout:'.$quoteReference, 75);
if (! $lock->get()) return Result::fail('订单正在提交，请稍后查询', 409);
```

| # | 动作 | 失败 |
| --- | --- | --- |
| B1 | 取已有订单（同一报价） | — |
| B2 | 用途声明合法 | 422 |
| B3 | 已有订单的声明与本次一致 | 409 |
| B4 | 报价未过期（#1） | 409（已有 `trade_id` 时返回成功 + `payment_url=null`） |
| B5 | 绑定存在且 `uid` 非空 | 409 |

### 阶段 C：资格刷新

仅当订单**尚无 `trade_id`**（即首次下单或上次结果未知）时执行：

```php
$status = $this->kyc->status($member);
if ($status->isFail()) return $status;
$link = $this->members->findFor($member->id);
```

| # | 动作 | 失败 |
| --- | --- | --- |
| C1 | 重新查询 KYC | 上游错误原样返回 |
| C2 | `kyc_passed === true` 且 `remittance_enabled === true` | 409 |
| C3 | 报价未过期（#2） | 409 |

已有 `trade_id` 的订单重试**不再查询 KYC**，直接进入幂等返回。

### 阶段 D：结算参数准备

```php
$prepared = app(YabandCheckoutTerms::class)->prepare($member, [...$snapshot, 'declaration' => $declaration], $account, $ip);
```

| # | 动作 | 失败 |
| --- | --- | --- |
| D1 | 返回结构含 `white_label: bool` 与 `fields: array` | 502 |
| D2 | 报价未过期（#3） | 409 |
| D3 | `payee` 三字段与用户声明一致 | 502 |

字段组装：

```php
$fields = [...$prepared['fields'], 'uid' => $link->uid, 'currency' => 'EUR'];
unset($fields['order_id'], $fields['request_id'], $fields['type'], $fields['pay_method']);
$fields['amount'] = sprintf('%d.%02d', intdiv($principal, 100), $principal % 100);
```

移除的四个字段由后端统一写入，防止适配器伪造。

### 阶段 E：字段表校验

```php
$fields = $prepared['white_label']
    ? $this->whiteLabelPayment->prepareFields($fields)
    : $this->institutionPayment->prepareFields($fields);
```

在**订单预留之前**执行，非法参数不会占用订单与优惠券。

### 阶段 F：参数指纹

```php
$hash = hash_hmac('sha256', json_encode([$account, $prepared['white_label'], $fields]), config('app.key'));
```

指纹包含收款账户、模式、全部支付字段。任一变化都会导致后续比对失败。

### 阶段 G：订单预留

```mermaid
sequenceDiagram
    participant S as MemberCheckoutService
    participant DB as 数据库事务
    participant Coupon as RemittanceCouponRepository
    participant Order as RemittanceOrderRepository
    participant Closure as MemberClosureRepository

    S->>DB: begin
    DB->>Coupon: lockMember(member)  users FOR UPDATE
    DB->>Order: getForQuote(member, quote)
    alt 已存在
        Order-->>DB: order
    else 不存在
        DB->>Closure: approved(member)
        alt 已通过注销
            DB-->>S: 409
        end
        DB->>Coupon: firstOrderHeld(member)
        alt 已有首单券占用
            DB-->>S: 409
        end
        opt 快照带 coupon_id
            DB->>Coupon: ownedActive(coupon_id, member, lock)
            DB->>Coupon: hold(coupon_id, member, order)
        end
        DB->>Order: reserve(member, quote, snapshot, whiteLabel, hash, declaration)
    end
    DB-->>S: commit
```

`reserve()` 使用 `createOrFirst(['quote_reference' => $quote])`，唯一约束兜底并发。

### 阶段 H：幂等比对

| # | 条件 | 结果 |
| --- | --- | --- |
| H1 | `order.member_id !== member` | 409 |
| H2 | `payment_request_hash !== hash` | 409 支付请求与原订单不一致 |
| H3 | `provider_trade_id !== null` | 返回成功（幂等） |
| H4 | 订单不是新建 且 `replay_safe !== true` | 409 原支付请求尚未确认 |
| H5 | 报价已过期（#4，出网前） | 409 |

**H4 是资金安全的核心**：如果上次调用结果未知，且上游不保证同一 `request_id` 可安全重放，系统拒绝再次调用。

### 阶段 I：上游支付

```php
$result = $this->yaband->submitPayment([
    ...$fields,
    'order_id' => $order->reference,
    'request_id' => $order->payment_request_id,
], $order->white_label);
```

响应核对（`paymentMatches()`）：

| 字段 | 规则 | 不符后果 |
| --- | --- | --- |
| `order_id` | 等于本地 `reference` | 502，不保存交易号 |
| `trade_id` | 非空字符串 ≤64 | 502 |
| `uid` | 若存在，等于绑定 UID | 502 |
| `amount` | 若存在，精确等于两位小数字符串 | 502 |
| `currency` | 若存在，等于 `EUR` | 502 |

`payment_url` 校验失败时置 `null`，**不影响订单成功**。

### 阶段 J：保存与返回

```php
$this->orders->savePayment($order, $trade, $url);
return Result::success(['reference' => $order->reference, 'payment_url' => $payable ? $order->payment_url : null]);
```

`$payable = income_code ∈ {02,03} && refund_code === '00'`。

## 3. 数据写入汇总

| 表 | 操作 | 时机 |
| --- | --- | --- |
| `remittance_orders` | insert | 阶段 G |
| `remittance_coupons` | update `order_reference` | 阶段 G |
| `remittance_orders` | update `provider_trade_id`、`payment_url` | 阶段 J |
| `yaband_remit_members` | update `statuses` | 阶段 C |

## 4. 四种重试场景

### 场景 1：网络超时，客户端重试同一请求

```
阶段 G 返回原订单 → 阶段 H2 指纹一致 → H3 无 trade_id
→ H4 订单非新建，replay_safe=false → 409
```

结果：不会重复扣款，提示用户查询订单。

### 场景 2：上游已受理但响应丢失

同上，返回 409。用户查单（或后台查单）后拿到 `trade_id`，状态同步。

### 场景 3：上游已返回 trade_id，客户端重试

```
阶段 H3 命中 → 直接返回 {reference, payment_url}
```

结果：幂等成功。

### 场景 4：用户修改收款账户后重试

```
阶段 F 指纹变化 → 阶段 H2 不一致 → 409 支付请求与原订单不一致
```

结果：拒绝，避免用不同参数请求同一 `request_id`。

## 5. 并发保护

| 层级 | 机制 | 保护对象 |
| --- | --- | --- |
| 缓存锁 | `remittance-checkout:{quote}` 75s | 同一报价的并发下单 |
| 数据库唯一 | `remittance_orders.quote_reference` | 一报价一订单 |
| 会员行锁 | `users FOR UPDATE` | 券占用与首单资格 |
| 条件更新 | `coupons.hold()` 必须影响 1 行 | 券不被超发 |
| 事务重试 | `attempts: 3` | 死锁自动重试 |

## 6. 失败处理矩阵

| 失败点 | 本地状态 | 返回 | 后续动作 |
| --- | --- | --- | --- |
| 阶段 A | 无变化 | 404/409/503 | 无 |
| 阶段 B | 无变化 | 409/422 | 无 |
| 阶段 C | `statuses` 已更新 | 上游错误或 409 | 用户补齐认证 |
| 阶段 D | 无变化 | 502/409 | 用户重新报价 |
| 阶段 E | 无变化 | 502 | 联系客服（适配器配置问题） |
| 阶段 G | 订单 + 券已占用 | 409 | 用户查询原订单 |
| 阶段 H4 | 订单已占用，无 trade_id | 409 | **必须查询核实** |
| 阶段 I 超时 | 订单已占用，无 trade_id | 503 | 查询核实，不自动重放 |
| 阶段 I 响应不符 | 订单已占用，无 trade_id | 502 | 查询核实 |
| 阶段 J | 订单已有 trade_id | 200 | 正常 |

## 7. 客户端应如何处理

| 返回 | 客户端动作 |
| --- | --- |
| 200 + `payment_url` | 打开付款页 |
| 200 + `payment_url=null` | 订单已创建但当前不可付款，跳订单详情 |
| 409 订单正在提交 | 稍后查询订单列表 |
| 409 原支付请求尚未确认 | **不要重试**，跳订单详情并提示联系客服 |
| 409 锁汇已过期 | 重新报价 |
| 409 请先完成身份认证 | 跳认证页 |
| 503 | 稍后重试或联系客服 |

## 8. 后台可观测性

| 字段 | 用途 |
| --- | --- |
| `quote_reference` | 定位报价 |
| `payment_request_id` | 与上游对账 |
| `payment_request_hash` | 判断是否为同一请求 |
| `provider_trade_id` | 是否有上游交易 |
| `provider_sync_attempted_at` | 是否尝试过查单 |
| `provider_checked_at` | 最近一次成功核实 |
| `white_label` | 模式 |
| `quote_snapshot.expires_at` | 是否已过期 |
