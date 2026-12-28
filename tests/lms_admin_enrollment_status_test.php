<?php

declare(strict_types=1);

/**
 * Admin POST /courses/{id}/enrollments/{user_id} must never report success for a write that did not happen.
 *
 * $wpdb->update() returns 0 (not false) when no row matches, and 0 !== false reads
 * as success, so a bare UPDATE would answer so for a user with no enrollment row. The route
 * changes the status of an existing enrollment; it either does that or says why not.
 */

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $key ): string { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) ); }
function get_current_user_id(): int { return (int) ( $GLOBALS['admin_enrol_current_user'] ?? 0 ); }
function current_user_can( $capability ): bool { return 'manage_options' === $capability && ! empty( $GLOBALS['admin_enrol_is_admin'] ); }
function rest_ensure_response( $value ) { return $value; }
function do_action( $hook, ...$args ): void { $GLOBALS['admin_enrol_actions'][] = [ $hook, $args ]; }

/** Stateful enrollment table fake that answers like MySQL: update() is 0 for no match and for an unchanged value. */
final class Admin_Enrol_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public bool $transaction_open = false;
	public bool $fail_commit = false;
	public string $update_fault = '';
	public array $courses = [];
	public array $enrollments = [];
	public array $sql = [];
	public int $writes = 0;
	private ?array $snapshot = null;

	public function add_enrollment( array $row ): void {
		$this->enrollments[(int) $row['course_id']][(int) $row['user_id']] = $row;
	}

	public function prepare( $query, ...$args ): string {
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
			return $course ? (object) $course : null;
		}
		if ( preg_match( '/SELECT \* FROM wp_iarf_lms_enrollment WHERE user_id = (\d+) AND course_id = (\d+)/', $query, $matches ) ) {
			$row = $this->enrollments[(int) $matches[2]][(int) $matches[1]] ?? null;
			return $row ? (object) $row : null;
		}
		throw new RuntimeException( 'Unsupported row query: ' . $query );
	}

	public function update( $table, array $data, array $where, $format = null, $where_format = null ) {
		if ( 'wp_iarf_lms_enrollment' !== $table || array_keys( $data ) !== [ 'status' ] ) {
			throw new RuntimeException( 'Only status-only enrollment updates are supported.' );
		}
		++$this->writes;
		$this->last_error = '';
		if ( 'false' === $this->update_fault ) return false;
		foreach ( $this->enrollments as &$rows ) {
			foreach ( $rows as &$row ) {
				$matches = isset( $where['id'] )
					? (int) $row['id'] === (int) $where['id']
					: (int) $row['course_id'] === (int) ( $where['course_id'] ?? -1 ) && (int) $row['user_id'] === (int) ( $where['user_id'] ?? -1 );
				if ( ! $matches ) continue;
				$changed = $row['status'] !== $data['status'];
				$row['status'] = $data['status'];
				unset( $row, $rows );
				return $changed ? 1 : 0;
			}
			unset( $row );
		}
		unset( $rows );
		return 0;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-enrollment-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

function admin_enrol_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Admin enrollment status test failed: {$message}\n" );
		exit( 1 );
	}
	$GLOBALS['admin_enrol_assertions'] = (int) ( $GLOBALS['admin_enrol_assertions'] ?? 0 ) + 1;
}

function admin_enrol_error( $result, string $code, int $status, string $label ): void {
	admin_enrol_assert( is_wp_error( $result ), $label . ' returns WP_Error, got ' . json_encode( $result ) );
	admin_enrol_assert( $result->get_error_code() === $code, $label . ' uses finite code ' . $code . ', got ' . $result->get_error_code() );
	admin_enrol_assert( (int) ( $result->get_error_data()['status'] ?? 0 ) === $status, $label . ' exposes HTTP ' . $status );
}

function admin_enrol_row( int $user_id, string $status, int $course_id = 74, int $id = 801 ): array {
	return [
		'id' => $id,
		'user_id' => $user_id,
		'course_id' => $course_id,
		'status' => $status,
		'date_enrolled' => '2026-10-01 09:00:00',
		'progress' => '[3,5]',
		'learning_record' => 'record-preserved',
		'certificate_id' => 77,
	];
}

