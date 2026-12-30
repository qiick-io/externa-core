<?php

namespace App\Console\Commands;

use App\Enums\PermissionEnum;
use App\Models\CollectionItem;
use App\Models\User;
use App\Notifications\ItemScheduleFailedNotification;
use App\Services\Collections\CollectionItemPublisherService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[Signature('externa:process-collection-item-schedules {--dry-run : Count the due publishes and unpublishes without running them}', aliases: ['collections:process-schedules'])]
#[Description('Promote due drafts and soft-delete items past unpublish_at')]
/**
 * Poll scheduled publish / unpublish timestamps on collection items.
 *
 * One run at a time, also when started by hand: a second one would find the same items, and report
 * those that the first has just published as failed.
 */
class ProcessCollectionItemSchedulesCommand extends Command implements Isolatable
{
    /** How long the lock of a run that was killed can hold back the next ones. */
    private const int LOCK_MINUTES = 10;

    private const int BATCH_SIZE = 100;

    private const int MAX_BATCHES = 50;

    protected $isolated = true;

    /** A dry run writes nothing, not even the isolation lock. */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('dry-run')) {
            $input->setOption('isolated', false);
        }

        return parent::execute($input, $output);
    }

    public function isolationLockExpiresAt(): CarbonInterface
    {
        return now()->addMinutes(self::LOCK_MINUTES);
    }

    public function handle(
        CollectionItemPublisherService $publisher,
        OutboundWebhookDispatcherService $webhooks,
    ): int {
        $now = now();

        if ($this->option('dry-run')) {
            $duePublishes = fn () => CollectionItem::query()->whereNotNull('publish_at')->where('publish_at', '<=', $now)->whereNotNull('draft_data');
            // As the live run: an item whose collection has no versioning only loses its schedule.
            $toPublish = $duePublishes()->whereHas('collection', fn ($collection) => $collection->where('versioning', true))->count();
            // Counted on its own, never by subtraction: a live run between two counts could make it negative.
            $toClear = $duePublishes()->whereDoesntHave('collection', fn ($collection) => $collection->where('versioning', true))->count();
            $toUnpublish = CollectionItem::query()->whereNotNull('unpublish_at')->where('unpublish_at', '<=', $now)->count();
            $this->info(sprintf('%d item(s) would be published, %d unpublished; %d schedule(s) without versioning would be cleared.', $toPublish, $toUnpublish, $toClear));

            return self::SUCCESS;
        }

        $published = 0;
        $unpublished = 0;

        $published += $this->processDuePublishes($publisher, $webhooks, $now);
        $unpublished += $this->processDueUnpublishes($now);

        $this->info(sprintf('Published %d, unpublished %d.', $published, $unpublished));

        return self::SUCCESS;
    }

    private function processDuePublishes(
        CollectionItemPublisherService $publisher,
        OutboundWebhookDispatcherService $webhooks,
        CarbonInterface $now,
    ): int {
        $published = 0;

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $items = CollectionItem::query()
                ->with('collection')
                ->whereNotNull('publish_at')
                ->where('publish_at', '<=', $now)
                ->whereNotNull('draft_data')
                ->orderBy('id')
                ->limit(self::BATCH_SIZE)
                ->get();

            if ($items->isEmpty()) {
                break;
            }

            foreach ($items as $item) {
                $collection = $item->collection;
                if ($collection === null || ! $collection->versioning) {
                    $item->publish_at = null;
                    $item->save();

                    continue;
                }

                try {
                    $publisher->promote($item, $collection, scheduled: true);
                    $published++;
                } catch (Throwable $e) {
                    report($e);

                    $message = $e->getMessage();
                    // Keep paired unpublish_at so editors still see the soft-delete schedule.
                    $item->publish_at = null;
                    $item->schedule_error = $message;
                    $item->schedule_failed_at = Carbon::now();
                    $item->save();

                    $fresh = $item->fresh();
                    if ($fresh !== null) {
                        $webhooks->dispatchItem('item.publish_failed', $fresh, $collection, [
                            'error' => $message,
                        ]);
                        $this->notifyScheduleFailure($fresh, $collection->name, $message);
                    }
                }
            }

            if ($items->count() < self::BATCH_SIZE) {
                break;
            }
        }

        return $published;
    }

    private function processDueUnpublishes(CarbonInterface $now): int
    {
        $unpublished = 0;

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $items = CollectionItem::query()
                ->whereNotNull('unpublish_at')
                ->where('unpublish_at', '<=', $now)
                ->orderBy('id')
                ->limit(self::BATCH_SIZE)
                ->get();

            if ($items->isEmpty()) {
                break;
            }

            foreach ($items as $item) {
                try {
                    $item->unpublish_at = null;
                    $item->save();
                    $item->delete();
                    $unpublished++;
                } catch (Throwable $e) {
                    report($e);
                }
            }

            if ($items->count() < self::BATCH_SIZE) {
                break;
            }
        }

        return $unpublished;
    }

    private function notifyScheduleFailure(
        CollectionItem $item,
        string $collectionName,
        string $errorMessage,
    ): void {
        $recipients = User::permission(PermissionEnum::CanApproveCollections->value)->get();

        $editorOrSubmitterId = $item->user_updated_id ?? $item->submitted_by;
        if (is_int($editorOrSubmitterId) && ! $recipients->contains('id', $editorOrSubmitterId)) {
            $editor = User::query()->find($editorOrSubmitterId);
            if ($editor !== null) {
                $recipients->push($editor);
            }
        }

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send($recipients->unique('id')->values(), new ItemScheduleFailedNotification(
            collectionId: $item->collection_id,
            collectionName: $collectionName,
            itemId: $item->id,
            errorMessage: $errorMessage,
        ));
    }
}
