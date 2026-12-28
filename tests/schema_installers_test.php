<?php
/**
 * Additive schema installers run from one place: on activation, on a new site
 * and once after an update. Managed sites keep their manual step, and a
 * failing installer neither stops the others nor repeats on every request.
 */
declare(strict_types=1);
function iarf_network_name(): string { return 'IARF Network'; }

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

// Managed sites are simulated in a child process: the constant must exist before the plugin code is read.
if ( in_array( '--managed-child', $argv ?? [], true ) ) {
    define( in_array( '--email-constant', $argv, true ) ? 'IARF_EMAIL_SCHEMA_MANAGED' : 'IARF_NETWORK_SCHEMA_MANAGED', true );
}

final class WP_Error {
    public function __construct( private string $code, private string $message = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function add_action( ...$args ): bool { return true; }
function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool {
    $GLOBALS['schema_test_filters'][ $hook ][] = $callback;
    return true;
}
function apply_filters( string $hook, $value, ...$args ) {
    foreach ( $GLOBALS['schema_test_filters'][ $hook ] ?? [] as $callback ) {
        $value = $callback( $value, ...$args );
    }
    return $value;
}

// Options are per blog, as on a multisite network.
$GLOBALS['schema_test_options'] = [];
$GLOBALS['schema_test_blog']    = 1;
$GLOBALS['schema_test_stack']   = [];
function get_option( string $name, $default = false ) {
    $blog = $GLOBALS['schema_test_blog'];
    return $GLOBALS['schema_test_options'][ $blog ][ $name ] ?? $default;
}
function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['schema_test_options'][ $GLOBALS['schema_test_blog'] ][ $name ] = $value;
    return true;
}
$GLOBALS['schema_test_autoload'] = [];
function wp_set_option_autoload( string $name, bool $autoload ): bool {
    $GLOBALS['schema_test_autoload'][] = [ $GLOBALS['schema_test_blog'], $name, $autoload ];
    return true;
}
function plugin_basename( string $file ): string {
    return basename( dirname( $file ) ) . '/' . basename( $file );
}
function is_plugin_active_for_network( string $plugin ): bool {
    return 'iarf-network/iarf-network.php' === $plugin && $GLOBALS['schema_test_network_active'];
}
function switch_to_blog( int $blog_id ): bool {
    $GLOBALS['schema_test_stack'][] = $GLOBALS['schema_test_blog'];
    $GLOBALS['schema_test_blog']    = $blog_id;
    return true;
}
function restore_current_blog(): bool {
    $GLOBALS['schema_test_blog'] = array_pop( $GLOBALS['schema_test_stack'] );
    return true;
}
function get_current_blog_id(): int { return $GLOBALS['schema_test_blog']; }

/** A small MySQL stand-in: it records what dbDelta() declares and answers the SHOW queries the installers use. */
final class Schema_Test_DB {
    public string $prefix = 'wp_';
    public string $dbname = 'schema_test';
    public string $last_error = '';
    /** @var array<string,array{columns:string[],indexes:array<string,bool>}> */
    public array $tables = [];

    public function get_charset_collate(): string { return 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci'; }
    public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace( '/%s/', "'" . addslashes( (string) $arg ) . "'", $query, 1 );
        }
        return $query;
    }
    public function get_var( string $query ) {
        // The runner takes one named lock per site; the stand-in grants it, as a single request always gets it.
        if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
            return '1';
        }
        if ( preg_match( "/SHOW TABLES LIKE '((?:[^'\\\\]|\\\\.)*)'/", $query, $m ) ) {
            $name = stripcslashes( $m[1] );
            return isset( $this->tables[ $name ] ) ? $name : null;
        }
        return null;
    }
    public function get_results( string $query ): array {
        if ( preg_match( '/SHOW COLUMNS FROM (\S+)/', $query, $m ) ) {
            return array_map( static fn( string $field ) => (object) [ 'Field' => $field ], $this->tables[ $m[1] ]['columns'] ?? [] );
        }
        if ( preg_match( '/SHOW INDEX FROM (\S+)/', $query, $m ) ) {
            $rows = [];
            foreach ( $this->tables[ $m[1] ]['indexes'] ?? [] as $name => $unique ) {
                $rows[] = (object) [ 'Key_name' => $name, 'Non_unique' => $unique ? 0 : 1 ];
            }
            return $rows;
        }
        return [];
    }
}

