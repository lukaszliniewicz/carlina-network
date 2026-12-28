import type {
    RosterContainerType,
    RosterItem,
    RosterItemStatus,
    RosterParticipants,
    RosterPeriodType,
} from '@/api';
import type { Group } from '@/types';
import {
    dayInEventZone,
    formatEventDate,
    formatForInput,
    getUserTimezone,
} from '@/shared/utils/timezone';

export const COURSE_COLORS = [
    {
        bg: 'bg-blue-50',
        border: 'border-l-blue-400',
        chip: 'text-blue-600',
        badge: 'bg-blue-100 text-blue-700 border-blue-200',
    },
    {
        bg: 'bg-violet-50',
        border: 'border-l-violet-400',
        chip: 'text-violet-600',
        badge: 'bg-violet-100 text-violet-700 border-violet-200',
    },
    {
        bg: 'bg-emerald-50',
        border: 'border-l-emerald-400',
        chip: 'text-emerald-600',
        badge: 'bg-emerald-100 text-emerald-700 border-emerald-200',
    },
    {
        bg: 'bg-amber-50',
        border: 'border-l-amber-400',
        chip: 'text-amber-600',
        badge: 'bg-amber-100 text-amber-700 border-amber-200',
    },
    {
        bg: 'bg-rose-50',
        border: 'border-l-rose-400',
        chip: 'text-rose-600',
        badge: 'bg-rose-100 text-rose-700 border-rose-200',
    },
    {
        bg: 'bg-cyan-50',
        border: 'border-l-cyan-400',
        chip: 'text-cyan-600',
        badge: 'bg-cyan-100 text-cyan-700 border-cyan-200',
    },
    {
        bg: 'bg-orange-50',
        border: 'border-l-orange-400',
        chip: 'text-orange-600',
        badge: 'bg-orange-100 text-orange-700 border-orange-200',
    },
    {
        bg: 'bg-pink-50',
        border: 'border-l-pink-400',
        chip: 'text-pink-600',
        badge: 'bg-pink-100 text-pink-700 border-pink-200',
    },
];

export type CourseColor = (typeof COURSE_COLORS)[number];

export interface ContainerSettingsFormValues {
    name: string;
    description: string;
    container_type: RosterContainerType;
    period_type: RosterPeriodType;
    item_name_singular: string;
    item_name_plural: string;
    name_field_label: string;
    role_fields: string[];
    guest_role_map: string;
    enable_sharing: boolean;
    regenerate_token: boolean;
    one_per_weekend: boolean;
    enable_courses: boolean;
    guest_start_date: string;
    guest_end_date: string;
    contact_email: string;
    reminder_hours_before: number;
    notify_on_submission: boolean;
}

export interface EditableRole {
    id: string;
    value: string;
}

export interface RosterSessionDraft {
    id?: number;
    _client_key?: string;
    name: string;
    date: string;
}

export interface RosterCourseItemDraft {
    id?: number;
    name: string;
    date: string;
    sessions: RosterSessionDraft[];
}

export interface RosterItemFormValues {
    name: string;
    date: string;
    end_date: string;
    timezone: string;
    zoom_link: string;
    notes: string;
    status: RosterItemStatus;
    manager_id: number | string;
    participants: RosterParticipants;
    has_sessions: boolean;
    is_course: boolean;
    is_recurring: boolean;
    recurrence_type: string;
    recurrence_occurrences: number | string;
    sessions: RosterSessionDraft[];
    course_items: RosterCourseItemDraft[];
}

export interface GroupRosterOutletContext {
    group: Group;
}

export function getCourseColor(
    courseId: number | null,
    courseColorMap: Map<number, number>,
): CourseColor | null {
    if (!courseId) return null;
    const idx = courseColorMap.get(courseId);
    return idx !== undefined ? COURSE_COLORS[idx % COURSE_COLORS.length] : null;
}

/**
 * The value a datetime-local field starts with. The API's local time is already in the item's own
 * zone, so it is taken as it is; the UTC moment is converted only when no local time came with it.
 */
export function toDateTimeLocal(
    local?: string | null,
    utc?: string | null,
    timezone?: string,
): string {
    if (local) return local.replace(' ', 'T').slice(0, 16);
    return formatForInput(utc, timezone);
}

/**
 * Whether an id names the signed-in member. WordPress hands the user id to the page as text, while
 * the API sends ids as numbers, so both sides are read as numbers.
 */
export function isSignedInMember(id: number | string | null | undefined): boolean {
    const me = Number(window.IARF_Settings?.user_id);
    return id !== null && id !== undefined && id !== '' && me > 0 && Number(id) === me;
}

/** The day an item falls on in the reader's zone: the zone its times are read in. */
export function dateKeyForItem(item: RosterItem): string {
    return dayInEventZone(item?.date, getUserTimezone());
}

export interface RosterMoment {
    text: string;
    zone: string;
}

/**
 * When an item happens, in the reader's zone and, where that differs, in the item's own zone (as My
 * Calendar shows it). `part` picks the time alone or the whole date and time.
 */
export function rosterMoment(
    date: string | null | undefined,
    itemZone: string | null | undefined,
    viewerZone: string,
    part: 'time' | 'full',
): { viewer: RosterMoment; own: RosterMoment | null } | null {
    const viewer = formatEventDate(date, viewerZone);
    if (!viewer) return null;
    const own = itemZone && itemZone !== viewerZone ? formatEventDate(date, itemZone) : null;
    return {
        viewer: { text: viewer[part], zone: viewer.label },
        own: own ? { text: own[part], zone: own.label } : null,
    };
}

export let nextEditableRoleId = 0;
export let nextRosterSessionId = 0;
export const createEditableRole = (value: string): EditableRole => ({
    id: `editable-role-${(nextEditableRoleId += 1)}`,
    value,
});
export const createRosterSession = (): RosterSessionDraft => ({
    _client_key: `roster-session-${(nextRosterSessionId += 1)}`,
    name: '',
    date: '',
});

/** Each course gets a colour from the order in which its first item appears. */
export function courseColorMapFor(items: RosterItem[] | undefined): Map<number, number> {
    const map = new Map<number, number>();
    let next = 0;
    (items ?? []).forEach((item) => {
        const courseId = Number(item.course_id);
        if (item.course_id && !map.has(courseId)) map.set(courseId, next++);
    });
    return map;
}
