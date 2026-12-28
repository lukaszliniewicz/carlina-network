import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { fullCalendarLocaleOptions } from '@/shared/calendar/fullCalendarLocale';
import React, { useEffect, useState, useMemo } from 'react';
import { useOutletContext, useSearchParams, useLocation } from 'react-router';
import {
    keepPreviousData,
    useInfiniteQuery,
    useQuery,
    type InfiniteData,
} from '@tanstack/react-query';
import FullCalendar from '@fullcalendar/react';
import networkCalendarTheme from '@/shared/calendar/networkCalendarTheme';
import dayGridPlugin from '@fullcalendar/react/daygrid';
import listPlugin from '@fullcalendar/react/list';
import timeGridPlugin from '@fullcalendar/react/timegrid';
import interactionPlugin from '@fullcalendar/react/interaction';
import { GROUP_EVENTS_PAGE_SIZE, getCalendarEventForLink, getGroupEvents } from '@/api';
import EventModal from '../components/EventModal';
import EventCard from '../components/EventCard';
import { eventDate } from '../components/eventDate';
import EventDetailModal from '../components/EventDetailModal';
import { dayInEventZone, formatForInput, getTimezones } from '@/shared/utils/timezone';
import { addCalendarDays } from '@/shared/utils/calendarDates.ts';
import { getApiErrorMessage } from '@/shared/utils/errors';
import Icon from '../../../shared/components/Icon';
import ProductState from '@/shared/components/ProductState';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { CalendarEvent } from '@/api/events';
import type { Group } from '@/types';

type EventViewMode = 'list' | 'cards' | 'calendar';

interface GroupEventsOutletContext {
    group: Group;
}

interface MonthlyEventSection {
    label: string;
    events: CalendarEvent[];
}

interface VisibleDays {
    from: string;
    to: string;
}

/** A click that a browser turns into a new tab or window keeps the browser's own behaviour. */
const isPlainClick = (click: React.MouseEvent) =>
    click.button === 0 && !click.metaKey && !click.ctrlKey && !click.shiftKey && !click.altKey;

const nextPageAfter = (lastPage: CalendarEvent[], pages: CalendarEvent[][]) =>
    lastPage.length === GROUP_EVENTS_PAGE_SIZE ? pages.length + 1 : undefined;

const flattenPages = (data: InfiniteData<CalendarEvent[]> | undefined): CalendarEvent[] =>
    data?.pages.flat() ?? [];

function groupEventsByMonth(list: CalendarEvent[], displayTimezone: string): MonthlyEventSection[] {
    const groups: Record<string, MonthlyEventSection> = {};
    list.forEach((event) => {
        const dateInfo = eventDate(event, displayTimezone);
        if (!dateInfo) return;
        const key = dateInfo.dateObj.toLocaleDateString(displayLocale(), {
            month: 'long',
            year: 'numeric',
        });
        const section = groups[key] || { label: key, events: [] };
        section.events.push(event);
        groups[key] = section;
    });
    return Object.values(groups);
}

