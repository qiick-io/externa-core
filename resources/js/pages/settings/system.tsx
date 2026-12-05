import { Head } from '@inertiajs/react';
import { Server } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editProfile } from '@/routes/profile';
import system from '@/routes/system';

type Props = {
    status: 'ok' | 'fail';
    checks: Record<string, string>;
    appVersion: string;
    queueConnection: string;
    sessionDriver: string;
    cacheStore: string;
};

/** Settings → System: readiness of this install for operators. */
export default function SystemSettingsPage({
    status,
    checks,
    appVersion,
    queueConnection,
    sessionDriver,
    cacheStore,
}: Props) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.system');

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settings.layout.title'), href: editProfile() },
                { title, href: system.index.url() },
            ]}
        >
            <Head title={title} />

            <SettingsLayout>
                <div className="space-y-8">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.system.description')}
                    />

                    <div className="flex items-center gap-3">
                        <Server
                            className="size-5 text-muted-foreground"
                            aria-hidden
                        />
                        <Badge
                            variant={
                                status === 'ok' ? 'success' : 'destructive'
                            }
                        >
                            {t(`settings.system.status.${status}`)}
                        </Badge>
                        <span className="text-sm text-muted-foreground">
                            {t('settings.system.version', {
                                version: appVersion,
                            })}
                        </span>
                    </div>

                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('settings.system.columns.check')}
                                </TableHead>
                                <TableHead>
                                    {t('settings.system.columns.result')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {Object.entries(checks).map(([name, result]) => (
                                <TableRow key={name}>
                                    <TableCell className="font-medium">
                                        {t(`settings.system.checks.${name}`, {
                                            defaultValue: name,
                                        })}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={
                                                result === 'ok'
                                                    ? 'success'
                                                    : 'destructive'
                                            }
                                        >
                                            {result}
                                        </Badge>
                                    </TableCell>
                                </TableRow>
                            ))}
                            <TableRow>
                                <TableCell className="font-medium">
                                    {t('settings.system.checks.queue')}
                                </TableCell>
                                <TableCell className="font-mono text-sm">
                                    {queueConnection}
                                </TableCell>
                            </TableRow>
                            <TableRow>
                                <TableCell className="font-medium">
                                    {t('settings.system.checks.session')}
                                </TableCell>
                                <TableCell className="font-mono text-sm">
                                    {sessionDriver}
                                </TableCell>
                            </TableRow>
                            <TableRow>
                                <TableCell className="font-medium">
                                    {t('settings.system.checks.cache')}
                                </TableCell>
                                <TableCell className="font-mono text-sm">
                                    {cacheStore}
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
