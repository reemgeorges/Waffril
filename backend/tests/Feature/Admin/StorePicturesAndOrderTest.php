<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Stores\Pages\CreateStore;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Models\Currency;
use App\Models\Store;
use App\Models\StoreCategory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\WaffrliFixtures;

/** 2027-01-05 — the store's logo and cover are two pictures, and its place in the lists is set in the form and in the table. */
class StorePicturesAndOrderTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private StoreCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Currency::query()->firstOrCreate(['code' => 'SYP'], ['name' => ['ar' => 'ليرة سورية', 'en' => 'Syrian pound'], 'symbol' => 'SYP', 'decimals' => 0, 'exchange_rate' => '13000', 'is_active' => true]);
        $this->category = StoreCategory::query()->create(['slug' => 'pics', 'name' => ['ar' => 'ت', 'en' => 'C'], 'is_active' => true]);
        $this->actingAsAdmin($this->superAdmin());
    }

    private function edit(Store $store, array $data): Store
    {
        // The old picture is taken out first, as the field does when another one is chosen.
        Livewire::test(EditStore::class, ['record' => $store->id])->fillForm(['categories' => [$this->category->id]] + array_map(fn ($v) => $v instanceof UploadedFile ? [] : $v, $data))
            ->fillForm($data)->call('save')->assertHasNoFormErrors();

        return $store->fresh();
    }

    /** A transparent logo with a coloured spot. */
    private function transparentPng(): UploadedFile
    {
        $image = imagecreatetruecolor(900, 900);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledellipse($image, 450, 450, 300, 300, imagecolorallocate($image, 5, 90, 60));
        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent('logo.png', (string) ob_get_clean());
    }

    public function test_the_two_pictures_are_uploaded_replaced_and_removed_independently(): void
    {
        $store = $this->edit($this->store(), ['logo' => $this->transparentPng(), 'image' => UploadedFile::fake()->image('cover.jpg', 2400, 1350)]);
        $disk = Storage::disk('public');
        foreach (['logo', 'logo_thumb', 'image', 'image_thumb'] as $column) {
            $this->assertNotNull($store->{$column}, $column);
            $this->assertStringEndsWith('.webp', $store->{$column});
            $disk->assertExists($store->{$column});
        }
        $this->assertCount(4, array_unique([$store->logo, $store->logo_thumb, $store->image, $store->image_thumb]));
        $this->assertSame([512, 512], array_slice(getimagesizefromstring($disk->get($store->logo)), 0, 2));
        $this->assertSame([1920, 1080], array_slice(getimagesizefromstring($disk->get($store->image)), 0, 2), 'The cover keeps its shape.');
        $corner = imagecolorsforindex($logo = imagecreatefromstring($disk->get($store->logo)), imagecolorat($logo, 2, 2));
        $this->assertSame(127, $corner['alpha'], 'The logo stays transparent.');

        $before = $store->only(['logo', 'logo_thumb', 'image', 'image_thumb']);
        $store = $this->edit($store, ['image' => UploadedFile::fake()->image('new.png', 1600, 900)]);
        $this->assertSame([$before['logo'], $before['logo_thumb']], [$store->logo, $store->logo_thumb], 'A new cover leaves the logo alone.');
        $this->assertNotSame($before['image'], $store->image);
        $this->assertNotSame($before['image_thumb'], $store->image_thumb);
        $disk->assertMissing($before['image_thumb']);
        $disk->assertExists([$store->logo, $store->logo_thumb, $store->image, $store->image_thumb]);

        $image = $store->image;
        $store = $this->edit($store, ['logo' => null]);
        $this->assertSame([null, null, $image], [$store->logo, $store->logo_thumb, $store->image]);
        $disk->assertExists([$image, $store->image_thumb]);
        $store = $this->edit($store, ['image' => null]);
        $this->assertSame([null, null], [$store->image, $store->image_thumb]);
    }

    public function test_each_picture_is_validated_and_labelled_in_both_languages(): void
    {
        $store = $this->store();
        Livewire::test(EditStore::class, ['record' => $store->id])->fillForm(['categories' => [$this->category->id], 'logo' => UploadedFile::fake()->create('logo.pdf', 20, 'application/pdf')])
            ->call('save')->assertHasFormErrors(['logo']);
        Livewire::test(EditStore::class, ['record' => $store->id])->fillForm(['categories' => [$this->category->id], 'image' => UploadedFile::fake()->image('c.jpg')->size(5000)])
            ->call('save')->assertHasFormErrors(['image']);
        foreach (['ar' => ['شعار المتجر', 'صورة المتجر', 'ترتيب ظهور المتجر'], 'en' => ['Store Logo', 'Store Cover Image', 'Store display order']] as $locale => $labels) {
            app()->setLocale($locale);
            Livewire::test(CreateStore::class)->assertSee($labels);
        }
    }

    public function test_the_place_is_set_in_the_form_and_edited_in_the_table(): void
    {
        $store = $this->edit($this->store(), ['sort_order' => 3]);
        $this->assertSame(3, $store->sort_order);
        $this->assertNull($this->edit($store, ['sort_order' => null])->sort_order);
        Livewire::test(EditStore::class, ['record' => $store->id])->fillForm(['categories' => [$this->category->id], 'sort_order' => 0])->call('save')->assertHasFormErrors(['sort_order']);

        $list = Livewire::test(ListStores::class)->assertSee(__('admin.fields.store_sort_order'));
        $list->call('updateTableColumnState', 'sort_order', (string) $store->id, '12');
        $this->assertSame(12, $store->fresh()->sort_order);
        $list->call('updateTableColumnState', 'sort_order', (string) $store->id, '-1');
        $this->assertSame(12, $store->fresh()->sort_order, 'Refused.');
        $list->call('updateTableColumnState', 'sort_order', (string) $store->id, '');
        $this->assertNull($store->fresh()->sort_order);

        $store->update(['sort_order' => 2]);
        $first = $this->store();
        $first->update(['sort_order' => 1]);
        $none = $this->store();
        $list->sortTable('sort_order')->assertCanSeeTableRecords([$first, $store, $none], inOrder: true);

        // Staff who may only look cannot change it.
        $this->actingAsAdmin($this->employee(['catalog.view']));
        Livewire::test(ListStores::class)->call('updateTableColumnState', 'sort_order', (string) $store->id, '9');
        $this->assertSame(2, $store->fresh()->sort_order);
    }

    public function test_the_migration_turns_the_old_default_into_no_place_and_keeps_chosen_numbers(): void
    {
        [$default, $chosen] = [$this->store(), $this->store()];
        DB::table('stores')->where('id', $chosen->id)->update(['sort_order' => 4, 'logo' => 'stores/a.webp']);
        $migration = require database_path('migrations/2027_01_05_110000_add_store_image_and_optional_sort_order.php');
        $migration->down();
        $this->assertSame(0, (int) DB::table('stores')->where('id', $default->id)->value('sort_order'));
        $migration->up();
        $this->assertNull(DB::table('stores')->where('id', $default->id)->value('sort_order'));
        $row = DB::table('stores')->where('id', $chosen->id)->first();
        $this->assertSame([4, 'stores/a.webp', null], [(int) $row->sort_order, $row->logo, $row->image]);
    }
}
