<?php

namespace Tests\Unit\Messaging;

use App\Services\Customer\Auth\PhoneOtpService;
use App\Services\Messaging\LightOtpGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** WAFFRLI (2026-12-05) — LightOTP helpers that need no HTTP. */
class LightOtpGatewayTest extends TestCase
{
    public static function waits(): array
    {
        return [
            ['Please wait 00:01:30 before sending again', 90],
            ['Wait 01:30', 90],
            ['Try again after 45 seconds', 45],
            ['Please wait 2 minutes', 120],
            ['Please wait 1 hour and 5 minutes', 3900],
            ['يرجى الانتظار 3 دقائق', 180],
            ['Please wait 99 hours', 21600],
            ['Please wait', null],
        ];
    }

    #[DataProvider('waits')]
    public function test_wait_seconds(string $message, ?int $expected): void
    {
        $gateway = new class extends LightOtpGateway
        {
            public function parse(string $m): ?int
            {
                return $this->waitSeconds($m);
            }
        };
        $this->assertSame($expected, $gateway->parse($message));
    }

    public function test_cooldown_schedule(): void
    {
        $this->assertSame([0, 30, 60, 120, 240, 480], array_map(fn ($n) => PhoneOtpService::providerWaitAfter($n), [0, 1, 2, 3, 4, 5]));
        $this->assertSame(21600, PhoneOtpService::providerWaitAfter(11));
        $this->assertSame(21600, PhoneOtpService::providerWaitAfter(50));
    }

    public function test_mask_phone(): void
    {
        $this->assertSame('+963*****4750', LightOtpGateway::maskPhone('+963938764750'));
        $this->assertNull(LightOtpGateway::maskPhone(null));
        $this->assertSame('***', LightOtpGateway::maskPhone('+12'));
    }
}
