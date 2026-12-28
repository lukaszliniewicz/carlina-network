<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
function iarf_network_short_name(): string { return 'IARF'; }
define( 'DAY_IN_SECONDS', 86400 );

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
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function rest_get_authenticated_app_password() { return $GLOBALS['phase2_mcp_app_password']; }
function is_user_logged_in(): bool { return $GLOBALS['phase2_mcp_logged_in']; }
function get_current_user_id(): int { return 42; }
function current_user_can( $capability ): bool { return $capability === 'manage_options' && $GLOBALS['phase2_mcp_admin']; }
function is_super_admin( $user_id = null ): bool { return false; }
function get_option( $name, $default = false ) {
    return $name === 'iarf_lms_partner_learning_collection_id'
        ? $GLOBALS['phase2_mcp_collection_id']
        : $default;
}
function iarf_security_audit_event( $event, $context ): void {
    $GLOBALS['phase2_command_audit'][] = [ $event, $context ];
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-bus.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-registry.php';

final class Phase2_Command_Repository implements IARF_Webhook_Event_Repository {
    public array $rows = [];
    private int $next_id = 1;
    public function insert_processing( array $row ) {
        foreach ( $this->rows as $existing ) {
            if ( $existing['provider'] === $row['provider'] && $existing['event_key'] === $row['event_key'] ) return false;
        }
        $row['id'] = $this->next_id++;
        $this->rows[$row['id']] = $row;
        return $row['id'];
    }
    public function find( string $provider, string $event_key ) {
        foreach ( $this->rows as $row ) if ( $row['provider'] === $provider && $row['event_key'] === $event_key ) return $row;
        return null;
    }
    public function reclaim( int $id, int $now, int $lease_before ) { return false; }
    public function finish( int $id, string $state, string $result_json, int $now ) {
        if ( $this->rows[$id]['state'] !== 'processing' ) return false;
        $this->rows[$id]['state'] = $state;
        $this->rows[$id]['result_json'] = $result_json;
        $this->rows[$id]['processing_at'] = 0;
        $this->rows[$id]['completed_at'] = $now;
        $this->rows[$id]['updated_at'] = $now;
        return true;
    }
    public function release( int $id, int $now ) {
        if ( $this->rows[$id]['state'] !== 'processing' ) return false;
        $this->rows[$id]['state'] = 'retryable';
        return true;
    }
    public function claim_retryable( int $id, int $now ) {
        if ( $this->rows[$id]['state'] !== 'retryable' ) return false;
        $this->rows[$id]['state'] = 'processing';
        $this->rows[$id]['processing_at'] = $now;
        return true;
    }
    public function cleanup( int $before, int $limit ) { return 0; }
}
final class Phase2_Command_Transactions implements IARF_Webhook_Transaction_Boundary {
    public int $begins = 0;
    public int $commits = 0;
    public int $rollbacks = 0;
    public function begin() { $this->begins++; return true; }
    public function commit() { $this->commits++; return true; }
    public function rollback() { $this->rollbacks++; return true; }
}

function phase2_command_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['phase2_command_passes'] = ++$passes;
}

$clock = 1_780_000_000;
$used_confirmations = [];
$confirmation_sequence = 0;
$confirmation = new IARF_Admin_Command_Confirmation(
    static fn(): string => 'admin-confirmation-secret-0123456789abcdef',
    static function() use ( &$clock ): int { return $clock; },
    static function( string $nonce, int $ttl ) use ( &$used_confirmations ): bool {
        if ( isset( $used_confirmations[$nonce] ) ) return false;
        $used_confirmations[$nonce] = $ttl;
        return true;
    },
    static function( int $bytes ) use ( &$confirmation_sequence ): string {
        $confirmation_sequence++;
        return str_repeat( chr( 0x70 + $confirmation_sequence ), $bytes );
    }
);
$repository = new Phase2_Command_Repository();
$events = new IARF_Webhook_Event_Store(
    $repository,
    static function() use ( &$clock ): int { return $clock; }
);
$transactions = new Phase2_Command_Transactions();
$bus = new IARF_Admin_Command_Bus( $events, $confirmation, $transactions );
$GLOBALS['phase2_mcp_app_password'] = 'test-application-password';
$GLOBALS['phase2_mcp_logged_in'] = true;
$GLOBALS['phase2_mcp_admin'] = true;
$GLOBALS['phase2_mcp_collection_id'] = 0;
$GLOBALS['iarf_admin_command_bus'] = $bus;

