<?php
/** Stateful, SQL-aware persistence tests for the request idempotency ledger. */
declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/fixtures/wp/' );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );

final class Request_Ledger_Fixture_WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code, $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
if ( ! class_exists( 'WP_Error' ) ) class_alias( Request_Ledger_Fixture_WP_Error::class, 'WP_Error' );
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ) { return $value instanceof WP_Error; } }
if ( ! function_exists( 'add_action' ) ) { function add_action() {} }
if ( ! function_exists( 'get_option' ) ) { function get_option() { return false; } }
if ( ! function_exists( 'update_option' ) ) { function update_option() { return true; } }
if ( ! function_exists( 'wp_next_scheduled' ) ) { function wp_next_scheduled() { return false; } }
if ( ! function_exists( 'wp_schedule_event' ) ) { function wp_schedule_event() { return true; } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); } }
if ( ! function_exists( 'wp_generate_uuid4' ) ) {
    function wp_generate_uuid4() {
        static $sequence = 0;
        return '00000000-0000-4000-8000-' . str_pad( (string) ++$sequence, 12, '0', STR_PAD_LEFT );
    }
}
if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); } }

/**
 * Small stateful wpdb double. It evaluates conditions from the SQL/where map
 * passed by the real store; injected failures do not mutate rows by default.
 */
