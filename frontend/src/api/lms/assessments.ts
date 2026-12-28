import client from '../client';

export type AssessmentType = 'quiz' | 'test' | 'assignment';
export type AssessmentEvaluationMode = 'graded' | 'pass_fail';
export type AssessmentItemType =
    | 'single_choice'
    | 'multiple_response'
    | 'true_false'
    | 'short_answer'
    | 'long_answer'
    | 'file_submission';

export interface AssessmentOption {
    option_uuid?: string;
    option_text: string;
    is_correct: boolean;
    score_value?: number;
    feedback?: string;
}

export interface AssessmentItem {
    item_uuid?: string;
    item_type: AssessmentItemType;
    prompt: string;
    guidance?: string;
    points: number | null;
    settings?: {
        required?: boolean;
        case_sensitive?: boolean;
        accepted_file_types?: string[];
        max_file_size_mb?: number;
        max_files?: number;
    };
    options: AssessmentOption[];
}

export interface AssessmentRubricLevel {
    level_uuid: string;
    label: string;
    description?: string;
    points: number;
}

export interface AssessmentRubricCriterion {
    criterion_uuid: string;
    item_uuid: string;
    label: string;
    description?: string;
    points: number;
    levels: AssessmentRubricLevel[];
}

export interface AssessmentRubricScore {
    item_uuid: string;
    criterion_uuid: string;
    level_uuid: string;
    points: number;
    feedback?: string;
}

export interface Assessment {
    id: number;
    course_id: number;
    assessment_type: AssessmentType;
    title: string;
    instructions: string;
    status: 'draft' | 'published' | 'retired';
    draft_revision: number;
    published_revision_id: number;
    sort_order: number;
    settings: {
        evaluation_mode: AssessmentEvaluationMode;
        attempt_policy: {
            max_attempts: number;
            scoring_strategy: 'highest' | 'latest';
            passing_percent: number;
            time_limit_minutes: number;
            shuffle_items: boolean;
            shuffle_options: boolean;
            feedback_mode: 'never' | 'after_submission' | 'after_grading';
        };
        rubric?: AssessmentRubricCriterion[];
    };
    items: AssessmentItem[];
    points_possible: number;
    validation?: Array<{ path: string; code: string; message: string }>;
    content_revision?: number;
}

/** Lightweight row returned by the assessment-library endpoint. */
export type AssessmentSummary = Omit<Assessment, 'items' | 'validation'> & {
    item_count: number;
    placement_count: number;
    attempt_count: number;
};

export interface AssessmentPlacement {
    id: number;
    placement_uuid: string;
    course_id: number;
    assessment_id: number;
    assessment_type: AssessmentType;
    title: string;
    status: 'draft' | 'active' | 'retired';
    scope_type: 'course' | 'syllabus_item' | 'session_series' | 'occurrence';
    scope_id: number;
    required: boolean;
    sort_order: number;
    availability_mode: 'inherited' | 'absolute';
    available_at?: string | null;
    due_at?: string | null;
    attempt_policy_override: Record<string, unknown>;
    completion_contribution: 'none' | 'attempted' | 'passed' | 'graded';
    config_revision: number;
    scope?: { id: number; parent_id: number; title: string; start_date?: string | null } | null;
    content_revision?: number;
}

export interface CourseWorkItem {
    placement_id: number;
    placement_uuid: string;
    assessment_id: number;
    assessment_type: AssessmentType;
    title: string;
    scope_type: string;
    scope_id: number;
    scope?: { title: string } | null;
    required: boolean;
    available_at?: string | null;
    due_at?: string | null;
    /** Set while the unit that holds the activity is locked. The learner's sentence is written by the page, not taken from `message`. */
    lock?: {
        reason: 'date' | 'order';
        opens_at?: string;
        after_unit_id?: number;
        message?: string;
    } | null;
    /** Minutes an attempt may run; null when there is no time limit. Absent from an older server. */
    time_limit_minutes?: number | null;
    /** Attempts allowed; null for no limit. Absent from an older server. */
    max_attempts?: number | null;
    /** Attempts used; voided ones do not count. */
    attempts_used?: number;
    /** How the result is counted and shown. */
    result_kind?: 'points' | 'pass_fail' | 'completion';
    state: string;
    /** When the work is due for this person: an open attempt's own deadline, otherwise the activity's. Absent from an older server. */
    effective_due_at?: string | null;
    /** An open attempt is running against its time limit, not against the due date. */
    timed?: boolean;
    /** The result was not a pass and another attempt can be started now. */
    can_retry?: boolean;
    /** The result is released but written feedback waits for "Return to participant". */
    feedback_pending?: boolean;
    attempt?: {
        id: number;
        attempt_number: number;
        status: string;
        evaluation_mode?: AssessmentEvaluationMode;
        points_earned?: number | null;
        points_possible: number | null;
        passed?: boolean | null;
        feedback_pending?: boolean;
    } | null;
}

