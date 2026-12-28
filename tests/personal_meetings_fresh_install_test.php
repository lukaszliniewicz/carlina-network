<?php
/**
 * A new installation creates the private meeting tables without a command, a complete site runs nothing on an update,
 * a site with one table missing gets it back on the next update, and a table that does not verify leaves the version
 * unstored. The stand-in reads the CREATE TABLE statements the install sends and answers the SHOW queries that
 * inspect_schema() makes, so the install is verified against the schema it created.
 */
declare(strict_types=1);
function iarf_network_name(): string { return 'IARF Network'; }

$abspath = sys_get_temp_dir() . '/iarf-personal-meetings-install-' . getmypid() . '/';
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
// A refused table is logged by the runner; this test checks the report and the stored version.
ini_set( 'error_log', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null' );

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';

$GLOBALS['options']        = [];
$GLOBALS['schema']         = [];
$GLOBALS['refused']        = [];
$GLOBALS['dbdelta_calls']  = [];
$GLOBALS['filters']        = [];

class WP_Error {
    public function __construct( private string $code = '', private string $message = '' ) {}
    public function get_error_message(): string {
        return $this->message;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function __( string $text, string $domain = '' ): string {
    return $text;
}

function add_action( ...$args ): bool {
    return true;
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool {
    $GLOBALS['filters'][ $hook ][] = $callback;
    return true;
}

function apply_filters( string $hook, $value, ...$args ) {
    foreach ( $GLOBALS['filters'][ $hook ] ?? [] as $callback ) {
        $value = $callback( $value, ...$args );
    }
    return $value;
}

function get_option( string $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['options'][ $name ] = $value;
    return true;
}

function add_option( string $name, $value = '', $deprecated = '', $autoload = null ): bool {
    $GLOBALS['options'][ $name ] ??= $value;
    return true;
}

function delete_option( string $name ): bool {
    unset( $GLOBALS['options'][ $name ] );
    return true;
}

function wp_set_option_autoload( string $name, bool $autoload ): bool {
    return true;
}

/**
 * Reads a CREATE TABLE statement the way the database would keep it: the table's name, its columns and its keys,
 * with each key's columns in the order the statement lists them.
 *
 * @return array{name:string,columns:string[],indexes:array<string,array{unique:bool,columns:string[]}>}|null
 */
function schema_test_parse( string $sql ): ?array {
    if ( ! preg_match( '/^\s*CREATE TABLE (\w+) \(/', $sql, $head ) ) {
        return null;
    }
    $body = substr( $sql, strpos( $sql, '(' ) + 1 );
    $body = substr( $body, 0, (int) strrpos( $body, ')' ) );
    $columns = [];
    $indexes = [];
    foreach ( explode( "\n", $body ) as $line ) {
        $line = rtrim( trim( $line ), ',' );
        if ( '' === $line ) {
            continue;
        }
        if ( preg_match( '/^(PRIMARY KEY|UNIQUE KEY|KEY)\s*(\w*)\s*\(([^)]*)\)/i', $line, $key ) ) {
            $name    = 'PRIMARY KEY' === strtoupper( $key[1] ) ? 'PRIMARY' : $key[2];
            $keys    = array_map( static fn( string $column ): string => trim( (string) preg_replace( '/\(\d+\)/', '', $column ) ), explode( ',', $key[3] ) );
            $indexes[ $name ] = [ 'unique' => ! str_starts_with( strtoupper( $key[1] ), 'KEY' ), 'columns' => $keys ];
            continue;
        }
        if ( preg_match( '/^(\w+)\s/', $line, $column ) ) {
            $columns[] = $column[1];
        }
    }
    return [ 'name' => $head[1], 'columns' => $columns, 'indexes' => $indexes ];
}

function dbDelta( string $sql ): array {
    $GLOBALS['dbdelta_calls'][] = $sql;
    $table = schema_test_parse( $sql );
    if ( null !== $table && ! in_array( $table['name'], $GLOBALS['refused'], true ) ) {
        $GLOBALS['schema'][ $table['name'] ] = $table;
    }
    return [];
}

final class Personal_Meetings_Test_DB {
    public string $prefix = 'wp_';
    public string $dbname = 'personal_meetings_test';
    public string $last_error = '';

    public function get_charset_collate(): string {
        return 'DEFAULT CHARSET=utf8mb4';
    }

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace( '/%s/', "'" . addslashes( (string) $arg ) . "'", $query, 1 );
        }
        return $query;
    }

    public function get_var( string $query ) {
        // The runner takes one named lock per site; a single request always gets it.
        if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
            return '1';
        }
        if ( preg_match( "/SHOW TABLES LIKE '([^']*)'/", $query, $match ) ) {
            return isset( $GLOBALS['schema'][ $match[1] ] ) ? $match[1] : null;
        }
        return null;
    }

    public function get_col( string $query ): array {
        if ( preg_match( '/SHOW COLUMNS FROM `([^`]+)`/', $query, $match ) ) {
            return $GLOBALS['schema'][ $match[1] ]['columns'] ?? [];
        }
        return [];
    }

    public function get_results( string $query, $output = null ): array {
        if ( ! preg_match( '/SHOW INDEX FROM `([^`]+)`/', $query, $match ) ) {
            return [];
        }
        $rows = [];
        foreach ( $GLOBALS['schema'][ $match[1] ]['indexes'] ?? [] as $name => $index ) {
            foreach ( $index['columns'] as $position => $column ) {
                $rows[] = [
                    'Key_name'     => $name,
                    'Non_unique'   => $index['unique'] ? 0 : 1,
                    'Seq_in_index' => $position + 1,
                    'Column_name'  => $column,
                ];
            }
        }
        return $rows;
    }

    public function query( string $query ): int {
        return 0;
    }
}
$GLOBALS['wpdb'] = new Personal_Meetings_Test_DB();

require_once $plugin . 'inc/class-schema-version.php';
require_once $plugin . 'inc/class-schema-migrator.php';
require_once $plugin . 'inc/notifications/email/class-email-schema.php';
require_once $plugin . 'inc/class-schema-installers.php';
require_once $plugin . 'inc/personal-meetings-core.php';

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

/** Runs the real registry, with the private meetings installer as its only module. */
function run_personal_meetings( string $trigger ): array {
    $GLOBALS['filters']['iarf_network_schema_installers'] = [
        static fn( array $entries ): array => array_intersect_key( $entries, [ 'personal_meetings' => true ] ),
    ];
    try {
        return IARF_Schema_Migrator::run( $trigger )['modules']['personal_meetings'] ?? [];
    } finally {
        unset( $GLOBALS['filters']['iarf_network_schema_installers'] );
    }
}

$module = IARF_Schema_Installers::installers()['personal_meetings'] ?? [];
check( 'registry: the private meeting tables are installed on activation', in_array( 'activate', $module['triggers'] ?? [], true ) );
check( 'registry: and on a new site and an update', in_array( 'site', $module['triggers'] ?? [], true ) && in_array( 'update', $module['triggers'] ?? [], true ) );

// A new installation: nothing is stored, so activation creates the four tables and stores the version.
$report = run_personal_meetings( 'activate' );
check( 'new installation: the installer reports success', 'installed' === ( $report['status'] ?? '' ) );
check( 'new installation: the install sends a CREATE TABLE for each of its four tables', 4 === count( $GLOBALS['dbdelta_calls'] ) );
check( 'new installation: the four tables are in the database', [] === ( $report['missing'] ?? [ 'unknown' ] ) );
check( 'new installation: the version is stored after the check', IARF_Personal_Meetings_Migration::VERSION === get_option( 'iarf_personal_meetings_db_version' ) );
check( 'new installation: the feature answers without a command', true === IARF_Personal_Meetings_Migration::schema_ready() );

// A complete site: an update finds the stamp and the tables, and sends no statement.
$GLOBALS['dbdelta_calls'] = [];
$report = run_personal_meetings( 'update' );
check( 'complete site: an update runs nothing', 'current' === ( $report['status'] ?? '' ) && [] === $GLOBALS['dbdelta_calls'] );

// A site that lost one table gets it back on the next update, and only that install runs.
unset( $GLOBALS['schema']['wp_iarf_personal_meeting_artifacts'] );
$report = run_personal_meetings( 'update' );
check( 'missing table: the next update creates it again', 'installed' === ( $report['status'] ?? '' ) && isset( $GLOBALS['schema']['wp_iarf_personal_meeting_artifacts'] ) );

// A table that does not verify: the install reports the failure and the version is not stored.
$GLOBALS['options']  = [];
$GLOBALS['schema']   = [];
$GLOBALS['refused']  = [ 'wp_iarf_personal_meeting_zoom_cleanup' ];
$report = run_personal_meetings( 'activate' );
check( 'unverified tables: the installer reports failure', 'failed' === ( $report['status'] ?? '' ) );
check( 'unverified tables: the version is not stored', ! array_key_exists( 'iarf_personal_meetings_db_version', $GLOBALS['options'] ) );
check( 'unverified tables: the feature does not answer as ready', false === IARF_Personal_Meetings_Migration::schema_ready() );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "personal meetings fresh install: {$checks} checks passed\n";
