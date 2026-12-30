import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import { useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { UserMultiSelect } from '@/components/admin/user-multi-select';
import { ApiKeyEffectiveAccessPreview } from '@/components/api-keys/api-key-effective-access';
import {
    ApiKeyForm,
    apiKeyExpiryBounds,
} from '@/components/api-keys/api-key-form';
import type { ApiKeyFormValues } from '@/components/api-keys/api-key-form';
import { FormFooterActions } from '@/components/form-footer-actions';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useReturnFocus } from '@/hooks/use-return-focus';
import type { ApiKeyScopeAction } from '@/lib/api-key-scopes';
import apiKeys from '@/routes/api-keys';
import type { AdminUserRow } from '@/types/admin';

const FORM_ID = 'api-key-create-form';
const READER_ROLE = 'reader';
const SCOPE_RESOURCES = ['collections', 'files'] as const;
const SCOPE_ACTIONS: readonly ApiKeyScopeAction[] = ['read', 'write'];

type ApiKeyCreateDialogProps = {
    roles: { id: number; name: string }[];
    defaultOwner: Pick<
        AdminUserRow,
        'id' | 'first_name' | 'last_name' | 'email'
    > | null;
    grantableScopes: string[];
    expiryDays: { default: number; maximum: number };
    timeZone: string;
    onClose: () => void;
};

