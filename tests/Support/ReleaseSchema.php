<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Pdo\Mysql;
use RuntimeException;

/**
 * A released schema built from the tag's own `database/migrations/` (taken with `git archive`,
 * the working tree is not touched), for the upgrade rehearsals in tests/Upgrade.
 */
final class ReleaseSchema
{
    public static function lastTag(): string
    {
        foreach (['origin/main', 'main'] as $mainRef) {
            $describe = Process::path(base_path())->run(['git', 'describe', '--tags', '--abbrev=0', '--match', 'v*', $mainRef]);

            if ($describe->successful()) {
                return trim($describe->output());
            }
        }

        throw new RuntimeException('No v* release tag reachable from main: fetch main and the tags first.');
    }

    /**
     * Rebuilds the default connection's database with the release's migrations only. The release
     * itself was installed where keyless tables were allowed.
     */
    public static function migrateFresh(string $tag): void
    {
        $releaseTree = sys_get_temp_dir().'/externa-release-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($releaseTree);

        try {
            Process::path(base_path())
                ->run('git archive '.escapeshellarg($tag).' database/migrations | tar -x -C '.escapeshellarg($releaseTree))
                ->throw();

            Artisan::call('migrate:fresh', ['--path' => $releaseTree.'/database/migrations', '--realpath' => true, '--force' => true, '--drop-views' => true]);
        } finally {
            File::deleteDirectory($releaseTree);
        }
    }

    /**
     * Runs the callback as managed MySQL (Laravel Cloud) would, which refuses keyless tables
     * (error 3750).
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function requiringPrimaryKeys(Closure $callback): mixed
    {
        return self::withMysqlSession(['sql_require_primary_key' => 'ON'], $callback);
    }

    /**
     * Runs the callback with MySQL session variables set on every connection it opens: db:wipe
     * (migrate:fresh) disconnects, so a plain SET SESSION would not outlive it. Elsewhere the
     * callback runs as is. The connection is rebuilt after, without them.
     *
     * @template TResult
     *
     * @param  array<string, string>  $variables
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function withMysqlSession(array $variables, Closure $callback): mixed
    {
        if (DB::getDriverName() !== 'mysql') {
            return $callback();
        }

        $name = DB::getDefaultConnection();
        $configuration = config("database.connections.{$name}");
        $assignments = collect($variables)->map(fn (string $value, string $variable): string => "{$variable} = {$value}")->implode(', ');
        config(["database.connections.{$name}.options" => [...$configuration['options'] ?? [], Mysql::ATTR_INIT_COMMAND => "SET SESSION {$assignments}"]]);
        DB::purge($name);

        try {
            return $callback();
        } finally {
            config(["database.connections.{$name}" => $configuration]);
            DB::purge($name);
        }
    }
}
