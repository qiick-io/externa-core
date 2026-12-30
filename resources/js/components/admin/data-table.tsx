import { getCoreRowModel, useReactTable } from '@tanstack/react-table';
import type {
    ColumnDef,
    ColumnPinningState,
    OnChangeFn,
    RowData,
    RowSelectionState,
    SortingState,
} from '@tanstack/react-table';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { useId } from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { DataTableContent } from '@/components/admin/data-table-content';
import {
    TablePaginationFooter,
    TablePanel,
    hasTablePaginationFooter,
} from '@/components/layout/page-layout';
import type { TablePaginationState } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';

export { handleRowPrimaryAction } from '@/components/admin/data-table-content';

declare module '@tanstack/react-table' {
    // Type parameters are required by the declaration merge.
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    interface ColumnMeta<TData extends RowData, TValue> {
        /** Classes for the column's `<th>`. */
        headerClassName?: string;
        /** Classes for each of the column's `<td>`. */
        cellClassName?: string;
        /** Clicks inside the cell do not activate the row (checkboxes, row actions). */
        isRowClickIgnored?: boolean;
    }
}

/** Server sort state: the sorted column id and its direction. */
export type DataTableSort = {
    id: string;
    direction: 'asc' | 'desc';
};

export type DataTableProps<TData> = {
    /** Column definitions; a sortable column needs `accessorKey` / `accessorFn` and `enableSorting: true`, and its id is the server sort field. */
    columns: ColumnDef<TData, unknown>[];
    data: TData[];
    /** Stable row id (the record key); row selection is keyed by it. */
    getRowId: (row: TData) => string;
    /** Current server sort; omit for a list without column sorting. */
    sort?: DataTableSort;
    /** Called with the new sort when a column header asks for one. */
    onSortChange?: (sort: DataTableSort) => void;
    /** Controlled row selection (`{ [rowId]: true }`); omit to disable selection. */
    rowSelection?: RowSelectionState;
    onRowSelectionChange?: OnChangeFn<RowSelectionState>;
    /** Server paginator; renders the shared pagination footer when it is needed. */
    pagination?: TablePaginationState;
    /** Opens a row by click or by pressing Enter or Space on the focused row. For navigation, use a link marked `data-row-primary-action` instead. */
    onRowClick?: (row: TData) => void;
    /** Extra props per `<tr>` (`data-test`, classes). */
    getRowProps?: (row: TData) => HTMLAttributes<HTMLTableRowElement> & {
        [dataAttribute: `data-${string}`]: string | undefined;
    };
    /** Details shown in a full-width row under an expanded row (see {@link dataTableExpandColumn}). */
    renderExpandedRow?: (row: TData) => ReactNode;
    /** Shown in the table body when `data` is empty. */
    emptyState?: ReactNode;
    /** Show skeletons while rows are unavailable. Keep existing rows on a refresh. */
    isLoading?: boolean;
    /**
     * Columns that stay in view while a wide table scrolls sideways, by column id.
     * Defaults to `name` on the left and `actions` on the right when present.
     * (`{ left: ['select', 'name'], right: ['actions'] }`). Left offsets add up the `size` of
     * the pinned columns before each one, so every left-pinned column but the last needs a
     * fixed width equal to its `size` (the select and expand columns set both).
     */
    columnPinning?: ColumnPinningState;
    /**
     * When true, skip `TablePanel` and render the table for a parent scroll box
     * (`CardTableScroll`). Nested `TablePanel` overflow breaks sticky headers
     * (docs/dashboard.md, internally scrolling tables).
     */
    isEmbedded?: boolean;
    className?: string;
};

const DEFAULT_COLUMN_PINNING = { left: ['name'], right: ['actions'] };

