<?php
/**
 * TR-23a migration step: `wp iarf-lms translation-access` preflight, apply
 * and verify against a fake database, modelled on the course-structure
 * command's test. Existing rows are never rewritten.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'WP_CLI', true );

final class WP_Error {
    public function __construct( private string $code, private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function get_option( $name, $default = false ) { return $GLOBALS['test_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ): bool { $GLOBALS['test_options'][ $name ] = $value; return true; }
function add_option( $name, $value = '', $deprecated = '', $autoload = null ): bool { if ( ! array_key_exists( $name, $GLOBALS['test_options'] ) ) $GLOBALS['test_options'][ $name ] = $value; return true; }

final class WP_CLI_Exception extends RuntimeException {
    public function __construct( public string $kind, string $message ) { parent::__construct( $message ); }
}
final class WP_CLI {
    public static array $lines = [];
    public static function line( $message = '' ): void { self::$lines[] = (string) $message; }
    public static function success( $message = '' ): void { self::$lines[] = 'SUCCESS: ' . (string) $message; }
    public static function warning( $message = '' ): void { self::$lines[] = 'WARNING: ' . (string) $message; }
    public static function error( $message ): void { throw new WP_CLI_Exception( 'error', (string) $message ); }
    public static function add_command( $name, $callable ): void {}
}

final class Translation_Access_Migration_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var array<string,list<string>> table => column names present */
    public array $tables = [
        'wp_iarf_lms_translation_invites' => [ 'id', 'course_id', 'language_code', 'token_hash', 'status', 'expires_at' ],
        'wp_iarf_lms_localizations' => [ 'id', 'course_id', 'entity_type', 'entity_id', 'language_code', 'provenance' ],
    ];
    /** @var array<string,array<string,array{Type:string,Null:string,Default:mixed}>> */
    public array $shapes = [];
    public array $ddl = [];
    public array $invites = [];
    public bool $lock_free = true;
    public array $query_log = [];

    public function prepare( string $query, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        return (string) preg_replace_callback( '/%([isd])/i', function ( $m ) use ( $args, &$index ) {
            $value = $args[ $index++ ] ?? '';
            if ( 'i' === strtolower( $m[1] ) ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            if ( 'd' === strtolower( $m[1] ) ) return (string) (int) $value;
            return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value ) . "'";
        }, $query );
    }

    public function get_var( string $sql ) {
        $this->last_error = '';
        $this->query_log[] = $sql;
        if ( str_contains( $sql, 'GET_LOCK' ) ) return $this->lock_free ? '1' : '0';
        if ( str_contains( $sql, 'RELEASE_LOCK' ) ) return '1';
        if ( str_contains( $sql, 'SHOW TABLES LIKE' ) ) {
            preg_match( "/'([^']+)'/", $sql, $m );
            $table = $m[1] ?? '';
            return isset( $this->tables[ $table ] ) ? $table : null;
        }
        if ( str_contains( $sql, 'COUNT(*)' ) && str_contains( $sql, 'recipient_user_id IS NULL' ) ) {
            $n = 0;
            foreach ( $this->invites as $row ) if ( empty( $row['recipient_user_id'] ) ) $n++;
            return (string) $n;
        }
        return null;
    }

    public function get_results( string $sql, $output = null ) {
        $this->last_error = '';
        $this->query_log[] = $sql;
        if ( str_contains( $sql, 'SHOW COLUMNS FROM' ) ) {
            preg_match( '/SHOW COLUMNS FROM `([^`]+)`/', $sql, $m );
            $table = $m[1] ?? '';
            $out = [];
            foreach ( $this->tables[ $table ] ?? [] as $column ) {
                $shape = $this->shapes[ $table ][ $column ] ?? [ 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => null ];
                $out[] = array_merge( [ 'Field' => $column ], $shape );
            }
            return $out;
        }
        return [];
    }

    public function query( string $sql ) {
        $this->query_log[] = $sql;
        if ( str_contains( $sql, 'ALTER TABLE' ) ) {
            $this->ddl[] = $sql;
            if ( preg_match( '/ALTER TABLE `([^`]+)` ADD COLUMN `([^`]+)` (\S+) (\S+)/', $sql, $m ) ) {
                [ , $table, $column, $type ] = $m;
                if ( ! in_array( $column, $this->tables[ $table ], true ) ) $this->tables[ $table ][] = $column;
                $nullable = str_contains( $sql, 'DEFAULT NULL' ) ? 'YES' : 'NO';
                $this->shapes[ $table ][ $column ] = [ 'Type' => $type, 'Null' => $nullable, 'Default' => null ];
            }
            return 1;
        }
        return 0;
    }

    public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4'; }
}

