<?php
/**
 * Stateful creation/reconciliation fixture for the real Meetings and Polls
 * services. WordPress, BuddyPress, persistence and LMS Zoom edges are local
 * doubles; no provider or live database is contacted.
 *
 * Run with: php tests/meeting_creation_persistence_test.php [--case=healthy]
 */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

$creationRoot = getenv( 'IARF_MEETING_CREATION_TEST_ROOT' );
if ( ! is_string( $creationRoot ) || '' === $creationRoot ) $creationRoot = dirname( __DIR__, 2 );
$creationRoot = realpath( $creationRoot ) ?: $creationRoot;
$creationServiceRoot = getenv( 'IARF_MEETING_CREATION_SERVICE_ROOT' );
if ( ! is_string( $creationServiceRoot ) || '' === $creationServiceRoot ) $creationServiceRoot = $creationRoot;
$creationServiceRoot = realpath( $creationServiceRoot ) ?: $creationServiceRoot;
$creationCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $creationArg ) {
	if ( str_starts_with( $creationArg, '--case=' ) ) $creationCase = substr( $creationArg, 7 );
}
if ( 'all' === $creationCase ) {
	$envCase = getenv( 'IARF_MEETING_CREATION_CASE' );
	if ( is_string( $envCase ) && '' !== $envCase ) $creationCase = $envCase;
}
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', rtrim( $creationRoot, '/\\' ) . DIRECTORY_SEPARATOR );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );
if ( ! function_exists( '__' ) ) { function __( string $text, string $domain = 'default' ): string { unset( $domain ); return $text; } }

