<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2026-12-20) — version policy of one mobile app on one platform.
 * Four fixed rows (customer/driver × android/ios); never created or
 * deleted from the panel, only edited and enabled/disabled.
 */
class AppVersion extends BasePlatformModel
{
    public const APPS = ['customer', 'driver', 'store'];

    public const PLATFORMS = ['android', 'ios'];

    public const MODE_OPTIONAL = 'optional';

    public const MODE_MANDATORY = 'mandatory';

    protected $table = 'app_versions';

    protected $fillable = [
        'is_enabled', 'latest_version', 'latest_build', 'min_supported_version', 'min_supported_build',
        'update_mode', 'store_url', 'message', 'updated_by_admin_id',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'latest_build' => 'integer',
        'min_supported_build' => 'integer',
        'message' => 'array',
    ];

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id')->withTrashed();
    }
}
