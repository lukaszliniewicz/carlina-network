<?php
/**
 * Meetings that courses and groups create on Zoom follow the two Network settings for the waiting room and for
 * joining before the host. An installation that existed before the settings keeps the values it has used; a new
 * installation starts with the waiting room on and joining before the host off. The real LMS Zoom service runs here,
 * with the HTTP calls and WordPress options as stand-ins that record what would be sent.
 */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function get_current_user_id(): int { return 7; }
function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
function iarf_get_config_secret( string $key ): string { unset( $key ); return 'client-secret'; }
function iarf_security_audit_event( string $event, array $context = [] ): void { unset( $event, $context ); }
function get_option( string $key, mixed $default = false ): mixed { return array_key_exists( $key, $GLOBALS['room_options'] ) ? $GLOBALS['room_options'][ $key ] : $default; }
function update_option( string $key, mixed $value, mixed $autoload = null ): bool { unset( $autoload ); $GLOBALS['room_options'][ $key ] = $value; return true; }
function get_transient( string $key ): mixed { unset( $key ); return false; }
function set_transient( string $key, mixed $value, int $ttl ): bool { unset( $key, $value, $ttl ); return true; }
function delete_transient( string $key ): bool { unset( $key ); return true; }
function wp_remote_get( string $url, array $args = [] ): array { unset( $url, $args ); return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'meetings' => [], 'next_page_token' => '' ] ) ]; }
function wp_remote_retrieve_response_code( array $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( array $response ): string { return (string) ( $response['body'] ?? '' ); }

/** Records each provider call; a token call is answered, and a meeting create answers with a new meeting. */
function wp_remote_post( string $url, array $args = [] ): array {
    $GLOBALS['room_calls'][] = [ 'url' => $url, 'body' => json_decode( (string) ( $args['body'] ?? '' ), true ) ];
    if ( str_contains( $url, '/oauth/token' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'access_token' => 'access-token', 'expires_in' => 3600 ] ) ];
    }
    return [
        'response' => [ 'code' => 201 ],
        'body'     => json_encode( [ 'id' => 985001, 'join_url' => 'https://zoom.example/j/985001', 'start_url' => 'https://zoom.example/s/985001', 'password' => 'pw', 'status' => 'waiting' ] ),
    ];
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';

function room_assert( bool $condition, string $message ): void {
    if ( $condition ) return;
    fwrite( STDERR, "FAIL Zoom meeting room settings: {$message}\n" );
    exit( 1 );
}

/** Creates one course or group meeting with the stored options and returns the settings Zoom was sent. */
function room_create_settings( array $options, string $key ): array {
    $GLOBALS['room_options'] = $options + [
        'iarf_zoom_account_id' => 'account-id',
        'iarf_zoom_client_id'  => 'client-id',
        'iarf_zoom_host_user'  => 'owner@example.test',
    ];
    $GLOBALS['room_calls'] = [];
    $meeting = ( new IARF_LMS_Zoom_Service() )->create_meeting( 'Course session', '2030-03-04T10:00:00Z', 60, 'UTC', $key );
    room_assert( ! is_wp_error( $meeting ), 'the meeting is created: ' . ( is_wp_error( $meeting ) ? $meeting->get_error_message() : '' ) );
    $post = array_values( array_filter( $GLOBALS['room_calls'], static fn( array $call ): bool => str_contains( $call['url'], '/meetings' ) && ! str_contains( $call['url'], '/oauth/' ) ) );
    room_assert( 1 === count( $post ) && isset( $post[0]['body']['settings'] ), 'one meeting create is sent' );
    return $post[0]['body']['settings'];
}

// 1. An installation from before the settings: the values used until now.
$existing = room_create_settings( [], '0123456789abcdef0123456789abcdef' );
room_assert( true === $existing['join_before_host'], 'an existing installation keeps joining before the host' );
room_assert( false === $existing['waiting_room'], 'an existing installation keeps the waiting room off' );

// 2. A new installation: the defaults its installer stores when it completes decide the meeting.
$GLOBALS['room_options'] = [];
IARF_LMS_DB_Installer::apply_new_install_defaults();
room_assert( '1' === ( $GLOBALS['room_options']['iarf_zoom_waiting_room'] ?? '' ), 'a new installation stores the waiting room as on' );
room_assert( '0' === ( $GLOBALS['room_options']['iarf_zoom_join_before_host'] ?? '' ), 'a new installation stores joining before the host as off' );
$new = room_create_settings( $GLOBALS['room_options'], 'fedcba9876543210fedcba9876543210' );
room_assert( false === $new['join_before_host'], 'a new installation does not let people join before the host' );
room_assert( true === $new['waiting_room'], 'a new installation starts with the waiting room on' );

// 3. The settings change the next meeting, in both directions.
$changed = room_create_settings( [ 'iarf_zoom_waiting_room' => '0', 'iarf_zoom_join_before_host' => '1' ], '11112222333344445555666677778888' );
room_assert( true === $changed['join_before_host'] && false === $changed['waiting_room'], 'a saved setting is the one Zoom receives' );

// 4. The settings screen stores and reads the two values as booleans.
$GLOBALS['room_options'] = [];
$service = new IARF_LMS_Zoom_Service();
$service->update_settings( [ 'waiting_room' => true, 'join_before_host' => false ] );
room_assert( '1' === $GLOBALS['room_options']['iarf_zoom_waiting_room'] && '0' === $GLOBALS['room_options']['iarf_zoom_join_before_host'], 'the two values are stored as flags' );
$shown = $service->get_settings();
room_assert( true === $shown['waiting_room'] && false === $shown['join_before_host'], 'the settings screen reads the stored values' );
$GLOBALS['room_options'] = [];
$shown = ( new IARF_LMS_Zoom_Service() )->get_settings();
room_assert( false === $shown['waiting_room'] && true === $shown['join_before_host'], 'the settings screen shows the values an existing installation uses' );

echo "PASS Zoom meeting room settings\n";
