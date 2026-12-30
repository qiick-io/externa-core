<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\CollectionItemRevision;
use App\Services\Settings\Project\ProjectContentSettingsService;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Hard-delete revision history rows past effective retention limits.
 *
 * Precedence per axis: collection value if set, else project default, else unlimited.
 * Policy when both effective limits are set: age first, then keep newest N.
 * Never touches live items / draft_data.
 */
class CollectionItemRevisionPrunerService
{
    private const int ITEM_BATCH_SIZE = 200;

    /** Revisions deleted per statement, so one item with a long history never locks the table for long. */
    private const int DELETE_BATCH_SIZE = 1000;

    public function __construct(
        private readonly ProjectContentSettingsService $contentSettings,
    ) {}

    /**
     * Prune revisions for a single item using effective collection/global limits.
     */
    public function pruneItem(CollectionItem $item): int
    {
        $item->loadMissing('collection');

        $collection = $item->collection;
        if (! $collection instanceof Collection) {
            return 0;
        }

        [$count, $days] = $this->effectiveLimits($collection);

        return $this->pruneItemWithLimits((int) $item->id, $count, $days);
    }

    /**
     * Collections that may have revisions to prune: all of them when a project default is set.
     *
     * @return Builder<Collection>
     */
    public function prunableCollections(): Builder
    {
        $query = Collection::query()
            ->select(['id', 'revision_retention_count', 'revision_retention_days']);

        if ($this->contentSettings->revisionRetentionCount() === null && $this->contentSettings->revisionRetentionDays() === null) {
            $query->where(function ($q): void {
                $q->whereNotNull('revision_retention_count')
                    ->orWhereNotNull('revision_retention_days');
            });
        }

        return $query;
    }

    /**
     * Prune the revisions of every item in one collection. A dry run only counts them.
     */
    public function pruneCollection(Collection $collection, bool $isDryRun = false): int
    {
        [$count, $days] = $this->effectiveLimits($collection);

        if ($count === null && $days === null) {
            return 0;
        }

        $deleted = 0;

        CollectionItem::query()
            ->where('collection_id', $collection->id)
            ->select(['id'])
            ->chunkById(self::ITEM_BATCH_SIZE, function ($items) use ($count, $days, $isDryRun, &$deleted): void {
                foreach ($items as $item) {
                    $deleted += $isDryRun
                        ? $this->countPrunable((int) $item->id, $count, $days)
                        : $this->pruneItemWithLimits((int) $item->id, $count, $days);
                }
            });

        return $deleted;
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function effectiveLimits(Collection $collection): array
    {
        return [
            $collection->revision_retention_count
                ?? $this->contentSettings->revisionRetentionCount(),
            $collection->revision_retention_days
                ?? $this->contentSettings->revisionRetentionDays(),
        ];
    }

    private function pruneItemWithLimits(int $itemId, ?int $count, ?int $days): int
    {
        if ($count === null && $days === null) {
            return 0;
        }

        $deleted = 0;

        if ($days !== null) {
            $cutoff = now()->subDays($days);

            $deleted += $this->deleteInBatches(fn (): Builder => CollectionItemRevision::query()
                ->where('item_id', $itemId)
                ->where('created_at', '<', $cutoff)
                ->orderBy('id'));
        }

        // A count of 0 never deleted anything (the old keep-list was empty); keep that.
        if ($count !== null && $count > 0) {
            // Everything after the newest $count revisions, oldest last.
            $deleted += $this->deleteInBatches(fn (): Builder => CollectionItemRevision::query()
                ->where('item_id', $itemId)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->offset($count));
        }

        return $deleted;
    }

    /**
     * How many revisions pruneItemWithLimits() would delete: all but the newest $count that are inside the age limit.
     */
    private function countPrunable(int $itemId, ?int $count, ?int $days): int
    {
        $revisions = CollectionItemRevision::query()->where('item_id', $itemId);
        $total = (clone $revisions)->count();
        $kept = (clone $revisions)->when($days !== null, fn ($query) => $query->where('created_at', '>=', now()->subDays($days)));

        if ($count !== null && $count > 0) {
            $kept = $kept->orderByDesc('created_at')->orderByDesc('id')->limit($count);
        }

        // Count the limited rows in a subquery: a plain count() ignores the limit.
        return $total - CollectionItemRevision::query()->fromSub($kept->select('id'), 'kept')->count();
    }

    /**
     * Delete the rows of $query in batches of DELETE_BATCH_SIZE until none is left.
     *
     * @param  Closure(): Builder<CollectionItemRevision>  $query
     */
    private function deleteInBatches(Closure $query): int
    {
        $deleted = 0;

        do {
            $ids = $query()->limit(self::DELETE_BATCH_SIZE)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : CollectionItemRevision::query()->whereKey($ids)->delete();
            // Page on the rows selected, not deleted: a concurrent delete must not end the loop early.
        } while ($ids->count() === self::DELETE_BATCH_SIZE);

        return $deleted;
    }
}