class Meeting_Creation_Fixture_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}
if ( ! class_exists( 'WP_Error', false ) ) {
	class WP_Error extends Meeting_Creation_Fixture_Error {}
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function absint( mixed $value ): int { return abs( (int) $value ); }
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); }
function wp_slash( mixed $value ): mixed { if ( is_array( $value ) ) return array_map( 'wp_slash', $value ); return is_string( $value ) ? addslashes( $value ) : $value; }
function wp_unslash( mixed $value ): mixed { if ( is_array( $value ) ) return array_map( 'wp_unslash', $value ); return is_string( $value ) ? stripslashes( $value ) : $value; }
function get_current_user_id(): int { return (int) ( $GLOBALS['meeting_creation_actor'] ?? 77 ); }
function wp_set_current_user( int $userId ): object { $GLOBALS['meeting_creation_actor'] = $userId; return (object) [ 'ID' => $userId ]; }
function user_can( int $userId, string $capability ): bool { return false; }
function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?? ''; }
function sanitize_title( mixed $value ): string { return trim( preg_replace( '/[^a-z0-9]+/i', '-', strtolower( (string) $value ) ) ?? '', '-' ); }
function sanitize_text_field( mixed $value ): string { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ?? '' ); }
function wp_kses_post( mixed $value ): string { return (string) $value; }
function esc_url_raw( mixed $value ): string { return (string) $value; }
function esc_url( mixed $value ): string { return (string) $value; }
function esc_html( mixed $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function wp_strip_all_tags( mixed $value ): string { return strip_tags( (string) $value ); }
function wp_cache_delete( mixed $key, string $group = '' ): bool { $GLOBALS['meeting_creation_effects']['cache_deletes'][] = [ 'key' => $key, 'group' => $group ]; return true; }
function current_time( string $type, bool $gmt = false ): mixed { return 'timestamp' === $type ? 1791032400 : '2026-10-03 12:00:00'; }
function iarf_default_iana_timezone(): string { return 'UTC'; }
function iarf_is_valid_iana_timezone( mixed $timezone ): bool { return is_string( $timezone ) && in_array( $timezone, timezone_identifiers_list(), true ); }
function iarf_meetings_sanitize_audience( mixed $audience ): string { return 'public' === $audience ? 'public' : 'network_members'; }
function iarf_meetings_user_can_manage_group( int $userId, int $groupId ): bool { return 77 === $userId && 42 === $groupId; }
function iarf_meetings_user_can_view_group( int $userId, int $groupId ): bool { return 42 === $groupId; }
function groups_is_user_member( int $userId, int $groupId ): bool { return 77 === $userId && 42 === $groupId; }
function groups_is_user_admin( int $userId, int $groupId ): bool { return 77 === $userId && 42 === $groupId; }
function groups_is_user_mod( int $userId, int $groupId ): bool { return false; }
function groups_get_group( array $args ): object { $id = (int) ( $args['group_id'] ?? 0 ); return (object) [ 'id' => $id, 'name' => 'Fixture group ' . $id, 'status' => 'public' ]; }
function groups_get_groupmeta( int $groupId, string $key, bool $single = true ): mixed { return 'iarf_forum_themes' === $key ? ( $GLOBALS['meeting_creation_group_themes'] ?? [] ) : ''; }
function iarf_default_meeting_timezone(): string { return 'UTC'; }
function bp_core_get_userlink( int $userId ): string { return '<a href="/member/' . $userId . '">Member</a>'; }
function bp_get_group_url( object $group ): string { return '/groups/' . (int) $group->id . '/'; }
function home_url( string $path = '' ): string { return 'https://network.example.test' . $path; }
function rest_url( string $path = '' ): string { return 'https://network.example.test/wp-json/' . $path; }
function wp_create_nonce( string $action ): string { return 'fixture-nonce'; }
function add_query_arg( array|string $key, mixed $value, ?string $url = null ): string {
	$args = is_array( $key ) ? $key : [ $key => $value ];
	$url = is_array( $key ) ? (string) $value : (string) $url;
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
}
function wp_generate_password( int $length = 12, bool $specialChars = true, bool $extraSpecialChars = false ): string { static $next = 0; return str_pad( (string) ++$next, $length, 'x' ); }
function wp_generate_uuid4(): string { static $next = 0; return '00000000-0000-4000-8000-' . str_pad( (string) ++$next, 12, '0', STR_PAD_LEFT ); }
function iarf_activity_notification_occurrence_context_version(): int { return 3; }
function iarf_meeting_schedule_delivery_identity( int $meetingId, string $startAt, string $announcement ): array {
	$meetingId = absint( $meetingId );
	try { $startKey = ( new DateTimeImmutable( $startAt, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\\TH:i:s\\Z' ); }
	catch ( Exception $exception ) { $startKey = sanitize_text_field( $startAt ); }
	$announcementSnapshot = trim( wp_kses_post( $announcement ) );
	$canonical = implode( '|', [ 'meeting_schedule', 'v2', $meetingId, $startKey, hash( 'sha256', $announcementSnapshot ) ] );
	$sourceId = hexdec( substr( hash( 'sha256', $canonical ), 0, 15 ) );
	return [ 'source_type' => 'meeting_schedule', 'source_id' => $sourceId, 'canonical' => $canonical, 'occurrence_kind' => 'meeting_schedule', 'occurrence_version' => 2, 'meeting_id' => $meetingId, 'start_at' => $startKey, 'announcement_sha256' => hash( 'sha256', $announcementSnapshot ), 'announcement_snapshot' => $announcementSnapshot, 'announcement_snapshot_version' => 1 ];
}
function iarf_normalize_meeting_republish_occurrence_key( mixed $key ): string { return is_string( $key ) && preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) ? $key : ''; }
function iarf_meeting_republish_delivery_identity( int $meetingId, string $key, string $announcement ): array { return [ 'meeting_id' => $meetingId, 'occurrence_key_sha256' => hash( 'sha256', $key ), 'announcement_sha256' => hash( 'sha256', $announcement ) ]; }
function iarf_normalize_meeting_notification_subject( mixed $subject ): string|WP_Error { return is_string( $subject ) ? trim( $subject ) : new WP_Error( 'invalid_notification_subject', 'The notification subject is invalid.', [ 'status' => 400 ] ); }
function meeting_creation_activity_queue_observation( int $activityId ): array {
	$activity = $GLOBALS['wpdb']->activities[$activityId] ?? null;
	$meetingId = is_object( $activity ) ? (int) ( $activity->secondary_item_id ?? 0 ) : 0;
	$meeting = $GLOBALS['wpdb']->meetings[$meetingId] ?? null;
	$metadata = [];
	foreach ( $GLOBALS['wpdb']->activity_meta_rows[$activityId] ?? [] as $row ) $metadata[(string) ( $row['meta_key'] ?? '' )][] = (string) ( $row['meta_value'] ?? '' );
	$topicValues = $metadata['iarf_topic_title'] ?? [];
	return [ 'activity_id' => $activityId, 'source_exists' => is_object( $activity ), 'meeting_activity_id' => is_object( $meeting ) ? (int) ( $meeting->activity_id ?? 0 ) : 0, 'metadata_ready' => is_object( $meeting ) && (string) ( $metadata['iarf_meeting_id'][0] ?? '' ) === (string) $meetingId && [] !== $topicValues && count( array_unique( $topicValues ) ) === 1 ];
}
function iarf_schedule_activity_notification_action( string $hook, int $activityId, int $arg2 = 0, int $arg3 = 0, array $context = [] ): bool { $GLOBALS['meeting_creation_effects']['notifications'][] = [ 'hook' => $hook, 'activity_id' => $activityId, 'context' => $context ]; $GLOBALS['meeting_creation_effects']['durable_state_at_queues'][] = meeting_creation_activity_queue_observation( $activityId ); $GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'notification_queue', 'hook' => $hook ]; return (bool) ( $GLOBALS['meeting_creation_notification_queue_success'] ?? true ); }
function iarf_notification_schedule_action( string $hook, array $args, int $priority = 10 ): bool { $GLOBALS['meeting_creation_effects']['mention_scans'][] = [ 'hook' => $hook, 'args' => $args, 'priority' => $priority ]; $activityId = (int) ( $args[0] ?? 0 ); $GLOBALS['meeting_creation_effects']['durable_state_at_queues'][] = meeting_creation_activity_queue_observation( $activityId ); $GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'mention_queue', 'hook' => $hook ]; return (bool) ( $GLOBALS['meeting_creation_mention_queue_success'] ?? true ); }
function iarf_trigger_index_sync_for_activity( int $activityId ): void {
	$GLOBALS['meeting_creation_effects']['index_sync'][] = $activityId;
	$activity = $GLOBALS['wpdb']->activities[$activityId] ?? null;
	$title = '';
	foreach ( $GLOBALS['wpdb']->activity_meta_rows[$activityId] ?? [] as $row ) if ( 'iarf_topic_title' === ( $row['meta_key'] ?? '' ) ) { $title = (string) $row['meta_value']; break; }
	if ( is_object( $activity ) && '' !== $title ) {
		$groupId = 'groups' === ( $activity->component ?? '' ) ? (int) ( $activity->item_id ?? 0 ) : 0;
		$GLOBALS['wpdb']->topics_index = array_values( array_filter( $GLOBALS['wpdb']->topics_index, static fn( object $row ): bool => (string) ( $row->title ?? '' ) !== $title || (int) ( $row->group_id ?? 0 ) !== $groupId ) );
		$GLOBALS['wpdb']->topics_index[] = (object) [ 'id' => $activityId, 'title' => $title, 'group_id' => $groupId ];
	}
	$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'activity_index', 'id' => $activityId, 'topic_title' => $title ];
}
function iarf_recalculate_topic_index( string $title, int $groupId = 0 ): true|WP_Error {
	$GLOBALS['meeting_creation_effects']['topic_recalculations'][] = [ 'title' => $title, 'group_id' => $groupId ];
	$stillPresent = false;
	foreach ( $GLOBALS['wpdb']->activities as $activityId => $activity ) {
		if ( ! is_object( $activity ) || 'activity_comment' === ( $activity->type ?? '' ) || (int) ( $activity->item_id ?? 0 ) !== $groupId ) continue;
		foreach ( $GLOBALS['wpdb']->activity_meta_rows[(int) $activityId] ?? [] as $row ) if ( 'iarf_topic_title' === ( $row['meta_key'] ?? '' ) && $title === (string) $row['meta_value'] ) { $stillPresent = true; break 2; }
	}
	if ( ! $stillPresent ) $GLOBALS['wpdb']->topics_index = array_values( array_filter( $GLOBALS['wpdb']->topics_index, static fn( object $row ): bool => (string) ( $row->title ?? '' ) !== $title || (int) ( $row->group_id ?? 0 ) !== $groupId ) );
	$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'topic_recalculation', 'title' => $title, 'group_id' => $groupId ];
	return true;
}
function iarf_topic_access_rename_topic( int $groupId, string $oldTopicTitle, string $newTopicTitle ): bool { if ( ! empty( $GLOBALS['meeting_creation_topic_access_seam_enabled'] ) ) $GLOBALS['meeting_creation_effects']['topic_access_renames'][] = [ 'group_id' => $groupId, 'old_title' => $oldTopicTitle, 'new_title' => $newTopicTitle ]; return true; }
function iarf_find_resource_activity_id( string $type, int $id ): int { return 0; }
function iarf_meetings_user_is_participant( int $userId, int $meetingId, int $groupId ): bool { return false; }
function add_action( string $hook, callable|string $callback, int $priority = 10, int $acceptedArgs = 1 ): bool { $GLOBALS['meeting_creation_action_callbacks'][$hook][$priority][] = [ $callback, $acceptedArgs ]; return true; }
function do_action( string $hook, mixed ...$args ): void {
	$GLOBALS['meeting_creation_effects']['hooks'][] = [ 'hook' => $hook, 'args' => $args ];
	$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'action', 'hook' => $hook ];
	if ( empty( $GLOBALS['meeting_creation_action_callbacks'][$hook] ) ) return;
	$callbacks = $GLOBALS['meeting_creation_action_callbacks'][$hook]; ksort( $callbacks );
	foreach ( $callbacks as $registered ) foreach ( $registered as [ $callback, $acceptedArgs ] ) call_user_func_array( $callback, array_slice( $args, 0, $acceptedArgs ) );
}
function bp_activity_get( array $args = [] ): array {
	$GLOBALS['meeting_creation_effects']['activity_child_reads'][] = $args;
	$activities = $GLOBALS['meeting_creation_child_activities'] ?? [];
	$filter = is_array( $args['filter'] ?? null ) ? $args['filter'] : [];
	$primaryId = (int) ( $filter['primary_id'] ?? 0 );
	$object = (string) ( $filter['object'] ?? '' );
	$action = (string) ( $filter['action'] ?? '' );
	if ( $primaryId > 0 || '' !== $object || '' !== $action ) {
		$activities = array_values( array_filter( $activities, static fn( mixed $activity ): bool => is_object( $activity )
			&& ( 0 === $primaryId || (int) ( $activity->item_id ?? 0 ) === $primaryId )
			&& ( '' === $object || (string) ( $activity->component ?? '' ) === $object )
			&& ( '' === $action || (string) ( $activity->type ?? '' ) === $action ) ) );
	}
	return [ 'activities' => $activities ];
}
function bp_activity_get_meta( int $activityId, string $key, bool $single = true ): mixed { return $GLOBALS['meeting_creation_effects']['activity_meta'][$activityId][$key] ?? ''; }
function bp_activity_add( array $args ): mixed {
	$GLOBALS['meeting_creation_effects']['activity_attempts'][] = $args;
	$mode = (string) ( $GLOBALS['meeting_creation_bp_activity_add_mode'] ?? 'normal' );
	if ( 'false' === $mode ) return false;
	if ( 'error' === $mode ) return new WP_Error( 'private_activity_fixture_error', 'Private activity fixture error.', [ 'status' => 503 ] );
	if ( 'throw' === $mode ) throw new RuntimeException( 'private activity fixture exception' );
	$id = ++$GLOBALS['meeting_creation_effects']['next_activity_id'];
	$row = (object) array_merge( [ 'id' => $id, 'date_recorded' => current_time( 'mysql' ) ], $args );
	$GLOBALS['wpdb']->activities[$id] = clone $row;
	$GLOBALS['meeting_creation_effects']['activity_adds'][] = $id;
	$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'activity_add', 'id' => $id ];
	do_action( 'bp_activity_after_save', $row );
	if ( 'retained_throw' === $mode ) throw new RuntimeException( 'private activity fixture exception after persistence' );
	if ( 'malformed' === $mode ) return [ 'activity_id' => $id ];
	return $id;
}
function meeting_creation_seed_activity_meta( int $activityId, string $key, mixed $value ): void {
	$value = wp_unslash( $value );
	$GLOBALS['meeting_creation_effects']['activity_meta'][$activityId][$key] = $value;
	$database = $GLOBALS['wpdb'] ?? null;
	if ( ! is_object( $database ) || ! isset( $database->activity_meta_rows ) ) return;
	$database->activity_meta_rows[$activityId] ??= [];
	$database->activity_meta_rows[$activityId] = array_values( array_filter( $database->activity_meta_rows[$activityId], static fn( array $row ): bool => $key !== ( $row['meta_key'] ?? '' ) ) );
	$database->activity_meta_rows[$activityId][] = [ 'id' => $database->next_activity_meta_id++, 'meta_key' => $key, 'meta_value' => (string) $value ];
}
function bp_activity_update_meta( int $activityId, string $key, mixed $value ): bool {
	$database = $GLOBALS['wpdb'] ?? null;
	$mode = 'normal';
	if ( is_object( $database ) && isset( $database->activity_meta_modes ) && ! empty( $database->activity_meta_modes[$key] ) ) $mode = (string) array_shift( $database->activity_meta_modes[$key] );
	$value = wp_unslash( $value );
	$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'activity_meta_attempt', 'id' => $activityId, 'key' => $key, 'mode' => $mode ];
	if ( 'false_no_write' === $mode || 'false_unchanged' === $mode ) {
		$rows = is_object( $database ) ? array_values( array_filter( $database->activity_meta_rows[$activityId] ?? [], static fn( array $row ): bool => $key === ( $row['meta_key'] ?? '' ) ) ) : [];
		if ( 'false_unchanged' !== $mode || [] === $rows || [] !== array_filter( $rows, static fn( array $row ): bool => (string) ( $row['meta_value'] ?? '' ) !== (string) $value ) ) return false;
		return false;
	}
	if ( 'throw_before_apply' === $mode ) throw new RuntimeException( 'private fixture metadata failure before apply' );
	if ( is_object( $database ) && isset( $database->activity_meta_rows ) ) {
		$database->activity_meta_rows[$activityId] ??= [];
		$found = false;
		foreach ( $database->activity_meta_rows[$activityId] as &$row ) if ( $key === ( $row['meta_key'] ?? '' ) ) { $row['meta_value'] = (string) $value; $found = true; }
		unset( $row );
		if ( ! $found ) $database->activity_meta_rows[$activityId][] = [ 'id' => $database->next_activity_meta_id++, 'meta_key' => $key, 'meta_value' => (string) $value ];
		if ( 'conflicting_duplicates' === $mode ) $database->activity_meta_rows[$activityId][] = [ 'id' => $database->next_activity_meta_id++, 'meta_key' => $key, 'meta_value' => 'fixture-conflicting-duplicate' ];
		if ( 'diagnostic' === $mode ) $database->last_error = 'private fixture metadata diagnostic';
	}
	$GLOBALS['meeting_creation_effects']['activity_meta'][$activityId][$key] = $value;
	$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'activity_meta', 'id' => $activityId, 'key' => $key, 'mode' => $mode ];
	if ( 'throw_after_apply' === $mode ) throw new RuntimeException( 'private fixture metadata failure after apply' );
	return true;
}
function bp_activity_delete_meta( int $activityId, string $key ): bool {
	unset( $GLOBALS['meeting_creation_effects']['activity_meta'][$activityId][$key] );
	$database = $GLOBALS['wpdb'] ?? null;
	if ( is_object( $database ) && isset( $database->activity_meta_rows ) ) {
		$database->activity_meta_rows[$activityId] = array_values( array_filter( $database->activity_meta_rows[$activityId] ?? [], static fn( array $row ): bool => $key !== ( $row['meta_key'] ?? '' ) ) );
	}
	$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'activity_meta_delete', 'id' => $activityId ];
	return true;
}
function bp_activity_delete( array $args ): bool {
	$id = (int) ( $args['id'] ?? 0 );
	$meetingId = (int) ( $GLOBALS['meeting_deletion_target_id'] ?? 0 );
	$database = $GLOBALS['wpdb'] ?? null;
	$meetingAbsent = $meetingId > 0 && ( ! is_object( $database ) || ! isset( $database->meetings[$meetingId] ) );
	$artifactRows = is_object( $database ) && isset( $database->artifacts ) && is_array( $database->artifacts ) ? $database->artifacts : [];
	$artifactAbsent = $meetingId > 0 && [] === array_filter( $artifactRows, static fn( object $row ): bool => (int) ( $row->meeting_id ?? 0 ) === $meetingId );
	$participantRows = is_object( $database ) && property_exists( $database, 'participants' ) && is_array( $database->participants ) ? $database->participants : [];
	$participantsAbsent = $meetingId > 0 && [] === array_filter( $participantRows, static fn( object $row ): bool => (int) ( $row->meeting_id ?? 0 ) === $meetingId );
	$GLOBALS['meeting_creation_activity_deletes'][] = [ 'id' => $id, 'meeting_absent' => $meetingAbsent, 'artifacts_absent' => $artifactAbsent, 'participants_absent' => $participantsAbsent ];
	$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'activity_delete', 'id' => $id, 'meeting_absent' => $meetingAbsent, 'artifacts_absent' => $artifactAbsent, 'participants_absent' => $participantsAbsent ];
	$mode = (string) ( $GLOBALS['meeting_creation_bp_activity_delete_mode'] ?? 'normal' );
	if ( ! isset( $GLOBALS['meeting_creation_activity_delete_state'] ) || ! is_array( $GLOBALS['meeting_creation_activity_delete_state'] ) ) $GLOBALS['meeting_creation_activity_delete_state'] = [];
	$GLOBALS['meeting_creation_activity_delete_state'][$id] = 'normal' === $mode ? 'deleted' : 'retained';
	$GLOBALS['meeting_creation_activity_deletes'][array_key_last( $GLOBALS['meeting_creation_activity_deletes'] )]['mode'] = $mode;
	$GLOBALS['meeting_creation_activity_deletes'][array_key_last( $GLOBALS['meeting_creation_activity_deletes'] )]['result'] = 'normal' === $mode || 'retain' === $mode;
	$GLOBALS['meeting_creation_trace'][array_key_last( $GLOBALS['meeting_creation_trace'] )]['mode'] = $mode;
	if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture activity deletion fault' );
	if ( 'false' === $mode ) return false;
	return true;
}
function buddypress(): ?object {
	if ( false === ( $GLOBALS['meeting_creation_bp_available'] ?? true ) ) return null;
	$table = $GLOBALS['meeting_creation_bp_activity_table'] ?? 'wp_bp_activity';
	return (object) [ 'activity' => (object) [ 'table_name' => $table, 'table_name_meta' => preg_replace( '/_activity$/', '_activity_meta', $table ) ] ];
}

