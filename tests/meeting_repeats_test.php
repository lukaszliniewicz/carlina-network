<?php
/** One form for several dates: which meetings it makes, when they start and what stays with the first. */
require_once __DIR__ . '/fixtures/meeting_draft_backend.php';

if ( ! function_exists( '_n' ) ) { function _n( $one, $many, $count, $domain = 'default' ) { return 1 === $count ? $one : $many; } }
if ( ! function_exists( 'esc_html' ) ) { function esc_html( $v ) { return htmlspecialchars( (string) $v ); } }
if ( ! function_exists( 'get_locale' ) ) { function get_locale() { return 'en_GB'; } }
if ( ! function_exists( 'switch_to_locale' ) ) { function switch_to_locale( $locale ) { $GLOBALS['fixture_locales'][] = $locale; return true; } }
if ( ! function_exists( 'restore_previous_locale' ) ) { function restore_previous_locale() { $GLOBALS['fixture_locales'][] = 'back'; } }
if ( ! function_exists( 'wp_date' ) ) { function wp_date( $format, $timestamp, $zone ) { return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $zone )->format( $format ?: 'j F Y' ); } }

$repeat = [ 'rhythm' => 'monthly', 'also_at' => [ '2098-02-16T18:00:00Z', '2098-03-16T18:00:00Z', '2098-04-20T17:00:00Z' ] ];
$form   = [ 'schedule_mode' => 'date', 'start_at' => '2098-01-19T18:00:00Z', 'timezone' => 'Europe/Warsaw', 'participant_user_ids' => [ 14 ], 'publish_activity' => false, 'announcement' => 'Bring your reports.', 'notification_subject' => 'New dates', 'artifacts' => [ [ 'kind' => 'other', 'title' => 'Paper', 'provider' => 'external', 'url' => 'https://example.invalid/paper' ] ] ];
$starts = static fn( $db ) => $db->get_col( 'SELECT start_at FROM wp_iarf_group_meetings ORDER BY id' );

$db = fixture_world();
[ $draft, $publisher, , $receipt ] = fixture_publish( $form + [ 'repeat' => $repeat ] );
fixture_assert( 1 === $db->count( 'iarf_meeting_creation_operations' ) && 1 === $db->count( 'iarf_group_meeting_drafts' ), 'Until the first meeting stands, nothing exists for the further dates.' );
$GLOBALS['fixture_queue'] = [];
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' === $done['state'] && 3 === $done['repeats'] && [] === $done['warnings'], 'The first meeting is complete and says how many follow.' );
fixture_assert( [ '2098-01-19 18:00:00' ] === $starts( $db ) && 3 === count( $GLOBALS['fixture_queue'] ), 'The further meetings are queued, each by itself.' );
$further = $db->get_results( "SELECT * FROM wp_iarf_meeting_creation_operations WHERE operation_id <> {$done['operation_id']} ORDER BY operation_id", ARRAY_A );
foreach ( $further as $row ) {
    $result = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( (int) $row['operation_id'] ) );
    fixture_assert( 'completed' === $result['state'] && 0 === $result['repeats'], 'A further meeting completes and starts no more.' );
    $plan = json_decode( $row['plan_json'], true );
    fixture_assert( ! isset( $plan['effective_payload']['repeat'] ), 'It does not repeat in its turn.' );
    foreach ( [ 'announcement', 'notification_subject', 'publish_activity', 'send_notifications', 'send_email_notifications', 'notify_all', 'artifacts' ] as $field ) fixture_assert( empty( $plan['effective_payload'][ $field ] ), 'Announcement and documents stay with the first: ' . $field );
}
fixture_assert( [ '2098-01-19 18:00:00', '2098-02-16 18:00:00', '2098-03-16 18:00:00', '2098-04-20 17:00:00' ] === $starts( $db ), 'Every date has its meeting, at the hour of its own season.' );
fixture_assert( 4 === $db->count( 'iarf_group_meeting_participants' ) && 1 === $db->count( 'iarf_group_meeting_artifacts' ), 'The people are invited to each, the document is with the first.' );
fixture_assert( [ 'published' ] === array_values( array_unique( $db->get_col( 'SELECT state FROM wp_iarf_group_meeting_drafts' ) ) ), 'No draft is left over.' );
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 4 === $db->count( 'iarf_meeting_creation_operations' ), 'A second run of the first starts nothing again.' );

