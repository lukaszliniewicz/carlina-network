import type { GatheringKind } from './attendance';
import client from './client';

export type PersonalCalendarSource =
    'calendar_event' | 'group_event' | 'meeting' | 'course' | 'personal' | 'task';

export type PersonalCalendarSourceRef = {
    type: PersonalCalendarSource | 'personal_meeting';
    id: number | string;
    label: string;
    url: string;
};

export type PersonalCalendarFilter =
    'group_event' | 'meeting' | 'course' | 'personal' | 'task' | 'saved';
export type PersonalCalendarViewMode = 'calendar' | 'list';
export type PersonalCalendarGridView = 'dayGridMonth' | 'timeGridWeek' | 'listMonth';
export type PersonalCalendarNotificationChannel = 'email' | 'push' | 'in_app';

export type PersonalCalendarSavedView = {
    id: string;
    name: string;
    mode: PersonalCalendarViewMode;
    calendar_view: PersonalCalendarGridView;
    sources: PersonalCalendarFilter[];
    conflicts_only: boolean;
};

export type PersonalCalendarPreferences = {
    schema_version: number;
    revision: number;
    timezone: string;
    conflict_warnings: boolean;
    reminder_defaults: {
        lead_minutes: number;
        channels: PersonalCalendarNotificationChannel[];
    };
    default_view_id: string;
    views: PersonalCalendarSavedView[];
    updated_at: string;
};

export type PersonalCalendarReminder = {
    id: number;
    item_id: string;
    lead_minutes: number;
    notify_at: string;
    start_at: string;
    timezone: string;
    channels: PersonalCalendarNotificationChannel[];
    status: string;
    revision: number;
};

export type PersonalCalendarTimedCoverage = {
    origin: 'personal_calendar' | 'events' | 'course';
    id: number;
    item_id?: string;
    lead_minutes: number;
    channels: PersonalCalendarNotificationChannel[];
    status: string;
    notify_at: string;
    type?: string;
};

export type PersonalCalendarItem = {
    id: string;
    event_id: number;
    meeting_id?: number;
    group_id: number;
    course_id: number;
    syllabus_id?: number;
    course_reminder_sent?: boolean;
    title: string;
    description: string;
    start: string | null;
    end: string | null;
    allDay: boolean;
    timezone: string;
    url: string;
    action_url: string;
    location: string;
    category: string;
    saved: boolean;
    ics_uid: string;
    google_calendar_url: string;
    sources: PersonalCalendarSource[];
    source_refs: PersonalCalendarSourceRef[];
    personal_event_id?: number;
    owner_actions?: {
        can_edit: boolean;
        can_delete: boolean;
        revision: number;
    } | null;
    reminder_supported?: boolean;
    /** Where a deadline comes from: a registered task provider, such as `coursework`. */
    task_provider?: string;
    /** Whose replies the item's window may ask for. */
    attendance?: { kind: GatheringKind; id: number } | null;
    conflict_ids: string[];
    conflict_count: number;
    notification_coverage: {
        timed: PersonalCalendarTimedCoverage[];
        effective: Array<{
            lead_minutes: number;
            channel: PersonalCalendarNotificationChannel;
            origins: Array<'personal_calendar' | 'events' | 'course'>;
        }>;
        announcement: {
            kind: string;
            label: string;
            channels: PersonalCalendarNotificationChannel[];
            separate_from_timed_reminders: true;
        } | null;
        deduplication: 'canonical_source_start_lead_channel';
    };
};

export type PersonalCalendarResponse = {
    items: PersonalCalendarItem[];
    meta: {
        from: string;
        to: string;
        timezone: string;
        preferences: PersonalCalendarPreferences;
        counts: {
            total: number;
            group_event: number;
            meeting: number;
            course: number;
            personal?: number;
            task?: number;
            saved: number;
        };
        task_deadlines?: {
            available: boolean;
            providers: string[];
            labels: Record<string, string>;
            source: 'registered_provider';
            reason: string;
        };
        capabilities?: {
            task_deadlines: {
                available: boolean;
                providers: string[];
                labels: Record<string, string>;
                source: 'registered_provider';
                reason: string;
            };
        };
        saved_event_ids: number[];
        deduplication: 'calendar_event_id_or_source_reference';
        conflicts: {
            items: number;
            pairs: number;
            all_day_excluded: true;
        };
        notification_deduplication: 'canonical_source_start_lead_channel';
    };
};

export type PersonalCalendarPersonalEvent = {
    id: number;
    title: string;
    description: string;
    location: string;
    timezone: string;
    all_day: boolean;
    start: string;
    end: string;
    revision: number;
    created_at?: string;
    updated_at?: string;
};

type PersonalCalendarEventFields = {
    title: string;
    description: string;
    location: string;
    timezone: string;
};

export type PersonalCalendarTimedEventInput = PersonalCalendarEventFields & {
    all_day: false;
    start: string;
    end: string;
    idempotency_key: string;
};

