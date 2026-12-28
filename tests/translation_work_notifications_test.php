<?php
/**
 * Translation work notifications: hooks fired exactly as Site Platform
 * fires them, payloads validated against the vendored review contract
 * before firing, delivery through a faithful ledger stub.
 *
 * The due payload is validated against the vendored
 * `$defs.assignment_due` definition and the vendored
 * `assignment_due.json` example (Part B of TR-14).
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) define( 'MINUTE_IN_SECONDS', 60 );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

$translation_work_mode = $GLOBALS['argv'][1] ?? '';

$GLOBALS['tw_users'] = [];
$GLOBALS['tw_grants'] = [];
$GLOBALS['tw_admins'] = [ 1, 8 ];
$GLOBALS['tw_inactive'] = [];
$GLOBALS['tw_unapproved'] = [];
$GLOBALS['tw_in_app_disabled'] = [];
$GLOBALS['tw_locales'] = [];
$GLOBALS['tw_locale'] = 'en_US';
$GLOBALS['tw_locale_stack'] = [];
$GLOBALS['tw_scheduled'] = [];
$GLOBALS['tw_schedule_history'] = [];
$GLOBALS['tw_emails'] = [];
$GLOBALS['tw_in_app'] = [];
$GLOBALS['tw_notification_meta'] = [];
$GLOBALS['tw_next_notification_id'] = 100;
$GLOBALS['tw_ledger'] = [];
$GLOBALS['tw_email_mode'] = 'ok';
$GLOBALS['tw_bp_mode'] = 'ok';
$GLOBALS['tw_date_format'] = 'j F Y';
$GLOBALS['tw_grant_counter'] = 0;

class WP_Error {
    public function __construct( public string $code = '', public string $message = '' ) {}
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ) {
    if ( 'iarf-network' === $domain && 'pl_PL' === $GLOBALS['tw_locale'] ) return '[pl]' . $text;
    return $text;
}
function __return_false(): bool { return false; }
function _x( $text, $context, $domain = '' ) {
    unset( $context, $domain );
    $formats = [
        'en_US' => 'j F Y',
        'pl_PL' => 'j F Y',
        'de_DE_formal' => 'j. F Y',
        'nl_NL' => 'j F Y',
        'hu_HU' => 'Y. F j.',
        'ja' => 'Y年n月j日',
        'hi_IN' => 'j F Y',
    ];
    return $formats[ $GLOBALS['tw_locale'] ] ?? $text;
}
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ): string { return trim( (string) $value ); }
function esc_url_raw( $value ): string { return trim( (string) $value ); }
function wp_strip_all_tags( $value ): string {
    $value = preg_replace( '/<(script|style)[^>]*>.*?<\/\1>/is', '', (string) $value ) ?? (string) $value;
    return trim( preg_replace( '/\s+/', ' ', strip_tags( $value ) ) ?? '' );
}
function sanitize_text_field( $value ): string { return wp_strip_all_tags( $value ); }
function home_url( $path = '' ): string { return 'https://example.test' . (string) $path; }
function get_userdata( $user_id ) { return $GLOBALS['tw_users'][ (int) $user_id ] ?? null; }
function get_current_user_id(): int { return 1; }
function current_time( $type, $gmt = false ): string { return '2026-12-12 12:00:00'; }
function get_user_locale( $user_id = 0 ): string { return $GLOBALS['tw_locales'][ (int) $user_id ] ?? 'en_US'; }
function switch_to_locale( $locale ): bool {
    $GLOBALS['tw_locale_stack'][] = $GLOBALS['tw_locale'];
    $GLOBALS['tw_locale'] = (string) $locale;
    return true;
}
function restore_previous_locale(): void {
    $previous = array_pop( $GLOBALS['tw_locale_stack'] );
    if ( is_string( $previous ) ) $GLOBALS['tw_locale'] = $previous;
}
function get_option( $key, $default = false ) {
    return 'date_format' === $key ? $GLOBALS['tw_date_format'] : $default;
}
function wp_date( $format, $timestamp, $timezone = null ): string {
    $date = new DateTimeImmutable( '@' . (int) $timestamp );
    if ( $timezone instanceof DateTimeZone ) $date = $date->setTimezone( $timezone );
    return $date->format( (string) $format );
}
function is_email( $email ) {
    $email = trim( (string) $email );
    return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
}
function get_users( $args = [] ) {
    $ids = $GLOBALS['tw_admins'];
    $number = isset( $args['number'] ) ? (int) $args['number'] : 0;
    if ( $number > 0 ) $ids = array_slice( $ids, 0, $number );
    return ( 'ID' === ( $args['fields'] ?? '' ) ) ? array_values( $ids ) : $ids;
}
function bp_core_current_time(): string { return '2026-12-12 12:00:00'; }
function bp_core_get_user_displayname( $user_id ): string {
    $user = get_userdata( $user_id );
    return is_object( $user ) ? (string) ( $user->display_name ?? '' ) : '';
}
function bp_notifications_add_notification( $payload ) {
    if ( 'fail' === $GLOBALS['tw_bp_mode'] ) return false;
    $id = $GLOBALS['tw_next_notification_id']++;
    $GLOBALS['tw_in_app'][ $id ] = $payload;
    $GLOBALS['wpdb']->notification_rows[ $id ] = (int) ( $payload['user_id'] ?? 0 );
    return $id;
}
function bp_notifications_update_meta( $notification_id, $meta_key, $meta_value ): bool {
    $GLOBALS['tw_notification_meta'][ (int) $notification_id ][ (string) $meta_key ] = $meta_value;
    return true;
}
function bp_notifications_get_meta( $notification_id = 0, $meta_key = '', $single = true ) {
    return $GLOBALS['tw_notification_meta'][ (int) $notification_id ][ (string) $meta_key ] ?? null;
}
function iarf_notification_user_is_active( $user_id ): bool {
    return isset( $GLOBALS['tw_users'][ (int) $user_id ] ) && ! in_array( (int) $user_id, $GLOBALS['tw_inactive'], true );
}
function iarf_user_is_approved( $user_id ): bool {
    return ! in_array( (int) $user_id, $GLOBALS['tw_unapproved'], true );
}
function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $context = 'activity', $force_notify_all = false, $digest_frequency = '' ): bool {
    unset( $group_id, $context, $force_notify_all, $digest_frequency );
    if ( 'in_app' === $channel && in_array( (int) $user_id, $GLOBALS['tw_in_app_disabled'], true ) ) return false;
    return true;
}
function wp_json_encode( $data ) { return json_encode( $data ); }
function iarf_notification_schedule_action( $hook, $args, $delay = 0, $group = 'iarf-notifications' ): bool {
    if ( strlen( (string) json_encode( $args ) ) > 8000 ) throw new RuntimeException( 'Action Scheduler refuses arguments over 8000 characters' );
    foreach ( $GLOBALS['tw_scheduled'] as $pending ) {
        if ( $pending['hook'] === $hook && $pending['args'] == $args ) return true;
    }
    $entry = [ 'hook' => $hook, 'args' => $args, 'delay' => (int) $delay, 'group' => $group ];
    $GLOBALS['tw_scheduled'][] = $entry;
    $GLOBALS['tw_schedule_history'][] = $entry;
    return true;
}
function tw_ledger_key( string $source_type, int $source_id, int $recipient_id, string $channel ): string {
    return implode( '|', [ $source_type, $source_id, $recipient_id, $channel ] );
}
function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ): bool {
    $key = tw_ledger_key( (string) $source_type, (int) $source_id, (int) $recipient_id, (string) $channel );
    $row = $GLOBALS['tw_ledger'][ $key ] ?? null;
    if ( is_array( $row ) && in_array( $row['status'], [ 'sent', 'skipped' ], true ) ) return true;
    if ( is_array( $row ) && 'processing' === $row['status'] ) return true;
    $attempts = is_array( $row ) ? (int) $row['attempts'] + 1 : 1;
    $GLOBALS['tw_ledger'][ $key ] = [ 'status' => 'processing', 'attempts' => $attempts ];
    try {
        $result = call_user_func( $callback );
    } catch ( Throwable $error ) {
        unset( $error );
        $GLOBALS['tw_ledger'][ $key ] = [ 'status' => 'failed', 'attempts' => $attempts ];
        return false;
    }
    $success = false !== $result;
    $GLOBALS['tw_ledger'][ $key ] = [ 'status' => $success ? 'sent' : 'failed', 'attempts' => $attempts ];
    return $success;
}
function iarf_notification_delivery_attempts_exhausted( $source_type, $source_id, $recipient_id, $channel, $maximum_attempts = 5 ): bool {
    $row = $GLOBALS['tw_ledger'][ tw_ledger_key( (string) $source_type, (int) $source_id, (int) $recipient_id, (string) $channel ) ] ?? null;
    return is_array( $row ) && 'failed' === $row['status'] && (int) $row['attempts'] >= (int) $maximum_attempts;
}
function iarf_notification_delivery_is_terminal( $source_type, $source_id, $recipient_id, $channel ): bool {
    $row = $GLOBALS['tw_ledger'][ tw_ledger_key( (string) $source_type, (int) $source_id, (int) $recipient_id, (string) $channel ) ] ?? null;
    return is_array( $row ) && in_array( $row['status'], [ 'sent', 'skipped' ], true );
}
function iarf_send_notification_email( $args ): bool {
    $GLOBALS['tw_emails'][] = [ 'args' => $args, 'locale' => $GLOBALS['tw_locale'] ];
    if ( 'throw' === $GLOBALS['tw_email_mode'] ) throw new RuntimeException( 'transport exploded' );
    return 'fail' !== $GLOBALS['tw_email_mode'];
}

final class Translation_Work_Test_WPDB {
    public string $prefix = 'wp_';
    public string $usermeta = 'wp_usermeta';
    public string $last_error = '';
    /** @var list<string> */
    public array $queries = [];
    /** @var array<int,int> Notification id to user id, as BuddyPress would hold it. */
    public array $notification_rows = [];
    public bool $fail_queries = false;
    public bool $fail_as_empty = false;
    /**
     * Refuse SQL naming a column BuddyPress does not have. Real tables:
     * bp_notifications_meta (id, notification_id, meta_key, meta_value) and
     * bp_notifications (id, user_id, item_id, secondary_item_id,
     * component_name, component_action, date_notified, is_new).
     */
    private function assert_bp_columns_known( string $sql ): void {
        if ( ! str_contains( $sql, 'bp_notifications' ) ) return;
        $columns = [
            'meta' => [ 'id', 'notification_id', 'meta_key', 'meta_value' ],
            'notification' => [ 'id', 'user_id', 'item_id', 'secondary_item_id', 'component_name', 'component_action', 'date_notified', 'is_new' ],
        ];
        if ( preg_match_all( '/\b(meta|notification)\.([a-z_][a-z0-9_]*)/', $sql, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as [ $whole, $alias, $column ] ) {
                unset( $whole );
                if ( ! in_array( $column, $columns[ $alias ], true ) ) {
                    throw new RuntimeException( "Unknown BuddyPress column {$alias}.{$column} (stub schema)" );
                }
            }
        }
        if ( str_contains( $sql, 'bp_notifications_meta' ) && 1 === preg_match( '/\bmeta_id\b/', $sql ) ) {
            throw new RuntimeException( 'Unknown BuddyPress column meta_id on bp_notifications_meta (stub schema)' );
        }
    }
    public function get_col( $sql ) {
        $this->queries[] = (string) $sql;
        $this->assert_bp_columns_known( (string) $sql );
        if ( $this->fail_queries ) {
            $this->last_error = 'select failed (stub)';
            return $this->fail_as_empty ? [] : null;
        }
        $this->last_error = '';
        $limit = preg_match( '/LIMIT (\d+)/', (string) $sql, $m ) ? (int) $m[1] : 5000;
        $ids = [];
        foreach ( array_keys( $GLOBALS['tw_notification_meta'] ) as $id ) {
            if ( count( $ids ) >= $limit ) break;
            if ( ! isset( $this->notification_rows[ $id ] ) ) $ids[] = $id;
        }
        return $ids;
    }
    public function query( $sql ): int {
        $this->queries[] = (string) $sql;
        $this->assert_bp_columns_known( (string) $sql );
        if ( $this->fail_queries ) {
            $this->last_error = 'delete failed (stub)';
            return 0;
        }
        $this->last_error = '';
        if ( ! str_contains( (string) $sql, 'bp_notifications_meta' ) ) return 0;
        $deleted = 0;
        if ( str_contains( (string) $sql, 'DELETE FROM' ) && preg_match( '/\bWHERE id IN \(([\d,]+)\)/', (string) $sql, $m ) ) {
            foreach ( explode( ',', $m[1] ) as $id ) {
                $id = (int) $id;
                if ( isset( $GLOBALS['tw_notification_meta'][ $id ]['iarf_translation_work'] ) ) {
                    unset( $GLOBALS['tw_notification_meta'][ $id ]['iarf_translation_work'] );
                    $deleted++;
                }
            }
            return $deleted;
        }
        if ( str_contains( (string) $sql, 'INNER JOIN' ) && preg_match( '/user_id = (\d+)/', (string) $sql, $m ) ) {
            $user_id = (int) $m[1];
            foreach ( array_keys( $GLOBALS['tw_notification_meta'] ) as $id ) {
                if ( isset( $this->notification_rows[ $id ] ) && $this->notification_rows[ $id ] === $user_id ) {
                    unset( $GLOBALS['tw_notification_meta'][ $id ]['iarf_translation_work'] );
                    $deleted++;
                }
            }
        }
        return $deleted;
    }
    public function prepare( $query, ...$args ) {
        if ( false === strpos( (string) $query, '%' ) ) return $query;
        return vsprintf( str_replace( '%i', '%s', (string) $query ), $args );
    }
    public function get_results( $query, $output = null ) {
        unset( $query, $output );
        $rows = [];
        foreach ( $GLOBALS['tw_grants'] as $user_id => $meta_value ) {
            $rows[] = [ 'user_id' => (int) $user_id, 'meta_value' => $meta_value ];
        }
        return $rows;
    }
}
$GLOBALS['wpdb'] = new Translation_Work_Test_WPDB();

