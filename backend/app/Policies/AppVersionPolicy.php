<?php

namespace App\Policies;

use App\Support\Auth\PlatformPermissions;

/** 2026-12-20 — app version policies: platform settings permission; four fixed rows (no create/delete). */
class AppVersionPolicy extends AdminResourcePolicy
{
    protected ?string $managePermission = PlatformPermissions::SETTINGS_MANAGE;

    protected bool $canCreate = false;

    protected bool $canDelete = false;
}
