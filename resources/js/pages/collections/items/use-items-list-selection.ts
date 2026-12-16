import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import ItemController from '@/actions/App/Http/Controllers/Collections/ItemController';
import ItemTrashController from '@/actions/App/Http/Controllers/Collections/ItemTrashController';
import { firstInertiaError } from '@/lib/first-inertia-error';
import type { ItemRow } from '@/types';

/**
 * Row selection and the destructive actions of a collection's items page:
 * bulk restore / delete / force delete, single delete and single force delete,
 * each behind its confirm dialog. The selection clears when the collection or
 * the trash view changes. Failures stay in the open dialog for retry (M1).
 */
export function useItemsListSelection(
    collectionId: number,
    rows: ItemRow[],
    isTrashed: boolean,
) {
    const { t } = useTranslation();
    const [deleteItemId, setDeleteItemId] = useState<number | null>(null);
    const [pendingBulkAction, setPendingBulkAction] = useState<
        'delete' | 'force_delete' | null
    >(null);
    const [pendingForceDeleteItemId, setPendingForceDeleteItemId] = useState<
        number | null
    >(null);
    const [confirmingDestructive, setConfirmingDestructive] = useState(false);
    const [confirmError, setConfirmError] = useState<string | null>(null);
    const [selected, setSelected] = useState<number[]>([]);

    const [previousSelectionScope, setPreviousSelectionScope] = useState({
        isTrashed,
        collectionId,
    });

    // Clear the selection during render when switching collection or trash view.
    if (
        previousSelectionScope.isTrashed !== isTrashed ||
        previousSelectionScope.collectionId !== collectionId
    ) {
        setPreviousSelectionScope({ isTrashed, collectionId });
        setSelected([]);
    }

    const toggleAll = (checked: boolean): void => {
        setSelected(checked ? rows.map((row) => row.id) : []);
    };

    const toggleRow = (id: number): void => {
        setSelected((prev) =>
            prev.includes(id)
                ? prev.filter((selectedId) => selectedId !== id)
                : [...prev, id],
        );
    };

    const bulk = (action: 'delete' | 'restore' | 'force_delete'): void => {
        router.post(
            ItemTrashController.bulk.url(collectionId),
            { ids: selected, action },
            {
                preserveScroll: true,
                onSuccess: () => setSelected([]),
            },
        );
    };

    const confirmDelete = (): void => {
        if (deleteItemId === null) {
            return;
        }

        setConfirmError(null);
        setConfirmingDestructive(true);
        router.delete(
            ItemController.destroy.url({
                collection: collectionId,
                item: deleteItemId,
            }),
            {
                preserveScroll: true,
                onFinish: () => setConfirmingDestructive(false),
                onSuccess: () => {
                    setDeleteItemId(null);
                    setConfirmError(null);
                },
                onError: (errors) => {
                    setConfirmError(
                        firstInertiaError(
                            errors,
                            t('itemConfirm.actionFailed'),
                        ),
                    );
                },
            },
        );
    };

    const confirmBulkAction = (): void => {
        if (pendingBulkAction === null) {
            return;
        }

        setConfirmError(null);
        setConfirmingDestructive(true);
        router.post(
            ItemTrashController.bulk.url(collectionId),
            { ids: selected, action: pendingBulkAction },
            {
                preserveScroll: true,
                onFinish: () => setConfirmingDestructive(false),
                onSuccess: () => {
                    setSelected([]);
                    setPendingBulkAction(null);
                    setConfirmError(null);
                },
                onError: (errors) => {
                    setConfirmError(
                        firstInertiaError(
                            errors,
                            t('itemConfirm.actionFailed'),
                        ),
                    );
                },
            },
        );
    };

    const confirmForceDelete = (): void => {
        if (pendingForceDeleteItemId === null) {
            return;
        }

        setConfirmError(null);
        setConfirmingDestructive(true);
        router.delete(
            ItemTrashController.forceDelete.url({
                collection: collectionId,
                item: pendingForceDeleteItemId,
            }),
            {
                preserveScroll: true,
                onFinish: () => setConfirmingDestructive(false),
                onSuccess: () => {
                    setPendingForceDeleteItemId(null);
                    setConfirmError(null);
                },
                onError: (errors) => {
                    setConfirmError(
                        firstInertiaError(
                            errors,
                            t('itemConfirm.actionFailed'),
                        ),
                    );
                },
            },
        );
    };

    return {
        selected,
        setSelected,
        toggleAll,
        toggleRow,
        bulk,
        deleteItemId,
        setDeleteItemId,
        pendingBulkAction,
        setPendingBulkAction,
        pendingForceDeleteItemId,
        setPendingForceDeleteItemId,
        confirmingDestructive,
        confirmError,
        setConfirmError,
        confirmDelete,
        confirmBulkAction,
        confirmForceDelete,
    };
}

export type ItemsListSelection = ReturnType<typeof useItemsListSelection>;