$setting_mutations = 0;
$bus->register( new IARF_Admin_Command_Definition( 'settings.global.update', [
    'capability' => 'manage_options',
    'validate' => static function( array $payload ) {
        if ( array_keys( $payload ) !== [ 'enabled' ] || ! is_bool( $payload['enabled'] ) ) {
            return new WP_Error( 'invalid_command_payload', 'Invalid settings payload.', [ 'status' => 400 ] );
        }
        return $payload;
    },
    'execute' => static function( array $payload ) use ( &$setting_mutations ) {
        $setting_mutations++;
        return [ 'success' => true, 'enabled' => $payload['enabled'] ];
    },
    'transactional' => true,
] ) );

$lms_settings_mutations = 0;
$last_lms_settings_source = '';
$bus->register( new IARF_Admin_Command_Definition( 'lms.settings.update', [
    'capability' => 'manage_options',
    'validate' => [ IARF_Admin_Command_Registry::class, 'validate_lms_settings' ],
    'execute' => static function( array $payload, IARF_Admin_Command_Context $context ) use ( &$lms_settings_mutations, &$last_lms_settings_source ) {
        $lms_settings_mutations++;
        $last_lms_settings_source = $context->source();
        return [ 'success' => true, 'settings' => $payload ];
    },
    'transactional' => true,
] ) );

$rebuilds = 0;
$bus->register( new IARF_Admin_Command_Definition( 'maintenance.destructive-rebuild', [
    'capability' => 'manage_options',
    'destructive' => true,
    'validate' => static function( array $payload ) {
        if ( $payload !== [ 'include_archived' => false ] ) {
            return new WP_Error( 'invalid_command_payload', 'Invalid reconstruction payload.', [ 'status' => 400 ] );
        }
        return $payload;
    },
    'preview' => static fn( array $payload ) => [
        'will_replace_tables' => [ 'threads', 'participants', 'messages' ],
        'backup_required' => true,
    ],
    'execute' => static function( array $payload ) use ( &$rebuilds ) {
        $rebuilds++;
        return [ 'success' => true, 'threads' => 17 ];
    },
] ) );

$media_mutations = 0;
$bus->register( new IARF_Admin_Command_Definition( 'media.activity-attachments.migrate', [
    'capability' => 'manage_options',
    'destructive' => static fn( array $payload ): bool => ! $payload['dry_run'],
    'validate' => static function( array $payload ) {
        if ( array_keys( $payload ) !== [ 'dry_run' ] || ! is_bool( $payload['dry_run'] ) ) {
            return new WP_Error( 'invalid_command_payload', 'Invalid media migration payload.', [ 'status' => 400 ] );
        }
        return $payload;
    },
    'preview' => static fn( array $payload ) => [ 'dry_run' => true, 'rows_changed' => 3 ],
    'execute' => static function( array $payload ) use ( &$media_mutations ) {
        if ( ! $payload['dry_run'] ) $media_mutations++;
        return [ 'success' => true, 'dry_run' => $payload['dry_run'] ];
    },
] ) );

$capabilities = [ 'manage_options' => true ];
$context = static function(
    bool $nonce = true,
    string $key = 'command-key-00000001',
    int $actor = 42
) use ( &$capabilities ) {
    return new IARF_Admin_Command_Context(
        $actor,
        'rest',
        $nonce,
        $key,
        static fn( string $capability ): bool => ! empty( $capabilities[$capability] )
    );
};

$no_nonce = $bus->execute( 'settings.global.update', [ 'enabled' => true ], $context( false ) );
phase2_command_assert( is_wp_error( $no_nonce ) && $no_nonce->get_error_code() === 'admin_command_nonce_required', 'commands require explicit CSRF proof' );
phase2_command_assert( $setting_mutations === 0, 'failed command proof causes no mutation' );

$capabilities['manage_options'] = false;
$forbidden = $bus->execute( 'settings.global.update', [ 'enabled' => true ], $context() );
phase2_command_assert( is_wp_error( $forbidden ) && $forbidden->get_error_code() === 'admin_command_forbidden', 'command capability is checked centrally' );
$capabilities['manage_options'] = true;

$invalid = $bus->execute(
    'settings.global.update',
    [ 'enabled' => true, 'unexpected' => 'field' ],
    $context()
);
phase2_command_assert( is_wp_error( $invalid ) && $invalid->get_error_code() === 'invalid_command_payload', 'typed schemas reject extra fields' );

