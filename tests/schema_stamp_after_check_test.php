<?php
/**
 * Analytics, group hierarchy, media and topic access store their version only once every table they own is in
 * the database. When one CREATE TABLE is refused, the version stays unstored and the next request installs again;
 * a complete installation is not repeated.
 */
declare(strict_types=1);
function iarf_network_name(): string { return 'IARF Network'; }

$abspath = sys_get_temp_dir() . '/iarf-stamp-check-' . getmypid() . '/';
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
// A refused table logs an error; this test checks the stored version, not the log.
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

function __( string $text, string $domain = '' ): string {
    return $text;
}

function get_option( string $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['options'][ $name ] = $value;
    return true;
}

/** Creates the table named by a CREATE TABLE statement, unless the test refuses that name. */
function dbDelta( string $sql ): array {
    $GLOBALS['dbdelta']++;
    if ( preg_match( '/CREATE TABLE (\w+)/', $sql, $match ) && ! in_array( $match[1], $GLOBALS['refused'], true ) ) {
        $GLOBALS['tables'][ $match[1] ] = true;
    }
    return [];
}

final class Stamp_Check_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';

    public function get_charset_collate(): string {
        return 'DEFAULT CHARSET=utf8mb4';
    }

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace( '/%s/', "'" . addslashes( (string) $arg ) . "'", $query, 1 );
        }
        return $query;
    }

    public function get_var( string $query ) {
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
$GLOBALS['wpdb'] = new Stamp_Check_DB();

require_once $plugin . 'inc/class-schema-version.php';
require_once $plugin . 'inc/class-schema-migrator.php';
require_once $plugin . 'inc/analytics-core.php';
require_once $plugin . 'inc/group-hierarchy-core.php';
require_once $plugin . 'inc/media-core.php';
require_once $plugin . 'inc/topic-access-core.php';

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

/**
 * Each installer, its stored version and the constant it must store, and the one table whose refusal is tested.
 * The refused table is the last one the installer creates, so the earlier ones exist when the check runs.
 */
$cases = [
    'media'           => [ 'iarf_network_media_ensure_schema', 'iarf_network_media_db_version', IARF_NETWORK_MEDIA_DB_VERSION, 'wp_iarf_media_references' ],
    'analytics'       => [ 'iarf_analytics_ensure_schema', 'iarf_analytics_db_version', IARF_ANALYTICS_DB_VERSION, 'wp_iarf_analytics_search' ],
    'topic access'    => [ 'iarf_topic_access_ensure_schema', 'iarf_topic_access_db_version', IARF_TOPIC_ACCESS_DB_VERSION, 'wp_iarf_topic_access' ],
    'group hierarchy' => [ 'iarf_group_hierarchy_ensure_schema', 'iarf_group_hierarchy_db_version', IARF_GROUP_HIERARCHY_DB_VERSION, 'wp_iarf_group_hierarchy_edges' ],
];

foreach ( $cases as $label => [ $ensure, $option, $version, $refused ] ) {
    $GLOBALS['options'] = [];
    $GLOBALS['tables']  = [];
    $GLOBALS['refused'] = [ $refused ];

    $before = $GLOBALS['dbdelta'];
    $result = $ensure();
    check( "{$label}: the installation ran", $GLOBALS['dbdelta'] > $before );
    check( "{$label}: a refused table leaves the version unstored", ! array_key_exists( $option, $GLOBALS['options'] ) );
    check( "{$label}: a refused table is reported as a failure", false === $result );

    // The next request finds the version missing and installs again; this time nothing is refused.
    $GLOBALS['refused'] = [];
    $before = $GLOBALS['dbdelta'];
    $result = $ensure();
    check( "{$label}: the next request installs again", $GLOBALS['dbdelta'] > $before );
    check( "{$label}: a complete installation stores the version", $version === get_option( $option ) );
    check( "{$label}: a complete installation reports success", true === $result );

    // A stored version that matches the code answers without an installation.
    $before = $GLOBALS['dbdelta'];
    $ensure();
    check( "{$label}: a stored version is not installed again", $GLOBALS['dbdelta'] === $before );
}

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "schema stamps after checks: {$checks} checks passed\n";
