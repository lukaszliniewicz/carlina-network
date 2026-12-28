<?php
/**
 * Disposable world for the group contacts tests: the real schema and the real
 * SQL on an in-memory SQLite database, with a small stand-in for WordPress and
 * BuddyPress around them.
 *
 * The adapter is strict where MariaDB is strict, so mistakes fail here and not
 * on a server: a boolean in an insert or update, a broken statement and an
 * unknown column all throw. Values come back as strings, as wpdb returns them.
 * Text columns compare without case, like the site's collation (ASCII only).
 */
if ( PHP_SAPI !== 'cli' ) exit( 1 );

define( 'ABSPATH', __DIR__ . '/wp/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'AUTH_KEY', 'fixture-auth-key-not-a-secret' );

final class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

final class WP_REST_Server {
    public const READABLE = 'GET';
    public const CREATABLE = 'POST';
    public const EDITABLE = 'POST, PUT, PATCH';
    public const DELETABLE = 'DELETE';
}

final class WP_REST_Request implements ArrayAccess {
    private $method;
    private $route;
    private $params = [];
    private $json = null;
    private $url = [];
    private $headers = [];
    public function __construct( $method = 'GET', $route = '' ) {
        $this->method = strtoupper( $method );
        $this->route = $route;
    }
    public function get_method() { return $this->method; }
    public function get_route() { return $this->route; }
    public function set_param( $key, $value ) { $this->params[ $key ] = $value; }
    /** As WordPress reads it: the body and the query first, then the route's own segments. */
    public function get_param( $key ) { return $this->params[ $key ] ?? $this->url[ $key ] ?? null; }
    public function has_param( $key ) { return array_key_exists( $key, $this->params ); }
    public function get_params() { return $this->params; }
    /** Sets the JSON body and merges it into the parameters, as WordPress does. */
    public function set_json( array $body ) { $this->json = $body; $this->params = $body + $this->params; }
    public function get_json_params() { return $this->json; }
    /** The route's segments, which the router sets once it has matched the path. */
    public function set_url_params( array $params ) { $this->url = $params; }
    public function get_url_params() { return $this->url; }
    public function set_header( $name, $value ) { $this->headers[ strtolower( $name ) ] = $value; }
    public function get_header( $name ) { return $this->headers[ strtolower( $name ) ] ?? null; }
    public function offsetExists( $offset ): bool { return null !== $this->get_param( $offset ); }
    public function offsetGet( $offset ): mixed { return $this->get_param( $offset ); }
    public function offsetSet( $offset, $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->params[ $offset ] ); }
}

