import type {
    AssessmentArtifact,
    AssessmentItem,
    AssessmentEvaluationMode,
    AssessmentRubricCriterion,
    AssessmentRubricScore,
} from '@/api';

export interface QueueItem {
    id: number;
    title: string;
    assessment_type: string;
    display_name: string;
    user_email?: string;
    status: string;
    submitted_at?: string | null;
    points_earned?: number;
    points_possible?: number;
    attempt_number?: number;
}

export interface GradeResponse {
    id?: number;
    item_uuid: string;
    response: unknown;
    auto_points: number;
    manual_points: number;
    /** Whether a grader has marked the answer; an unmarked answer has no points. */
    graded?: boolean;
    points?: number | null;
    grader_feedback?: string;
    grading_status?: string;
}

export interface GradingAttempt {
    id: number;
    /** The participant's first, second, … attempt at this activity. */
    attempt_number: number;
    attempt_revision: number;
    status: string;
    points_possible: number | null;
    points_earned: number;
    passed?: boolean | null;
    submitted_at?: string | null;
    participant: { id?: number | null; display_name: string; email?: string; avatar_url?: string };
    attempt_snapshot: {
        assessment: {
            title: string;
            assessment_type: string;
            evaluation_mode?: AssessmentEvaluationMode;
            instructions?: string;
            items: AssessmentItem[];
        };
        rubric?: AssessmentRubricCriterion[];
    };
    responses: GradeResponse[];
    rubric_scores: AssessmentRubricScore[];
    artifacts: AssessmentArtifact[];
}

export interface GradeDraft {
    item_uuid: string;
    /** Null until a grader enters points: an unmarked answer is not zero. */
    manual_points: number | null;
    feedback: string;
}

export interface RubricDraft extends AssessmentRubricScore {
    feedback: string;
}

export const manualTypes = ['short_answer', 'long_answer', 'file_submission'];
