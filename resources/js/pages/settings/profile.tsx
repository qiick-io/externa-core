import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import { Form, Head, Link, usePage } from '@inertiajs/react';
import { Volume2, CircleCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import NotificationPreferencesController from '@/actions/App/Http/Controllers/Settings/NotificationPreferencesController';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser from '@/components/delete-user';
import Heading from '@/components/heading';
import ProfileLocaleFields from '@/components/settings/profile-locale-fields';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Alert, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { useAppearance } from '@/hooks/use-appearance';
import type { Appearance } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { downloadWithIdentity } from '@/lib/identity-confirmation';
import {
    playTestSound,
    setNotificationSoundPrefs,
    unlockNotificationSound,
} from '@/lib/notification-sound';
import { toast } from '@/lib/toast';
import { wayfinderInertiaFormProps } from '@/lib/wayfinder-form';
import { edit, exportMethod as exportPersonalData } from '@/routes/profile';
import { send } from '@/routes/verification';
import type { BreadcrumbItem } from '@/types';

type NotificationSounds = {
    sound_chat_enabled: boolean;
    sound_notifications_enabled: boolean;
};

const APPEARANCE_OPTIONS: readonly Appearance[] = ['light', 'dark', 'system'];

/** Change the appearance of this browser without editing the instance theme. */
function PersonalAppearance() {
    const { t } = useTranslation();
    const { appearance, updateAppearance } = useAppearance();

    return (
        <Field>
            <FieldLabel htmlFor="personal-appearance">
                {t('settings.profile.personalAppearance')}
            </FieldLabel>
            <Select
                value={appearance}
                onValueChange={(value) => {
                    const selected = APPEARANCE_OPTIONS.find(
                        (option) => option === value,
                    );

                    if (selected) {
                        updateAppearance(selected);
                    }
                }}
            >
                <SelectTrigger
                    id="personal-appearance"
                    aria-describedby="personal-appearance-description"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {APPEARANCE_OPTIONS.map((option) => (
                        <SelectItem key={option} value={option}>
                            {t(`settings.appearance.${option}`)}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <FieldDescription id="personal-appearance-description">
                {t('settings.profile.personalAppearanceDescription')}
            </FieldDescription>
        </Field>
    );
}

/**
 * User profile settings page.
 */
export default function Profile({
    isEmailVerificationPending,
    status,
    notificationSounds,
    timezones,
}: {
    isEmailVerificationPending: boolean;
    status?: string;
    notificationSounds: NotificationSounds;
    timezones: string[];
}) {
    const { t } = useTranslation();
    const { auth, availableLocales, locale: pageLocale } = usePage().props;
    const user = auth.user;
    const [soundChatEnabled, setSoundChatEnabled] = useState(
        notificationSounds.sound_chat_enabled,
    );
    const [soundNotificationsEnabled, setSoundNotificationsEnabled] = useState(
        notificationSounds.sound_notifications_enabled,
    );

    // Keep local toggles + module prefs in sync after Inertia save/shared props refresh.
    useEffect(() => {
        setSoundChatEnabled(notificationSounds.sound_chat_enabled);
        setSoundNotificationsEnabled(
            notificationSounds.sound_notifications_enabled,
        );
        setNotificationSoundPrefs(notificationSounds);
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- sync from primitive sound prefs only
    }, [
        notificationSounds.sound_chat_enabled,
        notificationSounds.sound_notifications_enabled,
    ]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settings.layout.title'), href: edit() },
        {
            title: t('settings.profile.breadcrumb'),
            href: edit(),
        },
    ];

    if (!user) {
        return null;
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.profile.head')} />

            <SettingsLayout>
                <div className="space-y-12">
                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('settings.profile.title')}
                            description={t('settings.profile.description')}
                        />

                        <Form
                            {...wayfinderInertiaFormProps(
                                ProfileController.update,
                                undefined,
                                'patch',
                            )}
                            options={{
                                preserveScroll: true,
                            }}
                            className="space-y-6"
                            noValidate
                            onSubmitCapture={(event) => {
                                const timezoneField =
                                    event.currentTarget.querySelector<HTMLInputElement>(
                                        'input[name="timezone"]',
                                    );

                                // Keep server validation for the other profile fields.
                                if (timezoneField?.checkValidity() === false) {
                                    event.preventDefault();
                                    event.stopPropagation();
                                }
                            }}
                        >
                            {({ processing, recentlySuccessful, errors }) => (
                                <>
                                    <FormValidationFocus
                                        summary={t('a11y.fixHighlightedFields')}
                                        errors={errors}
                                        isProcessing={processing}
                                    />
                                    <FieldGroup className="gap-6">
                                        <Field
                                            data-invalid={
                                                errors.first_name
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="first_name">
                                                {t('common.firstName')}
                                            </FieldLabel>

                                            <Input
                                                id="first_name"
                                                className="mt-1 block w-full"
                                                defaultValue={user.first_name}
                                                name="first_name"
                                                required
                                                autoComplete="given-name"
                                                placeholder={t(
                                                    'common.firstName',
                                                )}
                                                aria-invalid={
                                                    errors.first_name
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.first_name
                                                        ? 'first-name-error'
                                                        : undefined
                                                }
                                            />

                                            <FieldError id="first-name-error">
                                                {errors.first_name}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                errors.last_name
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="last_name">
                                                {t('common.lastName')}
                                            </FieldLabel>

                                            <Input
                                                id="last_name"
                                                className="mt-1 block w-full"
                                                defaultValue={
                                                    user.last_name ?? ''
                                                }
                                                name="last_name"
                                                autoComplete="family-name"
                                                placeholder={t(
                                                    'common.lastName',
                                                )}
                                                aria-invalid={
                                                    errors.last_name
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.last_name
                                                        ? 'last-name-error'
                                                        : undefined
                                                }
                                            />

                                            <FieldError id="last-name-error">
                                                {errors.last_name}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                errors.email ? true : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="email">
                                                {t('common.emailAddress')}
                                            </FieldLabel>

                                            <Input
                                                id="email"
                                                type="email"
                                                className="mt-1 block w-full"
                                                defaultValue={user.email}
                                                name="email"
                                                required
                                                autoComplete="email"
                                                placeholder={t(
                                                    'common.emailAddress',
                                                )}
                                                aria-invalid={
                                                    errors.email
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.email
                                                        ? 'email-change-warning email-error'
                                                        : 'email-change-warning'
                                                }
                                            />

                                            <FieldDescription id="email-change-warning">
                                                {t(
                                                    'settings.profile.emailChangeWarning',
                                                )}
                                            </FieldDescription>
                                            <FieldError id="email-error">
                                                {errors.email}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                errors.username
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="username">
                                                {t('users.form.username')}
                                            </FieldLabel>

                                            <Input
                                                id="username"
                                                className="mt-1 block w-full"
                                                defaultValue={
                                                    typeof user.username ===
                                                    'string'
                                                        ? user.username
                                                        : ''
                                                }
                                                name="username"
                                                autoComplete="username"
                                                placeholder={t(
                                                    'users.form.username',
                                                )}
                                                aria-invalid={
                                                    errors.username
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.username
                                                        ? 'username-error'
                                                        : undefined
                                                }
                                            />

                                            <FieldError id="username-error">
                                                {errors.username}
                                            </FieldError>
                                        </Field>

                                        <ProfileLocaleFields
                                            defaultLocale={
                                                typeof user.locale === 'string'
                                                    ? user.locale
                                                    : pageLocale
                                            }
                                            defaultTimezone={
                                                typeof user.timezone ===
                                                'string'
                                                    ? user.timezone
                                                    : 'UTC'
                                            }
                                            availableLocales={availableLocales}
                                            timezones={timezones}
                                            errors={{
                                                locale: errors.locale,
                                                timezone: errors.timezone,
                                            }}
                                        />
                                    </FieldGroup>

                                    {isEmailVerificationPending && (
                                        <div>
                                            <p className="-mt-4 text-sm text-muted-foreground">
                                                {t(
                                                    'settings.profile.unverified',
                                                )}{' '}
                                                <Link
                                                    href={send()}
                                                    as="button"
                                                    className="text-foreground underline decoration-muted-foreground underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current!"
                                                >
                                                    {t(
                                                        'settings.profile.resend',
                                                    )}
                                                </Link>
                                            </p>

                                            {status ===
                                                'verification-link-sent' && (
                                                <Alert
                                                    variant="success"
                                                    role="status"
                                                    className="mt-2"
                                                >
                                                    <CircleCheck />
                                                    <AlertTitle className="line-clamp-none">
                                                        {t(
                                                            'settings.profile.linkSent',
                                                        )}
                                                    </AlertTitle>
                                                </Alert>
                                            )}
                                        </div>
                                    )}

                                    <SettingsFormActions
                                        processing={processing}
                                        recentlySuccessful={recentlySuccessful}
                                        data-test="update-profile-button"
                                    />
                                </>
                            )}
                        </Form>
                    </div>

                    <Separator />

                    <PersonalAppearance />

                    <Separator />

                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('settings.notificationSounds.title')}
                            description={t(
                                'settings.notificationSounds.description',
                            )}
                        />

                        <Form
                            {...wayfinderInertiaFormProps(
                                NotificationPreferencesController.update,
                                undefined,
                                'patch',
                            )}
                            options={{ preserveScroll: true }}
                            className="space-y-6"
                        >
                            {({ processing, recentlySuccessful, errors }) => (
                                <>
                                    <FormValidationFocus
                                        summary={t('a11y.fixHighlightedFields')}
                                        errors={errors}
                                        isProcessing={processing}
                                    />
                                    <input
                                        type="hidden"
                                        name="sound_chat_enabled"
                                        value={soundChatEnabled ? '1' : '0'}
                                    />
                                    <input
                                        type="hidden"
                                        name="sound_notifications_enabled"
                                        value={
                                            soundNotificationsEnabled
                                                ? '1'
                                                : '0'
                                        }
                                    />

                                    <Field
                                        orientation="horizontal"
                                        data-invalid={
                                            errors.sound_chat_enabled
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <Checkbox
                                            id="sound_chat_enabled"
                                            checked={soundChatEnabled}
                                            onCheckedChange={(value) => {
                                                const enabled = value === true;
                                                setSoundChatEnabled(enabled);
                                                setNotificationSoundPrefs({
                                                    sound_chat_enabled: enabled,
                                                    sound_notifications_enabled:
                                                        soundNotificationsEnabled,
                                                });

                                                if (enabled) {
                                                    unlockNotificationSound();
                                                }
                                            }}
                                            aria-invalid={
                                                errors.sound_chat_enabled
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby={
                                                errors.sound_chat_enabled ||
                                                errors.sound_notifications_enabled
                                                    ? 'notification-sounds-error'
                                                    : 'sound-chat-hint'
                                            }
                                        />
                                        <div className="grid gap-1">
                                            <FieldLabel
                                                htmlFor="sound_chat_enabled"
                                                className="font-normal"
                                            >
                                                {t(
                                                    'settings.notificationSounds.chat',
                                                )}
                                            </FieldLabel>
                                            <FieldDescription id="sound-chat-hint">
                                                {t(
                                                    'settings.notificationSounds.chatHint',
                                                )}
                                            </FieldDescription>
                                        </div>
                                    </Field>

                                    <Field
                                        orientation="horizontal"
                                        data-invalid={
                                            errors.sound_notifications_enabled
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <Checkbox
                                            id="sound_notifications_enabled"
                                            checked={soundNotificationsEnabled}
                                            onCheckedChange={(value) => {
                                                const enabled = value === true;
                                                setSoundNotificationsEnabled(
                                                    enabled,
                                                );
                                                setNotificationSoundPrefs({
                                                    sound_chat_enabled:
                                                        soundChatEnabled,
                                                    sound_notifications_enabled:
                                                        enabled,
                                                });

                                                if (enabled) {
                                                    unlockNotificationSound();
                                                }
                                            }}
                                            aria-invalid={
                                                errors.sound_notifications_enabled
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby={
                                                errors.sound_chat_enabled ||
                                                errors.sound_notifications_enabled
                                                    ? 'notification-sounds-error'
                                                    : 'sound-notifications-hint'
                                            }
                                        />
                                        <div className="grid gap-1">
                                            <FieldLabel
                                                htmlFor="sound_notifications_enabled"
                                                className="font-normal"
                                            >
                                                {t(
                                                    'settings.notificationSounds.notifications',
                                                )}
                                            </FieldLabel>
                                            <FieldDescription id="sound-notifications-hint">
                                                {t(
                                                    'settings.notificationSounds.notificationsHint',
                                                )}
                                            </FieldDescription>
                                        </div>
                                    </Field>

                                    <FieldError id="notification-sounds-error">
                                        {errors.sound_chat_enabled ??
                                            errors.sound_notifications_enabled}
                                    </FieldError>

                                    <div>
                                        <Button
                                            type="button"
                                            variant="primary-outline"
                                            data-test="notification-sounds-test"
                                            onClick={() => {
                                                playTestSound();
                                            }}
                                        >
                                            <Volume2 aria-hidden="true" />
                                            {t(
                                                'settings.notificationSounds.test',
                                            )}
                                        </Button>
                                    </div>

                                    <SettingsFormActions
                                        processing={processing}
                                        recentlySuccessful={recentlySuccessful}
                                        data-test="notification-sounds-save"
                                    />
                                </>
                            )}
                        </Form>
                    </div>

                    <Separator />

                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                            void downloadWithIdentity(
                                exportPersonalData.url(),
                                'personal-data.json',
                            ).catch(() => toast.error(t('errors.500.title')));
                        }}
                    >
                        {t('settings.profile.downloadPersonalData')}
                    </Button>

                    <DeleteUser />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
