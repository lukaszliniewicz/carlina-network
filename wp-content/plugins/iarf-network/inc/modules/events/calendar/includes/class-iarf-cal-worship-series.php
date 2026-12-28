<?php
/**
 * Durable metadata for managed linked-worship series.
 *
 * The row is a bounded header for one managed series: the canonical planner
 * rule, the original local start/end and zone, and the ordered set of native
 * Calendar event IDs that materialise the series. It is never a second event
 * store: titles, descriptions, links, passwords and every other event field
 * stay on the native dated row, which remains the sole event of record.
 *
 * The header is retained when every occurrence is cancelled, so a series
 * identity cannot be silently reused for a different schedule.
 *
 * The original canonical schedule is immutable. A later reviewed revision is
 * recorded beside it, never in place of it: an optional closed
 * `latest_revision` wrapper in the schedule column (local `effective_from` plus
 * the replacement rule, first start, first end and zone) and an optional
 * `planned_start_utc`/`planned_end_utc` pair on each slot for which the series
 * expects specific times. Slots without the pair keep the original schedule as
 * their baseline. Neither wrapper stores titles, descriptions, links or
 * credentials; the native dated row stays the sole event of record.
 *
 * Reads and writes never own a transaction. The caller must hold an active
 * transaction (and the series lock) and remains responsible for commit or
 * rollback. Schema creation is separate and refuses to run inside a request
 * transaction.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class IARF_Cal_Worship_Series_Storage {

	const SCHEMA_VERSION   = '1';
	const SCHEMA_OPTION    = 'iarf_cal_worship_series_schema_version';
	const RETRY_TRANSIENT  = 'iarf_cal_worship_series_schema_retry';

	/** Maximum recurrence identity length, matching the native varchar(36). */
	const MAX_RECURRENCE_ID_LENGTH = 36;

	/** Maximum number of materialised occurrences in one series. */
	const MAX_SLOTS = 100;

	/** Maximum retained horizon, in civil years after the original anchor. */
	const HORIZON_YEARS = 10;

	/**
	 * Serialized size ceilings for the two JSON columns.
	 *
	 * The occurrence list may carry an optional planned-time pair per slot, so
	 * its ceiling is raised once, proportionately, from 16 KB to 32 KB. That is
	 * the maximum: a 100-slot list with every pair stays well inside it.
	 */
	const MAX_SCHEDULE_BYTES = 8192;
	const MAX_SLOTS_BYTES    = 32768;

	/** Maximum IANA time-zone identifier length. */
	const MAX_ZONE_LENGTH = 64;

	/** Allowed keys of the stored original schedule wrapper. */
	const SCHEDULE_KEYS = array( 'rule', 'first_start_local', 'first_end_local', 'zone' );

	/**
	 * Allowed keys of the optional latest-revision wrapper.
	 *
	 * `effective_from` is the local cutoff the replacement applies from; the
	 * remaining keys are the immutable replacement schedule, in the same closed
	 * shape as SCHEDULE_KEYS. No event data is ever accepted here.
	 */
	const LATEST_REVISION_KEYS = array( 'effective_from', 'rule', 'first_start_local', 'first_end_local', 'zone' );

	/**
	 * Allowed keys of the canonical planner rule.
	 *
	 * Kept in sync with IARF_Cal_Worship_Recurrence::RULE_KEYS. The planner owns
	 * the rule semantics; this list only bounds what may be persisted.
	 */
	const RULE_KEYS = array( 'freq', 'interval', 'byweekday', 'bymonthday', 'byordinal', 'season_months', 'exclude_dates', 'count', 'until' );

	/** Allowed keys of one baseline slot. No event data is accepted. */
	const SLOT_KEYS = array( 'local_date', 'event_id', 'cancelled' );

	/**
	 * Allowed keys of one slot carrying an expected planned-time pair.
	 *
	 * The pair is optional and always both-or-neither. It records the times the
	 * series expects this occurrence to have, independent of any later native
	 * correction, so a second deliberate revision can compare against it.
	 */
	const PLANNED_SLOT_KEYS = array( 'local_date', 'event_id', 'cancelled', 'planned_start_utc', 'planned_end_utc' );

	/**
	 * Fully-prefixed series metadata table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'iarf_cal_worship_series';
	}

	/**
	 * Whether the verified series schema version is installed.
	 *
	 * A missing option means installation has not been observed complete, so
	 * every read and write fails closed instead of serving a partial store.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return self::SCHEMA_VERSION === (string) get_option( self::SCHEMA_OPTION, '' );
	}

	/**
	 * Create or update the series table and mark the schema only after
	 * observing InnoDB, every required column and the recurrence primary key.
	 *
	 * @return bool
	 */
	public static function install_schema() {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_charset_collate' ) || ! defined( 'ABSPATH' ) ) {
			return false;
		}

		// DDL inside a request transaction is never allowed: MySQL commits it
		// implicitly and the caller's rollback boundary would be a lie.
		$transaction_state = self::caller_transaction_state();
		if ( true === $transaction_state ) {
			/** @internal Trace of a series table install refused inside a transaction. */
			do_action( 'iarf_cal_worship_series_schema_in_transaction', self::table() );
			return false;
		}
		if ( null === $transaction_state ) {
			/** @internal Trace of a series table install refused because the transaction state is unknown. */
			do_action( 'iarf_cal_worship_series_schema_transaction_unknown', self::table() );
			return false;
		}

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE $table (
			recurrence_id varchar(36) NOT NULL,
			schedule_json longtext NOT NULL,
			slots_json longtext NOT NULL,
			revision bigint(20) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (recurrence_id)
		) ENGINE=InnoDB $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		if ( ! self::schema_is_complete() ) {
			/** @internal Trace of a failed series table install, which the storage test reads. */
			do_action( 'iarf_cal_worship_series_schema_incomplete', $table, (string) ( $wpdb->last_error ?? '' ) );
			return false;
		}

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
		return true;
	}

	/**
	 * Install once per schema version on Network-owned Calendar requests.
	 *
	 * This deliberately follows the verified relation-store migration: the
	 * series store cannot be meaningful without the relation store, a failed
	 * verification leaves the version unmarked, and a short backoff stops a
	 * broken install from running dbDelta on every request.
	 *
	 * DDL never runs in a request transaction because init fires before the
	 * REST transaction owner starts one; install_schema() still refuses if a
	 * caller invokes it from inside an active transaction.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( ! defined( 'IARF_CAL_NETWORK_MODULE' ) || ! IARF_CAL_NETWORK_MODULE ) {
			return;
		}
		if ( ! class_exists( 'IARF_Cal_Worship_Catalogue' ) || ! IARF_Cal_Worship_Catalogue::available() ) {
			// Nothing supplies the worship catalogue, so no worship table is created.
			return;
		}
		if ( self::is_available() ) {
			return;
		}
		if ( ! class_exists( 'IARF_Cal_Worship_Relation' ) || ! IARF_Cal_Worship_Relation::is_available() ) {
			// The relation migration owns the first init pass; retry on a later
			// request without repeating DDL for either store.
			return;
		}
		if ( function_exists( 'get_transient' ) && get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}

		if ( self::install_schema() ) {
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( self::RETRY_TRANSIENT );
			}
			return;
		}

		if ( function_exists( 'set_transient' ) ) {
			$ttl = defined( 'MINUTE_IN_SECONDS' ) ? 5 * MINUTE_IN_SECONDS : 300;
			set_transient( self::RETRY_TRANSIENT, 1, $ttl );
		}
	}

	/**
	 * Register the bounded schema migration hook.
	 *
	 * Called from the Calendar bootstrap so a standalone load of this file in
	 * tests never registers WordPress hooks by accident.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'init', array( __CLASS__, 'maybe_install' ), 4 );
		}
	}

	/**
	 * Observe the actual table, its storage engine, required columns and the
	 * recurrence primary key.
	 *
	 * @return bool
	 */
	public static function schema_is_complete() {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return false;
		}

		$table    = self::table();
		$escaped  = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table;
		$observed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $escaped ) );
		if ( (string) $observed !== (string) $table ) {
			return false;
		}

		$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $escaped ), ARRAY_A );
		$engine = is_array( $status ) ? (string) ( $status['Engine'] ?? '' ) : '';

		$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		if ( ! is_array( $columns ) || ! is_array( $indexes ) ) {
			return false;
		}

		$complete = self::schema_specification_is_complete( $columns, $indexes, $engine );
		/** @internal Seam over the check of the Network's own series table. */
		return (bool) apply_filters( 'iarf_cal_worship_series_schema_complete', $complete, $table );
	}

	/**
	 * Pure schema specification check shared with the failure-path test.
	 *
	 * @param array<int,array<string,mixed>> $columns SHOW COLUMNS rows.
	 * @param array<int,array<string,mixed>> $indexes SHOW INDEX rows.
	 * @param string                         $engine  Observed storage engine.
	 * @return bool
	 */
	public static function schema_specification_is_complete( $columns, $indexes, $engine ) {
		if ( 'innodb' !== strtolower( trim( (string) $engine ) ) ) {
			return false;
		}

		$columns_by_name = array();
		foreach ( $columns as $column ) {
			$name = strtolower( (string) ( $column['Field'] ?? '' ) );
			if ( '' !== $name ) {
				$columns_by_name[ $name ] = array(
					'type' => strtolower( trim( (string) ( $column['Type'] ?? '' ) ) ),
					'null' => strtoupper( trim( (string) ( $column['Null'] ?? '' ) ) ),
				);
			}
		}

		foreach ( array( 'recurrence_id', 'schedule_json', 'slots_json', 'revision', 'created_at', 'updated_at' ) as $required_column ) {
			if ( ! isset( $columns_by_name[ $required_column ] ) ) {
				return false;
			}
		}

		$recurrence = $columns_by_name['recurrence_id'];
		if ( 'varchar(36)' !== $recurrence['type'] || 'NO' !== $recurrence['null'] ) {
			return false;
		}

		$revision = $columns_by_name['revision'];
		if ( 'NO' !== $revision['null'] || false === strpos( $revision['type'], 'bigint' ) || false === strpos( $revision['type'], 'unsigned' ) ) {
			return false;
		}

		foreach ( array( 'schedule_json', 'slots_json' ) as $json_column ) {
			if ( 'longtext' !== $columns_by_name[ $json_column ]['type'] || 'NO' !== $columns_by_name[ $json_column ]['null'] ) {
				return false;
			}
		}

		foreach ( array( 'created_at', 'updated_at' ) as $date_column ) {
			if ( 'datetime' !== $columns_by_name[ $date_column ]['type'] ) {
				return false;
			}
		}

		$primary = array();
		$unique  = false;
		foreach ( $indexes as $index ) {
			if ( 'PRIMARY' !== (string) ( $index['Key_name'] ?? '' ) ) {
				continue;
			}
			$position = (int) ( $index['Seq_in_index'] ?? 0 );
			$primary[ $position ] = strtolower( (string) ( $index['Column_name'] ?? '' ) );
			$unique               = ! (int) ( $index['Non_unique'] ?? 1 );
		}
		ksort( $primary );

		return $unique && array_values( $primary ) === array( 'recurrence_id' );
	}

	/**
	 * Read one series header.
	 *
	 * A missing row is null. An unavailable schema, a database failure or
	 * malformed stored data is a WP_Error, never an empty or partial result.
	 *
	 * @param string $recurrence_id Series identity.
	 * @return array{recurrence_id:string,schedule:array<string,mixed>,slots:array<int,array<string,mixed>>,revision:int,created_at:string,updated_at:string}|null|WP_Error
	 */
	public static function get( $recurrence_id ) {
		if ( ! self::is_available() ) {
			return self::schema_unavailable_error();
		}

		$recurrence_id = self::normalize_recurrence_id( $recurrence_id );
		if ( is_wp_error( $recurrence_id ) ) {
			return $recurrence_id;
		}

		$row = self::read_row( $recurrence_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row ) {
			return null;
		}

		return self::decode_row( $row );
	}

	/**
	 * Read the header of an existing native series, to tell managed from generic.
	 *
	 * Unlike get(), this answers for any native recurrence identity:
	 *
	 * - An identity this store would never write (see normalize_recurrence_id())
	 *   cannot have a header, so it is null rather than a 400.
	 * - While the schema version is not yet recorded (first-request install,
	 *   a failed verification awaiting its retry, a table left by an earlier
	 *   attempt), a proven absent table or a readable table without a row for
	 *   this identity is null. A generic series stays editable during that
	 *   window.
	 * - A row that exists while the store is unverified, or any failed read,
	 *   stays an error, so a managed series is never mistaken for a generic one.
	 *
	 * @param string $recurrence_id Native series identity.
	 * @return array<string,mixed>|null|WP_Error
	 */
	public static function find_for_series( $recurrence_id ) {
		$recurrence_id = trim( $recurrence_id );
		if ( '' === $recurrence_id || is_wp_error( self::normalize_recurrence_id( $recurrence_id ) ) ) {
			return null;
		}
		if ( self::is_available() ) {
			return self::get( $recurrence_id );
		}
		if ( false === self::unverified_row_exists( $recurrence_id ) ) {
			return null;
		}
		return self::schema_unavailable_error();
	}

	/**
	 * Whether an unverified table holds a row for one identity.
	 *
	 * @param string $recurrence_id Normalised identity.
	 * @return bool|null False when the table is absent or has no such row, true when it has one, null when unknown.
	 */
	private static function unverified_row_exists( $recurrence_id ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return null;
		}
		$table   = self::table();
		$escaped = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table;
		try {
			$wpdb->last_error = '';
			$observed         = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $escaped ) );
			if ( '' !== self::database_diagnostic( $wpdb ) ) {
				return null;
			}
			if ( null === $observed ) {
				return false;
			}
			if ( (string) $observed !== (string) $table ) {
				return null;
			}
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE recurrence_id = %s LIMIT 1', $table, $recurrence_id ) );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( '' !== self::database_diagnostic( $wpdb ) ) {
			return null;
		}
		return null !== $found;
	}

	/**
	 * Insert one immutable series header.
	 *
	 * Records are never replaced: a second insert for the same identity is a
	 * conflict, so a schedule cannot be silently rewritten underneath its
	 * materialised events.
	 *
	 * @param string              $recurrence_id Series identity.
	 * @param array<string,mixed> $schedule      Canonical planner schedule.
	 * @param array<int,array<string,mixed>> $slots Ordered occurrence slots.
	 * @return true|WP_Error
	 */
	public static function insert( $recurrence_id, array $schedule, array $slots ) {
		global $wpdb;

		$recurrence_id = self::normalize_recurrence_id( $recurrence_id );
		if ( is_wp_error( $recurrence_id ) ) {
			return $recurrence_id;
		}

		$schedule = self::normalize_schedule( $schedule );
		if ( is_wp_error( $schedule ) ) {
			return $schedule;
		}

		$slots = self::normalize_slots( $slots, (string) $schedule['first_start_local'] );
		if ( is_wp_error( $slots ) ) {
			return $slots;
		}

		if ( ! self::is_available() ) {
			return self::schema_unavailable_error();
		}

		$transaction = self::require_caller_transaction();
		if ( is_wp_error( $transaction ) ) {
			return $transaction;
		}

		$schedule_json = self::encode_json( $schedule );
		if ( null === $schedule_json || strlen( $schedule_json ) > self::MAX_SCHEDULE_BYTES ) {
			return self::error( 'iarf_cal_worship_series_schedule_too_large', __( 'The series schedule is too large to store.', 'iarf-network' ), 400 );
		}

		$slots_json = self::encode_json( $slots );
		if ( null === $slots_json || strlen( $slots_json ) > self::MAX_SLOTS_BYTES ) {
			return self::error( 'iarf_cal_worship_series_slots_too_large', __( 'The series occurrence list is too large to store.', 'iarf-network' ), 400 );
		}

		$now              = gmdate( 'Y-m-d H:i:s' );
		$table            = self::table();
		$wpdb->last_error = '';
		$inserted         = $wpdb->insert(
			$table,
			array(
				'recurrence_id' => $recurrence_id,
				'schedule_json' => $schedule_json,
				'slots_json'    => $slots_json,
				'revision'      => 1,
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			$diagnostic = self::database_diagnostic( $wpdb );
			if ( false !== stripos( $diagnostic, 'duplicate' ) ) {
				return self::error( 'iarf_cal_worship_series_already_exists', __( 'A managed series with this identity already exists.', 'iarf-network' ), 409 );
			}
			return self::error( 'iarf_cal_worship_series_insert_failed', __( 'The series metadata could not be saved.', 'iarf-network' ), 503 );
		}
		if ( 1 !== (int) $inserted ) {
			return self::error( 'iarf_cal_worship_series_insert_failed', __( 'The series metadata could not be saved.', 'iarf-network' ), 503 );
		}

		$stored = self::read_row( $recurrence_id );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		if ( null === $stored ) {
			return self::error( 'iarf_cal_worship_series_insert_unverified', __( 'The saved series metadata could not be read back.', 'iarf-network' ), 503 );
		}

		$decoded = self::decode_row( $stored );
		if ( is_wp_error( $decoded ) ) {
			return self::error( 'iarf_cal_worship_series_insert_unverified', __( 'The saved series metadata did not read back intact.', 'iarf-network' ), 503 );
		}
		if ( 1 !== $decoded['revision'] || $decoded['schedule'] !== $schedule || $decoded['slots'] !== $slots ) {
			return self::error( 'iarf_cal_worship_series_insert_unverified', __( 'The saved series metadata did not read back intact.', 'iarf-network' ), 503 );
		}

		return true;
	}

	/**
	 * Mark one occurrence cancelled under an optimistic revision check.
	 *
	 * The header and every slot stay in place. An already-cancelled slot is a
	 * successful no-op: nothing is rewritten and the revision does not move.
	 *
	 * @param string $recurrence_id     Series identity.
	 * @param int    $event_id          Native Calendar event to cancel.
	 * @param int    $expected_revision Revision the caller read.
	 * @return array<string,mixed>|WP_Error Updated metadata.
	 */
	public static function mark_cancelled( $recurrence_id, $event_id, $expected_revision ) {
		return self::set_slot_cancelled_state( $recurrence_id, $event_id, $expected_revision, true );
	}

	/**
	 * Mark one cancelled occurrence active again under the same revision check.
	 *
	 * Only the marker changes: the header, the slot dates, the native event IDs
	 * and the revision fence stay in place. An already-active slot is a
	 * successful no-op with no write and no revision move, so an explicit
	 * current-revision retry cannot resurrect or rewrite anything.
	 *
	 * @param string $recurrence_id     Series identity.
	 * @param int    $event_id          Native Calendar event to restore.
	 * @param int    $expected_revision Revision the caller read.
	 * @return array<string,mixed>|WP_Error Updated metadata.
	 */
	public static function mark_restored( $recurrence_id, $event_id, $expected_revision ) {
		return self::set_slot_cancelled_state( $recurrence_id, $event_id, $expected_revision, false );
	}

	/**
	 * Set one slot's cancellation marker with CAS and a verified read-back.
	 *
	 * The caller owns the transaction and the series lock; this helper never
	 * starts, commits or rolls back, and it never deletes a slot.
	 *
	 * @param string $recurrence_id     Series identity.
	 * @param int    $event_id          Native Calendar event identity.
	 * @param int    $expected_revision Revision the caller read.
	 * @param bool   $cancelled         Desired marker for the selected slot.
	 * @return array<string,mixed>|WP_Error Updated metadata.
	 */
	private static function set_slot_cancelled_state( $recurrence_id, $event_id, $expected_revision, $cancelled ) {
		global $wpdb;

		$recurrence_id = self::normalize_recurrence_id( $recurrence_id );
		if ( is_wp_error( $recurrence_id ) ) {
			return $recurrence_id;
		}

		$event_id = self::normalize_positive_int( $event_id );
		if ( is_wp_error( $event_id ) ) {
			return self::error( 'iarf_cal_worship_series_invalid_event', __( 'The occurrence could not be identified.', 'iarf-network' ), 400 );
		}

		$expected_revision = self::normalize_positive_int( $expected_revision );
		if ( is_wp_error( $expected_revision ) ) {
			return self::error( 'iarf_cal_worship_series_invalid_revision', __( 'The series revision is required.', 'iarf-network' ), 400 );
		}

		if ( ! self::is_available() ) {
			return self::schema_unavailable_error();
		}

		$transaction = self::require_caller_transaction();
		if ( is_wp_error( $transaction ) ) {
			return $transaction;
		}

		$row = self::read_row( $recurrence_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row ) {
			return self::error( 'iarf_cal_worship_series_not_found', __( 'The managed series could not be found.', 'iarf-network' ), 404 );
		}

		$record = self::decode_row( $row );
		if ( is_wp_error( $record ) ) {
			return $record;
		}

		if ( $record['revision'] !== $expected_revision ) {
			return self::revision_conflict_error( $record['revision'] );
		}

		$slot_index = null;
		foreach ( $record['slots'] as $index => $slot ) {
			if ( (int) $slot['event_id'] === $event_id ) {
				$slot_index = $index;
				break;
			}
		}
		if ( null === $slot_index ) {
			return self::error( 'iarf_cal_worship_series_slot_not_found', __( 'That occurrence does not belong to this managed series.', 'iarf-network' ), 404 );
		}

		if ( $cancelled === $record['slots'][ $slot_index ]['cancelled'] ) {
			return $record;
		}

		$slots                            = $record['slots'];
		$slots[ $slot_index ]['cancelled'] = $cancelled;

		$slots_json = self::encode_json( $slots );
		if ( null === $slots_json || strlen( $slots_json ) > self::MAX_SLOTS_BYTES ) {
			return self::error( 'iarf_cal_worship_series_slots_too_large', __( 'The series occurrence list is too large to store.', 'iarf-network' ), 400 );
		}

		$next_revision    = $expected_revision + 1;
		$table            = self::table();
		$wpdb->last_error = '';
		$updated          = $wpdb->update(
			$table,
			array(
				'slots_json' => $slots_json,
				'revision'   => $next_revision,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'recurrence_id' => $recurrence_id,
				'revision'      => $expected_revision,
			),
			array( '%s', '%d', '%s' ),
			array( '%s', '%d' )
		);

		if ( false === $updated ) {
			return self::error( 'iarf_cal_worship_series_update_failed', __( 'The series metadata could not be updated.', 'iarf-network' ), 503 );
		}

		if ( 1 !== (int) $updated ) {
			// The conditional update lost the race. Re-read to report the
			// current revision precisely; do not guess or retry silently.
			$fresh_row = self::read_row( $recurrence_id );
			if ( is_wp_error( $fresh_row ) ) {
				return $fresh_row;
			}
			if ( null === $fresh_row ) {
				return self::error( 'iarf_cal_worship_series_not_found', __( 'The managed series could not be found.', 'iarf-network' ), 404 );
			}
			$fresh = self::decode_row( $fresh_row );
			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
			if ( $fresh['revision'] !== $expected_revision ) {
				return self::revision_conflict_error( $fresh['revision'] );
			}
			return self::error( 'iarf_cal_worship_series_update_failed', __( 'The series metadata could not be updated.', 'iarf-network' ), 503 );
		}

		$stored = self::read_row( $recurrence_id );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		if ( null === $stored ) {
			return self::error( 'iarf_cal_worship_series_update_unverified', __( 'The updated series metadata could not be read back.', 'iarf-network' ), 503 );
		}

		$verified = self::decode_row( $stored );
		if ( is_wp_error( $verified ) ) {
			return self::error( 'iarf_cal_worship_series_update_unverified', __( 'The updated series metadata did not read back intact.', 'iarf-network' ), 503 );
		}
		if ( $verified['revision'] !== $next_revision || $cancelled !== $verified['slots'][ $slot_index ]['cancelled'] ) {
			return self::error( 'iarf_cal_worship_series_update_unverified', __( 'The updated series metadata did not read back intact.', 'iarf-network' ), 503 );
		}

		return $verified;
	}

	/**
	 * Apply one reviewed series revision under an optimistic revision check.
	 *
	 * The caller owns the transaction and the series (and publication) locks;
	 * this helper never starts, commits or rolls back, never authorises the
	 * change and never touches a native Calendar row. It only rewrites the
	 * metadata row it was asked to revise.
	 *
	 * The original canonical `schedule` is immutable: it is read back and
	 * compared, never replaced. The optional `latest_revision` wrapper records
	 * the replacement schedule and its local `effective_from` cutoff, and each
	 * revised or added slot records its expected UTC times.
	 *
	 * Non-destructive by construction: every existing slot must still be
	 * present with the same local date and event ID, an existing cancellation
	 * marker cannot be cleared and a slot with a stored planned pair keeps it
	 * when the submitted slot omits the pair. New slots must carry their
	 * expected times. The union stays within 100 slots and ten civil years of
	 * the original anchor.
	 *
	 * Only shape, types, bounds and consistency with the stored header are
	 * checked here. The recurrence planner owns rule semantics; the caller is
	 * responsible for submitting the reviewed slot list that planner produced.
	 *
	 * @param string              $recurrence_id        Series identity.
	 * @param int                 $expected_revision    Revision the caller read.
	 * @param array<string,mixed> $replacement_metadata Reviewed latest revision:
	 *                                                  `effective_from`, `rule`,
	 *                                                  `first_start_local`,
	 *                                                  `first_end_local` and `zone`.
	 * @param array<int,array<string,mixed>> $slots     Complete replacement slot list.
	 * @return array<string,mixed>|WP_Error Verified metadata or a stable error.
	 */
	public static function apply_revision( $recurrence_id, $expected_revision, $replacement_metadata, array $slots ) {
		global $wpdb;

		$recurrence_id = self::normalize_recurrence_id( $recurrence_id );
		if ( is_wp_error( $recurrence_id ) ) {
			return $recurrence_id;
		}

		$expected_revision = self::normalize_positive_int( $expected_revision );
		if ( is_wp_error( $expected_revision ) ) {
			return self::error( 'iarf_cal_worship_series_invalid_revision', __( 'The series revision is required.', 'iarf-network' ), 400 );
		}

		if ( ! self::is_available() ) {
			return self::schema_unavailable_error();
		}

		$transaction = self::require_caller_transaction();
		if ( is_wp_error( $transaction ) ) {
			return $transaction;
		}

		$row = self::read_row( $recurrence_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row ) {
			return self::error( 'iarf_cal_worship_series_not_found', __( 'The managed series could not be found.', 'iarf-network' ), 404 );
		}

		$record = self::decode_row( $row );
		if ( is_wp_error( $record ) ) {
			return $record;
		}

		if ( $record['revision'] !== $expected_revision ) {
			return self::revision_conflict_error( $record['revision'] );
		}

		$latest_revision = self::normalize_latest_revision( $replacement_metadata, $record['schedule'] );
		if ( is_wp_error( $latest_revision ) ) {
			return $latest_revision;
		}

		// Revisions move forward only: a later call may not reach back before
		// the stored replacement cutoff and silently rewrite its own history.
		if ( isset( $record['latest_revision'] ) && $latest_revision['effective_from'] < $record['latest_revision']['effective_from'] ) {
			return self::error(
				'iarf_cal_worship_series_revision_cutoff_invalid',
				__( 'A revision cannot start before the stored series revision.', 'iarf-network' ),
				400,
				array( 'effective_from' => $record['latest_revision']['effective_from'] )
			);
		}

		$normalized_slots = self::normalize_revision_slots( $slots, $record['slots'], $record['schedule'] );
		if ( is_wp_error( $normalized_slots ) ) {
			return $normalized_slots;
		}

		$schedule_document = array_merge( $record['schedule'], array( 'latest_revision' => $latest_revision ) );

		$schedule_json = self::encode_json( $schedule_document );
		if ( null === $schedule_json || strlen( $schedule_json ) > self::MAX_SCHEDULE_BYTES ) {
			return self::error( 'iarf_cal_worship_series_schedule_too_large', __( 'The series schedule is too large to store.', 'iarf-network' ), 400 );
		}

		$slots_json = self::encode_json( $normalized_slots );
		if ( null === $slots_json || strlen( $slots_json ) > self::MAX_SLOTS_BYTES ) {
			return self::error( 'iarf_cal_worship_series_slots_too_large', __( 'The series occurrence list is too large to store.', 'iarf-network' ), 400 );
		}

		$next_revision    = $expected_revision + 1;
		$table            = self::table();
		$wpdb->last_error = '';
		$updated          = $wpdb->update(
			$table,
			array(
				'schedule_json' => $schedule_json,
				'slots_json'    => $slots_json,
				'revision'      => $next_revision,
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'recurrence_id' => $recurrence_id,
				'revision'      => $expected_revision,
			),
			array( '%s', '%s', '%d', '%s' ),
			array( '%s', '%d' )
		);

		if ( false === $updated ) {
			return self::error( 'iarf_cal_worship_series_update_failed', __( 'The series metadata could not be updated.', 'iarf-network' ), 503 );
		}

		if ( 1 !== (int) $updated ) {
			// The conditional update lost the race. Report the current revision
			// precisely; never retry or guess.
			$fresh_row = self::read_row( $recurrence_id );
			if ( is_wp_error( $fresh_row ) ) {
				return $fresh_row;
			}
			if ( null === $fresh_row ) {
				return self::error( 'iarf_cal_worship_series_not_found', __( 'The managed series could not be found.', 'iarf-network' ), 404 );
			}
			$fresh = self::decode_row( $fresh_row );
			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
			if ( $fresh['revision'] !== $expected_revision ) {
				return self::revision_conflict_error( $fresh['revision'] );
			}
			return self::error( 'iarf_cal_worship_series_update_failed', __( 'The series metadata could not be updated.', 'iarf-network' ), 503 );
		}

		$stored = self::read_row( $recurrence_id );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		if ( null === $stored ) {
			return self::error( 'iarf_cal_worship_series_update_unverified', __( 'The updated series metadata could not be read back.', 'iarf-network' ), 503 );
		}

		$verified = self::decode_row( $stored );
		if ( is_wp_error( $verified ) ) {
			return self::error( 'iarf_cal_worship_series_update_unverified', __( 'The updated series metadata did not read back intact.', 'iarf-network' ), 503 );
		}
		if (
			$verified['revision'] !== $next_revision
			|| $verified['schedule'] !== $record['schedule']
			|| ! isset( $verified['latest_revision'] )
			|| $verified['latest_revision'] !== $latest_revision
			|| $verified['slots'] !== $normalized_slots
		) {
			return self::error( 'iarf_cal_worship_series_update_unverified', __( 'The updated series metadata did not read back intact.', 'iarf-network' ), 503 );
		}

		return $verified;
	}

	/**
	 * Validate one recurrence identity.
	 *
	 * Lower-case alphanumerics and hyphens, at most 36 characters. This covers
	 * the existing `rec-` plus 32-character digest and leaves no room for
	 * whitespace, quotes or arbitrary content.
	 *
	 * @param mixed $recurrence_id Raw identity.
	 * @return string|WP_Error
	 */
	private static function normalize_recurrence_id( $recurrence_id ) {
		if ( ! is_string( $recurrence_id ) ) {
			return self::error( 'iarf_cal_worship_series_invalid_recurrence_id', __( 'The series identity is not valid.', 'iarf-network' ), 400 );
		}
		$recurrence_id = trim( $recurrence_id );
		if ( '' === $recurrence_id || strlen( $recurrence_id ) > self::MAX_RECURRENCE_ID_LENGTH || ! preg_match( '/^[a-z0-9][a-z0-9-]*$/D', $recurrence_id ) ) {
			return self::error( 'iarf_cal_worship_series_invalid_recurrence_id', __( 'The series identity is not valid.', 'iarf-network' ), 400 );
		}
		return $recurrence_id;
	}

	/**
	 * Validate and rebuild the schedule wrapper in canonical key order.
	 *
	 * Only shape, types, allowed keys and bounds are checked here. The
	 * recurrence planner remains the sole owner of rule semantics.
	 *
	 * @param array<mixed> $schedule Raw schedule.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function normalize_schedule( array $schedule ) {
		if ( array() === $schedule || array_is_list( $schedule ) ) {
			return self::invalid_schedule_error();
		}
		foreach ( array_keys( $schedule ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::SCHEDULE_KEYS, true ) ) {
				return self::invalid_schedule_error();
			}
		}
		foreach ( self::SCHEDULE_KEYS as $required ) {
			if ( ! array_key_exists( $required, $schedule ) ) {
				return self::invalid_schedule_error();
			}
		}

		$rule = self::normalize_rule( $schedule['rule'] );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}

		$first_start = $schedule['first_start_local'];
		$first_end   = $schedule['first_end_local'];
		if ( ! self::is_local_date_time( $first_start ) || ! self::is_local_date_time( $first_end ) ) {
			return self::invalid_schedule_error();
		}

		$zone = $schedule['zone'];
		if ( ! self::is_time_zone( $zone ) ) {
			return self::invalid_schedule_error();
		}

		return array(
			'rule'              => $rule,
			'first_start_local' => $first_start,
			'first_end_local'   => $first_end,
			'zone'              => $zone,
		);
	}

	/**
	 * Validate the optional latest-revision wrapper against the original header.
	 *
	 * The replacement keeps the series zone, starts on or after its own
	 * `effective_from` cutoff and stays within ten civil years of the original
	 * anchor. Only the closed five-key wrapper is accepted; event data is never
	 * part of it.
	 *
	 * @param mixed               $raw               Raw latest revision.
	 * @param array<string,mixed> $original_schedule Immutable header schedule.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function normalize_latest_revision( $raw, array $original_schedule ) {
		if ( ! is_array( $raw ) || array() === $raw || array_is_list( $raw ) ) {
			return self::invalid_revision_metadata_error();
		}
		foreach ( array_keys( $raw ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::LATEST_REVISION_KEYS, true ) ) {
				return self::invalid_revision_metadata_error();
			}
		}
		foreach ( self::LATEST_REVISION_KEYS as $required ) {
			if ( ! array_key_exists( $required, $raw ) ) {
				return self::invalid_revision_metadata_error();
			}
		}

		$effective_from = $raw['effective_from'];
		if ( ! self::is_local_date( $effective_from ) ) {
			return self::invalid_revision_metadata_error();
		}

		$rule = self::normalize_rule( $raw['rule'] );
		if ( is_wp_error( $rule ) ) {
			return self::invalid_revision_metadata_error();
		}

		$first_start = $raw['first_start_local'];
		$first_end   = $raw['first_end_local'];
		if ( ! self::is_local_date_time( $first_start ) || ! self::is_local_date_time( $first_end ) ) {
			return self::invalid_revision_metadata_error();
		}
		if ( strcmp( (string) $first_end, (string) $first_start ) <= 0 ) {
			return self::invalid_revision_metadata_error();
		}

		$zone = $raw['zone'];
		if ( ! self::is_time_zone( $zone ) ) {
			return self::invalid_revision_metadata_error();
		}
		if ( $zone !== $original_schedule['zone'] ) {
			return self::error( 'iarf_cal_worship_series_revision_zone_mismatch', __( 'A revision must keep the original series time zone.', 'iarf-network' ), 400 );
		}

		$first_date = substr( (string) $first_start, 0, 10 );
		if ( $first_date < $effective_from ) {
			return self::error(
				'iarf_cal_worship_series_revision_cutoff_invalid',
				__( 'A revision must start on or after its effective date.', 'iarf-network' ),
				400,
				array(
					'effective_from' => $effective_from,
					'first_date'      => $first_date,
				)
			);
		}

		$anchor_date = substr( (string) $original_schedule['first_start_local'], 0, 10 );
		if ( $first_date > self::horizon_date( $anchor_date ) ) {
			return self::error(
				'iarf_cal_worship_series_revision_cap_horizon',
				__( 'The series cannot reach more than ten years after its first date.', 'iarf-network' ),
				409,
				array(
					'anchor_date'  => $anchor_date,
					'horizon_date' => self::horizon_date( $anchor_date ),
				)
			);
		}

		return array(
			'effective_from'    => $effective_from,
			'rule'              => $rule,
			'first_start_local' => $first_start,
			'first_end_local'   => $first_end,
			'zone'              => $zone,
		);
	}

	/**
	 * Invalid optional latest-revision wrapper.
	 *
	 * @return WP_Error
	 */
	private static function invalid_revision_metadata_error() {
		return self::error( 'iarf_cal_worship_series_invalid_revision_metadata', __( 'The series revision is not valid.', 'iarf-network' ), 400 );
	}

	/**
	 * Validate the stored canonical rule's shape without re-running it.
	 *
	 * @param mixed $rule Raw rule.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function normalize_rule( $rule ) {
		if ( ! is_array( $rule ) || array() === $rule || array_is_list( $rule ) ) {
			return self::invalid_schedule_error();
		}
		foreach ( array_keys( $rule ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::RULE_KEYS, true ) ) {
				return self::invalid_schedule_error();
			}
		}
		if ( ! isset( $rule['freq'] ) || ! is_string( $rule['freq'] ) || ! in_array( $rule['freq'], array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
			return self::invalid_schedule_error();
		}

		if ( array_key_exists( 'interval', $rule ) && ( ! is_int( $rule['interval'] ) || $rule['interval'] < 1 || $rule['interval'] > 366 ) ) {
			return self::invalid_schedule_error();
		}
		if ( array_key_exists( 'byweekday', $rule ) && ! self::is_int_list( $rule['byweekday'], 1, 7, 7 ) ) {
			return self::invalid_schedule_error();
		}
		if ( array_key_exists( 'bymonthday', $rule ) && ! self::is_int_list( $rule['bymonthday'], 1, 31, 31 ) ) {
			return self::invalid_schedule_error();
		}
		if ( array_key_exists( 'season_months', $rule ) && ! self::is_int_list( $rule['season_months'], 1, 12, 12 ) ) {
			return self::invalid_schedule_error();
		}
		if ( array_key_exists( 'byordinal', $rule ) && ! self::is_ordinal_list( $rule['byordinal'] ) ) {
			return self::invalid_schedule_error();
		}
		if ( array_key_exists( 'exclude_dates', $rule ) && ! self::is_date_list( $rule['exclude_dates'] ) ) {
			return self::invalid_schedule_error();
		}
		if ( array_key_exists( 'count', $rule ) && ( ! is_int( $rule['count'] ) || $rule['count'] < 1 || $rule['count'] > self::MAX_SLOTS ) ) {
			return self::invalid_schedule_error();
		}
		if ( array_key_exists( 'until', $rule ) && ! self::is_local_date( $rule['until'] ) ) {
			return self::invalid_schedule_error();
		}

		return $rule;
	}

	/**
	 * Validate and rebuild the ordered slot list.
	 *
	 * @param array<mixed> $slots              Raw slots.
	 * @param string       $first_start_local  Canonical series start.
	 * @param bool         $allow_planned      Whether an optional planned-time pair is accepted.
	 * @param DateTimeZone|null $zone          Header zone, required with $allow_planned.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private static function normalize_slots( array $slots, $first_start_local, $allow_planned = false, $zone = null ) {
		if ( array() === $slots || count( $slots ) > self::MAX_SLOTS || ! array_is_list( $slots ) ) {
			return self::invalid_slots_error();
		}
		if ( $allow_planned && ! $zone instanceof DateTimeZone ) {
			return self::invalid_slots_error();
		}

		$normalized = array();
		$event_ids  = array();
		$previous   = '';

		foreach ( $slots as $slot ) {
			if ( ! is_array( $slot ) || array_is_list( $slot ) ) {
				return self::invalid_slots_error();
			}

			$keys = array_keys( $slot );
			$has_pair = array_key_exists( 'planned_start_utc', $slot ) || array_key_exists( 'planned_end_utc', $slot );
			if ( $allow_planned && $has_pair ) {
				if ( self::PLANNED_SLOT_KEYS !== $keys ) {
					return self::invalid_slots_error();
				}
			} else {
				// The base form stays exactly three keys: an unmodified slot
				// must decode and re-encode byte-identically.
				if ( self::SLOT_KEYS !== $keys ) {
					return self::invalid_slots_error();
				}
			}

			$date      = $slot['local_date'];
			$event_id  = $slot['event_id'];
			$cancelled = $slot['cancelled'];
			if ( ! self::is_local_date( $date ) || ! is_int( $event_id ) || $event_id < 1 || ! is_bool( $cancelled ) ) {
				return self::invalid_slots_error();
			}

			// Strictly ascending unique civil dates keep the list a stable
			// identity fence, not an unordered bag of arbitrary dates.
			if ( '' !== $previous && strcmp( $previous, $date ) >= 0 ) {
				return self::invalid_slots_error();
			}
			if ( isset( $event_ids[ $event_id ] ) ) {
				return self::invalid_slots_error();
			}

			$normalized_slot = array(
				'local_date' => $date,
				'event_id'   => $event_id,
				'cancelled'  => $cancelled,
			);

			if ( $has_pair ) {
				$pair = self::normalize_planned_pair( $slot['planned_start_utc'], $slot['planned_end_utc'], $date, $zone );
				if ( is_wp_error( $pair ) ) {
					return $pair;
				}
				$normalized_slot['planned_start_utc'] = $pair['planned_start_utc'];
				$normalized_slot['planned_end_utc']   = $pair['planned_end_utc'];
			}

			$event_ids[ $event_id ] = true;
			$previous               = $date;
			$normalized[]           = $normalized_slot;
		}

		if ( substr( (string) $first_start_local, 0, 10 ) !== $normalized[0]['local_date'] ) {
			return self::invalid_slots_error();
		}

		return $normalized;
	}

	/**
	 * Validate one optional expected planned-time pair.
	 *
	 * Both values are strict canonical UTC timestamps, the end is later than
	 * the start, and the start maps to the slot's local date in the header
	 * zone. The pair is an expectation, never a native row read.
	 *
	 * @param mixed        $start      Raw planned start.
	 * @param mixed        $end        Raw planned end.
	 * @param string       $local_date Slot local date.
	 * @param DateTimeZone $zone       Header zone.
	 * @return array{planned_start_utc:string,planned_end_utc:string}|WP_Error
	 */
	private static function normalize_planned_pair( $start, $end, $local_date, DateTimeZone $zone ) {
		if ( ! self::is_local_date_time( $start ) || ! self::is_local_date_time( $end ) ) {
			return self::invalid_slots_error();
		}
		if ( strcmp( (string) $end, (string) $start ) <= 0 ) {
			return self::invalid_slots_error();
		}

		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $start, new DateTimeZone( 'UTC' ) );
		if ( false === $parsed ) {
			return self::invalid_slots_error();
		}
		if ( $parsed->setTimezone( $zone )->format( 'Y-m-d' ) !== $local_date ) {
			return self::invalid_slots_error();
		}

		return array(
			'planned_start_utc' => (string) $start,
			'planned_end_utc'   => (string) $end,
		);
	}

	/**
	 * Validate the submitted replacement list against the stored slots.
	 *
	 * Existing slots keep their identity, date and cancellation state; their
	 * stored planned pair survives when the submission omits one. New slots
	 * must be active and carry their own expected times.
	 *
	 * @param array<mixed>                   $slots            Submitted slots.
	 * @param array<int,array<string,mixed>> $existing_slots   Stored slots.
	 * @param array<string,mixed>            $original_schedule Immutable header schedule.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private static function normalize_revision_slots( array $slots, array $existing_slots, array $original_schedule ) {
		$zone = new DateTimeZone( (string) $original_schedule['zone'] );

		$normalized = self::normalize_slots( $slots, (string) $original_schedule['first_start_local'], true, $zone );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		$existing_by_id = array();
		foreach ( $existing_slots as $existing_slot ) {
			$existing_by_id[ (int) $existing_slot['event_id'] ] = $existing_slot;
		}

		$merged = array();
		foreach ( $normalized as $slot ) {
			$event_id = (int) $slot['event_id'];
			if ( ! isset( $existing_by_id[ $event_id ] ) ) {
				if ( ! isset( $slot['planned_start_utc'], $slot['planned_end_utc'] ) ) {
					return self::error(
						'iarf_cal_worship_series_revision_planned_time_required',
						__( 'A new occurrence must carry its expected start and end times.', 'iarf-network' ),
						400,
						array( 'local_date' => $slot['local_date'] )
					);
				}
				if ( true === $slot['cancelled'] ) {
					return self::error(
						'iarf_cal_worship_series_revision_new_slot_cancelled',
						__( 'A new occurrence cannot be added as cancelled.', 'iarf-network' ),
						400,
						array( 'local_date' => $slot['local_date'] )
					);
				}
				$merged[] = $slot;
				continue;
			}

			$existing = $existing_by_id[ $event_id ];
			if ( $existing['local_date'] !== $slot['local_date'] ) {
				return self::error(
					'iarf_cal_worship_series_revision_slot_changed',
					__( 'An existing occurrence cannot change its local date.', 'iarf-network' ),
					409,
					array(
						'event_id'    => $event_id,
						'local_date'  => $existing['local_date'],
					)
				);
			}
			if ( true === $existing['cancelled'] && false === $slot['cancelled'] ) {
				return self::error(
					'iarf_cal_worship_series_revision_uncancel_unsupported',
					__( 'A revision cannot restore a cancelled occurrence.', 'iarf-network' ),
					409,
					array( 'event_id' => $event_id )
				);
			}

			if ( ! isset( $slot['planned_start_utc'], $slot['planned_end_utc'] ) && isset( $existing['planned_start_utc'], $existing['planned_end_utc'] ) ) {
				$slot['planned_start_utc'] = $existing['planned_start_utc'];
				$slot['planned_end_utc']   = $existing['planned_end_utc'];
			}

			$merged[] = $slot;
		}

		$submitted_ids = array();
		foreach ( $normalized as $slot ) {
			$submitted_ids[ (int) $slot['event_id'] ] = true;
		}
		foreach ( $existing_by_id as $event_id => $existing ) {
			if ( ! isset( $submitted_ids[ $event_id ] ) ) {
				return self::error(
					'iarf_cal_worship_series_revision_slot_removed',
					__( 'A revision cannot remove an existing occurrence.', 'iarf-network' ),
					409,
					array(
						'event_id'   => $event_id,
						'local_date' => $existing['local_date'],
					)
				);
			}
		}

		$anchor_date = substr( (string) $original_schedule['first_start_local'], 0, 10 );
		$last_date   = (string) $merged[ count( $merged ) - 1 ]['local_date'];
		if ( $last_date > self::horizon_date( $anchor_date ) ) {
			return self::error(
				'iarf_cal_worship_series_revision_cap_horizon',
				__( 'The series cannot reach more than ten years after its first date.', 'iarf-network' ),
				409,
				array(
					'anchor_date'  => $anchor_date,
					'horizon_date' => self::horizon_date( $anchor_date ),
				)
			);
		}

		return $merged;
	}

	/**
	 * Inclusive last date of the ten-civil-year series horizon.
	 *
	 * @param string $anchor_date Original first local date.
	 * @return string `Y-m-d`
	 */
	private static function horizon_date( $anchor_date ) {
		$year     = (int) substr( (string) $anchor_date, 0, 4 ) + self::HORIZON_YEARS;
		$month    = (int) substr( (string) $anchor_date, 5, 2 );
		$day      = (int) substr( (string) $anchor_date, 8, 2 );
		$first    = new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new DateTimeZone( 'UTC' ) );
		$last_day = (int) $first->format( 't' );

		return sprintf( '%04d-%02d-%02d', $year, $month, min( $day, $last_day ) );
	}

	/**
	 * Validate a non-empty, bounded list of whole numbers.
	 *
	 * @param mixed $value     Raw list.
	 * @param int   $min       Smallest allowed value.
	 * @param int   $max       Largest allowed value.
	 * @param int   $max_items Maximum item count.
	 * @return bool
	 */
	private static function is_int_list( $value, $min, $max, $max_items ) {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() === $value || count( $value ) > $max_items ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! is_int( $item ) || $item < $min || $item > $max ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate the monthly weekday/ordinal list shape.
	 *
	 * @param mixed $value Raw list.
	 * @return bool
	 */
	private static function is_ordinal_list( $value ) {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() === $value || count( $value ) > 35 ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! is_array( $item ) || 2 !== count( $item ) || ! isset( $item['weekday'], $item['ordinal'] ) ) {
				return false;
			}
			if ( ! is_int( $item['weekday'] ) || $item['weekday'] < 1 || $item['weekday'] > 7 ) {
				return false;
			}
			if ( ! is_int( $item['ordinal'] ) || ! in_array( $item['ordinal'], array( 1, 2, 3, 4, 5, -1 ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate a bounded list of local calendar dates.
	 *
	 * @param mixed $value Raw list.
	 * @return bool
	 */
	private static function is_date_list( $value ) {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_SLOTS ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! self::is_local_date( $item ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a value is a real `YYYY-MM-DD` civil date.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function is_local_date( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $matches ) ) {
			return false;
		}
		return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] );
	}

	/**
	 * Whether a value is a real canonical local date and time.
	 *
	 * Stored times use the planner's canonical `YYYY-MM-DD HH:MM:SS` form, with
	 * no offset and no `T` separator.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function is_local_date_time( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $matches ) ) {
			return false;
		}
		return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] )
			&& (int) $matches[4] <= 23
			&& (int) $matches[5] <= 59
			&& (int) $matches[6] <= 59;
	}

	/**
	 * Whether a value is a bounded IANA time-zone identifier.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function is_time_zone( $value ) {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > self::MAX_ZONE_LENGTH ) {
			return false;
		}
		if ( ! preg_match( '/^[A-Za-z][A-Za-z0-9_+\-]*(?:\/[A-Za-z0-9_+\-]+)*$/D', $value ) ) {
			return false;
		}
		try {
			new DateTimeZone( $value );
		} catch ( Throwable $error ) {
			return false;
		}
		return true;
	}

	/**
	 * Normalize a positive integer identity.
	 *
	 * @param mixed $value Raw value.
	 * @return int|WP_Error
	 */
	private static function normalize_positive_int( $value ) {
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			$value = (int) $value;
		}
		if ( ! is_int( $value ) || $value < 1 ) {
			return self::error( 'iarf_cal_worship_series_invalid_integer', __( 'A positive whole number is required.', 'iarf-network' ), 400 );
		}
		return $value;
	}

	/**
	 * Read the most recent database diagnostic without assuming a clean value.
	 *
	 * The value changes with every query on the connection, so two calls around
	 * a query can differ.
	 *
	 * @phpstan-impure
	 * @param object $database WordPress database connection.
	 * @return string
	 */
	private static function database_diagnostic( $database ) {
		$error = isset( $database->last_error ) ? $database->last_error : '';
		return is_string( $error ) ? $error : '';
	}

	/**
	 * Read one raw row with a checked diagnostic.
	 *
	 * @param string $recurrence_id Series identity.
	 * @return array<string,mixed>|null|WP_Error
	 */
	private static function read_row( $recurrence_id ) {
		global $wpdb;

		$wpdb->last_error = '';
		try {
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT recurrence_id, schedule_json, slots_json, revision, created_at, updated_at FROM %i WHERE recurrence_id = %s', self::table(), $recurrence_id ),
				ARRAY_A
			);
		} catch ( Throwable $error ) {
			return self::error( 'iarf_cal_worship_series_read_failed', __( 'The series metadata could not be read.', 'iarf-network' ), 503 );
		}

		$diagnostic = self::database_diagnostic( $wpdb );
		if ( '' !== $diagnostic ) {
			return self::error( 'iarf_cal_worship_series_read_failed', __( 'The series metadata could not be read.', 'iarf-network' ), 503 );
		}
		if ( ! is_array( $row ) || array() === $row ) {
			return null;
		}
		return $row;
	}

	/**
	 * Decode and fully validate one stored row.
	 *
	 * The optional `latest_revision` key is present only when the stored
	 * schedule document carries one, so an unmodified original record decodes
	 * to exactly the same shape it always did.
	 *
	 * @param array<string,mixed> $row Raw row.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function decode_row( array $row ) {
		$recurrence_id = self::normalize_recurrence_id( $row['recurrence_id'] ?? null );
		if ( is_wp_error( $recurrence_id ) ) {
			return self::malformed_storage_error( $recurrence_id->get_error_code() );
		}

		$schedule_raw = self::decode_json( $row['schedule_json'] ?? null );
		if ( null === $schedule_raw ) {
			return self::malformed_storage_error( 'schedule_json' );
		}
		$schedule_document = self::decode_schedule_document( $schedule_raw );
		if ( is_wp_error( $schedule_document ) ) {
			return self::malformed_storage_error( $schedule_document->get_error_code() );
		}
		$schedule = $schedule_document['schedule'];

		$slots_raw = self::decode_json( $row['slots_json'] ?? null );
		if ( null === $slots_raw ) {
			return self::malformed_storage_error( 'slots_json' );
		}
		$slots = self::normalize_slots( $slots_raw, (string) $schedule['first_start_local'], true, new DateTimeZone( (string) $schedule['zone'] ) );
		if ( is_wp_error( $slots ) ) {
			return self::malformed_storage_error( $slots->get_error_code() );
		}

		$revision_raw = $row['revision'] ?? null;
		$revision     = is_scalar( $revision_raw ) ? (int) $revision_raw : 0;
		if ( $revision < 1 || (string) $revision !== trim( (string) $revision_raw ) ) {
			return self::malformed_storage_error( 'revision' );
		}

		$created_at = $row['created_at'] ?? null;
		$updated_at = $row['updated_at'] ?? null;
		if ( ! self::is_local_date_time( $created_at ) || ! self::is_local_date_time( $updated_at ) ) {
			return self::malformed_storage_error( 'timestamps' );
		}

		$record = array(
			'recurrence_id' => $recurrence_id,
			'schedule'      => $schedule,
			'slots'         => $slots,
			'revision'      => $revision,
			'created_at'    => $created_at,
			'updated_at'    => $updated_at,
		);
		if ( isset( $schedule_document['latest_revision'] ) ) {
			$record['latest_revision'] = $schedule_document['latest_revision'];
		}

		return $record;
	}

	/**
	 * Decode the schedule column into the immutable original and its revision.
	 *
	 * Only the closed `latest_revision` key is accepted beside the original
	 * four-key wrapper. Unknown keys are refused so an unsupported future shape
	 * is never silently reinterpreted.
	 *
	 * @param array<mixed> $document Raw decoded schedule column.
	 * @return array{schedule:array<string,mixed>,latest_revision?:array<string,mixed>}|WP_Error
	 */
	private static function decode_schedule_document( array $document ) {
		$has_latest = array_key_exists( 'latest_revision', $document );
		$latest_raw = null;
		if ( $has_latest ) {
			$latest_raw = $document['latest_revision'];
			unset( $document['latest_revision'] );
		}

		$schedule = self::normalize_schedule( $document );
		if ( is_wp_error( $schedule ) ) {
			return $schedule;
		}
		if ( ! $has_latest ) {
			return array( 'schedule' => $schedule );
		}

		$latest_revision = self::normalize_latest_revision( $latest_raw, $schedule );
		if ( is_wp_error( $latest_revision ) ) {
			return $latest_revision;
		}

		return array(
			'schedule'        => $schedule,
			'latest_revision' => $latest_revision,
		);
	}

	/**
	 * Decode one JSON column. A scalar or invalid document is rejected.
	 *
	 * @param mixed $value Raw column value.
	 * @return array<mixed>|null
	 */
	private static function decode_json( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}
		$decoded = json_decode( $value, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return null;
		}
		return $decoded;
	}

	/**
	 * Encode one JSON column.
	 *
	 * @param mixed $value Value to encode.
	 * @return string|null
	 */
	private static function encode_json( $value ) {
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $value ) : json_encode( $value );
		return is_string( $json ) ? $json : null;
	}

	/**
	 * Observe the caller's transaction state without ever starting one.
	 *
	 * Returns true for active, false for idle and null when the state cannot be
	 * proven. The shared control class is loaded only when needed; a missing
	 * class is reported as unknown rather than assumed idle.
	 *
	 * @return bool|null
	 */
	private static function caller_transaction_state() {
		global $wpdb;

		if ( ! class_exists( 'IARF_Database_Transaction_Control' ) ) {
			$path = dirname( __DIR__, 4 ) . '/class-database-transaction-control.php';
			if ( is_file( $path ) ) {
				require_once $path;
			}
		}
		if ( ! class_exists( 'IARF_Database_Transaction_Control' ) ) {
			return null;
		}

		try {
			$control = new IARF_Database_Transaction_Control( $wpdb );
			return $control->transaction_state();
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Require an active caller-owned transaction. Never starts or commits one.
	 *
	 * @return true|WP_Error
	 */
	private static function require_caller_transaction() {
		if ( true === self::caller_transaction_state() ) {
			return true;
		}
		return self::error(
			'iarf_cal_worship_series_transaction_required',
			__( 'The series metadata can only be changed inside the caller’s transaction.', 'iarf-network' ),
			503
		);
	}

	/**
	 * Missing or uninstalled schema.
	 *
	 * @return WP_Error
	 */
	private static function schema_unavailable_error() {
		return self::error( 'iarf_cal_worship_series_schema_unavailable', __( 'The managed series store is not available.', 'iarf-network' ), 503 );
	}

	/**
	 * Invalid schedule wrapper, rule shape or zone.
	 *
	 * @return WP_Error
	 */
	private static function invalid_schedule_error() {
		return self::error( 'iarf_cal_worship_series_invalid_schedule', __( 'The series schedule is not valid.', 'iarf-network' ), 400 );
	}

	/**
	 * Invalid slot list.
	 *
	 * @return WP_Error
	 */
	private static function invalid_slots_error() {
		return self::error( 'iarf_cal_worship_series_invalid_slots', __( 'The series occurrence list is not valid.', 'iarf-network' ), 400 );
	}

	/**
	 * Stored data that cannot be trusted.
	 *
	 * @param string $reason Internal reason code, never raw content.
	 * @return WP_Error
	 */
	private static function malformed_storage_error( $reason ) {
		return self::error(
			'iarf_cal_worship_series_malformed_storage',
			__( 'The stored series metadata is malformed.', 'iarf-network' ),
			500,
			array( 'reason' => (string) $reason )
		);
	}

	/**
	 * Optimistic revision mismatch.
	 *
	 * @param int $current_revision Revision actually stored.
	 * @return WP_Error
	 */
	private static function revision_conflict_error( $current_revision ) {
		return self::error(
			'iarf_cal_worship_series_revision_conflict',
			__( 'The series metadata changed; read it again before retrying.', 'iarf-network' ),
			409,
			array( 'current_revision' => (int) $current_revision )
		);
	}

	/**
	 * One stable WP_Error with an HTTP status hint.
	 *
	 * @param string              $code    Stable error code.
	 * @param string              $message Human-readable message.
	 * @param int                 $status  HTTP status hint.
	 * @param array<string,mixed> $data    Extra error data.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status, array $data = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => (int) $status ), $data ) );
	}
}
