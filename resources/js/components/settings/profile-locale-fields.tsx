import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { timezoneComboboxOptions } from '@/lib/timezone-combobox-options';

type ProfileLocaleFieldsProps = {
    /** Current locale code (user preference, or page fallback). */
    defaultLocale: string;
    /** Current IANA timezone (user preference, or UTC). */
    defaultTimezone: string;
    /** Locale code → label map from the shared Inertia props. */
    availableLocales: Record<string, string>;
    /** IANA timezone identifiers for the timezone select. */
    timezones: string[];
    /** Validation errors keyed by field name. */
    errors: Partial<Record<'locale' | 'timezone', string>>;
};

/**
 * Locale Select and searchable timezone Combobox on the profile form
 * (qiick shape: same fields as externa/instituta). Combobox owns the timezone
 * hidden input so Form submit and validation semantics match a native control.
 */
export default function ProfileLocaleFields({
    defaultLocale,
    defaultTimezone,
    availableLocales,
    timezones,
    errors,
}: ProfileLocaleFieldsProps) {
    const { t } = useTranslation();
    const [locale, setLocale] = useState(defaultLocale);
    const [timezone, setTimezone] = useState(defaultTimezone);
    const timezoneOptions = useMemo(
        () => timezoneComboboxOptions(timezones, timezone),
        [timezones, timezone],
    );
    const localeOptions = useMemo(
        () =>
            Object.entries(availableLocales).map(([code, label]) => ({
                value: code,
                label,
            })),
        [availableLocales],
    );

    return (
        <>
            <Field data-invalid={errors.locale ? true : undefined}>
                <FieldLabel htmlFor="locale">
                    {t('settings.profile.locale')}
                </FieldLabel>

                <Select
                    name="locale"
                    value={locale}
                    onValueChange={setLocale}
                    required
                >
                    <SelectTrigger
                        id="locale"
                        className="w-full"
                        aria-invalid={errors.locale ? true : undefined}
                        aria-describedby={
                            errors.locale ? 'locale-error' : undefined
                        }
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {localeOptions.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>

                <FieldError id="locale-error">{errors.locale}</FieldError>
            </Field>

            <Field data-invalid={errors.timezone ? true : undefined}>
                <FieldLabel htmlFor="timezone">
                    {t('settings.profile.timezone')}
                </FieldLabel>

                <Combobox
                    id="timezone"
                    name="timezone"
                    required
                    options={timezoneOptions}
                    value={timezone}
                    onValueChange={setTimezone}
                    aria-invalid={errors.timezone ? true : undefined}
                    aria-describedby={
                        errors.timezone ? 'timezone-error' : undefined
                    }
                    className="w-full"
                />

                <FieldError id="timezone-error">{errors.timezone}</FieldError>
            </Field>
        </>
    );
}