// The transaction that completes the first meeting fails: nothing of the series is left, and the next run starts it once.
$db = fixture_world();
[ , , , $receipt ] = fixture_publish( $form + [ 'repeat' => $repeat ] );
$db->query( "CREATE TRIGGER second_refused BEFORE INSERT ON wp_iarf_meeting_creation_operations WHEN (SELECT COUNT(*) FROM wp_iarf_meeting_creation_operations) = 2 BEGIN SELECT RAISE(ABORT, 'refused'); END" );
$failed = ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] );
fixture_assert( is_wp_error( $failed ) && 1 === $db->count( 'iarf_meeting_creation_operations' ) && 1 === $db->count( 'iarf_group_meeting_drafts' ) && 1 === $db->count( 'iarf_group_meetings' ), 'A refused write takes the whole series back.' );
$db->query( 'DROP TRIGGER second_refused' );
$db->query( 'UPDATE wp_iarf_meeting_creation_operations SET lease_expires_at = NULL' );
fixture_assert( 3 === fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) )['repeats'] && 1 === $db->count( 'iarf_group_meetings' ), 'The next run completes the first meeting and starts the others.' );

// A date that cannot be published stays a draft and is named.
$db = fixture_world();
$later = new IARF_Meeting_Repeats();
$plans = $later->plans( [ 'operation_id' => 1, 'group_id' => 42, 'actor_id' => 11, 'plan' => [ 'effective_payload' => [ 'schedule_mode' => 'date', 'title' => '', 'repeat' => [ 'also_at' => [ '2098-02-16 18:00:00' ] ] ] ] ] );
$left  = $later->start( [ 'operation_id' => 1, 'group_id' => 42, 'actor_id' => 11 ], $plans );
fixture_assert( [ 'started' => [], 'left' => 1 ] === $left && 'draft' === $db->get_var( 'SELECT state FROM wp_iarf_group_meeting_drafts' ), 'What cannot be published waits as a draft.' );

$announced = [ 'publish_activity' => true, 'send_notifications' => true, 'send_email_notifications' => true, 'notify_all' => true, 'announcement' => 'Come', 'start_at' => '2098-01-19 18:00:00', 'repeat' => [ 'rhythm' => 'monthly', 'also_at' => [ '2098-02-16 18:00:00' ] ] ];
$quiet = $later->plans( [ 'operation_id' => 1, 'group_id' => 42, 'actor_id' => 11, 'plan' => [ 'effective_payload' => fixture_ready_payload( $announced ) ] ] )[0]['report']['effective_payload'];
foreach ( [ 'publish_activity', 'send_notifications', 'send_email_notifications', 'notify_all', 'announcement' ] as $field ) fixture_assert( empty( $quiet[ $field ] ), 'What the first meeting announces, the further one does not: ' . $field );

// What the draft accepts.
$normal = static fn( $value, array $existing = [] ) => IARF_Meeting_Draft_Contract::normalize( [ 'repeat' => $value ], $existing );
fixture_assert( ! array_key_exists( 'repeat', fixture_ok( $normal( null ) ) ) && ! array_key_exists( 'repeat', IARF_Meeting_Draft_Contract::defaults() ), 'A draft that does not repeat has no such field, as before.' );
$kept = fixture_ok( $normal( $repeat ) );
fixture_assert( 3 === count( $kept['repeat']['also_at'] ) && ! array_key_exists( 'repeat', fixture_ok( $normal( null, $kept ) ) ), 'Null takes the repeat away.' );
foreach ( [ 'a rhythm it does not know' => [ 'rhythm' => 'daily' ] + $repeat, 'no rhythm' => [ 'also_at' => $repeat['also_at'] ], 'another field' => $repeat + [ 'until' => 'x' ], 'a word for a date' => [ 'also_at' => [ 'never' ] ] + $repeat, 'an empty date' => [ 'also_at' => [ '' ] ] + $repeat, 'too many' => [ 'also_at' => array_fill( 0, 12, '2098-02-16T18:00:00Z' ) ] + $repeat, 'text' => 'monthly' ] as $what => $value ) {
    fixture_assert( is_wp_error( $normal( $value ) ), 'Refused: ' . $what );
}

