<?php

namespace Tests\Feature;

use App\Model\System\User;
use App\Service\Sms\SmsChannel;
use App\Service\System\MemberSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SmsCodeTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE = '+34600000000';

    private const APK_MOBILE = '+8613800138000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('env', 'local');
        config(['remit.local_sms_login' => true, 'remit.sms.test_autofill' => true]);
    }

    public function test_code_is_single_use_and_expires_after_five_minutes(): void
    {
        $code = $this->sendCode();
        $this->postJson('/api/app/auth/sms-login', ['mobile' => self::MOBILE, 'code' => $code])
            ->assertJsonPath('code', 0);

        $this->travel(61)->seconds();
        $code = $this->sendCode();
        $this->travel(301)->seconds();
        $this->postJson('/api/app/auth/sms-login', ['mobile' => self::MOBILE, 'code' => $code])
            ->assertJsonPath('code', 1001);
    }

    public function test_code_is_invalidated_after_five_failed_attempts(): void
    {
        $code = $this->sendCode();

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/app/auth/sms-login', ['mobile' => self::MOBILE, 'code' => '000000'])
                ->assertJsonPath('code', 1001);
        }

        $this->travel(61)->seconds();
        $this->postJson('/api/app/auth/sms-login', ['mobile' => self::MOBILE, 'code' => $code])
            ->assertJsonPath('code', 1001);
    }

    public function test_send_is_throttled_per_phone_number(): void
    {
        $this->sendCode();

        $this->postJson('/api/app/auth/sms-code', ['mobile' => self::MOBILE])
            ->assertStatus(429)
            ->assertJsonPath('code', 429);

        $this->travel(61)->seconds();
        $this->sendCode();
    }

    public function test_test_code_is_only_returned_when_autofill_is_enabled(): void
    {
        config(['remit.sms.test_autofill' => false]);

        $data = $this->postJson('/api/app/auth/sms-code', ['mobile' => self::MOBILE])
            ->assertJsonPath('data.sent', true)
            ->json('data');

        $this->assertArrayNotHasKey('test_code', $data);
    }

    public function test_send_returns_business_error_when_channel_is_unavailable(): void
    {
        $this->app->instance(SmsChannel::class, new class implements SmsChannel
        {
            public function send(string $mobileE164, string $code, string $scene): void
            {
                throw new RuntimeException('channel down');
            }
        });

        $this->postJson('/api/app/auth/sms-code', ['mobile' => self::MOBILE])
            ->assertJsonPath('code', 503);
        $this->assertDatabaseCount('sms_codes', 0);
    }

    public function test_apk_autofill_uses_only_the_configured_cn_number_while_other_numbers_use_twilio(): void
    {
        $this->enableApkAutofill();

        $code = $this->postJson('/app/auth/sms-code', ['mobile' => self::APK_MOBILE])
            ->assertJsonPath('msg', '测试验证码已回填')->json('data.test_code');
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/D', $code);
        Http::assertNothingSent();

        $login = $this->postJson('/app/auth/sms-login', ['mobile' => self::APK_MOBILE, 'code' => $code])
            ->assertJsonPath('code', 0)->assertJsonPath('data.member.simulation_mode', true);
        $this->assertDatabaseHas('personal_access_tokens', ['name' => MemberSessionService::TEST_SMS_TOKEN_NAME]);
        $this->postJson('/app/auth/sms-login', ['mobile' => self::APK_MOBILE, 'code' => $code])
            ->assertJsonPath('code', 1001);

        foreach ([self::MOBILE, '+8613900139000'] as $mobile) {
            $this->postJson('/app/auth/sms-code', ['mobile' => $mobile])
                ->assertJsonPath('data.sent', true)->assertJsonMissingPath('data.test_code');
            Http::assertSent(fn (Request $request): bool => $request['To'] === $mobile);
        }
        Http::assertSentCount(2);
        $foreign = Http::recorded(fn (Request $request): bool => $request['To'] === self::MOBILE)->first()[0];
        preg_match('/[0-9]{6}/', $foreign['Body'], $codeFromSms);
        $this->postJson('/app/auth/sms-login', ['mobile' => self::MOBILE, 'code' => $codeFromSms[0]])
            ->assertJsonPath('code', 0)->assertJsonMissingPath('data.member.simulation_mode');
        $this->assertDatabaseHas('personal_access_tokens', ['name' => MemberSessionService::SMS_TOKEN_NAME]);

        $token = $login->json('data.token');
        $this->withToken($token)->getJson('/app/auth/current')->assertOk();
        config(['remit.sms.test_autofill' => false]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/app/auth/current')->assertUnauthorized();
    }

    public function test_apk_autofill_code_cannot_log_into_an_existing_member_or_be_used_in_real_mode(): void
    {
        $this->enableApkAutofill();
        User::factory()->create(['phone_e164' => self::APK_MOBILE, 'is_platform_staff' => false]);

        $code = $this->postJson('/app/auth/sms-code', ['mobile' => self::APK_MOBILE])->json('data.test_code');
        $this->postJson('/app/auth/sms-login', ['mobile' => self::APK_MOBILE, 'code' => $code])
            ->assertJsonPath('code', 1001);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->travel(61)->seconds();
        $code = $this->postJson('/app/auth/sms-code', ['mobile' => self::APK_MOBILE])->json('data.test_code');
        config(['remit.channel' => 'yaband']);
        $this->postJson('/app/auth/sms-login', ['mobile' => self::APK_MOBILE, 'code' => $code])
            ->assertJsonPath('code', 1001);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        Http::assertNothingSent();

        config(['remit.channel' => 'local']);
        $this->app->instance('env', 'production');
        $this->travel(61)->seconds();
        $this->postJson('/app/auth/sms-code', ['mobile' => self::APK_MOBILE])
            ->assertJsonPath('data.sent', true)->assertJsonMissingPath('data.test_code');
        Http::assertSentCount(1);
    }

    private function enableApkAutofill(): void
    {
        config([
            'remit.channel' => 'local',
            'remit.local_sms_login' => false,
            'remit.sms.real_login_enabled' => true,
            'remit.sms.channel' => 'twilio',
            'remit.sms.apk_autofill_mobile' => self::APK_MOBILE,
            'remit.sms.twilio.base_url' => 'https://api.twilio.com',
            'remit.sms.twilio.account_sid' => 'AC'.str_repeat('a', 32),
            'remit.sms.twilio.api_key_sid' => 'SK'.str_repeat('a', 32),
            'remit.sms.twilio.api_key_secret' => 'local-test-secret',
            'remit.sms.twilio.from' => '+15005550006',
            'remit.sms.twilio.messaging_service_sid' => null,
            'remit.sms.twilio.templates.login' => '{code}',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api.twilio.com/*' => Http::response(['sid' => 'SM'.str_repeat('a', 32), 'status' => 'queued'], 201)]);
    }

    private function sendCode(): string
    {
        return $this->postJson('/api/app/auth/sms-code', ['mobile' => self::MOBILE])
            ->assertJsonPath('data.sent', true)
            ->json('data.test_code');
    }
}
