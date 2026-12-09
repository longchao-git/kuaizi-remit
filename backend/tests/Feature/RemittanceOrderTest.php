<?php

namespace Tests\Feature;

use App\Model\Remittance\YabandMaterialRequest;
use App\Model\System\User;
use App\Permission\RemittancePermission;
use App\Repository\Remittance\RemittanceCouponRepository;
use App\Repository\Remittance\YabandRemitMemberRepository;
use App\Service\Notification\MemberNotificationService;
use App\Service\Remittance\RemittanceChannels;
use App\Service\Remittance\Yaband\Contract\YabandRemitCallbackVerifier;
use App\Service\Remittance\Yaband\Contract\YabandRemitSigner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RemittanceOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_owner_can_view_and_download_receipt_for_current_verified_payout(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $order = $this->seedOrder($member, [
            'income_code' => '00', 'outgoing_code' => '05', 'provider_checked_at' => now(),
            'quote_snapshot' => json_encode([
                'payment_method' => 'sepa', 'payout_method' => 'bank', 'base_fee_minor' => 500,
                'discount_minor' => 150, 'channel_fee_minor' => 90, 'total_payable_minor' => 10440,
                'rate_ten_thousandths' => 79200, 'payout_minor' => 79200, 'account' => 'private-account',
            ], JSON_THROW_ON_ERROR),
            'provider_rates' => json_encode(['payee_exchange_rate' => '7.9100', 'buy_exchange_rate' => '8.0000'], JSON_THROW_ON_ERROR),
        ]);
        $path = '/app/remittance/orders/'.$order;
        $this->getJson($path.'/receipt')->assertUnauthorized();
        $this->getJson($path.'/receipt.pdf')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($other->createToken('member')->plainTextToken);
        $this->getJson($path.'/receipt')->assertNotFound();
        $this->getJson($path.'/receipt.pdf')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->withToken($member->createToken('member')->plainTextToken);
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_view_receipt', true);
        $view = $this->getJson($path.'/receipt')->assertOk()
            ->assertJsonPath('data.reference', $order)->assertJsonPath('data.title', '筷子闪汇汇款凭证')
            ->assertJsonPath('data.status', '已下发')->assertJsonPath('data.fields.汇款金额', 'EUR 100.00')
            ->assertJsonPath('data.fields.合计应付', 'EUR 104.40')->assertJsonPath('data.fields.使用汇率', '1 EUR = 7.9100 CNY')
            ->assertJsonMissingPath('data.fields.实际到账时间')->assertDontSee('private-account')->assertDontSee('8.0000');
        $this->assertStringContainsString('no-store', $view->headers->get('Cache-Control'));
        $pdf = $this->get($path.'/receipt.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('kuaizi-remit-'.$order.'.pdf');
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        DB::table('remittance_orders')->where('reference', $order)->update(['refund_code' => '04']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_view_receipt', false);
        $this->getJson($path.'/receipt')->assertConflict();
        $this->getJson($path.'/receipt.pdf')->assertConflict();
    }

    public function test_receipt_rejects_unverified_pending_and_simulated_orders(): void
    {
        $member = User::factory()->create();
        $this->withToken($member->createToken('member')->plainTextToken);
        $cases = [
            ['income_code' => '00', 'outgoing_code' => '05'],
            ['income_code' => '02', 'outgoing_code' => '01', 'provider_checked_at' => now()],
            ['income_code' => '00', 'outgoing_code' => '05', 'provider_checked_at' => now(), 'channel_scope' => RemittanceChannels::LOCAL],
        ];
        foreach ($cases as $attributes) {
            $reference = $this->seedOrder($member, $attributes);
            $path = '/app/remittance/orders/'.$reference;
            $this->getJson($path)->assertOk()->assertJsonPath('data.can_view_receipt', false);
            $this->getJson($path.'/receipt')->assertConflict();
            $this->getJson($path.'/receipt.pdf')->assertConflict();
        }
    }

    public function test_account_download_only_contains_owned_order_records_and_safe_profile_fields(): void
    {
        $member = User::factory()->create(['name' => '测试会员']);
        $other = User::factory()->create();
        $order = $this->seedOrder($member, ['quote_snapshot' => json_encode([
            'payment_method' => 'ideal', 'payout_method' => 'bank', 'internal_value' => 'private',
        ])]);
        $this->seedOrder($other);
        $this->seedOrder($member, ['channel_scope' => RemittanceChannels::TEST_SMS]);
        $this->getJson('/app/account/data-export')->assertUnauthorized();
        $this->app['auth']->forgetGuards();

        $download = $this->withToken($member->createToken('member')->plainTextToken)->getJson('/app/account/data-export');
        $download->assertOk()->assertDownload('kuaizi-remit-personal-data.json');
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $export = json_decode($download->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('测试会员', $export['account']['name']);
        $this->assertSame(['name', 'masked_phone', 'created_at'], array_keys($export['account']));
        $this->assertSame([$order], array_column($export['orders'], 'reference'));
        $this->assertSame('ideal', $export['orders'][0]['payment_method']);
        $this->assertArrayNotHasKey('internal_value', $export['orders'][0]);
        $this->assertArrayNotHasKey('provider_trade_id', $export['orders'][0]);

        config(['remit.require_device_signatures' => true]);
        $this->getJson('/api/app/account/data-export')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $staff = User::factory()->create(['is_platform_staff' => true]);
        $this->withToken($staff->createToken('platform')->plainTextToken)->getJson('/app/account/data-export')->assertForbidden();
    }

    public function test_members_only_see_their_own_orders_and_staff_permissions_split_read_and_sync(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $order = $this->seedOrder($alice);
        $otherOrder = $this->seedOrder($bob);
        $this->withToken($alice->createToken('member')->plainTextToken)
            ->getJson('/api/app/remittance/orders')->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.reference', $order);
        $this->getJson('/api/app/remittance/orders/'.$order)->assertOk()
            ->assertJsonMissingPath('data.trade_id')->assertJsonMissingPath('data.member_id');
        $this->getJson('/api/app/remittance/orders/'.$otherOrder)->assertNotFound();
        $this->getJson('/api/admin/remittance/orders')->assertForbidden();

        $readOnly = User::factory()->create(['is_platform_staff' => true, 'platform_role' => 'read_only']);
        $this->app['auth']->forgetGuards();
        $this->withToken($readOnly->createToken('platform', [RemittancePermission::VIEW_ORDERS])->plainTextToken)
            ->getJson('/api/admin/remittance/orders?member_id='.$bob->id)->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.reference', $otherOrder);
        $this->postJson('/api/admin/remittance/orders/'.$order.'/refresh')->assertForbidden();
        $this->getJson('/api/admin/remittance/orders?payment_method=ideal')->assertOk()
            ->assertJsonPath('data.total', 0);
    }

    public function test_member_order_status_is_scoped_and_applied_before_pagination(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $completed = $this->seedOrder($member, ['income_code' => '00', 'outgoing_code' => '05']);
        $refunded = $this->seedOrder($member, ['income_code' => '00', 'outgoing_code' => '05', 'refund_code' => '04']);
        $refundFailed = $this->seedOrder($member, ['income_code' => '00', 'outgoing_code' => '05', 'refund_code' => '05']);
        $this->seedOrder($other, ['income_code' => '00', 'outgoing_code' => '05']);
        $this->seedOrder($member, ['income_code' => '00', 'outgoing_code' => '02']);
        for ($index = 0; $index < 20; $index++) {
            $this->seedOrder($member);
        }

        $this->withToken($member->createToken('member')->plainTextToken);
        $this->getJson('/app/remittance/orders')->assertOk()->assertJsonPath('data.total', 24)->assertJsonMissingPath('data.status_filter');
        $this->getJson('/app/remittance/orders?status=completed')->assertOk()->assertJsonPath('data.status_filter', 'completed')
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.reference', $completed);
        $this->getJson('/app/remittance/orders?status=processing&page=2')->assertOk()->assertJsonPath('data.total', 21)
            ->assertJsonPath('data.page', 2)->assertJsonCount(1, 'data.list');
        $this->getJson('/app/remittance/orders?status=refund')->assertOk()->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.list.0.reference', $refundFailed)->assertJsonPath('data.list.1.reference', $refunded);
        $this->getJson('/app/remittance/orders?status=all')->assertUnprocessable();
    }

    public function test_order_detail_links_only_the_members_pending_material_for_the_same_order_and_channel(): void
    {
        Http::preventStrayRequests();
        $member = User::factory()->create();
        $other = User::factory()->create();
        $order = $this->seedOrder($member, [
            'channel_scope' => 'local',
            'quote_snapshot' => json_encode(['payment_method' => 'sepa', 'payout_method' => 'bank'], JSON_THROW_ON_ERROR),
        ]);
        $otherOrder = $this->seedOrder($other);
        $newMaterial = static fn (array $overrides = []): YabandMaterialRequest => YabandMaterialRequest::query()->create([
            'reference' => (string) Str::uuid(), 'question_id' => (string) Str::uuid(),
            'member_id' => $member->id, 'order_reference' => $order, 'channel_scope' => 'local',
            'instruction' => '请上传资金来源证明', 'deadline_at' => now()->addDay(), ...$overrides,
        ]);
        $later = $newMaterial(['deadline_at' => now()->addDays(2)]);
        $pending = $newMaterial();
        $newMaterial(['deadline_at' => now()->addHour(), 'status' => '6002']);
        $newMaterial(['deadline_at' => now()]);
        $newMaterial(['deadline_at' => now()->addHour(), 'order_reference' => null]);
        $newMaterial(['deadline_at' => now()->addHour(), 'order_reference' => $otherOrder]);
        $foreign = $newMaterial(['deadline_at' => now()->addHour(), 'member_id' => $other->id]);
        $newMaterial(['deadline_at' => now()->addHour(), 'channel_scope' => 'yaband:foreign']);

        $this->withToken($member->createToken('member')->plainTextToken);
        $this->getJson('/app/remittance/orders')->assertOk()
            ->assertJsonPath('data.list.0.payout_method', 'bank')->assertJsonMissingPath('data.list.0.material_reference');
        $path = '/app/remittance/orders/'.$order;
        $this->getJson($path)->assertOk()->assertJsonPath('data.payment_method', 'sepa')
            ->assertJsonPath('data.payout_method', 'bank')->assertJsonPath('data.material_reference', $pending->reference);
        $this->getJson('/app/remittance/materials/'.$pending->reference)->assertOk()->assertJsonPath('data.order_reference', $order);
        $this->getJson('/app/remittance/materials/'.$foreign->reference)->assertNotFound();
        $this->getJson('/app/remittance/orders/'.$otherOrder)->assertNotFound();

        $pending->forceFill(['status' => '6002'])->saveOrFail();
        $this->getJson($path)->assertOk()->assertJsonPath('data.material_reference', $later->reference);
        $later->forceFill(['status' => '6002'])->saveOrFail();
        $this->getJson($path)->assertOk()->assertJsonPath('data.material_reference', null);
        Http::assertNothingSent();
    }

    public function test_member_summary_counts_only_completed_real_orders_created_in_the_local_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC'));
        Http::preventStrayRequests();
        $member = User::factory()->create();
        $other = User::factory()->create();
        $completed = ['income_code' => '00', 'outgoing_code' => '05', 'principal_minor' => 32000];

        $this->seedOrder($member, [...$completed, 'created_at' => '2026-11-30 23:00:00']);
        $this->seedOrder($member, [...$completed, 'created_at' => '2026-11-30 22:59:59']);
        $this->seedOrder($member, [...$completed, 'created_at' => '2026-12-31 23:00:00']);
        $this->seedOrder($member, [...$completed, 'refund_code' => '04']);
        $this->seedOrder($member, [...$completed, 'channel_scope' => 'local']);
        $this->seedOrder($member);
        $this->seedOrder($other, $completed);

        $this->getJson('/app/remittance/orders/summary')->assertUnauthorized();
        $this->withToken($member->createToken('member')->plainTextToken)->getJson('/app/remittance/orders/summary')
            ->assertOk()->assertJsonPath('data.monthly_sent_principal_minor', 32000)
            ->assertJsonPath('data.remaining_limit_minor', null);
        Http::assertNothingSent();
    }

    public function test_staff_can_refresh_existing_trade_and_mismatched_or_unsigned_result_does_not_change_it(): void
    {
        $member = User::factory()->create();
        $operator = User::factory()->create(['is_platform_staff' => true, 'platform_role' => 'operations']);
        $reference = $this->seedOrder($member);
        $unpaid = $this->seedOrder($member);
        $coupon = app(RemittanceCouponRepository::class)->issue((string) Str::uuid(), [
            'member_id' => $member->id, 'issue_fingerprint' => 'discount', 'title' => '折扣券',
            'discount_bps' => 3000, 'expires_at' => now()->addDay(),
        ]);
        $coupon->forceFill(['order_reference' => $unpaid])->saveOrFail();
        $trade = 'trade-'.$reference;
        $path = '/api/admin/remittance/orders/'.$reference.'/refresh';
        $this->withToken($operator->createToken('platform', [RemittancePermission::SYNC_ORDERS])->plainTextToken);
        Http::preventStrayRequests();
        $this->postJson($path)->assertServiceUnavailable();
        Http::assertNothingSent();

        config(['yaband_remit.base_url' => 'https://sandbox.example.test', 'yaband_remit.mid' => '900001', 'yaband_remit.password' => 'test-password']);
        $this->app->instance(YabandRemitSigner::class, new class implements YabandRemitSigner
        {
            public function sign(string $path, array $payload): string
            {
                return 'test-signature';
            }
        });
        $state = [
            'order_id' => $reference, 'trade_id' => $trade,
            'income_status_code' => '00', 'outgoing_status_code' => '06', 'refund_status_code' => '04',
        ];
        Http::fake([
            'https://sandbox.example.test/api/auth/login' => Http::response($this->providerReply([
                'token' => 'test-token', 'expires_in' => 3600, 'expires_at' => now()->addHour()->timestamp, 'token_type' => 'Bearer',
            ])),
            'https://sandbox.example.test/api/transaction/query' => Http::sequence()
                ->push($this->providerReply(['transaction_info' => [...$state, 'trade_id' => 'wrong']]))
                ->push($this->providerReply(['transaction_info' => $state]))
                ->push($this->providerReply(['transaction_info' => $state]))
                ->push($this->providerReply(['transaction_info' => [
                    'order_id' => $unpaid, 'trade_id' => 'trade-'.$unpaid,
                    'income_status_code' => '07', 'outgoing_status_code' => '01', 'refund_status_code' => '00',
                ]])),
        ]);
        $this->postJson($path)->assertStatus(502);
        $this->assertDatabaseHas('remittance_orders', ['reference' => $reference, 'income_code' => '03', 'provider_checked_at' => null]);
        $this->postJson($path)->assertOk()->assertJsonPath('data.status_label', '已退款');
        $this->assertDatabaseHas('remittance_orders', ['reference' => $reference, 'income_code' => '00', 'outgoing_code' => '06', 'refund_code' => '04']);
        $this->app->instance(YabandRemitCallbackVerifier::class, new class implements YabandRemitCallbackVerifier
        {
            public function verifies(string $event, string $body, array $payload): bool
            {
                return $event === 'transaction' && $payload['sign'] === 'verified-fixture';
            }
        });
        $notice = [
            'type' => 'transaction', 'mid' => '900001', 'trade_id' => $trade, 'order_id' => $reference,
            'refund_status_code' => '00',
        ];
        $callback = '/api/callbacks/yaband/remit/transaction';
        $this->postJson($callback, ['sign' => 'verified-fixture', 'data' => [...$notice, 'trade_id' => 'wrong']])->assertNotFound();
        $this->postJson($callback, ['sign' => 'verified-fixture', 'data' => $notice])->assertOk()->assertContent('ok');
        $this->assertDatabaseHas('remittance_orders', ['reference' => $reference, 'refund_code' => '04']);
        $this->assertDatabaseCount('member_notifications', 1);
        $this->assertDatabaseHas('member_notifications', [
            'member_id' => $member->id, 'title' => '汇款订单已退款', 'order_reference' => $reference,
        ]);
        $this->postJson('/api/admin/remittance/orders/'.$unpaid.'/refresh')->assertOk();
        $this->assertDatabaseHas('remittance_coupons', ['id' => $coupon->id, 'order_reference' => null, 'redeemed_at' => null]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://sandbox.example.test/api/transaction/query'
            && $request['data']['trade_id'] === $trade && $request->hasHeader('Authorization', 'Bearer test-token'));
    }

    public function test_query_rejects_foreign_or_invalid_nested_merchant_without_changing_orders_or_notices(): void
    {
        config(['broadcasting.default' => 'log']);
        config(['yaband_remit.base_url' => 'https://sandbox.example.test', 'yaband_remit.mid' => '900001', 'yaband_remit.password' => 'test-password']);
        $this->app->instance(YabandRemitSigner::class, new class implements YabandRemitSigner
        {
            public function sign(string $path, array $payload): string
            {
                return 'test-signature';
            }
        });
        Http::preventStrayRequests();
        $member = User::factory()->create();
        $operator = User::factory()->create(['is_platform_staff' => true, 'platform_role' => 'operations']);
        $this->withToken($operator->createToken('platform', [RemittancePermission::SYNC_ORDERS])->plainTextToken);

        foreach ([false, true] as $whiteLabel) {
            $reference = $this->seedOrder($member);
            DB::table('remittance_orders')->where('reference', $reference)->update(['white_label' => $whiteLabel]);
            $path = '/api/admin/remittance/orders/'.$reference.'/refresh';
            $state = [
                'order_id' => $reference, 'trade_id' => 'trade-'.$reference,
                'income_status_code' => '00', 'outgoing_status_code' => '05', 'refund_status_code' => '00',
                'buy_exchange_rate' => '7.966299', 'payee' => ['currency' => 'CNY', 'exchange_rate' => '7.2351', 'account' => 'private-account'],
            ];
            $replies = Http::sequence();
            foreach (['900002', 900002, null, ['900001'], 900001, '900001'] as $mid) {
                $replies->push($this->providerReply([
                    'mid' => '900001', 'transaction_info' => [...$state, 'mid' => $mid],
                ]));
            }
            $queryPath = $whiteLabel ? '/api/whitelable/transaction/query' : '/api/transaction/query';
            Http::fake([
                'https://sandbox.example.test/api/auth/login' => Http::response($this->providerReply([
                    'token' => 'test-token', 'expires_in' => 3600, 'expires_at' => now()->addHour()->timestamp, 'token_type' => 'Bearer',
                ])),
                'https://sandbox.example.test'.$queryPath => $replies,
            ]);
            $notices = $whiteLabel ? 1 : 0;
            for ($attempt = 0; $attempt < 4; $attempt++) {
                $this->postJson($path)->assertServiceUnavailable();
                $this->assertDatabaseHas('remittance_orders', [
                    'reference' => $reference, 'income_code' => '03', 'outgoing_code' => '01', 'provider_checked_at' => null,
                ]);
                $this->assertDatabaseCount('member_notifications', $notices);
            }
            $accepted = $this->postJson($path)->assertOk()->assertJsonPath('data.status_label', '已下发');
            if ($whiteLabel) {
                $accepted->assertJsonPath('data.provider_rates.buy_exchange_rate', '7.966299')
                    ->assertJsonPath('data.provider_rates.payee_exchange_rate', '7.2351')->assertDontSee('private-account');
            } else {
                $accepted->assertJsonMissingPath('data.provider_rates');
            }
            $this->assertDatabaseHas('remittance_orders', [
                'reference' => $reference, 'income_code' => '00', 'outgoing_code' => '05',
            ]);
            $this->assertDatabaseCount('member_notifications', $notices + 1);
            $this->postJson($path)->assertOk();
            $this->assertDatabaseCount('member_notifications', $notices + 1);
        }
    }

    public function test_query_uid_must_match_the_bound_member_before_updating_orders_coupons_or_notices(): void
    {
        config(['broadcasting.default' => 'log']);
        config(['yaband_remit.base_url' => 'https://sandbox.example.test', 'yaband_remit.mid' => '900001', 'yaband_remit.password' => 'test-password']);
        $this->app->instance(YabandRemitSigner::class, new class implements YabandRemitSigner
        {
            public function sign(string $path, array $payload): string
            {
                return 'test-signature';
            }
        });
        Http::preventStrayRequests();
        $member = User::factory()->create();
        $operator = User::factory()->create(['is_platform_staff' => true, 'platform_role' => 'operations']);
        $links = app(YabandRemitMemberRepository::class);
        $link = $links->getOrCreate($member->id);
        $this->withToken($operator->createToken('platform', [RemittancePermission::SYNC_ORDERS])->plainTextToken);

        foreach ([false, true] as $whiteLabel) {
            $links->saveState($link, null, null);
            // 两个模式使用独立时间窗口，保留真实接口限流中间件。
            $this->travel(1)->minutes();
            $reference = $this->seedOrder($member);
            DB::table('remittance_orders')->where('reference', $reference)->update(['white_label' => $whiteLabel]);
            $coupon = app(RemittanceCouponRepository::class)->issue((string) Str::uuid(), [
                'member_id' => $member->id, 'issue_fingerprint' => 'member-check-'.$reference, 'title' => '折扣券',
                'discount_bps' => 3000, 'expires_at' => now()->addDay(),
            ]);
            $coupon->forceFill(['order_reference' => $reference])->saveOrFail();
            $state = [
                'mid' => '900001', 'order_id' => $reference, 'trade_id' => 'trade-'.$reference,
                'income_status_code' => '00', 'outgoing_status_code' => '05', 'refund_status_code' => '00',
            ];
            $replies = Http::sequence();
            foreach (['101', '102', 102, null, '', ['101'], true, '101', 101] as $uid) {
                $replies->push($this->providerReply(['transaction_info' => [...$state, 'uid' => $uid]]));
            }
            $queryPath = $whiteLabel ? '/api/whitelable/transaction/query' : '/api/transaction/query';
            Http::fake([
                'https://sandbox.example.test/api/auth/login' => Http::response($this->providerReply([
                    'token' => 'test-token', 'expires_in' => 3600, 'expires_at' => now()->addHour()->timestamp, 'token_type' => 'Bearer',
                ])),
                'https://sandbox.example.test'.$queryPath => $replies,
            ]);
            $path = '/api/admin/remittance/orders/'.$reference.'/refresh';
            $this->postJson($path)->assertStatus(502);
            $this->assertDatabaseHas('remittance_orders', ['reference' => $reference, 'income_code' => '03', 'provider_checked_at' => null]);
            $this->assertDatabaseCount('member_notifications', $whiteLabel ? 1 : 0);
            $links->saveState($link, '101', null);

            for ($attempt = 0; $attempt < 6; $attempt++) {
                $this->postJson($path)->assertStatus(502);
                $this->assertDatabaseHas('remittance_orders', [
                    'reference' => $reference, 'income_code' => '03', 'outgoing_code' => '01', 'provider_checked_at' => null,
                ]);
                $this->assertDatabaseHas('remittance_coupons', ['id' => $coupon->id, 'order_reference' => $reference, 'redeemed_at' => null]);
                $this->assertDatabaseCount('member_notifications', $whiteLabel ? 1 : 0);
            }
            $this->postJson($path)->assertOk()->assertJsonPath('data.status_label', '已下发');
            $this->assertDatabaseMissing('remittance_coupons', ['id' => $coupon->id, 'redeemed_at' => null]);
            $this->postJson($path)->assertOk();
            $this->assertDatabaseCount('member_notifications', $whiteLabel ? 2 : 1);
        }
    }

    public function test_order_notice_links_only_owned_orders_and_preserves_idempotency_and_read_state(): void
    {
        config(['broadcasting.default' => 'log']);
        $member = User::factory()->create();
        $other = User::factory()->create();
        $reference = $this->seedOrder($member);
        $otherOrder = $this->seedOrder($other);
        $otherOwnOrder = $this->seedOrder($member);
        $notices = app(MemberNotificationService::class);
        $input = ['request_id' => (string) Str::uuid(), 'title' => '汇款已下发', 'body' => '正文不含订单号', 'order_reference' => $reference];
        $notification = $notices->send($member->id, null, $input, broadcast: false)->getData();
        $this->assertSame($notification['id'], $notices->send($member->id, null, $input, broadcast: false)->getData()['id']);
        $this->assertSame(409, $notices->send($member->id, null, [...$input, 'order_reference' => $otherOwnOrder], broadcast: false)->getCode());
        $this->assertSame(404, $notices->send($member->id, null, [...$input, 'order_reference' => $otherOrder], broadcast: false)->getCode());
        $this->assertDatabaseCount('member_notifications', 1);

        $noticePath = '/api/app/notifications/'.$notification['id'];
        $orderPath = '/api/app/remittance/orders/'.$reference;
        $this->withToken($other->createToken('member')->plainTextToken);
        $this->getJson($noticePath)->assertNotFound();
        $this->getJson($orderPath)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($member->createToken('member')->plainTextToken);
        $this->getJson('/api/app/notifications')->assertOk()->assertJsonPath('data.list.0.order_reference', $reference);
        $this->getJson($noticePath)->assertOk()->assertJsonPath('data.order_reference', $reference);
        $this->postJson($noticePath.'/read')->assertOk()->assertJsonPath('data.unread_count', 0);
        $this->getJson($orderPath)->assertOk()->assertJsonPath('data.reference', $reference);
        $this->assertDatabaseMissing('member_notifications', ['id' => $notification['id'], 'read_at' => null]);
    }

    private function seedOrder(User $member, array $attributes = []): string
    {
        $reference = (string) Str::uuid();
        DB::table('remittance_orders')->insert([
            'reference' => $reference, 'provider_trade_id' => 'trade-'.$reference, 'member_id' => $member->id,
            'white_label' => false, 'principal_minor' => 10000, 'income_code' => '03',
            'outgoing_code' => '01', 'refund_code' => '00', 'created_at' => now(), 'updated_at' => now(),
            ...$attributes,
        ]);

        return $reference;
    }

    private function providerReply(array $data): array
    {
        return ['status' => true, 'code' => 200, 'data' => $data];
    }
}
