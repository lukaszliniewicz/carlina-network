<?php
/** The calendar description links a stored meeting file through the meeting's page, never through a REST nonce. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

function add_action( mixed ...$args ): void {}
function add_filter( mixed ...$args ): void {}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
final class WP_Error {
    public function __construct( private string $code = '', private string $message = '' ) {}
    public function get_error_code(): string { return $this->code; }
}
function wp_kses_post( mixed $value ): string { return (string) $value; }
function esc_html( mixed $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url( mixed $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function groups_get_group( mixed $args = [] ): object { unset( $args ); return (object) [ 'id' => 42, 'slug' => 'council' ]; }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function wp_create_nonce( string $action ): string { return 'nonce-for-' . $action; }
function rest_url( string $path = '' ): string { return 'https://example.test/wp-json/' . $path; }
function add_query_arg( mixed ...$args ): string { return $args[2] . '?' . $args[0] . '=' . rawurlencode( (string) $args[1] ); }

/** Serves artefact rows for the calendar's query, filtered by meeting, group and calendar sharing. */
final class Calendar_Materials_Test_WPDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $artifacts = [];

    public function prepare( string $query, mixed ...$args ): array { return [ 'query' => $query, 'args' => $args ]; }
    public function get_results( mixed $prepared ): array {
        [ $meeting_id, $group_id ] = $prepared['args'];
        $rows = [];
        foreach ( $this->artifacts as $artifact ) {
            if ( (int) $artifact->meeting_id !== (int) $meeting_id || (int) $artifact->group_id !== (int) $group_id ) continue;
            if ( str_contains( $prepared['query'], 'shared_with_calendar = 1' ) && empty( $artifact->shared_with_calendar ) ) continue;
            $rows[] = clone $artifact;
        }
        return $rows;
    }
}

$GLOBALS['wpdb'] = new Calendar_Materials_Test_WPDB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/meeting-reminders.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-calendar-service.php';

function calendar_materials_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Calendar materials test failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['wpdb']->artifacts = [
    (object) [ 'id' => 1, 'meeting_id' => 7, 'group_id' => 42, 'kind' => 'other', 'title' => 'Agenda', 'provider' => 'external', 'url' => 'https://docs.example.test/agenda', 'shared_with_calendar' => 1, 'sort_order' => 1 ],
    (object) [ 'id' => 2, 'meeting_id' => 7, 'group_id' => 42, 'kind' => 'other', 'title' => 'Brief', 'provider' => 'local', 'url' => '', 'shared_with_calendar' => 1, 'sort_order' => 2 ],
];
$meeting = (object) [ 'id' => 7, 'group_id' => 42, 'description' => '<p>Agenda below.</p>', 'calendar_audience' => 'network_members' ];

$service = new IARF_Meeting_Calendar_Service();
$build = new ReflectionMethod( $service, 'build_calendar_description' );
$html = $build->invoke( $service, $meeting );

calendar_materials_assert( str_contains( $html, 'href="https://docs.example.test/agenda">Agenda<' ), 'an external material keeps its own address' );
calendar_materials_assert( str_contains( $html, 'href="https://example.test/network/groups/council/meetings/7">Brief<' ), 'a stored file is linked through the meeting page' );
calendar_materials_assert( ! str_contains( $html, '_wpnonce' ) && ! str_contains( $html, 'wp-json' ), 'the description carries no REST nonce or REST address' );

$meeting->calendar_audience = 'public';
$public_html = $build->invoke( $service, $meeting );
calendar_materials_assert( str_contains( $public_html, 'Agenda' ) && ! str_contains( $public_html, 'Brief' ), 'a public calendar lists no stored file' );

echo "Meeting calendar materials tests passed.\n";
