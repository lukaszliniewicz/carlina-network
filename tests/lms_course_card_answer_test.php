<?php
/**
 * GET /courses with fields=card: the catalogue's card answer.
 *
 * The default answer is unchanged: its hash is the one the committed code gives
 * on the same fixture. The card answer carries only the keys the catalogue and its
 * callers read, and for every course those keys hold what the default answer holds.
 */

declare( strict_types=1 );

$root   = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network/';

require $root . '/tests/fixtures/lms-catalogue-sql-harness.php';
require $plugin . 'inc/lms/services/class-course-service.php';
require $plugin . 'inc/lms/api/class-lms-api-controller.php';
require $root . '/tests/fixtures/lms-course-card-answer-fixture.php';
catalogue_harness_boot();

function card_answer_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

/** sha256 of the default answers on the fixture, from the committed code before the card answer was added. */
const CARD_ANSWER_DEFAULT_HASHES = array(
	'visitor'       => 'f497dfefe14a204e94d55629889f10839b0df0081155e596b77e08487b928064',
	'member'        => 'a767103d06e4d401898700d6b69f4be059d0ab458de70544aa967de9ee3574a4',
	'administrator' => '406be59eefb87e7830e554ecef5607d2cc999333181eae3c5103f4d2033f5189',
);

const CARD_ANSWER_VIEWERS = array(
	'visitor'       => array( 'id' => 0, 'admin' => false ),
	'member'        => array( 'id' => 40, 'admin' => false ),
	'administrator' => array( 'id' => 50, 'admin' => true ),
);

/** Courses by id, from a list answer. */
function card_answer_by_id( array $courses ): array {
	$by_id = array();
	foreach ( $courses as $course ) {
		$by_id[ (int) $course->id ] = $course;
	}
	return $by_id;
}

$db = new Catalogue_Harness_Database();
$GLOBALS['wpdb'] = $db;
card_answer_seed( $db );
$controller = card_answer_controller();
$checks     = 0;

foreach ( CARD_ANSWER_VIEWERS as $label => $viewer ) {
	catalogue_harness_set_viewer( $viewer['id'], $viewer['admin'] );

	catalogue_harness_new_request( false );
	$before          = $db->queries;
	$default         = $controller->get_courses( new Card_Answer_Request( array() ) );
	$default_queries = $db->queries - $before;
	$default_json    = json_encode( $default );
	card_answer_assert( CARD_ANSWER_DEFAULT_HASHES[ $label ] === hash( 'sha256', $default_json ), "the default answer for the {$label} is byte-for-byte unchanged" );
	++$checks;

	catalogue_harness_new_request( false );
	$before        = $db->queries;
	$card          = $controller->get_courses( new Card_Answer_Request( array( 'fields' => 'card' ) ) );
	$card_queries  = $db->queries - $before;
	card_answer_assert( $card_queries <= $default_queries, "the card answer for the {$label} costs no more queries than the default ({$card_queries} against {$default_queries})" );
	card_answer_assert( 23 === count( $card ), "the card answer for the {$label} lists the 23 courses" );
	$checks += 2;

	$default_by_id = card_answer_by_id( $default );
	foreach ( $card as $course ) {
		$fields = (array) $course;
		$extra  = array_diff( array_keys( $fields ), IARF_LMS_Course_Card::RESPONSE_FIELDS );
		card_answer_assert( array() === $extra, "the card of course {$course->id} carries only the catalogue's keys, not " . implode( ', ', $extra ) );
		$full = (array) $default_by_id[ (int) $course->id ];
		foreach ( $fields as $key => $value ) {
			if ( 'capabilities' === $key || 'feature_flags' === $key ) {
				$allowed = 'capabilities' === $key ? IARF_LMS_Course_Card::RESPONSE_CAPABILITIES : IARF_LMS_Course_Card::RESPONSE_FEATURE_FLAGS;
				card_answer_assert( array() === array_diff( array_keys( (array) $value ), $allowed ), "the {$key} of course {$course->id} carries only the keys the catalogue reads" );
				foreach ( (array) $value as $nested => $nested_value ) {
					card_answer_assert( json_encode( $nested_value ) === json_encode( $full[ $key ][ $nested ] ?? null ), "{$key}.{$nested} of course {$course->id} matches the default answer for the {$label}" );
				}
				continue;
			}
			card_answer_assert( json_encode( $value ) === json_encode( $full[ $key ] ?? null ), "{$key} of course {$course->id} matches the default answer for the {$label}" );
		}
		++$checks;
	}

	$card_bytes = strlen( json_encode( $card ) );
	if ( 'member' === $label ) {
		card_answer_assert( $card_bytes < 60000, "the member's card answer is under 60 KB ({$card_bytes} bytes)" );
		++$checks;
	}
	if ( 'administrator' === $label ) {
		card_answer_assert( $card_bytes < 120000, "the administrator's card answer is under 120 KB ({$card_bytes} bytes)" );
		++$checks;
	}
}

// Before the migration is applied the list answers without enrichment; a card answer still carries only the catalogue's keys.
catalogue_harness_set_viewer( 40, false );
$GLOBALS['catalogue_harness_options']['iarf_lms_localization_migration_pending'] = '1';
$pending = $controller->get_courses( new Card_Answer_Request( array( 'fields' => 'card' ) ) );
foreach ( $pending as $course ) {
	card_answer_assert( array() === array_diff( array_keys( (array) $course ), IARF_LMS_Course_Card::RESPONSE_FIELDS ), 'a card answer before the migration carries only the catalogue\'s keys' );
}
$GLOBALS['catalogue_harness_options']['iarf_lms_localization_migration_pending'] = '0';
++$checks;

// The route declares the argument and its one value.
$routes = file_get_contents( $plugin . 'inc/lms/api/routes.php' );
card_answer_assert( is_string( $routes ) && str_contains( $routes, "'fields' => [ 'type' => 'string', 'enum' => [ 'card' ] ]" ), 'the courses route declares the fields argument' );
++$checks;

// The catalogue's search reads these keys of each card (instructor and organiser names, contributors),
// so the card answer must keep them; the field walk above only compares keys the card already has.
foreach ( array( 'instructor', 'instructor_name_override', 'organisers', 'contributors' ) as $search_key ) {
	card_answer_assert( in_array( $search_key, IARF_LMS_Course_Card::RESPONSE_FIELDS, true ), "the card answer keeps {$search_key}, which the catalogue's search reads" );
	++$checks;
}

echo 'Course card answer tests passed (' . $checks . " checks).\n";
