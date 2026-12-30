import { Activity, Inbox } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { KpiTile } from '@/components/charts/kpi-tile';
import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { DashboardBarChart } from '@/components/dashboard/dashboard-bar-chart';
import type { HealthMetrics } from '@/components/dashboard/dashboard-types';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { formatNumber } from '@/lib/format';
import jobs from '@/routes/jobs';

/**
 * The Health tab: a services card with the queue, broadcast, Redis and Horizon status, the
 * pending jobs, Pulse counters for the last 24 hours and Horizon workloads, each with its own
 * empty state when the service is not available. Statuses are badges, not key numbers.
 * Job counts link to the job monitor only when it lists the same store; Horizon and Pulse
 * have their own non-Inertia dashboards, so their tiles stay unlinked.
 */
export function DashboardHealthPanel({ health }: { health?: HealthMetrics }) {
    const { t } = useTranslation();
    const { can } = useCan();

    if (!health) {
        return (
            <div
                className="text-sm text-muted-foreground"
                data-test="dashboard-health"
            >
                {t('dashboard.healthUnavailable')}
            </div>
        );
    }

    const horizon = health.horizon;
    const jobsHref = can(PermissionEnum.CanShowJobs)
        ? jobs.index.url()
        : undefined;
    // The job monitor lists the database `jobs` table only.
    const pendingJobsHref =
        health.queue_connection === 'database' ? jobsHref : undefined;
    const pulseQuiet =
        health.exceptions_24h === 0 &&
        health.slow_jobs_24h === 0 &&
        health.slow_queries_24h === 0;
    const pulseChart = [
        {
            metric: t('dashboard.healthExceptions'),
            count: health.exceptions_24h,
        },
        { metric: t('dashboard.healthSlowJobs'), count: health.slow_jobs_24h },
        {
            metric: t('dashboard.healthSlowQueries'),
            count: health.slow_queries_24h,
        },
    ];
    const pulseContext = health.pulse_enabled
        ? t('dashboard.healthPulseDesc', { ingest: health.pulse_ingest })
        : t('dashboard.healthPulseOff');
    const horizonStats: { label: string; value: string; href?: string }[] = [
        {
            label: t('dashboard.healthHorizonPending'),
            value: formatNumber(horizon.pending),
        },
        {
            label: t('dashboard.healthHorizonFailed'),
            value: formatNumber(horizon.failed),
        },
        {
            label: t('dashboard.healthHorizonProcesses'),
            value: formatNumber(horizon.processes),
        },
        {
            label: t('dashboard.healthHorizonThroughput'),
            value: formatNumber(horizon.jobs_per_minute ?? 0),
        },
        {
            label: t('dashboard.healthFailedJobs'),
            value: formatNumber(health.failed_jobs),
            href: jobsHref,
        },
    ];

    return (
        <div className="flex flex-col gap-4" data-test="dashboard-health">
            <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                <HealthServicesCard health={health} />
                <KpiTile
                    className="xl:col-span-4"
                    label={t('dashboard.healthPendingJobs')}
                    value={formatNumber(health.pending_jobs)}
                    secondary={t('dashboard.statFailedJobsHeadline', {
                        count: health.failed_jobs,
                    })}
                    href={pendingJobsHref}
                />
            </section>

            {health.pulse_available ? (
                <section
                    className="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:*:last:odd:col-span-2 xl:grid-cols-3 xl:*:last:odd:col-span-1"
                    aria-label={t('dashboard.healthPulseTitle')}
                >
                    {pulseChart.map((row) => (
                        <KpiTile
                            key={row.metric}
                            label={row.metric}
                            value={formatNumber(row.count)}
                            secondary={pulseContext}
                        />
                    ))}
                </section>
            ) : null}

            <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                {!health.pulse_available ? (
                    <Card className="xl:col-span-5">
                        <CardHeader className="pb-3">
                            <CardTitle>
                                {t('dashboard.healthPulseTitle')}
                            </CardTitle>
                            <CardDescription>{pulseContext}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <p className="text-sm text-muted-foreground">
                                {t('dashboard.healthPulseEmpty')}
                            </p>
                        </CardContent>
                    </Card>
                ) : null}

                <Card
                    className={
                        health.pulse_available
                            ? 'xl:col-span-12'
                            : 'xl:col-span-7'
                    }
                >
                    <CardHeader className="pb-3">
                        <CardTitle>
                            {t('dashboard.healthPulseChartTitle')}
                        </CardTitle>
                        <CardDescription>
                            {t('dashboard.healthPulseChartDesc')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <div className="flex min-h-44 w-full flex-col">
                            {!health.pulse_available || pulseQuiet ? (
                                <PageEmptyState
                                    icon={Activity}
                                    title={t('dashboard.healthPulseQuiet')}
                                    description={t(
                                        'emptyState.dashboard.genericDescription',
                                    )}
                                    compact
                                    className="h-44 border-0"
                                />
                            ) : (
                                <div className="h-72 w-full">
                                    <DashboardBarChart
                                        data={pulseChart}
                                        categoryKey="metric"
                                        label={t('dashboard.events')}
                                        summaryTitle={t(
                                            'dashboard.healthPulseChartTitle',
                                        )}
                                        color="var(--color-primary)"
                                    />
                                </div>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </section>

            {horizon.available ? (
                <section
                    className="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:*:last:odd:col-span-2 xl:grid-cols-5 xl:*:last:odd:col-span-1"
                    aria-label={t('dashboard.healthHorizonTitle')}
                >
                    {horizonStats.map((stat) => (
                        <KpiTile
                            key={stat.label}
                            label={stat.label}
                            value={stat.value}
                            secondary={t('dashboard.healthHorizonTitle')}
                            href={stat.href}
                        />
                    ))}
                </section>
            ) : null}

            <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                {!horizon.available ? (
                    <Card className="xl:col-span-5">
                        <CardHeader className="pb-3">
                            <CardTitle>
                                {t('dashboard.healthHorizonTitle')}
                            </CardTitle>
                            <CardDescription>
                                {t('dashboard.healthHorizonUnavailable')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <p className="text-sm text-muted-foreground">
                                {t('dashboard.healthHorizonEmpty')}
                            </p>
                        </CardContent>
                    </Card>
                ) : null}

                <Card
                    className={
                        horizon.available ? 'xl:col-span-12' : 'xl:col-span-7'
                    }
                >
                    <CardHeader className="pb-3">
                        <CardTitle>
                            {t('dashboard.healthWorkloadsTitle')}
                        </CardTitle>
                        <CardDescription>
                            {t('dashboard.healthWorkloadsDesc')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {!horizon.available ||
                        horizon.workloads.length === 0 ? (
                            <PageEmptyState
                                icon={Inbox}
                                title={t('dashboard.healthWorkloadsEmpty')}
                                description={t(
                                    'emptyState.dashboard.genericDescription',
                                )}
                                compact
                                className="border-0"
                            />
                        ) : (
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t(
                                                    'dashboard.healthWorkloadQueue',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[6rem] text-right tabular-nums">
                                                {t(
                                                    'dashboard.healthWorkloadLength',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[6rem] text-right tabular-nums">
                                                {t(
                                                    'dashboard.healthWorkloadWait',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[6rem] text-right tabular-nums">
                                                {t(
                                                    'dashboard.healthWorkloadProcesses',
                                                )}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody className="[&_td]:h-10">
                                        {horizon.workloads.map((row) => (
                                            <TableRow key={row.name}>
                                                <TableCell className="font-medium">
                                                    {row.name}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums">
                                                    {formatNumber(row.length)}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums">
                                                    {t(
                                                        'dashboard.healthWorkloadWaitSeconds',
                                                        {
                                                            seconds:
                                                                formatNumber(
                                                                    row.wait,
                                                                ),
                                                        },
                                                    )}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums">
                                                    {formatNumber(
                                                        row.processes,
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </section>
        </div>
    );
}

/**
 * The service statuses: readings, not counts, so badges rather than KPI tiles. The badge text
 * carries the state; its colour only repeats it.
 */
function HealthServicesCard({ health }: { health: HealthMetrics }) {
    const { t } = useTranslation();
    const horizon = health.horizon;
    const services = [
        {
            label: t('dashboard.healthQueue'),
            value: health.queue_connection || t('dashboard.healthNotSet'),
            variant: 'secondary' as const,
        },
        {
            label: t('dashboard.healthBroadcast'),
            value: health.broadcast_connection || t('dashboard.healthNotSet'),
            variant: 'secondary' as const,
        },
        {
            label: t('dashboard.healthRedis'),
            value: health.redis_ok
                ? t('dashboard.healthOk')
                : t('dashboard.healthDown'),
            variant: health.redis_ok
                ? ('success' as const)
                : ('destructive' as const),
        },
        ...(horizon.available
            ? [
                  {
                      label: t('dashboard.healthHorizonTitle'),
                      value:
                          horizon.status === 'running'
                              ? t('dashboard.healthHorizonRunning')
                              : t('dashboard.healthHorizonStopped'),
                      variant:
                          horizon.status === 'running'
                              ? ('success' as const)
                              : ('destructive' as const),
                  },
              ]
            : []),
    ];

    return (
        <Card className="xl:col-span-8">
            <CardHeader className="pb-3">
                <CardTitle>{t('dashboard.healthServicesTitle')}</CardTitle>
            </CardHeader>
            <CardContent>
                <dl className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    {services.map((service) => (
                        <div
                            key={service.label}
                            className="flex flex-col gap-1.5"
                        >
                            <dt className="text-sm text-muted-foreground">
                                {service.label}
                            </dt>
                            <dd>
                                <Badge variant={service.variant}>
                                    {service.value}
                                </Badge>
                            </dd>
                        </div>
                    ))}
                </dl>
            </CardContent>
        </Card>
    );
}
