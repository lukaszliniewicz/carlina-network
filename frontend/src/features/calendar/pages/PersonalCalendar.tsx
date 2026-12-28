import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useLocation, useNavigate } from 'react-router';
import FullCalendar from '@fullcalendar/react';
import networkCalendarTheme from '@/shared/calendar/networkCalendarTheme';
import SiteLink from '@/shared/components/SiteLink';
import dayGridPlugin from '@fullcalendar/react/daygrid';
import interactionPlugin from '@fullcalendar/react/interaction';
import listPlugin from '@fullcalendar/react/list';
import timeGridPlugin from '@fullcalendar/react/timegrid';
import type {
    DatesSetInfo,
    EventClickInfo,
    EventDisplayInfo,
    EventInput,
    CalendarRef,
} from '@fullcalendar/react';
import {
    getPersonalCalendar,
    deletePersonalCalendarEvent,
    exportPersonalCalendar,
    savePersonalCalendarEvent,
    unsavePersonalCalendarEvent,
    type PersonalCalendarFilter,
    type PersonalCalendarGridView,
    type PersonalCalendarItem,
    type PersonalCalendarPreferences,
    type PersonalCalendarResponse,
    type PersonalCalendarSavedView,
    type PersonalCalendarViewMode,
} from '@/api/calendar';
import CalendarExportDialog from '@/features/calendar/components/CalendarExportDialog';
import PersonalEventFormModal from '@/features/calendar/components/PersonalEventFormModal';
import { downloadIcsFile } from '@/features/calendar/utils/calendarExport';
import CalendarReminderControls from '@/features/calendar/components/CalendarReminderControls';
import CalendarWorkspaceControls from '@/features/calendar/components/CalendarWorkspaceControls';
import AttendanceReplies from '@/shared/attendance/AttendanceReplies';
import Icon from '@/shared/components/Icon';
import ProductState from '@/shared/components/ProductState';
import { Button, Heading } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { interpolate } from '@/shared/i18n/interpolate';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { fullCalendarLocaleOptions } from '@/shared/calendar/fullCalendarLocale';
import {
    NETWORK_QUERY_GC_TIME,
    NETWORK_QUERY_STALE_TIME,
    keepPreviousRouteData,
} from '@/shared/query/networkQueryPolicy';
import { dayInEventZone, getUserTimezone } from '@/shared/utils/timezone';
import useModalDialog from '@/shared/components/ui/useModalDialog';

const filterDefinitions = (): Array<{
    key: PersonalCalendarFilter;
    label: string;
    icon: string;
    color: string;
}> => [
    {
        key: 'group_event',
        label: __('Group events', 'iarf-network'),
        icon: 'users',
        color: 'bg-blue-600',
    },
    {
        key: 'meeting',
        label: __('Meetings', 'iarf-network'),
        icon: 'video',
        color: 'bg-violet-600',
    },
    {
        key: 'course',
        label: __('Courses', 'iarf-network'),
        icon: 'graduation-cap',
        color: 'bg-emerald-700',
    },
    { key: 'personal', label: __('Personal', 'iarf-network'), icon: 'lock', color: 'bg-slate-600' },
    {
        key: 'task',
        label: __('Tasks', 'iarf-network'),
        icon: 'check-square',
        color: 'bg-teal-700',
    },
    {
        key: 'saved',
        label: __('Saved events', 'iarf-network'),
        icon: 'bookmark',
        color: 'bg-amber-700',
    },
];

const addDays = (date: Date, days: number) => {
    const copy = new Date(date);
    copy.setUTCDate(copy.getUTCDate() + days);
    return copy;
};

const initialRange = () => {
    const now = new Date();
    return {
        from: addDays(now, -45).toISOString(),
        to: addDays(now, 400).toISOString(),
    };
};

const itemMatchesFilter = (item: PersonalCalendarItem, filters: Set<PersonalCalendarFilter>) => {
    if (filters.size === 0) return false;
    return (
        (filters.has('group_event') && item.sources.includes('group_event')) ||
        (filters.has('meeting') && item.sources.includes('meeting')) ||
        (filters.has('course') && item.sources.includes('course')) ||
        (filters.has('personal') && item.sources.includes('personal')) ||
        (filters.has('task') && item.sources.includes('task')) ||
        (filters.has('saved') && item.saved)
    );
};

// The public events page is the site's own; without one, the "Browse public events" links are left out.
const eventsPageUrl = window.IARF_Settings?.events_page_url ?? '';

const itemColor = (item: PersonalCalendarItem) => {
    if (item.sources.includes('meeting')) return '#7c3aed';
    if (item.sources.includes('course')) return '#047857';
    if (item.sources.includes('personal')) return '#475569';
    if (item.sources.includes('task')) return '#0f766e';
    if (item.sources.includes('group_event')) return '#2563eb';
    return '#b45309';
};

