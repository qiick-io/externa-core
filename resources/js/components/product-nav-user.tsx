import { router, usePage } from '@inertiajs/react';
import type { ConnectionState } from '@/components/realtime/connection-dot';
import { NavUser } from '@/components/nav-user';
import { UserMenuContent } from '@/components/user-menu-content';
import { useAccessibilityPreferences } from '@/hooks/use-accessibility-preferences';
import { useAppearance } from '@/hooks/use-appearance';
import { useEchoConnection } from '@/hooks/use-echo-connection';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { clearCommandPaletteRecents } from '@/lib/command-palette-recents';
import type { EchoConnectionState } from '@/lib/echo';
import { formatUserDisplayName } from '@/lib/format';
import i18n from '@/lib/i18n';
import { logout } from '@/routes';
import { update as updateLocale } from '@/routes/locale';
import { edit as editProfile } from '@/routes/profile';
import { resetChatStore } from '@/stores/chat/reset';
import type { User } from '@/types';

/** Map Externa's Echo states onto the registry ConnectionDot contract. */
function toConnectionState(state: EchoConnectionState): ConnectionState {
    if (
        state === 'connected' ||
        state === 'connecting' ||
        state === 'disabled'
    ) {
        return state;
    }

    return 'offline';
}

const DEFAULT_REPORT_BUG_URL =
    'https://github.com/qiick-io/externa-core/issues/new?template=bug_report.yml';

const GITHUB_COMMIT_URL = 'https://github.com/qiick-io/externa-core/commit';

/**
 * Map the shared Inertia user into the registry NavUser shape.
 */
function toNavUserData(user: User) {
    return {
        id: user.id,
        name:
            formatUserDisplayName(user.first_name, user.last_name) ||
            user.email,
        email: user.email,
        avatar: user.avatar ?? null,
    };
}

/**
 * Bind the shared user menu to Externa routes, locale, appearance and
 * accessibility preferences, including Report a Bug.
 */
function ProductUserMenuContent() {
    const page = usePage();
    const { user } = page.props.auth;
    const { locale, availableLocales, projectSettings } = page.props;
    const closeMobileNavigation = useMobileNavigation();
    const { appearance, updateAppearance } = useAppearance();
    const {
        highContrastEnabled,
        reduceMotionEnabled,
        toggleHighContrast,
        toggleReduceMotion,
    } = useAccessibilityPreferences();

    if (!user) {
        return null;
    }

    const reportBugHref =
        projectSettings?.reportBugUrl?.trim() || DEFAULT_REPORT_BUG_URL;

    const handleLocaleChange = (next: string) => {
        if (next === locale) {
            return;
        }

        router.patch(
            updateLocale.url(),
            { locale: next },
            {
                preserveScroll: true,
                onSuccess: () => {
                    void i18n.changeLanguage(next).then(() => {
                        document.documentElement.lang = next.replace('_', '-');
                    });
                },
            },
        );
    };

    return (
        <UserMenuContent
            user={toNavUserData(user)}
            settingsHref={editProfile()}
            logoutHref={logout()}
            reportBugHref={reportBugHref}
            onNavigate={closeMobileNavigation}
            onLogout={() => {
                resetChatStore();
                clearCommandPaletteRecents();
                router.flushAll();
            }}
            locale={{
                current: locale,
                options: availableLocales,
                onChange: handleLocaleChange,
            }}
            appearance={{ value: appearance, onChange: updateAppearance }}
            accessibility={{
                highContrast: highContrastEnabled,
                reduceMotion: reduceMotionEnabled,
                onToggleHighContrast: toggleHighContrast,
                onToggleReduceMotion: toggleReduceMotion,
            }}
        />
    );
}

/**
 * Compose the registry sidebar user menu with Externa's version line and
 * realtime connection state.
 */
export function ProductNavUser() {
    const page = usePage();
    const { user } = page.props.auth;
    const { appVersion, appBuild } = page.props;
    const connectionState = toConnectionState(useEchoConnection());

    const build =
        typeof appBuild === 'string' && /^[0-9a-f]{7,40}$/i.test(appBuild)
            ? {
                  id: appBuild.slice(0, 7),
                  url: `${GITHUB_COMMIT_URL}/${appBuild}`,
              }
            : typeof appBuild === 'string' && appBuild !== ''
              ? { id: appBuild }
              : undefined;

    return (
        <NavUser
            user={user ? toNavUserData(user) : null}
            connectionState={connectionState}
            version={appVersion || 'dev'}
            build={build}
        >
            <ProductUserMenuContent />
        </NavUser>
    );
}