export interface CourseWork {
    course_id: number;
    has_course_work: boolean;
    groups: Record<
        | 'available'
        | 'upcoming'
        | 'in_progress'
        | 'awaiting_feedback'
        | 'returned'
        | 'completed'
        | 'closed',
        CourseWorkItem[]
    >;
}

/** One piece of work a person can do, or read, now. */
export interface OpenWorkItem {
    course: { id: number; slug: string; title: string };
    placement_id: number;
    title: string;
    assessment_type: AssessmentType;
    required: boolean;
    kind: 'in_progress' | 'start' | 'retry' | 'returned';
    effective_due_at: string | null;
    timed: boolean;
    attempt_id: number | null;
    returned_at: string | null;
}

/** Work waiting for a grade in one course the person grades. */
export interface WaitingToGrade {
    course: { id: number; slug: string; title: string };
    waiting: number;
    oldest_submitted_at: string;
}

export interface MyCourseWork {
    items: OpenWorkItem[];
    grading: WaitingToGrade[];
    /** One of the courses could not be read, so work may be missing. */
    incomplete?: boolean;
    server_now: string;
}

export interface AssessmentPreviewPlacement {
    id: number;
    scope_type: AssessmentPlacement['scope_type'];
    scope: { title: string } | null;
    available_at: string | null;
    due_at: string | null;
}

export interface AssessmentPreviewResult {
    points_earned: number;
    points_possible: number;
    /** A person grades part of it, so there is no verdict on passing. */
    graded_by_person: boolean;
    passed: boolean | null;
    items: Array<{
        item_uuid: string;
        outcome: 'right' | 'wrong' | 'unanswered' | 'person';
        points: number;
        points_possible: number;
    }>;
}

/** A saved draft as a learner would get it. The server stores nothing of a preview. */
export interface AssessmentPreview {
    assessment: {
        id: number;
        assessment_type: AssessmentType;
        evaluation_mode: AssessmentEvaluationMode;
        title: string;
        instructions: string;
        items: AssessmentItem[];
        rubric: AssessmentRubricCriterion[];
        points_possible: number | null;
    };
    policy: {
        max_attempts: number;
        time_limit_minutes: number;
        passing_percent: number;
        shuffle_items: boolean;
        shuffle_options: boolean;
        feedback_mode: string;
    };
    placement: AssessmentPreviewPlacement | null;
    placements: AssessmentPreviewPlacement[];
    result: AssessmentPreviewResult | null;
}

export interface AssessmentArtifact {
    id: number;
    item_uuid: string;
    filename: string;
    mime: string;
    bytes: number;
    scan_status: string;
    uploaded_at?: string | null;
    download_url?: string;
}

export interface AssessmentAttemptResponse {
    item_uuid: string;
    response: unknown;
    saved_at?: string;
    feedback?: string;
    points?: number | null;
}

export interface AssessmentAttempt {
    id: number;
    course_id: number;
    placement_id: number;
    attempt_number: number;
    attempt_revision: number;
    status:
        | 'in_progress'
        | 'submitted'
        | 'needs_grading'
        | 'auto_graded'
        | 'graded'
        | 'returned'
        | 'reopened'
        | 'voided';
    started_at?: string | null;
    server_deadline_at?: string | null;
    /** The note of the last return or reopening, written for the learner in plain text. */
    learner_note?: string | null;
    /** The time the attempt ends, on the server's clock; the same moment as server_deadline_at. */
    deadline_at?: string | null;
    /** The server's time when this reply was made. */
    server_now?: string | null;
    /** True once the time limit has passed while the attempt is still open. */
    expired?: boolean;
    /** The result is released, or will be, and written feedback is still to come. */
    feedback_pending?: boolean;
    submitted_at?: string | null;
    graded_at?: string | null;
    returned_at?: string | null;
    evaluation_mode: AssessmentEvaluationMode;
    points_earned?: number | null;
    points_possible: number | null;
    passed?: boolean | null;
    assessment: {
        assessment_type: AssessmentType;
        evaluation_mode: AssessmentEvaluationMode;
        title: string;
        instructions: string;
        items: AssessmentItem[];
        rubric?: AssessmentRubricCriterion[];
    };
    policy: Record<string, unknown>;
    responses: AssessmentAttemptResponse[];
    rubric_scores: AssessmentRubricScore[];
    artifacts: AssessmentArtifact[];
}