class Meeting_Creation_Fixture_Activity_Object {
	public int $id = 0;
	public int $user_id = 0;
	public int $item_id = 0;
	public int $secondary_item_id = 0;
	public string $component = '';
	public string $type = '';
	public string $content = '';
	public string $action = '';
	public string $date_recorded = '';

	public function __construct( int $activityId ) {
		$row = $GLOBALS['wpdb']->activities[$activityId] ?? null;
		if ( ! is_object( $row ) ) return;
		foreach ( [ 'id', 'user_id', 'item_id', 'secondary_item_id', 'component', 'type', 'content', 'action', 'date_recorded' ] as $field ) {
			if ( property_exists( $row, $field ) ) $this->{$field} = $row->{$field};
		}
	}

	public function save(): bool {
		if ( $this->id < 1 ) return false;
		$mode = (string) ( $GLOBALS['meeting_creation_activity_save_mode'] ?? 'success' );
		if ( false === ( $GLOBALS['meeting_creation_activity_save_success'] ?? true ) || 'false' === $mode ) return false;
		if ( 'throw_before_apply' === $mode ) throw new RuntimeException( 'private fixture activity save failure before apply' );
		$GLOBALS['meeting_creation_effects']['activity_saves'][] = $this->id;
		$row = (object) get_object_vars( $this );
		$GLOBALS['wpdb']->activities[$this->id] = clone $row;
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'activity_save', 'id' => $this->id ];
		do_action( 'bp_activity_after_save', $row );
		if ( 'throw_after_apply' === $mode ) throw new RuntimeException( 'private fixture activity save failure after apply' );
		return true;
	}
}
if ( ! class_exists( 'BP_Activity_Activity', false ) ) { class BP_Activity_Activity extends Meeting_Creation_Fixture_Activity_Object {} }

/** Schema-shaped, predicate-aware in-memory wpdb double. */
final class Meeting_Creation_Fixture_DB {
	private static int $next_connection_id = 1000;
	public string $prefix = 'wp_';
	public string $dbname = 'meeting_creation_fixture';
	public string $last_error = '';
	public int $connection_id;
	public int $insert_id = 0;
	public array $meetings = [];
	public array $polls = [];
	public array $claims = [];
	public array $artifacts = [];
	public array $activities = [];
	public array $topics_index = [];
	public array $activity_meta_rows = [];
	public array $activity_meta_read_modes = [];
	public array $activity_meta_modes = [];
	public array $queries = [];
	public array $inserts = [];
	public array $updates = [];
	public array $deletes = [];
	public array $prepared = [];
	public array $faults = [];
	public array $read_modes = [];
	public array $lock_modes = [];
	public array $release_modes = [];
	public array $locks = [];
	public array $named_lock_owners = [];
	public array $lock_calls = [];
	public $after_insert = null;
	public $after_poll_read = null;
	public $after_meeting_read = null;
	public $before_update = null;
	public $after_lock = null;
	public $after_activity_read = null;
	public $before_delete = null;
	public int $next_meeting_id = 500;
	public int $next_poll_id = 700;
	public int $next_artifact_id = 600;
	public int $read_count = 0;
	public int $write_count = 0;
	public int $next_activity_meta_id = 1;

	public function __construct() {
		$this->connection_id = self::$next_connection_id++;
	}

	public function prepare( string $query, mixed ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$this->prepared[] = [ 'query' => $query, 'args' => $args ];
		$position = 0;
		return preg_replace_callback( '/(?<!%)%([dfsi])/', static function( array $match ) use ( $args, &$position ): string {
			$value = $args[$position] ?? null; $position++;
			if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
			if ( 'd' === $match[1] ) return (string) (int) $value;
			if ( 'f' === $match[1] ) return (string) (float) $value;
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $query ) ?? $query;
	}

	public function esc_like( string $value ): string { return addcslashes( $value, '_%\\' ); }

	public function insert( string $table, array $data, array $formats = [] ): mixed {
		unset( $formats );
		$this->write_count++;
		$this->last_error = '';
		$mode = $this->take_fault( 'insert:' . $table );
		$this->inserts[] = [ 'table' => $table, 'data' => $data, 'mode' => $mode ];
		if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture insert fault' );
		if ( in_array( $mode, [ 'false', 'zero', 'two', 'string_one' ], true ) ) return match ( $mode ) { 'false' => false, 'zero' => 0, 'two' => 2, default => '1' };
		if ( 'diagnostic_no_write' === $mode ) { $this->last_error = 'private fixture SQL diagnostic'; return 1; }

		if ( 'wp_iarf_request_idempotency' === $table ) {
			foreach ( $this->claims as $row ) {
				if ( $row->actor_id === $data['actor_id'] && $row->operation === $data['operation'] && $row->key_hash === $data['key_hash'] ) return false;
			}
			$id = count( $this->claims ) + 1;
			$this->claims[$id] = (object) array_merge( [ 'id' => $id ], $data );
			$this->insert_id = 'invalid_id' === $mode ? 0 : $id;
		} elseif ( 'wp_iarf_group_meetings' === $table ) {
			$id = $this->next_meeting_id++;
			$row = array_merge( self::meeting_defaults( $id ), $data );
			$this->meetings[$id] = (object) $row;
			$this->insert_id = 'invalid_id' === $mode ? 0 : $id;
		} elseif ( 'wp_iarf_polls' === $table ) {
			$id = $this->next_poll_id++;
			$row = array_merge( [ 'poll_id' => $id, 'activity_id' => 0, 'response_count' => 0 ], $data );
			$this->polls[$id] = (object) $row;
			$this->insert_id = 'invalid_id' === $mode ? 0 : $id;
		} elseif ( 'wp_iarf_group_meeting_artifacts' === $table ) {
			$id = $this->next_artifact_id++;
			$row = array_merge( self::artifact_defaults( $id ), $data );
			$this->artifacts[$id] = (object) $row;
			$this->insert_id = match ( $mode ) { 'invalid_id' => 0, 'stale_id' => max( 1, $id - 1 ), default => $id };
		} else {
			throw new RuntimeException( 'Unexpected insert table ' . $table );
		}
		if ( is_callable( $this->after_insert ) ) {
			$callback = $this->after_insert;
			if ( true === $callback( $this, $table, $data ) ) $this->after_insert = null;
		}
		if ( 'diagnostic' === $mode ) $this->last_error = 'private fixture SQL diagnostic';
		return 1;
	}

	public function update( string $table, array $data, array $where, array $formats = [], array $whereFormats = [] ): mixed {
		unset( $formats, $whereFormats );
		$this->write_count++;
		$this->last_error = '';
		$purpose = $this->update_purpose( $table, $data );
		$mode = $this->take_fault( 'update:' . $purpose );
		$record = [ 'table' => $table, 'data' => $data, 'where' => $where, 'purpose' => $purpose, 'mode' => $mode ];
		$this->updates[] = $record;
		if ( is_callable( $this->before_update ) ) { $callback = $this->before_update; if ( true === $callback( $this, $table, $data, $where ) ) $this->before_update = null; }
		$result = $this->apply_update( $table, $data, $where, $mode );
		$this->updates[array_key_last( $this->updates )]['result'] = $result;
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'write', 'purpose' => $purpose, 'result' => $result ];
		return $result;
	}

	public function delete( string $table, array $where, array $whereFormats = [] ): mixed {
		unset( $whereFormats ); $this->write_count++; $this->last_error = '';
		$purpose = str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ? 'artifact' : $table;
		$mode = $this->take_fault( 'delete:' . $purpose );
		$this->deletes[] = [ 'table' => $table, 'where' => $where, 'mode' => $mode ];
		if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture delete fault' );
		if ( 'false' === $mode ) return false;
		if ( 'null' === $mode ) return null;
		if ( 'two' === $mode ) return 2;
		if ( 'string_one' === $mode ) return '1';
		if ( 'zero_drop' === $mode || 'diagnostic_no_write' === $mode ) { if ( 'diagnostic_no_write' === $mode ) $this->last_error = 'private fixture SQL diagnostic'; return 0; }
		if ( is_callable( $this->before_delete ) ) { $callback = $this->before_delete; if ( true === $callback( $this, $table, $where ) ) $this->before_delete = null; }
		$rows = $this->table_rows( $table );
		$deleted = 0;
		foreach ( $rows as $id => $row ) if ( $this->matches_where( $row, $where ) ) { unset( $rows[$id] ); $deleted++; }
		$this->put_table_rows( $table, $rows );
		if ( 'diagnostic' === $mode ) $this->last_error = 'private fixture SQL diagnostic';
		return $deleted;
	}

