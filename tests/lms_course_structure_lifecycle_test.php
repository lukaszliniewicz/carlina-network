<?php
/**
 * Lifecycle transaction admission for course texts (P2 contract 5.1):
 * mutate_page needs its tables; delete, request_publication and
 * treat the two page tables as an independent
 * optional set (absent: admitted as before; present: InnoDB), outside the
 * staff/learning check, and report it through structure_schema_ready().
 *
 *   php ../tests/lms_course_structure_lifecycle_test.php     (from frontend/)
 */

declare(strict_types=1);

define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require __DIR__ . '/lms_course_lifecycle_transaction_test.php';

$checks = 0;
function structure_tx_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function structure_tx_db( array $page_engines, array $options = array() ): IARF_Course_Lifecycle_Transaction_Test_DB {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( $options );
	foreach ( $page_engines as $suffix => $engine ) {
		$db->engines[ 'wp_' . $suffix ] = $engine;
	}
	return $db;
}
function structure_tx_started( IARF_Course_Lifecycle_Transaction_Test_DB $db ): bool {
	return in_array( 'START TRANSACTION', $db->query_names( 'query' ), true );
}
$both = array( 'iarf_lms_pages' => 'InnoDB', 'iarf_lms_page_versions' => 'InnoDB' );

// mutate_page: exactly its footprint, and refused without the text table.
$db          = structure_tx_db( $both );
$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
structure_tx_check( true === $transaction->start( 'mutate_page' ), 'mutate_page was not admitted with its tables' );
structure_tx_check( array( 'wp_iarf_lms_courses', 'wp_iarf_lms_syllabus', 'wp_iarf_lms_pages', 'wp_iarf_lms_page_translations' ) === $db->admission_queries[0]['bindings'], 'mutate_page footprint differs' );
structure_tx_check( false === $transaction->learning_schema_ready(), 'mutate_page reported the learning schema' );
structure_tx_check( true === $transaction->rollback(), 'mutate_page rollback failed' );
foreach ( array( array(), array( 'iarf_lms_pages' => 'MyISAM', 'iarf_lms_page_versions' => 'InnoDB' ) ) as $engines ) {
	$db    = structure_tx_db( $engines );
	$error = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( 'mutate_page' );
	structure_tx_check( is_wp_error( $error ) && 'course_transaction_schema_unavailable' === $error->get_error_code() && 503 === $error->get_error_data()['status'], 'mutate_page was admitted without an InnoDB page table' );
	structure_tx_check( ! structure_tx_started( $db ), 'mutate_page started after a schema refusal' );
}
// The translation table is optional for mutate_page: absent is a version-1
// site, present must be InnoDB because the same write may delete its rows.
$db = structure_tx_db( $both + array( 'iarf_lms_page_translations' => 'InnoDB' ) );
structure_tx_check( true === ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( 'mutate_page' ) && in_array( 'wp_iarf_lms_page_translations', $db->admission_queries[0]['bindings'], true ), 'mutate_page did not admit a present InnoDB translation table' );
$db    = structure_tx_db( $both + array( 'iarf_lms_page_translations' => 'MyISAM' ) );
$error = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( 'mutate_page' );
structure_tx_check( is_wp_error( $error ) && 'course_transaction_schema_unavailable' === $error->get_error_code(), 'mutate_page admitted a non-InnoDB translation table' );
$db    = structure_tx_db( $both, array( 'start_result' => false ) );
$error = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( 'mutate_page' );
structure_tx_check( is_wp_error( $error ) && 'page_transaction_failed' === $error->get_error_code() && 'Could not start the course text transaction.' === $error->get_error_message(), 'mutate_page start error differs' );

// The optional set for delete and request_publication: the page pair
// and the section trio are independent sets admitted after the required footprint.
$sections_all = array( 'iarf_lms_sections' => 'InnoDB', 'iarf_lms_unit_settings' => 'InnoDB', 'iarf_lms_section_translations' => 'InnoDB' );
foreach ( array( 'delete', 'request_publication' ) as $operation ) {
	$cases = array(
		'absent'             => array( array(), true, false, false ),
		'both InnoDB'        => array( $both, true, true, false ),
		'one absent'         => array( array( 'iarf_lms_pages' => 'InnoDB' ), true, false, false ),
		'pages MyISAM'       => array( array( 'iarf_lms_pages' => 'MyISAM', 'iarf_lms_page_versions' => 'InnoDB' ), false, false, false ),
		'versions MyISAM'    => array( array( 'iarf_lms_page_versions' => 'MyISAM' ), false, false, false ),
		'sections InnoDB'    => array( array(), true, false, true, $sections_all ),
		'sections MyISAM'    => array( array(), false, false, false, array( 'iarf_lms_unit_settings' => 'MyISAM' ) + $sections_all ),
		'everything InnoDB'  => array( $both, true, true, true, $sections_all ),
	);
	foreach ( $cases as $label => list( $engines, $admitted, $ready, $sections_ready ) ) {
		if ( isset( $cases[ $label ][4] ) ) $engines = $engines + $cases[ $label ][4];
		$db          = structure_tx_db( $engines );
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
		$result      = $transaction->start( $operation );
		$bindings    = $db->admission_queries[0]['bindings'] ?? array();
		structure_tx_check( array( 'wp_iarf_lms_pages', 'wp_iarf_lms_page_versions', 'wp_iarf_lms_sections', 'wp_iarf_lms_unit_settings', 'wp_iarf_lms_section_translations' ) === array_slice( $bindings, -5 ), "{$operation} ({$label}) did not census the page and section tables" );
		if ( $admitted ) {
			structure_tx_check( true === $result, "{$operation} ({$label}) was refused" );
			structure_tx_check( $ready === $transaction->structure_schema_ready(), "{$operation} ({$label}) structure_schema_ready differs" );
			structure_tx_check( $sections_ready === $transaction->sections_schema_ready(), "{$operation} ({$label}) sections_schema_ready differs" );
			structure_tx_check( true === $transaction->rollback(), "{$operation} ({$label}) rollback failed" );
		} else {
			structure_tx_check( is_wp_error( $result ) && 'course_transaction_schema_unavailable' === $result->get_error_code(), "{$operation} ({$label}) admitted a non-InnoDB page or section table" );
			structure_tx_check( false === $transaction->structure_schema_ready() && false === $transaction->sections_schema_ready() && ! structure_tx_started( $db ), "{$operation} ({$label}) started or reported ready after refusal" );
		}
	}
}

