import { Form } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import Heading from '@/components/heading';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { wayfinderInertiaFormProps } from '@/lib/wayfinder-form';

/** Account deletion uses the same identity confirmation dialog as other sensitive actions. */
export default function DeleteUser() {
    const { t } = useTranslation();

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.deleteUser.title')}
                description={t('settings.deleteUser.description')}
            />
            <div className="space-y-4">
                <Alert variant="destructive">
                    <AlertTitle>{t('settings.deleteUser.warning')}</AlertTitle>
                    <AlertDescription>
                        {t('settings.deleteUser.caution')}
                    </AlertDescription>
                </Alert>

                <Form
                    {...wayfinderInertiaFormProps(
                        ProfileController.destroy,
                        undefined,
                        'delete',
                    )}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={processing}
                            data-test="delete-user-button"
                        >
                            {t('settings.deleteUser.button')}
                        </Button>
                    )}
                </Form>
            </div>
        </div>
    );
}