	public function get_row( string $sql, mixed $output = null ): mixed {
		unset( $output );
		$this->read_count++; $this->queries[] = [ 'method' => 'get_row', 'sql' => $sql ]; $this->last_error = '';
		if ( preg_match( "/^SELECT IS_USED_LOCK\\('((?:''|[^'])*)'\\) AS owner,CONNECTION_ID\\(\\) AS connection$/", $sql, $lockMatch ) ) {
			$name = str_replace( "''", "'", $lockMatch[1] );
			$owner = $this->named_lock_owners[$name] ?? null;
			$this->lock_calls[] = [ 'method' => 'owner', 'name' => $name, 'owner' => $owner, 'connection' => $this->connection_id ];
			return [ 'owner' => $owner, 'connection' => $this->connection_id ];
		}
		$table = $this->table_from_sql( $sql );
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'read', 'table' => $table ];
		$mode = $this->take_read_mode( $table );
		if ( is_array( $mode ) ) {
			$this->last_error = (string) ( $mode['error'] ?? '' );
			if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture read fault' );
			if ( array_key_exists( 'result', $mode ) ) return $mode['result'];
		}
		$rows = $this->table_rows( $table );
		foreach ( $rows as $row ) {
			if ( ! $this->matches_sql( $row, $sql ) ) continue;
			$result = clone $row;
			if ( str_ends_with( $table, 'bp_activity' ) && is_callable( $this->after_activity_read ) ) { $callback = $this->after_activity_read; if ( true === $callback( $this, $row, $sql ) ) $this->after_activity_read = null; }
			if ( str_ends_with( $table, 'iarf_polls' ) && is_callable( $this->after_poll_read ) ) { $callback = $this->after_poll_read; $this->after_poll_read = null; $callback( $this, $row ); }
			if ( str_ends_with( $table, 'iarf_group_meetings' ) && is_callable( $this->after_meeting_read ) ) { $callback = $this->after_meeting_read; if ( true === $callback( $this, $row, $sql ) ) $this->after_meeting_read = null; }
			return $result;
		}
		return null;
	}

	public function get_results( string $sql, mixed $output = null ): mixed {
		unset( $output );
		$this->read_count++; $this->queries[] = [ 'method' => 'get_results', 'sql' => $sql ]; $this->last_error = '';
		$table = $this->table_from_sql( $sql );
		$mode = $this->take_read_mode( $table );
		if ( is_array( $mode ) ) {
			$this->last_error = (string) ( $mode['error'] ?? '' );
			if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture read fault' );
			if ( array_key_exists( 'result', $mode ) ) return $mode['result'];
		}
		if ( preg_match( '/^SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM `([A-Za-z0-9_]+)` WHERE id=(\\d+)( FOR UPDATE)?$/', $sql, $activityMatch ) && str_ends_with( $activityMatch[1], 'bp_activity' ) ) {
			$activity = $this->activities[(int) $activityMatch[2]] ?? null;
			if ( ! is_object( $activity ) ) return [];
			$projected = $this->project_activity_row( $activity );
			if ( is_callable( $this->after_activity_read ) ) { $callback = $this->after_activity_read; if ( true === $callback( $this, $activity, $sql ) ) $this->after_activity_read = null; }
			return [ $projected ];
		}
		if ( preg_match( "/^SELECT meta_value FROM `([A-Za-z0-9_]+)` WHERE activity_id=(\\d+) AND meta_key='((?:''|[^'])*)' ORDER BY id( FOR UPDATE)?$/", $sql, $metaMatch ) && str_ends_with( $metaMatch[1], 'bp_activity_meta' ) ) {
			$activityId = (int) $metaMatch[2];
			$metaKey = str_replace( "''", "'", $metaMatch[3] );
			if ( ! empty( $this->activity_meta_read_modes[$metaKey] ) ) {
				$metaMode = array_shift( $this->activity_meta_read_modes[$metaKey] );
				if ( is_array( $metaMode ) ) {
					$this->last_error = (string) ( $metaMode['error'] ?? '' );
					if ( ! empty( $metaMode['throw'] ) ) throw new RuntimeException( 'private fixture raw metadata read fault' );
					if ( array_key_exists( 'result', $metaMode ) ) return $metaMode['result'];
				}
			}
			$rows = array_values( array_filter( $this->activity_meta_rows[$activityId] ?? [], static fn( array $row ): bool => $metaKey === ( $row['meta_key'] ?? '' ) ) );
			usort( $rows, static fn( array $left, array $right ): int => (int) $left['id'] <=> (int) $right['id'] );
			return array_map( static fn( array $row ): array => [ 'meta_value' => (string) $row['meta_value'] ], $rows );
		}
		$rootsPattern = "/^SELECT DISTINCT a\\.id FROM `([A-Za-z0-9_]+)` a JOIN `([A-Za-z0-9_]+)` m ON m\\.activity_id=a\\.id WHERE a\\.component='((?:''|[^'])*)'(?: AND a\\.item_id=(\\d+))? AND a\\.type!='activity_comment' AND m\\.meta_key='iarf_topic_title' AND m\\.meta_value IN \\(((?:'(?:''|[^'])*'(?:,)?)+)\\) ORDER BY a\\.id( FOR UPDATE)?$/";
		if ( preg_match( $rootsPattern, $sql, $rootsMatch ) && str_ends_with( $rootsMatch[1], 'bp_activity' ) && str_ends_with( $rootsMatch[2], 'bp_activity_meta' ) ) {
			$component = str_replace( "''", "'", $rootsMatch[3] );
			$groupId = isset( $rootsMatch[4] ) && '' !== $rootsMatch[4] ? (int) $rootsMatch[4] : null;
			$titleSlots = preg_split( "/,(?=(?:[^']*'[^']*')*[^']*$)/", $rootsMatch[5] ) ?: [];
			$titles = array_map( static fn( string $value ): string => str_replace( "''", "'", substr( $value, 1, -1 ) ), $titleSlots );
			$ids = [];
			foreach ( $this->activities as $id => $activity ) {
				if ( (string) ( $activity->component ?? '' ) !== $component || 'activity_comment' === (string) ( $activity->type ?? '' ) ) continue;
				if ( null !== $groupId && (int) ( $activity->item_id ?? 0 ) !== $groupId ) continue;
				foreach ( $this->activity_meta_rows[(int) $id] ?? [] as $metaRow ) {
					if ( 'iarf_topic_title' === ( $metaRow['meta_key'] ?? '' ) && in_array( (string) ( $metaRow['meta_value'] ?? '' ), $titles, true ) ) {
						$ids[] = (int) $activity->id;
						break;
					}
				}
			}
			sort( $ids, SORT_NUMERIC );
			$ids = array_values( array_unique( $ids, SORT_NUMERIC ) );
			return array_map( static fn( int $id ): array => [ 'id' => $id ], $ids );
		}
		$rows = [];
		foreach ( $this->table_rows( $table ) as $row ) if ( $this->matches_sql( $row, $sql ) ) $rows[] = clone $row;
		return $rows;
	}

	private function project_activity_row( object $activity ): array {
		$projection = [];
		foreach ( [ 'id', 'type', 'component', 'item_id', 'secondary_item_id', 'hide_sitewide' ] as $field ) {
			if ( 'hide_sitewide' === $field && ! property_exists( $activity, $field ) ) $projection[$field] = 0;
			elseif ( ! property_exists( $activity, $field ) ) throw new RuntimeException( 'Fixture activity row missing ' . $field );
			else $projection[$field] = $activity->{$field};
		}
		return $projection;
	}

	public function get_var( string $sql ): mixed {
		$this->read_count++; $this->queries[] = [ 'method' => 'get_var', 'sql' => $sql ]; $this->last_error = '';
		if ( preg_match( "/GET_LOCK\\(\\s*'((?:''|[^'])*)'\\s*,\\s*\\d+\\s*\\)/i", $sql, $match ) ) {
			$name = str_replace( "''", "'", $match[1] );
			$mode = empty( $this->lock_modes ) ? 'success' : (string) array_shift( $this->lock_modes );
			$owner = $this->named_lock_owners[$name] ?? null;
			if ( 'success' === $mode && null !== $owner && $owner !== $this->connection_id ) $mode = 'busy';
			$this->lock_calls[] = [ 'method' => 'get', 'name' => $name, 'mode' => $mode ];
			$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'lock_get', 'mode' => $mode ];
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture lock fault' );
			if ( 'busy' === $mode ) return 0;
			$this->named_lock_owners[$name] = $this->connection_id;
			$this->locks[$name] = ( $this->locks[$name] ?? 0 ) + 1;
			if ( is_callable( $this->after_lock ) ) { $callback = $this->after_lock; if ( true === $callback( $this, $name ) ) $this->after_lock = null; }
			return 1;
		}
		if ( preg_match( "/RELEASE_LOCK\\(\\s*'((?:''|[^'])*)'\\s*\\)/i", $sql, $match ) ) {
			$name = str_replace( "''", "'", $match[1] );
			$mode = empty( $this->release_modes ) ? 'success' : (string) array_shift( $this->release_modes );
			$this->lock_calls[] = [ 'method' => 'release', 'name' => $name, 'mode' => $mode ];
			$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'lock_release', 'mode' => $mode ];
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture release fault' );
			if ( empty( $this->locks[$name] ) || ( $this->named_lock_owners[$name] ?? null ) !== $this->connection_id ) return 0;
			$this->locks[$name]--;
			if ( 0 === $this->locks[$name] ) { unset( $this->locks[$name], $this->named_lock_owners[$name] ); }
			return 1;
		}
		if ( preg_match( '/SHOW TABLES LIKE \'([^\']+)\'/i', $sql, $m ) ) return $m[1];
		if ( str_contains( $sql, 'COUNT(*)' ) && str_contains( $sql, 'iarf_poll_responses' ) ) return 0;
		if ( str_contains( $sql, 'iarf_group_meeting_artifacts' ) ) {
			$table = $this->table_from_sql( $sql );
			$mode = $this->take_read_mode( $table );
			if ( is_array( $mode ) ) {
				$this->last_error = (string) ( $mode['error'] ?? '' );
				if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture artifact read fault' );
				if ( array_key_exists( 'result', $mode ) ) return $mode['result'];
			}
			$rows = array_values( array_filter( $this->table_rows( $table ), fn( object $row ): bool => $this->matches_sql( $row, $sql ) ) );
			if ( preg_match( '/SELECT\s+COUNT\(\*\)/i', $sql ) ) return count( $rows );
			if ( ! preg_match( '/SELECT\s+`?([a-z_][a-z0-9_]*)`?/i', $sql, $selected ) ) return null;
			$field = $selected[1] ?? 'id';
			return isset( $rows[0] ) && property_exists( $rows[0], $field ) ? $rows[0]->{$field} : null;
		}
		if ( str_contains( $sql, 'FROM wp_iarf_group_meetings' ) && str_contains( $sql, 'SELECT group_id' ) ) {
			$id = $this->sql_integer( $sql, 'id' ); return (int) ( $this->meetings[$id]->group_id ?? 0 ) ?: null;
		}
		$table = $this->table_from_sql( $sql );
		if ( str_ends_with( $table, 'bp_activity' ) ) {
			$mode = $this->take_read_mode( $table );
			if ( is_array( $mode ) ) {
				$this->last_error = (string) ( $mode['error'] ?? '' );
				if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture activity read fault' );
				if ( array_key_exists( 'result', $mode ) ) return $mode['result'];
			}
			$rows = array_values( array_filter( $this->activities, fn( object $row ): bool => $this->matches_sql( $row, $sql ) ) );
			usort( $rows, static fn( object $left, object $right ): int => (int) $left->id <=> (int) $right->id );
			$field = preg_match( '/SELECT\s+`?([a-z_][a-z0-9_]*)`?/i', $sql, $selected ) ? $selected[1] : 'id';
			$result = isset( $rows[0] ) && property_exists( $rows[0], $field ) ? ( 'id' === $field ? (int) $rows[0]->id : $rows[0]->{$field} ) : null;
			if ( is_callable( $this->after_activity_read ) ) { $callback = $this->after_activity_read; if ( true === $callback( $this, $rows[0] ?? null, $sql ) ) $this->after_activity_read = null; }
			return $result;
		}
		return null;
	}

	public function get_col( string $sql ): array {
		$this->read_count++; $this->queries[] = [ 'method' => 'get_col', 'sql' => $sql ]; $this->last_error = '';
		if ( str_contains( $sql, 'FROM wp_iarf_polls' ) && str_contains( $sql, 'poll_id' ) ) {
			$meetingId = $this->sql_integer( $sql, 'meeting_id' );
			return array_values( array_map( static fn( object $row ): int => (int) $row->poll_id, array_filter( $this->polls, static fn( object $row ): bool => (int) $row->meeting_id === $meetingId ) ) );
		}
		return [];
	}

	public function query( string $sql ): mixed {
		$this->write_count++; $this->queries[] = [ 'method' => 'query', 'sql' => $sql ]; $this->last_error = '';
		if ( preg_match( '/^\s*UPDATE\s+`?([\w]+)`?\s+SET\s+(.+?)\s+WHERE\s+(.+)$/is', $sql, $m ) ) {
			$table = $m[1]; $data = $this->parse_assignments( $m[2] ); $where = $this->parse_predicates( $m[3] );
			$purpose = $this->update_purpose( $table, $data ); $mode = $this->take_fault( 'update:' . $purpose );
			$this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where, 'purpose' => $purpose, 'mode' => $mode, 'sql' => $sql ];
			if ( is_callable( $this->before_update ) ) { $callback = $this->before_update; if ( true === $callback( $this, $table, $data, $where ) ) $this->before_update = null; }
			$result = $this->apply_update( $table, $data, $where, $mode ); $this->updates[array_key_last( $this->updates )]['result'] = $result;
			$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'write', 'purpose' => $purpose, 'result' => $result ];
			return $result;
		}
		if ( preg_match( '/^\s*DELETE FROM\s+`?([\w]+)`?\s+WHERE\s+(.+)$/is', $sql, $m ) ) {
			$table = $m[1]; $where = $this->parse_predicates( $m[2] ); $purpose = str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ? 'artifact' : $table;
			$mode = $this->take_fault( 'delete:' . $purpose ); $this->deletes[] = [ 'table' => $table, 'where' => $where, 'mode' => $mode, 'sql' => $sql ];
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture delete fault' );
			if ( 'false' === $mode ) return false;
			if ( 'null' === $mode ) return null;
			if ( 'two' === $mode ) return 2;
			if ( 'string_one' === $mode ) return '1';
			if ( 'zero_drop' === $mode || 'diagnostic_no_write' === $mode ) { if ( 'diagnostic_no_write' === $mode ) $this->last_error = 'private fixture SQL diagnostic'; return 0; }
			if ( is_callable( $this->before_delete ) ) { $callback = $this->before_delete; if ( true === $callback( $this, $table, $where ) ) $this->before_delete = null; }
			$rows = $this->table_rows( $table ); $n = 0;
			foreach ( $rows as $id => $row ) if ( $this->matches_where( $row, $where ) ) { unset( $rows[$id] ); $n++; }
			$this->put_table_rows( $table, $rows );
			if ( 'diagnostic' === $mode ) $this->last_error = 'private fixture SQL diagnostic';
			return $n;
		}
		return 1;
	}

	private static function meeting_defaults( int $id ): array {
		return [
			'id' => $id, 'group_id' => 42, 'type_id' => 0, 'type_name' => '', 'type_slug' => '', 'type_color' => '',
			'title' => '', 'description' => '', 'announcement' => '', 'status' => 'scheduled', 'start_at' => null,
			'timezone' => 'UTC', 'duration_minutes' => 60, 'scheduling_poll_id' => 0, 'scheduled_poll_option' => '',
			'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_start_url' => '', 'zoom_passcode' => '', 'zoom_created' => 0,
			'storage_provider' => '', 'local_storage_key' => '', 'gdrive_parent_id' => '', 'gdrive_folder_id' => '', 'gdrive_folder_name' => '',
			'activity_id' => 0, 'calendar_event_id' => 0, 'calendar_category_id' => 0, 'export_to_calendar' => 0,
			'calendar_audience' => 'network_members', 'share_zoom_with_calendar' => 1, 'notify_all' => 0, 'publish_activity' => 0,
			'created_by' => 77, 'updated_by' => 77, 'created_at' => '2026-10-03 12:00:00', 'updated_at' => '2026-10-03 12:00:00',
		];
	}

	private function take_fault( string $key ): string {
		if ( empty( $this->faults[$key] ) ) return 'normal';
		$value = array_shift( $this->faults[$key] );
		return is_array( $value ) ? (string) ( $value['mode'] ?? 'normal' ) : (string) $value;
	}
	private function take_read_mode( string $table ): mixed {
		$key = str_contains( $table, 'bp_activity' ) ? 'activity' : ( str_contains( $table, 'iarf_polls' ) ? 'poll' : ( str_contains( $table, 'group_meeting_artifacts' ) ? 'artifact' : ( str_contains( $table, 'group_meetings' ) ? 'meeting' : ( str_contains( $table, 'request_idempotency' ) ? 'claim' : $table ) ) ) );
		if ( empty( $this->read_modes[$key] ) ) return null;
		return array_shift( $this->read_modes[$key] );
	}
	private function update_purpose( string $table, array $data ): string {
		if ( str_ends_with( $table, 'iarf_group_meetings' ) ) {
			if ( array_key_exists( 'zoom_meeting_id', $data ) ) return 'meeting';
			if ( array_key_exists( 'scheduling_poll_id', $data ) ) return 'poll_link';
			if ( array_key_exists( 'storage_provider', $data ) || array_key_exists( 'local_storage_key', $data ) ) return 'storage';
			if ( array_key_exists( 'activity_id', $data ) ) return 'activity_link';
			return 'meeting';
		}
		if ( str_ends_with( $table, 'iarf_request_idempotency' ) ) {
			return match ( (string) ( $data['state'] ?? '' ) ) { 'checkpointed' => 'checkpoint', 'completed' => 'complete', 'ambiguous' => 'ambiguous', default => 'claim' };
		}
		if ( str_ends_with( $table, 'bp_activity' ) ) return array_key_exists( 'date_recorded', $data ) ? 'activity_date' : 'activity';
		if ( str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) return 'artifact';
		return 'other';
	}
	private static function artifact_defaults( int $id ): array {
		$now = current_time( 'mysql' );
		return [
			'id' => $id, 'meeting_id' => 0, 'group_id' => 0, 'kind' => 'other', 'title' => '', 'provider' => 'local',
			'origin' => '', 'file_id' => '', 'file_name' => null, 'mime_type' => '', 'url' => null, 'path' => null,
			'size' => 0, 'media_object_uuid' => '', 'media_job_attempt' => 0, 'media_job_reason' => '',
			'derivative_status' => '', 'derivative_error' => null, 'derivative_registry' => null, 'derivative_updated_at' => null,
			'shared_with_calendar' => 0, 'sort_order' => 0, 'created_by' => 0, 'created_at' => $now, 'updated_at' => $now,
		];
	}
	private function apply_update( string $table, array $data, array $where, string $mode ): mixed {
		if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture update fault' );
		if ( 'false' === $mode ) return false;
		if ( 'null' === $mode ) return null;
		if ( 'two' === $mode ) return 2;
		if ( 'string_one' === $mode ) return '1';
		if ( 'zero_drop' === $mode ) return 0;
		if ( 'diagnostic_no_write' === $mode ) { $this->last_error = 'private fixture SQL diagnostic'; return 0; }
		if ( 'diagnostic' === $mode ) $diagnostic = true; else $diagnostic = false;
		$rows = $this->table_rows( $table );
		foreach ( $rows as $id => $row ) {
			if ( ! $this->matches_where( $row, $where ) ) continue;
			$changed = false;
			foreach ( $data as $field => $value ) if ( ! property_exists( $row, (string) $field ) || $row->{$field} !== $value ) $changed = true;
			if ( $changed ) foreach ( $data as $field => $value ) $row->{$field} = $value;
			$rows[$id] = $row; $this->put_table_rows( $table, $rows );
			if ( $diagnostic ) $this->last_error = 'private fixture SQL diagnostic';
			return $changed ? 1 : ( 'diagnostic' === $mode ? 1 : 0 );
		}
		if ( $diagnostic ) $this->last_error = 'private fixture SQL diagnostic';
		return 0;
	}
	private function table_from_sql( string $sql ): string {
		if ( preg_match( '/(?:FROM|UPDATE|DELETE FROM)\s+`?([\w]+)`?/i', $sql, $m ) ) return $m[1];
		return '';
	}
	private function table_rows( string $table ): array {
		return match ( true ) {
			str_ends_with( $table, 'bp_activity' ) => $this->activities,
			str_ends_with( $table, 'iarf_topics_index' ) => $this->topics_index,
			str_ends_with( $table, 'iarf_group_meetings' ) => $this->meetings,
			str_ends_with( $table, 'iarf_polls' ) => $this->polls,
			str_ends_with( $table, 'iarf_request_idempotency' ) => $this->claims,
			str_ends_with( $table, 'iarf_group_meeting_artifacts' ) => $this->artifacts,
			default => [],
		};
	}
	private function put_table_rows( string $table, array $rows ): void {
		if ( str_ends_with( $table, 'bp_activity' ) ) $this->activities = $rows;
		elseif ( str_ends_with( $table, 'iarf_topics_index' ) ) $this->topics_index = $rows;
		elseif ( str_ends_with( $table, 'iarf_group_meetings' ) ) $this->meetings = $rows;
		elseif ( str_ends_with( $table, 'iarf_polls' ) ) $this->polls = $rows;
		elseif ( str_ends_with( $table, 'iarf_request_idempotency' ) ) $this->claims = $rows;
		elseif ( str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) $this->artifacts = $rows;
	}
	private function matches_sql( object $row, string $sql ): bool { return $this->matches_where( $row, $this->parse_predicates( $sql ) ); }
	private function parse_predicates( string $sql ): array {
		$predicates = [];
		if ( preg_match_all( '/CAST\s*\(\s*(?:[a-z]+\.)?`?([a-z_][a-z0-9_]*)`?\s+AS\s+BINARY\s*\)\s*=\s*CAST\s*\(\s*(NULL|-?\d+|\'(?:\'\'|[^\'])*\')\s+AS\s+BINARY\s*\)/i', $sql, $binaryMatches, PREG_SET_ORDER ) ) {
			foreach ( $binaryMatches as $match ) $predicates[$match[1]] = self::decode_sql_value( $match[2] );
		}
		if ( preg_match_all( '/(?:(?:[a-z]+)\.)?`?([a-z_][a-z0-9_]*)`?\s*(?:=\s*(?:CAST\s*\()?|IS\s+)(NULL|-?\d+|\'(?:\'\'|[^\'])*\')/i', $sql, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) $predicates[$m[1]] = self::decode_sql_value( $m[2] );
		}
		return $predicates;
	}
	private function parse_assignments( string $sql ): array {
		$data = [];
		if ( preg_match_all( '/`?([a-z_][a-z0-9_]*)`?\s*=\s*(NULL|-?\d+|\'(?:\'\'|[^\'])*\')/i', $sql, $matches, PREG_SET_ORDER ) ) foreach ( $matches as $m ) $data[$m[1]] = self::decode_sql_value( $m[2] );
		return $data;
	}
	private static function decode_sql_value( string $value ): mixed {
		if ( 'NULL' === strtoupper( $value ) ) return null;
		if ( preg_match( '/^-?\d+$/', $value ) ) return (int) $value;
		if ( strlen( $value ) >= 2 && "'" === $value[0] && "'" === substr( $value, -1 ) ) return str_replace( "''", "'", substr( $value, 1, -1 ) );
		return $value;
	}
	private function matches_where( object $row, array $where ): bool {
		$numeric = [ 'id', 'group_id', 'type_id', 'scheduling_poll_id', 'created_by', 'updated_by', 'zoom_created', 'poll_id', 'meeting_id', 'bp_group_id', 'actor_id', 'http_status', 'user_id', 'item_id', 'secondary_item_id', 'size', 'media_job_attempt', 'shared_with_calendar', 'sort_order' ];
		foreach ( $where as $field => $expected ) {
			if ( ! property_exists( $row, (string) $field ) ) return false;
			$actual = $row->{$field};
			if ( null === $expected ) { if ( null !== $actual ) return false; }
			elseif ( in_array( (string) $field, $numeric, true ) ) { if ( null === $actual || (int) $actual !== (int) $expected ) return false; }
			elseif ( (string) $actual !== (string) $expected ) return false;
		}
		return true;
	}
	private function sql_integer( string $sql, string $field ): int { return preg_match( '/(?<![a-z0-9_])' . preg_quote( $field, '/' ) . '\s*=\s*(\d+)/i', $sql, $m ) ? (int) $m[1] : 0; }
}

