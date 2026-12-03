<?php

namespace App\Service\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Twilio 短信渠道：调用 Messages API 发送验证码，参数全部来自 config('remit.sms.twilio')。 */
final class TwilioSmsChannel implements SmsChannel
{
    /** 未配置场景模板时的兜底正文，仍会带上验证码与有效期。 */
    private const DEFAULT_TEMPLATE = '筷子闪汇验证码：{code}，{minutes} 分钟内有效，请勿泄露给他人。';

    /** Twilio 单条短信最大 1600 字符（会按段计费），验证码消息不应接近该上限。 */
    private const MAX_BODY_LENGTH = 1600;

    /** 发送日志统一事件名，用 outcome 区分发起、成功与失败，便于按 trace_id 串联。 */
    private const LOG_EVENT = 'sms.twilio.send';

    public function send(string $mobileE164, string $code, string $scene): void
    {
        $traceId = (string) Str::uuid();
        $startedAt = microtime(true);

        if (preg_match('/^\+[1-9][0-9]{6,14}$/D', $mobileE164) !== 1) {
            $this->logFailure($traceId, $startedAt, $mobileE164, $scene, 'invalid_mobile', '手机号不符合 E.164 格式');

            throw new TwilioSmsException('手机号不符合 E.164 格式');
        }

        try {
            $config = $this->config();
            $body = $this->body($code, $scene);
        } catch (TwilioSmsException $error) {
            $this->logFailure($traceId, $startedAt, $mobileE164, $scene, 'config_error', $error->getMessage());

            throw $error;
        }

        $payload = [
            'To' => $mobileE164,
            'Body' => $body,
        ];
        if ($config['messaging_service_sid'] !== null) {
            $payload['MessagingServiceSid'] = $config['messaging_service_sid'];
            $sender = ['messaging_service_sid' => $config['messaging_service_sid']];
        } else {
            $payload['From'] = $config['from'];
            $sender = ['from' => $config['from']];
        }

        // 只记录可安全落盘的字段：用户手机号脱敏，正文（含验证码）与凭据一律不进日志。
        $context = [
            'trace_id' => $traceId,
            'mobile' => $this->mask($mobileE164),
            'scene' => $scene,
            'body_length' => mb_strlen($body),
            'auth' => $config['auth_mode'],
        ] + $sender;

        Log::info(self::LOG_EVENT, ['outcome' => 'requested'] + $context);

        try {
            // 短信不可幂等重放，因此不启用重试：失败由调用方提示用户重新获取。
            $response = Http::asForm()
                ->withBasicAuth($config['auth_username'], $config['auth_password'])
                ->acceptJson()
                ->connectTimeout($config['connect_timeout'])
                ->timeout($config['timeout'])
                ->withoutRedirecting()
                ->post($this->endpoint($config['base_url'], $config['account_sid']), $payload);
        } catch (ConnectionException $error) {
            Log::warning(self::LOG_EVENT, $context + [
                'outcome' => 'failed',
                'reason' => 'connection_error',
                'duration_ms' => $this->durationMs($startedAt),
                'error' => $error->getMessage(),
            ]);

            throw new TwilioSmsException('短信网关连接失败', null, $error);
        }

        $data = $response->json();
        $sid = is_array($data) ? ($data['sid'] ?? null) : null;
        $twilioStatus = is_array($data) ? ($data['status'] ?? null) : null;
        $upstreamCode = $this->upstreamCode($data);

        $result = $context + [
            'duration_ms' => $this->durationMs($startedAt),
            'http_status' => $response->status(),
            'sid' => is_string($sid) ? $sid : null,
            'twilio_status' => is_string($twilioStatus) ? $twilioStatus : null,
            'twilio_code' => $upstreamCode,
            'segments' => $this->segments($data),
        ];

        if (! $response->successful() || ! is_string($sid) || preg_match('/^SM[0-9a-fA-F]{32}$/D', $sid) !== 1) {
            Log::warning(self::LOG_EVENT, $result + [
                'outcome' => 'failed',
                'reason' => $response->successful() ? 'invalid_response' : 'http_error',
            ]);

            throw new TwilioSmsException('短信网关拒绝发送', $upstreamCode);
        }

        Log::info(self::LOG_EVENT, $result + ['outcome' => 'sent']);
    }

    /**
     * 读取并校验渠道配置；缺失或格式错误时立即失败，避免静默丢弃验证码。
     *
     * @return array{account_sid: string, auth_username: string, auth_password: string, auth_mode: 'api_key'|'auth_token', from: ?string, messaging_service_sid: ?string, base_url: string, connect_timeout: int, timeout: int}
     */
    private function config(): array
    {
        $accountSid = config('remit.sms.twilio.account_sid');
        if (! is_string($accountSid) || preg_match('/^AC[0-9a-fA-F]{32}$/D', $accountSid) !== 1) {
            throw new TwilioSmsException('Twilio Account SID 尚未配置');
        }

        $auth = $this->auth($accountSid);

        $from = config('remit.sms.twilio.from');
        $from = is_string($from) && $from !== '' ? $from : null;
        if ($from !== null && preg_match('/^\+[1-9][0-9]{6,14}$/D', $from) !== 1) {
            throw new TwilioSmsException('Twilio 发送号码不是 E.164 格式');
        }

        $serviceSid = config('remit.sms.twilio.messaging_service_sid');
        $serviceSid = is_string($serviceSid) && $serviceSid !== '' ? $serviceSid : null;
        if ($serviceSid !== null && preg_match('/^MG[0-9a-fA-F]{32}$/D', $serviceSid) !== 1) {
            throw new TwilioSmsException('Twilio Messaging Service SID 格式无效');
        }

        if ($from === null && $serviceSid === null) {
            throw new TwilioSmsException('Twilio 未配置发送号码或 Messaging Service');
        }

        $baseUrl = config('remit.sms.twilio.base_url');
        if (! is_string($baseUrl) || ! filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            throw new TwilioSmsException('Twilio API 地址尚未配置');
        }
        $parts = parse_url($baseUrl);
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new TwilioSmsException('Twilio API 需要 HTTPS 地址');
        }

