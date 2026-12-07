import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DatePicker } from '@/components/admin/date-picker';
import { ApiKeyScopePicker } from '@/components/api-keys/api-key-scope-picker';
import type { ApiKeyScopeResource } from '@/components/api-keys/api-key-scope-picker';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    NativeSelect,
    NativeSelectOption,
} from '@/components/ui/native-select';

/**
 * The baseline fields of a new key, keyed like the columns and the request payload
 * (docs/api-keys.md), as the strings the inputs hold. The app converts empty strings to
 * null and the rate limit to a number when it submits.
 */
export type ApiKeyFormValues = {
    name: string;
    scopes: string[];
    /** ISO wall time (`YYYY-MM-DDTHH:mm`), or `YYYY-MM-DD` in date-only mode. */
    expires_at: string;
    /** Addresses and CIDR ranges, comma or space separated; empty allows every address. */
    ip_allowlist: string;
    rate_limit_per_minute: string;
};

export type ApiKeyFormProps = {
    /** The `<form>` id, for a submit button outside it (`DialogFooter`, a drawer footer). */
    id: string;
    values: ApiKeyFormValues;
    /** Same shape as Inertia's `setData(field, value)`, so `form.setData` can be passed as is. */
    onFieldChange: <FieldName extends keyof ApiKeyFormValues>(
        field: FieldName,
        value: ApiKeyFormValues[FieldName],
    ) => void;
    onSubmit: () => void;
    /** Server validation messages, keyed like the values. */
    errors?: Partial<Record<keyof ApiKeyFormValues, string>>;
    resources: readonly ApiKeyScopeResource[];
    isProcessing?: boolean;
    /** Omit when the key inherits its holder's role or the product only grants scopes. */
    role?: {
        options: readonly { value: string; label: string }[];
        value: string;
        onChange: (value: string) => void;
        error?: string;
    };
    /** Requiredness, date precision and the zone used to interpret the expiry. */
    expiry?: {
        isRequired?: boolean;
        hasTime?: boolean;
        timeZone?: string;
        min?: string;
        max?: string;
    };
    /** Hide restrictions the issuing endpoint does not accept. */
    hiddenRestrictions?: readonly ('ip_allowlist' | 'rate_limit_per_minute')[];
    /** The app's own fields (owner, tenancy, collections), after the name. */
    children?: ReactNode;
    /** Product perimeter fields and the server preview, after Permissions. */
    afterPermissions?: ReactNode;
};

/**
 * Shared issuing fields and product-specific slots. The app supplies dialog chrome,
 * the submit button and server validation. The date picker's draft must be valid
 * before the form can submit its committed expiry value.
 */
