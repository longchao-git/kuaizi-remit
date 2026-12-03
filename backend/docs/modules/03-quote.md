# 报价与汇率规则

## 1. 职责

- 维护后台可配置的费率与到账时间规则（含版本快照）。
- 为会员计算 EUR→CNY 报价，保存报价记录。
- 为后台提供指定汇率试算、报价记录查询、毛利试算。
- 获取并缓存雅本参考汇率。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/Remittance/QuoteCalculator` | 纯计算，无 IO |
| `Service/Remittance/RemittanceRuleService` | 规则读写、版本快照、后台试算 |
| `Service/Remittance/MemberQuoteService` | 会员报价、报价记录、毛利 |
| `Service/Remittance/Yaband/YabandReferenceRateService` | 参考汇率缓存与量化 |
| `Repository/Remittance/RemittanceRuleRepository` | 规则读写（支持行锁） |
| `Repository/Remittance/RemittanceRuleRevisionRepository` | 版本追加与分页 |
| `Repository/Remittance/RemittanceQuoteRecordRepository` | 报价记录与草稿 |
| `Controller/Admin/Platform/RemittanceRuleController` | 后台规则接口 |
| `Controller/Admin/Platform/RemittanceMarginController` | 毛利接口 |
| `Controller/Admin/Platform/RemittanceQuoteRecordController` | 报价记录接口 |
| `Controller/Common/MemberQuoteController` | 会员报价接口 |

## 3. 规则结构

存储于 `remittance_rules.settings`（`key='quote'`）：

| 键 | 类型 | 说明 |
| --- | --- | --- |
| `base_fee_minor` | int 0–1000000 | 基础手续费（欧分） |
| `first_order_free` | bool | 首单免基础费开关 |
| `spread_basis_points` | int 0–9999 | 点差（基点），从上游汇率中扣除 |
| `payment.{method}.basis_points` | int 0–10000 | 支付渠道费率 |
| `payment.{method}.notice` | string ≤200 | 支付提示文案，支持 `{费率}` 占位符 |
| `payment.{method}.notice_enabled` | bool | 是否展示提示 |
| `eta.{method}.threshold_minor` | int | 到账时间分界金额 |
| `eta.{method}.below` | string ≤80 | 低于阈值文案 |
| `eta.{method}.at_or_above` | string ≤80 | 达到阈值文案 |
| `eta.{method}.bands` | array ≤10 | 自定义金额区间文案 |
| `announcement.enabled` / `.text` | bool / string | 会员端公告 |

`payment` 必须包含 `sepa`、`applePay`、`card`；`eta` 必须包含 `wechat`、`bank`。

### 3.1 区间（bands）校验

保存时对每个渠道：

1. 按 `from_minor` 升序排序。
2. `until_minor` 非空时必须大于 `from_minor`，否则 422「预计到账区间的上限必须大于下限」。
3. 仅对 `enabled = true` 的区间检查重叠：新区间起点必须 ≥ 上一启用区间的终点，否则 422「同一收款渠道的启用区间不能重叠」。
4. `until_minor = null` 视为正无穷。

命中规则（计算时）：第一个满足 `enabled && from_minor <= principal && (until_minor === null || principal < until_minor)` 的区间标签覆盖默认 `eta`。

## 4. 计算公式

`QuoteCalculator::calculate()`：

```
channelFee  = round(principal * channelFeeBps / 10000)
payout      = round(principal * customerRate / 10000)
totalPayable= principal + baseFee - discount + channelFee
```

`customerRate` 由调用方传入：

```
customerRate = round(sourceRate * (10000 - spread) / 10000)
```

舍入统一为「加 5000 整除 10000」。

### 4.1 输入范围校验

| 参数 | 范围 |
| --- | --- |
| `principalMinor` | 1–99,999,999,900 |
| `rateTenThousandths` | 1–1,000,000 |
| `baseFeeMinor` | 0–1,000,000 |
| `discountMinor` | 0–`baseFeeMinor` |
| `channelFeeBasisPoints` | 0–10,000 |
| `etaThresholdMinor` | ≥1 |
| `etaBelow` / `etaAtOrAbove` | 非空 |

越界抛 `InvalidArgumentException`，由 Service 转为 `Result::fail`。

### 4.2 折扣计算

```
若 first_order_free && simulateFirstOrder:
    discount = base_fee_minor
否则:
    discount = round(base_fee_minor * discountBps / 10000)
```

`discountBps` 来自优惠券的 `discount_bps`。`10000` 表示全额免基础费（首单券）。

### 4.3 支付提示

```
payment_notice = str_replace('{费率}', "{bps/100}%", notice)
```

`notice_enabled = false` 时传入空字符串，结果为空。

`bps/100` 的格式化会去掉尾部零：`0` → `0`，`150` → `1.5`，`200` → `2`。

## 5. 会员报价（`MemberQuoteService::estimate()`）

### 5.1 执行顺序

```
1. 若带 coupon_id：
   a. ownedActive(coupon_id, member) 必须存在且未撤销/未过期/未占用
   b. coupon.payout_method 非空时必须等于请求的 payout_method
   c. 首单券（bps=10000）要求 hasPaidOrPending(member) === false
2. 若容器绑定 YabandRateLock：
   a. lock(member, input) 取得 {reference, expires_at, rate_ten_thousandths}
   b. 校验 reference 非空 ≤200、expires_at 为未来时间、rate 为整数
   c. mode = 'locked'，can_submit = true