function EventRow({
    event,
    displayTimezone,
    onOpen,
    onCopyLink,
}: {
    event: CalendarEvent;
    displayTimezone: string;
    onOpen: (eventId: number, click: React.MouseEvent) => void;
    onCopyLink: (event: React.MouseEvent, eventId: number) => void;
}) {
    const dateInfo = eventDate(event, displayTimezone);
    if (!dateInfo) return null;

    const isParent =
        event.event_type === 'parent' ||
        (Array.isArray(event.sessions) && event.sessions.length > 0);
    const isRecurring = Boolean(event.recurrence_id);

    return (
        <div>
            <div
                className={`group flex items-center bg-white border border-border rounded-xl p-4 hover:shadow-md transition-all cursor-pointer relative ${event.highlighted ? 'ring-1 ring-primary/20 border-primary/30 bg-primary-subtle/30' : ''}`}
            >
                <button
                    type="button"
                    onClick={(clickEvent) => onCopyLink(clickEvent, event.id)}
                    className="absolute top-2 right-2 w-8 h-8 rounded-full bg-gray-100 hover:bg-white text-gray-600 hover:text-primary flex items-center justify-center reveal-on-hover group-hover:opacity-100 transition-all shadow-sm border border-transparent hover:border-gray-200 z-10"
                    title={__('Copy Event Link', 'iarf-network')}
                >
                    <Icon name="link" className="text-xs" />
                </button>

                <div className="flex-shrink-0 w-14 sm:w-16 text-center mr-4 sm:mr-6 border-r border-gray-100 pr-4 sm:pr-6">
                    <div className="text-xs font-bold text-primary uppercase">{dateInfo.month}</div>
                    <div className="text-2xl font-bold text-gray-800 leading-none my-1">
                        {dateInfo.day}
                    </div>
                    <div className="text-xs text-gray-500">
                        {dateInfo.dateObj.toLocaleDateString(displayLocale(), { weekday: 'short' })}
                    </div>
                </div>

                <div className="flex-1 min-w-0">
                    <div className="flex flex-wrap items-center gap-1.5 mb-1">
                        <h4 className="font-heading font-bold text-lg text-gray-900 group-hover:text-primary transition-colors truncate pr-8">
                            <a
                                href={`?event_id=${event.id}`}
                                onClick={(click) => onOpen(event.id, click)}
                                className="after:absolute after:inset-0 rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                            >
                                {event.title}
                            </a>
                        </h4>
                        {isRecurring && (
                            <span className="inline-flex items-center gap-1 text-xs font-bold bg-violet-50 text-violet-600 border border-violet-200 px-1.5 py-0.5 rounded-full flex-shrink-0">
                                <Icon name="rotate" /> {__('Recurring', 'iarf-network')}
                            </span>
                        )}
                        {isParent && (
                            <span className="inline-flex items-center gap-1 text-xs font-bold bg-indigo-50 text-indigo-600 border border-indigo-200 px-1.5 py-0.5 rounded-full flex-shrink-0">
                                <Icon name="layer-group" /> {__('Multi-session', 'iarf-network')}
                            </span>
                        )}
                    </div>
                    <div className="flex flex-wrap gap-x-6 gap-y-1 mt-1 text-sm text-gray-600">
                        <div className="flex items-center gap-2">
                            <Icon name="clock" className="text-gray-400 w-4 text-center" />
                            <span>
                                {dateInfo.time}{' '}
                                {dateInfo.label && (
                                    <span className="text-xs text-gray-500">
                                        ({dateInfo.label})
                                    </span>
                                )}
                            </span>
                        </div>
                        <div className="flex items-center gap-2">
                            <Icon
                                name={event.location_type === 'online' ? 'globe' : 'map-marker-alt'}
                                className="text-gray-400 w-4 text-center"
                            />
                            <span className="truncate max-w-[200px]">
                                {event.location_type === 'online'
                                    ? __('Online', 'iarf-network')
                                    : event.country || __('Physical Location', 'iarf-network')}
                            </span>
                        </div>
                    </div>
                </div>

                <div className="hidden sm:block pl-4 text-gray-500 group-hover:text-primary transition-colors">
                    <Icon name="chevron-right" />
                </div>
            </div>

            {isParent && Array.isArray(event.sessions) && event.sessions.length > 0 && (
                <div className="ml-6 mt-1.5 space-y-1.5 border-l-2 border-primary/20 pl-4">
                    {event.sessions.map((session) => {
                        const sessionDate = eventDate(
                            {
                                ...session,
                                event_timezone: session.event_timezone || event.event_timezone,
                            },
                            displayTimezone,
                        );
                        return (
                            <div
                                key={session.id}
                                className="relative flex items-center gap-3 bg-gray-50 hover:bg-white border border-gray-100 hover:border-gray-200 rounded-lg px-3 py-2 cursor-pointer transition-all group/session"
                            >
                                <Icon
                                    name="clock"
                                    className="text-primary/40 text-xs flex-shrink-0"
                                />
                                <a
                                    href={`?event_id=${session.id}`}
                                    onClick={(click) => onOpen(session.id, click)}
                                    className="after:absolute after:inset-0 rounded text-sm font-medium text-gray-700 group-hover/session:text-primary transition-colors flex-1 truncate focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                                >
                                    {session.title}
                                </a>
                                <span className="text-xs text-gray-500 flex-shrink-0">
                                    {sessionDate?.full}
                                </span>
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

export default function GroupEvents() {
    const { group } = useOutletContext<GroupEventsOutletContext>();
    const location = useLocation();
    const [searchParams, setSearchParams] = useSearchParams();

    // State
    const [viewMode, setViewMode] = useState<EventViewMode>('list');
    const [displayTimezone, setDisplayTimezone] = useState('local'); // 'local' | 'event' | 'UTC' | IANA string
    const [pastShown, setPastShown] = useState(false);
    const [visibleDays, setVisibleDays] = useState<VisibleDays | null>(null);

    const [editModalOpen, setEditModalOpen] = useState(false);
    const [editingEvent, setEditingEvent] = useState<CalendarEvent | null>(null);

    // Permissions
    const canEdit = Boolean(group.user_status?.is_admin || group.user_status?.is_mod);

    const upcomingQuery = useInfiniteQuery({
        queryKey: ['group-events', group.id, 'upcoming'],
        queryFn: ({ pageParam }) => getGroupEvents(group.id, { upcoming: true, page: pageParam }),
        initialPageParam: 1,
        getNextPageParam: nextPageAfter,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const pastQuery = useInfiniteQuery({
        queryKey: ['group-events', group.id, 'past'],
        queryFn: ({ pageParam }) => getGroupEvents(group.id, { upcoming: false, page: pageParam }),
        initialPageParam: 1,
        getNextPageParam: nextPageAfter,
        enabled: pastShown,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const calendarQuery = useQuery({
        queryKey: ['group-events', group.id, 'days', visibleDays],
        queryFn: () =>
            getGroupEvents(group.id, { fromDay: visibleDays?.from, toDay: visibleDays?.to }),
        enabled: viewMode === 'calendar' && visibleDays !== null,
        placeholderData: keepPreviousData,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const selectedEventId = searchParams.get('event_id');
    const linkedId =
        selectedEventId && /^[1-9]\d*$/.test(selectedEventId) ? Number(selectedEventId) : null;
    const linkedQuery = useQuery({
        queryKey: ['group-events', group.id, 'event', linkedId],
        queryFn: () => getCalendarEventForLink(Number(linkedId)),
        enabled: linkedId !== null,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const selectedEvent = linkedId !== null ? (linkedQuery.data ?? null) : null;
    const linkedError = linkedQuery.error;

    useEffect(() => {
        if (linkedError) {
            toast.error(
                getApiErrorMessage(
                    linkedError,
                    __('This event could not be opened.', 'iarf-network'),
                ),
            );
        }
    }, [linkedError]);

    const upcomingEvents = useMemo(() => flattenPages(upcomingQuery.data), [upcomingQuery.data]);
    const pastEvents = useMemo(() => flattenPages(pastQuery.data), [pastQuery.data]);
    const upcomingSections = useMemo(
        () => groupEventsByMonth(upcomingEvents, displayTimezone),
        [upcomingEvents, displayTimezone],
    );
    const pastSections = useMemo(
        () => groupEventsByMonth(pastEvents, displayTimezone),
        [pastEvents, displayTimezone],
    );

    // A click on an event's address opens it; the address stays as the link the reader can share.
    const openEvent = (eventId: number) => {
        setSearchParams({ event_id: String(eventId) }, { replace: true });
    };

    const openFromClick = (eventId: number, click: React.MouseEvent) => {
        if (!isPlainClick(click)) return;
        click.preventDefault();
        openEvent(eventId);
    };

    const handleCloseDetail = () => {
        setSearchParams({}, { replace: true });
    };

    const handleCopyLink = async (e: React.MouseEvent, eventId: number) => {
        e.stopPropagation();
        const url = `${window.location.origin}${location.pathname}?event_id=${eventId}`;
        try {
            await navigator.clipboard.writeText(url);
            toast.success(__('Event link copied to clipboard!', 'iarf-network'));
        } catch {
            toast.error(__('The event link could not be copied.', 'iarf-network'));
        }
    };

    const handleEditClick = () => {
        setEditingEvent(selectedEvent);
        setSearchParams({}, { replace: true });
        setEditModalOpen(true);
    };

    const handleAddNew = () => {
        setEditingEvent(null);
        setEditModalOpen(true);
    };

    const timezones = getTimezones();

    const calendarLocaleOptions = useMemo(() => fullCalendarLocaleOptions(), []);
    // In "event time" every event keeps its own local time, so the calendar gets times without a zone.
    const inEventTime = displayTimezone === 'event';

    const renderSections = (sections: MonthlyEventSection[], faded: boolean) =>
        sections.map((section) => (
            <div
                key={section.label}
                className={
                    faded
                        ? 'animate-fade-in opacity-80 hover:opacity-100 transition-opacity'
                        : 'animate-fade-in'
                }
            >
                <h4 className="text-sm font-bold text-gray-500 uppercase tracking-wider mb-4 pl-1">
                    {section.label}
                </h4>
                <div className="space-y-3">
                    {section.events.map((event) => (
                        <EventRow
                            key={event.id}
                            event={event}
                            displayTimezone={displayTimezone}
                            onOpen={openFromClick}
                            onCopyLink={handleCopyLink}
                        />
                    ))}
                </div>
            </div>
        ));

    const renderCards = (events: CalendarEvent[]) => (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            {events.map((event) => (
                <EventCard
                    key={event.id}
                    event={event}
                    displayTimezone={displayTimezone}
                    onOpen={openFromClick}
                    onCopyLink={handleCopyLink}
                />
            ))}
        </div>
    );

    const showMoreClass =
        'rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 disabled:opacity-50';

    return (
        <div className="animate-fade-in pb-10">
            {/* Header Actions & Controls */}
            <div className="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-4 mb-6">
                <h2 className="text-2xl font-heading font-bold text-primary">
                    {__('Group Events', 'iarf-network')}
                </h2>

                <div className="flex flex-wrap items-center gap-3 w-full lg:w-auto">
                    {/* Timezone Widget */}
                    <div className="relative group/tz bg-white border border-border rounded-lg px-4 py-2 flex items-center gap-3 shadow-sm text-sm hover:border-primary transition-colors cursor-pointer h-[42px]">
                        <Icon name="clock" className="text-gray-400" />
                        <select
                            value={displayTimezone}
                            onChange={(e) => setDisplayTimezone(e.target.value)}
                            className="bg-transparent border-none outline-none text-gray-700 font-medium cursor-pointer appearance-none pr-6 py-0.5"
                            style={{ backgroundImage: 'none' }}
                        >
                            <option value="local">{__('My Local Time', 'iarf-network')}</option>
                            <option value="event">{__('Event Local Time', 'iarf-network')}</option>
                            <option value="UTC">UTC</option>
                            <optgroup label={__('All Timezones', 'iarf-network')}>
                                {timezones
                                    .filter((tz) => tz !== 'UTC')
                                    .map((tz) => (
                                        <option key={tz} value={tz}>
                                            {tz.replace(/_/g, ' ')}
                                        </option>
                                    ))}
                            </optgroup>
                        </select>
                        <Icon
                            name="chevron-down"
                            className="text-xs text-gray-400 absolute right-3 pointer-events-none"
                        />
                    </div>

                    {/* View Switcher */}
                    <div className="flex bg-gray-100 p-1 rounded-lg gap-1 items-center h-[42px]">
                        <button
                            type="button"
                            aria-pressed={viewMode === 'list'}
                            onClick={() => setViewMode('list')}
                            className={`px-4 py-1.5 rounded-md text-sm font-bold flex items-center gap-2 transition-all h-full ${viewMode === 'list' ? 'bg-white text-primary shadow-sm ring-1 ring-black/5' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50'}`}
                        >
                            <Icon name="list" />{' '}
                            <span className="sr-only sm:not-sr-only">
                                {__('List', 'iarf-network')}
                            </span>
                        </button>
                        <button
                            type="button"
                            aria-pressed={viewMode === 'cards'}
                            onClick={() => setViewMode('cards')}
                            className={`px-4 py-1.5 rounded-md text-sm font-bold flex items-center gap-2 transition-all h-full ${viewMode === 'cards' ? 'bg-white text-primary shadow-sm ring-1 ring-black/5' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50'}`}
                        >
                            <Icon name="grid-2" />{' '}
                            <span className="sr-only sm:not-sr-only">
                                {__('Cards', 'iarf-network')}
                            </span>
                        </button>
                        <button
                            type="button"
                            aria-pressed={viewMode === 'calendar'}
                            onClick={() => setViewMode('calendar')}
                            className={`px-4 py-1.5 rounded-md text-sm font-bold flex items-center gap-2 transition-all h-full ${viewMode === 'calendar' ? 'bg-white text-primary shadow-sm ring-1 ring-black/5' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50'}`}
                        >
                            <Icon name="calendar" />{' '}
                            <span className="sr-only sm:not-sr-only">
                                {__('Calendar', 'iarf-network')}
                            </span>
                        </button>
                    </div>

                    {canEdit && (
                        <button
                            onClick={handleAddNew}
                            className="bg-primary text-white px-4 py-2 rounded-lg shadow hover:opacity-90 transition-opacity flex items-center gap-2 text-sm font-bold ml-auto lg:ml-0"
                        >
                            <Icon name="plus" /> {__('Add Event', 'iarf-network')}
                        </button>
                    )}
                </div>
            </div>

            {/* Content Area */}
            {viewMode !== 'calendar' && upcomingQuery.isPending && (
                <div className="py-20 text-center text-gray-500">
                    <Icon name="spinner" className="animate-spin text-2xl" />{' '}
                    {__('Loading events...', 'iarf-network')}
                </div>
            )}

            {viewMode !== 'calendar' && upcomingQuery.isError && (
                <ProductState
                    kind="error"
                    title={__('Group events could not be loaded', 'iarf-network')}
                    message={__(
                        'Please try again. No event data has been changed.',
                        'iarf-network',
                    )}
                    actions={
                        <button
                            type="button"
                            onClick={() => upcomingQuery.refetch()}
                            className="rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white"
                        >
                            {__('Try again', 'iarf-network')}
                        </button>
                    }
                />
            )}

            {viewMode !== 'calendar' && upcomingQuery.isSuccess && (
                <div
                    className={viewMode === 'list' ? 'max-w-4xl mx-auto space-y-12' : 'space-y-12'}
                >
                    {upcomingEvents.length === 0 ? (
                        <div className="text-center py-16 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200">
                            <Icon name="calendar-times" className="text-4xl text-gray-300 mb-3" />
                            <p className="text-gray-500 font-medium">
                                {__('No upcoming events', 'iarf-network')}
                            </p>
                            {canEdit && (
                                <button
                                    onClick={handleAddNew}
                                    className="text-primary font-bold text-sm mt-2 hover:underline"
                                >
                                    {__('Add Event', 'iarf-network')}
                                </button>
                            )}
                        </div>
                    ) : (
                        <div className="space-y-8">
                            <div className="flex items-center gap-4 mb-6">
                                <h3 className="text-xl font-heading font-bold text-gray-800">
                                    {__('Upcoming Events', 'iarf-network')}
                                </h3>
                                <div className="h-px bg-gray-200 flex-1"></div>
                            </div>
                            {viewMode === 'list'
                                ? renderSections(upcomingSections, false)
                                : renderCards(upcomingEvents)}
                        </div>
                    )}

                    {upcomingQuery.hasNextPage && (
                        <div className="text-center">
                            <button
                                type="button"
                                onClick={() => upcomingQuery.fetchNextPage()}
                                disabled={upcomingQuery.isFetchingNextPage}
                                className={showMoreClass}
                            >
                                {__('Show later events', 'iarf-network')}
                            </button>
                        </div>
                    )}

                    <div>
                        <button
                            type="button"
                            aria-expanded={pastShown}
                            aria-controls="group-events-past"
                            onClick={() => setPastShown((shown) => !shown)}
                            className={showMoreClass}
                        >
                            {__('Past Events', 'iarf-network')}
                        </button>

                        {pastShown && (
                            <div id="group-events-past" className="mt-6 space-y-8">
                                {pastQuery.isPending && (
                                    <div className="py-10 text-center text-gray-500">
                                        <Icon name="spinner" className="animate-spin text-2xl" />{' '}
                                        {__('Loading events...', 'iarf-network')}
                                    </div>
                                )}
                                {pastQuery.isError && (
                                    <ProductState
                                        kind="error"
                                        title={__(
                                            'Group events could not be loaded',
                                            'iarf-network',
                                        )}
                                        message={__(
                                            'Please try again. No event data has been changed.',
                                            'iarf-network',
                                        )}
                                        actions={
                                            <button
                                                type="button"
                                                onClick={() => pastQuery.refetch()}
                                                className="rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white"
                                            >
                                                {__('Try again', 'iarf-network')}
                                            </button>
                                        }
                                    />
                                )}
                                {pastQuery.isSuccess && pastEvents.length === 0 && (
                                    <p className="text-center text-gray-500 font-medium">
                                        {__('No past events.', 'iarf-network')}
                                    </p>
                                )}
                                {pastQuery.isSuccess &&
                                    pastEvents.length > 0 &&
                                    (viewMode === 'list'
                                        ? renderSections(pastSections, true)
                                        : renderCards(pastEvents))}
                                {pastQuery.hasNextPage && (
                                    <div className="text-center">
                                        <button
                                            type="button"
                                            onClick={() => pastQuery.fetchNextPage()}
                                            disabled={pastQuery.isFetchingNextPage}
                                            className={showMoreClass}
                                        >
                                            {__('Show earlier events', 'iarf-network')}
                                        </button>
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* CALENDAR VIEW */}
            {viewMode === 'calendar' && calendarQuery.isError && (
                <ProductState
                    kind="error"
                    title={__('Group events could not be loaded', 'iarf-network')}
                    message={__(
                        'Please try again. No event data has been changed.',
                        'iarf-network',
                    )}
                    actions={
                        <button
                            type="button"
                            onClick={() => calendarQuery.refetch()}
                            className="rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white"
                        >
                            {__('Try again', 'iarf-network')}
                        </button>
                    }
                />
            )}

            {viewMode === 'calendar' && !calendarQuery.isError && (
                <div className="bg-white p-4 rounded-xl border border-gray-200 shadow-sm calendar-wrapper">
                    <FullCalendar
                        {...calendarLocaleOptions}
                        plugins={[
                            networkCalendarTheme,
                            dayGridPlugin,
                            timeGridPlugin,
                            listPlugin,
                            interactionPlugin,
                        ]}
                        initialView="dayGridMonth"
                        timeZone={inEventTime ? 'UTC' : displayTimezone}
                        headerToolbar={{
                            left: 'prev,next today',
                            center: 'title',
                            right: 'dayGridMonth,listMonth',
                        }}
                        datesSet={(range) => {
                            // The days asked for run a day beyond the view on each side, which covers every zone.
                            const from = addCalendarDays(range.startStr.slice(0, 10), -1);
                            const to = addCalendarDays(range.endStr.slice(0, 10), 1);
                            setVisibleDays((current) =>
                                current?.from === from && current?.to === to
                                    ? current
                                    : { from, to },
                            );
                        }}
                        events={(calendarQuery.data ?? []).map((event) => {
                            const allDay = Boolean(event.all_day);
                            const zone = event.event_timezone || 'UTC';
                            const lastDay = dayInEventZone(
                                event.end_date || event.start_date,
                                zone,
                            );
                            const time = (value: string) =>
                                inEventTime ? formatForInput(value, zone) : value;
                            return {
                                id: String(event.id),
                                title: event.title,
                                start: allDay
                                    ? dayInEventZone(event.start_date, zone)
                                    : time(event.start_date),
                                end: allDay ? addCalendarDays(lastDay, 1) : time(event.end_date),
                                allDay,
                                color: event.highlighted ? '#1a5494' : '#3788d8',
                                extendedProps: { ...event },
                            };
                        })}
                        eventClick={(info) => openEvent(Number(info.event.id))}
                        height="auto"
                        aspectRatio={1.5}
                        eventTimeFormat={{
                            hour: 'numeric',
                            minute: '2-digit',
                            meridiem: 'short',
                        }}
                    />
                </div>
            )}

            {/* Read-Only Detail Modal */}
            {selectedEvent && (
                <EventDetailModal
                    event={selectedEvent}
                    displayTimezone={displayTimezone}
                    onClose={handleCloseDetail}
                    canEdit={canEdit || selectedEvent.created_by === window.IARF_Settings?.user_id}
                    onEdit={handleEditClick}
                    onCopyLink={handleCopyLink}
                />
            )}

            {/* Edit/Create Modal */}
            {editModalOpen && (
                <EventModal
                    group={group}
                    event={editingEvent}
                    onClose={() => {
                        setEditModalOpen(false);
                        setEditingEvent(null);
                    }}
                />
            )}
        </div>
    );
}
