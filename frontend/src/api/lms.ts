import {
    catalogueRead,
    contentLanguagesRead,
    courseRead,
    lmsSettingsRead,
    type Read,
} from './courseReads';
import { readEarly } from './earlyReads';
import type { PeopleAnswer } from './people';
import client, {
    PUBLICATION_POLL_TIMEOUT_MS,
    PROVIDER_MEDIA_TIMEOUT_MS,
    UPLOAD_REQUEST_TIMEOUT_MS,
    silentRequestConfig,
} from './client';
import {
    Activity,
    ContentLanguage,
    Course,
    CourseContributor,
    CourseDeliveryLevel,
    CourseLanguageAvailability,
    CourseLocalization,
    CourseLocalizationEntityType,
    CourseLocalizationStatus,
    CourseLocalizationsResponse,
    CourseTranslationWorkspaceResponse,
    CourseMediaSource,
    CourseMediaTrack,
    CourseMediaUploadContext,
    CourseMediaUploadResponse,
    CoursePreviewAccessListResponse,
    CoursePreviewDurationDays,
    CoursePreviewGrantResponse,
    CourseShareLink,
    CourseText,
} from '../types';

export type {
    CoursePreviewAccessListResponse,
    CoursePreviewDurationDays,
    CoursePreviewGrant,
    CoursePreviewGrantResponse,
    CourseShareLink,
    CoursePreviewGrantStatus,
} from '../types';

export interface CourseListParams {
    scope?: string;
    lang?: string;
    available_language?: string;
    /** 1 asks for each course's language equivalents (the prefixed catalogue only). */
    equivalents?: 1;
    [key: string]: string | number | boolean | undefined;
}

export type CourseEnrollmentStatus =
    'active' | 'pending' | 'completed' | 'dropped' | 'withdrawn' | 'withdrawn_completed';

export interface CourseEnrollment {
    id: number;
    course_id: number;
    user_id: number;
    user_name: string;
    user_email?: string;
    user_nicename: string;
    avatar_url?: string;
    date_enrolled?: string;
    status?: CourseEnrollmentStatus;
    is_course_instructor?: boolean;
    contributor_roles?: string[];
    progress_count?: number;
    /** The course team added this person. Their address then comes only to site administrators. */
    was_added?: boolean;
}

/** The eleven learning features, by the name the server uses in `iarf_lms_{feature}_enabled`. */
export type LearningFeatureKey =
    | 'course_staff'
    | 'learning_profiles'
    | 'learning_events'
    | 'learning_rollups'
    | 'management_workspace'
    | 'assessments'
    | 'assessment_placements'
    | 'learner_course_work'
    | 'assignments'
    | 'completion_engine'
    | 'certificates';

/** Connections answered by the server from local state; no provider is called to say so. */
export interface LmsConnections {
    library: boolean;
    google_drive: boolean;
    zoom: boolean;
    youtube_upload: boolean;
}

export interface LmsDefaultOrganiser {
    library_author_id: number;
    name: string;
}

export interface LmsSettings {
    intro_html: string;
    /** The catalogue introduction, already localised, in `intro_language`. */
    intro_html_display?: string;
    intro_language?: string;
    recording_plan_default?: Course['recording_plan'];
    catalogue_title?: string;
    /** The catalogue title, already localised, in `catalogue_title_language`. */
    catalogue_title_display?: string;
    catalogue_title_language?: string;
    catalogue_image_attachment_id?: number;
    catalogue_image_url?: string;
    catalogue_image_position?: { x: number; y: number };
    catalogue_overlay_color?: string;
    catalogue_overlay_intensity?: number;
    async_publication_enabled: boolean;
    course_structure_enabled?: boolean;
    localization_editor_enabled: boolean;
    localized_public_reads_enabled: boolean;
    localization_migration_ready: boolean;
    learning_migration_ready: boolean;
    async_publication_canary_course_ids?: number[];
    localization_canary_course_ids?: number[];
    localized_public_canary_course_ids?: number[];
    course_staff_enabled: boolean;
    learning_profiles_enabled: boolean;
    learning_events_enabled: boolean;
    learning_rollups_enabled: boolean;
    management_workspace_enabled: boolean;
    assessments_enabled: boolean;
    assessment_placements_enabled: boolean;
    learner_course_work_enabled: boolean;
    assignments_enabled: boolean;
    completion_engine_enabled: boolean;
    certificates_enabled: boolean;
    course_staff_canary_course_ids?: number[];
    learning_profiles_canary_course_ids?: number[];
    learning_events_canary_course_ids?: number[];
    learning_rollups_canary_course_ids?: number[];
    management_workspace_canary_course_ids?: number[];
    assessments_canary_course_ids?: number[];
    assessment_placements_canary_course_ids?: number[];
    learner_course_work_canary_course_ids?: number[];
    assignments_canary_course_ids?: number[];
    completion_engine_canary_course_ids?: number[];
    certificates_canary_course_ids?: number[];
    share_links_enabled?: boolean;
    /** Whether the table that holds the links is installed. */
    share_links_ready?: boolean;
    /** What this site has connected; screens leave out what is not, rather than failing on it. */
    connections?: LmsConnections;
    /** The preset organiser, offered only with the Library connected and only when it holds that author. */
    default_organiser?: LmsDefaultOrganiser | null;
    partner_learning_enabled: boolean;
    partner_learning_collection_id: number | null;
    partner_learning_ready: boolean;
    partner_learning_status: PartnerLearningStatus;
    partner_learning_provider_count: number;
    partner_learning_item_count: number;
    partner_learning_collection_url?: string | null;
}

type LmsSettingsReadOnlyKey =
    | 'recording_plan_default'
    | 'catalogue_image_url'
    | 'intro_html_display'
    | 'intro_language'
    | 'catalogue_title_display'
    | 'catalogue_title_language'
    | 'localization_migration_ready'
    | 'learning_migration_ready'
    | 'share_links_ready'
    | 'connections'
    | 'default_organiser'
    | 'partner_learning_ready'
    | 'partner_learning_status'
    | 'partner_learning_provider_count'
    | 'partner_learning_item_count'
    | 'partner_learning_collection_url';

export type LmsSettingsUpdate = Partial<Omit<LmsSettings, LmsSettingsReadOnlyKey>> & {
    catalogue_group_update?: { course_id: number; group: 'auto' | 'current' | 'past' };
};

export type PartnerLearningStatus =
    | 'not_loaded'
    | 'disabled'
    | 'unconfigured'
    | 'library_unavailable'
    | 'collection_missing'
    | 'collection_not_public'
    | 'collection_invalid'
    | 'ready';

export interface PartnerLearningRoot {
    id: number;
    title: string;
    description: string;
    permalink: string;
    thumbnail_url?: string;
}

export interface PartnerLearningAuthor {
    id?: number;
    name?: string;
    display_name?: string;
    role?: string;
    photo_url?: string;
}

export interface PartnerLearningItem {
    id: number;
    title: string;
    description: string;
    permalink: string;
    thumbnail_url?: string;
    cover_url?: string;
    type: 'course';
    external_url: string;
    authors: PartnerLearningAuthor[];
}