final class Request_Ledger_Fixture_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $last_error = '';
    public $rows = [];
    public $controls = [];
    public $reads = [];
    public $writes = [];
    public $events = [];
    private $next_id = 1;

    public function get_charset_collate() { return ''; }
    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }

    public function enqueue( $method, array $control ) {
        if ( ! isset( $this->controls[ $method ] ) ) $this->controls[ $method ] = [];
        $this->controls[ $method ][] = $control;
    }

    public function prepare( $query, ...$args ) {
        $index = 0;
        return preg_replace_callback( '/%(?:d|s|f|i)/', function( $match ) use ( &$index, $args ) {
            $value = $args[ $index++ ] ?? '';
            if ( '%d' === $match[0] ) return (string) (int) $value;
            if ( '%f' === $match[0] ) return (string) (float) $value;
            if ( '%i' === $match[0] ) {
                $identifier = (string) $value;
                if ( ! preg_match( '/^[A-Za-z0-9_$]+$/', $identifier ) ) return '`invalid_fixture_identifier`';
                return '`' . $identifier . '`';
            }
            return "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, (string) $query );
    }

    public function insert( $table, $data, $format = null ) {
        unset( $format );
        $control = $this->begin( 'insert' );
        $this->writes['insert'] = ( $this->writes['insert'] ?? 0 ) + 1;
        if ( ! empty( $control['throw'] ) ) throw new RuntimeException( 'fixture insert exception' );
        $duplicate = $this->has_unique_row( $data );
        if ( $duplicate && ! $control ) {
            $this->last_error = 'Duplicate entry in fixture unique index.';
            $this->record( 'insert', $table, [], false, 0 );
            return false;
        }

        $result = array_key_exists( 'result', $control ) ? $control['result'] : 1;
        $persist = $this->should_persist( $control );
        $affected = 0;
        if ( $persist && ! $duplicate ) {
            $this->insert_row( $data );
            $affected = 1;
        }
        if ( array_key_exists( 'insert_id', $control ) ) $this->insert_id = $control['insert_id'];
        if ( isset( $control['error'] ) ) $this->last_error = (string) $control['error'];
        if ( isset( $control['after'] ) && is_callable( $control['after'] ) ) ( $control['after'] )( $this );
        $this->record( 'insert', $table, [], $result, $affected );
        return $result;
    }

    public function get_row( $query, $output = null ) {
        unset( $output );
        $control = $this->begin( 'get_row' );
        $this->reads['get_row'] = ( $this->reads['get_row'] ?? 0 ) + 1;
        if ( ! empty( $control['throw'] ) ) throw new RuntimeException( 'fixture read exception' );
        if ( array_key_exists( 'return', $control ) && ! is_callable( $control['return'] ) ) {
            if ( isset( $control['error'] ) ) $this->last_error = (string) $control['error'];
            $value = $control['return'];
            if ( is_array( $value ) ) return (object) $value;
            return $value;
        }
        $where = $this->parse_where( (string) $query );
        if ( null === $where ) {
            $this->last_error = 'Fixture could not evaluate SELECT predicates.';
            $this->record( 'get_row', '', [], null, 0 );
            return null;
        }
        $matched = [];
        foreach ( $this->rows as $row ) if ( $this->matches( $row, $where ) ) $matched[] = $row;
        usort( $matched, static function( $a, $b ) { return (int) $a['id'] <=> (int) $b['id']; } );
        if ( isset( $control['transform'] ) && is_callable( $control['transform'] ) ) {
            $value = isset( $matched[0] ) ? (object) $matched[0] : null;
            return ( $control['transform'] )( $value );
        }
        if ( isset( $control['return'] ) && is_callable( $control['return'] ) ) {
            $value = isset( $matched[0] ) ? (object) $matched[0] : null;
            return ( $control['return'] )( $value );
        }
        if ( isset( $control['after'] ) && is_callable( $control['after'] ) ) ( $control['after'] )( $this );
        $this->record( 'get_row', '', $where, null, count( $matched ) );
        return isset( $matched[0] ) ? (object) $matched[0] : null;
    }

    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        unset( $format, $where_format );
        $control = $this->begin( 'update' );
        $this->writes['update'] = ( $this->writes['update'] ?? 0 ) + 1;
        if ( ! empty( $control['throw'] ) ) throw new RuntimeException( 'fixture update exception' );
        $predicates = [];
        foreach ( (array) $where as $field => $value ) $predicates[] = [ 'field' => (string) $field, 'op' => null === $value ? 'IS NULL' : '=', 'value' => $value ];
        $ids = [];
        foreach ( $this->rows as $id => $row ) if ( $this->matches( $row, $predicates ) ) $ids[] = $id;
        $persist = $this->should_persist( $control );
        $affected = 0;
        if ( $persist ) foreach ( $ids as $id ) {
            $next = array_merge( $this->rows[ $id ], $data );
            if ( $this->row_equal( $this->rows[ $id ], $next ) ) continue;
            $this->rows[ $id ] = $this->normalize_row( $next );
            $affected++;
        }
        $result = array_key_exists( 'result', $control ) ? $control['result'] : $affected;
        if ( isset( $control['error'] ) ) $this->last_error = (string) $control['error'];
        if ( isset( $control['after'] ) && is_callable( $control['after'] ) ) ( $control['after'] )( $this );
        $this->record( 'update', $table, $predicates, $result, $affected );
        return $result;
    }

    public function delete( $table, $where, $where_format = null ) {
        unset( $where_format );
        $control = $this->begin( 'delete' );
        $this->writes['delete'] = ( $this->writes['delete'] ?? 0 ) + 1;
        if ( ! empty( $control['throw'] ) ) throw new RuntimeException( 'fixture delete exception' );
        $predicates = [];
        foreach ( (array) $where as $field => $value ) $predicates[] = [ 'field' => (string) $field, 'op' => null === $value ? 'IS NULL' : '=', 'value' => $value ];
        $ids = [];
        foreach ( $this->rows as $id => $row ) if ( $this->matches( $row, $predicates ) ) $ids[] = $id;
        $persist = $this->should_persist( $control );
        $affected = 0;
        if ( $persist ) foreach ( $ids as $id ) { unset( $this->rows[ $id ] ); $affected++; }
        $result = array_key_exists( 'result', $control ) ? $control['result'] : $affected;
        if ( isset( $control['error'] ) ) $this->last_error = (string) $control['error'];
        if ( isset( $control['after'] ) && is_callable( $control['after'] ) ) ( $control['after'] )( $this );
        $this->record( 'delete', $table, $predicates, $result, $affected );
        return $result;
    }

    public function query( $sql ) {
        $control = $this->begin( 'query' );
        $this->writes['query'] = ( $this->writes['query'] ?? 0 ) + 1;
        if ( ! empty( $control['throw'] ) ) throw new RuntimeException( 'fixture query exception' );
        $statement = $this->parse_mutation( (string) $sql );
        if ( null === $statement ) {
            $this->last_error = 'Fixture could not evaluate mutation predicates.';
            $this->record( 'query', '', [], false, 0 );
            return false;
        }
        $kind = $statement['kind'];
        $where = $statement['where'];
        if ( isset( $control['before'] ) && is_callable( $control['before'] ) ) ( $control['before'] )( $this );
        $ids = [];
        foreach ( $this->rows as $id => $row ) if ( $this->matches( $row, $where ) ) $ids[] = $id;
        $persist = $this->should_persist( $control );
        $affected = 0;
        if ( $persist ) foreach ( $ids as $id ) {
            if ( 'delete' === $kind ) { unset( $this->rows[ $id ] ); $affected++; }
            else {
                $next = array_merge( $this->rows[ $id ], $statement['set'] );
                if ( ! $this->row_equal( $this->rows[ $id ], $next ) ) { $this->rows[ $id ] = $this->normalize_row( $next ); $affected++; }
            }
        }
        $result = array_key_exists( 'result', $control ) ? $control['result'] : $affected;
        if ( isset( $control['error'] ) ) $this->last_error = (string) $control['error'];
        if ( isset( $control['after'] ) && is_callable( $control['after'] ) ) ( $control['after'] )( $this );
        $this->record( 'query', '', $where, $result, $affected );
        return $result;
    }

    public function get_var( $query = null ) {
        unset( $query );
        $this->begin( 'get_var' );
        $this->reads['get_var'] = ( $this->reads['get_var'] ?? 0 ) + 1;
        return $this->prefix . 'iarf_request_idempotency';
    }

    public function seed( array $row ) {
        if ( ! isset( $row['id'] ) ) $row['id'] = $this->next_id;
        $id = (int) $row['id'];
        $this->next_id = max( $this->next_id, $id + 1 );
        $this->rows[ $id ] = $this->normalize_row( $row );
        if ( isset( $this->rows[ $id ]['claim_token'] ) ) $GLOBALS['request_ledger_known_secrets'][] = (string) $this->rows[ $id ]['claim_token'];
        return $id;
    }

    public function row_by_identity( $actor, $operation, $key_hash ) {
        foreach ( $this->rows as $row ) {
            if ( $this->same_value( 'actor_id', $row['actor_id'] ?? null, $actor ) && $this->same_value( 'operation', $row['operation'] ?? null, $operation ) && $this->same_value( 'key_hash', $row['key_hash'] ?? null, $key_hash ) ) return $row;
        }
        return null;
    }

    private function begin( $method ) {
        $this->last_error = '';
        if ( ! empty( $this->controls[ $method ] ) ) {
            $control = array_shift( $this->controls[ $method ] );
            if ( ! empty( $control['skip'] ) ) {
                $control['skip']--;
                array_unshift( $this->controls[ $method ], $control );
                return [];
            }
            unset( $control['skip'] );
            if ( ! empty( $control['before'] ) && ! is_callable( $control['before'] ) ) unset( $control['before'] );
            return $control;
        }
        return [];
    }

    private function should_persist( array $control ) {
        if ( array_key_exists( 'persist', $control ) ) return (bool) $control['persist'];
        if ( ! empty( $control['throw'] ) || array_key_exists( 'result', $control ) || ! empty( $control['error'] ) ) return false;
        return true;
    }

    private function insert_row( array $data ) {
        $row = $this->normalize_row( $data );
        $row['id'] = $this->next_id++;
        $this->insert_id = $row['id'];
        $this->rows[ $row['id'] ] = $row;
        if ( isset( $row['claim_token'] ) ) $GLOBALS['request_ledger_known_secrets'][] = (string) $row['claim_token'];
    }

    private function has_unique_row( array $data ) {
        foreach ( $this->rows as $row ) {
            if ( $this->same_value( 'actor_id', $row['actor_id'] ?? null, $data['actor_id'] ?? null )
                && $this->same_value( 'operation', $row['operation'] ?? null, $data['operation'] ?? null )
                && $this->same_value( 'key_hash', $row['key_hash'] ?? null, $data['key_hash'] ?? null ) ) return true;
        }
        return false;
    }

    private function normalize_row( array $row ) {
        foreach ( [ 'id', 'actor_id', 'http_status' ] as $field ) if ( array_key_exists( $field, $row ) && null !== $row[ $field ] && is_numeric( $row[ $field ] ) ) $row[ $field ] = (int) $row[ $field ];
        foreach ( [ 'operation', 'key_hash', 'payload_hash', 'state', 'response_json', 'claim_token', 'created_at', 'expires_at' ] as $field ) {
            if ( array_key_exists( $field, $row ) && null !== $row[ $field ] && is_scalar( $row[ $field ] ) ) $row[ $field ] = (string) $row[ $field ];
        }
        foreach ( [ 'lease_expires_at', 'checkpointed_at', 'completed_at' ] as $field ) if ( array_key_exists( $field, $row ) && null !== $row[ $field ] && is_scalar( $row[ $field ] ) ) $row[ $field ] = (string) $row[ $field ];
        return $row;
    }

    private function row_equal( array $left, array $right ) { return serialize( $left ) === serialize( $right ); }

    private function same_value( $field, $left, $right ) {
        if ( null === $left || null === $right ) return null === $left && null === $right;
        if ( in_array( $field, [ 'id', 'actor_id', 'http_status' ], true ) ) return is_numeric( $left ) && is_numeric( $right ) && (int) $left === (int) $right;
        return is_string( $left ) && is_string( $right ) && $left === $right;
    }

    private function matches( array $row, array $where ) {
        foreach ( $where as $predicate ) {
            $field = $predicate['field'];
            $op = strtoupper( $predicate['op'] );
            if ( ! array_key_exists( $field, $row ) ) return false;
            $actual = $row[ $field ];
            $expected = $predicate['value'];
            if ( 'IS NULL' === $op ) { if ( null !== $actual ) return false; continue; }
            if ( 'IS NOT NULL' === $op ) { if ( null === $actual ) return false; continue; }
            if ( '=' === $op ) { if ( ! $this->same_value( $field, $actual, $expected ) ) return false; continue; }
            if ( '<=' === $op || '<' === $op || '>=' === $op || '>' === $op ) {
                if ( null === $actual || null === $expected ) return false;
                if ( in_array( $field, [ 'id', 'actor_id', 'http_status' ], true ) ) { $a = (int) $actual; $b = (int) $expected; }
                else { $a = (string) $actual; $b = (string) $expected; }
                if ( '<=' === $op && ! ( $a <= $b ) ) return false;
                if ( '<' === $op && ! ( $a < $b ) ) return false;
                if ( '>=' === $op && ! ( $a >= $b ) ) return false;
                if ( '>' === $op && ! ( $a > $b ) ) return false;
                continue;
            }
            return false;
        }
        return true;
    }

    private function parse_mutation( $sql ) {
        if ( preg_match( '/^\s*DELETE\s+FROM\s+[^\s]+\s+WHERE\s+(.+?)(?:\s+LIMIT\s+\d+)?\s*;?\s*$/is', $sql, $match ) ) {
            $where = $this->parse_conditions( $match[1] );
            return null === $where ? null : [ 'kind' => 'delete', 'where' => $where, 'set' => [] ];
        }
        if ( preg_match( '/^\s*UPDATE\s+[^\s]+\s+SET\s+(.+?)\s+WHERE\s+(.+?)\s*;?\s*$/is', $sql, $match ) ) {
            $set = $this->parse_assignments( $match[1] );
            $where = $this->parse_conditions( $match[2] );
            return null === $set || null === $where ? null : [ 'kind' => 'update', 'where' => $where, 'set' => $set ];
        }
        return null;
    }

    private function parse_where( $sql ) {
        if ( ! preg_match( '/\bWHERE\b(.*?)(?:\s+LIMIT\s+\d+)?\s*;?\s*$/is', $sql, $match ) ) return null;
        return $this->parse_conditions( $match[1] );
    }

    private function parse_conditions( $source ) {
        $parts = $this->split_sql( trim( $source ), 'AND' );
        if ( false === $parts || [] === $parts ) return null;
        $conditions = [];
        foreach ( $parts as $part ) {
            $part = trim( $part );
            if ( preg_match( '/^`?([A-Za-z_][A-Za-z0-9_]*)`?\s+IS\s+(NOT\s+)?NULL$/i', $part, $m ) ) {
                $conditions[] = [ 'field' => $m[1], 'op' => empty( $m[2] ) ? 'IS NULL' : 'IS NOT NULL', 'value' => null ];
                continue;
            }
            if ( preg_match( '/^`?([A-Za-z_][A-Za-z0-9_]*)`?\s*(<=|>=|=|<|>)\s*(.+)$/s', $part, $m ) ) {
                $value = $this->parse_literal( trim( $m[3] ) );
                if ( null === $value && 'NULL' !== strtoupper( trim( $m[3] ) ) ) return null;
                $conditions[] = [ 'field' => $m[1], 'op' => $m[2], 'value' => $value ];
                continue;
            }
            return null;
        }
        return $conditions;
    }

    private function parse_assignments( $source ) {
        $parts = $this->split_sql( trim( $source ), ',' );
        if ( false === $parts || [] === $parts ) return null;
        $assignments = [];
        foreach ( $parts as $part ) {
            if ( ! preg_match( '/^`?([A-Za-z_][A-Za-z0-9_]*)`?\s*=\s*(.+)$/s', trim( $part ), $m ) ) return null;
            $value = $this->parse_literal( trim( $m[2] ) );
            if ( null === $value && 'NULL' !== strtoupper( trim( $m[2] ) ) ) return null;
            $assignments[ $m[1] ] = $value;
        }
        return $assignments;
    }

    private function parse_literal( $literal ) {
        if ( 'NULL' === strtoupper( $literal ) ) return null;
        if ( preg_match( "/^'(.*)'$/s", $literal, $m ) ) return str_replace( "''", "'", $m[1] );
        if ( preg_match( '/^-?\d+$/', $literal ) ) return (int) $literal;
        if ( is_numeric( $literal ) ) return (float) $literal;
        return null;
    }

    private function split_sql( $source, $delimiter ) {
        $parts = [];
        $quoted = false;
        $current = '';
        $length = strlen( $source );
        $delimiter_length = strlen( $delimiter );
        for ( $i = 0; $i < $length; $i++ ) {
            $char = $source[ $i ];
            if ( "'" === $char ) {
                if ( $quoted && $i + 1 < $length && "'" === $source[ $i + 1 ] ) { $current .= "''"; $i++; continue; }
                $quoted = ! $quoted;
                $current .= $char;
                continue;
            }
            if ( ! $quoted && ',' === $delimiter && ',' === $char ) { $parts[] = $current; $current = ''; continue; }
            if ( ! $quoted && 'AND' === $delimiter && 0 === strcasecmp( substr( $source, $i, $delimiter_length ), 'AND' ) ) {
                $before = $i > 0 ? $source[ $i - 1 ] : ' ';
                $after = $i + $delimiter_length < $length ? $source[ $i + $delimiter_length ] : ' ';
                if ( ctype_space( $before ) && ctype_space( $after ) ) { $parts[] = $current; $current = ''; $i += $delimiter_length - 1; continue; }
            }
            $current .= $char;
        }
        if ( $quoted ) return false;
        $parts[] = $current;
        return $parts;
    }

    private function record( $method, $table, array $predicates, $result, $affected ) {
        $fields = [];
        $operators = [];
        $conditions = [];
        foreach ( $predicates as $predicate ) {
            $fields[] = $predicate['field'];
            $operators[ $predicate['field'] ] = strtoupper( $predicate['op'] );
            $conditions[] = [ 'field' => $predicate['field'], 'op' => strtoupper( $predicate['op'] ) ];
        }
        sort( $fields, SORT_STRING );
        if ( in_array( $method, [ 'insert', 'update', 'delete', 'query' ], true ) ) $this->writes[ $method ] = $this->writes[ $method ] ?? 0;
        $this->events[] = [ 'method' => $method, 'where_fields' => array_values( array_unique( $fields ) ), 'where_ops' => $operators, 'where_conditions' => $conditions, 'affected' => (int) $affected, 'result_type' => gettype( $result ) ];
    }
}

