<?php
/**
 * Persistence checks for legacy scheduled Zoom completion and manual updates.
 * Uses real Meetings/Zoom/Command/Read services with the stateful in-memory
 * WordPress, SQL, and provider fixtures from meeting_creation_persistence_test.
 * No live database or Zoom provider is contacted.
 *
 * Run with: php tests/meeting_legacy_zoom_persistence_test.php [--case=healthy]
 */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );

$legacyZoomRoot = getenv( 'IARF_MEETING_LEGACY_ZOOM_TEST_ROOT' );
if ( ! is_string( $legacyZoomRoot ) || '' === $legacyZoomRoot ) $legacyZoomRoot = dirname( __DIR__ );
$legacyZoomRoot = realpath( $legacyZoomRoot ) ?: $legacyZoomRoot;
putenv( 'IARF_MEETING_CREATION_TEST_ROOT=' . $legacyZoomRoot );
if ( ! defined( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY' ) ) define( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY', true );
require_once $legacyZoomRoot . '/tests/meeting_creation_persistence_test.php';

$legacyZoomCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $legacyZoomArg ) {
	if ( str_starts_with( $legacyZoomArg, '--case=' ) ) $legacyZoomCase = substr( $legacyZoomArg, 7 );
}

function meeting_legacy_zoom_reset( array $overrides = [] ): object {
	meeting_creation_reset();
	return meeting_creation_seed_meeting( array_merge( [
		'title' => 'Legacy Zoom fixture',
		'start_at' => '2099-03-14 10:30:00',
		'timezone' => 'Europe/Warsaw',
		'duration_minutes' => 75,
	], $overrides ) );
}

function meeting_legacy_zoom_hash( mixed $value ): string {
	return hash( 'sha256', (string) $value );
}

function meeting_legacy_zoom_state( object $row ): array {
	return [
		'id' => (int) $row->id,
		'group_id' => (int) $row->group_id,
		'title' => (string) $row->title,
		'status' => (string) $row->status,
		'start_at' => $row->start_at,
		'timezone' => (string) $row->timezone,
		'duration_minutes' => (int) $row->duration_minutes,
		'zoom_created' => (bool) $row->zoom_created,
		'zoom_meeting_id_sha256' => meeting_legacy_zoom_hash( $row->zoom_meeting_id ),
		'zoom_join_url_sha256' => meeting_legacy_zoom_hash( $row->zoom_join_url ),
		'zoom_start_url_sha256' => meeting_legacy_zoom_hash( $row->zoom_start_url ),
		'zoom_passcode_sha256' => meeting_legacy_zoom_hash( $row->zoom_passcode ),
	];
}

function meeting_legacy_zoom_result_observation( mixed $result ): array {
	if ( $result instanceof Throwable ) return [ 'thrown' => get_class( $result ) ];
	if ( is_wp_error( $result ) ) {
		$data = $result->get_error_data();
		return [
			'error' => $result->get_error_code(),
			'status' => meeting_creation_error_status( $result ),
			'retryable' => is_array( $data ) ? ( $data['retryable'] ?? null ) : null,
			'reconciliation_required' => is_array( $data ) ? (bool) ( $data['reconciliation_required'] ?? false ) : false,
			'reconciliation_stage' => is_array( $data ) ? (string) ( $data['reconciliation_stage'] ?? '' ) : '',
			'meeting_id' => is_array( $data ) ? (int) ( $data['meeting_id'] ?? 0 ) : 0,
			'group_id' => is_array( $data ) ? (int) ( $data['group_id'] ?? 0 ) : 0,
			'zoom_meeting_id_sha256' => is_array( $data ) && ! empty( $data['zoom_meeting_id'] ) ? meeting_legacy_zoom_hash( $data['zoom_meeting_id'] ) : '',
		];
	}
	if ( ! is_array( $result ) ) return [ 'type' => get_debug_type( $result ) ];
	$warnings = [];
	foreach ( (array) ( $result['warnings'] ?? [] ) as $warning ) {
		if ( is_array( $warning ) && isset( $warning['code'] ) ) $warnings[] = (string) $warning['code'];
	}
	return [
		'id' => (int) ( $result['id'] ?? 0 ),
		'group_id' => (int) ( $result['group_id'] ?? 0 ),
		'title' => (string) ( $result['title'] ?? '' ),
		'status' => (string) ( $result['status'] ?? '' ),
		'start_at' => $result['start_at'] ?? null,
		'timezone' => (string) ( $result['timezone'] ?? '' ),
		'duration_minutes' => (int) ( $result['duration_minutes'] ?? 0 ),
		'zoom_created' => (bool) ( $result['zoom_created'] ?? false ),
		'zoom_meeting_id_sha256' => meeting_legacy_zoom_hash( $result['zoom_meeting_id'] ?? '' ),
		'zoom_join_url_sha256' => meeting_legacy_zoom_hash( $result['zoom_join_url'] ?? '' ),
		'zoom_passcode_sha256' => meeting_legacy_zoom_hash( $result['zoom_passcode'] ?? '' ),
		'warnings' => $warnings,
	];
}