final class Translation_Work_Test_Response {
    public function __construct( private array $data ) {}
    public function get_data(): array { return $this->data; }
    public function set_data( array $data ): void { $this->data = $data; }
}

function tw_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Translation work notifications test failed: {$message}\n" );
        exit( 1 );
    }
}

function tw_user( int $id, string $name, string $email ): object {
    return (object) [
        'ID' => $id,
        'user_email' => $email,
        'display_name' => $name,
        'user_login' => 'user' . $id,
        'user_nicename' => 'user' . $id,
        'spam' => 0,
        'deleted' => 0,
        'user_status' => 0,
    ];
}

function tw_reset(): void {
    if ( null !== ( $GLOBALS['tw_ledger_cb'] ?? null ) ) {
        remove_filter( 'iarf_translation_review_ledger', $GLOBALS['tw_ledger_cb'], 10 );
        $GLOBALS['tw_ledger_cb'] = null;
    }
    $GLOBALS['tw_live_map'] = null;
    $GLOBALS['tw_users'] = [];
    foreach ( [
        [ 1, 'Example Person', 'luke@example.test' ],
        [ 7, 'Anna Kowalska', 'anna@example.test' ],
        [ 8, 'Ada Admin', 'ada@example.test' ],
        [ 9, 'Ewa Editor', 'ewa@example.test' ],
        [ 10, 'Roman Reviewer', 'roman@example.test' ],
        [ 11, 'Olga Editor', 'olga@example.test' ],
        [ 12, 'Ian Inactive', 'ian@example.test' ],
        [ 13, 'Uma Unapproved', 'uma@example.test' ],
        [ 14, 'Nina Nomail', '' ],
        [ 15, 'Ola Off', 'ola@example.test' ],
        [ 16, 'Grace Giver', 'grace@example.test' ],
    ] as [ $id, $name, $email ] ) {
        $GLOBALS['tw_users'][ $id ] = tw_user( $id, $name, $email );
    }
    $GLOBALS['tw_grants'] = [];
    $GLOBALS['tw_admins'] = [ 1, 8 ];
    $GLOBALS['tw_inactive'] = [];
    $GLOBALS['tw_unapproved'] = [];
    $GLOBALS['tw_in_app_disabled'] = [];
    $GLOBALS['tw_locales'] = [];
    $GLOBALS['tw_locale'] = 'en_US';
    $GLOBALS['tw_locale_stack'] = [];
    $GLOBALS['tw_scheduled'] = [];
    $GLOBALS['tw_schedule_history'] = [];
    $GLOBALS['tw_emails'] = [];
    $GLOBALS['tw_in_app'] = [];
    $GLOBALS['tw_notification_meta'] = [];
    $GLOBALS['tw_next_notification_id'] = 100;
    $GLOBALS['tw_ledger'] = [];
    $GLOBALS['tw_email_mode'] = 'ok';
    $GLOBALS['tw_bp_mode'] = 'ok';
    $GLOBALS['tw_date_format'] = 'j F Y';
    $GLOBALS['wpdb']->queries = [];
    $GLOBALS['wpdb']->notification_rows = [];
    $GLOBALS['wpdb']->fail_queries = false;
    $GLOBALS['wpdb']->fail_as_empty = false;
    $GLOBALS['wpdb']->last_error = '';
    if ( class_exists( 'IARF_Translation_Review_V1', false ) && method_exists( 'IARF_Translation_Review_V1', 'reset_request_cache' ) ) {
        IARF_Translation_Review_V1::reset_request_cache();
    }
}