export interface PartnerLearningProvider extends PartnerLearningRoot {
    items: PartnerLearningItem[];
}

export interface PartnerLearningCatalogue {
    enabled: boolean;
    status: PartnerLearningStatus;
    root: PartnerLearningRoot | null;
    providers: PartnerLearningProvider[];
    provider_count: number;
    item_count: number;
}

export interface ImportableCourse {
    id: number;
    title: string;
    date: string;
    thumbnail?: string;
    type?: string;
}

export interface ImportSkippedItem {
    kind: string;
    title: string;
    reason: string;
}

export interface ImportCourseResponse {
    success: boolean;
    id: number;
    /** Absent from an answer of a server that predates the list. */
    skipped?: ImportSkippedItem[];
}

export interface LmsInstructor {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    granted?: boolean;
    grant_source?: 'canonical' | 'legacy' | 'canonical_and_legacy' | 'none';
    is_site_admin?: boolean;
    capability?: string;
    permission_label?: string;
    permission_explanation?: string;
}

export interface LmsSuccessResponse {
    success: boolean;
}

export interface CourseWriteContributor {
    library_author_id: number;
    role: CourseContributor['role'];
    display_name?: string;
    sort_order?: number;
    grant_access?: boolean;
    receive_notifications?: boolean;
    name?: string;
    photo_url?: string;
    author_type?: string;
    entity_type?: string;
    network_user_id?: number;
}

export interface CourseWriteInput {
    title?: string;
    recording_plan?: Course['recording_plan'];
    description?: string;
    type?: Course['type'];
    status?: Course['status'];
    access_mode?: Course['access_mode'];
    requires_enrollment?: boolean;
    public_preview?: boolean;
    image_url?: string;
    cover_mode?: 'fixed' | 'schedule';
    header_layout?: 'immersive' | 'split';
    header_image_fit?: 'contain' | 'cover';
    image_position?: { x: number; y: number };
    image_attachment_id?: number;
    image_thumbnail_path?: string;
    catalogue_image_url?: string;
    catalogue_image_position?: { x: number; y: number };
    catalogue_image_attachment_id?: number;
    catalogue_image_thumbnail_path?: string;
    instructor_image_override?: string;
    instructor_image_attachment_id?: number;
    instructor_photo_path?: string;
    manager_user_id?: number;
    instructor_id?: number | string;
    instructor_name_override?: string;
    instructor_bio_override?: string;
    contributors?: CourseWriteContributor[];
    organisers?: CourseWriteContributor[];
    max_enrollment?: number;
    publish_activity?: boolean;
    show_in_library?: boolean;
    content_locking?: boolean;
    /** Self-paced courses only (P10): all at once, in order, or on dates per lesson. */
    units_open?: 'all' | 'in_order' | 'dated';
    is_completed?: boolean;
    notify_participants?: boolean;
    enable_reminders?: boolean;
    /** A second reminder about an hour before each single-slot session (needs enable_reminders). */
    hour_before_reminder?: boolean;
    timezone?: string;
    source_language?: string;
    expected_revision?: number;
}

export interface CourseWriteWarning {
    code?: string;
    message?: string;
}

export interface CourseCreateResponse {
    success: boolean;
    id: number;
    slug: string;
    permalink: string;
    activity_id?: number;
    content_revision: number;
    save_state: string;
    queued_work: unknown[];
    warnings?: CourseWriteWarning[];
}

export interface CourseWriteResponse {
    success: boolean;
    activity_id?: number;
    content_revision: number;
    save_state: string;
    queued_work: unknown[];
    warnings?: CourseWriteWarning[];
}

export interface SessionCoverWrite {
    syllabus_id: number;
    image_position?: { x: number; y: number };
    image_fit?: 'contain' | 'cover' | null;
    /** The session's own header layout (868); null takes the course's, omitted keeps it. */
    header_layout?: 'immersive' | 'split' | null;
}

export const updateSessionCover = (
    courseId: string | number,
    data: SessionCoverWrite & { expected_revision: number },
): Promise<{ content_revision: number }> =>
    client
        .patch<{ content_revision: number }>(`iarf-lms/v1/courses/${courseId}/covers`, {
            ...data,
            target: 'session_cover',
        })
        .then((response) => response.data);

export interface CourseTranslationSourceWriteInput {
    title?: string;
    description?: string;
    expected_revision: number;
}

export interface CourseTranslationSourceWriteResponse {
    entity_type: CourseLocalizationEntityType;
    entity_id: number;
    title: string;
    description: string;
    source_hash: string;
    content_revision: number;
    changed: boolean;
}

export type TranslationInviteCapability = 'target_translation' | 'source_subtitles';

export interface CourseTranslationInvitation {
    id: number;
    course_id: number;
    language: string;
    capabilities: TranslationInviteCapability[];
    status: 'pending' | 'claimed' | 'expired' | 'revoked';
    expires_at: string;
    access_until?: string | null;
    recipient_user_id?: number | null;
    recipient_name?: string | null;
    open_link?: boolean;
    created_at: string;
    created_by_user_id: number;
    claimed_by_user_id?: number;
    claimed_at?: string;
    revoked_at?: string;
}

export interface CreateCourseTranslationInvitationInput {
    language: string;
    capabilities?: Array<Exclude<TranslationInviteCapability, 'target_translation'>>;
    expires_in_hours?: number;
    recipient_user_id: number;
    access_until?: string;
}

export interface CreateCourseTranslationInvitationResponse {
    invite: CourseTranslationInvitation;
    /** Raw bearer token; never persisted or present in list APIs. */
    token: string;
    /** True only when the same Idempotency-Key safely replayed a lost response. */
    idempotent?: boolean;
}

export interface ClaimCourseTranslationInvitationResponse {
    success: boolean;
    idempotent: boolean;
    course_id: number;
    language: string;
    capabilities: TranslationInviteCapability[];
}

export interface CourseSyllabusAttachmentWriteInput {
    id?: number;
    library_item_id: number;
    library_sync_mode: 'owned' | 'linked';
    url: string;
    title: string;
    description: string;
    document_options?: import('../features/lms/utils/resourceDocumentTranslations').ResourceDocumentOption[];
    reading_starts?: import('../features/lms/utils/courseResourcesApi').ResourceReadingStart[];
}

export interface CourseSyllabusContributorWriteInput {
    library_author_id: number;
    role: string;
    display_name: string;
}

export interface CourseSyllabusItemWriteInput {
    id?: number;
    recording_plan?: 'inherit' | 'planned' | 'not_planned';
    title: string;
    image_attachment_id?: number;
    image_position?: { x: number; y: number };
    image_fit?: 'contain' | 'cover' | null;
    header_layout?: 'immersive' | 'split' | null;
    description: string;
    start_time: string | null;
    duration: number;
    generate_zoom: boolean;
    zoom_meeting_id: string;
    manual_zoom_url: string;
    manual_zoom_passcode: string;
    publish_to_calendar: boolean;
    notify_changes: boolean;
    library_sync_mode: 'owned' | 'linked';
    attachments?: CourseSyllabusAttachmentWriteInput[];
    contributors?: CourseSyllabusContributorWriteInput[];
    occurrences?: CourseSyllabusOccurrenceWriteInput[];
}

