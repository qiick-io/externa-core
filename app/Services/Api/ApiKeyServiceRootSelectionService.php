<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Actions\ApiKeys\CompleteLegacyApiKeyReviewAction;
use App\Actions\ApiKeys\ReplaceApiKeyServicePrincipalAction;
use App\Data\Api\ApiAccessData;
use App\Data\Api\ApiKeyServiceRootPlanData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionPermission;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionLocaleResolverService;
use Generator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Principals\Principal;

/**
 * Compares a key's compatibility access with the same runtime checks under a human root.
 *
 * @phpstan-type Loss array{keyPublicId: string, collectionSlug: string|null, resource: string, rowIds: list<int>, action: string, actionLost?: true, fields?: list<string>, filter?: array<string, mixed>|null}
 */
final readonly class ApiKeyServiceRootSelectionService
{
    public function __construct(
        private CollectionPermissionEnforcerService $collections,
        private CollectionPermissionRulesService $rules,
        private CollectionItemQueryService $itemQueries,
        private CollectionLocaleResolverService $locales,
        private FileAccessEnforcerService $files,
    ) {}

    /** Only imported or reviewed API key service principals have a replaceable root. */
    public static function isManagedService(Principal $service): bool
    {
        return $service->type === 'service' && in_array($service->metadata['provenance'] ?? null, [
            ReplaceApiKeyServicePrincipalAction::PROVENANCE, CompleteLegacyApiKeyReviewAction::SERVICE_PROVENANCE,
        ], true);
    }

    /**
     * The keys must support repeated iteration because each candidate sees the same set.
     *
     * @param  iterable<ApiKey>  $keys
     * @param  iterable<User>  $administrators  Same-organisation admins in seniority order.
     */
    public function select(iterable $keys, ?User $owner, iterable $administrators, bool $shouldReportLosses = true): ApiKeyServiceRootPlanData
    {
        $fallbackUserId = null;
        $fallbackLosses = [];

        foreach ($this->candidates($owner, $administrators) as $candidate) {
            $losses = $this->losses($keys, $candidate, shouldCollectRows: $fallbackUserId === null && $shouldReportLosses);
            if (! $losses->valid()) {
                return new ApiKeyServiceRootPlanData($candidate->id);
            }

            if ($fallbackUserId === null) {
                $fallbackUserId = $candidate->id;
                if ($shouldReportLosses) {
                    $fallbackLosses = iterator_to_array($losses, false);
                }
            }
        }

        return new ApiKeyServiceRootPlanData($fallbackUserId, $fallbackLosses);
    }

    /** @param  list<ApiKey>  $keys */
    public function replacementImpact(array $keys, User $previousRoot, User $proposedRoot): ApiKeyServiceRootPlanData
    {
        return new ApiKeyServiceRootPlanData($proposedRoot->id, iterator_to_array($this->losses($keys, $proposedRoot, $previousRoot), false));
    }

    /** @param iterable<User> $administrators
     * @return Generator<int, User>
     */
    private function candidates(?User $owner, iterable $administrators): Generator
    {
        if ($owner !== null && $this->isEligible($owner)) {
            yield $owner;
        }

        foreach ($administrators as $administrator) {
            if ($administrator->id !== $owner?->id && $this->isEligible($administrator)) {
                yield $administrator;
            }
        }
    }

    private function isEligible(User $user): bool
    {
        return $user->is_active && ! $user->trashed() && $user->email_verified_at !== null;
    }

    /** @param iterable<ApiKey> $keys
     * @return Generator<int, Loss>
     */
    private function losses(iterable $keys, User $root, ?User $previousRoot = null, bool $shouldCollectRows = true): Generator
    {
        foreach ($keys as $key) {
            if (! $key->role instanceof Role || $key->role->name === RoleEnum::SuperAdmin->value) {
                continue;
            }

            $previous = $this->projectAccess($key, $key->role, $previousRoot);
            $proposed = $this->projectAccess($key, $key->role, $root);

            yield from $this->collectionLosses($key, $previous, $proposed, $shouldCollectRows);
            yield from $this->fileLosses($key, $previous, $proposed, $shouldCollectRows);
        }
    }

    private function projectAccess(ApiKey $key, Role $role, ?User $root): ApiAccessData
    {
        $projectedKey = clone $key;
        $projectedKey->forceFill(['owner_id' => $root?->id, 'owner_principal_id' => null])->syncOriginalAttribute('owner_principal_id');
        $projectedKey->setRelation('owner', $root);

        return new ApiAccessData('api_key', $role, $projectedKey);
    }

    /** @return Generator<int, Loss> */
    private function collectionLosses(ApiKey $key, ApiAccessData $previous, ApiAccessData $proposed, bool $shouldCollectRows): Generator
    {
        $previousRequest = new Request;
        $previousRequest->attributes->set('apiAccess', $previous);
        $proposedRequest = new Request;
        $proposedRequest->attributes->set('apiAccess', $proposed);
        $permissions = CollectionPermission::query()->where('role_id', $key->role_id)->where('allowed', true)
            ->with('collection.fields')->lazyById(100);

        foreach ($permissions as $permission) {
            $collection = $permission->collection;
            $action = $permission->getAttribute('action');

            if (! $collection instanceof Collection || ! $collection->isActive() || ! $action instanceof CollectionPermissionActionEnum
                || ! $this->collections->allowsCollectionAction($previousRequest, $collection, $action)) {
                continue;
            }

            $loss = ['keyPublicId' => $key->uuid, 'collectionSlug' => $collection->slug, 'resource' => 'collection-items'];
            $previousRules = $this->collections->resolveRules($previousRequest, $collection, $action);
            $proposedRules = $this->collections->resolveRules($proposedRequest, $collection, $action);
            if ($previousRules === null) {
                continue;
            }

            $wasRemoved = $proposedRules === null || ! $this->collections->allowsCollectionAction($proposedRequest, $collection, $action);
            $previousFilter = $previousRules['item_filter'];
            $proposedFilter = $proposedRules['item_filter'] ?? null;
            $rowIds = $action === CollectionPermissionActionEnum::Create || ($wasRemoved && ! $shouldCollectRows) ? []
                : $this->lostCollectionRows($collection, $previousFilter, $proposedFilter, $wasRemoved, $shouldCollectRows);
            $fields = [];

            if (! $wasRemoved && $action !== CollectionPermissionActionEnum::Delete) {
                foreach ($collection->fields as $field) {
                    if (! $field->type->isNoData() && $this->rules->isFieldAllowed($previousRules, $field->name, $action->value)
                        && ($proposedRules === null || ! $this->rules->isFieldAllowed($proposedRules, $field->name, $action->value))) {
                        $fields[] = $field->name;
                    }
                }
                sort($fields);
            }

            // Prospective writes can lose valid input even when today's rows still match.
            $hasProspectiveRestriction = $action !== CollectionPermissionActionEnum::Read && $action !== CollectionPermissionActionEnum::Delete
                && $previousFilter !== $proposedFilter;

            if ($wasRemoved || $rowIds !== [] || $fields !== [] || $hasProspectiveRestriction) {
                yield [...$loss, 'rowIds' => $rowIds, 'action' => $action->value,
                    ...($wasRemoved ? ['actionLost' => true] : []),
                    ...($fields !== [] ? ['fields' => $fields] : []),
                    ...(! $wasRemoved && $hasProspectiveRestriction ? ['filter' => $proposedFilter] : []),
                ];
            }
        }
    }

    /** @param array<string, mixed>|null $previousFilter
     * @param  array<string, mixed>|null  $proposedFilter
     * @return list<int>
     */
    private function lostCollectionRows(Collection $collection, ?array $previousFilter, ?array $proposedFilter, bool $wasRemoved, bool $shouldCollectRows): array
    {
        if (! $wasRemoved && $previousFilter === $proposedFilter) {
            return [];
        }

        $ids = [];
        foreach ($this->locales->allowedLocales() as $locale) {
            $previous = $collection->items()->getQuery()->select('collections_items.id');
            $this->itemQueries->applyPermissionItemFilter($previous, $collection, $previousFilter, $locale);

            if (! $wasRemoved) {
                $proposed = $collection->items()->getQuery()->select('collections_items.id');
                $this->itemQueries->applyPermissionItemFilter($proposed, $collection, $proposedFilter, $locale);
                $previous->whereNotIn('collections_items.id', $proposed);
            }

            if (! $shouldCollectRows) {
                $previous->limit(1);
            }

            foreach ($previous->pluck('collections_items.id') as $id) {
                if (! $shouldCollectRows) {
                    return [(int) $id];
                }

                $ids[(int) $id] = true;
            }
        }

        ksort($ids);

        return array_keys($ids);
    }

    /** @return Generator<int, Loss> */
    private function fileLosses(ApiKey $key, ApiAccessData $previous, ApiAccessData $proposed, bool $shouldCollectRows): Generator
    {
        $organisation = $key->getRawOriginal('organisation_id');
        $canScopeFiles = is_string($organisation) && Schema::hasColumn('files', 'organisation_id');
        foreach (FilePermissionActionEnum::cases() as $action) {
            if (! $this->files->allowsFileAction($previous, $action)) {
                continue;
            }

            if ($action === FilePermissionActionEnum::ReadPrivate && ! array_any(
                [FilePermissionActionEnum::Read, FilePermissionActionEnum::Update, FilePermissionActionEnum::Delete],
                fn (FilePermissionActionEnum $fileAction): bool => $this->files->allowsFileAction($previous, $fileAction),
            )) {
                continue;
            }

            $wasRemoved = ! $this->files->allowsFileAction($proposed, $action);
            $previousPrivate = $this->files->allowsFileAction($previous, FilePermissionActionEnum::ReadPrivate);
            $proposedPrivate = $this->files->allowsFileAction($proposed, FilePermissionActionEnum::ReadPrivate);
            $rowIds = [];

            if ($action !== FilePermissionActionEnum::Create && ($wasRemoved ? $shouldCollectRows : $previousPrivate && ! $proposedPrivate)) {
                $files = File::query()->when($canScopeFiles, fn ($query) => $query->where('organisation_id', $organisation));
                if ($action === FilePermissionActionEnum::ReadPrivate || ! $wasRemoved) {
                    $files->where('effective_access', 'private');
                }

                foreach ($files->lazyById(250) as $file) {
                    if ($this->files->allowsPrivateFile($previous, $file) && ($wasRemoved || ! $this->files->allowsPrivateFile($proposed, $file))) {
                        $rowIds[] = $file->id;
                        if (! $shouldCollectRows) {
                            break;
                        }
                    }
                }
            }

            if ($wasRemoved || $rowIds !== []) {
                yield ['keyPublicId' => $key->uuid, 'collectionSlug' => null, 'resource' => 'files', 'rowIds' => $rowIds, 'action' => $action->value,
                    ...($wasRemoved ? ['actionLost' => true] : []),
                ];
            }
        }
    }
}
