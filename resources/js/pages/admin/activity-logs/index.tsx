import { Head, router } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { ChevronDown, Download, FileJson, FileSpreadsheet } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    dataTableExpandColumn,
} from '@/components/admin/data-table';
import { FilterBar } from '@/components/admin/filter-bar';
import { TableCellLine } from '@/components/admin/table-cell-line';
import { TruncatedText } from '@/components/admin/truncated-text';
import { AskAiButton } from '@/components/ai/ask-ai-button';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import AppLayout from '@/layouts/app-layout';
import { seedActivityLogPrompt } from '@/lib/ai-open';
import { filterValuesToParams } from '@/lib/filter-bar';
import type {
    FilterDefinition,
    FilterRangeValue,
    FilterValues,
} from '@/lib/filter-bar';
import { formatDateTime } from '@/lib/format';
import { downloadWithIdentity } from '@/lib/identity-confirmation';
import { listPerPageQuery, normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import { toast } from '@/lib/toast';
import activityLogsRoutes from '@/routes/activity-logs';
import type {
    AdminActivityLogRow,
    AdminUserRow,
    BreadcrumbItem,
    Paginated,
} from '@/types';

type Filters = {
    search?: string;
    user_ids?: number[];
    user_id?: number | null;
    event?: string;
    log_name?: string;
    date_from?: string;
    date_to?: string;
};

function resolveInitialUserIds(filters: Filters): number[] {
    if (Array.isArray(filters.user_ids) && filters.user_ids.length > 0) {
        return filters.user_ids.map(Number).filter((id) => id > 0);
    }

    if (filters.user_id) {
        return [Number(filters.user_id)];
    }

    return [];
}

/**
 * Searchable activity log for administrators.
 */
export default function AdminActivityLogsIndex({
    activityLogs: activityLogsProp,
    users: usersProp,
    events = [],
    logNames = ['default', 'auth', 'ai', 'chat', 'settings'],
    filters = {},
    exportRowLimit = 10000,
}: {
    activityLogs:
        | LaravelPaginated<AdminActivityLogRow>
        | Paginated<AdminActivityLogRow>;
    users: Array<
        Pick<AdminUserRow, 'id' | 'first_name' | 'last_name' | 'email'>
    >;
    events?: string[];
    logNames?: string[];
    filters?: Filters;
    exportRowLimit?: number;
}) {
    const { t } = useTranslation();
    const activityLogs = normalizePaginated(activityLogsProp);
    const users = useMemo(() => usersProp ?? [], [usersProp]);
    const [search, setSearch] = useState(filters.search ?? '');
    const [userIds, setUserIds] = useState<number[]>(() =>
        resolveInitialUserIds(filters),
    );
    const [event, setEvent] = useState(filters.event ?? '');
    const [logName, setLogName] = useState(filters.log_name ?? '');
    const [dateFrom, setDateFrom] = useState(filters.date_from ?? '');
    const [dateTo, setDateTo] = useState(filters.date_to ?? '');

    const eventLabel = (eventName: string | null | undefined): string => {
        if (!eventName) {
            return '—';
        }

        return t(`activityLog.events.${eventName}`, {
            defaultValue: eventName,
        });
    };
    const logNameLabel = (name: string): string =>
        t(`activityLog.logs.${name}`, { defaultValue: name });

    const filterDefinitions: FilterDefinition[] = [
        {
            key: 'user',
            param: 'user_ids',
            label: t('activityLog.columns.user'),
            type: 'user',
            options: users.map((user) => ({
                value: String(user.id),
                label:
                    [user.first_name, user.last_name]
                        .filter(Boolean)
                        .join(' ') || user.email,
            })),
        },
        {
            key: 'event',
            label: t('activityLog.columns.action'),
            type: 'select',
            options: events.map((eventName) => ({
                value: eventName,
                label: eventLabel(eventName),
            })),
        },
        {
            key: 'log',
            param: 'log_name',
            label: t('activityLog.logName'),
            type: 'select',
            options: logNames.map((name) => ({
                value: name,
                label: logNameLabel(name),
            })),
        },
        {
            key: 'date',
            label: t('activityLog.dateRange'),
            type: 'dateRange',
        },
    ];
    const filterValues: FilterValues = {
        user: userIds.map(String),
        event: event || undefined,
        log: logName || undefined,
        date: { from: dateFrom, to: dateTo },
    };

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('activityLog.title'),
                href: activityLogsRoutes.index.url(),
            },
        ],
        [t],
    );

    const visit = useCallback(
        (overrides: Partial<Filters> = {}) => {
            const nextUserIds =
                overrides.user_ids !== undefined ? overrides.user_ids : userIds;
            const nextSearch =
                overrides.search !== undefined ? overrides.search : search;
            const nextEvent =
                overrides.event !== undefined ? overrides.event : event;
            const nextLogName =
                overrides.log_name !== undefined ? overrides.log_name : logName;
            const nextDateFrom =
                overrides.date_from !== undefined
                    ? overrides.date_from
                    : dateFrom;
            const nextDateTo =
                overrides.date_to !== undefined ? overrides.date_to : dateTo;

            router.get(
                activityLogsRoutes.index.url({
                    query: {
                        search: nextSearch || undefined,
                        user_ids:
                            nextUserIds && nextUserIds.length > 0
                                ? nextUserIds
                                : undefined,
                        event: nextEvent || undefined,
                        log_name: nextLogName || undefined,
                        date_from: nextDateFrom || undefined,
                        date_to: nextDateTo || undefined,
                        per_page: listPerPageQuery(activityLogs.per_page),
                    },
                }),
                {},
                { preserveState: true, preserveScroll: true },
            );
        },
        [
            search,
            userIds,
            event,
            logName,
            dateFrom,
            dateTo,
            activityLogs.per_page,
        ],
    );

    const exportHref = useCallback(
        (format: 'csv' | 'json') =>
            activityLogsRoutes.export.url({
                query: {
                    format,
                    search: search || undefined,
                    user_ids:
                        userIds && userIds.length > 0
                            ? userIds.join(',')
                            : undefined,
                    event: event || undefined,
                    log_name: logName || undefined,
                    date:
                        dateFrom || dateTo
                            ? `${dateFrom}..${dateTo}`
                            : undefined,
                },
            }),
        [search, userIds, event, logName, dateFrom, dateTo],
    );

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || undefined });
        },
        [visit],
    );

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const visitFilters = useFilterBarVisit({
        only: ['activityLogs', 'filters'],
    });
    const applyFilterValues = (next: FilterValues): void => {
        const date = next.date as FilterRangeValue | undefined;

        setUserIds(((next.user as string[] | undefined) ?? []).map(Number));
        setEvent((next.event as string | undefined) ?? '');
        setLogName((next.log as string | undefined) ?? '');
        setDateFrom(date?.from ?? '');
        setDateTo(date?.to ?? '');
        visitFilters(filterValuesToParams(filterDefinitions, next));
    };

    const formatDate = (value: string): string => formatDateTime(value);

    const renderChanges = (row: AdminActivityLogRow): string => {
        const hasChanges = row.changes && Object.keys(row.changes).length > 0;
        const meta = row.properties?.meta ?? {};
        const hasMeta = Object.keys(meta).length > 0;

        if (!hasChanges && !hasMeta) {
            return t('activityLog.noChanges');
        }

        if (hasChanges && hasMeta) {
            return JSON.stringify({ changes: row.changes, meta }, null, 2);
        }

        return JSON.stringify(hasChanges ? row.changes : meta, null, 2);
    };

    const columns: ColumnDef<AdminActivityLogRow>[] = [
        {
            ...dataTableExpandColumn<AdminActivityLogRow>({
                expandLabel: t('activityLog.expand'),
                collapseLabel: t('activityLog.collapse'),
            }),
            header: () => (
                <span className="sr-only">
                    {t('activityLog.columns.details')}
                </span>
            ),
        } as ColumnDef<AdminActivityLogRow>,
        {
            id: 'date',
            header: t('activityLog.columns.date'),
            meta: { cellClassName: 'text-sm whitespace-nowrap tabular-nums' },
            cell: ({ row }) => formatDate(row.original.created_at),
        },
        {
            id: 'user',
            header: t('activityLog.columns.user'),
            cell: ({ row }) =>
                row.original.causer ? (
                    <TableCellLine
                        className="max-w-56 text-sm"
                        primary={row.original.causer.name}
                        secondary={row.original.causer.email}
                    />
                ) : (
                    <span className="text-sm text-muted-foreground">
                        {t('activityLog.system')}
                    </span>
                ),
        },
        {
            id: 'action',
            header: t('activityLog.columns.action'),
            cell: ({ row }) => (
                <Badge variant="secondary">
                    {eventLabel(row.original.event)}
                </Badge>
            ),
        },
        {
            id: 'description',
            header: t('activityLog.columns.description'),
            meta: { cellClassName: 'max-w-xs text-sm' },
            cell: ({ row }) => (
                <TruncatedText
                    text={
                        row.original.description === row.original.event
                            ? eventLabel(row.original.event)
                            : row.original.description || '—'
                    }
                />
            ),
        },
        {
            id: 'subject',
            header: t('activityLog.columns.subject'),
            meta: { cellClassName: 'max-w-xs text-sm' },
            cell: ({ row }) => (
                <TruncatedText
                    text={
                        row.original.subject
                            ? `${row.original.subject.type} ${row.original.subject.label}`
                            : '—'
                    }
                />
            ),
        },
        {
            id: 'actions',
            header: t('activityLog.columns.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
            },
            cell: ({ row }) => (
                <AskAiButton
                    prompt={seedActivityLogPrompt({
                        id: row.original.id,
                        description: row.original.description,
                        event: row.original.event,
                    })}
                />
            ),
        },
    ];

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button type="button" variant="outline">
                            <Download aria-hidden="true" />
                            {t('common.export')}
                            <ChevronDown aria-hidden="true" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="max-w-64">
                        <DropdownMenuLabel className="text-xs font-normal text-muted-foreground">
                            {t('activityLog.exportHint', {
                                limit: exportRowLimit,
                            })}
                        </DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            onSelect={() => {
                                void downloadWithIdentity(
                                    exportHref('json'),
                                    'activity-log.json',
                                ).catch(() =>
                                    toast.error(t('activityLog.exportFailed')),
                                );
                            }}
                        >
                            <FileJson aria-hidden="true" />
                            {t('activityLog.exportJson')}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            onSelect={() => {
                                void downloadWithIdentity(
                                    exportHref('csv'),
                                    'activity-log.csv',
                                ).catch(() =>
                                    toast.error(t('activityLog.exportFailed')),
                                );
                            }}
                        >
                            <FileSpreadsheet aria-hidden="true" />
                            {t('activityLog.exportCsv')}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            }
        >
            <Head title={t('activityLog.title')} />

            <PageLayout
                filters={
                    <FilterBar
                        search={search}
                        onSearchChange={setSearch}
                        searchPlaceholder={t('activityLog.searchPlaceholder')}
                        filters={filterDefinitions}
                        values={filterValues}
                        onValuesChange={applyFilterValues}
                        // Clear all: the local filter state and the search back to empty, then ONE visit with it.
                        onClearAll={() => {
                            setSearch('');
                            setUserIds([]);
                            setEvent('');
                            setLogName('');
                            setDateFrom('');
                            setDateTo('');
                            visit({
                                search: '',
                                user_ids: [],
                                event: '',
                                log_name: '',
                                date_from: '',
                                date_to: '',
                            });
                        }}
                    />
                }
            >
                <DataTable
                    columns={columns}
                    data={activityLogs.data ?? []}
                    getRowId={(row) => String(row.id)}
                    pagination={activityLogs}
                    renderExpandedRow={(row) => (
                        <div className="space-y-3 py-2">
                            <div className="grid gap-2 text-sm sm:grid-cols-2">
                                <div>
                                    <span className="text-muted-foreground">
                                        {t('activityLog.logName')}:
                                    </span>{' '}
                                    {logNameLabel(row.log_name ?? 'default')}
                                </div>
                                <div>
                                    <span className="text-muted-foreground">
                                        {t('activityLog.ip')}:
                                    </span>{' '}
                                    {row.properties.ip ?? '—'}
                                </div>
                            </div>
                            <pre className="overflow-x-auto rounded-md bg-muted p-3 text-xs">
                                {renderChanges(row)}
                            </pre>
                        </div>
                    )}
                    emptyState={
                        <span className="text-muted-foreground">
                            {t('activityLog.empty')}
                        </span>
                    }
                />
            </PageLayout>
        </AppLayout>
    );
}
