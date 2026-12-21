<?php

namespace App\Http\Controllers\AppVersion;

use App\Http\Controllers\Controller;
use App\Http\Requests\Model\AppVersion\AppVersionCheckRequest;
use App\Http\Traits\GeneralTrait;
use App\Services\AppVersion\AppVersionService;

/**
 * WAFFRLI (2026-12-20) — public version check for the customer and driver
 * apps (no token: it runs before login). Advisory only; throttled per IP.
 */
class AppVersionController extends Controller
{
    use GeneralTrait;

    public function __construct(protected AppVersionService $versions) {}

    public function check(AppVersionCheckRequest $request, string $app)
    {
        return $this->apiResponse($this->versions->check(
            $app,
            (string) $request->input('platform'),
            (string) $request->input('version'),
            $request->filled('build') ? (int) $request->input('build') : null,
        ));
    }
}
