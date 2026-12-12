import { useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import { DatePicker } from '@/components/admin/date-picker';
import { ApiKeyScopePicker } from '@/components/api-keys/api-key-scope-picker';
import type { ApiKeyScopeResource } from '@/components/api-keys/api-key-scope-picker';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Separator } from '@/components/ui/separator';
import { dateFromWire, isDatePickerTimeZone } from '../../lib/date-picker';

const DEFAULT_EXPIRY_DAYS = 90;
const MAXIMUM_EXPIRY_DAYS = 365;

/**
 * The baseline fields of a new key, keyed like the columns and the request payload
 * (docs/api-keys.md), as the strings the inputs hold. The app resolves the expiry
 * to an instant and converts the optional rate limit to a number when it submits.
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
    onSubmit: (expiryInstant: Date) => void;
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
    /** Date precision and the zone used to interpret the required expiry. */
    expiry?: {
        hasTime?: boolean;
        timeZone?: string;
        defaultDays?: number;
        maximumDays?: number;
    };
    /** Hide restrictions the issuing endpoint does not accept. */
    hiddenRestrictions?: readonly ('ip_allowlist' | 'rate_limit_per_minute')[];
    /** The app's own fields (owner, tenancy, collections), after the name. */
    children?: ReactNode;
    /**
     * Product scoping that belongs after Permissions (for example Instituta Brain access).
     * Prefer this over `children` when the fields are not owner/tenancy picks for the name.
     */
    afterPermissions?: ReactNode;
};

/** Project an instant into the picker's locale-independent wall time. */
function expiryWallTimeFormatter(timeZone: string) {
    const format = new Intl.DateTimeFormat('en-GB', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    });

    return (instant: Date) => {
        const parts = Object.fromEntries(
            format
                .formatToParts(instant)
                .map(({ type, value }) => [type, value]),
        );

        return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
    };
}

/** Apply elapsed-day limits to instants before projecting them into the picker's wall time. */
export function apiKeyExpiryBounds(
    reference: Date,
    {
        hasTime = true,
        timeZone = 'UTC',
        defaultDays = DEFAULT_EXPIRY_DAYS,
        maximumDays = MAXIMUM_EXPIRY_DAYS,
    }: NonNullable<ApiKeyFormProps['expiry']> = {},
) {
    const formatWallTime = expiryWallTimeFormatter(timeZone);
    const wireValue = (instant: Date) =>
        hasTime
            ? formatWallTime(instant)
            : formatWallTime(instant).slice(0, 10);
    const expiresIn = (days: number) => {
        const instant = new Date(reference);
        instant.setUTCDate(instant.getUTCDate() + days);

        return wireValue(instant);
    };
    const nextMinute = new Date(reference);
    nextMinute.setUTCMinutes(nextMinute.getUTCMinutes() + 1);
    const tomorrow = dateFromWire(wireValue(reference).slice(0, 10));
    tomorrow?.setUTCDate(tomorrow.getUTCDate() + 1);

    return {
        initialValue: expiresIn(Math.min(defaultDays, maximumDays)),
        min: hasTime
            ? wireValue(nextMinute)
            : tomorrow?.toISOString().slice(0, 10),
        max: expiresIn(maximumDays),
    };
}

/**
 * Find the instants whose wall time matches the picker. A DST gap has no match.
 * If an offset goes back, the earlier occurrence limits the key's lifetime.
 */
function apiKeyExpiryInstant(
    wallTime: string,
    timeZone: string,
): Date | undefined {
    const wallDateTime = wallTime.includes('T')
        ? wallTime
        : `${wallTime}T00:00`;
    const nominalTimestamp = Date.parse(`${wallDateTime}:00Z`);

    if (!Number.isFinite(nominalTimestamp)) {
        return undefined;
    }

    const formatWallTime = expiryWallTimeFormatter(timeZone);
    const day = 86_400_000;
    const [previous, next] = [nominalTimestamp - day, nominalTimestamp + day];
    const matchingInstants = [previous, next]
        .map((timestamp) => {
            const wallTimestamp = Date.parse(
                `${formatWallTime(new Date(timestamp))}:00Z`,
            );

            return new Date(nominalTimestamp - (wallTimestamp - timestamp));
        })
        .filter((instant) => formatWallTime(instant) === wallDateTime)
        .sort((left, right) => left.getTime() - right.getTime());

    return matchingInstants[0];
}

