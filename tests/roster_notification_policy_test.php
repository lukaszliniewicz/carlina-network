<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

function add_action( ...$args ): void {}
function is_email( $email ) {
    $email = trim( (string) $email );
    return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
}
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function home_url( $path = '' ): string { return 'https://example.test' . (string) $path; }
function get_site_icon_url( $size = 0 ): string { return 'https://example.test/icon.png'; }
function get_userdata( $user_id ) { return (object) [ 'ID' => (int) $user_id, 'user_email' => $GLOBALS['roster_account_email'] ?? 'member@example.test', 'display_name' => 'Member' ]; }
function groups_get_group( $args ) { return (object) [ 'name' => 'Operations' ]; }
function bp_get_group_url( $group ): string { return 'https://example.test/groups/operations/'; }
function bp_core_current_time(): string { return '2026-08-25 12:00:00'; }
function iarf_email_effective_brand(): array { return [ 'organisation_name' => 'Example Network' ]; }
function iarf_send_html_email( ...$args ): bool { return true; }
function bp_notifications_add_notification( ...$args ): int { return 1; }
function iarf_send_web_push( ...$args ): bool { return true; }

final class IARF_Events_Repository {
    public static object $item;
    public static array $updates = [];

    public static function roster_items_due_for_reminders(): array {
        return [ clone self::$item ];
    }

    public static function mark_roster_roles_notified( $item_id, array $roles, $start_key ): bool {
        self::$updates[] = [ 'item_id' => (int) $item_id, 'roles' => $roles, 'start_key' => (string) $start_key ];
        $participants = json_decode( self::$item->participants, true );
        foreach ( $roles as $role => $user_id ) {
            if ( (int) ( $participants[ $role ]['id'] ?? 0 ) !== (int) $user_id ) continue;
            $participants[ $role ]['notified'] = true;
            $participants[ $role ]['notified_for'] = (string) $start_key;
        }
        self::$item->participants = json_encode( $participants );
        return true;
    }
}

$GLOBALS['roster_email_calls'] = [];
$GLOBALS['roster_delivery_calls'] = [];
$GLOBALS['roster_channel_calls'] = [];
$GLOBALS['roster_delivery_mode'] = 'success';
$GLOBALS['roster_channels'] = [ 'email' => false, 'push' => false, 'in_app' => false ];
$GLOBALS['roster_attempts_exhausted'] = false;

function iarf_send_notification_email( $args ): bool {
    $GLOBALS['roster_email_calls'][] = $args;
    return 'failure' !== $GLOBALS['roster_delivery_mode'];
}

function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $context = 'activity', $force_notify_all = false, $digest_frequency = '' ): bool {
    $GLOBALS['roster_channel_calls'][] = [
        'user_id' => (int) $user_id,
        'channel' => (string) $channel,
        'group_id' => (int) $group_id,
        'context' => (string) $context,
    ];
    return ! empty( $GLOBALS['roster_channels'][ $channel ] );
}

function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ): bool {
    $GLOBALS['roster_delivery_calls'][] = [
        'source_type' => (string) $source_type,
        'source_id' => (int) $source_id,
        'recipient_id' => (int) $recipient_id,
        'channel' => (string) $channel,
    ];
    $callback_result = call_user_func( $callback );
    if ( 'failure' === $GLOBALS['roster_delivery_mode'] && 'email' === $channel ) return false;
    return false !== $callback_result;
}

function iarf_notification_delivery_attempts_exhausted( $source_type, $source_id, $recipient_id, $channel, $maximum_attempts = 5 ): bool {
    return (bool) $GLOBALS['roster_attempts_exhausted'];
}

