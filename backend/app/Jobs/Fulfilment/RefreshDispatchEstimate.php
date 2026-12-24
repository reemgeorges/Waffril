<?php

namespace App\Jobs\Fulfilment;

use App\Services\Fulfilment\DispatchAdvisor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * WAFFRLI (2026-12-26, phase 6) — recomputes the dispatch advice of one
 * order with the road router, outside its transaction. A lost job is
 * replaced by the next sweep; the fixed alert never depends on it.
 */
class RefreshDispatchEstimate implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $uniqueFor = 60;

    public function __construct(public int $orderId) {}

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    public function handle(DispatchAdvisor $advisor): void
    {
        $advisor->refresh($this->orderId);
    }
}
