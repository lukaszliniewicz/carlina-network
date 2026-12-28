import client, { UPLOAD_REQUEST_TIMEOUT_MS } from './client';
import { normalizeUtcDateString } from '@/shared/utils/calendarDates.ts';

export interface CalendarCategory {
    id: number;
    category_name: string;
    slug?: string;
}

export type CalendarEventLocationType = 'online' | 'physical' | 'hybrid';

export interface CalendarEvent {
    id: number;
    title: string;
    description: string;
    start_date: string;
    end_date: string;
    all_day?: boolean | number;
    categories?: CalendarCategory[];
    category_id?: number | string;
    event_timezone?: string;
    event_type?: 'parent' | 'session' | string;
    /** `iarf_meeting` for an event a group meeting published, `iarf_lms` for a course's. */
    source_type?: string;
    parent_id?: number;
    recurrence_id?: number | string | null;
    highlighted?: boolean | number;
    image_id?: number;
    image_url?: string;
    location_type?: CalendarEventLocationType;
    location_detail?: string;
    online_link?: string;
    online_link_pending?: boolean | number;
    country?: string;
    requires_registration?: boolean | number;
    registration_link?: string;
    registration_deadline?: string;
    /** The organiser asks people whether they are coming. */
    ask_attendance?: boolean | number;
    organiser_type?: string;
    organiser_detail?: string;
    created_by?: number;
    /** The group's reminder rule. It counts only when a group admin set it. */
    group_reminder_choice?: string | null;
    group_reminder_by_admin?: boolean | number | string;
    /** Effective language of the title and description (BCP 47). */
    content_language?: string;
    sessions?: CalendarEvent[];
}

export interface CalendarEventWriteInput {
    title: string;
    description: string;
    image_id?: number;
    image_url?: string;
    start_date: string;
    end_date: string;
    event_timezone: string;
    sessions?: Array<{
        id?: number;
        title: string;
        start_date: string;
        end_date: string;
    }>;
    location_type: CalendarEventLocationType;
    location_detail?: string;
    online_link?: string;
    online_link_pending: 0 | 1;
    country?: string;
    requires_registration: 0 | 1;
    registration_link?: string;
    registration_deadline?: string;
    ask_attendance: 0 | 1;
    is_recurring: 0 | 1;
    has_sessions: 0 | 1;
    recurrence_type?: string;
    recurrence_end_type?: string;
    recurrence_end_date?: string;
    recurrence_occurrences?: number;
    organiser_type: string;
    organiser_detail: string;
    category_id: number | string;
    group_reminder_choice?: string;
    working_group_id: number;
    /** Omitted keeps the stored language; null or '' clears it. */
    content_language?: string | null;
}

/** Dates arrive in UTC without an offset, all-day events included (local midnight in UTC). */
const normalizeEventDates = (event: CalendarEvent): CalendarEvent => ({
    ...event,
    start_date: normalizeUtcDateString(event.start_date),
    end_date: normalizeUtcDateString(event.end_date),
    ...(event.registration_deadline
        ? { registration_deadline: normalizeUtcDateString(event.registration_deadline) }
        : {}),
    ...(event.sessions ? { sessions: event.sessions.map(normalizeEventDates) } : {}),
});

/**
 * The most one collection request returns. The request sends the same 100, and a full page
 * means there may be more.
 */
export const GROUP_EVENTS_PAGE_SIZE = 100;

export interface GroupEventsQuery {
    /** true: events still running or to come, soonest first; false: those that have ended, newest first. */
    upcoming?: boolean;
    page?: number;
    /** A day range (YYYY-MM-DD, UTC): the events that run into any of its days, whenever they began. */
    fromDay?: string;
    toDay?: string;
}

export const getGroupEvents = (
    groupId: number,
    query: GroupEventsQuery = {},
): Promise<CalendarEvent[]> =>
    client
        .get<CalendarEvent[]>(`iarf-cal/v1/events`, {
            params: {
                working_group: groupId,
                per_page: 100,
                page: query.page,
                upcoming: query.upcoming,
                order: query.upcoming === undefined ? undefined : query.upcoming ? 'ASC' : 'DESC',
                end_date_after: query.fromDay,
                start_date_before: query.toDay,
            },
        })
        .then((res) => (Array.isArray(res.data) ? res.data.map(normalizeEventDates) : []));

export const getCalendarEvent = (id: number): Promise<CalendarEvent> =>
    client
        .get<CalendarEvent>(`iarf-cal/v1/events/${id}`)
        .then((res) => normalizeEventDates(res.data));

/**
 * The event an address opens. A session is opened as its parent lists it, because the parent's
 * copy of a session carries what sessions inherit (place, join link, picture).
 */
export const getCalendarEventForLink = async (id: number): Promise<CalendarEvent> => {
    const event = await getCalendarEvent(id);
    if (event.event_type !== 'session' || !event.parent_id) return event;
    const parent = await getCalendarEvent(event.parent_id);
    const session = parent.sessions?.find((candidate) => candidate.id === event.id);
    return session
        ? { ...session, event_type: 'session', recurrence_id: parent.recurrence_id }
        : event;
};

export interface EventPictureUpload {
    attachment_id: number;
    width: number;
    height: number;
    mime_type: string;
}

/**
 * Sends a picture chosen in an event form. The calendar keeps it in protected storage until an
 * event that uses it is public, so the picture never lands in the public uploads folder.
 * The caller converts HEIC first; the route takes JPEG, PNG, GIF and WebP only.
 */
export const uploadEventPicture = (file: File): Promise<EventPictureUpload> => {
    const formData = new FormData();
    formData.append('picture', file);
    return client
        .post<EventPictureUpload>('iarf-cal/v1/event-picture', formData, {
            timeout: UPLOAD_REQUEST_TIMEOUT_MS,
        })
        .then((res) => res.data);
};

export const createEvent = (data: CalendarEventWriteInput): Promise<CalendarEvent> =>
    client.post<CalendarEvent>('iarf-cal/v1/events?_minimal=true', data).then((res) => res.data);

export const updateEvent = (id: number, data: CalendarEventWriteInput): Promise<CalendarEvent> =>
    client
        .put<CalendarEvent>(`iarf-cal/v1/events/${id}?_minimal=true`, data)
        .then((res) => res.data);

export const deleteEvent = (
    id: number,
    params?: { delete_series?: boolean; force?: boolean; reason?: string },
): Promise<unknown> => {
    // The server reads force with (bool), so the string 'false' would count as true and delete for good.
    // '0' is the value it reads as false, which moves the event to Trash.
    const qs = new URLSearchParams({ force: params?.force === false ? '0' : 'true' });
    if (params?.delete_series) qs.set('delete_series', 'true');
    if (params?.reason) qs.set('reason', params.reason);
    return client
        .delete<unknown>(`iarf-cal/v1/events/${id}?${qs.toString()}`)
        .then((res) => res.data);
};

export const getCalCategories = (): Promise<CalendarCategory[]> =>
    client.get<CalendarCategory[]>('iarf-cal/v1/categories').then((res) => res.data);

export interface CalendarOrganiserType {
    id: number;
    slug: string;
    name: string;
    type_order?: number;
}

export const getCalOrganiserTypes = (): Promise<CalendarOrganiserType[]> =>
    client.get<CalendarOrganiserType[]>('iarf-cal/v1/organiser-types').then((res) => res.data);
