<?php
/**
 * Stateful persistence fixture for meeting-owned BuddyPress activity links.
 * The real Meetings, Read Store, Command Store, Resource Lock and Activity
 * services run against local WordPress/BuddyPress/wpdb doubles only.
 * No provider, browser, WordPress installation or live database is used.
 */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );

$meetingActivityRoot = getenv( 'IARF_MEETING_ACTIVITY_TEST_ROOT' );
if ( ! is_string( $meetingActivityRoot ) || '' === $meetingActivityRoot ) $meetingActivityRoot = dirname( __DIR__ );
$meetingActivityRoot = realpath( $meetingActivityRoot ) ?: $meetingActivityRoot;
$meetingActivityCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $meetingActivityArg ) {
	if ( str_starts_with( $meetingActivityArg, '--case=' ) ) $meetingActivityCase = substr( $meetingActivityArg, 7 );
}
if ( 'all' === $meetingActivityCase ) {
	$environmentCase = getenv( 'IARF_MEETING_ACTIVITY_CASE' );
	if ( is_string( $environmentCase ) && '' !== $environmentCase ) $meetingActivityCase = $environmentCase;
}

putenv( 'IARF_MEETING_CREATION_TEST_ROOT=' . $meetingActivityRoot );
if ( ! defined( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY' ) ) define( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY', true );
require_once __DIR__ . '/meeting_creation_persistence_test.php';
$meetingActivityOwnerPath = $meetingActivityRoot . '/wp-content/plugins/iarf-network/inc/services/class-meeting-activity-service.php';
if ( is_file( $meetingActivityOwnerPath ) ) require_once $meetingActivityOwnerPath;
$meetingActivityPublicationPath = $meetingActivityRoot . '/wp-content/plugins/iarf-network/inc/services/class-meeting-activity-publication-service.php';
if ( is_file( $meetingActivityPublicationPath ) ) require_once $meetingActivityPublicationPath;
require_once $meetingActivityRoot . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php';

/** Stand-in for WordPress's paragraph function: blank lines split paragraphs, and text that is already a paragraph is left as it is. */
function wpautop( string $text ): string {
	if ( str_starts_with( trim( $text ), '<p' ) ) return $text;
	$paragraphs = preg_split( "/\n\s*\n/", trim( $text ) ) ?: [];
	return implode( "\n", array_map( static fn( string $paragraph ): string => '<p>' . $paragraph . '</p>', $paragraphs ) );
}
function meeting_activity_assert( bool $condition, string $message ): void {
	$GLOBALS['meeting_activity_assertions']++;
	if ( ! $condition ) throw new RuntimeException( $message );
}

function meeting_activity_reset( array $meetingOverrides = [] ): object {
	meeting_creation_reset();
	$GLOBALS['meeting_activity_verified'] = [];
	return meeting_creation_seed_meeting( $meetingOverrides );
}

function meeting_activity_seed_source( int $activityId, int $groupId = 42, int $meetingId = 500, array $overrides = [] ): object {
	return meeting_creation_seed_activity( $activityId, array_merge( [ 'item_id' => $groupId, 'secondary_item_id' => $meetingId ], $overrides ) );
}

function meeting_activity_factory( object $meeting ): int|false|WP_Error|array {
	return bp_activity_add( [
		'action' => 'Synthetic activity for meeting ' . (int) $meeting->id,
		'content' => (string) ( $meeting->announcement ?? '' ),
		'component' => 'groups',
		'type' => 'new_group_meeting',
		'item_id' => (int) $meeting->group_id,
		'secondary_item_id' => (int) $meeting->id,
		'user_id' => (int) ( $meeting->completion_actor_user_id ?? get_current_user_id() ),
		'hide_sitewide' => true,
	] );
}

function meeting_activity_prepare_direct( int $groupId = 42, int $meetingId = 500, ?callable $factory = null, ?callable $after = null, array $referenceData = [], bool $retryable = false, ?callable $topicProjection = null ): mixed {
	$factory ??= static fn( object $meeting ): mixed => meeting_activity_factory( $meeting );
	$after ??= static function( array $prepared ): bool {
		$GLOBALS['meeting_activity_verified'][] = (int) $prepared['activity_id'];
		return true;
	};
	return ( new IARF_Meeting_Activity_Service() )->prepare( $groupId, $meetingId, $factory, $after, $referenceData, $retryable, $topicProjection );
}

function meeting_activity_error_status( mixed $result ): int {
	if ( ! is_wp_error( $result ) ) return 0;
	$data = $result->get_error_data();
	return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
}

function meeting_activity_assert_error( mixed $result, ?string $code = null, ?int $status = null, ?bool $retryable = null, ?int $activityId = null ): array {
	meeting_activity_assert( is_wp_error( $result ), 'meeting activity failure was reported as success' );
	if ( null !== $code ) meeting_activity_assert( $code === $result->get_error_code(), 'meeting activity failure returned an unexpected safe error code' );
	$data = $result->get_error_data();
	meeting_activity_assert( is_array( $data ), 'meeting activity failure omitted structured safe data' );
	if ( null !== $status ) meeting_activity_assert( $status === meeting_activity_error_status( $result ), 'meeting activity failure returned the wrong status class' );
	meeting_activity_assert( 42 === (int) ( $data['group_id'] ?? 0 ) && 500 === (int) ( $data['meeting_id'] ?? 0 ), 'meeting activity error omitted canonical meeting scope' );
	meeting_activity_assert( true === ( $data['reconciliation_required'] ?? false ) && 'activity' === ( $data['reconciliation_stage'] ?? '' ), 'meeting activity error omitted reconciliation context' );
	if ( null !== $retryable ) meeting_activity_assert( $retryable === ( $data['retryable'] ?? null ), 'meeting activity error returned the wrong retry policy' );
	if ( null !== $activityId ) meeting_activity_assert( $activityId === (int) ( $data['activity_id'] ?? 0 ), 'meeting activity error omitted its known activity ID' );
	$encoded = (string) wp_json_encode( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $data ] );
	meeting_activity_assert( ! str_contains( $encoded, 'private fixture' ) && ! str_contains( $encoded, 'Private activity fixture error' ), 'meeting activity error exposed a private database or provider diagnostic' );
	return $data;
}

function meeting_activity_counts(): array {
	$db = $GLOBALS['wpdb'];
	$effects = $GLOBALS['meeting_creation_effects'];
	$lockGets = count( array_filter( $db->lock_calls, static fn( array $call ): bool => 'get' === $call['method'] && 'success' === $call['mode'] ) );
	$lockReleases = count( array_filter( $db->lock_calls, static fn( array $call ): bool => 'release' === $call['method'] && 'success' === $call['mode'] ) );
	return [
		'reads' => $db->read_count,
		'writes' => $db->write_count,
		'activity_source_reads' => count( array_filter( $db->queries, static fn( array $query ): bool => str_contains( $query['sql'] ?? '', 'bp_activity' ) ) ),
		'activity_link_writes' => count( array_filter( $db->updates, static fn( array $update ): bool => 'activity_link' === ( $update['purpose'] ?? '' ) ) ),
		'activity_date_writes' => count( array_filter( $db->updates, static fn( array $update ): bool => 'activity_date' === ( $update['purpose'] ?? '' ) ) ),
		'activity_factory_attempts' => count( $effects['activity_attempts'] ),
		'activity_rows' => count( $db->activities ),
		'primary_activity_rows' => count( array_filter( $db->activities, static fn( object $row ): bool => 'activity_comment' !== ( $row->type ?? '' ) ) ),
		'activity_saves' => count( $effects['activity_saves'] ),
		'metadata_calls' => count( array_filter( $GLOBALS['meeting_creation_trace'], static fn( array $event ): bool => in_array( $event['kind'] ?? '', [ 'activity_meta', 'activity_meta_delete' ], true ) ) ),
		'metadata_attempts' => count( array_filter( $GLOBALS['meeting_creation_trace'], static fn( array $event ): bool => 'activity_meta_attempt' === ( $event['kind'] ?? '' ) ) ),
		'index_syncs' => count( $effects['index_sync'] ),
		'topic_recalculations' => count( $effects['topic_recalculations'] ),
		'mention_scans' => count( $effects['mention_scans'] ),
		'notification_queues' => count( $effects['notifications'] ),
		'lock_gets' => $lockGets,
		'lock_order' => array_values( array_map( static fn( array $call ): string => (string) $call['name'], array_filter( $db->lock_calls, static fn( array $call ): bool => 'get' === ( $call['method'] ?? '' ) ) ) ),
		'lock_releases' => $lockReleases,
		'outstanding_locks' => array_sum( $db->locks ),
	];
}

function meeting_activity_source_observation( int $activityId ): array {
	$row = $GLOBALS['wpdb']->activities[$activityId] ?? null;
	if ( ! is_object( $row ) ) return [ 'exists' => false ];
	return [
		'exists' => true,
		'id' => (int) $row->id,
		'component' => (string) $row->component,
		'type' => (string) $row->type,
		'group_id' => (int) $row->item_id,
		'meeting_id' => (int) $row->secondary_item_id,
		'user_id' => (int) $row->user_id,
		'content_sha256' => hash( 'sha256', (string) $row->content ),
		'action_sha256' => hash( 'sha256', (string) $row->action ),
		'date_recorded' => (string) $row->date_recorded,
	];
}

function meeting_activity_create_params( string $key ): array {
	$params = meeting_creation_params( $key );
	$params['publish_activity'] = true;
	$params['send_notifications'] = true;
	$params['send_email_notifications'] = true;
	$params['announcement'] = '<p>Opaque <em>meeting activity</em> fixture content.</p>';
	return $params;
}

function meeting_activity_publish_committed( array $params ): mixed {
	$meeting = $GLOBALS['wpdb']->meetings[500] ?? null;
	if ( ! is_object( $meeting ) ) throw new RuntimeException( 'The canonical meeting fixture must be seeded before publication.' );
	foreach ( [ 'title', 'description', 'announcement', 'start_at', 'timezone', 'duration_minutes', 'publish_activity' ] as $field ) {
		if ( array_key_exists( $field, $params ) ) $meeting->{$field} = $params[$field];
	}
	$publication = ( new IARF_Meeting_Activity_Publication_Service() )->create(
		groups_get_group( [ 'group_id' => 42 ] ),
		500,
		(bool) ( $params['notify_all'] ?? false ),
		! (bool) ( $params['send_email_notifications'] ?? false ),
		[],
		(bool) ( $params['send_notifications'] ?? false ),
		77
	);
	if ( is_wp_error( $publication ) ) return $publication;
	return ( new IARF_Meetings_Service() )->get_meeting( 42, 500 );
}

function meeting_activity_trace_position( string $kind, ?string $purpose = null ): ?int {
	foreach ( $GLOBALS['meeting_creation_trace'] as $index => $event ) {
		if ( $kind !== ( $event['kind'] ?? '' ) ) continue;
		if ( null !== $purpose && $purpose !== ( $event['purpose'] ?? '' ) ) continue;
		return $index;
	}
	return null;
}

function meeting_activity_action_position( string $hook ): ?int {
	foreach ( $GLOBALS['meeting_creation_trace'] as $index => $event ) {
		if ( 'action' === ( $event['kind'] ?? '' ) && $hook === ( $event['hook'] ?? '' ) ) return $index;
	}
	return null;
}

function meeting_activity_legacy_event_count(): int {
	$count = 0;
	foreach ( $GLOBALS['meeting_creation_effects']['hooks'] as $event ) {
		if ( 'iarf_new_activity' === ( $event['hook'] ?? '' ) ) $count++;
	}
	return $count;
}

function meeting_activity_record( string $name, mixed $result, int $activityId = 0 ): void {
	$data = is_wp_error( $result ) ? $result->get_error_data() : null;
	$meeting = $GLOBALS['wpdb']->meetings[500] ?? null;
	$report = [
		'result' => is_wp_error( $result ) ? [ 'error' => $result->get_error_code(), 'status' => meeting_activity_error_status( $result ), 'retryable' => is_array( $data ) ? (bool) ( $data['retryable'] ?? false ) : false ] : [ 'activity_id' => $activityId, 'meeting_id' => is_object( $meeting ) ? (int) ( $meeting->id ?? 0 ) : 0 ],
		'meeting_activity_id' => is_object( $meeting ) ? (int) ( $meeting->activity_id ?? 0 ) : 0,
		'activity' => $activityId > 0 ? meeting_activity_source_observation( $activityId ) : [],
		'measurements' => meeting_activity_counts(),
	];
	$GLOBALS['meeting_activity_cases'][$name] = $report;
}

