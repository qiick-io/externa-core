import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { PageLayout } from '@/components/layout/page-layout';
import type { TablePaginationState } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';

type RoleRow = {
    id: string;
    name: string;
    permissionsCount: number;
    isSystem?: boolean;
};

type RolesPageProps = {
    roles: RoleRow[];
    toolbar: ReactNode;
    rowActions: (role: RoleRow) => ReactNode;
    pagination?: TablePaginationState;
};

/** Shared Roles list within Access settings, with actions supplied by the product policy. */
export function RolesPage({
    roles,
    toolbar,
    rowActions,
    pagination,
}: RolesPageProps) {
    const { t, i18n } = useTranslation();
    const numberFormatter = new Intl.NumberFormat(i18n.language);
    const columns: ColumnDef<RoleRow>[] = [
        {
            id: 'name',
            header: t('rolesPage.name'),
            meta: {
                headerClassName: 'min-w-32',
                cellClassName: 'min-w-32',
            },
            cell: ({ row }) => (
                <span className="flex items-center gap-2 font-medium">
                    <span className="truncate" title={row.original.name}>
                        {row.original.name}
                    </span>
                    {row.original.isSystem && (
                        <Badge variant="muted" className="shrink-0">
                            {t('rolesPage.system')}
                        </Badge>
                    )}
                </span>
            ),
        },
        {
            id: 'permissions',
            header: t('rolesPage.permissions'),
            cell: ({ row }) =>
                numberFormatter.format(row.original.permissionsCount),
        },
        {
            id: 'actions',
            header: t('rolesPage.actions'),
            meta: { headerClassName: 'w-px text-right' },
            cell: ({ row }) => rowActions(row.original),
        },
    ];

    return (
        <PageLayout filters={toolbar}>
            <DataTable
                columns={columns}
                data={roles}
                getRowId={(role) => role.id}
                pagination={pagination}
            />
        </PageLayout>
    );
}
