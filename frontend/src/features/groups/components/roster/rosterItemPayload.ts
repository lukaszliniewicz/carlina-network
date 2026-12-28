import type {
    RosterContainer,
    RosterItemInput,
    RosterParticipants,
    RosterCourseItemInput,
    RosterSessionInput,
} from '@/api';
import type { RosterCourseItemDraft, RosterItemFormValues } from './rosterModels';

const times = ({ date, sessions }: RosterCourseItemDraft) =>
    JSON.stringify([date, sessions.map(({ id, name, date: start }) => [id, name, start])]);

/** Serialize the captured form; presentation subscriptions never choose command shape. */
export function buildRosterItemPayload(
    container: RosterContainer,
    data: RosterItemFormValues,
    isEdit: boolean,
    /** A stored course as the form opened with it. */
    opened?: { timezone: string; lessons: RosterCourseItemDraft[] },
): RosterItemInput {
    const isDutyRoster =
        container.container_type === 'duty_roster' || container.container_type === 'roster';
    // Clean participants
    const cleanParticipants: RosterParticipants = {};
    if (data.participants) {
        Object.entries(data.participants).forEach(([role, participant]) => {
            const p = participant;
            if (p && (p.name?.trim() || p.id)) {
                cleanParticipants[role] = {
                    name: p.name || '',
                    email: p.email || '',
                    id: Number(p.id) || 0,
                };
            }
        });
    }

    const managerId = Number(data.manager_id);
    const base: RosterItemInput = {
        name: isDutyRoster ? 'Duty Block' : data.name,
        roster_id: container.id,
        timezone: data.timezone,
        zoom_link: data.zoom_link || '',
        notes: data.notes || '',
        status: data.status || 'Planned',
        participants: cleanParticipants,
        ...(managerId > 0 ? { manager_id: managerId } : {}),
    };

    if (data.is_course) {
        // With another time zone chosen, the times on screen are meant in that one, so all are sent.
        const sameZone = opened?.timezone === data.timezone;
        const items: RosterCourseItemInput[] = (data.course_items || []).map((ci) => {
            const before = opened?.lessons.find(({ id }) => id !== undefined && id === ci.id);
            const lesson = {
                ...(ci.id === undefined ? {} : { id: ci.id }),
                ...(before?.name === ci.name ? {} : { name: ci.name }),
            };
            // A lesson whose times nobody touched sends none: it may have a time zone of its own.
            if (before && sameZone && times(before) === times(ci)) return lesson;
            const occurrences = (ci.sessions || []).filter((session) => session.date);
            if (occurrences.length > 0) {
                // Course item with multi-timezone occurrences
                return {
                    ...lesson,
                    sessions: occurrences.map((session): RosterSessionInput => {
                        const stored = before?.sessions.find(
                            ({ id }) => id !== undefined && id === session.id,
                        );
                        return {
                            id: session.id,
                            ...(stored?.name === session.name
                                ? {}
                                : { name: session.name || ci.name }),
                            ...(sameZone && stored?.date === session.date
                                ? {}
                                : { date: session.date }),
                        };
                    }),
                };
            }
            // An empty list removes the times the lesson had: it has one of its own now.
            return {
                ...lesson,
                date: ci.date,
                ...(before?.sessions.length ? { sessions: [] } : {}),
            };
        });
        const known = opened?.lessons.flatMap(({ id, sessions }) => [
            id,
            ...sessions.map((session) => session.id),
        ]);
        return {
            ...base,
            is_course: true,
            items,
            ...(known ? { known_ids: known.filter((id) => id !== undefined) } : {}),
        };
    }

    if (data.has_sessions) {
        const payload = {
            ...base,
            has_sessions: true,
            sessions: (data.sessions || []).map((session): RosterSessionInput => ({
                id: session.id,
                name: session.name,
                date: session.date,
            })),
        };
        return payload;
    }

    if (data.is_recurring && !isEdit) {
        return {
            ...base,
            date: data.date,
            is_recurring: true,
            recurrence_type: data.recurrence_type,
            recurrence_occurrences: Number(data.recurrence_occurrences) || 10,
        };
    }

    const payload = { ...base, date: data.date, end_date: data.end_date || undefined };
    return payload;
}
