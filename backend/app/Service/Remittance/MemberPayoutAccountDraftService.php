<?php

namespace App\Service\Remittance;

use App\Common\PaginationPayload;
use App\Common\Result;
use App\Model\Remittance\MemberPayoutAccountDraft;
use App\Model\Remittance\RemittanceOrder;
use App\Repository\Remittance\MemberClosureRepository;
use App\Repository\Remittance\MemberPayoutAccountDraftRepository;
use App\Repository\System\UserRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/** 管理待核验草稿和已用于建单的常用收款人。 */
final class MemberPayoutAccountDraftService
{
    /** 复用会员及注销状态检查，所有草稿变更在同一会员事务内完成。 */
    public function __construct(
        private MemberPayoutAccountDraftRepository $drafts,
        private UserRepository $users,
        private MemberClosureRepository $closures,
        private DatabaseManager $database,
    ) {}

    /** 分页仅查询本人草稿，并逐条生成脱敏视图。 */
    public function page(int $member, int $page, bool $savedBankOnly = false): Result
    {
        $rows = $this->drafts->page($member, $page, $savedBankOnly);

        return Result::success(PaginationPayload::from(array_map($this->present(...), $rows->items()), $rows->total(), $page, $rows->perPage())->toArray());
    }

    /** 会员锁防止与注销冲突，版本号防止旧页面覆盖刚修改的收款资料。 */
    public function save(int $member, string $reference, array $input): Result
    {
        return $this->database->transaction(function () use ($member, $reference, $input): Result {
            $user = $this->users->lockMember($member);
            if ($user === null || $user->member_closed_at !== null || $this->closures->approved($member)) {
                return Result::fail('账号当前无法修改收款资料', 409);
            }
            $draft = $this->drafts->lock($reference);
            if ($draft !== null && (int) $draft->member_id !== $member) {
                return Result::fail('收款资料不存在', 404);
            }
            if ($draft?->confirmed_order_reference !== null) {
                return Result::fail('请在下次建单时填写新的收款资料', 409);
            }
            $relationship = $input['relationship'] ?? null;
            $account = trim($input['account'] ?? '');
            if ($relationship === '01' && ($input['payout_method'] !== 'bank' || ! preg_match('/\A[0-9]{12,25}\z/', $account))) {
                return Result::fail('请填写有效的本人银联卡号', 422);
            }
            if ($draft?->relationship !== null && $relationship === null) {
                return Result::fail('修改本人银联卡时请提供本人收款资料', 422);
            }
            $submittedDetails = [
                'first_name' => trim($input['first_name']), 'last_name' => trim($input['last_name']),
                'account' => $account,
                ...($relationship === '01' ? ['phone' => $input['phone']] : []),
            ];
            // 首次保存的响应丢失时，相同请求只读取原结果；不能改写资料或绕过编辑版本检查。
            if ($draft !== null && ($input['revision'] ?? null) === null
                && $draft->payout_method === $input['payout_method'] && $draft->relationship === $relationship
                && $draft->details === $submittedDetails) {
                return Result::success($this->present($draft));
            }
            if (($draft === null && ! empty($input['revision']))
                || ($draft !== null && $draft->revision !== ($input['revision'] ?? null))) {
                return Result::fail('收款资料已更新，请刷新后重新编辑', 409);
            }
            if ($account === '' && $draft !== null && $draft->payout_method !== $input['payout_method']) {
                return Result::fail('更换收款方式时请重新填写收款账号', 422);
            }
            $account = $account !== '' ? $account : ($draft?->details['account'] ?? '');
            if ($account === '') {
                return Result::fail('请填写收款账号', 422);
            }
            $saved = $this->drafts->save($draft, [
                'reference' => $reference, 'member_id' => $member, 'payout_method' => $input['payout_method'],
                'relationship' => $relationship,
                'details' => [...$submittedDetails, 'account' => $account],
                'revision' => (string) Str::uuid(),
            ]);

            return Result::success($this->present($saved));
        });
    }

    /** 在会员锁内去重并保存本笔实际提交的收款资料。 */
    public function rememberBankCard(RemittanceOrder $order, #[\SensitiveParameter] array $payee): void
    {
        $this->database->transaction(function () use ($order, $payee): void {
            $member = (int) $order->member_id;
            $user = $this->users->lockMember($member);
            if ($user === null || $user->member_closed_at !== null || $this->closures->approved($member)) {
                return;
            }
            $details = [
                'first_name' => $payee['first_name'],
                'last_name' => $payee['last_name'],
                'account' => $payee['account'],
                'phone' => $payee['phone'],
            ];
            $fingerprint = hash_hmac('sha256', json_encode(
                [$member, $payee['relationship'], $details], JSON_THROW_ON_ERROR,
            ), (string) config('app.key'));
            $this->drafts->rememberBankCard([
                'reference' => (string) Str::uuid(),
                'member_id' => $member,
                'payout_method' => 'bank',
                'relationship' => $payee['relationship'],
                'details' => $details,
                'revision' => (string) Str::uuid(),
                'confirmed_order_reference' => $order->reference,
                'recipient_fingerprint' => $fingerprint,
            ]);
        }, attempts: 3);
    }

    /** 只将该会员明确选中的版本交给本笔银联建单。 */
    public function bankCardForCheckout(int $member, string $reference, string $revision): Result
    {
        $draft = $this->drafts->findSavedBankCard($member, strtolower($reference));
        if ($draft === null) {
            return Result::fail('已保存的收款银行卡不存在', 404);
        }
        if ($draft->revision !== strtolower($revision)) {
            return Result::fail('收款银行卡资料已更新，请返回重新选择', 409);
        }

        return Result::success([...$draft->details, 'relationship' => $draft->relationship]);
    }

    /** 账号保留末四位便于识别；短账号全遮盖，响应不携带原始账号。 */
    private function present(MemberPayoutAccountDraft $draft): array
    {
        $details = $draft->details;
        $account = $details['account'];

        return [
            'reference' => $draft->reference, 'revision' => $draft->revision, 'payout_method' => $draft->payout_method,
            'first_name' => $details['first_name'], 'last_name' => $details['last_name'],
            'relationship' => $draft->relationship,
            'masked_account' => mb_strlen($account) > 4 ? '****'.mb_substr($account, -4) : '****',
            'status' => 'pending_verification', 'can_pay' => false, 'updated_at' => $draft->updated_at->toISOString(),
        ];
    }
}
