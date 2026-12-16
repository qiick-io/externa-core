import { KeyRound } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

export type ManagePasskeysItem = {
    id: number;
    name: string;
    /**
     * Relative created label already prepared by the product (e.g. "2 days ago").
     * Omit or leave empty when the product has no creation timestamp.
     */
    createdAtDiff?: string;
    /** Optional relative last-used label when the product provides it. */
    lastUsedAtDiff?: string | null;
    /** Optional authenticator label when the product provides it. */
    authenticator?: string | null;
};

export type ManagePasskeysProps = {
    passkeys: ManagePasskeysItem[];
    isSupported: boolean;
    isRegistering: boolean;
    registerErrorMessage: string | null;
    deletingPasskeyId: number | null;
    onRegister: (name: string) => void;
    onDelete: (passkeyId: number) => void;
    /** Shown when WebAuthn is unavailable. */
    unsupportedReason?: 'https' | 'browser';
    /** Optional scroll target id (Signaculum uses `passkeys`). */
    sectionId?: string;
};

/**
 * Security settings Passkeys section: empty copy, list with confirmed delete, and an
 * always-visible name + Add passkey row. Products wire Fortify `@laravel/passkeys`
 * register/delete around it.
 *
 * Empty state is a single muted line (`managePasskeys.empty`), never a second copy of the
 * section description. Deletion uses ConfirmDestructiveDialog (docs/destructive-actions.md).
 * Do not change WebAuthn options here.
 */