function migration_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Translation-access migration test failed: {$message}\n" );
        exit( 1 );
    }
}
function migration_report(): array {
    $lines = array_filter( WP_CLI::$lines, static fn( $line ) => str_contains( $line, '"version"' ) );
    $line = end( $lines );
    $decoded = json_decode( (string) $line, true );
    return is_array( $decoded ) ? $decoded : [];
}

$root = dirname( __DIR__ );
require_once $root . '/wp-content/plugins/iarf-network/inc/class-schema-version.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-translation-access-command.php';

$db = new Translation_Access_Migration_DB();
$GLOBALS['wpdb'] = $db;
$GLOBALS['test_options'] = [];
$db->invites = [ [ 'id' => 1, 'recipient_user_id' => null ], [ 'id' => 2, 'recipient_user_id' => 302 ] ];
$command = new IARF_LMS_Translation_Access_Command();

/* Preflight on the old schema: reports would_alter, changes nothing */
WP_CLI::$lines = [];
$command->preflight( [], [] );
$report = migration_report();
migration_assert( false === $report['verified'] && [] === $db->ddl, 'preflight on the old schema verified or changed something' );
migration_assert(
    [ 'iarf_lms_translation_invites.recipient_user_id', 'iarf_lms_translation_invites.access_until', 'iarf_lms_localizations.reviewed_via' ] === $report['would_alter'],
    'preflight does not name exactly the three missing columns: ' . json_encode( $report['would_alter'] ?? null )
);
migration_assert( [] === $report['blockers'], 'preflight on a clean old schema has blockers' );
migration_assert( null === $report['open_link_invites'], 'the open-link count needs the column, so preflight leaves it null before apply' );

/* Apply requires --yes */
try {
    $command->apply( [], [] );
    migration_assert( false, 'apply without --yes succeeded' );
} catch ( WP_CLI_Exception $error ) {
    migration_assert( str_contains( $error->getMessage(), '--yes' ), 'apply without --yes gave the wrong refusal' );
}
migration_assert( [] === $db->ddl, 'apply without --yes altered a table' );

/* Apply adds exactly the three columns and stamps the marker */
WP_CLI::$lines = [];
$command->apply( [], [ 'yes' => true ] );
migration_assert( 3 === count( $db->ddl ), 'apply did not alter exactly three columns: ' . json_encode( $db->ddl ) );
migration_assert( str_contains( $db->ddl[0], 'ADD COLUMN `recipient_user_id` bigint(20) DEFAULT NULL' ), 'recipient alter differs' );
migration_assert( str_contains( $db->ddl[1], 'ADD COLUMN `access_until` datetime DEFAULT NULL' ), 'access_until alter differs' );
migration_assert( str_contains( $db->ddl[2], 'ADD COLUMN `reviewed_via` varchar(20) DEFAULT NULL' ), 'reviewed_via alter differs' );
migration_assert( IARF_LMS_Translation_Access_Command::VERSION === ( $GLOBALS['test_options'][ IARF_LMS_Translation_Access_Command::VERSION_OPTION ] ?? null ), 'apply did not stamp the schema marker' );
$report = migration_report();
migration_assert( true === $report['verified'] && [] === $report['would_alter'], 'the schema did not verify after apply' );
migration_assert( 1 === $report['open_link_invites'], 'preflight/apply report should count the one old open-link invitation' );

/* Verify passes, and a second apply is a no-op in DDL terms */
WP_CLI::$lines = [];
$command->verify( [], [] );
migration_assert( true === migration_report()['verified'], 'verify failed after apply' );
$db->ddl = [];
WP_CLI::$lines = [];
$command->apply( [], [ 'yes' => true ] );
migration_assert( [] === $db->ddl, 'a second apply altered a table again' );

/* A wrong column shape blocks preflight and verify */
$db->shapes['wp_iarf_lms_localizations']['reviewed_via'] = [ 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => null ];
try {
    $command->verify( [], [] );
    migration_assert( false, 'verify passed with a NOT NULL reviewed_via' );
} catch ( WP_CLI_Exception $error ) {
    migration_assert( str_contains( $error->getMessage(), 'verification failed' ), 'verify gave the wrong refusal' );
}
$report = $command->audit();
migration_assert( false === $report['verified'] && in_array( 'iarf_lms_localizations.reviewed_via is varchar(20) (Null NO), expected varchar(20) YES', $report['blockers'], true ), 'a wrong reviewed_via shape was not named as a blocker: ' . json_encode( $report['blockers'] ) );
$db->shapes['wp_iarf_lms_localizations']['reviewed_via'] = [ 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null ];

/* Fresh-install shape probes on the installer agree with the command */
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
$GLOBALS['wpdb'] = $db;
migration_assert( true === IARF_LMS_DB_Installer::ensure_translation_access_schema(), 'the installer does not verify the applied columns' );

