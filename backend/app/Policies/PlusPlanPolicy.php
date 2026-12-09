<?php

namespace App\Policies;

use App\Models\PlusPlan;
use Illuminate\Contracts\Auth\Authenticatable;

/** Only the seeded commercial plan can be edited; no creation or deletion from admin. */
class PlusPlanPolicy extends AdminResourcePolicy
{
    protected ?string $viewPermission = 'plus.view';
    protected ?string $managePermission = 'plus.manage';
    protected bool $canCreate = false;
    protected bool $canUpdate = true;
    protected bool $canDelete = false;

    public function update(Authenticatable $actor, mixed $record = null): bool
    {
        return parent::update($actor, $record) && $record instanceof PlusPlan && $record->code === PlusPlan::DEFAULT_CODE;
    }
}
