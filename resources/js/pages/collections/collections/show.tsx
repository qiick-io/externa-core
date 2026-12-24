import { Form, Head, Link, router } from '@inertiajs/react';
import { Rows3, Save, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Trans, useTranslation } from 'react-i18next';
import CollectionSingletonContentController from '@/actions/App/Http/Controllers/Collections/CollectionSingletonContentController';
import ContentCollectionController from '@/actions/App/Http/Controllers/Collections/ContentCollectionController';
import FieldController from '@/actions/App/Http/Controllers/Collections/FieldController';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    CollectionEditButton,
    CollectionEditDrawer,
    useCollectionEditDrawer,
} from '@/components/collections/collection-edit-drawer';
import { useItemOptimisticLock } from '@/components/collections/item-form/use-item-optimistic-lock';
import { DynamicItemFields } from '@/components/collections/dynamic-item-fields';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import { UnsavedChangesToolbar } from '@/components/unsaved-changes-toolbar';
import { useCollection } from '@/hooks/use-collection';
import { useRegisterUnsavedChanges } from '@/hooks/use-unsaved-changes';
import AppLayout from '@/layouts/app-layout';
import {
    collectCollectionDataErrorMessages,
    getNonFieldErrors,
} from '@/lib/collection-data-errors';
import { collectionToFormRow } from '@/types';
import type { CollectionView } from '@/types/collections';

const COLLECTION_CONTENT_FORM_ID = 'collection-content-form';

/**
 * Singleton collection item editor.
 * @returns {JSX.Element}
 */
export default function CollectionsShow({
    collection,
    singletonRawData,
    singletonUpdatedAt = null,
    relatedCollections = [],
    fieldGrants = null,
}: {
    collection: CollectionView;
    singletonRawData: Record<string, unknown> | null;
    singletonUpdatedAt?: string | null;
    relatedCollections?: { id: number; name: string; slug: string }[];
    fieldGrants?: Record<
        string,
        { read: boolean; create: boolean; update: boolean }
    > | null;
}) {
    const { locales, breadcrumbs, contentDefaults, hasFields } = useCollection({
        collection,
        singletonRawData,
        editableRawData: null,
    });

    const { t } = useTranslation();
    const collectionForm = useCollectionEditDrawer();
    const [isDirty, setIsDirty] = useState(false);
    // Keeps the time the edits started from, so the server can refuse to overwrite a newer save.
    // `isNew` leaves out the presence messages of the item page.
    const { expectedUpdatedAt } = useItemOptimisticLock({
        isNew: true,
        updatedAt: singletonUpdatedAt,
        isDirty,
        remoteUpdatedAt: null,
    });
    const [formKey, setFormKey] = useState(0);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleting, setDeleting] = useState(false);

    useRegisterUnsavedChanges({
        scope: 'page',
        isDirty,
        onDiscard: () => {
            setIsDirty(false);
            setFormKey((key) => key + 1);
        },
    });

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                <>
                    <Button variant="outline" asChild>
                        <Link href={FieldController.index.url(collection.id)}>
                            <Rows3 className="size-4" />
                            {t('collections.itemToolbar.editFields')}
                        </Link>
                    </Button>
                    <CollectionEditButton
                        collectionForm={collectionForm}
                        collection={collectionToFormRow(collection)}
                    />
                    <Button
                        type="button"
                        variant="destructive"
                        onClick={() => setDeleteOpen(true)}
                    >
                        <Trash2 className="size-4" />
                        {t('collections.collectionPages.deleteCollection')}
                    </Button>
                    <UnsavedChangesToolbar
                        isDirty={isDirty}
                        className="flex items-center gap-2"
                    />
                    {hasFields && (
                        <Button type="submit" form={COLLECTION_CONTENT_FORM_ID}>
                            <Save className="size-4" />
                            {t('common.save')}
                        </Button>
                    )}
                </>
            }
        >
            <Head title={collection.name} />

            <PageLayout
                description={
                    <Trans
                        i18nKey="collections.collectionPages.singletonDescription"
                        values={{ slug: collection.slug }}
                        components={{
                            mono: <span className="font-mono" />,
                            // Not `link`: that is a void HTML element, so its text would be dropped.
                            fieldsLink: (
                                <Link
                                    className="text-primary underline-offset-4 hover:underline"
                                    href={FieldController.index.url(
                                        collection.id,
                                    )}
                                />
                            ),
                        }}
                    />
                }
                scrollContent
            >
                {!hasFields && (
                    <PageEmptyState
                        icon={Rows3}
                        title={t('emptyState.fields.title')}
                        description={t('emptyState.fields.description')}
                        action={
                            <Button asChild>
                                <Link
                                    href={FieldController.index.url(
                                        collection.id,
                                    )}
                                >
                                    {t('emptyState.fields.cta')}
                                </Link>
                            </Button>
                        }
                        docsHref="https://docs.qiick.io/externa"
                        docsLabel={t('common.learnMore')}
                    />
                )}

                {hasFields && (
                    <Form
                        key={formKey}
                        {...CollectionSingletonContentController.upsertSingletonContent.form(
                            {
                                collection: collection.id,
                            },
                        )}
                        id={COLLECTION_CONTENT_FORM_ID}
                        className="space-y-6"
                        options={{ preserveScroll: true }}
                        onSuccess={() => setIsDirty(false)}
                        onInput={() => setIsDirty(true)}
                        onChange={() => setIsDirty(true)}
                    >
                        {({ errors }) => {
                            const messages = [
                                ...collectCollectionDataErrorMessages(
                                    errors as Record<string, unknown>,
                                ),
                                ...getNonFieldErrors(
                                    errors as Record<string, unknown>,
                                ),
                            ];

                            return (
                                <>
                                    <input
                                        type="hidden"
                                        name="expected_updated_at"
                                        value={expectedUpdatedAt}
                                    />
                                    {messages.length > 0 && (
                                        <ul className="list-inside list-disc space-y-1 text-sm text-destructive">
                                            {messages.map((msg, idx) => (
                                                <li key={idx}>{msg}</li>
                                            ))}
                                        </ul>
                                    )}
                                    <DynamicItemFields
                                        variant="cards"
                                        collectionId={collection.id}
                                        fields={collection.fields}
                                        locales={locales}
                                        defaults={contentDefaults}
                                        relatedCollections={relatedCollections}
                                        formLayout={collection.form_layout}
                                        fieldGrants={fieldGrants}
                                        isNew={singletonRawData === null}
                                    />
                                </>
                            );
                        }}
                    </Form>
                )}

                <CollectionEditDrawer collectionForm={collectionForm} />
            </PageLayout>

            <ConfirmDestructiveDialog
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                title={t('collections.confirm.deleteTitle', {
                    name: collection.name,
                })}
                description={t('collections.confirm.deleteDescription')}
                confirming={deleting}
                onConfirm={() => {
                    setDeleting(true);
                    router.delete(
                        ContentCollectionController.destroy.url({
                            collection: collection.id,
                        }),
                        {
                            onFinish: () => setDeleting(false),
                            onError: () => setDeleteOpen(false),
                        },
                    );
                }}
            />
        </AppLayout>
    );
}
