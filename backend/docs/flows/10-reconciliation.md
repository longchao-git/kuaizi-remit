# 流程：对账导入

## 1. 触发

财务在后台「对账与结算」上传上游结算 CSV，填写结算日。

## 2. 时序

```mermaid
sequenceDiagram
    participant Staff
    participant C as ReconciliationController
    participant S as ReconciliationService
    participant Csv as ReconciliationCsv
    participant Repo as ReconciliationRepository
    participant Order as RemittanceOrderRepository
    participant DB as 数据库

    Staff->>C: POST multipart {settlement_date, file}
    C->>C: 校验日期格式、扩展名、≤1MB
    C->>S: import(contents, date, filename, staff)
    S->>Csv: parse(contents)
    alt 格式错误
        Csv-->>S: InvalidArgumentException
        S-->>Staff: 422 + 具体行号
    end
    Csv-->>S: entries（按订单号排序）
    S->>S: digest = sha256(date + entries)
    S->>DB: begin
    DB->>Repo: createOnce(digest, {date, filename, imported_by})
    alt 已存在
        DB-->>S: 原批次
        S-->>Staff: {id, reused: true}
    else 新建
        DB->>Order: forReconciliation(订单号列表)
        Order-->>DB: 订单集合
        DB->>S: matchLine 逐条匹配
        DB->>Repo: insertLines(每 100 条一批)
        DB-->>S: commit
        S-->>Staff: {id, reused: false}
    end
```

## 3. CSV 解析

### 3.1 整体校验

| 校验 | 错误 |
| --- | --- |
| UTF-8 编码 | 请上传 UTF-8 编码的 CSV 文件 |
| 无 NUL 字节 | 同上 |
| 表头精确匹配 | 请按模板提供 order_id,amount_eur，可选第三列 status |
| 至少 1 行 | CSV 中没有可导入的订单 |

### 3.2 行校验

```php
preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/D', $amount, $parts)
```

| 校验 | 错误 |
| --- | --- |
| 列数等于表头 | 第 N 行的订单号、金额或状态格式有误 |
| `order_id` 是 UUID | 同上 |
| 金额格式 | 同上 |
| `status` 在白名单 | 同上 |
| 订单号不重复 | 第 N 行的订单号重复 |
| 行数 ≤5000 | 单批最多导入 5,000 条对账记录 |

### 3.3 金额转换

```
"123"    → 12300
"123.4"  → 12340
"123.45" → 12345
```

### 3.4 排序

```php
ksort($rows);
return array_values($rows);
```

按订单号排序后，同一组数据无论行序如何都生成相同摘要。

## 4. 去重

```php
$digest = hash('sha256', json_encode([$date, $entries], JSON_THROW_ON_ERROR));
```

| 场景 | 结果 |
| --- | --- |
| 同一文件同一日期重复上传 | 返回原批次，`reused: true` |
| 同一文件不同日期上传 | 新批次 |
| 行序不同但内容相同 | 相同摘要（已排序） |
| 内容有任何变化 | 新批次 |

## 5. 匹配逻辑

```mermaid
sequenceDiagram
    participant S as ReconciliationService
    participant Order as RemittanceOrder
    participant Line as 明细行

    S->>Order: 读取 principal_minor 与三码
    S->>S: orderStatus(order) 压缩为对账状态
    S->>S: amountDiffers = expected != imported
    S->>S: statusDiffers = imported_status 非空 且 expected != imported
    alt 订单不存在
        S->>Line: result = missing
    else 金额与状态都不同
        S->>Line: result = amount_status
    else 仅金额不同
        S->>Line: result = amount
    else 仅状态不同
        S->>Line: result = status
    else 都相同
        S->>Line: result = matched
    end
```

### 5.1 状态压缩