export type CourseSyllabusOccurrenceWriteInput = Omit<
    CourseSyllabusItemWriteInput,
    'image_attachment_id' | 'image_position' | 'image_fit' | 'header_layout' | 'occurrences'
>;

export interface CourseSyllabusReplacementInput {
    items: CourseSyllabusItemWriteInput[];
    course_materials: CourseSyllabusAttachmentWriteInput[];
    expected_revision?: number;
    expected_syllabus_revision?: string;
    expected_structure_revision?: string;
}

export interface CourseSyllabusChangeSummary {
    create: number;
    update: number;
    delete: number;
    course_materials_from?: number;
    course_materials_to?: number;
}

export interface CourseSyllabusPreviewResponse {
    summary: CourseSyllabusChangeSummary;
    content_revision: number;
    current_revision: string;
    syllabus_revision?: string;
    structure_revision?: string | null;
    changes?: Record<string, unknown[]>;
}

export interface CourseSyllabusSaveResponse {
    success: boolean;
    mode: 'replace' | 'patch';
    applied_revision: string | null;
    summary: CourseSyllabusChangeSummary;
    content_revision: number;
    save_state: 'saved' | 'unchanged';
    queued_work: unknown[];
    warnings?: CourseWriteWarning[];
    /** The sections token after this save; the structure save fences with it. */
    structure_revision?: string | null;
}

export interface CourseMediaTracksResponse {
    media_tracks: CourseMediaTrack[];
    content_revision: number;
}

export interface SessionDeliveryFile {
    key: string;
    file_name: string;
    file_type: string;
    file_size: number;
    role: 'main' | 'dub' | 'subtitle' | 'document';
    language: string;
    timeline_group?: string;
    dub_mode?: 'alternate_audio' | 'separate_video';
    sha256?: string;
    duration_ms?: number;
    cue_end_ms?: number;
}

export interface SessionDeliveryPreflight {
    course_id: number;
    content_revision: number;
    media_owner_id: number;
    ready_to_upload: boolean;
    ready_to_publish: boolean;
    blockers: Array<{ code: string; stage?: string; suggested_file_name?: string }>;
}

export const preflightSessionDelivery = (
    id: string | number,
    manifest: { expected_revision: number; syllabus_id: number; files: SessionDeliveryFile[] },
): Promise<SessionDeliveryPreflight> =>
    client
        .post<SessionDeliveryPreflight>(`iarf-lms/v1/courses/${id}/delivery/preflight`, manifest)
        .then((res) => res.data);

export interface SubtitleCue {
    start: number;
    end: number;
    text: string;
    settings?: string;
    identifier?: string;
}

export interface SubtitleWorkspaceIdentity {
    entity_type: 'course' | 'syllabus' | 'attachment';
    entity_id: number;
    language: string;
    timeline_group: string;
    target_language?: string;
}

export interface SubtitleWorkspaceResponse {
    course_id: number;
    entity_type: SubtitleWorkspaceIdentity['entity_type'];
    entity_id: number;
    language: string;
    source_language: string;
    timeline_group: string;
    content_revision: number;
    source_hash: string;
    source_cues: SubtitleCue[];
    target_cues: SubtitleCue[] | null;
    target_hash: string;
    target_binding: 'current' | 'stale' | 'none';
    target_timing_hash: string;
    timing_hash: string;
    timing_mode: 'same' | 'independent' | 'none';
    draft_basis: 'source' | 'target' | string;
    draft_timing_hash: string;
    draft_target_hash: string;
    draft_cues: SubtitleCue[];
    draft_revision: number;
    draft_source_hash: string;
    is_stale: boolean;
    target_track_id: number | null;
    source_revision_context: {
        track_id: number;
        source_id: number;
        expected_library_version_id: number;
        expected_source_hash: string;
    } | null;
    can_save: boolean;
    can_apply: boolean;
    pandrator_bound?: { ref: string; review_url?: string } | null;
}

const subtitleWorkspacePath = (courseId: string | number, identity: SubtitleWorkspaceIdentity) =>
    `iarf-lms/v1/courses/${courseId}/subtitle-workspace/${identity.entity_type}/${identity.entity_id}/${encodeURIComponent(identity.language)}`;

export const getSubtitleWorkspace = (
    courseId: string | number,
    identity: SubtitleWorkspaceIdentity,
): Promise<SubtitleWorkspaceResponse> =>
    client
        .get<SubtitleWorkspaceResponse>(subtitleWorkspacePath(courseId, identity), {
            params: {
                timeline_group: identity.timeline_group,
                target_language: identity.target_language,
            },
        })
        .then((response) => response.data);

export const saveSubtitleWorkspace = (
    courseId: string | number,
    identity: SubtitleWorkspaceIdentity,
    draft: {
        expected_draft_revision: number;
        expected_source_hash: string;
        cues: SubtitleCue[];
        expected_timing_hash?: string;
        expected_target_hash?: string;
    },
): Promise<SubtitleWorkspaceResponse> =>
    client
        .put<SubtitleWorkspaceResponse>(subtitleWorkspacePath(courseId, identity), {
            timeline_group: identity.timeline_group,
            target_language: identity.target_language,
            ...draft,
        })
        .then((response) => response.data);

export interface SubtitleWorkspaceApplyInput {
    expected_draft_revision: number;
    expected_revision: number;
    expected_source_hash: string;
    expected_timing_hash?: string;
    expected_target_hash?: string;
    idempotency_key: string;
}

/**
 * Applies the saved draft to the course in one server step. The server writes the file and moves
 * the saved draft onto it, so the caller reads the workspace again rather than patching its copy.
 */
export const applySubtitleWorkspace = (
    courseId: string | number,
    identity: SubtitleWorkspaceIdentity,
    input: SubtitleWorkspaceApplyInput,
): Promise<{ content_revision: number }> =>
    client
        .post<{ content_revision: number }>(`${subtitleWorkspacePath(courseId, identity)}/apply`, {
            timeline_group: identity.timeline_group,
            target_language: identity.target_language,
            ...input,
        })
        .then((response) => response.data);

export interface CourseMediaTrackWriteInput extends CourseMediaUploadContext {
    label?: string;
    is_default?: boolean;
    sort_order?: number;
    source_hash?: string;
    readiness_status?: string;
    sources?: CourseMediaSource[];
}

export interface CourseMediaTrackMutationResponse {
    success?: boolean;
    content_revision: number;
    revision?: number;
    media_track?: CourseMediaTrack;
}

export interface CourseSourceSubtitleRevisionInput {
    target_language: string;
    track_id: number;
    source_id: number;
    expected_revision: number;
    expected_library_version_id: number;
    expected_source_hash: string;
}

export interface CourseSourceSubtitleRevisionResponse {
    success: boolean;
    idempotent: boolean;
    course_id: number;
    track_id: number;
    source_id: number;
    source_language: string;
    timeline_group: string;
    library_version_id: number;
    source_hash: string;
    content_revision: number;
}

