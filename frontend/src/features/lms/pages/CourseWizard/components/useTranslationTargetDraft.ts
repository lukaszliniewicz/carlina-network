import { useCallback, useMemo, useState } from 'react';
import type { CourseLanguageTargetInput } from '@/api';
import type { CourseLanguageAvailability } from '@/types';
import { normalizeLanguage } from './translationLanguages';

export type TargetLanguageEdit = Required<Omit<CourseLanguageTargetInput, 'language'>>;
type TargetEdits = Record<string, TargetLanguageEdit>;
type TargetDraft = {
    courseId: number;
    observed: string;
    baseline: TargetEdits;
    values: TargetEdits;
    newTarget: Required<CourseLanguageTargetInput>;
};

const emptyTarget: Required<CourseLanguageTargetInput> = {
    language: '',
    delivery_level: 'text',
    translator_user_id: 0,
    reviewer_user_id: 0,
};

const targetEdit = (
    entry: Partial<Omit<CourseLanguageTargetInput, 'language'>>,
): TargetLanguageEdit => ({
    delivery_level: entry.delivery_level || 'text',
    translator_user_id: Number(entry.translator_user_id || 0),
    reviewer_user_id: Number(entry.reviewer_user_id || 0),
});

// A refreshed/saved field replaces only a field still equal to its prior baseline.
const mergeCleanFields = (
    value: TargetLanguageEdit,
    baseline: TargetLanguageEdit,
    incoming: TargetLanguageEdit,
): TargetLanguageEdit => ({
    delivery_level:
        value.delivery_level === baseline.delivery_level
            ? incoming.delivery_level
            : value.delivery_level,
    translator_user_id:
        value.translator_user_id === baseline.translator_user_id
            ? incoming.translator_user_id
            : value.translator_user_id,
    reviewer_user_id:
        value.reviewer_user_id === baseline.reviewer_user_id
            ? incoming.reviewer_user_id
            : value.reviewer_user_id,
});

/** Manual language settings have a lifetime independent of text autosave and the dialog. */
export function useTranslationTargetDraft(courseId: number, targets: CourseLanguageAvailability[]) {
    const server = useMemo(
        () =>
            Object.fromEntries(
                targets.map((entry) => [normalizeLanguage(entry), targetEdit(entry)]),
            ),
        [targets],
    );
    const observed = useMemo(() => JSON.stringify(server), [server]);
    const [draft, setDraft] = useState<TargetDraft>(() => ({
        courseId,
        observed,
        baseline: server,
        values: server,
        newTarget: emptyTarget,
    }));

    // Adjust on document/content identity, before presenting new controls. Object
    // replacement alone never changes a draft; refresh clean fields independently.
    if (draft.courseId !== courseId) {
        setDraft({ courseId, observed, baseline: server, values: server, newTarget: emptyTarget });
    } else if (draft.observed !== observed) {
        const values: TargetEdits = {};
        for (const [language, incoming] of Object.entries(server)) {
            const value = draft.values[language];
            const baseline = draft.baseline[language];
            values[language] =
                !value || !baseline ? incoming : mergeCleanFields(value, baseline, incoming);
        }
        setDraft({ courseId, observed, baseline: server, values, newTarget: draft.newTarget });
    }

    const updateTargetEdit = (language: string, updates: Partial<TargetLanguageEdit>) => {
        setDraft((current) =>
            current.courseId === courseId && current.values[language]
                ? {
                      ...current,
                      values: {
                          ...current.values,
                          [language]: { ...current.values[language], ...updates },
                      },
                  }
                : current,
        );
    };
    const updateNewTarget = (updates: Partial<CourseLanguageTargetInput>) => {
        setDraft((current) =>
            current.courseId === courseId
                ? { ...current, newTarget: { ...current.newTarget, ...updates } }
                : current,
        );
    };
    const acknowledgeTargets = useCallback(
        (
            savedCourseId: number,
            saved: CourseLanguageTargetInput[],
            added?: CourseLanguageTargetInput,
        ) => {
            setDraft((current) => {
                if (current.courseId !== savedCourseId) return current;
                const values = { ...current.values };
                for (const entry of saved) {
                    const value = values[entry.language];
                    const baseline = current.baseline[entry.language];
                    if (value && baseline)
                        values[entry.language] = mergeCleanFields(
                            value,
                            baseline,
                            targetEdit(entry),
                        );
                }
                const matchesAdded =
                    added &&
                    current.newTarget.language === added.language &&
                    current.newTarget.delivery_level === added.delivery_level &&
                    current.newTarget.translator_user_id ===
                        Number(added.translator_user_id || 0) &&
                    current.newTarget.reviewer_user_id === Number(added.reviewer_user_id || 0);
                return {
                    ...current,
                    values,
                    baseline: {
                        ...current.baseline,
                        ...Object.fromEntries(
                            saved.map((entry) => [entry.language, targetEdit(entry)]),
                        ),
                    },
                    newTarget: matchesAdded
                        ? {
                              ...current.newTarget,
                              language: '',
                              translator_user_id: 0,
                              reviewer_user_id: 0,
                          }
                        : current.newTarget,
                };
            });
            // Preserve newer edits and the observed query value until its refetch.
            // Failed requests never acknowledge the submitted baseline or clear the add form.
        },
        [],
    );

    return {
        targetEdits: draft.values,
        updateTargetEdit,
        acknowledgeTargets,
        newTarget: draft.newTarget,
        updateNewTarget,
    };
}
