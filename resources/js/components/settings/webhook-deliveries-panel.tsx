import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Item, ItemContent, ItemTitle } from '@/components/ui/item';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { formatDateTime } from '@/lib/format';
import type { WebhookDeliveryEntry, WebhookDeliverySummary } from '@/types';

function formatAt(value: string): string {
    return formatDateTime(value);
}

function DeliveryCard({
    title,
    entry,
    tone,
    dataTest,
}: {
    title: string;
    entry: WebhookDeliveryEntry | null;
    tone: 'success' | 'error';
    dataTest: string;
}) {
    const { t } = useTranslation();

    return (
        <Item
            variant="outline"
            size="sm"
            className="items-start p-3"
            data-test={dataTest}
        >
            <ItemContent className="min-w-0">
                <ItemTitle>{title}</ItemTitle>
                {entry === null ? (
                    <p className="text-sm text-muted-foreground">
                        {t('settings.project.webhookDeliveryNone')}
                    </p>
                ) : (
                    <>
                        <p className="text-sm">
                            <code className="font-mono">{entry.type}</code>{' '}
                            <span className="text-muted-foreground">
                                · {formatAt(entry.at)}
                            </span>
                        </p>
                        {tone === 'error' && entry.message ? (
                            <p className="text-sm break-words text-destructive">
                                {entry.message}
                            </p>
                        ) : null}
                        <p className="font-mono text-xs text-muted-foreground">
                            {entry.event_id} ·{' '}
                            {t('settings.project.webhookDeliveryAttempts', {
                                count: entry.attempts,
                            })}
                            {entry.status !== null
                                ? ` · HTTP ${entry.status}`
                                : ''}
                        </p>
                    </>
                )}
            </ItemContent>
        </Item>
    );
}

/**
 * Last success / last error cards plus the recent delivery ring buffer.
 */
export function WebhookDeliveryStatus({
    deliveries,
}: {
    deliveries: WebhookDeliverySummary;
}) {
    const { t } = useTranslation();

    return (
        <div className="grid gap-3">
            <Label>{t('settings.project.webhookDeliveryTitle')}</Label>
            <div className="grid gap-3 sm:grid-cols-2">
                <DeliveryCard
                    title={t('settings.project.webhookLastSuccess')}
                    entry={deliveries.last_success}
                    tone="success"
                    dataTest="project-webhook-last-success"
                />
                <DeliveryCard
                    title={t('settings.project.webhookLastError')}
                    entry={deliveries.last_error}
                    tone="error"
                    dataTest="project-webhook-last-error"
                />
            </div>
            {deliveries.recent.length > 0 ? (
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>
                                {t('settings.project.webhookDeliveryWhen')}
                            </TableHead>
                            <TableHead>
                                {t('settings.project.webhookEventType')}
                            </TableHead>
                            <TableHead>
                                {t('settings.project.webhookDeliveryOutcome')}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody className="[&_td]:h-10">
                        {deliveries.recent.map((entry) => (
                            <TableRow key={`${entry.event_id}-${entry.at}`}>
                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                    {formatAt(entry.at)}
                                </TableCell>
                                <TableCell>
                                    <code className="font-mono">
                                        {entry.type}
                                    </code>
                                </TableCell>
                                <TableCell>
                                    <Tooltip>
                                        <TooltipTrigger asChild>
                                            <Badge
                                                data-slot="badge"
                                                variant={
                                                    entry.outcome === 'success'
                                                        ? 'secondary'
                                                        : 'destructive'
                                                }
                                            >
                                                {entry.outcome === 'success'
                                                    ? t(
                                                          'settings.project.webhookOutcomeSuccess',
                                                      )
                                                    : t(
                                                          'settings.project.webhookOutcomeFailed',
                                                      )}
                                            </Badge>
                                        </TooltipTrigger>
                                        {entry.message ? (
                                            <TooltipContent className="max-w-sm">
                                                {entry.message}
                                            </TooltipContent>
                                        ) : null}
                                    </Tooltip>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            ) : null}
        </div>
    );
}
