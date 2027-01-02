import { Head, router } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { LogOut, Monitor } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import type { LaravelPaginated } from '@/lib/pagination';
import { normalizePaginated } from '@/lib/pagination';
import {
    destroy,
    destroyOthers,
    index as sessionsIndex,
} from '@/routes/sessions';
import { edit as editProfile } from '@/routes/profile';

/** A signed-in browser of the current user (Settings → Sessions). */
type BrowserSession = {
    publicId: string;
    ipAddress: string | null;
    browser: string;
    platform: string;
    isCurrentDevice: boolean;
    /** Unix seconds. */
    lastActiveAt: number;
};

/**
 * Settings → Sessions: the browsers signed in to this account, a page at a time,
 * with sign-out per browser and for all other browsers.
 */
export default function Sessions({
    sessions: sessionsProp,
    hasOtherSessions,
}: {
    sessions: LaravelPaginated<BrowserSession>;
    hasOtherSessions: boolean;
}) {
    const paginatedSessions = normalizePaginated(sessionsProp);
    const sessions = paginatedSessions.data;
    const { t, i18n } = useTranslation();
    const title = t('settingsNavigation.items.sessions');
    const [sessionToRevoke, setSessionToRevoke] =
        useState<BrowserSession | null>(null);
    const [isRevokingOthers, setIsRevokingOthers] = useState(false);
    const [isConfirming, setIsConfirming] = useState(false);

    const relativeTime = useMemo(
        () => new Intl.RelativeTimeFormat(i18n.language, { numeric: 'auto' }),
        [i18n.language],
    );

    const formatLastActive = (unixSeconds: number): string => {
        const deltaSeconds = Math.round(unixSeconds - Date.now() / 1000);
        const absoluteSeconds = Math.abs(deltaSeconds);

        if (absoluteSeconds < 60) {
            return relativeTime.format(deltaSeconds, 'second');
        }

        if (absoluteSeconds < 3600) {
            return relativeTime.format(Math.round(deltaSeconds / 60), 'minute');
        }

        if (absoluteSeconds < 86400) {
            return relativeTime.format(Math.round(deltaSeconds / 3600), 'hour');
        }

        return relativeTime.format(Math.round(deltaSeconds / 86400), 'day');
    };

    const confirmRevoke = () => {
        const visit = sessionToRevoke
            ? destroy(sessionToRevoke.publicId)
            : destroyOthers();

        setIsConfirming(true);
        setSessionToRevoke(null);
        setIsRevokingOthers(false);
        router.visit(visit, {
            preserveScroll: true,
            onFinish: () => setIsConfirming(false),
        });
    };

    const columns: ColumnDef<BrowserSession>[] = [
        {
            id: 'name',
            header: t('settings.sessions.columns.browser'),
            cell: ({ row }) => {
                const session = row.original;

                return (
                    <div className="flex items-center gap-2">
                        <Monitor
                            className="size-4 shrink-0 text-muted-foreground"
                            aria-hidden
                        />
                        <TruncatedText
                            className="font-medium"
                            text={t('settings.sessions.browserOnPlatform', {
                                browser: session.browser,
                                platform: session.platform,
                            })}
                        />
                        {session.isCurrentDevice ? (
                            <Badge variant="success">
                                {t('settings.sessions.thisDevice')}
                            </Badge>
                        ) : null}
                    </div>
                );
            },
        },
        {
            id: 'ip_address',
            header: t('settings.sessions.columns.ipAddress'),
            meta: { cellClassName: 'font-mono text-xs text-muted-foreground' },
            cell: ({ row }) => row.original.ipAddress ?? '—',
        },
        {
            id: 'last_active_at',
            header: t('settings.sessions.columns.lastActive'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row }) => formatLastActive(row.original.lastActiveAt),
        },
        {
            id: 'actions',
            size: 40,
            header: () => (
                <span className="sr-only">
                    {t('settings.sessions.signOut')}
                </span>
            ),
            meta: { headerClassName: 'w-10', cellClassName: 'text-right' },
            cell: ({ row }) =>
                row.original.isCurrentDevice ? null : (
                    <DataTableRowActions label={t('settings.sessions.signOut')}>
                        <HeaderIconButton
                            variant="ghost"
                            size="icon-sm"
                            label={t('settings.sessions.signOut')}
                            disabled={isConfirming}
                            onClick={() => setSessionToRevoke(row.original)}
                        >
                            <LogOut />
                        </HeaderIconButton>
                    </DataTableRowActions>
                ),
        },
    ];

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settings.layout.title'), href: editProfile() },
                { title, href: sessionsIndex() },
            ]}
        >
            <SettingsLayout wide>
                <Head title={title} />

                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.sessions.description')}
                    />

                    {sessions.length === 0 ? (
                        <PageEmptyState
                            compact
                            icon={Monitor}
                            title={t('settings.sessions.emptyTitle')}
                            description={t(
                                'settings.sessions.emptyDescription',
                            )}
                        />
                    ) : (
                        <DataTable
                            columns={columns}
                            data={sessions}
                            pagination={paginatedSessions}
                            getRowId={(session) => session.publicId}
                            columnPinning={{
                                left: ['name'],
                                right: ['actions'],
                            }}
                        />
                    )}

                    {hasOtherSessions ? (
                        <div className="flex justify-end">
                            <Button
                                variant="destructive"
                                disabled={isConfirming}
                                onClick={() => setIsRevokingOthers(true)}
                                data-test="sign-out-other-sessions"
                            >
                                <LogOut />
                                {t('settings.sessions.signOutOthers')}
                            </Button>
                        </div>
                    ) : null}
                </div>

                <ConfirmDestructiveDialog
                    open={sessionToRevoke !== null || isRevokingOthers}
                    onOpenChange={(isOpen) => {
                        if (!isOpen) {
                            setSessionToRevoke(null);
                            setIsRevokingOthers(false);
                        }
                    }}
                    title={
                        isRevokingOthers
                            ? t('settings.sessions.confirm.othersTitle')
                            : t('settings.sessions.confirm.title')
                    }
                    description={
                        isRevokingOthers
                            ? t('settings.sessions.confirm.othersDescription')
                            : t('settings.sessions.confirm.description')
                    }
                    confirmLabel={t('settings.sessions.signOut')}
                    onConfirm={confirmRevoke}
                />
            </SettingsLayout>
        </AppLayout>
    );
}
