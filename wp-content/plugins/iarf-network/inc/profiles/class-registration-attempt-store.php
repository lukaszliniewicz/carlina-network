<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-database-transaction-control.php';

/** Persists anonymous registration attempt lifecycle records under one mutex. */
final class IARF_Registration_Attempt_Store {
	private const DB_VERSION_OPTION = 'iarf_registration_attempts_db_version';
	private const DB_VERSION = '1';
	private const RECORD_KEYS = [ 'key_hash', 'payload_hash', 'schema_revision', 'state', 'signup_id', 'user_id', 'created_at', 'updated_at' ];
	private const STATES = [ 'claimed', 'signup_intent', 'signup_created', 'activation_intent', 'activated', 'profiles_saved', 'completed', 'ambiguous' ];
	/** Seconds a sign-up waits for a lock another sign-up holds: long enough for that sign-up to finish, short enough to fail soon. */
	private const LOCK_WAIT_SECONDS = 5;
	// Member-facing sentences; the app shows its own sentence for each code, these are what other clients read.
	private static function unavailable_message(): string { return __( 'Registration is unavailable. Please try again.', 'iarf-network' ); }
	private static function conflict_message(): string { return __( 'This registration request has changed. Reload the form before trying again.', 'iarf-network' ); }
	private static function busy_message(): string { return __( 'Another registration is being processed. Please try again.', 'iarf-network' ); }
	private static function invalid_message(): string { return __( 'This registration request is no longer valid. Reload the form and try again.', 'iarf-network' ); }

	private ?object $database;
	private bool $owns_lock = false;
	private ?string $owned_lock_name = null;
	private ?int $owned_connection_id = null;
	/** Name and address locks taken under the attempt lock, in the order they were taken. */
	private array $identity_locks = [];

	/** @param object|null $database Optional wpdb-shaped connection for fixtures. */
	public function __construct( ?object $database = null ) {
		$this->database = $database;
	}

	public static function db_version(): string {
		return self::DB_VERSION;
	}

