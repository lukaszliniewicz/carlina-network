import { z } from 'zod';
import client, { silentRequestConfig } from '../client';

export type LearningProgressMode = 'off' | 'informational' | 'pass_fail';
export type CredentialMode = 'none' | 'attendance' | 'completion' | 'achievement';

export interface LearningProfile {
    course_id: number;
    progress_mode: LearningProgressMode;
    quizzes_enabled: boolean;
    assignments_enabled: boolean;
    credential_mode: CredentialMode;
    certificate_template_id: number;
    config_revision: number;
    readiness?: {
        valid_for_publication: boolean;
        errors: Array<{ path: string; code: string; message: string }>;
        warnings: Array<{ path: string; code: string; message: string }>;
    };
    presets?: Record<
        string,
        {
            label: string;
            description: string;
            progress_mode: LearningProgressMode;
            quizzes_enabled: boolean;
            assignments_enabled: boolean;
            credential_mode: CredentialMode;
        }
    >;
    content_revision?: number;
}

export interface LearningProfileUpdate {
    progress_mode: LearningProgressMode;
    quizzes_enabled: boolean;
    assignments_enabled: boolean;
    credential_mode: CredentialMode;
    certificate_template_id: number;
    expected_config_revision: number;
    expected_revision: number;
    reason?: string;
}

export interface LearningEventInput {
    event_uuid: string;
    event_version: 1;
    event_type:
        | 'player_ready'
        | 'play'
        | 'pause'
        | 'heartbeat'
        | 'seek'
        | 'ended'
        | 'track_change'
        | 'page_hidden'
        | 'item_opened'
        | 'item_completed';
    session_uuid: string;
    sequence_no: number;
    occurred_at: string;
    syllabus_id?: number;
    media_track_id?: number;
    timeline_group?: string;
    position_ms?: number;
    duration_ms?: number;
    range_start_ms?: number;
    range_end_ms?: number;
    wall_active_ms?: number;
    media_delta_ms?: number;
    playback_rate?: number;
    document_visible?: boolean;
    active_playback?: boolean;
    buffering?: boolean;
    language?: string;
    provider?: string;
}

export interface LearningSummary {
    course: {
        id: number;
        slug: string;
        title: string;
        type: string;
        status: string;
        content_revision: number;
        publication_state: string;
    };
    profile: LearningProfile;
    metrics: {
        enrolled: number;
        active_learners: number;
        average_progress: number;
        awaiting_grading: number;
        completed: number;
        credential_ready: number;
        video_active_seconds: number;
        video_unique_seconds: number;
    };
    modules: Record<string, boolean>;
    trends: Array<Record<string, string | number>>;
    capabilities: Record<string, boolean | string[]>;
    data_fresh_at?: string | null;
    period_days?: number;
}

export interface LearnerLearningRecord {
    course_id: number;
    user_id: number;
    tracking_visible: boolean;
    profile: LearningProfile;
    summary: {
        progress_percent: number;
        /** "rules" when the course's completion rules decide progress, else "sessions". */
        progress_basis?: 'rules' | 'sessions';
        rules_met?: number;
        rules_total?: number;
        required_items: number;
        completed_required_items: number;
        active_learning_seconds: number;
        video_active_seconds: number;
        video_unique_seconds: number;
        assessments_required: number;
        assessments_passed: number;
        assessment_points_earned: number;
        assessment_points_possible: number;
        assignments_due: number;
        assignments_submitted: number;
        assignments_graded: number;
        live_minutes_attended: number;
        completion_status: string;
        certificate_status: string;
        last_activity_at?: string | null;
    };
    items: Array<{
        syllabus_id: number;
        /** A time slot's session; 0 or absent for a session. */
        parent_id?: number;
        title: string;
        status: string;
        completed_at?: string | null;
    }>;
    media: Array<{
        syllabus_id: number;
        /** The title of the session the recording belongs to. */
        session_title?: string;
        logical_media_key: string;
        active_seconds: number;
        unique_covered_seconds: number;
        duration_seconds: number;
        coverage_percent: number;
        last_played_at?: string | null;
    }>;
    /** The sessions whose register holds a mark for this participant. */
    attendance?: Array<{
        session_id: number;
        title: string;
        start: string;
        present: boolean;
        minutes: number;
    }>;
}

