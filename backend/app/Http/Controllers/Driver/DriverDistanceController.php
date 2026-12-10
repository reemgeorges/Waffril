<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Http\Traits\GeneralTrait;
use App\Support\Settings\PlatformSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Read-only daily movement totals for the authenticated driver. */
class DriverDistanceController extends Controller
{
    use GeneralTrait;

    public function today(Request $request)
    {
        try {
            $timezone = PlatformSettings::timezone();
            $date = Carbon::now($timezone)->toDateString();
            $row = DB::table('driver_daily_distances')
                ->where('driver_id', $request->user('driver')->id)
                ->where('business_date', $date)
                ->first(['total_m', 'on_order_m', 'idle_m', 'transition_m', 'segments']);

            return $this->apiResponse([
                'date' => $date,
                'timezone' => $timezone,
                'total_m' => (int) ($row->total_m ?? 0),
                'on_order_m' => (int) ($row->on_order_m ?? 0),
                'idle_m' => (int) ($row->idle_m ?? 0),
                'transition_m' => (int) ($row->transition_m ?? 0),
                'segments' => (int) ($row->segments ?? 0),
            ])->header('Cache-Control', 'private, no-store');
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}