	public static function table(): string {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! is_string( $wpdb->prefix ?? null ) ) {
			return '';
		}
		return $wpdb->prefix . 'iarf_registration_attempts';
	}

	public function install_schema(): true|WP_Error {
		$database = $this->database();
		$table = self::table();
		if ( ! $this->database_is_usable( $database ) || ! $this->table_name_is_valid( $table ) ) {
			return $this->unavailable_error();
		}

		return $this->with_suppressed_errors(
			$database,
			function() use ( $database, $table ): true|WP_Error {
				if ( ! function_exists( 'dbDelta' ) ) {
					if ( ! defined( 'ABSPATH' ) || ! file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
						return $this->unavailable_error();
					}
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}
				if ( ! function_exists( 'dbDelta' ) || ! method_exists( $database, 'get_charset_collate' ) ) {
					return $this->unavailable_error();
				}

				$this->clear_diagnostic( $database );
				$charset_collate = $database->get_charset_collate();
				if ( ! is_string( $charset_collate ) || ! $this->has_clean_diagnostic( $database ) ) {
					return $this->unavailable_error();
				}
				$sql = "CREATE TABLE {$table} (
					key_hash char(64) NOT NULL,
					payload_hash char(64) NOT NULL,
					schema_revision char(64) NOT NULL,
					state varchar(24) NOT NULL,
					signup_id bigint(20) unsigned NOT NULL DEFAULT 0,
					user_id bigint(20) unsigned NOT NULL DEFAULT 0,
					created_at datetime NOT NULL,
					updated_at datetime NOT NULL,
					PRIMARY KEY  (key_hash),
					KEY user_id (user_id)
				) {$charset_collate} ENGINE=InnoDB;";
				$this->clear_diagnostic( $database );
				dbDelta( $sql );
				if ( ! $this->has_clean_diagnostic( $database ) ) {
					return $this->unavailable_error();
				}

				$schema = $this->verify_schema( $database, $table );
				if ( is_wp_error( $schema ) ) {
					return $schema;
				}
				if ( ! function_exists( 'update_option' ) || ! function_exists( 'get_option' ) ) {
					return $this->unavailable_error();
				}
				$this->clear_diagnostic( $database );
				update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
				if ( ! $this->has_clean_diagnostic( $database ) ) {
					return $this->unavailable_error();
				}
				$this->clear_diagnostic( $database );
				$version = get_option( self::DB_VERSION_OPTION, '' );
				if ( ! $this->has_clean_diagnostic( $database ) || self::DB_VERSION !== $version ) {
					return $this->unavailable_error();
				}
				return true;
			}
		);
	}

	public function ready(): true|WP_Error {
		$database = $this->database();
		$table = self::table();
		if ( ! $this->database_is_usable( $database ) || ! $this->table_name_is_valid( $table ) ) {
			return $this->unavailable_error();
		}

		return $this->with_suppressed_errors(
			$database,
			function() use ( $database, $table ): true|WP_Error {
				return $this->ready_internal( $database, $table );
			}
		);
	}

	public function acquire( string $key_hash ): true|WP_Error {
		if ( $this->owns_lock || ! $this->valid_digest( $key_hash ) ) {
			return $this->unavailable_error();
		}
		$database = $this->database();
		$table = self::table();
		if ( ! $this->database_is_usable( $database ) || ! $this->table_name_is_valid( $table ) ) {
			return $this->unavailable_error();
		}

		$result = $this->with_suppressed_errors(
			$database,
			function() use ( $database, $table, $key_hash ): true|WP_Error {
				$ready = $this->ready_internal( $database, $table );
				if ( is_wp_error( $ready ) ) {
					return $ready;
				}

				try {
					$transaction_state = ( new IARF_Database_Transaction_Control( $database ) )->transaction_state();
				} catch ( Throwable $error ) {
					return $this->unavailable_error();
				}
				if ( false !== $transaction_state ) {
					return $this->unavailable_error();
				}

				$database_name = $database->dbname ?? null;
				if ( ! is_string( $database_name ) || '' === $database_name ) {
					return $this->unavailable_error();
				}
				$lock_name = $this->lock_name( $database_name, $table, $key_hash );
				$connection_id = $this->connection_id( $database );
				if ( null === $connection_id ) {
					return $this->unavailable_error();
				}

				$used_by = $this->lock_owner( $database, $lock_name );
				if ( is_wp_error( $used_by ) ) {
					return $this->unavailable_error();
				}
				if ( $connection_id === $used_by ) {
					return $this->unavailable_error();
				}

				$lock_result = $this->get_var( $database, 'SELECT GET_LOCK(%s, ' . self::LOCK_WAIT_SECONDS . ')', [ $lock_name ] );
				if ( is_wp_error( $lock_result ) ) {
					return $this->unavailable_error();
				}
				$lock_result = $this->database_uint( $lock_result );
				if ( 0 === $lock_result ) {
					return $this->busy_error();
				}
				if ( 1 !== $lock_result ) {
					return $this->unavailable_error();
				}

				$this->owns_lock = true;
				$this->owned_lock_name = $lock_name;
				$this->owned_connection_id = $connection_id;
				$current_connection = $this->connection_id( $database );
				$readback_owner = $this->lock_owner( $database, $lock_name );
				if ( null === $current_connection || is_wp_error( $readback_owner ) || $current_connection !== $connection_id || $readback_owner !== $connection_id ) {
					$this->release_lock_after_acquire_failure( $database, $lock_name, $connection_id );
					return $this->unavailable_error();
				}
				return true;
			}
		);

		return $result;
	}

	public function release(): true|WP_Error {
		if ( ! $this->owns_lock || null === $this->owned_lock_name || null === $this->owned_connection_id ) {
			return true;
		}
		$database = $this->database();
		$lock_name = $this->owned_lock_name;
		$connection_id = $this->owned_connection_id;
		if ( ! $this->database_is_usable( $database ) ) {
			return $this->unavailable_error();
		}

		$clear_local_ownership = false;
		$result = $this->with_suppressed_errors(
			$database,
			function() use ( $database, $lock_name, $connection_id, &$clear_local_ownership ): true|WP_Error {
				if ( ! $this->release_identity_locks( $database, $connection_id ) ) {
					return $this->unavailable_error();
				}
				$current_connection = $this->connection_id( $database );
				$owner = $this->lock_owner( $database, $lock_name );
				if ( null === $current_connection || is_wp_error( $owner ) ) {
					return $this->unavailable_error();
				}
				if ( $current_connection !== $connection_id || $owner !== $connection_id ) {
					$clear_local_ownership = true;
					return $this->unavailable_error();
				}
				$released = $this->get_var( $database, 'SELECT RELEASE_LOCK(%s)', [ $lock_name ] );
				if ( is_wp_error( $released ) || 1 !== $this->database_uint( $released ) ) {
					$after_owner = $this->lock_owner( $database, $lock_name );
					if ( ! is_wp_error( $after_owner ) && $after_owner !== $connection_id ) {
						$clear_local_ownership = true;
					}
					return $this->unavailable_error();
				}
				$clear_local_ownership = true;
				$after_connection = $this->connection_id( $database );
				$after_owner = $this->lock_owner( $database, $lock_name );
				if ( null === $after_connection || is_wp_error( $after_owner ) || $after_connection !== $connection_id || $after_owner === $connection_id ) {
					return $this->unavailable_error();
				}
				return true;
			}
		);
		if ( $clear_local_ownership ) {
			$this->clear_local_lock();
		}
		return $result;
	}

	/**
	 * Take the locks for one user name and one address, so two sign-ups for the same name or address cannot both
	 * create an account. A sign-up that holds either name or address makes the other wait for the lock wait, then
	 * get the busy answer. Sign-ups for other names and addresses are not held up. Requires the attempt lock.
	 */
	public function acquire_identity( string $username, string $email ): true|WP_Error {
		if ( ! $this->owns_lock || null === $this->owned_connection_id || [] !== $this->identity_locks ) {
			return $this->unavailable_error();
		}
		$database = $this->database();
		$table = self::table();
		if ( ! $this->database_is_usable( $database ) || ! $this->table_name_is_valid( $table ) ) {
			return $this->unavailable_error();
		}
		$database_name = $database->dbname ?? null;
		if ( ! is_string( $database_name ) || '' === $database_name ) {
			return $this->unavailable_error();
		}
		// Every sign-up takes the user name first and the address second, so two sign-ups cannot wait on each other.
		$lock_names    = [
			$this->identity_lock_name( $database_name, $table, 'user', $username ),
			$this->identity_lock_name( $database_name, $table, 'mail', $email ),
		];
		$connection_id = $this->owned_connection_id;
		return $this->with_suppressed_errors(
			$database,
			function() use ( $database, $lock_names, $connection_id ): true|WP_Error {
				foreach ( $lock_names as $lock_name ) {
					$taken = $this->take_named_lock( $database, $lock_name, $connection_id );
					if ( true !== $taken ) {
						return $taken;
					}
				}
				return true;
			}
		);
	}

	/** @return true|WP_Error A busy answer when another sign-up held the name for the whole lock wait. */
	private function take_named_lock( object $database, string $lock_name, int $connection_id ): true|WP_Error {
		$used_by = $this->lock_owner( $database, $lock_name );
		if ( is_wp_error( $used_by ) || $connection_id === $used_by ) {
			return $this->unavailable_error();
		}
		$lock_result = $this->get_var( $database, 'SELECT GET_LOCK(%s, ' . self::LOCK_WAIT_SECONDS . ')', [ $lock_name ] );
		if ( is_wp_error( $lock_result ) ) {
			return $this->unavailable_error();
		}
		$lock_result = $this->database_uint( $lock_result );
		if ( 0 === $lock_result ) {
			return $this->busy_error();
		}
		if ( 1 !== $lock_result ) {
			return $this->unavailable_error();
		}
		// Recorded before the read-back, so release() frees the lock even when the read-back fails.
		$this->identity_locks[] = $lock_name;
		$owner = $this->lock_owner( $database, $lock_name );
		return ! is_wp_error( $owner ) && $connection_id === $owner ? true : $this->unavailable_error();
	}

	/** Identity locks go newest first. A lock that does not release stays recorded, so the caller reports it. */
	private function release_identity_locks( object $database, int $connection_id ): bool {
		while ( [] !== $this->identity_locks ) {
			$lock_name = $this->identity_locks[ array_key_last( $this->identity_locks ) ];
			$released = $this->get_var( $database, 'SELECT RELEASE_LOCK(%s)', [ $lock_name ] );
			$owner = $this->lock_owner( $database, $lock_name );
			if ( is_wp_error( $released ) || 1 !== $this->database_uint( $released ) || is_wp_error( $owner ) || $connection_id === $owner ) {
				return false;
			}
			array_pop( $this->identity_locks );
		}
		return true;
	}

	public function claim( string $key_hash, string $payload_hash, string $schema_revision ): array|WP_Error {
		if ( ! $this->valid_digest( $key_hash ) || ! $this->valid_digest( $payload_hash ) || ! $this->valid_digest( $schema_revision ) ) {
			return $this->invalid_error();
		}
		$database = $this->database();
		$table = self::table();
		if ( ! $this->database_is_usable( $database ) || ! $this->table_name_is_valid( $table ) ) {
			return $this->unavailable_error();
		}

		return $this->with_suppressed_errors(
			$database,
			function() use ( $database, $table, $key_hash, $payload_hash, $schema_revision ): array|WP_Error {
				$ownership = $this->assert_owned_lock( $database );
				if ( is_wp_error( $ownership ) ) {
					return $ownership;
				}

				$existing = $this->read_record_internal( $database, $table, $key_hash );
				if ( is_wp_error( $existing ) ) {
					return $existing;
				}
				if ( null !== $existing ) {
					if ( $existing['payload_hash'] !== $payload_hash || $existing['schema_revision'] !== $schema_revision ) {
						return $this->conflict_error();
					}
					return [ 'fresh' => false, 'record' => $existing ];
				}

				$ownership = $this->assert_owned_lock( $database );
				if ( is_wp_error( $ownership ) ) {
					return $ownership;
				}
				$now = gmdate( 'Y-m-d H:i:s' );
				$query = $this->prepare_query(
					$database,
					'INSERT INTO %i (key_hash, payload_hash, schema_revision, state, signup_id, user_id, created_at, updated_at) VALUES (%s, %s, %s, %s, %d, %d, %s, %s)',
					$table,
					$key_hash,
					$payload_hash,
					$schema_revision,
					'claimed',
					0,
					0,
					$now,
					$now
				);
				if ( null === $query ) {
					return $this->unavailable_error();
				}
				$written = $this->write_query( $database, $query );
				if ( is_wp_error( $written ) || 1 !== $written ) {
					return $this->unavailable_error();
				}
				$record = $this->read_record_internal( $database, $table, $key_hash );
				if ( is_wp_error( $record ) || null === $record || $record !== $this->record( $key_hash, $payload_hash, $schema_revision, 'claimed', 0, 0, $now, $now ) ) {
					return $this->unavailable_error();
				}
				return [ 'fresh' => true, 'record' => $record ];
			}
		);
	}

	public function read( string $key_hash ): array|null|WP_Error {
		if ( ! $this->valid_digest( $key_hash ) ) {
			return $this->invalid_error();
		}
		$database = $this->database();
		$table = self::table();
		if ( ! $this->database_is_usable( $database ) || ! $this->table_name_is_valid( $table ) ) {
			return $this->unavailable_error();
		}
		return $this->with_suppressed_errors(
			$database,
			function() use ( $database, $table, $key_hash ): array|null|WP_Error {
				return $this->read_record_internal( $database, $table, $key_hash );
			}
		);
	}

	public function checkpoint( array $expected, string $next_state, ?int $signup_id = null, ?int $user_id = null ): array|WP_Error {
		$normalized_expected = $this->normalize_record( $expected );
		if ( null === $normalized_expected || ! in_array( $next_state, self::STATES, true ) ) {
			return $this->invalid_error();
		}
		$database = $this->database();
		$table = self::table();
		if ( ! $this->database_is_usable( $database ) || ! $this->table_name_is_valid( $table ) ) {
			return $this->unavailable_error();
		}

		return $this->with_suppressed_errors(
			$database,
			function() use ( $database, $table, $normalized_expected, $next_state, $signup_id, $user_id ): array|WP_Error {
				$current = $this->read_record_internal( $database, $table, $normalized_expected['key_hash'] );
				if ( is_wp_error( $current ) ) {
					return $current;
				}
				if ( null === $current || $current !== $normalized_expected ) {
					return $this->conflict_error();
				}

				$next_signup_id = null === $signup_id ? $current['signup_id'] : $signup_id;
				$next_user_id = null === $user_id ? $current['user_id'] : $user_id;
				if ( $next_signup_id < 0 || $next_user_id < 0 || ! $this->transition_is_valid( $current, $next_state, $next_signup_id, $next_user_id ) ) {
					return $this->invalid_error();
				}
				if ( $next_state === $current['state'] ) {
					return $current;
				}

				$ownership = $this->assert_owned_lock( $database );
				if ( is_wp_error( $ownership ) ) {
					return $ownership;
				}
				$updated_at = gmdate( 'Y-m-d H:i:s' );
				$query = $this->prepare_query(
					$database,
					'UPDATE %i SET state = %s, signup_id = %d, user_id = %d, updated_at = %s WHERE key_hash = %s AND payload_hash = %s AND schema_revision = %s AND state = %s AND signup_id = %d AND user_id = %d AND created_at = %s AND updated_at = %s',
					$table,
					$next_state,
					$next_signup_id,
					$next_user_id,
					$updated_at,
					$current['key_hash'],
					$current['payload_hash'],
					$current['schema_revision'],
					$current['state'],
					$current['signup_id'],
					$current['user_id'],
					$current['created_at'],
					$current['updated_at']
				);
				if ( null === $query ) {
					return $this->unavailable_error();
				}
				$written = $this->write_query( $database, $query );
				if ( is_wp_error( $written ) ) {
					return $written;
				}
				if ( 0 === $written ) {
					return $this->conflict_error();
				}
				if ( 1 !== $written ) {
					return $this->unavailable_error();
				}

				$readback = $this->read_record_internal( $database, $table, $current['key_hash'] );
				$expected_readback = $this->record(
					$current['key_hash'],
					$current['payload_hash'],
					$current['schema_revision'],
					$next_state,
					$next_signup_id,
					$next_user_id,
					$current['created_at'],
					$updated_at
				);
				if ( is_wp_error( $readback ) || null === $readback || $readback !== $expected_readback ) {
					return $this->unavailable_error();
				}
				return $readback;
			}
		);
	}

	private function database(): ?object {
		if ( is_object( $this->database ) ) {
			return $this->database;
		}
		global $wpdb;
		return is_object( $wpdb ) ? $wpdb : null;
	}

	private function database_is_usable( ?object $database ): bool {
		if ( ! is_object( $database ) ) {
			return false;
		}
		foreach ( [ 'prepare', 'query', 'get_var', 'get_row', 'get_results', 'suppress_errors' ] as $method ) {
			if ( ! method_exists( $database, $method ) ) {
				return false;
			}
		}
		return isset( $database->prefix ) && is_string( $database->prefix ) && isset( $database->last_error );
	}

	private function table_name_is_valid( string $table ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9_]+\z/D', $table );
	}

	private function lock_name( string $database_name, string $table, string $key_hash ): string {
		return 'iarf_reg_attempt_' . substr( hash( 'sha256', $database_name . "\0" . $table . "\0" . $key_hash ), 0, 32 );
	}

	/** User names compare without case, as WordPress looks them up, and so do addresses. */
	private function identity_lock_name( string $database_name, string $table, string $kind, string $value ): string {
		return 'iarf_reg_' . $kind . '_' . substr( hash( 'sha256', $database_name . "\0" . $table . "\0" . $kind . "\0" . strtolower( $value ) ), 0, 32 );
	}

	private function ready_internal( object $database, string $table ): true|WP_Error {
		if ( ! function_exists( 'get_option' ) ) {
			return $this->unavailable_error();
		}
		$this->clear_diagnostic( $database );
		$version = get_option( self::DB_VERSION_OPTION, '' );
		if ( ! $this->has_clean_diagnostic( $database ) || self::DB_VERSION !== $version ) {
			return $this->unavailable_error();
		}
		return $this->verify_schema( $database, $table );
	}

	private function verify_schema( object $database, string $table ): true|WP_Error {
		$column_sql = $this->prepare_query( $database, 'SHOW COLUMNS FROM %i', $table );
		if ( null === $column_sql ) {
			return $this->unavailable_error();
		}
		$columns = $this->read_results( $database, $column_sql );
		if ( is_wp_error( $columns ) || [] === $columns ) {
			return $this->unavailable_error();
		}
		$expected_columns = [
			'key_hash' => [ 'char(64)', 'NO', null ],
			'payload_hash' => [ 'char(64)', 'NO', null ],
			'schema_revision' => [ 'char(64)', 'NO', null ],
			'state' => [ 'varchar(24)', 'NO', null ],
			'signup_id' => [ 'bigint unsigned', 'NO', '0' ],
			'user_id' => [ 'bigint unsigned', 'NO', '0' ],
			'created_at' => [ 'datetime', 'NO', null ],
			'updated_at' => [ 'datetime', 'NO', null ],
		];
		$actual_columns = [];
		foreach ( $columns as $column ) {
			if ( ! is_array( $column ) || ! is_string( $column['Field'] ?? null ) || ! is_string( $column['Type'] ?? null ) ) {
				return $this->unavailable_error();
			}
			$name = $column['Field'];
			if ( array_key_exists( $name, $actual_columns ) ) {
				return $this->unavailable_error();
			}
			$type = strtolower( $column['Type'] );
			// MySQL omits deprecated integer display widths; MariaDB retains them.
			$type = preg_replace( '/\Abigint(?:\([0-9]+\))? unsigned\z/D', 'bigint unsigned', $type );
			$actual_columns[ $name ] = [
				$type,
				$column['Null'] ?? null,
				$column['Default'] ?? null,
			];
		}
		if ( count( $actual_columns ) !== count( $expected_columns ) ) {
			return $this->unavailable_error();
		}
		foreach ( $expected_columns as $name => $definition ) {
			if ( ! array_key_exists( $name, $actual_columns ) || $actual_columns[ $name ] !== $definition ) {
				return $this->unavailable_error();
			}
		}

		$index_sql = $this->prepare_query( $database, 'SHOW INDEX FROM %i', $table );
		if ( null === $index_sql ) {
			return $this->unavailable_error();
		}
		$indexes = $this->read_results( $database, $index_sql );
		if ( is_wp_error( $indexes ) || [] === $indexes ) {
			return $this->unavailable_error();
		}
		$index_columns = [];
		foreach ( $indexes as $index ) {
			if ( ! is_array( $index ) || ! is_string( $index['Key_name'] ?? null ) || ! is_string( $index['Column_name'] ?? null ) ) {
				return $this->unavailable_error();
			}
			$key_name = $index['Key_name'];
			$sequence = $this->database_uint( $index['Seq_in_index'] ?? null );
			$non_unique = $this->database_uint( $index['Non_unique'] ?? null );
			if ( null === $sequence || null === $non_unique || isset( $index_columns[ $key_name ][ $sequence ] ) ) {
				return $this->unavailable_error();
			}
			$index_columns[ $key_name ][ $sequence ] = [ $index['Column_name'], $non_unique ];
		}
		foreach ( $index_columns as &$parts ) {
			ksort( $parts );
			$parts = array_values( $parts );
		}
		unset( $parts );
		ksort( $index_columns );
		if ( [ 'PRIMARY', 'user_id' ] !== array_keys( $index_columns )
			|| [ 'key_hash', 0 ] !== ( $index_columns['PRIMARY'][0] ?? null )
			|| 1 !== count( $index_columns['PRIMARY'] )
			|| [ 'user_id', 1 ] !== ( $index_columns['user_id'][0] ?? null )
			|| 1 !== count( $index_columns['user_id'] )
		) {
			return $this->unavailable_error();
		}

		$engine_sql = $this->prepare_query(
			$database,
			'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
			$table
		);
		if ( null === $engine_sql ) {
			return $this->unavailable_error();
		}
		$engine = $this->read_var( $database, $engine_sql );
		if ( is_wp_error( $engine ) || ! is_string( $engine ) || 'innodb' !== strtolower( $engine ) ) {
			return $this->unavailable_error();
		}
		return true;
	}

	private function read_record_internal( object $database, string $table, string $key_hash ): array|null|WP_Error {
		$ownership = $this->assert_owned_lock( $database );
		if ( is_wp_error( $ownership ) ) {
			return $ownership;
		}
		$query = $this->prepare_query(
			$database,
			'SELECT key_hash, payload_hash, schema_revision, state, signup_id, user_id, created_at, updated_at FROM %i WHERE key_hash = %s LIMIT 1',
			$table,
			$key_hash
		);
		if ( null === $query ) {
			return $this->unavailable_error();
		}
		$row = $this->read_row( $database, $query );
		if ( is_wp_error( $row ) || null === $row ) {
			return $row;
		}
		$record = $this->normalize_database_record( $row );
		return null === $record ? $this->unavailable_error() : $record;
	}

	private function normalize_database_record( array $row ): ?array {
		$expected_keys = self::RECORD_KEYS;
		$row_keys = array_keys( $row );
		if ( $row_keys !== $expected_keys ) {
			return null;
		}
		$signup_id = $this->database_uint( $row['signup_id'] );
		$user_id = $this->database_uint( $row['user_id'] );
		if ( null === $signup_id || null === $user_id || ! is_string( $row['key_hash'] ) || ! $this->valid_digest( $row['key_hash'] )
			|| ! is_string( $row['payload_hash'] ) || ! $this->valid_digest( $row['payload_hash'] )
			|| ! is_string( $row['schema_revision'] ) || ! $this->valid_digest( $row['schema_revision'] )
			|| ! is_string( $row['state'] ) || ! in_array( $row['state'], self::STATES, true )
			|| ! is_string( $row['created_at'] ) || ! $this->valid_timestamp( $row['created_at'] )
			|| ! is_string( $row['updated_at'] ) || ! $this->valid_timestamp( $row['updated_at'] )
		) {
			return null;
		}
		if ( ! $this->ids_match_state( $row['state'], $signup_id, $user_id ) ) {
			return null;
		}
		return $this->record( $row['key_hash'], $row['payload_hash'], $row['schema_revision'], $row['state'], $signup_id, $user_id, $row['created_at'], $row['updated_at'] );
	}

	private function normalize_record( array $record ): ?array {
		if ( count( $record ) !== count( self::RECORD_KEYS ) ) {
			return null;
		}
		foreach ( self::RECORD_KEYS as $key ) {
			if ( ! array_key_exists( $key, $record ) ) {
				return null;
			}
		}
		if ( ! is_int( $record['signup_id'] ) || ! is_int( $record['user_id'] ) || $record['signup_id'] < 0 || $record['user_id'] < 0
			|| ! is_string( $record['key_hash'] ) || ! $this->valid_digest( $record['key_hash'] )
			|| ! is_string( $record['payload_hash'] ) || ! $this->valid_digest( $record['payload_hash'] )
			|| ! is_string( $record['schema_revision'] ) || ! $this->valid_digest( $record['schema_revision'] )
			|| ! is_string( $record['state'] ) || ! in_array( $record['state'], self::STATES, true )
			|| ! is_string( $record['created_at'] ) || ! $this->valid_timestamp( $record['created_at'] )
			|| ! is_string( $record['updated_at'] ) || ! $this->valid_timestamp( $record['updated_at'] )
			|| ! $this->ids_match_state( $record['state'], $record['signup_id'], $record['user_id'] )
		) {
			return null;
		}
		return $this->record( $record['key_hash'], $record['payload_hash'], $record['schema_revision'], $record['state'], $record['signup_id'], $record['user_id'], $record['created_at'], $record['updated_at'] );
	}

	private function transition_is_valid( array $current, string $next_state, int $signup_id, int $user_id ): bool {
		$allowed_next = [
			'claimed' => [ 'signup_intent', 'ambiguous' ],
			'signup_intent' => [ 'claimed', 'signup_created', 'ambiguous' ],
			'signup_created' => [ 'activation_intent', 'ambiguous' ],
			'activation_intent' => [ 'activated', 'ambiguous' ],
			'activated' => [ 'profiles_saved', 'ambiguous' ],
			'profiles_saved' => [ 'completed', 'ambiguous' ],
			'completed' => [],
			'ambiguous' => [],
		];
		if ( $next_state === $current['state'] ) {
			return $signup_id === $current['signup_id'] && $user_id === $current['user_id'];
		}
		if ( ! in_array( $next_state, $allowed_next[ $current['state'] ], true ) ) {
			return false;
		}
		if ( $current['signup_id'] > 0 && $signup_id !== $current['signup_id'] ) {
			return false;
		}
		if ( $current['user_id'] > 0 && $user_id !== $current['user_id'] ) {
			return false;
		}
		if ( 'ambiguous' === $next_state ) {
			return $signup_id === $current['signup_id'] && $user_id === $current['user_id'];
		}
		return $this->ids_match_state( $next_state, $signup_id, $user_id );
	}

	private function ids_match_state( string $state, int $signup_id, int $user_id ): bool {
		if ( in_array( $state, [ 'claimed', 'signup_intent' ], true ) ) {
			return 0 === $signup_id && 0 === $user_id;
		}
		if ( in_array( $state, [ 'signup_created', 'activation_intent' ], true ) ) {
			return $signup_id > 0 && 0 === $user_id;
		}
		if ( in_array( $state, [ 'activated', 'profiles_saved', 'completed' ], true ) ) {
			return $signup_id > 0 && $user_id > 0;
		}
		return 'ambiguous' === $state;
	}

	private function record( string $key_hash, string $payload_hash, string $schema_revision, string $state, int $signup_id, int $user_id, string $created_at, string $updated_at ): array {
		return [
			'key_hash' => $key_hash,
			'payload_hash' => $payload_hash,
			'schema_revision' => $schema_revision,
			'state' => $state,
			'signup_id' => $signup_id,
			'user_id' => $user_id,
			'created_at' => $created_at,
			'updated_at' => $updated_at,
		];
	}

	private function valid_digest( string $value ): bool {
		return 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $value );
	}

	private function valid_timestamp( string $value ): bool {
		if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $value ) ) {
			return false;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		$errors = DateTimeImmutable::getLastErrors();
		return false !== $date && $date->format( 'Y-m-d H:i:s' ) === $value && ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) );
	}

	private function database_uint( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value < 0 ? null : $value;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A(?:0|[1-9][0-9]*)\z/D', $value ) || strlen( $value ) > strlen( (string) PHP_INT_MAX ) ) {
			return null;
		}
		$integer = (int) $value;
		return (string) $integer === $value ? $integer : null;
	}

	private function assert_owned_lock( object $database ): true|WP_Error {
		if ( ! $this->owns_lock || null === $this->owned_lock_name || null === $this->owned_connection_id ) {
			return $this->unavailable_error();
		}
		$current_connection = $this->connection_id( $database );
		$owner = $this->lock_owner( $database, $this->owned_lock_name );
		if ( null === $current_connection || is_wp_error( $owner ) || $current_connection !== $this->owned_connection_id || $owner !== $this->owned_connection_id ) {
			return $this->unavailable_error();
		}
		return true;
	}

	private function connection_id( object $database ): ?int {
		$value = $this->raw_var( $database, 'SELECT CONNECTION_ID()' );
		return is_wp_error( $value ) ? null : $this->positive_database_int( $value );
	}

	private function lock_owner( object $database, string $lock_name ): int|null|WP_Error {
		$value = $this->get_var( $database, 'SELECT IS_USED_LOCK(%s)', [ $lock_name ] );
		if ( is_wp_error( $value ) || null === $value ) {
			return $value;
		}
		$owner = $this->positive_database_int( $value );
		return null === $owner ? $this->unavailable_error() : $owner;
	}

	private function positive_database_int( $value ): ?int {
		$integer = $this->database_uint( $value );
		return null === $integer || $integer <= 0 ? null : $integer;
	}

	private function release_lock_after_acquire_failure( object $database, string $lock_name, int $connection_id ): void {
		$current_connection = $this->connection_id( $database );
		$owner = $this->lock_owner( $database, $lock_name );
		if ( null === $current_connection ) {
			return;
		}
		if ( $current_connection !== $connection_id || ( ! is_wp_error( $owner ) && $owner !== $connection_id ) ) {
			$this->clear_local_lock();
			return;
		}
		$released = $this->get_var( $database, 'SELECT RELEASE_LOCK(%s)', [ $lock_name ] );
		if ( is_wp_error( $released ) || 1 !== $this->database_uint( $released ) ) {
			$after_owner = $this->lock_owner( $database, $lock_name );
			if ( ! is_wp_error( $after_owner ) && $after_owner !== $connection_id ) {
				$this->clear_local_lock();
			}
			return;
		}
		$after_connection = $this->connection_id( $database );
		$after_owner = $this->lock_owner( $database, $lock_name );
		if ( null !== $after_connection && ( $after_connection !== $connection_id || ( ! is_wp_error( $after_owner ) && $after_owner !== $connection_id ) ) ) {
			$this->clear_local_lock();
		}
	}

	private function clear_local_lock(): void {
		$this->owns_lock = false;
		$this->owned_lock_name = null;
		$this->owned_connection_id = null;
		$this->identity_locks = [];
	}

	private function prepare_query( object $database, string $format, ...$arguments ): ?string {
		$this->clear_diagnostic( $database );
		$query = $database->prepare( $format, ...$arguments );
		if ( ! is_string( $query ) || '' === $query || ! $this->has_clean_diagnostic( $database ) ) {
			return null;
		}
		return $query;
	}

	private function get_var( object $database, string $format, array $arguments ): mixed {
		$query = $this->prepare_query( $database, $format, ...$arguments );
		return null === $query ? $this->unavailable_error() : $this->raw_var( $database, $query );
	}

	private function raw_var( object $database, string $query ): mixed {
		$this->clear_diagnostic( $database );
		$value = $database->get_var( $query );
		return $this->has_clean_diagnostic( $database ) ? $value : $this->unavailable_error();
	}

	private function read_var( object $database, string $query ): mixed {
		return $this->raw_var( $database, $query );
	}

	private function read_row( object $database, string $query ): array|null|WP_Error {
		$this->clear_diagnostic( $database );
		$row = $database->get_row( $query, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! $this->has_clean_diagnostic( $database ) || false === $row || ( null !== $row && ! is_array( $row ) ) ) {
			return $this->unavailable_error();
		}
		return $row;
	}

	private function read_results( object $database, string $query ): array|WP_Error {
		$this->clear_diagnostic( $database );
		$rows = $database->get_results( $query, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! $this->has_clean_diagnostic( $database ) || ! is_array( $rows ) ) {
			return $this->unavailable_error();
		}
		return $rows;
	}

	private function write_query( object $database, string $query ): int|WP_Error {
		$this->clear_diagnostic( $database );
		$result = $database->query( $query );
		if ( ! $this->has_clean_diagnostic( $database ) || ! is_int( $result ) || $result < 0 ) {
			return $this->unavailable_error();
		}
		return $result;
	}

	private function clear_diagnostic( object $database ): void {
		$database->last_error = '';
	}

	private function has_clean_diagnostic( object $database ): bool {
		return is_string( $database->last_error ?? null ) && '' === $database->last_error;
	}

	private function with_suppressed_errors( object $database, callable $operation ): mixed {
		$previous = null;
		$restore_needed = false;
		$restore_ok = true;
		$result = $this->unavailable_error();
		try {
			$previous = $database->suppress_errors( true );
			if ( ! is_bool( $previous ) ) {
				return $this->unavailable_error();
			}
			$restore_needed = true;
			$confirmed = $database->suppress_errors( true );
			if ( ! is_bool( $confirmed ) || true !== $confirmed ) {
				$result = $this->unavailable_error();
			} else {
				$result = $operation();
			}
		} catch ( Throwable $error ) {
			$result = $this->unavailable_error();
		} finally {
			if ( $restore_needed && is_bool( $previous ) ) {
				try {
					$restored_from = $database->suppress_errors( $previous );
					$restored_state = $database->suppress_errors( $previous );
					if ( ! is_bool( $restored_from ) || true !== $restored_from || ! is_bool( $restored_state ) || $previous !== $restored_state ) {
						$restore_ok = false;
					}
				} catch ( Throwable $error ) {
					$restore_ok = false;
				}
			}
		}
		return $restore_ok ? $result : $this->unavailable_error();
	}

	private function unavailable_error(): WP_Error {
		return new WP_Error( 'registration_attempt_unavailable', self::unavailable_message(), [ 'status' => 503 ] );
	}

	private function conflict_error(): WP_Error {
		return new WP_Error( 'registration_attempt_conflict', self::conflict_message(), [ 'status' => 409 ] );
	}

	private function busy_error(): WP_Error {
		return new WP_Error( 'registration_busy', self::busy_message(), [ 'status' => 409 ] );
	}

	private function invalid_error(): WP_Error {
		return new WP_Error( 'registration_attempt_invalid', self::invalid_message(), [ 'status' => 400 ] );
	}
}