const dateLabel = (item: PersonalCalendarItem, timezone: string) => {
    if (!item.start) return __('Date to be announced', 'iarf-network');
    const start = new Date(item.start);
    if (Number.isNaN(start.getTime())) return item.start;
    if (item.allDay) {
        return start.toLocaleDateString(displayLocale(), {
            weekday: 'short',
            month: 'long',
            day: 'numeric',
            year: 'numeric',
            timeZone: 'UTC',
        });
    }
    return start.toLocaleString(displayLocale(), {
        weekday: 'short',
        month: 'long',
        day: 'numeric',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
        timeZone: timezone,
        timeZoneName: 'short',
    });
};

const sourceLabel = (source: string) => {
    if (source === 'group_event') return __('Group event', 'iarf-network');
    if (source === 'meeting') return __('Meeting', 'iarf-network');
    if (source === 'course') return __('Course', 'iarf-network');
    if (source === 'personal') return __('Private event', 'iarf-network');
    if (source === 'task') return __('Task deadline', 'iarf-network');
    return __('Event', 'iarf-network');
};

const calendarEventContent = (arg: EventDisplayInfo, compactMonth: boolean) => (
    <div
        className="personal-calendar-event-content line-clamp-2 min-w-0 max-w-full whitespace-normal break-words text-xs font-semibold leading-tight"
        title={arg.event.title}
    >
        {arg.timeText && !compactMonth && (
            <span className="mr-1 font-semibold">{arg.timeText}</span>
        )}
        <span>{arg.event.title}</span>
    </div>
);

