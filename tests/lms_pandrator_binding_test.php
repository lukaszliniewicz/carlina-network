<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'WP_DEBUG', true );

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return is_string( $value ) ? trim( preg_replace( '/<[^>]*>/', '', $value ) ) : $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_current_user_id() { return 0; }
function wp_get_environment_type() { return 'production'; }
function get_users( $args = [] ) { unset( $args ); return [ 1, 2 ]; }
function user_can( $user_id, $capability ) { return 'manage_options' === $capability && in_array( (int) $user_id, $GLOBALS['test_admins'] ?? [], true ); }
function get_option( $name, $default = false ) { return $GLOBALS['test_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['test_options'][ $name ] = $value; return true; }

$GLOBALS['test_filters'] = [];
$GLOBALS['test_http_requests'] = [];
function add_filter( $tag, $callback ) { $GLOBALS['test_filters'][ $tag ][] = $callback; return true; }
function apply_filters( $tag, $value, ...$args ) {
    foreach ( $GLOBALS['test_filters'][ $tag ] ?? [] as $callback ) $value = $callback( $value, ...$args );
    return $value;
}
function wp_remote_request( $url, $args = [] ) {
    $GLOBALS['test_http_requests'][] = [ 'url' => $url, 'args' => $args ];
    $pre = apply_filters( 'pre_http_request', false, $args, $url );
    return false !== $pre ? $pre : new WP_Error( 'http_request_failed', 'Transport unavailable in test.' );
}
function wp_remote_retrieve_response_code( $response ) { return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0; }
function wp_remote_retrieve_body( $response ) { return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : ''; }
function wp_remote_retrieve_headers( $response ) { return is_array( $response ) ? (array) ( $response['headers'] ?? [] ) : []; }

class IARF_LMS_Access_Policy {
    public static function can_manage_course_id( $course_id, $user_id ) { return 9 === (int) $user_id; }
}
class IARF_LMS_Localization_Service {
    public static function normalize_language( $value ) { return strtolower( str_replace( '_', '-', trim( (string) $value ) ) ); }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-secret-provider.php';

final class Pandrator_Binding_Test_Secrets implements IARF_Secret_Provider {
    public function get( $purpose, $slot = 'current' ) {
        $values = [ 'pandrator_token' => 'pan_test_token_for_the_binding_test_0123456789' ];
        $material = $values[ $purpose ] ?? '';
        if ( '' === $material ) return new WP_Error( 'integration_not_configured', 'not configured', [ 'status' => 503 ] );
        return new IARF_Secret_Material( $purpose, $slot, 'test-key', $material );
    }
    public function metadata( $purpose ) {
        $configured = $this->get( $purpose ) instanceof IARF_Secret_Material;
        return [ 'purpose' => $purpose, 'environment' => 'test', 'current' => [ 'configured' => $configured, 'key_id' => '' ], 'next' => [ 'configured' => false, 'key_id' => '' ] ];
    }
}

final class Pandrator_Binding_Test_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $insert_id = 0;
    public $bindings = [];
    public $languages = [];
    public $offered = [ 'pl' => true, 'de' => true ];
    public $main_hash = '';
    public $source_hash = '';
    public $target_hash = '';
    public $target_version_id = 91;
    public $source_rows = null;
    public $last_source_query = '';

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) || is_float( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[dsf]/', $replacement, $query, 1 );
        }
        return $query;
    }
    public function query( $query ) { return 1; }
    public function get_row( $query, $output = ARRAY_A ) {
        unset( $output );
        if ( false !== strpos( $query, 'iarf_lms_pandrator_bindings' ) ) {
            foreach ( $this->bindings as $row ) {
                if ( isset( $row['course_id'] ) && false === strpos( $query, 'course_id=' . (int) $row['course_id'] ) ) continue;
                if ( false !== strpos( $query, "timeline_group='" . addslashes( (string) $row['timeline_group'] ) . "'" ) ) return $row;
                if ( false === strpos( $query, 'timeline_group=' ) ) return $row;
            }
            return null;
        }
        if ( false !== strpos( $query, "t.role='subtitle'" ) && preg_match( "/t\\.language_code='([^']+)'/", $query, $m ) ) {
            // The bind-time baseline lookup for a target language.
            if ( '' !== $this->target_hash && 'pl' === $m[1] ) {
                return [ 'track_id' => 71, 'source_id' => 81, 'library_version_id' => $this->target_version_id, 'version_hash' => $this->target_hash, 'projected_hash' => $this->target_hash ];
            }
            return null;
        }
        if ( false !== strpos( $query, "t.role='subtitle'" ) ) {
            return [ 'track_id' => 21, 'source_id' => 31, 'library_version_id' => 41, 'source_hash' => $this->source_hash ];
        }
        if ( false !== strpos( $query, "t.role='main'" ) ) {
            return [ 'track_id' => 22, 'source_id' => 32, 'library_version_id' => 42, 'source_hash' => $this->main_hash ];
        }
        if ( false !== strpos( $query, 'iarf_lms_courses' ) ) {
            return [ 'id' => 1, 'source_language' => 'en', 'content_revision' => 7 ];
        }
        return null;
    }
    public function get_results( $query, $output = ARRAY_A ) {
        unset( $output );
        if ( false !== strpos( $query, "t.role='subtitle'" ) ) {
            $this->last_source_query = $query;
            return $this->source_rows ?? [ [ 'track_id' => 21, 'source_id' => 31, 'library_version_id' => 41, 'source_hash' => $this->source_hash ] ];
        }
        if ( false !== strpos( $query, 'iarf_lms_pandrator_binding_languages' ) ) {
            $rows = $this->languages;
            if ( preg_match( '/binding_id=(\d+)/', $query, $m ) ) $rows = array_values( array_filter( $rows, static fn( $r ) => (int) $r['binding_id'] === (int) $m[1] ) );
            if ( preg_match( "/language_code='([^']+)'/", $query, $m ) ) $rows = array_values( array_filter( $rows, static fn( $r ) => $r['language_code'] === $m[1] ) );
            if ( preg_match( "/branch_id='([^']+)'/", $query, $m ) ) $rows = array_values( array_filter( $rows, static fn( $r ) => $r['branch_id'] === $m[1] ) );
            return $rows;
        }
        if ( false !== strpos( $query, 'iarf_lms_pandrator_bindings' ) ) return $this->bindings;
        return [];
    }
    public function get_var( $query ) {
        if ( false !== strpos( $query, 'iarf_lms_course_languages' ) && preg_match( "/language_code='([^']+)'/", $query, $m ) ) {
            return ! empty( $this->offered[ $m[1] ] ) ? 1 : 0;
        }
        return 0;
    }
    public function insert( $table, $data ) {
        $key = false !== strpos( $table, 'binding_languages' ) ? 'languages' : 'bindings';
        $this->insert_id = count( $this->{$key} ) + 1;
        $this->{$key}[] = $data + [ 'id' => $this->insert_id ];
        return 1;
    }
    public function update( $table, $data, $where ) {
        $key = false !== strpos( $table, 'binding_languages' ) ? 'languages' : 'bindings';
        $count = 0;
        foreach ( $this->{$key} as $index => $row ) {
            $match = true;
            foreach ( $where as $column => $value ) { if ( (string) ( $row[ $column ] ?? '' ) !== (string) $value ) { $match = false; break; } }
            if ( $match ) { $this->{$key}[ $index ] = array_merge( $row, $data ); $count++; }
        }
        return $count;
    }
    public function delete( $table, $where ) {
        $key = false !== strpos( $table, 'binding_languages' ) ? 'languages' : 'bindings';
        $before = count( $this->{$key} );
        $this->{$key} = array_values( array_filter( $this->{$key}, static function( $row ) use ( $where ) {
            foreach ( $where as $column => $value ) { if ( (string) ( $row[ $column ] ?? '' ) === (string) $value ) return false; }
            return true;
        } ) );
        return $before - count( $this->{$key} );
    }
}

