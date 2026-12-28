<?php
/** A new site's first requests: one installs the course tables, and an interrupted install is resumed. */
declare(strict_types=1);

$abspath = sys_get_temp_dir() . '/iarf-lms-install-' . getmypid() . '/';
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

class WP_Error {
    public function __construct( private $code = '', private $message = '' ) {}
    public function get_error_code() { return $this->code; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value ) { $GLOBALS['options'][ $key ] = $value; return true; }
function add_option( $key, $value ) { $GLOBALS['options'][ $key ] ??= $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }

/** Creates a table in the stand-in database; stops the request at the table named in $GLOBALS['stop_at']. */
function dbDelta( $sql ) {
    preg_match( '/CREATE TABLE (\S+)/', (string) $sql, $match );
    if ( $match[1] === $GLOBALS['stop_at'] ) throw new RuntimeException( 'the request was stopped' );
    if ( $match[1] === ( $GLOBALS['refuse_at'] ?? '' ) ) return;
    $GLOBALS['wpdb']->tables[] = $match[1];
    $GLOBALS['wpdb']->created++;
}

final class New_Site_Wpdb {
    public string $prefix = 'wp_';
    public string $options = 'wp_options';
    public string $dbname = 'site';
    public string $last_error = '';
    public array $tables = [];
    public int $created = 0;
    public bool $lock_held_elsewhere = false;
    public int $locks = 0;
    public function get_charset_collate() { return ''; }
    public function prepare( $sql, ...$args ) { return vsprintf( str_replace( '%s', "'%s'", $sql ), $args ); }
    public function get_var( $sql ) {
        if ( str_contains( $sql, 'GET_LOCK' ) ) {
            if ( $this->lock_held_elsewhere ) return '0';
            $this->locks++;
            return '1';
        }
        if ( str_contains( $sql, 'RELEASE_LOCK' ) ) { $this->locks--; return '1'; }
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $match ) ) return in_array( $match[1], $this->tables, true ) ? $match[1] : null;
        if ( str_contains( $sql, 'wp_options' ) ) return $GLOBALS['stored_version'];
        return null;
    }
    public function __call( $name, $args ) { return in_array( $name, [ 'get_col', 'get_results' ], true ) ? [] : null; }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-version.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-migrator.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-schema.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-installers.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-feature-gate.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';

$request = static function (): int {
    $before = $GLOBALS['wpdb']->created;
    try {
        IARF_LMS_DB_Installer::check_version();
    } catch ( RuntimeException ) {
        // The visitor left or the process ended: nothing after this line of the request ran.
    }
    return $GLOBALS['wpdb']->created - $before;
};
$reset = static function (): void {
    $GLOBALS['wpdb'] = new New_Site_Wpdb();
    $GLOBALS['options'] = [];
    $GLOBALS['stored_version'] = null;
    $GLOBALS['stop_at'] = '';
    $GLOBALS['refuse_at'] = '';
};
$checks = 0;
$check = static function ( bool $ok, string $what ) use ( &$checks ): void {
    $checks++;
    if ( ! $ok ) { fwrite( STDERR, "FAIL: {$what}\n" ); exit( 1 ); }
};
$gates = static fn(): array => array_map( static fn( $gate ) => get_option( "iarf_lms_{$gate}_migration_pending" ), [ 'localization', 'state', 'learning' ] );

$reset();
$GLOBALS['wpdb']->lock_held_elsewhere = true;
$check( $request() === 0, 'a request that arrives while another installs creates nothing' );

$reset();
$GLOBALS['stored_version'] = '1.14.0';
$check( $request() === 0, 'a request that waited for a finished install creates nothing' );
$check( $GLOBALS['wpdb']->locks === 0, 'the lock is released' );

$reset();
$GLOBALS['stop_at'] = 'wp_iarf_lms_syllabus';
$check( $request() > 0 && in_array( 'wp_iarf_lms_courses', $GLOBALS['wpdb']->tables, true ), 'the first request starts with the course table' );
$check( $GLOBALS['wpdb']->locks === 0, 'an interrupted install releases the lock' );

$GLOBALS['stop_at'] = '';
$check( $request() === 0, 'the next request does not start over at once' );
$check( ! in_array( '1', $gates(), true ), 'a half-installed site is not taken for an old one that waits for a migration' );

$GLOBALS['options']['iarf_lms_fresh_install_started'] = time() - 61;
$check( $request() > 0 && in_array( 'wp_iarf_lms_syllabus', $GLOBALS['wpdb']->tables, true ), 'a minute later the install is resumed' );

// A table that the database refuses is reported to the caller and to the runner, and no version is stored. The install
// is taken up again a minute later; the stand-in does not answer the column checks that follow the tables, so that
// install stops at the first of them, with the version still unstored and the started mark still in place.
$reset();
$GLOBALS['refuse_at'] = 'wp_iarf_lms_syllabus';
$result = IARF_Schema_Installers::install_lms_base();
$check( is_wp_error( $result ) && 'lms_tables_missing' === $result->get_error_code(), 'the runner step reports a refused course table' );
$check( ! array_key_exists( 'iarf_lms_db_version', $GLOBALS['options'] ), 'a refused course table stores no version' );
$check( isset( $GLOBALS['options']['iarf_lms_fresh_install_started'] ), 'the started mark stays, so the install is taken up again' );

$GLOBALS['refuse_at'] = '';
$check( $request() === 0, 'within a minute the failed install is not repeated' );
$GLOBALS['options']['iarf_lms_fresh_install_started'] = time() - 61;
$result = IARF_LMS_DB_Installer::check_version();
$check( is_wp_error( $result ) && 'recording_plan_schema_incomplete' === $result->get_error_code(), 'the next install verifies every course table and reaches the column checks' );
$check( ! array_key_exists( 'iarf_lms_db_version', $GLOBALS['options'] ), 'the version is not stored before the column checks pass' );
$check( isset( $GLOBALS['options']['iarf_lms_fresh_install_started'] ), 'the started mark stays until the install completes' );

// A new installation starts with publishing, the learning features and the course texts on. An existing site with the same
// flags off keeps them: its install is not a new one, so no default is written.
$reset();
IARF_LMS_DB_Installer::apply_new_install_defaults();
$on = [ 'iarf_lms_async_publication_enabled', 'iarf_lms_course_structure_enabled' ];
foreach ( IARF_LMS_Learning_Feature_Gate::features() as $feature ) {
    $on[] = "iarf_lms_{$feature}_enabled";
}
$check( count( $on ) === 13 && [] === array_filter( $on, static fn( string $option ): bool => '1' !== get_option( $option ) ), 'a new installation switches on publishing, the eleven learning features and the course texts' );

$reset();
$GLOBALS['wpdb']->tables[] = 'wp_iarf_lms_courses';
$GLOBALS['options']['iarf_lms_db_version'] = '1.13.0';
$GLOBALS['options']['iarf_lms_async_publication_enabled'] = '0';
$result = IARF_LMS_DB_Installer::check_version();
$check( null === $result, 'an existing site is not installed as a new one' );
$check( '0' === get_option( 'iarf_lms_async_publication_enabled' ) && ! isset( $GLOBALS['options']['iarf_lms_course_structure_enabled'] ), 'an existing site keeps its publication switch and gets no course texts switch' );
$check( ! array_filter( $on, static fn( string $option ): bool => '1' === get_option( $option ) ), 'an existing site gets none of the new-installation switches' );

echo "LMS new site install: {$checks} checks passed\n";
