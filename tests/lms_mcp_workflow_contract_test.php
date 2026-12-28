<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $root . '/' );
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
$routes = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
$controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
$upload_controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-media-upload-controller.php' );
$syllabus_controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-syllabus-controller.php' );
$images = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-import-service.php' );
$shared_images = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-image-import-service.php' );
$course_integrations = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php' );
$course_projection = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php' );
$publication = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php' );
$localization = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php' );
$mcp = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php' );
$mcp_lms = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php' );

function assert_lms_mcp_workflow( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS MCP workflow contract failed: {$message}\n" );
        exit( 1 );
    }
}

foreach ( [
    '/courses/(?P<id>\d+)/image-import',
    '/courses/(?P<id>\d+)/syllabus/schema',
    '/courses/(?P<id>\d+)/syllabus/items/(?P<syllabus_id>\d+)',
    '/courses/(?P<id>\d+)/publication',
] as $route ) {
    assert_lms_mcp_workflow( strpos( $routes, $route ) !== false, "missing focused route {$route}" );
}
$publication_schema = IARF_LMS_API_Controller::publication_request_schema();
assert_lms_mcp_workflow(
    strpos( $routes, 'IARF_LMS_API_Controller::publication_request_schema()' ) !== false
    && [ 'required', 'defer' ] === ( $publication_schema['properties']['zoom_policy']['enum'] ?? [] )
    && 'required' === ( $publication_schema['properties']['zoom_policy']['default'] ?? null ),
    'publication route does not expose explicit Zoom deferral through its shared schema'
);
assert_lms_mcp_workflow( strpos( $controller, 'get_syllabus_edit' ) !== false && strpos( $syllabus_controller, 'handle_syllabus_patch' ) !== false, 'controller does not expose canonical edit reads and targeted writes' );

foreach ( [ 'attachment_id', 'gdrive_file_id', 'source_url', 'content_base64' ] as $source ) {
    assert_lms_mcp_workflow( strpos( $images, "'{$source}'" ) !== false, "course-image import omits {$source}" );
}
assert_lms_mcp_workflow( strpos( $images, 'IARF_Image_Import_Service' ) !== false, 'course-image import does not delegate to the shared image importer' );
assert_lms_mcp_workflow( strpos( $shared_images, 'IARF_Safe_HTTP_Client' ) !== false && strpos( $shared_images, 'get_public_resource' ) !== false && strpos( $shared_images, 'getimagesize' ) !== false, 'shared image import does not safely fetch and inspect image bytes' );
assert_lms_mcp_workflow( strpos( $images, "'width'" ) !== false && strpos( $images, "'height'" ) !== false && strpos( $images, "'thumbnail'" ) !== false && strpos( $images, "'metadata'" ) !== false, 'course-image response omits reusable attachment metadata' );
assert_lms_mcp_workflow( strpos( $images, 'compensate_attachment( $attachment_id )' ) !== false, 'failed guarded course assignment does not compensate a newly imported image' );
assert_lms_mcp_workflow( strpos( $images, 'course_image_assignment_rollback_failed' ) !== false, 'failed course-image compensation is not surfaced for reconciliation' );

assert_lms_mcp_workflow( strpos( $publication, 'supersede_stale_candidates' ) !== false && strpos( $publication, 'unschedule_job' ) !== false, 'new draft revisions do not supersede candidates and cancel retries' );
assert_lms_mcp_workflow( strpos( $publication, "'terminal'" ) !== false && strpos( $publication, "'poll_after'" ) !== false && strpos( $publication, "'recommended_action'" ) !== false, 'publication status omits terminal polling guidance' );
assert_lms_mcp_workflow( strpos( $course_integrations, "'generated' !== \$candidate_mode" ) !== false && strpos( $course_integrations, 'deleting or disabling a syllabus item' ) !== false, 'Zoom deferral can silently retain a disabled provider meeting' );
assert_lms_mcp_workflow( strpos( $localization, "do_action( 'iarf_lms_course_revision_advanced'" ) !== false, 'course revision advancement does not trigger candidate supersession' );
assert_lms_mcp_workflow( strpos( $course_projection, "\$scope === 'instructor' && \$is_network_member && ! current_user_can( 'manage_options' )" ) !== false, 'administrator instructor view still requires temporary course-manager assignment' );
assert_lms_mcp_workflow( strpos( $mcp, 'project_field_path' ) !== false && strpos( $mcp, 'merge_projected_fields' ) !== false, 'MCP projection does not descend and merge nested list fields' );
assert_lms_mcp_workflow( strpos( $mcp_lms, "'library_candidates'" ) !== false && strpos( $mcp_lms, "'import_from_library'" ) !== false, 'first-class LMS tools cannot preserve canonical Free Library import ownership' );
$mcp_cover_schema_file = $root . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';
require_once $mcp_cover_schema_file;
$cover_schema_method = new ReflectionMethod( IARF_MCP_LMS_Tools::class, 'cover_body_schema' );
$cover_schema = $cover_schema_method->invoke( null );
assert_lms_mcp_workflow( [ 'contain', 'cover', null ] === ( $cover_schema['properties']['image_fit']['enum'] ?? [] )
    && [ 'string', 'null' ] === ( $cover_schema['properties']['image_fit']['type'] ?? [] )
    && strpos( $cover_schema['properties']['image_fit']['description'] ?? '', 'explicit session_cover target' ) !== false
    && strpos( $cover_schema['properties']['syllabus_id']['description'] ?? '', 'cover_syllabus_id identifies this writable owner' ) !== false,
    'MCP cover schema does not constrain nullable fit to a parent session or identify the owner returned by covers GET' );
