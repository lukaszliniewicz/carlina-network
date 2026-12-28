import type { CalendarEventLocationType, CalendarEventWriteInput } from '@/api';
import { eventLanguagePayload, type EventLanguageChoices } from './eventLanguage.ts';

export interface EventSessionFormValues {
    id?: number;
    title: string;
    start_date: string;
    end_date: string;
}

export interface EventFormValues {
    title: string;
    /** Media library ID of an uploaded or library picture; 0 when the event has none. */
    image_id: number;
    image_url: string;
    description: string;
    start_date: string;
    end_date: string;
    event_timezone: string;
    has_sessions: boolean;
    sessions: EventSessionFormValues[];
    location_type: CalendarEventLocationType;
    location_detail: string;
    online_link: string;
    online_link_pending: boolean;
    country: string;
    requires_registration: boolean;
    registration_link: string;
    registration_deadline: string;
    ask_attendance: boolean;
    is_recurring: boolean;
    recurrence_type: string;
    recurrence_end_type: 'on_date' | 'after_occurrences';
    recurrence_end_date: string;
    recurrence_occurrences: number;
    organiser_type: string;
    organiser_detail: string;
    category_id: number | string;
    group_reminder_choice: string;
    content_language: string;
}

/**
 * The body a calendar event is created or updated with. The form's group is the working group,
 * and the language fields follow the event's own language choice (see eventLanguagePayload).
 */
export function eventWritePayload(
    data: EventFormValues,
    workingGroupId: number,
    languageChoices: EventLanguageChoices | null,
    isEdit: boolean,
    languageChanged: boolean,
): CalendarEventWriteInput {
    const recurrenceFields: Partial<CalendarEventWriteInput> = data.is_recurring
        ? {
              recurrence_type: data.recurrence_type,
              recurrence_end_type: data.recurrence_end_type,
              ...(data.recurrence_end_type === 'on_date'
                  ? { recurrence_end_date: data.recurrence_end_date }
                  : { recurrence_occurrences: data.recurrence_occurrences }),
          }
        : {};
    const payload: CalendarEventWriteInput = {
        title: data.title,
        image_id: data.image_id,
        image_url: data.image_url,
        description: data.description,
        start_date: data.start_date,
        end_date: data.end_date,
        event_timezone: data.event_timezone,
        sessions: data.has_sessions ? data.sessions : [],
        location_type: data.location_type,
        location_detail: data.location_detail,
        online_link: data.online_link,
        online_link_pending: data.online_link_pending ? 1 : 0,
        country: data.country,
        requires_registration: data.requires_registration ? 1 : 0,
        registration_link: data.registration_link,
        registration_deadline: data.registration_deadline,
        // Only a single event has replies.
        ask_attendance: data.ask_attendance && !data.is_recurring && !data.has_sessions ? 1 : 0,
        is_recurring: data.is_recurring ? 1 : 0,
        has_sessions: data.has_sessions ? 1 : 0,
        organiser_type: data.organiser_type,
        organiser_detail: data.organiser_detail,
        category_id: data.category_id,
        group_reminder_choice: data.group_reminder_choice,
        working_group_id: workingGroupId,
        ...recurrenceFields,
        ...eventLanguagePayload(languageChoices, isEdit, languageChanged, data.content_language),
    };

    return payload;
}
