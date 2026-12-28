<?php
/** Exercise the actual upload commit path without provider or database writes. */
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
function sanitize_key( $value ) { return strtolower( (string) $value ); }
function sanitize_text_field( $value ) { return (string) $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class WP_Error {
    private $code;
    public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
function get_current_user_id() { return 42; }
function current_user_can( $capability ) { return false; }
class IARF_LMS_Access_Policy {
    public static function can_manage( $course, $user ) { return false; }
}
class IARF_LMS_Localization_Service {
    public static function normalize_language( $value ) { return strtolower( (string) $value ); }
}

class Subtitle_Apply_Localization_Fixture {
    public $role = 'subtitle';
    public $saved;
    public function get_media_tracks( $course_id, $include_sources ) {
        return [[
            'id' => 8, 'entity_type' => 'course', 'entity_id' => 1,
            'role' => $this->role, 'language_code' => 'pl', 'timeline_group' => 'original',
            'is_default' => true,
            'sources' => [[ 'library_version_id' => 10, 'readiness_status' => 'ready', 'is_default' => 1 ]],
        ]];
    }
    public function save_media_track( $course_id, $track_id, $params ) {
        $this->saved = $params;
        return [ 'media_track' => [ 'id' => $track_id ] + $params, 'content_revision' => 8 ];
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
$reflection = new ReflectionClass( IARF_LMS_API_Controller::class );
$controller = $reflection->newInstanceWithoutConstructor();
$localization = new Subtitle_Apply_Localization_Fixture();
$reflection->getProperty( 'localization_service' )->setValue( $controller, $localization );
$make_upload_owner = static function( $localization, $subtitle_workspace = null ) {
    return new IARF_LMS_Course_Media_Upload_Controller(
        $localization,
        $subtitle_workspace,
        static function( $course_id ) { return true; },
        static function( $feature, $course_id = 0 ) { return true; },
        static function( $label ) { return new WP_Error(); }
    );
};
$owner_reflection = new ReflectionClass( IARF_LMS_Course_Media_Upload_Controller::class );
$commit = $owner_reflection->getMethod( 'commit_library_upload' );
$upload_owner = $make_upload_owner( $localization );
foreach ( [
    [ 'subtitle', 'local_file', 'ready', true ],
    [ 'subtitle', 'local_file', 'processing', false ],
    [ 'main', 'youtube', 'ready', true ],
    [ 'main', 'local_file', 'ready', false ],
] as [ $role, $provider, $readiness, $prefer_new ] ) {
    $localization->role = $role;
    $context = [ 'course_id' => 1, 'entity_type' => 'course', 'entity_id' => 1,
        'role' => $role, 'language_code' => 'pl', 'timeline_group' => 'original', 'expected_revision' => 7 ];
    $result = $commit->invoke( $upload_owner, $context, [ 'library_version_id' => 11, 'library_version' => [
        'version_role' => $role, 'language_code' => 'pl', 'timeline_group' => 'original',
        'source_type' => $provider, 'readiness_status' => $readiness,
    ] ] );
    $sources = $localization->saved['sources'];
    if ( ! $result['success'] || count( $sources ) !== 2
        || (bool) $sources[0]['is_default'] !== ! $prefer_new
        || (bool) $sources[1]['is_default'] !== $prefer_new
        || $localization->saved['expected_revision'] !== 7 ) {
        fwrite( STDERR, "Incorrect default source after {$role}/{$provider}/{$readiness} upload.\n" );
        exit( 1 );
    }
}
echo "Subtitle apply source selection test passed.\n";

class Subtitle_Replacement_Localization_Fixture {
    public $saved; public $sources; public $fail_next = false; public $save_calls = 0;
    public function __construct( $hash ) { $this->sources = [ [ 'id' => 51, 'library_version_id' => 10, 'source_hash' => $hash, 'readiness_status' => 'ready', 'is_default' => true ] ]; }
    public function get_media_tracks( $course_id, $include_sources ) {
        return [ [ 'id' => 8, 'entity_type' => 'course', 'entity_id' => 1, 'role' => 'subtitle', 'language_code' => 'pl', 'timeline_group' => 'original', 'is_default' => true, 'sources' => $this->sources ] ];
    }
    public function save_media_track( $course_id, $track_id, $params ) {
        ++$this->save_calls;
        if ( $this->fail_next ) { $this->fail_next = false; return new WP_Error(); }
        $this->saved = $params;
        $this->sources = [];
        foreach ( $params['sources'] as $index => $source ) $this->sources[] = [ 'id' => 60 + $index ] + $source;
        return [ 'media_track' => [ 'id' => $track_id, 'sources' => $this->sources ], 'content_revision' => $params['expected_revision'] + 1 ];
    }
}
class Subtitle_Replacement_Workspace_Fixture {
    public $incoming; public $calls = []; public $failure = null;
    public function snapshot_version( $version, $expected_hash = '' ) {
        $this->calls[] = [ 'version' => $version, 'expected_hash' => $expected_hash ];
        if ( empty( $version['source_value'] ) || empty( $version['source_metadata'] ) ) {
            return new WP_Error( 'fixture_canonical_storage_fields_missing' );
        }
        if ( $expected_hash !== $version['source_hash'] ) return new WP_Error( 'subtitle_source_hash_conflict' );
        return $this->failure ?? $this->incoming;
    }
}
class Subtitle_Replacement_DB_Fixture {
    public $prefix = 'wp_'; public $version; public $queries = [];
    public function prepare( $sql, $version_id ) {
        if ( 'SELECT * FROM wp_free_library_item_versions WHERE id=%d' !== $sql || 11 !== $version_id ) {
            throw new RuntimeException( 'Unexpected canonical subtitle version lookup.' );
        }
        return str_replace( '%d', '11', $sql );
    }
    public function get_row( $sql, $mode ) {
        if ( 'SELECT * FROM wp_free_library_item_versions WHERE id=11' !== $sql || ARRAY_A !== $mode ) {
            throw new RuntimeException( 'Canonical subtitle lookup must request the complete associative row.' );
        }
        $this->queries[] = $sql;
        return $this->version;
    }
}
$old_hash = str_repeat( 'a', 64 );
$new_hash = str_repeat( 'b', 64 );
$canonical_row = [
    'id' => 11, 'item_id' => 3, 'version_role' => 'subtitle', 'language_code' => 'pl', 'timeline_group' => 'original',
    'source_type' => 'local_file', 'readiness_status' => 'ready', 'source_hash' => $new_hash,
    'source_value' => 'lms/subtitles/11/canonical.vtt',
    'source_metadata' => json_encode( [ 'subtitle_archive' => [
        'schema_version' => 1, 'original_drive_id' => 'fixture-original-drive', 'canonical_drive_id' => 'fixture-canonical-drive',
        'original_sha256' => $new_hash, 'canonical_sha256' => $new_hash, 'original_bytes' => 128, 'canonical_bytes' => 114, 'cue_count' => 2,
    ] ] ),
    'provider_managed' => 1, 'playback_compatible' => 1,
];
$database = new Subtitle_Replacement_DB_Fixture();
$database->version = $canonical_row;
$GLOBALS['wpdb'] = $database;
$replacement_localization = new Subtitle_Replacement_Localization_Fixture( $old_hash );
$workspace = new Subtitle_Replacement_Workspace_Fixture();
$workspace->incoming = [ 'source_hash' => $new_hash, 'cue_count' => 2, 'timing_hash' => str_repeat( 'd', 64 ), 'boundaries' => [ [ 0, 900 ], [ 900, 2000 ] ], 'first_start' => 0, 'last_end' => 2 ];
$reflection->getProperty( 'localization_service' )->setValue( $controller, $replacement_localization );
$reflection->getProperty( 'subtitle_workspace_service' )->setValue( $controller, $workspace );
$replacement_owner = $make_upload_owner( $replacement_localization, $workspace );
$replacement_context = [ 'course_id' => 1, 'entity_type' => 'course', 'entity_id' => 1, 'role' => 'subtitle', 'language_code' => 'pl', 'timeline_group' => 'original', 'track_id' => 8, 'expected_revision' => 7, 'subtitle_replacement' => true, 'expected_subtitle_hash' => $old_hash,
    'previous_subtitle' => [ 'source_id' => 51, 'library_version_id' => 10, 'source_hash' => $old_hash, 'cue_count' => 2, 'timing_hash' => str_repeat( 'c', 64 ), 'boundaries' => [ [ 0, 1000 ], [ 1000, 2000 ] ], 'first_start' => 0, 'last_end' => 2 ] ];
$staged = $commit->invoke( $replacement_owner, $replacement_context, [ 'library_version_id' => 11, 'library_version' => [ 'version_role' => 'subtitle', 'language_code' => 'pl', 'timeline_group' => 'original', 'source_type' => 'local_file', 'readiness_status' => 'processing' ] ] );
if ( ! empty( $staged['replacement_applied'] ) || $replacement_localization->sources[0]['library_version_id'] !== 10 || empty( $replacement_localization->sources[0]['is_default'] ) || ! empty( $replacement_localization->sources[1]['is_default'] ) || null !== $staged['subtitle_replacement_receipt'] ) {
    fwrite( STDERR, "Staged subtitle replacement changed the selected ready source.\n" ); exit( 1 );
}
$replacement_context['expected_revision'] = $staged['content_revision'];
$replacement_localization->fail_next = true;
$replay_library = [ 'library_version_id' => 11, 'gdrive_id' => 'same-original-drive-id', 'idempotent_replay' => true, 'library_version' => [ 'id' => 11, 'version_role' => 'subtitle', 'language_code' => 'pl', 'timeline_group' => 'original', 'source_type' => 'local_file', 'provider_ref' => 'lms/subtitles/11/canonical.vtt', 'readiness_status' => 'ready', 'source_hash' => $new_hash ] ];
$save_calls = $replacement_localization->save_calls;
$failed_network_save = $commit->invoke( $replacement_owner, $replacement_context, $replay_library );
if ( ! is_wp_error( $failed_network_save ) || $replacement_localization->sources[0]['library_version_id'] !== 10 || ! empty( $replacement_localization->sources[1]['is_default'] ) ) {
    fwrite( STDERR, "Failed Network save changed the selected source before retry.\n" ); exit( 1 );
}
if ( $replacement_localization->save_calls !== $save_calls + 1 || count( $database->queries ) !== 1
    || $workspace->calls !== [ [ 'version' => $canonical_row, 'expected_hash' => $new_hash ] ] ) {
    fwrite( STDERR, "Ready replacement did not read the full canonical database row with the projected hash before Network save.\n" ); exit( 1 );
}

// Each canonical identity/hash refusal must leave the staged source and selected predecessor untouched.
$staged_sources = $replacement_localization->sources;
$staged_saved = $replacement_localization->saved;
foreach ( [
    [ 'missing row', null, $new_hash, 'subtitle_canonical_version_mismatch', null ],
    [ 'wrong role', array_replace( $canonical_row, [ 'version_role' => 'main' ] ), $new_hash, 'subtitle_canonical_version_mismatch', null ],
    [ 'wrong language', array_replace( $canonical_row, [ 'language_code' => 'en' ] ), $new_hash, 'subtitle_canonical_version_mismatch', null ],
    [ 'wrong timeline', array_replace( $canonical_row, [ 'timeline_group' => 'other' ] ), $new_hash, 'subtitle_canonical_version_mismatch', null ],
    [ 'nonready row', array_replace( $canonical_row, [ 'readiness_status' => 'processing' ] ), $new_hash, 'subtitle_canonical_version_mismatch', null ],
    [ 'malformed projected hash', $canonical_row, 'invalid-hash', 'subtitle_source_hash_conflict', null ],
    [ 'changed canonical hash', array_replace( $canonical_row, [ 'source_hash' => str_repeat( 'e', 64 ) ] ), $new_hash, 'subtitle_source_hash_conflict', null ],
    [ 'workspace error', $canonical_row, $new_hash, 'canonical_read_failed', new WP_Error( 'canonical_read_failed' ) ],
] as [ $case, $row, $projected_hash, $expected_code, $workspace_error ] ) {
    $database->version = $row;
    $workspace->failure = $workspace_error;
    $library = $replay_library;
    $library['library_version']['source_hash'] = $projected_hash;
    $save_calls = $replacement_localization->save_calls;
    $workspace_calls = count( $workspace->calls );
    $refused = $commit->invoke( $replacement_owner, $replacement_context, $library );
    $should_snapshot = in_array( $case, [ 'changed canonical hash', 'workspace error' ], true );
    if ( ! is_wp_error( $refused ) || $expected_code !== $refused->get_error_code()
        || ( $workspace_error && $workspace_error !== $refused )
        || $replacement_localization->save_calls !== $save_calls || $replacement_localization->sources !== $staged_sources
        || $replacement_localization->saved !== $staged_saved
        || count( $workspace->calls ) !== $workspace_calls + ( $should_snapshot ? 1 : 0 ) ) {
        fwrite( STDERR, "Canonical replacement refusal failed for {$case}.\n" ); exit( 1 );
    }
}
$database->version = $canonical_row;
$workspace->failure = null;
$completed = $commit->invoke( $replacement_owner, $replacement_context, $replay_library );
$receipt = $completed['subtitle_replacement_receipt'] ?? null;
if ( empty( $completed['replacement_applied'] ) || count( $replacement_localization->sources ) !== 2 || $replacement_localization->sources[0]['library_version_id'] !== 10 || ! empty( $replacement_localization->sources[0]['is_default'] ) || $replacement_localization->sources[1]['library_version_id'] !== 11 || empty( $replacement_localization->sources[1]['is_default'] )
    || ! $receipt || empty( $completed['idempotent_replay'] ) || $completed['gdrive_id'] !== 'same-original-drive-id' || $receipt['previous_source_id'] !== 51 || $receipt['previous_library_version_id'] !== 10 || $receipt['current_library_version_id'] !== 11 || $receipt['changed_indexed_boundaries'] !== 2 || empty( $receipt['segmentation_changed'] ) || empty( $receipt['timing_changed'] ) || $receipt['cue_count_delta'] !== 0 || $replacement_localization->saved['expected_selected_subtitle_hash'] !== $old_hash ) {
    fwrite( STDERR, "Completed subtitle replacement lost history, source selection, or segmentation receipt.\n" ); exit( 1 );
}
if ( $completed['library_version'] !== $replay_library['library_version'] || $receipt['current_source_hash'] !== $new_hash
    || $receipt['current_source_id'] !== 61 || $receipt['content_revision'] !== $replacement_context['expected_revision'] + 1 ) {
    fwrite( STDERR, "Completed subtitle replacement changed the public DTO or lost the canonical source receipt.\n" ); exit( 1 );
}
echo "Subtitle replacement staging and receipt test passed.\n";

// A source-subtitle grant must not expand the existing text-edit permission.
$GLOBALS['wpdb'] = new class {
    public $prefix = 'wp_';
    public function prepare( $sql, $args ) { return $sql; }
    public function get_var( $sql ) { return 0; }
};
$reflection->getProperty( 'course_service' )->setValue( $controller, new class {
    public function get_course_record( $id ) { return (object) [ 'source_language' => 'en' ]; }
} );
$reflection->getProperty( 'source_subtitle_revision_service' )->setValue( $controller, new class {
    public function authorization_for_actor( $course_id, $target, $user_id ) {
        return $target === 'pl' ? [ 'grant_id' => 1 ] : new WP_Error();
    }
} );
$request = new class extends ArrayObject {
    public function get_param( $key ) { return $this[$key] ?? null; }
};
$request['id'] = 1;
$request['language'] = 'en';
$request['target_language'] = 'pl';
if ( $controller->check_subtitle_workspace_permission( $request ) !== true
    || ! is_wp_error( $controller->check_translation_permission( $request ) ) ) {
    fwrite( STDERR, "Source subtitle grant escaped its subtitle workspace permission.\n" );
    exit( 1 );
}
$request['target_language'] = 'de';
if ( ! is_wp_error( $controller->check_subtitle_workspace_permission( $request ) ) ) {
    fwrite( STDERR, "Source subtitle grant crossed target-language scope.\n" );
    exit( 1 );
}
echo "Subtitle endpoint permission isolation test passed.\n";

// TR-63a3: applying a bound track's draft is refused before anything is staged.
if ( ! function_exists( 'get_option' ) ) {
    function get_option( $name, $default = false ) { return $GLOBALS['apply_option_' . $name] ?? $default; }
}
$GLOBALS['apply_option_iarf_lms_localization_migration_pending'] = '0';
$GLOBALS['apply_option_iarf_lms_db_version'] = '9.9.9';
$GLOBALS['apply_option_iarf_lms_localization_editor_enabled'] = '1';
$bound_apply_workspace = new class {
    public function resolve_timeline( ...$args ) { return 'original'; }
    public function get_workspace( ...$args ) { return [ 'pandrator_bound' => [ 'ref' => 'subtitle.77' ], 'can_apply' => true, 'draft_cues' => [ [ 'text' => 'Tekst.' ] ] ]; }
};
$reflection->getProperty( 'subtitle_workspace_service' )->setValue( $controller, $bound_apply_workspace );
$bound_request = new class extends ArrayObject {
    public function get_param( $key ) { return $this[$key] ?? null; }
    public function get_json_params() { return []; }
};
$bound_request['id'] = 1;
$bound_request['entity_type'] = 'course';
$bound_request['entity_id'] = 1;
$bound_request['language'] = 'pl';
$bound_apply = $controller->apply_subtitle_workspace( $bound_request );
if ( ! is_wp_error( $bound_apply ) || 'pandrator_bound_track' !== $bound_apply->get_error_code() ) {
    fwrite( STDERR, "A bound track apply was not refused as pandrator_bound_track.\n" ); exit( 1 );
}
echo "Bound subtitle apply refusal test passed.\n";
