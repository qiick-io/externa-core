import { useTranslation } from 'react-i18next';
import { KpiTile } from '@/components/charts/kpi-tile';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { formatBytes, formatNumber } from '@/lib/format';
import files from '@/routes/files';
import { DashboardActivityStorageRow } from '@/components/dashboard/dashboard-activity-storage-row';
import { DashboardAuditRow } from '@/components/dashboard/dashboard-audit-row';
import { DashboardInsightsSection } from '@/components/dashboard/dashboard-insights-section';
import type { DashboardOverviewMetrics } from '@/components/dashboard/dashboard-types';

/**
 * The Overview tab: file and upload key numbers, then the insights, activity / storage and
 * audit rows. The defaults cover props the server leaves out of older payloads. Files links
 * to the file manager when the viewer may open it; the uploads have no list to open.
 */
export function DashboardOverviewPanel({
    latestActivity,
    fileStats,
    uploadHealth,
    mostActiveUsers,
    suspiciousEvents,
    stuckOrphanUploads,
    largestFiles,
    fileStatsByDisk,
    storageTrend,
    collectionCounts = [],
    activityOverTime = [],
    contentEventBreakdown = { created: 0, updated: 0, deleted: 0 },
}: DashboardOverviewMetrics) {
    const { t } = useTranslation();
    const { can } = useCan();
    const filesHref = can(PermissionEnum.CanShowFiles)
        ? files.index.url()
        : undefined;

    return (
        <div className="flex flex-col gap-4">
            {/* No sparklines or deltas: none of these counts keeps a previous period. */}
            <section className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <KpiTile
                    label={t('dashboard.files')}
                    value={formatNumber(fileStats.files_count)}
                    secondary={t('dashboard.statFilesHeadline', {
                        count: fileStats.folders_count,
                    })}
                    href={filesHref}
                />
                <KpiTile
                    label={t('dashboard.totalSize')}
                    value={formatBytes(fileStats.files_size_sum)}
                    secondary={t('dashboard.statSizeContext')}
                />
                <KpiTile
                    label={t('dashboard.statUploadsInProgress')}
                    value={formatNumber(uploadHealth.in_progress_count)}
                    secondary={t('dashboard.statInProgressContext')}
                />
                <KpiTile
                    label={t('dashboard.statStaleUploads')}
                    value={formatNumber(uploadHealth.stale_count)}
                    secondary={t('dashboard.statStaleContext')}
                />
            </section>

            <DashboardInsightsSection
                collectionCounts={collectionCounts}
                activityOverTime={activityOverTime}
                contentEventBreakdown={contentEventBreakdown}
            />

            <div className="flex flex-col gap-4">
                <DashboardActivityStorageRow
                    latestActivity={latestActivity}
                    largestFiles={largestFiles}
                    storageTrend={storageTrend}
                />

                <DashboardAuditRow
                    suspiciousEvents={suspiciousEvents}
                    mostActiveUsers={mostActiveUsers}
                    stuckOrphanUploads={stuckOrphanUploads}
                    fileStatsByDisk={fileStatsByDisk}
                />
            </div>
        </div>
    );
}
