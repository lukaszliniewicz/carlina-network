<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Coordinates activity moves with BuddyPress save/tree/metadata workflows.
 * Acquire scopes in resource, topic, then sorted-root order. Request leases
 * protect borrowed writes after a scoped call; this owner never commits or
 * rolls back their database transactions.
 * Request leases also cover borrowed inbound transactions after save returns.
 */
final class IARF_Activity_Thread_Fence {
	/** @var array<string,array{database:object,name:string,connection:int,refs:int,request:bool}> */
	private static $held = array();
	private static $registered = false;
	/** @var object */
	private $database;
	/** @var string */
	private $activity_table;

	/** @param object $database @param string $activity_table */
	public function __construct( $database, $activity_table ) {
		$this->database = $database;
		$this->activity_table = $activity_table;
	}

	public static function register_hooks() {
		if ( self::$registered ) return;
		self::$registered = true;
		add_action( 'bp_activity_before_save', array( self::class, 'guard_save' ), PHP_INT_MAX, 1 );
		register_shutdown_function( static function () { self::release_request( true ); } );
	}

	/**
	 * @param mixed $root_ids Positive integer roots; malformed input is refused.
	 * @param callable $callback
	 * @param bool $reject_writer_holds Refuse a move inside an unfinished BP writer.
	 * @return mixed
	 */
	public function run( $root_ids, callable $callback, $reject_writer_holds = false ) {
		if ( ! is_array( $root_ids ) || empty( $root_ids ) ) return self::unavailable();
		$ids = array_values( $root_ids );
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id <= 0 ) return self::unavailable();
		}
		$ids = array_values( array_unique( $ids, SORT_NUMERIC ) );
		sort( $ids, SORT_NUMERIC );
		$labels = array_map( 'strval', $ids );
		return $this->run_scopes( $labels, $callback, $reject_writer_holds );
	}

	/**
	 * @param array<int,mixed> $scopes
	 * @param callable $callback
	 * @return mixed
	 */
	public function run_topics( array $scopes, callable $callback, $reject_writer_holds = false ) {
		$labels = $this->topic_labels( $scopes );
		if ( is_wp_error( $labels ) ) return $labels;
		return $this->run_scopes( $labels, $callback, $reject_writer_holds );
	}

	/** @param string $type @param int $resource_id @param callable $callback @return mixed */
	public function run_resource( string $type, int $resource_id, callable $callback ) {
		$label = self::resource_label( $type, $resource_id );
		if ( null === $label ) return self::unavailable();
		return $this->run_scopes( array( $label ), $callback );
	}

	/** @param string $type @param int $resource_id @return true|WP_Error */
	public function hold_resource( string $type, int $resource_id ) {
		$label = self::resource_label( $type, $resource_id );
		if ( null === $label ) return self::unavailable();
		return $this->acquire( $label, true );
	}

	/** @param object $database @param string $type @param int $resource_id @return string */
	public static function resource_lock_name( $database, string $type, int $resource_id ): string {
		$database_name = defined( 'DB_NAME' ) ? DB_NAME : ( $database->dbname ?? '' );
		$identity = implode( '|', array( (string) $database_name, (string) ( $database->prefix ?? '' ), $type, $resource_id ) );
		return 'iarf_resource_activity_' . substr( hash( 'sha256', $identity ), 0, 40 );
	}

	/** @param string $type @param int $resource_id @return string|null */
	private static function resource_label( string $type, int $resource_id ) {
		if ( '' === $type || 1 !== preg_match( '/^[a-z0-9_-]+$/D', $type ) || $resource_id <= 0 ) return null;
		return 'resource|' . $type . '|' . $resource_id;
	}

	/** @param int $root_id @return true|WP_Error */
	public function hold_root( int $root_id ) {
		if ( $root_id <= 0 ) return self::conflict();
		return $this->acquire( (string) $root_id, true );
	}

	/**
	 * @param array<int,mixed> $scopes
	 * @return true|WP_Error
	 */
	public function hold_topics( array $scopes ) {
		$labels = $this->topic_labels( $scopes );
		if ( is_wp_error( $labels ) ) return $labels;
		return $this->run_scopes( $labels, function () use ( $labels ) {
			foreach ( $labels as $label ) {
				$key = $this->key( $label );
				if ( ! isset( self::$held[$key] ) ) return self::unavailable();
			}
			foreach ( $labels as $label ) {
				$key = $this->key( $label );
				self::$held[$key]['request'] = true;
			}
			return true;
		} );
	}

	/**
	 * @param string[] $labels
	 * @param callable $callback
	 * @param bool $reject_writer_holds Refuse work inside an unfinished BP writer.
	 * @return mixed
	 */
	private function run_scopes( array $labels, callable $callback, $reject_writer_holds = false ) {
		if ( empty( $labels ) ) return $callback();
		$acquired = array();
		foreach ( $labels as $label ) {
			$key = $this->key( $label );
			if ( $reject_writer_holds && ( ! empty( self::$held[$key]['request'] ) || ! empty( self::$held[$key]['refs'] ) ) ) {
				$error = self::busy();
			} else {
				$error = $this->acquire( $label, false );
			}
			if ( is_wp_error( $error ) ) {
				$released = true;
				foreach ( array_reverse( $acquired ) as $held_key ) {
					if ( ! self::release_scope( $held_key ) ) $released = false;
				}
				return $released ? $error : self::release_error( $error );
			}
			$acquired[] = $key;
		}
		$result = null;
		$callback_error = null;
		try {
			$result = $callback();
		} catch ( Throwable $error ) {
			$callback_error = $error;
		}
		$released = true;
		foreach ( array_reverse( $acquired ) as $key ) {
			if ( ! self::release_scope( $key ) ) $released = false;
		}
		if ( $callback_error ) throw $callback_error;
		if ( ! $released ) return self::release_error( $result );
		return $result;
	}

	/**
	 * @param array<int,mixed> $scopes
	 * @return string[]|WP_Error
	 */
	private function topic_labels( array $scopes ) {
		$labels = array();
		foreach ( $scopes as $scope ) {
			if ( ! is_array( $scope ) || ! array_key_exists( 'component', $scope ) || ! array_key_exists( 'group_id', $scope ) || ! array_key_exists( 'title', $scope ) ) return self::unavailable();
			$component = $scope['component'];
			$group_id = $scope['group_id'];
			$title = $scope['title'];
			if ( ! is_string( $component ) || ! in_array( $component, array( 'groups', 'activity' ), true ) || ! is_int( $group_id ) || $group_id < 0 || ! is_string( $title ) ) return self::unavailable();
			if ( ( 'groups' === $component && 0 === $group_id ) || ( 'activity' === $component && 0 !== $group_id ) ) return self::unavailable();
			if ( '' === $title ) continue;
			$labels[] = 'topic|' . $component . '|' . $group_id . '|' . $title;
		}
		$labels = array_values( array_unique( $labels, SORT_STRING ) );
		sort( $labels, SORT_STRING );
		return $labels;
	}

	/** @param mixed $result @return WP_Error */
	private static function release_error( $result ) {
		$data = is_wp_error( $result ) ? $result->get_error_data() : array();
		if ( ! is_array( $data ) ) $data = array();
		if ( is_array( $result ) ) $data['operation_result'] = $result;
		$data['status'] = 503;
		$data['retryable'] = false;
		$data['reconciliation_required'] = true;
		$data['thread_fence_release_failed'] = true;
		return new WP_Error( 'activity_thread_release_failed', 'The activity operation requires reconciliation before another attempt.', $data );
	}

	/**
	 * Reject stale root/parent assignments using BuddyPress's ordinary save veto.
	 * Bool callers still receive false; WP_Error callers retain finite diagnostics.
	 * @param object $activity BuddyPress activity about to be saved.
	 */
	public static function guard_save( $activity ) {
		if ( empty( $activity->id ) && 'activity_comment' !== (string) $activity->type ) return;
		try {
			global $wpdb;
			$bp = buddypress();
			if ( empty( $bp->activity->table_name ) ) throw new RuntimeException();
			$fence = new self( $wpdb, $bp->activity->table_name );
			$existing = empty( $activity->id ) ? null : $fence->read_activity( (int) $activity->id );
			if ( ! empty( $activity->id ) && null === $existing ) {
				self::veto( $activity, self::conflict() );
				return;
			}
			$root_id = $existing
				? ( 'activity_comment' === $existing['type'] ? (int) $existing['item_id'] : (int) $existing['id'] )
				: (int) $activity->item_id;
			$error = $root_id <= 0 ? self::conflict() : $fence->acquire( (string) $root_id, true );
			if ( is_wp_error( $error ) ) {
				self::veto( $activity, $error );
				return;
			}
			$root = $fence->read_activity( $root_id );
			if ( null === $root || 'activity_comment' === $root['type'] ) {
				self::veto( $activity, self::conflict() );
				return;
			}
			if ( $existing ) {
				$current = $fence->read_activity( (int) $activity->id );
				if ( null === $current ) {
					self::veto( $activity, self::conflict() );
					return;
				}
				foreach ( array( 'type', 'component', 'item_id', 'secondary_item_id' ) as $field ) {
					if ( (string) $current[$field] !== (string) $activity->$field ) {
						self::veto( $activity, self::conflict() );
						return;
					}
				}
			}
			if ( 'activity_comment' === (string) $activity->type ) {
				$parent = $fence->read_activity( (int) $activity->secondary_item_id );
				if ( null === $parent || (int) $activity->item_id !== $root_id
					|| ( (int) $parent['id'] !== $root_id && ( 'activity_comment' !== $parent['type'] || (int) $parent['item_id'] !== $root_id ) ) ) {
					self::veto( $activity, self::conflict() );
					return;
				}
				// Every BuddyPress save passes here, including Nouveau AJAX and
				// other bp_activity_new_comment() callers that never consult the
				// reply rule. For a new reply, the author must be able to take
				// part in the root thread; the participation rule returns true
				// for non-course roots, so ordinary replies are unaffected.
				if ( empty( $activity->id )
					&& function_exists( 'iarf_user_can_participate_in_activity' )
					&& ! iarf_user_can_participate_in_activity( $root_id, (int) ( $activity->user_id ?? 0 ) ) ) {
					self::veto( $activity, new WP_Error( 'discussion_read_only', 'You can read this discussion but not take part in it.', array( 'status' => 403 ) ) );
					return;
				}
				$activity->hide_sitewide = (int) $root['hide_sitewide'];
			}
		} catch ( Throwable $error ) {
			self::veto( $activity, self::unavailable() );
		}
	}

	/** @param object $activity @param WP_Error $error */
	private static function veto( $activity, $error ) {
		if ( isset( $activity->errors ) && is_wp_error( $activity->errors ) ) {
			$activity->errors->add( $error->get_error_code(), $error->get_error_message(), $error->get_error_data() );
		}
		// Core tests component after before_save even for its legacy bool convention.
		$activity->component = '';
	}

	/**
	 * @phpstan-impure Each call observes current mutable database state.
	 * @param int $id
	 * @return array<string,mixed>|null
	 */
	private function read_activity( $id ) {
		$this->database->last_error = '';
		$sql = $this->database->prepare(
			'SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM %i WHERE id=%d FOR UPDATE',
			$this->activity_table, $id
		);
		if ( ! is_string( $sql ) || '' !== $this->database->last_error ) throw new RuntimeException();
		$row = $this->database->get_row( $sql, ARRAY_A );
		if ( ! is_string( $this->database->last_error ) || '' !== $this->database->last_error || ( null !== $row && ! is_array( $row ) ) ) throw new RuntimeException();
		if ( is_array( $row ) && count( array_intersect( array_keys( $row ), array( 'id', 'type', 'component', 'item_id', 'secondary_item_id', 'hide_sitewide' ) ) ) !== 6 ) throw new RuntimeException();
		return $row;
	}

	/** @param string $label @return string */
	private function key( string $label ) {
		return spl_object_id( $this->database ) . ':' . $this->activity_table . ':' . $label;
	}

	/** @param string $label @param bool $request @return true|WP_Error */
	private function acquire( string $label, $request ) {
		$key = $this->key( $label );
		try {
			if ( ! isset( self::$held[$key] ) ) {
				if ( preg_match( '/^resource\|([a-z0-9_-]+)\|([1-9][0-9]*)$/D', $label, $resource ) ) {
					$name = self::resource_lock_name( $this->database, $resource[1], (int) $resource[2] );
				} else {
					$name = 'iarf-act-' . substr( hash( 'sha256', $this->activity_table . '|' . $label ), 0, 48 );
				}
				$this->database->last_error = '';
				$sql = $this->database->prepare( 'SELECT GET_LOCK(%s,0)', $name );
				if ( ! is_string( $sql ) || '' !== $this->database->last_error ) return self::unavailable();
				try {
					$value = $this->database->get_var( $sql );
					$acknowledged = in_array( $value, array( 1, '1' ), true ) && '' === $this->database->last_error;
					if ( in_array( $value, array( 0, '0' ), true ) && '' === $this->database->last_error ) return self::busy();
				} catch ( Throwable $error ) {
					$acknowledged = false;
				}
				// A failed acknowledgement can still own the lock; independently observe it.
				self::$held[$key] = array( 'database' => $this->database, 'name' => $name, 'connection' => 0, 'refs' => 0, 'request' => false );
				$owner = self::owner( $this->database, $name );
				if ( ! $acknowledged || ! $owner || $owner['connection'] <= 0 || $owner['owner'] !== $owner['connection'] ) {
					self::release( $key );
					return self::unavailable();
				}
				self::$held[$key]['connection'] = $owner['connection'];
			} else {
				$owner = self::owner( $this->database, self::$held[$key]['name'] );
				if ( ! $owner || $owner['owner'] !== self::$held[$key]['connection'] || $owner['connection'] !== $owner['owner'] ) return self::unavailable();
			}
			if ( $request ) self::$held[$key]['request'] = true;
			else self::$held[$key]['refs']++;
			return true;
		} catch ( Throwable $error ) {
			if ( isset( self::$held[$key] ) && 0 === self::$held[$key]['connection'] ) self::release( $key );
			return self::unavailable();
		}
	}

	/** @param object $database @param string $name @return array{owner:int|null,connection:int}|null */
	private static function owner( $database, $name ) {
		$database->last_error = '';
		$sql = $database->prepare( 'SELECT IS_USED_LOCK(%s) AS owner,CONNECTION_ID() AS connection', $name );
		if ( ! is_string( $sql ) || '' !== $database->last_error ) return null;
		$row = $database->get_row( $sql, ARRAY_A );
		if ( '' !== $database->last_error || ! is_array( $row ) || ! isset( $row['connection'] ) || ! array_key_exists( 'owner', $row ) ) return null;
		return array( 'owner' => null === $row['owner'] ? null : (int) $row['owner'], 'connection' => (int) $row['connection'] );
	}

	/** @param string $key @return bool */
	private static function release_scope( $key ) {
		if ( ! isset( self::$held[$key] ) ) return false;
		self::$held[$key]['refs']--;
		if ( self::$held[$key]['refs'] > 0 || self::$held[$key]['request'] ) return true;
		return self::release( $key );
	}

	/** @param string $key @return bool */
	private static function release( $key ) {
		$entry = self::$held[$key];
		try {
			$owner = self::owner( $entry['database'], $entry['name'] );
			if ( 0 === $entry['connection'] && $owner && $owner['connection'] > 0 && $owner['owner'] === $owner['connection'] ) {
				$entry['connection'] = $owner['connection'];
				self::$held[$key]['connection'] = $owner['connection'];
			}
			if ( ! $owner || $owner['connection'] !== $entry['connection'] || $owner['owner'] !== $entry['connection'] ) {
				if ( $owner && $owner['owner'] !== $owner['connection'] ) unset( self::$held[$key] );
				return false;
			}
			$entry['database']->last_error = '';
			$sql = $entry['database']->prepare( 'SELECT RELEASE_LOCK(%s)', $entry['name'] );
			if ( ! is_string( $sql ) || '' !== $entry['database']->last_error ) return false;
			$value = $entry['database']->get_var( $sql );
			$ok = in_array( $value, array( 1, '1' ), true ) && '' === $entry['database']->last_error;
			$owner = self::owner( $entry['database'], $entry['name'] );
			if ( $owner && $owner['owner'] !== $owner['connection'] ) unset( self::$held[$key] );
			return $ok && null !== $owner && $owner['owner'] !== $owner['connection'];
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/** Cleanup only this module's request leases; never close borrowed transactions. */
	public static function release_request( $shutdown = false ) {
		foreach ( array_keys( self::$held ) as $key ) {
			if ( ! $shutdown && self::$held[$key]['refs'] > 0 ) continue;
			if ( ! self::release( $key ) ) error_log( 'iarf-network: activity thread fence release requires reconciliation.' );
		}
	}

	/** @return WP_Error */
	private static function unavailable() {
		return new WP_Error( 'activity_thread_unavailable', 'Could not verify the activity thread operation.', array( 'status' => 503, 'retryable' => false ) );
	}
	/** @return WP_Error */
	private static function busy() {
		return new WP_Error( 'activity_thread_busy', 'Another operation is changing this activity thread.', array( 'status' => 409, 'retryable' => true ) );
	}
	/** @return WP_Error */
	private static function conflict() {
		return new WP_Error( 'activity_thread_changed', 'The reply or its parent has changed. Reload the thread before continuing.', array( 'status' => 409, 'retryable' => false ) );
	}
}
