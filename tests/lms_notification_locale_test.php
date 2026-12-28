<?php
/**
 * Course updates and session reminders are written for each recipient in that
 * member's own mail locale, with times in the member's message time zone. A
 * member who reads Polish gets no English subject, label, button, footer or
 * push text. A member who reads English keeps the English copy.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['locale_test'] = array(
	'locale'       => '',
	'user_locales' => array( 43 => 'pl_PL' ),
	'translations' => array(),
	'emails'       => array(),
	'pushes'       => array(),
	'in_app'       => array(),
	'ledger'       => array(),
);

function locale_test_translate( string $text ): string {
	$locale = $GLOBALS['locale_test']['locale'];
	return $GLOBALS['locale_test']['translations'][ $locale ][ $text ] ?? $text;
}

function __( $text, $domain = 'default' ) { return locale_test_translate( (string) $text ); }
function esc_html__( $text, $domain = 'default' ) { return esc_html( __( $text, $domain ) ); }
function _n( $single, $plural, $number, $domain = 'default' ) { return locale_test_translate( 1 === (int) $number ? (string) $single : (string) $plural ); }
function _x( $text, $context = '', $domain = 'default' ) { return $text; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return (string) $value; }
function home_url( $path = '' ) { return 'https://network.test' . $path; }
function get_bloginfo( $show = '' ) { return 'Network'; }
function bp_core_current_time() { return '2026-11-20 10:00:00'; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_trim_words( $text, $words = 55, $more = '...' ) { return (string) $text; }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function is_wp_error( $value ) { return false; }
function add_filter( ...$args ) { return true; }
function add_action( ...$args ) { return true; }
function apply_filters( $hook, $value, ...$args ) { return $value; }

function wp_date( $format, $timestamp = null, $timezone = null ) {
	$when = new DateTimeImmutable( '@' . ( null === $timestamp ? time() : (int) $timestamp ) );
	return $when->setTimezone( $timezone instanceof DateTimeZone ? $timezone : new DateTimeZone( 'UTC' ) )->format( $format );
}

function get_userdata( $user_id ) {
	return (object) array(
		'ID'           => (int) $user_id,
		'user_email'   => 'member' . (int) $user_id . '@example.test',
		'display_name' => 'Member ' . (int) $user_id,
	);
}

// Member 43 chose a Calendar time zone; member 42 has none, so their times are in UTC.
function get_user_meta( $user_id, $key, $single = false ) {
	return 'timezone_string' === $key && 43 === (int) $user_id ? 'Europe/Warsaw' : '';
}

/** Answers by locale as the real class does: the callback runs with the recipient's locale in force. */
final class IARF_Mail_Locale {
	public static function in_locale( int $user_id, callable $callback ) {
		$previous = $GLOBALS['locale_test']['locale'];
		$GLOBALS['locale_test']['locale'] = $GLOBALS['locale_test']['user_locales'][ $user_id ] ?? '';
		try {
			return $callback();
		} finally {
			$GLOBALS['locale_test']['locale'] = $previous;
		}
	}
}

function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $stream = '' ) {
	return 'transactional' === $stream;
}

function iarf_reminder_is_suppressed_by_recovery( $notify_at ) { return false; }

function iarf_calendar_timed_delivery_identity( $kind, $id, $start_at, $lead_minutes ) {
	$canonical = implode( '|', array( $kind, (int) $id, (string) $start_at, (int) $lead_minutes ) );
	return array( 'source_type' => 'calendar_reminder', 'source_id' => crc32( $canonical ) );
}

function iarf_notification_delivery_attempts_exhausted( $source_type, $source_id, $user_id, $channel, $maximum = 5 ) {
	return false;
}

