import type {
    PersonalCalendarAllDayEventInput,
    PersonalCalendarCreateEventInput,
    PersonalCalendarEventPatch,
    PersonalCalendarItem,
    PersonalCalendarPersonalEvent,
} from '@/api/calendar';
import { addCalendarDays } from '@/shared/utils/calendarDates';
export { addCalendarDays } from '@/shared/utils/calendarDates';
import { formatForInput, inputToUTC, isValidTimezone } from '@/shared/utils/timezone';
import { __ } from '@/shared/i18n/wordpress';

export type PersonalEventFormValues = {
    title: string;
    description: string;
    location: string;
    timezone: string;
    allDay: boolean;
    start: string;
    end: string;
};

const dateOnlyPattern = /^\d{4}-\d{2}-\d{2}$/;

export const createPersonalCalendarIdempotencyKey = (): string =>
    globalThis.crypto?.randomUUID?.() ||
    (globalThis.crypto?.getRandomValues
        ? Array.from(globalThis.crypto.getRandomValues(new Uint8Array(24)), (byte) =>
              byte.toString(16).padStart(2, '0'),
          ).join('')
        : `${Date.now()}-${Math.random().toString(16).slice(2)}`);

export const initialPersonalEventFormValues = (
    event: PersonalCalendarItem | PersonalCalendarPersonalEvent | null | undefined,
    timezone: string,
): PersonalEventFormValues => {
    if (event) {
        const allDay = 'all_day' in event ? event.all_day : event.allDay;
        if (allDay) {
            return {
                title: event.title,
                description: event.description || '',
                location: event.location || '',
                timezone: event.timezone || timezone,
                allDay: true,
                start: (event.start || '').slice(0, 10),
                // The API stores an exclusive all-day end; the form presents the final included day.
                end: event.end
                    ? addCalendarDays(event.end.slice(0, 10), -1)
                    : (event.start || '').slice(0, 10),
            };
        }

        return {
            title: event.title,
            description: event.description || '',
            location: event.location || '',
            timezone: event.timezone || timezone,
            allDay: false,
            start: formatForInput(event.start, event.timezone || timezone),
            end: formatForInput(event.end, event.timezone || timezone),
        };
    }

    const now = new Date();
    const start = formatForInput(now.toISOString(), timezone);
    const end = formatForInput(new Date(now.getTime() + 60 * 60 * 1000).toISOString(), timezone);
    return {
        title: '',
        description: '',
        location: '',
        timezone,
        allDay: false,
        start,
        end,
    };
};

const assertCommonFields = (values: PersonalEventFormValues) => {
    const title = values.title.trim();
    if (!title) throw new Error(__('Add a title for this private event.', 'iarf-network'));
    if (!isValidTimezone(values.timezone))
        throw new Error(__('Choose a valid IANA timezone.', 'iarf-network'));
    return {
        title,
        description: values.description.trim(),
        location: values.location.trim(),
        timezone: values.timezone,
    };
};

/** Convert humane form values into the actor-scoped REST contract. */
export const buildPersonalCalendarPayload = (
    values: PersonalEventFormValues,
    idempotencyKey: string,
): PersonalCalendarCreateEventInput => {
    const common = assertCommonFields(values);
    if (values.allDay) {
        if (!dateOnlyPattern.test(values.start) || !dateOnlyPattern.test(values.end)) {
            throw new Error(__('Choose a start and end date.', 'iarf-network'));
        }
        if (values.end < values.start)
            throw new Error(__('The end date must be on or after the start date.', 'iarf-network'));
        const payload: PersonalCalendarAllDayEventInput = {
            ...common,
            all_day: true,
            start: values.start,
            // Users choose the last included day; the API receives an exclusive boundary.
            end: addCalendarDays(values.end, 1),
            idempotency_key: idempotencyKey,
        };
        return payload;
    }

    if (!values.start || !values.end)
        throw new Error(__('Choose a start and end time.', 'iarf-network'));
    const start = inputToUTC(values.start, values.timezone);
    const end = inputToUTC(values.end, values.timezone);
    if (!start || !end)
        throw new Error(__('The start and end must be valid times.', 'iarf-network'));
    if (new Date(end).getTime() <= new Date(start).getTime()) {
        throw new Error(__('The end must be after the start.', 'iarf-network'));
    }
    return {
        ...common,
        all_day: false,
        start,
        end,
        idempotency_key: idempotencyKey,
    };
};

export const buildPersonalCalendarPatch = (
    values: PersonalEventFormValues,
    expectedRevision: number,
): PersonalCalendarEventPatch => {
    const payload = buildPersonalCalendarPayload(values, 'edit');
    const { idempotency_key: _idempotencyKey, ...changedFields } = payload;
    return { ...changedFields, expected_revision: expectedRevision };
};
