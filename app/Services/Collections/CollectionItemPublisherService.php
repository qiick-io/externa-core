<?php

namespace App\Services\Collections;

use App\Actions\Collections\UpdateCollectionItemAction;
use App\Actions\Deploy\TriggerDeployHooksAction;
use App\Data\Collections\CollectionItemWriteData;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Deploy\DeployHookDispatcherService;
use App\Services\GitExport\GitExportDispatcherService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Promote draft_data into published values (manual or scheduled).
 */
class CollectionItemPublisherService
{
    public function __construct(
        private UpdateCollectionItemAction $updateCollectionItemAction,
        private OutboundWebhookDispatcherService $webhooks,
        private GitExportDispatcherService $gitExport,
        private TriggerDeployHooksAction $deployHooks,
        private CollectionItemApprovalService $approvals,
    ) {}

    /**
     * Promote under a single DB transaction with a row lock so sync + draft clear cannot diverge.
     *
     * Side effects (webhooks / git export) run only after the transaction commits.
     *
     * @throws RuntimeException when no draft, versioning off, or approvals block promote
     */
    public function promote(CollectionItem $item, Collection $collection, bool $scheduled = false): void
    {
        if (! $collection->versioning) {
            throw new RuntimeException('Collection versioning is disabled.');
        }

        DB::transaction(function () use ($item, $collection, $scheduled): void {
            /** @var CollectionItem|null $locked */
            $locked = CollectionItem::query()
                ->whereKey($item->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new RuntimeException('Collection item no longer exists.');
            }

            $draft = is_array($locked->draft_data) ? $locked->draft_data : null;
            if ($draft === null) {
                throw new RuntimeException('No draft changes to publish.');
            }

            $this->approvals->assertPromotable($locked, $collection);

            $locked = $this->updateCollectionItemAction->execute(new CollectionItemWriteData(
                collection: $collection,
                data: $draft,
                item: $locked,
                creating: false,
                version: 'published',
                shouldValidate: false,
                shouldMergeIncoming: false,
                shouldEnforceVersioningGuard: false,
                revisionMeta: [
                    'source' => 'publish',
                    'scheduled' => $scheduled,
                ],
            ));

            $locked->draft_data = null;
            $locked->publish_at = null;
            $locked->clearScheduleFailure();
            $locked->published_at = Carbon::now();
            $this->approvals->clearAfterPromote($locked);
            $locked->save();
        }, attempts: UpdateCollectionItemAction::TRANSACTION_ATTEMPTS);

        $published = $item->fresh();
        if ($published === null) {
            return;
        }

        $this->webhooks->dispatchItem('item.published', $published, $collection, [
            'scheduled' => $scheduled,
        ]);
        $this->gitExport->dispatchItem($published);

        $actor = auth()->user();
        $this->deployHooks->execute(
            $actor instanceof User ? $actor : null,
            null,
            DeployHookDispatcherService::SOURCE_PUBLISH,
        );
    }
}