/** `accepts_files` is false where the site has no scanner for files from learners. */
export const getAssessments = (
    courseId: number,
): Promise<{ assessments: AssessmentSummary[]; accepts_files?: boolean }> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/assessments`)
        .then((response) => response.data);
export const getAssessment = (courseId: number, assessmentId: number): Promise<Assessment> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/assessments/${assessmentId}`)
        .then((response) => response.data);
export const createAssessment = (
    courseId: number,
    payload: Partial<Assessment> & { expected_revision: number },
): Promise<Assessment> =>
    client
        .post(`iarf-lms/v1/courses/${courseId}/management/assessments`, payload)
        .then((response) => response.data);
export const updateAssessment = (
    courseId: number,
    assessmentId: number,
    payload: Partial<Assessment> & { expected_revision: number; expected_draft_revision: number },
): Promise<Assessment> =>
    client
        .patch(`iarf-lms/v1/courses/${courseId}/management/assessments/${assessmentId}`, payload)
        .then((response) => response.data);
export const deleteAssessment = (
    courseId: number,
    assessmentId: number,
    expectedRevision: number,
) =>
    client
        .delete(`iarf-lms/v1/courses/${courseId}/management/assessments/${assessmentId}`, {
            params: { expected_revision: expectedRevision },
        })
        .then((response) => response.data);

/** With `responses` the answers are scored, and nothing is stored. */
export const previewAssessment = (
    courseId: number,
    assessmentId: number,
    options: { placement_id?: number; responses?: Record<string, unknown> } = {},
): Promise<AssessmentPreview> =>
    client
        .post(
            `iarf-lms/v1/courses/${courseId}/management/assessments/${assessmentId}/preview`,
            options,
        )
        .then((response) => response.data);

export const getAssessmentPlacements = (
    courseId: number,
): Promise<{ placements: AssessmentPlacement[] }> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/assessment-placements`)
        .then((response) => response.data);
export const createAssessmentPlacement = (
    courseId: number,
    payload: Partial<AssessmentPlacement> & { assessment_id: number; expected_revision: number },
): Promise<AssessmentPlacement> =>
    client
        .post(`iarf-lms/v1/courses/${courseId}/management/assessment-placements`, payload)
        .then((response) => response.data);
export const updateAssessmentPlacement = (
    courseId: number,
    placementId: number,
    payload: Partial<AssessmentPlacement> & {
        expected_revision: number;
        expected_config_revision: number;
    },
): Promise<AssessmentPlacement> =>
    client
        .patch(
            `iarf-lms/v1/courses/${courseId}/management/assessment-placements/${placementId}`,
            payload,
        )
        .then((response) => response.data);
export const deleteAssessmentPlacement = (
    courseId: number,
    placementId: number,
    expectedRevision: number,
) =>
    client
        .delete(`iarf-lms/v1/courses/${courseId}/management/assessment-placements/${placementId}`, {
            params: { expected_revision: expectedRevision },
        })
        .then((response) => response.data);

/** The open work of the person asking, across their courses, and what waits for their grading. */
export const getMyCourseWork = (): Promise<MyCourseWork> =>
    client.get('iarf-lms/v1/me/course-work').then((response) => response.data);
export const getCourseWork = (courseId: number): Promise<CourseWork> =>
    client.get(`iarf-lms/v1/courses/${courseId}/course-work`).then((response) => response.data);
export const getSyllabusActivities = (courseId: number, syllabusId: number): Promise<CourseWork> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/syllabus/${syllabusId}/activities`)
        .then((response) => response.data);
export const getOccurrenceActivities = (
    courseId: number,
    occurrenceId: number,
): Promise<CourseWork> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/occurrences/${occurrenceId}/activities`)
        .then((response) => response.data);
export const startAssessmentAttempt = (
    courseId: number,
    placementId: number,
    idempotencyKey: string,
) =>
    client
        .post<AssessmentAttempt>(
            `iarf-lms/v1/courses/${courseId}/assessment-placements/${placementId}/attempts`,
            { idempotency_key: idempotencyKey },
        )
        .then((response) => response.data);
export const getAssessmentAttempt = (
    courseId: number,
    attemptId: number,
): Promise<AssessmentAttempt> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/attempts/${attemptId}`)
        .then((response) => response.data);
