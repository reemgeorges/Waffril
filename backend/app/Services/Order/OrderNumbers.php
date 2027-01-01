<?php

namespace App\Services\Order;

use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2027-01-05) — public order references: WF and a counting number
 * (WF000001, WF000125 … WF1000000), for every new order.
 *
 * The number is the auto-increment id of a row in `order_numbers`. The
 * database hands such ids out without waiting for other checkouts and never
 * twice, so two orders created together get different numbers and no checkout
 * waits for another. A checkout that fails leaves its number unused: numbers
 * grow, they do not promise to be without gaps.
 *
 * References given before (WF7K3QXM, WF261110-8RSIEC) stay as they are. One
 * of them may consist of digits only; the unique index uq_orders_number
 * refuses it a second time and the checkout takes the next number.
 */
final class OrderNumbers
{
    public const PREFIX = 'WF';

    /** Shorter numbers are filled with zeros; longer ones are never cut. */
    public const DIGITS = 6;

    public static function next(): string
    {
        return self::format((int) DB::table('order_numbers')->insertGetId(['created_at' => now()]));
    }

    public static function format(int $number): string
    {
        return self::PREFIX.str_pad((string) $number, self::DIGITS, '0', STR_PAD_LEFT);
    }
}