final class WP_REST_Response {
    private $data;
    private $status;
    private $headers = [];
    public function __construct( $data = null, $status = 200 ) {
        $this->data = $data;
        $this->status = $status;
    }
    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
    public function set_status( $status ) { $this->status = $status; }
    public function header( $name, $value ) { $this->headers[ $name ] = $value; }
    public function get_headers() { return $this->headers; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value instanceof WP_Error || $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function register_rest_route( $namespace, $route, $args = [] ) { $GLOBALS['fixture_routes'][] = [ 'namespace' => $namespace, 'route' => $route, 'args' => $args ]; return true; }
function rest_get_authenticated_app_password() { return $GLOBALS['fixture_app_password'] ?? null; }

/**
 * A request as the router builds it: the named segments of the registered
 * path are URL parameters, every other value is a query parameter, and the
 * body is JSON.
 */
function rest_request_for( string $method, string $route, array $values, array $body = [] ): WP_REST_Request {
    preg_match_all( '/\(\?P<([a-z_]+)>/', $route, $names );
    $request = new WP_REST_Request( $method, $route );
    $request->set_url_params( array_intersect_key( $values, array_flip( $names[1] ) ) );
    foreach ( array_diff_key( $values, array_flip( $names[1] ) ) as $key => $value ) $request->set_param( $key, $value );
    if ( $body ) $request->set_json( $body );
    return $request;
}

/** The route pattern the controllers registered for a handler and a method. */
function registered_route( string $handler, string $method ): string {
    foreach ( $GLOBALS['fixture_routes'] as $registered ) {
        foreach ( $registered['args'] as $endpoint ) {
            if ( is_array( $endpoint ) && ( $endpoint['callback'][1] ?? null ) === $handler && $method === ( $endpoint['methods'] ?? null ) ) return $registered['route'];
        }
    }
    throw new RuntimeException( "No route {$method} for {$handler}" );
}

function __( $text, $domain = 'default' ) { return isset( $GLOBALS['contacts_translate'] ) ? (string) $GLOBALS['contacts_translate']( (string) $text ) : $text; }
function _x( $text, $context, $domain = 'default' ) { return $text; }
function _n( $single, $plural, $number, $domain = 'default' ) { return 1 === (int) $number ? $single : $plural; }
function esc_html__( $text, $domain = 'default' ) { return $text; }

function absint( $value ) { return abs( (int) $value ); }
function wp_unslash( $value ) { return $value; }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( str_replace( "\r\n", "\n", (string) $value ) ) ); }
function wp_check_invalid_utf8( $text, $strip = false ) { $text = (string) $text; return preg_match( '//u', $text ) ? $text : ( $strip ? (string) iconv( 'UTF-8', 'UTF-8//IGNORE', $text ) : '' ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false ); }
function sanitize_email( $value ) { $value = trim( (string) $value ); return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : ''; }
function is_email( $value ) { return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ) ? $value : false; }
function esc_url_raw( $value ) { return preg_match( '~^https?://[^\s<>"]+$~i', (string) $value ) ? (string) $value : ''; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_generate_uuid4() { static $next = 1; return sprintf( '00000000-0000-4000-8000-%012d', $next++ ); }
function wp_generate_password( $length = 12, ...$rest ) { return substr( hash( 'sha256', wp_generate_uuid4() ), 0, $length ); }
function current_time( $type, $gmt = 0 ) { return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time(); }
function home_url( $path = '' ) { return 'https://example.invalid' . $path; }

function get_option( $key, $default = false ) { return $GLOBALS['fixture_options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['fixture_options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['fixture_options'][ $key ] ); return true; }

function groups_get_groupmeta( $group_id, $key = '', $single = true ) { return $GLOBALS['fixture_group_meta'][ (int) $group_id ][ $key ] ?? ''; }
// Group meta is read from the array; the table copy is for code that counts it in SQL.
function groups_update_groupmeta( $group_id, $key, $value ) {
    $GLOBALS['fixture_group_meta'][ (int) $group_id ][ $key ] = $value;
    $GLOBALS['wpdb']->delete( 'wp_bp_groups_groupmeta', [ 'group_id' => (int) $group_id, 'meta_key' => $key ] );
    $GLOBALS['wpdb']->insert( 'wp_bp_groups_groupmeta', [ 'group_id' => (int) $group_id, 'meta_key' => $key, 'meta_value' => (string) $value ] );
    return true;
}
function groups_delete_groupmeta( $group_id, $key = false ) {
    if ( false === $key ) {
        unset( $GLOBALS['fixture_group_meta'][ (int) $group_id ] );
        $GLOBALS['wpdb']->delete( 'wp_bp_groups_groupmeta', [ 'group_id' => (int) $group_id ] );
    } else {
        unset( $GLOBALS['fixture_group_meta'][ (int) $group_id ][ $key ] );
        $GLOBALS['wpdb']->delete( 'wp_bp_groups_groupmeta', [ 'group_id' => (int) $group_id, 'meta_key' => $key ] );
    }
    return true;
}
function groups_get_group( $group ) {
    $id = (int) ( is_array( $group ) ? ( $group['group_id'] ?? 0 ) : $group );
    return isset( $GLOBALS['fixture_groups'][ $id ] ) ? (object) $GLOBALS['fixture_groups'][ $id ] : (object) [ 'id' => 0 ];
}
function buddypress() { return (object) [ 'groups' => (object) [ 'table_name_members' => 'wp_bp_groups_members', 'table_name_groupmeta' => 'wp_bp_groups_groupmeta' ] ]; }
function iarf_group_hierarchy_grants_table() { return 'wp_iarf_group_membership_grants'; }

/**
 * WordPress reads the accounts it has not read yet in one query and keeps
 * them for the request; get_userdata() reads an unread one alone. The
 * fixture counts those reads in fixture_user_reads.
 */
function cache_users( $user_ids ) {
    $unread = array_diff( array_map( 'intval', (array) $user_ids ), array_keys( $GLOBALS['fixture_user_cache'] ?? [] ) );
    if ( ! $unread ) return;
    $GLOBALS['fixture_user_reads'] = ( $GLOBALS['fixture_user_reads'] ?? 0 ) + 1;
    foreach ( $unread as $id ) $GLOBALS['fixture_user_cache'][ $id ] = true;
}
function get_userdata( $user_id ) {
    if ( ! isset( $GLOBALS['fixture_user_cache'][ (int) $user_id ] ) ) {
        $GLOBALS['fixture_user_reads'] = ( $GLOBALS['fixture_user_reads'] ?? 0 ) + 1;
        $GLOBALS['fixture_user_cache'][ (int) $user_id ] = true;
    }
    $user = $GLOBALS['fixture_users'][ (int) $user_id ] ?? null;
    if ( ! $user ) return false;
    return (object) [
        'ID'           => (int) $user_id,
        'display_name' => $user['display_name'],
        'user_email'   => $user['user_email'],
        'allcaps'      => array_fill_keys( $user['caps'], true ),
    ];
}
function iarf_user_is_approved( $user_id ) {
    return 'approved' === ( $GLOBALS['fixture_users'][ (int) $user_id ]['approval'] ?? '' );
}
function get_user_by( $field, $value ) {
    if ( 'id' === strtolower( $field ) ) return get_userdata( (int) $value );
    if ( 'email' !== $field ) return false;
    foreach ( $GLOBALS['fixture_users'] as $id => $user ) {
        if ( '' !== $user['user_email'] && 0 === strcasecmp( $user['user_email'], (string) $value ) ) return get_userdata( $id );
    }
    return false;
}
function user_can( $user, $capability ) {
    $user = is_object( $user ) ? $user : get_userdata( (int) $user );
    return is_object( $user ) && ! empty( $user->allcaps[ $capability ] );
}
function get_current_user_id() { return (int) ( $GLOBALS['fixture_actor'] ?? 0 ); }
function wp_set_current_user( $user_id ) { $GLOBALS['fixture_actor'] = (int) $user_id; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function current_user_can( $capability ) { return user_can( get_current_user_id(), $capability ); }
function bp_core_get_user_displayname( $user_id ) { return $GLOBALS['fixture_users'][ (int) $user_id ]['display_name'] ?? ''; }

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['fixture_hooks'][ $hook ][ (int) $priority ][] = [ $callback, (int) $accepted_args ]; return true; }
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { return add_filter( $hook, $callback, $priority, $accepted_args ); }
function has_action( $hook, $callback = false ) { return ! empty( $GLOBALS['fixture_hooks'][ $hook ] ); }
function has_filter( $hook, $callback = false ) { return has_action( $hook, $callback ); }
function apply_filters( $hook, $value, ...$args ) {
    $callbacks = $GLOBALS['fixture_hooks'][ $hook ] ?? [];
    ksort( $callbacks );
    foreach ( $callbacks as $entries ) {
        foreach ( $entries as [ $callback, $accepted ] ) {
            $value = $callback( ...array_slice( array_merge( [ $value ], $args ), 0, max( 1, $accepted ) ) );
        }
    }
    return $value;
}
function do_action( $hook, ...$args ) {
    $GLOBALS['fixture_actions'][] = $hook;
    $callbacks = $GLOBALS['fixture_hooks'][ $hook ] ?? [];
    ksort( $callbacks );
    foreach ( $callbacks as $entries ) {
        foreach ( $entries as [ $callback, $accepted ] ) {
            $callback( ...array_slice( $args, 0, $accepted ) );
        }
    }
}
function did_action( $hook ) { return count( array_keys( $GLOBALS['fixture_actions'] ?? [], $hook, true ) ); }
function wp_next_scheduled( $hook, $args = [] ) { return $GLOBALS['fixture_schedule'][ $hook ] ?? false; }
function wp_schedule_event( $timestamp, $recurrence, $hook, $args = [] ) { $GLOBALS['fixture_schedule'][ $hook ] = $timestamp; return true; }
// fixture_schedule holds the next run of each hook; fixture_queued lists every single run still pending, so a test can count them.
function wp_schedule_single_event( $timestamp, $hook, $args = [] ) { $GLOBALS['fixture_schedule'][ $hook ] = $timestamp; $GLOBALS['fixture_queued'][ $hook ][] = $timestamp; return true; }
function wp_clear_scheduled_hook( $hook, $args = [] ) { unset( $GLOBALS['fixture_schedule'][ $hook ], $GLOBALS['fixture_queued'][ $hook ] ); return 0; }

/** Whether the next run of the reconcile's cron job is set $seconds from now, to within two seconds. */
function contacts_cron_run_in( int $seconds ): bool {
    $at = $GLOBALS['fixture_schedule'][ IARF_Group_Contacts_Reconcile::CRON_HOOK ] ?? null;
    return null !== $at && abs( $at - ( time() + $seconds ) ) <= 2;
}
function dbDelta( $sql ) { $GLOBALS['wpdb']->schema( $sql ); return []; }

final class Group_Contacts_Fixture_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $insert_id = 0;
    public $rows_affected = 0;
    /** @var string[] Every statement run, for tests that assert what was or was not queried. */
    public array $statements = [];
    /** Make the next statement containing this text fail, as a lost connection would. */
    public ?string $fail_sql = null;
    /** Make the next dbDelta call for a table whose name contains this text do nothing, as a failed ALTER would. */
    public ?string $fail_schema = null;
    /** Advisory locks this connection holds (GET_LOCK), and those another connection holds. */
    public array $locks = [];
    public array $foreign_locks = [];
    /** Run once when GET_LOCK is next asked, before it answers: what another request does meanwhile. */
    public ?Closure $while_locking = null;
    /** What SELECT @@in_transaction answers instead of the truth; false makes it fail, as on a server without it. */
    public $in_transaction = null;
    public PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE           => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_STRINGIFY_FETCHES => true,
        ] );
    }

    public function get_charset_collate() { return ''; }
    /** The provider reads @@in_transaction only on MariaDB, so this fixture is a MariaDB server; MySQL has its own test. */
    public function db_server_info() { return '10.11.8-MariaDB-0ubuntu0.24.04.1'; }
    public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
    public function suppress_errors( $suppress = true ) { return false; }

    public function prepare( $sql, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        $prepared = preg_replace_callback( '/%(%|[idsf])/', function ( $match ) use ( &$index, $args ) {
            if ( '%' === $match[1] ) return '%';
            if ( ! array_key_exists( $index, $args ) ) throw new LogicException( 'prepare(): fewer values than placeholders.' );
            $value = $args[ $index++ ];
            if ( is_array( $value ) || is_object( $value ) ) throw new LogicException( 'prepare(): a value must be scalar.' );
            // The real wpdb writes a null as 0 (%d) or an empty string (%s), never as NULL.
            if ( null === $value ) throw new LogicException( 'prepare(): a null value would be written as 0 or an empty string; write NULL in the SQL.' );
            if ( 'i' === $match[1] ) return '"' . str_replace( '"', '""', (string) $value ) . '"';
            if ( 'd' === $match[1] ) return (string) (int) $value;
            if ( 'f' === $match[1] ) return (string) (float) $value;
            return $this->pdo->quote( (string) $value );
        }, $sql );
        // The real wpdb only warns about a surplus value and then binds the wrong ones silently.
        if ( count( $args ) !== $index ) throw new LogicException( 'prepare(): more values than placeholders.' );
        return $prepared;
    }

    public function query( $sql ) {
        $this->statements[] = $sql;
        $this->last_error = '';
        $this->rows_affected = 0;
        if ( null !== $this->fail_sql && str_contains( $sql, $this->fail_sql ) ) {
            $this->last_error = 'fixture failure';
            $this->fail_sql = null;
            return false;
        }
        $statement = trim( $sql );
        if ( 'START TRANSACTION' === $statement ) return $this->pdo->beginTransaction() ? 0 : false;
        if ( 'COMMIT' === $statement ) return $this->pdo->commit() ? 0 : false;
        if ( 'ROLLBACK' === $statement ) return ! $this->pdo->inTransaction() || $this->pdo->rollBack() ? 0 : false;
        $statement = preg_replace( '/^INSERT\s+IGNORE\s+INTO/i', 'INSERT OR IGNORE INTO', $statement );
        try {
            $this->rows_affected = (int) $this->pdo->exec( $statement );
        } catch ( PDOException $failure ) {
            // A unique key refusing a row is ordinary; anything else is a defect in the SQL.
            if ( str_contains( $failure->getMessage(), 'constraint failed' ) ) {
                $this->last_error = $failure->getMessage();
                return false;
            }
            throw new RuntimeException( $failure->getMessage() . "\n" . $sql );
        }
        if ( preg_match( '/^INSERT/i', $statement ) ) $this->insert_id = (int) $this->pdo->lastInsertId();
        return $this->rows_affected;
    }

    public function insert( $table, $data, $format = null ) {
        $values = [];
        foreach ( $data as $column => $value ) $values[] = $this->literal( $column, $value );
        return $this->query( 'INSERT INTO ' . $table . ' (' . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', $values ) . ')' );
    }

    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        $set = [];
        foreach ( $data as $column => $value ) $set[] = $column . ' = ' . $this->literal( $column, $value );
        return $this->query( 'UPDATE ' . $table . ' SET ' . implode( ', ', $set ) . ' WHERE ' . $this->conditions( $where ) );
    }

    public function delete( $table, $where, $where_format = null ) {
        return $this->query( 'DELETE FROM ' . $table . ' WHERE ' . $this->conditions( $where ) );
    }

    public function get_results( $sql, $output = OBJECT ) {
        $this->statements[] = $sql;
        $this->last_error = '';
        if ( null !== $this->fail_sql && str_contains( $sql, $this->fail_sql ) ) {
            // wpdb answers an empty list after a failed read, whatever the output type.
            $this->last_error = 'fixture failure';
            $this->fail_sql = null;
            return [];
        }
        // SHOW COLUMNS as MariaDB answers it, from the column as declared.
        if ( preg_match( '/^SHOW COLUMNS FROM "([^"]+)" LIKE \'([^\']+)\'$/', trim( $sql ), $match ) ) {
            $rows = [];
            foreach ( $this->pdo->query( 'PRAGMA table_info(' . $this->pdo->quote( $match[1] ) . ')' )->fetchAll( PDO::FETCH_ASSOC ) as $column ) {
                if ( $column['name'] !== $match[2] ) continue;
                $rows[] = [ 'Field' => (string) $column['name'], 'Type' => strtolower( (string) $column['type'] ), 'Null' => $column['notnull'] ? 'NO' : 'YES', 'Key' => '', 'Default' => $column['dflt_value'], 'Extra' => '' ];
            }
            return ARRAY_A === $output ? $rows : array_map( static fn( $row ) => (object) $row, $rows );
        }
        try {
            $rows = $this->pdo->query( preg_replace( '/\s+FOR UPDATE\b/i', '', $sql ) )->fetchAll( PDO::FETCH_ASSOC );
        } catch ( PDOException $failure ) {
            throw new RuntimeException( $failure->getMessage() . "\n" . $sql );
        }
        return ARRAY_A === $output ? $rows : array_map( static fn( $row ) => (object) $row, $rows );
    }

    public function get_row( $sql, $output = OBJECT ) {
        $rows = $this->get_results( $sql, $output );
        return $rows[0] ?? null;
    }

    public function get_var( $sql ) {
        // MariaDB's advisory locks and transaction flag, for one connection.
        if ( preg_match( "/^SELECT GET_LOCK\('([^']+)', (\d+)\)$/", trim( $sql ), $match ) ) {
            $this->statements[] = $sql;
            if ( null !== $this->while_locking ) {
                $meanwhile = $this->while_locking;
                $this->while_locking = null;
                $meanwhile( $match[1] );
            }
            if ( isset( $this->foreign_locks[ $match[1] ] ) ) return '0';
            $this->locks[ $match[1] ] = true;
            return '1';
        }
        if ( preg_match( "/^SELECT RELEASE_LOCK\('([^']+)'\)$/", trim( $sql ), $match ) ) {
            $this->statements[] = $sql;
            $held = isset( $this->locks[ $match[1] ] );
            unset( $this->locks[ $match[1] ] );
            return $held ? '1' : '0';
        }
        if ( 'SELECT @@in_transaction' === trim( $sql ) ) {
            $this->statements[] = $sql;
            $this->last_error = '';
            if ( false === $this->in_transaction ) {
                $this->last_error = 'Unknown system variable';
                return null;
            }
            return null !== $this->in_transaction ? (string) $this->in_transaction : ( $this->pdo->inTransaction() ? '1' : '0' );
        }
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", trim( $sql ), $match ) ) {
            $name = $this->pdo->query( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . $this->pdo->quote( stripslashes( $match[1] ) ) )->fetchColumn();
            return false === $name ? null : $name;
        }
        if ( preg_match( '/^SHOW COLUMNS FROM "([^"]+)" LIKE \'([^\']+)\'$/', trim( $sql ), $match ) ) {
            return in_array( $match[2], $this->columns( $match[1] ), true ) ? $match[2] : null;
        }
        $row = $this->get_row( $sql, ARRAY_A );
        return $row ? array_values( $row )[0] : null;
    }

    public function get_col( $sql, $column = 0 ) {
        return array_map( static fn( $row ) => array_values( $row )[ $column ], $this->get_results( $sql, ARRAY_A ) ?? [] );
    }

    /** @return string[] The columns a table has now; none when it does not exist. */
    public function columns( string $table ): array {
        return array_map( static fn( $row ) => (string) $row['name'], $this->pdo->query( 'PRAGMA table_info(' . $this->pdo->quote( $table ) . ')' )->fetchAll( PDO::FETCH_ASSOC ) );
    }

    /**
     * What dbDelta would do with a CREATE TABLE statement, near enough for
     * SQLite: create a missing table, add the columns an existing one lacks,
     * or rebuild it with its rows when a column's type changed (a widened
     * varchar), which SQLite cannot alter in place.
     */
    public function schema( $sql ) {
        if ( ! preg_match( '/CREATE TABLE\s+(\S+)\s*\((.*)\)\s*[^)]*;\s*$/s', $sql, $match ) ) {
            throw new RuntimeException( 'Fixture schema parse failed.' );
        }
        $columns = $uniques = [];
        foreach ( preg_split( '/\n/', $match[2] ) as $line ) {
            $line = rtrim( trim( $line ), ',' );
            if ( '' === $line ) continue;
            if ( preg_match( '/^UNIQUE KEY\s+\S+\s*\((.*)\)$/', $line, $unique ) ) {
                $uniques[] = 'UNIQUE (' . preg_replace( '/\(\d+\)/', '', $unique[1] ) . ')';
                continue;
            }
            if ( preg_match( '/^(?:KEY|PRIMARY KEY)\b/', $line ) ) continue;
            if ( str_contains( $line, 'AUTO_INCREMENT' ) ) {
                $columns[] = strtok( $line, ' ' ) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
                continue;
            }
            $line = str_replace( ' unsigned', '', $line );
            if ( preg_match( '/^\S+\s+(?:varchar|char|text|longtext|mediumtext)\b/i', $line ) ) $line .= ' COLLATE NOCASE';
            $columns[] = $line;
        }
        if ( null !== $this->fail_schema && str_contains( $match[1], $this->fail_schema ) ) {
            $this->fail_schema = null;
            return;
        }
        $existing = $this->columns( $match[1] );
        if ( ! $existing ) {
            $this->pdo->exec( 'CREATE TABLE ' . $match[1] . ' (' . implode( ',', array_merge( $columns, $uniques ) ) . ')' );
            return;
        }
        $types = [];
        foreach ( $this->pdo->query( 'PRAGMA table_info(' . $this->pdo->quote( $match[1] ) . ')' )->fetchAll( PDO::FETCH_ASSOC ) as $column ) {
            $types[ $column['name'] ] = strtolower( (string) $column['type'] );
        }
        foreach ( $columns as $column ) {
            $parts = preg_split( '/\s+/', $column );
            $name = trim( (string) $parts[0], '`' );
            if ( isset( $types[ $name ] ) && strtolower( (string) ( $parts[1] ?? '' ) ) !== $types[ $name ] ) {
                $kept = implode( ',', array_map( static fn( $kept_name ) => '"' . $kept_name . '"', array_values( array_intersect( array_keys( $types ), array_map( static fn( $definition ) => trim( (string) strtok( $definition, ' ' ), '`' ), $columns ) ) ) ) );
                $this->pdo->exec( 'ALTER TABLE ' . $match[1] . ' RENAME TO ' . $match[1] . '__fixture_old' );
                $this->pdo->exec( 'CREATE TABLE ' . $match[1] . ' (' . implode( ',', array_merge( $columns, $uniques ) ) . ')' );
                $this->pdo->exec( 'INSERT INTO ' . $match[1] . ' (' . $kept . ') SELECT ' . $kept . ' FROM ' . $match[1] . '__fixture_old' );
                $this->pdo->exec( 'DROP TABLE ' . $match[1] . '__fixture_old' );
                return;
            }
        }
        foreach ( $columns as $column ) {
            if ( ! in_array( trim( (string) strtok( $column, ' ' ), '`' ), $existing, true ) ) {
                $this->pdo->exec( 'ALTER TABLE ' . $match[1] . ' ADD COLUMN ' . $column );
            }
        }
    }

    public function count( string $table, string $where = '1 = 1' ): int {
        return (int) $this->pdo->query( 'SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $where )->fetchColumn();
    }

    private function literal( string $column, $value ): string {
        if ( null === $value ) return 'NULL';
        if ( is_bool( $value ) ) throw new LogicException( "Boolean given for {$column}: wpdb would send an empty string, which MariaDB refuses for a number." );
        if ( is_array( $value ) || is_object( $value ) ) throw new LogicException( "Non-scalar value given for {$column}." );
        if ( is_int( $value ) || is_float( $value ) ) return (string) $value;
        return $this->pdo->quote( $value );
    }

    private function conditions( array $where ): string {
        if ( ! $where ) throw new LogicException( 'A write without a WHERE clause.' );
        $parts = [];
        foreach ( $where as $column => $value ) {
            $parts[] = null === $value ? $column . ' IS NULL' : $column . ' = ' . $this->literal( $column, $value );
        }
        return implode( ' AND ', $parts );
    }
}

