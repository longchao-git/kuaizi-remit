<?php

namespace App\Service\Remittance;

use App\Common\Result;
use App\Model\Remittance\MemberClosureRequest;
use App\Repository\Remittance\MemberClosureRepository;
use App\Repository\Remittance\RemittanceOrderRepository;
use App\Repository\Remittance\YabandRemitMemberRepository;
use App\Repository\System\UserRepository;
use App\Service\Remittance\Yaband\YabandException;
use App\Service\System\TestSmsLogin;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** 会员确认后直接执行注销，结果不确定时仅查询原请求的状态。 */
#[Singleton]
final class MemberClosureExecutionService
{
    /** 复用资金门禁、会员绑定和原注销执行记录。 */
    public function __construct(
        private MemberClosureRepository $requests,
        private RemittanceOrderRepository $orders,
        private YabandRemitMemberRepository $links,
        private UserRepository $users,
        private RemittanceChannels $channels,
        private TestSmsLogin $testLogin,
        private DatabaseManager $database,
    ) {}

    /** 与开户/资料提交共用会员锁，防止注销过程中发生上游身份变更。 */
    public function close(int $memberId): Result
    {
        $lock = Cache::lock('yaband-remit:kyc:'.$memberId, 75);
        if (! $lock->get()) {
            return Result::fail('会员身份或注销请求正在处理，请稍后核实', 409);
        }
        try {
            return $this->perform($memberId);
        } finally {
            $lock->release();
        }
    }

    /** 先持久化尝试，再在事务之外调用上游；任何不确定响应都保留待核实状态。 */
    private function perform(int $memberId): Result
    {
        $prepared = $this->prepare($memberId);
        if ($prepared instanceof Result) {
            return $prepared;
        }
        ['request' => $request, 'verify' => $verify] = $prepared;
        $id = (int) $request->getKey();
        try {
            if ($request->execution_uid !== null) {
                $link = $this->links->findFor((int) $request->member_id);
                if ($link?->uid !== $request->execution_uid) {
                    throw new YabandException('注销账号绑定不一致。');
                }
                $channel = $this->channels->resolve($this->channels->storedScope($link->channel_scope));
                if ($verify) {
                    $status = $channel->queryKyc((string) Str::uuid(), $request->execution_uid);
                    if (($status['user_status_code'] ?? null) !== '1002') {
                        $this->requests->markUncertain($id, '尚未确认雅本账号已停用，请稍后核实或联系雅本处理');

                        return Result::fail('注销结果尚未确认，请稍后再次查看', 409);
                    }
                } else {
                    $channel->closeAccount($request->execution_request_id, $request->execution_uid);
                }
            }

            return $this->complete($request);
        } catch (YabandException) {
            $this->requests->markUncertain($id, '上游注销结果待核实');

            return Result::fail('注销结果尚未确认，请稍后再次打开账号注销查看', 503);
        }
    }

    /**
     * 锁定当前会员后检查未结清订单，并持久化本次注销意图与渠道账号。
     *
     * @return array{request: MemberClosureRequest, verify: bool}|Result
     */
    private function prepare(int $memberId): array|Result
    {
        return $this->database->transaction(function () use ($memberId): array|Result {
            $member = $this->users->lockMember($memberId);
            if ($member === null) {
                return Result::fail('找不到可注销的会员', 404);
            }
            if ($this->testLogin->allowsMember($member)) {
                return Result::fail('专用回归测试账号不执行注销', 403);
            }
            if ($member->member_closed_at !== null) {
                return $this->completed();
            }
            if ($this->orders->hasUnsettled($memberId)) {
                return Result::fail('仍有未结清订单，请先处理汇款或退款', 409);
            }
            $row = $this->requests->lockLatest($memberId);
            $link = $this->links->findFor($memberId);
            $uid = $link?->uid;
            if ($uid !== null) {
                try {
                    $this->channels->resolve($this->channels->storedScope($link->channel_scope));
                } catch (YabandException) {
                    return Result::fail('原账户注销通道暂不可用', 503);
                }
            }
            if ($row?->execution_request_id !== null) {
                if ($row->execution_uid !== $uid) {
                    return Result::fail('会员上游绑定已变化，请人工核对原注销请求', 409);
                }
                $this->requests->recordVerification($row, $memberId);

                return ['request' => $row, 'verify' => true];
            }
            if ($row === null || $row->status === 'rejected') {
                $row = $this->requests->create($memberId);
            }
            $this->requests->beginExecution($row, $memberId, $uid);

            return ['request' => $row, 'verify' => false];
        }, attempts: 3);
    }

    /** 上游停用确认后再次检查资金与绑定，同一事务内关闭登录、撤销令牌并完成申请。 */
    private function complete(MemberClosureRequest $request): Result
    {
        return $this->database->transaction(function () use ($request): Result {
            $member = $this->users->lockMember((int) $request->member_id);
            $row = $this->requests->lock((int) $request->id);
            if ($row === null || $member === null || $row->execution_request_id !== $request->execution_request_id) {
                return Result::fail('注销记录已变化，请人工核实处理结果', 409);
            }
            if ($row->execution_status === 'completed') {
                return $this->completed();
            }
            if ($row->status !== 'approved' || $this->links->findFor((int) $member->id)?->uid !== $row->execution_uid
                || $this->orders->hasUnsettled((int) $member->id)) {
                $this->requests->markUncertain((int) $row->id, '上游停用已确认，本地绑定或未结清业务需核对');

                return Result::fail('上游停用已确认，本地仍有待核对业务，请处理后核实结果', 409);
            }
            $this->users->closeMember($member);
            $link = $this->links->findFor((int) $member->id);
            if ($link !== null && $row->execution_uid !== null) {
                $this->links->saveState($link, $row->execution_uid, [
                    ...($link->statuses ?? []), 'user_status_code' => '1002', 'remittance_enabled' => false,
                    'can_start_idv' => false, 'can_submit_profile' => false,
                ]);
            }
            $this->requests->completeExecution($row, '账号注销已完成，登录已关闭；历史业务记录保留');

            return $this->completed();
        }, attempts: 3);
    }

    private function completed(): Result
    {
        return Result::success(['execution_status' => 'completed'], '账号注销已完成');
    }
}
