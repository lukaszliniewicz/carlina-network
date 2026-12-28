<?php

declare(strict_types=1);

/**
 * Transaction behavior for the actual LMS language registry service.
 *
 * This is an isolated wpdb fixture. Its row snapshots model the expected flow
 * for assertions; they do not demonstrate transactional rollback on a real DB.
 */

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

if ( ! class_exists( 'WP_Error' ) ) {
    final class WP_Error {
        private string $code;
        private string $message;
        private $data;

        public function __construct( string $code = '', string $message = '', $data = '' ) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code(): string {
            return $this->code;
        }

        public function get_error_message(): string {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ): string {
        $value = strip_tags( (string) $value );
        $value = preg_replace( '/[\r\n\t ]+/u', ' ', $value );
        return trim( (string) $value );
    }
}

if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ): string {
        return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
    }
}

const IARF_REGISTRY_TABLE = 'wp_iarf_content_languages';
const IARF_REGISTRY_LOOKUP_PREFIX = 'SELECT * FROM wp_iarf_content_languages WHERE language_code = ';
const IARF_REGISTRY_READBACK_SQL = 'SELECT language_code, english_name, native_name, text_direction, youtube_code, enabled, is_default, sort_order FROM wp_iarf_content_languages  ORDER BY sort_order ASC, language_code ASC';
const IARF_REGISTRY_DEFAULT_SQL = 'SELECT language_code FROM wp_iarf_content_languages WHERE enabled = 1 AND is_default = 1 ORDER BY sort_order ASC, language_code ASC LIMIT 1';
const IARF_REGISTRY_CLEAR_SQL = 'UPDATE wp_iarf_content_languages SET date_modified = CASE WHEN is_default = 1 THEN UTC_TIMESTAMP() ELSE date_modified END, is_default = 0';

final class IARF_Registry_Unexpected_Exception {
    public string $class;
    public string $message;

    public function __construct( Throwable $error ) {
        $this->class = get_class( $error );
        $this->message = $error->getMessage();
    }
}

/** Strict fake: only the exact operations exercised by this service are accepted. */
final class IARF_Language_Registry_Transaction_DB {
    public string $prefix = 'wp_';
    public array $events = [];
    public array $rows = [];
    public bool $poison_successful_readback = false;
	/**
	 * Return modeled rows with a failed native read diagnostic.
	 *
	 * @var bool
	 */
	public bool $stale_readback_error = false;
	/**
	 * Operations observed by the real transaction-control helper.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $probe_events = array();
	/**
	 * Last diagnostic from the most recent database operation.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/**
	 * Current error-suppression setting.
	 *
	 * @var bool
	 */
	public bool $suppression = false;

    private array $results;
    private ?array $transaction_snapshot = null;
    private string $case_name;
	/**
	 * Current generated transaction-probe savepoint.
	 *
	 * @var string|null
	 */
	private ?string $probe_savepoint_name = null;

    public function __construct( string $case_name, array $rows, array $results = [], bool $poison_successful_readback = false ) {
        $this->case_name = $case_name;
        $this->results = $results;
        $this->poison_successful_readback = $poison_successful_readback;
        foreach ( $rows as $row ) {
            $row = $this->database_row( $row );
            $this->rows[$row['language_code']] = $row;
        }
    }

	/**
	 * Prepare the strict fixture's supported SQL placeholders.
	 *
	 * @param string $query SQL format string.
	 * @param mixed  ...$args Placeholder values.
	 * @throws RuntimeException Invalid or unsupported placeholder inputs.
	 * @return string Prepared SQL statement.
	 */
	public function prepare( string $query, ...$args ): string {
		$arg_index = 0;
		$prepared  = preg_replace_callback(
			'/%([dsi])/',
			function ( array $placeholder ) use ( $args, &$arg_index, $query ): string {
				if ( ! array_key_exists( $arg_index, $args ) ) {
					throw new RuntimeException( 'wpdb prepare received fewer arguments than placeholders.' );
				}
				$arg = $args[ $arg_index++ ];
				if ( 'i' === $placeholder[1] ) {
					if ( ! is_string( $arg ) || ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/D', $arg ) ) {
						throw new RuntimeException( 'wpdb prepare received an invalid identifier.' );
					}
					$prepared_identifier = '`' . $arg . '`';
					$this->record_probe(
						array(
							'op'         => 'prepare',
							'sql'        => $query,
							'identifier' => $arg,
							'result'     => $prepared_identifier,
						)
					);
					return $prepared_identifier;
				}
				return 'd' === $placeholder[1]
					? (string) (int) $arg
					: "'" . str_replace( "'", "''", (string) $arg ) . "'";
			},
			$query
		);
		if ( ! is_string( $prepared ) || count( $args ) !== $arg_index ) {
			throw new RuntimeException( 'wpdb prepare received unsupported placeholders or extra arguments.' );
		}
		return $prepared;
	}

