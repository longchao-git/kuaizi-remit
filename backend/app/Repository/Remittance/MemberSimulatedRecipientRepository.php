<?php

namespace App\Repository\Remittance;

use App\Model\Remittance\MemberSimulatedRecipient;
use App\Repository\AbstractRepository;
use Illuminate\Support\Collection;

/** @extends AbstractRepository<MemberSimulatedRecipient> */
final class MemberSimulatedRecipientRepository extends AbstractRepository
{
    protected function model(): MemberSimulatedRecipient
    {
        return new MemberSimulatedRecipient;
    }

    public function owned(int $member, string $scope, ?string $method): Collection
    {
        return $this->query()->where('member_id', $member)->where('channel_scope', $scope)
            ->when($method !== null, fn ($query) => $query->where('payout_method', $method))
            ->orderByDesc('updated_at')->orderBy('reference')->get();
    }

    public function lock(string $reference): ?MemberSimulatedRecipient
    {
        return $this->query()->lockForUpdate()->find($reference);
    }

    public function save(?MemberSimulatedRecipient $recipient, array $fields): MemberSimulatedRecipient
    {
        $recipient ??= new MemberSimulatedRecipient;
        $recipient->forceFill($fields)->saveOrFail();

        return $recipient;
    }
}
