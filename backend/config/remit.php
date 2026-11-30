<?php

return [
    'channel' => env('REMIT_CHANNEL', 'yaband'),
    'local_scenario' => env('REMIT_LOCAL_SCENARIO', 'pending'),
    'phone_lookup_key' => env('REMIT_PHONE_LOOKUP_KEY'),
    'require_device_signatures' => env('REMIT_REQUIRE_DEVICE_SIGNATURES', false),
    'platform_admin_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('REMIT_PLATFORM_ADMIN_EMAILS', '')),
    ))),
    'local_login_email' => env('REMIT_LOCAL_LOGIN_EMAIL'),
    'local_rate_ten_thousandths' => env('REMIT_LOCAL_RATE_TEN_THOUSANDTHS'),
    'local_sms_login' => env('REMIT_LOCAL_SMS_LOGIN', false),
    'test_sms_login' => [
        'enabled' => env('REMIT_TEST_SMS_LOGIN_ENABLED', false),
        'simulation_enabled' => env('REMIT_TEST_SMS_SIMULATION_ENABLED', false),
        'mobile' => env('REMIT_TEST_SMS_LOGIN_MOBILE'),
        'code' => env('REMIT_TEST_SMS_LOGIN_CODE'),
    ],
    'sms' => [
        'channel' => env('REMIT_SMS_CHANNEL', 'log'),
        'code_ttl' => (int) env('REMIT_SMS_CODE_TTL', 300),
        'max_attempts' => (int) env('REMIT_SMS_MAX_ATTEMPTS', 5),
        'test_autofill' => env('REMIT_SMS_TEST_AUTOFILL', false),
    ],
];
