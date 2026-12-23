import type { TFunction } from 'i18next';
import { CircleCheck, CircleX, TriangleAlert } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { ExternalLink } from '@/components/external-link';
import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { formatBytes, formatNumber, formatRelativeTime } from '@/lib/format';
import { cn } from '@/lib/utils';

/**
 * Current-state snapshot for the admin instance health card (docs/dashboard.md).
 * Counts, times and percents only: never a hostname, connection string, secret
 * or stack trace. A null field means that check could not be computed.
 */
export type InstanceHealthStatus = 'ok' | 'warning' | 'failing';

export type InstanceHealthQueue = {
    status: InstanceHealthStatus;
    pending: number | null;
    failed: number | null;
    /** True when `failed` is the count cap, so the card shows it as a lower bound. */
    isFailedCapped?: boolean;
};

export type InstanceHealthScheduler = {
    status: InstanceHealthStatus;
    lastRunAt: string | null;
    isLate: boolean;
    /** False when the last-run check itself could not be read. */
    isReadable: boolean;
};

export type InstanceHealthReachability = {
    status: InstanceHealthStatus;
    isReachable: boolean | null;
};

export type InstanceHealthDisk = {
    status: InstanceHealthStatus;
    freeBytes: number | null;
    usedPercent: number | null;
};

export type InstanceHealthSnapshot = {
    status: InstanceHealthStatus;
    queue: InstanceHealthQueue;
    scheduler: InstanceHealthScheduler;
    database: InstanceHealthReachability;
    cache: InstanceHealthReachability;
    disk: InstanceHealthDisk;
    isPrivateOidcHostAllowed: boolean;
    version: string;
    buildId: string | null;
    /** Public Excubia URL when this instance is connected; omit otherwise. */
    excubiaUrl?: string | null;
};

const STATUS_BADGE: Record<
    InstanceHealthStatus,
    { variant: 'success' | 'warning' | 'destructive'; icon: LucideIcon }
> = {
    ok: { variant: 'success', icon: CircleCheck },
    warning: { variant: 'warning', icon: TriangleAlert },
    failing: { variant: 'destructive', icon: CircleX },
};

/**
 * Admin-only current health of this instance: queue, scheduler, database,
 * cache, disk, version and build. The product withholds the snapshot from
 * anyone who is not an instance administrator; a null snapshot still renders
 * a failing card so a broken check never takes the dashboard down.
 */
export function InstanceHealthCard({
    health,
    className,
}: {
    health: InstanceHealthSnapshot | null;
    className?: string;
}) {
    const { t } = useTranslation();
    const status = health?.status ?? 'failing';

    return (
        <Card
            className={cn(className)}
            data-test="instance-health-card"
            data-status={status}
        >
            <CardHeader className="pb-3">
                <CardTitle>{t('instanceHealth.title')}</CardTitle>
                <CardAction>
                    <StatusBadge status={status} />
                </CardAction>
            </CardHeader>
            <CardContent>
                {health === null ? (
                    <p className="text-sm text-muted-foreground">
                        {t('instanceHealth.readFailed')}
                    </p>
                ) : (
                    <dl className="flex flex-col gap-3">
                        <HealthRow
                            label={t('instanceHealth.queue')}
                            detail={queueDetail(health.queue, t)}
                            status={health.queue.status}
                        />
                        <HealthRow
                            label={t('instanceHealth.scheduler')}
                            detail={schedulerDetail(health.scheduler, t)}
                            status={health.scheduler.status}
                        />
                        <HealthRow
                            label={t('instanceHealth.database')}
                            detail={reachabilityDetail(health.database, t)}
                            status={health.database.status}
                        />
                        <HealthRow
                            label={t('instanceHealth.cache')}
                            detail={reachabilityDetail(health.cache, t)}
                            status={health.cache.status}
                        />
                        <HealthRow
                            label={t('instanceHealth.disk')}
                            detail={diskDetail(health.disk, t)}
                            status={health.disk.status}
                        />
                        {health.isPrivateOidcHostAllowed ? (
                            <HealthRow
                                label={t('instanceHealth.privateOidcHost')}
                                detail={t(
                                    'instanceHealth.privateOidcHostWarning',
                                )}
                                status="warning"
                            />
                        ) : null}
                        <HealthRow
                            label={t('instanceHealth.version')}
                            detail={versionDetail(health, t)}
                            status="ok"
                        />
                    </dl>
                )}
                {health?.excubiaUrl ? (
                    <p className="mt-4">
                        <ExternalLink href={health.excubiaUrl}>
                            {t('instanceHealth.detailsInExcubia')}
                        </ExternalLink>
                    </p>
                ) : null}
            </CardContent>
        </Card>
    );
}

