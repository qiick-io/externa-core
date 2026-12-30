import { usePage } from '@inertiajs/react';
import {
    Database,
    Folder,
    LayoutGrid,
    MessageCircle,
    ScrollText,
    Settings,
    Sparkles,
    Users,
    UsersRound,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useMemo } from 'react';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { dashboard } from '@/routes';
import activityLogs from '@/routes/activity-logs';
import { index as aiIndex } from '@/routes/ai';
import { index as chatIndex } from '@/routes/chat';
import collections from '@/routes/collections';
import files from '@/routes/files';
import groups from '@/routes/groups';
import { edit as editProfile } from '@/routes/profile';
import users from '@/routes/users';
import type { NavItem, SidebarModuleSetting } from '@/types';

export type ModuleDef = {
    id: string;
    titleKey: string;
    href: NavItem['href'];
    icon: LucideIcon;
    permission?: PermissionEnum;
    accent?: boolean;
};

/** Always first in the nav, regardless of persisted module order: Assistant when offered. */
export const PINNED_SIDEBAR_MODULE_IDS = ['ai'] as const;

/**
 * The app's modules the current user sees, in the order the sidebar shows them: enabled in
 * Settings → Sidebar, allowed by their permission, Chat only when standalone chat is on, and
 * the pinned ones first. The sidebar and the command palette both read it, so the palette never
 * offers a page the nav hides.
 */
export function useNavModules(): ModuleDef[] {
    const { can } = useCan();
    const { projectSettings, isStandaloneChatEnabled } = usePage().props;

    const moduleDefs = useMemo<Record<string, ModuleDef>>(
        () => ({
            dashboard: {
                id: 'dashboard',
                titleKey: 'nav.dashboard',
                href: dashboard(),
                icon: LayoutGrid,
            },
            ai: {
                id: 'ai',
                titleKey: 'nav.assistant',
                href: aiIndex.url(),
                icon: Sparkles,
                permission: PermissionEnum.CanUseAi,
                accent: true,
            },
            files: {
                id: 'files',
                titleKey: 'nav.files',
                href: files.index.url(),
                icon: Folder,
                permission: PermissionEnum.CanShowFiles,
            },
            collections: {
                id: 'collections',
                titleKey: 'nav.collections',
                href: collections.index.url(),
                icon: Database,
                permission: PermissionEnum.CanShowCollections,
            },
            chat: {
                id: 'chat',
                titleKey: 'nav.chat',
                href: chatIndex.url(),
                icon: MessageCircle,
                permission: PermissionEnum.CanShowChat,
            },
            activity: {
                id: 'activity',
                titleKey: 'nav.activityLog',
                href: activityLogs.index.url(),
                icon: ScrollText,
                permission: PermissionEnum.CanShowActivityLogs,
            },
            users: {
                id: 'users',
                titleKey: 'nav.users',
                href: users.index.url(),
                icon: Users,
                permission: PermissionEnum.CanShowUsers,
            },
            groups: {
                id: 'groups',
                titleKey: 'nav.groups',
                href: groups.index.url(),
                icon: UsersRound,
                permission: PermissionEnum.CanShowGroups,
            },
            settings: {
                id: 'settings',
                titleKey: 'nav.settings',
                href: editProfile(),
                icon: Settings,
            },
        }),
        [],
    );

    const modules: SidebarModuleSetting[] =
        projectSettings?.sidebarModules ??
        Object.keys(moduleDefs).map((id) => ({
            id,
            enabled: true,
            locked: id === 'dashboard' || id === 'ai',
        }));

    const visibleModules = modules
        .filter((module) => module.enabled)
        .map((module) => moduleDefs[module.id])
        .filter((def): def is ModuleDef => !!def)
        .filter((def) => !def.permission || can(def.permission))
        .filter((def) => def.id !== 'chat' || Boolean(isStandaloneChatEnabled));

    const pinnedIds = new Set<string>(PINNED_SIDEBAR_MODULE_IDS);

    return [
        ...visibleModules.filter((item) => pinnedIds.has(item.id)),
        ...visibleModules.filter((item) => !pinnedIds.has(item.id)),
    ];
}
