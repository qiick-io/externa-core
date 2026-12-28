<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RevokeUnprovenUserCredentialsAction;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Restores access for a person who lost every second factor. Recovery codes and staff approval
 * in the app cannot do this, so an operator does it after verifying the person's identity.
 */
final class ResetFactorsCommand extends Command
{
    protected $signature = 'externa:reset-factors
        {email : Email of the account whose authenticator app and passkeys are removed}
        {--reason= : How the identity was verified, recorded in the activity log}
        {--dry-run : Show the factors without removing them}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Remove the authenticator app and passkeys of an account after verifying its owner';

    public function handle(RevokeUnprovenUserCredentialsAction $revoke): int
    {
        $user = User::query()->where('email', User::normaliseEmail((string) $this->argument('email')))->first();
        if ($user === null) {
            $this->error('No account has this email.');

            return self::FAILURE;
        }

        $passkeys = $user->passkeys()->count();
        $this->line(sprintf('Authenticator app: %s. Passkeys: %d.', $user->two_factor_confirmed_at !== null ? 'yes' : 'no', $passkeys));

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('Pass --reason with how you verified the identity of the account owner.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Remove these factors and sign the account out everywhere?')) {
            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($user, $revoke, $reason, $passkeys): void {
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                $hadTotp = $locked->two_factor_confirmed_at !== null;
                $revoke->execute($locked, shouldRevokeApiCredentials: false, shouldRevokeTotp: true);

                activity()
                    ->useLog('auth')
                    ->performedOn($locked)
                    ->event('second_factors_reset')
                    ->withProperties(['source' => 'cli', 'reason' => $reason, 'had_authenticator' => $hadTotp, 'passkeys' => $passkeys])
                    ->log('Second factors reset by an operator');
            });
        } catch (ValidationException $exception) {
            $this->error((string) collect($exception->errors())->flatten()->first());

            return self::FAILURE;
        }

        $this->info('Factors removed. The person signs in with their password and sets up a factor again.');

        return self::SUCCESS;
    }
}
