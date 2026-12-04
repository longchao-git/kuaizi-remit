<?php

namespace App\Service\System;

use App\Repository\System\SmsCodeRepository;
use App\Service\Sms\SmsChannel;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use Throwable;

/** 生成、校验短信验证码；验证码只存哈希，单次消费。 */
#[Singleton]
final class SmsCodeService
{
    public const SCENE_LOGIN = 'login';

    private const SCENE_REAL_LOGIN = 'login-real';

    /** 测试码和普通短信共用哈希存储及单次消费规则。 */
    public function __construct(
        private SmsCodeRepository $codes,
        private SmsChannel $channel,
        private DatabaseManager $database,
        private TestSmsLogin $testLogin,
    ) {}

    /**
     * 发送验证码。仅本地且开启 auto-fill 时返回 test_code。
     *
     * @return array{sent: true, test_code?: string}
     */
    public function send(string $mobile, ?string $ip = null): array
    {
        $test = $this->testLogin->allows($mobile);
        $apkAutofill = $this->testLogin->allowsApkAutofill($mobile);
        $code = $test ? $this->testLogin->code() : (string) random_int(100000, 999999);
        $ttl = (int) config('remit.sms.code_ttl', 300);
        $scene = $this->storageScene($apkAutofill);

        $this->codes->purgeExpired();
        $this->codes->replace($mobile, $scene, $this->hash($code), now()->addSeconds($ttl), $ip);

        try {
            if (! $test && ! $apkAutofill) {
                $this->channel->send($mobile, $code, self::SCENE_LOGIN);
            }
        } catch (Throwable $error) {
            $this->codes->forget($mobile, $scene);
            report($error);

            throw new RuntimeException('短信发送失败，请稍后重试', 0, $error);
        }

        return ! $test && ($apkAutofill || $this->testCodeEnabled())
            ? ['sent' => true, 'test_code' => $code]
            : ['sent' => true];
    }

    /** 校验并消费验证码；错误次数、过期与单次使用都在事务内处理。 */
    public function verify(string $mobile, string $code): bool
    {
        $scene = $this->storageScene($this->testLogin->allowsApkAutofill($mobile));

        return $this->database->transaction(function () use ($mobile, $code, $scene): bool {
            $record = $this->codes->lockActive($mobile, $scene);

            if ($record === null || $record->expires_at->isPast()) {
                if ($record !== null) {
                    $this->codes->forget($mobile, $scene);
                }

                return false;
            }

            $maxAttempts = (int) config('remit.sms.max_attempts', 10);
            if ($record->attempts >= $maxAttempts) {
                $this->codes->forget($mobile, $scene);

                return false;
            }

            $record->forceFill(['attempts' => $record->attempts + 1])->save();

            if (! hash_equals($record->code_hash, $this->hash($code))) {
                return false;
            }

            $this->codes->forget($mobile, $scene);

            return true;
        }, attempts: 3);
    }

    /** 切换真实登录时，先前签发的固定码或本地验证码无法用于注册。 */
    private function storageScene(bool $apkAutofill): string
    {
        if ($apkAutofill) {
            return 'apk-test-login';
        }

        return config('remit.sms.real_login_enabled') === true ? self::SCENE_REAL_LOGIN : self::SCENE_LOGIN;
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function testCodeEnabled(): bool
    {
        return app()->isLocal() && config('remit.sms.real_login_enabled') !== true
            && config('remit.sms.test_autofill') === true;
    }
}