function pandrator_binding_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Pandrator binding test failed: {$message}\n" ); exit( 1 ); }
}
function pandrator_fixture( string $name ): array {
    $path = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/tests/fixtures/pandrator/' . $name . '.json';
    $decoded = json_decode( (string) file_get_contents( $path ), true );
    pandrator_binding_assert( is_array( $decoded ), "fixture {$name} must decode" );
    return $decoded;
}
function pandrator_replay( array $names, ?callable $mutate = null ): void {
    $GLOBALS['test_filters']['pre_http_request'] = [];
    $GLOBALS['test_http_requests'] = [];
    $map = [];
    foreach ( $names as $name ) {
        $fixture = pandrator_fixture( $name );
        $map[ $fixture['request']['method'] . ' ' . $fixture['request']['path'] ] = $fixture;
    }
    add_filter( 'pre_http_request', static function( $pre, $args, $url ) use ( $map, $mutate ) {
        $path = parse_url( $url, PHP_URL_PATH );
        $query = parse_url( $url, PHP_URL_QUERY );
        $route = ( $args['method'] ?? 'GET' ) . ' ' . $path . ( $query ? '?' . $query : '' );
        if ( ! isset( $map[ $route ] ) ) return new WP_Error( 'http_request_failed', 'No fixture for ' . $route );
        $fixture = $map[ $route ];
        $body = $fixture['response']['body'];
        if ( null !== $mutate ) $body = $mutate( $body, $route );
        return [
            'headers' => $fixture['response']['headers'] ?? [],
            'body' => is_string( $body ) ? $body : json_encode( $body ),
            'response' => [ 'code' => $fixture['response']['status'], 'message' => 'fixture' ],
            'cookies' => [],
        ];
    } );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-pandrator-settings.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-pandrator-client.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-pandrator-binding-service.php';

$GLOBALS['test_admins'] = [ 1 ];
$GLOBALS['test_options'] = [];
IARF_Pandrator_Settings::save( [ 'enabled' => true, 'origin' => 'https://pandrator.example.test' ] );

$db = new Pandrator_Binding_Test_DB();
$db->source_hash = str_repeat( 'a', 64 );
$db->main_hash = str_repeat( 'b', 64 );
$db->target_hash = str_repeat( 'f', 64 );
$GLOBALS['wpdb'] = $db;

$secrets = new Pandrator_Binding_Test_Secrets();
$client = new IARF_Pandrator_Client( IARF_Pandrator_Settings::get(), $secrets );
$service = new IARF_LMS_Pandrator_Binding_Service( $client );

$s1 = pandrator_fixture( 's1-get-translation-project' );
$project_id = $s1['response']['body']['project']['id'];
$branch = $s1['response']['body']['project']['branches'][0];
$p2 = pandrator_fixture( 'p2-get-branch-session' );

$bind_params = [
    'course_id' => 1, 'entity_type' => 'syllabus', 'entity_id' => 5, 'timeline_group' => 'original',
    'translation_project_id' => $project_id,
    'branches' => [ [ 'language' => 'pl', 'branch_id' => $branch['id'] ] ],
    'expected_revision' => 7,
];

// A non-staff actor is refused before anything else happens.
$result = $service->bind( $bind_params, 55 );
pandrator_binding_assert( is_wp_error( $result ) && 'forbidden' === $result->get_error_code(), 'bind is staff only' );

// The connection switched off refuses without calling Pandrator.
IARF_Pandrator_Settings::save( [ 'enabled' => false ] );
$result = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_wp_error( $result ) && 'pandrator_connection_disabled' === $result->get_error_code(), 'bind refuses while the connection is disabled' );
pandrator_binding_assert( [] === $GLOBALS['test_http_requests'], 'a disabled connection makes no Pandrator call' );
IARF_Pandrator_Settings::save( [ 'enabled' => true ] );

