/** Source: https://github.com/qiick-io/app-ui/tree/20b3214cfa31fdfe19c1a520bb4e00cf5b26ca76/registry/src/components/step-up-dialog-parts.tsx (2026-12-22). */
/**
 * Presentational pieces of the step-up form: feedback, credentials, footer.
 */

import { CircleAlert } from 'lucide-react';
import type { RefObject } from 'react';
import { useTranslation } from 'react-i18next';
import { FormFooterActions } from '@/components/form-footer-actions';
import { PasswordInput } from '@/components/password-input';
import { problemLabels } from '@/components/step-up-dialog-support';
import type {
    StepUpMethod,
    StepUpProblem,
} from '@/components/step-up-dialog-support';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';

export {
    StepUpMethodChoice,
    StepUpSoleMethod,
} from '@/components/step-up-method-choice';

export function StepUpTypedNameField({
    id,
    typedName,
    name,
    onChange,
    disabled,
}: {
    id: string;
    typedName: string;
    name: string;
    onChange: (name: string) => void;
    disabled: boolean;
}) {
    const { t } = useTranslation();

    return (
        <Field>
            <FieldLabel htmlFor={id}>
                {t('confirmDestructive.typeToConfirm', { name: typedName })}
            </FieldLabel>
            <Input
                id={id}
                value={name}
                onChange={(event) => onChange(event.target.value)}
                autoComplete="off"
                disabled={disabled}
                required
            />
        </Field>
    );
}

export function StepUpFeedback({
    errorId,
    problem,
    expired,
    hasLoadedMethods,
    isLoading,
    hasRecoveryAction,
    hasCredentialError,
}: {
    errorId: string;
    problem?: StepUpProblem;
    expired?: boolean;
    hasLoadedMethods: boolean;
    isLoading: boolean;
    hasRecoveryAction: boolean;
    hasCredentialError: boolean;
}) {
    const { t } = useTranslation();
    const isEnrollmentBlocked = problem === 'blocked';

    return (
        <>
            {expired && !problem ? (
                <p role="status">{t('stepUp.expired')}</p>
            ) : null}
            {isLoading ? <p role="status">{t('stepUp.loading')}</p> : null}
            {isEnrollmentBlocked ? (
                <Alert id={errorId} variant="warning" role="status">
                    <CircleAlert aria-hidden="true" />
                    <AlertDescription>
                        <p>{t('stepUp.blocked')}</p>
                        {hasRecoveryAction ? null : (
                            <p>{t('stepUp.enrolMethod')}</p>
                        )}
                    </AlertDescription>
                </Alert>
            ) : null}
            {problem && !isEnrollmentBlocked && !hasCredentialError ? (
                <FieldError id={errorId} role="alert">
                    {t(
                        !hasLoadedMethods && problem === 'invalid'
                            ? 'stepUp.loadFailed'
                            : problemLabels[problem],
                    )}
                </FieldError>
            ) : null}
        </>
    );
}

