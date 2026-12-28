<?php

declare(strict_types=1);


if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/tests/fixtures/wp/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private string $code;
		private string $message;
		private $data;
		public function __construct( string $code = '', string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}

$GLOBALS['registration_attempt_store_options'] = [];
$GLOBALS['registration_attempt_store_events'] = [];
$GLOBALS['registration_attempt_store_dbdelta_calls'] = [];

function get_option( string $name, $default = false ) {
	$GLOBALS['registration_attempt_store_events'][] = [ 'kind' => 'get_option', 'name' => $name ];
	return $GLOBALS['registration_attempt_store_options'][ $name ] ?? $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
	$database = $GLOBALS['wpdb'] ?? null;
	$GLOBALS['registration_attempt_store_events'][] = [
		'kind' => 'update_option',
		'name' => $name,
		'value' => $value,
		'autoload' => $autoload,
		'schema_readbacks' => is_object( $database ) ? $database->schema_readbacks : -1,
	];
	$GLOBALS['registration_attempt_store_options'][ $name ] = $value;
	return true;
}

function dbDelta( string $sql ): array {
	$GLOBALS['registration_attempt_store_dbdelta_calls'][] = $sql;
	$database = $GLOBALS['wpdb'] ?? null;
	if ( ! $database instanceof RegistrationAttemptFakeDatabase ) {
		throw new RuntimeException( 'Fixture dbDelta requires its fake database.' );
	}
	$database->apply_schema_from_delta( $sql );
	return [];
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-attempt-store.php';

final class RegistrationAttemptFakeBackend {
	public bool $table_exists = false;
	public array $columns = [];
	public array $indexes = [];
	public string $engine = 'InnoDB';
	public array $rows = [];
	public array $locks = [];
	public array $lock_counts = [];

	public function install_expected_schema( string $table ): void {
		$this->table_exists = true;
		$this->engine = 'InnoDB';
		$this->columns = [
			[ 'Field' => 'key_hash', 'Type' => 'char(64)', 'Null' => 'NO', 'Key' => 'PRI', 'Default' => null, 'Extra' => '' ],
			[ 'Field' => 'payload_hash', 'Type' => 'char(64)', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '' ],
			[ 'Field' => 'schema_revision', 'Type' => 'char(64)', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '' ],
			[ 'Field' => 'state', 'Type' => 'varchar(24)', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '' ],
			[ 'Field' => 'signup_id', 'Type' => 'bigint(20) unsigned', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => '' ],
			[ 'Field' => 'user_id', 'Type' => 'bigint(20) unsigned', 'Null' => 'NO', 'Key' => 'MUL', 'Default' => '0', 'Extra' => '' ],
			[ 'Field' => 'created_at', 'Type' => 'datetime', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '' ],
			[ 'Field' => 'updated_at', 'Type' => 'datetime', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '' ],
		];
		$this->indexes = [
			[ 'Key_name' => 'PRIMARY', 'Column_name' => 'key_hash', 'Seq_in_index' => '1', 'Non_unique' => '0' ],
			[ 'Key_name' => 'user_id', 'Column_name' => 'user_id', 'Seq_in_index' => '1', 'Non_unique' => '1' ],
		];
	}
}

final class RegistrationAttemptFakeDatabase {
	public string $prefix = 'wp_';
	public string $dbname = 'registration_attempt_fixture';
	public $last_error = '';
	public $autocommit = '1';
	public bool $error_suppression = false;
	public bool $transaction_open = false;
	public int $schema_readbacks = 0;
	public int $write_count = 0;
	public int $query_count = 0;
	public array $queries = [];
	public array $write_sql = [];
	public array $faults = [];
	public array $calls_by_kind = [];
	private RegistrationAttemptFakeBackend $backend;
	private int $connection_id;
	private ?array $pending_prepare = null;
	private ?int $diagnostic_code = null;

	public function __construct( RegistrationAttemptFakeBackend $backend, int $connection_id = 41, array $faults = [] ) {
		$this->backend = $backend;
		$this->connection_id = $connection_id;
		$this->faults = $faults;
	}

	public function suppress_errors( $suppress = true ): bool {
		$previous = $this->error_suppression;
		if ( true === ( $this->faults['restore_suppression_failure'] ?? false ) && false === $suppress ) {
			return $previous;
		}
		$this->error_suppression = (bool) $suppress;
		return $previous;
	}

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
	}

	public function prepare( string $format, ...$arguments ) {
		$this->count_call( 'prepare' );
		if ( true === ( $this->faults['prepare_failure'] ?? false ) ) {
			$this->last_error = '';
			return false;
		}
		$index = 0;
		$query = preg_replace_callback(
			'/%([sid])/',
			function( array $match ) use ( $arguments, &$index ): string {
				if ( ! array_key_exists( $index, $arguments ) ) {
					throw new RuntimeException( 'Missing fixture query argument.' );
				}
				$value = $arguments[ $index++ ];
				if ( 'd' === $match[1] ) {
					return (string) (int) $value;
				}
				if ( 'i' === $match[1] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				return "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$format
		);
		if ( ! is_string( $query ) || $index !== count( $arguments ) ) {
			throw new RuntimeException( 'Malformed fixture prepared query.' );
		}
		$this->pending_prepare = [ 'format' => $format, 'arguments' => $arguments, 'query' => $query ];
		return $query;
	}

	public function get_var( string $query ) {
		$this->count_call( 'get_var' );
		$this->query_count++;
		$this->queries[] = $query;
		$this->diagnostic_code = null;
		$prepared = $this->consume_prepared( $query );
		if ( 'SELECT @@session.autocommit' === $query ) {
			if ( isset( $this->faults['autocommit_diagnostic'] ) ) {
				$this->last_error = (string) $this->faults['autocommit_diagnostic'];
			}
			return array_key_exists( 'autocommit_result', $this->faults ) ? $this->faults['autocommit_result'] : $this->autocommit;
		}
		if ( 'SELECT CONNECTION_ID()' === $query ) {
			if ( true === ( $this->faults['connection_id_error'] ?? false ) ) {
				$this->last_error = 'fixture connection identity diagnostic';
				return null;
			}
			return $this->faults['connection_id_result'] ?? $this->connection_id;
		}
		if ( null === $prepared ) {
			throw new RuntimeException( 'Unexpected scalar query: ' . $query );
		}
		if ( str_starts_with( $prepared['format'], 'SELECT IS_USED_LOCK(' ) ) {
			return $this->lock_owner_result( (string) $prepared['arguments'][0] );
		}
		if ( str_starts_with( $prepared['format'], 'SELECT GET_LOCK(' ) ) {
			$name = (string) $prepared['arguments'][0];
			if ( ! str_contains( $prepared['format'], ', 5)' ) ) {
				throw new RuntimeException( 'The fixture saw a named-lock wait other than five seconds.' );
			}
			if ( array_key_exists( 'get_lock_result', $this->faults ) ) {
				$result = $this->faults['get_lock_result'];
				if ( in_array( $result, [ 1, '1' ], true ) && ! isset( $this->backend->locks[ $name ] ) ) {
					$this->backend->locks[ $name ] = $this->connection_id;
					$this->backend->lock_counts[ $name ] = 1;
				}
				return $result;
			}
			if ( isset( $this->backend->locks[ $name ] ) && $this->backend->locks[ $name ] !== $this->connection_id ) {
				return 0;
			}
			$this->backend->locks[ $name ] = $this->connection_id;
			$this->backend->lock_counts[ $name ] = ( $this->backend->lock_counts[ $name ] ?? 0 ) + 1;
			return 1;
		}
		if ( str_starts_with( $prepared['format'], 'SELECT RELEASE_LOCK(' ) ) {
			$name = (string) $prepared['arguments'][0];
			if ( array_key_exists( 'release_lock_result', $this->faults ) ) {
				$result = $this->faults['release_lock_result'];
				if ( in_array( $result, [ 1, '1' ], true ) && ( $this->backend->locks[ $name ] ?? null ) === $this->connection_id ) {
					unset( $this->backend->locks[ $name ], $this->backend->lock_counts[ $name ] );
				}
				return $result;
			}
			if ( ( $this->backend->locks[ $name ] ?? null ) !== $this->connection_id ) {
				return null;
			}
			$count = $this->backend->lock_counts[ $name ] ?? 1;
			if ( $count > 1 ) {
				$this->backend->lock_counts[ $name ] = $count - 1;
			} else {
				unset( $this->backend->locks[ $name ], $this->backend->lock_counts[ $name ] );
			}
			return 1;
		}
		if ( str_starts_with( $prepared['format'], 'SELECT ENGINE FROM information_schema.TABLES' ) ) {
			$this->schema_readbacks++;
			if ( true === ( $this->faults['engine_diagnostic'] ?? false ) ) {
				$this->last_error = 'fixture engine diagnostic';
			}
			if ( ! $this->backend->table_exists ) {
				return null;
			}
			return $this->faults['engine_result'] ?? $this->backend->engine;
		}
		throw new RuntimeException( 'Unexpected scalar prepared query: ' . $query );
	}

	public function get_results( string $query, $output = null ) {
		$this->count_call( 'get_results' );
		$this->query_count++;
		$this->queries[] = $query;
		$prepared = $this->consume_prepared( $query );
		if ( null === $prepared ) {
			throw new RuntimeException( 'Unexpected rows query: ' . $query );
		}
		if ( str_starts_with( $prepared['format'], 'SHOW COLUMNS FROM ' ) ) {
			$this->schema_readbacks++;
			if ( true === ( $this->faults['columns_diagnostic'] ?? false ) ) {
				$this->last_error = 'fixture column diagnostic';
			}
			return $this->backend->table_exists ? $this->backend->columns : false;
		}
		if ( str_starts_with( $prepared['format'], 'SHOW INDEX FROM ' ) ) {
			$this->schema_readbacks++;
			if ( true === ( $this->faults['indexes_diagnostic'] ?? false ) ) {
				$this->last_error = 'fixture index diagnostic';
			}
			return $this->backend->table_exists ? $this->backend->indexes : false;
		}
		throw new RuntimeException( 'Unexpected results query: ' . $query );
	}

	public function get_row( string $query, $output = null ) {
		$this->count_call( 'get_row' );
		$this->query_count++;
		$this->queries[] = $query;
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			return [ 'Code' => $this->diagnostic_code ?? 1305 ];
		}
		$prepared = $this->consume_prepared( $query );
		if ( true === ( $this->faults['throw_on_row'] ?? false ) ) {
			throw new RuntimeException( 'fixture exception containing private database detail' );
		}
		if ( null === $prepared || ! str_starts_with( $prepared['format'], 'SELECT key_hash, payload_hash, schema_revision' ) ) {
			throw new RuntimeException( 'Unexpected record query: ' . $query );
		}
		if ( true === ( $this->faults['row_false'] ?? false ) ) {
			return false;
		}
		if ( true === ( $this->faults['row_diagnostic'] ?? false ) ) {
			$this->last_error = 'fixture private row diagnostic';
		}
		$key_hash = (string) $prepared['arguments'][1];
		$row = $this->backend->rows[ $key_hash ] ?? null;
		if ( null !== $row && is_callable( $this->faults['row_transform'] ?? null ) ) {
			$row = ( $this->faults['row_transform'] )( $row );
		}
		return $row;
	}

	public function query( string $query ) {
		$this->count_call( 'query' );
		$this->query_count++;
		$this->queries[] = $query;
		$prepared = $this->consume_prepared( $query );
		$format = is_array( $prepared ) ? $prepared['format'] : $query;
		if ( is_string( $format ) && str_starts_with( $format, 'SAVEPOINT ' ) ) {
			return 0;
		}
		if ( is_string( $format ) && str_starts_with( $format, 'RELEASE SAVEPOINT ' ) ) {
			if ( $this->transaction_open ) {
				return 0;
			}
			$this->last_error = 'No active transaction in fixture.';
			$this->diagnostic_code = 1305;
			return false;
		}
		if ( is_string( $format ) && str_starts_with( $format, 'INSERT INTO ' ) && is_array( $prepared ) ) {
			$this->write_count++;
			$this->write_sql[] = $query;
			if ( true === ( $this->faults['throw_on_insert'] ?? false ) ) {
				throw new RuntimeException( 'fixture exception containing private database detail' );
			}
			if ( true === ( $this->faults['insert_false'] ?? false ) ) {
				return false;
			}
			[ , $key_hash, $payload_hash, $revision, $state, $signup_id, $user_id, $created_at, $updated_at ] = $prepared['arguments'];
			if ( isset( $this->backend->rows[ $key_hash ] ) ) {
				$this->last_error = 'Duplicate fixture key.';
				return false;
			}
			$this->backend->rows[ $key_hash ] = [
				'key_hash' => (string) $key_hash,
				'payload_hash' => (string) $payload_hash,
				'schema_revision' => (string) $revision,
				'state' => (string) $state,
				'signup_id' => (string) $signup_id,
				'user_id' => (string) $user_id,
				'created_at' => (string) $created_at,
				'updated_at' => (string) $updated_at,
			];
			if ( true === ( $this->faults['insert_diagnostic_after_write'] ?? false ) ) {
				$this->last_error = 'fixture write diagnostic';
			}
			return true === ( $this->faults['insert_false_after_write'] ?? false ) ? false : 1;
		}
		if ( is_string( $format ) && str_starts_with( $format, 'UPDATE ' ) && is_array( $prepared ) ) {
			$this->write_count++;
			$this->write_sql[] = $query;
			if ( true === ( $this->faults['throw_on_update'] ?? false ) ) {
				throw new RuntimeException( 'fixture exception containing private database detail' );
			}
			if ( true === ( $this->faults['update_false'] ?? false ) ) {
				return false;
			}
			[ , $next_state, $next_signup_id, $next_user_id, $updated_at, $key_hash, $payload_hash, $revision, $prior_state, $prior_signup_id, $prior_user_id, $created_at, $prior_updated_at ] = $prepared['arguments'];
			if ( true === ( $this->faults['stale_before_update'] ?? false ) ) {
				$this->backend->rows[ $key_hash ]['updated_at'] = '2020-01-01 00:00:01';
			}
			$row = $this->backend->rows[ $key_hash ] ?? null;
			if ( ! is_array( $row ) || (string) $row['payload_hash'] !== (string) $payload_hash || (string) $row['schema_revision'] !== (string) $revision || (string) $row['state'] !== (string) $prior_state || (int) $row['signup_id'] !== (int) $prior_signup_id || (int) $row['user_id'] !== (int) $prior_user_id || (string) $row['created_at'] !== (string) $created_at || (string) $row['updated_at'] !== (string) $prior_updated_at ) {
				return true === ( $this->faults['stale_as_false'] ?? false ) ? false : 0;
			}
			$this->backend->rows[ $key_hash ]['state'] = (string) $next_state;
			$this->backend->rows[ $key_hash ]['signup_id'] = (string) $next_signup_id;
			$this->backend->rows[ $key_hash ]['user_id'] = (string) $next_user_id;
			$this->backend->rows[ $key_hash ]['updated_at'] = (string) $updated_at;
			if ( true === ( $this->faults['update_diagnostic_after_write'] ?? false ) ) {
				$this->last_error = 'fixture update diagnostic';
			}
			return 1;
		}
		throw new RuntimeException( 'Unexpected fixture write: ' . $query );
	}

	public function apply_schema_from_delta( string $sql ): void {
		if ( 1 !== preg_match( '/CREATE TABLE\s+([A-Za-z0-9_]+)\s*\((.*)\)\s+DEFAULT CHARACTER SET/is', $sql, $match ) ) {
			throw new RuntimeException( 'Unexpected attempt-store DDL.' );
		}
		$table = $match[1];
		if ( $table !== $this->prefix . 'iarf_registration_attempts' ) {
			throw new RuntimeException( 'Attempt-store DDL targeted an unexpected table.' );
		}
		$this->backend->install_expected_schema( $table );
	}

	public function set_wrong_schema( string $table, string $fault ): void {
		$this->backend->install_expected_schema( $table );
		if ( 'wrong_type' === $fault ) {
			$this->backend->columns[0]['Type'] = 'varchar(64)';
		} elseif ( 'extra_column' === $fault ) {
			$this->backend->columns[] = [ 'Field' => 'extra', 'Type' => 'varchar(10)', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '' ];
		} elseif ( 'wrong_primary' === $fault ) {
			$this->backend->indexes[0]['Column_name'] = 'payload_hash';
		} elseif ( 'missing_user_index' === $fault ) {
			array_pop( $this->backend->indexes );
		} elseif ( 'extra_index' === $fault ) {
			$this->backend->indexes[] = [ 'Key_name' => 'extra', 'Column_name' => 'state', 'Seq_in_index' => '1', 'Non_unique' => '1' ];
		} elseif ( 'wrong_engine' === $fault ) {
			$this->backend->engine = 'MyISAM';
		}
	}

	public function query_count_for( string $fragment ): int {
		return count( array_filter( $this->queries, static fn( string $query ): bool => str_contains( $query, $fragment ) ) );
	}

	private function count_call( string $kind ): void {
		$this->calls_by_kind[ $kind ] = ( $this->calls_by_kind[ $kind ] ?? 0 ) + 1;
	}

	private function consume_prepared( string $query ): ?array {
		if ( null === $this->pending_prepare ) {
			return null;
		}
		$prepared = $this->pending_prepare;
		$this->pending_prepare = null;
		if ( $query !== $prepared['query'] ) {
			throw new RuntimeException( 'Fixture prepared SQL did not match its query.' );
		}
		return $prepared;
	}

	private function lock_owner_result( string $name ) {
		$count = ( $this->calls_by_kind['is_used_lock'] ?? 0 ) + 1;
		$this->calls_by_kind['is_used_lock'] = $count;
		if ( ( $this->faults['is_used_lock_error_call'] ?? null ) === $count ) {
			$this->last_error = 'fixture lock ownership diagnostic';
			return null;
		}
		if ( ( $this->faults['is_used_lock_result_call'] ?? null ) === $count ) {
			return $this->faults['is_used_lock_result'] ?? false;
		}
		return $this->backend->locks[ $name ] ?? null;
	}
}

function registration_attempt_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function registration_attempt_error( $value, string $code, int $status, string $message ): WP_Error {
	registration_attempt_assert( is_wp_error( $value ), $message . ' (WP_Error)' );
	registration_attempt_assert( $value->get_error_code() === $code, $message . ' (code)' );
	registration_attempt_assert( $value->get_error_message() === $message, $message . ' (message)' );
	registration_attempt_assert( [ 'status' => $status ] === $value->get_error_data(), $message . ' (safe status-only data)' );
	return $value;
}

function registration_attempt_ready_fixture( int $connection_id = 41, array $faults = [] ): array {
	$backend = new RegistrationAttemptFakeBackend();
	$backend->install_expected_schema( 'wp_iarf_registration_attempts' );
	$database = new RegistrationAttemptFakeDatabase( $backend, $connection_id, $faults );
	$GLOBALS['wpdb'] = $database;
	$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
	$GLOBALS['registration_attempt_store_events'] = [];
	$GLOBALS['registration_attempt_store_dbdelta_calls'] = [];
	return [ $database, $backend, new IARF_Registration_Attempt_Store( $database ) ];
}

function registration_attempt_digest( string $letter ): string {
	return str_repeat( $letter, 64 );
}

function registration_attempt_lock_name( RegistrationAttemptFakeDatabase $database ): ?string {
	foreach ( $database->queries as $query ) {
		if ( 1 === preg_match( "/SELECT GET_LOCK\\('([^']+)', 5\\)/", $query, $match ) ) {
			return $match[1];
		}
	}
	return null;
}

$backend = new RegistrationAttemptFakeBackend();
$database = new RegistrationAttemptFakeDatabase( $backend );
$GLOBALS['wpdb'] = $database;
$GLOBALS['registration_attempt_store_options'] = [];
$GLOBALS['registration_attempt_store_events'] = [];
$GLOBALS['registration_attempt_store_dbdelta_calls'] = [];
$constructor = new IARF_Registration_Attempt_Store( $database );
$default_constructor = new IARF_Registration_Attempt_Store();
registration_attempt_assert( 0 === $database->query_count && [] === $GLOBALS['registration_attempt_store_events'] && [] === $GLOBALS['registration_attempt_store_dbdelta_calls'], 'Injected and lazy-default construction perform no storage I/O or DDL.' );
registration_attempt_assert( 'wp_iarf_registration_attempts' === IARF_Registration_Attempt_Store::table(), 'The table is derived from the active wpdb prefix.' );

$missing_ready = registration_attempt_error(
	$default_constructor->ready(),
	'registration_attempt_unavailable',
	503,
	'Registration is unavailable. Please try again.'
);
registration_attempt_assert( [] === $GLOBALS['registration_attempt_store_dbdelta_calls'], 'Readiness never installs a missing schema.' );
registration_attempt_assert( 0 === $database->write_count, 'Readiness performs no row writes.' );

$wrong_version_backend = new RegistrationAttemptFakeBackend();
$wrong_version_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
$wrong_version_db = new RegistrationAttemptFakeDatabase( $wrong_version_backend );
$GLOBALS['wpdb'] = $wrong_version_db;
$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '2' ];
$wrong_version_store = new IARF_Registration_Attempt_Store( $wrong_version_db );
registration_attempt_error( $wrong_version_store->ready(), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( 0 === $wrong_version_db->schema_readbacks && [] === $GLOBALS['registration_attempt_store_dbdelta_calls'], 'An unsupported schema version fails closed without repair.' );

foreach ( [ 'wrong_type', 'extra_column', 'wrong_primary', 'missing_user_index', 'extra_index', 'wrong_engine' ] as $schema_fault ) {
	$schema_backend = new RegistrationAttemptFakeBackend();
	$schema_db = new RegistrationAttemptFakeDatabase( $schema_backend );
	$schema_db->set_wrong_schema( 'wp_iarf_registration_attempts', $schema_fault );
	$GLOBALS['wpdb'] = $schema_db;
	$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
	$GLOBALS['registration_attempt_store_dbdelta_calls'] = [];
	$schema_store = new IARF_Registration_Attempt_Store( $schema_db );
	registration_attempt_error( $schema_store->ready(), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
	registration_attempt_assert( [] === $GLOBALS['registration_attempt_store_dbdelta_calls'], 'Readiness does not repair incompatible schema: ' . $schema_fault );
}

$install_backend = new RegistrationAttemptFakeBackend();
$install_db = new RegistrationAttemptFakeDatabase( $install_backend );
$GLOBALS['wpdb'] = $install_db;
$GLOBALS['registration_attempt_store_options'] = [];
$GLOBALS['registration_attempt_store_events'] = [];
$GLOBALS['registration_attempt_store_dbdelta_calls'] = [];
$install_store = new IARF_Registration_Attempt_Store( $install_db );
registration_attempt_assert( true === $install_store->install_schema(), 'Explicit schema installation verifies its readback before publishing the version.' );
registration_attempt_assert( 1 === count( $GLOBALS['registration_attempt_store_dbdelta_calls'] ), 'Explicit installation calls dbDelta exactly once.' );
registration_attempt_assert( str_contains( $GLOBALS['registration_attempt_store_dbdelta_calls'][0], 'ENGINE=InnoDB' ), 'Installation explicitly selects the required transactional engine.' );
registration_attempt_assert( '1' === ( $GLOBALS['registration_attempt_store_options']['iarf_registration_attempts_db_version'] ?? null ), 'The schema version is published after installation.' );
$option_update_events = array_values( array_filter( $GLOBALS['registration_attempt_store_events'], static fn( array $event ): bool => 'update_option' === $event['kind'] ) );
registration_attempt_assert( 1 === count( $option_update_events ) && false === $option_update_events[0]['autoload'], 'The schema version option is written with autoload disabled.' );
registration_attempt_assert( 3 === $option_update_events[0]['schema_readbacks'], 'Column, index and engine readback all precede version publication.' );
registration_attempt_assert( true === $install_store->ready(), 'The explicitly installed schema passes readiness.' );
registration_attempt_assert( false === $install_db->suppress_errors( false ), 'Successful schema installation and readiness restore initially disabled database-output suppression.' );
foreach ( $install_backend->columns as &$column ) {
	if ( in_array( $column['Field'], [ 'signup_id', 'user_id' ], true ) ) $column['Type'] = 'bigint unsigned';
}
unset( $column );
registration_attempt_assert( true === $install_store->ready(), 'MySQL integer metadata without display widths has the same required unsigned bigint type.' );
registration_attempt_assert( [] === $GLOBALS['registration_attempt_store_dbdelta_calls'] || 1 === count( $GLOBALS['registration_attempt_store_dbdelta_calls'] ), 'Readiness does not execute DDL.' );

$missing_table_backend = new RegistrationAttemptFakeBackend();
$missing_table_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
$missing_table_backend->table_exists = false;
$missing_table_db = new RegistrationAttemptFakeDatabase( $missing_table_backend );
$GLOBALS['wpdb'] = $missing_table_db;
$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
$missing_table_store = new IARF_Registration_Attempt_Store( $missing_table_db );
registration_attempt_error( $missing_table_store->ready(), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );

$column_diagnostic_backend = new RegistrationAttemptFakeBackend();
$column_diagnostic_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
$column_diagnostic_db = new RegistrationAttemptFakeDatabase( $column_diagnostic_backend, 41, [ 'columns_diagnostic' => true ] );
$GLOBALS['wpdb'] = $column_diagnostic_db;
$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
registration_attempt_error( ( new IARF_Registration_Attempt_Store( $column_diagnostic_db ) )->ready(), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );

// Claims and checkpoints are strictly inside a checked, idle-connection named lock.
[$database, $backend, $store] = registration_attempt_ready_fixture();
$key_hash = registration_attempt_digest( 'a' );
$payload_hash = registration_attempt_digest( 'b' );
$schema_revision = registration_attempt_digest( 'c' );
$before_claim = $database->write_count;
registration_attempt_error( $store->claim( $key_hash, $payload_hash, $schema_revision ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( $before_claim === $database->write_count, 'A claim without local lock ownership performs no row write.' );
registration_attempt_error( $store->read( $key_hash ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( true === $store->release(), 'Release without acquisition is a successful zero-query no-op.' );
$release_noop_queries = $database->query_count;
registration_attempt_assert( true === $store->release() && $release_noop_queries === $database->query_count, 'Repeated release without acquisition performs no queries.' );

registration_attempt_assert( true === $store->acquire( registration_attempt_digest( 'a' ) ), 'A ready idle connection acquires the installation lock.' );
$lock_name = registration_attempt_lock_name( $database );
registration_attempt_assert( is_string( $lock_name ) && strlen( $lock_name ) <= 64 && str_starts_with( $lock_name, 'iarf_reg_attempt_' ), 'The named lock is installation-specific and within MySQL’s 64-character limit.' );
registration_attempt_assert( ( $backend->locks[ $lock_name ] ?? null ) === 41, 'Successful acquisition reads back this connection as lock owner.' );
$get_lock_query_count = $database->query_count_for( 'GET_LOCK(' );
registration_attempt_error( $store->acquire( registration_attempt_digest( 'a' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( $get_lock_query_count === $database->query_count_for( 'GET_LOCK(' ), 'Nested acquisition by the owning instance is refused without another GET_LOCK.' );

$same_connection_store = new IARF_Registration_Attempt_Store( $database );
registration_attempt_error( $same_connection_store->acquire( registration_attempt_digest( 'a' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( $get_lock_query_count === $database->query_count_for( 'GET_LOCK(' ), 'A second store on the same connection cannot reenter the named lock.' );

$foreign_db = new RegistrationAttemptFakeDatabase( $backend, 77 );
$GLOBALS['wpdb'] = $database;
$foreign_store = new IARF_Registration_Attempt_Store( $foreign_db );
$before_foreign_writes = $foreign_db->write_count;
registration_attempt_error( $foreign_store->acquire( registration_attempt_digest( 'a' ) ), 'registration_busy', 409, 'Another registration is being processed. Please try again.' );
registration_attempt_assert( $before_foreign_writes === $foreign_db->write_count, 'A foreign lock owner prevents row writes.' );

registration_attempt_assert( true === $store->release(), 'The local owner releases its lock and verifies release.' );
registration_attempt_assert( ! isset( $backend->locks[ $lock_name ] ), 'Release clears the database lock.' );
$after_release_queries = $database->query_count;
registration_attempt_assert( true === $store->release() && $after_release_queries === $database->query_count, 'Release clears local ownership and is then a zero-query no-op.' );

$active_backend = new RegistrationAttemptFakeBackend();
$active_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
$active_db = new RegistrationAttemptFakeDatabase( $active_backend );
$active_db->transaction_open = true;
$GLOBALS['wpdb'] = $active_db;
$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
$active_store = new IARF_Registration_Attempt_Store( $active_db );
registration_attempt_error( $active_store->acquire( registration_attempt_digest( 'a' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( 0 === $active_db->query_count_for( 'GET_LOCK(' ), 'An active transaction is rejected before lock acquisition.' );

$unknown_tx_backend = new RegistrationAttemptFakeBackend();
$unknown_tx_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
$unknown_tx_db = new RegistrationAttemptFakeDatabase( $unknown_tx_backend );
$unknown_tx_db->autocommit = '0';
$GLOBALS['wpdb'] = $unknown_tx_db;
$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
$unknown_tx_store = new IARF_Registration_Attempt_Store( $unknown_tx_db );
registration_attempt_error( $unknown_tx_store->acquire( registration_attempt_digest( 'a' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( 0 === $unknown_tx_db->query_count_for( 'GET_LOCK(' ), 'Unknown transaction state fails closed before lock acquisition.' );

foreach ( [
	'connection_id_error' => [ 'connection_id_error' => true ],
	'lock_read_diagnostic' => [ 'is_used_lock_error_call' => 1 ],
	'get_lock_unknown' => [ 'get_lock_result' => null ],
] as $fault_name => $faults ) {
	$fault_backend = new RegistrationAttemptFakeBackend();
	$fault_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
	$fault_db = new RegistrationAttemptFakeDatabase( $fault_backend, 52, $faults );
	$GLOBALS['wpdb'] = $fault_db;
	$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
	$fault_store = new IARF_Registration_Attempt_Store( $fault_db );
	registration_attempt_error( $fault_store->acquire( registration_attempt_digest( 'a' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
	registration_attempt_assert( 0 === $fault_db->write_count, 'Lock fault ' . $fault_name . ' causes no row write.' );
}

$lock_cleanup_backend = new RegistrationAttemptFakeBackend();
$lock_cleanup_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
$lock_cleanup_db = new RegistrationAttemptFakeDatabase( $lock_cleanup_backend, 53, [ 'is_used_lock_result_call' => 2, 'is_used_lock_result' => false ] );
$GLOBALS['wpdb'] = $lock_cleanup_db;
$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
$lock_cleanup_store = new IARF_Registration_Attempt_Store( $lock_cleanup_db );
registration_attempt_error( $lock_cleanup_store->acquire( registration_attempt_digest( 'a' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
$cleanup_lock_name = registration_attempt_lock_name( $lock_cleanup_db );
registration_attempt_assert( is_string( $cleanup_lock_name ) && ! isset( $lock_cleanup_backend->locks[ $cleanup_lock_name ] ), 'Failed ownership readback cleans up the lock acquired by this connection.' );

$cleanup_retry_backend = new RegistrationAttemptFakeBackend();
$cleanup_retry_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
$cleanup_retry_db = new RegistrationAttemptFakeDatabase( $cleanup_retry_backend, 56, [ 'is_used_lock_result_call' => 2, 'is_used_lock_result' => false, 'release_lock_result' => 0 ] );
$GLOBALS['wpdb'] = $cleanup_retry_db;
$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
$cleanup_retry_store = new IARF_Registration_Attempt_Store( $cleanup_retry_db );
registration_attempt_error( $cleanup_retry_store->acquire( registration_attempt_digest( 'a' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
$cleanup_retry_name = registration_attempt_lock_name( $cleanup_retry_db );
registration_attempt_assert( is_string( $cleanup_retry_name ) && ( $cleanup_retry_backend->locks[ $cleanup_retry_name ] ?? null ) === 56, 'An unverified cleanup failure leaves the lock available for explicit retry.' );
$cleanup_retry_db->faults = [];
registration_attempt_assert( true === $cleanup_retry_store->release() && ! isset( $cleanup_retry_backend->locks[ $cleanup_retry_name ] ), 'The caller can release a lock after acquisition readback failed.' );

$suppression_backend = new RegistrationAttemptFakeBackend();
$suppression_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
$suppression_db = new RegistrationAttemptFakeDatabase( $suppression_backend, 54 );
$suppression_db->error_suppression = true;
$GLOBALS['wpdb'] = $suppression_db;
$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
$suppression_store = new IARF_Registration_Attempt_Store( $suppression_db );
$suppression_ready = $suppression_store->ready();
$suppression_after_ready = $suppression_db->suppress_errors( true );
registration_attempt_assert( true === $suppression_ready && true === $suppression_after_ready, 'Readiness restores the prior database-output suppression state.' );

// wpdb scalar results are strings in production, while query() returns row counts.
$string_lock_backend = new RegistrationAttemptFakeBackend();
$string_lock_backend->install_expected_schema( 'wp_iarf_registration_attempts' );
$string_lock_db = new RegistrationAttemptFakeDatabase( $string_lock_backend, 55, [ 'get_lock_result' => '1' ] );
$GLOBALS['wpdb'] = $string_lock_db;
$GLOBALS['registration_attempt_store_options'] = [ 'iarf_registration_attempts_db_version' => '1' ];
$string_lock_store = new IARF_Registration_Attempt_Store( $string_lock_db );
registration_attempt_assert( true === $string_lock_store->acquire( registration_attempt_digest( 'a' ) ), 'A successful GET_LOCK scalar returned as a string is accepted.' );
$string_lock_name = registration_attempt_lock_name( $string_lock_db );
registration_attempt_assert( is_string( $string_lock_name ) && $string_lock_name === 'iarf_reg_attempt_' . substr( hash( 'sha256', $string_lock_db->dbname . "\0wp_iarf_registration_attempts\0" . registration_attempt_digest( 'a' ) ), 0, 32 ), 'The lock name hashes the database name, the attempt table and the attempt key.' );
$string_lock_db->faults['release_lock_result'] = '1';
registration_attempt_assert( true === $string_lock_store->release() && ! isset( $string_lock_backend->locks[ $string_lock_name ] ), 'A successful RELEASE_LOCK scalar returned as a string is verified.' );

// Claim is a replay-safe insert of hashes only, with stable record shape and UTC timestamps.
[$claim_db, $claim_backend, $claim_store] = registration_attempt_ready_fixture( 61 );
$key_hash = registration_attempt_digest( 'a' );
$payload_hash = registration_attempt_digest( 'b' );
$schema_revision = registration_attempt_digest( 'c' );
registration_attempt_assert( true === $claim_store->acquire( registration_attempt_digest( 'a' ) ), 'Claim fixture acquires its mutex.' );
$claim = $claim_store->claim( $key_hash, $payload_hash, $schema_revision );
registration_attempt_assert( is_array( $claim ) && true === $claim['fresh'], 'A new digest tuple creates one fresh claim.' );
$record_keys = [ 'key_hash', 'payload_hash', 'schema_revision', 'state', 'signup_id', 'user_id', 'created_at', 'updated_at' ];
registration_attempt_assert( $record_keys === array_keys( $claim['record'] ), 'Claim returns the exact record keys in contract order.' );
registration_attempt_assert( $key_hash === $claim['record']['key_hash'] && $payload_hash === $claim['record']['payload_hash'] && $schema_revision === $claim['record']['schema_revision'], 'Only the supplied digests and revision are stored.' );
registration_attempt_assert( 'claimed' === $claim['record']['state'] && 0 === $claim['record']['signup_id'] && 0 === $claim['record']['user_id'], 'A fresh claim starts with zero IDs.' );
registration_attempt_assert( $claim['record']['created_at'] === $claim['record']['updated_at'] && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $claim['record']['created_at'] ), 'A fresh claim has one UTC-format creation/update timestamp.' );
registration_attempt_assert( 1 === $claim_db->write_count, 'Fresh claim inserts exactly one row.' );
$claim_sql = implode( "\n", $claim_db->write_sql );
$secret_marker = 'raw-request-password-or-activation-secret';
registration_attempt_assert( ! str_contains( $claim_sql, $secret_marker ), 'No raw request, password or activation secret is stored in SQL.' );
$replayed_claim = $claim_store->claim( $key_hash, $payload_hash, $schema_revision );
registration_attempt_assert( is_array( $replayed_claim ) && false === $replayed_claim['fresh'] && $claim['record'] === $replayed_claim['record'], 'An identical claim replays the existing record.' );
registration_attempt_assert( 1 === $claim_db->write_count, 'A replay does not write.' );
registration_attempt_error( $claim_store->claim( $key_hash, registration_attempt_digest( 'd' ), $schema_revision ), 'registration_attempt_conflict', 409, 'This registration request has changed. Reload the form before trying again.' );
registration_attempt_error( $claim_store->claim( $key_hash, $payload_hash, registration_attempt_digest( 'e' ) ), 'registration_attempt_conflict', 409, 'This registration request has changed. Reload the form before trying again.' );
registration_attempt_error( $claim_store->claim( strtoupper( $key_hash ), $payload_hash, $schema_revision ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
$read_claim = $claim_store->read( $key_hash );
registration_attempt_assert( $claim['record'] === $read_claim, 'Owned read returns the normalized persisted record.' );
$same_state_count = $claim_db->write_count;
registration_attempt_assert( $claim['record'] === $claim_store->checkpoint( $claim['record'], 'claimed' ), 'Same-state replay returns the current record.' );
registration_attempt_assert( $same_state_count === $claim_db->write_count, 'Same-state replay performs zero writes.' );
registration_attempt_error( $claim_store->checkpoint( $claim['record'], 'claimed', 1, 0 ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_assert( $same_state_count === $claim_db->write_count, 'An invalid same-state identity performs zero writes.' );

// Every allowed forward stage, stable IDs, created_at preservation and terminal checks.
$transition_record = $claim['record'];
$transitions = [
	[ 'signup_intent', null, null, 0, 0 ],
	[ 'signup_created', 731, null, 731, 0 ],
	[ 'activation_intent', null, null, 731, 0 ],
	[ 'activated', null, 842, 731, 842 ],
	[ 'profiles_saved', null, null, 731, 842 ],
	[ 'completed', null, null, 731, 842 ],
];
foreach ( $transitions as [ $next_state, $signup_id, $user_id, $expected_signup_id, $expected_user_id ] ) {
	$created_at = $transition_record['created_at'];
	$next_record = $claim_store->checkpoint( $transition_record, $next_state, $signup_id, $user_id );
	registration_attempt_assert( is_array( $next_record ) && $next_state === $next_record['state'], 'Allowed transition reaches ' . $next_state . '.' );
	registration_attempt_assert( $expected_signup_id === $next_record['signup_id'] && $expected_user_id === $next_record['user_id'], 'Transition preserves valid IDs for ' . $next_state . '.' );
	registration_attempt_assert( $created_at === $next_record['created_at'], 'Transition preserves created_at for ' . $next_state . '.' );
	$transition_record = $next_record;
}
$completed_write_count = $claim_db->write_count;
registration_attempt_assert( $transition_record === $claim_store->checkpoint( $transition_record, 'completed' ), 'A matching terminal state can be replayed.' );
registration_attempt_assert( $completed_write_count === $claim_db->write_count, 'Completed replay performs zero writes.' );
registration_attempt_error( $claim_store->checkpoint( $transition_record, 'completed', 731, 843 ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_error( $claim_store->checkpoint( $transition_record, 'ambiguous' ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_assert( $completed_write_count === $claim_db->write_count, 'Terminal or mismatched-ID attempts do not write.' );
registration_attempt_assert( true === $claim_store->release(), 'Transition fixture releases its mutex.' );

// Illegal, backward, identity-changing, and ambiguous transitions are bounded separately.
[$invalid_db, $invalid_backend, $invalid_store] = registration_attempt_ready_fixture( 62 );
registration_attempt_assert( true === $invalid_store->acquire( registration_attempt_digest( 'a' ) ), 'Invalid-transition fixture acquires its mutex.' );
$invalid_claim = $invalid_store->claim( registration_attempt_digest( 'f' ), registration_attempt_digest( '1' ), registration_attempt_digest( '2' ) );
registration_attempt_assert( is_array( $invalid_claim ), 'Invalid-transition fixture starts claimed.' );
$invalid_writes = $invalid_db->write_count;
registration_attempt_error( $invalid_store->checkpoint( $invalid_claim['record'], 'signup_created', 90 ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_error( $invalid_store->checkpoint( $invalid_claim['record'], 'completed' ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_assert( $invalid_writes === $invalid_db->write_count, 'Skipped and backward transitions do not write.' );
$signup_intent = $invalid_store->checkpoint( $invalid_claim['record'], 'signup_intent' );
registration_attempt_assert( is_array( $signup_intent ), 'Claim advances to signup_intent.' );
registration_attempt_error( $invalid_store->checkpoint( $signup_intent, 'claimed', 1, 0 ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
$retried_claim = $invalid_store->checkpoint( $signup_intent, 'claimed', 0, 0 );
registration_attempt_assert( is_array( $retried_claim ) && 'claimed' === $retried_claim['state'] && 0 === $retried_claim['signup_id'] && 0 === $retried_claim['user_id'], 'A known preinsert failure can return signup_intent to claimed with both IDs zero.' );
$retry_intent = $invalid_store->checkpoint( $retried_claim, 'signup_intent' );
registration_attempt_assert( is_array( $retry_intent ) && 'signup_intent' === $retry_intent['state'], 'A retried claim can begin a fresh signup intent.' );
$signup_created = $invalid_store->checkpoint( $retry_intent, 'signup_created', 90 );
registration_attempt_assert( is_array( $signup_created ), 'Signup creation records its ID.' );
$identity_write_count = $invalid_db->write_count;
registration_attempt_error( $invalid_store->checkpoint( $signup_created, 'activation_intent', 91 ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_error( $invalid_store->checkpoint( $signup_created, 'activation_intent', 90, 4 ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_assert( $identity_write_count === $invalid_db->write_count, 'An established signup ID cannot change and user ID cannot appear early.' );
$ambiguous_signup = $invalid_store->checkpoint( $signup_created, 'ambiguous' );
registration_attempt_assert( is_array( $ambiguous_signup ) && 'ambiguous' === $ambiguous_signup['state'] && 90 === $ambiguous_signup['signup_id'] && 0 === $ambiguous_signup['user_id'], 'Ambiguous preserves the known signup ID.' );
registration_attempt_error( $invalid_store->checkpoint( $ambiguous_signup, 'signup_created' ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_error( $invalid_store->checkpoint( $ambiguous_signup, 'claimed', 0, 0 ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_assert( true === $invalid_store->release(), 'Invalid-transition fixture releases its mutex.' );

[$ambiguous_db, $ambiguous_backend, $ambiguous_store] = registration_attempt_ready_fixture( 63 );
registration_attempt_assert( true === $ambiguous_store->acquire( registration_attempt_digest( 'a' ) ), 'Empty ambiguity fixture acquires its mutex.' );
$empty_claim = $ambiguous_store->claim( registration_attempt_digest( '3' ), registration_attempt_digest( '4' ), registration_attempt_digest( '5' ) );
registration_attempt_assert( is_array( $empty_claim ), 'Empty ambiguity fixture starts claimed.' );
$empty_ambiguous = $ambiguous_store->checkpoint( $empty_claim['record'], 'ambiguous' );
registration_attempt_assert( is_array( $empty_ambiguous ) && 'ambiguous' === $empty_ambiguous['state'] && 0 === $empty_ambiguous['signup_id'] && 0 === $empty_ambiguous['user_id'], 'Ambiguous preserves zero IDs when no identity was observed.' );
$ambiguous_replay_writes = $ambiguous_db->write_count;
registration_attempt_assert( $empty_ambiguous === $ambiguous_store->checkpoint( $empty_ambiguous, 'ambiguous', 0, 0 ), 'Ambiguous permits a same-state replay when IDs match.' );
registration_attempt_error( $ambiguous_store->checkpoint( $empty_ambiguous, 'ambiguous', 1, 0 ), 'registration_attempt_invalid', 400, 'This registration request is no longer valid. Reload the form and try again.' );
registration_attempt_assert( $ambiguous_replay_writes === $ambiguous_db->write_count, 'Ambiguous replay or invalid identity performs no write.' );
registration_attempt_assert( true === $ambiguous_store->release(), 'Empty ambiguity fixture releases its mutex.' );

// A real compare-and-set miss is a conflict; uncertain effects remain unavailable.
[$stale_db, $stale_backend, $stale_store] = registration_attempt_ready_fixture( 64 );
registration_attempt_assert( true === $stale_store->acquire( registration_attempt_digest( 'a' ) ), 'Stale-write fixture acquires its mutex.' );
$stale_claim = $stale_store->claim( registration_attempt_digest( '6' ), registration_attempt_digest( '7' ), registration_attempt_digest( '8' ) );
registration_attempt_assert( is_array( $stale_claim ), 'Stale-write fixture starts claimed.' );
$stale_db->faults['stale_before_update'] = true;
registration_attempt_error( $stale_store->checkpoint( $stale_claim['record'], 'signup_intent' ), 'registration_attempt_conflict', 409, 'This registration request has changed. Reload the form before trying again.' );
registration_attempt_assert( str_contains( $stale_db->write_sql[1] ?? '', 'AND payload_hash =' ) && str_contains( $stale_db->write_sql[1] ?? '', 'AND schema_revision =' ) && str_contains( $stale_db->write_sql[1] ?? '', 'AND state =' ) && str_contains( $stale_db->write_sql[1] ?? '', 'AND signup_id =' ) && str_contains( $stale_db->write_sql[1] ?? '', 'AND user_id =' ) && str_contains( $stale_db->write_sql[1] ?? '', 'AND created_at =' ) && str_contains( $stale_db->write_sql[1] ?? '', 'AND updated_at =' ), 'CAS includes every expected column, IDs and timestamp.' );
registration_attempt_assert( true === $stale_store->release(), 'Stale-write fixture releases its mutex.' );

[$retry_stale_db, $retry_stale_backend, $retry_stale_store] = registration_attempt_ready_fixture( 75 );
registration_attempt_assert( true === $retry_stale_store->acquire( registration_attempt_digest( 'a' ) ), 'Preinsert-retry CAS fixture acquires its mutex.' );
$retry_stale_claim = $retry_stale_store->claim( registration_attempt_digest( '7' ), registration_attempt_digest( '8' ), registration_attempt_digest( '9' ) );
$retry_stale_intent = $retry_stale_store->checkpoint( $retry_stale_claim['record'], 'signup_intent' );
registration_attempt_assert( is_array( $retry_stale_intent ), 'Preinsert-retry CAS fixture starts at signup_intent.' );
$retry_stale_db->faults['stale_before_update'] = true;
registration_attempt_error( $retry_stale_store->checkpoint( $retry_stale_intent, 'claimed', 0, 0 ), 'registration_attempt_conflict', 409, 'This registration request has changed. Reload the form before trying again.' );
registration_attempt_assert( 'signup_intent' === $retry_stale_backend->rows[ $retry_stale_intent['key_hash'] ]['state'], 'A stale rollback CAS leaves signup_intent unchanged.' );
registration_attempt_assert( true === $retry_stale_store->release(), 'Preinsert-retry CAS fixture releases its mutex.' );

[$retry_lock_db, $retry_lock_backend, $retry_lock_store] = registration_attempt_ready_fixture( 76 );
registration_attempt_assert( true === $retry_lock_store->acquire( registration_attempt_digest( 'a' ) ), 'Preinsert-retry lock fixture acquires its mutex.' );
$retry_lock_claim = $retry_lock_store->claim( registration_attempt_digest( 'a' ), registration_attempt_digest( 'b' ), registration_attempt_digest( 'c' ) );
$retry_lock_intent = $retry_lock_store->checkpoint( $retry_lock_claim['record'], 'signup_intent' );
registration_attempt_assert( is_array( $retry_lock_intent ), 'Preinsert-retry lock fixture starts at signup_intent.' );
$retry_lock_name = registration_attempt_lock_name( $retry_lock_db );
$retry_lock_writes = $retry_lock_db->write_count;
$retry_lock_backend->locks[ $retry_lock_name ] = 99;
registration_attempt_error( $retry_lock_store->checkpoint( $retry_lock_intent, 'claimed', 0, 0 ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( $retry_lock_writes === $retry_lock_db->write_count && 'signup_intent' === $retry_lock_backend->rows[ $retry_lock_intent['key_hash'] ]['state'], 'A lost mutex prevents rollback writes and leaves signup_intent untouched.' );
$retry_lock_backend->locks[ $retry_lock_name ] = 76;
registration_attempt_assert( true === $retry_lock_store->release(), 'Preinsert-retry lock fixture restores ownership and releases its mutex.' );

[$false_insert_db, $false_insert_backend, $false_insert_store] = registration_attempt_ready_fixture( 65, [ 'insert_false' => true ] );
registration_attempt_assert( true === $false_insert_store->acquire( registration_attempt_digest( 'a' ) ), 'False-insert fixture acquires its mutex.' );
$false_insert_key = registration_attempt_digest( '9' );
registration_attempt_error( $false_insert_store->claim( $false_insert_key, registration_attempt_digest( 'a' ), registration_attempt_digest( 'b' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( ! isset( $false_insert_backend->rows[ $false_insert_key ] ), 'A clean false insert is not reported as a claim.' );
registration_attempt_assert( true === $false_insert_store->release(), 'False-insert fixture releases its mutex.' );

[$uncertain_insert_db, $uncertain_insert_backend, $uncertain_insert_store] = registration_attempt_ready_fixture( 66, [ 'insert_false_after_write' => true ] );
registration_attempt_assert( true === $uncertain_insert_store->acquire( registration_attempt_digest( 'a' ) ), 'Uncertain-insert fixture acquires its mutex.' );
$uncertain_insert_key = registration_attempt_digest( 'c' );
registration_attempt_error( $uncertain_insert_store->claim( $uncertain_insert_key, registration_attempt_digest( 'd' ), registration_attempt_digest( 'e' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( isset( $uncertain_insert_backend->rows[ $uncertain_insert_key ] ), 'An uncertain insert may have committed and is left intact.' );
$uncertain_insert_db->faults = [];
$uncertain_replay = $uncertain_insert_store->claim( $uncertain_insert_key, registration_attempt_digest( 'd' ), registration_attempt_digest( 'e' ) );
registration_attempt_assert( is_array( $uncertain_replay ) && false === $uncertain_replay['fresh'], 'Retry observes the already committed uncertain claim instead of recreating it.' );
registration_attempt_assert( true === $uncertain_insert_store->release(), 'Uncertain-insert fixture releases its mutex.' );

[$poisoned_db, $poisoned_backend, $poisoned_store] = registration_attempt_ready_fixture( 67, [ 'insert_diagnostic_after_write' => true ] );
registration_attempt_assert( true === $poisoned_store->acquire( registration_attempt_digest( 'a' ) ), 'Poisoned-diagnostic fixture acquires its mutex.' );
$poisoned_key = registration_attempt_digest( 'f' );
registration_attempt_error( $poisoned_store->claim( $poisoned_key, registration_attempt_digest( '0' ), registration_attempt_digest( '1' ) ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( isset( $poisoned_backend->rows[ $poisoned_key ] ), 'A poisoned post-write diagnostic is reported as uncertain, not rolled back.' );
registration_attempt_assert( true === $poisoned_store->release(), 'Poisoned-diagnostic fixture releases its mutex.' );

[$update_false_db, $update_false_backend, $update_false_store] = registration_attempt_ready_fixture( 68 );
registration_attempt_assert( true === $update_false_store->acquire( registration_attempt_digest( 'a' ) ), 'False-update fixture acquires its mutex.' );
$update_false_claim = $update_false_store->claim( registration_attempt_digest( '2' ), registration_attempt_digest( '3' ), registration_attempt_digest( '4' ) );
registration_attempt_assert( is_array( $update_false_claim ), 'False-update fixture starts claimed.' );
$update_false_db->faults['update_false'] = true;
registration_attempt_error( $update_false_store->checkpoint( $update_false_claim['record'], 'signup_intent' ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( 'claimed' === $update_false_backend->rows[ $update_false_claim['record']['key_hash'] ]['state'], 'A false update is not reported as a completed checkpoint.' );
registration_attempt_assert( true === $update_false_store->release(), 'False-update fixture releases its mutex.' );

[$poisoned_update_db, $poisoned_update_backend, $poisoned_update_store] = registration_attempt_ready_fixture( 69 );
registration_attempt_assert( true === $poisoned_update_store->acquire( registration_attempt_digest( 'a' ) ), 'Poisoned-update fixture acquires its mutex.' );
$poisoned_update_claim = $poisoned_update_store->claim( registration_attempt_digest( '5' ), registration_attempt_digest( '6' ), registration_attempt_digest( '7' ) );
registration_attempt_assert( is_array( $poisoned_update_claim ), 'Poisoned-update fixture starts claimed.' );
$poisoned_update_db->faults['update_diagnostic_after_write'] = true;
registration_attempt_error( $poisoned_update_store->checkpoint( $poisoned_update_claim['record'], 'signup_intent' ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( 'signup_intent' === $poisoned_update_backend->rows[ $poisoned_update_claim['record']['key_hash'] ]['state'], 'A poisoned update diagnostic remains an honest uncertain effect.' );
registration_attempt_assert( true === $poisoned_update_store->release(), 'Poisoned-update fixture releases its mutex.' );

[$mismatch_db, $mismatch_backend, $mismatch_store] = registration_attempt_ready_fixture( 70 );
registration_attempt_assert( true === $mismatch_store->acquire( registration_attempt_digest( 'a' ) ), 'Readback-mismatch fixture acquires its mutex.' );
$mismatch_claim = $mismatch_store->claim( registration_attempt_digest( '8' ), registration_attempt_digest( '9' ), registration_attempt_digest( 'a' ) );
registration_attempt_assert( is_array( $mismatch_claim ), 'Readback-mismatch fixture starts claimed.' );
$readback_count = 0;
$mismatch_db->faults['row_transform'] = static function( array $row ) use ( &$readback_count ): array {
	$readback_count++;
	return 2 === $readback_count ? array_replace( $row, [ 'updated_at' => '2020-01-01 00:00:00' ] ) : $row;
};
registration_attempt_error( $mismatch_store->checkpoint( $mismatch_claim['record'], 'signup_intent' ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( 'signup_intent' === $mismatch_backend->rows[ $mismatch_claim['record']['key_hash'] ]['state'], 'A mismatched checkpoint readback is reported as uncertain after the write.' );
registration_attempt_assert( true === $mismatch_store->release(), 'Readback-mismatch fixture releases its mutex.' );

foreach ( [ 'throw_on_insert' => 'insert', 'throw_on_update' => 'update' ] as $exception_fault => $kind ) {
	[$exception_db, $exception_backend, $exception_store] = registration_attempt_ready_fixture( 71 );
	registration_attempt_assert( true === $exception_store->acquire( registration_attempt_digest( 'a' ) ), 'Exception fixture acquires its mutex.' );
	if ( 'update' === $kind ) {
		$exception_claim = $exception_store->claim( registration_attempt_digest( 'b' ), registration_attempt_digest( 'c' ), registration_attempt_digest( 'd' ) );
		registration_attempt_assert( is_array( $exception_claim ), 'Update exception fixture starts claimed.' );
		$exception_db->faults[ $exception_fault ] = true;
		$exception_result = $exception_store->checkpoint( $exception_claim['record'], 'signup_intent' );
	} else {
		$exception_db->faults[ $exception_fault ] = true;
		$exception_result = $exception_store->claim( registration_attempt_digest( 'b' ), registration_attempt_digest( 'c' ), registration_attempt_digest( 'd' ) );
	}
	registration_attempt_error( $exception_result, 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
	registration_attempt_assert( ! str_contains( $exception_result->get_error_message(), 'private database detail' ) && [ 'status' => 503 ] === $exception_result->get_error_data(), 'Escaping exceptions expose no database detail or caller data.' );
	registration_attempt_assert( false === $exception_db->suppress_errors( false ), 'Escaping database exceptions restore initially disabled output suppression.' );
	registration_attempt_assert( true === $exception_store->release(), 'Exception fixture releases its mutex.' );
}

[$suppressed_exception_db, $suppressed_exception_backend, $suppressed_exception_store] = registration_attempt_ready_fixture( 74 );
registration_attempt_assert( true === $suppressed_exception_store->acquire( registration_attempt_digest( 'a' ) ), 'Initially enabled suppression exception fixture acquires its mutex.' );
registration_attempt_assert( false === $suppressed_exception_db->suppress_errors( true ), 'The exception fixture enables suppression and records the initially disabled state.' );
$suppressed_exception_db->faults['throw_on_insert'] = true;
$suppressed_exception_result = $suppressed_exception_store->claim( registration_attempt_digest( 'b' ), registration_attempt_digest( 'c' ), registration_attempt_digest( 'd' ) );
registration_attempt_error( $suppressed_exception_result, 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( true === $suppressed_exception_db->suppress_errors( true ), 'Escaping database exceptions restore initially enabled output suppression.' );
registration_attempt_assert( true === $suppressed_exception_store->release(), 'Initially enabled suppression exception fixture releases its mutex.' );

[$row_fault_db, $row_fault_backend, $row_fault_store] = registration_attempt_ready_fixture( 72 );
registration_attempt_assert( true === $row_fault_store->acquire( registration_attempt_digest( 'a' ) ), 'Read-fault fixture acquires its mutex.' );
$row_fault_claim = $row_fault_store->claim( registration_attempt_digest( 'e' ), registration_attempt_digest( 'f' ), registration_attempt_digest( '0' ) );
registration_attempt_assert( is_array( $row_fault_claim ), 'Read-fault fixture starts claimed.' );
$row_fault_db->faults['row_diagnostic'] = true;
registration_attempt_error( $row_fault_store->read( $row_fault_claim['record']['key_hash'] ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
$row_fault_db->faults = [];
$row_fault_db->faults['throw_on_row'] = true;
registration_attempt_error( $row_fault_store->read( $row_fault_claim['record']['key_hash'] ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( true === $row_fault_store->release(), 'Read-fault fixture releases its mutex.' );

// Release failure retains retryable ownership; a changed foreign owner is never released.
[$release_retry_db, $release_retry_backend, $release_retry_store] = registration_attempt_ready_fixture( 73 );
registration_attempt_assert( true === $release_retry_store->acquire( registration_attempt_digest( 'a' ) ), 'Release-retry fixture acquires its mutex.' );
$release_retry_name = registration_attempt_lock_name( $release_retry_db );
$release_retry_db->faults['release_lock_result'] = '0';
registration_attempt_error( $release_retry_store->release(), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( ( $release_retry_backend->locks[ $release_retry_name ] ?? null ) === 73, 'A failed release result does not release another owner or claim success.' );
$release_retry_db->faults = [];
registration_attempt_assert( true === $release_retry_store->release() && ! isset( $release_retry_backend->locks[ $release_retry_name ] ), 'A failed release can be retried while this instance still owns the lock.' );

[$foreign_release_db, $foreign_release_backend, $foreign_release_store] = registration_attempt_ready_fixture( 74 );
registration_attempt_assert( true === $foreign_release_store->acquire( registration_attempt_digest( 'a' ) ), 'Foreign-release fixture acquires its mutex.' );
$foreign_release_name = registration_attempt_lock_name( $foreign_release_db );
$foreign_release_backend->locks[ $foreign_release_name ] = 99;
registration_attempt_error( $foreign_release_store->release(), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( 0 === $foreign_release_db->query_count_for( 'RELEASE_LOCK(' ), 'Release never calls RELEASE_LOCK after ownership moves to another connection.' );

// The store performs no account/profile/provider work and returns status-only errors.
$all_queries = [];
foreach ( [ $claim_db, $invalid_db, $stale_db, $false_insert_db, $uncertain_insert_db, $poisoned_db, $update_false_db, $poisoned_update_db, $mismatch_db ] as $observed_db ) {
	$all_queries = array_merge( $all_queries, $observed_db->queries );
}
registration_attempt_assert( [] === array_values( array_filter( $all_queries, static fn( string $query ): bool => preg_match( '/\b(?:wp_users|wp_usermeta|signup_form|provider|profile_fields)\b/i', $query ) === 1 ) ), 'Attempt persistence touches no account, profile, or provider tables.' );
registration_attempt_assert( [] === array_values( array_filter( $all_queries, static fn( string $query ): bool => preg_match( '/\b(?:START TRANSACTION|COMMIT|ROLLBACK)\b/i', $query ) === 1 ) ), 'The store does not create, commit, or roll back SQL transactions.' );
registration_attempt_assert( [] === array_values( array_filter( $claim_db->write_sql, static fn( string $query ): bool => str_contains( $query, $secret_marker ) ) ), 'Stored SQL contains no raw secret marker.' );
registration_attempt_assert( true === $foreign_release_store->release(), 'Foreign-release fixture clears local ownership without another query.' );

// Each attempt holds its own lock, so a sign-up for another attempt is not held up by one in progress.
[ $other_db, $other_backend, $holder ] = registration_attempt_ready_fixture( 41 );
$other_waiter = new IARF_Registration_Attempt_Store( new RegistrationAttemptFakeDatabase( $other_backend, 53 ) );
registration_attempt_assert( true === $holder->acquire( registration_attempt_digest( 'a' ) ), 'The first attempt acquires its own lock.' );
registration_attempt_assert( true === $other_waiter->acquire( registration_attempt_digest( 'b' ) ), 'Another attempt acquires while the first holds its lock.' );
registration_attempt_assert( true === $other_waiter->release() && true === $holder->release(), 'Both attempts release their own locks.' );

// The same attempt on another connection is refused after the five-second wait, with the busy answer.
[ $same_db, $same_backend, $same_holder ] = registration_attempt_ready_fixture( 41 );
$same_waiter = new IARF_Registration_Attempt_Store( new RegistrationAttemptFakeDatabase( $same_backend, 53 ) );
registration_attempt_assert( true === $same_holder->acquire( registration_attempt_digest( 'c' ) ), 'The holder of an attempt key acquires it.' );
registration_attempt_error( $same_waiter->acquire( registration_attempt_digest( 'c' ) ), 'registration_busy', 409, 'Another registration is being processed. Please try again.' );
registration_attempt_assert( true === $same_holder->release(), 'The holder of an attempt key releases it.' );

// A user name and an address are held for the whole sign-up. Names compare without case; other names and addresses are free.
[ $name_db, $name_backend, $first ] = registration_attempt_ready_fixture( 41 );
$second = new IARF_Registration_Attempt_Store( new RegistrationAttemptFakeDatabase( $name_backend, 53 ) );
$third = new IARF_Registration_Attempt_Store( new RegistrationAttemptFakeDatabase( $name_backend, 59 ) );
registration_attempt_error( $first->acquire_identity( 'Member', 'member@example.test' ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( true === $first->acquire( registration_attempt_digest( 'd' ) ), 'The first sign-up acquires its attempt lock before its name and address.' );
registration_attempt_assert( true === $first->acquire_identity( 'Member', 'member@example.test' ), 'The first sign-up takes its user name and address.' );
registration_attempt_error( $first->acquire_identity( 'Other', 'other@example.test' ), 'registration_attempt_unavailable', 503, 'Registration is unavailable. Please try again.' );
registration_attempt_assert( true === $second->acquire( registration_attempt_digest( 'e' ) ), 'A second sign-up acquires its own attempt lock while the first holds a name and address.' );
registration_attempt_error( $second->acquire_identity( 'member', 'other@example.test' ), 'registration_busy', 409, 'Another registration is being processed. Please try again.' );
registration_attempt_error( $second->acquire_identity( 'otherperson', 'MEMBER@example.test' ), 'registration_busy', 409, 'Another registration is being processed. Please try again.' );
registration_attempt_assert( true === $second->release(), 'A refused sign-up releases the user name it took before its address was found busy.' );
registration_attempt_assert( true === $third->acquire( registration_attempt_digest( 'f' ) ) && true === $third->acquire_identity( 'Someone', 'someone@example.test' ), 'A sign-up for another name and address is not held up.' );
registration_attempt_assert( true === $third->release(), 'The unrelated sign-up releases its locks.' );
registration_attempt_assert( true === $first->release() && [] === $name_backend->locks, 'Releasing the first sign-up frees its name, address and attempt locks.' );

echo "registration_attempt_store_test: PASS\n";
