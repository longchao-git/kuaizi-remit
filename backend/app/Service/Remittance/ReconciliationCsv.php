<?php

namespace App\Service\Remittance;

use Illuminate\Support\Str;
use InvalidArgumentException;

final class ReconciliationCsv
{
    public const STATUSES = ['pending', 'paid', 'paid_out', 'failed', 'refunding', 'refunded', 'refund_failed'];

    private const FINANCIAL_AMOUNTS = [
        'settlement_eur' => 'settlement_minor',
        'net_revenue_eur' => 'net_revenue_minor',
        'actual_cost_eur' => 'actual_cost_minor',
        'refund_amount_eur' => 'refund_amount_minor',
    ];

    /** 读取本地模板，金额始终以整数欧分表示。 */
    public function parse(string $contents): array
    {
        if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            throw new InvalidArgumentException('请上传 UTF-8 编码的 CSV 文件');
        }

        $lines = preg_split('/\r\n|\r|\n/', str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents);
        $header = $this->columns(array_shift($lines));
        $optional = ['status', 'provider_trade_id', ...array_keys(self::FINANCIAL_AMOUNTS), 'refund_completed_at', 'refund_reference'];
        if (array_slice($header, 0, 2) !== ['order_id', 'amount_eur'] || count(array_unique($header)) !== count($header)
            || array_diff(array_slice($header, 2), $optional) !== []) {
            throw new InvalidArgumentException('请按模板提供 order_id、amount_eur 及有效的选填列');
        }

        $rows = [];
        foreach ($lines as $offset => $line) {
            if (trim($line) === '') {
                continue;
            }

            $number = $offset + 2;
            $columns = $this->columns($line);
            if (count($columns) !== count($header)) {
                throw new InvalidArgumentException("第 {$number} 行列数与表头不符");
            }
            $values = array_combine($header, $columns);
            $amount = $values['amount_eur'];
            $status = $values['status'] ?? '';
            $reference = $values['order_id'];
            $reference = strtolower($reference);
            if (! Str::isUuid($reference)
                || preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/D', $amount, $parts) !== 1
                || ($status !== '' && ! in_array($status, self::STATUSES, true))) {
                throw new InvalidArgumentException("第 {$number} 行的订单号、金额或状态格式有误");
            }
            if (isset($rows[$reference])) {
                throw new InvalidArgumentException("第 {$number} 行的订单号重复");
            }
            if (count($rows) >= 5000) {
                throw new InvalidArgumentException('单批最多导入 5,000 条对账记录');
            }

            $details = $this->financialDetails($values, $status, $number);
            $rows[$reference] = [
                'order_reference' => $reference,
                'imported_minor' => (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0'),
                'imported_status' => $status === '' ? null : $status,
                ...($details === [] ? [] : ['financial_details' => $details]),
            ];
        }
        if ($rows === []) {
            throw new InvalidArgumentException('CSV 中没有可导入的订单');
        }

        ksort($rows);

        return array_values($rows);
    }

    /** 金额统一为欧分，退款时间使用 UTC；空值不参与计算。 */
    private function financialDetails(array $values, string $status, int $row): array
    {
        $details = [];
        foreach (self::FINANCIAL_AMOUNTS as $column => $key) {
            $value = $values[$column] ?? '';
            if ($value === '') {
                continue;
            }
            $sign = $column === 'net_revenue_eur' ? '-?' : '';
            if (preg_match('/^('.$sign.')(\d{1,9})(?:\.(\d{1,2}))?$/D', $value, $parts) !== 1) {
                throw new InvalidArgumentException("第 {$row} 行 {$column} 金额格式有误");
            }
            $minor = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');
            $details[$key] = $parts[1] === '-' ? -$minor : $minor;
        }
        foreach (['provider_trade_id', 'refund_reference'] as $column) {
            $value = $values[$column] ?? '';
            if ($value !== '') {
                if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $value) !== 1) {
                    throw new InvalidArgumentException("第 {$row} 行 {$column} 编号格式有误");
                }
                $details[$column] = $value;
            }
        }
        $completedAt = $values['refund_completed_at'] ?? '';
        if ($completedAt !== '') {
            $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $completedAt, new \DateTimeZone('UTC'));
            if ($time === false || $time->format('Y-m-d\TH:i:s\Z') !== $completedAt) {
                throw new InvalidArgumentException("第 {$row} 行退款完成时间须使用 UTC 格式，例如 2026-11-25T14:00:00Z");
            }
            $details['refund_completed_at'] = $completedAt;
        }
        if ($details !== [] && (! isset($details['provider_trade_id']) || ! in_array($status, ['paid_out', 'refunded'], true))) {
            throw new InvalidArgumentException("第 {$row} 行财务明细须提供交易编号及已下发或已退款状态");
        }
        if ($status !== 'refunded' && array_intersect_key($details, array_flip(['refund_amount_minor', 'refund_reference', 'refund_completed_at'])) !== []) {
            throw new InvalidArgumentException("第 {$row} 行退款明细须对应已退款订单");
        }

        return $details;
    }

    private function columns(string $line): array
    {
        if (preg_match('/^\h*(?:"(?:[^"]|"")*"|[^",]*)(?:,\h*(?:"(?:[^"]|"")*"|[^",]*))*\h*$/D', $line) !== 1) {
            return [];
        }

        return array_map(static fn (?string $value) => trim($value ?? ''), str_getcsv($line, escape: ''));
    }
}
