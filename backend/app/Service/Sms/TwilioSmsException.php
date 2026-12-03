<?php

namespace App\Service\Sms;

use RuntimeException;
use Throwable;

/**
 * Twilio 渠道的固定错误信息。
 *
 * 只保留 Twilio 数值错误码，不保存响应原文：Twilio 的错误消息可能包含手机号等隐私。
 */
final class TwilioSmsException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $upstreamCode = null, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
