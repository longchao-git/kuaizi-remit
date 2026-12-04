<?php

namespace App\Providers;

use App\Model\System\User;
use App\Permission\PlatformRoles;
use App\Service\Remittance\Yaband\Contract\YabandRemitCallbackVerifier;
use App\Service\Remittance\Yaband\Contract\YabandRemitSigner;
use App\Service\Remittance\Yaband\YabandRemitHmacCallbackVerifier;
use App\Service\Remittance\Yaband\YabandRemitHmacSigner;
use App\Service\Sms\LogSmsChannel;
use App\Service\Sms\NullSmsChannel;
use App\Service\Sms\SmsChannel;
use App\Service\Sms\TwilioSmsChannel;
use App\Service\System\MemberSessionService;
use App\Service\System\TestSmsLogin;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $secretKey = config('yaband_remit.secret_key');
        if (is_string($secretKey) && trim($secretKey) !== '') {
            $this->app->singleton(
                YabandRemitSigner::class,
                static fn (): YabandRemitSigner => new YabandRemitHmacSigner($secretKey),
            );
            $mid = config('yaband_remit.mid');
            if (config('yaband_remit.callback_verification_enabled') === true && is_string($mid) && trim($mid) !== '') {
                $this->app->singleton(
                    YabandRemitCallbackVerifier::class,
                    static fn (): YabandRemitCallbackVerifier => new YabandRemitHmacCallbackVerifier($secretKey, $mid),
                );
            }
        }
        $this->app->singleton(SmsChannel::class, static function (): SmsChannel {
            return match ((string) config('remit.sms.channel')) {
                'log' => new LogSmsChannel,
                'twilio' => new TwilioSmsChannel,
                default => new NullSmsChannel,
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
        Event::listen(TokenAuthenticated::class, $this->recordTokenUse(...));

        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $valid): bool {
            if (! $valid) {
                return false;
            }
            $account = $token->tokenable;
            if ($account instanceof User && ! $account->is_platform_staff && $account->member_closed_at !== null) {
                return false;
            }
            if ($token->name === 'platform') {
                $staff = $token->tokenable;

                return $staff instanceof User && $staff->is_platform_staff
                    && ($token->abilities === ['*']
                        ? $staff->platform_role === null
                        : array_diff($token->abilities ?? [], PlatformRoles::abilities($staff)) === []);
            }
            if ($token->name === MemberSessionService::LOCAL_SMS_TOKEN_NAME) {
                $member = $token->tokenable;

                return app(MemberSessionService::class)->localSmsEnabled()
                    && $member instanceof User && ! $member->is_platform_staff && $member->phone_e164 !== null;
            }
            if ($token->name === MemberSessionService::SMS_TOKEN_NAME) {
                return $account instanceof User && ! $account->is_platform_staff && $account->phone_e164 !== null
                    && ! app(TestSmsLogin::class)->isDedicatedMember($account);
            }
            if ($token->name === MemberSessionService::TEST_SMS_TOKEN_NAME) {
                $member = $token->tokenable;

                return $member instanceof User && app(TestSmsLogin::class)->allowsMember($member);
            }
            if ($token->name !== MemberSessionService::LOCAL_TOKEN_NAME) {
                return $valid;
            }

            // 已发出的测试令牌也随本地配置关闭而立即失效。
            $email = app(MemberSessionService::class)->localLoginEmail();

            return $email !== null && $token->tokenable?->email === $email && ! $token->tokenable->is_platform_staff;
        });
    }

    /** 已通过鉴权的会话最多每分钟写一次活动时间，不参与令牌有效性判断。 */
    private function recordTokenUse(TokenAuthenticated $event): void
    {
        $token = $event->token;
        $now = now();
        $cutoff = $now->copy()->subMinute();
        if ($token->last_used_at?->greaterThan($cutoff)) {
            return;
        }

        // 条件更新避免同一会话的并行请求重复写入或覆盖较新的活动时间。
        $token->newQuery()->whereKey($token->getKey())
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<=', $cutoff))
            ->update(['last_used_at' => $now]);
    }

    /** 短信验证码按手机号与 IP 双维度限流，避免只换 IP 或只换号码绕过。 */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('sms-send', static fn (Request $request): array => [
            Limit::perMinute(1)->by('sms-send:phone:'.self::smsPhoneBucket($request)),
            Limit::perHour(5)->by('sms-send:phone:'.self::smsPhoneBucket($request)),
            Limit::perDay(10)->by('sms-send:phone:'.self::smsPhoneBucket($request)),
            Limit::perMinute(5)->by('sms-send:ip:'.$request->ip()),
        ]);

        RateLimiter::for('sms-login', static fn (Request $request): array => [
            Limit::perMinute(5)->by('sms-login:phone:'.self::smsPhoneBucket($request)),
            Limit::perMinute(10)->by('sms-login:ip:'.$request->ip()),
        ]);
    }

    private static function smsPhoneBucket(Request $request): string
    {
        $mobile = $request->input('mobile');
        if (! is_string($mobile)) {
            return 'invalid';
        }

        return hash_hmac('sha256', 'sms-rate-limit:'.$mobile, (string) config('app.key'));
    }
}
