import { Link } from '@inertiajs/react';
import { Activity, FolderOpen, Inbox } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TableCellLine } from '@/components/admin/table-cell-line';
import { DashboardBarChart } from '@/components/dashboard/dashboard-bar-chart';
import type {
    ActivityOverTimeItem,
    CollectionCountItem,
    ContentEventBreakdown,
} from '@/components/dashboard/dashboard-types';
import { CardTableScroll } from '@/components/layout/card-table-scroll';
import { Button } from '@/components/ui/button';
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
import { formatNumber } from '@/lib/format';

/**
 * Overview insights row: items per collection, activity over the last seven days and the
 * created / updated / deleted content event breakdown.
 */
export function DashboardInsightsSection({
    collectionCounts,
    activityOverTime,
    contentEventBreakdown,
}: {
    collectionCounts: CollectionCountItem[];
    activityOverTime: ActivityOverTimeItem[];
    contentEventBreakdown: ContentEventBreakdown;
}) {
    const { t } = useTranslation();
    const activityLast7 = activityOverTime.slice(-7);
    const eventBreakdownChart = [
        { event: t('dashboard.created'), count: contentEventBreakdown.created },
        { event: t('dashboard.updated'), count: contentEventBreakdown.updated },
        { event: t('dashboard.deleted'), count: contentEventBreakdown.deleted },
    ];

    return (
        <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
            <Card className="xl:col-span-4">
                <CardHeader className="pb-3">
                    <CardTitle>{t('dashboard.insightsCollections')}</CardTitle>
                    <CardDescription>
                        {t('dashboard.insightsCollectionsDesc')}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <CardTableScroll
                        className="max-h-64"
                        label={t('dashboard.insightsCollections')}
                    >
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t('dashboard.collection')}
                                    </TableHead>
                                    <TableHead className="w-[6rem] text-right tabular-nums">
                                        {t('dashboard.items')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody className="[&_td]:h-10">
                                {collectionCounts.map((row) => (
                                    <TableRow key={row.id}>
                                        <TableCell className="max-w-0 min-w-0">
                                            <TableCellLine
                                                primary={row.name}
                                                secondary={row.slug}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatNumber(row.items_count)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {collectionCounts.length === 0 ? (
                                    <TableRow>
                                        <TableCell className="p-3" colSpan={2}>
                                            <PageEmptyState
                                                icon={FolderOpen}
                                                title={t(
                                                    'dashboard.noCollections',
                                                )}
                                                description={t(
                                                    'emptyState.dashboard.collectionsDescription',
                                                )}
                                                action={
                                                    <Button asChild>
                                                        <Link href="/collections">
                                                            {t(
                                                                'emptyState.dashboard.collectionsCta',
                                                            )}
                                                        </Link>
                                                    </Button>
                                                }
                                                compact
                                                className="border-0"
                                            />
                                        </TableCell>
                                    </TableRow>
                                ) : null}
                            </TableBody>
                        </Table>
                    </CardTableScroll>
                </CardContent>
            </Card>

            <Card className="xl:col-span-5">
                <CardHeader className="pb-3">
                    <CardTitle>{t('dashboard.insightsActivity')}</CardTitle>
                    <CardDescription>
                        {t('dashboard.insightsActivityDesc')}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <div className="flex min-h-56 w-full flex-col">
                        {activityLast7.every((row) => row.count === 0) ? (
                            <PageEmptyState
                                icon={Activity}
                                title={t('dashboard.noActivity7d')}
                                description={t(
                                    'emptyState.dashboard.activityDescription',
                                )}
                                compact
                                className="h-56 border-0"
                            />
                        ) : (
                            <div className="h-80 w-full">
                                <DashboardBarChart
                                    data={activityLast7}
                                    categoryKey="date"
                                    label={t('dashboard.events')}
                                    summaryTitle={t(
                                        'dashboard.insightsActivity',
                                    )}
                                    color="var(--color-primary)"
                                    tickFormatter={(value) => value.slice(5)}
                                />
                            </div>
                        )}
                    </div>
                </CardContent>
            </Card>

            <Card className="xl:col-span-3">
                <CardHeader className="pb-3">
                    <CardTitle>{t('dashboard.contentEvents')}</CardTitle>
                    <CardDescription>
                        {t('dashboard.contentEventsDesc')}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <div className="flex min-h-56 w-full flex-col">
                        {eventBreakdownChart.every((row) => row.count === 0) ? (
                            <PageEmptyState
                                icon={Inbox}
                                title={t('dashboard.noContentEvents')}
                                description={t(
                                    'emptyState.dashboard.genericDescription',
                                )}
                                compact
                                className="h-56 border-0"
                            />
                        ) : (
                            <div className="h-80 w-full">
                                <DashboardBarChart
                                    data={eventBreakdownChart}
                                    categoryKey="event"
                                    label={t('dashboard.events')}
                                    summaryTitle={t('dashboard.contentEvents')}
                                    color="var(--color-chart-2, var(--color-primary))"
                                />
                            </div>
                        )}
                    </div>
                </CardContent>
            </Card>
        </section>
    );
}
