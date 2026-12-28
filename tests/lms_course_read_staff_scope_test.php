<?php
/**
 * One course read asks the staff table once for its viewer, not once per check.
 *
 * The single-course read (GET /courses/{id}) runs inside the staff read scope the
 * list already uses. A member read of one course made 71 queries before the scope,
 * 32 of them the same staff relationship check and 32 the same table check; it now
 * makes 9.
 */

declare( strict_types=1 );

$root   = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network/';

require $root . '/tests/fixtures/lms-catalogue-sql-harness.php';
require $plugin . 'inc/lms/services/class-course-service.php';
require $plugin . 'inc/lms/api/class-lms-api-controller.php';
require $root . '/tests/fixtures/lms-course-card-answer-fixture.php';
catalogue_harness_boot();

function staff_scope_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

final class Staff_Scope_Request {
	/** @param array<string,string> $url */
	public function __construct( private array $url = array() ) {}

	public function get_param( $name ) {
		unset( $name );
		return null;
	}

	public function get_url_params() {
		return $this->url;
	}
}

$db = new Catalogue_Harness_Database();
$GLOBALS['wpdb'] = $db;
card_answer_seed( $db );
$controller = card_answer_controller();
$checks     = 0;

catalogue_harness_set_viewer( 40, false );
catalogue_harness_new_request( false );
$db->statements = array();
$before         = $db->queries;
$course         = $controller->get_course( new Staff_Scope_Request( array( 'id' => '101' ) ) );
$reads          = $db->queries - $before;
$statements     = (array) $db->statements;

staff_scope_assert( is_object( $course ) && 101 === (int) $course->id, 'the member reads course 101' );
++$checks;

$staff_checks = array_filter( $statements, static function ( $statement ) {
	return str_contains( $statement, 'iarf_lms_course_staff WHERE course_id' );
} );
staff_scope_assert( count( $staff_checks ) <= 1, 'the staff relationship of one course and viewer is read at most once (' . count( $staff_checks ) . ' reads)' );
++$checks;

$table_checks = array_filter( $statements, static function ( $statement ) {
	return str_contains( $statement, "SHOW TABLES LIKE 'wp_iarf_lms_course_staff'" );
} );
staff_scope_assert( count( $table_checks ) <= 1, 'the staff table is checked for existence at most once (' . count( $table_checks ) . ' checks)' );
++$checks;

staff_scope_assert( $reads <= 12, "a member's read of one course stays within 12 queries ({$reads})" );
++$checks;

echo 'Course read staff scope tests passed (' . $checks . " checks).\n";
