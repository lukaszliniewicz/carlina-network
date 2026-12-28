<?php
// Course writers that the database would otherwise stamp in the site zone: the course revision
// advance, the publication job lease store and the migration command. Their updated_at stamp must be the UTC time, and the
// lease fence (token, status, due time) must stay exactly as it was. The stand-in records each
// statement as it is rendered, so the checks read what MySQL would receive.
declare(strict_types=1);

date_default_timezone_set( 'Europe/Warsaw' );

define( 'ABSPATH', __DIR__ . '/' );

$courses_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services';

if ( ! class_exists( 'WP_Error' ) ) {
    final class WP_Error {
        public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
        public function get_error_data(): mixed { return $this->data; }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
}

if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( mixed $key ): string { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) ); }
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( mixed $value ): string { return trim( (string) $value ); }
}

if ( ! function_exists( 'current_time' ) ) {
    // The site's clock is an hour ahead of UTC.
    function current_time( string $type, bool $gmt = false ): string { return gmdate( 'Y-m-d H:i:s', time() + ( $gmt ? 0 : 3600 ) ); }
}

if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( mixed $value ): string { return (string) json_encode( $value ); }
}

final class WP_CLI {
    public static function add_command( mixed ...$arguments ): void {}
}

define( 'WP_CLI', true );
define( 'ARRAY_A', 'ARRAY_A' );

require_once dirname( $courses_root ) . '/helpers/lms-db-installer.php';
require_once dirname( $courses_root ) . '/class-lms-migration-command.php';
require_once $courses_root . '/class-course-revision-store.php';
require_once $courses_root . '/class-publication-job-lease-store.php';

/** Stands in for wpdb: renders prepared statements and records every write it receives. */
final class Courses_UTC_Test_Wpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';
    /** @var array<int, array<string, mixed>> */
    public array $writes = [];

    public function prepare( string $query, mixed ...$args ): string {
        $index = 0;
        return (string) preg_replace_callback(
            '/%[ds]/',
            static function ( array $match ) use ( &$index, $args ): string {
                $value = $args[ $index++ ] ?? null;
                return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
            },
            $query
        );
    }

    public function query( string $sql ): int {
        $this->writes[] = [ 'kind' => 'query', 'sql' => $sql ];
        return 1;
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $where */
    public function update( string $table, array $data, array $where ): int {
        $this->writes[] = [ 'kind' => 'update', 'table' => $table, 'data' => $data, 'where' => $where ];
        return 1;
    }

    public function get_var( string $sql ): string {
        return '4';
    }
}

/** @var list<string> $courses_failures */
$courses_failures = [];
$courses_checks   = 0;

/** @param mixed $stamp */
function courses_is_utc_now( mixed $stamp ): bool {
    if ( ! is_string( $stamp ) || '' === $stamp ) return false;
    $seconds = strtotime( $stamp . ' UTC' );
    return false !== $seconds && abs( $seconds - time() ) <= 120;
}

function courses_check( bool $ok, string $message ): void {
    global $courses_failures, $courses_checks;
    ++$courses_checks;
    if ( ! $ok ) $courses_failures[] = $message;
}

// --- The revision advance stamps updated_at in UTC and keeps its sync state binding. -----
$db = new Courses_UTC_Test_Wpdb();
$GLOBALS['wpdb'] = $db;
$revision = ( new IARF_LMS_Course_Revision_Store() )->advance_course_revision( 9, 'dirty' );
$advance_sql = (string) ( $db->writes[0]['sql'] ?? '' );
courses_check(
    str_contains( $advance_sql, 'updated_at = UTC_TIMESTAMP()' ) && str_contains( $advance_sql, "sync_state = 'dirty'" ) && str_ends_with( $advance_sql, 'WHERE id = 9' ),
    'revision advance: the statement stamps updated_at in UTC and keeps the sync state and course id'
);
courses_check( 4 === (int) $revision, 'revision advance: the stored revision is read back' );