function meeting_activity_run_healthy(): void {
	meeting_activity_reset();
	$params = meeting_activity_create_params( 'meeting-activity-healthy-key-v1' );
	$first = meeting_activity_publish_committed( $params );
	$firstMeetingId = is_object( $first ) ? (int) ( $first->id ?? 0 ) : ( is_array( $first ) ? (int) ( $first['id'] ?? 0 ) : 0 );
	meeting_activity_assert( ! is_wp_error( $first ) && 500 === $firstMeetingId, 'healthy publication did not return the committed meeting' );
	$activityId = is_object( $first ) ? (int) ( $first->activity_id ?? 0 ) : ( is_array( $first ) ? (int) ( $first['activity_id'] ?? 0 ) : 0 );
	meeting_activity_assert( $activityId > 0 && $activityId === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'healthy publication did not return and persist the same activity pointer' );
	$source = $GLOBALS['wpdb']->activities[$activityId] ?? null;
	meeting_activity_assert( is_object( $source ) && 'groups' === $source->component && 'new_group_meeting' === $source->type && 42 === (int) $source->item_id && 500 === (int) $source->secondary_item_id, 'healthy activity source tuple was not durably stored in scope' );
	meeting_activity_assert( hash( 'sha256', (string) $params['announcement'] ) === hash( 'sha256', (string) $source->content ) && 77 === (int) $source->user_id, 'healthy activity did not retain opaque announcement transport and actor identity' );
	$legacyNotification = count( array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => 'iarf_new_activity' === ( $hook['hook'] ?? '' ) ) );
	meeting_activity_assert( 1 === count( $GLOBALS['meeting_creation_effects']['activity_attempts'] ) && 1 === count( $GLOBALS['meeting_creation_effects']['index_sync'] ) && 1 === count( $GLOBALS['meeting_creation_effects']['mention_scans'] ) && 0 === count( $GLOBALS['meeting_creation_effects']['notifications'] ) && 1 === $legacyNotification, 'healthy creation did not run exactly one source, post-verification mention scan and legacy activity notification event' );
	foreach ( $GLOBALS['meeting_creation_effects']['durable_state_at_queues'] as $observation ) {
		meeting_activity_assert( true === ( $observation['source_exists'] ?? false ) && $activityId === (int) ( $observation['meeting_activity_id'] ?? 0 ), 'a mention or notification queue was accepted before the source and meeting pointer were durable' );
	}
	$activityAdd = meeting_activity_trace_position( 'activity_add' );
	$linkWrite = meeting_activity_trace_position( 'write', 'activity_link' );
	$metadata = meeting_activity_trace_position( 'activity_meta' );
	$index = meeting_activity_trace_position( 'activity_index' );
	$mention = meeting_activity_trace_position( 'mention_queue' );
	$notification = meeting_activity_action_position( 'iarf_new_activity' );
	meeting_activity_assert( null !== $activityAdd && null !== $linkWrite && null !== $metadata && null !== $index && null !== $mention && null !== $notification && $activityAdd < $linkWrite && $linkWrite < $metadata && $metadata < $index && $index < $mention && $mention < $notification, 'healthy publication changed source, checked-reference, projection and effect ordering' );
	$legacyEvents = array_values( array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => 'iarf_new_activity' === ( $hook['hook'] ?? '' ) ) );
	$queuedContexts = array_values( array_map( static fn( array $queued ): array => $queued['context'] ?? [], $GLOBALS['meeting_creation_effects']['notifications'] ) );
	$GLOBALS['meeting_activity_cases']['healthy'] = [ 'result' => [ 'meeting_id' => 500, 'activity_id' => $activityId, 'response_sha256' => hash( 'sha256', (string) wp_json_encode( $first, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ], 'source' => meeting_activity_source_observation( $activityId ), 'activity_metadata' => $GLOBALS['meeting_creation_effects']['activity_meta'][$activityId] ?? [], 'effects' => [ 'mention_scan_calls' => array_values( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'notification_queue_contexts' => $queuedContexts, 'legacy_notification_events' => array_map( static fn( array $hook ): array => [ 'hook' => $hook['hook'], 'args' => $hook['args'] ?? [] ], $legacyEvents ) ], 'measurements' => meeting_activity_counts() ];
}

function meeting_activity_run_pointer_fault(): void {
	$observations = [];
	$modes = [ 'false', 'null', 'zero_drop', 'diagnostic', 'throw', 'two', 'string_one', 'readback_fault' ];
	foreach ( $modes as $mode ) {
		meeting_activity_reset();
		if ( 'readback_fault' === $mode ) {
			$GLOBALS['wpdb']->before_update = static function( Meeting_Creation_Fixture_DB $db, string $table, array $data ): bool {
				if ( 'wp_iarf_group_meetings' !== $table || ! array_key_exists( 'activity_id', $data ) ) return false;
				$db->read_modes['meeting'][] = [ 'result' => null, 'error' => 'private fixture SQL diagnostic' ];
				return true;
			};
		} else $GLOBALS['wpdb']->faults['update:activity_link'][] = $mode;
		$params = meeting_activity_create_params( 'meeting-activity-pointer-' . $mode . '-v1' );
		$result = meeting_activity_publish_committed( $params );
		meeting_activity_assert( is_wp_error( $result ), "{$mode} activity pointer write or readback reported successful publication" );
		$data = $result->get_error_data();
		$diagnosticKeys = [ 'status', 'retryable', 'meeting_id', 'group_id', 'activity_id', 'reconciliation_required', 'reconciliation_stage' ];
		$diagnostic = is_array( $data ) ? array_intersect_key( $data, array_flip( $diagnosticKeys ) ) : [ 'data_type' => get_debug_type( $data ) ];
		meeting_activity_assert( is_array( $data ) && 500 === (int) ( $data['meeting_id'] ?? 0 ) && 42 === (int) ( $data['group_id'] ?? 0 ) && true === ( $data['reconciliation_required'] ?? false ) && 'activity' === ( $data['reconciliation_stage'] ?? '' ) && false === ( $data['retryable'] ?? true ), "{$mode} pointer failure omitted its manual reconciliation context: " . (string) wp_json_encode( $diagnostic, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		$knownActivity = (int) ( $data['activity_id'] ?? 0 );
		meeting_activity_assert( $knownActivity > 0 && isset( $GLOBALS['wpdb']->activities[$knownActivity] ), "{$mode} pointer failure lost its persisted BuddyPress source or known ID" );
		meeting_activity_assert( isset( $GLOBALS['wpdb']->meetings[500] ) && 500 === (int) $GLOBALS['wpdb']->meetings[500]->id && 42 === (int) $GLOBALS['wpdb']->meetings[500]->group_id, "{$mode} pointer failure lost the committed canonical meeting" );
		meeting_activity_assert( [] === $GLOBALS['meeting_creation_effects']['activity_meta'] && [] === $GLOBALS['meeting_creation_effects']['index_sync'] && [] === $GLOBALS['meeting_creation_effects']['mention_scans'] && [] === $GLOBALS['meeting_creation_effects']['notifications'], "{$mode} pointer failure ran projection or queue effects before verification" );
		meeting_activity_assert( 0 === count( array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => 'iarf_group_meeting_changed' === ( $hook['hook'] ?? '' ) ) ), "{$mode} pointer failure fired the meeting-success hook" );
		if ( in_array( $mode, [ 'diagnostic', 'readback_fault' ], true ) ) meeting_activity_assert( $knownActivity === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, "{$mode} control did not retain the already-written pointer while reporting uncertain verification" );
		else meeting_activity_assert( 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, "{$mode} control fabricated a successful pointer write" );
		$observations[$mode] = [ 'error' => $result->get_error_code(), 'status' => meeting_activity_error_status( $result ), 'canonical_meeting_id' => (int) $GLOBALS['wpdb']->meetings[500]->id, 'known_activity_id' => $knownActivity, 'stored_pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'measurements' => meeting_activity_counts() ];
	}
	$GLOBALS['meeting_activity_cases']['pointer_fault'] = $observations;
}

function meeting_activity_run_creation_fault(): void {
	$observations = [];
	foreach ( [ 'false', 'error', 'malformed', 'throw', 'retained_throw' ] as $mode ) {
		meeting_activity_reset(); $GLOBALS['meeting_creation_bp_activity_add_mode'] = $mode;
		$params = meeting_activity_create_params( 'meeting-activity-create-' . $mode . '-v1' );
		$result = meeting_activity_publish_committed( $params );
		meeting_activity_assert( is_wp_error( $result ), "BuddyPress {$mode} factory result was reported as published" );
		$data = $result->get_error_data();
		meeting_activity_assert( is_array( $data ) && 500 === (int) ( $data['meeting_id'] ?? 0 ) && 42 === (int) ( $data['group_id'] ?? 0 ) && false === ( $data['retryable'] ?? true ) && true === ( $data['reconciliation_required'] ?? false ), "BuddyPress {$mode} error omitted the safe reconciliation context" );
		meeting_activity_assert( isset( $GLOBALS['wpdb']->meetings[500] ) && 500 === (int) $GLOBALS['wpdb']->meetings[500]->id && 42 === (int) $GLOBALS['wpdb']->meetings[500]->group_id && 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, "BuddyPress {$mode} error lost the committed meeting or fabricated an activity pointer" );
		meeting_activity_assert( [] === $GLOBALS['meeting_creation_effects']['activity_meta'] && [] === $GLOBALS['meeting_creation_effects']['index_sync'] && [] === $GLOBALS['meeting_creation_effects']['mention_scans'] && [] === $GLOBALS['meeting_creation_effects']['notifications'], "BuddyPress {$mode} factory failure ran post-verification effects" );
		$persistedSource = count( $GLOBALS['wpdb']->activities );
		meeting_activity_assert( ( in_array( $mode, [ 'malformed', 'retained_throw' ], true ) && 1 === $persistedSource ) || ( ! in_array( $mode, [ 'malformed', 'retained_throw' ], true ) && 0 === $persistedSource ), "BuddyPress {$mode} fake did not model its configured persistence outcome" );
		$observations[$mode] = [ 'error' => $result->get_error_code(), 'status' => meeting_creation_error_status( $result ), 'canonical_meeting_id' => (int) $GLOBALS['wpdb']->meetings[500]->id, 'retained_sources' => $persistedSource, 'measurements' => meeting_activity_counts() ];
	}
	$GLOBALS['meeting_activity_cases']['creation_fault'] = $observations;
}

function meeting_activity_run_source_read_fault(): void {
	$observations = [];
	foreach ( [ 'diagnostic', 'throw', 'malformed', 'null_diagnostic', 'wrong_scope' ] as $mode ) {
		meeting_activity_reset( [ 'activity_id' => 'wrong_scope' === $mode ? 901 : 0 ] );
		if ( 'diagnostic' === $mode ) $GLOBALS['wpdb']->read_modes['activity'][] = [ 'error' => 'private fixture SQL diagnostic' ];
		elseif ( 'throw' === $mode ) $GLOBALS['wpdb']->read_modes['activity'][] = [ 'throw' => true ];
		elseif ( 'malformed' === $mode ) $GLOBALS['wpdb']->read_modes['activity'][] = [ 'result' => [ 'unexpected' => 'shape' ] ];
		elseif ( 'null_diagnostic' === $mode ) $GLOBALS['wpdb']->read_modes['activity'][] = [ 'result' => null, 'error' => 'private fixture SQL diagnostic' ];
		else {
			$wrongMeeting = clone $GLOBALS['wpdb']->meetings[500]; $wrongMeeting->group_id = 43;
			$GLOBALS['wpdb']->read_modes['meeting'][] = [ 'result' => $wrongMeeting ];
			meeting_activity_seed_source( 901, 43, 500 );
		}
		$factoryCalls = 0;
		$result = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); } );
		meeting_activity_assert_error( $result, 'meeting_activity_read_failed', 503, false );
		meeting_activity_assert( 0 === $factoryCalls && 0 === count( $GLOBALS['wpdb']->updates ), "{$mode} source/canonical read fault reached creation or reference persistence" );
		meeting_activity_assert( [] === $GLOBALS['meeting_activity_verified'], 'unverified source-read path invoked its after callback' );
		$observations[$mode] = [ 'error' => $result->get_error_code(), 'status' => meeting_activity_error_status( $result ), 'factory_calls' => $factoryCalls, 'measurements' => meeting_activity_counts() ];
	}
	$GLOBALS['meeting_activity_cases']['source_read_fault'] = $observations;
}

function meeting_activity_run_source_reuse(): void {
	meeting_activity_reset();
	meeting_activity_seed_source( 779, 43, 500 );
	meeting_activity_seed_source( 780, 42, 501 );
	meeting_activity_seed_source( 781, 42, 500 );
	$created = 0;
	$first = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$created ): mixed { $created++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_array( $first ) && 781 === (int) $first['activity_id'] && false === $first['created'] && true === $first['linked'] && 0 === $created, 'an unlinked existing source was not selected in exact meeting/group scope' );
	meeting_activity_assert( 781 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && 3 === count( $GLOBALS['wpdb']->activities ), 'source adoption changed unrelated source rows or did not persist the winner pointer' );
	$writeCount = count( $GLOBALS['wpdb']->updates );
	$second = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$created ): mixed { $created++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_array( $second ) && 781 === (int) $second['activity_id'] && false === $second['linked'] && $writeCount === count( $GLOBALS['wpdb']->updates ) && 0 === $created, 'valid existing activity pointer was rewritten or replaced' );
	meeting_activity_reset(); meeting_activity_seed_source( 782, 42, 500 );
	$winnerSnapshot = clone $GLOBALS['wpdb']->activities[782];
	$GLOBALS['wpdb']->before_update = static function( Meeting_Creation_Fixture_DB $db, string $table, array $data ): bool {
		if ( 'wp_iarf_group_meetings' !== $table || ! array_key_exists( 'activity_id', $data ) ) return false;
		$db->meetings[500]->activity_id = 782;
		return true;
	};
	$factoryCalls = 0;
	$race = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_array( $race ) && 782 === (int) $race['activity_id'] && true === $race['linked'] && 0 === $factoryCalls, 'activity-reference race overwrote, duplicated or failed to verify the same concurrent winner' );
	meeting_activity_assert( 782 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && $winnerSnapshot == $GLOBALS['wpdb']->activities[782], 'concurrent activity winner or its source row changed during CAS failure' );
	$raceWriteCount = count( $GLOBALS['wpdb']->updates );
	$recovered = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_array( $recovered ) && 782 === (int) $recovered['activity_id'] && false === $recovered['created'] && 0 === $factoryCalls && $raceWriteCount === count( $GLOBALS['wpdb']->updates ), 'a later ordinary attempt did not adopt the saved concurrent source without another write' );
	meeting_activity_reset();
	meeting_activity_seed_source( 781, 42, 500 );
	meeting_activity_seed_source( 782, 42, 500 );
	$earliestSnapshot = clone $GLOBALS['wpdb']->activities[781];
	$otherSnapshot = clone $GLOBALS['wpdb']->activities[782];
	$GLOBALS['wpdb']->before_update = static function( Meeting_Creation_Fixture_DB $db, string $table, array $data ): bool {
		if ( 'wp_iarf_group_meetings' !== $table || ! array_key_exists( 'activity_id', $data ) ) return false;
		$db->meetings[500]->activity_id = 782;
		return true;
	};
	$differentWinnerCalls = 0;
	$differentWinner = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$differentWinnerCalls ): mixed { $differentWinnerCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_wp_error( $differentWinner ) && 409 === meeting_activity_error_status( $differentWinner ) && [] === $GLOBALS['meeting_activity_verified'], 'a different concurrent activity winner was accepted or reached the after-verification callback' );
	meeting_activity_assert( 782 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && $earliestSnapshot == $GLOBALS['wpdb']->activities[781] && $otherSnapshot == $GLOBALS['wpdb']->activities[782] && 0 === $differentWinnerCalls, 'different-winner conflict overwrote the concurrent pointer, changed either source or duplicated a source' );
	$differentWinnerWriteCount = count( $GLOBALS['wpdb']->updates );
	$differentWinnerRetry = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$differentWinnerCalls ): mixed { $differentWinnerCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_array( $differentWinnerRetry ) && 782 === (int) $differentWinnerRetry['activity_id'] && false === $differentWinnerRetry['created'] && 0 === $differentWinnerCalls && $differentWinnerWriteCount === count( $GLOBALS['wpdb']->updates ), 'retry did not prefer the scoped concurrent pointer without factory or write' );
	$GLOBALS['meeting_activity_cases']['source_reuse'] = [ 'unlinked_source' => [ 'selected_id' => 781, 'unrelated_rows_retained' => 2, 'factory_calls' => 0 ], 'same_value_race' => [ 'verified_noop_success' => true, 'winner_id' => 782 ], 'different_winner_race' => [ 'error' => $differentWinner->get_error_code(), 'status' => meeting_activity_error_status( $differentWinner ), 'preserved_source_ids' => [ 781, 782 ], 'retry_selected_id' => (int) $differentWinnerRetry['activity_id'], 'retry_factory_calls' => $differentWinnerCalls ], 'measurements' => meeting_activity_counts() ];
}

