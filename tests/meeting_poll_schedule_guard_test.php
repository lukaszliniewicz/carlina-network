<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( string $code = '', string $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }

    public function get_error_data() {
        return $this->data;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function get_current_user_id(): int {
    return 11;
}

function iarf_meetings_user_can_manage_group( int $user_id, int $group_id ): bool {
    return 11 === $user_id && 5 === $group_id;
}

function groups_get_group( array $args ): object {
    return (object) [ 'id' => (int) ( $args['group_id'] ?? 0 ), 'name' => 'Test group' ];
}

function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ?? '' );
}

function wp_kses_post( $value ): string {
    return (string) $value;
}

function esc_url_raw( $value ): string {
    return (string) $value;
}

function iarf_default_iana_timezone(): string {
    return 'UTC';
}

function iarf_is_valid_iana_timezone( $value ): bool {
    return in_array( $value, timezone_identifiers_list(), true );
}

function iarf_meetings_sanitize_audience( $value ): string {
    return 'public' === $value ? 'public' : 'network_members';
}

function current_time( string $type ): string {
    return '2026-08-08 12:00:00';
}

final class Meeting_Poll_Guard_Test_DB {
    public string $prefix = 'wp_';
    public int $update_calls = 0;

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace( '/%d/', (string) (int) $arg, $query, 1 );
        }
        return $query;
    }

    public function get_row( string $query ): object {
        return (object) [
            'id' => 41,
            'group_id' => 5,
            'scheduling_poll_id' => 7,
            'status' => 'polling',
        ];
    }

    public function get_var( string $query ): string {
        return 'open';
    }

    public function update( string $table, array $data, array $where ) {
        $this->update_calls++;
        return 1;
    }


}

function meeting_poll_guard_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Meeting poll schedule guard test failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['wpdb'] = new Meeting_Poll_Guard_Test_DB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';

$service = new IARF_Meetings_Service();
$cases = [
    'start_at' => '2026-08-20T10:00:00Z',
    'timezone' => 'Europe/Warsaw',
    'duration_minutes' => 90,
];

foreach ( $cases as $field => $value ) {
    $result = $service->update_meeting( 5, 41, [ $field => $value ] );
    meeting_poll_guard_assert( is_wp_error( $result ), "the open poll allowed a direct {$field} update" );
    meeting_poll_guard_assert( 'meeting_poll_controls_schedule' === $result->get_error_code(), "the {$field} guard returned the wrong conflict code" );
    meeting_poll_guard_assert( 409 === (int) ( $result->get_error_data()['status'] ?? 0 ), "the {$field} guard did not return HTTP 409" );
    meeting_poll_guard_assert( [ $field ] === ( $result->get_error_data()['fields'] ?? [] ), "the {$field} guard did not identify the blocked field" );
}

meeting_poll_guard_assert( 0 === $GLOBALS['wpdb']->update_calls, 'a guarded schedule field reached a database write' );

echo "Meeting poll schedule guard test passed (poll creation persistence is covered by the real-Polls creation fixture).\n";
