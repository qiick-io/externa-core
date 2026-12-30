import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { formatDateTime } from '@/lib/format';
import type { ActivityRetention, ActivityRetentionReadiness } from '@/types';

/** The longest age qiick/laravel-audit accepts (ActivityRetentionService). */
const MAXIMUM_AGE_DAYS = 365000;

type RetentionField =
    | 'activity_keep_latest'
    | 'activity_retention_days'
    | 'activity_max_rows';

type Props = {
    /** Edited as text so an empty limit stays empty; the page owns it for the unsaved changes guard. */
    values: Record<RetentionField, string>;
    onChange: (field: RetentionField, value: string) => void;
    retention: ActivityRetention;
    /** Loaded after the page; undefined until then. */
    readiness?: ActivityRetentionReadiness;
    errors: Partial<Record<RetentionField, string>>;
};

/**
 * Activity log retention fields of the General settings form, with the limits no setting can
 * change, the last purge and the `audit:check` result.
 */
export function ActivityRetentionSection({
    values,
    onChange,
    retention,
    readiness,
    errors,
}: Props) {
    const { t } = useTranslation();
    const { lastPurge } = retention;

    const fields = [
        {
            field: 'activity_keep_latest',
            label: t('settings.activityRetention.keepLatest'),
            hint: t('settings.activityRetention.keepLatestHint', {
                days: retention.securityMinimumAgeDays,
            }),
            min: 0,
            max: undefined,
            isRequired: true,
        },
        {
            field: 'activity_retention_days',
            label: t('settings.activityRetention.maximumAge'),
            hint: t('settings.activityRetention.maximumAgeHint', {
                days: retention.minimumAgeDays,
            }),
            min: retention.minimumAgeDays,
            max: MAXIMUM_AGE_DAYS,
            isRequired: true,
        },
        {
            field: 'activity_max_rows',
            label: t('settings.activityRetention.maximumEntries'),
            hint: t('settings.activityRetention.maximumEntriesHint'),
            min: 1,
            max: undefined,
            isRequired: false,
        },
    ] as const;

    const lastPurgeText = (): string => {
        if (lastPurge === null) {
            return t('settings.activityRetention.lastPurgeNone');
        }

        const date = formatDateTime(lastPurge.at ?? '');

        if (!lastPurge.isSuccessful) {
            return t('settings.activityRetention.lastPurgeFailed', { date });
        }

        return t('settings.activityRetention.lastPurgeSucceeded', {
            date,
            deleted: lastPurge.deletedRows ?? '—',
        });
    };

    const readinessText = (): string => {
        if (readiness === undefined) {
            return t('settings.activityRetention.readinessChecking');
        }

        return readiness.isReady
            ? t('settings.activityRetention.readinessReady')
            : t('settings.activityRetention.readinessFailed');
    };

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.activityRetention.title')}
                description={t('settings.activityRetention.description')}
            />

            <FieldGroup className="gap-6">
                {fields.map(({ field, label, hint, min, max, isRequired }) => (
                    <Field
                        key={field}
                        data-invalid={errors[field] ? true : undefined}
                    >
                        <FieldLabel htmlFor={field}>{label}</FieldLabel>
                        <Input
                            id={field}
                            name={field}
                            type="number"
                            min={min}
                            max={max}
                            required={isRequired}
                            value={values[field]}
                            onChange={(event) =>
                                onChange(field, event.target.value)
                            }
                            aria-invalid={errors[field] ? true : undefined}
                            aria-describedby={
                                errors[field]
                                    ? `${field}-error`
                                    : `${field}-hint`
                            }
                        />
                        <FieldDescription id={`${field}-hint`}>
                            {hint}
                        </FieldDescription>
                        <FieldError id={`${field}-error`}>
                            {errors[field]}
                        </FieldError>
                    </Field>
                ))}
            </FieldGroup>

            <dl className="grid gap-4 text-sm">
                <div className="grid gap-1">
                    <dt className="text-muted-foreground">
                        {t('settings.activityRetention.securityMinimum')}
                    </dt>
                    <dd>
                        {t('settings.activityRetention.securityMinimumText', {
                            days: retention.securityMinimumAgeDays,
                            logs: retention.securityLogNames.join(', '),
                        })}
                    </dd>
                </div>
                <div className="grid gap-1">
                    <dt className="text-muted-foreground">
                        {t('settings.activityRetention.legalHolds')}
                    </dt>
                    <dd>{t('settings.activityRetention.legalHoldsText')}</dd>
                </div>
                <div className="grid gap-1">
                    <dt className="text-muted-foreground">
                        {t('settings.activityRetention.lastPurge')}
                    </dt>
                    <dd data-test="activity-retention-last-purge">
                        {lastPurgeText()}
                        {lastPurge?.hasRemainingWork && (
                            <p>
                                {t(
                                    'settings.activityRetention.lastPurgeRemaining',
                                )}
                            </p>
                        )}
                        {lastPurge?.isOverLimit && (
                            <p>
                                {t(
                                    'settings.activityRetention.lastPurgeOverLimit',
                                )}
                            </p>
                        )}
                    </dd>
                </div>
                <div className="grid gap-1">
                    <dt className="text-muted-foreground">
                        {t('settings.activityRetention.readiness')}
                    </dt>
                    <dd data-test="activity-retention-readiness">
                        <div role="status">
                            {readinessText()}
                            {readiness?.isReady === false && (
                                <p className="font-mono break-words">
                                    {readiness.message}
                                </p>
                            )}
                        </div>
                    </dd>
                </div>
            </dl>
        </div>
    );
}
