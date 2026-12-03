# 流程：报价试算

## 1. 触发

会员在 App 输入金额、选择支付方式与收款方式后实时试算。

## 2. 时序

```mermaid
sequenceDiagram
    participant App
    participant C as MemberQuoteController
    participant Q as MemberQuoteService
    participant Coupon as RemittanceCouponRepository
    participant Order as RemittanceOrderRepository
    participant Lock as YabandRateLock
    participant Ref as YabandReferenceRateService
    participant Rule as RemittanceRuleService
    participant Calc as QuoteCalculator
    participant Rec as RemittanceQuoteRecordRepository
    participant DB as 数据库

    App->>C: POST /app/remittance/quotes
    C->>C: 校验金额、渠道、禁止字段
    C->>Q: estimate(input, member)
    opt 带 coupon_id
        Q->>Coupon: ownedActive(coupon_id, member)
        Coupon-->>Q: coupon 或 null
        Q->>Q: 渠道匹配 + 首单资格
        Q->>Order: hasPaidOrPending(member)
    end
    alt 绑定 YabandRateLock
        Q->>Lock: lock(member, input)
        Lock-->>Q: {reference, expires_at, rate}
    else 参考汇率开启
        Q->>Ref: current()
        Ref-->>Q: {rate, observed_at}
    else 本地环境
        Q->>Q: config(remit.local_rate_ten_thousandths)
    end
    Q->>Rule: calculate(input, rate, discountBps)
    Rule->>Calc: calculate(...)
    Calc-->>Rule: 金额结构
    Rule-->>Q: quote
    Q->>Rec: record(member, snapshot)
    Rec->>DB: INSERT remittance_quote_records
    Q->>Q: 剔除 source_rate / spread / lock_reference
    Q-->>C: 报价 + record_no
    C-->>App: 200
```

## 3. 汇率来源优先级

| 优先级 | 条件 | `mode` | `can_submit` | 额外字段 |
| --- | --- | --- | --- | --- |
| 1 | 容器绑定 `YabandRateLock` 且成功 | `locked` | `true` | `provider_lock_reference`、`expires_at` |
| 2 | `YABAND_REMIT_REFERENCE_RATE_ENABLED=true` | `local_estimate` | `false` | `rate_source`、`reference_rate_observed_at` |
| 3 | `APP_ENV=local` 且有 `REMIT_LOCAL_RATE_TEN_THOUSANDTHS` | `local_estimate` | `false` | — |
| 4 | 其他 | — | — | 503 `code=50301` |

**优先级 1 的校验**：

```php
is_string($locked['reference']) && trim(...) !== '' && strlen <= 200
is_int($locked['expires_at']) && expires_at > now()->timestamp
is_int($locked['rate_ten_thousandths'])
```

任一不满足 → 503「锁汇结果无效，请重新报价」。

## 4. 计算数据流

```
source_rate（万分位）
    │
    ├─ customerRate = round(source_rate * (10000 - spread) / 10000)
    │
    ├─ payout = round(principal * customerRate / 10000)
    │
    ├─ channelFee = round(principal * payment.basis_points / 10000)
    │
    ├─ discount = coupon ? round(baseFee * coupon.discount_bps / 10000) : 0
    │             （first_order_free + simulateFirstOrder 时 = baseFee）
    │
    └─ totalPayable = principal + baseFee - discount + channelFee
```

ETA 覆盖：

```
默认 eta = principal < threshold_minor ? below : at_or_above
遍历 bands：
  命中第一个 enabled 且 [from, until) 包含 principal 的区间
  → eta = band.label
```

## 5. 报价记录写入

`remittance_quote_records`：

| 字段 | 来源 |
| --- | --- |
| `reference` | 新 UUID |
| `member_id` | 当前会员 |
| `revision_id` | 快照中的 `rule_revision_id` |
| `snapshot` | 计算结果 + 上下文 |
| `draft_saved_at` | `null` |

`snapshot` 中的关键上下文：

```json
{
  "payment_method": "sepa",
  "payout_method": "wechat",
  "mode": "locked",
  "can_submit": true,
  "coupon_id": 7,
  "rule_revision_id": "12",
  "expires_at": 1764000300
}
```

## 6. 会员可见字段

计算完成后执行：

```php
unset($clientQuote['source_rate_ten_thousandths'],
      $clientQuote['spread_basis_points'],
      $clientQuote['provider_lock_reference']);
```

| 字段 | 会员可见 | 原因 |
| --- | --- | --- |
| `rate_ten_thousandths` | 是（已含点差的客户汇率） | 会员需要知道成交汇率 |
| `source_rate_ten_thousandths` | 否 | 上游成本 |
| `spread_basis_points` | 否 | 商业策略 |
| `provider_lock_reference` | 否 | 上游内部编号 |

后台 `GET /admin/remittance/quote-records` 返回完整快照。

## 7. 优惠券在报价中的作用

| 检查 | 失败 |
| --- | --- |
| 券属于本人、未撤销、未过期、未占用 | 409 该优惠券不可用 |
| `home_popup` 券必须已领取 | 同上 |
| `payout_method` 为空或匹配 | 409 不适用于所选收款渠道 |
| 首单券：`hasPaidOrPending` 为假 | 409 新人首单券仅适用于首笔汇款 |

**报价只计算折扣，不占用券**。券的占用发生在下单。

## 8. 草稿保存

```mermaid
sequenceDiagram
    participant App
    participant C as MemberDraftController
    participant D as MemberDraftService
    participant Rec as RemittanceQuoteRecordRepository
    participant DB as 数据库

    App->>C: PUT /app/remittance/drafts/{reference}
    C->>C: 校验 declaration（可选）
    C->>D: save(member, reference, declaration)
    D->>D: RemittanceDeclaration::validate(complete: false)
    D->>Rec: saveDraft(member, reference, declaration)
    Rec->>DB: UPDATE ... WHERE member_id AND reference AND snapshot->mode = local_estimate
    alt 找不到
        D-->>C: 404
    else 成功
        D-->>C: 草稿视图
    end
```

限制：**只有 `mode=local_estimate` 的报价能保存为草稿**。锁汇报价（`locked`）本身已具备下单资格，不需要草稿。

## 9. 后台试算

`POST /admin/remittance/quote-preview` 与会员报价共用 `RemittanceRuleService::calculate()`，差异：

| 项 | 会员报价 | 后台试算 |
| --- | --- | --- |
| 汇率来源 | 锁汇 / 参考汇率 / 本地配置 | 请求指定 |
| 优惠券 | 按 `coupon_id` 计算 | 不参与 |
| 首单模拟 | 不允许 | `simulate_first_order` |
| 保存记录 | 是 | 否 |
| 字段裁剪 | 是 | 否 |

## 10. 失败排查

| 现象 | 原因 |
| --- | --- |
| 409 请先配置汇款规则 | 后台未保存规则 |
| 503 `code=50301` | 无可用汇率（锁汇失败、参考汇率失败、非本地无配置） |
| 409 该优惠券不可用 | 券过期、被撤销、已被占用、未领取弹窗券 |
| 409 点差调整后的汇率无效 | `spread_basis_points` 过大导致客户汇率 < 1 |
| 422 金额超范围 | `principal_minor` 不在 10000–99999999900 |
