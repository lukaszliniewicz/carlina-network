<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_action('rest_api_init', function () {
    $ns = 'iarf-lms/v1';
    $controller = new IARF_LMS_API_Controller();
    // Transport validation stays shallow where the domain validator supplies
    // exact errors; focused schema reads retain the complete nested contract.
    $schema_args = static function( $schema ) {
        $args = (array) ( $schema['properties'] ?? [] );
        foreach ( $args as &$arg ) unset( $arg['required'] );
        unset( $arg );
        foreach ( (array) ( $schema['required'] ?? [] ) as $field ) $args[$field]['required'] = true;
        return $args;
    };
    $publication_args = $schema_args( IARF_LMS_API_Controller::publication_request_schema() );
    $course_staff_controller = new IARF_LMS_Course_Staff_Controller();
    $learning_profile_controller = new IARF_LMS_Learning_Profile_Controller();
    $learning_event_controller = new IARF_LMS_Learning_Event_Controller();
    $learning_query_controller = new IARF_LMS_Learning_Query_Controller();
    $assessment_controller = new IARF_LMS_Assessment_Controller();
    $assessment_placement_controller = new IARF_LMS_Assessment_Placement_Controller();
    $assessment_attempt_controller = new IARF_LMS_Assessment_Attempt_Controller();
    $my_course_work_controller = new IARF_LMS_My_Course_Work_Controller();
    $assessment_artifact_controller = new IARF_LMS_Assessment_Artifact_Controller();
    $assessment_grading_controller = new IARF_LMS_Assessment_Grading_Controller();
    $completion_rule_controller = new IARF_LMS_Completion_Rule_Controller();
    $session_register_controller = new IARF_LMS_Session_Register_Controller();
    $certificate_controller = new IARF_LMS_Certificate_Controller();
    $preview_controller = class_exists( 'IARF_LMS_Course_Preview_Controller' ) ? new IARF_LMS_Course_Preview_Controller() : null;
    $course_args = [
        'title' => [ 'type' => 'string' ],
        'type' => [ 'type' => 'string', 'enum' => [ 'live', 'self-paced', 'webinar', 'series', 'event' ] ],
        'status' => [ 'type' => 'string', 'enum' => [ 'draft', 'published', 'archived' ] ],
        'cover_mode' => [ 'type' => 'string', 'enum' => [ 'fixed', 'schedule' ] ],
        'header_layout' => [ 'type' => 'string', 'enum' => [ 'immersive', 'split' ] ],
        'header_image_fit' => [ 'type' => 'string', 'enum' => [ 'contain', 'cover' ] ],
        'recording_plan' => [ 'type' => 'string', 'enum' => [ 'unspecified', 'planned', 'not_planned' ] ],
        'access_mode' => [ 'type' => 'string', 'enum' => [ 'enrollment', 'members', 'public' ] ],
        'units_open' => [ 'type' => 'string', 'enum' => [ 'all', 'in_order', 'dated' ], 'description' => 'Self-paced unit progression: all units open at once, in order as earlier units finish, or dated by each unit release date. Inert unless the course type is self-paced.' ],
        'requires_enrollment' => [ 'type' => 'boolean' ],
        'public_preview' => [ 'type' => 'boolean' ],
        'hour_before_reminder' => [ 'type' => 'boolean', 'description' => 'Per-course extra reminder about an hour before each single-slot session, on top of the 24-hour reminders. Off by default.' ],
        'image_url' => [ 'type' => 'string' ],
        'image_attachment_id' => [ 'type' => 'integer' ],
        'image_thumbnail_path' => [ 'type' => 'string' ],
        'image_position' => [
            'type' => 'object',
            'required' => [ 'x', 'y' ],
            'additionalProperties' => false,
            'properties' => [
                'x' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ],
                'y' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ],
            ],
        ],
        'catalogue_image_url' => [ 'type' => 'string', 'description' => 'Separate catalogue-card image. Omit to preserve; empty string clears back to the cover fallback.' ],
        'catalogue_image_attachment_id' => [ 'type' => 'integer', 'description' => 'Separate catalogue-card image attachment. Omit to preserve; 0 clears back to the cover fallback.' ],
        'catalogue_image_thumbnail_path' => [ 'type' => 'string', 'description' => 'Separate catalogue-card Library thumbnail path. Omit to preserve; empty string clears back to the cover fallback.' ],
        'catalogue_image_position' => [
            'type' => 'object',
            'required' => [ 'x', 'y' ],
            'additionalProperties' => false,
            'description' => 'Independent catalogue-card crop, 0 to 100 per axis. Stored separately from the page-cover crop.',
            'properties' => [
                'x' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ],
                'y' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ],
            ],
        ],
        'instructor_image_override' => [ 'type' => 'string' ],
        'instructor_image_attachment_id' => [ 'type' => 'integer' ],
        'instructor_photo_path' => [ 'type' => 'string' ],
        'manager_user_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Private manager. Administrators alone may reassign it.' ],
        'instructor_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Deprecated compatibility projection. Use contributors.' ],
        'contributors' => [
            'type' => 'array',
            'description' => 'Complete ordered replacement of public, Library-backed contributors.',
            'items' => [
                'type' => 'object',
                'required' => [ 'library_author_id', 'role' ],
                'properties' => [
                    'library_author_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                    'role' => [ 'type' => 'string', 'enum' => IARF_LMS_Contributor_Service::public_roles() ],
                    'display_name' => [ 'type' => 'string' ],
                    'sort_order' => [ 'type' => 'integer' ],
                    'grant_access' => [ 'type' => 'boolean' ],
                    'receive_notifications' => [ 'type' => 'boolean' ],
                ],
            ],
        ],
        'organisers' => [
            'type' => 'array',
            'description' => 'Complete ordered replacement of public Library-backed organisers.',
            'items' => [
                'type' => 'object',
                'required' => [ 'library_author_id' ],
                'properties' => [
                    'library_author_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                    'display_name' => [ 'type' => 'string' ],
                    'sort_order' => [ 'type' => 'integer' ],
                    'grant_access' => [ 'type' => 'boolean' ],
                    'receive_notifications' => [ 'type' => 'boolean' ],
                ],
            ],
        ],
        'max_enrollment' => [ 'type' => 'integer', 'minimum' => 0 ],
        'publish_activity' => [ 'type' => 'boolean' ],
        'source_language' => [ 'type' => 'string', 'maxLength' => 35, 'description' => 'Canonical BCP 47 source-language tag.' ],
        'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Required monotonic content_revision from the latest course read.' ],
    ];
    $create_course_args = $course_args;
    $create_course_args['title']['required'] = true;
    unset( $create_course_args['expected_revision'] );
    $update_course_args = $course_args;
    $update_course_args['expected_revision']['required'] = true;
    $syllabus_args = IARF_LMS_Syllabus_Contract::replacement_transport_args();

    register_rest_route($ns, '/languages', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_content_languages'],
        'permission_callback' => '__return_true',
        'args' => [
            'include_disabled' => [
                'type' => 'boolean',
                'default' => false,
                'description' => 'Administrator-only registry view including disabled languages.',
            ],
        ],
        'iarf_mcp' => [
            'summary' => 'List canonical BCP 47 content languages shared by the LMS and Library.',
            'side_effects' => 'none',
        ],
    ]);
    register_rest_route($ns, '/languages', [
        'methods' => 'POST', 'callback' => [$controller, 'create_content_language'],
        'permission_callback' => function() { return current_user_can( 'manage_options' ); },
        'args' => [
            'language_code' => [ 'type' => 'string', 'required' => true, 'maxLength' => 35 ],
            'english_name' => [ 'type' => 'string', 'required' => true ], 'native_name' => [ 'type' => 'string', 'required' => true ],
            'text_direction' => [ 'type' => 'string', 'enum' => [ 'ltr', 'rtl' ] ], 'youtube_code' => [ 'type' => 'string' ],
            'enabled' => [ 'type' => 'boolean' ], 'is_default' => [ 'type' => 'boolean' ], 'sort_order' => [ 'type' => 'integer' ],
        ],
        'iarf_mcp' => [ 'summary' => 'Add a canonical BCP 47 content language. Administrator only.', 'semantics' => 'create', 'side_effects' => 'Updates the shared LMS/Library registry; no content is translated.' ],
    ]);
    register_rest_route($ns, '/languages/(?P<language>[A-Za-z0-9-]+)', [
        'methods' => WP_REST_Server::EDITABLE, 'callback' => [$controller, 'update_content_language'],
        'permission_callback' => function() { return current_user_can( 'manage_options' ); },
        'args' => [
            'english_name' => [ 'type' => 'string' ], 'native_name' => [ 'type' => 'string' ],
            'text_direction' => [ 'type' => 'string', 'enum' => [ 'ltr', 'rtl' ] ], 'youtube_code' => [ 'type' => 'string' ],
            'enabled' => [ 'type' => 'boolean' ], 'is_default' => [ 'type' => 'boolean' ], 'sort_order' => [ 'type' => 'integer' ],
        ],
        'iarf_mcp' => [ 'summary' => 'Update labels, direction, ordering, enablement, default, or YouTube caption code. Languages are disabled, never deleted.', 'semantics' => 'merge', 'patch_supported' => true ],
    ]);

    register_rest_route($ns, '/courses', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_courses'],
        'permission_callback' => '__return_true',
        'args' => [
            'fields' => [ 'type' => 'string', 'enum' => [ 'card' ] ],
        ],
        'iarf_mcp' => [
            'summary' => 'List courses with explicit UTC session-time aliases.',
            'time_contract' => 'first_session_time, last_session_time, next_session_time, and upcoming_sessions[].start_time are RFC3339 UTC instants, as is upcoming_occurrences[].start_time. Legacy *_session_date and upcoming_sessions[].start_date values are UTC without an offset. upcoming_sessions are parent sessions ordered by the first upcoming occurrence. upcoming_occurrences (scope=all only) lists every time slot of a published course from its published snapshot, for every reader including managers: from slots still running to 12 months ahead, at most 100 per course, ordered by start; sessions without a time are left out. Fields: session_id, occurrence_id (0 for a single session), title, session_title, start_time, duration_minutes, permalink.',
        ],
    ]);

    register_rest_route($ns, '/courses', [
        'methods' => 'POST',
        'callback' => [$controller, 'create_course'],
        'permission_callback' => function() { return function_exists('iarf_user_can_manage_lms_courses') && iarf_user_can_manage_lms_courses(); },
        'args' => $create_course_args,
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)', [
        'methods' => WP_REST_Server::EDITABLE,
        'callback' => [$controller, 'update_course'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $update_course_args,
        'iarf_mcp' => [
            'summary' => 'Partially update course metadata.',
            'semantics' => 'merge',
            'patch_supported' => true,
            'replacement_fields' => [ 'contributors', 'organisers' ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)', [
        'methods' => 'DELETE',
        'callback' => [$controller, 'delete_course'],
        'permission_callback' => [$controller, 'check_edit_permission'],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_course'],
        'permission_callback' => '__return_true',
        'iarf_mcp' => [
            'summary' => 'Read a course by numeric ID, with canonical course/session permalinks and self-describing timestamps.',
            'time_contract' => 'syllabus.start_time is canonical RFC3339 UTC and may be round-tripped unchanged. start_time_local is the same instant in course.timezone. start_date is deprecated UTC storage text, never course-local time.',
        ],
    ]);

    // Read-only draft preview grants. Grantees read the working draft through
    // the ordinary course route with ?view=working_draft; these routes only
    // manage the named, expiring, revocable grant itself.
    register_rest_route($ns, '/courses/(?P<id>\d+)/preview-access', [
        [
            'methods' => 'GET',
            'callback' => [$preview_controller, 'list_grants'],
            'permission_callback' => [$preview_controller, 'can_manage_preview_access'],
            'iarf_mcp' => [
                'summary' => 'List active and revoked read-only draft-preview grants for a course. Manager only; minimal identity and lifecycle payload.',
                'side_effects' => 'none',
            ],
        ],
        [
            'methods' => 'POST',
            'callback' => [$preview_controller, 'create_grant'],
            'permission_callback' => [$preview_controller, 'can_manage_preview_access'],
            'args' => [
                'user_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true, 'description' => 'Approved Network account receiving read-only draft preview.' ],
                'duration_days' => [ 'type' => 'integer', 'enum' => [ 1, 7, 30 ], 'default' => 7, 'description' => 'Grant lifetime in days; defaults to 7, upper bound 30.' ],
            ],
            'iarf_mcp' => [
                'summary' => 'Grant a named approved Network account read-only working-draft preview for 1, 7, or 30 days. Manager only; confers no edit, publish, translation, analytics, or enrollment ability.',
                'semantics' => 'create',
                'side_effects' => 'Creates or renews one revocable grant row; does not publish or notify.',
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/preview-access/(?P<user_id>\d+)', [
        'methods' => 'DELETE',
        'callback' => [$preview_controller, 'delete_grant'],
        'permission_callback' => [$preview_controller, 'can_manage_preview_access'],
        'iarf_mcp' => [
            'summary' => 'Revoke one read-only draft-preview grant immediately. Manager only.',
            'side_effects' => 'Soft-revokes the grant row; does not alter course content or translations.',
        ],
    ]);

    // Links that open without signing in. The token reaches the site only in
    // the body of the public `open` call, never in an address.
    $share_link_controller = new IARF_LMS_Share_Link_Controller();
    register_rest_route($ns, '/courses/(?P<id>\d+)/share-links', [
        [
            'methods' => 'GET',
            'callback' => [$share_link_controller, 'list_links'],
            'permission_callback' => [$share_link_controller, 'can_share'],
        ],
        [
            'methods' => 'POST',
            'callback' => [$share_link_controller, 'create_link'],
            'permission_callback' => [$share_link_controller, 'can_share'],
            'args' => [
                'unit_id' => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Session to share; 0 for the whole item.' ],
                'days' => [ 'type' => 'integer', 'enum' => IARF_LMS_Share_Link_Service::DAYS, 'default' => IARF_LMS_Share_Link_Service::DEFAULT_DAYS ],
                'include_live' => [ 'type' => 'boolean', 'default' => false, 'description' => 'Whether visitors may also join the live meetings.' ],
                'note' => [ 'type' => 'string', 'maxLength' => 190, 'default' => '' ],
            ],
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/share-links/(?P<link_id>\d+)', [
        'methods' => 'DELETE',
        'callback' => [$share_link_controller, 'end_link'],
        'permission_callback' => [$share_link_controller, 'can_share'],
    ]);
    register_rest_route($ns, '/share-links/open', [
        'methods' => 'POST',
        'callback' => [$share_link_controller, 'open_link'],
        'permission_callback' => '__return_true',
        'args' => [
            'token' => [ 'type' => 'string', 'minLength' => 48, 'maxLength' => 48, 'required' => true ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/staff', [
        [
            'methods' => 'GET',
            'callback' => [$course_staff_controller, 'list_staff'],
            'permission_callback' => [$course_staff_controller, 'can_view'],
            'args' => [
                'include_inactive' => [ 'type' => 'boolean', 'default' => false ],
            ],
        ],
        [
            'methods' => 'POST',
            'callback' => [$course_staff_controller, 'save_staff'],
            'permission_callback' => [$course_staff_controller, 'can_view'],
            'args' => [
                'user_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'role' => [ 'type' => 'string', 'enum' => IARF_LMS_Course_Staff_Service::roles() ],
                'status' => [ 'type' => 'string', 'enum' => [ 'active', 'inactive' ] ],
                'receive_notifications' => [ 'type' => 'boolean' ],
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/staff/(?P<user_id>\d+)', [
        [
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => [$course_staff_controller, 'save_staff'],
            'permission_callback' => [$course_staff_controller, 'can_view'],
        ],
        [
            'methods' => 'DELETE',
            'callback' => [$course_staff_controller, 'deactivate_staff'],
            'permission_callback' => [$course_staff_controller, 'can_view'],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/staff-candidates', [
        'methods' => 'GET',
        'callback' => [$course_staff_controller, 'search_candidates'],
        'permission_callback' => [$course_staff_controller, 'can_search_candidates'],
        'args' => [
            'search' => [ 'type' => 'string', 'required' => true, 'minLength' => 3 ],
            'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/learning-profile', [
        [
            'methods' => 'GET',
            'callback' => [$learning_profile_controller, 'get_profile'],
            'permission_callback' => [$learning_profile_controller, 'can_view_management_profile'],
        ],
        [
            'methods' => 'PUT',
            'callback' => [$learning_profile_controller, 'update_profile'],
            'permission_callback' => [$learning_profile_controller, 'can_update_management_profile'],
            'args' => [
                'progress_mode' => [ 'type' => 'string', 'enum' => [ 'off', 'informational', 'pass_fail' ] ],
                'quizzes_enabled' => [ 'type' => 'boolean' ],
                'assignments_enabled' => [ 'type' => 'boolean' ],
                'credential_mode' => [ 'type' => 'string', 'enum' => [ 'none', 'attendance', 'completion', 'achievement' ] ],
                'certificate_template_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                'expected_config_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/learning-record', [
        'methods' => 'GET',
        'callback' => [$learning_profile_controller, 'get_own_record'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/assessments', [
        [
            'methods' => 'GET',
            'callback' => [$assessment_controller, 'list_assessments'],
            'permission_callback' => [$assessment_controller, 'can_view'],
            'args' => [ 'include_retired' => [ 'type' => 'boolean', 'default' => false ] ],
        ],
        [
            'methods' => 'POST',
            'callback' => [$assessment_controller, 'create_assessment'],
            'permission_callback' => [$assessment_controller, 'can_manage'],
            'args' => [
                'assessment_type' => [ 'type' => 'string', 'enum' => IARF_LMS_Assessment_Service::assessment_types(), 'required' => true ],
                'title' => [ 'type' => 'string', 'required' => true ],
                'instructions' => [ 'type' => 'string' ],
                'settings' => [ 'type' => 'object' ],
                'items' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                'sort_order' => [ 'type' => 'integer' ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/assessments/(?P<assessment_id>\d+)', [
        [
            'methods' => 'GET',
            'callback' => [$assessment_controller, 'get_assessment'],
            'permission_callback' => [$assessment_controller, 'can_view'],
        ],
        [
            'methods' => 'PATCH',
            'callback' => [$assessment_controller, 'update_assessment'],
            'permission_callback' => [$assessment_controller, 'can_manage'],
            'args' => [
                'assessment_type' => [ 'type' => 'string', 'enum' => IARF_LMS_Assessment_Service::assessment_types() ],
                'title' => [ 'type' => 'string' ],
                'instructions' => [ 'type' => 'string' ],
                'settings' => [ 'type' => 'object' ],
                'items' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                'sort_order' => [ 'type' => 'integer' ],
                'expected_draft_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            ],
        ],
        [
            'methods' => 'DELETE',
            'callback' => [$assessment_controller, 'delete_assessment'],
            'permission_callback' => [$assessment_controller, 'can_manage'],
            'args' => [ 'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ] ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/assessments/(?P<assessment_id>\d+)/preview', [
        'methods' => 'POST',
        'callback' => [$assessment_controller, 'preview_assessment'],
        'permission_callback' => [$assessment_controller, 'can_view'],
        'args' => [
            'placement_id' => [ 'type' => 'integer', 'minimum' => 1 ],
            'responses' => [ 'type' => 'object', 'maxProperties' => 200 ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/assessments/(?P<assessment_id>\d+)/validate', [
        'methods' => 'POST',
        'callback' => [$assessment_controller, 'validate_assessment'],
        'permission_callback' => [$assessment_controller, 'can_view'],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/assessment-placements', [
        [
            'methods' => 'GET',
            'callback' => [$assessment_placement_controller, 'list_placements'],
            'permission_callback' => [$assessment_placement_controller, 'can_view'],
            'args' => [ 'include_retired' => [ 'type' => 'boolean', 'default' => false ] ],
        ],
        [
            'methods' => 'POST',
            'callback' => [$assessment_placement_controller, 'create_placement'],
            'permission_callback' => [$assessment_placement_controller, 'can_manage'],
            'args' => [
                'assessment_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'scope_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus_item', 'session_series', 'occurrence' ], 'required' => true ],
                'scope_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                'required' => [ 'type' => 'boolean' ],
                'sort_order' => [ 'type' => 'integer' ],
                'availability_mode' => [ 'type' => 'string', 'enum' => [ 'inherited', 'absolute', 'relative' ] ],
                'available_at' => [ 'type' => [ 'string', 'null' ] ],
                'due_at' => [ 'type' => [ 'string', 'null' ] ],
                'attempt_policy_override' => [ 'type' => 'object' ],
                'completion_contribution' => [ 'type' => 'string', 'enum' => [ 'none', 'attempted', 'passed', 'graded' ] ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/assessment-placements/(?P<placement_id>\d+)', [
        [
            'methods' => 'PATCH',
            'callback' => [$assessment_placement_controller, 'update_placement'],
            'permission_callback' => [$assessment_placement_controller, 'can_manage'],
            'args' => [
                'assessment_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                'scope_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus_item', 'session_series', 'occurrence' ] ],
                'scope_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                'required' => [ 'type' => 'boolean' ],
                'sort_order' => [ 'type' => 'integer' ],
                'availability_mode' => [ 'type' => 'string', 'enum' => [ 'inherited', 'absolute', 'relative' ] ],
                'available_at' => [ 'type' => [ 'string', 'null' ] ],
                'due_at' => [ 'type' => [ 'string', 'null' ] ],
                'attempt_policy_override' => [ 'type' => 'object' ],
                'completion_contribution' => [ 'type' => 'string', 'enum' => [ 'none', 'attempted', 'passed', 'graded' ] ],
                'expected_config_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            ],
        ],
        [
            'methods' => 'DELETE',
            'callback' => [$assessment_placement_controller, 'delete_placement'],
            'permission_callback' => [$assessment_placement_controller, 'can_manage'],
            'args' => [ 'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ] ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/course-work', [
        'methods' => 'GET',
        'callback' => [$assessment_attempt_controller, 'course_work'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/me/course-work', [
        'methods' => 'GET',
        'callback' => [$my_course_work_controller, 'index'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/(?P<syllabus_id>\d+)/activities', [
        'methods' => 'GET',
        'callback' => [$assessment_attempt_controller, 'syllabus_activities'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/occurrences/(?P<occurrence_id>\d+)/activities', [
        'methods' => 'GET',
        'callback' => [$assessment_attempt_controller, 'occurrence_activities'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/assessment-placements/(?P<placement_id>\d+)/attempts', [
        'methods' => 'POST',
        'callback' => [$assessment_attempt_controller, 'start_attempt'],
        'permission_callback' => function() { return is_user_logged_in(); },
        'args' => [ 'idempotency_key' => [ 'type' => 'string', 'minLength' => 8, 'maxLength' => 191, 'required' => true ] ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/attempts/(?P<attempt_id>\d+)', [
        'methods' => 'GET',
        'callback' => [$assessment_attempt_controller, 'get_attempt'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/attempts/(?P<attempt_id>\d+)/responses/(?P<item_uuid>[A-Fa-f0-9-]{36})', [
        'methods' => 'PUT',
        'callback' => [$assessment_attempt_controller, 'save_response'],
        'permission_callback' => function() { return is_user_logged_in(); },
        'args' => [
            'response' => [ 'required' => true ],
            'expected_attempt_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/attempts/(?P<attempt_id>\d+)/artifacts', [
        'methods' => 'POST',
        'callback' => [$assessment_artifact_controller, 'upload'],
        'permission_callback' => function() { return is_user_logged_in(); },
        'args' => [
            'item_uuid' => [ 'type' => 'string', 'pattern' => '^[A-Fa-f0-9-]{36}$', 'required' => true ],
            'expected_attempt_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/attempts/(?P<attempt_id>\d+)/artifacts/(?P<artifact_id>\d+)', [
        'methods' => 'DELETE',
        'callback' => [$assessment_artifact_controller, 'remove'],
        'permission_callback' => function() { return is_user_logged_in(); },
        'args' => [ 'expected_attempt_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ] ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/attempts/(?P<attempt_id>\d+)/submit', [
        'methods' => 'POST',
        'callback' => [$assessment_attempt_controller, 'submit_attempt'],
        'permission_callback' => function() { return is_user_logged_in(); },
        'args' => [
            'expected_attempt_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'at_deadline' => [ 'type' => 'boolean', 'description' => 'The page hands in by itself because the time is up; refused with assessment_deadline_moved when the deadline has moved.' ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/grading/queue', [
        'methods' => 'GET',
        'callback' => [$assessment_grading_controller, 'queue'],
        'permission_callback' => [$assessment_grading_controller, 'can_grade'],
        'args' => [
            'status' => [ 'type' => 'string', 'enum' => [ 'submitted', 'needs_grading', 'auto_graded', 'graded', 'returned', 'reopened' ] ],
            'cursor' => [ 'type' => 'integer', 'minimum' => 0 ],
            'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30 ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/grading/attempts/(?P<attempt_id>\d+)', [
        'methods' => 'GET',
        'callback' => [$assessment_grading_controller, 'attempt'],
        'permission_callback' => [$assessment_grading_controller, 'can_grade'],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/grading/attempts/(?P<attempt_id>\d+)/draft', [
        'methods' => 'PATCH',
        'callback' => [$assessment_grading_controller, 'save_draft'],
        'permission_callback' => [$assessment_grading_controller, 'can_grade'],
        'args' => [
            'expected_attempt_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'responses' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
            'rubric_scores' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/grading/attempts/(?P<attempt_id>\d+)/finalize', [
        'methods' => 'POST',
        'callback' => [$assessment_grading_controller, 'finalize'],
        'permission_callback' => [$assessment_grading_controller, 'can_grade'],
        'args' => [
            'expected_attempt_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'reason' => [ 'type' => 'string' ],
            'pass_decision' => [ 'type' => [ 'boolean', 'integer', 'string' ], 'enum' => [ true, false, 0, 1, '0', '1' ] ],
        ],
    ]);

    foreach ( [
        'return' => 'return_attempt',
        'reopen' => 'reopen_attempt',
        'void' => 'void_attempt',
    ] as $transition => $callback ) {
        register_rest_route($ns, "/courses/(?P<id>\\d+)/management/grading/attempts/(?P<attempt_id>\\d+)/{$transition}", [
            'methods' => 'POST',
            'callback' => [$assessment_grading_controller, $callback],
            'permission_callback' => [$assessment_grading_controller, 'can_grade'],
            'args' => [
                'expected_attempt_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'reason' => [ 'type' => 'string' ],
            ],
        ]);
    }

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/completion-rules', [
        [
            'methods' => 'GET',
            'callback' => [$completion_rule_controller, 'get_rules'],
            'permission_callback' => [$completion_rule_controller, 'can_view'],
        ],
        [
            'methods' => 'PUT',
            'callback' => [$completion_rule_controller, 'save_rules'],
            'permission_callback' => [$completion_rule_controller, 'can_manage'],
            'args' => [
                'rules' => [ 'type' => 'object', 'required' => true ],
                'expected_rule_revision' => [ 'type' => 'integer', 'minimum' => 0, 'required' => true ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'reason' => [ 'type' => 'string' ],
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/completion-rules/preview', [
        'methods' => 'POST',
        'callback' => [$completion_rule_controller, 'preview_rules'],
        'permission_callback' => [$completion_rule_controller, 'can_view'],
        'args' => [
            'rules' => [ 'type' => 'object' ],
            'user_id' => [ 'type' => 'integer', 'minimum' => 1 ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/participants/(?P<user_id>\d+)/evidence', [
        'methods' => 'PATCH',
        'callback' => [$completion_rule_controller, 'update_participant_evidence'],
        'permission_callback' => [$completion_rule_controller, 'can_manage'],
        'args' => [
            'attendance_minutes' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 100000 ],
            'manager_approved' => [ 'type' => 'boolean' ],
            'reason' => [ 'type' => 'string', 'required' => true, 'minLength' => 3 ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/certificate-templates', [
        [
            'methods' => 'GET',
            'callback' => [$certificate_controller, 'list_templates'],
            'permission_callback' => [$certificate_controller, 'can_manage'],
        ],
        [
            'methods' => 'POST',
            'callback' => [$certificate_controller, 'create_template'],
            'permission_callback' => [$certificate_controller, 'can_manage'],
            'args' => [
                'title' => [ 'type' => 'string', 'required' => true ],
                'template_html' => [ 'type' => 'string', 'required' => true ],
                'template_styles' => [ 'type' => 'string' ],
                'locale' => [ 'type' => 'string' ],
                'issuer_snapshot' => [ 'type' => 'object' ],
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/certificate-templates/(?P<template_id>\d+)', [
        'methods' => 'PATCH',
        'callback' => [$certificate_controller, 'revise_template'],
        'permission_callback' => [$certificate_controller, 'can_manage'],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/certificate-templates/(?P<template_id>\d+)/publish', [
        'methods' => 'POST',
        'callback' => [$certificate_controller, 'publish_template'],
        'permission_callback' => [$certificate_controller, 'can_manage'],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/certificates', [
        [
            'methods' => 'GET',
            'callback' => [$certificate_controller, 'list_awards'],
            'permission_callback' => [$certificate_controller, 'can_manage'],
            'args' => [
                'status' => [ 'type' => 'string', 'enum' => [ 'issued', 'revoked', 'expired' ] ],
                'user_id' => [ 'type' => 'integer', 'minimum' => 1 ],
            ],
        ],
        [
            'methods' => 'POST',
            'callback' => [$certificate_controller, 'issue'],
            'permission_callback' => [$certificate_controller, 'can_manage'],
            'args' => [
                'user_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'override' => [ 'type' => 'boolean' ],
                'reason' => [ 'type' => 'string' ],
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/certificates/(?P<award_id>\d+)/revoke', [
        'methods' => 'POST',
        'callback' => [$certificate_controller, 'revoke'],
        'permission_callback' => [$certificate_controller, 'can_manage'],
        'args' => [ 'reason' => [ 'type' => 'string', 'required' => true, 'minLength' => 5 ] ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/my-certificates', [
        'methods' => 'GET',
        'callback' => [$certificate_controller, 'my_awards'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/my-certificates/(?P<award_id>\d+)/render', [
        'methods' => 'GET',
        'callback' => [$certificate_controller, 'render_award'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/certificates/verify/(?P<public_code>[a-f0-9]{32})', [
        'methods' => 'GET',
        'callback' => [$certificate_controller, 'verify'],
        'permission_callback' => '__return_true',
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/learning-events/batch', [
        'methods' => 'POST',
        'callback' => [$learning_event_controller, 'ingest_batch'],
        'permission_callback' => function() { return is_user_logged_in(); },
        'args' => [
            'events' => [
                'type' => 'array',
                'required' => true,
                'minItems' => 1,
                'maxItems' => 20,
                'items' => [ 'type' => 'object' ],
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/summary', [
        'methods' => 'GET',
        'callback' => [$learning_query_controller, 'summary'],
        'permission_callback' => [$learning_query_controller, 'can_view_analytics'],
        'args' => [ 'days' => [ 'type' => 'integer', 'minimum' => 7, 'maximum' => 365, 'default' => 30 ] ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/participants', [
        'methods' => 'GET',
        'callback' => [$learning_query_controller, 'participants'],
        'permission_callback' => [$learning_query_controller, 'can_view_analytics'],
        'args' => [
            'cursor' => [ 'type' => 'string' ],
            'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30 ],
            'query' => [ 'type' => 'string' ],
            'enrollment_status' => [ 'type' => 'string', 'enum' => [ 'active', 'pending', 'completed', 'dropped', 'withdrawn', 'withdrawn_completed' ] ],
            'progress_band' => [ 'type' => 'string', 'enum' => [ 'not_started', 'in_progress', 'complete' ] ],
            'inactivity_band' => [ 'type' => 'string', 'enum' => [ 'never', '7_days', '14_days', '30_days' ] ],
            'certificate_state' => [ 'type' => 'string', 'enum' => [ 'none', 'pending', 'ready', 'issued', 'revoked' ] ],
            'sort' => [ 'type' => 'string', 'enum' => [ 'last_activity', 'progress', 'name', 'enrolled' ], 'default' => 'last_activity' ],
            'direction' => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'desc' ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/participants/(?P<user_id>\d+)', [
        'methods' => 'GET',
        'callback' => [$learning_query_controller, 'participant_detail'],
        'permission_callback' => [$learning_query_controller, 'can_view_participant_identity'],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/registers', [
        'methods' => 'GET',
        'callback' => [$session_register_controller, 'list_registers'],
        'permission_callback' => [$session_register_controller, 'can_take'],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/registers/(?P<session_id>\d+)', [
        [
            'methods' => 'GET',
            'callback' => [$session_register_controller, 'get_register'],
            'permission_callback' => [$session_register_controller, 'can_take'],
        ],
        [
            'methods' => 'PUT',
            'callback' => [$session_register_controller, 'save_register'],
            'permission_callback' => [$session_register_controller, 'can_take'],
            'args' => [
                'revision' => [ 'type' => 'integer', 'minimum' => 0, 'required' => true, 'description' => 'The revision the register was read at; 0 when it was never saved.' ],
                'marks' => [
                    'type' => 'array',
                    'required' => true,
                    'minItems' => 1,
                    'maxItems' => 1000,
                    'items' => [
                        'type' => 'object',
                        'required' => [ 'user_id', 'present' ],
                        'properties' => [
                            'user_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                            'present' => [ 'type' => [ 'boolean', 'null' ], 'description' => 'true or false records the person; null takes the mark away.' ],
                            'minutes' => [ 'type' => [ 'integer', 'null' ], 'minimum' => 0, 'maximum' => 1440, 'description' => 'For a present person, 1 to 1440; null means the planned length. Ignored otherwise.' ],
                        ],
                    ],
                ],
            ],
        ],
        [
            'methods' => 'DELETE',
            'callback' => [$session_register_controller, 'delete_register'],
            'permission_callback' => [$session_register_controller, 'can_take'],
            'args' => [
                'revision' => [ 'type' => 'integer', 'minimum' => 0, 'required' => true, 'description' => 'The revision the register was read at.' ],
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/activity', [
        'methods' => 'GET',
        'callback' => [$learning_query_controller, 'activity'],
        'permission_callback' => [$learning_query_controller, 'can_view_analytics'],
        'args' => [ 'days' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'default' => 30 ] ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/image-import', [
        'methods' => 'POST',
        'callback' => [$controller, 'import_course_image'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [
            'attachment_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Assign an existing WordPress image attachment instead of importing bytes.' ],
            'gdrive_file_id' => [ 'type' => 'string', 'description' => 'Import image bytes through the configured Library Google Drive integration.' ],
            'source_url' => [ 'type' => 'string', 'format' => 'uri', 'description' => 'Import from an HTTPS URL through WordPress safe HTTP.' ],
            'content_base64' => [ 'type' => 'string', 'description' => 'Base64 image bytes for local/generated images. The decoded default maximum is 8 MiB.' ],
            'filename' => [ 'type' => 'string' ],
            'mime_type' => [ 'type' => 'string' ],
            'title' => [ 'type' => 'string' ],
            'alt_text' => [ 'type' => 'string' ],
            'decorative' => [ 'type' => 'boolean' ],
            'caption' => [ 'type' => 'string' ],
            'description' => [ 'type' => 'string' ],
            'creator' => [ 'type' => 'string' ],
            'source_label' => [ 'type' => 'string' ],
            'source_url_attribution' => [ 'type' => 'string', 'format' => 'uri' ],
            'licence' => [ 'type' => 'string' ],
            'rights_note' => [ 'type' => 'string' ],
            'checksum_sha256' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$' ],
            'idempotency_key' => [ 'type' => 'string', 'maxLength' => 128, 'description' => 'Stable retry key. A deterministic source-scoped key is derived when omitted for backwards compatibility.' ],
            'attach_to_course' => [ 'type' => 'boolean', 'default' => true ],
            'assignment_target' => [ 'type' => 'string', 'enum' => [ 'course_cover', 'catalogue_image', 'session_cover', 'none' ], 'description' => 'Explicit image destination. Legacy attach_to_course defaults apply only when this is omitted.' ],
            'syllabus_id' => [ 'type' => 'integer', 'minimum' => 1 ],
            'image_position' => $course_args['image_position'],
            'image_fit' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'contain', 'cover', null ],
                'description' => 'Allowed only with an explicit assignment_target=session_cover. Null inherits course.header_image_fit; occurrences inherit their parent session.' ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Required when attach_to_course is true.' ],
        ],
        'iarf_mcp' => [
            'summary' => 'Import or select a course image and optionally assign it atomically to the draft course.',
            'semantics' => 'create',
            'side_effects' => 'May create one WordPress media attachment and advances content_revision when assigned. A failed course assignment removes a newly created attachment.',
            'source_choice' => 'Provide exactly one of attachment_id, gdrive_file_id, source_url, or content_base64.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/covers', [
        [ 'methods' => 'GET', 'callback' => [$controller, 'get_course_covers'], 'permission_callback' => [$controller, 'check_edit_permission'],
            'iarf_mcp' => [ 'summary' => 'Read compact draft cover assignments, independent positions and the effective scheduled hero.', 'side_effects' => 'none' ] ],
        [ 'methods' => 'PATCH', 'callback' => [$controller, 'update_course_covers'], 'permission_callback' => [$controller, 'check_edit_permission'],
            'args' => $schema_args( IARF_LMS_Course_Cover_Controller::schema_document( 'update' ) ),
            'iarf_mcp' => [ 'summary' => 'Assign, clear or reposition exactly one cover target, with a course revision guard.', 'semantics' => 'merge', 'side_effects' => 'Saves a working draft and advances content_revision once; does not publish or notify. alt_text is stored on the image itself and applies at once wherever it appears, published pages included; alt_text alone leaves content_revision unchanged.' ] ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/covers/schema', [
        'methods' => 'GET', 'callback' => [$controller, 'get_course_cover_schema'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [ 'operation' => [ 'type' => 'string', 'enum' => [ 'get', 'update', 'import', 'start_upload', 'complete_upload' ], 'default' => 'update' ] ],
        'iarf_mcp' => [ 'summary' => 'Read the exact request schema for one cover operation.', 'side_effects' => 'none' ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/covers/import', [
        'methods' => 'POST', 'callback' => [$controller, 'import_course_cover'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $schema_args( IARF_LMS_Course_Cover_Controller::schema_document( 'import' ) ),
        'iarf_mcp' => [ 'summary' => 'Import or select an image with an explicit assignment target and compact checksum receipt.', 'semantics' => 'create', 'side_effects' => 'May create an image asset and save one guarded draft assignment; does not publish or notify.' ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/covers/uploads', [
        'methods' => 'POST', 'callback' => [$controller, 'start_course_cover_upload'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $schema_args( IARF_LMS_Cover_Upload_Controller::start_schema() ),
        'iarf_mcp' => [ 'summary' => 'Stage a local image upload with a frozen explicit target, revision and metadata. Client PUTs raw bytes using the returned headers.', 'semantics' => 'create', 'side_effects' => 'Allocates a private expiring upload ticket; no image assignment or publication yet.' ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/covers/uploads/(?P<upload_id>[a-f0-9]{64})/bytes', [
        'methods' => 'PUT', 'callback' => [$controller, 'receive_course_cover_upload'], 'permission_callback' => '__return_true',
        'args' => [ 'upload_id' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'required' => true ] ],
        'iarf_mcp' => [ 'summary' => 'Upload-only byte receiver: frozen ticket in X-IARF-Upload-Token is mandatory. Use the returned upload URL outside MCP.', 'side_effects' => 'Validates and stages the bounded image bytes; cannot assign or publish.' ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/covers/uploads/complete', [
        'methods' => 'POST', 'callback' => [$controller, 'complete_course_cover_upload'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $schema_args( IARF_LMS_Cover_Upload_Controller::complete_schema() ),
        'iarf_mcp' => [ 'summary' => 'Validate, sanitise and assign a staged image using its original target/revision; receipt replay does not duplicate the write.', 'semantics' => 'transition', 'side_effects' => 'Creates one asset and optionally saves one working draft assignment; does not publish or notify.' ],
    ]);

    register_rest_route($ns, '/courses/by-slug/(?P<slug>[a-z0-9][a-z0-9-]*)', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_course'],
        'permission_callback' => '__return_true',
        'iarf_mcp' => [
            'summary' => 'Read a course by its stable public slug. Numeric IDs remain canonical for write operations.',
            'time_contract' => 'syllabus.start_time is canonical RFC3339 UTC and may be round-tripped unchanged. start_time_local is the same instant in course.timezone.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/languages', [
        [
            'methods' => 'GET',
            'callback' => [$controller, 'get_course_languages'],
            'permission_callback' => [$controller, 'check_localization_read_permission'],
            'iarf_mcp' => [ 'summary' => 'Read source and target languages with honest text/subtitle/dub coverage.', 'side_effects' => 'none' ],
        ],
        [
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => [$controller, 'replace_course_languages'],
            'permission_callback' => [$controller, 'check_edit_permission'],
            'args' => [
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'languages' => [
                    'type' => 'array', 'required' => true,
                    'items' => [ 'type' => 'object', 'required' => [ 'language', 'delivery_level' ], 'properties' => [
                        'language' => [ 'type' => 'string', 'maxLength' => 35 ],
                        'delivery_level' => [ 'type' => 'string', 'enum' => [ 'text', 'subtitled', 'dubbed' ] ],
                        'translator_user_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                        'reviewer_user_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                    ] ],
                ],
            ],
            'iarf_mcp' => [ 'summary' => 'Replace enabled target-language declarations without deleting retained translation text.', 'semantics' => 'replace', 'replacement_fields' => [ 'languages' ], 'side_effects' => 'Advances content_revision; does not publish.' ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/translation-assignees', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_translation_assignees'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [ 'summary' => 'List WordPress users available for translator/reviewer assignment.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/translation-invitations', [
        [
            'methods' => 'GET',
            'callback' => [$controller, 'list_translation_invitations'],
            'permission_callback' => [$controller, 'check_edit_permission'],
            'iarf_mcp' => [ 'summary' => 'List lifecycle metadata for course/language-scoped translator invitations. Tokens are never returned.', 'side_effects' => 'none' ],
        ],
        [
            'methods' => 'POST',
            'callback' => [$controller, 'create_translation_invitation'],
            'permission_callback' => [$controller, 'check_edit_permission'],
            'args' => [
                'language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
                'capabilities' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => [ 'source_subtitles' ] ], 'default' => [] ],
                'expires_in_hours' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 168, 'default' => 168 ],
                'recipient_user_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'access_until' => [ 'type' => 'string', 'maxLength' => 64 ],
            ],
            'iarf_mcp' => [ 'summary' => 'Create one single-use, short-lived course/language translator invitation. The raw token is returned once only; Idempotency-Key is required.', 'semantics' => 'create', 'side_effects' => 'Creates a pending grant invitation; does not alter existing translator assignments.' ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/translation-invitations/(?P<invite_id>\d+)', [
        'methods' => 'DELETE',
        'callback' => [$controller, 'revoke_translation_invitation'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [ 'summary' => 'Revoke a translator invitation and immediately disable any grant derived from it.', 'side_effects' => 'Does not alter legacy translator/reviewer assignments.' ],
    ]);

    register_rest_route($ns, '/translation-invitations/claim', [
        'methods' => 'POST',
        'callback' => [$controller, 'claim_translation_invitation'],
        'permission_callback' => function() { return is_user_logged_in(); },
        'args' => [ 'token' => [ 'type' => 'string', 'minLength' => 43, 'maxLength' => 43, 'required' => true ] ],
        'iarf_mcp' => [ 'summary' => 'Claim a fragment-carried translator invitation while signed in. The same recipient may safely retry; another user cannot.', 'semantics' => 'transition', 'side_effects' => 'Activates only the invitation course/language capabilities.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/localizations', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_localizations'],
        'permission_callback' => [$controller, 'check_localization_read_permission'],
        'args' => [
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ] ],
            'entity_id' => [ 'type' => 'integer', 'minimum' => 1 ],
            'language' => [ 'type' => 'string', 'maxLength' => 35 ],
        ],
        'iarf_mcp' => [ 'summary' => 'Read source-hash-bound course translations before editing or review.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_translation_workspace'],
        'permission_callback' => [$controller, 'check_translation_permission'],
        'args' => [
            'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
            'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25 ],
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ] ],
            'entity_id' => [ 'type' => 'integer', 'minimum' => 1 ],
            'status' => [ 'type' => 'string', 'enum' => [ 'missing', 'draft', 'in_review', 'approved', 'published', 'stale' ] ],
            'search' => [ 'type' => 'string', 'maxLength' => 200 ],
        ],
        'iarf_mcp' => [
            'summary' => 'Read a paginated, joined source/target translation workspace with current per-unit source hashes and workflow state.',
            'semantics' => 'read',
            'side_effects' => 'none',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\d+)/(?P<language>[A-Za-z0-9-]+)', [
        [
            'methods' => 'GET',
            'callback' => [$controller, 'get_subtitle_workspace'],
            'permission_callback' => [$controller, 'check_subtitle_workspace_permission'],
            'args' => [
                'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'required' => true ],
                'entity_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
                'timeline_group' => [ 'type' => 'string', 'maxLength' => 64 ],
                'target_language' => [ 'type' => 'string', 'maxLength' => 35 ],
                'response_mode' => [ 'type' => 'string', 'enum' => [ 'full', 'summary', 'cues' ] ],
                'cue_offset' => [ 'type' => 'integer', 'minimum' => 0 ],
                'cue_limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200 ],
            ],
            'iarf_mcp' => [ 'summary' => 'Read an authorized subtitle workspace. Omitted timeline resolves only when one ready source timeline exists; response_mode defaults to full in REST and supports summary or paged cues.', 'side_effects' => 'none' ],
        ],
        [
            'methods' => 'PUT',
            'callback' => [$controller, 'save_subtitle_workspace'],
            'permission_callback' => [$controller, 'check_subtitle_workspace_write_permission'],
            'args' => [
                'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'required' => true ],
                'entity_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
                'timeline_group' => [ 'type' => 'string', 'maxLength' => 64 ],
                'target_language' => [ 'type' => 'string', 'maxLength' => 35 ],
                'expected_draft_revision' => [ 'type' => 'integer', 'minimum' => 0, 'required' => true ],
                'expected_source_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'required' => true ],
                'expected_timing_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Optional timing-basis fence; when supplied it must equal the current basis timing hash.' ],
                'expected_target_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Required when a canonical target subtitle exists; must equal its current hash.' ],
                'cues' => [ 'type' => 'array', 'maxItems' => 10000, 'required' => true ],
            ],
            'iarf_mcp' => [ 'summary' => 'Save subtitle wording on fixed source timing/segmentation or an existing independent target basis, with exact hash and revision guards.', 'semantics' => 'replace', 'side_effects' => 'Writes only the subtitle draft workspace; does not alter media, content_revision, or publication.' ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/subtitle-import/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\d+)/(?P<language>[A-Za-z0-9-]+)', [
        'methods' => 'POST',
        'callback' => [$controller, 'import_subtitle_text'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'required' => true ],
            'entity_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
            'timeline_group' => [ 'type' => 'string', 'maxLength' => 64, 'default' => 'original' ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'subtitle_text' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 2097152, 'required' => true ],
            'announce_on_publish' => [ 'type' => 'boolean' ],
        ],
        'iarf_mcp' => [ 'summary' => 'Bootstrap one new canonical subtitle track from small bounded VTT/SRT text. Manager-only and JSON-only; refuses an existing subtitle identity so later corrections cannot bypass guarded revision workflows. For local SRT/VTT files prefer the Drive start/PUT/complete lifecycle instead of passing thousands of cue lines as JSON.', 'semantics' => 'create', 'side_effects' => 'Creates canonical subtitle media and advances content_revision; does not publish the course.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\d+)/(?P<language>[A-Za-z0-9-]+)/apply', [
        'methods' => 'POST',
        'callback' => [$controller, 'apply_subtitle_workspace'],
        'permission_callback' => [$controller, 'check_subtitle_workspace_write_permission'],
        'args' => [
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'required' => true ],
            'entity_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
            'timeline_group' => [ 'type' => 'string', 'maxLength' => 64 ],
            'target_language' => [ 'type' => 'string', 'maxLength' => 35 ],
            'expected_draft_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'expected_source_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'required' => true ],
            'expected_timing_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Optional timing-basis fence; when supplied it must equal the saved draft timing hash.' ],
            'expected_target_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Required when a canonical target subtitle exists; must equal its current hash.' ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'idempotency_key' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$' ],
        ],
        'iarf_mcp' => [ 'summary' => 'Apply saved subtitle wording on the fixed source or existing independent target timing/segmentation. Target-basis applies require expected_target_hash.', 'semantics' => 'transition', 'side_effects' => 'Advances content_revision and canonical subtitle media; does not publish the course.' ],
    ]);

    $translation_batch_unit = [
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
    ];
    $translation_transition_unit = [
        'type' => 'object',
        'required' => [ 'entity_type', 'entity_id', 'source_hash' ],
        'properties' => [
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ] ],
            'entity_id' => [ 'type' => 'integer', 'minimum' => 1 ],
            'source_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
        ],
        'additionalProperties' => false,
    ];

    register_rest_route($ns, '/courses/(?P<id>\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)/drafts', [
        'methods' => 'PATCH',
        'callback' => [$controller, 'save_translation_drafts'],
        'permission_callback' => [$controller, 'check_translation_permission'],
        'args' => [
            'source_language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'provenance' => [ 'type' => 'string', 'enum' => [ 'manual', 'mcp', 'import' ], 'default' => 'manual' ],
            'units' => [
                'type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'required' => true,
                'items' => $translation_batch_unit,
            ],
        ],
        'iarf_mcp' => [
            'summary' => 'Atomically save up to 100 target-language drafts against exact per-unit source hashes.',
            'semantics' => 'merge',
            'patch_supported' => true,
            'side_effects' => 'All units commit or roll back together; content_revision advances once and every text-changed unit returns to draft. A unit whose text is unchanged and only its review note changed keeps its state and actors, and does not advance content_revision.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)/transition', [
        'methods' => 'POST',
        'callback' => [$controller, 'transition_translation_batch'],
        'permission_callback' => [$controller, 'check_translation_permission'],
        'args' => [
            'source_language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'status' => [ 'type' => 'string', 'enum' => [ 'draft', 'in_review', 'approved' ], 'required' => true ],
            'review_notes' => [ 'type' => 'string', 'maxLength' => 20000 ],
            'units' => [
                'type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'required' => true,
                'items' => $translation_transition_unit,
            ],
        ],
        'iarf_mcp' => [
            'summary' => 'Atomically move up to 100 current translation units through one review step. Only managers may approve.',
            'semantics' => 'transition',
            'side_effects' => 'All units commit or roll back together and content_revision advances once. Publication still requires the course publication gate.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/localizations/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\d+)/(?P<language>[A-Za-z0-9-]+)', [
        'methods' => WP_REST_Server::EDITABLE,
        'callback' => [$controller, 'save_localization'],
        'permission_callback' => [$controller, 'check_translation_permission'],
        'args' => [
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'source_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'required' => true ],
            'title' => [ 'type' => 'string' ],
            'description' => [ 'type' => 'string' ],
            'provenance' => [ 'type' => 'string', 'enum' => [ 'manual', 'mcp', 'import' ], 'default' => 'manual' ],
            'review_notes' => [ 'type' => 'string', 'maxLength' => 20000 ],
            'still_correct' => [ 'type' => 'boolean' ],
        ],
        'iarf_mcp' => [
            'summary' => 'Patch a target-language draft; never overwrite canonical source text.',
            'semantics' => 'merge', 'patch_supported' => true,
            'side_effects' => 'A text change resets the localization to draft and advances content_revision; a change of review note only keeps the state, provenance, source hash and actors, and does not advance content_revision. Does not approve or publish.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/translation-source/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\d+)', [
        'methods' => WP_REST_Server::EDITABLE,
        'callback' => [$controller, 'update_translation_source'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [
            'id' => [ 'type' => 'integer', 'minimum' => 1 ],
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ] ],
            'entity_id' => [ 'type' => 'integer', 'minimum' => 1 ],
            'title' => [ 'type' => 'string' ],
            'description' => [ 'type' => 'string' ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
        ],
        'iarf_mcp' => [
            'summary' => 'Edit one canonical source title/description from the side-by-side translation workspace.',
            'semantics' => 'merge',
            'side_effects' => 'Advances content_revision and marks affected translations stale; publication remains explicit.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/localizations/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\d+)/(?P<language>[A-Za-z0-9-]+)/transition', [
        'methods' => 'POST',
        'callback' => [$controller, 'transition_localization'],
        'permission_callback' => [$controller, 'check_translation_permission'],
        'args' => [
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'source_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'required' => true ],
            'status' => [ 'type' => 'string', 'enum' => [ 'draft', 'in_review', 'approved', 'published' ], 'required' => true ],
            'review_notes' => [ 'type' => 'string' ],
        ],
        'iarf_mcp' => [ 'summary' => 'Move a translation through review. Manager permission is additionally required for approved/published.', 'semantics' => 'transition', 'side_effects' => 'Published text is exposed only after the course publication gate succeeds.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/media-tracks', [
        [
            'methods' => 'GET', 'callback' => [$controller, 'get_media_tracks'], 'permission_callback' => [$controller, 'check_media_read_permission'],
            'iarf_mcp' => [ 'summary' => 'Read typed audio/video/subtitle/document tracks and provider sources.', 'side_effects' => 'none' ],
        ],
        [
            'methods' => 'POST', 'callback' => [$controller, 'save_media_track'], 'permission_callback' => [$controller, 'check_edit_permission'],
            'iarf_mcp' => [ 'summary' => 'Create a logical media track referencing existing Library/provider assets.', 'semantics' => 'create', 'side_effects' => 'Does not upload binary data or publish captions.' ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/media-tracks/(?P<track_id>\d+)', [
        [
            'methods' => WP_REST_Server::EDITABLE, 'callback' => [$controller, 'save_media_track'], 'permission_callback' => [$controller, 'check_edit_permission'],
            'iarf_mcp' => [ 'summary' => 'Update a typed media track; supplied sources replace the source list.', 'semantics' => 'merge', 'replacement_fields' => [ 'sources' ] ],
        ],
        [
            'methods' => 'DELETE', 'callback' => [$controller, 'delete_media_track'], 'permission_callback' => [$controller, 'check_edit_permission'],
            'args' => [ 'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ] ],
            'iarf_mcp' => [ 'summary' => 'Delete only the LMS track reference; remote provider assets are retained.', 'side_effects' => 'Clears compatible legacy projections but never deletes YouTube/Drive files.' ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/source-subtitle-revision', [
        'methods' => 'POST',
        'callback' => [$controller, 'replace_source_subtitle_revision'],
        'permission_callback' => [$controller, 'check_source_subtitle_revision_permission'],
        'args' => [
            // target_language selects the actor's exact invitation grant; the
            // canonical source language and timeline are derived server-side.
            'target_language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
            'track_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'source_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'expected_library_version_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'expected_source_hash' => [ 'type' => 'string', 'minLength' => 64, 'maxLength' => 64, 'required' => true ],
        ],
        'iarf_mcp' => [ 'summary' => 'Replace exactly one existing canonical source subtitle through the scoped Library revision primitive. Requires manager permission or an active course/target-language source_subtitles grant; subtitle_file multipart upload and Idempotency-Key are required.', 'semantics' => 'replace', 'side_effects' => 'Advances the working course revision, invalidates explicitly source-hash-bound target subtitle drafts, and never changes canonical text, publication state, provider settings, or generic media tracks.' ],
    ]);

    $media_upload_context_args = [
        'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'required' => true ],
        'entity_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
		'role'                   => array(
			'type'     => 'string',
			'enum'     => array( 'main', 'dub', 'subtitle', 'transcript' ),
			'required' => true,
		),
        'dub_mode' => [ 'type' => 'string', 'enum' => [ 'alternate_audio', 'separate_video' ] ],
        'language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
        'timeline_group' => [ 'type' => 'string', 'maxLength' => 64, 'required' => true ],
        'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
        'track_id' => [
            'type' => 'integer',
            'minimum' => 1,
            'description' => 'Exact existing logical media track ID. Required for replace_sources=true and must match the entity, role, language, and timeline in this body.',
        ],
        'subtitle_edit_mode' => [ 'type' => 'string', 'enum' => [ 'replace_file' ], 'description' => 'Only explicit mode for replacing a ready subtitle file on its exact track.' ],
        'expected_subtitle_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Current selected canonical subtitle byte hash; required with replace_file.' ],
        'replace_sources' => [
            'type' => 'boolean',
            'description' => 'When true, replace the entire working source list once the incoming canonical version is ready. Only main/dub tracks may use this with an exact track_id and same_timing=true.',
        ],
        'same_timing' => [
            'type' => 'boolean',
            'description' => 'Required as true with replace_sources=true to attest that the existing captions/audio timeline remains valid.',
        ],
        'announce_on_publish' => [
            'type' => 'boolean',
            'description' => 'For session recordings, publish a course-feed activity and notify participants when this recording first becomes public.',
        ],
    ];

    register_rest_route($ns, '/courses/(?P<id>\d+)/media-uploads/file', [
        'methods' => 'POST', 'callback' => [$controller, 'upload_course_media_file'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $media_upload_context_args,
        'iarf_mcp' => [ 'summary' => 'Upload a file as a canonical Library version and atomically add it to an exact typed LMS track.', 'semantics' => 'create', 'side_effects' => 'Advances content_revision; does not publish.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/media-uploads/google-drive', [
        'methods' => 'POST', 'callback' => [$controller, 'start_course_media_drive_upload'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => array_merge( $media_upload_context_args, [
            'file_name' => [ 'type' => 'string', 'required' => true ],
            'file_type' => [ 'type' => 'string', 'required' => true ],
            'file_size' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'expected_sha256' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Optional lowercase SHA-256 integrity receipt for the local file bytes.' ],
            'resource_upload_id' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$', 'description' => 'Optional identity of the owning staged LMS resource upload operation.' ],
        ] ),
        'iarf_mcp' => [ 'summary' => 'Allocate an exact typed Google Drive resumable session and pending canonical Library version. Returns a temporary provider upload_url; no local path or file bytes are accepted by this route. Subtitle role supports a first track or explicit guarded replace_file on an existing ready track (validated SRT/VTT, 2 MiB cap, optional expected_sha256).', 'semantics' => 'create', 'side_effects' => 'Creates a processing media source and advances content_revision.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/media-uploads/google-drive/adopt', [
        'methods' => 'POST', 'callback' => [$controller, 'adopt_course_media_drive_file'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => array_merge( $media_upload_context_args, [
            'gdrive_id' => [ 'type' => 'string', 'required' => true ],
        ] ),
        'iarf_mcp' => [ 'summary' => 'Adopt an existing Google Drive file into an exact typed LMS target through the canonical Library lifecycle.', 'semantics' => 'create', 'side_effects' => 'Transfers Library ownership of the Drive asset after successful processing, advances content_revision, and does not publish.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/media-uploads/google-drive/complete', [
        'methods' => 'POST', 'callback' => [$controller, 'complete_course_media_drive_upload'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => array_merge( $media_upload_context_args, [
            'library_version_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'gdrive_id' => [ 'type' => 'string', 'required' => true ],
            'expected_sha256' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Optional lowercase SHA-256 integrity receipt for the local file bytes.' ],
            'file_size' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Optional exact local file size in bytes for subtitle completion.' ],
            'resource_upload_id' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$', 'description' => 'Optional identity of the owning staged LMS resource upload operation.' ],
        ] ),
        'iarf_mcp' => [ 'summary' => 'Complete the exact staged Drive version and promote its typed LMS source to ready. Subtitle completion keeps the same staged version ID while the canonical bytes become protected local VTT; guarded replacement retains the prior version and returns a timing/segmentation receipt.', 'semantics' => 'transition', 'side_effects' => 'Advances content_revision; does not publish.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/media-uploads/youtube', [
        'methods' => 'POST', 'callback' => [$controller, 'start_course_media_youtube_upload'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => array_merge( $media_upload_context_args, [
            'title' => [ 'type' => 'string', 'required' => true ],
            'description' => [ 'type' => 'string' ],
            'privacy_status' => [ 'type' => 'string', 'enum' => [ 'public', 'private', 'unlisted' ] ],
        ] ),
        'iarf_mcp' => [ 'summary' => 'Allocate a resumable YouTube provider session with a pending canonical Library version and typed LMS source. Returns a temporary provider upload_url; no local path or file bytes are accepted by this route.', 'semantics' => 'create', 'side_effects' => 'Advances content_revision; does not publish.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/media-uploads/youtube/link', [
        'methods' => 'POST', 'callback' => [$controller, 'link_course_media_youtube'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => array_merge( $media_upload_context_args, [
            'provider_ref' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{11}$', 'required' => true ],
            'title' => [ 'type' => 'string' ],
        ] ),
        'iarf_mcp' => [ 'summary' => 'Link an existing YouTube video to an exact typed LMS media track without allocating an upload session.', 'semantics' => 'create', 'side_effects' => 'Creates a canonical non-managed Library version and advances content_revision; does not publish.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/media-uploads/youtube/claim', [
        'methods' => 'POST', 'callback' => [$controller, 'claim_course_media_youtube_upload'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => array_merge( $media_upload_context_args, [
            'library_version_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'provider_ref' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{11}$', 'required' => true ],
        ] ),
        'iarf_mcp' => [ 'summary' => 'Bind a completed YouTube ID to its exact canonical version and promote the typed source to ready.', 'semantics' => 'transition', 'side_effects' => 'Advances content_revision; does not publish.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/delivery/preflight', [
        'methods' => 'POST',
        'callback' => [$controller, 'delivery_preflight'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'syllabus_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'files' => [ 'type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'required' => true ],
            'dry_run' => [ 'type' => 'boolean', 'enum' => [ true ] ],
        ],
        'iarf_mcp' => [ 'summary' => 'Validate a session delivery manifest and read exact upload and publication prerequisites without allocating files or changing the course.', 'semantics' => 'preview', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/publication-requests', [
        'methods' => 'POST', 'callback' => [$controller, 'request_publication'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $publication_args,
        'iarf_mcp' => [ 'summary' => 'Preflight integrations, then explicitly request gated publication of the current immutable candidate revision.', 'semantics' => 'create', 'side_effects' => 'After successful preflight, queues required Library/media/calendar/Zoom jobs; the prior revision remains public until they succeed.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/publication', [
        'methods' => 'GET', 'callback' => [$controller, 'get_current_publication'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [ 'summary' => 'Read the current course publication state with terminal, poll_after, current, and recommended_action fields.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/publication-preview', [
        'methods' => 'GET', 'callback' => [$controller, 'get_publication_preview'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'include_values' => [ 'type' => 'boolean', 'default' => false ],
            'notification_policy' => $publication_args['notification_policy'],
            'zoom_policy' => $publication_args['zoom_policy'],
        ],
        'iarf_mcp' => [ 'summary' => 'Read normalized draft changes separately from planned publication effects, Calendar actions and notification policy, guarded by content_revision. Uses the execution planner without creating a candidate or provider job.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/publication/schema', [
        'methods' => 'GET', 'callback' => [$controller, 'get_publication_schema'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [ 'summary' => 'Read the focused publication request and quiet-publication policy contract.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/publication/withdraw', [
        'methods' => 'POST',
        'callback' => [$controller, 'withdraw_publication'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
        ],
        'iarf_mcp' => [
            'summary' => 'Return a published course to a private working draft while retaining its immutable last-public revision.',
            'semantics' => 'transition',
            'side_effects' => 'Removes the course from public LMS and Library listings and removes its publication activity. Provider assets are retained for later republication.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/publication-requests/(?P<revision_id>\d+)/cancel', [
        'methods' => 'POST', 'callback' => [$controller, 'cancel_publication_request'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [ 'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ] ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/publication-requests/(?P<revision_id>\d+)', [
        'methods' => 'GET', 'callback' => [$controller, 'get_publication_request'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [ 'summary' => 'Read persistent candidate and sync-job status.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/sync-jobs/(?P<job_id>\d+)/retry', [
        'methods' => 'POST', 'callback' => [$controller, 'retry_sync_job'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [ 'summary' => 'Explicitly retry a failed/dead-letter publication job.', 'semantics' => 'transition', 'side_effects' => 'May retry external provider reconciliation using the existing idempotency key.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/sync-metrics', [
        'methods' => 'GET', 'callback' => [$controller, 'get_sync_metrics'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [ 'summary' => 'Read queue health and recent p95 save/publication timing metrics.', 'side_effects' => 'none' ],
    ]);

    $resource_fields = [
        'title' => [ 'type' => 'string' ],
        'description' => [ 'type' => 'string' ],
        'url' => [ 'type' => 'string' ],
        'library_item_id' => [ 'type' => 'integer', 'minimum' => 0 ],
        'library_version_id' => [ 'type' => 'integer', 'minimum' => 1 ],
        'library_sync_mode' => [ 'type' => 'string', 'enum' => [ 'owned', 'linked' ] ],
        'document_options' => IARF_LMS_Syllabus_Contract::attachment_schema()['properties']['document_options'],
        'reading_starts' => IARF_LMS_Syllabus_Contract::attachment_schema()['properties']['reading_starts'],
    ];
    $resource_revision_args = [
        'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
        'idempotency_key' => [ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$', 'required' => true ],
    ];
    $resource_create_args = array_merge( $resource_fields, [ 'syllabus_id' => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0 ], 'private_library_item_id' => [ 'type' => 'integer', 'minimum' => 1 ] ], $resource_revision_args );
    $resource_create_args['title']['required'] = true;
    $resource_update_args = array_merge( $resource_fields, $resource_revision_args );

    register_rest_route($ns, '/courses/(?P<id>\d+)/resources', [
        'methods' => 'GET',
        'callback' => [$controller, 'list_course_resources'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [
            'syllabus_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional course location filter; zero selects course-wide materials.' ],
            'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
            'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50 ],
        ],
        'iarf_mcp' => [
            'summary' => 'Read a bounded manager-only projection of draft course-material relationships.',
            'side_effects' => 'none',
            'response_contract' => 'Returns only relationship IDs, title/description, course location, Library item and sync mode, curated document options, current content revision, and effective access mode. Source URLs and provider locators are omitted.',
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/resources', [
        'methods' => 'POST',
        'callback' => [$controller, 'create_course_resource'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $resource_create_args,
        'iarf_mcp' => [
            'summary' => 'Add one resource relationship to a course draft or syllabus location.',
            'semantics' => 'create',
            'side_effects' => 'Saves one revision-guarded draft relationship. Explicit private_library_item_id also creates a course-owned file reference and navigation snapshot atomically, preserving the private original. No provider upload, publication or notification occurs.',
            'idempotency' => 'Required stable idempotency_key and expected_revision; the completed response is saved atomically with the draft mutation.',
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/resources/(?P<resource_id>\d+)', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_course_resource'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [
            'summary' => 'Read one draft course-material relationship by ID after verifying it belongs to the course.',
            'side_effects' => 'none',
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/resources/(?P<resource_id>\d+)', [
        'methods' => 'PATCH',
        'callback' => [$controller, 'update_course_resource'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $resource_update_args,
        'iarf_mcp' => [
            'summary' => 'Patch metadata on one existing resource relationship without changing its course location.',
            'semantics' => 'merge',
            'patch_supported' => true,
            'side_effects' => 'Saves one revision-guarded draft relationship. It does not publish or notify.',
            'idempotency' => 'Required stable idempotency_key and expected_revision; the completed response is saved atomically with the draft mutation.',
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/resources/(?P<resource_id>\d+)', [
        'methods' => 'DELETE',
        'callback' => [$controller, 'detach_course_resource'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $resource_revision_args,
        'iarf_mcp' => [
            'summary' => 'Detach one resource relationship from a course draft.',
            'semantics' => 'delete',
            'side_effects' => 'Removes only the course relationship. It never deletes Library or provider files and does not publish or notify.',
            'idempotency' => 'Required stable idempotency_key and expected_revision; the completed response is saved atomically with the draft mutation.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/resources/library', [
        'methods' => 'GET',
        'callback' => [ $controller, 'search_course_resource_library' ],
        'permission_callback' => [ $controller, 'check_edit_permission' ],
        'args' => [
            'search' => [ 'type' => 'string', 'minLength' => 0, 'maxLength' => 200, 'required' => true ],
            'scope' => [ 'type' => 'string', 'enum' => [ 'catalogue', 'private' ], 'default' => 'catalogue' ],
            'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'default' => 12 ],
        ],
        'iarf_mcp' => [
            'summary' => 'Find eligible Library links or browse your own private document sources with scope=private.',
            'side_effects' => 'none',
            'response_contract' => 'Returns redacted eligible item metadata, safe version identities and content_access. Private scope is actual-owner-only and permits an empty search. Catalogue links preserve Library access; explicit private copies follow course access after publication.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/resources/navigation/(?P<version_id>\d+)', [
        'methods' => 'GET',
        'callback' => [ $controller, 'read_course_resource_navigation' ],
        'permission_callback' => [ $controller, 'check_edit_permission' ],
        'iarf_mcp' => [
            'summary' => 'Read Library-owned navigation for one canonical document version.',
            'side_effects' => 'none',
            'response_contract' => 'Returns opaque TOC identities and bounded labels without provider paths or upload credentials.',
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/resources/navigation/(?P<version_id>\d+)', [
        'methods' => 'POST',
        'callback' => [ $controller, 'prepare_course_resource_navigation' ],
        'permission_callback' => [ $controller, 'check_edit_permission' ],
        'args' => [ 'version_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ] ],
        'iarf_mcp' => [
            'summary' => 'Prepare or refresh bounded Library navigation for one canonical document version.',
            'semantics' => 'transition',
            'side_effects' => 'Requests Library navigation processing only; it does not change the course draft or publish.',
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/resources/navigation/(?P<version_id>\d+)/resolve', [
        'methods' => 'POST',
        'callback' => [ $controller, 'resolve_course_resource_start' ],
        'permission_callback' => [ $controller, 'check_edit_permission' ],
        'args' => [
            'toc_entry_id' => [ 'type' => 'string', 'pattern' => '^toc_[a-f0-9]{24}$', 'required' => true ],
            'toc_revision' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'required' => true ],
            'source_fingerprint' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'required' => true ],
        ],
        'iarf_mcp' => [
            'summary' => 'Resolve one exact Library TOC entry and freshness fingerprint for an assigned reading start.',
            'semantics' => 'preview',
            'side_effects' => 'none',
            'response_contract' => 'Returns the Library-resolved selection metadata without provider paths or delivery URLs.',
        ],
    ]);

    $resource_upload_prepare_args = [
        'title' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'required' => true ],
        'description' => [ 'type' => 'string', 'maxLength' => 65536 ],
        'syllabus_id' => [ 'type' => 'integer', 'minimum' => 0, 'required' => true ],
        'file_name' => [ 'type' => 'string', 'maxLength' => 255, 'required' => true ],
        'file_type' => [ 'type' => 'string', 'enum' => [ 'application/pdf', 'application/epub+zip' ], 'required' => true ],
        'file_size' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 104857600, 'required' => true ],
        'expected_sha256' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$' ],
        'language' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35 ],
        'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
        'idempotency_key' => [ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$', 'required' => true ],
    ];
    register_rest_route($ns, '/courses/(?P<id>\d+)/resources/uploads', [
        'methods' => 'POST',
        'callback' => [ $controller, 'prepare_course_resource_upload' ],
        'permission_callback' => [ $controller, 'check_edit_permission' ],
        'args' => $resource_upload_prepare_args,
        'iarf_mcp' => [
            'summary' => 'Prepare one revision-guarded course resource and its exact private Library upload ticket.',
            'semantics' => 'create',
            'side_effects' => 'Creates one course resource and stages its canonical Library source; does not accept bytes or publish.',
            'idempotency' => 'Requires a stable key and expected course revision; retries must use the exact same metadata and file declaration.',
            'response_contract' => 'Use network_lms_resources action prepare_upload. PUT raw file bytes to data.upload_url with an HTTP client, then use complete_upload with the returned operation_id and content_revision. Do not pass a local path or binary body to MCP. Publication is a separate step.',
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})', [
        'methods' => 'GET',
        'callback' => [ $controller, 'inspect_course_resource_upload' ],
        'permission_callback' => [ $controller, 'check_edit_permission' ],
        'iarf_mcp' => [
            'summary' => 'Inspect one course-manager-owned resource upload operation and reconcile its exact staged Library version.',
            'side_effects' => 'May advance private upload-journal reconciliation metadata; does not publish.',
            'response_contract' => 'Use network_lms_resources action inspect_upload with course_id and operation_id to recover the current upload phase before retrying.',
        ],
    ]);
    foreach ( [ 'complete', 'cancel' ] as $resource_upload_action ) {
        register_rest_route($ns, '/courses/(?P<id>\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})/' . $resource_upload_action, [
            'methods' => 'POST',
            'callback' => [ $controller, 'complete' === $resource_upload_action ? 'complete_course_resource_upload' : 'cancel_course_resource_upload' ],
            'permission_callback' => [ $controller, 'check_edit_permission' ],
            'args' => [
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
                'idempotency_key' => [ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$', 'required' => true ],
            ],
            'iarf_mcp' => [
                'summary' => 'complete' === $resource_upload_action ? 'Complete the exact staged resource Library version after its bytes are uploaded.' : 'Cancel the exact uncompleted resource upload while preserving provider bytes.',
                'semantics' => 'complete' === $resource_upload_action ? 'transition' : 'delete',
                'side_effects' => 'complete' === $resource_upload_action ? 'Promotes the staged source through the existing LMS media lifecycle; does not publish.' : 'Removes only the new course relationship when safe; it never deletes remote provider bytes or Library history.',
                'idempotency' => 'Requires a stable action key and the current expected course revision.',
                'response_contract' => 'Use network_lms_resources action ' . $resource_upload_action . '_upload with course_id, operation_id, and the revision-guarded action body. Publication is a separate step.',
            ],
        ]);
    }

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_syllabus_edit'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [
            'context' => [ 'type' => 'string', 'enum' => [ 'edit' ], 'default' => 'edit' ],
            'include_schema' => [ 'type' => 'boolean', 'default' => false ],
        ],
        'iarf_mcp' => [
            'summary' => 'Read the compact, canonical, writable syllabus snapshot with course and syllabus revision guards.',
            'side_effects' => 'none',
            'schema_endpoint' => '/courses/{id}/syllabus/schema',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/schema', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_syllabus_schema'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [ 'operation' => [ 'type' => 'string', 'enum' => [ 'all', 'create_item', 'patch_item', 'patch_items', 'replace', 'reorder' ], 'default' => 'all' ] ],
        'iarf_mcp' => [
            'summary' => 'Read the focused canonical syllabus replacement and patch schemas.',
            'side_effects' => 'none',
        ],
    ]);

    $create_item_args = IARF_LMS_Syllabus_Contract::create_schema_document();
    $create_item_args['item'] = [ 'type' => 'object', 'additionalProperties' => true, 'required' => true ];
    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/items', [
        'methods' => 'POST', 'callback' => [$controller, 'create_syllabus_item'], 'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $create_item_args,
        'iarf_mcp' => [ 'summary' => 'Append one new session with its occurrences and materials while preserving the existing syllabus.', 'semantics' => 'create', 'side_effects' => 'Saves one revision-guarded working draft and returns created IDs; does not publish or notify.', 'dry_run' => 'Set dry_run=true to preview the same operation without a write.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/items/(?P<syllabus_id>\d+)', [
        'methods' => 'PATCH',
        'callback' => [$controller, 'patch_syllabus_item'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => IARF_LMS_Syllabus_Contract::patch_args( true ),
        'iarf_mcp' => [
            'summary' => 'Patch one session or occurrence without resending or deleting untouched syllabus data.',
            'semantics' => 'merge',
            'patch_supported' => true,
            'replacement_fields' => [ 'contributors', 'attachments' ],
            'body' => 'Send writable fields directly with expected_revision, or place them under changes. Do not use both forms.',
            'dry_run' => 'Set dry_run=true on the same PATCH route for a non-mutating change plan.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/items', [
        'methods' => 'PATCH',
        'callback' => [$controller, 'patch_syllabus_items'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => IARF_LMS_Syllabus_Contract::patch_args( false ),
        'iarf_mcp' => [
            'summary' => 'Atomically patch several sessions or occurrences while preserving all untouched syllabus data.',
            'semantics' => 'merge',
            'patch_supported' => true,
            'replacement_fields' => [ 'patches[].changes.contributors', 'patches[].changes.attachments' ],
            'dry_run' => 'Set dry_run=true on the same PATCH route for a non-mutating change plan.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/order', [
        'methods' => 'POST',
        'callback' => [$controller, 'reorder_syllabus'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => IARF_LMS_Syllabus_Contract::reorder_schema_document(),
        'iarf_mcp' => [
            'summary' => 'Reorder sessions, or the occurrences within a session, without resending the syllabus.',
            'semantics' => 'set',
            'side_effects' => 'Saves one revision-guarded working draft; does not publish or notify.',
            'dry_run' => 'Set dry_run=true for a non-mutating plan that lists the moved items.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus', [
        'methods' => 'POST',
        'callback' => [$controller, 'update_syllabus'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $syllabus_args,
        'iarf_mcp' => [
            'summary' => 'Validate or apply a complete syllabus replacement. Prefer the focused PATCH routes for small changes.',
            'semantics' => 'replace',
            'patch_supported' => false,
            'patch_routes' => [ '/courses/{id}/syllabus/items/{syllabus_id}', '/courses/{id}/syllabus/items' ],
            'dry_run' => 'Set dry_run=true or call the /preview route before applying.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/preview', [
        'methods' => 'POST',
        'callback' => [$controller, 'preview_syllabus'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => $syllabus_args,
        'iarf_mcp' => [
            'summary' => 'Validate and preview a complete syllabus replacement without mutation.',
            'semantics' => 'preview',
            'patch_supported' => false,
            'side_effects' => 'none',
        ],
    ]);

    // Course texts (P2). Manager routes share the course edit permission; the
    // single-text read is public and follows the course read's draft-or-published rule.
    $page_controller = new IARF_LMS_Page_Controller();
    register_rest_route($ns, '/courses/(?P<id>\d+)/pages', [
        'methods' => 'GET',
        'callback' => [$page_controller, 'list_pages'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => IARF_LMS_Page_Controller::list_args(),
        'iarf_mcp' => [
            'summary' => 'List the working course texts, beside the syllabus: structure.pages in unit order and, for managers, detached_pages.',
            'side_effects' => 'none',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/schema', [
        'methods' => 'GET',
        'callback' => [$page_controller, 'get_schema'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [
            'summary' => 'Read the text vocabulary (allowed HTML), limits, checks and the reading-minutes rule.',
            'side_effects' => 'none',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/(?P<syllabus_id>\d+)/pages', [
        'methods' => 'POST',
        'callback' => [$page_controller, 'create_page'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => IARF_LMS_Page_Controller::create_args(),
        'iarf_mcp' => [
            'summary' => 'Add a text at the end of one unit (a top-level syllabus row, not a time slot).',
            'semantics' => 'create',
            'side_effects' => 'Saves one revision-guarded working draft; does not publish or notify. Refused while a publication is in progress unless supersede_candidate is true.',
            'dry_run' => 'Set dry_run=true to normalise and check without a write.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/(?P<syllabus_id>\d+)/pages/order', [
        'methods' => 'POST',
        'callback' => [$page_controller, 'reorder_pages'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => IARF_LMS_Page_Controller::order_args(),
        'iarf_mcp' => [
            'summary' => 'Set the order of every text of one unit.',
            'semantics' => 'set',
            'side_effects' => 'Saves one revision-guarded working draft; does not publish or notify.',
            'dry_run' => 'Set dry_run=true to check the order without a write.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)', [
        'methods' => 'GET',
        'callback' => [$page_controller, 'get_page'],
        'permission_callback' => '__return_true',
        'args' => IARF_LMS_Page_Controller::read_args(),
        'iarf_mcp' => [
            'summary' => 'Read one text: the published version for learners, the working copy for managers, translators and authorised previews (view=working_draft).',
            'side_effects' => 'none',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)', [
        'methods' => 'PUT',
        'callback' => [$page_controller, 'update_page'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => IARF_LMS_Page_Controller::update_args(),
        'iarf_mcp' => [
            'summary' => 'Save a text: title, body (with expected_body_hash) and/or unit.',
            'semantics' => 'merge',
            'side_effects' => 'Saves one revision-guarded working draft; does not publish or notify. Refused while a publication is in progress unless supersede_candidate is true.',
            'dry_run' => 'Set dry_run=true to normalise and check (revision and body hash included) without a write.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)', [
        'methods' => 'DELETE',
        'callback' => [$page_controller, 'delete_page'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => IARF_LMS_Page_Controller::delete_args(),
        'iarf_mcp' => [
            'summary' => 'Delete one working text. A published course keeps serving it until the next publication.',
            'semantics' => 'delete',
            'side_effects' => 'Saves one revision-guarded working draft; published versions are kept. Refused while a publication is in progress unless supersede_candidate is true.',
            'dry_run' => 'Set dry_run=true to run every check without deleting; answers { deleted: false, dry_run: true, id, content_revision }.',
        ],
    ]);

    // Translations of course texts (P5). The language is in the path as BCP 47;
    // an editor or a translator assigned to that language may read and write.
    $page_translation_controller = new IARF_LMS_Page_Translation_Controller();
    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations', [
        'methods' => 'GET',
        'callback' => [$page_translation_controller, 'list_translations'],
        'permission_callback' => [$controller, 'check_page_translation_permission'],
        'iarf_mcp' => [
            'summary' => 'List every translation of one text with its status (draft, in_review or ready), staleness and reading time, the caller\'s can_submit and can_approve rights for that language, beside the current source hash.',
            'side_effects' => 'none',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations/(?P<language>[A-Za-z0-9-]+)', [
        'methods' => 'GET',
        'callback' => [$page_translation_controller, 'get_translation'],
        'permission_callback' => [$controller, 'check_page_translation_permission'],
        'iarf_mcp' => [
            'summary' => 'Read one translation (with the caller\'s can_submit and can_approve rights for that language) and the current source text. 404 page_translation_not_found still returns the source under source.',
            'side_effects' => 'none',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations/(?P<language>[A-Za-z0-9-]+)', [
        'methods' => 'PUT',
        'callback' => [$page_translation_controller, 'save_translation'],
        'permission_callback' => [$controller, 'check_page_translation_permission'],
        'args' => IARF_LMS_Page_Translation_Controller::update_args(),
        'iarf_mcp' => [
            'summary' => 'Create or save one text translation. A save by someone without approve rights sends a ready translation back to in_review for review (the response carries a translation_sent_for_review check); an approver\'s save keeps the status.',
            'semantics' => 'merge',
            'side_effects' => 'Saves one revision-guarded working draft; does not publish or notify. Refused while a publication is in progress unless supersede_candidate is true.',
            'dry_run' => 'Set dry_run=true to normalise and check (revision, body hash and source hash) without a write.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations/(?P<language>[A-Za-z0-9-]+)', [
        'methods' => 'DELETE',
        'callback' => [$page_translation_controller, 'delete_translation'],
        'permission_callback' => [$controller, 'check_page_translation_permission'],
        'args' => IARF_LMS_Page_Translation_Controller::delete_args(),
        'iarf_mcp' => [
            'summary' => 'Delete one text translation. Published versions are kept, so a published course keeps serving it until the next publication.',
            'semantics' => 'delete',
            'side_effects' => 'Saves one revision-guarded working draft. Refused while a publication is in progress unless supersede_candidate is true.',
            'dry_run' => 'Set dry_run=true to run every check without deleting.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations/(?P<language>[A-Za-z0-9-]+)/status', [
        'methods' => 'POST',
        'callback' => [$page_translation_controller, 'set_status'],
        'permission_callback' => [$controller, 'check_page_translation_permission'],
        'args' => IARF_LMS_Page_Translation_Controller::status_args(),
        'iarf_mcp' => [
            'summary' => 'Move one text translation between draft, in_review and ready. Sending for review needs submit rights; marking ready needs approve rights (otherwise 403 page_translation_approval_required), as does changing a ready text at all. Ready translations are published with the next course publication.',
            'semantics' => 'set',
            'side_effects' => 'Saves one revision-guarded working draft; does not publish or notify. Refused while a publication is in progress unless supersede_candidate is true.',
            'dry_run' => 'Set dry_run=true to check the transition without a write.',
        ],
    ]);

    // Figures in course texts (P6). A course editor, or a translator assigned to
    // the language the upload names, may stage one image and place it on the
    // working copy; the byte PUT is authorised by its single-use token alone.
    $figure_controller = new IARF_LMS_Figure_Upload_Controller();
    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/figures/uploads', [
        'methods' => 'POST',
        'callback' => [$figure_controller, 'start'],
        'permission_callback' => [$figure_controller, 'check_permission'],
        'args' => $schema_args( IARF_LMS_Figure_Upload_Controller::start_schema() ),
        'iarf_mcp' => [
            'summary' => 'Stage one text figure with a frozen placement, revision and metadata. The client PUTs raw bytes to upload_url with the returned headers.',
            'semantics' => 'create',
            'side_effects' => 'Allocates a private expiring upload ticket and reads the target text to check the heading; no image, text or publication change yet.',
            'transfer' => 'MCP never carries bytes: PUT the file to data.upload_url outside MCP, copying data.headers.',
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/figures/uploads/(?P<upload_id>[a-f0-9]{64})/bytes', [
        'methods' => 'PUT',
        'callback' => [$figure_controller, 'receive'],
        'permission_callback' => '__return_true',
        'args' => [ 'upload_id' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'required' => true ] ],
        'iarf_mcp' => [
            'summary' => 'Upload-only byte receiver: the frozen ticket in X-IARF-Upload-Token is mandatory. Use the returned upload URL outside MCP.',
            'side_effects' => 'Validates and stages the bounded image bytes (raster re-detected, SVG sanitised); cannot create a figure or save a text.',
        ],
    ]);
    register_rest_route($ns, '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/figures/uploads/complete', [
        'methods' => 'POST',
        'callback' => [$figure_controller, 'complete'],
        'permission_callback' => [$figure_controller, 'check_complete_permission'],
        'args' => $schema_args( IARF_LMS_Figure_Upload_Controller::complete_schema() ),
        'iarf_mcp' => [
            'summary' => 'Ingest a staged figure, register it on the course and place it on the working copy when the ticket froze a place. Receipt replay does not duplicate the write.',
            'semantics' => 'create',
            'side_effects' => 'Creates one private image and its working course reference; may save one revision-guarded working text or translation. Does not publish or notify.',
        ],
    ]);

    // Course sections and heading translations (P7). The structure save is a
    // manager route; heading translations follow the text-translation permission,
    // including a translator assigned to the language in the path.
    $structure_controller = new IARF_LMS_Structure_Controller();
    register_rest_route($ns, '/courses/(?P<id>\d+)/structure', [
        'methods' => 'GET',
        'callback' => [$structure_controller, 'get_structure'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'iarf_mcp' => [
            'summary' => 'Read the working course sections, the resolved membership of every unit, the empty sections and the "no live meeting" list.',
            'side_effects' => 'none',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/structure', [
        'methods' => 'PUT',
        'callback' => [$structure_controller, 'save_structure'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => IARF_LMS_Structure_Controller::structure_args(),
        'iarf_mcp' => [
            'summary' => 'Save every section of a course, the membership of every unit and the "no live meeting" list in one revision-guarded write.',
            'semantics' => 'set',
            'side_effects' => 'Saves one revision-guarded working draft; does not publish or notify and never changes unit order. Refused while a publication is in progress unless supersede_candidate is true.',
            'dry_run' => 'Set dry_run=true to validate and read the structure and checks it would produce without a write.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/structure/translations', [
        'methods' => 'GET',
        'callback' => [$structure_controller, 'list_translations'],
        'permission_callback' => [$controller, 'check_page_translation_permission'],
        'args' => [
            'page_ids' => [ 'type' => 'string', 'required' => false, 'maxLength' => 4000, 'description' => 'Comma-separated ids of the course texts whose translation status in this language to list.' ],
            'language' => [ 'type' => 'string', 'required' => true, 'maxLength' => 35, 'description' => 'Target BCP 47 language of the course; not the source language.' ],
        ],
        'iarf_mcp' => [
            'summary' => 'List every section of the course beside its heading translation in one language, with status and update time, and the status of each text named in page_ids.',
            'side_effects' => 'none',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/structure/translations/(?P<language>[A-Za-z0-9-]+)', [
        'methods' => 'PUT',
        'callback' => [$structure_controller, 'save_translations'],
        'permission_callback' => [$controller, 'check_page_translation_permission'],
        'args' => IARF_LMS_Structure_Controller::translation_args(),
        'iarf_mcp' => [
            'summary' => 'Save or delete the heading translations of the listed sections in one language. Only the listed sections change.',
            'semantics' => 'merge',
            'side_effects' => 'Saves one revision-guarded working draft; does not publish or notify. Refused while a publication is in progress unless supersede_candidate is true.',
            'dry_run' => 'Set dry_run=true to validate and read the result without a write.',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/enrollments', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_enrollments'],
        'permission_callback' => '__return_true',
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/management/enrollments', [
        'methods' => 'POST',
        'callback' => [$controller, 'add_enrollments'],
        'permission_callback' => [$controller, 'check_add_participants_permission'],
        'args' => [
            'user_ids' => [
                'type' => 'array',
                'required' => true,
                'minItems' => 1,
                'maxItems' => 100,
                'items' => [ 'type' => 'integer', 'minimum' => 1 ],
                'description' => 'Approved members to add to the published course. Each gets one email, and each is answered on their own.',
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/enrollments/(?P<user_id>\d+)', [
        'methods' => 'POST',
        'callback' => [$controller, 'update_enrollment'],
        'permission_callback' => [$controller, 'check_edit_permission'],
        'args' => [
            'status' => [ 'type' => 'string', 'required' => true, 'enum' => [ 'active', 'pending', 'completed', 'dropped' ] ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/activity', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_course_activity'],
        'permission_callback' => '__return_true',
        'args' => [
            'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
            'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10 ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/attachments/(?P<attachment_id>\d+)/download', [
        'methods' => 'GET, HEAD',
        'callback' => [$controller, 'download_attachment'],
        'permission_callback' => '__return_true',
        'args' => [
            'resource_item_id' => [
                'type' => 'integer',
                'minimum' => 0,
                'default' => 0,
                'description' => 'Select an approved document choice (primary or listed alternative) for this material. Any other item is rejected; versions can never be overridden.',
            ],
            'language' => [
                'type' => 'string',
                'maxLength' => 35,
                'default' => '',
                'description' => 'Requested BCP 47 document language. The authoritative resolver picks the chosen descriptor; unknown languages fall back to the primary.',
            ],
            'lang' => [
                'type' => 'string',
                'maxLength' => 35,
                'default' => '',
                'description' => 'Course/user language choice used as the default document request when language is absent.',
            ],
            'view' => [
                'type' => 'string',
                'enum' => [ 'working_draft' ],
                'description' => 'Authorized draft preview only: managers and active named grantees may pass view=working_draft to read working-draft materials. Any other value is rejected; omitting view reads the published revision.',
            ],
        ],
        'iarf_mcp' => [
            'summary' => 'Download the authoritative document choice for one material. Without params the primary behaves as before; resource_item_id selects one approved primary/alternative item (any other item is rejected and versions can never be overridden) and language/lang selects the requested document language through the same resolver that feeds the reader.',
            'semantics' => 'read',
            'side_effects' => 'none',
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/syllabus/(?P<syllabus_id>\d+)/download/(?P<kind>media|subtitle)', [
        'methods' => 'GET, HEAD',
        'callback' => [$controller, 'download_syllabus_file'],
        'permission_callback' => '__return_true',
        'args' => [
            'view' => [
                'type' => 'string',
                'enum' => [ 'working_draft' ],
                'description' => 'Authorized draft preview only: managers and active named grantees may pass view=working_draft to read working-draft media. Any other value is rejected.',
            ],
        ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/enroll', [
        'methods' => 'POST',
        'callback' => [$controller, 'enroll_user'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/leave', [
        'methods' => 'POST',
        'callback' => [$controller, 'leave_user'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/progress', [
        'methods' => 'POST',
        'callback' => [$controller, 'update_progress'],
        'permission_callback' => function() { return is_user_logged_in(); },
    ]);

    register_rest_route($ns, '/webhooks/zoom', [
        'methods' => 'POST',
        'callback' => [$controller, 'zoom_webhook'],
        'permission_callback' => [$controller, 'verify_zoom_webhook_request'],
    ]);

    register_rest_route($ns, '/admin/zoom-settings', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_zoom_settings'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
    ]);

    register_rest_route($ns, '/admin/zoom-settings', [
        'methods' => 'POST',
        'callback' => [$controller, 'update_zoom_settings'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
    ]);

    register_rest_route($ns, '/admin/pandrator-settings', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_pandrator_settings'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
        'iarf_mcp' => [ 'summary' => 'Read the Pandrator connection settings. Administrator only; secrets are reported as set flags, never values.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/admin/pandrator-settings', [
        'methods' => 'POST',
        'callback' => [$controller, 'update_pandrator_settings'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
        'args' => [
            'enabled' => [ 'type' => 'boolean' ],
            'origin' => [ 'type' => 'string', 'maxLength' => 300 ],
            'notify_user_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer', 'minimum' => 0 ] ],
            'account_map' => [ 'type' => 'object', 'additionalProperties' => [ 'type' => 'integer', 'minimum' => 1 ] ],
        ],
        'iarf_mcp' => [ 'summary' => 'Update the Pandrator connection settings (enabled, origin, staff to notify, account map). Administrator only; omitted fields keep their stored values and secrets are host configuration, never sent here.', 'semantics' => 'replace', 'side_effects' => 'Stores connection settings only; credentials are host-configuration secrets and are not accepted or returned.' ],
    ]);

    register_rest_route($ns, '/admin/pandrator-status', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_pandrator_status'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
        'iarf_mcp' => [ 'summary' => 'Pandrator connection status: enabled, origin, secret set flags, last contact and failure, and every binding with its languages. Administrator only.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/admin/pandrator-retry', [
        'methods' => 'POST',
        'callback' => [$controller, 'retry_pandrator'],
        'permission_callback' => [$controller, 'check_pandrator_binding_permission'],
        'args' => [
            'entry_id' => [ 'type' => 'integer', 'minimum' => 1 ],
        ],
        'iarf_mcp' => [ 'summary' => 'Send waiting Pandrator outbox entries at once, optionally only the named entry (and anything blocking its branch). Administrator only.', 'semantics' => 'transition', 'side_effects' => 'Attempts the stored idempotency keys against Pandrator now, in branch order.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pandrator-binding', [
        'methods' => 'POST',
        'callback' => [$controller, 'bind_pandrator'],
        'permission_callback' => [$controller, 'check_pandrator_binding_permission'],
        'args' => [
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'required' => true ],
            'entity_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'timeline_group' => [ 'type' => 'string', 'maxLength' => 64, 'required' => true ],
            'translation_project_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9-]{36}$', 'required' => true ],
            'branches' => [ 'type' => 'array', 'required' => true, 'items' => [ 'type' => 'object', 'required' => [ 'language', 'branch_id' ], 'additionalProperties' => false, 'properties' => [ 'language' => [ 'type' => 'string', 'maxLength' => 35 ], 'branch_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9-]{36}$' ] ] ] ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
        ],
        'iarf_mcp' => [ 'summary' => 'Bind one course recording timeline to a Pandrator translation project and its branches. Administrator only; reads the project and each branch session back and refuses unoffered languages, trashed branches and media-edit projects. Rebinding upserts per language: unchanged branches keep their last import, changed branches replace one language, unsent languages stay bound, and a branch bound elsewhere answers 409 pandrator_branch_bound.', 'semantics' => 'create', 'side_effects' => 'Stores the binding in the Network only; nothing is created or changed in Pandrator.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pandrator-binding/unbind', [
        'methods' => 'POST',
        'callback' => [$controller, 'unbind_pandrator'],
        'permission_callback' => [$controller, 'check_pandrator_binding_permission'],
        'args' => [
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'required' => true ],
            'entity_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'timeline_group' => [ 'type' => 'string', 'maxLength' => 64, 'required' => true ],
            'language' => [ 'type' => 'string', 'maxLength' => 35 ],
            'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
        ],
        'iarf_mcp' => [ 'summary' => 'Remove one bound language, or the whole Pandrator binding when language is omitted. Administrator only.', 'semantics' => 'delete', 'side_effects' => 'Removes Network binding rows only; nothing is changed in Pandrator.' ],
    ]);

    register_rest_route($ns, '/courses/(?P<id>\d+)/pandrator-outputs', [
        'methods' => 'POST',
        'callback' => [$controller, 'fetch_pandrator_outputs'],
        'permission_callback' => [$controller, 'check_pandrator_binding_permission'],
        'args' => [
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'course', 'syllabus', 'attachment' ], 'required' => true ],
            'entity_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'timeline_group' => [ 'type' => 'string', 'maxLength' => 64, 'required' => true ],
            'language' => [ 'type' => 'string', 'maxLength' => 35, 'required' => true ],
            'include' => [ 'type' => 'array', 'required' => true, 'items' => [ 'type' => 'string', 'enum' => [ 'subtitle', 'dub' ] ] ],
            'artifact_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9-]{36}$' ],
        ],
        'iarf_mcp' => [ 'summary' => 'Fetch Pandrator outputs for one bound language: queue the subtitle import of the branch selected head (or the named artifact) for the scheduled job, and list dub outputs through S7 without importing them. Administrator only.', 'semantics' => 'transition', 'side_effects' => 'Queues the subtitle import in the Network; the job then exports from Pandrator and lands the file in the course working revision. Dub outputs are listed only.' ],
    ]);

    register_rest_route($ns, '/import/candidates', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_importable_courses'],
        'permission_callback' => function() { return function_exists('iarf_user_can_manage_lms_courses') && iarf_user_can_manage_lms_courses(); },
        'args' => [
            'search' => ['type' => 'string', 'default' => '', 'maxLength' => 200],
            'page' => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
            'per_page' => ['type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 50],
        ],
    ]);

    register_rest_route($ns, '/import/execute', [
        'methods' => 'POST',
        'callback' => [$controller, 'import_course'],
        'permission_callback' => function() { return function_exists('iarf_user_can_manage_lms_courses') && iarf_user_can_manage_lms_courses(); },
    ]);

    register_rest_route($ns, '/admin/instructors', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_instructors'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
        'args' => [
            'search' => [ 'type' => 'string', 'maxLength' => 100 ],
            'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100 ],
            'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
        ],
        'iarf_mcp' => [ 'summary' => 'List global LMS course-author grants. Administrator only.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/admin/instructor-candidates', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_instructor_candidates'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
        'args' => [
            'search' => [ 'type' => 'string', 'maxLength' => 100 ],
            'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50 ],
            'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
        ],
        'iarf_mcp' => [ 'summary' => 'List eligible users for global LMS course-author access. Administrator only.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/admin/instructors', [
        'methods' => 'POST',
        'callback' => [$controller, 'add_instructor'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
        'args' => [
            'user_id' => [
                'type' => 'integer',
                'minimum' => 1,
                'required' => true,
                'description' => 'Existing WordPress user ID to designate as an LMS instructor.',
            ],
            'reason' => [
                'type' => 'string',
                'maxLength' => 500,
                'description' => 'Optional administrative reason retained in the LMS audit trail.',
            ],
        ],
        'iarf_mcp' => [ 'summary' => 'Grant global LMS course-author access to an existing user. Administrator only.', 'semantics' => 'create', 'side_effects' => 'Writes a durable LMS audit event.' ],
    ]);

    register_rest_route($ns, '/admin/instructors/(?P<id>\d+)', [
        'methods' => 'DELETE',
        'callback' => [$controller, 'remove_instructor'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
        'args' => [
            'reason' => [
                'type' => 'string',
                'maxLength' => 500,
                'description' => 'Optional administrative reason retained in the LMS audit trail.',
            ],
        ],
        'iarf_mcp' => [ 'summary' => 'Revoke global LMS course-author access. Administrator only.', 'semantics' => 'delete', 'side_effects' => 'Writes a durable LMS audit event.' ],
    ]);

    register_rest_route($ns, '/library/authors', [
        'methods' => 'GET',
        'callback' => [$controller, 'search_library_authors'],
        'permission_callback' => [$controller, 'can_use_author_tools'],
            'args' => [
                'search' => [ 'type' => 'string', 'required' => true ],
                'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ],
                'course_id' => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0 ],
                'include_network_candidates' => [ 'type' => 'boolean', 'default' => false ],
            ],
        'iarf_mcp' => [ 'summary' => 'Search canonical Library authors; optionally include bounded Network user candidates for course assignment.', 'side_effects' => 'none' ],
    ]);

    register_rest_route($ns, '/library/authors', [
            'methods' => 'POST',
            'callback' => [$controller, 'create_library_author'],
            'permission_callback' => [$controller, 'can_use_author_tools'],
        'args' => [
            'name' => [ 'type' => 'string', 'required' => true ],
            'network_user_id' => [ 'type' => 'integer', 'minimum' => 0 ],
            'entity_type' => [ 'type' => 'string', 'enum' => [ 'person', 'corporate' ] ],
            'bio' => [ 'type' => 'string' ],
            'apply' => [ 'type' => 'boolean', 'default' => false ],
            'course_id' => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0 ],
        ],
        'iarf_mcp' => [
            'summary' => 'Preview likely duplicates or explicitly create a canonical Library author.',
            'semantics' => 'create',
            'patch_supported' => false,
            'dry_run' => 'Mutation only occurs when apply=true; otherwise this returns a duplicate preview.',
        ],
    ]);

    register_rest_route($ns, '/library/authors/ensure-network-user/(?P<user_id>\d+)', [
        'methods' => 'POST',
        'callback' => [$controller, 'ensure_network_user_author'],
        'permission_callback' => [$controller, 'can_use_author_tools'],
        'args' => [
            'user_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'course_id' => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0 ],
        ],
        'iarf_mcp' => [
            'summary' => 'Resolve or create the canonical Library author for one Network user.',
            'semantics' => 'ensure',
            'side_effects' => 'Creates a Library author only when the user has no canonical mapping; it never grants LMS access.',
        ],
    ]);

    register_rest_route($ns, '/settings', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_settings'],
        'permission_callback' => '__return_true',
        'args' => [
            'inspect_partner_learning' => [ 'type' => 'boolean', 'default' => false ],
            // The interface language the catalogue header should be shown in.
            'lang' => [ 'type' => 'string', 'maxLength' => 35 ],
        ],
    ]);

    register_rest_route($ns, '/settings', [
        'methods' => 'POST',
        'callback' => [$controller, 'update_settings'],
        'permission_callback' => function() { return current_user_can('manage_options'); },
        'args' => [
            'share_links_enabled' => [ 'type' => 'boolean' ],
        ],
    ]);

    register_rest_route($ns, '/partner-learning', [
        'methods' => 'GET',
        'callback' => [$controller, 'get_partner_learning'],
        'permission_callback' => '__return_true',
    ]);
});