function iarf_notification_deliver_once( $source_type, $source_id, $user_id, $channel, $delivery ) {
	$key = implode( '|', array( $source_type, (int) $source_id, (int) $user_id, $channel ) );
	if ( ! empty( $GLOBALS['locale_test']['ledger'][ $key ] ) ) return true;
	$result = false !== call_user_func( $delivery );
	if ( $result ) $GLOBALS['locale_test']['ledger'][ $key ] = true;
	return $result;
}

function iarf_send_web_push( $user_id, array $payload ) {
	$GLOBALS['locale_test']['pushes'][] = array( 'user_id' => (int) $user_id ) + $payload;
	return true;
}

// Mirrors BuddyPress: without allow_duplicate, an unread item of the same kind is refused.
function bp_notifications_add_notification( array $args ) {
	if ( empty( $args['allow_duplicate'] ) ) {
		foreach ( $GLOBALS['locale_test']['in_app'] as $stored ) {
			if ( $stored['user_id'] === $args['user_id'] && $stored['item_id'] === $args['item_id']
				&& $stored['component_action'] === $args['component_action'] && 1 === (int) $stored['is_new'] ) return false;
		}
	}
	$GLOBALS['locale_test']['in_app'][] = $args;
	return count( $GLOBALS['locale_test']['in_app'] );
}

function iarf_send_notification_email( array $args ) {
	$GLOBALS['locale_test']['emails'][] = $args;
	return true;
}

final class IARF_Email_Delivery_Service {}
final class IARF_Outbound_Email {}

final class IARF_LMS_Contributor_Service {
	public function get_for_course( int $course_id ): array { return array( 'contributors' => array() ); }
}

/** No site filter is registered here, so nobody is refused. */
final class IARF_LMS_Access_Policy {
	public static function unrefused_user_ids( $course_id, array $user_ids ): array { return $user_ids; }
}

final class IARF_LMS_Permalink_Service {
	public static function course_url( $course, $tab = '', $target = '' ) {
		$id = is_object( $course ) ? (int) $course->id : (int) $course;
		return 'https://network.test/network/courses/' . $id . '/' . $tab . '/';
	}
}

final class Locale_Test_WPDB {
	public string $prefix = 'wp_';
	/** @var array<int, array<int, int>> */
	public array $enrollments = array();
	/** @var array<int, int> */
	public array $managers = array();

	public function prepare( $query, ...$args ) { return vsprintf( (string) $query, $args ); }

	public function get_col( $query ) {
		preg_match( '/course_id = (\d+)/', (string) $query, $match );
		return $this->enrollments[ (int) ( $match[1] ?? 0 ) ] ?? array();
	}

	public function get_var( $query ) {
		preg_match( '/WHERE id = (\d+)/', (string) $query, $match );
		return $this->managers[ (int) ( $match[1] ?? 0 ) ] ?? 0;
	}

	/** No published snapshot is stored in this fixture, so the policy falls back to its defaults. */
	public function get_row( $query, $output = null ) { return null; }

