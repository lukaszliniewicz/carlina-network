<?php
/**
 * Stateful composition tests for called-poll meeting completion.
 *
 * This fixture loads the real Meetings, Activity, Resource Lock, and Outbox
 * services. WordPress, BuddyPress, and the outbox SQL edge are local doubles;
 * no provider or live database is contacted.
 *
 * Run with: php tests/meeting_completion_composition_test.php [--case=healthy]
 */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );

$completionRoot = getenv( 'IARF_MEETING_COMPLETION_TEST_ROOT' );
if ( ! is_string( $completionRoot ) || '' === $completionRoot ) $completionRoot = dirname( __DIR__ );
$completionRoot = realpath( $completionRoot ) ?: $completionRoot;
$completionCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $completionArg ) {
	if ( str_starts_with( $completionArg, '--case=' ) ) $completionCase = substr( $completionArg, 7 );
}

putenv( 'IARF_MEETING_CREATION_TEST_ROOT=' . $completionRoot );
if ( ! defined( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY' ) ) define( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY', true );
if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once $completionRoot . '/tests/meeting_creation_persistence_test.php';

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( string $hook, array $args = [] ): false { unset( $hook, $args ); return false; }
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( int $timestamp, string $hook, array $args = [], bool $wpError = false ): bool {
		unset( $wpError );
		$GLOBALS['meeting_completion_cron_events'][] = [ 'timestamp' => $timestamp, 'hook' => $hook, 'args' => $args ];
		return true;
	}
}

require_once $completionRoot . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php';
require_once $completionRoot . '/wp-content/plugins/iarf-network/inc/services/class-poll-completion-outbox.php';

/** Strict in-memory adapter for the outbox statements used by the real worker. */
final class Meeting_Completion_Outbox_DB {
	private Meeting_Creation_Fixture_DB $base;
	public array $jobs = [];
	public array $measurements = [ 'reads' => 0, 'writes' => 0, 'claims' => 0, 'heartbeats' => 0, 'finishes' => 0 ];
	public ?int $lose_heartbeat_at = null;

	public function __construct( Meeting_Creation_Fixture_DB $base ) { $this->base = $base; }
	public function &__get( string $name ): mixed { return $this->base->{$name}; }
	public function __set( string $name, mixed $value ): void { $this->base->{$name} = $value; }
	public function __isset( string $name ): bool { return isset( $this->base->{$name} ); }
	public function __call( string $name, array $arguments ): mixed { return $this->base->{$name}( ...$arguments ); }

