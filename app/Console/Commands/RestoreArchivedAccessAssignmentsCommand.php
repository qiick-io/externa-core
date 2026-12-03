<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Roles\RestoreArchivedAccessAssignmentsAction;
use Illuminate\Console\Command;
use LogicException;

/** Restores assignments archived by the upgrade after the user relinquishes super-admin. */
final class RestoreArchivedAccessAssignmentsCommand extends Command
{
    protected $signature = 'externa:restore-access-assignments {userId : The user’s numeric ID}';

    protected $description = 'Restore the archived role assignments and group memberships of a former super-admin';

    public function handle(RestoreArchivedAccessAssignmentsAction $restore): int
    {
        $userId = filter_var($this->argument('userId'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($userId === false) {
            $this->error('Enter a valid user ID.');

            return self::INVALID;
        }

        try {
            $restored = $restore->execute($userId);
        } catch (LogicException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Restored {$restored} archived assignments.");

        return self::SUCCESS;
    }
}
