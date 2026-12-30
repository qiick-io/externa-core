import type { ColumnDef } from '@tanstack/react-table';
import { RotateCw, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTableRowActions } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import type { ApiKeyEffectiveAccessData } from '@/components/api-keys/api-key-effective-access';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { Badge } from '@/components/ui/badge';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { apiKeyStatus } from '@/lib/api-key-scopes';
import type { ApiKeyStatus } from '@/lib/api-key-scopes';
import type { RecordId } from '@/lib/record-id';

/**
 * The baseline columns a key row shows (docs/api-keys.md), as the API returns them. An app
 * row type with more fields (owner, tenancy) extends it and keeps them in its own columns.
 */
export type ApiKeyListRow = {
    id: RecordId;
    name: string;
    key_prefix: string;
    scopes: string[];
    effective_access?: ApiKeyEffectiveAccessData;
    expires_at: string | null;
    last_used_at: string | null;
    revoked_at: string | null;
};

const STATUS_BADGE_VARIANTS = {
    active: 'success',
    expired: 'warning',
    revoked: 'muted',
} as const satisfies Record<ApiKeyStatus, string>;

/** Scope labels preserve the resource and action vocabulary issued by the server. */
export function apiKeyScopeLabel(scope: string): string {
    return scope.replace(':', ': ');
}

/** Bound the Permissions cell to one line, with the remaining scopes available on focus. */
function ApiKeyScopeBadges({ scopes }: { scopes: string[] }) {
    const { t } = useTranslation();
    const visibleScopes = scopes.slice(0, 2);
    const overflowCount = scopes.length - visibleScopes.length;

    if (scopes.length === 0) {
        return (
            <span className="text-muted-foreground">
                {t('apiKeys.list.noPermissions')}
            </span>
        );
    }

    return (
        <div className="flex items-center gap-1 whitespace-nowrap">
            {visibleScopes.map((scope) => (
                <Badge key={scope} variant="outline">
                    {apiKeyScopeLabel(scope)}
                </Badge>
            ))}
            {overflowCount > 0 && (
                <Tooltip>
                    <TooltipTrigger asChild>
                        <button
                            type="button"
                            aria-label={t('apiKeys.list.morePermissions', {
                                count: overflowCount,
                            })}
                            className="inline-flex rounded-full focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                            onClick={(event) => event.stopPropagation()}
                        >
                            <Badge variant="secondary">+{overflowCount}</Badge>
                        </button>
                    </TooltipTrigger>
                    <TooltipContent className="max-w-sm wrap-break-word">
                        {scopes
                            .slice(visibleScopes.length)
                            .map(apiKeyScopeLabel)
                            .join(', ')}
                    </TooltipContent>
                </Tooltip>
            )}
        </div>
    );
}

/** Last-used and expiry timestamps use the same local display in the list and the detail. */
export function apiKeyTimestampFormatter(language: string, timeZone: string) {
    const dateTimeFormat = new Intl.DateTimeFormat(language, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone,
    });

    return (isoDate: string | null, emptyLabel: string) =>
        isoDate === null
            ? emptyLabel
            : dateTimeFormat.format(new Date(isoDate));
}

/** Active / Expired / Revoked, in the status colours of the list pattern. */
export function ApiKeyStatusBadge({ status }: { status: ApiKeyStatus }) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_BADGE_VARIANTS[status]}>
            {t(`apiKeys.status.${status}`)}
        </Badge>
    );
}

type ApiKeyRowActionsProps = {
    keyName: string;
    status: ApiKeyStatus;
    /** Omit when the product does not rotate from this screen. */
    onRotate?: () => void;
    onRevoke: () => void;
};

/**
 * The row actions of the list pattern: ghost 24px icon buttons, Revoke last in the
 * destructive colour. Only an active key rotates; a revoked key has nothing left to do.
 */
function ApiKeyRowActions({
    keyName,
    status,
    onRotate,
    onRevoke,
}: ApiKeyRowActionsProps) {
    const { t } = useTranslation();

    if (status === 'revoked') {
        return null;
    }

    return (
        <DataTableRowActions label={t('apiKeys.list.actions')}>
            {onRotate && status === 'active' ? (
                <HeaderIconButton
                    size="icon-sm"
                    label={t('apiKeys.list.rotate', { name: keyName })}
                    data-test="api-key-rotate"
                    onClick={onRotate}
                >
                    <RotateCw className="size-3.5" />
                </HeaderIconButton>
            ) : null}
            <HeaderIconButton
                size="icon-sm"
                className="text-destructive hover:text-destructive"
                label={t('apiKeys.list.revoke', { name: keyName })}
                data-test="api-key-revoke"
                onClick={onRevoke}
            >
                <Trash2 className="size-3.5" />
            </HeaderIconButton>
        </DataTableRowActions>
    );
}

