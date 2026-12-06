import { XIcon } from "lucide-react";
import * as React from "react";
import { useTranslation } from "react-i18next";
import { Drawer as DrawerPrimitive } from "vaul";

import { cn } from "@/lib/utils";

function Drawer({
    ...props
}: React.ComponentProps<typeof DrawerPrimitive.Root>) {
    return <DrawerPrimitive.Root data-slot="drawer" {...props} />;
}

function DrawerNested({
    ...props
}: React.ComponentProps<typeof DrawerPrimitive.NestedRoot>) {
    return <DrawerPrimitive.NestedRoot data-slot="drawer-nested" {...props} />;
}

function DrawerTrigger({
    ...props
}: React.ComponentProps<typeof DrawerPrimitive.Trigger>) {
    return <DrawerPrimitive.Trigger data-slot="drawer-trigger" {...props} />;
}

function DrawerPortal({
    ...props
}: React.ComponentProps<typeof DrawerPrimitive.Portal>) {
    return <DrawerPrimitive.Portal data-slot="drawer-portal" {...props} />;
}

function DrawerClose({
    ...props
}: React.ComponentProps<typeof DrawerPrimitive.Close>) {
    return <DrawerPrimitive.Close data-slot="drawer-close" {...props} />;
}

function DrawerOverlay({
    className,
    ...props
}: React.ComponentProps<typeof DrawerPrimitive.Overlay>) {
    return (
        <DrawerPrimitive.Overlay
            data-slot="drawer-overlay"
            className={cn(
                "data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 fixed inset-0 z-50 bg-black/80",
                className,
            )}
            {...props}
        />
    );
}

function DrawerContent({
    className,
    children,
    showOverlay = true,
    showCloseButton = false,
    onOpenAutoFocus,
    onCloseAutoFocus,
    ...props
}: React.ComponentProps<typeof DrawerPrimitive.Content> & {
    showOverlay?: boolean;
    /** Sticky header close control; turn off when the footer Cancel is enough. */
    showCloseButton?: boolean;
}) {
    const { t } = useTranslation();

    // Drawers opened from a plain button (controlled `open`, no DrawerTrigger) have no trigger
    // for Radix to refocus on close, so remember what had focus and return it (WCAG 2.4.3).
    // ponytail: a Safari pointer click does not focus the button, so nothing is remembered and
    // focus still ends on <body> there; upgrade with an `opener` prop if an app needs it.
    const returnFocusRef = React.useRef<HTMLElement | null>(null);

    const inner = (
        <DrawerPrimitive.Content
            data-slot="drawer-content"
            className={cn(
                "bg-background fixed z-50 flex h-full max-h-dvh min-h-0 flex-col overflow-hidden border shadow-lg",
                "data-[vaul-drawer-direction=right]:inset-y-0 data-[vaul-drawer-direction=right]:right-0 data-[vaul-drawer-direction=right]:w-full data-[vaul-drawer-direction=right]:max-w-md data-[vaul-drawer-direction=right]:rounded-l-xl data-[vaul-drawer-direction=right]:border-l",
                className,
            )}
            onOpenAutoFocus={(event) => {
                // <body> (Safari does not focus clicked buttons) is no opener: Radix's own
                // DrawerTrigger return stays in charge then.
                const opener = document.activeElement;
                returnFocusRef.current =
                    opener instanceof HTMLElement && opener !== document.body
                        ? opener
                        : null;
                onOpenAutoFocus?.(event);

                if (event.defaultPrevented) {
                    return;
                }

                // Prefer first field/control; fall back to the drawer root so
                // focus is never left on the trigger (jsdom / reduced-motion).
                const container = event.currentTarget;

                if (!(container instanceof HTMLElement)) {
                    return;
                }

                const focusTarget =
                    container.querySelector<HTMLElement>(
                        'input:not([disabled]), textarea:not([disabled]), select:not([disabled]), button:not([disabled]), [href], [tabindex]:not([tabindex="-1"])',
                    ) ?? container;

                event.preventDefault();
                focusTarget.focus();
            }}
            onCloseAutoFocus={(event) => {
                onCloseAutoFocus?.(event);
                const returnFocusTo = returnFocusRef.current;
                returnFocusRef.current = null;

                if (event.defaultPrevented || !returnFocusTo?.isConnected) {
                    return;
                }

                // Radix refocuses its own DrawerTrigger after this handler; only a drawer without
                // one leaves focus on <body>, so step in only then.
                queueMicrotask(() => {
                    if (
                        document.activeElement === null ||
                        document.activeElement === document.body
                    ) {
                        returnFocusTo.focus();
                    }
                });
            }}
            {...props}
        >
            {children}
            {showCloseButton ? (
                <DrawerPrimitive.Close className="ring-offset-background focus:ring-ring data-[state=open]:bg-accent data-[state=open]:text-muted-foreground absolute top-3 right-3 inline-flex size-control-sm items-center justify-center rounded-xs opacity-70 transition-opacity hover:opacity-100 focus:ring-2 focus:ring-offset-2 focus:outline-hidden disabled:pointer-events-none [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4">
                    <XIcon aria-hidden="true" />
                    <span className="sr-only">{t("a11y.close")}</span>
                </DrawerPrimitive.Close>
            ) : null}
        </DrawerPrimitive.Content>
    );

    if (!showOverlay) {
        return inner;
    }

    return (
        <DrawerPortal data-slot="drawer-portal">
            <DrawerOverlay />
            {inner}
        </DrawerPortal>
    );
}

function DrawerHeader({ className, ...props }: React.ComponentProps<"div">) {
    return (
        <div
            data-slot="drawer-header"
            className={cn(
                "bg-background flex shrink-0 flex-col gap-2 border-b px-6 pt-6 pb-5",
                className,
            )}
            {...props}
        />
    );
}

const DrawerBody = React.forwardRef<
    HTMLDivElement,
    React.ComponentProps<"div">
>(function DrawerBody({ className, ...props }, ref) {
    return (
        <div
            ref={ref}
            data-slot="drawer-body"
            className={cn(
                "flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain px-6 pt-6 pb-6",
                className,
            )}
            {...props}
        />
    );
});

function DrawerFooter({ className, ...props }: React.ComponentProps<"div">) {
    return (
        <div
            data-slot="drawer-footer"
            className={cn(
                "bg-background mt-auto flex shrink-0 flex-col gap-2 border-t px-6 py-4",
                className,
            )}
            {...props}
        />
    );
}

function DrawerTitle({
    className,
    ...props
}: React.ComponentProps<typeof DrawerPrimitive.Title>) {
    return (
        <DrawerPrimitive.Title
            data-slot="drawer-title"
            className={cn(
                "text-lg leading-snug font-semibold tracking-tight",
                className,
            )}
            {...props}
        />
    );
}

function DrawerDescription({
    className,
    ...props
}: React.ComponentProps<typeof DrawerPrimitive.Description>) {
    return (
        <DrawerPrimitive.Description
            data-slot="drawer-description"
            className={cn("text-muted-foreground mt-1.5 text-sm", className)}
            {...props}
        />
    );
}

export {
    Drawer,
    DrawerBody,
    DrawerClose,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerNested,
    DrawerOverlay,
    DrawerPortal,
    DrawerTitle,
    DrawerTrigger,
};
