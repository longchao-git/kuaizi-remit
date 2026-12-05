<?php

namespace Tests\Feature;

use App\Model\Remittance\RemittanceOrder;
use App\Model\System\User;
use App\Repository\Remittance\RemittanceRuleRepository;
use App\Repository\Remittance\YabandRemitMemberRepository;
use App\Service\Remittance\RemittanceChannels;
use App\Service\Remittance\Yaband\Contract\YabandRemitSigner;
use App\Service\Remittance\Yaband\YabandRemitHmacSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LocalRemittanceChannelTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_member_can_use_full_local_app_testing_without_staff_or_external_apis(): void
    {
        $this->app->instance('env', 'local');
        config(['remit.channel' => 'local', 'remit.local_full_app_testing' => true,
            'remit.local_rate_ten_thousandths' => 80540, 'remit.local_sms_login' => true,
            'remit.sms.test_autofill' => true, 'broadcasting.default' => 'log']);
        Http::fake();
        $phone = '+34600000031';
        $code = $this->postJson('/app/auth/sms-code', ['mobile' => $phone])->assertOk()->json('data.test_code');
        $login = $this->postJson('/app/auth/sms-login', ['mobile' => $phone, 'code' => $code])
            ->assertOk()->assertJsonPath('data.member.simulation_mode', true);
        $token = $login->json('data.token');
        $this->withToken($token);

        $offer = $this->getJson('/app/coupons/home-offer')->assertOk()->json('data.offer.id');
        $this->postJson('/app/coupons/'.$offer.'/claim')->assertOk()->assertJsonPath('data.status', 'available');
        $coupon = $this->postJson('/app/coupons/claim', ['code' => 'TESTREMITWELCOME2026'])->assertOk()->json('data.id');
        $this->postJson('/app/coupons/claim', ['code' => 'TESTREMITWELCOME2026'])->assertJsonPath('data.id', $coupon);
        $this->assertDatabaseCount('remittance_coupons', 2);

        $this->postJson('/app/kyc/idv')->assertOk()->assertJsonPath('data.simulated', true)->assertJsonMissingPath('data.url');
        $this->postJson('/app/kyc/profile', [
            'first_name' => 'Fixture', 'last_name' => 'Test', 'nationality' => 'ES', 'id_type' => 'passport', 'id_number' => 'SYNTHETIC',
            'expiry_date' => now()->addYear()->toDateString(), 'birthday' => '1990-01-01', 'gender' => 'F',
            'address' => ['country' => 'ES', 'address_line1' => 'Fixture Street', 'city' => 'Test', 'post_code' => '00000'],
        ])->assertOk()->assertJsonPath('data.kyc_passed', true);
        $account = (string) Str::uuid();
        $recipientPath = '/app/remittance/simulated-recipients';
        $recipient = ['name' => '模拟朋友', 'relationship' => '12', 'payout_method' => 'wechat', 'account_hint' => '0042'];
        $this->getJson($recipientPath)->assertOk()->assertJsonCount(0, 'data');
        $this->putJson($recipientPath.'/'.$account, [...$recipient, 'account_hint' => '0123456789'])->assertUnprocessable();
        $created = $this->putJson($recipientPath.'/'.$account, $recipient)->assertOk()->assertJsonPath('data.relationship', '12')->json('data');
        $this->putJson($recipientPath.'/'.$account, $recipient)->assertOk()->assertJsonPath('data.revision', $created['revision']);
        $this->putJson($recipientPath.'/'.$account, [...$recipient, 'name' => '不能覆盖'])->assertConflict();
        $this->getJson('/app/remittance/payout-accounts?payout_method=bank')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/app/remittance/payout-accounts?payout_method=wechat')->assertOk()
            ->assertJsonPath('data.1.reference', $account)->assertJsonPath('data.1.revision', $created['revision'])
            ->assertJsonMissingPath('data.1.account_hint');
        $quote = $this->postJson('/app/remittance/quotes', [
            'principal_minor' => 10000, 'payment_method' => 'applePay', 'payout_method' => 'wechat', 'coupon_id' => (int) $coupon,
        ])->assertOk()->assertJsonPath('data.can_submit', true)->assertJsonPath('data.discount_minor', 60)->json('data.record_no');
        $orderInput = [
            'quote_reference' => $quote, 'payout_account' => $account, 'declaration' => ['source_of_funds' => '01', 'purpose' => '01'],
        ];
        $this->postJson('/app/remittance/orders', $orderInput)->assertServiceUnavailable();
        $orderInput['simulation_recipient_revision'] = $created['revision'];
        $reference = $this->postJson('/app/remittance/orders', $orderInput)->assertOk()->assertJsonPath('data.payment_url', null)->json('data.reference');
        $url = '/app/remittance/orders/'.$reference;
        $this->putJson($recipientPath.'/'.$account, [...$recipient, 'name' => '编辑后的朋友', 'revision' => $created['revision']])->assertOk();
        $this->postJson('/app/remittance/orders', $orderInput)->assertOk()->assertJsonPath('data.reference', $reference);
        $this->getJson($url)->assertOk()->assertJsonPath('data.can_simulate', true)
            ->assertJsonPath('data.simulation_recipient_label', '模拟朋友 · 朋友 · 0042');
        $task = $this->postJson($url.'/refresh', ['simulation_step' => 'materials'])
            ->assertOk()->assertJsonPath('data.outgoing_code', '06')->json('data.material_reference');
        $this->getJson('/app/notifications')->assertOk()->assertJsonFragment(['material_reference' => $task]);
        $this->postJson('/app/remittance/materials/'.$task, ['reply' => '模拟补件说明'])->assertOk();
        $this->postJson($url.'/refresh', ['simulation_step' => 'delivered'])->assertOk()->assertJsonPath('data.outgoing_code', '05');
        $this->postJson($url.'/refresh')->assertOk()->assertJsonPath('data.outgoing_code', '05');
        $this->getJson('/app/remittance/orders/summary')->assertOk()->assertJsonPath('data.remaining_limit_minor', 490000);
        $this->postJson($url.'/refresh', ['simulation_step' => 'refunding'])->assertOk()->assertJsonPath('data.refund_code', '02');
        $this->postJson($url.'/refresh', ['simulation_step' => 'refunded'])->assertOk()->assertJsonPath('data.refund_code', '04');

        $other = User::factory()->create();
        $this->app['auth']->forgetGuards();
        $this->withToken($other->createToken('member')->plainTextToken)
            ->postJson($url.'/refresh', ['simulation_step' => 'refunded'])->assertNotFound();
        $this->getJson($recipientPath)->assertOk()->assertJsonCount(0, 'data');
        $this->putJson($recipientPath.'/'.$account, $recipient)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($token);
        config(['remit.local_full_app_testing' => false]);
        $this->getJson($recipientPath)->assertForbidden();
        $this->postJson($url.'/refresh', ['simulation_step' => 'refunded'])->assertForbidden();
        $this->postJson('/app/coupons/claim', ['code' => 'TESTREMITWELCOME2026'])->assertConflict();
        config(['remit.local_full_app_testing' => true]);
        $this->postJson('/app/account/closure', ['confirm' => true])->assertOk()->assertJsonPath('data.simulated', true);
        $this->app['auth']->forgetGuards();
        $this->getJson('/app/auth/current')->assertUnauthorized();
        $this->assertDatabaseHas('users', ['id' => (int) $login->json('data.member.memberId'), 'member_closed_at' => null]);
        Http::assertNothingSent();
    }

    public function test_member_can_complete_simulated_kyc_checkout_and_refund_without_any_external_request(): void
    {
        config(['remit.channel' => 'local', 'remit.local_rate_ten_thousandths' => 80540,
            'yaband_remit.reference_rate_enabled' => true, 'broadcasting.default' => 'log']);
        Http::fake();
        app(RemittanceRuleRepository::class)->save('quote', [
            'base_fee_minor' => 100, 'first_order_free' => false,
            'payment' => ['card' => ['basis_points' => 80]],
            'eta' => ['bank' => ['threshold_minor' => 100_000, 'below' => '较快', 'at_or_above' => '标准']],
        ]);
        $member = User::factory()->create();
        $this->withToken($member->createToken('member')->plainTextToken);
        $this->postJson('/app/kyc/idv')->assertOk()->assertJsonPath('data.simulated', true)->assertJsonMissingPath('data.url');
        $this->getJson('/app/kyc/status')->assertJsonPath('data.can_submit_profile', true);
        $this->postJson('/api/app/kyc/profile', [
            'first_name' => 'Fixture', 'last_name' => 'Test', 'nationality' => 'ES', 'id_type' => 'passport', 'id_number' => 'SYNTHETIC',
            'expiry_date' => now()->addYear()->toDateString(), 'birthday' => '1990-01-01', 'gender' => 'F',
            'address' => ['country' => 'ES', 'address_line1' => 'Fixture Street', 'city' => 'Test', 'post_code' => '00000'],
        ])->assertOk()->assertJsonPath('data.kyc_passed', true);
        $account = $this->getJson('/app/remittance/payout-accounts?payout_method=bank')->assertOk()->json('data.0.reference');
        $quote = $this->postJson('/app/remittance/quotes', ['principal_minor' => 10000, 'payment_method' => 'card', 'payout_method' => 'bank'])
            ->assertOk()->assertJsonPath('data.simulated', true)->assertJsonPath('data.can_submit', true)->json('data.record_no');
        $payload = ['quote_reference' => $quote, 'payout_account' => $account, 'declaration' => ['source_of_funds' => '01', 'purpose' => '01']];
        $this->postJson('/app/remittance/orders', [...$payload, 'payout_account' => (string) Str::uuid()])->assertServiceUnavailable();
        $this->assertDatabaseCount('remittance_orders', 0);
        $order = $this->postJson('/app/remittance/orders', $payload)->assertOk()->assertJsonPath('data.payment_url', null)->json('data.reference');
        $this->postJson('/app/remittance/orders', $payload)->assertOk()->assertJsonPath('data.reference', $order);
        $this->assertDatabaseHas('remittance_orders', ['reference' => $order, 'channel_scope' => 'local', 'provider_trade_id' => 'sim-'.$order]);

        $path = '/app/remittance/orders/'.$order.'/refresh';
        config(['remit.local_scenario' => 'delivered']);
        $this->postJson($path)->assertOk()->assertJsonPath('data.simulated', true)->assertJsonPath('data.outgoing_code', '05');
        config(['remit.local_scenario' => 'refunded']);
        $this->postJson($path)->assertOk()->assertJsonPath('data.refund_code', '04');
        config(['remit.channel' => 'yaband', 'remit.local_scenario' => 'pending']);
        $this->postJson('/app/remittance/orders', $payload)->assertConflict();
        $this->postJson($path)->assertConflict();
        $this->assertDatabaseCount('remittance_orders', 1);
        $this->assertDatabaseHas('remittance_orders', ['reference' => $order, 'refund_code' => '04']);
        Http::assertNothingSent();
    }

    public function test_changed_yaband_merchant_and_local_mode_cannot_reuse_real_identity_or_order(): void
    {
        Http::fake();
        config(['yaband_remit.base_url' => 'https://sandbox.example.test', 'yaband_remit.mid' => 'original', 'yaband_remit.password' => 'fixture-password']);
        $this->app->instance(YabandRemitSigner::class, new YabandRemitHmacSigner('fixture-secret'));
        $scope = app(RemittanceChannels::class)->yabandScope();
        $member = User::factory()->create();
        $links = app(YabandRemitMemberRepository::class);
        $links->saveState($links->getOrCreate($member->id, $scope), 'original-uid', null);
        $order = RemittanceOrder::query()->forceCreate([
            'reference' => (string) Str::uuid(), 'member_id' => $member->id, 'channel_scope' => $scope,
            'provider_trade_id' => 'original-trade', 'principal_minor' => 10000, 'white_label' => true,
            'income_code' => '03', 'outgoing_code' => '01', 'refund_code' => '00',
        ]);
        $this->withToken($member->createToken('member')->plainTextToken);
        config(['yaband_remit.mid' => 'changed']);
        $this->postJson('/app/remittance/orders/'.$order->reference.'/refresh')->assertServiceUnavailable();
        config(['remit.channel' => 'local']);
        $this->postJson('/app/kyc/idv')->assertConflict();
        $this->postJson('/app/remittance/orders/'.$order->reference.'/refresh')->assertServiceUnavailable();
        $this->app->instance('env', 'production');
        $this->postJson('/app/remittance/quotes', ['principal_minor' => 10000, 'payment_method' => 'card', 'payout_method' => 'bank'])
            ->assertServiceUnavailable();
        Http::assertNothingSent();
    }
}
