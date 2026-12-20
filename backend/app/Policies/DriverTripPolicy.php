<?php

namespace App\Policies;

/**
 * 2026-12-20 — driver trips: trips.view to see them; return requests and
 * overrides need trips.manage, earnings review/settlement trips.settle
 * (checked by the resource actions). Trips are never created, edited or
 * deleted from the panel.
 */
class DriverTripPolicy extends AdminResourcePolicy
{
    protected ?string $viewPermission = 'trips.view';

    protected ?string $managePermission = 'trips.manage';

    protected bool $canCreate = false;

    protected bool $canUpdate = false;

    protected bool $canDelete = false;
}
