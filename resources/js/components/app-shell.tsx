import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { SidebarProvider } from '@/components/ui/sidebar';
import type { AppVariant } from '@/types';

type Props = {
    children: ReactNode;
    variant?: AppVariant;
};

/**
 * The sidebar state the user last chose in this tab. Pages wrap themselves in the
 * layout, so every visit remounts this shell, and the `sidebarOpen` prop of the new
 * page can be stale: a prefetched page or a history entry carries the cookie value
 * from when it was fetched. Only event handlers write it, so server rendering never
 * shares it between requests.
 */
let isLastChosenSidebarOpen: boolean | undefined;

/**
 * Root layout shell: sidebar provider or full-width column for header layout.
 * The shared `sidebarOpen` prop (the `sidebar_state` cookie) sets the state on a full
 * page load; after that the user's last choice wins across client-side visits.
 * @param {Props} props - Component props.
 * @param {ReactNode} props.children - App chrome and page tree.
 * @param {AppVariant} [props.variant='sidebar'] - Layout mode from shared page props.
 * @returns {JSX.Element}
 */
export function AppShell({ children, variant = 'sidebar' }: Props) {
    const isOpenOnServer = usePage().props.sidebarOpen;
    const [isOpen, setIsOpen] = useState(
        () => isLastChosenSidebarOpen ?? isOpenOnServer,
    );

    const handleOpenChange = (isNowOpen: boolean) => {
        isLastChosenSidebarOpen = isNowOpen;
        setIsOpen(isNowOpen);
    };

    if (variant === 'header') {
        return (
            <div className="flex min-h-screen w-full flex-col">{children}</div>
        );
    }

    return (
        <SidebarProvider
            open={isOpen}
            onOpenChange={handleOpenChange}
            className="h-svh overflow-hidden"
        >
            {children}
        </SidebarProvider>
    );
}