    public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			if ( ARRAY_A !== $output ) {
				throw new RuntimeException( 'Unexpected SHOW ERRORS output format.' );
			}
			$result           = array( 'Code' => 1305 );
			$this->last_error = '';
			$this->record_probe(
				array(
					'op'     => 'get_row',
					'sql'    => $query,
					'result' => $result,
				)
			);
			return $result;
		}
        if ( ARRAY_A !== $output || ! str_starts_with( $query, IARF_REGISTRY_LOOKUP_PREFIX ) ) {
            throw new RuntimeException( 'Unknown get_row operation: ' . $query );
        }
        $quoted = substr( $query, strlen( IARF_REGISTRY_LOOKUP_PREFIX ) );
        if ( ! preg_match( "/^'((?:''|[^'])*)'$/", $quoted, $matches ) ) {
            throw new RuntimeException( 'Unexpected language registry lookup SQL: ' . $query );
        }
        $language = str_replace( "''", "'", $matches[1] );
        $result = $this->rows[$language] ?? null;
        $this->record( [ 'op' => 'get_row', 'sql' => $query, 'result' => $result ] );
        return $result;
    }

    public function get_results( string $query, $output = null ): array {
        if ( ARRAY_A !== $output || IARF_REGISTRY_READBACK_SQL !== $query ) {
            throw new RuntimeException( 'Unknown get_results operation: ' . $query );
        }
        if ( $this->poison_successful_readback ) {
            $this->record( [ 'op' => 'get_results', 'sql' => $query, 'result' => 'POISONED' ] );
            throw new RuntimeException( 'Successful registry readback was attempted after a forced save failure.' );
        }
        $rows = array_values( $this->rows );
        usort( $rows, static function ( array $left, array $right ): int {
            $order = (int) $left['sort_order'] <=> (int) $right['sort_order'];
            return 0 !== $order ? $order : strcmp( $left['language_code'], $right['language_code'] );
        } );
        $columns = [ 'language_code', 'english_name', 'native_name', 'text_direction', 'youtube_code', 'enabled', 'is_default', 'sort_order' ];
        $rows = array_map( static function ( array $row ) use ( $columns ): array {
            $projected = [];
            foreach ( $columns as $column ) $projected[$column] = $row[$column] ?? null;
            return $projected;
        }, $rows );
		$this->last_error = $this->stale_readback_error ? 'Synthetic registry read failure.' : '';
        $this->record( [ 'op' => 'get_results', 'sql' => $query, 'result' => $rows ] );
        return $rows;
    }

    public function get_var( string $query ) {
		if ( 'SELECT @@session.autocommit' === $query ) {
			$result = array_key_exists( 'autocommit', $this->results ) ? $this->results['autocommit'] : 1;
			if ( ! in_array( $result, array( 1, '1', null ), true ) ) {
				throw new RuntimeException( 'Unexpected session autocommit result.' );
			}
			$this->record_probe(
				array(
					'op'     => 'get_var',
					'sql'    => $query,
					'result' => $result,
				)
			);
			return $result;
		}
        if ( IARF_REGISTRY_DEFAULT_SQL !== $query ) {
            throw new RuntimeException( 'Unknown get_var operation: ' . $query );
        }
        $default = null;
        foreach ( $this->rows as $row ) {
            if ( '1' === $row['enabled'] && '1' === $row['is_default'] ) {
                if ( null === $default || (int) $row['sort_order'] < (int) $this->rows[$default]['sort_order'] ) {
                    $default = $row['language_code'];
                }
            }
        }
        $this->record( [ 'op' => 'get_var', 'sql' => $query, 'result' => $default ] );
        return $default;
    }

    public function query( string $query ) {
		if ( preg_match( '/^SAVEPOINT `(iarf_course_lifecycle_probe_[a-f0-9]{32})`$/D', $query, $matches ) ) {
			if ( null !== $this->probe_savepoint_name ) {
				throw new RuntimeException( 'A transaction-control savepoint is already active.' );
			}
			$this->probe_savepoint_name = $matches[1];
			$this->last_error           = '';
			$this->record_probe(
				array(
					'op'     => 'query',
					'sql'    => $query,
					'name'   => $matches[1],
					'result' => 0,
				)
			);
			return 0;
		}
		if ( preg_match( '/^RELEASE SAVEPOINT `(iarf_course_lifecycle_probe_[a-f0-9]{32})`$/D', $query, $matches ) ) {
			if ( $matches[1] !== $this->probe_savepoint_name ) {
				throw new RuntimeException( 'Transaction-control savepoint names did not match.' );
			}
			$result                     = null !== $this->transaction_snapshot ? 0 : false;
			$this->last_error           = false === $result ? 'Synthetic missing savepoint diagnostic.' : '';
			$this->probe_savepoint_name = null;
			$this->record_probe(
				array(
					'op'     => 'query',
					'sql'    => $query,
					'name'   => $matches[1],
					'result' => $result,
				)
			);
			return $result;
		}
        if ( 'START TRANSACTION' === $query ) {
            $result = $this->configured_result( 'start' );
            $this->record( [ 'op' => 'query', 'sql' => $query, 'result' => $result ] );
            if ( false !== $result ) $this->transaction_snapshot = $this->rows;
            return $result;
        }
        if ( IARF_REGISTRY_CLEAR_SQL === $query ) {
            $result = $this->configured_result( 'default_clear' );
            $this->record( [
                'op' => 'query',
                'sql' => $query,
                'table' => IARF_REGISTRY_TABLE,
                'data' => [ 'is_default' => 0 ],
                'where' => null,
                'result' => $result,
            ] );
            if ( false !== $result ) {
                foreach ( $this->rows as &$row ) $row['is_default'] = '0';
                unset( $row );
            }
            return $result;
        }
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $query ) {
            $result = $this->configured_result( 'commit' );
            $this->record( [ 'op' => 'query', 'sql' => $query, 'result' => $result ] );
            if ( false !== $result ) $this->transaction_snapshot = null;
            return $result;
        }
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $query || 'ROLLBACK' === $query ) {
            $this->record( [ 'op' => 'query', 'sql' => $query, 'result' => $this->configured_result( 'rollback' ) ] );
            if ( null !== $this->transaction_snapshot ) {
                $this->rows = $this->transaction_snapshot;
                $this->transaction_snapshot = null;
            }
            return $this->configured_result( 'rollback' );
        }
        throw new RuntimeException( 'Unknown query operation: ' . $query );
    }

	/**
	 * Model wpdb error suppression and return the prior state.
	 *
	 * @param bool $value Requested error suppression state.
	 * @return bool Previous error suppression state.
	 */
	public function suppress_errors( bool $value = true ): bool {
		$previous          = $this->suppression;
		$this->suppression = $value;
		$this->record_probe(
			array(
				'op'       => 'suppress_errors',
				'value'    => $value,
				'previous' => $previous,
			)
		);
		return $previous;
	}

    public function insert( string $table, array $data ) {
        if ( IARF_REGISTRY_TABLE !== $table ) throw new RuntimeException( 'Unknown insert table: ' . $table );
        $result = $this->configured_result( 'insert' );
        $this->record( [ 'op' => 'insert', 'table' => $table, 'data' => $data, 'where' => null, 'result' => $result ] );
        if ( false !== $result ) {
            $row = $this->database_row( $data );
            $this->rows[$row['language_code']] = $row;
        }
        return $result;
    }

    public function update( string $table, array $data, array $where ) {
        if ( IARF_REGISTRY_TABLE !== $table || [ 'language_code' ] !== array_keys( $where ) ) {
            throw new RuntimeException( 'Unknown update operation for table or where clause.' );
        }
        $result = $this->configured_result( 'update' );
        $this->record( [ 'op' => 'update', 'table' => $table, 'data' => $data, 'where' => $where, 'result' => $result ] );
        $language = (string) $where['language_code'];
        if ( false !== $result && 0 !== $result && isset( $this->rows[$language] ) ) {
            $this->rows[$language] = $this->database_row( array_merge( $this->rows[$language], $data ) );
        }
        return $result;
    }

    private function configured_result( string $operation ) {
        return $this->results[$operation] ?? 1;
    }

    private function database_row( array $row ): array {
        foreach ( [ 'enabled', 'is_default', 'sort_order' ] as $field ) {
            if ( array_key_exists( $field, $row ) ) $row[$field] = (string) (int) $row[$field];
        }
        return $row;
    }

    private function record( array $event ): void {
        $this->events[] = $event;
        $GLOBALS['iarf_registry_transaction_traces'][$this->case_name] = $this->events;
    }

	/**
	 * Record transaction-helper observations outside the business trace.
	 *
	 * @param array $event Helper operation event.
	 * @return void
	 */
	private function record_probe( array $event ): void {
		$this->probe_events[] = $event;
	}
}

