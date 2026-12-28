<?php
/**
 * End-to-end check of LMS session reminders: published snapshot -> due
 * reminders -> email, push and in-app deliveries -> reminder_sent marks.
 *
 * A repeated session (one session offered at several times) must reach each
 * participant once per channel, timed to its first slot and listing every
 * slot in its group. Times use each member's message time zone (Calendar
 * choice, else the device zone of their last visit, else UTC), and the email
 * says which one.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['delivery_test'] = array();

function delivery_test_reset_outbox(): void {
	$GLOBALS['delivery_test']['emails'] = array();
	$GLOBALS['delivery_test']['pushes'] = array();
	$GLOBALS['delivery_test']['in_app'] = array();
	$GLOBALS['delivery_test']['identities'] = array();
	$GLOBALS['delivery_test']['domains'] = array();
	if ( isset( $GLOBALS['wpdb'] ) ) $GLOBALS['wpdb']->updates = array();
}

function delivery_test_reset_ledger(): void {
	$GLOBALS['delivery_test']['ledger'] = array();
}

delivery_test_reset_outbox();
delivery_test_reset_ledger();
$GLOBALS['delivery_test']['bp_store'] = array();

function is_wp_error( $value ) { return false; }
function add_filter( ...$args ) { return true; }
function add_action( ...$args ) { return true; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_list_pluck( $list, $field ) { return array_column( $list, $field ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_trim_words( $text, $words = 55, $more = '...' ) { return (string) $text; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) {
	$value = trim( (string) $value );
	if ( ! preg_match( '#^https?://#i', $value ) ) return '';
	return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
}
function home_url( $path = '' ) { return 'https://network.test' . $path; }
function get_bloginfo( $show = '' ) { return 'Network'; }
function bp_core_current_time() { return '2026-11-20 10:00:00'; }
function __( $text, $domain = 'default' ) {
	$GLOBALS['delivery_test']['domains'][] = array( $text, $domain );
	return $text;
}
function esc_html__( $text, $domain = 'default' ) { return esc_html( __( $text, $domain ) ); }
function _x( $text, $context = '', $domain = 'default' ) { return $text; }
function wp_date( $format, $timestamp = null, $timezone = null ) {
    $when = new DateTimeImmutable( '@' . ( null === $timestamp ? time() : (int) $timestamp ) );
    return $when->setTimezone( $timezone instanceof DateTimeZone ? $timezone : new DateTimeZone( 'UTC' ) )->format( $format );
}
function _n( $single, $plural, $number, $domain = 'default' ) {
	$GLOBALS['delivery_test']['domains'][] = array( $single, $domain );
	return 1 === (int) $number ? $single : $plural;
}

function get_user_meta( $user_id, $key, $single = false ) {
	return $GLOBALS['delivery_test']['meta'][(int) $user_id][ $key ] ?? '';
}

function get_userdata( $user_id ) {
	return (object) array(
		'ID'           => (int) $user_id,
		'display_name' => 'Member ' . (int) $user_id,
		'user_email'   => 'member' . (int) $user_id . '@example.test',
	);
}

function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $stream = '' ) {
	return 'transactional' === $stream;
}

function iarf_reminder_is_suppressed_by_recovery( $notify_at ) { return false; }

function iarf_calendar_timed_delivery_identity( $kind, $id, $start_at, $lead_minutes ) {
	$canonical = implode( '|', array( $kind, (int) $id, (string) $start_at, (int) $lead_minutes ) );
	$GLOBALS['delivery_test']['identities'][] = $canonical;
	return array( 'source_type' => 'calendar_reminder', 'source_id' => crc32( $canonical ), 'canonical' => $canonical );
}

function iarf_notification_delivery_attempts_exhausted( $source_type, $source_id, $user_id, $channel, $maximum = 5 ) {
	$key = implode( '|', array( $source_type, (int) $source_id, (int) $user_id, $channel ) );
	return ! empty( $GLOBALS['delivery_test']['exhausted'][ $key ] );
}

function iarf_notification_deliver_once( $source_type, $source_id, $user_id, $channel, $delivery ) {
	$key = implode( '|', array( $source_type, (int) $source_id, (int) $user_id, $channel ) );
	$GLOBALS['delivery_test']['ledger_attempts'][] = array( 'user' => (int) $user_id, 'channel' => $channel, 'source_id' => (int) $source_id );
	if ( ! empty( $GLOBALS['delivery_test']['ledger'][$key] ) ) return true;
	$result = false !== call_user_func( $delivery );
	if ( $result ) $GLOBALS['delivery_test']['ledger'][$key] = true;
	return $result;
}

function iarf_send_web_push( $user_id, array $payload ) {
	$GLOBALS['delivery_test']['pushes'][] = array( 'user_id' => (int) $user_id ) + $payload;
	return true;
}

// Mirrors BuddyPress: without allow_duplicate, an unread item with the same
// user, item, secondary item, component and action is refused.
function bp_notifications_add_notification( array $args ) {
	if ( empty( $args['allow_duplicate'] ) ) {
		foreach ( $GLOBALS['delivery_test']['bp_store'] as $stored ) {
			if ( $stored['user_id'] === $args['user_id'] && $stored['item_id'] === $args['item_id']
				&& ( $stored['secondary_item_id'] ?? 0 ) === ( $args['secondary_item_id'] ?? 0 )
				&& $stored['component_name'] === $args['component_name'] && $stored['component_action'] === $args['component_action']
				&& 1 === (int) $stored['is_new'] ) return false;
		}
	}
	$GLOBALS['delivery_test']['bp_store'][] = $args;
	$GLOBALS['delivery_test']['in_app'][] = $args;
	return count( $GLOBALS['delivery_test']['bp_store'] );
}

function iarf_send_notification_email( array $args ) {
	$GLOBALS['delivery_test']['emails'][] = $args;
	return true;
}

final class IARF_Email_Delivery_Service {}
final class IARF_Outbound_Email {}

final class IARF_LMS_Contributor_Service {
	public function get_for_course( $course_id ) {
		return array( 'contributors' => array() );
	}
}

/** No site filter is registered here, so nobody is refused. */
final class IARF_LMS_Access_Policy {
	public static function unrefused_user_ids( $course_id, array $user_ids ): array { return $user_ids; }
}

