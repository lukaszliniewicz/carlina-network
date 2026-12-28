import { useState } from 'react';
import {
    manualTypes,
    type GradeDraft,
    type GradingAttempt,
    type RubricDraft,
} from './gradingTypes';

const valuesOf = (attempt: GradingAttempt) => ({
    grades: Object.fromEntries(
        attempt.responses.map((response) => [
            response.item_uuid,
            {
                item_uuid: response.item_uuid,
                manual_points: response.graded ? Number(response.manual_points || 0) : null,
                feedback: String(response.grader_feedback || ''),
            },
        ]),
    ) as Record<string, GradeDraft>,
    rubricScores: Object.fromEntries(
        (attempt.rubric_scores || []).map((score) => [
            score.criterion_uuid,
            { ...score, feedback: String(score.feedback || '') },
        ]),
    ) as Record<string, RubricDraft>,
    passDecision:
        attempt.attempt_snapshot.assessment.evaluation_mode === 'pass_fail' &&
        attempt.attempt_snapshot.assessment.items.some((item) =>
            manualTypes.includes(item.item_type),
        ) &&
        typeof attempt.passed === 'boolean'
            ? attempt.passed
            : null,
});
type Values = ReturnType<typeof valuesOf>;
const fingerprint = (values: Values) =>
    JSON.stringify([
        Object.keys(values.grades)
            .sort()
            .map((key) => [key, values.grades[key].manual_points, values.grades[key].feedback]),
        Object.keys(values.rubricScores)
            .sort()
            .map((key) => {
                const score = values.rubricScores[key];
                return [key, score.item_uuid, score.level_uuid, score.points, score.feedback];
            }),
        values.passDecision,
    ]);
const fromAttempt = (attempt: GradingAttempt) => ({
    source: attempt,
    baseline: valuesOf(attempt),
    values: valuesOf(attempt),
});

/** The attempt's immutable delivery and expected revision travel with its draft. */
export function useGradingDraft(attempt: GradingAttempt) {
    const [draft, setDraft] = useState(() => fromAttempt(attempt));
    const dirty = fingerprint(draft.values) !== fingerprint(draft.baseline);
    const changed =
        draft.source.attempt_revision !== attempt.attempt_revision ||
        draft.source.status !== attempt.status ||
        fingerprint(draft.baseline) !== fingerprint(valuesOf(attempt));
    if (draft.source.id !== attempt.id || (!dirty && changed)) setDraft(fromAttempt(attempt));
    return {
        attempt: draft.source,
        values: draft.values,
        baseline: draft.baseline,
        dirty,
        stale: dirty && changed,
        expectedRevision: draft.source.attempt_revision,
        setGrades: (updater: (current: Record<string, GradeDraft>) => Record<string, GradeDraft>) =>
            setDraft((current) => ({
                ...current,
                values: { ...current.values, grades: updater(current.values.grades) },
            })),
        setRubricScores: (
            updater: (current: Record<string, RubricDraft>) => Record<string, RubricDraft>,
        ) =>
            setDraft((current) => ({
                ...current,
                values: { ...current.values, rubricScores: updater(current.values.rubricScores) },
            })),
        setPassDecision: (passDecision: boolean | null) =>
            setDraft((current) => ({ ...current, values: { ...current.values, passDecision } })),
        reloadLatest: () => setDraft(fromAttempt(attempt)),
        acknowledge: (saved: GradingAttempt, preserveDecision = false) =>
            setDraft((current) => {
                const next = fromAttempt(saved);
                return preserveDecision
                    ? {
                          ...next,
                          values: { ...next.values, passDecision: current.values.passDecision },
                      }
                    : next;
            }),
    };
}
