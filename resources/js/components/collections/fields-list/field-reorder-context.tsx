import { createContext, useContext } from 'react';
import type { ReactNode } from 'react';

/** Outcome of a keyboard nest / exit / sibling swap for live announcements. */
export type FieldMoveOutcome = {
    kind: 'nested' | 'exited' | 'swapped';
    /** Display name of the group entered (kind === 'nested'). */
    groupName?: string;
    /** 1-based position among siblings after the move. */
    position: number;
};

export type FieldReorderApi = {
    /**
     * Nest into / exit a group, or swap with a sibling.
     * Returns the outcome for a live announcement, or null when nothing moved.
     */
    moveField: (fieldId: number, direction: -1 | 1) => FieldMoveOutcome | null;
    /** Whether the field has a sibling in that direction. */
    canMoveField: (fieldId: number, direction: -1 | 1) => boolean;
};

const FieldReorderContext = createContext<FieldReorderApi | null>(null);

/**
 * Optional keyboard reorder API for the collection fields board (KI-07).
 */
export function FieldReorderProvider({
    value,
    children,
}: {
    value: FieldReorderApi;
    children: ReactNode;
}) {
    return (
        <FieldReorderContext.Provider value={value}>
            {children}
        </FieldReorderContext.Provider>
    );
}

/**
 * @returns The reorder API when inside a sortable fields list, otherwise null.
 */
export function useFieldReorder(): FieldReorderApi | null {
    return useContext(FieldReorderContext);
}
