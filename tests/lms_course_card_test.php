<?php
/**
 * The course card: what a card read takes from a published snapshot, and when
 * that card is reused.
 *
 * A card read (fields=card) must show the same card fields as the default list
 * does for a reader who is not managing the course. A card is held per published
 * revision and format in the object cache; it is reused with a persistent cache
 * and rebuilt without one, never used when it was made by another format, and
 * never used for a course that is no longer published. Slug and the other live
 * row fields are read on every request.
 */

declare( strict_types=1 );

$root   = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network/';

require $root . '/tests/fixtures/lms-catalogue-sql-harness.php';
require $plugin . 'inc/lms/services/class-course-service.php';
catalogue_harness_boot();

function card_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

/** The list for one viewer, keyed by course id, with the query and byte cost of the read. */
function card_list( Catalogue_Harness_Database $db, int $viewer_id, array $options, string $scope = 'catalog' ): array {
	$queries = $db->queries;
	$bytes   = $db->bytes_read;
	$courses = ( new IARF_Course_Service() )->get_courses( $scope, $viewer_id, $options );
	$by_id   = array();
	foreach ( (array) $courses as $course ) {
		$by_id[ (int) $course->id ] = $course;
	}
	return array( $by_id, $db->queries - $queries, $db->bytes_read - $bytes );
}

/** The fields a card carries, as JSON so that a difference in type shows as a difference. */
function card_fields( object $course ): array {
	$fields = array(
		'title', 'description', 'type', 'access_mode', 'units_open', 'requires_enrollment', 'public_preview',
		'recording_plan', 'cover_mode', 'header_layout', 'header_image_fit', 'image_url', 'image_attachment_id',
		'image_thumbnail_path', 'image_position_x', 'image_position_y', 'catalogue_image_url',
		'catalogue_image_attachment_id', 'catalogue_image_thumbnail_path', 'catalogue_image_position_x',
		'catalogue_image_position_y', 'timezone', 'source_language', 'first_session_date', 'last_session_date',
		'next_session_date', 'next_session_id', 'next_session_title', 'next_session_duration_minutes',
		'upcoming_sessions', '_iarf_published_languages', '_iarf_published_localizations',
		'_iarf_published_syllabus', '_iarf_published_relationships',
	);
	$values = array();
	foreach ( $fields as $field ) {
		$values[ $field ] = json_encode( $course->{$field} ?? null );
	}
	return $values;
}

$db = new Catalogue_Harness_Database();
$GLOBALS['wpdb'] = $db;
catalogue_harness_seed_matrix( $db );
$p = $db->prefix;

// A visitor reads the two published courses; the card of each is what the list would take from its snapshot.
catalogue_harness_set_viewer( 0 );
catalogue_harness_new_request( false );
[ $default_list ] = card_list( $db, 0, array() );
[ $card_list ]    = card_list( $db, 0, array( 'fields' => 'card' ) );
card_assert( array( 12, 14 ) === array_keys( $default_list ) || array( 14, 12 ) === array_keys( $default_list ), 'the visitor sees the two published courses' );
card_assert( array_keys( $default_list ) === array_keys( $card_list ), 'a card read lists the same courses in the same order' );
$checks = 2;
foreach ( $default_list as $course_id => $course ) {
	$expected = card_fields( $course );
	$actual   = card_fields( $card_list[ $course_id ] );
	card_assert( $expected === $actual, "card fields of course {$course_id} match the default list" );
	++$checks;
	card_assert( array() === ( $card_list[ $course_id ]->_iarf_published_media_tracks ?? array() ), "a card carries no media tracks for course {$course_id}" );
	++$checks;
}

// The calendar reads the same sessions from the same card: a card read of the whole catalogue gives the same occurrences.
[ $default_calendar ] = card_list( $db, 0, array(), 'all' );
[ $card_calendar ]    = card_list( $db, 0, array( 'fields' => 'card' ), 'all' );
card_assert( array_keys( $default_calendar ) === array_keys( $card_calendar ), 'a card read of the calendar lists the same courses' );
foreach ( $default_calendar as $course_id => $course ) {
	card_assert(
		json_encode( $course->upcoming_occurrences ?? null ) === json_encode( $card_calendar[ $course_id ]->upcoming_occurrences ?? null ),
		"upcoming occurrences of course {$course_id} match the default list"
	);
	++$checks;
}
card_assert( ! empty( $default_calendar[12]->upcoming_occurrences ), 'the fixture course has an upcoming occurrence to compare' );
++$checks;

// A card read takes its cards from the cache. With a persistent cache a second request reads no snapshot.
$GLOBALS['catalogue_harness_cache'] = array();
catalogue_harness_new_request( true );
[ $first_list, $first_queries, $first_bytes ]   = card_list( $db, 0, array( 'fields' => 'card' ) );
card_assert( null !== IARF_LMS_Course_Card::cached( 1201 ) && null !== IARF_LMS_Course_Card::cached( 1401 ), 'the cards of the two published revisions are held after the first read' );
++$checks;
[ $second_list, $second_queries, $second_bytes ] = card_list( $db, 0, array( 'fields' => 'card' ) );
card_assert( $second_queries === $first_queries - 1, "a warm card read skips the snapshot query ({$first_queries} then {$second_queries})" );
card_assert( $second_bytes < $first_bytes, "a warm card read reads fewer bytes ({$first_bytes} then {$second_bytes})" );
card_assert( json_encode( $first_list ) === json_encode( $second_list ), 'a warm card read shows what a cold one shows' );
$checks += 3;