final class IARF_LMS_Permalink_Service {
	public static function course_url( $course, $tab = '', $session = null ) {
		$slug = is_object( $session ) ? (string) ( $session->slug ?? '' ) : '';
		$course_id = is_object( $course ) ? (int) $course->id : (int) $course;
		return 'https://network.test/network/courses/course-' . $course_id . '/' . $tab . ( '' !== $slug ? '/' . $slug : '' ) . '/';
	}
}

final class Delivery_Test_WPDB {
	public $prefix = 'wp_';
	public $courses = array();
	public $enrollments = array();
	public $updates = array();
	public $delivery_reads = array();
	public $last_error = '';

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
		$index = 0;
		return preg_replace_callback( '/%([dsi])/', static function ( $match ) use ( &$index, $args ) {
			$value = $args[$index] ?? null;
			++$index;
			if ( 'd' === $match[1] ) return (string) (int) $value;
			if ( 'i' === $match[1] ) return '`' . (string) $value . '`';
			return "'" . addslashes( (string) $value ) . "'";
		}, $query );
	}

	public function get_col( $query ) {
		if ( preg_match( '/iarf_lms_enrollment WHERE course_id = (\d+)/', $query, $match ) ) {
			return $this->enrollments[(int) $match[1]] ?? array();
		}
		if ( preg_match( '/SELECT id FROM `wp_iarf_lms_courses`/', $query ) && preg_match( '/id > (\d+)/', $query, $after ) ) {
			return array_values( array_filter( array_keys( $this->courses ), static function ( $id ) use ( $after ) {
				return $id > (int) $after[1];
			} ) );
		}
		return array();
	}

	public function get_results( $query, $output = null ) {
		if ( false !== strpos( $query, 'iarf_notification_deliveries' ) ) {
			// The finished ledger rows of one session, answered from the test ledger.
			preg_match( "/source_type = '([^']*)'/", $query, $type );
			preg_match( '/source_id = (\d+)/', $query, $id );
			$source_type = (string) ( $type[1] ?? '' );
			$source_id = (int) ( $id[1] ?? 0 );
			$this->delivery_reads[] = $source_id;
			$rows = array();
			foreach ( $GLOBALS['delivery_test']['ledger'] as $key => $delivered ) {
				list( $ledger_type, $ledger_id, $ledger_user, $ledger_channel ) = explode( '|', $key );
				if ( $delivered && $ledger_type === $source_type && (int) $ledger_id === $source_id ) {
					$rows[] = array( 'recipient_id' => (int) $ledger_user, 'channel' => $ledger_channel );
				}
			}
			// Failed rows whose attempts are used up count as finished too, when the query asks for them.
			foreach ( false !== strpos( $query, "status = 'failed' AND attempts >=" ) ? ( $GLOBALS['delivery_test']['exhausted'] ?? array() ) : array() as $key => $failed ) {
				list( $ledger_type, $ledger_id, $ledger_user, $ledger_channel ) = explode( '|', $key );
				if ( $failed && $ledger_type === $source_type && (int) $ledger_id === $source_id ) {
					$rows[] = array( 'recipient_id' => (int) $ledger_user, 'channel' => $ledger_channel );
				}
			}
			return $rows;
		}
		if ( false === strpos( $query, 'SELECT c.id AS course_id,r.payload' ) ) return array();
		$rows = array();
		foreach ( $this->courses as $id => $snapshot ) $rows[] = array( 'course_id' => $id, 'payload' => json_encode( $snapshot ) );
		return $rows;
	}

	public function get_var( $query ) {
		if ( false !== strpos( $query, 'SELECT r.payload FROM' ) && preg_match( '/WHERE c\.id = (\d+)/', $query, $match ) ) {
			return isset( $this->courses[(int) $match[1]] ) ? json_encode( $this->courses[(int) $match[1]] ) : null;
		}
		return null;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->updates[] = array( 'table' => $table, 'data' => $data, 'where' => $where );
		return 1;
	}
}