function meeting_legacy_zoom_provider_observation(): array {
	$calls = [];
	foreach ( $GLOBALS['meeting_creation_effects']['provider_calls'] as $call ) {
		$calls[] = [
			'method' => (string) ( $call['method'] ?? '' ),
			'title' => (string) ( $call['title'] ?? '' ),
			'start_at' => (string) ( $call['start_at'] ?? '' ),
			'duration' => (int) ( $call['duration'] ?? 0 ),
			'timezone' => (string) ( $call['timezone'] ?? '' ),
			'identity_sha256' => (string) ( $call['identity_sha256'] ?? '' ),
		];
	}
	return $calls;
}

function meeting_legacy_zoom_hooks(): array {
	return array_values( array_map(
		static fn( array $hook ): array => [ 'hook' => $hook['hook'], 'args' => $hook['args'] ],
		array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => 'iarf_group_meeting_changed' === ( $hook['hook'] ?? '' ) )
	) );
}

function meeting_legacy_zoom_measurements(): array {
	$db = $GLOBALS['wpdb'];
	$zoomWrites = array_values( array_filter(
		$db->updates,
		static fn( array $update ): bool => 'wp_iarf_group_meetings' === ( $update['table'] ?? '' )
			&& array_key_exists( 'zoom_meeting_id', (array) ( $update['data'] ?? [] ) )
	) );
	return [
		'reads' => (int) $db->read_count,
		'writes' => (int) $db->write_count,
		'zoom_save_attempts' => count( $zoomWrites ),
		'zoom_save_methods' => array_values( array_map( static fn( array $update ): string => isset( $update['sql'] ) ? 'query' : 'update', $zoomWrites ) ),
		'provider_calls' => count( $GLOBALS['meeting_creation_effects']['provider_calls'] ),
		'provider_posts' => count( $GLOBALS['meeting_creation_effects']['provider_posts'] ),
		'calendar_calls' => count( $GLOBALS['meeting_creation_effects']['calendar_calls'] ),
		'activity_adds' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ),
		'notifications' => count( $GLOBALS['meeting_creation_effects']['notifications'] ),
		'scheduled_hooks' => count( meeting_legacy_zoom_hooks() ),
	];
}

function meeting_legacy_zoom_report( string $name, mixed $result ): void {
	$db = $GLOBALS['wpdb'];
	$row = $db->meetings[500] ?? null;
	$responseHash = is_array( $result )
		? hash( 'sha256', (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) )
		: '';
	$GLOBALS['meeting_legacy_zoom_cases'][$name] = [
		'observation' => [
			'result' => meeting_legacy_zoom_result_observation( $result ),
			'response_sha256' => $responseHash,
			'stored_meeting' => is_object( $row ) ? meeting_legacy_zoom_state( $row ) : null,
			'provider_calls' => meeting_legacy_zoom_provider_observation(),
			'scheduled_hooks' => meeting_legacy_zoom_hooks(),
			'local_effects' => [
				'calendar_calls' => count( $GLOBALS['meeting_creation_effects']['calendar_calls'] ),
				'activity_adds' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ),
				'notifications' => count( $GLOBALS['meeting_creation_effects']['notifications'] ),
			],
		],
		'measurements' => meeting_legacy_zoom_measurements(),
	];
	$encoded = (string) wp_json_encode( $GLOBALS['meeting_legacy_zoom_cases'][$name], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	foreach ( [ 'https://zoom.example.test', 'private-fixture-password', 'private fixture SQL diagnostic', 'private fixture update fault', 'private fixture Zoom transport error' ] as $privateValue ) {
		meeting_creation_assert( ! str_contains( $encoded, $privateValue ), 'legacy Zoom report exposed a synthetic private URL, password, or SQL diagnostic' );
	}
}

function meeting_legacy_zoom_invoke( callable $callback ): mixed {
	try {
		return $callback();
	} catch ( Throwable $throwable ) {
		return $throwable;
	}
}

