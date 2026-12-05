<?php

namespace App\Service\Remittance;

use App\Common\Result;
use App\Model\Remittance\MemberSimulatedRecipient;
use App\Model\System\User;
use App\Repository\Remittance\MemberClosureRepository;
use App\Repository\Remittance\MemberSimulatedRecipientRepository;
use App\Repository\System\UserRepository;
use App\Service\Remittance\Yaband\YabandException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/** 模拟收款人只供当前会员的模拟报价和订单使用。 */
final class MemberSimulatedRecipientService
{
    public const RELATIONSHIPS = ['02' => '配偶', '03' => '子女', '04' => '父母', '12' => '朋友'];

    public function __construct(
        private MemberSimulatedRecipientRepository $recipients,
        private UserRepository $users,
        private MemberClosureRepository $closures,
        private DatabaseManager $database,
        private RemittanceChannels $channels,
    ) {}

    /** 仅在当前模拟渠道可用时读取已保存的收款人。 */
    public function list(User $member): Result
    {
        $scope = $this->scope($member);

        return $scope === null ? Result::fail('收款人测试仅在模拟模式开放', 403)
            : Result::success($this->accounts($member, $scope));
    }

    /** 用版本号保护编辑，响应丢失后可重试同一份资料。 */
    public function save(User $member, string $reference, array $input): Result
    {
        $scope = $this->scope($member);
        if ($scope === null) {
            return Result::fail('收款人测试仅在模拟模式开放', 403);
        }
        $memberId = (int) $member->getKey();
        $details = ['name' => trim($input['name']), 'relationship' => $input['relationship'], 'account_hint' => $input['account_hint']];

        try {
            return $this->database->transaction(function () use ($memberId, $scope, $reference, $input, $details): Result {
                $locked = $this->users->lockMember($memberId);
                if ($locked === null || $locked->member_closed_at !== null || $this->closures->approved($memberId)) {
                    return Result::fail('账号当前无法修改收款资料', 409);
                }
                $row = $this->recipients->lock($reference);
                if ($row !== null && ((int) $row->member_id !== $memberId || $row->channel_scope !== $scope)) {
                    return Result::fail('收款人不存在', 404);
                }
                if ($row !== null && $row->payout_method === $input['payout_method'] && $row->details === $details) {
                    return Result::success($this->present($row));
                }
                if ($row?->revision !== ($input['revision'] ?? null)) {
                    return Result::fail('收款资料已更新，请重新打开后编辑', 409);
                }
                $saved = $this->recipients->save($row, [
                    'reference' => $reference, 'member_id' => $memberId, 'channel_scope' => $scope,
                    'payout_method' => $input['payout_method'], 'details' => $details, 'revision' => (string) Str::uuid(),
                ]);

                return Result::success($this->present($saved));
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            return Result::fail('收款人不存在', 404);
        }
    }

    /** 收款人按会员、当前模拟空间和选定到账方式隔离。 */
    public function accounts(User $member, string $scope, ?string $method = null): array
    {
        if ($this->scope($member) !== $scope) {
            return [];
        }

        return $this->recipients->owned((int) $member->getKey(), $scope, $method)->map($this->present(...))->all();
    }

    private function scope(User $member): ?string
    {
        try {
            $scope = $this->channels->memberScope($member);

            return $this->channels->usesInteractiveSimulation($scope) ? $scope : null;
        } catch (YabandException) {
            return null;
        }
    }

    private function present(MemberSimulatedRecipient $recipient): array
    {
        $details = $recipient->details;

        return [
            'reference' => $recipient->reference, 'revision' => $recipient->revision, 'payout_method' => $recipient->payout_method,
            'name' => $details['name'], 'relationship' => $details['relationship'], 'account_hint' => $details['account_hint'],
            'label' => $details['name'].' · '.self::RELATIONSHIPS[$details['relationship']].' · '.$details['account_hint'],
        ];
    }
}
