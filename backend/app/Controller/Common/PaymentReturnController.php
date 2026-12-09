<?php

namespace App\Controller\Common;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

final class PaymentReturnController
{
    public function __invoke(Request $request): Response
    {
        $order = $request->query()['order'] ?? null;
        $nonce = bin2hex(random_bytes(16));
        $appLink = is_string($order) && Str::isUuid($order)
            ? 'kuaiziremit://payment/return?order='.strtolower($order).'&attempt='.$nonce
            : null;

        return response()->view('remittance.payment-return', compact('appLink', 'nonce'), 200, [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        ]);
    }
}