function meeting_legacy_zoom_assert_failure_context( mixed $result, bool $knownZoomId = true ): array {
	meeting_creation_assert( is_wp_error( $result ), 'uncertain Zoom reference work was reported as success' );
	$data = $result->get_error_data();
	meeting_creation_assert( is_array( $data ), 'Zoom save failure omitted structured reconciliation data' );
	meeting_creation_assert( in_array( (int) ( $data['status'] ?? 0 ), [ 404, 409, 503 ], true ), 'Zoom save failure omitted its original not-found, conflict, or service-unavailable status (code ' . $result->get_error_code() . ', status ' . (int) ( $data['status'] ?? 0 ) . ')' );
	meeting_creation_assert( 500 === (int) ( $data['meeting_id'] ?? 0 ) && 42 === (int) ( $data['group_id'] ?? 0 ), 'Zoom save failure omitted the meeting scope' );
	meeting_creation_assert( true === ( $data['reconciliation_required'] ?? false ) && 'zoom_reference' === ( $data['reconciliation_stage'] ?? '' ) && false === ( $data['retryable'] ?? true ), 'Zoom save failure omitted safe manual-reconciliation flags' );
	if ( $knownZoomId ) meeting_creation_assert( 'zoom-fixture-8123' === (string) ( $data['zoom_meeting_id'] ?? '' ), 'Zoom save failure omitted the known provider meeting ID' );
	$encoded = (string) wp_json_encode( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $data ] );
	foreach ( [ 'private fixture SQL diagnostic', 'private fixture update fault', 'private fixture Zoom transport error', 'private-fixture-password', 'https://zoom.example.test' ] as $privateValue ) {
		meeting_creation_assert( ! str_contains( $encoded, $privateValue ), 'Zoom save failure exposed a provider or SQL diagnostic' );
	}
	return $data;
}

function meeting_legacy_zoom_assert_provider_failure( mixed $result, bool $knownZoomId = true ): array {
	meeting_creation_assert( is_wp_error( $result ), 'uncertain legacy provider outcome was downgraded to a warning' );
	$data = $result->get_error_data();
	meeting_creation_assert( is_array( $data ) && 503 === (int) ( $data['status'] ?? 0 ), 'provider failure omitted its safe 503 status' );
	meeting_creation_assert( true === ( $data['reconciliation_required'] ?? false ) && false === ( $data['retryable'] ?? true ), 'provider failure omitted the uncertain-effect flags' );
	if ( $knownZoomId ) meeting_creation_assert( 'zoom-fixture-8123' === (string) ( $data['zoom_meeting_id'] ?? '' ), 'provider failure omitted the known external Zoom ID' );
	$encoded = (string) wp_json_encode( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $data ] );
	foreach ( [ 'private fixture SQL diagnostic', 'private fixture update fault', 'private fixture Zoom transport error', 'private-fixture-password', 'https://zoom.example.test' ] as $privateValue ) {
		meeting_creation_assert( ! str_contains( $encoded, $privateValue ), 'provider failure exposed private provider or SQL detail' );
	}
	return $data;
}

function meeting_legacy_zoom_assert_no_local_followups( string $message, bool $allowScheduledHook = false ): void {
	$effects = $GLOBALS['meeting_creation_effects'];
	$storageWrites = array_filter( $GLOBALS['wpdb']->updates, static fn( array $update ): bool => 'storage' === ( $update['purpose'] ?? '' ) );
	meeting_creation_assert( [] === $effects['calendar_calls'] && [] === $effects['activity_adds'] && [] === $effects['notifications'] && [] === $storageWrites, $message );
	if ( ! $allowScheduledHook ) meeting_creation_assert( [] === meeting_legacy_zoom_hooks(), $message );
}

function meeting_legacy_zoom_assert_write_predicates( array $update, object $before ): void {
	$where = (array) ( $update['where'] ?? [] );
	$expected = [
		'id' => 500,
		'group_id' => 42,
		'status' => (string) $before->status,
		'start_at' => $before->start_at,
		'zoom_meeting_id' => $before->zoom_meeting_id,
		'zoom_join_url' => $before->zoom_join_url,
		'zoom_start_url' => $before->zoom_start_url,
		'zoom_passcode' => $before->zoom_passcode,
		'zoom_created' => $before->zoom_created,
	];
	foreach ( $expected as $field => $value ) {
		meeting_creation_assert( array_key_exists( $field, $where ), "Zoom compare-and-save omitted {$field} from its submitted predicate" );
		if ( null === $value ) meeting_creation_assert( null === $where[$field], "Zoom compare-and-save normalized NULL {$field} before comparison" );
		else meeting_creation_assert( (string) $value === (string) $where[$field], "Zoom compare-and-save submitted a different original {$field} value" );
	}
}

