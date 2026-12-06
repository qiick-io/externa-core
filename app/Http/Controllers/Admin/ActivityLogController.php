<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Http\Resources\Admin\ActivityLogResource;
use App\Models\User;
use App\Services\Activity\ActivityLogPublicIdentifierService;
use App\Services\Activity\FilterableActivityEventsService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin activity log browser with user, event, and date filters.
 *
 * Export follows the fleet lessons from Excubia/Instituta: newest-first under the
 * sync cap, CSV formula neutralisation, soft-delete / perimeter masking, public
 * identifiers for related models, and an `activity_exported` audit row.
 */
class ActivityLogController extends Controller
{
    use AuthorizesWithPermissionTrait;
    use ValidatesListPerPageTrait;
    use ValidatesSearchQueryTrait;

    public function __construct(
        private readonly OrganisationScopeService $organisations,
        private readonly ActivityLogPublicIdentifierService $publicIdentifiers,
    ) {}

    /**
     * ponytail: sync stream cap — queue/zip export if product needs >10k rows.
     */
    private const EXPORT_ROW_LIMIT = 10_000;

    /**
     * List activity log entries with optional filters for the admin index page.
     */
    public function index(Request $request): Response
    {
        $this->authorizePermission(PermissionEnum::CanShowActivityLogs->value);
        $viewer = $request->user();
        abort_unless($viewer instanceof User, 403);

        $filters = $this->resolvedFilters($request);

        $activityLogs = $this->filteredQuery($filters, $viewer)
            ->paginate($this->validatedListPerPage($request))
            ->withQueryString();

        $users = $this->organisations->restrict(User::query(), $viewer)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(100)
            ->get(['id', 'first_name', 'last_name', 'email'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
            ])
            ->values()
            ->all();

        return Inertia::render('admin/activity-logs/index', [
            'activityLogs' => ActivityLogResource::collection($activityLogs),
            'users' => $users,
            'events' => FilterableActivityEventsService::all(),
            'logNames' => ['default', 'auth', 'ai', 'chat', 'settings'],
            'filters' => $filters,
            'exportRowLimit' => self::EXPORT_ROW_LIMIT,
        ]);
    }

    /**
     * Stream filtered activity logs as CSV or JSON (same filters as index).
     *
     * Rows are read in chunks with `lazyByIdDesc()`, not `cursor()`: a cursor never eager-loads
     * `causer` / `subject`, so every row would lazy-load its causer (blocked by
     * `Model::preventLazyLoading()`, which newer framework releases enforce on cursor rows too).
     * Chunks are keyed on the id, not an offset, so an activity logged while the export
     * streams can neither duplicate a row nor push one past the row limit.
     *
     * Side effects: writes an `activity_exported` audit row before streaming starts
     * (who, filters, format); `row_count` is filled when the stream finishes. `ignore_user_abort`
     * keeps that update running if the client disconnects mid-download.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->authorizePermission(PermissionEnum::CanShowActivityLogs->value);
        $viewer = $request->user();
        abort_unless($viewer instanceof User, 403);

        $format = strtolower($request->string('format')->toString());
        if (! in_array($format, ['csv', 'json'], true)) {
            $format = 'csv';
        }

        $filters = $this->resolvedFilters($request);

        // Audit before the stream so a client disconnect cannot skip the activity_exported row.
        // Row count is filled when the stream finishes (ignore_user_abort keeps that update running).
        ignore_user_abort(true);
        /** @var Activity $exportAudit */
        $exportAudit = activity()
            ->causedBy($viewer)
            ->event('activity_exported')
            ->withProperties([
                'format' => $format,
                'filters' => $filters,
                'row_count' => null,
            ])
            ->useLog('default')
            ->log('Activity log exported');

        $activities = $this->filteredQuery($filters, $viewer)
            ->limit(self::EXPORT_ROW_LIMIT)
            ->lazyByIdDesc(200);
        $stamp = now('UTC')->format('Y-m-d-His');
        $filename = "activity-logs-{$stamp}.{$format}";

        $finishAudit = function (int $rowCount) use ($exportAudit, $format, $filters): void {
            $exportAudit->properties = collect([
                'format' => $format,
                'filters' => $filters,
                'row_count' => $rowCount,
            ]);
            $exportAudit->save();
        };

