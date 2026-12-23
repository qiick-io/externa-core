import { Link, usePage } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { Fragment } from 'react';
import { useTranslation } from 'react-i18next';
import { TruncatedText } from '@/components/admin/truncated-text';
import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import { cn } from '@/lib/utils';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

/** The path of a link without origin and query, so a filtered list still counts as the same page. */
function pathOf(href: BreadcrumbItemType['href']): string {
    const url = typeof href === 'string' ? href : href.url;

    return url.replace(/^(https?:)?\/\/[^/]+/, '').split('?')[0];
}

/**
 * Renders a linked breadcrumb trail from the given items. Below `sm` only one item shows: a link
 * back to the nearest ancestor on another URL, or the page title when there is none.
 * @param {{ breadcrumbs: BreadcrumbItemType[] }} props - Component props.
 * @param {BreadcrumbItemType[]} props.breadcrumbs - Ordered trail segments (last item is current page).
 * @returns {JSX.Element}
 */
export function Breadcrumbs({
    breadcrumbs,
}: {
    breadcrumbs: BreadcrumbItemType[];
}) {
    const { t } = useTranslation();
    const currentPath = pathOf(usePage().url);
    const backIndex = breadcrumbs.findLastIndex(
        (item, index) =>
            index < breadcrumbs.length - 1 && pathOf(item.href) !== currentPath,
    );
    const phoneIndex = backIndex === -1 ? breadcrumbs.length - 1 : backIndex;

    return (
        <>
            {breadcrumbs.length > 0 && (
                <Breadcrumb
                    className="min-w-0"
                    aria-label={t('a11y.breadcrumb')}
                >
                    <BreadcrumbList className="flex-nowrap overflow-hidden">
                        {breadcrumbs.map((item, index) => {
                            const isLast = index === breadcrumbs.length - 1;

                            return (
                                <Fragment key={index}>
                                    <BreadcrumbItem
                                        className={cn(
                                            'min-w-0 shrink sm:max-w-[9rem] md:max-w-[12rem]',
                                            index !== phoneIndex &&
                                                'max-sm:hidden',
                                        )}
                                    >
                                        {isLast ? (
                                            <BreadcrumbPage className="block max-w-full min-w-0">
                                                <TruncatedText
                                                    text={item.title}
                                                />
                                            </BreadcrumbPage>
                                        ) : (
                                            <BreadcrumbLink
                                                asChild
                                                className="block max-w-full min-w-0"
                                            >
                                                <Link
                                                    href={item.href}
                                                    className="flex min-h-6 max-w-full min-w-0 items-center sm:min-h-0"
                                                >
                                                    {index === backIndex && (
                                                        <>
                                                            <ChevronLeft
                                                                aria-hidden="true"
                                                                className="size-4 shrink-0 sm:hidden"
                                                            />
                                                            <span className="sr-only sm:hidden">
                                                                {t(
                                                                    'a11y.backTo',
                                                                )}{' '}
                                                            </span>
                                                        </>
                                                    )}
                                                    <TruncatedText
                                                        text={item.title}
                                                    />
                                                </Link>
                                            </BreadcrumbLink>
                                        )}
                                    </BreadcrumbItem>
                                    {!isLast && (
                                        <BreadcrumbSeparator className="max-sm:hidden" />
                                    )}
                                </Fragment>
                            );
                        })}
                    </BreadcrumbList>
                </Breadcrumb>
            )}
        </>
    );
}