function delivery_assert( $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS session reminder delivery test failed: {$message}\n" );
		exit( 1 );
	}
}

function delivery_row( $id, $parent_id, $start, $title, array $extra = array() ) {
	return array_merge( array(
		'id'               => (int) $id,
		'parent_id'        => (int) $parent_id,
		'slug'             => 'slot-' . (int) $id,
		'title'            => $title,
		'description'      => '',
		'start_date'       => $start,
		'duration_minutes' => 60,
		'zoom_join_url'    => '',
		'zoom_passcode'    => '',
		'reminder_sent'    => 0,
	), $extra );
}

function delivery_emails_for( int $user_id ): array {
	return array_values( array_filter( $GLOBALS['delivery_test']['emails'], static function ( $email ) use ( $user_id ) {
		return 'member' . $user_id . '@example.test' === $email['to'];
	} ) );
}

function delivery_email_with_subject( int $user_id, string $needle ): ?array {
	foreach ( delivery_emails_for( $user_id ) as $email ) {
		if ( str_contains( $email['subject'], $needle ) ) return $email;
	}
	return null;
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-reminder-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-preferences-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/plain-text.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-reminder-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-notification-service.php';

$utc = static function ( int $timestamp ): string { return gmdate( 'Y-m-d H:i:s', $timestamp ); };
$hour = 3600;
$now = time();
// Whole minutes keep the formatted times predictable.
$base = $now - ( $now % 60 );
$first = $base + 2 * $hour;
$second = $base + 11 * $hour;
$third = $base + 40 * $hour;
$encore = $first + 2 * DAY_IN_SECONDS + 60;

$course = array(
	'title'            => 'Free-Religion Colloquium',
	'timezone'         => 'Europe/London',
	'image_url'        => 'https://network.test/cover.png',
	'instructor_id'    => 5,
	'enable_reminders' => 1,
);

$wpdb = new Delivery_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$wpdb->courses[77] = array(
	'course'   => $course,
	'syllabus' => array(
		delivery_row( 159, 0, null, 'The Quiet Opening', array( 'slug' => 'the-quiet-opening', 'description' => '<p>An introduction to the session.</p><p>Suggested reading: Tokyo &amp; Kyoto.</p>' ) ),
		delivery_row( 161, 159, $utc( $second ), 'Second time slot', array( 'duration_minutes' => 90, 'zoom_join_url' => 'https://zoom.test/j/second', 'zoom_passcode' => 'B222' ) ),
		delivery_row( 160, 159, $utc( $first ), 'First time slot', array( 'duration_minutes' => 90, 'zoom_join_url' => 'https://zoom.test/j/first', 'zoom_passcode' => 'A111' ) ),
		delivery_row( 162, 159, $utc( $third ), 'Third time slot', array( 'duration_minutes' => 30, 'zoom_join_url' => 'https://zoom.test/j/third' ) ),
		delivery_row( 163, 159, $utc( $encore ), 'Encore' ),
		delivery_row( 170, 0, $utc( $base + 5 * $hour ), 'Standalone seminar', array( 'slug' => 'standalone-seminar', 'zoom_join_url' => 'https://zoom.test/j/standalone', 'zoom_passcode' => 'S333' ) ),
	),
	'publication_options' => array( 'notification_policy' => array( 'reminders' => 'inherit' ) ),
);
$wpdb->courses[78] = array(
	'course'   => array_merge( $course, array( 'title' => 'Buddhism and Free Religion' ) ),
	'syllabus' => array(
		delivery_row( 107, 0, null, 'The Twelve Links', array( 'slug' => 'the-twelve-links' ) ),
		delivery_row( 108, 107, $utc( $base + 3 * $hour ), 'Morning', array( 'zoom_join_url' => 'https://zoom.test/j/shared', 'zoom_passcode' => 'Z999' ) ),
		delivery_row( 109, 107, $utc( $base + 12 * $hour ), 'Evening', array( 'zoom_join_url' => 'https://zoom.test/j/shared', 'zoom_passcode' => 'Z999' ) ),
	),
	'publication_options' => array( 'notification_policy' => array( 'reminders' => 'inherit' ) ),
);
$wpdb->courses[79] = array(
	'course'   => array_merge( $course, array( 'title' => 'Escaping course' ) ),
	'syllabus' => array(
		delivery_row( 180, 0, null, 'Mixed meetings', array( 'slug' => 'mixed-meetings' ) ),
		delivery_row( 181, 180, $utc( $base + 4 * $hour ), '<img src=x onerror=alert(1)>', array( 'zoom_join_url' => "https://zoom.test/j/q'uote", 'zoom_passcode' => '<b>p</b>' ) ),
		delivery_row( 182, 180, $utc( $base + 6 * $hour ), 'No meeting slot', array( 'zoom_passcode' => 'NOLINK1' ) ),
		delivery_row( 183, 180, $utc( $base + 8 * $hour ), 'Scripted link slot', array( 'zoom_join_url' => 'javascript:alert(1)' ) ),
		delivery_row( 185, 0, $utc( $base + 7 * $hour ), 'Passcode only seminar', array( 'zoom_passcode' => 'SOLO9' ) ),
		delivery_row( 190, 0, null, 'One meeting for two slots', array( 'slug' => 'one-meeting' ) ),
		delivery_row( 191, 190, $utc( $base + 9 * $hour ), 'Online slot', array( 'zoom_join_url' => 'https://zoom.test/j/only', 'zoom_passcode' => 'ONLY7' ) ),
		delivery_row( 192, 190, $utc( $base + 10 * $hour ), 'In-person slot' ),
	),
	'publication_options' => array( 'notification_policy' => array( 'reminders' => 'inherit' ) ),
);
$wpdb->enrollments[77] = array( 42, 43, 44, 45 );
$wpdb->enrollments[78] = array( 42 );
$wpdb->enrollments[79] = array( 42 );
// 42 chose Tokyo in the Calendar (a stale device zone must not win), 43 has
// no zone at all, 44 and 45 have only the zone of their last visit.
$GLOBALS['delivery_test']['meta'] = array(
	42 => array(
		IARF_Personal_Calendar_Preferences_Service::META_KEY => array( 'schema_version' => 1, 'revision' => 2, 'timezone' => 'Asia/Tokyo' ),
		'timezone_string' => 'Asia/Tokyo',
		'iarf_network_device_timezone' => 'Europe/Paris',
	),
	43 => array(),
	44 => array( 'iarf_network_device_timezone' => 'America/New_York' ),
	45 => array( 'iarf_network_device_timezone' => 'Europe/London' ),
);
$calendar_footer = 'Times are shown in your Calendar time zone (Asia/Tokyo). You can change it in your Calendar.';
$utc_footer = 'Times are shown in UTC. Open the Network once, or choose a time zone in your Calendar, to see them in your own time zone.';
$device_footer = 'Times are shown in your device&#039;s time zone (Europe/London), from your last visit to the Network. To use another, choose a time zone in your Calendar.';
$local_time = static function ( int $timestamp, string $zone ): string {
	return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new DateTimeZone( $zone ) )->format( 'D, M j, Y g:i A T' );
};

