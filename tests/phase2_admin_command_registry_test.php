<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_hex_color( $value ) {
    return preg_match( '/^#(?:[a-f0-9]{3}|[a-f0-9]{6})$/i', (string) $value ) ? strtolower( (string) $value ) : '';
}
function wp_kses_post( $value ): string { return (string) $value; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-bus.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-registry.php';

final class Phase2_Registry_Repository implements IARF_Webhook_Event_Repository {
    public function insert_processing( array $row ) { return 1; }
    public function find( string $provider, string $event_key ) { return null; }
    public function reclaim( int $id, int $now, int $lease_before ) { return false; }
    public function finish( int $id, string $state, string $result_json, int $now ) { return true; }
    public function release( int $id, int $now ) { return true; }
    public function claim_retryable( int $id, int $now ) { return false; }
    public function cleanup( int $before, int $limit ) { return 0; }
}

function phase2_registry_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['phase2_registry_passes'] = ++$passes;
}

$bus = new IARF_Admin_Command_Bus(
    new IARF_Webhook_Event_Store( new Phase2_Registry_Repository() ),
    new IARF_Admin_Command_Confirmation( str_repeat( 'x', 32 ) )
);
IARF_Admin_Command_Registry::register_defaults( $bus );

$expected = [
    'system.global-settings.update',
    'notifications.preferences.bulk-update',
    'analytics.preferences.update',
    'analytics.settings.update',
    'analytics.stats.purge',
    'lms.zoom-settings.update',
    'lms.settings.update',
    'topics.index.rebuild',
    'integration.vapid.legacy-options.purge',
];
foreach ( $expected as $name ) {
    phase2_registry_assert( $bus->has( $name ), "default registry contains {$name}" );
}
phase2_registry_assert( ! $bus->has( 'conversations.reconstruct' ), 'the whole-table conversation reconstruction is not offered' );

$context = new IARF_Admin_Command_Context(
    7,
    'rest',
    true,
    'registry-request-0001',
    static fn( string $capability ): bool => $capability === 'manage_options'
);
$invalid_cases = [
    [ 'system.global-settings.update', [ 'feed_image_style' => 'full', 'secret' => 'x' ] ],
    [ 'notifications.preferences.bulk-update', [ 'value' => 'hourly' ] ],
    [ 'analytics.preferences.update', [ 'excluded_ids' => [ 1, '2' ] ] ],
    [ 'analytics.settings.update', [ 'raw_retention_days' => 0 ] ],
    [ 'analytics.settings.update', [ 'raw_retention_days' => 29 ] ],
    [ 'analytics.settings.update', [ 'raw_retention_days' => 3651 ] ],
    [ 'analytics.settings.update', [ 'raw_retention_days' => '30' ] ],
    [ 'analytics.settings.update', [ 'raw_retention_days' => 30.0 ] ],
    [ 'analytics.settings.update', [ 'raw_retention_days' => 30, 'extra' => true ] ],
    [ 'analytics.stats.purge', [ 'unexpected' => true ] ],
    [ 'lms.zoom-settings.update', [ 'client_secret' => 'must-not-enter-the-app' ] ],
    [ 'lms.settings.update', [ 'async_publication_enabled' => 1 ] ],
    [ 'topics.index.rebuild', [ 'scope' => 'all' ] ],
    [ 'integration.vapid.legacy-options.purge', [ 'private_key' => 'must-not-enter-the-app' ] ],
];
foreach ( $invalid_cases as [ $name, $payload ] ) {
    $result = $bus->execute( $name, $payload, $context );
    phase2_registry_assert(
        is_wp_error( $result ) && $result->get_error_code() === 'invalid_command_payload',
        "{$name} rejects data outside its typed schema"
    );
}

foreach ( [ 30, 3650 ] as $days ) {
    $valid_settings = IARF_Admin_Command_Registry::validate_analytics_settings( [ 'raw_retention_days' => $days ] );
    phase2_registry_assert(
        ! is_wp_error( $valid_settings ) && ( $valid_settings['raw_retention_days'] ?? null ) === $days,
        "analytics settings accept the {$days}-day boundary"
    );
}

$valid_zoom_host = IARF_Admin_Command_Registry::validate_zoom_settings( [ 'host_user' => 'licensed-host@example.org' ] );
phase2_registry_assert( ! is_wp_error( $valid_zoom_host ) && ( $valid_zoom_host['host_user'] ?? '' ) === 'licensed-host@example.org', 'Zoom settings accept a bounded configured host user' );
$invalid_zoom_host = IARF_Admin_Command_Registry::validate_zoom_settings( [ 'host_user' => 'me' ] );
phase2_registry_assert( is_wp_error( $invalid_zoom_host ), 'Zoom settings reject the S2S-incompatible me alias' );
$zoom_room = IARF_Admin_Command_Registry::validate_zoom_settings( [ 'waiting_room' => true, 'join_before_host' => false ] );
phase2_registry_assert( ! is_wp_error( $zoom_room ) && true === $zoom_room['waiting_room'] && false === $zoom_room['join_before_host'], 'Zoom settings accept the waiting room and joining-before-host flags as booleans' );
phase2_registry_assert( is_wp_error( IARF_Admin_Command_Registry::validate_zoom_settings( [ 'waiting_room' => '1' ] ) ), 'Zoom settings refuse a waiting room flag that is not a boolean' );

echo 'Phase 2 admin-command registry tests passed (' . (int) $GLOBALS['phase2_registry_passes'] . " assertions).\n";
