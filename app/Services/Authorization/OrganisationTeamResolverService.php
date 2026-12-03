<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\Organisation;
use Spatie\Permission\DefaultTeamResolver;

/** Supplies the installation team until an explicit, verified organisation context is selected. */
class OrganisationTeamResolverService extends DefaultTeamResolver
{
    protected int|string|null $teamId = Organisation::DEFAULT_ID;
}
