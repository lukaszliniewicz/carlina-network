import type { QueryClient } from '@tanstack/react-query';
import type { Activity } from '@/types';

/** One activity as the lists hold it: an id, the component it belongs to and its content. */
export function isActivity(value: unknown): value is Activity {
    return (
        typeof value === 'object' &&
        value !== null &&
        typeof (value as Activity).id === 'number' &&
        typeof (value as Activity).component === 'string' &&
        'content' in value
    );
}

/** An answer of the server is made of plain objects and lists. A file, a date or a whole response object is not looked into. */
function isPlainObject(value: unknown): value is object {
    if (typeof value !== 'object' || value === null) return false;
    const prototype: unknown = Object.getPrototypeOf(value);
    return prototype === Object.prototype || prototype === null;
}

/** Calls `visit` for every activity in a cached value, which is a list, a page of a list or one activity. */
export function walkActivities(value: unknown, visit: (activity: Activity) => void): void {
    if (Array.isArray(value)) {
        value.forEach((entry) => walkActivities(entry, visit));
        return;
    }
    if (!isPlainObject(value)) return;
    if (isActivity(value)) visit(value);
    Object.values(value).forEach((entry) => walkActivities(entry, visit));
}

/**
 * Passes every activity in a cached value, and the replies nested in it, through `change`. Parts that do
 * not change keep their identity, so only the queries that hold the activity render again.
 */
export function mapActivities(value: unknown, change: (activity: Activity) => Activity): unknown {
    if (Array.isArray(value)) {
        const next = value.map((entry) => mapActivities(entry, change));
        return next.some((entry, index) => entry !== value[index]) ? next : value;
    }
    if (!isPlainObject(value)) return value;
    const start: object = isActivity(value) ? change(value) : value;
    let changed = start !== value;
    const next: Record<string, unknown> = {};
    for (const [key, entry] of Object.entries(start)) {
        const mapped = mapActivities(entry, change);
        if (mapped !== entry) changed = true;
        next[key] = mapped;
    }
    return changed ? next : start;
}

/** Writes `change` into every cached copy of an activity. Owned by the query client, which keeps no other copy. */
export function patchActivities(
    queryClient: QueryClient,
    change: (activity: Activity) => Activity,
): void {
    queryClient.setQueriesData<unknown>({}, (data: unknown) => mapActivities(data, change));
}

/** The first cached copy of an activity, whether a post or a reply, or undefined when no cached list holds it. */
export function findActivity(queryClient: QueryClient, id: number): Activity | undefined {
    let found: Activity | undefined;
    queryClient.getQueriesData<unknown>({}).forEach(([, data]) => {
        walkActivities(data, (activity) => {
            if (!found && activity.id === id) found = activity;
        });
    });
    return found;
}

/** Whether a cached value holds an activity, as a post or as a reply inside one. */
export function holdsActivity(value: unknown, id: number): boolean {
    let held = false;
    walkActivities(value, (activity) => {
        if (activity.id === id) held = true;
    });
    return held;
}
