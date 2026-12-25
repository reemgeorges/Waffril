<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Http\Requests\Model\Driver\DriverTripFixRequest;
use App\Http\Resources\Model\Driver\DriverTripResource;
use App\Http\Traits\GeneralTrait;
use App\Models\DriverTrip;
use App\Services\Driver\DriverNavigationService;
use App\Services\Driver\DriverTripService;
use Illuminate\Http\Request;

/**
 * WAFFRLI (2026-12-20) — the driver's trip: current trip, return decision
 * (return to office / end without return), office arrival, route to the
 * current destination and trip history with earnings.
 */
class DriverTripController extends Controller
{
    use GeneralTrait;

    public function __construct(protected DriverTripService $trips, protected DriverNavigationService $navigation) {}

    protected function run(\Closure $callback)
    {
        try {
            return $this->apiResponse($callback());
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function current(Request $request)
    {
        return $this->run(function () use ($request) {
            $trip = $this->trips->openTrip($request->user('driver')->id);

            return ['trip' => $trip ? DriverTripResource::make($trip) : null];
        });
    }

    public function history(Request $request)
    {
        return $this->run(function () use ($request) {
            // 2026-12-24 (phase 5): optional ?include_cancelled=1 adds cancelled trips; the default stays completed only.
            $request->validate(['include_cancelled' => ['nullable', 'boolean']]);
            $statuses = $request->boolean('include_cancelled') ? [DriverTrip::STATUS_COMPLETED, DriverTrip::STATUS_CANCELLED] : [DriverTrip::STATUS_COMPLETED];
            $page = DriverTrip::query()->where('driver_id', $request->user('driver')->id)
                ->whereIn('status', $statuses)->with(DriverTripResource::WITH)
                ->orderByDesc('id')->paginate(min(max((int) $request->query('per_page', 20), 1), 50));

            return [
                'trips' => $page->getCollection()->map(fn ($trip) => DriverTripResource::make($trip))->values(),
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ];
        });
    }

    /** 2026-12-23: locks the OSRM return distance from the driver's current valid position (optional fix body). */
    public function returnToOffice(DriverTripFixRequest $request)
    {
        return $this->run(fn () => [
            'message' => __('messages.driver.trip.return_started'),
            'trip' => DriverTripResource::make($this->trips->startReturn($request->user('driver'), $request->validated())),
        ]);
    }

    public function finish(DriverTripFixRequest $request)
    {
        return $this->run(fn () => [
            'message' => __('messages.driver.trip.finished'),
            'trip' => DriverTripResource::make($this->trips->finishWithoutReturn($request->user('driver'), $request->validated())),
        ]);
    }

    public function arrivedAtOffice(DriverTripFixRequest $request)
    {
        return $this->run(fn () => [
            'message' => __('messages.driver.trip.arrived_office'),
            'trip' => DriverTripResource::make($this->trips->arriveAtOffice($request->user('driver'), $request->validated())),
        ]);
    }

    /** Route to the current destination: the office while returning, else the next open order's stop. */
    public function route(DriverTripFixRequest $request)
    {
        return $this->run(fn () => ['route' => $this->navigation->tripRoute($request->user('driver'), $request->validated())]);
    }
}