3. 否则若 YABAND_REMIT_REFERENCE_RATE_ENABLED：
   a. YabandReferenceRateService::current() 取 {rate_ten_thousandths, observed_at}
   b. mode = 'local_estimate'，can_submit = false
4. 否则若 local 环境：
   a. 使用 REMIT_LOCAL_RATE_TEN_THOUSANDTHS
5. 否则 503
6. RemittanceRuleService::calculate(input, rate, discountBps)
7. 保存 remittance_quote_records
8. 剔除 source_rate_ten_thousandths / spread_basis_points / provider_lock_reference
9. 返回快照 + record_no
```

### 5.2 报价记录内容

`remittance_quote_records.snapshot` 包含计算结果的全部字段，外加：

| 字段 | 说明 |
| --- | --- |
| `payment_method` / `payout_method` | 所选渠道 |
| `mode` | `locked` / `local_estimate` |
| `can_submit` | 是否可下单 |
| `coupon_id` | 使用的券 ID |
| `rate_source` | `yaband_reference`（仅参考汇率路径） |
| `reference_rate_observed_at` | 汇率观察时间（仅参考汇率路径） |
| `provider_lock_reference` | 上游锁汇编号（仅 locked） |
| `expires_at` | 锁汇过期时间戳（仅 locked） |
| `rule_revision_id` | 规则版本 |

`revision_id` 字段（表列）同时写入 `rule_revision_id`，用于关联规则快照。

### 5.3 会员可见字段裁剪

```php
unset($clientQuote['source_rate_ten_thousandths'],
      $clientQuote['spread_basis_points'],
      $clientQuote['provider_lock_reference']);
```

会员看不到原始汇率与点差，防止反推上游成本。

## 6. 参考汇率（`YabandReferenceRateService`）

### 6.1 缓存键

```
yaband-remit:reference-rate:{sha256(base_url|mid)}
```

按「地址 + 商户」隔离，避免多商户串用。

### 6.2 读取流程

```
Cache::lock(key.':lock', 45)->block(3, function () {
    若缓存有效（rate 1–1000000、observed_at 在过去 60 秒内）→ 返回
    清除缓存
    rate = quantize(client->queryReferenceRate(uuid))
    put(['rate_ten_thousandths'=>rate, 'observed_at'=>now], 60)
})
```

缓存过期后**不返回旧值**：查询失败直接抛 `YabandException`，报价返回 503。

### 6.3 量化（`quantize()`）

```php
// 输入是十进制字符串，如 "8.054"
preg_match('/^(0|[1-9][0-9]{0,2})(?:\.([0-9]+))?$/D', $rate)
$fraction = str_pad($parts[2] ?? '', 5, '0');   // 取 5 位
$scaled = (int)$parts[1] * 10000
        + (int)substr($fraction, 0, 4)
        + ($fraction[4] >= '5' ? 1 : 0);        // 第 5 位四舍五入
```

- 整数部分最多 3 位（最大 999）。
- 不使用浮点。
- 结果必须在 1–1,000,000 之间。

## 7. 后台试算与毛利

### 7.1 `POST /admin/remittance/quote-preview`

与会员报价共用 `RemittanceRuleService::calculate()`，但汇率由请求指定，且可模拟首单免基础费。不保存记录。

### 7.2 `POST /admin/remittance/margin-preview`

```php
feeIncome = base_fee_minor - discount_minor + channel_fee_minor
gross     = feeIncome + fx_income_minor - cost_minor
percent   = round(gross * 100 / principal_minor, 2)
```

`fx_income_minor` 可为负（汇率波动损失）。按 `record_no` 查找报价记录，找不到返回 404。

## 8. 规则版本与并发

### 8.1 保存（`save()`）

```
1. 规范化 eta.bands 并校验重叠
2. 事务：
   a. findByKey('quote', lock: true)
   b. 若请求带 revision_id 且不等于当前 revision_id → 409「规则已更新，请刷新后重试」
   c. 保留当前 announcement（完整规则保存不改公告）
   d. revisions->append(staffId, staffName, settings)
   e. rules->save('quote', settings, revisionId)
```

### 8.2 运营配置（`saveOperations()`）

只允许修改 `payment.*.notice`、`payment.*.notice_enabled`、`announcement`，其余字段从当前规则复制。`revision_id` 必填。

### 8.3 版本查询

`GET /admin/remittance/rules/revisions` 返回 `{id, staff_name, settings, created_at}`，按 ID 倒序。

## 9. 关键规则

1. **规则未配置**：所有报价入口返回 409「请先配置汇款规则」；会员侧映射为 503 + `code=50301`。
2. **点差后汇率非法**：`customerRate < 1` 时返回 409「点差调整后的汇率无效」。
3. **不模拟优惠核销**：会员报价只计算折扣，不占用优惠券。
4. **首单券前置校验**：报价阶段就检查 `hasPaidOrPending`，避免下单时才失败。
5. **公告只走运营接口**：完整规则保存会保留当前公告，防止误覆盖。
6. **金额与汇率全程整数**：不使用 float / round()。

## 10. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 规则未配置 | 409（后台）/ 50301（会员） | 409 / 503 |
| 汇率不可用 | 50301 | 503 |
| 优惠券不可用 | 409 | 409 |
| 优惠券渠道不匹配 | 409 | 409 |
| 首单券不适用于非首单 | 409 | 409 |
| 区间重叠 / 上下限错误 | 422 | 422 |
| 规则版本过期 | 409 | 409 |
| 报价记录不存在 | 404 | 404 |
