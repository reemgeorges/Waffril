<?php

namespace App\Policies;

/**
 * WAFFRLI (driver phase 7). Decided only through RestaurantPaymentClaimService.
 */
class RestaurantPaymentClaimPolicy extends AdminResourcePolicy
{
    protected ?string $viewPermission = 'settlements.manage';

    protected ?string $managePermission = null;

    protected bool $canCreate = false;

    protected bool $canUpdate = false;

    protected bool $canDelete = false;
}
