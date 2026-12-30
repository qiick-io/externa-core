import { flexRender } from '@tanstack/react-table';
import type {
    Column,
    RowData,
    SortingState,
    Table as TanStackTable,
} from '@tanstack/react-table';
import { Fragment, useRef } from 'react';
import type {
    CSSProperties,
    FocusEvent,
    HTMLAttributes,
    KeyboardEvent,
    MouseEvent,
    ReactNode,
} from 'react';
import { useTranslation } from 'react-i18next';
import { Empty, EmptyHeader, EmptyTitle } from '@/components/ui/empty';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { cn } from '@/lib/utils';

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

const SKELETON_ROWS = [1, 2, 3, 4];

/** Forward pointer clicks on a row's background to the native control in its name cell. */
export function handleRowPrimaryAction(
    event: MouseEvent<HTMLTableRowElement>,
): void {
    const { currentTarget, target } = event;

    if (
        event.defaultPrevented ||
        event.metaKey ||
        event.ctrlKey ||
        event.altKey ||
        event.shiftKey ||
        !(target instanceof Element) ||
        !currentTarget.contains(target)
    ) {
        return;
    }

    const control = target.closest(
        'a, button, input, select, textarea, label, summary, [contenteditable], [tabindex], [role="button"], [role="checkbox"], [role="link"], [role="menuitem"]',
    );

    if (currentTarget.contains(control)) {
        return;
    }

    currentTarget
        .querySelector<HTMLElement>('[data-row-primary-action]')
        ?.click();
}

/**
 * Sticky-cell props of a pinned column (docs/list-page.md, "Pinned columns"): native
 * `position: sticky` with the offset TanStack computes, plus the `data-pinned` attributes
 * the theme styles (opaque background, row tints, edge shadow while scrolled). Cells keep
 * their place in the DOM, so reading and tab order are unchanged.
 *
 * Every left-pinned column but the last renders at exactly its `size` (so the next column's
 * `left` offset matches the painted width). The last left-pinned column (the primary) is
 * capped by half the panel width minus `rightPinnedWidth`, so it leaves room for the right-pinned
 * actions on a phone; `rightPinnedWidth` is the sum of the right-pinned columns' `size`.
 */
export function pinnedCellProps<TData>(
    column: Column<TData, unknown>,
    rightPinnedWidth: number,
): {
    style?: CSSProperties;
    'data-pinned'?: 'left' | 'right';
    'data-pinned-edge'?: '';
} {
    const side = column.getIsPinned();

    if (side === false) {
        return {};
    }

    const isEdge =
        side === 'left'
            ? column.getIsLastColumn('left')
            : column.getIsFirstColumn('right');
    const size = column.getSize();
    const style: CSSProperties =
        side === 'left'
            ? { left: column.getStart('left') }
            : { right: column.getAfter('right') };

    if (side === 'left' && !isEdge) {
        style.width = size;
        style.minWidth = size;
        style.maxWidth = size;
    }

    if (side === 'left' && isEdge) {
        // The panel may be a narrow settings column even on a wide viewport.
        style.maxWidth = `min(32rem, max(0px, calc(50cqw - ${rightPinnedWidth}px)))`;
    }

    if (side === 'right' && !isEdge) {
        style.width = size;
        style.minWidth = size;
        style.maxWidth = size;
    }

    return {
        style,
        'data-pinned': side,
        'data-pinned-edge': isEdge ? '' : undefined,
    };
}

/** Place skeletons in the same pinned and scrollable columns as the header. */
function DataTableSkeleton<TData>({
    table,
    rightPinnedWidth,
}: {
    table: TanStackTable<TData>;
    rightPinnedWidth: number;
}) {
    const visibleColumns = [
        ...table.getLeftVisibleLeafColumns(),
        ...table.getCenterVisibleLeafColumns(),
        ...table.getRightVisibleLeafColumns(),
    ];

    return SKELETON_ROWS.map((rowNumber) => (
        <TableRow
            key={rowNumber}
            aria-hidden="true"
            className="hover:bg-transparent"
        >
            {visibleColumns.map((column) => (
                <TableCell
                    key={column.id}
                    {...pinnedCellProps(column, rightPinnedWidth)}
                >
                    <Skeleton className="h-4 w-3/4 motion-reduce:animate-none" />
                </TableCell>
            ))}
        </TableRow>
    ));
}

