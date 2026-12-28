<?php
/**
 * Progress and the learner's record follow the published version of a course.
 *
 * A session added in draft used to count as a required session, so it could
 * change a published course's progress and completion; the learner's record
 * also read the draft's titles and listed recordings of draft sessions. Both
 * now read the published version: a draft neither counts nor appears, every
 * published session is listed with the learner's progress on it, and each
 * recording carries the title of its session.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-repository.php';

/** The statements the progress helpers run: working rows (drafts included), the learner's completions, and the table probe. */
final class Progress_Fake_Wpdb {
	public $prefix = 'wp_';
	public $last_error = '';
	public $working_rows = [];
	public $completed_ids = [];
	public $version = null;
	public $writes = [];

	public function prepare( $query, ...$args ) {
		unset( $args );
		return $query;
	}

	public function get_var( $sql ) {
		if ( false !== strpos( $sql, 'published_revision_id' ) ) return $this->version;
		return false !== strpos( $sql, 'SHOW TABLES' ) ? 'wp_iarf_lms_learner_item_progress' : null;
	}

	public function query( $sql ) {
		unset( $sql ); // Making sure that the learner has a record at all.
		return 1;
	}

	public function get_row( $sql, $output = null ) {
		unset( $output );
		return false !== strpos( $sql, 'participant_rollups' ) ? [ 'completion_status' => 'completed', 'completion_decided_at' => '2026-12-01 10:00:00', 'last_activity_at' => '2026-12-01 10:00:00', 'active_learning_seconds' => 10 ] : null;
	}

	public function update( $table, $data, $where ) {
		unset( $where );
		$this->writes[] = [ $table, $data ];
		return 1;
	}

	public function get_results( $sql, $output = null ) {
		unset( $output );
		return false !== strpos( $sql, 'iarf_lms_syllabus' ) ? $this->working_rows : [];
	}

	public function get_col( $sql ) {
		unset( $sql );
		return $this->completed_ids;
	}
}

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

// The published version: two sessions, one of them with a repeated time slot. The working copy also holds a draft session.
IARF_LMS_Publication_Service::$snapshot = [
	'syllabus' => [
		[ 'id' => 1, 'parent_id' => 0, 'title' => 'Session A', 'sort_order' => 1 ],
		[ 'id' => 2, 'parent_id' => 0, 'title' => 'Session B', 'sort_order' => 2 ],
		[ 'id' => 5, 'parent_id' => 2, 'title' => 'Session B, 14 May', 'sort_order' => 1 ],
	],
	'learning_operations' => [],
];
$wpdb              = new Progress_Fake_Wpdb();
$wpdb->working_rows = [
	[ 'id' => 1, 'parent_id' => 0 ],
	[ 'id' => 2, 'parent_id' => 0 ],
	[ 'id' => 3, 'parent_id' => 0 ],
];
$GLOBALS['wpdb']   = $wpdb;
$repository        = new IARF_LMS_Learning_Repository();

$call = static function ( string $method, array $args ) use ( $repository ) {
	$reflection = new ReflectionMethod( $repository, $method );
	return $reflection->invokeArgs( $repository, $args );
};

// Progress counts sessions of the published version only.
$wpdb->completed_ids = [ 1 ];
$assert( [ 2, 1 ] === $call( 'session_progress_counts', [ 74, 7 ] ), 'Progress counts the published sessions: two required, one completed.' );
$wpdb->completed_ids = [ 5 ];
$assert( [ 2, 1 ] === $call( 'session_progress_counts', [ 74, 7 ] ), 'A time slot of a repeated session completes its session.' );
$wpdb->completed_ids = [ 3 ];
$assert( [ 2, 0 ] === $call( 'session_progress_counts', [ 74, 7 ] ), 'A draft session that the learner completed does not count.' );