	private function table(): string { return $this->base->prefix . 'iarf_poll_completion_outbox'; }
	private function normalize_sql( string $sql ): string { return preg_replace( '/\s+/', ' ', trim( $sql ) ) ?? trim( $sql ); }
	private function note_read( string $sql, string $method ): void {
		$this->measurements['reads']++;
		$this->base->read_count++;
		$this->base->queries[] = [ 'method' => 'completion_outbox_' . $method, 'sql' => $sql ];
		$this->base->last_error = '';
	}
	private function note_write( string $sql, string $purpose ): void {
		$this->measurements['writes']++;
		$this->base->write_count++;
		$this->base->queries[] = [ 'method' => 'completion_outbox_query', 'sql' => $sql ];
		$this->base->last_error = '';
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'outbox_write', 'purpose' => $purpose ];
	}
	private function parse_job_id( string $sql ): ?int {
		return preg_match( '/\bWHERE id = (\d+)\b/i', $sql, $match ) ? (int) $match[1] : null;
	}
	private function parse_quoted( string $sql, string $field ): ?string {
		$pattern = '/\b' . preg_quote( $field, '/' ) . " = '((?:''|[^'])*)'/i";
		return preg_match( $pattern, $sql, $match ) ? str_replace( "''", "'", $match[1] ) : null;
	}
	private function fail_unrecognized_sql(): never { throw new RuntimeException( 'Unrecognized meeting completion outbox SQL.' ); }

	public function get_row( string $sql ): mixed {
		if ( ! str_contains( $sql, $this->table() ) ) return $this->base->get_row( $sql );
		$normalized = $this->normalize_sql( $sql );
		if ( ! preg_match( '/^SELECT \* FROM ' . preg_quote( $this->table(), '/' ) . ' WHERE id = \d+$/i', $normalized ) ) $this->fail_unrecognized_sql();
		$this->note_read( $sql, 'get_row' );
		$id = $this->parse_job_id( $normalized );
		return null !== $id && isset( $this->jobs[$id] ) ? clone $this->jobs[$id] : null;
	}

	public function get_results( string $sql ): mixed {
		if ( ! str_contains( $sql, $this->table() ) ) return $this->base->get_results( $sql );
		$normalized = $this->normalize_sql( $sql );
		if ( ! preg_match( '/^SELECT effect, requested, state FROM ' . preg_quote( $this->table(), '/' ) . " WHERE call_identity = '(?:''|[^'])*'$/i", $normalized ) ) $this->fail_unrecognized_sql();
		$this->note_read( $sql, 'get_results' );
		$identity = $this->parse_quoted( $normalized, 'call_identity' );
		$rows = [];
		foreach ( $this->jobs as $job ) {
			if ( (string) $job->call_identity === (string) $identity ) $rows[] = (object) [ 'effect' => $job->effect, 'requested' => $job->requested, 'state' => $job->state ];
		}
		return $rows;
	}

	public function get_var( string $sql ): mixed {
		if ( ! str_contains( $sql, $this->table() ) ) return $this->base->get_var( $sql );
		$normalized = $this->normalize_sql( $sql );
		if ( ! preg_match( '/^SELECT COUNT\(\*\) FROM ' . preg_quote( $this->table(), '/' ) . " WHERE id = \d+ AND state = 'running' AND lease_token = '(?:''|[^'])*'$/i", $normalized ) ) $this->fail_unrecognized_sql();
		$this->note_read( $sql, 'get_var' );
		$id = $this->parse_job_id( $normalized );
		$token = $this->parse_quoted( $normalized, 'lease_token' );
		$job = null !== $id ? ( $this->jobs[$id] ?? null ) : null;
		return is_object( $job ) && 'running' === $job->state && (string) $job->lease_token === (string) $token ? 1 : 0;
	}

	public function query( string $sql ): mixed {
		if ( ! str_contains( $sql, $this->table() ) ) return $this->base->query( $sql );
		$normalized = $this->normalize_sql( $sql );
		$id = $this->parse_job_id( $normalized );
		if ( null === $id ) $this->fail_unrecognized_sql();

		if ( str_contains( $normalized, 'attempts = attempts + 1' ) ) {
			if ( ! preg_match( '/^UPDATE ' . preg_quote( $this->table(), '/' ) . " SET state = 'running', lease_token = '[a-f0-9]{64}', locked_at = UTC_TIMESTAMP\(\), attempts = attempts \+ 1, updated_at = UTC_TIMESTAMP\(\) WHERE id = \d+ AND /i", $normalized ) ) $this->fail_unrecognized_sql();
			foreach ( [ "state IN ('queued','retryable')", 'next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP()', 'state = \'running\' AND locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . IARF_Poll_Completion_Outbox::LEASE_SECONDS . ' SECOND)' ] as $required ) {
				if ( ! str_contains( $normalized, $required ) ) $this->fail_unrecognized_sql();
			}
			$this->note_write( $sql, 'claim' );
			$this->measurements['claims']++;
			$token = $this->parse_quoted( $normalized, 'lease_token' );
			$job = $this->jobs[$id] ?? null;
			if ( ! is_object( $job ) ) return 0;
			$now = time();
			$due = null === $job->next_attempt_at || '' === (string) $job->next_attempt_at || ( strtotime( (string) $job->next_attempt_at ) !== false && strtotime( (string) $job->next_attempt_at ) <= $now );
			$queued = in_array( (string) $job->state, [ 'queued', 'retryable' ], true ) && $due;
			$staleRunning = 'running' === (string) $job->state && strtotime( (string) ( $job->locked_at ?? '' ) ) < $now - IARF_Poll_Completion_Outbox::LEASE_SECONDS;
			if ( ! $queued && ! $staleRunning ) return 0;
			$job->state = 'running';
			$job->lease_token = $token;
			$job->locked_at = gmdate( 'Y-m-d H:i:s' );
			$job->attempts = (int) $job->attempts + 1;
			$job->updated_at = gmdate( 'Y-m-d H:i:s' );
			return 1;
		}

		if ( str_contains( $normalized, 'SET locked_at = UTC_TIMESTAMP()' ) ) {
			if ( ! preg_match( '/^UPDATE ' . preg_quote( $this->table(), '/' ) . " SET locked_at = UTC_TIMESTAMP\(\), updated_at = UTC_TIMESTAMP\(\) WHERE id = \d+ AND state = 'running' AND lease_token = '[a-f0-9]{64}'$/i", $normalized ) ) $this->fail_unrecognized_sql();
			$this->note_write( $sql, 'heartbeat' );
			$this->measurements['heartbeats']++;
			$token = $this->parse_quoted( $normalized, 'lease_token' );
			$job = $this->jobs[$id] ?? null;
			if ( ! is_object( $job ) || 'running' !== (string) $job->state || (string) $job->lease_token !== (string) $token ) return 0;
			if ( null !== $this->lose_heartbeat_at && $this->measurements['heartbeats'] === $this->lose_heartbeat_at ) {
				$job->lease_token = 'competing-owner-token';
				return 0;
			}
			$job->locked_at = gmdate( 'Y-m-d H:i:s' );
			$job->updated_at = gmdate( 'Y-m-d H:i:s' );
			return 1;
		}

		$this->fail_unrecognized_sql();
	}

	public function update( string $table, array $data, array $where, array $formats = [], array $whereFormats = [] ): mixed {
		if ( $table !== $this->table() ) return $this->base->update( $table, $data, $where, $formats, $whereFormats );
		unset( $formats, $whereFormats );
		$this->base->last_error = '';
		if ( array_keys( $where ) !== [ 'id', 'state', 'lease_token' ] || 'running' !== (string) $where['state'] ) $this->fail_unrecognized_sql();
		$this->measurements['writes']++;
		$this->measurements['finishes']++;
		$this->base->write_count++;
		$this->base->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where, 'purpose' => 'completion_finish' ];
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'outbox_write', 'purpose' => 'finish', 'state' => (string) ( $data['state'] ?? '' ) ];
		$job = $this->jobs[(int) $where['id']] ?? null;
		if ( ! is_object( $job ) || 'running' !== (string) $job->state || (string) $job->lease_token !== (string) $where['lease_token'] ) return 0;
		$changed = false;
		foreach ( $data as $key => $value ) {
			if ( ! property_exists( $job, (string) $key ) || $job->{$key} !== $value ) $changed = true;
			$job->{$key} = $value;
		}
		return $changed ? 1 : 0;
	}
}

function meeting_completion_assert( bool $condition, string $message ): void { meeting_creation_assert( $condition, $message ); }

function meeting_completion_reset( array $meetingOverrides = [] ): object {
	meeting_creation_reset();
	$GLOBALS['meeting_completion_cron_events'] = [];
	return meeting_creation_seed_meeting( array_merge( [
		'title' => 'Mutable canonical title',
		'description' => 'Mutable canonical description',
		'announcement' => 'Mutable canonical announcement',
		'publish_activity' => 1,
		'notify_all' => 1,
	], $meetingOverrides ) );
}

function meeting_completion_intent( array $overrides = [] ): array {
	return array_merge( [
		'meeting_id' => '500',
		'group_id' => '00042',
		'selected_start_at' => '2099-01-15 10:00:00',
		'meeting_title' => 'Frozen completion title',
		'meeting_description' => 'Frozen completion description',
		'announcement' => 'Frozen completion announcement',
		'duration_minutes' => 75,
		'timezone' => 'Europe/Warsaw',
		'notify_all' => true,
		'publish_activity' => true,
		'actor_user_id' => 77,
		'notification_subject' => 'Frozen schedule subject',
		'calendar' => [ 'export_to_calendar' => true, 'category_id' => 7, 'audience' => 'public', 'share_zoom' => true ],
	], $overrides );
}

function meeting_completion_error_data( mixed $result ): array {
	return is_wp_error( $result ) && is_array( $result->get_error_data() ) ? $result->get_error_data() : [];
}

