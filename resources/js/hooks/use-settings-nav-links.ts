import { usePage } from '@inertiajs/react';
import { Database, FileText, FolderOpen } from 'lucide-react';
import type { ComponentProps, ElementType } from 'react';
import type { SettingsNavigation } from '@/components/settings-navigation';
import { settingsNavigationIcons as defaultSettingsNavigationIcons } from '@/components/settings-navigation';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { edit as editAiModels } from '@/routes/ai-settings/models';
import { edit as editAiTools } from '@/routes/ai-settings/tools';
import apiKeys from '@/routes/api-keys';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editSidebar } from '@/routes/appearance/sidebar';
import connectedApps from '@/routes/connected-apps';
import jobs from '@/routes/jobs';
import { edit as editMail } from '@/routes/mail';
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

const DEFAULT_REPORT_BUG_URL =
    'https://github.com/qiick-io/externa-core/issues/new?template=bug_report.yml';

type SettingsNavigationIcons = typeof defaultSettingsNavigationIcons;

/**
 * Supplies routes and access checks for the entries in the fleet settings manifest.
 * Settings layout and the command palette both use this so a page hidden from the menu
 * is hidden from the palette too.
 */
export function useSettingsNavLinks(
    settingsNavigationIcons: SettingsNavigationIcons = defaultSettingsNavigationIcons,
): ComponentProps<typeof SettingsNavigation>['links'] {
    const { projectSettings } = usePage().props;
    const { can, auth } = useCan();
    const { isCurrentUrl } = useCurrentUrl();
    const canManageInstance = can(PermissionEnum.CanManageProjectSettings);

    const link = (href: string, icon: ElementType) => ({
        href,
        icon,
        isActive: isCurrentUrl(href),
    });

    return {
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
        }),
        ...(auth.isSuperAdmin && {
            'authentication-security': link(
                editProjectSecurity.url(),
                settingsNavigationIcons['authentication-security'],
            ),
        }),
        ...(canManageInstance && {
            mail: link(editMail.url(), settingsNavigationIcons.mail),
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
            content: link(editContent.url(), FileText),
            'files-media': link(editFiles.url(), FolderOpen),
            api: link(editApi.url(), Database),
            models: link(editAiModels.url(), settingsNavigationIcons.models),
            tools: link(editAiTools.url(), settingsNavigationIcons.tools),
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
}
