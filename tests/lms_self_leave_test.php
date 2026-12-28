<?php

declare(strict_types=1);

// No site filter is registered in this harness, so each filter keeps its default value.
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_user_meta( $user_id, $key, $single ) {
	return $key === 'iarf_approval_status' ? ( $GLOBALS['self_leave_approval'][(int) $user_id] ?? 'approved' ) : '';
}
function get_current_user_id(): int { return (int) ( $GLOBALS['self_leave_current_user'] ?? 0 ); }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function rest_ensure_response( $value ) { return $value; }
function user_can( $user_id, $capability ): bool { return false; }
function get_avatar_url( $user_id ): string { return 'https://example.test/avatar/' . (int) $user_id; }
function do_action( $hook, ...$args ): void {
	$GLOBALS['self_leave_actions'][] = [ $hook, $args, $GLOBALS['wpdb']->transaction_open ];
}

final class IARF_LMS_Contributor_Service {
	public function get_for_course( $course_id ): array { return [ 'contributors' => [] ]; }
}

/** Stateful LMS database fake; unsupported SQL fails loudly. */
final class Self_Leave_DB {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public bool $transaction_open = false;
	public bool $fail_start = false;
	public bool $fail_commit = false;
	public string $update_fault = '';
	public int $next_id = 700;
	public array $courses = [];
	public array $enrollments = [];
	public array $sql = [];
	public int $status_updates = 0;
	private ?array $snapshot = null;

	public function add_course( int $course_id, string $status = 'published', int $max_enrollment = 0, int $manager_id = 0 ): void {
		$this->courses[$course_id] = (object) [
			'id' => $course_id,
			'status' => $status,
			'published_revision_id' => 'draft' === $status ? 0 : 1,
			'max_enrollment' => $max_enrollment,
			'manager_user_id' => $manager_id,
		];
	}

	public function add_enrollment( array $row ): void {
		$this->enrollments[(int) $row['course_id']][(int) $row['user_id']] = $row;
		$this->next_id = max( $this->next_id, (int) $row['id'] + 1 );
	}

	public function prepare( $query, ...$args ): string {
		if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
		foreach ( $args as $value ) {
			$replacement = is_int( $value ) || is_float( $value ) ? (string) $value : "'" . addslashes( (string) $value ) . "'";
			$query = preg_replace_callback( '/%[ds]/', static fn() => $replacement, $query, 1 );
		}
		return $query;
	}

	public function query( $query ) {
		$query = trim( (string) $query );
		$this->sql[] = $query;
		$this->last_error = '';
		if ( 'START TRANSACTION' === $query ) {
			if ( $this->fail_start ) return false;
			$this->snapshot = unserialize( serialize( $this->enrollments ) );
			$this->transaction_open = true;
			return 0;
		}
		if ( 'COMMIT' === $query ) {
			if ( $this->fail_commit ) return false;
			$this->transaction_open = false;
			$this->snapshot = null;
			return 0;
		}
		if ( 'ROLLBACK' === $query ) {
			if ( null !== $this->snapshot ) $this->enrollments = $this->snapshot;
			$this->transaction_open = false;
			$this->snapshot = null;
			return 0;
		}
		throw new RuntimeException( 'Unsupported database control: ' . $query );
	}

	public function get_row( $query ) {
		$query = trim( (string) $query );
		$this->sql[] = $query;
		$this->last_error = '';
		if ( preg_match( '/SELECT \* FROM wp_iarf_lms_courses WHERE id = (\d+)/', $query, $matches ) ) {
			$course = $this->courses[(int) $matches[1]] ?? null;
			return $course ? clone $course : null;
		}
		if ( preg_match( '/SELECT \* FROM wp_iarf_lms_enrollment WHERE user_id = (\d+) AND course_id = (\d+)/', $query, $matches ) ) {
			$row = $this->enrollments[(int) $matches[2]][(int) $matches[1]] ?? null;
			return $row ? (object) $row : null;
		}
		if ( preg_match( '/SELECT manager_user_id FROM wp_iarf_lms_courses WHERE id = (\d+)/', $query, $matches ) ) {
			$course = $this->courses[(int) $matches[1]] ?? null;
			return $course ? (object) [ 'manager_user_id' => $course->manager_user_id ] : null;
		}
		throw new RuntimeException( 'Unsupported row query: ' . $query );
	}

