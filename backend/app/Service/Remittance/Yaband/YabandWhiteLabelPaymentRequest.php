<?php

namespace App\Service\Remittance\Yaband;

/** 校验白标字段表及已配置的 Apple Pay Token 长度。 */
final class YabandWhiteLabelPaymentRequest extends YabandPaymentRequest
{
    protected const EXTRA_PAYEE_FIELDS = ['int_area_code', 'phone'];

    protected const EXTRA_PAYMENT_METHODS = ['Bank Transfer'];

    protected function applePayTokenLimit(): int
    {
        return YabandApplePayToken::configuredLimit() ?? parent::applePayTokenLimit();
    }

    /** 有效报价提供收款金额、币种和汇率，已序列化的收款 JSON 保留原字节参与签名。 */
    public function prepareQuotedFields(array $fields, array $quote): array
    {
        $expected = $this->quotedPayout($quote);
        if (is_array($fields['payee'] ?? null)) {
            $fields['payee'] += $expected;
        }
        $validated = $this->prepareFields($fields);
        $payee = json_decode($validated['payee'], true, 16, JSON_THROW_ON_ERROR);
        $canonicalRate = rtrim(rtrim($expected['exchange_rate'], '0'), '.');
        $equivalent = preg_quote($canonicalRate, '/').(str_contains($canonicalRate, '.') ? '0*' : '(?:\.0+)?');
        if ($payee['currency'] !== $expected['currency'] || $payee['amount'] !== $expected['amount']
            || ! preg_match('/\A'.$equivalent.'\z/', $payee['exchange_rate'])) {
            throw new YabandException('白标收款金额、币种或汇率与已确认报价不一致。');
        }

        return $validated;
    }

    private function quotedPayout(array $quote): array
    {
        $payout = $quote['payout_minor'] ?? null;
        $rate = $quote['rate_ten_thousandths'] ?? null;
        if (! is_int($payout) || ! is_int($rate) || $payout < 1 || $rate < 1) {
            throw new YabandException('缺少有效的白标成交报价。');
        }

        return [
            'currency' => 'CNY',
            'amount' => sprintf('%d.%02d', intdiv($payout, 100), $payout % 100),
            'exchange_rate' => sprintf('%d.%04d', intdiv($rate, 10000), $rate % 10000),
        ];
    }

    /** 固定模式名称不来自请求参数。 */
    protected function modeLabel(): string
    {
        return '白标';
    }
}
