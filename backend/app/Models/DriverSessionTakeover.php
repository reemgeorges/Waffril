<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A pending "sign out the other device?" question: hashed, short-lived, used once. See DriverSessionService. */
class DriverSessionTakeover extends Model
{
    protected $fillable = ['driver_id', 'challenge_hash', 'installation_hash', 'credential_hash', 'access_token_ids', 'expires_at'];

    protected $hidden = ['challenge_hash', 'installation_hash', 'credential_hash'];

    protected $casts = ['access_token_ids' => 'array', 'expires_at' => 'datetime'];
}
