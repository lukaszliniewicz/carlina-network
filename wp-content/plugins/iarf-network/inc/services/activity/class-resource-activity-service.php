<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-activity-mutation-coordinator.php';

/** Linked resource-card admission and checked metadata; never controls a transaction. */
final class IARF_Resource_Activity_Service {
	private $db;
	private $activity;
	private $meta;
	private $fence;
	private $coordinator;
	private static $factories = array();
	private static $save_hook_registered = false;

	private function __construct( $database, $activity_table, $meta_table ) {
		$this->db = $database;
		$this->activity = $activity_table;
		$this->meta = $meta_table;
		$this->fence = new IARF_Activity_Thread_Fence( $database, $activity_table );
		$this->coordinator = new IARF_Activity_Mutation_Coordinator( $database, $activity_table, $meta_table );
	}

	private static function current() {
		global $wpdb;
		$bp = function_exists( 'buddypress' ) ? buddypress() : null;
		if ( ! is_object( $wpdb ) || empty( $bp->activity->table_name ) || empty( $bp->activity->table_name_meta ) ) {
			return new WP_Error( 'activity_unavailable', 'Activity publishing is unavailable.', array( 'status' => 500 ) );
		}
		return new self( $wpdb, $bp->activity->table_name, $bp->activity->table_name_meta );
	}

	private static function failure( $activity_id, $stage = 'metadata' ) {
		return new WP_Error( 'resource_activity_projection_failed', 'The resource activity needs reconciliation before another attempt.', array(
			'status' => 503, 'retryable' => false, 'activity_id' => (int) $activity_id,
			'reconciliation_required' => true, 'reconciliation_stage' => $stage,
		) );
	}

	/** @param mixed $diagnostic */
	private function clean( $diagnostic ) { return is_string( $diagnostic ) && '' === $diagnostic; }

