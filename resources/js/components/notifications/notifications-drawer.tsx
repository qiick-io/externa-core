import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import {
    Item,
    ItemContent,
    ItemDescription,
    ItemFooter,
    ItemGroup,
    ItemTitle,
} from '@/components/ui/item';
import { ScrollArea } from '@/components/ui/scroll-area';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { downloadPreparedZipUrl } from '@/lib/files-api';
import { formatDateTime } from '@/lib/format';
import {
    fetchNotifications,
    markNotificationsRead,
    markNotificationsUnread,
    notifyNotificationsUpdated,
} from '@/lib/notifications-api';
import type { AppNotification } from '@/lib/notifications-api';
import { cn } from '@/lib/utils';
import files from '@/routes/files';

type NotificationsDrawerProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onUnreadCountChange: (count: number) => void;
};

function notificationTitle(notification: AppNotification): string {
    return (
        notification.data.title ??
        (notification.data.type === 'file_duplication_failed'
            ? 'File duplication failed'
            : notification.data.type === 'file_zip_failed'
              ? 'Zip preparation failed'
              : notification.data.type === 'chat' ||
                  notification.data.type === 'item_chat' ||
                  notification.data.type === 'item_comment'
                ? 'New message'
                : 'Notification')
    );
}

function notificationBody(notification: AppNotification): string {
    return notification.data.body ?? '';
}

function chatHref(notification: AppNotification): string | null {
    if (
        notification.data.type !== 'chat' &&
        notification.data.type !== 'item_chat' &&
        notification.data.type !== 'item_comment'
    ) {
        return null;
    }

    if (typeof notification.data.url === 'string') {
        return notification.data.url;
    }

    const collectionId = notification.data.collection_id;
    const itemId = notification.data.item_id;

    if (typeof collectionId === 'number' && typeof itemId === 'number') {
        return `/collections/${collectionId}/items/${itemId}?chat=1`;
    }

    return null;
}

function zipDownloadHref(notification: AppNotification): string | null {
    if (notification.data.type !== 'file_zip_ready') {
        return null;
    }

    if (typeof notification.data.download_url === 'string') {
        return notification.data.download_url;
    }

    if (typeof notification.data.job_id === 'string') {
        return downloadPreparedZipUrl(notification.data.job_id);
    }

    return null;
}

/**
 * Drawer listing user notifications.
 * @param {*} props - Component props.
 * @returns {JSX.Element}
 */