$first = $bus->execute(
    'settings.global.update',
    [ 'enabled' => true ],
    $context( true, 'settings-request-0001' )
);
phase2_command_assert( ! is_wp_error( $first ) && $first['enabled'] === true, 'valid typed command executes' );
phase2_command_assert( $setting_mutations === 1 && $transactions->commits === 1, 'transactional command mutates and commits once' );
$retry = $bus->execute(
    'settings.global.update',
    [ 'enabled' => true ],
    $context( true, 'settings-request-0001' )
);
phase2_command_assert( $retry === $first && $setting_mutations === 1, 'same idempotency key and payload returns the stored result' );
$conflict = $bus->execute(
    'settings.global.update',
    [ 'enabled' => false ],
    $context( true, 'settings-request-0001' )
);
phase2_command_assert( is_wp_error( $conflict ) && $conflict->get_error_code() === 'webhook_event_conflict', 'idempotency key cannot cross payloads' );

$preview = $bus->preview(
    'maintenance.destructive-rebuild',
    [ 'include_archived' => false ],
    $context( true, '' )
);
phase2_command_assert(
    ! is_wp_error( $preview )
        && $preview['preview']['backup_required'] === true
        && preg_match( '/^\d{10}\.[a-f0-9]{32}\.[a-f0-9]{64}$/', $preview['confirmation_token'] ),
    'destructive preview returns impact and a short-lived signed confirmation'
);
phase2_command_assert( $rebuilds === 0, 'preview performs no destructive work' );

$without_confirmation = $bus->execute(
    'maintenance.destructive-rebuild',
    [ 'include_archived' => false ],
    $context( true, 'rebuild-request-001' )
);
phase2_command_assert(
    is_wp_error( $without_confirmation )
        && $without_confirmation->get_error_code() === 'admin_command_confirmation_required',
    'destructive execution cannot bypass preview confirmation'
);
$confirmed = $bus->execute(
    'maintenance.destructive-rebuild',
    [
        'include_archived' => false,
        '_confirmation_token' => $preview['confirmation_token'],
    ],
    $context( true, 'rebuild-request-001' )
);
phase2_command_assert( ! is_wp_error( $confirmed ) && $confirmed['threads'] === 17, 'matching confirmation executes the destructive command' );
phase2_command_assert( $rebuilds === 1, 'confirmed destructive command runs once' );
$confirmed_retry = $bus->execute(
    'maintenance.destructive-rebuild',
    [
        'include_archived' => false,
        '_confirmation_token' => $preview['confirmation_token'],
    ],
    $context( true, 'rebuild-request-001' )
);
phase2_command_assert( $confirmed_retry === $confirmed && $rebuilds === 1, 'lost-response retry succeeds after one-shot confirmation consumption' );
$reused_confirmation = $bus->execute(
    'maintenance.destructive-rebuild',
    [
        'include_archived' => false,
        '_confirmation_token' => $preview['confirmation_token'],
    ],
    $context( true, 'rebuild-request-002' )
);
phase2_command_assert(
    is_wp_error( $reused_confirmation )
        && $reused_confirmation->get_error_code() === 'admin_command_confirmation_used',
    'one confirmation cannot authorize a second destructive operation'
);
phase2_command_assert(
    count( $GLOBALS['phase2_command_audit'] ) >= 2
        && ! str_contains( json_encode( $GLOBALS['phase2_command_audit'] ), 'admin-confirmation-secret' ),
    'commands emit secret-free structured audit events'
);

$media_dry_run = $bus->execute(
    'media.activity-attachments.migrate',
    [ 'dry_run' => true ],
    $context( true, 'media-dry-run-00001' )
);
phase2_command_assert(
    ! is_wp_error( $media_dry_run ) && $media_dry_run['dry_run'] === true,
    'payload-dependent non-destructive mode executes without confirmation'
);
$media_apply_without_preview = $bus->execute(
    'media.activity-attachments.migrate',
    [ 'dry_run' => false ],
    $context( true, 'media-apply-run-0001' )
);
phase2_command_assert(
    is_wp_error( $media_apply_without_preview )
        && $media_apply_without_preview->get_error_code() === 'admin_command_confirmation_required',
    'payload-dependent destructive mode cannot bypass preview confirmation'
);
$media_preview = $bus->preview(
    'media.activity-attachments.migrate',
    [ 'dry_run' => false ],
    $context( true, '' )
);
phase2_command_assert(
    ! is_wp_error( $media_preview ) && ! empty( $media_preview['confirmation_token'] ),
    'payload-dependent destructive preview issues a bound confirmation'
);
$media_apply = $bus->execute(
    'media.activity-attachments.migrate',
    [
        'dry_run' => false,
        '_confirmation_token' => $media_preview['confirmation_token'],
    ],
    $context( true, 'media-apply-run-0001' )
);
phase2_command_assert(
    ! is_wp_error( $media_apply ) && $media_mutations === 1,
    'payload-dependent destructive mode executes once after confirmation'
);