function __( $text, $domain = '' ) {
    $locale = class_exists( 'IARF_Mail_Locale' ) ? IARF_Mail_Locale::active_locale() : null;
    return $GLOBALS['catalogue'][ $locale ][ $text ] ?? $text;
}
function _x( $text, $context = '', $domain = '' ) { return $text; }
function wp_date( $format, $time, $timezone ) { return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( $timezone )->format( $format ); }
function get_user_meta( $user_id, $key, $single = false ) { return 'locale' === $key ? ( $GLOBALS['user_locale'][ (int) $user_id ] ?? '' ) : ''; }
function get_available_languages() { return [ 'de_DE' ]; }
function iarf_canonical_iana_timezone( string $zone ): string { return in_array( $zone, [ 'UTC', 'Europe/Warsaw', 'America/New_York' ], true ) ? $zone : ''; }
function iarf_member_message_timezone( int $user_id ): array { return $GLOBALS['member_zone'][ $user_id ] ?? [ 'zone' => 'UTC', 'source' => 'utc' ]; }

$GLOBALS['catalogue'] = [];
$GLOBALS['user_locale'] = [];
$GLOBALS['member_zone'] = [];

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/calendar-time.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/roster-reminders.php';

function roster_policy_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Roster notification policy test failed: {$message}\n" );
        exit( 1 );
    }
}

function roster_policy_reset( string $email = 'member@example.test', string $mode = 'success', array $channels = [ 'email' => false, 'push' => false, 'in_app' => false ] ): void {
    // $email is the member's address on the account, which is where the reminder goes. The copy kept on the duty is
    // a different address, so a test shows that the copy is never used.
    $GLOBALS['roster_account_email'] = $email;
    $GLOBALS['roster_email_calls'] = [];
    $GLOBALS['roster_delivery_calls'] = [];
    $GLOBALS['roster_channel_calls'] = [];
    $GLOBALS['roster_delivery_mode'] = $mode;
    $GLOBALS['roster_channels'] = $channels;
    $GLOBALS['roster_attempts_exhausted'] = false;
    IARF_Events_Repository::$updates = [];
    IARF_Events_Repository::$item = (object) [
        'id' => 501,
        'participants' => json_encode( [
            'Coordinator' => [ 'id' => 7, 'name' => 'Member', 'email' => 'copied-at-assignment@example.test' ],
        ] ),
        'reminder_hours_before' => 24,
        'item_date' => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
        'item_end_date' => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
        'group_id' => 12,
        'roster_name' => 'Weekly Operations',
        'item_name' => 'Welcome desk',
        'item_name_singular' => 'Duty',
        'timezone' => 'UTC',
        'container_type' => 'duty_roster',
    ];
}

roster_policy_reset( 'member@example.test', 'success', [ 'email' => false, 'push' => false, 'in_app' => false ] );
iarf_process_roster_reminders();
roster_policy_assert( count( $GLOBALS['roster_email_calls'] ) === 1, 'mandatory roster email is submitted even when optional email preference is off' );
roster_policy_assert( $GLOBALS['roster_email_calls'][0]['stream'] === 'operational_roster', 'roster email uses the operational_roster stream' );
roster_policy_assert( $GLOBALS['roster_email_calls'][0]['to'] === 'member@example.test', 'roster email uses the account\'s current address, not the copy kept on the duty' );
roster_policy_assert( count( array_filter( $GLOBALS['roster_channel_calls'], static fn( $call ) => 'email' === $call['channel'] ) ) === 0, 'mandatory roster email does not consult the optional email channel preference' );
roster_policy_assert( count( $GLOBALS['roster_delivery_calls'] ) === 1 && $GLOBALS['roster_delivery_calls'][0]['channel'] === 'email', 'email delivery uses the existing roster ledger identity' );
roster_policy_assert( count( $GLOBALS['roster_channel_calls'] ) === 2, 'push and in-app preference checks remain in place' );

