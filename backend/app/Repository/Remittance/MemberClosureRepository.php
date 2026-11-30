<?php

namespace App\Repository\Remittance;

use App\Model\Remittance\MemberClosureRequest;
use App\Repository\AbstractRepository;
use Illuminate\Support\Str;

/** @extends AbstractRepository<MemberClosureRequest> */
final class MemberClosureRepository extends AbstractRepository
{
    protected function model(): MemberClosureRequest
    {
        return new MemberClosureRequest;
    }

    public function lockLatest(int $member): ?MemberClosureRequest
    {
        return $this->query()->where('member_id', $member)->orderByDesc('id')->lockForUpdate()->first();
    }

    public function approved(int $member): bool
    {
        return $this->query()->where('member_id', $member)->where('status', 'approved')->exists();
    }

    public function create(int $member): MemberClosureRequest
    {
        return $this->query()->create(['member_id' => $member, 'status' => 'approved']);
    }

    public function lock(int $id): ?MemberClosureRequest
    {
        return $this->query()->lockForUpdate()->find($id);
    }

    /** 保留已进入注销的状态口径，阻止会员在渠道执行期间发起新业务。 */
    public function beginExecution(MemberClosureRequest $row, int $actor, ?string $uid): void
    {
        $row->forceFill([
            'status' => 'approved', 'execution_status' => 'processing', 'execution_request_id' => (string) Str::uuid(),
            'execution_uid' => $uid, 'execution_started_at' => now(), 'executed_by' => $actor,
            'execution_note' => '注销请求处理中',
        ])->saveOrFail();
    }

    /** 核实只记录查询操作，不修改原始请求或重复发起注销。 */
    public function recordVerification(MemberClosureRequest $row, int $actor): void
    {
        $row->forceFill(['last_checked_at' => now(), 'last_checked_by' => $actor])->saveOrFail();
    }

    /** 保留不确定结果，禁止把异常当成功或覆盖已经完成的注销。 */
    public function markUncertain(int $id, string $note): void
    {
        $this->query()->whereKey($id)->where('execution_status', '!=', 'completed')
            ->update(['execution_status' => 'pending_confirmation', 'execution_note' => $note]);
    }

    /** 本地登录关闭和执行完成由服务放在同一事务内保存。 */
    public function completeExecution(MemberClosureRequest $row, string $note): void
    {
        $row->forceFill(['execution_status' => 'completed', 'executed_at' => now(), 'execution_note' => $note])->saveOrFail();
    }
}
