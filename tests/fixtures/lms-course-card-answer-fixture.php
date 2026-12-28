<?php
/**
 * A 23-course catalogue for the card answer of GET /courses: twenty live courses
 * with two sessions and three self-paced ones, all published, with the snapshot
 * shape the other catalogue tests use and the same rows in the live tables.
 *
 * Sessions are in 2035, beyond the twelve-month horizon of the calendar, so the
 * answer does not change with the clock for a long time. Member 40 is enrolled
 * in the first five courses.
 */

declare( strict_types=1 );

function card_answer_seed( Catalogue_Harness_Database $db ): void {
	$p = $db->prefix;
	$GLOBALS['catalogue_harness_options'] = array(
		'iarf_lms_localization_migration_pending' => '0',
		'iarf_lms_db_version'                     => '1.14.0',
	);
	foreach ( range( 101, 123 ) as $course_id ) {
		$self_paced = 0 === $course_id % 8;
		$access     = 0 === $course_id % 3 ? 'members' : 'public';
		$type       = $self_paced ? 'self-paced' : 'live';
		$title      = 'Card course ' . $course_id;
		$db->seed( "{$p}iarf_lms_courses", array(
			'id'                    => $course_id,
			'slug'                  => 'card-course-' . $course_id,
			'title'                 => $title,
			'description'           => 'About card course ' . $course_id . '.',
			'type'                  => $type,
			'status'                => 'published',
			'publication_state'     => 'published',
			'access_mode'           => $access,
			'instructor_id'         => 31,
			'manager_user_id'       => 0,
			'published_revision_id' => 1000 + $course_id,
			'content_revision'      => 1,
			'source_language'       => 'en',
			'timezone'              => 'UTC',
			'units_open'            => 'all',
			'created_at'            => '2026-11-01 10:00:00',
			'updated_at'            => '2026-12-01 10:00:00',
		) );
		$sessions = $self_paced ? array() : array(
			array( 'id' => $course_id * 10 + 1, 'course_id' => $course_id, 'parent_id' => 0, 'title' => 'Session one', 'start_date' => '2035-03-01 10:00:00', 'duration_minutes' => 60, 'sort_order' => 1 ),
			array( 'id' => $course_id * 10 + 2, 'course_id' => $course_id, 'parent_id' => 0, 'title' => 'Session two', 'start_date' => '2035-03-08 10:00:00', 'duration_minutes' => 60, 'sort_order' => 2 ),
		);
		foreach ( $sessions as $row ) {
			$db->seed( "{$p}iarf_lms_syllabus", $row );
		}
		$db->seed( "{$p}iarf_lms_course_revisions", array(
			'id'               => 1000 + $course_id,
			'course_id'        => $course_id,
			'content_revision' => 1,
			'revision_state'   => 'published',
			'payload'          => catalogue_harness_payload(
				$course_id,
				array( 'title' => $title, 'description' => 'About card course ' . $course_id . '.', 'type' => $type, 'access_mode' => $access ),
				$sessions
			),
			'checksum'         => str_repeat( '0', 64 ),
			'created_at'       => '2026-12-01 10:00:00',
		) );
	}
	foreach ( range( 101, 105 ) as $course_id ) {
		$db->seed( "{$p}iarf_lms_enrollment", array( 'user_id' => 40, 'course_id' => $course_id, 'status' => 'active' ) );
	}
}

/** The list controller, built without its constructor: the list uses only its course service and localisation. */
function card_answer_controller(): IARF_LMS_API_Controller {
	$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
	( new ReflectionProperty( $controller, 'course_service' ) )->setValue( $controller, new IARF_Course_Service() );
	( new ReflectionProperty( $controller, 'localization_service' ) )->setValue( $controller, new IARF_LMS_Localization_Service() );
	return $controller;
}

final class Card_Answer_Request {
	/** @param array<string,string> $params */
	public function __construct( private array $params = array() ) {}

	public function get_param( $name ) {
		return $this->params[ $name ] ?? null;
	}
}
