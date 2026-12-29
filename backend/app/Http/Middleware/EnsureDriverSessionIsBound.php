<?php

namespace App\Http\Middleware;

use App\Exceptions\BusinessRuleException;
use App\Http\Traits\GeneralTrait;
use App\Services\Driver\DriverSessionService;
use Closure;
use Illuminate\Http\Request;

/**
 * WAFFRLI (2026-12-29) — once `drivers.single_device_required` is on, a
 * session that is not linked to an app installation (an older app version) is
 * refused. Off by default: then this does nothing.
 */
class EnsureDriverSessionIsBound
{
    use GeneralTrait;

    public function handle(Request $request, Closure $next)
    {
        if (DriverSessionService::needsBinding($request->user('driver'))) {
            return $this->handleException(new BusinessRuleException(__('messages.driver.session.update_required'), 403, errorCode: 'driver_app_update_required'));
        }

        return $next($request);
    }
}
