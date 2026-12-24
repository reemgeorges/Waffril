<?php

namespace App\Enums;

/**
 * WAFFRLI (2026-12-26, phase 6) — internal preparation state of an approved
 * order. Never shown to customers; orders.status stays the public lifecycle.
 * Transitions: App\Services\Fulfilment\FulfilmentService (documented in
 * docs/waffrli/store-application.md). Deadline expiry and lateness are
 * derived conditions, not states.
 */
enum FulfilmentState: string
{
    /** Approved by an administrator, waiting for the store application's confirmation (order still `pending`). */
    case AwaitingStore = 'awaiting_store';
    /** The store refused to confirm; waiting for an administrator (order still `pending`). */
    case Issue = 'issue';
    case Preparing = 'preparing';
    case Ready = 'ready';
    /** The driver collected the order (terminal). */
    case Collected = 'collected';
    /** The order was cancelled (terminal). */
    case Cancelled = 'cancelled';

    public function label(?string $locale = null): string
    {
        return __('fulfilment.states.'.$this->value, [], $locale);
    }

    public function color(): string
    {
        return match ($this) {
            self::AwaitingStore => 'warning',
            self::Issue => 'danger',
            self::Preparing => 'info',
            self::Ready => 'success',
            self::Collected => 'transit',
            self::Cancelled => 'gray',
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Collected, self::Cancelled], true);
    }

    public function isConfirmed(): bool
    {
        return in_array($this, [self::Preparing, self::Ready], true);
    }

    /** @return list<string> */
    public static function open(): array
    {
        return [self::AwaitingStore->value, self::Issue->value, self::Preparing->value, self::Ready->value];
    }
}
