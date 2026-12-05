import { Clock, Search } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { ShortcutHint, useShortcut } from '@/components/keyboard-shortcuts';
import { Button } from '@/components/ui/button';
import {
    CommandDialog,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { rankCommandPaletteMatch } from '@/lib/command-palette-search';
import { RESERVED_SHORTCUTS } from '@/lib/shortcut-keys';
import { cn } from '@/lib/utils';

/**
 * Command palette and global search (core pattern `command-palette`,
 * docs/command-palette.md).
 *
 * One dialog, opened with ⌘K / Ctrl+K or the header trigger, that reaches any
 * page, record or action by name. The app passes two kinds of results:
 * - `groups`: what the browser already knows, filtered locally as the person
 *   types: every page, generated from the app's menus with
 *   `navigationCommandPaletteItems`, and actions;
 * - `search`: an async function for records only the server can find,
 *   debounced, with stale requests aborted.
 * Recently opened pages are kept per browser, so the empty palette is
 * already useful: only their ids, and only for results of `groups`, shown
 * again with their current label while `groups` still has them. A server
 * record is never stored, so the next person on the same browser never sees
 * the name of a record they may not open. Results are ranked by `rankCommandPaletteMatch`: the start
 * of a name before the start of a word, before text inside a word.
 */

export type CommandPaletteItem = {
    /** Unique across all groups (`project:42`, `nav:settings`). */
    id: string;
    label: string;
    /** Second line: the record type, its parent, an email. */
    description?: string;
    icon?: LucideIcon;
    /** Trailing content, such as a status badge. */
    meta?: ReactNode;
    /** Extra words the local filter matches (aliases, codes). */
    keywords?: string[];
    /** A link result: opened with `onNavigate`, ⌘ / Ctrl+Enter in a new tab. */
    href?: string;
    /** An action result; runs instead of navigating. */
    onSelect?: () => void;
};

export type CommandPaletteGroup = {
    id: string;
    /** Already translated. */
    heading: string;
    items: CommandPaletteItem[];
};

const RECENT_LIMIT = 5;
const SEARCH_DEBOUNCE_MILLISECONDS = 250;
const SEARCH_MIN_LENGTH = 2;

/**
 * Recent result ids live in localStorage, which may be blocked or full. Any
 * other entry (the labelled objects of earlier versions) is dropped.
 */
function readRecentIds(storageKey: string): string[] {
    try {
        const stored = JSON.parse(localStorage.getItem(storageKey) ?? '[]');

        return Array.isArray(stored)
            ? stored
                  .filter((entry): entry is string => typeof entry === 'string')
                  .slice(0, RECENT_LIMIT)
            : [];
    } catch {
        return [];
    }
}

function writeRecentIds(storageKey: string, recentIds: string[]) {
    try {
        localStorage.setItem(storageKey, JSON.stringify(recentIds));
    } catch {
        // A blocked or full storage only loses the recent list.
    }
}

type CommandPaletteProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Local results, filtered as the person types. */
    groups: CommandPaletteGroup[];
    /**
     * Server results for a query of at least two characters. It must return
     * only what the current user may open, and honour the abort signal.
     */
    search?: (
        query: string,
        signal: AbortSignal,
    ) => Promise<CommandPaletteGroup[]>;
    /** The app's navigation (Inertia `router.visit`). */
    onNavigate: (href: string) => void;
    /**
     * localStorage key for recent pages, per app and signed-in user, e.g.
     * `excubia.palette.recent.<public user id>`; the app removes it on sign-out.
     */
    recentStorageKey: string;
};

/**
 * The palette dialog. Mount it once in the authenticated layout, inside
 * `ShortcutsProvider`; it registers ⌘K / Ctrl+K itself.
 */
