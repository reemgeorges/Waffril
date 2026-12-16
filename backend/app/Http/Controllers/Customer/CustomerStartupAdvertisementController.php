<?php

namespace App\Http\Controllers\Customer;

use App\Services\Customer\CustomerStartupAdvertisementService;
use Illuminate\Http\Request;

/** Authenticated, read-only: the advertisement to show once at app start (or null). */
class CustomerStartupAdvertisementController extends CustomerController
{
    public function __invoke(Request $request, CustomerStartupAdvertisementService $ads)
    {
        return $this->respond(fn () => ['advertisement' => $ads->current($this->customer($request))]);
    }
}