$contacts_plugin = __DIR__ . '/../../wp-content/plugins/iarf-network/inc';
foreach ( [ 'schema', 'settings', 'request-origin', 'store', 'policy', 'suppression' ] as $contacts_file ) {
    require_once $contacts_plugin . '/contacts/class-group-contacts-' . $contacts_file . '.php';
}
// The provider contract shares one file, which the plugin loads by name.
require_once $contacts_plugin . '/contacts/class-group-contacts-provider.php';
// Any other contacts class loads when first named, as the plugin's autoloader loads it.
spl_autoload_register( static function ( string $class ) use ( $contacts_plugin ): void {
    if ( 0 !== strpos( $class, 'IARF_Group_Contacts_' ) ) return;
    $file = 'class-' . strtolower( str_replace( '_', '-', substr( $class, 5 ) ) ) . '.php';
    foreach ( [ '/contacts/', '/api/' ] as $directory ) {
        if ( is_file( $contacts_plugin . $directory . $file ) ) {
            require_once $contacts_plugin . $directory . $file;
            return;
        }
    }
} );

/** A fresh site: the feature offered, no groups, no people, empty tables. */
function contacts_world(): Group_Contacts_Fixture_DB {
    $GLOBALS['fixture_actor'] = 0;
    $GLOBALS['fixture_app_password'] = null;
    $GLOBALS['fixture_options'] = [ IARF_Group_Contacts_Settings::SITE_OPTION => '1' ];
    $GLOBALS['fixture_group_meta'] = $GLOBALS['fixture_groups'] = $GLOBALS['fixture_users'] = $GLOBALS['fixture_user_cache'] = [];
    $GLOBALS['fixture_user_reads'] = 0;
    $GLOBALS['fixture_hooks'] = $GLOBALS['fixture_actions'] = $GLOBALS['fixture_schedule'] = $GLOBALS['fixture_routes'] = $GLOBALS['fixture_queued'] = [];
    IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::APP );
    IARF_Group_Contacts_Settings::forget();

    $db = $GLOBALS['wpdb'] = new Group_Contacts_Fixture_DB();
    $db->pdo->exec( 'CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0, is_mod INTEGER NOT NULL DEFAULT 0, is_confirmed INTEGER NOT NULL DEFAULT 0, is_banned INTEGER NOT NULL DEFAULT 0, inviter_id INTEGER NOT NULL DEFAULT 0, invite_sent INTEGER NOT NULL DEFAULT 0)' );
    $db->pdo->exec( 'CREATE TABLE wp_bp_groups_groupmeta (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL, meta_key TEXT, meta_value TEXT)' );
    $db->pdo->exec( 'CREATE TABLE wp_iarf_group_membership_grants (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, source_type TEXT NOT NULL, source_group_id INTEGER NOT NULL DEFAULT 0)' );
    IARF_Group_Contacts_Schema::maybe_install();
    if ( class_exists( 'IARF_Request_Idempotency_Store', false ) ) IARF_Request_Idempotency_Store::install_schema();
    return $db;
}

