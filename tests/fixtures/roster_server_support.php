<?php
/**
 * Stand-ins for the roster controller tests: WordPress functions and classes the
 * roster code reaches, and an in-memory $wpdb that answers the simple statements
 * those methods issue (SELECT with equality, inequality or IN predicates; INSERT,
 * UPDATE, DELETE by predicate; transaction statements).
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

final class WP_REST_Response {
    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ): void { $this->data = $data; }
    public function get_status(): int { return $this->status; }
    public function set_status( int $status ): void { $this->status = $status; }
}

class WP_REST_Controller {
    protected $namespace = '';
    protected $rest_base = '';
}

final class WP_REST_Server {
    public const READABLE = 'GET';
    public const CREATABLE = 'POST';
    public const EDITABLE = 'POST, PUT, PATCH';
    public const DELETABLE = 'DELETE';
}

/** Request double: the JSON body is read first, then the URL segments; headers are set by the test. */
final class Roster_Test_Request implements ArrayAccess {
    public function __construct(
        private array $url = [],
        private array $json = [],
        private array $headers = []
    ) {}

    public function get_params(): array { return array_merge($this->url, $this->json); }
    public function get_url_params(): array { return $this->url; }
    public function get_json_params(): array { return $this->json; }
    /** Header names match without regard to case, as WordPress's request does. */
    public function get_header( $name ) { return array_change_key_case( $this->headers, CASE_LOWER )[ strtolower( (string) $name ) ] ?? null; }

    public function get_param( $name ) {
        foreach ( [ $this->json, $this->url ] as $source ) {
            if ( array_key_exists( (string) $name, $source ) ) return $source[ (string) $name ];
        }
        return null;
    }

    public function offsetExists( $offset ): bool { return null !== $this->get_param( $offset ); }
    public function offsetGet( $offset ): mixed { return $this->get_param( $offset ); }
    public function offsetSet( $offset, $value ): void { $this->json[ (string) $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->json[ (string) $offset ] ); }
}

/**
 * In-memory tables for the roster tests. Rows are keyed by id. The statements the
 * roster code issues are read with a small parser: one table, equality, inequality,
 * or IN predicates joined by AND. Joins, functions and ordering are ignored.
 */
final class Roster_Test_WPDB {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';
    /** When true, every insert, update and delete is refused, as a failing database would. */
    public bool $refuse_writes = false;
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $tables = [ 'rosters' => [], 'items' => [] ];
    /** @var string[] */
    public array $statements = [];
    private int $next_id = 1000;

