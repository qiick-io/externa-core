import type { FieldMoveOutcome } from '@/components/collections/fields-list/field-reorder-context';
import {
    canNestFieldIntoGroup,
    fieldsWithGroupOverrides,
    isLayoutGroupType,
    wouldCreateGroupCycle,
} from '@/lib/collection-field-groups';
import { getFieldDisplayName } from '@/lib/collection-field-types';
import type { CollectionFieldRow } from '@/types';

/**
 * Indexes of fields that share the same group parent in the flat order.
 */
export function siblingIndexesInGroup(
    fields: CollectionFieldRow[],
    groups: Map<number, string | null>,
    fieldId: number,
): number[] {
    const group = groups.get(fieldId) ?? null;

    return fields
        .map((field, index) => ({ field, index }))
        .filter(({ field }) => (groups.get(field.id) ?? null) === group)
        .map(({ index }) => index);
}

/**
 * 1-based index among siblings that share the same group after a move.
 */
function siblingPositionOneBased(
    fields: CollectionFieldRow[],
    groups: Map<number, string | null>,
    fieldId: number,
): number {
    const siblingIndexes = siblingIndexesInGroup(fields, groups, fieldId);
    const position = siblingIndexes.findIndex(
        (index) => fields[index]?.id === fieldId,
    );

    return position === -1 ? 1 : position + 1;
}

/**
 * Whether a keyboard move in `direction` is available for `fieldId`.
 */
export function canMoveFieldInOrder(
    fields: CollectionFieldRow[],
    groups: Map<number, string | null>,
    fieldId: number,
    direction: -1 | 1,
): boolean {
    const siblingIndexes = siblingIndexesInGroup(fields, groups, fieldId);
    const position = siblingIndexes.findIndex(
        (index) => fields[index]?.id === fieldId,
    );

    if (position === -1) {
        return false;
    }

    const nextPosition = position + direction;

    if (nextPosition >= 0 && nextPosition < siblingIndexes.length) {
        return true;
    }

    // Edge of the sibling list: exit the current group, if any.
    return (groups.get(fieldId) ?? null) !== null;
}

export type FieldOrderMoveResult = {
    nextFields: CollectionFieldRow[];
    nextGroups: Map<number, string | null>;
    groupsChanged: boolean;
    outcome: FieldMoveOutcome;
};

/**
 * Pure nest / exit / sibling-swap for the keyboard field reorder controls.
 */
export function computeFieldOrderMove(
    fields: CollectionFieldRow[],
    groups: Map<number, string | null>,
    fieldId: number,
    direction: -1 | 1,
): FieldOrderMoveResult | null {
    const siblingIndexes = siblingIndexesInGroup(fields, groups, fieldId);
    const position = siblingIndexes.findIndex(
        (index) => fields[index]?.id === fieldId,
    );
    const fromIndex = siblingIndexes[position];

    if (fromIndex === undefined || fields[fromIndex] === undefined) {
        return null;
    }

    const moving = fields[fromIndex]!;
    const nextPosition = position + direction;
    let nextFields = fields;
    let nextGroups = groups;
    let groupsChanged = false;
    let outcome: FieldMoveOutcome | null = null;

    if (nextPosition >= 0 && nextPosition < siblingIndexes.length) {
        const toIndex = siblingIndexes[nextPosition]!;
        const neighbour = fields[toIndex]!;

        if (
            isLayoutGroupType(neighbour.type) &&
            canNestFieldIntoGroup(moving.type, neighbour.type) &&
            !wouldCreateGroupCycle(
                fieldsWithGroupOverrides(fields, groups),
                moving.name,
                neighbour.name,
            )
        ) {
            // Nest into the adjacent group instead of swapping with it.
            nextGroups = new Map(groups);
            nextGroups.set(fieldId, neighbour.name);
            groupsChanged = true;

            const without = fields.filter((field) => field.id !== fieldId);
            const neighbourIndex = without.findIndex(
                (field) => field.id === neighbour.id,
            );
            // First child when moving down into the next group; last child
            // when moving up into the previous group.
            const childIndexes = without
                .map((field, index) => ({ field, index }))
                .filter(
                    ({ field }) =>
                        (nextGroups.get(field.id) ?? null) === neighbour.name,
                )
                .map(({ index }) => index);
            const nestAt =
                direction === 1
                    ? (childIndexes[0] ?? neighbourIndex + 1)
                    : (childIndexes[childIndexes.length - 1] ??
                          neighbourIndex) + 1;
            nextFields = [
                ...without.slice(0, nestAt),
                moving,
                ...without.slice(nestAt),
            ];
            outcome = {
                kind: 'nested',
                groupName: getFieldDisplayName(
                    neighbour.settings,
                    neighbour.name,
                ),
                position: siblingPositionOneBased(
                    nextFields,
                    nextGroups,
                    fieldId,
                ),
            };
        } else {
            const swapped = [...fields];
            swapped[fromIndex] = neighbour;
            swapped[toIndex] = moving;
            nextFields = swapped;
            outcome = {
                kind: 'swapped',
                position: siblingPositionOneBased(
                    nextFields,
                    nextGroups,
                    fieldId,
                ),
            };
        }
    } else {
        // Exit the current group: place beside the parent group field.
        const parentName = groups.get(fieldId) ?? null;

        if (parentName === null) {
            return null;
        }

        const parentField = fields.find((field) => field.name === parentName);

        if (!parentField) {
            return null;
        }

        const parentGroup = groups.get(parentField.id) ?? null;
        nextGroups = new Map(groups);
        nextGroups.set(fieldId, parentGroup);
        groupsChanged = true;

        const without = fields.filter((field) => field.id !== fieldId);
        const parentIndex = without.findIndex(
            (field) => field.id === parentField.id,
        );
        const insertAt = direction === -1 ? parentIndex : parentIndex + 1;
        nextFields = [
            ...without.slice(0, insertAt),
            moving,
            ...without.slice(insertAt),
        ];
        outcome = {
            kind: 'exited',
            position: siblingPositionOneBased(nextFields, nextGroups, fieldId),
        };
    }

    if (!outcome) {
        return null;
    }

    return { nextFields, nextGroups, groupsChanged, outcome };
}