export interface LibraryAuthorSearchResult {
    library_author_id: number;
    name: string;
    photo_url?: string;
    author_type?: 'network' | 'custom';
    entity_type?: 'person' | 'corporate';
    network_user_id?: number;
}

export interface LibraryAuthorDraft {
    name: string;
    network_user_id: number;
    entity_type: 'person' | 'corporate';
    bio: string;
    course_id?: number | string;
    apply: boolean;
}

export interface LibraryAuthorDuplicate {
    id: number;
    name: string;
    slug?: string;
}

export interface LibraryAuthorCreationPreview {
    dry_run: true;
    would_create: boolean;
    network_mapping_conflict: LibraryAuthorDuplicate | null;
    likely_duplicates: LibraryAuthorDuplicate[];
    proposed: {
        name: string;
        author_type: 'network' | 'custom';
        network_user_id: number;
        entity_type: 'person' | 'corporate';
    };
}

export interface LibraryAuthorCreationResponse {
    success: true;
    author: {
        id: number;
        name?: string;
        author_type?: 'network' | 'custom';
        entity_type?: 'person' | 'corporate';
        network_user_id?: number;
    };
    duplicate_preview: LibraryAuthorDuplicate[];
}

export type LibraryAuthorSaveResponse =
    LibraryAuthorCreationPreview | LibraryAuthorCreationResponse;

export interface CourseLanguagesResponse {
    languages: CourseLanguageAvailability[];
    content_revision: number;
}

export interface CourseLanguageTargetInput {
    language: string;
    delivery_level: CourseDeliveryLevel;
    translator_user_id?: number;
    reviewer_user_id?: number;
}

export interface CourseLanguagesUpdateInput {
    languages: CourseLanguageTargetInput[];
    expected_revision: number;
}

export interface CourseTranslationAssignee {
    id: number;
    display_name: string;
}

export interface CourseTranslationAssigneesResponse {
    users: CourseTranslationAssignee[];
    truncated?: boolean;
}

export interface CourseLocalizationQueryParams {
    entity_type?: CourseLocalizationEntityType;
    entity_id?: number;
    language?: string;
}

export interface CourseLocalizationWriteInput {
    expected_revision: number;
    source_hash: string;
    title?: string;
    description?: string;
    provenance?: 'manual' | 'mcp' | 'import';
    review_notes?: string;
    /** Confirms the stored text against the current source: clears the stale mark, keeps the step. */
    still_correct?: boolean;
}

export interface CourseLocalizationTransitionInput {
    expected_revision: number;
    source_hash: string;
    status: CourseLocalizationStatus;
    review_notes?: string;
}

export interface CourseLocalizationMutationResponse {
    localization?: CourseLocalization;
    status?: CourseLocalizationStatus;
    content_revision: number;
    revision?: number;
}

export type CoursePublicationRevisionState =
    'candidate' | 'published' | 'failed' | 'superseded' | 'not_requested';

export type CoursePublicationJobStatus =
    'queued' | 'running' | 'succeeded' | 'failed' | 'dead_letter' | 'cancelled';

export interface CoursePublicationJob {
    id: number;
    job_type: string;
    job_order: number;
    job_status: CoursePublicationJobStatus;
    attempts: number;
    next_attempt_at?: string | null;
    last_error?: string | null;
    completed_at?: string | null;
    can_retry?: boolean;
    retryable?: boolean;
    can_retry_after_remediation?: boolean;
    automatic_retry_scheduled?: boolean;
    blocks_publication?: boolean;
    effective_status?: string;
}

export type CoursePublicationCaptionSyncStatus =
    'pending' | 'syncing' | 'quota_wait' | 'failed' | 'complete';

export interface CoursePublicationCaptionSync {
    status: CoursePublicationCaptionSyncStatus;
    provider: string;
    message: string;
    reason?: string;
    reset_at?: string | null;
    next_attempt_at?: string | null;
    retry_at_source?: 'daily_reset_policy' | 'provider' | 'backoff';
    job_id?: number | null;
    revision_id?: number;
    can_retry?: boolean;
    automatic_retry_scheduled?: boolean;
}

export interface CoursePublicationStatus {
    id: number;
    revision_id: number;
    course_id: number;
    content_revision: number;
    revision_state: CoursePublicationRevisionState;
    /** The course's own revision after a request was cancelled. */
    course_content_revision?: number;
    checksum?: string;
    failure_code?: string | null;
    failure_message?: string | null;
    created_at?: string;
    published_at?: string | null;
    current: boolean;
    terminal: boolean;
    poll_after: number | null;
    recommended_action: string;
    can_retry: boolean;
    retryable: boolean;
    can_retry_after_remediation: boolean;
    status_url?: string;
    publication_state?: string;
    sync_state?: string;
    published_revision?: number;
    required_jobs: CoursePublicationJob[];
    caption_sync?: CoursePublicationCaptionSync | null;
    recovery_action?: 'resumed' | 'recovery_wait';
    resumed_job_id?: number;
    translation_workflow?: unknown[];
    zoom_policy?: 'required' | 'defer';
    preflight?: Record<string, unknown>;
    warnings?: unknown[];
    http_status?: number;
}

export interface CourseEnrollmentActionResponse {
    success: boolean;
    status: CourseEnrollmentStatus;
    message?: string;
}

export interface CourseProgressResponse {
    success: boolean;
    progress: number[];
}

export interface CourseActivityParams {
    page?: number;
    per_page?: number;
    /** `announcement` asks only for the posts tagged as announcements. */
    type?: 'announcement';
}

/** One page of a course's discussion. `has_more` is true when another page exists. */
export interface CourseActivityPage {
    activities: Activity[];
    has_more: boolean;
}

/** A read that `early.ts` may have under way already. */
const read = <T>({ path, params }: Read): Promise<T> =>
    readEarly(path, params, () => client.get<T>(path, { params }).then((res) => res.data));

export const getCourses = (params: CourseListParams): Promise<Course[]> =>
    client.get<Course[]>('iarf-lms/v1/courses', { params }).then((res) => res.data);

/** The public catalogue in one content language; `prefixed` under a language prefix. */
export const getCatalogue = (language: string, prefixed: boolean): Promise<Course[]> =>
    read<Course[]>(catalogueRead(language, prefixed));

export const getCourse = (
    id: string | number,
    language?: string,
    options: { useSiteDefaultFallback?: boolean; view?: 'working_draft' } = {},
): Promise<Course> => read<Course>(courseRead(id, language, options));

/**
 * One text of a course (lessons plan 6.6). `language` is the course's language choice;
 * `view: 'working_draft'` exactly when the course read uses it.
 */
export const getCourseText = (
    courseId: string | number,
    textId: string | number,
    options: { language?: string; view?: 'working_draft' } = {},
): Promise<CourseText> => {
    // `lang`, as on the course read (the route keeps `language` as an alias).
    const params = {
        ...(options.language ? { lang: options.language } : {}),
        ...(options.view === 'working_draft' ? { view: 'working_draft' } : {}),
    };
    return client
        .get<CourseText>(
            `iarf-lms/v1/courses/${encodeURIComponent(String(courseId))}/pages/${encodeURIComponent(String(textId))}`,
            { params: Object.keys(params).length ? params : undefined },
        )
        .then((res) => res.data);
};