/**
 * Server-driven data table: the shadcn data-table pattern on TanStack Table,
 * with sorting, pagination and filtering done by the server (`manual*`). The
 * page owns the query (Inertia visits, URL params, `per_page`); the table
 * renders the rows, reports header sort and selection changes, and puts the
 * shared pagination footer under the rows inside a `TablePanel`. Pass
 * `isEmbedded` inside `CardTableScroll` so the card owns scroll and sticky
 * headers (docs/dashboard.md).
 *
 * Generic on purpose: no app types here, so it can become a registry item.
 *
 * @param props - See {@link DataTableProps}.
 * @returns {JSX.Element}
 */
export function DataTable<TData>({
    columns,
    data,
    getRowId,
    sort,
    onSortChange,
    rowSelection,
    onRowSelectionChange,
    pagination,
    onRowClick,
    getRowProps,
    renderExpandedRow,
    emptyState,
    isLoading = false,
    columnPinning,
    isEmbedded = false,
    className,
}: DataTableProps<TData>) {
    const rowActionHintId = useId();
    const sorting: SortingState = sort
        ? [{ id: sort.id, desc: sort.direction === 'desc' }]
        : [];

    const handleSortingChange: OnChangeFn<SortingState> = (updater) => {
        const nextSorting =
            typeof updater === 'function' ? updater(sorting) : updater;
        const [nextSort] = nextSorting;

        if (!nextSort || !onSortChange) {
            return;
        }

        onSortChange({
            id: nextSort.id,
            direction: nextSort.desc ? 'desc' : 'asc',
        });
    };

    // TanStack Table returns fresh functions every render, so the React
    // Compiler skips this component; that is the documented trade-off.
    // eslint-disable-next-line react-hooks/incompatible-library
    const table = useReactTable({
        data,
        columns,
        getRowId,
        getCoreRowModel: getCoreRowModel(),
        manualSorting: true,
        manualPagination: true,
        manualFiltering: true,
        enableSortingRemoval: false,
        enableRowSelection: rowSelection !== undefined,
        getRowCanExpand: () => renderExpandedRow !== undefined,
        defaultColumn: { enableSorting: false },
        pageCount: pagination?.last_page ?? 1,
        state: {
            sorting,
            rowSelection: rowSelection ?? {},
            columnPinning: columnPinning ?? DEFAULT_COLUMN_PINNING,
        },
        onSortingChange: handleSortingChange,
        onRowSelectionChange,
    });

    const rightPinnedWidth = table
        .getRightLeafColumns()
        .reduce(
            (total, pinnedColumn) =>
                total +
                (pinnedColumn.id === 'actions' &&
                pinnedColumn.columnDef.size === undefined
                    ? 72
                    : pinnedColumn.getSize()),
            0,
        );

    const paginationFooter =
        pagination && hasTablePaginationFooter(pagination) ? (
            <TablePaginationFooter pagination={pagination} />
        ) : undefined;

    const tableMarkup = (
        <DataTableContent
            table={table}
            sorting={sorting}
            columnCount={columns.length}
            rightPinnedWidth={rightPinnedWidth}
            rowActionHintId={rowActionHintId}
            isLoading={isLoading}
            emptyState={emptyState}
            onRowClick={onRowClick}
            getRowProps={getRowProps}
            renderExpandedRow={renderExpandedRow}
        />
    );

    if (isEmbedded) {
        return (
            <div
                data-slot="data-table-embedded"
                className={cn('min-h-0', className)}
            >
                {tableMarkup}
                {paginationFooter ? (
                    <div className="flex shrink-0 justify-center border-t px-2 pt-3">
                        {paginationFooter}
                    </div>
                ) : null}
            </div>
        );
    }

    return (
        <TablePanel className={className} footer={paginationFooter}>
            {tableMarkup}
        </TablePanel>
    );
}

/**
 * A 24px hit area around the 16px checkbox (WCAG 2.5.8 target size): the
 * root grows to `size-6` and draws the visible box as an inset `before:`
 * layer, so the checkbox looks the same. Pass as the Checkbox `className`.
 */