/** Fake LMS boundary called by the real Meeting Zoom adapter. */
class Meeting_Creation_Fixture_LMS_Zoom {
	public function create_meeting( string $title, string $startAt, int $duration, string $timezone, string $idempotencyKey = '' ): array|WP_Error {
		$GLOBALS['meeting_creation_effects']['provider_calls'][] = [ 'method' => 'create', 'title' => $title, 'start_at' => $startAt, 'duration' => $duration, 'timezone' => $timezone, 'identity_sha256' => hash( 'sha256', $idempotencyKey ) ];
		$remoteKey = hash( 'sha256', $idempotencyKey );
		if ( isset( $GLOBALS['meeting_creation_remote'][$remoteKey] ) ) return $GLOBALS['meeting_creation_remote'][$remoteKey];
		$mode = $GLOBALS['meeting_creation_provider_mode'] ?? 'normal';
		if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture Zoom transport error' );
		$GLOBALS['meeting_creation_effects']['provider_posts'][] = [ 'identity_sha256' => $remoteKey ];
		$result = [ 'id' => 'zoom-fixture-8123', 'join_url' => 'https://zoom.example.test/join/private-fixture', 'start_url' => 'https://zoom.example.test/start/private-fixture', 'password' => 'private-fixture-password' ];
		$GLOBALS['meeting_creation_remote'][$remoteKey] = $result;
		if ( 'ambiguous' === $mode ) return new WP_Error( 'zoom_provider_failed', 'The provider response could not be confirmed.', [ 'status' => 503, 'retryable' => true, 'reconciliation_required' => true, 'zoom_meeting_id' => 'zoom-fixture-8123' ] );
		if ( 'malformed' === $mode ) return [ 'id' => 'zoom-fixture-8123', 'join_url' => [ 'unexpected' => 'shape' ] ];
		return $result;
	}
	public function create_meeting_with_outcome( string $title, string $startAt, int $duration, string $timezone, string $idempotencyKey = '' ): array|WP_Error {
		$existed = isset( $GLOBALS['meeting_creation_remote'][hash( 'sha256', $idempotencyKey )] );
		$result = $this->create_meeting( $title, $startAt, $duration, $timezone, $idempotencyKey );
		return is_wp_error( $result ) ? $result : [ 'meeting' => $result, 'created' => ! $existed ];
	}
	public function update_meeting( string $zoomId, string $title, string $startAt, int $duration, string $timezone ): bool { return true; }
	public function delete_meeting( string $zoomId ): true|WP_Error {
		$GLOBALS['meeting_creation_zoom_deletes'][] = [ 'zoom_meeting_id' => $zoomId ];
		if ( 'error' === ( $GLOBALS['meeting_creation_zoom_delete_mode'] ?? 'normal' ) ) return new WP_Error( 'zoom_delete_failed', 'Failed to delete the existing Zoom meeting.', [ 'status' => 503 ] );
		return true;
	}
}
if ( ! class_exists( 'IARF_LMS_Zoom_Service', false ) ) { class IARF_LMS_Zoom_Service extends Meeting_Creation_Fixture_LMS_Zoom {} }

