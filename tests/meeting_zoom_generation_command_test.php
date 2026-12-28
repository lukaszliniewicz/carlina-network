<?php

/**
 * Stateful Zoom generation-command fixture. The real LMS Zoom SDK and real
 * Meetings/Zoom services run against local WordPress, HTTP and wpdb doubles.
 * No provider or live database is contacted.
 *
 * Run with: php tests/meeting_zoom_generation_command_test.php [--case=healthy]
 */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );

$meetingZoomGenerationWorkspace = dirname( __DIR__ );
$meetingZoomGenerationRoot = getenv( 'IARF_MEETING_ZOOM_GENERATION_TEST_ROOT' );
if ( ! is_string( $meetingZoomGenerationRoot ) || '' === $meetingZoomGenerationRoot ) {
	$meetingZoomGenerationRoot = $meetingZoomGenerationWorkspace;
}
$meetingZoomGenerationRoot = realpath( $meetingZoomGenerationRoot ) ?: $meetingZoomGenerationRoot;
putenv( 'IARF_MEETING_CREATION_TEST_ROOT=' . $meetingZoomGenerationRoot );
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', rtrim( $meetingZoomGenerationRoot, '/\\' ) . DIRECTORY_SEPARATOR );

function wpautop( string $value ): string { return '<p>' . $value . '</p>'; }
function get_option( string $key, mixed $default = false ): mixed {
	$options = $GLOBALS['meeting_zoom_generation_options'] ?? [];
	return array_key_exists( $key, $options ) ? $options[ $key ] : $default;
}
function iarf_get_config_secret( string $key ): mixed {
	return 'IARF_ZOOM_CLIENT_SECRET' === $key ? 'fixture-config-secret-never-output' : '';
}
function get_transient( string $key ): mixed {
	$values = $GLOBALS['meeting_zoom_generation_transients'] ?? [];
	return $values[ $key ] ?? false;
}
function set_transient( string $key, mixed $value, int $expiration = 0 ): bool {
	$GLOBALS['meeting_zoom_generation_transients'][ $key ] = $value;
	return true;
}
function delete_transient( string $key ): bool {
	unset( $GLOBALS['meeting_zoom_generation_transients'][ $key ] );
	return true;
}
function wp_remote_post( string $url, array $args = [] ): mixed {
	return $GLOBALS['meeting_zoom_http']->request( 'POST', $url, $args );
}
function wp_remote_get( string $url, array $args = [] ): mixed {
	return $GLOBALS['meeting_zoom_http']->request( 'GET', $url, $args );
}
function wp_remote_request( string $url, array $args = [] ): mixed {
	return $GLOBALS['meeting_zoom_http']->request( strtoupper( (string) ( $args['method'] ?? 'GET' ) ), $url, $args );
}
function wp_remote_retrieve_response_code( mixed $response ): int {
	return is_array( $response ) ? (int) ( $response['response']['code'] ?? $response['status'] ?? 0 ) : 0;
}
function wp_remote_retrieve_body( mixed $response ): string {
	return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
}
function wp_remote_retrieve_header( mixed $response, string $header ): string {
	if ( ! is_array( $response ) ) return '';
	$headers = $response['headers'] ?? [];
	if ( ! is_array( $headers ) ) return '';
	foreach ( $headers as $name => $value ) {
		if ( strtolower( (string) $name ) === strtolower( $header ) ) return (string) $value;
	}
	return '';
}

require_once $meetingZoomGenerationWorkspace . '/tests/fixtures/meeting_zoom_http.php';
$meetingZoomSdkPath = $meetingZoomGenerationRoot . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php';
if ( ! is_file( $meetingZoomSdkPath ) ) {
	fwrite( STDERR, "Meeting Zoom generation fixture root is missing the LMS Zoom service.\n" );
	exit( 2 );
}
require_once $meetingZoomSdkPath;
if ( ! defined( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY' ) ) define( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY', true );
require_once $meetingZoomGenerationWorkspace . '/tests/meeting_creation_persistence_test.php';

$meetingZoomGenerationCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $meetingZoomGenerationArg ) {
	if ( str_starts_with( $meetingZoomGenerationArg, '--case=' ) ) {
		$meetingZoomGenerationCase = substr( $meetingZoomGenerationArg, 7 );
	}
}
if ( 'all' === $meetingZoomGenerationCase ) {
	$envCase = getenv( 'IARF_MEETING_ZOOM_GENERATION_CASE' );
	if ( is_string( $envCase ) && '' !== $envCase ) $meetingZoomGenerationCase = $envCase;
}

$GLOBALS['meeting_zoom_generation_assertions'] = 0;
$GLOBALS['meeting_zoom_generation_cases'] = [];

function meeting_zoom_generation_assert( bool $condition, string $message ): void {
	$GLOBALS['meeting_zoom_generation_assertions']++;
	if ( ! $condition ) throw new RuntimeException( $message );
}

function meeting_zoom_generation_reset( array $overrides = [] ): Meeting_Creation_Fixture_DB {
	meeting_creation_reset();
	$db = $GLOBALS['wpdb'];
	meeting_creation_seed_meeting( $overrides );
	$GLOBALS['meeting_zoom_http'] = new Meeting_Zoom_Fixture_HTTP();
	$GLOBALS['meeting_zoom_generation_options'] = [
		'iarf_zoom_account_id' => 'fixture-account-id',
		'iarf_zoom_client_id' => 'fixture-client-id',
	];
	$GLOBALS['meeting_zoom_generation_transients'] = [ 'iarf_zoom_access_token' => 'fixture-access-token-never-output' ];
	return $db;
}