	public function get_var( $query ) {
		$query = trim( (string) $query );
		$this->sql[] = $query;
		$this->last_error = '';
		if ( preg_match( '/SELECT COUNT\(\*\) FROM wp_iarf_lms_enrollment WHERE course_id = (\d+) AND status IN/', $query, $matches ) ) {
			$rows = $this->enrollments[(int) $matches[1]] ?? [];
			return count( array_filter( $rows, static fn( $row ) => in_array( $row['status'], [ 'active', 'completed' ], true ) ) );
		}
		if ( str_starts_with( $query, 'SHOW TABLES' ) ) return null;
		throw new RuntimeException( 'Unsupported scalar query: ' . $query );
	}

	public function insert( $table, array $data, $format = null ) {
		if ( 'wp_iarf_lms_enrollment' !== $table || ! $this->transaction_open ) throw new RuntimeException( 'Unsupported enrollment insert.' );
		$this->last_error = '';
		if ( isset( $this->enrollments[(int) $data['course_id']][(int) $data['user_id']] ) ) return false;
		$data['id'] = $this->next_id++;
		$data['date_enrolled'] = '2026-10-23 11:00:00';
		$this->add_enrollment( $data );
		return 1;
	}

	public function update( $table, array $data, array $where, $format = null, $where_format = null ) {
		if ( 'wp_iarf_lms_enrollment' !== $table || array_keys( $data ) !== [ 'status' ] || ! isset( $where['id'] ) || ! $this->transaction_open ) {
			throw new RuntimeException( 'Only transactional status-only enrollment updates are supported.' );
		}
		++$this->status_updates;
		$this->last_error = '';
		if ( 'false' === $this->update_fault ) return false;
		foreach ( $this->enrollments as &$rows ) {
			foreach ( $rows as &$row ) {
				if ( (int) $row['id'] !== (int) $where['id'] ) continue;
				$row['status'] = $data['status'];
				if ( 'diagnostic' === $this->update_fault ) $this->last_error = 'Injected write diagnostic.';
				unset( $row, $rows );
				return 1;
			}
			unset( $row );
		}
		unset( $rows );
		return 0;
	}

	public function get_results( $query ) {
		$query = trim( (string) $query );
		$this->sql[] = $query;
		$this->last_error = '';
		if ( ! str_contains( $query, 'FROM wp_iarf_lms_enrollment e' ) ) throw new RuntimeException( 'Unsupported result query: ' . $query );
		preg_match( '/WHERE e\.course_id = (\d+)/', $query, $course_match );
		$course_id = (int) ( $course_match[1] ?? 0 );
		$historical_only = str_contains( $query, "AND e.status IN ('active','completed')" );
		$rows = [];
		foreach ( $this->enrollments[$course_id] ?? [] as $row ) {
			if ( $historical_only && ! in_array( $row['status'], [ 'active', 'completed' ], true ) ) continue;
			$rows[] = (object) ( $row + [ 'user_name' => 'Member ' . $row['user_id'], 'user_email' => 'member' . $row['user_id'] . '@example.test', 'user_nicename' => 'member-' . $row['user_id'] ] );
		}
		return $rows;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-enrollment-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

function self_leave_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Self-leave test failed: {$message}\n" );
		exit( 1 );
	}
	$GLOBALS['self_leave_assertions'] = (int) ( $GLOBALS['self_leave_assertions'] ?? 0 ) + 1;
}

function self_leave_error( $result, string $code, int $status, string $label ): void {
	self_leave_assert( is_wp_error( $result ), $label . ' returns WP_Error' );
	self_leave_assert( $result->get_error_code() === $code, $label . ' uses finite code ' . $code );
	self_leave_assert( (int) ( $result->get_error_data()['status'] ?? 0 ) === $status, $label . ' exposes HTTP ' . $status );
}