export const getContentLanguages = (params?: {
    include_disabled?: boolean;
}): Promise<ContentLanguage[]> => read<ContentLanguage[]>({ ...contentLanguagesRead, params });

export const createContentLanguage = (
    data: ContentLanguage & { language_code: string; english_name: string; native_name: string },
): Promise<ContentLanguage> =>
    client.post<ContentLanguage>('iarf-lms/v1/languages', data).then((res) => res.data);

export const updateContentLanguage = (
    language: string,
    data: Partial<ContentLanguage>,
): Promise<ContentLanguage> =>
    client
        .patch<ContentLanguage>(`iarf-lms/v1/languages/${encodeURIComponent(language)}`, data)
        .then((res) => res.data);

export const getCourseLanguages = (id: string | number): Promise<CourseLanguagesResponse> =>
    client
        .get<CourseLanguagesResponse>(`iarf-lms/v1/courses/${id}/languages`)
        .then((res) => res.data);

export const updateCourseLanguages = (
    id: string | number,
    data: CourseLanguagesUpdateInput,
): Promise<CourseLanguagesResponse> =>
    client
        .put<CourseLanguagesResponse>(`iarf-lms/v1/courses/${id}/languages`, data)
        .then((res) => res.data);

export const getCourseTranslationAssignees = (
    id: string | number,
    query: { search?: string; include?: string } = {},
): Promise<CourseTranslationAssigneesResponse> =>
    client
        .get<CourseTranslationAssigneesResponse>(
            `iarf-lms/v1/courses/${id}/translation-assignees`,
            {
                params: query,
            },
        )
        .then((res) => res.data);

export const getCourseTranslationInvitations = (
    id: string | number,
): Promise<{ invitations: CourseTranslationInvitation[] }> =>
    client
        .get<{ invitations: CourseTranslationInvitation[] }>(
            `iarf-lms/v1/courses/${id}/translation-invitations`,
        )
        .then((res) => res.data);

export const createCourseTranslationInvitation = (
    id: string | number,
    data: CreateCourseTranslationInvitationInput,
    idempotencyKey: string,
): Promise<CreateCourseTranslationInvitationResponse> =>
    client
        .post<CreateCourseTranslationInvitationResponse>(
            `iarf-lms/v1/courses/${id}/translation-invitations`,
            data,
            {
                headers: { 'Idempotency-Key': idempotencyKey },
            },
        )
        .then((res) => res.data);

export const revokeCourseTranslationInvitation = (
    id: string | number,
    inviteId: string | number,
): Promise<{ success: boolean; invite_id: number; status: 'revoked' }> =>
    client
        .delete<{ success: boolean; invite_id: number; status: 'revoked' }>(
            `iarf-lms/v1/courses/${id}/translation-invitations/${inviteId}`,
        )
        .then((res) => res.data);

export const claimCourseTranslationInvitation = (
    token: string,
): Promise<ClaimCourseTranslationInvitationResponse> =>
    client
        .post<ClaimCourseTranslationInvitationResponse>(
            'iarf-lms/v1/translation-invitations/claim',
            { token },
        )
        .then((res) => res.data);

export const getCourseLocalizations = (
    id: string | number,
    params?: CourseLocalizationQueryParams,
): Promise<CourseLocalizationsResponse> =>
    client
        .get<CourseLocalizationsResponse>(`iarf-lms/v1/courses/${id}/localizations`, { params })
        .then((res) => res.data);

/**
 * The joined source/target workspace read. This is the read a translator who
 * is not a course manager uses: the published languages/localizations reads
 * stay closed to them, this one is filtered to what they may read.
 */
export const getCourseTranslationWorkspace = (
    id: string | number,
    language: string,
    params?: {
        page?: number;
        per_page?: number;
        entity_type?: CourseLocalizationEntityType;
        entity_id?: number;
        status?: string;
        search?: string;
    },
): Promise<CourseTranslationWorkspaceResponse> =>
    client
        .get<CourseTranslationWorkspaceResponse>(
            `iarf-lms/v1/courses/${id}/translation-workspace/${encodeURIComponent(language)}`,
            { params },
        )
        .then((res) => res.data);

export const updateCourseLocalization = (
    id: string | number,
    entityType: CourseLocalizationEntityType,
    entityId: string | number,
    language: string,
    data: CourseLocalizationWriteInput,
): Promise<CourseLocalizationMutationResponse> =>
    client
        .put<CourseLocalizationMutationResponse>(
            `iarf-lms/v1/courses/${id}/localizations/${encodeURIComponent(entityType)}/${entityId}/${encodeURIComponent(language)}`,
            data,
        )
        .then((res) => res.data);

export const updateCourseTranslationSource = (
    id: string | number,
    entityType: CourseLocalizationEntityType,
    entityId: string | number,
    data: CourseTranslationSourceWriteInput,
): Promise<CourseTranslationSourceWriteResponse> =>
    client
        .patch<CourseTranslationSourceWriteResponse>(
            `iarf-lms/v1/courses/${id}/translation-source/${encodeURIComponent(entityType)}/${entityId}`,
            data,
        )
        .then((res) => res.data);

export const transitionCourseLocalization = (
    id: string | number,
    entityType: CourseLocalizationEntityType,
    entityId: string | number,
    language: string,
    data: CourseLocalizationTransitionInput,
): Promise<CourseLocalizationMutationResponse> =>
    client
        .post<CourseLocalizationMutationResponse>(
            `iarf-lms/v1/courses/${id}/localizations/${encodeURIComponent(entityType)}/${entityId}/${encodeURIComponent(language)}/transition`,
            data,
        )
        .then((res) => res.data);

export const requestCoursePublication = (
    id: string | number,
    expectedRevision: number,
    expectedPreviewToken?: string,
    acknowledgePublishedTranslationRemoval = false,
): Promise<CoursePublicationStatus> =>
    client
        .post<CoursePublicationStatus>(`iarf-lms/v1/courses/${id}/publication-requests`, {
            expected_revision: expectedRevision,
            ...(expectedPreviewToken ? { expected_preview_token: expectedPreviewToken } : {}),
            ...(acknowledgePublishedTranslationRemoval
                ? { acknowledge_published_translation_removal: true }
                : {}),
        })
        .then((res) => res.data);

export interface CoursePublicationPreview {
    course_id: number;
    content_revision: number;
    published_revision_id: number;
    review_token: string;
    reviewed_scope?: { candidate_source?: 'immutable_request' | 'working_draft' };
    workflow?: {
        published_localizations_at_risk?: Array<{
            id: number;
            entity_type: 'course' | 'syllabus' | 'attachment';
            entity_id: number;
            language: string;
        }>;
    };
    draft_changes: Record<string, Array<{ path: string; before?: unknown; after?: unknown }>>;
    notification_policy: {
        announcements: 'default' | 'suppress';
        reminders: 'inherit' | 'suppress';
    };
    publication_effects: {
        calendar: Array<{ syllabus_id: number; action: string }>;
        zoom_policy: string;
        caption_delivery_policy?: string;
    };
}