function meeting_legacy_zoom_run_healthy(): void {
	$observations = [];
	meeting_legacy_zoom_reset();
	$service = new IARF_Meetings_Service();
	$generated = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] ) );
	meeting_creation_assert( is_array( $generated ), 'legacy scheduled completion did not return a meeting after generated Zoom persistence' );
	meeting_creation_assert( 'zoom-fixture-8123' === (string) $GLOBALS['wpdb']->meetings[500]->zoom_meeting_id && 1 === (int) $GLOBALS['wpdb']->meetings[500]->zoom_created, 'legacy scheduled completion did not persist the generated Zoom reference' );
	meeting_creation_assert( 1 === count( $GLOBALS['meeting_creation_effects']['provider_calls'] ) && 1 === count( $GLOBALS['meeting_creation_effects']['provider_posts'] ), 'legacy scheduled completion did not make exactly one provider attempt' );
	meeting_creation_assert( 1 === count( meeting_legacy_zoom_hooks() ) && meeting_legacy_zoom_hooks()[0]['args'] === [ 500, 'scheduled' ], 'legacy scheduled completion did not emit its scheduled hook after persistence' );
	meeting_legacy_zoom_assert_no_local_followups( 'legacy scheduled completion unexpectedly ran Calendar, activity, notification, or storage follow-ups', true );
	meeting_legacy_zoom_report( 'legacy_generated', $generated );
	$observations['legacy_generated'] = $GLOBALS['meeting_legacy_zoom_cases']['legacy_generated']['observation'];

	meeting_legacy_zoom_reset( [
		'zoom_meeting_id' => 'existing-zoom-1200',
		'zoom_join_url' => 'https://zoom.example.test/existing/1200',
		'zoom_start_url' => 'https://zoom.example.test/start/1200',
		'zoom_passcode' => 'existing-passcode',
		'zoom_created' => 1,
	] );
	$before = clone $GLOBALS['wpdb']->meetings[500];
	$service = new IARF_Meetings_Service();
	$existing = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] ) );
	meeting_creation_assert( is_array( $existing ), 'completion with an existing Zoom reference did not succeed' );
	meeting_creation_assert( [] === $GLOBALS['meeting_creation_effects']['provider_calls'] && [] === $GLOBALS['meeting_creation_effects']['provider_posts'], 'completion regenerated Zoom despite an existing meeting reference' );
	meeting_creation_assert( meeting_legacy_zoom_state( $before ) === meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ), 'completion with an existing Zoom reference changed the stored meeting state' );
	meeting_legacy_zoom_report( 'legacy_existing_zoom', $existing );
	$observations['legacy_existing_zoom'] = $GLOBALS['meeting_legacy_zoom_cases']['legacy_existing_zoom']['observation'];

	meeting_legacy_zoom_reset();
	$before = clone $GLOBALS['wpdb']->meetings[500];
	$service = new IARF_Meetings_Service();
	$notRequested = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [] ) );
	meeting_creation_assert( is_array( $notRequested ), 'completion without a Zoom request did not succeed' );
	meeting_creation_assert( [] === $GLOBALS['meeting_creation_effects']['provider_calls'] && meeting_legacy_zoom_state( $before ) === meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ), 'completion without a Zoom request contacted the provider or changed Zoom state' );
	meeting_legacy_zoom_report( 'legacy_no_generation', $notRequested );
	$observations['legacy_no_generation'] = $GLOBALS['meeting_legacy_zoom_cases']['legacy_no_generation']['observation'];

	meeting_legacy_zoom_reset();
	$service = new IARF_Meetings_Service();
	$params = [
		'title' => 'Manual generated Zoom title',
		'start_at' => '2099-09-22 14:45:00',
		'timezone' => 'America/New_York',
		'duration_minutes' => 48,
		'generate_zoom' => true,
	];
	$manual = meeting_legacy_zoom_invoke( static fn() => $service->update_meeting( 42, 500, $params ) );
	meeting_creation_assert( is_array( $manual ), 'manual update with generated Zoom did not return the updated meeting' );
	$stored = $GLOBALS['wpdb']->meetings[500];
	meeting_creation_assert( 'Manual generated Zoom title' === $stored->title && '2099-09-22 14:45:00' === $stored->start_at && 'America/New_York' === $stored->timezone && 48 === (int) $stored->duration_minutes, 'manual generated Zoom update did not retain its requested effective primary fields' );
	meeting_creation_assert( 'zoom-fixture-8123' === (string) $stored->zoom_meeting_id && 1 === (int) $stored->zoom_created && '' !== (string) $stored->zoom_join_url && '' !== (string) $stored->zoom_start_url && 'private-fixture-password' === (string) $stored->zoom_passcode, 'manual generated Zoom update did not persist the full provider projection' );
	$provider = $GLOBALS['meeting_creation_effects']['provider_calls'][0] ?? [];
	meeting_creation_assert( [ 'title' => $params['title'], 'start_at' => $params['start_at'], 'duration' => $params['duration_minutes'], 'timezone' => $params['timezone'] ] === [ 'title' => $provider['title'] ?? '', 'start_at' => $provider['start_at'] ?? '', 'duration' => $provider['duration'] ?? 0, 'timezone' => $provider['timezone'] ?? '' ], 'manual Zoom provider call did not use the update effective fields' );
	meeting_creation_assert( (string) $manual['zoom_meeting_id'] === (string) $stored->zoom_meeting_id && (string) $manual['zoom_join_url'] === (string) $stored->zoom_join_url && (string) $manual['zoom_passcode'] === (string) $stored->zoom_passcode, 'manual update response did not reflect the persisted provider result' );
	meeting_creation_assert( 1 === count( $GLOBALS['meeting_creation_effects']['provider_calls'] ) && 1 === count( $GLOBALS['meeting_creation_effects']['provider_posts'] ), 'manual generated Zoom update did not make exactly one provider attempt' );
	meeting_creation_assert( [ [ 'hook' => 'iarf_group_meeting_changed', 'args' => [ 500, 'updated' ] ] ] === meeting_legacy_zoom_hooks(), 'manual generated Zoom update did not emit its expected meeting change hook' );
	meeting_legacy_zoom_report( 'manual_generated', $manual );
	$observations['manual_generated'] = $GLOBALS['meeting_legacy_zoom_cases']['manual_generated']['observation'];

	$GLOBALS['meeting_legacy_zoom_cases']['healthy'] = [ 'observations' => $observations ];
}