function meeting_activity_run_scope_lock(): void {
	$observations = [];
	meeting_activity_reset();
	$database = $GLOBALS['wpdb'];
	$database->after_lock = static function( Meeting_Creation_Fixture_DB $db ): bool { $db->meetings[500]->group_id = 43; return true; };
	$factoryCalls = 0;
	$moved = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); } );
	$movedData = meeting_activity_assert_error( $moved, null, 404, false );
	$expectedResourceLock = IARF_Activity_Thread_Fence::resource_lock_name( $database, 'new_group_meeting', 500 );
	$expectedLegacyLock = meeting_creation_lock_name( 'activity', 500 );
	$movedGets = array_values( array_filter( $database->lock_calls, static fn( array $call ): bool => 'get' === ( $call['method'] ?? '' ) ) );
	$movedReleases = array_values( array_filter( $database->lock_calls, static fn( array $call ): bool => 'release' === ( $call['method'] ?? '' ) ) );
	meeting_activity_assert( 0 === $factoryCalls && [] === $database->activities, 'a group move under lock reached the wrong-scope factory' );
	meeting_activity_assert( [ $expectedResourceLock, $expectedLegacyLock ] === array_column( $movedGets, 'name' ) && [ 'success', 'success' ] === array_column( $movedGets, 'mode' ), 'wrong-scope denial did not acquire resource then legacy meeting locks' );
	meeting_activity_assert( [ $expectedLegacyLock ] === array_column( $movedReleases, 'name' ) && [ 'success' ] === array_column( $movedReleases, 'mode' ) && [ $expectedResourceLock => 1 ] === $database->locks && [ $expectedResourceLock => $database->connection_id ] === $database->named_lock_owners, 'wrong-scope denial did not release the legacy meeting lock while retaining only its request resource lease' );
	$legacyOwner = $database->named_lock_owners[$expectedLegacyLock] ?? null;
	$resourceOwnerBeforeCleanup = $database->named_lock_owners[$expectedResourceLock] ?? null;
	meeting_activity_assert( null === $legacyOwner && 42 === (int) ( $movedData['group_id'] ?? 0 ) && 500 === (int) ( $movedData['meeting_id'] ?? 0 ), 'wrong-scope denial lost its requested canonical scope or retained the legacy lock' );
	IARF_Activity_Thread_Fence::release_request();
	$allMovedReleases = array_values( array_filter( $database->lock_calls, static fn( array $call ): bool => 'release' === ( $call['method'] ?? '' ) ) );
	$lockLifecycle = [ 'request_resource_lock' => $expectedResourceLock, 'legacy_lock' => $expectedLegacyLock, 'legacy_released_before_cleanup' => true, 'request_lock_owner_before_cleanup' => $resourceOwnerBeforeCleanup, 'request_cleanup_released' => array_slice( array_column( $allMovedReleases, 'name' ), 1 ), 'all_release_order' => array_column( $allMovedReleases, 'name' ), 'locks_remaining_after_cleanup' => $database->locks, 'owners_remaining_after_cleanup' => $database->named_lock_owners ];
	meeting_activity_assert( [ $expectedLegacyLock, $expectedResourceLock ] === array_column( $allMovedReleases, 'name' ) && [ 'success', 'success' ] === array_column( $allMovedReleases, 'mode' ) && [] === $database->locks && [] === $database->named_lock_owners, 'wrong-scope request cleanup did not release exactly the retained resource lease after the legacy lock was already released' );
	$observations['moved_group'] = [ 'error' => $moved->get_error_code(), 'status' => meeting_activity_error_status( $moved ), 'retryable' => (bool) ( $movedData['retryable'] ?? false ), 'reconciliation_required' => (bool) ( $movedData['reconciliation_required'] ?? false ), 'factory_calls' => $factoryCalls, 'locks_after_request_cleanup' => array_sum( $database->locks ), 'lock_lifecycle' => $lockLifecycle ];
	foreach ( [ 'bool_pointer' => [ 'activity_id' => true ], 'float_poll' => [ 'scheduling_poll_id' => 1.0 ], 'empty_status' => [ 'status' => '' ] ] as $name => $overrides ) {
		meeting_activity_reset( $overrides ); $calls = 0;
		$result = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$calls ): mixed { $calls++; return meeting_activity_factory( $meeting ); } );
		meeting_activity_assert( is_wp_error( $result ) && 503 === meeting_activity_error_status( $result ) && 0 === $calls && [] === $GLOBALS['wpdb']->activities, "{$name} malformed canonical guard reached activity creation" );
		$observations[$name] = [ 'error' => $result->get_error_code(), 'status' => meeting_activity_error_status( $result ), 'factory_calls' => $calls ];
	}
	meeting_activity_reset(); $GLOBALS['wpdb']->lock_modes[] = 'busy'; $busyCalls = 0;
	$busy = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$busyCalls ): mixed { $busyCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_wp_error( $busy ) && 409 === meeting_activity_error_status( $busy ) && 0 === $busyCalls && [] === $GLOBALS['wpdb']->activities && 0 === count( array_filter( $GLOBALS['wpdb']->queries, static fn( array $q ): bool => str_contains( $q['sql'] ?? '', 'bp_activity' ) ) ), 'busy activity lock reached a source read or factory' );
	$observations['busy'] = [ 'error' => $busy->get_error_code(), 'status' => meeting_activity_error_status( $busy ), 'factory_calls' => $busyCalls, 'lock_calls' => count( $GLOBALS['wpdb']->lock_calls ) ];
	meeting_activity_reset(); $GLOBALS['meeting_creation_bp_available'] = false; $missingSdkCalls = 0;
	$missingSdk = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$missingSdkCalls ): mixed { $missingSdkCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_wp_error( $missingSdk ) && 'meeting_activity_unavailable' === $missingSdk->get_error_code() && 503 === meeting_activity_error_status( $missingSdk ) && 0 === $missingSdkCalls, 'missing BuddyPress SDK did not stop before factory' );
	$observations['missing_sdk'] = [ 'error' => $missingSdk->get_error_code(), 'status' => meeting_activity_error_status( $missingSdk ), 'factory_calls' => $missingSdkCalls ];
	$GLOBALS['meeting_activity_cases']['scope_lock'] = $observations;
}

function meeting_activity_fence_lock_name( string $label ): string {
	$table = (string) ( $GLOBALS['meeting_creation_bp_activity_table'] ?? 'wp_bp_activity' );
	return 'iarf-act-' . substr( hash( 'sha256', $table . '|' . $label ), 0, 48 );
}

function meeting_activity_second_connection(): Meeting_Creation_Fixture_DB {
	$primary = $GLOBALS['wpdb'];
	$other = new Meeting_Creation_Fixture_DB();
	$other->named_lock_owners =& $primary->named_lock_owners;
	$other->locks =& $primary->locks;
	return $other;
}

function meeting_activity_register_admission_probe(): void {
	if ( ! empty( $GLOBALS['meeting_activity_admission_probe_registered'] ) ) return;
	add_action( 'bp_activity_after_save', static function( mixed $activity ): void {
		if ( empty( $GLOBALS['meeting_activity_admission_probe_active'] ) || ! is_object( $activity ) || 'new_group_meeting' !== ( $activity->type ?? '' ) ) return;
		$id = (int) ( $activity->id ?? 0 );
		$database = $GLOBALS['wpdb'];
		$rootLock = meeting_activity_fence_lock_name( (string) $id );
		$owner = $database->named_lock_owners[$rootLock] ?? null;
		$GLOBALS['meeting_activity_admission_probe'][] = [ 'activity_id' => $id, 'root_held' => $owner === $database->connection_id, 'connection_id' => $database->connection_id ];
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'admission_priority_five', 'id' => $id, 'root_held' => $owner === $database->connection_id ];
		bp_activity_update_meta( $id, 'admission_probe', 'priority-five' );
	}, 5, 1 );
	$GLOBALS['meeting_activity_admission_probe_registered'] = true;
}

function meeting_activity_assert_no_pre_factory_effects( string $label, int $expectedRows = 0 ): array {
	$counts = meeting_activity_counts();
	meeting_activity_assert( 0 === $counts['activity_factory_attempts'] && $expectedRows === $counts['primary_activity_rows'], "{$label} contention crossed the activity factory boundary" );
	meeting_activity_assert( 0 === $counts['activity_link_writes'] && 0 === $counts['metadata_attempts'] && 0 === $counts['index_syncs'] && 0 === $counts['topic_recalculations'], "{$label} contention performed link or metadata/index writes" );
	meeting_activity_assert( 0 === $counts['mention_scans'] && 0 === $counts['notification_queues'] && 0 === meeting_activity_legacy_event_count(), "{$label} contention reached mention or notification dispatch" );
	return $counts;
}

