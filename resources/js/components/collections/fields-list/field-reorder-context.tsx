import { createContext, useContext } from 'react';
import type { ReactNode } from 'react';

export type FieldReorderApi = {
    /** Swap a field with its previous/next sibling in the same group. */
    moveField: (fieldId: number, direction: -1 | 1) => void;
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
