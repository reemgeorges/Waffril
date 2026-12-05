<?php

namespace App\Exceptions\Messaging;

use RuntimeException;

/**
 * WAFFRLI (2026-12-05) — an OTP could not be handed to the provider.
 *
 * The message is built ONLY from the provider name, the reason, the HTTP
 * status and the provider's documented error code (e.g. "InsufficientBalance"):
 * never from the request (code, phone, API key) or from free provider text.
 * It is therefore safe to log and to store in otps.last_delivery_error. It is
 * never shown to the customer: PhoneOtpService answers with its own
 * localized messages.
 */
class OtpDeliveryException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const INVALID_API_KEY = 'invalid_api_key';

    public const INSUFFICIENT_BALANCE = 'insufficient_balance';

    public const SENDER_NOT_ASSIGNED = 'sender_not_assigned';

    public const TEMPLATE_NOT_FOUND = 'template_not_found';

    public const INVALID_PHONE = 'invalid_phone';

    public const INVALID_REQUEST = 'invalid_request';

    /** The provider's per-number resend cooldown (HTTP 400 asking to wait). */
    public const COOLDOWN = 'cooldown';

    /** HTTP 429. */
    public const RATE_LIMITED = 'rate_limited';

    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public const TIMEOUT = 'timeout';

    /** Accepted (HTTP 200) but messageStatus = Failed. */
    public const MESSAGE_FAILED = 'message_failed';

    public const UNEXPECTED_RESPONSE = 'unexpected_response';

    /** Reasons that need an operator (account, key, sender, template, our request), not a user retry. */
    public const OPERATOR_REASONS = [
        self::NOT_CONFIGURED, self::INVALID_API_KEY, self::INSUFFICIENT_BALANCE,
        self::SENDER_NOT_ASSIGNED, self::TEMPLATE_NOT_FOUND, self::INVALID_REQUEST, self::UNEXPECTED_RESPONSE,
    ];

    public function __construct(
        public readonly string $provider,
        public readonly string $reason,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $messageId = null,
        public readonly ?string $providerCode = null,
    ) {
        parent::__construct(sprintf(
            '%s OTP delivery failed: %s%s%s',
            $provider,
            $reason,
            $providerCode ? " [{$providerCode}]" : '',
            $httpStatus ? " (HTTP {$httpStatus})" : '',
        ));
    }

    public function needsOperator(): bool
    {
        return in_array($this->reason, self::OPERATOR_REASONS, true);
    }
}
