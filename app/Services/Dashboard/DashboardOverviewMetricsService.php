<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Database\StablePaginationScope;
use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\Activity;
use App\Models\Collection;
use App\Models\File;
use App\Models\FileUpload;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/**
 * Activity, file, upload, storage and content metrics for the dashboard page.
 *
 * Resource metrics are queried against live read scopes. Only operational health data is
 * cached, keyed by the permissions that determine which operational values are visible.
 */
class DashboardOverviewMetricsService
{
    public const string HEALTH_CACHE_GENERATION = 'dashboard:health-generation';

    public function __construct(
        private readonly DashboardHealthMetricsService $healthMetrics,
        private readonly DashboardReadScopeService $readScope,
    ) {}

    /**
     * The ten most recent activity-log entries with their causer and subject.
     *
     * @return list<array<string, mixed>>
     */
    public function latestActivity(Request $request): array
    {
        $canShowUsers = $this->readScope->hasPermission($request, PermissionEnum::CanShowUsers);

        return $this->readScope->activity($request)
            ->latest('id')
            ->limit(10)
            ->with(['causer', 'subject'])
            ->get()
            ->map(fn (Activity $activity): array => [
                'id' => $activity->id,
                'log_name' => $activity->log_name,
                'event' => $activity->event,
                'description' => $this->activityDescription($activity),
                'created_at' => $activity->created_at?->toIso8601String(),
                'causer' => $canShowUsers && $activity->causer
                    ? [
                        'id' => $activity->causer->getKey(),
                        'label' => method_exists($activity->causer, 'getName')
                            ? $activity->causer->getName()
                            : ($activity->causer->name ?? (string) $activity->causer->getKey()),
                    ]
                    : null,
                'subject' => $activity->subject
                    ? [
                        'type' => $activity->subject_type,
                        'id' => $activity->subject->getKey(),
                        'label' => $activity->subject->name ?? (string) $activity->subject->getKey(),
                    ]
                    : null,
            ])
            ->all();
    }

    /**
     * File and folder counts and total size within the actor's file read scope.
     *
     * @return array{files_count: int, folders_count: int, files_size_sum: int}
     */
    public function fileStats(Request $request): array
    {
        return [
            'files_count' => $this->readScope->files($request)->where('type', FileTypeEnum::File)->count(),
            'folders_count' => $this->readScope->files($request)->where('type', FileTypeEnum::Folder)->count(),
            'files_size_sum' => (int) ($this->readScope->files($request)
                ->where('type', FileTypeEnum::File)
                ->sum('size') ?? 0),
        ];
    }

    /**
     * Chunked uploads still in progress and uploads past their expiry.
     *
     * @return array{in_progress_count: int, stale_count: int}
     */
    public function uploadHealth(Request $request, CarbonInterface $now): array
    {
        return [
            'in_progress_count' => $this->readScope->uploads($request)
                ->whereColumn('uploaded_chunks', '<', 'total_chunks')
                ->count(),
            'stale_count' => $this->readScope->uploads($request)
                ->where('expires_at', '<=', $now)
                ->count(),
        ];
    }

    /**
     * The five users with the most activity-log entries in the last 24 hours.
     *
     * @return list<array{id: int, label: string, activity_count: int}>
     */
    public function mostActiveUsers(Request $request, CarbonInterface $now): array
    {
        if (! $this->readScope->hasPermission($request, PermissionEnum::CanShowUsers)) {
            return [];
        }

        $mostActiveUserCounts = $this->readScope->activity($request)
            ->where('created_at', '>=', $now->copy()->subDay())
            ->where('causer_type', User::class)
            ->whereNotNull('causer_id')
            // raw-sql: reviewed — fixed aggregate/group-by analytics; no user identifiers in SQL
            ->selectRaw('causer_id, COUNT(*) as activity_count')
            ->groupBy('causer_id')
            ->orderByDesc('activity_count')
            ->orderByDesc('causer_id')
            ->limit(5)
            ->get();

        $userIds = $mostActiveUserCounts->pluck('causer_id')->filter()->unique()->values()->all();
        $usersById = User::query()
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');

        return $mostActiveUserCounts
            ->map(function ($row) use ($usersById): array {
                $userId = (int) $row->causer_id;
                $user = $usersById->get($userId);

                return [
                    'id' => $userId,
                    'label' => $user?->name ?: ($user?->username ?: ($user?->email ?: (string) $userId)),
                    'activity_count' => (int) $row->getAttribute('activity_count'),
                ];
            })
            ->all();
    }

