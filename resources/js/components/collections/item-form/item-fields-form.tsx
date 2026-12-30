import { Form } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import { useTranslation } from 'react-i18next';
import ItemController from '@/actions/App/Http/Controllers/Collections/ItemController';
import { DynamicItemFields } from '@/components/collections/dynamic-item-fields';
import { COLLECTION_ITEM_FORM_ID } from '@/components/collections/item-form/item-form-helpers';
import type { FieldGrant } from '@/components/collections/item-form/item-form-helpers';
import { getNonFieldErrors } from '@/lib/collection-data-errors';
import { toast } from '@/lib/toast';
import { wayfinderInertiaFormProps } from '@/lib/wayfinder-form';
import type { CollectionView } from '@/types/collections';
import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';

/** Use the panel's own disclosure when Radix omits aria-controls while closed. */
function findItemPanelTrigger(
    form: HTMLElement,
    panel: Element,
): HTMLButtonElement | null {
    const linkedTrigger = form.querySelector<HTMLButtonElement>(
        `button[aria-controls="${CSS.escape(panel.id)}"]`,
    );

    if (linkedTrigger) {
        return linkedTrigger;
    }

    const owner = panel.parentElement;

    if (owner?.matches('[data-slot="collapsible"]')) {
        return owner.querySelector<HTMLButtonElement>(
            ':scope > button[data-slot="collapsible-trigger"], :scope > [data-slot="collapsible-header"] > button[data-slot="collapsible-trigger"]',
        );
    }

    const accordionTriggerId = panel.getAttribute('aria-labelledby');

    if (owner?.matches('[data-slot="accordion-item"]') && accordionTriggerId) {
        return owner.querySelector<HTMLButtonElement>(
            `button[data-slot="accordion-trigger"]#${CSS.escape(accordionTriggerId)}`,
        );
    }

    return null;
}

/** Reveal one ancestor at a time using the form layout's own disclosure controls. */
function isFirstItemErrorRevealed(): boolean {
    const form = document.getElementById(COLLECTION_ITEM_FORM_ID);

    if (!form) {
        return true;
    }

    const firstInvalid = form.querySelector(
        '[data-slot="field"][data-invalid="true"]',
    );
    const closedPanelSelector =
        '[id][data-state="closed"], [id][data-state="inactive"]';
    let panel = firstInvalid?.closest(closedPanelSelector);

    while (panel) {
        const outer = panel.parentElement?.closest(closedPanelSelector);

        if (!outer || !form.contains(outer)) {
            break;
        }

        panel = outer;
    }

    const trigger = panel && findItemPanelTrigger(form, panel);

    if (!trigger || trigger.disabled) {
        return true;
    }

    if (trigger.getAttribute('role') === 'tab') {
        // Radix tabs activate on primary mouse-down, while disclosures use click.
        trigger.dispatchEvent(
            new MouseEvent('mousedown', { bubbles: true, button: 0 }),
        );
    } else {
        trigger.click();
    }

    return false;
}

/**
 * The item's field form: an uncontrolled Inertia `<Form>` that creates
 * (`ItemController.store`) or updates (`ItemController.update`) the item.
 * The edit form also posts the version and the optimistic-lock token
 * (`expected_updated_at`) and explains why it is read-only when it is.
 * The page remounts it through `key` to throw unsaved input away.
 */