function meeting_zoom_generation_result_summary( mixed $result ): array {
	if ( is_wp_error( $result ) ) {
		$data = $result->get_error_data();
		$data = is_array( $data ) ? $data : [];
		return [
			'kind' => 'error',
			'code' => (string) $result->get_error_code(),
			'status' => (int) ( $data['status'] ?? 0 ),
			'retryable' => $data['retryable'] ?? null,
			'reconciliation_required' => $data['reconciliation_required'] ?? false,
			'reconciliation_stage' => $data['reconciliation_stage'] ?? $data['stage'] ?? '',
			'meeting_id' => isset( $data['meeting_id'] ) ? (int) $data['meeting_id'] : null,
			'group_id' => isset( $data['group_id'] ) ? (int) $data['group_id'] : null,
			'zoom_id_sha256' => isset( $data['zoom_meeting_id'] ) ? hash( 'sha256', (string) $data['zoom_meeting_id'] ) : '',
		];
	}
	return [
		'kind' => get_debug_type( $result ),
		'response_sha256' => is_array( $result ) ? hash( 'sha256', (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) : '',
		'meeting_id' => is_array( $result ) ? (int) ( $result['id'] ?? $result['meeting_id'] ?? 0 ) : null,
		'group_id' => is_array( $result ) ? (int) ( $result['group_id'] ?? 0 ) : null,
	];
}

function meeting_zoom_generation_row_summary( object $row ): array {
	return [
		'id' => (int) ( $row->id ?? 0 ),
		'group_id' => (int) ( $row->group_id ?? 0 ),
		'title' => (string) ( $row->title ?? '' ),
		'status' => (string) ( $row->status ?? '' ),
		'start_at' => (string) ( $row->start_at ?? '' ),
		'duration_minutes' => (int) ( $row->duration_minutes ?? 0 ),
		'timezone' => (string) ( $row->timezone ?? '' ),
		'scheduling_poll_id' => (int) ( $row->scheduling_poll_id ?? 0 ),
		'scheduled_poll_option' => (string) ( $row->scheduled_poll_option ?? '' ),
		'zoom_meeting_id_sha256' => hash( 'sha256', (string) ( $row->zoom_meeting_id ?? '' ) ),
		'zoom_join_url_sha256' => hash( 'sha256', (string) ( $row->zoom_join_url ?? '' ) ),
		'zoom_start_url_sha256' => hash( 'sha256', (string) ( $row->zoom_start_url ?? '' ) ),
		'zoom_passcode_sha256' => hash( 'sha256', (string) ( $row->zoom_passcode ?? '' ) ),
		'zoom_created' => (int) ( $row->zoom_created ?? 0 ),
	];
}

function meeting_zoom_generation_http_summary( Meeting_Zoom_Fixture_HTTP $http ): array {
	$counts = [ 'POST' => 0, 'GET_list' => 0, 'GET_resource' => 0, 'PATCH' => 0 ];
	$payloads = [];
	foreach ( $http->requests as $request ) {
		$method = (string) ( $request['method'] ?? '' );
		$path = (string) ( $request['path'] ?? '' );
		if ( 'POST' === $method ) $counts['POST']++;
		elseif ( 'PATCH' === $method ) $counts['PATCH']++;
		elseif ( 'GET' === $method && str_contains( $path, '/users/' ) ) $counts['GET_list']++;
		elseif ( 'GET' === $method ) $counts['GET_resource']++;
		$body = is_array( $request['body'] ?? null ) ? $request['body'] : [];
		if ( in_array( $method, [ 'POST', 'PATCH' ], true ) ) {
			$payloads[] = [
				'method' => $method,
				'topic' => (string) ( $body['topic'] ?? '' ),
				'start_time' => (string) ( $body['start_time'] ?? '' ),
				'duration' => (int) ( $body['duration'] ?? 0 ),
				'timezone' => (string) ( $body['timezone'] ?? '' ),
				'agenda_present' => is_string( $body['agenda'] ?? null ) && '' !== $body['agenda'],
				'agenda_sha256' => is_string( $body['agenda'] ?? null ) ? hash( 'sha256', $body['agenda'] ) : '',
			];
		}
	}
	return [ 'counts' => $counts, 'write_payloads' => $payloads ];
}

function meeting_zoom_generation_measurements( Meeting_Creation_Fixture_DB $db, Meeting_Zoom_Fixture_HTTP $http ): array {
	return [
		'db_reads' => $db->read_count,
		'db_writes' => $db->write_count,
		'db_update_results' => array_map( static fn( array $update ): array => [
			'purpose' => (string) ( $update['purpose'] ?? '' ),
			'result' => $update['result'] ?? null,
			'mode' => (string) ( $update['mode'] ?? '' ),
		], $db->updates ),
		'locks' => array_map( static fn( array $call ): array => [ 'method' => $call['method'], 'mode' => $call['mode'] ], $db->lock_calls ),
		'held_locks' => array_sum( $db->locks ),
		'http' => meeting_zoom_generation_http_summary( $http )['counts'],
	];
}

function meeting_zoom_generation_record( string $name, mixed $result, Meeting_Creation_Fixture_DB $db ): void {
	$row = $db->meetings[500] ?? null;
	meeting_zoom_generation_assert( is_object( $row ), 'The canonical meeting fixture row disappeared.' );
	$GLOBALS['meeting_zoom_generation_cases'][ $name ] = [
		'observation' => [
			'result' => meeting_zoom_generation_result_summary( $result ),
			'meeting' => meeting_zoom_generation_row_summary( $row ),
			'provider' => meeting_zoom_generation_http_summary( $GLOBALS['meeting_zoom_http'] ),
		],
		'measurements' => meeting_zoom_generation_measurements( $db, $GLOBALS['meeting_zoom_http'] ),
	];
}

function meeting_zoom_generation_safe_error( WP_Error $error ): void {
	$encoded = (string) wp_json_encode( [ $error->get_error_code(), $error->get_error_message(), $error->get_error_data() ] );
	foreach ( [
		'fixture-sensitive-join', 'fixture-sensitive-start', 'fixture-sensitive-password',
		'fixture-access-token-never-output', 'fixture-config-secret-never-output',
		'private fixture', 'private fixture provider throw', 'private fixture transport fault',
		'https://zoom.example.test',
	] as $privateValue ) {
		meeting_zoom_generation_assert( false === stripos( $encoded, $privateValue ), 'A Zoom command error exposed synthetic credentials, provider data, or diagnostics.' );
	}
}

function meeting_zoom_generation_assert_saved( mixed $result, Meeting_Creation_Fixture_DB $db, string $message, bool $legacyResponse = true ): string {
	meeting_zoom_generation_assert( ! is_wp_error( $result ), $message . ' returned an error.' );
	$row = $db->meetings[500] ?? null;
	meeting_zoom_generation_assert( is_object( $row ), $message . ' lost the canonical meeting.' );
	$id = (string) ( $row->zoom_meeting_id ?? '' );
	meeting_zoom_generation_assert( '' !== $id && '0' !== $id, $message . ' did not persist a Zoom meeting ID.' );
	meeting_zoom_generation_assert( is_string( $row->zoom_join_url ?? null ) && '' !== $row->zoom_join_url, $message . ' did not persist a join URL.' );
	meeting_zoom_generation_assert( 1 === (int) ( $row->zoom_created ?? 0 ), $message . ' did not persist the generated marker.' );
	if ( $legacyResponse && is_array( $result ) ) {
		foreach ( [ 'id', 'group_id', 'zoom_meeting_id', 'zoom_join_url', 'zoom_passcode', 'zoom_created' ] as $field ) {
			meeting_zoom_generation_assert( array_key_exists( $field, $result ), $message . ' changed the legacy API response shape.' );
		}
		meeting_zoom_generation_assert( 500 === (int) $result['id'] && 42 === (int) $result['group_id'], $message . ' response scope differs from the canonical meeting.' );
		meeting_zoom_generation_assert( $id === (string) $result['zoom_meeting_id'], $message . ' response and canonical ID differ.' );
		meeting_zoom_generation_assert( (string) $row->zoom_join_url === (string) $result['zoom_join_url'], $message . ' response and canonical join URL differ.' );
		meeting_zoom_generation_assert( (string) $row->zoom_passcode === (string) $result['zoom_passcode'], $message . ' response and canonical passcode differ.' );
		meeting_zoom_generation_assert( (bool) $result['zoom_created'], $message . ' response lost the generated marker.' );
	}
	return $id;
}

function meeting_zoom_generation_assert_reconciliation( WP_Error $error, string $knownId = '' ): void {
	$data = $error->get_error_data();
	meeting_zoom_generation_assert( is_array( $data ), 'The Zoom failure omitted error context.' );
	meeting_zoom_generation_assert( true === ( $data['reconciliation_required'] ?? false ), 'The Zoom failure did not require reconciliation.' );
	meeting_zoom_generation_assert( 500 === (int) ( $data['meeting_id'] ?? 0 ) && 42 === (int) ( $data['group_id'] ?? 0 ), 'The Zoom failure omitted the meeting scope.' );
	if ( '' !== $knownId ) {
		meeting_zoom_generation_assert( $knownId === (string) ( $data['zoom_meeting_id'] ?? '' ), 'The Zoom failure omitted its known provider ID.' );
		meeting_zoom_generation_assert( false === ( $data['retryable'] ?? true ), 'A known external Zoom effect was exposed as a safe plain retry.' );
		meeting_zoom_generation_assert( 'zoom_reference' === ( $data['reconciliation_stage'] ?? $data['stage'] ?? '' ), 'The failed Zoom-reference write used the wrong reconciliation stage.' );
	}
	meeting_zoom_generation_safe_error( $error );
}

function meeting_zoom_generation_manual_params( array $overrides = [] ): array {
	return array_replace( [
		'generate_zoom' => true,
		'title' => 'Manual generated meeting',
		'start_at' => '2099-01-15 10:00:00 UTC',
		'duration_minutes' => 75,
		'timezone' => 'Europe/Warsaw',
	], $overrides );
}

function meeting_zoom_generation_worker_intent( array $overrides = [] ): array {
	$pollId = 300;
	$meetingId = 500;
	$option = '2099-05-06 14:30:00';
	$start = '2099-05-06 14:30:00';
	$call = hash( 'sha256', implode( '|', [ 'iarf-poll-completion-v1', $pollId, $meetingId, $option, $start ] ) );
	$effect = hash( 'sha256', $call . '|effect|zoom' );
	return array_replace( [
		'version' => 1,
		'poll_id' => $pollId,
		'meeting_id' => $meetingId,
		'group_id' => 42,
		'selected_option' => $option,
		'selected_start_at' => $start,
		'meeting_title' => 'Frozen poll title',
		'meeting_description' => 'Frozen description from the scheduled poll.',
		'duration_minutes' => 75,
		'timezone' => 'UTC',
		'effect_identity' => $effect,
		'actor_user_id' => 77,
	], $overrides );
}

function meeting_zoom_generation_worker( array $intentOverrides = [] ): mixed {
	$intent = meeting_zoom_generation_worker_intent( $intentOverrides );
	return ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect(
		500,
		'zoom',
		$intent,
		static fn(): bool => true
	);
}

/** Queue the strict generated Zoom-reference write fault. */
function meeting_zoom_generation_queue_primary_write_fault( Meeting_Creation_Fixture_DB $db, string $mode ): void {
	$db->faults['update:meeting'][] = $mode;
}

function meeting_zoom_generation_assert_faulted_primary_write( Meeting_Creation_Fixture_DB $db, string $mode ): void {
	$faulted = array_values( array_filter( $db->updates, static fn( array $update ): bool => $mode === ( $update['mode'] ?? '' ) ) );
	meeting_zoom_generation_assert( 1 === count( $faulted ) && 0 === ( $faulted[0]['result'] ?? null ), 'The injected primary compare-and-set fault did not hit exactly one real database write.' );
	$db->faults['update:meeting'] = [];
}

function meeting_zoom_generation_expected_provider_start( string $startAt, string $timezone ): string {
	$instant = new DateTimeImmutable( $startAt, new DateTimeZone( 'UTC' ) );
	return $instant->setTimezone( new DateTimeZone( $timezone ) )->format( 'Y-m-d\TH:i:s' );
}

function meeting_zoom_generation_seed_owned_reference( Meeting_Creation_Fixture_DB $db, string $zoomId, array $remoteOverrides = [] ): void {
	$row = $db->meetings[500];
	$row->zoom_meeting_id = $zoomId;
	$row->zoom_join_url = 'https://zoom.example.test/join/fixture-sensitive-join';
	$row->zoom_start_url = 'https://zoom.example.test/start/fixture-sensitive-start';
	$row->zoom_passcode = 'fixture-sensitive-password';
	$row->zoom_created = 1;
	$GLOBALS['meeting_zoom_http']->meetings[$zoomId] = array_replace( [
		'id' => $zoomId,
		'agenda' => '',
		'topic' => (string) $row->title,
		'start_time' => meeting_zoom_generation_expected_provider_start( (string) $row->start_at, (string) $row->timezone ),
		'duration' => (int) $row->duration_minutes,
		'timezone' => (string) $row->timezone,
		'join_url' => 'https://zoom.example.test/join/fixture-sensitive-join',
		'start_url' => 'https://zoom.example.test/start/fixture-sensitive-start',
		'password' => 'fixture-sensitive-password',
		'status' => 'waiting',
	], $remoteOverrides );
}

function meeting_zoom_generation_patch_count( Meeting_Zoom_Fixture_HTTP $http ): int {
	return count( array_filter( $http->requests, static fn( array $request ): bool => 'PATCH' === ( $request['method'] ?? '' ) ) );
}

function meeting_zoom_generation_secondary_effect_counts(): array {
	$effects = $GLOBALS['meeting_creation_effects'] ?? [];
	$counts = [];
	foreach ( [ 'activity_attempts', 'activity_adds', 'activity_saves', 'mention_scans', 'notifications', 'calendar_calls', 'hooks', 'index_sync', 'cache_deletes' ] as $key ) {
		$counts[$key] = is_array( $effects[$key] ?? null ) ? count( $effects[$key] ) : 0;
	}
	return $counts;
}

function meeting_zoom_generation_assert_metadata_reconciliation( WP_Error $error, string $zoomId ): void {
	$data = $error->get_error_data();
	meeting_zoom_generation_assert( is_array( $data ) && true === ( $data['reconciliation_required'] ?? false ), 'The Zoom metadata failure omitted reconciliation context.' );
	meeting_zoom_generation_assert( 500 === (int) ( $data['meeting_id'] ?? 0 ) && 42 === (int) ( $data['group_id'] ?? 0 ), 'The Zoom metadata failure omitted its canonical meeting scope.' );
	meeting_zoom_generation_assert( $zoomId === (string) ( $data['zoom_meeting_id'] ?? '' ), 'The Zoom metadata failure omitted its known provider ID.' );
	meeting_zoom_generation_assert( false === ( $data['retryable'] ?? true ), 'The uncertain Zoom metadata result was exposed as a plain retry.' );
	meeting_zoom_generation_safe_error( $error );
}

function meeting_zoom_generation_run_healthy(): void {
	$scenarios = [ 'manual', 'legacy' ];
	foreach ( $scenarios as $scenario ) {
		$db = meeting_zoom_generation_reset();
		$service = new IARF_Meetings_Service();
		if ( 'manual' === $scenario ) {
			$params = meeting_zoom_generation_manual_params();
			$result = $service->update_meeting( 42, 500, $params );
			$expectedTitle = $params['title'];
			$expectedStart = meeting_zoom_generation_expected_provider_start( $params['start_at'], $params['timezone'] );
			$expectedDuration = $params['duration_minutes'];
			$expectedTimezone = $params['timezone'];
		} else {
			$params = [];
			$result = $service->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] );
			$expectedTitle = 'Seed meeting';
			$expectedStart = meeting_zoom_generation_expected_provider_start( '2099-01-15 10:00:00', 'Europe/Warsaw' );
			$expectedDuration = 75;
			$expectedTimezone = 'Europe/Warsaw';
		}
		$zoomId = meeting_zoom_generation_assert_saved( $result, $db, 'Healthy ' . $scenario . ' generation' );
		$http = $GLOBALS['meeting_zoom_http'];
		$provider = meeting_zoom_generation_http_summary( $http );
		$posts = array_values( array_filter( $http->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) );
		meeting_zoom_generation_assert( 1 === count( $posts ), 'Healthy ' . $scenario . ' generation did not make exactly one provider create.' );
		$body = $posts[0]['body'] ?? [];
		meeting_zoom_generation_assert( $expectedTitle === (string) ( $body['topic'] ?? '' ), 'Healthy ' . $scenario . ' provider title differed from the requested meeting title.' );
		meeting_zoom_generation_assert( $expectedStart === (string) ( $body['start_time'] ?? '' ), 'Healthy ' . $scenario . ' provider start differed from the UTC/timezone projection.' );
		meeting_zoom_generation_assert( $expectedDuration === (int) ( $body['duration'] ?? 0 ) && $expectedTimezone === (string) ( $body['timezone'] ?? '' ), 'Healthy ' . $scenario . ' provider duration/timezone differed from the meeting.' );
		meeting_zoom_generation_assert( $zoomId === (string) $db->meetings[500]->zoom_meeting_id, 'Healthy ' . $scenario . ' lost the committed provider ID.' );
		meeting_zoom_generation_record( 'healthy_' . $scenario, $result, $db );
	}

	// A user-supplied join-only link is not an owned generated Zoom reference.
	// Explicit manual generation must retain that supported legacy path.
	$db = meeting_zoom_generation_reset( [
		'zoom_join_url' => 'https://custom.example.test/join/legacy-user-link',
		'zoom_created' => 0,
	] );
	$params = meeting_zoom_generation_manual_params();
	$result = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, $params );
	$joinOnlyId = meeting_zoom_generation_assert_saved( $result, $db, 'Manual join-only generation' );
	$joinOnlyPosts = array_values( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) );
	meeting_zoom_generation_assert( 1 === count( $joinOnlyPosts ), 'Manual generation did not replace a join-only link with an owned Zoom resource.' );
	meeting_zoom_generation_record( 'healthy_manual_join_only', $result, $db );

	// Preserve the legacy public SDK behavior for an empty key: each call is a
	// distinct create because the endpoint double deliberately does not dedupe.
	meeting_zoom_generation_reset();
	$sdk = new IARF_LMS_Zoom_Service();
	$legacyOne = $sdk->create_meeting( 'Legacy empty-key control', '2099-01-15 10:00:00', 60, 'UTC', '' );
	$legacyTwo = $sdk->create_meeting( 'Legacy empty-key control', '2099-01-15 10:00:00', 60, 'UTC', '' );
	meeting_zoom_generation_assert( is_array( $legacyOne ) && is_array( $legacyTwo ), 'The legacy empty-key SDK control failed.' );
	meeting_zoom_generation_assert( (string) $legacyOne['id'] !== (string) $legacyTwo['id'], 'The HTTP fixture unexpectedly deduplicated empty-key POSTs.' );
	meeting_zoom_generation_assert( 2 === count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The legacy empty-key control did not make two POSTs.' );
	$GLOBALS['meeting_zoom_generation_cases']['legacy_empty_key'] = [
		'observation' => [ 'different_ids' => true ],
		'measurements' => meeting_zoom_generation_measurements( $GLOBALS['wpdb'], $GLOBALS['meeting_zoom_http'] ),
	];

	// The new outcome API is candidate-only. Do not make the frozen baseline
	// fail on a missing method; the public facade retry case is the semantic RED.
	meeting_zoom_generation_reset();
	$sdk = new IARF_LMS_Zoom_Service();
	if ( method_exists( $sdk, 'create_meeting_with_outcome' ) ) {
		$key = hash( 'sha256', 'meeting-zoom-outcome-fixture' );
		$outcomeOne = $sdk->create_meeting_with_outcome( 'Outcome fixture', '2099-01-15 10:00:00', 60, 'UTC', $key );
		$outcomeTwo = $sdk->create_meeting_with_outcome( 'Outcome fixture', '2099-01-15 10:00:00', 60, 'UTC', $key );
		meeting_zoom_generation_assert( is_array( $outcomeOne ) && is_array( $outcomeOne['meeting'] ?? null ) && true === ( $outcomeOne['created'] ?? null ), 'The first SDK outcome did not identify a fresh create.' );
		meeting_zoom_generation_assert( is_array( $outcomeTwo ) && is_array( $outcomeTwo['meeting'] ?? null ) && false === ( $outcomeTwo['created'] ?? null ), 'The repeated SDK outcome did not identify marker adoption.' );
		meeting_zoom_generation_assert( (string) $outcomeOne['meeting']['id'] === (string) $outcomeTwo['meeting']['id'], 'The SDK outcome retry returned another provider ID.' );
		meeting_zoom_generation_assert( 1 === count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The SDK outcome replay issued another POST.' );
		$GLOBALS['meeting_zoom_generation_cases']['sdk_create_outcome'] = [
			'observation' => [ 'created_first' => true, 'created_replay' => false, 'id_sha256' => hash( 'sha256', (string) $outcomeOne['meeting']['id'] ) ],
			'measurements' => meeting_zoom_generation_measurements( $GLOBALS['wpdb'], $GLOBALS['meeting_zoom_http'] ),
		];
	} else {
		$GLOBALS['meeting_zoom_generation_cases']['sdk_create_outcome'] = [ 'available' => false ];
	}
}

function meeting_zoom_generation_run_retry(): void {
	// A committed POST followed by a dropped compare-and-set must converge on
	// that provider resource on the next public manual request.
	$db = meeting_zoom_generation_reset();
	$params = meeting_zoom_generation_manual_params( [ 'title' => 'Requested title after retry' ] );
	meeting_zoom_generation_queue_primary_write_fault( $db, 'zero_drop' );
	$service = new IARF_Meetings_Service();
	$first = $service->update_meeting( 42, 500, $params );
	meeting_zoom_generation_assert_faulted_primary_write( $db, 'zero_drop' );
	meeting_zoom_generation_assert( is_wp_error( $first ), 'A dropped Zoom-reference write was reported as successful.' );
	$remoteId = (string) array_key_first( $GLOBALS['meeting_zoom_http']->meetings );
	meeting_zoom_generation_assert_reconciliation( $first, $remoteId );
	meeting_zoom_generation_assert( '' === (string) $db->meetings[500]->zoom_meeting_id, 'The dropped reference write changed canonical Zoom state.' );
	meeting_zoom_generation_assert( 1 === count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The first attempt did not create exactly one remote Zoom resource.' );
	meeting_zoom_generation_assert( '' !== $remoteId, 'The fake provider did not retain the first create.' );
	// Simulate stale remote metadata after the failed local save. Reconciliation
	// must restore the requested immutable projection without another POST.
	$GLOBALS['meeting_zoom_http']->meetings[ $remoteId ]['topic'] = 'Stale title from the failed attempt';
	$GLOBALS['meeting_zoom_http']->meetings[ $remoteId ]['start_time'] = '2099-01-16T00:00:00';
	$GLOBALS['meeting_zoom_http']->meetings[ $remoteId ]['duration'] = 15;
	$GLOBALS['meeting_zoom_http']->meetings[ $remoteId ]['timezone'] = 'UTC';
	$second = $service->update_meeting( 42, 500, $params );
	$storedId = meeting_zoom_generation_assert_saved( $second, $db, 'Zoom-reference retry' );
	meeting_zoom_generation_assert( $remoteId === $storedId, 'The retry adopted a different provider meeting; observed remote POST count ' . count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ) . '.' );
	$remote = $GLOBALS['meeting_zoom_http']->meetings[ $remoteId ];
	meeting_zoom_generation_assert( $params['title'] === (string) ( $remote['topic'] ?? '' ), 'The retry did not restore provider title metadata.' );
	meeting_zoom_generation_assert( meeting_zoom_generation_expected_provider_start( $params['start_at'], $params['timezone'] ) === (string) ( $remote['start_time'] ?? '' ), 'The retry did not restore provider start metadata.' );
	meeting_zoom_generation_assert( (int) $params['duration_minutes'] === (int) ( $remote['duration'] ?? 0 ) && $params['timezone'] === (string) ( $remote['timezone'] ?? '' ), 'The retry did not restore provider duration/timezone metadata.' );
	meeting_zoom_generation_assert( 1 === count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The same request created more than one provider resource.' );
	meeting_zoom_generation_assert( 1 <= count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'PATCH' === ( $request['method'] ?? '' ) ) ), 'The adoption retry did not apply requested provider metadata.' );
	meeting_zoom_generation_record( 'retry_zero_reference_write', $second, $db );

	// A recovered marker is insufficient when its metadata PATCH is uncertain.
	// Preserve the known ID, stop persistence, then converge without another POST.
	$db = meeting_zoom_generation_reset();
	$service = new IARF_Meetings_Service();
	$params = meeting_zoom_generation_manual_params();
	meeting_zoom_generation_queue_primary_write_fault( $db, 'zero_drop' );
	$first = $service->update_meeting( 42, 500, $params );
	meeting_zoom_generation_assert_faulted_primary_write( $db, 'zero_drop' );
	meeting_zoom_generation_assert( is_wp_error( $first ), 'The recovery-PATCH control did not retain a failed primary save.' );
	$http = $GLOBALS['meeting_zoom_http'];
	$remoteId = (string) array_key_first( $http->meetings );
	$http->plan( 'PATCH', [ 'mode' => 'throw', 'message' => 'Private fixture recovery PATCH transport fault.' ] );
	$patchFailure = $service->update_meeting( 42, 500, $params );
	meeting_zoom_generation_assert( is_wp_error( $patchFailure ), 'An uncertain recovery PATCH persisted a reference as success.' );
	$context = $patchFailure->get_error_data();
	meeting_zoom_generation_assert( is_array( $context ) && $remoteId === (string) ( $context['zoom_meeting_id'] ?? '' ) && false === ( $context['retryable'] ?? true ) && 'zoom_provider' === ( $context['reconciliation_stage'] ?? '' ), 'An uncertain recovery PATCH lost its known provider context.' );
	meeting_zoom_generation_safe_error( $patchFailure );
	meeting_zoom_generation_assert( '' === (string) $db->meetings[500]->zoom_meeting_id, 'The recovery PATCH failure wrote a local reference.' );
	$third = $service->update_meeting( 42, 500, $params );
	meeting_zoom_generation_assert( $remoteId === meeting_zoom_generation_assert_saved( $third, $db, 'Recovery after uncertain PATCH' ), 'The recovery PATCH retry adopted another meeting.' );
	meeting_zoom_generation_assert( 1 === meeting_zoom_generation_http_summary( $http )['counts']['POST'], 'The recovery PATCH retry issued another provider POST.' );
	meeting_zoom_generation_record( 'retry_uncertain_recovery_patch', $third, $db );

	// HTTP applies the POST before each injected ambiguous response. A second
	// public request must recover by marker and preserve the one remote ID.
	foreach ( [ 'transport', 'throw', 'malformed' ] as $fault ) {
		$db = meeting_zoom_generation_reset();
		$params = meeting_zoom_generation_manual_params( [ 'title' => 'Recovered ' . $fault . ' create' ] );
		$http = $GLOBALS['meeting_zoom_http'];
		if ( 'transport' === $fault ) {
			$http->plan( 'POST', [ 'mode' => 'wp_error', 'error' => new WP_Error( 'fixture_transport', 'Private fixture transport fault.' ) ] );
		} elseif ( 'throw' === $fault ) {
			$http->plan( 'POST', [ 'mode' => 'throw', 'message' => 'Private fixture provider throw.' ] );
		} else {
			$http->plan( 'POST', [ 'response' => meeting_zoom_http_response( 201, [ 'malformed' => true ] ) ] );
		}
		$service = new IARF_Meetings_Service();
		$first = $service->update_meeting( 42, 500, $params );
		$remoteIds = array_keys( $http->meetings );
		meeting_zoom_generation_assert( 1 === count( $remoteIds ), 'An ambiguous ' . $fault . ' response did not retain exactly one provider effect.' );
		if ( is_wp_error( $first ) ) meeting_zoom_generation_safe_error( $first );
		else meeting_zoom_generation_assert_saved( $first, $db, 'Recovered ' . $fault . ' first attempt' );
		$second = is_wp_error( $first ) ? $service->update_meeting( 42, 500, $params ) : $first;
		$storedId = meeting_zoom_generation_assert_saved( $second, $db, 'Recovered ' . $fault . ' retry' );
		meeting_zoom_generation_assert( (string) $remoteIds[0] === $storedId, 'The ' . $fault . ' retry did not adopt the retained remote resource.' );
		meeting_zoom_generation_assert( 1 === count( array_filter( $http->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The ' . $fault . ' retry issued a duplicate provider POST.' );
		meeting_zoom_generation_record( 'retry_' . $fault, $second, $db );
	}

	// The manual generated command and a scheduled-poll worker derive the same
	// effect marker. The worker's immutable title must win after adopting it.
	$db = meeting_zoom_generation_reset( [
		'title' => 'Frozen poll title',
		'start_at' => '2099-05-06 14:30:00',
		'timezone' => 'UTC',
		'duration_minutes' => 75,
		'scheduling_poll_id' => 300,
		'scheduled_poll_option' => '2099-05-06 14:30:00',
	] );
	meeting_zoom_generation_queue_primary_write_fault( $db, 'zero_drop' );
	$service = new IARF_Meetings_Service();
	$failedManual = $service->update_meeting( 42, 500, meeting_zoom_generation_manual_params( [ 'title' => 'Uncommitted manual title', 'start_at' => '2099-05-06 14:30:00 UTC', 'timezone' => 'UTC', 'duration_minutes' => 75 ] ) );
	meeting_zoom_generation_assert_faulted_primary_write( $db, 'zero_drop' );
	meeting_zoom_generation_assert( is_wp_error( $failedManual ), 'The poll-linked manual command did not expose its dropped reference write.' );
	$providerId = (string) array_key_first( $GLOBALS['meeting_zoom_http']->meetings );
	meeting_zoom_generation_assert( '' !== $providerId, 'The poll-linked manual command did not retain a provider create.' );
	$GLOBALS['meeting_zoom_http']->meetings[ $providerId ]['topic'] = 'Stale metadata after failed primary save';
	$worker = meeting_zoom_generation_worker();
	$storedId = meeting_zoom_generation_assert_saved( $worker, $db, 'Poll worker adoption after a manual failed write', false );
	meeting_zoom_generation_assert( is_array( $worker ) && 'complete' === ( $worker['status'] ?? '' ), 'The Zoom worker returned an unexpected completion result.' );
	meeting_zoom_generation_assert( $providerId === $storedId, 'The worker did not adopt the manual attempt provider ID.' );
	meeting_zoom_generation_assert( 'Frozen poll title' === (string) $GLOBALS['meeting_zoom_http']->meetings[ $providerId ]['topic'], 'The worker did not restore its immutable meeting title.' );
	meeting_zoom_generation_assert( 1 === count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The mixed manual/worker path created more than one Zoom resource.' );
	meeting_zoom_generation_record( 'retry_poll_worker_adoption', $worker, $db );
}

function meeting_zoom_generation_run_stale(): void {
	$mutations = [
		'title' => static function( object $row ): void { $row->title = 'Concurrent title winner'; },
		'start_at' => static function( object $row ): void { $row->start_at = '2099-05-07 14:30:00'; },
		'duration_minutes' => static function( object $row ): void { $row->duration_minutes = 120; },
		'timezone' => static function( object $row ): void { $row->timezone = 'America/New_York'; },
		'group_id' => static function( object $row ): void { $row->group_id = 43; },
		'scheduled_poll_option' => static function( object $row ): void { $row->scheduled_poll_option = '2099-05-06 15:00:00'; },
	];
	foreach ( $mutations as $field => $mutate ) {
		$db = meeting_zoom_generation_reset( [
			'title' => 'Frozen poll title',
			'start_at' => '2099-05-06 14:30:00',
			'timezone' => 'UTC',
			'duration_minutes' => 75,
			'scheduling_poll_id' => 300,
			'scheduled_poll_option' => '2099-05-06 14:30:00',
		] );
		$db->after_lock = static function( Meeting_Creation_Fixture_DB $lockedDb ) use ( $mutate ): bool {
			$mutate( $lockedDb->meetings[500] );
			return true;
		};
		$result = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, meeting_zoom_generation_manual_params() );
		meeting_zoom_generation_assert( is_wp_error( $result ), 'The manual Zoom command ignored a stale ' . $field . ' snapshot.' );
		meeting_zoom_generation_safe_error( $result );
		meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests, 'The stale ' . $field . ' snapshot reached the provider.' );
		meeting_zoom_generation_assert( 0 === $db->write_count, 'The stale ' . $field . ' snapshot wrote meeting state.' );
		meeting_zoom_generation_assert( '' === (string) $db->meetings[500]->zoom_meeting_id, 'The stale ' . $field . ' snapshot overwrote the Zoom pointer.' );
		meeting_zoom_generation_record( 'stale_' . $field, $result, $db );
	}

	// Mutate one guarded date value after the POST but before the local CAS. The
	// provider effect is retained, while the concurrent SQL winner is preserved.
	$db = meeting_zoom_generation_reset();
	$http = $GLOBALS['meeting_zoom_http'];
	$http->after_request = static function( string $method, string $path, array $body, Meeting_Zoom_Fixture_HTTP $_http ) use ( $db ): void {
		if ( 'POST' === $method ) $db->meetings[500]->start_at = '2099-01-16 10:00:00';
	};
	$params = meeting_zoom_generation_manual_params( [ 'title' => 'Post-race requested title' ] );
	$result = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, $params );
	meeting_zoom_generation_assert( is_wp_error( $result ), 'A post-provider primary race was reported as a completed update.' );
	meeting_zoom_generation_assert_reconciliation( $result, (string) array_key_first( $http->meetings ) );
	meeting_zoom_generation_assert( '2099-01-16 10:00:00' === (string) $db->meetings[500]->start_at, 'The post-provider SQL race overwrote the concurrent meeting date.' );
	meeting_zoom_generation_assert( '' === (string) $db->meetings[500]->zoom_meeting_id, 'The failed post-race CAS partially wrote the provider pointer.' );
	meeting_zoom_generation_assert( 1 === count( array_filter( $http->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The post-provider race did not retain exactly one external create.' );
	meeting_zoom_generation_record( 'stale_post_provider_start_race', $result, $db );

	// The title is not part of this request. Guard the provider snapshot anyway;
	// a same-second editor must not be overwritten by an unchanged title in SET.
	$db = meeting_zoom_generation_reset();
	$http = $GLOBALS['meeting_zoom_http'];
	$http->after_request = static function( string $method, string $path, array $body, Meeting_Zoom_Fixture_HTTP $_http ) use ( $db ): void {
		if ( 'POST' === $method ) $db->meetings[500]->title = 'Concurrent unrequested title winner';
	};
	$result = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'generate_zoom' => true ] );
	meeting_zoom_generation_assert( is_wp_error( $result ), 'An unrequested post-provider title race was reported as success.' );
	meeting_zoom_generation_assert_reconciliation( $result, (string) array_key_first( $http->meetings ) );
	meeting_zoom_generation_assert( 'Concurrent unrequested title winner' === $db->meetings[500]->title && '' === $db->meetings[500]->zoom_meeting_id, 'The semantic CAS did not preserve the title winner and absent reference.' );
	meeting_zoom_generation_record( 'stale_post_provider_unrequested_title', $result, $db );
}

/** Proxy one successful RELEASE_LOCK then discard its acknowledgement. */
final class Meeting_Zoom_Generation_Lost_Release_DB {
	public function __construct( private Meeting_Creation_Fixture_DB $inner ) {}
	public function __get( string $name ): mixed { return $this->inner->{$name}; }
	public function __set( string $name, mixed $value ): void { $this->inner->{$name} = $value; }
	public function __call( string $name, array $arguments ): mixed {
		if ( 'get_var' === $name && isset( $arguments[0] ) && str_contains( strtoupper( (string) $arguments[0] ), 'RELEASE_LOCK' ) ) {
			$this->inner->get_var( $arguments[0] );
			return null;
		}
		return $this->inner->{$name}( ...$arguments );
	}
}

function meeting_zoom_generation_run_locks(): void {
	$db = meeting_zoom_generation_reset();
	$db->lock_modes[] = 'busy';
	$result = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, meeting_zoom_generation_manual_params() );
	meeting_zoom_generation_assert( is_wp_error( $result ), 'A busy Zoom lock did not stop the manual command.' );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests && 0 === $db->write_count, 'A busy Zoom lock reached the provider or wrote the meeting.' );
	meeting_zoom_generation_assert( [] === $db->locks, 'A failed lock acquisition changed lock ownership.' );
	meeting_zoom_generation_record( 'locks_busy', $result, $db );

	$db = meeting_zoom_generation_reset( [
		'title' => 'Frozen poll title',
		'start_at' => '2099-05-06 14:30:00',
		'timezone' => 'UTC',
		'duration_minutes' => 75,
		'scheduling_poll_id' => 300,
		'scheduled_poll_option' => '2099-05-06 14:30:00',
	] );
	$db->lock_modes[] = 'busy';
	$workerBusy = meeting_zoom_generation_worker();
	meeting_zoom_generation_assert( is_wp_error( $workerBusy ), 'A busy Zoom lock did not stop the worker command.' );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests && 0 === $db->write_count, 'A worker busy lock reached the provider or wrote the meeting.' );
	meeting_zoom_generation_assert( [] === $db->locks, 'A worker lock-busy result changed lock ownership.' );
	meeting_zoom_generation_record( 'locks_worker_busy', $workerBusy, $db );

	// Simulate another owner completing the generated pointer while this command
	// waits for its lock. The current read adopts it; a changed requested title
	// is synchronized with PATCH and never triggers another POST.
	$db = meeting_zoom_generation_reset();
	$http = $GLOBALS['meeting_zoom_http'];
	$existingId = '9400000999';
	$http->meetings[ $existingId ] = [
		'id' => $existingId,
		'agenda' => '',
		'topic' => 'Before lock title',
		'start_time' => '2099-01-15T11:00:00',
		'duration' => 75,
		'timezone' => 'Europe/Warsaw',
		'join_url' => 'https://zoom.example.test/join/fixture-sensitive-join',
		'start_url' => 'https://zoom.example.test/start/fixture-sensitive-start',
		'password' => 'fixture-sensitive-password',
		'status' => 'waiting',
	];
	$db->after_lock = static function( Meeting_Creation_Fixture_DB $lockedDb ) use ( $existingId ): bool {
		$lockedDb->meetings[500]->zoom_meeting_id = $existingId;
		$lockedDb->meetings[500]->zoom_join_url = 'https://zoom.example.test/join/fixture-sensitive-join';
		$lockedDb->meetings[500]->zoom_start_url = 'https://zoom.example.test/start/fixture-sensitive-start';
		$lockedDb->meetings[500]->zoom_passcode = 'fixture-sensitive-password';
		$lockedDb->meetings[500]->zoom_created = 1;
		return true;
	};
	$params = meeting_zoom_generation_manual_params( [ 'title' => 'Title after lock' ] );
	$adopted = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, $params );
	meeting_zoom_generation_assert( ! is_wp_error( $adopted ), 'The current complete Zoom pointer was not adopted after lock acquisition.' );
	meeting_zoom_generation_assert( $existingId === (string) $db->meetings[500]->zoom_meeting_id, 'The after-lock winner pointer was overwritten.' );
	meeting_zoom_generation_assert( 0 === count( array_filter( $http->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The after-lock adoption created another provider meeting.' );
	meeting_zoom_generation_assert( 1 === count( array_filter( $http->requests, static fn( array $request ): bool => 'PATCH' === ( $request['method'] ?? '' ) ) ), 'The after-lock adoption did not update changed provider metadata.' );
	meeting_zoom_generation_assert( 'Title after lock' === (string) ( $http->meetings[ $existingId ]['topic'] ?? '' ), 'The after-lock adoption did not synchronize the changed title.' );
	meeting_zoom_generation_record( 'locks_adopt_after_lock', $adopted, $db );

	foreach ( [ 'incomplete' => [ 'zoom_meeting_id' => '9400000998', 'zoom_join_url' => '', 'zoom_created' => 0 ], 'external' => [ 'zoom_meeting_id' => '9400000997', 'zoom_join_url' => 'https://zoom.example.test/join/fixture-sensitive-join', 'zoom_created' => 0 ] ] as $case => $pointer ) {
		$db = meeting_zoom_generation_reset();
		$beforeHttp = $GLOBALS['meeting_zoom_http'];
		$db->after_lock = static function( Meeting_Creation_Fixture_DB $lockedDb ) use ( $pointer ): bool {
			foreach ( $pointer as $field => $value ) $lockedDb->meetings[500]->{$field} = $value;
			return true;
		};
		$failure = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, meeting_zoom_generation_manual_params() );
		meeting_zoom_generation_assert( is_wp_error( $failure ), 'An ' . $case . ' after-lock Zoom pointer was accepted.' );
		meeting_zoom_generation_safe_error( $failure );
		meeting_zoom_generation_assert( [] === $beforeHttp->requests, 'An ' . $case . ' after-lock pointer reached the provider.' );
		meeting_zoom_generation_assert( (string) $pointer['zoom_meeting_id'] === (string) $db->meetings[500]->zoom_meeting_id, 'An ' . $case . ' pointer was overwritten.' );
		meeting_zoom_generation_record( 'locks_' . $case . '_pointer', $failure, $db );
	}

	// A connection loses the successful release acknowledgement after the
	// provider effect and local save. The fake applies the release then drops the
	// return value, leaving no lock owner behind.
	$db = meeting_zoom_generation_reset();
	$GLOBALS['wpdb'] = new Meeting_Zoom_Generation_Lost_Release_DB( $db );
	$db->release_modes[] = 'success';
	$failure = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, meeting_zoom_generation_manual_params() );
	meeting_zoom_generation_assert( is_wp_error( $failure ), 'A lost lock-release acknowledgement was reported as clean success.' );
	$data = $failure->get_error_data();
	meeting_zoom_generation_assert( is_array( $data ) && true === ( $data['resource_lock_release_failed'] ?? false ) && true === ( $data['reconciliation_required'] ?? false ), 'The lost release error omitted reconciliation flags.' );
	meeting_zoom_generation_assert( 500 === (int) ( $data['meeting_id'] ?? 0 ) && 42 === (int) ( $data['group_id'] ?? 0 ) && ! empty( $data['zoom_meeting_id'] ), 'The lost release error omitted known Zoom scope/ID.' );
	meeting_zoom_generation_assert( false === ( $data['retryable'] ?? true ) && 'zoom_lock' === ( $data['reconciliation_stage'] ?? $data['stage'] ?? '' ), 'The lost release error did not use the non-retryable Zoom lock reconciliation stage.' );
	meeting_zoom_generation_safe_error( $failure );
	meeting_zoom_generation_assert( ! empty( $db->meetings[500]->zoom_meeting_id ), 'The successful local Zoom reference was lost after the release acknowledgement fault.' );
	meeting_zoom_generation_assert( [] === $db->locks, 'The simulated lost release left the database lock held.' );
	meeting_zoom_generation_assert( 1 === count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The release fault did not follow exactly one provider create.' );
	meeting_zoom_generation_record( 'locks_release_ack_lost', $failure, $db );

	// A definite pre-provider past-date failure is a warning when release works,
	// but the lock-release failure must prevent the legacy callback from turning
	// that WP_Error into warning-success and continuing its scheduled hook.
	$db = meeting_zoom_generation_reset( [ 'start_at' => '2000-01-01 10:00:00' ] );
	$warning = ( new IARF_Meetings_Service() )->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] );
	meeting_zoom_generation_assert( is_array( $warning ) && isset( $warning['warnings'][0]['code'] ) && 'past_zoom' === $warning['warnings'][0]['code'], 'The normal past-date control lost its legacy Zoom warning.' );
	meeting_zoom_generation_assert( 1 === count( array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => 'iarf_group_meeting_changed' === ( $hook['hook'] ?? '' ) ) ), 'The normal past-date warning did not finish the scheduled callback.' );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests, 'The past-date warning reached the provider.' );
	meeting_zoom_generation_record( 'locks_past_zoom_warning', $warning, $db );

	$db = meeting_zoom_generation_reset( [ 'start_at' => '2000-01-01 10:00:00' ] );
	$db->release_modes[] = 'throw';
	$releaseFailure = ( new IARF_Meetings_Service() )->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] );
	meeting_zoom_generation_assert( is_wp_error( $releaseFailure ), 'A past-date callback became warning-success when the Zoom lock release failed.' );
	$releaseData = $releaseFailure->get_error_data();
	meeting_zoom_generation_assert( is_array( $releaseData ) && 'past_zoom' === $releaseFailure->get_error_code(), 'The release failure did not preserve the original provider cause.' );
	meeting_zoom_generation_assert( true === ( $releaseData['resource_lock_release_failed'] ?? false ) && true === ( $releaseData['reconciliation_required'] ?? false ), 'The release-failed callback omitted lock reconciliation flags.' );
	meeting_zoom_generation_assert( empty( $releaseData['zoom_optional_warning'] ), 'The release-failed callback retained the optional-warning success flag.' );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests, 'A release-failed past-date control reached the provider.' );
	meeting_zoom_generation_assert( [] === array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => 'iarf_group_meeting_changed' === ( $hook['hook'] ?? '' ) ), 'A release-failed callback continued into the scheduled hook.' );
	meeting_zoom_generation_safe_error( $releaseFailure );
	meeting_zoom_generation_record( 'locks_past_zoom_release_failure', $releaseFailure, $db );
}

