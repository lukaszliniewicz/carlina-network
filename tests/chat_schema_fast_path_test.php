<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'DB_NAME', 'chat-fast-path-db' );

/** Stand-in for wpdb: records each statement, so a test can count what a request costs. */
final class Chat_Fast_Path_WPDB {
    public string $prefix = 'wp_';
    /** @var string[] */
    public array $statements = [];
    public bool $threads_table = true;
    public bool $lock_free = true;

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $value = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = (string) preg_replace( '/%[sd]/', $value, $query, 1 );
        }
        return $query;
    }

    public function get_var( string $query ) {
        $this->statements[] = $query;
        if ( str_contains( $query, 'GET_LOCK' ) ) {
            return $this->lock_free ? '1' : '0';
        }
        if ( str_contains( $query, 'RELEASE_LOCK' ) ) {
            return '1';
        }
        if ( str_contains( $query, 'SHOW TABLES LIKE' ) ) {
            return $this->threads_table ? 'wp_iarf_chat_threads' : null;
        }
        return null;
    }

    public function get_results( string $query ) {
        $this->statements[] = $query;
        if ( ! $this->threads_table ) {
            return [];
        }
        if ( str_contains( $query, 'SHOW COLUMNS' ) ) {
            return [ (object) [ 'Field' => 'participant_key' ] ];
        }
        if ( str_contains( $query, 'SHOW INDEX' ) ) {
            return [ (object) [ 'Key_name' => 'participant_key', 'Non_unique' => 0, 'Column_name' => 'participant_key', 'Seq_in_index' => 1 ] ];
        }
        return [];
    }
}

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '' ) {}

    public function get_error_code(): string {
        return $this->code;
    }
}

function is_wp_error( $thing ): bool {
    return $thing instanceof WP_Error;
}

/**
 * Stored options, as WordPress keeps them. With a persistent object cache every read is
 * free. Without one, the autoloaded options come in one query per request, and each other
 * option costs one query per request on first read.
 */
function chat_fast_path_reset( bool $persistent_cache, array $options, array $autoload ): void {
    $GLOBALS['wpdb'] = new Chat_Fast_Path_WPDB();
    $GLOBALS['chat_fast_path'] = [
        'options'           => $options + [ 'siteurl' => 'https://example.test' ],
        'autoload'          => $autoload + [ 'siteurl' => true ],
        'updates'           => [],
        'persistent_cache'  => $persistent_cache,
        'alloptions_loaded' => false,
        'request_cache'     => [],
        'init'              => $GLOBALS['chat_fast_path']['init'] ?? [],
    ];
}

/**
 * Starts a request the way WordPress does: the autoloaded options load at bootstrap,
 * that cost belongs to every request, and the statements are counted from here.
 */
function chat_fast_path_request(): void {
    $GLOBALS['wpdb']->statements = [];
    $GLOBALS['chat_fast_path']['updates'] = [];
    $GLOBALS['chat_fast_path']['request_cache'] = [];
    $GLOBALS['chat_fast_path']['alloptions_loaded'] = false;
    get_option( 'siteurl' );
    $GLOBALS['wpdb']->statements = [];
}

function get_option( string $key, $default = false ) {
    $state = &$GLOBALS['chat_fast_path'];
    if ( ! array_key_exists( $key, $state['options'] ) ) {
        return $default;
    }
    if ( ! $state['persistent_cache'] && ! isset( $state['request_cache'][ $key ] ) ) {
        if ( $state['autoload'][ $key ] ) {
            if ( ! $state['alloptions_loaded'] ) {
                $state['alloptions_loaded'] = true;
                $GLOBALS['wpdb']->statements[] = "SELECT option_name, option_value FROM wp_options WHERE autoload IN ('yes', 'on', 'auto-on', 'auto')";
            }
        } else {
            $GLOBALS['wpdb']->statements[] = "SELECT option_value FROM wp_options WHERE option_name = '{$key}'";
        }
        $state['request_cache'][ $key ] = true;
    }
    return $state['options'][ $key ];
}

function update_option( string $key, $value, $autoload = null ): bool {
    $state = &$GLOBALS['chat_fast_path'];
    if ( null !== $autoload ) {
        $state['autoload'][ $key ] = (bool) $autoload;
    } elseif ( ! array_key_exists( $key, $state['options'] ) ) {
        $state['autoload'][ $key ] = true;
    }
    $state['options'][ $key ] = $value;
    $state['updates'][] = [ $key, (string) $value ];
    return true;
}

function wp_set_option_autoload( string $option, bool $autoload ): bool {
    if ( ! array_key_exists( $option, $GLOBALS['chat_fast_path']['options'] ) ) {
        return false;
    }
    $GLOBALS['chat_fast_path']['autoload'][ $option ] = $autoload;
    return true;
}

function add_filter( ...$arguments ): bool { return true; }
function add_action( string $hook, $callback ): void {
    if ( 'init' === $hook ) {
        $GLOBALS['chat_fast_path']['init'][] = $callback;
    }
}

