import { usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { AiChatMessage, useAiChat } from '@/hooks/use-ai-chat';
import { fetchOlderAiMessages } from '@/lib/ai-chat';
import type { AiMessagesMeta } from '@/lib/ai-chat';
import { toast } from '@/lib/toast';

/** Sync the latest Inertia window and prepend older messages to the active chat. */
export function useAiMessageHistory(
    chat: Pick<
        ReturnType<typeof useAiChat>,
        'loadConversation' | 'prependConversationMessages'
    >,
    conversationId: string | null,
    initialMessages: AiChatMessage[],
    initialMeta: AiMessagesMeta | null,
) {
    const { t } = useTranslation();
    const { url } = usePage();
    const { loadConversation, prependConversationMessages } = chat;
    const [olderPage, setOlderPage] = useState<{
        source: AiChatMessage[];
        meta: AiMessagesMeta;
    } | null>(null);
    const [isLoading, setIsLoading] = useState(false);
    const request = useRef<AbortController | null>(null);
    const meta =
        olderPage?.source === initialMessages ? olderPage.meta : initialMeta;

    useEffect(() => {
        loadConversation(initialMessages, conversationId);

        return () => request.current?.abort();
    }, [initialMessages, conversationId, url, loadConversation]);

    const loadOlder = async () => {
        const cursor = meta?.older_cursor;

        if (!cursor || !conversationId || request.current !== null) {
            return;
        }

        const controller = new AbortController();
        request.current = controller;
        setIsLoading(true);

        try {
            const result = await fetchOlderAiMessages(
                conversationId,
                cursor,
                controller.signal,
            );

            if (!controller.signal.aborted) {
                prependConversationMessages(result.messages, conversationId);
                setOlderPage({
                    source: initialMessages,
                    meta: result.messages_meta,
                });
            }
        } catch {
            if (!controller.signal.aborted) {
                toast.error(t('ai.errors.loadConversations'));
            }
        } finally {
            request.current = null;
            setIsLoading(false);
        }
    };

    return { meta, isLoading, loadOlder };
}
