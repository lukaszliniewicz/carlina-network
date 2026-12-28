<?php
/**
 * TR-63a2 addition, extended by TR-63a3: `wp iarf-lms pandrator-schema`
 * preflight, apply and verify for the seven Pandrator tables (bindings
 * scope 1.14.7, the subtitle review scope 1.14.8 and the subtitle
 * import scope 1.14.9), against a fake database. Preflight changes
 * nothing, apply needs --yes and stamps each marker only after its
 * ensure step verifies, a second apply is a no-op, and the localization
 * pending flag is never touched.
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
function dbDelta( $sqls ) {
    $GLOBALS['test_db']->apply_ddl( is_array( $sqls ) ? $sqls : [ $sqls ] );
    return [];
}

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

final class Pandrator_Schema_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var array<string,list<string>> table => column names present */
    public array $tables = [];
    /** @var array<string,list<string>> table => index names present */
    public array $indexes = [];
    public array $ddl = [];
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
        return null;
    }

    public function get_col( string $sql, $col = 0 ): array {
        $this->last_error = '';
        $this->query_log[] = $sql;
        if ( str_contains( $sql, 'SHOW COLUMNS FROM' ) ) {
            preg_match( '/SHOW COLUMNS FROM `([^`]+)`/', $sql, $m );
            return $this->tables[ $m[1] ?? '' ] ?? [];
        }
        return [];
    }

    public function get_results( string $sql, $output = null ) {
        $this->last_error = '';
        $this->query_log[] = $sql;
        if ( str_contains( $sql, 'SHOW COLUMNS FROM' ) ) {
            preg_match( '/SHOW COLUMNS FROM `([^`]+)`/', $sql, $m );
            $out = [];
            foreach ( $this->tables[ $m[1] ?? '' ] ?? [] as $column ) $out[] = [ 'Field' => $column, 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => null ];
            return $out;
        }
        if ( str_contains( $sql, 'SHOW INDEX FROM' ) ) {
            preg_match( '/SHOW INDEX FROM `([^`]+)`/', $sql, $m );
            $out = [];
            foreach ( $this->indexes[ $m[1] ?? '' ] ?? [] as $key ) $out[] = [ 'Key_name' => $key ];
            return $out;
        }
        return [];
    }

    public function apply_ddl( array $sqls ): void {
        foreach ( $sqls as $sql ) {
            $this->ddl[] = $sql;
            if ( ! preg_match( '/CREATE TABLE (?:IF NOT EXISTS )?`?([A-Za-z0-9_]+)`?/', (string) $sql, $m ) ) continue;
            $table = $m[1];
            $columns = [];
            $keys = [ 'PRIMARY' ];
            foreach ( explode( "\n", (string) $sql ) as $line ) {
                $line = trim( $line, " ,\t" );
                if ( preg_match( '/^PRIMARY KEY/i', $line ) ) continue;
                if ( preg_match( '/^UNIQUE KEY (\w+)/i', $line, $km ) ) { $keys[] = $km[1]; continue; }
                if ( preg_match( '/^KEY (\w+)/i', $line, $km ) ) { $keys[] = $km[1]; continue; }
                if ( preg_match( '/^([a-z_][a-z0-9_]*)\s/i', $line, $cm ) ) $columns[] = $cm[1];
            }
            $this->tables[ $table ] = array_values( array_unique( array_merge( $this->tables[ $table ] ?? [], $columns ) ) );
            $this->indexes[ $table ] = array_values( array_unique( array_merge( $this->indexes[ $table ] ?? [], $keys ) ) );
        }
    }

    public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4'; }
}

function pandrator_schema_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Pandrator schema command test failed: {$message}\n" );
        exit( 1 );
    }
}
function pandrator_schema_report(): array {
    $lines = array_filter( WP_CLI::$lines, static fn( $line ) => str_contains( $line, '"tables"' ) );
    $line = end( $lines );
    $decoded = json_decode( (string) $line, true );
    return is_array( $decoded ) ? $decoded : [];
}

$root = dirname( __DIR__ );
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-pandrator-schema-command.php';

$db = new Pandrator_Schema_Test_DB();
$GLOBALS['wpdb'] = $db;
$GLOBALS['test_db'] = $db;
$GLOBALS['test_options'] = [ 'iarf_lms_localization_migration_pending' => '1' ];
$command = new IARF_LMS_Pandrator_Schema_Command();

$seven = [
    'wp_iarf_lms_pandrator_bindings',
    'wp_iarf_lms_pandrator_binding_languages',
    'wp_iarf_lms_pandrator_items',
    'wp_iarf_lms_pandrator_passage_cache',
    'wp_iarf_lms_pandrator_versions',
    'wp_iarf_lms_pandrator_outbox',
    'wp_iarf_lms_pandrator_imports',
];

/* Preflight on an empty database: reports all seven tables and all three markers, changes nothing */
WP_CLI::$lines = [];
$command->preflight( [], [] );
$report = pandrator_schema_report();
pandrator_schema_assert( [] === $db->ddl && [] === $db->tables, 'preflight created something' );
pandrator_schema_assert( count( $report['tables'] ?? [] ) === 7 && false === $report['verified'], 'preflight does not report the seven tables unverified' );
pandrator_schema_assert( [] === $report['blockers'], 'preflight on an empty database has blockers: ' . json_encode( $report['blockers'] ?? null ) );
pandrator_schema_assert( array_key_exists('bindings', $report['markers'] ?? []) && null === $report['markers']['bindings'] && array_key_exists('review', $report['markers'] ?? []) && null === $report['markers']['review'] && array_key_exists('imports', $report['markers'] ?? []) && null === $report['markers']['imports'], 'preflight does not report all three markers' );
pandrator_schema_assert( '1' === ($GLOBALS['test_options']['iarf_lms_localization_migration_pending'] ?? null), 'preflight touched the localization pending flag' );

