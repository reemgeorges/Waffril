<?php

namespace App\Models;

use App\Support\Auth\SessionPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Phase 2A (2026-10-25). Lightweight, polymorphic device/token metadata
 * record — not a lifecycle-managed CRUD resource, so it intentionally does
 * not extend BaseModel (no soft deletes, no file-attribute cleanup, no
 * dynamic filtering overhead needed here).
 */
class DeviceToken extends Model
{
    protected $fillable = [
        'tokenable_type',
        'tokenable_id',
        'token',
        'platform',
        'device_name',
        'device_id',
        'access_token_id',
        'is_active',
        'last_seen_at',
        'revoked_at',
        'meta',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_seen_at' => 'datetime',
        'revoked_at' => 'datetime',
        'meta' => 'array',
    ];

    public function tokenable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Tokens of this kind of account a push may go to: switched on, and the session that registered them
     * still exists. With the push pause on, that session must also have been used recently; a token without
     * a known session (older registration) then follows the account's sessions.
     */
    public function scopeDeliverable(Builder $query, string $morph): Builder
    {
        $cutoff = SessionPolicy::pushCutoff($morph);
        $session = fn ($sub) => $sub->selectRaw('1')->from('personal_access_tokens')
            ->where('personal_access_tokens.tokenable_type', $morph)
            ->whereColumn('personal_access_tokens.tokenable_id', 'device_tokens.tokenable_id')
            ->where(fn ($q) => $q->whereNull('personal_access_tokens.expires_at')->orWhere('personal_access_tokens.expires_at', '>', now()))
            ->when($cutoff !== null, fn ($q) => $q->whereRaw('COALESCE(personal_access_tokens.last_used_at, personal_access_tokens.created_at) >= ?', [$cutoff]));

        return $query->where('device_tokens.tokenable_type', $morph)->where('device_tokens.is_active', true)->where(fn (Builder $q) => $q
            ->whereExists(fn ($sub) => $session($sub)->whereColumn('personal_access_tokens.id', 'device_tokens.access_token_id'))
            ->orWhere(fn (Builder $q) => $q->whereNull('device_tokens.access_token_id')->when($cutoff !== null, fn (Builder $q) => $q->whereExists($session))));
    }
}