export interface LearningParticipant {
    user_id?: number;
    participant_key?: string;
    display_name: string;
    email?: string;
    avatar_url?: string;
    enrollment_id?: number;
    enrollment_status: string;
    progress_percent: number;
    active_learning_seconds: number;
    video_active_seconds: number;
    video_unique_seconds: number;
    assessments_required: number;
    assessments_passed: number;
    assignments_due: number;
    assignments_submitted: number;
    assignments_graded: number;
    live_minutes_attended: number;
    completion_status: string;
    certificate_status: string;
    last_activity_at?: string | null;
    risk_code?: string;
}

export interface CourseStaffMember {
    id: number;
    course_id: number;
    user_id: number;
    role: string;
    status: string;
    display_name?: string;
    email?: string;
    avatar_url?: string;
    receive_notifications: boolean;
    capabilities: Record<string, boolean>;
}

const profileSchema = z
    .object({
        course_id: z.coerce.number(),
        progress_mode: z.enum(['off', 'informational', 'pass_fail']),
        quizzes_enabled: z.coerce.boolean(),
        assignments_enabled: z.coerce.boolean(),
        credential_mode: z.enum(['none', 'attendance', 'completion', 'achievement']),
        certificate_template_id: z.coerce.number(),
        config_revision: z.coerce.number(),
    })
    .passthrough();

export const getLearningProfile = (courseId: number): Promise<LearningProfile> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/learning-profile`)
        .then((response) => profileSchema.parse(response.data) as LearningProfile);

export const updateLearningProfile = (
    courseId: number,
    payload: LearningProfileUpdate,
): Promise<LearningProfile> =>
    client
        .put(`iarf-lms/v1/courses/${courseId}/management/learning-profile`, payload)
        .then((response) => profileSchema.parse(response.data) as LearningProfile);

export const postLearningEvents = (courseId: number, events: LearningEventInput[]) =>
    client
        .post(
            `iarf-lms/v1/courses/${courseId}/learning-events/batch`,
            { events },
            silentRequestConfig(),
        )
        .then((response) => response.data);

export const getLearningRecord = (courseId: number): Promise<LearnerLearningRecord> =>
    client.get(`iarf-lms/v1/courses/${courseId}/learning-record`).then((response) => response.data);

export const getLearningSummary = (courseId: number, days = 30): Promise<LearningSummary> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/summary`, { params: { days } })
        .then((response) => response.data);

export const getLearningParticipants = (
    courseId: number,
    params: Record<string, string | number | undefined> = {},
): Promise<{ items: LearningParticipant[]; next_cursor: string | null; has_more: boolean }> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/participants`, { params })
        .then((response) => response.data);

export const getLearningParticipant = (courseId: number, userId: number) =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/participants/${userId}`)
        .then((response) => response.data);

export const getLearningActivity = (courseId: number, days = 30) =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/activity`, { params: { days } })
        .then((response) => response.data);

export const getCourseStaff = (
    courseId: number,
): Promise<{
    staff: CourseStaffMember[];
    roles: string[];
    presets: Record<string, Record<string, boolean>>;
}> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/staff`)
        .then((response) => response.data);

export const saveCourseStaff = (courseId: number, payload: Record<string, unknown>) =>
    client
        .post(`iarf-lms/v1/courses/${courseId}/management/staff`, payload)
        .then((response) => response.data);

export const searchCourseStaffCandidates = (
    courseId: number,
    search: string,
): Promise<{
    users: Array<{
        id: number;
        display_name: string;
        slug: string;
        avatar_url?: string;
    }>;
}> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/staff-candidates`, { params: { search } })
        .then((response) => response.data);

export const deactivateCourseStaff = (courseId: number, userId: number, reason: string) =>
    client
        .delete(`iarf-lms/v1/courses/${courseId}/management/staff/${userId}`, { data: { reason } })
        .then((response) => response.data);

export const updateParticipantEvidence = (
    courseId: number,
    userId: number,
    payload: { attendance_minutes?: number; manager_approved?: boolean; reason: string },
) =>
    client
        .patch(
            `iarf-lms/v1/courses/${courseId}/management/participants/${userId}/evidence`,
            payload,
        )
        .then((response) => response.data);