function tw_entry( string $language, string $role, array $scope, ?int $assignment = null ): array {
    $GLOBALS['tw_grant_counter']++;
    return [
        'id' => 'g' . str_pad( dechex( $GLOBALS['tw_grant_counter'] ), 12, '0', STR_PAD_LEFT ),
        'language' => $language,
        'role' => $role,
        'scope' => $scope,
        'expires_at' => null,
        'granted_by' => 1,
        'granted_at' => '2026-12-01T09:00:00Z',
        'granted_via' => 'person',
        'assignment' => $assignment,
        'note' => '',
    ];
}

function tw_grants_for( int $user_id, array $entries ): void {
    $GLOBALS['tw_grants'][ $user_id ] = json_encode( [ 'v' => 1, 'grants' => $entries ] );
}

/** Declare a Site Platform ledger whose live answers come from $GLOBALS['tw_live_map']. */
function tw_set_live_control(): void {
    $GLOBALS['tw_live_map'] = [];
    $callback = static function( $declaration ) {
        unset( $declaration );
        return [
            'version' => 1,
            'live' => static function( int $assignment_id, int $user_id ): bool {
                return $GLOBALS['tw_live_map'][ $assignment_id . ':' . $user_id ] ?? true;
            },
        ];
    };
    $GLOBALS['tw_ledger_cb'] = $callback;
    add_filter( 'iarf_translation_review_ledger', $callback, 10, 1 );
    IARF_Translation_Review_V1::reset_request_cache();
}

function tw_example(): array {
    $decoded = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/tests/review-v1/examples/assignment_changed.json' ), true );
    tw_assert( is_array( $decoded ) && is_array( $decoded['after'] ?? null ), 'vendored assignment_changed example must decode' );
    return $decoded;
}

function tw_assignment( array $overrides = [] ): array {
    return array_merge( tw_example()['after'], $overrides );
}

function tw_context_items( array $assignment ): array {
    return array_map( static fn( $item ) => [ 'owner' => $item['owner'], 'ref' => $item['ref'] ], $assignment['items'] );
}

function tw_validate_changed( array $after, $before, string $event, int $actor_id, array $context ): void {
    $errors = IARF_Translation_Review_Conformance_V1::validate( 'assignment_changed', [
        'after' => $after,
        'before' => $before,
        'event' => $event,
        'actor_id' => $actor_id,
        'context' => $context,
    ] );
    tw_assert( [] === $errors, 'changed payload must validate against the vendored schema: ' . json_encode( $errors ) );
}

function tw_validate_due( array $assignment, string $when ): void {
    $schema = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/tests/review-v1/schemas/review-v1.schema.json' ), true );
    tw_assert( is_array( $schema ) && isset( $schema['$defs']['assignment_due'] ), 'vendored schema must carry the assignment_due definition' );
    $example_path = dirname( __DIR__ ) . '/tests/review-v1/examples/assignment_due.json';
    tw_assert( is_file( $example_path ), 'vendored assignment_due example must exist with its schema definition' );
    $example = json_decode( (string) file_get_contents( $example_path ), true );
    tw_assert( [] === IARF_Translation_Review_Conformance_V1::validate( 'assignment_due', $example ), 'vendored assignment_due example must validate' );
    $errors = IARF_Translation_Review_Conformance_V1::validate( 'assignment_due', [ 'assignment' => $assignment, 'when' => $when ] );
    tw_assert( [] === $errors, 'due payload must validate against assignment_due: ' . json_encode( $errors ) );
}

function tw_fire_changed( array $after, $before, string $event, int $actor_id, array $context_overrides = [] ): void {
    $context = array_merge( [ 'note' => '', 'items' => tw_context_items( $after ), 'via' => 'person' ], $context_overrides );
    tw_validate_changed( $after, $before, $event, $actor_id, $context );
    do_action( 'iarf_translation_assignment_changed', $after, $before, $event, $actor_id, $context );
}

function tw_fire_due( array $assignment, string $when ): void {
    tw_validate_due( $assignment, $when );
    do_action( 'iarf_translation_assignment_due', $assignment, $when );
}

/** @return list<array<string,mixed>> Queued jobs in schedule order. */
function tw_jobs(): array {
    return array_map( static fn( $entry ) => $entry['args'][0], $GLOBALS['tw_scheduled'] );
}

function tw_recipients( array $jobs ): array {
    return array_map( static fn( $job ) => [ $job['kind'], (int) $job['recipient_id'] ], $jobs );
}

function tw_drain( int $limit = 60 ): void {
    $guard = 0;
    while ( [] !== $GLOBALS['tw_scheduled'] && $guard++ < $limit ) {
        $entry = array_shift( $GLOBALS['tw_scheduled'] );
        do_action( $entry['hook'], ...$entry['args'] );
    }
    tw_assert( [] === $GLOBALS['tw_scheduled'], 'queue must drain within the test limit' );
}

if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/tests/translation_work_hook_fixture.php';

