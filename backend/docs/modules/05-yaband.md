# 雅本对接层

## 1. 职责

把雅本汇款的 HTTP 协议封装为强类型、可测试的业务方法，并保证：

- 所有出网请求都经过同一套鉴权与签名。
- 所有入站响应都经过归属、金额、币种、状态校验。
- 未知或可疑响应**绝不落库、绝不触发资金动作**。
- 错误信息不泄露上游原文与凭据。

## 2. 分层

```
MemberKycService / MemberCheckoutService / RemittanceOrderService / MemberMaterialService
        │  只调用语义方法
        ▼
YabandRemitClient
        │  业务路径 + 响应归属校验
        ▼
YabandTransport
        │  base_url 校验 + Token 缓存 + HTTP + JSON 解析
        ▼
雅本 API
```

`Contract/` 下的接口是**扩展点**，由部署方实现：

| 接口 | 方法 | 说明 |
| --- | --- | --- |
| `YabandRemitSigner` | `sign(string $path, array $payload): string` | 请求签名 |
| `YabandRemitCallbackVerifier` | `verifies(string $event, string $body, array $payload): bool` | 回调验签 |
| `YabandRateLock` | `lock(int $member, array $request): array` | 真实锁汇 |
| `YabandCheckoutTerms` | `accounts()` / `prepare()` | 本人收款账户与结算参数 |

## 3. `YabandTransport`

### 3.1 `merchantId()`

校验 `config('yaband_remit.mid')`：非空字符串、trim 后非空、≤64。失败抛 `YabandException('雅本汇款 MID 尚未配置。')`。

### 3.2 `token()`

```
1. key = 'yaband-remit:bearer:' + sha256(baseUrl + '|' + mid)
2. Cache::lock(key.':lock', 20)->block(12):
   a. 缓存命中 → Crypt::decryptString
      · 解密失败（密钥轮换）→ 清除后重新获取
   b. 校验 password：非空、≤64
   c. POST /api/auth/login {mid, password}
   d. 校验 token：匹配 /^[A-Za-z0-9._~+\/-]+=*$/D
      · expires_in、expires_at 必须为 int
      · token_type 必须为 bearer（不区分大小写）
   e. 若响应带 merchant.mid，必须匹配
   f. ttl = min(expires_in, expires_at - now)
      · ttl <= 0 → 抛异常
      · ttl > 30 → 缓存 ttl-30 秒
3. 返回明文 token
```

缓存的是**加密后的 token**，即使缓存被读取也无法直接使用。

### 3.3 `post()`

```php
Http::asJson()->acceptJson()
    ->connectTimeout(4)->timeout(10)
    ->withoutRedirecting()
    ->withToken($token)
    ->post(baseUrl . $path, $payload)
```

响应判定：

| 条件 | 行为 |
| --- | --- |
| 连接异常 | `YabandException('无法连接雅本汇款 API。')` |
| HTTP 401，或 HTTP 200 且 `status !== true` 且 `code ∈ {401,'401'}` 且 `message === 'Invalid Token'` | 清除被拒 token（见 3.5），本次请求继续按失败处理 |
| HTTP 非 2xx | 抛异常，携带业务码与路径 |
| `status !== true` 或 `code ∉ {200,'200'}` 或 `data` 非数组 | 同上 |
| 成功 | 返回 `body['data']` |

注意：雅本会用 **HTTP 200 + code 401** 表示签名错误，因此不能只按 HTTP 状态判断 token 过期。

### 3.4 小数保留（`preserveDecimals()`）

参考汇率接口需要保留原始小数文本。做法：

1. `json_validate()` 确认是合法 JSON。
2. 用正则匹配所有 JSON 字符串与数字 token。
3. 对**非字符串**且包含 `.` / `e` / `E` 的数字加引号。
4. 重新 `json_decode`（`JSON_BIGINT_AS_STRING`）。

效果：`{"rate": 8.0540}` → `{"rate": "8.0540"}`，避免 float 精度丢失；整数元数据不受影响。

### 3.5 `forgetRejectedToken()`

锁内读取缓存，解密后与本次被拒 token 做 `hash_equals`，**只有相等才删除**。防止迟到的 401 删除其他进程刚刷新的新 token。

### 3.6 `baseUrl()`

| 校验 | 失败 |
| --- | --- |
| 合法 URL | 抛异常 |
| `scheme === 'https'` | 抛异常 |
| 无 `user` / `query` / `fragment` | 抛异常 |

## 4. `YabandRemitClient`

### 4.1 方法一览