function self_leave_row( int $user_id, string $status, int $course_id = 71, int $id = 501 ): array {
	return [
		'id' => $id,
		'user_id' => $user_id,
		'course_id' => $course_id,
		'status' => $status,
		'date_enrolled' => '2024-04-05 06:07:08',
		'progress' => '[12,18]',
		'learning_record' => 'record-preserved',
		'certificate_id' => 901,
	];
}

final class Self_Leave_Request implements ArrayAccess {
	public function __construct( private array $params ) {}
	public function offsetExists( mixed $offset ): bool { return array_key_exists( $offset, $this->params ); }
	public function offsetGet( mixed $offset ): mixed { return $this->params[$offset] ?? null; }
	public function offsetSet( mixed $offset, mixed $value ): void { $this->params[$offset] = $value; }
	public function offsetUnset( mixed $offset ): void { unset( $this->params[$offset] ); }
}

$wpdb = new Self_Leave_DB();
$GLOBALS['wpdb'] = $wpdb;
$wpdb->add_course( 71, 'published', 3 );
$GLOBALS['self_leave_actions'] = [];
$service = new IARF_LMS_Enrollment_Service();

foreach ( [ 'active' => 'withdrawn', 'completed' => 'withdrawn_completed' ] as $before_status => $leave_status ) {
	$row = self_leave_row( 7, $before_status );
	$wpdb->add_enrollment( $row );
	$locks_before = count( array_filter( $wpdb->sql, static fn( $sql ) => str_contains( $sql, 'FOR UPDATE' ) ) );
	$result = $service->leave_user( 71, 7 );
	self_leave_assert( $result === [ 'success' => true, 'status' => $leave_status ], $before_status . ' leaves to the matching voluntary status' );
	$expected = $row;
	$expected['status'] = $leave_status;
	self_leave_assert( $wpdb->enrollments[71][7] === $expected, $before_status . ' leave changes only status and preserves learning data' );
	$lock_queries = array_values( array_filter( $wpdb->sql, static fn( $sql ) => str_contains( $sql, 'FOR UPDATE' ) ) );
	self_leave_assert( count( $lock_queries ) === $locks_before + 2, $before_status . ' leave locks course and enrollment rows' );
	self_leave_assert( str_contains( $lock_queries[$locks_before], 'wp_iarf_lms_courses' ) && str_contains( $lock_queries[$locks_before + 1], 'wp_iarf_lms_enrollment' ), $before_status . ' locks course before enrollment' );
	$update_count = $wpdb->status_updates;
	$repeat = $service->leave_user( 71, 7 );
	self_leave_assert( $repeat === [ 'success' => true, 'status' => $leave_status ], $leave_status . ' repeated leave is idempotent' );
	self_leave_assert( $wpdb->status_updates === $update_count, $leave_status . ' repeated leave does not write' );
	$wpdb->enrollments[71] = [];
}

foreach ( [ 'pending', 'dropped' ] as $blocked_status ) {
	$row = self_leave_row( 7, $blocked_status );
	$wpdb->add_enrollment( $row );
	$updates_before = $wpdb->status_updates;
	$result = $service->leave_user( 71, 7 );
	self_leave_error( $result, 'pending' === $blocked_status ? 'enrollment_pending' : 'enrollment_removed', 403, $blocked_status . ' leave' );
	self_leave_assert( $wpdb->enrollments[71][7] === $row && $wpdb->status_updates === $updates_before, $blocked_status . ' leave leaves the row unchanged' );
	$wpdb->enrollments[71] = [];
}

