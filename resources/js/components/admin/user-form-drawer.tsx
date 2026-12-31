import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import { useForm, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { RoleMultiSelect } from '@/components/admin/role-multi-select';
import { UserGroupMultiSelect } from '@/components/admin/user-group-multi-select';
import { FormFooterActions } from '@/components/form-footer-actions';
import { PasswordInput } from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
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
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useRegisterUnsavedChanges } from '@/hooks/use-unsaved-changes';
import { STRING_LIMITS } from '@/lib/string-limits';
import { edit as editSecurity } from '@/routes/security';
import users from '@/routes/users';
import type { AdminUserRow } from '@/types/admin';

const EMPTY_USER_FORM = {
    first_name: '',
    last_name: '',
    email: '',
    username: '',
    password: '',
    is_active: true,
    role_ids: [] as number[],
    group_ids: [] as number[],
};

export type UserFormDrawerProps = {
    editing: AdminUserRow | null;
    readOnly?: boolean;
    open?: boolean;
    /** Prefer over DrawerClose so leave goes through requestLeave. */
    onCancel?: () => void;
    onSuccess?: () => void;
};

/**
 * Drawer form for creating and editing admin users.
 * @param {*} props - Component props.
 * @returns {JSX.Element}
 */
export function UserFormDrawer({
    editing,
    readOnly = false,
    open = true,
    onCancel,
    onSuccess,
}: UserFormDrawerProps) {
    const { t } = useTranslation();
    const form = useForm({ ...EMPTY_USER_FORM });
    const { auth } = usePage().props;

    const isCreate = editing === null;
    // Own password changes go through Settings → Security, which asks for the current one.
    const isSelf = editing !== null && editing.id === auth.user?.id;
    const roleIsRequired = isCreate;

    useRegisterUnsavedChanges({
        scope: 'drawer',
        isDirty: form.isDirty,
        enabled: open && !readOnly,
        onDiscard: () => {
            form.reset();
            form.clearErrors();
        },
    });

    useEffect(() => {
        if (!open) {
            return;
        }

        if (editing) {
            // Fresh object for setDefaults — avoid sharing the setData reference.
            const payload = {
                first_name: editing.first_name,
                last_name: editing.last_name ?? '',
                email: editing.email,
                username: (editing.username as string | undefined) ?? '',
                password: '',
                is_active: editing.is_active,
                role_ids: editing.roles.map((r) => r.id),
                group_ids: editing.groups.map((g) => g.id),
            };
            form.setData(payload);
            form.setDefaults({ ...payload });
        } else {
            form.setDefaults({ ...EMPTY_USER_FORM });
            form.reset();
            form.clearErrors();
        }
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [editing, open]);

    const submit = (): void => {
        const opts = {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onSuccess?.();
            },
        };

        if (editing) {
            form.transform((data) => ({
                ...data,
                password: data.password || undefined,
            }));
            form.put(users.update.url(editing.id), opts);
        } else {
            form.post(users.store.url(), opts);
        }
    };

    const title = editing ? t('users.form.editTitle') : t('users.newUser');

    return (
        <DrawerContent>
            <DrawerHeader>
                <DrawerTitle>{title}</DrawerTitle>
                <DrawerDescription>
                    {editing
                        ? t('users.form.editDescription')
                        : t('users.form.createDescription')}
                </DrawerDescription>
            </DrawerHeader>

            <form
                className="flex min-h-0 flex-1 flex-col overflow-hidden"
                noValidate
                onSubmit={(e) => {
                    e.preventDefault();

                    if (!readOnly) {
                        submit();
                    }
                }}
            >
                <FormValidationFocus
                    errors={form.errors}
                    isProcessing={form.processing}
                    summary={t('a11y.fixHighlightedFields')}
                />
                <DrawerBody>
                    <p className="mb-4 text-sm text-muted-foreground">
                        {t('users.form.requiredHint')}
                    </p>
                    <FieldGroup className="gap-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field
                                data-invalid={
                                    form.errors.first_name ? true : undefined
                                }
                            >
                                <FieldLabel htmlFor="user_first_name">
                                    {t('users.columns.firstName')}
                                    {' *'}
                                </FieldLabel>
                                <Input
                                    id="user_first_name"
                                    value={form.data.first_name}
                                    onChange={(e) =>
                                        form.setData(
                                            'first_name',
                                            e.target.value,
                                        )
                                    }
                                    required
                                    maxLength={STRING_LIMITS.NAME}
                                    disabled={readOnly}
                                    aria-invalid={
                                        form.errors.first_name
                                            ? true
                                            : undefined
                                    }
                                    aria-describedby={
                                        form.errors.first_name
                                            ? 'user-first-name-error'
                                            : undefined
                                    }
                                />
                                <FieldError id="user-first-name-error">
                                    {form.errors.first_name}
                                </FieldError>
                            </Field>
                            <Field
                                data-invalid={
                                    form.errors.last_name ? true : undefined
                                }
                            >
                                <FieldLabel htmlFor="user_last_name">
                                    {t('users.columns.lastName')}
                                </FieldLabel>
                                <Input
                                    id="user_last_name"
                                    value={form.data.last_name}
                                    onChange={(e) =>
                                        form.setData(
                                            'last_name',
                                            e.target.value,
                                        )
                                    }
                                    maxLength={STRING_LIMITS.NAME}
                                    disabled={readOnly}
                                    aria-invalid={
                                        form.errors.last_name ? true : undefined
                                    }
                                    aria-describedby={
                                        form.errors.last_name
                                            ? 'user-last-name-error'
                                            : undefined
                                    }
                                />
                                <FieldError id="user-last-name-error">
                                    {form.errors.last_name}
                                </FieldError>
                            </Field>
                        </div>

                        <Field
                            data-invalid={form.errors.email ? true : undefined}
                        >
                            <FieldLabel htmlFor="user_email">
                                {t('users.columns.email')}
                                {' *'}
                            </FieldLabel>
                            <Input
                                id="user_email"
                                type="email"
                                inputMode="email"
                                value={form.data.email}
                                onChange={(e) =>
                                    form.setData('email', e.target.value)
                                }
                                required
                                maxLength={STRING_LIMITS.EMAIL}
                                disabled={readOnly}
                                autoComplete="email"
                                aria-invalid={
                                    form.errors.email ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.email
                                        ? 'user-email-error'
                                        : 'user_email_hint'
                                }
                            />
                            <FieldDescription id="user_email_hint">
                                {t('users.form.emailHint')}{' '}
                                <code>{'name@example.com'}</code>
                                {'.'}
                            </FieldDescription>
                            <FieldError id="user-email-error">
                                {form.errors.email}
                            </FieldError>
                        </Field>

                        <Field
                            data-invalid={
                                form.errors.username ? true : undefined
                            }
                        >
                            <FieldLabel htmlFor="user_username">
                                {t('users.form.username')}
                            </FieldLabel>
                            <Input
                                id="user_username"
                                value={form.data.username}
                                onChange={(e) =>
                                    form.setData('username', e.target.value)
                                }
                                maxLength={STRING_LIMITS.USERNAME}
                                disabled={readOnly}
                                aria-invalid={
                                    form.errors.username ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.username
                                        ? 'user-username-error'
                                        : undefined
                                }
                            />
                            <FieldError id="user-username-error">
                                {form.errors.username}
                            </FieldError>
                        </Field>

                        {isSelf ? (
                            <Field>
                                <FieldLabel>{t('common.password')}</FieldLabel>
                                <FieldDescription>
                                    <TextLink href={editSecurity()}>
                                        {t('users.form.ownPasswordHint')}
                                    </TextLink>
                                </FieldDescription>
                            </Field>
                        ) : (
                            <Field
                                data-invalid={
                                    form.errors.password ? true : undefined
                                }
                            >
                                <FieldLabel htmlFor="user_password">
                                    {editing
                                        ? t('users.form.newPasswordOptional')
                                        : `${t('common.password')} *`}
                                </FieldLabel>
                                <PasswordInput
                                    id="user_password"
                                    value={form.data.password}
                                    onChange={(e) =>
                                        form.setData('password', e.target.value)
                                    }
                                    required={isCreate}
                                    disabled={readOnly}
                                    autoComplete="new-password"
                                    hasGenerateButton={isCreate}
                                    onGenerated={(password) =>
                                        form.setData('password', password)
                                    }
                                    isNewPassword
                                    aria-invalid={
                                        form.errors.password ? true : undefined
                                    }
                                    aria-describedby={
                                        [
                                            editing && 'user-password-recovery',
                                            form.errors.password &&
                                                'user-password-error',
                                        ]
                                            .filter(Boolean)
                                            .join(' ') || undefined
                                    }
                                />
                                {editing && (
                                    <FieldDescription id="user-password-recovery">
                                        {t(
                                            'users.form.passwordRecoveryWarning',
                                        )}
                                    </FieldDescription>
                                )}
                                <FieldError id="user-password-error">
                                    {form.errors.password}
                                </FieldError>
                            </Field>
                        )}

                        <Field orientation="horizontal">
                            <Checkbox
                                id="user_is_active"
                                checked={form.data.is_active}
                                onCheckedChange={(checked) =>
                                    form.setData('is_active', checked === true)
                                }
                                disabled={readOnly}
                            />
                            <FieldLabel
                                htmlFor="user_is_active"
                                className="font-normal"
                            >
                                {t('users.status.active')}
                            </FieldLabel>
                        </Field>

                        <Field
                            data-invalid={
                                form.errors.role_ids ? true : undefined
                            }
                        >
                            <FieldLabel>
                                {t('users.columns.roles')}
                                {roleIsRequired ? ' *' : ''}
                            </FieldLabel>
                            <RoleMultiSelect
                                value={form.data.role_ids}
                                onChange={(role_ids) =>
                                    form.setData('role_ids', role_ids)
                                }
                                initialRoles={editing?.roles}
                                disabled={readOnly}
                                aria-label={t('users.columns.roles')}
                                aria-required={roleIsRequired || undefined}
                                placeholder={
                                    roleIsRequired
                                        ? t('users.form.selectAtLeastOneRole')
                                        : t('users.form.selectRoles')
                                }
                            />
                            <FieldError id="user-role-ids-error">
                                {form.errors.role_ids}
                            </FieldError>
                        </Field>

                        <Field
                            data-invalid={
                                form.errors.group_ids ? true : undefined
                            }
                        >
                            <FieldLabel>{t('users.columns.groups')}</FieldLabel>
                            <UserGroupMultiSelect
                                value={form.data.group_ids}
                                onChange={(group_ids) =>
                                    form.setData('group_ids', group_ids)
                                }
                                initialGroups={editing?.groups}
                                disabled={readOnly}
                                aria-label={t('users.columns.groups')}
                            />
                            <FieldDescription id="user-group-ids-hint">
                                {t('users.form.groupsHint')}
                            </FieldDescription>
                            <FieldError id="user-group-ids-error">
                                {form.errors.group_ids}
                            </FieldError>
                        </Field>
                    </FieldGroup>
                </DrawerBody>

                <DrawerFooter>
                    {readOnly ? (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onCancel?.()}
                        >
                            {t('common.cancel')}
                        </Button>
                    ) : (
                        <FormFooterActions
                            primaryLabel={
                                editing
                                    ? t('users.form.save')
                                    : t('users.form.create')
                            }
                            primaryType="submit"
                            onCancel={() => onCancel?.()}
                            isProcessing={form.processing}
                            data-test="user-form"
                        />
                    )}
                </DrawerFooter>
            </form>
        </DrawerContent>
    );
}
