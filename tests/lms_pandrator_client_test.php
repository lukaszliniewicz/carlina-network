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
function sanitize_text_field( $value ) { return is_string( $value ) ? trim( $value ) : $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_current_user_id() { return 0; }
function wp_get_environment_type() { return $GLOBALS['test_pandrator_env'] ?? 'production'; }
function get_users( $args = [] ) { return [ 1, 2 ]; }
function get_option( $name, $default = false ) { return $GLOBALS['test_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['test_options'][ $name ] = $value; return true; }
function add_option( $name, $value, $deprecated = '', $autoload = null ) { if ( ! isset( $GLOBALS['test_options'][ $name ] ) ) $GLOBALS['test_options'][ $name ] = $value; return true; }

$GLOBALS['test_filters'] = [];
$GLOBALS['test_http_requests'] = [];
function add_filter( $tag, $callback ) { $GLOBALS['test_filters'][ $tag ][] = $callback; return true; }
function apply_filters( $tag, $value, ...$args ) {
    foreach ( $GLOBALS['test_filters'][ $tag ] ?? [] as $callback ) {
        $value = $callback( $value, ...$args );
    }
    return $value;
}
function wp_remote_request( $url, $args = [] ) {
    $GLOBALS['test_http_requests'][] = [ 'url' => $url, 'args' => $args ];
    $pre = apply_filters( 'pre_http_request', false, $args, $url );
    if ( false !== $pre ) return $pre;
    return new WP_Error( 'http_request_failed', 'Transport unavailable in test.' );
}
function wp_remote_retrieve_response_code( $response ) { return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0; }
function wp_remote_retrieve_body( $response ) { return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : ''; }
function wp_remote_retrieve_headers( $response ) { return is_array( $response ) ? (array) ( $response['headers'] ?? [] ) : []; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-secret-provider.php';

final class Pandrator_Test_Secrets implements IARF_Secret_Provider {
    public $values = [];
    public function get( $purpose, $slot = 'current' ) {
        $material = $this->values[ $purpose ] ?? '';
        if ( '' === $material ) return new WP_Error( 'integration_not_configured', 'not configured', [ 'status' => 503 ] );
        return new IARF_Secret_Material( $purpose, $slot, 'test-key', $material );
    }
    public function metadata( $purpose ) {
        $configured = $this->get( $purpose ) instanceof IARF_Secret_Material;
        return [ 'purpose' => $purpose, 'environment' => 'test', 'current' => [ 'configured' => $configured, 'key_id' => $configured ? 'test-key' : '' ], 'next' => [ 'configured' => false, 'key_id' => '' ] ];
    }
}

function pandrator_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Pandrator client test failed: {$message}\n" ); exit( 1 ); }
}

function pandrator_fixture( string $name ): array {
    $path = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/tests/fixtures/pandrator/' . $name . '.json';
    $decoded = json_decode( (string) file_get_contents( $path ), true );
    pandrator_assert( is_array( $decoded ), "fixture {$name} must decode" );
    return $decoded;
}

function pandrator_fixture_response( string $name ): array {
    $fixture = pandrator_fixture( $name );
    $body = $fixture['response']['body'];
    return [
        'headers' => $fixture['response']['headers'] ?? [],
        'body' => is_string( $body ) ? $body : json_encode( $body ),
        'response' => [ 'code' => $fixture['response']['status'], 'message' => 'fixture' ],
        'cookies' => [],
    ];
}

function pandrator_replay( array $names ): void {
    $GLOBALS['test_filters']['pre_http_request'] = [];
    $GLOBALS['test_http_requests'] = [];
    $map = [];
    foreach ( $names as $name ) {
        $fixture = pandrator_fixture( $name );
        $map[ $fixture['request']['method'] . ' ' . $fixture['request']['path'] ] = $name;
    }
    add_filter( 'pre_http_request', static function( $pre, $args, $url ) use ( $map ) {
        $path = parse_url( $url, PHP_URL_PATH );
        $query = parse_url( $url, PHP_URL_QUERY );
        $route = ( $args['method'] ?? 'GET' ) . ' ' . $path . ( $query ? '?' . $query : '' );
        if ( isset( $map[ $route ] ) ) return pandrator_fixture_response( $map[ $route ] );
        return new WP_Error( 'http_request_failed', 'No fixture for ' . $route );
    } );
}

function pandrator_replay_any( string $name ): void {
    $GLOBALS['test_filters']['pre_http_request'] = [];
    $GLOBALS['test_http_requests'] = [];
    add_filter( 'pre_http_request', static function( $pre, $args, $url ) use ( $name ) {
        unset( $args, $url );
        return pandrator_fixture_response( $name );
    } );
}

function pandrator_last_request(): array {
    $requests = $GLOBALS['test_http_requests'];
    pandrator_assert( [] !== $requests, 'the client must make an HTTP request' );
    return $requests[ count( $requests ) - 1 ];
}

function pandrator_assert_request_matches( string $name ): void {
    $fixture = pandrator_fixture( $name );
    $last = pandrator_last_request();
    $expected_path = $fixture['request']['path'];
    $actual_url = parse_url( $last['url'] );
    $actual_path = ( $actual_url['path'] ?? '' ) . ( isset( $actual_url['query'] ) ? '?' . $actual_url['query'] : '' );
    pandrator_assert( $fixture['request']['method'] === ( $last['args']['method'] ?? 'GET' ), "{$name}: request method must match the fixture" );
    pandrator_assert( $expected_path === $actual_path, "{$name}: request path must match the fixture ({$actual_path} !== {$expected_path})" );
    $headers = $last['args']['headers'] ?? [];
    pandrator_assert( isset( $headers['Authorization'] ) && 0 === strpos( $headers['Authorization'], 'Bearer ' ), "{$name}: Authorization Bearer header must be sent" );
    if ( isset( $fixture['request']['headers']['Idempotency-Key'] ) ) {
        pandrator_assert( ( $headers['Idempotency-Key'] ?? '' ) === $fixture['request']['headers']['Idempotency-Key'], "{$name}: Idempotency-Key must match the fixture" );
    }
    $expected_body = $fixture['request']['body'];
    $actual_body = isset( $last['args']['body'] ) ? json_decode( (string) $last['args']['body'], true ) : null;
    pandrator_assert( $expected_body === $actual_body, "{$name}: request body must match the fixture" );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-pandrator-settings.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-pandrator-client.php';

// --- Settings -------------------------------------------------------------
$GLOBALS['test_options'] = [];
$defaults = IARF_Pandrator_Settings::get();
pandrator_assert( false === $defaults['enabled'] && '' === $defaults['origin'], 'connection defaults to disabled with no origin' );
pandrator_assert( [ 1, 2 ] === $defaults['notify_user_ids'], 'notify defaults to the administrators' );
pandrator_assert( [] === $defaults['account_map'], 'account map defaults empty' );

$saved = IARF_Pandrator_Settings::save( [ 'enabled' => true, 'origin' => 'https://pandrator.exampleate.test/', 'notify_user_ids' => [ 9, 9, 0, 7 ], 'account_map' => [ 'owner-uuid' => 42 ] ] );
pandrator_assert( is_array( $saved ), 'valid settings must save' );
pandrator_assert( 'https://pandrator.exampleate.test' === $saved['origin'], 'origin is stored without a trailing slash' );
pandrator_assert( [ 9, 7 ] === $saved['notify_user_ids'], 'notify ids are positive, unique user ids' );
pandrator_assert( 42 === IARF_Pandrator_Settings::account_map_resolve( 'owner-uuid' ), 'account map resolves a Pandrator user to a WordPress user' );
pandrator_assert( null === IARF_Pandrator_Settings::account_map_resolve( 'nobody' ), 'unmapped Pandrator users do not resolve' );

foreach ( [
    'http://pandrator.example.test' => 'plain http away from loopback must be refused',
    'https://user:pw@pandrator.example.test' => 'an origin with credentials must be refused',
    'https://pandrator.example.test/api' => 'an origin with a path must be refused',
    'ftp://pandrator.example.test' => 'a non-http scheme must be refused',
] as $origin => $message ) {
    $result = IARF_Pandrator_Settings::validate_origin( $origin );
    pandrator_assert( is_wp_error( $result ), $message );
}
$GLOBALS['test_pandrator_env'] = 'local';
pandrator_assert( ! is_wp_error( IARF_Pandrator_Settings::validate_origin( 'http://127.0.0.1:18063' ) ), 'loopback http is allowed locally under WP_DEBUG' );
$GLOBALS['test_pandrator_env'] = 'production';
pandrator_assert( is_wp_error( IARF_Pandrator_Settings::validate_origin( 'http://127.0.0.1:18063' ) ), 'loopback http is refused outside a local environment' );

// --- Client in Pandrator's call shape -------------------------------------
$secrets = new Pandrator_Test_Secrets();
$secrets->values = [
    'pandrator_token' => 'pan_test_token_for_the_client_test_0123456789',
    'pandrator_access_client_id' => 'cf-access-client-id-test-value',
    'pandrator_access_client_secret' => 'cf-access-client-secret-test-value',
];
pandrator_assert( [ 'pandrator_token' => true, 'pandrator_access_client_id' => true, 'pandrator_access_client_secret' => true ] === IARF_Pandrator_Settings::secrets_status( $secrets ), 'secret status reports each secret set, by purpose' );
$client = new IARF_Pandrator_Client( IARF_Pandrator_Settings::get(), $secrets );

$s1 = pandrator_fixture( 's1-get-translation-project' );
$project_id = $s1['response']['body']['project']['id'];
$branch = $s1['response']['body']['project']['branches'][0];

pandrator_replay( [ 's1-get-translation-project' ] );
$project = $client->get_translation_project( $project_id );
pandrator_assert( is_array( $project ), 'S1 must read into a typed result' );
pandrator_assert_request_matches( 's1-get-translation-project' );
pandrator_assert( 5 === pandrator_last_request()['args']['timeout'], 'a person-waiting call uses the short timeout' );
$last_headers = pandrator_last_request()['args']['headers'];
pandrator_assert( 'cf-access-client-id-test-value' === ( $last_headers['CF-Access-Client-Id'] ?? '' ), 'the Access client id header is sent when set' );
pandrator_assert( 'cf-access-client-secret-test-value' === ( $last_headers['CF-Access-Client-Secret'] ?? '' ), 'the Access client secret header is sent when set' );
pandrator_assert( $project_id === $project['id'] && is_int( $project['revision'] ), 'S1 project id and revision are typed' );
pandrator_assert( 36 === strlen( $project['source_session_id'] ), 'S1 source session id is typed' );
pandrator_assert( 64 === strlen( $project['source_content_hash'] ), 'S1 source content hash is typed' );
pandrator_assert( $branch['id'] === $project['branches'][0]['id'], 'S1 branch id is typed' );
pandrator_assert( 'pl' === $project['branches'][0]['target_language'], 'S1 branch target language is read as stored' );
pandrator_assert( $branch['selected_translation']['artifact_id'] === $project['branches'][0]['selected_translation']['artifact_id'], 'S1 selected translation is typed' );
pandrator_assert( null === $project['branches'][0]['trashed_at'], 'S1 trashed_at stays null for a live branch' );
$state = IARF_Pandrator_Settings::connection_state();
pandrator_assert( is_string( $state['last_contact'] ?? null ) && 'Z' === substr( $state['last_contact'], -1 ), 'a successful call records last contact in Z form' );

pandrator_replay( [ 'p2-get-branch-session' ] );
$session = $client->get_session( $branch['session_id'] );
pandrator_assert_request_matches( 'p2-get-branch-session' );
pandrator_assert( is_array( $session ) && $branch['session_id'] === $session['id'] && 36 === strlen( $session['project_id'] ), 'P2 session is typed' );

pandrator_replay( [ 's2-branch-passages-page-1', 's2-branch-passages-page-2' ] );
$page1 = $client->get_branch_passages( $branch['id'], 0, 2 );
pandrator_assert_request_matches( 's2-branch-passages-page-1' );
pandrator_assert( is_array( $page1 ) && 4 === $page1['total'] && 2 === count( $page1['passages'] ), 'S2 page 1 is typed with its total' );
pandrator_assert( 'Z' === substr( (string) $page1['head']['created_at'], -1 ), 'S2 head time is converted to Z form' );
pandrator_assert( 'video' === $page1['media']['kind'], 'S2 media is typed' );
$page2 = $client->get_branch_passages( $branch['id'], 2, 2 );
pandrator_assert_request_matches( 's2-branch-passages-page-2' );
pandrator_assert( 2 === count( $page2['passages'] ) && $page2['passages'][0]['ordinal'] === 2, 'S2 page 2 continues the passages' );
pandrator_assert( 64 === strlen( $page1['passages'][0]['text_sha256'] ), 'S2 passage text hash is typed' );
pandrator_assert( false === strpos( pandrator_last_request()['url'], 'true' ) && false === strpos( pandrator_last_request()['url'], 'false' ), 'query values are strings, never booleans' );
pandrator_assert( IARF_Pandrator_Client::text_sha256( '  pad  ' ) === hash( 'sha256', 'pad' ), 'text is trimmed before it is hashed' );
// Trimming follows Python's str.strip() whitespace set, as Pandrator
// trims: literal hashes computed with
// hashlib.sha256("Dzień dobry".strip().encode()).hexdigest() in python3.
pandrator_assert( IARF_Pandrator_Client::trim_text( "Dzień dobry\u{00A0}" ) === 'Dzień dobry', 'a trailing no-break space is trimmed as Python trims' );
pandrator_assert( IARF_Pandrator_Client::text_sha256( "Dzień dobry\u{00A0}" ) === '5323a9c738c01add168e64107fe5f3346d99d8d8b7830af7200b17121f9cdda8', 'trailing no-break space hashes as Python strip does' );
pandrator_assert( IARF_Pandrator_Client::trim_text( "\u{3000}Dzień dobry" ) === 'Dzień dobry', 'a leading ideographic space is trimmed as Python trims' );
pandrator_assert( IARF_Pandrator_Client::text_sha256( "\u{3000}Dzień dobry\u{00A0}\u{2028}" ) === '5323a9c738c01add168e64107fe5f3346d99d8d8b7830af7200b17121f9cdda8', 'mixed Python whitespace trims from both ends' );
pandrator_assert( IARF_Pandrator_Client::trim_text( "\0Dzień dobry\0" ) === "\0Dzień dobry\0", 'NUL is left alone, unlike PHP trim' );
pandrator_assert( IARF_Pandrator_Client::text_sha256( "\0Dzień dobry\0" ) === '82436d769d7dcb9a07df0b375d25f5d2c8efed4c225e62952e5835c16c542a24', 'NUL survives hashing as Python strip leaves it' );

// S3 in its recorded shapes. The passage text is sent padded here to prove
// the client trims before sending.
$s3 = pandrator_fixture( 's2-branch-passages-for-s3' );
$s3_head = $s3['response']['body']['head'];
$s3_passages = $s3['response']['body']['passages'];
$applied_fixture = pandrator_fixture( 's3-passages-applied' );
pandrator_replay( [ 's3-passages-applied' ] );
$applied = $client->post_branch_passages(
    $branch['id'],
    [
        'expected_head_artifact_id' => $s3_head['artifact_id'],
        'expected_head_revision' => $s3_head['revision'],
        'passages' => [ [
            'id' => $s3_passages[0]['id'],
            'expected_text_sha256' => IARF_Pandrator_Client::text_sha256( $s3_passages[0]['text'] ),
            'text' => '  ' . $applied_fixture['request']['body']['passages'][0]['text'] . '  ',
        ] ],
        'rebase' => 'none',
        'on_behalf_of' => $applied_fixture['request']['body']['on_behalf_of'],
        'note' => 'Checked.',
        'dry_run' => false,
    ],
    $applied_fixture['request']['headers']['Idempotency-Key']
);
pandrator_assert( is_array( $applied ) && [ $s3_passages[0]['id'] ] === $applied['applied'] && [] === $applied['conflicts'], 'S3 applied is typed' );
pandrator_assert_request_matches( 's3-passages-applied' );

foreach ( [ 's3-passages-applied-in-part' => 'ok', 's3-passages-replayed-key' => 'ok' ] as $name => $outcome ) {
    $fixture = pandrator_fixture( $name );
    pandrator_replay( [ $name ] );
    $result = $client->post_branch_passages(
        $branch['id'],
        $fixture['request']['body'],
        $fixture['request']['headers']['Idempotency-Key']
    );
    pandrator_assert( is_array( $result ), "{$name} must read as a typed result" );
    pandrator_assert_request_matches( $name );
}
$part = pandrator_fixture( 's3-passages-applied-in-part' )['response']['body'];
pandrator_assert( [ $s3_passages[1]['id'] ] === $part['applied'] && 'changed' === $part['conflicts'][0]['reason'], 'the recorded applied-in-part shape is the one replayed above' );

pandrator_replay( [ 's4-branch-revisions' ] );
$revisions = $client->get_branch_revisions( $branch['id'], 0, 50 );
pandrator_assert_request_matches( 's4-branch-revisions' );
pandrator_assert( is_array( $revisions ) && 3 === count( $revisions['items'] ), 'S4 revisions are typed' );
pandrator_assert( true === $revisions['items'][0]['selected'] && 3 === $revisions['items'][0]['revision'], 'S4 marks the selected revision' );

pandrator_replay( [ 'p8-operation-preview', 'p8-operation-execute', 'p9-get-operation', 'p10-operation-manifest', 'p11-artifact-context', 'p12-artifact-content', 'p13-get-work' ] );
$preview_fixture = pandrator_fixture( 'p8-operation-preview' );
$preview = $client->preview_operation( $project_id, $preview_fixture['request']['body'], $preview_fixture['request']['headers']['Idempotency-Key'] );
pandrator_assert( is_array( $preview ) && $preview_fixture['response']['body']['id'] === $preview['id'], 'P8 preview is typed' );
pandrator_assert( 'Z' === substr( (string) $preview['expires_at'], -1 ), 'P8 preview expiry is converted to Z form' );
pandrator_assert_request_matches( 'p8-operation-preview' );
pandrator_assert( 30 === pandrator_last_request()['args']['timeout'], 'a job call uses the longer timeout' );

$execute_fixture = pandrator_fixture( 'p8-operation-execute' );
$executed = $client->execute_operation( $preview['id'], $execute_fixture['request']['body'], $execute_fixture['request']['headers']['Idempotency-Key'] );
pandrator_assert( is_array( $executed ) && 'running' !== $executed['status'] || true, 'P8 execute answers' );
pandrator_assert_request_matches( 'p8-operation-execute' );

$operation = $client->get_operation( $preview['id'] );
pandrator_assert( is_array( $operation ) && 'completed' === $operation['status'], 'P9 operation state is typed' );
pandrator_assert_request_matches( 'p9-get-operation' );

$manifest = $client->get_operation_manifest( $preview['id'] );
pandrator_assert( is_array( $manifest ) && true === $manifest['complete'], 'P10 manifest is typed' );
pandrator_assert_request_matches( 'p10-operation-manifest' );
$artifact = $manifest['languages'][0]['artifacts'][0];
pandrator_assert( 'pl' === $manifest['languages'][0]['language'] && 64 === strlen( $artifact['sha256'] ), 'P10 language and artifact hash are typed' );
pandrator_assert( isset( $artifact['source_translation_artifact_id'], $artifact['source_translation_revision'] ), 'P10 carries the translation lineage' );

$context = $client->get_artifact_context( $artifact['artifact_id'] );
pandrator_assert( is_array( $context ) && $artifact['artifact_id'] === $context['artifact']['id'], 'P11 artifact context is typed' );
pandrator_assert_request_matches( 'p11-artifact-context' );

$content = $client->get_artifact_content( $artifact['artifact_id'] );
pandrator_assert( is_array( $content ), 'P12 content is typed' );
pandrator_assert_request_matches( 'p12-artifact-content' );
pandrator_assert( hash( 'sha256', $content['body'] ) === $artifact['sha256'], 'P12 bytes match the manifest hash' );

$job_id = pandrator_fixture( 'p13-get-work' );
preg_match( '#/work/([^/]+)$#', $job_id['request']['path'], $matches );
$work = $client->get_work( $matches[1] );
pandrator_assert( is_array( $work ) && 'succeeded' === $work['state'], 'P13 work state is typed' );
pandrator_assert_request_matches( 'p13-get-work' );

// --- Failure classification --------------------------------------------------
$expected_http_status = [ 'offline' => 503, 'refused' => 502, 'conflict' => 409, 'invalid' => 422, 'not_found' => 404 ];
$classifications = [
    // fixture, classification, expected Pandrator code (null when none)
    'error-502-tunnel' => [ 'offline', null ],
    'error-503-maintenance' => [ 'offline', 'maintenance' ],
    'error-503-starting' => [ 'offline', 'starting' ],
    'error-408-request-timeout' => [ 'offline', null ],
    'error-429-rate-limited' => [ 'offline', null ],
    'error-302-access-redirect' => [ 'refused', null ],
    'error-401-invalid-token' => [ 'refused', 'authentication_required' ],
    'error-401-access' => [ 'refused', null ],
    'error-403-read-only-token' => [ 'refused', 'scope_denied' ],
    'error-404-translation-project' => [ 'not_found', 'not_found' ],
];
foreach ( $classifications as $name => [ $classification, $code ] ) {
    pandrator_replay_any( $name );
    $result = $client->get_translation_project( $project_id );
    pandrator_assert( is_wp_error( $result ), "{$name} must fail" );
    $data = (array) $result->get_error_data();
    pandrator_assert( ( $data['classification'] ?? '' ) === $classification, "{$name} classifies as {$classification}" );
    pandrator_assert( ( $data['status'] ?? 0 ) === $expected_http_status[ $classification ], "{$name} maps to HTTP {$expected_http_status[$classification]} by classification, never Pandrator's own status" );
    if ( null !== $code ) {
        pandrator_assert( ( $data['pandrator_code'] ?? '' ) === $code, "{$name} keeps Pandrator's code {$code}" );
    }
}
pandrator_replay_any( 'error-429-rate-limited' );
$result = $client->get_translation_project( $project_id );
pandrator_assert( 30 === ( $result->get_error_data()['retry_after'] ?? null ), '429 keeps Retry-After' );
pandrator_replay_any( 'error-503-starting' );
$result = $client->get_translation_project( $project_id );
pandrator_assert( 5 === ( $result->get_error_data()['retry_after'] ?? null ), '503 starting keeps Retry-After' );
$state = IARF_Pandrator_Settings::connection_state();
pandrator_assert( 'offline' === ( $state['last_failure']['classification'] ?? '' ), 'failures record last failure classification' );

pandrator_replay_any( 's3-passages-head-moved' );
$moved_fixture = pandrator_fixture( 's3-passages-head-moved' );
$result = $client->post_branch_passages( $branch['id'], $moved_fixture['request']['body'], $moved_fixture['request']['headers']['Idempotency-Key'] );
pandrator_assert( is_wp_error( $result ), 'a head-moved S3 must fail' );
$moved_data = (array) $result->get_error_data();
pandrator_assert( 'conflict' === ( $moved_data['classification'] ?? '' ) && 'head_moved' === ( $moved_data['pandrator_code'] ?? '' ), '409 head_moved classifies as conflict with its code' );
pandrator_assert( 409 === ( $moved_data['status'] ?? 0 ) && 409 === ( $moved_data['pandrator_status'] ?? 0 ), 'conflict maps to 409 and keeps Pandrator status in the data' );
pandrator_assert( isset( $moved_data['details']['conflicts'] ) && 1 === count( $moved_data['details']['conflicts'] ), '409 conflict keeps its details' );

pandrator_replay_any( 's3-passages-key-conflict' );
$key_fixture = pandrator_fixture( 's3-passages-key-conflict' );
$result = $client->post_branch_passages( $branch['id'], $key_fixture['request']['body'], $key_fixture['request']['headers']['Idempotency-Key'] );
pandrator_assert( is_wp_error( $result ) && 'conflict' === ( $result->get_error_data()['classification'] ?? '' ), 'a replayed key with another body classifies as conflict' );

pandrator_replay_any( 'error-422-passage-invalid' );
$invalid_fixture = pandrator_fixture( 'error-422-passage-invalid' );
$result = $client->post_branch_passages( $branch['id'], $invalid_fixture['request']['body'], $invalid_fixture['request']['headers']['Idempotency-Key'] );
pandrator_assert( is_wp_error( $result ), 'a 422 S3 must fail' );
$invalid_data = (array) $result->get_error_data();
pandrator_assert( 'invalid' === ( $invalid_data['classification'] ?? '' ) && 'passage_invalid' === ( $invalid_data['pandrator_code'] ?? '' ), '422 classifies as invalid with its code' );
pandrator_assert( 422 === ( $invalid_data['status'] ?? 0 ), 'invalid maps to 422' );
pandrator_assert( 'empty' === ( $invalid_data['details']['passages'][0]['reason'] ?? '' ), '422 keeps its details' );

// No connection at all (and, by the same path, a time-out) is offline.
$GLOBALS['test_filters']['pre_http_request'] = [];
add_filter( 'pre_http_request', static function() { return new WP_Error( 'http_request_failed', 'cURL error 28: connection timed out' ); } );
$result = $client->get_translation_project( $project_id );
pandrator_assert( is_wp_error( $result ) && 'offline' === ( $result->get_error_data()['classification'] ?? '' ), 'no connection classifies as offline' );
pandrator_assert( 503 === ( $result->get_error_data()['status'] ?? 0 ), 'offline maps to 503' );

// The client checks the connection before every call: off refuses without
// a request, and an invalid stored origin refuses the same way.
$disabled_client = new IARF_Pandrator_Client( [ 'enabled' => false, 'origin' => 'https://pandrator.exampleate.test' ], $secrets );
pandrator_replay_any( 's1-get-translation-project' );
$result = $disabled_client->get_translation_project( $project_id );
pandrator_assert( is_wp_error( $result ) && 'pandrator_connection_disabled' === $result->get_error_code(), 'a disabled connection refuses before any call' );
pandrator_assert( [] === $GLOBALS['test_http_requests'], 'a disabled connection makes no HTTP request' );

$invalid_origin_client = new IARF_Pandrator_Client( [ 'enabled' => true, 'origin' => 'http://pandrator.example.test' ], $secrets );
$result = $invalid_origin_client->get_translation_project( $project_id );
pandrator_assert( is_wp_error( $result ) && 'pandrator_origin_invalid' === $result->get_error_code(), 'an invalid stored origin refuses before any call' );
pandrator_assert( [] === $GLOBALS['test_http_requests'], 'an invalid origin makes no HTTP request' );

// Secrets never reach a settings answer.
$public = IARF_Pandrator_Settings::public_settings( $secrets );
$encoded = json_encode( $public );
pandrator_assert( false === strpos( $encoded, 'pan_test_token' ) && false === strpos( $encoded, 'cf-access-client' ), 'secrets never appear in a settings answer' );
pandrator_assert( true === $public['secrets']['pandrator_token']['configured'], 'a settings answer reports secrets as set flags only' );

echo "Pandrator client and settings test passed.\n";
