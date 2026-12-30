<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\SsoRelinkingService;
use Illuminate\Console\Command;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;

/**
 * Lets deployment administrators restore a verified account's link to the configured provider.
 */
final class RelinkSsoIdentityCommand extends Command
{
    protected $signature = 'externa:relink-sso
        {email? : Local account email verified against the provider account}
        {subject? : Exact subject from the configured identity provider}';

    protected $description = 'Relink an account to the configured SSO provider';

    public function handle(ProviderConfigurationRepositoryContract $provider, SsoRelinkingService $links): int
    {
        if (! $provider->isEnabled()) {
            $this->error('Configure the identity provider before relinking.');

            return self::FAILURE;
        }

        $this->warn('Relinking ends existing browser sessions and revokes personal API keys and connected apps covered by recovery.');
        $email = $this->argument('email') ?? $this->ask('Local account email');
        $subject = $this->argument('subject') ?? $this->ask('Verified provider subject');
        $user = is_string($email) ? User::query()->where('email', trim($email))->first() : null;

        if ($user === null || ! is_string($email) || mb_strtolower(trim($email)) !== mb_strtolower(trim($user->email))
            || ! is_string($subject) || ! $links->linkByAdministrator($user, $provider->configuration()->issuer, $subject)) {
            $this->error('Unable to relink. Verify that the account is active, its mailbox change is confirmed, and neither side is already linked.');

            return self::FAILURE;
        }

        $this->info('SSO identity linked. Previous browser sessions, connected apps and personal keys covered by recovery have been revoked.');

        return self::SUCCESS;
    }
}
