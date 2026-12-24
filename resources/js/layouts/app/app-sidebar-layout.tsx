import { AiAssistantPanel } from '@/components/ai/assistant-panel';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { DeployHeaderButton } from '@/components/deploy/deploy-header-button';
import { ShortcutsProvider } from '@/components/keyboard-shortcuts';
import { ProductCommandPalette } from '@/components/product-command-palette';
import { NotificationSoundTracker } from '@/components/realtime/notification-sound-tracker';
import { OnlinePresenceTracker } from '@/components/realtime/online-presence-tracker';
import { SkipToContent } from '@/components/skip-to-content';
import type { AppLayoutProps } from '@/types';

/**
 * Authenticated app layout with collapsible sidebar, header bar, and AI FAB.
 * Wraps the shell in ShortcutsProvider so Cmd/Ctrl+K and ? work everywhere.
 */
export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
    headerActions,
    hasOwnHeading = false,
}: AppLayoutProps) {
    const title = breadcrumbs.at(-1)?.title;

    return (
        <ShortcutsProvider>
            <AppShell variant="sidebar">
                <OnlinePresenceTracker />
                <NotificationSoundTracker />
                <SkipToContent />
                <AppSidebar />
                <AppContent
                    variant="sidebar"
                    id="main-content"
                    className="overflow-hidden"
                    tabIndex={-1}
                >
                    <AppSidebarHeader
                        breadcrumbs={breadcrumbs}
                        leading={<ProductCommandPalette />}
                        actions={
                            <>
                                <DeployHeaderButton />
                                {headerActions}
                            </>
                        }
                    />
                    {/* The breadcrumbs show the page title; screen readers also need it as a heading. */}
                    {title && !hasOwnHeading ? (
                        <h1 className="sr-only">{title}</h1>
                    ) : null}
                    <div className="flex min-h-0 flex-1 flex-col overflow-hidden">
                        {children}
                    </div>
                </AppContent>
                <AiAssistantPanel />
            </AppShell>
        </ShortcutsProvider>
    );
}