function chat_fast_path_run_init(): void {
    foreach ( $GLOBALS['chat_fast_path']['init'] as $callback ) {
        $callback();
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-version.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/chat-core.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-chat-migration-command.php';

$failures = [];
function chat_fast_path_check( bool $condition, string $label ): void {
    global $failures;
    if ( ! $condition ) {
        $failures[] = $label;
    }
}

$current = [
    'iarf_chat_db_version'                       => IARF_CHAT_DB_VERSION,
    'iarf_chat_schema_migration_target_version' => IARF_CHAT_DB_VERSION,
    'iarf_chat_schema_migration_pending'        => '0',
];
$current_autoload = [
    'iarf_chat_db_version'                       => true,
    'iarf_chat_schema_migration_target_version' => false,
    'iarf_chat_schema_migration_pending'        => false,
];

// Persistent object cache (IARF): a current version runs no lock, no SHOW and no read.
chat_fast_path_reset( true, $current, $current_autoload );
chat_fast_path_request();
chat_fast_path_run_init();
$statements = count( $GLOBALS['wpdb']->statements );
echo "persistent cache, current version: {$statements} statements per request\n";
chat_fast_path_check( 0 === $statements, 'persistent cache: a current version still ran SQL on init' );
chat_fast_path_check( [] === $GLOBALS['chat_fast_path']['updates'], 'persistent cache: a current version wrote options' );

// No persistent cache, before the upgrade switch: the version option is not autoloaded yet.
$pre_switch = $current_autoload;
$pre_switch['iarf_chat_db_version'] = false;
chat_fast_path_reset( false, $current, $pre_switch );
chat_fast_path_request();
chat_fast_path_run_init();
$statements = count( $GLOBALS['wpdb']->statements );
echo "no cache, version not autoloaded yet: {$statements} statement(s) per request\n";
chat_fast_path_check( $statements <= 1, 'no cache before the switch: more than the version read ran' );
chat_fast_path_check( ! str_contains( implode( "\n", $GLOBALS['wpdb']->statements ), 'GET_LOCK' ), 'no cache before the switch: a current version took the lock' );
chat_fast_path_check( [] === $GLOBALS['chat_fast_path']['updates'], 'no cache before the switch: a current version wrote options' );

// No persistent cache, after the upgrade switch: the same request costs nothing.
chat_fast_path_reset( false, $current, $current_autoload );
chat_fast_path_request();
chat_fast_path_run_init();
$statements = count( $GLOBALS['wpdb']->statements );
echo "no cache, version autoloaded: {$statements} statements per request\n";
chat_fast_path_check( 0 === $statements, 'no cache after the switch: a current version still ran SQL on init' );

// A version behind the code takes the lock, inspects the tables and records the target and pending state.
$behind = $current;
$behind['iarf_chat_db_version'] = '1.1.0';
$behind['iarf_chat_schema_migration_target_version'] = '';
chat_fast_path_reset( true, $behind, $current_autoload );
chat_fast_path_request();
chat_fast_path_run_init();
$log = implode( "\n", $GLOBALS['wpdb']->statements );
chat_fast_path_check( str_contains( $log, 'GET_LOCK' ) && str_contains( $log, 'SHOW TABLES LIKE' ) && str_contains( $log, 'RELEASE_LOCK' ), 'behind: the lock and the table inspection did not run' );
chat_fast_path_check( in_array( [ 'iarf_chat_schema_migration_pending', '1' ], $GLOBALS['chat_fast_path']['updates'], true ), 'behind: pending was not set' );

// A busy lock leaves the state untouched.
chat_fast_path_reset( true, $behind, $current_autoload );
chat_fast_path_request();
$GLOBALS['wpdb']->lock_free = false;
chat_fast_path_run_init();
chat_fast_path_check( [] === $GLOBALS['chat_fast_path']['updates'], 'busy lock: init wrote options' );

// A table missing under a current version: an ordinary request does not look, so the stored answer stands.
chat_fast_path_reset( true, $current, $current_autoload );
chat_fast_path_request();
$GLOBALS['wpdb']->threads_table = false;
try {
    chat_fast_path_run_init();
} catch ( Throwable $error ) {
    $failures[] = 'missing table: an ordinary request reached the schema install (' . $error->getMessage() . ')';
}
chat_fast_path_check( [] === $GLOBALS['wpdb']->statements, 'missing table: an ordinary request looked at the tables' );

// The feature answers clearly for that site: its participant-identity operations refuse with 503.
$readiness = new ReflectionMethod( IARF_Messaging_Service::class, 'chat_schema_readiness_error' );
$physical = new ReflectionProperty( IARF_Messaging_Service::class, 'chat_schema_physical_checks' );
$service = new IARF_Messaging_Service();
$physical->setValue( null, [] );
$error = $readiness->invoke( $service );
chat_fast_path_check( is_wp_error( $error ) && 'chat_migration_pending' === $error->get_error_code(), 'missing table: the feature did not refuse with chat_migration_pending' );
$physical->setValue( null, [] );
$GLOBALS['wpdb']->threads_table = true;
chat_fast_path_check( null === $readiness->invoke( $service ), 'present table: the feature refused a current, complete schema' );

// The repair command inspects the tables whatever the stored version says.
$GLOBALS['wpdb']->threads_table = false;
$audit = new ReflectionMethod( IARF_Chat_Migration_Command::class, 'audit' );
$report = $audit->invoke( new IARF_Chat_Migration_Command() );
chat_fast_path_check( true === $report['version_ready'] && false === $report['physical_schema_ready'] && false === $report['schema_ready'], 'missing table: the repair audit did not report the missing table' );

// The upgrade switch makes an existing version option autoload, and creates nothing that is absent.
chat_fast_path_reset( false, [ 'iarf_chat_db_version' => '1.1.0' ], [ 'iarf_chat_db_version' => false ] );
chat_fast_path_check( true === IARF_Schema_Version::autoload_options(), 'switch: the installer did not report success' );
chat_fast_path_check( true === $GLOBALS['chat_fast_path']['autoload']['iarf_chat_db_version'], 'switch: the version option is not autoloaded' );
chat_fast_path_check( ! array_key_exists( 'iarf_chat_schema_migration_pending', $GLOBALS['chat_fast_path']['options'] ), 'switch: an absent option was created' );

if ( $failures !== [] ) {
    fwrite( STDERR, "Chat schema fast path contract failed:\n - " . implode( "\n - ", $failures ) . "\n" );
    exit( 1 );
}

echo "Chat schema fast path contract passed.\n";