/** Inert GDrive edge; all remote resources are synthetic and kept in memory. */
class Meeting_Creation_Fixture_GDrive {
	/** Scope stand-in: an ID marked in $GLOBALS['meeting_creation_drive']['outside'] is refused, every other ID is inside the group. */
	public function resolve_meeting_object( string $objectId, $groupId, bool $allowRoot = true ): string|object {
		if ( '' === $objectId || isset( $GLOBALS['meeting_creation_drive']['outside'][ $objectId ] ) ) {
			return new WP_Error( 'gdrive_object_unavailable', 'That Google Drive item is not available to this group.', [ 'status' => 404 ] );
		}
		return $objectId;
	}
	public function is_active(): bool {
		$GLOBALS['meeting_creation_drive']['active_checks']++;
		return (bool) ( $GLOBALS['meeting_creation_drive_active'] ?? false );
	}
	public function create_folder( string $name, string $parentId ): object {
		return $this->create_folder_result( 'create_folder', $name, $parentId );
	}
	public function create_unique_folder( string $name, string $parentId ): object {
		return $this->create_folder_result( 'create_unique_folder', $name, $parentId );
	}
	public function create_google_file( string $name, string $mimeType, string $parentId ): object {
		$GLOBALS['meeting_creation_drive']['calls'][] = [ 'method' => 'create_google_file', 'name' => $name, 'mime_type' => $mimeType, 'parent_id' => $parentId ];
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'drive_file' ];
		$mode = self::take_mode( 'create_google_file' );
		if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture Drive file fault' );
		if ( 'error' === $mode ) return new WP_Error( 'gdrive_fixture_failed', 'Private Drive fixture error.', [ 'status' => 503 ] );
		$fileId = 'drive-fixture-file-' . ( count( $GLOBALS['meeting_creation_drive']['files'] ) + 1 );
		if ( 'malformed_id' === $mode ) $fileId = 'https://private-provider-diagnostic.example.test/path';
		$file = (object) [ 'id' => $fileId, 'name' => $name, 'mimeType' => $mimeType, 'webViewLink' => 'https://drive.example.test/file/' . $fileId ];
		if ( 'malformed' === $mode ) unset( $file->name );
		$GLOBALS['meeting_creation_drive']['files'][$fileId] = $file;
		return $file;
	}
	public function get_file_metadata( string $fileId ): object {
		return $this->file_operation( 'get_file_metadata', [ 'file_id_sha256' => hash( 'sha256', $fileId ) ], $fileId );
	}
	public function copy_file( string $fileId, string $name, string $parentId ): object {
		return $this->file_operation( 'copy_file', [ 'file_id_sha256' => hash( 'sha256', $fileId ), 'name' => $name, 'parent_id' => $parentId ], $name, $parentId );
	}
	public function create_shortcut( string $name, string $targetId, string $parentId ): object {
		return $this->file_operation( 'create_shortcut', [ 'target_id_sha256' => hash( 'sha256', $targetId ), 'name' => $name, 'parent_id' => $parentId ], $name, $parentId, 'application/vnd.google-apps.shortcut' );
	}
	public function upload_file( array $file, string $parentId ): object {
		return $this->file_operation( 'upload_file', [ 'name' => (string) ( $file['name'] ?? '' ), 'parent_id' => $parentId ], (string) ( $file['name'] ?? '' ), $parentId, (string) ( $file['type'] ?? 'application/octet-stream' ) );
	}
	// Like IARF_GDrive_Service::delete_file(): the trashed Drive file on success, true only when the file
	// was already gone (a 404). Returning true for both hid a meeting deletion bug until 29 Nov 2026.
	public function delete_file( string $fileId ): object|true {
		$GLOBALS['meeting_creation_drive']['calls'][] = [ 'method' => 'delete_file', 'file_id_sha256' => hash( 'sha256', $fileId ) ];
		$mode = self::take_mode( 'delete_file' );
		if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture Drive delete fault' );
		if ( 'error' === $mode ) return new WP_Error( 'gdrive_fixture_failed', 'Private Drive fixture error.', [ 'status' => 503 ] );
		if ( 'missing' === $mode || ! isset( $GLOBALS['meeting_creation_drive']['files'][$fileId] ) ) return true;
		$parents = (array) ( $GLOBALS['meeting_creation_drive']['files'][$fileId]->parents ?? [] );
		unset( $GLOBALS['meeting_creation_drive']['files'][$fileId] );
		return new class( $fileId, $parents ) {
			public function __construct( private string $id, private array $parents ) {}
			public function getId(): string { return $this->id; }
			public function getParents(): array { return $this->parents; }
		};
	}
	private function file_operation( string $method, array $call, string $nameOrId, string $parentId = '', string $mimeType = '' ): object {
		$GLOBALS['meeting_creation_drive']['calls'][] = array_merge( [ 'method' => $method ], $call );
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'drive_' . $method ];
		$mode = self::take_mode( $method );
		if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture Drive ' . $method . ' fault' );
		if ( 'error' === $mode ) return new WP_Error( 'gdrive_fixture_failed', 'Private Drive fixture error.', [ 'status' => 503 ] );
		if ( 'get_file_metadata' === $method ) {
			$file = $GLOBALS['meeting_creation_drive']['files'][$nameOrId] ?? null;
			return is_object( $file ) ? clone $file : new WP_Error( 'gdrive_fixture_not_found', 'Private Drive fixture error.', [ 'status' => 404 ] );
		}
		$fileId = 'drive-fixture-file-' . ( count( $GLOBALS['meeting_creation_drive']['files'] ) + 1 );
		if ( 'malformed_id' === $mode ) $fileId = 'https://private-provider-diagnostic.example.test/path';
		$file = (object) [
			'id' => $fileId,
			'name' => $nameOrId,
			'mimeType' => '' !== $mimeType ? $mimeType : 'application/pdf',
			'webViewLink' => 'https://drive.example.test/file/' . $fileId,
			'parents' => '' !== $parentId ? [ $parentId ] : [],
		];
		if ( 'malformed' === $mode ) unset( $file->id );
		$GLOBALS['meeting_creation_drive']['files'][$fileId] = clone $file;
		return $file;
	}
	private function create_folder_result( string $method, string $name, string $parentId ): object {
		$GLOBALS['meeting_creation_drive']['calls'][] = [ 'method' => $method, 'name' => $name, 'parent_id' => $parentId ];
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'drive_folder', 'method' => $method ];
		$mode = self::take_mode( $method );
		if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture Drive folder fault' );
		if ( 'error' === $mode ) return new WP_Error( 'gdrive_fixture_failed', 'Private Drive fixture error.', [ 'status' => 503 ] );
		if ( 'missing_id' === $mode ) return (object) [ 'name' => $name, 'mimeType' => 'application/vnd.google-apps.folder' ];
		$folderId = 'drive-fixture-folder-' . ( count( $GLOBALS['meeting_creation_drive']['folders'] ) + 1 );
		$folder = (object) [ 'id' => $folderId, 'name' => $name, 'mimeType' => 'application/vnd.google-apps.folder' ];
		if ( 'malformed_leaf' === $mode ) unset( $folder->name );
		$GLOBALS['meeting_creation_drive']['folders'][$folderId] = $folder;
		return $folder;
	}
	private static function take_mode( string $method ): string {
		if ( empty( $GLOBALS['meeting_creation_drive_modes'][$method] ) ) return 'normal';
		return (string) array_shift( $GLOBALS['meeting_creation_drive_modes'][$method] );
	}
}
if ( ! class_exists( 'IARF_GDrive_Service', false ) ) { class IARF_GDrive_Service extends Meeting_Creation_Fixture_GDrive {} }