| 订单三码 | 对账状态 |
| --- | --- |
| `refund='04'` | `refunded` |
| `refund ∈ {01,02,03}` | `refunding` |
| `refund ∈ {05,06}` | `refund_failed` |
| `refund != '00'` | `unknown` |
| `income='00' AND outgoing='05'` | `paid_out` |
| `income='00' AND outgoing ∈ {03,06,07}` | `failed` |
| `income='00'` | `paid` |
| `income ∈ {05,06,07,08}` | `failed` |
| `income ∈ {01,02,03,04}` | `pending` |
| 其他 | `unknown` |

CSV 的 `status` 列使用同一套枚举，因此可以直接比较。

## 6. 批量写入

```php
// 订单读取：每 500 条一批
foreach (array_chunk($references, 500) as $chunk) { ... }

// 明细插入：每 100 条一批
foreach (array_chunk($rows, 100) as $chunk) {
    if (! $this->lines()->insert($chunk)) {
        throw new RuntimeException('未能保存对账明细');
    }
}
```

任一批失败 → 整批回滚，不会留下半个批次。

## 7. 复核

```mermaid
sequenceDiagram
    participant Staff
    participant C as ReconciliationController
    participant S as ReconciliationService
    participant Repo as ReconciliationRepository
    participant DB as 数据库

    Staff->>C: PUT /{batch}/lines/{line} {note}
    C->>S: review(batch, line, staff, note)
    S->>DB: begin
    DB->>Repo: lockLine(batch, line)
    alt 不存在
        S-->>Staff: 404
    end
    alt result = matched 或已复核
        S-->>Staff: 409
    end
    DB->>Repo: review(line, staff, note)
    DB-->>S: commit
    S-->>Staff: 明细视图
```

复核**只写** `reviewed_by`、`review_note`、`reviewed_at`，不修改导入数据或期望值。

## 8. 导出

```mermaid
sequenceDiagram
    participant Staff
    participant C as ReconciliationController
    participant S as ReconciliationService

    Staff->>C: GET /{batch}/export
    C->>S: export(batch)
    S-->>C: 全部明细
    C->>C: 写入 BOM
    C->>C: fputcsv 逐行输出
    C-->>Staff: text/csv 下载
```

### 8.1 列定义

```
order_id, imported_eur, expected_eur, imported_status,
expected_status, result, reviewed_by, reviewed_at, review_note
```

### 8.2 公式注入防护

```php
if (preg_match('/^[\s\p{Cf}]*[=+@-]/u', $note) === 1) {
    $note = "'".$note;
}
```

以 `=`、`+`、`@`、`-` 开头的备注会被 Excel 当作公式执行，加 `'` 前缀可阻止。

### 8.3 响应头

| 头 | 值 |
| --- | --- |
| `Content-Type` | `text/csv; charset=UTF-8` |
| `Cache-Control` | `private, no-store` |
| `Content-Disposition` | `attachment; filename="reconciliation-{batch}.csv"` |

## 9. 数据变化

| 表 | 操作 |
| --- | --- |
| `remittance_reconciliation_batches` | insert（或复用） |
| `remittance_reconciliation_lines` | 批量 insert |
| `remittance_reconciliation_lines` | update 复核字段 |

订单表**不修改**：对账是只读比对。

## 10. 批次统计

```sql
line_count       = COUNT(lines)
difference_count = COUNT(lines WHERE result != 'matched')
pending_count    = COUNT(lines WHERE result != 'matched' AND reviewed_at IS NULL)
matched_count    = line_count - difference_count
```

通过子查询实时计算，不落冗余字段，避免与明细不一致。

## 11. 失败排查

| 现象 | 原因 |
| --- | --- |
| 422 请上传 UTF-8 | 文件是 GBK 或带 BOM 的 UTF-16 |
| 422 请按模板提供 | 表头多了空格、列名大小写不符、或顺序错误 |
| 422 第 N 行格式有误 | 金额含千分位、货币符号、或订单号不是 UUID |
| 422 订单号重复 | 同一文件出现两次 |
| 422 最多 5,000 条 | 分批上传 |
| `reused: true` | 同一结算日同一内容已导入过 |
| `missing` 较多 | 订单号不在本地（可能是上游单号或跨系统数据） |
| `amount` 差异 | 上游结算金额与本地本金不一致，需人工核对 |