/** dbDelta() stand-in: creates the table in the fake database from the CREATE statement. */
function dbDelta( string $sql ): array {
    $db = $GLOBALS['schema_test_db'];
    $name = (string) preg_replace( '/^.*?CREATE TABLE (\S+).*$/s', '$1', $sql );
    $open = strpos( $sql, '(' );
    $close = strrpos( $sql, ')' );
    $columns = [];
    $indexes = [];
    foreach ( explode( "\n", substr( $sql, $open + 1, $close - $open - 1 ) ) as $line ) {
        $line = trim( $line, " \t\r,");
        if ( '' === $line ) continue;
        if ( preg_match( '/^PRIMARY KEY/', $line ) ) {
            $indexes['PRIMARY'] = true;
        } elseif ( preg_match( '/^(UNIQUE\s+)?KEY\s+(\S+)/', $line, $m ) ) {
            $indexes[ $m[2] ] = '' !== trim( $m[1] );
        } else {
            $columns[] = (string) strtok( $line, " \t" );
        }
    }
    $db->tables[ $name ] = [ 'columns' => $columns, 'indexes' => $indexes ];
    return [ $name => 'Created table ' . $name ];
}

$GLOBALS['wpdb'] = new Schema_Test_DB();
$GLOBALS['schema_test_db'] = $GLOBALS['wpdb'];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-schema.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-index-core.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-version.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-recurring-job-check.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-migrator.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-installers.php';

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

/** Installers that record their calls and the blog they ran in. */
function stand_in( array &$log, string $key, $result = true, array $triggers = [ 'activate' ] ): array {
    return [
        'triggers' => $triggers,
        'manageable' => false,
        'tables'   => static fn(): array => [],
        'install'  => static function () use ( &$log, $key, $result ) {
            $log[] = [ $key, get_current_blog_id() ];
            return $result;
        },
    ];
}

function reset_state(): void {
    $GLOBALS['schema_test_options'] = [];
    $GLOBALS['schema_test_blog']    = 1;
    $GLOBALS['schema_test_stack']   = [];
    $GLOBALS['schema_test_filters'] = [];
    $GLOBALS['wpdb']->tables        = [];
    $GLOBALS['wpdb']->last_error    = '';
}

function use_installers( array $entries ): void {
    add_filter( 'iarf_network_schema_installers', static fn() => $entries );
}

$child = in_array( '--managed-child', $argv ?? [], true );

if ( $child ) {
    // A managed site: the real e-mail and topic-index installers must leave the database alone.
    reset_state();
    use_installers( [
        'email_suppression' => IARF_Schema_Installers::installers()['email_suppression'],
        'topic_index'       => IARF_Schema_Installers::installers()['topic_index'],
    ] );
    $results = IARF_Schema_Installers::run( 'activate' );
    check( 'managed: email installer skipped', 'skipped' === ( $results['email_suppression'] ?? '' ) );
    check( 'managed: topic index skipped', 'skipped' === ( $results['topic_index'] ?? '' ) );
    use_installers( [ 'external_identities' => IARF_Schema_Installers::installers()['external_identities'] ] );
    $results = IARF_Schema_Installers::run( 'update' );
    check( 'managed: the identity table installer is not skipped by an update (sign-in depends on it)', 'skipped' !== ( $results['external_identities'] ?? 'skipped' ) );
    foreach ( IARF_Schema_Installers::installers() as $key => $installer ) {
        // The identity installer is the named exception: see its registry entry.
        check( "managed: {$key} never runs by itself after an update", $installer['manageable'] || ! in_array( 'update', $installer['triggers'], true ) || 'external_identities' === $key );
    }
    check( 'managed: no tables created', [] === $GLOBALS['wpdb']->tables );
    check( 'managed: run is recorded so the next request does not repeat it', IARF_Schema_Installers::VERSION === get_option( IARF_Schema_Installers::OPTION ) );
    exit( $failures > 0 ? 1 : 0 );
}

