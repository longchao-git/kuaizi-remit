<?php

namespace App\Service\Remittance\Yaband;

/** 白标付款至银联卡或微信，收款信息由雅本建单时校验。 */
final class YabandBankCheckout
{
    public const METHOD = 'ideal';

    public const QUOTE_LIFETIME_SECONDS = 300;

    public const PAYMENT_TIMEOUT_MINUTES = 5;

    public const RECIPIENT_RELATIONSHIPS = ['01', '04', '03', '02', '12'];

    /** 人民币到账方式对应的雅本 payee.channel：银联卡 03，微信 02。 */
    public const PAYOUT_CHANNELS = ['bank' => '03', 'wechat' => '02'];

    private const PROVIDER_METHODS = ['ideal' => 'iDEAL', 'card' => 'Card', 'applePay' => 'Apple Pay', 'sepa' => 'Bank Transfer'];

    /** 按报价所在环境检查当前商户支持的付款方式。 */
    public static function supports(string $scope, string $method, bool $sandbox): bool
    {
        if (! $sandbox) {
            return match ($method) {
                self::METHOD => self::idealFee($scope, false) !== null,
                'card' => self::productionCardFee($scope) !== null,
                'applePay' => self::productionApplePayFee($scope) !== null,
                'sepa' => self::productionEnabled($scope) && YabandSepaBankTransfer::isEnabled(),
                default => false,
            };
        }

        return self::sandboxEnabled($scope) && match ($method) {
            self::METHOD => true,
            'card' => config('yaband_remit.sandbox_card_checkout_enabled') === true,
            'applePay' => config('yaband_remit.sandbox_apple_pay_checkout_enabled') === true && YabandApplePayToken::isConfigured(),
            'sepa' => YabandSepaBankTransfer::isEnabled(),
            default => false,
        };
    }

    public static function sandboxEnabled(string $scope): bool
    {
        return self::hasPaymentUrls($scope)
            && config('yaband_remit.sandbox_bank_checkout_enabled') === true
            && config('yaband_remit.environment') === 'sandbox'
            && (string) config('yaband_remit.mid') === '700001'
            && rtrim((string) config('yaband_remit.base_url'), '/') === 'https://remittestv2.yabandpay.com';
    }

    /** 正式 iDEAL 费用须显式配置，允许通道费为零。 */
    public static function idealFee(string $scope, bool $sandbox): ?int
    {
        if ($sandbox ? ! self::sandboxEnabled($scope) : ! self::productionEnabled($scope)) {
            return null;
        }
        $key = $sandbox ? 'sandbox_ideal_fee_basis_points' : 'production_ideal_fee_basis_points';

        return self::configuredFee($key);
    }

    /** 正式银行卡付款须独立开启并显式配置通道费。 */
    public static function productionCardFee(string $scope): ?int
    {
        if (! self::productionEnabled($scope) || config('yaband_remit.production_card_checkout_enabled') !== true) {
            return null;
        }

        return self::configuredFee('production_card_fee_basis_points');
    }

    /** 正式 Apple Pay 须配置授权数据契约和独立通道费。 */
    public static function productionApplePayFee(string $scope): ?int
    {
        if (! self::productionEnabled($scope) || config('yaband_remit.production_apple_pay_checkout_enabled') !== true
            || ! YabandApplePayToken::isConfigured()) {
            return null;
        }

        return self::configuredFee('production_apple_pay_fee_basis_points');
    }

    private static function configuredFee(string $key): ?int
    {
        $fee = config('yaband_remit.'.$key);
        if (! is_int($fee) && ! is_string($fee)) {
            return null;
        }

        return filter_var($fee, FILTER_VALIDATE_INT, [
            'flags' => FILTER_NULL_ON_FAILURE,
            'options' => ['min_range' => 0, 'max_range' => 10_000],
        ]);
    }

    private static function productionEnabled(string $scope): bool
    {
        $url = config('yaband_remit.base_url');
        $mid = config('yaband_remit.mid');

        return self::hasPaymentUrls($scope)
            && config('yaband_remit.environment') === 'production'
            && config('yaband_remit.production_bank_checkout_enabled') === true
            && config('yaband_remit.callback_verification_enabled') === true
            // 雅本正式与测试共用 MID 700001（密钥不同），以正式接口地址区分环境。
            && is_string($mid) && trim($mid) !== ''
            && self::validHttpsUrl($url)
            && strtolower((string) parse_url($url, PHP_URL_HOST)) !== 'remittestv2.yabandpay.com'
            && parse_url($url, PHP_URL_QUERY) === null && parse_url($url, PHP_URL_FRAGMENT) === null;
    }

    private static function hasPaymentUrls(string $scope): bool
    {
        return str_starts_with($scope, 'yaband:')
            && config('remit.channel') === 'yaband'
            && self::validHttpsUrl(config('yaband_remit.payment_redirect_url'))
            && self::validHttpsUrl(config('yaband_remit.payment_notify_url'));
    }

    private static function validHttpsUrl(mixed $url): bool
    {
        return is_string($url) && strlen($url) <= 200 && filter_var($url, FILTER_VALIDATE_URL)
            && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_USER) === null;
    }

    /** 组装本次签名请求。付款凭据只随提交请求发送，卡付款不申请绑卡 Token。 */
    public function prepare(
        array $quote,
        #[\SensitiveParameter] array $recipient,
        array $declaration,
        string $ip,
        string $quoteReference,
        #[\SensitiveParameter] ?array $fundingCard = null,
        #[\SensitiveParameter] ?string $applePayToken = null,
    ): array {
        $method = $quote['payment_method'];
        $credentials = match ($method) {
            'card' => ['cardinfo' => $fundingCard, 'gettoken' => false],
            'applePay' => ['payment_token_object' => $applePayToken],
            default => [],
        };

        return [
            'white_label' => true,
            'fields' => [
                'description' => 'Kuaizi Remit',
                'timeout' => (string) ($quote['sepa_payment_timeout_minutes'] ?? self::PAYMENT_TIMEOUT_MINUTES),
                'sub_pay_method' => self::PROVIDER_METHODS[$method],
                ...$credentials,
                'customer_fee' => $this->decimal($quote['base_fee_minor'] + $quote['channel_fee_minor']),
                ...($quote['discount_minor'] > 0 ? ['discount_amount' => $this->decimal($quote['discount_minor'])] : []),
                'redirect_url' => config('yaband_remit.payment_redirect_url'),
                'notify_url' => config('yaband_remit.payment_notify_url'),
                'ip' => $ip,
                // 使用本次报价编号作为设备字段中的请求标识。
                'device' => ['OS' => $recipient['platform'], 'brand' => 'uni-app', 'SN' => $quoteReference],
                'payee' => [
                    'first_name' => $recipient['first_name'],
                    'last_name' => $recipient['last_name'],
                    'account' => $recipient['account'],
                    'int_area_code' => '+86',
                    'phone' => $recipient['phone'],
                    'channel' => self::PAYOUT_CHANNELS[$quote['payout_method'] ?? 'bank'] ?? '03',
                    'country' => 'CN',
                    'relationship' => $recipient['relationship'] ?? '01',
                    'source_of_funds' => $declaration['source_of_funds'],
                    'purpose_and_explanation_of_the_transfer' => $declaration['purpose'],
                    ...($declaration['explanation'] !== '' ? ['explanation' => $declaration['explanation']] : []),
                ],
            ],
        ];
    }

    private function decimal(int $minor): string
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }
}
