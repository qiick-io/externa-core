<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/** Recover verification when the operator independently confirms mailbox ownership. */
final class VerifyUserEmailCommand extends Command
{
    protected $signature = 'externa:verify-user-email
        {email : Current account email address}
        {--force : Confirm independently established mailbox ownership without prompting}';

    protected $description = 'Record independently verified email ownership and clear earlier authentication factors';

    public function handle(): int
    {
        $email = User::normaliseEmail((string) $this->argument('email'));
        $user = User::query()->where('email', $email)->where('is_active', true)->first();

        if ($user === null) {
            $this->error('No active account matches that email address.');

            return self::FAILURE;
        }

        if ($user->hasVerifiedEmail()) {
            $this->info('The current address is already verified.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Have you confirmed control of the current mailbox and approved clearing its earlier factors?')) {
            return self::FAILURE;
        }

        try {
            $isVerified = $user->markEmailAsVerifiedByOperator();
        } catch (ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! $isVerified) {
            $this->error('The account email changed. Confirm ownership again before retrying.');

            return self::FAILURE;
        }

        activity('auth')->performedOn($user)->event('email_ownership_verified_by_operator')->log('Email ownership verified by operator');
        $this->info('Email ownership verified.');

        return self::SUCCESS;
    }
}
