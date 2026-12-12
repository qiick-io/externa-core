import { Head, router, usePage } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import type { TFunction } from 'i18next';
import { ArrowRightLeft, KeyRound, UserRoundCog } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { MouseEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { ApiKeyCreateDialog } from '@/components/admin/api-key-create-dialog';
import { ApiKeyLegacyMcpConvertDialog } from '@/components/admin/api-key-legacy-mcp-convert-dialog';
import { ApiKeyServiceReplacementDialog } from '@/components/admin/api-key-service-replacement-dialog';
import type { LegacyApiKeyService } from '@/components/admin/api-key-service-replacement-dialog';
import { DataTable } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    ApiKeyRevokeDialog,
    useApiKeyColumns,
} from '@/components/api-keys/api-key-list-row';
import type { ApiKeyListRow } from '@/components/api-keys/api-key-list-row';
import { ApiKeyDetailDrawer } from '@/components/api-keys/api-key-detail-drawer';
import { ApiKeySecretDialog } from '@/components/api-keys/api-key-secret-dialog';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { isDatePickerTimeZone } from '@/lib/date-picker';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import apiKeysRoutes from '@/routes/api-keys';
import { edit as editProfile } from '@/routes/profile';
import type { Paginated } from '@/types';

type ApiKeyRow = ApiKeyListRow & {
    id: number;
    role: { id: number; name: string } | null;
    owner: { id: number; name: string } | null;
    is_owner_unverified: boolean;
    legacy_service: LegacyApiKeyService | null;
    is_legacy_mcp_only: boolean;
    collection_slugs: string[] | null;
};

type ApiKeyIssuanceFlash = {
    plain_text_api_key?: string | null;
    api_key_issuance?: {
        name: string;
        reason: 'created' | 'rotated';
        previous_secret_valid_until?: string | null;
    } | null;
};

/** Columns that identify the assigned role, owner and legacy service scope in Externa. */
function apiKeyProductColumns(t: TFunction): ColumnDef<ApiKeyRow>[] {
    return [
        {
            id: 'role',
            header: t('apiKeys.form.role'),
            cell: ({ row }) => row.original.role?.name ?? '—',
        },
        {
            id: 'owner',
            header: t('settings.apiKeys.owner'),
            cell: ({ row }) => (
                <div className="flex flex-col items-start gap-1">
                    <span>
                        {row.original.legacy_service?.responsible_name ??
                            row.original.owner?.name ??
                            '—'}
                    </span>
                    {row.original.is_owner_unverified && (
                        <Badge variant="warning">
                            {t('settings.apiKeys.ownerUnverified')}
                        </Badge>
                    )}
                </div>
            ),
        },
        {
            id: 'collection_slugs',
            header: t('settings.apiKeys.collectionAllowlist'),
            cell: ({ row }) => row.original.collection_slugs?.join(', ') || '—',
        },
        {
            id: 'imported',
            header: t('settings.apiKeys.service.source'),
            cell: ({ row }) => {
                const service = row.original.legacy_service;

                if (row.original.is_legacy_mcp_only) {
                    return (
                        <Badge
                            variant="muted"
                            title={t('settings.apiKeys.legacyMcp.help')}
                        >
                            {t('settings.apiKeys.legacyMcp.badge')}
                        </Badge>
                    );
                }

                return service ? (
                    <div className="flex flex-col items-start gap-1">
                        <Badge
                            variant={
                                service.requires_responsible_admin
                                    ? 'warning'
                                    : 'muted'
                            }
                        >
                            {t('settings.apiKeys.service.imported')}
                        </Badge>
                        {service.requires_responsible_admin && (
                            <span className="text-sm text-muted-foreground">
                                {t('settings.apiKeys.service.assignOrReissue')}
                            </span>
                        )}
                    </div>
                ) : null;
            },
        },
    ];
}