export const getCoursePublicationPreview = (
    id: string | number,
    expectedRevision: number,
): Promise<CoursePublicationPreview> =>
    client
        .get<CoursePublicationPreview>(`iarf-lms/v1/courses/${id}/publication-preview`, {
            params: { expected_revision: expectedRevision, include_values: true },
        })
        .then((res) => res.data);

export const cancelCoursePublicationRequest = (
    id: string | number,
    revisionId: number,
    expectedRevision: number,
): Promise<CoursePublicationStatus> =>
    client
        .post<CoursePublicationStatus>(
            `iarf-lms/v1/courses/${id}/publication-requests/${revisionId}/cancel`,
            { expected_revision: expectedRevision },
        )
        .then((res) => res.data);

export interface CoursePublicationWithdrawalResponse {
    success: boolean;
    status: 'draft';
    publication_state: 'draft';
    content_revision: number;
    published_revision: number;
}

export const withdrawCoursePublication = (
    id: string | number,
    expectedRevision: number,
): Promise<CoursePublicationWithdrawalResponse> =>
    client
        .post<CoursePublicationWithdrawalResponse>(
            `iarf-lms/v1/courses/${id}/publication/withdraw`,
            { expected_revision: expectedRevision },
        )
        .then((res) => res.data);

/** Discover failed/published requests too, even when no active candidate exists. */
export const getCurrentCoursePublication = (
    id: string | number,
    options?: { silent?: boolean; timeout?: number },
): Promise<CoursePublicationStatus> =>
    client
        .get<CoursePublicationStatus>(
            `iarf-lms/v1/courses/${id}/publication`,
            options?.silent
                ? silentRequestConfig(options.timeout ?? PUBLICATION_POLL_TIMEOUT_MS)
                : options?.timeout !== undefined
                  ? { timeout: options.timeout }
                  : undefined,
        )
        .then((res) => res.data);

export const getCoursePublicationRequest = (
    id: string | number,
    revisionId: string | number,
    options?: { silent?: boolean; timeout?: number },
): Promise<CoursePublicationStatus> =>
    client
        .get<CoursePublicationStatus>(
            `iarf-lms/v1/courses/${id}/publication-requests/${revisionId}`,
            options?.silent
                ? silentRequestConfig(options.timeout ?? PUBLICATION_POLL_TIMEOUT_MS)
                : options?.timeout !== undefined
                  ? { timeout: options.timeout }
                  : undefined,
        )
        .then((res) => res.data);

export const retryCourseSyncJob = (
    id: string | number,
    jobId: string | number,
): Promise<CoursePublicationStatus> =>
    client
        .post<CoursePublicationStatus>(`iarf-lms/v1/courses/${id}/sync-jobs/${jobId}/retry`)
        .then((res) => res.data);

export const getCourseMediaTracks = (
    id: string | number,
    options?: { silent?: boolean },
): Promise<CourseMediaTracksResponse> =>
    client
        .get<CourseMediaTracksResponse>(
            `iarf-lms/v1/courses/${id}/media-tracks`,
            options?.silent ? silentRequestConfig() : undefined,
        )
        .then((res) => res.data);

export const createCourseMediaTrack = (
    id: string | number,
    data: CourseMediaTrackWriteInput,
): Promise<CourseMediaTrackMutationResponse> =>
    client
        .post<CourseMediaTrackMutationResponse>(`iarf-lms/v1/courses/${id}/media-tracks`, data)
        .then((res) => res.data);

export const updateCourseMediaTrack = (
    id: string | number,
    trackId: string | number,
    data: Partial<CourseMediaTrackWriteInput>,
): Promise<CourseMediaTrackMutationResponse> =>
    client
        .put<CourseMediaTrackMutationResponse>(
            `iarf-lms/v1/courses/${id}/media-tracks/${trackId}`,
            data,
        )
        .then((res) => res.data);

export const deleteCourseMediaTrack = (
    id: string | number,
    trackId: string | number,
    expectedRevision: number,
): Promise<CourseMediaTrackMutationResponse> =>
    client
        .delete<CourseMediaTrackMutationResponse>(
            `iarf-lms/v1/courses/${id}/media-tracks/${trackId}`,
            { data: { expected_revision: expectedRevision } },
        )
        .then((res) => res.data);

export const uploadCourseMediaFile = (
    id: string | number,
    file: File,
    context: CourseMediaUploadContext,
    onProgress?: (percent: number) => void,
    signal?: AbortSignal,
): Promise<CourseMediaUploadResponse> => {
    const formData = new FormData();
    formData.append('file', file);
    Object.entries(context).forEach(([key, value]) => {
        if (value !== undefined && value !== null) formData.append(key, String(value));
    });
    return client
        .post<CourseMediaUploadResponse>(`iarf-lms/v1/courses/${id}/media-uploads/file`, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
            // Progress events and server-side reconciliation govern uploads; the
            // default API timeout would otherwise abort large files mid-flight.
            timeout: UPLOAD_REQUEST_TIMEOUT_MS,
            signal,
            onUploadProgress: (event) => {
                if (onProgress && event.total)
                    onProgress(Math.round((event.loaded * 100) / event.total));
            },
        })
        .then((res) => res.data);
};

export const replaceCourseSourceSubtitleRevision = (
    id: string | number,
    file: File,
    data: CourseSourceSubtitleRevisionInput,
    idempotencyKey: string,
    onProgress?: (percent: number) => void,
): Promise<CourseSourceSubtitleRevisionResponse> => {
    const formData = new FormData();
    formData.append('subtitle_file', file);
    Object.entries(data).forEach(([key, value]) => formData.append(key, String(value)));
    return client
        .post<CourseSourceSubtitleRevisionResponse>(
            `iarf-lms/v1/courses/${id}/source-subtitle-revision`,
            formData,
            {
                headers: {
                    'Content-Type': 'multipart/form-data',
                    'Idempotency-Key': idempotencyKey,
                },
                // Same rationale as media uploads: progress + idempotent
                // reconciliation govern; never abort via the default API timeout.
                timeout: UPLOAD_REQUEST_TIMEOUT_MS,
                onUploadProgress: (event) => {
                    if (onProgress && event.total)
                        onProgress(Math.round((event.loaded * 100) / event.total));
                },
            },
        )
        .then((res) => res.data);
};

export const startCourseMediaDriveUpload = (
    id: string | number,
    data: CourseMediaUploadContext & {
        file_name: string;
        file_type: string;
        file_size: number;
        expected_sha256?: string;
    },
): Promise<CourseMediaUploadResponse> =>
    client
        .post<CourseMediaUploadResponse>(
            `iarf-lms/v1/courses/${id}/media-uploads/google-drive`,
            data,
            { timeout: PROVIDER_MEDIA_TIMEOUT_MS },
        )
        .then((res) => res.data);

export const completeCourseMediaDriveUpload = (
    id: string | number,
    data: CourseMediaUploadContext & {
        library_version_id: number;
        gdrive_id: string;
        expected_sha256?: string;
        file_size?: number;
    },
): Promise<CourseMediaUploadResponse> =>
    client
        .post<CourseMediaUploadResponse>(
            `iarf-lms/v1/courses/${id}/media-uploads/google-drive/complete`,
            data,
            { timeout: PROVIDER_MEDIA_TIMEOUT_MS },
        )
        .then((res) => res.data);