if ( '--no-helper' === $translation_work_mode ) {
    tw_assert( ! class_exists( 'IARF_Translation_Review_V1', false ), 'no-helper child must not load the review helper' );
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-translation-work-notifications.php';
    $assignment = [
        'id' => 8,
        'language' => 'pl',
        'assignee' => [ 'id' => 7, 'name' => 'Anna Kowalska' ],
        'items' => [ [ 'owner' => 'network', 'kind' => 'session', 'ref' => 'session.310' ] ],
    ];
    $editors = IARF_Translation_Work_Notifications::editors_for( $assignment, 7 );
    echo 'HELPER_NOT_READY editors=' . count( $editors ) . "\n";
    exit( [] === $editors ? 0 : 1 );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/review-v1/class-translation-review-v1.php';
require_once dirname( __DIR__ ) . '/tests/review-v1/conformance/class-translation-review-conformance-v1.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-translation-work-notifications.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/core.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php';
IARF_Translation_Work_Notifications::bootstrap();

$title = 'Tłumaczenie sesji kongresu';

// Registration: exact hooks, priorities and accepted argument counts.
tw_reset();
$listeners = translation_work_fixture_listeners( 'iarf_translation_assignment_changed' );
$changed = array_values( array_filter( $listeners, static fn( $l ) => [ 'IARF_Translation_Work_Notifications', 'on_changed' ] === $l[2] ) );
tw_assert( 1 === count( $changed ) && 10 === $changed[0][0] && 5 === $changed[0][1], 'changed listener must be registered for five arguments' );
$due_listeners = translation_work_fixture_listeners( 'iarf_translation_assignment_due' );
$due = array_values( array_filter( $due_listeners, static fn( $l ) => [ 'IARF_Translation_Work_Notifications', 'on_due' ] === $l[2] ) );
tw_assert( 1 === count( $due ) && 10 === $due[0][0] && 2 === $due[0][1], 'due listener must be registered for two arguments' );
$deliver_listeners = translation_work_fixture_listeners( 'iarf_translation_work_deliver' );
$deliver = array_values( array_filter( $deliver_listeners, static fn( $l ) => [ 'IARF_Translation_Work_Notifications', 'deliver' ] === $l[2] ) );
tw_assert( 1 === count( $deliver ) && 10 === $deliver[0][0] && 1 === $deliver[0][1], 'deliver listener must be registered for one argument' );

$one_arg_received = null;
$one_arg_listener = static function() use ( &$one_arg_received ) { $one_arg_received = func_get_args(); };
add_action( 'iarf_translation_assignment_changed', $one_arg_listener, 10, 1 );
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'taken', 7 );
tw_assert( is_array( $one_arg_received ) && 1 === count( $one_arg_received ) && 8 === $one_arg_received[0]['id'], 'a one-argument registration must receive only the after shape' );
remove_action( 'iarf_translation_assignment_changed', $one_arg_listener, 10 );

// Ledger identity formula, including its boundaries.
tw_assert( [ 'source_type' => 'translation_work_taken', 'source_id' => 1000001 ] === IARF_Translation_Work_Notifications::delivery_identity( 'taken', 1, 1 ), 'identity packs the first revision' );
tw_assert( 8000003 === IARF_Translation_Work_Notifications::delivery_identity( 'given', 8, 3 )['source_id'], 'identity packs id and revision' );
tw_assert( 1999999 === IARF_Translation_Work_Notifications::delivery_identity( 'taken', 1, 999999 )['source_id'], 'identity accepts the largest packed revision' );
tw_assert( 1999999 === IARF_Translation_Work_Notifications::delivery_identity( 'taken', 1, 1000000 )['source_id'], 'identity caps revisions above the packed maximum' );
tw_assert( 1000000 === IARF_Translation_Work_Notifications::delivery_identity( 'taken', 1, 0 )['source_id'], 'identity floors revision zero at the piece id' );
tw_assert( [ 'in_app' ] === IARF_Translation_Work_Notifications::channels_for( 'taken' ), 'self-taken is the in-app exception' );
tw_assert( [ 'email', 'in_app' ] === IARF_Translation_Work_Notifications::channels_for( 'given' ), 'given uses both channels' );

// The mapping table, one case per row, scheduling only (never inline).
$mapping_cases = [
    // [event, actor, before overrides, after overrides, expected [kind, recipient] list]
    [ 'taken', 7, [ 'state' => 'open', 'assignee' => null ], [], [ [ 'taken', 7 ] ] ],
    [ 'taken', 1, [ 'state' => 'open', 'assignee' => null ], [], [] ],
    [ 'given', 16, [ 'state' => 'open', 'assignee' => null ], [], [ [ 'given', 7 ] ] ],
    [ 'created', 1, null, [ 'state' => 'open', 'assignee' => null ], [] ],
    [ 'extended', 7, [], [], [] ],
    [ 'returned', 9, [ 'state' => 'handed_in' ], [ 'state' => 'taken' ], [ [ 'returned', 7 ] ] ],
    [ 'done', 9, [ 'state' => 'handed_in' ], [ 'state' => 'done' ], [ [ 'accepted', 7 ] ] ],
    [ 'done', 7, [ 'state' => 'taken' ], [ 'state' => 'done' ], [] ],
    [ 'done', 7, [ 'state' => 'handed_in' ], [ 'state' => 'done' ], [] ],
    [ 'closed', 1, [], [ 'state' => 'done' ], [ [ 'closed', 7 ] ] ],
    [ 'closed', 7, [], [ 'state' => 'done' ], [] ],
    [ 'given_back', 1, [], [ 'state' => 'given_back' ], [ [ 'given_back', 7 ] ] ],
    [ 'given_back', 7, [], [ 'state' => 'given_back' ], [] ],
    [ 'given_back', 0, [], [ 'state' => 'given_back' ], [] ],
    [ 'lapsed', 0, [], [ 'state' => 'lapsed' ], [ [ 'lapsed', 7 ] ] ],
];
foreach ( $mapping_cases as $index => [ $event, $actor, $before_over, $after_over, $expected ] ) {
    tw_reset();
    tw_grants_for( 9, [ tw_entry( 'pl', 'editor', [] ) ] );
    $after = tw_assignment( $after_over );
    $before = null === $before_over ? null : tw_assignment( $before_over );
    tw_fire_changed( $after, $before, $event, $actor );
    tw_assert( $expected === tw_recipients( tw_jobs() ), "mapping case {$index} ({$event} by {$actor}) schedules " . json_encode( tw_recipients( tw_jobs() ) ) );
    tw_assert( [] === $GLOBALS['tw_emails'] && [] === $GLOBALS['tw_in_app'], "mapping case {$index} must not send inline" );
}

// Malformed payloads are refused quietly.
foreach ( [
    static fn() => do_action( 'iarf_translation_assignment_changed', array_merge( tw_assignment(), [ 'id' => '8' ] ), null, 'given', 1, [ 'note' => '' ] ),
    static fn() => do_action( 'iarf_translation_assignment_changed', tw_assignment(), null, [ 'given' ], 1, [ 'note' => '' ] ),
    static fn() => do_action( 'iarf_translation_assignment_changed', tw_assignment(), null, 'given', '1', [ 'note' => '' ] ),
    static fn() => do_action( 'iarf_translation_assignment_changed', tw_assignment(), null, 'given', 1, [ 'note' => 5 ] ),
    static fn() => do_action( 'iarf_translation_assignment_due', tw_assignment(), 'next_week' ),
    static fn() => do_action( 'iarf_translation_assignment_due', 'not-an-assignment', 'today' ),
] as $index => $fire ) {
    tw_reset();
    $fire();
    tw_assert( [] === tw_jobs(), "malformed case {$index} must schedule nothing" );
}

// Due notices.
tw_reset();
tw_fire_due( tw_assignment(), 'three_days' );
tw_assert( [ [ 'due_three_days', 7 ] ] === tw_recipients( tw_jobs() ), 'three-days due notice goes to the holder' );
tw_reset();
tw_fire_due( tw_assignment(), 'today' );
tw_assert( [ [ 'due_today', 7 ] ] === tw_recipients( tw_jobs() ), 'due-today notice goes to the holder' );
tw_reset();
tw_fire_due( tw_assignment( [ 'assignee' => null, 'state' => 'open' ] ), 'today' );
tw_assert( [] === tw_jobs(), 'due notice needs an assignee' );