// mutate_structure needs the five structure tables; mutate_section_translation
// needs its three (sections, headings and the course). Both answer 503 before
// the migration, like a text write.
$structure_footprint = array( 'iarf_lms_courses', 'iarf_lms_syllabus', 'iarf_lms_sections', 'iarf_lms_unit_settings', 'iarf_lms_section_translations' );
$db          = structure_tx_db( $both + $sections_all );
$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
structure_tx_check( true === $transaction->start( 'mutate_structure' ) && array_map( static fn( $table ) => 'wp_' . $table, $structure_footprint ) === $db->admission_queries[0]['bindings'], 'mutate_structure footprint differs' );
structure_tx_check( true === $transaction->sections_schema_ready() && false === $transaction->structure_schema_ready(), 'mutate_structure reported the text tables' );
structure_tx_check( true === $transaction->rollback(), 'mutate_structure rollback failed' );
foreach ( array( array(), array( 'iarf_lms_unit_settings' => 'MyISAM' ) + $sections_all ) as $engines ) {
	$db    = structure_tx_db( $both + $engines );
	$error = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( 'mutate_structure' );
	structure_tx_check( is_wp_error( $error ) && 'course_transaction_schema_unavailable' === $error->get_error_code(), 'mutate_structure was admitted without an InnoDB section table' );
	structure_tx_check( ! structure_tx_started( $db ), 'mutate_structure started after a schema refusal' );
}
$db = structure_tx_db( $both + $sections_all );
structure_tx_check( true === ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( 'mutate_section_translation' ) && array( 'wp_iarf_lms_courses', 'wp_iarf_lms_sections', 'wp_iarf_lms_section_translations' ) === $db->admission_queries[0]['bindings'], 'mutate_section_translation footprint differs' );
$db    = structure_tx_db( array() );
$error = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( 'mutate_section_translation' );
structure_tx_check( is_wp_error( $error ) && 'course_transaction_schema_unavailable' === $error->get_error_code(), 'mutate_section_translation was admitted without the section tables' );
$db    = structure_tx_db( $both + $sections_all, array( 'start_result' => false ) );
$error = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( 'mutate_structure' );
structure_tx_check( is_wp_error( $error ) && 'structure_transaction_failed' === $error->get_error_code() && 'Could not start the course section transaction.' === $error->get_error_message(), 'mutate_structure start error differs' );

// Independent of the staff/learning check, both ways.
$db          = structure_tx_db( $both, array( 'omit' => 'wp_iarf_lms_course_staff' ) );
$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
structure_tx_check( true === $transaction->start( 'delete' ) && false === $transaction->learning_schema_ready() && true === $transaction->structure_schema_ready(), 'page tables took part in the staff check (staff absent)' );
$transaction->rollback();
$db          = structure_tx_db( array() );
$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
structure_tx_check( true === $transaction->start( 'delete' ) && true === $transaction->learning_schema_ready() && false === $transaction->structure_schema_ready(), 'absent page tables failed the staff check (staff present)' );
$transaction->rollback();

// Other operations neither census nor report the page or section tables.
$db          = structure_tx_db( $both + $sections_all );
$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
structure_tx_check( true === $transaction->start( 'update_syllabus' ) && ! in_array( 'wp_iarf_lms_pages', $db->admission_queries[0]['bindings'], true ) && ! in_array( 'wp_iarf_lms_sections', $db->admission_queries[0]['bindings'], true ) && false === $transaction->structure_schema_ready() && false === $transaction->sections_schema_ready(), 'update_syllabus touched the page or section tables' );
$transaction->rollback();

echo "LMS course-structure lifecycle admission: {$checks} checks passed.\n";
