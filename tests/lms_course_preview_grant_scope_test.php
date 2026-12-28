<?php
/**
 * Preview grants are read once per request. While a read scope is open the
 * grant table is checked once and each course's active grant read once; outside
 * a scope, and after it closes, every read is made again.
 */

declare( strict_types=1 );

$root   = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network/';

require $root . '/tests/fixtures/lms-catalogue-sql-harness.php';
require $plugin . 'inc/lms/services/class-course-service.php';
require $plugin . 'inc/lms/api/class-lms-api-controller.php';
require $root . '/tests/fixtures/lms-course-card-answer-fixture.php';
catalogue_harness_boot();

function grant_scope_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

final class Grant_Scope_Request {
	/** @param array<string,string> $params */
	public function __construct( private array $params = array() ) {}

	public function get_param( $name ) {
		return $this->params[ $name ] ?? null;
	}

	public function get_url_params() {
		return array();
	}
}

/** @return int Statements that check the preview-grant table. */
$grant_checks = static function ( array $statements ): int {
	return count(
		array_filter(
			$statements,
			static function ( $statement ) {
				return str_contains( (string) $statement, 'iarf_lms_course_preview_grants' );
			}
		)
	);
};

$db = new Catalogue_Harness_Database();
$GLOBALS['wpdb'] = $db;
card_answer_seed( $db );
$controller = card_answer_controller();
$checks     = 0;

catalogue_harness_set_viewer( 40, false );
catalogue_harness_new_request( false );
$db->statements = array();
$controller->get_courses( new Grant_Scope_Request( array( 'fields' => 'card' ) ) );
$listed = $grant_checks( (array) $db->statements );
grant_scope_assert( $listed <= 1, "a member's list should check the grant table once, not once per course ({$listed} checks)" );
++$checks;

$repository = new IARF_LMS_Course_Preview_Grant_Repository();
$db->statements = array();
$repository->is_available();
$repository->is_available();
grant_scope_assert( 2 === $grant_checks( (array) $db->statements ), 'outside a read scope every availability check should go to the table' );
++$checks;

IARF_LMS_Course_Preview_Grant_Repository::begin_read_scope();
$db->statements = array();
$repository->is_available();
$repository->is_available();
IARF_LMS_Course_Preview_Grant_Repository::end_read_scope();
grant_scope_assert( 1 === $grant_checks( (array) $db->statements ), 'inside a read scope the availability check should be read once' );
++$checks;

$db->statements = array();
$repository->is_available();
grant_scope_assert( 1 === $grant_checks( (array) $db->statements ), 'once the scope closes, the availability check should go to the table again' );
++$checks;

echo 'Preview grant scope tests passed (' . $checks . " checks).\n";