self_leave_error( $service->leave_user( 71, 7 ), 'not_enrolled', 404, 'absent enrollment leave' );
self_leave_error( $service->leave_user( 999, 7 ), 'not_found', 404, 'missing course leave' );
self_leave_error( $service->leave_user( 0, 7 ), 'invalid_enrollment', 400, 'invalid course leave' );
self_leave_assert( ! $wpdb->transaction_open, 'ordinary leave error paths close their transaction' );
$wpdb->fail_start = true;
self_leave_error( $service->leave_user( 71, 7 ), 'enrollment_unavailable', 503, 'leave transaction start failure' );
self_leave_assert( ! $wpdb->transaction_open, 'a failed transaction start does not leave an open transaction' );
$wpdb->fail_start = false;
self_leave_assert( strlen( 'withdrawn_completed' ) === 19, 'completed voluntary status fits the existing varchar(20)' );

foreach ( [ 'withdrawn' => 'active', 'withdrawn_completed' => 'completed' ] as $withdrawn_status => $restored_status ) {
	$row = self_leave_row( 7, $withdrawn_status );
	$row['id'] = 520 + count( $GLOBALS['self_leave_actions'] );
	$wpdb->add_enrollment( $row );
	$result = $service->enroll_user( 71, 7 );
	self_leave_assert( is_array( $result ) && ( $result['status'] ?? '' ) === $restored_status, $withdrawn_status . ' rejoin restores its original participating state' );
	$expected = $row;
	$expected['status'] = $restored_status;
	self_leave_assert( $wpdb->enrollments[71][7] === $expected, $withdrawn_status . ' rejoin preserves enrollment identity/date/progress/certificate data' );
	$last_action = end( $GLOBALS['self_leave_actions'] );
	self_leave_assert( $last_action[0] === 'iarf_lms_user_enrolled' && $last_action[2] === false, $withdrawn_status . ' rejoin hook fires only after commit' );
	$wpdb->enrollments[71] = [];
}

foreach ( [ 'active', 'completed' ] as $participating_status ) {
	$row = self_leave_row( 7, $participating_status );
	$wpdb->add_enrollment( $row );
	$updates_before = $wpdb->status_updates;
	$actions_before = count( $GLOBALS['self_leave_actions'] );
	$result = $service->enroll_user( 71, 7 );
	self_leave_assert( is_array( $result ) && $result['status'] === $participating_status, $participating_status . ' enroll remains idempotent' );
	self_leave_assert( $wpdb->status_updates === $updates_before && count( $GLOBALS['self_leave_actions'] ) === $actions_before, $participating_status . ' idempotent enroll does not write or notify' );
	$wpdb->enrollments[71] = [];
}

$pending_row = self_leave_row( 7, 'pending' );
$wpdb->add_enrollment( $pending_row );
$pending_response = $service->enroll_user( 71, 7 );
self_leave_assert( is_array( $pending_response ) && $pending_response['status'] === 'pending', 'existing pending enrollment is reported but not activated' );
self_leave_assert( $wpdb->enrollments[71][7] === $pending_row, 'pending enrollment row is unchanged by self-enroll' );
$wpdb->enrollments[71] = [];
$dropped_row = self_leave_row( 7, 'dropped' );
$wpdb->add_enrollment( $dropped_row );
$dropped_response = $service->enroll_user( 71, 7 );
self_leave_error( $dropped_response, 'enrollment_removed', 403, 'staff-dropped self-enroll' );
self_leave_assert( $wpdb->enrollments[71][7] === $dropped_row, 'staff-dropped enrollment cannot self-reactivate' );
$wpdb->enrollments[71] = [];

$capacity_row = self_leave_row( 7, 'withdrawn' );
$capacity_row['id'] = 531;
$wpdb->add_enrollment( $capacity_row );
$wpdb->add_enrollment( self_leave_row( 9, 'active', 71, 532 ) );
$wpdb->courses[71]->max_enrollment = 1;
$full = $service->enroll_user( 71, 7 );
self_leave_error( $full, 'course_full', 409, 'full-course voluntary rejoin' );
self_leave_assert( $wpdb->enrollments[71][7] === $capacity_row && ! $wpdb->transaction_open, 'full-course rejoin rolls back without changing the withdrawn row' );
$wpdb->enrollments[71] = [];
$wpdb->courses[71]->max_enrollment = 3;