require_once $creationServiceRoot . '/wp-content/plugins/iarf-network/inc/services/class-request-idempotency-store.php';
require_once $creationServiceRoot . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php';
require_once $creationServiceRoot . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';

function meeting_creation_assert( bool $condition, string $message ): void {
	$GLOBALS['meeting_creation_assertions']++;
	if ( ! $condition ) throw new RuntimeException( $message );
}
function meeting_creation_reset(): void {
	if ( class_exists( 'IARF_Activity_Thread_Fence', false ) ) IARF_Activity_Thread_Fence::release_request();
	$GLOBALS['wpdb'] = new Meeting_Creation_Fixture_DB();
	$GLOBALS['meeting_creation_activity_deletes'] = [];
	$GLOBALS['meeting_creation_activity_delete_state'] = [];
	$GLOBALS['meeting_deletion_target_id'] = 0;
	$GLOBALS['meeting_creation_actor'] = 77;
	$GLOBALS['meeting_creation_provider_mode'] = 'normal';
	$GLOBALS['meeting_creation_effects'] = [ 'provider_calls' => [], 'provider_posts' => [], 'calendar_calls' => [], 'activity_attempts' => [], 'activity_adds' => [], 'activity_saves' => [], 'activity_meta' => [], 'mention_scans' => [], 'notifications' => [], 'durable_state_at_queues' => [], 'cache_deletes' => [], 'hooks' => [], 'index_sync' => [], 'topic_recalculations' => [], 'activity_child_reads' => [], 'topic_access_renames' => [], 'next_activity_id' => 900 ];
	$GLOBALS['meeting_creation_bp_activity_add_mode'] = 'normal';
	$GLOBALS['meeting_creation_activity_save_success'] = true;
	$GLOBALS['meeting_creation_activity_save_mode'] = 'success';
	$GLOBALS['meeting_creation_group_themes'] = [];
	$GLOBALS['meeting_creation_child_activities'] = [];
	$GLOBALS['meeting_creation_topic_access_seam_enabled'] = false;
	$GLOBALS['meeting_creation_bp_available'] = true;
	$GLOBALS['meeting_creation_bp_activity_table'] = 'wp_bp_activity';
	$GLOBALS['meeting_creation_mention_queue_success'] = true;
	$GLOBALS['meeting_creation_notification_queue_success'] = true;
	$GLOBALS['meeting_creation_remote'] = [];
	$GLOBALS['meeting_creation_drive_active'] = false;
	$GLOBALS['meeting_creation_drive_modes'] = [ 'create_folder' => [], 'create_unique_folder' => [], 'create_google_file' => [], 'get_file_metadata' => [], 'copy_file' => [], 'create_shortcut' => [], 'upload_file' => [], 'delete_file' => [] ];
	$GLOBALS['meeting_creation_drive'] = [ 'active_checks' => 0, 'calls' => [], 'folders' => [], 'files' => [] ];
	$GLOBALS['meeting_creation_trace'] = [];
}
function meeting_creation_params( string $key = '' ): array {
	$params = [ 'title' => 'Fixture meeting', 'description' => 'A deterministic meeting fixture.', 'announcement' => '', 'start_at' => '2099-01-15 10:00:00 UTC', 'timezone' => 'Europe/Warsaw', 'duration_minutes' => 75, 'publish_activity' => false, 'send_notifications' => false, 'storage_provider' => 'local', 'export_to_calendar' => false, 'share_zoom_with_calendar' => false ];
	if ( '' !== $key ) $params['idempotency_key'] = $key;
	return $params;
}
function meeting_creation_error_status( mixed $result ): int {
	if ( ! is_wp_error( $result ) ) return 0;
	$data = $result->get_error_data(); return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
}
function meeting_creation_effect_counts(): array {
	$db = $GLOBALS['wpdb']; $effects = $GLOBALS['meeting_creation_effects'];
	$lockGets = count( array_filter( $db->lock_calls, static fn( array $call ): bool => 'get' === $call['method'] && 'success' === $call['mode'] ) );
	$lockReleases = count( array_filter( $db->lock_calls, static fn( array $call ): bool => 'release' === $call['method'] && 'success' === $call['mode'] ) );
	return [ 'reads' => $db->read_count, 'writes' => $db->write_count, 'meeting_inserts' => count( array_filter( $db->inserts, static fn( array $x ): bool => 'wp_iarf_group_meetings' === $x['table'] ) ), 'poll_inserts' => count( array_filter( $db->inserts, static fn( array $x ): bool => 'wp_iarf_polls' === $x['table'] ) ), 'claim_inserts' => count( array_filter( $db->inserts, static fn( array $x ): bool => 'wp_iarf_request_idempotency' === $x['table'] ) ), 'provider_calls' => count( $effects['provider_calls'] ), 'provider_posts' => count( $effects['provider_posts'] ), 'drive_active_checks' => $GLOBALS['meeting_creation_drive']['active_checks'], 'drive_calls' => count( $GLOBALS['meeting_creation_drive']['calls'] ), 'drive_folders' => count( $GLOBALS['meeting_creation_drive']['folders'] ), 'drive_files' => count( $GLOBALS['meeting_creation_drive']['files'] ), 'storage_updates' => count( array_filter( $db->updates, static fn( array $update ): bool => 'storage' === ( $update['purpose'] ?? '' ) ) ), 'lock_gets' => $lockGets, 'lock_releases' => $lockReleases, 'outstanding_locks' => array_sum( $db->locks ), 'calendar_calls' => count( $effects['calendar_calls'] ), 'activities' => count( $effects['activity_adds'] ), 'notifications' => count( $effects['notifications'] ), 'hooks' => count( array_filter( $effects['hooks'], static fn( array $h ): bool => 'iarf_group_meeting_changed' === $h['hook'] ) ) ];
}
function meeting_creation_lock_name( string $resource, int $meetingId ): string {
	return 'iarfpc-' . substr( hash( 'sha256', $GLOBALS['wpdb']->prefix . '|' . $resource . '|' . $meetingId ), 0, 48 );
}
function meeting_creation_activity_fence_lock_name( string $label ): string {
	$table = (string) ( $GLOBALS['meeting_creation_bp_activity_table'] ?? 'wp_bp_activity' );
	return 'iarf-act-' . substr( hash( 'sha256', $table . '|' . $label ), 0, 48 );
}
function meeting_creation_report( string $name, mixed $result ): void {
	$db = $GLOBALS['wpdb'];
	$normalized = is_wp_error( $result ) ? [ 'error' => $result->get_error_code(), 'status' => meeting_creation_error_status( $result ) ] : [ 'id' => (int) ( $result['id'] ?? 0 ), 'group_id' => (int) ( $result['group_id'] ?? 0 ), 'status' => (string) ( $result['status'] ?? '' ), 'poll_id' => (int) ( $result['scheduling_poll_id'] ?? 0 ), 'replayed' => (bool) ( $result['replayed'] ?? false ) ];
	$meetingRows = [];
	foreach ( $db->meetings as $row ) $meetingRows[] = [ 'id' => (int) $row->id, 'group_id' => (int) $row->group_id, 'title' => (string) $row->title, 'status' => (string) $row->status, 'start_at' => $row->start_at, 'timezone' => (string) $row->timezone, 'duration_minutes' => (int) $row->duration_minutes, 'scheduling_poll_id' => (int) $row->scheduling_poll_id, 'storage_provider' => (string) $row->storage_provider, 'local_storage_key_sha256' => hash( 'sha256', (string) $row->local_storage_key ), 'gdrive_parent_id' => (string) $row->gdrive_parent_id, 'gdrive_folder_id' => (string) $row->gdrive_folder_id, 'gdrive_folder_name' => (string) $row->gdrive_folder_name, 'zoom_id_sha256' => hash( 'sha256', (string) $row->zoom_meeting_id ), 'join_url_sha256' => hash( 'sha256', (string) $row->zoom_join_url ) ];
	$pollRows = [];
	foreach ( $db->polls as $row ) $pollRows[] = [ 'poll_id' => (int) $row->poll_id, 'group_id' => (int) $row->bp_group_id, 'meeting_id' => (int) $row->meeting_id, 'title' => (string) $row->title, 'status' => (string) $row->status, 'options_sha256' => hash( 'sha256', (string) $row->poll_options ) ];
	$claimRows = [];
	foreach ( $db->claims as $row ) $claimRows[] = [ 'actor_id' => (int) $row->actor_id, 'operation' => (string) $row->operation, 'payload_hash' => (string) $row->payload_hash, 'state' => (string) $row->state, 'http_status' => (int) $row->http_status, 'response_sha256' => hash( 'sha256', (string) $row->response_json ) ];
	$responseHash = is_array( $result ) ? hash( 'sha256', (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) : '';
	$GLOBALS['meeting_creation_cases'][$name] = [ 'result' => $normalized, 'response_sha256' => $responseHash, 'meetings' => $meetingRows, 'polls' => $pollRows, 'claims' => $claimRows, 'measurements' => meeting_creation_effect_counts() ];
}
function meeting_creation_no_followups(): bool {
	$effects = $GLOBALS['meeting_creation_effects'];
	return [] === $effects['provider_calls'] && meeting_creation_no_local_followups();
}
function meeting_creation_no_local_followups(): bool {
	$effects = $GLOBALS['meeting_creation_effects'];
	return [] === $effects['calendar_calls'] && [] === $effects['activity_adds'] && [] === $effects['notifications'] && [] === array_filter( $effects['hooks'], static fn( array $h ): bool => 'iarf_group_meeting_changed' === $h['hook'] ) && [] === array_filter( $GLOBALS['wpdb']->updates, static fn( array $u ): bool => 'storage' === ( $u['purpose'] ?? '' ) );
}
function meeting_creation_no_secondary_effects(): bool {
	$effects = $GLOBALS['meeting_creation_effects'];
	return [] === $effects['calendar_calls'] && [] === $effects['activity_adds'] && [] === $effects['notifications'] && [] === array_filter( $effects['hooks'], static fn( array $h ): bool => 'iarf_group_meeting_changed' === $h['hook'] ) && [] === $GLOBALS['wpdb']->artifacts;
}
function meeting_creation_storage_params( string $key = '', string $provider = 'gdrive' ): array {
	$params = meeting_creation_params( $key );
	$params['storage_provider'] = $provider;
	$params['gdrive_parent_id'] = 'root-fixture';
	$params['create_agenda'] = true;
	$params['publish_activity'] = true;
	$params['send_notifications'] = true;
	$params['send_email_notifications'] = false;
	return $params;
}
function meeting_creation_storage_error_assert( mixed $result, string $knownFolderId = '', bool $retryable = false ): array {
	meeting_creation_assert( is_wp_error( $result ), 'storage failure was reported as successful meeting work' );
	$data = $result->get_error_data();
	meeting_creation_assert( is_array( $data ) && in_array( (int) ( $data['status'] ?? 0 ), [ 409, 503 ], true ), 'storage failure lacks its safe conflict or service-unavailable status' );
	meeting_creation_assert( 500 === (int) ( $data['meeting_id'] ?? 0 ) && 42 === (int) ( $data['group_id'] ?? 0 ) && true === ( $data['reconciliation_required'] ?? false ) && 'storage' === ( $data['reconciliation_stage'] ?? '' ) && $retryable === ( $data['retryable'] ?? null ), 'storage failure omitted its scoped reconciliation context' );
	if ( '' !== $knownFolderId ) meeting_creation_assert( $knownFolderId === (string) ( $data['gdrive_folder_id'] ?? '' ), 'storage failure omitted its known retained Drive folder ID' );
	$encoded = (string) wp_json_encode( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $data ] );
	foreach ( [ 'private fixture SQL diagnostic', 'private fixture Drive', 'Private Drive fixture error.', 'https://drive.example.test' ] as $privateValue ) meeting_creation_assert( ! str_contains( $encoded, $privateValue ), 'storage failure exposed a fixture diagnostic or provider URL' );
	return $data;
}
function meeting_creation_storage_report( string $name, mixed $result ): void {
	meeting_creation_report( $name, $result );
	$driveCalls = [];
	foreach ( $GLOBALS['meeting_creation_drive']['calls'] as $call ) {
		$driveCalls[] = [ 'method' => $call['method'], 'name' => $call['name'], 'parent_id' => $call['parent_id'], 'mime_type' => $call['mime_type'] ?? '' ];
	}
	$GLOBALS['meeting_creation_cases'][$name]['drive_calls'] = $driveCalls;
	$GLOBALS['meeting_creation_cases'][$name]['agenda_file_id_sha256'] = [];
	foreach ( $GLOBALS['meeting_creation_drive']['files'] as $file ) $GLOBALS['meeting_creation_cases'][$name]['agenda_file_id_sha256'][] = hash( 'sha256', (string) $file->id );
}

