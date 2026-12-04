<?php

namespace App\Service\System;

use App\Model\System\User;

/** 管理专用测试会员的登录和模拟汇款资格。 */
final class TestSmsLogin
{
    /** 测试模式默认关闭，正式第三方地址、空手机号或无效验证码均不开放。 */
    public function enabled(): bool
    {
        return config('remit.sms.real_login_enabled') !== true
            && config('remit.test_sms_login.enabled') === true
            && rtrim((string) config('yaband_remit.base_url'), '/') === 'https://remittestv2.yabandpay.com'
            && preg_match('/^\+34[67][0-9]{8}$/D', (string) config('remit.test_sms_login.mobile')) === 1
            && preg_match('/^[0-9]{6}$/D', $this->code()) === 1;
    }

    /** 固定验证码只适用于唯一配置的测试号码。 */
    public function allows(string $mobile): bool
    {
        return $this->enabled() && hash_equals((string) config('remit.test_sms_login.mobile'), $mobile);
    }

    /** 只在本地 SQLite 模拟环境中为指定大陆号码返回随机测试码。 */
    private function apkAutofillEnabled(): bool
    {
        return app()->isLocal()
            && config('database.default') === 'sqlite'
            && config('remit.channel') === 'local'
            && config('remit.sms.real_login_enabled') === true
            && config('remit.sms.channel') === 'twilio'
            && config('remit.sms.test_autofill') === true
            && preg_match('/^\+861[3-9][0-9]{9}$/D', (string) config('remit.sms.apk_autofill_mobile')) === 1;
    }

    public function allowsApkAutofill(string $mobile): bool
    {
        return $this->apkAutofillEnabled() && hash_equals((string) config('remit.sms.apk_autofill_mobile'), $mobile);
    }

    /** 两种测试登录统一使用专用会员和专用会话。 */
    public function usesDedicatedMember(string $mobile): bool
    {
        return $this->allows($mobile) || $this->allowsApkAutofill($mobile);
    }

    /** 测试码由私有运行配置注入，不把真实测试凭据写入仓库。 */
    public function code(): string
    {
        return (string) config('remit.test_sms_login.code');
    }

    /** 确定内部邮箱用于区分专用测试账号与同手机号的普通账号。 */
    public function memberEmail(string $mobile): string
    {
        return 'test-sms-'.hash('sha256', $mobile).'@members.invalid';
    }

    /** 已有测试会话随配置关闭而失效，也不能接管普通会员或员工。 */
    public function allowsMember(User $member): bool
    {
        return $this->isDedicatedMember($member) && $this->usesDedicatedMember($member->phone_e164);
    }

    /** 专用身份即使关闭固定码或切换渠道，也不会转成可真实汇款的普通会员。 */
    public function isDedicatedMember(User $member): bool
    {
        if ($member->is_platform_staff || ! str_starts_with($member->email, 'test-sms-')) {
            return false;
        }

        $mobile = $member->phone_e164;

        return $mobile !== null && hash_equals($this->memberEmail($mobile), $member->email);
    }

    /** APK 回填只在本地模拟环境开放，固定码的沙箱规则沿用原配置。 */
    public function simulationEnabled(): bool
    {
        return $this->apkAutofillEnabled() || (config('remit.test_sms_login.simulation_enabled') === true
            && config('yaband_remit.environment') === 'sandbox' && $this->enabled());
    }

    /** 普通测试会员只在显式开启的本地 SQLite 模拟环境中自助测试。 */
    public function fullLocalSimulationEnabled(): bool
    {
        return app()->isLocal()
            && config('database.default') === 'sqlite'
            && config('remit.channel') === 'local'
            && config('remit.local_full_app_testing') === true;
    }

    /** 专用会员沿用原会话校验，普通会员仅在完整本地测试环境中操作。 */
    public function allowsSimulation(User $member): bool
    {
        if (! $this->isDedicatedMember($member)) {
            return ! $member->is_platform_staff && $this->fullLocalSimulationEnabled();
        }

        return $member->currentAccessToken()?->name === MemberSessionService::TEST_SMS_TOKEN_NAME
            && $this->simulationEnabled() && $this->allowsMember($member);
    }
}