// A stale course revision refuses before Pandrator is read.
$stale = $bind_params; $stale['expected_revision'] = 6;
$result = $service->bind( $stale, 1 );
pandrator_binding_assert( is_wp_error( $result ) && 'course_revision_conflict' === $result->get_error_code(), 'bind checks expected_revision against the course revision' );
pandrator_binding_assert( [] === $GLOBALS['test_http_requests'], 'a revision conflict makes no Pandrator call' );

// A language the course does not offer refuses.
$db->offered['pl'] = false;
$result = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_wp_error( $result ) && 'pandrator_language_not_offered' === $result->get_error_code(), 'bind refuses a language the course does not offer' );
$db->offered['pl'] = true;

// Happy path: S1 then P2 are read, and the binding and its language are stored.
pandrator_replay( [ 's1-get-translation-project', 'p2-get-branch-session' ] );
$bound = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_array( $bound ), 'bind must succeed: ' . ( is_wp_error( $bound ) ? $bound->get_error_code() : '' ) );
pandrator_binding_assert( 2 === count( $GLOBALS['test_http_requests'] ), 'bind reads S1 and P2' );
pandrator_binding_assert( 21 === $bound['source_track_id'] && $db->source_hash === $bound['source_hash'], 'the binding keeps the source track and its hash' );
pandrator_binding_assert( false !== strpos( $db->last_source_query, "v.source_type='local_file'" ) && false !== strpos( $db->last_source_query, 'v.provider_managed=1' ) && false !== strpos( $db->last_source_query, 'v.playback_compatible=1' ) && false !== strpos( $db->last_source_query, "v.timeline_group='original'" ) && false !== strpos( $db->last_source_query, "v.language_code='en'" ), 'source track resolution uses the subtitle workspace canonical filters' );
pandrator_binding_assert( 22 === $bound['main_track_id'] && 32 === $bound['main_source_id'], 'the binding keeps the main recording default source' );
pandrator_binding_assert( $p2['response']['body']['project_id'] === $bound['pandrator_project_id'], 'the binding keeps the branch session project id from P2' );
pandrator_binding_assert( $project_id === $bound['translation_project_id'] && (int) $s1['response']['body']['project']['revision'] === $bound['translation_project_revision'], 'the binding keeps the translation project and its revision' );
pandrator_binding_assert( $s1['response']['body']['project']['source_content_hash'] === $bound['source_content_hash'], 'the binding keeps the source content hash' );
pandrator_binding_assert( 1 === count( $bound['languages'] ), 'one language is bound' );
$language = $bound['languages'][0];
pandrator_binding_assert( 'pl' === $language['language'] && 'pl' === $language['pandrator_target_language'], 'the language pair is stored as supplied and read, never inferred' );
pandrator_binding_assert( $branch['id'] === $language['branch_id'] && $branch['session_id'] === $language['branch_session_id'], 'the branch and its session are stored' );
pandrator_binding_assert( is_array( $language['last_import'] ) && null === $language['last_import']['import_id'] && str_repeat( 'f', 64 ) === $language['last_import']['library_hash'], 'bind records the target track current hash as the first-import baseline' );

