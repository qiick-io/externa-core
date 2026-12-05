import { router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    CommandPalette,
    CommandPaletteTrigger,
} from '@/components/command-palette';
import type { CommandPaletteGroup } from '@/components/command-palette';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { navigationCommandPaletteItems } from '@/lib/command-palette-search';
import type { CommandPaletteNavigationEntry } from '@/lib/command-palette-search';
import { dashboard } from '@/routes';
import activityLogs from '@/routes/activity-logs';
import { index as aiIndex } from '@/routes/ai';
import collections from '@/routes/collections';
import files from '@/routes/files';
import userGroups from '@/routes/groups';
import { edit as editProfile } from '@/routes/profile';
import users from '@/routes/users';

/**
 * Authenticated Cmd/Ctrl+K palette: pages from the same navigation the user
 * can open. Record search lands when the shared `/search` endpoint ships.
 */
export function ProductCommandPalette() {
    const { t } = useTranslation();
    const { can } = useCan();
    const [isOpen, setIsOpen] = useState(false);

    const navigationEntries = useMemo((): CommandPaletteNavigationEntry[] => {
        const entries: CommandPaletteNavigationEntry[] = [
            {
                title: t('nav.dashboard'),
                href: dashboard.url(),
            },
        ];

        if (can(PermissionEnum.CanUseAi)) {
            entries.push({
                title: t('nav.assistant'),
                href: aiIndex.url(),
                keywords: [t('nav.assistant'), 'AI'],
            });
        }

        if (can(PermissionEnum.CanShowFiles)) {
            entries.push({
                title: t('nav.files'),
                href: files.index.url(),
            });
        }

        if (can(PermissionEnum.CanShowCollections)) {
            entries.push({
                title: t('nav.collections'),
                href: collections.index.url(),
            });
        }

        if (can(PermissionEnum.CanShowUsers)) {
            entries.push({
                title: t('nav.users'),
                href: users.index.url(),
            });
        }

        if (can(PermissionEnum.CanShowGroups)) {
            entries.push({
                title: t('nav.groups'),
                href: userGroups.index.url(),
            });
        }

        if (can(PermissionEnum.CanShowActivityLogs)) {
            entries.push({
                title: t('nav.activityLog'),
                href: activityLogs.index.url(),
            });
        }

        entries.push({
            title: t('nav.settings'),
            href: editProfile.url(),
            keywords: ['profile', 'security', 'settings'],
        });

        return entries;
    }, [can, t]);

    const paletteGroups = useMemo((): CommandPaletteGroup[] => {
        return [
            {
                id: 'pages',
                heading: t('commandPalette.pages'),
                items: navigationCommandPaletteItems(navigationEntries),
            },
        ];
    }, [navigationEntries, t]);

    return (
        <>
            <CommandPaletteTrigger onOpen={() => setIsOpen(true)} />
            <CommandPalette
                open={isOpen}
                onOpenChange={setIsOpen}
                groups={paletteGroups}
                recentStorageKey="externa.palette.recent"
                onNavigate={(href) => {
                    router.visit(href);
                }}
            />
        </>
    );
}
