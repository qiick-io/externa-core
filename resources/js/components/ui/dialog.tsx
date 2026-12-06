import { Dialog as DialogPrimitive } from "radix-ui";
import { XIcon } from "lucide-react";
import * as React from "react";
import { useTranslation } from "react-i18next";

import { cn } from "@/lib/utils";

function Dialog({
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Root>) {
    return <DialogPrimitive.Root data-slot="dialog" {...props} />;
}

function DialogTrigger({
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Trigger>) {
    return <DialogPrimitive.Trigger data-slot="dialog-trigger" {...props} />;
}

function DialogPortal({
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Portal>) {
    return <DialogPrimitive.Portal data-slot="dialog-portal" {...props} />;
}

function DialogClose({
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Close>) {
    return <DialogPrimitive.Close data-slot="dialog-close" {...props} />;
}

function DialogOverlay({
    className,
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Overlay>) {
    return (
        <DialogPrimitive.Overlay
            data-slot="dialog-overlay"
            className={cn(
                "data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 fixed inset-0 z-50 bg-black/80",
                className,
            )}
            {...props}
        />
    );
}

function isDialogSlot(
    child: React.ReactNode,
    slot: string,
): child is React.ReactElement {
    if (!React.isValidElement(child)) {
        return false;
    }

    const props = child.props as { "data-slot"?: string };

    return props["data-slot"] === slot;
}

/**
 * Sticky header / scrolling body / sticky footer is the default. Call sites
 * without `DialogBody` keep working: non-header/footer children are wrapped in
 * a scrolling body automatically. Use `layout="legacy"` only for special
 * panels (command palette) that manage their own overflow.
 */
function DialogContent({
    className,
    children,
    showCloseButton = true,
    layout = "sticky",
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Content> & {
    showCloseButton?: boolean;
    layout?: "sticky" | "legacy";
}) {
    const { t } = useTranslation();
    const isStickyLayout = layout === "sticky";

    const childNodes = React.Children.toArray(children);
    const headerNodes: React.ReactNode[] = [];
    const bodyNodes: React.ReactNode[] = [];
    const footerNodes: React.ReactNode[] = [];
    const otherNodes: React.ReactNode[] = [];

    for (const child of childNodes) {
        if (isDialogSlot(child, "dialog-header")) {
            headerNodes.push(child);
        } else if (isDialogSlot(child, "dialog-body")) {
            bodyNodes.push(child);
        } else if (isDialogSlot(child, "dialog-footer")) {
            footerNodes.push(child);
        } else {
            otherNodes.push(child);
        }
    }

    const contentChildren = isStickyLayout ? (
        <>
            {headerNodes}
            {bodyNodes.length > 0 ? (
                bodyNodes
            ) : otherNodes.length > 0 ? (
                <div
                    data-slot="dialog-body"
                    className="flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain px-6 py-6"
                >
                    {otherNodes}
                </div>
            ) : null}
            {footerNodes}
        </>
    ) : (
        children
    );

    return (
        <DialogPortal data-slot="dialog-portal">
            <DialogOverlay />
            <DialogPrimitive.Content
                data-slot="dialog-content"
                data-layout={layout}
                className={cn(
                    "bg-background data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 data-[state=closed]:zoom-out-95 data-[state=open]:zoom-in-95 fixed z-50 border shadow-lg duration-200",
                    isStickyLayout
                        ? cn(
                              // Default forms.md chrome: clip to the viewport; only the body scrolls.
                              "top-[50%] left-[50%] flex w-full max-w-none flex-col overflow-hidden rounded-lg",
                              "max-h-[min(90dvh,calc(100%-2rem))] translate-x-[-50%] translate-y-[-50%] sm:max-w-lg",
                              "max-sm:inset-x-0 max-sm:top-auto max-sm:bottom-0 max-sm:h-dvh max-sm:max-h-dvh max-sm:max-w-none max-sm:translate-x-0 max-sm:translate-y-0 max-sm:rounded-none max-sm:border-x-0 max-sm:border-b-0",
                          )
                        : cn(
                              // Escape hatch for panels that own overflow (command palette).
                              "top-[50%] left-[50%] grid w-full max-w-[calc(100%-2rem)] translate-x-[-50%] translate-y-[-50%] gap-4 rounded-lg p-6 sm:max-w-lg",
                          ),
                    className,
                )}
                {...props}
            >
                {contentChildren}
                {showCloseButton && (
                    <DialogPrimitive.Close className="ring-offset-background focus:ring-ring data-[state=open]:bg-accent data-[state=open]:text-muted-foreground absolute top-3 right-3 inline-flex size-control-sm items-center justify-center rounded-xs opacity-70 transition-opacity hover:opacity-100 focus:ring-2 focus:ring-offset-2 focus:outline-hidden disabled:pointer-events-none [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4">
                        <XIcon aria-hidden="true" />
                        <span className="sr-only">{t("a11y.close")}</span>
                    </DialogPrimitive.Close>
                )}
            </DialogPrimitive.Content>
        </DialogPortal>
    );
}

function DialogHeader({ className, ...props }: React.ComponentProps<"div">) {
    return (
        <div
            data-slot="dialog-header"
            className={cn(
                "flex flex-col gap-2 text-center sm:text-left",
                "[[data-layout=sticky]_&]:bg-background [[data-layout=sticky]_&]:shrink-0 [[data-layout=sticky]_&]:border-b [[data-layout=sticky]_&]:px-6 [[data-layout=sticky]_&]:pt-6 [[data-layout=sticky]_&]:pb-5",
                className,
            )}
            {...props}
        />
    );
}

const DialogBody = React.forwardRef<
    HTMLDivElement,
    React.ComponentProps<"div">
>(function DialogBody({ className, ...props }, ref) {
    return (
        <div
            ref={ref}
            data-slot="dialog-body"
            className={cn(
                "flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain px-6 py-6",
                className,
            )}
            {...props}
        />
    );
});

function DialogFooter({ className, ...props }: React.ComponentProps<"div">) {
    return (
        <div
            data-slot="dialog-footer"
            className={cn(
                "flex flex-col-reverse gap-2 sm:flex-row sm:justify-end",
                "[[data-layout=sticky]_&]:bg-background [[data-layout=sticky]_&]:mt-auto [[data-layout=sticky]_&]:shrink-0 [[data-layout=sticky]_&]:border-t [[data-layout=sticky]_&]:px-6 [[data-layout=sticky]_&]:py-4",
                className,
            )}
            {...props}
        />
    );
}

function DialogTitle({
    className,
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Title>) {
    return (
        <DialogPrimitive.Title
            data-slot="dialog-title"
            className={cn("text-lg leading-none font-semibold", className)}
            {...props}
        />
    );
}

function DialogDescription({
    className,
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Description>) {
    return (
        <DialogPrimitive.Description
            data-slot="dialog-description"
            className={cn("text-muted-foreground text-sm", className)}
            {...props}
        />
    );
}

export {
    Dialog,
    DialogBody,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogOverlay,
    DialogPortal,
    DialogTitle,
    DialogTrigger,
};
