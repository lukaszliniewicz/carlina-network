<?php
/**
 * A chat installation counts as new until its three tables are verified. When one table is refused, the version is not
 * stored and the installation stays started, so the next attempt a minute later finishes it. An installation that was
 * complete before this code is an existing one: it is marked as waiting for its migration command, and nothing is created.
 */
declare(strict_types=1);

$abspath = sys_get_temp_dir() . '/iarf-chat-install-' . getmypid() . '/';
mkdir( $abspath . 'wp-admin/includes', 0700, true );
file_put_contents( $abspath . 'wp-admin/includes/upgrade.php', '<?php' );
register_shutdown_function( static function () use ( $abspath ) {
    unlink( $abspath . 'wp-admin/includes/upgrade.php' );
    rmdir( $abspath . 'wp-admin/includes' );
    rmdir( $abspath . 'wp-admin' );
    rmdir( $abspath );
} );
define( 'ABSPATH', $abspath );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );
ini_set( 'error_log', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null' );

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';

$GLOBALS['options'] = [];
$GLOBALS['tables']  = [];
$GLOBALS['refused'] = [];
$GLOBALS['dbdelta'] = 0;

function add_action( ...$args ): bool {
    return true;
}

function add_filter( ...$args ): bool {
    return true;
}

function get_option( string $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['options'][ $name ] = $value;
    return true;
}

function delete_option( string $name ): bool {
    unset( $GLOBALS['options'][ $name ] );
    return true;
}

/** Creates the table named by a CREATE TABLE statement, unless the test refuses that name. */
function dbDelta( string $sql ): array {
    $GLOBALS['dbdelta']++;
    if ( preg_match( '/CREATE TABLE (\w+) \(/', $sql, $match ) && ! in_array( $match[1], $GLOBALS['refused'], true ) ) {
        $GLOBALS['tables'][ $match[1] ] = true;
    }
    return [];
}

final class Chat_Install_Test_DB {
    public string $prefix = 'wp_';
    public string $dbname = 'chat_install_test';
    public string $last_error = '';

    public function get_charset_collate(): string {
        return 'DEFAULT CHARSET=utf8mb4';
    }

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace( '/%[sd]/', is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'", $query, 1 );
        }
        return $query;
    }

    public function get_var( string $query ) {
        // The chat takes one named lock per site; a single request always gets it.
        if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
            return '1';
        }
        if ( preg_match( "/SHOW TABLES LIKE '([^']*)'/", $query, $match ) ) {
            return isset( $GLOBALS['tables'][ $match[1] ] ) ? $match[1] : null;
        }
        return null;
    }

    public function get_results( string $query, $output = null ): array {
        return [];
    }

    public function get_col( string $query ): array {
        return [];
    }

    public function query( string $query ): int {
        return 0;
    }
}
$GLOBALS['wpdb'] = new Chat_Install_Test_DB();

function iarf_network_short_name(): string { return 'IARF'; }
require_once $plugin . 'inc/class-schema-version.php';
require_once $plugin . 'inc/class-schema-migrator.php';
require_once $plugin . 'inc/chat-core.php';

$failures = 0;
$checks   = 0;

function check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        fwrite( STDERR, "FAIL: {$label}\n" );
    }
}

function reset_chat_state(): void {
    $GLOBALS['options'] = [];
    $GLOBALS['tables']  = [];
    $GLOBALS['refused'] = [];
    $GLOBALS['dbdelta'] = 0;
}

// A new site creates the three tables, and stores the version only after they are all there.
reset_chat_state();
iarf_chat_ensure_schema();
check( 'new site: the three chat tables are created', 3 === count( $GLOBALS['tables'] ) );
check( 'new site: the version is stored once the tables are verified', IARF_CHAT_DB_VERSION === get_option( 'iarf_chat_db_version' ) );
check( 'new site: the installation is no longer started', ! array_key_exists( 'iarf_chat_install_started', $GLOBALS['options'] ) );
check( 'new site: nothing is marked as waiting for the migration command', '0' === get_option( 'iarf_chat_schema_migration_pending' ) );

// A refused participants table: no version is stored, the installation stays started, and nothing is marked as waiting.
reset_chat_state();
$GLOBALS['refused'] = [ 'wp_iarf_chat_participants' ];
iarf_chat_ensure_schema();
check( 'refused table: the version is not stored', ! array_key_exists( 'iarf_chat_db_version', $GLOBALS['options'] ) );
check( 'refused table: the installation stays started', array_key_exists( 'iarf_chat_install_started', $GLOBALS['options'] ) );
check( 'refused table: the site is not taken for an older one that waits for the command', '1' !== get_option( 'iarf_chat_schema_migration_pending' ) );

$before = $GLOBALS['dbdelta'];
iarf_chat_ensure_schema();
check( 'refused table: within a minute the attempt is not repeated', $before === $GLOBALS['dbdelta'] );

$GLOBALS['refused'] = [];
$GLOBALS['options'][ 'iarf_chat_install_started' ] = time() - 61;
iarf_chat_ensure_schema();
check( 'refused table: a minute later the installation is finished', IARF_CHAT_DB_VERSION === get_option( 'iarf_chat_db_version' ) );
check( 'refused table: the started mark is removed once every table is there', ! array_key_exists( 'iarf_chat_install_started', $GLOBALS['options'] ) );

// An installation that was complete before this code has its threads table and no mark: it is waiting for its command.
reset_chat_state();
$GLOBALS['tables']['wp_iarf_chat_threads'] = true;
iarf_chat_ensure_schema();
check( 'existing installation: it is marked as waiting for its migration command', '1' === get_option( 'iarf_chat_schema_migration_pending' ) );
check( 'existing installation: nothing is created', 0 === $GLOBALS['dbdelta'] );
check( 'existing installation: no version is stored by the request', ! array_key_exists( 'iarf_chat_db_version', $GLOBALS['options'] ) );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "chat schema install: {$checks} checks passed\n";