/** A group with contacts switched on (pass 'enabled' => false to leave them off). */
function contacts_group( int $group_id, array $args = [] ): void {
    $GLOBALS['fixture_groups'][ $group_id ] = [
        'id'     => $group_id,
        'name'   => $args['name'] ?? 'Group ' . $group_id,
        'slug'   => $args['slug'] ?? 'group-' . $group_id,
        'status' => $args['status'] ?? 'private',
    ];
    if ( $args['enabled'] ?? true ) groups_update_groupmeta( $group_id, IARF_Group_Contacts_Settings::FEATURE_META, '1' );
}

/**
 * @param string[] $caps
 * @param string   $approval 'approved', 'pending' or 'suspended', as the site's approval status.
 */
function contacts_user( int $user_id, string $name = '', array $caps = [], string $email = '', string $approval = 'approved' ): int {
    $GLOBALS['fixture_users'][ $user_id ] = [
        'display_name' => '' !== $name ? $name : 'Person ' . $user_id,
        'user_email'   => $email,
        'caps'         => $caps,
        'approval'     => $approval,
    ];
    return $user_id;
}

/** A membership row. Roles: 'member', 'mod', 'admin', 'invited' (unconfirmed) or 'banned'. */
function contacts_member( int $group_id, int $user_id, string $role = 'member' ): void {
    if ( ! isset( $GLOBALS['fixture_users'][ $user_id ] ) ) contacts_user( $user_id );
    $GLOBALS['wpdb']->insert( 'wp_bp_groups_members', [
        'group_id'     => $group_id,
        'user_id'      => $user_id,
        'is_admin'     => 'admin' === $role ? 1 : 0,
        'is_mod'       => 'mod' === $role ? 1 : 0,
        'is_confirmed' => in_array( $role, [ 'invited', 'banned' ], true ) ? 0 : 1,
        'is_banned'    => 'banned' === $role ? 1 : 0,
    ] );
}

