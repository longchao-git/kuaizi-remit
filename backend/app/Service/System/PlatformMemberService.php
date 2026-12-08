<?php

namespace App\Service\System;

use App\Common\PaginationPayload;
use App\Common\Result;
use App\Model\Remittance\YabandRemitMember;
use App\Model\System\User;
use App\Repository\Remittance\YabandRemitMemberRepository;
use App\Repository\System\UserRepository;
use Illuminate\Container\Attributes\Singleton;

/** 运营后台会员查询。 */
#[Singleton]
final class PlatformMemberService
{
    /** 使用已保存的会员账户。 */
    public function __construct(private UserRepository $users, private YabandRemitMemberRepository $kycMembers) {}

    /** 按编号、姓名或邮箱查询会员，返回后台列表字段。 */
    public function page(string $keyword, int $page): Result
    {
        $rows = $this->users->memberPage($keyword, $page);
        $links = $this->kycMembers->forMembers($rows->getCollection()->modelKeys());
        $items = array_map(fn (User $user) => $this->summary($user, $links->get($user->id)), $rows->items());

        return Result::success(PaginationPayload::from($items, $rows->total(), $page, $rows->perPage())->toArray());
    }

    /** 只提供认证状态快照，不返回认证证件、账户原文或上游报告。 */
    public function detail(User $member): array
    {
        $link = $this->kycMembers->findFor($member->getKey());
        $statuses = $link?->statuses ?? [];

        return [
            ...$this->summary($member, $link),
            'kyc_details' => [
                'idv_code' => $statuses['idv_status_code'] ?? null,
                'profile_code' => $statuses['profile_status_code'] ?? null,
                'remittance_code' => $statuses['remit_status_code'] ?? null,
                'remittance_enabled' => $statuses['remittance_enabled'] ?? null,
                'updated_at' => $statuses === [] ? null : $link->updated_at?->toISOString(),
            ],
        ];
    }

    private function summary(User $user, ?YabandRemitMember $link): array
    {
        $generatedEmail = str_ends_with($user->email, '@mobile.invalid')
            || preg_match('/^test-sms-[0-9a-f]{64}@members\.invalid$/D', $user->email) === 1;

        return [
            'id' => (string) $user->getKey(),
            'name' => $user->name,
            'email' => $generatedEmail ? null : $user->email,
            'masked_phone' => $user->maskedPhone(),
            'kyc_registered' => $link?->uid !== null,
            'kyc_code' => $link?->statuses['kyc_status_code'] ?? null,
            'created_at' => $user->created_at?->toISOString(),
        ];
    }
}