$service = new IARF_LMS_Notification_Service();

// Member 44 already had the first slot's reminder from the per-slot code
// (same key: session, first slot start, 24-hour lead) before the deploy.
$old_first_slot_key = iarf_calendar_timed_delivery_identity( 'lms_session', 159, $utc( $first ), 1440 );
foreach ( array( 'email', 'push', 'in_app' ) as $old_channel ) {
	$GLOBALS['delivery_test']['ledger'][ implode( '|', array( $old_first_slot_key['source_type'], $old_first_slot_key['source_id'], 44, $old_channel ) ) ] = true;
}
$GLOBALS['delivery_test']['identities'] = array();

// --- A repeated session reaches each participant once, listing every slot. ---
$service->process_reminders();

delivery_assert( 6 === count( delivery_emails_for( 42 ) ), 'member 42 should get one email per session (four repeated sessions and two standalone), not one per slot' );
delivery_assert( 1 === count( delivery_emails_for( 44 ) ) && null !== delivery_email_with_subject( 44, 'Standalone seminar' ), 'a member who had the first slot\'s reminder before the deploy should get nothing more for that session' );
foreach ( array( 'pushes', 'in_app' ) as $old_outbox ) {
	$for_44 = array_filter( $GLOBALS['delivery_test'][$old_outbox], static function ( $item ) { return 44 === $item['user_id']; } );
	delivery_assert( 1 === count( $for_44 ), "member 44 should get only the standalone session's {$old_outbox} item" );
}
delivery_assert( 2 === count( delivery_emails_for( 43 ) ), 'member 43 should get one email for the repeated session and one for the standalone session' );

