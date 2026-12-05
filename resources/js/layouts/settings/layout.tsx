import { Link, usePage } from '@inertiajs/react';
import {
    Bot,
    Bug,
    Cable,
    ClipboardCheck,
    Database,
    Gauge,
    Globe,
    KeyRound,
    ListTodo,
    LockKeyhole,
    Palette,
    PanelLeft,
    Settings,
    Shield,
    User,
    Users,
    Workflow,
    FileText,
    FolderOpen,
    Plug,
} from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { SettingsNavigation } from '@/components/settings-navigation';
import { Separator } from '@/components/ui/separator';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useScrollRegion } from '@/hooks/use-scroll-region';
import { cn } from '@/lib/utils';
import { edit as editAiTools } from '@/routes/ai-tools';
import apiKeys from '@/routes/api-keys';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editSidebar } from '@/routes/appearance/sidebar';
import connectedApps from '@/routes/connected-apps';
import jobs from '@/routes/jobs';
import mcpOauthClients from '@/routes/mcp-oauth-clients';
import pendingToolCalls from '@/routes/pending-tool-calls';
import { edit as editPerformance } from '@/routes/performance';
import permissions from '@/routes/permissions';
import { edit as editProfile } from '@/routes/profile';
import { edit as editProject } from '@/routes/project';
import { edit as editApi } from '@/routes/project/api';
import { edit as editContent } from '@/routes/project/content';
import { edit as editFiles } from '@/routes/project/files';
import { edit as editIntegrations } from '@/routes/project/integrations';
import { edit as editLocalization } from '@/routes/project/localization';
import { edit as editProjectSecurity } from '@/routes/project/security';
import roles from '@/routes/roles';
import { edit as editSecurity } from '@/routes/security';
import navigation from './settings-navigation.json';

const DEFAULT_REPORT_BUG_URL =
    'https://github.com/qiick-io/externa-core/issues/new?template=bug_report.yml';

type SettingsLayoutProps = PropsWithChildren<{
    /** Wider pane for settings with tables and permission matrices. */
    wide?: boolean;
}>;

/** Render the fleet settings menu with Externa's existing route visibility. */
export default function SettingsLayout({
    children,
    wide = false,
}: SettingsLayoutProps) {
    const { t } = useTranslation();
    const { can } = useCan();
    const { isCurrentUrl } = useCurrentUrl();
    const { projectSettings, isMcpOAuthEnabled } = usePage().props;
    const mobileScrollRef = useScrollRegion<HTMLDivElement>();
    const desktopScrollRef = useScrollRegion<HTMLDivElement>();
    const navigationScrollRef = useScrollRegion<HTMLElement>();
    const canManageInstance = can(PermissionEnum.CanManageProjectSettings);

    const link = (href: string, icon: typeof User) => ({
        href,
        icon,
        isActive: isCurrentUrl(href),
    });

    const links = {
        profile: link(editProfile.url(), User),
        security: link(editSecurity.url(), Shield),
        ...(canManageInstance && {
            general: link(editProject.url(), Settings),
            localization: link(editLocalization.url(), Globe),
            'authentication-security': link(
                editProjectSecurity.url(),
                LockKeyhole,
            ),
            appearance: link(editAppearance.url(), Palette),
            sidebar: link(editSidebar.url(), PanelLeft),
            performance: link(editPerformance.url(), Gauge),
            integrations: link(editIntegrations.url(), Plug),
            content: link(editContent.url(), FileText),
            'files-media': link(editFiles.url(), FolderOpen),
            api: link(editApi.url(), Database),
            'write-tools': link(editAiTools.url(), Bot),
        }),
        roles: can(PermissionEnum.CanShowRoles)
            ? link(roles.index.url(), Users)
            : undefined,
        permissions: can(PermissionEnum.CanShowPermissions)
            ? link(permissions.index.url(), Shield)
            : undefined,
        jobs: can(PermissionEnum.CanShowJobs)
            ? link(jobs.index.url(), ListTodo)
            : undefined,
        'api-keys': can(PermissionEnum.CanShowApiKeys)
            ? link(apiKeys.index.url(), KeyRound)
            : undefined,
        // Existing grants stay revocable when OAuth is disabled.
        'connected-apps': link(connectedApps.index.url(), Cable),
        'mcp-oauth-clients':
            can(PermissionEnum.CanManageApiKeys) && isMcpOAuthEnabled
                ? link(mcpOauthClients.index.url(), Workflow)
                : undefined,
        'tool-approvals': can(PermissionEnum.CanUseAi)
            ? link(pendingToolCalls.index.url(), ClipboardCheck)
            : undefined,
        'report-a-bug': {
            href:
                projectSettings?.reportBugUrl?.trim() || DEFAULT_REPORT_BUG_URL,
            icon: Bug,
        },
    };

    return (
        <div
            ref={mobileScrollRef}
            className="flex min-h-0 flex-1 flex-col overflow-y-auto px-4 py-6 outline-none focus-visible:ring-2 focus-visible:ring-ring lg:overflow-hidden"
        >
            <Heading
                title={t('settings.layout.title')}
                description={t('settings.layout.description')}
            />

            <div className="flex flex-col lg:min-h-0 lg:flex-1 lg:flex-row lg:space-x-12">
                <aside
                    ref={navigationScrollRef}
                    className="w-full max-w-xl shrink-0 outline-none focus-visible:ring-2 focus-visible:ring-ring lg:w-48 lg:overflow-y-auto"
                >
                    <SettingsNavigation
                        navigation={navigation}
                        links={links}
                        linkComponent={Link}
                    />
                </aside>

                <Separator className="my-6 shrink-0 lg:hidden" />

                <div
                    ref={desktopScrollRef}
                    className={cn(
                        'min-w-0 outline-none focus-visible:ring-2 focus-visible:ring-ring lg:min-h-0 lg:flex-1 lg:overflow-y-auto',
                        wide ? 'md:max-w-4xl' : 'md:max-w-2xl',
                    )}
                >
                    <section
                        className={cn(
                            'space-y-12 pb-6',
                            wide ? 'max-w-4xl' : 'max-w-xl',
                        )}
                    >
                        {children}
                    </section>
                </div>
            </div>
        </div>
    );
}
