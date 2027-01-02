import { Head, Link, router, usePage } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { TableCellLine } from '@/components/admin/table-cell-line';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import { McpOAuthClientsPanel } from '@/components/settings/mcp-oauth-clients-panel';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import {
    activateLinkedTabOnSpace,
    connectedAppsTabFromUrl,
} from '@/lib/connected-apps-tab';
import { formatDateTime } from '@/lib/format';
import type { LaravelPaginated } from '@/lib/pagination';
import { normalizePaginated } from '@/lib/pagination';
import connectedAppsRoutes from '@/routes/connected-apps';
import { edit as editProfile } from '@/routes/profile';
import type { BreadcrumbItem } from '@/types';

type ConnectedApp = {
    id: number;
    name: string;
    redirectHosts: string[];
    scopes: string[];
    role: string | null;
    collectionSlugs: string[] | null;
    authorizedAt: string | null;
    lastUsedAt: string | null;
};

type OAuthClientRow = {
    id: string;
    name: string;
    redirect_hosts: string[];
    is_revoked: boolean;
    has_authorization: boolean;
    created_at: string | null;
};

type BlockedHostRow = {
    id: number;
    host: string;
    created_at: string | null;
};

/**
 * Settings → Connected apps: personal grants, and for admins an MCP OAuth clients tab.
 */
export default function ConnectedApps({
    connectedApps: connectedAppsProp,
    canManageClients,
    clients,
    blockedHosts,
    isMcpOAuthEnabled,
    hasPassportKeys,
}: {
    connectedApps: LaravelPaginated<ConnectedApp>;
    canManageClients: boolean;
    clients: LaravelPaginated<OAuthClientRow> | null;
    blockedHosts: LaravelPaginated<BlockedHostRow> | null;
    isMcpOAuthEnabled: boolean;
    hasPassportKeys: boolean;
}) {
    const { t } = useTranslation();
    const connectedAppsPage = normalizePaginated(connectedAppsProp);
    const connectedApps = connectedAppsPage.data;
    const { url } = usePage();
    const [pendingRevokeId, setPendingRevokeId] = useState<number | null>(null);
    const [isRevoking, setIsRevoking] = useState(false);
    const activeTab = connectedAppsTabFromUrl(url);
    const appsTabHref = connectedAppsRoutes.index.url();
    const clientsTabHref = `${connectedAppsRoutes.index.url()}?tab=clients`;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settings.layout.title'), href: editProfile() },
        {
            title: t('settings.layout.connectedApps'),
            href: connectedAppsRoutes.index.url(),
        },
    ];

    const columns: ColumnDef<ConnectedApp>[] = [
        {
            id: 'client',
            header: t('connectedApps.columns.client'),
            meta: { cellClassName: 'max-w-56' },
            cell: ({ row }) => (
                <TableCellLine
                    primary={row.original.name}
                    secondary={row.original.redirectHosts.join(', ')}
                />
            ),
        },
        {
            id: 'access',
            header: t('connectedApps.columns.access'),
            meta: { cellClassName: 'max-w-md' },
            cell: ({ row }) => (
                <TableCellLine
                    primary={row.original.scopes.join(', ')}
                    secondary={[
                        row.original.role,
                        row.original.collectionSlugs === null
                            ? t('connectedApps.allCollections')
                            : row.original.collectionSlugs.join(', '),
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                />
            ),
        },
        {
            id: 'lastUsedAt',
            header: t('connectedApps.columns.lastUsed'),
            meta: {
                headerClassName: 'text-right',
                cellClassName: 'text-right whitespace-nowrap tabular-nums',
            },
            cell: ({ row }) =>
                row.original.lastUsedAt
                    ? formatDateTime(row.original.lastUsedAt)
                    : t('connectedApps.neverUsed'),
        },
        {
            id: 'actions',
            size: 40,
            header: t('connectedApps.columns.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
            },
            cell: ({ row }) => (
                <HeaderIconButton
                    type="button"
                    variant="destructive-ghost"
                    size="icon-sm"
                    label={t('connectedApps.revoke', {
                        name: row.original.name,
                    })}
                    data-test={`connected-app-revoke-${row.original.id}`}
                    onClick={() => setPendingRevokeId(row.original.id)}
                >
                    <Trash2 className="size-3.5" />
                </HeaderIconButton>
            ),
        },
    ];

    const appsTable = (
        <DataTable
            columns={columns}
            columnPinning={{ left: ['client'], right: ['actions'] }}
            data={connectedApps}
            pagination={connectedAppsPage}
            getRowId={(row) => String(row.id)}
            emptyState={
                <span className="text-muted-foreground">
                    {t('connectedApps.empty')}
                </span>
            }
        />
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('connectedApps.head')} />
            <SettingsLayout wide>
                <PageLayout description={t('connectedApps.description')}>
                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('connectedApps.head')}
                            description={t('connectedApps.description')}
                        />
                        {canManageClients && clients && blockedHosts ? (
                            <Tabs
                                value={activeTab}
                                activationMode="manual"
                                className="overflow-x-auto"
                            >
                                <TabsList
                                    aria-label={t('connectedApps.tabsLabel')}
                                    data-test="connected-apps-tabs"
                                >
                                    <TabsTrigger value="apps" asChild>
                                        <Link
                                            href={appsTabHref}
                                            preserveScroll
                                            data-test="connected-apps-tab-apps"
                                            onKeyDown={activateLinkedTabOnSpace}
                                        >
                                            {t('connectedApps.tabApps')}
                                        </Link>
                                    </TabsTrigger>
                                    <TabsTrigger value="clients" asChild>
                                        <Link
                                            href={clientsTabHref}
                                            preserveScroll
                                            data-test="connected-apps-tab-clients"
                                            onKeyDown={activateLinkedTabOnSpace}
                                        >
                                            {t('connectedApps.tabClients')}
                                        </Link>
                                    </TabsTrigger>
                                </TabsList>
                                <TabsContent value="apps" className="mt-6">
                                    {appsTable}
                                </TabsContent>
                                <TabsContent value="clients" className="mt-6">
                                    <McpOAuthClientsPanel
                                        clients={clients}
                                        blockedHosts={blockedHosts}
                                        isMcpOAuthEnabled={isMcpOAuthEnabled}
                                        hasPassportKeys={hasPassportKeys}
                                    />
                                </TabsContent>
                            </Tabs>
                        ) : (
                            appsTable
                        )}
                    </div>
                </PageLayout>
            </SettingsLayout>

            <ConfirmDestructiveDialog
                open={pendingRevokeId !== null}
                onOpenChange={(open) => {
                    if (!open && isRevoking) {
                        return;
                    }

                    if (!open) {
                        setPendingRevokeId(null);
                    }
                }}
                title={t('connectedApps.confirm.title', {
                    name:
                        connectedApps.find(
                            (connectedApp) =>
                                connectedApp.id === pendingRevokeId,
                        )?.name ?? '',
                })}
                description={t('connectedApps.confirm.description')}
                confirmLabel={t('connectedApps.confirm.confirm')}
                confirming={isRevoking}
                onConfirm={() => {
                    if (pendingRevokeId === null) {
                        return;
                    }

                    setIsRevoking(true);
                    router.delete(
                        connectedAppsRoutes.destroy.url(pendingRevokeId),
                        {
                            onFinish: () => setIsRevoking(false),
                            onSuccess: () => setPendingRevokeId(null),
                            onError: () => setPendingRevokeId(null),
                        },
                    );
                }}
            />
        </AppLayout>
    );
}
