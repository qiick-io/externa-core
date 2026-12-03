import { ArrowDown, ArrowUp } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { announce } from '@/lib/live-announcer';
import { cn } from '@/lib/utils';

type ReorderButtonsProps = {
    /** Disable Move up (first sibling). */
    canMoveUp: boolean;
    /** Disable Move down (last sibling). */
    canMoveDown: boolean;
    onMoveUp: () => void;
    onMoveDown: () => void;
    /** Optional override for the up control's accessible name. */
    moveUpLabel?: string;
    /** Optional override for the down control's accessible name. */
    moveDownLabel?: string;
    className?: string;
    /** Compact icon buttons for dense lists (cards, chips). */
    size?: 'icon' | 'icon-sm';
    /**
     * Stable key for the moved row/chip. After a move, focus returns to the
     * same direction control under `[data-reorder-item=…]`.
     */
    focusKey?: string;
    /** Live announcement after a successful move (new position / date / column). */
    announceMoved?: (direction: -1 | 1) => string;
};

/**
 * Keyboard alternative to a Sortable drag handle: Move up / Move down.
 * Place beside the decorative handle so pointer users keep drag and AT/keyboard
 * users get an equivalent path (WCAG 2.5.7). Restores focus and announces the
 * new position when `focusKey` / `announceMoved` are set.
 */
export function ReorderButtons({
    canMoveUp,
    canMoveDown,
    onMoveUp,
    onMoveDown,
    moveUpLabel,
    moveDownLabel,
    className,
    size = 'icon-sm',
    focusKey,
    announceMoved,
}: ReorderButtonsProps) {
    const { t } = useTranslation();

    const runMove = (direction: -1 | 1): void => {
        if (direction === -1) {
            onMoveUp();
        } else {
            onMoveDown();
        }

        const message = announceMoved?.(direction);

        if (message) {
            announce(message);
        }

        if (!focusKey) {
            return;
        }

        window.requestAnimationFrame(() => {
            const root = document.querySelector(
                `[data-reorder-item="${CSS.escape(focusKey)}"]`,
            );
            const selector =
                direction === -1
                    ? '[data-reorder-dir="up"]'
                    : '[data-reorder-dir="down"]';
            const button = root?.querySelector<HTMLButtonElement>(selector);

            button?.focus();
        });
    };

    return (
        <ButtonGroup
            className={cn('shrink-0', className)}
            data-reorder-item={focusKey}
        >
            <Button
                type="button"
                variant="outline"
                size={size}
                disabled={!canMoveUp}
                data-reorder-dir="up"
                aria-label={moveUpLabel ?? t('a11y.moveUp')}
                onClick={(event) => {
                    event.stopPropagation();
                    runMove(-1);
                }}
            >
                <ArrowUp className="size-3.5" aria-hidden="true" />
            </Button>
            <Button
                type="button"
                variant="outline"
                size={size}
                disabled={!canMoveDown}
                data-reorder-dir="down"
                aria-label={moveDownLabel ?? t('a11y.moveDown')}
                onClick={(event) => {
                    event.stopPropagation();
                    runMove(1);
                }}
            >
                <ArrowDown className="size-3.5" aria-hidden="true" />
            </Button>
        </ButtonGroup>
    );
}
