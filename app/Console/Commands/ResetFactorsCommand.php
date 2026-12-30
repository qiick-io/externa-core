<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Auth\RevokeRecoveredAccountAccessAction;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Restores access for a person who lost every second factor. Recovery codes and staff approval
 * in the app cannot do this, so an operator does it after verifying the person's identity.
 */
final class ResetFactorsCommand extends Command
{
    protected $signature = 'externa:reset-factors
        {email : Email of the account whose authenticator app, passkeys and password are removed}
        {--reason= : How the identity was verified, recorded in the activity log}
        {--operator= : Who runs this and the incident or ticket that authorises it, recorded in the activity log}
        {--dry-run : Show the factors without removing them}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Remove the second factors and password of an account after verifying its owner';

    public function handle(RevokeRecoveredAccountAccessAction $revoke): int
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
        $operator = trim((string) $this->option('operator'));
        if ($reason === '' || $operator === '') {
            $this->error('Pass --reason with how you verified the identity of the account owner, and --operator with who you are and the ticket.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Remove these factors and the password, sign the account out everywhere, and revoke its API keys and connected apps?')) {
            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($user, $revoke, $reason, $operator, $passkeys): void {
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                $hadTotp = $locked->two_factor_confirmed_at !== null;
                // The continuity check reads the account as it is and is told the password goes too.
                $revoke->execute($locked, 'had their factors reset by an operator', shouldRevokeFactors: true, hasUsablePasswordAfterChange: false);
                // The old password may be what was compromised: the person sets a new one with Forgot password.
                if (! $locked->forceFill(['password' => null])->save()) {
                    throw new RuntimeException('Unable to remove the account password.');
                }

                // Written even where the activity log is switched off: no reset without its record.
                $entry = activity()
                    ->enableLogging()
                    ->useLog('auth')
                    ->performedOn($locked)
                    ->event('second_factors_reset')
                    ->withProperties([
                        'source' => 'cli', 'reason' => $reason, 'operator' => $operator,
                        'os_user' => self::processUser(), 'host' => gethostname(),
                        'had_authenticator' => $hadTotp, 'passkeys' => $passkeys,
                    ])
                    ->log('Second factors reset by an operator');
                if (! $entry instanceof Model || ! $entry->exists) {
                    throw new RuntimeException('The activity log did not record the reset; nothing was changed.');
                }
            });
        } catch (ValidationException $exception) {
            $this->error((string) collect($exception->errors())->flatten()->first());

            return self::FAILURE;
        }

        $this->info('Factors and password removed. Browser sessions, connected apps and personal keys covered by recovery revoked. The person sets a new password with Forgot password and then sets up a factor again.');

        return self::SUCCESS;
    }

    /** The account that runs this process; get_current_user() would name the owner of the script file. */
    private static function processUser(): string
    {
        $account = function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid()) : false;

        return is_array($account) ? $account['name'] : 'unavailable';
    }
}
