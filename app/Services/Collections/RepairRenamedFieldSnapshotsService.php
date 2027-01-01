<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Activity;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionItemRevision;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * One-off repair for drafts/revisions left with pre-rename field-name keys.
 *
 * Mapping sources (never similarity):
 * 1. Spatie activity log on CollectionField (attributes.name vs old.name)
 * 2. Explicit --map=collection:old=new
 *
 * Explicit maps win on collision. Ambiguous activity-derived keys are skipped.
 */
class RepairRenamedFieldSnapshotsService
{
    private const int BATCH_SIZE = 100;

    private const int REPORT_LIMIT = 100;

    /**
     * @param  list<string>  $mapOptions
     * @return array{
     *     remapped: list<array{collection: string, item_id: int, source: string, old: string, new: string, value: mixed}>,
     *     conflicts: list<array{collection: string, item_id: int, source: string, old: string, new: string}>,
     *     unmappable: list<array{collection: string, item_id: int, source: string, key: string}>,
     *     remapped_count: int,
     *     conflict_count: int,
     *     unmappable_count: int
     * }
     */
    public function run(bool $apply, array $mapOptions = []): array
    {
        $explicit = $this->parseExplicitMaps($mapOptions);
        $samples = ['remapped' => [], 'conflicts' => [], 'unmappable' => []];
        $counts = ['remapped' => 0, 'conflicts' => 0, 'unmappable' => 0];
        $report = function (string $kind, array $row) use (&$samples, &$counts): void {
            $counts[$kind]++;
            if (count($samples[$kind]) < self::REPORT_LIMIT) {
                $samples[$kind][] = $row;
            }
        };

        foreach (Collection::withTrashed()->lazyById(self::BATCH_SIZE) as $collection) {
            $currentNames = [];
            foreach (CollectionField::query()->where('collection_id', $collection->id)
                ->select(['id', 'name', 'type'])->lazyById(self::BATCH_SIZE) as $field) {
                if (! $field->type->isNoData()) {
                    $currentNames[$field->name] = true;
                }
            }

            $collectionMaps = $this->mergeMaps($this->mapsFromActivityLog((int) $collection->id), $explicit)[$collection->id] ?? [];
            $items = CollectionItem::withTrashed()->where('collection_id', $collection->id)
                ->select(['id', 'draft_data'])->lazyById(self::BATCH_SIZE);

            foreach ($items as $item) {
                $process = fn () => $this->processItem($collection, $item, $currentNames, $collectionMaps, $apply, $report);
                if ($apply) {
                    DB::transaction($process);
                } else {
                    $process();
                }
            }
        }

        /** @var list<array{collection: string, item_id: int, source: string, old: string, new: string, value: mixed}> $remapped */
        $remapped = $samples['remapped'];
        /** @var list<array{collection: string, item_id: int, source: string, old: string, new: string}> $conflicts */
        $conflicts = $samples['conflicts'];
        /** @var list<array{collection: string, item_id: int, source: string, key: string}> $unmappable */
        $unmappable = $samples['unmappable'];

        return [
            'remapped' => $remapped,
            'conflicts' => $conflicts,
            'unmappable' => $unmappable,
            'remapped_count' => $counts['remapped'],
            'conflict_count' => $counts['conflicts'],
            'unmappable_count' => $counts['unmappable'],
        ];
    }