| 方法 | 上游路径 | 关键校验 |
| --- | --- | --- |
| `createMember()` | `/api/kyc/new` | `user.uid` 有效；`user.external_uid` 匹配；`assertResponseUser` |
| `startIdv()` | `/api/kyc/idv` | 响应 UID；返回 URL 为 HTTPS 且无凭据 |
| `queryKyc()` | `/api/kyc/query` | 必须返回 UID（`requireUid: true`） |
| `submitProfile()` | `/api/kyc/profile` | 必须返回 UID |
| `submitMaterials()` | `/api/materials/update` | 无 UID 校验（以 qno 定位） |
| `closeAccount()` | `/api/kyc/close_account` | 必须返回 UID；`mid` 存在；`type='kyc'`；`status` 小写等于 `inactive` |
| `submitPayment()` | `/api/transaction/payment` 或 `/api/whitelable/transaction/payment` | 先按模式做字段表校验 |
| `queryTransaction()` | `/api/transaction/query` 或 `/api/whitelable/transaction/query` | 返回 `transaction_info` 数组 |
| `queryReferenceRate()` | `/api/whitelable/transaction/queryExchangeRate` | 币种必须为 EUR→CNY；汇率必须为字符串或整数 |

### 4.2 统一请求包装（`send()`）

```
1. 要求 YabandRemitSigner 已绑定，否则抛异常
2. body = { mid, time: now()->timestamp, data }
3. sign = signer->sign(path, body)；为空则抛异常
4. transport->post(path, body + {sign}, token, preserveDecimals)
5. assertMerchant(response)：若带 mid 必须匹配
6. 若 data.type 存在且响应带 type，必须一致
```

### 4.3 UID 校验（`assertUid()`）

只接受 `string` 或 `int`，且 `(string)$value === $expected`。

- 拒绝数组、浮点、布尔、`null`。
- 不做类型转换，避免把 `1.0` 误认为 `"1"`。

`assertResponseUser()` 同时检查顶层 `uid` 与嵌套 `user.uid`；`user` 可能是 JSON 字符串，会先解码。

### 4.4 支付字段表

`YabandPaymentRequest::prepareFields()` 校验的顶层字段白名单：

```
request_id, order_id, type, uid, description, timeout, email, pay_method,
sub_pay_method, cardinfo, gettoken, payment_token_object, amount, discount_amount,
currency, customer_fee, redirect_url, notify_url, demo, ip, device, payee
```

出现未声明字段直接抛「雅本{机构|白标}支付包含未支持的参数」。

关键字段规则：

| 字段 | 规则 |
| --- | --- |
| `timeout` | `^\d{1,4}$` 且 1–1440 |
| `sub_pay_method` | ∈ `token`、`Card`、`Google Pay`、`Apple Pay`、`iDEAL`、`Bancontact`、`Blik`、`EPS`、`Bizum` |
| `amount` / `customer_fee` / `discount_amount` | `^\d+\.\d{2}$`，`amount` 必须 > 0 |
| `currency` | `^[A-Z]{3}$` |
| `redirect_url` / `notify_url` | HTTPS、≤200、无凭据 |
| `ip` | `FILTER_VALIDATE_IP` |
| `email` | 合法邮箱、≤64 |
| `device` | JSON 对象，字段白名单 `OS` / `brand` / `SN` |
| `payee` | JSON 对象，字段白名单见下 |

`payee` 字段：

```
first_name, last_name, channel, account, amount, currency, exchange_rate,
country, relationship, source_of_funds,
purpose_and_explanation_of_the_transfer, explanation, remittance_reference
```

枚举约束：

| 字段 | 正则 |
| --- | --- |
| `channel` | `^0[0-3]$` |
| `relationship` | `^(0[1-9]\|1[0-4])$` |
| `source_of_funds` | `^0[1-4]$` |
| `purpose_and_explanation_of_the_transfer` | `^0[1-5]$` |
| `country` | `^[A-Z]{2}$` |
| `exchange_rate` | `^\d+(\.\d+)?$`，不能全为 `0` 或 `.` |

`purpose = '05'` 时 `explanation` 必填。

支付凭据：

- `Card` 模式必须提供 `gettoken`，并校验 `cardinfo`（持卡人、卡号、有效期、CVC 格式）。
- `Apple Pay` / `Google Pay` / `token` 模式必须提供 `payment_token_object`（≤1000）。

**这些字段只做格式校验，不持久化。**

## 5. 签名实现

### 5.1 请求签名（`YabandRemitHmacSigner`）

```
1. 取 data = payload['data']
2. 移除 payload 的 sign / data / s
3. 遍历 data：
   · bool → 'true' / 'false'
   · array / object → JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES，再替换 ':null' → ':""'
4. parameters = array_replace(data, payload)
5. ksort
6. 拼接 key=value&...
7. hash_hmac('sha256', string, secretKey)
```

