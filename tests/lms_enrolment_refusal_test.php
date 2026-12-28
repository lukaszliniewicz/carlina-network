<?php
/**
 * A site's refusal of an enrolment is asked after the membership check and before any database access. A
 * refused enrolment returns the site's message and link; an allowed one carries on to the transaction.
 *
 *   php tests/lms_enrolment_refusal_test.php
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['iarf_test_filters']         = array();
$GLOBALS['iarf_test_approval_status'] = array( 8 => 'pending' );

function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
	$GLOBALS['iarf_test_filters'][ $hook ][] = $callback;
	return true;
}
function apply_filters( string $hook, $value, ...$args ) {
	foreach ( $GLOBALS['iarf_test_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
function get_user_meta( $user_id, $key, $single ) {
	if ( 'iarf_approval_status' !== $key ) return '';
	return $GLOBALS['iarf_test_approval_status'][ (int) $user_id ] ?? 'approved';
}

/** Records every statement the enrolment method sends. The transaction does not open, so nothing is written. */
final class Enrolment_Refusal_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $statements = array();

	public function prepare( $query, ...$args ) {
		return $query;
	}
	public function query( $sql ) {
		$this->statements[] = (string) $sql;
		return false;
	}
	public function get_row( $query, $output = null ) {
		$this->statements[] = (string) $query;
		return null;
	}
}
$GLOBALS['wpdb'] = new Enrolment_Refusal_DB();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-enrollment-service.php';

$checks = 0;
$check  = static function ( bool $condition, string $message ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
};

$service = new IARF_LMS_Enrollment_Service();

// 1. A site refuses: the message and the link come back, and nothing is read or written.
add_filter(
	'iarf_lms_may_enrol',
	static fn() => new WP_Error( 'paid', 'Enrolment in this course needs a membership.', array( 'status' => 403, 'link' => 'https://iarf.example/membership' ) )
);
$refused = $service->enroll_user( 41, 7 );
$check( is_wp_error( $refused ) && 'paid' === $refused->get_error_code(), 'a refusal from the site is returned as the enrolment answer' );
$check( 'Enrolment in this course needs a membership.' === $refused->get_error_message(), 'the site message reaches the member' );
$check( array() === $GLOBALS['wpdb']->statements, 'a refused enrolment reads and writes nothing' );

// 2. A site allows: the enrolment carries on to the transaction, which this stand-in refuses to open.
$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_lms_may_enrol', static fn() => true );
$allowed = $service->enroll_user( 41, 7 );
$check( is_wp_error( $allowed ) && 'enrollment_unavailable' === $allowed->get_error_code(), 'an allowed enrolment reaches the transaction' );
$check( array( 'START TRANSACTION' ) === $GLOBALS['wpdb']->statements, 'an allowed enrolment opens its transaction first' );

// 3. The membership check still comes first: a pending account is refused whatever the site says.
$GLOBALS['wpdb']->statements = array();
$pending = $service->enroll_user( 41, 8 );
$check( is_wp_error( $pending ) && 'account_pending' === $pending->get_error_code(), 'a pending account is refused by the membership check' );
$check( array() === $GLOBALS['wpdb']->statements, 'a pending account reads and writes nothing' );

// 4. A site that names no status refuses with 403, where WordPress would answer 500, and keeps its code, message and link.
$GLOBALS['iarf_test_filters'] = array();
add_filter(
	'iarf_lms_may_enrol',
	static fn() => new WP_Error( 'paid', 'Enrolment in this course needs a membership.', array( 'link' => 'https://iarf.example/membership' ) )
);
$refused = $service->enroll_user( 41, 7 );
$check(
	is_wp_error( $refused )
		&& 'paid' === $refused->get_error_code()
		&& 'Enrolment in this course needs a membership.' === $refused->get_error_message()
		&& array( 'status' => 403, 'link' => 'https://iarf.example/membership' ) === $refused->get_error_data(),
	'a refusal without a status answers 403 and keeps its code, message and link'
);

echo "LMS enrolment refusal: {$checks} checks passed.\n";