function meeting_zoom_generation_run_identity(): void {
	$expectedCall = hash( 'sha256', implode( '|', [ 'iarf-poll-completion-v1', 300, 500, '2099-05-06 14:30:00', '2099-05-06 14:30:00' ] ) );
	$expectedEffect = hash( 'sha256', $expectedCall . '|effect|zoom' );
	$GLOBALS['meeting_zoom_generation_cases']['identity']['expected'] = [ 'call_sha256' => $expectedCall, 'zoom_sha256' => $expectedEffect ];
	if ( ! class_exists( 'IARF_Meeting_Effect_Identity', false ) ) {
		$GLOBALS['meeting_zoom_generation_cases']['identity']['identity_owner_available'] = false;
		return;
	}
	meeting_zoom_generation_assert( $expectedCall === IARF_Meeting_Effect_Identity::called_poll( 300, 500, '2099-05-06 14:30:00', '2099-05-06 14:30:00' ), 'The called-poll identity changed from the established formula.' );
	meeting_zoom_generation_assert( $expectedEffect === IARF_Meeting_Effect_Identity::effect( $expectedCall, 'zoom' ), 'The Zoom effect identity changed from the established formula.' );
	$linked = (object) [ 'id' => 500, 'group_id' => 42, 'start_at' => '2099-05-06 14:30:00', 'scheduling_poll_id' => 300, 'scheduled_poll_option' => '2099-05-06 14:30:00' ];
	$sameInstant = clone $linked;
	$sameInstant->start_at = '2099-05-06T14:30:00Z';
	meeting_zoom_generation_assert( $expectedEffect === IARF_Meeting_Effect_Identity::zoom_for_meeting( $linked, 'site-fixture' ), 'Linked-meeting Zoom identity did not use the old poll effect bytes.' );
	meeting_zoom_generation_assert( IARF_Meeting_Effect_Identity::zoom_for_meeting( $linked, 'site-fixture' ) === IARF_Meeting_Effect_Identity::zoom_for_meeting( $sameInstant, 'site-fixture' ), 'Equivalent UTC start formats produced different Zoom identities.' );
	$unlinked = clone $linked;
	$unlinked->scheduling_poll_id = 0;
	$unlinked->scheduled_poll_option = '';
	$siteA = IARF_Meeting_Effect_Identity::zoom_for_meeting( $unlinked, 'https://network.example.test|wp_' );
	$siteB = IARF_Meeting_Effect_Identity::zoom_for_meeting( $unlinked, 'https://other.example.test|wp_' );
	$otherGroup = clone $unlinked;
	$otherGroup->group_id = 43;
	$groupB = IARF_Meeting_Effect_Identity::zoom_for_meeting( $otherGroup, 'https://network.example.test|wp_' );
	$otherDate = clone $unlinked;
	$otherDate->start_at = '2099-05-07 14:30:00';
	$dateB = IARF_Meeting_Effect_Identity::zoom_for_meeting( $otherDate, 'https://network.example.test|wp_' );
	foreach ( [ $siteA, $siteB, $groupB, $dateB ] as $identity ) meeting_zoom_generation_assert( is_string( $identity ) && 64 === strlen( $identity ), 'An unlinked meeting identity was malformed.' );
	meeting_zoom_generation_assert( count( array_unique( [ $siteA, $siteB, $groupB, $dateB ] ) ) === 4, 'Site, group, or date changes reused an unlinked Zoom identity.' );
	$GLOBALS['meeting_zoom_generation_cases']['identity']['identity_owner_available'] = true;
	$GLOBALS['meeting_zoom_generation_cases']['identity']['variants'] = array_map( static fn( string $identity ): string => hash( 'sha256', $identity ), [ $siteA, $siteB, $groupB, $dateB ] );

	if ( class_exists( 'IARF_Meeting_Zoom_Service', false ) ) {
		$db = meeting_zoom_generation_reset();
		$invalidKey = ( new IARF_Meeting_Zoom_Service() )->create_for_command(
			'Empty identity must not create',
			'2099-01-15 10:00:00',
			60,
			'UTC',
			''
		);
		meeting_zoom_generation_assert( is_wp_error( $invalidKey ), 'The command adapter accepted an empty provider identity.' );
		meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests, 'The command adapter sent HTTP for an empty provider identity.' );
		$GLOBALS['meeting_zoom_generation_cases']['identity']['empty_command_identity'] = [
			'kind' => 'error',
			'code' => (string) $invalidKey->get_error_code(),
			'http_calls' => 0,
		];
	} else {
		$GLOBALS['meeting_zoom_generation_cases']['identity']['command_adapter_available'] = false;
	}
}