// 1. Activation runs every installer for that trigger, in order, and survives a failure.
reset_state();
$log = [];
$logfile = tempnam( sys_get_temp_dir(), 'iarf-schema-' );
ini_set( 'error_log', $logfile );
use_installers( [
    'first'       => stand_in( $log, 'first' ),
    'broken'      => stand_in( $log, 'broken', new WP_Error( 'x', 'table missing' ) ),
    'last'        => stand_in( $log, 'last' ),
    'update_only' => stand_in( $log, 'update_only', true, [ 'update' ] ),
] );
$results = IARF_Schema_Installers::run( 'activate' );
check( 'activation: installers for the trigger run in order', [ [ 'first', 1 ], [ 'broken', 1 ], [ 'last', 1 ] ] === $log );
check( 'activation: a failing installer does not stop the others', 'installed' === ( $results['last'] ?? '' ) );
check( 'activation: failure is reported as failed', 'failed' === ( $results['broken'] ?? '' ) );
check( 'activation: update-only installer is not run on activation', ! in_array( 'update_only', array_column( $log, 0 ), true ) );
check( 'activation: run is recorded', IARF_Schema_Installers::VERSION === get_option( IARF_Schema_Installers::OPTION ) );
$logged = array_values( array_filter( file( $logfile ) ?: [], static fn( string $line ): bool => str_contains( $line, 'table missing' ) ) );
check( 'activation: the failure is logged once', 1 === count( $logged ) && str_contains( $logged[0], 'broken' ) );

// 2. Update: runs once when the stored version is older, never again on later requests.
reset_state();
$log = [];
// The update also switches an existing version option to autoload, once, with the same run.
$GLOBALS['schema_test_options'][1]['iarf_chat_db_version'] = '1.1.0';
$GLOBALS['schema_test_autoload'] = [];
use_installers( [ 'update_only' => stand_in( $log, 'update_only', true, [ 'update' ] ) ] );
IARF_Schema_Installers::maybe_update();
check( 'update: a stored version option is switched to autoload', [ [ 1, 'iarf_chat_db_version', true ] ] === $GLOBALS['schema_test_autoload'] );
IARF_Schema_Installers::maybe_update();
check( 'update: the switch is not repeated on later requests', 1 === count( $GLOBALS['schema_test_autoload'] ) );
reset_state();
$log = [];
use_installers( [ 'update_only' => stand_in( $log, 'update_only', true, [ 'update' ] ) ] );
check( 'update: an unversioned site runs the update installers', true === IARF_Schema_Installers::maybe_update() );
IARF_Schema_Installers::maybe_update();
check( 'update: a request after the run does not repeat it', 1 === count( $log ) );
$GLOBALS['schema_test_options'][1][ IARF_Schema_Installers::OPTION ] = '0.0.1';
check( 'update: an older stored version runs again', true === IARF_Schema_Installers::maybe_update() && 2 === count( $log ) );
$GLOBALS['schema_test_options'][1][ IARF_Schema_Installers::OPTION ] = IARF_Schema_Installers::VERSION;
check( 'update: the current version does nothing', false === IARF_Schema_Installers::maybe_update() && 2 === count( $log ) );

