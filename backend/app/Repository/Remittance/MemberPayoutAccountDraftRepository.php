<?php

namespace App\Repository\Remittance;

use App\Model\Remittance\MemberPayoutAccountDraft;
use App\Repository\AbstractRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * 草稿独立存储，不能被正式支付适配器当作已核验账户读取。
 *
 * @extends AbstractRepository<MemberPayoutAccountDraft>
 */
final class MemberPayoutAccountDraftRepository extends AbstractRepository
{
    protected function model(): MemberPayoutAccountDraft
    {
        return new MemberPayoutAccountDraft;
    }

    public function page(int $member, int $page, bool $savedBankOnly = false): LengthAwarePaginator
    {
        $query = $savedBankOnly ? $this->savedBankCards($member) : $this->query()->where('member_id', $member);

        return $query->orderByDesc('updated_at')->orderBy('reference')->paginate(20, page: $page);
    }

    public function findSavedBankCard(int $member, string $reference): ?MemberPayoutAccountDraft
    {
        return $this->savedBankCards($member)->find($reference);
    }

    /** @return Builder<MemberPayoutAccountDraft> */
    private function savedBankCards(int $member): Builder
    {
        return $this->query()->where('member_id', $member)->where('payout_method', 'bank')->whereNotNull('confirmed_order_reference');
    }

    public function rememberBankCard(#[\SensitiveParameter] array $fields): void
    {
        if (! $this->savedBankCards($fields['member_id'])->where('recipient_fingerprint', $fields['recipient_fingerprint'])->exists()) {
            $this->save(null, $fields);
        }
    }

    public function lock(string $reference): ?MemberPayoutAccountDraft
    {
        return $this->query()->lockForUpdate()->find($reference);
    }

    public function save(?MemberPayoutAccountDraft $draft, #[\SensitiveParameter] array $fields): MemberPayoutAccountDraft
    {
        $draft ??= new MemberPayoutAccountDraft;
        $draft->forceFill($fields)->saveOrFail();

        return $draft;
    }
}
