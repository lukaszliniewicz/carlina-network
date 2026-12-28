import { useQuery } from '@tanstack/react-query';
import { getOccurrenceActivities, getSyllabusActivities, type CourseWork } from '@/api';
import { getApiErrorStatus } from '@/shared/utils/errors';

/** Where a unit's activities come from: its session, or a time slot of it. */
export interface SessionActivitySource {
    courseId: number;
    sessionId: number;
    occurrence: boolean;
}

/** A unit's activities, for its section and its line in the contents (one request for both). */
export function useSessionActivities(source: SessionActivitySource | null) {
    const { courseId = 0, sessionId = 0, occurrence = false } = source ?? {};
    return useQuery({
        queryKey: [
            'lms-session-activities',
            courseId,
            occurrence ? 'occurrence' : 'syllabus',
            sessionId,
        ],
        queryFn: async (): Promise<CourseWork | null> => {
            try {
                return await (occurrence
                    ? getOccurrenceActivities(courseId, sessionId)
                    : getSyllabusActivities(courseId, sessionId));
            } catch (error) {
                // The server's way of saying that this course has no activities for this person.
                if ([401, 403, 404].includes(getApiErrorStatus(error) ?? 0)) return null;
                throw error;
            }
        },
        enabled: courseId > 0 && sessionId > 0,
        staleTime: 30_000,
        // One automatic retry; after that the section offers Try again.
        retry: 1,
    });
}

/** How many activities a unit has. */
export function sessionActivityCount(data: CourseWork | null | undefined): number {
    if (!data?.has_course_work) return 0;
    return Object.values(data.groups).reduce((sum, group) => sum + group.length, 0);
}