function meeting_legacy_zoom_run_write_fault(): void {
	$observations = [];
	$modes = [ 'zero_drop', 'false', 'null', 'diagnostic', 'throw' ];
	foreach ( $modes as $mode ) {
		meeting_legacy_zoom_reset();
		$before = clone $GLOBALS['wpdb']->meetings[500];
		$foreign = meeting_creation_seed_meeting( [ 'id' => 501, 'group_id' => 43, 'title' => 'Foreign meeting' ] );
		$foreignBefore = clone $foreign;
		$GLOBALS['wpdb']->faults['update:meeting'][] = $mode;
		$service = new IARF_Meetings_Service();
		$result = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] ) );
		$data = meeting_legacy_zoom_assert_failure_context( $result );
		$db = $GLOBALS['wpdb'];
		meeting_creation_assert( 1 === count( $GLOBALS['meeting_creation_effects']['provider_posts'] ), "scheduled {$mode} write fault did not follow one generated provider result" );
		meeting_creation_assert( isset( $db->updates[array_key_last( $db->updates )] ) && 'meeting' === ( $db->updates[array_key_last( $db->updates )]['purpose'] ?? '' ), "scheduled {$mode} write fault did not hit the canonical meeting update path" );
		$write = $db->updates[array_key_last( $db->updates )];
		meeting_legacy_zoom_assert_write_predicates( $write, $before );
		meeting_legacy_zoom_assert_no_local_followups( "scheduled {$mode} write failure continued to downstream effects or emitted a scheduled hook" );
		meeting_creation_assert( $foreignBefore == $db->meetings[501], "scheduled {$mode} write changed the foreign meeting row" );
		if ( 'diagnostic' !== $mode ) meeting_creation_assert( meeting_legacy_zoom_state( $before ) === meeting_legacy_zoom_state( $db->meetings[500] ), "scheduled {$mode} no-write fault changed canonical meeting state" );
		else meeting_creation_assert( 'zoom-fixture-8123' === (string) $db->meetings[500]->zoom_meeting_id, 'diagnostic write control did not represent an uncertain committed provider reference' );
		$observations[$mode] = [
			'error' => meeting_legacy_zoom_result_observation( $result ),
			'stored_meeting' => meeting_legacy_zoom_state( $db->meetings[500] ),
			'foreign_unchanged' => $foreignBefore == $db->meetings[501],
			'provider_calls' => meeting_legacy_zoom_provider_observation(),
			'write_mode' => (string) ( $write['mode'] ?? '' ),
			'measurements' => meeting_legacy_zoom_measurements(),
		];
		unset( $data );
	}

	meeting_legacy_zoom_reset();
	$before = clone $GLOBALS['wpdb']->meetings[500];
	$GLOBALS['wpdb']->faults['update:meeting'][] = 'false';
	$service = new IARF_Meetings_Service();
	$manual = meeting_legacy_zoom_invoke( static fn() => $service->update_meeting( 42, 500, [ 'title' => 'Manual fault title', 'generate_zoom' => true ] ) );
	meeting_legacy_zoom_assert_failure_context( $manual );
	meeting_creation_assert( 1 === count( $GLOBALS['meeting_creation_effects']['provider_posts'] ), 'manual generated-save control did not persist one synthetic external provider result' );
	meeting_legacy_zoom_assert_no_local_followups( 'manual generated-save failure continued to activity, Calendar, notification, or hook work' );
	meeting_creation_assert( meeting_legacy_zoom_state( $before ) === meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ), 'manual generated-save failure changed primary state despite a failed write' );
	$observations['manual_false'] = [
		'error' => meeting_legacy_zoom_result_observation( $manual ),
		'stored_meeting' => meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ),
		'provider_calls' => meeting_legacy_zoom_provider_observation(),
		'measurements' => meeting_legacy_zoom_measurements(),
	];

	foreach ( [ 'start_at', 'zoom_pointer' ] as $race ) {
		meeting_legacy_zoom_reset();
		$before = clone $GLOBALS['wpdb']->meetings[500];
		$GLOBALS['wpdb']->before_update = static function( Meeting_Creation_Fixture_DB $db, string $table, array $data ) use ( $race ): bool {
			if ( 'wp_iarf_group_meetings' !== $table || ! array_key_exists( 'zoom_meeting_id', $data ) ) return false;
			if ( 'start_at' === $race ) $db->meetings[500]->start_at = '2099-04-15 10:30:00';
			else $db->meetings[500]->zoom_meeting_id = 'concurrent-zoom-winner';
			return true;
		};
		$service = new IARF_Meetings_Service();
		$conflict = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] ) );
		meeting_legacy_zoom_assert_failure_context( $conflict );
		meeting_legacy_zoom_assert_no_local_followups( "concurrent {$race} change was overwritten or downstream work ran" );
		if ( 'start_at' === $race ) meeting_creation_assert( '2099-04-15 10:30:00' === $GLOBALS['wpdb']->meetings[500]->start_at && '' === (string) $GLOBALS['wpdb']->meetings[500]->zoom_meeting_id, 'stale date compare-and-save overwrote the concurrent date or wrote the generated Zoom ID' );
		else meeting_creation_assert( 'concurrent-zoom-winner' === (string) $GLOBALS['wpdb']->meetings[500]->zoom_meeting_id && '' === (string) $GLOBALS['wpdb']->meetings[500]->zoom_join_url, 'stale Zoom pointer compare-and-save overwrote concurrent reference data' );
		$write = $GLOBALS['wpdb']->updates[array_key_last( $GLOBALS['wpdb']->updates )];
		meeting_legacy_zoom_assert_write_predicates( $write, $before );
		$observations['concurrent_' . $race] = [
			'error' => meeting_legacy_zoom_result_observation( $conflict ),
			'stored_meeting' => meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ),
			'provider_calls' => meeting_legacy_zoom_provider_observation(),
			'measurements' => meeting_legacy_zoom_measurements(),
		];
	}

	meeting_legacy_zoom_reset();
	$db = $GLOBALS['wpdb'];
	$db->before_update = static function( Meeting_Creation_Fixture_DB $db, string $table, array $data ): bool {
		if ( 'wp_iarf_group_meetings' !== $table || ! array_key_exists( 'zoom_meeting_id', $data ) ) return false;
		foreach ( $data as $field => $value ) $db->meetings[500]->{$field} = $value;
		return true;
	};
	$service = new IARF_Meetings_Service();
	$zeroApply = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] ) );
	meeting_creation_assert( is_array( $zeroApply ), 'zero-row write with matching canonical readback did not succeed' );
	$zeroWrite = $db->updates[array_key_last( $db->updates )] ?? [];
	meeting_creation_assert( 0 === ( $zeroWrite['result'] ?? null ), 'matching zero-write case did not represent a real unchanged compare-and-set result' );
	meeting_creation_assert( 'zoom-fixture-8123' === (string) $db->meetings[500]->zoom_meeting_id && 1 === (int) $db->meetings[500]->zoom_created, 'matching zero-write case did not retain the concurrent winner reference' );
	meeting_creation_assert( 1 === count( $GLOBALS['meeting_creation_effects']['provider_posts'] ) && 1 === count( meeting_legacy_zoom_hooks() ), 'matching zero-write case duplicated the provider effect or omitted the scheduled hook' );
	$observations['zero_matching_readback'] = [
		'result' => meeting_legacy_zoom_result_observation( $zeroApply ),
		'stored_meeting' => meeting_legacy_zoom_state( $db->meetings[500] ),
		'provider_calls' => meeting_legacy_zoom_provider_observation(),
		'measurements' => meeting_legacy_zoom_measurements(),
	];

	foreach ( [ 'diagnostic', 'missing', 'throw' ] as $readFault ) {
		meeting_legacy_zoom_reset();
		$readQueued = false;
		$GLOBALS['wpdb']->before_update = static function( Meeting_Creation_Fixture_DB $db, string $table, array $data ) use ( $readFault, &$readQueued ): bool {
			if ( $readQueued || 'wp_iarf_group_meetings' !== $table || ! array_key_exists( 'zoom_meeting_id', $data ) ) return false;
			$readQueued = true;
			$mode = match ( $readFault ) {
				'diagnostic' => [ 'error' => 'private fixture SQL diagnostic', 'result' => null ],
				'missing' => [ 'result' => null ],
				default => [ 'error' => 'private fixture SQL diagnostic', 'throw' => true ],
			};
			$db->read_modes['meeting'][] = $mode;
			return true;
		};
		$service = new IARF_Meetings_Service();
		$readResult = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] ) );
		meeting_legacy_zoom_assert_failure_context( $readResult );
		meeting_creation_assert( $readQueued, "{$readFault} readback control did not arm at the generated-reference write" );
		meeting_legacy_zoom_assert_no_local_followups( "{$readFault} generated-reference readback failure continued scheduled follow-ups" );
		meeting_creation_assert( 'zoom-fixture-8123' === (string) $GLOBALS['wpdb']->meetings[500]->zoom_meeting_id, "{$readFault} readback control did not retain the already persisted external reference" );
		$observations['readback_' . $readFault] = [
			'error' => meeting_legacy_zoom_result_observation( $readResult ),
			'stored_meeting' => meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ),
			'provider_calls' => meeting_legacy_zoom_provider_observation(),
			'measurements' => meeting_legacy_zoom_measurements(),
		];
	}

	$GLOBALS['meeting_legacy_zoom_cases']['write_fault'] = [ 'observations' => $observations ];
}

