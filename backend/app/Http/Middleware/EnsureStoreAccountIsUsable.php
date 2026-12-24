<?php

namespace App\Http\Middleware;

use App\Http\Traits\GeneralTrait;
use App\Models\StoreAccount;
use App\Services\StoreApp\StoreAuthService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

/**
 * WAFFRLI (2026-12-26, phase 6) — after `auth:store` + `guard.identity:store`.
 * A deactivated or suspended account, and every account of a store whose
 * application was switched off, is refused on each request (403 with a
 * stable code) even with a valid token. With `password` it also requires
 * that the temporary password was replaced.
 */
class EnsureStoreAccountIsUsable
{
    use GeneralTrait;

    public function __construct(protected StoreAuthService $auth) {}

    public function handle(Request $request, Closure $next, ?string $require = null)
    {
        $account = $request->user('store');
        if (! $account instanceof StoreAccount || ! $account->tokenCan('store')) {
            throw new AuthenticationException('Unauthenticated.', ['store']);
        }
        try {
            $this->auth->assertUsable($account);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
        if ($require === 'password' && $account->must_change_password) {
            return response()->json(['data' => null, 'status' => false, 'error' => __('fulfilment.errors.password_change_required'), 'statusCode' => 403, 'error_code' => 'password_change_required'], 403);
        }
        // Coarse on purpose: "last seen" in the dashboard, at most one write per five minutes.
        if ($account->last_activity_at === null || $account->last_activity_at->lt(now()->subMinutes(5))) {
            StoreAccount::query()->whereKey($account->id)->toBase()->update(['last_activity_at' => now()]);
        }

        return $next($request);
    }
}
