<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\OrderOperationsPage;
use App\Filament\Resources\OrderPayments\Pages\ListOrderPayments;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\Order;
use Filament\Facades\Filament;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Support\WaffrliFixtures;

/**
 * WAFFRLI (2026-11-16, Phase 2) — every list has its filters above the
 * table, closed until the admin presses the button (2026-12-29), with a reset
 * link and chips for active filters, and filters apply immediately.
 */
class TableFiltersLayoutTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    public function test_every_list_starts_with_its_filters_closed_behind_the_button(): void
    {
        $this->actingAsAdmin($this->superAdmin());

        $checked = 0;
        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $index = $resource::getPages()['index']->getPage();
            $page = Livewire::test($index)->assertOk();
            $table = $page->instance()->getTable();
            if ($table->getFilters() === []) {
                continue;
            }
            $this->assertSame(FiltersLayout::AboveContentCollapsible, $table->getFiltersLayout(), $index);
            $this->assertFalse($table->hasDeferredFilters(), $index);
            // The panel is only shown by its button (Alpine state, false at start).
            $page->assertSeeHtml('areFiltersOpen = ! areFiltersOpen');
            $checked++;
        }
        $this->assertGreaterThan(20, $checked);
        $operations = Livewire::test(OrderOperationsPage::class)->assertOk()->instance()->getTable();
        $this->assertSame(FiltersLayout::AboveContentCollapsible, $operations->getFiltersLayout());

        // Nothing opens a panel by itself any more.
        $this->get('/admin/customers')->assertOk()->assertDontSee('wfFiltersInit', false)->assertDontSee('areFiltersOpen = true', false);
    }

    /** Relation managers, widgets and custom pages: the one rule in TableDefaults applies, nobody overrides it. */
    public function test_no_table_overrides_the_central_filter_layout(): void
    {
        foreach (File::allFiles(app_path('Filament')) as $file) {
            if ($file->getFilename() !== 'TableDefaults.php') {
                $this->assertStringNotContainsString('filtersLayout(', $file->getContents(), $file->getRelativePathname());
            }
        }
        foreach (File::allFiles(resource_path('views')) as $file) {
            $this->assertStringNotContainsString('areFiltersOpen', $file->getContents(), $file->getRelativePathname());
        }
    }

    public function test_date_range_filter_keeps_its_query_shows_chips_and_sits_side_by_side(): void
    {
        // These edges are UTC days; local-day behaviour: AdminTimezoneTest.
        config(['waffrli.admin_display_timezone' => 'UTC']);
        $this->actingAsAdmin($this->superAdmin());
        $branch = $this->branch($this->store(), $this->city());
        $customer = $this->customer();
        $orders = [];
        foreach (['2026-11-01 10:00:00', '2026-11-05 23:59:00', '2026-11-06 00:00:00', '2026-11-09 12:00:00'] as $at) {
            $order = $this->order($customer, $branch, '5');
            DB::table('orders')->where('id', $order->id)->update(['created_at' => $at]);
            $orders[$at] = Order::find($order->id);
        }

        $page = Livewire::test(ListOrders::class)
            ->filterTable('created_between', ['from' => '2026-11-05', 'until' => '2026-11-06'])
            // Both edge days included (the admin's days; UTC here).
            ->assertCanSeeTableRecords([$orders['2026-11-05 23:59:00'], $orders['2026-11-06 00:00:00']])
            ->assertCanNotSeeTableRecords([$orders['2026-11-01 10:00:00'], $orders['2026-11-09 12:00:00']]);

        // One removable chip per filled date (the active-filter count includes dates now).
        $table = $page->instance()->getTable();
        $indicators = $table->getFilter('created_between')->getIndicators();
        $this->assertCount(2, $indicators);
        $this->assertSame(['default' => 2], $table->getFilter('created_between')->getColumnSpan());
        $this->assertSame(['default' => 2, 'lg' => 4, 'xl' => 5], $table->getFiltersFormColumns());

        // Only "from": one chip, open-ended range.
        Livewire::test(ListOrders::class)->filterTable('created_between', ['from' => '2026-11-06'])
            ->assertCanSeeTableRecords([$orders['2026-11-06 00:00:00'], $orders['2026-11-09 12:00:00']])
            ->assertCanNotSeeTableRecords([$orders['2026-11-05 23:59:00']]);

        // Payments keep filtering on paid_at.
        Livewire::test(ListOrderPayments::class)->filterTable('paid_between', ['from' => '2026-11-05'])->assertSuccessful();
    }
}