// More than one canonical source track refuses as ambiguous.
$db->source_rows = [
    [ 'track_id' => 21, 'source_id' => 31, 'library_version_id' => 41, 'source_hash' => $db->source_hash ],
    [ 'track_id' => 23, 'source_id' => 33, 'library_version_id' => 43, 'source_hash' => $db->source_hash ],
];
$db->bindings = []; $db->languages = [];
$result = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_wp_error( $result ) && 'pandrator_source_subtitle_ambiguous' === $result->get_error_code() && 409 === ( $result->get_error_data()['status'] ?? 0 ), 'bind refuses when more than one source subtitle track matches' );
$db->source_rows = null;

// A branch the project does not carry refuses (fresh store).
$db->bindings = []; $db->languages = [];
$unknown = $bind_params;
$unknown['branches'] = [ [ 'language' => 'pl', 'branch_id' => '00000000-0000-4000-8000-000000000000' ] ];
pandrator_replay( [ 's1-get-translation-project' ] );
$result = $service->bind( $unknown, 1 );
pandrator_binding_assert( is_wp_error( $result ) && 'pandrator_branch_unknown' === $result->get_error_code(), 'bind refuses a branch the project does not carry' );

// A trashed branch refuses, from the recorded trashed S1.
pandrator_replay( [ 's1-branch-trashed' ] );
$result = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_wp_error( $result ) && 'pandrator_branch_trashed' === $result->get_error_code(), 'bind refuses a trashed branch' );

// A project carrying a media edit refuses unless the course main recording
// is that edited render. Pandrator cannot produce such a project through
// the subtitles API (media-edit plans belong to media_edit workflow
// sessions), so this one case derives its S1 from the recorded fixture by
// setting only the two media-edit fields.
$edit_hash = str_repeat( 'c', 64 );
pandrator_replay( [ 's1-get-translation-project' ], static function( $body ) use ( $edit_hash ) {
    $body['project']['source_media_edit_revision_id'] = '11111111-1111-4111-8111-111111111111';
    $body['project']['source_media_edit_content_hash'] = $edit_hash;
    return $body;
} );
$result = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_wp_error( $result ) && 'pandrator_media_edit' === $result->get_error_code(), 'bind refuses a project carrying a media edit' );
// Even a main recording whose hash equals the edit hash is refused: the
// edit content hash is the plan's JSON hash, not the render's bytes hash,
// so equality can never show the main recording is the edited render.
$db->main_hash = $edit_hash;
pandrator_replay( [ 's1-get-translation-project', 'p2-get-branch-session' ], static function( $body ) use ( $edit_hash ) {
    $body['project']['source_media_edit_revision_id'] = '11111111-1111-4111-8111-111111111111';
    $body['project']['source_media_edit_content_hash'] = $edit_hash;
    return $body;
} );
$bound_edit = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_wp_error( $bound_edit ) && 'pandrator_media_edit' === $bound_edit->get_error_code(), 'bind refuses every media-edit project' );
$db->main_hash = str_repeat( 'b', 64 );