export function StepUpCredentialFields({
    method,
    passwordId,
    codeId,
    nameId,
    errorId,
    password,
    code,
    name,
    typedName,
    hasPassword,
    hasCode,
    hasFieldError,
    fieldError,
    isBusy,
    onPasswordChange,
    onCodeChange,
    onNameChange,
}: {
    method: StepUpMethod;
    passwordId: string;
    codeId: string;
    nameId: string;
    errorId: string;
    password: string;
    code: string;
    name: string;
    typedName?: string;
    hasPassword: boolean;
    hasCode: boolean;
    hasFieldError: boolean;
    fieldError?: string;
    isBusy: boolean;
    onPasswordChange: (value: string) => void;
    onCodeChange: (value: string) => void;
    onNameChange: (value: string) => void;
}) {
    const { t } = useTranslation();

    return (
        <>
            {hasPassword ? (
                <Field data-invalid={hasFieldError}>
                    <FieldLabel htmlFor={passwordId}>
                        {t('stepUp.password')}
                    </FieldLabel>
                    <PasswordInput
                        id={passwordId}
                        value={password}
                        autoComplete="current-password"
                        onChange={(event) =>
                            onPasswordChange(event.target.value)
                        }
                        aria-invalid={hasFieldError}
                        aria-describedby={hasFieldError ? errorId : undefined}
                        disabled={isBusy}
                        required
                    />
                    {hasFieldError && fieldError ? (
                        <FieldError id={errorId} role="alert">
                            {fieldError}
                        </FieldError>
                    ) : null}
                </Field>
            ) : null}
            {hasCode ? (
                <Field data-invalid={hasFieldError}>
                    <FieldLabel htmlFor={codeId}>
                        {t(
                            method === 'recovery_code'
                                ? 'stepUp.recoveryCode'
                                : 'stepUp.code',
                        )}
                    </FieldLabel>
                    <Input
                        id={codeId}
                        value={code}
                        inputMode={
                            method === 'recovery_code' ? 'text' : 'numeric'
                        }
                        autoComplete={
                            method === 'recovery_code' ? 'off' : 'one-time-code'
                        }
                        onChange={(event) => onCodeChange(event.target.value)}
                        aria-invalid={hasFieldError}
                        aria-describedby={hasFieldError ? errorId : undefined}
                        disabled={isBusy}
                        required
                    />
                    {hasFieldError && fieldError && !hasPassword ? (
                        <FieldError id={errorId} role="alert">
                            {fieldError}
                        </FieldError>
                    ) : null}
                </Field>
            ) : null}
            {typedName === undefined ? null : (
                <StepUpTypedNameField
                    id={nameId}
                    typedName={typedName}
                    name={name}
                    onChange={onNameChange}
                    disabled={isBusy}
                />
            )}
        </>
    );
}

export function StepUpFormActions({
    cancelButton,
    recoveryButton,
    method,
    isBlocked,
    isBusy,
    canRetryMethods,
    canOpenRecovery,
    recoveryHref,
    recoveryLabel,
    isSubmitDisabled,
    onCancel,
    onRetryMethods,
}: {
    cancelButton: RefObject<HTMLButtonElement | null>;
    recoveryButton: RefObject<HTMLAnchorElement | null>;
    method?: StepUpMethod;
    isBlocked: boolean;
    isBusy: boolean;
    canRetryMethods: boolean;
    canOpenRecovery: boolean;
    recoveryHref?: string;
    recoveryLabel?: string;
    isSubmitDisabled: boolean;
    onCancel: () => void;
    onRetryMethods: () => void;
}) {
    const { t } = useTranslation();
    const cancelControl = (
        <Button
            ref={cancelButton}
            data-step-up-cancel
            type="button"
            variant="outline"
            className="w-full sm:w-auto"
            onClick={onCancel}
        >
            {t('common.cancel')}
        </Button>
    );

    if (canOpenRecovery) {
        return (
            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                {cancelControl}
                <Button asChild className="w-full sm:w-auto">
                    <a ref={recoveryButton} href={recoveryHref}>
                        {recoveryLabel ?? t('stepUp.setUpMethod')}
                    </a>
                </Button>
            </div>
        );
    }

    if (canRetryMethods) {
        return (
            <FormFooterActions
                primaryLabel={t('pageLoad.retry')}
                primaryType="button"
                onPrimaryClick={onRetryMethods}
                cancelLabel={t('common.cancel')}
                onCancel={onCancel}
                isProcessing={isBusy}
            />
        );
    }

    if (method && !isBlocked) {
        return (
            <FormFooterActions
                primaryLabel={t('stepUp.continue')}
                primaryType="submit"
                cancelLabel={t('common.cancel')}
                onCancel={onCancel}
                isPrimaryDisabled={isSubmitDisabled}
            />
        );
    }

    return (
        <div className="flex flex-wrap justify-end gap-2">{cancelControl}</div>
    );
}
