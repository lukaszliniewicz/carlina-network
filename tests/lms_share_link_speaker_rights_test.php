<?php
/**
 * A speaker may share the sessions they are credited on. Credits point at the Library's
 * authors, so a site without the Library asks no question about them.
 */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class IARF_Session_Cookie_Rule {
	public static function approved( $user_id ) { return true; }
}
final class IARF_LMS_Access_Policy {
	public static function can_manage( $course, $user_id ) { return false; }
}
final class IARF_LMS_Course_Staff_Repository {
	public function get( $course_id, $user_id, $active ) { return null; }
}
final class Speaker_Rights_WPDB {
	public $prefix  = 'wp_';
	public $asked   = array();
	public function prepare( $query, $args ) { return array( $query, $args ); }
	public function get_col( $query ) {
		$this->asked[] = $query;
		return array( '0', '10' );
	}
}
$GLOBALS['wpdb'] = new Speaker_Rights_WPDB();

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-lms-connections.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-share-link-service.php';

function speaker_rights_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

$course  = (object) array( 'id' => 42 );
$without = IARF_LMS_Share_Link_Service::rights( $course, 7 );
speaker_rights_check( array() === $GLOBALS['wpdb']->asked, 'a site without the Library is not asked for its authors' );
speaker_rights_check( false === $without['whole'] && array() === $without['units'] && false === $without['live'], 'nobody is a credited speaker without the Library' );

// phpcs:ignore Squiz.PHP.Eval.Discouraged -- The Library is present from here on.
eval( 'final class Free_Library {}' );
$with = IARF_LMS_Share_Link_Service::rights( $course, 7 );
speaker_rights_check( 1 === count( $GLOBALS['wpdb']->asked ), 'with the Library the credits are read once' );
speaker_rights_check( true === $with['whole'] && array( 10 ) === $with['units'] && false === $with['live'], 'a credited speaker may share the course and their session, without the live meeting' );

echo "LMS share link speaker rights test passed.\n";
