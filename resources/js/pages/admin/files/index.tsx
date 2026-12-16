import { Head, router } from '@inertiajs/react';
import { ArrowDownAZ, ArrowUpAZ } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { FilterBar } from '@/components/admin/filter-bar';
import { FileDropzone } from '@/components/admin/file-dropzone';
import { FileNameDialog } from '@/components/admin/file-name-dialog';
import { FileUploadIndicator } from '@/components/admin/file-upload-indicator';
import {
    resolveContextMenuTargets,
    resolveFileActions,
} from '@/components/admin/files/file-actions';
import { FileDetailPanel } from '@/components/admin/files/file-detail-panel';
import { FileGrid } from '@/components/admin/files/file-grid';
import { FilesBulkTagDialog } from '@/components/admin/files/files-bulk-tag-dialog';
import { FilesDestructiveDialog } from '@/components/admin/files/files-destructive-dialog';
import { FilesHeaderActions } from '@/components/admin/files/files-header-actions';
import { FilesSelectionToolbar } from '@/components/admin/files/files-selection-toolbar';
import { FolderPickerDialog } from '@/components/admin/files/folder-picker-dialog';
import { useFileDetails } from '@/components/admin/files/use-file-details';
import { useFileTagCatalog } from '@/components/admin/files/use-file-tag-catalog';
import { useFilesActionRunner } from '@/components/admin/files/use-files-action-runner';
import { useFilesBackgroundJobs } from '@/components/admin/files/use-files-background-jobs';
import { useEmptyTrashConfirmation } from '@/components/admin/files/use-empty-trash-confirmation';
import { useFilesDestructiveAction } from '@/components/admin/files/use-files-destructive-action';
import { useFilesDragMove } from '@/components/admin/files/use-files-drag-move';
import { useFilesFilters } from '@/components/admin/files/use-files-filters';
import type {
    FileFilters,
    FileSortDirection,
    FileSortField,
} from '@/components/admin/files/use-files-filters';
import { useFilesListing } from '@/components/admin/files/use-files-listing';
import { useFilesPermissions } from '@/components/admin/files/use-files-permissions';
import { useFilesSelection } from '@/components/admin/files/use-files-selection';
import { useFilesUpload } from '@/components/admin/files/use-files-upload';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { useRegisterActiveUploads } from '@/hooks/use-register-active-uploads';
import AppLayout from '@/layouts/app-layout';
import {
    dismissAllFileUploads,
    removeFileUpload,
} from '@/lib/file-upload-store';
import { filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import {
    bulkFileAction,
    createFolder,
    queueEmptyFilesTrash,
    renameFile,
} from '@/lib/files-api';
import { reloadFilesTrashTotal } from '@/lib/reload-files-trash-total';
import { toast } from '@/lib/toast';
import type {
    AdminFileRow,
    FileBreadcrumb,
    FilesPaginator,
} from '@/types/files';

/**
 * Admin file manager with grid, uploads, and bulk actions.
 *
 * The page wires the file manager hooks together (filters, listing, uploads,
 * background jobs, selection, details, drag-and-drop, actions) and owns the
 * state of its dialogs.
 * @param {*} props.files - files.
 * @param {*} props.breadcrumbs - breadcrumbs.
 * @returns {JSX.Element}
 */
export default function AdminFilesIndex({
    files: initialFiles,
    parentId = null,
    breadcrumbs: initialBreadcrumbs = [],
    filters = {},
    trashTotal = 0,
}: {
    files: FilesPaginator;
    parentId?: number | null;
    breadcrumbs?: FileBreadcrumb[];
    filters?: FileFilters;
    /** Unfiltered onlyTrashed count for empty-trash typed confirmation (M3). */
    trashTotal?: number;
}) {
    const { t } = useTranslation();
    useRegisterActiveUploads();
    const fileInputRef = useRef<HTMLInputElement>(null);
    const folderInputRef = useRef<HTMLInputElement>(null);
    const {
        canCreate,
        canEdit,
        canForceDelete,
        canReplace,
        canTag,
        canUpdateMetadata,
        isAiAvailable,
        actionPermissions,
    } = useFilesPermissions();
    const {
        trashed,
        setTrashed,
        isTrashed,
        selectedTagIds,
        setSelectedTagIds,
        sort,
        setSort,
        direction,
        setDirection,
        pageBreadcrumbs,
        buildFilesIndexUrl,
    } = useFilesFilters(filters, parentId, initialBreadcrumbs);
    const {
        files,
        setFiles,
        search,
        setSearch,
        hasMore,
        isLoadingMore,
        loadMore,
        refreshPage,
        beginListFilterVisit,
    } = useFilesListing({
        initialFiles,
        parentId,
        isTrashed,
        selectedTagIds,
        sort,
        direction,
    });
    const [folderDialogOpen, setFolderDialogOpen] = useState(false);
    const [renameDialogOpen, setRenameDialogOpen] = useState(false);
    const [renameTargetFile, setRenameTargetFile] =
        useState<AdminFileRow | null>(null);
    const [tagDialogOpen, setTagDialogOpen] = useState(false);
    const [moveDialogOpen, setMoveDialogOpen] = useState(false);
    const [moveTargetFiles, setMoveTargetFiles] = useState<AdminFileRow[]>([]);
    const emptyTrashConfirmation = useEmptyTrashConfirmation();
    const { tagCatalog, refreshTagCatalog } = useFileTagCatalog();
    const refreshPageAndTrashTotal = useCallback((): void => {
        refreshPage();
        reloadFilesTrashTotal();
    }, [refreshPage]);
    const {
        pendingTrashJobCount,
        trackPendingDuplication,
        trackPendingZip,
        trackPendingTrash,
    } = useFilesBackgroundJobs(refreshPageAndTrashTotal);
    const uploadsEnabled = canCreate && !isTrashed;
    const {
        uploads,
        handleFilesSelected,
        handleItemsDropped,
        handleUploadInputChange,
    } = useFilesUpload({ parentId, uploadsEnabled, refreshPage });

    const selectionResetKey = `${parentId ?? 'root'}:${trashed}:${selectedTagIds.join(',')}`;
    const selection = useFilesSelection(files, selectionResetKey);
    const clearSelection = selection.clearSelection;
    const { detailFile, setDetailFile, openFileDetails, closeFileDetails } =
        useFileDetails(files, isTrashed, selection.selectOnly);
    const dragMove = useFilesDragMove({
        canEdit,
        isTrashed,
        parentId,
        refreshPage,
    });
    const destructive = useFilesDestructiveAction(() => {
        selection.clearSelection();
        setDetailFile(null);
        refreshPageAndTrashTotal();
    });

    const clearSelectionAndDetail = useCallback((): void => {
        clearSelection();
        setDetailFile(null);
    }, [clearSelection, setDetailFile]);

    useEffect(() => {
        const handleEscape = (event: KeyboardEvent): void => {
            if (event.key !== 'Escape') {
                return;
            }

            if (
                folderDialogOpen ||
                renameDialogOpen ||
                tagDialogOpen ||
                moveDialogOpen
            ) {
                return;
            }

            clearSelectionAndDetail();
        };

        window.addEventListener('keydown', handleEscape);

        return () => {
            window.removeEventListener('keydown', handleEscape);
        };
    }, [
        clearSelectionAndDetail,
        folderDialogOpen,
        moveDialogOpen,
        renameDialogOpen,
        tagDialogOpen,
    ]);

    const navigateToFolder = (folderId: number | null): void => {
        if (isTrashed) {
            return;
        }

        router.get(buildFilesIndexUrl({ folderId }));
    };

    const visitWithSort = (
        nextSort: FileSortField,
        nextDirection: FileSortDirection,
    ): void => {
        setSort(nextSort);
        setDirection(nextDirection);
        beginListFilterVisit();

        router.get(
            buildFilesIndexUrl({ nextSort, nextDirection }),
            {},
            { preserveState: true, preserveScroll: true },
        );
    };

    const filterDefinitions: FilterDefinition[] = [
        {
            key: 'tags',
            param: 'tag_ids',
            label: t('files.tags.label'),
            type: 'multiSelect',
            options: tagCatalog.map((tag) => ({
                value: String(tag.id),
                label: tag.name,
            })),
        },
        {
            key: 'trashed',
            label: t('files.toolbar.trash'),
            type: 'boolean',
            queryValue: 'only',
        },
    ];
    const filterValues: FilterValues = {
        tags: selectedTagIds.map(String),
        trashed: isTrashed,
    };
    const visitFilters = useFilterBarVisit();
    const applyFilterValues = (next: FilterValues): void => {
        setSelectedTagIds(
            ((next.tags as string[] | undefined) ?? []).map(Number),
        );
        setTrashed(next.trashed === true ? 'trashed' : 'active');
        beginListFilterVisit();
        visitFilters(filterValuesToParams(filterDefinitions, next));
    };

    const sortFields: { value: FileSortField; label: string }[] = [
        { value: 'name', label: t('files.sort.name') },
        { value: 'size', label: t('files.sort.size') },
        { value: 'created_at', label: t('files.sort.created') },
        { value: 'updated_at', label: t('files.sort.updated') },
    ];

    const toolbarActions = useMemo(
        () =>
            resolveFileActions(
                selection.selectedFiles,
                actionPermissions,
                isTrashed,
                t,
            ),
        [selection.selectedFiles, actionPermissions, isTrashed, t],
    );

    const handleCreateFolder = async (name: string): Promise<void> => {
        await createFolder(name, parentId);
        refreshPage();
    };

    const openRenameDialog = (file: AdminFileRow): void => {
        setRenameTargetFile(file);
        setRenameDialogOpen(true);
    };

    const handleRenameFile = async (name: string): Promise<void> => {
        if (!renameTargetFile) {
            return;
        }

        await renameFile(renameTargetFile.id, name);
        refreshPage();
    };

    const runAction = useFilesActionRunner({
        selectedFiles: selection.selectedFiles,
        clearSelection: selection.clearSelection,
        parentId,
        isAiAvailable,
        // Restore (and other list mutations) must refresh trashTotal too (M3).
        refreshPage: refreshPageAndTrashTotal,
        trackPendingDuplication,
        trackPendingZip,
        openFileDetails,
        requestDestructive: destructive.requestDestructive,
        openMoveDialog: (targets) => {
            setMoveTargetFiles(targets);
            setMoveDialogOpen(true);
        },
        openRenameDialog,
        openTagDialog: () => setTagDialogOpen(true),
    });

    const emptyTrash = async (): Promise<void> => {
        if (
            !emptyTrashConfirmation.isCountReady ||
            emptyTrashConfirmation.confirmedTrashTotal === null
        ) {
            return;
        }

        emptyTrashConfirmation.setError(null);
        emptyTrashConfirmation.setIsQueueing(true);

        try {
            const jobId = await queueEmptyFilesTrash();

            trackPendingTrash(jobId);
            emptyTrashConfirmation.closeDialog();
            toast.info(t('files.toasts.trashEmptying'));
        } catch (error) {
            emptyTrashConfirmation.setError(
                error instanceof Error
                    ? error.message
                    : t('files.toasts.trashEmptyFailed'),
            );
        } finally {
            emptyTrashConfirmation.setIsQueueing(false);
        }
    };

    const blockedMoveFolders = useMemo(
        () =>
            moveTargetFiles
                .filter((file) => file.type === 'folder')
                .map((folder) => ({ id: folder.id, path: folder.path })),
        [moveTargetFiles],
    );

    const handleConfirmMove = async (
        targetParentId: number | null,
    ): Promise<void> => {
        const ids = moveTargetFiles.map((file) => file.id);

        if (ids.length === 0) {
            return;
        }

        await bulkFileAction('move', ids, {
            parent_id: targetParentId,
        });
        selection.clearSelection();
        setMoveTargetFiles([]);
        refreshPage();
    };

    return (
        <AppLayout
            breadcrumbs={pageBreadcrumbs}
            headerActions={
                <FilesHeaderActions
                    isTrashed={isTrashed}
                    canForceDelete={canForceDelete}
                    canCreate={canCreate}
                    uploadsEnabled={uploadsEnabled}
                    isEmptyTrashDisabled={
                        files.length === 0 || pendingTrashJobCount > 0
                    }
                    fileInputRef={fileInputRef}
                    folderInputRef={folderInputRef}
                    onEmptyTrash={() => emptyTrashConfirmation.setOpen(true)}
                    onNewFolder={() => setFolderDialogOpen(true)}
                    onUploadInputChange={handleUploadInputChange}
                />
            }
        >
            <Head title={t('files.title')} />

            <FileDropzone
                disabled={!uploadsEnabled}
                onFilesSelected={handleFilesSelected}
                onItemsDropped={handleItemsDropped}
                className="min-h-0 flex-1"
            >
                <div className="flex min-h-0 flex-1">
                    {/* scrollContent: the grid scrolls inside the panel (it was clipped with no scroll on short windows). */}
                    <PageLayout
                        className="min-h-0 min-w-0 flex-1"
                        scrollContent
                        filters={
                            selection.selectedIds.length > 0 ? (
                                <div className="flex w-full min-w-0 items-center gap-2">
                                    <FilesSelectionToolbar
                                        count={selection.selectedIds.length}
                                        visibleCount={files.length}
                                        actions={toolbarActions}
                                        onSelectAll={selection.selectAll}
                                        onClear={selection.clearSelection}
                                        onAction={(action) => {
                                            void runAction(action);
                                        }}
                                    />
                                </div>
                            ) : (
                                <FilterBar
                                    search={search}
                                    onSearchChange={setSearch}
                                    searchPlaceholder={
                                        isTrashed
                                            ? t('files.toolbar.searchTrash')
                                            : t('files.toolbar.searchFiles')
                                    }
                                    filters={filterDefinitions}
                                    values={filterValues}
                                    onValuesChange={applyFilterValues}
                                    viewMenu={
                                        <div className="flex items-center gap-1.5">
                                            <Select
                                                value={sort}
                                                onValueChange={(value) => {
                                                    if (
                                                        value === 'name' ||
                                                        value === 'size' ||
                                                        value ===
                                                            'created_at' ||
                                                        value === 'updated_at'
                                                    ) {
                                                        visitWithSort(
                                                            value,
                                                            direction,
                                                        );
                                                    }
                                                }}
                                            >
                                                <SelectTrigger
                                                    aria-label={t(
                                                        'files.toolbar.sortBy',
                                                    )}
                                                    className="w-[7.5rem]"
                                                >
                                                    <SelectValue
                                                        placeholder={t(
                                                            'files.toolbar.sort',
                                                        )}
                                                    />
                                                </SelectTrigger>
                                                <SelectContent align="end">
                                                    {sortFields.map((field) => (
                                                        <SelectItem
                                                            key={field.value}
                                                            value={field.value}
                                                        >
                                                            {field.label}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="icon"
                                                // Below sm the sort field keeps its room and the search stays tappable.
                                                className="hidden sm:inline-flex"
                                                aria-label={
                                                    direction === 'asc'
                                                        ? t(
                                                              'files.toolbar.sortAsc',
                                                          )
                                                        : t(
                                                              'files.toolbar.sortDesc',
                                                          )
                                                }
                                                onClick={() =>
                                                    visitWithSort(
                                                        sort,
                                                        direction === 'asc'
                                                            ? 'desc'
                                                            : 'asc',
                                                    )
                                                }
                                            >
                                                {direction === 'asc' ? (
                                                    <ArrowUpAZ className="size-4" />
                                                ) : (
                                                    <ArrowDownAZ className="size-4" />
                                                )}
                                            </Button>
                                        </div>
                                    }
                                />
                            )
                        }
                    >
                        <FileGrid
                            files={files}
                            isTrashed={isTrashed}
                            uploadsEnabled={uploadsEnabled}
                            canEdit={canEdit}
                            selectedIds={selection.selectedIds}
                            multiSelectMode={selection.multiSelectMode}
                            hasMore={hasMore}
                            loadingMore={isLoadingMore}
                            onLoadMore={() => {
                                void loadMore();
                            }}
                            onSelect={selection.handleSelectClick}
                            onOpenFolder={navigateToFolder}
                            onOpenDetails={openFileDetails}
                            onClearSelection={clearSelectionAndDetail}
                            onPrepareContextMenu={(file) => {
                                if (!selection.selectedIds.includes(file.id)) {
                                    selection.selectOnly(file.id);
                                }
                            }}
                            onAction={(action, file) => {
                                const targets = resolveContextMenuTargets(
                                    file,
                                    selection.selectedIds,
                                    selection.selectedFiles,
                                );
                                void runAction(action, targets);
                            }}
                            {...dragMove}
                            onNewFolder={() => setFolderDialogOpen(true)}
                            onUploadFile={() => fileInputRef.current?.click()}
                            onUploadFolder={() =>
                                folderInputRef.current?.click()
                            }
                            cardActionsFor={(file) =>
                                resolveFileActions(
                                    resolveContextMenuTargets(
                                        file,
                                        selection.selectedIds,
                                        selection.selectedFiles,
                                    ),
                                    actionPermissions,
                                    isTrashed,
                                    t,
                                )
                            }
                        />
                    </PageLayout>

                    {detailFile && !isTrashed && (
                        <FileDetailPanel
                            file={detailFile}
                            canUpdateMetadata={canUpdateMetadata}
                            canTag={canTag}
                            canReplace={canReplace}
                            tagCatalog={tagCatalog}
                            onClose={closeFileDetails}
                            onUpdated={(updated) => {
                                setDetailFile(updated);
                                setFiles((current) =>
                                    current.map((entry) =>
                                        entry.id === updated.id
                                            ? updated
                                            : entry,
                                    ),
                                );
                                void refreshTagCatalog();
                            }}
                        />
                    )}
                </div>
            </FileDropzone>

            <FileNameDialog
                open={folderDialogOpen}
                onOpenChange={setFolderDialogOpen}
                title={t('files.dialogs.newFolderTitle')}
                description={t('files.dialogs.newFolderDescription')}
                confirmLabel={t('files.dialogs.createFolder')}
                onConfirm={handleCreateFolder}
            />

            <FileNameDialog
                open={renameDialogOpen}
                onOpenChange={setRenameDialogOpen}
                title={t('files.dialogs.renameTitle')}
                description={t('files.dialogs.renameDescription')}
                initialName={renameTargetFile?.name ?? ''}
                confirmLabel={t('files.actions.rename')}
                onConfirm={handleRenameFile}
            />

            <FilesBulkTagDialog
                open={tagDialogOpen}
                onOpenChange={setTagDialogOpen}
                tagCatalog={tagCatalog}
                selectedIds={selection.selectedIds}
                onApplied={async () => {
                    await refreshTagCatalog();
                    refreshPage();
                }}
            />

            <FolderPickerDialog
                open={moveDialogOpen}
                onOpenChange={(open) => {
                    setMoveDialogOpen(open);

                    if (!open) {
                        setMoveTargetFiles([]);
                    }
                }}
                blockedFolders={blockedMoveFolders}
                onConfirm={handleConfirmMove}
            />

            <ConfirmDestructiveDialog
                open={emptyTrashConfirmation.isOpen}
                onOpenChange={emptyTrashConfirmation.setOpen}
                title={
                    emptyTrashConfirmation.confirmedTrashTotal !== null
                        ? t('files.toolbar.emptyTrashTitle', {
                              count: emptyTrashConfirmation.confirmedTrashTotal,
                          })
                        : t('files.toolbar.emptyTrash')
                }
                description={
                    emptyTrashConfirmation.confirmedTrashTotal !== null
                        ? t('files.toolbar.emptyTrashDescription', {
                              count: emptyTrashConfirmation.confirmedTrashTotal,
                          })
                        : t('files.toolbar.emptyTrashDescription', {
                              count: trashTotal,
                          })
                }
                confirmLabel={t('files.toolbar.emptyTrash')}
                typedConfirmation={
                    emptyTrashConfirmation.confirmedTrashTotal !== null
                        ? t('files.toolbar.emptyTrashPhrase', {
                              count: emptyTrashConfirmation.confirmedTrashTotal,
                          })
                        : undefined
                }
                confirming={
                    emptyTrashConfirmation.isQueueing ||
                    !emptyTrashConfirmation.isCountReady
                }
                error={emptyTrashConfirmation.error}
                onConfirm={() => {
                    void emptyTrash();
                }}
            />

            <FilesDestructiveDialog destructive={destructive} />

            <FileUploadIndicator
                uploads={uploads}
                onDismiss={removeFileUpload}
                onDismissAll={dismissAllFileUploads}
            />
        </AppLayout>
    );
}
