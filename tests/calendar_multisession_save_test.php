<?php
if ( ! function_exists( 'get_date_from_gmt' ) ) {
    function get_date_from_gmt( string $string, string $format = 'Y-m-d H:i:s' ): string {
        $datetime = date_create( $string, new DateTimeZone( 'UTC' ) );
        if ( false === $datetime ) return gmdate( $format, 0 );
        $datetime->setTimezone( new DateTimeZone( 'Europe/Warsaw' ) );
        return $datetime->format( $format );
    }
}

$repository_root = dirname( __DIR__ );
$calendar_includes = $repository_root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
require_once __DIR__ . '/fixtures/calendar-multisession-database.php';
$database_source = getenv( 'IARF_CALENDAR_DATABASE_SOURCE' ) ?: $calendar_includes . '/class-iarf-cal-database.php';
$controller_source = getenv( 'IARF_CALENDAR_CONTROLLER_SOURCE' ) ?: $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';
if ( ! is_file( $database_source ) || ! is_file( $controller_source ) ) {
    throw new RuntimeException( 'Calendar source file is missing.' );
}
require_once $repository_root . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once $database_source;
require_once $calendar_includes . '/class-iarf-cal-multisession-store.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-command.php';
require_once $controller_source;

class Calendar_Save_Test_Controller extends IARF_Cal_REST_Events_Controller {
	public function prepare_item_for_response( $item, $request ) {
		$GLOBALS['calendar_save_effects'][] = 'response';
		if ( ! empty( $GLOBALS['calendar_save_response_failure'] ) ) {
			return new WP_Error( 'test_response_failure', 'response failure' );
		}
		return new WP_REST_Response( array( 'id' => (int) $item->id ), 200 );
	}
}

function iarf_notification_schedule_action( $hook, $args, $delay = 0, $group = '' ) {
	$GLOBALS['calendar_save_scheduled'][] = $hook;
	return true;
}

function calendar_save_controller() {
	$reflection = new ReflectionClass( 'Calendar_Save_Test_Controller' );
	return $reflection->newInstanceWithoutConstructor();
}

function calendar_save_update( $sessions, $extra = array() ) {
	return calendar_save_controller()->update_item( calendar_save_request( $sessions, $extra ) );
}

function calendar_save_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function calendar_save_error_data( $response ) {
	return is_wp_error( $response ) ? $response->get_error_data() : array();
}

function calendar_save_event( $id ) {
	return $GLOBALS['wpdb']->find_test_event( $id );
}

function calendar_save_table( $name ) {
	return $GLOBALS['wpdb']->tables[ 'wp_iarf_cal_' . $name ];
}