/** One titled block in the create form, separated from the next by a divider (registry markup). */
function ApiKeyFormSection({
    title,
    testId,
    children,
}: {
    title: string;
    testId: string;
    children: ReactNode;
}) {
    return (
        <section className="space-y-4" data-test={testId}>
            <h3 className="text-sm font-medium text-foreground">{title}</h3>
            <div className="space-y-4">{children}</div>
        </section>
    );
}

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
    const [invalidExpiry, setInvalidExpiry] = useState<string>();
    const [openedAt] = useState(() => new Date());
    const hasInitializedExpiry = useRef(false);
    const hasExpiryTime = expiry?.hasTime ?? true;
    const expiryTimeZone = expiry?.timeZone ?? 'UTC';
    const defaultExpiryDays = expiry?.defaultDays ?? DEFAULT_EXPIRY_DAYS;
    const maximumExpiryDays = expiry?.maximumDays ?? MAXIMUM_EXPIRY_DAYS;
    const expiryBounds = useMemo(
        () =>
            isDatePickerTimeZone(expiryTimeZone)
                ? apiKeyExpiryBounds(openedAt, {
                      hasTime: hasExpiryTime,
                      timeZone: expiryTimeZone,
                      defaultDays: defaultExpiryDays,
                      maximumDays: maximumExpiryDays,
                  })
                : undefined,
        [
            openedAt,
            hasExpiryTime,
            expiryTimeZone,
            defaultExpiryDays,
            maximumExpiryDays,
        ],
    );
    const defaultExpiry = expiryBounds?.initialValue;

    useEffect(() => {
        if (hasInitializedExpiry.current || !defaultExpiry || isProcessing) {
            return;
        }

        hasInitializedExpiry.current = true;

        // Seed the controlled payload once. Clearing a required field must leave it empty.
        if (values.expires_at === '') {
            onFieldChange('expires_at', defaultExpiry);
        }
    }, [defaultExpiry, isProcessing, onFieldChange, values.expires_at]);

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

                const expiryInstant = apiKeyExpiryInstant(
                    values.expires_at,
                    expiryTimeZone,
                );

                if (!expiryInstant) {
                    setInvalidExpiry(values.expires_at);
                    event.currentTarget
                        .querySelector<HTMLElement>(
                            '[data-api-key-expiry] input',
                        )
                        ?.focus();

                    return;
                }

                onSubmit(expiryInstant);
            }}
        >
            <FieldGroup className="gap-6">
                <p className="text-sm text-muted-foreground">
                    {t('apiKeys.form.requiredHint')}
                </p>

                <ApiKeyFormSection
                    title={t('apiKeys.form.sections.keyDetails')}
                    testId="api-key-section-key-details"
                >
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
                        <FieldError id={`${id}-name-error`}>
                            {nameError}
                        </FieldError>
                    </Field>

                    {children}

                    {role && (
                        <Field data-invalid={role.error ? true : undefined}>
                            <FieldLabel htmlFor={`${id}-role`}>
                                {t('apiKeys.form.role')} *
                            </FieldLabel>
                            <Combobox
                                id={`${id}-role`}
                                name="role"
                                value={role.value}
                                options={role.options}
                                placeholder={t('apiKeys.form.selectRole')}
                                disabled={isProcessing}
                                required
                                aria-invalid={Boolean(role.error)}
                                aria-describedby={
                                    role.error ? `${id}-role-error` : undefined
                                }
                                onValueChange={role.onChange}
                            />
                            <FieldError id={`${id}-role-error`}>
                                {role.error}
                            </FieldError>
                        </Field>
                    )}
                </ApiKeyFormSection>

                <Separator />

                <ApiKeyFormSection
                    title={t('apiKeys.form.sections.permissions')}
                    testId="api-key-section-permissions"
                >
                    <ApiKeyScopePicker
                        resources={resources}
                        value={values.scopes}
                        error={errors.scopes}
                        isDisabled={isProcessing}
                        onChange={(scopes) => onFieldChange('scopes', scopes)}
                    />

                    {afterPermissions}
                </ApiKeyFormSection>

                <Separator />

                <ApiKeyFormSection
                    title={t('apiKeys.form.sections.expiry')}
                    testId="api-key-section-expiry"
                >
                    <div data-api-key-expiry className="space-y-2">
                        <DatePicker
                            label={t('apiKeys.form.expiresAt')}
                            value={values.expires_at || null}
                            onChange={(value) => {
                                setInvalidExpiry(undefined);
                                onFieldChange('expires_at', value ?? '');
                            }}
                            hasTime={hasExpiryTime}
                            required
                            timeZone={expiryTimeZone}
                            min={expiryBounds?.min}
                            max={expiryBounds?.max}
                            disabled={isProcessing}
                            error={
                                errors.expires_at ||
                                (invalidExpiry === values.expires_at
                                    ? t('apiKeys.form.expiryUnavailableTime')
                                    : undefined)
                            }
                        />
                    </div>
                </ApiKeyFormSection>

                {(hasIpAllowlist || hasRateLimit) && (
                    <>
                        <Separator />
                        <ApiKeyFormSection
                            title={t('apiKeys.form.sections.restrictions')}
                            testId="api-key-section-restrictions"
                        >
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
                                        aria-invalid={Boolean(
                                            errors.ip_allowlist,
                                        )}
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
                                        {t(
                                            'apiKeys.form.ipAllowlistDescription',
                                        )}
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
                        </ApiKeyFormSection>
                    </>
                )}
            </FieldGroup>
        </form>
    );
}