function StatusBadge({ status }: { status: InstanceHealthStatus }) {
    const { t } = useTranslation();
    const badge = STATUS_BADGE[status];
    const Icon = badge.icon;

    return (
        <Badge variant={badge.variant}>
            <Icon aria-hidden />
            {t(`instanceHealth.status.${status}`)}
        </Badge>
    );
}

function HealthRow({
    label,
    detail,
    status,
}: {
    label: string;
    detail: string;
    status: InstanceHealthStatus;
}) {
    // A grouping div may hold only dt and dd; the badge lives in its own dd so
    // axe definition-list and dlitem stay clean.
    return (
        <div className="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-x-4 gap-y-1">
            <dt className="text-sm font-medium">{label}</dt>
            <dd className="col-start-2 row-start-1">
                <StatusBadge status={status} />
            </dd>
            <dd
                className="col-start-1 min-w-0 text-sm wrap-anywhere text-muted-foreground"
                title={detail}
            >
                {detail}
            </dd>
        </div>
    );
}

function queueDetail(queue: InstanceHealthQueue, t: TFunction): string {
    if (queue.pending === null || queue.failed === null) {
        return t('instanceHealth.unavailable');
    }

    const failedCount = formatNumber(queue.failed);

    return t('instanceHealth.queueDetail', {
        pending: formatNumber(queue.pending),
        failed: queue.isFailedCapped
            ? t('instanceHealth.failedCapped', { failed: failedCount })
            : failedCount,
    });
}

function schedulerDetail(
    scheduler: InstanceHealthScheduler,
    t: TFunction,
): string {
    if (!scheduler.isReadable) {
        return t('instanceHealth.unavailable');
    }

    if (scheduler.lastRunAt === null) {
        return t('instanceHealth.schedulerNever');
    }

    const lastRun = formatRelativeTime(scheduler.lastRunAt);

    if (lastRun === '') {
        return t('instanceHealth.unavailable');
    }

    return scheduler.isLate
        ? t('instanceHealth.schedulerLate', { time: lastRun })
        : t('instanceHealth.schedulerLastRun', { time: lastRun });
}

function reachabilityDetail(
    check: InstanceHealthReachability,
    t: TFunction,
): string {
    if (check.isReachable === null) {
        return t('instanceHealth.unavailable');
    }

    return check.isReachable
        ? t('instanceHealth.reachable')
        : t('instanceHealth.unreachable');
}

function diskDetail(disk: InstanceHealthDisk, t: TFunction): string {
    if (disk.freeBytes === null || disk.usedPercent === null) {
        return t('instanceHealth.unavailable');
    }

    return t('instanceHealth.diskDetail', {
        percent: formatNumber(disk.usedPercent / 100, {
            style: 'percent',
            maximumFractionDigits: 0,
        }),
        free: formatBytes(disk.freeBytes),
    });
}

function versionDetail(health: InstanceHealthSnapshot, t: TFunction): string {
    if (health.buildId === null || health.buildId === '') {
        return health.version;
    }

    return t('instanceHealth.versionDetail', {
        version: health.version,
        build: health.buildId,
    });
}
