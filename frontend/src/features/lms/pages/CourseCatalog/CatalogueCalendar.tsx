import './catalogueCalendar.css';
import { Suspense, lazy, useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getPersonalCalendarPreferences } from '@/api/calendar';
import { getCourse } from '@/api/lms';
import type { ContentLanguage } from '@/types';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import { toast } from '@/shared/feedback';
import { formatDateTime, interfaceLocale } from '@/shared/i18n';
import { displayLocale, firstDayOfWeek, formatList, languageName } from '@/shared/i18n/locale';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { getInternalNetworkPath } from '@/shared/navigation/safeNavigation';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { getUserTimezone } from '@/shared/utils/userTimezone';
import { isValidTimezone } from '@/shared/utils/timezoneOptions';
import CourseRouteLink from '../../components/CourseRouteLink';
import { courseContentLanguage, courseTextLanguage } from '../../utils/courseTextLanguage';
import { courseTypeLabel } from '../../utils/courseTypeLabel';
import { courseSessionPath } from '../../utils/permalinks';
import {
    addMonths,
    calendarSessionDays,
    civilDate,
    entriesByDay,
    monthOf,
    monthWeeks,
    nextMonthWithEntries,
    zonedDay,
    type CalendarCourse,
    type CalendarSessionDay,
    type CalendarSlot,
} from './catalogueCalendarDates';

const CourseCalendarDialog = lazy(() =>
    loadChunkWithRecovery(() => import('../../components/CourseCalendarDialog')),
);

type CalendarView = 'month' | 'list';

interface CatalogueCalendarProps {
    courses: CalendarCourse[];
    contentLanguage: string;
    contentLanguages: ContentLanguage[];
    isApprovedMember: boolean;
    filtered: boolean;
    onClearFilters: () => void;
}

/** Day cells show this many entries before "N more". */
const DAY_CELL_LIMIT = 3;
const PHONE_QUERY = '(max-width: 639px)';

const subscribePhone = (onChange: () => void) => {
    const query = window.matchMedia(PHONE_QUERY);
    query.addEventListener('change', onChange);
    return () => query.removeEventListener('change', onChange);
};
const readPhone = () => window.matchMedia(PHONE_QUERY).matches;

const zoneLabel = (zone: string) => zone.replace(/_/g, ' ');

const monthLabel = (month: string) =>
    formatDateTime(civilDate(month), { month: 'long', year: 'numeric', timeZone: 'UTC' });

const dayLabel = (day: string) =>
    formatDateTime(civilDate(day), {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    });

const timeRange = (slot: CalendarSlot, timeZone: string): string => {
    const options: Intl.DateTimeFormatOptions = { hour: 'numeric', minute: '2-digit', timeZone };
    try {
        return new Intl.DateTimeFormat(displayLocale(), options).formatRange(
            slot.startMs,
            slot.endMs,
        );
    } catch {
        return formatDateTime(slot.startMs, options);
    }
};

const startTime = (slot: CalendarSlot, timeZone: string): string =>
    formatDateTime(slot.startMs, { hour: 'numeric', minute: '2-digit', timeZone });

const weekdayHeadings = (firstDay: number) =>
    Array.from({ length: 7 }, (_, index) => {
        // 1 January 2023 was a Sunday.
        const date = new Date(Date.UTC(2023, 0, 1 + ((firstDay + index) % 7), 12));
        return {
            narrow: formatDateTime(date, { weekday: 'narrow', timeZone: 'UTC' }),
            short: formatDateTime(date, { weekday: 'short', timeZone: 'UTC' }),
            long: formatDateTime(date, { weekday: 'long', timeZone: 'UTC' }),
        };
    });

/** The in-app path of a slot: its permalink when it is a Network page, else built from IDs. */
const slotPath = (entry: CalendarSessionDay, slot: CalendarSlot): string => {
    try {
        const url = new URL(slot.permalink, window.location.origin);
        const path = getInternalNetworkPath(
            url,
            window.IARF_Settings?.app_root || '/network',
            window.location.origin,
        );
        if (path) return path;
    } catch {
        // Fall through to the ID route, which the course page resolves too.
    }
    return courseSessionPath(entry.course, slot.leafId);
};

