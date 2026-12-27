<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\File;
use PDO;
use Qiick\Audit\Models\Activity;
use RuntimeException;

trait ActivityEventLabelsTestTrait
{
    /** @var array<string, true> */
    private array $recordedActivityEvents = [];

    protected function recordActivityEventsForLabelCheck(): void
    {
        $activity = Activity::newConfiguredModel();
        $connection = $activity->getConnection();
        $table = $activity->getTable();
        $wrappedTable = $connection->getQueryGrammar()->wrapTable($table);

        // Some package writers insert proof rows without firing Eloquent events.
        $connection->listen(function (QueryExecuted $query) use ($wrappedTable): void {
            if (! preg_match('/\A\s*(insert|update)\b/i', $query->sql) || ! str_contains($query->sql, $wrappedTable)) {
                return;
            }

            // Read the persisted codes without firing application query listeners a second time.
            $statement = $query->connection->getPdo()->query('select distinct event from '.$wrappedTable.' where event is not null');

            if ($statement === false) {
                throw new RuntimeException('Unable to read recorded activity events.');
            }

            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $eventName) {
                $this->recordedActivityEvents[(string) $eventName] = true;
            }
        });
    }

    protected function assertRecordedActivityEventLabels(): void
    {
        $catalogues = File::glob(resource_path('js/locales/*.json'));
        $missingLabels = [];

        expect($catalogues)->not->toBeEmpty();

        foreach ($catalogues as $catalogue) {
            $translations = json_decode(File::get($catalogue), true, flags: JSON_THROW_ON_ERROR);

            foreach (array_keys($this->recordedActivityEvents) as $eventName) {
                $label = data_get($translations, 'activityLog.events.'.$eventName);

                if (! is_string($label) || trim($label) === '' || $label === $eventName) {
                    $missingLabels[] = basename($catalogue).' '.$eventName;
                }
            }
        }

        expect($missingLabels)->toBe([]);
    }
}