function calendar_save_test_healthy( $baseline = false ) {
	$database = calendar_save_reset();
	$database->tables['wp_iarf_cal_events'][0]['status'] = 'pending';
	$database->tables['wp_iarf_cal_events'][0]['highlighted'] = 0;
	$database->tables['wp_iarf_cal_events'][3]['highlighted'] = 1;
	$sessions = array(
		array( 'id' => '11', 'title' => 'First revised', 'start_date' => '2026-10-06 09:30:00', 'end_date' => null ),
		array( 'id' => '', 'title' => 'New session', 'start_date' => '2026-10-08 09:00:00', 'end_date' => '2026-10-08 10:00:00' ),
	);
	$response = calendar_save_update( $sessions, array(
		'title' => 'Parent revised',
		'status' => 'approved',
		'highlighted' => true,
		'tags' => array( 'alpha', ' alpha ', 'beta', '' ),
	) );
	$response_detail = is_wp_error( $response ) ? $response->get_error_code() . ': ' . $response->get_error_message() . ' ' . wp_json_encode( $response->get_error_data() ) : gettype( $response );
	calendar_save_assert( $response instanceof WP_REST_Response && 200 === $response->status, 'healthy save did not return a success response (' . $response_detail . ')' );
	$parent = calendar_save_event( 1 );
	$children = calendar_save_table( 'events' );
	$child_rows = array_values( array_filter( $children, static function ( $row ) {
		return 1 === (int) $row['parent_id'] && 'session' === $row['event_type'];
	} ) );
	calendar_save_assert( 'Parent revised' === $parent['title'] && 'approved' === $parent['status'], 'healthy save did not update parent fields' );
	calendar_save_assert( 1 === (int) $parent['highlighted'] && 0 === (int) calendar_save_event( 99 )['highlighted'], 'healthy save did not transfer the highlight atomically' );
	calendar_save_assert( ! empty( calendar_save_event( 99 )['updated_at'] ) && abs( (int) strtotime( calendar_save_event( 99 )['updated_at'] . ' UTC' ) - time() ) <= 120, 'the event that lost the highlight does not carry the UTC time' );
	calendar_save_assert( 2 === count( $child_rows ), 'healthy save did not insert and remove the requested sessions' );
	calendar_save_assert( 'First revised' === calendar_save_event( 11 )['title'] && 'approved' === calendar_save_event( 11 )['status'], 'healthy save did not update and inherit parent status to an existing session' );
	calendar_save_assert( '2026-10-06 09:30:00' === calendar_save_event( 11 )['end_date'], 'explicit-null session end date did not fall back to its start' );
	$new_child = null;
	foreach ( $child_rows as $child_row ) {
		if ( 11 !== (int) $child_row['id'] ) {
			$new_child = $child_row;
		}
	}
	calendar_save_assert( is_array( $new_child ) && 'New session' === $new_child['title'] && 'approved' === $new_child['status'], 'healthy save did not insert a session with inherited parent status' );
	calendar_save_assert( 1 === (int) $new_child['parent_id'], 'new session was not linked to the persisted parent' );
	calendar_save_assert( null === calendar_save_event( 12 ), 'healthy save did not delete the omitted session' );
	calendar_save_assert( in_array( 'activity:1', $GLOBALS['calendar_save_effects'], true ), 'approval activity was not emitted after save' );
	calendar_save_assert( end( $GLOBALS['calendar_save_effects'] ) === 'response', 'save response was not prepared' );
	if ( $baseline ) {
		return;
	}
	calendar_save_assert( count( $database->tables['wp_iarf_cal_event_tags'] ) === 2, 'tag replacement did not link the two distinct tags' );
	$linked_tag_names = array();
	foreach ( $database->tables['wp_iarf_cal_event_tags'] as $link ) {
		if ( 1 === (int) $link['event_id'] ) {
			foreach ( $database->tables['wp_iarf_cal_tags'] as $tag_row ) {
				if ( (int) $tag_row['id'] === (int) $link['tag_id'] ) {
					$linked_tag_names[] = $tag_row['tag_name'];
				}
			}
		}
	}
	sort( $linked_tag_names );
	calendar_save_assert( array( 'alpha', 'beta' ) === $linked_tag_names, 'tag trimming, de-duplication, or replacement failed' );
	calendar_save_assert( array() === $database->tables['wp_iarf_cal_notifications'], 'deleted-session notifications were retained' );
	calendar_save_assert( ! isset( $GLOBALS['calendar_save_posts'][501] ), 'deleted session shadow post remains' );
	calendar_save_assert( 1 === count( array_filter( $GLOBALS['calendar_save_effects'], static function ( $entry ) { return 'cache' === $entry; } ) ), 'cache version was not bumped exactly once' );
	$effects = $GLOBALS['calendar_save_effects'];
	calendar_save_assert( 'cache' === $effects[0], 'cache version was not bumped before projections' );
	calendar_save_assert( 'shadow-update:500' === $effects[1], 'parent shadow projection did not precede child projections' );
	calendar_save_assert( array( 'START', 'COMMIT' ) === $database->control_calls, 'healthy store did not own exactly one transaction' );
}

function calendar_save_test_noop() {
	$database = calendar_save_reset();
	$response = calendar_save_update( calendar_save_sessions() );
	calendar_save_assert( $response instanceof WP_REST_Response, 'no-op save failed' );
	calendar_save_assert( 'Parent' === calendar_save_event( 1 )['title'], 'no-op save changed parent content' );
	calendar_save_assert( ! in_array( 'activity:1', $GLOBALS['calendar_save_effects'], true ), 'no-op schedule unexpectedly refreshed activity' );
	calendar_save_assert( array( 'START', 'COMMIT' ) === $database->control_calls, 'no-op did not commit its verified transaction' );
}

function calendar_save_test_quiet_policy() {
    calendar_save_reset();
    $GLOBALS['wpdb']->tables['wp_iarf_cal_events'][0]['status'] = 'pending';
    $response = calendar_save_update( calendar_save_sessions(), array(
        'status' => 'approved',
        'notification_policy' => array( 'announcements' => 'suppress', 'reminders' => 'inherit' ),
    ) );
    calendar_save_assert( $response instanceof WP_REST_Response, 'Quiet multisession save failed.' );
    calendar_save_assert( 'approved' === calendar_save_event( 1 )['status'], 'Quiet multisession save lost the approved event.' );
    calendar_save_assert( ! in_array( 'activity:1', $GLOBALS['calendar_save_effects'], true ), 'Quiet multisession save announced the event.' );
}

function calendar_save_test_failure_matrix() {
	$cases = array(
		'parent' => array( 'parent', calendar_save_sessions(), array( 'title' => 'Parent attempted' ) ),
		'child' => array( 'child', calendar_save_sessions( array( array( 'title' => 'First attempted' ) ) ), array( 'title' => 'Parent attempted', 'highlighted' => true ) ),
		'insert' => array( 'insert', array( calendar_save_sessions()[0], array( 'title' => 'New', 'start_date' => '2026-10-08 09:00:00' ) ), array( 'title' => 'Parent attempted' ) ),
		'tag' => array( 'tag_link', calendar_save_sessions(), array( 'title' => 'Parent attempted', 'tags' => array( 'new-tag' ) ) ),
		'notification' => array( 'notification_delete', array( calendar_save_sessions()[0] ), array( 'title' => 'Parent attempted', 'tags' => array( 'new-tag' ) ) ),
	);
	foreach ( $cases as $name => $case ) {
		list( $failure, $sessions, $extra ) = $case;
		$database = calendar_save_reset( $failure );
		if ( 'child' === $name ) {
			$database->tables['wp_iarf_cal_events'][3]['highlighted'] = 1;
		}
		$before = serialize( $database->tables );
		$response = calendar_save_update( $sessions, $extra );
		$data = calendar_save_error_data( $response );
		calendar_save_assert( is_wp_error( $response ) && 503 === ( $data['status'] ?? null ) && false === ( $data['committed'] ?? null ), $name . ' failure did not report a verified rollback' );
		calendar_save_assert( in_array( $failure, $database->triggered_failures, true ), $name . ' case did not trigger its intended database failure' );
		calendar_save_assert( $before === serialize( $database->tables ), $name . ' failure did not restore all Calendar rows and relationships' );
		calendar_save_assert( empty( $GLOBALS['calendar_save_effects'] ), $name . ' failure emitted post-commit effects' );
		calendar_save_assert( false === $database->in_transaction, $name . ' failure left the owned transaction open' );
	}
}

