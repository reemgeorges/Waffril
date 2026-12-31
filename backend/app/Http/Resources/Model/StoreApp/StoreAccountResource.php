<?php

namespace App\Http\Resources\Model\StoreApp;

use App\Http\Resources\Basic\BasicResource;
use App\Notifications\StoreOrderUpdate;
use App\Services\StoreApp\StoreAppAccess;
use App\Support\StoreApp\StorePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** WAFFRLI Store Application (2026-12-26, phase 6) — the signed-in account; never a password, hash or token. */
class StoreAccountResource extends BasicResource
{
    public function toArray(Request $request): array
    {
        $account = $this->resource;

        return [
            'id' => (int) $account->id,
            'username' => $account->username,
            'name' => $account->name,
            'role' => $account->role,
            'role_label' => __('fulfilment.roles.'.$account->role),
            'language' => $account->preferredLocale(),
            'must_change_password' => (bool) $account->must_change_password,
            'permissions' => StorePermissions::of($account),
            'store' => [
                'id' => (int) $account->store_id,
                'name' => $account->store?->name,
                // 2026-12-31: as in the Customer API; null without a picture.
                'logo_url' => $this->fileUrl($account->store?->logo),
                'logo_thumb_url' => $this->fileUrl($account->store?->logo_thumb),
            ],
            'all_branches' => (bool) $account->all_branches,
            'branches' => app(StoreAppAccess::class)->branches($account)->map(fn ($b) => ['id' => (int) $b->id, 'name' => $b->name])->values(),
            'notifications' => [
                'optional' => StoreOrderUpdate::OPTIONAL,
                'muted' => array_values((array) ($account->notification_preferences['muted'] ?? [])),
            ],
            // Private channel of this account (subscribe with the store broadcasting/auth endpoint).
            'realtime_channel' => 'private-store-account.'.$account->id,
        ];
    }

    private function fileUrl(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }
}