function iarf_registry_assert( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}

function iarf_registry_assert_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) );
    }
}

function iarf_registry_trace_event( string $op, ?string $sql = null, array $write = [] ): array {
    $event = [ 'op' => $op ];
    if ( null !== $sql ) $event['sql'] = $sql;
    foreach ( [ 'table', 'data', 'where' ] as $field ) {
        if ( array_key_exists( $field, $write ) ) $event[$field] = $write[$field];
    }
    return $event;
}

function iarf_registry_assert_trace( IARF_Language_Registry_Transaction_DB $wpdb, array $expected ): void {
    $actual = [];
    foreach ( $wpdb->events as $event ) {
        $write = [];
        if ( 'query' === $event['op'] ) {
            foreach ( [ 'table', 'data', 'where' ] as $field ) {
                if ( array_key_exists( $field, $event ) ) $write[$field] = $event[$field];
            }
        }
        $actual[] = iarf_registry_trace_event( $event['op'], $event['sql'] ?? null, $write );
    }
    iarf_registry_assert_same( $expected, $actual, 'Database operation order or SQL/write payload differed.' );
}

function iarf_registry_assert_write_events( IARF_Language_Registry_Transaction_DB $wpdb, array $expected ): void {
    $actual = [];
    foreach ( $wpdb->events as $event ) {
        if ( in_array( $event['op'], [ 'insert', 'update' ], true ) ) {
            // The registry stamps its own dates in UTC; each stamp is checked as the write time, not as payload.
            $data = $event['data'];
            foreach ( [ 'date_created', 'date_modified' ] as $stamp ) {
                if ( ! array_key_exists( $stamp, $data ) ) continue;
                iarf_registry_assert_same( true, abs( strtotime( (string) $data[ $stamp ] . ' UTC' ) - time() ) <= 120, $stamp . ' is the UTC time of the write.' );
                unset( $data[ $stamp ] );
            }
            $actual[] = [ 'op' => $event['op'], 'table' => $event['table'], 'data' => $data, 'where' => $event['where'] ];
        }
    }
    iarf_registry_assert_same( $expected, $actual, 'Write table, payload, or where clause differed.' );
}

function iarf_registry_assert_error( $result ): void {
    iarf_registry_assert( $result instanceof WP_Error, 'Expected a WP_Error for a failed registry save.' );
    iarf_registry_assert_same( 'content_language_save_failed', $result->get_error_code(), 'Unexpected registry save error code.' );
    $data = $result->get_error_data();
    iarf_registry_assert( is_array( $data ) && 500 === ( $data['status'] ?? null ), 'Registry save error status was not 500.' );
}

