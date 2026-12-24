<?php

namespace App\Services\StoreApp;

use App\Models\StoreAccount;

/**
 * WAFFRLI (2026-12-26, phase 6) — the result of provisioning or resetting a
 * store account, for immediate one-time delivery. Never serialize, log,
 * cache or store it (serialization is refused).
 */
final class ProvisionedCredentials
{
    public function __construct(
        public readonly StoreAccount $account,
        #[\SensitiveParameter] public readonly ?string $temporaryPassword,
        #[\SensitiveParameter] public readonly ?string $pdf,
        /** false when the request was a retry: the existing account, without credentials. */
        public readonly bool $created = true,
    ) {}

    public function filename(): string
    {
        return 'waffrli-store-'.$this->account->username.'.pdf';
    }

    public function __serialize(): array
    {
        throw new \LogicException('Store credentials cannot be serialized.');
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['account' => $this->account->getKey(), 'created' => $this->created];
    }
}
