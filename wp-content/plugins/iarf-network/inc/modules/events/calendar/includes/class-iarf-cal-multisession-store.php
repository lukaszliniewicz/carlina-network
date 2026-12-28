<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 4 ) . '/class-database-transaction-control.php';

/**
 * Persist one Calendar multi-session event and its sessions as one checked transaction.
 */
final class IARF_Cal_Multisession_Store {
	const SAVE_ERROR = 'The event could not be saved. Reload it before trying again.';

	/** @var object */
	private $database;

	/** @var array<string,string> */
	private $tables;

	/** @var IARF_Database_Transaction_Control */
	private $transaction_control;

	/** @var bool */
	private $owns_transaction = false;

	/**
	 * @param object $database WordPress database connection.
	 */
	public function __construct( $database ) {
		$this->database = $database;
		$this->transaction_control = new IARF_Database_Transaction_Control( $database );
		$prefix = isset( $database->prefix ) && is_string( $database->prefix ) ? $database->prefix : '';
		$this->tables = array(
			'events'     => $prefix . 'iarf_cal_events',
			'tags'       => $prefix . 'iarf_cal_tags',
			'event_tags' => $prefix . 'iarf_cal_event_tags',
			'notifications' => $prefix . 'iarf_cal_notifications',
		);
	}

	/**
	 * Save a parent and its sessions atomically.
	 *
	 * @param object      $original_event Original event snapshot from the controller.
	 * @param array       $parent_data    Normalized parent payload.
	 * @param array       $sessions       Normalized sessions with id and data keys.
	 * @param mixed       $tags           Null retains current links; an array replaces them.
	 * @return array|WP_Error
	 */
	public function save( $original_event, array $parent_data, array $sessions, $tags = null ) {
		$this->owns_transaction = false;
		$validated = $this->validate_input( $original_event, $parent_data, $sessions, $tags );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$normalized_tags = null;
		if ( null !== $tags ) {
			if ( ! is_array( $tags ) ) {
				return $this->error( 'iarf_cal_multisession_invalid_tags', 400, false, true );
			}
			$normalized_tags = $this->normalize_tags( $tags );
			if ( is_wp_error( $normalized_tags ) ) {
				return $normalized_tags;
			}
		}

		try {
			$engine_check = $this->check_table_engines();
		} catch ( Throwable $error ) {
			return $this->error( 'iarf_cal_multisession_schema_unavailable', 503, false, true );
		}
		if ( is_wp_error( $engine_check ) ) {
			return $engine_check;
		}

		$state = $this->transaction_control->transaction_state();
		if ( null === $state ) {
			return $this->error(
				'iarf_cal_multisession_transaction_unavailable',
				503,
				null,
				false
			);
		}
		if ( true === $state ) {
			return $this->error(
				'iarf_cal_multisession_borrowed_transaction',
				503,
				false,
				false
			);
		}

		try {
			list( $begin_ok, $begin_state ) = $this->transaction_control->run_control_and_observe( 'START TRANSACTION' );
		} catch ( Throwable $error ) {
			$begin_ok = false;
			$begin_state = null;
		}
		if ( true !== $begin_ok || true !== $begin_state ) {
			if ( true === $begin_state ) {
				$this->owns_transaction = true;
				return $this->rollback_error(
					$this->error( 'iarf_cal_multisession_transaction_begin_failed', 503, false, true )
				);
			}
			if ( false === $begin_state ) {
				return $this->error( 'iarf_cal_multisession_transaction_begin_failed', 503, false, true );
			}
			return $this->error( 'iarf_cal_multisession_transaction_begin_unknown', 503, null, false );
		}
		$this->owns_transaction = true;

		try {
			$receipt = $this->persist( $original_event, $parent_data, $sessions, $normalized_tags );
			if ( is_wp_error( $receipt ) ) {
				return $this->rollback_error( $receipt );
			}
		} catch ( Throwable $error ) {
			return $this->rollback_error(
				$this->error( 'iarf_cal_multisession_database_failure', 503, false, true )
			);
		}

		try {
			list( $commit_ok, $commit_state ) = $this->transaction_control->run_control_and_observe( 'COMMIT AND NO CHAIN NO RELEASE' );
		} catch ( Throwable $error ) {
			$commit_ok = false;
			$commit_state = null;
		}
		if ( true === $commit_ok && false === $commit_state ) {
			$this->owns_transaction = false;
			return $receipt;
		}
		if ( false === $commit_state ) {
			$this->owns_transaction = false;
			return $this->error( 'iarf_cal_multisession_commit_unknown', 503, null, false );
		}
		if ( true === $commit_state && false === $commit_ok ) {
			return $this->rollback_error(
				$this->error( 'iarf_cal_multisession_commit_failed', 503, false, true )
			);
		}
		$this->owns_transaction = false;
		return $this->error( 'iarf_cal_multisession_commit_unknown', 503, null, false );
	}