// --- The lease claim stamps updated_at in UTC and keeps its due-time fence. ----------------
$db = new Courses_UTC_Test_Wpdb();
$GLOBALS['wpdb'] = $db;
$lease_store = new IARF_LMS_Publication_Job_Lease_Store();
$token       = $lease_store->claim( (object) [ 'id' => 7 ], true );
$claim_sql   = (string) ( $db->writes[0]['sql'] ?? '' );
courses_check(
    str_contains( $claim_sql, 'locked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()' ),
    'lease claim: the statement stamps updated_at in UTC beside locked_at'
);
courses_check(
    str_contains( $claim_sql, "WHERE id = 7 AND job_status IN ('queued','failed') AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())" ),
    'lease claim: the due-time fence is unchanged'
);
courses_check( is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $token ), 'lease claim: returns a 64-character lease token' );

// --- The heartbeat stamps updated_at in UTC and keeps its lease fence. ---------------------
$db->writes = [];
$beat       = $lease_store->heartbeat( 7, (string) $token );
$beat_sql   = (string) ( $db->writes[0]['sql'] ?? '' );
courses_check( str_contains( $beat_sql, 'updated_at = UTC_TIMESTAMP()' ), 'lease heartbeat: the statement stamps updated_at in UTC' );
courses_check(
    str_contains( $beat_sql, "WHERE id = 7 AND lease_token = '" . $token . "' AND job_status = 'running'" ) && true === $beat,
    'lease heartbeat: the lease fence is unchanged and the renewal succeeds'
);

// --- Finish writes a UTC stamp unless the caller gives one, and stays compare-and-set. -----
$db->writes = [];
$done       = $lease_store->finish( 7, (string) $token, [ 'job_status' => 'succeeded' ] );
$finish     = $db->writes[0] ?? [];
courses_check( courses_is_utc_now( $finish['data']['updated_at'] ?? null ), 'lease finish: writes a UTC updated_at when the caller gives none' );
courses_check(
    [ 'id' => 7, 'lease_token' => $token, 'job_status' => 'running' ] === ( $finish['where'] ?? null ) && true === $done,
    'lease finish: compare-and-set on id, lease token and running status'
);
$db->writes = [];
$lease_store->finish( 7, (string) $token, [ 'job_status' => 'failed', 'updated_at' => '2026-12-01 10:00:00' ] );
courses_check( '2026-12-01 10:00:00' === ( $db->writes[0]['data']['updated_at'] ?? null ), 'lease finish: a caller-supplied updated_at is kept' );

// --- Rows of the Library's own tables follow the Library's convention, the site's time. ------
$library_db = new class() {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 40;
    /** @var array<int, array<string, mixed>> */
    public array $inserts = [];
    public function prepare( string $query, mixed ...$args ): string { return $query; }
    public function get_var( string $sql ): string { return 'wp_free_library_item_versions'; }
    public function get_row( string $sql, mixed $output = null ): mixed { return null; }
    /** @return list<object> */
    public function get_results( string $sql ): array {
        return [ (object) [ 'id' => 5, 'gdrive_file_id' => 'drive-file', 'subtitle_gdrive_id' => 'drive-captions', 'original_filename' => 'a.mp4', 'is_encrypted' => 0 ] ];
    }
    /** @param array<string, mixed> $data */
    public function insert( string $table, array $data ): int { $this->inserts[] = [ 'table' => $table, 'data' => $data ]; return ++$this->insert_id; }
    /** @param array<string, mixed> $data @param array<string, mixed> $where */
    public function update( string $table, array $data, array $where ): int { return 1; }
};
$GLOBALS['wpdb'] = $library_db;
( new ReflectionMethod( 'IARF_LMS_DB_Installer', 'migrate_legacy_files_to_versions' ) )->invoke( null );
( new ReflectionMethod( 'IARF_LMS_Migration_Command', 'ensure_source_item' ) )->invoke( ( new ReflectionClass( 'IARF_LMS_Migration_Command' ) )->newInstanceWithoutConstructor(), 9, 'en' );
$library_stamps = [];
foreach ( $library_db->inserts as $insert ) {
    foreach ( [ 'date_created', 'date_modified' ] as $column ) if ( isset( $insert['data'][ $column ] ) ) $library_stamps[] = strtotime( $insert['data'][ $column ] . ' UTC' ) - time();
}
courses_check( 5 === count( $library_stamps ), 'Library rows: three versions and one item with two times are written' );
foreach ( $library_stamps as $offset ) courses_check( abs( $offset - 3600 ) <= 120, "Library rows: a time is {$offset} seconds from UTC instead of the site's hour" );

