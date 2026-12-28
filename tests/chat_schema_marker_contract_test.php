<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'DB_NAME', 'chat-schema-contract-db' );

final class Chat_Schema_Marker_Contract_WPDB {
    public string $prefix = 'wp_';
    public array $queries = [];

    public function prepare( string $query, ...$args ): string {
        return $query;
    }

    public function get_var( string $query ) {
        $this->queries[] = $query;
        if ( str_contains( $query, 'GET_LOCK' ) ) {
            return $GLOBALS['chat_schema_marker_lock_available'] ? '1' : '0';
        }
        if ( str_contains( $query, 'SHOW TABLES LIKE' ) ) {
            return 'wp_iarf_chat_threads';
        }
        if ( str_contains( $query, 'RELEASE_LOCK' ) ) {
            return '1';
        }
        return null;
    }
}

$GLOBALS['chat_schema_marker_options'] = [
    'iarf_chat_db_version' => '1.1.0',
    'iarf_chat_schema_migration_target_version' => '',
    'iarf_chat_schema_migration_pending' => '0',
    'iarf_chat_migration_complete_v1' => '1',
];
$GLOBALS['chat_schema_marker_updates'] = [];
$GLOBALS['chat_schema_marker_lock_available'] = true;
$GLOBALS['wpdb'] = new Chat_Schema_Marker_Contract_WPDB();
$GLOBALS['chat_schema_marker_init'] = null;

function add_filter( ...$arguments ): bool { return true; }
function add_action( string $hook, callable $callback ): void {
    if ( $hook === 'init' ) {
        $GLOBALS['chat_schema_marker_init'] = $callback;
    }
}

function get_option( string $key, $default = false ) {
    return $GLOBALS['chat_schema_marker_options'][ $key ] ?? $default;
}

function update_option( string $key, $value, $autoload = null ): bool {
    $GLOBALS['chat_schema_marker_options'][ $key ] = $value;
    $GLOBALS['chat_schema_marker_updates'][] = [ $key, $value ];
    return true;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-version.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/chat-core.php';

function chat_schema_marker_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Chat schema marker contract failed: {$message}\n" );
        exit( 1 );
    }
}

chat_schema_marker_assert( is_callable( $GLOBALS['chat_schema_marker_init'] ), 'init callback was not registered' );
$lock_name = iarf_chat_schema_lock_name();
chat_schema_marker_assert( strlen( $lock_name ) <= 64 && preg_match( '/\Aiarf_chat_schema_[a-f0-9]{40}\z/', $lock_name ) === 1, 'schema lock name is not deterministic, bounded, and installation-scoped' );

// An old schema marks the target and blocks runtime work under the lock.
( $GLOBALS['chat_schema_marker_init'] )();
chat_schema_marker_assert(
    $GLOBALS['chat_schema_marker_options']['iarf_chat_schema_migration_target_version'] === IARF_CHAT_DB_VERSION
        && $GLOBALS['chat_schema_marker_options']['iarf_chat_schema_migration_pending'] === '1',
    'old schema did not record the target before setting pending'
);

// Simulate apply finalization, then invoke a stale request that started from
// the old version. It must observe the finalized target and leave pending=0.
$GLOBALS['chat_schema_marker_options']['iarf_chat_db_version'] = IARF_CHAT_DB_VERSION;
$GLOBALS['chat_schema_marker_options']['iarf_chat_schema_migration_pending'] = '0';
$GLOBALS['chat_schema_marker_updates'] = [];
( $GLOBALS['chat_schema_marker_init'] )();
chat_schema_marker_assert(
    $GLOBALS['chat_schema_marker_options']['iarf_chat_schema_migration_pending'] === '0'
        && $GLOBALS['chat_schema_marker_updates'] === [],
    'a stale init request reasserted pending after migration finalization'
);

// If the advisory lock is busy, init must leave state untouched; runtime
// readiness remains fail-closed until the migration owner finishes.
$GLOBALS['chat_schema_marker_options']['iarf_chat_db_version'] = '1.1.0';
$GLOBALS['chat_schema_marker_options']['iarf_chat_schema_migration_target_version'] = '';
$GLOBALS['chat_schema_marker_options']['iarf_chat_schema_migration_pending'] = '0';
$GLOBALS['chat_schema_marker_updates'] = [];
$GLOBALS['chat_schema_marker_lock_available'] = false;
( $GLOBALS['chat_schema_marker_init'] )();
chat_schema_marker_assert(
    $GLOBALS['chat_schema_marker_options']['iarf_chat_schema_migration_target_version'] === ''
        && $GLOBALS['chat_schema_marker_options']['iarf_chat_schema_migration_pending'] === '0'
        && $GLOBALS['chat_schema_marker_updates'] === [],
    'init mutated migration state without acquiring the advisory lock'
);

echo "Chat schema marker contract passed.\n";
