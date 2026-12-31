<?php

namespace Tests\Feature;

use App\Console\Commands\Waffrli\BuildMobileApiContractCommand;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * WAFFRLI (2026-11-04) — docs/waffrli/openapi/mobile-api.yaml must match the
 * implemented Customer and Driver routes (regenerate with
 * `php artisan waffrli:api-contract`).
 */
class MobileApiContractTest extends TestCase
{
    public function test_committed_contract_matches_the_routes(): void
    {
        $this->artisan('waffrli:api-contract', ['--check' => true])->assertSuccessful();
    }

    public function test_contract_covers_every_customer_and_driver_endpoint_securely(): void
    {
        $document = Yaml::parseFile(base_path(BuildMobileApiContractCommand::PATH));
        $operations = collect($document['paths'])->flatMap(fn ($ops, $path) => collect($ops)->map(fn ($op, $method) => $op + ['path' => $path, 'method' => $method])->values())->values();

        $this->assertCount(164, $operations, '80 customer + 48 driver + 36 store operations (2027-01: packing marks, driver settlement request, store handover of self-pickup orders; 2026-12-29: driver login/takeover and session/bind; packages of all restaurants; driver phase 7.1: read one late restaurant payment; driver phase 7: public support contacts, 2 late restaurant payment endpoints; 2026-12-26: Store Application, driver arrival at the restaurant; 2026-12-24: address PUT alias, public privacy policy; 2026-12-23: 2 store-package catalog + 3 cart-package endpoints, driver restaurant-payment confirmation; 2026-12-20: app version check (customer + driver), driver arrival, 6 driver trip endpoints; 2026-12-17: driver navigation route; 2026-12-16: startup advertisement; 4 delivery-offer endpoints 2026-11-10; 2 read-only content endpoints 2026-11-12; authenticated home sliders 2026-11-19; 2026-11-22: product rating replaced by order rating + driver rating; 2026-12-05: photo credits; 2026-12-07: featured products + public support contacts).');
        $public = $operations->filter(fn ($op) => empty($op['security']))->map(fn ($op) => $op['method'].' '.$op['path'])->sort()->values()->all();
        $this->assertSame([
            // 2026-11-12: published Terms & Conditions and FAQ, read-only (shown during registration).
            // 2026-12-05: photo credits (licence attribution of catalogue photos), read-only.
            // 2026-12-07: support contacts shown on the OTP screen before login (two configured settings, nothing else).
            'get /api/v1/customer/app-version', 'get /api/v1/customer/auth/support', 'get /api/v1/customer/content/faqs', 'get /api/v1/customer/content/media-credits', 'get /api/v1/customer/content/privacy', 'get /api/v1/customer/content/terms', 'get /api/v1/driver/app-version',
            // Driver phase 7: the published support contacts, reachable by a driver whose account is disabled.
            'get /api/v1/driver/support',
            // 2026-12-26: the Store Application's sign-in page: update check and the same support contacts; no registration, no password recovery.
            'get /api/v1/store/app-version', 'get /api/v1/store/support',
            'post /api/v1/customer/auth/otp/request', 'post /api/v1/customer/auth/otp/verify', 'post /api/v1/customer/auth/recovery/request',
            'post /api/v1/customer/auth/recovery/verify', 'post /api/v1/customer/auth/register', 'post /api/v1/driver/login', 'post /api/v1/driver/login/takeover', 'post /api/v1/store/login',
        ], $public, 'Only sign-in endpoints and the read-only published content are public.');
        $this->assertTrue(collect($public)->every(fn ($e) => str_starts_with($e, 'post ') || str_contains($e, '/content/') || in_array($e, ['get /api/v1/customer/auth/support', 'get /api/v1/driver/support', 'get /api/v1/store/support'], true) || str_ends_with($e, '/app-version')), 'Public GETs are content reads, the support contacts and the advisory app version check only.');
        foreach ($public as $endpoint) {
            $op = $operations->first(fn ($o) => $endpoint === $o['method'].' '.$o['path']);
            $this->assertNotEmpty($op['x-throttle'], "{$endpoint} must be rate limited.");
        }
        $this->assertFalse($operations->contains(fn ($op) => str_contains($op['path'], 'dev/')), 'The dev OTP helper is never documented.');
        $checkout = $operations->first(fn ($op) => str_ends_with($op['path'], '/checkout'));
        $this->assertContains(['$ref' => '#/components/parameters/IdempotencyKey'], $checkout['parameters']);
    }
}
