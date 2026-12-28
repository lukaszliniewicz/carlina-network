<?php
/**
 * Text-figure media access (P6): the working role admits course workers, draft
 * preview grantees and assigned translators, and never an enrolled learner; the
 * published role follows can_view_content, including visitor 0 for public
 * content, and a public visibility on the reference never widens it.
 *
 * A stub access policy and projection service stand in for the LMS ones.
 *
 *   php ../tests/lms_page_figure_access_test.php
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private $code; private $message; private $data;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ): bool { return $value instanceof WP_Error; } }
if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) ); } }
if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id() { return 0; } }
if ( ! function_exists( 'user_can' ) ) { function user_can( $user_id, $capability ) { return false; } }

/** Test doubles for the LMS policy the media policy consults. */
final class IARF_LMS_Access_Policy {
	public static $workers   = array();
	public static $previews  = array();
	public static $can_view  = array();
	public static $courses   = array();

	public static function course( $course_id ) {
		return isset( self::$courses[ (int) $course_id ] ) ? self::$courses[ (int) $course_id ] : null;
	}
	public static function can_work_with_course_id( $course_id, $user_id = null ) {
		return in_array( (int) $user_id, self::$workers[ (int) $course_id ] ?? array(), true );
	}
	public static function can_preview_draft( $course, $user_id ) {
		return in_array( (int) $user_id, self::$previews[ (int) ( $course->id ?? 0 ) ] ?? array(), true );
	}
	public static function can_view_content( $course, $user_id, $is_enrolled = null ) {
		return in_array( (int) $user_id, self::$can_view[ (int) ( $course->id ?? 0 ) ] ?? array(), true );
	}
}

final class IARF_LMS_Course_Projection_Service {
	public static $translators = array();
	public static $read_source_calls = 0;
	public function working_read_languages( $course_id, $user_id ) {
		return in_array( (int) $user_id, self::$translators[ (int) $course_id ] ?? array(), true ) ? array( 'de' ) : array();
	}
	public function translation_target_languages( $course_id, $user_id ) {
		// A narrower set than the working read: the policy must not depend on it.
		return array();
	}
	public function resolve_read_source( $course, $user_id, $view = '' ) {
		// The media policy must never decode the published snapshot for a figure.
		++self::$read_source_calls;
		return array( 'can_translate' => false );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';

$checks = 0;
function figure_access_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}

$course = (object) array( 'id' => 5, 'status' => 'published', 'publication_state' => 'published', 'access_mode' => 'enrollment' );
IARF_LMS_Access_Policy::$courses[5] = $course;
IARF_LMS_Access_Policy::$workers[5]   = array( 21 );
IARF_LMS_Access_Policy::$previews[5]  = array( 22 );
IARF_LMS_Course_Projection_Service::$translators[5] = array( 23, 27 );
IARF_LMS_Access_Policy::$can_view[5]  = array( 24, 25, 0 );

$object = array( 'id' => 80, 'state' => 'ready', 'owner_user_id' => 99 );
$working = array( array( 'reference_type' => 'lms_course', 'reference_id' => 5, 'role' => 'text_figure_working', 'visibility' => 'course_working' ) );
$published = array( array( 'reference_type' => 'lms_course', 'reference_id' => 5, 'role' => 'text_figure_published', 'visibility' => 'course_content' ) );

figure_access_check( IARF_Media_Access_Policy::can_view_object( $object, $working, 21 ), 'a course worker could not see a working figure' );
figure_access_check( IARF_Media_Access_Policy::can_view_object( $object, $working, 22 ), 'a draft preview grantee could not see a working figure' );
figure_access_check( IARF_Media_Access_Policy::can_view_object( $object, $working, 23 ), 'an assigned translator could not see a working figure' );
figure_access_check( IARF_Media_Access_Policy::can_view_object( $object, $working, 27 ), 'an invitee who may read the working text (source_subtitles only) could not see its figure' );
figure_access_check( ! IARF_Media_Access_Policy::can_view_object( $object, $working, 24 ), 'an enrolled learner saw a working figure' );
figure_access_check( ! IARF_Media_Access_Policy::can_view_object( $object, $working, 0 ), 'a visitor saw a working figure' );
figure_access_check( ! IARF_Media_Access_Policy::can_view_object( $object, $working, 99 ) === false, 'the uploader owner still sees their own working figure' );

IARF_LMS_Course_Projection_Service::$read_source_calls = 0;
figure_access_check( IARF_Media_Access_Policy::can_view_object( $object, array_merge( $working, $published ), 24 ), 'an enrolled learner could not see a published figure' );
figure_access_check( 0 === IARF_LMS_Course_Projection_Service::$read_source_calls, 'a learner reached the expensive working translator path on a published figure' );
IARF_LMS_Course_Projection_Service::$read_source_calls = 0;
figure_access_check( ! IARF_Media_Access_Policy::can_view_object( $object, $working, 24 ) && 0 === IARF_LMS_Course_Projection_Service::$read_source_calls, 'a working-only figure for a learner did not use the narrow translator query' );
figure_access_check( IARF_Media_Access_Policy::can_view_object( $object, $published, 25 ), 'a viewer allowed by can_view_content could not see a published figure' );
figure_access_check( IARF_Media_Access_Policy::can_view_object( $object, $published, 0 ), 'a visitor could not see a published figure of public content' );
figure_access_check( ! IARF_Media_Access_Policy::can_view_object( $object, array( array( 'reference_type' => 'lms_course', 'reference_id' => 5, 'role' => 'text_figure_published', 'visibility' => 'course_content' ) ), 26 ), 'a non-enrolled member saw a published figure of an enrolment course' );

// A public visibility on the reference never widens either role.
$public_visibility = array( array( 'reference_type' => 'lms_course', 'reference_id' => 5, 'role' => 'text_figure_published', 'visibility' => 'public' ) );
figure_access_check( ! IARF_Media_Access_Policy::can_view_object( $object, $public_visibility, 26 ), 'a public visibility on a figure reference bypassed can_view_content' );
$public_working = array( array( 'reference_type' => 'lms_course', 'reference_id' => 5, 'role' => 'text_figure_working', 'visibility' => 'public' ) );
figure_access_check( ! IARF_Media_Access_Policy::can_view_object( $object, $public_working, 24 ), 'a public visibility on a working figure reference admitted a learner' );

// A course that no longer exists admits nobody through the published role.
IARF_LMS_Access_Policy::$courses[6] = null;
figure_access_check( ! IARF_Media_Access_Policy::can_view_object( $object, array( array( 'reference_type' => 'lms_course', 'reference_id' => 6, 'role' => 'text_figure_published', 'visibility' => 'course_content' ) ), 24 ), 'a missing course admitted a published figure' );

// Course images keep their own roles: the figure branch does not catch them.
$cover = array( array( 'reference_type' => 'lms_course', 'reference_id' => 5, 'role' => 'image_published', 'visibility' => 'public' ) );
figure_access_check( IARF_Media_Access_Policy::can_view_object( $object, $cover, 26 ), 'a course cover lost its public visibility' );

echo "LMS page figure access: {$checks} checks passed.\n";