function calendar_save_test_invalid_inputs() {
	$cases = array(
		'duplicate' => array( array( calendar_save_sessions()[0], calendar_save_sessions()[0] ), array() ),
		'negative' => array( array( array( 'id' => -11, 'title' => 'Bad', 'start_date' => '2026-10-06 09:00:00' ) ), array() ),
		'shape' => array( array( array( 'id' => 11, 'title' => array( 'bad' ), 'start_date' => '2026-10-06 09:00:00' ) ), array() ),
		'start_shape' => array( array( array( 'id' => 11, 'title' => 'Bad date shape', 'start_date' => array( 'bad' ) ) ), array() ),
		'end_shape' => array( array( array( 'id' => 11, 'title' => 'Bad end shape', 'start_date' => '2026-10-06 09:00:00', 'end_date' => array( 'bad' ) ) ), array() ),
	);
	foreach ( $cases as $name => $case ) {
		$database = calendar_save_reset();
		list( $sessions, $extra ) = $case;
		$response = calendar_save_update( $sessions, $extra );
		$data = calendar_save_error_data( $response );
		calendar_save_assert( is_wp_error( $response ) && 400 === ( $data['status'] ?? null ) && false === ( $data['committed'] ?? null ), $name . ' input did not return a 400 error' );
		calendar_save_assert( empty( $database->write_log ) && empty( $database->control_calls ), $name . ' input wrote or took transaction control before validation' );
		calendar_save_assert( empty( $GLOBALS['calendar_save_effects'] ), $name . ' input emitted effects' );
	}

	$database = calendar_save_reset();
	$database->tables['wp_iarf_cal_events'][3]['highlighted'] = 1;
	$response = calendar_save_update(
		array( array( 'id' => 11, 'title' => 'First', 'start_date' => 'not a valid date' ) ),
		array( 'highlighted' => true )
	);
	calendar_save_assert( is_wp_error( $response ) && 400 === ( calendar_save_error_data( $response )['status'] ?? null ), 'date conversion failure did not return the existing date error' );
	calendar_save_assert( 1 === (int) calendar_save_event( 99 )['highlighted'], 'invalid highlighted request cleared another event before validation' );
	calendar_save_assert( empty( $database->write_log ) && empty( $database->control_calls ), 'invalid highlighted request performed a pre-transaction write' );
}

function calendar_save_test_conflicts() {
	$database = calendar_save_reset();
	$response = calendar_save_update( array( array( 'id' => 99, 'title' => 'Foreign', 'start_date' => '2026-10-06 09:00:00' ) ) );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && 409 === ( $data['status'] ?? null ) && false === ( $data['committed'] ?? null ), 'foreign positive session ID was not rejected as a conflict' );
	calendar_save_assert( empty( $database->write_log ) && empty( $GLOBALS['calendar_save_effects'] ), 'foreign session conflict wrote rows or emitted effects' );

	foreach ( array( 'source_revision', 'working_group_id' ) as $changed_field ) {
		$database = calendar_save_reset();
		$database->source_mutation_after_first_read = true;
		$database->snapshot_mutation_field = $changed_field;
		$response = calendar_save_update( calendar_save_sessions() );
		$data = calendar_save_error_data( $response );
		calendar_save_assert( is_wp_error( $response ) && 409 === ( $data['status'] ?? null ) && false === ( $data['committed'] ?? null ), $changed_field . ' snapshot change between authorization and lock was not detected' );
		calendar_save_assert( empty( $GLOBALS['calendar_save_effects'] ), $changed_field . ' snapshot conflict emitted post-commit effects' );
	}
}