export const checkboxTargetClassName =
    'relative isolate block size-6 border-0 bg-transparent shadow-none data-[state=checked]:bg-transparent data-[state=indeterminate]:bg-transparent focus-visible:ring-0 focus-visible:ring-offset-0 before:absolute before:inset-1 before:-z-10 before:rounded-[4px] before:border before:border-input before:shadow-xs data-[state=checked]:before:border-primary data-[state=checked]:before:bg-primary data-[state=indeterminate]:before:border-primary data-[state=indeterminate]:before:bg-primary focus-visible:before:border-ring focus-visible:before:ring-2 focus-visible:before:ring-ring focus-visible:before:ring-offset-2 focus-visible:before:ring-offset-background';

/**
 * The selection column of the shadcn data-table pattern: a select-all
 * checkbox in the header and one checkbox per row, each with a 24px hit
 * area ({@link checkboxTargetClassName}). Clicks on it never open the row.
 *
 * @param options.selectAllLabel - Accessible name of the header checkbox.
 * @param options.getRowLabel - Accessible name of a row checkbox.
 * @returns {ColumnDef<TData, unknown>}
 */
export function dataTableSelectColumn<TData>({
    selectAllLabel,
    getRowLabel,
}: {
    selectAllLabel: string;
    getRowLabel: (row: TData) => string;
}): ColumnDef<TData, unknown> {
    return {
        id: 'select',
        // 40px: the 24px hit area plus the cell padding; `size` matches it for column pinning,
        // and pinned cells render at exactly this width (see data-table-content pinnedCellProps).
        size: 40,
        meta: {
            headerClassName: 'w-10',
            cellClassName: 'w-10',
            isRowClickIgnored: true,
        },
        header: ({ table }) => (
            <Checkbox
                checked={
                    table.getIsAllPageRowsSelected() ||
                    (table.getIsSomePageRowsSelected() && 'indeterminate')
                }
                onCheckedChange={(checked) =>
                    table.toggleAllPageRowsSelected(checked === true)
                }
                aria-label={selectAllLabel}
                className={checkboxTargetClassName}
            />
        ),
        cell: ({ row }) => (
            <Checkbox
                checked={row.getIsSelected()}
                onCheckedChange={(checked) =>
                    row.toggleSelected(checked === true)
                }
                aria-label={getRowLabel(row.original)}
                className={checkboxTargetClassName}
            />
        ),
    };
}

/**
 * Expand toggle column for a {@link DataTable} with `renderExpandedRow`.
 *
 * @param options.expandLabel - Accessible name while collapsed.
 * @param options.collapseLabel - Accessible name while expanded.
 * @returns {ColumnDef<TData, unknown>}
 */
export function dataTableExpandColumn<TData>({
    expandLabel,
    collapseLabel,
}: {
    expandLabel: string;
    collapseLabel: string;
}): ColumnDef<TData, unknown> {
    return {
        id: 'expand',
        size: 32,
        meta: { headerClassName: 'w-8', isRowClickIgnored: true },
        header: () => null,
        cell: ({ row }) => {
            const isExpanded = row.getIsExpanded();

            return (
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    className="text-muted-foreground"
                    aria-expanded={isExpanded}
                    aria-label={isExpanded ? collapseLabel : expandLabel}
                    onClick={row.getToggleExpandedHandler()}
                >
                    {isExpanded ? (
                        <ChevronDown aria-hidden="true" />
                    ) : (
                        <ChevronRight aria-hidden="true" />
                    )}
                </Button>
            );
        },
    };
}

/**
 * Row actions in the last column (docs/list-page.md, "Row actions"): ghost icon-only
 * `HeaderIconButton`s at `size="icon-sm"` (24px, WCAG 2.5.8), each with a tooltip and an
 * `aria-label`. Always visible: actions revealed only on hover cannot be found by looking,
 * and touch screens have no hover.
 *
 * @param props.label - Accessible name of the group: the column name ("Actions").
 */
export function DataTableRowActions({
    label,
    children,
    className,
}: {
    label: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div
            role="group"
            aria-label={label}
            className={cn(
                'ml-auto flex w-fit items-center justify-end gap-0.5',
                className,
            )}
        >
            {children}
        </div>
    );
}
