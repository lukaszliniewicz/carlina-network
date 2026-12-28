import type { Course, CourseSyllabusItem } from '@/types';
import { displayLocale } from '@/shared/i18n/locale';
import { progressTarget } from '../../utils/unitProgression';

export type ProcessedCourseSession = CourseSyllabusItem & {
    originalIndex: number;
    isUpcoming: boolean;
    isRepeated: boolean;
};

export const safeDate = (dStr: string): Date => {
    const iso = dStr.includes('T') ? dStr : dStr.replace(' ', 'T');
    return new Date(iso.endsWith('Z') ? iso : iso + 'Z');
};

/** A session's time in the timezone the reader chose. */
export const formatInTimezone = (
    dateStr: string | null | undefined,
    displayTz: string,
    format: 'full' | 'short' = 'full',
): string | null => {
    if (!dateStr) return null;
    const d = safeDate(dateStr);
    try {
        if (format === 'short') {
            return d.toLocaleString(displayLocale(), {
                month: 'short',
                day: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
                timeZone: displayTz,
            });
        }
        return d.toLocaleString(displayLocale(), {
            weekday: 'short',
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
            timeZoneName: 'short',
            timeZone: displayTz,
        });
    } catch {
        return d.toLocaleString(displayLocale()); // Fallback
    }
};

/** The course's sessions with their place in it and whether each is still ahead. */
export const processSyllabus = (course: Course | undefined): ProcessedCourseSession[] => {
    if (!course?.syllabus) return [];
    return course.syllabus.map((s, idx) => {
        const isRepeated = Boolean(s.occurrences?.length);
        let isUpcoming = false;
        const now = new Date();

        if (isRepeated) {
            isUpcoming = (s.occurrences ?? []).some((o) => {
                if (!o.start_date) return false;
                const start = safeDate(o.start_date);
                const duration = o.duration_minutes || 60;
                const end = new Date(start.getTime() + duration * 60000);
                return end > now;
            });
        } else {
            if (s.start_date) {
                const start = safeDate(s.start_date);
                const duration = s.duration_minutes || 60;
                const end = new Date(start.getTime() + duration * 60000);
                isUpcoming = end > now;
            }
        }
        return { ...s, originalIndex: idx, isUpcoming, isRepeated };
    });
};

export const isSessionPast = (session: CourseSyllabusItem): boolean => {
    if (session.occurrences?.length) return session.occurrences.every(isSessionPast);
    if (!session.start_date) return false;
    const start = safeDate(session.start_date);
    const duration = session.duration_minutes || 60;
    const end = new Date(start.getTime() + duration * 60000);
    return end < new Date();
};

/** After this many days a planned recording that is not there is no longer simply on its way. */
export const RECORDING_EXPECTED_DAYS = 21;

/** Whole days since a session (its last time slot) began; 0 when it has no date or is ahead. */
export const daysSinceSession = (session: CourseSyllabusItem, now = Date.now()): number => {
    const starts = [session, ...(session.occurrences ?? [])]
        .map((row) => (row.start_date ? safeDate(row.start_date).getTime() : Number.NaN))
        .filter(Number.isFinite);
    return starts.length ? Math.max(0, Math.floor((now - Math.max(...starts)) / 86_400_000)) : 0;
};

export const isSessionUpcoming = (session: CourseSyllabusItem): boolean => {
    if (session.occurrences?.length) return session.occurrences.every(isSessionUpcoming);
    if (!session.start_date) return false;
    return safeDate(session.start_date) > new Date();
};

/**
 * The session a course opens when the address names none. A self-paced course opens the
 * learner's next lesson; any other course opens the first session that has not ended, which
 * includes one under way, and then the first.
 */
export const openingSession = (course: Course): CourseSyllabusItem | undefined => {
    if (course.type === 'self-paced') return progressTarget(course);
    return processSyllabus(course).find((session) => session.isUpcoming) ?? course.syllabus?.[0];
};
