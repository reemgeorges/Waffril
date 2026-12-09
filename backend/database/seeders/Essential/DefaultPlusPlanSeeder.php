<?php

namespace Database\Seeders\Essential;

use App\Models\PlusPlan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** No demo writes, no membership migration, no overwriting existing operator settings. */
class DefaultPlusPlanSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            if (PlusPlan::query()->where('code', 'not like', 'demo-%')->where('code', '!=', PlusPlan::DEFAULT_CODE)->where('is_active', true)->exists()) {
                throw new RuntimeException('An alternative active commercial PLUS plan exists. Review it before seeding; no plans were changed.');
            }
            $plan = PlusPlan::withTrashed()->where('code', PlusPlan::DEFAULT_CODE)->first();
            if ($plan) {
                if ($plan->trashed()) {
                    throw new RuntimeException('The default PLUS plan is soft-deleted. Review it before restoring; no plans were changed.');
                }
                return;
            }
            PlusPlan::create([
                'code' => PlusPlan::DEFAULT_CODE,
                'name' => ['ar' => 'وفرلي بلس', 'en' => 'WAFFRLI PLUS'],
                'description' => ['ar' => 'اشتراك وفرلي بلس للتوصيل والمزايا.', 'en' => 'WAFFRLI PLUS delivery and store benefits.'],
                'default_duration_days' => 30,
                'free_deliveries_per_cycle' => 0,
                'free_deliveries_override' => null,
                'delivery_discount_percent_override' => null,
                'display_price' => null,
                'is_active' => false, // operator sets price and activates explicitly
                'sort_order' => 0,
            ]);
        });
    }
}
