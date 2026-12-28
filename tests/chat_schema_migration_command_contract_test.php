<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'IARF_CHAT_DB_VERSION', '1.2.0' );

final class Chat_Migration_Contract_Cli_Exception extends RuntimeException {
    public function __construct( public mixed $payload ) {
        parent::__construct( 'WP-CLI error' );
    }
}

final class WP_Error {
    public function __construct(
        private string $code,
        private string $message,
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

final class WP_CLI {
    public static array $lines = [];
    public static array $successes = [];

    public static function line( string $message ): void { self::$lines[] = $message; }
    public static function success( string $message ): void { self::$successes[] = $message; }
    public static function error( $message ): void { throw new Chat_Migration_Contract_Cli_Exception( $message ); }
}

final class Chat_Migration_Contract_WPDB {
    public string $prefix = 'wp_';
    public bool $physical_schema_ready = false;
    public bool $composite_participant_key_index = false;

    public function prepare( string $query, ...$args ): string { return $query; }
    public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }

    public function get_var( string $query ) {
        if ( str_contains( $query, 'SHOW TABLES LIKE' ) ) return 'wp_iarf_chat_threads';
        if ( str_contains( $query, 'duplicate_participant_keys' ) ) return 0;
        if ( str_contains( $query, 'SELECT COUNT(*) FROM wp_iarf_chat_threads' ) ) return 0;
        return null;
    }

    public function get_results( string $query ): array {
        if ( str_contains( $query, 'SHOW COLUMNS FROM' ) ) {
            return [ (object) [ 'Field' => 'participant_key' ] ];
        }
        if ( str_contains( $query, 'SHOW INDEX FROM' ) && $this->physical_schema_ready ) {
            $indexes = [ (object) [
                'Key_name' => 'participant_key',
                'Non_unique' => 0,
                'Column_name' => 'participant_key',
                'Seq_in_index' => 1,
            ] ];
            if ( $this->composite_participant_key_index ) {
                $indexes[] = (object) [
                    'Key_name' => 'participant_key',
                    'Non_unique' => 0,
                    'Column_name' => 'other_column',
                    'Seq_in_index' => 2,
                ];
            }
            return $indexes;
        }
        return [];
    }

    public function get_col( string $query ): array { return []; }
}

$GLOBALS['chat_migration_contract_options'] = [
    'iarf_chat_db_version' => '1.1.0',
    'iarf_chat_schema_migration_target_version' => '',
    'iarf_chat_schema_migration_pending' => '0',
    'iarf_chat_migration_complete_v1' => '1',
];
$GLOBALS['chat_migration_contract_updates'] = [];
$GLOBALS['chat_migration_contract_locks'] = [];
$GLOBALS['chat_migration_contract_throw_after_pending_zero'] = false;
$GLOBALS['wpdb'] = new Chat_Migration_Contract_WPDB();

function get_option( string $key, $default = false ) {
    return $GLOBALS['chat_migration_contract_options'][ $key ] ?? $default;
}

function update_option( string $key, $value, $autoload = null ): bool {
    $GLOBALS['chat_migration_contract_options'][ $key ] = $value;
    $GLOBALS['chat_migration_contract_updates'][] = [ $key, $value ];
    if (
        $key === 'iarf_chat_schema_migration_pending'
        && $value === '0'
        && $GLOBALS['chat_migration_contract_throw_after_pending_zero']
    ) {
        $GLOBALS['chat_migration_contract_throw_after_pending_zero'] = false;
        throw new RuntimeException( 'Simulated option hook failure after persistence.' );
    }
    return true;
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function rest_ensure_response( $value ) { return $value; }
function iarf_chat_acquire_schema_lock( int $timeout_seconds = 0 ): bool {
    $GLOBALS['chat_migration_contract_locks'][] = [ 'acquire', $timeout_seconds ];
    return true;
}
function iarf_chat_release_schema_lock(): void {
    $GLOBALS['chat_migration_contract_locks'][] = [ 'release' ];
}
function iarf_chat_install(): void { $GLOBALS['chat_migration_contract_updates'][] = [ 'install' ]; }
function iarf_chat_run_migration(): void { $GLOBALS['chat_migration_contract_updates'][] = [ 'legacy_migration' ]; }
function iarf_chat_participant_key( array $user_ids ): string {
    sort( $user_ids, SORT_NUMERIC );
    return $user_ids ? hash( 'sha256', implode( ',', $user_ids ) ) : '';
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-chat-migration-command.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

function chat_migration_contract_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Chat migration contract failed: {$message}\n" );
        exit( 1 );
    }
}

$command = new IARF_Chat_Migration_Command();
try {
    $command->apply( [], [ 'yes' => true ] );
    chat_migration_contract_assert( false, 'failed physical audit unexpectedly published migration state' );
} catch ( Chat_Migration_Contract_Cli_Exception $error ) {
    chat_migration_contract_assert( $error->payload instanceof WP_Error, 'failed audit did not return a WP_Error' );
    chat_migration_contract_assert( $error->payload->get_error_code() === 'chat_migration_verification_failed', 'failed audit returned the wrong stable error code' );
}
chat_migration_contract_assert( $GLOBALS['chat_migration_contract_options']['iarf_chat_db_version'] === '1.1.0', 'failed pre-publish audit changed the stored schema version' );
chat_migration_contract_assert( $GLOBALS['chat_migration_contract_options']['iarf_chat_schema_migration_pending'] === '1', 'failed pre-publish audit did not leave migration pending' );
chat_migration_contract_assert( $GLOBALS['chat_migration_contract_locks'] === [ [ 'acquire', 30 ], [ 'release' ] ], 'migration lock was not held and released around failed apply' );

$GLOBALS['chat_migration_contract_options'] = [
    'iarf_chat_db_version' => '1.1.0',
    'iarf_chat_schema_migration_target_version' => '',
    'iarf_chat_schema_migration_pending' => '0',
    'iarf_chat_migration_complete_v1' => '1',
];
$GLOBALS['chat_migration_contract_updates'] = [];
$GLOBALS['chat_migration_contract_locks'] = [];
$GLOBALS['chat_migration_contract_throw_after_pending_zero'] = true;
$GLOBALS['wpdb']->physical_schema_ready = true;
try {
    $command->apply( [], [ 'yes' => true ] );
    chat_migration_contract_assert( false, 'post-persistence publication failure unexpectedly succeeded' );
} catch ( Chat_Migration_Contract_Cli_Exception $error ) {
    chat_migration_contract_assert( $error->payload instanceof WP_Error, 'publication failure did not return a WP_Error' );
    chat_migration_contract_assert( $error->payload->get_error_code() === 'chat_migration_failed', 'publication failure returned the wrong stable error code' );
}
chat_migration_contract_assert( $GLOBALS['chat_migration_contract_options']['iarf_chat_db_version'] === IARF_CHAT_DB_VERSION, 'publication failure did not reach the version publication step' );
chat_migration_contract_assert( $GLOBALS['chat_migration_contract_options']['iarf_chat_schema_migration_pending'] === '1', 'publication failure left runtime messaging open' );
chat_migration_contract_assert( $GLOBALS['chat_migration_contract_locks'] === [ [ 'acquire', 30 ], [ 'release' ] ], 'migration lock was not released after publication failure' );

$audit = new ReflectionMethod( $command, 'audit' );
$audit->setAccessible( true );
$wpdb = $GLOBALS['wpdb'];
$GLOBALS['chat_migration_contract_options']['iarf_chat_db_version'] = IARF_CHAT_DB_VERSION;
$GLOBALS['chat_migration_contract_options']['iarf_chat_schema_migration_pending'] = '0';
$wpdb->physical_schema_ready = true;
$ready_report = $audit->invoke( $command );
chat_migration_contract_assert( $ready_report['version_ready'] === true && $ready_report['migration_pending'] === false && $ready_report['schema_ready'] === true, 'audit did not publish readiness for exact version and pending=0' );

$wpdb->composite_participant_key_index = true;
$composite_index_report = $audit->invoke( $command );
chat_migration_contract_assert( $composite_index_report['physical_schema_ready'] === false && $composite_index_report['schema_ready'] === false, 'audit accepted a composite participant_key index that runtime rejects' );
$wpdb->composite_participant_key_index = false;

$GLOBALS['chat_migration_contract_options']['iarf_chat_schema_migration_pending'] = 'pending';
$pending_report = $audit->invoke( $command );
chat_migration_contract_assert( $pending_report['migration_pending'] === true && $pending_report['schema_ready'] === false, 'audit treated a non-zero pending value as ready' );

$GLOBALS['chat_migration_contract_options']['iarf_chat_schema_migration_pending'] = '0';
$GLOBALS['chat_migration_contract_options']['iarf_chat_db_version'] = '1.1.0';
$old_version_report = $audit->invoke( $command );
chat_migration_contract_assert( $old_version_report['version_ready'] === false && $old_version_report['schema_ready'] === false, 'audit treated an old version as ready' );

$service = new IARF_Messaging_Service();
$GLOBALS['chat_migration_contract_options']['iarf_chat_db_version'] = IARF_CHAT_DB_VERSION;
$GLOBALS['chat_migration_contract_options']['iarf_chat_schema_migration_pending'] = 'pending';
$runtime_pending = $service->get_thread_by_participants( '2', 1 );
chat_migration_contract_assert( $runtime_pending instanceof WP_Error && $runtime_pending->get_error_code() === 'chat_migration_pending' && $runtime_pending->get_error_data()['status'] === 503, 'runtime did not fail closed for a non-zero pending value' );

$GLOBALS['chat_migration_contract_options']['iarf_chat_schema_migration_pending'] = '0';
$runtime_ready = $service->get_thread_by_participants( '2', 1 );
chat_migration_contract_assert( is_array( $runtime_ready ) && $runtime_ready['thread_id'] === null, 'runtime rejected exact published readiness' );

echo "Chat schema migration command contract passed.\n";
