import { router, usePage } from '@inertiajs/react';
import {
    Database,
    File,
    Folder,
    MoonStar,
    PanelRight,
    ShieldCheck,
    Sun,
    User,
    UsersRound,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    CommandPalette,
    CommandPaletteTrigger,
} from '@/components/command-palette';
import type { CommandPaletteGroup } from '@/components/command-palette';
import { PermissionEnum } from '@/enums/permission-enum';
import { useAppearance } from '@/hooks/use-appearance';
import { useCan } from '@/hooks/use-can';
import { useNavModules } from '@/hooks/use-nav-modules';
import { useSettingsNavGroups } from '@/hooks/use-settings-nav-groups';
import { toggleAiAssistant } from '@/lib/ai-open';
import {
    clearCommandPaletteRecents,
    commandPaletteRecentStorageKey,
} from '@/lib/command-palette-recents';
import { navigationCommandPaletteItems } from '@/lib/command-palette-search';
import { toUrl } from '@/lib/utils';
import { search as searchRoute } from '@/routes';

/** Server result groups (`GlobalSearchService`) and how the palette shows them. */
const SEARCH_GROUP_ICONS: Record<string, LucideIcon> = {
    users: User,
    groups: UsersRound,
    collections: Database,
    files: Folder,
    roles: ShieldCheck,
};

type SearchAnswer = {
    groups: {
        type: string;
        items: {
            id: string;
            label: string;
            description: string | null;
            url: string;
        }[];
    }[];
};

/**
 * Authenticated Cmd/Ctrl+K palette: pages from the same menus the sidebar and settings
 * nav render, a few actions, and records from `GET /search` (scoped by access).
 */
export function ProductCommandPalette() {
    const { t } = useTranslation();
    const { can } = useCan();
    const { auth } = usePage().props;
    const [isOpen, setIsOpen] = useState(false);
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const navModules = useNavModules();
    const settingsNavGroups = useSettingsNavGroups();

    const publicUserId =
        typeof auth.user?.public_id === 'string' && auth.user.public_id !== ''
            ? auth.user.public_id
            : String(auth.user?.id ?? 'guest');

    const recentStorageKey = commandPaletteRecentStorageKey(publicUserId);

    useEffect(() => {
        clearCommandPaletteRecents(recentStorageKey);
    }, [recentStorageKey]);

    const groups = useMemo((): CommandPaletteGroup[] => {
        const isDark = resolvedAppearance === 'dark';

        return [
            {
                id: 'pages',
                heading: t('commandPalette.pages'),
                items: navigationCommandPaletteItems(
                    navModules.map((module) => ({
                        title: t(module.titleKey),
                        href: toUrl(module.href),
                        icon: module.icon,
                        items:
                            module.id === 'settings'
                                ? settingsNavGroups.map((group) => ({
                                      title: group.title,
                                      items: group.items.map((item) => ({
                                          title: item.title,
                                          href: item.href,
                                      })),
                                  }))
                                : undefined,
                    })),
                ),
            },
            {
                id: 'actions',
                heading: t('commandPalette.groups.actions'),
                items: [
                    ...(can(PermissionEnum.CanUseAi)
                        ? [
                              {
                                  id: 'action:assistant-panel',
                                  label: t(
                                      'commandPalette.actions.assistantPanel',
                                  ),
                                  icon: PanelRight,
                                  onSelect: toggleAiAssistant,
                              },
                          ]
                        : []),
                    {
                        id: 'action:appearance',
                        label: isDark
                            ? t('commandPalette.actions.lightMode')
                            : t('commandPalette.actions.darkMode'),
                        icon: isDark ? Sun : MoonStar,
                        onSelect: () =>
                            updateAppearance(isDark ? 'light' : 'dark'),
                    },
                ],
            },
        ];
    }, [
        t,
        can,
        navModules,
        settingsNavGroups,
        resolvedAppearance,
        updateAppearance,
    ]);

    const search = useCallback(
        async (
            query: string,
            signal: AbortSignal,
        ): Promise<CommandPaletteGroup[]> => {
            const response = await fetch(
                searchRoute.url({ query: { query } }),
                {
                    signal,
                    headers: { Accept: 'application/json' },
                },
            );

            if (!response.ok) {
                throw new Error(`Search failed: ${response.status}`);
            }

            const answer = (await response.json()) as SearchAnswer;

            return answer.groups.map((group) => ({
                id: group.type,
                heading: t(`commandPalette.groups.${group.type}`, {
                    defaultValue: group.type,
                }),
                items: group.items.map((item) => ({
                    id: item.id,
                    label: item.label,
                    description: item.description ?? undefined,
                    icon: SEARCH_GROUP_ICONS[group.type] ?? File,
                    href: item.url,
                })),
            }));
        },
        [t],
    );

    return (
        <>
            <CommandPaletteTrigger onOpen={() => setIsOpen(true)} />
            <CommandPalette
                open={isOpen}
                onOpenChange={setIsOpen}
                groups={groups}
                search={search}
                recentStorageKey={recentStorageKey}
                onNavigate={(href) => {
                    router.visit(href);
                }}
            />
        </>
    );
}
