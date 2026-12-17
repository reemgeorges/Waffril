<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Http\Requests\Model\Driver\DriverRouteRequest;
use App\Http\Traits\GeneralTrait;
use App\Services\Driver\DriverNavigationService;

/** WAFFRLI (2026-12-17) — navigation route for the driver's own active order. */
class DriverRouteController extends Controller
{
    use GeneralTrait;

    public function __construct(protected DriverNavigationService $navigation) {}

    public function show(DriverRouteRequest $request, string $order)
    {
        try {
            return $this->apiResponse(['route' => $this->navigation->route($request->user('driver'), $order, $request->validated())]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}
