<?php
/** Disposable SQLite WPDB adapter; real service/store SQL runs without providers. */
if ( PHP_SAPI !== 'cli' ) exit( 1 );
define( 'ABSPATH', __DIR__ . '/wp/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );
final class WP_Error {
    public function __construct( private $code = '', private $message = '', private $data = null ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function iarf_normalize_meeting_notification_subject( $v ) { return is_string( $v ) ? sanitize_text_field( $v ) : new WP_Error( 'invalid_notification_subject', 'Invalid meeting draft.', [ 'status' => 400 ] ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_title( $v ) { return sanitize_key( str_replace( ' ', '-', $v ) ); }
function wp_kses_post( $v ) { return strip_tags( $v, '<p><a><strong><em><br>' ); }
function wp_strip_all_tags( $v ) { return strip_tags( $v ); }
function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
if ( ! function_exists( 'remove_accents' ) ) { function remove_accents( string $text ): string { return $text; } }
if ( ! function_exists( '__' ) ) { function __( string $text, string $domain = 'default' ): string { unset( $domain ); return $text; } }
function esc_url_raw( $v ) { return preg_match( '~^https?://~', $v ) ? $v : ''; }
function get_current_user_id() { return $GLOBALS['fixture_actor'] ?? 11; }
function wp_set_current_user( $id ) { $GLOBALS['fixture_actor'] = $id; }
function current_time( $type ) { return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time(); }
function iarf_default_iana_timezone() { return 'UTC'; }
function iarf_is_valid_iana_timezone( $v ) { return in_array( $v, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ); }
function groups_get_group( $args ) { return in_array( (int) $args['group_id'], [ 42, 43 ], true ) ? (object) [ 'id' => (int) $args['group_id'], 'slug' => 'test-group' ] : null; }
function groups_get_groupmeta( $id, $key, $single = true ) { return $GLOBALS['fixture_group_meta'][ $id ][ $key ] ?? ''; }
function iarf_meetings_user_can_manage_group( $actor, $group ) { return in_array( $actor, $GLOBALS['fixture_managers'][ $group ] ?? [ 11, 12 ], true ); }
function iarf_meetings_user_can_view_group( $actor, $group ) { return iarf_meetings_user_can_manage_group( $actor, $group ); }
function iarf_meetings_sanitize_audience( $v ) { return $v; }
function iarf_meetings_sanitize_artifact_kind( $v ) { return $v; }
function get_userdata( $id ) { return in_array( $id, [ 11, 12, 14, 99 ], true ) ? (object) [ 'ID' => $id ] : false; }
function wp_generate_uuid4() { static $id = 1; return sprintf( '00000000-0000-4000-8000-%012d', $id++ ); }
function wp_generate_password( $length, ...$rest ) { return substr( hash( 'sha256', wp_generate_uuid4() ), 0, $length ); }
function get_option( $key, $default = false ) { return $GLOBALS['fixture_options'][ $key ] ?? $default; }
function update_option( $key, $v, $autoload = null ) { $GLOBALS['fixture_options'][ $key ] = $v; return true; }
function add_action( ...$args ) {}
function do_action( $hook, ...$args ) { $GLOBALS['fixture_effects'][] = [ $hook, $GLOBALS['wpdb']->pdo->inTransaction() ]; }
function wp_schedule_single_event( ...$args ) { $GLOBALS['fixture_queue'][] = $args; return true; }
function bp_core_get_user_displayname( $id ) { return 'User ' . $id; }
function bp_activity_get_user_mentionname( $id ) { return 'user' . $id; }
function get_avatar_url( $id, $args ) { return 'https://example.invalid/avatar/' . $id; }
function bp_activity_get_meta( ...$args ) { return []; }
function bp_activity_update_meta( ...$args ) {}
function home_url( $path = '' ) { return 'https://example.invalid' . $path; }
function dbDelta( $sql ) { $GLOBALS['wpdb']->schema( $sql ); }

// This fixture models the live site, where the Library is present and provides the Google Drive connection.
// A test that needs the site without the Library sets $GLOBALS['meeting_fixture_without_library'] before loading it.
if ( empty( $GLOBALS['meeting_fixture_without_library'] ) ) {
	if ( ! class_exists( 'Free_Library', false ) ) {
		require_once __DIR__ . '/../stubs/free_library_stub.php';
	}
	if ( ! class_exists( 'Free_Library_Google_Drive_API', false ) ) {
		final class Free_Library_Google_Drive_API {
			public static function instance(): self {
				return new self();
			}

			public function is_authorized(): bool {
				return true;
			}
		}
	}
}

final class IARF_GDrive_Service {
    public function resolve_meeting_object( $object_id, $group_id, $allow_root = true ) {
        if ( isset( $GLOBALS['meeting_creation_drive']['unavailable'][ $object_id ] ) ) {
            return new WP_Error( 'gdrive_unavailable', 'Google Drive did not answer. Try again.', [ 'status' => 503, 'retryable' => true ] );
        }
        if ( '' === (string) $object_id || isset( $GLOBALS['meeting_creation_drive']['outside'][ $object_id ] ) ) {
            return new WP_Error( 'gdrive_object_unavailable', 'That Google Drive item is not available to this group.', [ 'status' => 404 ] );
        }
        return (string) $object_id;
    }
    public function __construct() { $GLOBALS['fixture_drive_constructors'] = ( $GLOBALS['fixture_drive_constructors'] ?? 0 ) + 1; }
    public function is_active() { return $GLOBALS['fixture_drive_active'] ?? true; }
    public function create_folder( $name, $parent ) { return $this->file( 'folder', $name ); }
    public function create_unique_folder( $name, $parent ) { return $this->file( 'leaf', $name ); }
    public function create_google_file( $name, $mime, $parent ) { return $this->file( 'document', $name, $mime ); }
    public function get_file_metadata( $id ) { return (object) [ 'id' => $id, 'name' => 'Existing', 'mimeType' => 'application/pdf', 'webViewLink' => 'https://example.invalid/file/' . $id ]; }
    public function copy_file( $id, $title, $parent ) { return $this->file( 'copy', $title ); }
    public function create_shortcut( $name, $id, $parent ) { return $this->file( 'shortcut', $name ); }
    private function file( $kind, $name, $mime = 'application/vnd.google-apps.folder' ) {
        $GLOBALS['fixture_provider_calls'][] = [ $kind, $GLOBALS['wpdb']->pdo->inTransaction() ];
        if ( ( $GLOBALS['fixture_provider_failure'] ?? '' ) === $kind ) throw new RuntimeException( 'Simulated provider interruption.' );
        return (object) [ 'id' => 'resource-' . count( $GLOBALS['fixture_provider_calls'] ), 'name' => $name, 'mimeType' => $mime, 'webViewLink' => 'https://example.invalid/resource' ];
    }
}
final class IARF_LMS_Zoom_Service {
    public function create_meeting_with_outcome( $title, $start, $duration, $timezone, $key ) {
        $GLOBALS['fixture_provider_calls'][] = [ 'zoom', $GLOBALS['wpdb']->pdo->inTransaction(), $key ];
        return [ 'meeting' => [ 'id' => '123456789', 'join_url' => 'https://example.invalid/zoom', 'start_url' => 'https://example.invalid/start', 'password' => 'fixture' ], 'created' => true ];
    }
    public function delete_meeting( $zoom_id ) {
        $GLOBALS['fixture_provider_calls'][] = [ 'zoom-delete', $GLOBALS['wpdb']->pdo->inTransaction(), (string) $zoom_id ];
        return true;
    }
}

final class Meeting_Draft_Backend_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $insert_id = 0;
    public array $statements = [];
    public ?string $fail_sql = null;
    public bool $fail_commit = false;
    public $autocommit = 1;
    public bool $errors_suppressed = false;
    public int $idle_release_code = 1305;
    public array $table_engines = [];
    public array $index_overrides = [];
    private ?int $diagnostic_code = null;
    public PDO $pdo;
    public function __construct() { $this->pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] ); }
    public function get_charset_collate() { return ''; }
    public function esc_like( $s ) { return $s; }
    public function suppress_errors( $suppress = true ) { $previous = $this->errors_suppressed; $this->errors_suppressed = $suppress; return $previous; }
    public function prepare( $sql, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%([idsf])/', function( $m ) use ( &$i, $args ) { $v = $args[$i++]; return 'i' === $m[1] ? '"' . str_replace( '"', '""', $v ) . '"' : ( in_array( $m[1], [ 'd', 'f' ], true ) ? (string) (int) $v : $this->pdo->quote( (string) $v ) ); }, $sql );
    }
    public function query( $sql ) {
        $this->statements[] = $sql;
        $this->last_error = '';
        if ( $this->fail_sql && str_contains( $sql, $this->fail_sql ) ) { $this->last_error = 'fixture failure'; $this->fail_sql = null; return false; }
        // MySQL accepts SAVEPOINT outside a transaction without creating one;
        // RELEASE then reports 1305. Inside a real SQLite transaction execute
        // both statements so nested admission preserves the caller's state.
        if ( preg_match( '/^SAVEPOINT /', $sql ) && ! $this->pdo->inTransaction() ) return 0;
        if ( preg_match( '/^RELEASE SAVEPOINT /', $sql ) && ! $this->pdo->inTransaction() ) { $this->diagnostic_code = $this->idle_release_code; $this->last_error = 'SAVEPOINT does not exist'; return false; }
        if ( 'START TRANSACTION' === $sql ) return $this->pdo->beginTransaction() ? 0 : false;
        if ( 'COMMIT' === $sql ) { if ( $this->fail_commit ) { $this->fail_commit = false; $this->last_error = 'fixture ambiguous commit'; return false; } return $this->pdo->commit() ? 0 : false; }
        if ( 'ROLLBACK' === $sql ) return ! $this->pdo->inTransaction() || $this->pdo->rollBack() ? 0 : false;
        $sql = str_replace( "ON DUPLICATE KEY UPDATE status = 'invited', invited_by = VALUES(invited_by), updated_at = VALUES(updated_at)", "ON CONFLICT(meeting_id,user_id) DO UPDATE SET status = 'invited', invited_by = excluded.invited_by, updated_at = excluded.updated_at", $sql );
        try { return $this->pdo->exec( $sql ); } catch ( Throwable $e ) { $this->last_error = $e->getMessage(); return false; }
    }
    public function insert( $table, $data, $formats = [] ) {
        $sql = 'INSERT INTO ' . $table . ' (' . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( fn( $v ) => null === $v ? 'NULL' : $this->pdo->quote( (string) $v ), array_values( $data ) ) ) . ')';
        $result = $this->query( $sql );
        $this->insert_id = false === $result ? 0 : (int) $this->pdo->lastInsertId();
        return $result;
    }
    public function update( $table, $data, $where, ...$args ) {
        $set = implode( ',', array_map( fn( $k ) => $k . '=' . ( null === $data[$k] ? 'NULL' : $this->pdo->quote( (string) $data[$k] ) ), array_keys( $data ) ) );
        $guard = implode( ' AND ', array_map( fn( $k ) => $k . ( null === $where[$k] ? ' IS NULL' : '=' . $this->pdo->quote( (string) $where[$k] ) ), array_keys( $where ) ) );
        return $this->query( 'UPDATE ' . $table . ' SET ' . $set . ' WHERE ' . $guard );
    }
    public function delete( $table, $where, ...$args ) { return $this->query( 'DELETE FROM ' . $table . ' WHERE ' . implode( ' AND ', array_map( fn( $k ) => $k . '=' . $this->pdo->quote( (string) $where[$k] ), array_keys( $where ) ) ) ); }
    public function get_results( $sql, $output = OBJECT ) {
        $this->statements[] = $sql;
        $this->last_error = '';
        if ( str_contains( $sql, 'FROM information_schema.TABLES' ) ) {
            preg_match( '/TABLE_NAME IN \((.*)\)/s', $sql, $match );
            preg_match_all( "/'((?:''|[^'])*)'/", $match[1] ?? '', $names );
            $result = [];
            foreach ( $names[1] as $table ) {
                $exists = $this->pdo->query( "SELECT name FROM sqlite_master WHERE type='table' AND name=" . $this->pdo->quote( $table ) )->fetchColumn();
                if ( $exists ) $result[] = [ 'table_name' => $table, 'table_engine' => array_key_exists( $table, $this->table_engines ) ? $this->table_engines[$table] : 'InnoDB' ];
            }
            return ARRAY_A === $output ? $result : array_map( fn( $row ) => (object) $row, $result );
        }
        if ( 'SHOW ERRORS LIMIT 1' === $sql ) {
            $rows = null === $this->diagnostic_code ? [] : [ [ 'Level' => 'Error', 'Code' => $this->diagnostic_code, 'Message' => 'Fixture MySQL savepoint diagnostic' ] ];
            return ARRAY_A === $output ? $rows : array_map( fn( $row ) => (object) $row, $rows );
        }
        if ( preg_match( '/SHOW INDEX FROM ["`]?([^"`\s]+)/', $sql, $m ) ) {
            if ( array_key_exists( $m[1], $this->index_overrides ) ) return $this->index_overrides[$m[1]];
            $result = [];
            foreach ( $this->pdo->query( 'PRAGMA table_info(' . $m[1] . ')' )->fetchAll( PDO::FETCH_ASSOC ) as $column ) {
                if ( $column['pk'] ) $result[] = [ 'Key_name' => 'PRIMARY', 'Non_unique' => 0, 'Seq_in_index' => (int) $column['pk'], 'Column_name' => $column['name'] ];
            }
            foreach ( $this->pdo->query( 'PRAGMA index_list(' . $m[1] . ')' )->fetchAll( PDO::FETCH_ASSOC ) as $index ) {
                foreach ( $this->pdo->query( 'PRAGMA index_info(' . $index['name'] . ')' )->fetchAll( PDO::FETCH_ASSOC ) as $column ) $result[] = [ 'Key_name' => $index['name'], 'Non_unique' => $index['unique'] ? 0 : 1, 'Seq_in_index' => $column['seqno'] + 1, 'Column_name' => $column['name'] ];
            }
            return ARRAY_A === $output ? $result : array_map( fn( $r ) => (object) $r, $result );
        }
        if ( preg_match( '/SHOW COLUMNS FROM ["`]?([^"`\s]+)/', $sql, $m ) ) return array_map( fn( $r ) => (object) [ 'Field' => $r['name'] ], $this->pdo->query( 'PRAGMA table_info(' . $m[1] . ')' )->fetchAll( PDO::FETCH_ASSOC ) );
        try { return $this->pdo->query( preg_replace( '/\s+FOR UPDATE\b/i', '', $sql ) )->fetchAll( ARRAY_A === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ ); } catch ( Throwable $e ) { $this->last_error = $e->getMessage(); return null; }
    }
    public function get_row( $sql, $output = OBJECT ) { $rows = $this->get_results( $sql, $output ); return $rows[0] ?? null; }
    public function get_var( $sql ) {
        if ( 'SELECT @@session.autocommit' === $sql ) { $this->last_error = ''; $this->statements[] = $sql; return $this->autocommit; }
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) return $this->pdo->query( "SELECT name FROM sqlite_master WHERE type='table' AND name=" . $this->pdo->quote( stripslashes( $m[1] ) ) )->fetchColumn() ?: null;
        if ( str_contains( $sql, 'GET_LOCK(' ) || str_contains( $sql, 'RELEASE_LOCK(' ) ) return 1;
        $row = $this->get_row( $sql, ARRAY_A ); return $row ? array_values( $row )[0] : null;
    }
    public function get_col( $sql, $column = 0 ) { return array_map( fn( $r ) => array_values( (array) $r )[$column], $this->get_results( $sql ) ?? [] ); }
    public function schema( $sql ) {
        preg_match( '/CREATE TABLE\s+(\S+)\s*\((.*)\)\s*[^)]*;\s*$/s', $sql, $m );
        if ( ! $m ) throw new RuntimeException( 'Fixture schema parse failed.' );
        $lines = preg_split( '/\n/', $m[2] );
        $definitions = [];
        $uniques = [];
        foreach ( $lines as $line ) {
            $line = rtrim( trim( $line ), ',' );
            if ( '' === $line ) continue;
            if ( preg_match( '/^UNIQUE KEY\s+\S+\s*\((.*)\)$/', $line, $u ) ) { $uniques[] = 'UNIQUE (' . $u[1] . ')'; continue; }
            if ( preg_match( '/^(?:KEY|PRIMARY KEY)/', $line ) ) continue;
            if ( str_contains( $line, 'AUTO_INCREMENT' ) ) { $line = strtok( $line, ' ' ) . ' INTEGER PRIMARY KEY AUTOINCREMENT'; }
            else $line = str_replace( [ ' unsigned', ' ON UPDATE CURRENT_TIMESTAMP' ], '', $line );
            $definitions[] = $line;
        }
        $this->pdo->exec( 'CREATE TABLE IF NOT EXISTS ' . $m[1] . ' (' . implode( ',', array_merge( $definitions, $uniques ) ) . ')' );
    }
    public function count( $table ) { return (int) $this->pdo->query( 'SELECT COUNT(*) FROM wp_' . $table )->fetchColumn(); }
}