// Editors for a handed-in piece.
$handed_in = static function( array $after_over = [], int $actor = 7 ): void {
    tw_fire_changed(
        tw_assignment( array_merge( [ 'state' => 'handed_in' ], $after_over ) ),
        tw_assignment( [ 'state' => 'taken' ] ),
        'handed_in',
        $actor
    );
};

tw_reset();
tw_grants_for( 9, [ tw_entry( 'pl', 'editor', [] ) ] );
$handed_in();
tw_assert( [ [ 'handed_in', 9 ] ] === tw_recipients( tw_jobs() ), 'language-wide editor gets a handed-in notice' );
tw_assert( 'https://example.test/translations/pl/network/?filter=submitted' === tw_jobs()[0]['snapshot']['link'], 'editor link is the submitted queue of the single owner' );
tw_drain();
tw_assert( 1 === count( $GLOBALS['tw_emails'] ) && 'Review the corrections' === $GLOBALS['tw_emails'][0]['args']['button_text'], 'editor mail asks for the corrections review' );

tw_reset();
tw_grants_for( 10, [ tw_entry( 'pl', 'reviewer', [] ) ] );
$handed_in();
tw_assert( [ [ 'handed_in', 1 ], [ 'handed_in', 8 ] ] === tw_recipients( tw_jobs() ), 'a reviewer is not an editor; administrators are the fallback' );

tw_reset();
tw_grants_for( 9, [ tw_entry( 'pl', 'editor', [], 8 ) ] );
$handed_in();
tw_assert( ! in_array( [ 'handed_in', 9 ], tw_recipients( tw_jobs() ), true ), 'an assignment-scoped editor entry does not count' );

foreach ( [
    [ 'owner-wide', [ 'owner' => 'network' ] ],
    [ 'kind-wide', [ 'owner' => 'network', 'kind' => 'session' ] ],
    [ 'named-ref', [ 'owner' => 'network', 'refs' => [ 'session.310' ] ] ],
] as [ $label, $scope ] ) {
    tw_reset();
    tw_grants_for( 11, [ tw_entry( 'pl', 'editor', $scope ) ] );
    $handed_in();
    tw_assert( [ [ 'handed_in', 11 ] ] === tw_recipients( tw_jobs() ), "{$label} editor scope covers the piece" );
}

tw_reset();
tw_grants_for( 9, [ tw_entry( 'de', 'editor', [] ) ] );
$handed_in();
tw_assert( ! in_array( [ 'handed_in', 9 ], tw_recipients( tw_jobs() ), true ), 'an editor of another language does not count' );

tw_reset();
tw_grants_for( 9, [ tw_entry( 'pl', 'editor', [] ) ] );
tw_grants_for( 11, [ tw_entry( 'pl', 'editor', [] ) ] );
$handed_in( [], 9 );
tw_assert( [ [ 'handed_in', 11 ] ] === tw_recipients( tw_jobs() ), 'the actor is excluded from editors' );

tw_reset();
tw_grants_for( 7, [ tw_entry( 'pl', 'editor', [] ) ] );
$handed_in( [], 16 );
tw_assert( ! in_array( [ 'handed_in', 7 ], tw_recipients( tw_jobs() ), true ), 'the assignee is excluded from editors' );

tw_reset();
tw_grants_for( 11, [ tw_entry( 'pl', 'editor', [ 'owner' => 'network', 'refs' => [ 'session.310' ] ] ) ] );
$second_item = [ 'owner' => 'network', 'kind' => 'session', 'ref' => 'session.311', 'label' => 'Other session', 'url' => 'https://example.test/translations/pl/network/session.311/' ];
$handed_in( [ 'items' => [ tw_example()['after']['items'][0], $second_item ] ] );
tw_assert( ! in_array( [ 'handed_in', 11 ], tw_recipients( tw_jobs() ), true ), 'a named-ref editor outside one item does not cover the piece' );

tw_reset();
$admin_ids = [];
for ( $id = 101; $id <= 115; $id++ ) {
    $GLOBALS['tw_users'][ $id ] = tw_user( $id, 'Admin ' . $id, 'admin' . $id . '@example.test' );
    $admin_ids[] = $id;
}
$GLOBALS['tw_admins'] = $admin_ids;
$handed_in();
tw_assert( 10 === count( tw_jobs() ), 'administrator fallback is capped at ten' );
tw_assert( array_slice( $admin_ids, 0, 10 ) === array_map( static fn( $job ) => (int) $job['recipient_id'], tw_jobs() ), 'administrator fallback takes the first ten administrators' );

tw_reset();
tw_grants_for( 9, [ tw_entry( 'pl', 'editor', [] ) ] );
$site_item = [ 'owner' => 'site', 'kind' => 'page', 'ref' => 'page.12', 'label' => 'A page', 'url' => 'https://example.test/translations/pl/site/page.12/' ];
$handed_in( [ 'items' => [ tw_example()['after']['items'][0], $site_item ] ] );
tw_assert( 'https://example.test/translations/pl/' === tw_jobs()[0]['snapshot']['link'], 'a multi-owner piece links editors to the start view' );

tw_reset();
tw_grants_for( 9, [ tw_entry( 'pl', 'editor', [] ) ] );
$GLOBALS['tw_inactive'][] = 9;
$handed_in();
tw_assert( [ [ 'handed_in', 1 ], [ 'handed_in', 8 ] ] === tw_recipients( tw_jobs() ), 'a sole deactivated editor falls back to administrators' );

tw_reset();
tw_grants_for( 13, [ tw_entry( 'pl', 'editor', [] ) ] );
$GLOBALS['tw_unapproved'][] = 13;
$handed_in();
tw_assert( [ [ 'handed_in', 1 ], [ 'handed_in', 8 ] ] === tw_recipients( tw_jobs() ), 'a sole unapproved editor falls back to administrators' );

// Giving a piece to yourself is the self-taken notice, in app only.
tw_reset();
tw_fire_changed(
    tw_assignment( [ 'assignee' => [ 'id' => 9, 'name' => 'Ewa Editor' ] ] ),
    tw_assignment( [ 'state' => 'open', 'assignee' => null ] ),
    'given',
    9
);
tw_assert( [ [ 'taken', 9 ] ] === tw_recipients( tw_jobs() ), 'giving a piece to yourself schedules the self-taken notice' );
tw_drain();
tw_assert( 0 === count( $GLOBALS['tw_emails'] ) && 1 === count( $GLOBALS['tw_in_app'] ), 'giving a piece to yourself sends in app only' );

// An item without url is schema-valid and must not be dropped.
tw_reset();
$no_url_after = tw_assignment();
unset( $no_url_after['items'][0]['url'] );
$no_url_before = tw_assignment( [ 'state' => 'open', 'assignee' => null ] );
unset( $no_url_before['items'][0]['url'] );
tw_fire_changed( $no_url_after, $no_url_before, 'given', 16 );
tw_assert( [ [ 'given', 7 ] ] === tw_recipients( tw_jobs() ), 'a schema-valid payload without item url is scheduled' );

// A long non-Latin note is trimmed to fit the queue instead of losing the notice.
tw_reset();
tw_fire_changed(
    tw_assignment( [ 'state' => 'taken', 'due_on' => '2026-12-29' ] ),
    tw_assignment( [ 'state' => 'handed_in' ] ),
    'returned',
    9,
    [ 'note' => str_repeat( 'あ', 2000 ) ]
);
tw_assert( 1 === count( tw_jobs() ), 'a 2000-character Japanese note still queues the notice' );
tw_assert( strlen( (string) json_encode( tw_jobs()[0] ) ) <= 7500, 'the queued job fits the scheduler limit after trimming' );
tw_drain();
$long_note_mail = $GLOBALS['tw_emails'][0]['args']['content'];
tw_assert( str_contains( $long_note_mail, '…' ), 'a trimmed note ends with an ellipsis' );
tw_assert( str_contains( $long_note_mail, 'The note was shortened; read it in full in the workbench.' ), 'a trimmed note carries the shortened-note sentence' );
tw_assert( substr_count( $long_note_mail, 'あ' ) > 1000 && substr_count( $long_note_mail, 'あ' ) < 2000, 'the longest fitting note prefix is kept' );