	private function prepared( $format, ...$args ) {
		$this->db->last_error = '';
		$sql = $this->db->prepare( $format, ...$args );
		if ( ! is_string( $sql ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		return $sql;
	}

	/** Fresh rows, including duplicate keys; cached BP metadata cannot verify a write. @phpstan-impure */
	private function meta_rows( $activity_id, $key ) {
		$sql = $this->prepared( 'SELECT meta_value FROM %i WHERE activity_id=%d AND meta_key=%s ORDER BY id FOR UPDATE', $this->meta, $activity_id, $key );
		$this->db->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table and scalar bindings are checked immediately above.
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		foreach ( $rows as $row ) if ( ! is_array( $row ) || ! array_key_exists( 'meta_value', $row ) ) throw new RuntimeException();
		return $rows;
	}

	private function scalar_meta( $activity_id, $key ) {
		$rows = $this->meta_rows( $activity_id, $key );
		$value = $rows ? (string) $rows[0]['meta_value'] : '';
		foreach ( $rows as $row ) if ( (string) $row['meta_value'] !== $value ) throw new RuntimeException();
		return $value;
	}

	/** Read one scalar from fresh rows; conflicting duplicates are unavailable. */
	public static function read_meta( $activity_id, $key ) {
		$owner = self::current();
		if ( is_wp_error( $owner ) ) return $owner;
		if ( ! is_int( $activity_id ) || $activity_id <= 0 || ! is_string( $key ) || '' === $key ) return self::failure( $activity_id );
		try { return $owner->scalar_meta( $activity_id, $key ); }
		catch ( Throwable $error ) { return self::failure( $activity_id ); }
	}

	/** Null deletes; matching readback accepts WordPress's unchanged-value false result. */
	public static function write_meta( $activity_id, $key, $value ) {
		$owner = self::current();
		if ( is_wp_error( $owner ) ) return $owner;
		if ( ! is_int( $activity_id ) || $activity_id <= 0 || ! is_string( $key ) || '' === $key || ( null !== $value && ! is_scalar( $value ) ) ) return self::failure( $activity_id );
		$clear_meta_filter = function_exists( 'has_filter' ) && false === has_filter( 'query', 'bp_filter_metaid_column_name' );
		try {
			$owner->db->last_error = '';
			if ( null === $value ) bp_activity_delete_meta( $activity_id, $key );
			else bp_activity_update_meta( $activity_id, $key, wp_slash( $value ) );
			if ( ! $owner->clean( $owner->db->last_error ?? null ) ) return self::failure( $activity_id );
			$rows = $owner->meta_rows( $activity_id, $key );
			if ( null === $value ) return $rows ? self::failure( $activity_id ) : true;
			if ( ! $rows ) return self::failure( $activity_id );
			foreach ( $rows as $row ) if ( (string) $row['meta_value'] !== (string) $value ) return self::failure( $activity_id );
			return true;
		} catch ( Throwable $error ) { return self::failure( $activity_id ); }
		finally {
			// BP's wrapper lacks finally cleanup when metadata hooks/queries throw.
			if ( $clear_meta_filter && function_exists( 'remove_filter' ) ) remove_filter( 'query', 'bp_filter_metaid_column_name' );
		}
	}

	private function lookup( $type, $resource_id ) {
		$sql = $this->prepared( 'SELECT id FROM %i WHERE type=%s AND secondary_item_id=%d AND is_spam=0 ORDER BY id ASC LIMIT 1 FOR UPDATE', $this->activity, $type, $resource_id );
		$this->db->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed lookup with checked table/type/resource bindings.
		$id = $this->db->get_var( $sql );
		if ( ! $this->clean( $this->db->last_error ?? null ) || ( null !== $id && ! preg_match( '/^[1-9][0-9]*$/', (string) $id ) ) ) throw new RuntimeException();
		return null === $id ? 0 : (int) $id;
	}

	private function source( $id, $type, $resource_id ) {
		$sql = $this->prepared( 'SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM %i WHERE id=%d FOR UPDATE', $this->activity, $id );
		$this->db->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Exact source lookup with checked bindings.
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) || count( $rows ) !== 1 ) throw new RuntimeException();
		$row = $rows[0];
		if ( ! is_array( $row ) || count( array_intersect( array_keys( $row ), array( 'id', 'type', 'component', 'item_id', 'secondary_item_id', 'hide_sitewide' ) ) ) !== 6 || (int) $row['id'] !== $id || $row['type'] !== $type || (int) $row['secondary_item_id'] !== $resource_id || 'activity_comment' === $row['type'] ) throw new RuntimeException();
		return $row;
	}

	private static function context_error( $result, $type, $resource_id, $activity_id ) {
		if ( ! is_wp_error( $result ) ) return $result;
		$data = $result->get_error_data();
		if ( ! is_array( $data ) ) $data = array();
		$data['resource_type'] = $type;
		$data['resource_id'] = $resource_id;
		if ( $activity_id > 0 ) $data['activity_id'] = $activity_id;
		return new WP_Error( $result->get_error_code(), $result->get_error_message(), $data );
	}

	private function resource( $type, $resource_id, callable $callback ) {
		$held = $this->fence->hold_resource( $type, $resource_id );
		if ( is_wp_error( $held ) ) return self::context_error( $held, $type, $resource_id, 0 );
		// Resource -> topic -> sorted roots. Request leases cover borrowed writes too.
		return $this->fence->run_resource( $type, $resource_id, $callback );
	}

