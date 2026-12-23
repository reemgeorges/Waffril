<?php

namespace App\Policies;

/** WAFFRLI (2026-12-23) — store packages (bundles). Delete = soft delete. */
class StorePackagePolicy extends AdminResourcePolicy
{
    protected ?string $viewPermission = 'catalog.view';

    protected ?string $managePermission = 'catalog.manage';

    protected bool $canCreate = true;

    protected bool $canUpdate = true;

    protected bool $canDelete = true;
}