// 3. A new site: the installers run inside that site, and the blog is restored afterwards.
reset_state();
$log = [];
use_installers( [
    'site_only' => stand_in( $log, 'site_only', true, [ 'site' ] ),
    'activate'  => stand_in( $log, 'activate_only', true, [ 'activate' ] ),
] );
$GLOBALS['schema_test_network_active'] = false;
IARF_Schema_Installers::initialize_site( (object) [ 'id' => 7 ] );
check( 'new site: nothing is installed where the plugin is not active on the whole network', [] === $log && ! isset( $GLOBALS['schema_test_options'][7] ) );
$GLOBALS['schema_test_network_active'] = true;
IARF_Schema_Installers::initialize_site( (object) [ 'id' => 7 ] );
check( 'new site: its installers run in that site', [ [ 'site_only', 7 ] ] === $log );
check( 'new site: the current blog is restored', 1 === get_current_blog_id() );
check( 'new site: the site records the run on its own options', IARF_Schema_Installers::VERSION === ( $GLOBALS['schema_test_options'][7][ IARF_Schema_Installers::OPTION ] ?? null ) );
check( 'new site: the main site is not marked as run', ! isset( $GLOBALS['schema_test_options'][1][ IARF_Schema_Installers::OPTION ] ) );

// 4. Real installers through the runner: e-mail tables (0790) and the topic index (0408) on a new install.
reset_state();
use_installers( [
    'email_suppression' => IARF_Schema_Installers::installers()['email_suppression'],
    'topic_index'       => IARF_Schema_Installers::installers()['topic_index'],
] );
$results = IARF_Schema_Installers::run( 'activate' );
check( 'real: e-mail installer reports installed', 'installed' === ( $results['email_suppression'] ?? '' ) );
check( 'real: e-mail suppression table exists', isset( $GLOBALS['wpdb']->tables['wp_iarf_email_suppressions'] ) );
check( 'real: e-mail token table exists', isset( $GLOBALS['wpdb']->tables['wp_iarf_email_unsubscribe_tokens'] ) );
check( 'real: e-mail schema is ready for the application', IARF_Email_Schema::is_ready( $GLOBALS['wpdb'] ) );
check( 'real: topic index installed on activation', 'installed' === ( $results['topic_index'] ?? '' ) && isset( $GLOBALS['wpdb']->tables['wp_iarf_topics_index'] ) );

// 5. Site Health lists the tables that are missing, and nothing once they exist.
reset_state();
use_installers( [ 'topic_index' => IARF_Schema_Installers::installers()['topic_index'] ] );
check( 'health: a missing topic index table is reported', in_array( 'wp_iarf_topics_index', IARF_Schema_Installers::missing_tables(), true ) );
IARF_Schema_Installers::run( 'activate' );
check( 'health: nothing is reported once the tables exist', [] === IARF_Schema_Installers::missing_tables() );

// 5b. Every installer answers its table list with the real classes. Site Health asks all of them, so one wrong call
// ends that page and the weekly check in a fatal error.
reset_state();
use_installers( IARF_Schema_Installers::installers() );
foreach ( IARF_Schema_Installers::installers() as $installer ) {
    if ( str_contains( $installer['source'], '/class-' ) && ! str_contains( $installer['source'], '-command.php' ) ) {
        require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/' . $installer['source'];
    }
}
foreach ( [ 'inc/personal-meetings-core.php', 'inc/group-page-redirects.php', 'inc/lms/services/class-course-structure-schema.php' ] as $source ) {
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/' . $source;
}
$asked = '';
try {
    $listed = IARF_Schema_Installers::missing_tables();
} catch ( Throwable $error ) {
    $listed = [];
    $asked  = $error->getMessage();
}
check( 'health: every installer can name its tables (' . $asked . ')', '' === $asked );
check( 'health: the tables of the course texts are among them', [] === array_diff( [ 'wp_iarf_lms_pages', 'wp_iarf_lms_page_versions', 'wp_iarf_lms_page_translations', 'wp_iarf_lms_sections', 'wp_iarf_lms_unit_settings', 'wp_iarf_lms_section_translations' ], $listed ) );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/uninstall-tables.php';
$unlisted = array_diff( $listed, iarf_network_uninstall_table_names( (object) [ 'prefix' => 'wp_' ] ) );
check( 'uninstall: every table of the registry is in inc/uninstall-tables.php (' . implode( ', ', $unlisted ) . ')', [] === $unlisted );
check( 'health: every name carries the prefix of the site', [] === array_filter( $listed, static fn( string $table ): bool => ! str_starts_with( $table, 'wp_iarf_' ) ) );