require_once __DIR__ . '/../../wp-content/plugins/iarf-network/inc/services/class-meeting-draft-publication-service.php';
require_once __DIR__ . '/../../wp-content/plugins/iarf-network/inc/services/class-polls-service.php';

function fixture_world() {
    $GLOBALS['fixture_actor'] = 11;
    $GLOBALS['fixture_managers'] = [ 42 => [ 11, 12 ], 43 => [ 11 ] ];
    // The site's answer on who may open group documents is already decided: members only.
    $GLOBALS['fixture_options'] = [ 'iarf_docs_open_to' => 'members' ];
    $GLOBALS['fixture_group_meta'] = [];
    $GLOBALS['fixture_effects'] = $GLOBALS['fixture_queue'] = $GLOBALS['fixture_provider_calls'] = [];
    $GLOBALS['fixture_provider_failure'] = '';
    $GLOBALS['fixture_drive_active'] = true;
    $GLOBALS['fixture_drive_constructors'] = 0;
    $GLOBALS['wpdb'] = new Meeting_Draft_Backend_DB();
    IARF_Meeting_Draft_Store::install_schema();
    IARF_Request_Idempotency_Store::install_schema();
    IARF_Meeting_Creation_Operation_Store::install_schema();
    $core = file_get_contents( __DIR__ . '/../../wp-content/plugins/iarf-network/inc/meetings-core.php' );
    foreach ( [ 'meetings' => 'iarf_group_meetings', 'artifacts' => 'iarf_group_meeting_artifacts', 'participants' => 'iarf_group_meeting_participants', 'types' => 'iarf_group_meeting_types' ] as $name => $table ) {
        preg_match( '/\$sql_' . $name . ' = "(.*?)";/s', $core, $match );
        dbDelta( str_replace( [ '$' . $name, '$charset_collate' ], [ 'wp_' . $table, '' ], $match[1] ) );
    }
    dbDelta( 'CREATE TABLE wp_iarf_polls (
        poll_id bigint(20) NOT NULL AUTO_INCREMENT,
        title text,
        description text,
        poll_options text,
        settings text,
        bp_group_id bigint(20),
        meeting_id bigint(20),
        timezone text,
        slug text,
        token text,
        status text,
        created_by bigint(20),
        created_at text,
        updated_at text,
        PRIMARY KEY (poll_id)
    );' );
    return $GLOBALS['wpdb'];
}
function fixture_assert( $condition, $message ) { $GLOBALS['fixture_assertions'] = ( $GLOBALS['fixture_assertions'] ?? 0 ) + 1; if ( ! $condition ) throw new RuntimeException( $message . ( is_string( $condition ) ? $condition : '' ) ); }
function fixture_ok( $result ) { if ( is_wp_error( $result ) ) throw new RuntimeException( $result->get_error_code() . ': ' . $result->get_error_message() . ' ' . json_encode( $result->get_error_data() ) ); return $result; }
function fixture_ready_payload( array $extra = [] ) { return array_replace( [ 'title' => 'Fixture meeting', 'start_at' => '2099-01-15T10:00:00Z', 'schedule_mode' => 'date', 'timezone' => 'UTC', 'storage_provider' => 'local', 'publish_activity' => false ], $extra ); }
function fixture_publish( array $extra = [] ) {
    $draft = fixture_ok( ( new IARF_Meeting_Draft_Service() )->create( 42, fixture_ready_payload( $extra ) ) );
    $publisher = new IARF_Meeting_Draft_Publication_Service();
    $preview = fixture_ok( $publisher->preview( 42, $draft['id'], 1 ) );
    fixture_assert( $preview['ready'], 'Fixture must be ready: ' . json_encode( $preview['errors'] ) );
    $params = [ 'expected_revision' => 1, 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'fixture-publish-key-0001' ];
    $receipt = fixture_ok( $publisher->publish( 42, $draft['id'], $params ) );
    return [ $draft, $publisher, $params, $receipt ];
}
