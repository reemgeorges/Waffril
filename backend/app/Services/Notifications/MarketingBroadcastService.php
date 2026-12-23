<?php

namespace App\Services\Notifications;

use App\Exceptions\BusinessRuleException;
use App\Jobs\Push\SendMarketingBroadcast;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\MarketingBroadcast;
use App\Models\User;
use App\Notifications\MarketingMessage;
use App\Services\Audit\AdminAudit;
use App\Services\Realtime\Notify;
use App\Services\Realtime\Realtime;
use App\Support\Auth\AdminPermissions;
use App\Support\Plus\PlusEligibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/**
 * WAFFRLI (2026-11-03) — admin marketing messages to customers.
 *
 * - Only admins with notifications.marketing; every send is audited.
 * - Audience: all active customers, or those whose DEFAULT address is in a
 *   city. Suspended, inactive, deleted and anonymized accounts are excluded.
 * - 2026-11-16: recipient_type customers (default, as before) | drivers |
 *   both. Drivers: active, not deleted; the city filter uses the driver's
 *   own city. Sending counts the total first and reports progress per
 *   chunk (processed_count) live on admin.activity.
 * - Delivered by a queued job in chunks (stored + live + FCM per customer);
 *   the job claims the broadcast atomically, so it is sent at most once.
 * - 2026-12-23: audiences = any combination of regular customers, active
 *   PLUS customers (PlusEligibility, the pricing rule; mutually exclusive
 *   with regular) and drivers, with the presets all_customers / everyone.
 *   Groups are resolved at DELIVERY time (a scheduled message reaches who
 *   is eligible when it is sent). A recipient that already has this
 *   message stored is skipped, so a retried job never sends twice. Device
 *   tokens are unique platform-wide (device_tokens.token).
 */