function contacts_unmember( int $group_id, int $user_id ): void {
    $GLOBALS['wpdb']->delete( 'wp_bp_groups_members', [ 'group_id' => $group_id, 'user_id' => $user_id ] );
}

/** A hierarchy grant: 'direct' for the person's own membership, 'parent' for one brought by a parent group. */
function contacts_grant( int $group_id, int $user_id, string $source_type ): void {
    $GLOBALS['wpdb']->insert( 'wp_iarf_group_membership_grants', [ 'group_id' => $group_id, 'user_id' => $user_id, 'source_type' => $source_type ] );
}

/**
 * Store a group's contacts settings and audiences directly, as the settings
 * service would after validating them.
 *
 * @param array<string,mixed>  $settings  Scalar settings to change from the defaults.
 * @param array<string,array>  $audiences 'view', 'edit', 'manage' => [ 'roles' => [], 'users' => [] ].
 */
function contacts_configure( int $group_id, array $settings = [], array $audiences = [] ): void {
    $current = IARF_Group_Contacts_Settings::get( $group_id );
    $stored_audiences = IARF_Group_Contacts_Settings::group_audiences( $group_id );
    if ( ! IARF_Group_Contacts_Settings::store( $group_id, $settings + $current, (int) $current['revision'], 0 ) ) {
        throw new LogicException( 'Fixture settings were not stored.' );
    }
    foreach ( [ 'view', 'edit', 'manage' ] as $capability ) {
        IARF_Group_Contacts_Store::replace_audience( $group_id, 'group', $group_id, $capability, $audiences[ $capability ] ?? $stored_audiences[ $capability ] );
    }
}

