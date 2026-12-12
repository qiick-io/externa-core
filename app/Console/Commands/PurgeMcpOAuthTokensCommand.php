<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Providers\McpOAuthServiceProvider;
use App\Services\Mcp\McpOAuthRefreshTokenRepositoryService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Laravel\Passport\Console\PurgeCommand;
use Laravel\Passport\Passport;

/**
 * `passport:purge` for the MCP OAuth server, bound in place of Passport's command by
 * {@see McpOAuthServiceProvider} and scheduled daily in `routes/console.php`
 * (F9; the framework name stays, F6 exception).
 *
 * Passport deletes revoked refresh tokens and the revoked access tokens they belong to at once.
 * A rotated refresh token is revoked but can still be replayed until it expires, and replay
 * detection (RFC 9700 §4.14.2, {@see McpOAuthRefreshTokenRepositoryService})
 * finds the token family through those two rows. So a refresh token, revoked or not, keeps its
 * row and its access token's row until {@see self::LINEAGE_GRACE_SECONDS} after it expires.
 * League accepts a refresh token through its expiry second (`expire_time < time()` refuses), and
 * the margin covers a refresh request still in flight while this runs; after it, League refuses
 * the token on the expiry sealed inside it, before any lookup.
 *
 * Rows are deleted in chunks of {@see self::CHUNK_SIZE}, so a backlog never holds a long lock.
 * `--dry-run` counts and deletes nothing. A refresh token without an expiry (never written by
 * Passport's issuance; only possible in imported data) is never purged: the run reports how many
 * there are, and an operator revokes the grant and deletes them by hand. Device codes are off in
 * Externa, so there are none to purge.
 */
final class PurgeMcpOAuthTokensCommand extends PurgeCommand
{
    public const int CHUNK_SIZE = 1000;

    public const int LINEAGE_GRACE_SECONDS = 300;

    public function __construct()
    {
        $this->signature .= "\n                            {--dry-run : Report what would be purged and delete nothing}";

        parent::__construct();
    }

    public function handle(): void
    {
        $revoked = $this->option('revoked') || ! $this->option('expired');

        $expired = $this->option('expired') || ! $this->option('revoked')
            ? Date::now()->subHours((int) $this->option('hours'))
            : false;

        $lineageCutoff = Date::now()->subSeconds(self::LINEAGE_GRACE_SECONDS);

        $constraint = fn (Builder $query): Builder => $query
            ->when($revoked, fn () => $query->orWhere('revoked', true))
            ->when($expired, fn () => $query->orWhere('expires_at', '<', $expired));

        $counts = [
            'access tokens' => $this->purge(static fn (): Builder => Passport::token()->newQuery()
                ->where($constraint)
                ->whereDoesntHave('refreshToken', fn (Builder $query): Builder => $query
                    ->where(fn (Builder $query): Builder => $query
                        ->whereNull('expires_at')
                        ->orWhere('expires_at', '>=', $lineageCutoff)))),
            'authorization codes' => $this->purge(static fn (): Builder => Passport::authCode()->newQuery()->where($constraint)),
            'refresh tokens' => $this->purge(static fn (): Builder => Passport::refreshToken()->newQuery()
                ->where($constraint)
                ->where('expires_at', '<', $lineageCutoff)),
        ];

        $withoutExpiry = Passport::refreshToken()->newQuery()->whereNull('expires_at')->count();

        $this->components->info(sprintf(
            '%s %s.',
            $this->option('dry-run') ? 'Would purge' : 'Purged',
            implode(', ', array_map(static fn (string $rows, int $count): string => "{$count} {$rows}", array_keys($counts), $counts)),
        ));

        if ($withoutExpiry > 0) {
            $this->components->warn("{$withoutExpiry} refresh tokens have no expiry and are never purged: revoke their grants and delete them by hand.");
        }
    }

    /**
     * Delete what the query selects, one chunk of keys at a time; the number of rows.
     *
     * @template TModel of Model
     *
     * @param  Closure(): Builder<TModel>  $rows
     */
    private function purge(Closure $rows): int
    {
        if ($this->option('dry-run')) {
            return $rows()->count();
        }

        $deleted = 0;

        do {
            $ids = $rows()->limit(self::CHUNK_SIZE)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : $rows()->getModel()->newQuery()->whereKey($ids)->delete();
        } while ($ids->count() === self::CHUNK_SIZE);

        return $deleted;
    }
}