function meeting_legacy_zoom_run_provider_fault(): void {
	$observations = [];
	foreach ( [ 'ambiguous', 'malformed', 'throw' ] as $mode ) {
		meeting_legacy_zoom_reset();
		$before = clone $GLOBALS['wpdb']->meetings[500];
		$GLOBALS['meeting_creation_provider_mode'] = $mode;
		$service = new IARF_Meetings_Service();
		$result = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] ) );
		meeting_legacy_zoom_assert_provider_failure( $result, 'throw' !== $mode );
		meeting_creation_assert( meeting_legacy_zoom_state( $before ) === meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ), "{$mode} provider failure wrote a primary Zoom reference" );
		meeting_creation_assert( [] === $GLOBALS['wpdb']->updates, "{$mode} provider failure attempted a canonical meeting write" );
		meeting_legacy_zoom_assert_no_local_followups( "{$mode} provider failure continued activity, Calendar, notification, or hook work" );
		meeting_creation_assert( 1 === count( $GLOBALS['meeting_creation_effects']['provider_calls'] ), "{$mode} provider fixture did not record exactly one provider call" );
		$observations[$mode] = [
			'error' => meeting_legacy_zoom_result_observation( $result ),
			'stored_meeting' => meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ),
			'provider_posts' => count( $GLOBALS['meeting_creation_effects']['provider_posts'] ),
			'measurements' => meeting_legacy_zoom_measurements(),
		];
	}

	meeting_legacy_zoom_reset( [ 'start_at' => '2000-01-15 10:00:00' ] );
	$before = clone $GLOBALS['wpdb']->meetings[500];
	$service = new IARF_Meetings_Service();
	$past = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [ 'generate_zoom' => true ] ) );
	meeting_creation_assert( is_array( $past ), 'definite pre-provider past_zoom failure no longer completes as a warning' );
	meeting_creation_assert( [ 'past_zoom' ] === array_column( (array) ( $past['warnings'] ?? [] ), 'code' ), 'definite past_zoom provider failure was not preserved as the legacy warning' );
	meeting_creation_assert( [] === $GLOBALS['meeting_creation_effects']['provider_calls'] && [] === $GLOBALS['wpdb']->updates, 'past_zoom warning contacted the provider or attempted a primary write' );
	meeting_creation_assert( meeting_legacy_zoom_state( $before ) === meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ) && 1 === count( meeting_legacy_zoom_hooks() ), 'past_zoom warning changed stored state or stopped the normal scheduled hook' );
	$observations['past_zoom_warning'] = [
		'result' => meeting_legacy_zoom_result_observation( $past ),
		'stored_meeting' => meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ),
		'scheduled_hooks' => meeting_legacy_zoom_hooks(),
		'measurements' => meeting_legacy_zoom_measurements(),
	];
	$GLOBALS['meeting_legacy_zoom_cases']['provider_fault'] = [ 'observations' => $observations ];
}