/** Show the empty result inside the normal row structure after data has loaded. */
function DataTableEmptyRow({
    columnCount,
    emptyState,
}: {
    columnCount: number;
    emptyState?: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <TableRow className="hover:bg-transparent">
            <TableCell colSpan={columnCount}>
                {emptyState ?? (
                    <Empty className="p-6 md:p-6">
                        <EmptyHeader>
                            <EmptyTitle className="text-sm font-normal text-muted-foreground">
                                {t('common.noResults')}
                            </EmptyTitle>
                        </EmptyHeader>
                    </Empty>
                )}
            </TableCell>
        </TableRow>
    );
}

type DataTableContentProps<TData> = {
    table: TanStackTable<TData>;
    /**
     * Controlled TanStack sorting snapshot. Must be a prop (not only read from
     * `table`): React Compiler memoizes against the stable table instance, so
     * aria-sort would stay stale when only `state.sorting` changes.
     */
    sorting: SortingState;
    columnCount: number;
    rightPinnedWidth: number;
    rowActionHintId: string;
    isLoading: boolean;
    emptyState?: ReactNode;
    onRowClick?: (row: TData) => void;
    getRowProps?: (row: TData) => HTMLAttributes<HTMLTableRowElement> & {
        [dataAttribute: `data-${string}`]: string | undefined;
    };
    renderExpandedRow?: (row: TData) => ReactNode;
};

/**
 * Header, body, loading and empty states for {@link DataTable}. Kept in its own
 * module so the public `DataTable` wrapper stays under the file and function
 * size tripwires while `isEmbedded` and `TablePanel` both stay supported.
 */
