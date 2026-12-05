import { Head } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { AiModelStatusBadge } from '@/components/ai/ai-model-status-badge';
import type { AiModelStatus } from '@/components/ai/ai-model-status-badge';
import Heading from '@/components/heading';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { edit as editAiModels } from '@/routes/ai-settings/models';
import { edit as editProfile } from '@/routes/profile';

type ConfiguredModelRow = {
    usage: 'assistant' | 'default' | 'translate' | 'item_drafts' | 'embeddings';
    provider: string;
    model: string | null;
    status: AiModelStatus;
};

type CatalogModelRow = {
    provider: string;
    model: string;
    capabilities: string[];
    status: AiModelStatus;
};

/** AI → Models: configured providers and the curated model catalog. */
export default function AiModelsSettingsPage({
    configuredModels,
    catalogModels,
}: {
    configuredModels: ConfiguredModelRow[];
    catalogModels: CatalogModelRow[];
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.ai-models');
    const deprecatedModelNames = configuredModels
        .filter((configuredModel) => configuredModel.status === 'deprecated')
        .map((configuredModel) => configuredModel.model ?? '');

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settings.layout.title'), href: editProfile() },
                { title, href: editAiModels.url() },
            ]}
        >
            <Head title={title} />
            <SettingsLayout>
                <div className="space-y-8" data-test="ai-models">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.aiTools.models.description')}
                    />

                    {deprecatedModelNames.length > 0 && (
                        <Alert variant="warning" role="status">
                            <TriangleAlert aria-hidden="true" />
                            <AlertDescription>
                                {t(
                                    'settings.aiTools.models.deprecatedWarning',
                                    {
                                        models: [
                                            ...new Set(deprecatedModelNames),
                                        ].join(', '),
                                    },
                                )}
                            </AlertDescription>
                        </Alert>
                    )}

                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('settings.aiTools.models.usage')}
                                </TableHead>
                                <TableHead>
                                    {t('settings.aiTools.models.provider')}
                                </TableHead>
                                <TableHead>
                                    {t('settings.aiTools.models.model')}
                                </TableHead>
                                <TableHead>
                                    {t('settings.aiTools.models.statusLabel')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {configuredModels.map((configuredModel) => (
                                <TableRow
                                    key={`${configuredModel.usage}-${configuredModel.provider}`}
                                >
                                    <TableCell>
                                        {t(
                                            `settings.aiTools.models.usages.${configuredModel.usage}`,
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {configuredModel.provider}
                                    </TableCell>
                                    <TableCell className="font-mono">
                                        {configuredModel.model ?? '-'}
                                    </TableCell>
                                    <TableCell>
                                        <AiModelStatusBadge
                                            status={configuredModel.status}
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>

                    <Heading
                        variant="small"
                        title={t('settings.aiTools.models.catalogTitle')}
                        description={t(
                            'settings.aiTools.models.catalogDescription',
                        )}
                    />

                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('settings.aiTools.models.provider')}
                                </TableHead>
                                <TableHead>
                                    {t('settings.aiTools.models.model')}
                                </TableHead>
                                <TableHead>
                                    {t('settings.aiTools.models.capabilities')}
                                </TableHead>
                                <TableHead>
                                    {t('settings.aiTools.models.statusLabel')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {catalogModels.map((catalogModel) => (
                                <TableRow
                                    key={`${catalogModel.provider}-${catalogModel.model}`}
                                >
                                    <TableCell>
                                        {catalogModel.provider}
                                    </TableCell>
                                    <TableCell className="font-mono">
                                        {catalogModel.model}
                                    </TableCell>
                                    <TableCell>
                                        {catalogModel.capabilities
                                            .map((capability) =>
                                                t(
                                                    `settings.aiTools.models.capability.${capability}`,
                                                ),
                                            )
                                            .join(', ')}
                                    </TableCell>
                                    <TableCell>
                                        <AiModelStatusBadge
                                            status={catalogModel.status}
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