function calendar_save_test_refusals() {
	$database = calendar_save_reset();
	$database->in_transaction = true;
	$database->transaction_marker = 'caller-owned';
	$response = calendar_save_update( calendar_save_sessions() );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && 503 === ( $data['status'] ?? null ) && false === ( $data['committed'] ?? null ), 'borrowed transaction was not refused' );
	calendar_save_assert( true === $database->in_transaction && 'caller-owned' === $database->transaction_marker && empty( $database->control_calls ), 'borrowed transaction ownership was taken over' );
	calendar_save_assert( empty( $database->write_log ) && empty( $GLOBALS['calendar_save_effects'] ), 'borrowed transaction refusal wrote or emitted effects' );

	$database = calendar_save_reset();
	$database->autocommit = 0;
	$response = calendar_save_update( calendar_save_sessions() );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && 503 === ( $data['status'] ?? null ) && array_key_exists( 'committed', $data ) && null === $data['committed'] && false === ( $data['retryable'] ?? true ), 'autocommit-off state was not refused as unknown' );
	calendar_save_assert( empty( $database->write_log ) && empty( $database->control_calls ), 'autocommit-off refusal wrote or took control' );

	$database = calendar_save_reset();
	$database->engine_overrides['wp_iarf_cal_events'] = 'MyISAM';
	$response = calendar_save_update( calendar_save_sessions() );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && 503 === ( $data['status'] ?? null ) && false === ( $data['committed'] ?? null ), 'nontransactional Calendar table was not refused' );
	calendar_save_assert( empty( $database->write_log ) && empty( $database->control_calls ), 'non-InnoDB refusal wrote or started a transaction' );
}

function calendar_save_test_transaction_failures() {
	$database = calendar_save_reset( 'begin' );
	$response = calendar_save_update( calendar_save_sessions(), array( 'title' => 'Attempt' ) );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && 503 === ( $data['status'] ?? null ) && false === ( $data['committed'] ?? null ), 'begin failure did not report a known noncommit' );
	calendar_save_assert( in_array( 'begin', $database->triggered_failures, true ), 'begin failure injection did not fire' );
	calendar_save_assert( empty( $database->write_log ) && empty( $GLOBALS['calendar_save_effects'] ), 'begin failure wrote or emitted effects' );

	$database = calendar_save_reset( 'commit_active' );
	$before = serialize( $database->tables );
	$response = calendar_save_update( calendar_save_sessions(), array( 'title' => 'Attempt' ) );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && 503 === ( $data['status'] ?? null ) && false === ( $data['committed'] ?? null ), 'active commit failure did not verify rollback' );
	calendar_save_assert( in_array( 'commit_active', $database->triggered_failures, true ), 'active commit failure injection did not fire' );
	calendar_save_assert( $before === serialize( $database->tables ) && false === $database->in_transaction, 'commit failure did not restore state and idle connection' );
	calendar_save_assert( empty( $GLOBALS['calendar_save_effects'] ), 'failed commit emitted post-commit effects' );

	$database = calendar_save_reset( 'commit_ambiguous' );
	$response = calendar_save_update( calendar_save_sessions(), array( 'title' => 'Committed but unknown' ) );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && 503 === ( $data['status'] ?? null ) && array_key_exists( 'committed', $data ) && null === $data['committed'] && false === ( $data['retryable'] ?? true ), 'ambiguous commit was misreported as known' );
	calendar_save_assert( in_array( 'commit_ambiguous', $database->triggered_failures, true ), 'ambiguous commit injection did not fire' );
	calendar_save_assert( 'Committed but unknown' === calendar_save_event( 1 )['title'] && empty( $GLOBALS['calendar_save_effects'] ), 'ambiguous completion emitted effects or lost adapter commit evidence' );

	$database = calendar_save_reset( 'child' );
	$database->fail_rollback = true;
	$response = calendar_save_update( calendar_save_sessions( array( array( 'title' => 'Attempt' ) ) ), array( 'title' => 'Attempt' ) );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && 503 === ( $data['status'] ?? null ) && array_key_exists( 'committed', $data ) && null === $data['committed'] && false === ( $data['retryable'] ?? true ), 'failed rollback did not report unknown completion' );
	calendar_save_assert( in_array( 'rollback', $database->triggered_failures, true ), 'rollback failure injection did not fire' );
	calendar_save_assert( empty( $GLOBALS['calendar_save_effects'] ), 'failed rollback emitted post-commit effects' );
}

function calendar_save_test_postcommit_failures() {
	$database = calendar_save_reset();
	$GLOBALS['calendar_save_projection_failure'] = 'shadow';
	$response = calendar_save_update( calendar_save_sessions(), array( 'title' => 'Committed' ) );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && 503 === ( $data['status'] ?? null ) && true === ( $data['committed'] ?? null ) && false === ( $data['retryable'] ?? true ), 'projection failure was not reported as committed' );
	calendar_save_assert( 'Committed' === calendar_save_event( 1 )['title'], 'projection failure rolled back committed Calendar rows' );
	calendar_save_assert( 'cache' === $GLOBALS['calendar_save_effects'][0] && false === in_array( 'hook:1:updated', $GLOBALS['calendar_save_effects'], true ), 'projection failure did not bump cache first or continued success hooks' );

	$database = calendar_save_reset();
	$GLOBALS['calendar_save_activity_failure'] = true;
	$response = calendar_save_update( calendar_save_sessions( array( array( 'start_date' => '2026-10-06 09:30:00' ) ) ) );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && true === ( $data['committed'] ?? null ), 'activity failure was not reported as committed' );
	calendar_save_assert( '2026-10-06 09:30:00' === calendar_save_event( 11 )['start_date'] && ! in_array( 'response', $GLOBALS['calendar_save_effects'], true ), 'activity failure returned success or lost committed rows' );

	$database = calendar_save_reset();
	$GLOBALS['calendar_save_response_failure'] = true;
	$response = calendar_save_update( calendar_save_sessions( array( array( 'start_date' => '2026-10-06 09:30:00' ) ) ) );
	$data = calendar_save_error_data( $response );
	calendar_save_assert( is_wp_error( $response ) && true === ( $data['committed'] ?? null ), 'response failure was not reported as committed' );
	calendar_save_assert( '2026-10-06 09:30:00' === calendar_save_event( 11 )['start_date'], 'response failure lost committed rows' );
}

