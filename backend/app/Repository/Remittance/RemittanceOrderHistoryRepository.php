<?php

namespace App\Repository\Remittance;

use App\Model\Remittance\RemittanceOrder;
use App\Model\Remittance\RemittanceOrderHistoryEntry;
use App\Model\System\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final class RemittanceOrderHistoryRepository
{
    /** 只保存这次上游核对确认的变化，同一状态反复查单不再产生事件。 */
    public function recordStateChanges(RemittanceOrder $order, string $income, string $outgoing, string $refund): void
    {
        $previous = ['payment' => $order->income_code, 'payout' => $order->outgoing_code, 'refund' => $order->refund_code];
        $now = now();
        $events = [];
        foreach (['payment' => $income, 'payout' => $outgoing, 'refund' => $refund] as $kind => $code) {
            if ($previous[$kind] !== $code) {
                $events[] = ['order_id' => $order->getKey(), 'kind' => $kind, 'state_code' => $code, 'created_at' => $now];
            }
        }
        if ($events !== []) {
            RemittanceOrderHistoryEntry::query()->insert($events);
        }
    }

    /** @return Collection<int, RemittanceOrderHistoryEntry> */
    public function states(int $orderId): Collection
    {
        return RemittanceOrderHistoryEntry::query()->where('order_id', $orderId)
            ->whereIn('kind', ['payment', 'payout', 'refund'])->orderBy('id')->get();
    }

    public function notes(int $orderId, int $page): LengthAwarePaginator
    {
        return RemittanceOrderHistoryEntry::query()->where('order_id', $orderId)
            ->where('kind', 'note')->orderByDesc('id')->paginate(20, page: $page);
    }

    public function storeNote(int $orderId, User $operator, string $requestId, string $note): RemittanceOrderHistoryEntry
    {
        return RemittanceOrderHistoryEntry::query()->createOrFirst([
            'order_id' => $orderId, 'request_id' => $requestId,
        ], [
            'kind' => 'note', 'note' => $note, 'operator_id' => $operator->getKey(),
            'operator_name' => $operator->name, 'created_at' => now(),
        ]);
    }
}
