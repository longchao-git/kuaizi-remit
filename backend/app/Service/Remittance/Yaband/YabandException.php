<?php

namespace App\Service\Remittance\Yaband;

use RuntimeException;

/** 固定错误信息可进入日志。上游响应可能包含身份或支付信息。 */
final class YabandException extends RuntimeException
{
    /** 保留已知接口路径和数值状态，消息不保存上游原文或凭据。 */
    public function __construct(
        string $message,
        public readonly ?int $upstreamCode = null,
        public readonly ?string $upstreamPath = null,
        public readonly bool $explicitRejection = false,
        public readonly ?int $upstreamHttpStatus = null,
    ) {
        parent::__construct($message);
    }
}
