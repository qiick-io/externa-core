import { ArrowDown, ArrowUp } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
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
};

/**
 * Keyboard alternative to a Sortable drag handle: Move up / Move down.
 * Place beside the decorative handle so pointer users keep drag and AT/keyboard
 * users get an equivalent path (WCAG 2.5.7).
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
}: ReorderButtonsProps) {
    const { t } = useTranslation();

    return (
        <ButtonGroup className={cn('shrink-0', className)}>
            <Button
                type="button"
                variant="outline"
                size={size}
                disabled={!canMoveUp}
                aria-label={moveUpLabel ?? t('a11y.moveUp')}
                onClick={(event) => {
                    event.stopPropagation();
                    onMoveUp();
                }}
            >
                <ArrowUp className="size-3.5" aria-hidden="true" />
            </Button>
            <Button
                type="button"
                variant="outline"
                size={size}
                disabled={!canMoveDown}
                aria-label={moveDownLabel ?? t('a11y.moveDown')}
                onClick={(event) => {
                    event.stopPropagation();
                    onMoveDown();
                }}
            >
                <ArrowDown className="size-3.5" aria-hidden="true" />
            </Button>
        </ButtonGroup>
    );
}
