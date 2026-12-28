<?php
/** Exercise typed media source replacement without provider or database writes. */
define( 'ABSPATH', __DIR__ . '/' );

function sanitize_key( $value ) { return strtolower( (string) $value ); }
function sanitize_text_field( $value ) { return (string) $value; }
function rest_sanitize_boolean( $value ) { return in_array( $value, [ true, 1, '1', 'true', 'yes', 'on' ], true ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_current_user_id() { return 7; }
function current_user_can( $capability ) { return 'manage_options' === $capability; }
function rest_do_request( $request ) {
    $GLOBALS['lms_media_provider_dispatches'] = (int) ( $GLOBALS['lms_media_provider_dispatches'] ?? 0 ) + 1;
    return new WP_Error( 'unexpected_provider_dispatch', 'Provider dispatch should not occur in this test.' );
}

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct( $code = '', $message = '', $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
}

class LMS_Media_Replacement_Request {
    private $params;
    public function __construct( array $params ) { $this->params = $params; }
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
}

class LMS_Media_Replacement_Localization_Fixture {
    public $tracks = [];
    public $saved = [];
    public $save_error;

    public function assert_media_upload_context( $course_id, $entity_type, $entity_id, $role, $language, $timeline_group, $expected_revision, $dub_mode = '' ) {
        return [
            'course_id' => (int) $course_id,
            'entity_type' => (string) $entity_type,
            'entity_id' => (int) $entity_id,
            'role' => (string) $role,
            'dub_mode' => (string) $dub_mode,
            'language_code' => (string) $language,
            'timeline_group' => (string) $timeline_group,
            'expected_revision' => (int) $expected_revision,
        ];
    }

    public function get_media_tracks( $course_id, $include_sources ) { return $this->tracks; }

    public function save_media_track( $course_id, $track_id, $params ) {
        $this->saved = $params;
        if ( $this->save_error ) return $this->save_error;
        return [ 'media_track' => [ 'id' => $track_id ] + $params, 'content_revision' => 9 ];
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

function assert_media_replacement( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS media source replacement test failed: {$message}\n" );
        exit( 1 );
    }
}

$reflection = new ReflectionClass( IARF_LMS_API_Controller::class );
$controller = $reflection->newInstanceWithoutConstructor();
$localization = new LMS_Media_Replacement_Localization_Fixture();
$localization->tracks = [[
    'id' => 8,
    'entity_type' => 'course',
    'entity_id' => 3,
    'role' => 'main',
    'language_code' => 'en',
    'timeline_group' => 'intro',
    'label' => 'English master',
    'is_default' => true,
    'sort_order' => 0,
    'announce_on_publish' => true,
    'sources' => [
        [ 'library_version_id' => 10, 'readiness_status' => 'ready', 'is_default' => 1 ],
        [ 'library_version_id' => 11, 'readiness_status' => 'ready', 'is_default' => 0 ],
    ],
]];
$reflection->getProperty( 'localization_service' )->setValue( $controller, $localization );
$upload_owner = new IARF_LMS_Course_Media_Upload_Controller(
    $localization,
    null,
    static function( $course_id ) { return true; },
    static function( $feature, $course_id = 0 ) { return true; },
    static function( $label ) { return new WP_Error( 'lms_feature_disabled', $label ); }
);
$owner_reflection = new ReflectionClass( IARF_LMS_Course_Media_Upload_Controller::class );
$context = [
    'course_id' => 3,
    'entity_type' => 'course',
    'entity_id' => 3,
    'role' => 'main',
    'language_code' => 'en',
    'timeline_group' => 'intro',
    'expected_revision' => 8,
    'track_id' => 8,
    'replace_sources' => true,
    'same_timing' => true,
];
$commit = $owner_reflection->getMethod( 'commit_library_upload' );
$ready_library = [
    'library_version_id' => 99,
    'library_version' => [
        'version_role' => 'main',
        'language_code' => 'en',
        'timeline_group' => 'intro',
        'source_type' => 'local_file',
        'readiness_status' => 'ready',
    ],
];
$ready_result = $commit->invoke( $upload_owner, $context, $ready_library );
assert_media_replacement( $ready_result['replacement_applied'] === true, 'ready replacement was not reported as applied' );
assert_media_replacement( $ready_result['published_recording_unchanged'] === true, 'replacement did not report the published recording invariant' );
assert_media_replacement( count( $localization->saved['sources'] ) === 1, 'ready replacement retained an old LMS fallback' );
assert_media_replacement( $localization->saved['sources'][0]['library_version_id'] === 99 && $localization->saved['sources'][0]['is_default'] === 1, 'ready replacement did not make the incoming source the sole default' );
assert_media_replacement( $ready_library['library_version']['readiness_status'] === 'ready', 'replacement mutated the canonical Library response' );

$pending_library = $ready_library;
$pending_library['library_version']['readiness_status'] = 'processing';
$pending_result = $commit->invoke( $upload_owner, $context, $pending_library );
$pending_ids = array_column( $localization->saved['sources'], 'library_version_id' );
assert_media_replacement( $pending_result['replacement_applied'] === false, 'pending replacement was reported as applied' );
assert_media_replacement( $pending_result['published_recording_unchanged'] === true, 'pending replacement omitted the published recording invariant' );
assert_media_replacement( in_array( 10, $pending_ids, true ) && in_array( 99, $pending_ids, true ), 'pending replacement dropped the existing ready source' );

// An upload that never arrived gives way to the next start from the same provider, and to nothing else.
$kept_sources = $localization->tracks[0]['sources'];
$localization->tracks[0]['sources'] = [
    [ 'library_version_id' => 10, 'provider' => 'library', 'readiness_status' => 'ready', 'is_default' => 0 ],
    [ 'library_version_id' => 21, 'provider' => 'google_drive', 'readiness_status' => 'processing', 'is_default' => 1 ],
    [ 'library_version_id' => 22, 'provider' => 'youtube', 'readiness_status' => 'processing', 'is_default' => 0 ],
    [ 'library_version_id' => 23, 'provider' => 'google_drive', 'readiness_status' => 'ready', 'is_default' => 0 ],
];
$restart_context = $context;
unset( $restart_context['replace_sources'], $restart_context['same_timing'] );
$restart_library = $pending_library;
$restart_library['library_version']['source_type'] = 'google_drive';
$commit->invoke( $upload_owner, $restart_context, $restart_library );
assert_media_replacement( [ 10, 22, 23, 99 ] === array_column( $localization->saved['sources'], 'library_version_id' ), 'a second start did not replace exactly the unfinished source of its provider' );
assert_media_replacement( 1 === $localization->saved['sources'][3]['is_default'] && 'processing' === $localization->saved['sources'][3]['readiness_status'], 'the second start did not take over the place of the first' );
$restart_library['library_version']['readiness_status'] = 'ready';
$commit->invoke( $upload_owner, $restart_context, $restart_library );
assert_media_replacement( in_array( 21, array_column( $localization->saved['sources'], 'library_version_id' ), true ), 'a finished upload removed another one that is still running' );
$restart_library['library_version'] = [ 'readiness_status' => 'processing', 'version_role' => 'subtitle' ] + $restart_library['library_version'];
$localization->tracks[0]['role'] = 'subtitle';
$commit->invoke( $upload_owner, [ 'role' => 'subtitle' ] + $restart_context, $restart_library );
assert_media_replacement( in_array( 21, array_column( $localization->saved['sources'], 'library_version_id' ), true ), 'captions on their way were dropped, although their completion needs the track to name them' );
$localization->tracks[0]['role'] = 'main';
$localization->tracks[0]['sources'] = $kept_sources;

$append_context = $context;
unset( $append_context['replace_sources'], $append_context['same_timing'] );
$append_library = $ready_library;
$append_library['library_version']['source_type'] = 'local_file';
$append_result = $commit->invoke( $upload_owner, $append_context, $append_library );
assert_media_replacement( $append_result['replacement_applied'] === false && ! isset( $append_result['published_recording_unchanged'] ), 'normal append changed the replacement response contract' );
assert_media_replacement( count( $localization->saved['sources'] ) === 3, 'normal append did not retain existing sources' );
assert_media_replacement( $localization->saved['sources'][0]['is_default'] === 1 && $localization->saved['sources'][2]['is_default'] === 0, 'normal append changed default-source behavior' );

$GLOBALS['lms_media_provider_dispatches'] = 0;
$validation_base = [
    'id' => 3,
    'entity_type' => 'course',
    'entity_id' => 3,
    'role' => 'main',
    'language' => 'en',
    'timeline_group' => 'intro',
    'expected_revision' => 8,
    'replace_sources' => true,
    'same_timing' => true,
];
foreach ( [
    [ 'label' => 'missing track', 'changes' => [], 'code' => 'media_replace_sources_track_required' ],
    [ 'label' => 'missing timing attestation', 'changes' => [ 'track_id' => 8 ], 'code' => 'media_replace_sources_timing_required' ],
    [ 'label' => 'false timing attestation', 'changes' => [ 'track_id' => 8, 'same_timing' => false ], 'code' => 'media_replace_sources_timing_required' ],
    [ 'label' => 'unsupported subtitle role', 'changes' => [ 'track_id' => 8, 'role' => 'subtitle' ], 'code' => 'media_replace_sources_role_unsupported' ],
    [ 'label' => 'mismatched track identity', 'changes' => [ 'track_id' => 8, 'entity_type' => 'syllabus', 'entity_id' => 12 ], 'code' => 'media_track_identity_mismatch' ],
    [ 'label' => 'missing track identity', 'changes' => [ 'track_id' => 404 ], 'code' => 'media_track_not_found' ],
] as $case ) {
    $params = $validation_base;
    foreach ( $case['changes'] as $key => $value ) $params[ $key ] = $value;
    if ( 'missing track' === $case['label'] ) unset( $params['track_id'] );
    if ( in_array( $case['label'], [ 'missing timing attestation' ], true ) ) unset( $params['same_timing'] );
    $result = $controller->start_course_media_drive_upload( new LMS_Media_Replacement_Request( $params ) );
    assert_media_replacement( is_wp_error( $result ) && $result->get_error_code() === $case['code'], $case['label'] . ' was accepted or returned the wrong error' );
}
assert_media_replacement( 0 === $GLOBALS['lms_media_provider_dispatches'], 'replacement validation happened after provider dispatch' );

$localization->save_error = new WP_Error( 'revision_conflict', 'The course revision is stale.', [ 'status' => 409 ] );
$conflict_result = $commit->invoke( $upload_owner, $context, $ready_library );
assert_media_replacement( is_wp_error( $conflict_result ) && $conflict_result->get_error_code() === 'revision_conflict', 'revision conflict was not propagated' );
assert_media_replacement( count( $localization->saved['sources'] ) === 1 && $localization->saved['sources'][0]['library_version_id'] === 99, 'revision conflict did not preserve the replacement payload sent to the fenced save' );

echo "LMS media source replacement test passed.\n";