export function ManagePasskeys({
    passkeys,
    isSupported,
    isRegistering,
    registerErrorMessage,
    deletingPasskeyId,
    onRegister,
    onDelete,
    unsupportedReason = 'browser',
    sectionId,
}: ManagePasskeysProps) {
    const { t } = useTranslation();
    const instanceId = useId();
    // Strip colons so the value is safe in a CSS attribute selector (querySelector).
    const instanceScopeId = instanceId.replaceAll(':', '');
    const nameInputId = `${instanceId}-passkey-name`;
    const registerErrorId = `${instanceId}-passkey-register-error`;
    const unsupportedMessageId = `${instanceId}-passkey-unsupported`;
    const [passkeyName, setPasskeyName] = useState('');
    const [passkeyPendingDeleteId, setPasskeyPendingDeleteId] = useState<
        number | null
    >(null);
    /**
     * Keep the return-focus selector for the row that opened the dialog until the
     * next open. Clearing the pending id on Cancel must not change the selector
     * while Radix runs onCloseAutoFocus (preferred target beats the opener).
     */
    const [passkeyReturnFocusId, setPasskeyReturnFocusId] = useState<
        number | null
    >(null);
    const previousPasskeyCountRef = useRef(passkeys.length);
    const passkeyPendingDelete =
        passkeys.find((passkey) => passkey.id === passkeyPendingDeleteId) ??
        null;

    // Clear the name only after a successful add (list grew), never on cancel or error.
    useEffect(() => {
        if (passkeys.length > previousPasskeyCountRef.current) {
            setPasskeyName('');
        }

        previousPasskeyCountRef.current = passkeys.length;
    }, [passkeys.length]);

    const unsupportedMessage =
        unsupportedReason === 'https'
            ? t('managePasskeys.needHttps')
            : t('managePasskeys.unsupported');

    return (
        <div
            id={sectionId}
            className={
                sectionId === undefined ? 'space-y-6' : 'scroll-mt-4 space-y-6'
            }
            data-test="passkeys-section"
        >
            <div className="space-y-1">
                <h2 className="text-base font-medium">
                    {t('managePasskeys.title')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t('managePasskeys.description')}
                </p>
            </div>

            {passkeys.length > 0 ? (
                <ul className="divide-y divide-border rounded-md border">
                    {passkeys.map((passkey) => {
                        const createdLabel =
                            passkey.createdAtDiff?.trim() ?? '';
                        const lastUsedLabel =
                            passkey.lastUsedAtDiff?.trim() ?? '';
                        const authenticatorLabel =
                            passkey.authenticator?.trim() ?? '';

                        return (
                            <li
                                key={passkey.id}
                                className="flex items-center justify-between gap-4 px-4 py-3"
                                data-test="passkey-item"
                            >
                                <div className="min-w-0">
                                    <div className="flex min-w-0 items-center gap-2">
                                        <p className="truncate text-sm font-medium">
                                            {passkey.name}
                                        </p>
                                        {authenticatorLabel !== '' ? (
                                            <span className="shrink-0 rounded-md bg-muted px-2 py-0.5 text-xs font-medium tracking-wide text-muted-foreground uppercase ring-1 ring-border ring-inset">
                                                {authenticatorLabel}
                                            </span>
                                        ) : null}
                                    </div>
                                    {createdLabel !== '' ||
                                    lastUsedLabel !== '' ? (
                                        <p className="text-xs text-muted-foreground">
                                            {createdLabel !== ''
                                                ? t('managePasskeys.created', {
                                                      date: createdLabel,
                                                  })
                                                : null}
                                            {createdLabel !== '' &&
                                            lastUsedLabel !== '' ? (
                                                <span className="mx-1 text-muted-foreground/50">
                                                    /
                                                </span>
                                            ) : null}
                                            {lastUsedLabel !== ''
                                                ? t('managePasskeys.lastUsed', {
                                                      date: lastUsedLabel,
                                                  })
                                                : null}
                                        </p>
                                    ) : null}
                                </div>
                                <Button
                                    type="button"
                                    variant="destructive"
                                    disabled={deletingPasskeyId === passkey.id}
                                    data-test="delete-passkey-button"
                                    data-passkey-id={String(passkey.id)}
                                    data-manage-passkeys-instance={
                                        instanceScopeId
                                    }
                                    onClick={() => {
                                        setPasskeyPendingDeleteId(passkey.id);
                                        setPasskeyReturnFocusId(passkey.id);
                                    }}
                                >
                                    {deletingPasskeyId === passkey.id && (
                                        <Spinner />
                                    )}
                                    {t('managePasskeys.delete')}
                                </Button>
                            </li>
                        );
                    })}
                </ul>
            ) : (
                <p className="text-sm text-muted-foreground">
                    {t('managePasskeys.empty')}
                </p>
            )}

            <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                <Field className="min-w-0 flex-1">
                    <FieldLabel htmlFor={nameInputId}>
                        {t('managePasskeys.name')}
                    </FieldLabel>
                    <Input
                        id={nameInputId}
                        value={passkeyName}
                        onChange={(event) => {
                            setPasskeyName(event.target.value);
                        }}
                        placeholder={t('managePasskeys.namePlaceholder')}
                        disabled={!isSupported || isRegistering}
                        data-test="passkey-name-input"
                        aria-describedby={
                            [
                                !isSupported ? unsupportedMessageId : null,
                                registerErrorMessage ? registerErrorId : null,
                            ]
                                .filter(Boolean)
                                .join(' ') || undefined
                        }
                    />
                </Field>
                <Button
                    type="button"
                    disabled={
                        !isSupported ||
                        isRegistering ||
                        passkeyName.trim() === ''
                    }
                    data-test="add-passkey-button"
                    onClick={() => {
                        onRegister(passkeyName.trim());
                    }}
                >
                    {isRegistering ? <Spinner /> : <KeyRound />}
                    {t('managePasskeys.add')}
                </Button>
            </div>

            {!isSupported ? (
                <p
                    id={unsupportedMessageId}
                    className="text-sm text-muted-foreground"
                    data-test="passkey-unsupported-message"
                    role="status"
                >
                    {unsupportedMessage}
                </p>
            ) : null}

            <FieldError id={registerErrorId}>{registerErrorMessage}</FieldError>

            <ConfirmDestructiveDialog
                open={passkeyPendingDelete !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setPasskeyPendingDeleteId(null);
                    }
                }}
                title={t('managePasskeys.deleteConfirmTitle')}
                description={t('managePasskeys.deleteConfirmDescription', {
                    name: passkeyPendingDelete?.name ?? '',
                })}
                confirmLabel={t('managePasskeys.deleteConfirm')}
                confirming={
                    passkeyPendingDelete !== null &&
                    deletingPasskeyId === passkeyPendingDelete.id
                }
                returnFocusTargetSelector={
                    passkeyReturnFocusId === null
                        ? undefined
                        : `[data-test="delete-passkey-button"][data-manage-passkeys-instance="${instanceScopeId}"][data-passkey-id="${passkeyReturnFocusId}"]`
                }
                onConfirm={() => {
                    if (passkeyPendingDelete === null) {
                        return;
                    }

                    onDelete(passkeyPendingDelete.id);
                    setPasskeyPendingDeleteId(null);
                }}
            />
        </div>
    );
}
