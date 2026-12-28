export interface Theme {
    slug: string;
    label: string;
    color?: string;
    description?: string;
}

export type GroupPageType = 'standard' | 'heading' | 'link';
export type GroupPageStatus = 'publish' | 'draft' | 'trash';

export interface GroupNavigationItem {
    id?: number;
    slug: string;
    name: string;
    parent_id?: number;
    is_native: boolean;
    link: string;
    code_mode?: boolean;
    page_type?: GroupPageType;
    /** Set on a native tab an administrator renamed. The manage screen saves back only these names. */
    renamed?: boolean;
}

export interface GroupPage extends GroupNavigationItem {
    id: number;
    title: string;
    can_manage?: boolean;
    raw_content?: string;
    custom_link?: string;
    navigation_slug?: string;
    status: GroupPageStatus;
    expected_revision: string | number;
    modified_at?: string;
    render_mode?: 'sanitized_html' | 'sandboxed_html';
    rendered?: string;
    sandbox_document?: string;
    assets?: {
        css?: Array<{ id: string | number; src: string }>;
        js?: Array<{ id: string | number; src?: string; inline?: string }>;
    };
}

export interface User {
    id: number;
    name: string;
    email?: string;
    avatar?: string | { thumb?: string; full?: string };
    slug?: string;
    mention_name?: string;
    user_id?: number;
    user_nicename?: string;
    avatar_urls?: { thumb?: string; full?: string };
    user_avatars?: { thumb?: string; full?: string };
    registered?: string;
    extended?: {
        chapter?: string;
        organization?: string;
        role?: string;
    };
}

export interface ActivityAttachment {
    id?: number | string;
    attachment_id?: number;
    url: string;
    original_url?: string;
    viewer_url?: string;
    download_url?: string;
    card_url?: string;
    thumbnail?: string | null;
    type: string;
    media_kind?: 'photo' | 'diagram' | 'file';
    name?: string;
    filename?: string;
    alt_text?: string;
    caption?: string;
    width?: number;
    height?: number;
    aspect_ratio?: number | null;
}

export interface ActivityPostPoll {
    question: string;
    options: string[];
    is_anonymous: boolean;
    is_multiple: boolean;
    max_choices: number;
    allow_vote_change: boolean;
}

export interface ActivityPostPayload {
    content: string;
    tags: string[];
    title?: string;
    iarf_topic_title?: string;
    theme?: string;
    component?: string;
    type?: string;
    postTypeTag?: string;
    notification_subject?: string;
    notification_audience?: {
        mode: 'normal' | 'only' | 'except';
        user_ids: number[];
    };
    poll?: ActivityPostPoll;
    attachments?: ActivityAttachment[];
    /** Sent as the Idempotency-Key header, so a repeated send of the same post is not published twice. */
    idempotencyKey?: string;
}

export interface Activity {
    id: number;
    user_id: number;
    name?: string;
    user_name?: string;
    author_name?: string;
    user_nicename?: string;
    user_avatar?: { full?: string; thumb?: string };
    type: string;
    action: string;
    content: { rendered: string } | string;
    content_translation?: {
        status: 'active' | 'unavailable' | 'stale';
        language: string;
        source_language: string;
        html?: string;
        title?: string;
        active_revision: number;
        reason?: string;
        /** A signed-in reader may suggest a correction on this translation (contract 7.6). */
        suggestible?: boolean;
    };
    date: string;
    date_recorded?: string;
    iarf_created_at?: string;
    title?: { rendered?: string } | string;
    iarf_topic_title?: string;
    iarf_activity_tags?: string[];
    iarf_theme?: string;
    /** Whether the viewer may move this activity or reply, as the move route decides. */
    iarf_can_move?: boolean;
    iarf_attachments?: ActivityAttachment[];
    iarf_poll_id?: number;
    link?: string;
    hide_sitewide?: boolean;
    favorite_count?: number;
    comment_count?: number;
    favorited?: boolean;
    favoriters_preview?: ActivityFavoriterPreview[];
    comments?: Activity[];
    /** The original of an activity_share, when the reader may see it. */
    shared_activity?: Activity | Activity[];
    group_slug?: string;
    /** Plain text, for headlines; groups component only. */
    group_name?: string;
    component?: string;
    item_id?: number;
    primary_item_id?: number;
    secondary_item_id?: number;
    is_subscribed?: boolean;
    is_notify_all?: boolean;
    reply_context?: { id: number; name: string; snippet?: string } | null;
}