$group = delivery_email_with_subject( 43, 'The Quiet Opening' );
delivery_assert( null !== $group, 'the repeated-session email should be titled with the session, not a slot' );
delivery_assert( 'Reminder: Session "The Quiet Opening" in "Free-Religion Colloquium"' === $group['subject'], 'the subject should keep the existing reminder wording with the session title' );
foreach ( array( 'First time slot', 'Second time slot', 'Third time slot' ) as $slot_title ) {
	delivery_assert( str_contains( $group['content'], $slot_title ), "the repeated-session email should list {$slot_title}" );
}
delivery_assert( ! str_contains( $group['content'], 'Encore' ), 'a slot outside the 48-hour group should not be listed' );
delivery_assert( str_contains( $group['content'], 'This session is offered at 3 times:' ), 'the email should say how many time slots it lists' );
delivery_assert(
	strpos( $group['content'], 'First time slot' ) < strpos( $group['content'], 'Second time slot' )
		&& strpos( $group['content'], 'Second time slot' ) < strpos( $group['content'], 'Third time slot' ),
	'slots should be listed in start order'
);
foreach ( array( 'https://zoom.test/j/first', 'https://zoom.test/j/second', 'https://zoom.test/j/third' ) as $join_url ) {
	delivery_assert( str_contains( $group['content'], "href='{$join_url}'" ), "each slot with its own meeting should link {$join_url}" );
}
delivery_assert( str_contains( $group['content'], 'A111' ) && str_contains( $group['content'], 'B222' ), 'each slot should show its own passcode' );
delivery_assert( 3 === substr_count( $group['content'], 'Join this time slot' ), 'each slot with a meeting should have its own join link' );
delivery_assert( str_contains( $group['content'], '90 minutes' ) && str_contains( $group['content'], '30 minutes' ), 'each slot should show its own length' );
delivery_assert( str_contains( $group['content'], 'An introduction to the session.' ), 'the email should use the session description' );
delivery_assert( str_contains( $group['content'], 'An introduction to the session. Suggested reading: Tokyo &amp; Kyoto.' ), 'the description excerpt should keep a space between paragraphs' );
delivery_assert( 'View Course' === $group['button_text'] && 'https://network.test/network/courses/course-77/content/the-quiet-opening/' === $group['link'], 'with different meetings per slot, the main button should open the session page' );
delivery_assert( array() === $group['secondary_button'], 'the session page is already the main button' );
$first_utc = gmdate( 'D, M j, Y g:i A', $first ) . ' UTC';
delivery_assert( str_contains( $group['content'], $first_utc ) && str_contains( $group['preheader'], $first_utc ), 'a member without any time zone should see UTC times' );
delivery_assert( str_contains( $group['content'], $utc_footer ), 'a member without any time zone should be told the times are UTC and how to change that' );
delivery_assert( ! str_contains( $group['content'], 'saved calendar timezone' ), 'the old footer should be gone' );
delivery_assert( str_contains( $group['preheader'], 'first of 3 time slots' ), 'the preheader should mention the number of slots' );

$tokyo = delivery_email_with_subject( 42, 'The Quiet Opening' );
delivery_assert(
	null !== $tokyo
		&& str_contains( $tokyo['content'], $local_time( $first, 'Asia/Tokyo' ) )
		&& str_contains( $tokyo['content'], $local_time( $second, 'Asia/Tokyo' ) )
		&& str_contains( $tokyo['content'], $local_time( $third, 'Asia/Tokyo' ) ),
	'every slot should be shown in the member\'s Calendar time zone'
);
delivery_assert( str_contains( $tokyo['content'], $calendar_footer ), 'a member with a Calendar zone should be told so' );
delivery_assert( str_contains( $tokyo['preheader'], $local_time( $first, 'Asia/Tokyo' ) ), 'the preheader should use the Calendar time zone' );

$london = delivery_email_with_subject( 45, 'The Quiet Opening' );
delivery_assert( 2 === count( delivery_emails_for( 45 ) ) && null !== $london, 'member 45 should get the repeated and the standalone session' );
foreach ( array( $first, $second, $third ) as $slot_start ) {
	delivery_assert( str_contains( $london['content'], $local_time( $slot_start, 'Europe/London' ) ), 'every slot should be shown in the device time zone' );
}
delivery_assert( str_contains( $london['content'], 'This session is offered at 3 times:' ), 'the device-zone email should still list every slot' );
delivery_assert( str_contains( $london['content'], $device_footer ), 'a member with only a device zone should be told where it came from' );
delivery_assert( str_contains( $london['preheader'], $local_time( $first, 'Europe/London' ) ), 'the preheader should use the device time zone' );
$london_push = array_values( array_filter( $GLOBALS['delivery_test']['pushes'], static function ( $push ) { return 45 === $push['user_id'] && str_contains( $push['body'], 'The Quiet Opening' ); } ) );
delivery_assert( 1 === count( $london_push ) && str_contains( $london_push[0]['body'], $local_time( $first, 'Europe/London' ) ), 'the push should use the device time zone' );

$new_york = delivery_email_with_subject( 44, 'Standalone seminar' );
delivery_assert(
	str_contains( $new_york['content'], $local_time( $base + 5 * $hour, 'America/New_York' ) )
		&& str_contains( $new_york['content'], 'your device&#039;s time zone (America/New York)' ),
	'zone names should show underscores as spaces in the time and the footer'
);