export default function PersonalCalendar() {
    const queryClient = useQueryClient();
    const calendarRef = useRef<CalendarRef | null>(null);
    const [listRange] = useState(initialRange);
    const preferenceInitializationRef = useRef(false);
    const [viewMode, setViewMode] = useState<PersonalCalendarViewMode>('calendar');
    const [calendarView, setCalendarView] = useState<PersonalCalendarGridView>('dayGridMonth');
    const [isCompactCalendar, setIsCompactCalendar] = useState(
        () => typeof window !== 'undefined' && window.matchMedia('(max-width: 639px)').matches,
    );
    const [calendarRange, setCalendarRange] = useState<ReturnType<typeof initialRange> | null>(
        null,
    );
    const [filters, setFilters] = useState<Set<PersonalCalendarFilter>>(
        () => new Set(filterDefinitions().map((filter) => filter.key)),
    );
    const [conflictsOnly, setConflictsOnly] = useState(false);
    const [preferenceOverride, setPreferenceOverride] =
        useState<PersonalCalendarPreferences | null>(null);
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [exportOpen, setExportOpen] = useState(false);
    const location = useLocation();
    const navigate = useNavigate();
    const syncRequested = new URLSearchParams(location.search).get('sync') === '1';
    const [personalEventOpen, setPersonalEventOpen] = useState(false);
    const [personalEventOpenSequence, setPersonalEventOpenSequence] = useState(0);
    const [personalEventToEdit, setPersonalEventToEdit] = useState<PersonalCalendarItem | null>(
        null,
    );
    const calendarLocaleOptions = useMemo(() => fullCalendarLocaleOptions(), []);
    const activeRange = viewMode === 'list' ? listRange : calendarRange;
    const queryFrom = activeRange?.from;
    const queryTo = activeRange?.to;
    const exportRange = activeRange ?? listRange;
    const closeExport = useCallback(() => {
        setExportOpen(false);
        if (syncRequested) {
            const next = new URLSearchParams(location.search);
            next.delete('sync');
            navigate({ search: next.toString(), hash: location.hash }, { replace: true });
        }
    }, [location.hash, location.search, navigate, syncRequested]);

    useEffect(() => {
        const mediaQuery = window.matchMedia('(max-width: 639px)');
        const updateCompactCalendar = () => setIsCompactCalendar(mediaQuery.matches);
        updateCompactCalendar();
        mediaQuery.addEventListener('change', updateCompactCalendar);
        return () => mediaQuery.removeEventListener('change', updateCompactCalendar);
    }, []);

    const detailDialog = useModalDialog(() => setSelectedId(null));

    const query = useQuery({
        queryKey: ['personal-calendar', queryFrom, queryTo],
        enabled: activeRange !== null,
        queryFn: () => {
            if (!queryFrom || !queryTo) throw new Error('Calendar range is not ready');
            return getPersonalCalendar(queryFrom, queryTo);
        },
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        placeholderData: keepPreviousRouteData,
        refetchOnWindowFocus: true,
    });

    const responsePreferences = query.data?.meta.preferences;
    const preferences =
        preferenceOverride &&
        (!responsePreferences || preferenceOverride.revision >= responsePreferences.revision)
            ? preferenceOverride
            : responsePreferences;
    const displayTimezone = preferences?.timezone || getUserTimezone() || 'UTC';
    const selected = selectedId
        ? query.data?.items.find((item) => item.id === selectedId) || null
        : null;

    const applyView = useCallback((view: PersonalCalendarSavedView) => {
        setViewMode(view.mode);
        setCalendarView(view.calendar_view);
        setFilters(new Set(view.sources));
        setConflictsOnly(view.conflicts_only);
        if (view.mode === 'calendar') {
            window.requestAnimationFrame(() =>
                calendarRef.current?.getApi().changeView(view.calendar_view),
            );
        }
    }, []);

    useEffect(() => {
        if (!preferences || preferenceInitializationRef.current) return;
        preferenceInitializationRef.current = true;
        const defaultView = preferences.views.find(
            (view) => view.id === preferences.default_view_id,
        );
        // Server preferences arrive asynchronously; applying the initial saved view is
        // a one-time hydration step, guarded against overwriting later user choices.
        // eslint-disable-next-line react-hooks/set-state-in-effect
        if (defaultView) applyView(defaultView);
    }, [applyView, preferences]);

    const updateSaved = useMutation({
        mutationFn: ({ eventId, saved }: { eventId: number; saved: boolean }) =>
            saved ? unsavePersonalCalendarEvent(eventId) : savePersonalCalendarEvent(eventId),
        onSuccess: (_data, variables) => {
            queryClient.invalidateQueries({ queryKey: ['personal-calendar'] });
            queryClient.setQueriesData(
                { queryKey: ['personal-calendar'] },
                (current: PersonalCalendarResponse | undefined) =>
                    current
                        ? {
                              ...current,
                              items: current.items.map((item) =>
                                  item.event_id === variables.eventId
                                      ? { ...item, saved: !variables.saved }
                                      : item,
                              ),
                          }
                        : current,
            );
            toast.success(
                variables.saved
                    ? __('Removed from My Calendar.', 'iarf-network')
                    : __('Saved to My Calendar.', 'iarf-network'),
            );
        },
        onError: () =>
            toast.error(__('The saved-event preference could not be updated.', 'iarf-network')),
    });

    const downloadItem = useMutation({
        mutationFn: (itemId: string) =>
            exportPersonalCalendar([itemId], exportRange.from, exportRange.to),
        onSuccess: (calendarExport) => {
            downloadIcsFile(calendarExport);
            toast.success(__('Calendar item downloaded.', 'iarf-network'));
        },
        onError: () =>
            toast.error(
                __(
                    'This calendar item could not be downloaded. Refresh and try again.',
                    'iarf-network',
                ),
            ),
    });

    const deletePersonalEvent = useMutation({
        mutationFn: ({
            eventId,
            expectedRevision,
        }: {
            eventId: number;
            expectedRevision: number;
        }) => deletePersonalCalendarEvent(eventId, expectedRevision),
        onSuccess: () => {
            setSelectedId(null);
            queryClient.invalidateQueries({ queryKey: ['personal-calendar'] });
            toast.success(__('Private event deleted.', 'iarf-network'));
        },
        onError: () => {
            queryClient.invalidateQueries({ queryKey: ['personal-calendar'] });
            toast.error(
                __(
                    'This private event changed elsewhere or could not be deleted. Refresh and try again.',
                    'iarf-network',
                ),
            );
        },
    });

    const items = useMemo(
        () =>
            (query.data?.items || []).filter(
                (item) =>
                    itemMatchesFilter(item, filters) && (!conflictsOnly || item.conflict_count > 0),
            ),
        [conflictsOnly, query.data?.items, filters],
    );

    const calendarEvents = useMemo<EventInput[]>(
        () =>
            items.map((item) => ({
                id: item.id,
                title: item.title,
                start: item.start || undefined,
                end: item.end || undefined,
                allDay: item.allDay,
                color: itemColor(item),
                className:
                    preferences?.conflict_warnings && item.conflict_count > 0
                        ? 'iarf-calendar-conflict'
                        : '',
                extendedProps: { personalCalendarItem: item },
            })),
        [items, preferences?.conflict_warnings],
    );

    const toggleFilter = (key: PersonalCalendarFilter) => {
        setFilters((current) => {
            const next = new Set(current);
            if (next.has(key)) next.delete(key);
            else next.add(key);
            return next;
        });
    };

    const changeViewMode = (nextMode: PersonalCalendarViewMode) => {
        setViewMode(nextMode);
    };

    const handleDatesSet = (dates: DatesSetInfo) => {
        if (viewMode !== 'calendar') return;
        const from = dates.start.toISOString();
        const to = dates.end.toISOString();
        if (['dayGridMonth', 'timeGridWeek', 'listMonth'].includes(dates.view.type)) {
            setCalendarView(dates.view.type as PersonalCalendarGridView);
        }
        setCalendarRange((current) =>
            current?.from === from && current.to === to ? current : { from, to },
        );
    };

    const handleEventClick = (event: EventClickInfo) => {
        event.jsEvent.preventDefault();
        const item = event.event.extendedProps.personalCalendarItem as PersonalCalendarItem;
        setSelectedId(item.id);
    };

    const openPersonalEvent = (item: PersonalCalendarItem | null = null) => {
        setSelectedId(null);
        setPersonalEventToEdit(item);
        setPersonalEventOpenSequence((sequence) => sequence + 1);
        setPersonalEventOpen(true);
    };

    const closePersonalEvent = () => {
        setPersonalEventOpen(false);
        setPersonalEventToEdit(null);
    };

    const confirmDeletePersonalEvent = async () => {
        if (
            !selected?.personal_event_id ||
            !selected.owner_actions?.can_delete ||
            deletePersonalEvent.isPending
        )
            return;
        const confirmed = await confirmDialog({
            title: __('Delete private event?', 'iarf-network'),
            message: __(
                'This removes the event from your private calendar. It will not affect Network events, meetings, courses, or tasks.',
                'iarf-network',
            ),
            confirmLabel: __('Delete event', 'iarf-network'),
            cancelLabel: __('Keep event', 'iarf-network'),
            tone: 'danger',
        });
        if (!confirmed) return;
        const expectedRevision = selected.owner_actions.revision;
        if (!expectedRevision) {
            toast.error(
                __('This private event changed elsewhere. Refresh and try again.', 'iarf-network'),
            );
            return;
        }
        deletePersonalEvent.mutate({ eventId: selected.personal_event_id, expectedRevision });
    };

    const counts = query.data?.meta.counts;

    if (query.isError && !query.data) {
        return (
            <ProductState
                kind="error"
                title={__('Your calendar could not be loaded', 'iarf-network')}
                message={__(
                    'Please try again. Your saved events and source calendars have not been changed.',
                    'iarf-network',
                )}
                actions={
                    <button
                        type="button"
                        onClick={() => query.refetch()}
                        className="rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white"
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                }
            />
        );
    }

    return (
        <section
            className="iarf-personal-calendar mx-auto max-w-7xl px-4 pb-12"
            aria-labelledby="personal-calendar-title"
        >
            <header className="mb-6 flex flex-col gap-4 border-b border-gray-200 pb-5 xl:flex-row xl:items-end xl:justify-between">
                <div>
                    <Heading
                        as="h1"
                        size="page"
                        weight="bold"
                        id="personal-calendar-title"
                        className="text-gray-900"
                    >
                        {__('Calendar', 'iarf-network')}
                    </Heading>
                    <p className="mt-2 max-w-3xl text-sm text-gray-600">
                        {__(
                            'One view of your private events, group events and meetings, course sessions, task deadlines, and events you saved. Linked items are merged automatically.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-3 xl:flex-nowrap">
                    <Button
                        onClick={() => openPersonalEvent()}
                        variant="primary"
                        size="md"
                        icon="plus"
                        label={__('Add private event', 'iarf-network')}
                    />
                    <Button
                        onClick={() => setExportOpen(true)}
                        size="md"
                        icon="download"
                        label={__('Export & sync', 'iarf-network')}
                    />
                    <div
                        className="flex rounded-lg bg-gray-100 p-1"
                        role="group"
                        aria-label={__('Calendar view', 'iarf-network')}
                    >
                        <button
                            type="button"
                            onClick={() => changeViewMode('calendar')}
                            className={`rounded-md px-4 py-2 text-sm font-bold ${viewMode === 'calendar' ? 'bg-white text-primary shadow-sm' : 'text-gray-600'}`}
                        >
                            <Icon name="calendar" className="mr-2" />{' '}
                            {__('Calendar', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            onClick={() => changeViewMode('list')}
                            className={`rounded-md px-4 py-2 text-sm font-bold ${viewMode === 'list' ? 'bg-white text-primary shadow-sm' : 'text-gray-600'}`}
                        >
                            <Icon name="list" className="mr-2" /> {__('List', 'iarf-network')}
                        </button>
                    </div>
                </div>
            </header>

            {preferences && (
                <CalendarWorkspaceControls
                    preferences={preferences}
                    filters={filters}
                    viewMode={viewMode}
                    calendarView={calendarView}
                    conflictsOnly={conflictsOnly}
                    onApplyView={applyView}
                    onSaved={(updated: PersonalCalendarPreferences) => {
                        setPreferenceOverride(updated);
                    }}
                />
            )}

            <div
                className="mb-5 flex flex-wrap gap-2"
                aria-label={__('Calendar source filters', 'iarf-network')}
            >
                {filterDefinitions().map((filter) => {
                    const active = filters.has(filter.key);
                    const count = counts?.[filter.key] ?? 0;
                    return (
                        <button
                            key={filter.key}
                            type="button"
                            aria-pressed={active}
                            onClick={() => toggleFilter(filter.key)}
                            className={`inline-flex items-center gap-2 rounded-full border px-3 py-2 text-sm font-bold transition-colors ${
                                active
                                    ? 'border-gray-300 bg-white text-gray-900 shadow-sm'
                                    : 'border-gray-200 bg-gray-50 text-gray-500'
                            }`}
                        >
                            <span
                                className={`h-2.5 w-2.5 rounded-full ${filter.color}`}
                                aria-hidden="true"
                            />
                            {filter.label}
                            <span className="rounded-full bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600">
                                {count}
                            </span>
                        </button>
                    );
                })}
                {(query.data?.meta.conflicts.items || 0) > 0 && (
                    <button
                        type="button"
                        aria-pressed={conflictsOnly}
                        onClick={() => setConflictsOnly((current) => !current)}
                        className={`inline-flex items-center gap-2 rounded-full border px-3 py-2 text-sm font-bold ${
                            conflictsOnly
                                ? 'border-amber-400 bg-amber-50 text-amber-900'
                                : 'border-gray-300 bg-white text-gray-700'
                        }`}
                    >
                        <Icon name="triangle-exclamation" />
                        {sprintf(
                            _n(
                                '%d overlapping',
                                '%d overlapping',
                                query.data?.meta.conflicts.items ?? 0,
                                'iarf-network',
                            ),
                            query.data?.meta.conflicts.items ?? 0,
                        )}
                    </button>
                )}
            </div>

            {preferences?.conflict_warnings && (query.data?.meta.conflicts.pairs || 0) > 0 && (
                <div
                    className="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950"
                    role="status"
                >
                    <span>
                        {interpolate(
                            sprintf(
                                _n(
                                    '<strong>%d</strong> schedule overlap detected among timed items. All-day entries are not treated as conflicts.',
                                    '<strong>%d</strong> schedule overlaps detected among timed items. All-day entries are not treated as conflicts.',
                                    query.data?.meta.conflicts.pairs ?? 0,
                                    'iarf-network',
                                ),
                                query.data?.meta.conflicts.pairs ?? 0,
                            ),
                            { strong: <strong /> },
                        )}
                    </span>
                    <button
                        type="button"
                        onClick={() => setConflictsOnly(true)}
                        className="font-bold text-amber-900 underline underline-offset-2"
                    >
                        {__('Review conflicts', 'iarf-network')}
                    </button>
                </div>
            )}

            {query.isLoading && viewMode === 'list' ? (
                <div
                    className="rounded-xl border border-gray-200 bg-white py-24 text-center text-gray-500"
                    role="status"
                >
                    <Icon name="spinner" className="mr-2 animate-spin text-primary" />{' '}
                    {__('Loading your calendar…', 'iarf-network')}
                </div>
            ) : viewMode === 'calendar' ? (
                <>
                    {query.isPending ? (
                        <div className="mb-3 py-3 text-gray-500" role="status">
                            <Icon name="spinner" className="mr-2 animate-spin text-primary" />
                            {__('Loading your calendar…', 'iarf-network')}
                        </div>
                    ) : (
                        items.length === 0 && (
                            <div
                                className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-blue-100 bg-blue-50 px-4 py-3 text-sm text-blue-950"
                                role="status"
                            >
                                <span>
                                    {__(
                                        'No items in this range. Use the calendar arrows to browse other dates or adjust the source filters.',
                                        'iarf-network',
                                    )}
                                </span>
                                <SiteLink
                                    href={eventsPageUrl}
                                    className="font-bold text-primary hover:underline"
                                >
                                    {__('Browse public events', 'iarf-network')}
                                </SiteLink>
                            </div>
                        )
                    )}
                    <div className="calendar-wrapper personal-calendar-grid -mx-2 rounded-lg border border-gray-200 bg-white px-1 py-3 shadow-sm sm:mx-0 sm:rounded-xl sm:p-5">
                        <FullCalendar
                            {...calendarLocaleOptions}
                            ref={calendarRef}
                            plugins={[
                                networkCalendarTheme,
                                dayGridPlugin,
                                timeGridPlugin,
                                listPlugin,
                                interactionPlugin,
                            ]}
                            initialView={calendarView}
                            timeZone={displayTimezone}
                            headerToolbar={{
                                left: 'prev,next today',
                                center: 'title',
                                right: 'dayGridMonth,timeGridWeek,listMonth',
                            }}
                            events={calendarEvents}
                            datesSet={handleDatesSet}
                            eventClick={handleEventClick}
                            eventContent={(arg) =>
                                calendarEventContent(
                                    arg,
                                    isCompactCalendar && calendarView === 'dayGridMonth',
                                )
                            }
                            height="auto"
                            nowIndicator
                            dayMaxEvents={isCompactCalendar ? 2 : true}
                            eventDisplay={
                                isCompactCalendar && calendarView === 'dayGridMonth'
                                    ? 'list-item'
                                    : 'block'
                            }
                            eventDidMount={(info) => {
                                info.el.setAttribute('title', info.event.title);
                                info.el.setAttribute('aria-label', info.event.title);
                            }}
                            eventTimeFormat={{
                                hour: 'numeric',
                                minute: '2-digit',
                                meridiem: 'short',
                            }}
                        />
                    </div>
                </>
            ) : items.length === 0 ? (
                <ProductState
                    kind="empty"
                    title={__('Nothing in this timeline', 'iarf-network')}
                    message={__(
                        'Enable another source filter or save a public event from the Events page.',
                        'iarf-network',
                    )}
                    actions={
                        <SiteLink
                            href={eventsPageUrl}
                            className="font-bold text-primary hover:underline"
                        >
                            {__('Browse public events', 'iarf-network')}
                        </SiteLink>
                    }
                />
            ) : (
                <div className="space-y-3">
                    {items.map((item) => (
                        <article
                            key={item.id}
                            className="grid gap-4 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:grid-cols-[14rem_minmax(0,1fr)_auto] sm:items-stretch"
                        >
                            <div className="flex min-w-0 flex-col justify-center border-b border-gray-100 pb-3 sm:border-b-0 sm:border-r sm:pb-0 sm:pr-5">
                                <time
                                    dateTime={item.start || undefined}
                                    className="text-sm font-bold leading-snug text-gray-900"
                                >
                                    {dateLabel(item, displayTimezone)}
                                </time>
                                {!item.allDay && (
                                    <p className="mt-1 text-xs text-gray-500">
                                        {item.timezone && item.timezone !== displayTimezone
                                            ? sprintf(
                                                  /* translators: 1: the calendar's time zone, 2: the event's original time zone. */
                                                  __('%1$s · event: %2$s', 'iarf-network'),
                                                  displayTimezone.replace(/_/g, ' '),
                                                  item.timezone.replace(/_/g, ' '),
                                              )
                                            : displayTimezone.replace(/_/g, ' ')}
                                    </p>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => setSelectedId(item.id)}
                                className="m-0 min-w-0 self-center border-0 bg-transparent p-0 text-left shadow-none"
                            >
                                <Heading
                                    as="h2"
                                    size="card"
                                    weight="bold"
                                    className="text-gray-900 hover:text-primary"
                                >
                                    {item.title}
                                </Heading>
                                <div className="mt-2 flex flex-wrap gap-1.5">
                                    {item.sources
                                        .filter((source) => source !== 'calendar_event')
                                        .map((source) => (
                                            <span
                                                key={source}
                                                className="rounded-full bg-gray-100 px-2 py-1 text-xs font-bold text-gray-600"
                                            >
                                                {sourceLabel(source)}
                                            </span>
                                        ))}
                                    {item.saved && (
                                        <span className="rounded-full bg-amber-50 px-2 py-1 text-xs font-bold text-amber-800">
                                            {__('Saved', 'iarf-network')}
                                        </span>
                                    )}
                                    {preferences?.conflict_warnings && item.conflict_count > 0 && (
                                        <span className="rounded-full bg-amber-100 px-2 py-1 text-xs font-bold text-amber-900">
                                            <Icon name="triangle-exclamation" className="mr-1" />
                                            {sprintf(
                                                _n(
                                                    '%d overlap',
                                                    '%d overlaps',
                                                    item.conflict_count,
                                                    'iarf-network',
                                                ),
                                                item.conflict_count,
                                            )}
                                        </span>
                                    )}
                                    {(item.notification_coverage?.effective.length || 0) > 0 && (
                                        <span className="rounded-full bg-blue-50 px-2 py-1 text-xs font-bold text-blue-800">
                                            <Icon name="bell" className="mr-1" />
                                            {item.notification_coverage.effective.length}
                                        </span>
                                    )}
                                </div>
                            </button>
                            {item.action_url || item.url ? (
                                <a
                                    href={item.action_url || item.url}
                                    className="inline-flex min-h-10 self-center items-center justify-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-bold text-primary hover:bg-gray-50"
                                >
                                    {__('Open', 'iarf-network')}{' '}
                                    <Icon name="arrow-right" className="ml-2" />
                                </a>
                            ) : item.sources.includes('personal') ? (
                                <span className="inline-flex min-h-10 self-center items-center justify-center rounded-lg border border-slate-200 bg-slate-50 px-4 py-2 text-sm font-bold text-slate-700">
                                    <Icon name="lock" className="mr-2" />{' '}
                                    {__('Private', 'iarf-network')}
                                </span>
                            ) : (
                                <span className="inline-flex min-h-10 self-center items-center justify-center rounded-lg border border-teal-100 bg-teal-50 px-4 py-2 text-sm font-bold text-teal-800">
                                    <Icon name="check-square" className="mr-2" />{' '}
                                    {__('Task deadline', 'iarf-network')}
                                </span>
                            )}
                        </article>
                    ))}
                </div>
            )}

            {selected && (
                <div
                    {...detailDialog.backdrop}
                    className="fixed inset-0 z-[1000] flex items-center justify-center bg-black/50 p-4"
                >
                    <article
                        {...detailDialog.frame}
                        aria-labelledby="personal-calendar-detail-title"
                        className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white p-6 shadow-2xl"
                    >
                        <div className="flex items-start justify-between gap-4">
                            <div>
                                <p className="text-sm font-bold text-primary">
                                    {dateLabel(selected, displayTimezone)}
                                </p>
                                <Heading
                                    as="h2"
                                    size="section"
                                    weight="bold"
                                    id="personal-calendar-detail-title"
                                    className="mt-1 text-gray-900"
                                >
                                    {selected.title}
                                </Heading>
                                {!selected.allDay && (
                                    <p className="mt-1 text-xs text-gray-500">
                                        {selected.timezone && selected.timezone !== displayTimezone
                                            ? sprintf(
                                                  /* translators: 1: the calendar's displayed time zone, 2: the event's original time zone. */
                                                  __(
                                                      'Displayed in %1$s · originally %2$s',
                                                      'iarf-network',
                                                  ),
                                                  displayTimezone.replace(/_/g, ' '),
                                                  selected.timezone.replace(/_/g, ' '),
                                              )
                                            : sprintf(
                                                  __('Displayed in %s', 'iarf-network'),
                                                  displayTimezone.replace(/_/g, ' '),
                                              )}
                                    </p>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => setSelectedId(null)}
                                className="rounded-full p-2 text-gray-500 hover:bg-gray-100"
                                aria-label={__('Close event details', 'iarf-network')}
                            >
                                <Icon name="xmark" />
                            </button>
                        </div>
                        {selected.description && (
                            <p className="mt-4 text-sm leading-6 text-gray-600">
                                {selected.description}
                            </p>
                        )}
                        {selected.location && (
                            <p className="mt-3 flex items-start gap-2 text-sm text-gray-600">
                                <Icon
                                    name="location-dot"
                                    className="mt-0.5 flex-none text-primary"
                                    aria-hidden="true"
                                />
                                <span>{selected.location}</span>
                            </p>
                        )}
                        {selected.attendance && (
                            <AttendanceReplies
                                key={selected.id}
                                kind={selected.attendance.kind}
                                id={selected.attendance.id}
                                shownTime={dateLabel(selected, displayTimezone)}
                                timeText={(startAt) =>
                                    dateLabel(
                                        {
                                            ...selected,
                                            start: selected.allDay
                                                ? dayInEventZone(startAt, selected.timezone)
                                                : startAt,
                                        },
                                        displayTimezone,
                                    )
                                }
                                className="mt-4 rounded-lg border border-gray-200 p-4"
                            />
                        )}
                        {preferences?.conflict_warnings && selected.conflict_count > 0 && (
                            <section
                                className="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3"
                                aria-labelledby="selected-calendar-conflicts"
                            >
                                <Heading
                                    as="h3"
                                    size="card"
                                    weight="bold"
                                    id="selected-calendar-conflicts"
                                    className="text-sm text-amber-950"
                                >
                                    <Icon name="triangle-exclamation" className="mr-2" />
                                    {sprintf(
                                        _n(
                                            'Overlaps %d timed item',
                                            'Overlaps %d timed items',
                                            selected.conflict_count,
                                            'iarf-network',
                                        ),
                                        selected.conflict_count,
                                    )}
                                </Heading>
                                <div className="mt-2 flex flex-wrap gap-2">
                                    {selected.conflict_ids.map((conflictId) => {
                                        const conflict = query.data?.items.find(
                                            (item) => item.id === conflictId,
                                        );
                                        if (!conflict) return null;
                                        return (
                                            <button
                                                key={conflictId}
                                                type="button"
                                                onClick={() => setSelectedId(conflict.id)}
                                                className="rounded-full border border-amber-300 bg-white px-3 py-1.5 text-xs font-bold text-amber-900 hover:border-amber-500"
                                            >
                                                {conflict.title}
                                            </button>
                                        );
                                    })}
                                </div>
                            </section>
                        )}
                        <div className="mt-5 space-y-2">
                            {selected.source_refs.map((source) =>
                                source.url ? (
                                    <a
                                        key={`${source.type}:${source.id}`}
                                        href={source.url}
                                        className="flex items-center justify-between rounded-lg border border-gray-200 px-4 py-3 text-sm font-bold text-gray-800 hover:border-primary hover:text-primary"
                                    >
                                        <span>
                                            {selected.task_provider === 'coursework'
                                                ? __('Coursework', 'iarf-network')
                                                : source.label}
                                        </span>
                                        <Icon name="arrow-up-right-from-square" />
                                    </a>
                                ) : (
                                    <div
                                        key={`${source.type}:${source.id}`}
                                        className="flex items-center justify-between rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm font-bold text-gray-700"
                                    >
                                        <span>{source.label}</span>
                                        <Icon
                                            name={
                                                source.type === 'personal' ? 'lock' : 'check-square'
                                            }
                                        />
                                    </div>
                                ),
                            )}
                        </div>
                        {preferences && selected.reminder_supported !== false && (
                            <CalendarReminderControls
                                key={`${selected.id}:${preferences.reminder_defaults.lead_minutes}:${preferences.reminder_defaults.channels.join(',')}`}
                                item={selected}
                                timezone={displayTimezone}
                                defaultLead={preferences.reminder_defaults.lead_minutes}
                                defaultChannels={preferences.reminder_defaults.channels}
                                onChanged={() =>
                                    queryClient.invalidateQueries({
                                        queryKey: ['personal-calendar'],
                                    })
                                }
                            />
                        )}
                        {selected.reminder_supported === false && (
                            <p className="mt-5 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs leading-5 text-gray-600">
                                {selected.task_provider === 'coursework'
                                    ? __(
                                          'You are reminded the day before coursework is due, in the way chosen in your notification settings.',
                                          'iarf-network',
                                      )
                                    : __(
                                          'Reminders are not available for task deadlines. Open the task to manage its due date.',
                                          'iarf-network',
                                      )}
                            </p>
                        )}
                        <div className="mt-6 flex flex-wrap justify-end gap-3">
                            {selected.owner_actions?.can_edit && selected.personal_event_id && (
                                <button
                                    type="button"
                                    onClick={() => openPersonalEvent(selected)}
                                    className="inline-flex min-h-10 items-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:border-primary hover:text-primary"
                                >
                                    <Icon name="pencil" className="mr-2" />{' '}
                                    {__('Edit private event', 'iarf-network')}
                                </button>
                            )}
                            {selected.owner_actions?.can_delete && selected.personal_event_id && (
                                <button
                                    type="button"
                                    disabled={deletePersonalEvent.isPending}
                                    onClick={() => void confirmDeletePersonalEvent()}
                                    className="inline-flex min-h-10 items-center rounded-lg border border-red-200 px-4 py-2 text-sm font-bold text-red-700 hover:bg-red-50 disabled:opacity-50"
                                >
                                    <Icon
                                        name={deletePersonalEvent.isPending ? 'spinner' : 'trash'}
                                        className={`mr-2 ${deletePersonalEvent.isPending ? 'animate-spin' : ''}`}
                                    />
                                    {__('Delete private event', 'iarf-network')}
                                </button>
                            )}
                            {selected.google_calendar_url && (
                                <a
                                    href={selected.google_calendar_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex min-h-10 items-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50"
                                >
                                    <Icon name="calendar-plus" className="mr-2" />{' '}
                                    {__('Google Calendar', 'iarf-network')}
                                </a>
                            )}
                            {selected.start && (
                                <button
                                    type="button"
                                    disabled={downloadItem.isPending}
                                    onClick={() => downloadItem.mutate(selected.id)}
                                    className="inline-flex min-h-10 items-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                >
                                    <Icon
                                        name={downloadItem.isPending ? 'spinner' : 'download'}
                                        className={`mr-2 ${downloadItem.isPending ? 'animate-spin' : ''}`}
                                    />
                                    {__('Download calendar file', 'iarf-network')}
                                </button>
                            )}
                            {selected.event_id > 0 && (
                                <button
                                    type="button"
                                    disabled={updateSaved.isPending}
                                    onClick={() =>
                                        updateSaved.mutate({
                                            eventId: selected.event_id,
                                            saved: selected.saved,
                                        })
                                    }
                                    className="inline-flex min-h-10 items-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                >
                                    <Icon
                                        name={selected.saved ? 'bookmark' : 'bookmark'}
                                        className="mr-2"
                                    />
                                    {selected.saved
                                        ? __('Remove saved event', 'iarf-network')
                                        : __('Save event', 'iarf-network')}
                                </button>
                            )}
                            {(selected.action_url || selected.url) && (
                                <a
                                    href={selected.action_url || selected.url}
                                    className="inline-flex min-h-10 items-center rounded-lg bg-primary px-5 py-2 text-sm font-bold text-white hover:opacity-90"
                                >
                                    {__('Open details', 'iarf-network')}
                                </a>
                            )}
                        </div>
                    </article>
                </div>
            )}

            <CalendarExportDialog
                open={exportOpen || syncRequested}
                items={items}
                from={exportRange.from}
                to={exportRange.to}
                onClose={closeExport}
            />

            {personalEventOpen && (
                <PersonalEventFormModal
                    key={`${personalEventToEdit?.id || 'new-private-event'}:${personalEventOpenSequence}`}
                    open
                    timezone={displayTimezone}
                    event={personalEventToEdit}
                    onClose={closePersonalEvent}
                    onSaved={() =>
                        queryClient.invalidateQueries({ queryKey: ['personal-calendar'] })
                    }
                />
            )}
        </section>
    );
}
