import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { parsePickerTime } from '@/lib/collection-field-types/parsers';
import { isTimePickerValue } from '@/lib/date-picker';

type TimePickerProps = {
    id?: string;
    label: string;
    hasSeconds?: boolean;
    readOnly?: boolean;
    isLabelHidden?: boolean;
    hasError?: boolean;
    /** Editable 24-hour wall time. The empty string clears the field. */
    value: string;
    /** Receives the draft as typed. Submit only when the field is valid. */
    onChange: (value: string) => void;
    name?: string;
    disabled?: boolean;
    required?: boolean;
    error?: string;
};

/** Enter a wall-clock time to the minute with the app's labels and validation. */
export function TimePicker({
    id,
    label,
    hasSeconds = false,
    readOnly,
    isLabelHidden,
    hasError,
    value,
    onChange,
    name,
    disabled,
    required,
    error,
}: TimePickerProps) {
    const { t } = useTranslation();
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const [isValidationVisible, setIsValidationVisible] = useState(false);
    const example = hasSeconds ? '14:30:45' : '14:30';
    const isValid = hasSeconds
        ? parsePickerTime(value, true) !== null
        : isTimePickerValue(value);
    const hintId = `${inputId}-hint`;
    const errorId = `${inputId}-error`;
    let validationError = '';

    if (value === '' && required) {
        validationError = t('datePicker.required');
    } else if (value !== '' && !isValid) {
        validationError = t('datePicker.timeFormatError', { example });
    }

    const visibleError = error || (isValidationVisible ? validationError : '');

    return (
        <Field data-invalid={visibleError || hasError ? true : undefined}>
            <FieldLabel
                htmlFor={inputId}
                className={isLabelHidden ? 'sr-only' : undefined}
            >
                {label}
                {required && <span aria-hidden="true">{' *'}</span>}
            </FieldLabel>
            <Input
                id={inputId}
                type="text"
                name={name}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                onBlur={() => setIsValidationVisible(Boolean(validationError))}
                onInvalid={() => setIsValidationVisible(true)}
                autoComplete="off"
                placeholder={example}
                maxLength={example.length}
                disabled={disabled}
                readOnly={readOnly}
                required={required}
                aria-invalid={visibleError || hasError ? true : undefined}
                aria-describedby={
                    visibleError ? `${hintId} ${errorId}` : hintId
                }
                ref={(input) => input?.setCustomValidity(validationError)}
                className="forced-colors:focus-visible:outline"
            />
            <FieldDescription id={hintId} className="sr-only">
                {t('datePicker.timeFormat', { example })}
            </FieldDescription>
            <FieldError id={errorId}>{visibleError}</FieldError>
        </Field>
    );
}