$shared = delivery_email_with_subject( 42, 'The Twelve Links' );
delivery_assert( null !== $shared && str_contains( $shared['content'], 'Morning' ) && str_contains( $shared['content'], 'Evening' ), 'slots sharing one meeting should both be listed' );
delivery_assert( 'Join Session' === $shared['button_text'] && 'https://zoom.test/j/shared' === $shared['link'], 'slots sharing one meeting should keep the single Join button' );
delivery_assert( 0 === substr_count( $shared['content'], 'Join this time slot' ) && 1 === substr_count( $shared['content'], 'Z999' ), 'a shared meeting should show one passcode and no per-slot links' );
delivery_assert( 'View Course' === ( $shared['secondary_button']['text'] ?? '' ), 'the session page should remain the secondary button' );

$mixed = delivery_email_with_subject( 42, 'Mixed meetings' );
delivery_assert( null !== $mixed, 'the mixed-meeting session should be reminded once' );
delivery_assert( ! str_contains( $mixed['content'], '<img' ) && str_contains( $mixed['content'], '&lt;img src=x onerror=alert(1)&gt;' ), 'slot titles should be escaped' );
delivery_assert( ! str_contains( $mixed['content'], '<b>p</b>' ) && str_contains( $mixed['content'], '&lt;b&gt;p&lt;/b&gt;' ), 'passcodes should be escaped' );
delivery_assert( str_contains( $mixed['content'], "href='https://zoom.test/j/q&#039;uote'" ), 'join links should be escaped for the single-quoted attribute' );
delivery_assert( ! str_contains( $mixed['content'], 'javascript:' ) && 1 === substr_count( $mixed['content'], 'Join this time slot' ), 'an unsafe join link should be dropped rather than rendered' );
delivery_assert( str_contains( $mixed['content'], 'NOLINK1' ), 'a slot passcode should be shown even when that slot has no link' );
delivery_assert( 'View Course' === $mixed['button_text'], 'when only some slots have a meeting, the main button should open the session page' );
$partial = delivery_email_with_subject( 42, 'One meeting for two slots' );
delivery_assert( null !== $partial && 'View Course' === $partial['button_text'] && 1 === substr_count( $partial['content'], 'Join this time slot' ) && str_contains( $partial['content'], 'ONLY7' ), 'a meeting used by only one slot should be linked beside that slot, not offered as the Join button for all' );
$solo = delivery_email_with_subject( 42, 'Passcode only seminar' );
delivery_assert( null !== $solo && str_contains( $solo['content'], 'SOLO9' ) && 'View Course' === $solo['button_text'], 'a standalone session should show its passcode even without a join link, as before' );

$standalone = delivery_email_with_subject( 43, 'Standalone seminar' );
delivery_assert( null !== $standalone && str_contains( $standalone['content'], '<strong>Time:</strong>' ) && ! str_contains( $standalone['content'], 'offered at' ), 'a standalone session should keep the single-time layout' );
delivery_assert( 'Join Session' === $standalone['button_text'] && 'https://zoom.test/j/standalone' === $standalone['link'] && str_contains( $standalone['content'], 'S333' ), 'a standalone session should keep its Join button and passcode' );

$pushes_for_43 = array_values( array_filter( $GLOBALS['delivery_test']['pushes'], static function ( $push ) { return 43 === $push['user_id']; } ) );
delivery_assert( 2 === count( $pushes_for_43 ), 'member 43 should get one push per session' );
$group_push = array_values( array_filter( $pushes_for_43, static function ( $push ) { return str_contains( $push['body'], 'The Quiet Opening' ); } ) );
delivery_assert( 1 === count( $group_push ) && str_contains( $group_push[0]['body'], 'first of 3 time slots' ) && str_contains( $group_push[0]['body'], $first_utc ), 'the push should name the session, its first time and the number of slots' );

$in_app_for_43 = array_values( array_filter( $GLOBALS['delivery_test']['in_app'], static function ( $item ) { return 43 === $item['user_id']; } ) );
$in_app_sessions = array_map( static function ( $item ) { return (int) $item['secondary_item_id']; }, $in_app_for_43 );
sort( $in_app_sessions );
delivery_assert( array( 159, 170 ) === $in_app_sessions, 'in-app reminders should point at the session (the parent of a repeated session), once each' );

delivery_assert( in_array( 'lms_session|159|' . $utc( $first ) . '|1440', $GLOBALS['delivery_test']['identities'], true ), 'the group should reuse the delivery key the first slot used before grouping' );
foreach ( array( $second, $third, $encore ) as $later_start ) {
	delivery_assert( ! in_array( 'lms_session|159|' . $utc( $later_start ) . '|1440', $GLOBALS['delivery_test']['identities'], true ), 'later slots should not get delivery keys of their own' );
}

