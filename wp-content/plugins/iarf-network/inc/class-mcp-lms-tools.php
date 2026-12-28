<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * First-class MCP operation catalogue for the LMS domain.
 *
 * This class only maps bounded agent intents to existing REST routes. The MCP
 * server still performs path allowlisting and dispatches through WordPress REST,
 * so controller permissions, schemas, concurrency guards, audits and domain
 * policies remain the single source of truth.
 */
final class IARF_MCP_LMS_Tools {
    private const RESUMABLE_UPLOAD_CAPABILITY = 'lms_media_resumable_upload';
    private const COVER_UPLOAD_CAPABILITY = 'lms_cover_upload';
    private const FIGURE_UPLOAD_CAPABILITY = 'lms_figure_upload';
    private const RESOURCE_UPLOAD_CAPABILITY = 'lms_resource_upload';

    private const TOOL_ACTIONS = [
        'iarf_lms_settings' => [ 'read', 'projection', 'configure', 'enable', 'disable' ],
        'iarf_lms_courses' => [ 'list', 'get', 'create', 'library_candidates', 'search_authors', 'ensure_author', 'import_from_library', 'update', 'delete', 'management_summary', 'publication_schema', 'publication_status', 'publication_preview', 'publication_request', 'publication_withdraw', 'publication_cancel', 'delivery_preflight', 'publication_request_status', 'sync_metrics', 'retry_sync_job', 'preview_access_list', 'preview_access_grant', 'preview_access_revoke' ],
        'iarf_lms_syllabus' => [ 'get', 'schema', 'preview_create_item', 'create_item', 'preview_replace', 'replace', 'preview_item_patch', 'update_item', 'preview_batch_patch', 'batch_update', 'preview_reorder', 'reorder', 'structure', 'preview_structure', 'save_structure', 'structure_translations', 'save_structure_translations' ],
        'iarf_lms_pages' => [ 'list', 'get', 'schema', 'preview_save', 'create', 'save', 'delete', 'reorder', 'translations', 'save_translation', 'set_translation_ready', 'start_figure_upload', 'complete_figure_upload' ],
        'iarf_lms_resources' => [ 'list', 'get', 'create', 'update', 'detach', 'search_library', 'navigation', 'prepare_navigation', 'resolve_start', 'prepare_upload', 'inspect_upload', 'complete_upload', 'cancel_upload' ],
        'iarf_lms_covers' => [ 'get', 'schema', 'update', 'import_image', 'start_upload', 'complete_upload' ],
        'iarf_lms_translations' => [ 'language_registry', 'course_languages', 'update_course_languages', 'assignees', 'workspace', 'localizations', 'save_drafts', 'transition_batch', 'update_source', 'update_unit', 'transition_unit', 'import_subtitle_text', 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft' ],
        'iarf_lms_learning' => [ 'profile', 'update_profile', 'summary', 'participants', 'participant', 'participant_evidence', 'completion_rules', 'preview_completion_rules', 'save_completion_rules', 'management_activity' ],
        'iarf_lms_assessments' => [ 'list', 'get', 'create', 'update', 'delete', 'preview', 'validate', 'list_placements', 'create_placement', 'update_placement', 'delete_placement' ],
        'iarf_lms_grading' => [ 'queue', 'attempt', 'save_draft', 'finalize', 'return', 'reopen' ],
        'iarf_lms_certificates' => [ 'list_templates', 'create_template', 'revise_template', 'publish_template', 'list_awards', 'issue', 'revoke', 'verify' ],
        'iarf_lms_global_authors' => [ 'list', 'candidates', 'grant', 'revoke' ],
        'iarf_lms_staff' => [ 'list', 'candidates', 'assign', 'update', 'remove' ],
        'iarf_lms_enrollments' => [ 'list', 'add', 'update' ],
        'iarf_lms_media' => [ 'list_tracks', 'create_track', 'update_track', 'delete_track', 'import_course_image', 'link_youtube', 'adopt_drive', 'start_drive_upload', 'complete_drive_upload', 'start_youtube_upload', 'claim_youtube_upload', 'import_subtitle_text', 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft', 'bind_pandrator', 'unbind_pandrator', 'fetch_pandrator_outputs', 'pandrator_status', 'pandrator_retry' ],
    ];

    public static function supports( $name ) {
        return isset( self::TOOL_ACTIONS[ (string) $name ] );
    }

    public static function tool_definitions() {
        return [
            self::settings_definition(),
            self::definition(
                'iarf_lms_courses',
                'Manage LMS courses',
                'Create and inspect draft courses, import a canonical Library course as a linked draft, update guarded metadata, and explicitly request or monitor publication. publication_schema exposes the focused contract. publication_preview separates draft_changes from publication_effects and uses the execution Calendar planner. Set body.notification_policy={announcements:"suppress",reminders:"inherit"} for calendar publication without announcements; set reminders:"suppress" separately to silence reminders. The policy is frozen on the publication request and honored by downstream jobs; omit it on retries to retain it. Draft changes do not publish. Write responses and course reads carry draft_status (live, draft_ahead, publishing or unpublished, with the live content revision). delivery_preflight validates body={expected_revision,syllabus_id,files:[{key,file_name,file_type,file_size,role,language,timeline_group,sha256}]} without allocation; no local paths or bytes. Use publication_preview.review_token as body.expected_preview_token for the reviewed request. publication_cancel requires revision_id and body.expected_revision and preserves the published course; running or uncompensated external work refuses cancellation.',
                self::TOOL_ACTIONS['iarf_lms_courses'],
                [
                    'course_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Course ID for course-specific actions; zero is the new-course/global author context.' ],
                    'library_item_id' => self::id_schema( 'Canonical Library course item ID for import_from_library.' ),
                    'revision_id' => self::id_schema( 'Publication candidate revision ID.' ),
                    'job_id' => self::id_schema( 'Publication sync job ID.' ),
                    'search' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => 'Explicit non-empty search term: authors for search_authors, Library courses for library_candidates.' ],
                    'page' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Page of library_candidates, from 1.' ],
                    'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20, 'description' => 'Page size for search_authors and library_candidates.' ],
                    'user_id' => self::id_schema( 'Existing WordPress user ID for ensure_author.' ),
                ],
                self::course_body_schema()
            ),
            self::definition(
                'iarf_lms_syllabus',
                'Manage course plans and sessions',
                'Read the canonical syllabus and focused schema. create_item adds one ID-free item with occurrences; it appends unless body.position={before_id} or {after_id} names an existing top-level session (the server never re-sorts by date); preview_create_item validates without a write. Use schema with query.operation=create_item, patch_item, patch_items, reorder or replace for the exact nested contract. Existing rows and materials are preserved by create and patch; full replacement is for deliberate restructuring. Replacement includes course_materials; resource document_options select curated Library versions and reading_starts are Library-validated navigation selections. Preserve canonical RFC3339 UTC start_time. Use expected_revision to guard the current course revision and expected_syllabus_revision from preview to fence a full replacement. Set dry_run=true where supported or POST /courses/{id}/syllabus/preview to validate a complete replacement before applying. reorder sets the order with body.item_ids (every top-level session ID in the new order) and/or body.occurrence_ids {session_id: [every occurrence ID]}; preview_reorder lists the moves. Previews report moved items as changed_fields [position], summary.reordered and changes.reordered. Writes save the working draft and never publish or notify. Sections: structure reads the working headings, membership, no_meeting list and available_at release dates; preview_structure is save_structure with dry_run, and save_structure sends the complete body.sections list (id to update, none to create; a section left out is deleted and its units join the section before them) plus optional body.no_meeting and optional body.available_at (the whole release-date list: entries {syllabus_id, at} with at as an ISO-8601 UTC instant or null; omit to keep the stored dates), with body.expected_revision and optional body.expected_structure_revision (the structure_revision from the structure read; a stale one is refused 409 structure_revision_conflict, and a full syllabus replacement may fence sections the same way). A save resolves membership and stores the section for every unit it puts in one, so a heading keeps its units when one is deleted or moved; units before the first heading store nothing and a unit created later inherits. A save never changes unit order: reorder first, then save the structure. A split section (its units no longer one contiguous run) is reported in checks as section_split, not refused. A unit marked no_meeting counts as a lesson only while it has no date, slot or Zoom meeting. structure_translations reads every heading translation of one body.language; save_structure_translations writes only the listed sections (title null deletes, an omitted title keeps it, status draft or ready), one revision each.',
                self::TOOL_ACTIONS['iarf_lms_syllabus'],
                [ 'course_id' => self::id_schema(), 'syllabus_id' => self::id_schema( 'Session, series, or occurrence ID.' ), 'language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'description' => 'Target BCP 47 language for structure_translations and save_structure_translations; a declared target of the course, never its source language.' ] ]
            ),
            self::definition(
                'iarf_lms_pages',
                'Write the texts of a course',
                'Read and write the texts of a course. A text hangs on a top-level session or lesson only, never on a time slot or on the course. list returns the course structure (every text with its unit, title and reading time); get reads one text with its body and body_hash. schema returns the allowed markup vocabulary, the limits and the checks: read it before writing a body. Always preview_save first (a dry run: PUT with body.dry_run=true when page_id is given, otherwise a create under syllabus_id), read the receipt and its checks, then create or save, then read the text back with get. Writes need body.expected_revision (the course content_revision); a body also needs body.expected_body_hash, the body_hash from the last read, or null for a page with no body yet. Unknown markup is refused with page_markup_refused and the place. While a publication is running a save is refused with 409 publication_candidate_active and a since time; set body.supersede_candidate=true only after telling the user, because it cancels that publication. create and reorder take syllabus_id (the unit); reorder takes body.page_ids, every text of the unit in the new order. delete removes a text and cannot be undone; send body.dry_run=true first to run every check without deleting (it answers deleted: false, dry_run: true) and body.expected_revision for the real delete. Writes change the working draft only: nothing reaches learners until the course is published. Texts can be translated: translations lists one text\'s translations (or one language when language is given) with status, staleness and reading time; save_translation creates or saves one with page_id, language and body.expected_revision, body.source_body_hash (the source body_hash you translated from) and body.expected_body_hash (null for a new translation); a save by someone without approve rights sends a ready translation back to in_review (the response carries a translation_sent_for_review check), so an edited ready translation does not go out until an approver marks it ready again; an approver\'s save keeps the status. set_translation_ready moves one to ready with ready: true (approve rights for that language required, otherwise 403 page_translation_approval_required) or back to draft with ready: false (approvers always; a submitter only withdraws a text that is in_review), with body.expected_revision; sending for review (status in_review, submit rights required) goes through the status route. Drafts and texts in_review are invisible to learners, ready translations are published with the course even when stale, and a text with no translation in the reader\'s language falls back to the source and says so. Figures: start_figure_upload stages one image with file metadata, a stable idempotency_key and body.expected_revision, plus body.place ({language?, after_heading | at_end: true, alt, caption?, width?, expected_revision}) when it is to be inserted in the same step; a translator sends body.language (or place.language) and puts the file with a local HTTP PUT to data.upload_url using data.headers, outside MCP, then complete_figure_upload with body.upload_id. place uploads and places on the working copy in one step; publication stays a separate step. A stale revision answers 409 course_revision_conflict and keeps the staged upload: retry complete with body.expected_revision. The image must belong to this course: a figure id from another course is refused with 422 page_figure_unknown.',
                self::TOOL_ACTIONS['iarf_lms_pages'],
                [
                    'course_id' => self::id_schema(),
                    'syllabus_id' => self::id_schema( 'Top-level session or lesson that holds the text. Required for create and reorder; for preview_save when no page_id is given.' ),
                    'page_id' => self::id_schema( 'Text ID. Required for get, save, delete and every translation action; for preview_save of an existing text.' ),
                    'language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'description' => 'Target BCP 47 language for the translation actions (for translations, omit to list every language).' ],
                    'ready' => [ 'type' => 'boolean', 'description' => 'set_translation_ready: true marks the translation ready for the next course publication (approve rights for that language required, otherwise 403 page_translation_approval_required); false returns it to draft.' ],
                ]
            ),
            self::resource_definition(),
            self::definition(
                'iarf_lms_covers',
                'Manage LMS covers and card images',
                'Read compact assignments and the effective scheduled hero. update assigns, clears (attachment_id=0) or repositions exactly one target with expected_revision. Targets are course_cover, catalogue_image and session_cover. session_cover targets the parent session; all occurrences inherit its artwork, crop, fit, and layout, and covers GET cover_syllabus_id identifies the writable owner. image_fit is accepted for an explicitly targeted session_cover only; null inherits course.header_image_fit. header_layout is immersive/split for course_cover and immersive/split/null for session_cover, where null inherits course.header_layout and omission preserves the session override; on import and start_upload, header_layout is accepted only for an explicit session_cover assignment_target. Crops are x/y percentages. Import requires explicit assignment_target, including none for asset-only import. For local images use start_upload, PUT raw bytes to data.upload_url with data.upload_headers, then complete_upload with only body.upload_id; never send a local path to MCP. Completion preserves the frozen target, fit, layout, and revision. Receipts distinguish input and processed checksums. With no item cover, About and default cards follow the current/next session; viewing an occurrence uses its parent session artwork. All mutations save the working draft: the cover is on the working draft, and the course must be published for learners to see it. Read schema with query.operation=update, import, start_upload or complete_upload.',
                self::TOOL_ACTIONS['iarf_lms_covers'],
                [ 'course_id' => self::id_schema() ],
                self::cover_body_schema()
            ),
            self::definition(
                'iarf_lms_translations',
                'Manage LMS translation, subtitles and review',
                'Use this as the primary tool for language work. Translate title/description through source-hash-bound drafts and review. For subtitles, use the Drive start/PUT/complete lifecycle for local SRT/VTT files; an existing ready file requires explicit replace_file guards. subtitle_workspace defaults to summary, with full or paged cues on request. Draft save/apply changes wording on the fixed source or existing independent target timing basis; use file replacement for retiming or resegmentation. Publication remains a separate course action.',
                self::TOOL_ACTIONS['iarf_lms_translations'],
                [
                    'course_id' => self::id_schema(),
                    'language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'description' => 'Target language for text-translation actions; source or target subtitle language for subtitle actions.' ],
                    'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'description' => 'Translation unit or subtitle entity type.' ],
                    'entity_id' => self::id_schema( 'Translation unit or subtitle entity ID.' ),
                ],
                self::translation_body_schema()
            ),
            self::definition(
                'iarf_lms_learning',
                'Manage learning operations',
                'Configure opt-in progress, assessment and credential modes; inspect analytics and participant evidence; and preview or save completion gates. Read current profile/config/content revisions before every write.',
                self::TOOL_ACTIONS['iarf_lms_learning'],
                [ 'course_id' => self::id_schema(), 'user_id' => self::id_schema( 'Participant WordPress user ID.' ) ]
            ),
            self::definition(
                'iarf_lms_assessments',
                'Author quizzes and assignments',
                'Create, revise, validate and preview assessment drafts and place them at course, session, series, or occurrence scope. Assessment and placement writes are revision guarded; deletes retire records rather than erasing learner evidence.',
                self::TOOL_ACTIONS['iarf_lms_assessments'],
                [
                    'course_id' => self::id_schema(),
                    'assessment_id' => self::id_schema(),
                    'placement_id' => self::id_schema(),
                ]
            ),
            self::definition(
                'iarf_lms_grading',
                'Grade LMS submissions',
                'Read a bounded grading queue and attempt evidence, save a private grading draft, finalize grades, or explicitly return/reopen work. Use the attempt grading revision returned by the latest read.',
                self::TOOL_ACTIONS['iarf_lms_grading'],
                [ 'course_id' => self::id_schema(), 'attempt_id' => self::id_schema() ]
            ),
            self::definition(
                'iarf_lms_certificates',
                'Manage certificate templates and awards',
                'Create immutable certificate-template revisions, publish/select them through the learning profile, inspect awards, issue eligible or explicitly overridden credentials, revoke with a reason, and verify public codes. Optional logo/signature artwork must reference uploaded image attachment IDs.',
                self::TOOL_ACTIONS['iarf_lms_certificates'],
                [
                    'course_id' => self::id_schema(),
                    'template_id' => self::id_schema(),
                    'award_id' => self::id_schema(),
                    'public_code' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{32}$' ],
                ]
            ),
            self::definition(
                'iarf_lms_global_authors',
                'Manage global LMS course authors',
                'List current global course-author grants, search eligible users, grant the entitlement, or revoke it. This administrator-only permission allows course creation and management of courses the user owns; it does not grant access to other course workspaces or replace per-course staff.',
                self::TOOL_ACTIONS['iarf_lms_global_authors'],
                [ 'user_id' => self::id_schema( 'Existing WordPress user ID for grant or revoke.' ) ]
            ),
            self::definition(
                'iarf_lms_staff',
                'Manage a course team',
                'List course staff, search candidates, assign/update bounded course roles, or deactivate an assignment. Course capabilities are derived server-side from the role.',
                self::TOOL_ACTIONS['iarf_lms_staff'],
                [ 'course_id' => self::id_schema(), 'user_id' => self::id_schema() ]
            ),
            self::definition(
                'iarf_lms_enrollments',
                'Manage course enrollments',
                'List course enrollments, add members to a published course, or change the status of one existing participant. add takes user_ids (up to 100) and is for course managers and administrators: every person is answered on their own and gets one email, and nobody who left or was removed is added again. update changes an existing enrollment only; a user without one gets a not_enrolled error.',
                self::TOOL_ACTIONS['iarf_lms_enrollments'],
                [
                    'course_id' => self::id_schema(),
                    'user_id'   => self::id_schema(),
                    'user_ids'  => [ 'type' => 'array', 'items' => [ 'type' => 'integer', 'minimum' => 1 ], 'minItems' => 1, 'maxItems' => 100, 'description' => 'Approved members to add.' ],
                ]
            ),
            self::definition(
                'iarf_lms_media',
                'Manage course media references',
                'Inspect or update typed LMS media tracks and use resumable provider uploads. The caller PUTs raw local bytes directly to data.upload_url; never send a local path or binary bytes in JSON. SRT/VTT files up to 2 MiB use Drive start/PUT/complete. Replacing an existing ready subtitle requires subtitle_edit_mode=replace_file, exact track_id, timeline_group, expected_revision and expected_subtitle_hash on both start and completion. Completion uses the staged version and revised content_revision from start. The old source/version remains in history and publication is unchanged. subtitle_workspace defaults to summary and supports full or paged cues. Draft save/apply changes wording on fixed timing and segmentation; file replacement handles timing changes. Dub tracks declare dub_mode=alternate_audio or separate_video. Pandrator bindings are administrator work: bind_pandrator takes body {entity_type, entity_id, timeline_group, translation_project_id, branches: [{language, branch_id}], expected_revision} and reads the project and branch sessions back before storing. Rebinding upserts per language: an unchanged branch keeps its row and last import, a changed branch replaces that language only, languages not sent stay bound, and a branch already bound elsewhere answers 409 pandrator_branch_bound. Unbind removes one body.language or the whole binding; pandrator_status {} reports the connection, every binding and the outbox entries still waiting (with attempts and last error); pandrator_retry {entry_id?} sends waiting entries at once, staff only. fetch_pandrator_outputs {entity_type, entity_id, timeline_group, language, include: ["subtitle", "dub"], artifact_id?} queues the subtitle import of the branch selected head (or the named artifact) for the scheduled job and lists dub outputs without importing them, staff only.',
                self::TOOL_ACTIONS['iarf_lms_media'],
                [
                    'course_id' => self::id_schema(),
                    'track_id' => self::id_schema(),
                    'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'description' => 'Subtitle workspace entity type for subtitle_* actions.' ],
                    'entity_id' => self::id_schema( 'Subtitle workspace entity ID for subtitle_* actions.' ),
                    'language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'description' => 'Subtitle workspace language for subtitle_* actions.' ],
                ],
                self::media_body_schema()
            ),
        ];
    }

    private static function resource_definition() {
        $idempotency_key = [ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$' ];
        $reading_starts = [
            'type' => 'array',
            'maxItems' => 20,
            'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => [ 'version_id', 'toc_entry_id', 'toc_revision', 'source_fingerprint' ],
                'properties' => [
                    'version_id' => self::id_schema( 'Exact Library document version selected from navigation.' ),
                    'toc_entry_id' => [ 'type' => 'string', 'pattern' => '^toc_[a-f0-9]{24}$' ],
                    'toc_revision' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
                    'source_fingerprint' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
                ],
            ],
        ];
        $resource_properties = [
            'title' => [ 'type' => 'string' ],
            'description' => [ 'type' => 'string' ],
            'url' => [ 'type' => 'string' ],
            'library_item_id' => [ 'type' => 'integer', 'minimum' => 0 ],
            'library_version_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Exact selected file version for a linked Library resource or original private source for a new course copy. Linking preserves Library access; a private copy receives its own course-owned version.' ],
            'library_sync_mode' => [ 'type' => 'string', 'enum' => [ 'owned', 'linked' ] ],
            'document_options' => [
                'type' => 'array',
                'maxItems' => 20,
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'library_item_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                        'version_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer', 'minimum' => 1 ] ],
                        'preferred_languages' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                        'label' => [ 'type' => 'string' ],
                        'suitability' => [ 'type' => 'string', 'enum' => [ 'complete', 'assignment_subset', 'supplementary', 'unknown' ] ],
                        'scope_note' => [ 'type' => 'string' ],
                    ],
                    'required' => [ 'library_item_id' ],
                ],
            ],
            'reading_starts' => $reading_starts,
        ];
        $mutation_properties = array_merge( $resource_properties, [
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
            'idempotency_key' => $idempotency_key,
        ] );
        $query_schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'syllabus_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                'page' => [ 'type' => 'integer', 'minimum' => 1 ],
                'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ],
            ],
        ];
        $library_query_schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [ 'search' ],
            'properties' => [
                'search' => [ 'type' => 'string', 'minLength' => 0, 'maxLength' => 200 ],
                'scope' => [ 'type' => 'string', 'enum' => [ 'catalogue', 'private' ], 'default' => 'catalogue', 'description' => 'catalogue finds public/member Library links. private browses only your own private PDF/EPUB works; search may be empty.' ],
                'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'default' => 12 ],
            ],
        ];
        $body_schema = static function( array $properties, array $required ) {
            return [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => $properties,
                'required' => $required,
            ];
        };
        $branch = static function( $action, array $extra_properties = [], array $extra_required = [] ) {
            return [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => array_merge( [
                    'action' => [ 'type' => 'string', 'const' => $action, 'enum' => [ $action ] ],
                    'course_id' => self::id_schema(),
                ], $extra_properties ),
                'required' => array_merge( [ 'action', 'course_id' ], $extra_required ),
            ];
        };

        $create_properties = array_merge( $mutation_properties, [ 'syllabus_id' => [ 'type' => 'integer', 'minimum' => 0 ], 'private_library_item_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Explicitly create a course copy of a private work you own. Requires its exact library_version_id, library_sync_mode=owned and library_item_id=0. No URL or document alternatives. The original stays private; publication gives the copy the saved course audience, including public access for public courses. No file upload is needed.' ] ] );
        $detach_properties = [
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
            'idempotency_key' => $idempotency_key,
        ];
        $upload_prepare_properties = [
            'title' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 500 ],
            'description' => [ 'type' => 'string', 'maxLength' => 65536 ],
            'syllabus_id' => [ 'type' => 'integer', 'minimum' => 0 ],
            'file_name' => [ 'type' => 'string', 'maxLength' => 255 ],
            'file_type' => [ 'type' => 'string', 'enum' => [ 'application/pdf', 'application/epub+zip' ] ],
            'file_size' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 104857600 ],
            'expected_sha256' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$' ],
            'language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35 ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
            'idempotency_key' => $idempotency_key,
        ];
        $upload_action_properties = [ 'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ], 'idempotency_key' => $idempotency_key ];
        $resolve_start_properties = [
            'toc_entry_id' => [ 'type' => 'string', 'pattern' => '^toc_[a-f0-9]{24}$' ],
            'toc_revision' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
            'source_fingerprint' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
        ];
        return [
            'name' => 'iarf_lms_resources',
            'title' => 'Manage course resources',
            'description' => 'Read course material placements or change one working-draft resource without replacing the syllabus. Mutations require the current expected_revision and a stable idempotency_key. Detach removes the course relationship, never Library or provider files. Publication is separate. search_library finds eligible public and member-only Library works the current actor may read; content_access describes the existing Library audience. Linking preserves Library permissions, including member approval, and grants no additional access. For your own private PDF/EPUB, search_library query scope=private permits search=\'\' to browse. Explicit create with private_library_item_id, exact library_version_id, library_item_id=0 and library_sync_mode=owned creates a course copy without another upload. The original stays private; the copy follows saved course access after publication, including public access for public courses. Private copying is create-only. navigation and resolve_start select a chapter of an exact version. For a local PDF or EPUB, use prepare_upload, PUT raw bytes outside MCP to the sensitive data.upload_url, then complete_upload for that exact operation with the current content_revision and a stable completion key. Use inspect_upload after an interruption. A ready upload remains a draft until separately published; uploaded materials inherit course audience automatically. MCP never receives local paths or file bytes.',
            'inputSchema' => [
                'type' => 'object',
                'oneOf' => [
                    $branch( 'list', [ 'query' => $query_schema ] ),
                    $branch( 'get', [ 'resource_id' => self::id_schema() ], [ 'resource_id' ] ),
                    $branch( 'create', [ 'body' => $body_schema( $create_properties, [ 'title', 'expected_revision', 'idempotency_key' ] ) ], [ 'body' ] ),
                    $branch( 'update', [ 'resource_id' => self::id_schema(), 'body' => $body_schema( $mutation_properties, [ 'expected_revision', 'idempotency_key' ] ) ], [ 'resource_id', 'body' ] ),
                    $branch( 'detach', [ 'resource_id' => self::id_schema(), 'body' => $body_schema( $detach_properties, [ 'expected_revision', 'idempotency_key' ] ) ], [ 'resource_id', 'body' ] ),
                    $branch( 'search_library', [ 'query' => $library_query_schema ], [ 'query' ] ),
                    $branch( 'navigation', [ 'version_id' => self::id_schema( 'Canonical Library document version ID.' ) ], [ 'version_id' ] ),
                    $branch( 'prepare_navigation', [ 'version_id' => self::id_schema( 'Canonical Library document version ID.' ) ], [ 'version_id' ] ),
                    $branch( 'resolve_start', [ 'version_id' => self::id_schema( 'Canonical Library document version ID.' ), 'body' => $body_schema( $resolve_start_properties, [ 'toc_entry_id', 'toc_revision', 'source_fingerprint' ] ) ], [ 'version_id', 'body' ] ),
                    $branch( 'prepare_upload', [ 'body' => $body_schema( $upload_prepare_properties, [ 'title', 'syllabus_id', 'file_name', 'file_type', 'file_size', 'expected_revision', 'idempotency_key' ] ) ], [ 'body' ] ),
                    $branch( 'inspect_upload', [ 'operation_id' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$' ] ], [ 'operation_id' ] ),
                    $branch( 'complete_upload', [ 'operation_id' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$' ], 'body' => $body_schema( $upload_action_properties, [ 'expected_revision', 'idempotency_key' ] ) ], [ 'operation_id', 'body' ] ),
                    $branch( 'cancel_upload', [ 'operation_id' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$' ], 'body' => $body_schema( $upload_action_properties, [ 'expected_revision', 'idempotency_key' ] ) ], [ 'operation_id', 'body' ] ),
                ],
            ],
            'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false ],
        ];
    }

    private static function definition( $name, $title, $description, array $actions, array $properties, $body_schema = null ) {
        $body_schema = is_array( $body_schema ) ? $body_schema : [
            'type' => 'object',
            'additionalProperties' => true,
            'description' => 'Native LMS request body. Underlying route schemas reject unknown or invalid fields.',
        ];
        $properties = array_merge( [
            'action' => [ 'type' => 'string', 'enum' => $actions, 'description' => 'Bounded LMS operation to perform.' ],
        ], $properties, [
            'query' => [ 'type' => 'object', 'additionalProperties' => true, 'description' => 'Native bounded filters/pagination for read operations.' ],
            'body' => $body_schema,
            'fields' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'maxItems' => 50, 'description' => 'Optional response projection using top-level or dot-path fields.' ],
            'max_items' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200 ],
        ] );
        return [
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => [ 'action' ],
                'additionalProperties' => false,
            ],
            'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true ],
        ];
    }

    /** Agent-visible union of text-translation and subtitle workflow fields. */
    private static function course_body_schema() {
        return [ 'type' => 'object', 'additionalProperties' => true,
            'properties' => [
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
                'recording_plan' => [ 'type' => 'string', 'enum' => [ 'unspecified', 'planned', 'not_planned' ], 'description' => 'Course recording policy. The native course route validates and stores this field.' ],
                'units_open' => [ 'type' => 'string', 'enum' => [ 'all', 'in_order', 'dated' ], 'description' => 'Self-paced unit progression. The native course route validates and stores this field.' ],
                'hour_before_reminder' => [ 'type' => 'boolean', 'description' => 'Per-course extra reminder about an hour before each single-slot session, on top of the 24-hour reminders. Off by default.' ],
                'zoom_policy' => [ 'type' => 'string', 'enum' => [ 'required', 'defer' ] ],
                'notification_policy' => [ 'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'announcements' => [ 'type' => 'string', 'enum' => [ 'default', 'suppress' ] ],
                        'reminders' => [ 'type' => 'string', 'enum' => [ 'inherit', 'suppress' ] ],
                    ] ],
            ] ];
    }

    private static function cover_body_schema() {
        return [ 'type' => 'object', 'additionalProperties' => false,
            'properties' => [
                'target' => [ 'type' => 'string', 'enum' => [ 'course_cover', 'catalogue_image', 'session_cover' ], 'description' => 'Required for update; exactly one assignment is changed.' ],
                'assignment_target' => [ 'type' => 'string', 'enum' => [ 'course_cover', 'catalogue_image', 'session_cover', 'none' ], 'description' => 'Required for import/start_upload. There is no implicit cover assignment.' ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
                'syllabus_id' => self::id_schema( 'Required for session_cover; use the parent session ID. Every occurrence inherits its artwork, crop, fit, and layout. In covers GET, cover_syllabus_id identifies this writable owner.' ),
                'attachment_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Existing image identity for import/update; 0 clears an update target.' ],
                'image_position' => [ 'type' => 'object', 'additionalProperties' => false, 'required' => [ 'x', 'y' ],
                    'properties' => [ 'x' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ], 'y' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ] ] ],
                'image_fit' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'contain', 'cover', null ],
                    'description' => 'Optional only for an explicit session_cover target. Null inherits course.header_image_fit; omission preserves an existing override. Occurrences always inherit their parent session fit.' ],
                'cover_mode' => [ 'type' => 'string', 'enum' => [ 'fixed', 'schedule' ] ],
                'header_layout' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'immersive', 'split', null ],
                    'description' => 'For update with target course_cover, immersive or split (null is rejected there). For session_cover (update, import and start_upload), immersive/split or null; null inherits course.header_layout and omission preserves the session override. Import and start_upload accept header_layout only with an explicit assignment_target of session_cover. Occurrences always inherit their parent.' ],
                'header_image_fit' => [ 'type' => 'string', 'enum' => [ 'contain', 'cover' ] ],
                'gdrive_file_id' => [ 'type' => 'string' ], 'source_url' => [ 'type' => 'string', 'format' => 'uri' ],
                'content_base64' => [ 'type' => 'string', 'description' => 'Small legacy imports only; prefer staged byte upload for local images.' ],
                'filename' => [ 'type' => 'string' ], 'mime_type' => [ 'type' => 'string' ],
                'file_name' => [ 'type' => 'string', 'maxLength' => 255 ],
                'file_type' => [ 'type' => 'string', 'enum' => [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ] ],
                'file_size' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 20971520, 'description' => 'Must match raw bytes; server applies the effective image-import limit (8 MiB by default).' ],
                'checksum_sha256' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$' ],
                'idempotency_key' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 128 ],
                'upload_id' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'The only body field for complete_upload.' ],
                'title' => [ 'type' => 'string' ], 'alt_text' => [ 'type' => 'string' ],
                'caption' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ],
                'decorative' => [ 'type' => 'boolean' ], 'creator' => [ 'type' => 'string' ],
                'source_label' => [ 'type' => 'string' ], 'source_url_attribution' => [ 'type' => 'string' ],
                'licence' => [ 'type' => 'string' ], 'rights_note' => [ 'type' => 'string' ],
            ] ];
    }

    private static function translation_body_schema() {
        return [
            'type' => 'object',
            'additionalProperties' => true,
            'description' => 'Action-specific language-work JSON. Text translation writes use the latest expected_revision plus exact source hashes returned by workspace/localizations. update_course_languages replaces the languages array. Subtitle actions never accept a local path or binary body: import_subtitle_text receives small bounded SRT/VTT text for short inline imports (local files use the Drive lifecycle); subtitle_workspace is read-only; save_subtitle_draft uses the exact server timing basis plus expected_draft_revision/source hash and, when a canonical target exists, the current expected_target_hash; apply_subtitle_draft applies the already-saved draft and source-language apply also requires idempotency_key.',
            'properties' => [
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Latest course content_revision returned by the preceding read/write.' ],
                'source_language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'description' => 'Canonical course source BCP 47 language required by batch text-translation writes.' ],
                'languages' => [
                    'type' => 'array',
                    'description' => 'update_course_languages only: complete replacement target-language declarations.',
                    'items' => [
                        'type' => 'object',
                        'required' => [ 'language', 'delivery_level' ],
                        'properties' => [
                            'language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35 ],
                            'delivery_level' => [ 'type' => 'string', 'enum' => [ 'text', 'subtitled', 'dubbed' ] ],
                            'translator_user_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                            'reviewer_user_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'units' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => 100,
                    'description' => 'save_drafts/transition_batch: exact workspace units; each must retain entity identity and current source_hash.',
                    'items' => [
                        'type' => 'object',
                        'required' => [ 'entity_type', 'entity_id', 'source_hash' ],
                        'properties' => [
                            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ] ],
                            'entity_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                            'source_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
                            'title' => [ 'type' => 'string', 'maxLength' => 1000 ],
                            'description' => [ 'type' => 'string', 'maxLength' => 200000 ],
                            'review_notes' => [ 'type' => 'string', 'maxLength' => 20000 ],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'source_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Current per-unit source hash for update_unit/transition_unit.' ],
                'status' => [ 'type' => 'string', 'enum' => [ 'draft', 'in_review', 'approved', 'published' ], 'description' => 'Requested text-translation review state; route permissions still constrain allowed transitions.' ],
                'review_notes' => [ 'type' => 'string', 'maxLength' => 20000 ],
                'title' => [ 'type' => 'string', 'maxLength' => 1000 ],
                'description' => [ 'type' => 'string', 'maxLength' => 200000 ],
                'provenance' => [ 'type' => 'string', 'enum' => [ 'manual', 'mcp', 'import' ] ],
                'timeline_group' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Exact subtitle timeline identity; use the recording/media timeline rather than guessing original.' ],
                'target_language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'description' => 'Target-language grant context when editing the source-language subtitle workspace.' ],
                'expected_draft_revision' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Current saved subtitle draft revision returned by subtitle_workspace.' ],
                'expected_source_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Exact canonical subtitle source hash returned by subtitle_workspace.' ],
                'expected_timing_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Optional timing-basis fence from subtitle_workspace draft_timing_hash.' ],
                'expected_target_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Required when a canonical target subtitle exists; use target_hash from subtitle_workspace.' ],
                'cues' => [
                    'type' => 'array', 'maxItems' => 10000,
                    'description' => 'save_subtitle_draft only: cue wording on the fixed source timing, or existing independent target timing when present.',
                    'items' => [
                        'type' => 'object',
                        'required' => [ 'start', 'end', 'text' ],
                        'properties' => [
                            'start' => [ 'type' => 'number', 'minimum' => 0 ],
                            'end' => [ 'type' => 'number', 'minimum' => 0 ],
                            'text' => [ 'type' => 'string' ],
                            'settings' => [ 'type' => 'string' ],
                            'identifier' => [ 'type' => 'string' ],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'idempotency_key' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$', 'description' => 'Stable key required when apply_subtitle_draft replaces source-language subtitles.' ],
                'subtitle_text' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 2097152, 'description' => 'import_subtitle_text only: small SRT/VTT contents for short inline imports only. Never send a filename or filesystem path; local files must use the Drive upload lifecycle.' ],
                'announce_on_publish' => [ 'type' => 'boolean', 'description' => 'Initial subtitle import only: whether first publication may announce the recording.' ],
            ],
        ];
    }

    /** Agent-visible union of the typed media/provider body fields. */
    private static function media_body_schema() {
        return [
            'type' => 'object',
            'additionalProperties' => true,
            'description' => 'Action-specific JSON metadata only. Never send a local path or bytes. Drive start requires file_name, file_type, file_size and typed context; subtitle SRT/VTT is capped at 2 MiB. Existing ready subtitles require subtitle_edit_mode=replace_file and exact track_id, timeline_group, expected_revision, expected_subtitle_hash on start and completion. The caller PUTs bytes to data.upload_url and completes with the staged version and new content_revision. import_subtitle_text creates only a missing first track. subtitle_workspace defaults to summary; query.response_mode=full or cues with cue_offset/cue_limit selects detail. Draft save/apply changes wording on fixed timing, including an existing independent target basis.',
            'properties' => [
                'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'description' => 'Exact LMS entity owning the media.' ],
                'entity_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Exact owning LMS entity ID.' ],
                'role' => [ 'type' => 'string', 'enum' => [ 'main', 'dub', 'subtitle', 'transcript', 'translated_document' ], 'description' => 'Typed media role.' ],
                'dub_mode' => [ 'type' => 'string', 'enum' => [ 'alternate_audio', 'separate_video' ], 'description' => 'Required for dub tracks when the intended realization must be explicit.' ],
                'language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'description' => 'Course source language or enabled target BCP 47 tag.' ],
                'timeline_group' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Exact logical timeline group for this media.' ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Current course/media content revision. For complete/claim normally use content_revision returned by the start action.' ],
                'track_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Exact existing logical media track ID; required with replace_sources=true or subtitle_edit_mode=replace_file.' ],
                'subtitle_edit_mode' => [ 'type' => 'string', 'enum' => [ 'replace_file' ], 'description' => 'Explicit ready subtitle file replacement via start/complete Drive upload.' ],
                'expected_subtitle_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Current selected canonical subtitle byte hash, required on both replacement start and completion.' ],
                'replace_sources' => [ 'type' => 'boolean', 'description' => 'Replace the working source list after the incoming canonical version is ready. Only main/dub with exact track_id and same_timing=true.' ],
                'same_timing' => [ 'type' => 'boolean', 'description' => 'Must be true with replace_sources=true.' ],
                'announce_on_publish' => [ 'type' => 'boolean', 'description' => 'Whether a session recording should announce when first published.' ],
                'file_name' => [ 'type' => 'string', 'minLength' => 1, 'description' => 'start_drive_upload only: filename/basename metadata, not a local path.' ],
                'file_type' => [ 'type' => 'string', 'minLength' => 1, 'description' => 'MIME type of the local file. OAuth Drive and YouTube uploads require this declaration.' ],
                'file_size' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Exact local file size in bytes, required for OAuth Drive and YouTube uploads. Subtitle files are capped at 2 MiB.' ],
                'expected_sha256' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'start_drive_upload (any role) and subtitle complete_drive_upload: optional lowercase SHA-256 integrity receipt for the local file bytes.' ],
                'resource_upload_id' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$', 'description' => 'Optional 64-hex identity for a course-resource upload operation when forwarding its staged Drive start or completion.' ],
                'library_version_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'complete_drive_upload/claim_youtube_upload: canonical version ID returned by the start action.' ],
                'gdrive_id' => [ 'type' => 'string', 'minLength' => 1, 'description' => 'complete_drive_upload: Drive ID returned by start_drive_upload; adopt_drive: ID of the existing Drive file.' ],
                'provider_ref' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{11}$', 'description' => 'claim_youtube_upload: YouTube video ID returned by the provider PUT; link_youtube: existing YouTube video ID.' ],
                'title' => [ 'type' => 'string', 'minLength' => 1, 'description' => 'start_youtube_upload requires the YouTube title; link_youtube may also use it.' ],
                'description' => [ 'type' => 'string', 'description' => 'Optional YouTube description for start_youtube_upload.' ],
                'privacy_status' => [ 'type' => 'string', 'enum' => [ 'public', 'private', 'unlisted' ], 'description' => 'Optional YouTube privacy status for start_youtube_upload.' ],
                'target_language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'description' => 'Subtitle source-mode grant target language when needed.' ],
                'expected_draft_revision' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Current saved subtitle draft revision. apply_subtitle_draft requires a saved revision of at least 1.' ],
                'expected_source_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Exact canonical source subtitle hash returned by subtitle_workspace.' ],
                'expected_timing_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Optional timing-basis fence from subtitle_workspace draft_timing_hash.' ],
                'expected_target_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Required when a canonical target subtitle exists; use target_hash from subtitle_workspace.' ],
                'cues' => [ 'type' => 'array', 'maxItems' => 10000, 'description' => 'save_subtitle_draft only: cue text on the exact source timing returned by subtitle_workspace.' ],
                'idempotency_key' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$', 'description' => 'Stable key required when apply_subtitle_draft replaces source-language subtitles.' ],
                'subtitle_text' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 2097152, 'description' => 'import_subtitle_text only: small SRT/VTT timed-text contents for short inline imports. Never send a local path; local files must use the Drive upload lifecycle.' ],
                'translation_project_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9-]{36}$', 'description' => 'bind_pandrator only: the Pandrator translation project to bind this recording timeline to.' ],
                'entry_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'pandrator_retry only: one waiting outbox entry to send at once; omit to retry every waiting entry.' ],
                'include' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => [ 'subtitle', 'dub' ] ], 'description' => 'fetch_pandrator_outputs only: which Pandrator outputs to fetch: subtitle (queue its import) and/or dub (list only).' ],
                'artifact_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9-]{36}$', 'description' => 'fetch_pandrator_outputs only: the Pandrator translation artifact to import; omit for the branch selected head.' ],
                'branches' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => 20,
                    'description' => 'bind_pandrator only: one entry per bound language, pairing the Network language tag with the Pandrator branch id.',
                    'items' => [
                        'type' => 'object', 'additionalProperties' => false, 'required' => [ 'language', 'branch_id' ],
                        'properties' => [
                            'language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'description' => 'Network (course) language tag this branch is bound as.' ],
                            'branch_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9-]{36}$', 'description' => 'Pandrator branch id for that language.' ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function settings_definition() {
        $idempotency_key = [
            'type' => 'string',
            'pattern' => '^[A-Za-z0-9_.:-]{16,128}$',
            'description' => 'Caller-stable key. Reuse it only when retrying the exact same settings mutation.',
        ];
        $read_branch = static function( $action ) {
            return [
                'type' => 'object',
                'properties' => [ 'action' => [ 'type' => 'string', 'const' => $action, 'enum' => [ $action ] ] ],
                'required' => [ 'action' ],
                'additionalProperties' => false,
            ];
        };
        $write_branch = static function( $action ) use ( $idempotency_key ) {
            return [
                'type' => 'object',
                'properties' => [
                    'action' => [ 'type' => 'string', 'const' => $action, 'enum' => [ $action ] ],
                    'idempotency_key' => $idempotency_key,
                ],
                'required' => [ 'action', 'idempotency_key' ],
                'additionalProperties' => false,
            ];
        };
        $enable_branch = [
            'type' => 'object',
            'properties' => [
                'action' => [ 'type' => 'string', 'const' => 'enable', 'enum' => [ 'enable' ] ],
                'collection_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Exact canonical Library collection/root item ID to bind and enable atomically.',
                ],
                'idempotency_key' => $idempotency_key,
            ],
            'required' => [ 'action', 'collection_id', 'idempotency_key' ],
            'additionalProperties' => false,
        ];
        return [
            'name' => 'iarf_lms_settings',
            'title' => 'Configure LMS integration settings',
            'description' => 'Read Partner Learning readiness and its public projection, configure the canonical Library collection ID, and explicitly enable or disable the feature. Create and maintain the collection, providers, and items with the Library MCP; this Network tool only stores the Library root ID and controls Network presentation. Writes are immediate, administrator-only, audited, and idempotent.',
            'inputSchema' => [
                'type' => 'object',
                'oneOf' => [
                    $read_branch( 'read' ),
                    $read_branch( 'projection' ),
                    [
                        'type' => 'object',
                        'properties' => [
                            'action' => [ 'type' => 'string', 'const' => 'configure', 'enum' => [ 'configure' ] ],
                            'collection_id' => [
                                'type' => [ 'integer', 'null' ],
                                'minimum' => 1,
                                'description' => 'Canonical Library collection/root item ID. Use null to disable Partner Learning and clear the binding.',
                            ],
                            'idempotency_key' => $idempotency_key,
                        ],
                        'required' => [ 'action', 'collection_id', 'idempotency_key' ],
                        'additionalProperties' => false,
                    ],
                    $enable_branch,
                    $write_branch( 'disable' ),
                ],
            ],
            'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ],
        ];
    }

    private static function id_schema( $description = 'Numeric LMS resource ID.' ) {
        return [ 'type' => 'integer', 'minimum' => 1, 'description' => $description ];
    }

    public static function resolve( $name, array $arguments ) {
        if ( ! self::supports( $name ) ) return new WP_Error( 'iarf_mcp_unknown_lms_tool', 'Unknown LMS tool.', [ 'status' => 400 ] );
        $raw_action = $arguments['action'] ?? '';
        $action = is_string( $raw_action ) ? sanitize_key( $raw_action ) : '';
        if ( 'iarf_lms_settings' === $name && $raw_action !== $action ) {
            return new WP_Error( 'iarf_mcp_invalid_lms_action', 'Choose a supported LMS action.', [ 'status' => 400 ] );
        }
        if ( ! in_array( $action, self::TOOL_ACTIONS[ $name ], true ) ) return new WP_Error( 'iarf_mcp_invalid_lms_action', 'Choose a supported LMS action.', [ 'status' => 400 ] );

        switch ( $name ) {
            case 'iarf_lms_settings': return self::resolve_settings( $action, $arguments );
            case 'iarf_lms_courses': return self::resolve_courses( $action, $arguments );
            case 'iarf_lms_syllabus': return self::resolve_syllabus( $action, $arguments );
            case 'iarf_lms_pages': return self::resolve_pages( $action, $arguments );
            case 'iarf_lms_resources': return self::resolve_resources( $action, $arguments );
            case 'iarf_lms_covers': return self::resolve_covers( $action, $arguments );
            case 'iarf_lms_translations': return self::resolve_translations( $action, $arguments );
            case 'iarf_lms_learning': return self::resolve_learning( $action, $arguments );
            case 'iarf_lms_assessments': return self::resolve_assessments( $action, $arguments );
            case 'iarf_lms_grading': return self::resolve_grading( $action, $arguments );
            case 'iarf_lms_certificates': return self::resolve_certificates( $action, $arguments );
            case 'iarf_lms_global_authors': return self::resolve_global_authors( $action, $arguments );
            case 'iarf_lms_staff': return self::resolve_staff( $action, $arguments );
            case 'iarf_lms_enrollments': return self::resolve_enrollments( $action, $arguments );
            case 'iarf_lms_media': return self::resolve_media( $action, $arguments );
        }
        return new WP_Error( 'iarf_mcp_invalid_lms_action', 'The LMS action is not mapped.', [ 'status' => 400 ] );
    }

    private static function resolve_settings( $action, array $args ) {
        if ( in_array( $action, [ 'read', 'projection' ], true ) ) {
            $valid = self::require_exact_keys( $args, [ 'action' ] );
            if ( is_wp_error( $valid ) ) return $valid;
            if ( 'projection' === $action ) {
                return self::operation( 'GET', '/iarf-lms/v1/partner-learning', [] );
            }
            return self::operation( 'GET', '/iarf-lms/v1/settings', [
                'query' => [ 'inspect_partner_learning' => true ],
                'fields' => [
                    'partner_learning_enabled',
                    'partner_learning_collection_id',
                    'partner_learning_ready',
                    'partner_learning_status',
                    'partner_learning_provider_count',
                    'partner_learning_item_count',
                    'partner_learning_collection_url',
                ],
            ] );
        }

        $required_keys = in_array( $action, [ 'configure', 'enable' ], true )
            ? [ 'action', 'collection_id', 'idempotency_key' ]
            : [ 'action', 'idempotency_key' ];
        $valid = self::require_exact_keys( $args, $required_keys );
        if ( is_wp_error( $valid ) ) return $valid;

        $idempotency_key = $args['idempotency_key'];
        if ( ! is_string( $idempotency_key ) || ! preg_match( '/^[A-Za-z0-9_.:-]{16,128}$/', $idempotency_key ) ) {
            return new WP_Error(
                'iarf_mcp_lms_idempotency_key_required',
                'A caller-stable idempotency_key of 16 to 128 safe characters is required for settings writes.',
                [ 'status' => 400, 'field' => 'idempotency_key' ]
            );
        }

        if ( in_array( $action, [ 'configure', 'enable' ], true ) ) {
            $collection_id = $args['collection_id'];
            $allows_null = 'configure' === $action;
            if ( ( null === $collection_id && ! $allows_null ) || ( null !== $collection_id && ( ! is_int( $collection_id ) || $collection_id <= 0 ) ) ) {
                return new WP_Error(
                    'iarf_mcp_lms_collection_id_invalid',
                    $allows_null ? 'collection_id must be a positive integer or null.' : 'collection_id must be a positive integer.',
                    [ 'status' => 400, 'field' => 'collection_id' ]
                );
            }
            if ( 'enable' === $action ) {
                $payload = [ 'partner_learning_enabled' => true, 'partner_learning_collection_id' => $collection_id ];
            } else {
                $payload = null === $collection_id
                    ? [ 'partner_learning_enabled' => false, 'partner_learning_collection_id' => null ]
                    : [ 'partner_learning_collection_id' => $collection_id ];
            }
        } else {
            $payload = [ 'partner_learning_enabled' => false ];
        }

        return [
            'admin_command' => 'lms.settings.update',
            'payload' => $payload,
            'idempotency_key' => $idempotency_key,
        ];
    }

    private static function require_exact_keys( array $args, array $expected ) {
        $actual = array_keys( $args );
        sort( $actual, SORT_STRING );
        sort( $expected, SORT_STRING );
        if ( $actual !== $expected ) {
            return new WP_Error(
                'iarf_mcp_invalid_lms_arguments',
                'Supply exactly the fields documented for this LMS settings action.',
                [ 'status' => 400 ]
            );
        }
        return true;
    }

    private static function resolve_courses( $action, $args ) {
        if ( 'list' === $action ) return self::operation( 'GET', '/iarf-lms/v1/courses', $args );
        if ( 'create' === $action ) return self::operation( 'POST', '/iarf-lms/v1/courses', $args );
        if ( 'library_candidates' === $action ) {
            $query = [];
            foreach ( [ 'search', 'page', 'per_page' ] as $key ) {
                if ( array_key_exists( $key, $args ) ) $query[ $key ] = $args[ $key ];
            }
            $args['query'] = $query;
            return self::operation( 'GET', '/iarf-lms/v1/import/candidates', $args );
        }
        if ( 'search_authors' === $action ) {
            $search = $args['search'] ?? null;
            if ( ! is_string( $search ) || '' === trim( $search ) ) {
                return new WP_Error( 'iarf_mcp_lms_author_search_required', 'An explicit non-empty author search term is required.', [ 'status' => 400, 'field' => 'search' ] );
            }
            $search = trim( sanitize_text_field( $search ) );
            if ( '' === $search ) {
                return new WP_Error( 'iarf_mcp_lms_author_search_required', 'An explicit non-empty author search term is required.', [ 'status' => 400, 'field' => 'search' ] );
            }
            $per_page = $args['per_page'] ?? 20;
            if ( ! is_int( $per_page ) || $per_page < 1 || $per_page > 50 ) {
                return new WP_Error( 'iarf_mcp_lms_author_search_page_invalid', 'per_page must be an integer from 1 through 50.', [ 'status' => 400, 'field' => 'per_page' ] );
            }
            $course_id = $args['course_id'] ?? 0;
            if ( ! is_int( $course_id ) || $course_id < 0 ) {
                return new WP_Error( 'iarf_mcp_lms_author_course_invalid', 'course_id must be a non-negative integer.', [ 'status' => 400, 'field' => 'course_id' ] );
            }
            return self::operation( 'GET', '/iarf-lms/v1/library/authors', [
                'query' => [ 'search' => $search, 'per_page' => $per_page, 'course_id' => $course_id, 'include_network_candidates' => true ],
            ] + array_intersect_key( $args, array_flip( [ 'fields', 'max_items' ] ) ) );
        }
        if ( 'ensure_author' === $action ) {
            $user_id = $args['user_id'] ?? 0;
            if ( ! is_int( $user_id ) || $user_id < 1 ) {
                return new WP_Error( 'iarf_mcp_lms_author_user_required', 'A positive integer user_id is required for ensure_author.', [ 'status' => 400, 'field' => 'user_id' ] );
            }
            $course_id = $args['course_id'] ?? 0;
            if ( ! is_int( $course_id ) || $course_id < 0 ) {
                return new WP_Error( 'iarf_mcp_lms_author_course_invalid', 'course_id must be a non-negative integer.', [ 'status' => 400, 'field' => 'course_id' ] );
            }
            $operation_args = array_intersect_key( $args, array_flip( [ 'fields', 'max_items' ] ) );
            $operation_args['body'] = [ 'user_id' => $user_id, 'course_id' => $course_id ];
            return self::operation( 'POST', '/iarf-lms/v1/library/authors/ensure-network-user/' . $user_id, $operation_args );
        }
        if ( 'import_from_library' === $action ) {
            $library_item_id = self::required_id( $args, 'library_item_id' );
            if ( is_wp_error( $library_item_id ) ) return $library_item_id;
            $args['body'] = array_merge( isset( $args['body'] ) && is_array( $args['body'] ) ? $args['body'] : [], [
                'library_item_id' => $library_item_id,
            ] );
            return self::operation( 'POST', '/iarf-lms/v1/import/execute', $args );
        }
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id;
        if ( 'delivery_preflight' === $action ) return self::operation( 'POST', $base . '/delivery/preflight', $args, true );
        if ( 'publication_cancel' === $action ) {
            $revision_id = self::required_id( $args, 'revision_id' );
            return is_wp_error( $revision_id ) ? $revision_id : self::operation( 'POST', $base . '/publication-requests/' . $revision_id . '/cancel', $args );
        }
        // Read-only draft-preview grants delegate to the same REST policies
        // as the management UI: manager-only grant lifecycle, no bearer
        // secrets, and draft reads only through ?view=working_draft.
        if ( 'preview_access_list' === $action ) return self::operation( 'GET', $base . '/preview-access', $args );
        if ( 'preview_access_grant' === $action ) return self::operation( 'POST', $base . '/preview-access', $args );
        if ( 'preview_access_revoke' === $action ) {
            $preview_user_id = self::required_id( $args, 'user_id' );
            if ( is_wp_error( $preview_user_id ) ) return $preview_user_id;
            return self::operation( 'DELETE', $base . '/preview-access/' . $preview_user_id, $args );
        }
        $map = [
            'get' => [ 'GET', $base ], 'update' => [ 'PATCH', $base ], 'delete' => [ 'DELETE', $base ],
            'management_summary' => [ 'GET', $base . '/management/summary' ],
            'publication_schema' => [ 'GET', $base . '/publication/schema' ],
            'publication_status' => [ 'GET', $base . '/publication' ],
            'publication_preview' => [ 'GET', $base . '/publication-preview' ],
            'publication_request' => [ 'POST', $base . '/publication-requests' ],
            'publication_withdraw' => [ 'POST', $base . '/publication/withdraw' ],
            'sync_metrics' => [ 'GET', $base . '/sync-metrics' ],
        ];
        if ( 'publication_request_status' === $action ) {
            $revision_id = self::required_id( $args, 'revision_id' );
            return is_wp_error( $revision_id ) ? $revision_id : self::operation( 'GET', $base . '/publication-requests/' . $revision_id, $args );
        }
        if ( 'retry_sync_job' === $action ) {
            $job_id = self::required_id( $args, 'job_id' );
            return is_wp_error( $job_id ) ? $job_id : self::operation( 'POST', $base . '/sync-jobs/' . $job_id . '/retry', $args );
        }
        return isset( $map[ $action ] ) ? self::operation( $map[ $action ][0], $map[ $action ][1], $args ) : self::unmapped();
    }

    private static function resolve_syllabus( $action, $args ) {
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id . '/syllabus';
        if ( 'get' === $action ) return self::operation( 'GET', $base, $args );
        if ( 'schema' === $action ) return self::operation( 'GET', $base . '/schema', $args );
        if ( 'preview_replace' === $action ) return self::operation( 'POST', $base . '/preview', $args, true );
        if ( 'replace' === $action ) return self::operation( 'POST', $base, $args );
        if ( in_array( $action, [ 'preview_create_item', 'create_item' ], true ) ) {
            if ( 'preview_create_item' === $action ) $args['body']['dry_run'] = true;
            return self::operation( 'POST', $base . '/items', $args );
        }
        if ( in_array( $action, [ 'preview_item_patch', 'update_item' ], true ) ) {
            $item_id = self::required_id( $args, 'syllabus_id' );
            if ( is_wp_error( $item_id ) ) return $item_id;
            if ( 'preview_item_patch' === $action ) $args['body']['dry_run'] = true;
            return self::operation( 'PATCH', $base . '/items/' . $item_id, $args );
        }
        if ( in_array( $action, [ 'preview_batch_patch', 'batch_update' ], true ) ) {
            if ( 'preview_batch_patch' === $action ) $args['body']['dry_run'] = true;
            return self::operation( 'PATCH', $base . '/items', $args );
        }
        if ( in_array( $action, [ 'preview_reorder', 'reorder' ], true ) ) {
            if ( 'preview_reorder' === $action ) $args['body']['dry_run'] = true;
            return self::operation( 'POST', $base . '/order', $args );
        }
        if ( 'structure' === $action ) {
            return self::operation( 'GET', $base . '/structure', $args );
        }
        if ( in_array( $action, [ 'preview_structure', 'save_structure' ], true ) ) {
            if ( 'preview_structure' === $action ) $args['body']['dry_run'] = true;
            return self::operation( 'PUT', $base . '/structure', $args );
        }
        if ( in_array( $action, [ 'structure_translations', 'save_structure_translations' ], true ) ) {
            $language = self::required_language( $args );
            if ( is_wp_error( $language ) ) return $language;
            if ( 'structure_translations' === $action ) {
                // The GET takes the language as a query parameter; the save has it in
                // the path, as the page translations do.
                $args['query'] = array_merge( isset( $args['query'] ) && is_array( $args['query'] ) ? $args['query'] : [], [ 'language' => $language ] );
                return self::operation( 'GET', $base . '/structure/translations', $args );
            }
            return self::operation( 'PUT', $base . '/structure/translations/' . $language, $args );
        }
        return self::unmapped();
    }

    private static function resolve_pages( $action, $args ) {
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id;
        if ( 'list' === $action ) return self::operation( 'GET', $base . '/pages', $args );
        if ( 'schema' === $action ) return self::operation( 'GET', $base . '/pages/schema', $args );
        if ( 'preview_save' === $action && empty( $args['page_id'] ) ) {
            $unit_id = self::required_id( $args, 'syllabus_id' );
            if ( is_wp_error( $unit_id ) ) return $unit_id;
            $args['body']['dry_run'] = true;
            return self::operation( 'POST', $base . '/syllabus/' . $unit_id . '/pages', $args );
        }
        if ( in_array( $action, [ 'create', 'reorder' ], true ) ) {
            $unit_id = self::required_id( $args, 'syllabus_id' );
            if ( is_wp_error( $unit_id ) ) return $unit_id;
            return self::operation( 'POST', $base . '/syllabus/' . $unit_id . ( 'create' === $action ? '/pages' : '/pages/order' ), $args );
        }
        $page_id = self::required_id( $args, 'page_id' );
        if ( is_wp_error( $page_id ) ) return $page_id;
        if ( 'start_figure_upload' === $action ) {
            return self::operation( 'POST', $base . '/pages/' . $page_id . '/figures/uploads', $args, false, self::FIGURE_UPLOAD_CAPABILITY );
        }
        if ( 'complete_figure_upload' === $action ) {
            return self::operation( 'POST', $base . '/pages/' . $page_id . '/figures/uploads/complete', $args, false, self::FIGURE_UPLOAD_CAPABILITY );
        }
        if ( in_array( $action, [ 'translations', 'save_translation', 'set_translation_ready' ], true ) ) {
            $translations_path = $base . '/pages/' . $page_id . '/translations';
            if ( 'translations' === $action ) {
                $language = $args['language'] ?? null;
                if ( null === $language || '' === trim( (string) $language ) ) {
                    return self::operation( 'GET', $translations_path, $args );
                }
                $language = self::required_language( $args );
                if ( is_wp_error( $language ) ) return $language;
                return self::operation( 'GET', $translations_path . '/' . $language, $args );
            }
            $language = self::required_language( $args );
            if ( is_wp_error( $language ) ) return $language;
            $path = $translations_path . '/' . $language;
            if ( 'save_translation' === $action ) {
                return self::operation( 'PUT', $path, $args );
            }
            if ( ! array_key_exists( 'ready', $args ) || ! is_bool( $args['ready'] ) ) {
                return new WP_Error( 'iarf_mcp_lms_ready_required', 'ready must be true or false for set_translation_ready.', [ 'status' => 400, 'field' => 'ready' ] );
            }
            $args['body']['status'] = $args['ready'] ? 'ready' : 'draft';
            return self::operation( 'POST', $path . '/status', $args );
        }
        $path = $base . '/pages/' . $page_id;
        if ( 'get' === $action ) return self::operation( 'GET', $path, $args );
        if ( 'delete' === $action ) return self::operation( 'DELETE', $path, $args );
        if ( 'preview_save' === $action ) $args['body']['dry_run'] = true;
        return self::operation( 'PUT', $path, $args );
    }

    private static function resolve_resources( $action, $args ) {
        $course_id = self::resource_positive_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id . '/resources';

        if ( 'list' === $action ) {
            $allowed_keys = array_key_exists( 'query', $args ) ? [ 'action', 'course_id', 'query' ] : [ 'action', 'course_id' ];
            $exact = self::resource_exact_keys( $args, $allowed_keys );
            if ( is_wp_error( $exact ) ) return $exact;
            $query = $args['query'] ?? [];
            if ( ! is_array( $query ) ) return self::resource_error( 'query must be an object.' );
            $exact_query = self::resource_exact_keys( $query, array_keys( $query ) );
            if ( is_wp_error( $exact_query ) ) return $exact_query;
            foreach ( $query as $key => $value ) {
                if ( ! in_array( $key, [ 'syllabus_id', 'page', 'per_page' ], true ) ) return self::resource_error( 'query contains an unsupported resource filter.' );
                if ( ! is_int( $value ) ) return self::resource_error( $key . ' must be an integer.' );
                if ( 'syllabus_id' === $key && $value < 0 ) return self::resource_error( 'syllabus_id must be non-negative.' );
                if ( 'page' === $key && $value < 1 ) return self::resource_error( 'page must be positive.' );
                if ( 'per_page' === $key && ( $value < 1 || $value > 100 ) ) return self::resource_error( 'per_page must be between 1 and 100.' );
            }
            return self::operation( 'GET', $base, [ 'query' => $query ] );
        }

        if ( 'search_library' === $action ) {
            $exact = self::resource_exact_keys( $args, [ 'action', 'course_id', 'query' ] );
            if ( is_wp_error( $exact ) ) return $exact;
            $query = $args['query'] ?? null;
            if ( ! is_array( $query ) ) return self::resource_error( 'query must be an object.' );
            $allowed = [ 'search' ];
            if ( array_key_exists( 'per_page', $query ) ) $allowed[] = 'per_page';
            if ( array_key_exists( 'scope', $query ) ) $allowed[] = 'scope';
            $exact = self::resource_exact_keys( $query, $allowed );
            if ( is_wp_error( $exact ) ) return $exact;
            $search = $query['search'] ?? null;
            if ( ! is_string( $search ) || 1 !== preg_match( '//u', $search ) ) return self::resource_error( 'query.search must be a string.' );
            $scope = $query['scope'] ?? 'catalogue';
            if ( ! in_array( $scope, [ 'catalogue', 'private' ], true ) ) return self::resource_error( 'query.scope must be catalogue or private.' );
            $length = self::resource_text_length( trim( $search ) );
            if ( ( 'catalogue' === $scope && $length < 2 ) || $length > 200 ) return self::resource_error( 'query.search must contain 2 to 200 characters.' );
            if ( isset( $query['per_page'] ) && ( ! is_int( $query['per_page'] ) || $query['per_page'] < 1 || $query['per_page'] > 12 ) ) return self::resource_error( 'query.per_page must be between 1 and 12.' );
            $query['search'] = trim( $search );
            return self::operation( 'GET', $base . '/library', [ 'query' => $query ] );
        }

        if ( in_array( $action, [ 'navigation', 'prepare_navigation' ], true ) ) {
            $exact = self::resource_exact_keys( $args, [ 'action', 'course_id', 'version_id' ] );
            if ( is_wp_error( $exact ) ) return $exact;
            $version_id = self::resource_positive_id( $args, 'version_id' );
            if ( is_wp_error( $version_id ) ) return $version_id;
            $method = 'navigation' === $action ? 'GET' : 'POST';
            return self::operation( $method, $base . '/navigation/' . $version_id, $args );
        }

        if ( 'resolve_start' === $action ) {
            $exact = self::resource_exact_keys( $args, [ 'action', 'course_id', 'version_id', 'body' ] );
            if ( is_wp_error( $exact ) ) return $exact;
            $version_id = self::resource_positive_id( $args, 'version_id' );
            if ( is_wp_error( $version_id ) ) return $version_id;
            $body = $args['body'] ?? null;
            if ( ! is_array( $body ) ) return self::resource_error( 'body must be an object.' );
            $exact = self::resource_exact_keys( $body, [ 'toc_entry_id', 'toc_revision', 'source_fingerprint' ] );
            if ( is_wp_error( $exact ) ) return $exact;
            foreach ( [ 'toc_entry_id' => '/\Atoc_[a-f0-9]{24}\z/', 'toc_revision' => '/\A[a-f0-9]{64}\z/', 'source_fingerprint' => '/\A[a-f0-9]{64}\z/' ] as $field => $pattern ) {
                if ( ! is_string( $body[$field] ) || ! preg_match( $pattern, $body[$field] ) ) return self::resource_error( $field . ' is invalid.' );
            }
            return self::operation( 'POST', $base . '/navigation/' . $version_id . '/resolve', [ 'body' => $body ] );
        }

        if ( 'prepare_upload' === $action ) {
            $exact = self::resource_exact_keys( $args, [ 'action', 'course_id', 'body' ] );
            if ( is_wp_error( $exact ) ) return $exact;
            $body = $args['body'] ?? null;
            if ( ! is_array( $body ) ) return self::resource_error( 'body must be an object.' );
            $valid = self::validate_resource_upload_prepare_body( $body );
            if ( is_wp_error( $valid ) ) return $valid;
            return self::operation( 'POST', $base . '/uploads', [ 'body' => $body ], false, self::RESOURCE_UPLOAD_CAPABILITY );
        }

        if ( in_array( $action, [ 'inspect_upload', 'complete_upload', 'cancel_upload' ], true ) ) {
            $needs_body = in_array( $action, [ 'complete_upload', 'cancel_upload' ], true );
            $expected = $needs_body ? [ 'action', 'course_id', 'operation_id', 'body' ] : [ 'action', 'course_id', 'operation_id' ];
            $exact = self::resource_exact_keys( $args, $expected );
            if ( is_wp_error( $exact ) ) return $exact;
            $operation_id = $args['operation_id'] ?? null;
            if ( ! is_string( $operation_id ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $operation_id ) ) return self::resource_error( 'operation_id must be a 64-character hexadecimal identifier.' );
            $path = $base . '/uploads/' . strtolower( $operation_id );
            if ( ! $needs_body ) return self::operation( 'GET', $path, $args, false, self::RESOURCE_UPLOAD_CAPABILITY );
            $body = $args['body'] ?? null;
            if ( ! is_array( $body ) ) return self::resource_error( 'body must be an object.' );
            $valid = self::validate_resource_upload_action_body( $body );
            if ( is_wp_error( $valid ) ) return $valid;
            $suffix = 'complete_upload' === $action ? '/complete' : '/cancel';
            return self::operation( 'POST', $path . $suffix, [ 'body' => $body ], false, self::RESOURCE_UPLOAD_CAPABILITY );
        }

        if ( 'get' === $action ) {
            $exact = self::resource_exact_keys( $args, [ 'action', 'course_id', 'resource_id' ] );
            if ( is_wp_error( $exact ) ) return $exact;
            $resource_id = self::resource_positive_id( $args, 'resource_id' );
            return is_wp_error( $resource_id )
                ? $resource_id
                : self::operation( 'GET', $base . '/' . $resource_id, $args );
        }

        $resource_id = 0;
        if ( 'create' === $action ) {
            $exact = self::resource_exact_keys( $args, [ 'action', 'course_id', 'body' ] );
            $method = 'POST';
            $path = $base;
        } else {
            $exact = self::resource_exact_keys( $args, [ 'action', 'course_id', 'resource_id', 'body' ] );
            $resource_id = self::resource_positive_id( $args, 'resource_id' );
            if ( is_wp_error( $resource_id ) ) return $resource_id;
            $method = 'update' === $action ? 'PATCH' : 'DELETE';
            $path = $base . '/' . $resource_id;
        }
        if ( is_wp_error( $exact ) ) return $exact;
        $body = $args['body'] ?? null;
        if ( ! is_array( $body ) ) return self::resource_error( 'body must be an object.' );
        $valid = self::validate_resource_body( $body, $action );
        if ( is_wp_error( $valid ) ) return $valid;
        return self::operation( $method, $path, [ 'body' => $body ] );
    }

    private static function validate_resource_body( array $body, $action ) {
        $required = [ 'expected_revision', 'idempotency_key' ];
        $metadata = [ 'title', 'description', 'url', 'library_item_id', 'library_version_id', 'library_sync_mode', 'document_options', 'reading_starts' ];
        if ( 'create' === $action ) $metadata[] = 'private_library_item_id';
        $allowed = 'detach' === $action ? $required : array_merge( $required, $metadata, 'create' === $action ? [ 'syllabus_id' ] : [] );
        foreach ( array_keys( $body ) as $key ) {
            if ( ! in_array( $key, $allowed, true ) ) return self::resource_error( 'body contains an unsupported resource field.' );
        }
        foreach ( $required as $key ) {
            if ( ! array_key_exists( $key, $body ) ) return self::resource_error( $key . ' is required.' );
        }
        if ( ! is_int( $body['expected_revision'] ) || $body['expected_revision'] < 1 ) return self::resource_error( 'expected_revision must be a positive integer.' );
        if ( ! is_string( $body['idempotency_key'] ) || ! preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/', $body['idempotency_key'] ) ) return self::resource_error( 'idempotency_key must contain 16-128 letters, numbers, dots, underscores, colons, or hyphens.' );
        if ( 'create' === $action && ( ! isset( $body['title'] ) || ! is_string( $body['title'] ) || '' === trim( $body['title'] ) ) ) return self::resource_error( 'create requires a non-empty title.' );
        if ( array_key_exists( 'syllabus_id', $body ) && ( ! is_int( $body['syllabus_id'] ) || $body['syllabus_id'] < 0 ) ) return self::resource_error( 'syllabus_id must be a non-negative integer.' );
        foreach ( [ 'title', 'description', 'url' ] as $field ) {
            if ( array_key_exists( $field, $body ) && ! is_string( $body[$field] ) ) return self::resource_error( $field . ' must be a string.' );
        }
        if ( array_key_exists( 'library_item_id', $body ) && ( ! is_int( $body['library_item_id'] ) || $body['library_item_id'] < 0 ) ) return self::resource_error( 'library_item_id must be a non-negative integer.' );
        if ( array_key_exists( 'library_version_id', $body ) && ( ! is_int( $body['library_version_id'] ) || $body['library_version_id'] < 1 ) ) return self::resource_error( 'library_version_id must be a positive integer.' );
        if ( array_key_exists( 'library_sync_mode', $body ) && ( ! is_string( $body['library_sync_mode'] ) || ! in_array( $body['library_sync_mode'], [ 'owned', 'linked' ], true ) ) ) return self::resource_error( 'library_sync_mode must be owned or linked.' );
        if ( array_key_exists( 'document_options', $body ) && ( ! is_array( $body['document_options'] ) || ! self::resource_is_list( $body['document_options'] ) ) ) return self::resource_error( 'document_options must be an array.' );
        if ( array_key_exists( 'private_library_item_id', $body ) ) {
            if ( ! is_int( $body['private_library_item_id'] ) || $body['private_library_item_id'] < 1
                || ! is_int( $body['library_version_id'] ?? null ) || $body['library_version_id'] < 1
                || 0 !== ( $body['library_item_id'] ?? null ) || 'owned' !== ( $body['library_sync_mode'] ?? null )
                || ( array_key_exists( 'url', $body ) && '' !== $body['url'] )
                || ( array_key_exists( 'document_options', $body ) && [] !== $body['document_options'] ) ) return self::resource_error( 'A private Library copy requires an exact source version, owned mode and Library item zero without a URL or document alternatives.' );
        }
        if ( array_key_exists( 'reading_starts', $body ) ) {
            if ( ! is_array( $body['reading_starts'] ) || ! self::resource_is_list( $body['reading_starts'] ) || count( $body['reading_starts'] ) > 20 ) return self::resource_error( 'reading_starts must be a list of at most 20 entries.' );
            foreach ( $body['reading_starts'] as $entry ) {
                if ( ! is_array( $entry ) ) return self::resource_error( 'Each reading_starts entry must be an object.' );
                $exact = self::resource_exact_keys( $entry, [ 'version_id', 'toc_entry_id', 'toc_revision', 'source_fingerprint' ] );
                if ( is_wp_error( $exact ) ) return $exact;
                if ( ! is_int( $entry['version_id'] ) || $entry['version_id'] < 1
                    || ! is_string( $entry['toc_entry_id'] ) || ! preg_match( '/\Atoc_[a-f0-9]{24}\z/', $entry['toc_entry_id'] )
                    || ! is_string( $entry['toc_revision'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $entry['toc_revision'] )
                    || ! is_string( $entry['source_fingerprint'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $entry['source_fingerprint'] ) ) return self::resource_error( 'A reading_starts entry is invalid.' );
            }
        }
        return true;
    }

    private static function validate_resource_upload_prepare_body( array $body ) {
        $allowed = [ 'title', 'description', 'syllabus_id', 'file_name', 'file_type', 'file_size', 'expected_sha256', 'language', 'expected_revision', 'idempotency_key' ];
        foreach ( array_keys( $body ) as $key ) if ( ! in_array( $key, $allowed, true ) ) return self::resource_error( 'body contains an unsupported resource upload field.' );
        foreach ( [ 'title', 'syllabus_id', 'file_name', 'file_type', 'file_size', 'expected_revision', 'idempotency_key' ] as $key ) if ( ! array_key_exists( $key, $body ) ) return self::resource_error( $key . ' is required.' );
        foreach ( [ 'title', 'file_name', 'file_type', 'idempotency_key' ] as $key ) if ( ! is_string( $body[$key] ) ) return self::resource_error( $key . ' must be a string.' );
        if ( isset( $body['description'] ) && ! is_string( $body['description'] ) ) return self::resource_error( 'description must be a string.' );
        if ( ! is_int( $body['syllabus_id'] ) || $body['syllabus_id'] < 0 || ! is_int( $body['file_size'] ) || $body['file_size'] < 1 || $body['file_size'] > 104857600 || ! is_int( $body['expected_revision'] ) || $body['expected_revision'] < 1 ) return self::resource_error( 'syllabus_id, file_size, and expected_revision must be valid integers.' );
        if ( '' === trim( $body['title'] ) || strlen( $body['title'] ) > 500 ) return self::resource_error( 'title must be non-empty and at most 500 characters.' );
        if ( strlen( $body['file_name'] ) > 255 || false !== strpos( $body['file_name'], '/' ) || false !== strpos( $body['file_name'], '\\' ) || false !== strpos( $body['file_name'], '..' ) ) return self::resource_error( 'file_name must be a safe basename.' );
        $extension = strtolower( (string) pathinfo( $body['file_name'], PATHINFO_EXTENSION ) );
        if ( ! ( 'pdf' === $extension && 'application/pdf' === $body['file_type'] ) && ! ( 'epub' === $extension && 'application/epub+zip' === $body['file_type'] ) ) return self::resource_error( 'file_type must match a PDF or EPUB filename.' );
        if ( isset( $body['expected_sha256'] ) && ( ! is_string( $body['expected_sha256'] ) || ! preg_match( '/\A[a-fA-F0-9]{64}\z/', $body['expected_sha256'] ) ) ) return self::resource_error( 'expected_sha256 must contain 64 hexadecimal characters.' );
        if ( isset( $body['language'] ) && ( ! is_string( $body['language'] ) || strlen( $body['language'] ) < 2 || strlen( $body['language'] ) > 35 ) ) return self::resource_error( 'language must be a bounded BCP 47 tag.' );
        if ( ! preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/', $body['idempotency_key'] ) ) return self::resource_error( 'idempotency_key must contain 16-128 allowed characters.' );
        return true;
    }

    private static function validate_resource_upload_action_body( array $body ) {
        $exact = self::resource_exact_keys( $body, [ 'expected_revision', 'idempotency_key' ] );
        if ( is_wp_error( $exact ) ) return $exact;
        if ( ! is_int( $body['expected_revision'] ) || $body['expected_revision'] < 1 || ! is_string( $body['idempotency_key'] ) || ! preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/', $body['idempotency_key'] ) ) return self::resource_error( 'expected_revision and idempotency_key are required and valid.' );
        return true;
    }

    private static function resource_text_length( $value ) {
        if ( function_exists( 'mb_strlen' ) ) return mb_strlen( (string) $value, 'UTF-8' );
        $length = preg_match_all( '/./us', (string) $value );
        return false === $length ? strlen( (string) $value ) : $length;
    }

    private static function resource_positive_id( array $args, $key ) {
        $value = $args[$key] ?? null;
        return is_int( $value ) && $value > 0
            ? $value
            : self::resource_error( $key . ' must be a positive integer.' );
    }

    private static function resource_exact_keys( array $args, array $expected ) {
        $actual = array_keys( $args );
        sort( $actual, SORT_STRING );
        sort( $expected, SORT_STRING );
        return $actual === $expected ? true : self::resource_error( 'Supply exactly the fields documented for this resource action.' );
    }

    private static function resource_is_list( array $value ) {
        return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
    }

    private static function resource_error( $message ) {
        return new WP_Error( 'iarf_mcp_invalid_resource_arguments', $message, [ 'status' => 400 ] );
    }

    private static function resolve_covers( $action, $args ) {
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id . '/covers';
        if ( 'get' === $action ) return self::operation( 'GET', $base, $args );
        if ( 'schema' === $action ) return self::operation( 'GET', $base . '/schema', $args );
        if ( 'update' === $action ) return self::operation( 'PATCH', $base, $args );
        if ( 'import_image' === $action ) return self::operation( 'POST', $base . '/import', $args );
        if ( 'start_upload' === $action ) return self::operation( 'POST', $base . '/uploads', $args, false, self::COVER_UPLOAD_CAPABILITY );
        if ( 'complete_upload' === $action ) return self::operation( 'POST', $base . '/uploads/complete', $args, false, self::COVER_UPLOAD_CAPABILITY );
        return self::unmapped();
    }

    private static function resolve_translations( $action, $args ) {
        if ( 'language_registry' === $action ) return self::operation( 'GET', '/iarf-lms/v1/languages', $args );
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id;
        if ( 'course_languages' === $action ) return self::operation( 'GET', $base . '/languages', $args );
        if ( 'update_course_languages' === $action ) return self::operation( 'PUT', $base . '/languages', $args );
        if ( 'assignees' === $action ) return self::operation( 'GET', $base . '/translation-assignees', $args );
        if ( 'localizations' === $action ) return self::operation( 'GET', $base . '/localizations', $args );
        if ( in_array( $action, [ 'import_subtitle_text', 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft' ], true ) ) {
            $entity_type = sanitize_key( (string) ( $args['entity_type'] ?? '' ) );
            if ( ! in_array( $entity_type, [ 'course', 'syllabus', 'attachment' ], true ) ) {
                return new WP_Error( 'iarf_mcp_lms_entity_type_required', 'entity_type is required for subtitle language actions.', [ 'status' => 400, 'field' => 'entity_type' ] );
            }
            $entity_id = self::required_id( $args, 'entity_id' );
            if ( is_wp_error( $entity_id ) ) return $entity_id;
            $subtitle_language = self::required_language( $args );
            if ( is_wp_error( $subtitle_language ) ) return $subtitle_language;
            if ( 'import_subtitle_text' === $action ) {
                return self::operation( 'POST', $base . '/subtitle-import/' . rawurlencode( $entity_type ) . '/' . $entity_id . '/' . rawurlencode( $subtitle_language ), $args );
            }
            $workspace = $base . '/subtitle-workspace/' . rawurlencode( $entity_type ) . '/' . $entity_id . '/' . rawurlencode( $subtitle_language );
            if ( 'subtitle_workspace' === $action ) { $args['query']['response_mode'] = $args['query']['response_mode'] ?? 'summary'; return self::operation( 'GET', $workspace, $args ); }
            if ( 'save_subtitle_draft' === $action ) return self::operation( 'PUT', $workspace, $args );
            return self::operation( 'POST', $workspace . '/apply', $args );
        }
        $language = self::required_language( $args );
        if ( in_array( $action, [ 'workspace', 'save_drafts', 'transition_batch', 'update_unit', 'transition_unit' ], true ) && is_wp_error( $language ) ) return $language;
        if ( 'workspace' === $action ) return self::operation( 'GET', $base . '/translation-workspace/' . rawurlencode( $language ), $args );
        if ( 'save_drafts' === $action ) return self::operation( 'PATCH', $base . '/translation-workspace/' . rawurlencode( $language ) . '/drafts', $args );
        if ( 'transition_batch' === $action ) return self::operation( 'POST', $base . '/translation-workspace/' . rawurlencode( $language ) . '/transition', $args );
        if ( in_array( $action, [ 'update_source', 'update_unit', 'transition_unit' ], true ) ) {
            $entity_type = (string) ( $args['entity_type'] ?? '' );
            if ( ! in_array( $entity_type, [ 'course', 'syllabus', 'attachment' ], true ) ) return new WP_Error( 'iarf_mcp_lms_entity_required', 'entity_type must be course, syllabus, or attachment.', [ 'status' => 400 ] );
            $entity_id = self::required_id( $args, 'entity_id' );
            if ( is_wp_error( $entity_id ) ) return $entity_id;
            if ( 'update_source' === $action ) return self::operation( 'PATCH', $base . '/translation-source/' . $entity_type . '/' . $entity_id, $args );
            $path = $base . '/localizations/' . $entity_type . '/' . $entity_id . '/' . rawurlencode( $language );
            return self::operation( 'transition_unit' === $action ? 'POST' : 'PATCH', $path . ( 'transition_unit' === $action ? '/transition' : '' ), $args );
        }
        return self::unmapped();
    }

    private static function resolve_learning( $action, $args ) {
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id . '/management';
        $map = [
            'profile' => [ 'GET', $base . '/learning-profile' ], 'update_profile' => [ 'PUT', $base . '/learning-profile' ],
            'summary' => [ 'GET', $base . '/summary' ], 'participants' => [ 'GET', $base . '/participants' ],
            'completion_rules' => [ 'GET', $base . '/completion-rules' ], 'preview_completion_rules' => [ 'POST', $base . '/completion-rules/preview', true ],
            'save_completion_rules' => [ 'PUT', $base . '/completion-rules' ], 'management_activity' => [ 'GET', $base . '/activity' ],
        ];
        if ( in_array( $action, [ 'participant', 'participant_evidence' ], true ) ) {
            $user_id = self::required_id( $args, 'user_id' );
            if ( is_wp_error( $user_id ) ) return $user_id;
            return self::operation( 'participant_evidence' === $action ? 'PATCH' : 'GET', $base . '/participants/' . $user_id . ( 'participant_evidence' === $action ? '/evidence' : '' ), $args );
        }
        return isset( $map[ $action ] ) ? self::operation( $map[ $action ][0], $map[ $action ][1], $args, ! empty( $map[ $action ][2] ) ) : self::unmapped();
    }

    private static function resolve_assessments( $action, $args ) {
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id . '/management';
        if ( 'list' === $action ) return self::operation( 'GET', $base . '/assessments', $args );
        if ( 'create' === $action ) return self::operation( 'POST', $base . '/assessments', $args );
        if ( 'list_placements' === $action ) return self::operation( 'GET', $base . '/assessment-placements', $args );
        if ( 'create_placement' === $action ) return self::operation( 'POST', $base . '/assessment-placements', $args );
        if ( in_array( $action, [ 'get', 'update', 'delete', 'preview', 'validate' ], true ) ) {
            $id = self::required_id( $args, 'assessment_id' );
            if ( is_wp_error( $id ) ) return $id;
            $path = $base . '/assessments/' . $id;
            // The placement the preview takes its limits from is a top-level argument of this tool; the route reads it from the body.
            if ( 'preview' === $action && isset( $args['placement_id'] ) ) $args['body'] = array_merge( (array) ( $args['body'] ?? [] ), [ 'placement_id' => (int) $args['placement_id'] ] );
            if ( in_array( $action, [ 'preview', 'validate' ], true ) ) return self::operation( 'POST', $path . '/' . $action, $args );
            return self::operation( [ 'get' => 'GET', 'update' => 'PATCH', 'delete' => 'DELETE' ][ $action ], $path, $args );
        }
        if ( in_array( $action, [ 'update_placement', 'delete_placement' ], true ) ) {
            $id = self::required_id( $args, 'placement_id' );
            if ( is_wp_error( $id ) ) return $id;
            return self::operation( 'update_placement' === $action ? 'PATCH' : 'DELETE', $base . '/assessment-placements/' . $id, $args );
        }
        return self::unmapped();
    }

    private static function resolve_grading( $action, $args ) {
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id . '/management/grading';
        if ( 'queue' === $action ) return self::operation( 'GET', $base . '/queue', $args );
        $attempt_id = self::required_id( $args, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        $path = $base . '/attempts/' . $attempt_id;
        if ( 'attempt' === $action ) return self::operation( 'GET', $path, $args );
        $suffix = [ 'save_draft' => 'draft', 'finalize' => 'finalize', 'return' => 'return', 'reopen' => 'reopen' ][ $action ] ?? '';
        return $suffix ? self::operation( 'save_draft' === $action ? 'PATCH' : 'POST', $path . '/' . $suffix, $args ) : self::unmapped();
    }

    private static function resolve_certificates( $action, $args ) {
        if ( 'verify' === $action ) {
            $code = strtolower( (string) ( $args['public_code'] ?? '' ) );
            if ( ! preg_match( '/^[a-f0-9]{32}$/', $code ) ) return new WP_Error( 'iarf_mcp_certificate_code_required', 'A 32-character hexadecimal public_code is required.', [ 'status' => 400 ] );
            return self::operation( 'GET', '/iarf-lms/v1/certificates/verify/' . rawurlencode( $code ), $args );
        }
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id . '/management';
        if ( 'list_templates' === $action ) return self::operation( 'GET', $base . '/certificate-templates', $args );
        if ( 'create_template' === $action ) return self::operation( 'POST', $base . '/certificate-templates', $args );
        if ( 'list_awards' === $action ) return self::operation( 'GET', $base . '/certificates', $args );
        if ( 'issue' === $action ) return self::operation( 'POST', $base . '/certificates', $args );
        if ( in_array( $action, [ 'revise_template', 'publish_template' ], true ) ) {
            $id = self::required_id( $args, 'template_id' );
            if ( is_wp_error( $id ) ) return $id;
            return self::operation( 'revise_template' === $action ? 'PATCH' : 'POST', $base . '/certificate-templates/' . $id . ( 'publish_template' === $action ? '/publish' : '' ), $args );
        }
        if ( 'revoke' === $action ) {
            $id = self::required_id( $args, 'award_id' );
            return is_wp_error( $id ) ? $id : self::operation( 'POST', $base . '/certificates/' . $id . '/revoke', $args );
        }
        return self::unmapped();
    }

    private static function resolve_staff( $action, $args ) {
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id . '/management';
        if ( 'list' === $action ) return self::operation( 'GET', $base . '/staff', $args );
        if ( 'candidates' === $action ) return self::operation( 'GET', $base . '/staff-candidates', $args );
        if ( 'assign' === $action ) return self::operation( 'POST', $base . '/staff', $args );
        $user_id = self::required_id( $args, 'user_id' );
        if ( is_wp_error( $user_id ) ) return $user_id;
        return self::operation( 'update' === $action ? 'PATCH' : 'DELETE', $base . '/staff/' . $user_id, $args );
    }

    private static function resolve_global_authors( $action, $args ) {
        if ( 'list' === $action ) return self::operation( 'GET', '/iarf-lms/v1/admin/instructors', $args );
        if ( 'candidates' === $action ) return self::operation( 'GET', '/iarf-lms/v1/admin/instructor-candidates', $args );

        $user_id = self::required_id( $args, 'user_id' );
        if ( is_wp_error( $user_id ) ) return $user_id;
        if ( 'grant' === $action ) {
            $args['body'] = array_merge(
                isset( $args['body'] ) && is_array( $args['body'] ) ? $args['body'] : [],
                [ 'user_id' => $user_id ]
            );
            return self::operation( 'POST', '/iarf-lms/v1/admin/instructors', $args );
        }
        return self::operation( 'DELETE', '/iarf-lms/v1/admin/instructors/' . $user_id, $args );
    }

    private static function resolve_enrollments( $action, $args ) {
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id . '/enrollments';
        if ( 'list' === $action ) return self::operation( 'GET', $base, $args );
        if ( 'add' === $action ) {
            if ( isset( $args['user_ids'] ) ) $args['body'] = [ 'user_ids' => $args['user_ids'] ];
            return self::operation( 'POST', '/iarf-lms/v1/courses/' . $course_id . '/management/enrollments', $args );
        }
        $user_id = self::required_id( $args, 'user_id' );
        return is_wp_error( $user_id ) ? $user_id : self::operation( 'POST', $base . '/' . $user_id, $args );
    }

    private static function resolve_media( $action, $args ) {
        if ( 'pandrator_status' === $action ) return self::operation( 'GET', '/iarf-lms/v1/admin/pandrator-status', $args );
        if ( 'pandrator_retry' === $action ) return self::operation( 'POST', '/iarf-lms/v1/admin/pandrator-retry', $args );
        $course_id = self::required_id( $args, 'course_id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $base = '/iarf-lms/v1/courses/' . $course_id;
        if ( 'list_tracks' === $action ) return self::operation( 'GET', $base . '/media-tracks', $args );
        if ( 'create_track' === $action ) return self::operation( 'POST', $base . '/media-tracks', $args );
        if ( 'import_course_image' === $action ) return self::operation( 'POST', $base . '/image-import', $args );
        if ( 'link_youtube' === $action ) return self::operation( 'POST', $base . '/media-uploads/youtube/link', $args );
        if ( 'adopt_drive' === $action ) return self::operation( 'POST', $base . '/media-uploads/google-drive/adopt', $args );
        if ( 'start_drive_upload' === $action ) return self::operation( 'POST', $base . '/media-uploads/google-drive', $args, false, self::RESUMABLE_UPLOAD_CAPABILITY );
        if ( 'complete_drive_upload' === $action ) return self::operation( 'POST', $base . '/media-uploads/google-drive/complete', $args, false, self::RESUMABLE_UPLOAD_CAPABILITY );
        if ( 'start_youtube_upload' === $action ) return self::operation( 'POST', $base . '/media-uploads/youtube', $args, false, self::RESUMABLE_UPLOAD_CAPABILITY );
        if ( 'claim_youtube_upload' === $action ) return self::operation( 'POST', $base . '/media-uploads/youtube/claim', $args, false, self::RESUMABLE_UPLOAD_CAPABILITY );
        if ( 'import_subtitle_text' === $action ) {
            $entity_type = sanitize_key( (string) ( $args['entity_type'] ?? '' ) );
            if ( ! in_array( $entity_type, [ 'course', 'syllabus', 'attachment' ], true ) ) return new WP_Error( 'iarf_mcp_lms_entity_type_required', 'entity_type is required for subtitle import.', [ 'status' => 400, 'field' => 'entity_type' ] );
            $entity_id = self::required_id( $args, 'entity_id' );
            if ( is_wp_error( $entity_id ) ) return $entity_id;
            $language = self::required_language( $args );
            if ( is_wp_error( $language ) ) return $language;
            return self::operation( 'POST', $base . '/subtitle-import/' . rawurlencode( $entity_type ) . '/' . $entity_id . '/' . rawurlencode( $language ), $args );
        }
        if ( in_array( $action, [ 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft' ], true ) ) {
            $entity_type = sanitize_key( (string) ( $args['entity_type'] ?? '' ) );
            if ( ! in_array( $entity_type, [ 'course', 'syllabus', 'attachment' ], true ) ) {
                return new WP_Error( 'iarf_mcp_lms_entity_type_required', 'entity_type is required for subtitle workspace actions.', [ 'status' => 400, 'field' => 'entity_type' ] );
            }
            $entity_id = self::required_id( $args, 'entity_id' );
            if ( is_wp_error( $entity_id ) ) return $entity_id;
            $language = self::required_language( $args );
            if ( is_wp_error( $language ) ) return $language;
            $workspace = $base . '/subtitle-workspace/' . rawurlencode( $entity_type ) . '/' . $entity_id . '/' . rawurlencode( $language );
            if ( 'subtitle_workspace' === $action ) { $args['query']['response_mode'] = $args['query']['response_mode'] ?? 'summary'; return self::operation( 'GET', $workspace, $args ); }
            if ( 'save_subtitle_draft' === $action ) return self::operation( 'PUT', $workspace, $args );
            return self::operation( 'POST', $workspace . '/apply', $args );
        }
        if ( 'bind_pandrator' === $action ) return self::operation( 'POST', $base . '/pandrator-binding', $args );
        if ( 'unbind_pandrator' === $action ) return self::operation( 'POST', $base . '/pandrator-binding/unbind', $args );
        if ( 'fetch_pandrator_outputs' === $action ) return self::operation( 'POST', $base . '/pandrator-outputs', $args );
        $track_id = self::required_id( $args, 'track_id' );
        if ( is_wp_error( $track_id ) ) return $track_id;
        return self::operation( 'update_track' === $action ? 'PATCH' : 'DELETE', $base . '/media-tracks/' . $track_id, $args );
    }

    private static function operation( $method, $path, array $args, $preview = false, $route_capability = null ) {
        $operation = [
            'method' => strtoupper( $method ),
            'preview' => (bool) $preview,
            'arguments' => [
                'path' => $path,
                'query' => isset( $args['query'] ) && is_array( $args['query'] ) ? $args['query'] : [],
                'body' => isset( $args['body'] ) && is_array( $args['body'] ) ? $args['body'] : [],
                'fields' => isset( $args['fields'] ) && is_array( $args['fields'] ) ? $args['fields'] : [],
                'max_items' => isset( $args['max_items'] ) ? (int) $args['max_items'] : null,
            ],
        ];
        if ( is_string( $route_capability ) && '' !== $route_capability ) {
            $operation['route_capability'] = $route_capability;
        }
        return $operation;
    }

    private static function required_id( array $args, $key ) {
        $value = absint( $args[ $key ] ?? 0 );
        return $value > 0 ? $value : new WP_Error( 'iarf_mcp_lms_id_required', $key . ' is required for this action.', [ 'status' => 400, 'field' => $key ] );
    }

    private static function required_language( array $args ) {
        $language = sanitize_text_field( (string) ( $args['language'] ?? '' ) );
        return preg_match( '/^[A-Za-z0-9-]{2,35}$/', $language ) ? $language : new WP_Error( 'iarf_mcp_lms_language_required', 'A canonical target BCP 47 language is required.', [ 'status' => 400 ] );
    }

    private static function unmapped() {
        return new WP_Error( 'iarf_mcp_invalid_lms_action', 'The LMS action is not mapped.', [ 'status' => 400 ] );
    }
}