	/** Create or adopt one card; all supported creators share mandatory resource admission. */
	public static function ensure( $args ) {
		if ( ! is_array( $args ) ) return new WP_Error( 'invalid_resource_activity', 'Activity type and resource ID are required.', array( 'status' => 400 ) );
		$type = sanitize_key( $args['type'] ?? '' );
		$resource_id = (int) ( $args['secondary_item_id'] ?? 0 );
		if ( '' === $type || $resource_id <= 0 || 'activity_comment' === $type ) return new WP_Error( 'invalid_resource_activity', 'Activity type and resource ID are required.', array( 'status' => 400 ) );
		$owner = self::current();
		if ( is_wp_error( $owner ) ) return $owner;
		$activity_id = 0;
		try {
			$result = $owner->resource( $type, $resource_id, function () use ( $owner, $args, $type, $resource_id, &$activity_id ) {
				$activity_id = $owner->lookup( $type, $resource_id );
				$title = ! empty( $args['iarf_topic_title'] ) ? trim( sanitize_text_field( $args['iarf_topic_title'] ) ) : null;
				$finish = function () use ( $args, &$activity_id ) {
					foreach ( array( 'iarf_topic_title', 'iarf_activity_tags' ) as $key ) {
						if ( empty( $args[$key] ) ) continue;
						$value = 'iarf_topic_title' === $key ? trim( sanitize_text_field( $args[$key] ) ) : '';
						if ( 'iarf_activity_tags' === $key ) {
							$tags = is_array( $args[$key] ) ? $args[$key] : array( $args[$key] );
							$tags = array_values( array_unique( array_filter( array_map( 'sanitize_key', $tags ) ) ) );
							if ( ! $tags ) continue;
							$value = implode( ',', $tags );
						}
						$saved = self::write_meta( $activity_id, $key, $value );
						if ( is_wp_error( $saved ) ) return $saved;
					}
					return $activity_id;
				};
				if ( $activity_id > 0 ) {
					return $owner->coordinator->run_for_activity( $activity_id, function () use ( $owner, $type, $resource_id, &$activity_id, $finish, $args, $title ) {
						$source = $owner->source( $activity_id, $type, $resource_id );
						if ( ( isset( $args['component'] ) && sanitize_key( $args['component'] ) !== $source['component'] ) || ( isset( $args['item_id'] ) && (int) $args['item_id'] !== (int) $source['item_id'] ) ) return new WP_Error( 'resource_activity_changed', 'The resource activity context changed. Reconcile it before retrying.', array( 'status' => 409, 'retryable' => false, 'reconciliation_required' => true ) );
						$old_title = $owner->scalar_meta( $activity_id, 'iarf_topic_title' );
						$result = $finish();
						if ( is_wp_error( $result ) ) return $result;
						$result = $owner->index( $activity_id );
						if ( is_wp_error( $result ) ) return $result;
						if ( '' !== $old_title && null !== $title && $old_title !== $title && function_exists( 'iarf_recalculate_topic_index' ) ) {
							$result = iarf_recalculate_topic_index( $old_title, 'groups' === $source['component'] ? (int) $source['item_id'] : 0 );
							if ( is_wp_error( $result ) ) return $result;
						}
						if ( ! empty( $args['ensure_activity_delivery'] ) ) $result = self::dispatch( $activity_id );
						return is_wp_error( $result ) ? $result : $activity_id;
					}, $title, true, true );
				}
				if ( ! function_exists( 'bp_activity_add' ) ) return new WP_Error( 'activity_unavailable', 'Activity publishing is unavailable.', array( 'status' => 500 ) );
				$component = sanitize_key( $args['component'] ?? 'activity' );
				$group_id = 'groups' === $component ? (int) ( $args['item_id'] ?? 0 ) : 0;
				$create = function () use ( $owner, $args, $type, $resource_id, $component, &$activity_id, $finish ) {
					// Fresh lookup follows topic admission; never adopt a different tuple.
					if ( $owner->lookup( $type, $resource_id ) > 0 ) return new WP_Error( 'resource_activity_changed', 'The resource activity changed. Reload before retrying.', array( 'status' => 409, 'retryable' => false ) );
					$created = $owner->create_primary( array(
						'user_id' => isset( $args['user_id'] ) ? (int) $args['user_id'] : get_current_user_id(),
						'action' => wp_kses_post( $args['action'] ?? '' ), 'content' => wp_kses_post( $args['content'] ?? '' ),
						'component' => $component, 'type' => $type, 'item_id' => (int) ( $args['item_id'] ?? 0 ),
						'secondary_item_id' => $resource_id, 'hide_sitewide' => ! empty( $args['hide_sitewide'] ),
					) );
					if ( is_wp_error( $created ) ) {
						$data = $created->get_error_data();
						$activity_id = is_array( $data ) ? (int) ( $data['activity_id'] ?? 0 ) : 0;
						return $created;
					}
					if ( ! is_int( $created ) || $created <= 0 ) return new WP_Error( 'activity_publish_failed', 'Could not publish the resource activity.', array( 'status' => 500 ) );
					$activity_id = $created;
					$source = $owner->source( $activity_id, $type, $resource_id );
					if ( $source['component'] !== $component || (int) $source['item_id'] !== (int) ( $args['item_id'] ?? 0 ) ) return self::failure( $activity_id, 'activity' );
					$held = $owner->fence->hold_root( $activity_id );
					if ( is_wp_error( $held ) ) return $held;
					$result = $finish();
					if ( is_wp_error( $result ) ) return $result;
					$result = $owner->index( $activity_id );
					if ( is_wp_error( $result ) ) return $result;
					$result = self::dispatch( $activity_id );
					return is_wp_error( $result ) ? $result : $activity_id;
				};
				if ( null !== $title && '' !== $title ) {
					if ( ! in_array( $component, array( 'groups', 'activity' ), true ) || ( 'groups' === $component && $group_id <= 0 ) ) return new WP_Error( 'invalid_resource_activity', 'The resource topic context is invalid.', array( 'status' => 400 ) );
					return $owner->coordinator->run_for_topic( $group_id, $title, $create, true );
				}
				return $create();
			} );
		} catch ( Throwable $error ) { $result = self::failure( $activity_id, 'activity' ); }
		return self::context_error( $result, $type, $resource_id, $activity_id );
	}

