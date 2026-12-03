# 流程：上游回调

## 1. 入口

```
POST /callbacks/yaband/remit/{event}
```

`event` ∈ `transaction`、`kyc`。路由用 `whereIn` 限制，其他值 404。

## 2. 处理时序

```mermaid
sequenceDiagram
    participant Up as 雅本
    participant Cb as YabandRemitCallbackController
    participant V as CallbackVerifier
    participant Cfg as config
    participant Orders as RemittanceOrderService
    participant KYC as MemberKycService
    participant Mat as MemberMaterialNoticeService

    Up->>Cb: POST JSON
    Cb->>Cb: 绑定 Verifier？否则 503
    Cb->>Cb: isJson？否则 415
    Cb->>Cb: 正文 ≤262144？否则 413
    Cb->>Cb: json_decode 且 sign 非空？否则 422
    Cb->>V: verifies(event, rawBody, payload)
    alt 验签失败
        Cb-->>Up: 403
    end
    Cb->>Cb: data = payload.data 或 payload
    Cb->>Cfg: mid 配置
    alt mid 不匹配
        Cb-->>Up: 403
    end
    alt event = transaction
        Cb->>Orders: refreshNotified(order_id, trade_id)
    else data.type = question
        Cb->>Mat: receive(data)
    else event = kyc 且 type = kyc
        Cb->>KYC: refreshNotified(uid)
    end
    alt 结果失败
        Cb-->>Up: 对应状态码（触发重试）
    else 成功
        Cb-->>Up: 200 "ok"
    end
```

## 3. 逐层校验

| 层 | 校验 | 失败状态 |
| --- | --- | --- |
| 1 | `YabandRemitCallbackVerifier` 已绑定 | 503 |
| 2 | `Content-Type: application/json` | 415 |
| 3 | 正文 ≤262144 字节 | 413 |
| 4 | JSON 可解析且 `sign` 是非空字符串 | 422 |
| 5 | 验签通过 | 403 |
| 6 | `data.mid` 等于配置 MID | 403 |
| 7 | 事件类型字段合法 | 422 |
| 8 | 业务处理成功 | 业务码 |

## 4. 三种业务分支

### 4.1 交易通知（`event=transaction`）

要求：

```php
$data['type'] === 'transaction'
is_string($data['order_id'])
is_string($data['trade_id'])
```

处理：

```php
$orders->refreshNotified($order_id, $trade_id);
```

`refreshNotified()`：

```
1. order_id 是 UUID、trade_id 非空且 ≤64，否则 422
2. 查订单（不带会员条件）
3. 订单不存在 或 provider_trade_id !== trade_id → 404
4. 调用 refresh(order.reference) 主动查单
```

**回调不携带资金状态**，只用于触发查询。

### 4.2 KYC 通知（`event=kyc`，`type=kyc`）

要求：

```php
$data['type'] === 'kyc'
$user = $data['user']（可能是 JSON 字符串）
$uid 存在、非空、≤64
```

处理：

```php
$kyc->refreshNotified($uid);
```

`refreshNotified()`：

```
1. findByUid(uid) 定位绑定，找不到 404
2. 会员锁内重查绑定
3. queryKyc 主动查询
4. syncState 保存并可能发通知
```

### 4.3 补件通知（`event=kyc`，`type=question`）

要求由 `MemberMaterialNoticeService::decodeUser()` 严格校验：

| 字段 | 规则 |
| --- | --- |
| `qno` | 非空字符串 ≤200 |
| `q_description` | 非空 ≤65535 字节 |
| `timeout_at` | 整数 1–2147483647 |
| `user` | **必须是 JSON 字符串** |
| `transaction` | **必须是 JSON 字符串** |
| `user.uid` | 非空、≤64 |
| `user.external_uid` | 非空、≤64 |
| `transaction` 解析结果 | 必须是空数组 `[]` |

处理流程见 [07-material.md](07-material.md)。

## 5. 响应约定

| 情况 | 响应 | 上游行为 |
| --- | --- | --- |
| 成功 | `200 text/plain "ok"` | 停止重试 |
| 验签失败 | 403 | 可能重试 |
| 找不到本地记录 | 404 | 可能重试 |
| 会员锁占用 | 409 | 会重试 |
| 上游查询失败 | 503 | 会重试 |
| 数据格式错误 | 422 | 会重试 |

**设计原则**：本地失败不返回 200，让上游重试；成功才返回 200。

## 6. 验签实现细节

```php
$decoded = json_decode($body, true, 64, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
if (! is_array($decoded) || $decoded !== $payload) return false;   // 防参数污染
$signature = $decoded['sign'];
if (preg_match('/\A[a-f0-9]{64}\z/', $signature) !== 1) return false;

$data = array_key_exists('data', $decoded) ? $decoded['data'] : $decoded;
$allowedTypes = $event === 'kyc' ? ['kyc', 'question'] : ['transaction'];
if ($data['mid'] !== $merchantId || ! in_array($data['type'], $allowedTypes, true)) return false;

unset($data['sign']);
ksort($data);
foreach ($data as $key => $value) {
    if (is_array($value)) $value = json_encode($value, JSON_THROW_ON_ERROR);
    elseif (is_bool($value)) $value = $value ? 'true' : 'false';
    $pairs[] = $key.'='.(string)$value;
}
return hash_equals(hash_hmac('sha256', implode('&', $pairs), $secretKey), $signature);
```

关键差异（相对请求签名）：

| 项 | 请求签名 | 回调验签 |
| --- | --- | --- |
| JSON 选项 | 不转义 Unicode / 斜杠 | 默认 |
| `null` | 替换为 `""` | 保留 |
| 排序范围 | data + 顶层 | 仅 data |

**不能复用请求签名的实现**，否则验签必然失败。

## 7. 幂等性

回调本身不写业务状态，只触发查询，因此：

- 重复回调 → 重复查询 → 结果相同（`saveProviderState` 幂等）。
- 通知消息只在关键状态**首次**变化时创建（比较旧值）。
- 补件任务用 `question_id` 唯一约束，重复通知复用原任务。
- 补件提醒用 UUID v5 固定 `request_id`，重复通知不重复发消息。

## 8. 安全边界

| 风险 | 防护 |
| --- | --- |
| 伪造回调 | HMAC 验签 + `mid` 校验 |
| 参数污染 | 原始 body 重新解析并与入参全等比较 |
| 超大请求 | 262144 字节上限 |
| 重放 | 不写状态，只触发查询；查询结果幂等 |
| 越权触发他人订单 | `refreshNotified` 要求 `trade_id` 与本地绑定一致 |
| 敏感信息落库 | 回调原文不写库，只保留核对后的状态 |

## 9. 联调检查

1. `YABAND_REMIT_CALLBACK_VERIFICATION_ENABLED=true`
2. `YABAND_REMIT_MID` 与 `YABAND_REMIT_SECRET_KEY` 均已配置
3. `php artisan remit:check-yaband` 显示「回调验签：已注册」
4. 上游通知地址指向 `https://{domain}/callbacks/yaband/remit/transaction` 与 `/kyc`

## 10. 失败排查

| 返回 | 排查方向 |
| --- | --- |
| 503 | 验签器未注册（开关或配置） |
| 415 | 上游未使用 `application/json` |
| 413 | 正文过大（可能被注入） |
| 422 | 字段缺失或 `sign` 格式错误 |
| 403 | 密钥不一致、`mid` 不一致、或上游算法与本地实现不同 |
| 404 | 订单/交易未关联，或 UID 未绑定 |
| 409 | 并发处理，上游重试即可 |