	public function get_results( $query, $output = null ) { return array(); }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/plain-text.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-notification-service.php';

$GLOBALS['locale_test']['translations']['pl_PL'] = array(
	'Updates for course: %s'                                                          => 'Aktualizacje kursu: %s',
	'Course Update'                                                                   => 'Aktualizacja kursu',
	'%d new items added to %s'                                                        => '%d nowe elementy dodano do kursu %s',
	'Course updated'                                                                  => 'Kurs zaktualizowany',
	'Course'                                                                          => 'Kurs',
	'View Course'                                                                     => 'Otwórz kurs',
	'New content or scheduling updates in %s.'                                        => 'Nowe treści lub zmiany terminów w kursie %s.',
	'The following updates have been made to the course %s:'                          => 'W kursie %s wprowadzono następujące zmiany:',
	'New Lesson:'                                                                     => 'Nowa lekcja:',
	'New Session:'                                                                    => 'Nowa sesja:',
	'You received this email based on your %s course notification settings.'          => 'Otrzymujesz tę wiadomość na podstawie ustawień powiadomień kursu %s.',
	'Times are shown in your Calendar time zone (%s). You can change it in your Calendar.' => 'Godziny są podane w strefie czasowej Twojego Kalendarza (%s). Możesz ją zmienić w Kalendarzu.',
	'Starting soon: Session "%1$s" in "%2$s"'                                         => 'Zaraz się zacznie: sesja "%1$s" w kursie "%2$s"',
	'Session starting soon'                                                           => 'Sesja zaraz się zacznie',
	'Starting soon'                                                                   => 'Zaraz się zacznie',
	'Course: %s'                                                                      => 'Kurs: %s',
	'Session: %1$s starts in about an hour, at %2$s.'                                 => 'Sesja: %1$s rozpocznie się za około godzinę, o %2$s.',
	'%1$s starts in about an hour, at %2$s.'                                          => '%1$s rozpocznie się za około godzinę, o %2$s.',
	'Hi %s,'                                                                          => 'Cześć %s,',
	'This session starts in about an hour, in the course %s.'                         => 'Sesja zacznie się za około godzinę w kursie %s.',
	'Time:'                                                                           => 'Czas:',
	'You received this reminder based on your %s notification settings.'              => 'Otrzymujesz to przypomnienie na podstawie ustawień powiadomień (%s).',
);

function locale_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'LMS notification locale test failed: ' . $message . "\n" );
		exit( 1 );
	}
}

function locale_test_reset(): void {
	$GLOBALS['locale_test']['emails'] = array();
	$GLOBALS['locale_test']['pushes'] = array();
	$GLOBALS['locale_test']['in_app'] = array();
	$GLOBALS['locale_test']['ledger'] = array();
}

/** Mail to one member, as the recipient's own fields. */
function locale_test_mail_for( int $user_id ): array {
	return array_values( array_filter( $GLOBALS['locale_test']['emails'], static function ( $email ) use ( $user_id ) {
		return 'member' . $user_id . '@example.test' === $email['to'];
	} ) );
}

function locale_test_pushes_for( int $user_id ): array {
	return array_values( array_filter( $GLOBALS['locale_test']['pushes'], static function ( $push ) use ( $user_id ) {
		return $user_id === $push['user_id'];
	} ) );
}

/** The first English phrase still present in a member's text, or null. */
function locale_test_english_left( array $texts, array $phrases ): ?string {
	foreach ( $texts as $text ) {
		foreach ( $phrases as $phrase ) {
			if ( str_contains( (string) $text, $phrase ) ) return $phrase;
		}
	}
	return null;
}

global $wpdb;
$wpdb = new Locale_Test_WPDB();
$wpdb->enrollments[77] = array( 42, 43 );
$wpdb->managers[77]    = 0;
$GLOBALS['wpdb']       = $wpdb;

$service = new IARF_LMS_Notification_Service();

// --- Course update: one shared set of events, each member in their own locale and zone. ---
$course = (object) array( 'id' => 77, 'title' => 'Free-Religion Colloquium', 'image_url' => '' );
$events = array(
	array( 'type' => 'new_session', 'title' => 'Added seminar', 'date' => '2026-11-20 10:00:00' ),
	array( 'type' => 'new_lesson', 'title' => 'Reading notes' ),
);

locale_test_reset();
$service->dispatch_course_update( $course, $events, 0 );

