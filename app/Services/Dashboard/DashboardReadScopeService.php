<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\File;
use App\Models\FileUpload;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

/**
 * Restricts dashboard queries before ordering, counting or serializing their results.
 */
final readonly class DashboardReadScopeService
{
    public function __construct(
        private CollectionPermissionEnforcerService $collections,
        private EffectivePermissionResolverService $permissions,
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

        return once(fn () => Collection::query()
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
        $items = CollectionItem::query()->withTrashed($shouldIncludeTrashed);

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
            $files->whereKey([]);
        }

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
            $uploads->whereKey([]);
        }

        return $uploads;
    }

    /** @return Builder<Activity> */
    public function contentEvents(Request $request): Builder
    {
        return Activity::query()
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
        $activities = Activity::query();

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
