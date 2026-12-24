<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Traits\GeneralTrait;
use App\Models\StoreAccount;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

/** WAFFRLI Store Application (2026-12-26, phase 6) — shared plumbing: envelope, identity, pagination. */
abstract class StoreController extends Controller
{
    use GeneralTrait;

    protected function respond(callable $action)
    {
        try {
            return $this->apiResponse($action());
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    protected function account(Request $request): StoreAccount
    {
        return $request->user('store');
    }

    protected function perPage(Request $request, int $default = 20): int
    {
        return min(max((int) $request->query('per_page', $default), 1), 50);
    }

    /** @return array{current_page: int, per_page: int, total: int, last_page: int} */
    protected function pagination(LengthAwarePaginator $page): array
    {
        return ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()];
    }
}