export interface Group {
    id: number;
    creator_id?: number;
    name: string;
    slug: string;
    description?: { rendered: string; raw?: string } | string;
    status: string;
    avatar_urls?: { full: string; thumb: string };
    total_member_count?: number;
    group_types_display?: string[];
    is_archived?: boolean;
    is_subgroup?: boolean;
    parent_group?: {
        id: number;
        name: string;
        slug: string;
        status?: string;
        avatar?: string;
        total_member_count?: number;
    } | null;
    parent_groups?: Array<{
        id: number;
        name: string;
        slug: string;
        status?: string;
        avatar?: string;
        total_member_count?: number;
    }>;
    parent_count?: number;
    subgroups?: Array<{
        id: number;
        name: string;
        slug: string;
        status?: string;
        avatar?: string;
        total_member_count?: number;
    }>;
    subgroup_count?: number;
    membership_counts?: {
        direct: number;
        inherited: number;
        total: number;
    };
    last_activity_gmt?: string | null;
    user_status?: {
        is_member: boolean;
        is_admin: boolean;
        is_mod: boolean;
        is_banned: boolean;
        is_pending: boolean;
        is_invited: boolean;
        is_inherited_member?: boolean;
    };
    iarf_settings?: {
        forum_themes?: Theme[];
    };
    nav_items?: GroupNavigationItem[];
}

export interface ActivityFavoriterPreview {
    id: number;
    name: string;
    avatar: string;
}

export interface CourseMaterial {
    id: number;
    syllabus_id?: number;
    context?: string;
    title: string;
    description?: string;
    url?: string;
    download_url?: string;
    download_available?: boolean;
    /** For a visitor with a share link: a Library work only members may open. */
    members_only?: boolean;
    reader_url?: string;
    reader_format?: 'pdf' | 'epub';
    reading_starts?: import('../features/lms/utils/courseResourcesApi').ResourceReadingStart[];
    reading_start_label?: string;
    reading_start_status?: 'whole_document' | 'assigned' | 'needs_review';
    original_filename?: string;
    custom_title?: string;
    sort_order?: number;
    library_item_id?: number;
    library_sync_mode?: 'owned' | 'linked';
    contributors?: CourseContributor[];
    organisers?: CourseContributor[];
    requested_language?: string;
    resolved_language?: string;
    fallback_used?: boolean;
    localization_status?: CourseLocalizationStatus;
    document_options?: import('../features/lms/utils/resourceDocumentTranslations').ResourceDocumentOption[];
    document_choices?: import('../features/lms/utils/resourceDocumentTranslations').LearnerDocumentChoice[];
    selected_document_item_id?: number | null;
    document_requested_language?: string;
    document_resolved_languages?: string[];
    document_fallback_used?: boolean;
    document_selection_reason?: string;
    document_coverage?: string[];
    legacy_translated_documents?: Array<{
        track_id: number;
        language_code: string;
        readiness_status: string;
        review_note: string;
    }>;
}

export type RecordingPlan = 'unspecified' | 'planned' | 'not_planned';
export type SessionRecordingPlan = 'inherit' | 'planned' | 'not_planned';