$root = getenv( 'IARF_REQUEST_LEDGER_TEST_ROOT' );
if ( false === $root || '' === $root ) $root = dirname( __DIR__ );
$store_file = rtrim( $root, DIRECTORY_SEPARATOR ) . '/wp-content/plugins/iarf-network/inc/services/class-request-idempotency-store.php';
if ( ! is_file( $store_file ) ) { fwrite( STDERR, "Request ledger fixture root lacks the real store.\n" ); exit( 2 ); }
require_once $store_file;

$GLOBALS['request_ledger_assertions'] = 0;
$GLOBALS['request_ledger_failures'] = [];
$GLOBALS['request_ledger_known_secrets'] = [];
$GLOBALS['request_ledger_current_case'] = null;
$GLOBALS['request_ledger_db'] = null;
$GLOBALS['request_ledger_store'] = null;

function request_ledger_check( $condition, $label ) {
    $GLOBALS['request_ledger_assertions']++;
    if ( ! $condition ) $GLOBALS['request_ledger_failures'][] = [ 'case' => $GLOBALS['request_ledger_current_case'], 'assertion' => (string) $label ];
}

function request_ledger_reset_db() {
    global $wpdb;
    $wpdb = new Request_Ledger_Fixture_WPDB();
    $GLOBALS['wpdb'] = $wpdb;
    $GLOBALS['request_ledger_db'] = $wpdb;
    $GLOBALS['request_ledger_store'] = new IARF_Request_Idempotency_Store();
    return $wpdb;
}

function request_ledger_key( $suffix ) {
    $key = 'request-ledger-key-' . (string) $suffix . '-v1';
    $GLOBALS['request_ledger_known_secrets'][] = $key;
    return $key;
}

function request_ledger_seed( $actor, $operation, $key, array $payload, array $overrides = [] ) {
    $db = $GLOBALS['request_ledger_db'];
    $hash = hash( 'sha256', $key );
    $now = gmdate( 'Y-m-d H:i:s' );
    $row = array_merge( [
        'actor_id' => (int) $actor,
        'operation' => (string) $operation,
        'key_hash' => $hash,
        'payload_hash' => IARF_Request_Idempotency_Store::payload_hash( $payload ),
        'state' => 'processing',
        'http_status' => 200,
        'response_json' => '',
        'claim_token' => hash( 'sha256', 'fixture-token-' . (string) $actor . '-' . $hash ),
        'created_at' => $now,
        'lease_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 180 ),
        'checkpointed_at' => null,
        'completed_at' => null,
        'expires_at' => gmdate( 'Y-m-d H:i:s', time() + IARF_Request_Idempotency_Store::TTL ),
    ], $overrides );
    return $db->seed( $row );
}

function request_ledger_status( $value ) {
    if ( ! is_wp_error( $value ) ) return null;
    $data = $value->get_error_data();
    return is_array( $data ) && array_key_exists( 'status', $data ) ? $data['status'] : null;
}