export const saveAssessmentResponse = (
    courseId: number,
    attemptId: number,
    itemUuid: string,
    responseValue: unknown,
    expectedAttemptRevision: number,
): Promise<AssessmentAttempt> =>
    client
        .put(`iarf-lms/v1/courses/${courseId}/attempts/${attemptId}/responses/${itemUuid}`, {
            response: responseValue,
            expected_attempt_revision: expectedAttemptRevision,
        })
        .then((response) => response.data);
/** With `atDeadline` the page hands in by itself; the server refuses when the deadline has moved in the meantime. */
export const submitAssessmentAttempt = (
    courseId: number,
    attemptId: number,
    expectedAttemptRevision: number,
    atDeadline = false,
): Promise<AssessmentAttempt> =>
    client
        .post(`iarf-lms/v1/courses/${courseId}/attempts/${attemptId}/submit`, {
            expected_attempt_revision: expectedAttemptRevision,
            ...(atDeadline ? { at_deadline: true } : {}),
        })
        .then((response) => response.data);
export const uploadAssessmentArtifact = (
    courseId: number,
    attemptId: number,
    itemUuid: string,
    file: File,
    expectedAttemptRevision: number,
): Promise<AssessmentAttempt> => {
    const form = new FormData();
    form.append('file', file);
    form.append('item_uuid', itemUuid);
    form.append('expected_attempt_revision', String(expectedAttemptRevision));
    return client
        .post(`iarf-lms/v1/courses/${courseId}/attempts/${attemptId}/artifacts`, form, {
            headers: { 'Content-Type': 'multipart/form-data' },
        })
        .then((response) => response.data);
};
export const removeAssessmentArtifact = (
    courseId: number,
    attemptId: number,
    artifactId: number,
    expectedAttemptRevision: number,
): Promise<AssessmentAttempt> =>
    client
        .delete(`iarf-lms/v1/courses/${courseId}/attempts/${attemptId}/artifacts/${artifactId}`, {
            params: { expected_attempt_revision: expectedAttemptRevision },
        })
        .then((response) => response.data);

export const getGradingQueue = (
    courseId: number,
    params: Record<string, string | number | undefined> = {},
) =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/grading/queue`, { params })
        .then((response) => response.data);
export const getGradingAttempt = (courseId: number, attemptId: number) =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/grading/attempts/${attemptId}`)
        .then((response) => response.data);
export const saveGradeDraft = (
    courseId: number,
    attemptId: number,
    payload: Record<string, unknown>,
) =>
    client
        .patch(
            `iarf-lms/v1/courses/${courseId}/management/grading/attempts/${attemptId}/draft`,
            payload,
        )
        .then((response) => response.data);
export const finalizeGrade = (
    courseId: number,
    attemptId: number,
    expectedAttemptRevision: number,
    reason = '',
    passDecision?: boolean,
) =>
    client
        .post(`iarf-lms/v1/courses/${courseId}/management/grading/attempts/${attemptId}/finalize`, {
            expected_attempt_revision: expectedAttemptRevision,
            reason,
            ...(typeof passDecision === 'boolean' ? { pass_decision: passDecision } : {}),
        })
        .then((response) => response.data);
export const transitionGradingAttempt = (
    courseId: number,
    attemptId: number,
    transition: 'return' | 'reopen' | 'void',
    payload: Record<string, unknown>,
) =>
    client
        .post(
            `iarf-lms/v1/courses/${courseId}/management/grading/attempts/${attemptId}/${transition}`,
            payload,
        )
        .then((response) => response.data);

export const getCompletionRules = (courseId: number) =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/completion-rules`)
        .then((response) => response.data);
export const saveCompletionRules = (courseId: number, payload: Record<string, unknown>) =>
    client
        .put(`iarf-lms/v1/courses/${courseId}/management/completion-rules`, payload)
        .then((response) => response.data);
export const previewCompletionRules = (courseId: number, payload: Record<string, unknown>) =>
    client
        .post(`iarf-lms/v1/courses/${courseId}/management/completion-rules/preview`, payload)
        .then((response) => response.data);
