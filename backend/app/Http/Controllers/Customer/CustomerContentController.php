<?php

namespace App\Http\Controllers\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\ContentPage;
use App\Models\Faq;
use Illuminate\Support\Facades\Storage;

/**
 * WAFFRLI customer API (2026-11-12) — published app content, readable
 * before sign-in (registration shows the terms). Read-only, throttled per
 * IP, in the request language (Accept-Language). Drafts are never returned.
 * Reading the terms records nothing: there is no automatic consent.
 *
 * media-credits (2026-12-05): the author, licence and source of every
 * catalogue photo imported by waffrli:catalog-media, read from its
 * manifest on the public disk. CC BY / CC BY-SA require this attribution
 * to be shown to whoever sees the photo, so it is public like the terms.
 * Only photos whose file is still on the disk are listed; download and
 * checksum details stay in the manifest.
 */
class CustomerContentController extends CustomerController
{
    public function terms()
    {
        return $this->respond(fn () => ['page' => $this->published(ContentPage::TERMS)]);
    }

    /** 2026-12-24 (phase 5): the published privacy policy (public; drafts are never exposed). */
    public function privacy()
    {
        return $this->respond(fn () => ['page' => $this->published(ContentPage::PRIVACY)]);
    }

    protected function published(string $key): array
    {
        $page = ContentPage::query()->where('key', $key)->where('is_published', true)->first();
        if (! $page) {
            throw new BusinessRuleException(__('messages.customer.content_not_published'), 404);
        }

        return [
            'key' => $page->key,
            'title' => $page->title,
            'body' => $page->body,
            'version' => $page->version,
            'published_at' => $page->published_at?->toIso8601String(),
        ];
    }

    public function faqs()
    {
        return $this->respond(fn () => ['faqs' => Faq::query()->published()->get()->map(fn (Faq $faq) => [
            'id' => $faq->id,
            'question' => $faq->question,
            'answer' => $faq->answer,
        ])->values()]);
    }

    /** Folders on the public disk whose manifest.json is listed. */
    public const MEDIA_CREDIT_ROOTS = ['hama'];

    public function mediaCredits()
    {
        return $this->respond(function () {
            $disk = Storage::disk('public');
            $credits = [];
            foreach (self::MEDIA_CREDIT_ROOTS as $root) {
                $manifest = $disk->exists("{$root}/manifest.json")
                    ? (json_decode((string) $disk->get("{$root}/manifest.json"), true)['images'] ?? [])
                    : [];
                foreach (is_array($manifest) ? $manifest : [] as $image) {
                    $path = (string) ($image['path'] ?? '');
                    if ($path === '' || ! str_starts_with($path, "{$root}/") || ! $disk->exists($path)) {
                        continue;
                    }
                    $credits[] = [
                        'image_url' => $disk->url($path),
                        'kind' => $image['kind'] ?? null,
                        'depiction' => $image['depiction'] ?? null,
                        'subject' => $image['category'] ?? $image['key'] ?? $image['product'] ?? $image['store'] ?? $image['area'] ?? null,
                        'title' => $image['title'] ?? null,
                        'author' => $image['author'] ?? null,
                        'license' => $image['license'] ?? null,
                        'license_url' => $image['license_url'] ?? null,
                        'source_url' => $image['source_url'] ?? null,
                        'permission' => $image['permission'] ?? null,
                    ];
                }
            }

            return ['credits' => $credits];
        });
    }
}
