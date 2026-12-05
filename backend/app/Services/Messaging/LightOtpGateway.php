<?php

namespace App\Services\Messaging;

use App\Contracts\Messaging\OtpCodeGateway;
use App\Contracts\Messaging\TextMessageGateway;
use App\Exceptions\Messaging\OtpDeliveryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * WAFFRLI (2026-12-05) — OTP delivery over WhatsApp through LightOTP
 * (https://lightotp.com/ar/docs/otp-messages).
 *
 *   POST {LIGHTOTP_BASE_URL}/SendMessage
 *     X-Api-Key: {LIGHTOTP_API_KEY}     (server environment only)
 *     Accept-Language: en               (language of ERROR messages only)
 *     {"otpCode", "toPhoneE164", "languageCode", "idempotencyKey"}
 *   200 {"id": "<uuid>", "messageStatus": "Pending|Sent|Delivered|Read|Failed|Deleted"}
 *   4xx/5xx {"errorMessage": "<documented code>"}
 *
 *   POST {LIGHTOTP_BASE_URL}/CheckMessageStatus  {"id"}   (diagnostics only)
 *
 * LightOTP only DELIVERS the code Laravel generated; it never verifies what
 * the user types. "Pending"/"Sent" mean accepted, not delivered. "Failed" is
 * a failed send even with HTTP 200.
 *
 * Idempotency: a timeout, connection error or 5xx is retried with the SAME
 * idempotencyKey and the SAME payload, so LightOTP answers with the original
 * message instead of sending (and billing) again. A new OTP always gets a new
 * key (PhoneOtpService). 400/404/429 are never retried here.
 *
 * Errors are matched on the documented `errorMessage` codes exactly. Nothing
 * secret is logged or put in exceptions: not the code, not the key, not the
 * phone, not free provider text.
 *
 * Tests use Http::fake(); no test reaches the real service.
 */
class LightOtpGateway implements OtpCodeGateway, TextMessageGateway
{
    public const PROVIDER = 'lightotp';

    /** Statuses documented by LightOTP. */
    public const STATUSES = ['Pending', 'Sent', 'Delivered', 'Read', 'Failed', 'Deleted'];

    /** Documented errorMessage codes => our reason. */
    public const ERROR_CODES = [
        'ApiKeyIsRequired' => OtpDeliveryException::INVALID_API_KEY,
        'ApiKeyNotFound' => OtpDeliveryException::INVALID_API_KEY,
        'ApiKeyExpired' => OtpDeliveryException::INVALID_API_KEY,
        'OTPCodeIsRequired' => OtpDeliveryException::INVALID_REQUEST,
        'OTPCodeLengthMustBeLessThanOrEqualTo8' => OtpDeliveryException::INVALID_REQUEST,
        'OTPCodeMustContainOnlyLettersOrDigits' => OtpDeliveryException::INVALID_REQUEST,
        'DestinationPhoneNumberIsRequired' => OtpDeliveryException::INVALID_REQUEST,
        'PhoneNumberCanNotBeEmpty' => OtpDeliveryException::INVALID_REQUEST,
        'InvalidphoneNumber' => OtpDeliveryException::INVALID_PHONE,
        'InsufficientBalance' => OtpDeliveryException::INSUFFICIENT_BALANCE,
        'SenderNumberNotFound' => OtpDeliveryException::SENDER_NOT_ASSIGNED,
        'TemplateNotFound' => OtpDeliveryException::TEMPLATE_NOT_FOUND,
        'InternalServerError' => OtpDeliveryException::PROVIDER_UNAVAILABLE,
    ];

    public function sendOtpCode(string $phoneE164, string $code, string $idempotencyKey): OtpDispatch
    {
        $config = $this->config();
        // Validate locally what LightOTP would reject, so a bad request is never sent (or billed).
        if (! preg_match('/^[A-Za-z0-9]{1,8}$/', $code)) {
            throw new OtpDeliveryException(self::PROVIDER, OtpDeliveryException::INVALID_REQUEST);
        }
        if (! preg_match('/^\+[1-9]\d{6,14}$/', $phoneE164)) {
            throw new OtpDeliveryException(self::PROVIDER, OtpDeliveryException::INVALID_PHONE);
        }
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $idempotencyKey)) {
            throw new OtpDeliveryException(self::PROVIDER, OtpDeliveryException::INVALID_REQUEST);
        }

        // Built once: every retry sends exactly the same body and key.
        $payload = [
            'otpCode' => $code,
            'toPhoneE164' => $phoneE164,
            'languageCode' => $this->messageLanguage((string) $config['language']),
            'idempotencyKey' => $idempotencyKey,
        ];

        $retries = max(0, min(3, (int) $config['retries']));
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                $response = $this->client($config)->post($config['base_url'].'/SendMessage', $payload);
            } catch (ConnectionException) {
                if ($attempt <= $retries) {
                    $this->pause($attempt);

                    continue;
                }
                $this->report(OtpDeliveryException::TIMEOUT, null, null, $attempt);
                throw new OtpDeliveryException(self::PROVIDER, OtpDeliveryException::TIMEOUT);
            }

            if ($response->serverError() && $attempt <= $retries) {
                $this->pause($attempt);

                continue;
            }

            return $this->interpretSend($response, $attempt);
        }
    }

    /**
     * Diagnostics only (operators): the delivery state of one message. Never
     * used to verify a user's code. The phone is masked; failure fields are
     * the provider's own descriptions of the delivery failure.
     *
     * @return array{id: ?string, messageStatus: ?string, toPhone: ?string, createdAt: ?string, failureCode: ?string, failureTitle: ?string, failureReason: ?string, failedAt: ?string}
     */
    public function checkMessageStatus(string $messageId): array
    {
        $config = $this->config();
        if (! preg_match('/^[A-Za-z0-9-]{1,100}$/', $messageId)) {
            throw new OtpDeliveryException(self::PROVIDER, OtpDeliveryException::INVALID_REQUEST);
        }

        try {
            $response = $this->client($config)->post($config['base_url'].'/CheckMessageStatus', ['id' => $messageId]);
        } catch (ConnectionException) {
            throw new OtpDeliveryException(self::PROVIDER, OtpDeliveryException::TIMEOUT);
        }

        $body = $this->json($response);
        if (! $response->successful()) {
            [$reason, $code] = $this->classify($response->status(), $body);
            throw new OtpDeliveryException(self::PROVIDER, $reason, $response->status(), null, $messageId, $code);
        }

        $field = fn (string $key): ?string => isset($body[$key]) && is_scalar($body[$key]) && (string) $body[$key] !== ''
            ? mb_substr((string) $body[$key], 0, 300)
            : null;

        return [
            'id' => $field('id'),
            'messageStatus' => $field('messageStatus'),
            'toPhone' => self::maskPhone($field('toPhoneE164')),
            'createdAt' => $field('createdAt'),
            'failureCode' => $field('failureCode'),
            'failureTitle' => $field('failureTitle'),
            'failureReason' => $field('failureReason'),
            'failedAt' => $field('failedAt'),
        ];
    }

    /** LightOTP sends OTP templates only; free text is not supported. */
    public function send(string $channel, string $phone, string $message): void
    {
        throw new RuntimeException('LightOTP delivers one-time codes only; use OtpCodeGateway::sendOtpCode().');
    }

    public function name(): string
    {
        return self::PROVIDER;
    }

    /** "+963938764750" -> "+963*****4750" */
    public static function maskPhone(?string $phone): ?string
    {
        if ($phone === null || strlen($phone) < 8) {
            return $phone === null ? null : '***';
        }

        return substr($phone, 0, 4).str_repeat('*', strlen($phone) - 8).substr($phone, -4);
    }

    protected function interpretSend(Response $response, int $attempt): OtpDispatch
    {
        $status = $response->status();
        $body = $this->json($response);

        if ($response->successful()) {
            $messageId = $this->scalar($body, 'id');
            $messageStatus = $this->scalar($body, 'messageStatus');
            if ($messageStatus !== null && strcasecmp($messageStatus, 'Failed') === 0) {
                $this->report(OtpDeliveryException::MESSAGE_FAILED, $status, null, $attempt, $messageId, $messageStatus);
                throw new OtpDeliveryException(self::PROVIDER, OtpDeliveryException::MESSAGE_FAILED, $status, null, $messageId);
            }
            if ($messageId === null || $messageStatus === null) {
                // HTTP 200 is an accepted (possibly billed) send; keep it and flag it.
                Log::warning('[otp] lightotp answered 200 without id or messageStatus', ['http_status' => $status, 'message_id' => $messageId]);
            } elseif (! in_array($messageStatus, self::STATUSES, true)) {
                Log::warning('[otp] lightotp answered an undocumented messageStatus', ['message_id' => $messageId, 'message_status' => mb_substr($messageStatus, 0, 32)]);
            }
            Log::info('[otp] lightotp accepted', ['message_id' => $messageId, 'message_status' => $messageStatus, 'attempts' => $attempt]);

            return new OtpDispatch(self::PROVIDER, TextMessageGateway::CHANNEL_WHATSAPP, $messageId, $messageStatus);
        }

        [$reason, $code] = $this->classify($status, $body);
        $retryAfter = match ($reason) {
            OtpDeliveryException::RATE_LIMITED => $this->retryAfterHeader($response),
            OtpDeliveryException::COOLDOWN => $this->waitSeconds((string) ($body['errorMessage'] ?? '')),
            default => null,
        };
        $this->report($reason, $status, $code, $attempt);

        throw new OtpDeliveryException(self::PROVIDER, $reason, $status, $retryAfter, null, $code);
    }

    /**
     * Exact match on the documented errorMessage codes. A 400 with any other
     * message that asks to wait is the per-number cooldown. The free text is
     * never returned: only a documented code (or null).
     *
     * @return array{0: string, 1: ?string} [reason, documented code]
     */
    protected function classify(int $status, array $body): array
    {
        $message = is_string($body['errorMessage'] ?? null) ? trim($body['errorMessage']) : '';

        if (isset(self::ERROR_CODES[$message])) {
            return [self::ERROR_CODES[$message], $message];
        }
        if ($status === 429) {
            return [OtpDeliveryException::RATE_LIMITED, null];
        }
        if ($status >= 500) {
            return [OtpDeliveryException::PROVIDER_UNAVAILABLE, null];
        }
        if ($status === 400 && $message !== '' && $this->looksLikeCooldown($message)) {
            return [OtpDeliveryException::COOLDOWN, null];
        }

        return [OtpDeliveryException::UNEXPECTED_RESPONSE, null];
    }

    protected function looksLikeCooldown(string $message): bool
    {
        return preg_match('/wait|again|after|later|cooldown|seconds?|minutes?|hours?|\d{1,2}:\d{2}|انتظ|بعد|ثاني|دقيق|ساع/iu', $message) === 1;
    }

    /** Remaining wait from the cooldown message: "00:01:30", "90 seconds", "2 minutes", "1 hour" ... (null if unknown). */
    protected function waitSeconds(string $message): ?int
    {
        if (preg_match('/(\d{1,2}):(\d{2}):(\d{2})/', $message, $m)) {
            return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
        }
        if (preg_match('/\b(\d{1,2}):(\d{2})\b/', $message, $m)) {
            return (int) $m[1] * 60 + (int) $m[2];
        }
        $total = 0;
        $units = ['h' => '(?:hours?|hrs?|ساعة|ساعات)', 'm' => '(?:minutes?|mins?|دقيقة|دقائق)', 's' => '(?:seconds?|secs?|ثانية|ثوان|ثواني)'];
        foreach (['h' => 3600, 'm' => 60, 's' => 1] as $unit => $factor) {
            if (preg_match('/(\d+(?:\.\d+)?)\s*'.$units[$unit].'/iu', $message, $m)) {
                $total += (int) ceil((float) $m[1] * $factor);
            }
        }
        if ($total > 0) {
            return min($total, 6 * 3600);
        }

        return preg_match('/\b(\d{1,5})\b/', $message, $m) ? min((int) $m[1], 6 * 3600) : null;
    }

    protected function report(string $reason, ?int $status, ?string $code, int $attempts, ?string $messageId = null, ?string $messageStatus = null): void
    {
        $level = in_array($reason, OtpDeliveryException::OPERATOR_REASONS, true) ? 'critical' : 'warning';
        Log::log($level, '[otp] lightotp delivery failed', array_filter([
            'reason' => $reason,
            'provider_code' => $code,
            'http_status' => $status,
            'attempts' => $attempts,
            'message_id' => $messageId,
            'message_status' => $messageStatus,
        ], fn ($v) => $v !== null));
    }

    /** @return array{base_url: string, api_key: string, language: string, error_language: string, connect_timeout: int, timeout: int, retries: int} */
    protected function config(): array
    {
        $config = (array) config('waffrli.messaging.lightotp', []);
        $apiKey = (string) ($config['api_key'] ?? '');
        $baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        if ($apiKey === '' || ! str_starts_with($baseUrl, 'https://')) {
            $this->report(OtpDeliveryException::NOT_CONFIGURED, null, null, 0);
            throw new OtpDeliveryException(self::PROVIDER, OtpDeliveryException::NOT_CONFIGURED);
        }

        return [
            'base_url' => $baseUrl,
            'api_key' => $apiKey,
            'language' => (string) ($config['language'] ?? 'ar'),
            'error_language' => in_array($config['error_language'] ?? 'en', ['ar', 'en'], true) ? (string) $config['error_language'] : 'en',
            'connect_timeout' => max(1, (int) ($config['connect_timeout'] ?? 5)),
            'timeout' => max(1, (int) ($config['timeout'] ?? 8)),
            'retries' => (int) ($config['retries'] ?? 1),
        ];
    }

    protected function client(array $config): PendingRequest
    {
        return Http::withHeaders([
            'X-Api-Key' => $config['api_key'],
            'Accept-Language' => $config['error_language'],
        ])
            ->acceptJson()
            ->asJson()
            ->connectTimeout($config['connect_timeout'])
            ->timeout($config['timeout']);
    }

    /** Language of the WhatsApp message: ar | en, or the request's locale when "auto". */
    protected function messageLanguage(string $configured): string
    {
        $language = $configured === 'auto' ? app()->getLocale() : $configured;

        return in_array($language, ['ar', 'en'], true) ? $language : 'ar';
    }

    protected function pause(int $attempt): void
    {
        $ms = (int) config('waffrli.messaging.lightotp.retry_delay_ms', 300);
        if ($ms > 0) {
            usleep(min(2000, $ms * $attempt) * 1000);
        }
    }

    protected function retryAfterHeader(Response $response): ?int
    {
        $value = $response->header('Retry-After');

        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    /** @return array<string, mixed> */
    protected function json(Response $response): array
    {
        try {
            $decoded = $response->json();
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    protected function scalar(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, 100) : null;
    }
}