roster_policy_reset( '', 'success' );
iarf_process_roster_reminders();
roster_policy_assert( count( $GLOBALS['roster_email_calls'] ) === 0, 'missing roster address is not submitted' );
$missing_address_participants = json_decode( IARF_Events_Repository::$item->participants, true );
roster_policy_assert( ( $missing_address_participants['Coordinator']['notified'] ?? false ) === false, 'missing roster address leaves mandatory email retryable' );
roster_policy_assert( count( IARF_Events_Repository::$updates ) === 0, 'missing roster address is not marked complete' );

roster_policy_reset( 'not-an-email', 'success' );
iarf_process_roster_reminders();
roster_policy_assert( count( $GLOBALS['roster_email_calls'] ) === 0, 'invalid roster address is not submitted' );
$invalid_address_participants = json_decode( IARF_Events_Repository::$item->participants, true );
roster_policy_assert( ( $invalid_address_participants['Coordinator']['notified'] ?? false ) === false, 'invalid roster address leaves mandatory email retryable' );
roster_policy_assert( count( IARF_Events_Repository::$updates ) === 0, 'invalid roster address is not marked complete' );

roster_policy_reset( 'member@example.test', 'failure' );
iarf_process_roster_reminders();
$failed_participants = json_decode( IARF_Events_Repository::$item->participants, true );
roster_policy_assert( ( $failed_participants['Coordinator']['notified'] ?? false ) === false, 'kernel or transport failure leaves roster work retryable' );
roster_policy_assert( count( IARF_Events_Repository::$updates ) === 0, 'failed roster email is not marked complete' );

roster_policy_reset( 'member@example.test', 'success' );
$GLOBALS['roster_attempts_exhausted'] = true;
iarf_process_roster_reminders();
$exhausted_participants = json_decode( IARF_Events_Repository::$item->participants, true );
roster_policy_assert( count( $GLOBALS['roster_delivery_calls'] ) === 0 && count( $GLOBALS['roster_email_calls'] ) === 0, 'dead-lettered roster identity performs no sixth transport attempt' );
roster_policy_assert( ( $exhausted_participants['Coordinator']['notified'] ?? false ) === false, 'dead-lettered mandatory roster delivery is not falsely marked notified' );
roster_policy_assert( count( IARF_Events_Repository::$updates ) === 0, 'dead-lettered roster delivery remains visible for operator intervention' );

roster_policy_reset( 'member@example.test', 'success' );
$GLOBALS['roster_delivery_mode'] = 'skip';
iarf_process_roster_reminders();
$skipped_participants = json_decode( IARF_Events_Repository::$item->participants, true );
roster_policy_assert( $skipped_participants['Coordinator']['notified'] === true, 'terminal protected email skip is treated as complete' );
$first_delivery_count = count( $GLOBALS['roster_delivery_calls'] );
iarf_process_roster_reminders();
roster_policy_assert( count( $GLOBALS['roster_delivery_calls'] ) === $first_delivery_count, 'terminal protected email skip does not loop on the next cron run' );

// A duty reminder is written in the member's language.
$GLOBALS['catalogue'] = [ 'de_DE' => [
    'Upcoming Volunteer Roster: %s' => 'Freiwilligen-Dienstplan: %s',
    'Dear %s,' => 'Liebe/r %s,',
    'Item:' => 'Einsatz:',
] ];
$GLOBALS['user_locale'] = [ 7 => 'de_DE' ];
roster_policy_reset( 'member@example.test', 'success' );
iarf_process_roster_reminders();
$german_mail = $GLOBALS['roster_email_calls'][0] ?? [];
roster_policy_assert( str_starts_with( (string) ( $german_mail['subject'] ?? '' ), 'Freiwilligen-Dienstplan: ' ), 'the duty e-mail subject follows the member language' );
roster_policy_assert( str_contains( (string) ( $german_mail['content'] ?? '' ), 'Liebe/r Member,' ) && str_contains( (string) ( $german_mail['content'] ?? '' ), 'Einsatz:' ), 'the duty e-mail body follows the member language' );
$GLOBALS['user_locale'] = [];
$GLOBALS['catalogue'] = [];

