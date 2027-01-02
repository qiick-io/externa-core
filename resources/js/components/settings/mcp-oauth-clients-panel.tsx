import { router, useForm } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import type { FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { examplePlaceholder } from '@/lib/example-placeholder';
import type { LaravelPaginated } from '@/lib/pagination';
import { normalizePaginated } from '@/lib/pagination';

type OAuthClientRow = {
    id: string;
    name: string;
    redirect_hosts: string[];
    is_revoked: boolean;
    has_authorization: boolean;
    created_at: string | null;
};

type BlockedHostRow = {
    id: number;
    host: string;
    created_at: string | null;
};

type Props = {
    clients: LaravelPaginated<OAuthClientRow>;
    blockedHosts: LaravelPaginated<BlockedHostRow>;
    isMcpOAuthEnabled: boolean;
    hasPassportKeys: boolean;
};

/**
 * Admin MCP OAuth client and blocked-host controls, shared by Connected apps
 * (admin tab) and the legacy /settings/mcp-oauth-clients route.
 */
export function McpOAuthClientsPanel({
    clients: clientsProp,
    blockedHosts: blockedHostsProp,
    isMcpOAuthEnabled,
    hasPassportKeys,
}: Props) {
    const { t } = useTranslation();
    const clientsPage = normalizePaginated(clientsProp);
    const blockedHostsPage = normalizePaginated(blockedHostsProp);
    // Bulk block acts on the unused clients of the current page (at most 100 per request).
    const clients = clientsPage.data;
    const blockedHosts = blockedHostsPage.data;
    const blockHostForm = useForm({ host: '' });

    const clientColumns: ColumnDef<OAuthClientRow>[] = [
        {
            id: 'name',
            header: t('mcpOauthClients.columns.name'),
            cell: ({ row }) => (
                <span data-test={`oauth-client-name-${row.original.id}`}>
                    {row.original.name}
                </span>
            ),
        },
        {
            id: 'hosts',
            header: t('mcpOauthClients.columns.hosts'),
            cell: ({ row }) => row.original.redirect_hosts.join(', ') || '—',
        },
        {
            id: 'status',
            header: t('mcpOauthClients.columns.status'),
            cell: ({ row }) =>
                row.original.is_revoked
                    ? t('mcpOauthClients.status.blocked')
                    : row.original.has_authorization
                      ? t('mcpOauthClients.status.authorized')
                      : t('mcpOauthClients.status.unused'),
        },
        {
            id: 'actions',
            size: 120,
            header: t('mcpOauthClients.columns.actions'),
            cell: ({ row }) =>
                row.original.is_revoked ? null : (
                    <Button
                        type="button"
                        variant="destructive"
                        size="sm"
                        data-test={`oauth-client-block-${row.original.id}`}
                        onClick={() =>
                            router.post(
                                `/settings/mcp-oauth-clients/${row.original.id}/block`,
                            )
                        }
                    >
                        {t('mcpOauthClients.blockClient')}
                    </Button>
                ),
        },
    ];

    const blockedHostColumns: ColumnDef<BlockedHostRow>[] = [
        {
            id: 'host',
            header: t('mcpOauthClients.columns.host'),
            cell: ({ row }) => row.original.host,
        },
        {
            id: 'actions',
            size: 120,
            header: t('mcpOauthClients.columns.actions'),
            cell: ({ row }) => (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    data-test={`oauth-host-unblock-${row.original.id}`}
                    onClick={() =>
                        router.delete(
                            `/settings/mcp-oauth-clients/blocked-hosts/${row.original.id}`,
                        )
                    }
                >
                    {t('mcpOauthClients.unblockHost')}
                </Button>
            ),
        },
    ];

    const submitBlockHost = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        blockHostForm.post('/settings/mcp-oauth-clients/blocked-hosts', {
            onSuccess: () => blockHostForm.reset('host'),
        });
    };

    return (
        <div className="space-y-8">
            {!isMcpOAuthEnabled && (
                <Alert>
                    <AlertTitle>
                        {t('mcpOauthClients.disabledTitle')}
                    </AlertTitle>
                    <AlertDescription>
                        {t('mcpOauthClients.disabledDescription')}
                    </AlertDescription>
                </Alert>
            )}
            {isMcpOAuthEnabled && !hasPassportKeys && (
                <Alert variant="destructive">
                    <AlertTitle>
                        {t('mcpOauthClients.missingKeysTitle')}
                    </AlertTitle>
                    <AlertDescription>
                        {t('mcpOauthClients.missingKeysDescription')}
                    </AlertDescription>
                </Alert>
            )}

            <div className="space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-lg font-medium">
                        {t('mcpOauthClients.clientsTitle')}
                    </h2>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-test="oauth-bulk-block-unused"
                            onClick={() => {
                                const unusedIds = clients
                                    .filter(
                                        (client) =>
                                            !client.is_revoked &&
                                            !client.has_authorization,
                                    )
                                    .map((client) => client.id);

                                if (unusedIds.length === 0) {
                                    return;
                                }

                                router.post(
                                    '/settings/mcp-oauth-clients/bulk-block',
                                    { client_ids: unusedIds },
                                );
                            }}
                        >
                            {t('mcpOauthClients.bulkBlock')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-test="oauth-prune-unused"
                            onClick={() =>
                                router.post(
                                    '/settings/mcp-oauth-clients/prune-unused',
                                )
                            }
                        >
                            {t('mcpOauthClients.pruneUnused')}
                        </Button>
                    </div>
                </div>
                <DataTable
                    columns={clientColumns}
                    columnPinning={{
                        left: ['name'],
                        right: ['actions'],
                    }}
                    data={clients}
                    pagination={clientsPage}
                    getRowId={(client) => client.id}
                    emptyState={
                        <span className="text-muted-foreground">
                            {t('mcpOauthClients.emptyClients')}
                        </span>
                    }
                />
            </div>

            <div className="space-y-4">
                <h2 className="text-lg font-medium">
                    {t('mcpOauthClients.blockedHostsTitle')}
                </h2>
                <form
                    onSubmit={submitBlockHost}
                    className="flex flex-wrap items-end gap-3"
                    noValidate
                >
                    <Field
                        className="min-w-56 flex-1"
                        data-invalid={
                            blockHostForm.errors.host ? true : undefined
                        }
                    >
                        <FieldLabel htmlFor="blocked-host">
                            {t('mcpOauthClients.hostLabel')}
                        </FieldLabel>
                        <Input
                            id="blocked-host"
                            value={blockHostForm.data.host}
                            onChange={(event) =>
                                blockHostForm.setData(
                                    'host',
                                    event.target.value,
                                )
                            }
                            placeholder={examplePlaceholder('claude.ai')}
                            autoComplete="off"
                        />
                        <FieldError>{blockHostForm.errors.host}</FieldError>
                    </Field>
                    <Button type="submit" disabled={blockHostForm.processing}>
                        {t('mcpOauthClients.blockHost')}
                    </Button>
                </form>
                <DataTable
                    columns={blockedHostColumns}
                    columnPinning={{
                        left: ['host'],
                        right: ['actions'],
                    }}
                    data={blockedHosts}
                    pagination={blockedHostsPage}
                    getRowId={(blockedHost) => String(blockedHost.id)}
                    emptyState={
                        <span className="text-muted-foreground">
                            {t('mcpOauthClients.emptyBlockedHosts')}
                        </span>
                    }
                />
            </div>
        </div>
    );
}