export type PersonalCalendarAllDayEventInput = PersonalCalendarEventFields & {
    all_day: true;
    /** Date-only values; end is exclusive. */
    start: string;
    end: string;
    idempotency_key: string;
};

export type PersonalCalendarCreateEventInput =
    PersonalCalendarTimedEventInput | PersonalCalendarAllDayEventInput;

export type PersonalCalendarEventPatch = Partial<
    Omit<PersonalCalendarCreateEventInput, 'idempotency_key'>
> & {
    expected_revision: number;
};

export type PersonalCalendarEventPreview = {
    valid: boolean;
    errors?: Record<string, string | string[]>;
    normalized?: Partial<PersonalCalendarPersonalEvent>;
};

export const getPersonalCalendar = (from: string, to: string) =>
    client
        .get<PersonalCalendarResponse>('iarf/v1/members/me/calendar', {
            params: { from, to },
        })
        .then((response) => response.data);

export const previewPersonalCalendarEvent = (payload: PersonalCalendarCreateEventInput) =>
    client
        .post<PersonalCalendarEventPreview>(
            'iarf/v1/members/me/calendar/personal-events/preview',
            payload,
        )
        .then((response) => response.data);

export const createPersonalCalendarEvent = (payload: PersonalCalendarCreateEventInput) =>
    client
        .post<PersonalCalendarPersonalEvent>('iarf/v1/members/me/calendar/personal-events', payload)
        .then((response) => response.data);

export const getPersonalCalendarEvent = (eventId: number) =>
    client
        .get<PersonalCalendarPersonalEvent>(
            `iarf/v1/members/me/calendar/personal-events/${eventId}`,
        )
        .then((response) => response.data);

export const updatePersonalCalendarEvent = (eventId: number, payload: PersonalCalendarEventPatch) =>
    client
        .patch<PersonalCalendarPersonalEvent>(
            `iarf/v1/members/me/calendar/personal-events/${eventId}`,
            payload,
        )
        .then((response) => response.data);

export const deletePersonalCalendarEvent = (eventId: number, expectedRevision: number) =>
    client
        .delete<{ deleted: boolean; id: number }>(
            `iarf/v1/members/me/calendar/personal-events/${eventId}`,
            { data: { expected_revision: expectedRevision } },
        )
        .then((response) => response.data);

export const savePersonalCalendarEvent = (eventId: number) =>
    client.post(`iarf/v1/members/me/calendar/saved/${eventId}`).then((response) => response.data);

export const unsavePersonalCalendarEvent = (eventId: number) =>
    client.delete(`iarf/v1/members/me/calendar/saved/${eventId}`).then((response) => response.data);

export const getPersonalCalendarPreferences = () =>
    client
        .get<PersonalCalendarPreferences>('iarf/v1/members/me/calendar/preferences')
        .then((response) => response.data);

export const updatePersonalCalendarPreferences = (
    preferences: Partial<
        Omit<PersonalCalendarPreferences, 'schema_version' | 'revision' | 'updated_at'>
    > & { expected_revision: number },
) =>
    client
        .post<PersonalCalendarPreferences>('iarf/v1/members/me/calendar/preferences', preferences)
        .then((response) => response.data);

export const getPersonalCalendarReminders = () =>
    client
        .get<{ items: PersonalCalendarReminder[]; allowed_lead_minutes: number[] }>(
            'iarf/v1/members/me/calendar/reminders',
        )
        .then((response) => response.data);

export const upsertPersonalCalendarReminder = (payload: {
    item_id: string;
    lead_minutes: number;
    channels: PersonalCalendarNotificationChannel[];
    timezone: string;
}) =>
    client
        .post<PersonalCalendarReminder>('iarf/v1/members/me/calendar/reminders', payload)
        .then((response) => response.data);

export const deletePersonalCalendarReminder = (reminderId: number) =>
    client
        .delete<{ deleted: boolean; id: number }>(
            `iarf/v1/members/me/calendar/reminders/${reminderId}`,
        )
        .then((response) => response.data);

export type PersonalCalendarExport = {
    filename: string;
    mime_type: string;
    content: string;
    count: number;
};

export type PersonalCalendarFeed = {
    active: boolean;
    feed_url: string;
    webcal_url: string;
    created_at: string;
};

export const exportPersonalCalendar = (itemIds: string[], from: string, to: string) =>
    client
        .post<PersonalCalendarExport>('iarf/v1/members/me/calendar/export', {
            item_ids: itemIds,
            from,
            to,
        })
        .then((response) => response.data);

export const getPersonalCalendarFeed = () =>
    client
        .get<PersonalCalendarFeed>('iarf/v1/members/me/calendar/feed')
        .then((response) => response.data);

export const activatePersonalCalendarFeed = () =>
    client
        .post<PersonalCalendarFeed>('iarf/v1/members/me/calendar/feed')
        .then((response) => response.data);

export const revokePersonalCalendarFeed = () =>
    client
        .delete<PersonalCalendarFeed>('iarf/v1/members/me/calendar/feed')
        .then((response) => response.data);