export type UseApiKeyColumnsOptions<Row extends ApiKeyListRow> = {
    onRotate?: (row: Row) => void;
    canRotate?: (row: Row) => boolean;
    onRevoke: (row: Row) => void;
    /** The moment the status is judged against; defaults to when the list opens. */
    now?: Date;
    /**
     * IANA zone for last-used and expires (the signed-in user's zone). Required
     * so the shared list never falls back to the browser zone alone.
     */
    timeZone: string;
};

/**
 * The `DataTable` columns of the key list: name, key prefix, permissions, last used,
 * expires, status and the row actions, in that order. The app splices its own columns in
 * (an owner before the status, say) and passes the result to `DataTable`.
 *
 * @returns `ColumnDef`s for any row type that carries the baseline columns
 */
export function useApiKeyColumns<Row extends ApiKeyListRow>({
    canRotate,
    onRotate,
    onRevoke,
    now,
    timeZone,
}: UseApiKeyColumnsOptions<Row>): ColumnDef<Row>[] {
    const { t, i18n } = useTranslation();
    const [openedAt] = useState(() => new Date());

    return useMemo(() => {
        const judgedAt = now ?? openedAt;
        const formatTimestamp = apiKeyTimestampFormatter(
            i18n.language,
            timeZone,
        );

        return [
            {
                id: 'name',
                header: t('apiKeys.list.name'),
                meta: { cellClassName: 'font-medium' },
                cell: ({ row }) => (
                    <span className="block truncate" title={row.original.name}>
                        {row.original.name}
                    </span>
                ),
            },
            {
                id: 'key_prefix',
                header: t('apiKeys.list.key'),
                meta: { cellClassName: 'font-mono text-xs' },
                cell: ({ row }) => `${row.original.key_prefix}…`,
            },
            {
                id: 'scopes',
                header: t('apiKeys.list.permissions'),
                cell: ({ row }) => (
                    <ApiKeyScopeBadges scopes={row.original.scopes} />
                ),
            },
            {
                id: 'last_used_at',
                header: t('apiKeys.list.lastUsed'),
                meta: { cellClassName: 'text-muted-foreground' },
                cell: ({ row }) =>
                    formatTimestamp(
                        row.original.last_used_at,
                        t('apiKeys.list.neverUsed'),
                    ),
            },
            {
                id: 'expires_at',
                header: t('apiKeys.list.expires'),
                meta: { cellClassName: 'text-muted-foreground' },
                cell: ({ row }) =>
                    formatTimestamp(
                        row.original.expires_at,
                        t('apiKeys.list.never'),
                    ),
            },
            {
                id: 'status',
                header: t('apiKeys.list.status'),
                cell: ({ row }) => (
                    <ApiKeyStatusBadge
                        status={apiKeyStatus(row.original, judgedAt)}
                    />
                ),
            },
            {
                id: 'actions',
                // Reserve the space for two 24px buttons, their gap and cell padding.
                size: 72,
                header: t('apiKeys.list.actions'),
                meta: {
                    headerClassName: 'w-[1%] text-right',
                    cellClassName: 'text-right',
                    isRowClickIgnored: true,
                },
                cell: ({ row }) => (
                    <ApiKeyRowActions
                        keyName={row.original.name}
                        status={apiKeyStatus(row.original, judgedAt)}
                        onRotate={
                            onRotate && (canRotate?.(row.original) ?? true)
                                ? () => onRotate(row.original)
                                : undefined
                        }
                        onRevoke={() => onRevoke(row.original)}
                    />
                ),
            },
        ];
    }, [
        t,
        i18n.language,
        now,
        openedAt,
        canRotate,
        onRotate,
        onRevoke,
        timeZone,
    ]);
}

export type ApiKeyRevokeDialogProps = {
    /** The name of the key about to be revoked; the dialog is open while it is set. */
    keyName: string | null;
    onOpenChange: (open: boolean) => void;
    onConfirm: () => void;
    isRevoking?: boolean;
};

/**
 * The revoke confirmation (docs/destructive-actions.md): revocation is immediate and cannot
 * be undone, but the row stays for the audit trail, so a typed confirmation is not needed.
 */
export function ApiKeyRevokeDialog({
    keyName,
    onOpenChange,
    onConfirm,
    isRevoking = false,
}: ApiKeyRevokeDialogProps) {
    const { t } = useTranslation();

    return (
        <ConfirmDestructiveDialog
            open={keyName !== null}
            onOpenChange={onOpenChange}
            title={t('apiKeys.revoke.title', { name: keyName ?? '' })}
            description={t('apiKeys.revoke.description')}
            confirmLabel={t('apiKeys.revoke.confirm')}
            confirming={isRevoking}
            onConfirm={onConfirm}
        />
    );
}
