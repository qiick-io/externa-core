import { useCallback, useEffect, useState } from 'react';
import { FILE_TAG_CATALOG_LIMIT, listFileTagsCatalog } from '@/lib/files-api';
import type { FileTag } from '@/types/files';

/**
 * The first page of tags plus the selected tags, each once.
 *
 * @param selectedIds - Tags the filter has selected; they may be beyond the first page
 * @returns The merged catalog
 */
async function loadCatalog(selectedIds: number[]): Promise<FileTag[]> {
    const [page, selected] = await Promise.all([
        listFileTagsCatalog(),
        selectedIds.length > 0
            ? listFileTagsCatalog({
                  ids: selectedIds.slice(0, FILE_TAG_CATALOG_LIMIT),
              })
            : Promise.resolve([]),
    ]);
    const known = new Set(page.map((tag) => tag.id));

    return [...page, ...selected.filter((tag) => !known.has(tag.id))];
}

/**
 * Loads a capped page of the file tag catalog for the tag filter and tag
 * pickers, plus the selected filter tags. A page of
 * {@link FILE_TAG_CATALOG_LIMIT} tags means more exist: pickers then search
 * the server.
 *
 * The catalog is best-effort: a failed load or refresh keeps the last known
 * tags, and the file list keeps working without it.
 *
 * @param selectedIds - Tag ids selected in the filter
 */
export function useFileTagCatalog(selectedIds: number[] = []) {
    const [tagCatalog, setTagCatalog] = useState<FileTag[]>([]);
    const selectedKey = selectedIds.join(',');

    useEffect(() => {
        let cancelled = false;
        const ids =
            selectedKey === '' ? [] : selectedKey.split(',').map(Number);

        void loadCatalog(ids)
            .then((tags) => {
                if (!cancelled) {
                    setTagCatalog(tags);
                }
            })
            .catch(() => {
                // Catalog is best-effort for picker/filter; listing still works.
            });

        return () => {
            cancelled = true;
        };
    }, [selectedKey]);

    const refreshTagCatalog = useCallback(async (): Promise<void> => {
        try {
            setTagCatalog(
                await loadCatalog(
                    selectedKey === ''
                        ? []
                        : selectedKey.split(',').map(Number),
                ),
            );
        } catch {
            // Ignore catalog refresh failures.
        }
    }, [selectedKey]);

    return { tagCatalog, refreshTagCatalog };
}