export interface CourseSyllabusItem {
    id: number;
    /** Self-paced progression (P10): why a learner cannot open this unit yet; slots follow their unit. */
    lock?: import('../features/lms/utils/unitProgression.ts').UnitLock | null;
    course_id?: number;
    parent_id?: number;
    slug?: string;
    title: string;
    image_attachment_id?: number;
    image_url?: string;
    image_original_url?: string;
    image_srcset?: string;
    image_sizes?: string;
    image_width?: number;
    image_height?: number;
    image_alt?: string;
    image_position?: { x: number; y: number };
    image_fit?: 'contain' | 'cover' | null;
    /** The session's own header layout (868); null takes the course's. Time slots carry their session's. */
    header_layout?: 'immersive' | 'split' | null;
    description?: string;
    sort_order?: number;
    start_date?: string | null;
    start_time?: string | null;
    start_time_local?: string | null;
    end_time?: string | null;
    duration?: number;
    duration_minutes?: number;
    permalink?: string;
    zoom_mode?: 'none' | 'generated' | 'manual';
    generate_zoom?: boolean;
    zoom_meeting_id?: string | number;
    zoom_join_url?: string;
    zoom_passcode?: string;
    manual_zoom_url?: string;
    manual_zoom_passcode?: string;
    recording_url?: string;
    /**
     * Set by the server on a session whose recording this reader may not open: true when a released
     * recording exists. No address, provider, title or track is given with it.
     */
    recording_released?: boolean;
    recording_plan?: SessionRecordingPlan;
    effective_recording_plan?: RecordingPlan;
    recording_plan_source?: 'course' | 'session' | 'occurrence';
    calendar_event_id?: number;
    publish_to_calendar?: boolean;
    notify_changes?: boolean;
    library_item_id?: number;
    library_sync_mode?: 'owned' | 'linked';
    original_filename?: string;
    subtitle_filename?: string;
    media_tracks?: CourseMediaTrack[];
    contributors?: CourseContributor[];
    organisers?: CourseContributor[];
    effective_contributors?: CourseContributor[];
    has_explicit_contributors?: boolean;
    attachments?: CourseMaterial[];
    occurrences?: CourseSyllabusItem[];
    requested_language?: string;
    resolved_language?: string;
    fallback_used?: boolean;
    localization_status?: CourseLocalizationStatus;
}

export interface CourseUpcomingSession {
    session_id: number;
    occurrence_id?: number;
    title: string;
    start_date?: string;
    start_time: string;
    duration_minutes?: number;
}

export interface CourseHeroImage {
    attachment_id: number;
    url: string;
    original_url: string;
    srcset: string;
    sizes: string;
    width: number;
    height: number;
    alt: string;
    position: { x: number; y: number };
    image_fit?: 'contain' | 'cover' | null;
    /** The hero session's own header layout (868), or null for the course's. */
    header_layout?: 'immersive' | 'split' | null;
    source: 'item' | 'session';
    session_id: number;
    session_title: string;
    phase: 'fixed' | 'current' | 'upcoming';
    changes_at: string | null;
}

/** One text of a unit as the course read lists it: titles and counts, never a body. */
export interface CourseTextEntry {
    id: number;
    syllabus_id: number;
    title: string;
    sort_order: number;
    reading_minutes: number;
    word_count: number;
}

export interface CourseStructure {
    /** In unit order, then the unit's own order. Empty when the course has no texts. */
    pages: CourseTextEntry[];
    /** Managers only: texts whose unit is gone. */
    detached_pages?: Array<{ id: number; title: string }>;
    /**
     * Headings over runs of units (lessons plan, section 3 rule 1), present once the course has
     * sections: in the order of their first unit, each with its units in course order, so no
     * reader applies the "unit before it" rule. On a published read the title and description
     * are in the reader's language where a translation is ready.
     */
    sections?: CourseSection[];
    /** Units the author marked "no live meeting" (rule 3). */
    no_meeting?: number[];
    /** Release dates of units in a course whose units open on dates (P10), ISO 8601 UTC. */
    available_at?: Array<{ syllabus_id: number; at: string | null }>;
    /** Managers only: sections with no units, shown nowhere to learners. */
    empty_sections?: Array<{ id: number; title: string; description: string }>;
}

export interface CourseSection {
    id: number;
    title: string;
    description: string;
    unit_ids: number[];
    /** Working reads only: a reorder left the section in two runs, so its heading shows twice. */
    split?: boolean;
}

export interface CourseTextOutlineEntry {
    id: string;
    level: 2 | 3 | 4;
    text: string;
}

/** `GET /iarf-lms/v1/courses/{id}/pages/{page_id}`. `body: null` is withheld (a teaser), `''` an empty text. */
export interface CourseText {
    id: number;
    syllabus_id: number;
    title: string;
    language: string;
    source_language: string;
    fallback: boolean;
    body: string | null;
    body_hash: string | null;
    word_count: number;
    reading_minutes: number;
    outline: CourseTextOutlineEntry[];
    state: 'draft' | 'published';
    differs_from_published: boolean | null;
    updated_at: string;
}

/** Why the site refuses a reader, in its own words, and where to go about it. */
export interface CourseRefusal {
    message: string;
    /** An http or https address; empty or absent when there is none. */
    link?: string | null;
}