/** A label with its rules, inserted directly; 'rank' makes it a level. Returns its id. */
function contacts_label( int $group_id, string $name, array $rules = [] ): int {
    global $wpdb;
    $now = IARF_Group_Contacts_Store::now();
    $wpdb->insert( IARF_Group_Contacts_Schema::table( 'labels' ), [
        'group_id'             => $group_id,
        'label'                => $name,
        'rank'                 => (int) ( $rules['rank'] ?? 0 ),
        'view_restricted'      => isset( $rules['view'] ) ? 1 : 0,
        'edit_restricted'      => isset( $rules['edit'] ) ? 1 : 0,
        'kept_from_external'   => empty( $rules['kept_from_external'] ) ? 0 : 1,
        'default_person'       => empty( $rules['default_person'] ) ? 0 : 1,
        'default_organisation' => empty( $rules['default_organisation'] ) ? 0 : 1,
        'created_at'           => $now,
        'updated_at'           => $now,
    ] );
    $id = (int) $wpdb->insert_id;
    foreach ( [ 'view', 'edit' ] as $capability ) {
        if ( isset( $rules[ $capability ] ) ) IARF_Group_Contacts_Store::replace_audience( $group_id, 'label', $id, $capability, $rules[ $capability ] );
    }
    return $id;
}

