<?php

namespace Tests\Feature\Customer;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Store;

/** 2026-12-24 (phase 5) — image_thumb_url / logo_thumb_url: absolute when a thumbnail exists, null otherwise. */
class ImageThumbUrlTest extends CustomerTestCase
{
    public function test_thumbnail_urls_are_absolute_or_null_next_to_the_existing_urls(): void
    {
        $branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $wrap = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $token = $this->loginCustomer($this->demoCustomer(6));

        $before = $this->api($token)->getJson("/api/v1/customer/branches/{$branch->id}/products/{$wrap->id}")->assertOk()->json('data.product');
        $this->assertArrayHasKey('image_thumb_url', $before);
        $this->assertArrayHasKey('image_url', $before);

        Product::query()->whereKey($wrap->id)->update(['image' => 'products/wrap.webp', 'image_thumb' => 'products/thumbs/wrap-400.webp']);
        Store::query()->whereKey($branch->store_id)->update(['logo' => 'stores/shami.webp', 'logo_thumb' => 'stores/thumbs/shami-400.webp']);
        $after = $this->api($token)->getJson("/api/v1/customer/branches/{$branch->id}/products/{$wrap->id}")->assertOk()->json('data.product');
        $this->assertStringEndsWith('/storage/products/thumbs/wrap-400.webp', $after['image_thumb_url']);
        // Production builds them from the public disk URL (APP_URL/storage): absolute. (Tests fake the disk.)
        $this->assertMatchesRegularExpression('#^https?://#', (string) config('filesystems.disks.public.url'));
        $this->assertStringEndsWith('/storage/products/wrap.webp', $after['image_url'], 'The full image URL is unchanged.');

        $list = $this->api($token)->getJson('/api/v1/customer/branches?per_page=50')->assertOk()->json('data.branches');
        $shami = collect($list)->firstWhere('id', $branch->id);
        $this->assertStringEndsWith('/storage/stores/thumbs/shami-400.webp', $shami['store']['logo_thumb_url']);
        $this->assertStringEndsWith('/storage/stores/shami.webp', $shami['store']['logo_url']);
        // 2027-01-05: the picture (cover) is a field of its own, empty until one is uploaded.
        $this->assertNull($shami['store']['image_url']);
        $this->assertNull($shami['store']['image_thumb_url']);

        Store::query()->whereKey($branch->store_id)->update(['image' => 'stores/covers/shami.webp', 'image_thumb' => 'stores/covers/thumbs/shami-400.webp']);
        $store = $this->api($token)->getJson("/api/v1/customer/branches/{$branch->id}")->assertOk()->json('data.branch.store');
        $this->assertStringEndsWith('/storage/stores/covers/shami.webp', $store['image_url']);
        $this->assertStringEndsWith('/storage/stores/covers/thumbs/shami-400.webp', $store['image_thumb_url']);
        $this->assertStringEndsWith('/storage/stores/shami.webp', $store['logo_url'], 'The logo is not touched.');
    }
}
