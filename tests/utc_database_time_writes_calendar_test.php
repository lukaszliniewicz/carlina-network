<?php

declare(strict_types=1);

// Calendar events, subscriptions, reminders, rosters and their readers: every write that the
// database would otherwise fill, or that is stamped with the site clock, must carry the UTC time,
// and the sitemap and SEO readers must read those values back as UTC. The site zone is Warsaw
// here, so a local value is one or two hours away from UTC.
date_default_timezone_set( 'Europe/Warsaw' );

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );

$calendar_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events';

/** Stands in for wpdb: records every write and answers the reads the calendar writers make. */
final class Calendar_UTC_Test_Wpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';
    public string $users = 'wp_users';
    /** @var array<int, array<string, mixed>> */
    public array $writes = [];
    /** @var array<string, object|null> Rows returned by get_row() when the SQL names the table suffix. */
    public array $rows = [];
    /** @var array<string, array<int, object>> Rows returned by get_results() when the SQL names the table suffix. */
    public array $resultRows = [];
    /** @var array<string, mixed> Values returned by get_var() when the SQL names the table suffix. */
    public array $vars = [];
    /** wpdb semantics: the setter returns the previous setting. */
    public bool $suppressed = false;

    public function insert( $table, $data, $format = null ) {
        $this->writes[] = [ 'op' => 'insert', 'table' => (string) $table, 'data' => $data, 'format' => $format ];
        $this->insert_id = 9;
        return 1;
    }

    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        $this->writes[] = [ 'op' => 'update', 'table' => (string) $table, 'data' => $data, 'where' => $where, 'format' => $format ];
        return 1;
    }

    public function delete( $table, $where, $format = null ) {
        $this->writes[] = [ 'op' => 'delete', 'table' => (string) $table, 'where' => $where ];
        return 1;
    }

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        return preg_replace_callback(
            '/%(%|s|d|f|i)/',
            function ( array $m ) use ( &$index, $args ): string {
                if ( '%' === $m[1] ) return '%';
                $value = $args[ $index++ ] ?? null;
                if ( 'i' === $m[1] ) return '`' . (string) $value . '`';
                if ( 'd' === $m[1] ) return (string) (int) $value;
                if ( 'f' === $m[1] ) return (string) (float) $value;
                return "'" . addslashes( (string) $value ) . "'";
            },
            (string) $query
        );
    }

    public function query( $sql ) {
        $this->writes[] = [ 'op' => 'query', 'sql' => (string) $sql ];
        return 1;
    }

    public function get_row( $query = null, $output = null, $y = 0 ) {
        foreach ( $this->rows as $suffix => $row ) {
            if ( str_contains( (string) $query, $suffix ) ) return $row;
        }
        return null;
    }

    public function get_results( $query = null, $output = null ) {
        foreach ( $this->resultRows as $suffix => $rows ) {
            if ( str_contains( (string) $query, $suffix ) ) return $rows;
        }
        return [];
    }

    public function get_var( $query = null, $x = 0, $y = 0 ) {
        $sql = (string) $query;
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) return $m[1];
        foreach ( $this->vars as $suffix => $value ) {
            if ( str_contains( $sql, $suffix ) ) return $value;
        }
        return str_contains( $sql, 'GET_LOCK' ) || str_contains( $sql, 'RELEASE_LOCK' ) ? 1 : 0;
    }

    public function get_col( $query = null, $x = 0 ) { return []; }
    public function suppress_errors( $suppress = true ) {
        $previous = $this->suppressed;
        $this->suppressed = (bool) $suppress;
        return $previous;
    }
}

$GLOBALS['wpdb'] = new Calendar_UTC_Test_Wpdb();

/** The writes of one table (matched by its suffix) and, optionally, of one operation. */
function calendar_writes( string $suffix, ?string $op = null ): array {
    return array_values( array_filter(
        $GLOBALS['wpdb']->writes,
        static fn( array $w ): bool => str_ends_with( (string) ( $w['table'] ?? '' ), $suffix )
            && ( null === $op || ( $w['op'] ?? '' ) === $op )
    ) );
}

function calendar_last( string $suffix, string $op ): array {
    $writes = calendar_writes( $suffix, $op );
    return $writes ? $writes[ count( $writes ) - 1 ] : [];
}

