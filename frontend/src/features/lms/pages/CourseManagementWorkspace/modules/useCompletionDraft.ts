import { useState } from 'react';

export type ConditionType =
    | 'syllabus_item_completed'
    | 'media_coverage'
    | 'attendance_minutes'
    | 'assessment_placement_passed'
    | 'assignment_placement_graded'
    | 'overall_points'
    | 'manager_approval';

export interface CompletionCondition {
    _key?: string;
    type: ConditionType;
    syllabus_id?: number;
    placement_id?: number;
    logical_media_key?: string;
    minimum_percent?: number;
    minimum_minutes?: number;
}

export interface CompletionGroup {
    version: 1;
    operator: 'all' | 'any';
    rules: CompletionCondition[];
}

export interface SavedCompletionRules {
    id: number;
    revision_number: number;
    state: string;
    rules: CompletionGroup;
    content_revision?: number;
}
export interface CompletionResponse {
    rule_set?: SavedCompletionRules | null;
    starter: CompletionGroup;
    validation: Array<{ path: string; code: string; message: string }>;
}

const comparable = (group: CompletionGroup) =>
    JSON.stringify({
        version: group.version,
        operator: group.operator,
        rules: group.rules.map((condition) =>
            Object.entries(condition)
                .filter(([key]) => key !== '_key')
                .sort(([left], [right]) => left.localeCompare(right)),
        ),
    });
const sourceOf = (response: CompletionResponse) => response.rule_set?.rules || response.starter;
interface CompletionDraft {
    courseId: number;
    courseRevision: number;
    ruleRevision: number;
    baseline: string;
    values: CompletionGroup;
}
const draftFrom = (
    courseId: number,
    response: CompletionResponse,
    courseRevision: number,
): CompletionDraft => {
    const source = sourceOf(response);
    return {
        courseId,
        courseRevision,
        ruleRevision: response.rule_set?.revision_number || 0,
        baseline: comparable(source),
        values: {
            ...source,
            rules: source.rules.map((condition) => ({
                ...condition,
                _key:
                    condition._key ||
                    (typeof crypto?.randomUUID === 'function'
                        ? crypto.randomUUID()
                        : `${condition.type}-${Math.random()}`),
            })),
        },
    };
};

/** Rules and the revisions they were edited from share one editor lifetime. */
export function useCompletionDraft(
    courseId: number,
    response: CompletionResponse,
    courseRevision: number,
) {
    const [draft, setDraft] = useState(() => draftFrom(courseId, response, courseRevision));
    const dirty = comparable(draft.values) !== draft.baseline;
    const changed =
        draft.ruleRevision !== (response.rule_set?.revision_number || 0) ||
        draft.courseRevision !== courseRevision ||
        draft.baseline !== comparable(sourceOf(response));
    // Refresh a clean owner before its children render. Dirty values keep their
    // original revision tokens until the user explicitly discards them.
    if (draft.courseId !== courseId || (!dirty && changed))
        setDraft(draftFrom(courseId, response, courseRevision));
    return {
        values: draft.values,
        dirty,
        stale: dirty && changed,
        expectedRuleRevision: draft.ruleRevision,
        expectedCourseRevision: draft.courseRevision,
        update: (updater: (current: CompletionGroup) => CompletionGroup) =>
            setDraft((current) => ({ ...current, values: updater(current.values) })),
        reloadLatest: () => setDraft(draftFrom(courseId, response, courseRevision)),
        acknowledge: (saved: SavedCompletionRules) =>
            setDraft(
                draftFrom(
                    courseId,
                    { ...response, rule_set: saved },
                    saved.content_revision || draft.courseRevision,
                ),
            ),
    };
}