export function NotificationsDrawer({
    open,
    onOpenChange,
    onUnreadCountChange,
}: NotificationsDrawerProps) {
    const { t } = useTranslation();
    const [notifications, setNotifications] = useState<AppNotification[]>([]);
    const [isLoading, setIsLoading] = useState(false);
    const [isMutating, setIsMutating] = useState(false);

    const hasUnread = notifications.some(
        (notification) => notification.read_at === null,
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        let cancelled = false;

        const load = async (): Promise<void> => {
            setIsLoading(true);

            try {
                const payload = await fetchNotifications(1);

                if (cancelled) {
                    return;
                }

                setNotifications(payload.data);
            } finally {
                if (!cancelled) {
                    setIsLoading(false);
                }
            }
        };

        void load();

        return () => {
            cancelled = true;
        };
    }, [open]);

    const applyUnreadCount = (unreadCount: number): void => {
        onUnreadCountChange(unreadCount);
        notifyNotificationsUpdated();
    };

    const handleMarkAllRead = async (): Promise<void> => {
        if (isMutating || !hasUnread) {
            return;
        }

        setIsMutating(true);

        try {
            const unreadCount = await markNotificationsRead({ all: true });
            setNotifications((current) =>
                current.map((notification) => ({
                    ...notification,
                    read_at: notification.read_at ?? new Date().toISOString(),
                })),
            );
            applyUnreadCount(unreadCount);
        } finally {
            setIsMutating(false);
        }
    };

    const handleMarkUnread = async (id: string): Promise<void> => {
        if (isMutating) {
            return;
        }

        setIsMutating(true);

        try {
            const unreadCount = await markNotificationsUnread([id]);
            setNotifications((current) =>
                current.map((notification) =>
                    notification.id === id
                        ? { ...notification, read_at: null }
                        : notification,
                ),
            );
            applyUnreadCount(unreadCount);
        } finally {
            setIsMutating(false);
        }
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="w-full sm:max-w-md">
                <SheetHeader>
                    <SheetTitle>{t('notifications.title')}</SheetTitle>
                    <SheetDescription>
                        {t('notifications.description')}
                    </SheetDescription>
                </SheetHeader>

                <div className="flex items-center justify-end px-4 pb-2">
                    <Button
                        type="button"
                        variant="ghost"
                        className="text-muted-foreground hover:text-foreground"
                        disabled={isMutating || isLoading || !hasUnread}
                        onClick={() => void handleMarkAllRead()}
                        data-test="notifications-mark-all-read"
                    >
                        {t('notifications.markAllRead')}
                    </Button>
                </div>

                <ScrollArea className="min-h-0 flex-1">
                    <ItemGroup className="gap-2 px-4 pb-4">
                        {isLoading ? (
                            <div className="flex flex-col items-center gap-2 py-6 text-sm text-muted-foreground">
                                <Spinner className="size-5" />
                                {t('notifications.loading')}
                            </div>
                        ) : null}

                        {!isLoading && notifications.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('notifications.empty')}
                            </p>
                        ) : null}

                        {notifications.map((notification) => {
                            const folderId = notification.data.folder_id;
                            const zipHref = zipDownloadHref(notification);
                            const chatUrl = chatHref(notification);
                            const isUnread = notification.read_at === null;

                            return (
                                <Item
                                    key={notification.id}
                                    role="listitem"
                                    variant="outline"
                                    size="sm"
                                    className={cn(
                                        'gap-1 p-3',
                                        isUnread && 'bg-muted/40',
                                    )}
                                    data-unread={isUnread || undefined}
                                >
                                    <ItemContent>
                                        <ItemTitle>
                                            {notificationTitle(notification)}
                                        </ItemTitle>
                                        {notificationBody(notification) ? (
                                            <ItemDescription className="line-clamp-none">
                                                {notificationBody(notification)}
                                            </ItemDescription>
                                        ) : null}
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            {formatDateTime(
                                                notification.created_at,
                                            )}
                                        </p>
                                    </ItemContent>
                                    <ItemFooter className="flex-wrap justify-start gap-x-3 gap-y-1">
                                        {typeof folderId === 'number' ? (
                                            <Button
                                                asChild
                                                variant="link"
                                                className="h-auto px-0 text-muted-foreground hover:text-foreground"
                                            >
                                                <Link
                                                    href={files.index.url(
                                                        folderId,
                                                    )}
                                                    onClick={() =>
                                                        onOpenChange(false)
                                                    }
                                                >
                                                    {t(
                                                        'notifications.openFolder',
                                                    )}
                                                </Link>
                                            </Button>
                                        ) : null}
                                        {chatUrl ? (
                                            <Button
                                                asChild
                                                variant="link"
                                                className="h-auto px-0 text-muted-foreground hover:text-foreground"
                                            >
                                                <Link
                                                    href={chatUrl}
                                                    onClick={() =>
                                                        onOpenChange(false)
                                                    }
                                                >
                                                    {t(
                                                        'notifications.openChat',
                                                    )}
                                                </Link>
                                            </Button>
                                        ) : null}
                                        {zipHref ? (
                                            <Button
                                                asChild
                                                variant="link"
                                                className="h-auto px-0 text-muted-foreground hover:text-foreground"
                                            >
                                                <a
                                                    href={zipHref}
                                                    onClick={() =>
                                                        onOpenChange(false)
                                                    }
                                                >
                                                    {t(
                                                        'notifications.downloadZip',
                                                    )}
                                                </a>
                                            </Button>
                                        ) : null}
                                        {!isUnread ? (
                                            <Button
                                                type="button"
                                                variant="link"
                                                className="h-auto px-0 text-muted-foreground hover:text-foreground"
                                                disabled={isMutating}
                                                onClick={() =>
                                                    void handleMarkUnread(
                                                        notification.id,
                                                    )
                                                }
                                                data-test="notifications-mark-unread"
                                            >
                                                {t('notifications.markUnread')}
                                            </Button>
                                        ) : null}
                                    </ItemFooter>
                                </Item>
                            );
                        })}
                    </ItemGroup>
                </ScrollArea>
            </SheetContent>
        </Sheet>
    );
}