$marked = array();
foreach ( $wpdb->updates as $update ) $marked[(int) $update['where']['id']] = $update['where']['start_date'];
ksort( $marked );
delivery_assert(
	array( 108 => $utc( $base + 3 * $hour ), 109 => $utc( $base + 12 * $hour ), 160 => $utc( $first ), 161 => $utc( $second ), 162 => $utc( $third ), 170 => $utc( $base + 5 * $hour ), 181 => $utc( $base + 4 * $hour ), 182 => $utc( $base + 6 * $hour ), 183 => $utc( $base + 8 * $hour ), 185 => $utc( $base + 7 * $hour ), 191 => $utc( $base + 9 * $hour ), 192 => $utc( $base + 10 * $hour ) ) === $marked,
	'every listed slot, and only those, should be marked as reminded against its own start'
);

$domains = array_unique( array_map( static function ( $call ) { return $call[1]; }, $GLOBALS['delivery_test']['domains'] ) );
delivery_assert( array( 'iarf-network' ) === array_values( $domains ), 'new reminder strings should use the iarf-network text domain' );

// --- Running again in the same window sends nothing new. ---
delivery_test_reset_outbox();
$service->process_reminders();
delivery_assert( array() === $GLOBALS['delivery_test']['emails'] && array() === $GLOBALS['delivery_test']['pushes'] && array() === $GLOBALS['delivery_test']['in_app'], 'a second run should not send the reminders again' );

// --- After the first slot starts, the later slots are not re-anchored. ---
delivery_test_reset_outbox();
delivery_test_reset_ledger();
$after_first = IARF_LMS_Reminder_Service::due_sessions( $first + 60 );
$after_ids = array_map( static function ( $session ) { return (int) $session->id; }, $after_first );
sort( $after_ids );
delivery_assert( array( 108, 170, 181, 185, 191 ) === $after_ids, 'once slot 160 has started, slots 161 and 162 should not be re-anchored into a new reminder' );

// --- A slot beyond the grouping span gets its own reminder later. ---
$encore_due = IARF_LMS_Reminder_Service::due_sessions( $encore - 23 * $hour );
$encore_ids = array_map( static function ( $session ) { return (int) $session->id; }, $encore_due );
delivery_assert( array( 163 ) === $encore_ids, 'the encore beyond 48 hours should be due on its own' );
delivery_assert( 1 === count( $encore_due[0]->occurrences ) && 159 === $encore_due[0]->reminder_source_id, 'the encore reminder should list only itself and keep its session source' );

// The encore's in-app item must not be refused while the first one is unread.
$in_app_before = count( $GLOBALS['delivery_test']['bp_store'] );
$send = new ReflectionMethod( 'IARF_LMS_Notification_Service', 'send_session_reminder' );
delivery_assert( true === $send->invoke( $service, $encore_due[0] ), 'the encore reminder should report full delivery so its slot is marked as reminded' );
$encore_in_app = array_slice( $GLOBALS['delivery_test']['bp_store'], $in_app_before );
delivery_assert( 4 === count( $encore_in_app ) && array( 159 ) === array_values( array_unique( array_map( static function ( $item ) { return (int) $item['secondary_item_id']; }, $encore_in_app ) ) ), 'each member should get the encore in-app item although the first one for the session is unread' );

// --- Course update emails use the same time zones and footers. ---
delivery_test_reset_outbox();
delivery_test_reset_ledger();
$update_start = $base + 30 * $hour;
$service->dispatch_course_update(
	(object) array( 'id' => 77, 'title' => 'Free-Religion Colloquium', 'image_url' => '' ),
	array(
		array( 'type' => 'new_session', 'title' => 'Added seminar', 'date' => $utc( $update_start ) ),
		array( 'type' => 'new_lesson', 'title' => 'Reading notes' ),
	)
);
$update_for = static function ( int $user_id ): array {
	$emails = delivery_emails_for( $user_id );
	delivery_assert( 1 === count( $emails ) && 'Updates for course: Free-Religion Colloquium' === $emails[0]['subject'], "member {$user_id} should get one course update email" );
	return $emails[0];
};
$update_cases = array(
	42 => array( $local_time( $update_start, 'Asia/Tokyo' ), $calendar_footer ),
	43 => array( gmdate( 'D, M j, Y g:i A', $update_start ) . ' UTC', $utc_footer ),
	45 => array( $local_time( $update_start, 'Europe/London' ), $device_footer ),
);
foreach ( $update_cases as $user_id => list( $time, $footer ) ) {
	$update = $update_for( $user_id );
	delivery_assert( str_contains( $update['content'], 'Added seminar' ) && str_contains( $update['content'], 'Reading notes' ), "member {$user_id}'s course update should list every change" );
	delivery_assert( str_contains( $update['content'], $time ), "member {$user_id}'s course update should show the session in their time zone" );
	delivery_assert( str_contains( $update['content'], $footer ), "member {$user_id}'s course update should say which time zone it uses" );
	delivery_assert( ! str_contains( $update['content'], 'Times are shown in UTC here' ), 'the old course update footer should be gone' );
}

