import { Head, router, usePage } from '@inertiajs/react';
import {
    MessageSquare,
    MessagesSquare,
    Paperclip,
    Smile,
    TriangleAlert,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { FilterBar } from '@/components/admin/filter-bar';
import type { FilterBarView } from '@/components/admin/filter-bar';
import { ChatComposer } from '@/components/chat/chat-composer';
import { ChatThreadRow } from '@/components/chat/chat-thread-row';
import { NewChatMenu } from '@/components/chat/new-chat-menu';
import { ItemChatDrawer } from '@/components/collections/item-chat-drawer';
import { ChatLayout } from '@/components/layout/chat-layout';
import { PageLayout } from '@/components/layout/page-layout';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { DrawerFooter } from '@/components/ui/drawer';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
} from '@/components/ui/empty';
import { Spinner } from '@/components/ui/spinner';
import { useChatUnread } from '@/hooks/use-chat-unread';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import AppLayout from '@/layouts/app-layout';
import { applyChatUnread, fetchChatThreads } from '@/lib/chat-hub-api';
import type { ChatSummary } from '@/lib/chat-hub-api';
import { filterValuesToParams, parseFilterValues } from '@/lib/filter-bar';
import { resetFilterParams } from '@/lib/filter-bar-reset';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { STRING_LIMITS } from '@/lib/string-limits';
import { toast } from '@/lib/toast';
import { index as chatIndex, show as chatShow } from '@/routes/chat';
import { useChatStore } from '@/stores/chat/store';
import { threadsCacheKey } from '@/stores/chat/types';
import type { BreadcrumbItem } from '@/types';
import type { CollectionFieldRow } from '@/types/collections';

type Props = {
    tab: 'collection' | 'private';
    q: string;
    archived: boolean;
    selectedChat: ChatSummary | null;
    fields: CollectionFieldRow[];
    canCreateDirect: boolean;
};

const noopChatCountChange = (): void => undefined;

/**
 * Chat hub: the two tabs are saved views, the archive switch is a boolean filter, and the
 * search stays local for the debounced thread fetch while its value is mirrored into the URL.
 */
