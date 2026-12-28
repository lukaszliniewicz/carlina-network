<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__, 2 ) . '/class-database-transaction-control.php';
require_once dirname( __DIR__, 2 ) . '/topic-access-title-rule.php';
require_once __DIR__ . '/class-activity-thread-fence.php';

/** An operation-local failure; its text is never exposed to callers. */
final class IARF_Activity_Move_Failure extends RuntimeException {
	public $public_error;
	public function __construct( $error ) {
		parent::__construct( 'Activity move refused.' );
		$this->public_error = $error;
	}
}

/** Checked, transaction-owned activity move. No BuddyPress write helpers run here. */
final class IARF_Activity_Move_Store {
	private $db;
	private $activity;
	private $meta;
	private $index;
	private $access;
	private $control;
	private $touched = array();

	public function __construct( $database, $activity_table, $meta_table ) {
		$this->db = $database;
		$this->activity = $activity_table;
		$this->meta = $meta_table;
		$this->index = $database->prefix . 'iarf_topics_index';
		$this->access = $database->prefix . 'iarf_topic_access';
		$this->control = new IARF_Database_Transaction_Control( $database );
	}

	private function error( $code, $message, $status, $extra = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status, 'retryable' => false ), $extra ) );
	}

	private function refuse( $code, $message, $status ) {
		$failure = new IARF_Activity_Move_Failure( $this->error( $code, $message, $status ) );
		throw $failure;
	}

	/** @param mixed $diagnostic Fresh database diagnostic, never a caller message. */
	private function has_clean_error( $diagnostic ) {
		return is_string( $diagnostic ) && '' === $diagnostic;
	}

	private function prepared( $format, ...$args ) {
		$this->db->last_error = '';
		$sql = $this->db->prepare( $format, ...$args );
		if ( ! is_string( $sql ) || ! $this->has_clean_error( $this->db->last_error ?? null ) ) throw new RuntimeException( 'Database preparation failed.' );
		return $sql;
	}

	private function read( $sql, $kind = 'rows' ) {
		$this->db->last_error = '';
		if ( 'row' === $kind ) $value = $this->db->get_row( $sql, ARRAY_A );
		elseif ( 'var' === $kind ) $value = $this->db->get_var( $sql );
		else $value = $this->db->get_results( $sql, ARRAY_A );
		if ( ! $this->has_clean_error( $this->db->last_error ?? null ) ) throw new RuntimeException( 'Database read failed.' );
		if ( 'rows' === $kind && ! is_array( $value ) ) throw new RuntimeException( 'Database rows unavailable.' );
		if ( 'row' === $kind && null !== $value && ! is_array( $value ) ) throw new RuntimeException( 'Database row unavailable.' );
		return $value;
	}

	private function write( $sql ) {
		$this->db->last_error = '';
		$value = $this->db->query( $sql );
		if ( ! is_int( $value ) || $value < 0 || ! $this->has_clean_error( $this->db->last_error ?? null ) ) throw new RuntimeException( 'Database write failed.' );
		return $value;
	}

	private function activity_row( $id, $locked = false ) {
		return $this->read( $this->prepared( "SELECT * FROM {$this->activity} WHERE id = %d" . ( $locked ? ' FOR UPDATE' : '' ), $id ), 'row' );
	}

	private function root_for( $row ) {
		if ( 'activity_comment' !== (string) $row['type'] ) return $row;
		$root = $this->activity_row( (int) $row['item_id'] );
		if ( ! $root || 'activity_comment' === (string) $root['type'] ) $this->refuse( 'activity_move_conflict', 'The activity thread changed.', 409 );
		return $root;
	}

	private function context( $root ) {
		$component = (string) $root['component'];
		if ( 'groups' === $component && (int) $root['item_id'] > 0 ) return array( $component, (int) $root['item_id'] );
		if ( 'activity' === $component ) return array( $component, 0 );
		$this->refuse( 'activity_move_unsupported', 'This activity cannot be moved.', 400 );
	}

	private function authorized( $actor, $context ) {
		return $actor > 0 && $actor === (int) get_current_user_id() &&
			( current_user_can( 'manage_options' ) || ( 'groups' === $context[0] && function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( $actor, $context[1] ) ) );
	}

	private function tuple( $row ) {
		$keys = array( 'id', 'type', 'component', 'item_id', 'secondary_item_id', 'date_recorded', 'hide_sitewide', 'is_spam' );
		$out = array();
		foreach ( $keys as $key ) $out[$key] = (string) ( $row[$key] ?? '' );
		return $out;
	}

	private function scalar_meta( $id, $key, $locked = false ) {
		$rows = $this->read( $this->prepared( "SELECT id, meta_value FROM {$this->meta} WHERE activity_id = %d AND meta_key = %s ORDER BY id" . ( $locked ? ' FOR UPDATE' : '' ), $id, $key ) );
		if ( ! $rows ) return '';
		$value = (string) $rows[0]['meta_value'];
		foreach ( $rows as $row ) if ( (string) $row['meta_value'] !== $value ) $this->refuse( 'activity_move_conflict', 'The activity metadata changed.', 409 );
		return $value;
	}

	private function set_meta( $id, $key, $value ) {
		$rows = $this->read( $this->prepared( "SELECT id FROM {$this->meta} WHERE activity_id = %d AND meta_key = %s ORDER BY id FOR UPDATE", $id, $key ) );
		if ( $rows ) {
			$this->write( $this->prepared( "UPDATE {$this->meta} SET meta_value = %s WHERE activity_id = %d AND meta_key = %s", (string) $value, $id, $key ) );
		} else {
			$this->write( $this->prepared( "INSERT INTO {$this->meta} (activity_id, meta_key, meta_value) VALUES (%d, %s, %s)", $id, $key, (string) $value ) );
		}
		$actual = $this->read( $this->prepared( "SELECT meta_value FROM {$this->meta} WHERE activity_id = %d AND meta_key = %s ORDER BY id", $id, $key ) );
		if ( ! $actual ) throw new RuntimeException( 'Metadata verification failed.' );
		foreach ( $actual as $row ) if ( (string) $row['meta_value'] !== (string) $value ) throw new RuntimeException( 'Metadata verification failed.' );
		$this->touched[$id] = true;
	}

	private function delete_meta( $id, $key ) {
		$this->write( $this->prepared( "DELETE FROM {$this->meta} WHERE activity_id = %d AND meta_key = %s", $id, $key ) );
		$remaining = $this->read( $this->prepared( "SELECT id FROM {$this->meta} WHERE activity_id = %d AND meta_key = %s", $id, $key ) );
		if ( $remaining ) throw new RuntimeException( 'Metadata deletion failed.' );
		$this->touched[$id] = true;
	}

	private function engines( $group ) {
		$tables = array( $this->activity, $this->meta, $this->index );
		if ( $group ) $tables[] = $this->access;
		foreach ( $tables as $table ) {
			$engine = $this->read( $this->prepared( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ), 'var' );
			if ( 'InnoDB' !== $engine ) $this->refuse( 'activity_move_storage_unavailable', 'Activity move storage is unavailable.', 503 );
		}
	}

	/** Owned fresh transaction only: topic leases already stabilize membership. */
	private function context_roots( $context, $titles, $required ) {
		$slots = implode( ', ', array_fill( 0, count( $titles ), '%s' ) );
		$where = "a.component = %s AND a.type != 'activity_comment'";
		$args = array( $context[0] );
		if ( 'groups' === $context[0] ) { $where .= ' AND a.item_id = %d'; $args[] = $context[1]; }
		$sql = $this->prepared( "SELECT DISTINCT a.id FROM {$this->activity} a JOIN {$this->meta} m ON m.activity_id = a.id WHERE {$where} AND m.meta_key = 'iarf_topic_title' AND m.meta_value IN ({$slots}) ORDER BY a.id", ...array_merge( $args, $titles ) );
		$ids = $required;
		foreach ( $this->read( $sql ) as $row ) {
			if ( ! isset( $row['id'] ) || (int) $row['id'] <= 0 ) throw new RuntimeException( 'Invalid activity identity.' );
			$ids[] = (int) $row['id'];
		}
		$map = array();
		foreach ( $this->id_chunks( $ids ) as $chunk ) {
			$id_slots = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $this->read( $this->prepared( "SELECT * FROM {$this->activity} FORCE INDEX (PRIMARY) WHERE id IN ({$id_slots}) ORDER BY id FOR UPDATE", ...$chunk ) );
			foreach ( $rows as $row ) {
				if ( ! isset( $row['id'], $row['type'], $row['component'], $row['item_id'] ) || ! in_array( (int) $row['id'], $chunk, true ) || isset( $map[(int) $row['id']] ) || 'activity_comment' === (string) $row['type'] || $this->context( $row ) !== $context ) $this->refuse( 'activity_move_conflict', 'The activity topic changed.', 409 );
				$map[(int) $row['id']] = $row;
			}
			if ( count( $rows ) !== count( $chunk ) ) $this->refuse( 'activity_move_conflict', 'The activity topic changed.', 409 );
		}
		return $map;
	}

	/** Bounded, ordered lists keep statement size and lock order predictable. */
	private function id_chunks( $ids ) {
		foreach ( $ids as $id ) if ( ! is_int( $id ) || $id <= 0 ) throw new RuntimeException( 'Invalid activity identity.' );
		$ids = array_values( array_unique( $ids, SORT_NUMERIC ) );
		sort( $ids, SORT_NUMERIC );
		return array_chunk( $ids, 250 );
	}

	/** Fresh metadata rows; locking admission and post-write readback use separate calls. */
	private function metadata_rows( $ids, $locked = false ) {
		$map = array();
		foreach ( $this->id_chunks( $ids ) as $chunk ) {
			$slots = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $this->read( $this->prepared( "SELECT activity_id, id, meta_key, meta_value FROM {$this->meta} WHERE activity_id IN ({$slots}) ORDER BY activity_id, id" . ( $locked ? ' FOR UPDATE' : '' ), ...$chunk ) );
			foreach ( $rows as $row ) {
				if ( count( array_intersect( array_keys( $row ), array( 'activity_id', 'id', 'meta_key', 'meta_value' ) ) ) !== 4 || ! in_array( (int) $row['activity_id'], $chunk, true ) ) throw new RuntimeException( 'Metadata readback failed.' );
				$map[(int) $row['activity_id']][] = $row;
			}
		}
		return $map;
	}

	private function metadata_scalar( $map, $id, $key ) {
		$value = null;
		foreach ( $map[$id] ?? array() as $row ) {
			if ( (string) $row['meta_key'] !== $key ) continue;
			if ( null !== $value && (string) $row['meta_value'] !== $value ) $this->refuse( 'activity_move_conflict', 'The activity metadata changed.', 409 );
			$value = (string) $row['meta_value'];
		}
		return $value ?? '';
	}

	/** Batched readback after writes, never a cached admission snapshot. */
	private function activity_rows( $ids, $tree_only = false ) {
		$columns = $tree_only ? 'id,mptt_left,mptt_right' : 'id,type,hide_sitewide,is_spam,user_id,date_recorded';
		$required = explode( ',', $columns );
		$map = array();
		foreach ( $this->id_chunks( $ids ) as $chunk ) {
			$slots = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $this->read( $this->prepared( "SELECT {$columns} FROM {$this->activity} WHERE id IN ({$slots}) ORDER BY id", ...$chunk ) );
			foreach ( $rows as $row ) {
				if ( count( array_intersect( array_keys( $row ), $required ) ) !== count( $required ) || ! in_array( (int) $row['id'], $chunk, true ) || isset( $map[(int) $row['id']] ) ) throw new RuntimeException( 'Activity readback failed.' );
				$map[(int) $row['id']] = $row;
			}
			if ( count( $rows ) !== count( $chunk ) ) throw new RuntimeException( 'Activity readback failed.' );
		}
		return $map;
	}

	private function comments( $root_id, $locked = false ) {
		$rows = $this->read( $this->prepared( "SELECT * FROM {$this->activity} WHERE item_id = %d AND type = 'activity_comment' ORDER BY id" . ( $locked ? ' FOR UPDATE' : '' ), $root_id ) );
		$map = array();
		foreach ( $rows as $row ) $map[(int) $row['id']] = $row;
		return $map;
	}

	private function graph( $root_id, $comments ) {
		$members = array_merge( array( $root_id ), array_keys( $comments ) );
		$slots = implode( ', ', array_fill( 0, count( $members ), '%d' ) );
		$foreign = $this->read( $this->prepared( "SELECT id FROM {$this->activity} WHERE type = 'activity_comment' AND secondary_item_id IN ({$slots}) AND item_id != %d ORDER BY id LIMIT 1 FOR UPDATE", ...array_merge( $members, array( $root_id ) ) ), 'row' );
		if ( $foreign ) $this->refuse( 'activity_move_conflict', 'The activity thread is incomplete.', 409 );
		$children = array();
		foreach ( $comments as $id => $row ) {
			$parent = (int) $row['secondary_item_id'];
			if ( $parent !== $root_id && ! isset( $comments[$parent] ) ) $this->refuse( 'activity_move_conflict', 'The activity thread is incomplete.', 409 );
			if ( $parent === $id ) $this->refuse( 'activity_move_conflict', 'The activity thread is incomplete.', 409 );
			$children[$parent][] = $id;
		}
		foreach ( $children as &$ids ) sort( $ids, SORT_NUMERIC );
		unset( $ids );
		$seen = array();
		$walk = function ( $id ) use ( &$walk, &$seen, $children ) {
			if ( isset( $seen[$id] ) ) $this->refuse( 'activity_move_conflict', 'The activity thread is incomplete.', 409 );
			$seen[$id] = true;
			foreach ( $children[$id] ?? array() as $child ) $walk( $child );
		};
		$walk( $root_id );
		if ( count( $seen ) !== count( $comments ) + 1 ) $this->refuse( 'activity_move_conflict', 'The activity thread is incomplete.', 409 );
		return $children;
	}

	private function subtree( $source_id, $comments, $children ) {
		$ids = array( $source_id );
		$walk = function ( $id ) use ( &$walk, &$ids, $children ) {
			foreach ( $children[$id] ?? array() as $child ) { $ids[] = $child; $walk( $child ); }
		};
		$walk( $source_id );
		$descendants = array_slice( $ids, 1 );
		usort( $descendants, function ( $a, $b ) use ( $comments ) {
			$cmp = strcmp( (string) $comments[$a]['date_recorded'], (string) $comments[$b]['date_recorded'] );
			return $cmp ?: ( $a <=> $b );
		} );
		return array_merge( array( $source_id ), $descendants );
	}

	private function rebuild( $root_id ) {
		$comments = $this->comments( $root_id );
		$children = $this->graph( $root_id, $comments );
		$bounds = array();
		$n = 1;
		$walk = function ( $id ) use ( &$walk, &$n, &$bounds, $children ) {
			$left = $n++;
			foreach ( $children[$id] ?? array() as $child ) $walk( $child );
			$bounds[$id] = array( $left, $n++ );
		};
		$walk( $root_id );
		foreach ( $bounds as $id => $bound ) {
			$this->write( $this->prepared( "UPDATE {$this->activity} SET mptt_left = %d, mptt_right = %d WHERE id = %d", $bound[0], $bound[1], $id ) );
			$this->touched[$id] = true;
		}
		$actual = $this->activity_rows( array_keys( $bounds ), true );
		foreach ( $bounds as $id => $bound ) {
			$row = $actual[$id];
			if ( ! $row || (int) $row['mptt_left'] !== $bound[0] || (int) $row['mptt_right'] !== $bound[1] ) throw new RuntimeException( 'Tree verification failed.' );
		}
	}

	private function count_comments( $root_id ) {
		$comments = $this->comments( $root_id );
		$this->graph( $root_id, $comments );
		$n = 0;
		foreach ( $comments as $row ) if ( 0 === (int) $row['is_spam'] ) $n++;
		$this->set_meta( $root_id, 'bp_activity_comment_count', $n );
	}

	private function collision( $table, $column, $group, $title, $user = null ) {
		$tail = null === $user ? '' : $this->prepared( ' AND user_id = %d', $user );
		$sql = $this->prepared( "SELECT * FROM {$table} WHERE group_id = %d AND LEFT({$column}, 191) = LEFT(%s, 191){$tail} ORDER BY id FOR UPDATE", $group, $title );
		$rows = $this->read( $sql );
		foreach ( $rows as $row ) if ( (string) $row[$column] !== $title ) $this->refuse( 'activity_move_collision', 'A topic key conflicts with an existing title.', 409 );
		return $rows;
	}

	private function recalculate( $title, $group, $roots, $meta ) {
		if ( '' === $title ) return;
		$existing = $this->collision( $this->index, 'title', $group, $title );
		$eligible = array();
		foreach ( $roots as $id => $row ) {
			if ( ! $row || 'activity_comment' === (string) $row['type'] || (int) $row['is_spam'] || ( 0 === $group && (int) $row['hide_sitewide'] ) ) continue;
			if ( $this->metadata_scalar( $meta, $id, 'iarf_topic_title' ) === $title ) $eligible[$id] = $row;
		}
		if ( ! $eligible ) {
			$this->write( $this->prepared( "DELETE FROM {$this->index} WHERE group_id = %d AND title = %s", $group, $title ) );
			if ( $this->collision( $this->index, 'title', $group, $title ) ) throw new RuntimeException( 'Index deletion verification failed.' );
			return;
		}
		uasort( $eligible, function ( $a, $b ) {
			$cmp = strcmp( (string) $a['date_recorded'], (string) $b['date_recorded'] );
			return $cmp ?: ( (int) $a['id'] <=> (int) $b['id'] );
		} );
		$first = reset( $eligible );
		$count = count( $eligible );
		$last = '';
		foreach ( $eligible as $id => $root ) {
			$last = max( $last, (string) $root['date_recorded'] );
			$comments = $this->comments( $id );
			$this->graph( $id, $comments );
			foreach ( $comments as $comment ) if ( 0 === (int) $comment['is_spam'] ) { $count++; $last = max( $last, (string) $comment['date_recorded'] ); }
		}
		$theme = $this->metadata_scalar( $meta, (int) $first['id'], 'iarf_theme_slug' );
		$values = array( $theme, (int) $first['user_id'], $count, $last );
		if ( $existing ) {
			$this->write( $this->prepared( "UPDATE {$this->index} SET theme_slug = %s, author_id = %d, post_count = %d, last_active = %s WHERE group_id = %d AND title = %s", ...array_merge( $values, array( $group, $title ) ) ) );
		} else {
			$this->write( $this->prepared( "INSERT INTO {$this->index} (title, group_id, theme_slug, author_id, post_count, last_active) VALUES (%s, %d, %s, %d, %d, %s)", $title, $group, ...$values ) );
		}
		$actual = $this->collision( $this->index, 'title', $group, $title );
		if ( 1 !== count( $actual ) ) throw new RuntimeException( 'Index verification failed.' );
		foreach ( array( 'theme_slug', 'author_id', 'post_count', 'last_active' ) as $i => $key ) if ( (string) $actual[0][$key] !== (string) $values[$i] ) throw new RuntimeException( 'Index verification failed.' );
	}

	private function grants( $group, $old, $target, $roots, $meta ) {
		$this->collision( $this->access, 'topic_title', $group, $old );
		$this->collision( $this->access, 'topic_title', $group, $target );
		$remain = false;
		foreach ( $roots as $id => $row ) {
			if ( 'activity_comment' !== (string) $row['type'] && $this->metadata_scalar( $meta, $id, 'iarf_topic_title' ) === $old ) { $remain = true; break; }
		}
		// The target topic exists (it was found above), so the moved post's guests never follow it.
		if ( 'drop' !== iarf_topic_access_title_change_plan( $remain, false ) ) return;
		$this->write( $this->prepared( "DELETE FROM {$this->access} WHERE group_id = %d AND topic_title = %s", $group, $old ) );
		if ( $this->collision( $this->access, 'topic_title', $group, $old ) ) throw new RuntimeException( 'Grant deletion verification failed.' );
	}

	private function invalidate( $ids, $actor ) {
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'bp_activity' );
			wp_cache_delete( $id, 'bp_activity_comments' );
			wp_cache_delete( $id, 'activity_meta' );
			if ( function_exists( 'bp_activity_clear_cache_for_activity' ) ) bp_activity_clear_cache_for_activity( $id );
		}
		if ( function_exists( 'bp_activity_reset_cache_incrementor' ) ) bp_activity_reset_cache_incrementor();
		elseif ( function_exists( 'bp_core_reset_incrementor' ) ) bp_core_reset_incrementor( 'bp_activity' );
		wp_cache_delete( 'bp_activity_sitewide', 'bp_activity' );
		wp_cache_delete( 'bp_activity_user_' . $actor, 'bp_activity' );
		wp_cache_delete( 'bp_activity_sitewide_front', 'bp' );
		do_action( 'rest_cache_flush' );
		do_action( 'wp_rest_cache/clear_cache' );
	}

	public function move( $activity_id, $target_topic, $actor_id ) {
		try {
			$state = $this->control->transaction_state();
			if ( true === $state ) return $this->error( 'activity_move_busy', 'A database transaction is already active.', 409 );
			if ( null === $state ) return $this->error( 'activity_move_unavailable', 'The database state could not be verified.', 503 );
			$source = $this->activity_row( (int) $activity_id );
			if ( ! $source ) return $this->error( 'activity_move_not_found', 'Activity not found.', 404 );
			$target_topic = trim( (string) $target_topic );
			if ( '' === $target_topic ) return $this->error( 'activity_move_topic_required', 'Target topic required.', 400 );
			$root = $this->root_for( $source );
			$context = $this->context( $root );
			if ( ! $this->authorized( (int) $actor_id, $context ) ) return $this->error( 'activity_move_forbidden', 'You cannot move this activity.', 403 );
			if ( in_array( (string) $source['type'], array( 'new_course', 'new_group_meeting', 'new_scheduling_poll' ), true ) ) $this->refuse( 'activity_move_resource_owned', 'Resource activity cards cannot be flattened into comments.', 409 );
			$old_topic = $this->scalar_meta( (int) $root['id'], 'iarf_topic_title' );
			$fence = new IARF_Activity_Thread_Fence( $this->db, $this->activity );
			$scopes = array();
			foreach ( array_unique( array( $old_topic, $target_topic ) ) as $title ) {
				$scopes[] = array( 'component' => $context[0], 'group_id' => $context[1], 'title' => $title );
			}
			return $fence->run_topics( $scopes, function () use ( $source, $root, $context, $old_topic, $target_topic, $actor_id, $fence ) {
				if ( $this->scalar_meta( (int) $root['id'], 'iarf_topic_title' ) !== $old_topic ) return $this->error( 'activity_move_conflict', 'The activity topic changed.', 409 );
				$target_sql = 'groups' === $context[0]
					? $this->prepared( "SELECT a.* FROM {$this->activity} a JOIN {$this->meta} m ON m.activity_id = a.id WHERE a.component = 'groups' AND a.item_id = %d AND a.type != 'activity_comment' AND m.meta_key = 'iarf_topic_title' AND m.meta_value = %s ORDER BY a.date_recorded, a.id LIMIT 1", $context[1], $target_topic )
					: $this->prepared( "SELECT a.* FROM {$this->activity} a JOIN {$this->meta} m ON m.activity_id = a.id WHERE a.component = 'activity' AND a.type != 'activity_comment' AND m.meta_key = 'iarf_topic_title' AND m.meta_value = %s ORDER BY a.date_recorded, a.id LIMIT 1", $target_topic );
				$target = $this->read( $target_sql, 'row' );
				if ( ! $target ) return $this->error( 'activity_move_target_missing', 'Target topic does not exist.', 400 );
				if ( (int) $source['id'] === (int) $target['id'] ) return $this->error( 'activity_move_self', 'Cannot move a topic into itself.', 400 );
				$source_tuple = $this->tuple( $source ); $root_tuple = $this->tuple( $root ); $target_tuple = $this->tuple( $target );
				return $fence->run( array( (int) $root['id'], (int) $target['id'] ), function () use ( $source, $root, $target, $source_tuple, $root_tuple, $target_tuple, $old_topic, $target_topic, $context, $actor_id ) {
					return $this->inside_fence( $source, $root, $target, $source_tuple, $root_tuple, $target_tuple, $old_topic, $target_topic, $context, (int) $actor_id );
				}, true );
			}, true );
		} catch ( IARF_Activity_Move_Failure $failure ) {
			return $failure->public_error;
		} catch ( Throwable $failure ) {
			return $this->error( 'activity_move_unavailable', 'The activity move could not be completed.', 503 );
		}
	}

	private function inside_fence( $source, $root, $target, $source_tuple, $root_tuple, $target_tuple, $old_topic, $title, $context, $actor ) {
		$state = $this->control->transaction_state();
		if ( true === $state ) return $this->error( 'activity_move_busy', 'A database transaction is already active.', 409 );
		if ( null === $state ) return $this->error( 'activity_move_unavailable', 'The database state could not be verified.', 503 );
		try { $this->engines( 'groups' === $context[0] ); }
		catch ( IARF_Activity_Move_Failure $failure ) { return $failure->public_error; }
		catch ( Throwable $failure ) { return $this->error( 'activity_move_unavailable', 'Activity move storage is unavailable.', 503 ); }
		try {
			$this->write( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		} catch ( Throwable $failure ) { return $this->error( 'activity_move_unavailable', 'The database transaction could not start.', 503 ); }
		list( $started, $active ) = $this->control->run_control_and_observe( 'START TRANSACTION' );
		if ( ! $started || true !== $active ) {
			$uncertain = null === $active || ( $started && false === $active );
			if ( true === $active ) {
				list( $rolled_back, $idle ) = $this->control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
				$uncertain = ! $rolled_back || false !== $idle;
			}
			return $this->error( 'activity_move_unavailable', 'The database transaction could not start.', 503, $uncertain ? array( 'reconciliation_required' => true ) : array() );
		}
		try {
			$roots = $this->context_roots( $context, array_values( array_unique( array( $old_topic, $title ) ) ), array( (int) $root['id'], (int) $target['id'] ) );
			$root_meta = $this->metadata_rows( array_keys( $roots ), true );
			$source_now = $this->activity_row( (int) $source['id'], true );
			$root_now = $this->activity_row( (int) $root['id'], true );
			$target_now = $this->activity_row( (int) $target['id'], true );
			if ( ! $source_now || ! $root_now || ! $target_now || $this->tuple( $source_now ) !== $source_tuple || $this->tuple( $root_now ) !== $root_tuple || $this->tuple( $target_now ) !== $target_tuple ) $this->refuse( 'activity_move_conflict', 'The activity thread changed.', 409 );
			if ( $this->context( $root_now ) !== $context || $this->context( $target_now ) !== $context || $this->metadata_scalar( $root_meta, (int) $target['id'], 'iarf_topic_title' ) !== $title ) $this->refuse( 'activity_move_conflict', 'The activity topic changed.', 409 );
			if ( ! $this->authorized( $actor, $context ) ) $this->refuse( 'activity_move_forbidden', 'You cannot move this activity.', 403 );
			$old = $this->metadata_scalar( $root_meta, (int) $root['id'], 'iarf_topic_title' );
			if ( $old !== $old_topic ) $this->refuse( 'activity_move_conflict', 'The activity topic changed.', 409 );
			$relevant = array();
			foreach ( $roots as $id => $unused ) if ( $id === (int) $root['id'] || $id === (int) $target['id'] || in_array( $this->metadata_scalar( $root_meta, $id, 'iarf_topic_title' ), array( $old, $title ), true ) ) $relevant[$id] = true;
			ksort( $relevant, SORT_NUMERIC );
			$thread_rows = array();
			foreach ( $relevant as $id => $unused ) { $thread_rows[$id] = $this->comments( $id, true ); $this->graph( $id, $thread_rows[$id] ); }
			$comment_ids = array();
			foreach ( $thread_rows as $comments ) $comment_ids = array_merge( $comment_ids, array_keys( $comments ) );
			$this->metadata_rows( $comment_ids, true );
			$source_id = (int) $source['id']; $old_root = (int) $root['id']; $target_id = (int) $target['id'];
			if ( 'activity_comment' === (string) $source['type'] && ! isset( $thread_rows[$old_root][$source_id] ) ) $this->refuse( 'activity_move_conflict', 'The activity thread changed.', 409 );
			$children = $this->graph( $old_root, $thread_rows[$old_root] );
			$ids = $this->subtree( $source_id, $thread_rows[$old_root], $children );
			if ( 'activity_comment' !== (string) $source['type'] ) {
				$ids = array_merge( array( $source_id ), array_keys( $thread_rows[$old_root] ) );
				$descendants = array_slice( $ids, 1 );
				usort( $descendants, function ( $a, $b ) use ( $thread_rows, $old_root ) { $x = $thread_rows[$old_root][$a]; $y = $thread_rows[$old_root][$b]; $cmp = strcmp( (string) $x['date_recorded'], (string) $y['date_recorded'] ); return $cmp ?: ( $a <=> $b ); } );
				$ids = array_merge( array( $source_id ), $descendants );
			}
			if ( 'groups' === $context[0] && 'activity_comment' !== (string) $source['type'] && '' !== $old && $old !== $title ) {
				$this->collision( $this->access, 'topic_title', $context[1], $old );
				$this->collision( $this->access, 'topic_title', $context[1], $title );
			}
			$base = (int) current_time( 'timestamp', true );
			$shift = strcmp( (string) $source['date_recorded'], (string) $target['date_recorded'] ) < 0;
			foreach ( $ids as $n => $id ) {
				$original = $id === $source_id ? $source_now : $thread_rows[$old_root][$id];
				$date = $shift ? gmdate( 'Y-m-d H:i:s', $base + $n ) : (string) $original['date_recorded'];
				$this->write( $this->prepared( "UPDATE {$this->activity} SET type = 'activity_comment', item_id = %d, secondary_item_id = %d, component = %s, hide_sitewide = %d, is_spam = %d, date_recorded = %s WHERE id = %d", $target_id, $target_id, (string) $target['component'], (int) $target['hide_sitewide'], (int) $target['is_spam'], $date, $id ) );
				$this->set_meta( $id, 'mpath', $target_id . ':' . $id . ':' );
				$this->set_meta( $id, 'iarf_topic_title', $title );
				$actual = $this->activity_row( $id );
				if ( ! $actual || 'activity_comment' !== (string) $actual['type'] || (int) $actual['item_id'] !== $target_id || (int) $actual['secondary_item_id'] !== $target_id || (string) $actual['component'] !== (string) $target['component'] || (int) $actual['hide_sitewide'] !== (int) $target['hide_sitewide'] || (int) $actual['is_spam'] !== (int) $target['is_spam'] || (string) $actual['date_recorded'] !== $date ) throw new RuntimeException( 'Activity verification failed.' );
			$this->touched[$id] = true;
			}
			$this->set_meta( $target_id, 'last_activity', current_time( 'mysql' ) );
			if ( 'activity_comment' !== (string) $source['type'] ) $this->delete_meta( $source_id, 'bp_activity_comment_count' );
			$this->rebuild( $target_id );
			$this->count_comments( $target_id );
			if ( 'activity_comment' === (string) $source['type'] && $old_root !== $target_id ) { $this->rebuild( $old_root ); $this->count_comments( $old_root ); }
			$projection_roots = $this->activity_rows( array_keys( $roots ) );
			$projection_meta = $this->metadata_rows( array_keys( $roots ) );
			$this->recalculate( $title, $context[1], $projection_roots, $projection_meta );
			if ( '' !== $old && $old !== $title ) $this->recalculate( $old, $context[1], $projection_roots, $projection_meta );
			if ( 'groups' === $context[0] && 'activity_comment' !== (string) $source['type'] && '' !== $old && $old !== $title ) $this->grants( $context[1], $old, $title, $projection_roots, $projection_meta );
			list( $committed, $idle ) = $this->control->run_control_and_observe( 'COMMIT AND NO CHAIN NO RELEASE' );
			if ( ! $committed || false !== $idle ) {
				// Close only an independently observed, still-active owned transaction.
				if ( true === $idle ) $this->control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
				$this->best_effort_caches();
				return $this->error( 'activity_move_commit_uncertain', 'The activity move needs reconciliation.', 503, array( 'reconciliation_required' => true ) );
			}
			try { $this->invalidate( array_keys( $this->touched ), $actor ); }
			catch ( Throwable $failure ) { return $this->error( 'activity_move_cache_unavailable', 'The activity move committed but cache refresh failed.', 503, array( 'committed' => true, 'reconciliation_required' => true ) ); }
			return array( 'success' => true, 'descendants_moved' => count( $ids ) - 1 );
		} catch ( Throwable $failure ) {
			list( $rolled_back, $idle ) = $this->control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
			if ( ! $rolled_back || false !== $idle ) { $this->best_effort_caches(); return $this->error( 'activity_move_rollback_uncertain', 'The activity move needs reconciliation.', 503, array( 'reconciliation_required' => true ) ); }
			if ( $failure instanceof IARF_Activity_Move_Failure ) return $failure->public_error;
			return $this->error( 'activity_move_failed', 'The activity move could not be completed.', 503, array( 'rolled_back' => true ) );
		}
	}

	private function best_effort_caches() {
		foreach ( array_keys( $this->touched ) as $id ) {
			try { wp_cache_delete( $id, 'bp_activity' ); wp_cache_delete( $id, 'bp_activity_comments' ); wp_cache_delete( $id, 'activity_meta' ); } catch ( Throwable $ignored ) {}
		}
	}
}
