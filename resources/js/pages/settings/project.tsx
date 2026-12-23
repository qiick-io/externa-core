import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import { Form, Head } from '@inertiajs/react';
import { useMemo } from 'react';
import type {} from 'react';
import { useTranslation } from 'react-i18next';
import ProjectSettingsController from '@/actions/App/Http/Controllers/Settings/ProjectSettingsController';
import Heading from '@/components/heading';
import { ActivityRetentionSection } from '@/components/settings/activity-retention-section';
import { SettingsFormActions } from '@/components/settings-form-actions';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Separator } from '@/components/ui/separator';
import { Textarea } from '@/components/ui/textarea';
import { useSettingsFormState } from '@/hooks/use-settings-form-state';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editProject } from '@/routes/project';
import { edit as editProfile } from '@/routes/profile';
import type {
    ActivityRetention,
    ActivityRetentionReadiness,
    BreadcrumbItem,
    ProjectSettingsForm,
} from '@/types';
import { examplePlaceholder } from '@/lib/example-placeholder';

type GeneralProjectSettings = Pick<
    ProjectSettingsForm,
    | 'app_name'
    | 'name'
    | 'description'
    | 'url'
    | 'report_issue_url'
    | 'report_bug_url'
    | 'report_error_url'
    | 'activity_keep_latest'
    | 'activity_retention_days'
    | 'activity_max_rows'
>;

type Props = {
    project: GeneralProjectSettings;
    organisationName: string;
    activityRetention: ActivityRetention;
    activityRetentionReadiness?: ActivityRetentionReadiness;
};

function buildFormState(
    project: GeneralProjectSettings,
    organisationName: string,
) {
    return {
        organisation_name: organisationName,
        app_name: project.app_name ?? project.name ?? '',
        description: project.description ?? '',
        url: project.url ?? '',
        report_issue_url: project.report_issue_url ?? '',
        report_bug_url: project.report_bug_url ?? '',
        report_error_url: project.report_error_url ?? '',
        activity_keep_latest: String(project.activity_keep_latest),
        activity_retention_days: String(project.activity_retention_days),
        activity_max_rows: String(project.activity_max_rows ?? ''),
    };
}

/**
 * General project settings (identity, reporting links, activity log retention).
 */