function meeting_activity_run_admission(): void {
	$observations = [];
	$topicTitle = 'Seed meeting';
	$topicScope = [ 'component' => 'groups', 'group_id' => 42, 'title' => $topicTitle ];

	foreach ( [ 'resource' => 'resource', 'legacy_resource' => 'legacy', 'topic' => 'topic' ] as $case => $holdKind ) {
		meeting_activity_reset();
		$database = $GLOBALS['wpdb'];
		$other = meeting_activity_second_connection();
		$otherFence = new IARF_Activity_Thread_Fence( $other, 'wp_bp_activity' );
		$legacyLock = meeting_creation_lock_name( 'activity', 500 );
		if ( 'resource' === $holdKind ) {
			$held = $otherFence->hold_resource( 'new_group_meeting', 500 );
			meeting_activity_assert( true === $held, 'second connection could not hold the meeting resource lease' );
		} elseif ( 'legacy' === $holdKind ) {
			$held = $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s,0)', $legacyLock ) );
			meeting_activity_assert( in_array( $held, [ 1, '1' ], true ), 'second connection could not hold the legacy meeting activity lock' );
		} else {
			$held = $otherFence->hold_topics( [ $topicScope ] );
			meeting_activity_assert( true === $held, 'second connection could not hold the meeting topic lease' );
		}
		$factoryCalls = 0;
		$busy = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); } );
		$busyCode = 'legacy_resource' === $case ? 'completion_resource_busy' : 'activity_thread_busy';
		meeting_activity_assert_error( $busy, $busyCode, 409, true );
		$failedCounts = meeting_activity_assert_no_pre_factory_effects( $case );
		meeting_activity_assert( 0 === $factoryCalls && [] === $database->updates, "{$case} contention wrote the activity pointer or entered its callback" );
		if ( 'legacy' === $holdKind ) {
			$released = $other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $legacyLock ) );
			meeting_activity_assert( in_array( $released, [ 1, '1' ], true ), 'test connection failed to release the legacy meeting lock' );
		}
		IARF_Activity_Thread_Fence::release_request();
		meeting_activity_assert( [] === $database->named_lock_owners && [] === $database->locks, "{$case} fixture cleanup leaked a competing or request lease" );
		$retryCalls = 0;
		$retry = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$retryCalls ): mixed { $retryCalls++; return meeting_activity_factory( $meeting ); } );
		meeting_activity_assert( is_array( $retry ) && 901 === (int) $retry['activity_id'] && 1 === $retryCalls, "{$case} retry did not proceed after the competing lease was released" );
		$observations[$case] = [ 'busy_error' => $busy->get_error_code(), 'busy_status' => meeting_activity_error_status( $busy ), 'factory_calls_before_release' => $factoryCalls, 'blocked_metrics' => $failedCounts, 'retry_activity_id' => (int) $retry['activity_id'], 'retry_factory_calls' => $retryCalls, 'retry_metrics' => meeting_activity_counts() ];
	}

	meeting_activity_reset();
	$database = $GLOBALS['wpdb'];
	$other = meeting_activity_second_connection();
	$otherFence = new IARF_Activity_Thread_Fence( $other, 'wp_bp_activity' );
	meeting_activity_assert( true === $otherFence->hold_root( 901 ), 'second connection could not pre-hold the next meeting activity root' );
	$factoryCalls = 0;
	$rootBusy = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert_error( $rootBusy, 'meeting_activity_create_failed', 503, false, 901 );
	$rootCounts = meeting_activity_counts();
	meeting_activity_assert( 1 === $factoryCalls && 1 === $rootCounts['primary_activity_rows'] && isset( $database->activities[901] ) && 0 === (int) $database->meetings[500]->activity_id, 'new-root contention did not retain the primary source ID while stopping before pointer admission' );
	meeting_activity_assert( 0 === $rootCounts['activity_link_writes'] && 0 === $rootCounts['metadata_attempts'] && 0 === $rootCounts['index_syncs'] && 0 === $rootCounts['topic_recalculations'] && 0 === $rootCounts['mention_scans'] && 0 === $rootCounts['notification_queues'], 'new-root contention ran pointer, projection, or dispatch work after BuddyPress assigned its ID' );
	$expectedRootOrder = [
		IARF_Activity_Thread_Fence::resource_lock_name( $database, 'new_group_meeting', 500 ),
		meeting_creation_lock_name( 'activity', 500 ),
		meeting_activity_fence_lock_name( 'topic|groups|42|' . $topicTitle ),
		meeting_activity_fence_lock_name( '901' ),
	];
	$rootGetOrder = meeting_activity_counts()['lock_order'];
	meeting_activity_assert( $expectedRootOrder === array_slice( $rootGetOrder, 0, count( $expectedRootOrder ) ), 'new-root creation did not acquire resource, legacy, topic, and root locks in that order' );
	$pointerAfterFailure = (int) $database->meetings[500]->activity_id;
	meeting_activity_assert( 0 === $pointerAfterFailure, 'new-root contention unexpectedly linked the retained source before retry' );
	IARF_Activity_Thread_Fence::release_request();
	meeting_activity_assert( [] === $database->named_lock_owners && [] === $database->locks, 'root contention cleanup leaked either connection lease' );
	$retryFactoryCalls = 0;
	$rootRetry = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$retryFactoryCalls ): mixed { $retryFactoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_array( $rootRetry ) && 901 === (int) $rootRetry['activity_id'] && false === $rootRetry['created'] && true === $rootRetry['linked'] && 0 === $retryFactoryCalls && 1 === count( $database->activities ), 'retry after root release failed to adopt the retained source ID without creating a duplicate' );
	$observations['new_root_contention'] = [ 'error' => $rootBusy->get_error_code(), 'status' => meeting_activity_error_status( $rootBusy ), 'activity_id' => (int) ( $rootBusy->get_error_data()['activity_id'] ?? 0 ), 'factory_calls' => $factoryCalls, 'primary_activity_rows' => $rootCounts['primary_activity_rows'], 'pointer_after_failure' => $pointerAfterFailure, 'lock_order' => $rootGetOrder, 'retry' => [ 'activity_id' => (int) $rootRetry['activity_id'], 'created' => (bool) $rootRetry['created'], 'linked' => (bool) $rootRetry['linked'], 'factory_calls' => $retryFactoryCalls ], 'retry_metrics' => meeting_activity_counts() ];

	meeting_activity_reset();
	$database = $GLOBALS['wpdb'];
	$other = meeting_activity_second_connection();
	$otherFence = new IARF_Activity_Thread_Fence( $other, 'wp_bp_activity' );
	meeting_activity_assert( true === $otherFence->hold_resource( 'new_group_meeting', 500 ), 'could not establish the primary resource lease for independence coverage' );
	meeting_activity_assert( true === $otherFence->hold_topics( [ $topicScope ] ), 'could not establish the primary topic lease for independence coverage' );
	$independentResource = $otherFence->run_resource( 'new_group_meeting', 501, static fn(): bool => true );
	$independentTopic = $otherFence->run_topics( [ [ 'component' => 'groups', 'group_id' => 42, 'title' => 'Independent meeting topic' ] ], static fn(): bool => true );
	meeting_activity_assert( true === $independentResource && true === $independentTopic, 'a different meeting resource and topic were blocked by unrelated admission leases' );
	IARF_Activity_Thread_Fence::release_request();
	meeting_activity_assert( [] === $database->named_lock_owners && [] === $database->locks, 'independent-scope coverage leaked a request lease' );
	$observations['independent_scopes'] = [ 'different_meeting_allowed' => true, 'different_topic_allowed' => true, 'metrics' => meeting_activity_counts() ];

	meeting_activity_reset( [ 'activity_id' => 777, 'publish_activity' => 1, 'title' => $topicTitle, 'announcement' => 'Original canonical payload' ] );
	meeting_activity_seed_source( 777 );
	meeting_creation_seed_activity_meta( 777, 'iarf_topic_title', $topicTitle );
	$database = $GLOBALS['wpdb'];
	$other = meeting_activity_second_connection();
	$otherFence = new IARF_Activity_Thread_Fence( $other, 'wp_bp_activity' );
	meeting_activity_assert( true === $otherFence->hold_root( 777 ), 'second connection could not hold the existing meeting activity root' );
	$sourceBefore = clone $database->activities[777];
	$updatedTitle = 'Updated while activity root is busy';
	$updatedBody = '<p>Updated canonical payload.</p>';
	$existingBusy = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => $updatedTitle, 'announcement' => $updatedBody ] );
	meeting_activity_assert_error( $existingBusy, 'activity_thread_busy', 409, true, 777 );
	meeting_activity_assert( $updatedTitle === $database->meetings[500]->title && $updatedBody === $database->meetings[500]->announcement && $sourceBefore == $database->activities[777] && [] === $GLOBALS['meeting_creation_effects']['activity_saves'], 'existing-root contention did not retain the canonical write while blocking the primary BuddyPress activity update' );
	meeting_activity_assert( 0 === meeting_activity_counts()['index_syncs'] && 0 === meeting_activity_counts()['topic_recalculations'] && [] === $GLOBALS['meeting_creation_effects']['topic_access_renames'] && [] === $GLOBALS['meeting_creation_effects']['notifications'] && 0 === meeting_activity_legacy_event_count(), 'existing-root contention continued into derived index or meeting delivery work' );
	$existingBusyCounts = meeting_activity_counts();
	IARF_Activity_Thread_Fence::release_request();
	$observations['existing_root_contention'] = [ 'error' => $existingBusy->get_error_code(), 'status' => meeting_activity_error_status( $existingBusy ), 'canonical_update_retained' => true, 'primary_activity_update_blocked' => true, 'metrics' => $existingBusyCounts ];

	meeting_activity_reset( [ 'title' => 'Canonical title before admission' ] );
	$database = $GLOBALS['wpdb'];
	$database->after_lock = static function( Meeting_Creation_Fixture_DB $db, string $name ): bool {
		if ( meeting_activity_fence_lock_name( 'topic|groups|42|Projected title' ) !== $name ) return false;
		$db->meetings[500]->title = 'Canonical title after admission';
		return true;
	};
	$constantProjectionCalls = 0;
	$factoryCalls = 0;
	$staleCanonical = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); }, null, [], false, static function( object $meeting ) use ( &$constantProjectionCalls ): string { $constantProjectionCalls++; return 'Projected title'; } );
	meeting_activity_assert_error( $staleCanonical, 'activity_thread_changed', 409, false );
	meeting_activity_assert( 0 === $factoryCalls && $constantProjectionCalls >= 2 && [] === $database->activities && [] === $database->updates && 0 === meeting_activity_counts()['index_syncs'], 'canonical title change was masked by a constant topic projection or reached writes' );
	$observations['stale_canonical_title'] = [ 'error' => $staleCanonical->get_error_code(), 'factory_calls' => $factoryCalls, 'projection_calls' => $constantProjectionCalls, 'metrics' => meeting_activity_counts() ];

	meeting_activity_reset();
	$database = $GLOBALS['wpdb'];
	$GLOBALS['meeting_activity_admission_projection_title'] = 'Projected title A';
	$database->after_lock = static function( Meeting_Creation_Fixture_DB $db, string $name ): bool {
		if ( meeting_activity_fence_lock_name( 'topic|groups|42|Projected title A' ) !== $name ) return false;
		$GLOBALS['meeting_activity_admission_projection_title'] = 'Projected title B';
		return true;
	};
	$factoryCalls = 0;
	$staleProjection = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); }, null, [], false, static fn( object $meeting ): string => (string) $GLOBALS['meeting_activity_admission_projection_title'] );
	meeting_activity_assert_error( $staleProjection, 'activity_thread_changed', 409, false );
	meeting_activity_assert( 0 === $factoryCalls && [] === $database->activities && [] === $database->updates, 'stale projected topic title reached the meeting activity factory or writes' );
	$observations['stale_projected_title'] = [ 'error' => $staleProjection->get_error_code(), 'factory_calls' => $factoryCalls, 'metrics' => meeting_activity_counts() ];

	meeting_activity_reset();
	$database = $GLOBALS['wpdb'];
	$database->after_lock = static function( Meeting_Creation_Fixture_DB $db, string $name ): bool {
		if ( meeting_activity_fence_lock_name( 'topic|groups|42|Seed meeting' ) !== $name ) return false;
		$db->meetings[500]->activity_id = 777;
		return true;
	};
	$factoryCalls = 0;
	$stalePointer = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert_error( $stalePointer, 'activity_thread_changed', 409, false );
	meeting_activity_assert( 0 === $factoryCalls && 777 === (int) $database->meetings[500]->activity_id && [] === $database->activities && [] === $database->updates, 'pointer change after topic admission reached the factory or pointer write' );
	$observations['stale_pointer'] = [ 'error' => $stalePointer->get_error_code(), 'factory_calls' => $factoryCalls, 'canonical_pointer' => (int) $database->meetings[500]->activity_id, 'metrics' => meeting_activity_counts() ];

	meeting_activity_reset( [ 'activity_id' => 777, 'title' => $topicTitle ] );
	meeting_activity_seed_source( 777 );
	meeting_creation_seed_activity_meta( 777, 'iarf_topic_title', $topicTitle );
	$database = $GLOBALS['wpdb'];
	$database->after_activity_read = static function( Meeting_Creation_Fixture_DB $db, mixed $row, string $sql ): bool {
		if ( ! str_contains( $sql, 'SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM `wp_bp_activity` WHERE id=777 FOR UPDATE' ) ) return false;
		$GLOBALS['meeting_activity_admission_source_seam_fired'] = true;
		$db->activities[777]->item_id = 43;
		return true;
	};
	$factoryCalls = 0;
	$staleSource = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert_error( $staleSource, 'activity_thread_changed', 409, false, 777 );
	meeting_activity_assert( ! empty( $GLOBALS['meeting_activity_admission_source_seam_fired'] ) && 0 === $factoryCalls && 777 === (int) $database->activities[777]->id && 43 === (int) $database->activities[777]->item_id && [] === $database->updates, 'source tuple change after the captured Coordinator preview was not refused before writes' );
	$observations['stale_source'] = [ 'error' => $staleSource->get_error_code(), 'factory_calls' => $factoryCalls, 'seam_after_captured_preview' => true, 'activity_item_id_after_change' => (int) $database->activities[777]->item_id, 'metrics' => meeting_activity_counts() ];

	$rawTopicTitle = 'R\\éunion Ω';
	meeting_activity_reset( [ 'title' => $rawTopicTitle ] );
	meeting_activity_register_admission_probe();
	$database = $GLOBALS['wpdb'];
	$GLOBALS['meeting_activity_admission_probe'] = [];
	$GLOBALS['meeting_activity_admission_probe_active'] = true;
	$admissionAfter = static function( array $prepared ): bool {
		$id = (int) $prepared['activity_id'];
		$meetingId = (int) $prepared['meeting']->id;
		$title = (string) $prepared['meeting']->title;
		if ( true !== IARF_Resource_Activity_Service::write_meta( $id, 'iarf_meeting_id', $meetingId ) ) return false;
		if ( true !== IARF_Resource_Activity_Service::write_meta( $id, 'iarf_topic_title', $title ) ) return false;
		iarf_trigger_index_sync_for_activity( $id );
		iarf_schedule_mention_scan( $id );
		return true;
	};
	$prepared = meeting_activity_prepare_direct( 42, 500, null, $admissionAfter );
	$GLOBALS['meeting_activity_admission_probe_active'] = false;
	meeting_activity_assert( is_array( $prepared ) && 901 === (int) $prepared['activity_id'] && true === $prepared['created'] && true === $prepared['linked'], 'admitted new-root preparation did not create and link one card' );
	meeting_activity_assert( [ [ 'activity_id' => 901, 'root_held' => true, 'connection_id' => $database->connection_id ] ] === $GLOBALS['meeting_activity_admission_probe'], 'priority-five metadata-producing hook ran before the new root lease was held' );
	meeting_activity_assert( 901 === (int) $database->meetings[500]->activity_id && '500' === (string) ( IARF_Resource_Activity_Service::read_meta( 901, 'iarf_meeting_id' ) ) && $rawTopicTitle === IARF_Resource_Activity_Service::read_meta( 901, 'iarf_topic_title' ), 'the post-admission projection did not preserve raw scalar metadata through slash and Unicode roundtrip' );
	meeting_activity_assert( 1 === count( $GLOBALS['meeting_creation_effects']['mention_scans'] ) && true === ( $GLOBALS['meeting_creation_effects']['durable_state_at_queues'][0]['metadata_ready'] ?? false ) && 901 === (int) ( $GLOBALS['meeting_creation_effects']['durable_state_at_queues'][0]['meeting_activity_id'] ?? 0 ), 'mention scan was not queued exactly once after pointer and raw metadata readback' );
	$database->activity_meta_modes['iarf_topic_title'][] = 'false_unchanged';
	$unchanged = IARF_Resource_Activity_Service::write_meta( 901, 'iarf_topic_title', $rawTopicTitle );
	meeting_activity_assert( true === $unchanged && $rawTopicTitle === IARF_Resource_Activity_Service::read_meta( 901, 'iarf_topic_title' ), 'matching false metadata update was not accepted after exact raw readback' );
	$expectedSuccessfulOrder = [
		IARF_Activity_Thread_Fence::resource_lock_name( $database, 'new_group_meeting', 500 ),
		meeting_creation_lock_name( 'activity', 500 ),
		meeting_activity_fence_lock_name( 'topic|groups|42|' . $rawTopicTitle ),
		meeting_activity_fence_lock_name( '901' ),
	];
	$successfulLockOrder = meeting_activity_counts()['lock_order'];
	meeting_activity_assert( $expectedSuccessfulOrder === array_slice( $successfulLockOrder, 0, count( $expectedSuccessfulOrder ) ), 'new-root preparation acquired its locks outside resource, legacy, topic, sorted-root order' );
	$leasesBeforeRelease = [];
	foreach ( [ $expectedSuccessfulOrder[0], $expectedSuccessfulOrder[2], $expectedSuccessfulOrder[3] ] as $name ) $leasesBeforeRelease[$name] = $database->named_lock_owners[$name] ?? null;
	meeting_activity_assert( array_fill_keys( [ $expectedSuccessfulOrder[0], $expectedSuccessfulOrder[2], $expectedSuccessfulOrder[3] ], $database->connection_id ) === $leasesBeforeRelease && ! isset( $database->named_lock_owners[$expectedSuccessfulOrder[1]] ), 'request leases were not retained for resource/topic/root scopes or the legacy lock was not released' );
	IARF_Activity_Thread_Fence::release_request();
	meeting_activity_assert( [] === $database->named_lock_owners && [] === $database->locks, 'explicit request cleanup did not release retained admission leases' );
	$observations['priority_five_and_checked_metadata'] = [ 'created_activity_id' => (int) $prepared['activity_id'], 'priority_five_root_held' => true, 'pointer_ready_before_mention' => true, 'metadata_ready_before_mention' => true, 'mention_queues' => count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'matching_false_accepted' => true, 'retained_leases_before_release' => $leasesBeforeRelease, 'lock_order' => $successfulLockOrder, 'metrics' => meeting_activity_counts() ];

	meeting_activity_reset();
	$database = $GLOBALS['wpdb'];
	$factoryCalls = 0;
	$first = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_array( $first ) && 901 === (int) $first['activity_id'] && true === $first['created'], 'same-ID adoption coverage failed to create its first source' );
	IARF_Activity_Thread_Fence::release_request();
	$retryFactoryCalls = 0;
	$adopted = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$retryFactoryCalls ): mixed { $retryFactoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_array( $adopted ) && 901 === (int) $adopted['activity_id'] && false === $adopted['created'] && false === $adopted['linked'] && 0 === $retryFactoryCalls && 1 === count( $database->activities ), 'existing same-ID source was duplicated or incorrectly relinked on retry' );
	$observations['same_id_adoption'] = [ 'first_activity_id' => (int) $first['activity_id'], 'adopted_activity_id' => (int) $adopted['activity_id'], 'factory_calls' => $factoryCalls, 'retry_factory_calls' => $retryFactoryCalls, 'metrics' => meeting_activity_counts() ];

	meeting_activity_reset();
	$database = $GLOBALS['wpdb'];
	$GLOBALS['meeting_creation_bp_activity_add_mode'] = 'retained_throw';
	$throwFactoryCalls = 0;
	$thrown = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$throwFactoryCalls ): mixed { $throwFactoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert_error( $thrown, 'meeting_activity_create_failed', 503, false, 901 );
	meeting_activity_assert( 1 === $throwFactoryCalls && isset( $GLOBALS['wpdb']->activities[901] ) && 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && [] === $GLOBALS['meeting_creation_effects']['mention_scans'], 'throw after BuddyPress after-save lost the known source or continued into pointer/mention work' );
	$GLOBALS['meeting_creation_bp_activity_add_mode'] = 'normal';
	$throwRetryFactoryCalls = 0;
	$adoptedThrow = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$throwRetryFactoryCalls ): mixed { $throwRetryFactoryCalls++; return meeting_activity_factory( $meeting ); } );
	meeting_activity_assert( is_array( $adoptedThrow ) && 901 === (int) $adoptedThrow['activity_id'] && false === $adoptedThrow['created'] && true === $adoptedThrow['linked'] && 0 === $throwRetryFactoryCalls && 1 === count( $GLOBALS['wpdb']->activities ) && 901 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'retry did not adopt the retained source ID after the post-hook factory throw' );
	$observations['throw_after_after_save_adoption'] = [ 'error' => $thrown->get_error_code(), 'known_activity_id' => (int) ( $thrown->get_error_data()['activity_id'] ?? 0 ), 'first_factory_calls' => $throwFactoryCalls, 'retry_factory_calls' => $throwRetryFactoryCalls, 'adopted_activity_id' => (int) $adoptedThrow['activity_id'], 'metrics' => meeting_activity_counts() ];

	$metadataFaults = [];
	foreach ( [ 'false_no_write', 'throw_before_apply', 'throw_after_apply', 'conflicting_duplicates', 'diagnostic', 'raw_read_throw' ] as $mode ) {
		meeting_activity_reset();
		if ( 'raw_read_throw' === $mode ) $GLOBALS['wpdb']->activity_meta_read_modes['iarf_meeting_id'][] = [ 'throw' => true ];
		else $GLOBALS['wpdb']->activity_meta_modes['iarf_topic_title'][] = $mode;
		$params = meeting_activity_create_params( 'meeting-admission-metadata-' . $mode . '-v1' );
		$result = meeting_activity_publish_committed( $params );
		$data = meeting_activity_assert_error( $result, 'resource_activity_projection_failed', 503, false, 901 );
		meeting_activity_assert( isset( $GLOBALS['wpdb']->meetings[500] ) && 901 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && isset( $GLOBALS['wpdb']->activities[901] ), "{$mode} creation metadata fault rolled back the canonical meeting, activity pointer, or source" );
		meeting_activity_assert( 0 === count( $GLOBALS['meeting_creation_effects']['index_sync'] ) && 0 === count( $GLOBALS['meeting_creation_effects']['topic_recalculations'] ) && [] === $GLOBALS['meeting_creation_effects']['mention_scans'] && [] === $GLOBALS['meeting_creation_effects']['notifications'] && [] === $GLOBALS['meeting_creation_effects']['durable_state_at_queues'] && 0 === meeting_activity_legacy_event_count(), "{$mode} creation metadata fault continued into index or delivery work" );
		$metadataFaults[$mode] = [ 'error' => $result->get_error_code(), 'status' => (int) $data['status'], 'retryable' => (bool) $data['retryable'], 'canonical_id' => (int) $GLOBALS['wpdb']->meetings[500]->id, 'activity_id' => 901, 'raw_topic_rows' => array_values( array_filter( $GLOBALS['wpdb']->activity_meta_rows[901] ?? [], static fn( array $row ): bool => 'iarf_topic_title' === ( $row['meta_key'] ?? '' ) ) ), 'metrics' => meeting_activity_counts() ];
	}
	$observations['created_metadata_faults'] = $metadataFaults;

	meeting_activity_seed_primary_projection_fixture( 'success' );
	$GLOBALS['wpdb']->activity_meta_modes['iarf_topic_title'][] = 'throw_after_apply';
	$updatedTitle = 'Updated title with metadata failure';
	$updatedBody = '<p>Updated canonical and activity body.</p>';
	$updatedFault = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => $updatedTitle, 'announcement' => $updatedBody ] );
	$updatedData = meeting_activity_assert_error( $updatedFault, 'resource_activity_projection_failed', 503, false, 777 );
	meeting_activity_assert( $updatedTitle === $GLOBALS['wpdb']->meetings[500]->title && $updatedBody === $GLOBALS['wpdb']->meetings[500]->announcement && $updatedBody === $GLOBALS['wpdb']->activities[777]->content && str_contains( (string) $GLOBALS['wpdb']->activities[777]->action, $updatedTitle ), 'update metadata failure did not retain the canonical and already-saved primary activity changes' );
	meeting_activity_assert( [] === $GLOBALS['meeting_creation_effects']['index_sync'] && [] === $GLOBALS['meeting_creation_effects']['topic_recalculations'] && [] === $GLOBALS['meeting_creation_effects']['topic_access_renames'] && [] === $GLOBALS['meeting_creation_effects']['activity_child_reads'] && [] === $GLOBALS['meeting_creation_effects']['notifications'] && 0 === meeting_activity_legacy_event_count(), 'update metadata failure continued into child, access, index, or delivery effects' );
	$mentionPosition = meeting_activity_trace_position( 'mention_queue' );
	$metadataAttemptPosition = meeting_activity_trace_position( 'activity_meta_attempt' );
	meeting_activity_assert( null !== $mentionPosition && null !== $metadataAttemptPosition && $mentionPosition < $metadataAttemptPosition, 'update fixture failed to distinguish the after-save mention queue from later metadata failure' );
	$observations['updated_metadata_fault'] = [ 'error' => $updatedFault->get_error_code(), 'status' => (int) $updatedData['status'], 'retryable' => (bool) $updatedData['retryable'], 'canonical_update_retained' => true, 'primary_activity_update_retained' => true, 'mention_before_metadata_failure' => true, 'index_syncs' => count( $GLOBALS['meeting_creation_effects']['index_sync'] ), 'delivery_queues' => count( $GLOBALS['meeting_creation_effects']['notifications'] ) + meeting_activity_legacy_event_count(), 'metrics' => meeting_activity_counts() ];

	meeting_activity_reset( [ 'activity_id' => 901 ] );
	meeting_activity_seed_source( 901 );
	$sourceBeforeIndexFailure = meeting_activity_source_observation( 901 );
	$factoryCalls = 0;
	$afterCalls = 0;
	$indexFailure = meeting_activity_prepare_direct(
		42,
		500,
		static function( object $meeting ) use ( &$factoryCalls ): mixed { $factoryCalls++; return meeting_activity_factory( $meeting ); },
		static function( array $prepared ) use ( &$afterCalls ): WP_Error { $afterCalls++; return new WP_Error( 'topic_index_unavailable', 'The checked topic index could not be synchronized.', [ 'status' => 503 ] ); },
		[],
		true
	);
	$indexFailureData = meeting_activity_assert_error( $indexFailure, 'topic_index_unavailable', 503, false, 901 );
	meeting_activity_assert( 0 === $factoryCalls && 1 === $afterCalls && 901 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && $sourceBeforeIndexFailure === meeting_activity_source_observation( 901 ), 'non-retryable topic-index failure changed the retained source/pointer or retried its factory' );
	meeting_activity_assert( [] === $GLOBALS['meeting_creation_effects']['activity_adds'] && [] === $GLOBALS['meeting_creation_effects']['notifications'] && [] === $GLOBALS['meeting_creation_effects']['mention_scans'] && 0 === meeting_activity_legacy_event_count(), 'non-retryable topic-index failure dispatched activity or notification work' );
	$observations['topic_index_error_policy'] = [ 'error' => $indexFailure->get_error_code(), 'status' => (int) $indexFailureData['status'], 'retryable' => (bool) $indexFailureData['retryable'], 'factory_calls' => $factoryCalls, 'after_verified_calls' => $afterCalls, 'retained_pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'retained_source' => meeting_activity_source_observation( 901 ), 'delivery_queues' => 0 ];

	$GLOBALS['meeting_activity_cases']['admission'] = $observations;
}

