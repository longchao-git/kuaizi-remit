<?php

namespace App\Service\Remittance\Yaband;

use JsonException;
use stdClass;

/** 保留 iPhone 返回的支付数据字节，并按雅本商户配置选择提交格式。 */
final class YabandApplePayToken
{
    public const DOCUMENTED_MAX_BYTES = 1000;

    private const MAX_PROVIDER_BYTES = 65_536;

    // 65,536 字节的支付数据经过 Base64 编码后的最大长度。
    public const MAX_INPUT_BYTES = 87_384;

    public static function configuredLimit(): ?int
    {
        $value = config('yaband_remit.white_label_apple_pay_token_max_bytes');
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT, [
            'flags' => FILTER_NULL_ON_FAILURE,
            'options' => ['min_range' => 1, 'max_range' => self::MAX_PROVIDER_BYTES],
        ]);
    }

    public static function isConfigured(): bool
    {
        return self::configuredLimit() !== null
            && in_array(config('yaband_remit.white_label_apple_pay_token_format'), ['base64', 'json'], true);
    }

    /** App 始终传 Base64 编码的 PassKit paymentData。验签及解密由雅本执行。 */
    public static function forProvider(#[\SensitiveParameter] string $token): ?string
    {
        $limit = self::configuredLimit();
        $format = config('yaband_remit.white_label_apple_pay_token_format');
        if ($limit === null || ! in_array($format, ['base64', 'json'], true) || strlen($token) > self::MAX_INPUT_BYTES) {
            return null;
        }

        $json = base64_decode($token, true);
        if ($json === false || base64_encode($json) !== $token) {
            return null;
        }
        $outbound = $format === 'json' ? $json : $token;
        if (strlen($outbound) > $limit) {
            return null;
        }

        try {
            $packet = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! $packet instanceof stdClass || ! ($packet->header ?? null) instanceof stdClass) {
            return null;
        }
        foreach (['version', 'data', 'signature'] as $key) {
            if (! is_string($packet->{$key} ?? null) || $packet->{$key} === '') {
                return null;
            }
        }

        return $outbound;
    }
}
