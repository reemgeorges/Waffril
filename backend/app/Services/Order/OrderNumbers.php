<?php

namespace App\Services\Order;

use App\Models\Order;

/**
 * WAFFRLI (2027-01-06) — public order references: WF and random digits
 * (WF583921), never a count of the orders.
 *
 * A reference is only a candidate until the order is saved: the unique index
 * uq_orders_number decides, and the checkout (CheckoutService) asks for
 * another one when two checkouts drew the same digits at the same time.
 *
 * References begin with six digits. Every few failed tries one digit is
 * added, so the references grow by themselves once six digits run short.
 *
 * References given before (WF000125, WF7K3QXM, WF261110-8RSIEC) stay as they
 * are. The table `order_numbers` of 2027-01-05 is not used any more; it stays
 * so that the release before this one can still be started.
 */
class OrderNumbers
{
    public const PREFIX = 'WF';

    public const DIGITS = 6;

    /** How many references a checkout tries before it gives up (the last ones have ten digits). */
    public const ATTEMPTS = 20;

    private const TRIES_PER_LENGTH = 4;

    /** An unused reference for try number $attempt (from 0), or null when the drawn one is taken. */
    public function candidate(int $attempt): ?string
    {
        $number = self::PREFIX.$this->digits(self::DIGITS + intdiv($attempt, self::TRIES_PER_LENGTH));

        return Order::query()->where('order_number', $number)->exists() ? null : $number;
    }

    /** $length random digits; the first is never 0. */
    protected function digits(int $length): string
    {
        return (string) random_int(10 ** ($length - 1), 10 ** $length - 1);
    }
}