/** "Course: Session, Thursday 3 December 2026, 10:00 to 11:30 (Europe/Warsaw)". */
const entryName = (entry: CalendarSessionDay, timeZone: string): string =>
    sprintf(
        /* translators: 1: course title, 2: session title, 3: date, 4: one or more times, 5: time zone. */
        __('%1$s: %2$s, %3$s, %4$s (%5$s)', 'iarf-network'),
        entry.course.title,
        entry.sessionTitle,
        dayLabel(entry.day),
        formatList(entry.slots.map((slot) => timeRange(slot, timeZone))),
        zoneLabel(timeZone),
    );

function SlotCalendarButton({
    entry,
    contentLanguage,
}: {
    entry: CalendarSessionDay;
    contentLanguage: string;
}) {
    const [state, setState] = useState<'closed' | 'loading' | 'open'>('closed');
    const [course, setCourse] = useState<CalendarCourse | null>(null);
    const open = () => {
        setState('loading');
        getCourse(entry.course.slug || entry.course.id, contentLanguage || undefined)
            .then((loaded) => {
                setCourse(loaded);
                setState('open');
            })
            .catch((error: unknown) => {
                setState('closed');
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('Calendar details could not be loaded.', 'iarf-network'),
                    ),
                );
            });
    };
    return (
        <>
            <button
                type="button"
                className="catalogue-calendar-add"
                onClick={state === 'closed' ? open : undefined}
                disabled={state === 'loading'}
                aria-busy={state === 'loading'}
                aria-haspopup="dialog"
            >
                <Icon
                    name={state === 'loading' ? 'spinner' : 'calendar-plus'}
                    className={state === 'loading' ? 'animate-spin' : ''}
                />
                <span>{__('Add to calendar', 'iarf-network')}</span>
            </button>
            {state === 'open' && course && (
                <Suspense fallback={null}>
                    <CourseCalendarDialog
                        course={course}
                        initialSessionId={entry.slots[0]?.leafId}
                        onClose={() => setState('closed')}
                    />
                </Suspense>
            )}
        </>
    );
}