function meeting_completion_assert_error( mixed $result, string $code, int $status, ?bool $retryable = null ): void {
	meeting_completion_assert( is_wp_error( $result ), "expected {$code} WP_Error" );
	meeting_completion_assert( $code === $result->get_error_code(), "expected {$code}; got " . $result->get_error_code() );
	$data = meeting_completion_error_data( $result );
	meeting_completion_assert( $status === (int) ( $data['status'] ?? 0 ), "{$code} returned the wrong status" );
	if ( null !== $retryable ) meeting_completion_assert( $retryable === ( $data['retryable'] ?? null ), "{$code} returned the wrong retryable flag" );
	$serialized = (string) wp_json_encode( [ $result->get_error_message(), $data ], JSON_INVALID_UTF8_SUBSTITUTE );
	foreach ( [ 'private fixture SQL diagnostic', 'private fixture read fault', 'competing-owner-token' ] as $private ) {
		meeting_completion_assert( ! str_contains( $serialized, $private ), "{$code} exposed private fixture diagnostics" );
	}
}

function meeting_completion_measurements(): array {
	$base = meeting_creation_effect_counts();
	$db = $GLOBALS['wpdb'];
	if ( $db instanceof Meeting_Completion_Outbox_DB ) $base['outbox'] = $db->measurements;
	return $base;
}

function meeting_completion_meeting_reads(): int {
	return count( array_filter( $GLOBALS['wpdb']->queries, static fn( array $query ): bool => str_contains( (string) ( $query['sql'] ?? '' ), 'iarf_group_meetings' ) && in_array( $query['method'] ?? '', [ 'get_row', 'get_results' ], true ) ) );
}

function meeting_completion_wrap_outbox_db(): Meeting_Completion_Outbox_DB {
	if ( ! $GLOBALS['wpdb'] instanceof Meeting_Creation_Fixture_DB ) throw new RuntimeException( 'Expected the creation fixture DB before outbox wrapping.' );
	$wrapper = new Meeting_Completion_Outbox_DB( $GLOBALS['wpdb'] );
	$GLOBALS['wpdb'] = $wrapper;
	return $wrapper;
}

function meeting_completion_seed_job( Meeting_Completion_Outbox_DB $db, int $id, string $effect, array $overrides = [] ): object {
	$intent = meeting_completion_intent( [ 'call_identity' => 'completion-fixture-call-1', 'effect_identity' => 'completion-fixture-effect-1' ] );
	$row = (object) array_merge( [
		'id' => $id,
		'poll_id' => 700,
		'meeting_id' => 500,
		'effect' => $effect,
		'requested' => 1,
		'state' => 'queued',
		'attempts' => 0,
		'next_attempt_at' => null,
		'locked_at' => null,
		'lease_token' => null,
		'last_error_code' => '',
		'last_error' => '',
		'completed_at' => null,
		'updated_at' => '2026-10-01 00:00:00',
		'intent' => (string) wp_json_encode( $intent ),
		'call_identity' => 'completion-fixture-call-1',
	], $overrides );
	$db->jobs[$id] = $row;
	return clone $row;
}

function meeting_completion_process( string $effect, array $intent, $leaseGuard = null ): mixed {
	try {
		return ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, $effect, $intent, $leaseGuard );
	} catch ( Throwable $throwable ) {
		throw new RuntimeException( 'Completion facade threw instead of returning a safe outcome.', 0, $throwable );
	}
}

