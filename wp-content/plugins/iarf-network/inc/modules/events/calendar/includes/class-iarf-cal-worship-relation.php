<?php
/**
 * Network-owned relationship between Calendar events and worship source offerings.
 *
 * The row is a relation, never a second date store. It records the stable event
 * ID, the worship source entity that owns the offering (the community), the existing source
 * offering string, and an optional per-occurrence language override. A NULL
 * language list means "inherit the source offering"; an empty stored value means
 * "explicitly unknown". Both are distinct from a non-empty override list.
 *
 * Relation rows can roll back with their caller's transaction, but a cache
 * version bump or an action cannot. A bounded caller that owns a transaction
 * may open a deferred-effect scope so those two side effects run only after a
 * confirmed commit. Callers that do not open a scope keep the synchronous
 * behaviour. The scope is explicit and caller-owned: this class never starts,
 * commits or detects a transaction for it.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class IARF_Cal_Worship_Relation {

	const SCHEMA_VERSION   = '1';
	const SCHEMA_OPTION    = 'iarf_cal_worship_schema_version';
	const RETRY_TRANSIENT  = 'iarf_cal_worship_schema_retry';
	const MAX_LINKS        = 20;
	const MAX_LANGUAGES    = 10;

	/**
	 * Bound on events whose post-commit effects one scope may hold.
	 *
	 * A linked series materialises at most 100 dated occurrences, so a valid
	 * atomic create fits. Anything larger fails closed before the write rather
	 * than growing an unbounded queue.
	 */
	const MAX_DEFERRED_EVENTS = 100;

	/**
	 * Whether a caller currently owns a deferred-effect scope.
	 *
	 * @var bool
	 */
	private static $defer_relation_effects = false;

	/**
	 * Queued link effects, keyed by event ID so a repeated write coalesces.
	 *
	 * @var array<int,array{event_id:int,links:array<int,array<string,mixed>>}>
	 */
	private static $deferred_relation_effects = array();

	/**
	 * Fully-prefixed relationship table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'iarf_cal_worship_links';
	}

	/**
	 * Whether the verified relation schema version is installed.
	 *
	 * A missing option means the migration has not completed successfully, so
	 * worship-dependent reads and writes must fail closed rather than silently
	 * serving an incomplete relation store.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return self::SCHEMA_VERSION === (string) get_option( self::SCHEMA_OPTION, '' );
	}

	/**
	 * Create or update the relation table. The schema option is marked only
	 * after the table, required columns and both indexes are observed.
	 *
	 * @return bool
	 */
	public static function install_schema() {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_charset_collate' ) || ! defined( 'ABSPATH' ) ) {
			return false;
		}

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) NOT NULL,
			entity_id bigint(20) NOT NULL,
			offering_id varchar(64) NOT NULL,
			language_codes varchar(64) DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY event_entity_offering (event_id, entity_id, offering_id),
			KEY entity_offering (entity_id, offering_id, event_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		if ( ! self::schema_is_complete() ) {
			/** @internal Trace of a failed install of the Network's own relation table. */
			do_action( 'iarf_cal_worship_schema_incomplete', $table, (string) ( $wpdb->last_error ?? '' ) );
			return false;
		}

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
		return true;
	}

	/**
	 * Observe the actual table, required columns and both lookup indexes.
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

		$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		if ( ! is_array( $columns ) || ! is_array( $indexes ) ) {
			return false;
		}

		$complete = self::schema_specification_is_complete( $columns, $indexes );
		/** @internal Seam over the check of the Network's own relation table. */
		return (bool) apply_filters( 'iarf_cal_worship_schema_complete', $complete, $table );
	}

	/**
	 * Pure schema specification check shared with the failure-path test.
	 *
	 * @param array<int,array<string,mixed>> $columns SHOW COLUMNS rows.
	 * @param array<int,array<string,mixed>> $indexes SHOW INDEX rows.
	 * @return bool
	 */
	public static function schema_specification_is_complete( $columns, $indexes ) {

		$column_names = array();
		foreach ( $columns as $column ) {
			$name = strtolower( (string) ( $column['Field'] ?? '' ) );
			if ( '' !== $name ) {
				$column_names[ $name ] = true;
			}
		}
		foreach ( array( 'id', 'event_id', 'entity_id', 'offering_id', 'language_codes' ) as $required_column ) {
			if ( ! isset( $column_names[ $required_column ] ) ) {
				return false;
			}
		}

		$by_name = array();
		foreach ( $indexes as $index ) {
			$name = (string) ( $index['Key_name'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$position = (int) ( $index['Seq_in_index'] ?? 0 );
			$by_name[ $name ][ $position ] = strtolower( (string) ( $index['Column_name'] ?? '' ) );
			$by_name[ $name ]['unique']   = ! (int) ( $index['Non_unique'] ?? 1 );
		}

		$matches = static function ( $name, array $expected, $unique ) use ( $by_name ) {
			if ( ! isset( $by_name[ $name ] ) ) {
				return false;
			}
			$index = $by_name[ $name ];
			$is_unique = ! empty( $index['unique'] );
			unset( $index['unique'] );
			ksort( $index );
			return $is_unique === (bool) $unique && array_values( $index ) === $expected;
		};

		return $matches( 'PRIMARY', array( 'id' ), true )
			&& $matches( 'event_entity_offering', array( 'event_id', 'entity_id', 'offering_id' ), true )
			&& $matches( 'entity_offering', array( 'entity_id', 'offering_id', 'event_id' ), false );
	}

	/**
	 * Install once per schema version on Network-owned Calendar requests.
	 *
	 * A failed verification leaves the version unmarked and is retried after a
	 * short backoff instead of running dbDelta on every query.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( ! defined( 'IARF_CAL_NETWORK_MODULE' ) || ! IARF_CAL_NETWORK_MODULE ) {
			return;
		}
		if ( self::is_available() ) {
			return;
		}
		if ( ! class_exists( 'IARF_Cal_Worship_Catalogue' ) || ! IARF_Cal_Worship_Catalogue::available() ) {
			// Nothing supplies the worship catalogue, so no worship table is created.
			return;
		}
		if ( get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}

		if ( self::install_schema() ) {
			delete_transient( self::RETRY_TRANSIENT );
			return;
		}

		$ttl = defined( 'MINUTE_IN_SECONDS' ) ? 5 * MINUTE_IN_SECONDS : 300;
		set_transient( self::RETRY_TRANSIENT, 1, $ttl );
	}

	/**
	 * Register the bounded schema migration hook.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 2 );
	}

	/**
	 * Encode a typed occurrence language list for storage.
	 *
	 * NULL preserves inheritance; an empty array is explicitly unknown.
	 *
	 * @param array|null $languages Normalized lower-case language codes.
	 * @return string|null
	 */
	public static function encode_languages( $languages ) {
		if ( null === $languages ) {
			return null;
		}
		return implode( ',', array_values( array_unique( $languages ) ) );
	}

	/**
	 * Decode a stored language list, preserving the three distinct states.
	 *
	 * @param string|null $codes Stored canonical list.
	 * @return array|null
	 */
	public static function decode_languages( $codes ) {
		if ( null === $codes ) {
			return null;
		}
		if ( '' === (string) $codes ) {
			return array();
		}
		return array_values( array_filter( explode( ',', (string) $codes ), static function ( $code ) {
			return '' !== $code;
		} ) );
	}

	/**
	 * Read relations for a bounded set of events with one query.
	 *
	 * @param array<int,int> $event_ids Event IDs.
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	public static function links_for_events( $event_ids ) {
		global $wpdb;

		$event_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $event_ids ), static function ( $id ) {
			return $id > 0;
		} ) ) );
		if ( ! $event_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
		$table        = self::table();
		$sql          = $wpdb->prepare(
			"SELECT event_id, entity_id, offering_id, language_codes FROM %i WHERE event_id IN ($placeholders) ORDER BY event_id ASC, entity_id ASC, offering_id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a generated list of %d tokens.
			array_merge( array( $table ), $event_ids )
		);
		$rows         = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is returned by $wpdb->prepare().
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$map = array();
		foreach ( $rows as $row ) {
			$event_id = (int) ( $row->event_id ?? 0 );
			$entity   = (int) ( $row->entity_id ?? 0 );
			$offering = (string) ( $row->offering_id ?? '' );
			if ( $event_id < 1 || $entity < 1 || '' === $offering ) {
				continue;
			}
			$map[ $event_id ][] = array(
				'event_id'       => $event_id,
				'entity_id'      => $entity,
				'offering_id'    => $offering,
				'languages'      => self::decode_languages( $row->language_codes ?? null ),
				'language_codes' => $row->language_codes ?? null,
			);
		}
		return $map;
	}

	/**
	 * Replace every relation for one event. An empty list is an explicit unlink.
	 *
	 * @param int                        $event_id Event ID.
	 * @param array<int,array<string,mixed>> $links Normalized validated links.
	 * @return true|WP_Error
	 */
	public static function replace_event_links( $event_id, $links ) {
		global $wpdb;

		$event_id = (int) $event_id;
		if ( $event_id < 1 ) {
			return new WP_Error( 'iarf_cal_worship_invalid_event', __( 'The event could not be linked.', 'iarf-network' ), array( 'status' => 400 ) );
		}

		$table = self::table();
		/** @internal Probe the integration tests use to make a worship link write fail. */
		$probe = apply_filters( 'iarf_cal_worship_link_write_probe', true, $event_id, $links );
		if ( is_wp_error( $probe ) ) {
			return $probe;
		}

		// Replacement must be atomic. If the caller already owns a transaction,
		// join it; otherwise own one. Unknown state fails closed, never nests.
		if ( ! class_exists( 'IARF_Database_Transaction_Control' ) ) {
			return new WP_Error( 'iarf_cal_worship_transaction_unavailable', __( 'The worship links could not be changed safely.', 'iarf-network' ), array( 'status' => 503 ) );
		}
		$transaction = new IARF_Database_Transaction_Control( $wpdb );
		try {
			$transaction_state = $transaction->transaction_state();
		} catch ( Throwable $error ) {
			$transaction_state = null;
		}
		if ( null === $transaction_state ) {
			return new WP_Error( 'iarf_cal_worship_transaction_unavailable', __( 'The worship links could not be changed safely.', 'iarf-network' ), array( 'status' => 503 ) );
		}
		$owns_transaction = false === $transaction_state;
		if ( $owns_transaction ) {
			try {
				$started = $transaction->run_query( 'START TRANSACTION' );
			} catch ( Throwable $error ) {
				return new WP_Error( 'iarf_cal_worship_transaction_unavailable', __( 'The worship links could not be changed safely.', 'iarf-network' ), array( 'status' => 503 ) );
			}
			if ( ! is_int( $started ) ) {
				return new WP_Error( 'iarf_cal_worship_transaction_unavailable', __( 'The worship links could not be changed safely.', 'iarf-network' ), array( 'status' => 503 ) );
			}
			try {
				$started_state = $transaction->transaction_state();
			} catch ( Throwable $error ) {
				$started_state = null;
			}
			if ( true !== $started_state ) {
				try { $transaction->run_query( 'ROLLBACK AND NO CHAIN NO RELEASE' ); } catch ( Throwable $error ) {}
				return new WP_Error( 'iarf_cal_worship_transaction_unavailable', __( 'The worship links could not be changed safely.', 'iarf-network' ), array( 'status' => 503 ) );
			}
		}

		$rollback = static function () use ( $transaction, $owns_transaction ) {
			if ( ! $owns_transaction ) {
				return;
			}
			try {
				$transaction->run_query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
			} catch ( Throwable $error ) {
				// The caller receives the original write error; the transaction
				// remains fenced by the connection's failed state.
			}
		};

		// A write that joins the caller's transaction can be rolled back after
		// this method returns, so its projection effects must wait for the
		// caller's confirmed commit. A write that owns and commits its own
		// transaction has nothing left to roll back and keeps the synchronous
		// path even while a scope is open.
		$defer_effects = self::$defer_relation_effects && ! $owns_transaction;
		if ( $defer_effects ) {
			// Bound the queue before changing rows. Exceeding either limit is a
			// caller contract failure, not something to truncate silently.
			if ( count( (array) $links ) > self::MAX_LINKS ) {
				return new WP_Error(
					'iarf_cal_worship_deferred_links_unbounded',
					__( 'The worship links could not be deferred safely.', 'iarf-network' ),
					array( 'status' => 503 )
				);
			}
			if ( ! isset( self::$deferred_relation_effects[ $event_id ] ) && count( self::$deferred_relation_effects ) >= self::MAX_DEFERRED_EVENTS ) {
				return new WP_Error(
					'iarf_cal_worship_deferred_queue_full',
					__( 'The worship links could not be deferred safely.', 'iarf-network' ),
					array( 'status' => 503 )
				);
			}
		}

		if ( false === $wpdb->delete( $table, array( 'event_id' => $event_id ), array( '%d' ) ) ) {
			$rollback();
			return new WP_Error( 'iarf_cal_worship_link_delete_failed', __( 'The existing worship links could not be updated.', 'iarf-network' ), array( 'status' => 503 ) );
		}

		foreach ( (array) $links as $index => $link ) {
			/** @internal Probe the integration tests use to make one link insert fail. */
			$insert_probe = apply_filters( 'iarf_cal_worship_link_insert_probe', true, $event_id, $link, $index );
			if ( is_wp_error( $insert_probe ) || false === $insert_probe ) {
				$rollback();
				return is_wp_error( $insert_probe )
					? $insert_probe
					: new WP_Error( 'iarf_cal_worship_link_write_failed', __( 'The worship links could not be saved.', 'iarf-network' ), array( 'status' => 503 ) );
			}
			$utc_now = gmdate( 'Y-m-d H:i:s' );
			$inserted = $wpdb->insert(
				$table,
				array(
					'event_id'       => $event_id,
					'entity_id'      => (int) $link['entity_id'],
					'offering_id'    => (string) $link['offering_id'],
					'language_codes' => self::encode_languages( $link['languages'] ?? null ),
					'created_at'     => $utc_now,
					'updated_at'     => $utc_now,
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s' )
			);
			if ( false === $inserted ) {
				$rollback();
				return new WP_Error( 'iarf_cal_worship_link_write_failed', __( 'The worship links could not be saved.', 'iarf-network' ), array( 'status' => 503 ) );
			}
		}

		if ( $owns_transaction ) {
			try {
				$committed = $transaction->run_query( 'COMMIT AND NO CHAIN NO RELEASE' );
			} catch ( Throwable $error ) {
				$rollback();
				return new WP_Error( 'iarf_cal_worship_link_write_failed', __( 'The worship links could not be confirmed.', 'iarf-network' ), array( 'status' => 503 ) );
			}
			if ( ! is_int( $committed ) ) {
				$rollback();
				return new WP_Error( 'iarf_cal_worship_link_write_failed', __( 'The worship links could not be confirmed.', 'iarf-network' ), array( 'status' => 503 ) );
			}
		}

		if ( $defer_effects ) {
			self::queue_deferred_relation_effect( $event_id, $links );
			return true;
		}

		if ( function_exists( 'iarf_cal_bump_public_cache_version' ) ) {
			iarf_cal_bump_public_cache_version();
		}
		/**
		 * Announces that the worship links of a calendar event were saved, including when all of them were removed.
		 * It fires after the links are stored; deleting an event removes its links without firing it.
		 */
		do_action( 'iarf_calendar_worship_links_changed', $event_id, $links );
		return true;
	}

	/**
	 * Open a caller-owned deferred-effect scope for relation writes.
	 *
	 * The caller must already own, or be about to own, the transaction that
	 * contains the relation rows. Effects queued while the scope is open are
	 * discarded on a verified rollback (or an unknown outcome) and flushed only
	 * after a confirmed commit. Nested scopes fail closed because the inner
	 * caller cannot know when the outer transaction commits.
	 *
	 * @return true|WP_Error
	 */
	public static function begin_deferred_relation_effects() {
		if ( self::$defer_relation_effects ) {
			return new WP_Error(
				'iarf_cal_worship_deferred_scope_nested',
				__( 'The worship link effects are already deferred by another owner.', 'iarf-network' ),
				array( 'status' => 503 )
			);
		}

		self::$defer_relation_effects    = true;
		self::$deferred_relation_effects = array();
		return true;
	}

	/**
	 * Drop every queued relation effect without touching a database row.
	 *
	 * Call this only after a verified rollback or an unknown transaction
	 * outcome. It is safe to call when no scope is open.
	 *
	 * @return void
	 */
	public static function discard_deferred_relation_effects() {
		self::$defer_relation_effects    = false;
		self::$deferred_relation_effects = array();
	}

	/**
	 * Run queued relation effects after a confirmed commit.
	 *
	 * The public cache version is bumped once, then the change action runs per
	 * queued event. A failure is reported as an event ID plus effect name; link
	 * payloads and captured error messages are never recorded. Effects are not
	 * retried automatically because the rows are already committed.
	 *
	 * This method does not throw; report the returned failures to the caller.
	 * An event ID of 0 names the shared public cache.
	 *
	 * @return array<int,array{event_id:int,effect:string}> Failed effects.
	 */
	public static function flush_deferred_relation_effects() {
		self::$defer_relation_effects    = false;
		$queue                           = self::$deferred_relation_effects;
		self::$deferred_relation_effects = array();
		$failures                        = array();

		if ( ! $queue ) {
			return $failures;
		}

		// Invalidate before dispatching the action, matching the synchronous
		// order in replace_event_links(). event_id 0 names the shared cache.
		try {
			if ( function_exists( 'iarf_cal_bump_public_cache_version' ) ) {
				iarf_cal_bump_public_cache_version();
			} else {
				$failures[] = array(
					'event_id' => 0,
					'effect'   => 'cache',
				);
			}
		} catch ( Throwable $error ) {
			$failures[] = array(
				'event_id' => 0,
				'effect'   => 'cache',
			);
		}

		foreach ( $queue as $effect ) {
			$event_id = (int) $effect['event_id'];
			if ( $event_id < 1 ) {
				continue;
			}
			try {
				do_action( 'iarf_calendar_worship_links_changed', $event_id, $effect['links'] );
			} catch ( Throwable $error ) {
				$failures[] = array(
					'event_id' => $event_id,
					'effect'   => 'hook',
				);
			}
		}

		return $failures;
	}

	/**
	 * Queue one bounded link effect, replacing an earlier write of the event.
	 *
	 * @param int                          $event_id Event ID.
	 * @param array<int,array<string,mixed>> $links  Validated links.
	 * @return void
	 */
	private static function queue_deferred_relation_effect( $event_id, $links ) {
		$event_id = (int) $event_id;
		if ( $event_id < 1 ) {
			return;
		}

		self::$deferred_relation_effects[ $event_id ] = array(
			'event_id' => $event_id,
			'links'    => array_slice( (array) $links, 0, self::MAX_LINKS ),
		);
	}

	/**
	 * Read the retained relation rows for one event.
	 *
	 * @param int $event_id Event ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_event( $event_id ) {
		$event_id = (int) $event_id;
		if ( $event_id < 1 ) {
			return array();
		}
		$map = self::links_for_events( array( $event_id ) );
		return $map[ $event_id ] ?? array();
	}

	/**
	 * Delete relations for one event.
	 *
	 * @param int $event_id Event ID.
	 * @return void
	 */
	public static function delete_for_event( $event_id ) {
		self::delete_for_events( array( $event_id ) );
	}

	/**
	 * Delete relations for a bounded set of events.
	 *
	 * @param array<int,int> $event_ids Event IDs.
	 * @return void
	 */
	public static function delete_for_events( $event_ids ) {
		global $wpdb;

		$event_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $event_ids ), static function ( $id ) {
			return $id > 0;
		} ) ) );
		if ( ! $event_ids ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
		$table        = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE event_id IN ($placeholders)", array_merge( array( $table ), $event_ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a generated list of %d tokens.
	}

	/**
	 * Build a prepared EXISTS predicate for the event collection query.
	 *
	 * @param array<string,mixed> $filter Output of IARF_Cal_Worship_Query::link_filter().
	 * @return string Prepared SQL, or an always-false predicate.
	 */
	public static function event_exists_sql( $filter ) {
		global $wpdb;

		$inherit        = isset( $filter['inherit'] ) && is_array( $filter['inherit'] ) ? $filter['inherit'] : array();
		$override_only  = isset( $filter['override_only'] ) && is_array( $filter['override_only'] ) ? $filter['override_only'] : array();
		$language       = isset( $filter['language'] ) ? (string) $filter['language'] : '';
		$table          = self::table();
		$groups         = array();
		$params         = array();

		// One row-value IN list: the database checks a link against a sorted
		// list instead of a chain of ORs, which cost about 50 microseconds per
		// link row with a thousand eligible offerings and a year of services.
		$tuple_sql = static function ( array $tuples, array &$params ) {
			$parts = array();
			foreach ( $tuples as $tuple ) {
				if ( ! is_array( $tuple ) || count( $tuple ) < 2 ) {
					continue;
				}
				$parts[]  = '(%d, %s)';
				$params[] = (int) $tuple[0];
				$params[] = (string) $tuple[1];
			}
			return $parts ? '((r.entity_id, r.offering_id) IN (' . implode( ', ', $parts ) . '))' : '';
		};

		if ( $inherit ) {
			$group = $tuple_sql( $inherit, $params );
			if ( '' !== $group ) {
				if ( '' !== $language ) {
					if ( 'und' === $language ) {
						$group .= " AND (r.language_codes IS NULL OR r.language_codes = '')";
					} else {
						$group  .= ' AND (r.language_codes IS NULL OR FIND_IN_SET(%s, r.language_codes))';
						$params[] = $language;
					}
				}
				$groups[] = $group;
			}
		}

		if ( $override_only ) {
			$group = $tuple_sql( $override_only, $params );
			if ( '' !== $group ) {
				if ( 'und' === $language ) {
					$group .= " AND (r.language_codes IS NOT NULL AND r.language_codes = '')";
				} else {
					$group   .= ' AND (r.language_codes IS NOT NULL AND FIND_IN_SET(%s, r.language_codes))';
					$params[] = $language;
				}
				$groups[] = $group;
			}
		}

		if ( ! $groups ) {
			return '0 = 1';
		}

		$sql = "EXISTS (SELECT 1 FROM %i r WHERE r.event_id = e.id AND (" . implode( ' OR ', $groups ) . '))';
		return $wpdb->prepare( $sql, array_merge( array( $table ), $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is a fragment with %i/%d placeholders assembled from bounded IDs.
	}
}

if ( defined( 'IARF_CAL_NETWORK_MODULE' ) && IARF_CAL_NETWORK_MODULE ) {
	IARF_Cal_Worship_Relation::register_hooks();
}
