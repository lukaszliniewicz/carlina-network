import type { CalendarOptions } from '@fullcalendar/react';
import { displayLocale, firstDayOfWeek, pageTextDirection } from '../i18n/locale.ts';
import { __, _n, _nx, _x, sprintf } from '../i18n/wordpress.ts';

type Unit = 'day' | 'week' | 'month' | 'year';
type ByUnit = Record<Unit, string>;

const byUnit = (texts: ByUnit, unit: string, fallback: Unit): string =>
    texts[unit as Unit] ?? texts[fallback];

/**
 * FullCalendar's locale, button text and accessible hints in the interface language.
 *
 * FullCalendar formats dates with Intl for any locale code, but its own words come from locale
 * bundles we do not ship, so they are supplied here. Hints are whole strings per unit rather than
 * FullCalendar's "Previous $0" templates, because the adjective agrees with the noun.
 */
export function fullCalendarLocaleOptions(): Partial<CalendarOptions> {
    const today: ByUnit = {
        day: __('Today', 'iarf-network'),
        week: __('This week', 'iarf-network'),
        month: __('This month', 'iarf-network'),
        year: __('This year', 'iarf-network'),
    };
    const previous: ByUnit = {
        day: __('Previous day', 'iarf-network'),
        week: __('Previous week', 'iarf-network'),
        month: __('Previous month', 'iarf-network'),
        year: __('Previous year', 'iarf-network'),
    };
    const next: ByUnit = {
        day: __('Next day', 'iarf-network'),
        week: __('Next week', 'iarf-network'),
        month: __('Next month', 'iarf-network'),
        year: __('Next year', 'iarf-network'),
    };
    const views: Record<string, string> = {
        dayGridMonth: __('Month view', 'iarf-network'),
        timeGridWeek: __('Week view', 'iarf-network'),
        timeGridDay: __('Day view', 'iarf-network'),
        listMonth: __('List view', 'iarf-network'),
    };

    return {
        locale: displayLocale(),
        direction: pageTextDirection(),
        firstDay: firstDayOfWeek(),
        todayText: today.day,
        prevText: _x('Previous', 'calendar navigation button', 'iarf-network'),
        nextText: _x('Next', 'calendar navigation button', 'iarf-network'),
        dayText: _x('Day', 'calendar view button', 'iarf-network'),
        weekTextLong: _x('Week', 'calendar view button', 'iarf-network'),
        monthText: _x('Month', 'calendar view button', 'iarf-network'),
        listText: _x('List', 'calendar view button', 'iarf-network'),
        allDayText: __('All day', 'iarf-network'),
        noEventsText: __('No events to display', 'iarf-network'),
        closeHint: __('Close', 'iarf-network'),
        eventsHint: __('Events', 'iarf-network'),
        viewChangeHint: __('Change view', 'iarf-network'),
        moreLinkText: (count: number) =>
            sprintf(
                /* translators: %d: the number of further events hidden in a calendar day. */
                _nx('+%d more', '+%d more', count, 'hidden calendar events', 'iarf-network'),
                count,
            ),
        moreLinkHint: (count: number) =>
            sprintf(
                /* translators: %d: the number of further events hidden in a calendar day. */
                _n('Show %d more event', 'Show %d more events', count, 'iarf-network'),
                count,
            ),
        todayHint: (_unitText: string, unit: string) => byUnit(today, unit, 'day'),
        prevHint: (_unitText: string, unit: string) => byUnit(previous, unit, 'month'),
        nextHint: (_unitText: string, unit: string) => byUnit(next, unit, 'month'),
        viewHint: (buttonText: string, viewName: string) => views[viewName] ?? buttonText,
        navLinkHint: (dateText: string) =>
            sprintf(
                /* translators: %s: a date in the calendar. */
                __('Go to %s', 'iarf-network'),
                dateText,
            ),
    };
}
