<?php

namespace App\Services\Auth;

use App\Models\DeviceToken;
use App\Models\PersonalAccessToken;
use App\Support\Auth\SessionPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (stale sessions) — ends sessions nobody has used for the
 * configured time (typically: signed out offline and the app never opened
 * again) and removes push tokens that were switched off long ago.
 *
 *  - One session at a time, deleted only if it is STILL unused at that
 *    moment: a phone that comes back during the run keeps its session.
 *  - Only the push tokens that session registered are switched off. Tokens
 *    without a known session (registered before the link existed) are
 *    switched off only when the account has no session left at all.
 *  - Customers, drivers and store accounts only; never admins.
 */
class StaleSessionCleaner
{
    /** @return array{sessions: int, push_tokens: int, orphan_push_tokens: int, old_push_tokens: int} */
    public function run(string $account, bool $dryRun, int $limit): array
    {
        $morph = SessionPolicy::morph($account);
        $counts = ['sessions' => 0, 'push_tokens' => 0, 'orphan_push_tokens' => 0, 'old_push_tokens' => 0];

        foreach ($this->stale($account, $morph)->orderBy('id')->limit($limit)->get(['id', 'tokenable_id']) as $session) {
            $counts['push_tokens'] += $dryRun ? $this->active($morph)->where('access_token_id', $session->id)->count()
                : $this->end($account, $morph, (int) $session->id, $counts['sessions']);
            $counts['sessions'] += $dryRun ? 1 : 0;
        }

        $orphans = $this->active($morph)->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereNotNull('access_token_id')->whereNotExists(fn ($s) => $this->sessionOf($s, $morph)->whereColumn('personal_access_tokens.id', 'device_tokens.access_token_id')))
            ->orWhere(fn (Builder $q) => $q->whereNull('access_token_id')->whereNotExists(fn ($s) => $this->sessionOf($s, $morph))));
        $counts['orphan_push_tokens'] = $dryRun ? $orphans->count() : $orphans->update(['is_active' => false, 'revoked_at' => now()]);

        $days = max(SessionPolicy::MIN_SESSION_DAYS, (int) config('waffrli.sessions.push_token_retention_days'));
        $old = DeviceToken::query()->where('tokenable_type', $morph)->where('is_active', false)->whereRaw('COALESCE(revoked_at, updated_at) < ?', [now()->subDays($days)]);
        $counts['old_push_tokens'] = $dryRun ? $old->count() : $old->delete();

        return $counts;
    }

    /** @return int push tokens switched off */
    private function end(string $account, string $morph, int $id, int &$ended): int
    {
        return DB::transaction(function () use ($account, $morph, $id, &$ended) {
            // The condition is repeated in the DELETE itself: a session used meanwhile stays.
            if ($this->stale($account, $morph)->whereKey($id)->delete() !== 1) {
                return 0;
            }
            $ended++;

            return $this->active($morph)->where('access_token_id', $id)->update(['is_active' => false, 'revoked_at' => now()]);
        }, 3);
    }

    private function stale(string $account, string $morph): Builder
    {
        return PersonalAccessToken::query()->where('tokenable_type', $morph)->whereRaw('COALESCE(last_used_at, created_at) < ?', [SessionPolicy::sessionCutoff($account)]);
    }

    private function active(string $morph): Builder
    {
        return DeviceToken::query()->where('tokenable_type', $morph)->where('is_active', true);
    }

    private function sessionOf($query, string $morph)
    {
        return $query->selectRaw('1')->from('personal_access_tokens')->where('personal_access_tokens.tokenable_type', $morph)
            ->whereColumn('personal_access_tokens.tokenable_id', 'device_tokens.tokenable_id');
    }
}
