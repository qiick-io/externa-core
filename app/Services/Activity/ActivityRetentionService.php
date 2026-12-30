<?php

declare(strict_types=1);

namespace App\Services\Activity;

use App\Actions\PruneActivityLogAction;
use App\Models\Activity;
use App\Services\Settings\ProjectSettingsService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Qiick\Audit\Audit;
use Throwable;

/**
 * Activity log retention (Settings → General) over qiick/laravel-audit, which owns the purge, the
 * age floors and the legal holds.
 */
final class ActivityRetentionService
{
    /** The longest age qiick/laravel-audit accepts. */
    public const int MAXIMUM_AGE_DAYS = 365000;

    /** The commands that delete activity: AppServiceProvider applies the saved policy to each. */
    public const array PURGE_COMMANDS = ['audit:prune', 'activitylog:clean'];

    private const int LOCK_CHECK_SECONDS = 5;

    public function __construct(private readonly ProjectSettingsService $settings) {}

    /**
     * Puts the saved policy in the config the package reads. The maximum age is never set on
     * `audit.retention_days`: raising that floor makes audit:verify report the gaps of earlier
     * purges as chain breaks.
     */
    public function applyPolicy(): void
    {
        $policy = $this->settings->general()->activityRetention();

        // One by one: the operator's other retention keys, such as `context_keys`, must stay.
        config([
            'audit.retention.keep_latest' => $policy['activity_keep_latest'],
            'audit.retention.max_age_days' => $policy['activity_retention_days'],
            'audit.retention.max_rows' => $policy['activity_max_rows'],
            'audit.retention.logs' => [],
        ]);
    }

    /**
     * @return array{minimumAgeDays: int, securityMinimumAgeDays: int, securityLogNames: list<string>}
     */
    public function floors(): array
    {
        /** @var non-empty-list<string> $securityLogNames */
        $securityLogNames = config()->array('audit.security_log_names');

        return [
            'minimumAgeDays' => Audit::retentionPolicy()->minimumAgeDays,
            'securityMinimumAgeDays' => Audit::retentionPolicy($securityLogNames[0])->minimumAgeDays,
            'securityLogNames' => $securityLogNames,
        ];
    }

    /**
     * The last scheduled purge, from the entry PruneActivityLogAction wrote; null before the first.
     *
     * @return array{at: string|null, isSuccessful: bool, deletedRows: int|null, hasRemainingWork: bool, isOverLimit: bool}|null
     */
    public function lastPurge(): ?array
    {
        $activity = Activity::query()->where('event', PruneActivityLogAction::EVENT)->latest('created_at')->latest('id')->first();

        if (! $activity instanceof Activity) {
            return null;
        }

        $deletedRows = $activity->properties?->get('deleted_rows');

        return [
            'at' => $activity->created_at?->toIso8601String(),
            'isSuccessful' => $activity->properties?->get('is_successful') === true,
            'deletedRows' => is_int($deletedRows) ? $deletedRows : null,
            'hasRemainingWork' => $activity->properties?->get('has_remaining_work') === true,
            'isOverLimit' => $activity->properties?->get('is_over_limit') === true,
        ];
    }

    /**
     * Whether the purge can run: the result of `audit:check --quick`.
     *
     * @return array{isReady: bool, message: string}
     */
    public function readiness(): array
    {
        $readiness = Audit::readiness();

        return ['isReady' => $readiness->isReady, 'message' => implode("\n", $readiness->problems)];
    }

    /** The part of `audit:check` that can run before the migrations: a lock every process shares. */
    public function hasSharedLock(): bool
    {
        // shortcut: a failover store backed by one of these is not detected here, audit:check refuses it after the migrations.
        if (Cache::getStore() instanceof ArrayStore || Cache::getStore() instanceof NullStore) {
            return false;
        }

        try {
            return Cache::lock('externa:activity-purge-check:'.Str::uuid(), self::LOCK_CHECK_SECONDS)->get(static fn (): bool => true) === true;
        } catch (Throwable) {
            return false;
        }
    }
}
