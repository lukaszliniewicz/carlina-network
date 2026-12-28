<?php
/**
 * The in-app LMS session reminder names no fixed interval: it can go out later
 * than 24 hours before the session (a member who enrols the evening before),
 * and its text is built whenever it is read, even after the session.
 */
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['translated'] = array();
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function __( $text, $domain = '' ) {
	$GLOBALS['translated'][] = array( $text, $domain );
	return $text;
}
function home_url( $path = '' ) { return 'https://example.test' . $path; }
final class IARF_LMS_Permalink_Service {
	public static function course_url( $course, $tab = '', $session = null ) {
		return 'https://example.test/network/courses/course-' . (int) $course . '/' . $tab . '/';
	}
}
final class IARF_LMS_Publication_Notices {
	public static function course_editor_url( $course ) { return 'https://example.test/network/courses/' . $course->slug . '/manage/content'; }
}
final class Reminder_Text_Test_WPDB {
	public $prefix = 'wp_';
	public $titles = array( 'syllabus' => array( 159 => 'The Quiet Opening' ), 'courses' => array( 77 => 'Free-Religion Colloquium' ) );
	public function prepare( $query, ...$args ) { return str_replace( '%d', (string) (int) $args[0], $query ); }
	public function get_row( $query ) {
		return preg_match( '/id = (\d+)/', $query, $match ) && isset( $this->titles['courses'][ (int) $match[1] ] ) ? (object) array( 'id' => (int) $match[1], 'slug' => 'colloquium', 'title' => $this->titles['courses'][ (int) $match[1] ] ) : null;
	}
	public function get_var( $query ) {
		$table = str_contains( $query, 'iarf_lms_syllabus' ) ? 'syllabus' : 'courses';
		return preg_match( '/id = (\d+)/', $query, $match ) ? ( $this->titles[ $table ][ (int) $match[1] ] ?? null ) : null;
	}
}
$GLOBALS['wpdb'] = new Reminder_Text_Test_WPDB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/core.php';

function reminder_text_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS course reminder notification text test failed: {$message}\n" );
		exit( 1 );
	}
}

$named = iarf_format_notification_manual( 'lms', 'course_reminder', 77, 159 );
reminder_text_assert( is_array( $named ), 'the reminder was not formatted' );
reminder_text_assert( 'Session reminder: "The Quiet Opening" in "Free-Religion Colloquium"' === $named['text'], 'unexpected text: ' . $named['text'] );
reminder_text_assert( 'https://example.test/network/courses/course-77/content/' === $named['link'], 'the reminder must open the course content' );

$unnamed = iarf_format_notification_manual( 'lms', 'course_reminder', 77, 404 );
reminder_text_assert( 'Course session reminder' === $unnamed['text'], 'unexpected fallback text: ' . $unnamed['text'] );

foreach ( array( $named['text'], $unnamed['text'] ) as $text ) {
	reminder_text_assert( ! preg_match( '/\b24\s*h|\bhours?\b|\bstarts\b|\bsoon\b|coming up/i', $text ), 'the reminder must make no claim about time: ' . $text );
}
reminder_text_assert( in_array( array( 'Session reminder: "%1$s" in "%2$s"', 'iarf-network' ), $GLOBALS['translated'], true ), 'the reminder text must use the iarf-network text domain' );

$hour_before = iarf_format_notification_manual( 'lms', 'course_reminder_hour_before', 77, 159 );
reminder_text_assert( is_array( $hour_before ), 'the hour-before reminder was not formatted' );
reminder_text_assert( 'Session starting soon: "The Quiet Opening" in "Free-Religion Colloquium"' === $hour_before['text'], 'unexpected hour-before text: ' . $hour_before['text'] );
reminder_text_assert( 'https://example.test/network/courses/course-77/content/' === $hour_before['link'], 'the hour-before reminder must open the course content' );

$hour_before_unnamed = iarf_format_notification_manual( 'lms', 'course_reminder_hour_before', 77, 404 );
reminder_text_assert( 'Course session starting soon' === $hour_before_unnamed['text'], 'unexpected hour-before fallback text: ' . $hour_before_unnamed['text'] );
reminder_text_assert( in_array( array( 'Session starting soon: "%1$s" in "%2$s"', 'iarf-network' ), $GLOBALS['translated'], true ), 'the hour-before text must use the iarf-network text domain' );

// A publication that failed names the course and opens its editor; without the course it still reads as a sentence.
$failed = iarf_format_notification_manual( 'lms', 'publication_failed', 77, 21 );
reminder_text_assert( array( 'Publishing "Free-Religion Colloquium" did not finish', 'https://example.test/network/courses/colloquium/manage/content' ) === array( $failed['text'], $failed['link'] ), 'unexpected notice of a failed publication: ' . $failed['text'] );
$failed_unnamed = iarf_format_notification_manual( 'lms', 'publication_failed', 78, 21 );
reminder_text_assert( 'A publication did not finish' === $failed_unnamed['text'], 'unexpected notice for a course that is gone: ' . $failed_unnamed['text'] );

echo "LMS course reminder notification text test passed.\n";