function meeting_legacy_zoom_run_final_read(): void {
	meeting_legacy_zoom_reset();
	$before = clone $GLOBALS['wpdb']->meetings[500];
	$meetingReads = 0;
	$armed = false;
	$GLOBALS['wpdb']->after_meeting_read = static function( Meeting_Creation_Fixture_DB $db ) use ( &$meetingReads, &$armed ): bool {
		$meetingReads++;
		if ( 2 !== $meetingReads || $armed ) return false;
		$armed = true;
		$db->read_modes['meeting'][] = [ 'error' => 'private fixture SQL diagnostic', 'result' => false ];
		return true;
	};
	$service = new IARF_Meetings_Service();
	$result = meeting_legacy_zoom_invoke( static fn() => $service->complete_scheduled_from_poll( 500, [] ) );
	meeting_creation_assert( $armed, 'final public get_meeting read fault was not armed after the completion canonical reads' );
	meeting_creation_assert( is_wp_error( $result ), 'final public get_meeting read failure was hidden as a successful completion' );
	meeting_creation_assert( [] === meeting_legacy_zoom_hooks(), 'scheduled hook fired despite the final public get_meeting error' );
	meeting_creation_assert( [] === $GLOBALS['meeting_creation_effects']['provider_calls'] && [] === $GLOBALS['wpdb']->updates, 'final read-fault control performed provider or persistence work' );
	meeting_creation_assert( meeting_legacy_zoom_state( $before ) === meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ), 'final public get_meeting read failure changed canonical state' );
	$error = meeting_legacy_zoom_result_observation( $result );
	$GLOBALS['meeting_legacy_zoom_cases']['final_read'] = [
		'observation' => [ 'result' => $error, 'stored_meeting' => meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ), 'scheduled_hooks' => meeting_legacy_zoom_hooks() ],
		'measurements' => meeting_legacy_zoom_measurements(),
	];

	meeting_legacy_zoom_reset();
	$manualBefore = clone $GLOBALS['wpdb']->meetings[500];
	$manualReads = 0;
	$manualArmed = false;
	$GLOBALS['wpdb']->after_meeting_read = static function( Meeting_Creation_Fixture_DB $db ) use ( &$manualReads, &$manualArmed ): bool {
		$manualReads++;
		if ( 3 !== $manualReads || $manualArmed ) return false;
		$manualArmed = true;
		$db->read_modes['meeting'][] = [ 'error' => 'private fixture SQL diagnostic', 'result' => false ];
		return true;
	};
	$manualService = new IARF_Meetings_Service();
	$manual = meeting_legacy_zoom_invoke( static fn() => $manualService->update_meeting( 42, 500, [ 'title' => 'Saved before final read failure' ] ) );
	meeting_creation_assert( $manualArmed, 'manual update final response fault was not armed after its saved canonical reads' );
	meeting_creation_assert( is_wp_error( $manual ), 'manual update hid its final public get_meeting error' );
	meeting_creation_assert( [] === meeting_legacy_zoom_hooks(), 'manual update emitted its updated hook after final public read failed' );
	meeting_creation_assert( 'Saved before final read failure' === $GLOBALS['wpdb']->meetings[500]->title && 1 === count( $GLOBALS['wpdb']->updates ), 'manual update did not retain its verified primary write before the final response read failed' );
	meeting_creation_assert( [] === $GLOBALS['meeting_creation_effects']['provider_calls'] && [] === $GLOBALS['meeting_creation_effects']['calendar_calls'] && [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && [] === $GLOBALS['meeting_creation_effects']['notifications'], 'manual final-read failure continued provider or secondary effects' );
	$manualError = meeting_legacy_zoom_result_observation( $manual );
	$GLOBALS['meeting_legacy_zoom_cases']['final_read']['manual_update'] = [
		'observation' => [
			'result' => $manualError,
			'before' => meeting_legacy_zoom_state( $manualBefore ),
			'stored_meeting' => meeting_legacy_zoom_state( $GLOBALS['wpdb']->meetings[500] ),
			'scheduled_hooks' => meeting_legacy_zoom_hooks(),
		],
		'measurements' => meeting_legacy_zoom_measurements(),
	];
}