	/** Hold a new root before metadata-producing after-save hooks continue. */
	public static function admit_created_root( $activity ) {
		foreach ( array_reverse( self::$factories ) as $scope ) {
			if ( ! self::matches_factory( $activity, $scope ) ) continue;
			$scope->activity_id = (int) ( $activity->id ?? 0 );
			if ( $scope->activity_id <= 0 ) throw new RuntimeException();
			$result = $scope->owner->fence->hold_root( $scope->activity_id );
			if ( is_wp_error( $result ) ) throw new RuntimeException();
			return;
		}
	}

	private static function matches_factory( $activity, $scope ) {
		return is_object( $activity ) && (string) ( $activity->type ?? '' ) === $scope->type
			&& (int) ( $activity->secondary_item_id ?? 0 ) === $scope->resource_id
			&& (string) ( $activity->component ?? '' ) === $scope->component
			&& (int) ( $activity->item_id ?? 0 ) === $scope->item_id;
	}

	/** Mention scheduling waits for the resource factory's checked metadata. */
	public static function defer_mention_scan( $activity ) {
		foreach ( self::$factories as $scope ) if ( self::matches_factory( $activity, $scope ) ) return true;
		return false;
	}

	private function create_primary( $args ) {
		if ( ! self::$save_hook_registered ) {
			add_action( 'bp_activity_after_save', array( self::class, 'admit_created_root' ), 1, 1 );
			self::$save_hook_registered = true;
		}
		$scope = (object) array( 'owner' => $this, 'type' => $args['type'], 'resource_id' => $args['secondary_item_id'], 'component' => $args['component'], 'item_id' => $args['item_id'], 'activity_id' => 0 );
		self::$factories[] = $scope;
		try { return bp_activity_add( $args ); }
		catch ( Throwable $error ) { return self::failure( $scope->activity_id, 'activity' ); }
		finally { array_pop( self::$factories ); }
	}

	private function index( $activity_id ) {
		if ( ! function_exists( 'iarf_trigger_index_sync_for_activity' ) ) return true;
		$this->db->last_error = '';
		$result = iarf_trigger_index_sync_for_activity( $activity_id );
		return is_wp_error( $result ) || ! $this->clean( $this->db->last_error ?? null ) ? self::failure( $activity_id, 'index' ) : true;
	}

