import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import React from 'react';
import Icon from '@/shared/components/Icon';
import type { Activity } from '@/types';

interface LibraryActivityGroupListProps {
    activities: Activity[];
}

interface LibraryItemSummary {
    title: string;
    href: string;
}

const renderedContent = (activity: Activity): string => {
    if (typeof activity.content === 'string') return activity.content;
    return activity.content?.rendered || '';
};

const safeItemHref = (href: string): string => {
    if (!href) return '';

    try {
        const url = new URL(href, window.location.origin);
        if (url.protocol !== 'http:' && url.protocol !== 'https:') return '';
        return url.origin === window.location.origin
            ? `${url.pathname}${url.search}${url.hash}`
            : url.href;
    } catch {
        return '';
    }
};

const libraryItemSummary = (activity: Activity): LibraryItemSummary => {
    const document = new DOMParser().parseFromString(renderedContent(activity), 'text/html');
    const titleLink = document.querySelector<HTMLAnchorElement>(
        '.fl-bp-card-link[href], .fl-bp-card-title a[href]',
    );
    const itemLink =
        titleLink || document.querySelector<HTMLAnchorElement>('.fl-bp-card-thumb[href]');
    const title =
        titleLink?.textContent?.trim() ||
        document.querySelector<HTMLElement>('.fl-bp-card-title')?.textContent?.trim() ||
        document.querySelector<HTMLImageElement>('.fl-bp-card-thumb img[alt]')?.alt.trim() ||
        __('Library item', 'iarf-network');

    return {
        title,
        href: safeItemHref(itemLink?.getAttribute('href')?.trim() || ''),
    };
};

const activityTime = (activity: Activity): string => {
    const value = activity.iarf_created_at || activity.date || activity.date_recorded;
    const date = value ? new Date(value) : null;
    if (!date || Number.isNaN(date.getTime())) return __('Recently', 'iarf-network');

    return date.toLocaleTimeString(displayLocale(), {
        hour: 'numeric',
        minute: '2-digit',
    });
};

export default function LibraryActivityGroupList({ activities }: LibraryActivityGroupListProps) {
    if (activities.length === 0) return null;

    const headingId = `library-activity-earlier-${activities[0].id}`;

    return (
        <section
            className="mt-4 overflow-hidden rounded-xl border border-gray-200 bg-gray-50/70"
            aria-labelledby={headingId}
        >
            <div className="flex items-center justify-between gap-3 border-b border-gray-200 bg-white px-3 py-2.5 sm:px-4">
                <h3
                    id={headingId}
                    className="!m-0 flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-gray-600"
                >
                    <Icon name="layer-group" className="text-primary" />{' '}
                    {__('Earlier additions', 'iarf-network')}
                </h3>
                <span className="shrink-0 text-xs font-medium text-gray-500">
                    {sprintf(
                        /* translators: %d: number of older items in this Library group. */
                        __('%d more', 'iarf-network'),
                        activities.length,
                    )}
                </span>
            </div>

            <ul
                className="library-activity-scroll hover-scrollbar !m-0 max-h-64 list-none divide-y divide-gray-200 !p-0 overflow-y-auto overscroll-contain transition-colors focus-visible:bg-blue-50/20 focus-visible:outline-none"
                tabIndex={0}
                aria-label={__('Earlier additions to the library from this day', 'iarf-network')}
            >
                {activities.map((activity) => {
                    const item = libraryItemSummary(activity);
                    const content = (
                        <>
                            <span
                                className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-primary"
                                aria-hidden="true"
                            >
                                <Icon name="book" />
                            </span>
                            <span className="min-w-0 flex-1">
                                <span className="line-clamp-2 text-sm font-semibold leading-snug text-gray-800 group-hover:text-primary group-hover:underline">
                                    {item.title}
                                </span>
                                <span className="mt-0.5 block text-xs text-gray-500">
                                    {activityTime(activity)}
                                </span>
                            </span>
                        </>
                    );

                    return (
                        <li
                            key={activity.id}
                            className="bg-white/60 transition-colors hover:bg-white focus-within:bg-white"
                        >
                            {item.href ? (
                                <a
                                    href={item.href}
                                    className="group flex items-center gap-3 px-3 py-2.5 no-underline hover:no-underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary/40 sm:px-4"
                                    aria-label={sprintf(
                                        /* translators: %s: title of the Library item. */
                                        __('Open %s in the library', 'iarf-network'),
                                        item.title,
                                    )}
                                >
                                    {content}
                                </a>
                            ) : (
                                <div className="flex items-center gap-3 px-3 py-2.5 sm:px-4">
                                    {content}
                                </div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