// A start stored with an offset is shown at the right UTC time.
$format = new ReflectionMethod( 'IARF_LMS_Notification_Service', 'reminder_time_for_timezone' );
delivery_assert( str_contains( $format->invoke( $service, '2026-11-20T10:00:00+02:00', 'UTC' ), '8:00 AM UTC' ), 'an offset start should be converted to UTC before formatting' );

// --- A second run at the same time sends nothing again, and a member enrolled after the first run still gets theirs. ---
delivery_test_reset_outbox();
$wpdb->courses[90] = array(
	'course'   => array_merge( $course, array( 'title' => 'Rerun course' ) ),
	'syllabus' => array(
		delivery_row( 200, 0, $utc( $base + 3 * $hour ), 'Rerun seminar', array( 'slug' => 'rerun-seminar' ) ),
	),
	'publication_options' => array( 'notification_policy' => array( 'reminders' => 'inherit' ) ),
);
$wpdb->enrollments[90] = array( 50 );
$service->process_reminders();
$emails_to = static function ( int $user_id ): int {
	return count( delivery_emails_for( $user_id ) );
};
delivery_assert( 1 === $emails_to( 50 ), 'a member enrolled before the first run should get the reminder once' );

$wpdb->enrollments[90] = array( 50, 51 );
$GLOBALS['delivery_test']['ledger_attempts'] = array();
$wpdb->delivery_reads = array();
$service->process_reminders();
delivery_assert( 1 === $emails_to( 50 ), 'a second run at the same time must not send the member a second reminder' );
delivery_assert( 1 === $emails_to( 51 ), 'a member enrolled after the first run should get the reminder on the next run' );
$attempts_for = static function ( int $user_id ): array {
	return array_values( array_filter( $GLOBALS['delivery_test']['ledger_attempts'], static function ( $attempt ) use ( $user_id ) {
		return $attempt['user'] === $user_id;
	} ) );
};
delivery_assert( array() === $attempts_for( 50 ), 'a member whose reminder already finished should not go through the ledger again' );
$late_attempts = $attempts_for( 51 );
delivery_assert( 3 === count( $late_attempts ), 'a late member should go through the ledger once for each of the three channels' );
$session_id = (int) ( $late_attempts[0]['source_id'] ?? 0 );
delivery_assert( $session_id > 0, 'the late member\'s deliveries should name their session' );
delivery_assert(
	1 === count( array_filter( $wpdb->delivery_reads, static function ( $source_id ) use ( $session_id ) {
		return $source_id === $session_id;
	} ) ),
	'the finished deliveries of a session should be read once per run, not once per recipient'
);

// --- A recipient whose email attempts are used up counts as finished, so the session closes for everyone else. ---
delivery_test_reset_outbox();
delivery_test_reset_ledger();
$exhausted_start = $base + 3 * $hour;
$wpdb->courses[91] = array(
	'course'   => array_merge( $course, array( 'id' => 91, 'title' => 'Exhausted course' ) ),
	'syllabus' => array(
		delivery_row( 300, 0, $utc( $exhausted_start ), 'Exhausted seminar', array( 'slug' => 'exhausted-seminar' ) ),
	),
	'publication_options' => array( 'notification_policy' => array( 'reminders' => 'inherit' ) ),
);
$wpdb->enrollments[91] = array( 60, 61 );
$exhausted_due = array_values( array_filter(
	IARF_LMS_Reminder_Service::due_sessions( $exhausted_start - 23 * $hour ),
	static function ( $session ) {
		return 300 === (int) $session->id;
	}
) );
delivery_assert( 1 === count( $exhausted_due ), 'the seminar with a recipient whose attempts are used up should be due for its reminder' );
// The ledger key of the session's reminder, as the reminder builds it from the session's own source.
$exhausted_identity = iarf_calendar_timed_delivery_identity( (string) $exhausted_due[0]->reminder_source_kind, (int) $exhausted_due[0]->reminder_source_id, $utc( $exhausted_start ), 1440 );
$GLOBALS['delivery_test']['exhausted'][ implode( '|', array( $exhausted_identity['source_type'], (int) $exhausted_identity['source_id'], 60, 'email' ) ) ] = true;
$GLOBALS['delivery_test']['ledger_attempts'] = array();
delivery_assert( true === $send->invoke( $service, $exhausted_due[0] ), 'a recipient whose attempts are used up should not hold the session open' );
delivery_assert( 1 === count( delivery_emails_for( 61 ) ), 'the other recipient should still get the reminder email' );
delivery_assert( array() === delivery_emails_for( 60 ), 'the recipient whose attempts are used up should get no email' );
delivery_assert(
	array() === array_values( array_filter( $GLOBALS['delivery_test']['ledger_attempts'], static function ( $attempt ) {
		return 60 === $attempt['user'] && 'email' === $attempt['channel'];
	} ) ),
	'an exhausted email should not go through the ledger again'
);

echo "LMS session reminder delivery test passed.\n";