class MarketingBroadcastService
{
    public function create(Admin $admin, array $data): MarketingBroadcast
    {
        if (! AdminPermissions::allows($admin, 'notifications.marketing')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
        // 2026-12-23: audiences (multi-select) win; recipient_type stays accepted for older callers.
        $selection = array_values(array_filter((array) ($data['audiences'] ?? []), 'is_string'));
        if ($selection !== [] && array_diff($selection, MarketingBroadcast::SELECTABLE) !== []) {
            throw new BusinessRuleException(__('validation.in', ['attribute' => 'audiences']), 422);
        }
        $groups = $selection !== [] ? MarketingBroadcast::normalizeAudiences($selection) : null;
        $recipients = $groups !== null ? self::recipientTypeFor($groups) : ($data['recipient_type'] ?? MarketingBroadcast::RECIPIENTS_CUSTOMERS);
        if (! in_array($recipients, MarketingBroadcast::RECIPIENT_TYPES, true)) {
            throw new BusinessRuleException(__('validation.in', ['attribute' => 'recipient_type']), 422);
        }
        $scheduledFor = ! empty($data['scheduled_for']) ? Carbon::parse($data['scheduled_for']) : null;
        if ($scheduledFor !== null && $scheduledFor->lte(now())) {
            $scheduledFor = null; // a time in the past means "now"
        }
        if (($data['audience'] ?? MarketingBroadcast::AUDIENCE_ALL) === MarketingBroadcast::AUDIENCE_CITY && empty($data['city_id'])) {
            throw new BusinessRuleException(__('validation.required', ['attribute' => 'city']), 422);
        }

        $broadcast = MarketingBroadcast::create([
            'admin_id' => $admin->id,
            'title' => ['ar' => $data['title']['ar'], 'en' => $data['title']['en']],
            'body' => ['ar' => $data['body']['ar'], 'en' => $data['body']['en']],
            'audience' => $data['audience'] ?? MarketingBroadcast::AUDIENCE_ALL,
            'recipient_type' => $recipients,
            'city_id' => ($data['audience'] ?? null) === MarketingBroadcast::AUDIENCE_CITY ? $data['city_id'] : null,
            'audiences' => $groups ?? MarketingBroadcast::normalizeAudiences(match ($recipients) {
                MarketingBroadcast::RECIPIENTS_DRIVERS => [MarketingBroadcast::GROUP_DRIVERS],
                MarketingBroadcast::RECIPIENTS_BOTH => [MarketingBroadcast::PRESET_EVERYONE],
                default => [MarketingBroadcast::PRESET_ALL_CUSTOMERS],
            }),
            'scheduled_for' => $scheduledFor,
        ]);
        AdminAudit::log('notifications.marketing_queued', $broadcast, [
            'audience' => $broadcast->audience, 'recipient_type' => $broadcast->recipient_type, 'city_id' => $broadcast->city_id,
            'audiences' => $broadcast->audiences, 'selection' => $selection, 'scheduled_for' => $scheduledFor?->toIso8601String(),
        ], $admin);

        $scheduledFor !== null
            ? SendMarketingBroadcast::dispatch($broadcast->id)->delay($scheduledFor)
            : SendMarketingBroadcast::dispatch($broadcast->id);

        return $broadcast->fresh();
    }

    /** @param  list<string>  $groups */
    public static function recipientTypeFor(array $groups): string
    {
        $customers = array_intersect($groups, [MarketingBroadcast::GROUP_REGULAR, MarketingBroadcast::GROUP_PLUS]) !== [];
        $drivers = in_array(MarketingBroadcast::GROUP_DRIVERS, $groups, true);

        return match (true) {
            $customers && $drivers => MarketingBroadcast::RECIPIENTS_BOTH,
            $drivers => MarketingBroadcast::RECIPIENTS_DRIVERS,
            default => MarketingBroadcast::RECIPIENTS_CUSTOMERS,
        };
    }

    /**
     * Recipient estimate for the admin form (counts only, no personal data):
     * unique recipients per group right now, and how many have an active device.
     *
     * @param  list<string>  $selection
     * @return array{groups: array<string, int>, total: int, with_device: int}
     */
    public function estimate(array $selection, ?string $scope = null, ?int $cityId = null): array
    {
        $probe = new MarketingBroadcast(['audience' => $scope ?? MarketingBroadcast::AUDIENCE_ALL, 'city_id' => $cityId]);
        $probe->audiences = MarketingBroadcast::normalizeAudiences($selection);
        $counts = [];
        $withDevice = 0;
        foreach ($this->groupsFor($probe) as $group => $query) {
            $counts[$group] = (clone $query)->count();
            $table = $query->getModel()->getTable();
            $morph = $query->getModel()->getMorphClass();
            $withDevice += (clone $query)->whereExists(fn ($t) => $t->selectRaw('1')->from('device_tokens')
                ->whereColumn('device_tokens.tokenable_id', $table.'.id')->where('device_tokens.tokenable_type', $morph)
                ->where('device_tokens.is_active', true))->count();
        }

        return ['groups' => $counts, 'total' => array_sum($counts), 'with_device' => $withDevice];
    }

    /** Scheduled messages whose time has come but whose delayed job never ran (lost worker): dispatch again. */
    public function dispatchDue(): int
    {
        $due = MarketingBroadcast::query()->where('status', MarketingBroadcast::STATUS_QUEUED)
            ->whereNotNull('scheduled_for')->where('scheduled_for', '<=', now()->subMinute())->pluck('id');
        foreach ($due as $id) {
            SendMarketingBroadcast::dispatch((int) $id); // the atomic claim keeps it single
        }

        return $due->count();
    }

    public function audience(MarketingBroadcast $broadcast): Builder
    {
        return User::query()
            ->whereNull('anonymized_at')
            ->where('is_active', true)
            ->where('account_status', '!=', User::ACCOUNT_SUSPENDED)
            ->when($broadcast->audience === MarketingBroadcast::AUDIENCE_CITY, fn ($q) => $q->whereHas(
                'addresses', fn ($a) => $a->where('is_default', true)->where('city_id', $broadcast->city_id)
            ));
    }

    /** Drivers who may receive marketing: active, not deleted; optional city filter on their own city. */
    public function driverAudience(MarketingBroadcast $broadcast): Builder
    {
        return Driver::query()
            ->where('is_active', true)
            ->when($broadcast->audience === MarketingBroadcast::AUDIENCE_CITY, fn ($q) => $q->where('city_id', $broadcast->city_id));
    }

    /** @return array<string, Builder> recipient group => query */
    public function groups(MarketingBroadcast $broadcast): array
    {
        return $this->groupsFor($broadcast);
    }

    /**
     * 2026-12-23: one query per selected group, evaluated NOW (delivery time).
     * Regular and PLUS are disjoint; customers and drivers are different
     * accounts, so the union never holds a recipient twice.
     *
     * @return array<string, Builder>
     */
    public function groupsFor(MarketingBroadcast $broadcast): array
    {
        $groups = [];
        foreach ($broadcast->audienceGroups() as $group) {
            $groups[$group] = match ($group) {
                MarketingBroadcast::GROUP_REGULAR => PlusEligibility::scopeUsers($this->audience($broadcast), false),
                MarketingBroadcast::GROUP_PLUS => PlusEligibility::scopeUsers($this->audience($broadcast), true),
                MarketingBroadcast::GROUP_DRIVERS => $this->driverAudience($broadcast),
            };
        }

        return $groups;
    }

    /**
     * In-app notifications actually saved for this message (2026-11-16):
     * counted from the notifications table, not assumed from the recipients.
     */
    public function storedCount(MarketingBroadcast $broadcast): int
    {
        return DatabaseNotification::query()
            ->where('type', 'marketing.message')
            ->where('data->marketing_broadcast_id', $broadcast->id)
            ->count();
    }

    /** Called by the job. Returns the number of recipients. */
    public function deliver(MarketingBroadcast $broadcast): int
    {
        $claimed = MarketingBroadcast::query()->whereKey($broadcast->id)->where('status', MarketingBroadcast::STATUS_QUEUED)
            // A scheduled message is not sent before its time (an early or duplicate job does nothing).
            ->where(fn ($q) => $q->whereNull('scheduled_for')->orWhere('scheduled_for', '<=', now()))
            ->update(['status' => MarketingBroadcast::STATUS_SENDING, 'started_at' => now()]);
        if ($claimed !== 1) {
            return 0; // already sent / being sent
        }
        $broadcast->refresh();

        $groups = $this->groups($broadcast);
        $counts = array_map(fn (Builder $query) => (clone $query)->count(), $groups);
        $total = array_sum($counts);
        MarketingBroadcast::query()->whereKey($broadcast->id)->update(['total_count' => $total, 'processed_count' => 0, 'push_enabled' => (bool) config('waffrli.push.enabled'), 'stored_count' => 0, 'audience_counts' => json_encode($counts)]);
        Realtime::admin('marketing.progress', $broadcast->id);

        $count = 0;
        try {
            foreach ($groups as $query) {
                $table = $query->getModel()->getTable();
                $query->select($table.'.*')->chunkById((int) config('waffrli.push.marketing_chunk', 500), function ($recipients) use ($broadcast, &$count) {
                    // 2026-12-23: never twice — skip anyone who already has this message stored
                    // (a retried or re-dispatched job resumes instead of resending).
                    $already = DatabaseNotification::query()->where('type', 'marketing.message')
                        ->where('data->marketing_broadcast_id', $broadcast->id)
                        ->where('notifiable_type', $recipients->first()?->getMorphClass())
                        ->whereIn('notifiable_id', $recipients->modelKeys())->pluck('notifiable_id')->map(fn ($id) => (int) $id)->all();
                    $fresh = $recipients->reject(fn ($r) => in_array((int) $r->getKey(), $already, true))->values();
                    if ($already !== []) {
                        MarketingBroadcast::query()->whereKey($broadcast->id)->increment('skipped_already_sent_count', count($already));
                    }
                    // Per recipient and channel (notification audit, 2026-11-13): one
                    // failing channel no longer stops the rest of the audience.
                    if ($fresh->isNotEmpty()) {
                        Notify::send($fresh, new MarketingMessage($broadcast));
                    }
                    $count += $recipients->count();
                    MarketingBroadcast::query()->whereKey($broadcast->id)->update(['processed_count' => $count, 'stored_count' => $this->storedCount($broadcast)]);
                    Realtime::admin('marketing.progress', $broadcast->id);
                }, $table.'.id', 'id');
            }
        } catch (\Throwable $e) {
            MarketingBroadcast::query()->whereKey($broadcast->id)->update(['status' => MarketingBroadcast::STATUS_FAILED, 'recipients_count' => $count, 'processed_count' => $count, 'stored_count' => $this->storedCount($broadcast), 'failure_reason' => mb_substr($e->getMessage(), 0, 250)]);
            Realtime::admin('marketing.progress', $broadcast->id);
            throw $e;
        }

        MarketingBroadcast::query()->whereKey($broadcast->id)->update(['status' => MarketingBroadcast::STATUS_SENT, 'recipients_count' => $count, 'processed_count' => $count, 'stored_count' => $this->storedCount($broadcast), 'sent_at' => now()]);
        Realtime::admin('marketing.progress', $broadcast->id);

        return $count;
    }
}