// Rebinding is per language: an unchanged branch keeps its row and last
// import, a changed branch replaces only that language's row, and a
// language not sent stays bound.
pandrator_replay( [ 's1-get-translation-project', 'p2-get-branch-session' ] );
$bound_initial = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_array( $bound_initial ), 'the initial bind for rebinding checks must succeed' );
$db->languages[0]['last_import_json'] = '{"artifact_id":"imported-1"}';
pandrator_replay( [ 's1-get-translation-project', 'p2-get-branch-session' ] );
$rebound_same = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_array( $rebound_same ), 'rebinding the same branch must succeed' );
pandrator_binding_assert( 1 === count( $db->languages ), 'rebinding the same branch keeps one language row' );
pandrator_binding_assert( [ 'artifact_id' => 'imported-1' ] === $rebound_same['languages'][0]['last_import'], 'an unchanged branch keeps its last import' );

$db->languages[] = [ 'id' => 77, 'binding_id' => $db->bindings[0]['id'], 'language_code' => 'de', 'pandrator_target_language' => 'de', 'branch_id' => '22222222-2222-4222-8222-222222222222', 'branch_session_id' => '33333333-3333-4333-8333-333333333333', 'last_import_json' => '{"artifact_id":"imported-de"}' ];
pandrator_replay( [ 's1-get-translation-project', 'p2-get-branch-session' ] );
$rebound_partial = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_array( $rebound_partial ) && 2 === count( $rebound_partial['languages'] ), 'a language not sent stays bound' );

$db->languages = [ [ 'id' => 78, 'binding_id' => $db->bindings[0]['id'], 'language_code' => 'pl', 'pandrator_target_language' => 'pl', 'branch_id' => '44444444-4444-4444-8444-444444444444', 'branch_session_id' => '55555555-5555-4555-8555-555555555555', 'last_import_json' => '{"artifact_id":"stale-import"}' ] ];
pandrator_replay( [ 's1-get-translation-project', 'p2-get-branch-session' ] );
$rebound_changed = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_array( $rebound_changed ), 'rebinding a changed branch must succeed' );
pandrator_binding_assert( $branch['id'] === $db->languages[0]['branch_id'] && str_repeat( 'f', 64 ) === ( json_decode( (string) $db->languages[0]['last_import_json'], true )['library_hash'] ?? null ), 'a changed branch replaces that language row and rebaselines its last import' );

// A branch already bound elsewhere (or as another language here) refuses
// with 409 pandrator_branch_bound, not a store failure.
$db->bindings[] = [ 'id' => 99, 'course_id' => 2, 'entity_type' => 'syllabus', 'entity_id' => 9, 'timeline_group' => 'original', 'source_track_id' => 61, 'source_hash' => str_repeat( 'd', 64 ), 'main_track_id' => 0, 'main_source_id' => 0, 'main_library_version_id' => 0, 'main_source_hash' => '', 'pandrator_project_id' => '66666666-6666-4666-8666-666666666666', 'translation_project_id' => '77777777-7777-4777-8777-777777777777', 'translation_project_revision' => 1, 'source_content_hash' => str_repeat( 'e', 64 ), 'bound_by' => 1 ];
$db->languages[] = [ 'id' => 99, 'binding_id' => 99, 'language_code' => 'pl', 'pandrator_target_language' => 'pl', 'branch_id' => $branch['id'], 'branch_session_id' => $branch['session_id'], 'last_import_json' => null ];
$db->languages = array_values( array_filter( $db->languages, static fn( $r ) => 99 === (int) $r['binding_id'] ) );
pandrator_replay( [ 's1-get-translation-project', 'p2-get-branch-session' ] );
$elsewhere = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_wp_error( $elsewhere ) && 'pandrator_branch_bound' === $elsewhere->get_error_code() && 409 === ( $elsewhere->get_error_data()['status'] ?? 0 ), 'a branch bound elsewhere answers 409 pandrator_branch_bound' );
$db->bindings = array_values( array_filter( $db->bindings, static fn( $r ) => 99 !== (int) $r['id'] ) );
$db->languages = [];

