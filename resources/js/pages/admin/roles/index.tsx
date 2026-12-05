import { Head, Link, router, usePage } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { Copy, Pencil, Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import { edit as editProfile } from '@/routes/profile';
import rolesRoutes from '@/routes/roles';
import type { AdminRoleRow, BreadcrumbItem, Paginated } from '@/types';

const ROLE_COLUMN_PINNING = { left: ['name'], right: ['actions'] };

/** Keep the role name legible when its identity column is pinned. */
function RoleNameCell({ role }: { role: AdminRoleRow }) {
    const { t } = useTranslation();

    return (
        <span className="flex items-center gap-2">
            <span className="truncate" title={role.name}>
                {role.name}
            </span>
            {role.is_system && (
                <Badge variant="muted">{t('roles.systemBadge')}</Badge>
            )}
        </span>
    );
}

/**
 * Admin roles list with permissions overview and icon row actions.
 */
export default function AdminRolesIndex({
    roles: rolesProp,
}: {
    roles: LaravelPaginated<AdminRoleRow> | Paginated<AdminRoleRow>;
}) {
    const { t } = useTranslation();
    const { can } = useCan();
    const page = usePage();
    const roles = normalizePaginated(rolesProp);
    const rows = roles.data;
    const [pendingRoleId, setPendingRoleId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [duplicateRoleId, setDuplicateRoleId] = useState<number | null>(null);
    const [duplicateName, setDuplicateName] = useState('');
    const [duplicating, setDuplicating] = useState(false);
    const [duplicateError, setDuplicateError] = useState<string | null>(null);

    const pendingRole = rows.find((role) => role.id === pendingRoleId);
    const duplicateRole = rows.find((role) => role.id === duplicateRoleId);
    const pageErrors = page.props.errors as Record<string, string> | undefined;

    const [previousDuplicateState, setPreviousDuplicateState] = useState({
        duplicateRoleId,
        pageErrors,
    });

    // Show a failed duplicate's validation error during render (React's
    // "adjust state on prop change" pattern).
    if (
        previousDuplicateState.duplicateRoleId !== duplicateRoleId ||
        previousDuplicateState.pageErrors !== pageErrors
    ) {
        setPreviousDuplicateState({ duplicateRoleId, pageErrors });

        if (duplicateRoleId !== null && pageErrors?.name) {
            setDuplicateError(pageErrors.name);
            setDuplicating(false);
        }
    }

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('settings.layout.title'),
                href: editProfile(),
            },
            {
                title: t('settings.layout.roles'),
                href: rolesRoutes.index.url(),
            },
        ],
        [t],
    );

    const canDuplicateRole = (role: AdminRoleRow): boolean =>
        can(PermissionEnum.CanCreateRoles) &&
        !role.is_system &&
        role.name !== 'super-admin';

    const openDuplicateDialog = (role: AdminRoleRow): void => {
        setDuplicateRoleId(role.id);
        setDuplicateName(`${role.name}-copy`);
        setDuplicateError(null);
    };

    const submitDuplicate = (): void => {
        if (duplicateRoleId === null) {
            return;
        }

        const trimmed = duplicateName.trim();

        if (trimmed === '') {
            setDuplicateError(t('roles.duplicate.name'));

            return;
        }

        setDuplicating(true);
        setDuplicateError(null);

        router.post(
            rolesRoutes.duplicate.url(duplicateRoleId),
            { name: trimmed },
            {
                preserveScroll: true,
                onFinish: () => setDuplicating(false),
                onSuccess: () => {
                    setDuplicateRoleId(null);
                    setDuplicateName('');
                },
                onError: (errors) => {
                    setDuplicateError(
                        typeof errors.name === 'string'
                            ? errors.name
                            : t('roles.duplicate.name'),
                    );
                },
            },
        );
    };

    const columns: ColumnDef<AdminRoleRow>[] = [
        {
            id: 'name',
            header: t('roles.columns.name'),
            meta: { cellClassName: 'font-medium' },
            cell: ({ row }) => <RoleNameCell role={row.original} />,
        },
        {
            id: 'permissions',
            header: t('roles.columns.permissions'),
            meta: {
                headerClassName: 'text-right',
                cellClassName: 'text-right text-muted-foreground tabular-nums',
            },
            cell: ({ row }) => row.original.permissions_count ?? '—',
        },
        {
            id: 'actions',
            size: 100,
            header: t('roles.columns.actions'),
            meta: {
                headerClassName: 'text-right',
                cellClassName: 'text-right',
            },
            cell: ({ row }) => {
                const role = row.original;

                return (
                    <ButtonGroup
                        aria-label={t('roles.columns.actions')}
                        className="ml-auto"
                    >
                        {can(PermissionEnum.CanEditRoles) && (
                            <HeaderIconButton
                                variant="outline"
                                size="icon-sm"
                                label={t('roles.actions.edit')}
                                asChild
                            >
                                <Link href={rolesRoutes.edit.url(role.id)}>
                                    <Pencil className="size-3.5" />
                                </Link>
                            </HeaderIconButton>
                        )}
                        {canDuplicateRole(role) && (
                            <HeaderIconButton
                                type="button"
                                variant="outline"
                                size="icon-sm"
                                label={t('roles.actions.duplicate')}
                                onClick={() => openDuplicateDialog(role)}
                            >
                                <Copy className="size-3.5" />
                            </HeaderIconButton>
                        )}
                        {can(PermissionEnum.CanDeleteRoles) &&
                            !role.is_system &&
                            role.name !== 'super-admin' && (
                                <HeaderIconButton
                                    type="button"
                                    variant="outline"
                                    size="icon-sm"
                                    className="text-destructive hover:text-destructive"
                                    label={t('roles.actions.delete')}
                                    onClick={() => setPendingRoleId(role.id)}
                                >
                                    <Trash2 className="size-3.5" />
                                </HeaderIconButton>
                            )}
                    </ButtonGroup>
                );
            },
        },
    ];

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                can(PermissionEnum.CanCreateRoles) ? (
                    <Button asChild>
                        <Link href={rolesRoutes.create.url()}>
                            <Plus className="mr-1 size-4" />
                            {t('roles.actions.newRole')}
                        </Link>
                    </Button>
                ) : undefined
            }
        >
            <Head title={t('settings.layout.roles')} />

            <SettingsLayout wide>
                <PageLayout className="p-0">
                    <DataTable
                        columns={columns}
                        columnPinning={ROLE_COLUMN_PINNING}
                        data={rows}
                        getRowId={(role) => String(role.id)}
                        pagination={roles}
                        emptyState={
                            <span className="text-muted-foreground">
                                {t('roles.empty')}
                            </span>
                        }
                    />
                </PageLayout>
            </SettingsLayout>

            <ConfirmDestructiveDialog
                open={pendingRoleId !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingRoleId(null);
                    }
                }}
                title={
                    pendingRole
                        ? t('roles.deleteTitle', { name: pendingRole.name })
                        : t('roles.deleteFallback')
                }
                description={t('roles.deleteDescription')}
                confirming={deleting}
                onConfirm={() => {
                    if (pendingRoleId === null) {
                        return;
                    }

                    setDeleting(true);
                    router.delete(rolesRoutes.destroy.url(pendingRoleId), {
                        preserveScroll: true,
                        onFinish: () => setDeleting(false),
                        onSuccess: () => setPendingRoleId(null),
                        onError: () => setPendingRoleId(null),
                    });
                }}
            />

            <Dialog
                open={duplicateRoleId !== null}
                onOpenChange={(open) => {
                    if (!open && !duplicating) {
                        setDuplicateRoleId(null);
                        setDuplicateName('');
                        setDuplicateError(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('roles.duplicate.title')}</DialogTitle>
                        <DialogDescription>
                            {duplicateRole
                                ? t('roles.duplicate.description', {
                                      name: duplicateRole.name,
                                  })
                                : null}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="role-duplicate-name">
                            {t('roles.duplicate.name')}
                        </Label>
                        <Input
                            id="role-duplicate-name"
                            value={duplicateName}
                            // oxlint-disable-next-line jsx-a11y/no-autofocus -- focus primary field when surface opens
                            autoFocus
                            disabled={duplicating}
                            onChange={(event) =>
                                setDuplicateName(event.target.value)
                            }
                            onKeyDown={(event) => {
                                if (event.nativeEvent.isComposing) {
                                    return;
                                }

                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    submitDuplicate();
                                }
                            }}
                        />
                        {duplicateError ? (
                            <p className="text-sm text-destructive">
                                {duplicateError}
                            </p>
                        ) : null}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={duplicating}
                            onClick={() => {
                                setDuplicateRoleId(null);
                                setDuplicateName('');
                                setDuplicateError(null);
                            }}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button
                            type="button"
                            disabled={duplicating}
                            onClick={submitDuplicate}
                        >
                            {duplicating
                                ? t('roles.duplicate.duplicating')
                                : t('roles.duplicate.submit')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