/**
 * A record inserted directly, bypassing the services. Returns its id.
 *
 * @param array<string,mixed> $fields Columns to set, plus 'labels' (ids), 'view' and 'edit' (audiences that restrict it).
 */
function contacts_record( int $group_id, string $name, array $fields = [] ): int {
    global $wpdb;
    $now = IARF_Group_Contacts_Store::now();
    $labels = $fields['labels'] ?? [];
    $audiences = array_intersect_key( $fields, [ 'view' => 1, 'edit' => 1 ] );
    unset( $fields['labels'], $fields['view'], $fields['edit'] );
    $wpdb->insert( IARF_Group_Contacts_Schema::table( 'contacts' ), $fields + [
        'group_id'        => $group_id,
        'kind'            => 'person',
        'display_name'    => $name,
        'sort_name'       => $name,
        'view_restricted' => isset( $audiences['view'] ) ? 1 : 0,
        'edit_restricted' => isset( $audiences['edit'] ) ? 1 : 0,
        'created_at'      => $now,
        'updated_at'      => $now,
    ] );
    $id = (int) $wpdb->insert_id;
    foreach ( $labels as $label_id ) {
        $wpdb->insert( IARF_Group_Contacts_Schema::table( 'label_map' ), [ 'contact_id' => $id, 'label_id' => (int) $label_id ] );
    }
    foreach ( $audiences as $capability => $audience ) {
        IARF_Group_Contacts_Store::replace_audience( $group_id, 'contact', $id, $capability, $audience );
    }
    return $id;
}

