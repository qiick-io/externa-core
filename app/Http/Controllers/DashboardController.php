<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Dashboard\DashboardOverviewMetricsService;
use App\Services\InstanceHealthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Renders the dashboard with cached operational and storage metrics.
 */
class DashboardController
{
    /**
     * The dashboard's views after the overview (`/dashboard/{view}`).
     *
     * @var list<string>
     */
    public const array VIEWS = ['health'];

    public function __construct(
        private readonly DashboardOverviewMetricsService $metrics,
    ) {}

    /**
     * Show recent activity, file stats, upload health, and deferred storage breakdowns.
     * `$view` is the tab: null for the overview, otherwise one of {@see self::VIEWS}.
     */
    public function index(Request $request, ?string $view = null): Response|RedirectResponse
    {
        // Links from before the tabs had their own URLs used `?tab=`.
        if ($view === null && in_array($request->query('tab'), self::VIEWS, true)) {
            return to_route('dashboard.view', ['view' => $request->query('tab')]);
        }

        $now = now();
        $viewer = $request->user();
        $permissions = app(EffectivePermissionResolverService::class);
        $instanceHealthProps = $viewer instanceof User && (
            $permissions->isSuperAdmin($viewer)
            || in_array(RoleEnum::Admin->value, $permissions->roleNamesFor($viewer), true)
        )
            ? ['instanceHealth' => fn (): ?array => app(InstanceHealthService::class)->snapshot()]
            : [];

        return Inertia::render('dashboard', [
            'view' => $view ?? 'overview',
            ...$instanceHealthProps,
            'latestActivity' => fn (): array => $this->metrics->latestActivity($request),
            'fileStats' => fn (): array => $this->metrics->fileStats($request),
            'uploadHealth' => fn (): array => $this->metrics->uploadHealth($request, $now),
            'mostActiveUsers' => fn (): array => $this->metrics->mostActiveUsers($request, $now),
            'suspiciousEvents' => fn (): array => $this->metrics->suspiciousEvents($request, $now),
            'stuckOrphanUploads' => fn (): array => $this->metrics->stuckOrphanUploads($request, $now),
            'health' => fn (): array => $this->metrics->health($request, $now),
            'largestFiles' => fn (): array => $this->metrics->largestFiles($request),
            'fileStatsByDisk' => Inertia::defer(
                fn (): array => $this->metrics->fileStatsByDisk($request),
                'storage',
            ),
            'storageTrend' => fn (): array => $this->metrics->storageTrend($request, $now),
            'collectionCounts' => fn (): array => $this->metrics->collectionCounts($request),
            'activityOverTime' => fn (): array => $this->metrics->activityOverTime($request, $now),
            'contentEventBreakdown' => fn (): array => $this->metrics->contentEventBreakdown($request, $now),
        ]);
    }
}