export interface Course {
    recording_plan?: RecordingPlan;
    id: number;
    slug: string;
    permalink?: string;
    title: string;
    description: string;
    type: 'live' | 'cohort' | 'self-paced' | 'webinar' | 'series' | 'event';
    status: 'draft' | 'published' | 'archived';
    instructor_id: number;
    instructor?: {
        id: number;
        name: string;
        avatar?: string;
        bio?: string;
        full_bio?: string;
        slug?: string;
    };
    instructor_name_override?: string;
    instructor_bio_override?: string;
    manager_user_id?: number;
    manager?: { id: number; name: string; avatar?: string } | null;
    is_manager?: boolean;
    contributors?: CourseContributor[];
    organisers?: CourseContributor[];
    access_mode: 'enrollment' | 'members' | 'public';
    show_in_library?: boolean | number;
    public_preview?: boolean | number;
    requires_enrollment?: boolean | number;
    image_url?: string;
    cover_mode?: 'fixed' | 'schedule';
    header_layout?: 'immersive' | 'split';
    header_image_fit?: 'contain' | 'cover';
    hero_image?: CourseHeroImage;
    image_position?: { x: number; y: number };
    image_attachment_id?: number;
    image_thumbnail_path?: string;
    image_original_url?: string;
    image_srcset?: string;
    image_sizes?: string;
    image_width?: number;
    image_height?: number;
    image_alt?: string;
    catalogue_image_url?: string;
    catalogue_image_uses_cover?: boolean;
    catalogue_image_position?: { x: number; y: number };
    catalogue_image_attachment_id?: number;
    catalogue_image_thumbnail_path?: string;
    catalogue_image_original_url?: string;
    catalogue_image_srcset?: string;
    catalogue_image_sizes?: string;
    catalogue_image_width?: number;
    catalogue_image_height?: number;
    catalogue_image_alt?: string;
    instructor_image_override?: string;
    instructor_image_attachment_id?: number;
    instructor_photo_path?: string;
    library_item_id?: number;
    library_sync_mode?: 'owned' | 'linked';
    library_sync_error?: string;
    source_language?: string;
    requested_language?: string;
    resolved_language?: string;
    fallback_used?: boolean;
    /** Public language-prefixed overview URLs keyed by prefix language. */
    equivalents?: Record<string, string>;
    /** Canonical unprefixed overview URL. */
    bare_url?: string;
    content_revision?: number;
    /** The editable syllabus's token (editors only): sent with a plan save to refuse a stale form. */
    syllabus_revision?: string;
    /** The sections token (editors only): sent with the plan and structure saves to refuse a stale outline. */
    structure_revision?: string;
    published_revision?: number | null;
    candidate_revision_id?: number | null;
    active_publication_revision_id?: number | null;
    publication_state?: 'draft' | 'candidate' | 'published' | 'sync_failed';
    sync_state?: string | { status?: string; message?: string; pending_jobs?: number };
    available_languages?: Array<CourseLanguageAvailability | string>;
    localizations?: CourseLocalization[];
    media_tracks?: CourseMediaTrack[];
    source_subtitle_revisions?: CourseSourceSubtitleRevisionContext[];
    syllabus?: CourseSyllabusItem[];
    /** Beside the syllabus, never inside an item (lessons plan 6.6). */
    structure?: CourseStructure;
    course_materials?: CourseMaterial[];
    user_progress?: number[];
    is_enrolled?: boolean;
    is_instructor?: boolean;
    timezone?: string;
    content_locking?: boolean;
    /** How a self-paced course's units open (P10); always "all" on other course types. */
    units_open?: import('../features/lms/utils/unitProgression.ts').UnitsOpen;
    /** The learner's place in the course, from the server's lock rule (P10). */
    progression?: import('../features/lms/utils/unitProgression.ts').CourseProgression;
    enable_reminders?: boolean | number;
    hour_before_reminder?: boolean | number;
    notify_participants?: boolean | number;
    enrollment_count?: number;
    max_enrollment?: number;
    is_full?: boolean;
    is_completed?: boolean | number;
    catalogue_group?: 'current' | 'past';
    catalogue_group_override?: 'auto' | 'current' | 'past';
    first_session_date?: string;
    last_session_date?: string;
    next_session_date?: string;
    first_session_time?: string;
    last_session_time?: string;
    next_session_time?: string;
    next_session_id?: number;
    next_session_title?: string;
    next_session_duration_minutes?: number;
    upcoming_sessions?: CourseUpcomingSession[];
    // Read-only draft preview (working_draft view). Set by the server only for
    // explicitly authorized preview reads; never sent on writes.
    is_draft_preview?: boolean;
    read_only_preview?: boolean;
    /** What a link opens for this visitor, and until when. Absent for everyone else. */
    share_access?: {
        whole: string | null;
        units: Array<{ id: number; expires_at: string }>;
    };
    created_at?: string;
    feature_flags?: {
        localized_public_reads?: boolean;
        localization_editor?: boolean;
        async_publication?: boolean;
        course_structure?: boolean;
        course_staff?: boolean;
        learning_profiles?: boolean;
        learning_events?: boolean;
        learning_rollups?: boolean;
        management_workspace?: boolean;
        assessments?: boolean;
        assessment_placements?: boolean;
        learner_course_work?: boolean;
        assignments?: boolean;
        completion_engine?: boolean;
        certificates?: boolean;
        /** Opens and plays are counted (docs/AUDIENCE_STATISTICS.md). */
        audience?: boolean;
    };
    capabilities?: {
        can_view_overview: boolean;
        can_view_content: boolean;
        /** Absent from older payloads; then reading follows can_join_discussion. */
        can_read_discussion?: boolean;
        can_join_discussion: boolean;
        can_view_participants: boolean;
        can_manage_notifications: boolean;
        can_track_progress: boolean;
        can_manage_course: boolean;
        can_manage_course_staff?: boolean;
        can_manage_assessments?: boolean;
        can_view_learning_analytics?: boolean;
        can_view_participant_identity?: boolean;
        can_grade_assessments?: boolean;
        can_take_register?: boolean;
        can_add_participants?: boolean;
        can_manage_completion_rules?: boolean;
        can_manage_certificates?: boolean;
        can_export_learning_data?: boolean;
        can_approve_translations?: boolean;
        can_publish_course?: boolean;
        can_translate?: boolean;
        can_submit_review?: boolean;
        can_approve?: boolean;
        can_publish?: boolean;
        can_edit_source_subtitles?: boolean;
        can_preview_draft?: boolean;
        can_manage_preview_access?: boolean;
        /** What this person may share with people who do not sign in; absent when switched off. */
        share_links?: { whole: boolean; units: number[]; live: boolean; manage: boolean };
        source_subtitle_invites_available?: boolean;
        source_subtitle_target_languages?: string[];
        assigned_translation_languages?: string[];
        translation_access?: Record<
            string,
            {
                read?: boolean;
                can_translate?: boolean;
                can_submit_review?: boolean;
                can_approve?: boolean;
                editable?: string[] | 'all';
                submittable?: string[] | 'all';
                approvable?: string[] | 'all';
            }
        >;
        can_enroll: boolean;
        can_leave?: boolean;
        /** The site's reason for refusing an enrolment; null or absent when it refuses none. */
        enrol_refusal?: CourseRefusal | null;
        /** The site's reason for closing the content; null or absent when it closes none. */
        view_refusal?: CourseRefusal | null;
        login_required_for_content: boolean;
        login_required_for_discussion: boolean;
        account_approval_required: boolean;
    };
}