final class Admin_Enrol_Request implements ArrayAccess {
	public function __construct( private array $params, private array $body ) {}
	public function offsetExists( mixed $offset ): bool { return array_key_exists( $offset, $this->params ); }
	public function offsetGet( mixed $offset ): mixed { return $this->params[$offset] ?? null; }
	public function offsetSet( mixed $offset, mixed $value ): void { $this->params[$offset] = $value; }
	public function offsetUnset( mixed $offset ): void { unset( $this->params[$offset] ); }
	public function get_json_params(): array { return $this->body; }
}

$wpdb = new Admin_Enrol_DB();
$GLOBALS['wpdb'] = $wpdb;
$wpdb->courses[74] = [ 'id' => 74, 'status' => 'published', 'max_enrollment' => 0, 'manager_user_id' => 0 ];
$GLOBALS['admin_enrol_actions'] = [];
$GLOBALS['admin_enrol_current_user'] = 8;
$GLOBALS['admin_enrol_is_admin'] = true;

$service = new IARF_LMS_Enrollment_Service();
$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
$service_property = new ReflectionProperty( IARF_LMS_API_Controller::class, 'enrollment_service' );
$service_property->setAccessible( true );
$service_property->setValue( $controller, $service );

$post = static fn( int $course, int $user, array $body ) => $controller->update_enrollment( new Admin_Enrol_Request( [ 'id' => $course, 'user_id' => $user ], $body ) );

// A user with no enrollment in the course. No success, no row, and the reason is named.
$response = $post( 74, 501, [ 'status' => 'active' ] );
admin_enrol_error( $response, 'not_enrolled', 404, 'status change for a user with no enrollment' );
admin_enrol_assert( str_contains( $response->get_error_message(), 'enrol' ), 'the error says the user has no enrollment' );
admin_enrol_assert( ( $wpdb->enrollments[74][501] ?? null ) === null, 'no enrollment row appears for the unenrolled user' );
admin_enrol_assert( ! $wpdb->transaction_open, 'the refusal closes its transaction' );
admin_enrol_assert( $GLOBALS['admin_enrol_actions'] === [], 'a refused status change fires no enrollment hook' );

// Existing enrollment: the status changes and everything else on the row survives.
$wpdb->add_enrollment( admin_enrol_row( 1049, 'active' ) );
$expected = admin_enrol_row( 1049, 'completed' );
$response = $post( 74, 1049, [ 'status' => 'completed' ] );
admin_enrol_assert( is_array( $response ) && true === ( $response['success'] ?? null ) && 'completed' === ( $response['status'] ?? null ), 'a real status change reports success and the new status' );
admin_enrol_assert( $wpdb->enrollments[74][1049] === $expected, 'only the status changes; progress, record and certificate are preserved' );

// Repeating the same status is a true no-op: still success (it is already the requested state), no write.
$writes_before = $wpdb->writes;
$response = $post( 74, 1049, [ 'status' => 'completed' ] );
admin_enrol_assert( is_array( $response ) && true === ( $response['success'] ?? null ) && 'completed' === ( $response['status'] ?? null ), 'repeating the current status is idempotent success' );
admin_enrol_assert( $wpdb->writes === $writes_before, 'repeating the current status writes nothing' );

// Staff may reinstate a removed or withdrawn participant.
foreach ( [ 'dropped', 'withdrawn' ] as $old_status ) {
	$wpdb->enrollments[74] = [];
	$wpdb->add_enrollment( admin_enrol_row( 1049, $old_status ) );
	$response = $post( 74, 1049, [ 'status' => 'active' ] );
	admin_enrol_assert( is_array( $response ) && 'active' === ( $response['status'] ?? null ) && 'active' === $wpdb->enrollments[74][1049]['status'], 'staff can move ' . $old_status . ' to active' );
}