assert_lms_mcp_workflow( strpos( $mcp_lms, 'session_cover targets the parent session; all occurrences inherit its artwork, crop, fit, and layout' ) !== false,
    'MCP cover tool description omits parent-session inheritance' );
foreach ( [ 'start_drive_upload', 'complete_drive_upload', 'start_youtube_upload', 'claim_youtube_upload', 'import_subtitle_text', 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft' ] as $media_action ) {
    assert_lms_mcp_workflow( strpos( $mcp_lms, "'{$media_action}'" ) !== false, "first-class LMS media action {$media_action} is missing" );
}
assert_lms_mcp_workflow( substr_count( $mcp_lms, "'import_subtitle_text'" ) >= 2 && substr_count( $mcp_lms, "'subtitle_workspace'" ) >= 2, 'subtitle language actions are not exposed through both the primary translation tool and media compatibility aliases' );
assert_lms_mcp_workflow( strpos( $mcp_lms, 'translation_body_schema' ) !== false && strpos( $mcp_lms, "'source_language'") !== false && strpos( $mcp_lms, "'units'") !== false && strpos( $mcp_lms, "'subtitle_text'") !== false, 'first-class LMS translation schema does not expose text/subtitle write guards' );
assert_lms_mcp_workflow( strpos( $mcp, 'error_response_preserved' ) !== false && strpos( $mcp, 'if ( $fields && $ok )' ) !== false, 'MCP projection can still strip error recovery details' );
assert_lms_mcp_workflow( strpos( $mcp, 'source-subtitle-revision' ) !== false && strpos( $mcp, "'#^/iarf-lms/v1/courses/\\\\d+/source-subtitle-revision/?$#i'") !== false, 'multipart-only source subtitle route is still generically MCP-addressable' );
assert_lms_mcp_workflow( strpos( $mcp, 'does not read a local file' ) !== false && strpos( $mcp, 'data.upload_url' ) !== false && strpos( $mcp, 'local HTTP client or tool' ) !== false, 'LMS MCP guidance omits the explicit client-side provider upload lifecycle' );
assert_lms_mcp_workflow( strpos( $mcp, 'never pass the local path or bytes to MCP' ) !== false && strpos( $mcp, '/media-uploads/file' ) !== false, 'LMS MCP guidance does not state the local/binary and file-route boundary' );
assert_lms_mcp_workflow( strpos( $mcp_lms, 'media_body_schema' ) !== false && strpos( $mcp_lms, 'file_size' ) !== false && strpos( $mcp_lms, 'library_version_id' ) !== false, 'first-class LMS media schema does not expose provider upload metadata fields' );
assert_lms_mcp_workflow( strpos( $mcp, 'client_handoff' ) !== false && strpos( $mcp, 'expected_revision_for_next_action_field' ) !== false, 'LMS MCP provider start does not return a machine-readable client handoff' );
assert_lms_mcp_workflow( strpos( $mcp, 'first local SRT/VTT' ) !== false && strpos( $mcp, 'import_subtitle_text' ) !== false && strpos( $mcp, 'save_subtitle_draft' ) !== false && strpos( $mcp, 'apply_subtitle_draft' ) !== false, 'LMS MCP guidance does not expose bootstrap and guarded JSON-only subtitle workflows' );
assert_lms_mcp_workflow( strpos( $routes, '/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)/apply' ) !== false && strpos( $controller, 'apply_subtitle_workspace' ) !== false && strpos( $controller, 'render_vtt' ) !== false && strpos( $controller, 'upload_course_media_file( $upload )' ) !== false, 'subtitle draft apply is not wired through the canonical source/target media paths' );
assert_lms_mcp_workflow( strpos( $routes, '/subtitle-import/(?P<entity_type>course|syllabus|attachment)' ) !== false && strpos( $controller, 'import_subtitle_text' ) !== false && strpos( $upload_controller, 'subtitle_bootstrap_track_exists' ) !== false && strpos( $upload_controller, 'parse_subtitle_contents' ) !== false, 'initial JSON subtitle import is not bounded to validated new-track bootstrap semantics' );
assert_lms_mcp_workflow( strpos( $mcp, 'iarf://lms/agent-guidance' ) !== false && strpos( $mcp, 'Linked Library records remain Library-owned' ) !== false, 'MCP lifecycle guidance omits the linked/owned Library boundary' );

assert_lms_mcp_workflow( strpos( $mcp, 'never route subtitle files through Drive upload' ) === false && strpos( $mcp, 'If subtitles are part of the task, do not use Drive' ) === false && strpos( $mcp, 'Do not reproduce subtitle files through model output' ) !== false, 'All initialized guidance/resources/prompts must prefer direct Drive file transfer, not contradictory JSON-only instructions' );

echo "LMS MCP workflow contract test passed.\n";
