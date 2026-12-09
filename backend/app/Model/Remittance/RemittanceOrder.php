<?php

namespace App\Model\Remittance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $reference
 * @property int $member_id
 * @property string|null $provider_trade_id
 * @property string|null $channel_scope
 * @property string|null $quote_reference
 * @property array|null $quote_snapshot
 * @property array|null $declaration
 * @property array|null $simulation_recipient
 * @property array|null $provider_rates
 * @property string|null $payment_request_id
 * @property string|null $payment_request_hash
 * @property string|null $payment_url
 * @property array|null $sepa_transfer
 * @property bool $white_label
 * @property int $principal_minor
 * @property string $income_code
 * @property string $outgoing_code
 * @property string $refund_code
 * @property Carbon|null $provider_checked_at
 * @property Carbon|null $provider_sync_attempted_at
 * @property Carbon $created_at
 */
#[Fillable(['quote_reference', 'reference', 'member_id', 'white_label', 'quote_snapshot', 'principal_minor', 'payment_request_id',
    'payment_request_hash', 'income_code', 'outgoing_code', 'refund_code', 'channel_scope'])]
#[Hidden(['sepa_transfer'])]
final class RemittanceOrder extends Model
{
    protected $table = 'remittance_orders';

    /** 本笔白标收款卡随建单提交，兼容原银行卡沙箱订单。 */
    public function usesBankRecipientAtCheckout(): bool
    {
        return ($this->quote_snapshot['bank_recipient_at_checkout'] ?? false) === true
            || ($this->quote_snapshot['sandbox_bank_recipient'] ?? false) === true;
    }

    /** 首次状态未确认的转账资料，须等查单核对成功后才可用于付款。 */
    public function confirmedSepaTransfer(): ?array
    {
        $transfer = $this->sepa_transfer;
        if ($transfer === null || (($transfer['requires_provider_confirmation'] ?? false) && $this->provider_checked_at === null)) {
            return null;
        }

        unset($transfer['requires_provider_confirmation']);

        return $transfer;
    }

    /** 雅本尚未确认该白标银行卡订单的可付款状态。 */
    public function checkoutAwaitingConfirmation(): bool
    {
        return $this->usesBankRecipientAtCheckout()
            && $this->income_code === '02' && $this->payment_url === null && $this->provider_checked_at === null
            && $this->confirmedSepaTransfer() === null;
    }

    protected function casts(): array
    {
        return [
            'white_label' => 'boolean',
            'principal_minor' => 'integer',
            'provider_checked_at' => 'datetime',
            'provider_sync_attempted_at' => 'datetime',
            'quote_snapshot' => 'array',
            'payment_url' => 'encrypted',
            'sepa_transfer' => 'encrypted:array',
            'declaration' => 'encrypted:array',
            'simulation_recipient' => 'encrypted:array',
            'provider_rates' => 'array',
        ];
    }
}
