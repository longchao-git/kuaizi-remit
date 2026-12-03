# 对账与结算

## 1. 职责

- 导入上游结算 CSV，与本地订单逐笔比对。
- 标记金额差异、状态差异、缺失订单。
- 记录人工复核结论。
- 导出带复核信息的 CSV。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/Remittance/ReconciliationService` | 导入、匹配、复核、导出 |
| `Service/Remittance/ReconciliationCsv` | CSV 解析与校验 |
| `Repository/Remittance/ReconciliationRepository` | 批次与明细 |
| `Repository/Remittance/RemittanceOrderRepository` | 批量读取订单 |
| `Controller/Admin/Platform/ReconciliationController` | HTTP 入口与 CSV 下载 |

## 3. CSV 格式

### 3.1 允许的表头

```
order_id,amount_eur
order_id,amount_eur,status
```

- 必须 UTF-8 编码，不允许 NUL 字节。
- 允许 UTF-8 BOM（自动去除）。
- 换行支持 `\r\n`、`\r`、`\n`。
- 空行忽略。
- 支持带引号的字段（RFC 4180 风格，`""` 转义）。

### 3.2 行校验

| 校验 | 错误信息 |
| --- | --- |
| 列数等于表头 | 第 N 行的订单号、金额或状态格式有误 |
| `order_id` 是 UUID（转小写） | 同上 |
| `amount_eur` 匹配 `^(\d{1,9})(\.\d{1,2})?$` | 同上 |
| `status` 为空或属于白名单 | 同上 |
| 订单号不重复 | 第 N 行的订单号重复 |
| 总行数 ≤5000 | 单批最多导入 5,000 条对账记录 |
| 至少 1 行 | CSV 中没有可导入的订单 |

`status` 白名单：`pending`、`paid`、`paid_out`、`failed`、`refunding`、`refunded`、`refund_failed`。

### 3.3 金额转换

```php
(int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0')
```

`"123.4"` → `12340`；`"123"` → `12300`。

解析后按 `order_reference` 排序（`ksort`），保证同一组数据生成相同摘要。

## 4. 导入（`import()`）

### 4.1 去重

```php
$digest = hash('sha256', json_encode([$date, $entries], JSON_THROW_ON_ERROR));
```

摘要包含**结算日 + 全部明细**。相同内容重复导入返回原批次，响应 `reused: true`。

### 4.2 事务

```
1. batches->createOnce(digest, {settlement_date, filename, imported_by})
2. 若 wasRecentlyCreated：
   a. orders->forReconciliation(所有 order_reference)   // 每 500 条一批
   b. 逐条 matchLine()
   c. batches->insertLines()                            // 每 100 条一批
3. 返回 {id, reused}
```

`insertLines()` 任一批次失败抛 `RuntimeException`，整批回滚。

## 5. 匹配（`matchLine()`）

```php
$amount = $order?->principal_minor;
$status = $order === null ? null : orderStatus($order);
$amountDiffers = $amount !== $entry['imported_minor'];
$statusDiffers = $entry['imported_status'] !== null && $status !== $entry['imported_status'];
```

| 条件 | `result` |
| --- | --- |
| 订单不存在 | `missing` |
| 金额与状态都不一致 | `amount_status` |
| 仅金额不一致 | `amount` |
| 仅状态不一致 | `status` |
| 都一致 | `matched` |

**CSV 未提供 status 时不比较状态**（`imported_status = null`），只比金额。

`expected_status` 由订单三码压缩而来，规则见 [06-state-machines.md](../06-state-machines.md#13-对账口径)。

## 6. 批次列表

`GET /admin/remittance/reconciliation`

筛选：

| 参数 | 说明 |
| --- | --- |
| `settlement_date` | `Y-m-d` |
| `order_reference` | 只返回包含该订单的批次 |
| `status` | `pending`（存在未复核差异）/ `reviewed`（不存在未复核差异） |

每个批次返回：

```json
{
  "id": "3",
  "settlement_date": "2026-11-20",
  "filename": "settlement-20261120.csv",
  "imported_by": "1",
  "created_at": "...",
  "line_count": 120,
  "matched_count": 115,
  "difference_count": 5,
  "pending_count": 3
}
```

统计通过子查询实时计算，不落冗余字段。

## 7. 明细

`GET /admin/remittance/reconciliation/{batch}/lines?filter=`

| `filter` | 条件 |
| --- | --- |
| `all` | 全部 |
| `differences` | `result != 'matched'` |
| `pending` | `result != 'matched'` 且 `reviewed_at IS NULL` |

每页 30 条，按 `id` 升序。

## 8. 复核（`review()`）

事务内：

```
1. batches->lockLine(batch, line)
2. 不存在 → 404「该批次没有此明细」
3. result = 'matched' 或 reviewed_at 非空 → 409「该明细无需复核或已复核」
4. review(line, staff, note)
```

`note` 必填（≤300），提示「请填写复核结论」。

复核**只记录结论**，不修改 `imported_*` 或 `expected_*` 字段，保留导入时的差异证据。

## 9. 导出

`GET /admin/remittance/reconciliation/{batch}/export`

- 流式下载，文件名 `reconciliation-{batch}.csv`。
- 带 UTF-8 BOM，Excel 可直接打开。
- 响应头 `Content-Disposition` 已加入 CORS 暴露头。
- `Cache-Control: private, no-store`。

列：

```
order_id, imported_eur, expected_eur, imported_status,
expected_status, result, reviewed_by, reviewed_at, review_note
```

金额格式化为两位小数；`expected_eur` 为空（缺失订单）时输出空字符串。

**公式注入防护**：备注若匹配 `^[\s\p{Cf}]*[=+@-]`，前缀加 `'`，防止 Excel 执行公式。

## 10. 关键规则

1. **内容寻址去重**：摘要包含结算日，同一份文件在不同日期导入会生成不同批次。
2. **导入即快照**：匹配结果在导入时固化，后续订单状态变化不会自动更新批次。
3. **复核不覆盖证据**：只写 `reviewed_by` / `review_note` / `reviewed_at`。
4. **订单不存在不报错**：标记为 `missing` 供人工排查。
5. **批量写入分片**：订单读取每 500 条，明细插入每 100 条，避免超长 SQL。
6. **CSV 严格校验**：编码、表头、列数、金额、状态、重复、行数全部校验后才落库。

## 11. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| CSV 格式错误 | 422 | 422 |
| 对账批次不存在 | 404 | 404 |
| 该批次没有此明细 | 404 | 404 |
| 该明细无需复核或已复核 | 409 | 409 |
| 文件超过 1MB 或非 CSV | 400 | 400 |
