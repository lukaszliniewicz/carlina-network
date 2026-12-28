/**
 * The plan step's syllabus token and the resource-write pair that moves it.
 *
 * A resource write returns the syllabus token from just before and just
 * after its own change, both taken inside the write's transaction. The plan
 * may advance its held token to the after token only when the before token
 * is the one it holds: anything else landed in between (another author's
 * writable change the write's own revision fence let through), so the held
 * token stays stale and the next plan save is refused with the conflict
 * panel instead of silently adopting that change.
 *
 * Also here: when a plan save is in flight (its sections half included, so a
 * second click cannot send a stale structure token), and the course cache
 * entry after a structure save, which must carry the token that save left
 * behind or hydration would rewind the held token to the pre-save one.
 */

import type { Course } from '@/types';
import type { CourseStructureSaveResponse } from '@/api/lms/structure';

export interface SyllabusRevisionPair {
    before?: string | null;
    after?: string | null;
}

const TOKEN_PATTERN = /^[a-f0-9]{64}$/;

export const isSyllabusToken = (value: unknown): value is string =>
    typeof value === 'string' && TOKEN_PATTERN.test(value);

/** The before/after pair of a write result, when it carries a valid pair. */
export function syllabusPairFrom(result: unknown): SyllabusRevisionPair | undefined {
    if (!result || typeof result !== 'object') return undefined;
    const fields = result as {
        syllabus_revision_before?: unknown;
        syllabus_revision_after?: unknown;
    };
    const { syllabus_revision_before: before, syllabus_revision_after: after } = fields;
    return isSyllabusToken(before) && isSyllabusToken(after) ? { before, after } : undefined;
}

/**
 * The held token after a resource write: advance to the after token only
 * when the write started from the token the plan holds. Otherwise (no pair,
 * or a before token that is not ours) keep the held token unchanged.
 */
export function advanceSyllabusToken(held: string, pair: SyllabusRevisionPair | undefined): string {
    if (!held || !pair || !isSyllabusToken(pair.before) || !isSyllabusToken(pair.after)) {
        return held;
    }
    return pair.before === held ? pair.after : held;
}

/**
 * Whether any half of "Save plan" is still running: the syllabus save, or
 * the structure save that follows it (fire-and-forget from the plan save's
 * success handler). While either runs, another Save plan would send the
 * tokens as they stood before that save finished and be refused, so the
 * plan controls stay disabled for the whole chain.
 */
export function planSaveInFlight(activity: {
    syllabusPending: boolean;
    sectionsSaving: boolean;
}): boolean {
    return activity.syllabusPending || activity.sectionsSaving;
}

/**
 * The course cache entry after a structure save: the fresh read the save was
 * built on, with everything the save changed laid over it — the new content
 * revision, the structure it returned, and above all its structure token.
 * Without the token, the next hydration would copy the pre-save token back
 * into the held ref and the following save would be refused as stale.
 */
export function courseAfterStructureSave(
    fresh: Course,
    result: CourseStructureSaveResponse,
): Course {
    return {
        ...fresh,
        content_revision: result.content_revision,
        sync_state: 'dirty',
        structure: { pages: [], ...fresh.structure, ...result.structure },
        ...(result.structure_revision ? { structure_revision: result.structure_revision } : {}),
    };
}

/** Whether a refusal is the sections changing elsewhere (its own panel). */
export function isStructureRevisionConflict(code: string | null | undefined): boolean {
    return code === 'structure_revision_conflict';
}

/** Whether a save refusal is the plan changing elsewhere, shown as a panel. */
export function isSyllabusSaveConflict(code: string | null | undefined): boolean {
    return (
        code === 'syllabus_revision_conflict' ||
        code === 'course_revision_conflict' ||
        code === 'structure_revision_conflict'
    );
}
