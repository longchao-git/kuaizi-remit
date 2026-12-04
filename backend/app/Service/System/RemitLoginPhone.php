<?php

namespace App\Service\System;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/** 会员短信登录仅接受欧元区成员国和中国大陆的规范手机号码。 */
final class RemitLoginPhone
{
    private const REGIONS = [
        'AT', 'BE', 'BG', 'CY', 'DE', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PT', 'SI', 'SK', 'CN',
    ];

    /** 仅接受规范 E.164，避免同一个号码出现多个验证码和限流键。 */
    public static function parse(string $value): ?PhoneNumber
    {
        if (preg_match('/^\+[1-9][0-9]{6,14}$/D', $value) !== 1) {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();
        try {
            $phone = $util->parse($value, null);
        } catch (NumberParseException) {
            return null;
        }

        if (! in_array($util->getRegionCodeForNumber($phone), self::REGIONS, true)
            || ! $util->isValidNumber($phone)
            || $util->format($phone, PhoneNumberFormat::E164) !== $value
            || ! in_array($util->getNumberType($phone), [PhoneNumberType::MOBILE, PhoneNumberType::FIXED_LINE_OR_MOBILE], true)) {
            return null;
        }

        return $phone;
    }
}
