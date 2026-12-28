/** One published session of the course, with whether the learner has completed it. */
export type PlanItem = {
    syllabus_id: number;
    title: string;
    completed: boolean;
    completed_at: string | null;
};

type RecordItem = {
    syllabus_id: number;
    parent_id?: number;
    title: string;
    status: string;
    completed_at?: string | null;
};

/** The record as the server sends it: `plan_items` when it lists the sessions, else the rows of progress. */
export type PlanRecord = {
    plan_items?: Array<Partial<PlanItem> & Pick<PlanItem, 'syllabus_id' | 'title'>>;
    items: RecordItem[];
};

const DONE = new Set(['completed', 'waived']);

const earliest = (dates: Array<string | null | undefined>): string | null =>
    dates.filter((date): date is string => Boolean(date)).sort()[0] ?? null;

/**
 * The published sessions, in course order. A session offered at several times counts once, as
 * completed when the learner completed it or any of its time slots (the server counts the same).
 */
export function planItemsOf(record: PlanRecord): PlanItem[] {
    if (record.plan_items) {
        return record.plan_items.map((item) => ({
            syllabus_id: Number(item.syllabus_id),
            title: item.title,
            completed: Boolean(item.completed),
            completed_at: item.completed_at ?? null,
        }));
    }
    return record.items
        .filter((item) => !item.parent_id)
        .map((session) => {
            const rows = [
                session,
                ...record.items.filter((item) => item.parent_id === session.syllabus_id),
            ];
            const done = rows.filter((row) => DONE.has(row.status));
            return {
                syllabus_id: session.syllabus_id,
                title: session.title,
                completed: done.length > 0,
                completed_at: earliest(done.map((row) => row.completed_at)),
            };
        });
}
