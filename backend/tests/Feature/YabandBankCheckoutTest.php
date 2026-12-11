<?php

namespace Tests\Feature;

use App\Model\Remittance\MemberPayoutAccountDraft;
use App\Model\Remittance\RemittanceOrder;
use App\Model\System\User;
use App\Repository\Remittance\RemittanceCouponRepository;
use App\Repository\Remittance\RemittanceRuleRepository;
use App\Repository\Remittance\YabandRemitMemberRepository;
use App\Service\Remittance\RemittanceChannels;
use App\Service\Remittance\Yaband\Contract\YabandRemitSigner;
use App\Service\Remittance\Yaband\YabandBankCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class YabandBankCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const QUOTE = ['principal_minor' => 10000, 'payment_method' => 'ideal', 'payout_method' => 'bank'];

    private const RECIPIENT = ['first_name' => 'Test', 'last_name' => 'Member', 'account' => '0000000000000000000', 'phone' => '10000000000', 'platform' => 'web'];

    private const CARD = [
        'card_holder' => 'Test Cardholder', 'card_number' => '4111111111111111',
        'expiration_month' => '12', 'expiration_year' => '2033', 'cvc' => '792',
    ];

    private int $paymentCount = 0;

    private ?array $payment = null;

    private array $paymentResponseOverrides = [];

    private array $queryResponseOverrides = [];

    private int $queryCount = 0;

    private int|string|null $rejection = null;

    private int $rejectionStatus = 200;

    private string $remitStatus = '4001';

    private ?array $kycUser = null;

    private int $couponId;

    private int $memberId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config([
            'broadcasting.default' => 'log',
            'remit.channel' => 'yaband',
            'yaband_remit.environment' => 'sandbox',
            'yaband_remit.mid' => '700001',
            'yaband_remit.base_url' => 'https://remittestv2.yabandpay.com',
            'yaband_remit.password' => 'fixture-password',
            'yaband_remit.sandbox_bank_checkout_enabled' => true,
            'yaband_remit.sandbox_ideal_fee_basis_points' => 80,
            'yaband_remit.payment_notify_url' => 'https://merchant.example.test/api/callbacks/yaband/remit/transaction',
            'yaband_remit.payment_redirect_url' => 'https://merchant.example.test/orders',
        ]);
        $member = User::factory()->create();
        $this->memberId = $member->id;
        $members = app(YabandRemitMemberRepository::class);
        $link = $members->getOrCreate($member->id, app(RemittanceChannels::class)->yabandScope());
        $members->saveState($link, '101', ['kyc_passed' => true, 'remittance_enabled' => true]);
        $this->couponId = app(RemittanceCouponRepository::class)->issue((string) Str::uuid(), [
            'member_id' => $member->id, 'issue_fingerprint' => 'bank-checkout', 'title' => '测试券',
            'discount_bps' => 3000, 'expires_at' => now()->addDay(),
        ])->id;
        app(RemittanceRuleRepository::class)->save('quote', [
            'base_fee_minor' => 500, 'first_order_free' => false, 'spread_basis_points' => 100,
            'payment' => ['sepa' => ['basis_points' => 0], 'card' => ['basis_points' => 80], 'applePay' => ['basis_points' => 90]],
            'eta' => ['bank' => ['threshold_minor' => 100000, 'below' => '较快', 'at_or_above' => '标准'], 'wechat' => ['threshold_minor' => 100000, 'below' => '较快', 'at_or_above' => '标准']],
        ]);
        $this->withToken($member->createToken('member')->plainTextToken);
        $this->app->instance(YabandRemitSigner::class, new class implements YabandRemitSigner
        {
            public function sign(string $path, array $payload): string
            {
                return 'fixture-signature';
            }
        });
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $data = match (parse_url($request->url(), PHP_URL_PATH)) {
                '/api/auth/login' => ['token' => 'fixture-token', 'expires_in' => 3600, 'expires_at' => now()->addHour()->timestamp, 'token_type' => 'Bearer'],
                '/api/whitelable/transaction/queryExchangeRate' => ['source_currency' => 'EUR', 'target_currency' => 'CNY', 'exchange_rate' => '8.0000'],
                '/api/kyc/query' => ['uid' => '101', 'user_status_code' => '1001', 'remit_status_code' => $this->remitStatus, 'kyc_status_code' => '5004',
                    ...($this->kycUser === null ? [] : ['user' => json_encode($this->kycUser, JSON_THROW_ON_ERROR)])],
                '/api/whitelable/transaction/payment' => $this->simulatePayment($request),
                '/api/whitelable/transaction/query' => $this->simulateQuery($request),
            };
            if (is_int($data) || is_string($data)) {
                return Http::response(['status' => false, 'code' => $data, 'message' => 'provider detail with private data'], $this->rejectionStatus);
            }

            return Http::response(['status' => true, 'code' => 200, 'data' => $data]);
        });
    }

    public function test_sepa_uses_verified_kyc_iban_and_keeps_encrypted_instructions_only_for_payable_owned_order(): void
    {
        $this->configureProduction();
        config([
            'yaband_remit.sepa_checkout_enabled' => true,
            'yaband_remit.sepa_payment_timeout_minutes' => '60',
        ]);
        $iban = 'DE89370400440532013000';
        $this->kycUser = ['uid' => 101, 'bank_account' => 'de89 3704 0044 0532 0130 00', 'first_name' => 'Fixture', 'last_name' => 'Member'];
        $this->paymentResponseOverrides = ['url' => null];
        $quote = $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'sepa'])
            ->assertOk()->assertJsonPath('data.bank_recipient_at_checkout', true)
            ->assertJsonPath('data.total_payable_minor', 10500)->json('data.record_no');
        $checkout = $this->checkout($quote);
        $checkout['bank_recipient']['relationship'] = '03';
        $reference = $this->postJson('/app/remittance/orders', $checkout)->assertOk()
            ->assertJsonPath('data.payment_url', null)->assertJsonMissingPath('data.sepa_transfer')->json('data.reference');
        $this->assertSame('Bank Transfer', $this->payment['sub_pay_method']);
        $this->assertSame('60', $this->payment['timeout']);
        $this->assertSame('100.00', $this->payment['amount']);
        $this->assertStringNotContainsString($iban, json_encode($this->payment, JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('cardinfo', $this->payment);
        $this->assertArrayNotHasKey('sepa_account', app(YabandRemitMemberRepository::class)->findFor($this->memberId)->statuses);
        $this->assertStringNotContainsString($iban, RemittanceOrder::query()->sole()->getRawOriginal('sepa_transfer'));
        $this->assertSame($reference, MemberPayoutAccountDraft::query()->sole()->confirmed_order_reference);
        $this->assertStringNotContainsString($iban, MemberPayoutAccountDraft::query()->sole()->getRawOriginal('details'));

        $path = '/app/remittance/orders/'.$reference;
        $transfer = ['beneficiary' => 'Fixture Member', 'iban' => $iban, 'amount_minor' => 10500];
        $this->getJson($path)->assertOk()->assertJsonPath('data.sepa_transfer', $transfer)
            ->assertJsonPath('data.status_label', '待确认付款');
        $this->getJson('/app/remittance/orders')->assertOk()->assertJsonMissingPath('data.list.0.sepa_transfer');
        $this->getJson('/app/kyc/status')->assertOk()->assertJsonMissingPath('data.sepa_account');
        $this->postJson('/app/remittance/orders', $checkout)->assertOk()->assertJsonPath('data.reference', $reference);
        $this->assertSame(1, $this->paymentCount);

        $this->travel(6)->minutes();
        $this->getJson($path)->assertOk()->assertJsonPath('data.sepa_transfer', $transfer);
        $other = User::factory()->create();
        $token = $other->createToken('member')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->getJson($path, ['Authorization' => 'Bearer '.$token])->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->travel(59)->minutes();
        $this->getJson($path)->assertOk()->assertJsonMissingPath('data.sepa_transfer');
    }

    public function test_sepa_transfer_is_available_after_a_later_query_confirms_payment_is_pending(): void
    {
        config([
            'yaband_remit.sepa_checkout_enabled' => true,
            'yaband_remit.sepa_payment_timeout_minutes' => 60,
        ]);
        $iban = 'DE89370400440532013000';
        $this->kycUser = ['uid' => 101, 'bank_account' => $iban, 'first_name' => 'Fixture', 'last_name' => 'Member'];
        $this->paymentResponseOverrides = ['url' => null, 'income_status_code' => '01'];
        $this->queryResponseOverrides = ['trade_id' => 'unavailable-for-verification'];

        $quote = $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'sepa'])
            ->assertOk()->assertJsonPath('data.sandbox_bank_recipient', true)->json('data.record_no');
        $checkout = $this->checkout($quote);
        $reference = $this->postJson('/app/remittance/orders', $checkout)->assertStatus(502)->json('data.reference');

        $order = RemittanceOrder::query()->sole();
        $this->assertSame($iban, $order->sepa_transfer['iban']);
        $this->assertStringNotContainsString($iban, $order->getRawOriginal('sepa_transfer'));
        $path = '/app/remittance/orders/'.$reference;
        $this->getJson($path)->assertOk()->assertJsonPath('data.status_label', '建单结果待核对')
            ->assertJsonMissingPath('data.sepa_transfer');
        $this->postJson('/app/remittance/orders', $checkout)->assertConflict();

        $this->queryResponseOverrides = [];
        $this->postJson($path.'/refresh')->assertOk()->assertJsonPath('data.income_code', '02');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status_label', '待确认付款')
            ->assertJsonPath('data.sepa_transfer', ['beneficiary' => 'Fixture Member', 'iban' => $iban, 'amount_minor' => 10500]);
        $this->postJson('/app/remittance/orders', $checkout)->assertOk()->assertJsonPath('data.reference', $reference);
        $this->assertSame(1, $this->paymentCount);

        $this->travel(61)->minutes();
        $this->getJson($path)->assertOk()->assertJsonMissingPath('data.sepa_transfer');
    }

    public function test_sepa_requires_configured_timeout_and_valid_kyc_beneficiary_and_iban_before_sending_payment(): void
    {
        config(['yaband_remit.sepa_checkout_enabled' => true]);
        $input = [...self::QUOTE, 'payment_method' => 'sepa'];
        $this->postJson('/app/remittance/quotes', $input)->assertOk()->assertJsonPath('data.can_submit', false);
        config(['yaband_remit.sepa_payment_timeout_minutes' => 60]);
        $quote = $this->postJson('/app/remittance/quotes', $input)->assertOk()->assertJsonPath('data.can_submit', true)->json('data.record_no');
        $path = '/app/remittance/orders';
        $this->postJson($path, $this->checkout($quote))->assertConflict();
        $this->kycUser = ['uid' => 101, 'bank_account' => 'DE89370400440532013001', 'first_name' => 'Fixture', 'last_name' => 'Member'];
        $this->postJson($path, $this->checkout($quote))->assertConflict();
        $this->kycUser = ['uid' => 101, 'bank_account' => 'DE89370400440532013000'];
        $this->postJson($path, $this->checkout($quote))->assertConflict();
        $this->kycUser = ['uid' => 102, 'bank_account' => 'DE89370400440532013000'];
        $this->postJson($path, $this->checkout($quote))->assertStatus(502);
        $this->assertSame(0, $this->paymentCount);
        $this->assertDatabaseCount('remittance_orders', 0);
    }

    public function test_yaband_limit_rejection_releases_coupon_and_returns_specific_safe_message(): void
    {
        $quote = $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'coupon_id' => $this->couponId])
            ->assertOk()->json('data.record_no');
        $this->rejection = '-5003';
        $checkout = $this->checkout($quote);
        $checkout['bank_recipient']['relationship'] = '02';
        $this->postJson('/app/remittance/orders', $checkout)->assertUnprocessable()
            ->assertJsonPath('msg', '本次汇款超过账户限额。请返回重新报价。')
            ->assertDontSee('provider detail with private data');
        $order = RemittanceOrder::query()->sole();
        $this->assertSame('06', $order->income_code);
        $this->assertNull($order->provider_trade_id);
        $this->assertNull($order->payment_url);
        $this->postJson('/app/remittance/orders', $checkout)->assertConflict();
        $this->assertDatabaseCount('member_payout_account_drafts', 0);
        $this->assertSame(1, $this->paymentCount);
        $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'coupon_id' => $this->couponId])->assertOk();
    }

    public function test_server_quote_and_member_bank_details_are_sent_to_white_label_once(): void
    {
        $quote = $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'coupon_id' => $this->couponId])
            ->assertOk()->assertJsonPath('data.sandbox_bank_recipient', true)->assertJsonPath('data.rate_ten_thousandths', 79200)
            ->assertJsonPath('data.total_payable_minor', 10430)->json('data');
        $checkout = $this->checkout($quote['record_no']);
        $reference = $this->postJson('/api/app/remittance/orders', $checkout)->assertOk()
            ->assertJsonPath('data.payment_url', 'https://merchant.example.test/payment')->json('data.reference');
        $this->assertSame('iDEAL', $this->payment['sub_pay_method']);
        $this->assertSame('100.00', $this->payment['amount']);
        $this->assertSame('5.80', $this->payment['customer_fee']);
        $this->assertSame('1.50', $this->payment['discount_amount']);
        $payee = json_decode($this->payment['payee'], true, flags: JSON_THROW_ON_ERROR);
        $expectedPayee = [
            'account' => self::RECIPIENT['account'], 'channel' => '03', 'relationship' => '01',
            'int_area_code' => '+86', 'phone' => self::RECIPIENT['phone'],
            'amount' => '792.00', 'currency' => 'CNY', 'exchange_rate' => '7.9200',
            'source_of_funds' => '02', 'purpose_and_explanation_of_the_transfer' => '03',
        ];
        foreach ($expectedPayee as $field => $value) {
            $this->assertSame($value, $payee[$field] ?? null, $field);
        }
        $order = RemittanceOrder::query()->sole();
        $this->assertSame('02', $order->income_code);
        $this->assertStringNotContainsString(self::RECIPIENT['account'], json_encode($order->getAttributes(), JSON_THROW_ON_ERROR));
        $this->postJson('/api/app/remittance/orders', $checkout)->assertOk()->assertJsonPath('data.reference', $reference);
        $checkout['bank_recipient']['account'] = '1111111111111111111';
        $this->postJson('/api/app/remittance/orders', $checkout)->assertStatus(409);
        $this->assertSame(1, $this->paymentCount);
    }

    public function test_wechat_payout_uses_white_label_channel_02_with_the_bound_phone_as_account(): void
    {
        $quote = $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'payout_method' => 'wechat'])
            ->assertOk()->assertJsonPath('data.can_submit', true)->assertJsonPath('data.payout_method', 'wechat')->json('data');
        $wechat = ['first_name' => '小明', 'last_name' => '王', 'account' => '13800000000', 'phone' => '13800000000',
            'relationship' => '01', 'platform' => 'web'];
        $checkout = [...$this->checkout($quote['record_no']), 'bank_recipient' => [...$wechat, 'account' => '13900000000']];
        $this->postJson('/api/app/remittance/orders', $checkout)->assertUnprocessable();
        $this->assertSame(0, $this->paymentCount);
        $checkout['bank_recipient'] = $wechat;
        $this->postJson('/api/app/remittance/orders', $checkout)->assertOk();
        $payee = json_decode($this->payment['payee'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('02', $payee['channel']);
        $this->assertSame('13800000000', $payee['account']);
        $this->assertSame('13800000000', $payee['phone']);
        $this->assertSame('+86', $payee['int_area_code']);
        $this->assertSame('小明', $payee['first_name']);
        $this->assertDatabaseCount('member_payout_account_drafts', 0);
        $this->assertSame(1, $this->paymentCount);
    }

    public function test_bank_payout_still_requires_a_card_number_rather_than_a_phone(): void
    {
        $quote = $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'coupon_id' => $this->couponId])->assertOk()->json('data');
        $checkout = $this->checkout($quote['record_no']);
        $checkout['bank_recipient']['account'] = '13800000000';
        $this->postJson('/api/app/remittance/orders', $checkout)->assertUnprocessable();
        $this->assertSame(0, $this->paymentCount);
    }

    public function test_estimates_keep_other_funding_methods_and_sandbox_scope_separate(): void
    {
        $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'sepa'])
            ->assertOk()->assertJsonPath('data.can_submit', false)->assertJsonPath('data.payment_options.ideal.channel_fee_minor', 80);
        foreach (['card', 'applePay'] as $method) {
            $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'payment_method' => $method])
                ->assertOk()->assertJsonPath('data.can_submit', false);
        }
        $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'payout_method' => 'wechat'])
            ->assertOk()->assertJsonPath('data.sandbox_bank_recipient', true);
        config(['yaband_remit.environment' => 'production']);
        $this->postJson('/api/app/remittance/quotes', self::QUOTE)->assertStatus(409);
        $this->assertSame(0, $this->paymentCount);
    }

    public function test_saved_bank_card_is_resolved_by_owner_and_revision_before_white_label_checkout(): void
    {
        $path = '/api/app/remittance/payout-account-drafts';
        $this->getJson($path.'?saved_bank=1')->assertOk()->assertJsonPath('data.total', 0);
        $firstQuote = $this->postJson('/api/app/remittance/quotes', self::QUOTE)->assertOk()->json('data.record_no');
        $input = [...$this->checkout($firstQuote), 'bank_recipient' => [...self::RECIPIENT, 'relationship' => '04']];
        $firstOrder = $this->postJson('/api/app/remittance/orders', $input)->assertOk()->json('data.reference');
        $draft = $this->getJson($path.'?saved_bank=1')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.relationship', '04')->assertJsonPath('data.list.0.masked_account', '****0000')
            ->assertJsonMissingPath('data.list.0.account')->assertJsonMissingPath('data.list.0.phone')->json('data.list.0');
        $savedRow = MemberPayoutAccountDraft::query()->sole();
        $this->assertSame($firstOrder, $savedRow->confirmed_order_reference);
        $this->assertStringNotContainsString(self::RECIPIENT['account'], $savedRow->getRawOriginal('details'));
        $this->assertStringNotContainsString(self::RECIPIENT['phone'], $savedRow->getRawOriginal('details'));
        $this->assertSame('02', RemittanceOrder::query()->sole()->income_code);
        $this->putJson($path.'/'.$draft['reference'], [
            ...self::RECIPIENT, 'payout_method' => 'bank', 'relationship' => '01', 'revision' => $draft['revision'],
        ])->assertConflict();

        $quote = $this->postJson('/api/app/remittance/quotes', self::QUOTE)->assertOk()->json('data.record_no');
        $checkout = $this->checkout($quote);
        $checkout['bank_recipient'] = ['reference' => $draft['reference'], 'revision' => $draft['revision'], 'platform' => 'web'];

        $this->postJson('/api/app/remittance/orders', [
            ...$checkout, 'bank_recipient' => [...$checkout['bank_recipient'], 'relationship' => '01'],
        ])->assertUnprocessable();
        $this->postJson('/api/app/remittance/orders', [
            ...$checkout, 'bank_recipient' => [...$checkout['bank_recipient'], 'revision' => (string) Str::uuid()],
        ])->assertConflict();
        $foreign = new MemberPayoutAccountDraft;
        $foreign->forceFill([
            'reference' => (string) Str::uuid(), 'member_id' => User::factory()->create()->id,
            'payout_method' => 'bank', 'relationship' => '01', 'revision' => (string) Str::uuid(),
            'details' => self::RECIPIENT, 'confirmed_order_reference' => $firstOrder,
        ])->saveOrFail();
        $this->postJson('/api/app/remittance/orders', [
            ...$checkout, 'bank_recipient' => ['reference' => $foreign->reference, 'revision' => $foreign->revision, 'platform' => 'web'],
        ])->assertNotFound();
        $this->assertSame(1, $this->paymentCount);
        $this->assertDatabaseCount('remittance_orders', 1);

        $this->paymentResponseOverrides = ['trade_id' => 'saved-card-order'];
        $reference = $this->postJson('/api/app/remittance/orders', $checkout)->assertOk()->json('data.reference');
        $payee = json_decode($this->payment['payee'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('04', $payee['relationship']);
        $this->assertSame(self::RECIPIENT['account'], $payee['account']);
        $this->assertSame(self::RECIPIENT['phone'], $payee['phone']);
        $this->postJson('/api/app/remittance/orders', $checkout)->assertOk()->assertJsonPath('data.reference', $reference);
        $this->assertSame(2, $this->paymentCount);

        $repeatedQuote = $this->postJson('/api/app/remittance/quotes', self::QUOTE)->assertOk()->json('data.record_no');
        $this->paymentResponseOverrides = ['trade_id' => 'repeated-card-order'];
        $this->postJson('/api/app/remittance/orders', [...$input, 'quote_reference' => $repeatedQuote])->assertOk();
        $this->getJson($path.'?saved_bank=1')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.revision', $draft['revision']);
    }

    #[DataProvider('recipientRelationships')]
    public function test_accepted_bank_orders_remember_each_allowed_relationship(string $relationship): void
    {
        $quote = $this->postJson('/api/app/remittance/quotes', self::QUOTE)->assertOk()->json('data.record_no');
        $input = $this->checkout($quote);
        $this->postJson('/api/app/remittance/orders', [
            ...$input, 'bank_recipient' => [...self::RECIPIENT, 'relationship' => '99'],
        ])->assertUnprocessable();
        $this->assertSame(0, $this->paymentCount);
        $this->postJson('/api/app/remittance/orders', [
            ...$input, 'bank_recipient' => [...self::RECIPIENT, 'relationship' => $relationship],
        ])->assertOk();
        $this->assertSame($relationship, json_decode($this->payment['payee'], true, flags: JSON_THROW_ON_ERROR)['relationship']);
        $this->assertSame($relationship, MemberPayoutAccountDraft::query()->sole()->relationship);
    }

    public static function recipientRelationships(): iterable
    {
        yield 'self' => ['01'];
        yield 'parent' => ['04'];
        yield 'child' => ['03'];
        yield 'spouse' => ['02'];
        yield 'friend' => ['12'];
    }

    public function test_production_quote_and_bank_recipient_use_the_existing_white_label_order_flow(): void
    {
        $this->configureProduction();
        $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'sepa'])
            ->assertOk()->assertJsonPath('data.can_submit', false)
            ->assertJsonPath('data.payment_options.ideal.channel_fee_minor', 90);
        $quote = $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'coupon_id' => $this->couponId])
            ->assertOk()->assertJsonPath('data.can_submit', true)
            ->assertJsonPath('data.bank_recipient_at_checkout', true)
            ->assertJsonMissingPath('data.sandbox_bank_recipient')
            ->assertJsonPath('data.rate_source', 'yaband_reference')
            ->assertJsonMissingPath('data.provider_lock_reference')
            ->assertJsonPath('data.expires_at', now()->timestamp + 300)
            ->assertJsonPath('data.total_payable_minor', 10440)->json('data');
        $this->assertSame(0, $this->paymentCount);

        // 实际提交沿用已展示的报价，即使运营随后修改了通道费。
        config(['yaband_remit.production_ideal_fee_basis_points' => 110]);
        $checkout = $this->checkout($quote['record_no']);
        $reference = $this->postJson('/app/remittance/orders', $checkout)->assertOk()
            ->assertJsonPath('data.payment_url', 'https://merchant.example.test/payment')
            ->assertJsonPath('data.income_code', '02')->json('data.reference');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://production.example.test/api/kyc/query');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://production.example.test/api/whitelable/transaction/payment'
            && $request['mid'] === '900001');
        $this->assertSame('101', $this->payment['uid']);
        $this->assertSame('iDEAL', $this->payment['sub_pay_method']);
        $this->assertSame('100.00', $this->payment['amount']);
        $this->assertSame('5.90', $this->payment['customer_fee']);
        $this->assertSame('1.50', $this->payment['discount_amount']);
        $this->assertSame('https://merchant.example.test/payment/return?order='.$reference, $this->payment['redirect_url']);
        $payee = json_decode($this->payment['payee'], true, flags: JSON_THROW_ON_ERROR);
        foreach ([
            'first_name' => self::RECIPIENT['first_name'], 'last_name' => self::RECIPIENT['last_name'],
            'account' => self::RECIPIENT['account'], 'phone' => self::RECIPIENT['phone'],
            'relationship' => '01', 'channel' => '03', 'currency' => 'CNY', 'amount' => '792.00', 'exchange_rate' => '7.9200',
        ] as $field => $value) {
            $this->assertSame($value, $payee[$field] ?? null, $field);
        }

        $order = RemittanceOrder::query()->sole();
        $this->assertSame(app(RemittanceChannels::class)->yabandScope(), $order->channel_scope);
        $this->assertStringNotContainsString(self::RECIPIENT['account'], json_encode($order->getAttributes(), JSON_THROW_ON_ERROR));
        $this->postJson('/app/remittance/orders', $checkout)->assertOk()->assertJsonPath('data.reference', $reference);
        $this->assertSame(1, $this->paymentCount);

        $this->queryResponseOverrides = ['income_status_code' => '00', 'income_status' => 'paid'];
        $this->postJson('/app/remittance/orders/'.$reference.'/refresh')->assertOk()
            ->assertJsonPath('data.income_code', '00')->assertJsonPath('data.payment_url', null);
        $this->assertSame('00', $order->refresh()->income_code);
    }

    public function test_production_requires_explicit_enablement_correct_merchant_and_configured_fee(): void
    {
        $this->configureProduction();
        foreach ([
            'yaband_remit.production_bank_checkout_enabled' => false,
            'yaband_remit.callback_verification_enabled' => false,
            'yaband_remit.production_ideal_fee_basis_points' => null,
            'yaband_remit.base_url' => 'https://remittestv2.yabandpay.com/',
        ] as $key => $value) {
            $previous = config($key);
            config([$key => $value]);
            $this->postJson('/app/remittance/quotes', self::QUOTE)->assertStatus(409);
            config([$key => $previous]);
        }
        Http::assertNothingSent();
        // 微信到账与银联卡共用白标建单，正式环境同样按已配置的付款方式报价。
        $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'payout_method' => 'wechat'])
            ->assertOk()->assertJsonPath('data.payout_method', 'wechat')->assertJsonPath('data.bank_recipient_at_checkout', true);

        config(['yaband_remit.production_ideal_fee_basis_points' => '0']);
        $reference = $this->postJson('/app/remittance/quotes', self::QUOTE)
            ->assertOk()->assertJsonPath('data.channel_fee_minor', 0)->json('data.record_no');
        config(['yaband_remit.production_bank_checkout_enabled' => false]);
        $this->postJson('/app/remittance/orders', $this->checkout($reference))->assertStatus(409);
        $this->assertDatabaseCount('remittance_orders', 0);
        $this->assertSame(0, $this->paymentCount);
    }

    public function test_production_blocks_sandbox_identity_stale_qualification_and_expired_quotes(): void
    {
        $this->configureProduction(linkMember: false);
        $quote = $this->postJson('/app/remittance/quotes', self::QUOTE)->assertOk()->json('data');
        $checkout = $this->checkout($quote['record_no']);
        $this->postJson('/app/remittance/orders', $checkout)->assertStatus(409)->assertJsonPath('msg', '请先完成身份认证并开通汇款');

        $this->configureProduction();
        $this->remitStatus = '4002';
        $this->postJson('/app/remittance/orders', $checkout)->assertStatus(409)->assertJsonPath('msg', '请先完成身份认证并开通汇款');

        $this->remitStatus = '4001';
        $this->travelTo(now()->setTimestamp($quote['expires_at']));
        $this->postJson('/app/remittance/orders', $checkout)->assertStatus(409)->assertJsonPath('msg', '锁汇已过期，请重新报价');
        $this->assertDatabaseCount('remittance_orders', 0);
        $this->assertSame(0, $this->paymentCount);
    }

    public function test_production_never_replays_a_bank_order_after_an_unconfirmed_response(): void
    {
        $this->configureProduction();
        $quote = $this->postJson('/app/remittance/quotes', self::QUOTE)->assertOk()->json('data.record_no');
        $this->paymentResponseOverrides = ['uid' => '102'];
        $checkout = $this->checkout($quote);
        $reference = $this->postJson('/app/remittance/orders', $checkout)->assertStatus(502)->json('data.reference');
        $this->postJson('/app/remittance/orders', $checkout)->assertStatus(409);
        $this->getJson('/app/remittance/orders/'.$reference)->assertOk()->assertJsonPath('data.payment_url', null);
        $this->assertSame(1, $this->paymentCount);
        $this->assertNull(RemittanceOrder::query()->sole()->provider_trade_id);
    }

    public function test_production_bank_validation_rejection_does_not_leave_a_payable_order(): void
    {
        $this->configureProduction();
        $this->rejection = -1002;
        $quote = $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'coupon_id' => $this->couponId])
            ->assertOk()->json('data.record_no');
        $checkout = $this->checkout($quote);
        $this->postJson('/app/remittance/orders', $checkout)->assertStatus(422)
            ->assertJsonPath('msg', '提交信息不完整或格式不正确，请核对后重试。请返回重新报价。');
        $this->postJson('/app/remittance/orders', $checkout)->assertStatus(409);

        $order = RemittanceOrder::query()->sole();
        $this->assertSame('06', $order->income_code);
        $this->assertNull($order->payment_url);
        $this->assertNull($order->provider_trade_id);
        $this->assertSame(1, $this->paymentCount);
        $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'coupon_id' => $this->couponId])->assertOk();
    }

    #[DataProvider('minimumAmountChannels')]
    public function test_minimum_amount_is_quoted_and_submitted_in_both_environments(string $method, bool $production): void
    {
        if ($production) {
            $this->configureProduction();
            config([
                'yaband_remit.production_card_checkout_enabled' => true,
                'yaband_remit.production_card_fee_basis_points' => 100,
            ]);
        } else {
            config(['yaband_remit.sandbox_card_checkout_enabled' => true]);
        }

        $input = [...self::QUOTE, 'payment_method' => $method];
        $this->postJson('/app/remittance/quotes', [...$input, 'principal_minor' => 9])->assertUnprocessable();
        $this->assertDatabaseCount('remittance_quote_records', 0);
        $quote = $this->postJson('/app/remittance/quotes', [...$input, 'principal_minor' => 10])
            ->assertOk()->assertJsonPath('data.can_submit', true)
            ->assertJsonPath('data.principal_minor', 10)
            ->assertJsonPath('data.payout_minor', 79)
            ->assertJsonPath('data.total_payable_minor', 510)->json('data.record_no');
        $checkout = $this->checkout($quote);
        if ($method === 'card') {
            $checkout['funding_card'] = self::CARD;
        }

        $reference = $this->postJson('/app/remittance/orders', $checkout)->assertOk()->json('data.reference');
        $this->assertSame('0.10', $this->payment['amount']);
        $this->assertSame('5.00', $this->payment['customer_fee']);
        $payee = json_decode($this->payment['payee'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('0.79', $payee['amount']);
        $this->assertSame(10, RemittanceOrder::query()->sole()->principal_minor);

        $this->postJson('/app/remittance/orders/'.$reference.'/refresh')->assertOk()
            ->assertJsonPath('data.principal_minor', 10);
        $this->assertSame(1, $this->paymentCount);
    }

    public static function minimumAmountChannels(): iterable
    {
        yield 'sandbox card' => ['card', false];
        yield 'production iDEAL' => ['ideal', true];
        yield 'production card' => ['card', true];
    }

    #[DataProvider('cardCheckoutEnvironments')]
    public function test_card_checkout_sends_credentials_only_to_provider_and_opens_verification_url(bool $production): void
    {
        if ($production) {
            $this->configureProduction();
            config([
                'yaband_remit.production_ideal_fee_basis_points' => null,
                'yaband_remit.production_card_checkout_enabled' => true,
                'yaband_remit.production_card_fee_basis_points' => 160,
            ]);
            $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'sepa'])
                ->assertOk()->assertJsonPath('data.payment_options.card.channel_fee_minor', 160);
        } else {
            config(['yaband_remit.sandbox_card_checkout_enabled' => true, 'yaband_remit.sandbox_ideal_fee_basis_points' => -1]);
        }
        $channelFee = $production ? 160 : 80;
        $reference = $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'card'])
            ->assertOk()->assertJsonPath('data.can_submit', true)
            ->assertJsonPath('data.bank_recipient_at_checkout', true)
            ->assertJsonPath('data.channel_fee_minor', $channelFee)->json('data.record_no');
        $checkout = $this->checkout($reference);
        $this->postJson('/api/app/remittance/orders', $checkout)->assertStatus(422);
        $this->postJson('/api/app/remittance/orders', [...$checkout, 'apple_pay_token' => 'test-token'])->assertStatus(422);
        $invalidCard = [...self::CARD, 'cvc' => 'bad-cvc'];
        $invalid = $this->postJson('/api/app/remittance/orders', [...$checkout, 'funding_card' => $invalidCard])->assertStatus(422);
        $this->assertStringNotContainsString('bad-cvc', $invalid->getContent());
        $this->assertDatabaseCount('remittance_orders', 0);
        $this->assertSame(0, $this->paymentCount);

        $checkout['funding_card'] = self::CARD;
        $order = $this->postJson('/api/app/remittance/orders', $checkout)->assertOk()
            ->assertJsonPath('data.payment_url', 'https://merchant.example.test/payment')->json('data.reference');
        $this->assertSame('Card', $this->payment['sub_pay_method']);
        $this->assertSame($production ? '6.60' : '5.80', $this->payment['customer_fee']);
        $this->assertFalse($this->payment['gettoken']);
        $this->assertEquals(self::CARD, json_decode($this->payment['cardinfo'], true, flags: JSON_THROW_ON_ERROR));
        $details = $this->getJson('/api/app/remittance/orders/'.$order)->assertOk();
        $stored = json_encode(RemittanceOrder::query()->sole()->getAttributes(), JSON_THROW_ON_ERROR);
        foreach (['cardinfo', self::CARD['card_number'], self::CARD['card_holder']] as $private) {
            $this->assertStringNotContainsString($private, $stored);
            $this->assertStringNotContainsString($private, $details->getContent());
        }
        $checkout['funding_card']['cvc'] = '890';
        $this->postJson('/api/app/remittance/orders', $checkout)->assertOk()->assertJsonPath('data.reference', $order);
        $this->assertSame(1, $this->paymentCount);
    }

    public static function cardCheckoutEnvironments(): iterable
    {
        yield 'sandbox' => [false];
        yield 'production' => [true];
    }

    public function test_wallet_checkout_uses_token_and_verifies_paid_state_by_query_without_redirect(): void
    {
        config(['yaband_remit.sandbox_apple_pay_checkout_enabled' => true]);
        $this->paymentResponseOverrides = ['url' => null, 'income_status_code' => '02'];
        $this->queryResponseOverrides = ['income_status_code' => '00', 'income_status' => 'paid'];
        $quote = $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'applePay'])
            ->assertOk()->assertJsonPath('data.can_submit', true)->json('data.record_no');
        $checkout = $this->checkout($quote);
        $this->postJson('/api/app/remittance/orders', $checkout)->assertStatus(422);
        $token = base64_encode($this->applePayPaymentData());
        $order = $this->postJson('/api/app/remittance/orders', [...$checkout, 'apple_pay_token' => $token])->assertOk()
            ->assertJsonPath('data.payment_url', null)->assertJsonPath('data.income_code', '00')->json('data.reference');

        $this->assertSame('Apple Pay', $this->payment['sub_pay_method']);
        $this->assertSame($token, $this->payment['payment_token_object']);
        $this->assertArrayNotHasKey('cardinfo', $this->payment);
        $this->getJson('/api/app/remittance/orders/'.$order)->assertOk()->assertJsonPath('data.income_code', '00');
        $this->assertStringNotContainsString($token, json_encode(RemittanceOrder::query()->sole()->getAttributes(), JSON_THROW_ON_ERROR));
        $this->assertSame(1, $this->paymentCount);
        $this->assertSame(1, $this->queryCount);
    }

    #[DataProvider('productionApplePayResponses')]
    public function test_production_apple_pay_uses_configured_token_and_authoritative_payment_state(
        string $format, string $code, string $status,
    ): void {
        $this->configureProduction();
        config([
            'yaband_remit.production_ideal_fee_basis_points' => null,
            'yaband_remit.production_apple_pay_checkout_enabled' => true,
            'yaband_remit.production_apple_pay_fee_basis_points' => '125',
            'yaband_remit.white_label_apple_pay_token_format' => $format,
            'yaband_remit.white_label_apple_pay_token_max_bytes' => '8192',
        ]);

        $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'sepa'])->assertOk()
            ->assertJsonPath('data.can_submit', false)->assertJsonPath('data.payment_options.applePay.channel_fee_minor', 125);
        $quote = $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'applePay'])->assertOk()
            ->assertJsonPath('data.can_submit', true)->assertJsonPath('data.bank_recipient_at_checkout', true)
            ->assertJsonMissingPath('data.sandbox_bank_recipient')->assertJsonPath('data.total_payable_minor', 10625)
            ->json('data.record_no');

        $json = $this->applePayPaymentData(1500);
        $token = base64_encode($json);
        $this->assertGreaterThan(1000, strlen($token));
        $checkout = $this->checkout($quote);
        $checkout['bank_recipient']['platform'] = 'ios';
        // 即使建单返回待付款链接，也要先查单确认系统授权结果。
        $this->queryResponseOverrides = ['income_status_code' => $code, 'income_status' => $status];
        $order = $this->postJson('/app/remittance/orders', [...$checkout, 'apple_pay_token' => $token])->assertOk()
            ->assertJsonPath('data.income_code', $code)->assertJsonPath('data.payment_url', null);
        $reference = $order->json('data.reference');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://production.example.test/api/whitelable/transaction/payment'
            && $request['mid'] === '900001' && $request['sign'] === 'fixture-signature');
        $this->assertSame('Apple Pay', $this->payment['sub_pay_method']);
        $this->assertSame($format === 'json' ? $json : $token, $this->payment['payment_token_object']);
        $this->assertSame('6.25', $this->payment['customer_fee']);
        $this->assertArrayNotHasKey('cardinfo', $this->payment);
        $this->assertStringNotContainsString($token, $order->getContent());
        $this->assertStringNotContainsString('fixture-signature-data', json_encode(RemittanceOrder::query()->sole()->getAttributes(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($token, json_encode(RemittanceOrder::query()->sole()->getAttributes(), JSON_THROW_ON_ERROR));
        $this->getJson('/app/remittance/orders/'.$reference)->assertOk()->assertJsonPath('data.income_code', $code)
            ->assertJsonPath('data.payment_url', null);
        $this->assertSame(1, $this->paymentCount);
        $this->assertSame(1, $this->queryCount);
    }

    public static function productionApplePayResponses(): iterable
    {
        yield 'base64 and paid' => ['base64', '00', 'paid'];
        yield 'json and declined' => ['json', '05', 'declined'];
    }

    public function test_production_apple_pay_rejects_disabled_configuration_and_invalid_token_before_order_creation(): void
    {
        $this->configureProduction();
        $input = [...self::QUOTE, 'payment_method' => 'applePay'];
        $this->postJson('/app/remittance/quotes', $input)->assertOk()->assertJsonPath('data.can_submit', false);
        config([
            'yaband_remit.production_apple_pay_checkout_enabled' => true,
            'yaband_remit.production_apple_pay_fee_basis_points' => '0',
            'yaband_remit.white_label_apple_pay_token_format' => 'unsupported',
        ]);
        $this->postJson('/app/remittance/quotes', $input)->assertOk()->assertJsonPath('data.can_submit', false);
        config(['yaband_remit.white_label_apple_pay_token_format' => 'base64']);
        $quote = $this->postJson('/app/remittance/quotes', $input)->assertOk()->assertJsonPath('data.can_submit', true)
            ->assertJsonPath('data.channel_fee_minor', 0)->json('data.record_no');
        $checkout = $this->checkout($quote);
        $this->postJson('/app/remittance/orders', $checkout)->assertUnprocessable();
        $this->postJson('/app/remittance/orders', [...$checkout, 'apple_pay_token' => base64_encode('{"header":[]}')])->assertUnprocessable();
        $token = base64_encode($this->applePayPaymentData(1500));
        $this->postJson('/app/remittance/orders', [...$checkout, 'apple_pay_token' => $token])->assertUnprocessable();
        config(['yaband_remit.production_apple_pay_checkout_enabled' => false]);
        $this->postJson('/app/remittance/orders', [...$checkout, 'apple_pay_token' => base64_encode($this->applePayPaymentData())])
            ->assertStatus(409);

        $this->assertDatabaseCount('remittance_orders', 0);
        $this->assertSame(0, $this->paymentCount);
    }

    #[DataProvider('cardPaymentResults')]
    public function test_card_return_queries_and_persists_the_provider_result(string $code, string $status, bool $production): void
    {
        if ($production) {
            $this->configureProduction();
            config([
                'yaband_remit.production_card_checkout_enabled' => true,
                'yaband_remit.production_card_fee_basis_points' => 0,
            ]);
        } else {
            config([
                'yaband_remit.sandbox_card_checkout_enabled' => true,
                'yaband_remit.payment_redirect_url' => 'https://merchant.example.test/payment/return',
            ]);
        }
        $quote = $this->postJson('/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'card'])
            ->assertOk()->assertJsonPath('data.can_submit', true)->json('data.record_no');
        $checkout = [...$this->checkout($quote), 'funding_card' => self::CARD];
        $reference = $this->postJson('/app/remittance/orders', $checkout)->assertOk()
            ->assertJsonPath('data.income_code', '02')->json('data.reference');

        $redirect = '/payment/return?order='.$reference;
        $this->assertSame('https://merchant.example.test'.$redirect, $this->payment['redirect_url']);
        $queriesBeforeReturn = $this->queryCount;

        $this->get($redirect.'&status=paid&redirect=https://untrusted.example.test')
            ->assertOk()->assertSee('返回 App 查看订单')
            ->assertSee('kuaiziremit://payment/return?order='.$reference.'&attempt=')
            ->assertDontSee('untrusted.example.test')->assertDontSee('status=paid')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get('/payment/return?order[]=invalid')->assertOk()->assertDontSee('kuaiziremit://');
        $this->assertSame($queriesBeforeReturn, $this->queryCount);
        $this->assertSame('02', RemittanceOrder::query()->sole()->income_code);

        $this->queryResponseOverrides = ['income_status_code' => $code, 'income_status' => $status];
        $path = '/app/remittance/orders/'.$reference;
        $this->postJson($path.'/refresh')->assertOk()
            ->assertJsonPath('data.income_code', $code)->assertJsonPath('data.payment_url', null);
        $this->getJson($path)->assertOk()->assertJsonPath('data.income_code', $code);
        $this->assertSame($code, RemittanceOrder::query()->sole()->income_code);
        $this->assertSame(1, $this->paymentCount);
    }

    public static function cardPaymentResults(): iterable
    {
        yield 'sandbox paid' => ['00', 'paid', false];
        yield 'sandbox declined' => ['05', 'declined', false];
        yield 'production paid' => ['00', 'paid', true];
        yield 'production declined' => ['05', 'declined', true];
    }

    public function test_sandbox_card_enablement_is_rechecked_and_quote_cannot_cross_environment(): void
    {
        config(['yaband_remit.sandbox_card_checkout_enabled' => true]);
        $quote = $this->postJson('/api/app/remittance/quotes', [...self::QUOTE, 'payment_method' => 'card'])
            ->assertOk()->assertJsonPath('data.can_submit', true)->json('data.record_no');
        $checkout = [...$this->checkout($quote), 'funding_card' => self::CARD];
        config(['yaband_remit.sandbox_card_checkout_enabled' => false]);
        $this->postJson('/api/app/remittance/orders', $checkout)->assertStatus(409);
        config(['yaband_remit.sandbox_card_checkout_enabled' => true, 'yaband_remit.environment' => 'production']);
        $this->postJson('/api/app/remittance/orders', $checkout)->assertStatus(409);
        $this->assertSame(0, $this->paymentCount);
        $this->assertDatabaseCount('remittance_orders', 0);
    }

    public function test_production_card_requires_its_own_switch_valid_fee_and_callback_verification(): void
    {
        $this->configureProduction();
        $input = [...self::QUOTE, 'payment_method' => 'card'];
        config(['yaband_remit.sandbox_card_checkout_enabled' => true]);
        $this->postJson('/app/remittance/quotes', $input)->assertOk()->assertJsonPath('data.can_submit', false);

        config(['yaband_remit.production_card_checkout_enabled' => true]);
        $this->postJson('/app/remittance/quotes', $input)->assertOk()->assertJsonPath('data.can_submit', false);
        config(['yaband_remit.production_card_fee_basis_points' => -1]);
        $this->postJson('/app/remittance/quotes', $input)->assertOk()->assertJsonPath('data.can_submit', false);

        config(['yaband_remit.production_card_fee_basis_points' => 0]);
        $quote = $this->postJson('/app/remittance/quotes', $input)->assertOk()
            ->assertJsonPath('data.can_submit', true)->assertJsonPath('data.channel_fee_minor', 0)->json('data.record_no');
        $checkout = [...$this->checkout($quote), 'funding_card' => self::CARD];
        config(['yaband_remit.callback_verification_enabled' => false]);
        $this->postJson('/app/remittance/orders', $checkout)->assertConflict();

        config(['yaband_remit.callback_verification_enabled' => true, 'yaband_remit.production_card_checkout_enabled' => false]);
        $this->postJson('/app/remittance/orders', $checkout)->assertConflict();
        $this->assertSame(0, $this->paymentCount);
        $this->assertDatabaseCount('remittance_orders', 0);
    }

    public function test_live_kyc_and_quote_expiry_prevent_bank_submission(): void
    {
        $reference = $this->postJson('/api/app/remittance/quotes', self::QUOTE)->assertOk()->json('data.record_no');
        $this->remitStatus = '4002';
        $this->postJson('/api/app/remittance/orders', $this->checkout($reference))->assertStatus(409);
        $this->remitStatus = '4001';
        $this->travel(301)->seconds();
        $this->postJson('/api/app/remittance/orders', $this->checkout($reference))->assertStatus(409);
        $this->assertSame(0, $this->paymentCount);
        $this->assertDatabaseCount('remittance_orders', 0);
    }

    public function test_existing_payment_uses_the_order_deadline_after_the_quote_expires(): void
    {
        $quote = $this->postJson('/api/app/remittance/quotes', self::QUOTE)->assertOk()->json('data');
        $this->travelTo(now()->setTimestamp($quote['expires_at'] - 2));
        $link = 'https://merchant.example.test/payment';
        $reference = $this->postJson('/api/app/remittance/orders', $this->checkout($quote['record_no']))
            ->assertOk()->assertJsonPath('data.payment_url', $link)->json('data.reference');
        $path = '/api/app/remittance/orders/'.$reference;
        $orderCreatedAt = RemittanceOrder::query()->sole()->created_at;
        $this->assertSame('5', $this->payment['timeout']);

        $this->travel(3)->seconds();
        $this->getJson($path)->assertOk()->assertJsonPath('data.payment_url', $link);
        $this->postJson($path.'/refresh')->assertOk()
            ->assertJsonPath('data.income_code', '02')->assertJsonPath('data.payment_url', $link);

        $this->travelTo($orderCreatedAt->copy()->addMinutes(5)->subSecond());
        $this->getJson($path)->assertOk()->assertJsonPath('data.payment_url', $link);
        $this->travel(1)->seconds();
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.income_code', '02')->assertJsonPath('data.payment_url', null);

        $this->queryResponseOverrides = ['income_status_code' => '07', 'income_status' => 'expired'];
        $this->postJson($path.'/refresh')->assertOk()
            ->assertJsonPath('data.income_code', '07')->assertJsonPath('data.status_label', '付款未完成')
            ->assertJsonPath('data.payment_url', null);
        $this->assertSame(1, $this->paymentCount);
    }

    public function test_explicit_rejection_allows_requote_and_unknown_result_keeps_coupon_reserved(): void
    {
        $this->rejection = -1041;
        $body = [...self::QUOTE, 'coupon_id' => $this->couponId];
        $reference = $this->postJson('/api/app/remittance/quotes', $body)->assertOk()->json('data.record_no');
        $first = $this->postJson('/api/app/remittance/orders', $this->checkout($reference))->assertStatus(422);
        $this->assertStringNotContainsString('provider detail with private data', $first->getContent());
        $this->assertSame('06', RemittanceOrder::query()->sole()->income_code);
        $this->postJson('/api/app/remittance/orders', $this->checkout($reference))->assertStatus(409);
        $this->assertSame(1, $this->paymentCount);

        $this->rejectionStatus = 502;
        $newReference = $this->postJson('/api/app/remittance/quotes', $body)->assertOk()->json('data.record_no');
        $pending = $this->postJson('/api/app/remittance/orders', $this->checkout($newReference))
            ->assertStatus(503)->json('data.reference');
        $this->getJson('/api/app/remittance/orders/'.$pending)->assertOk()
            ->assertJsonPath('data.status_label', '建单结果待核对')->assertJsonPath('data.payment_url', null);
        $this->postJson('/api/app/remittance/orders', $this->checkout($newReference))->assertStatus(409);
        $this->postJson('/api/app/remittance/quotes', $body)->assertStatus(409);
        $this->travel(301)->seconds();
        $this->postJson('/api/app/remittance/orders', $this->checkout($newReference))->assertStatus(409)
            ->assertJsonPath('data.reference', $pending);
        $this->assertSame(2, $this->paymentCount);
    }

    public function test_quote_expiring_during_reservation_releases_an_unsent_coupon(): void
    {
        $quote = [...self::QUOTE, 'coupon_id' => $this->couponId];
        $reference = $this->postJson('/api/app/remittance/quotes', $quote)->assertOk()->json('data.record_no');
        RemittanceOrder::created(fn () => $this->travel(301)->seconds());
        $this->postJson('/api/app/remittance/orders', $this->checkout($reference))->assertStatus(409);
        $order = RemittanceOrder::query()->sole();
        $this->assertSame('05', $order->income_code);
        $this->assertNull($order->provider_trade_id);
        $this->assertNull($order->provider_checked_at);
        $this->assertSame(0, $this->paymentCount);
        $this->postJson('/api/app/remittance/quotes', $quote)->assertOk();
    }

    #[DataProvider('unsafePaymentResponses')]
    public function test_unconfirmed_payment_never_exposes_a_link(array $changes, ?string $expectedTrade): void
    {
        $this->paymentResponseOverrides = $changes;
        $quote = $this->postJson('/api/app/remittance/quotes', self::QUOTE)->assertOk()->json('data.record_no');
        $input = [...$this->checkout($quote), 'bank_recipient' => [...self::RECIPIENT, 'relationship' => '12']];
        $reference = $this->postJson('/api/app/remittance/orders', $input)->assertStatus(502)->json('data.reference');
        $this->getJson('/api/app/remittance/orders/'.$reference)->assertOk()
            ->assertJsonPath('data.status_label', '建单结果待核对')
            ->assertJsonPath('data.can_refresh', $expectedTrade !== null)
            ->assertJsonPath('data.payment_url', null);
        $order = RemittanceOrder::query()->sole();
        $this->assertSame($expectedTrade, $order->provider_trade_id);
        $this->assertNull($order->payment_url);
        $this->postJson('/api/app/remittance/orders', $input)->assertStatus(409);
        $this->assertSame(1, $this->paymentCount);
        $this->assertDatabaseCount('member_payout_account_drafts', 0);
    }

    public static function unsafePaymentResponses(): iterable
    {
        yield 'missing identity' => [['uid' => null], null];
        yield 'different principal' => [['amount' => '101.00'], null];
        yield 'refund pending' => [['refund_status_code' => '02'], 'sandbox-order'];
        yield 'state missing' => [['income_status_code' => null], 'sandbox-order'];
        yield 'explicit paid state' => [['income_status' => 'paid'], 'sandbox-order'];
        yield 'non HTTPS link' => [['url' => 'http://merchant.example.test/payment'], 'sandbox-order'];
    }

    #[DataProvider('confirmationResponses')]
    public function test_different_create_reference_requires_a_matching_query(array $changes, int $httpStatus, ?string $expectedTrade): void
    {
        $this->paymentResponseOverrides = ['order_id' => '20261207084345635037'];
        $this->queryResponseOverrides = $changes;
        $quote = $this->postJson('/api/app/remittance/quotes', self::QUOTE)->assertOk()->json('data.record_no');
        $checkout = $this->checkout($quote);
        $response = $this->postJson('/api/app/remittance/orders', $checkout)->assertStatus($httpStatus);
        $reference = $response->json('data.reference');
        $this->assertSame($this->payment['order_id'], $reference);
        $link = $httpStatus === 200 ? 'https://merchant.example.test/payment' : null;
        $this->getJson('/api/app/remittance/orders/'.$reference)->assertOk()->assertJsonPath('data.payment_url', $link);
        $this->assertSame($expectedTrade, RemittanceOrder::query()->sole()->provider_trade_id);
        $this->assertSame(1, $this->queryCount);
        $this->assertSame(1, $this->paymentCount);
    }

    public static function confirmationResponses(): iterable
    {
        yield 'verified original order' => [[], 200, 'sandbox-order'];
        yield 'different order' => [['order_id' => 'unrelated-order'], 502, null];
        yield 'different trade' => [['trade_id' => 'unrelated-trade'], 502, null];
        yield 'different UID' => [['uid' => '102'], 502, null];
        yield 'different amount' => [['amount' => '200.00'], 502, null];
        yield 'already paid' => [['income_status_code' => '00', 'income_status' => 'paid'], 502, 'sandbox-order'];
    }

    private function checkout(string $reference): array
    {
        return [
            'quote_reference' => $reference, 'bank_recipient' => self::RECIPIENT,
            'declaration' => ['source_of_funds' => '02', 'purpose' => '03'],
        ];
    }

    /** 构造只用于本地 HTTP 假响应的 PassKit 支付数据。 */
    private function applePayPaymentData(int $dataLength = 24): string
    {
        return json_encode([
            'version' => 'EC_v1',
            'data' => str_repeat('A', $dataLength),
            'signature' => 'fixture-signature-data',
            'header' => ['ephemeralPublicKey' => 'fixture-key', 'publicKeyHash' => 'fixture-hash', 'transactionId' => 'fixture-id'],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    }

    public function test_production_accepts_the_shared_merchant_id_on_the_production_host(): void
    {
        // 雅本正式环境与测试环境同为 MID 700001，仅密钥和接口地址不同。
        config(['yaband_remit.mid' => '700001', 'yaband_remit.base_url' => 'https://remitapi.yabandpay.com']);
        $this->configureProduction(mid: '700001', baseUrl: 'https://remitapi.yabandpay.com');
        $scope = app(RemittanceChannels::class)->yabandScope();

        $this->assertTrue(YabandBankCheckout::supports($scope, 'ideal', false));
        $this->postJson('/app/remittance/quotes', self::QUOTE)->assertOk();
    }

    private function configureProduction(bool $linkMember = true, string $mid = '900001', string $baseUrl = 'https://production.example.test'): void
    {
        config([
            'yaband_remit.environment' => 'production',
            'yaband_remit.mid' => $mid,
            'yaband_remit.base_url' => $baseUrl,
            'yaband_remit.production_bank_checkout_enabled' => true,
            'yaband_remit.production_ideal_fee_basis_points' => 90,
            'yaband_remit.callback_verification_enabled' => true,
            'yaband_remit.payment_redirect_url' => 'https://merchant.example.test/payment/return',
        ]);
        if ($linkMember) {
            app(YabandRemitMemberRepository::class)->findFor($this->memberId)
                ->forceFill(['channel_scope' => app(RemittanceChannels::class)->yabandScope()])->saveOrFail();
        }
    }

    private function simulatePayment(Request $request): array|int|string
    {
        $this->paymentCount++;
        $this->payment = $request['data'];

        return $this->rejection ?? array_replace([
            'mid' => config('yaband_remit.mid'), 'uid' => '101', 'order_id' => $request['data']['order_id'],
            'trade_id' => 'sandbox-order', 'amount' => $request['data']['amount'], 'currency' => 'EUR',
            'income_status_code' => '02', 'refund_status_code' => '00', 'url' => 'https://merchant.example.test/payment',
        ], $this->paymentResponseOverrides);
    }

    private function simulateQuery(Request $request): array
    {
        $this->queryCount++;
        $this->assertSame('sandbox-order', $request['data']['trade_id']);

        return ['transaction_info' => array_replace([
            'mid' => config('yaband_remit.mid'), 'uid' => '101', 'order_id' => $this->payment['order_id'],
            'trade_id' => 'sandbox-order', 'amount' => $this->payment['amount'], 'currency' => 'EUR',
            'income_status_code' => '02', 'income_status' => 'pending', 'outgoing_status_code' => '01', 'refund_status_code' => '00',
        ], $this->queryResponseOverrides)];
    }
}