// The helper-not-ready case runs in a child process without the helper.
$child_output = '';
$child_status = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --no-helper 2>&1', $child_output, $child_status );
tw_assert( 0 === $child_status, 'no-helper child must exit cleanly: ' . implode( "\n", $child_output ) );
tw_assert( str_contains( implode( "\n", $child_output ), 'HELPER_NOT_READY editors=0' ), 'no-helper child finds no editors' );
tw_assert( str_contains( implode( "\n", $child_output ), 'review helper is not ready' ), 'no-helper child logs its reason' );

// Recipients: inactive, deleted, unapproved, no address, in-app off.
tw_reset();
$GLOBALS['tw_inactive'][] = 12;
tw_fire_changed( tw_assignment( [ 'assignee' => [ 'id' => 12, 'name' => 'Ian Inactive' ] ] ), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 1 );
tw_assert( [] === tw_jobs(), 'an inactive holder gets nothing' );

tw_reset();
tw_fire_changed( tw_assignment( [ 'assignee' => [ 'id' => 99, 'name' => '' ] ] ), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 1 );
tw_assert( [] === tw_jobs(), 'a deleted holder gets nothing' );

tw_reset();
$GLOBALS['tw_unapproved'][] = 13;
tw_fire_changed( tw_assignment( [ 'assignee' => [ 'id' => 13, 'name' => 'Uma Unapproved' ] ] ), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 1 );
tw_assert( [] === tw_jobs(), 'an unapproved holder gets nothing' );

tw_reset();
tw_fire_changed( tw_assignment( [ 'assignee' => [ 'id' => 14, 'name' => 'Nina Nomail' ] ] ), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 1 );
tw_assert( [ [ 'given', 14 ] ] === tw_recipients( tw_jobs() ), 'a holder without an address is still scheduled' );
tw_drain();
tw_assert( 0 === count( $GLOBALS['tw_emails'] ) && 1 === count( $GLOBALS['tw_in_app'] ), 'a holder without an address gets the in-app notice only' );

tw_reset();
$GLOBALS['tw_in_app_disabled'][] = 15;
tw_fire_changed( tw_assignment( [ 'assignee' => [ 'id' => 15, 'name' => 'Ola Off' ] ] ), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 1 );
tw_drain();
tw_assert( 1 === count( $GLOBALS['tw_emails'] ) && 0 === count( $GLOBALS['tw_in_app'] ), 'a holder who turned in-app off gets mail only' );

// At delivery, a holder who no longer holds the piece gets nothing.
tw_reset();
tw_set_live_control();
$GLOBALS['tw_live_map']['8:7'] = false;
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
tw_assert( 0 === count( $GLOBALS['tw_emails'] ) && 0 === count( $GLOBALS['tw_in_app'] ), 'a given notice is skipped when the recipient no longer holds the piece' );

tw_reset();
tw_set_live_control();
$GLOBALS['tw_live_map']['8:7'] = false;
tw_fire_due( tw_assignment(), 'three_days' );
tw_drain();
tw_assert( 0 === count( $GLOBALS['tw_emails'] ) && 0 === count( $GLOBALS['tw_in_app'] ), 'a due notice is skipped when the recipient no longer holds the piece' );

tw_reset();
tw_set_live_control();
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
tw_assert( 1 === count( $GLOBALS['tw_emails'] ), 'a live holder still receives the notice' );

// Delivery of a given piece: mail arguments, escaping, locale, in-app meta.
tw_reset();
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
tw_assert( 1 === count( $GLOBALS['tw_emails'] ), 'given piece sends one mail' );
$mail = $GLOBALS['tw_emails'][0]['args'];
tw_assert( 'operational_roster' === $mail['stream'], 'mail uses the operational_roster stream' );
tw_assert( 'anna@example.test' === $mail['to'], 'mail goes to the holder address' );
$expected_sentence = 'Grace Giver gave you “' . $title . '” to review. It is due on 22 December 2026.';
tw_assert( 'Translation work: “' . $title . '” is yours' === $mail['subject'], 'given mail subject names the piece' );
tw_assert( $mail['subject'] === $mail['display_title'], 'mail display title repeats the subject' );
tw_assert( 'Translation work' === $mail['header_label'] && 'Translation work' === $mail['context'], 'mail chrome is labelled Translation work' );
tw_assert( $expected_sentence === $mail['preheader'], 'mail preheader is the notice sentence' );
tw_assert( 'Open My work' === $mail['button_text'], 'holder mail button opens My work' );
tw_assert( 'https://example.test/translations/pl/' === $mail['link'], 'holder mail links to the language start view' );
tw_assert( 'Notification settings' === $mail['footer_text'], 'mail footer link text is Notification settings' );
tw_assert( 'You are receiving this because it concerns a piece of translation work. These messages cannot be switched off.' === $mail['footer_note'], 'mail footer note explains the mandatory stream' );
tw_assert( false === $mail['show_author_header'], 'mail hides the author header' );
tw_assert( str_contains( $mail['content'], 'Hello Anna Kowalska,' ), 'mail greets the holder by name' );
tw_assert( str_contains( $mail['content'], esc_html( $expected_sentence ) ), 'mail body carries the sentence' );
tw_assert( str_contains( $mail['content'], 'Piece of work' ) && str_contains( $mail['content'], esc_html( $title ) ), 'mail box names the piece' );
tw_assert( str_contains( $mail['content'], 'Due' ) && str_contains( $mail['content'], '22 December 2026' ), 'mail box carries the due date' );
tw_assert( ! str_contains( $mail['content'], 'Note from' ), 'mail without a note has no note paragraph' );
tw_assert( [] === array_values( array_filter( array_keys( $GLOBALS['tw_ledger'] ), static fn( $k ) => str_contains( $k, '|push' ) ) ), 'no push is ever sent' );

tw_assert( 1 === count( $GLOBALS['tw_in_app'] ), 'given piece writes one in-app notice' );
$in_app_row = array_values( $GLOBALS['tw_in_app'] )[0];
tw_assert( 7 === $in_app_row['user_id'] && 8 === $in_app_row['item_id'] && 3 === $in_app_row['secondary_item_id'], 'in-app row points at the piece revision' );
tw_assert( 'members' === $in_app_row['component_name'] && 'translation_work_given' === $in_app_row['component_action'] && 1 === $in_app_row['is_new'], 'in-app row uses the members component and its kind action' );
$notification_id = (int) array_key_first( $GLOBALS['tw_in_app'] );
$meta = $GLOBALS['tw_notification_meta'][ $notification_id ]['iarf_translation_work'] ?? null;
tw_assert( is_array( $meta ) && $title === $meta['title'] && 'given' === $meta['variant'] && ! array_key_exists( 'note', $meta ), 'in-app meta is the snapshot without the note' );