function iarf_registry_assert_row( $result, array $expected ): void {
    iarf_registry_assert( is_array( $result ), 'Expected a registry row result.' );
    iarf_registry_assert_same( $expected, $result, 'Returned/read-back registry row differed.' );
}

function iarf_registry_row( string $code, string $english, string $native, string $direction, string $youtube, int $enabled, int $default, int $order ): array {
    return [
        'language_code' => $code,
        'english_name' => $english,
        'native_name' => $native,
        'text_direction' => $direction,
        'youtube_code' => $youtube,
        'enabled' => $enabled,
        'is_default' => $default,
        'sort_order' => $order,
    ];
}

function iarf_registry_invoke_save( IARF_LMS_Localization_Service $service, string $language, array $params, bool $creating ) {
    try {
        return $service->save_registry_language( $language, $params, $creating );
    } catch ( Throwable $error ) {
        return new IARF_Registry_Unexpected_Exception( $error );
    }
}

function iarf_registry_case_names(): array {
	return array(
		'normal_create',
		'normal_update',
		'normal_make_default',
		'zero_start_commit_success',
		'zero_default_clear_success',
		'zero_update_success',
		'failed_start',
		'failed_default_clear',
		'failed_insert',
		'failed_update',
		'failed_commit_insert',
		'failed_commit_default_update',
		'cache_readback_snapshot',
		'stale_readback_refused',
		'foreign_active_save_refused',
		'unknown_state_save_refused',
	);
}