// ---------------------------------------------------------------------------
// Read-only course draft preview access (distinct from staff/translation).
// Grants name approved Network accounts only, expire (1/7/30 days, default
// 7), and are revocable. A grant never confers edit, publish, translation,
// analytics, participants, discussion, enrollment, progress, subtitle, or
// media-write ability.
// ---------------------------------------------------------------------------

export type CoursePreviewGrantStatus = 'active' | 'expired' | 'revoked';

export interface CoursePreviewGrant {
    course_id: number;
    user_id: number;
    display_name: string;
    granted_by: number;
    created_at: string;
    expires_at: string;
    revoked_at: string | null;
    status: CoursePreviewGrantStatus;
}

export interface CoursePreviewAccessListResponse {
    course_id: number;
    grants: CoursePreviewGrant[];
}

export interface CoursePreviewGrantResponse {
    grant: CoursePreviewGrant;
}

export type CoursePreviewDurationDays = 1 | 7 | 30;

/** A link that opens a session, or the whole course (unit_id 0), without signing in. */
export interface CourseShareLink {
    id: number;
    token: string;
    unit_id: number;
    include_live: boolean;
    note: string;
    created_by: string;
    own: boolean;
    /** False when its maker may no longer share this: the link has stopped. */
    works: boolean;
    created_at: string;
    expires_at: string;
    open_count: number;
    last_opened_at: string | null;
}

