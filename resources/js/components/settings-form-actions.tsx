import { Save } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { FormFooterActions } from '@/components/form-footer-actions';

type SettingsFormActionsProps = {
    processing: boolean;
    recentlySuccessful: boolean;
    /** When false, Save stays disabled until the form changes. */
    isDirty?: boolean;
    'data-test'?: string;
};

/**
 * Sticky Save bar for settings forms — pinned to the bottom of the
 * settings content scroll pane while the form scrolls underneath. Uses the
 * shared {@link FormFooterActions} button rule (`docs/forms.md`).
 *
 * Externa passes `isDirty` so Save stays off on a clean form; the registry
 * item does not take that prop yet.
 */
export function SettingsFormActions({
    processing,
    recentlySuccessful,
    isDirty,
    'data-test': dataTest,
}: SettingsFormActionsProps) {
    const { t } = useTranslation();

    return (
        <div className="sticky bottom-0 z-10 -mx-1 border-t border-border/80 bg-background/90 px-1 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur-md supports-backdrop-filter:bg-background/75">
            <FormFooterActions
                primaryLabel={t('common.save')}
                primaryIcon={<Save className="size-4" aria-hidden="true" />}
                primaryType="submit"
                isProcessing={processing}
                isPrimaryDisabled={isDirty === false}
                primaryDataTest={dataTest}
                status={
                    recentlySuccessful ? (
                        <p className="animate-in text-sm text-muted-foreground duration-200 ease-in-out fade-in">
                            {t('common.saved')}
                        </p>
                    ) : processing ? (
                        <span className="sr-only">{t('a11y.saving')}</span>
                    ) : null
                }
            />
        </div>
    );
}