    /**
     * @param  array<string, true>  $currentNameSet
     * @param  array<string, string>  $collectionMaps
     * @param  \Closure(string, array<string, mixed>): void  $report
     */
    private function processItem(
        Collection $collection,
        CollectionItem $item,
        array $currentNameSet,
        array $collectionMaps,
        bool $apply,
        \Closure $report,
    ): void {
        $identity = ['collection' => (string) ($collection->slug ?: $collection->id), 'item_id' => (int) $item->id];
        $repair = function (mixed $payload, string $source) use ($identity, $currentNameSet, $collectionMaps, $apply, $report): ?array {
            if (! is_array($payload)) {
                return null;
            }

            $plan = $this->planPayload($payload, $currentNameSet, $collectionMaps);
            $location = [...$identity, 'source' => $source];
            foreach (['remaps' => 'remapped', 'conflicts' => 'conflicts'] as $entry => $kind) {
                foreach ($plan[$entry] as $row) {
                    $report($kind, [...$location, ...$row]);
                }
            }
            foreach ($plan['unmappable'] as $key) {
                $report('unmappable', [...$location, 'key' => $key]);
            }

            return $apply && $plan['remaps'] !== [] ? $plan['payload'] : null;
        };

        $draft = $repair($item->draft_data, 'draft_data');
        if ($draft !== null) {
            $item->draft_data = $draft;
            $item->save();
        }

        $revisions = CollectionItemRevision::query()->where('item_id', $item->id)
            ->select(['id', 'data'])->lazyById(self::BATCH_SIZE);
        foreach ($revisions as $revision) {
            $snapshot = $repair($revision->data, 'revision:'.$revision->id);
            if ($snapshot !== null) {
                $revision->data = $snapshot;
                $revision->save();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, true>  $currentNameSet
     * @param  array<string, string>  $collectionMaps
     * @return array{
     *     payload: array<string, mixed>,
     *     remaps: list<array{old: string, new: string, value: mixed}>,
     *     conflicts: list<array{old: string, new: string}>,
     *     unmappable: list<string>
     * }
     */
    private function planPayload(array $payload, array $currentNameSet, array $collectionMaps): array
    {
        $remaps = [];
        $conflicts = [];
        $unmappable = [];
        $out = $payload;

        foreach (array_keys($payload) as $key) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            if (isset($currentNameSet[$key])) {
                continue;
            }

            $target = $collectionMaps[$key] ?? null;
            if (! is_string($target) || $target === '' || ! isset($currentNameSet[$target])) {
                $unmappable[] = $key;

                continue;
            }

            if (array_key_exists($target, $out)) {
                $conflicts[] = ['old' => $key, 'new' => $target];

                continue;
            }

            $remaps[] = [
                'old' => $key,
                'new' => $target,
                'value' => $out[$key],
            ];
            $out[$target] = $out[$key];
            unset($out[$key]);
        }

        return [
            'payload' => $out,
            'remaps' => $remaps,
            'conflicts' => $conflicts,
            'unmappable' => $unmappable,
        ];
    }

    /**
     * @param  list<string>  $mapOptions
     * @return array<int, array<string, string>>
     */
    private function parseExplicitMaps(array $mapOptions): array
    {
        $out = [];

        foreach ($mapOptions as $raw) {
            if (! is_string($raw) || $raw === '') {
                continue;
            }

            if (preg_match('/^([^:]+):([^=]+)=(.+)$/', $raw, $m) !== 1) {
                throw new InvalidArgumentException(
                    'Invalid --map format "'.$raw.'". Expected collection:old=new (collection id or slug).',
                );
            }

            $collectionKey = trim($m[1]);
            $old = trim($m[2]);
            $new = trim($m[3]);

            if ($collectionKey === '' || $old === '' || $new === '') {
                throw new InvalidArgumentException('Invalid --map "'.$raw.'": empty collection/old/new.');
            }

            if ($old === $new) {
                throw new InvalidArgumentException('Invalid --map "'.$raw.'": old and new must differ.');
            }

            $collection = Collection::withTrashed()
                ->where(function ($q) use ($collectionKey): void {
                    $q->where('slug', $collectionKey);
                    if (ctype_digit($collectionKey)) {
                        $q->orWhere('id', (int) $collectionKey);
                    }
                })
                ->first();

            if ($collection === null) {
                throw new InvalidArgumentException('Unknown collection in --map: '.$collectionKey);
            }

            $hasTarget = $collection->fields()
                ->where('name', $new)
                ->exists();

            if (! $hasTarget) {
                throw new InvalidArgumentException(
                    sprintf('Target field "%s" not found on collection %s.', $new, $collection->slug ?: $collection->id),
                );
            }

            $out[(int) $collection->id][$old] = $new;
        }

        return $out;
    }

    /**
     * @return array{
     *     maps: array<int, array<string, string>>,
     *     ambiguous: array<int, list<string>>
     * }
     */
    private function mapsFromActivityLog(int $collectionId): array
    {
        /** @var array<int, array<string, array<string, true>>> $candidatesByCollection */
        $candidatesByCollection = [];

        CollectionField::query()->where('collection_id', $collectionId)->select(['id', 'name'])
            ->chunkById(self::BATCH_SIZE, function ($fields) use ($collectionId, &$candidatesByCollection): void {
                $names = $fields->pluck('name', 'id');
                $activities = Activity::query()->where('subject_type', (new CollectionField)->getMorphClass())
                    ->whereIntegerInRaw('subject_id', $fields->modelKeys())
                    ->select(['id', 'subject_id', 'attribute_changes'])->lazyById(self::BATCH_SIZE);

                foreach ($activities as $activity) {
                    $changes = $activity->attribute_changes;
                    $properties = $changes instanceof \Illuminate\Support\Collection ? $changes->all() : $changes;
                    $oldName = data_get($properties, 'old.name');
                    $newName = data_get($properties, 'attributes.name');
                    $current = $names->get((int) $activity->subject_id);

                    if (is_string($oldName) && $oldName !== '' && is_string($newName) && $newName !== ''
                        && $oldName !== $newName && is_string($current) && $oldName !== $current) {
                        $candidatesByCollection[$collectionId][$oldName][$current] = true;
                    }
                }
            });

        $maps = [];
        $ambiguous = [];

        foreach ($candidatesByCollection as $collectionId => $byOld) {
            foreach ($byOld as $old => $targets) {
                $unique = array_keys($targets);
                if (count($unique) !== 1) {
                    $ambiguous[$collectionId][] = $old;

                    continue;
                }
                $maps[$collectionId][$old] = (string) $unique[0];
            }
        }

        return ['maps' => $maps, 'ambiguous' => $ambiguous];
    }

    /**
     * @param  array{maps: array<int, array<string, string>>, ambiguous: array<int, list<string>>}  $activity
     * @param  array<int, array<string, string>>  $explicit
     * @return array<int, array<string, string>>
     */
    private function mergeMaps(array $activity, array $explicit): array
    {
        $maps = $activity['maps'];

        foreach ($explicit as $collectionId => $pairs) {
            foreach ($pairs as $old => $new) {
                $maps[$collectionId][$old] = $new;
            }
        }

        return $maps;
    }
}
