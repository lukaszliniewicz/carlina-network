<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
class WP_Error {
    private $code; private $data;
    public function __construct( $code, $message = '', $data = [] ) { $this->code = $code; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_file_name( $value ) { return basename( (string) $value ); }
function get_current_user_id() { return 7; }
function current_user_can( $capability ) { return true; }
function rest_do_request( $request ) { ++$GLOBALS['provider_calls']; return null; }
class IARF_LMS_Access_Policy { public static function can_manage_course_id( $course_id, $user_id ) { return 7 === (int) $user_id; } }
class IARF_LMS_Localization_Service {
    public static $tracks = [];
    public static function normalize_language( $value ) { return strtolower( (string) $value ); }
    public function get_media_tracks( $course_id, $working = false ) { return self::$tracks; }
    public function assert_media_upload_context( $course_id, $entity_type, $entity_id, $role, $language, $timeline, $revision, $dub_mode ) {
        return [ 'course_id' => (int) $course_id, 'entity_type' => (string) $entity_type, 'entity_id' => (int) $entity_id, 'role' => (string) $role, 'language_code' => (string) $language, 'timeline_group' => (string) $timeline, 'expected_revision' => (int) $revision ];
    }
}
class Free_Library_Media_Service {
    public static $contents = '';
    public function read_canonical_subtitle_contents( $version ) { return self::$contents; }
}
class Subtitle_Compact_DB {
    public $prefix = 'wp_'; public $last_error = ''; public $candidates = []; public $version = null;
    public function prepare( $sql, ...$args ) { return $sql; }
    public function get_row( $sql, $mode = ARRAY_A ) { return false !== strpos( $sql, 'free_library_item_versions' ) ? $this->version : [ 'id' => 5, 'source_language' => 'en', 'content_revision' => 8 ]; }
    public function get_results( $sql, $mode = ARRAY_A ) { return $this->candidates; }
}
$GLOBALS['wpdb'] = new Subtitle_Compact_DB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-subtitle-workspace-service.php';
$service = new IARF_LMS_Subtitle_Workspace_Service();
function check_subtitle_contract( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }

$GLOBALS['wpdb']->candidates = [ [ 'track_id' => 31, 'timeline_group' => 'camera-a' ], [ 'track_id' => 32, 'timeline_group' => 'camera-b' ] ];
$ambiguous = $service->resolve_timeline( 5, 'syllabus', 9, 'en', null, '', 7 );
check_subtitle_contract( is_wp_error( $ambiguous ) && 'subtitle_timeline_required' === $ambiguous->get_error_code() && count( $ambiguous->get_error_data()['available_timelines'] ) === 2, 'ambiguous timeline did not return scoped choices' );
$GLOBALS['wpdb']->candidates = [ [ 'track_id' => 31, 'timeline_group' => 'camera-a' ] ];
check_subtitle_contract( 'camera-a' === $service->resolve_timeline( 5, 'syllabus', 9, 'en', null, '', 7 ), 'sole timeline was not inferred' );
$GLOBALS['wpdb']->candidates = [];
$missing = $service->resolve_timeline( 5, 'syllabus', 9, 'en', null, '', 7 );
check_subtitle_contract( is_wp_error( $missing ) && 'canonical_source_subtitle_required' === $missing->get_error_code() && [] === $missing->get_error_data()['available_timelines'], 'zero timelines reported a spurious choice' );

$workspace = [ 'source_cues' => [ [ 'text' => 'a' ], [ 'text' => 'b' ], [ 'text' => 'c' ] ], 'target_cues' => null, 'draft_cues' => [ [ 'text' => 'x' ], [ 'text' => 'y' ] ], 'source_cue_count' => 3, 'target_cue_count' => 0, 'draft_cue_count' => 2, 'source_track_id' => 31, 'source_hash' => str_repeat( 'a', 64 ) ];
check_subtitle_contract( $service->project_workspace( $workspace ) === $workspace, 'REST full projection changed' );
$summary = $service->project_workspace( $workspace, 'summary' );
check_subtitle_contract( ! isset( $summary['source_cues'] ) && $summary['source_track_id'] === 31 && $summary['source_cue_count'] === 3, 'summary leaked cue arrays or lost identity/count' );
$page = $service->project_workspace( $workspace, 'cues', 1, 1 );
check_subtitle_contract( count( $page['source_cues'] ) === 1 && $page['source_cues'][0]['text'] === 'b' && $page['source_cues_page']['has_more'] && $page['draft_cues_page']['total'] === 2, 'cue page or metadata incorrect' );

Free_Library_Media_Service::$contents = "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nFirst\n\n00:00:01.000 --> 00:00:02.000\nSecond\n";
$hash = hash( 'sha256', Free_Library_Media_Service::$contents );
$snapshot = $service->snapshot_version( [ 'source_hash' => $hash, 'source_value' => 'canonical.vtt' ], $hash );
check_subtitle_contract( ! is_wp_error( $snapshot ) && $snapshot['cue_count'] === 2 && (float) $snapshot['first_start'] === 0.0 && (float) $snapshot['last_end'] === 2.0 && count( $snapshot['boundaries'] ) === 2, 'canonical version snapshot lost timing evidence' );
$conflict = $service->snapshot_version( [ 'source_hash' => $hash, 'source_value' => 'canonical.vtt' ], str_repeat( 'b', 64 ) );
check_subtitle_contract( is_wp_error( $conflict ) && 'subtitle_source_hash_conflict' === $conflict->get_error_code(), 'canonical version hash guard did not fail closed' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
class Subtitle_Compact_Request {
    private $params; private $route;
    public function __construct( $params, $route = '' ) { $this->params = $params; $this->route = $route; }
    public function get_param( $key ) { return $this->params[$key] ?? null; }
    public function get_route() { return $this->route; }
}
$GLOBALS['wpdb']->version = [ 'id' => 41, 'version_role' => 'subtitle', 'readiness_status' => 'ready', 'language_code' => 'en', 'timeline_group' => 'camera-a', 'source_hash' => $hash, 'source_value' => 'canonical.vtt' ];
IARF_LMS_Localization_Service::$tracks = [ [ 'id' => 31, 'entity_type' => 'syllabus', 'entity_id' => 9, 'role' => 'subtitle', 'language_code' => 'en', 'timeline_group' => 'camera-a', 'sources' => [
    [ 'id' => 51, 'library_version_id' => 41, 'source_hash' => $hash, 'readiness_status' => 'ready', 'is_default' => true ],
    [ 'id' => 52, 'library_version_id' => 45, 'readiness_status' => 'processing', 'is_default' => false ],
] ] ];
$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
$localization = new IARF_LMS_Localization_Service();
foreach ( [ 'localization_service' => $localization, 'subtitle_workspace_service' => $service ] as $property => $value ) {
    $p = ( new ReflectionClass( $controller ) )->getProperty( $property ); $p->setValue( $controller, $value );
}
$upload_owner = new IARF_LMS_Course_Media_Upload_Controller(
    $localization,
    $service,
    static function( $course_id ) { return true; },
    static function( $feature, $course_id = 0 ) { return true; },
    static function( $label ) { return new WP_Error( 'lms_feature_disabled', $label ); }
);
$preflight = ( new ReflectionClass( IARF_LMS_Course_Media_Upload_Controller::class ) )->getMethod( 'drive_subtitle_preflight' );
$context = [ 'course_id' => 5, 'entity_type' => 'syllabus', 'entity_id' => 9, 'role' => 'subtitle', 'language_code' => 'en', 'timeline_group' => 'camera-a', 'track_id' => 31 ];
$start = new Subtitle_Compact_Request( [ 'file_name' => 'captions.vtt', 'file_type' => 'text/vtt', 'file_size' => 100 ] );
$result = $preflight->invokeArgs( $upload_owner, [ $start, &$context ] );
check_subtitle_contract( is_wp_error( $result ) && 'subtitle_bootstrap_track_exists' === $result->get_error_code(), 'unguarded existing-ready subtitle was accepted' );
$context['subtitle_replacement'] = true; $context['expected_subtitle_hash'] = str_repeat( 'b', 64 );
$result = $preflight->invokeArgs( $upload_owner, [ $start, &$context ] );
check_subtitle_contract( is_wp_error( $result ) && 'subtitle_source_hash_conflict' === $result->get_error_code(), 'stale replacement hash was accepted' );
$context['expected_subtitle_hash'] = $hash;
$result = $preflight->invokeArgs( $upload_owner, [ $start, &$context ] );
check_subtitle_contract( '' === $result && $context['previous_subtitle']['library_version_id'] === 41 && $context['previous_subtitle']['cue_count'] === 2, 'guarded start did not capture verified predecessor' );
$wrong_completion = new Subtitle_Compact_Request( [ 'library_version_id' => 99 ] );
$result = $preflight->invokeArgs( $upload_owner, [ $wrong_completion, &$context ] );
check_subtitle_contract( is_wp_error( $result ) && 'subtitle_staged_version_mismatch' === $result->get_error_code(), 'foreign staged version was accepted' );
$completion = new Subtitle_Compact_Request( [ 'library_version_id' => 45 ] );
$result = $preflight->invokeArgs( $upload_owner, [ $completion, &$context ] );
check_subtitle_contract( '' === $result, 'exact staged version did not pass guarded completion preflight' );
$GLOBALS['provider_calls'] = 0;
$unsupported = $controller->start_course_media_drive_upload( new Subtitle_Compact_Request( [ 'id' => 5, 'entity_type' => 'syllabus', 'entity_id' => 9, 'role' => 'subtitle', 'language' => 'en', 'timeline_group' => 'camera-a', 'expected_revision' => 8, 'track_id' => 31, 'subtitle_edit_mode' => 'replace_file', 'expected_subtitle_hash' => $hash, 'file_name' => 'captions.vtt', 'file_type' => 'text/vtt', 'file_size' => 100 ], '/iarf-lms/v1/courses/5/media-uploads/file' ) );
check_subtitle_contract( is_wp_error( $unsupported ) && 'subtitle_replacement_route_unsupported' === $unsupported->get_error_code() && 0 === $GLOBALS['provider_calls'], 'unsupported replace_file route dispatched to a provider' );
echo "Subtitle compact/timeline contract test passed.\n";
