<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * WAFFRLI (2026-10-31) — a business rule refused an operation (e.g. an
 * illegal order transition, a refund above the collectable amount). The
 * message is safe to show to admins/API clients. GeneralTrait renders it
 * in the API envelope with getStatus(); Filament actions show it as a
 * danger notification.
 */
class BusinessRuleException extends RuntimeException
{
    /**
     * @param  ?int  $retryAfter  seconds until a retry can succeed (429 answers): sent as `retry_after` in the
     *                            envelope and as the Retry-After HTTP header
     * @param  ?string  $retryAfterSource  where the wait comes from (see PhoneOtpService::SOURCE_*)
     * @param  ?string  $errorCode  2026-12-24 (phase 5): stable machine-readable reason (snake_case), sent as
     *                              the optional `error_code` key next to the unchanged envelope; clients never
     *                              need to parse the localized `error` text
     * @param  ?array  $current  2026-12-26 (phase 6): the authoritative current state, sent as `data` of a
     *                           conflict answer (null as before when not given), so a client holding an old
     *                           screen can refresh without another request
     */
    public function __construct(string $message, protected int $status = 422, public readonly ?int $retryAfter = null, public readonly ?string $retryAfterSource = null, public readonly ?string $errorCode = null, public readonly ?array $current = null)
    {
        parent::__construct($message);
    }

    public function getStatus(): int
    {
        return $this->status;
    }
}
