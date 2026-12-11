<?php

namespace App\Filament\Support;

use App\Models\PlusMembership;
use App\Models\PlusCycle;
use App\Models\PlusRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** Read-only customer PLUS display; the persisted membership remains the renewal state. */
final class PlusStatus
{
    public const ACTIVE = 'active';
    public const ENDING = 'ending';
    public const PENDING = 'pending';
    public const SCHEDULED = 'scheduled';
    public const EXPIRED = 'expired';
    public const NONE = 'none';

    public static function eagerLoad(Builder $query): Builder
    {
        return $query->with(['plusMembership' => fn ($q) => $q->with(['plan', 'validCycle'])->withExists('expiredCycles')])
            ->withCount(['plusRequests as pending_plus_requests_count' => fn (Builder $q) => $q->where('status', PlusRequest::STATUS_PENDING)]);
    }

    public static function for(User $user): array
    {
        $membership = $user->plusMembership;
        $cycle = $membership?->validCycle;
        if ($cycle && ! $cycle->isCurrentlyValid()) {
            $cycle = null;
        }
        $pending = $user->pending_plus_requests_count ?? $user->plusRequests()->where('status', PlusRequest::STATUS_PENDING)->count();
        $effective = $membership?->effective_status;
        $state = match (true) {
            $effective === PlusMembership::STATUS_ACTIVE => self::ACTIVE,
            $cycle !== null => self::ENDING,
            $effective === PlusMembership::DISPLAY_EXPIRED => self::EXPIRED,
            $effective === PlusMembership::DISPLAY_SCHEDULED => self::SCHEDULED,
            $pending > 0 => self::PENDING,
            default => self::NONE,
        };

        return [
            'state' => $state, 'label' => __("admin.plus_status.{$state}"),
            'color' => [self::ACTIVE => 'success', self::ENDING => 'warning', self::SCHEDULED => 'info', self::EXPIRED => 'gray', self::PENDING => 'gold', self::NONE => 'gray'][$state],
            'icon' => [self::ACTIVE => 'heroicon-m-star', self::ENDING => 'heroicon-m-clock', self::SCHEDULED => 'heroicon-m-calendar', self::EXPIRED => 'heroicon-m-clock', self::PENDING => 'heroicon-m-inbox', self::NONE => 'heroicon-m-minus'][$state],
            'plan' => $cycle?->plan_name ? (is_array($cycle->plan_name) ? ($cycle->plan_name[app()->getLocale()] ?? reset($cycle->plan_name)) : $cycle->plan_name) : $membership?->plan?->name,
            'cycle' => $cycle, 'membership' => $membership, 'pending' => (int) $pending,
        ];
    }

    public static function scope(Builder $query, ?string $state): Builder
    {
        $valid = fn (Builder $m) => $m->whereHas('validCycle');

        return match ($state) {
            self::ACTIVE => $query->whereHas('plusMembership', $valid), // includes ending, as before
            self::EXPIRED => $query->whereHas('plusMembership', fn (Builder $m) => $m->effectiveStatus(self::EXPIRED)),
            self::PENDING => $query->whereHas('plusRequests', fn (Builder $r) => $r->where('status', PlusRequest::STATUS_PENDING)),
            self::NONE => $query->whereDoesntHave('plusMembership', $valid),
            default => $query,
        };
    }
}