function meeting_activity_run_delete_fence(): void {
	$observations = [];
	foreach ( [ 'topic' => 'topic|groups|42|Meeting topic', 'root' => '901' ] as $fence => $label ) {
		meeting_activity_reset();
		$meeting = clone $GLOBALS['wpdb']->meetings[500];
		$meeting->activity_id = 901;
		unset( $GLOBALS['wpdb']->meetings[500] );
		$GLOBALS['meeting_deletion_target_id'] = 500;
		meeting_activity_seed_source( 901 );
		bp_activity_update_meta( 901, 'iarf_topic_title', 'Meeting topic' );
		if ( 'root' === $fence ) {
			meeting_activity_seed_source( 902, 42, 500 );
			bp_activity_update_meta( 902, 'iarf_topic_title', 'Meeting topic' );
		}
		$contestedLock = meeting_activity_fence_lock_name( $label );
		$foreignConnection = 424242;
		$GLOBALS['wpdb']->named_lock_owners[$contestedLock] = $foreignConnection;
		$sourceBefore = clone $GLOBALS['wpdb']->activities[901];
		$result = ( new IARF_Meeting_Activity_Service() )->delete_for_deleted_meeting( $meeting );
		meeting_activity_assert_error( $result, 'activity_thread_busy', 409, false, 901 );
		meeting_activity_assert( [] === $GLOBALS['meeting_creation_activity_deletes'], "{$fence} fence contention called the BuddyPress delete helper" );
		meeting_activity_assert( $sourceBefore == $GLOBALS['wpdb']->activities[901] && isset( $GLOBALS['wpdb']->activities[901] ), "{$fence} fence contention changed or removed the meeting activity" );
		meeting_activity_assert( $foreignConnection === ( $GLOBALS['wpdb']->named_lock_owners[$contestedLock] ?? null ), "{$fence} fence contention changed the competing connection's lease" );
		$attempted = array_values( array_filter( $GLOBALS['wpdb']->lock_calls, static fn( array $call ): bool => 'get' === ( $call['method'] ?? '' ) && $contestedLock === ( $call['name'] ?? '' ) ) );
		meeting_activity_assert( 1 === count( $attempted ) && 'busy' === $attempted[0]['mode'], "{$fence} fence did not stop on the competing named lock" );
		if ( 'root' === $fence ) {
			$topicLock = meeting_activity_fence_lock_name( 'topic|groups|42|Meeting topic' );
			$topicReleases = array_values( array_filter( $GLOBALS['wpdb']->lock_calls, static fn( array $call ): bool => 'release' === ( $call['method'] ?? '' ) && $topicLock === ( $call['name'] ?? '' ) ) );
			$ownerReads = array_values( array_filter( $GLOBALS['wpdb']->lock_calls, static fn( array $call ): bool => 'owner' === ( $call['method'] ?? '' ) && $topicLock === ( $call['name'] ?? '' ) ) );
			$ownedObservations = array_filter( $ownerReads, static fn( array $call ): bool => $GLOBALS['wpdb']->connection_id === $call['owner'] && $call['owner'] === $call['connection'] );
			$releasedObservations = array_filter( $ownerReads, static fn( array $call ): bool => null === $call['owner'] && $GLOBALS['wpdb']->connection_id === $call['connection'] );
			meeting_activity_assert( 1 === count( $topicReleases ) && count( $ownedObservations ) >= 2 && count( $releasedObservations ) >= 1, 'root contention did not verify and release the coordinator-owned topic lease' );
			meeting_activity_assert( 0 === array_sum( $GLOBALS['wpdb']->locks ) && ! array_key_exists( $topicLock, $GLOBALS['wpdb']->named_lock_owners ), 'root contention leaked its acquired topic lease' );
		}
		$observations[$fence] = [ 'error' => $result->get_error_code(), 'status' => meeting_activity_error_status( $result ), 'delete_attempts' => count( $GLOBALS['meeting_creation_activity_deletes'] ), 'activity_ids_retained' => array_map( 'intval', array_keys( $GLOBALS['wpdb']->activities ) ), 'competing_lock_preserved' => true, 'released_owned_topic_lock' => 'root' === $fence ];
	}
	$GLOBALS['meeting_activity_cases']['delete_fence'] = $observations;
}

