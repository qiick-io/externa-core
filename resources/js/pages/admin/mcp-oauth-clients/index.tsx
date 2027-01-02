import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { PageLayout } from '@/components/layout/page-layout';
import { McpOAuthClientsPanel } from '@/components/settings/mcp-oauth-clients-panel';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import type { LaravelPaginated } from '@/lib/pagination';
import connectedApps from '@/routes/connected-apps';
import mcpOauthClients from '@/routes/mcp-oauth-clients';
import { edit as editProfile } from '@/routes/profile';
import type { BreadcrumbItem } from '@/types';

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

type Props = {
    clients: LaravelPaginated<OAuthClientRow>;
    blockedHosts: LaravelPaginated<BlockedHostRow>;
    isMcpOAuthEnabled: boolean;
    hasPassportKeys: boolean;
};

/**
 * Legacy settings URL for MCP OAuth client admin. Prefer Account → Connected apps → Clients.
 */
export default function McpOAuthClientsIndex(props: Props) {
    const { t } = useTranslation();
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settings.layout.title'), href: editProfile() },
        {
            title: t('settings.layout.connectedApps'),
            href: `${connectedApps.index.url()}?tab=clients`,
        },
        {
            title: t('mcpOauthClients.title'),
            href: mcpOauthClients.index.url(),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('mcpOauthClients.title')} />
            <SettingsLayout wide>
                <PageLayout description={t('mcpOauthClients.description')}>
                    <McpOAuthClientsPanel {...props} />
                </PageLayout>
            </SettingsLayout>
        </AppLayout>
    );
}