export interface CourseMediaDriveAdoptionInput extends CourseMediaUploadContext {
    gdrive_id: string;
}

export const adoptCourseMediaDriveFile = (
    id: string | number,
    data: CourseMediaDriveAdoptionInput,
): Promise<CourseMediaUploadResponse> =>
    client
        .post<CourseMediaUploadResponse>(
            `iarf-lms/v1/courses/${id}/media-uploads/google-drive/adopt`,
            data,
            { timeout: PROVIDER_MEDIA_TIMEOUT_MS },
        )
        .then((res) => res.data);

export const startCourseMediaYoutubeUpload = (
    id: string | number,
    data: CourseMediaUploadContext & {
        title: string;
        description?: string;
        privacy_status?: 'public' | 'private' | 'unlisted';
        file_name?: string;
        file_type?: string;
        file_size?: number;
        expected_sha256?: string;
    },
): Promise<CourseMediaUploadResponse> =>
    client
        .post<CourseMediaUploadResponse>(`iarf-lms/v1/courses/${id}/media-uploads/youtube`, data, {
            timeout: PROVIDER_MEDIA_TIMEOUT_MS,
        })
        .then((res) => res.data);

export const linkCourseMediaYoutube = (
    id: string | number,
    data: CourseMediaUploadContext & { provider_ref: string; title?: string },
): Promise<CourseMediaUploadResponse> =>
    client
        .post<CourseMediaUploadResponse>(
            `iarf-lms/v1/courses/${id}/media-uploads/youtube/link`,
            data,
            { timeout: PROVIDER_MEDIA_TIMEOUT_MS },
        )
        .then((res) => res.data);

export const claimCourseMediaYoutubeUpload = (
    id: string | number,
    data: CourseMediaUploadContext & { library_version_id: number; provider_ref: string },
): Promise<CourseMediaUploadResponse> =>
    client
        .post<CourseMediaUploadResponse>(
            `iarf-lms/v1/courses/${id}/media-uploads/youtube/claim`,
            data,
            { timeout: PROVIDER_MEDIA_TIMEOUT_MS },
        )
        .then((res) => res.data);

export const enrollCourse = (id: string | number): Promise<CourseEnrollmentActionResponse> =>
    client
        .post<CourseEnrollmentActionResponse>(`iarf-lms/v1/courses/${id}/enroll`)
        .then((res) => res.data);

export const leaveCourse = (id: string | number): Promise<CourseEnrollmentActionResponse> =>
    client
        .post<CourseEnrollmentActionResponse>(`iarf-lms/v1/courses/${id}/leave`)
        .then((res) => res.data);

export const updateCourseProgress = (
    id: string | number,
    data: { syllabus_id: number; completed: boolean },
): Promise<CourseProgressResponse> =>
    client
        .post<CourseProgressResponse>(`iarf-lms/v1/courses/${id}/progress`, data)
        .then((res) => res.data);

export const createCourse = (
    data: CourseWriteInput & { title: string },
): Promise<CourseCreateResponse> =>
    client.post<CourseCreateResponse>('iarf-lms/v1/courses', data).then((res) => res.data);

export const updateCourse = (
    id: string | number,
    data: CourseWriteInput & { expected_revision: number },
): Promise<CourseWriteResponse> =>
    client.put<CourseWriteResponse>(`iarf-lms/v1/courses/${id}`, data).then((res) => res.data);

export const deleteCourse = (id: string | number): Promise<LmsSuccessResponse> =>
    client.delete<LmsSuccessResponse>(`iarf-lms/v1/courses/${id}`).then((res) => res.data);

export interface ImportableCoursePage {
    items: ImportableCourse[];
    total: number;
    totalPages: number;
}

/** One page of the Library courses this author may import, searched on the server. */
export const getImportableCourses = (
    query: { search?: string; page?: number; perPage?: number } = {},
): Promise<ImportableCoursePage> =>
    client
        .get<ImportableCourse[]>('iarf-lms/v1/import/candidates', {
            params: {
                ...(query.search ? { search: query.search } : {}),
                page: query.page ?? 1,
                per_page: query.perPage ?? 20,
            },
        })
        .then((res) => ({
            items: res.data,
            total: Number(res.headers['x-wp-total']) || 0,
            totalPages: Number(res.headers['x-wp-totalpages']) || 0,
        }));

export const importCourse = (libraryItemId: number | string): Promise<ImportCourseResponse> =>
    client
        .post<ImportCourseResponse>('iarf-lms/v1/import/execute', {
            library_item_id: libraryItemId,
        })
        .then((res) => res.data);

/**
 * @param interfaceLanguage The page's interface language, so the catalogue header
 *     can be served in it; REST reads carry no language prefix.
 */
export const getLmsSettings = (
    inspectPartnerLearning = false,
    interfaceLanguage = '',
): Promise<LmsSettings> => {
    const { path, params } = lmsSettingsRead(interfaceLanguage);
    return read<LmsSettings>({
        path,
        params: inspectPartnerLearning ? { inspect_partner_learning: '1', ...params } : params,
    });
};

export const updateLmsSettings = (data: LmsSettingsUpdate): Promise<LmsSuccessResponse> =>
    client.post<LmsSuccessResponse>('iarf-lms/v1/settings', data).then((res) => res.data);

export const getPartnerLearning = (): Promise<PartnerLearningCatalogue> =>
    client.get<PartnerLearningCatalogue>('iarf-lms/v1/partner-learning').then((res) => res.data);

export const getLmsInstructors = (): Promise<LmsInstructor[]> =>
    client.get<LmsInstructor[]>('iarf-lms/v1/admin/instructors').then((res) => res.data);

export const addLmsInstructor = (userId: number, reason?: string): Promise<LmsSuccessResponse> =>
    client
        .post<LmsSuccessResponse>('iarf-lms/v1/admin/instructors', {
            user_id: userId,
            ...(reason ? { reason } : {}),
        })
        .then((res) => res.data);

export const removeLmsInstructor = (userId: number, reason?: string): Promise<LmsSuccessResponse> =>
    client
        .delete<LmsSuccessResponse>(
            `iarf-lms/v1/admin/instructors/${userId}`,
            reason ? { data: { reason } } : undefined,
        )
        .then((res) => res.data);

export const getLmsInstructorCandidates = (search = ''): Promise<LmsInstructor[]> =>
    client
        .get<LmsInstructor[]>('iarf-lms/v1/admin/instructor-candidates', {
            params: { search: search || undefined, per_page: 50 },
        })
        .then((res) => res.data);

export const updateCourseSyllabus = (
    id: number | string,
    data: CourseSyllabusReplacementInput & { expected_revision: number },
): Promise<CourseSyllabusSaveResponse> =>
    client
        .post<CourseSyllabusSaveResponse>(`iarf-lms/v1/courses/${id}/syllabus`, data)
        .then((res) => res.data);

