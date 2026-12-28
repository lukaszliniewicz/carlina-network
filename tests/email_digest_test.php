<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );

$GLOBALS['iarf_digest_test_options'] = [];
$GLOBALS['iarf_digest_test_meta'] = [];
$GLOBALS['iarf_digest_test_timezone'] = new DateTimeZone( 'Europe/Warsaw' );

class WP_Error {
    public function __construct( ...$args ) {}
}

function add_action( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function _n( $single, $plural, $count, $domain = '' ) { return 1 === (int) $count ? $single : $plural; }
function _x( $text, $context, $domain = '' ) { return $text; }
function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}
function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}
function wp_json_encode( $value ) {
    return json_encode( $value );
}
function wp_timezone() {
    return $GLOBALS['iarf_digest_test_timezone'];
}
function get_option( $key, $default = false ) {
    return $GLOBALS['iarf_digest_test_options'][ $key ] ?? $default;
}
function add_option( $key, $value, ...$args ) {
    if ( array_key_exists( $key, $GLOBALS['iarf_digest_test_options'] ) ) return false;
    $GLOBALS['iarf_digest_test_options'][ $key ] = $value;
    return true;
}
function update_option( $key, $value, ...$args ) {
    $GLOBALS['iarf_digest_test_options'][ $key ] = $value;
    return true;
}
function delete_option( $key ) {
    unset( $GLOBALS['iarf_digest_test_options'][ $key ] );
    return true;
}
function wp_next_scheduled( ...$args ) {
    return $GLOBALS['iarf_digest_test_next_scheduled'] ?? false;
}
function wp_schedule_single_event( ...$args ) {
    $GLOBALS['iarf_digest_test_scheduled'][] = $args;
    return true;
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_clear_scheduled_hook( ...$args ) { return true; }
function get_user_meta( $user_id, $key, $single = false ) {
    return $GLOBALS['iarf_digest_test_meta'][ (int) $user_id ][ $key ] ?? '';
}
function add_user_meta( $user_id, $key, $value, $unique = false ) {
    $user_id = (int) $user_id;
    if ( $unique && array_key_exists( $key, $GLOBALS['iarf_digest_test_meta'][ $user_id ] ?? [] ) ) return false;
    $GLOBALS['iarf_digest_test_meta'][ $user_id ][ $key ] = $value;
    return true;
}
function update_user_meta( $user_id, $key, $value, $previous = null ) {
    $user_id = (int) $user_id;
    $current = $GLOBALS['iarf_digest_test_meta'][ $user_id ][ $key ] ?? '';
    if ( 4 === func_num_args() && $current !== $previous ) return false;
    $GLOBALS['iarf_digest_test_meta'][ $user_id ][ $key ] = $value;
    return true;
}
function wp_unslash( $value ) { return $value; }
function strip_shortcodes( $value ) { return preg_replace( '/\[[^\]]*\]/', '', (string) $value ); }
function wp_strip_all_tags( $value, $remove_breaks = false ) { return strip_tags( (string) $value ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_url( $value ) { return filter_var( (string) $value, FILTER_SANITIZE_URL ); }
function home_url( $path = '/' ) { return 'https://example.test' . '/' . ltrim( (string) $path, '/' ); }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, (array) $args ); }
function iarf_notification_activity_is_force_notify_all( $activity ) { return false; }
function iarf_notification_filter_audience_candidates( $activity_id, $user_ids, ...$args ) { return $user_ids; }
function iarf_notification_recipient_can_view_activity( $viewer_id, $activity ) { return true; }
function bp_core_get_user_displayname( $user_id ) { return 'Member ' . (int) $user_id; }
function bp_activity_get_permalink( $activity_id, $activity = null ) { return home_url( '/network/activity/' . (int) $activity_id . '/' ); }
function bp_activity_get( $args ) { return $GLOBALS['iarf_digest_test_activity_result']; }

function assert_digest( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Email digest test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/digests.php';

$paragraphs = iarf_digest_plain_text( '<p>First paragraph.</p><p>Second &amp; third.</p><ul><li>Fourth item</li></ul>' );
assert_digest( $paragraphs === 'First paragraph. Second & third. Fourth item', 'block boundaries must become spaces instead of gluing excerpts' );
assert_digest( iarf_digest_plain_text( "One<br>Two&nbsp;Three" ) === 'One Two Three', 'line breaks and non-breaking spaces must normalize' );
$excerpt = iarf_digest_excerpt( '<p>This is the first sentence with enough words.</p><p>This is the second sentence with enough words.</p>', 55 );
assert_digest( str_contains( $excerpt, 'words. This' ), 'excerpt must preserve a paragraph boundary' );
assert_digest( str_ends_with( $excerpt, '…' ), 'truncated excerpt must have an ellipsis' );

$more_link = iarf_render_digest_more_link( 12, 'https://example.test/network/activity/', 'Open the feed' );
assert_digest( str_contains( $more_link, '<strong>And 12 more</strong>' ), 'exact hidden counts must use concise continuation copy' );
assert_digest( str_contains( $more_link, 'Open the feed &rarr;' ), 'continuation copy must link to the relevant collection' );
$bounded_more_link = iarf_render_digest_more_link( 45, 'https://example.test/library/', 'Open the library', true );
assert_digest( str_contains( $bounded_more_link, '<strong>And at least 45 more</strong>' ), 'capped source counts must be labelled as lower bounds' );
assert_digest( iarf_render_digest_more_link( 0, 'https://example.test/', 'Open' ) === '', 'complete sections must not render continuation clutter' );

$GLOBALS['wpdb'] = (object) [ 'last_error' => '' ];
$activity_fixture = static function( int $id, int $user_id ): object {
    return (object) [
        'id' => $id,
        'user_id' => $user_id,
        'type' => 'activity_update',
        'content' => 'A visible digest activity.',
        'date_recorded' => '2026-09-02 10:00:00',
    ];
};
$activity_list = iarf_render_digest_activity_list(
    [
        $activity_fixture( 1, 7 ),
        $activity_fixture( 2, 2 ),
        $activity_fixture( 3, 3 ),
        $activity_fixture( 4, 4 ),
        $activity_fixture( 5, 5 ),
    ],
    7,
    [ 'limit' => 2, 'more_url' => home_url( '/network/activity/' ), 'more_label' => 'Open the feed' ]
);
assert_digest( substr_count( $activity_list, 'View full post &rarr;' ) === 2, 'activity digest must retain its display cap while counting later eligible records' );
assert_digest( str_contains( $activity_list, '<strong>And 2 more</strong>' ), 'activity continuation count must exclude the recipient and include only eligible hidden records' );

$GLOBALS['iarf_digest_test_activity_result'] = [
    'activities' => [ $activity_fixture( 11, 2 ), $activity_fixture( 12, 3 ) ],
    'total' => '17',
];
$activity_query_meta = [];
$queried_activities = iarf_digest_query_activities( [], [
    'start_sql' => '2026-09-01 00:00:00',
    'end_sql' => '2026-09-02 00:00:00',
    'end_exclusive_sql' => '2026-09-02 00:00:01',
], $activity_query_meta );
assert_digest( count( $queried_activities ) === 2, 'activity query must preserve the loaded records contract' );
assert_digest( $activity_query_meta === [ 'loaded' => 2, 'total' => 17, 'complete' => false ], 'activity query must expose whether its candidate page is complete' );

$GLOBALS['iarf_digest_test_activity_result'] = [
    'activities' => [ $activity_fixture( 13, 4 ) ],
    'total' => null,
    'has_more_items' => true,
];
$capped_activity_meta = [];
iarf_digest_query_activities( [ 'per_page' => 1 ], [
    'start_sql' => '2026-09-01 00:00:00',
    'end_exclusive_sql' => '2026-09-02 00:00:01',
], $capped_activity_meta );
assert_digest( $capped_activity_meta === [ 'loaded' => 1, 'total' => null, 'complete' => false ], 'BuddyPress has-more pages without totals must remain lower-bound sources' );

$timezone = new DateTimeZone( 'Europe/Warsaw' );
$spring_after = ( new DateTimeImmutable( '2026-03-28 08:30:00', $timezone ) )->getTimestamp();
$spring_next = iarf_digest_next_local_slot( 'daily', $spring_after, $timezone );
$spring_expected = ( new DateTimeImmutable( '2026-03-29 08:00:00', $timezone ) )->getTimestamp();
assert_digest( $spring_next === $spring_expected, 'daily trigger must remain at 08:00 local across spring DST' );
assert_digest( $spring_next - $spring_after === ( 22 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS ), 'spring DST interval must be 23-hour-calendar based' );

$fall_after = ( new DateTimeImmutable( '2026-10-24 08:30:00', $timezone ) )->getTimestamp();
$fall_next = iarf_digest_next_local_slot( 'daily', $fall_after, $timezone );
$fall_expected = ( new DateTimeImmutable( '2026-10-25 08:00:00', $timezone ) )->getTimestamp();
assert_digest( $fall_next === $fall_expected, 'daily trigger must remain at 08:00 local across autumn DST' );
assert_digest( $fall_next - $fall_after === ( 24 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS ), 'autumn DST interval must be 25-hour-calendar based' );

$anchor = ( new DateTimeImmutable( '2026-03-27 09:00:00', $timezone ) )->getTimestamp();
$three_day_after = ( new DateTimeImmutable( '2026-03-28 12:00:00', $timezone ) )->getTimestamp();
$three_day_next = iarf_digest_next_local_slot( 'threedays', $three_day_after, $timezone, $anchor );
$three_day_expected = ( new DateTimeImmutable( '2026-03-30 09:00:00', $timezone ) )->getTimestamp();
assert_digest( $three_day_next === $three_day_expected, 'three-day cadence must preserve calendar days and local hour across DST' );

$GLOBALS['iarf_digest_test_next_scheduled'] = $spring_expected + ( 5 * DAY_IN_SECONDS );
assert_digest( iarf_get_next_digest_timestamp( 'daily', $spring_after ) === $spring_expected, 'reminder cutoff must derive from the original run time rather than mutable cron state' );
unset( $GLOBALS['iarf_digest_test_options']['iarf_digest_threedays_anchor'] );
iarf_get_next_digest_timestamp( 'threedays', $three_day_after );
assert_digest( ! isset( $GLOBALS['iarf_digest_test_options']['iarf_digest_threedays_anchor'] ), 'reminder cutoff calculation must not mutate the schedule anchor' );

// A pending trigger is the next occurrence even once due: requests made before
// the runner reaches it must not add the following slot again.
$GLOBALS['iarf_digest_test_options']['iarf_digest_schedule_version'] = 2;
$GLOBALS['iarf_digest_test_scheduled'] = [];
$GLOBALS['iarf_digest_test_next_scheduled'] = time() - 5 * MINUTE_IN_SECONDS;
assert_digest( iarf_digest_schedule_next_event( 'daily' ) === true, 'a due trigger the runner has not reached counts as scheduled' );
iarf_digest_ensure_schedules();
assert_digest( [] === $GLOBALS['iarf_digest_test_scheduled'], 'requests before the runner reaches a due trigger schedule nothing' );
$GLOBALS['iarf_digest_test_next_scheduled'] = time() + HOUR_IN_SECONDS;
iarf_digest_ensure_schedules();
assert_digest( [] === $GLOBALS['iarf_digest_test_scheduled'], 'a future trigger is left alone' );
// The handler runs after cron removed its event, so it schedules the next slot once.
$GLOBALS['iarf_digest_test_next_scheduled'] = false;
$repair_after = time() + MINUTE_IN_SECONDS;
assert_digest( iarf_digest_schedule_next_event( 'daily', $repair_after ) === true, 'a missing trigger is scheduled' );
$repaired = $GLOBALS['iarf_digest_test_scheduled'];
assert_digest(
    1 === count( $repaired ) && 'iarf_digest_daily_trigger' === $repaired[0][1] && $repaired[0][0] === iarf_digest_next_local_slot( 'daily', $repair_after ),
    'a missing trigger is scheduled once at the next local slot'
);
unset( $GLOBALS['iarf_digest_test_next_scheduled'], $GLOBALS['iarf_digest_test_options']['iarf_digest_schedule_version'] );
$GLOBALS['iarf_digest_test_scheduled'] = [];

$daily_course = [
    'email_frequency' => 'immediate',
    'network_digest_frequency' => 'weekly',
    'courses' => [ 12 => 'daily' ],
];
assert_digest( iarf_digest_course_session_frequency( $daily_course, 12 ) === 'daily', 'shortest eligible course reminder cadence must own the session' );
$network_course = [
    'email_frequency' => 'none',
    'network_digest_frequency' => 'weekly',
    'courses' => [],
];
assert_digest( iarf_digest_course_session_frequency( $network_course, 12 ) === 'weekly', 'Network digest may own an enrolled-course session when course email is globally off' );
$disabled_course = $daily_course;
$disabled_course['courses'][12] = 'none';
assert_digest( iarf_digest_course_session_frequency( $disabled_course, 12 ) === '', 'explicit per-course none must suppress session digest reminders' );

$now = 2_000_000_000;
$GLOBALS['iarf_digest_test_meta'][7]['iarf_last_digest_sent_daily'] = $now - DAY_IN_SECONDS;
assert_digest( iarf_digest_get_window_start( 7, 'daily', $now ) === $now - DAY_IN_SECONDS, 'recent legacy checkpoint must migrate without widening the window' );
$GLOBALS['iarf_digest_test_meta'][8]['iarf_last_digest_sent_daily'] = $now - ( 10 * DAY_IN_SECONDS );
assert_digest( iarf_digest_get_window_start( 8, 'daily', $now ) === $now - DAY_IN_SECONDS, 'stale legacy checkpoint must be bounded to one cadence' );

assert_digest( iarf_digest_update_checkpoint( 9, 'daily', 200 ) === true, 'checkpoint creation must succeed' );
assert_digest( iarf_digest_update_checkpoint( 9, 'daily', 100 ) === true, 'older delayed retry must treat a newer checkpoint as complete' );
assert_digest( (int) get_user_meta( 9, 'iarf_digest_checkpoint_daily', true ) === 200, 'checkpoint must never move backward' );
assert_digest( iarf_digest_update_checkpoint( 9, 'daily', 300 ) === true, 'newer checkpoint must advance' );
$GLOBALS['iarf_digest_test_meta'][10]['iarf_digest_checkpoint_daily'] = time() + DAY_IN_SECONDS;
assert_digest( iarf_digest_update_checkpoint( 10, 'daily', time() ) === true, 'corrupt future checkpoint must be repairable' );
assert_digest( (int) get_user_meta( 10, 'iarf_digest_checkpoint_daily', true ) <= time(), 'future checkpoint repair must restore a usable timestamp' );
assert_digest( iarf_digest_update_checkpoint( 10, 'daily', time() + DAY_IN_SECONDS ) === false, 'future candidate checkpoint must be rejected' );

$digest_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/digests.php' );
$email_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php' );
$security_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security-core.php' );
assert_digest( str_contains( $digest_source, 'WHERE ID > %d ORDER BY ID ASC LIMIT %d' ), 'recipient batching must use keyset pagination' );
assert_digest( str_contains( $digest_source, 'COALESCE(p.is_deleted, 0) = 0' ), 'message query must exclude deleted participant state' );
assert_digest( str_contains( $digest_source, 'm.created_at > %s' ) && str_contains( $digest_source, 'm.created_at <= %s' ), 'message query must use a closed bounded window' );
assert_digest( str_contains( $digest_source, '$source_id = $now;' ), 'delivery identity must remain retry-stable without colliding across same-day runs' );
assert_digest( str_contains( $digest_source, "'compare' => 'REGEXP'" ), 'course activity tags must use an exact-boundary regular expression' );
assert_digest( str_contains( $digest_source, 'wp_schedule_single_event' ) && ! str_contains( $digest_source, 'wp_schedule_event(' ), 'digest cadence must use repairable local-time single events' );
assert_digest( str_contains( $digest_source, "'Upcoming Group Meetings'" ) && str_contains( $digest_source, "'Upcoming Course Sessions'" ), 'time-sensitive reminder sections must be registered' );
assert_digest( str_contains( $digest_source, "'New Library Items'" ) && str_contains( $digest_source, 'iarf_digest_news_section_title' ), 'companion content sections must be registered' );
assert_digest( str_contains( $digest_source, "'iarf_approved_at'" ) && str_contains( $security_source, 'iarf_record_initial_approval_time' ), 'new-member digest must track the first approval rather than lose late approvals' );
assert_digest( str_contains( $security_source, 'iarf_retry_initial_approval_time' ), 'failed initial approval timestamp writes must have bounded recovery' );
assert_digest( str_contains( $digest_source, 'iarf_notification_get_preferences( $user_id, false )' ), 'payload smoke boundary must not migrate or mutate preferences' );
assert_digest( str_contains( $digest_source, 'iarf_notification_resolve_channel_preferences_from_preferences( $preferences' ), 'payload build must resolve group preferences without persistent migration writes' );
assert_digest( ! str_contains( $digest_source, 'iarf_get_library_digest_content' ), 'unbounded legacy Library helper must not be used' );
assert_digest( substr_count( $digest_source, 'iarf_render_digest_more_link(' ) >= 10, 'capped digest sections must share the continuation-count renderer' );
assert_digest( str_contains( $digest_source, "'source_complete' => ! empty( \$query_meta['complete'] )" ), 'activity continuation counts must carry source completeness into rendering' );
assert_digest( str_contains( $email_source, '$preheader_html' ) && str_contains( $email_source, "role='presentation'" ), 'email template must include preheader and presentation-table semantics' );
assert_digest( str_contains( $email_source, 'esc_url( (string) $args[\'footer_link\'] )' ), 'email template must escape its footer URL' );

echo "Email digest test passed.\n";