function meeting_legacy_zoom_run_case( string $case ): void {
	$groups = [
		'healthy' => 'meeting_legacy_zoom_run_healthy',
		'write_fault' => 'meeting_legacy_zoom_run_write_fault',
		'provider_fault' => 'meeting_legacy_zoom_run_provider_fault',
		'final_read' => 'meeting_legacy_zoom_run_final_read',
	];
	if ( ! in_array( $case, [ 'all', ...array_keys( $groups ) ], true ) ) throw new RuntimeException( 'Unsupported case selector: ' . $case );
	$GLOBALS['meeting_creation_assertions'] = 0;
	$GLOBALS['meeting_legacy_zoom_cases'] = [];
	foreach ( $groups as $name => $function ) if ( 'all' === $case || $case === $name ) $function();
}

try {
	meeting_legacy_zoom_run_case( $legacyZoomCase );
	echo wp_json_encode( [
		'fixture' => 'meeting_legacy_zoom_persistence',
		'root' => $legacyZoomRoot,
		'case' => $legacyZoomCase,
		'assertions' => $GLOBALS['meeting_creation_assertions'],
		'cases' => $GLOBALS['meeting_legacy_zoom_cases'],
	], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
} catch ( Throwable $throwable ) {
	fwrite( STDERR, 'Legacy Zoom persistence fixture failed: ' . $throwable->getMessage() . PHP_EOL );
	exit( 1 );
}
