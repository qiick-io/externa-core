import { Link } from '@inertiajs/react';
import { BookOpen, FolderGit2, PanelRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import AppLogo from '@/components/app-logo';
import { NavFooter } from '@/components/nav-footer';
import { NotificationsBell } from '@/components/notifications/notifications-bell';
import { ProductNavUser } from '@/components/product-nav-user';
import { SidebarUnreadBadge } from '@/components/sidebar-unread-badge';
import { Kbd } from '@/components/ui/kbd';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuAction,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useChatUnread } from '@/hooks/use-chat-unread';
import { useCurrentUrl } from '@/hooks/use-current-url';
import {
    PINNED_SIDEBAR_MODULE_IDS,
    useNavModules,
} from '@/hooks/use-nav-modules';
import type { ModuleDef } from '@/hooks/use-nav-modules';
import { toggleAiAssistant } from '@/lib/ai-open';
import { dashboard } from '@/routes';
import { index as aiIndex } from '@/routes/ai';
import type { NavItem } from '@/types';

/** Keyboard shortcut hint for the AI assistant panel (handled in the panel). */
const AI_PANEL_SHORTCUT =
    typeof navigator !== 'undefined' &&
    /Mac|iPhone|iPad|iPod/.test(navigator.userAgent)
        ? '⌘J'
        : 'Ctrl+J';

/**
 * Primary application sidebar with navigation and user menu.
 */
export function AppSidebar() {
    const { t } = useTranslation();
    const { isCurrentUrl } = useCurrentUrl();
    const chatUnread = useChatUnread();
    const visibleModules = useNavModules();

    const pinnedIds = new Set<string>(PINNED_SIDEBAR_MODULE_IDS);
    const pinnedModules = visibleModules.filter((item) =>
        pinnedIds.has(item.id),
    );
    const platformModules = visibleModules.filter(
        (item) => !pinnedIds.has(item.id),
    );

    const footerNavItems: NavItem[] = [
        {
            title: t('nav.repository'),
            href: 'https://github.com/qiick-io/externa-core',
            icon: FolderGit2,
        },
        {
            title: t('nav.documentation'),
            href: 'https://docs.qiick.io/externa',
            icon: BookOpen,
        },
    ];

    const isOnAiPage = isCurrentUrl(aiIndex.url(), undefined, true);

    const renderModuleItem = (item: ModuleDef) => (
        <SidebarMenuItem key={item.id}>
            <SidebarMenuButton
                asChild
                isActive={isCurrentUrl(
                    item.id === 'settings' ? '/settings' : item.href,
                    undefined,
                    item.id === 'ai' ||
                        item.id === 'settings' ||
                        item.id === 'dashboard',
                )}
                tooltip={{ children: t(item.titleKey) }}
                className={item.accent ? 'sidebar-ai-nav' : undefined}
            >
                <Link href={item.href} prefetch>
                    <item.icon />
                    <span>{t(item.titleKey)}</span>
                    {item.id === 'ai' && !isOnAiPage ? (
                        <Kbd className="ml-auto transition-opacity group-focus-within/menu-item:opacity-0 group-hover/menu-item:opacity-0 group-data-[collapsible=icon]:hidden">
                            {AI_PANEL_SHORTCUT}
                        </Kbd>
                    ) : null}
                </Link>
            </SidebarMenuButton>
            {item.id === 'ai' && !isOnAiPage ? (
                <Tooltip>
                    <TooltipTrigger asChild>
                        <SidebarMenuAction
                            showOnHover
                            onClick={toggleAiAssistant}
                            aria-label={t('ai.openPanel')}
                            data-test="sidebar-ai-panel"
                        >
                            <PanelRight />
                        </SidebarMenuAction>
                    </TooltipTrigger>
                    <TooltipContent side="right">
                        {t('ai.openPanel')} ({AI_PANEL_SHORTCUT})
                    </TooltipContent>
                </Tooltip>
            ) : null}
            {item.id === 'chat' ? (
                <SidebarUnreadBadge
                    count={chatUnread.unread_count}
                    data-test="chat-nav-unread"
                />
            ) : null}
        </SidebarMenuItem>
    );

    return (
        <Sidebar collapsible="icon" variant="inset">
            <nav
                aria-label={t('a11y.mainNav')}
                className="flex h-full w-full flex-col"
            >
                <SidebarHeader>
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SidebarMenuButton size="lg" asChild>
                                <Link href={dashboard()} prefetch>
                                    <AppLogo />
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarHeader>

                <SidebarContent>
                    {pinnedModules.length > 0 ? (
                        <SidebarGroup className="px-2 py-0">
                            <SidebarMenu>
                                {pinnedModules.map(renderModuleItem)}
                            </SidebarMenu>
                        </SidebarGroup>
                    ) : null}

                    {platformModules.length > 0 ? (
                        <SidebarGroup className="px-2 py-0">
                            <SidebarGroupLabel>
                                {t('nav.platform')}
                            </SidebarGroupLabel>
                            <SidebarMenu>
                                {platformModules.map(renderModuleItem)}
                            </SidebarMenu>
                        </SidebarGroup>
                    ) : null}
                </SidebarContent>

                <SidebarFooter>
                    <NavFooter items={footerNavItems} className="mt-auto" />
                    <NotificationsBell />
                    <ProductNavUser />
                </SidebarFooter>
            </nav>
        </Sidebar>
    );
}
