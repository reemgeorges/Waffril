<?php

namespace App\Http\Resources\Model\Customer;

use App\Http\Resources\Basic\BasicResource;
use App\Services\Currency\CurrencyPolicy;
use App\Services\Customer\CustomerAccountService;
use App\Services\Customer\CustomerOrderBlockService;
use App\Support\Localization\Label;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** WAFFRLI customer API (2026-11-03) — the authenticated customer. Never exposes credentials. */
class CustomerProfileResource extends BasicResource
{
    public function toArray(Request $request): array
    {
        $u = $this->resource;
        $default = $u->addresses()->where('is_default', true)->with('city')->first();

        return [
            'id' => $u->id,
            'first_name' => $u->first_name,
            'last_name' => $u->last_name,
            'phone' => $u->phone,
            'email' => $u->email,
            'email_verified' => $u->email_verified_at !== null,
            'avatar_url' => $u->avatar ? Storage::disk('public')->url($u->avatar) : null,
            'language' => $u->language,
            'account_status' => $u->account_status,
            'account_status_label' => Label::of('account_status', $u->account_status),
            'profile_completed' => filled($u->first_name) && filled($u->last_name),
            // 2026-12-20: additive — false while an admin has blocked this customer from ordering.
            'can_place_orders' => ! app(CustomerOrderBlockService::class)->isBlocked($u),
            // Only a choice that is still offered (CurrencyPolicy); null = the default.
            'display_currency' => ($d = CurrencyPolicy::displayCurrency($u)) && ! $d->is_default ? ['id' => $d->id, 'code' => $d->code] : null,
            'selected_address' => $default ? CustomerAddressResource::make($default) : null,
            'delivery_city' => $default?->city ? ['id' => $default->city->id, 'name' => $default->city->name] : null,
            // 2026-12-25 (additive): how long a deleted account can be restored, for the confirmation before DELETE me.
            'recovery_days' => CustomerAccountService::RECOVERY_DAYS,
        ];
    }
}