function request_ledger_result_info( $value ) {
    if ( is_wp_error( $value ) ) return [ 'kind' => 'error', 'code' => (string) $value->get_error_code(), 'status' => request_ledger_status( $value ) ];
    if ( $value instanceof IARF_Request_Idempotency_Claim ) {
        $response = $value->response();
        $response_hash = is_array( $response ) ? hash( 'sha256', (string) wp_json_encode( $response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) : null;
        return [ 'kind' => 'claim', 'fresh' => $value->is_fresh(), 'positive_id' => $value->id() > 0, 'status' => $value->status(), 'checkpoint' => $value->is_checkpoint(), 'recovery' => $value->is_recovery(), 'response_sha256' => $response_hash, 'zoom_effect_identity_sha256' => hash( 'sha256', $value->effect_key( 'zoom' ) ) ];
    }
    if ( is_array( $value ) && isset( $value['fixture_throwable'] ) ) return [ 'kind' => 'throwable' ];
    return [ 'kind' => gettype( $value ) ];
}

function request_ledger_call( callable $callback ) {
    try { return $callback(); }
    catch ( Throwable $error ) { unset( $error ); return [ 'fixture_throwable' => true ]; }
}

function request_ledger_identity_hash( $actor, $operation, $key ) {
    return hash( 'sha256', (string) $actor . '|' . (string) $operation . '|' . hash( 'sha256', (string) $key ) );
}

function request_ledger_observe( $label, $result, $identity = null ) {
    $GLOBALS['request_ledger_case_observations'][] = [ 'label' => (string) $label, 'result' => request_ledger_result_info( $result ), 'identity_sha256' => $identity ];
}

function request_ledger_assert_error( $value, $status, $code, $label ) {
    request_ledger_check( is_wp_error( $value ), $label . '_is_error' );
    if ( is_wp_error( $value ) ) {
        request_ledger_check( request_ledger_status( $value ) === $status, $label . '_status' );
        request_ledger_check( $value->get_error_code() === $code, $label . '_code' );
    }
}

function request_ledger_assert_safe_error( $value, $status, $label ) {
    request_ledger_check( is_wp_error( $value ), $label . '_is_error' );
    if ( is_wp_error( $value ) ) {
        request_ledger_check( request_ledger_status( $value ) === $status, $label . '_status' );
        request_ledger_check( 'idempotency_unavailable' === $value->get_error_code(), $label . '_generic_unavailable_code' );
        $safe = (string) $value->get_error_message() . ' ' . (string) wp_json_encode( $value->get_error_data() );
        $diagnostic_leaked = false;
        foreach ( [ 'private SQL driver text', 'private read diagnostic' ] as $diagnostic ) $diagnostic_leaked = $diagnostic_leaked || false !== strpos( $safe, $diagnostic );
        request_ledger_check( ! $diagnostic_leaked, $label . '_hides_private_diagnostic' );
        $secret_leaked = false;
        foreach ( $GLOBALS['request_ledger_known_secrets'] as $secret ) if ( '' !== $secret && false !== strpos( $safe, $secret ) ) $secret_leaked = true;
        foreach ( $GLOBALS['request_ledger_db']->rows as $row ) if ( isset( $row['claim_token'] ) && false !== strpos( $safe, (string) $row['claim_token'] ) ) $secret_leaked = true;
        request_ledger_check( ! $secret_leaked, $label . '_hides_raw_key_and_token' );
    }
}

function request_ledger_database_measurements( array $dbs ) {
    $reads = [];
    $writes = [];
    $states = [];
    $events = [];
    $row_count = 0;
    foreach ( $dbs as $db ) {
        foreach ( $db->reads as $method => $count ) $reads[ $method ] = ( $reads[ $method ] ?? 0 ) + $count;
        foreach ( $db->writes as $method => $count ) $writes[ $method ] = ( $writes[ $method ] ?? 0 ) + $count;
        foreach ( $db->rows as $row ) { $row_count++; $state = (string) ( $row['state'] ?? 'missing' ); $states[ $state ] = ( $states[ $state ] ?? 0 ) + 1; }
        foreach ( $db->events as $event ) if ( 'query' === $event['method'] ) $events[] = [ 'method' => 'query', 'where_fields' => $event['where_fields'], 'where_conditions' => $event['where_conditions'], 'affected' => $event['affected'], 'result_type' => $event['result_type'] ];
    }
    ksort( $reads ); ksort( $writes ); ksort( $states );
    return [ 'reads_by_method' => $reads, 'writes_by_method' => $writes, 'rows_observed' => $row_count, 'states_observed' => $states, 'query_predicates' => $events ];
}

function request_ledger_run_case( $name, callable $callback ) {
    $GLOBALS['request_ledger_current_case'] = $name;
    $GLOBALS['request_ledger_case_observations'] = [];
    $GLOBALS['request_ledger_case_dbs'] = [];
    request_ledger_reset_db();
    $start_assertions = $GLOBALS['request_ledger_assertions'];
    $start_failures = count( $GLOBALS['request_ledger_failures'] );
    try { $callback(); }
    catch ( Throwable $error ) {
        unset( $error );
        request_ledger_check( false, 'unexpected_throwable' );
    }
    if ( $GLOBALS['request_ledger_db'] ) $GLOBALS['request_ledger_case_dbs'][] = $GLOBALS['request_ledger_db'];
    $GLOBALS['request_ledger_case_results'][] = [
        'name' => $name,
        'passed' => count( $GLOBALS['request_ledger_failures'] ) === $start_failures,
        'assertions' => $GLOBALS['request_ledger_assertions'] - $start_assertions,
        'observations' => $GLOBALS['request_ledger_case_observations'],
        'measurements' => request_ledger_database_measurements( $GLOBALS['request_ledger_case_dbs'] ),
    ];
}

function request_ledger_next_db() {
    if ( $GLOBALS['request_ledger_db'] ) $GLOBALS['request_ledger_case_dbs'][] = $GLOBALS['request_ledger_db'];
    return request_ledger_reset_db();
}

function request_ledger_snapshot( Request_Ledger_Fixture_WPDB $db ) { return $db->rows; }

function request_ledger_fresh_claim( $actor, $operation, $key, array $payload ) {
    return $GLOBALS['request_ledger_store']->claim( $actor, $operation, $key, $payload );
}

function request_ledger_case_healthy() {
    $db = $GLOBALS['request_ledger_db']; $store = $GLOBALS['request_ledger_store'];
    $actor = 61; $operation = 'POST:/iarf/v1/messages'; $key = request_ledger_key( 'healthy' ); $payload = [ 'message' => 'fixture body', 'idempotency_key' => 'ignored' ];
    $foreign_actor_id = request_ledger_seed( 62, $operation, $key, $payload, [ 'state' => 'completed', 'http_status' => 201, 'response_json' => '{"ok":true}' ] );
    $foreign_operation_id = request_ledger_seed( $actor, 'POST:/iarf/v1/activity', $key, $payload );
    $foreign_key_id = request_ledger_seed( $actor, $operation, request_ledger_key( 'healthy-foreign' ), $payload );
    $before_foreign = [ $foreign_actor_id => $db->rows[ $foreign_actor_id ], $foreign_operation_id => $db->rows[ $foreign_operation_id ], $foreign_key_id => $db->rows[ $foreign_key_id ] ];
    $before_first = request_ledger_snapshot( $db );
    $first = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor, $operation, $key, $payload ); } );
    request_ledger_observe( 'fresh_claim', $first, request_ledger_identity_hash( $actor, $operation, $key ) );
    request_ledger_check( $first instanceof IARF_Request_Idempotency_Claim && $first->is_fresh() && $first->id() > 0, 'healthy_fresh_claim_is_verified' );
    $fresh_row = $db->row_by_identity( $actor, $operation, hash( 'sha256', $key ) );
    request_ledger_check( is_array( $fresh_row ) && 'processing' === ( $fresh_row['state'] ?? null ) && '' === ( $fresh_row['response_json'] ?? null ) && 200 === ( $fresh_row['http_status'] ?? null ), 'healthy_row_has_processing_shape' );
    request_ledger_check( count( $db->rows ) === count( $before_first ) + 1, 'healthy_insert_adds_one_scoped_row' );
    $pending = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor, $operation, $key, $payload ); } );
    request_ledger_observe( 'pending_retry', $pending );
    request_ledger_assert_error( $pending, 409, 'idempotency_in_progress', 'healthy_pending_retry' );
    $conflict = request_ledger_call( static function() use ( $store, $actor, $operation, $key ) { return $store->claim( $actor, $operation, $key, [ 'message' => 'changed' ] ); } );
    request_ledger_observe( 'payload_conflict', $conflict );
    request_ledger_assert_error( $conflict, 409, 'idempotency_conflict', 'healthy_payload_conflict' );
    $effect_one = $first instanceof IARF_Request_Idempotency_Claim ? $first->effect_key( 'zoom' ) : '';
    $effect_two = $first instanceof IARF_Request_Idempotency_Claim ? $first->effect_key( 'zoom' ) : '';
    request_ledger_check( '' !== $effect_one && $effect_one === $effect_two && false === strpos( $effect_one, $key ), 'effect_identity_is_stable_and_does_not_reveal_raw_key' );
    request_ledger_check( $store->complete( $first, [ 'ok' => true, 'id' => 42, 'data' => [ 'created' => true ] ], 201 ) === true, 'healthy_completion_persists' );
    $completed_row = $db->row_by_identity( $actor, $operation, hash( 'sha256', $key ) );
    request_ledger_check( is_array( $completed_row ) && 'completed' === $completed_row['state'] && 201 === $completed_row['http_status'], 'healthy_completion_state_and_status' );
    $replay = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor, $operation, $key, $payload ); } );
    request_ledger_observe( 'completed_replay', $replay );
    request_ledger_check( $replay instanceof IARF_Request_Idempotency_Claim && ! $replay->is_fresh() && 201 === $replay->status() && 42 === ( $replay->response()['id'] ?? null ), 'healthy_completed_response_replays' );
    if ( $replay instanceof IARF_Request_Idempotency_Claim ) request_ledger_check( true === ( $store->replay( $replay )['idempotency_replay'] ?? false ), 'healthy_replay_marks_replay' );
    request_ledger_check( $before_foreign[ $foreign_actor_id ] === $db->rows[ $foreign_actor_id ] && $before_foreign[ $foreign_operation_id ] === $db->rows[ $foreign_operation_id ] && $before_foreign[ $foreign_key_id ] === $db->rows[ $foreign_key_id ], 'healthy_foreign_actor_operation_and_key_rows_unchanged' );

    $checkpoint_key = request_ledger_key( 'checkpoint' ); $checkpoint_payload = [ 'title' => 'primary saved' ];
    $checkpoint = $store->claim( 70, 'POST:/iarf/v1/meetings', $checkpoint_key, $checkpoint_payload );
    request_ledger_check( $checkpoint instanceof IARF_Request_Idempotency_Claim && $checkpoint->is_fresh(), 'checkpoint_claim_created' );
    if ( $checkpoint instanceof IARF_Request_Idempotency_Claim ) {
        request_ledger_check( $store->checkpoint( $checkpoint, [ 'meeting_id' => 700, 'saved' => true ], 200 ) === true, 'checkpoint_transition_succeeds' );
        $checkpoint_retry = $store->claim( 70, 'POST:/iarf/v1/meetings', $checkpoint_key, $checkpoint_payload );
        request_ledger_check( $checkpoint_retry instanceof IARF_Request_Idempotency_Claim && ! $checkpoint_retry->is_fresh() && $checkpoint_retry->is_checkpoint(), 'checkpoint_replays_before_followups' );
        request_ledger_check( $store->complete( $checkpoint, [ 'meeting_id' => 700, 'saved' => true, 'followups' => 'done' ], 200 ) === true, 'checkpoint_promotes_to_completion' );
    }

    $incomplete_key = request_ledger_key( 'incomplete' ); $incomplete_payload = [ 'work' => 'unfinished' ];
    $incomplete_id = request_ledger_seed( 71, 'POST:/iarf/v1/activity', $incomplete_key, $incomplete_payload, [ 'lease_expires_at' => '2000-01-01 00:00:00' ] );
    $incomplete = $store->claim( 71, 'POST:/iarf/v1/activity', $incomplete_key, $incomplete_payload );
    request_ledger_assert_error( $incomplete, 409, 'idempotency_recovery_required', 'expired_incomplete_requires_explicit_recovery' );
    $ordinary_recovery = $store->recover_ambiguous( 71, 'POST:/iarf/v1/activity', $incomplete_key, $incomplete_payload );
    request_ledger_assert_error( $ordinary_recovery, 409, 'idempotency_recovery_required', 'ordinary_processing_is_not_auto_recovered' );
    request_ledger_check( isset( $db->rows[ $incomplete_id ] ) && 'processing' === $db->rows[ $incomplete_id ]['state'], 'incomplete_claim_retained' );

    $ambiguous_key = request_ledger_key( 'ambiguous' ); $ambiguous_payload = [ 'title' => 'remote result uncertain' ];
    $ambiguous = $store->claim( 72, 'POST:/iarf/v1/admin/zoom/meetings', $ambiguous_key, $ambiguous_payload );
    request_ledger_check( $ambiguous instanceof IARF_Request_Idempotency_Claim && $store->mark_ambiguous( $ambiguous ) === true, 'ambiguous_transition_is_scoped_to_fresh_owner' );
    if ( $ambiguous instanceof IARF_Request_Idempotency_Claim ) {
        $ambiguous_id = $ambiguous->id(); $db->rows[ $ambiguous_id ]['lease_expires_at'] = '2000-01-01 00:00:00';
        $ambiguous_pending = $store->claim( 72, 'POST:/iarf/v1/admin/zoom/meetings', $ambiguous_key, $ambiguous_payload );
        request_ledger_assert_error( $ambiguous_pending, 409, 'idempotency_recovery_required', 'ambiguous_requires_explicit_recovery' );
        $ambiguous_mismatch = $store->recover_ambiguous( 72, 'POST:/iarf/v1/admin/zoom/meetings', $ambiguous_key, [ 'title' => 'changed' ] );
        request_ledger_assert_error( $ambiguous_mismatch, 409, 'idempotency_conflict', 'ambiguous_recovery_preserves_payload_guard' );
        $recovered = request_ledger_call( static function() use ( $store, $ambiguous_key, $ambiguous_payload ) { return $store->recover_ambiguous( 72, 'POST:/iarf/v1/admin/zoom/meetings', $ambiguous_key, $ambiguous_payload ); } );
        request_ledger_observe( 'ambiguous_recovery', $recovered );
        request_ledger_check( $recovered instanceof IARF_Request_Idempotency_Claim && $recovered->is_fresh() && $recovered->is_recovery() && $recovered->token() !== $ambiguous->token(), 'expired_ambiguous_claim_is_reacquired_with_new_token' );
    }

    $expired_key = request_ledger_key( 'expired' ); $expired_payload = [ 'title' => 'reclaim' ];
    $expired_id = request_ledger_seed( 73, 'POST:/iarf/v1/activity', $expired_key, $expired_payload, [ 'state' => 'completed', 'http_status' => 200, 'response_json' => '{"original":true}', 'expires_at' => '2000-01-01 00:00:00' ] );
    $expired_claim = $store->claim( 73, 'POST:/iarf/v1/activity', $expired_key, $expired_payload );
    request_ledger_check( $expired_claim instanceof IARF_Request_Idempotency_Claim && $expired_claim->is_fresh() && ! isset( $db->rows[ $expired_id ] ), 'expired_completed_identity_is_deleted_then_reclaimed' );

    $limit_key = request_ledger_key( 'response-limit' ); $limit_claim = $store->claim( 74, 'POST:/iarf/v1/limits', $limit_key, [ 'limit' => true ] );
    $limit_response = [ 'blob' => str_repeat( 'x', IARF_Request_Idempotency_Store::MAX_RESPONSE_BYTES - 11 ) ];
    $over_key = request_ledger_key( 'response-over-limit' ); $over_claim = $store->claim( 75, 'POST:/iarf/v1/limits', $over_key, [ 'limit' => false ] );
    request_ledger_check( $limit_claim instanceof IARF_Request_Idempotency_Claim && $store->complete( $limit_claim, $limit_response ) === true, 'response_at_byte_limit_is_retained' );
    request_ledger_check( $over_claim instanceof IARF_Request_Idempotency_Claim && $store->complete( $over_claim, [ 'blob' => $limit_response['blob'] . 'x' ] ) === false, 'response_above_byte_limit_is_rejected' );
    request_ledger_check( $db->rows[ $limit_claim->id() ]['state'] === 'completed' && $db->rows[ $over_claim->id() ]['state'] === 'processing', 'byte_limit_preserves_expected_row_states' );
}

