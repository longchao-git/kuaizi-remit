<?php

namespace App\Service\Remittance;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** 在私有的单请求目录内生成 PDF，订单与生成结果不进入公共文件目录。 */
final class RemittanceOrderReceiptPdf
{
    public function render(array $receipt): string
    {
        $font = base64_encode(File::get(resource_path('fonts/remit-receipt.ttf')));
        $directory = storage_path('app/private/receipt-'.Str::uuid());
        File::makeDirectory($directory, 0700, true);

        try {
            $options = new Options([
                'chroot' => $directory,
                'fontDir' => $directory,
                'fontCache' => $directory,
                'tempDir' => $directory,
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'isJavascriptEnabled' => false,
                'isFontSubsettingEnabled' => true,
            ]);
            $pdf = new Dompdf($options);
            $pdf->setPaper('A4');
            $pdf->loadHtml(view('remittance.order-receipt', compact('receipt', 'font'))->render(), 'UTF-8');
            $pdf->render();

            return $pdf->output();
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
