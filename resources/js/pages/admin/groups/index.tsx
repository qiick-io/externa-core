import { Head, router } from '@inertiajs/react';
import type { ColumnDef, RowSelectionState } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    dataTableSelectColumn,
} from '@/components/admin/data-table';
import type { DataTableSort } from '@/components/admin/data-table';
import { DataTableColumnHeader } from '@/components/admin/data-table-column-header';
import { FilterBar } from '@/components/admin/filter-bar';
import { GroupFormDrawer } from '@/components/admin/group-form-drawer';
import { TruncatedText } from '@/components/admin/truncated-text';
import { UserAvatar } from '@/components/admin/user-avatar';
import { AskAiButton } from '@/components/ai/ask-ai-button';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import {
    Avatar,
    AvatarFallback,
    AvatarGroup,
    AvatarGroupCount,
} from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Drawer } from '@/components/ui/drawer';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { useRequestLeave } from '@/hooks/use-unsaved-changes';
import AppLayout from '@/layouts/app-layout';
import { seedGroupPrompt, seedGroupsBulkPrompt } from '@/lib/ai-open';
import { avatarToneClass } from '@/lib/avatar-tone';
import { filterValuesToParams, parseFilterValues } from '@/lib/filter-bar';
import { resetFilterParams } from '@/lib/filter-bar-reset';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { firstInertiaError } from '@/lib/first-inertia-error';
import { listPerPageQuery, normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import { cn } from '@/lib/utils';
import groupsRoutes from '@/routes/groups';
import type { AdminGroupRow, BreadcrumbItem, Paginated } from '@/types';

/** Member avatars shown before the count in the Members column. */
const MEMBER_AVATAR_LIMIT = 3;

type GroupSortField = 'name' | 'created_at' | 'updated_at';
type GroupSortDirection = 'asc' | 'desc';

const GROUP_SORT_FIELDS: readonly GroupSortField[] = [
    'name',
    'created_at',
    'updated_at',
];

/**
 * @param value - Candidate sort field (URL, Select, column header).
 * @returns Whether the groups list can sort by it.
 */
function isGroupSortField(value: string): value is GroupSortField {
    return (GROUP_SORT_FIELDS as readonly string[]).includes(value);
}

type Filters = {
    search?: string;
    trashed?: boolean;
    sort?: GroupSortField;
    direction?: GroupSortDirection;
};

/**
 * Admin groups list with search, trash, and form drawer.
 */
export default function AdminGroupsIndex({
    groups: groupsProp,
    filters = {},
}: {
    groups: LaravelPaginated<AdminGroupRow> | Paginated<AdminGroupRow>;
    filters?: Filters;
}) {
    const groups = normalizePaginated(groupsProp);
    const { t } = useTranslation();

    const filterDefinitions: FilterDefinition[] = [
        {
            key: 'trashed',
            label: t('groups.showTrashed'),
            type: 'boolean',
            queryValue: '1',
        },
    ];
    const filterValues = parseFilterValues(
        filterDefinitions,
        new URLSearchParams(window.location.search),
    );
    const { can } = useCan();
    const requestLeave = useRequestLeave();
    const isTrashed = filters.trashed === true;
    const [search, setSearch] = useState(filters.search ?? '');
    const [sort, setSort] = useState<GroupSortField>(filters.sort ?? 'name');
    const [direction, setDirection] = useState<GroupSortDirection>(
        filters.direction ?? 'asc',
    );
    const [rowSelection, setRowSelection] = useState<RowSelectionState>({});
    const selected = useMemo(
        () =>
            Object.keys(rowSelection)
                .filter((id) => rowSelection[id])
                .map(Number),
        [rowSelection],
    );
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [editing, setEditing] = useState<AdminGroupRow | null>(null);
    const [pendingBulkAction, setPendingBulkAction] = useState<
        'delete' | 'force_delete' | null
    >(null);
    const [pendingForceDeleteGroupId, setPendingForceDeleteGroupId] = useState<
        number | null
    >(null);
    const [confirmingDestructive, setConfirmingDestructive] = useState(false);
    const [confirmError, setConfirmError] = useState<string | null>(null);

    const deepLink = useDrawerDeepLink({
        onEdit: (id) => {
            if (!can(PermissionEnum.CanEditGroups) || isTrashed) {
                return;
            }

            const row = groups.data.find((g) => String(g.id) === id);

            if (!row) {
                return;
            }

            setEditing(row);
            setDrawerOpen(true);
        },
        onNew: () => {
            if (!can(PermissionEnum.CanCreateGroups) || isTrashed) {
                return;
            }

            setEditing(null);
            setDrawerOpen(true);
        },
    });

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [{ title: t('nav.groups'), href: groupsRoutes.index.url() }],
        [t],
    );

    const visit = useCallback(
        (overrides: Partial<Filters> = {}) => {
            const nextSearch =
                overrides.search !== undefined ? overrides.search : search;
            const nextSort = overrides.sort ?? sort;
            const nextDirection = overrides.direction ?? direction;
            const nextTrashed =
                overrides.trashed !== undefined ? overrides.trashed : isTrashed;

            router.get(
                groupsRoutes.index.url({
                    query: {
                        search: nextSearch || undefined,
                        sort: nextSort,
                        direction: nextDirection,
                        trashed: nextTrashed ? true : undefined,
                        per_page: listPerPageQuery(groups.per_page),
                    },
                }),
                {},
                { preserveState: true, preserveScroll: true },
            );
        },
        [direction, isTrashed, groups.per_page, search, sort],
    );

    const [previousFilters, setPreviousFilters] = useState({
        search: filters.search,
        sort: filters.sort,
        direction: filters.direction,
    });

    // Adopt the server filters during render after a visit (React's "adjust
    // state on prop change" pattern).
    if (
        previousFilters.search !== filters.search ||
        previousFilters.sort !== filters.sort ||
        previousFilters.direction !== filters.direction
    ) {
        setPreviousFilters({
            search: filters.search,
            sort: filters.sort,
            direction: filters.direction,
        });
        setSearch(filters.search ?? '');
        setSort(filters.sort ?? 'name');
        setDirection(filters.direction ?? 'asc');
    }

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || undefined });
        },
        [visit],
    );

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const visitFilters = useFilterBarVisit({
        only: ['groups', 'filters'],
        onSuccess: () => setRowSelection({}),
    });
    const applyFilterValues = (next: FilterValues): void => {
        visitFilters(filterValuesToParams(filterDefinitions, next));
    };

    const [previousIsTrashed, setPreviousIsTrashed] = useState(isTrashed);

    // Clear the selection during render when switching to or from the trash.
    if (previousIsTrashed !== isTrashed) {
        setPreviousIsTrashed(isTrashed);
        setRowSelection({});
    }

    const changeSort = (nextSort: DataTableSort): void => {
        if (!isGroupSortField(nextSort.id)) {
            return;
        }

        setSort(nextSort.id);
        setDirection(nextSort.direction);
        visit({ sort: nextSort.id, direction: nextSort.direction });
    };

    const openCreate = (): void => {
        setEditing(null);
        setDrawerOpen(true);
        deepLink.syncNew();
    };

    const openEdit = (group: AdminGroupRow): void => {
        if (!can(PermissionEnum.CanEditGroups) || isTrashed) {
            return;
        }

        setEditing(group);
        setDrawerOpen(true);
        deepLink.syncEdit(group.id);
    };

    const handleDrawerOpenChange = (open: boolean): void => {
        if (open) {
            setDrawerOpen(true);

            return;
        }

        void requestLeave().then((ok) => {
            if (!ok) {
                return;
            }

            setDrawerOpen(false);
            setEditing(null);
            deepLink.syncClosed();
        });
    };

    const bulk = (action: string): void => {
        router.post(
            groupsRoutes.bulkActions.url(),
            { ids: selected, action },
            {
                preserveScroll: true,
                onSuccess: () => setRowSelection({}),
            },
        );
    };

    const selectedRows = groups.data.filter((group) =>
        selected.includes(group.id),
    );

    const columns: ColumnDef<AdminGroupRow>[] = [
        dataTableSelectColumn<AdminGroupRow>({
            selectAllLabel: t('a11y.selectAll'),
            getRowLabel: (group) => t('a11y.selectRow', { name: group.name }),
        }),
        {
            accessorKey: 'name',
            enableSorting: true,
            meta: { cellClassName: 'max-w-[14rem] font-medium' },
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('groups.columns.name')}
                />
            ),
            cell: ({ row }) => (
                <span className="inline-flex min-w-0 items-center gap-2">
                    <Avatar size="sm" data-test="group-avatar" aria-hidden>
                        <AvatarFallback
                            className={cn(
                                avatarToneClass(`group-${row.original.id}`),
                                'text-xs font-medium',
                            )}
                        >
                            {row.original.name.trim().charAt(0).toUpperCase()}
                        </AvatarFallback>
                    </Avatar>
                    <TruncatedText text={row.original.name} />
                </span>
            ),
        },
        {
            id: 'slug',
            header: t('groups.columns.slug'),
            meta: { cellClassName: 'max-w-[14rem]' },
            cell: ({ row }) => (
                <TruncatedText
                    text={row.original.slug}
                    className="font-mono text-xs text-muted-foreground"
                />
            ),
        },
        {
            id: 'roles',
            header: t('groups.columns.roles'),
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {(row.original.roles ?? []).map((role) => (
                        <Badge key={role.id} variant="secondary">
                            {role.name}
                        </Badge>
                    ))}
                </div>
            ),
        },
        {
            id: 'members',
            header: t('groups.columns.members'),
            meta: {
                headerClassName: 'text-right',
                cellClassName: 'text-right tabular-nums',
            },
            cell: ({ row }) => {
                const members = row.original.users ?? [];
                const total = row.original.users_count ?? members.length;
                const shown = members.slice(0, MEMBER_AVATAR_LIMIT);
                const hidden = total - shown.length;

                if (members.length === 0) {
                    return total > 0 ? total : '—';
                }

                return (
                    <AvatarGroup
                        className="justify-end"
                        aria-label={t('groups.membersCount', { count: total })}
                        data-test={`group-member-avatars-${row.original.id}`}
                    >
                        {shown.map((member) => (
                            <UserAvatar
                                key={member.id}
                                user={member}
                                size="sm"
                            />
                        ))}
                        {hidden > 0 ? (
                            <AvatarGroupCount
                                className="text-xs"
                                data-test="group-member-count"
                            >
                                +{hidden}
                            </AvatarGroupCount>
                        ) : null}
                    </AvatarGroup>
                );
            },
        },
        {
            id: 'actions',
            header: t('groups.columns.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) => {
                const group = row.original;

                if (!isTrashed) {
                    return (
                        <AskAiButton
                            stopPropagation
                            prompt={seedGroupPrompt(group)}
                        />
                    );
                }

                return (
                    <ButtonGroup
                        aria-label={t('groups.columns.actions')}
                        className="ml-auto"
                    >
                        {can(PermissionEnum.CanRestoreGroups) && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-test={`group-row-restore-${group.id}`}
                                onClick={() =>
                                    router.post(
                                        groupsRoutes.restore.url(group.id),
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {t('common.restore')}
                            </Button>
                        )}
                        {can(PermissionEnum.CanForceDeleteGroups) && (
                            <Button
                                type="button"
                                variant="destructive-outline"
                                size="sm"
                                data-test={`group-row-force-delete-${group.id}`}
                                onClick={() =>
                                    setPendingForceDeleteGroupId(group.id)
                                }
                            >
                                {t('common.deletePermanently')}
                            </Button>
                        )}
                    </ButtonGroup>
                );
            },
        },
    ];

    const pendingForceDeleteGroup = groups.data.find(
        (group) => group.id === pendingForceDeleteGroupId,
    );

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                can(PermissionEnum.CanCreateGroups) && !isTrashed ? (
                    <Button type="button" onClick={openCreate}>
                        <Plus className="mr-1 size-4" />
                        {t('groups.newGroup')}
                    </Button>
                ) : undefined
            }
        >
            <Head title={t('groups.title')} />

            <Drawer
                direction="right"
                open={drawerOpen}
                onOpenChange={handleDrawerOpenChange}
            >
                <PageLayout
                    filters={
                        <FilterBar
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={
                                isTrashed
                                    ? t('groups.searchTrashPlaceholder')
                                    : t('groups.searchPlaceholder')
                            }
                            filters={filterDefinitions}
                            values={filterValues}
                            onValuesChange={applyFilterValues}
                            onClearAll={() =>
                                visitFilters(
                                    resetFilterParams(filterDefinitions),
                                )
                            }
                            selectedCount={selected.length}
                            onClearSelection={() => setRowSelection({})}
                            bulkActions={
                                <>
                                    <AskAiButton
                                        mode="toolbar"
                                        prompt={seedGroupsBulkPrompt(
                                            selectedRows,
                                        )}
                                    />
                                    {!isTrashed &&
                                        can(PermissionEnum.CanDeleteGroups) && (
                                            <Button
                                                type="button"
                                                variant="destructive-outline"
                                                onClick={() =>
                                                    setPendingBulkAction(
                                                        'delete',
                                                    )
                                                }
                                            >
                                                {t('common.delete')}
                                            </Button>
                                        )}
                                    {isTrashed &&
                                        can(
                                            PermissionEnum.CanRestoreGroups,
                                        ) && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={() => bulk('restore')}
                                            >
                                                {t('common.restore')}
                                            </Button>
                                        )}
                                    {isTrashed &&
                                        can(
                                            PermissionEnum.CanForceDeleteGroups,
                                        ) && (
                                            <Button
                                                type="button"
                                                variant="destructive-outline"
                                                onClick={() =>
                                                    setPendingBulkAction(
                                                        'force_delete',
                                                    )
                                                }
                                            >
                                                {t('common.deletePermanently')}
                                            </Button>
                                        )}
                                </>
                            }
                        />
                    }
                >
                    <DataTable
                        columns={columns}
                        columnPinning={{
                            left: ['select', 'name'],
                            right: ['actions'],
                        }}
                        data={groups.data}
                        getRowId={(group) => String(group.id)}
                        sort={{ id: sort, direction }}
                        onSortChange={changeSort}
                        rowSelection={rowSelection}
                        onRowSelectionChange={setRowSelection}
                        pagination={groups}
                        onRowClick={
                            can(PermissionEnum.CanEditGroups) && !isTrashed
                                ? openEdit
                                : undefined
                        }
                        emptyState={
                            <span className="text-muted-foreground">
                                {t('groups.empty')}
                            </span>
                        }
                    />
                </PageLayout>

                <GroupFormDrawer
                    editing={editing}
                    open={drawerOpen}
                    readOnly={
                        editing
                            ? !can(PermissionEnum.CanEditGroups)
                            : !can(PermissionEnum.CanCreateGroups)
                    }
                    onCancel={() => handleDrawerOpenChange(false)}
                    onSuccess={() => {
                        setDrawerOpen(false);
                        setEditing(null);
                        deepLink.syncClosed();
                    }}
                />
            </Drawer>

            <ConfirmDestructiveDialog
                open={pendingBulkAction !== null}
                onOpenChange={(open) => {
                    if (!open && confirmingDestructive) {
                        return;
                    }

                    if (!open) {
                        setPendingBulkAction(null);
                        setConfirmError(null);
                    }
                }}
                title={
                    pendingBulkAction === 'force_delete'
                        ? t('groups.confirm.bulkForceDeleteTitle', {
                              count: selected.length,
                          })
                        : t('groups.confirm.bulkDeleteTitle', {
                              count: selected.length,
                          })
                }
                description={
                    pendingBulkAction === 'force_delete'
                        ? t('groups.confirm.bulkForceDeleteDescription')
                        : t('groups.confirm.bulkDeleteDescription')
                }
                confirmLabel={
                    pendingBulkAction === 'force_delete'
                        ? t('confirmDestructive.deletePermanently')
                        : t('common.delete')
                }
                typedConfirmation={
                    pendingBulkAction === 'force_delete'
                        ? t('confirmDestructive.bulkForcePhrase', {
                              count: selected.length,
                          })
                        : undefined
                }
                confirming={confirmingDestructive}
                error={confirmError}
                onConfirm={() => {
                    if (pendingBulkAction === null) {
                        return;
                    }

                    setConfirmError(null);
                    setConfirmingDestructive(true);
                    router.post(
                        groupsRoutes.bulkActions.url(),
                        { ids: selected, action: pendingBulkAction },
                        {
                            preserveScroll: true,
                            onFinish: () => setConfirmingDestructive(false),
                            onSuccess: () => {
                                setRowSelection({});
                                setPendingBulkAction(null);
                                setConfirmError(null);
                            },
                            onError: (errors) => {
                                setConfirmError(
                                    firstInertiaError(
                                        errors,
                                        t('groups.confirm.actionFailed'),
                                    ),
                                );
                            },
                        },
                    );
                }}
            />

            <ConfirmDestructiveDialog
                open={pendingForceDeleteGroupId !== null}
                onOpenChange={(open) => {
                    if (!open && confirmingDestructive) {
                        return;
                    }

                    if (!open) {
                        setPendingForceDeleteGroupId(null);
                        setConfirmError(null);
                    }
                }}
                title={
                    pendingForceDeleteGroup
                        ? t('groups.confirm.forceDeleteTitle', {
                              name: pendingForceDeleteGroup.name,
                          })
                        : t('groups.confirm.forceDeleteDescription')
                }
                description={t('groups.confirm.forceDeleteDescription')}
                confirmLabel={t('confirmDestructive.deletePermanently')}
                typedConfirmation={pendingForceDeleteGroup?.name}
                confirming={confirmingDestructive}
                error={confirmError}
                onConfirm={() => {
                    if (pendingForceDeleteGroupId === null) {
                        return;
                    }

                    setConfirmError(null);
                    setConfirmingDestructive(true);
                    router.delete(
                        groupsRoutes.forceDelete.url(pendingForceDeleteGroupId),
                        {
                            preserveScroll: true,
                            onFinish: () => setConfirmingDestructive(false),
                            onSuccess: () => {
                                setPendingForceDeleteGroupId(null);
                                setConfirmError(null);
                            },
                            onError: (errors) => {
                                setConfirmError(
                                    firstInertiaError(
                                        errors,
                                        t('groups.confirm.actionFailed'),
                                    ),
                                );
                            },
                        },
                    );
                }}
            />
        </AppLayout>
    );
}
