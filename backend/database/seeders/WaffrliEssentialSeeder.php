<?php

namespace Database\Seeders;

use Database\Seeders\Essential\AdminRoleTemplatesSeeder;
use Database\Seeders\Essential\ConfiguredCurrencySeeder;
use Database\Seeders\Essential\DefaultPlusPlanSeeder;
use Database\Seeders\Essential\PlatformSettingsSeeder;
use Illuminate\Database\Seeder;

/** Foundational data; safe to rerun without overwriting operator settings. */
class WaffrliEssentialSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            AdminAccessSeeder::class,
            AdminRoleTemplatesSeeder::class,
            PlatformSettingsSeeder::class,
            ConfiguredCurrencySeeder::class,
            PaymentMethodSeeder::class,
            DefaultPlusPlanSeeder::class,
        ]);
    }
}
