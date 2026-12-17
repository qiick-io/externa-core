import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { RoleMultiSelect } from '@/components/admin/role-multi-select';
import { UserMultiSelect } from '@/components/admin/user-multi-select';
import { FormFooterActions } from '@/components/form-footer-actions';
import { Button } from '@/components/ui/button';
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
import groups from '@/routes/groups';
import type { AdminGroupRow } from '@/types/admin';

const EMPTY_GROUP_FORM = {
    name: '',
    description: '',
    role_ids: [] as number[],
    user_ids: [] as number[],
};

export type GroupFormDrawerProps = {
    editing: AdminGroupRow | null;
    readOnly?: boolean;
    open?: boolean;
    /** Prefer over DrawerClose so leave goes through requestLeave. */
    onCancel?: () => void;
    onSuccess?: () => void;
};

/**
 * Drawer form for creating and editing user groups.
 * @param {*} props - Component props.
 * @returns {JSX.Element}
 */
export function GroupFormDrawer({
    editing,
    readOnly = false,
    open = true,
    onCancel,
    onSuccess,
}: GroupFormDrawerProps) {
    const { t } = useTranslation();
    const form = useForm({ ...EMPTY_GROUP_FORM });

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
                name: editing.name,
                description: editing.description ?? '',
                role_ids: editing.role_ids ?? editing.roles.map((r) => r.id),
                user_ids:
                    editing.user_ids ?? editing.users?.map((u) => u.id) ?? [],
            };
            form.setData(payload);
            form.setDefaults({ ...payload });
        } else {
            form.setDefaults({ ...EMPTY_GROUP_FORM });
            form.reset();
            form.clearErrors();
        }
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- reset only when the drawer opens or the edited group changes; Inertia useForm identity changes every render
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
            form.put(groups.update.url(editing.id), opts);
        } else {
            form.post(groups.store.url(), opts);
        }
    };

    const title = editing ? t('groups.form.editTitle') : t('groups.newGroup');

    return (
        <DrawerContent>
            <DrawerHeader>
                <DrawerTitle>{title}</DrawerTitle>
                <DrawerDescription>
                    {t('groups.form.description')}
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
                        {t('groups.form.requiredHint')}
                    </p>
                    <FieldGroup className="gap-4">
                        <Field
                            data-invalid={form.errors.name ? true : undefined}
                        >
                            <FieldLabel htmlFor="group_name">
                                {t('groups.columns.name')}
                                {' *'}
                            </FieldLabel>
                            <Input
                                id="group_name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                required
                                maxLength={STRING_LIMITS.NAME}
                                disabled={readOnly}
                                aria-invalid={
                                    form.errors.name ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.name
                                        ? 'group-name-error'
                                        : undefined
                                }
                            />
                            <FieldError id="group-name-error">
                                {form.errors.name}
                            </FieldError>
                        </Field>

                        <Field
                            data-invalid={
                                form.errors.description ? true : undefined
                            }
                        >
                            <FieldLabel htmlFor="group_description">
                                {t('groups.form.descriptionLabel')}
                            </FieldLabel>
                            <Input
                                id="group_description"
                                value={form.data.description}
                                onChange={(e) =>
                                    form.setData('description', e.target.value)
                                }
                                maxLength={STRING_LIMITS.DESCRIPTION}
                                disabled={readOnly}
                                aria-invalid={
                                    form.errors.description ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.description
                                        ? 'group-description-error'
                                        : undefined
                                }
                            />
                            <FieldError id="group-description-error">
                                {form.errors.description}
                            </FieldError>
                        </Field>

                        <Field
                            data-invalid={
                                form.errors.role_ids ? true : undefined
                            }
                        >
                            <FieldLabel>{t('groups.columns.roles')}</FieldLabel>
                            <RoleMultiSelect
                                value={form.data.role_ids}
                                onChange={(role_ids) =>
                                    form.setData('role_ids', role_ids)
                                }
                                initialRoles={editing?.roles}
                                disabled={readOnly}
                                aria-label={t('groups.columns.roles')}
                            />
                            <FieldDescription id="group-role-ids-hint">
                                {t('groups.form.rolesHint')}
                            </FieldDescription>
                            <FieldError id="group-role-ids-error">
                                {form.errors.role_ids}
                            </FieldError>
                        </Field>

                        <Field
                            data-invalid={
                                form.errors.user_ids ? true : undefined
                            }
                        >
                            <FieldLabel>{t('groups.form.users')}</FieldLabel>
                            <UserMultiSelect
                                value={form.data.user_ids}
                                onChange={(user_ids) =>
                                    form.setData('user_ids', user_ids)
                                }
                                initialUsers={editing?.users}
                                disabled={readOnly}
                                aria-label={t('groups.form.users')}
                            />
                            <FieldError id="group-user-ids-error">
                                {form.errors.user_ids}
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
                                    ? t('groups.form.save')
                                    : t('groups.form.create')
                            }
                            primaryType="submit"
                            onCancel={() => onCancel?.()}
                            isProcessing={form.processing}
                            data-test="group-form"
                        />
                    )}
                </DrawerFooter>
            </form>
        </DrawerContent>
    );
}