/** Issue a key through the shared form and Externa's role, owner and collection perimeter. */
export function ApiKeyCreateDialog({
    roles,
    defaultOwner,
    grantableScopes,
    expiryDays,
    timeZone,
    onClose,
}: ApiKeyCreateDialogProps) {
    const { t } = useTranslation();

    const returnFocus = useReturnFocus();
    const hasIssuedKey = useRef(false);
    const [expiry] = useState(() =>
        apiKeyExpiryBounds(new Date(), {
            timeZone,
            defaultDays: expiryDays.default,
            maximumDays: expiryDays.maximum,
        }),
    );
    // Roles are sorted by name, so the first one is usually "admin". Only the read-only role is
    // safe to preselect; without it the person has to choose.
    const leastPrivilegedRole = roles.find(({ name }) => name === READER_ROLE);
    const form = useForm<
        ApiKeyFormValues & {
            role_id: string;
            owner_id: string;
            collection_slugs: string;
        }
    >({
        name: '',
        scopes: [],
        expires_at: expiry.initialValue,
        ip_allowlist: '',
        rate_limit_per_minute: '',
        role_id: leastPrivilegedRole ? String(leastPrivilegedRole.id) : '',
        owner_id: defaultOwner ? String(defaultOwner.id) : '',
        collection_slugs: '',
    });
    const errorFor = (field: string) =>
        Object.entries(form.errors).find(([name]) => name === field)?.[1] ??
        Object.entries(form.errors).find(([name]) =>
            name.startsWith(`${field}.`),
        )?.[1];

    const ownerError = form.errors.owner_id;
    const previewQuery = new URLSearchParams({
        role_id: form.data.role_id,
        owner_id: form.data.owner_id,
        collection_slugs: form.data.collection_slugs,
    });

    for (const scope of form.data.scopes) {
        previewQuery.append('scopes[]', scope);
    }

    const collectionError = errorFor('collection_slugs');
    const resources = SCOPE_RESOURCES.map((resource) => ({
        resource,
        label: t(`settings.apiKeys.resources.${resource}`),
        description: t(`settings.apiKeys.resourceDescriptions.${resource}`),
        availableActions: SCOPE_ACTIONS.filter((action) =>
            grantableScopes.includes(`${resource}:${action}`),
        ),
    }));
    const canSubmit =
        !form.processing &&
        form.data.scopes.length > 0 &&
        form.data.role_id !== '' &&
        form.data.owner_id !== '';

    const submit = (expiryInstant: Date) => {
        if (!canSubmit) {
            return;
        }

        form.transform((values) => ({
            ...values,
            expires_at: expiryInstant.toISOString(),
            role_id: Number(values.role_id),
            owner_id: Number(values.owner_id),
            rate_limit_per_minute: values.rate_limit_per_minute
                ? Number(values.rate_limit_per_minute)
                : null,
        }));
        form.post(apiKeys.store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                hasIssuedKey.current = true;
                onClose();
            },
        });
    };

    return (
        <UnsavedChangesGuard
            isDirty={form.isDirty}
            onDiscard={() => form.reset()}
        >
            {(confirmLeave) => (
                <Drawer
                    direction="right"
                    open
                    onOpenChange={(isOpen) => {
                        if (isOpen || form.processing) {
                            return;
                        }

                        confirmLeave(onClose);
                    }}
                >
                    <DrawerContent
                        className="sm:max-w-lg"
                        data-testid="api-key-create-dialog"
                        onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                        onCloseAutoFocus={(event) => {
                            // The success response moves focus to the one-time secret dialog.
                            if (hasIssuedKey.current) {
                                event.preventDefault();

                                return;
                            }

                            returnFocus.onCloseAutoFocus(event);
                        }}
                    >
                        <DrawerHeader>
                            <DrawerTitle>
                                {t('apiKeys.form.create')}
                            </DrawerTitle>
                            <DrawerDescription>
                                {t('apiKeys.form.createDescription', {
                                    maximum: expiryDays.maximum,
                                })}
                            </DrawerDescription>
                        </DrawerHeader>

                        <DrawerBody>
                            {grantableScopes.length === 0 && (
                                <p className="mb-4 text-sm text-muted-foreground">
                                    {t('settings.apiKeys.noGrantableScopes')}
                                </p>
                            )}
                            <ApiKeyForm
                                id={FORM_ID}
                                values={form.data}
                                onFieldChange={form.setData}
                                onSubmit={submit}
                                errors={{
                                    ...form.errors,
                                    scopes: errorFor('scopes'),
                                    ip_allowlist: errorFor('ip_allowlist'),
                                }}
                                resources={resources}
                                isProcessing={form.processing}
                                afterPermissions={
                                    <>
                                        <Field
                                            data-invalid={
                                                Boolean(collectionError) ||
                                                undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="api-key-collection-slugs">
                                                {t(
                                                    'settings.apiKeys.collectionSlugs',
                                                )}
                                            </FieldLabel>
                                            <Input
                                                id="api-key-collection-slugs"
                                                value={
                                                    form.data.collection_slugs
                                                }
                                                onChange={(event) =>
                                                    form.setData(
                                                        'collection_slugs',
                                                        event.target.value,
                                                    )
                                                }
                                                disabled={form.processing}
                                                aria-invalid={Boolean(
                                                    collectionError,
                                                )}
                                                aria-describedby={
                                                    collectionError
                                                        ? 'api-key-collection-error'
                                                        : 'api-key-collection-hint'
                                                }
                                            />
                                            <FieldDescription id="api-key-collection-hint">
                                                {t(
                                                    'settings.apiKeys.collectionSlugsHelp',
                                                )}
                                            </FieldDescription>
                                            <FieldError id="api-key-collection-error">
                                                {collectionError}
                                            </FieldError>
                                        </Field>
                                        {form.data.role_id !== '' && (
                                            <ApiKeyEffectiveAccessPreview
                                                url={`${apiKeys.effectiveAccess.url()}?${previewQuery}`}
                                            />
                                        )}
                                    </>
                                }
                                expiry={{
                                    timeZone,
                                    defaultDays: expiryDays.default,
                                    maximumDays: expiryDays.maximum,
                                }}
                                role={{
                                    options: roles.map((role) => ({
                                        value: String(role.id),
                                        label: role.name,
                                    })),
                                    value: form.data.role_id,
                                    onChange: (value) =>
                                        form.setData('role_id', value),
                                    error: form.errors.role_id,
                                }}
                            >
                                <FormValidationFocus
                                    errors={form.errors}
                                    isProcessing={form.processing}
                                    summary={t('a11y.fixHighlightedFields')}
                                />
                                <Field
                                    data-invalid={
                                        Boolean(ownerError) || undefined
                                    }
                                >
                                    <FieldLabel htmlFor="api-key-owner">
                                        {t('settings.apiKeys.owner')}
                                    </FieldLabel>
                                    <UserMultiSelect
                                        id="api-key-owner"
                                        multiple={false}
                                        shouldCloseOnSelect
                                        fetchUrl={apiKeys.owners.url()}
                                        placeholder={t('picker.placeholder')}
                                        aria-label={t('settings.apiKeys.owner')}
                                        aria-required
                                        value={
                                            form.data.owner_id
                                                ? [Number(form.data.owner_id)]
                                                : []
                                        }
                                        initialUsers={
                                            defaultOwner ? [defaultOwner] : []
                                        }
                                        disabled={form.processing}
                                        onChange={([ownerId]) =>
                                            form.setData(
                                                'owner_id',
                                                ownerId ? String(ownerId) : '',
                                            )
                                        }
                                        aria-invalid={Boolean(ownerError)}
                                        aria-describedby={
                                            ownerError
                                                ? 'api-key-owner-hint api-key-owner-error'
                                                : 'api-key-owner-hint'
                                        }
                                    />
                                    <FieldDescription id="api-key-owner-hint">
                                        {t('settings.apiKeys.ownerHelp')}
                                    </FieldDescription>
                                    <FieldError id="api-key-owner-error">
                                        {ownerError}
                                    </FieldError>
                                </Field>
                            </ApiKeyForm>
                        </DrawerBody>

                        <DrawerFooter>
                            <FormFooterActions
                                primaryLabel={t('apiKeys.form.create')}
                                primaryIcon={<KeyRound />}
                                primaryType="submit"
                                primaryForm={FORM_ID}
                                isProcessing={form.processing}
                                isPrimaryDisabled={
                                    form.data.name.trim() === '' ||
                                    grantableScopes.length === 0
                                }
                                onCancel={() => confirmLeave(onClose)}
                                data-test="api-key-create"
                                primaryDataTest="api-key-create-submit"
                            />
                        </DrawerFooter>
                    </DrawerContent>
                </Drawer>
            )}
        </UnsavedChangesGuard>
    );
}