// What the plan says about it.
$plan = static fn( array $fields ) => ( new IARF_Meeting_Publication_Plan() )->preview( 42, fixture_ready_payload( $fields + $form ) );
fixture_assert( [ '2098-02-16 18:00:00', '2098-03-16 18:00:00', '2098-04-20 17:00:00' ] === $plan( [ 'repeat' => $repeat ] )['effective_payload']['repeat']['also_at'], 'The dates are written in UTC.' );
foreach ( [ [ '2098-01-19T18:00:00Z' ], [ '2098-03-16T18:00:00Z', '2098-02-16T18:00:00Z' ] ] as $dates ) fixture_assert( [ 'repeat_order' ] === array_column( $plan( [ 'repeat' => [ 'also_at' => $dates ] + $repeat ] )['errors'], 'code' ), 'Dates out of order stop the publication.' );
$undecided = $plan( [ 'repeat' => $repeat, 'schedule_mode' => 'undecided' ] );
fixture_assert( ! isset( $undecided['effective_payload']['repeat'] ), 'Without a set date there is nothing to repeat.' );
fixture_assert( $plan( [] )['preview_hash'] === $plan( [ 'repeat' => null ] )['preview_hash'], 'A publication that waited during an update keeps its plan.' );

// The post names the further dates, in the language of the site and on the meeting's own calendar.
$night = [ 'publish_activity' => true, 'announcement' => '<p>Hello</p>', 'timezone' => 'Asia/Tokyo', 'repeat' => [ 'also_at' => [ '2098-02-16 15:30:00', '2098-03-16 15:30:00' ] ] ];
$GLOBALS['fixture_locales'] = [];
fixture_assert( '<p>Hello</p><p class="iarf-further-dates">Further dates: 17 February 2098, 17 March 2098</p>' === IARF_Meeting_Publication_Plan::post_text( $night ) && [ 'en_GB', 'back' ] === $GLOBALS['fixture_locales'], 'The dates stand under the post text.' );
fixture_assert( '<p>Hello</p>' === IARF_Meeting_Publication_Plan::post_text( [ 'publish_activity' => false ] + $night ) && '<p>Hello</p>' === IARF_Meeting_Publication_Plan::post_text( [ 'repeat' => null ] + $night ), 'Without a post or a repeat the text stays as written.' );
$full = str_repeat( 'a', 4990 );
fixture_assert( $full === IARF_Meeting_Publication_Plan::post_text( [ 'announcement' => $full ] + $night ), 'A text at its limit is not cut for the dates.' );

$warned = static fn( $text ) => array_filter( $plan( [ 'repeat' => $repeat, 'announcement' => $text, 'publish_activity' => true ] )['warnings'], static fn( $warning ) => str_contains( $warning, 'too long' ) );
fixture_assert( [] === $warned( 'Short' ) && 1 === count( $warned( $full ) ), 'The check says when the dates do not fit into the post.' );

// The list of drafts tells which publication has stopped.
$db = fixture_world();
fixture_publish( $form );
$listed = static fn() => fixture_ok( ( new IARF_Meeting_Draft_Service() )->page( 42 ) )['items'][0];
fixture_assert( false === $listed()['stopped'] && 'Europe/Warsaw' === $listed()['timezone'], 'A running publication has not stopped.' );
$db->query( "UPDATE wp_iarf_meeting_creation_operations SET state = 'failed'" );
fixture_assert( true === $listed()['stopped'], 'One that failed waits for somebody.' );
fixture_assert( [] === ( new IARF_Meeting_Creation_Operation_Store() )->stopped( 43 ), 'Another group does not learn of it.' );

echo "Meeting repeats passed.\n";
