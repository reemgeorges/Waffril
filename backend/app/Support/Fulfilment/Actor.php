<?php

namespace App\Support\Fulfilment;

use App\Models\Admin;
use App\Models\Driver;
use App\Models\StoreAccount;

/** WAFFRLI (2026-12-26, phase 6) — who did something to an order's fulfilment. */
final class Actor
{
    private function __construct(public readonly string $type, public readonly ?int $id) {}

    public static function store(StoreAccount $account): self
    {
        return new self('store', (int) $account->getKey());
    }

    public static function admin(Admin $admin): self
    {
        return new self('admin', (int) $admin->getKey());
    }

    public static function driver(Driver $driver): self
    {
        return new self('driver', (int) $driver->getKey());
    }

    public static function of(string $type, ?int $id): self
    {
        return new self($type, $id);
    }

    public static function system(): self
    {
        return new self('system', null);
    }

    public function is(?string $type, int|string|null $id): bool
    {
        return $this->type === $type && $this->id === ($id === null ? null : (int) $id);
    }
}
