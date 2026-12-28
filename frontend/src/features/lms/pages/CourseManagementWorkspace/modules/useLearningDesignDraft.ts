import { useState } from 'react';
import type { LearningProfile } from '@/api';

type Values = Pick<
    LearningProfile,
    | 'progress_mode'
    | 'quizzes_enabled'
    | 'assignments_enabled'
    | 'credential_mode'
    | 'certificate_template_id'
>;
const valuesOf = (profile: LearningProfile): Values => ({
    progress_mode: profile.progress_mode,
    quizzes_enabled: profile.quizzes_enabled,
    assignments_enabled: profile.assignments_enabled,
    credential_mode: profile.credential_mode,
    certificate_template_id: profile.certificate_template_id,
});
const equalValues = (left: Values, right: Values) =>
    left.progress_mode === right.progress_mode &&
    left.quizzes_enabled === right.quizzes_enabled &&
    left.assignments_enabled === right.assignments_enabled &&
    left.credential_mode === right.credential_mode &&
    left.certificate_template_id === right.certificate_template_id;

const draftFrom = (profile: LearningProfile, courseRevision: number) => {
    const values = valuesOf(profile);
    return {
        courseId: profile.course_id,
        courseRevision,
        configRevision: profile.config_revision,
        baseline: values,
        values,
    };
};

/** A refresh may replace a clean draft, but cannot rebase unsaved choices. */
export function useLearningDesignDraft(profile: LearningProfile, courseRevision: number) {
    const [draft, setDraft] = useState(() => draftFrom(profile, courseRevision));
    const dirty = !equalValues(draft.values, draft.baseline);
    const changed =
        draft.configRevision !== profile.config_revision ||
        draft.courseRevision !== courseRevision ||
        !equalValues(draft.baseline, valuesOf(profile));

    // Adjust this owner before its children render; an effect would first expose
    // mismatched controls and revision tokens. Dirty drafts retain their baseline.
    if (draft.courseId !== profile.course_id || (!dirty && changed)) {
        setDraft(draftFrom(profile, courseRevision));
    }

    return {
        values: draft.values,
        dirty,
        stale: dirty && changed,
        expectedConfigRevision: draft.configRevision,
        expectedCourseRevision: draft.courseRevision,
        update: (updater: (current: Values) => Values) =>
            setDraft((current) => ({ ...current, values: updater(current.values) })),
        reloadLatest: () => setDraft(draftFrom(profile, courseRevision)),
        acknowledge: (saved: LearningProfile) =>
            setDraft(draftFrom(saved, saved.content_revision || draft.courseRevision)),
    };
}