        if ($format === 'json') {
            return response()->streamDownload(function () use ($activities, $finishAudit): void {
                echo '[';
                $isFirst = true;
                $rowCount = 0;

                foreach ($activities as $activity) {
                    /** @var Activity $activity */
                    if (! $isFirst) {
                        echo ',';
                    }

                    $isFirst = false;
                    $rowCount++;
                    echo json_encode($this->exportRow($activity), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }

                echo ']';
                $finishAudit($rowCount);
            }, $filename, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }

        return response()->streamDownload(function () use ($activities, $finishAudit): void {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                $finishAudit(0);

                return;
            }

            // UTF-8 BOM for Excel
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                'id',
                'created_at',
                'log_name',
                'event',
                'description',
                'causer_id',
                'causer_email',
                'subject_type',
                'subject_id',
                'properties',
            ]);

            $rowCount = 0;

            foreach ($activities as $activity) {
                /** @var Activity $activity */
                $row = $this->exportRow($activity);
                $rowCount++;
                fputcsv($output, [
                    $this->csvSafeCell($row['id']),
                    $this->csvSafeCell($row['created_at']),
                    $this->csvSafeCell($row['log_name']),
                    $this->csvSafeCell($row['event']),
                    $this->csvSafeCell($row['description']),
                    $this->csvSafeCell($row['causer_id']),
                    $this->csvSafeCell($row['causer_email']),
                    $this->csvSafeCell($row['subject_type']),
                    $this->csvSafeCell($row['subject_id']),
                    $this->csvSafeCell($row['properties']),
                ]);
            }

            fclose($output);
            $finishAudit($rowCount);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array{
     *     search: string,
     *     user_ids: list<int>,
     *     user_id: int|null,
     *     event: string,
     *     log_name: string,
     *     date_from: string,
     *     date_to: string,
     *     subject_type: string,
     *     subject_id: int|null
     * }
     */
    private function resolvedFilters(Request $request): array
    {
        $search = $this->validatedSearch($request);
        $userIds = $this->resolvedUserIds($request);
        $event = $request->string('event')->toString();
        $logName = $request->string('log_name')->toString();
        [$dateFrom, $dateTo] = $this->resolvedDateRange($request);
        $subjectType = $request->string('subject_type')->trim()->toString();
        $subjectId = $request->integer('subject_id') ?: null;

        return [
            'search' => $search,
            'user_ids' => $userIds,
            'user_id' => count($userIds) === 1 ? $userIds[0] : null,
            'event' => FilterableActivityEventsService::isValid($event) ? $event : '',
            'log_name' => $logName,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ];
    }

    /**
     * @param  array{
     *     search: string,
     *     user_ids: list<int>,
     *     event: string,
     *     log_name: string,
     *     date_from: string,
     *     date_to: string,
     *     subject_type: string,
     *     subject_id: int|null
     * }  $filters
     * @return Builder<Activity>
     */
    private function filteredQuery(array $filters, User $viewer): Builder
    {
        $query = $this->organisations->activityFor($viewer)
            ->latest('id');

        if ($filters['user_ids'] !== []) {
            $query->where('causer_type', (new User)->getMorphClass())
                ->whereIn('causer_id', $filters['user_ids']);
        }

        if ($filters['event'] !== '') {
            $query->forEvent($filters['event']);
        }

        if ($filters['log_name'] !== '') {
            $query->inLog($filters['log_name']);
        }

        if ($filters['date_from'] !== '') {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        if ($filters['subject_type'] !== '' && $filters['subject_id'] !== null) {
            $query->where('subject_type', $filters['subject_type'])
                ->where('subject_id', $filters['subject_id']);
        }

        if ($filters['search'] !== '') {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($inner) use ($term): void {
                $inner->where('description', 'like', $term)
                    ->orWhere('subject_type', 'like', $term)
                    ->orWhere('event', 'like', $term);
            });
        }

        return $query;
    }

    /**
     * Same public fields as {@see ActivityLogResource}: UUIDs for related models,
     * short subject type names, and a null causer for soft-deleted users.
     *
     * @return array{
     *     id: int,
     *     created_at: string|null,
     *     log_name: string|null,
     *     event: string|null,
     *     description: string|null,
     *     causer_id: string|null,
     *     causer_email: string|null,
     *     subject_type: string|null,
     *     subject_id: string|null,
     *     properties: string
     * }
     */
    private function exportRow(Activity $activity): array
    {
        $causer = $activity->causer;
        $subject = $activity->subject;
        $isVisibleCauser = $causer instanceof User && ! $causer->trashed();

        return [
            'id' => $activity->id,
            'created_at' => $activity->created_at?->toIso8601String(),
            'log_name' => $activity->log_name,
            'event' => $activity->event,
            'description' => $activity->description,
            'causer_id' => $isVisibleCauser ? $this->publicIdentifiers->for($causer) : null,
            'causer_email' => $isVisibleCauser ? $causer->email : null,
            'subject_type' => $subject !== null ? class_basename((string) $activity->subject_type) : null,
            'subject_id' => $this->publicIdentifiers->for($subject),
            'properties' => json_encode($activity->properties?->toArray() ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
        ];
    }

    /**
     * Neutralise Excel / LibreOffice CSV formula injection (=, +, -, @, tab, CR).
     */
    private function csvSafeCell(mixed $value): string
    {
        $string = match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_scalar($value) => (string) $value,
            default => '',
        };

        if ($string !== '' && preg_match('/^[=+\-@\t\r]/', $string) === 1) {
            return "'{$string}";
        }

        return $string;
    }

    /**
     * Reads the range the filter bar writes (`date=from..to`) and the legacy pair of bounds.
     *
     * @return array{string, string}
     */
    private function resolvedDateRange(Request $request): array
    {
        $range = $request->string('date')->toString();

        if ($range !== '') {
            $bounds = explode('..', $range, 2);

            return [$bounds[0] ?? '', $bounds[1] ?? ''];
        }

        return [
            $request->string('date_from')->toString(),
            $request->string('date_to')->toString(),
        ];
    }

    /**
     * @return list<int>
     */
    private function resolvedUserIds(Request $request): array
    {
        $raw = $request->input('user_ids', $request->input('user_id'));

        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        $ids = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn (int $id): bool => $id > 0,
        )));
    }
}
