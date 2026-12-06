import { Link } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import {
    SettingsNavigation,
    settingsNavigationIcons,
} from '@/components/settings-navigation';
import { Separator } from '@/components/ui/separator';
import { useScrollRegion } from '@/hooks/use-scroll-region';
import { useSettingsNavLinks } from '@/hooks/use-settings-nav-links';
import { cn } from '@/lib/utils';
import navigation from './settings-navigation.json';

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
    // Registry drift requires this layout to import the shared Lucide map.
    const links = useSettingsNavLinks(settingsNavigationIcons);
    const mobileScrollRef = useScrollRegion<HTMLDivElement>();
    const desktopScrollRef = useScrollRegion<HTMLDivElement>();
    const navigationScrollRef = useScrollRegion<HTMLElement>();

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
