<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Http\Requests\Model\Driver\DriverLocationRequest;
use App\Http\Traits\GeneralTrait;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\DriverMovementService;

class DriverLocationController extends Controller
{
    use GeneralTrait;

    use GeneralTrait;

    public function __construct(protected DriverDeliveryService $deliveries, protected DriverMovementService $movement) {}

    public function update(DriverLocationRequest $request)
    {
        try {
            $tracking = null;
            if ($request->filled('sample_id')) {
                $result = $this->movement->record($request->user('driver'), $request->validated());
                $driver = $result['driver'];
                $tracking = $result['tracking'];
            } else {
                // Legacy clients retain last-position and active-delivery-only semantics.
                $driver = $this->deliveries->updateLocation($request->user('driver'), (float) $request->input('lat'), (float) $request->input('lng'));
            }

            $payload = [
                'message' => __('messages.driver.location_updated'),
                'location' => ['lat' => $driver->last_lat === null ? null : (float) $driver->last_lat, 'lng' => $driver->last_lng === null ? null : (float) $driver->last_lng, 'recorded_at' => $driver->last_location_at?->toIso8601String()],
            ];
            if ($tracking !== null) {
                $payload['tracking'] = $tracking;
            }

            return $this->apiResponse($payload);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}