export function CommandPalette({
    open,
    onOpenChange,
    groups,
    search,
    onNavigate,
    recentStorageKey,
}: CommandPaletteProps) {
    const { t } = useTranslation();
    const [query, setQuery] = useState('');
    const [remoteGroups, setRemoteGroups] = useState<CommandPaletteGroup[]>([]);
    const [isSearching, setIsSearching] = useState(false);
    const [hasSearchFailed, setHasSearchFailed] = useState(false);
    const [recentIds, setRecentIds] = useState<string[]>([]);
    const shouldOpenInNewTabRef = useRef(false);

    useShortcut({
        keys: RESERVED_SHORTCUTS.commandPalette,
        description: t('commandPalette.open'),
        group: t('shortcuts.groupGeneral'),
        handler: () => onOpenChange(!open),
    });

    useEffect(() => {
        if (open) {
            setRecentIds(readRecentIds(recentStorageKey));
        } else {
            setQuery('');
        }
    }, [open, recentStorageKey]);

    const trimmedQuery = query.trim();
    const shouldSearchRemotely =
        search !== undefined && trimmedQuery.length >= SEARCH_MIN_LENGTH;

    useEffect(() => {
        if (!shouldSearchRemotely) {
            setRemoteGroups([]);
            setIsSearching(false);
            setHasSearchFailed(false);

            return;
        }

        const abortController = new AbortController();
        setIsSearching(true);
        const timeout = window.setTimeout(() => {
            search(trimmedQuery, abortController.signal)
                .then((foundGroups) => {
                    setRemoteGroups(foundGroups);
                    setHasSearchFailed(false);
                })
                .catch(() => {
                    // The palette says the search failed; local results stay.
                    if (!abortController.signal.aborted) {
                        setRemoteGroups([]);
                        setHasSearchFailed(true);
                    }
                })
                .finally(() => {
                    if (!abortController.signal.aborted) {
                        setIsSearching(false);
                    }
                });
        }, SEARCH_DEBOUNCE_MILLISECONDS);

        return () => {
            window.clearTimeout(timeout);
            abortController.abort();
        };
    }, [search, shouldSearchRemotely, trimmedQuery]);

    // Only links the app passed in `groups` can become recent, and a stored id
    // shows only while the current `groups` (this user's pages) still have it.
    const localLinksById = useMemo(
        () =>
            new Map(
                groups
                    .flatMap((group) => group.items)
                    .filter((item) => item.href !== undefined)
                    .map((item) => [item.id, item]),
            ),
        [groups],
    );
    const recentItems = recentIds.flatMap((id) => {
        const item = localLinksById.get(id);

        return item ? [item] : [];
    });

    const selectItem = (item: CommandPaletteItem) => {
        const shouldOpenInNewTab = shouldOpenInNewTabRef.current;
        shouldOpenInNewTabRef.current = false;

        if (item.onSelect) {
            onOpenChange(false);
            item.onSelect();

            return;
        }

        if (!item.href) {
            return;
        }

        if (localLinksById.has(item.id)) {
            writeRecentIds(
                recentStorageKey,
                [
                    item.id,
                    ...readRecentIds(recentStorageKey).filter(
                        (existingId) => existingId !== item.id,
                    ),
                ].slice(0, RECENT_LIMIT),
            );
        }

        if (shouldOpenInNewTab) {
            window.open(item.href, '_blank', 'noopener');

            return;
        }

        onOpenChange(false);
        onNavigate(item.href);
    };

    // Server results already match the query (an email, a message); the query
    // as a keyword keeps the local filter from hiding them, while a label
    // match still ranks them above it.
    const remoteGroupsWithQuery = useMemo(
        () =>
            remoteGroups.map((group) => ({
                ...group,
                items: group.items.map((item) => ({
                    ...item,
                    keywords: [...(item.keywords ?? []), trimmedQuery],
                })),
            })),
        [remoteGroups, trimmedQuery],
    );

    return (
        <CommandDialog
            open={open}
            onOpenChange={onOpenChange}
            title={t('commandPalette.title')}
            description={t('commandPalette.description')}
            filter={rankCommandPaletteMatch}
            className="sm:max-w-xl"
        >
            <CommandInput
                value={query}
                onValueChange={setQuery}
                placeholder={t('commandPalette.placeholder')}
                onKeyDown={(event) => {
                    // Focus stays in the input while arrows move the
                    // selection, so Enter arrives here before cmdk selects.
                    // Skip IME confirmation Enter (isComposing / keyCode 229).
                    if (
                        event.key === 'Enter' &&
                        !event.nativeEvent.isComposing &&
                        event.nativeEvent.keyCode !== 229
                    ) {
                        shouldOpenInNewTabRef.current =
                            event.metaKey || event.ctrlKey;
                    }
                }}
            />
            <CommandList className="max-h-[min(60vh,420px)]">
                <CommandEmpty>
                    {isSearching
                        ? t('commandPalette.searching')
                        : t('commandPalette.empty')}
                </CommandEmpty>
                {trimmedQuery === '' && recentItems.length > 0 ? (
                    <CommandGroup heading={t('commandPalette.recent')}>
                        {recentItems.map((item) => (
                            <PaletteRow
                                key={`recent:${item.id}`}
                                item={{ ...item, icon: Clock }}
                                value={`recent:${item.id}`}
                                onSelect={() => selectItem(item)}
                            />
                        ))}
                    </CommandGroup>
                ) : null}
                {[...groups, ...remoteGroupsWithQuery].map((group) =>
                    group.items.length > 0 ? (
                        <CommandGroup key={group.id} heading={group.heading}>
                            {group.items.map((item) => (
                                <PaletteRow
                                    key={item.id}
                                    item={item}
                                    value={item.id}
                                    onSelect={() => selectItem(item)}
                                />
                            ))}
                        </CommandGroup>
                    ) : null,
                )}
                {shouldSearchRemotely && (isSearching || hasSearchFailed) ? (
                    <p
                        role="status"
                        className="px-3 py-2 text-xs text-muted-foreground"
                    >
                        {hasSearchFailed
                            ? t('commandPalette.searchFailed')
                            : t('commandPalette.searching')}
                    </p>
                ) : null}
            </CommandList>
        </CommandDialog>
    );
}

