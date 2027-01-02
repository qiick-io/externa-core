<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\PermissionEnum;
use App\Models\Activity;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\File;
use App\Models\FileUpload;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\FileReadPerimeterService;
use App\Services\Authorization\ResourceGrantRollbackService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Http\Request;

/**
 * Restricts dashboard queries before ordering, counting or serializing their results.
 */
final readonly class DashboardReadScopeService
{
    public function __construct(
        private CollectionPermissionEnforcerService $collections,
        private EffectivePermissionResolverService $permissions,
        private FileReadPerimeterService $fileReadPerimeter,
        private ResourceGrantRollbackService $rollback,
    ) {}

    public function hasPermission(Request $request, PermissionEnum $permission): bool
    {
        $user = $request->user();

        return $user instanceof User && $this->permissions->hasPermission($user, $permission->value);
    }

    /** @return ModelCollection<int, Collection> */
    public function collections(Request $request): ModelCollection
    {
        if (! $this->hasPermission($request, PermissionEnum::CanShowCollections)) {
            return new ModelCollection;
        }

        // Bounded: creation stops at CollectionSchemaLimitService::COLLECTIONS_PER_INSTALLATION collections,
        // and the request reads them once.
        return once(fn () => Collection::query()
            ->useWritePdo()
            ->orderBy('name')
            ->get()
            ->filter(fn (Collection $collection): bool => $this->collections->isCollectionReadable($request, $collection))
            ->values());
    }

    /**
     * Audit events can refer to soft-deleted items. Items outside the current read filter
     * and hard-deleted items cannot contribute to the dashboard's audit results.
     *
     * @return Builder<CollectionItem>
     */
    public function items(Request $request, bool $shouldIncludeTrashed = false): Builder
    {
        $collections = $this->collections($request);
        $items = CollectionItem::query()->useWritePdo()->withTrashed($shouldIncludeTrashed);

        if ($collections->isEmpty()) {
            return $items->whereKey([]);
        }

        return $items->where(function (Builder $allowedItems) use ($collections, $request, $shouldIncludeTrashed): void {
            foreach ($collections as $collection) {
                $collectionItems = $collection->items()->getQuery()->withTrashed($shouldIncludeTrashed);
                $this->collections->constrainReadableItems($request, $collection, $collectionItems);
                $allowedItems->orWhereIn('id', $collectionItems->select('id'));
            }
        });
    }

    /** @return Builder<File> */
    public function files(Request $request): Builder
    {
        $files = File::query()->without('currentVersion');

        if (! $this->hasPermission($request, PermissionEnum::CanShowFiles)) {
            return $files->whereKey([]);
        }

        $this->fileReadPerimeter->constrain($files);

        return $files;
    }

    /**
     * Upload rows have no owner. Only super-admins may inspect the operator queue.
     *
     * @return Builder<FileUpload>
     */
    public function uploads(Request $request): Builder
    {
        $user = $request->user();
        $uploads = FileUpload::query();

        if (! $user instanceof User || ! $this->permissions->isSuperAdmin($user)) {
            return $uploads->whereKey([]);
        }

        if ($this->rollback->requiresHttpIntersection()) {
            // Only a readable parent can place an ownerless upload inside the live perimeter.
            $uploads->useWritePdo()->whereIn('parent_id', $this->files($request)->select('id'));
        }

        return $uploads;
    }

    /** @return Builder<Activity> */
    public function contentEvents(Request $request): Builder
    {
        return Activity::query()
            ->useWritePdo()
            ->where('subject_type', CollectionItem::class)
            ->whereIn('subject_id', $this->items($request, shouldIncludeTrashed: true)->select('id'));
    }

    /**
     * Restrict dashboard audit rows to subjects with a known read scope. An event with an
     * unresolved subject cannot be made safe based on its description or properties.
     *
     * @return Builder<Activity>
     */
    public function activity(Request $request): Builder
    {
        $activities = Activity::query()->useWritePdo();

        if (! $this->hasPermission($request, PermissionEnum::CanShowActivityLogs)) {
            return $activities->whereKey([]);
        }

        $subjects = [
            Collection::class => $this->collections($request)->modelKeys(),
            CollectionItem::class => $this->items($request, shouldIncludeTrashed: true)->select('id'),
            File::class => $this->files($request)->select('id'),
            FileUpload::class => $this->uploads($request)->select('id'),
        ];

        return $activities->where(function (Builder $readable) use ($subjects): void {
            $readable->where(fn (Builder $authentication) => $authentication
                ->whereNull('subject_type')
                ->where('log_name', 'auth')
                ->whereIn('event', ['login', 'logout', 'failed']));

            foreach ($subjects as $subjectType => $subjectIds) {
                $readable->orWhere(fn (Builder $subject) => $subject
                    ->where('subject_type', $subjectType)
                    ->whereIn('subject_id', $subjectIds));
            }
        });
    }
}
