<?php

namespace App\Policies;

/**
 * 2026-12-20 — ordering blocks: viewing needs customers.view, blocking and
 * unblocking customers.block_ordering (through the resource's own
 * actions). Rows are never edited or deleted: they are the history.
 */
class CustomerOrderBlockPolicy extends AdminResourcePolicy
{
    protected ?string $viewPermission = 'customers.view';

    protected ?string $managePermission = 'customers.block_ordering';

    protected bool $canCreate = false;

    protected bool $canUpdate = false;

    protected bool $canDelete = false;
}