function meeting_activity_run_scheduled(): void {
	meeting_activity_reset( [ 'publish_activity' => 1, 'activity_id' => 0, 'announcement' => 'Canonical source body', 'completion_actor_user_id' => 0 ] );
	$service = new IARF_Meetings_Service();
	$intent = [ 'selected_start_at' => '2099-01-15 10:00:00', 'meeting_title' => 'Frozen called title', 'announcement' => 'Frozen opaque called body', 'actor_user_id' => 55, 'publish_activity' => true, 'notify_all' => false, 'duration_minutes' => 75, 'timezone' => 'Europe/Warsaw', 'notification_subject' => '' ];
	$guardCalls = 0; $guard = static function() use ( &$guardCalls ): bool { $guardCalls++; return true; };
	$GLOBALS['wpdb']->faults['update:activity_link'][] = 'zero_drop';
	$failed = $service->process_scheduled_poll_completion_effect( 500, 'activity', $intent, $guard );
	$data = meeting_activity_assert_error( $failed, null, 409, true, 901 );
	meeting_activity_assert( 0 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && isset( $GLOBALS['wpdb']->activities[901] ) && [] === $GLOBALS['meeting_creation_effects']['mention_scans'] && [] === $GLOBALS['meeting_creation_effects']['notifications'], 'scheduled pointer loss did not retain only the source while withholding effects' );
	$attempts = count( $GLOBALS['meeting_creation_effects']['activity_attempts'] );
	$retry = $service->process_scheduled_poll_completion_effect( 500, 'activity', $intent, $guard );
	meeting_activity_assert( is_array( $retry ) && 901 === (int) ( $retry['activity_id'] ?? 0 ) && 1 === count( $GLOBALS['meeting_creation_effects']['activity_attempts'] ) && 901 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'scheduled retry failed to adopt its retained activity source without a second factory' );
	$source = $GLOBALS['wpdb']->activities[901];
	meeting_activity_assert( 55 === (int) $source->user_id && hash( 'sha256', 'Frozen opaque called body' ) === hash( 'sha256', (string) $source->content ), 'scheduled activity lost its immutable announcement or saved manager actor' );
	$notification = $service->process_scheduled_poll_completion_effect( 500, 'notification', $intent, $guard );
	meeting_activity_assert( is_array( $notification ) && 1 === count( $GLOBALS['meeting_creation_effects']['notifications'] ) && 1 === count( $GLOBALS['meeting_creation_effects']['activity_attempts'] ), 'notification completion repeated the activity factory or failed to queue once' );
	$queue = $GLOBALS['meeting_creation_effects']['notifications'][0] ?? [];
	meeting_activity_assert( 901 === (int) ( $queue['activity_id'] ?? 0 ) && hash( 'sha256', 'Frozen opaque called body' ) === (string) ( $queue['context']['announcement_sha256'] ?? '' ), 'notification effect did not retain its frozen occurrence intent' );
	$database = $GLOBALS['wpdb'];
	$legacyLock = meeting_creation_lock_name( 'activity', 500 );
	$requestLeaseNames = [
		IARF_Activity_Thread_Fence::resource_lock_name( $database, 'new_group_meeting', 500 ),
		meeting_activity_fence_lock_name( 'topic|groups|42|Frozen called title' ),
		meeting_activity_fence_lock_name( '901' ),
	];
	$legacyGets = array_values( array_filter( $database->lock_calls, static fn( array $call ): bool => 'get' === ( $call['method'] ?? '' ) && $legacyLock === ( $call['name'] ?? '' ) ) );
	$legacyReleases = array_values( array_filter( $database->lock_calls, static fn( array $call ): bool => 'release' === ( $call['method'] ?? '' ) && $legacyLock === ( $call['name'] ?? '' ) ) );
	$expectedRequestLocks = array_fill_keys( $requestLeaseNames, 1 );
	$expectedRequestOwners = array_fill_keys( $requestLeaseNames, $database->connection_id );
	meeting_activity_assert( $guardCalls >= 4 && array_fill( 0, count( $legacyGets ), 'success' ) === array_column( $legacyGets, 'mode' ) && count( $legacyGets ) === count( $legacyReleases ) && array_fill( 0, count( $legacyReleases ), 'success' ) === array_column( $legacyReleases, 'mode' ) && ! array_key_exists( $legacyLock, $database->named_lock_owners ), 'scheduled effects skipped lease guards or failed to release every nested legacy activity lock' );
	meeting_activity_assert( $expectedRequestLocks === $database->locks && $expectedRequestOwners === $database->named_lock_owners, 'scheduled completion did not retain exactly the admitted resource/topic/root request leases' );
	$releaseCountBeforeRequestCleanup = count( array_filter( $database->lock_calls, static fn( array $call ): bool => 'release' === ( $call['method'] ?? '' ) ) );
	IARF_Activity_Thread_Fence::release_request();
	$allReleaseCalls = array_values( array_filter( $database->lock_calls, static fn( array $call ): bool => 'release' === ( $call['method'] ?? '' ) ) );
	$requestCleanupCalls = array_slice( $allReleaseCalls, $releaseCountBeforeRequestCleanup );
	$leaseLifecycle = [ 'retained_request_locks' => array_keys( $expectedRequestOwners ), 'retained_request_owners' => $expectedRequestOwners, 'legacy_activity_gets' => count( $legacyGets ), 'legacy_activity_releases' => count( $legacyReleases ), 'request_cleanup_release_order' => array_column( $requestCleanupCalls, 'name' ), 'locks_remaining_after_cleanup' => $database->locks, 'owners_remaining_after_cleanup' => $database->named_lock_owners ];
	meeting_activity_assert( $requestLeaseNames === array_column( $requestCleanupCalls, 'name' ) && array_fill( 0, count( $requestLeaseNames ), 'success' ) === array_column( $requestCleanupCalls, 'mode' ) && [] === $database->locks && [] === $database->named_lock_owners, 'scheduled request cleanup did not release exactly its retained resource/topic/root leases' );
	$GLOBALS['meeting_activity_cases']['scheduled'] = [ 'first_attempt' => [ 'error' => $failed->get_error_code(), 'status' => meeting_activity_error_status( $failed ), 'retryable' => (bool) ( $data['retryable'] ?? false ), 'source_id' => (int) ( $data['activity_id'] ?? 0 ) ], 'retry_adopted_id' => 901, 'notification_queue_context' => $queue['context'] ?? [], 'lease_guard_calls' => $guardCalls, 'lease_lifecycle' => $leaseLifecycle, 'coverage_boundary' => [ 'real_outbox_ledger_exercised' => false, 'completed_or_terminal_outbox_replay_asserted' => false ], 'measurements' => meeting_activity_counts() ];
}

function meeting_activity_run_manual_update(): void {
	$observations = [];
	meeting_activity_reset( [ 'publish_activity' => 1, 'activity_id' => 0 ] );
	$published = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'announcement' => 'Manual opaque update body' ] );
	meeting_activity_assert( is_array( $published ) && (int) $published['activity_id'] > 0 && (int) $GLOBALS['wpdb']->meetings[500]->activity_id === (int) $published['activity_id'], 'manual update did not create and link the missing activity' );
	$observations['missing_pointer'] = [ 'meeting_activity_id' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'activity_rows' => count( $GLOBALS['wpdb']->activities ), 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset( [ 'publish_activity' => 1, 'activity_id' => 0 ] ); $GLOBALS['wpdb']->faults['update:activity_link'][] = 'zero_drop';
	$pointerFailure = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Primary saved before activity failure', 'announcement' => 'Manual opaque update body' ] );
	meeting_activity_assert( is_wp_error( $pointerFailure ) && 409 === meeting_activity_error_status( $pointerFailure ) && 'Primary saved before activity failure' === $GLOBALS['wpdb']->meetings[500]->title && [] === $GLOBALS['meeting_creation_effects']['notifications'] && [] === $GLOBALS['meeting_creation_effects']['index_sync'], 'manual pointer failure rolled back primary state or continued secondary effects' );
	$observations['pointer_failure'] = [ 'error' => $pointerFailure->get_error_code(), 'status' => meeting_activity_error_status( $pointerFailure ), 'activity_pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset( [ 'publish_activity' => 1, 'activity_id' => 777 ] ); meeting_activity_seed_source( 777 ); $GLOBALS['meeting_creation_activity_save_success'] = false;
	$saveFailure = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Existing activity save failure' ] );
	meeting_activity_assert( is_wp_error( $saveFailure ) && in_array( meeting_activity_error_status( $saveFailure ), [ 500, 503 ], true ) && [] === $GLOBALS['meeting_creation_effects']['notifications'] && [] === $GLOBALS['meeting_creation_effects']['index_sync'], 'failed existing BP activity save continued to notifications or index work' );
	$observations['existing_save_failure'] = [ 'error' => $saveFailure->get_error_code(), 'status' => meeting_activity_error_status( $saveFailure ), 'activity_id' => 777, 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset( [ 'publish_activity' => 1, 'activity_id' => 778 ] ); meeting_activity_seed_source( 778 ); $GLOBALS['meeting_creation_notification_queue_success'] = false;
	$queueFailure = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'announcement' => 'Queue failure opaque body', 'send_schedule_notification' => true ] );
	meeting_activity_assert( is_wp_error( $queueFailure ) && 'notification_enqueue_failed' === $queueFailure->get_error_code() && 1 === count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'manual schedule queue failure was not returned to the caller' );
	$observations['queue_failure'] = [ 'error' => $queueFailure->get_error_code(), 'status' => meeting_creation_error_status( $queueFailure ), 'activity_pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset( [ 'publish_activity' => 0, 'activity_id' => 779 ] );
	$stalePointer = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => 'Saved without replacing stale activity' ] );
	meeting_activity_assert( is_wp_error( $stalePointer ) && 'Saved without replacing stale activity' === $GLOBALS['wpdb']->meetings[500]->title && 779 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'manual update with publishing disabled did not retain primary text and stale pointer as a reconciliation error' );
	meeting_activity_assert( [] === $GLOBALS['meeting_creation_effects']['activity_attempts'] && [] === $GLOBALS['wpdb']->activities && [] === $GLOBALS['meeting_creation_effects']['notifications'] && [] === $GLOBALS['meeting_creation_effects']['mention_scans'] && [] === $GLOBALS['meeting_creation_effects']['index_sync'], 'manual update created a replacement activity or follow-up despite publish_activity=false' );
	$observations['stale_disabled_pointer'] = [ 'error' => $stalePointer->get_error_code(), 'status' => meeting_activity_error_status( $stalePointer ), 'activity_pointer' => 779, 'activity_factory_calls' => count( $GLOBALS['meeting_creation_effects']['activity_attempts'] ), 'measurements' => meeting_activity_counts() ];
	$GLOBALS['meeting_activity_cases']['manual_update'] = $observations;
}

function meeting_activity_seed_primary_projection_fixture( string $saveMode ): void {
	meeting_activity_reset( [ 'publish_activity' => 1, 'activity_id' => 777, 'title' => 'Old meeting title', 'announcement' => 'Old meeting payload', 'notify_all' => 0 ] );
	meeting_activity_seed_source( 777, 42, 500, [ 'user_id' => 66, 'action' => 'Original activity action', 'content' => 'Original activity payload' ] );
	meeting_activity_seed_source( 778, 42, 500, [ 'type' => 'activity_comment', 'component' => 'activity', 'item_id' => 777, 'secondary_item_id' => 777, 'user_id' => 68, 'action' => 'Child activity action', 'content' => 'Child activity payload' ] );
	meeting_activity_seed_source( 779, 42, 500, [ 'type' => 'activity_comment', 'component' => 'activity', 'item_id' => 990, 'secondary_item_id' => 990, 'user_id' => 69, 'action' => 'Foreign root child action', 'content' => 'Foreign root child payload' ] );
	$GLOBALS['meeting_creation_activity_save_success'] = 'false' === $saveMode ? false : true;
	$GLOBALS['meeting_creation_activity_save_mode'] = 'false' === $saveMode ? 'success' : $saveMode;
	$GLOBALS['meeting_creation_group_themes'] = [ [ 'slug' => 'meetings' ] ];
	$GLOBALS['meeting_creation_child_activities'] = [ clone $GLOBALS['wpdb']->activities[778], clone $GLOBALS['wpdb']->activities[779] ];
	$GLOBALS['meeting_creation_topic_access_seam_enabled'] = true;
	meeting_creation_seed_activity_meta( 777, 'iarf_topic_title', 'Old meeting title' );
	meeting_creation_seed_activity_meta( 777, 'iarf_theme_slug', 'legacy-theme' );
	meeting_creation_seed_activity_meta( 777, '_iarf_notify_all', 0 );
	meeting_creation_seed_activity_meta( 778, 'iarf_topic_title', 'Old meeting title' );
	meeting_creation_seed_activity_meta( 779, 'iarf_topic_title', 'Foreign root topic' );
	$GLOBALS['wpdb']->topics_index[1] = (object) [ 'id' => 1, 'title' => 'Old meeting title', 'group_id' => 42 ];
}

