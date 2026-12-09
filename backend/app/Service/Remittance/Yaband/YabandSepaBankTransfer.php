<?php

namespace App\Service\Remittance\Yaband;

/** 从已核对归属的雅本 KYC 用户资料提取本单汇入信息。 */
final class YabandSepaBankTransfer
{
    public static function isEnabled(): bool
    {
        return config('yaband_remit.sepa_checkout_enabled') === true && self::timeoutMinutes() !== null;
    }

    public static function timeoutMinutes(): ?int
    {
        return filter_var(config('yaband_remit.sepa_payment_timeout_minutes'), FILTER_VALIDATE_INT, [
            'flags' => FILTER_NULL_ON_FAILURE,
            'options' => ['min_range' => 1, 'max_range' => 1440],
        ]);
    }

    /** @return array{beneficiary: string, iban: string}|null */
    public static function instructions(array $user): ?array
    {
        if (! self::isEnabled() || ! is_string($user['bank_account'] ?? null)) {
            return null;
        }
        $iban = strtoupper(str_replace(' ', '', trim($user['bank_account'])));
        if (! self::validIban($iban)) {
            return null;
        }
        $first = self::validName($user['first_name'] ?? null);
        $last = self::validName($user['last_name'] ?? null);
        $beneficiary = $first !== null && $last !== null ? self::validName($first.' '.$last) : null;

        return $beneficiary === null ? null : ['beneficiary' => $beneficiary, 'iban' => $iban];
    }

    private static function validName(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 200 || trim($value) === '' || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            return null;
        }

        return trim($value);
    }

    private static function validIban(string $iban): bool
    {
        if (! preg_match('/\A[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}\z/', $iban)) {
            return false;
        }

        $rotated = substr($iban, 4).substr($iban, 0, 4);
        $remainder = 0;
        foreach (str_split($rotated) as $character) {
            $remainder = ctype_digit($character)
                ? ($remainder * 10 + (int) $character) % 97
                : ($remainder * 100 + ord($character) - 55) % 97;
        }

        return $remainder === 1;
    }
}