function iarf_registry_run_case( string $case ): void {
    $lookup = static function ( string $language ): string {
        return IARF_REGISTRY_LOOKUP_PREFIX . "'" . str_replace( "'", "''", $language ) . "'";
    };
    $make_service = static function ( IARF_Language_Registry_Transaction_DB $db ): IARF_LMS_Localization_Service {
        $GLOBALS['wpdb'] = $db;
        return new IARF_LMS_Localization_Service();
    };
    $existing_rows = static function ( bool $english_default = false, int $polish_enabled = 1 ): array {
        return [
            iarf_registry_row( 'en', 'English', 'English', 'ltr', 'en', 1, $english_default ? 1 : 0, 0 ),
            iarf_registry_row( 'pl', 'Polish', 'Polski', 'ltr', 'pl', $polish_enabled, 0, 7 ),
        ];
    };
    $create_params = [
        'english_name' => ' <strong>Polish</strong> ',
        'native_name' => ' <em>Polski</em> ',
    ];

    switch ( $case ) {
        case 'normal_create': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, [] );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, ' PL_pl ', $create_params, true );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl-PL' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'insert' ),
				iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
                iarf_registry_trace_event( 'get_results', IARF_REGISTRY_READBACK_SQL ),
            ] );
            iarf_registry_assert_write_events( $db, [ [
                'op' => 'insert',
                'table' => IARF_REGISTRY_TABLE,
                'data' => [
                    'language_code' => 'pl-PL',
                    'text_direction' => 'ltr',
                    'youtube_code' => 'pl',
                    'enabled' => 1,
                    'is_default' => 0,
                    'sort_order' => 0,
                    'english_name' => 'Polish',
                    'native_name' => 'Polski',
                ],
                'where' => null,
            ] ] );
            iarf_registry_assert_row( $result, [
                'language_code' => 'pl-PL',
                'english_name' => 'Polish',
                'native_name' => 'Polski',
                'text_direction' => 'ltr',
                'youtube_code' => 'pl',
                'enabled' => true,
                'is_default' => false,
                'sort_order' => 0,
            ] );
            iarf_registry_assert_same( '1', $db->events[4]['result'][0]['enabled'], 'Readback fixture did not return database-style string values.' );
            iarf_registry_assert_same( '0', $db->events[4]['result'][0]['is_default'], 'Readback fixture default flag was unexpected.' );
            iarf_registry_assert_same( '0', $db->events[4]['result'][0]['sort_order'], 'Readback fixture sort order was unexpected.' );
            return;
        }
        case 'normal_update': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows() );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', [ 'english_name' => ' <strong>Revised Polish</strong> ', 'sort_order' => '13' ], false );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'update' ),
				iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
                iarf_registry_trace_event( 'get_results', IARF_REGISTRY_READBACK_SQL ),
            ] );
            iarf_registry_assert_write_events( $db, [ [
                'op' => 'update',
                'table' => IARF_REGISTRY_TABLE,
                'data' => [ 'english_name' => 'Revised Polish', 'sort_order' => 13 ],
                'where' => [ 'language_code' => 'pl' ],
            ] ] );
            iarf_registry_assert_row( $result, [
                'language_code' => 'pl',
                'english_name' => 'Revised Polish',
                'native_name' => 'Polski',
                'text_direction' => 'ltr',
                'youtube_code' => 'pl',
                'enabled' => true,
                'is_default' => false,
                'sort_order' => 13,
            ] );
            return;
        }
        case 'normal_make_default': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows( true, 0 ) );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', [ 'is_default' => true ], false );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'query', IARF_REGISTRY_CLEAR_SQL, [ 'table' => IARF_REGISTRY_TABLE, 'data' => [ 'is_default' => 0 ], 'where' => null ] ),
                iarf_registry_trace_event( 'update' ),
				iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
                iarf_registry_trace_event( 'get_results', IARF_REGISTRY_READBACK_SQL ),
            ] );
            iarf_registry_assert_write_events( $db, [ [
                'op' => 'update',
                'table' => IARF_REGISTRY_TABLE,
                'data' => [ 'is_default' => 1, 'enabled' => 1 ],
                'where' => [ 'language_code' => 'pl' ],
            ] ] );
            iarf_registry_assert_row( $result, [
                'language_code' => 'pl',
                'english_name' => 'Polish',
                'native_name' => 'Polski',
                'text_direction' => 'ltr',
                'youtube_code' => 'pl',
                'enabled' => true,
                'is_default' => true,
                'sort_order' => 7,
            ] );
            return;
        }
        case 'zero_start_commit_success': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, [], [ 'start' => 0, 'commit' => 0 ] );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', $create_params, true );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'insert' ),
				iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
                iarf_registry_trace_event( 'get_results', IARF_REGISTRY_READBACK_SQL ),
            ] );
            iarf_registry_assert_write_events( $db, [ [
                'op' => 'insert',
                'table' => IARF_REGISTRY_TABLE,
                'data' => [
                    'language_code' => 'pl',
                    'text_direction' => 'ltr',
                    'youtube_code' => 'pl',
                    'enabled' => 1,
                    'is_default' => 0,
                    'sort_order' => 0,
                    'english_name' => 'Polish',
                    'native_name' => 'Polski',
                ],
                'where' => null,
            ] ] );
            iarf_registry_assert( ! $result instanceof WP_Error, 'A zero-result START/COMMIT should succeed.' );
            iarf_registry_assert_same( 'pl', $result['language_code'] ?? null, 'Zero-result START/COMMIT lost the saved language.' );
            return;
        }
        case 'zero_default_clear_success': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows( false ) , [ 'default_clear' => 0 ] );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', [ 'is_default' => true ], false );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'query', IARF_REGISTRY_CLEAR_SQL, [ 'table' => IARF_REGISTRY_TABLE, 'data' => [ 'is_default' => 0 ], 'where' => null ] ),
                iarf_registry_trace_event( 'update' ),
				iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
                iarf_registry_trace_event( 'get_results', IARF_REGISTRY_READBACK_SQL ),
            ] );
            iarf_registry_assert_write_events( $db, [ [
                'op' => 'update',
                'table' => IARF_REGISTRY_TABLE,
                'data' => [ 'is_default' => 1, 'enabled' => 1 ],
                'where' => [ 'language_code' => 'pl' ],
            ] ] );
            iarf_registry_assert( ! $result instanceof WP_Error, 'A zero-result default clear should succeed.' );
            iarf_registry_assert_same( true, $result['is_default'] ?? null, 'Zero-result default clear did not read back the selected default.' );
            return;
        }
        case 'zero_update_success': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows(), [ 'update' => 0 ] );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', [ 'english_name' => 'Polish' ], false );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'update' ),
				iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
                iarf_registry_trace_event( 'get_results', IARF_REGISTRY_READBACK_SQL ),
            ] );
            iarf_registry_assert_write_events( $db, [ [
                'op' => 'update',
                'table' => IARF_REGISTRY_TABLE,
                'data' => [ 'english_name' => 'Polish' ],
                'where' => [ 'language_code' => 'pl' ],
            ] ] );
            iarf_registry_assert_row( $result, [
                'language_code' => 'pl',
                'english_name' => 'Polish',
                'native_name' => 'Polski',
                'text_direction' => 'ltr',
                'youtube_code' => 'pl',
                'enabled' => true,
                'is_default' => false,
                'sort_order' => 7,
            ] );
            return;
        }
        case 'failed_start': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows(), [ 'start' => false ], true );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', [ 'is_default' => true ], false );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
            ] );
            iarf_registry_assert_write_events( $db, [] );
            iarf_registry_assert_error( $result );
            return;
        }
        case 'failed_default_clear': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows( true ), [ 'default_clear' => false ], true );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', [ 'is_default' => true ], false );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'query', IARF_REGISTRY_CLEAR_SQL, [ 'table' => IARF_REGISTRY_TABLE, 'data' => [ 'is_default' => 0 ], 'where' => null ] ),
				iarf_registry_trace_event( 'query', 'ROLLBACK AND NO CHAIN NO RELEASE' ),
            ] );
            iarf_registry_assert_write_events( $db, [] );
            iarf_registry_assert_error( $result );
            return;
        }
        case 'failed_insert': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, [], [ 'insert' => false ], true );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', $create_params, true );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'insert' ),
				iarf_registry_trace_event( 'query', 'ROLLBACK AND NO CHAIN NO RELEASE' ),
            ] );
            iarf_registry_assert_write_events( $db, [ [
                'op' => 'insert',
                'table' => IARF_REGISTRY_TABLE,
                'data' => [
                    'language_code' => 'pl',
                    'text_direction' => 'ltr',
                    'youtube_code' => 'pl',
                    'enabled' => 1,
                    'is_default' => 0,
                    'sort_order' => 0,
                    'english_name' => 'Polish',
                    'native_name' => 'Polski',
                ],
                'where' => null,
            ] ] );
            iarf_registry_assert_error( $result );
            return;
        }
        case 'failed_update': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows( true ), [ 'update' => false ], true );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', [ 'is_default' => true ], false );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'query', IARF_REGISTRY_CLEAR_SQL, [ 'table' => IARF_REGISTRY_TABLE, 'data' => [ 'is_default' => 0 ], 'where' => null ] ),
                iarf_registry_trace_event( 'update' ),
				iarf_registry_trace_event( 'query', 'ROLLBACK AND NO CHAIN NO RELEASE' ),
            ] );
            iarf_registry_assert_write_events( $db, [ [
                'op' => 'update',
                'table' => IARF_REGISTRY_TABLE,
                'data' => [ 'is_default' => 1, 'enabled' => 1 ],
                'where' => [ 'language_code' => 'pl' ],
            ] ] );
            iarf_registry_assert_error( $result );
            return;
        }
        case 'failed_commit_insert': {
            $db = new IARF_Language_Registry_Transaction_DB( $case, [], [ 'commit' => false ], true );
            $service = $make_service( $db );
            $result = iarf_registry_invoke_save( $service, 'pl', $create_params, true );
            iarf_registry_assert_trace( $db, [
                iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
                iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
                iarf_registry_trace_event( 'insert' ),
				iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
				iarf_registry_trace_event( 'query', 'ROLLBACK AND NO CHAIN NO RELEASE' ),
            ] );
            iarf_registry_assert_write_events( $db, [ [
                'op' => 'insert',
                'table' => IARF_REGISTRY_TABLE,
                'data' => [
                    'language_code' => 'pl',
                    'text_direction' => 'ltr',
                    'youtube_code' => 'pl',
                    'enabled' => 1,
                    'is_default' => 0,
                    'sort_order' => 0,
                    'english_name' => 'Polish',
                    'native_name' => 'Polski',
                ],
                'where' => null,
            ] ] );
            iarf_registry_assert_error( $result );
            return;
        }
		case 'failed_commit_default_update':
			$db              = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows( true ), array( 'commit' => false ), true );
			$service         = $make_service( $db );
			$initial_default = $service->get_default_language();
			$result          = iarf_registry_invoke_save( $service, 'pl', array( 'is_default' => true ), false );
			$after_failure   = $service->get_default_language();
			iarf_registry_assert_trace(
				$db,
				array(
					iarf_registry_trace_event( 'get_var', IARF_REGISTRY_DEFAULT_SQL ),
					iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
					iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
					iarf_registry_trace_event(
						'query',
						IARF_REGISTRY_CLEAR_SQL,
						array(
							'table' => IARF_REGISTRY_TABLE,
							'data'  => array( 'is_default' => 0 ),
							'where' => null,
						)
					),
					iarf_registry_trace_event( 'update' ),
					iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
					iarf_registry_trace_event( 'query', 'ROLLBACK AND NO CHAIN NO RELEASE' ),
				)
			);
			iarf_registry_assert_write_events(
				$db,
				array(
					array(
						'op'    => 'update',
						'table' => IARF_REGISTRY_TABLE,
						'data'  => array(
							'is_default' => 1,
							'enabled'    => 1,
						),
						'where' => array( 'language_code' => 'pl' ),
					),
				)
			);
			iarf_registry_assert_same( 'en', $initial_default, 'The failed-save case did not warm the original default.' );
			iarf_registry_assert_same( 'en', $after_failure, 'A rejected commit changed the cached default after its modeled rollback.' );
			iarf_registry_assert_error( $result );
			return;
		case 'cache_readback_snapshot':
			$db                   = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows( true ) );
			$service              = $make_service( $db );
			$initial_default      = $service->get_default_language();
			$result               = iarf_registry_invoke_save( $service, 'pl', array( 'is_default' => true ), false );
			$same_service_default = $service->get_default_language();
			$cached_default       = $service->get_default_language();
			$selection            = $service->resolve_language_selection( '', 'en', array( array( 'language' => 'en' ), array( 'language' => 'pl' ) ) );
			$fresh_service        = $make_service( $db );
			$fresh_default        = $fresh_service->get_default_language();
			iarf_registry_assert_same( 'pl', $same_service_default, 'The saving service did not read the committed default.' );
			iarf_registry_assert_trace(
				$db,
				array(
					iarf_registry_trace_event( 'get_var', IARF_REGISTRY_DEFAULT_SQL ),
					iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
					iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
					iarf_registry_trace_event(
						'query',
						IARF_REGISTRY_CLEAR_SQL,
						array(
							'table' => IARF_REGISTRY_TABLE,
							'data'  => array( 'is_default' => 0 ),
							'where' => null,
						)
					),
					iarf_registry_trace_event( 'update' ),
					iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
					iarf_registry_trace_event( 'get_results', IARF_REGISTRY_READBACK_SQL ),
					iarf_registry_trace_event( 'get_var', IARF_REGISTRY_DEFAULT_SQL ),
					iarf_registry_trace_event( 'get_var', IARF_REGISTRY_DEFAULT_SQL ),
				)
			);
			iarf_registry_assert_write_events(
				$db,
				array(
					array(
						'op'    => 'update',
						'table' => IARF_REGISTRY_TABLE,
						'data'  => array(
							'is_default' => 1,
							'enabled'    => 1,
						),
						'where' => array( 'language_code' => 'pl' ),
					),
				)
			);
			iarf_registry_assert_same( 'en', $initial_default, 'The initial service did not cache the original default.' );
			iarf_registry_assert( ! $result instanceof WP_Error, 'The registry change should succeed.' );
			iarf_registry_assert_same( 'pl', $cached_default, 'The refreshed default was not retained in the request cache.' );
			iarf_registry_assert_same( 'pl', $selection['requested_language'], 'The saving service selected the previous default language.' );
			iarf_registry_assert_same( 'pl', $selection['resolved_language'], 'The saving service did not resolve the newly selected default.' );
			iarf_registry_assert_same( 'pl', $fresh_default, 'A new service did not read the changed registry default.' );
			iarf_registry_assert_same(
				array( 'en', 'pl', 'pl' ),
				array_values(
					array_map(
						static fn( array $event ) => $event['result'],
						array_filter( $db->events, static fn( array $event ) => 'get_var' === $event['op'] )
					)
				),
				'Default SELECT results or count differed.'
			);
			return;
		case 'stale_readback_refused':
			$db                       = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows( true ) );
			$service                  = $make_service( $db );
			$initial_default          = $service->get_default_language();
			$db->stale_readback_error = true;
			$result                   = iarf_registry_invoke_save( $service, 'pl', array( 'is_default' => true ), false );
			iarf_registry_assert_error( $result );
			iarf_registry_assert_same( 'Saved language could not be read.', $result->get_error_message(), 'Read failure changed the existing response.' );
			iarf_registry_assert_same( 'Synthetic registry read failure.', $db->last_error, 'The completed read did not retain its failure diagnostic.' );
			$same_service_default = $service->get_default_language();
			iarf_registry_assert_same( 'en', $initial_default, 'The read-failure case did not warm the original default.' );
			iarf_registry_assert_same( 'pl', $same_service_default, 'A postcommit read failure retained the old cached default.' );
			iarf_registry_assert_same( '0', $db->rows['en']['is_default'], 'The committed previous default was unexpectedly restored.' );
			iarf_registry_assert_same( '1', $db->rows['pl']['is_default'], 'The committed new default was unexpectedly reverted.' );
			iarf_registry_assert_trace(
				$db,
				array(
					iarf_registry_trace_event( 'get_var', IARF_REGISTRY_DEFAULT_SQL ),
					iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ),
					iarf_registry_trace_event( 'query', 'START TRANSACTION' ),
					iarf_registry_trace_event(
						'query',
						IARF_REGISTRY_CLEAR_SQL,
						array(
							'table' => IARF_REGISTRY_TABLE,
							'data'  => array( 'is_default' => 0 ),
							'where' => null,
						)
					),
					iarf_registry_trace_event( 'update' ),
					iarf_registry_trace_event( 'query', 'COMMIT AND NO CHAIN NO RELEASE' ),
					iarf_registry_trace_event( 'get_results', IARF_REGISTRY_READBACK_SQL ),
					iarf_registry_trace_event( 'get_var', IARF_REGISTRY_DEFAULT_SQL ),
				)
			);
			iarf_registry_assert_write_events(
				$db,
				array(
					array(
						'op'    => 'update',
						'table' => IARF_REGISTRY_TABLE,
						'data'  => array(
							'is_default' => 1,
							'enabled'    => 1,
						),
						'where' => array( 'language_code' => 'pl' ),
					),
				)
			);
			return;
		case 'foreign_active_save_refused':
			$original_rows = $existing_rows();
			$db            = new IARF_Language_Registry_Transaction_DB( $case, $original_rows );
			$service       = $make_service( $db );
			$original_row  = $db->rows['pl'];
			$start_result  = $db->query( 'START TRANSACTION' );
			iarf_registry_assert_same( 1, $start_result, 'Caller transaction did not start.' );
			$pending_result = $db->update(
				IARF_REGISTRY_TABLE,
				array( 'english_name' => 'Pending caller edit' ),
				array( 'language_code' => 'pl' )
			);
			iarf_registry_assert_same( 1, $pending_result, 'Caller transaction did not stage its registry update.' );
			$pending_row      = $db->rows['pl'];
			$db->events       = array();
			$db->probe_events = array();
			$GLOBALS['iarf_registry_transaction_traces'][ $case ] = array();

			$result = iarf_registry_invoke_save( $service, 'pl', array( 'english_name' => 'Blocked save' ), false );
			iarf_registry_assert_error( $result );
			iarf_registry_assert_same( 'Could not start language save.', $result->get_error_message(), 'Foreign transaction refusal changed the existing error message.' );
			iarf_registry_assert_trace( $db, array( iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ) ) );
			iarf_registry_assert_write_events( $db, array() );
			iarf_registry_assert_same( $pending_row, $db->rows['pl'], 'Foreign transaction refusal changed the caller-pending row.' );
			iarf_registry_assert_same(
				array( 'get_var', 'suppress_errors', 'prepare', 'query', 'prepare', 'query', 'suppress_errors', 'suppress_errors' ),
				array_column( $db->probe_events, 'op' ),
				'The real helper transaction probe was not fully observed.'
			);
			$probe_queries = array_values(
				array_filter(
					$db->probe_events,
					static function ( array $event ): bool {
						return 'query' === ( $event['op'] ?? null );
					}
				)
			);
			iarf_registry_assert_same( 2, count( $probe_queries ), 'The helper did not issue exactly one SAVEPOINT and RELEASE pair.' );
			iarf_registry_assert_same( $probe_queries[0]['name'], $probe_queries[1]['name'], 'The helper released a different savepoint name.' );
			iarf_registry_assert_same( 0, $probe_queries[0]['result'], 'SAVEPOINT did not return the expected native zero result.' );
			iarf_registry_assert_same( 0, $probe_queries[1]['result'], 'Active RELEASE SAVEPOINT did not return the expected native zero result.' );
			iarf_registry_assert_same( false, $db->suppression, 'The helper did not restore the prior suppression setting.' );
			iarf_registry_assert_same(
				true,
				( new IARF_Database_Transaction_Control( $db ) )->transaction_state(),
				'The caller transaction was not still active after save refusal.'
			);
			iarf_registry_assert_same( 1, $db->query( 'ROLLBACK' ), 'Caller rollback failed after the refused save.' );
			iarf_registry_assert_same( $original_row, $db->rows['pl'], 'Caller rollback did not restore its own earlier row preimage.' );
			return;
		case 'unknown_state_save_refused':
			$db                 = new IARF_Language_Registry_Transaction_DB( $case, $existing_rows(), array( 'autocommit' => null ), true );
			$service            = $make_service( $db );
			$rows_before        = $db->rows;
			$suppression_before = $db->suppression;

			$result = iarf_registry_invoke_save( $service, 'pl', array( 'english_name' => 'Blocked save' ), false );
			iarf_registry_assert_error( $result );
			iarf_registry_assert_same( 'Could not start language save.', $result->get_error_message(), 'Unknown transaction state changed the existing error message.' );
			iarf_registry_assert_trace( $db, array( iarf_registry_trace_event( 'get_row', $lookup( 'pl' ) ) ) );
			iarf_registry_assert_write_events( $db, array() );
			iarf_registry_assert_same( $rows_before, $db->rows, 'Unknown transaction state changed registry rows.' );
			iarf_registry_assert_same( array( 'get_var' ), array_column( $db->probe_events, 'op' ), 'Unknown state did not stop after the autocommit observation.' );
			iarf_registry_assert_same( null, $db->probe_events[0]['result'], 'Unknown-state fixture did not return a native null autocommit result.' );
			iarf_registry_assert_same( $suppression_before, $db->suppression, 'Unknown-state refusal changed error suppression.' );
			iarf_registry_assert_same( '', $db->last_error, 'Unknown-state refusal left a database diagnostic.' );
			return;
    }

    throw new RuntimeException( 'Unknown test case: ' . $case );
}

