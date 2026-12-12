<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Providers\McpOAuthServiceProvider;
use App\Services\Mcp\McpOAuthRefreshTokenRepositoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Laravel\Passport\Console\PurgeCommand;
use Laravel\Passport\Passport;

/**
 * `passport:purge` for the MCP OAuth server, bound in place of Passport's command by
 * {@see McpOAuthServiceProvider}.
 *
 * Passport deletes revoked refresh tokens and the revoked access tokens they belong to at once.
 * A rotated refresh token is revoked but stays usable for replay until it expires, and replay
 * detection (RFC 9700 §4.14.2, {@see McpOAuthRefreshTokenRepositoryService})
 * finds the token family through those two rows. So a refresh token, revoked or not, keeps its
 * row and its access token's row until it expires. After that, League refuses it on the expiry
 * sealed inside it, before any lookup, and the rows are no longer needed. Device codes are off in
 * Externa, so there are none to purge.
 */
final class PurgeMcpOAuthTokensCommand extends PurgeCommand
{
    public function handle(): void
    {
        $revoked = $this->option('revoked') || ! $this->option('expired');

        $expired = $this->option('expired') || ! $this->option('revoked')
            ? Date::now()->subHours((int) $this->option('hours'))
            : false;

        $now = Date::now();

        $constraint = fn (Builder $query): Builder => $query
            ->when($revoked, fn () => $query->orWhere('revoked', true))
            ->when($expired, fn () => $query->orWhere('expires_at', '<', $expired));

        Passport::token()->newQuery()
            ->where($constraint)
            ->whereDoesntHave('refreshToken', fn (Builder $query): Builder => $query
                ->where(fn (Builder $query): Builder => $query
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now)))
            ->delete();

        Passport::authCode()->newQuery()->where($constraint)->delete();
        Passport::refreshToken()->newQuery()->where($constraint)->where('expires_at', '<=', $now)->delete();

        $this->components->info(sprintf('Purged %s.', implode(' and ', array_filter([
            $revoked ? 'revoked items' : null,
            $expired ? "items expired for more than {$expired->longAbsoluteDiffForHumans()}" : null,
        ]))));
    }
}