function request_ledger_case_claim_zero() {
    $db = $GLOBALS['request_ledger_db']; $store = $GLOBALS['request_ledger_store'];
    $actor = 81; $operation = 'POST:/iarf/v1/messages'; $key = request_ledger_key( 'zero' ); $payload = [ 'body' => 'zero must not claim' ];
    $foreign_id = request_ledger_seed( 82, $operation, $key, $payload ); $before = request_ledger_snapshot( $db );
    $db->enqueue( 'insert', [ 'result' => 0 ] );
    $result = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor, $operation, $key, $payload ); } );
    request_ledger_observe( 'insert_zero', $result, request_ledger_identity_hash( $actor, $operation, $key ) );
    request_ledger_assert_safe_error( $result, 503, 'zero_insert_is_not_fresh' );
    request_ledger_check( $db->rows === $before && $db->rows[ $foreign_id ] === $before[ $foreign_id ], 'zero_insert_does_not_mutate_foreign_or_new_rows' );
}

function request_ledger_case_claim_unverified() {
    $actor = 83; $operation = 'POST:/iarf/v1/messages'; $payload = [ 'body' => 'verify durable insert' ];
    foreach ( [ 'null' => null, 'string_one' => '1', 'two' => 2, 'false' => false ] as $label => $result_value ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'bad-insert-' . $label ); $before = request_ledger_snapshot( $db );
        $db->enqueue( 'insert', [ 'result' => $result_value, 'error' => 'private SQL driver text' ] );
        $result = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor, $operation, $key, $payload ); } );
        request_ledger_observe( 'bad_insert_' . $label, $result );
        request_ledger_assert_safe_error( $result, 503, 'bad_insert_' . $label );
        request_ledger_check( $db->rows === $before, 'bad_insert_' . $label . '_does_not_persist' );
    }
    foreach ( [ 'throw' => [ 'throw' => true ], 'bad_id' => [ 'result' => 1, 'persist' => true, 'insert_id' => 'not-an-id' ], 'diagnostic_after_insert' => [ 'result' => 1, 'persist' => true, 'error' => 'private SQL driver text' ] ] as $label => $control ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'insert-' . $label );
        $db->enqueue( 'insert', $control );
        $result = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor, $operation, $key, $payload ); } );
        request_ledger_observe( 'insert_' . $label, $result );
        request_ledger_assert_safe_error( $result, 503, 'insert_' . $label );
        if ( 'throw' === $label ) request_ledger_check( [] === $db->rows, 'insert_throw_does_not_persist' );
        else request_ledger_check( 1 === count( $db->rows ), 'uncertain_success_row_is_retained_for_reconciliation' );
    }

    $malformed_rows = [
        'id_zero' => static function( $row ) { $row->id = 0; return $row; },
        'id_overflow' => static function( $row ) { $row->id = '999999999999999999999999999999'; return $row; },
        'actor_zero' => static function( $row ) { $row->actor_id = 0; return $row; },
        'http_below_range' => static function( $row ) { $row->http_status = 199; return $row; },
        'http_above_range' => static function( $row ) { $row->http_status = 300; return $row; },
        'empty_payload_hash' => static function( $row ) { $row->payload_hash = ''; return $row; },
        'wrong_payload_hash' => static function( $row ) { $row->payload_hash = str_repeat( 'a', 64 ); return $row; },
        'state_changed' => static function( $row ) { $row->state = 'completed'; return $row; },
        'status_changed' => static function( $row ) { $row->http_status = 201; return $row; },
        'null_response' => static function( $row ) { $row->response_json = null; return $row; },
        'nonempty_response' => static function( $row ) { $row->response_json = '{}'; return $row; },
        'null_token' => static function( $row ) { $row->claim_token = null; return $row; },
        'null_created_at' => static function( $row ) { $row->created_at = null; return $row; },
        'empty_expires_at' => static function( $row ) { $row->expires_at = ''; return $row; },
        'bad_optional_lease' => static function( $row ) { $row->lease_expires_at = []; return $row; },
    ];
    foreach ( $malformed_rows as $label => $transform ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'read-malformed-' . $label );
        $db->enqueue( 'get_row', [ 'return' => $transform ] );
        $result = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor, $operation, $key, $payload ); } );
        request_ledger_observe( 'fresh_readback_malformed_' . $label, $result );
        request_ledger_assert_safe_error( $result, 503, 'fresh_readback_malformed_' . $label );
    }

    foreach ( [ 'fault' => [ 'return' => null, 'error' => 'private read diagnostic' ], 'missing' => [ 'return' => null ], 'wrong_scope' => [ 'return' => static function( $row ) { $row->actor_id = 999; return $row; } ], 'wrong_token' => [ 'return' => static function( $row ) { $row->claim_token = 'other-token'; return $row; } ] ] as $label => $spec ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'read-' . $label );
        if ( isset( $spec['return'] ) && is_callable( $spec['return'] ) ) {
            $transform = $spec['return'];
            $db->enqueue( 'get_row', [ 'return' => $transform ] );
        } else {
            $db->enqueue( 'get_row', [ 'return' => $spec['return'], 'error' => $spec['error'] ?? null ] );
        }
        $result = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor, $operation, $key, $payload ); } );
        request_ledger_observe( 'fresh_readback_' . $label, $result );
        request_ledger_assert_safe_error( $result, 503, 'fresh_readback_' . $label );
        request_ledger_check( 1 === count( $db->rows ), 'fresh_readback_' . $label . '_does_not_delete_committed_insert' );
    }

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $missing_key = request_ledger_key( 'recovery-missing' );
    $missing = request_ledger_call( static function() use ( $store, $actor, $operation, $missing_key, $payload ) { return $store->recover_ambiguous( $actor, $operation, $missing_key, $payload ); } );
    request_ledger_assert_error( $missing, 409, 'idempotency_recovery_required', 'healthy_missing_recovery_row' );
    $db->enqueue( 'get_row', [ 'return' => null, 'error' => 'private read diagnostic' ] );
    $read_fault = request_ledger_call( static function() use ( $store, $actor, $operation, $missing_key, $payload ) { return $store->recover_ambiguous( $actor, $operation, $missing_key, $payload ); } );
    request_ledger_observe( 'recovery_read_fault', $read_fault );
    request_ledger_assert_safe_error( $read_fault, 503, 'recovery_read_fault_is_not_healthy_missing' );
}

function request_ledger_case_transition_diagnostic() {
    $actor = 84; $operation = 'POST:/iarf/v1/transitions'; $payload = [ 'x' => 1 ];
    foreach ( [ 'false' => false, 'null' => null, 'diagnostic' => 1, 'two' => 2, 'string_one' => '1', 'throw' => null ] as $label => $write_result ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'transition-' . $label );
        $claim = $store->claim( $actor, $operation, $key, $payload );
        $before = $claim instanceof IARF_Request_Idempotency_Claim ? $db->rows[ $claim->id() ] : [];
        if ( 'throw' === $label ) $db->enqueue( 'update', [ 'throw' => true ] );
        else $db->enqueue( 'update', [ 'result' => $write_result, 'error' => 'diagnostic' === $label ? 'private SQL driver text' : null ] );
        $result = request_ledger_call( static function() use ( $store, $claim ) { return $claim instanceof IARF_Request_Idempotency_Claim ? $store->mark_ambiguous( $claim ) : null; } );
        request_ledger_observe( 'mark_ambiguous_' . $label, $result );
        request_ledger_check( false === $result, 'mark_ambiguous_' . $label . '_requires_clean_exact_one' );
        if ( $claim instanceof IARF_Request_Idempotency_Claim ) request_ledger_check( $db->rows[ $claim->id() ] === $before, 'mark_ambiguous_' . $label . '_fault_does_not_persist' );
    }
    foreach ( [ 'false' => false, 'null' => null, 'diagnostic' => 1, 'two' => 2, 'string_one' => '1', 'throw' => null ] as $label => $write_result ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'checkpoint-' . $label );
        $claim = $store->claim( $actor, $operation, $key, $payload );
        $before = $claim instanceof IARF_Request_Idempotency_Claim ? $db->rows[ $claim->id() ] : [];
        if ( 'throw' === $label ) $db->enqueue( 'update', [ 'throw' => true ] );
        else $db->enqueue( 'update', [ 'result' => $write_result, 'error' => 'diagnostic' === $label ? 'private SQL driver text' : null ] );
        $result = request_ledger_call( static function() use ( $store, $claim ) { return $claim instanceof IARF_Request_Idempotency_Claim ? $store->checkpoint( $claim, [ 'saved' => true ] ) : null; } );
        request_ledger_observe( 'checkpoint_' . $label, $result );
        request_ledger_check( false === $result, 'checkpoint_' . $label . '_requires_clean_exact_one' );
        if ( $claim instanceof IARF_Request_Idempotency_Claim ) request_ledger_check( $db->rows[ $claim->id() ] === $before, 'checkpoint_' . $label . '_fault_does_not_persist' );
    }
    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'diagnostic-after-write' );
    $claim = $store->claim( $actor, $operation, $key, $payload );
    $db->enqueue( 'update', [ 'result' => 1, 'persist' => true, 'error' => 'private SQL driver text' ] );
    $ambiguous = request_ledger_call( static function() use ( $store, $claim ) { return $store->mark_ambiguous( $claim ); } );
    request_ledger_check( false === $ambiguous, 'diagnostic_after_write_is_reported_as_failed' );
    request_ledger_check( 'ambiguous' === $db->rows[ $claim->id() ]['state'], 'explicit_diagnostic_after_write_keeps_committed_state' );
}