$wpdb->add_enrollment( self_leave_row( 7, 'withdrawn' ) );
$GLOBALS['self_leave_approval'][7] = 'pending';
$updates_before = $wpdb->status_updates;
$pending_member_rejoin = $service->enroll_user( 71, 7 );
self_leave_error( $pending_member_rejoin, 'account_pending', 403, 'unapproved voluntary rejoin' );
self_leave_assert( $wpdb->enrollments[71][7]['status'] === 'withdrawn' && $wpdb->status_updates === $updates_before, 'unapproved account cannot reactivate its voluntary leave' );
$GLOBALS['self_leave_approval'][7] = 'approved';
$wpdb->courses[71]->status = 'draft';
$unpublished_rejoin = $service->enroll_user( 71, 7 );
self_leave_error( $unpublished_rejoin, 'not_enrollable', 403, 'unpublished voluntary rejoin' );
self_leave_assert( $wpdb->enrollments[71][7]['status'] === 'withdrawn', 'unpublished course cannot reactivate a voluntary leave' );
$wpdb->courses[71]->status = 'published';
$wpdb->courses[71]->published_revision_id = 1;
$wpdb->enrollments[71] = [];

$wpdb->add_enrollment( self_leave_row( 7, 'withdrawn' ) );
$wpdb->update_fault = 'diagnostic';
$failed_rejoin_write = $service->enroll_user( 71, 7 );
self_leave_error( $failed_rejoin_write, 'enrollment_failed', 500, 'rejoin write diagnostic' );
self_leave_assert( $wpdb->enrollments[71][7]['status'] === 'withdrawn' && ! $wpdb->transaction_open, 'rejoin write diagnostic rolls back the status change' );
$wpdb->update_fault = '';
$wpdb->enrollments[71] = [];

$wpdb->add_enrollment( self_leave_row( 7, 'withdrawn' ) );
$wpdb->fail_commit = true;
$actions_before = count( $GLOBALS['self_leave_actions'] );
$failed_rejoin = $service->enroll_user( 71, 7 );
self_leave_error( $failed_rejoin, 'enrollment_failed', 500, 'rejoin commit failure' );
self_leave_assert( $wpdb->enrollments[71][7]['status'] === 'withdrawn' && ! $wpdb->transaction_open, 'failed rejoin commit restores the original row and closes the transaction' );
self_leave_assert( count( $GLOBALS['self_leave_actions'] ) === $actions_before, 'failed rejoin commit does not fire the enrollment hook' );
$wpdb->fail_commit = false;
$wpdb->enrollments[71] = [];

$wpdb->add_enrollment( self_leave_row( 7, 'active' ) );
$wpdb->fail_commit = true;
$failed_leave = $service->leave_user( 71, 7 );
self_leave_error( $failed_leave, 'enrollment_failed', 500, 'leave commit failure' );
self_leave_assert( $wpdb->enrollments[71][7]['status'] === 'active' && ! $wpdb->transaction_open, 'failed leave commit restores the original status and closes the transaction' );
$wpdb->fail_commit = false;
$wpdb->update_fault = 'false';
$failed_write = $service->leave_user( 71, 7 );
self_leave_error( $failed_write, 'enrollment_failed', 500, 'leave write failure' );
self_leave_assert( $wpdb->enrollments[71][7]['status'] === 'active' && ! $wpdb->transaction_open, 'failed leave write rolls back cleanly' );
$wpdb->update_fault = '';
$wpdb->enrollments[71] = [];

