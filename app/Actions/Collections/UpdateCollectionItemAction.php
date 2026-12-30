<?php

declare(strict_types=1);

namespace App\Actions\Collections;

use App\Data\Collections\CollectionItemWriteData;
use App\Enums\CollectionPermissionActionEnum;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemDataRuleBuilderService;
use App\Services\Collections\CollectionItemRevisionRecorderService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Single update path for web, API, GraphQL, AI, and import surfaces.
 *
 * When the collection has versioning and `$version === 'draft'`, writes `draft_data`
 * only. Published writes on versioned collections are rejected unless the guard is disabled
 * (board/calendar moves, promote, revision restore).
 */
final class UpdateCollectionItemAction
{
    /** Writes of neighbouring items can still deadlock on MySQL, which then asks to try again. */
    public const int TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private CollectionItemDataNormalizerService $normalizer,
        private CollectionItemDataRuleBuilderService $ruleBuilder,
        private CollectionItemValuesAssemblerService $assembler,
        private CollectionItemValuesWriterService $writer,
        private CollectionItemRevisionRecorderService $revisionRecorder,
        private CollectionPermissionEnforcerService $permissionEnforcer,
    ) {}

    /**
     * Validate (optional), merge, and persist an update inside a transaction.
     *
     * @throws ValidationException
     */
    public function execute(CollectionItemWriteData $write): CollectionItem
    {
        $collection = $write->collection;
        $item = $write->item;

        if ($item === null) {
            throw new RuntimeException('UpdateCollectionItemAction requires an item.');
        }

        $version = $write->version;
        if (! $collection->versioning) {
            $version = 'published';
        }

        if (
            $write->shouldEnforceVersioningGuard
            && $collection->versioning
            && $version === 'published'
        ) {
            throw ValidationException::withMessages([
                'version' => [__('Switch to Draft to edit, then Publish.')],
            ]);
        }

        $data = $write->data;

        if ($write->shouldAssertWritableFields && $write->request !== null) {
            $this->permissionEnforcer->assertWritableFields(
                $write->request,
                $collection,
                $data,
                $write->writableMode,
            );
        }

        return DB::transaction(function () use ($write, $collection, $item, $version, $data): CollectionItem {
            // Writers of one item queue here instead of deadlocking on its value rows. Reading the
            // item again also lets a retry start from what is stored.
            $item = $collection->items()->withTrashed()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $filter = $this->permissionEnforcer->credentialWriteFilter($collection, $write->request, CollectionPermissionActionEnum::Update);

            if ($filter !== null) {
                $this->permissionEnforcer->assertCurrentItemMatchesFilter($collection, $item, $filter);
            }

            $base = $version === 'draft' && is_array($item->draft_data)
                ? $item->draft_data
                : $this->assembler->assemble($item);

            $merged = $write->shouldMergeIncoming
                ? $this->normalizer->mergeIncoming($base, $data)
                : $data;

            if ($write->shouldValidate) {
                $this->validatePayload($collection, $data, $merged, $item->id);
            }

            $normalized = $this->normalizer->normalize($collection, $merged, false);

            if ($filter !== null) {
                if ($version === 'draft' && is_array($item->draft_data)) {
                    $this->permissionEnforcer->assertProposedItemMatchesFilter($collection, $filter, $base);
                }

                $this->permissionEnforcer->assertProposedItemMatchesFilter($collection, $filter, $normalized);
            }

            if ($version === 'draft') {
                $item->draft_data = $normalized;

                if (
                    $collection->approvals_required
                    && in_array((string) $item->approval_status, ['approved', 'rejected', 'in_review'], true)
                ) {
                    $item->approval_status = 'draft';
                    $item->rejection_note = null;
                    $item->submitted_by = null;
                    $item->reviewed_by = null;
                    $item->reviewed_at = null;
                }

                $item->save();
                $this->revisionRecorder->record($item, $write->revisionMeta ?? [
                    'source' => 'draft',
                    'version' => 'draft',
                ], $normalized);

                return $item->fresh() ?? $item;
            }

            $this->writer->sync(
                $item,
                $collection,
                $normalized,
                created: false,
                revisionMeta: $write->revisionMeta,
            );

            return $item->fresh() ?? $item;
        }, attempts: self::TRANSACTION_ATTEMPTS);
    }

    /**
     * @param  array<string, mixed>  $data  The fields of the request
     * @param  array<string, mixed>  $merged  The item as it would be stored
     */
    private function validatePayload(Collection $collection, array $data, array $merged, int $excludeItemId): void
    {
        $rules = $this->ruleBuilder->rulesForPartialUpdate($collection, $excludeItemId, $data, $merged);
        $validator = Validator::make(['data' => $this->ruleBuilder->partialUpdateData($collection, $data, $merged)], $rules);
        $validator->after(function () use ($collection, $data): void {
            $this->ruleBuilder->assertKnownKeysOnly($collection, $data);
        });
        $validator->validate();
    }
}
