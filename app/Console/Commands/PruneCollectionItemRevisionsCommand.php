<?php

namespace App\Console\Commands;

use App\Models\Collection;
use App\Services\Collections\CollectionItemRevisionPrunerService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('collections:prune-revisions')]
#[Description('Prune collection item revisions past per-collection retention limits')]
/**
 * Artisan command that hard-deletes outdated collection item revision snapshots.
 */
class PruneCollectionItemRevisionsCommand extends Command
{
    /** Collections loaded per query; the pruner deletes each item's revisions in batches too. */
    private const int COLLECTION_BATCH_SIZE = 50;

    /**
     * Delete revisions past count/days retention for limited collections.
     */
    public function handle(CollectionItemRevisionPrunerService $pruner): int
    {
        $deleted = 0;

        $pruner->prunableCollections()->chunkById(self::COLLECTION_BATCH_SIZE, function ($collections) use ($pruner, &$deleted): void {
            foreach ($collections as $collection) {
                /** @var Collection $collection */
                $deleted += $pruner->pruneCollection($collection);
            }
        });

        $this->info(sprintf('Pruned %d collection item revision(s).', $deleted));

        return self::SUCCESS;
    }
}