export default function ProjectSettingsPage({
    project,
    organisationName,
    activityRetention,
    activityRetentionReadiness,
}: Props) {
    const { t } = useTranslation();
    const initialForm = useMemo(
        () => buildFormState(project, organisationName),
        [project, organisationName],
    );
    const { form, setForm, isDirty, markSaved } =
        useSettingsFormState(initialForm);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settings.layout.title'), href: editProfile() },
        {
            title: t('settings.project.breadcrumb'),
            href: editProject(),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.project.head')} />

            <h1 className="sr-only">{t('settings.project.head')}</h1>

            <SettingsLayout>
                <Form
                    {...ProjectSettingsController.update.form()}
                    options={{ preserveScroll: true }}
                    className="space-y-12"
                    onSuccess={markSaved}
                    noValidate
                >
                    {({ processing, recentlySuccessful, errors }) => (
                        <>
                            <FormValidationFocus
                                summary={t('a11y.fixHighlightedFields')}
                                errors={errors}
                                isProcessing={processing}
                            />
                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t('settings.project.generalTitle')}
                                    description={t(
                                        'settings.project.generalDescription',
                                    )}
                                />

                                <FieldGroup className="gap-6">
                                    <Field
                                        data-invalid={
                                            errors.organisation_name
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="organisation_name">
                                            {t(
                                                'settings.project.organisationName',
                                            )}
                                        </FieldLabel>
                                        <Input
                                            id="organisation_name"
                                            name="organisation_name"
                                            value={form.organisation_name}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    organisation_name:
                                                        event.target.value,
                                                }))
                                            }
                                            required
                                            aria-invalid={
                                                errors.organisation_name
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby={
                                                errors.organisation_name
                                                    ? 'organisation-name-error'
                                                    : undefined
                                            }
                                        />
                                        <FieldError id="organisation-name-error">
                                            {errors.organisation_name}
                                        </FieldError>
                                    </Field>
                                    <Field
                                        data-invalid={
                                            errors.app_name || errors.name
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="app_name">
                                            {t('settings.project.name')}
                                        </FieldLabel>
                                        <Input
                                            id="app_name"
                                            name="app_name"
                                            value={form.app_name}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    app_name:
                                                        event.target.value,
                                                }))
                                            }
                                            aria-invalid={
                                                errors.app_name || errors.name
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby={
                                                errors.app_name || errors.name
                                                    ? 'project-name-error'
                                                    : undefined
                                            }
                                        />
                                        <FieldError id="project-name-error">
                                            {errors.app_name ?? errors.name}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.description
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="description">
                                            {t('settings.project.description')}
                                        </FieldLabel>
                                        <Textarea
                                            id="description"
                                            name="description"
                                            value={form.description}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    description:
                                                        event.target.value,
                                                }))
                                            }
                                            aria-invalid={
                                                errors.description
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby={
                                                errors.description
                                                    ? 'project-description-error'
                                                    : undefined
                                            }
                                        />
                                        <FieldError id="project-description-error">
                                            {errors.description}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.url ? true : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="url">
                                            {t('settings.project.url')}
                                        </FieldLabel>
                                        <Input
                                            id="url"
                                            name="url"
                                            type="url"
                                            value={form.url}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    url: event.target.value,
                                                }))
                                            }
                                            placeholder={examplePlaceholder(
                                                'https://example.com',
                                            )}
                                            aria-invalid={
                                                errors.url ? true : undefined
                                            }
                                            aria-describedby={
                                                errors.url
                                                    ? 'project-url-error'
                                                    : undefined
                                            }
                                        />
                                        <FieldError id="project-url-error">
                                            {errors.url}
                                        </FieldError>
                                    </Field>
                                </FieldGroup>
                            </div>

                            <Separator />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t('settings.project.reportingTitle')}
                                    description={t(
                                        'settings.project.reportingDescription',
                                    )}
                                />

                                <FieldGroup className="gap-6">
                                    {(
                                        [
                                            [
                                                'report_issue_url',
                                                t(
                                                    'settings.project.reportIssueUrl',
                                                ),
                                                'project-report-issue-url-error',
                                            ],
                                            [
                                                'report_bug_url',
                                                t(
                                                    'settings.project.reportBugUrl',
                                                ),
                                                'project-report-bug-url-error',
                                            ],
                                            [
                                                'report_error_url',
                                                t(
                                                    'settings.project.reportErrorUrl',
                                                ),
                                                'project-report-error-url-error',
                                            ],
                                        ] as const
                                    ).map(([field, label, errorId]) => (
                                        <Field
                                            key={field}
                                            data-invalid={
                                                errors[field] ? true : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor={field}>
                                                {label}
                                            </FieldLabel>
                                            <Input
                                                id={field}
                                                name={field}
                                                type="url"
                                                value={form[field]}
                                                onChange={(event) =>
                                                    setForm((current) => ({
                                                        ...current,
                                                        [field]:
                                                            event.target.value,
                                                    }))
                                                }
                                                aria-invalid={
                                                    errors[field]
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors[field]
                                                        ? errorId
                                                        : undefined
                                                }
                                            />
                                            <FieldError id={errorId}>
                                                {errors[field]}
                                            </FieldError>
                                        </Field>
                                    ))}
                                </FieldGroup>
                            </div>

                            <Separator />

                            <ActivityRetentionSection
                                values={form}
                                onChange={(field, value) =>
                                    setForm((current) => ({
                                        ...current,
                                        [field]: value,
                                    }))
                                }
                                retention={activityRetention}
                                readiness={activityRetentionReadiness}
                                errors={errors}
                            />

                            <SettingsFormActions
                                processing={processing}
                                recentlySuccessful={recentlySuccessful}
                                isDirty={isDirty}
                                data-test="project-settings-save"
                            />
                        </>
                    )}
                </Form>
            </SettingsLayout>
        </AppLayout>
    );
}