// Other participants and courses are untouched.
$wpdb->enrollments = [];
$wpdb->add_enrollment( admin_enrol_row( 1049, 'pending', 74, 811 ) );
$wpdb->add_enrollment( admin_enrol_row( 1050, 'pending', 74, 812 ) );
$wpdb->add_enrollment( admin_enrol_row( 1049, 'pending', 75, 813 ) );
$post( 74, 1049, [ 'status' => 'active' ] );
admin_enrol_assert( 'pending' === $wpdb->enrollments[74][1050]['status'] && 'pending' === $wpdb->enrollments[75][1049]['status'], 'the update touches only the named user in the named course' );

// Missing course, invalid status, unsafe ids.
admin_enrol_error( $post( 999, 1049, [ 'status' => 'active' ] ), 'not_found', 404, 'status change in a missing course' );
$writes_before = $wpdb->writes;
admin_enrol_error( $post( 74, 1049, [ 'status' => 'bogus' ] ), 'invalid_enrollment_status', 400, 'invalid status' );
admin_enrol_error( $post( 74, 1049, [] ), 'invalid_enrollment_status', 400, 'missing status' );
admin_enrol_error( $service->update_enrollment_status( 0, 1049, 'active' ), 'invalid_enrollment', 400, 'zero course id' );
admin_enrol_error( $service->update_enrollment_status( 74, 0, 'active' ), 'invalid_enrollment', 400, 'zero user id' );
admin_enrol_assert( $wpdb->writes === $writes_before && ! $wpdb->transaction_open, 'rejected requests write nothing' );

// A failed write or commit is an error, not success, and the row is left as it was.
$wpdb->enrollments = [];
$wpdb->add_enrollment( admin_enrol_row( 1049, 'active' ) );
$wpdb->update_fault = 'false';
admin_enrol_error( $post( 74, 1049, [ 'status' => 'dropped' ] ), 'enrollment_failed', 500, 'failed write' );
admin_enrol_assert( 'active' === $wpdb->enrollments[74][1049]['status'] && ! $wpdb->transaction_open, 'a failed write rolls back and closes the transaction' );
$wpdb->update_fault = '';
$wpdb->fail_commit = true;
admin_enrol_error( $post( 74, 1049, [ 'status' => 'dropped' ] ), 'enrollment_failed', 500, 'failed commit' );
admin_enrol_assert( 'active' === $wpdb->enrollments[74][1049]['status'] && ! $wpdb->transaction_open, 'a failed commit restores the row and closes the transaction' );
$wpdb->fail_commit = false;

// Non-staff stay out before anything is read or written.
$GLOBALS['admin_enrol_current_user'] = 1049;
$GLOBALS['admin_enrol_is_admin'] = false;
$denied_controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
$course_service_property = new ReflectionProperty( IARF_LMS_API_Controller::class, 'course_service' );
$course_service_property->setAccessible( true );
$course_service_property->setValue( $denied_controller, new class { public function get_course_record( $id ) { return null; } } );
$service_property->setValue( $denied_controller, $service );
$writes_before = $wpdb->writes;
admin_enrol_error( $denied_controller->update_enrollment( new Admin_Enrol_Request( [ 'id' => 74, 'user_id' => 1049 ], [ 'status' => 'completed' ] ) ), 'forbidden', 403, 'non-staff status change' );
admin_enrol_assert( $wpdb->writes === $writes_before && 'active' === $wpdb->enrollments[74][1049]['status'], 'non-staff request changes nothing' );

// The service keeps the boolean true that the rehearsal suites assert on success.
$GLOBALS['admin_enrol_current_user'] = 8;
admin_enrol_assert( true === $service->update_enrollment_status( 74, 1049, 'dropped' ), 'the service returns true for a real change' );
admin_enrol_assert( true === $service->update_enrollment_status( 74, 1049, 'dropped' ), 'the service returns true when the status already matches' );

echo 'LMS admin enrollment status tests passed: ' . (int) ( $GLOBALS['admin_enrol_assertions'] ?? 0 ) . " assertions.\n";
