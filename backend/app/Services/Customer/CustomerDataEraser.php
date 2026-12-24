<?php

namespace App\Services\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\DeviceToken;
use App\Models\DriverRating;
use App\Models\DriverTrip;
use App\Models\Order;
use App\Models\OrderCancellation;
use App\Models\OrderCancellationRequest;
use App\Models\OrderRating;
use App\Models\Otp;
use App\Models\PlusRequest;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Customer\Auth\PhoneOtpService;
use App\Services\Driver\DriverDeliveryService;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * WAFFRLI (2026-12-24, phase 6) — the one list of a customer's personal data
 * and what happens to it when a closed account is anonymized. Used by the
 * admin action and by waffrli:anonymize-closed-accounts, so both remove
 * exactly the same data; preview() counts the same rows without writing.
 *
 * Deleted      addresses, favorites, carts, API tokens, device tokens,
 *              in-app notifications, OTP rows, password resets, avatar files.
 * Anonymized   identity columns of users; address, coordinates and notes of
 *              orders; the customer's coordinates inside driver trips; what the
 *              customer wrote in cancellation and Plus requests.
 * Kept         orders, payments, refunds, wallet ledger, Plus cycles, settlements,
 *              trip distances and amounts (no identity left), staff notes, the audit
 *              log, and active ordering blocks (they follow the phone number).
 * Optional     config waffrli.customer.personal_data_cleanup: rating comments and
 *              delivery photos, kept until the project owner decides.
 *
 * Every step can be repeated: a second run finds nothing left to change.
 * The caller holds the users row lock and the transaction.
 */
class CustomerDataEraser
{
    protected const REDACTED = ['redacted' => true];

    /** @return array<string, int> what erase() would touch now (reads only) */
    public function preview(User $user): array
    {
        $counts = array_map(fn (array $step) => (int) $step[0]->count(), $this->steps($user));

        return array_filter($counts + [
            'trip_coordinates' => $this->trips($user)->count(),
            'avatar_files' => count($this->avatarFiles($user)),
            'delivery_photos' => $this->erases('delivery_photos') ? $this->photos($user)->count() : 0,
        ]);
    }

    /** @return array<string, int> */
    public function erase(User $user): array
    {
        $counts = [];
        foreach ($this->steps($user) as $name => [$query, $apply]) {
            $counts[$name] = (int) $apply($query);
        }
        $counts['trip_coordinates'] = $this->redactTrips($user);

        $avatars = $this->avatarFiles($user);
        $user->forceFill([
            'name' => 'Deleted customer',
            'first_name' => null,
            'last_name' => null,
            'avatar' => null,
            'email' => "deleted-{$user->id}@anonymized.invalid",
            'email_verified_at' => null,
            'phone' => null,
            'phone_verified_at' => null,
            'prefix_phone' => null,
            'phone_number' => null,
            'social_id' => null,
            'suspension_reason' => null,
            'remember_token' => null,
            'password' => Str::random(64),
            'anonymized_at' => $user->anonymized_at ?? now(),
        ])->save();

        // Files last and before the commit: if one cannot be deleted everything rolls back and the next
        // run starts again, so no file is left behind without a record pointing to it.
        $counts['avatar_files'] = $this->deleteFiles('public', $avatars);
        $counts['delivery_photos'] = $this->erases('delivery_photos') ? $this->deletePhotos($user) : 0;

        return array_filter($counts);
    }

