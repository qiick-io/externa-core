import { KeyRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';

export type ManagePasskeysItem = {
    id: number;
    name: string;
    /** Relative created label already prepared by the product (e.g. "2 days ago"). */
    createdAtDiff: string;
};

export type ManagePasskeysProps = {
    passkeys: ManagePasskeysItem[];
    isSupported: boolean;
    isRegistering: boolean;
    registerErrorMessage: string | null;
    deletingPasskeyId: number | null;
    onRegister: (name: string) => void;
    onDelete: (passkeyId: number) => void;
    /** Shown in the Add tooltip when WebAuthn is unavailable. */
    unsupportedReason?: 'https' | 'browser';
    /** Optional scroll target id (Signaculum uses `passkeys`). */
    sectionId?: string;
};

/**
 * Security settings Passkeys section: empty copy, list with delete, and an always-visible
 * name + Add passkey row. Products wire Fortify `@laravel/passkeys` register/delete around it.
 *
 * Empty state is a single muted line (`managePasskeys.empty`), never a second copy of the
 * section description. Do not change WebAuthn options here.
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
    const [passkeyName, setPasskeyName] = useState('');
    const previousPasskeyCountRef = useRef(passkeys.length);

    // Clear the name only after a successful add (list grew), never on cancel or error.
    useEffect(() => {
        if (passkeys.length > previousPasskeyCountRef.current) {
            setPasskeyName('');
        }

        previousPasskeyCountRef.current = passkeys.length;
    }, [passkeys.length]);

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
                    {passkeys.map((passkey) => (
                        <li
                            key={passkey.id}
                            className="flex items-center justify-between gap-4 px-4 py-3"
                            data-test="passkey-item"
                        >
                            <div className="min-w-0">
                                <p className="truncate text-sm font-medium">
                                    {passkey.name}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {t('managePasskeys.created', {
                                        date: passkey.createdAtDiff,
                                    })}
                                </p>
                            </div>
                            <Button
                                type="button"
                                variant="destructive"
                                disabled={deletingPasskeyId === passkey.id}
                                data-test="delete-passkey-button"
                                onClick={() => {
                                    onDelete(passkey.id);
                                }}
                            >
                                {deletingPasskeyId === passkey.id && (
                                    <Spinner />
                                )}
                                {t('managePasskeys.delete')}
                            </Button>
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-sm text-muted-foreground">
                    {t('managePasskeys.empty')}
                </p>
            )}

            <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                <Field className="min-w-0 flex-1">
                    <FieldLabel htmlFor="passkey_name">
                        {t('managePasskeys.name')}
                    </FieldLabel>
                    <Input
                        id="passkey_name"
                        value={passkeyName}
                        onChange={(event) => {
                            setPasskeyName(event.target.value);
                        }}
                        placeholder={t('managePasskeys.namePlaceholder')}
                        disabled={!isSupported || isRegistering}
                        data-test="passkey-name-input"
                        aria-describedby={
                            registerErrorMessage
                                ? 'passkey-register-error'
                                : undefined
                        }
                    />
                </Field>
                <Tooltip>
                    <TooltipTrigger asChild>
                        <span className="inline-flex">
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
                        </span>
                    </TooltipTrigger>
                    {!isSupported && (
                        <TooltipContent>
                            {unsupportedReason === 'https'
                                ? t('managePasskeys.needHttps')
                                : t('managePasskeys.unsupported')}
                        </TooltipContent>
                    )}
                </Tooltip>
            </div>

            <FieldError id="passkey-register-error">
                {registerErrorMessage}
            </FieldError>
        </div>
    );
}