    /**
     * Up to 25 `failed` activity-log events of the last hour (failed sign-ins and the like).
     *
     * @return list<array<string, mixed>>
     */
    public function suspiciousEvents(Request $request, CarbonInterface $now): array
    {
        $canShowUsers = $this->readScope->hasPermission($request, PermissionEnum::CanShowUsers);

        return $this->readScope->activity($request)
            ->where('created_at', '>=', $now->copy()->subHour())
            ->where('event', 'failed')
            ->latest('id')
            ->limit(25)
            ->with(['causer'])
            ->get()
            ->map(fn (Activity $activity): array => [
                'id' => $activity->id,
                'log_name' => $activity->log_name,
                'event' => $activity->event,
                'description' => $this->activityDescription($activity),
                'created_at' => $activity->created_at?->toIso8601String(),
                'causer' => $canShowUsers && $activity->causer
                    ? [
                        'id' => $activity->causer->getKey(),
                        'label' => method_exists($activity->causer, 'getName')
                            ? $activity->causer->getName()
                            : ($activity->causer->name ?? (string) $activity->causer->getKey()),
                    ]
                    : null,
            ])
            ->all();
    }

    /**
     * The ten latest uploads that look stuck: no parent, expired, or incomplete for 30 minutes.
     *
     * @return list<array<string, mixed>>
     */
    public function stuckOrphanUploads(Request $request, CarbonInterface $now): array
    {
        return $this->readScope->uploads($request)
            ->where(function ($query) use ($now): void {
                $query
                    ->whereNull('parent_id')
                    ->orWhere('expires_at', '<=', $now)
                    ->orWhere(function ($query) use ($now): void {
                        $query
                            ->whereColumn('uploaded_chunks', '<', 'total_chunks')
                            ->where('created_at', '<=', $now->copy()->subMinutes(30));
                    });
            })
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (FileUpload $upload): array => [
                'id' => $upload->id,
                'upload_id' => $upload->upload_id,
                'file_name' => $upload->file_name,
                'disk' => $upload->disk,
                'parent_id' => $upload->parent_id,
                'total_size' => $upload->total_size,
                'uploaded_chunks' => $upload->uploaded_chunks,
                'total_chunks' => $upload->total_chunks,
                'expires_at' => $upload->expires_at?->toIso8601String(),
                'created_at' => $upload->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * The Health tab summary from {@see DashboardHealthMetricsService::summary()}.
     *
     * @return array<string, mixed>
     */
    public function health(Request $request, CarbonInterface $now): array
    {
        $canViewJobs = $this->readScope->hasPermission($request, PermissionEnum::CanShowJobs);
        $canViewPulse = Gate::allows('viewPulse');
        $canViewHorizon = Gate::allows('viewHorizon');
        $fingerprint = hash('sha256', serialize([$canViewJobs, $canViewPulse, $canViewHorizon]));

        return Cache::remember(
            'dashboard:health:'.Cache::get(self::HEALTH_CACHE_GENERATION, 'initial').':'.$fingerprint,
            $now->copy()->addSeconds(60),
            fn (): array => $this->healthMetrics->summary($canViewJobs, $canViewPulse, $canViewHorizon),
        );
    }

    /**
     * The ten largest files.
     *
     * @return list<array{id: int, name: string, path: string, disk: string, size: int, created_at: string|null}>
     */
    public function largestFiles(Request $request): array
    {
        return $this->readScope->files($request)
            ->where('type', FileTypeEnum::File)
            ->whereNotNull('size')
            ->orderByDesc('size')
            ->tap(new StablePaginationScope('desc'))
            ->limit(10)
            ->get(['id', 'name', 'path', 'disk', 'size', 'created_at'])
            ->map(fn (File $file): array => [
                'id' => $file->id,
                'name' => $file->name,
                'path' => $file->path,
                'disk' => $file->disk,
                'size' => (int) ($file->size ?? 0),
                'created_at' => $file->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * File count and total size per storage disk (the deferred `storage` prop group).
     *
     * @return list<array{disk: string, files_count: int, files_size_sum: int}>
     */
    public function fileStatsByDisk(Request $request): array
    {
        return $this->readScope->files($request)
            ->where('type', FileTypeEnum::File)
            // raw-sql: reviewed — fixed aggregate/group-by analytics; no user identifiers in SQL
            ->selectRaw('disk, COUNT(*) as files_count, COALESCE(SUM(size), 0) as files_size_sum')
            ->groupBy('disk')
            ->orderBy('disk')
            ->get()
            ->map(fn ($row): array => [
                'disk' => (string) $row->disk,
                'files_count' => (int) $row->getAttribute('files_count'),
                'files_size_sum' => (int) $row->getAttribute('files_size_sum'),
            ])
            ->all();
    }

    /**
     * Readable bytes added per day over the last 14 days, zero-filled.
     *
     * @return list<array{date: string, bytes_added: int}>
     */
    public function storageTrend(Request $request, CarbonInterface $now): array
    {
        $days = 14;
        $startDate = $now->copy()->startOfDay()->subDays($days - 1);

        $bytesAddedByDate = $this->readScope->files($request)
            ->where('type', FileTypeEnum::File)
            ->where('created_at', '>=', $startDate)
            // raw-sql: reviewed — fixed aggregate/group-by analytics; no user identifiers in SQL
            ->selectRaw('DATE(created_at) as date, COALESCE(SUM(size), 0) as bytes_added')
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->mapWithKeys(fn ($row): array => [(string) $row->getAttribute('date') => (int) $row->getAttribute('bytes_added')])
            ->all();

        $trend = [];
        for ($dayOffset = 0; $dayOffset < $days; $dayOffset++) {
            $date = $startDate->copy()->addDays($dayOffset)->toDateString();
            $trend[] = [
                'date' => $date,
                'bytes_added' => (int) ($bytesAddedByDate[$date] ?? 0),
            ];
        }

        return $trend;
    }

    /**
     * Readable collections and their item counts, ordered by name.
     * Resolve visibility per request because collection access can change independently of the counts.
     *
     * @return list<array{id: int, name: string, slug: string, items_count: int}>
     */
    public function collectionCounts(Request $request): array
    {
        $collections = $this->readScope->collections($request);

        if ($collections->isEmpty()) {
            return [];
        }

        $counts = $this->readScope->items($request)
            // raw-sql: reviewed — counts come from the already authorized item query
            ->selectRaw('collection_id, COUNT(*) as items_count')
            ->groupBy('collection_id')
            ->get()
            ->mapWithKeys(fn ($row): array => [$row->collection_id => (int) $row->getAttribute('items_count')]);

        return $collections
            ->map(fn (Collection $collection): array => [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
                'items_count' => $counts->get($collection->id, 0),
            ])
            ->all();
    }

    /**
     * Activity-log entries per day over the last 30 days, zero-filled.
     *
     * @return list<array{date: string, count: int}>
     */
    public function activityOverTime(Request $request, CarbonInterface $now): array
    {
        $days = 30;
        $startDate = $now->copy()->startOfDay()->subDays($days - 1);

        $countsByDate = $this->readScope->activity($request)
            ->where('created_at', '>=', $startDate)
            // raw-sql: reviewed — fixed aggregate/group-by analytics; no user identifiers in SQL
            ->selectRaw('DATE(created_at) as date, COUNT(*) as activity_count')
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->mapWithKeys(fn ($row): array => [(string) $row->getAttribute('date') => (int) $row->getAttribute('activity_count')])
            ->all();

        $series = [];
        for ($dayOffset = 0; $dayOffset < $days; $dayOffset++) {
            $date = $startDate->copy()->addDays($dayOffset)->toDateString();
            $series[] = [
                'date' => $date,
                'count' => (int) ($countsByDate[$date] ?? 0),
            ];
        }

        return $series;
    }

    /**
     * Created, updated and deleted content-item events over the last 30 days.
     *
     * @return array{created: int, updated: int, deleted: int}
     */
    public function contentEventBreakdown(Request $request, CarbonInterface $now): array
    {
        $startDate = $now->copy()->startOfDay()->subDays(29);

        $rows = $this->readScope->contentEvents($request)
            ->where('created_at', '>=', $startDate)
            ->whereIn('event', ['created', 'updated', 'deleted'])
            // raw-sql: reviewed — fixed aggregate/group-by analytics; no user identifiers in SQL
            ->selectRaw('event, COUNT(*) as event_count')
            ->groupBy('event')
            ->get()
            ->mapWithKeys(fn ($row): array => [(string) $row->event => (int) $row->getAttribute('event_count')])
            ->all();

        return [
            'created' => (int) ($rows['created'] ?? 0),
            'updated' => (int) ($rows['updated'] ?? 0),
            'deleted' => (int) ($rows['deleted'] ?? 0),
        ];
    }

    /**
     * Activity descriptions are free text and can refer to resources beyond the authorized subject.
     */
    private function activityDescription(Activity $activity): string
    {
        return match ($activity->event) {
            'created' => __('Created'),
            'updated' => __('Updated'),
            'deleted' => __('Deleted'),
            'restored' => __('Restored'),
            'login' => __('User logged in'),
            'logout' => __('User logged out'),
            'failed' => __('Failed activity'),
            'ai_mutation' => __('AI mutation'),
            default => __('Activity'),
        };
    }
}