	/**
	 * Validate all caller-controlled structure before transaction start.
	 *
	 * @param object     $original_event Original snapshot.
	 * @param array      $parent_data    Parent payload.
	 * @param array      $sessions       Normalized child payloads.
	 * @param mixed      $tags           Optional replacement tags.
	 * @return true|WP_Error
	 */
	private function validate_input( $original_event, $parent_data, $sessions, $tags ) {
		if ( empty( $original_event->id ) || ! is_numeric( $original_event->id ) || (int) $original_event->id < 1 ) {
			return $this->error( 'iarf_cal_multisession_invalid_parent', 400, false, true );
		}
		if ( empty( $sessions ) ) {
			return $this->error( 'iarf_cal_multisession_sessions_required', 400, false, true );
		}
		if ( null !== $tags && ! is_array( $tags ) ) {
			return $this->error( 'iarf_cal_multisession_invalid_tags', 400, false, true );
		}

		$seen = array();
		foreach ( $sessions as $session ) {
			if ( ! is_array( $session ) || ! array_key_exists( 'id', $session ) || ! is_int( $session['id'] ) || ! isset( $session['data'] ) || ! is_array( $session['data'] ) ) {
				return $this->error( 'iarf_cal_multisession_invalid_session', 400, false, true );
			}
			$session_id = $session['id'];
			if ( $session_id < 0 ) {
				return $this->error( 'iarf_cal_multisession_negative_session_id', 400, false, true );
			}
			if ( $session_id > 0 ) {
				if ( isset( $seen[ $session_id ] ) ) {
					return $this->error( 'iarf_cal_multisession_duplicate_session_id', 400, false, true );
				}
				$seen[ $session_id ] = true;
			}
		}

		return true;
	}

	/**
	 * Confirm all tables used by the operation exist and support transactions.
	 *
	 * @return true|WP_Error
	 */
	private function check_table_engines() {
		$expected = array_values( $this->tables );
		if ( count( $expected ) !== 4 || in_array( '', $expected, true ) ) {
			return $this->error( 'iarf_cal_multisession_schema_unavailable', 503, false, true );
		}

		$this->database->last_error = '';
		$sql = $this->database->prepare(
			'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s)',
			$expected[0],
			$expected[1],
			$expected[2],
			$expected[3]
		);
		if ( ! is_string( $sql ) || ! $this->clean_diagnostic() ) {
			return $this->error( 'iarf_cal_multisession_schema_unavailable', 503, false, true );
		}

		$this->database->last_error = '';
		$rows = $this->database->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean_diagnostic() ) {
			return $this->error( 'iarf_cal_multisession_schema_unavailable', 503, false, true );
		}

