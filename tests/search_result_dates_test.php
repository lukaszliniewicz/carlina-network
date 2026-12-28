<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

// The site works in Warsaw time. Meeting starts, message dates and Drive change times are stored in UTC.
function wp_timezone() {
    return new DateTimeZone( 'Europe/Warsaw' );
}
/** Mirrors wp_date(): the timestamp is shown in the given zone, or in the site's zone. */
function wp_date( $format, $timestamp = null, $timezone = null ) {
    $moment = new DateTimeImmutable( '@' . (int) ( $timestamp ?? time() ) );
    return $moment->setTimezone( $timezone ?? wp_timezone() )->format( (string) $format );
}
/** Mirrors date_i18n() for a plain timestamp: the UTC clock is printed as if it were local time. */
function date_i18n( $format, $timestamp ) {
    return gmdate( (string) $format, (int) $timestamp );
}
function get_option( $key, $default = false ) {
    $options = [ 'date_format' => 'Y-m-d', 'time_format' => 'H:i' ];
    return $options[ $key ] ?? $default;
}
function __( $text, $domain = 'default' ) {
    unset( $domain );
    return $text;
}
function _x( $text, $context, $domain = 'default' ) {
    unset( $context, $domain );
    return $text;
}
function _n( $single, $plural, $number, $domain = 'default' ) {
    unset( $domain );
    return (int) $number === 1 ? $single : $plural;
}
function wp_unslash( $value ) {
    return is_string( $value ) ? stripslashes( $value ) : $value;
}
function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function sanitize_text_field( $value ) {
    return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) );
}
function wp_strip_all_tags( $value ) {
    return strip_tags( (string) $value );
}
function strip_shortcodes( $value ) {
    return (string) $value;
}
function apply_filters( $hook, $value ) {
    unset( $hook );
    return $value;
}
function home_url( $path = '' ) {
    return 'https://iarf.test' . $path;
}
function get_avatar_url( $id, $args = [] ) {
    unset( $id, $args );
    return '';
}
function get_current_user_id() {
    return 2;
}
function current_user_can( $capability ) {
    unset( $capability );
    return false;
}
function is_super_admin( $user_id = 0 ) {
    unset( $user_id );
    return false;
}
function iarf_user_approval_status( $user_id ) {
    unset( $user_id );
    return 'approved';
}
class WP_Error {}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

class IARF_Meetings_Service {
    public function search_meetings( $group_id, $term, $limit = 40 ) {
        unset( $group_id, $term, $limit );
        return [ [
            'id'          => 31,
            'title'       => 'Board meeting',
            'description' => '',
            'type_name'   => '',
            'status'      => 'scheduled',
            'timezone'    => 'Europe/Warsaw',
            'start_at'    => '2026-12-28T17:00:00+00:00',
        ] ];
    }
}

/** Answers the messages query with one message sent late on 20 December, UTC. */
class Search_Dates_Test_Database {
    public $prefix = 'wp_';
    public $users = 'wp_users';

    public function esc_like( $text ) {
        return (string) $text;
    }

    public function prepare( $query, ...$args ) {
        unset( $args );
        return (string) $query;
    }

    public function get_results( $query ) {
        if ( ! str_contains( (string) $query, 'm.content' ) ) {
            return [];
        }
        return [ (object) [
            'id'           => 11,
            'thread_id'    => 7,
            'content'      => 'Board papers are ready',
            'created_at'   => '2026-12-20 23:30:00',
            'sender_id'    => 3,
            'subject'      => 'Board',
            'sender_name'  => 'Ana',
        ] ];
    }
}

$GLOBALS['wpdb'] = new Search_Dates_Test_Database();

$base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require $base . '/plain-text.php';
require $base . '/services/class-search-query.php';
require $base . '/services/class-search-access-context.php';
require $base . '/services/class-search-result.php';
require $base . '/services/class-search-provider.php';
require $base . '/services/class-search-provider-base.php';
require $base . '/services/class-search-provider-drive.php';
require $base . '/services/class-search-provider-meetings.php';
require $base . '/services/class-search-provider-messages.php';

/** Exposes the Drive provider's own file formatting, which the Documents and Drive sources share. */
class Search_Dates_Test_Drive_Provider extends IARF_Search_Provider_Drive {
    public function formatted( array $files, IARF_Search_Query $query ) {
        return $this->format_files( $files, $query );
    }
}

function search_dates_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['search_dates_passes'] = $passes;
}

$context = IARF_Search_Access_Context::current();
$query = IARF_Search_Query::from_values( [ 'term' => 'Board' ] );

$group = (object) [ 'id' => 9, 'slug' => 'trustees' ];
$meetings = ( new IARF_Search_Provider_Meetings() )->search( $query, $context, $group );
search_dates_assert( count( $meetings ) === 1, 'the meeting is found by its title' );
search_dates_assert(
    str_contains( $meetings[0]['meta'], '2026-12-28 18:00 CET' ),
    'a meeting time is shown in the meeting\'s own zone and names the zone'
);

$messages = ( new IARF_Search_Provider_Messages() )->search( IARF_Search_Query::from_values( [ 'term' => 'papers' ] ), $context );
search_dates_assert( count( $messages ) === 1, 'the message is found by its text' );
search_dates_assert( $messages[0]['meta'] === '2026-12-21', 'a message sent late in UTC is dated in the site\'s zone' );

$drive = new Search_Dates_Test_Drive_Provider();
$files = $drive->formatted( [ [
    'id'        => 'minutes-file',
    'name'      => 'Board minutes',
    'url'       => 'https://drive.test/minutes-file',
    'mime'      => 'application/pdf',
    'thumbnail' => '',
    'modified'  => '2026-12-20T23:30:00Z',
    'parents'   => [],
] ], IARF_Search_Query::from_values( [ 'term' => 'minutes' ] ) );
search_dates_assert( $files[0]['meta'] === 'Modified 2026-12-21', 'a Drive change time is dated in the site\'s zone' );

echo 'Search result date tests passed (' . (int) $GLOBALS['search_dates_passes'] . " assertions).\n";