function calendar_save_test_highlight_transfer() {
	$database = calendar_save_reset();
	$database->tables['wp_iarf_cal_events'][3]['highlighted'] = 1;
	$response = calendar_save_update( calendar_save_sessions(), array( 'highlighted' => true ) );
	calendar_save_assert( $response instanceof WP_REST_Response, 'healthy highlight transfer failed' );
	calendar_save_assert( 1 === (int) calendar_save_event( 1 )['highlighted'] && 0 === (int) calendar_save_event( 99 )['highlighted'], 'highlight transfer did not clear the other row and set the requested parent' );
	calendar_save_assert( ! in_array( 'hook:99:updated', $GLOBALS['calendar_save_effects'], true ), 'unhighlighting another event emitted a new event hook' );
	calendar_save_assert( array( 'START', 'COMMIT' ) === $database->control_calls, 'highlight transfer did not share the store transaction' );
}

/** Every date of the event carries the group's reminder rule, also when a save does not send it. */
function calendar_save_test_group_reminder_rule() {
	$database = calendar_save_reset();
	$database->tables['wp_iarf_cal_events'][0]['group_reminder_choice'] = '1440';
	$database->tables['wp_iarf_cal_events'][0]['group_reminder_by_admin'] = 1;
	$GLOBALS['calendar_save_scheduled'] = array();
	$response = calendar_save_update( calendar_save_sessions() );
	calendar_save_assert( $response instanceof WP_REST_Response, 'A save without the rule failed.' );
	foreach ( array( 1, 11, 12 ) as $id ) {
		$event = calendar_save_event( $id );
		calendar_save_assert( '1440' === (string) $event['group_reminder_choice'] && 1 === (int) $event['group_reminder_by_admin'], 'Date ' . $id . ' lost the group rule.' );
	}
	calendar_save_assert( array( 'iarf_cal_refresh_reminder_window' ) === $GLOBALS['calendar_save_scheduled'], 'A save of several dates must queue their reminders.' );
}

class IARF_LMS_Access_Policy {
    public static function can_manage_course_id( $course_id, $user_id ) { return 301 === (int) $course_id && 31 === (int) $user_id; }
}

function calendar_save_test_identity() {
    $database = calendar_save_reset();
    foreach ( [ 0, 1, 2 ] as $index ) {
        $database->tables['wp_iarf_cal_events'][$index]['source_type'] = 'iarf_lms';
        $database->tables['wp_iarf_cal_events'][$index]['source_id'] = 301;
        $database->tables['wp_iarf_cal_events'][$index]['source_sub_id'] = 14;
    }
    $sessions = calendar_save_sessions( [ [ 'source_sub_id' => 15 ], [ 'source_sub_id' => 16 ] ] );
    $source = [ 'source_sync' => true, 'source_type' => 'iarf_lms', 'source_id' => 301, 'source_sub_id' => 14 ];
    $request = calendar_save_request( array_reverse( $sessions ), $source );
    $bound = IARF_LMS_Publication_Notification_Policy::bind_request( $request, [ 'announcements' => 'suppress', 'reminders' => 'inherit' ] );
    calendar_save_assert( ! is_wp_error( $bound ), 'Could not bind internal request.' );
    try { $response = calendar_save_controller()->update_item( $request ); }
    finally { IARF_LMS_Publication_Notification_Policy::unbind_request( $request ); }
    calendar_save_assert( $response instanceof WP_REST_Response, 'Bound occurrence update failed.' );
    calendar_save_assert( 15 === calendar_save_event( 11 )['source_sub_id'] && 16 === calendar_save_event( 12 )['source_sub_id'], 'Internal occurrence IDs were not persisted against retained rows.' );
    calendar_save_assert( 14 === calendar_save_event( 1 )['source_sub_id'] && 301 === calendar_save_event( 11 )['source_id'] && 'iarf_lms' === calendar_save_event( 11 )['source_type'], 'Child request changed parent/course ownership.' );
    calendar_save_assert( ! in_array( 'activity:1', $GLOBALS['calendar_save_effects'], true ), 'Quiet identity adoption announced the series.' );
    $response = calendar_save_update( calendar_save_sessions( [ [ 'source_sub_id' => 900, 'source_id' => 999, 'source_type' => 'forged' ], [ 'source_sub_id' => 901 ] ] ) );
    calendar_save_assert( $response instanceof WP_REST_Response && 15 === calendar_save_event( 11 )['source_sub_id'] && 16 === calendar_save_event( 12 )['source_sub_id'], 'Unbound caller forged or erased occurrence bindings.' );
    $request = calendar_save_request( calendar_save_sessions( [ [ 'source_sub_id' => -1 ], [ 'source_sub_id' => 16 ] ] ), $source );
    IARF_LMS_Publication_Notification_Policy::bind_request( $request, [ 'announcements' => 'suppress', 'reminders' => 'inherit' ] );
    $before = serialize( $database->tables );
    $write_count = count( $database->write_log );
    try { $response = calendar_save_controller()->update_item( $request ); }
    finally { IARF_LMS_Publication_Notification_Policy::unbind_request( $request ); }
    calendar_save_assert( is_wp_error( $response ) && $before === serialize( $database->tables ) && $write_count === count( $database->write_log ), 'Invalid internal source identity wrote rows.' );
    $schema = calendar_save_controller()->get_public_item_schema();
    calendar_save_assert( empty( $schema['properties']['sessions']['readonly'] ) && empty( $schema['properties']['sessions']['items']['properties']['id']['readonly'] ), 'Writable sessions/IDs remain read-only in REST schema.' );
}