export const COURSE_DRAFT_PREVIEW_VIEW = 'working_draft' as const;

export interface ContentLanguage {
    code?: string;
    language_code?: string;
    language?: string;
    english_name?: string;
    native_name?: string;
    label?: string;
    direction?: 'ltr' | 'rtl';
    text_direction?: 'ltr' | 'rtl';
    enabled?: boolean;
    is_default?: boolean;
    youtube_code?: string;
    sort_order?: number;
}

export type CourseDeliveryLevel = 'text' | 'subtitled' | 'dubbed';
export type CourseLocalizationStatus = 'draft' | 'in_review' | 'approved' | 'published';
export type CourseLocalizationEntityType = 'course' | 'syllabus' | 'attachment';

export interface CourseLanguageAvailability {
    language?: string;
    language_code?: string;
    delivery_level?: CourseDeliveryLevel;
    available_delivery_level?: CourseDeliveryLevel;
    status?: CourseLocalizationStatus;
    completion?: number;
    completion_percent?: number;
    translator_user_id?: number;
    reviewer_user_id?: number;
    source?: boolean;
    text?: boolean;
    subtitles?: boolean | string[];
    audio?: boolean | string[];
    has_translated_session?: boolean;
    translated_session_count?: number;
    learner_ready_session_count?: number;
    source_recording_count?: number;
    translated_recording_count?: number;
    carried_forward?: boolean;
    working_status?: CourseLocalizationStatus | null;
    working_completion_percent?: number | null;
}

export interface CourseLocalization {
    id?: number;
    course_id?: number;
    entity_type: CourseLocalizationEntityType;
    entity_id: number;
    language?: string;
    language_code?: string;
    title?: string;
    description?: string;
    status?: CourseLocalizationStatus;
    workflow_status?: CourseLocalizationStatus;
    is_stale?: boolean;
    source_hash?: string;
    revision?: number;
    review_notes?: string;
    provenance?: 'manual' | 'mcp' | 'import';
    translator_user_id?: number;
    reviewer_user_id?: number;
    translator_name?: string | null;
    reviewer_name?: string | null;
    reviewed_via?: 'person' | 'agent' | null;
    updated_at?: string | null;
    reviewed_at?: string | null;
    published_at?: string | null;
}

export interface CourseLocalizationSourceEntity {
    entity_type: CourseLocalizationEntityType;
    entity_id: number;
    source_hash: string;
}

export interface CourseLocalizationsResponse {
    localizations: CourseLocalization[];
    source_entities?: CourseLocalizationSourceEntity[];
    content_revision: number;
}

/** One unit of the joined translation-workspace read (the non-manager path). */
export interface CourseTranslationWorkspaceUnit {
    entity_type: CourseLocalizationEntityType;
    entity_id: number;
    path: string;
    context: { parent_id: number; sort_order: number };
    source: { language: string; title: string; description: string };
    source_hash: string;
    target: {
        exists: boolean;
        language: string;
        title: string;
        description: string;
        status: CourseLocalizationStatus | 'missing';
        is_stale: boolean;
        revision: number;
        provenance?: string | null;
        translator_user_id: number;
        reviewer_user_id: number;
        translator_name?: string | null;
        reviewer_name?: string | null;
        reviewed_via?: 'person' | 'agent' | null;
        updated_at?: string | null;
        reviewed_at?: string | null;
        published_at?: string | null;
        review_notes: string;
    };
}

export interface CourseTranslationWorkspaceResponse {
    course_id: number;
    source_language: string;
    target_language: string;
    content_revision: number;
    units: CourseTranslationWorkspaceUnit[];
    status_counts: Record<string, number>;
    total: number;
    page: number;
    per_page: number;
    total_pages: number;
}