export default function ChatHubPage({
    tab: tabProp,
    q: qProp,
    archived: archivedProp,
    selectedChat,
    fields,
    canCreateDirect,
}: Props) {
    const { t } = useTranslation();
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('nav.chat'), href: chatIndex.url() },
    ];
    const page = usePage();
    const viewerId = page.props.auth.user?.id ?? 0;
    const unread = useChatUnread();
    const [tab, setTab] = useState<'collection' | 'private'>(tabProp);
    const [showArchived, setShowArchived] = useState(archivedProp);
    const [q, setQ] = useState(qProp);
    const [debouncedQ, setDebouncedQ] = useState(qProp);
    const selectedChatIdRef = useRef<string | null>(selectedChat?.id ?? null);

    const cacheKey = threadsCacheKey(
        tab,
        debouncedQ,
        tab === 'private' && showArchived,
    );
    const entry = useChatStore((state) => state.threadsByKey[cacheKey]);
    const setThreads = useChatStore((state) => state.setThreads);
    const setThreadsStatus = useChatStore((state) => state.setThreadsStatus);
    const patchThread = useChatStore((state) => state.patchThread);
    const setHubTab = useChatStore((state) => state.setTab);
    const setHubQuery = useChatStore((state) => state.setQuery);

    const threads = entry?.items ?? [];
    const threadsLoaded = entry?.status === 'ready';

    const filterDefinitions: FilterDefinition[] = useMemo(
        () =>
            tab === 'private'
                ? [
                      {
                          key: 'archived',
                          label: t('chatHub.showArchived'),
                          type: 'boolean',
                      },
                  ]
                : [],
        [t, tab],
    );
    const filterValues = parseFilterValues(
        filterDefinitions,
        new URLSearchParams(window.location.search),
    );

    useEffect(() => {
        selectedChatIdRef.current = selectedChat?.id ?? null;
    }, [selectedChat?.id]);

    useEffect(() => {
        const timer = window.setTimeout(() => setDebouncedQ(q), 300);

        return () => window.clearTimeout(timer);
    }, [q]);

    const loadThreads = useCallback(
        (opts?: { soft?: boolean }): void => {
            const soft = opts?.soft === true;
            const current = useChatStore.getState().threadsByKey[cacheKey];

            if (!soft || current?.status !== 'ready') {
                setThreadsStatus(cacheKey, 'loading');
            }

            void fetchChatThreads({
                tab,
                q: debouncedQ,
                archived: tab === 'private' && showArchived,
            })
                .then((payload) => {
                    setThreads(cacheKey, payload.data);
                    applyChatUnread({
                        unread_count: payload.meta.unread_count,
                        unread_private: payload.meta.unread_private,
                        unread_collection: payload.meta.unread_collection,
                    });
                })
                .catch((error: unknown) => {
                    if (!soft || current?.status !== 'ready') {
                        setThreadsStatus(cacheKey, 'error');
                    }

                    toast.error(
                        error instanceof Error
                            ? error.message
                            : 'Could not load chats.',
                    );
                });
        },
        [tab, debouncedQ, showArchived, cacheKey, setThreads, setThreadsStatus],
    );

    useEffect(() => {
        const cached = useChatStore.getState().threadsByKey[cacheKey];

        if (cached?.status === 'ready') {
            // Reuse short cache; soft-refresh in background.
            loadThreads({ soft: true });
        } else {
            loadThreads();
        }
    }, [loadThreads, cacheKey]);

    const [previousRouteFilters, setPreviousRouteFilters] = useState({
        tabProp,
        qProp,
        archivedProp,
    });

    // Adopt the tab, query and archive flag from a new visit during render (React's
    // "adjust state on prop change" pattern); the chat store is synced below.
    if (
        previousRouteFilters.tabProp !== tabProp ||
        previousRouteFilters.qProp !== qProp ||
        previousRouteFilters.archivedProp !== archivedProp
    ) {
        setPreviousRouteFilters({ tabProp, qProp, archivedProp });
        setTab(tabProp);
        setQ(qProp);
        setShowArchived(archivedProp);
    }

    useEffect(() => {
        setHubTab(tabProp);
        setHubQuery(qProp);
    }, [tabProp, qProp, setHubTab, setHubQuery]);

    const visitFilters = useFilterBarVisit({
        only: ['tab', 'q', 'archived'],
    });
    const applyFilterValues = (next: FilterValues): void => {
        visitFilters(filterValuesToParams(filterDefinitions, next));
    };
    const changeSearch = (value: string): void => {
        setQ(value);
        setHubQuery(value);
    };
    const mirrorSearchInUrl = useCallback(
        (value: string): void => {
            visitFilters({ q: value || null });
        },
        [visitFilters],
    );

    // The local query drives the debounced API fetch; a second debounce mirrors it into the
    // URL so a reload or a shared link keeps the same search.
    useDebouncedServerSearch(q, qProp, mirrorSearchInUrl);

    useEffect(() => {
        const activeId = selectedChatIdRef.current;

        if (!activeId) {
            return;
        }

        // Keep open-thread row at zero unread when totals refresh from API/Echo.
        if (unread.unread_count >= 0) {
            patchThread(activeId, { unread_count: 0 });
        }
    }, [
        unread.unread_count,
        unread.unread_private,
        unread.unread_collection,
        patchThread,
    ]);

    // Thread navigation keeps the current filters in the URL; the server re-reads them for
    // the partial props, so opening or closing a pane never resets the list behind it.
    const chatQuery = (): {
        tab: 'collection' | 'private';
        q: string | undefined;
        archived: string | undefined;
    } => ({
        tab,
        q: q || undefined,
        archived: tab === 'private' && showArchived ? '1' : undefined,
    });

    const openThread = (id: string): void => {
        patchThread(id, { unread_count: 0 });

        router.get(
            chatShow.url(id, { query: chatQuery() }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                only: ['selectedChat', 'fields', 'tab', 'q', 'archived'],
            },
        );
    };

    const closeThread = (): void => {
        router.get(
            chatIndex.url({ query: chatQuery() }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                only: ['selectedChat', 'fields', 'tab', 'q', 'archived'],
            },
        );
    };

    const selectedKind = selectedChat?.kind ?? 'item';

    const fieldRows = useMemo(
        () =>
            fields.map((field) => ({
                ...field,
                type:
                    typeof field.type === 'string'
                        ? field.type
                        : String(field.type),
            })),
        [fields],
    );

    const views: FilterBarView[] = [
        {
            id: 'collection',
            label: t('chatHub.collection'),
            href: chatIndex.url({ query: { tab: 'collection' } }).toString(),
            ...(unread.unread_collection > 0
                ? { count: unread.unread_collection }
                : {}),
        },
        {
            id: 'private',
            label: t('chatHub.users'),
            href: chatIndex.url({ query: { tab: 'private' } }).toString(),
            ...(unread.unread_private > 0
                ? { count: unread.unread_private }
                : {}),
        },
    ];

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={<NewChatMenu canCreateDirect={canCreateDirect} />}
        >
            <Head title={t('chatHub.title')} />
            <PageLayout
                subheader={
                    <Alert
                        variant="warning"
                        role="status"
                        data-test="chat-deprecation-notice"
                    >
                        <TriangleAlert aria-hidden="true" />
                        <AlertDescription>
                            {t('chatHub.deprecationNotice')}
                        </AlertDescription>
                    </Alert>
                }
                filters={
                    <div
                        data-test="chat-filter-q"
                        data-slot="input-group"
                        className="flex min-w-0 flex-1"
                    >
                        {/* FilterBar's input has no dataTest prop; this wrapper keeps the
                            browser test hook and the old search field's geometry. */}
                        <FilterBar
                            views={views}
                            activeViewId={tab}
                            search={q}
                            onSearchChange={changeSearch}
                            searchPlaceholder={t('chatHub.search')}
                            searchMaxLength={STRING_LIMITS.SEARCH_CHAT_HUB}
                            filters={filterDefinitions}
                            values={filterValues}
                            onValuesChange={applyFilterValues}
                            onClearAll={() => {
                                changeSearch('');
                                visitFilters(
                                    resetFilterParams(filterDefinitions, 'q'),
                                );
                            }}
                        />
                    </div>
                }
            >
                <ChatLayout
                    data-test="chat-hub"
                    listLabel={t('a11y.chatThreadList')}
                    isThreadOpen={selectedChat !== null}
                    isListCentered={!threadsLoaded || threads.length === 0}
                    listColumnProps={{ 'data-test': 'chat-list-column' }}
                    listProps={{ 'data-test': 'chat-list' }}
                    threadProps={{ 'data-test': 'chat-thread-column' }}
                    list={
                        <>
                            {!threadsLoaded ? (
                                <div
                                    data-test="chat-list-loading"
                                    className="flex flex-col items-center gap-2 text-sm text-muted-foreground"
                                >
                                    <Spinner className="size-5" />
                                    {t('chatHub.loading')}
                                </div>
                            ) : threads.length === 0 ? (
                                <Empty
                                    data-test="chat-list-empty"
                                    className="gap-3 p-6 md:p-6"
                                >
                                    <EmptyHeader>
                                        <EmptyMedia
                                            variant="icon"
                                            className="bg-primary/10 text-primary"
                                        >
                                            <MessagesSquare />
                                        </EmptyMedia>
                                        <EmptyDescription>
                                            {t('chatHub.empty')}
                                        </EmptyDescription>
                                    </EmptyHeader>
                                </Empty>
                            ) : (
                                threads.map((thread) => (
                                    <ChatThreadRow
                                        key={thread.id}
                                        thread={thread}
                                        selected={
                                            selectedChat?.id === thread.id
                                        }
                                        viewerId={viewerId}
                                        canCreateDirect={canCreateDirect}
                                        onOpen={openThread}
                                    />
                                ))
                            )}
                        </>
                    }
                >
                    <ItemChatDrawer
                        key="chat-hub-pane"
                        open={selectedChat !== null}
                        variant="pane"
                        chatId={selectedChat?.id ?? null}
                        kind={selectedKind}
                        collectionId={selectedChat?.collection_id ?? undefined}
                        itemId={selectedChat?.collection_item_id ?? undefined}
                        fields={fieldRows}
                        chatCount={0}
                        onChatCountChange={noopChatCountChange}
                        thread={selectedChat}
                        canCreateDirect={canCreateDirect}
                        onBack={closeThread}
                    />
                    {selectedChat === null ? (
                        <div className="absolute inset-0 flex flex-col bg-background">
                            <Empty
                                data-test="chat-pane-empty"
                                className="min-h-0 flex-1"
                            >
                                <EmptyHeader>
                                    <EmptyMedia
                                        variant="icon"
                                        className="bg-primary/10 text-primary"
                                    >
                                        <MessageSquare />
                                    </EmptyMedia>
                                    <EmptyDescription>
                                        {t('chatHub.pickThread')}
                                    </EmptyDescription>
                                </EmptyHeader>
                            </Empty>
                            {/* Same composer frame as an open thread, disabled until one is picked. */}
                            <DrawerFooter
                                data-test="chat-composer-placeholder"
                                className="p-3"
                            >
                                <ChatComposer
                                    disabled
                                    value=""
                                    onValueChange={() => undefined}
                                    onSubmit={() => undefined}
                                    canSubmit={false}
                                    placeholder={t(
                                        'collections.itemChat.placeholder',
                                    )}
                                    label={t(
                                        'collections.itemChat.placeholder',
                                    )}
                                    sendLabel={t('collections.itemChat.send')}
                                    actions={
                                        <>
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                disabled
                                                aria-label={t(
                                                    'collections.itemChat.emoji',
                                                )}
                                            >
                                                <Smile className="size-4" />
                                            </Button>
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                disabled
                                                aria-label={t(
                                                    'collections.itemChat.attach',
                                                )}
                                            >
                                                <Paperclip className="size-4" />
                                            </Button>
                                        </>
                                    }
                                />
                            </DrawerFooter>
                        </div>
                    ) : null}
                </ChatLayout>
            </PageLayout>
        </AppLayout>
    );
}
