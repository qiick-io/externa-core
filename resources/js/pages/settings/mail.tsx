import { Head } from '@inertiajs/react';
import { Mail } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editMail } from '@/routes/mail';
import { edit as editProfile } from '@/routes/profile';

type Props = {
    mailer: string;
    fromAddress: string;
    fromName: string;
};

/**
 * Settings → Mail empty state: SMTP and sender stay in environment variables.
 */
export default function MailSettingsPage({
    mailer,
    fromAddress,
    fromName,
}: Props) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.mail');

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settings.layout.title'), href: editProfile() },
                { title, href: editMail.url() },
            ]}
        >
            <Head title={title} />

            <SettingsLayout>
                <div className="space-y-8">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.mail.description')}
                    />

                    <PageEmptyState
                        icon={Mail}
                        title={t('settings.mail.emptyTitle')}
                        description={t('settings.mail.emptyDescription', {
                            mailer,
                            fromAddress,
                            fromName,
                        })}
                    />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