function meeting_activity_run_primary_save_projection(): void {
	$observations = [];
	$newTitle = 'Updated meeting title';
	$newBody = '<p>Opaque updated meeting activity payload.</p>';
	$failureModes = [ 'false', 'throw_before_apply', 'throw_after_apply' ];
	foreach ( $failureModes as $mode ) {
		meeting_activity_seed_primary_projection_fixture( $mode );
		$result = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => $newTitle, 'announcement' => $newBody, 'notify_all' => true ] );
		$status = 'false' === $mode ? 500 : 503;
		$data = meeting_activity_assert_error( $result, 'meeting_activity_save_failed', $status, false, 777 );
		$activity = $GLOBALS['wpdb']->activities[777];
		$expectedActivityBody = 'throw_after_apply' === $mode ? $newBody : 'Original activity payload';
		meeting_activity_assert( $newTitle === $GLOBALS['wpdb']->meetings[500]->title && $newBody === $GLOBALS['wpdb']->meetings[500]->announcement, "{$mode} projection save incorrectly rolled back the canonical meeting row" );
		$expectedActivityAction = 'throw_after_apply' === $mode ? $newTitle : 'Original activity action';
		meeting_activity_assert( $expectedActivityBody === $activity->content && 66 === (int) $activity->user_id && str_contains( $activity->action, $expectedActivityAction ), "{$mode} activity save did not retain exactly the expected primary row state and actor" );
		meeting_activity_assert( [ 'iarf_topic_title' => 'Old meeting title', 'iarf_theme_slug' => 'legacy-theme', '_iarf_notify_all' => 0 ] === $GLOBALS['meeting_creation_effects']['activity_meta'][777], "{$mode} save changed root projection metadata" );
		meeting_activity_assert( 'Old meeting title' === $GLOBALS['meeting_creation_effects']['activity_meta'][778]['iarf_topic_title'] && 'Old meeting title' === $GLOBALS['wpdb']->topics_index[1]->title, "{$mode} save changed child topic metadata or the topic index" );
		meeting_activity_assert( 'Foreign root topic' === $GLOBALS['meeting_creation_effects']['activity_meta'][779]['iarf_topic_title'], "{$mode} save changed a comment owned by a different root" );
		meeting_activity_assert( [] === $GLOBALS['meeting_creation_effects']['activity_child_reads'] && [] === $GLOBALS['meeting_creation_effects']['topic_access_renames'] && [] === $GLOBALS['meeting_creation_effects']['index_sync'], "{$mode} save continued into child, access, or activity-index projection work" );
		$expectedHookMentions = 'throw_after_apply' === $mode ? 1 : 0;
		meeting_activity_assert( [] === $GLOBALS['meeting_creation_effects']['notifications'] && $expectedHookMentions === count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), "{$mode} save continued into notifications or lost the retained after-save hook effect" );
		$encoded = (string) wp_json_encode( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $data ] );
		meeting_activity_assert( ! str_contains( $encoded, 'private fixture activity save failure' ), "{$mode} save exposed the private fixture exception" );
		meeting_activity_assert( ( 'false' === $mode ? 0 : ( 'throw_after_apply' === $mode ? 1 : 0 ) ) === count( $GLOBALS['meeting_creation_effects']['activity_saves'] ), "{$mode} save reported the wrong save-application measurement" );
		$observations[$mode] = [
			'error' => $result->get_error_code(),
			'status' => (int) $data['status'],
			'retryable' => (bool) $data['retryable'],
			'reconciliation_stage' => $data['reconciliation_stage'],
			'primary_saved' => true,
			'activity_primary_row_retained' => 'throw_after_apply' === $mode,
			'after_save_hook_mentions_retained' => count( $GLOBALS['meeting_creation_effects']['mention_scans'] ),
			'projection_effects' => [ 'child_reads' => count( $GLOBALS['meeting_creation_effects']['activity_child_reads'] ), 'topic_access_renames' => count( $GLOBALS['meeting_creation_effects']['topic_access_renames'] ), 'activity_index_syncs' => count( $GLOBALS['meeting_creation_effects']['index_sync'] ) ],
		];
	}

	meeting_activity_seed_primary_projection_fixture( 'success' );
	$result = ( new IARF_Meetings_Service() )->update_meeting( 42, 500, [ 'title' => $newTitle, 'announcement' => $newBody, 'notify_all' => true ] );
	meeting_activity_assert( is_array( $result ) && $newTitle === $GLOBALS['wpdb']->meetings[500]->title && $newBody === $GLOBALS['wpdb']->meetings[500]->announcement, 'healthy projection update did not retain its canonical meeting title and payload' );
	$activity = $GLOBALS['wpdb']->activities[777];
	$rootMeta = $GLOBALS['meeting_creation_effects']['activity_meta'][777] ?? [];
	$childMeta = $GLOBALS['meeting_creation_effects']['activity_meta'][778] ?? [];
	meeting_activity_assert( 66 === (int) $activity->user_id && $newBody === $activity->content && str_contains( $activity->action, $newTitle ) && str_contains( $activity->action, '/member/66' ), 'healthy projection update changed the activity actor or lost the new title and payload' );
	meeting_activity_assert( $newTitle === ( $rootMeta['iarf_topic_title'] ?? '' ) && 'meetings' === ( $rootMeta['iarf_theme_slug'] ?? '' ) && 1 === (int) ( $rootMeta['_iarf_notify_all'] ?? 0 ), 'healthy projection update did not synchronize root topic, theme, and notify state' );
	meeting_activity_assert( $newTitle === ( $childMeta['iarf_topic_title'] ?? '' ), 'healthy projection update did not propagate the topic to its child activity' );
	meeting_activity_assert( 'Foreign root topic' === ( $GLOBALS['meeting_creation_effects']['activity_meta'][779]['iarf_topic_title'] ?? '' ), 'healthy projection update changed a comment owned by a different root' );
	$indexedScopes = array_values( array_map( static fn( object $row ): array => [ 'title' => (string) $row->title, 'group_id' => (int) $row->group_id ], $GLOBALS['wpdb']->topics_index ) );
	meeting_activity_assert( [ [ 'title' => $newTitle, 'group_id' => 42 ] ] === $indexedScopes && [ [ 'group_id' => 42, 'old_title' => 'Old meeting title', 'new_title' => $newTitle ] ] === $GLOBALS['meeting_creation_effects']['topic_access_renames'], 'healthy projection update did not replace the old scoped topic index and rename its access record' );
	meeting_activity_assert( in_array( 777, $GLOBALS['meeting_creation_effects']['index_sync'], true ) && 1 === count( $GLOBALS['meeting_creation_effects']['activity_child_reads'] ), 'healthy projection update did not run child and activity index projection' );
	meeting_activity_assert( [ [ 'title' => 'Old meeting title', 'group_id' => 42 ] ] === $GLOBALS['meeting_creation_effects']['topic_recalculations'], 'healthy projection update did not recalculate the old topic before syncing the new topic' );
	$oldTopicRecalcPosition = null;
	$newTopicIndexPosition = null;
	foreach ( $GLOBALS['meeting_creation_trace'] as $position => $event ) {
		if ( null === $oldTopicRecalcPosition && 'topic_recalculation' === ( $event['kind'] ?? '' ) ) $oldTopicRecalcPosition = $position;
		if ( null === $newTopicIndexPosition && 'activity_index' === ( $event['kind'] ?? '' ) ) $newTopicIndexPosition = $position;
	}
	meeting_activity_assert( null !== $oldTopicRecalcPosition && null !== $newTopicIndexPosition && $oldTopicRecalcPosition < $newTopicIndexPosition && $newTitle === ( $GLOBALS['meeting_creation_trace'][$newTopicIndexPosition]['topic_title'] ?? '' ), 'new topic index sync did not follow old topic recalculation with the fresh metadata title' );
	$observations['healthy'] = [
		'activity_id' => 777,
		'actor_id' => (int) $activity->user_id,
		'content_sha256' => hash( 'sha256', (string) $activity->content ),
		'action_sha256' => hash( 'sha256', (string) $activity->action ),
		'root_topic' => $rootMeta['iarf_topic_title'],
		'root_theme' => $rootMeta['iarf_theme_slug'],
		'notify_all' => (int) $rootMeta['_iarf_notify_all'],
		'child_topic' => $childMeta['iarf_topic_title'],
		'topic_index_title' => $indexedScopes[0]['title'],
		'activity_index_syncs' => count( $GLOBALS['meeting_creation_effects']['index_sync'] ),
	];
	$GLOBALS['meeting_activity_cases']['primary_save_projection'] = $observations;
}