        $connectTimeout = config('remit.sms.twilio.connect_timeout');
        $timeout = config('remit.sms.twilio.timeout');
        if (! is_int($connectTimeout) || $connectTimeout < 1 || $connectTimeout > 60
            || ! is_int($timeout) || $timeout < 1 || $timeout > 60) {
            throw new TwilioSmsException('Twilio 超时配置无效');
        }

        return [
            'account_sid' => $accountSid,
            'auth_username' => $auth['username'],
            'auth_password' => $auth['password'],
            'auth_mode' => $auth['mode'],
            'from' => $from,
            'messaging_service_sid' => $serviceSid,
            'base_url' => rtrim($baseUrl, '/'),
            'connect_timeout' => $connectTimeout,
            'timeout' => $timeout,
        ];
    }

    /**
     * 优先使用 API Key（Basic Auth 用户名为 SK 开头的 Key SID）；未配置时回退到 Account SID + Auth Token。
     *
     * @return array{username: string, password: string, mode: 'api_key'|'auth_token'}
     */
    private function auth(string $accountSid): array
    {
        $keySid = config('remit.sms.twilio.api_key_sid');
        $keySid = is_string($keySid) && $keySid !== '' ? $keySid : null;
        if ($keySid !== null && preg_match('/^SK[0-9a-fA-F]{32}$/D', $keySid) !== 1) {
            throw new TwilioSmsException('Twilio API Key SID 格式无效');
        }

        $keySecret = config('remit.sms.twilio.api_key_secret');
        $keySecret = is_string($keySecret) && $keySecret !== '' ? $keySecret : null;
        if ($keySecret !== null && (strlen($keySecret) > 128 || preg_match('/^[\x21-\x7E]+$/D', $keySecret) !== 1)) {
            throw new TwilioSmsException('Twilio API Key Secret 格式无效');
        }

        if ($keySid !== null || $keySecret !== null) {
            // 只配一半会让鉴权在运行时才失败，这里直接指出缺哪一项。
            if ($keySid === null || $keySecret === null) {
                throw new TwilioSmsException('Twilio API Key 需要同时配置 SID 和 Secret');
            }

            return ['username' => $keySid, 'password' => $keySecret, 'mode' => 'api_key'];
        }

        $authToken = config('remit.sms.twilio.auth_token');
        if (! is_string($authToken) || $authToken === '' || strlen($authToken) > 128
            || preg_match('/^[\x21-\x7E]+$/D', $authToken) !== 1) {
            throw new TwilioSmsException('Twilio 未配置 API Key 或 Auth Token');
        }

        return ['username' => $accountSid, 'password' => $authToken, 'mode' => 'auth_token'];
    }

    /** Account SID 参与路径，前面已按固定格式校验。 */
    private function endpoint(string $baseUrl, string $accountSid): string
    {
        return $baseUrl.'/2010-04-01/Accounts/'.rawurlencode($accountSid).'/Messages.json';
    }

    /** 按场景渲染正文；场景未配置时使用内置模板。 */
    private function body(string $code, string $scene): string
    {
        $templates = config('remit.sms.twilio.templates');
        $template = is_array($templates) ? ($templates[$scene] ?? null) : null;
        if (! is_string($template) || trim($template) === '') {
            $template = self::DEFAULT_TEMPLATE;
        } elseif (! str_contains($template, '{code}')) {
            // 漏掉占位符会让用户收到一条没有验证码的短信，按配置错误直接失败。
            throw new TwilioSmsException('短信模板缺少 {code} 占位符');
        }

        $ttl = max(1, (int) config('remit.sms.code_ttl', 300));
        $body = strtr($template, [
            '{code}' => $code,
            '{minutes}' => (string) max(1, (int) ceil($ttl / 60)),
            '{scene}' => $scene,
        ]);
        if (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            throw new TwilioSmsException('短信正文超长');
        }

        return $body;
    }

    /** 请求前的确定性失败（手机号、配置），同样写入结果日志便于排查。 */
    private function logFailure(string $traceId, float $startedAt, string $mobile, string $scene, string $reason, string $error): void
    {
        Log::warning(self::LOG_EVENT, [
            'outcome' => 'failed',
            'reason' => $reason,
            'trace_id' => $traceId,
            'mobile' => $this->mask($mobile),
            'scene' => $scene,
            'duration_ms' => $this->durationMs($startedAt),
            'error' => $error,
        ]);
    }

    private function durationMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    /** Twilio 错误码是稳定数值，可安全进入日志；响应原文不落盘。 */
    private function upstreamCode(mixed $body): ?int
    {
        $code = is_array($body) ? ($body['code'] ?? null) : null;

        if (is_int($code)) {
            return $code;
        }

        return is_string($code) && ctype_digit($code) ? (int) $code : null;
    }

    /** Twilio 的 num_segments 是字符串；解析失败按未知处理。 */
    private function segments(mixed $body): ?int
    {
        $value = is_array($body) ? ($body['num_segments'] ?? null) : null;

        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    private function mask(string $mobile): string
    {
        return strlen($mobile) > 5
            ? substr($mobile, 0, 3).'****'.substr($mobile, -2)
            : '****';
    }
}