	public static function sync( $type, $resource_id, $args ) {
		$type = sanitize_key( $type ); $resource_id = (int) $resource_id;
		if ( '' === $type || $resource_id <= 0 || ! class_exists( 'BP_Activity_Activity' ) ) return 0;
		$owner = self::current();
		if ( is_wp_error( $owner ) ) return $owner;
		$activity_id = 0;
		try {
			$result = $owner->resource( $type, $resource_id, function () use ( $owner, $type, $resource_id, $args, &$activity_id ) {
				$activity_id = $owner->lookup( $type, $resource_id );
				if ( ! $activity_id ) return 0;
				$title = array_key_exists( 'iarf_topic_title', $args ) ? trim( sanitize_text_field( $args['iarf_topic_title'] ) ) : null;
				return $owner->coordinator->run_for_activity( $activity_id, function () use ( $owner, $type, $resource_id, $args, &$activity_id, $title ) {
					$source = $owner->source( $activity_id, $type, $resource_id );
					$activity = new BP_Activity_Activity( $activity_id );
					foreach ( array( 'id', 'type', 'component', 'item_id', 'secondary_item_id' ) as $field ) if ( (string) ( $activity->$field ?? '' ) !== (string) $source[$field] ) return self::failure( $activity_id, 'activity' );
					$old_title = $owner->scalar_meta( $activity_id, 'iarf_topic_title' );
					$old_group = 'groups' === $source['component'] ? (int) $source['item_id'] : 0;
					foreach ( array( 'action', 'content', 'component', 'item_id', 'hide_sitewide', 'user_id' ) as $field ) {
						if ( ! array_key_exists( $field, $args ) ) continue;
						$value = in_array( $field, array( 'action', 'content' ), true ) ? wp_kses_post( $args[$field] ) : ( 'user_id' === $field ? (int) $args[$field] : $args[$field] );
						if ( in_array( $field, array( 'component', 'item_id' ), true ) && (string) $value !== (string) $source[$field] ) return new WP_Error( 'resource_activity_changed', 'The resource activity context changed. Reconcile it before retrying.', array( 'status' => 409, 'retryable' => false, 'reconciliation_required' => true ) );
						$activity->$field = $value;
					}
					try { $saved = $activity->save(); } catch ( Throwable $error ) { $saved = false; }
					if ( true !== $saved ) return new WP_Error( 'resource_activity_save_failed', 'The linked resource activity could not be updated. Reconcile it before retrying.', array( 'status' => 503, 'retryable' => false, 'reconciliation_required' => true, 'reconciliation_stage' => 'activity' ) );
					if ( null !== $title ) {
						$result = self::write_meta( $activity_id, 'iarf_topic_title', '' === $title ? null : $title );
						if ( is_wp_error( $result ) ) return $result;
					}
					$result = $owner->index( $activity_id );
					if ( is_wp_error( $result ) ) return $result;
					if ( '' !== $old_title && null !== $title && $old_title !== $title && function_exists( 'iarf_recalculate_topic_index' ) ) {
						$owner->db->last_error = '';
						$result = iarf_recalculate_topic_index( $old_title, $old_group );
						if ( is_wp_error( $result ) || ! $owner->clean( $owner->db->last_error ?? null ) ) return self::failure( $activity_id, 'index' );
					}
					return $activity_id;
				}, $title, true, true );
			} );
		} catch ( Throwable $error ) { $result = self::failure( $activity_id, 'activity' ); }
		return self::context_error( $result, $type, $resource_id, $activity_id );
	}

	/** Existing delivery marker remains replay authority; no external effect rollback. */
	public static function dispatch( $activity_id ) {
		$activity_id = (int) $activity_id;
		if ( $activity_id <= 0 ) return null;
		$owner = self::current();
		if ( is_wp_error( $owner ) ) return $owner;
		try {
			if ( $owner->scalar_meta( $activity_id, '_iarf_new_activity_dispatched' ) ) return true;
			if ( function_exists( 'iarf_schedule_mention_scan' ) ) iarf_schedule_mention_scan( $activity_id );
			do_action( 'iarf_new_activity', $activity_id );
			return self::write_meta( $activity_id, '_iarf_new_activity_dispatched', '1' );
		} catch ( Throwable $error ) { return self::failure( $activity_id, 'delivery' ); }
	}
}
