<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function ( string $relative ) use ( $root ): string {
    $contents = file_get_contents( $root . '/' . $relative );
    if ( false === $contents ) {
        fwrite( STDERR, "Cannot read {$relative}.\n" );
        exit( 1 );
    }
    return $contents;
};
$line_count = static fn ( string $source ): int => substr_count( $source, "\n" ) + 1;
$debt_document = json_decode( $read( 'tests/structure-debt-baseline.json' ), true, 512, JSON_THROW_ON_ERROR );
if ( ( $debt_document['schema_version'] ?? null ) !== 1 || preg_match( '/^[a-f0-9]{40}$/', $debt_document['source_commit'] ?? '' ) !== 1 ) throw new RuntimeException( 'Unknown structure debt schema.' );
$bounded = static function ( string $owner, string $source, int $original_limit ) use ( $line_count, $debt_document, $read ): bool {
    $actual = $line_count( $source );
    $debt = $debt_document['entries'][ $owner ] ?? null;
    if ( null === $debt ) return $actual <= $original_limit;
    if ( ( $debt['original_limit'] ?? null ) !== $original_limit
        || ! is_int( $debt['maximum_lines'] ?? null )
        || ! in_array( $debt['removal_phase'] ?? null, [ 4, 6, 7 ], true )
        || empty( $debt['reason'] ) || empty( $debt['path'] )
        || $debt['maximum_lines'] < $original_limit
        || ! str_starts_with( $debt['path'], 'frontend/src/' ) && ! str_starts_with( $debt['path'], 'wp-content/plugins/iarf-network/inc/' )
        || str_contains( $debt['path'], '..' )
        || $read( $debt['path'] ) !== $source ) {
        throw new RuntimeException( 'Invalid explicit structure debt for ' . $owner );
    }
    if ( $actual > $original_limit ) {
        echo sprintf( "Deferred structure debt: %s %d/%d lines; removal phase %d.\n", $owner, $actual, $original_limit, $debt['removal_phase'] );
    }
    return $actual <= $debt['maximum_lines'];
};


