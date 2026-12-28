import type { CourseSyllabusItem } from '@/types';

/**
 * Share of sessions the learner has marked complete, as a whole percent. A
 * session offered at several times counts once, when the learner marked it or
 * any of its time slots; the participant rollup on the server counts the same.
 */
export function courseSessionProgressPercent(
    sessions: CourseSyllabusItem[],
    progress: readonly (number | string)[],
): number {
    const marked = new Set(progress.map(Number));
    const done = sessions.filter((session) =>
        [session, ...(session.occurrences ?? [])].some((row) => marked.has(Number(row.id))),
    ).length;
    return sessions.length ? Math.round((done / sessions.length) * 100) : 0;
}

/** A session is done when it or any of its time slots is ticked (lessons plan 6.2). */
export function courseSessionDone(
    session: CourseSyllabusItem,
    marked: ReadonlySet<number>,
): boolean {
    return [session, ...(session.occurrences ?? [])].some((row) => marked.has(Number(row.id)));
}