$case_argument = null;
$service_argument = null;
$report_argument = null;
foreach ( array_slice( $argv, 1 ) as $argument ) {
    if ( str_starts_with( $argument, '--case=' ) ) {
        $case_argument = substr( $argument, strlen( '--case=' ) );
    } elseif ( str_starts_with( $argument, '--service=' ) ) {
        $service_argument = substr( $argument, strlen( '--service=' ) );
    } elseif ( str_starts_with( $argument, '--report=' ) ) {
        $report_argument = substr( $argument, strlen( '--report=' ) );
    } else {
        fwrite( STDERR, "Unknown argument: {$argument}\n" );
        exit( 2 );
    }
}

$service_path = $service_argument ?? dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';
if ( ! str_starts_with( $service_path, DIRECTORY_SEPARATOR ) || ! is_file( $service_path ) ) {
    fwrite( STDERR, "--service must name an existing absolute PHP file.\n" );
    exit( 2 );
}
$service_path = realpath( $service_path );
if ( false === $service_path ) {
    fwrite( STDERR, "Could not resolve service file.\n" );
    exit( 2 );
}

require_once $service_path;
if ( ! class_exists( 'IARF_LMS_Localization_Service' ) ) {
    fwrite( STDERR, "The selected service file did not define IARF_LMS_Localization_Service.\n" );
    exit( 2 );
}