// BuddyPress leaves the meta behind when the notification row goes: the
// daily sweep deletes orphans only, and erasure deletes a member's own.
$GLOBALS['tw_notification_meta'][201]['iarf_translation_work'] = [ 'title' => 'Kept' ];
$GLOBALS['wpdb']->notification_rows[201] = 7;
unset( $GLOBALS['wpdb']->notification_rows[ $notification_id ] );
IARF_Translation_Work_Notifications::cleanup_orphan_meta();
tw_assert( ! isset( $GLOBALS['tw_notification_meta'][ $notification_id ]['iarf_translation_work'] ), 'the orphan sweep deletes meta whose notification is gone' );
tw_assert( isset( $GLOBALS['tw_notification_meta'][201]['iarf_translation_work'] ), 'the orphan sweep keeps meta whose notification exists' );
tw_assert( 2 === count( $GLOBALS['wpdb']->queries ), 'the sweep runs a select then a delete' );
tw_assert( str_contains( $GLOBALS['wpdb']->queries[0], 'SELECT meta.id' ) && str_contains( $GLOBALS['wpdb']->queries[0], 'LEFT JOIN' ) && str_contains( $GLOBALS['wpdb']->queries[0], 'LIMIT 5000' ), 'the sweep selects bounded orphan meta ids first' );
tw_assert( str_contains( $GLOBALS['wpdb']->queries[1], 'DELETE FROM' ) && str_contains( $GLOBALS['wpdb']->queries[1], 'WHERE id IN (' ), 'the sweep deletes by the selected meta ids' );
$GLOBALS['tw_notification_meta'][202]['iarf_translation_work'] = [ 'title' => 'Mine' ];
$GLOBALS['wpdb']->notification_rows[202] = 7;
$GLOBALS['tw_notification_meta'][203]['iarf_translation_work'] = [ 'title' => 'Theirs' ];
$GLOBALS['wpdb']->notification_rows[203] = 8;
tw_assert( 2 === IARF_Translation_Work_Notifications::erase_member_meta( 7 ), 'erasure reports both member meta rows deleted' );
tw_assert( ! isset( $GLOBALS['tw_notification_meta'][201]['iarf_translation_work'] ) && ! isset( $GLOBALS['tw_notification_meta'][202]['iarf_translation_work'] ) && isset( $GLOBALS['tw_notification_meta'][203]['iarf_translation_work'] ), 'erasure removes only the member meta' );

// A failed sweep query is logged, not silent.
$log_file = tempnam( sys_get_temp_dir(), 'twmeta' );
tw_assert( is_string( $log_file ), 'a temporary log file can be created' );
ini_set( 'error_log', $log_file );
$GLOBALS['wpdb']->fail_queries = true;
IARF_Translation_Work_Notifications::cleanup_orphan_meta();
ini_restore( 'error_log' );
$GLOBALS['wpdb']->fail_queries = false;
$logged = (string) file_get_contents( $log_file );
unlink( $log_file );
tw_assert( str_contains( $logged, 'cleanup_orphan_meta select' ), 'a failed sweep select is logged' );

// An empty result with last_error set is a failure too, not a clean sweep.
$log_file = tempnam( sys_get_temp_dir(), 'twmeta' );
tw_assert( is_string( $log_file ), 'a temporary log file can be created' );
ini_set( 'error_log', $log_file );
$GLOBALS['wpdb']->fail_queries = true;
$GLOBALS['wpdb']->fail_as_empty = true;
IARF_Translation_Work_Notifications::cleanup_orphan_meta();
ini_restore( 'error_log' );
$GLOBALS['wpdb']->fail_queries = false;
$GLOBALS['wpdb']->fail_as_empty = false;
$logged = (string) file_get_contents( $log_file );
unlink( $log_file );
tw_assert( str_contains( $logged, 'cleanup_orphan_meta select' ), 'an empty sweep result with an error is logged as a failure' );

// The stub itself refuses columns BuddyPress does not have.
$unknown_column_refused = false;
try {
    $GLOBALS['wpdb']->get_col( 'SELECT meta.meta_id FROM wp_bp_notifications_meta AS meta' );
} catch ( RuntimeException $error ) {
    $unknown_column_refused = str_contains( $error->getMessage(), 'Unknown BuddyPress column' );
}
tw_assert( $unknown_column_refused, 'the stub refuses a column BuddyPress does not have' );

// The editor note is escaped in mail.
tw_reset();
tw_fire_changed(
    tw_assignment( [ 'state' => 'taken', 'due_on' => '2026-12-29' ] ),
    tw_assignment( [ 'state' => 'handed_in' ] ),
    'returned',
    9,
    [ 'note' => '<script>alert(1)</script> Please check the dates.' ]
);
tw_drain();
$returned_mail = $GLOBALS['tw_emails'][0]['args'];
tw_assert( str_contains( $returned_mail['content'], '&lt;script&gt;' ), 'mail body escapes the note markup' );
tw_assert( ! str_contains( $returned_mail['content'], '<script>alert' ), 'mail body holds no live script tag' );
tw_assert( str_contains( $returned_mail['content'], 'Note from Ewa Editor' ), 'mail note is labelled with its author' );
tw_assert( 'Translation work: sent back' === $returned_mail['subject'], 'returned mail subject' );
tw_assert( ! str_contains( $returned_mail['content'], 'was shortened' ), 'an untrimmed note carries no shortened-note sentence' );

// Mail is built under the recipient locale and the locale is restored.
tw_reset();
$GLOBALS['tw_locales'][7] = 'pl_PL';
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
tw_assert( 'pl_PL' === $GLOBALS['tw_emails'][0]['locale'], 'mail is built inside the holder locale' );
tw_assert( str_starts_with( $GLOBALS['tw_emails'][0]['args']['subject'], '[pl]Translation work:' ), 'mail subject is translated under the switch' );
tw_assert( 'en_US' === $GLOBALS['tw_locale'] && [] === $GLOBALS['tw_locale_stack'], 'locale is restored after delivery' );

// A throwing mail transport still restores the locale.
tw_reset();
$GLOBALS['tw_locales'][7] = 'pl_PL';
$GLOBALS['tw_email_mode'] = 'throw';
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
tw_assert( 'en_US' === $GLOBALS['tw_locale'] && [] === $GLOBALS['tw_locale_stack'], 'locale is restored after a throwing callback' );

// Idempotency: same change twice, due twice, extension is new, retries cap.
tw_reset();
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_assert( 1 === count( tw_jobs() ), 'the same change fired twice queues once' );
tw_drain();
tw_assert( 1 === count( $GLOBALS['tw_emails'] ) && 1 === count( $GLOBALS['tw_in_app'] ), 'the same change delivers once per channel' );
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
tw_assert( 1 === count( $GLOBALS['tw_emails'] ) && 1 === count( $GLOBALS['tw_in_app'] ), 'a repeat fire after delivery sends nothing again' );

tw_reset();
tw_fire_due( tw_assignment(), 'three_days' );
tw_drain();
tw_fire_due( tw_assignment(), 'three_days' );
tw_drain();
tw_assert( 1 === count( $GLOBALS['tw_emails'] ) && 1 === count( $GLOBALS['tw_in_app'] ), 'the daily due hook fired twice delivers once' );
tw_fire_due( tw_assignment( [ 'revision' => 4, 'due_on' => '2026-12-25' ] ), 'three_days' );
tw_drain();
tw_assert( 2 === count( $GLOBALS['tw_emails'] ), 'an extension raises the revision and the new reminder is new' );

tw_reset();
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
$identity = IARF_Translation_Work_Notifications::delivery_identity( 'given', 8, 3 );
$GLOBALS['tw_ledger'][ tw_ledger_key( $identity['source_type'], $identity['source_id'], 7, 'in_app' ) ] = [ 'status' => 'skipped', 'attempts' => 1 ];
tw_drain();
tw_assert( 1 === count( $GLOBALS['tw_emails'] ) && 0 === count( $GLOBALS['tw_in_app'] ), 'a skipped ledger channel is never sent again' );

