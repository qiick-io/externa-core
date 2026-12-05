import { useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { DatePicker } from '@/components/admin/date-picker';
import type { ItemPayload } from '@/components/collections/item-form/item-form-helpers';
import type { useItemSchedule } from '@/components/collections/item-form/use-item-schedule';
import { Button } from '@/components/ui/button';
import { toDatetimeLocalValue } from '@/lib/format';

/**
 * Alert shown when the scheduler failed to publish the item, with the
 * server's error and whether the unpublish date was kept.
 */
export function ItemScheduleFailureAlert({
    scheduleError,
    unpublishAt,
}: {
    scheduleError: string;
    unpublishAt: string | null | undefined;
}) {
    const { t } = useTranslation();

    return (
        <div
            className="mb-4 rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-3 text-sm text-destructive"
            data-test="item-schedule-failure"
            role="alert"
        >
            <p className="font-medium">
                {t('collections.itemSchedule.failureTitle')}
            </p>
            <p className="mt-1 text-destructive/90">{scheduleError}</p>
            {unpublishAt ? (
                <p className="mt-1 text-xs text-destructive/80">
                    {t('collections.itemSchedule.failureUnpublishKept')}
                </p>
            ) : null}
        </div>
    );
}

/**
 * Publish / unpublish dates of a versioned item. On the published version the
 * publish date is read-only (when it was published) and only the unpublish
 * date can be scheduled.
 */
export function ItemSchedulePanel({
    item,
    viewingPublished,
    schedule,
}: {
    item: ItemPayload;
    viewingPublished: boolean;
    schedule: ReturnType<typeof useItemSchedule>;
}) {
    const { t } = useTranslation();
    const fields = useRef<HTMLDivElement>(null);

    const save = () => {
        const invalidDate =
            fields.current?.querySelector<HTMLInputElement>('input:invalid');

        if (invalidDate) {
            invalidDate.reportValidity();

            return;
        }

        schedule.saveSchedule();
    };

    return (
        <div
            ref={fields}
            className="mb-4 flex flex-wrap items-end gap-3 rounded-lg border border-sidebar-border/70 bg-muted/20 px-3 py-3 text-sm dark:border-sidebar-border"
            data-test="item-schedule-panel"
        >
            {viewingPublished && !item.published_at ? (
                <div className="flex flex-col gap-1">
                    <span className="text-xs text-muted-foreground">
                        {t('collections.itemSchedule.publishedAt')}
                    </span>
                    <span
                        className="flex h-control min-w-[12.5rem] items-center text-sm text-muted-foreground"
                        data-test="schedule-already-published"
                    >
                        {t('collections.itemSchedule.alreadyPublished')}
                    </span>
                </div>
            ) : (
                <div className="w-full max-w-64">
                    <DatePicker
                        label={t(
                            viewingPublished
                                ? 'collections.itemSchedule.publishedAt'
                                : 'collections.itemSchedule.publishAt',
                        )}
                        value={
                            (viewingPublished
                                ? toDatetimeLocalValue(item.published_at)
                                : schedule.publishAtLocal) || null
                        }
                        data-test={
                            viewingPublished
                                ? 'schedule-published-at'
                                : 'schedule-publish-at'
                        }
                        disabled={viewingPublished}
                        hasTime
                        onChange={(value) =>
                            schedule.setPublishAtLocal(value ?? '')
                        }
                    />
                </div>
            )}
            <div className="w-full max-w-64">
                <DatePicker
                    label={t('collections.itemSchedule.unpublishAt')}
                    value={schedule.unpublishAtLocal || null}
                    data-test="schedule-unpublish-at"
                    hasTime
                    onChange={(value) =>
                        schedule.setUnpublishAtLocal(value ?? '')
                    }
                />
            </div>
            <Button
                type="button"
                variant="secondary"
                disabled={schedule.isScheduling}
                data-test="schedule-save"
                onClick={save}
            >
                {t('collections.itemSchedule.save')}
            </Button>
            {(viewingPublished
                ? item.unpublish_at
                : item.publish_at || item.unpublish_at) && (
                <Button
                    type="button"
                    variant="outline"
                    disabled={schedule.isScheduling}
                    data-test="schedule-clear"
                    onClick={schedule.clearSchedule}
                >
                    {t('collections.itemSchedule.cancel')}
                </Button>
            )}
        </div>
    );
}