    /** @return array<string, array{0: mixed, 1: Closure}> name => [rows still holding data, action] */
    protected function steps(User $user): array
    {
        $morph = $user->getMorphClass();
        $orders = fn () => Order::query()->where('user_id', $user->id)->select('id');
        $delete = fn ($query) => $query->delete();
        $clear = fn (string $column) => fn ($query) => $query->update([$column => null]);
        $owned = fn (string $table, string $type, string $id) => DB::table($table)->where($type, $morph)->where($id, $user->id);

        $steps = [
            'addresses' => [UserAddress::withTrashed()->where('user_id', $user->id), fn ($query) => $query->forceDelete()],
            'favorites' => [DB::table('favorites')->where('user_id', $user->id), $delete],
            'carts' => [$user->carts(), $delete],
            'access_tokens' => [$user->tokens(), $delete],
            'device_tokens' => [DeviceToken::query()->where('tokenable_type', $morph)->where('tokenable_id', $user->id), $delete],
            'notifications' => [$owned('notifications', 'notifiable_type', 'notifiable_id'), $delete],
            'otp_codes' => [Otp::query()->where(fn ($q) => $q
                ->where(fn ($own) => $own->where('verifiable_type', $morph)->where('verifiable_id', $user->id))
                ->when($user->phone, fn ($w) => $w->orWhere(fn ($p) => $p->where('verifiable_type', PhoneOtpService::TYPE)
                    ->where('destination_hash', PhoneOtpService::phoneHash($user->phone))))), $delete],
            'password_reset_grants' => [$owned('password_reset_grants', 'verifiable_type', 'verifiable_id'), $delete],
            'password_reset_tokens' => [DB::table('password_reset_tokens')->where('email', (string) $user->email), $delete],
            'orders' => [
                Order::query()->where('user_id', $user->id)->where(fn ($q) => $q->whereNotNull('delivery_lat')->orWhereNotNull('delivery_lng')
                    ->orWhereNotNull('customer_notes')->orWhereNotNull('user_address_id')->orWhereNull('delivery_address->redacted')),
                fn ($query) => $query->update(['delivery_address' => json_encode(self::REDACTED), 'delivery_lat' => null,
                    'delivery_lng' => null, 'customer_notes' => null, 'user_address_id' => null]),
            ],
            'order_item_notes' => [DB::table('order_items')->whereIn('order_id', $orders())->whereNotNull('notes'), $clear('notes')],
            'cancellation_request_notes' => [OrderCancellationRequest::query()->whereIn('order_id', $orders())->whereNotNull('customer_note'), $clear('customer_note')],
            // Only what the customer wrote: staff notes belong to the operational record.
            'cancellation_notes' => [OrderCancellation::query()->whereIn('order_id', $orders())->where('cancelled_by', 'customer')->whereNotNull('note'), $clear('note')],
            'status_history_notes' => [DB::table('order_status_histories')->whereIn('order_id', $orders())->where('actor_type', 'customer')->whereNotNull('note'), $clear('note')],
            'plus_request_notes' => [PlusRequest::query()->where('user_id', $user->id)->whereNotNull('customer_note'), $clear('customer_note')],
            // A lifted block protects nothing any more; an active one keeps its number.
            'lifted_order_blocks' => [
                DB::table('customer_order_blocks')->where('user_id', $user->id)->whereNotNull('unblocked_at')->where('phone', 'not like', 'erased%'),
                fn ($query) => $query->update(['phone' => 'erased', 'reason' => 'erased', 'unblock_reason' => null]),
            ],
        ];
        if ($this->erases('rating_comments')) {
            $steps['order_rating_comments'] = [OrderRating::query()->where('user_id', $user->id)->whereNotNull('comment'), $clear('comment')];
            $steps['driver_rating_comments'] = [DriverRating::query()->where('user_id', $user->id)->whereNotNull('comment'), $clear('comment')];
            $steps['product_rating_comments'] = [DB::table('legacy_product_ratings')->where('user_id', $user->id)->whereNotNull('comment'), $clear('comment')];
        }

        return $steps;
    }

    protected function erases(string $optional): bool
    {
        return (bool) config("waffrli.customer.personal_data_cleanup.erase_{$optional}", false);
    }

    /* ---------------- the customer's coordinates inside driver trips ---------------- */

    /** Trips that still hold a "customer" point of one of this customer's orders. */
    protected function trips(User $user): Collection
    {
        $orderIds = Order::query()->where('user_id', $user->id)->pluck('id')->flip();

        return DriverTrip::query()->whereHas('tripOrders', fn ($q) => $q->whereIn('order_id', Order::query()->where('user_id', $user->id)->select('id')))
            ->orderBy('id')->get(['id', 'stops', 'segments'])
            ->map(fn (DriverTrip $trip) => ['id' => $trip->id, 'before' => [$trip->stops, $trip->segments], 'after' => [
                $trip->stops === null ? null : array_map(fn ($stop) => $this->redactPoint($stop, $orderIds), $trip->stops),
                $trip->segments === null ? null : array_map(fn ($leg) => array_merge($leg, array_map(fn ($end) => $this->redactPoint($end, $orderIds),
                    array_intersect_key($leg, ['from' => 1, 'to' => 1]))), $trip->segments),
            ]])
            ->filter(fn (array $trip) => $trip['before'] !== $trip['after'])->values();
    }

    protected function redactPoint(mixed $point, Collection $orderIds): mixed
    {
        if (! is_array($point) || ($point['type'] ?? null) !== 'customer' || ! $orderIds->has((int) ($point['order_id'] ?? 0)) || ! isset($point['lat'])) {
            return $point;
        }

        return array_merge($point, ['lat' => null, 'lng' => null], self::REDACTED);
    }

    /** Coordinates only: distances, amounts, settlement state and updated_at stay exactly as they were. */
    protected function redactTrips(User $user): int
    {
        $trips = $this->trips($user);
        foreach ($trips as $trip) {
            DB::table('driver_trips')->where('id', $trip['id'])->update([
                'stops' => $trip['after'][0] === null ? null : json_encode($trip['after'][0]),
                'segments' => $trip['after'][1] === null ? null : json_encode($trip['after'][1]),
            ]);
        }

        return $trips->count();
    }

    /* ---------------- files ---------------- */

    /** @return list<string> */
    protected function avatarFiles(User $user): array
    {
        $disk = Storage::disk('public');
        $files = $disk->allFiles('avatars/'.$user->id);
        if ($user->avatar && $disk->exists($user->avatar)) {
            $files[] = $user->avatar;
        }

        return array_values(array_unique($files));
    }

    /** @param list<string> $files */
    protected function deleteFiles(string $disk, array $files): int
    {
        foreach ($files as $file) {
            Storage::disk($disk)->delete($file);
            if (Storage::disk($disk)->exists($file)) {
                throw new BusinessRuleException('A personal file could not be deleted.', 500);
            }
        }

        return count($files);
    }

    protected function photos(User $user): mixed
    {
        return Order::query()->where('user_id', $user->id)->whereNotNull('delivery_photo_path');
    }

    protected function deletePhotos(User $user): int
    {
        $paths = $this->photos($user)->pluck('delivery_photo_path')->all();
        $this->photos($user)->update(['delivery_photo_path' => null]);

        return $this->deleteFiles(DriverDeliveryService::PHOTO_DISK, $paths);
    }
}