function request_ledger_case_complete_fallback_fault() {
    $actor = 85; $operation = 'POST:/iarf/v1/completion'; $key = request_ledger_key( 'complete-checkpoint-fault' ); $payload = [ 'primary' => 1 ];
    $db = $GLOBALS['request_ledger_db']; $store = $GLOBALS['request_ledger_store'];
    $claim = $store->claim( $actor, $operation, $key, $payload );
    request_ledger_check( $claim instanceof IARF_Request_Idempotency_Claim && $store->checkpoint( $claim, [ 'saved' => true ] ) === true, 'completion_fault_case_starts_checkpointed' );
    $before = $claim instanceof IARF_Request_Idempotency_Claim ? $db->rows[ $claim->id() ] : [];
    $calls_before = $db->writes['update'] ?? 0;
    $db->enqueue( 'update', [ 'result' => false, 'error' => 'private SQL driver text' ] );
    $failed = request_ledger_call( static function() use ( $store, $claim ) { return $store->complete( $claim, [ 'saved' => true, 'followups' => 'done' ] ); } );
    request_ledger_observe( 'completion_checkpoint_fault', $failed );
    request_ledger_check( false === $failed, 'completion_write_fault_is_failure' );
    request_ledger_check( ( $db->writes['update'] ?? 0 ) - $calls_before === 1, 'completion_does_not_fallback_after_fault' );
    if ( $claim instanceof IARF_Request_Idempotency_Claim ) request_ledger_check( $db->rows[ $claim->id() ] === $before, 'completion_fault_preserves_checkpoint_row' );

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $zero_key = request_ledger_key( 'complete-healthy-zero' );
    $zero_claim = $store->claim( $actor + 1, $operation, $zero_key, $payload );
    $zero_before = $db->writes['update'] ?? 0;
    $zero_result = $zero_claim instanceof IARF_Request_Idempotency_Claim ? $store->complete( $zero_claim, [ 'saved' => true ] ) : false;
    request_ledger_check( true === $zero_result, 'completion_healthy_zero_checks_next_state' );
    request_ledger_check( ( $db->writes['update'] ?? 0 ) - $zero_before === 2, 'completion_healthy_zero_uses_processing_fallback' );
    if ( $zero_claim instanceof IARF_Request_Idempotency_Claim ) request_ledger_check( 'completed' === $db->rows[ $zero_claim->id() ]['state'], 'completion_fallback_persists_processing_row' );
}

function request_ledger_case_expired_delete_fault() {
    $actor = 86; $operation = 'POST:/iarf/v1/expired'; $payload = [ 'primary' => true ];
    foreach ( [ 'false' => [ 'result' => false, 'error' => 'private SQL driver text' ], 'null' => [ 'result' => null, 'error' => 'private SQL driver text' ], 'diagnostic_zero' => [ 'result' => 0, 'error' => 'private SQL driver text' ], 'throw' => [ 'throw' => true ] ] as $label => $control ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'expiry-' . $label );
        $id = request_ledger_seed( $actor, $operation, $key, $payload, [ 'state' => 'completed', 'response_json' => '{"stale":true}', 'expires_at' => '2000-01-01 00:00:00' ] );
        $before = $db->rows[ $id ]; $db->enqueue( 'query', $control );
        $result = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor, $operation, $key, $payload ); } );
        request_ledger_observe( 'expired_delete_' . $label, $result );
        request_ledger_assert_safe_error( $result, 503, 'expired_delete_' . $label . '_does_not_replay_stale_response' );
        request_ledger_check( isset( $db->rows[ $id ] ) && $db->rows[ $id ] === $before, 'expired_delete_' . $label . '_failure_does_not_delete' );
    }

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'expiry-interleaving' );
    $id = request_ledger_seed( $actor + 1, $operation, $key, $payload, [ 'state' => 'completed', 'response_json' => '{"stale":true}', 'expires_at' => '2000-01-01 00:00:00' ] );
    $db->enqueue( 'query', [
        'before' => static function( $database ) use ( $id ) {
            $database->rows[ $id ]['state'] = 'processing';
            $database->rows[ $id ]['claim_token'] = 'concurrent-new-token';
        },
        'after' => static function( $database ) use ( $id ) {
            if ( isset( $database->rows[ $id ] ) ) {
                $database->rows[ $id ]['expires_at'] = '2099-01-01 00:00:00';
                $database->rows[ $id ]['lease_expires_at'] = '2099-01-01 00:00:00';
            }
        },
    ] );
    $interleaved = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->claim( $actor + 1, $operation, $key, $payload ); } );
    request_ledger_observe( 'expired_delete_interleaving', $interleaved );
    request_ledger_assert_error( $interleaved, 409, 'idempotency_in_progress', 'expired_delete_interleaving_observes_new_owner' );
    $query = null;
    foreach ( $db->events as $event ) if ( 'query' === $event['method'] ) { $query = $event; break; }
    request_ledger_check( is_array( $query ) && $query['affected'] === 0, 'expiry_compare_and_delete_loses_race' );
    if ( is_array( $query ) ) {
        foreach ( [ 'id', 'state', 'claim_token', 'expires_at' ] as $field ) request_ledger_check( in_array( $field, $query['where_fields'], true ), 'expiry_delete_predicate_includes_' . $field );
        $expiry_ops = [];
        foreach ( $query['where_conditions'] as $condition ) if ( 'expires_at' === $condition['field'] ) $expiry_ops[] = $condition['op'];
        request_ledger_check( in_array( '<=', $expiry_ops, true ) && in_array( '=', $expiry_ops, true ), 'expiry_delete_predicate_checks_exact_and_elapsed_expiration' );
    }
    request_ledger_check( isset( $db->rows[ $id ] ) && 'processing' === $db->rows[ $id ]['state'] && 'concurrent-new-token' === $db->rows[ $id ]['claim_token'] && '2099-01-01 00:00:00' === $db->rows[ $id ]['expires_at'], 'interleaved_newer_row_survives_expired_cleanup' );
}

function request_ledger_case_recover_read_fault() {
    $actor = 87; $operation = 'POST:/iarf/v1/recover'; $payload = [ 'remote' => 'uncertain' ];
    $db = $GLOBALS['request_ledger_db']; $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'recover-read-fault' );
    $id = request_ledger_seed( $actor, $operation, $key, $payload, [ 'state' => 'ambiguous', 'lease_expires_at' => '2000-01-01 00:00:00' ] );
    $db->enqueue( 'get_row', [ 'pass' => true ] );
    $db->enqueue( 'get_row', [ 'return' => null, 'error' => 'private read diagnostic' ] );
    $recovery = request_ledger_call( static function() use ( $store, $actor, $operation, $key, $payload ) { return $store->recover_ambiguous( $actor, $operation, $key, $payload ); } );
    request_ledger_observe( 'recovery_readback_fault', $recovery );
    request_ledger_assert_safe_error( $recovery, 503, 'recovery_readback_fault_not_recovering' );
    request_ledger_check( 'processing' === $db->rows[ $id ]['state'], 'recovery_update_remains_committed_after_readback_fault' );

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $zero_key = request_ledger_key( 'recover-zero' );
    $zero_id = request_ledger_seed( $actor + 1, $operation, $zero_key, $payload, [ 'state' => 'ambiguous', 'lease_expires_at' => '2000-01-01 00:00:00' ] );
    $zero_before = $db->rows[ $zero_id ]; $db->enqueue( 'update', [ 'result' => 0 ] );
    $zero = request_ledger_call( static function() use ( $store, $actor, $operation, $zero_key, $payload ) { return $store->recover_ambiguous( $actor + 1, $operation, $zero_key, $payload ); } );
    request_ledger_assert_error( $zero, 409, 'idempotency_in_progress', 'recovery_zero_is_conflict' );
    request_ledger_check( $db->rows[ $zero_id ] === $zero_before, 'recovery_zero_does_not_claim' );

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $lost_key = request_ledger_key( 'recover-lost-token' );
    $lost_id = request_ledger_seed( $actor + 2, $operation, $lost_key, $payload, [ 'state' => 'ambiguous', 'lease_expires_at' => '2000-01-01 00:00:00' ] );
    $db->enqueue( 'update', [ 'after' => static function( $database ) use ( $lost_id ) { $database->rows[ $lost_id ]['claim_token'] = 'lost-recovery-token'; } ] );
    $lost = request_ledger_call( static function() use ( $store, $actor, $operation, $lost_key, $payload ) { return $store->recover_ambiguous( $actor + 2, $operation, $lost_key, $payload ); } );
    request_ledger_observe( 'recovery_lost_token', $lost );
    request_ledger_assert_safe_error( $lost, 503, 'recovery_lost_token_not_confirmed' );
    request_ledger_check( 'lost-recovery-token' === $db->rows[ $lost_id ]['claim_token'], 'recovery_lost_token_external_change_preserved' );
}

