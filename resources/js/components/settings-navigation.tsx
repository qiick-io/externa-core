import {
    AppWindow,
    Bot,
    Bug,
    Database,
    FileText,
    FolderOpen,
    Gauge,
    Globe,
    History,
    Info,
    KeyRound,
    ListTodo,
    LockKeyhole,
    Palette,
    PanelLeft,
    Plug,
    Server,
    Shield,
    ShieldCheck,
    User,
    Users,
    Wrench,
} from 'lucide-react';
import type { ElementType, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';

type SettingsNavigationEntry = {
    id: string;
    label: string;
    icon?: string;
};
type SettingsNavigationGroup = SettingsNavigationEntry & {
    items: readonly SettingsNavigationEntry[];
};
type SettingsNavigationData = {
    groups: readonly SettingsNavigationGroup[];
    footer: SettingsNavigationEntry;
};
type SettingsNavigationLink = {
    href: string;
    icon: ElementType;
    isActive?: boolean;
};
type SettingsNavigationProps = {
    navigation: SettingsNavigationData;
    /** Omit entries the signed-in user cannot visit. */
    links: Partial<Record<string, SettingsNavigationLink>> & {
        'report-a-bug': SettingsNavigationLink;
    };
    linkComponent?: ElementType<{
        href: string;
        'aria-current'?: 'page';
        target?: '_blank';
        rel?: 'noopener noreferrer';
        children: ReactNode;
    }>;
};

/**
 * Canonical Lucide icons for the one fleet settings map.
 * Pass these through the `links` prop so every product shows the same glyphs.
 */
export const settingsNavigationIcons = {
    profile: User,
    security: Shield,
    sessions: History,
    'connected-apps': AppWindow,
    'api-keys': KeyRound,
    general: Info,
    localization: Globe,
    'authentication-security': LockKeyhole,
    appearance: Palette,
    sidebar: PanelLeft,
    performance: Gauge,
    integrations: Plug,
    roles: Users,
    permissions: ShieldCheck,
    jobs: ListTodo,
    system: Server,
    'ai-models': Bot,
    'ai-tools': Wrench,
    content: FileText,
    'files-media': FolderOpen,
    api: Database,
    'report-a-bug': Bug,
} as const;

/** Render the settings menu in the checked manifest's order, with the bug link last. */
export function SettingsNavigation({
    navigation,
    links,
    linkComponent: Link = 'a',
}: SettingsNavigationProps) {
    const { t, i18n } = useTranslation();
    const isEnglish = i18n.language?.split('-')[0] === 'en';

    const labelFor = (key: string, label: string) =>
        isEnglish
            ? label
            : t(`settingsNavigation.${key}`, { defaultValue: label });

    function renderItem(entry: SettingsNavigationEntry) {
        const link = links[entry.id];

        if (!link) {
            return null;
        }

        const Icon = link.icon;
        const isReportLink = entry.id === navigation.footer.id;
        const ItemLink = isReportLink ? 'a' : Link;

        return (
            <SidebarMenuItem key={entry.id}>
                <SidebarMenuButton asChild size="sm" isActive={link.isActive}>
                    <ItemLink
                        href={link.href}
                        aria-current={link.isActive ? 'page' : undefined}
                        target={isReportLink ? '_blank' : undefined}
                        rel={isReportLink ? 'noopener noreferrer' : undefined}
                    >
                        <Icon aria-hidden="true" />
                        <span>
                            {labelFor(`items.${entry.id}`, entry.label)}
                        </span>
                    </ItemLink>
                </SidebarMenuButton>
            </SidebarMenuItem>
        );
    }

    return (
        <nav
            className="flex flex-col gap-2"
            aria-label={t('settingsNavigation.title', {
                defaultValue: 'Settings',
            })}
        >
            {navigation.groups.map((group) => {
                const items = group.items.map(renderItem).filter(Boolean);

                if (items.length === 0) {
                    return null;
                }

                return (
                    <SidebarGroup key={group.id} className="p-0">
                        <SidebarGroupLabel>
                            {labelFor(`groups.${group.id}`, group.label)}
                        </SidebarGroupLabel>
                        <SidebarMenu>{items}</SidebarMenu>
                    </SidebarGroup>
                );
            })}
            <SidebarGroup className="p-0">
                <SidebarMenu>{renderItem(navigation.footer)}</SidebarMenu>
            </SidebarGroup>
        </nav>
    );
}