function calendar_save_test_identity_create() {
    foreach ( [ true, false ] as $bound ) {
        $database = calendar_save_reset();
        $request = calendar_save_request( [
            [ 'title' => 'First', 'start_date' => '2099-01-01 09:00:00', 'end_date' => '2099-01-01 10:00:00', 'source_sub_id' => 15 ],
            [ 'title' => 'Second', 'start_date' => '2099-01-02 09:00:00', 'end_date' => '2099-01-02 10:00:00', 'source_sub_id' => 16 ],
        ], [ 'id' => 0, '_minimal' => true, 'title' => 'New parent', 'description' => 'Description', 'category_id' => 7, 'organiser_type' => 'other', 'location_type' => 'online', 'bypass_requirements' => true, 'source_sync' => true, 'source_type' => 'iarf_lms', 'source_id' => 301, 'source_sub_id' => 14, 'notification_policy' => [ 'announcements' => 'suppress', 'reminders' => 'suppress' ] ] );
        unset( $request['id'] );
        if ( $bound ) IARF_LMS_Publication_Notification_Policy::bind_request( $request, [ 'announcements' => 'suppress', 'reminders' => 'suppress' ] );
        try { $response = calendar_save_controller()->create_item( $request ); }
        finally { if ( $bound ) IARF_LMS_Publication_Notification_Policy::unbind_request( $request ); }
        calendar_save_assert( $response instanceof WP_REST_Response && 201 === $response->status, 'Grouped create failed.' );
        $parent_id = $response->data['id'];
        $children = array_values( array_filter( calendar_save_table( 'events' ), static function ( $row ) use ( $parent_id ) { return (int) $row['parent_id'] === (int) $parent_id; } ) );
        calendar_save_assert( 2 === count( $children ) && ( $bound ? [ 15, 16 ] : [ 14, 14 ] ) === array_column( $children, 'source_sub_id' ), 'Create did not gate nested source identity on its exact trusted request.' );
        calendar_save_assert( [ 301, 301 ] === array_column( $children, 'source_id' ) && [ 'iarf_lms', 'iarf_lms' ] === array_column( $children, 'source_type' ), 'Create lost parent/course ownership.' );
        calendar_save_assert( ! in_array( 'activity:' . $parent_id, $GLOBALS['calendar_save_effects'], true ) && 1 === count( calendar_save_table( 'notifications' ) ), 'Quiet create produced surprise notification work.' );
    }
}

