<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-activity-mutation-coordinator.php';

/** Translate BuddyPress's REST/boolean veto conventions into shared write admission. */
final class IARF_Activity_BuddyPress_Write_Adapter {
	public static function register_hooks() {
		add_filter( 'bp_rest_activity_create_item_permissions_check', array( self::class, 'create_permission' ), PHP_INT_MAX, 2 );
		add_filter( 'bp_rest_activity_update_item_permissions_check', array( self::class, 'existing_permission' ), PHP_INT_MAX, 2 );
		add_filter( 'bp_rest_activity_delete_item_permissions_check', array( self::class, 'existing_permission' ), PHP_INT_MAX, 2 );
		add_filter( 'bp_rest_activity_update_favorite_permissions_check', array( self::class, 'favorite_permission' ), PHP_INT_MAX, 2 );
		add_filter( 'bp_activity_delete_comment_pre', array( self::class, 'comment_delete' ), PHP_INT_MAX, 4 );
		add_action( 'wp_ajax_activity_mark_fav', array( self::class, 'favorite_ajax_guard' ), 0 );
		add_action( 'bp_actions', array( self::class, 'favorite_legacy_guard' ), 9 );
	}
	private static function coordinator() {
		global $wpdb;
		$bp = buddypress();
		return new IARF_Activity_Mutation_Coordinator( $wpdb, $bp->activity->table_name, $bp->activity->table_name_meta );
	}
	private static function fence() {
		global $wpdb;
		return new IARF_Activity_Thread_Fence( $wpdb, buddypress()->activity->table_name );
	}
	private static function forbidden() {
		return new WP_Error( 'rest_forbidden', 'You cannot change this activity.', array( 'status' => 403 ) );
	}
	/**
	 * The course-tag posting rule for BuddyPress REST writes, reached through
	 * the activity service so the matching lives in one place. The sanitised
	 * tag value that would be saved is checked, as on the create path. With
	 * course tags present and no reachable checker, fail closed.
	 */
	private static function course_posting_allowed( $tags, $user_id ) {
		if ( null === $tags || '' === $tags || array() === $tags ) return true;
		if ( ! class_exists( 'IARF_Activity_Service' ) ) return false;
		$service = new IARF_Activity_Service();
		$tags_string = is_array( $tags ) ? implode( ',', $tags ) : (string) $tags;
		if ( function_exists( 'sanitize_text_field' ) ) $tags_string = sanitize_text_field( $tags_string );
		return $service->user_can_post_to_course_discussions( $tags_string, (int) $user_id );
	}
	private static function course_posting_refusal() {
		return new WP_Error( 'rest_forbidden', 'You do not have permission to post in this discussion.', array( 'status' => 403 ) );
	}
	/** @param mixed $diagnostic */
	private static function clean( $diagnostic ) { return is_string( $diagnostic ) && '' === $diagnostic; }
	/** Fresh scalar readback, including duplicate metadata rows. @phpstan-impure */
	private static function topic( $id ) {
		global $wpdb;
		$wpdb->last_error = '';
		$sql = $wpdb->prepare( 'SELECT meta_value FROM %i WHERE activity_id=%d AND meta_key=%s ORDER BY id FOR UPDATE', buddypress()->activity->table_name_meta, $id, 'iarf_topic_title' );
		if ( ! is_string( $sql ) || ! self::clean( $wpdb->last_error ?? null ) ) throw new RuntimeException();
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed statement above binds the table and scalar values; preparation is checked.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || ! self::clean( $wpdb->last_error ?? null ) ) throw new RuntimeException();
		$title = $rows ? (string) $rows[0]['meta_value'] : '';
		foreach ( $rows as $row ) if ( (string) $row['meta_value'] !== $title ) throw new RuntimeException();
		return $title;
	}

	/** Permission filters, unlike pre_insert_value, can return WP_Error before SQL. */
	public static function create_permission( $allowed, $request ) {
		if ( true !== $allowed ) return $allowed;
		try {
			$type = (string) ( $request->get_param( 'type' ) ?: 'activity_update' );
			$primary = (int) $request->get_param( 'primary_item_id' );
			if ( 'activity_comment' === $type ) {
				$parent = (int) $request->get_param( 'secondary_item_id' ) ?: $primary;
				$title = $request->get_param( 'iarf_topic_title' );
				$result = self::coordinator()->run_for_reply( $primary, $parent, static function () use ( $primary, $parent, $title ) {
					$activity = new BP_Activity_Activity( $parent );
					if ( function_exists( 'iarf_user_can_reply_to_activity' ) && ! iarf_user_can_reply_to_activity( $activity, get_current_user_id() ) ) return self::forbidden();
					if ( is_string( $title ) && trim( sanitize_text_field( $title ) ) !== self::topic( $primary ) ) return new WP_Error( 'reply_topic_inherited', 'Replies inherit their root topic.', array( 'status' => 409, 'retryable' => false, 'root_id' => $primary ) );
					return self::fence()->hold_root( $primary );
				} );
				return is_wp_error( $result ) ? $result : $allowed;
			}
			// A root post created through BuddyPress REST must not gain course
			// tags the author may only read: check before anything is saved.
			if ( ! self::course_posting_allowed( $request->get_param( 'tags' ), get_current_user_id() ) ) return self::course_posting_refusal();
			$title = $request->get_param( 'iarf_topic_title' );
			if ( ! is_string( $title ) || '' === $title ) return $allowed;
			$component = (string) ( $request->get_param( 'component' ) ?: 'activity' );
			$group_id = 'groups' === $component ? $primary : 0;
			if ( 'activity_update' === $type && null !== $request->get_param( 'primary_item_id' ) && function_exists( 'bp_is_active' ) && bp_is_active( 'groups' ) ) $group_id = $primary;
			$result = self::fence()->hold_topics( array( array( 'component' => $group_id > 0 ? 'groups' : 'activity', 'group_id' => $group_id, 'title' => trim( sanitize_text_field( $title ) ) ) ) );
			return is_wp_error( $result ) ? $result : $allowed;
		} catch ( Throwable $error ) {
			return new WP_Error( 'activity_thread_unavailable', 'Could not verify activity creation.', array( 'status' => 503, 'retryable' => false ) );
		}
	}

	/** Fresh authorization follows admission and cache invalidation. */
	public static function existing_permission( $allowed, $request ) {
		if ( true !== $allowed ) return $allowed;
		try {
			if ( ! self::course_posting_allowed( $request->get_param( 'tags' ), get_current_user_id() ) ) return self::course_posting_refusal();
			$topic = $request->get_param( 'iarf_topic_title' );
			$topic = is_string( $topic ) ? trim( sanitize_text_field( $topic ) ) : null;
			$result = self::coordinator()->hold_for_activity( (int) $request->get_param( 'id' ), true, $topic );
			if ( is_wp_error( $result ) ) return $result;
			$activity = new BP_Activity_Activity( (int) $request->get_param( 'id' ) );
			if ( empty( $activity->id ) || ! bp_activity_user_can_delete( $activity ) ) return self::forbidden();
			if ( 'activity_comment' === $activity->type && null !== $topic && $topic !== self::topic( (int) $activity->item_id ) ) return new WP_Error( 'reply_topic_inherited', 'Replies inherit their root topic.', array( 'status' => 409, 'retryable' => false, 'root_id' => (int) $activity->item_id ) );
			return $allowed;
		} catch ( Throwable $error ) {
			return new WP_Error( 'activity_thread_unavailable', 'Could not verify activity mutation.', array( 'status' => 503, 'retryable' => false ) );
		}
	}

	/**
	 * BuddyPress toggles a favorite on POST, so the permission check cannot tell
	 * adding from removing. Decide from the same favorites list BuddyPress itself
	 * toggles on (`bp_activity_get_user_favorites()`): adding a like is taking
	 * part and read-only course staff may not; removing an existing like stays
	 * allowed because it only removes a trace. Prior denials stand untouched.
	 */
	public static function favorite_permission( $allowed, $request ) {
		if ( true !== $allowed ) return $allowed;
		try {
			$activity_id = (int) $request->get_param( 'id' );
			$user_id = get_current_user_id();
			if ( $activity_id <= 0 || $user_id <= 0 ) return $allowed;
			$favorites = function_exists( 'bp_activity_get_user_favorites' )
				? array_map( 'intval', (array) bp_activity_get_user_favorites( $user_id ) )
				: array();
			if ( in_array( $activity_id, $favorites, true ) ) return $allowed;
			if ( function_exists( 'iarf_user_can_participate_in_activity' ) && ! iarf_user_can_participate_in_activity( $activity_id, $user_id ) ) {
				return new WP_Error( 'discussion_read_only', 'You can read this discussion but not take part in it.', array( 'status' => 403 ) );
			}
			return $allowed;
		} catch ( Throwable $error ) {
			return new WP_Error( 'activity_thread_unavailable', 'Could not verify activity mutation.', array( 'status' => 503, 'retryable' => false ) );
		}
	}

	/**
	 * Nouveau's add-only AJAX favorite (`activity_mark_fav`) runs its handler at
	 * priority 10 after its own nonce check; refuse read-only course participation
	 * first. A missing or invalid nonce is left for that handler to refuse.
	 */
	public static function favorite_ajax_guard() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'bp_nouveau_activity' ) ) return;
		$activity_id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$user_id = get_current_user_id();
		if ( $activity_id > 0 && $user_id > 0 && function_exists( 'iarf_user_can_participate_in_activity' ) && ! iarf_user_can_participate_in_activity( $activity_id, $user_id ) ) {
			wp_send_json_error( array( 'code' => 'discussion_read_only', 'message' => 'You can read this discussion but not take part in it.' ), 403 );
		}
	}

	/**
	 * BuddyPress's legacy favourite link (`bp_activity_action_mark_favorite`,
	 * GET /activity/favorite/<id>/) runs on bp_actions at priority 10 and is
	 * add-only, like the Nouveau AJAX handler above. Refuse read-only course
	 * participation first, at priority 9, mirroring how BuddyPress itself
	 * reports a failed favourite. A missing or invalid nonce is left for
	 * that handler's own check_admin_referer() to refuse.
	 */
	public static function favorite_legacy_guard() {
		if ( ! function_exists( 'bp_is_current_action' ) || ! bp_is_current_action( 'favorite' ) ) return;
		if ( function_exists( 'bp_is_activity_component' ) && ! bp_is_activity_component() ) return;
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'mark_favorite' ) ) return;
		$activity_id = function_exists( 'bp_action_variable' ) ? (int) bp_action_variable( 0 ) : 0;
		$user_id = get_current_user_id();
		if ( $activity_id <= 0 || $user_id <= 0 ) return;
		if ( ! function_exists( 'iarf_user_can_participate_in_activity' ) || iarf_user_can_participate_in_activity( $activity_id, $user_id ) ) return;
		if ( function_exists( 'bp_core_add_message' ) ) {
			bp_core_add_message( 'You can read this discussion but not take part in it.', 'error' );
		}
		$referer = function_exists( 'wp_get_referer' ) ? wp_get_referer() : '';
		$target = ( $referer ? $referer : ( function_exists( 'home_url' ) ? home_url( '/' ) : '/' ) ) . '#activity-' . $activity_id;
		if ( function_exists( 'bp_core_redirect' ) ) bp_core_redirect( $target );
	}

	/** The comment helper needs false, never a truthy WP_Error, for its veto. */
	public static function comment_delete( $continue, $root_id, $comment_id, &$deleted ) {
		if ( ! $continue ) return $continue;
		try {
			$result = self::coordinator()->run_for_reply( (int) $root_id, (int) $comment_id, static function () use ( $comment_id ) {
				$activity = new BP_Activity_Activity( (int) $comment_id );
				if ( empty( $activity->id ) || 'activity_comment' !== $activity->type ) return self::forbidden();
				return self::coordinator()->hold_for_activity( (int) $comment_id );
			} );
			if ( ! is_wp_error( $result ) && true === $result ) return $continue;
		} catch ( Throwable $error ) {}
		$deleted = false;
		return false;
	}

	/** Additional REST fields run after primary save; guard their stale object too. */
	public static function update_topic( $value, $object ) {
		if ( ! is_string( $value ) ) return new WP_Error( 'invalid_topic', 'Topic must be text.', array( 'status' => 400 ) );
		$title = trim( sanitize_text_field( $value ) );
		return self::coordinator()->run_for_activity( (int) $object->id, static function () use ( $object, $title ) {
			$current = new BP_Activity_Activity( (int) $object->id );
			foreach ( array( 'type', 'component', 'item_id', 'secondary_item_id' ) as $key ) {
				if ( isset( $object->$key ) && (string) $object->$key !== (string) $current->$key ) return new WP_Error( 'activity_thread_changed', 'The saved activity changed before its topic update.', array( 'status' => 409, 'retryable' => false, 'activity_id' => (int) $object->id, 'reconciliation_required' => true ) );
			}
			if ( 'activity_comment' === $current->type ) {
				$root_title = self::topic( (int) $current->item_id );
				return $title === $root_title ? true : new WP_Error( 'reply_topic_inherited', 'Replies inherit their root topic.', array( 'status' => 409, 'retryable' => false, 'activity_id' => (int) $object->id, 'reconciliation_required' => true ) );
			}
			global $wpdb;
			$old_title = self::topic( (int) $object->id );
			$wpdb->last_error = '';
			if ( '' === $title ) bp_activity_delete_meta( (int) $object->id, 'iarf_topic_title' );
			else bp_activity_update_meta( (int) $object->id, 'iarf_topic_title', $title );
			$clean = self::clean( $wpdb->last_error ?? null );
			if ( ! $clean || self::topic( (int) $object->id ) !== $title ) return new WP_Error( 'activity_topic_unavailable', 'The saved activity topic needs reconciliation.', array( 'status' => 503, 'retryable' => false, 'activity_id' => (int) $object->id, 'reconciliation_required' => true ) );
			// The list of topics counts by title within a group, so the old and the new one are counted again.
			if ( $old_title !== $title && function_exists( 'iarf_recalculate_topic_index' ) ) {
				$group_id = 'groups' === $current->component ? (int) $current->item_id : 0;
				foreach ( array( (string) $old_title, $title ) as $counted ) iarf_recalculate_topic_index( $counted, $group_id );
			}
			return true;
		}, $title );
	}
}