/** A history entry inserted directly. Pass 'view' => audience to restrict it. Returns its id. */
function contacts_entry( int $group_id, int $contact_id, string $summary, array $fields = [] ): int {
    global $wpdb;
    $now = IARF_Group_Contacts_Store::now();
    $audience = $fields['view'] ?? null;
    unset( $fields['view'] );
    $wpdb->insert( IARF_Group_Contacts_Schema::table( 'entries' ), $fields + [
        'group_id'        => $group_id,
        'contact_id'      => $contact_id,
        'occurred_on'     => IARF_Group_Contacts_Store::today(),
        'kind'            => 'note',
        'summary'         => $summary,
        'view_restricted' => null !== $audience ? 1 : 0,
        'created_at'      => $now,
        'updated_at'      => $now,
    ] );
    $id = (int) $wpdb->insert_id;
    if ( null !== $audience ) IARF_Group_Contacts_Store::replace_audience( $group_id, 'entry', $id, 'view', $audience );
    return $id;
}

function contacts_policy( int $group_id, int $user_id, string $via = 'app' ): IARF_Group_Contacts_Policy {
    return IARF_Group_Contacts_Policy::for_user( $group_id, $user_id, $via );
}

/** Count one assertion; a failure is printed and makes the script exit 1 at the end. */
function check( $condition, string $message ): void {
    $GLOBALS['fixture_assertions'] = ( $GLOBALS['fixture_assertions'] ?? 0 ) + 1;
    if ( $condition ) return;
    $GLOBALS['fixture_failures'][] = $message;
    fwrite( STDERR, 'FAIL: ' . $message . "\n" );
}

function check_same( $expected, $actual, string $message ): void {
    check( $expected === $actual, $message . ' (expected ' . json_encode( $expected ) . ', got ' . json_encode( $actual ) . ')' );
}

function check_error( $value, string $code, string $message ): void {
    check( $value instanceof WP_Error && $code === $value->get_error_code(), $message . ' (expected error ' . $code . ', got ' . ( $value instanceof WP_Error ? $value->get_error_code() : json_encode( $value ) ) . ')' );
}

function finish( string $name ): void {
    $failures = count( $GLOBALS['fixture_failures'] ?? [] );
    $assertions = (int) ( $GLOBALS['fixture_assertions'] ?? 0 );
    if ( $failures ) {
        fwrite( STDERR, "{$name} failed ({$failures} of {$assertions} assertions)\n" );
        exit( 1 );
    }
    echo "{$name} passed ({$assertions} assertions)\n";
}