// 6. Managed sites (a separate process, so the constant is set before the plugin code loads).
$php  = escapeshellarg( PHP_BINARY );
$self = escapeshellarg( __FILE__ );
foreach ( [ '', ' --email-constant' ] as $constant ) {
    $output = [];
    exec( "{$php} {$self} --managed-child{$constant} 2>&1", $output, $status );
    check( 'managed: a managed site keeps its manual step (' . implode( ' | ', $output ) . ')', 0 === $status );
}

// 7. The list is complete: every file that creates a table is run by the runner, or by something named here.
$self_installing = [
    'inc/lms/services/class-share-link-schema.php'                       => 'called by the LMS installer',
    'inc/lms/class-lms-authoring-schema-migration-command.php'           => 'WP-CLI repair; its table is also made by the LMS installer',
    'inc/modules/events/calendar/includes/class-iarf-cal-database.php'   => 'calendar upgrade check and activation',
    'inc/modules/events/calendar/includes/class-iarf-cal-worship-relation.php' => 'called by the calendar installer',
    'inc/modules/events/calendar/includes/class-iarf-cal-worship-series.php'  => 'ensured on first use of the series',
];
$covered = array_merge(
    array_column( IARF_Schema_Installers::installers(), 'source' ),
    array_keys( $self_installing )
);
$plugin  = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
$ddl     = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator( $plugin, FilesystemIterator::SKIP_DOTS ),
        static fn( SplFileInfo $file, $key, $children ): bool => $children->hasChildren()
            ? ! in_array( $file->getFilename(), [ 'vendor', 'node_modules', 'tests' ], true )
            : str_ends_with( $file->getFilename(), '.php' )
    )
);
foreach ( $iterator as $file ) {
    $path = $file->getPathname();
    $code = '';
    foreach ( file( $path ) ?: [] as $line ) {
        // Comments may name dbDelta() or CREATE TABLE without creating anything.
        if ( ! preg_match( '#^\s*(\*|//|\#|/\*)#', $line ) ) $code .= $line;
    }
    if ( str_contains( $code, 'dbDelta(' ) || str_contains( $code, 'CREATE TABLE' ) ) {
        $ddl[] = substr( $path, strlen( $plugin ) );
    }
}
sort( $ddl );
$unlisted = array_values( array_diff( $ddl, $covered ) );
check( 'complete: every table-creating file is listed (unlisted: ' . implode( ', ', $unlisted ) . ')', [] === $unlisted );
$stale = array_values( array_diff( $covered, $ddl ) );
check( 'complete: every listed file still creates a table (stale: ' . implode( ', ', $stale ) . ')', [] === $stale );

foreach ( IARF_Schema_Installers::self_starting() as $source => $row ) {
    $install = $row['install'];
    $name = is_array( $install ) ? $install[1] : $install;
    check( "self-starting: {$source} defines {$name}()", 1 === preg_match( '/function ' . preg_quote( $name, '/' ) . '\s*\(/', (string) file_get_contents( $plugin . $source ) ) );
}

$order = array_keys( IARF_Schema_Installers::installers() );
$lms_base_at = array_search( 'lms_base', $order, true );
$course_structure_at = array_search( 'course_structure', $order, true );
check( 'the LMS base tables are created before the course texts that alter them', false !== $lms_base_at && false !== $course_structure_at && $lms_base_at < $course_structure_at );

if ( isset( $logfile ) && is_file( $logfile ) ) unlink( $logfile );
if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "schema installers: {$checks} checks passed\n";
