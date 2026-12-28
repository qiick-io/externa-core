<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Restores access for a person who lost every second factor. Recovery codes only sign in, so an
 * operator does this after verifying the person's identity outside the app.
 */
final class ResetFactorsCommand extends Command
{
    protected $signature = 'externa:reset-factors
        {email : Email of the account whose authenticator app, passkeys and password are reset}
        {--reason= : How the identity was verified, recorded in the activity log}
        {--operator= : Who runs this and the incident or ticket that authorises it, recorded in the activity log}
        {--dry-run : Show the factors without removing them}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Reset the second factors and password of an account after verifying its owner';

    public function handle(): int
    {
        $user = User::query()->where('email', trim((string) $this->argument('email')))->first();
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

        if (! $this->option('force') && ! $this->confirm('Remove these factors, reset the password and sign the account out everywhere?')) {
            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $reason, $operator, $passkeys): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $hadTotp = $locked->two_factor_confirmed_at !== null;
            $locked->passkeys()->delete();
            $locked->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                // The old password may be what was compromised: the person sets a new one with Forgot password.
                'password' => Str::random(64),
                'remember_token' => Str::random(60),
                // Ends every browser session of the account, whatever the session driver.
                'browser_session_version' => Str::uuid()->toString(),
            ])->save();

            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table((string) config('session.table'))
                    ->where('user_id', $locked->id)->delete();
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

        $this->info('Factors removed. The person sets a new password with Forgot password and then sets up a factor again.');

        return self::SUCCESS;
    }

    /** The account that runs this process; get_current_user() would name the owner of the script file. */
    private static function processUser(): string
    {
        $account = function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid()) : false;

        return is_array($account) ? $account['name'] : 'unavailable';
    }
}