/** A stamp is UTC when it reads as the current instant in UTC; the local clock is one or two hours away. */
function calendar_is_utc_now( mixed $stamp ): bool {
    if ( ! is_string( $stamp ) || '' === $stamp ) return false;
    $seconds = strtotime( $stamp . ' UTC' );
    return false !== $seconds && abs( $seconds - time() ) <= 120;
}

/** The row wpdb writes: formats are used in order, and the first format is reused once they run out. */
function calendar_effective_row( array $data, array $formats ): array {
    $queue = array_values( $formats );
    $first = $queue[0] ?? '%s';
    $row = [];
    foreach ( $data as $column => $value ) {
        $format = array_shift( $queue ) ?: $first;
        $row[ $column ] = match ( $format ) {
            '%d' => (int) $value,
            '%f' => (float) $value,
            default => (string) $value,
        };
    }
    return $row;
}

$calendar_checks = 0;
$calendar_failures = [];
function calendar_check( bool $ok, string $message ): void {
    global $calendar_checks, $calendar_failures;
    $calendar_checks++;
    if ( ! $ok ) $calendar_failures[] = $message;
}

// WordPress functions the calendar classes call. The site zone is Warsaw, as WordPress
// reads the stored UTC values, so the reader stubs follow WordPress's own conversions.
final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}
class WP_Sitemaps_Provider {}
class WP_REST_Controller {}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function absint( mixed $value ): int { return abs( (int) $value ); }
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); }
function wp_timezone(): DateTimeZone { return new DateTimeZone( 'Europe/Warsaw' ); }
function get_date_from_gmt( string $string, string $format = 'Y-m-d H:i:s' ): string {
    $datetime = date_create( $string, new DateTimeZone( 'UTC' ) );
    if ( false === $datetime ) return gmdate( $format, 0 );
    $datetime->setTimezone( wp_timezone() );
    return $datetime->format( $format );
}
function mysql2date( string $format, string $date, bool $translate = true ): string|false {
    if ( '' === $date ) return false;
    $datetime = date_create( $date, wp_timezone() );
    return false === $datetime ? false : $datetime->format( $format );
}
function is_email( mixed $email ): bool { return false !== filter_var( (string) $email, FILTER_VALIDATE_EMAIL ); }
function sanitize_email( mixed $email ): string { return (string) filter_var( (string) $email, FILTER_SANITIZE_EMAIL ); }
function sanitize_text_field( mixed $value ): string { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ?? '' ); }
function sanitize_textarea_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_title( mixed $value ): string { return strtolower( trim( preg_replace( '/[^a-zA-Z0-9]+/', '-', (string) $value ) ?? '', '-' ) ); }
function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?? ''; }
function esc_url_raw( mixed $value ): string { return (string) $value; }
function wp_strip_all_tags( mixed $value ): string { return strip_tags( (string) $value ); }
function wp_generate_password( int $length = 12, bool $special = true, bool $extra = false ): string { return str_repeat( 'a', $length ); }
function wp_generate_uuid4(): string { return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( random_bytes( 16 ) ), 4 ) ); }
function wp_slash( mixed $value ): mixed { return is_string( $value ) ? addslashes( $value ) : $value; }
function get_bloginfo( string $show = '' ): string { return 'Network'; }
function home_url( string $path = '' ): string { return 'https://network.example.test' . $path; }
function __( string $text, string $domain = 'default' ): string { return $text; }
function esc_html( mixed $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_attr( mixed $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
function do_action( string $hook, mixed ...$args ): void {}
function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool { return true; }
function add_filter( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool { return true; }
function get_option( string $option, mixed $default = false ): mixed { return $default; }
function update_option( string $option, mixed $value, bool|string|null $autoload = null ): bool { return true; }
function add_option( string $option, mixed $value = '', string $deprecated = '', bool|string $autoload = true ): bool { return true; }
function delete_option( string $option ): bool { return true; }
function wp_schedule_single_event( int $timestamp, string $hook, array $args = [], bool $wp_error = false ): bool { return true; }
function wp_next_scheduled( string $hook, array $args = [] ): int|false { return false; }
function wp_unschedule_event( int $timestamp, string $hook, array $args = [], bool $wp_error = false ): bool { return true; }
function wp_cache_get( mixed $key, string $group = '', bool $force = false, ?bool &$found = null ): mixed { $found = false; return false; }
function wp_cache_set( mixed $key, mixed $data, string $group = '', int $expire = 0 ): bool { return true; }
function wp_cache_delete( mixed $key, string $group = '' ): bool { return true; }
function get_current_user_id(): int { return 3; }
function get_user_by( string $field, mixed $value ): bool { return false; }
function iarf_cal_bump_public_cache_version(): void {}
function iarf_canonical_iana_timezone( string $timezone ): string { return in_array( $timezone, timezone_identifiers_list(), true ) ? $timezone : ""; }

require_once $calendar_root . '/calendar/includes/class-iarf-cal-database.php';
require_once $calendar_root . '/calendar/includes/class-iarf-cal-worship-relation.php';
require_once $calendar_root . '/calendar/includes/class-iarf-cal-seo.php';
require_once $calendar_root . '/class-events-repository.php';
require_once $calendar_root . '/calendar/includes/rest-api/class-iarf-cal-rest-taxonomies-controller.php';

$wpdb = $GLOBALS['wpdb'];

// Events: the database filled created_at and updated_at, and a row update stamped updated_at.
$defer = new ReflectionProperty( IARF_Cal_Database::class, 'defer_event_effects' );
$defer->setValue( null, true );

IARF_Cal_Database::insert_event( [
    'title' => 'Hall concert',
    'slug' => 'hall-concert',
    'start_date' => '2027-01-10 18:00:00',
    'event_type' => 'single',
    'status' => 'published',
] );
$insert = calendar_last( 'iarf_cal_events', 'insert' );
calendar_check( calendar_is_utc_now( $insert['data']['created_at'] ?? null ), 'event insert created_at is the UTC time' );
calendar_check( calendar_is_utc_now( $insert['data']['updated_at'] ?? null ), 'event insert updated_at is the UTC time' );

$wpdb->writes = [];
IARF_Cal_Database::update_event( 7, [ 'title' => 'Hall concert, moved' ] );
$update = calendar_last( 'iarf_cal_events', 'update' );
calendar_check( calendar_is_utc_now( $update['data']['updated_at'] ?? null ), 'event update stamps updated_at in UTC' );

$wpdb->writes = [];
IARF_Cal_Database::update_event( 7, [ 'status' => 'cancelled' ] );
$children = calendar_last( 'iarf_cal_events', 'update' );
calendar_check( calendar_is_utc_now( $children['data']['updated_at'] ?? null ), 'cancelling an event stamps its sessions in UTC' );

// Widgets, subscriptions, reminders, notifications and rosters.
$wpdb->writes = [];
IARF_Cal_Database::save_widget( [ 'name' => 'Upcoming', 'config' => '{}' ] );
calendar_check( calendar_is_utc_now( calendar_last( 'iarf_cal_widgets', 'insert' )['data']['created_at'] ?? null ), 'widget insert created_at is the UTC time' );

$wpdb->writes = [];
IARF_Cal_Database::add_or_update_subscription( 'reader@example.test', [], [], 'UTC', 0 );
$subscription = calendar_last( 'iarf_cal_subscriptions', 'insert' );
calendar_check( calendar_is_utc_now( $subscription['data']['created_at'] ?? null ), 'subscription insert created_at is the UTC time' );
calendar_check( calendar_is_utc_now( $subscription['data']['updated_at'] ?? null ), 'subscription insert updated_at is the UTC time' );

$wpdb->writes = [];
$wpdb->vars = [ 'iarf_cal_subscriptions' => 5 ];
IARF_Cal_Database::add_or_update_subscription( 'reader@example.test', [], [], 'UTC', 0 );
calendar_check( calendar_is_utc_now( calendar_last( 'iarf_cal_subscriptions', 'update' )['data']['updated_at'] ?? null ), 'subscription update stamps updated_at in UTC' );

$wpdb->writes = [];
$wpdb->vars = [];
IARF_Cal_Database::add_notification( 5, 'reader@example.test', 0, '2027-01-09 17:00:00' );
calendar_check( calendar_is_utc_now( calendar_last( 'iarf_cal_notifications', 'insert' )['data']['created_at'] ?? null ), 'notification insert created_at is the UTC time' );

$wpdb->writes = [];
IARF_Cal_Database::create_or_update_roster( [ 'group_id' => 9, 'title' => 'Stewards' ] );
$roster = calendar_last( 'iarf_cal_rosters', 'insert' );
calendar_check( calendar_is_utc_now( $roster['data']['created_at'] ?? null ) && calendar_is_utc_now( $roster['data']['updated_at'] ?? null ), 'roster insert carries the UTC time' );

$wpdb->writes = [];
IARF_Cal_Database::save_roster_item( [ 'roster_id' => 3, 'title' => 'Sunday' ] );
$item = calendar_last( 'iarf_cal_roster_items', 'insert' );
calendar_check( calendar_is_utc_now( $item['data']['created_at'] ?? null ) && calendar_is_utc_now( $item['data']['updated_at'] ?? null ), 'roster item insert carries the UTC time' );

$wpdb->writes = [];
IARF_Cal_Database::save_roster_item( [ 'id' => 4, 'title' => 'Sunday, second service' ] );
calendar_check( calendar_is_utc_now( calendar_last( 'iarf_cal_roster_items', 'update' )['data']['updated_at'] ?? null ), 'roster item update stamps updated_at in UTC' );

// Repositories: the roster participants and the personal-data erasure.
$wpdb->writes = [];
IARF_Events_Repository::update_roster_item_participants( 4, [ 'host' => [ 'id' => 3 ] ] );
calendar_check( calendar_is_utc_now( calendar_last( 'iarf_cal_roster_items', 'update' )['data']['updated_at'] ?? null ), 'roster participants update stamps updated_at in UTC' );

$wpdb->writes = [];
$wpdb->resultRows = [ 'iarf_cal_events' => [ [ 'id' => 7, 'allowed_users' => '3,8' ] ] ];
IARF_Events_Repository::erase_personal_data( 3, 'reader@example.test' );
$erased = array_values( array_filter( $wpdb->writes, static fn( array $w ): bool => 'update' === $w['op'] ) );
$unstamped = array_filter( $erased, static fn( array $w ): bool => ! calendar_is_utc_now( $w['data']['updated_at'] ?? null ) );
calendar_check( count( $erased ) >= 4 && 0 === count( $unstamped ), 'personal-data erasure stamps updated_at in UTC on every changed row' );

// Statements written as SQL: the first one that contains every given text.
function calendar_statement( string ...$texts ): string {
    foreach ( $GLOBALS['wpdb']->writes as $write ) {
        $sql = trim( (string) preg_replace( '/\s+/', ' ', (string) ( $write['sql'] ?? '' ) ) );
        if ( '' !== $sql && [] === array_filter( $texts, static fn( string $text ): bool => ! str_contains( $sql, $text ) ) ) return $sql;
    }
    return '';
}

// Trashing moves updated_at only on the rows whose status changes, as the database did.
$wpdb->rows = [ 'iarf_cal_events' => (object) [ 'id' => 7, 'event_type' => 'session', 'parent_id' => 0, 'status' => 'approved' ] ];
foreach ( [ 'trash_event' => 'trash' ] as $method => $status ) {
    $wpdb->writes = [];
    IARF_Cal_Database::$method( 7 );
    calendar_check(
        '' !== calendar_statement( "SET updated_at = CASE WHEN status = '{$status}' THEN updated_at ELSE UTC_TIMESTAMP() END, status = '{$status}' WHERE id IN (7)" ),
        "{$method} stamps the changed rows in UTC"
    );
}
$wpdb->rows = [];

$wpdb->writes = [];
$wpdb->resultRows = [ 'iarf_cal_subscriptions' => [ (object) [ 'subscription_id' => 4, 'account_id' => 3, 'accounts' => 1 ] ] ];
IARF_Cal_Database::link_legacy_subscriptions( true );
calendar_check( '' !== calendar_statement( 'SET user_id = 3, updated_at = UTC_TIMESTAMP() WHERE id = 4' ), 'linking a subscription to its account stamps it in UTC' );
$wpdb->resultRows = [];

// Reminders made by rule are inserted from a selection, so the time is part of the selected row.
$window = new ReflectionMethod( IARF_Cal_Database::class, 'insert_window_rows' );
foreach ( [ 'group', 'individual' ] as $kind ) {
    $wpdb->writes = [];
    $window->invoke( null, (object) [ 'id' => 7, 'start_date' => '2030-01-10 18:00:00', 'working_group_id' => 9, 'category_id' => 2, 'organisers' => '' ], $kind, 60, time() );
    calendar_check( '' !== calendar_statement( 'by_rule, status, created_at) SELECT', "'{$kind}', 1, 'pending', UTC_TIMESTAMP() FROM" ), "a {$kind} reminder made by rule carries the UTC time" );
}

$wpdb->writes = [];
( new ReflectionMethod( IARF_Cal_Database::class, 'migrate_legacy_unsubscribe_tokens' ) )->invoke( null );
calendar_check( '' !== calendar_statement( "SET legacy_row.token = '', legacy_row.updated_at = UTC_TIMESTAMP()" ), 'clearing an old unsubscribe token stamps the subscription in UTC' );

$wpdb->writes = [];
IARF_Events_Repository::sync_actor_subscription_timezone( 3, 'reader@example.test', 'Europe/Warsaw' );
foreach ( [ 'subscriptions', 'reminder_subscriptions' ] as $suffix ) {
    calendar_check(
        '' !== calendar_statement( "UPDATE wp_iarf_cal_{$suffix} SET updated_at = CASE WHEN timezone = 'Europe/Warsaw' THEN updated_at ELSE UTC_TIMESTAMP() END, timezone = 'Europe/Warsaw' WHERE user_id = 3 OR email = 'reader@example.test'" ),
        "a changed time zone stamps {$suffix} in UTC"
    );
}

$wpdb->writes = [];
$wpdb->resultRows = [ 'iarf_cal_reminder_subscriptions' => [ (object) [ 'id' => 4, 'organisers' => 'Youth,Choir' ] ] ];
$rename = new ReflectionMethod( IARF_Cal_REST_Taxonomies_Controller::class, 'rename_organiser_in_filter_table' );
$rename->invoke( new IARF_Cal_REST_Taxonomies_Controller(), 'wp_iarf_cal_reminder_subscriptions', 'Choir', 'Singers' );
$renamed = calendar_last( 'iarf_cal_reminder_subscriptions', 'update' );
calendar_check( 'Youth,Singers' === ( $renamed['data']['organisers'] ?? null ) && calendar_is_utc_now( $renamed['data']['updated_at'] ?? null ), 'renaming an organiser stamps the saved filters in UTC' );
$wpdb->resultRows = [];

// Readers: a stored UTC time is shown as that instant, not as the Warsaw wall clock.
calendar_check(
    '2026-12-26T11:00:00+01:00' === iarf_cal_event_translation_lastmod( '2026-12-26 10:00:00', '' ),
    'sitemap lastmod reads the stored UTC time as the instant 10:00 UTC'
);
calendar_check(
    '2026-12-26T13:00:00+01:00' === iarf_cal_event_translation_lastmod( '2026-12-26 10:00:00', '2026-12-26 12:00:00' ),
    'sitemap lastmod keeps the later translation time, read as UTC'
);

// Worship links: the formats follow the columns they describe. wpdb reuses the first format once
// the list runs out, so a time column written ahead of the link columns stored offering_id as 0.
require_once dirname( $calendar_root, 2 ) . '/class-database-transaction-control.php';
$GLOBALS['wpdb']->vars['@@session.autocommit'] = 1; // an idle session; the savepoint probe then reports the writer's transaction as open
$wpdb->writes = [];
$link_result = IARF_Cal_Worship_Relation::replace_event_links( 42, [ [ 'entity_id' => 7, 'offering_id' => 'offering-alpha', 'languages' => [ 'en' ] ] ] );
$link_inserts = calendar_writes( 'iarf_cal_worship_links', 'insert' );
calendar_check( true === $link_result && 1 === count( $link_inserts ), 'worship links: one row is written for the link' );
$link_row = $link_inserts ? calendar_effective_row( $link_inserts[0]['data'], (array) ( $link_inserts[0]['format'] ?? [] ) ) : [];
calendar_check( 'offering-alpha' === ( $link_row['offering_id'] ?? null ), 'worship links: offering_id is stored as text' );
calendar_check( 'en' === ( $link_row['language_codes'] ?? null ), 'worship links: language_codes is stored as text' );
calendar_check( 42 === (int) ( $link_row['event_id'] ?? 0 ) && 7 === (int) ( $link_row['entity_id'] ?? 0 ), 'worship links: event and entity ids are stored as integers' );
calendar_check( calendar_is_utc_now( $link_row['created_at'] ?? null ), 'worship links: created_at is the UTC time' );
calendar_check( calendar_is_utc_now( $link_row['updated_at'] ?? null ), 'worship links: updated_at is the UTC time' );

if ( $calendar_failures ) {
    foreach ( $calendar_failures as $failure ) {
        fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
    }
    fwrite( STDERR, count( $calendar_failures ) . ' of ' . $calendar_checks . ' checks failed.' . PHP_EOL );
    exit( 1 );
}

echo "Calendar UTC writes passed ({$calendar_checks} checks).\n";