// Without a persistent cache each request starts empty and reads the snapshots again.
catalogue_harness_new_request( false );
[ , $cold_queries, $cold_bytes ] = card_list( $db, 0, array( 'fields' => 'card' ) );
card_assert( $cold_queries === $first_queries && $cold_bytes === $first_bytes, 'without a persistent cache each card read costs what a cold one does' );
++$checks;

// A card made by an older format is not used, even when it sits under the current key.
catalogue_harness_new_request( true );
$GLOBALS['catalogue_harness_cache'][ IARF_LMS_Course_Card::CACHE_GROUP ][ IARF_LMS_Course_Card::cache_key( 1201 ) ] = array(
	'format'      => IARF_LMS_Course_Card::FORMAT - 1,
	'revision_id' => 1201,
	'card'        => array( 'course' => array( 'title' => 'Stale title from an older format' ) ),
);
[ $after_stale ] = card_list( $db, 0, array( 'fields' => 'card' ) );
card_assert( 'Colloquium open' === $after_stale[12]->title, 'a card of an older format is not shown' );
card_assert( IARF_LMS_Course_Card::FORMAT === (int) ( $GLOBALS['catalogue_harness_cache'][ IARF_LMS_Course_Card::CACHE_GROUP ][ IARF_LMS_Course_Card::cache_key( 1201 ) ]['format'] ), 'the older card is replaced by one of the current format' );
++$checks;
++$checks;

// A card made for another revision under the same key is not used either.
$GLOBALS['catalogue_harness_cache'][ IARF_LMS_Course_Card::CACHE_GROUP ][ IARF_LMS_Course_Card::cache_key( 1401 ) ] = array(
	'format'      => IARF_LMS_Course_Card::FORMAT,
	'revision_id' => 9999,
	'card'        => array( 'course' => array( 'title' => 'Card of another revision' ) ),
);
[ $after_mismatch ] = card_list( $db, 0, array( 'fields' => 'card' ) );
card_assert( 'Colloquium members' === $after_mismatch[14]->title, 'a card held for another revision is not shown' );
++$checks;

// A new publication creates a new revision: the list shows it, and the old card is left unused.
$db->seed( $p . 'iarf_lms_course_revisions', array(
	'id'               => 1202,
	'course_id'        => 12,
	'content_revision' => 2,
	'revision_state'   => 'published',
	'payload'          => catalogue_harness_payload( 12, array( 'title' => 'Colloquium open, second edition' ), array() ),
	'checksum'         => str_repeat( '1', 64 ),
	'created_at'       => '2026-12-20 10:00:00',
) );
$db->query( "UPDATE {$p}iarf_lms_courses SET published_revision_id = 1202, content_revision = 2 WHERE id = 12" );
catalogue_harness_new_request( true );
[ $after_publish ] = card_list( $db, 0, array( 'fields' => 'card' ) );
card_assert( 'Colloquium open, second edition' === $after_publish[12]->title, 'a new publication shows its own card' );
card_assert( null !== IARF_LMS_Course_Card::cached( 1202 ), 'the card of the new revision is held' );
++$checks;
++$checks;

// A course taken back is no longer published: it gets no card and is not listed.
$GLOBALS['catalogue_harness_cache'][ IARF_LMS_Course_Card::CACHE_GROUP ][ IARF_LMS_Course_Card::cache_key( 1301 ) ] = array(
	'format'      => IARF_LMS_Course_Card::FORMAT,
	'revision_id' => 1301,
	'card'        => array( 'course' => array( 'title' => 'Withdrawn course card' ) ),
);
[ $after_withdrawal ] = card_list( $db, 0, array( 'fields' => 'card' ) );
card_assert( ! isset( $after_withdrawal[13] ), 'a withdrawn course is not listed to a visitor, even with a card held' );
card_assert( ! isset( IARF_LMS_Course_Card::for_courses( array( (object) array( 'id' => 13, 'status' => 'draft', 'published_revision_id' => 1301 ) ) )[13] ), 'a draft gets no card, whatever is held for its revision' );
$checks += 2;

// Slug is read from the live row on every card read, not held in the card.
$db->query( "UPDATE {$p}iarf_lms_courses SET slug = 'renamed-course-12' WHERE id = 12" );
[ $after_rename ] = card_list( $db, 0, array( 'fields' => 'card' ) );
card_assert( 'renamed-course-12' === $after_rename[12]->slug, 'a card read shows the slug as it is on the row now' );
++$checks;

echo 'Course card tests passed (' . $checks . " checks).\n";
