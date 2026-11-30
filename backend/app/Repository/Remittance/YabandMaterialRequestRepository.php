<?php

namespace App\Repository\Remittance;

use App\Model\Remittance\YabandMaterialRequest;
use App\Repository\AbstractRepository;
use App\Service\Remittance\RemittanceChannels;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** @extends AbstractRepository<YabandMaterialRequest> */
final class YabandMaterialRequestRepository extends AbstractRepository
{
    protected function model(): YabandMaterialRequest
    {
        return new YabandMaterialRequest;
    }

    public function page(int $page, ?int $member, array $filters = []): LengthAwarePaginator
    {
        return $this->inSimulationScope($filters['simulation_scope'] ?? null)
            ->when($member !== null, fn ($query) => $query->where('member_id', $member))
            ->when(isset($filters['member_id']), fn ($query) => $query->where('member_id', $filters['member_id']))
            ->when(isset($filters['question_id']), fn ($query) => $query->where('question_id', $filters['question_id']))
            ->when(isset($filters['status']), function ($query) use ($filters): void {
                if ($filters['status'] === '6003') {
                    $query->where(fn ($state) => $state->where('status', '6003')
                        ->orWhere(fn ($expired) => $expired->where('status', '6001')->where('deadline_at', '<=', now())));
                } else {
                    $query->where('status', $filters['status']);
                    if ($filters['status'] === '6001') {
                        $query->where('deadline_at', '>', now());
                    }
                }
            })
            ->orderByDesc('created_at')->orderByDesc('reference')->paginate(20, page: $page);
    }

    public function findForStaff(string $reference): ?YabandMaterialRequest
    {
        return $this->inSimulationScope(null)->find($reference);
    }

    public function find(string $reference, int $member, ?string $simulationScope = null): ?YabandMaterialRequest
    {
        return $this->inSimulationScope($simulationScope)->where('member_id', $member)->find($reference);
    }

    /** 固定码模拟补件与运营补件分别读取。 */
    private function inSimulationScope(?string $scope): Builder
    {
        $query = $this->query();

        return $scope === RemittanceChannels::TEST_SMS ? $query->where('channel_scope', $scope)
            : $query->where(fn ($filter) => $filter->whereNull('channel_scope')->orWhere('channel_scope', '!=', RemittanceChannels::TEST_SMS));
    }

    /** 仅查同一会员、订单和渠道下未到期的待提交任务。 */
    public function pendingReferenceForOrder(string $order, int $member, ?string $scope): ?string
    {
        return $this->query()->where('order_reference', $order)
            ->where('member_id', $member)->where('channel_scope', $scope)
            ->where('status', '6001')->where('deadline_at', '>', now())
            ->orderBy('deadline_at')->orderBy('reference')->value('reference');
    }

    public function register(string $question, array $fields): YabandMaterialRequest
    {
        return $this->query()->firstOrCreate(['question_id' => $question], ['reference' => (string) Str::uuid(), ...$fields]);
    }

    public function reserve(YabandMaterialRequest $task, string $hash): void
    {
        $task->forceFill(['submission_id' => (string) Str::uuid(), 'submission_hash' => $hash])->saveOrFail();
    }

    public function saveStatus(YabandMaterialRequest $task, string $status, bool $submissionConfirmed): void
    {
        $task->forceFill([
            'status' => $status,
            'submission_hash' => $submissionConfirmed ? $task->submission_hash : null,
        ])->saveOrFail();
    }
}