pandrator_replay( [ 's1-get-translation-project', 'p2-get-branch-session' ] );
$bound_for_status = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_array( $bound_for_status ), 'bind must succeed again for the status checks' );

// Status carries the connection, secret flags and bindings, never values.
$status = $service->status();
pandrator_binding_assert( is_array( $status ) && true === $status['enabled'] && 'https://pandrator.example.test' === $status['origin'], 'status reports enabled and origin' );
pandrator_binding_assert( true === $status['secrets']['pandrator_token']['configured'], 'status reports the token as set' );
pandrator_binding_assert( 1 === count( $status['bindings'] ) && 'pl' === $status['bindings'][0]['languages'][0]['language'], 'status lists bindings with their languages' );
pandrator_binding_assert( false === strpos( json_encode( $status ), 'pan_test_token' ), 'status never carries a secret value' );
pandrator_binding_assert( [ 1, 2 ] === $status['notify_user_ids'], 'status returns the staff to notify (administrators by default)' );
pandrator_binding_assert( [] === (array) $status['account_map'], 'status returns the account map, empty by default' );
IARF_Pandrator_Settings::save( [ 'account_map' => [ 'owner-uuid' => 42 ], 'notify_user_ids' => [ 9 ] ] );
$status = $service->status();
pandrator_binding_assert( [ 9 ] === $status['notify_user_ids'] && 42 === (int) ( (array) $status['account_map'] )['owner-uuid'], 'status returns saved notify ids and the account map by user id' );
pandrator_binding_assert( false === strpos( json_encode( $status ), 'pan_test_token' ), 'status with settings still never carries a secret value' );

// Unbind one language, then the whole binding.
$unbind_lang = [ 'course_id' => 1, 'entity_type' => 'syllabus', 'entity_id' => 5, 'timeline_group' => 'original', 'language' => 'pl', 'expected_revision' => 7 ];
$removed = $service->unbind( $unbind_lang, 1 );
pandrator_binding_assert( is_array( $removed ) && 'pl' === ( $removed['removed_language'] ?? '' ), 'unbind removes one language' );
pandrator_binding_assert( [] === $db->bindings && [] === $db->languages, 'removing the last language removes the binding' );

$db->bindings = []; $db->languages = [];
pandrator_replay( [ 's1-get-translation-project', 'p2-get-branch-session' ] );
$manager_bind = $service->bind( $bind_params, 9 );
pandrator_binding_assert( is_wp_error( $manager_bind ) && 'forbidden' === $manager_bind->get_error_code(), 'a course manager who is not an administrator may not bind' );
$rebound = $service->bind( $bind_params, 1 );
pandrator_binding_assert( is_array( $rebound ), 'an administrator may bind' );
$manager_unbind = $service->unbind( [ 'course_id' => 1, 'entity_type' => 'syllabus', 'entity_id' => 5, 'timeline_group' => 'original', 'expected_revision' => 7 ], 9 );
pandrator_binding_assert( is_wp_error( $manager_unbind ) && 'forbidden' === $manager_unbind->get_error_code(), 'a course manager who is not an administrator may not unbind' );
$removed_all = $service->unbind( [ 'course_id' => 1, 'entity_type' => 'syllabus', 'entity_id' => 5, 'timeline_group' => 'original', 'expected_revision' => 7 ], 1 );
pandrator_binding_assert( is_array( $removed_all ) && [] === $db->bindings, 'unbind without a language removes the whole binding' );

$missing = $service->unbind( [ 'course_id' => 1, 'entity_type' => 'syllabus', 'entity_id' => 5, 'timeline_group' => 'original', 'expected_revision' => 7 ], 1 );
pandrator_binding_assert( is_wp_error( $missing ) && 'pandrator_binding_not_found' === $missing->get_error_code(), 'unbind of a missing binding refuses' );
$stale_unbind = $service->unbind( [ 'course_id' => 1, 'entity_type' => 'syllabus', 'entity_id' => 5, 'timeline_group' => 'original', 'expected_revision' => 3 ], 1 );
pandrator_binding_assert( is_wp_error( $stale_unbind ), 'unbind checks the course revision first or the missing binding' );

echo "Pandrator binding test passed.\n";
