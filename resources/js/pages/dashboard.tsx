import { TriangleAlert } from 'lucide-react';
import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { DashboardHealthPanel } from '@/components/dashboard/dashboard-health-panel';
import { DashboardOverviewPanel } from '@/components/dashboard/dashboard-overview-panel';
import { DashboardTabs } from '@/components/dashboard/dashboard-tabs';
import type {
    DashboardOverviewMetrics,
    DashboardView,
    HealthMetrics,
} from '@/components/dashboard/dashboard-types';
import { InstanceHealthCard } from '@/components/instance-health-card';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import type { InstanceHealthSnapshot } from '@/components/instance-health-card';
import { PageLayout } from '@/components/layout/page-layout';
import AppLayout from '@/layouts/app-layout';
import { dashboard } from '@/routes';
import type { BreadcrumbItem } from '@/types';

type DashboardProps = DashboardOverviewMetrics & {
    health?: HealthMetrics;
    /** The tab, from the URL: `/dashboard` or `/dashboard/{view}`. */
    view: DashboardView;
    /** The private host warning is Externa's own: the shared card does not have it. */
    instanceHealth?:
        | (InstanceHealthSnapshot & { isPrivateOidcHostAllowed: boolean })
        | null;
};

/**
 * Main dashboard with activity, storage, and upload health widgets.
 * @returns {JSX.Element}
 */
export default function Dashboard({
    health,
    view,
    instanceHealth,
    ...overviewMetrics
}: DashboardProps) {
    const { t } = useTranslation();
    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t('dashboard.title'),
            href: dashboard(),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('dashboard.title')} />
            <DashboardTabs view={view} />
            <PageLayout scrollContent>
                {view === 'health' ? (
                    <div className="flex flex-col gap-4">
                        {instanceHealth?.isPrivateOidcHostAllowed ? (
                            <Alert variant="warning">
                                <TriangleAlert aria-hidden />
                                <AlertTitle>
                                    {t('instanceHealth.privateOidcHost')}
                                </AlertTitle>
                                <AlertDescription>
                                    {t('instanceHealth.privateOidcHostWarning')}
                                </AlertDescription>
                            </Alert>
                        ) : null}
                        <DashboardHealthPanel health={health} />
                    </div>
                ) : (
                    <div className="flex flex-col gap-4">
                        <DashboardOverviewPanel {...overviewMetrics} />
                        {instanceHealth !== undefined ? (
                            <InstanceHealthCard health={instanceHealth} />
                        ) : null}
                    </div>
                )}
            </PageLayout>
        </AppLayout>
    );
}
