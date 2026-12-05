<?php

namespace App\Services\Messaging;

/**
 * WAFFRLI (2026-12-05) — what a provider said when it ACCEPTED an OTP send.
 *
 * Acceptance is not delivery: a status such as "Pending" or "Sent" only means
 * the provider took the message. It is kept for tracking, never shown to the
 * user as "delivered".
 */
final class OtpDispatch
{
    public function __construct(
        public readonly string $provider,
        public readonly string $channel,
        public readonly ?string $messageId,
        public readonly ?string $status,
    ) {}
}