// Two duties held by one person are each reminded, with their own ledger entry.
roster_policy_reset( 'member@example.test', 'success' );
IARF_Events_Repository::$item->participants = json_encode( [
    'Coordinator' => [ 'id' => 7, 'name' => 'Member', 'email' => 'member@example.test' ],
    'Assistant' => [ 'id' => 7, 'name' => 'Member', 'email' => 'member@example.test' ],
] );
iarf_process_roster_reminders();
$duty_identities = array_map(
    static fn( $call ) => $call['source_id'],
    array_filter( $GLOBALS['roster_delivery_calls'], static fn( $call ) => 'email' === $call['channel'] )
);
roster_policy_assert( count( $duty_identities ) === 2 && count( array_unique( $duty_identities ) ) === 2, 'a second role of the same person gets its own reminder' );

// A duty already reminded for its start is not reminded again; once it moves, it is.
roster_policy_reset( 'member@example.test', 'success' );
iarf_process_roster_reminders();
$first_reminders = count( $GLOBALS['roster_email_calls'] );
roster_policy_assert( $first_reminders === 1, 'a duty is reminded once for its start' );
iarf_process_roster_reminders();
roster_policy_assert( count( $GLOBALS['roster_email_calls'] ) === $first_reminders, 'a duty already reminded for its start is not reminded again' );
IARF_Events_Repository::$item->item_date = gmdate( 'Y-m-d H:i:s', time() - 1800 );
iarf_process_roster_reminders();
roster_policy_assert( count( $GLOBALS['roster_email_calls'] ) === $first_reminders + 1, 'a moved duty is reminded for its new start' );

// A mark made before starts were recorded still stands.
roster_policy_reset( 'member@example.test', 'success' );
IARF_Events_Repository::$item->participants = json_encode( [
    'Coordinator' => [ 'id' => 7, 'name' => 'Member', 'email' => 'member@example.test', 'notified' => true ],
] );
iarf_process_roster_reminders();
roster_policy_assert( count( $GLOBALS['roster_email_calls'] ) === 0, 'a mark made before starts were recorded still stands' );

// An event time reads in the member's zone first, with the item's own clock time in brackets.
$GLOBALS['member_zone'] = [ 7 => [ 'zone' => 'America/New_York', 'source' => 'calendar' ] ];
roster_policy_reset( 'member@example.test', 'success' );
IARF_Events_Repository::$item->container_type = 'schedule';
iarf_process_roster_reminders();
$zoned_mail = $GLOBALS['roster_email_calls'][0] ?? [];
roster_policy_assert( preg_match( '/(EST|EDT) to .*\(.*UTC\)/', (string) ( $zoned_mail['content'] ?? '' ) ) === 1, 'an event time names the member zone first and the item zone in brackets' );
$GLOBALS['member_zone'] = [];

// A member who changed the address on the account gets the reminder at the new one.
roster_policy_reset( 'changed@example.test', 'success' );
iarf_process_roster_reminders();
roster_policy_assert( ( $GLOBALS['roster_email_calls'][0]['to'] ?? '' ) === 'changed@example.test', 'after a change of address the reminder goes to the new address' );

// A role without an account is never mailed, whatever address is typed for it.
roster_policy_reset( 'member@example.test', 'success' );
IARF_Events_Repository::$item->participants = json_encode( [
    'Guest' => [ 'name' => 'Typed guest', 'email' => 'guest@example.test' ],
] );
iarf_process_roster_reminders();
roster_policy_assert( count( $GLOBALS['roster_email_calls'] ) === 0, 'a role without an account is not mailed' );
roster_policy_assert( count( $GLOBALS['roster_channel_calls'] ) === 0 && count( $GLOBALS['roster_delivery_calls'] ) === 0, 'and no channel is used for it' );

echo "Roster notification policy test passed.\n";
