import { router, useHttp } from '@inertiajs/react';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { replace } from '@/routes/api-keys/service-principal';

export type LegacyApiKeyService = {
    id: string;
    responsible_name: string | null;
    responsible_user_id: number | null;
    requires_responsible_admin: boolean;
};

type ReplacementPreview = {
    confirmation: string;
    impact: {
        losses: {
            keyPublicId: string;
            collectionSlug: string | null;
            resource: string;
            rowIds: number[];
            action: 'create' | 'read' | 'read_private' | 'update' | 'delete';
            actionLost?: true;
            fields?: string[];
            filter?: Record<string, unknown> | null;
        }[];
    };
};

/** Reviews the affected rows before sending the confirmed service-account replacement. */
export function ApiKeyServiceReplacementDialog({
    service,
    owners,
    onClose,
}: {
    service: LegacyApiKeyService;
    owners: { id: number; name: string }[];
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const ownerFieldId = useId();
    const errorFieldId = useId();
    const [preview, setPreview] = useState<ReplacementPreview | null>(null);
    const [hasRequestError, setHasRequestError] = useState(false);
    const form = useHttp<
        { root_user_id: string; confirmation: string | null },
        ReplacementPreview
    >({ root_user_id: '', confirmation: null });
    const ownerError = form.errors.root_user_id;

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setHasRequestError(false);
        form.transform((data) => ({
            ...data,
            confirmation: preview?.confirmation ?? null,
        }));

        try {
            const response = await form.post(replace.url(service.id));

            if (preview === null) {
                setPreview(response);

                return;
            }

            onClose();
            router.reload({ only: ['apiKeys'] });
        } catch {
            setPreview(null);
            setHasRequestError(true);
        }
    }

    return (
        <Dialog open onOpenChange={(isOpen) => !isOpen && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t('settings.apiKeys.service.replaceTitle')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('settings.apiKeys.service.replaceDescription')}
                    </DialogDescription>
                </DialogHeader>
                <form className="space-y-4" onSubmit={submit} noValidate>
                    <Field data-invalid={Boolean(ownerError) || undefined}>
                        <FieldLabel htmlFor={ownerFieldId}>
                            {t('settings.apiKeys.service.responsibleAdmin')}
                        </FieldLabel>
                        <Select
                            value={form.data.root_user_id}
                            onValueChange={(value) => {
                                form.setData('root_user_id', value);
                                setPreview(null);
                                setHasRequestError(false);
                            }}
                            disabled={form.processing}
                        >
                            <SelectTrigger
                                id={ownerFieldId}
                                aria-invalid={Boolean(ownerError)}
                                aria-describedby={
                                    ownerError ? errorFieldId : undefined
                                }
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {owners
                                    .filter(
                                        (owner) =>
                                            owner.id !==
                                            service.responsible_user_id,
                                    )
                                    .map((owner) => (
                                        <SelectItem
                                            key={owner.id}
                                            value={String(owner.id)}
                                        >
                                            {owner.name}
                                        </SelectItem>
                                    ))}
                            </SelectContent>
                        </Select>
                        <FieldError id={errorFieldId}>{ownerError}</FieldError>
                    </Field>
                    <div aria-live="polite">
                        {hasRequestError && !ownerError && (
                            <FieldError>
                                {t(
                                    'settings.apiKeys.service.replacementFailed',
                                )}
                            </FieldError>
                        )}
                        {preview !== null &&
                            (preview.impact.losses.length === 0 ? (
                                <p>
                                    {t('settings.apiKeys.service.noAccessLost')}
                                </p>
                            ) : (
                                <ul className="max-h-64 space-y-2 overflow-auto text-sm">
                                    {preview.impact.losses.map((loss) => {
                                        const action =
                                            loss.action === 'read_private'
                                                ? 'readPrivate'
                                                : loss.action;

                                        return (
                                            <li
                                                key={`${loss.keyPublicId}-${loss.resource}-${loss.collectionSlug}-${loss.action}`}
                                                className="wrap-anywhere"
                                            >
                                                {t(
                                                    'settings.apiKeys.service.accessChange',
                                                    {
                                                        key: loss.keyPublicId,
                                                        resource:
                                                            loss.collectionSlug ??
                                                            t(
                                                                'settings.apiKeys.service.files',
                                                            ),
                                                        action: t(
                                                            `roles.form.actions.${action}`,
                                                        ),
                                                    },
                                                )}
                                                {loss.actionLost && (
                                                    <p>
                                                        {t(
                                                            'settings.apiKeys.service.actionLost',
                                                        )}
                                                    </p>
                                                )}
                                                {loss.rowIds.length > 0 && (
                                                    <p>
                                                        {t(
                                                            'settings.apiKeys.service.rowsLost',
                                                            {
                                                                rows: loss.rowIds.join(
                                                                    ', ',
                                                                ),
                                                            },
                                                        )}
                                                    </p>
                                                )}
                                                {loss.fields && (
                                                    <p>
                                                        {t(
                                                            'settings.apiKeys.service.fieldsLost',
                                                            {
                                                                fields: loss.fields.join(
                                                                    ', ',
                                                                ),
                                                            },
                                                        )}
                                                    </p>
                                                )}
                                                {loss.filter && (
                                                    <p>
                                                        {t(
                                                            'settings.apiKeys.service.proposedFilter',
                                                            {
                                                                filter: JSON.stringify(
                                                                    loss.filter,
                                                                ),
                                                            },
                                                        )}
                                                    </p>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            ))}
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                            disabled={form.processing}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                form.processing || form.data.root_user_id === ''
                            }
                        >
                            {form.processing && <Spinner />}
                            {t(
                                preview === null
                                    ? 'settings.apiKeys.service.review'
                                    : 'settings.apiKeys.service.confirm',
                            )}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
