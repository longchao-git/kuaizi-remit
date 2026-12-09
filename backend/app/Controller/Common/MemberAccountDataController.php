<?php

namespace App\Controller\Common;

use App\Repository\Remittance\RemittanceOrderRepository;
use App\Service\Remittance\RemittanceChannels;
use App\Service\System\TestSmsLogin;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MemberAccountDataController
{
    public function __construct(private RemittanceOrderRepository $orders, private TestSmsLogin $testLogin) {}

    public function download(Request $request): StreamedResponse
    {
        $member = $request->user();
        $scope = $this->testLogin->isDedicatedMember($member) ? RemittanceChannels::TEST_SMS : null;
        $orders = $this->orders->forMemberExport((int) $member->getKey(), $scope);
        $account = [
            'name' => $member->name,
            'masked_phone' => $member->maskedPhone(),
            'created_at' => $member->created_at?->toISOString(),
        ];

        return response()->streamDownload(function () use ($account, $orders): void {
            $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
            echo '{"account":'.json_encode($account, $flags).',"orders":[';
            $separator = '';
            foreach ($orders as $order) {
                echo $separator.json_encode([
                    'reference' => $order->reference,
                    'principal_minor' => $order->principal_minor,
                    'currency' => 'EUR',
                    'payment_method' => $order->quote_snapshot['payment_method'] ?? null,
                    'payout_method' => $order->quote_snapshot['payout_method'] ?? null,
                    'income_code' => $order->income_code,
                    'outgoing_code' => $order->outgoing_code,
                    'refund_code' => $order->refund_code,
                    'created_at' => $order->created_at?->toISOString(),
                ], $flags);
                $separator = ',';
            }
            echo ']}';
        }, 'kuaizi-remit-personal-data.json', [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
