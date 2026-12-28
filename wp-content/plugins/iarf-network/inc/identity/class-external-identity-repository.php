<?php
declare( strict_types = 1 );

/** Stable issuer/subject bindings, independent of email and account roles. */
final class IARF_External_Identity_Repository {
	public const GOOGLE_ISSUER = 'https://accounts.google.com';
	/** Bumped with the table definition. install_schema() writes it only after the table passed its checks. */
	public const SCHEMA_VERSION = '1.0.0';
	public const SCHEMA_OPTION = 'iarf_external_identity_db_version';
	private ?int $probed_connection = null;
	private array $owned_subject_locks = [];
	public function __construct( private ?object $database = null ) {}

	/** Ordinary requests: the table was verified when its version was written, so nothing is created or inspected here. */
	public function ensure_schema(): true|WP_Error {
		return IARF_Schema_Version::is_current( self::SCHEMA_OPTION, self::SCHEMA_VERSION ) ? true : $this->unavailable();
	}

	/** Creates and verifies the table, then writes its version. Enabling Google and the schema update call this. */
	public function install_schema(): true|WP_Error {
		try {
			$db = $this->db(); $table = $this->table( $db );
			$ready = $this->quiet( $db, function() use ( $db, $table ) {
				if ( ! function_exists( 'dbDelta' ) ) { require_once ABSPATH . 'wp-admin/includes/upgrade.php'; }
				$sql = "CREATE TABLE {$table} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					user_id bigint(20) unsigned NOT NULL,
					issuer varbinary(255) NOT NULL,
					subject varbinary(255) NOT NULL,
					linked_at datetime NOT NULL,
					email_authority varchar(24) NOT NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY issuer_subject (issuer,subject),
					UNIQUE KEY user_issuer (user_id,issuer)
				) {$db->get_charset_collate()} ENGINE=InnoDB;";
				dbDelta( $sql );
				if ( '' !== $db->last_error ) { return $this->unavailable(); }
				$status = $db->get_row( $db->prepare( 'SHOW TABLE STATUS WHERE Name=%s', $table ), ARRAY_A );
				if ( '' !== $db->last_error || ! is_array( $status ) || 'innodb' !== strtolower( $status['Engine'] ?? '' ) ) { return $this->unavailable(); }
				$columns = $db->get_results( "SHOW FULL COLUMNS FROM {$table}", ARRAY_A );
				if ( '' !== $db->last_error || ! is_array( $columns ) ) { return $this->unavailable(); }
				$types = [];
				foreach ( $columns as $column ) { $types[ $column['Field'] ] = strtolower( $column['Type'] ); }
				if ( 'varbinary(255)' !== ( $types['issuer'] ?? '' ) || 'varbinary(255)' !== ( $types['subject'] ?? '' ) || 1 !== preg_match( '/\Abigint(?:\(20\))? unsigned\z/D', $types['user_id'] ?? '' ) || 'datetime' !== ( $types['linked_at'] ?? '' ) || 'varchar(24)' !== ( $types['email_authority'] ?? '' ) ) { return $this->unavailable(); }
				$indexes = $db->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );
				if ( '' !== $db->last_error || ! is_array( $indexes ) ) { return $this->unavailable(); }
				$found = [];
				foreach ( $indexes as $index ) {
					if ( 0 === (int) $index['Non_unique'] && null === ( $index['Sub_part'] ?? null ) ) { $found[ $index['Key_name'] ][ (int) $index['Seq_in_index'] ] = $index['Column_name']; }
				}
				foreach ( $found as &$columns ) { ksort( $columns ); $columns = array_values( $columns ); }
				unset( $columns );
				return in_array( [ 'issuer', 'subject' ], $found, true ) && in_array( [ 'user_id', 'issuer' ], $found, true ) ? true : $this->unavailable();
			} );
			if ( true !== $ready ) { return $ready; }
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, true );
			return IARF_Schema_Version::is_current( self::SCHEMA_OPTION, self::SCHEMA_VERSION ) ? true : $this->unavailable();
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** Full table name, for the schema registry and Site Health. */
	public static function table_name(): string {
		return $GLOBALS['wpdb']->prefix . 'iarf_external_identities';
	}

	public function find( string $issuer, string $subject ): array|null|WP_Error {
		if ( ! $this->valid_identity( $issuer, $subject ) ) { return $this->unavailable(); }
		try {
			$db = $this->db(); $table = $this->table( $db );
			return $this->quiet( $db, fn() => $this->row( $db, $db->prepare( "SELECT user_id,issuer,subject,linked_at,email_authority FROM {$table} WHERE issuer=%s AND subject=%s", $issuer, $subject ) ) );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function for_user( int $owner_id, string $issuer = self::GOOGLE_ISSUER ): array|null|WP_Error {
		if ( $owner_id <= 0 || self::GOOGLE_ISSUER !== $issuer ) { return $this->unavailable(); }
		try {
			$db = $this->db(); $table = $this->table( $db );
			return $this->quiet( $db, fn() => $this->row( $db, $db->prepare( "SELECT user_id,issuer,subject,linked_at,email_authority FROM {$table} WHERE user_id=%d AND issuer=%s", $owner_id, $issuer ) ) );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** Serialize all subject mutation and Native enrollment on one database connection. */
	public function with_subject_lock( string $issuer, string $subject, callable $callback ): mixed {
		if ( ! $this->valid_identity( $issuer, $subject ) ) { return $this->unavailable(); }
		try {
			$db = $this->db(); $table = $this->table( $db );
			$name = 'iarf_gid_' . substr( hash( 'sha256', json_encode( [ 'subject-lock-v1', $table, $issuer, $subject ], JSON_THROW_ON_ERROR ) ), 0, 55 );
			return $this->quiet( $db, function() use ( $db, $name, $callback ) {
				$connection = $this->connection( $db );
				if ( isset( $this->owned_subject_locks[ $name ] ) ) {
					if ( $this->owned_subject_locks[ $name ] !== $connection || ! $this->owns_lock( $db, $name, $connection ) ) { return $this->unavailable(); }
					return $callback();
				}
				if ( ! $this->probe_multiple_locks( $db, $connection ) ) { return $this->unavailable(); }
				$result = $this->unavailable(); $released = false; $acquired = false;
				try {
					$raw = $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
					$acquired = in_array( $raw, [ 1, '1' ], true );
					if ( '' === $db->last_error && in_array( $raw, [ 0, '0' ], true ) ) { $result = $this->conflict(); }
					elseif ( '' === $db->last_error && $acquired ) {
						$this->owned_subject_locks[ $name ] = $connection;
						if ( $this->owns_lock( $db, $name, $connection ) ) { $result = $callback(); }
						if ( ! $this->owns_lock( $db, $name, $connection ) ) { $result = $this->unavailable(); }
					}
				} catch ( Throwable $error ) { $result = $this->unavailable(); }
				finally {
					unset( $this->owned_subject_locks[ $name ] );
					try { $released = $this->release_lock( $db, $name ); } catch ( Throwable $error ) { $released = false; }
				}
				return $acquired && ! $released ? $this->unavailable() : $result;
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function bind( int $owner_id, string $issuer, string $subject, string $email_authority ): true|WP_Error {
		$result = $this->with_subject_lock( $issuer, $subject, fn() => $this->bind_unlocked( $owner_id, $issuer, $subject, $email_authority ) );
		return true === $result || $result instanceof WP_Error ? $result : $this->unavailable();
	}

	private function bind_unlocked( int $owner_id, string $issuer, string $subject, string $email_authority ): true|WP_Error {
		if ( $owner_id <= 0 || ! $this->valid_identity( $issuer, $subject ) || ! in_array( $email_authority, [ 'google_authoritative', 'email_challenge', 'local_reauth' ], true ) ) { return $this->unavailable(); }
		try {
			$db = $this->db(); $table = $this->table( $db );
			return $this->quiet( $db, function() use ( $db, $table, $owner_id, $issuer, $subject, $email_authority ) {
				$existing = $this->find( $issuer, $subject );
				if ( $existing instanceof WP_Error ) { return $existing; }
				if ( null !== $existing ) { return $existing['user_id'] === $owner_id ? true : $this->conflict(); }
				$other = $this->for_user( $owner_id, $issuer );
				if ( $other instanceof WP_Error ) { return $other; }
				if ( null !== $other ) { return $this->conflict(); }
				$db->query( $db->prepare( "INSERT IGNORE INTO {$table} (user_id,issuer,subject,linked_at,email_authority) VALUES (%d,%s,%s,%s,%s)", $owner_id, $issuer, $subject, gmdate( 'Y-m-d H:i:s' ), $email_authority ) );
				if ( '' !== $db->last_error ) { return $this->unavailable(); }
				$readback = $this->find( $issuer, $subject );
				return is_array( $readback ) && $readback['user_id'] === $owner_id ? true : ( $readback instanceof WP_Error ? $readback : $this->conflict() );
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** Internal: caller has just established the same owner's local recovery proof. */
	public function unlink( int $owner_id, string $subject ): true|WP_Error {
		$result = $this->with_subject_lock( self::GOOGLE_ISSUER, $subject, fn() => $this->unlink_unlocked( $owner_id, $subject ) );
		return true === $result || $result instanceof WP_Error ? $result : $this->unavailable();
	}

	private function unlink_unlocked( int $owner_id, string $subject ): true|WP_Error {
		if ( $owner_id <= 0 || ! $this->valid_identity( self::GOOGLE_ISSUER, $subject ) ) { return $this->unavailable(); }
		try {
			$db = $this->db(); $table = $this->table( $db );
			return $this->quiet( $db, function() use ( $db, $table, $owner_id, $subject ) {
				$db->query( $db->prepare( "DELETE FROM {$table} WHERE user_id=%d AND issuer=%s AND subject=%s", $owner_id, self::GOOGLE_ISSUER, $subject ) );
				if ( '' !== $db->last_error ) { return $this->unavailable(); }
				$readback = $this->for_user( $owner_id );
				return null === $readback ? true : $this->unavailable();
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** Detect single-lock engines directly, without a database-version guess. */
	private function probe_multiple_locks( object $db, int $connection ): bool {
		if ( $this->probed_connection === $connection ) { return true; }
		$names = [ 'iarf_gid_probe_' . bin2hex( random_bytes( 16 ) ), 'iarf_gid_probe_' . bin2hex( random_bytes( 16 ) ) ];
		$passed = false; $released = true;
		try {
			$first = $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 0)', $names[0] ) );
			if ( '' !== $db->last_error || ! in_array( $first, [ 1, '1' ], true ) ) { return false; }
			$second = $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 0)', $names[1] ) );
			if ( '' !== $db->last_error || ! in_array( $second, [ 1, '1' ], true ) ) { return false; }
			$passed = $this->owns_lock( $db, $names[0], $connection ) && $this->owns_lock( $db, $names[1], $connection );
		} catch ( Throwable $error ) { $passed = false; }
		finally {
			foreach ( array_reverse( $names ) as $name ) {
				try { if ( ! $this->release_lock( $db, $name ) ) { $released = false; } } catch ( Throwable $error ) { $released = false; }
			}
		}
		if ( $passed && $released ) { $this->probed_connection = $connection; return true; }
		return false;
	}
	private function connection( object $db ): int {
		$value = $db->get_var( 'SELECT CONNECTION_ID()' );
		if ( '' !== $db->last_error || ! ( is_int( $value ) || is_string( $value ) ) || 1 !== preg_match( '/\A[1-9][0-9]*\z/D', (string) $value ) ) { throw new RuntimeException(); }
		return (int) $value;
	}
	private function owns_lock( object $db, string $name, int $connection ): bool {
		if ( $this->connection( $db ) !== $connection ) { return false; }
		$owner = $db->get_var( $db->prepare( 'SELECT IS_USED_LOCK(%s)', $name ) );
		return '' === $db->last_error && ( is_int( $owner ) || is_string( $owner ) ) && (int) $owner === $connection;
	}
	private function release_lock( object $db, string $name ): bool {
		$db->last_error = '';
		$result = $db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		return '' === $db->last_error && in_array( $result, [ 1, '1' ], true );
	}

	private function valid_identity( string $issuer, string $subject ): bool {
		return self::GOOGLE_ISSUER === $issuer && strlen( $subject ) <= 255 && 1 === preg_match( '/\A[\x20-\x7E]+\z/D', $subject ) && '' !== trim( $subject );
	}
	private function row( object $db, string $sql ): array|null|WP_Error {
		$rows = $db->get_results( $sql, ARRAY_A );
		if ( '' !== $db->last_error || ! is_array( $rows ) || count( $rows ) > 1 ) { return $this->unavailable(); }
		if ( [] === $rows ) { return null; }
		$row = $rows[0];
		if ( (int) ( $row['user_id'] ?? 0 ) <= 0 || ! $this->valid_identity( $row['issuer'] ?? '', $row['subject'] ?? '' ) || ! in_array( $row['email_authority'] ?? null, [ 'google_authoritative', 'email_challenge', 'local_reauth' ], true ) ) { return $this->unavailable(); }
		$row['user_id'] = (int) $row['user_id']; return $row;
	}
	private function db(): object { $db = $this->database ?? ( $GLOBALS['wpdb'] ?? null ); if ( ! is_object( $db ) ) { throw new RuntimeException(); } return $db; }
	private function table( object $db ): string { $table = $db->prefix . 'iarf_external_identities'; if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) { throw new RuntimeException(); } return $table; }
	private function quiet( object $db, callable $callback ): mixed { $before = $db->suppress_errors( true ); try { $db->last_error = ''; return $callback(); } finally { $db->suppress_errors( $before ); } }
	private function unavailable(): WP_Error { return new WP_Error( 'google_identity_unavailable', 'Identity service is unavailable.', [ 'status' => 503 ] ); }
	private function conflict(): WP_Error { return new WP_Error( 'google_identity_binding_conflict', 'Identity binding has changed.', [ 'status' => 409 ] ); }
}