export default function CatalogueCalendar({
    courses,
    contentLanguage,
    contentLanguages,
    isApprovedMember,
    filtered,
    onClearFilters,
}: CatalogueCalendarProps) {
    const phone = useSyncExternalStore(subscribePhone, readPhone, () => false);
    const { data: preferences } = useQuery({
        queryKey: ['personal-calendar-preferences'],
        queryFn: () => getPersonalCalendarPreferences(),
        enabled: isApprovedMember,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        retry: false,
    });
    const [pickedZone, setPickedZone] = useState<string | null>(null);
    const preferredZone =
        preferences?.timezone && isValidTimezone(preferences.timezone) ? preferences.timezone : '';
    const timeZone = pickedZone || preferredZone || getUserTimezone();

    const [nowMs] = useState(() => Date.now());
    const currentMonth = monthOf(zonedDay(nowMs, timeZone));
    const lastMonth = addMonths(currentMonth, 12);
    const today = zonedDay(nowMs, timeZone);
    const [chosenMonth, setChosenMonth] = useState<string | null>(null);
    const month =
        chosenMonth && chosenMonth >= currentMonth && chosenMonth <= lastMonth
            ? chosenMonth
            : currentMonth;
    const [chosenView, setChosenView] = useState<CalendarView | null>(null);
    const view: CalendarView = phone ? 'list' : (chosenView ?? 'month');
    const [announcement, setAnnouncement] = useState('');
    const pendingFocusRef = useRef<string | null>(null);

    const entries = useMemo(
        () => calendarSessionDays(courses, timeZone, nowMs),
        [courses, timeZone, nowMs],
    );
    const monthEntries = entries.filter((entry) => monthOf(entry.day) === month);
    const byDay = entriesByDay(monthEntries);
    const firstDay = firstDayOfWeek();
    const weeks = monthWeeks(month, firstDay);
    const weekdays = weekdayHeadings(firstDay);
    const nextMonth = nextMonthWithEntries(entries, month, lastMonth);
    const title = monthLabel(month);

    const goToMonth = (target: string) => {
        setChosenMonth(target);
        const count = entries.filter((entry) => monthOf(entry.day) === target).length;
        setAnnouncement(
            count
                ? sprintf(
                      /* translators: 1: a month and year, 2: the number of sessions in it. */
                      _n('%1$s: %2$d session', '%1$s: %2$d sessions', count, 'iarf-network'),
                      monthLabel(target),
                      count,
                  )
                : sprintf(
                      /* translators: %s: a month and year. */
                      __('No sessions in %s.', 'iarf-network'),
                      monthLabel(target),
                  ),
        );
    };

    const showDay = (day: string) => {
        pendingFocusRef.current = day;
        setChosenView('list');
        if (view === 'list') {
            document.getElementById(`catalogue-calendar-day-${day}`)?.focus();
            pendingFocusRef.current = null;
        }
    };
    useEffect(() => {
        if (view !== 'list' || !pendingFocusRef.current) return;
        document.getElementById(`catalogue-calendar-day-${pendingFocusRef.current}`)?.focus();
        pendingFocusRef.current = null;
    }, [view]);

    const courseZoneNote = (entry: CalendarSessionDay) => {
        const courseZone = String(entry.course.timezone || '');
        return courseZone && courseZone !== timeZone
            ? sprintf(
                  /* translators: 1: the time zone times are shown in, 2: the course's own time zone. */
                  __('%1$s · course: %2$s', 'iarf-network'),
                  zoneLabel(timeZone),
                  zoneLabel(courseZone),
              )
            : zoneLabel(timeZone);
    };

    const languageLabel = (entry: CalendarSessionDay) => {
        const code = courseContentLanguage(entry.course);
        if (!code) return '';
        const known = contentLanguages.find(
            (language) =>
                (
                    language.code ||
                    language.language_code ||
                    language.language ||
                    ''
                ).toLowerCase() === code.toLowerCase(),
        );
        return known?.native_name || known?.english_name || languageName(code);
    };

    const empty = (
        <div className="catalogue-calendar-empty">
            <p>
                {sprintf(
                    /* translators: %s: a month and year. */
                    __('No sessions in %s.', 'iarf-network'),
                    title,
                )}
            </p>
            {nextMonth ? (
                <button type="button" onClick={() => goToMonth(nextMonth)}>
                    {sprintf(
                        /* translators: %s: a month and year that has sessions. */
                        __('Go to %s', 'iarf-network'),
                        monthLabel(nextMonth),
                    )}
                    <Icon name="arrow-right" />
                </button>
            ) : (
                <p className="catalogue-calendar-muted">
                    {__('No sessions are scheduled in the next 12 months.', 'iarf-network')}
                </p>
            )}
            {filtered && (
                <button type="button" onClick={onClearFilters}>
                    {__('Clear filters', 'iarf-network')}
                </button>
            )}
        </div>
    );

    const monthGrid = (
        <table className="catalogue-calendar-grid">
            <caption className="sr-only">
                {sprintf(
                    /* translators: %s: a month and year. */
                    __('Sessions in %s', 'iarf-network'),
                    title,
                )}
            </caption>
            <thead>
                <tr>
                    {weekdays.map((weekday) => (
                        <th key={weekday.long} scope="col" abbr={weekday.long}>
                            {weekday.short}
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody>
                {weeks.map((week) => (
                    <tr key={week.map((cell) => cell.key).join()}>
                        {week.map(({ key, day }) => {
                            if (!day) {
                                return <td key={key} className="catalogue-calendar-blank" />;
                            }
                            const dayEntries = byDay.get(day) ?? [];
                            const hidden = dayEntries.length - DAY_CELL_LIMIT;
                            return (
                                <td
                                    key={day}
                                    className={`catalogue-calendar-day${day === today ? ' is-today' : ''}${day < today ? ' is-past' : ''}`}
                                    aria-current={day === today ? 'date' : undefined}
                                >
                                    <time dateTime={day} className="catalogue-calendar-date">
                                        {Number(day.slice(8))}
                                    </time>
                                    {dayEntries.length > 0 && (
                                        <ul className="catalogue-calendar-entries">
                                            {dayEntries.slice(0, DAY_CELL_LIMIT).map((entry) => (
                                                <li key={entry.key}>
                                                    <CourseRouteLink
                                                        course={entry.course}
                                                        to={slotPath(entry, entry.slots[0])}
                                                        className={`catalogue-calendar-entry is-${entry.course.type}`}
                                                    >
                                                        <span className="sr-only">
                                                            {entryName(entry, timeZone)}
                                                        </span>
                                                        <span
                                                            className="catalogue-calendar-entry-time"
                                                            aria-hidden="true"
                                                        >
                                                            {startTime(entry.slots[0], timeZone)}
                                                            {entry.slots.length > 1 && (
                                                                <span className="catalogue-calendar-more-times">
                                                                    +{entry.slots.length - 1}
                                                                </span>
                                                            )}
                                                        </span>
                                                        <span
                                                            className="catalogue-calendar-entry-title"
                                                            aria-hidden="true"
                                                            lang={courseTextLanguage(
                                                                entry.course,
                                                                interfaceLocale,
                                                            )}
                                                        >
                                                            {entry.course.title}
                                                        </span>
                                                    </CourseRouteLink>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                    {hidden > 0 && (
                                        <button
                                            type="button"
                                            className="catalogue-calendar-overflow"
                                            onClick={() => showDay(day)}
                                        >
                                            {sprintf(
                                                /* translators: %d: the number of further sessions on this day. */
                                                _n(
                                                    '%d more session',
                                                    '%d more sessions',
                                                    hidden,
                                                    'iarf-network',
                                                ),
                                                hidden,
                                            )}
                                        </button>
                                    )}
                                </td>
                            );
                        })}
                    </tr>
                ))}
            </tbody>
        </table>
    );

    const strip = (
        <nav
            className="catalogue-calendar-strip"
            aria-label={__('Days with sessions', 'iarf-network')}
        >
            <div className="catalogue-calendar-strip-weekdays" aria-hidden="true">
                {weekdays.map((weekday) => (
                    <span key={weekday.long}>{weekday.narrow}</span>
                ))}
            </div>
            <div className="catalogue-calendar-strip-days">
                {weeks.flat().map(({ key, day }) =>
                    !day ? (
                        <span key={key} aria-hidden="true" />
                    ) : byDay.has(day) ? (
                        <a
                            key={day}
                            href={`#catalogue-calendar-day-${day}`}
                            className={`has-sessions${day === today ? ' is-today' : ''}`}
                            aria-label={sprintf(
                                /* translators: %s: a date. */
                                __('Show sessions on %s', 'iarf-network'),
                                dayLabel(day),
                            )}
                            onClick={(event) => {
                                event.preventDefault();
                                showDay(day);
                            }}
                        >
                            {Number(day.slice(8))}
                        </a>
                    ) : (
                        <span
                            key={day}
                            aria-hidden="true"
                            className={day === today ? 'is-today' : undefined}
                        >
                            {Number(day.slice(8))}
                        </span>
                    ),
                )}
            </div>
        </nav>
    );

    const list = (
        <ol className="catalogue-calendar-list">
            {[...byDay.entries()].map(([day, dayEntries]) => (
                <li key={day} className="catalogue-calendar-list-day">
                    {/* The heading component zeroes its own spacing, so the rule sits on a wrapper. */}
                    <div className="catalogue-calendar-list-date">
                        <Heading
                            as="h3"
                            size="body"
                            weight="bold"
                            id={`catalogue-calendar-day-${day}`}
                            tabIndex={-1}
                        >
                            <time dateTime={day}>{dayLabel(day)}</time>
                        </Heading>
                    </div>
                    <ul>
                        {dayEntries.map((entry) => {
                            const textLanguage = courseTextLanguage(entry.course, interfaceLocale);
                            const language = languageLabel(entry);
                            return (
                                <li key={entry.key}>
                                    <article className="catalogue-calendar-card">
                                        <div className="catalogue-calendar-card-when">
                                            <ul>
                                                {entry.slots.map((slot) => (
                                                    <li key={slot.leafId}>
                                                        <time
                                                            dateTime={new Date(
                                                                slot.startMs,
                                                            ).toISOString()}
                                                        >
                                                            {timeRange(slot, timeZone)}
                                                        </time>
                                                        {entry.slots.length > 1 &&
                                                            slot.title !== entry.sessionTitle && (
                                                                <span
                                                                    className="catalogue-calendar-slot-title"
                                                                    lang={textLanguage}
                                                                >
                                                                    {slot.title}
                                                                </span>
                                                            )}
                                                    </li>
                                                ))}
                                            </ul>
                                            <p className="catalogue-calendar-zone">
                                                {courseZoneNote(entry)}
                                            </p>
                                        </div>
                                        <div className="catalogue-calendar-card-body">
                                            <p
                                                className="catalogue-calendar-card-course"
                                                lang={textLanguage}
                                            >
                                                {entry.course.title}
                                            </p>
                                            <Heading
                                                as="h4"
                                                size="card"
                                                weight="bold"
                                                className="catalogue-calendar-card-title"
                                            >
                                                <CourseRouteLink
                                                    course={entry.course}
                                                    to={slotPath(entry, entry.slots[0])}
                                                >
                                                    <span className="sr-only">
                                                        {entryName(entry, timeZone)}
                                                    </span>
                                                    <span aria-hidden="true" lang={textLanguage}>
                                                        {entry.sessionTitle}
                                                    </span>
                                                </CourseRouteLink>
                                            </Heading>
                                            <p className="catalogue-calendar-card-meta">
                                                <span>{courseTypeLabel(entry.course.type)}</span>
                                                {language && <span>{language}</span>}
                                            </p>
                                        </div>
                                        <div className="catalogue-calendar-card-actions">
                                            <SlotCalendarButton
                                                entry={entry}
                                                contentLanguage={contentLanguage}
                                            />
                                        </div>
                                    </article>
                                </li>
                            );
                        })}
                    </ul>
                </li>
            ))}
        </ol>
    );

    return (
        <section className="catalogue-calendar" aria-labelledby="catalogue-calendar-heading">
            <div className="catalogue-calendar-toolbar">
                <div className="catalogue-calendar-nav">
                    <button
                        type="button"
                        className="catalogue-calendar-step"
                        onClick={() => goToMonth(addMonths(month, -1))}
                        disabled={month <= currentMonth}
                        aria-label={__('Previous month', 'iarf-network')}
                        title={__('Previous month', 'iarf-network')}
                    >
                        <Icon name="chevron-left" />
                    </button>
                    <Heading
                        as="h2"
                        size="section"
                        weight="light"
                        id="catalogue-calendar-heading"
                        className="catalogue-calendar-title"
                    >
                        {title}
                    </Heading>
                    <button
                        type="button"
                        className="catalogue-calendar-step"
                        onClick={() => goToMonth(addMonths(month, 1))}
                        disabled={month >= lastMonth}
                        aria-label={__('Next month', 'iarf-network')}
                        title={__('Next month', 'iarf-network')}
                    >
                        <Icon name="chevron-right" />
                    </button>
                    {month !== currentMonth && (
                        <button
                            type="button"
                            className="catalogue-calendar-today"
                            onClick={() => goToMonth(currentMonth)}
                        >
                            {__('This month', 'iarf-network')}
                        </button>
                    )}
                </div>
                <div className="catalogue-calendar-controls">
                    {!phone && (
                        <div
                            role="group"
                            aria-label={__('Calendar layout', 'iarf-network')}
                            className="catalogue-calendar-views"
                        >
                            <button
                                type="button"
                                aria-pressed={view === 'month'}
                                onClick={() => setChosenView('month')}
                            >
                                <Icon name="calendar-days" />
                                {_x('Month', 'calendar view button', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                aria-pressed={view === 'list'}
                                onClick={() => setChosenView('list')}
                            >
                                <Icon name="list" />
                                {_x('List', 'calendar view button', 'iarf-network')}
                            </button>
                        </div>
                    )}
                    <div className="catalogue-calendar-timezone">
                        <Icon name="clock" />
                        <TimezoneCombobox
                            value={timeZone}
                            onChange={setPickedZone}
                            label={
                                <>
                                    <span aria-hidden="true">{__('Times in', 'iarf-network')}</span>
                                    <span className="sr-only">
                                        {__('Times converted to your timezone:', 'iarf-network')}
                                    </span>
                                </>
                            }
                            className="catalogue-calendar-timezone-picker"
                            labelClassName="catalogue-calendar-timezone-label"
                            inputClassName="catalogue-calendar-timezone-input"
                        />
                    </div>
                </div>
            </div>
            <p role="status" className="sr-only">
                {announcement}
            </p>
            {phone && monthEntries.length > 0 && strip}
            {monthEntries.length === 0 ? empty : view === 'month' ? monthGrid : list}
        </section>
    );
}