function meeting_activity_run_republish(): void {
	$observations = [];
	meeting_activity_reset( [ 'activity_id' => 780, 'publish_activity' => 1, 'updated_at' => '2026-01-01 00:00:00' ] );
	meeting_activity_seed_source( 780, 42, 500, [ 'date_recorded' => '2026-01-01 00:00:00' ] );
	$originalUpdatedAt = $GLOBALS['wpdb']->meetings[500]->updated_at;
	$service = new IARF_Meetings_Service();
	$params = [ 'send_email_notifications' => true, 'notification_occurrence_key' => 'occurrence-same-key-01', 'notification_subject' => 'Ephemeral subject' ];
	$first = $service->republish_meeting_activity( 42, 500, $params );
	$second = $service->republish_meeting_activity( 42, 500, $params );
	$fresh = $params; $fresh['notification_occurrence_key'] = 'occurrence-fresh-key-02'; $third = $service->republish_meeting_activity( 42, 500, $fresh );
	meeting_activity_assert( is_array( $first ) && is_array( $second ) && is_array( $third ) && 780 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'republish failed to retain its existing activity pointer' );
	meeting_activity_assert( 0 === count( $GLOBALS['meeting_creation_effects']['activity_attempts'] ) && 3 === count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'republish duplicated an existing activity or omitted its explicit delivery attempts' );
	$contexts = array_column( $GLOBALS['meeting_creation_effects']['notifications'], 'context' );
	$contextHashes = array_map( static fn( array $context ): string => hash( 'sha256', (string) wp_json_encode( $context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), $contexts );
	meeting_activity_assert( $contextHashes[0] === $contextHashes[1] && $contextHashes[1] !== $contextHashes[2], 'same republish occurrence did not retain its identity or new occurrence did not change it' );
	meeting_activity_assert( '2026-10-03 12:00:00' === (string) $GLOBALS['wpdb']->activities[780]->date_recorded && $originalUpdatedAt === $GLOBALS['wpdb']->meetings[500]->updated_at, 'republish did not check the activity timestamp or changed meeting reference timestamps for an existing card' );
	meeting_activity_assert( ! property_exists( $GLOBALS['wpdb']->meetings[500], 'notification_subject' ) && ! property_exists( $GLOBALS['wpdb']->activities[780], 'notification_subject' ), 'per-send subject was persisted on canonical meeting or source activity' );
	$observations['existing'] = [ 'activity_id' => 780, 'same_occurrence_hash' => $contextHashes[0], 'fresh_occurrence_hash' => $contextHashes[2], 'date_recorded' => (string) $GLOBALS['wpdb']->activities[780]->date_recorded, 'meeting_updated_at_unchanged' => $originalUpdatedAt === $GLOBALS['wpdb']->meetings[500]->updated_at, 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset( [ 'activity_id' => 0, 'publish_activity' => 1 ] ); meeting_activity_seed_source( 781, 42, 500 );
	$repaired = ( new IARF_Meetings_Service() )->republish_meeting_activity( 42, 500, [] );
	meeting_activity_assert( is_array( $repaired ) && 781 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && 0 === count( $GLOBALS['meeting_creation_effects']['activity_attempts'] ), 'republish did not repair its missing pointer by adopting the scoped source' );
	$observations['repaired'] = [ 'activity_id' => 781, 'updated_by' => (int) $GLOBALS['wpdb']->meetings[500]->updated_by, 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset( [ 'activity_id' => 0, 'publish_activity' => 1 ] );
	$beforeMissing = clone $GLOBALS['wpdb']->meetings[500];
	$missingCard = ( new IARF_Meetings_Service() )->republish_meeting_activity( 42, 500, [] );
	$createdId = is_array( $missingCard ) ? (int) ( $missingCard['activity_id'] ?? 0 ) : 0;
	meeting_activity_assert( is_array( $missingCard ) && $createdId > 0 && $createdId === (int) $GLOBALS['wpdb']->meetings[500]->activity_id && isset( $GLOBALS['wpdb']->activities[$createdId] ) && 1 === count( $GLOBALS['meeting_creation_effects']['activity_attempts'] ), 'explicit republish did not create exactly one missing source and checked pointer' );
	$observations['created_missing'] = [ 'activity_id' => $createdId, 'meeting_before_pointer' => (int) $beforeMissing->activity_id, 'meeting_after_pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'factory_calls' => count( $GLOBALS['meeting_creation_effects']['activity_attempts'] ), 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset( [ 'activity_id' => 0, 'publish_activity' => 1 ] );
	meeting_activity_seed_source( 783 );
	$meetingBeforePointerFault = clone $GLOBALS['wpdb']->meetings[500];
	$sourceBeforePointerFault = clone $GLOBALS['wpdb']->activities[783];
	$queueCountsBeforePointerFault = [ 'legacy' => meeting_activity_legacy_event_count(), 'async' => count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'mention' => count( $GLOBALS['meeting_creation_effects']['mention_scans'] ) ];
	$GLOBALS['wpdb']->faults['update:activity_link'][] = 'zero_drop';
	$pointerFault = ( new IARF_Meetings_Service() )->republish_meeting_activity( 42, 500, [] );
	$queueCountsAfterPointerFault = [ 'legacy' => meeting_activity_legacy_event_count(), 'async' => count( $GLOBALS['meeting_creation_effects']['notifications'] ), 'mention' => count( $GLOBALS['meeting_creation_effects']['mention_scans'] ) ];
	meeting_activity_assert( is_wp_error( $pointerFault ) && 409 === meeting_activity_error_status( $pointerFault ) && $queueCountsBeforePointerFault === $queueCountsAfterPointerFault, 'republish pointer zero-drop continued to regular notification dispatch' );
	meeting_activity_assert( $meetingBeforePointerFault == $GLOBALS['wpdb']->meetings[500] && $sourceBeforePointerFault == $GLOBALS['wpdb']->activities[783] && [] === $GLOBALS['meeting_creation_effects']['activity_attempts'], 'republish pointer zero-drop changed primary/source rows or created a card' );
	$observations['pointer_zero_drop'] = [ 'error' => $pointerFault->get_error_code(), 'status' => meeting_activity_error_status( $pointerFault ), 'source_retained' => true, 'meeting_pointer' => (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'dispatch_counts_before' => $queueCountsBeforePointerFault, 'dispatch_counts_after' => $queueCountsAfterPointerFault, 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset( [ 'activity_id' => 784, 'publish_activity' => 1 ] );
	meeting_activity_seed_source( 784, 42, 500, [ 'date_recorded' => '2026-01-01 00:00:00' ] );
	$meetingBeforeDateFault = clone $GLOBALS['wpdb']->meetings[500];
	$sourceBeforeDateFault = clone $GLOBALS['wpdb']->activities[784];
	$cacheDeletesBeforeDateFault = count( $GLOBALS['meeting_creation_effects']['cache_deletes'] );
	$lastActivityBeforeDateFault = $GLOBALS['meeting_creation_effects']['activity_meta'][784]['last_activity'] ?? null;
	$dispatchCountsBeforeDateFault = [ 'legacy' => meeting_activity_legacy_event_count(), 'async' => count( $GLOBALS['meeting_creation_effects']['notifications'] ) ];
	$GLOBALS['wpdb']->faults['update:activity_date'][] = 'zero_drop';
	$dateFault = ( new IARF_Meetings_Service() )->republish_meeting_activity( 42, 500, [] );
	$dispatchCountsAfterDateFault = [ 'legacy' => meeting_activity_legacy_event_count(), 'async' => count( $GLOBALS['meeting_creation_effects']['notifications'] ) ];
	meeting_activity_assert( is_wp_error( $dateFault ) && 'meeting_activity_save_failed' === $dateFault->get_error_code() && $dispatchCountsBeforeDateFault === $dispatchCountsAfterDateFault, 'republish timestamp zero-drop reached regular notification dispatch' );
	meeting_activity_assert( $meetingBeforeDateFault == $GLOBALS['wpdb']->meetings[500] && 784 === (int) $GLOBALS['wpdb']->activities[784]->id && $sourceBeforeDateFault->date_recorded === $GLOBALS['wpdb']->activities[784]->date_recorded, 'republish timestamp zero-drop changed the primary row, removed source, or changed its persisted timestamp' );
	$cacheDeletesDuringDateFault = array_slice( $GLOBALS['meeting_creation_effects']['cache_deletes'], $cacheDeletesBeforeDateFault );
	meeting_activity_assert( [ [ 'key' => 784, 'group' => 'bp_activity' ], [ 'key' => 784, 'group' => 'activity_meta' ] ] === $cacheDeletesDuringDateFault && $lastActivityBeforeDateFault === ( $GLOBALS['meeting_creation_effects']['activity_meta'][784]['last_activity'] ?? null ), 'republish timestamp zero-drop performed effects beyond scoped admission cache retirement or changed last-activity metadata' );
	$observations['date_zero_drop'] = [ 'error' => $dateFault->get_error_code(), 'status' => meeting_activity_error_status( $dateFault ), 'date_recorded_before' => $sourceBeforeDateFault->date_recorded, 'date_recorded_after' => $GLOBALS['wpdb']->activities[784]->date_recorded, 'dispatch_counts_before' => $dispatchCountsBeforeDateFault, 'dispatch_counts_after' => $dispatchCountsAfterDateFault, 'cache_deletes_before' => $cacheDeletesBeforeDateFault, 'cache_deletes_after' => count( $GLOBALS['meeting_creation_effects']['cache_deletes'] ), 'measurements' => meeting_activity_counts() ];
	$GLOBALS['meeting_activity_cases']['republish'] = $observations;
}

function meeting_activity_run_date_fault(): void {
	$observations = [];
	$requested = '2099-02-03 04:05:06';
	foreach ( [ 'false', 'null', 'zero_drop', 'diagnostic', 'throw', 'two', 'string_one', 'readback_fault' ] as $mode ) {
		meeting_activity_reset(); meeting_activity_seed_source( 900 );
		if ( 'readback_fault' === $mode ) $GLOBALS['wpdb']->read_modes['activity'][] = [ 'result' => null, 'error' => 'private fixture SQL diagnostic' ];
		else $GLOBALS['wpdb']->faults['update:activity_date'][] = $mode;
		$result = ( new IARF_Meeting_Activity_Service() )->set_recorded_time( 42, 500, 900, $requested );
		meeting_activity_assert_error( $result, 'meeting_activity_save_failed', 503, false, 900 );
		$stored = (string) $GLOBALS['wpdb']->activities[900]->date_recorded;
		if ( in_array( $mode, [ 'diagnostic', 'readback_fault' ], true ) ) meeting_activity_assert( $requested === $stored, "{$mode} control did not retain the already-written timestamp while reporting uncertain verification" );
		else meeting_activity_assert( '2026-10-03 12:00:00' === $stored, "{$mode} timestamp failure fabricated a persisted change" );
		$observations[$mode] = [ 'error' => $result->get_error_code(), 'status' => meeting_activity_error_status( $result ), 'stored_date_sha256' => hash( 'sha256', $stored ), 'measurements' => meeting_activity_counts() ];
	}
	meeting_activity_reset(); meeting_activity_seed_source( 900 );
	$zero = ( new IARF_Meeting_Activity_Service() )->set_recorded_time( 42, 500, 900, '2026-10-03 12:00:00' );
	meeting_activity_assert( true === $zero && 0 === ( $GLOBALS['wpdb']->updates[0]['result'] ?? -1 ), 'an accurate matching zero-row timestamp write was not accepted after readback' );
	$GLOBALS['wpdb']->activities[901] = meeting_creation_seed_activity( 901, [ 'item_id' => 43, 'secondary_item_id' => 500 ] );
	$foreignBefore = clone $GLOBALS['wpdb']->activities[901];
	$wrong = ( new IARF_Meeting_Activity_Service() )->set_recorded_time( 42, 500, 901, $requested );
	meeting_activity_assert( is_wp_error( $wrong ) && 'meeting_activity_save_failed' === $wrong->get_error_code() && $foreignBefore == $GLOBALS['wpdb']->activities[901], 'timestamp write matched a foreign activity source or changed its row' );
	$observations['matching_zero'] = [ 'ok' => true, 'write_result' => $GLOBALS['wpdb']->updates[0]['result'] ?? null, 'foreign_unchanged' => true, 'measurements' => meeting_activity_counts() ];
	$GLOBALS['meeting_activity_cases']['date_fault'] = $observations;
}

function meeting_activity_run_mention_hook(): void {
	$observations = [];
	meeting_activity_reset();
	$prepared = meeting_activity_prepare_direct( 42, 500, null, static function( array $result ): bool {
		$activity = $GLOBALS['wpdb']->activities[(int) $result['activity_id']];
		iarf_schedule_mention_scan( $activity );
		return true;
	} );
	meeting_activity_assert( is_array( $prepared ) && 1 === count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'actual after-save hook and post-verification mention scan were not coalesced to one queue' );
	meeting_activity_assert( 901 === (int) ( $GLOBALS['meeting_creation_effects']['mention_scans'][0]['args'][0] ?? 0 ) && 901 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'mention scan was not scheduled after the checked meeting pointer' );
	$observations['verified_once'] = [ 'activity_id' => 901, 'mention_queues' => count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset(); $GLOBALS['wpdb']->faults['update:activity_link'][] = 'zero_drop';
	$failed = meeting_activity_prepare_direct();
	meeting_activity_assert( is_wp_error( $failed ) && [] === $GLOBALS['meeting_creation_effects']['mention_scans'], 'failed meeting pointer allowed an after-save mention scan to escape the deferred factory scope' );
	$observations['failed_pointer'] = [ 'error' => $failed->get_error_code(), 'mention_queues' => 0, 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset();
	$unrelatedFactory = static function( object $meeting ): mixed {
		$id = meeting_activity_factory( $meeting );
		$unrelated = (object) [ 'id' => 999, 'component' => 'groups', 'type' => 'new_group_topic', 'item_id' => 42, 'secondary_item_id' => 500 ];
		do_action( 'bp_activity_after_save', $unrelated );
		return $id;
	};
	$unrelatedResult = meeting_activity_prepare_direct( 42, 500, $unrelatedFactory );
	meeting_activity_assert( is_array( $unrelatedResult ) && 1 === count( $GLOBALS['meeting_creation_effects']['mention_scans'] ) && 999 === (int) ( $GLOBALS['meeting_creation_effects']['mention_scans'][0]['args'][0] ?? 0 ), 'meeting deferral suppressed an unrelated BuddyPress activity type' );
	$observations['unrelated'] = [ 'queued_activity_id' => 999, 'measurement' => meeting_activity_counts() ];
	meeting_activity_reset(); $GLOBALS['meeting_creation_bp_activity_add_mode'] = 'retained_throw';
	$throwing = meeting_activity_prepare_direct();
	meeting_activity_assert( is_wp_error( $throwing ) && [] === $GLOBALS['meeting_creation_effects']['mention_scans'], 'throwing matching factory queued a mention while its pointer was unverified' );
	$persisted = $GLOBALS['wpdb']->activities[901] ?? null;
	meeting_activity_assert( is_object( $persisted ) && false === IARF_Meeting_Activity_Service::defer_mention_scan( $persisted ), 'mention deferral scope remained set after a throwing factory' );
	iarf_schedule_mention_scan( $persisted );
	meeting_activity_assert( 1 === count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'finally cleanup did not restore normal mention scheduling after throw' );
	$observations['throw_cleanup'] = [ 'error' => $throwing->get_error_code(), 'post_throw_queue' => count( $GLOBALS['meeting_creation_effects']['mention_scans'] ), 'measurements' => meeting_activity_counts() ];
	$GLOBALS['meeting_activity_cases']['mention_hook'] = $observations;
}

function meeting_activity_run_fallback(): void {
	$observations = [];
	foreach ( [ 'missing_sdk' => false, 'invalid_table' => true ] as $case => $invalid ) {
		meeting_activity_reset();
		if ( ! $invalid ) $GLOBALS['meeting_creation_bp_available'] = false;
		else $GLOBALS['meeting_creation_bp_activity_table'] = 'wp_bp_activity;DROP_TABLE';
		$calls = 0;
		$result = meeting_activity_prepare_direct( 42, 500, static function( object $meeting ) use ( &$calls ): mixed { $calls++; return meeting_activity_factory( $meeting ); } );
		meeting_activity_assert( is_wp_error( $result ) && 'meeting_activity_unavailable' === $result->get_error_code() && 503 === meeting_activity_error_status( $result ) && 0 === $calls && [] === $GLOBALS['wpdb']->activities, "{$case} did not stop safely before factory" );
		$observations[$case] = [ 'error' => $result->get_error_code(), 'status' => meeting_activity_error_status( $result ), 'factory_calls' => $calls ];
	}
	meeting_activity_reset( [ 'publish_activity' => 0, 'activity_id' => 0 ] );
	$suppressed = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'activity', [ 'selected_start_at' => '2099-01-15 10:00:00', 'publish_activity' => false ], static fn(): bool => true );
	meeting_activity_assert( is_array( $suppressed ) && true === ( $suppressed['suppressed'] ?? false ) && [] === $GLOBALS['wpdb']->activities, 'scheduled publish_activity=false did not retain its intentional no-card behavior' );
	$observations['scheduled_suppressed'] = [ 'suppressed' => true, 'measurements' => meeting_activity_counts() ];
	meeting_activity_reset( [ 'activity_id' => 790, 'publish_activity' => 1 ] ); meeting_activity_seed_source( 790 );
	$legacy = ( new IARF_Meetings_Service() )->republish_meeting_activity( 42, 500, [] );
	meeting_activity_assert( is_array( $legacy ), 'republish without email notification failed while preserving its existing source' );
	// The empty occurrence context keeps the legacy event dispatch path.
	$hookNames = array_map( static fn( array $hook ): string => (string) ( $hook['hook'] ?? '' ), $GLOBALS['meeting_creation_effects']['hooks'] );
	meeting_activity_assert( in_array( 'iarf_new_activity', $hookNames, true ) && 0 === count( $GLOBALS['meeting_creation_effects']['notifications'] ) && 790 === (int) $GLOBALS['wpdb']->meetings[500]->activity_id, 'republish lost the legacy activity event path or existing activity pointer' );
	$observations['legacy_event'] = [ 'event_hook' => true, 'activity_id' => 790, 'measurements' => meeting_activity_counts() ];
	$GLOBALS['meeting_activity_cases']['fallback'] = $observations;
}

function meeting_activity_run_case( string $case ): void {
	$allowed = [ 'all', 'healthy', 'pointer_fault', 'creation_fault', 'source_read_fault', 'source_reuse', 'scope_lock', 'delete_fence', 'scheduled', 'manual_update', 'primary_save_projection', 'republish', 'date_fault', 'mention_hook', 'fallback', 'admission' ];
	if ( ! in_array( $case, $allowed, true ) ) throw new RuntimeException( 'Unsupported meeting activity fixture selector: ' . $case );
	$GLOBALS['meeting_activity_assertions'] = 0; $GLOBALS['meeting_activity_cases'] = []; $GLOBALS['meeting_activity_verified'] = [];
	meeting_activity_assert( class_exists( 'IARF_Meeting_Activity_Service', false ), 'the verified meeting activity owner service is required by this fixture' );
	$groups = [ 'healthy' => 'meeting_activity_run_healthy', 'pointer_fault' => 'meeting_activity_run_pointer_fault', 'creation_fault' => 'meeting_activity_run_creation_fault', 'source_read_fault' => 'meeting_activity_run_source_read_fault', 'source_reuse' => 'meeting_activity_run_source_reuse', 'scope_lock' => 'meeting_activity_run_scope_lock', 'delete_fence' => 'meeting_activity_run_delete_fence', 'scheduled' => 'meeting_activity_run_scheduled', 'manual_update' => 'meeting_activity_run_manual_update', 'primary_save_projection' => 'meeting_activity_run_primary_save_projection', 'republish' => 'meeting_activity_run_republish', 'date_fault' => 'meeting_activity_run_date_fault', 'mention_hook' => 'meeting_activity_run_mention_hook', 'fallback' => 'meeting_activity_run_fallback', 'admission' => 'meeting_activity_run_admission' ];
	foreach ( $groups as $name => $function ) if ( 'all' === $case || $name === $case ) $function();
}

try {
	meeting_activity_run_case( $meetingActivityCase );
	echo wp_json_encode( [ 'fixture' => 'meeting_activity_persistence', 'root' => $meetingActivityRoot, 'case' => $meetingActivityCase, 'assertions' => $GLOBALS['meeting_activity_assertions'], 'cases' => $GLOBALS['meeting_activity_cases'] ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
} catch ( Throwable $throwable ) {
	fwrite( STDERR, 'Meeting activity persistence fixture failed: ' . $throwable->getMessage() . PHP_EOL );
	exit( 1 );
}