function calendar_save_test_reminder_reschedule() {
    foreach ( [ 'metadata', 'future', 'past', 'failure' ] as $case ) {
        $database = calendar_save_reset( 'failure' === $case ? 'notification_update' : '' );
        $database->tables['wp_iarf_cal_notifications'] = [
            [ 'id' => 80, 'event_id' => 11, 'email' => 'one@example.test', 'user_id' => 10, 'token' => 'existing-token', 'type' => 'individual', 'remind_before' => 60, 'status' => 'pending', 'notify_at' => '2026-10-06 08:00:00' ],
            [ 'id' => 81, 'event_id' => 11, 'email' => 'two@example.test', 'remind_before' => 30, 'status' => 'sent', 'notify_at' => '2026-10-06 08:30:00' ],
            [ 'id' => 82, 'event_id' => 12, 'email' => 'other@example.test', 'remind_before' => 60, 'status' => 'pending', 'notify_at' => '2026-10-07 08:00:00' ],
            [ 'id' => 83, 'event_id' => 11, 'email' => 'cancelled@example.test', 'remind_before' => 60, 'status' => 'cancelled', 'notify_at' => '2026-10-06 08:00:00' ],
        ];
        $before = $database->tables;
        $new_start = 'past' === $case ? '2001-01-01 09:00:00' : '2099-01-01 09:00:00';
        $change = 'metadata' === $case ? [ 'title' => 'Renamed' ] : [ 'start_date' => $new_start, 'end_date' => str_replace( '09:00', '10:00', $new_start ) ];
        $response = calendar_save_update( array_reverse( calendar_save_sessions( [ $change ] ) ) );
        if ( 'failure' === $case ) {
            calendar_save_assert( is_wp_error( $response ) && false === ( calendar_save_error_data( $response )['committed'] ?? null ), 'Reminder failure did not report rollback.' );
            calendar_save_assert( $before === $database->tables && [] === $GLOBALS['calendar_save_effects'] && in_array( 'notification_update', $database->triggered_failures, true ), 'Reminder failure did not restore event/reminder/tag state.' );
            continue;
        }
        calendar_save_assert( $response instanceof WP_REST_Response, $case . ' reminder fixture failed to save.' );
        $after = $database->tables['wp_iarf_cal_notifications'];
        if ( 'metadata' === $case ) {
            calendar_save_assert( $before['wp_iarf_cal_notifications'] === $after, 'Metadata/reorder touched reminder rows.' );
        } else {
            $expected = $before['wp_iarf_cal_notifications'][0];
            $expected['notify_at'] = str_replace( '09:00', '08:00', $new_start );
            $expected['status'] = 'past' === $case ? 'reschedule_expired' : 'pending';
            unset( $after[0]['updated_at'] ); // Synthetic adapter stamps all updates; production table has no updated_at.
            calendar_save_assert( $expected === $after[0], $case . ' reschedule lost recipient identity/lead or kept a stale reminder.' );
            calendar_save_assert( array_slice( $before['wp_iarf_cal_notifications'], 1 ) === array_slice( $after, 1 ), 'Reschedule changed sent/cancelled or other occurrence reminders.' );
        }
        calendar_save_assert( 11 === calendar_save_event( 11 )['id'] && 12 === calendar_save_event( 12 )['id'] && $before['wp_iarf_cal_event_tags'] === $database->tables['wp_iarf_cal_event_tags'], 'Reorder/reschedule replaced child rows or tags.' );
        calendar_save_assert( 4 === count( $after ), 'Reschedule created surprise reminders.' );
    }
}

function calendar_save_test_reminder_compensation() {
    $database = calendar_save_reset();
    $future = calendar_save_sessions( [ [ 'start_date' => '2099-01-01 09:00:00', 'end_date' => '2099-01-01 10:00:00' ] ] );
    $database->tables['wp_iarf_cal_events'][1]['start_date'] = $future[0]['start_date'];
    $database->tables['wp_iarf_cal_events'][1]['end_date'] = $future[0]['end_date'];
    $database->tables['wp_iarf_cal_notifications'] = [
        [ 'id' => 80, 'event_id' => 11, 'email' => 'one@example.test', 'user_id' => 10, 'token' => 'original-token', 'type' => 'individual', 'remind_before' => 60, 'status' => 'pending', 'notify_at' => '2099-01-01 08:00:00' ],
        [ 'id' => 81, 'event_id' => 11, 'email' => 'cancelled@example.test', 'user_id' => 11, 'token' => 'cancelled-token', 'type' => 'individual', 'remind_before' => 30, 'status' => 'cancelled', 'notify_at' => '2099-01-01 08:30:00' ],
        [ 'id' => 82, 'event_id' => 11, 'email' => 'sent@example.test', 'user_id' => 12, 'token' => 'sent-token', 'type' => 'individual', 'remind_before' => 15, 'status' => 'sent', 'notify_at' => '2099-01-01 08:45:00' ],
    ];
    $before = $database->tables['wp_iarf_cal_notifications'];
    $response = calendar_save_update( calendar_save_sessions( [ [ 'start_date' => '2001-01-01 09:00:00', 'end_date' => '2001-01-01 10:00:00' ] ] ) );
    calendar_save_assert( $response instanceof WP_REST_Response, 'Past candidate reschedule failed.' );
    $expired = calendar_save_table( 'notifications' );
    $expected_expired = array_merge( $before[0], [ 'notify_at' => '2001-01-01 08:00:00', 'status' => 'reschedule_expired' ] );
    unset( $expired[0]['updated_at'] );
    calendar_save_assert( $expected_expired === $expired[0], 'Past reschedule lost provenance, recipient, token or reminder lead.' );
    calendar_save_assert( array_slice( $before, 1 ) === array_slice( $expired, 1 ), 'Past reschedule touched user-cancelled or sent history.' );
    $response = calendar_save_update( $future );
    calendar_save_assert( $response instanceof WP_REST_Response, 'Original future schedule compensation failed.' );
    $restored = calendar_save_table( 'notifications' );
    unset( $restored[0]['updated_at'] );
    calendar_save_assert( $before === $restored, 'Future compensation did not restore the original pending reminder exactly or reactivated user-cancelled/sent history.' );
    $notification_writes = array_values( array_filter( $database->write_log, static function ( $write ) { return 'update' === $write[0] && 'wp_iarf_cal_notifications' === $write[1]; } ) );
    calendar_save_assert( 2 === count( $notification_writes ) && 'pending' === $notification_writes[0][2]['status'] && 'reschedule_expired' === $notification_writes[1][2]['status'], 'Reminder transitions did not compare-and-swap their observed prior statuses.' );
}

