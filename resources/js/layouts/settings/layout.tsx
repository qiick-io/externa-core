import { Link, usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import {
    SettingsNavigation,
    settingsNavigationIcons,
} from '@/components/settings-navigation';
import { Separator } from '@/components/ui/separator';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useScrollRegion } from '@/hooks/use-scroll-region';
import { cn } from '@/lib/utils';
import { edit as editAiModels } from '@/routes/ai-settings/models';
import { edit as editAiTools } from '@/routes/ai-settings/tools';
import apiKeys from '@/routes/api-keys';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editSidebar } from '@/routes/appearance/sidebar';
import connectedApps from '@/routes/connected-apps';
import jobs from '@/routes/jobs';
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
import sessions from '@/routes/sessions';
import system from '@/routes/system';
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
    const { projectSettings } = usePage().props;
    const mobileScrollRef = useScrollRegion<HTMLDivElement>();
    const desktopScrollRef = useScrollRegion<HTMLDivElement>();
    const navigationScrollRef = useScrollRegion<HTMLElement>();
    const canManageInstance = can(PermissionEnum.CanManageProjectSettings);

    const link = (
        href: string,
        icon: typeof settingsNavigationIcons.profile,
    ) => ({
        href,
        icon,
        isActive: isCurrentUrl(href),
    });

    const links = {
        profile: link(editProfile.url(), settingsNavigationIcons.profile),
        security: link(editSecurity.url(), settingsNavigationIcons.security),
        sessions: link(sessions.index.url(), settingsNavigationIcons.sessions),
        'connected-apps': link(
            connectedApps.index.url(),
            settingsNavigationIcons['connected-apps'],
        ),
        'api-keys': can(PermissionEnum.CanShowApiKeys)
            ? link(apiKeys.index.url(), settingsNavigationIcons['api-keys'])
            : undefined,
        ...(canManageInstance && {
            general: link(editProject.url(), settingsNavigationIcons.general),
            localization: link(
                editLocalization.url(),
                settingsNavigationIcons.localization,
            ),
            'authentication-security': link(
                editProjectSecurity.url(),
                settingsNavigationIcons['authentication-security'],
            ),
            appearance: link(
                editAppearance.url(),
                settingsNavigationIcons.appearance,
            ),
            sidebar: link(editSidebar.url(), settingsNavigationIcons.sidebar),
            performance: link(
                editPerformance.url(),
                settingsNavigationIcons.performance,
            ),
            integrations: link(
                editIntegrations.url(),
                settingsNavigationIcons.integrations,
            ),
            content: link(editContent.url(), settingsNavigationIcons.content),
            'files-media': link(
                editFiles.url(),
                settingsNavigationIcons['files-media'],
            ),
            api: link(editApi.url(), settingsNavigationIcons.api),
            'ai-models': link(
                editAiModels.url(),
                settingsNavigationIcons['ai-models'],
            ),
            'ai-tools': link(
                editAiTools.url(),
                settingsNavigationIcons['ai-tools'],
            ),
            system: link(system.index.url(), settingsNavigationIcons.system),
        }),
        roles: can(PermissionEnum.CanShowRoles)
            ? link(roles.index.url(), settingsNavigationIcons.roles)
            : undefined,
        permissions: can(PermissionEnum.CanShowPermissions)
            ? link(permissions.index.url(), settingsNavigationIcons.permissions)
            : undefined,
        jobs: can(PermissionEnum.CanShowJobs)
            ? link(jobs.index.url(), settingsNavigationIcons.jobs)
            : undefined,
        'report-a-bug': {
            href:
                projectSettings?.reportBugUrl?.trim() || DEFAULT_REPORT_BUG_URL,
            icon: settingsNavigationIcons['report-a-bug'],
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
