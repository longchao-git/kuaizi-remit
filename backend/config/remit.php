<?php

return [
    'channel' => env('REMIT_CHANNEL', 'yaband'),
    'local_scenario' => env('REMIT_LOCAL_SCENARIO', 'pending'),
    'local_full_app_testing' => env('REMIT_LOCAL_FULL_APP_TESTING', false),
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
        'real_login_enabled' => env('REMIT_REAL_SMS_LOGIN_ENABLED', false),
        'channel' => env('REMIT_SMS_CHANNEL', 'log'),
        'code_ttl' => (int) env('REMIT_SMS_CODE_TTL', 300),
        'max_attempts' => (int) env('REMIT_SMS_MAX_ATTEMPTS', 5),
        'test_autofill' => env('REMIT_SMS_TEST_AUTOFILL', false),
        'apk_autofill_mobile' => env('REMIT_APK_SMS_AUTOFILL_MOBILE'),
        // channel=twilio 时生效；From 与 MessagingServiceSid 至少配置一个。
        'twilio' => [
            'account_sid' => env('TWILIO_ACCOUNT_SID'),
            // 推荐使用 API Key 鉴权（Basic Auth: API Key SID + Secret）。
            'api_key_sid' => env('TWILIO_API_KEY_SID'),
            'api_key_secret' => env('TWILIO_API_KEY_SECRET'),
            // 兼容旧配置：未配置 API Key 时回退到 Account SID + Auth Token。
            'auth_token' => env('TWILIO_AUTH_TOKEN'),
            'from' => env('TWILIO_FROM'),
            'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
            'base_url' => env('TWILIO_BASE_URL', 'https://api.twilio.com'),
            'connect_timeout' => (int) env('TWILIO_CONNECT_TIMEOUT', 5),
            'timeout' => (int) env('TWILIO_TIMEOUT', 10),
            // 按场景配置短信正文，可用 {code}、{minutes}、{scene} 占位符；留空使用内置模板。
            'templates' => [
                'login' => env('TWILIO_SMS_TEMPLATE_LOGIN'),
            ],
        ],
    ],
];