		$engines = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['TABLE_NAME'] ) || ! is_string( $row['TABLE_NAME'] ) || ! array_key_exists( 'ENGINE', $row ) ) {
				return $this->error( 'iarf_cal_multisession_schema_unavailable', 503, false, true );
			}
			$engines[ $row['TABLE_NAME'] ] = $row['ENGINE'];
		}

		foreach ( $expected as $table_name ) {
			if ( ! array_key_exists( $table_name, $engines ) || ! is_string( $engines[ $table_name ] ) || 0 !== strcasecmp( $engines[ $table_name ], 'InnoDB' ) ) {
				return $this->error( 'iarf_cal_multisession_schema_unavailable', 503, false, true );
			}
		}

		return true;
	}

	/**
	 * Lock, compare, update, and read back every row before commit.
	 *
	 * @param object     $original_event Original parent snapshot.
	 * @param array      $parent_data    Normalized parent payload.
	 * @param array      $sessions       Normalized child payloads.
	 * @param array|null $tags           Optional replacement tags.
	 * @return array|WP_Error
	 */
	private function persist( $original_event, $parent_data, $sessions, $tags ) {
		$parent_id = (int) $original_event->id;

		$this->database->last_error = '';
		$parent_sql = $this->database->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $this->tables['events'], $parent_id );
		if ( ! is_string( $parent_sql ) || ! $this->clean_diagnostic() ) {
			return $this->database_error();
		}
		$this->database->last_error = '';
		$parent_row = $this->database->get_row( $parent_sql, ARRAY_A );
		if ( ! $this->clean_diagnostic() ) {
			return $this->database_error();
		}
		if ( ! is_array( $parent_row ) || ! $this->snapshot_matches_row( $original_event, $parent_row, true ) ) {
			return $this->conflict_error();
		}

		$this->database->last_error = '';
		$sessions_sql = $this->database->prepare(
			"SELECT * FROM %i WHERE parent_id = %d AND event_type = %s ORDER BY id FOR UPDATE",
			$this->tables['events'],
			$parent_id,
			'session'
		);
		if ( ! is_string( $sessions_sql ) || ! $this->clean_diagnostic() ) {
			return $this->database_error();
		}
		$this->database->last_error = '';
		$previous_sessions = $this->database->get_results( $sessions_sql, ARRAY_A );
		if ( ! is_array( $previous_sessions ) || ! $this->clean_diagnostic() ) {
			return $this->database_error();
		}
		foreach ( $previous_sessions as $row ) {
			if ( ! is_array( $row ) ) {
				return $this->database_error();
			}
		}
		if ( ! $this->session_snapshot_matches_rows( $original_event, $previous_sessions ) ) {
			return $this->conflict_error();
		}

		$existing_by_id = array();
		foreach ( $previous_sessions as $row ) {
			if ( ! isset( $row['id'] ) || ! is_numeric( $row['id'] ) || (int) $row['id'] < 1 ) {
				return $this->database_error();
			}
			$existing_by_id[ (int) $row['id'] ] = $row;
		}
		foreach ( $sessions as $session ) {
			if ( $session['id'] > 0 && ! isset( $existing_by_id[ $session['id'] ] ) ) {
				return $this->conflict_error();
			}
		}

		// Only an approved parent keeps a highlight, as in the database layer for other events.
		$parent_status = array_key_exists( 'status', $parent_data ) ? (string) $parent_data['status'] : (string) ( $original_event->status ?? '' );
		if ( 'approved' !== $parent_status && isset( $parent_data['highlighted'] ) ) {
			$parent_data['highlighted'] = 0;
		}
		if ( isset( $parent_data['highlighted'] ) && 1 === (int) $parent_data['highlighted'] ) {
			$this->database->last_error = '';
			$highlight_sql = $this->database->prepare(
				'UPDATE %i SET highlighted = 0, updated_at = UTC_TIMESTAMP() WHERE highlighted = 1 AND id != %d',
				$this->tables['events'],
				$parent_id
			);
			if ( ! is_string( $highlight_sql ) || ! $this->clean_diagnostic() ) {
				return $this->database_error();
			}
			$this->database->last_error = '';
			$highlight_result = $this->database->query( $highlight_sql );
			if ( ! $this->write_succeeded( $highlight_result ) ) {
				return $this->database_error();
			}

			$this->database->last_error = '';
			$other_highlights_sql = $this->database->prepare(
				'SELECT id FROM %i WHERE highlighted = 1 AND id != %d',
				$this->tables['events'],
				$parent_id
			);
			if ( ! is_string( $other_highlights_sql ) || ! $this->clean_diagnostic() ) {
				return $this->database_error();
			}
			$this->database->last_error = '';
			$other_highlights = $this->database->get_results( $other_highlights_sql, ARRAY_A );
			if ( ! is_array( $other_highlights ) || ! $this->clean_diagnostic() ) {
				return $this->database_error();
			}
			if ( ! empty( $other_highlights ) ) {
				return $this->database_error();
			}
		}

		$this->database->last_error = '';
		$parent_update = $this->database->update( $this->tables['events'], $parent_data + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $parent_id ) );
		if ( ! $this->write_succeeded( $parent_update ) ) {
			return $this->database_error();
		}
		$stored_parent = $this->read_event_row( $parent_id );
		if ( is_wp_error( $stored_parent ) ) {
			return $stored_parent;
		}
		if ( ! is_array( $stored_parent ) || ! $this->payload_matches_row( $parent_data, $stored_parent ) ) {
			return $this->database_error();
		}

		if ( null !== $tags ) {
			$this->database->last_error = '';
			$tag_links_delete = $this->database->delete( $this->tables['event_tags'], array( 'event_id' => $parent_id ) );
			if ( ! $this->write_succeeded( $tag_links_delete ) ) {
				return $this->database_error();
			}
			$linked_tag_ids = array();
			foreach ( $tags as $tag_name ) {
				$this->database->last_error = '';
				$tag_insert_sql = $this->database->prepare(
					'INSERT INTO %i (tag_name) VALUES (%s) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
					$this->tables['tags'],
					$tag_name
				);
				if ( ! is_string( $tag_insert_sql ) || ! $this->clean_diagnostic() ) {
					return $this->database_error();
				}
				$this->database->last_error = '';
				$tag_insert_result = $this->database->query( $tag_insert_sql );
				if ( ! $this->write_succeeded( $tag_insert_result ) ) {
					return $this->database_error();
				}

				$this->database->last_error = '';
				$tag_lookup_sql = $this->database->prepare( 'SELECT id FROM %i WHERE tag_name = %s', $this->tables['tags'], $tag_name );
				if ( ! is_string( $tag_lookup_sql ) || ! $this->clean_diagnostic() ) {
					return $this->database_error();
				}
				$this->database->last_error = '';
				$tag_row = $this->database->get_row( $tag_lookup_sql, ARRAY_A );
				if ( ! is_array( $tag_row ) || ! isset( $tag_row['id'] ) || ! is_numeric( $tag_row['id'] ) || (int) $tag_row['id'] < 1 || ! $this->clean_diagnostic() ) {
					return $this->database_error();
				}
				$tag_id = (int) $tag_row['id'];
				if ( isset( $linked_tag_ids[ $tag_id ] ) ) {
					continue;
				}
				$this->database->last_error = '';
				$link_result = $this->database->insert(
					$this->tables['event_tags'],
					array( 'event_id' => $parent_id, 'tag_id' => $tag_id )
				);
				if ( ! $this->write_succeeded( $link_result ) || 1 !== $link_result ) {
					return $this->database_error();
				}
				$linked_tag_ids[ $tag_id ] = true;
			}
		}

		$changed_events = array();
		$changed_events[] = array( 'event' => (object) $stored_parent, 'operation' => 'updated' );
		$submitted_ids = array();
		$deleted_events = array();
		foreach ( $sessions as $session ) {
			$session_data = $session['data'];
			$session_id = (int) $session['id'];
			if ( $session_id > 0 ) {
				$this->database->last_error = '';
				$session_update = $this->database->update( $this->tables['events'], $session_data + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $session_id ) );
				if ( ! $this->write_succeeded( $session_update ) ) {
					return $this->database_error();
				}
				$stored_session = $this->read_event_row( $session_id );
				if ( is_wp_error( $stored_session ) ) {
					return $stored_session;
				}
				if ( ! is_array( $stored_session ) || ! $this->payload_matches_row( $session_data, $stored_session ) ) {
					return $this->database_error();
				}
				if ( (string) $existing_by_id[ $session_id ]['start_date'] !== (string) $stored_session['start_date'] ) {
					$reminders = $this->reschedule_pending_notifications( $session_id, $stored_session['start_date'] );
					if ( is_wp_error( $reminders ) ) return $reminders;
				}
				$submitted_ids[ $session_id ] = true;
				$changed_events[] = array( 'event' => (object) $stored_session, 'operation' => 'updated' );
			} else {
				$this->database->last_error = '';
				$utc_now = gmdate( 'Y-m-d H:i:s' );
				$insert_result = $this->database->insert( $this->tables['events'], $session_data + array( 'created_at' => $utc_now, 'updated_at' => $utc_now ) );
				$insert_id = isset( $this->database->insert_id ) ? $this->database->insert_id : 0;
				if ( ! $this->write_succeeded( $insert_result ) || 1 !== $insert_result || ! is_numeric( $insert_id ) || (int) $insert_id < 1 ) {
					return $this->database_error();
				}
				$stored_session = $this->read_event_row( (int) $insert_id );
				if ( is_wp_error( $stored_session ) ) {
					return $stored_session;
				}
				if ( ! is_array( $stored_session ) || ! $this->payload_matches_row( $session_data, $stored_session ) ) {
					return $this->database_error();
				}
				$submitted_ids[ (int) $insert_id ] = true;
				$changed_events[] = array( 'event' => (object) $stored_session, 'operation' => 'created' );
			}
		}

		foreach ( $previous_sessions as $previous_session ) {
			$session_id = (int) $previous_session['id'];
			if ( isset( $submitted_ids[ $session_id ] ) ) {
				continue;
			}
			$deleted_events[] = (object) $previous_session;
			$this->database->last_error = '';
			$tag_delete = $this->database->delete( $this->tables['event_tags'], array( 'event_id' => $session_id ) );
			if ( ! $this->write_succeeded( $tag_delete ) ) {
				return $this->database_error();
			}
			$this->database->last_error = '';
			$notification_delete = $this->database->delete( $this->tables['notifications'], array( 'event_id' => $session_id ) );
			if ( ! $this->write_succeeded( $notification_delete ) ) {
				return $this->database_error();
			}
			$this->database->last_error = '';
			$event_delete = $this->database->delete( $this->tables['events'], array( 'id' => $session_id ) );
			if ( ! $this->write_succeeded( $event_delete ) || 1 !== $event_delete ) {
				return $this->database_error();
			}
			$deleted_row = $this->read_event_row( $session_id );
			if ( is_wp_error( $deleted_row ) ) {
				return $deleted_row;
			}
			if ( null !== $deleted_row ) {
				return $this->database_error();
			}
		}

		$this->database->last_error = '';
		$stored_sessions_sql = $this->database->prepare(
			"SELECT * FROM %i WHERE parent_id = %d AND event_type = %s ORDER BY id",
			$this->tables['events'],
			$parent_id,
			'session'
		);
		if ( ! is_string( $stored_sessions_sql ) || ! $this->clean_diagnostic() ) {
			return $this->database_error();
		}
		$this->database->last_error = '';
		$stored_sessions = $this->database->get_results( $stored_sessions_sql, ARRAY_A );
		if ( ! is_array( $stored_sessions ) || ! $this->clean_diagnostic() ) {
			return $this->database_error();
		}
		foreach ( $stored_sessions as $stored_session ) {
			if ( ! is_array( $stored_session ) || empty( $stored_session['id'] ) || ! isset( $submitted_ids[ (int) $stored_session['id'] ] ) ) {
				return $this->database_error();
			}
		}
		if ( count( $stored_sessions ) !== count( $submitted_ids ) ) {
			return $this->database_error();
		}

		return array(
			'parent_id'        => $parent_id,
			'previous_sessions' => array_map( static function ( $row ) { return (object) $row; }, $previous_sessions ),
			'stored_sessions'   => array_map( static function ( $row ) { return (object) $row; }, $stored_sessions ),
			'changed_events'    => $changed_events,
			'deleted_events'    => $deleted_events,
		);
	}

	/** Recompute retained recipients; reschedule expiry can be reversed by compensation. */
	private function reschedule_pending_notifications( $event_id, $start_date ) {
		$this->database->last_error = '';
		$sql = $this->database->prepare( "SELECT * FROM %i WHERE event_id = %d AND status IN (%s, %s) ORDER BY id FOR UPDATE", $this->tables['notifications'], $event_id, 'pending', 'reschedule_expired' );
		if ( ! is_string( $sql ) || ! $this->clean_diagnostic() ) return $this->database_error();
		$this->database->last_error = '';
		$rows = $this->database->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean_diagnostic() ) return $this->database_error();
		foreach ( $rows as $row ) {
			$lead = isset( $row['remind_before'] ) && is_scalar( $row['remind_before'] ) ? filter_var( $row['remind_before'], FILTER_VALIDATE_INT ) : false;
			if ( ! is_array( $row ) || empty( $row['id'] ) || false === $lead || $lead < 0 || ! in_array( $row['status'] ?? null, array( 'pending', 'reschedule_expired' ), true ) ) return $this->database_error();
			$notify_at = IARF_Cal_Database::reminder_notify_at( $start_date, $lead );
			if ( '' === $notify_at ) return $this->database_error();
			$data = array( 'notify_at' => $notify_at, 'status' => strtotime( $notify_at . ' UTC' ) <= time() ? 'reschedule_expired' : 'pending' );
			$this->database->last_error = '';
			$result = $this->database->update( $this->tables['notifications'], $data, array( 'id' => (int) $row['id'], 'event_id' => $event_id, 'status' => $row['status'] ) );
			if ( ! $this->write_succeeded( $result ) ) return $this->database_error();
			$this->database->last_error = '';
			$read_sql = $this->database->prepare( 'SELECT * FROM %i WHERE id = %d', $this->tables['notifications'], (int) $row['id'] );
			if ( ! is_string( $read_sql ) || ! $this->clean_diagnostic() ) return $this->database_error();
			$this->database->last_error = '';
			$stored = $this->database->get_row( $read_sql, ARRAY_A );
			if ( ! is_array( $stored ) || ! $this->clean_diagnostic() || ! $this->payload_matches_row( array_merge( $row, $data ), $stored ) ) return $this->database_error();
		}
		return true;
	}

	/**
	 * Fetch one event row and distinguish an absent row from a failed read.
	 *
	 * @param int $event_id Event row ID.
	 * @return array|null|WP_Error
	 */
	private function read_event_row( $event_id ) {
		$this->database->last_error = '';
		$sql = $this->database->prepare( 'SELECT * FROM %i WHERE id = %d', $this->tables['events'], $event_id );
		if ( ! is_string( $sql ) || ! $this->clean_diagnostic() ) {
			return $this->database_error();
		}
		$this->database->last_error = '';
		$row = $this->database->get_row( $sql, ARRAY_A );
		if ( ! $this->clean_diagnostic() ) {
			return $this->database_error();
		}
		if ( null === $row ) {
			return null;
		}
		if ( ! is_array( $row ) ) {
			return $this->database_error();
		}
		return $row;
	}

	/**
	 * Compare every raw row field while allowing only scalar SQL representation differences.
	 *
	 * @param object $snapshot Event snapshot.
	 * @param array  $row      Locked SQL row.
	 * @param bool   $ignore_sessions Ignore derived sessions property.
	 * @return bool
	 */
	private function snapshot_matches_row( $snapshot, $row, $ignore_sessions = false ) {
		$expected = get_object_vars( $snapshot );
		if ( $ignore_sessions ) {
			unset( $expected['sessions'] );
		}
		if ( count( $expected ) !== count( $row ) ) {
			return false;
		}
		foreach ( $expected as $field => $value ) {
			if ( ! array_key_exists( $field, $row ) || $this->canonical_value( $field, $value ) !== $this->canonical_value( $field, $row[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Compare the complete session snapshot as an ID-keyed set.
	 *
	 * @param object $original_event Original snapshot.
	 * @param array  $rows            Locked child rows.
	 * @return bool
	 */
	private function session_snapshot_matches_rows( $original_event, $rows ) {
		$expected_sessions = isset( $original_event->sessions ) ? $original_event->sessions : array();
		if ( ! is_array( $expected_sessions ) || count( $expected_sessions ) !== count( $rows ) ) {
			return false;
		}
		$expected_by_id = array();
		foreach ( $expected_sessions as $session ) {
			if ( is_object( $session ) ) {
				$session = get_object_vars( $session );
			} elseif ( ! is_array( $session ) ) {
				return false;
			}
			if ( ! isset( $session['id'] ) || ! is_numeric( $session['id'] ) ) {
				return false;
			}
			$session_id = (int) $session['id'];
			if ( isset( $expected_by_id[ $session_id ] ) ) {
				return false;
			}
			$expected_by_id[ $session_id ] = (object) $session;
		}
		foreach ( $rows as $row ) {
			$session_id = isset( $row['id'] ) ? (int) $row['id'] : 0;
			if ( ! isset( $expected_by_id[ $session_id ] ) || ! $this->snapshot_matches_row( $expected_by_id[ $session_id ], $row ) ) {
				return false;
			}
			unset( $expected_by_id[ $session_id ] );
		}
		return empty( $expected_by_id );
	}

	/**
	 * Verify every submitted field against a fresh database row.
	 *
	 * @param array $payload Intended payload.
	 * @param array $row     Fresh row.
	 * @return bool
	 */
	private function payload_matches_row( $payload, $row ) {
		foreach ( $payload as $field => $value ) {
			if ( ! array_key_exists( $field, $row ) || $this->canonical_value( $field, $value ) !== $this->canonical_value( $field, $row[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Canonicalize raw SQL values without collapsing null into an empty string.
	 *
	 * @param string $field Field name.
	 * @param mixed  $value Field value.
	 * @return string
	 */
	private function canonical_value( $field, $value ) {
		if ( null === $value ) {
			return "null:\0";
		}
		$integer_fields = array(
			'id', 'image_id', 'video_id', 'working_group_id', 'online_link_pending', 'contact_user_id',
			'source_id', 'source_sub_id', 'category_id', 'created_by', 'wp_post_id', 'all_day', 'highlighted',
			'login_not_required', 'requires_registration', 'ask_attendance', 'use_override_link', 'parent_id', 'recurrence_occurrences',
			'group_reminder_by_admin',
		);
		$value_string = (string) $value;
		if ( in_array( $field, $integer_fields, true ) && preg_match( '/^-?\d+$/', $value_string ) ) {
			$negative = '-' === substr( $value_string, 0, 1 );
			$digits = $negative ? substr( $value_string, 1 ) : $value_string;
			$digits = ltrim( $digits, '0' );
			if ( '' === $digits ) {
				$digits = '0';
			}
			return 'integer:' . ( $negative && '0' !== $digits ? '-' : '' ) . $digits;
		}
		return 'string:' . $value_string;
	}

	/**
	 * Trim and de-duplicate replacement tag values.
	 *
	 * @param array $tags Input tags.
	 * @return array|WP_Error
	 */
	private function normalize_tags( $tags ) {
		$normalized = array();
		$seen = array();
		foreach ( $tags as $tag ) {
			if ( ! is_scalar( $tag ) ) {
				return $this->error( 'iarf_cal_multisession_invalid_tags', 400, false, true );
			}
			$tag = trim( (string) $tag );
			if ( '' === $tag || isset( $seen[ $tag ] ) ) {
				continue;
			}
			$seen[ $tag ] = true;
			$normalized[] = $tag;
		}
		return $normalized;
	}

	/**
	 * Whether a write returned an affected-row count and left no diagnostic.
	 *
	 * @phpstan-impure
	 * @param mixed $result Database write result.
	 * @return bool
	 */
	private function write_succeeded( $result ) {
		return is_int( $result ) && $result >= 0 && $this->clean_diagnostic();
	}

	/**
	 * @phpstan-impure
	 * @return bool
	 */
	private function clean_diagnostic() {
		return isset( $this->database->last_error ) && is_string( $this->database->last_error ) && '' === $this->database->last_error;
	}

	/** @return WP_Error */
	private function database_error() {
		return $this->error( 'iarf_cal_multisession_database_failure', 503, false, true );
	}

	/** @return WP_Error */
	private function conflict_error() {
		return $this->error( 'iarf_cal_multisession_snapshot_conflict', 409, false, true );
	}

	/**
	 * Roll back only a transaction started by this store and verify both result and idle state.
	 *
	 * @param WP_Error $failure Original failure.
	 * @return WP_Error
	 */
	private function rollback_error( $failure ) {
		if ( ! $this->owns_transaction ) {
			return $failure;
		}
		try {
			list( $rollback_ok, $rollback_state ) = $this->transaction_control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
		} catch ( Throwable $error ) {
			$rollback_ok = false;
			$rollback_state = null;
		}
		$this->owns_transaction = false;
		if ( true !== $rollback_ok || false !== $rollback_state ) {
			return $this->error( 'iarf_cal_multisession_rollback_unknown', 503, null, false );
		}
		return $failure;
	}

	/**
	 * Build an error without including database diagnostics or exception text.
	 *
	 * @param string    $code       Error code.
	 * @param int       $status     HTTP status.
	 * @param bool|null $committed  Whether the operation committed.
	 * @param bool      $retryable  Whether the client may retry after resolving the error.
	 * @return WP_Error
	 */
	private function error( $code, $status, $committed, $retryable ) {
		return new WP_Error(
			$code,
			self::SAVE_ERROR,
			array(
				'status'    => $status,
				'committed' => $committed,
				'retryable' => $retryable,
			)
		);
	}
}