$polish = locale_test_mail_for( 43 );
locale_test_assert( 1 === count( $polish ), 'a Polish member should get one course update email' );
$mail = $polish[0];
locale_test_assert( 'Aktualizacje kursu: Free-Religion Colloquium' === $mail['subject'], 'the course update subject should be in Polish, got: ' . $mail['subject'] );
locale_test_assert( 'Kurs zaktualizowany' === $mail['display_title'] && 'Kurs' === $mail['header_label'], 'the course update title and label should be in Polish' );
locale_test_assert( 'Otwórz kurs' === $mail['button_text'], 'the course update button should be in Polish, got: ' . $mail['button_text'] );
locale_test_assert( 'Nowe treści lub zmiany terminów w kursie Free-Religion Colloquium.' === $mail['preheader'], 'the course update preheader should be in Polish' );
locale_test_assert( 'Otrzymujesz tę wiadomość na podstawie ustawień powiadomień kursu Network.' === $mail['footer_note'], 'the course update footer should be in Polish, got: ' . $mail['footer_note'] );
locale_test_assert( str_contains( $mail['content'], 'W kursie <strong>Free-Religion Colloquium</strong> wprowadzono następujące zmiany:' ), 'the course update intro should be in Polish' );
locale_test_assert( str_contains( $mail['content'], 'Nowa sesja:' ) && str_contains( $mail['content'], 'Nowa lekcja:' ), 'the course update list labels should be in Polish' );
locale_test_assert( str_contains( $mail['content'], 'Fri, Nov 20, 2026 11:00 AM CET' ), 'the course update time should be in the member\'s zone (Europe/Warsaw), got a different time' );
locale_test_assert( str_contains( $mail['content'], 'Godziny są podane w strefie czasowej Twojego Kalendarza (Europe/Warsaw).' ), 'the course update time zone note should be in Polish' );

$push = locale_test_pushes_for( 43 );
locale_test_assert( 1 === count( $push ) && 'Aktualizacja kursu' === $push[0]['title'], 'the course update push title should be in Polish' );
locale_test_assert( '2 nowe elementy dodano do kursu Free-Religion Colloquium' === $push[0]['body'], 'the course update push body should be in Polish, got: ' . $push[0]['body'] );

$left = locale_test_english_left(
	array( $mail['subject'], $mail['display_title'], $mail['header_label'], $mail['button_text'], $mail['footer_note'], $mail['preheader'], $mail['content'], $push[0]['title'], $push[0]['body'] ),
	array( 'View Course', 'Course updated', 'Updates for course', 'New Lesson:', 'New Session:', 'following updates', 'Times are shown in your', 'You received this email', 'Course Update', 'Course:', 'added to' )
);
locale_test_assert( null === $left, 'a Polish member\'s course update still has English text: ' . (string) $left );

$english = locale_test_mail_for( 42 );
locale_test_assert( 1 === count( $english ), 'an English member should get one course update email' );
$english_mail = $english[0];
locale_test_assert( 'Updates for course: Free-Religion Colloquium' === $english_mail['subject'] && 'View Course' === $english_mail['button_text'], 'an English member should keep the English course update' );
locale_test_assert( 'Course updated' === $english_mail['display_title'] && 'Course' === $english_mail['header_label'], 'an English member should keep the English labels' );
locale_test_assert( str_contains( $english_mail['content'], 'Fri, Nov 20, 2026 10:00 AM UTC' ), 'an English member without a Calendar zone should see UTC times' );
$english_push = locale_test_pushes_for( 42 );
locale_test_assert( 'Course Update' === $english_push[0]['title'] && '2 new items added to Free-Religion Colloquium' === $english_push[0]['body'], 'an English member should keep the English push' );

// --- Session reminder, one hour before the session. ---
$session = (object) array(
	'course_id'            => 77,
	'id'                   => 501,
	'title'                => 'Opening seminar',
	'start_date'           => '2026-11-20 10:00:00',
	'course_title'         => 'Free-Religion Colloquium',
	'course_image'         => '',
	'description'          => '',
	'series'               => null,
	'calendar_event_id'    => 0,
	'reminder_source_kind' => '',
	'reminder_source_id'   => 0,
	'zoom_join_url'        => '',
	'zoom_passcode'        => '',
	'duration_minutes'     => 60,
);

locale_test_reset();
$send_reminder = new ReflectionMethod( IARF_LMS_Notification_Service::class, 'send_session_reminder' );
$send_reminder->invoke( $service, $session, 60 );

