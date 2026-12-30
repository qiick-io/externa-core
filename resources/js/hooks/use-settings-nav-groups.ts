import { useTranslation } from 'react-i18next';
import { useSettingsNavLinks } from '@/hooks/use-settings-nav-links';
import navigation from '@/layouts/settings/settings-navigation.json';

export type SettingsNavGroupEntry = {
    title: string;
    items: { title: string; href: string }[];
};

/**
 * Settings sections the signed-in user can open, in the fleet manifest order, for the
 * command palette. Built from the same links as the settings sidebar.
 */
export function useSettingsNavGroups(): SettingsNavGroupEntry[] {
    const { t, i18n } = useTranslation();
    const links = useSettingsNavLinks();
    const isEnglish = i18n.language?.split('-')[0] === 'en';

    const labelFor = (key: string, label: string): string =>
        isEnglish
            ? label
            : t(`settingsNavigation.${key}`, { defaultValue: label });

    const groups: SettingsNavGroupEntry[] = [];

    for (const group of navigation.groups) {
        const items = group.items.flatMap((entry) => {
            const link = links[entry.id as keyof typeof links];

            if (!link?.href) {
                return [];
            }

            return [
                {
                    title: labelFor(`items.${entry.id}`, entry.label),
                    href: link.href,
                },
            ];
        });

        if (items.length === 0) {
            continue;
        }

        groups.push({
            title: labelFor(`groups.${group.id}`, group.label),
            items,
        });
    }

    const footerLink = links['report-a-bug'];

    if (footerLink?.href) {
        groups.push({
            title: labelFor(
                `items.${navigation.footer.id}`,
                navigation.footer.label,
            ),
            items: [
                {
                    title: labelFor(
                        `items.${navigation.footer.id}`,
                        navigation.footer.label,
                    ),
                    href: footerLink.href,
                },
            ],
        });
    }

    return groups;
}
