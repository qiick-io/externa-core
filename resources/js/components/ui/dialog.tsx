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

function DialogHeader({ className, ...props }: React.ComponentProps<"div">) {
    return (
        <div
            data-slot="dialog-header"
            className={cn(
                "flex flex-col gap-2 text-center sm:text-left",
                // Pin outside the body when partitioned; sticky top covers headers still
                // nested inside a scrolling Form render-prop body.
                "[[data-layout=sticky]_&]:sticky [[data-layout=sticky]_&]:top-0 [[data-layout=sticky]_&]:z-10 [[data-layout=sticky]_&]:bg-background [[data-layout=sticky]_&]:shrink-0 [[data-layout=sticky]_&]:border-b [[data-layout=sticky]_&]:px-6 [[data-layout=sticky]_&]:pt-6 [[data-layout=sticky]_&]:pb-5",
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
                // Pin outside the body when partitioned; sticky bottom covers footers
                // still nested inside a scrolling Form render-prop body (fleet call sites).
                "[[data-layout=sticky]_&]:sticky [[data-layout=sticky]_&]:bottom-0 [[data-layout=sticky]_&]:z-10 [[data-layout=sticky]_&]:bg-background [[data-layout=sticky]_&]:mt-auto [[data-layout=sticky]_&]:shrink-0 [[data-layout=sticky]_&]:border-t [[data-layout=sticky]_&]:px-6 [[data-layout=sticky]_&]:py-4",
                className,
            )}
            {...props}
        />
    );
}

function isElementOfType(
    child: React.ReactNode,
    component: React.ElementType,
): boolean {
    return React.isValidElement(child) && child.type === component;
}

/**
 * Bare `FormFooterActions` (no `DialogFooter` wrapper) still pins as footer.
 * Matched by displayName so `dialog` does not import the form-footer item.
 */
function isFormFooterActionsElement(child: React.ReactNode): boolean {
    if (!React.isValidElement(child)) {
        return false;
    }

    const elementType = child.type;

    if (typeof elementType === "string") {
        return false;
    }

    if (typeof elementType === "function") {
        const functionName =
            (elementType as { displayName?: string }).displayName ??
            elementType.name;

        return functionName === "FormFooterActions";
    }

    if (
        typeof elementType === "object" &&
        elementType !== null &&
        "displayName" in elementType
    ) {
        return (
            (elementType as { displayName?: string }).displayName ===
            "FormFooterActions"
        );
    }

    return false;
}

type DialogStickySlots = {
    headerNodes: React.ReactNode[];
    /** Non-header/footer children in original order (includes explicit DialogBody). */
    middleNodes: React.ReactNode[];
    footerNodes: React.ReactNode[];
};

function partitionDialogStickySlots(
    childNodes: React.ReactNode[],
): DialogStickySlots {
    const headerNodes: React.ReactNode[] = [];
    const middleNodes: React.ReactNode[] = [];
    const footerNodes: React.ReactNode[] = [];

    for (const child of childNodes) {
        if (isElementOfType(child, DialogHeader)) {
            headerNodes.push(child);
        } else if (
            isElementOfType(child, DialogFooter) ||
            isFormFooterActionsElement(child)
        ) {
            footerNodes.push(child);
        } else {
            middleNodes.push(child);
        }
    }

    return { headerNodes, middleNodes, footerNodes };
}

function hasDialogStickySlots(slots: DialogStickySlots): boolean {
    return (
        slots.headerNodes.length > 0 ||
        slots.middleNodes.length > 0 ||
        slots.footerNodes.length > 0
    );
}

/**
 * Explicit `DialogBody` becomes a non-scrolling section inside the shared
 * scrollport so siblings (alerts, summaries) are never dropped.
 */
function materializeStickyMiddleChild(
    child: React.ReactNode,
    index: number,
): React.ReactNode {
    if (!isElementOfType(child, DialogBody) || !React.isValidElement(child)) {
        return child;
    }

    const bodyProps = child.props as React.ComponentProps<"div">;

    return (
        <div
            key={child.key ?? `dialog-body-section-${index}`}
            className={cn("flex flex-col", bodyProps.className)}
        >
            {bodyProps.children}
        </div>
    );
}

function renderDialogStickySlots(slots: DialogStickySlots): React.ReactNode {
    const hasOnlyExplicitBody =
        slots.middleNodes.length === 1 &&
        isElementOfType(slots.middleNodes[0], DialogBody);

    return (
        <>
            {slots.headerNodes}
            {slots.middleNodes.length > 0 ? (
                hasOnlyExplicitBody ? (
                    slots.middleNodes[0]
                ) : (
                    <div
                        data-slot="dialog-body"
                        className="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto overscroll-contain px-6 py-6"
                    >
                        {slots.middleNodes.map((middleChild, index) =>
                            materializeStickyMiddleChild(middleChild, index),
                        )}
                    </div>
                )
            ) : null}
            {slots.footerNodes}
        </>
    );
}

/**
 * Build sticky chrome from direct children. When products wrap Header/Body/
 * Footer in a single Form (or similar) wrapper, rebuild inside that wrapper
 * so submit buttons keep their form owner and the footer stays pinned.
 */
function buildStickyDialogChildren(children: React.ReactNode): React.ReactNode {
    const childNodes = React.Children.toArray(children);
    const onlyChild = childNodes.length === 1 ? childNodes[0] : null;

    if (React.isValidElement(onlyChild)) {
        const wrapper = onlyChild as React.ReactElement<{
            children?: React.ReactNode;
            className?: string;
        }>;
        const isSlotWrapper =
            isElementOfType(wrapper, DialogHeader) ||
            isElementOfType(wrapper, DialogBody) ||
            isElementOfType(wrapper, DialogFooter) ||
            isFormFooterActionsElement(wrapper);

        if (!isSlotWrapper) {
            const nestedSlots = partitionDialogStickySlots(
                React.Children.toArray(wrapper.props.children),
            );

            if (hasDialogStickySlots(nestedSlots)) {
                return React.cloneElement(wrapper, {
                    className: cn(
                        wrapper.props.className,
                        "flex min-h-0 flex-1 flex-col overflow-hidden",
                    ),
                    children: renderDialogStickySlots(nestedSlots),
                });
            }
        }
    }

    return renderDialogStickySlots(partitionDialogStickySlots(childNodes));
}

/**
 * Sticky header / scrolling body / sticky footer is the default. Slot
 * components are recognized by identity (`DialogHeader` / `DialogBody` /
 * `DialogFooter`), not by `data-slot` props (those exist only after render).
 * Call sites without `DialogBody` keep working: middle children are wrapped
 * in a scrolling body. A single Form (or similar) wrapper around the slots is
 * preserved. Use `layout="legacy"` only for panels that manage their own
 * overflow (command palette).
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
    const contentChildren = isStickyLayout
        ? buildStickyDialogChildren(children)
        : children;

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
