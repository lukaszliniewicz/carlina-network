<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IARF_Registration_Attempt_Store', false ) ) {
	require_once __DIR__ . '/class-registration-attempt-store.php';
}

/**
 * Keeps the sign-up and journal rows of registration to what the account needs,
 * exports them, and removes them when the person goes. Every write names the
 * person (user id or e-mail) or the one sign-up it belongs to.
 */
final class IARF_Registration_Privacy {
	public const RETENTION_DAYS = 30;
	/** The moment the daily job first ran. Rows made before it are the owner's to decide, with WP-CLI. */
	public const SINCE_OPTION = 'iarf_registration_retention_since';
	private const DAILY_HOOK = 'iarf_registration_retention';
	/** Secrets and internal digests stay out of exports. */
	private const HIDDEN_META = [ 'password', 'activation_key', 'iarf_registration_attempt', 'iarf_registration_schema_revision' ];

	private ?object $database;

	public function __construct( ?object $database = null ) {
		$this->database = $database;
	}

	public static function register_hooks(): void {
		add_action( 'deleted_user', [ self::class, 'on_user_deleted' ], 10, 3 );
		add_action( self::DAILY_HOOK, [ self::class, 'run_daily' ], 10, 0 );
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'iarf-network registration-cleanup', static fn( $args, $assoc_args ) => self::cli_cleanup( $args, $assoc_args ) );
		}
	}

	public static function on_user_deleted( int $user_id, $reassign = null, $user = null ): void {
		$email = is_object( $user ) && is_string( $user->user_email ?? null ) ? $user->user_email : '';
		try {
			( new self() )->erase( $user_id, $email );
		} catch ( Throwable $error ) {
			error_log( '[IARF registration] erase after deletion failed: ' . $error->getMessage() );
		}
	}

	/**
	 * Daily clean-up. The first run only records the moment it ran; later runs change rows
	 * made after that moment. Rows made before it wait for WP-CLI with --apply.
	 */
	public static function run_daily( ?int $now = null ): void {
		try {
			$now ??= time();
			$since = self::retention_since();
			if ( null === $since ) {
				update_option( self::SINCE_OPTION, $now, false );
				return;
			}
			( new self() )->purge( $now, true, $since );
		} catch ( Throwable $error ) {
			error_log( '[IARF registration] retention failed: ' . $error->getMessage() );
		}
	}

	/** The moment the daily job first ran, or null before that. */
	public static function retention_since(): ?int {
		$value = get_option( self::SINCE_OPTION, null );
		return null === $value || false === $value || '' === $value ? null : max( 0, (int) $value );
	}

	/**
	 * WP-CLI: counts by default. With --apply it changes every row, including those made before
	 * the daily job's moment, then sets the moment to zero so the daily job covers all later rows.
	 */
	public static function cli_cleanup( array $args, array $assoc_args, ?int $now = null ): void {
		$now ??= time();
		$apply = isset( $assoc_args['apply'] );
		$privacy = new self();
		$all = $privacy->purge( $now, $apply );
		foreach ( $all as $label => $count ) {
			WP_CLI::log( $label . ': ' . $count );
		}
		$since = self::retention_since();
		if ( $apply ) {
			update_option( self::SINCE_OPTION, 0, false );
			WP_CLI::log( 'Every row is now covered by the daily job.' );
			return;
		}
		if ( null !== $since ) {
			$daily = $privacy->purge( $now, false, $since );
			WP_CLI::log( sprintf(
				'The daily job covers %d of these %d changes (rows made after %s UTC). The rest are older and change only with --apply.',
				self::changes( $daily ),
				self::changes( $all ),
				gmdate( 'Y-m-d H:i:s', $since )
			) );
		}
		WP_CLI::log( 'Counted only. Run again with --apply to change the rows.' );
	}

	/** The changes a clean-up would make, leaving out the sign-ups that membership requests hold. */
	private static function changes( array $counts ): int {
		return $counts['completed_signups_to_strip'] + $counts['completed_signups_without_journal_to_strip'] + $counts['signups_never_activated'] + $counts['journal_rows_past_retention'];
	}

	/** The person's sign-up data and journal rows without passwords, secrets or digests. */
	public function export( int $user_id, string $email ): array {
		$signups = [];
		$attempts = [];
		foreach ( $this->signup_ids_for( $user_id, trim( $email ) ) as $signup_id ) {
			foreach ( $this->read_rows( 'SELECT signup_id, user_login, user_email, registered, activated, active, meta FROM ' . $this->signups() . ' WHERE signup_id = %d', [ $signup_id ] ) as $row ) {
				$row['meta'] = $this->exportable_meta( $row['meta'] );
				$signups[] = $row;
			}
			foreach ( $this->read_rows( 'SELECT state, signup_id, user_id, created_at, updated_at FROM ' . $this->attempts() . ' WHERE signup_id = %d', [ $signup_id ] ) as $row ) {
				$attempts[] = $row;
			}
		}
		if ( $user_id > 0 ) {
			foreach ( $this->read_rows( 'SELECT state, signup_id, user_id, created_at, updated_at FROM ' . $this->attempts() . ' WHERE user_id = %d', [ $user_id ] ) as $row ) {
				$attempts[] = $row;
			}
		}
		$unique = [];
		foreach ( $attempts as $attempt ) {
			$unique[ serialize( $attempt ) ] = $attempt;
		}
		return [ 'signups' => $signups, 'registration_attempts' => array_values( $unique ) ];
	}

	/** Removes one person's sign-up rows and journal rows. Returns the number of rows removed. */
	public function erase( int $user_id, string $email ): int {
		$email = trim( $email );
		if ( $user_id <= 0 && '' === $email ) {
			return 0;
		}
		$removed = 0;
		foreach ( $this->signup_ids_for( $user_id, $email ) as $signup_id ) {
			$removed += $this->write( 'DELETE FROM ' . $this->attempts() . ' WHERE signup_id = %d', [ $signup_id ] );
			$removed += $this->write( 'DELETE FROM ' . $this->signups() . ' WHERE signup_id = %d', [ $signup_id ] );
		}
		if ( '' !== $email ) {
			$removed += $this->write( 'DELETE FROM ' . $this->signups() . ' WHERE LOWER(user_email) = LOWER(%s)', [ $email ] );
		}
		if ( $user_id > 0 ) {
			$removed += $this->write( 'DELETE FROM ' . $this->attempts() . ' WHERE user_id = %d', [ $user_id ] );
		}
		return $removed;
	}

	/**
	 * Drops the password and answers from a completed sign-up. Refuses a row that
	 * does not belong to this journal key, so a stale key cannot touch another account.
	 */
	public function strip_completed( int $signup_id, string $attempt_hash, string $schema_revision ): true|WP_Error {
		$plan = $this->strip_plan( $signup_id, $attempt_hash, $schema_revision );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( null === $plan ) {
			return true;
		}
		return $this->write_meta( $signup_id, $plan ) ? true : $this->refused();
	}

	/**
	 * The clean-up. With $since only rows made after that moment are touched (the daily job);
	 * without it every row is (WP-CLI). A count with $apply false changes nothing. Completed
	 * sign-ups are stripped, those without a journal row of all that the account holds itself;
	 * sign-ups never activated are removed unless BuddyPress membership
	 * requests hold them for an administrator; journal rows past retention are removed, except
	 * the rows of a held sign-up.
	 */
	public function purge( int $now, bool $apply, ?int $since = null ): array {
		$cutoff = gmdate( 'Y-m-d H:i:s', $now - self::RETENTION_DAYS * DAY_IN_SECONDS );
		$floor = null === $since ? null : gmdate( 'Y-m-d H:i:s', $since );
		$floor_args = null === $floor ? [] : [ $floor ];
		$held = self::membership_requests_hold_signups();

		$stripped = 0;
		$completed = $this->read_rows(
			'SELECT a.key_hash, a.schema_revision, a.signup_id FROM ' . $this->attempts() . ' a INNER JOIN ' . $this->signups() . ' s ON s.signup_id = a.signup_id WHERE a.state = %s AND a.signup_id > %d' . ( null === $floor ? '' : ' AND s.registered > %s' ),
			array_merge( [ 'completed', 0 ], $floor_args )
		);
		foreach ( $completed as $row ) {
			$signup_id = (int) $row['signup_id'];
			$plan = $this->strip_plan( $signup_id, (string) $row['key_hash'], (string) $row['schema_revision'] );
			if ( null === $plan || is_wp_error( $plan ) ) {
				continue;
			}
			$stripped++;
			if ( $apply ) {
				$this->strip_completed( $signup_id, (string) $row['key_hash'], (string) $row['schema_revision'] );
			}
		}

		$unjournalled = 0;
		foreach ( $this->unjournalled_signups( $floor ) as $row ) {
			$plan = $this->unjournalled_plan( $row );
			if ( null === $plan ) {
				continue;
			}
			$unjournalled++;
			if ( $apply ) {
				$this->write_meta( (int) $row['signup_id'], $plan );
			}
		}

		$stale = $this->count_or_delete(
			$this->signups(),
			'active = 0 AND registered < %s' . ( null === $floor ? '' : ' AND registered > %s' ),
			array_merge( [ $cutoff ], $floor_args ),
			$apply && ! $held
		);

		$journal_where = 'created_at < %s' . ( null === $floor ? '' : ' AND created_at > %s' );
		if ( $held ) {
			// The journal row of a sign-up that waits for an administrator stays, so a form sent again
			// meets the pending request instead of a second one.
			$journal_where .= ' AND signup_id NOT IN (SELECT signup_id FROM ' . $this->signups() . ' WHERE active = 0)';
		}

		return [
			'completed_signups_to_strip' => $stripped,
			'completed_signups_without_journal_to_strip' => $unjournalled,
			'signups_never_activated' => $held ? 0 : $stale,
			'signups_held_for_membership_requests' => $held ? $stale : 0,
			'journal_rows_past_retention' => $this->count_or_delete( $this->attempts(), $journal_where, array_merge( [ $cutoff ], $floor_args ), $apply ),
		];
	}

	/**
	 * BuddyPress membership requests keep an inactive sign-up for an administrator to decide on,
	 * so the clean-up never removes it as abandoned.
	 */
	private static function membership_requests_hold_signups(): bool {
		return function_exists( 'bp_get_membership_requests_required' ) && (bool) bp_get_membership_requests_required();
	}

	/** @return array{raw: string, kept: array}|null|WP_Error Null when nothing is left to strip. */
	private function strip_plan( int $signup_id, string $attempt_hash, string $schema_revision ): array|null|WP_Error {
		if ( $signup_id <= 0 ) {
			return $this->refused();
		}
		$row = $this->read_rows( 'SELECT signup_id, active, meta FROM ' . $this->signups() . ' WHERE signup_id = %d', [ $signup_id ] )[0] ?? null;
		$meta = null === $row ? null : maybe_unserialize( $row['meta'] );
		if ( null === $row || 1 !== (int) $row['active'] || ! is_array( $meta )
			|| ( $meta['iarf_registration_attempt'] ?? null ) !== $attempt_hash
			|| ( $meta['iarf_registration_schema_revision'] ?? null ) !== $schema_revision
		) {
			return $this->refused();
		}
		$kept = array_filter( $meta, static fn( $key ) => ! self::is_answer_key( (string) $key ), ARRAY_FILTER_USE_KEY );
		return $kept === $meta ? null : [ 'raw' => (string) $row['meta'], 'kept' => $kept ];
	}

	/** @param array{raw: string, kept: array} $plan */
	private function write_meta( int $signup_id, array $plan ): bool {
		return 1 === $this->write( 'UPDATE ' . $this->signups() . ' SET meta = %s WHERE signup_id = %d AND meta = %s', [ maybe_serialize( $plan['kept'] ), $signup_id, $plan['raw'] ] );
	}

	/** Finished sign-ups that still hold a password or answers and have no journal row: made before the journal, or outlived by it. */
	private function unjournalled_signups( ?string $floor ): array {
		return $this->read_rows(
			'SELECT s.signup_id, s.user_login, s.user_email, s.meta FROM ' . $this->signups() . ' s WHERE s.active = 1 AND (s.meta LIKE %s OR s.meta LIKE %s)'
				. ' AND NOT EXISTS (SELECT 1 FROM ' . $this->attempts() . ' a WHERE a.signup_id = s.signup_id)' . ( null === $floor ? '' : ' AND s.registered > %s' ),
			array_merge( [ '%"password"%', '%"field_%' ], null === $floor ? [] : [ $floor ] )
		);
	}

	/**
	 * The password goes, and so does every answer that the account holds itself. An answer the account lacks stays:
	 * nothing says whether it ever got there.
	 *
	 * @return array{raw: string, kept: array}|null Null when nothing is left to strip.
	 */
	private function unjournalled_plan( array $row ): ?array {
		$meta = maybe_unserialize( $row['meta'] );
		if ( ! is_array( $meta ) ) {
			return null;
		}
		$answered = [];
		foreach ( $meta as $key => $value ) {
			if ( 1 === preg_match( '/\Afield_(\d+)\z/D', (string) $key, $match ) && '' !== trim( is_array( $value ) ? implode( '', array_filter( $value, 'is_scalar' ) ) : (string) $value ) ) {
				$answered[] = (int) $match[1];
			}
		}
		$missing = [] === $answered ? [] : $this->fields_without_value( (string) $row['user_email'], (string) $row['user_login'], $answered );
		$kept = array_filter( $meta, static function ( $key ) use ( $missing ): bool {
			return ! self::is_answer_key( (string) $key )
				|| ( 1 === preg_match( '/\Afield_(\d+)(?:_|\z)/', (string) $key, $match ) && in_array( (int) $match[1], $missing, true ) );
		}, ARRAY_FILTER_USE_KEY );
		return $kept === $meta ? null : [ 'raw' => (string) $row['meta'], 'kept' => $kept ];
	}

	/**
	 * Which of these profile fields the person's account has no value for. The login name and the address can lead
	 * to two accounts; then a field counts as missing when either of them lacks it. None when no account is left, and
	 * none for a field that is gone; all of them when profiles cannot be read.
	 *
	 * @param int[] $field_ids
	 * @return int[]
	 */
	private function fields_without_value( string $email, string $login, array $field_ids ): array {
		$users = $this->read_rows(
			'SELECT ID FROM ' . $this->table_name( (string) ( $this->database()->users ?? '' ) ) . " WHERE (user_login = %s AND user_login <> '') OR (user_email = %s AND user_email <> '')",
			[ $login, $email ]
		);
		if ( [] === $users ) {
			return [];
		}
		$profile = function_exists( 'buddypress' ) ? ( buddypress()->profile ?? null ) : null;
		if ( empty( $profile->table_name_data ) || empty( $profile->table_name_fields ) ) {
			return $field_ids;
		}
		$missing = [];
		foreach ( $users as $user ) {
			$rows = $this->read_rows(
				'SELECT f.id FROM ' . $this->table_name( $profile->table_name_fields ) . ' f WHERE f.id IN (' . implode( ',', array_fill( 0, count( $field_ids ), '%d' ) ) . ')'
					. ' AND NOT EXISTS (SELECT 1 FROM ' . $this->table_name( $profile->table_name_data ) . " d WHERE d.field_id = f.id AND d.user_id = %d AND d.value <> '')",
				[ ...$field_ids, (int) $user['ID'] ]
			);
			foreach ( $rows as $row ) {
				$missing[] = (int) $row['id'];
			}
		}
		return array_values( array_unique( $missing ) );
	}

	private static function is_answer_key( string $key ): bool {
		return 'password' === $key || str_starts_with( $key, 'field_' );
	}

	/** @return array<string, mixed> */
	private function exportable_meta( mixed $raw ): array {
		$meta = maybe_unserialize( $raw );
		return is_array( $meta ) ? array_diff_key( $meta, array_flip( self::HIDDEN_META ) ) : [];
	}

	/** @return int[] Sign-up ids of this person: by e-mail, and by their journal rows. */
	private function signup_ids_for( int $user_id, string $email ): array {
		$ids = [];
		if ( '' !== $email ) {
			foreach ( $this->read_rows( 'SELECT signup_id FROM ' . $this->signups() . ' WHERE LOWER(user_email) = LOWER(%s)', [ $email ] ) as $row ) {
				$ids[] = (int) $row['signup_id'];
			}
		}
		if ( $user_id > 0 ) {
			foreach ( $this->read_rows( 'SELECT signup_id FROM ' . $this->attempts() . ' WHERE user_id = %d AND signup_id > %d', [ $user_id, 0 ] ) as $row ) {
				$ids[] = (int) $row['signup_id'];
			}
		}
		return array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
	}

	private function count_or_delete( string $table, string $where, array $args, bool $apply ): int {
		$total = (int) ( $this->read_rows( "SELECT COUNT(*) AS total FROM {$table} WHERE {$where}", $args )[0]['total'] ?? 0 );
		return $apply && $total > 0 ? $this->write( "DELETE FROM {$table} WHERE {$where}", $args ) : $total;
	}

	private function read_rows( string $sql, array $args ): array {
		$database = $this->database();
		$rows = $database->get_results( [] === $args ? $sql : $database->prepare( $sql, ...$args ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) ( $database->last_error ?? '' ) ) {
			throw new RuntimeException( 'Registration rows could not be read.' );
		}
		return $rows;
	}

	private function write( string $sql, array $args ): int {
		$database = $this->database();
		$result = $database->query( [] === $args ? $sql : $database->prepare( $sql, ...$args ) );
		if ( ! is_int( $result ) ) {
			throw new RuntimeException( 'Registration rows could not be changed.' );
		}
		return $result;
	}

	private function database(): object {
		$database = $this->database ?? $GLOBALS['wpdb'] ?? null;
		if ( ! is_object( $database ) ) {
			throw new RuntimeException( 'The database is unavailable.' );
		}
		return $database;
	}

	private function signups(): string {
		$database = $this->database();
		$table = is_string( $database->signups ?? null ) ? $database->signups : ( $database->base_prefix ?? '' ) . 'signups';
		return $this->table_name( $table );
	}

	private function attempts(): string {
		return $this->table_name( IARF_Registration_Attempt_Store::table() );
	}

	private function table_name( string $table ): string {
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) {
			throw new RuntimeException( 'The registration table name is invalid.' );
		}
		return $table;
	}

	private function refused(): WP_Error {
		return new WP_Error( 'registration_privacy_refused', 'This registration request has changed. Reload the form before trying again.', [ 'status' => 409 ] );
	}
}