function meeting_zoom_generation_run_metadata(): void {
	// A manual edit of an owned generated reference updates the same provider
	// meeting before committing the matching canonical metadata.
	$db = meeting_zoom_generation_reset();
	$zoomId = '9400000701';
	meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
	$params = [
		'title' => 'Edited canonical Zoom title',
		'start_at' => '2099-01-16 13:15:00 UTC',
		'duration_minutes' => 90,
		'timezone' => 'America/New_York',
	];
	$result = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, $params );
	// Record the observation before the semantic assertion. This gives the
	// frozen old implementation a useful healthy measurement even though its
	// missing PATCH behavior is expected to fail this selector.
	meeting_zoom_generation_record( 'metadata_manual_owned_edit', $result, $db );
	$savedId = meeting_zoom_generation_assert_saved( $result, $db, 'Manual owned Zoom metadata edit' );
	meeting_zoom_generation_assert( $zoomId === $savedId, 'Manual metadata edit replaced the owned provider ID.' );
	meeting_zoom_generation_assert( 0 === count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'Manual metadata edit created a second provider meeting.' );
	meeting_zoom_generation_assert( 1 === meeting_zoom_generation_patch_count( $GLOBALS['meeting_zoom_http'] ), 'Manual metadata edit did not issue exactly one provider PATCH.' );
	$patch = array_values( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'PATCH' === ( $request['method'] ?? '' ) ) )[0];
	$patchFields = array_keys( $patch['body'] ?? [] );
	sort( $patchFields );
	meeting_zoom_generation_assert( [ 'duration', 'start_time', 'timezone', 'topic' ] === $patchFields, 'Manual provider PATCH included fields outside the four metadata values.' );
	$canonical = $db->meetings[500];
	$remote = $GLOBALS['meeting_zoom_http']->meetings[$zoomId];
	meeting_zoom_generation_assert( $params['title'] === (string) $canonical->title && $params['title'] === (string) ( $remote['topic'] ?? '' ), 'Manual metadata edit did not align canonical and provider titles.' );
	meeting_zoom_generation_assert( '2099-01-16 13:15:00' === (string) $canonical->start_at && meeting_zoom_generation_expected_provider_start( (string) $canonical->start_at, (string) $canonical->timezone ) === (string) ( $remote['start_time'] ?? '' ), 'Manual metadata edit did not align canonical and provider start times.' );
	meeting_zoom_generation_assert( 90 === (int) $canonical->duration_minutes && 90 === (int) ( $remote['duration'] ?? 0 ), 'Manual metadata edit did not align canonical and provider durations.' );
	meeting_zoom_generation_assert( 'America/New_York' === (string) $canonical->timezone && 'America/New_York' === (string) ( $remote['timezone'] ?? '' ), 'Manual metadata edit did not align canonical and provider timezones.' );
	meeting_zoom_generation_assert( 'fixture-sensitive-password' === (string) $canonical->zoom_passcode, 'Metadata PATCH changed the separately stored passcode.' );

	// Passcode-only edits remain local. A mixed title/passcode edit sends only
	// the four Zoom metadata fields while saving the user's passcode override.
	$db = meeting_zoom_generation_reset();
	$zoomId = '9400000702';
	meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
	$passOnly = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'zoom_passcode' => 'local passcode override' ] );
	meeting_zoom_generation_assert( ! is_wp_error( $passOnly ), 'A passcode-only local edit failed.' );
	meeting_zoom_generation_assert( 'local passcode override' === (string) $db->meetings[500]->zoom_passcode && $zoomId === (string) $db->meetings[500]->zoom_meeting_id, 'Passcode-only edit did not preserve the owned ID and requested local override.' );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests, 'Passcode-only local edit called the provider.' );
	meeting_zoom_generation_record( 'metadata_passcode_only', $passOnly, $db );

	$db = meeting_zoom_generation_reset();
	$zoomId = '9400000703';
	meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
	$mixed = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Title with local pass override', 'zoom_passcode' => 'mixed local pass override' ] );
	meeting_zoom_generation_assert_saved( $mixed, $db, 'Mixed title/passcode edit' );
	meeting_zoom_generation_assert( 'mixed local pass override' === (string) $db->meetings[500]->zoom_passcode, 'Mixed metadata edit discarded the requested local passcode override.' );
	meeting_zoom_generation_assert( $zoomId === (string) $db->meetings[500]->zoom_meeting_id, 'Mixed metadata edit replaced the owned provider ID.' );
	meeting_zoom_generation_assert( 1 === meeting_zoom_generation_patch_count( $GLOBALS['meeting_zoom_http'] ), 'Mixed metadata edit did not issue one provider PATCH.' );
	$mixedPatch = array_values( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'PATCH' === ( $request['method'] ?? '' ) ) )[0];
	$mixedFields = array_keys( $mixedPatch['body'] ?? [] );
	sort( $mixedFields );
	meeting_zoom_generation_assert( [ 'duration', 'start_time', 'timezone', 'topic' ] === $mixedFields, 'Mixed title/passcode PATCH exposed or wrote non-metadata provider fields.' );
	meeting_zoom_generation_record( 'metadata_mixed_passcode', $mixed, $db );

	// Unchanged provider metadata plus unrelated manual content must not issue a
	// PATCH; an absent reference may be saved locally but must never be generated
	// by update-only.
	$db = meeting_zoom_generation_reset();
	$zoomId = '9400000704';
	meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
	$unrelated = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => (string) $db->meetings[500]->title, 'description' => 'An unrelated description edit.' ] );
	meeting_zoom_generation_assert( ! is_wp_error( $unrelated ), 'An unrelated manual edit with unchanged Zoom metadata failed.' );
	meeting_zoom_generation_assert( 'An unrelated description edit.' === (string) $db->meetings[500]->description, 'The unrelated manual edit did not persist its description.' );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests, 'Unchanged Zoom metadata triggered a provider call.' );
	meeting_zoom_generation_record( 'metadata_unrelated_no_patch', $unrelated, $db );

	$directAvailability = false;
	if ( class_exists( 'IARF_Meeting_Zoom_Command_Service', false ) && method_exists( 'IARF_Meeting_Zoom_Command_Service', 'update_and_save' ) ) {
		$db = meeting_zoom_generation_reset();
		$expected = clone $db->meetings[500];
		$directAvailability = true;
		$direct = ( new IARF_Meeting_Zoom_Command_Service() )->update_and_save( $expected, [ 'title' => 'Must not generate without a reference.' ] );
		meeting_zoom_generation_assert( ! is_wp_error( $direct ), 'Update-only command could not save canonical metadata when no Zoom reference exists.' );
		meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests && 1 === $db->write_count, 'Update-only command without an owned reference made provider calls or missed its checked primary write.' );
		meeting_zoom_generation_assert( 'Must not generate without a reference.' === (string) $db->meetings[500]->title, 'Update-only command without a reference did not save the requested title.' );
		meeting_zoom_generation_assert( '' === (string) $db->meetings[500]->zoom_meeting_id, 'Update-only command generated a local Zoom pointer.' );
		meeting_zoom_generation_assert( [] === $db->locks, 'Update-only command without an owned reference left its Zoom lock held.' );
		meeting_zoom_generation_record( 'metadata_update_only_missing_reference', $direct, $db );
	}
	meeting_zoom_generation_assert( $directAvailability, 'The update-only command is unavailable; its no-create control was not exercised.' );
	$GLOBALS['meeting_zoom_generation_cases']['metadata_update_only_missing_reference_available'] = $directAvailability;

	// An unowned externally supplied join link remains local data while title
	// metadata is checked and saved; the LMS must not PATCH an unrelated Zoom ID.
	$db = meeting_zoom_generation_reset( [
		'zoom_meeting_id' => '',
		'zoom_join_url' => 'https://external.example.test/manual-link',
		'zoom_start_url' => '',
		'zoom_passcode' => 'external local passcode',
		'zoom_created' => 0,
	] );
	$externalTuple = array_intersect_key( (array) $db->meetings[500], array_flip( [ 'zoom_meeting_id', 'zoom_join_url', 'zoom_start_url', 'zoom_passcode', 'zoom_created' ] ) );
	$externalEdit = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Title with unowned external link' ] );
	meeting_zoom_generation_assert( ! is_wp_error( $externalEdit ), 'Canonical metadata edit failed with an unowned external Zoom link.' );
	meeting_zoom_generation_assert( 'Title with unowned external link' === (string) $db->meetings[500]->title, 'The external-link metadata edit did not persist its title.' );
	meeting_zoom_generation_assert( $externalTuple === array_intersect_key( (array) $db->meetings[500], array_flip( array_keys( $externalTuple ) ) ), 'The metadata edit rewrote the unowned external Zoom tuple.' );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests, 'An unowned external Zoom link triggered provider I/O.' );
	meeting_zoom_generation_record( 'metadata_external_reference_no_http', $externalEdit, $db );

	// A worker can commit an owned pointer while a manual metadata update waits
	// for the same Zoom lock. The update must adopt that current resource and
	// synchronize its desired metadata rather than committing a stale local edit.
	$db = meeting_zoom_generation_reset();
	$http = $GLOBALS['meeting_zoom_http'];
	$existingId = '9400000710';
	$http->meetings[$existingId] = [
		'id' => $existingId,
		'agenda' => '',
		'topic' => 'Seed meeting',
		'start_time' => '2099-01-15T10:00:00',
		'duration' => 75,
		'timezone' => 'Europe/Warsaw',
		'join_url' => 'https://zoom.example.test/join/fixture-sensitive-join',
		'start_url' => 'https://zoom.example.test/start/fixture-sensitive-start',
		'password' => 'fixture-sensitive-password',
		'status' => 'waiting',
	];
	$db->after_lock = static function( Meeting_Creation_Fixture_DB $lockedDb ) use ( $existingId ): bool {
		$row = $lockedDb->meetings[500];
		$row->zoom_meeting_id = $existingId;
		$row->zoom_join_url = 'https://zoom.example.test/join/fixture-sensitive-join';
		$row->zoom_start_url = 'https://zoom.example.test/start/fixture-sensitive-start';
		$row->zoom_passcode = 'fixture-sensitive-password';
		$row->zoom_created = 1;
		return true;
	};
	$interleaved = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Manual edit after worker pointer' ] );
	meeting_zoom_generation_assert( ! is_wp_error( $interleaved ), 'Manual metadata update did not adopt the complete Zoom reference written while waiting for the lock.' );
	meeting_zoom_generation_assert( $existingId === (string) $db->meetings[500]->zoom_meeting_id, 'The manual update replaced the concurrently committed Zoom ID.' );
	meeting_zoom_generation_assert( 'Manual edit after worker pointer' === (string) $db->meetings[500]->title && 'Manual edit after worker pointer' === (string) ( $http->meetings[$existingId]['topic'] ?? '' ), 'The concurrent worker reference was not synchronized to the manual canonical title.' );
	meeting_zoom_generation_assert( 0 === count( array_filter( $http->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ) && 1 === meeting_zoom_generation_patch_count( $http ), 'Manual update created a duplicate resource or skipped synchronization of the concurrent resource.' );
	meeting_zoom_generation_assert( [] === $db->locks, 'Manual adoption of the concurrent worker reference left the lock held.' );
	meeting_zoom_generation_record( 'metadata_manual_adopts_worker_pointer', $interleaved, $db );

	// Same-date manual edits must survive an older poll intent. The immutable
	// schedule/identity remain valid, while Zoom title/duration/timezone use the
	// canonical row under the worker's shared resource lock.
	$db = meeting_zoom_generation_reset( [
		'title' => 'Original canonical poll title',
		'start_at' => '2099-05-06 14:30:00',
		'timezone' => 'UTC',
		'duration_minutes' => 75,
		'scheduling_poll_id' => 300,
		'scheduled_poll_option' => '2099-05-06 14:30:00',
	] );
	$zoomId = '9400000705';
	meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
	$params = [
		'title' => 'Current canonical title after manual edit',
		'start_at' => '2099-05-06 14:30:00 UTC',
		'duration_minutes' => 95,
		'timezone' => 'Europe/Warsaw',
	];
	$manual = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, $params );
	meeting_zoom_generation_assert_saved( $manual, $db, 'Same-date manual metadata edit' );
	$patchesBeforeWorker = meeting_zoom_generation_patch_count( $GLOBALS['meeting_zoom_http'] );
	$worker = meeting_zoom_generation_worker();
	meeting_zoom_generation_assert( is_array( $worker ) && 'complete' === ( $worker['status'] ?? '' ), 'The older same-date poll effect did not complete after a manual metadata edit.' );
	$canonical = $db->meetings[500];
	$remote = $GLOBALS['meeting_zoom_http']->meetings[$zoomId];
	meeting_zoom_generation_assert( $params['title'] === (string) $canonical->title && $params['title'] === (string) ( $remote['topic'] ?? '' ), 'The older worker intent reverted or failed to project the current canonical title.' );
	meeting_zoom_generation_assert( 95 === (int) $canonical->duration_minutes && 95 === (int) ( $remote['duration'] ?? 0 ), 'The older worker intent reverted the current canonical duration.' );
	meeting_zoom_generation_assert( 'Europe/Warsaw' === (string) $canonical->timezone && 'Europe/Warsaw' === (string) ( $remote['timezone'] ?? '' ), 'The older worker intent reverted the current canonical timezone.' );
	meeting_zoom_generation_assert( meeting_zoom_generation_expected_provider_start( (string) $canonical->start_at, (string) $canonical->timezone ) === (string) ( $remote['start_time'] ?? '' ), 'The worker did not use the current canonical start projection.' );
	meeting_zoom_generation_assert( $patchesBeforeWorker >= 1 && meeting_zoom_generation_patch_count( $GLOBALS['meeting_zoom_http'] ) === $patchesBeforeWorker + 1, 'The worker did not reconcile its single canonical metadata request.' );
	meeting_zoom_generation_assert( 0 === count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'Same-date worker reconciliation created another provider meeting.' );
	meeting_zoom_generation_record( 'metadata_manual_then_frozen_worker', $worker, $db );

	// A poll marker remains immutable, but a first create must use the current
	// canonical title/duration/timezone rather than the stale snapshot values.
	$db = meeting_zoom_generation_reset( [
		'title' => 'Current canonical worker title',
		'start_at' => '2099-05-06 14:30:00',
		'timezone' => 'America/New_York',
		'duration_minutes' => 110,
		'scheduling_poll_id' => 300,
		'scheduled_poll_option' => '2099-05-06 14:30:00',
	] );
	$intent = meeting_zoom_generation_worker_intent();
	$worker = meeting_zoom_generation_worker();
	meeting_zoom_generation_assert( is_array( $worker ) && 'complete' === ( $worker['status'] ?? '' ), 'Worker create from current canonical metadata did not complete.' );
	$posts = array_values( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) );
	meeting_zoom_generation_assert( 1 === count( $posts ) && 0 === meeting_zoom_generation_patch_count( $GLOBALS['meeting_zoom_http'] ), 'Canonical first worker create issued unexpected provider traffic.' );
	$postBody = $posts[0]['body'] ?? [];
	meeting_zoom_generation_assert( 'Current canonical worker title' === (string) ( $postBody['topic'] ?? '' ), 'Worker create used its stale intent title instead of current canonical title.' );
	meeting_zoom_generation_assert( meeting_zoom_generation_expected_provider_start( (string) $db->meetings[500]->start_at, (string) $db->meetings[500]->timezone ) === (string) ( $postBody['start_time'] ?? '' ), 'Worker create did not use canonical start/timezone metadata.' );
	meeting_zoom_generation_assert( 110 === (int) ( $postBody['duration'] ?? 0 ) && 'America/New_York' === (string) ( $postBody['timezone'] ?? '' ), 'Worker create used stale intent duration/timezone.' );
	$expectedMarker = 'IARF-PUBLISH:' . substr( preg_replace( '/[^a-f0-9]/i', '', (string) $intent['effect_identity'] ), 0, 64 );
	meeting_zoom_generation_assert( $expectedMarker === (string) ( $postBody['agenda'] ?? '' ), 'Canonical provider metadata replaced the immutable poll effect marker.' );
	meeting_zoom_generation_record( 'metadata_worker_create_canonical', $worker, $db );

	// A provider PATCH may be applied even when its response is lost. The local
	// row and all follow-ups remain untouched until the provider outcome is safe.
	foreach ( [ 'uncertain_applied', 'missing_remote' ] as $failureMode ) {
		$db = meeting_zoom_generation_reset();
		$zoomId = '9400000706';
		meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
		$before = (array) clone $db->meetings[500];
		$effectsBefore = meeting_zoom_generation_secondary_effect_counts();
		if ( 'uncertain_applied' === $failureMode ) {
			$GLOBALS['meeting_zoom_http']->plan( 'PATCH', [
				'path_contains' => '/meetings/' . $zoomId,
				'mode' => 'wp_error',
				'error' => new WP_Error( 'fixture_patch_uncertain', 'Private fixture PATCH response was lost after application.', [ 'status' => 503, 'retryable' => true, 'reconciliation_required' => true ] ),
			] );
		} else {
			unset( $GLOBALS['meeting_zoom_http']->meetings[$zoomId] );
		}
		$failure = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Requested title before uncertain PATCH' ] );
		meeting_zoom_generation_assert( is_wp_error( $failure ), 'A failed or uncertain provider PATCH was reported as a saved manual edit.' );
		meeting_zoom_generation_assert_metadata_reconciliation( $failure, $zoomId );
		meeting_zoom_generation_assert( $before === (array) $db->meetings[500], 'A failed provider PATCH changed the canonical meeting row.' );
		meeting_zoom_generation_assert( 0 === $db->write_count, 'A failed provider PATCH wrote local meeting state.' );
		meeting_zoom_generation_assert( 1 === meeting_zoom_generation_patch_count( $GLOBALS['meeting_zoom_http'] ), 'A failed provider PATCH did not make exactly one provider attempt.' );
		meeting_zoom_generation_assert( 0 === count( array_filter( $GLOBALS['meeting_zoom_http']->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'A failed provider PATCH attempted a create.' );
		meeting_zoom_generation_assert( $effectsBefore === meeting_zoom_generation_secondary_effect_counts(), 'A failed provider PATCH ran follow-up effects.' );
		meeting_zoom_generation_record( 'metadata_patch_failure_' . $failureMode, $failure, $db );
	}

	// A provider PATCH can succeed before a concurrent database writer changes
	// the same canonical title. The local winner must survive and the caller
	// receives the known-resource reconciliation error instead of false success.
	$db = meeting_zoom_generation_reset();
	$zoomId = '9400000711';
	meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
	$effectsBefore = meeting_zoom_generation_secondary_effect_counts();
	$http = $GLOBALS['meeting_zoom_http'];
	$http->after_request = static function( string $method, string $path, array $body, Meeting_Zoom_Fixture_HTTP $activeHttp ) use ( $db ): void {
		if ( $method !== 'PATCH' || ! str_contains( $path, '/meetings/' ) ) return;
		$db->meetings[500]->title = 'Concurrent title winner after manual PATCH';
		$activeHttp->after_request = null;
	};
	$patchRace = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Requested manual title before CAS race' ] );
	meeting_zoom_generation_assert( is_wp_error( $patchRace ), 'A manual PATCH followed by a concurrent canonical winner was reported as success.' );
	meeting_zoom_generation_assert_metadata_reconciliation( $patchRace, $zoomId );
	$raceData = $patchRace->get_error_data();
	meeting_zoom_generation_assert( 409 === (int) ( $raceData['status'] ?? 0 ), 'The post-PATCH manual CAS race did not report a conflict.' );
	meeting_zoom_generation_assert( 'Concurrent title winner after manual PATCH' === (string) $db->meetings[500]->title && $zoomId === (string) $db->meetings[500]->zoom_meeting_id, 'The post-PATCH manual CAS race overwrote its concurrent canonical/reference winner.' );
	meeting_zoom_generation_assert( 1 === meeting_zoom_generation_patch_count( $http ) && 0 === count( array_filter( $http->requests, static fn( array $request ): bool => 'POST' === ( $request['method'] ?? '' ) ) ), 'The post-PATCH manual CAS race made unexpected provider calls.' );
	meeting_zoom_generation_assert( 1 === count( $db->updates ) && [ 0 ] === array_column( $db->updates, 'result' ), 'The post-PATCH manual CAS race did not reject its guarded local write.' );
	meeting_zoom_generation_assert( $effectsBefore === meeting_zoom_generation_secondary_effect_counts(), 'The post-PATCH manual CAS race ran follow-up effects.' );
	meeting_zoom_generation_assert( [] === $db->locks, 'The post-PATCH manual CAS race left the Zoom lock held.' );
	meeting_zoom_generation_record( 'metadata_manual_patch_then_cas_winner', $patchRace, $db );

	// Lock contention and stale preflight both stop before provider or primary I/O.
	$db = meeting_zoom_generation_reset();
	$zoomId = '9400000707';
	meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
	$db->lock_modes[] = 'busy';
	$busy = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Busy lock metadata edit' ] );
	meeting_zoom_generation_assert( is_wp_error( $busy ), 'A busy Zoom lock allowed a manual metadata edit.' );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests && 0 === $db->write_count, 'A busy Zoom metadata lock reached provider or write work.' );
	meeting_zoom_generation_assert( [] === $db->locks, 'A busy Zoom metadata lock changed lock ownership.' );
	meeting_zoom_generation_record( 'metadata_busy_lock', $busy, $db );

	$db = meeting_zoom_generation_reset();
	$zoomId = '9400000708';
	meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
	$db->after_lock = static function( Meeting_Creation_Fixture_DB $lockedDb ): bool {
		$lockedDb->meetings[500]->title = 'Concurrent canonical title winner';
		return true;
	};
	$stale = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Stale manual title snapshot' ] );
	meeting_zoom_generation_assert( is_wp_error( $stale ), 'A stale manual metadata snapshot passed the Zoom preflight.' );
	meeting_zoom_generation_safe_error( $stale );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests && 0 === $db->write_count, 'A stale manual metadata snapshot reached provider or write work.' );
	meeting_zoom_generation_assert( 'Concurrent canonical title winner' === (string) $db->meetings[500]->title && $zoomId === (string) $db->meetings[500]->zoom_meeting_id, 'A stale preflight overwrote the concurrent canonical winner.' );
	meeting_zoom_generation_assert( [] === $db->locks, 'A stale manual metadata preflight left the Zoom lock held.' );
	meeting_zoom_generation_record( 'metadata_stale_preflight', $stale, $db );

	// The worker must reject an incomplete canonical provider projection before
	// either PATCH or create, even when a complete owned reference is present.
	$db = meeting_zoom_generation_reset( [
		'start_at' => '2099-05-06 14:30:00',
		'scheduling_poll_id' => 300,
		'scheduled_poll_option' => '2099-05-06 14:30:00',
	] );
	$zoomId = '9400000709';
	meeting_zoom_generation_seed_owned_reference( $db, $zoomId );
	unset( $db->meetings[500]->timezone );
	$missingMetadata = meeting_zoom_generation_worker();
	meeting_zoom_generation_assert( is_wp_error( $missingMetadata ), 'Worker accepted an owned Zoom row missing required canonical metadata.' );
	meeting_zoom_generation_safe_error( $missingMetadata );
	meeting_zoom_generation_assert( [] === $GLOBALS['meeting_zoom_http']->requests && 0 === $db->write_count, 'Worker used provider or database I/O for an incomplete metadata row.' );
	meeting_zoom_generation_assert( [] === $db->locks, 'Worker incomplete-metadata rejection left the Zoom lock held.' );
	meeting_zoom_generation_record( 'metadata_worker_missing_timezone', $missingMetadata, $db );
}