// The learner's record lists every published session, with the progress on it, in published order.
$published = $call( 'published_syllabus_by_id', [ 74 ] );
$progress  = [
	[ 'id' => 11, 'enrollment_id' => 7, 'syllabus_id' => 1, 'status' => 'completed', 'progress_percent' => 100 ],
	[ 'id' => 12, 'enrollment_id' => 7, 'syllabus_id' => 3, 'status' => 'completed', 'progress_percent' => 100 ],
];
$items = $call( 'published_record_items', [ 7, $progress, $published ] );
$assert( [ 1, 2, 5 ] === array_map( static fn( $item ) => (int) $item['syllabus_id'], $items ), 'The record lists every published session and time slot, and no draft.' );
$assert( 'completed' === $items[0]['status'] && 'not_started' === $items[1]['status'] && 'Session A' === $items[0]['title'], 'Each published session carries its progress and its title.' );

// Each recording carries the title of its session; a draft's recording is left out.
$media = $call( 'published_record_media', [
	[
		[ 'syllabus_id' => 5, 'logical_media_key' => 'recording-may' ],
		[ 'syllabus_id' => 3, 'logical_media_key' => 'draft-recording' ],
		[ 'syllabus_id' => 0, 'logical_media_key' => 'course-video' ],
	],
	$published,
] );
$assert( [ 'recording-may', 'course-video' ] === array_column( $media, 'logical_media_key' ), 'A recording of a draft session is left out.' );
$assert( 'Session B' === $media[0]['session_title'] && '' === $media[1]['session_title'], 'Each recording carries the title of its session.' );

// A run over many participants reads one version once, and a new version or a change of status at once.
$wpdb->version = '12:published';
$assert( [ 1, 2, 5 ] === array_keys( $call( 'published_syllabus_by_id', [ 74 ] ) ), 'The published rows are read.' );
$first_version = IARF_LMS_Publication_Service::$snapshot;
IARF_LMS_Publication_Service::$snapshot = [ 'syllabus' => [ [ 'id' => 1, 'parent_id' => 0, 'title' => 'Session A', 'sort_order' => 1 ] ], 'learning_operations' => [] ];
$assert( [ 1, 2, 5 ] === array_keys( $call( 'published_syllabus_by_id', [ 74 ] ) ), 'The same version is not read twice.' );
$wpdb->version = '13:published';
$assert( [ 1 ] === array_keys( $call( 'published_syllabus_by_id', [ 74 ] ) ), 'A new version is read at once.' );
IARF_LMS_Publication_Service::$snapshot = $first_version;

// A session or recording deleted in the draft stays usable while the published version still has it.
$wpdb->version = '14:published';
IARF_LMS_Publication_Service::$snapshot = $first_version + [ 'media_tracks' => [ [ 'id' => 40, 'entity_type' => 'syllabus', 'entity_id' => 5, 'timeline_group' => 'original' ] ] ];
$assert( true === $repository->course_has_item( 74, 5 ), 'A published time slot that the draft no longer has can still be completed.' );
$assert( false === $repository->course_has_item( 74, 6 ), 'A session of neither version is unknown.' );
$assert( 5 === $repository->published_media_track( 74, 40 )['entity_id'] && null === $repository->published_media_track( 74, 41 ), 'A recording of the published version is found by its track.' );

// A withdrawn course: the learners keep the record they had, whatever asks for it to be counted again.
$wpdb->version                          = '14:draft';
IARF_LMS_Publication_Service::$snapshot = null;
$wpdb->writes                           = [];
$enrolment = [ 'id' => 7, 'course_id' => 74, 'user_id' => 9, 'status' => 'completed', 'progress' => '[1,2]' ];
$assert( true === $repository->recompute_progress_rollup( $enrolment ) && true === $repository->recompute_evidence_rollup( $enrolment ), 'Counting again for a withdrawn course is not an error.' );
$assert( [] === $wpdb->writes, 'A withdrawn course does not take back what its learners completed.' );
IARF_LMS_Publication_Service::$snapshot = $first_version;

fwrite( STDOUT, "lms_published_progress_test: {$assertion_count} assertions passed\n" );