function PaletteRow({
    item,
    value,
    onSelect,
}: {
    item: CommandPaletteItem;
    value: string;
    onSelect: () => void;
}) {
    const Icon = item.icon;

    return (
        <CommandItem
            value={value}
            keywords={[
                item.label,
                ...(item.description ? [item.description] : []),
                ...(item.keywords ?? []),
            ]}
            onSelect={onSelect}
        >
            {Icon ? <Icon aria-hidden="true" /> : null}
            <span className="flex min-w-0 flex-1 flex-col">
                <span className="truncate">{item.label}</span>
                {item.description ? (
                    <span className="truncate text-xs text-muted-foreground">
                        {item.description}
                    </span>
                ) : null}
            </span>
            {item.meta ? <span className="shrink-0">{item.meta}</span> : null}
        </CommandItem>
    );
}

/**
 * The command palette's opener: a search icon with a tooltip naming it and its shortcut (⌘K /
 * Ctrl+K). It sits right after the sidebar toggle, in `AppSidebarHeader`'s `leading` slot, so it
 * takes one icon's width instead of a search-field's and leaves the header's right side to the
 * page's actions (#157). ⌘K itself is the main way in; the icon is for discovery and the mouse.
 */
export function CommandPaletteTrigger({
    onOpen,
    className,
}: {
    onOpen: () => void;
    className?: string;
}) {
    const { t } = useTranslation();

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    onClick={(event) => {
                        event.currentTarget.focus({ preventScroll: true });
                        onOpen();
                    }}
                    aria-label={t('commandPalette.trigger')}
                    aria-haspopup="dialog"
                    className={cn('shrink-0', className)}
                >
                    <Search aria-hidden="true" />
                </Button>
            </TooltipTrigger>
            <TooltipContent side="bottom" className="flex items-center gap-2">
                {t('commandPalette.trigger')}
                <ShortcutHint keys={RESERVED_SHORTCUTS.commandPalette} />
            </TooltipContent>
        </Tooltip>
    );
}