$case_names = null === $case_argument ? iarf_registry_case_names() : [ $case_argument ];
if ( count( array_diff( $case_names, iarf_registry_case_names() ) ) > 0 ) {
    fwrite( STDERR, "Unknown --case. Supported cases: " . implode( ', ', iarf_registry_case_names() ) . "\n" );
    exit( 2 );
}

if ( null !== $report_argument ) {
    if ( ! str_starts_with( $report_argument, DIRECTORY_SEPARATOR ) || '' === basename( $report_argument ) || ! is_dir( dirname( $report_argument ) ) ) {
        fwrite( STDERR, "--report must name a file beneath an existing directory using an absolute path.\n" );
        exit( 2 );
    }
}

$GLOBALS['iarf_registry_transaction_traces'] = [];
$outcomes = [];
foreach ( $case_names as $case ) {
    try {
        iarf_registry_run_case( $case );
        $outcomes[$case] = [ 'status' => 'passed' ];
        fwrite( STDOUT, "PASS {$case}\n" );
    } catch ( Throwable $error ) {
        $outcomes[$case] = [ 'status' => 'failed', 'error' => $error->getMessage() ];
        fwrite( STDERR, "FAIL {$case}: {$error->getMessage()}\n" );
    }
}

$summary = [
    'service_path' => $service_path,
    'service_sha256' => hash_file( 'sha256', $service_path ),
    'php_version' => PHP_VERSION,
    'cases' => $outcomes,
    'traces' => $GLOBALS['iarf_registry_transaction_traces'],
    'fixture_limit' => 'The strict wpdb fixture records operations and simulates row snapshots; it does not verify real database rollback.',
];
$summary_path = null;
if ( null !== $report_argument ) {
    $encoded = json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
    if ( false === $encoded || false === file_put_contents( $report_argument, $encoded . "\n" ) ) {
        fwrite( STDERR, "Could not write the explicitly requested query trace report.\n" );
        exit( 2 );
    }
    $summary_path = $report_argument;
}
if ( null !== $summary_path ) fwrite( STDOUT, "Trace summary: {$summary_path}\n" );
exit( count( array_filter( $outcomes, static fn( array $outcome ): bool => 'failed' === $outcome['status'] ) ) > 0 ? 1 : 0 );