// Tokenized method bodies tolerate formatting and wrappers, and exclude comments
// or an unrelated method containing the desired delegate's text.
$method_body = static function ( string $source, string $name ): string {
    $tokens = token_get_all( $source );
    $count = count( $tokens );
    for ( $i = 0; $i < $count; $i++ ) {
        if ( ! is_array( $tokens[ $i ] ) || $tokens[ $i ][0] !== T_FUNCTION ) continue;
        for ( $j = $i + 1; $j < $count; $j++ ) {
            $token = $tokens[ $j ];
            if ( is_array( $token ) && in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) continue;
            if ( ! is_array( $token ) || $token[0] !== T_STRING || $token[1] !== $name ) break;
            while ( $j < $count && $tokens[ $j ] !== '{' && $tokens[ $j ] !== ';' ) $j++;
            if ( $j >= $count || $tokens[ $j ] !== '{' ) return '';
            $depth = 1;
            $body = '';
            while ( ++$j < $count ) {
                $token = $tokens[ $j ];
                if ( $token === '{' ) $depth++;
                if ( $token === '}' && --$depth === 0 ) return $body;
                if ( is_array( $token ) && in_array( $token[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ) continue;
                $body .= is_array( $token ) ? $token[1] : $token;
            }
            return '';
        }
    }
    return '';
};

$loader = $read( 'wp-content/plugins/iarf-network/inc/lms/class-lms-loader.php' );
$lms_api = $read( 'wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
$syllabus_api = $read( 'wp-content/plugins/iarf-network/inc/lms/api/class-syllabus-controller.php' );
$download_api = $read( 'wp-content/plugins/iarf-network/inc/lms/api/class-course-download-controller.php' );
$course = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php' );
$course_import = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-library-import-service.php' );
$course_drafts = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php' );
$course_integrations = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php' );
$course_projection = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php' );
$member_service = $read( 'wp-content/plugins/iarf-network/inc/services/class-member-service.php' );
$member_profile_reader = $read( 'wp-content/plugins/iarf-network/inc/services/class-member-profile-reader.php' );
$meetings = $read( 'wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$meeting_media = $read( 'wp-content/plugins/iarf-network/inc/services/class-meeting-artifact-media-service.php' );
$activity = $read( 'wp-content/plugins/iarf-network/inc/services/class-activity-service.php' );
$activity_topics = $read( 'wp-content/plugins/iarf-network/inc/services/class-activity-topic-repository.php' );
$activity_topic_endpoints = $read( 'wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-topic-endpoints.php' );
$activity_writes = $read( 'wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php' );
$activity_moderation = $read( 'wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-moderation-subscriptions.php' );
$activity_poll_edit = $read( 'wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-poll-edit.php' );
$activity_tools = $read( 'wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-content-tools.php' );
$calendar = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php' );
$meeting_page = $read( 'frontend/src/features/groups/pages/GroupMeetings.tsx' );
$meeting_form = $read( 'frontend/src/features/groups/components/meetings/MeetingFormModal.tsx' );
$meeting_detail = $read( 'frontend/src/features/groups/components/meetings/MeetingDetailModal.tsx' );
$meeting_artifacts = $read( 'frontend/src/features/groups/components/meetings/MeetingArtifacts.tsx' );
$meeting_creator = $read( 'frontend/src/features/groups/components/meetings/MeetingArtifactCreator.tsx' );
$meeting_draft_documents = $read( 'frontend/src/features/groups/components/meetings/MeetingDraftDocuments.tsx' );
$meeting_documents = $read( 'frontend/src/features/groups/components/meetings/MeetingDocumentsPanel.tsx' );
$meeting_draft_command = $read( 'frontend/src/features/groups/components/meetings/drafts/useMeetingDraft.ts' );
$meeting_draft_manager = $read( 'frontend/src/features/groups/components/meetings/drafts/MeetingDraftManager.tsx' );
$meeting_draft_workspace = $read( 'frontend/src/features/groups/components/meetings/drafts/MeetingDraftWorkspace.tsx' );
$meeting_drive_search = $read( 'frontend/src/features/groups/components/meetings/useMeetingDriveSearch.ts' );
$meeting_editors = $read( 'frontend/src/features/groups/components/meetings/MeetingEditors.tsx' );
$meeting_settings_panel = $read( 'frontend/src/features/groups/components/meetings/MeetingSettingsPanel.tsx' );
$meeting_info_panel = $read( 'frontend/src/features/groups/components/meetings/MeetingInfoPanel.tsx' );
$meeting_editor_draft = $read( 'frontend/src/features/groups/components/meetings/useMeetingEditorDraft.ts' );
$meeting_workspace_commands = $read( 'frontend/src/features/groups/components/meetings/useMeetingWorkspaceCommands.ts' );
$meeting_settings_intent = $read( 'frontend/src/features/groups/components/meetings/useMeetingSettingsIntent.ts' );
$meeting_models = $read( 'frontend/src/features/groups/components/meetings/meetingModels.ts' );
$roster_page = $read( 'frontend/src/features/groups/pages/GroupRoster.tsx' );
$roster_settings = $read( 'frontend/src/features/groups/components/roster/ContainerSettingsModal.tsx' );
$roster_timeline = $read( 'frontend/src/features/groups/components/roster/ScheduleTimeline.tsx' );
$roster_item = $read( 'frontend/src/features/groups/components/roster/RosterItemModal.tsx' );
$roster_models = $read( 'frontend/src/features/groups/components/roster/rosterModels.ts' );
$route_preloads = $read( 'frontend/src/shared/navigation/routePreloads.tsx' );
$member_profile = $read( 'frontend/src/features/directory/components/member-tabs/MemberProfile.tsx' );
$member_activity = $read( 'frontend/src/features/directory/components/member-tabs/MemberActivity.tsx' );
$member_groups = $read( 'frontend/src/features/directory/components/member-tabs/MemberGroups.tsx' );
$member_notifications = $read( 'frontend/src/features/directory/components/member-tabs/MemberNotifications.tsx' );
$member_notification_settings = $read( 'frontend/src/features/directory/components/member-tabs/MemberNotificationSettings.tsx' );
$member_privacy = $read( 'frontend/src/features/directory/components/member-tabs/MemberPrivacySettings.tsx' );

$calendar_traits = [
    'context-helpers',
    'media-export-helpers',
    'email-templates',
    'display-projection',
    'notification-reminders',
    'rendering',
    'roster-notifications',
];

$checks = [
    'LMS loads its download controller before the compatibility API facade' =>
        str_contains( $lms_api, "require_once __DIR__ . '/class-course-download-controller.php';" )
        && strpos( $loader, 'api/class-course-download-controller.php' ) !== false
        && strpos( $loader, 'api/class-course-download-controller.php' )
            < strpos( $loader, 'api/class-lms-api-controller.php' ),
    'Course download callbacks share one lazy transport owner and the existing Course service' =>
        count( array_filter(
            [ 'download_attachment', 'download_syllabus_file' ],
            static fn ( string $name ): bool => preg_match(
                '/^\s*return\s+\$this->course_download_controller\(\)->' . preg_quote( $name, '/' ) . '\(\s*\$request\s*\);\s*$/',
                $method_body( $lms_api, $name )
            ) === 1
        ) ) === 2
        && str_contains( $method_body( $lms_api, 'course_download_controller' ), 'new IARF_LMS_Course_Download_Controller( $this->course_service )' )
        && str_contains( $download_api, 'final class IARF_LMS_Course_Download_Controller' )
        && str_contains( $download_api, 'private function serve_download_target' )
        && ! str_contains( $lms_api, 'private function serve_download_target' ),
    'LMS loads the syllabus controller before its compatibility API facade' =>
        str_contains( $lms_api, "require_once __DIR__ . '/class-syllabus-controller.php';" )
        && strpos( $loader, 'api/class-syllabus-controller.php' ) !== false
        && strpos( $loader, 'api/class-syllabus-controller.php' )
            < strpos( $loader, 'api/class-lms-api-controller.php' ),
    'The six syllabus callbacks delegate to one owner while shared policy stays in the facade' =>
        count( array_filter(
            [ 'update_syllabus', 'preview_syllabus', 'get_syllabus_edit', 'get_syllabus_schema', 'patch_syllabus_item', 'patch_syllabus_items' ],
            static fn ( string $name ): bool => preg_match(
                '/^\s*return\s+\$this->syllabus_controller\(\)->' . preg_quote( $name, '/' ) . '\(\s*\$request\s*\);\s*$/',
                $method_body( $lms_api, $name )
            ) === 1
        ) ) === 6
        && str_contains( $syllabus_api, 'final class IARF_LMS_Syllabus_Controller' )
        && str_contains( $syllabus_api, 'private function handle_syllabus_replacement' )
        && str_contains( $syllabus_api, 'private function handle_syllabus_patch' )
        && ! str_contains( $lms_api, 'private function handle_syllabus_replacement' )
        && ! str_contains( $lms_api, 'private function handle_syllabus_patch' )
        && str_contains( $method_body( $lms_api, 'migration_ready' ), 'IARF_LMS_Migration_Gate::writes_enabled()' )
        && str_contains( $method_body( $lms_api, 'check_edit_perm' ), 'IARF_LMS_Access_Policy::can_manage' ),
    'LMS loads the local draft writer before the Course facade' =>
        str_contains( $loader, 'class-course-draft-write-service.php' )
        && strpos( $loader, 'class-course-draft-write-service.php' ) < strpos( $loader, 'class-course-service.php' ),
    'Course draft writer APIs are exact compatibility delegates' =>
        count( array_filter( [
            'update_course' => '$id, $params, $applied_content_revision, $actor_user_id',
            'update_translation_source' => '$course_id, $entity_type, $entity_id, $params',
            'update_syllabus' => '$course_id, $items, $course_materials, $expected_revision, $created_ids, $applied_content_revision, $expected_structure_revision, $actor_user_id',
        ], static fn ( $arguments, $name ) =>
            preg_replace( '/\s+/', '', $method_body( $course, $name ) )
            === 'return$this->draft_write_service()->' . $name . '(' . preg_replace( '/\s+/', '', $arguments ) . ');', ARRAY_FILTER_USE_BOTH ) ) === 3,
    'Course Library import has one compatibility delegate and one schema probe' =>
        preg_replace( '/\s+/', '', $method_body( $course, 'import_from_library' ) )
            === 'return$this->library_import_service()->import_from_library($lib_id,$user_id);'
        && str_contains( $method_body( $course, 'library_import_service' ), 'new IARF_LMS_Course_Library_Import_Service' )
        && str_contains( $method_body( $course, 'library_import_service' ), '$this->attachment_supports_document_options()' )
        && str_contains( $course_import, 'final class IARF_LMS_Course_Library_Import_Service' )
		&& count(
			array_filter(
				array(
					'prepare_import_syllabus_media',
					'admit_import_library_references',
					'admit_import_library_media_choices',
					'normalize_import_item_metadata',
					'run_import_transaction_control',
					'import_attachment_v2',
					'decode_unicode',
				),
				static fn ( $name ) =>
					str_contains( $course_import, 'private function ' . $name . '(' ) && ! str_contains( $course, 'function ' . $name . '(' )
			)
		) === 7,
	// phpcs:ignore Generic.WhiteSpace.ScopeIndent.Incorrect -- The preceding multiline arrow value misidentifies this array key's scope; WordPress array indentation requires one tab.
	'Shared creation and import helpers retain exact private bridges' =>
		count(
			array_filter(
				array(
					'validate_course_params'               => '$params, $creating',
					'prepare_course_data'                  => '$params',
					'course_image_identity'                => '$course',
					'course_catalogue_image_identity'      => '$course',
					'attachment_supports_document_options' => '',
				),
				static fn ( $arguments, $name ) =>
				str_contains( $course, 'private function ' . $name . '(' )
				&& preg_replace( '/\s+/', '', $method_body( $course, $name ) )
				=== 'return$this->draft_write_service()->' . $name . '(' . preg_replace( '/\s+/', '', $arguments ) . ');',
				ARRAY_FILTER_USE_BOTH
			)
		) === 5,
    'Draft writer owns local structure and checked transactions without providers' =>
        str_contains( $course_drafts, 'final class IARF_LMS_Course_Draft_Write_Service' )
        && count( array_filter( [ 'replace_syllabus_rows', 'replace_attachments_for_scope', 'delete_media_tracks_for_entities', 'course_writer_rollback_error', 'validate_image_position_value' ], static fn ( $name ) =>
            str_contains( $course_drafts, 'private function ' . $name . '(' ) && ! str_contains( $course, 'function ' . $name . '(' ) ) ) === 5
        && str_contains( $course_drafts, 'new IARF_LMS_Course_Lifecycle_Transaction' )
        && str_contains( $course_drafts, 'IARF_LMS_Library_Attachment_Reference_Admission::admit' )
        && ! str_contains( $course_drafts, 'IARF_LMS_Zoom_Service' )
        && ! str_contains( $course_drafts, 'IARF_Cal_Helpers' )
        && ! str_contains( $course_drafts, 'START TRANSACTION' ),
    'LMS loads the publication integration owner before the Course facade' =>
        strpos( $loader, 'class-course-publication-integration-service.php' )
        < strpos( $loader, 'class-course-service.php' ),
    'Course publication integration APIs explicitly delegate to the retained owner' =>
        count( array_filter( [
            'validate_publication_integrations', 'reconcile_publication_integrations',
            'apply_publication_integration_state', 'reset_publication_integration_journal',
            'mark_publication_integration_journal_compensating',
            'publication_integration_state_from_journal', 'compensate_publication_integrations',
            'resync_calendar_snapshots',
        ], static fn ( $name ) => preg_match(
            '/publication_integration_service\s*\(\s*\)\s*->\s*' . $name . '\s*\(/',
            $method_body( $course, $name )
        ) === 1 ) ) === 8,
    'Publication integration owner contains provider recovery and payload hashing' =>
        str_contains( $course_integrations, 'final class IARF_LMS_Course_Publication_Integration_Service' )
        && str_contains( $course_integrations, 'private function calendar_source_payload' )
        && str_contains( $course_integrations, 'private function load_publication_integration_journal' )
        && str_contains( $course_integrations, 'private function persist_calendar_payload_hash' )
        && ! str_contains( $course, 'private function calendar_source_payload' )
        && ! str_contains( $course, 'private function load_publication_integration_journal' )
        && ! str_contains( $course_integrations, 'START TRANSACTION' ),
    'LMS loads the projection collaborator before its compatibility facade' =>
        strpos( $loader, 'class-course-projection-service.php' )
        < strpos( $loader, 'class-course-service.php' ),
    'Course facade retains the public read API and delegates it to the projection owner' =>
        preg_match( '/projection_service\s*\(\s*\)\s*->\s*get_courses\s*\(/', $method_body( $course, 'get_courses' ) ) === 1
        && preg_match( '/projection_service\s*\(\s*\)\s*->\s*get_course\s*\(\s*\$course_identifier\b/', $method_body( $course, 'get_course' ) ) === 1
        && str_contains( $course, 'IARF_LMS_Course_Projection_Service::calendar_rows_for_courses' )
        && str_contains( $course, 'IARF_LMS_Course_Projection_Service::reminder_enabled_course_ids' ),
    'Course projection owns read hydration and its batched external projections' =>
        str_contains( $course_projection, 'final class IARF_LMS_Course_Projection_Service' )
		&& str_contains( $course_projection, 'function library_versions_for_ids' )
        && str_contains( $course_projection, 'IARF_Events_Repository::event_start_dates' )
		&& ! str_contains( $course, 'function library_versions_for_ids' ),
    'Course compatibility facade meets its original size target' =>
        $bounded( 'course', $course, 2300 ),
    'Member profile reads are split into a bounded reader behind the member service' =>
        str_contains( $member_profile_reader, 'class IARF_Member_Profile_Reader' )
        && str_contains( $member_profile_reader, 'private function read_full_profile' )
        && str_contains( $member_profile_reader, 'private function collect_profile_fields' )
        && str_contains( $member_profile_reader, 'private function project_profile_fields' )
        && str_contains( $member_profile_reader, 'public function admin_get_user' )
        && str_contains( $member_service, 'private function profile_reader(): IARF_Member_Profile_Reader' )
        && str_contains( $method_body( $member_service, 'get_full_profile' ), 'profile_reader()->get_full_profile' )
        && str_contains( $method_body( $member_service, 'admin_get_user' ), 'profile_reader()->admin_get_user' )
        && ! str_contains( $member_service, 'function read_full_profile' )
        && $bounded( 'member_service', $member_service, 1000 )
        && $bounded( 'member_profile_reader', $member_profile_reader, 750 ),
    'Meetings facade retains artifact compatibility entry points as explicit delegates' =>
        str_contains( $meetings, 'IARF_Meeting_Artifact_Media_Service::register_artifact_media_hooks' )
        && str_contains( $meetings, 'IARF_Meeting_Artifact_Media_Service::process_artifact_job' )
        && str_contains( $meetings, 'IARF_Meeting_Artifact_Media_Service::register_local_artifact' ),
    'Meeting media owner contains storage, derivative, registry, preview, and cleanup behavior' =>
        str_contains( $meeting_media, 'final class IARF_Meeting_Artifact_Media_Service' )
        && str_contains( $meeting_media, 'function store_local_upload' )
        && str_contains( $meeting_media, 'function artifact_preview_url' )
        && str_contains( $meeting_media, 'function cleanup_artifact_derivative_files' )
        && ! str_contains( $meetings, 'function artifact_preview_url' ),
    'Meetings domain facade retains reviewed composition headroom' =>
        $bounded( 'meetings', $meetings, 2200 ),
    'Activity facade delegates topic query construction to its repository' =>
        str_contains( $activity, "require_once __DIR__ . '/class-activity-topic-repository.php';" )
        && str_contains( $activity, '$repository = $this->topic_repository();' )
        && str_contains( $activity, '$repository->root_rows' )
        && str_contains( $activity, '$repository->latest_rows' ),
    'Activity repository exclusively owns the batched topic SQL' =>
        str_contains( $activity_topics, 'final class IARF_Activity_Topic_Repository' )
        && substr_count( $activity_topics, 'UNION ALL' ) === 4
        && ! str_contains( $activity, 'UNION ALL' ),
    'Activity compatibility class composes cohesive endpoint modules and stays compact' =>
        $bounded( 'activity', $activity, 1100 )
        && str_contains( $activity, 'use IARF_Activity_Topic_Endpoints_Trait;' )
        && str_contains( $activity, 'use IARF_Activity_Write_Operations_Trait;' )
        && str_contains( $activity, 'use IARF_Activity_Moderation_Subscriptions_Trait;' )
        && str_contains( $activity, 'use IARF_Activity_Content_Tools_Trait;' ),
    'Activity endpoint modules remain cohesive and bounded' =>
        // Raised from 600 for the route-segment read and the viewer check in
        // resolve_activity_context (Network 1.1.846), and to 620 for the
        // course posting rule on group topics (Network 1.1.847).
        $bounded( 'activity_topic_endpoints', $activity_topic_endpoints, 620 )
        && str_contains( $activity_topic_endpoints, 'function get_global_topics' )
        // Raised from 800 to 815: the poll is written before the post, a renamed topic is counted again, and a change
        // to a poll with votes is refused. From 815: poll rows carry their times in UTC, and from 820 to 822: an
        // author's change of theme on their own post leaves the topic where it is.
        && $bounded( 'activity_writes', $activity_writes, 822 )
        && str_contains( $activity_writes, 'function create_activity_custom' )
        && $bounded( 'activity_poll_edit', $activity_poll_edit, 120 )
        && $bounded( 'activity_moderation', $activity_moderation, 600 )
        && str_contains( $activity_moderation, 'function set_pinned_activity' )
        && $bounded( 'activity_tools', $activity_tools, 150 ),
    'Calendar compatibility facade is compact and preserves the historic class API' =>
        $bounded( 'calendar', $calendar, 400 )
        && str_contains( $calendar, 'class IARF_Cal_Helpers' ),
    'Meetings route owns orchestration while feature modules own forms, workspaces, and artifacts' =>
        // Raised from 355: a meeting that cannot be opened says so (Network 1.1.877). And from 358: it passes on the
        // answer a mail link carries (Network 1.1.888). And from 361: a meeting leads to the form of the next one (Network 1.1.891).
        $bounded( 'meeting_page', $meeting_page, 372 )
        && str_contains( $meeting_page, "from '@/features/groups/components/meetings/drafts/MeetingDraftManager'" )
        && str_contains( $meeting_page, "from '@/features/groups/components/meetings/MeetingDetailModal'" )
        && str_contains( $meeting_form, 'export function MeetingFormModal' )
        && str_contains( $meeting_detail, 'export function MeetingDetailModal' )
        && str_contains( $meeting_artifacts, "export { ArtifactCreator } from './MeetingArtifactCreator'" )
        && str_contains( $meeting_creator, 'export function ArtifactCreator' )
        && str_contains( $meeting_form, 'MeetingDraftWorkspace' )
        && str_contains( $meeting_draft_workspace, 'useMeetingDraft' )
        && $bounded( 'meeting_draft_manager', $meeting_draft_manager, 150 )
        && str_contains( $meeting_detail, '<MeetingDocumentsPanel' ),
    'Meetings feature modules remain bounded and pure models have no React or API side effects' =>
        $bounded( 'meeting_form', $meeting_form, 1100 )
        // Raised from 828: the meeting's own time beside the reader's (Network 1.1.871).
        // And from 846: edits are held until they are saved, and people cannot be replaced before they have loaded (Network 1.1.874).
        // And from 860: an ended meeting says so, sections the keyboard can use, warnings about the calendar (Network 1.1.880).
        && $bounded( 'meeting_detail', $meeting_detail, 965 )
        && $bounded( 'meeting_artifacts', $meeting_artifacts, 550 )
        // Raised from 582: an upload clears the title it was sent with (Network 1.1.870). And from 588: labels tied to their fields (1.1.878).
        // And from 595: "no files" only after a search (1.1.880). And from 615: the default audience of every kind of document (1.1.895).
        && $bounded( 'meeting_creator', $meeting_creator, 620 )
        && $bounded( 'meeting_draft_documents', $meeting_draft_documents, 550 )
        && $bounded( 'meeting_documents', $meeting_documents, 200 )
        // Raised from 336 and 443: a draft kept when the sign-in ends, and one question before it closes (Network 1.1.874).
        // And from 370 and 545: a stopped publication can be continued or given up (Network 1.1.880).
        // And from 575: a new draft can open filled in from an earlier meeting (Network 1.1.891).
        // And from 585: one form for several dates (Network 1.1.895).
        && $bounded( 'meeting_draft_command', $meeting_draft_command, 415 )
        && $bounded( 'meeting_draft_workspace', $meeting_draft_workspace, 605 )
        && $bounded( 'meeting_drive_search', $meeting_drive_search, 120 )
        // Raised from 700: labels tied to their fields (Network 1.1.878).
        // And from 715: saving waits for a picture on its way into the text (Network 1.1.892).
        && $bounded( 'meeting_editors', $meeting_editors, 720 )
        && $bounded( 'meeting_settings_panel', $meeting_settings_panel, 350 )
        && $bounded( 'meeting_info_panel', $meeting_info_panel, 80 )
        && $bounded( 'meeting_editor_draft', $meeting_editor_draft, 100 )
        && $bounded( 'meeting_workspace_commands', $meeting_workspace_commands, 200 )
        && $bounded( 'meeting_settings_intent', $meeting_settings_intent, 80 )
        && ! str_contains( $meeting_models, 'useQuery' )
        && ! str_contains( $meeting_models, 'useState' )
        && ! str_contains( $meeting_models, 'from \'react\'' ),
    'Roster route owns orchestration while feature modules own settings, timeline, and item editing' =>
        // Raised from 548: names on an item's buttons (Network 1.1.878).
        // And from 565: the one roster screen, guests included (Network 1.1.880).
        $bounded( 'roster_page', $roster_page, 620 )
        && str_contains( $roster_page, "from '@/features/groups/components/roster/ContainerSettingsModal'" )
        && str_contains( $roster_page, "from '@/features/groups/components/roster/RosterItemModal'" )
        && str_contains( $roster_settings, 'export function ContainerSettingsModal' )
        && str_contains( $roster_timeline, 'export function ScheduleTimeline' )
        && str_contains( $roster_item, 'export function ItemModal' ),
    'Roster feature modules remain bounded and the route contains no form implementation' =>
        // Raised from 577: names on fields and buttons (Network 1.1.878).
        $bounded( 'roster_settings', $roster_settings, 615 )
        // Raised from 485 and 865: windows the keyboard can use, with names on their buttons (Network 1.1.877).
        // And from 490 and 878: names on fields and buttons (Network 1.1.878).
        // And from 515: the same for guests (Network 1.1.880).
        // And from 565: a whole course is edited or deleted from its window (Network 1.1.895).
        && $bounded( 'roster_timeline', $roster_timeline, 605 )
        // Reviewed composition headroom: payload and commands have separate owners.
        // Raised from 844: the form asks before typed text goes (Network 1.1.874).
        // And from 932: people as the roster knows them, and the field a refusal is about (Network 1.1.880).
        && $bounded( 'roster_item', $roster_item, 1025 )
        && str_contains( $roster_item, 'buildRosterItemPayload(' )
        && ! str_contains( $roster_item, 'useMutation' )
        // Raised from 110: a course sends only what was changed, and what it was made from (Network 1.1.895).
        && $bounded( 'roster_payload', $read( 'frontend/src/features/groups/components/roster/rosterItemPayload.ts' ), 155 )
        && $bounded( 'roster_command', $read( 'frontend/src/features/groups/components/roster/useRosterItemCommand.ts' ), 80 )
        && ! str_contains( $roster_page, 'react-hook-form' )
        && ! str_contains( $roster_models, 'useMutation' ),
    'Member tabs load directly from their own bounded route modules' =>
        ! file_exists( $root . '/frontend/src/features/directory/pages/MemberTabs.tsx' )
        && ! str_contains( $route_preloads, 'pages/MemberTabs' )
        && substr_count( $route_preloads, "import('@/features/directory/components/member-tabs/" ) === 8,
    'Member route modules are cohesive and bounded' =>
        $bounded( 'member_profile', $member_profile, 600 )
        && str_contains( $member_profile, 'export function MemberProfile' )
        && str_contains( $member_profile, "import('./MemberEditProfile')" )
        && ! str_contains( $member_profile, 'react-easy-crop' )
        && str_contains( $member_activity, "import PostUpdateModal from '@/shared/components/LazyPostUpdateModal'" )
        && ! str_contains( $member_activity, "import PostUpdateModal from '@/shared/components/PostUpdateModal'" )
        && $bounded( 'member_editor', $read( 'frontend/src/features/directory/components/member-tabs/MemberEditProfile.tsx' ), 130 )
        && $bounded( 'member_photo', $read( 'frontend/src/features/directory/profile/ProfilePhoto.tsx' ), 130 )
        // Existing managed-value admission and partial-save feedback belong to
        // this one command lifecycle; allow its reviewed 97-line implementation.
        // Raised from 112: a refused save says why in the reader's language (Network 1.1.878).
        && $bounded( 'member_command', $read( 'frontend/src/features/directory/components/member-tabs/useMemberProfileCommand.ts' ), 127 )
        && $bounded( 'member_groups', $member_groups, 423 )
        && str_contains( $member_groups, 'export function MemberGroups' )
        && $bounded( 'member_notifications', $member_notifications, 300 )
        && str_contains( $member_notifications, 'export function MemberNotifications' )
        && $bounded( 'member_notification_settings', $member_notification_settings, 771 )
        && str_contains( $member_notification_settings, 'useNotificationPreferencesCommand' )
        && ! str_contains( $member_notification_settings, 'useMutation' )
        && $bounded( 'member_notification_command', $read( 'frontend/src/features/directory/components/member-tabs/useNotificationPreferencesCommand.ts' ), 80 )
        // Canonical formatting expands this existing mixed settings facade.
        // Push state/commands now live in shared owners; splitting JSX for this
        // count alone would add indirection without another responsibility seam.
        && $bounded( 'member_privacy', $member_privacy, 500 ),
];

foreach ( $calendar_traits as $trait ) {
    $trait_file = "wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-{$trait}.php";
    $trait_source = $read( $trait_file );
    $checks[ "Calendar composes the {$trait} concern from one bounded trait" ] =
        str_contains( $calendar, "require_once __DIR__ . '/traits/trait-iarf-cal-{$trait}.php';" )
        && preg_match( '/\btrait\s+IARF_Cal_[A-Za-z_]+_Trait\b/', $trait_source ) === 1
        && $bounded( 'trait_source', $trait_source, 750 );
}

$failures = [];
foreach ( $checks as $name => $passed ) {
    if ( ! $passed ) $failures[] = $name;
}

if ( $failures ) {
    fwrite( STDERR, "Service decomposition contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Service decomposition contract passed (' . count( $checks ) . " checks).\n";
