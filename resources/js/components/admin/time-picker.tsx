import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { parsePickerTime } from '@/lib/date-picker';

type TimePickerProps = {
    id?: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    hasSeconds?: boolean;
    disabled?: boolean;
    readOnly?: boolean;
    hasError?: boolean;
    isLabelHidden?: boolean;
};

/** Edit a wall clock without a date using the shared picker's 24-hour format. */
export function TimePicker({
    id,
    label,
    value,
    onChange,
    hasSeconds,
    disabled,
    readOnly,
    hasError,
    isLabelHidden,
}: TimePickerProps) {
    const { t } = useTranslation();
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const hintId = `${inputId}-hint`;
    const errorId = `${inputId}-error`;
    const [edit, setEdit] = useState<{ value: string; text: string } | null>(
        null,
    );
    const [isValidationVisible, setIsValidationVisible] = useState(false);
    const draft = edit?.value === value ? edit.text : value;
    const example = hasSeconds ? '14:30:45' : '14:30';
    const validationError =
        draft && !parsePickerTime(draft, hasSeconds)
            ? t('datePicker.timeFormatError', { example })
            : '';
    const visibleError = isValidationVisible ? validationError : '';

    return (
        <Field data-invalid={Boolean(visibleError || hasError) || undefined}>
            <FieldLabel
                htmlFor={inputId}
                className={isLabelHidden ? 'sr-only' : undefined}
            >
                {label}
            </FieldLabel>
            <Input
                id={inputId}
                value={draft}
                placeholder={example}
                disabled={disabled}
                readOnly={readOnly}
                autoComplete="off"
                aria-invalid={Boolean(visibleError || hasError)}
                aria-describedby={
                    visibleError ? `${hintId} ${errorId}` : hintId
                }
                ref={(input) => input?.setCustomValidity(validationError)}
                onBlur={() => setIsValidationVisible(Boolean(validationError))}
                onInvalid={() => setIsValidationVisible(true)}
                onChange={(event) => {
                    const text = event.target.value;
                    const time =
                        text.trim() === ''
                            ? ''
                            : parsePickerTime(text, hasSeconds);

                    if (time === null) {
                        setEdit({ value, text });

                        return;
                    }

                    setEdit(null);
                    setIsValidationVisible(false);
                    onChange(time);
                }}
            />
            <FieldDescription id={hintId} className="sr-only">
                {t('datePicker.format', { example })}
            </FieldDescription>
            <FieldError id={errorId}>{visibleError}</FieldError>
        </Field>
    );
}