function request_ledger_case_release_zero() {
    $actor = 88; $operation = 'POST:/iarf/v1/release'; $payload = [ 'x' => 1 ];
    foreach ( [ 'token_only', 'state_only' ] as $race ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'release-' . $race );
        $claim = $store->claim( $actor, $operation, $key, $payload );
        request_ledger_check( $claim instanceof IARF_Request_Idempotency_Claim && $claim->is_fresh(), 'release_' . $race . '_starts_fresh' );
        $id = $claim instanceof IARF_Request_Idempotency_Claim ? $claim->id() : 0;
        if ( $id > 0 && 'token_only' === $race ) $db->rows[ $id ]['claim_token'] = 'concurrent-owner-token';
        if ( $id > 0 && 'state_only' === $race ) $db->rows[ $id ]['state'] = 'ambiguous';
        $before = $id > 0 ? $db->rows[ $id ] : [];
        $result = request_ledger_call( static function() use ( $store, $claim ) { return $claim instanceof IARF_Request_Idempotency_Claim ? $store->release( $claim ) : null; } );
        request_ledger_observe( 'release_' . $race, $result );
        request_ledger_check( false === $result, 'fresh_release_' . $race . '_requires_exact_delete_one' );
        request_ledger_check( $id > 0 && isset( $db->rows[ $id ] ) && $db->rows[ $id ] === $before, 'release_' . $race . '_preserves_newer_owner_row' );
    }

    $controls = [
        'false' => [ 'result' => false, 'error' => 'private SQL driver text' ],
        'null' => [ 'result' => null, 'error' => 'private SQL driver text' ],
        'string_one' => [ 'result' => '1' ],
        'two' => [ 'result' => 2 ],
        'diagnostic' => [ 'result' => 1, 'error' => 'private SQL driver text' ],
        'throw' => [ 'throw' => true ],
    ];
    foreach ( $controls as $label => $control ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'release-fault-' . $label );
        $claim = $store->claim( $actor + 1, $operation, $key, $payload );
        $before = $claim instanceof IARF_Request_Idempotency_Claim ? $db->rows[ $claim->id() ] : [];
        $db->enqueue( 'delete', $control );
        $result = request_ledger_call( static function() use ( $store, $claim ) { return $claim instanceof IARF_Request_Idempotency_Claim ? $store->release( $claim ) : null; } );
        request_ledger_observe( 'release_' . $label, $result );
        request_ledger_check( false === $result, 'release_' . $label . '_requires_clean_exact_one' );
        if ( $claim instanceof IARF_Request_Idempotency_Claim ) request_ledger_check( $db->rows[ $claim->id() ] === $before, 'release_' . $label . '_fault_does_not_persist' );
    }

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'release-success' );
    $claim = $store->claim( $actor + 2, $operation, $key, $payload );
    $id = $claim instanceof IARF_Request_Idempotency_Claim ? $claim->id() : 0;
    $success = $claim instanceof IARF_Request_Idempotency_Claim ? $store->release( $claim ) : false;
    request_ledger_check( true === $success && $id > 0 && ! isset( $db->rows[ $id ] ), 'release_success_requires_and_removes_one_owned_row' );

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'release-nonfresh' );
    $claim = $store->claim( $actor + 3, $operation, $key, $payload );
    $nonfresh = $claim instanceof IARF_Request_Idempotency_Claim ? new IARF_Request_Idempotency_Claim( $claim->id(), $actor + 3, $operation, hash( 'sha256', $key ), '', false, [ 'ok' => true ] ) : null;
    $row_before = $claim instanceof IARF_Request_Idempotency_Claim ? $db->rows[ $claim->id() ] : [];
    $delete_calls = $db->writes['delete'] ?? 0;
    $nonfresh_result = $nonfresh instanceof IARF_Request_Idempotency_Claim ? $store->release( $nonfresh ) : false;
    request_ledger_check( true === $nonfresh_result, 'nonfresh_release_behavior_is_retained' );
    request_ledger_check( ( $db->writes['delete'] ?? 0 ) === $delete_calls && $claim instanceof IARF_Request_Idempotency_Claim && $db->rows[ $claim->id() ] === $row_before, 'nonfresh_release_performs_no_write' );
}