function meeting_creation_seed_meeting( array $overrides = [] ): object {
	$id = (int) ( $overrides['id'] ?? 500 );
	$row = [
		'id' => $id, 'group_id' => 42, 'type_id' => 0, 'type_name' => '', 'type_slug' => '', 'type_color' => '',
		'title' => 'Seed meeting', 'description' => '', 'announcement' => '', 'status' => 'scheduled',
		'start_at' => '2099-01-15 10:00:00', 'timezone' => 'Europe/Warsaw', 'duration_minutes' => 75,
		'scheduling_poll_id' => 0, 'scheduled_poll_option' => '', 'zoom_meeting_id' => '', 'zoom_join_url' => '',
		'zoom_start_url' => '', 'zoom_passcode' => '', 'zoom_created' => 0, 'storage_provider' => 'local',
		'local_storage_key' => 'group-42/meeting-500', 'gdrive_parent_id' => '', 'gdrive_folder_id' => '',
		'gdrive_folder_name' => '', 'activity_id' => 0, 'calendar_event_id' => 0, 'calendar_category_id' => 0,
		'export_to_calendar' => 0, 'calendar_audience' => 'network_members', 'share_zoom_with_calendar' => 0,
		'notify_all' => 0, 'publish_activity' => 0, 'created_by' => 77, 'updated_by' => 77,
		'created_at' => '2026-10-03 12:00:00', 'updated_at' => '2026-10-03 12:00:00',
	];
	$meeting = (object) array_merge( $row, $overrides );
	$GLOBALS['wpdb']->meetings[$id] = $meeting;
	return clone $meeting;
}

function meeting_creation_seed_activity( int $activityId, array $overrides = [] ): object {
	$row = (object) array_merge( [
		'id' => $activityId,
		'user_id' => 77,
		'component' => 'groups',
		'type' => 'new_group_meeting',
		'item_id' => 42,
		'secondary_item_id' => 500,
		'action' => 'Synthetic meeting action',
		'content' => 'Opaque fixture content.',
		'primary_link' => '',
		'is_spam' => 0,
		'hide_sitewide' => 1,
		'date_recorded' => '2026-10-03 12:00:00',
	], $overrides );
	$GLOBALS['wpdb']->activities[$activityId] = clone $row;
	return clone $row;
}

function meeting_creation_row_snapshot( object $row ): array {
	return get_object_vars( clone $row );
}

function meeting_creation_assert_no_drive_work( string $message ): void {
	meeting_creation_assert( [] === $GLOBALS['meeting_creation_drive']['calls'] && [] === $GLOBALS['meeting_creation_drive']['folders'] && [] === $GLOBALS['meeting_creation_drive']['files'], $message );
}

function meeting_creation_storage_checkpoint_fault( string $mode ): void {
	$GLOBALS['wpdb']->before_update = static function( Meeting_Creation_Fixture_DB $db, string $table, array $data ) use ( $mode ): bool {
		if ( 'wp_iarf_request_idempotency' !== $table || 'checkpointed' !== ( $data['state'] ?? '' ) ) return false;
		if ( 'missing' === $mode ) {
			$db->read_modes['meeting'][] = [ 'result' => null ];
		} elseif ( 'diagnostic' === $mode ) {
			$db->read_modes['meeting'][] = [ 'result' => null, 'error' => 'private fixture SQL diagnostic' ];
		} elseif ( 'throw' === $mode ) {
			$db->read_modes['meeting'][] = [ 'throw' => true ];
		} elseif ( 'malformed' === $mode ) {
			$row = clone $db->meetings[500];
			unset( $row->gdrive_folder_id );
			$db->read_modes['meeting'][] = [ 'result' => $row ];
		} elseif ( 'wrong_group' === $mode ) {
			$row = clone $db->meetings[500];
			$row->group_id = 43;
			$db->read_modes['meeting'][] = [ 'result' => $row ];
		}
		return true;
	};
}

function meeting_creation_storage_report_trace( string $case ): void {
	$trace = [];
	foreach ( $GLOBALS['meeting_creation_trace'] as $event ) {
		$trace[] = match ( $event['kind'] ?? '' ) {
			'write' => [ 'kind' => 'write', 'purpose' => $event['purpose'], 'result' => $event['result'] ],
			'read' => [ 'kind' => 'read', 'table' => $event['table'] ],
			'lock_get', 'lock_release' => [ 'kind' => $event['kind'], 'mode' => $event['mode'] ],
			'drive_folder' => [ 'kind' => 'drive_folder', 'method' => $event['method'] ],
			'drive_file' => [ 'kind' => 'drive_file' ],
			default => [ 'kind' => 'other' ],
		};
	}
	$GLOBALS['meeting_creation_cases'][$case]['trace'] = $trace;
}