function meeting_zoom_generation_run_case( string $case ): void {
	$cases = [ 'all', 'healthy', 'retry', 'stale', 'locks', 'identity', 'metadata' ];
	if ( ! in_array( $case, $cases, true ) ) throw new RuntimeException( 'Unsupported Zoom generation selector.' );
	$groups = [
		'healthy' => 'meeting_zoom_generation_run_healthy',
		'retry' => 'meeting_zoom_generation_run_retry',
		'stale' => 'meeting_zoom_generation_run_stale',
		'locks' => 'meeting_zoom_generation_run_locks',
		'identity' => 'meeting_zoom_generation_run_identity',
		'metadata' => 'meeting_zoom_generation_run_metadata',
	];
	foreach ( $groups as $name => $callback ) {
		if ( 'all' === $case || $name === $case ) $callback();
	}
}

try {
	meeting_zoom_generation_run_case( $meetingZoomGenerationCase );
	echo wp_json_encode( [
		'fixture' => 'meeting_zoom_generation_command',
		'product_root' => $meetingZoomGenerationRoot,
		'case' => $meetingZoomGenerationCase,
		'assertions' => $GLOBALS['meeting_zoom_generation_assertions'],
		'cases' => $GLOBALS['meeting_zoom_generation_cases'],
	], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
} catch ( Throwable $throwable ) {
	$failure = $throwable->getMessage();
	foreach ( [
		'https://zoom.example.test/join/fixture-sensitive-join',
		'https://zoom.example.test/start/fixture-sensitive-start',
		'fixture-sensitive-password',
		'fixture-access-token-never-output',
		'fixture-config-secret-never-output',
		'private fixture',
	] as $privateValue ) {
		$failure = str_replace( $privateValue, '[redacted fixture value]', $failure );
	}
	echo wp_json_encode( [
		'fixture' => 'meeting_zoom_generation_command',
		'product_root' => $meetingZoomGenerationRoot,
		'case' => $meetingZoomGenerationCase,
		'assertions' => $GLOBALS['meeting_zoom_generation_assertions'],
		'cases' => $GLOBALS['meeting_zoom_generation_cases'],
		'failure' => $failure,
	], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
	exit( 1 );
}