$GLOBALS['phase2_mcp_app_password'] = null;
$mcp_unauthenticated = iarf_dispatch_admin_mcp_lms_settings(
    [ 'partner_learning_collection_id' => 731 ],
    'partner-config-20260829'
);
phase2_command_assert(
    is_wp_error( $mcp_unauthenticated ) && $mcp_unauthenticated->get_error_code() === 'iarf_mcp_authentication_required',
    'MCP settings bridge requires an Application Password'
);

$GLOBALS['phase2_mcp_app_password'] = 'test-application-password';
$GLOBALS['phase2_mcp_admin'] = false;
$mcp_forbidden = iarf_dispatch_admin_mcp_lms_settings(
    [ 'partner_learning_collection_id' => 731 ],
    'partner-config-20260829'
);
phase2_command_assert(
    is_wp_error( $mcp_forbidden ) && $mcp_forbidden->get_error_code() === 'iarf_mcp_admin_required',
    'MCP settings bridge requires administrator authority'
);

$GLOBALS['phase2_mcp_admin'] = true;
$mcp_enable_without_collection = iarf_dispatch_admin_mcp_lms_settings(
    [ 'partner_learning_enabled' => true ],
    'partner-enable-20260829'
);
phase2_command_assert(
    is_wp_error( $mcp_enable_without_collection ) && $mcp_enable_without_collection->get_error_code() === 'iarf_mcp_partner_collection_required',
    'MCP settings bridge will not enable Partner Learning without a configured Library root'
);

$mcp_configure = iarf_dispatch_admin_mcp_lms_settings(
    [ 'partner_learning_collection_id' => 731 ],
    'partner-config-20260829'
);
phase2_command_assert(
    ! is_wp_error( $mcp_configure )
        && $mcp_configure['settings']['partner_learning_collection_id'] === 731
        && $last_lms_settings_source === 'mcp',
    'MCP settings bridge executes only the fixed LMS command with MCP provenance'
);
phase2_command_assert( $lms_settings_mutations === 1, 'MCP settings command mutates once' );
$mcp_configure_retry = iarf_dispatch_admin_mcp_lms_settings(
    [ 'partner_learning_collection_id' => 731 ],
    'partner-config-20260829'
);
phase2_command_assert(
    $mcp_configure_retry === $mcp_configure && $lms_settings_mutations === 1,
    'MCP settings retry returns the stored result without another mutation'
);
$mcp_configure_conflict = iarf_dispatch_admin_mcp_lms_settings(
    [ 'partner_learning_collection_id' => 732 ],
    'partner-config-20260829'
);
phase2_command_assert(
    is_wp_error( $mcp_configure_conflict ) && $mcp_configure_conflict->get_error_code() === 'webhook_event_conflict',
    'MCP settings idempotency key cannot be reused across payloads'
);

$GLOBALS['phase2_mcp_collection_id'] = 732;
$mcp_enable = iarf_dispatch_admin_mcp_lms_settings(
    [ 'partner_learning_enabled' => true, 'partner_learning_collection_id' => 731 ],
    'partner-enable-20260829'
);
phase2_command_assert(
    ! is_wp_error( $mcp_enable )
        && $mcp_enable['settings']['partner_learning_enabled'] === true
        && $mcp_enable['settings']['partner_learning_collection_id'] === 731,
    'MCP settings bridge atomically enables the caller-selected collection after an intervening reconfiguration'
);

$saved_bus = $GLOBALS['iarf_admin_command_bus'];
$GLOBALS['iarf_admin_command_bus'] = null;
$mcp_unavailable = iarf_dispatch_admin_mcp_lms_settings(
    [ 'partner_learning_enabled' => false ],
    'partner-disable-20260829'
);
phase2_command_assert(
    is_wp_error( $mcp_unavailable ) && $mcp_unavailable->get_error_code() === 'admin_command_unavailable',
    'MCP settings bridge fails closed when the admin command bus is unavailable'
);
$GLOBALS['iarf_admin_command_bus'] = $saved_bus;

echo 'Phase 2 admin-command bus tests passed (' . (int) $GLOBALS['phase2_command_passes'] . " assertions).\n";