$wpdb->add_enrollment( self_leave_row( 7, 'active', 71, 541 ) );
$wpdb->add_enrollment( self_leave_row( 9, 'completed', 71, 542 ) );
$wpdb->add_enrollment( self_leave_row( 10, 'withdrawn', 71, 543 ) );
$wpdb->add_enrollment( self_leave_row( 11, 'pending', 71, 544 ) );
$wpdb->add_enrollment( self_leave_row( 12, 'dropped', 71, 545 ) );
$wpdb->add_enrollment( self_leave_row( 13, 'withdrawn_completed', 71, 546 ) );
$wpdb->courses[71]->manager_user_id = 0;
$nonstaff_roster = $service->get_enrollments( 71, 7, false );
self_leave_assert( count( $nonstaff_roster ) === 2, 'legacy nonstaff roster exposes only active and completed rows' );
self_leave_assert( ! isset( $nonstaff_roster[0]->status ) && ! isset( $nonstaff_roster[1]->status ), 'legacy nonstaff roster retains status redaction' );
$staff_roster = $service->get_enrollments( 71, 99, true );
self_leave_assert( count( $staff_roster ) === 6, 'staff roster retains historical withdrawn, pending and dropped rows' );
self_leave_assert( in_array( 'withdrawn', array_map( static fn( $row ) => $row->status, $staff_roster ), true ) && in_array( 'withdrawn_completed', array_map( static fn( $row ) => $row->status, $staff_roster ), true ), 'staff roster includes both voluntary withdrawal states' );
self_leave_assert( str_contains( implode( "\n", $wpdb->sql ), "AND e.status IN ('active','completed')" ), 'nonstaff roster query carries its active/completed-only predicate' );
$learning_query_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-query-service.php' );
$routes_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
self_leave_assert( str_contains( $learning_query_source, "[ 'active', 'pending', 'completed', 'dropped', 'withdrawn', 'withdrawn_completed' ]" ), 'participant query accepts both voluntary history filters' );
self_leave_assert( str_contains( $routes_source, "'enum' => [ 'active', 'pending', 'completed', 'dropped', 'withdrawn', 'withdrawn_completed' ]" ), 'participant REST schema exposes both voluntary history filters' );
$wpdb->enrollments[71] = [];

final class Self_Leave_Controller_Request implements ArrayAccess {
	public function __construct( private array $params ) {}
	public function offsetExists( mixed $offset ): bool { return array_key_exists( $offset, $this->params ); }
	public function offsetGet( mixed $offset ): mixed { return $this->params[$offset] ?? null; }
	public function offsetSet( mixed $offset, mixed $value ): void { $this->params[$offset] = $value; }
	public function offsetUnset( mixed $offset ): void { unset( $this->params[$offset] ); }
}

$wpdb->add_enrollment( self_leave_row( 7, 'active', 71, 551 ) );
$wpdb->add_enrollment( self_leave_row( 9, 'active', 71, 552 ) );
$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
$service_property = new ReflectionProperty( IARF_LMS_API_Controller::class, 'enrollment_service' );
$service_property->setAccessible( true );
$service_property->setValue( $controller, $service );
$GLOBALS['self_leave_current_user'] = 7;
$controller_response = $controller->leave_user( new Self_Leave_Controller_Request( [ 'id' => 71, 'user_id' => 9 ] ) );
self_leave_assert( $controller_response === [ 'success' => true, 'status' => 'withdrawn' ], 'controller leaves the current actor even when the body contains another user_id' );
self_leave_assert( $wpdb->enrollments[71][7]['status'] === 'withdrawn' && $wpdb->enrollments[71][9]['status'] === 'active', 'forged user_id cannot mutate another participant row' );
$GLOBALS['self_leave_current_user'] = 0;
$before_anonymous_leave = $wpdb->status_updates;
$anonymous_response = $controller->leave_user( new Self_Leave_Controller_Request( [ 'id' => 71, 'user_id' => 9 ] ) );
self_leave_error( $anonymous_response, 'login_required', 401, 'anonymous controller leave' );
self_leave_assert( $wpdb->status_updates === $before_anonymous_leave && $wpdb->enrollments[71][9]['status'] === 'active', 'anonymous controller request performs no mutation' );

echo 'LMS self-leave service/controller tests passed: ' . (int) ( $GLOBALS['self_leave_assertions'] ?? 0 ) . " assertions.\n";
