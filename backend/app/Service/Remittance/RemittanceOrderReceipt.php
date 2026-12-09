<?php

namespace App\Service\Remittance;

use App\Model\Remittance\RemittanceOrder;
use DateTimeInterface;

/** App 与 PDF 共用已核实下发状态和订单快照中的凭证字段。 */
final class RemittanceOrderReceipt
{
    public const TITLE = '筷子闪汇汇款凭证';

    public static function available(RemittanceOrder $order): bool
    {
        return ! RemittanceChannels::isSimulated($order->channel_scope ?? '')
            && filled($order->provider_trade_id) && $order->provider_checked_at !== null
            && $order->income_code === '00' && $order->outgoing_code === '05' && $order->refund_code === '00';
    }

    /** @return array{reference: string, title: string, status: string, fields: array<string, string>} */
    public static function present(RemittanceOrder $order): array
    {
        $quote = $order->quote_snapshot ?? [];
        $confirmedRate = $order->provider_rates['payee_exchange_rate'] ?? null;
        $rate = $quote['rate_ten_thousandths'] ?? null;
        $quotedRate = is_int($rate) && $rate > 0 ? sprintf('%d.%04d', intdiv($rate, 10000), $rate % 10000) : null;
        $exchangeRate = $confirmedRate ?? $quotedRate;

        return [
            'reference' => $order->reference,
            'title' => self::TITLE,
            'status' => '已下发',
            'fields' => array_filter([
                '订单编号' => $order->reference,
                '下单时间' => self::date($order->created_at),
                '状态确认时间' => self::date($order->provider_checked_at),
                '汇款金额' => self::euro($order->principal_minor),
                '汇款手续费' => self::euro($quote['base_fee_minor'] ?? null),
                '付款通道费' => self::euro($quote['channel_fee_minor'] ?? null),
                '优惠减免' => self::euro($quote['discount_minor'] ?? null),
                '合计应付' => self::euro($quote['total_payable_minor'] ?? null),
                ($confirmedRate === null ? '报价汇率' : '使用汇率') => $exchangeRate === null ? null : '1 EUR = '.$exchangeRate.' CNY',
                '付款方式' => match ($quote['payment_method'] ?? null) {
                    'sepa' => 'SEPA 银行转账',
                    'card' => '借记卡 / 信用卡',
                    'applePay' => 'Apple Pay',
                    'ideal' => 'iDEAL',
                    default => null,
                },
                '收款方式' => match ($quote['payout_method'] ?? null) {
                    'bank' => '银行卡收款',
                    'wechat' => '微信收款',
                    default => null,
                },
            ], static fn (?string $value): bool => $value !== null),
        ];
    }

    private static function date(DateTimeInterface $date): string
    {
        return \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('Europe/Madrid'))->format('Y-m-d H:i T');
    }

    private static function euro(mixed $minor): ?string
    {
        if (! is_int($minor) || $minor < 0) {
            return null;
        }

        return sprintf('EUR %d.%02d', intdiv($minor, 100), $minor % 100);
    }
}
