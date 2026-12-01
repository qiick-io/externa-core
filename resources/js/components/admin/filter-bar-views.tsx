import { Link } from '@inertiajs/react';
import { Check, ChevronDown } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';

/**
 * The saved views of the filter bar: the dropdown in the row and the same links as a step of
 * the Filters menu once the row has no room for it. Split from `filter-bar.tsx`; only the bar
 * uses them.
 */

/** One saved view: a preset filter set the product defines, as a shareable URL. */
export type FilterBarView = {
    id: string;
    /** Already translated. */
    label: string;
    href: string;
    count?: number;
};

/**
 * The saved views as the first control of the row: a dropdown showing the active view and its
 * count ("Unresolved 9"), listing every view with its count. While the filters match no view
 * (edited by hand) it reads "Custom". Text, never an icon: the views have no universal icon
 * and a tooltip is no accessible name on touch.
 */
export function SavedViewsMenu({
    views,
    activeViewId,
    isDisabled = false,
}: {
    views: FilterBarView[];
    activeViewId?: string;
    /** First use: `aria-disabled` (the bar keeps it from opening). */
    isDisabled?: boolean;
}) {
    const { t } = useTranslation();
    const activeView = views.find((view) => view.id === activeViewId);
    const label = activeView?.label ?? t('filterBar.customView');

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    className="max-w-64 shrink-0"
                    aria-disabled={isDisabled || undefined}
                    // The name starts with the visible text (WCAG 2.5.3 label in name).
                    aria-label={`${label}${activeView?.count === undefined ? '' : ` ${activeView.count}`}, ${t('filterBar.savedViews')}`}
                >
                    <span className="truncate">{label}</span>
                    {activeView?.count !== undefined ? (
                        <Badge
                            variant="secondary"
                            className="h-5 px-1.5 tabular-nums"
                        >
                            {activeView.count}
                        </Badge>
                    ) : null}
                    <ChevronDown
                        className="size-4 opacity-50"
                        aria-hidden="true"
                    />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="min-w-56">
                <DropdownMenuLabel>
                    {t('filterBar.savedViews')}
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                {views.map((view) => {
                    const isActive = view.id === activeViewId;

                    return (
                        <DropdownMenuItem key={view.id} asChild>
                            <Link
                                href={view.href}
                                preserveScroll
                                aria-current={isActive ? 'page' : undefined}
                            >
                                <Check
                                    aria-hidden="true"
                                    className={cn(!isActive && 'invisible')}
                                />
                                <span className="flex-1">{view.label}</span>
                                {view.count !== undefined ? (
                                    <span className="text-xs text-muted-foreground tabular-nums">
                                        {view.count}
                                    </span>
                                ) : null}
                            </Link>
                        </DropdownMenuItem>
                    );
                })}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * The saved views as a step of the Filters menu or sheet, once the bar is too narrow for the
 * views dropdown: the same links, with the active view checked and each count.
 */
export function SavedViewsPanel({
    views,
    activeViewId,
}: {
    views: FilterBarView[];
    activeViewId?: string;
}) {
    const { t } = useTranslation();

    return (
        <nav
            aria-label={t('filterBar.savedViews')}
            className="flex flex-col p-1"
        >
            {views.map((view) => {
                const isActive = view.id === activeViewId;

                return (
                    <Button
                        key={view.id}
                        variant="ghost"
                        className="justify-start font-normal"
                        asChild
                    >
                        <Link
                            href={view.href}
                            preserveScroll
                            aria-current={isActive ? 'page' : undefined}
                        >
                            <Check
                                aria-hidden="true"
                                className={cn(!isActive && 'invisible')}
                            />
                            <span className="flex-1">{view.label}</span>
                            {view.count !== undefined ? (
                                <span className="text-xs text-muted-foreground tabular-nums">
                                    {view.count}
                                </span>
                            ) : null}
                        </Link>
                    </Button>
                );
            })}
        </nav>
    );
}

/** What the views field shows in the Filters menu: the active view, or "Custom". */
export function savedViewLabel(
    views: FilterBarView[],
    activeViewId: string | undefined,
    customLabel: string,
): string {
    return views.find((view) => view.id === activeViewId)?.label ?? customLabel;
}