export const previewCourseSyllabus = (
    id: number | string,
    data: CourseSyllabusReplacementInput,
): Promise<CourseSyllabusPreviewResponse> =>
    client
        .post<CourseSyllabusPreviewResponse>(`iarf-lms/v1/courses/${id}/syllabus/preview`, data)
        .then((res) => res.data);

export const getCourseEnrollments = (id: number | string): Promise<CourseEnrollment[]> =>
    client.get<CourseEnrollment[]>(`iarf-lms/v1/courses/${id}/enrollments`).then((res) => res.data);

/** Adds up to 100 members to a course. Each is answered on their own. */
export const addCourseParticipants = (
    courseId: number | string,
    userIds: number[],
): Promise<PeopleAnswer> =>
    client
        .post<PeopleAnswer>(`iarf-lms/v1/courses/${courseId}/management/enrollments`, {
            user_ids: userIds,
        })
        .then((res) => res.data);

export const updateCourseEnrollment = (
    courseId: number | string,
    userId: number | string,
    status: CourseEnrollmentStatus,
): Promise<boolean> =>
    client
        .post<boolean>(`iarf-lms/v1/courses/${courseId}/enrollments/${userId}`, { status })
        .then((res) => res.data);

export const searchLibraryAuthors = (
    search: string,
    courseId?: number | string,
): Promise<LibraryAuthorSearchResult[]> =>
    client
        .get<LibraryAuthorSearchResult[]>('iarf-lms/v1/library/authors', {
            params: { search, course_id: courseId },
        })
        .then((res) => res.data);

export interface NetworkAuthorCandidate {
    network_user_id: number;
    display_name: string;
    library_author_id: number | null;
    mapping_status: 'linked' | 'unlinked' | 'conflict';
    match_basis: 'display_name';
}

export interface AuthorIdentityDiscovery {
    authors: LibraryAuthorSearchResult[];
    network_candidates: NetworkAuthorCandidate[];
}

export interface EnsuredLibraryAuthor {
    created: boolean;
    identity: { library_author_id: number; network_user_id: number; linked: true };
    author: {
        id: number;
        name: string;
        author_type: 'network';
        entity_type: 'person';
        network_user_id: number;
    };
}

export const discoverLibraryAuthors = (
    search: string,
    courseId?: string | number,
): Promise<AuthorIdentityDiscovery> =>
    client
        .get<AuthorIdentityDiscovery>('iarf-lms/v1/library/authors', {
            params: { search, course_id: courseId || 0, include_network_candidates: true },
        })
        .then((res) => res.data);

export const ensureNetworkAuthor = (
    userId: number,
    courseId?: string | number,
): Promise<EnsuredLibraryAuthor> =>
    client
        .post<EnsuredLibraryAuthor>(`iarf-lms/v1/library/authors/ensure-network-user/${userId}`, {
            course_id: courseId || 0,
        })
        .then((res) => res.data);

export const saveLibraryAuthor = (data: LibraryAuthorDraft): Promise<LibraryAuthorSaveResponse> =>
    client
        .post<LibraryAuthorSaveResponse>('iarf-lms/v1/library/authors', data)
        .then((res) => res.data);

export const getCourseActivity = (
    id: number | string,
    params?: CourseActivityParams,
): Promise<CourseActivityPage> =>
    client.get<Activity[]>(`iarf-lms/v1/courses/${id}/activity`, { params }).then((res) => ({
        activities: res.data,
        has_more: res.headers['x-iarf-has-more'] === 'true',
    }));

// ---------------------------------------------------------------------------
// Read-only course draft preview access.
//
// getCourse itself is owned by the parent (CourseContext view option); these
// helpers never alter it. Draft reads travel as the ordinary course route
// with ?view=working_draft and require sign-in to a manager or actively
// granted account. Grant management is manager-only.
// ---------------------------------------------------------------------------

export const COURSE_DRAFT_PREVIEW_VIEW_PARAM = 'working_draft' as const;

export const buildCourseDraftPreviewUrl = (courseId: number | string): string => {
    const base =
        typeof window !== 'undefined' && window.location
            ? `${window.location.origin}/courses/${courseId}`
            : `/courses/${courseId}`;
    return `${base}?view=${COURSE_DRAFT_PREVIEW_VIEW_PARAM}`;
};

export const fetchCourseDraftPreview = <T = Course>(id: number | string): Promise<T> =>
    client
        .get<T>(`iarf-lms/v1/courses/${id}`, {
            params: { view: COURSE_DRAFT_PREVIEW_VIEW_PARAM },
        })
        .then((res) => res.data);

export const listCoursePreviewAccess = (
    courseId: number | string,
): Promise<CoursePreviewAccessListResponse> =>
    client
        .get<CoursePreviewAccessListResponse>(`iarf-lms/v1/courses/${courseId}/preview-access`)
        .then((res) => res.data);

export const grantCoursePreviewAccess = (
    courseId: number | string,
    userId: number,
    durationDays: CoursePreviewDurationDays = 7,
): Promise<CoursePreviewGrantResponse> =>
    client
        .post<CoursePreviewGrantResponse>(`iarf-lms/v1/courses/${courseId}/preview-access`, {
            user_id: userId,
            duration_days: durationDays,
        })
        .then((res) => res.data);

export const revokeCoursePreviewAccess = (
    courseId: number | string,
    userId: number,
): Promise<{ success: boolean; course_id: number; user_id: number }> =>
    client
        .delete<{ success: boolean; course_id: number; user_id: number }>(
            `iarf-lms/v1/courses/${courseId}/preview-access/${userId}`,
        )
        .then((res) => res.data);

// ---------------------------------------------------------------------------
// Links that open a session or a whole course without signing in.
// ---------------------------------------------------------------------------

export const listCourseShareLinks = (courseId: number): Promise<CourseShareLink[]> =>
    client
        .get<CourseShareLink[]>(`iarf-lms/v1/courses/${courseId}/share-links`)
        .then((res) => res.data);

export const createCourseShareLink = (
    courseId: number,
    link: { unit_id: number; days: number; include_live: boolean; note: string },
): Promise<CourseShareLink> =>
    client
        .post<CourseShareLink>(`iarf-lms/v1/courses/${courseId}/share-links`, link)
        .then((res) => res.data);

export const endCourseShareLink = (courseId: number, linkId: number): Promise<{ id: number }> =>
    client
        .delete<{ id: number }>(`iarf-lms/v1/courses/${courseId}/share-links/${linkId}`)
        .then((res) => res.data);

/**
 * Open a link in this browser. Sent without the page's nonce: opening a link needs no account,
 * and a page that has been open for a day would carry one the server no longer accepts.
 */
export const openCourseShareLink = async (
    token: string,
): Promise<'opened' | 'closed' | 'failed'> => {
    try {
        const root = window.IARF_Settings?.root || '/wp-json/';
        const response = await fetch(`${root}iarf-lms/v1/share-links/open`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ token }),
            signal: AbortSignal.timeout(20_000),
        });
        if (response.ok) return 'opened';
        // 400: what arrived is not a token at all, so asking again would not help.
        return response.status === 404 || response.status === 400 ? 'closed' : 'failed';
    } catch {
        return 'failed';
    }
};