function calendar_save_baseline_witness( $case ) {
	calendar_save_assert( ! empty( getenv( 'IARF_CALENDAR_CONTROLLER_SOURCE' ) ) && ! empty( getenv( 'IARF_CALENDAR_DATABASE_SOURCE' ) ), 'baseline witness requires both source-root environment variables' );
	if ( 'healthy_parity' === $case || 'healthy' === $case ) {
		calendar_save_test_healthy( true );
		return;
	}
	if ( 'parent_failure' === $case ) {
		$database = calendar_save_reset( 'parent' );
		$response = calendar_save_update( calendar_save_sessions( array( array( 'title' => 'Changed child' ) ) ), array( 'title' => 'Changed parent' ) );
		calendar_save_assert( $response instanceof WP_REST_Response, 'legacy parent-failure witness unexpectedly returned an error' );
		calendar_save_assert( 'Parent' === calendar_save_event( 1 )['title'] && 'Changed child' === calendar_save_event( 11 )['title'], 'legacy parent failure did not demonstrate the partial write' );
		return;
	}
	if ( 'child_failure' === $case ) {
		$database = calendar_save_reset( 'child' );
		$response = calendar_save_update( calendar_save_sessions( array( array( 'title' => 'Changed child' ) ) ), array( 'title' => 'Changed parent' ) );
		calendar_save_assert( $response instanceof WP_REST_Response, 'legacy child-failure witness unexpectedly returned an error' );
		calendar_save_assert( 'Changed parent' === calendar_save_event( 1 )['title'] && 'First' === calendar_save_event( 11 )['title'], 'legacy child failure did not demonstrate the partial write' );
		return;
	}
	if ( 'highlight_invalid' === $case ) {
		$database = calendar_save_reset();
		$database->tables['wp_iarf_cal_events'][3]['highlighted'] = 1;
		$response = calendar_save_update(
			array( array( 'id' => 11, 'title' => 'First', 'start_date' => 'not a valid date' ) ),
			array( 'highlighted' => true )
		);
		calendar_save_assert( is_wp_error( $response ), 'legacy malformed-date witness did not fail validation' );
		calendar_save_assert( 0 === (int) calendar_save_event( 99 )['highlighted'] && ! empty( $database->write_log ), 'legacy invalid-highlight witness did not demonstrate the pre-validation write' );
		return;
	}
	throw new RuntimeException( 'Unknown baseline witness.' );
}

$case = getenv( 'IARF_CALENDAR_SAVE_CASE' );
$baseline_source = ! empty( getenv( 'IARF_CALENDAR_CONTROLLER_SOURCE' ) );
if ( false !== $case && '' !== $case ) {
	$case = str_replace( '-', '_', $case );
	if ( $baseline_source ) {
		calendar_save_baseline_witness( $case );
		echo 'Calendar multisession baseline witness passed: ' . $case . "\n";
		exit( 0 );
	}
	$selected_cases = array(
		'healthy' => 'calendar_save_test_healthy',
		'healthy_parity' => 'calendar_save_test_healthy',
		'no_op' => 'calendar_save_test_noop',
		'quiet_policy' => 'calendar_save_test_quiet_policy',
		'parent_failure' => 'calendar_save_test_failure_matrix',
		'child_failure' => 'calendar_save_test_failure_matrix',
		'highlight_invalid' => 'calendar_save_test_invalid_inputs',
		'invalid' => 'calendar_save_test_invalid_inputs',
		'conflict' => 'calendar_save_test_conflicts',
		'refusal' => 'calendar_save_test_refusals',
		'transaction_failure' => 'calendar_save_test_transaction_failures',
		'projection_failure' => 'calendar_save_test_postcommit_failures',
		'highlight_transfer' => 'calendar_save_test_highlight_transfer',
	);
	if ( ! isset( $selected_cases[ $case ] ) ) {
		throw new RuntimeException( 'Unknown Calendar save case: ' . $case );
	}
	call_user_func( $selected_cases[ $case ] );
	echo 'Calendar multisession save case passed: ' . $case . "\n";
	exit( 0 );
}

$cases = array(
	'identity_create' => 'calendar_save_test_identity_create',
	'identity' => 'calendar_save_test_identity',
	'reminder_reschedule' => 'calendar_save_test_reminder_reschedule',
	'group_reminder_rule' => 'calendar_save_test_group_reminder_rule',
	'reminder_compensation' => 'calendar_save_test_reminder_compensation',
	'healthy' => 'calendar_save_test_healthy',
	'no_op' => 'calendar_save_test_noop',
	'quiet_policy' => 'calendar_save_test_quiet_policy',
	'failure_matrix' => 'calendar_save_test_failure_matrix',
	'invalid_inputs' => 'calendar_save_test_invalid_inputs',
	'conflicts' => 'calendar_save_test_conflicts',
	'refusals' => 'calendar_save_test_refusals',
	'transaction_failures' => 'calendar_save_test_transaction_failures',
	'postcommit_failures' => 'calendar_save_test_postcommit_failures',
	'highlight_transfer' => 'calendar_save_test_highlight_transfer',
);
foreach ( $cases as $test ) {
	call_user_func( $test );
}
echo 'Calendar multisession save acceptance passed (' . count( $cases ) . " scenario groups).\n";