export function ItemFieldsForm({
    collection,
    itemId,
    isNew,
    locales,
    contentDefaults,
    relatedCollections,
    fieldGrants,
    fieldSearch,
    globalLocale,
    formReadonly,
    revisionApply,
    versioningEnabled,
    contentVersion,
    expectedUpdatedAt,
    lockedByOther,
    lockHolderName,
    onSaved,
    onEdited,
}: {
    collection: CollectionView;
    /** The item on the edit form; null on the create form. */
    itemId: number | null;
    isNew: boolean;
    locales: string[];
    contentDefaults: ComponentProps<typeof DynamicItemFields>['defaults'];
    relatedCollections: { id: number; name: string; slug: string }[];
    fieldGrants: Record<string, FieldGrant> | null;
    fieldSearch: string;
    globalLocale: string;
    formReadonly: boolean;
    revisionApply: ComponentProps<typeof DynamicItemFields>['revisionApply'];
    versioningEnabled: boolean;
    contentVersion: 'published' | 'draft';
    expectedUpdatedAt: string;
    lockedByOther: boolean;
    lockHolderName: string | null | undefined;
    /** After a successful save. */
    onSaved: () => void;
    /** After any input or change in the form. */
    onEdited: () => void;
}) {
    const { t } = useTranslation();

    const formProps =
        isNew || itemId === null
            ? wayfinderInertiaFormProps(
                  ItemController.store,
                  { collection: collection.id },
                  'post',
              )
            : wayfinderInertiaFormProps(
                  ItemController.update,
                  {
                      collection: collection.id,
                      item: itemId,
                  },
                  'put',
              );

    // Only the edit form ignores input while read-only (published version, or locked by a peer).
    const handleEdit = (): void => {
        if (!isNew && formReadonly) {
            return;
        }

        onEdited();
    };

    return (
        <Form
            {...formProps}
            id={COLLECTION_ITEM_FORM_ID}
            className="space-y-6"
            options={{ preserveScroll: true }}
            onSuccess={onSaved}
            onError={(errors) => {
                const nonFieldErrors = getNonFieldErrors(errors);

                if (nonFieldErrors.length > 0) {
                    nonFieldErrors.forEach((msg) => {
                        toast.error(msg);
                    });
                }
            }}
            onInput={handleEdit}
            onChange={handleEdit}
        >
            {({ errors, processing }) => {
                const fieldErrors = Object.fromEntries(
                    Object.entries(errors).filter(([field]) =>
                        field.startsWith('data.'),
                    ),
                );

                return (
                    <>
                        <FormValidationFocus
                            errors={fieldErrors}
                            isProcessing={processing}
                            summary={t('a11y.fixHighlightedFields')}
                            waitUntil={isFirstItemErrorRevealed}
                            fallbackSelector="#item-validation-summary"
                        />
                        {Object.keys(fieldErrors).length > 0 ? (
                            <div id="item-validation-summary" tabIndex={-1}>
                                <p>{t('a11y.fixHighlightedFields')}</p>
                                <ul className="list-disc ps-5">
                                    {Object.entries(fieldErrors).map(
                                        ([field, message]) => {
                                            const fieldName =
                                                field.split('.')[1];

                                            return (
                                                <li key={field}>
                                                    <a
                                                        className="underline"
                                                        href={`#data_${fieldName}`}
                                                    >
                                                        {message}
                                                    </a>
                                                </li>
                                            );
                                        },
                                    )}
                                </ul>
                            </div>
                        ) : null}
                        <input
                            type="hidden"
                            name="save_action"
                            defaultValue="stay"
                        />
                        {!isNew && versioningEnabled ? (
                            <input
                                type="hidden"
                                name="version"
                                value={contentVersion}
                            />
                        ) : null}
                        {!isNew ? (
                            <input
                                type="hidden"
                                name="expected_updated_at"
                                value={expectedUpdatedAt}
                            />
                        ) : null}
                        {!isNew && formReadonly ? (
                            <p
                                className="rounded-lg border border-warning/40 bg-warning/10 px-3 py-2 text-sm text-warning"
                                data-test={
                                    lockedByOther
                                        ? 'item-soft-lock-banner'
                                        : 'published-readonly-banner'
                                }
                            >
                                {lockedByOther
                                    ? t('collections.itemPresence.lockedBy', {
                                          name: lockHolderName ?? '…',
                                      })
                                    : t(
                                          'collections.itemToolbar.publishedReadOnly',
                                      )}
                            </p>
                        ) : null}
                        <DynamicItemFields
                            variant="plain"
                            collectionId={collection.id}
                            fields={collection.fields}
                            locales={locales}
                            defaults={contentDefaults}
                            relatedCollections={relatedCollections}
                            formLayout={collection.form_layout}
                            fieldGrants={fieldGrants}
                            isNew={isNew}
                            fieldSearch={fieldSearch}
                            errors={errors as Record<string, unknown>}
                            defaultLocale={globalLocale}
                            forceReadonly={formReadonly}
                            revisionApply={revisionApply}
                        />
                    </>
                );
            }}
        </Form>
    );
}