tw_reset();
$GLOBALS['tw_email_mode'] = 'fail';
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
tw_assert( 5 === count( $GLOBALS['tw_emails'] ), 'a failing channel is attempted five times in all' );
$retry_delays = array_values( array_map( static fn( $e ) => (int) $e['delay'], array_filter( $GLOBALS['tw_schedule_history'], static fn( $e ) => (int) $e['delay'] > 0 ) ) );
tw_assert( [ 900, 1800, 2700, 3600 ] === $retry_delays, 'retries wait attempt times fifteen minutes, got ' . json_encode( $retry_delays ) );
tw_assert( 1 === count( $GLOBALS['tw_in_app'] ), 'a successful channel rides retries without duplicating' );

// No due date: sentences without the date, in mail and in app.
tw_reset();
tw_fire_changed( tw_assignment( [ 'due_on' => null ] ), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
tw_assert( 'Grace Giver gave you “' . $title . '” to review.' === $GLOBALS['tw_emails'][0]['args']['preheader'], 'a null due date uses the dateless sentence' );
tw_assert( ! str_contains( $GLOBALS['tw_emails'][0]['args']['content'], '<strong>Due</strong>' ), 'a null due date adds no Due box line' );

// The in-app formatter: manual and enrichment (the real read paths), locale, fallbacks.
tw_reset();
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
$notification_id = (int) array_key_first( $GLOBALS['tw_in_app'] );
$formatted = iarf_format_notification_manual( 'members', 'translation_work_given', 8, 3, $notification_id );
tw_assert( is_array( $formatted ) && $expected_sentence === $formatted['text'], 'manual formatter builds the sentence from meta' );
tw_assert( 'https://example.test/translations/pl/' === $formatted['link'], 'manual formatter links to the start view' );

tw_assert( ! function_exists( 'iarf_format_translation_work_bp_notification' ), 'no dead BuddyPress-list formatter: the members component formats its own notifications' );

switch_to_locale( 'pl_PL' );
try {
    $polish = iarf_format_notification_manual( 'members', 'translation_work_given', 8, 3, $notification_id );
    tw_assert( is_array( $polish ) && str_starts_with( $polish['text'], '[pl]Grace Giver gave you' ), 'in-app text is built in the switched locale' );
} finally {
    restore_previous_locale();
}

$enrichment = IARF_API_Enrichment::instance();
$response = new Translation_Work_Test_Response( [ 'id' => $notification_id ] );
$object = (object) [
    'id' => $notification_id,
    'component_name' => 'members',
    'component_action' => 'translation_work_given',
    'item_id' => 8,
    'secondary_item_id' => 3,
];
$enriched = $enrichment->enrich_notification( $response, null, $object )->get_data();
tw_assert( $expected_sentence === ( $enriched['bp_formatted']['text'] ?? '' ), 'enrichment passes the notification id to the manual formatter' );
tw_assert( 'https://example.test/translations/pl/' === ( $enriched['bp_formatted']['link'] ?? '' ), 'enrichment link comes from the snapshot' );

$missing = iarf_format_notification_manual( 'members', 'translation_work_given', 8, 3, 999999 );
tw_assert( is_array( $missing ) && 'A piece of translation work has changed.' === $missing['text'], 'missing meta falls back to the plain sentence' );
tw_assert( 'https://example.test/translations/' === $missing['link'], 'missing meta falls back to the translations start link' );

$GLOBALS['tw_notification_meta'][4242]['iarf_translation_work'] = [ 'title' => 123 ];
$malformed = iarf_format_notification_manual( 'members', 'translation_work_given', 8, 3, 4242 );
tw_assert( is_array( $malformed ) && 'A piece of translation work has changed.' === $malformed['text'], 'malformed meta falls back too' );

// Titles are data and are not stripped: "Ages 3<5" survives intact in
// app (consumers escape), and is escaped in mail.
tw_reset();
tw_fire_changed( tw_assignment( [ 'title' => 'Ages 3<5 session' ] ), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'given', 16 );
tw_drain();
$markup_id = (int) array_key_first( $GLOBALS['tw_in_app'] );
$markup_formatted = iarf_format_notification_manual( 'members', 'translation_work_given', 8, 3, $markup_id );
tw_assert( is_array( $markup_formatted ) && str_contains( $markup_formatted['text'], 'Ages 3<5 session' ), 'in-app text keeps a less-than title intact' );
tw_assert( str_contains( $GLOBALS['tw_emails'][0]['args']['content'], 'Ages 3&lt;5 session' ), 'mail body escapes a less-than title' );

// Self-taken: in app only, and its sentence.
tw_reset();
tw_fire_changed( tw_assignment(), tw_assignment( [ 'state' => 'open', 'assignee' => null ] ), 'taken', 7 );
tw_drain();
tw_assert( 0 === count( $GLOBALS['tw_emails'] ) && 1 === count( $GLOBALS['tw_in_app'] ), 'self-taken sends in app only' );
$self_id = (int) array_key_first( $GLOBALS['tw_in_app'] );
$self_formatted = iarf_format_notification_manual( 'members', 'translation_work_taken', 8, 3, $self_id );
tw_assert( 'You took “' . $title . '”. It is due on 22 December 2026.' === $self_formatted['text'], 'self-taken sentence' );

// Due dates use the reader locale's translated format, not the site option.
foreach ( [
    [ 'ja', '2026年12月22日' ],
    [ 'de_DE_formal', '22. December 2026' ],
    [ 'hu_HU', '2026. December 22.' ],
] as [ $locale, $expected_date ] ) {
    tw_reset();
    $GLOBALS['tw_locales'][7] = $locale;
    $formatted_date = IARF_Translation_Work_Notifications::in_locale(
        7,
        static fn() => IARF_Translation_Work_Notifications::format_due_on( '2026-12-22' )
    );
    tw_assert( $expected_date === $formatted_date, "due date format for {$locale} is {$formatted_date}" );
}

// Taken, given, due and returned sentences at unit level, dateless variants included.
tw_assert( 'Anna Kowalska handed in corrections to “X”.' === IARF_Translation_Work_Notifications::sentence_for( 'handed_in', 'handed_in', [ 'title' => 'X', 'actor_name' => 'Anna Kowalska', 'due_on' => null ] ), 'handed-in sentence' );
tw_assert( 'Someone closed “X”. Thank you for your work.' === IARF_Translation_Work_Notifications::sentence_for( 'closed', 'closed', [ 'title' => 'X', 'actor_name' => '', 'due_on' => null ] ), 'an empty actor name becomes Someone' );
tw_assert( '“X” is no longer yours: Anna Kowalska ended it. What you saved is kept.' === IARF_Translation_Work_Notifications::sentence_for( 'given_back', 'given_back', [ 'title' => 'X', 'actor_name' => 'Anna Kowalska', 'due_on' => null ] ), 'given-back sentence names who ended it without implying they held it' );
tw_assert( '“X” is due in three days.' === IARF_Translation_Work_Notifications::sentence_for( 'due_three_days', 'due_three_days', [ 'title' => 'X', 'actor_name' => '', 'due_on' => null ] ), 'dateless three-days sentence' );
tw_assert( 'Ewa Editor sent “X” back to you.' === IARF_Translation_Work_Notifications::sentence_for( 'returned', 'returned', [ 'title' => 'X', 'actor_name' => 'Ewa Editor', 'due_on' => null ] ), 'dateless returned sentence' );
tw_assert( 'You took “X”.' === IARF_Translation_Work_Notifications::sentence_for( 'taken', 'self', [ 'title' => 'X', 'actor_name' => '', 'due_on' => null ] ), 'dateless self-taken sentence' );
tw_assert( 'A piece of translation work has changed.' === IARF_Translation_Work_Notifications::sentence_for( 'nonsense', 'nonsense', [ 'title' => 'X', 'actor_name' => '', 'due_on' => null ] ), 'unknown kinds fall back to the plain sentence' );

echo "Translation work notifications test passed.\n";
