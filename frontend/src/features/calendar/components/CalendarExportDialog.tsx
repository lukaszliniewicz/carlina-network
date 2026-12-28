import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    activatePersonalCalendarFeed,
    exportPersonalCalendar,
    getPersonalCalendarFeed,
    revokePersonalCalendarFeed,
    type PersonalCalendarFeed,
    type PersonalCalendarItem,
} from '@/api/calendar';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { interpolate } from '@/shared/i18n/interpolate';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import { displayLocale } from '@/shared/i18n/locale';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { downloadIcsFile } from '../utils/calendarExport';
import useModalDialog from '@/shared/components/ui/useModalDialog';

type CalendarExportDialogProps = {
    open: boolean;
    items: PersonalCalendarItem[];
    from: string;
    to: string;
    onClose: () => void;
};

type ExportMode = 'sync' | 'select';
type OpenCalendarExportDialogProps = Omit<CalendarExportDialogProps, 'open'>;

const formatCompactDate = (item: PersonalCalendarItem) => {
    if (!item.start) return __('Date to be announced', 'iarf-network');
    const date = new Date(item.start);
    if (Number.isNaN(date.getTime())) return item.start;
    return date.toLocaleDateString(displayLocale(), {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        ...(item.allDay ? { timeZone: 'UTC' } : {}),
    });
};

