<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Roles\BackfillAccessGroupsAction;
use App\Services\Authorization\AccessGroupUpgradePlanService;
use Illuminate\Console\Command;

/** Previews the released assignments or backfills them while group and role writes are paused. */
final class BackfillAccessGroupsCommand extends Command
{
    protected $signature = 'externa:backfill-access-groups {--dry-run : List groups and assignments without writing}';

    protected $description = 'Prepare existing groups and competing super-admin assignments for Access';

    public function handle(AccessGroupUpgradePlanService $plans, BackfillAccessGroupsAction $backfill): int
    {
        if ($this->option('dry-run')) {
            $this->line(json_encode($plans->plan(), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $backfill->execute();

        return self::SUCCESS;
    }
}