$polish = locale_test_mail_for( 43 );
locale_test_assert( 1 === count( $polish ), 'a Polish member should get one reminder email' );
$mail = $polish[0];
locale_test_assert( 'Zaraz się zacznie: sesja "Opening seminar" w kursie "Free-Religion Colloquium"' === $mail['subject'], 'the reminder subject should be in Polish, got: ' . $mail['subject'] );
locale_test_assert( 'Zaraz się zacznie' === $mail['display_title'] && 'Kurs' === $mail['header_label'], 'the reminder title and label should be in Polish' );
locale_test_assert( 'Otwórz kurs' === $mail['button_text'], 'the reminder button should be in Polish, got: ' . $mail['button_text'] );
locale_test_assert( 'Opening seminar rozpocznie się za około godzinę, o Fri, Nov 20, 2026 11:00 AM CET.' === $mail['preheader'], 'the reminder preheader should be in Polish and in the member\'s zone, got: ' . $mail['preheader'] );
locale_test_assert( 'Otrzymujesz to przypomnienie na podstawie ustawień powiadomień (Network).' === $mail['footer_note'], 'the reminder footer should be in Polish, got: ' . $mail['footer_note'] );
locale_test_assert( str_contains( $mail['content'], 'Cześć Member 43,' ), 'the reminder greeting should be in Polish' );
locale_test_assert( str_contains( $mail['content'], 'Sesja zacznie się za około godzinę w kursie <strong>Free-Religion Colloquium</strong>.' ), 'the reminder intro should be in Polish' );
locale_test_assert( str_contains( $mail['content'], '<strong>Czas:</strong> Fri, Nov 20, 2026 11:00 AM CET' ), 'the reminder time should be in Polish and in the member\'s zone' );

$push = locale_test_pushes_for( 43 );
locale_test_assert( 1 === count( $push ) && 'Sesja zaraz się zacznie' === $push[0]['title'], 'the reminder push title should be in Polish' );
locale_test_assert( str_contains( $push[0]['body'], 'Kurs: Free-Religion Colloquium' ) && str_contains( $push[0]['body'], 'Sesja: Opening seminar rozpocznie się za około godzinę, o Fri, Nov 20, 2026 11:00 AM CET.' ), 'the reminder push body should be in Polish and in the member\'s zone, got: ' . $push[0]['body'] );

$left = locale_test_english_left(
	array( $mail['subject'], $mail['display_title'], $mail['header_label'], $mail['button_text'], $mail['footer_note'], $mail['preheader'], $mail['content'], $push[0]['title'], $push[0]['body'] ),
	array( 'Starting soon', 'View Course', 'Hi Member', 'This session starts', 'Time:', 'You received this reminder', 'Session starting soon', 'Course:', 'starts in about an hour', 'Times are shown in' )
);
locale_test_assert( null === $left, 'a Polish member\'s reminder still has English text: ' . (string) $left );

$english = locale_test_mail_for( 42 );
locale_test_assert( 1 === count( $english ), 'an English member should get one reminder email' );
$english_mail = $english[0];
locale_test_assert( 'Starting soon: Session "Opening seminar" in "Free-Religion Colloquium"' === $english_mail['subject'], 'an English member should keep the English reminder subject' );
locale_test_assert( 'View Course' === $english_mail['button_text'] && 'Starting soon' === $english_mail['display_title'], 'an English member should keep the English reminder labels' );
locale_test_assert( str_contains( $english_mail['content'], '<strong>Time:</strong> Fri, Nov 20, 2026 10:00 AM UTC' ), 'an English member without a Calendar zone should see the reminder time in UTC' );
$english_push = locale_test_pushes_for( 42 );
locale_test_assert( 'Session starting soon' === $english_push[0]['title'], 'an English member should keep the English reminder push' );

echo "LMS notification locale test passed.\n";
