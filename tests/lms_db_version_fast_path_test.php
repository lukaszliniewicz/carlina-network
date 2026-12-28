<?php
declare( strict_types = 1 );

/*
 * An ordinary request on an installed LMS site runs no installer statement while every stamp the
 * checks compare matches this code. The defaults, the table check and the migration markers run only
 * while a stamp is behind, and a stamp behind still closes the localisation gate.
 */

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) { define( 'MINUTE_IN_SECONDS', 60 ); }

$GLOBALS['lms_stub'] = [ 'options' => [], 'autoload' => [], 'persistent' => false, 'statements' => 0 ];

// A read costs a query unless a persistent object cache answers it or the option is autoloaded.
function get_option( string $name, $default = false ) {
    $state = &$GLOBALS['lms_stub'];
    if ( ! $state['persistent'] && empty( $state['autoload'][ $name ] ) ) {
        ++$state['statements'];
    }
    return array_key_exists( $name, $state['options'] ) ? $state['options'][ $name ] : $default;
}

// An unchanged value is not written, as in WordPress.
function update_option( string $name, $value, $autoload = null ): bool {
    $state = &$GLOBALS['lms_stub'];
    if ( array_key_exists( $name, $state['options'] ) && $state['options'][ $name ] === $value ) {
        return false;
    }
    ++$state['statements'];
    $state['options'][ $name ] = $value;
    if ( null !== $autoload ) {
        $state['autoload'][ $name ] = (bool) $autoload;
    }
    return true;
}

// WordPress runs an INSERT ... ON DUPLICATE KEY UPDATE for an option outside the autoloaded set, with or without a cache.
function add_option( string $name, $value = '', $deprecated = '', $autoload = 'yes' ): bool {
    $state = &$GLOBALS['lms_stub'];
    if ( ! empty( $state['autoload'][ $name ] ) && array_key_exists( $name, $state['options'] ) ) {
        return false;
    }
    ++$state['statements'];
    if ( array_key_exists( $name, $state['options'] ) ) {
        return false;
    }
    $state['options'][ $name ] = $value;
    $state['autoload'][ $name ] = 'yes' === $autoload || true === $autoload;
    return true;
}

final class LMS_Stub_DB {
    public string $prefix = 'wp_';
    public string $dbname = 'iarf_stub';

    public function prepare( string $query, ...$args ): string {
        return $query;
    }

    public function get_var( string $query ) {
        ++$GLOBALS['lms_stub']['statements'];
        return str_contains( $query, 'SHOW TABLES' ) ? 'wp_iarf_lms_courses' : null;
    }

    public function get_charset_collate(): string {
        return '';
    }
}
$GLOBALS['wpdb'] = new LMS_Stub_DB();

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $inc . 'class-schema-version.php';
require $inc . 'lms/helpers/lms-db-installer.php';

$installer = new ReflectionClass( IARF_LMS_DB_Installer::class );
$constant  = static fn( string $name ): string => (string) $installer->getConstant( $name );

// Every stamp the checks compare, with the version this code expects.
$stamps = [
    'iarf_lms_db_version'                               => $constant( 'DB_VERSION' ),
    'iarf_lms_subtitle_drafts_schema_version'           => $constant( 'SUBTITLE_DRAFTS_SCHEMA_VERSION' ),
];
foreach ( [ 'CATALOGUE_IMAGE', 'PREVIEW_ACCESS', 'SESSION_COVER', 'RESOURCE_READING_STARTS', 'LEARNER_NOTE' ] as $gate ) {
    $stamps[ $constant( $gate . '_SCHEMA_OPTION' ) ] = $constant( $gate . '_SCHEMA_VERSION' );
}

// The stamps are stored as the upgrade leaves them: autoloaded, or as the earlier code wrote them when $autoload is false.
function start_site( bool $persistent, array $stamps, bool $autoload ): void {
    $GLOBALS['lms_stub'] = [ 'options' => [], 'autoload' => [], 'persistent' => $persistent, 'statements' => 0 ];
    foreach ( $stamps as $name => $value ) {
        update_option( $name, $value, $autoload || 'iarf_lms_db_version' === $name );
    }
    $GLOBALS['lms_stub']['statements'] = 0;
}

$failures = [];
$expect = static function ( bool $ok, string $message ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $message;
    }
};

$measured = [];
foreach ( [ 'persistent cache' => true, 'no persistent cache' => false ] as $label => $persistent ) {
    start_site( $persistent, $stamps, true );
    for ( $i = 0; $i < 4; $i++ ) {
        IARF_LMS_DB_Installer::check_version();
    }
    $measured[ $label ] = $GLOBALS['lms_stub']['statements'];
    $expect( 0 === $measured[ $label ], "{$label}: an ordinary request on a current site ran {$measured[ $label ]} statements over four requests" );
}

$behind = $stamps;
$behind['iarf_lms_subtitle_drafts_schema_version'] = '1.13.0';
start_site( false, $behind, true );
IARF_LMS_DB_Installer::check_version();
$expect( '1' === get_option( 'iarf_lms_localization_migration_pending' ), 'a subtitle stamp behind this code did not close the localisation gate' );

$behind = $stamps;
$behind['iarf_lms_session_cover_schema_version'] = '1.14.2';
start_site( false, $behind, true );
IARF_LMS_DB_Installer::check_version();
$expect( '1' === get_option( 'iarf_lms_localization_migration_pending' ), 'a sub-schema stamp behind this code did not close the localisation gate while the main stamps were current' );

$behind = $stamps;
$behind['iarf_lms_db_version'] = '1.13.9';
start_site( false, $behind, true );
IARF_LMS_DB_Installer::check_version();
$expect( '0' === get_option( 'iarf_lms_async_publication_enabled' ), 'a site behind this code did not get its feature defaults' );

if ( [] !== $failures ) {
    fwrite( STDERR, "LMS version fast path failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "LMS version fast path passed.\n";