    public function prepare( $query, ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args ) {
            $value = $args[ $i++ ] ?? 0;
            return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, (string) $query );
    }

    /** @return array{0:string,1:string,2:string} table key, select list, where clause */
    private function parse_select( string $sql ): array {
        if ( ! preg_match( '/^\s*SELECT\s+(.+?)\s+FROM\s+' . preg_quote( $this->prefix, '/' ) . 'iarf_cal_(rosters|roster_items)\b(?:\s+\w+)?(?:\s+LEFT JOIN.*?)?\s*(?:WHERE\s+(.+?))?\s*(?:ORDER BY.*|LIMIT.*)?$/s', $sql, $m ) ) {
            throw new RuntimeException( 'Unsupported roster statement in test: ' . $sql );
        }
        $table = 'roster_items' === $m[2] ? 'items' : 'rosters';
        return [ $table, $m[1], $m[3] ?? '' ];
    }

    /** @return array<int, array<string, mixed>> rows that match the where clause */
    private function matching( string $table, string $where ): array {
        $rows = $this->tables[ $table ];
        if ( '' === trim( $where ) ) return array_values( $rows );
        $conditions = preg_split( '/\s+AND\s+/i', $where );
        $out = [];
        foreach ( $rows as $row ) {
            $ok = true;
            foreach ( $conditions as $condition ) {
                if ( ! preg_match( '/^(?:\w+\.)?(\w+)\s*(=|!=|<>|IN)\s*(.+)$/i', trim( $condition ), $c ) ) {
                    continue; // Joined or computed predicates are not modelled here.
                }
                $column = $c[1];
                $operator = strtoupper( $c[2] );
                $value = trim( $c[3] );
                if ( 'IN' === $operator ) {
                    $list = array_map( fn( $v ) => $this->literal( $v ), explode( ',', trim( $value, '() ' ) ) );
                    $ok = $ok && in_array( (string) ( $row[ $column ] ?? '' ), array_map( 'strval', $list ), true );
                    continue;
                }
                $expected = $this->literal( $value );
                $actual = $row[ $column ] ?? null;
                $equal = is_numeric( $expected ) && is_numeric( $actual )
                    ? (float) $actual === (float) $expected
                    : (string) $actual === (string) $expected;
                $ok = $ok && ( '=' === $operator ? $equal : ! $equal );
            }
            if ( $ok ) $out[] = $row;
        }
        return $out;
    }

    private function literal( string $token ) {
        $token = trim( $token );
        if ( preg_match( "/^'(.*)'$/s", $token, $m ) ) return stripslashes( $m[1] );
        return is_numeric( $token ) ? $token + 0 : $token;
    }

    public function get_var( $sql ) {
        $this->statements[] = (string) $sql;
        [ $table, $select, $where ] = $this->parse_select( (string) $sql );
        $rows = $this->matching( $table, $where );
        if ( ! $rows ) return null;
        $column = trim( preg_replace( '/^(?:\w+\.)?/', '', trim( explode( ',', $select )[0] ) ) );
        return $rows[0][ $column ] ?? null;
    }

    public function get_row( $sql ) {
        $this->statements[] = (string) $sql;
        [ $table, , $where ] = $this->parse_select( (string) $sql );
        $rows = $this->matching( $table, $where );
        if ( ! $rows ) return null;
        $row = (object) $rows[0];
        if ( 'items' === $table && 'parent' === ( $row->item_type ?? '' ) ) {
            $row->sessions = $this->sessions_of( (int) $row->id );
        }
        return $row;
    }

    public function get_results( $sql ) {
        $this->statements[] = (string) $sql;
        [ $table, , $where ] = $this->parse_select( (string) $sql );
        return array_map( fn( $row ) => (object) $row, $this->matching( $table, $where ) );
    }

    public function get_col( $sql ) {
        $this->statements[] = (string) $sql;
        [ $table, $select, $where ] = $this->parse_select( (string) $sql );
        $column = trim( preg_replace( '/^(?:\w+\.)?/', '', trim( explode( ',', $select )[0] ) ) );
        return array_map( fn( $row ) => $row[ $column ], $this->matching( $table, $where ) );
    }

    public function query( $sql ) {
        $this->statements[] = (string) $sql;
        $sql = trim( (string) $sql );
        if ( in_array( strtoupper( $sql ), [ 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ], true ) ) {
            return true;
        }
        if ( preg_match( '/^DELETE FROM \S+iarf_cal_roster_items WHERE id IN \(([\d,\s]+)\)$/', $sql, $m ) ) {
            $ids = array_map( 'intval', explode( ',', $m[1] ) );
            if ( $this->refuse_writes ) return false;
            foreach ( $ids as $id ) unset( $this->tables['items'][ $id ] );
            return count( $ids );
        }
        throw new RuntimeException( 'Unsupported query in test: ' . $sql );
    }

    /** As MySQL does, refuse a column the roster's tables do not have; as wpdb does, a value that is not plain. */
    private function check_columns( string $table, array $data ): void {
        static $columns = null;
        if ( null === $columns ) {
            $source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php' );
            foreach ( [ 'rosters' => 'rosters_table', 'items' => 'roster_items_table' ] as $key => $variable ) {
                if ( ! preg_match( '/CREATE TABLE \$' . $variable . ' \((.*?)PRIMARY KEY/s', $source, $m ) ) throw new RuntimeException( 'No definition of ' . $variable );
                preg_match_all( '/^\s*(\w+)\s/m', $m[1], $names );
                $columns[ $key ] = $names[1];
            }
        }
        foreach ( $data as $column => $value ) {
            if ( ! in_array( $column, $columns[ str_ends_with( $table, 'iarf_cal_rosters' ) ? 'rosters' : 'items' ], true ) || ( null !== $value && ! is_scalar( $value ) ) ) {
                throw new RuntimeException( 'Not a column with a plain value: ' . $column );
            }
        }
    }

    public function insert( $table, $data ) {
        $this->check_columns( $table, $data );
        $this->statements[] = 'INSERT ' . $table;
        if ( $this->refuse_writes ) return false;
        $key = str_ends_with( $table, 'iarf_cal_rosters' ) ? 'rosters' : 'items';
        $id = ++$this->next_id;
        $defaults = 'items' === $key
            ? [ 'parent_id' => 0, 'course_id' => 0, 'item_type' => 'single', 'edit_token' => null, 'end_date' => null, 'participants' => '[]', 'notes' => '', 'timezone' => 'UTC', 'roster_id' => 0 ]
            : [];
        $this->tables[ $key ][ $id ] = array_merge( [ 'id' => $id ], $defaults, $data, [ 'id' => $id ] );
        $this->insert_id = $id;
        return 1;
    }

    /** Updates every row whose columns all match the where clause, as MySQL does, and counts them. */
    public function update( $table, $data, $where ) {
        $this->check_columns( $table, $data );
        $this->statements[] = 'UPDATE ' . $table;
        if ( $this->refuse_writes ) return false;
        $key = str_ends_with( $table, 'iarf_cal_rosters' ) ? 'rosters' : 'items';
        $matched = 0;
        foreach ( $this->tables[ $key ] as $id => $row ) {
            foreach ( $where as $column => $value ) {
                if ( (string) ( $row[ $column ] ?? '' ) !== (string) $value ) continue 2;
            }
            $this->tables[ $key ][ $id ] = array_merge( $row, $data );
            $matched++;
        }
        return $matched;
    }

    public function delete( $table, $where ) {
        $this->statements[] = 'DELETE ' . $table;
        if ( $this->refuse_writes ) return false;
        $key = str_ends_with( $table, 'iarf_cal_rosters' ) ? 'rosters' : 'items';
        $id = (int) ( $where['id'] ?? 0 );
        if ( ! isset( $this->tables[ $key ][ $id ] ) ) return 0;
        unset( $this->tables[ $key ][ $id ] );
        return 1;
    }

    /** @return object[] */
    private function sessions_of( int $parent_id ): array {
        return array_map( fn( $row ) => (object) $row, array_values( array_filter(
            $this->tables['items'],
            fn( $row ) => (int) ( $row['parent_id'] ?? 0 ) === $parent_id && 'session' === ( $row['item_type'] ?? '' )
        ) ) );
    }

    public function item( int $id ): ?array { return $this->tables['items'][ $id ] ?? null; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = 'default' ) { return $text; }
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
/** Member 7 unless a test signs someone else in, or signs out with 0 for an anonymous guest. */
function get_current_user_id(): int { return (int) ( $GLOBALS['roster_test_user_id'] ?? 7 ); }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function current_user_can( $capability ): bool { return false; }
function apply_filters( string $hook, $value, ...$args ) { return $value; }
function rest_sanitize_boolean( $value ): bool { return filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? false; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_email( $value ): string { return trim( (string) $value ); }
function is_email( $value ) { return false !== strpos( (string) $value, '@' ) ? (string) $value : false; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_generate_password( $length = 12, $special = true ): string { return str_repeat( 'k', (int) $length ); }
function current_time( $type, $gmt = 0 ): string { return '2027-01-01 00:00:00'; }
function get_userdata( $id ) { return get_user_by( 'id', $id ); }
function get_user_by( $field, $value ) {
    $users = [ 7 => 'Member Seven', 9 => 'Member Nine' ];
    return isset( $users[ (int) $value ] ) ? (object) [ 'ID' => (int) $value, 'display_name' => $users[ (int) $value ], 'user_email' => 'member' . (int) $value . '@example.test' ] : false;
}
function wp_get_current_user() {
    return get_user_by( 'id', get_current_user_id() ) ?: (object) [ 'ID' => 0, 'display_name' => '', 'user_email' => '' ];
}
function home_url( $path = '' ): string { return 'https://example.test' . $path; }

/**
 * Groups: 30 is private, 31 is public, 32 is hidden. User 7 is a member of group 31 only and
 * administers nothing; user 9 is an administrator of group 31.
 */
function groups_get_group( $args ) {
    $groups = [
        30 => (object) [ 'id' => 30, 'status' => 'private' ],
        31 => (object) [ 'id' => 31, 'status' => 'public' ],
        32 => (object) [ 'id' => 32, 'status' => 'hidden' ],
    ];
    return $groups[ (int) ( $args['group_id'] ?? 0 ) ] ?? null;
}
/** Every group here has its roster switched on, so its share link opens. */
function groups_get_groupmeta( $group_id, $key, $single = false ) { return 'iarf_cal_roster_enabled' === $key ? 1 : ''; }
function groups_is_user_member( $user_id, $group_id ): bool { return 7 === (int) $user_id && 31 === (int) $group_id; }
function groups_is_user_admin( $user_id, $group_id ): bool { return 9 === (int) $user_id && 31 === (int) $group_id; }
function groups_is_user_mod( $user_id, $group_id ): bool { return false; }

/** The real display projection, so participants and local times read as they do in production. Mail is not sent. */
require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-display-projection.php';
class IARF_Cal_Helpers {
    use IARF_Cal_Display_Projection_Trait;
    public static function send_roster_submission_notification( ...$arguments ) { return null; }
    public static function send_roster_guest_confirmation( ...$arguments ) { return null; }
}

/**
 * Load the real roster classes over the stand-ins. Call once per test process,
 * after the test has set up its $GLOBALS['wpdb'].
 */
function roster_test_load_classes(): void {
    $plugin = dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network';
    require_once $plugin . '/inc/helpers.php';
    require_once $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
    require_once $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-roster-operations.php';
    require_once $plugin . '/inc/modules/events/calendar/includes/roster-share-redirect.php';
    require_once $plugin . '/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php';
}

function roster_test_assert( bool $condition, string $message ): void {
    static $count = 0;
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
    $count++;
    $GLOBALS['roster_test_assertions'] = $count;
}
