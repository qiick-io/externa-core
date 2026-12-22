/** Source: https://github.com/qiick-io/app-ui/tree/20b3214cfa31fdfe19c1a520bb4e00cf5b26ca76/registry/src/components/step-up-dialog.tsx (2026-12-22). */
/**
 * Shared step-up confirmation dialog: eligible methods, blocked recovery footer.
 */

import type { FormEvent, ReactNode } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    StepUpCredentialFields,
    StepUpFeedback,
    StepUpFormActions,
    StepUpMethodChoice,
    StepUpSoleMethod,
} from '@/components/step-up-dialog-parts';
import {
    canUsePasskey,
    getAssertion,
    preferredStepUpMethod,
    problemLabels,
    stepUpMethodNeedsField,
} from '@/components/step-up-dialog-support';
import type {
    StepUpConfirmation,
    StepUpMethod,
    StepUpProblem,
    StepUpTransport,
} from '@/components/step-up-dialog-support';
import {
    AlertDialog,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { useReturnFocus } from '@/hooks/use-return-focus';

type StepUpFormProps = {
    transport: StepUpTransport;
    typedName?: string;
    expired?: boolean;
    /** Account security (or recovery) URL when no eligible method is available. */
    recoveryHref?: string;
    /** Primary footer label for recoveryHref; defaults to stepUp.setUpMethod. */
    recoveryLabel?: string;
    onCancel: () => void;
    onConfirmed: (confirmation: StepUpConfirmation) => void;
};

type StepUpDialogProps = StepUpFormProps & {
    open: boolean;
    description: ReactNode;
    returnFocusTargetSelector?: string;
};

/** Render inside the existing surface when a drawer or dialog owns the draft. */
export function StepUpForm({
    transport,
    typedName,
    expired = false,
    recoveryHref,
    recoveryLabel,
    onCancel,
    onConfirmed,
}: StepUpFormProps) {
    const { t } = useTranslation();
    const fieldId = useId();
    const passwordId = `${fieldId}-password`;
    const codeId = `${fieldId}-code`;
    const nameId = `${fieldId}-name`;
    const errorId = `${fieldId}-error`;
    const [methods, setMethods] = useState<readonly StepUpMethod[]>([]);
    const [method, setMethod] = useState<StepUpMethod>();
    const [password, setPassword] = useState('');
    const [code, setCode] = useState('');
    const [name, setName] = useState('');
    const [problem, setProblem] = useState<StepUpProblem>();
    const [isBusy, setIsBusy] = useState(true);
    const [hasLoadedMethods, setHasLoadedMethods] = useState(false);
    const [methodLoad, setMethodLoad] = useState(0);
    const active = useRef<AbortController | null>(null);
    const cancelButton = useRef<HTMLButtonElement>(null);
    const recoveryButton = useRef<HTMLAnchorElement>(null);
    const hasPassword = method === 'password' || method === 'password_and_totp';
    const hasCode =
        method === 'totp' ||
        method === 'password_and_totp' ||
        method === 'recovery_code';
    const isEnrollmentBlocked = problem === 'blocked';
    const isBlocked = isEnrollmentBlocked || problem === 'session-ended';
    const hasFieldError = problem === 'invalid';
    const hasCredentialError =
        hasFieldError && !!method && stepUpMethodNeedsField(method);
    const canRetryMethods = !hasLoadedMethods && !!problem && !isBlocked;
    const canOpenRecovery = isEnrollmentBlocked && !!recoveryHref;

    useEffect(() => {
        const controller = new AbortController();
        active.current = controller;

        void transport.methods(canUsePasskey(), controller.signal).then(
            (allowed) => {
                if (controller.signal.aborted) {
                    return;
                }

                setMethods(allowed);
                setMethod(preferredStepUpMethod(allowed));
                setHasLoadedMethods(true);
                setProblem(allowed.length ? undefined : 'blocked');
                setIsBusy(false);
                active.current = null;
            },
            (error: unknown) => {
                if (!controller.signal.aborted) {
                    setProblem(transport.problem(error));
                    setIsBusy(false);
                    active.current = null;
                }
            },
        );

        return () => active.current?.abort();
    }, [transport, methodLoad]);

    useEffect(() => {
        if (methodLoad === 0 || isBusy || !hasLoadedMethods) {
            return;
        }

        const dialog = document.querySelector('[role="alertdialog"]');
        const cancelLabel = t('common.cancel');
        const cancelControl =
            cancelButton.current ??
            [...(dialog?.querySelectorAll('button') ?? [])].find(
                (button) => button.textContent?.trim() === cancelLabel,
            );

        cancelControl?.focus();
    }, [methodLoad, isBusy, hasLoadedMethods, t]);

    useEffect(() => {
        if (!method || isBusy || isBlocked || methods.length > 1) {
            return;
        }

        const credentialField = document.getElementById(
            method === 'password' || method === 'password_and_totp'
                ? passwordId
                : method === 'totp' || method === 'recovery_code'
                  ? codeId
                  : '',
        );

        credentialField?.focus();
    }, [method, methods.length, isBusy, isBlocked, passwordId, codeId]);

    function cancel() {
        active.current?.abort();
        onCancel();
    }

    function retryMethods() {
        setProblem(undefined);
        setIsBusy(true);
        setMethodLoad((previous) => previous + 1);
    }

    function chooseMethod(option: StepUpMethod) {
        if (option === method) {
            return;
        }

        setMethod(option);
        setPassword('');
        setCode('');
        setProblem(undefined);
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        event.stopPropagation();

        if (
            active.current ||
            !method ||
            isBlocked ||
            (typedName !== undefined && name !== typedName)
        ) {
            return;
        }

        const controller = new AbortController();
        active.current = controller;
        setProblem(undefined);
        setIsBusy(true);

        try {
            const attempt = await transport.begin(
                method,
                typedName === undefined ? undefined : name,
                controller.signal,
            );

            if (controller.signal.aborted) {
                return;
            }

            if (method === 'identity_provider' && attempt.redirect) {
                transport.followProvider(attempt.redirect);

                return;
            }

            const credentials = {
                password: hasPassword ? password : undefined,
                code: hasCode ? code : undefined,
                typed_name: typedName === undefined ? undefined : name,
                assertion:
                    method === 'passkey' && attempt.public_key
                        ? await getAssertion(
                              attempt.public_key,
                              controller.signal,
                          )
                        : undefined,
            };

            if (controller.signal.aborted) {
                return;
            }

            const confirmation = await transport.verify(
                attempt.attempt,
                credentials,
                controller.signal,
            );

            if (!controller.signal.aborted) {
                onConfirmed(confirmation);
            }
        } catch (error) {
            if (!controller.signal.aborted) {
                setProblem(transport.problem(error));
                setPassword('');
                setCode('');
            }
        } finally {
            if (!controller.signal.aborted) {
                active.current = null;
                setIsBusy(false);
            }
        }
    }

    return (
        <form
            className="grid gap-4"
            onSubmit={(event) => void submit(event)}
            aria-busy={isBusy}
        >
            <StepUpFeedback
                errorId={errorId}
                problem={problem}
                expired={expired}
                hasLoadedMethods={hasLoadedMethods}
                isLoading={isBusy && !hasLoadedMethods}
                hasRecoveryAction={canOpenRecovery}
                hasCredentialError={hasCredentialError}
            />

            {methods.length > 1 && method && !isBlocked ? (
                <StepUpMethodChoice
                    methods={methods}
                    method={method}
                    disabled={isBusy}
                    onChoose={chooseMethod}
                />
            ) : null}
            {methods.length === 1 && method && !isBlocked ? (
                <StepUpSoleMethod method={method} />
            ) : null}
            {method && !isBlocked ? (
                <StepUpCredentialFields
                    method={method}
                    passwordId={passwordId}
                    codeId={codeId}
                    nameId={nameId}
                    errorId={errorId}
                    password={password}
                    code={code}
                    name={name}
                    typedName={typedName}
                    hasPassword={hasPassword}
                    hasCode={hasCode}
                    hasFieldError={hasFieldError}
                    fieldError={
                        hasCredentialError
                            ? t(problemLabels.invalid)
                            : undefined
                    }
                    isBusy={isBusy}
                    onPasswordChange={setPassword}
                    onCodeChange={setCode}
                    onNameChange={setName}
                />
            ) : null}
            <StepUpFormActions
                cancelButton={cancelButton}
                recoveryButton={recoveryButton}
                method={method}
                isBlocked={isBlocked}
                isBusy={isBusy}
                canRetryMethods={canRetryMethods}
                canOpenRecovery={canOpenRecovery}
                recoveryHref={recoveryHref}
                recoveryLabel={recoveryLabel}
                isSubmitDisabled={
                    isBusy || (typedName !== undefined && name !== typedName)
                }
                onCancel={cancel}
                onRetryMethods={retryMethods}
            />
        </form>
    );
}

/** Standalone surface for a page or row action. Nest the form itself in an existing overlay. */
export function StepUpDialog({
    open,
    description,
    returnFocusTargetSelector,
    onCancel,
    ...props
}: StepUpDialogProps) {
    const { t } = useTranslation();
    const focus = useReturnFocus(returnFocusTargetSelector);

    return (
        <AlertDialog
            open={open}
            onOpenChange={(isOpen) => {
                if (!isOpen) {
                    onCancel();
                }
            }}
        >
            <AlertDialogContent
                onOpenAutoFocus={(event) => {
                    focus.rememberOpener();
                    event.preventDefault();

                    if (event.currentTarget instanceof HTMLElement) {
                        const cancelControl =
                            event.currentTarget.querySelector<HTMLButtonElement>(
                                '[data-step-up-cancel]',
                            ) ??
                            [
                                ...event.currentTarget.querySelectorAll(
                                    'button',
                                ),
                            ].find(
                                (button) =>
                                    button.textContent?.trim() ===
                                    t('common.cancel'),
                            );

                        cancelControl?.focus({ preventScroll: true });
                    }
                }}
                onCloseAutoFocus={focus.onCloseAutoFocus}
            >
                <AlertDialogHeader>
                    <AlertDialogTitle>{t('stepUp.title')}</AlertDialogTitle>
                    <AlertDialogDescription
                        asChild={typeof description !== 'string'}
                    >
                        {typeof description === 'string' ? (
                            description
                        ) : (
                            <div>{description}</div>
                        )}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                {open ? <StepUpForm {...props} onCancel={onCancel} /> : null}
            </AlertDialogContent>
        </AlertDialog>
    );
}
