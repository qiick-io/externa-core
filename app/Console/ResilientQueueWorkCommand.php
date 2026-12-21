<?php

declare(strict_types=1);

namespace App\Console;

use App\Services\ResilientQueueWorkerService;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\MySqlConnection;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Keeps Laravel's queue:work daemon polling through a MySQL outage without replaying a reserved job.
 *
 * Bound over the framework WorkCommand so operators keep the same `queue:work` entry point.
 * Lives in App\Console, not Commands, so Artisan does not register a second `queue:work`.
 * The `--once` path stays on the parent so `queue:listen` is unchanged.
 */
final class ResilientQueueWorkCommand extends WorkCommand
{
    /**
     * The daemon performs its own guarded check, including at startup.
     */
    protected function downForMaintenance(): bool
    {
        return (bool) $this->option('once') && parent::downForMaintenance();
    }

    /**
     * Swap in the resilient worker only when a MySQL-backed cache, queue or maintenance store is in use.
     *
     * @param  string  $connection
     * @param  string  $queue
     */
    protected function runWorker($connection, $queue): ?int
    {
        if ($this->option('once')) {
            return parent::runWorker($connection, $queue);
        }

        $hasMysqlCache = $this->isMysqlStore($this->cache->getStore());
        $hasMysqlQueue = config("queue.connections.$connection.driver") === 'database'
            && DB::connection(config("queue.connections.$connection.connection")) instanceof MySqlConnection;
        $hasMysqlMaintenance = config('app.maintenance.driver') === 'cache'
            && $this->isMysqlStore(Cache::store(config('app.maintenance.store') ?: null)->getStore());

        if (! $hasMysqlCache && ! $hasMysqlQueue && ! $hasMysqlMaintenance) {
            return parent::runWorker($connection, $queue);
        }

        $worker = $this->worker;
        $this->worker = new ResilientQueueWorkerService($worker);

        try {
            return parent::runWorker($connection, $queue);
        } finally {
            $this->worker = $worker;
        }
    }

    /**
     * Database cache on MySQL or MariaDB is the restart-key path that crashed the stock worker.
     */
    private function isMysqlStore(mixed $store): bool
    {
        return $store instanceof DatabaseStore && $store->getConnection() instanceof MySqlConnection;
    }
}