export function ApiKeyForm({
    id,
    values,
    onFieldChange,
    onSubmit,
    errors = {},
    resources,
    isProcessing = false,
    role,
    expiry,
    hiddenRestrictions = [],
    children,
    afterPermissions,
}: ApiKeyFormProps) {
    const { t } = useTranslation();
    const [shouldShowMissingName, setShouldShowMissingName] = useState(false);
    const nameError =
        errors.name ||
        (shouldShowMissingName && !values.name
            ? t('apiKeys.form.nameRequired')
            : undefined);

    // Every field has a hint; its error replaces it in the description while it shows.
    const describedBy = (field: keyof ApiKeyFormValues) => {
        const error = field === 'name' ? nameError : errors[field];

        return error ? `${id}-${field}-error` : `${id}-${field}-hint`;
    };
    const hasIpAllowlist = !hiddenRestrictions.includes('ip_allowlist');
    const hasRateLimit = !hiddenRestrictions.includes('rate_limit_per_minute');

    return (
        <form
            id={id}
            noValidate
            onSubmit={(event: FormEvent<HTMLFormElement>) => {
                event.preventDefault();

                if (isProcessing) {
                    return;
                }

                if (!event.currentTarget.checkValidity()) {
                    event.currentTarget
                        .querySelector<HTMLElement>(':invalid')
                        ?.focus();

                    return;
                }

                onSubmit();
            }}
        >
            <FieldGroup className="gap-6">
                <p className="text-sm text-muted-foreground">
                    {t('apiKeys.form.requiredHint')}
                </p>

                <Field data-invalid={nameError ? true : undefined}>
                    <FieldLabel htmlFor={`${id}-name`}>
                        {t('apiKeys.form.name')}
                        <span aria-hidden="true">{' *'}</span>
                    </FieldLabel>
                    <Input
                        id={`${id}-name`}
                        value={values.name}
                        autoComplete="off"
                        disabled={isProcessing}
                        required
                        aria-invalid={Boolean(nameError)}
                        aria-describedby={describedBy('name')}
                        onInvalid={() => setShouldShowMissingName(true)}
                        onChange={(event) => {
                            setShouldShowMissingName(false);
                            onFieldChange('name', event.target.value);
                        }}
                    />
                    <FieldDescription id={`${id}-name-hint`}>
                        {t('apiKeys.form.nameDescription')}
                    </FieldDescription>
                    <FieldError id={`${id}-name-error`}>{nameError}</FieldError>
                </Field>

                {children}

                {role && (
                    <Field data-invalid={role.error ? true : undefined}>
                        <FieldLabel htmlFor={`${id}-role`}>
                            {t('apiKeys.form.role')} *
                        </FieldLabel>
                        <NativeSelect
                            id={`${id}-role`}
                            value={role.value}
                            disabled={isProcessing}
                            aria-required="true"
                            aria-invalid={Boolean(role.error)}
                            aria-describedby={
                                role.error ? `${id}-role-error` : undefined
                            }
                            onChange={(event) =>
                                role.onChange(event.target.value)
                            }
                        >
                            <NativeSelectOption value="" disabled>
                                {t('apiKeys.form.selectRole')}
                            </NativeSelectOption>
                            {role.options.map((option) => (
                                <NativeSelectOption
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </NativeSelectOption>
                            ))}
                        </NativeSelect>
                        <FieldError id={`${id}-role-error`}>
                            {role.error}
                        </FieldError>
                    </Field>
                )}

                <ApiKeyScopePicker
                    resources={resources}
                    value={values.scopes}
                    error={errors.scopes}
                    isDisabled={isProcessing}
                    onChange={(scopes) => onFieldChange('scopes', scopes)}
                />

                {afterPermissions}

                <DatePicker
                    label={t('apiKeys.form.expiresAt')}
                    value={values.expires_at || null}
                    onChange={(value) =>
                        onFieldChange('expires_at', value ?? '')
                    }
                    hasTime={expiry?.hasTime ?? true}
                    required={expiry?.isRequired}
                    timeZone={expiry?.timeZone}
                    min={expiry?.min}
                    max={expiry?.max}
                    disabled={isProcessing}
                    error={errors.expires_at}
                />

                {(hasIpAllowlist || hasRateLimit) && (
                    <FieldSet className="gap-4">
                        <FieldLegend variant="label" className="mb-0">
                            {t('apiKeys.form.restrictions')}
                        </FieldLegend>
                        <FieldDescription>
                            {t('apiKeys.form.restrictionsDescription')}
                        </FieldDescription>

                        {hasIpAllowlist && (
                            <Field
                                data-invalid={
                                    errors.ip_allowlist ? true : undefined
                                }
                            >
                                <FieldLabel htmlFor={`${id}-ip_allowlist`}>
                                    {t('apiKeys.form.ipAllowlist')}
                                </FieldLabel>
                                <Input
                                    id={`${id}-ip_allowlist`}
                                    value={values.ip_allowlist}
                                    autoComplete="off"
                                    spellCheck={false}
                                    placeholder={t(
                                        'apiKeys.form.ipAllowlistPlaceholder',
                                    )}
                                    disabled={isProcessing}
                                    aria-invalid={Boolean(errors.ip_allowlist)}
                                    aria-describedby={describedBy(
                                        'ip_allowlist',
                                    )}
                                    onChange={(event) =>
                                        onFieldChange(
                                            'ip_allowlist',
                                            event.target.value,
                                        )
                                    }
                                />
                                <FieldDescription
                                    id={`${id}-ip_allowlist-hint`}
                                >
                                    {t('apiKeys.form.ipAllowlistDescription')}
                                </FieldDescription>
                                <FieldError id={`${id}-ip_allowlist-error`}>
                                    {errors.ip_allowlist}
                                </FieldError>
                            </Field>
                        )}

                        {hasRateLimit && (
                            <Field
                                data-invalid={
                                    errors.rate_limit_per_minute
                                        ? true
                                        : undefined
                                }
                            >
                                <FieldLabel
                                    htmlFor={`${id}-rate_limit_per_minute`}
                                >
                                    {t('apiKeys.form.rateLimit')}
                                </FieldLabel>
                                <Input
                                    id={`${id}-rate_limit_per_minute`}
                                    type="number"
                                    inputMode="numeric"
                                    min={0}
                                    className="w-32"
                                    value={values.rate_limit_per_minute}
                                    disabled={isProcessing}
                                    aria-invalid={Boolean(
                                        errors.rate_limit_per_minute,
                                    )}
                                    aria-describedby={describedBy(
                                        'rate_limit_per_minute',
                                    )}
                                    onChange={(event) =>
                                        onFieldChange(
                                            'rate_limit_per_minute',
                                            event.target.value,
                                        )
                                    }
                                />
                                <FieldDescription
                                    id={`${id}-rate_limit_per_minute-hint`}
                                >
                                    {t('apiKeys.form.rateLimitDescription')}
                                </FieldDescription>
                                <FieldError
                                    id={`${id}-rate_limit_per_minute-error`}
                                >
                                    {errors.rate_limit_per_minute}
                                </FieldError>
                            </Field>
                        )}
                    </FieldSet>
                )}
            </FieldGroup>
        </form>
    );
}