export interface CourseMediaSource {
    id?: number;
    name?: string;
    title?: string;
    provider?: string;
    provider_ref?: string;
    library_version_id?: number;
    source_url?: string;
    provider_managed?: boolean | number;
    mime_type?: string;
    readiness_status?: string;
    is_default?: boolean | number;
}

export interface CourseMediaTrack {
    id?: number;
    sort_order?: number;
    source_hash?: string;
    entity_type?: 'course' | 'syllabus' | 'attachment';
    entity_id?: number;
    role?: 'main' | 'dub' | 'subtitle' | 'transcript' | 'translated_document';
    dub_mode?: 'alternate_audio' | 'separate_video' | '';
    language_code?: string;
    language?: string;
    timeline_group?: string;
    label?: string;
    readiness_status?: string;
    is_default?: boolean | number;
    announce_on_publish?: boolean;
    sources?: CourseMediaSource[];
}

export interface CourseSourceSubtitleRevisionContext {
    track_id: number;
    source_id: number;
    entity_type: 'course' | 'syllabus' | 'attachment';
    entity_id: number;
    source_language: string;
    timeline_group: string;
    expected_library_version_id: number;
    expected_source_hash: string;
    readiness_status: string;
}

export interface CourseMediaUploadContext {
    entity_type: 'course' | 'syllabus' | 'attachment';
    entity_id: number;
    role: 'main' | 'dub' | 'subtitle' | 'transcript';
    dub_mode?: 'alternate_audio' | 'separate_video';
    language: string;
    timeline_group: string;
    expected_revision: number;
    track_id?: number;
    replace_sources?: boolean;
    same_timing?: boolean;
    announce_on_publish?: boolean;
}

export interface CourseMediaUploadResponse {
    success: boolean;
    library_version_id: number;
    library_version: {
        id: number;
        version_role: CourseMediaUploadContext['role'];
        language_code: string;
        timeline_group: string;
        readiness_status: string;
        provider: string;
        provider_ref: string;
        original_filename?: string;
        [key: string]: unknown;
    };
    media_track: CourseMediaTrack;
    content_revision: number;
    upload_url?: string;
    gdrive_id?: string;
    staged_file_id?: number;
    source_hash?: string;
    expected_sha256?: string;
    original_sha256?: string;
    canonical_sha256?: string;
    cue_count?: number;
    subtitle_archive?: unknown;
    drive_archived?: boolean;
}

export interface CourseContributor {
    library_author_id: number;
    role:
        | 'instructor'
        | 'speaker'
        | 'host'
        | 'assistant'
        | 'leader'
        | 'facilitator'
        | 'moderator'
        | 'guest'
        | 'author'
        | 'editor'
        | 'translator'
        | 'translation_editor'
        | 'compiler'
        | 'contributor'
        | 'corporate_author'
        | 'illustrator'
        | 'organiser';
    name: string;
    display_name?: string;
    photo_url?: string;
    bio?: string;
    profile_url?: string;
    network_profile_url?: string;
    author_type?: 'network' | 'custom';
    entity_type?: 'person' | 'corporate';
    network_user_id?: number;
    sort_order?: number;
    grant_access?: boolean;
    receive_notifications?: boolean;
}

export interface Message {
    id: number | string;
    thread_id: number;
    sender_id: number;
    content?: string | { rendered?: string };
    created_at?: string;
    date?: string;
    type: string;
    message?: string | { rendered?: string; raw?: string };
    iarf_likes?: number[];
    date_sent?: string;
    is_edited?: boolean;
    attachments?: MessageAttachment[];
    has_attachment?: boolean;
}

export interface MessageAttachment {
    attachment_id: number;
    object_id?: number;
    uuid?: string;
    name: string;
    mime_type: string;
    media_type: 'image' | 'video' | 'file';
    status: 'ready' | 'unavailable';
    url?: string;
    original_url?: string;
    download_url?: string;
}

export interface Thread {
    id: number;
    subject: string;
    type: string;
    messages: Message[];
    recipients: (User & {
        user_id?: number;
        last_read_at?: string;
        user_avatars?: { thumb?: string; full?: string };
    })[];
    unread_count?: number;
    excerpt?: { rendered?: string } | string;
    last_message_preview?: string;
    /** The server's own timestamp for the thread, the position the inbox pages from. */
    updated_at?: string;
}