function OpenCalendarExportDialog({ items, from, to, onClose }: OpenCalendarExportDialogProps) {
    const queryClient = useQueryClient();
    const [mode, setMode] = useState<ExportMode>('sync');
    const exportableItems = items.filter((item) => Boolean(item.start));
    const [selectedIds, setSelectedIds] = useState<Set<string>>(
        () => new Set(exportableItems.map((item) => item.id)),
    );

    const dialog = useModalDialog(onClose);

    const feedQuery = useQuery({
        queryKey: ['personal-calendar-feed'],
        queryFn: getPersonalCalendarFeed,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        refetchOnWindowFocus: true,
    });

    const activateFeed = useMutation({
        mutationFn: activatePersonalCalendarFeed,
        onSuccess: (feed) => {
            queryClient.setQueryData(['personal-calendar-feed'], feed);
            toast.success(__('Your private calendar sync link is ready.', 'iarf-network'));
        },
        onError: () =>
            toast.error(__('The private calendar sync link could not be created.', 'iarf-network')),
    });

    const revokeFeed = useMutation({
        mutationFn: revokePersonalCalendarFeed,
        onSuccess: (feed) => {
            queryClient.setQueryData(['personal-calendar-feed'], feed);
            toast.success(__('The previous calendar sync link has been revoked.', 'iarf-network'));
        },
        onError: () =>
            toast.error(__('The calendar sync link could not be revoked.', 'iarf-network')),
    });

    const exportSelection = useMutation({
        mutationFn: (itemIds: string[]) => exportPersonalCalendar(itemIds, from, to),
        onSuccess: (calendarExport) => {
            downloadIcsFile(calendarExport);
            toast.success(
                sprintf(
                    _n(
                        '%d calendar item downloaded.',
                        '%d calendar items downloaded.',
                        calendarExport.count,
                        'iarf-network',
                    ),
                    calendarExport.count,
                ),
            );
        },
        onError: () =>
            toast.error(
                __(
                    'The selected calendar items could not be exported. Refresh and try again.',
                    'iarf-network',
                ),
            ),
    });

    const feed = feedQuery.data as PersonalCalendarFeed | undefined;
    const selectedCount = selectedIds.size;
    const allSelected = exportableItems.length > 0 && selectedCount === exportableItems.length;

    const copyFeedUrl = async () => {
        if (!feed?.feed_url) return;
        try {
            await navigator.clipboard.writeText(feed.feed_url);
            toast.success(__('Private sync URL copied.', 'iarf-network'));
        } catch {
            toast.error(
                __(
                    'Copying is unavailable in this browser. Select and copy the URL manually.',
                    'iarf-network',
                ),
            );
        }
    };

    const toggleAll = () => {
        setSelectedIds(allSelected ? new Set() : new Set(exportableItems.map((item) => item.id)));
    };

    const toggleItem = (itemId: string) => {
        setSelectedIds((current) => {
            const next = new Set(current);
            if (next.has(itemId)) next.delete(itemId);
            else next.add(itemId);
            return next;
        });
    };

    return (
        <div
            {...dialog.backdrop}
            className="fixed inset-0 z-[1000] flex items-center justify-center bg-black/50 p-3 sm:p-5"
        >
            <article
                {...dialog.frame}
                aria-labelledby="calendar-export-title"
                className="flex max-h-[min(52rem,calc(100dvh-2rem))] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl"
            >
                <header className="flex items-start justify-between gap-4 border-b border-gray-200 px-5 py-4 sm:px-6">
                    <div>
                        <p className="text-xs font-bold uppercase tracking-[0.15em] text-primary">
                            {__('Calendar', 'iarf-network')}
                        </p>
                        <Heading
                            as="h2"
                            size="section"
                            weight="bold"
                            id="calendar-export-title"
                            className="mt-1 text-gray-900"
                        >
                            {__('Export & sync', 'iarf-network')}
                        </Heading>
                        <p className="mt-1 text-sm text-gray-600">
                            {__(
                                'Keep everything in sync, or download only the events you choose.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="flex h-10 w-10 flex-none items-center justify-center rounded-full text-gray-500 hover:bg-gray-100"
                        aria-label={__('Close calendar export', 'iarf-network')}
                    >
                        <Icon name="xmark" />
                    </button>
                </header>

                <div
                    className="grid grid-cols-2 border-b border-gray-200 bg-gray-50 p-1.5"
                    role="tablist"
                    aria-label={__('Calendar export mode', 'iarf-network')}
                >
                    <button
                        type="button"
                        role="tab"
                        aria-selected={mode === 'sync'}
                        onClick={() => setMode('sync')}
                        className={`rounded-lg px-4 py-2.5 text-sm font-bold ${mode === 'sync' ? 'bg-white text-primary shadow-sm' : 'text-gray-600 hover:text-gray-900'}`}
                    >
                        <Icon name="arrows-rotate" className="mr-2" />{' '}
                        {__('Sync all', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        role="tab"
                        aria-selected={mode === 'select'}
                        onClick={() => setMode('select')}
                        className={`rounded-lg px-4 py-2.5 text-sm font-bold ${mode === 'select' ? 'bg-white text-primary shadow-sm' : 'text-gray-600 hover:text-gray-900'}`}
                    >
                        <Icon name="list-check" className="mr-2" />{' '}
                        {__('Select events', 'iarf-network')}
                    </button>
                </div>

                <div className="min-h-0 flex-1 overflow-y-auto p-5 sm:p-6">
                    {mode === 'sync' ? (
                        <div className="space-y-5">
                            <div className="rounded-xl border border-blue-100 bg-blue-50/60 p-4">
                                <div className="flex gap-3">
                                    <span className="flex h-10 w-10 flex-none items-center justify-center rounded-full bg-white text-primary shadow-sm">
                                        <Icon name="shield-alt" />
                                    </span>
                                    <div>
                                        <Heading
                                            as="h3"
                                            size="body"
                                            weight="bold"
                                            className="text-gray-900"
                                        >
                                            {__('Your private calendar link', 'iarf-network')}
                                        </Heading>
                                        <p className="mt-1 text-sm leading-6 text-gray-600">
                                            {__(
                                                'Add this link to Google Calendar or your phone’s calendar and your events stay up to date there. Changes update the same entries rather than adding copies.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            {feedQuery.isLoading ? (
                                <div
                                    className="py-10 text-center text-sm text-gray-500"
                                    role="status"
                                >
                                    <Icon
                                        name="spinner"
                                        className="mr-2 animate-spin text-primary"
                                    />{' '}
                                    {__('Checking sync status…', 'iarf-network')}
                                </div>
                            ) : feedQuery.isError ? (
                                <div className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                                    {__('Sync status could not be loaded.', 'iarf-network')}{' '}
                                    <button
                                        type="button"
                                        onClick={() => feedQuery.refetch()}
                                        className="font-bold underline"
                                    >
                                        {__('Try again', 'iarf-network')}
                                    </button>
                                </div>
                            ) : feed?.active ? (
                                <>
                                    <div>
                                        <label
                                            htmlFor="personal-calendar-feed-url"
                                            className="mb-2 block text-sm font-bold text-gray-800"
                                        >
                                            {__('Private subscription URL', 'iarf-network')}
                                        </label>
                                        <div className="flex flex-col gap-2 sm:flex-row">
                                            <input
                                                id="personal-calendar-feed-url"
                                                readOnly
                                                value={feed.feed_url}
                                                onFocus={(event) => event.currentTarget.select()}
                                                className="min-w-0 flex-1 rounded-lg border border-gray-300 bg-gray-50 px-3 py-2.5 font-mono text-xs text-gray-700"
                                            />
                                            <button
                                                type="button"
                                                onClick={copyFeedUrl}
                                                className="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-bold text-gray-700 hover:bg-gray-50"
                                            >
                                                <Icon name="copy" className="mr-2" />{' '}
                                                {__('Copy', 'iarf-network')}
                                            </button>
                                        </div>
                                        <p className="mt-2 text-xs leading-5 text-gray-500">
                                            {__(
                                                'Anyone with this URL can read the feed, including your private events and task deadlines. Do not post or forward it.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    </div>

                                    <ol className="list-decimal space-y-2 pl-5 text-sm leading-6 text-gray-700">
                                        <li>{__('Copy the private URL above.', 'iarf-network')}</li>
                                        <li>
                                            {interpolate(
                                                __(
                                                    'On a computer, open Google Calendar and choose <strong>Other calendars → + → From URL</strong>.',
                                                    'iarf-network',
                                                ),
                                                { strong: <strong /> },
                                            )}
                                        </li>
                                        <li>
                                            {interpolate(
                                                __(
                                                    'Paste the URL and choose <strong>Add calendar</strong>. Google refreshes subscribed calendars on its own schedule.',
                                                    'iarf-network',
                                                ),
                                                { strong: <strong /> },
                                            )}
                                        </li>
                                    </ol>

                                    <div className="flex flex-wrap gap-3">
                                        <a
                                            href="https://calendar.google.com/calendar/"
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white hover:opacity-90"
                                        >
                                            {__('Open Google Calendar', 'iarf-network')}{' '}
                                            <Icon
                                                name="arrow-up-right-from-square"
                                                className="ml-2"
                                            />
                                        </a>
                                        <a
                                            href={feed.webcal_url || feed.feed_url}
                                            className="inline-flex min-h-11 items-center justify-center rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-bold text-gray-700 hover:bg-gray-50"
                                        >
                                            {__('Open calendar app', 'iarf-network')}
                                        </a>
                                        <button
                                            type="button"
                                            disabled={revokeFeed.isPending}
                                            onClick={async () => {
                                                const confirmed = await confirmDialog({
                                                    title: __(
                                                        'Reset private sync link?',
                                                        'iarf-network',
                                                    ),
                                                    message: __(
                                                        'Calendar apps using the current link will stop receiving updates. You can create a new link immediately.',
                                                        'iarf-network',
                                                    ),
                                                    confirmLabel: __('Reset link', 'iarf-network'),
                                                    tone: 'danger',
                                                });
                                                if (confirmed) revokeFeed.mutate();
                                            }}
                                            className="min-h-11 rounded-lg px-4 py-2.5 text-sm font-bold text-red-700 hover:bg-red-50 disabled:opacity-50"
                                        >
                                            {__('Reset private link', 'iarf-network')}
                                        </button>
                                    </div>
                                </>
                            ) : (
                                <div className="rounded-xl border border-gray-200 p-5 text-center">
                                    <Icon name="calendar-check" className="text-3xl text-primary" />
                                    <Heading
                                        as="h3"
                                        size="card"
                                        weight="bold"
                                        className="mt-3 text-gray-900"
                                    >
                                        {sprintf(
                                            /* translators: %s: short name of the organisation. */
                                            __('Keep your %s calendar up to date', 'iarf-network'),
                                            networkShortName(),
                                        )}
                                    </Heading>
                                    <p className="mx-auto mt-2 max-w-xl text-sm leading-6 text-gray-600">
                                        {__(
                                            'This creates a revocable private link containing your upcoming and recent group events, meetings, course sessions, saved events, private events and task deadlines. Linked records remain merged.',
                                            'iarf-network',
                                        )}
                                    </p>
                                    <button
                                        type="button"
                                        disabled={activateFeed.isPending}
                                        onClick={() => activateFeed.mutate()}
                                        className="mt-5 min-h-11 rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white hover:opacity-90 disabled:opacity-50"
                                    >
                                        <Icon
                                            name={activateFeed.isPending ? 'spinner' : 'link'}
                                            className={`mr-2 ${activateFeed.isPending ? 'animate-spin' : ''}`}
                                        />
                                        {__('Create private sync link', 'iarf-network')}
                                    </button>
                                </div>
                            )}
                        </div>
                    ) : (
                        <div>
                            <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <Heading
                                        as="h3"
                                        size="body"
                                        weight="bold"
                                        className="text-gray-900"
                                    >
                                        {__('Choose items to download', 'iarf-network')}
                                    </Heading>
                                    <p className="mt-1 text-sm text-gray-500">
                                        {__(
                                            'The file opens in Google Calendar, Apple Calendar, Outlook and other calendar apps.',
                                            'iarf-network',
                                        )}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={toggleAll}
                                    className="self-start rounded-lg border border-gray-300 px-3 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50"
                                >
                                    {allSelected
                                        ? __('Clear all', 'iarf-network')
                                        : __('Select all', 'iarf-network')}
                                </button>
                            </div>

                            {exportableItems.length === 0 ? (
                                <div className="rounded-xl border border-dashed border-gray-300 py-12 text-center text-sm text-gray-500">
                                    {__(
                                        'There are no dated items in the currently loaded calendar range.',
                                        'iarf-network',
                                    )}
                                </div>
                            ) : (
                                <div className="divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200">
                                    {exportableItems.map((item) => (
                                        <label
                                            key={item.id}
                                            className="flex cursor-pointer items-start gap-3 px-4 py-3.5 hover:bg-gray-50"
                                        >
                                            <input
                                                type="checkbox"
                                                checked={selectedIds.has(item.id)}
                                                onChange={() => toggleItem(item.id)}
                                                className="mt-1 h-4 w-4 rounded border-gray-300 text-primary focus:ring-primary"
                                            />
                                            <span className="min-w-0 flex-1">
                                                <span className="block font-bold text-gray-900">
                                                    {item.title}
                                                </span>
                                                <span className="mt-1 block text-xs text-gray-500">
                                                    {formatCompactDate(item)} ·{' '}
                                                    {item.category || __('Event', 'iarf-network')}
                                                </span>
                                            </span>
                                        </label>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                </div>

                {mode === 'select' && (
                    <footer className="flex flex-col gap-3 border-t border-gray-200 bg-gray-50 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                        <p className="text-sm font-bold text-gray-600">
                            {sprintf(
                                _n('%d selected', '%d selected', selectedCount, 'iarf-network'),
                                selectedCount,
                            )}
                        </p>
                        <button
                            type="button"
                            disabled={selectedCount === 0 || exportSelection.isPending}
                            onClick={() => exportSelection.mutate(Array.from(selectedIds))}
                            className="min-h-11 rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            <Icon
                                name={exportSelection.isPending ? 'spinner' : 'download'}
                                className={`mr-2 ${exportSelection.isPending ? 'animate-spin' : ''}`}
                            />
                            {__('Download selected', 'iarf-network')}
                        </button>
                    </footer>
                )}
            </article>
        </div>
    );
}

export default function CalendarExportDialog({
    open,
    items,
    from,
    to,
    onClose,
}: CalendarExportDialogProps) {
    if (!open) return null;

    return <OpenCalendarExportDialog items={items} from={from} to={to} onClose={onClose} />;
}