/* Boot gate: deploying before apply must not switch the features off */
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
$boot_db = new Translation_Access_Migration_DB();
$boot_db->tables['wp_iarf_lms_courses'] = [ 'id' ];
$GLOBALS['wpdb'] = $boot_db;
$installer_reflection = new ReflectionClass( 'IARF_LMS_DB_Installer' );
$current_scopes = static function ( bool $with_translation_marker ) use ( $installer_reflection ): array {
    $options = [
        'iarf_lms_db_version' => IARF_LMS_DB_Installer::db_version(),
        'iarf_lms_localization_migration_pending' => '0',
        'iarf_lms_subtitle_drafts_schema_version' => $installer_reflection->getConstant( 'SUBTITLE_DRAFTS_SCHEMA_VERSION' ),
    ];
    foreach ( $installer_reflection->getReflectionConstants() as $constant ) {
        $name = $constant->getName();
        if ( ! str_ends_with( $name, '_SCHEMA_OPTION' ) || 'TRANSLATION_ACCESS_SCHEMA_OPTION' === $name ) continue;
        $version_name = str_replace( '_OPTION', '_VERSION', $name );
        if ( $installer_reflection->hasConstant( $version_name ) ) $options[ $constant->getValue() ] = $installer_reflection->getConstant( $version_name );
    }
    if ( $with_translation_marker ) $options['iarf_lms_translation_access_schema_version'] = '1.14.6';
    return $options;
};
$GLOBALS['test_options'] = $current_scopes( false );
IARF_LMS_DB_Installer::check_version();
migration_assert( '0' === ( $GLOBALS['test_options']['iarf_lms_localization_migration_pending'] ?? null ), 'boot before apply switched the localization features off' );
$GLOBALS['test_options']['iarf_lms_localization_migration_pending'] = '1';
IARF_LMS_DB_Installer::check_version();
migration_assert( '1' === ( $GLOBALS['test_options']['iarf_lms_localization_migration_pending'] ?? null ), 'boot changed a pending flag it should have left alone' );
// Apply (columns already present on $db) then a fresh boot leaves features on.
$GLOBALS['wpdb'] = $db;
$GLOBALS['test_options'] = $current_scopes( false );
WP_CLI::$lines = [];
$command->apply( [], [ 'yes' => true ] );
migration_assert( '1.14.6' === ( $GLOBALS['test_options']['iarf_lms_translation_access_schema_version'] ?? null ), 'apply did not stamp the marker in the boot scenario' );
$GLOBALS['wpdb'] = $boot_db;
IARF_LMS_DB_Installer::check_version();
migration_assert( '0' === ( $GLOBALS['test_options']['iarf_lms_localization_migration_pending'] ?? null ), 'apply then boot switched the localization features off' );

// The marks of a site in use before an update. Starting new code on it must not pause its courses: the command that
// clears the shared flag is retired from 1.14.0 on. A scope added later belongs in this list only once its command
// has been released.
$GLOBALS['test_options'] = [
    'iarf_lms_db_version' => '1.14.0',
    'iarf_lms_authoring_schema_migration_pending' => '0',
    'iarf_lms_learning_migration_pending' => '0',
    'iarf_lms_localization_migration_pending' => '0',
    'iarf_lms_state_migration_pending' => '0',
    'iarf_lms_catalogue_image_schema_version' => '1.14.0',
    'iarf_lms_course_structure_schema_version' => '4',
    'iarf_lms_hour_before_reminder_schema_version' => '1',
    'iarf_lms_pandrator_bindings_schema_version' => '1.14.7',
    'iarf_lms_pandrator_import_schema_version' => '1.14.9',
    'iarf_lms_pandrator_review_schema_version' => '1.14.8',
    'iarf_lms_preview_access_schema_version' => '1.14.0',
    'iarf_lms_recording_plan_schema_version' => '1.14.5',
    'iarf_lms_resource_reading_starts_schema_version' => '1.14.4',
    'iarf_lms_session_cover_schema_version' => '1.14.3',
    'iarf_lms_session_header_layout_schema_version' => '1',
    'iarf_lms_share_links_schema_version' => '1',
    'iarf_lms_subtitle_drafts_schema_version' => '1.13.8',
    'iarf_lms_translation_access_schema_version' => '1.14.6',
];
IARF_LMS_DB_Installer::check_version();
foreach ( [ 'authoring_schema', 'learning', 'localization', 'state' ] as $flag ) {
    migration_assert( '0' === ( $GLOBALS['test_options'][ "iarf_lms_{$flag}_migration_pending" ] ?? null ), "starting this version on a site in use paused its courses ({$flag})" );
}

echo "LMS translation-access migration test passed.\n";
