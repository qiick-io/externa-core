<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;

/** Changes the installation's display name while preserving its access boundary. */
final class RenameInstallationOrganisationAction
{
    public function execute(string $name): void
    {
        Organisation::query()->findOrFail(Organisation::DEFAULT_ID)->forceFill(['name' => $name])->save();
    }
}