/** Manage organisation-issued CMS keys and preserve imported-key repair. */
export default function ApiKeysSettings({
    apiKeys: apiKeysProp,
    roles,
    owners,
    currentUserId,
    grantableScopes,
    statusCheckedAt,
    expiryDays,
}: {
    apiKeys: LaravelPaginated<ApiKeyRow> | Paginated<ApiKeyRow>;
    roles: { id: number; name: string }[];
    owners: { id: number; name: string; email: string }[];
    currentUserId: number | null;
    grantableScopes: string[];
    statusCheckedAt: string;
    expiryDays: { default: number; maximum: number };
}) {
    const { t, i18n } = useTranslation();
    const { auth } = usePage().props;
    const profileTimeZone = auth.user?.timezone ?? 'UTC';
    const timeZone = isDatePickerTimeZone(profileTimeZone)
        ? profileTimeZone
        : 'UTC';
    const { can } = useCan();
    const canManageKeys = can(PermissionEnum.CanManageApiKeys);
    const { plain_text_api_key: secret, api_key_issuance: issuance } = usePage()
        .flash as ApiKeyIssuanceFlash;
    const validUntil = issuance?.previous_secret_valid_until;

    const apiKeys = normalizePaginated(apiKeysProp);
    const [selectedKey, setSelectedKey] = useState<ApiKeyRow | null>(null);
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [keyToRevoke, setKeyToRevoke] = useState<ApiKeyRow | null>(null);
    const [isRevoking, setIsRevoking] = useState(false);
    const [isRotating, setIsRotating] = useState(false);
    const [keyToConvert, setKeyToConvert] = useState<ApiKeyRow | null>(null);
    const [serviceToReplace, setServiceToReplace] =
        useState<LegacyApiKeyService | null>(null);
    const returnFocusRef = useRef<HTMLElement | null>(null);
    const secretReturnFocusRef = useRef<HTMLElement | null>(null);
    const headerCreateRef = useRef<HTMLButtonElement>(null);

    const openCreate = (event: MouseEvent<HTMLButtonElement>): void => {
        returnFocusRef.current = event.currentTarget;
        setIsCreateOpen(true);
    };

    useEffect(() => {
        if (secret) {
            secretReturnFocusRef.current = returnFocusRef.current;
            returnFocusRef.current = null;
        }
    }, [secret]);

    const closeRevoke = () => setKeyToRevoke(null);
    const rotateKey = (key: ApiKeyRow) => {
        if (isRotating) {
            return;
        }

        setIsRotating(true);
        router.post(
            apiKeysRoutes.rotate.url(key.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => setIsRotating(false),
            },
        );
    };
    const revokeKey = () => {
        if (keyToRevoke === null || isRevoking) {
            return;
        }

        setIsRevoking(true);
        router.delete(apiKeysRoutes.destroy.url(keyToRevoke.id), {
            preserveScroll: true,
            onFinish: () => setIsRevoking(false),
            onSuccess: closeRevoke,
            onError: closeRevoke,
        });
    };

    const baselineColumns = useApiKeyColumns<ApiKeyRow>({
        onRotate: rotateKey,
        onRevoke: setKeyToRevoke,
        now: new Date(statusCheckedAt),
        timeZone,
    });
    const actionsColumn = baselineColumns.find(
        (column) => column.id === 'actions',
    );
    const renderActions = actionsColumn?.cell;

    const columns = [
        ...baselineColumns.filter((column) => column.id !== 'actions'),
        ...apiKeyProductColumns(t),
        ...(canManageKeys &&
        actionsColumn &&
        typeof renderActions === 'function'
            ? [
                  {
                      ...actionsColumn,
                      size: apiKeys.data.some(
                          (key) =>
                              (key.legacy_service || key.is_legacy_mcp_only) &&
                              !key.revoked_at,
                      )
                          ? 96
                          : actionsColumn.size,
                      cell: (context: Parameters<typeof renderActions>[0]) => {
                          const key = context.row.original;
                          const service = key.legacy_service;

                          return (
                              <div className="flex items-center justify-end gap-1">
                                  {service && !key.revoked_at && (
                                      <HeaderIconButton
                                          type="button"
                                          size="icon-sm"
                                          label={t(
                                              'settings.apiKeys.service.replaceKey',
                                              {
                                                  name: key.name,
                                              },
                                          )}
                                          onClick={() =>
                                              setServiceToReplace(service)
                                          }
                                      >
                                          <UserRoundCog className="size-3.5" />
                                      </HeaderIconButton>
                                  )}
                                  {key.is_legacy_mcp_only &&
                                      !key.revoked_at && (
                                          <HeaderIconButton
                                              type="button"
                                              size="icon-sm"
                                              label={t(
                                                  'settings.apiKeys.legacyMcp.convert',
                                                  {
                                                      name: key.name,
                                                  },
                                              )}
                                              data-test="api-key-convert-legacy-mcp"
                                              onClick={() =>
                                                  setKeyToConvert(key)
                                              }
                                          >
                                              <ArrowRightLeft className="size-3.5" />
                                          </HeaderIconButton>
                                      )}
                                  {renderActions(context)}
                              </div>
                          );
                      },
                  },
              ]
            : []),
    ];

    const title = t('settings.layout.apiKeys');
    // Header keeps the fallback ref. The empty-state Create must not share it:
    // creating the first key unmounts that button and would clear the ref.
    const headerCreateButton = canManageKeys ? (
        <Button
            ref={headerCreateRef}
            type="button"
            data-test="api-key-create-open"
            onClick={openCreate}
        >
            <KeyRound />
            {t('apiKeys.form.create')}
        </Button>
    ) : undefined;
    const emptyStateCreateButton = canManageKeys ? (
        <Button
            type="button"
            data-test="api-key-create-open"
            onClick={openCreate}
        >
            <KeyRound />
            {t('apiKeys.form.create')}
        </Button>
    ) : undefined;

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settings.layout.title'), href: editProfile() },
                { title, href: apiKeysRoutes.index.url() },
            ]}
            headerActions={headerCreateButton}
        >
            <Head title={title} />

            <SettingsLayout wide>
                <div className="flex min-h-0 flex-col gap-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.apiKeys.description')}
                    />
                    {apiKeys.data.length === 0 ? (
                        <PageEmptyState
                            icon={KeyRound}
                            title={t('emptyState.apiKeys.title')}
                            description={t('emptyState.apiKeys.description')}
                            action={emptyStateCreateButton}
                            docsHref="https://docs.qiick.io/externa"
                            docsLabel={t('common.learnMore')}
                            compact
                        />
                    ) : (
                        <DataTable
                            columns={columns}
                            columnPinning={{
                                left: ['name'],
                                right: canManageKeys ? ['actions'] : [],
                            }}
                            data={apiKeys.data}
                            getRowId={(key) => String(key.id)}
                            onRowClick={setSelectedKey}
                            pagination={apiKeys}
                        />
                    )}
                </div>
            </SettingsLayout>

            {isCreateOpen && (
                <ApiKeyCreateDialog
                    roles={roles}
                    owners={owners}
                    currentUserId={currentUserId}
                    grantableScopes={grantableScopes}
                    expiryDays={expiryDays}
                    timeZone={timeZone}
                    onClose={() => setIsCreateOpen(false)}
                />
            )}

            <ApiKeyDetailDrawer
                key={selectedKey?.id}
                apiKey={selectedKey}
                timeZone={timeZone}
                onClose={() => setSelectedKey(null)}
            />

            <ApiKeySecretDialog
                secret={secret ?? null}
                keyName={issuance?.name ?? ''}
                reason={issuance?.reason}
                previousSecretValidUntil={
                    validUntil
                        ? new Intl.DateTimeFormat(i18n.language, {
                              dateStyle: 'medium',
                              timeStyle: 'short',
                              timeZone,
                          }).format(new Date(validUntil))
                        : undefined
                }
                onAcknowledge={() => {
                    router.flash({
                        plain_text_api_key: null,
                        api_key_issuance: null,
                    });

                    const opener = secretReturnFocusRef.current;
                    secretReturnFocusRef.current = null;
                    window.setTimeout(() =>
                        (opener?.isConnected
                            ? opener
                            : headerCreateRef.current
                        )?.focus(),
                    );
                }}
            />

            <ApiKeyRevokeDialog
                keyName={keyToRevoke?.name ?? null}
                onOpenChange={(isOpen) => !isOpen && closeRevoke()}
                onConfirm={revokeKey}
                isRevoking={isRevoking}
            />

            <ApiKeyLegacyMcpConvertDialog
                apiKey={keyToConvert}
                onClose={() => setKeyToConvert(null)}
            />

            {serviceToReplace && (
                <ApiKeyServiceReplacementDialog
                    service={serviceToReplace}
                    owners={owners}
                    onClose={() => setServiceToReplace(null)}
                />
            )}
        </AppLayout>
    );
}