// --- The migration command's own writes to courses, tracks and sources carry UTC times. -----
$migration_db = new class() {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 40;
    public int $found = 0;
    /** @var array<int, array<string, mixed>> */
    public array $writes = [];
    public function prepare( string $query, mixed ...$args ): string { return $query; }
    public function get_var( string $sql ): string { return (string) $this->found; }
    /** @return list<array<string, mixed>> */
    public function get_results( string $sql, mixed $output = null ): array {
        if ( str_contains( $sql, 'local.library_item_id>0' ) ) return [ [ 'id' => 5, 'library_item_id' => 9, 'library_sync_mode' => 'owned' ] ];
        return str_contains( $sql, 'SELECT id,source_language' ) ? [ [ 'id' => 5, 'source_language' => 'EN' ] ] : [];
    }
    /** @param array<string, mixed> $data */
    public function insert( string $table, array $data ): int { $this->writes[] = [ 'insert', $table, $data ]; return ++$this->insert_id; }
    /** @param array<string, mixed> $data @param array<string, mixed> $where */
    public function update( string $table, array $data, array $where ): int { $this->writes[] = [ 'update', $table, $data ]; return 1; }
};
$GLOBALS['wpdb'] = $migration_db;
$migration       = ( new ReflectionClass( 'IARF_LMS_Migration_Command' ) )->newInstanceWithoutConstructor();
$run             = static function ( string $method, mixed ...$arguments ) use ( $migration ): void {
    ( new ReflectionMethod( $migration, $method ) )->invoke( $migration, ...$arguments );
};
$counters   = [ 'tracks_backfilled' => 0, 'sources_backfilled' => 0 ];
$quarantine = [];
$version    = [ 'id' => 8, 'source_type' => 'youtube', 'source_value' => 'video', 'provider_managed' => 0 ];
( new ReflectionMethod( $migration, 'ensure_track' ) )->invokeArgs( $migration, [ 5, 'syllabus', 31, 'main', 'en', 'main', 0, &$counters ] );
( new ReflectionMethod( $migration, 'upsert_lms_source' ) )->invokeArgs( $migration, [ 3, $version, &$counters ] );
$migration_db->found = 6;
( new ReflectionMethod( $migration, 'upsert_lms_source' ) )->invokeArgs( $migration, [ 3, $version, &$counters ] );
$run( 'normalize_lms_source_from_version', 6, $version );
$migration_db->found = 0;
$run( 'quarantine_lms_source', 6, 3 );
( new ReflectionMethod( $migration, 'detach_stale_library_links' ) )->invokeArgs( $migration, [ &$quarantine ] );
$stamped_tables = [ 'wp_iarf_lms_courses' => 0, 'wp_iarf_lms_media_tracks' => 0, 'wp_iarf_lms_media_sources' => 0 ];
foreach ( $migration_db->writes as [ $kind, $table, $data ] ) {
    if ( ! isset( $stamped_tables[ $table ] ) ) {
        courses_check( ! isset( $data['updated_at'] ), "migration command: {$table} has no updated_at to write" );
        continue;
    }
    ++$stamped_tables[ $table ];
    courses_check( courses_is_utc_now( $data['updated_at'] ?? null ), "migration command: {$kind} on {$table} carries updated_at in UTC" );
    if ( 'insert' === $kind ) courses_check( courses_is_utc_now( $data['created_at'] ?? null ), "migration command: insert on {$table} carries created_at in UTC" );
}
courses_check( [ 1, 2, 4 ] === array_values( $stamped_tables ), 'migration command: every write under test was made, found ' . implode( ', ', $stamped_tables ) );

if ( $courses_failures ) {
    foreach ( $courses_failures as $failure ) {
        fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
    }
    fwrite( STDERR, count( $courses_failures ) . ' of ' . $courses_checks . ' checks failed.' . PHP_EOL );
    exit( 1 );
}

echo "Course UTC writes passed ({$courses_checks} checks).\n";