/* Verify fails while tables are missing */
try {
    $command->verify( [], [] );
    pandrator_schema_assert( false, 'verify passed with no tables' );
} catch ( WP_CLI_Exception $error ) {
    pandrator_schema_assert( str_contains( $error->getMessage(), 'verification failed' ), 'verify gave the wrong refusal' );
}

/* Apply refuses without --yes */
try {
    $command->apply( [], [] );
    pandrator_schema_assert( false, 'apply without --yes succeeded' );
} catch ( WP_CLI_Exception $error ) {
    pandrator_schema_assert( str_contains( $error->getMessage(), '--yes' ), 'apply without --yes gave the wrong refusal' );
}
pandrator_schema_assert( [] === $db->ddl && [] === $db->tables, 'apply without --yes changed something' );

/* Apply creates the seven tables through the ensure steps and stamps all three markers */
WP_CLI::$lines = [];
$command->apply( [], [ 'yes' => true ] );
foreach ( $seven as $table ) {
    pandrator_schema_assert( isset( $db->tables[ $table ] ) && [] !== $db->tables[ $table ], $table . ' was not created' );
}
pandrator_schema_assert( IARF_LMS_Pandrator_Schema_Command::BINDINGS_VERSION === ( $GLOBALS['test_options'][ IARF_LMS_Pandrator_Schema_Command::BINDINGS_OPTION ] ?? null ), 'the bindings marker was not stamped' );
pandrator_schema_assert( IARF_LMS_Pandrator_Schema_Command::REVIEW_VERSION === ( $GLOBALS['test_options'][ IARF_LMS_Pandrator_Schema_Command::REVIEW_OPTION ] ?? null ), 'the review marker was not stamped' );
pandrator_schema_assert( IARF_LMS_Pandrator_Schema_Command::IMPORTS_VERSION === ( $GLOBALS['test_options'][ IARF_LMS_Pandrator_Schema_Command::IMPORTS_OPTION ] ?? null ), 'the imports marker was not stamped' );
pandrator_schema_assert( '1' === ($GLOBALS['test_options']['iarf_lms_localization_migration_pending'] ?? null), 'apply touched the localization pending flag' );
$report = pandrator_schema_report();
pandrator_schema_assert( true === $report['verified'], 'the schema did not verify after apply: ' . json_encode( $report ) );

/* The installer's own ensure steps agree */
pandrator_schema_assert( true === IARF_LMS_DB_Installer::ensure_pandrator_bindings_schema(), 'the installer does not verify the bindings tables' );
pandrator_schema_assert( true === IARF_LMS_DB_Installer::ensure_pandrator_review_schema(), 'the installer does not verify the review tables' );
pandrator_schema_assert( true === IARF_LMS_DB_Installer::ensure_pandrator_import_schema(), 'the installer does not verify the import table' );

/* Verify passes; a second apply is a no-op */
WP_CLI::$lines = [];
$command->verify( [], [] );
pandrator_schema_assert( true === pandrator_schema_report()['verified'], 'verify failed after apply' );
$db->ddl = [];
WP_CLI::$lines = [];
$command->apply( [], [ 'yes' => true ] );
pandrator_schema_assert( [] === $db->ddl, 'a second apply ran DDL again: ' . json_encode( $db->ddl ) );
pandrator_schema_assert( '1' === ($GLOBALS['test_options']['iarf_lms_localization_migration_pending'] ?? null), 'the second apply touched the pending flag' );

/* Verify fails while the import table is missing */
unset( $db->tables['wp_iarf_lms_pandrator_imports'], $db->indexes['wp_iarf_lms_pandrator_imports'] );
try {
    $command->verify( [], [] );
    pandrator_schema_assert( false, 'verify passed with the imports table missing' );
} catch ( WP_CLI_Exception $error ) {
    pandrator_schema_assert( str_contains( $error->getMessage(), 'verification failed' ), 'verify gave the wrong refusal for a missing imports table' );
}
$report = $command->audit();
pandrator_schema_assert( false === $report['verified'] && false === ($report['tables']['iarf_lms_pandrator_imports']['present'] ?? true), 'the audit does not name the missing imports table' );
/* Apply recreates only the missing import table, then stamps again */
$db->ddl = [];
WP_CLI::$lines = [];
$command->apply( [], [ 'yes' => true ] );
pandrator_schema_assert( isset( $db->tables['wp_iarf_lms_pandrator_imports'] ), 'apply did not recreate the imports table' );
pandrator_schema_assert( true === pandrator_schema_report()['verified'], 'the schema did not verify after recreating imports' );

/* Verify fails while a table is missing */
unset( $db->tables['wp_iarf_lms_pandrator_outbox'], $db->indexes['wp_iarf_lms_pandrator_outbox'] );
try {
    $command->verify( [], [] );
    pandrator_schema_assert( false, 'verify passed with the outbox table missing' );
} catch ( WP_CLI_Exception $error ) {
    pandrator_schema_assert( str_contains( $error->getMessage(), 'verification failed' ), 'verify gave the wrong refusal for a missing table' );
}
$report = $command->audit();
pandrator_schema_assert( false === $report['verified'] && false === ($report['tables']['iarf_lms_pandrator_outbox']['present'] ?? true), 'the audit does not name the missing outbox table' );

echo "Pandrator schema command test passed.\n";
