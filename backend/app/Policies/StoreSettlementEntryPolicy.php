<?php

namespace App\Policies;

/**
 * WAFFRLI (2027-01-02). Written only by StoreSettlementService.
 */
class StoreSettlementEntryPolicy extends AdminResourcePolicy
{
    protected ?string $viewPermission = 'settlements.manage';

    protected ?string $managePermission = null;

    protected bool $canCreate = false;

    protected bool $canUpdate = false;

    protected bool $canDelete = false;
}