注意 `:null` 替换只作用于**对象属性**，数组中的独立 `null` 保留。

### 5.2 回调验签（`YabandRemitHmacCallbackVerifier`）

与请求签名的差异：

| 项 | 请求签名 | 回调验签 |
| --- | --- | --- |
| JSON 编码选项 | 不转义 Unicode / 斜杠 | 默认 |
| `null` 处理 | 替换为 `""` | 保留 `null` |
| 排序范围 | `data` + 顶层参数 | 仅 `data`（去掉 `sign`） |
| 输入 | 构造的数组 | 原始 body 重新解析 |

实现要点：

1. `event` 必须是 `kyc` 或 `transaction`；body ≤262144 字节。
2. `json_decode($body, true)` 必须与传入的 `$payload` **完全相等**（防止 HTTP 层与业务层看到不同的数据）。
3. `sign` 必须匹配 `/\A[a-f0-9]{64}\z/`。
4. `data = $decoded['data'] ?? $decoded`。
5. `data.mid` 必须等于配置 MID。
6. `data.type` ∈ `kyc`/`question`（kyc 事件）或 `transaction`（transaction 事件）。
7. 嵌套数组用默认 `json_encode`，布尔转 `'true'`/`'false'`。
8. `hash_equals()` 比较。

## 6. 错误映射（`YabandFailureMessage`）

只对已知路径 + 已知码返回固定话术，其他返回调用方传入的 fallback。

| 路径 | 码 | 提示 |
| --- | --- | --- |
| `/api/kyc/new` | `-1004` | 身份创建结果需要核实，请勿重复申请，请联系客服处理 |
| `/api/kyc/new` | `-1005` | 暂时无法开通认证，请联系客服核实 |
| `/api/kyc/query` | `-1010` | 认证账户未激活或无法找到，请联系客服核实 |
| `/api/kyc/profile` | `-1010` | 同上 |
| `/api/kyc/profile` | `-1011` | 当前认证状态不允许提交资料，请查询最新进度 |
| `/api/kyc/profile` | `-1020` | 请先完成身份验证并查询最新认证状态，再提交身份资料 |
| `/api/kyc/profile` | `-1021` | 身份资料与验证信息不匹配，请核对姓名和证件信息 |
| `/api/kyc/profile` | `-1022` | 居住地址不完整，请检查国家、街道、邮编及城市 |
| `/api/kyc/profile` | `-1023` | 身份资料未获批准，请联系客服核实后再提交 |
| `/api/materials/update` | `-1030` | 补件任务未被识别，请刷新或联系客服核实 |
| `/api/materials/update` | `-1031` | 补件关联交易需要核实，请联系客服处理 |
| payment | `-1040` | 当前支付方式不受支持，请联系客服核实 |
| payment | `-1041` | 付款请求未获受理，请联系客服核实后再操作 |
| 任意已知路径 | `-1000` | 汇款通道暂不可用，请稍后查询或联系客服 |
| 任意已知路径 | `-1001` | 通道校验未通过，请联系客服处理 |
| 任意已知路径 | `-1002` | 提交信息不完整或格式不正确，请核对后重试 |
| 任意已知路径 | `-1003` | 本次请求暂未被受理，请联系客服核实 |
| 其他 | — | fallback |

`YabandException` 只保存 `upstreamCode`（int）与 `upstreamPath`（固定字符串），消息为固定中文。

## 7. 关键规则

1. **一次调用一次结果**：`YabandTransport` 不重试，`YabandRemitClient` 不重放。
2. **Token 失效不自动重放**：清除缓存后让本次请求失败，由调用方决定后续动作。
3. **响应必须自证归属**：UID、订单号、交易号、金额、币种任一不符即拒绝。
4. **状态码白名单**：未知码不落库。
5. **URL 必须 HTTPS 且无凭据**：付款链接不合法时置空，不阻断订单。
6. **异常不含敏感数据**：错误消息是固定话术，路径是白名单常量。
7. **参考汇率用字符串**：`preserveDecimals` 避免浮点精度损失。

## 8. 联调检查清单

```bash
php artisan remit:check-yaband
```

| 输出项 | 期望 |
| --- | --- |
| 雅本 Token 鉴权通过 | 地址、MID、密码正确 |
| 签名密钥：已配置 | `YABAND_REMIT_SECRET_KEY` 非空 |
| 请求签名：已注册 | 容器已绑定 `YabandRemitSigner` |
| 回调验签：已注册 | `CALLBACK_VERIFICATION_ENABLED=true` 且 MID 有效 |

未通过时的排查见 [09-operations.md](../09-operations.md#81-报价返回-503当前无法获取汇率)。
