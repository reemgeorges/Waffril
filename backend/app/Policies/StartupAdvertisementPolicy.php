<?php

namespace App\Policies;

/** Same app-content permission as home sliders and content pages; no new role assignments. */
class StartupAdvertisementPolicy extends AdminResourcePolicy
{
    protected ?string $viewPermission = 'content.manage';

    protected ?string $managePermission = 'content.manage';
}
