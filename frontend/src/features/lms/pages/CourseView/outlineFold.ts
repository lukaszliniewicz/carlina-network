/** A unit as the fold sees it: its time is over (`held`), or it or one of its slots is to come. */
export interface FoldUnit {
    held: boolean;
    ahead: boolean;
}

/**
 * How many units at the top of the outline fold behind one "earlier sessions" line: the
 * sessions already held at the start of the course, all but the last of
 * them, so the next ones are near the top of a long list. Only while a session is still ahead
 * (with nothing ahead the whole list shows), and only when at least two would fold: one line
 * for one session saves nothing. An undated unit ends the run, so a self-paced course folds
 * nothing.
 */
export function earlierFoldCount(units: readonly FoldUnit[]): number {
    if (!units.some((unit) => unit.ahead)) return 0;
    let held = 0;
    while (held < units.length && units[held].held) held += 1;
    const folded = held - 1;
    return folded >= 2 ? folded : 0;
}

/** Units at the start of the list that are over, and those now on or still to come. */
export interface OutlineGroups {
    past: number;
    upcoming: number;
}

/**
 * Where the outline divides into Past and Upcoming. Only when every
 * unit has a time and those held all come before those ahead: a lesson without a date, or a
 * course out of date order, has no honest place under either heading.
 */
export function outlineGroups(units: readonly FoldUnit[]): OutlineGroups | null {
    if (units.length < 2 || units.some((unit) => !unit.held && !unit.ahead)) return null;
    const firstAhead = units.findIndex((unit) => unit.ahead);
    const past = firstAhead === -1 ? units.length : firstAhead;
    if (units.slice(past).some((unit) => !unit.ahead)) return null;
    return { past, upcoming: units.length - past };
}

/** Rows a heading opens with before "Show n more". */
export const GROUP_ROWS = 8;
