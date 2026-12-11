<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\AdminAuditLog;
use App\Models\Currency;
use App\Models\DriverCashSettlement;
use App\Models\OrderPayment;
use App\Services\Driver\DriverCashSettlementService;
use App\Support\Money\Denomination;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Str;
use Tests\Support\WaffrliFixtures;

class DriverPartialSettlementTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private function prepared(string $total = '100'): array
    {
        $admin = $this->superAdmin();
        $city = $this->city();
        $driver = $this->driver($city);
        $branch = $this->branch($this->store(), $city);
        $this->order($this->customer(), $branch, $total, ['status' => OrderStatus::Delivered, 'driver' => $driver]);
        $service = app(DriverCashSettlementService::class);
        $settlement = $service->prepare($driver, $this->usd(), now(PlatformSettings::timezone())->toDateString(), $admin);
        return [$service, $settlement, $admin, $driver, $branch];
    }

    private function driverApi($driver, string $path)
    {
        $this->app['auth']->forgetGuards();
        return $this->withToken($driver->createToken('cash-test', ['driver', '*'])->plainTextToken)->getJson('/api/v1/driver/cash/'.$path);
    }

    private function refused(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Invalid operation was accepted.');
        } catch (BusinessRuleException) {
            $this->assertTrue(true);
        }
    }

    public function test_partial_receipts_close_the_settlement_and_retries_do_not_add_cash(): void
    {
        [$service, $settlement, $admin, $driver] = $this->prepared();
        $first = (string) Str::uuid();
        $last = (string) Str::uuid();
        $s = $service->recordPayment($settlement, '60', null, $admin, $first);
        $this->assertSame('open', $s->status);
        $this->assertSame('60.0000', $s->received_amount);
        $this->assertSame('40.0000', $s->remaining_amount);
        $this->assertNull($s->settled_at);
        $service->recordPayment($settlement, '60.0000', null, $admin, $first);
        $this->assertSame(1, $s->receipts()->count());
        $this->refused(fn () => $service->recordPayment($settlement, '59', null, $admin, $first));
        $this->refused(fn () => $service->recordPayment($settlement, '41', null, $admin, (string) Str::uuid()));
        $this->refused(fn () => $service->recordPayment($settlement, '0', null, $admin, (string) Str::uuid()));
        $this->refused(fn () => $service->recordPayment($settlement, '0.00001', null, $admin, (string) Str::uuid()));
        $s = $service->recordPayment($settlement, '25', null, $admin, (string) Str::uuid());
        $this->assertSame('15.0000', $s->remaining_amount);
        $this->driverApi($driver, 'summary')->assertOk()->assertJsonPath('data.currencies.0.remaining_balance', '15.00');
        $this->driverApi($driver, 'settlements')->assertOk()->assertJsonPath('data.settlements.0.remaining_amount', '15.00');
        $s = $service->recordPayment($settlement, '15', null, $admin, $last);
        $this->assertSame('settled', $s->status);
        $this->assertSame('100.0000', $s->received_amount);
        $this->assertSame('0.0000', $s->remaining_amount);
        $this->assertNotNull($s->settled_at);
        $service->recordPayment($settlement, '15', null, $admin, $last);
        $this->assertSame(3, $s->receipts()->count());
        $this->assertSame([$admin->id], $s->receipts()->pluck('admin_id')->unique()->values()->all());
        $this->driverApi($driver, 'summary')->assertOk()->assertJsonPath('data.currencies.0.remaining_balance', '0.00');
        $this->refused(fn () => $service->recordPayment($settlement, '1', null, $admin, (string) Str::uuid()));
    }

    public function test_explicit_writeoff_is_not_cash_and_is_audited(): void
    {
        [$service, $settlement, $admin, $driver] = $this->prepared();
        $service->recordPayment($settlement, '60', null, $admin, (string) Str::uuid());
        $key = (string) Str::uuid();
        $this->refused(fn () => $service->writeOff($settlement, '40', ' ', $admin, $key));
        $this->refused(fn () => $service->writeOff($settlement, '35', 'stale balance', $admin, $key));
        $s = $service->writeOff($settlement, '40', 'Approved adjustment', $admin, $key);
        $service->writeOff($settlement, '40', 'Approved adjustment', $admin, $key);
        $this->assertSame('settled', $s->status);
        $this->assertSame('60.0000', $s->received_amount);
        $this->assertSame('40.0000', $s->written_off_amount);
        $this->assertSame('0.0000', $s->remaining_amount);
        $this->assertSame(2, $s->receipts()->count());
        $audit = AdminAuditLog::query()->where('action', 'settlement.written_off')->where('auditable_id', $s->id)->sole();
        $this->assertSame($admin->id, $audit->admin_id);
        $this->assertSame('Approved adjustment', $audit->properties['note']);
        $this->driverApi($driver, 'settlements')->assertOk()->assertJsonPath('data.settlements.0.received_amount', '60.00')->assertJsonPath('data.settlements.0.written_off_amount', '40.00');
    }

    public function test_prepare_links_additional_collections_without_erasing_receipts(): void
    {
        [$service, $settlement, $admin, $driver, $branch] = $this->prepared();
        $service->recordPayment($settlement, '100', null, $admin, (string) Str::uuid());
        $this->order($this->customer(), $branch, '20', ['status' => OrderStatus::Delivered, 'driver' => $driver]);
        $s = $service->prepare($driver, $this->usd(), $settlement->business_date->toDateString(), $admin);
        $this->assertSame('open', $s->status);
        $this->assertSame('120.0000', $s->expected_amount);
        $this->assertSame('100.0000', $s->received_amount);
        $this->assertSame('20.0000', $s->remaining_amount);
        $this->assertSame(1, $s->receipts()->count());
    }

    public function test_new_syp_presentation_converts_once_and_driver_scope_is_preserved(): void
    {
        $admin = $this->superAdmin();
        $driver = $this->driver($this->city());
        $syp = Currency::create(['code' => 'SYP', 'name' => ['en' => 'Pound', 'ar' => 'ليرة'], 'symbol' => 'S', 'decimals' => 0, 'exchange_rate' => '13000']);
        // 100,000 NEW SYP stored according to the existing denomination configuration.
        $stored = fn (string $amount) => (string) Denomination::toStored($amount, $syp);
        $s = DriverCashSettlement::create(['driver_id' => $driver->id, 'currency_id' => $syp->id, 'business_date' => now(PlatformSettings::timezone())->toDateString(), 'expected_amount' => $stored('100000'), 'status' => 'open']);
        app(DriverCashSettlementService::class)->recordPayment($s, $stored('60000'), null, $admin, (string) Str::uuid());
        $this->driverApi($driver, 'settlements')->assertOk()->assertJsonPath('data.settlements.0.expected_amount', '100000.00')->assertJsonPath('data.settlements.0.received_amount', '60000.00')->assertJsonPath('data.settlements.0.remaining_amount', '40000.00');
        $this->driverApi($driver, 'summary')->assertOk()->assertJsonPath('data.currencies.0.remaining_balance', '40000.00');
        $other = $this->driver($this->city());
        $this->driverApi($other, 'settlements')->assertOk()->assertJsonCount(0, 'data.settlements');
        $employee = $this->employee([]);
        $this->refused(fn () => app(DriverCashSettlementService::class)->recordPayment($s, $stored('1'), null, $employee, (string) Str::uuid()));
    }
}