function meeting_completion_run_healthy(): void {
	$meeting = meeting_completion_reset( [ 'id' => '500', 'group_id' => '42' ] );
	$intent = meeting_completion_intent();
	$meetingBefore = get_object_vars( $GLOBALS['wpdb']->meetings[500] );
	$activityResult = meeting_completion_process( 'activity', $intent );
	meeting_completion_assert( ! is_wp_error( $activityResult ), 'healthy activity completion failed' );
	$stored = $GLOBALS['wpdb']->meetings[500];
	$activityId = (int) $stored->activity_id;
	$activity = $GLOBALS['wpdb']->activities[$activityId] ?? null;
	meeting_completion_assert( $activityId > 0 && is_object( $activity ), 'healthy activity completion did not persist and link one source' );
	meeting_completion_assert( 'groups' === $activity->component && 'new_group_meeting' === $activity->type && 42 === (int) $activity->item_id && 500 === (int) $activity->secondary_item_id, 'healthy source used the wrong group/meeting identity' );
	meeting_completion_assert( 'Frozen completion announcement' === $activity->content && str_contains( $activity->action, 'Frozen completion title' ), 'activity projection did not use immutable completion text' );
	meeting_completion_assert( 'Mutable canonical title' === $stored->title && 'Mutable canonical announcement' === $stored->announcement, 'completion projection mutated canonical meeting content' );
	meeting_completion_assert( $meetingBefore['title'] === $stored->title && $meetingBefore['announcement'] === $stored->announcement, 'activity completion changed live primary fields' );
	meeting_completion_assert( 1 === count( $GLOBALS['meeting_creation_effects']['activity_adds'] ) && 1 === count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'healthy activity factory or deferred mention scan did not happen exactly once' );
	$activityMeta = $GLOBALS['meeting_creation_effects']['activity_meta'][$activityId] ?? [];
	meeting_completion_assert( 500 === (int) ( $activityMeta['iarf_meeting_id'] ?? 0 ) && 'Frozen completion title' === ( $activityMeta['iarf_topic_title'] ?? '' ) && 1 === (int) ( $activityMeta['_iarf_notify_all'] ?? 0 ) && 1 === (int) ( $activityMeta['_iarf_suppress_email'] ?? 0 ), 'activity metadata did not preserve the frozen meeting identity/notification flags' );
	$activityAttempts = $GLOBALS['meeting_creation_effects']['activity_attempts'][0] ?? [];
	$expectedAction = '<a href="/member/77">Member</a> created a meeting in the group <a href="/groups/42/">Fixture group 42</a>: Frozen completion title';
	meeting_completion_assert( $expectedAction === ( $activityAttempts['action'] ?? null ) && 'Frozen completion announcement' === ( $activityAttempts['content'] ?? null ) && 'groups' === ( $activityAttempts['component'] ?? null ) && 'new_group_meeting' === ( $activityAttempts['type'] ?? null ) && 42 === (int) ( $activityAttempts['item_id'] ?? 0 ) && 500 === (int) ( $activityAttempts['secondary_item_id'] ?? 0 ) && 77 === (int) ( $activityAttempts['user_id'] ?? 0 ), 'activity factory payload did not exactly reflect frozen completion values' );
	$meetingChangedHooks = array_values( array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => 'iarf_group_meeting_changed' === $hook['hook'] ) );
	meeting_completion_assert( 1 === count( $meetingChangedHooks ) && [ 500, 'scheduled' ] === ( $meetingChangedHooks[0]['args'] ?? null ), 'activity completion did not emit its exact scheduled-change hook once' );
	meeting_completion_assert( 0 === count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'activity-only completion unexpectedly queued email' );
	$activityObservation = [
		'result_sha256' => hash( 'sha256', (string) wp_json_encode( $activityResult, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
		'activity_id' => $activityId,
		'source_row' => meeting_creation_row_snapshot( $activity ),
		'metadata' => $activityMeta,
		'factory_arguments' => $activityAttempts,
		'meeting_changed_hook_arguments' => $meetingChangedHooks[0]['args'],
		'pointer' => (int) $stored->activity_id,
		'canonical_title' => $stored->title,
		'canonical_announcement' => $stored->announcement,
		'activity_effect_count' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ),
		'mention_scan_count' => count( $GLOBALS['meeting_creation_effects']['mention_scans'] ),
	];
	$activityMeasurements = meeting_completion_measurements();

	if ( class_exists( 'IARF_Meeting_Completion_Service', false ) ) {
		$source = clone $GLOBALS['wpdb']->meetings[500];
		$source->activity_id = 811;
		$source->calendar_event_id = 912;
		$source->zoom_meeting_id = 'live-zoom-identity';
		$projection = ( new IARF_Meeting_Completion_Service() )->snapshot( $source, $intent );
		meeting_completion_assert( 'Frozen completion title' === $projection->title && 'Frozen completion announcement' === $projection->announcement && 'Europe/Warsaw' === $projection->timezone && 75 === (int) $projection->duration_minutes, 'public snapshot did not copy frozen scheduled fields' );
		meeting_completion_assert( 811 === (int) $projection->activity_id && 912 === (int) $projection->calendar_event_id && 'live-zoom-identity' === $projection->zoom_meeting_id, 'snapshot replaced live provider/source references' );
		meeting_completion_assert( 1 === (int) $projection->export_to_calendar && 7 === (int) $projection->calendar_category_id && 'public' === $projection->calendar_audience && 1 === (int) $projection->share_zoom_with_calendar, 'snapshot did not copy the immutable Calendar configuration' );
		$projection->title = 'mutated clone only';
		meeting_completion_assert( 'Mutable canonical title' === $source->title && 'Mutable canonical title' === $GLOBALS['wpdb']->meetings[500]->title, 'snapshot clone mutation changed canonical content' );
	}

	meeting_completion_reset();
	$notification = meeting_completion_process( 'notification', $intent );
	meeting_completion_assert( ! is_wp_error( $notification ) && [ 'status' => 'accepted' ] === $notification, 'healthy notification completion did not return queue acceptance' );
	meeting_completion_assert( 1 === count( $GLOBALS['meeting_creation_effects']['notifications'] ) && 1 === count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'healthy notification completion did not create one source and queue once' );
	$queued = $GLOBALS['meeting_creation_effects']['notifications'][0];
	$context = $queued['context'] ?? [];
	meeting_completion_assert( 'iarf_async_group_notification' === ( $queued['hook'] ?? '' ) && 'meeting_schedule' === ( $context['occurrence_kind'] ?? '' ) && 500 === (int) ( $context['meeting_id'] ?? 0 ) && 2 === (int) ( $context['occurrence_version'] ?? 0 ), 'notification queue lost its occurrence identity' );
	meeting_completion_assert( ( $context['announcement_snapshot'] ?? null ) === 'Frozen completion announcement' && hash( 'sha256', 'Frozen completion announcement' ) === (string) ( $context['announcement_sha256'] ?? '' ) && '2099-01-15T10:00:00Z' === ( $context['start_at'] ?? null ) && ( $context['notification_subject'] ?? null ) === 'Frozen schedule subject', 'notification context did not use the frozen announcement/date/subject' );
	$notificationActivityId = (int) $GLOBALS['wpdb']->meetings[500]->activity_id;
	meeting_completion_assert( $notificationActivityId > 0 && $notificationActivityId === (int) ( $GLOBALS['meeting_creation_effects']['activity_adds'][0] ?? 0 ) && 1 === count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'notification queue ran before the activity reference/mention scan was settled' );
	$queueObservations = $GLOBALS['meeting_creation_effects']['durable_state_at_queues'];
	$queueState = $queueObservations[array_key_last( $queueObservations )] ?? [];
	meeting_completion_assert( $notificationActivityId === (int) ( $queueState['meeting_activity_id'] ?? 0 ) && true === ( $queueState['source_exists'] ?? false ), 'notification queue observation preceded durable source/reference persistence' );
	$notificationObservation = [ 'response' => $notification, 'context' => $context, 'queue_entry' => $queued, 'queue_durable_state' => $queueState, 'activity_id' => $notificationActivityId, 'source_row' => meeting_creation_row_snapshot( $GLOBALS['wpdb']->activities[$notificationActivityId] ), 'queue_count' => count( $GLOBALS['meeting_creation_effects']['notifications'] ) ];
	$notificationMeasurements = meeting_completion_measurements();

	meeting_completion_reset( [ 'publish_activity' => 0 ] );
	$suppressedIntent = meeting_completion_intent( [ 'publish_activity' => false ] );
	$suppressed = meeting_completion_process( 'activity', $suppressedIntent );
	meeting_completion_assert( ! is_wp_error( $suppressed ) && [ 'activity_id' => 0, 'suppressed' => true ] === $suppressed && 0 === count( $GLOBALS['meeting_creation_effects']['activity_adds'] ) && 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'disabled activity publication did not remain suppressed' );
	$observationSuppressed = [ 'success' => ! is_wp_error( $suppressed ), 'activity_adds' => 0, 'activity_pointer' => 0, 'measurements' => meeting_completion_measurements() ];

	meeting_completion_reset( [ 'activity_id' => 842 ] );
	meeting_creation_seed_activity( 842, [ 'content' => 'Old linked activity body', 'action' => 'Old linked activity action' ] );
	$existing = meeting_completion_process( 'activity', $intent );
	meeting_completion_assert( ! is_wp_error( $existing ) && 842 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && 0 === count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'healthy existing activity did not update in place' );
	meeting_completion_assert( 'Frozen completion announcement' === $GLOBALS['wpdb']->activities[842]->content && str_contains( $GLOBALS['wpdb']->activities[842]->action, 'Frozen completion title' ) && 1 === count( $GLOBALS['meeting_creation_effects']['activity_saves'] ), 'existing activity projection did not apply the frozen content once' );
	$existingObservation = [ 'activity_id' => 842, 'content' => $GLOBALS['wpdb']->activities[842]->content, 'action' => $GLOBALS['wpdb']->activities[842]->action, 'activity_adds' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'activity_saves' => count( $GLOBALS['meeting_creation_effects']['activity_saves'] ), 'measurements' => meeting_completion_measurements() ];

	meeting_completion_reset();
	meeting_creation_seed_activity( 843, [ 'content' => 'Retained source before lock', 'action' => 'Retained action before lock' ] );
	$GLOBALS['wpdb']->after_lock = static function( Meeting_Creation_Fixture_DB $db ): bool { $db->meetings[500]->activity_id = 843; return true; };
	$lockedPointer = meeting_completion_process( 'activity', $intent );
	meeting_completion_assert( ! is_wp_error( $lockedPointer ) && 843 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && 0 === count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'activity completion did not reuse the source pointer observed under its lock' );
	meeting_completion_assert( 'Frozen completion announcement' === $GLOBALS['wpdb']->activities[843]->content && 'Mutable canonical announcement' === $GLOBALS['wpdb']->meetings[500]->announcement && 1 === count( $GLOBALS['meeting_creation_effects']['activity_saves'] ), 'fresh locked pointer was not projected from immutable intent while preserving primary state' );
	$lockedPointerObservation = [ 'source_id' => 843, 'pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'source_content' => $GLOBALS['wpdb']->activities[843]->content, 'canonical_announcement' => $GLOBALS['wpdb']->meetings[500]->announcement, 'activity_adds' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'activity_saves' => count( $GLOBALS['meeting_creation_effects']['activity_saves'] ), 'measurements' => meeting_completion_measurements() ];
	$GLOBALS['meeting_creation_cases']['healthy'] = [ 'activity' => $activityObservation, 'activity_measurements' => $activityMeasurements, 'notification' => $notificationObservation, 'notification_measurements' => $notificationMeasurements, 'suppressed' => $observationSuppressed, 'existing_activity' => $existingObservation ];
	$GLOBALS['meeting_creation_cases']['healthy']['locked_pointer_adoption'] = $lockedPointerObservation;
}

function meeting_completion_run_stale(): void {
	$observations = [];
	$mutations = [ 'cancel' => [ 'status' => 'cancelled' ], 'date' => [ 'start_at' => '2099-01-16 11:00:00' ], 'group' => [ 'group_id' => 43 ] ];
	foreach ( [ 'activity', 'notification' ] as $effect ) {
		foreach ( $mutations as $mutation => $changes ) {
			meeting_completion_reset();
			$intent = meeting_completion_intent();
			$GLOBALS['wpdb']->after_lock = static function( Meeting_Creation_Fixture_DB $db ) use ( $changes ): bool {
				foreach ( $changes as $key => $value ) $db->meetings[500]->{$key} = $value;
				return true;
			};
			$before = meeting_creation_row_snapshot( $GLOBALS['wpdb']->meetings[500] );
			$result = meeting_completion_process( $effect, $intent );
			$expectedCodes = isset( $changes['group_id'] ) ? [ 'meeting_not_found' ] : ( isset( $changes['start_at'] ) ? [ 'meeting_completion_mismatch' ] : [ 'meeting_not_scheduled' ] );
			meeting_completion_assert( is_wp_error( $result ) && in_array( $result->get_error_code(), $expectedCodes, true ), 'stale completion returned the wrong scope/date/status error' );
			$expectedStatus = isset( $changes['group_id'] ) ? 404 : 409;
			meeting_completion_assert( $expectedStatus === meeting_creation_error_status( $result ) && false === ( meeting_completion_error_data( $result )['retryable'] ?? null ), 'stale completion returned the wrong status/retryability' );
			meeting_completion_assert( $before['title'] === $GLOBALS['wpdb']->meetings[500]->title && $changes === array_intersect_key( get_object_vars( $GLOBALS['wpdb']->meetings[500] ), $changes ), 'stale operation overwrote canonical meeting content/scope' );
			meeting_completion_assert( [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && [] === $GLOBALS['meeting_creation_effects']['activity_saves'] && [] === $GLOBALS['meeting_creation_effects']['index_sync'] && [] === $GLOBALS['meeting_creation_effects']['notifications'] && [] === $GLOBALS['meeting_creation_effects']['mention_scans'], 'stale completion performed activity or notification work' );
			$changedHooks = array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => 'iarf_group_meeting_changed' === $hook['hook'] );
			$meetingWrites = array_filter( $GLOBALS['wpdb']->updates, static fn( array $update ): bool => 'wp_iarf_group_meetings' === ( $update['table'] ?? '' ) );
			meeting_completion_assert( [] === $changedHooks && [] === $meetingWrites, 'stale completion wrote the meeting or emitted its scheduled-change hook' );
			meeting_completion_assert( 0 === array_sum( $GLOBALS['wpdb']->locks ), 'stale completion left a resource lock held' );
			$observations[$effect . '_' . $mutation] = [ 'error' => $result->get_error_code(), 'meeting_status' => (string) $GLOBALS['wpdb']->meetings[500]->status, 'meeting_group_id' => (int) $GLOBALS['wpdb']->meetings[500]->group_id, 'meeting_start_at' => $GLOBALS['wpdb']->meetings[500]->start_at, 'side_effects' => meeting_completion_measurements() ];
		}
	}

	meeting_completion_reset();
	$withoutExpectedDate = meeting_completion_intent();
	unset( $withoutExpectedDate['selected_start_at'] );
	$GLOBALS['wpdb']->after_lock = static function( Meeting_Creation_Fixture_DB $db ): bool { $db->meetings[500]->start_at = '2099-01-16 10:00:00'; return true; };
	$omittedDate = meeting_completion_process( 'activity', $withoutExpectedDate );
	meeting_completion_assert_error( $omittedDate, 'meeting_completion_mismatch', 409, false );
	meeting_completion_assert( [] === $GLOBALS['meeting_creation_effects']['activity_adds'], 'missing expected date allowed a different locked occurrence to run' );

	if ( class_exists( 'IARF_Meeting_Completion_Service', false ) ) {
		foreach ( [ 'cancel' => [ 'status' => 'cancelled' ], 'date' => [ 'start_at' => '2099-01-16 11:00:00' ] ] as $name => $changes ) {
			meeting_completion_reset();
			$ownerCallbackCalls = 0;
			$GLOBALS['wpdb']->after_lock = static function( Meeting_Creation_Fixture_DB $db ) use ( $changes ): bool { foreach ( $changes as $key => $value ) $db->meetings[500]->{$key} = $value; return true; };
			$ownerResult = ( new IARF_Meeting_Completion_Service() )->process( 500, 'calendar', meeting_completion_intent(), null, [ 'calendar' => static function() use ( &$ownerCallbackCalls ): array { $ownerCallbackCalls++; return [ 'synthetic_calendar' => true ]; } ] );
			$expectedOwnerCode = isset( $changes['status'] ) ? 'meeting_not_scheduled' : 'meeting_completion_mismatch';
			meeting_completion_assert_error( $ownerResult, $expectedOwnerCode, 409, false );
			meeting_completion_assert( 0 === $ownerCallbackCalls && [] === $GLOBALS['meeting_creation_effects']['calendar_calls'], 'stale Calendar protocol invoked its stand-in callback or real provider path' );
			$observations['calendar_callback_' . $name] = [ 'error' => $ownerResult->get_error_code(), 'callback_calls' => $ownerCallbackCalls, 'real_calendar_calls' => 0 ];
		}
	}
	$GLOBALS['meeting_creation_cases']['stale'] = $observations;
}

function meeting_completion_run_read_fault(): void {
	$initialModes = [
		'diagnostic' => [ 'result' => null, 'error' => 'private fixture SQL diagnostic' ],
		'throw' => [ 'throw' => true ],
		'malformed' => [ 'result' => 'not-a-row' ],
		'incomplete' => [ 'result' => (object) [ 'id' => 500, 'group_id' => 42, 'status' => 'scheduled' ] ],
		'null_start' => [ 'result' => (object) [ 'id' => 500, 'group_id' => 42, 'status' => 'scheduled', 'start_at' => null ] ],
		'false_start' => [ 'result' => (object) [ 'id' => 500, 'group_id' => 42, 'status' => 'scheduled', 'start_at' => false ] ],
	];
	$observations = [];
	foreach ( $initialModes as $mode => $fault ) {
		meeting_completion_reset();
		$GLOBALS['wpdb']->read_modes['meeting'][] = $fault;
		$result = meeting_completion_process( 'activity', meeting_completion_intent() );
		$expectedCode = 'null_start' === $mode ? 'meeting_not_scheduled' : 'meeting_read_failed';
		$expectedStatus = 'null_start' === $mode ? 409 : 503;
		$expectedRetryable = 'null_start' === $mode ? false : true;
		meeting_completion_assert_error( $result, $expectedCode, $expectedStatus, $expectedRetryable );
		meeting_completion_assert( [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && [] === $GLOBALS['meeting_creation_effects']['notifications'] && 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, "initial {$mode} source read dispatched effects or changed the reference" );
		$observations['initial_' . $mode] = [ 'error' => $result->get_error_code(), 'source_id' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'measurements' => meeting_completion_measurements() ];
	}

	foreach ( [ 'error' => [ 'error' => 'private fixture SQL diagnostic' ], 'missing' => [ 'result' => null ], 'malformed' => [ 'result' => [] ] ] as $mode => $fault ) {
		meeting_completion_reset();
		$GLOBALS['wpdb']->after_lock = static function( Meeting_Creation_Fixture_DB $db ) use ( $fault ): bool { $db->read_modes['meeting'][] = $fault; return true; };
		$result = meeting_completion_process( 'notification', meeting_completion_intent() );
		meeting_completion_assert( is_wp_error( $result ) && in_array( $result->get_error_code(), [ 'meeting_read_failed', 'meeting_not_found' ], true ), "second notification read {$mode} did not return a safe read error" );
		meeting_completion_assert( [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && [] === $GLOBALS['meeting_creation_effects']['notifications'], "second notification read {$mode} fault allowed dispatch" );
		meeting_completion_assert( ! is_callable( $GLOBALS['wpdb']->after_lock ) && [] === ( $GLOBALS['wpdb']->read_modes['meeting'] ?? [] ), "second notification read {$mode} hook was not consumed" );
		$observations['second_' . $mode] = [ 'error' => $result->get_error_code(), 'measurements' => meeting_completion_measurements() ];
	}

	foreach ( [ 'meeting_id' => 501, 'group_id' => 43, 'selected_start_at' => 'not-a-date' ] as $key => $value ) {
		meeting_completion_reset();
		$intent = meeting_completion_intent( [ $key => $value ] );
		$result = meeting_completion_process( 'activity', $intent );
		meeting_completion_assert( is_wp_error( $result ) && 'completion_intent_invalid' === $result->get_error_code() && 409 === meeting_creation_error_status( $result ), "invalid completion intent {$key} was not rejected" );
		meeting_completion_assert( [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, "invalid completion intent {$key} caused a side effect" );
		$observations['intent_' . $key] = [ 'error' => $result->get_error_code(), 'measurements' => meeting_completion_measurements() ];
	}
	$GLOBALS['meeting_creation_cases']['read_fault'] = $observations;
}

function meeting_completion_run_lease(): void {
	$observations = [];
	meeting_completion_reset();
	$readsBefore = $GLOBALS['wpdb']->read_count;
	$lostBeforeRead = meeting_completion_process( 'activity', meeting_completion_intent(), static fn(): bool => false );
	meeting_completion_assert_error( $lostBeforeRead, 'completion_lease_lost', 409, true );
	meeting_completion_assert( $readsBefore === $GLOBALS['wpdb']->read_count && [] === $GLOBALS['meeting_creation_effects']['activity_adds'], 'lease loss before initial read did not stop all work' );
	$observations['before_read'] = [ 'error' => $lostBeforeRead->get_error_code(), 'meeting_reads' => meeting_completion_meeting_reads() ];

	meeting_completion_reset();
	$guardCalls = 0;
	$lostInsideLock = meeting_completion_process( 'activity', meeting_completion_intent(), static function() use ( &$guardCalls ): bool { return ++$guardCalls < 2; } );
	meeting_completion_assert_error( $lostInsideLock, 'completion_lease_lost', 409, true );
	meeting_completion_assert( 2 === $guardCalls && [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && 0 === array_sum( $GLOBALS['wpdb']->locks ), 'lease loss inside the resource lock did not stop effects/release the lock' );
	$observations['inside_lock'] = [ 'error' => $lostInsideLock->get_error_code(), 'guard_calls' => $guardCalls, 'measurements' => meeting_completion_measurements() ];

	meeting_completion_reset();
	$GLOBALS['wpdb']->lock_modes[] = 'busy';
	$busy = meeting_completion_process( 'activity', meeting_completion_intent(), static fn(): bool => true );
	meeting_completion_assert_error( $busy, 'completion_resource_busy', 409, true );
	meeting_completion_assert( [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && 0 === array_sum( $GLOBALS['wpdb']->locks ), 'busy resource lock ran the effect or remained held' );
	$observations['busy'] = [ 'error' => $busy->get_error_code(), 'measurements' => meeting_completion_measurements() ];

	meeting_completion_reset();
	$GLOBALS['wpdb']->release_modes = [ 'success', 'throw' ];
	$release = meeting_completion_process( 'activity', meeting_completion_intent() );
	meeting_completion_assert_error( $release, 'completion_resource_release_failed', 503, true );
	$releaseData = meeting_completion_error_data( $release );
	meeting_completion_assert( true === ( $releaseData['resource_lock_release_failed'] ?? false ) && true === ( $releaseData['reconciliation_required'] ?? false ), 'resource-lock release failure lost its reconciliation flags' );
	meeting_completion_assert( (int) $GLOBALS['wpdb']->meetings[500]->activity_id > 0 && 1 === count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'release failure lost a successfully persisted activity/reference' );
	$observations['release'] = [ 'error' => $release->get_error_code(), 'reconciliation_required' => (bool) ( $releaseData['reconciliation_required'] ?? false ), 'resource_lock_release_failed' => (bool) ( $releaseData['resource_lock_release_failed'] ?? false ), 'activity_id' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'measurements' => meeting_completion_measurements() ];
	$GLOBALS['meeting_creation_cases']['lease'] = $observations;
}

function meeting_completion_run_outbox(): void {
	$observations = [];
	meeting_completion_reset();
	$db = meeting_completion_wrap_outbox_db();
	meeting_completion_seed_job( $db, 801, 'activity' );
	meeting_completion_seed_job( $db, 802, 'notification' );
	$GLOBALS['wpdb']->faults['update:activity_link'][] = 'zero_drop';
	IARF_Poll_Completion_Outbox::process_scheduled_effect( 801 );
	$activityJob = $db->jobs[801];
	meeting_completion_assert( 'retryable' === $activityJob->state && 1 === (int) $activityJob->attempts, 'activity link failure did not enter the outbox retry state' );
	$createdActivityId = (int) ( $GLOBALS['meeting_creation_effects']['activity_adds'][0] ?? 0 );
	meeting_completion_assert( $createdActivityId > 0 && count( $GLOBALS['meeting_creation_effects']['activity_adds'] ) === 1 && 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && isset( $GLOBALS['wpdb']->activities[$createdActivityId] ), 'zero-drop activity link did not preserve its source without claiming the meeting pointer' );
	meeting_completion_assert( [] === $GLOBALS['meeting_creation_effects']['notifications'], 'failed activity link dispatched notification work' );
	$beforeDependencyWait = [ 'activity_adds' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'activity_saves' => count( $GLOBALS['meeting_creation_effects']['activity_saves'] ), 'mention_scans' => count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'notifications' => count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'hooks' => count( $GLOBALS['meeting_creation_effects']['hooks'] ), 'activity_pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id ];
	IARF_Poll_Completion_Outbox::process_scheduled_effect( 802 );
	meeting_completion_assert( 'queued' === $db->jobs[802]->state && 0 === (int) $db->jobs[802]->attempts && [] === $GLOBALS['meeting_creation_effects']['notifications'], 'notification dependency wait consumed an attempt or dispatched early' );
	$afterDependencyWait = [ 'activity_adds' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'activity_saves' => count( $GLOBALS['meeting_creation_effects']['activity_saves'] ), 'mention_scans' => count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'notifications' => count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'hooks' => count( $GLOBALS['meeting_creation_effects']['hooks'] ), 'activity_pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id ];
	meeting_completion_assert( $beforeDependencyWait === $afterDependencyWait, 'notification dependency wait invoked a Meetings callback or changed a durable reference' );
	$db->jobs[801]->next_attempt_at = '2000-01-01 00:00:00';
	IARF_Poll_Completion_Outbox::process_scheduled_effect( 801 );
	meeting_completion_assert( 'succeeded' === $db->jobs[801]->state && 2 === (int) $db->jobs[801]->attempts && $createdActivityId === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'activity retry did not adopt and link the retained source' );
	meeting_completion_assert( 1 === count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'activity retry created a duplicate source instead of adopting the retained one' );
	$db->jobs[802]->next_attempt_at = '2000-01-01 00:00:00';
	IARF_Poll_Completion_Outbox::process_scheduled_effect( 802 );
	meeting_completion_assert( 'succeeded' === $db->jobs[802]->state && 1 === count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'notification did not queue once after its activity prerequisite succeeded' );
	$terminalBefore = [ 'meeting_reads' => meeting_completion_meeting_reads(), 'adds' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'saves' => count( $GLOBALS['meeting_creation_effects']['activity_saves'] ), 'notifications' => count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'hooks' => count( $GLOBALS['meeting_creation_effects']['hooks'] ), 'activity_attempts' => (int) $db->jobs[801]->attempts, 'notification_attempts' => (int) $db->jobs[802]->attempts ];
	IARF_Poll_Completion_Outbox::process_scheduled_effect( 801 );
	IARF_Poll_Completion_Outbox::process_scheduled_effect( 802 );
	$terminalAfter = [ 'meeting_reads' => meeting_completion_meeting_reads(), 'adds' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ), 'saves' => count( $GLOBALS['meeting_creation_effects']['activity_saves'] ), 'notifications' => count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'hooks' => count( $GLOBALS['meeting_creation_effects']['hooks'] ), 'activity_attempts' => (int) $db->jobs[801]->attempts, 'notification_attempts' => (int) $db->jobs[802]->attempts ];
	meeting_completion_assert( $terminalBefore === $terminalAfter, 'terminal outbox replay repeated canonical reads or completion effects' );
	$observations['retry_and_dependency'] = [ 'activity_state' => $db->jobs[801]->state, 'activity_attempts' => (int) $db->jobs[801]->attempts, 'notification_state' => $db->jobs[802]->state, 'notification_attempts' => (int) $db->jobs[802]->attempts, 'activity_pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'source_count' => count( $GLOBALS['wpdb']->activities ), 'notification_count' => count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'terminal_replay_unchanged' => true, 'measurements' => meeting_completion_measurements() ];

	foreach ( [ 'cancel' => [ 'status' => 'cancelled' ], 'date' => [ 'start_at' => '2099-01-16 11:00:00' ] ] as $name => $changes ) {
		meeting_completion_reset();
		$db = meeting_completion_wrap_outbox_db();
		meeting_completion_seed_job( $db, 811, 'activity' );
		$GLOBALS['wpdb']->after_lock = static function( Meeting_Creation_Fixture_DB $base ) use ( $changes ): bool { foreach ( $changes as $key => $value ) $base->meetings[500]->{$key} = $value; return true; };
		IARF_Poll_Completion_Outbox::process_scheduled_effect( 811 );
		$expected = isset( $changes['status'] ) ? 'meeting_not_scheduled' : 'meeting_completion_mismatch';
		meeting_completion_assert( 'dead_letter' === $db->jobs[811]->state && $expected === $db->jobs[811]->last_error_code, "{$name} change after resource lock did not permanently reject the outbox effect" );
		meeting_completion_assert( [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && [] === $GLOBALS['meeting_creation_effects']['notifications'] && 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, "{$name} change after resource lock performed activity/notification effects" );
		$reads = meeting_completion_meeting_reads();
		IARF_Poll_Completion_Outbox::process_scheduled_effect( 811 );
		meeting_completion_assert( $reads === meeting_completion_meeting_reads() && 1 === (int) $db->jobs[811]->attempts, "terminal {$name} outbox replay re-entered the meeting service" );
		$observations['stale_' . $name] = [ 'state' => $db->jobs[811]->state, 'error' => $db->jobs[811]->last_error_code, 'attempts' => (int) $db->jobs[811]->attempts, 'meeting_reads_after_terminal_replay' => meeting_completion_meeting_reads(), 'measurements' => meeting_completion_measurements() ];
	}

	meeting_completion_reset();
	$db = meeting_completion_wrap_outbox_db();
	meeting_completion_seed_job( $db, 821, 'activity' );
	$db->lose_heartbeat_at = 3;
	IARF_Poll_Completion_Outbox::process_scheduled_effect( 821 );
	meeting_completion_assert( 3 === $db->measurements['heartbeats'] && 'running' === $db->jobs[821]->state && 'competing-owner-token' === $db->jobs[821]->lease_token, 'lost heartbeat did not establish a competing fence while preserving the running row' );
	meeting_completion_assert( [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && [] === $GLOBALS['meeting_creation_effects']['notifications'] && 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'lost heartbeat allowed completion effects or meeting reference writes' );
	meeting_completion_assert( 1 === (int) $db->jobs[821]->attempts && 0 === array_sum( $GLOBALS['wpdb']->locks ), 'old worker overwrote the competing lease or left a resource lock held' );
	$observations['heartbeat_fence'] = [ 'state' => $db->jobs[821]->state, 'attempts' => (int) $db->jobs[821]->attempts, 'competing_fence_retained' => 'competing-owner-token' === $db->jobs[821]->lease_token, 'heartbeats' => $db->measurements['heartbeats'], 'activity_adds' => 0, 'activity_pointer' => 0, 'measurements' => meeting_completion_measurements() ];
	$GLOBALS['meeting_creation_cases']['outbox'] = $observations;
}

function meeting_completion_run_case( string $case ): void {
	$allowed = [ 'all', 'healthy', 'stale', 'read_fault', 'lease', 'outbox' ];
	if ( ! in_array( $case, $allowed, true ) ) throw new RuntimeException( 'Unsupported case selector: ' . $case );
	$GLOBALS['meeting_creation_assertions'] = 0;
	$GLOBALS['meeting_creation_cases'] = [];
	$groups = [ 'healthy' => 'meeting_completion_run_healthy', 'stale' => 'meeting_completion_run_stale', 'read_fault' => 'meeting_completion_run_read_fault', 'lease' => 'meeting_completion_run_lease', 'outbox' => 'meeting_completion_run_outbox' ];
	foreach ( $groups as $name => $function ) if ( 'all' === $case || $case === $name ) $function();
}

try {
	meeting_completion_run_case( $completionCase );
	echo wp_json_encode( [ 'fixture' => 'meeting_completion_composition', 'root' => $completionRoot, 'case' => $completionCase, 'assertions' => $GLOBALS['meeting_creation_assertions'], 'cases' => $GLOBALS['meeting_creation_cases'] ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
} catch ( Throwable $throwable ) {
	fwrite( STDERR, 'Meeting completion composition fixture failed: ' . $throwable->getMessage() . PHP_EOL );
	exit( 1 );
}
