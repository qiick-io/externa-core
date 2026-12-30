import type { LucideIcon } from 'lucide-react';
import { MoreHorizontal } from 'lucide-react';
import { useCallback, useLayoutEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';

export type OverflowActionDefinition = {
    key: string;
    label: string;
    icon: LucideIcon;
    destructive?: boolean;
};

type ActionsOverflowProps = {
    actions: OverflowActionDefinition[];
    onAction: (key: string) => void;
    className?: string;
    /** When true, visible actions are icon-only with tooltip (denser toolbars). */
    iconOnly?: boolean;
    moreLabel?: string;
    /** Always-visible control rendered before the actions (never spills into ⋯). */
    pinned?: ReactNode;
};

const MIN_VALID_ACTION_WIDTH = 24;

/**
 * Same-slot responsive overflow: keeps actions in the toolbar, spills to ⋯ when needed.
 */
export function ActionsOverflow({
    actions,
    onAction,
    className,
    iconOnly = false,
    moreLabel,
    pinned,
}: ActionsOverflowProps) {
    const { t } = useTranslation();
    const containerRef = useRef<HTMLDivElement>(null);
    const overflowButtonRef = useRef<HTMLButtonElement>(null);
    const pinnedRef = useRef<HTMLDivElement>(null);
    const actionButtonRefs = useRef<Map<string, HTMLButtonElement>>(new Map());
    const [overflowStart, setOverflowStart] = useState(actions.length);

    const setActionButtonRef = useCallback(
        (key: string) => (element: HTMLButtonElement | null) => {
            if (element) {
                actionButtonRefs.current.set(key, element);
            } else {
                actionButtonRefs.current.delete(key);
            }
        },
        [],
    );

    const measureItems = useCallback(() => {
        const container = containerRef.current;
        const overflowButton = overflowButtonRef.current;
        const totalActions = actions.length;

        if (
            !container ||
            totalActions === 0 ||
            actionButtonRefs.current.size < totalActions
        ) {
            setOverflowStart(totalActions);

            return;
        }

        const pinnedWidth = pinnedRef.current
            ? pinnedRef.current.getBoundingClientRect().width +
              (Number.parseFloat(
                  window.getComputedStyle(container).columnGap || '0',
              ) || 0)
            : 0;
        const availableWidth = Math.max(
            0,
            container.clientWidth - 20 - pinnedWidth,
        );
        let overflowButtonWidth = 40;

        if (overflowButton) {
            const style = window.getComputedStyle(overflowButton);
            overflowButtonWidth =
                overflowButton.offsetWidth +
                (Number.parseFloat(style.marginRight || '0') || 0);
        }

        let usedWidth = 0;
        let cutIndex = totalActions;

        for (let index = 0; index < totalActions; index += 1) {
            const action = actions[index];
            const button = actionButtonRefs.current.get(action.key);

            if (!button) {
                cutIndex = index;
                break;
            }

            let buttonWidth = 0;
            const cached = button.dataset.calculatedWidth;

            if (cached && /^\d+(\.\d+)?$/.test(cached)) {
                buttonWidth = Number.parseFloat(cached);

                if (
                    Number.isNaN(buttonWidth) ||
                    buttonWidth < MIN_VALID_ACTION_WIDTH
                ) {
                    buttonWidth = 0;
                }
            }

            if (buttonWidth === 0) {
                const wrapper = button.parentElement;
                const measureTarget = wrapper ?? button;
                const wasHidden = measureTarget.classList.contains('hidden');

                if (wasHidden) {
                    measureTarget.style.display = 'flex';
                }

                const style = window.getComputedStyle(measureTarget);
                buttonWidth =
                    measureTarget.getBoundingClientRect().width +
                    (Number.parseFloat(style.marginRight || '0') || 0);

                if (buttonWidth > 0) {
                    button.dataset.calculatedWidth = String(buttonWidth);
                }

                if (wasHidden) {
                    measureTarget.style.display = '';
                }
            }

            const needsOverflow = index < totalActions - 1;
            const nextTotal =
                usedWidth +
                buttonWidth +
                (needsOverflow ? overflowButtonWidth : 0);

            if (nextTotal >= availableWidth) {
                cutIndex = index;
                break;
            }

            usedWidth += buttonWidth;
        }

        setOverflowStart(cutIndex);
    }, [actions]);

    useLayoutEffect(() => {
        const container = containerRef.current;

        if (!container) {
            return;
        }

        const observer = new ResizeObserver(() => measureItems());
        observer.observe(container);
        measureItems();

        return () => observer.disconnect();
    }, [measureItems, actions, iconOnly]);

    const overflowActions = useMemo(
        () => actions.slice(overflowStart),
        [actions, overflowStart],
    );

    const ariaMore = moreLabel ?? t('a11y.moreActions');

    return (
        <div
            ref={containerRef}
            className={cn(
                'flex min-w-0 flex-1 items-center gap-1 overflow-hidden',
                className,
            )}
        >
            {pinned ? (
                <div ref={pinnedRef} className="flex shrink-0">
                    {pinned}
                </div>
            ) : null}
            {actions.map((action, index) => {
                const Icon = action.icon;
                const hidden = index >= overflowStart;

                if (iconOnly) {
                    return (
                        <div
                            key={action.key}
                            className={cn(hidden && 'hidden')}
                        >
                            <HeaderIconButton
                                ref={setActionButtonRef(action.key)}
                                type="button"
                                size="icon"
                                variant={
                                    action.destructive
                                        ? 'destructive-outline'
                                        : 'outline'
                                }
                                label={action.label}
                                className="shrink-0"
                                data-testid={`files-action-${action.key}`}
                                onClick={() => onAction(action.key)}
                            >
                                <Icon className="size-4" />
                            </HeaderIconButton>
                        </div>
                    );
                }

                return (
                    <div key={action.key} className={cn(hidden && 'hidden')}>
                        <Button
                            ref={setActionButtonRef(action.key)}
                            type="button"
                            variant={
                                action.destructive
                                    ? 'destructive-outline'
                                    : 'outline'
                            }
                            data-testid={`files-action-${action.key}`}
                            onClick={() => onAction(action.key)}
                        >
                            <Icon className="size-4" />
                            {action.label}
                        </Button>
                    </div>
                );
            })}

            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        ref={overflowButtonRef}
                        type="button"
                        size="icon"
                        variant="outline"
                        className={cn(
                            'shrink-0',
                            overflowActions.length === 0 && 'hidden',
                        )}
                        aria-label={ariaMore}
                        data-testid="files-actions-more"
                    >
                        <MoreHorizontal className="size-4" aria-hidden="true" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    {overflowActions.map((action) => {
                        const Icon = action.icon;

                        return (
                            <DropdownMenuItem
                                key={action.key}
                                variant={
                                    action.destructive
                                        ? 'destructive'
                                        : 'default'
                                }
                                data-testid={`files-action-menu-${action.key}`}
                                onSelect={() => onAction(action.key)}
                            >
                                <Icon className="size-4" />
                                {action.label}
                            </DropdownMenuItem>
                        );
                    })}
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}
