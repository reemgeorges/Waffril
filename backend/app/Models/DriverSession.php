<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Which app installation holds (or held) a driver's token. See DriverSessionService. */
class DriverSession extends Model
{
    public const ENDED_REPLACED = 'replaced';

    public const ENDED_RENEWED = 'renewed';

    public const ENDED_SIGNED_OUT = 'signed_out';

    /** The token was already gone: deactivated, password reset, expired or cleaned up. */
    public const ENDED_GONE = 'gone';

    protected $fillable = ['driver_id', 'active_driver_id', 'access_token_id', 'token_hash', 'installation_hash', 'channel_key', 'device_name', 'started_at', 'ended_at', 'end_reason'];

    protected $hidden = ['token_hash', 'installation_hash', 'channel_key'];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];
}
