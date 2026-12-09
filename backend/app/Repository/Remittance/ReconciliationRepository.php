<?php

namespace App\Repository\Remittance;

use App\Model\Remittance\ReconciliationBatch;
use App\Model\Remittance\ReconciliationLine;
use App\Repository\AbstractRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use RuntimeException;

/** @extends AbstractRepository<ReconciliationBatch> */
final class ReconciliationRepository extends AbstractRepository
{
    protected function model(): ReconciliationBatch
    {
        return new ReconciliationBatch;
    }

    public function page(int $page, ?string $date, ?string $reference, ?string $status): LengthAwarePaginator
    {
        $pending = $this->lines()->whereColumn('batch_id', 'remittance_reconciliation_batches.id')
            ->where('result', '!=', 'matched')->whereNull('reviewed_at');
        $query = $this->query()
            ->addSelect([
                'line_count' => $this->lines()->selectRaw('COUNT(*)')->whereColumn('batch_id', 'remittance_reconciliation_batches.id'),
                'difference_count' => $this->lines()->selectRaw('COUNT(*)')->whereColumn('batch_id', 'remittance_reconciliation_batches.id')
                    ->where('result', '!=', 'matched'),
                'pending_count' => (clone $pending)->selectRaw('COUNT(*)'),
            ])
            ->when($date !== null, fn (Builder $query) => $query->whereDate('settlement_date', $date))
            ->when($reference !== null, fn (Builder $query) => $query->whereIn('id',
                $this->lines()->select('batch_id')->where('order_reference', $reference)));
        if ($status === 'voided') {
            $query->whereNotNull('voided_at');
        } elseif ($status !== null) {
            $query->whereNull('voided_at')->whereExists($pending->selectRaw('1')->toBase(), not: $status === 'reviewed');
        }

        return $query->orderByDesc('id')->paginate(20, page: $page);
    }

    public function createOnce(string $digest, array $input): ReconciliationBatch
    {
        return $this->query()->createOrFirst(['digest' => $digest], $input);
    }

    public function insertLines(array $rows): void
    {
        foreach (array_chunk($rows, 100) as $chunk) {
            if (! $this->lines()->insert($chunk)) {
                throw new RuntimeException('未能保存对账明细');
            }
        }
    }

    public function exists(int $batch): bool
    {
        return $this->query()->whereKey($batch)->exists();
    }

    public function lockBatch(int $batch): ?ReconciliationBatch
    {
        return $this->query()->lockForUpdate()->find($batch);
    }

    public function voidBatch(ReconciliationBatch $batch, int $staff, string $reason): void
    {
        $batch->forceFill(['voided_by' => $staff, 'void_reason' => $reason, 'voided_at' => now()])->saveOrFail();
    }

    public function linePage(int $batch, int $page, string $filter): LengthAwarePaginator
    {
        $query = $this->lines()->where('batch_id', $batch)->orderBy('id');
        match ($filter) {
            'differences' => $query->where('result', '!=', 'matched'),
            'pending' => $query->where('result', '!=', 'matched')->whereNull('reviewed_at')
                ->whereIn('batch_id', $this->query()->select('id')->whereNull('voided_at')),
            default => null,
        };

        return $query->paginate(30, page: $page);
    }

    public function batchLines(int $batch): Collection
    {
        return $this->lines()->where('batch_id', $batch)->orderBy('id')->get();
    }

    /** 订单及上游交易编号均匹配的已退款明细。冲突的文件不作为会员展示依据。 */
    public function refundDetails(string $reference, string $trade): ?array
    {
        $fields = array_flip(['refund_amount_minor', 'refund_reference', 'refund_completed_at']);
        $rows = $this->lines()->where('order_reference', $reference)->where('result', 'matched')
            ->where('imported_status', 'refunded')->where('financial_details->provider_trade_id', $trade)
            ->whereIn('batch_id', $this->query()->select('id')->whereNull('voided_at'))
            ->get(['financial_details'])
            ->map(static fn (ReconciliationLine $line) => array_intersect_key($line->financial_details, $fields))
            ->filter()->uniqueStrict()->values();

        return $rows->count() === 1 ? $rows->first() : null;
    }

    public function lockLine(int $batch, int $line): ?ReconciliationLine
    {
        return $this->lines()->where('batch_id', $batch)->lockForUpdate()->find($line);
    }

    public function review(ReconciliationLine $line, int $staff, string $note): void
    {
        $line->forceFill(['reviewed_by' => $staff, 'review_note' => $note, 'reviewed_at' => now()])->saveOrFail();
    }

    /** @return Builder<ReconciliationLine> */
    private function lines(): Builder
    {
        return ReconciliationLine::query();
    }
}
