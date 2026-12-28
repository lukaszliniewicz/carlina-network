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
function add_action( ...$arguments ): bool { return true; }

$GLOBALS['bulk_group_meta'] = [];
function get_users( array $args = [] ): array { return array_keys( $GLOBALS['bulk_group_meta'] ); }
function count_users(): array { return [ 'total_users' => count( $GLOBALS['bulk_group_meta'] ) ]; }
function get_user_meta( $user_id, $key, $single = false ) {
    return $GLOBALS['bulk_group_meta'][ (int) $user_id ][ $key ] ?? '';
}
function update_user_meta( $user_id, $key, $value ): bool {
    $GLOBALS['bulk_group_meta'][ (int) $user_id ][ $key ] = $value;
    return true;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-bus.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-registry.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-system-service.php';

final class Bulk_Group_Repository implements IARF_Webhook_Event_Repository {
    public function insert_processing( array $row ) { return 1; }
    public function find( string $provider, string $event_key ) { return null; }
    public function reclaim( int $id, int $now, int $lease_before ) { return false; }
    public function finish( int $id, string $state, string $result_json, int $now ) { return true; }
    public function release( int $id, int $now ) { return true; }
    public function claim_retryable( int $id, int $now ) { return false; }
    public function cleanup( int $before, int $limit ) { return 0; }
}

function bulk_group_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['bulk_group_passes'] = ( $GLOBALS['bulk_group_passes'] ?? 0 ) + 1;
}

/**
 * Member 1 has e-mail, push and in-app on, a per-group e-mail choice and a
 * per-group push choice. Member 2 has push and in-app off. Member 3 has turned
 * e-mail off. Member 4 has push on and in-app off.
 */
function bulk_group_seed(): void {
    $GLOBALS['bulk_group_meta'] = [
        1 => [ 'iarf_notification_prefs' => iarf_notification_normalize_preferences( [
            'email_frequency' => 'daily',
            'push_enabled'    => true,
            'in_app_enabled'  => true,
            'groups'          => [
                7 => [ 'email_frequency' => 'none' ],
                8 => [ 'email_frequency' => 'inherit', 'push_enabled' => false ],
            ],
        ] ) ],
        2 => [ 'iarf_notification_prefs' => iarf_notification_normalize_preferences( [
            'email_frequency' => 'weekly',
            'push_enabled'    => false,
            'in_app_enabled'  => false,
        ] ) ],
        3 => [ 'iarf_notification_prefs' => iarf_notification_normalize_preferences( [
            'email_frequency' => 'none',
            'push_enabled'    => true,
            'in_app_enabled'  => true,
            'groups'          => [ 7 => [ 'email_frequency' => 'weekly' ] ],
        ] ) ],
        4 => [ 'iarf_notification_prefs' => iarf_notification_normalize_preferences( [
            'email_frequency' => 'immediate',
            'push_enabled'    => true,
            'in_app_enabled'  => false,
        ] ) ],
    ];
}

$bus = new IARF_Admin_Command_Bus(
    new IARF_Webhook_Event_Store( new Bulk_Group_Repository() ),
    new IARF_Admin_Command_Confirmation( str_repeat( 'x', 32 ) )
);
IARF_Admin_Command_Registry::register_defaults( $bus );

$context = new IARF_Admin_Command_Context(
    42,
    'rest',
    true,
    '',
    static fn( string $capability ): bool => $capability === 'manage_options'
);

bulk_group_seed();
$before = $GLOBALS['bulk_group_meta'];
$preview = $bus->preview( 'notifications.preferences.bulk-update', [ 'value' => 'weekly' ], $context );
bulk_group_assert( ! is_wp_error( $preview ), 'the bulk command previews' );
bulk_group_assert( $GLOBALS['bulk_group_meta'] === $before, 'the preview writes nothing' );
bulk_group_assert(
    ( $preview['preview']['affected_user_count'] ?? null ) === 3,
    'the preview counts only the members whose e-mail will change'
);
bulk_group_assert(
    ( $preview['preview']['skipped_user_count'] ?? null ) === 1,
    'the preview counts the members who have turned e-mail off as skipped'
);

$result = ( new IARF_System_Service() )->admin_bulk_set_group_prefs( [ 'value' => 'weekly' ] );
bulk_group_assert(
    ( $result['updated_count'] ?? null ) === 3 && ( $result['skipped_count'] ?? null ) === 1,
    'the command reports the members it changed and the members it skipped'
);
bulk_group_assert(
    $GLOBALS['bulk_group_meta'][3] === $before[3],
    'a member who has turned e-mail off is left exactly as stored'
);

$member_one = iarf_notification_get_preferences( 1, false );
bulk_group_assert( $member_one['email_frequency'] === 'weekly', 'the e-mail frequency is set for a member who receives e-mail' );
bulk_group_assert( $member_one['push_enabled'] === true && $member_one['in_app_enabled'] === true, 'push and in-app stay as they were for an enabled member' );
bulk_group_assert( $member_one['groups'][7]['email_frequency'] === 'inherit', 'a single-group e-mail choice is reset to follow the default' );
bulk_group_assert(
    $member_one['groups'][8]['email_frequency'] === 'inherit' && $member_one['groups'][8]['push_enabled'] === false,
    'a single-group push choice survives the e-mail reset'
);

$member_two = iarf_notification_get_preferences( 2, false );
bulk_group_assert(
    $member_two['email_frequency'] === 'weekly' && $member_two['push_enabled'] === false && $member_two['in_app_enabled'] === false,
    'push and in-app stay off for a member who had turned them off'
);

$member_four = iarf_notification_get_preferences( 4, false );
bulk_group_assert(
    $member_four['email_frequency'] === 'weekly' && $member_four['push_enabled'] === true && $member_four['in_app_enabled'] === false,
    'push and in-app keep their own values for every other member'
);

bulk_group_seed();
( new IARF_System_Service() )->admin_bulk_set_group_prefs( [ 'value' => 'none' ] );
$member_one = iarf_notification_get_preferences( 1, false );
bulk_group_assert(
    $member_one['email_frequency'] === 'none' && $member_one['push_enabled'] === true && $member_one['in_app_enabled'] === true,
    'choosing no e-mail turns e-mail off without switching push or in-app off'
);
bulk_group_assert( $GLOBALS['bulk_group_meta'][3] === $before[3], 'choosing no e-mail leaves a member who had already turned e-mail off untouched' );

echo 'Bulk group e-mail frequency tests passed (' . (int) $GLOBALS['bulk_group_passes'] . " assertions).\n";
