/**
 * The plan step's syllabus fences (P8d follow-ups): a resource write returns
 * the syllabus token from just before and just after its own change, and the
 * plan advances its held token only when the before token is its own.
 * Pure rules from `plan/syllabusToken.ts`; no browser.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    advanceSyllabusToken,
    courseAfterStructureSave,
    isStructureRevisionConflict,
    isSyllabusSaveConflict,
    isSyllabusToken,
    planSaveInFlight,
    syllabusPairFrom,
} from '../src/features/lms/pages/CourseWizard/plan/syllabusToken.ts';
import type { Course } from '../src/types/index.ts';
import type { CourseStructureSaveResponse } from '../src/api/lms/structure.ts';

const held = 'a'.repeat(64);
const after = 'b'.repeat(64);
const theirs = 'c'.repeat(64);

test('a write that started from the held token advances it', () => {
    assert.equal(advanceSyllabusToken(held, { before: held, after }), after);
});

test('a write that started from someone else\u2019s token leaves the held token stale', () => {
    assert.equal(advanceSyllabusToken(held, { before: theirs, after }), held);
    assert.equal(advanceSyllabusToken(held, { before: after, after: theirs }), held);
});

test('a write without a pair, or with a malformed one, never advances', () => {
    assert.equal(advanceSyllabusToken(held, undefined), held);
    assert.equal(advanceSyllabusToken(held, {}), held);
    assert.equal(advanceSyllabusToken(held, { before: held }), held);
    assert.equal(advanceSyllabusToken(held, { after }), held);
    assert.equal(advanceSyllabusToken(held, { before: held, after: 'short' }), held);
    assert.equal(advanceSyllabusToken('', { before: '', after }), '');
});

test('a repeated write response does not advance twice', () => {
    const once = advanceSyllabusToken(held, { before: held, after });
    assert.equal(advanceSyllabusToken(once, { before: held, after }), after);
});

test('pairs are read only from a valid before/after result', () => {
    assert.deepEqual(
        syllabusPairFrom({ syllabus_revision_before: held, syllabus_revision_after: after }),
        {
            before: held,
            after,
        },
    );
    assert.equal(syllabusPairFrom({ syllabus_revision_before: held }), undefined);
    assert.equal(syllabusPairFrom({ content_revision: 9 }), undefined);
    assert.equal(syllabusPairFrom(null), undefined);
    assert.equal(syllabusPairFrom('nope'), undefined);
    assert.equal(isSyllabusToken(held), true);
    assert.equal(isSyllabusToken('A'.repeat(64)), false);
    assert.equal(isSyllabusToken(42), false);
});

test('conflict codes that open the panel', () => {
    assert.equal(isSyllabusSaveConflict('syllabus_revision_conflict'), true);
    assert.equal(isSyllabusSaveConflict('course_revision_conflict'), true);
    assert.equal(isSyllabusSaveConflict('structure_revision_conflict'), true);
    assert.equal(isSyllabusSaveConflict('forbidden'), false);
    assert.equal(isSyllabusSaveConflict(undefined), false);
    assert.equal(isSyllabusSaveConflict(null), false);
});

test('a plan save is in flight while either half runs', () => {
    assert.equal(planSaveInFlight({ syllabusPending: true, sectionsSaving: false }), true);
    assert.equal(planSaveInFlight({ syllabusPending: false, sectionsSaving: true }), true);
    assert.equal(planSaveInFlight({ syllabusPending: true, sectionsSaving: true }), true);
    assert.equal(planSaveInFlight({ syllabusPending: false, sectionsSaving: false }), false);
});

test('the course after a structure save carries the token that save left behind', () => {
    const fresh = {
        id: 5,
        content_revision: 40,
        structure_revision: held,
        structure: {
            pages: [
                {
                    id: 901,
                    syllabus_id: 501,
                    title: 'Text',
                    sort_order: 0,
                    reading_minutes: 1,
                    word_count: 10,
                },
            ],
            sections: [{ id: 11, title: 'Before', description: '', unit_ids: [501], split: false }],
        },
    } as unknown as Course;
    const result = {
        content_revision: 42,
        checks: [],
        dry_run: false,
        structure_revision: after,
        structure: {
            sections: [{ id: 11, title: 'After', description: '', unit_ids: [501], split: false }],
            no_meeting: [],
            empty_sections: [],
            available_at: [],
        },
    } as unknown as CourseStructureSaveResponse;
    const merged = courseAfterStructureSave(fresh, result);
    assert.equal(merged.content_revision, 42);
    assert.equal(merged.structure_revision, after);
    assert.equal(merged.structure?.sections?.[0]?.title, 'After');
    assert.equal(merged.structure?.pages?.[0]?.id, 901);
    // A save that reports no token leaves the read's token in place.
    const tokenless = courseAfterStructureSave(fresh, { ...result, structure_revision: undefined });
    assert.equal(tokenless.structure_revision, held);
});

test('the structure conflict is its own code', () => {
    assert.equal(isStructureRevisionConflict('structure_revision_conflict'), true);
    assert.equal(isStructureRevisionConflict('syllabus_revision_conflict'), false);
    assert.equal(isStructureRevisionConflict('course_revision_conflict'), false);
    assert.equal(isStructureRevisionConflict(undefined), false);
});
