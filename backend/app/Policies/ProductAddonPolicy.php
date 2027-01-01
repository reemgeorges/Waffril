<?php

namespace App\Policies;

/**
 * WAFFRLI (2027-01-05). Delete = soft delete, refused while products use the add-on (ProductAddonService).
 */
class ProductAddonPolicy extends AdminResourcePolicy
{
    protected ?string $viewPermission = 'catalog.view';

    protected ?string $managePermission = 'catalog.manage';

    protected bool $canCreate = true;

    protected bool $canUpdate = true;

    protected bool $canDelete = true;
}