export function DataTableContent<TData>({
    table,
    sorting,
    columnCount,
    rightPinnedWidth,
    rowActionHintId,
    isLoading,
    emptyState,
    onRowClick,
    getRowProps,
    renderExpandedRow,
}: DataTableContentProps<TData>) {
    const { t } = useTranslation();
    const spacePressedRow = useRef<HTMLTableRowElement>(null);
    const sortedColumnId = sorting[0]?.id;
    const sortedDirection = sorting[0]?.desc ? 'descending' : 'ascending';

    return (
        <>
            {onRowClick ? (
                <span id={rowActionHintId} hidden>
                    {t('a11y.openTableRow', {
                        defaultValue: 'Press Enter or Space to open this row.',
                    })}
                </span>
            ) : null}
            <span className="sr-only" role="status">
                {isLoading ? t('common.loadingTable') : ''}
            </span>
            {/* Keep the header and borderless last row at the same minimum as other rows. */}
            <Table
                aria-busy={isLoading}
                className="[&_tr]:h-[41px] in-data-[density=compact]:[&_tr]:h-auto"
            >
                <TableHeader>
                    {table.getHeaderGroups().map((headerGroup) => (
                        <TableRow key={headerGroup.id}>
                            {headerGroup.headers.map((header) => (
                                <TableHead
                                    key={header.id}
                                    colSpan={header.colSpan}
                                    // Sorting lives in the headers (docs/list-page.md): a sortable
                                    // column tells assistive technology its state. Read from the
                                    // `sorting` prop so React Compiler invalidates when it changes.
                                    aria-sort={
                                        header.column.getCanSort()
                                            ? sortedColumnId ===
                                              header.column.id
                                                ? sortedDirection
                                                : 'none'
                                            : undefined
                                    }
                                    className={
                                        header.column.columnDef.meta
                                            ?.headerClassName
                                    }
                                    {...pinnedCellProps(
                                        header.column,
                                        rightPinnedWidth,
                                    )}
                                >
                                    {header.isPlaceholder
                                        ? null
                                        : flexRender(
                                              header.column.columnDef.header,
                                              header.getContext(),
                                          )}
                                </TableHead>
                            ))}
                        </TableRow>
                    ))}
                </TableHeader>
                <TableBody>
                    {table.getRowModel().rows.length > 0 ? (
                        table.getRowModel().rows.map((row) => {
                            const rowProps = getRowProps?.(row.original);
                            const openRow = onRowClick
                                ? () => onRowClick(row.original)
                                : undefined;

                            function handleRowKey(
                                event: KeyboardEvent<HTMLTableRowElement>,
                            ): void {
                                const isKeyDown = event.type === 'keydown';
                                const handleConsumerKey = isKeyDown
                                    ? rowProps?.onKeyDown
                                    : rowProps?.onKeyUp;
                                handleConsumerKey?.(event);

                                const isSpaceRelease =
                                    !isKeyDown && event.key === ' ';
                                const hasSpacePress =
                                    spacePressedRow.current ===
                                    event.currentTarget;

                                if (isSpaceRelease && hasSpacePress) {
                                    spacePressedRow.current = null;
                                }

                                if (
                                    event.defaultPrevented ||
                                    event.target !== event.currentTarget
                                ) {
                                    return;
                                }

                                // Stop Space from scrolling on press and activate on release.
                                if (isKeyDown && event.key === ' ') {
                                    event.preventDefault();

                                    if (!event.repeat) {
                                        spacePressedRow.current =
                                            event.currentTarget;
                                    }
                                }

                                if (
                                    (isKeyDown &&
                                        event.key === 'Enter' &&
                                        !event.repeat) ||
                                    (isSpaceRelease && hasSpacePress)
                                ) {
                                    openRow?.();
                                }
                            }

                            function handleRowBlur(
                                event: FocusEvent<HTMLTableRowElement>,
                            ): void {
                                if (
                                    spacePressedRow.current ===
                                    event.currentTarget
                                ) {
                                    spacePressedRow.current = null;
                                }

                                rowProps?.onBlur?.(event);
                            }

                            return (
                                <Fragment key={row.id}>
                                    <TableRow
                                        data-state={
                                            row.getIsSelected()
                                                ? 'selected'
                                                : undefined
                                        }
                                        tabIndex={openRow ? 0 : undefined}
                                        aria-keyshortcuts={
                                            openRow ? 'Enter Space' : undefined
                                        }
                                        {...rowProps}
                                        aria-describedby={
                                            openRow
                                                ? [
                                                      rowProps?.[
                                                          'aria-describedby'
                                                      ],
                                                      rowActionHintId,
                                                  ]
                                                      .filter(Boolean)
                                                      .join(' ')
                                                : rowProps?.['aria-describedby']
                                        }
                                        className={cn(
                                            'has-[[data-row-primary-action]]:cursor-pointer',
                                            openRow &&
                                                'cursor-pointer focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
                                            rowProps?.className,
                                        )}
                                        onClick={
                                            openRow ?? handleRowPrimaryAction
                                        }
                                        onKeyDown={
                                            openRow
                                                ? handleRowKey
                                                : rowProps?.onKeyDown
                                        }
                                        onKeyUp={
                                            openRow
                                                ? handleRowKey
                                                : rowProps?.onKeyUp
                                        }
                                        onBlur={
                                            openRow
                                                ? handleRowBlur
                                                : rowProps?.onBlur
                                        }
                                    >
                                        {row.getVisibleCells().map((cell) => {
                                            const meta =
                                                cell.column.columnDef.meta;

                                            return (
                                                <TableCell
                                                    key={cell.id}
                                                    // h-10 is a minimum for table cells: text-only rows
                                                    // reach the shared 41px row (40 + border), like rows
                                                    // with a 24px avatar or icon-sm control.
                                                    className={cn(
                                                        'h-10',
                                                        meta?.cellClassName,
                                                    )}
                                                    onClick={
                                                        meta?.isRowClickIgnored
                                                            ? (event) =>
                                                                  event.stopPropagation()
                                                            : undefined
                                                    }
                                                    {...pinnedCellProps(
                                                        cell.column,
                                                        rightPinnedWidth,
                                                    )}
                                                >
                                                    {flexRender(
                                                        cell.column.columnDef
                                                            .cell,
                                                        cell.getContext(),
                                                    )}
                                                </TableCell>
                                            );
                                        })}
                                    </TableRow>
                                    {row.getIsExpanded() &&
                                    renderExpandedRow ? (
                                        <TableRow className="hover:bg-transparent">
                                            <TableCell
                                                colSpan={
                                                    row.getVisibleCells().length
                                                }
                                            >
                                                {renderExpandedRow(
                                                    row.original,
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ) : null}
                                </Fragment>
                            );
                        })
                    ) : isLoading ? (
                        <DataTableSkeleton
                            table={table}
                            rightPinnedWidth={rightPinnedWidth}
                        />
                    ) : (
                        <DataTableEmptyRow
                            columnCount={columnCount}
                            emptyState={emptyState}
                        />
                    )}
                </TableBody>
            </Table>
        </>
    );
}
