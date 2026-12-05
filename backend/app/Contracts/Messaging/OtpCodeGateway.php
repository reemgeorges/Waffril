<?php

namespace App\Contracts\Messaging;

use App\Services\Messaging\OtpDispatch;

/**
 * WAFFRLI (2026-12-05) — a provider that delivers a one-time code itself
 * (it renders its own approved template), instead of a free-text message.
 *
 * The provider only DELIVERS the code. Laravel generates, stores (hashed),
 * expires, rate-limits and verifies it; no provider endpoint is ever used to
 * check what a user typed.
 *
 * Implementations must:
 *  - throw App\Exceptions\Messaging\OtpDeliveryException on any failure,
 *    including an accepted request whose status is already "failed";
 *  - never put the code or credentials in exception messages or logs;
 *  - reuse $idempotencyKey for every retry of the same send so a retry can
 *    never be billed twice.
 */
interface OtpCodeGateway
{
    public function sendOtpCode(string $phoneE164, string $code, string $idempotencyKey): OtpDispatch;
}