function request_ledger_case_retryable_release() {
    $actor = 89; $operation = 'POST:/iarf/v1/retryable'; $payload = [ 'message' => 'safe to retry' ];

    $db = $GLOBALS['request_ledger_db']; $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'retryable-healthy-delete' );
    $claim = $store->claim( $actor, $operation, $key, $payload );
    $updates_before = $db->writes['update'] ?? 0;
    $released = $claim instanceof IARF_Request_Idempotency_Claim ? $store->release_without_effects( $claim ) : false;
    request_ledger_check( true === $released && $claim instanceof IARF_Request_Idempotency_Claim && ! isset( $db->rows[ $claim->id() ] ), 'retryable_healthy_delete_releases_claim' );
    request_ledger_check( ( $db->writes['update'] ?? 0 ) === $updates_before, 'retryable_healthy_delete_skips_fallback_write' );

    foreach ( [ 'failed_delete' => [ 'result' => false, 'error' => 'private SQL driver text' ], 'thrown_delete' => [ 'throw' => true ] ] as $label => $delete_control ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'retryable-' . $label );
        $claim = $store->claim( $actor + 1, $operation, $key, $payload );
        request_ledger_check( $claim instanceof IARF_Request_Idempotency_Claim && $claim->is_fresh(), $label . '_starts_with_fresh_claim' );
        $id = $claim instanceof IARF_Request_Idempotency_Claim ? $claim->id() : 0;
        $old_token = $claim instanceof IARF_Request_Idempotency_Claim ? $claim->token() : '';
        $db->enqueue( 'delete', $delete_control );
        $release_before = $db->writes['delete'] ?? 0;
        $released = $claim instanceof IARF_Request_Idempotency_Claim ? $store->release_without_effects( $claim ) : false;
        request_ledger_check( true === $released, $label . '_falls_back_to_retryable_state' );
        request_ledger_check( ( $db->writes['delete'] ?? 0 ) === $release_before + 1 && ( $db->writes['update'] ?? 0 ) === 1, $label . '_uses_one_checked_fallback_update' );
        request_ledger_check( $id > 0 && isset( $db->rows[ $id ] ) && 'retryable' === $db->rows[ $id ]['state'] && '' === $db->rows[ $id ]['response_json'], $label . '_persists_empty_retryable_row' );
        $retryable_row = $id > 0 ? $db->rows[ $id ] : [];
        $fallback_event = null;
        foreach ( $db->events as $event ) if ( 'update' === $event['method'] ) $fallback_event = $event;
        request_ledger_check( is_array( $fallback_event ) && count( array_intersect( [ 'id', 'state', 'claim_token', 'response_json' ], $fallback_event['where_fields'] ) ) === 4, $label . '_fallback_is_guarded_by_id_state_token_and_empty_response' );

        $reclaimed = $store->claim( $actor + 1, $operation, $key, $payload );
        request_ledger_check( $reclaimed instanceof IARF_Request_Idempotency_Claim && $reclaimed->is_fresh() && $reclaimed->id() === $id && $reclaimed->token() !== $old_token, $label . '_same_key_reclaims_with_rotated_token' );
        request_ledger_check( $id > 0 && 'processing' === $db->rows[ $id ]['state'] && $db->rows[ $id ]['claim_token'] !== $old_token && $db->rows[ $id ]['created_at'] === ( $retryable_row['created_at'] ?? null ) && $db->rows[ $id ]['expires_at'] === ( $retryable_row['expires_at'] ?? null ), $label . '_reclaim_preserves_identity_ttl_and_creation_time' );
        $single_owner = $store->claim( $actor + 1, $operation, $key, $payload );
        request_ledger_assert_error( $single_owner, 409, 'idempotency_in_progress', $label . '_second_owner_is_blocked' );
        $payload_conflict = $store->claim( $actor + 1, $operation, $key, [ 'message' => 'changed input' ] );
        request_ledger_assert_error( $payload_conflict, 409, 'idempotency_conflict', $label . '_altered_payload_stays_conflict' );

        $row_before_stale_ops = $db->rows[ $id ];
        request_ledger_check( false === $store->release_without_effects( $claim ), $label . '_old_claim_cannot_release_reclaimed_row' );
        request_ledger_check( false === $store->checkpoint( $claim, [ 'saved' => true ] ), $label . '_old_claim_cannot_checkpoint_reclaimed_row' );
        request_ledger_check( $db->rows[ $id ] === $row_before_stale_ops, $label . '_old_claim_operations_preserve_new_owner_row' );

        $other_actor = $store->claim( $actor + 2, $operation, $key, $payload );
        $other_operation = $store->claim( $actor + 1, $operation . ':other', $key, $payload );
        request_ledger_check( $other_actor instanceof IARF_Request_Idempotency_Claim && $other_actor->is_fresh() && $other_operation instanceof IARF_Request_Idempotency_Claim && $other_operation->is_fresh(), $label . '_actor_and_operation_scopes_remain_independent' );
        request_ledger_check( isset( $db->rows[ $id ] ) && $db->rows[ $id ] === $row_before_stale_ops, $label . '_foreign_scopes_do_not_change_reclaimed_row' );
    }

    foreach ( [
        'fallback_false' => [ 'result' => false, 'error' => 'private SQL driver text' ],
        'fallback_throw' => [ 'throw' => true ],
        'fallback_zero' => [ 'result' => 0 ],
    ] as $label => $fallback_control ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'retryable-' . $label );
        $claim = $store->claim( $actor + 3, $operation, $key, $payload );
        $before = $claim instanceof IARF_Request_Idempotency_Claim ? $db->rows[ $claim->id() ] : [];
        $db->enqueue( 'delete', [ 'result' => false ] );
        $db->enqueue( 'update', $fallback_control );
        $released = $claim instanceof IARF_Request_Idempotency_Claim ? $store->release_without_effects( $claim ) : true;
        request_ledger_check( false === $released, $label . '_is_fail_closed' );
        request_ledger_check( $claim instanceof IARF_Request_Idempotency_Claim && $db->rows[ $claim->id() ] === $before, $label . '_preserves_processing_row' );
    }

    foreach ( [ 'state_race' => 'ambiguous', 'token_race' => 'concurrent-owner-token' ] as $label => $new_value ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'retryable-' . $label );
        $claim = $store->claim( $actor + 4, $operation, $key, $payload );
        $id = $claim instanceof IARF_Request_Idempotency_Claim ? $claim->id() : 0;
        $db->enqueue( 'delete', [ 'result' => false ] );
        if ( $claim instanceof IARF_Request_Idempotency_Claim ) {
            if ( 'state_race' === $label ) $db->rows[ $id ]['state'] = $new_value;
            else $db->rows[ $id ]['claim_token'] = $new_value;
        }
        $before = $id > 0 ? $db->rows[ $id ] : [];
        $released = $claim instanceof IARF_Request_Idempotency_Claim ? $store->release_without_effects( $claim ) : true;
        request_ledger_check( false === $released && $id > 0 && $db->rows[ $id ] === $before, $label . '_fallback_compare_and_swap_preserves_raced_row' );
    }

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $deleted_key = request_ledger_key( 'retryable-delete-diagnostic-persisted' );
    $claim = $store->claim( $actor + 5, $operation, $deleted_key, $payload );
    $deleted_id = $claim instanceof IARF_Request_Idempotency_Claim ? $claim->id() : 0;
    $db->enqueue( 'delete', [ 'result' => false, 'persist' => true, 'error' => 'private SQL driver text' ] );
    $deleted_release = $claim instanceof IARF_Request_Idempotency_Claim ? $store->release_without_effects( $claim ) : true;
    request_ledger_check( false === $deleted_release && $deleted_id > 0 && ! isset( $db->rows[ $deleted_id ] ), 'diagnostic_delete_persisted_is_reported_failed_and_fallback_zero_is_not_success' );
    $after_delete_claim = $store->claim( $actor + 5, $operation, $deleted_key, $payload );
    request_ledger_check( $after_delete_claim instanceof IARF_Request_Idempotency_Claim && $after_delete_claim->is_fresh() && $after_delete_claim->id() !== $deleted_id, 'same_key_claims_after_delete_persisted_despite_diagnostic' );

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $fallback_key = request_ledger_key( 'retryable-fallback-diagnostic-persisted' );
    $claim = $store->claim( $actor + 6, $operation, $fallback_key, $payload );
    $fallback_id = $claim instanceof IARF_Request_Idempotency_Claim ? $claim->id() : 0;
    $db->enqueue( 'delete', [ 'result' => false ] );
    $db->enqueue( 'update', [ 'result' => 1, 'persist' => true, 'error' => 'private SQL driver text' ] );
    $fallback_release = $claim instanceof IARF_Request_Idempotency_Claim ? $store->release_without_effects( $claim ) : true;
    request_ledger_check( false === $fallback_release && $fallback_id > 0 && 'retryable' === $db->rows[ $fallback_id ]['state'], 'diagnostic_fallback_persisted_is_reported_failed' );
    $after_fallback_claim = $store->claim( $actor + 6, $operation, $fallback_key, $payload );
    request_ledger_check( $after_fallback_claim instanceof IARF_Request_Idempotency_Claim && $after_fallback_claim->is_fresh() && $after_fallback_claim->id() === $fallback_id && $claim instanceof IARF_Request_Idempotency_Claim && $after_fallback_claim->token() !== $claim->token(), 'same_key_recovers_after_fallback_persisted_despite_diagnostic' );

    foreach ( [ 'retry_cas_zero' => [ 'result' => 0 ], 'retry_update_false' => [ 'result' => false, 'error' => 'private SQL driver text' ] ] as $label => $control ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'retryable-' . $label );
        $id = request_ledger_seed( $actor + 7, $operation, $key, $payload, [ 'state' => 'retryable', 'lease_expires_at' => null ] );
        $before = $db->rows[ $id ]; $db->enqueue( 'update', $control );
        $result = $store->claim( $actor + 7, $operation, $key, $payload );
        request_ledger_check( is_wp_error( $result ), $label . '_does_not_return_fresh_claim' );
        request_ledger_check( is_wp_error( $result ) && ( 'retry_cas_zero' === $label ? 'idempotency_in_progress' === $result->get_error_code() : 'idempotency_unavailable' === $result->get_error_code() ), $label . '_uses_required_error' );
        request_ledger_check( $db->rows[ $id ] === $before, $label . '_preserves_retryable_row' );
    }

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $read_key = request_ledger_key( 'retryable-readback-fault' );
    $read_id = request_ledger_seed( $actor + 8, $operation, $read_key, $payload, [ 'state' => 'retryable', 'lease_expires_at' => null ] );
    $db->enqueue( 'get_row', [ 'skip' => 1, 'return' => null, 'error' => 'private read diagnostic' ] );
    $read_result = $store->claim( $actor + 8, $operation, $read_key, $payload );
    request_ledger_check( is_wp_error( $read_result ) && 'idempotency_unavailable' === $read_result->get_error_code(), 'retry_readback_failure_is_fail_closed' );
    request_ledger_check( 'processing' === $db->rows[ $read_id ]['state'], 'retry_readback_failure_does_not_report_fresh_owner' );

    $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $token_key = request_ledger_key( 'retryable-token-race' );
    $token_id = request_ledger_seed( $actor + 9, $operation, $token_key, $payload, [ 'state' => 'retryable', 'lease_expires_at' => null ] );
    $db->enqueue( 'get_row', [ 'skip' => 1 ] );
    $db->enqueue( 'update', [ 'after' => static function( $database ) use ( $token_id ) { $database->rows[ $token_id ]['claim_token'] = 'concurrent-retry-owner-token'; } ] );
    $token_result = $store->claim( $actor + 9, $operation, $token_key, $payload );
    request_ledger_check( is_wp_error( $token_result ) && 'idempotency_unavailable' === $token_result->get_error_code(), 'retry_token_race_is_fail_closed' );
    request_ledger_check( 'processing' === $db->rows[ $token_id ]['state'] && 'concurrent-retry-owner-token' === $db->rows[ $token_id ]['claim_token'], 'retry_token_race_readback_preserves_concurrent_owner' );

    foreach ( [ 'completed', 'checkpointed', 'ambiguous' ] as $state ) {
        $db = request_ledger_next_db(); $store = $GLOBALS['request_ledger_store']; $key = request_ledger_key( 'retryable-never-' . $state );
        $claim = $store->claim( $actor + 10, $operation, $key, $payload );
        if ( ! ( $claim instanceof IARF_Request_Idempotency_Claim ) ) {
            request_ledger_check( false, 'retryable_never_' . $state . '_claim_created' );
            continue;
        }
        if ( 'completed' === $state ) $store->complete( $claim, [ 'saved' => true ] );
        if ( 'checkpointed' === $state ) $store->checkpoint( $claim, [ 'saved' => true ] );
        if ( 'ambiguous' === $state ) $store->mark_ambiguous( $claim );
        $before = $db->rows[ $claim->id() ];
        $released = $store->release_without_effects( $claim );
        request_ledger_check( false === $released && $db->rows[ $claim->id() ] === $before && $state === $db->rows[ $claim->id() ]['state'], 'retryable_never_' . $state . '_is_not_reclassified' );
    }
}

$available_cases = [
    'healthy' => 'request_ledger_case_healthy',
    'claim_zero' => 'request_ledger_case_claim_zero',
    'claim_unverified' => 'request_ledger_case_claim_unverified',
    'transition_diagnostic' => 'request_ledger_case_transition_diagnostic',
    'complete_fallback_fault' => 'request_ledger_case_complete_fallback_fault',
    'expired_delete_fault' => 'request_ledger_case_expired_delete_fault',
    'recover_read_fault' => 'request_ledger_case_recover_read_fault',
    'release_zero' => 'request_ledger_case_release_zero',
    'retryable_release' => 'request_ledger_case_retryable_release',
];
$selected = [];
foreach ( $argv as $argument ) if ( str_starts_with( $argument, '--case=' ) ) $selected[] = substr( $argument, 7 );
if ( [] === $selected ) $selected = array_keys( $available_cases );
foreach ( $selected as $name ) if ( ! isset( $available_cases[ $name ] ) ) { fwrite( STDERR, "Unknown request ledger fixture case.\n" ); exit( 2 ); }
$GLOBALS['request_ledger_case_results'] = [];
foreach ( $selected as $name ) request_ledger_run_case( $name, $available_cases[ $name ] );

$report = [
    'root' => rtrim( $root, DIRECTORY_SEPARATOR ),
    'class_loaded' => class_exists( 'IARF_Request_Idempotency_Store' ),
    'passed' => [] === $GLOBALS['request_ledger_failures'],
    'assertions' => $GLOBALS['request_ledger_assertions'],
    'failures' => $GLOBALS['request_ledger_failures'],
    'cases' => $GLOBALS['request_ledger_case_results'],
];
echo json_encode( $report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
exit( $report['passed'] ? 0 : 1 );
