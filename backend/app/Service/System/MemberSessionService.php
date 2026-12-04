<?php

namespace App\Service\System;

use App\Common\Result;
use App\Constants\Common\ErrorCode;
use App\Model\System\User;
use App\Repository\System\UserRepository;
use App\Service\Remittance\RemittanceCouponService;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Hash;

/** 创建和读取 App 会员会话。 */
#[Singleton]
final class MemberSessionService
{
    public const LOCAL_TOKEN_NAME = 'remit-local';

    public const LOCAL_SMS_TOKEN_NAME = 'remit-local-sms';

    public const SMS_TOKEN_NAME = 'remit-sms';

    public const TEST_SMS_TOKEN_NAME = 'remit-test-sms';

    /** 复用会员仓储、验证码与事务，并单独注入沙箱测试登录策略。 */
    public function __construct(
        private UserRepository $users,
        private DatabaseManager $database,
        private SmsCodeService $codes,
        private TestSmsLogin $testLogin,
        private RemittanceCouponService $coupons,
    ) {}

    /** 只有本地环境且明确设置账号邮箱，才允许使用联调登录。 */
    public function localLoginEmail(): ?string
    {
        $email = config('remit.local_login_email');

        return app()->isLocal() && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)
            ? strtolower($email)
            : null;
    }

    /** 验证唯一指定的联调账号，返回短期 App 令牌和资料。 */
    public function loginLocal(string $email, string $password, ?string $devicePublicKey = null): Result
    {
        $configuredEmail = $this->localLoginEmail();
        $member = $configuredEmail !== null && strtolower($email) === $configuredEmail
            ? $this->users->findByEmail($configuredEmail)
            : null;

        if ($member === null || $member->is_platform_staff
            || strlen($password) > 72 || str_contains($password, "\0")
            || ! Hash::check($password, $member->password)) {
            return Result::fail('账号或密码错误', ErrorCode::INVALID_CREDENTIALS);
        }

        return $this->start($member, self::LOCAL_TOKEN_NAME, $devicePublicKey);
    }

    public function localSmsEnabled(): bool
    {
        return app()->isLocal() && config('remit.local_sms_login') === true;
    }

    /** 公网短信登录必须显式开启，并且正在使用真实发送渠道。 */
    public function realSmsEnabled(): bool
    {
        return config('remit.sms.real_login_enabled') === true && config('remit.sms.channel') === 'twilio';
    }

    /** 真实发送、本地联调和沙箱测试分别判定。 */
    public function smsEnabled(): bool
    {
        return $this->realSmsEnabled() || $this->localSmsEnabled() || $this->testLogin->enabled();
    }

    /** 真实短信和本地联调可用普通号码，固定码只接受获准号码。 */
    public function allowsSmsMobile(string $mobile): bool
    {
        return $this->realSmsEnabled() || $this->localSmsEnabled() || $this->testLogin->allows($mobile);
    }

    /** 让发送响应明确区分测试码与真实短信。 */
    public function isTestSmsMobile(string $mobile): bool
    {
        return $this->testLogin->allows($mobile);
    }

    /** 校验短信验证码后登录，首次登录自动创建会员。 */
    public function loginSms(string $mobile, string $code, ?string $devicePublicKey = null): Result
    {
        if (! $this->allowsSmsMobile($mobile) || ! $this->codes->verify($mobile, $code)) {
            return Result::fail('验证码错误', ErrorCode::INVALID_CREDENTIALS);
        }

        return $this->database->transaction(function () use ($mobile, $devicePublicKey): Result {
            $test = $this->testLogin->usesDedicatedMember($mobile);
            $real = $this->realSmsEnabled();
            $member = $test
                ? $this->users->findOrRegisterTestMobile($mobile, $this->testLogin->memberEmail($mobile))
                : $this->users->findOrRegisterMobile($mobile);
            if ($member->is_platform_staff || ($test && ! $this->testLogin->allowsMember($member))
                || (! $test && $real && $this->testLogin->isDedicatedMember($member))) {
                return Result::fail('无法登录此账号', ErrorCode::INVALID_CREDENTIALS);
            }

            $tokenName = match (true) {
                $test => self::TEST_SMS_TOKEN_NAME,
                $real => self::SMS_TOKEN_NAME,
                default => self::LOCAL_SMS_TOKEN_NAME,
            };

            return $this->start($member, $tokenName, $devicePublicKey);
        }, attempts: 3);
    }

    /** 在会员行锁内重查停用状态并发令牌，与注销收尾串行化。 */
    private function start(User $member, string $name, ?string $devicePublicKey): Result
    {
        return $this->database->transaction(function () use ($member, $name, $devicePublicKey): Result {
            $current = $this->users->lockMember((int) $member->id);
            if ($current === null || $current->member_closed_at !== null) {
                return Result::fail('账号已注销，无法登录', 403);
            }
            $token = $this->users->startMemberSession($current, $name);
            if ($devicePublicKey !== null) {
                $token->accessToken->forceFill(['signing_public_key' => $devicePublicKey])->saveOrFail();
            }
            $this->coupons->prepareLocalWelcomeOffer((int) $current->getKey());

            return Result::success(['token' => $token->plainTextToken, 'member' => $this->profile($current)]);
        });
    }

    /** 返回会员标识、显示名和脱敏手机号。 */
    public function profile(User $member): array
    {
        $simulation = $this->testLogin->isDedicatedMember($member)
            ? $this->testLogin->simulationEnabled() && $this->testLogin->allowsMember($member)
            : $this->testLogin->fullLocalSimulationEnabled();

        return [
            'memberId' => (string) $member->getKey(), 'userName' => $member->name, 'masked_phone' => $member->maskedPhone(),
            ...($simulation ? ['simulation_mode' => true] : []),
        ];
    }
}
