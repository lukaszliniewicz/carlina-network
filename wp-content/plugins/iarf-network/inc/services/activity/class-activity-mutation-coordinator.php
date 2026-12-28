<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-activity-thread-fence.php';

/** Fresh mutation admission. The caller retains permissions, effects and transactions. */
final class IARF_Activity_Mutation_Coordinator {
	private $db;
	private $activity;
	private $meta;
	private $fence;

	public function __construct( $database, $activity_table, $meta_table ) {
		$this->db = $database;
		$this->activity = $activity_table;
		$this->meta = $meta_table;
		$this->fence = new IARF_Activity_Thread_Fence( $database, $activity_table );
	}

	private function error( $missing = false ) {
		return new WP_Error( $missing ? 'activity_not_found' : 'activity_thread_changed', $missing ? 'Activity not found.' : 'The activity thread changed. Reload it before continuing.', array( 'status' => $missing ? 404 : 409, 'retryable' => false ) );
	}
	private function unavailable() {
		return new WP_Error( 'activity_thread_unavailable', 'Could not verify the activity mutation.', array( 'status' => 503, 'retryable' => false ) );
	}
	/** @param mixed $value */
	private function clean( $value ) { return is_string( $value ) && '' === $value; }
	private function prepared( $format, ...$args ) {
		$this->db->last_error = '';
		$sql = $this->db->prepare( $format, ...$args );
		if ( ! is_string( $sql ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		return $sql;
	}
	/** @phpstan-impure */
	private function rows( $sql ) {
		$this->db->last_error = '';
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
		return $rows;
	}
	/** @phpstan-impure */
	private function row( $id, $locked = false ) {
		$rows = $this->rows( $this->prepared( 'SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM %i WHERE id=%d' . ( $locked ? ' FOR UPDATE' : '' ), $this->activity, (int) $id ) );
		if ( count( $rows ) > 1 ) throw new RuntimeException();
		$row = $rows[0] ?? null;
		if ( $row && count( array_intersect( array_keys( $row ), array( 'id', 'type', 'component', 'item_id', 'secondary_item_id', 'hide_sitewide' ) ) ) !== 6 ) throw new RuntimeException();
		return $row;
	}
	private function tuple( $row ) {
		return array_map( static function ( $key ) use ( $row ) { return (string) $row[$key]; }, array( 'id', 'type', 'component', 'item_id', 'secondary_item_id' ) );
	}
	private function context( $root ) {
		if ( 'groups' === $root['component'] && (int) $root['item_id'] > 0 ) return array( 'component' => 'groups', 'group_id' => (int) $root['item_id'] );
		if ( 'activity' === $root['component'] ) return array( 'component' => 'activity', 'group_id' => 0 );
		return null;
	}
	/** @phpstan-impure */
	private function topic( $root_id, $locked = false ) {
		$rows = $this->rows( $this->prepared( 'SELECT meta_value FROM %i WHERE activity_id=%d AND meta_key=%s ORDER BY id' . ( $locked ? ' FOR UPDATE' : '' ), $this->meta, $root_id, 'iarf_topic_title' ) );
		$value = $rows ? (string) $rows[0]['meta_value'] : '';
		foreach ( $rows as $row ) if ( (string) $row['meta_value'] !== $value ) throw new RuntimeException();
		return $value;
	}
	private function scopes( $context, $titles ) {
		$scopes = array();
		if ( ! $context ) return $scopes;
		foreach ( array_unique( $titles ) as $title ) if ( '' !== $title ) $scopes[] = array_merge( $context, array( 'title' => $title ) );
		return $scopes;
	}
	/** @phpstan-impure */
	private function roots( $context, $titles, $locked = false ) {
		$titles = array_values( array_filter( array_unique( $titles ), static function ( $title ) { return '' !== $title; } ) );
		if ( ! $context || ! $titles ) return array();
		$slots = implode( ',', array_fill( 0, count( $titles ), '%s' ) );
		$group = 'groups' === $context['component'] ? ' AND a.item_id=%d' : '';
		$args = array_merge( array( $this->activity, $this->meta, $context['component'] ), 'groups' === $context['component'] ? array( $context['group_id'] ) : array(), $titles );
		$rows = $this->rows( $this->prepared( "SELECT DISTINCT a.id FROM %i a JOIN %i m ON m.activity_id=a.id WHERE a.component=%s{$group} AND a.type!='activity_comment' AND m.meta_key='iarf_topic_title' AND m.meta_value IN ({$slots}) ORDER BY a.id" . ( $locked ? ' FOR UPDATE' : '' ), ...$args ) );
		return array_map( static function ( $row ) { return (int) $row['id']; }, $rows );
	}
	private function clear( $ids ) {
		foreach ( array_unique( $ids ) as $id ) {
			wp_cache_delete( $id, 'bp_activity' );
			wp_cache_delete( $id, 'activity_meta' );
		}
	}

	private function invoke( callable $callback ) {
		try { return $callback(); }
		catch ( Throwable $error ) {
			return new WP_Error( 'activity_mutation_uncertain', 'The activity mutation needs reconciliation before another attempt.', array( 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ) );
		}
	}

	/** Explicit reply destination: admission precedes permission/audience preflight. */
	public function run_for_reply( $root_id, $parent_id, callable $callback ) {
		$root_id = (int) $root_id;
		$parent_id = (int) $parent_id ?: $root_id;
		try {
			return $this->fence->run( array( $root_id ), function () use ( $root_id, $parent_id, $callback ) {
				$root = $this->row( $root_id, true );
				$parent = $parent_id === $root_id ? $root : $this->row( $parent_id, true );
				if ( ! $root || 'activity_comment' === $root['type'] || ! $parent || ( $parent_id !== $root_id && ( 'activity_comment' !== $parent['type'] || (int) $parent['item_id'] !== $root_id ) ) ) return $this->error();
				$this->clear( array( $root_id, $parent_id ) );
				return $this->invoke( $callback );
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** Existing activity mutation, optionally including its current/replacement topic. */
	public function run_for_activity( $activity_id, callable $callback, $replacement_topic = null, $whole_topic = true, $retain_request = false ) {
		try {
			$source = $this->row( (int) $activity_id, $retain_request );
			if ( ! $source ) return $this->error( true );
			$root_id = 'activity_comment' === $source['type'] ? (int) $source['item_id'] : (int) $source['id'];
			$root = $root_id === (int) $source['id'] ? $source : $this->row( $root_id, $retain_request );
			if ( ! $root || 'activity_comment' === $root['type'] ) return $this->error();
			$context = $this->context( $root );
			$old = $whole_topic ? $this->topic( $root_id, $retain_request ) : '';
			$titles = array( $old );
			if ( is_string( $replacement_topic ) ) $titles[] = $replacement_topic;
			return $this->fence->run_topics( $this->scopes( $context, $titles ), function () use ( $activity_id, $source, $root, $root_id, $context, $old, $titles, $whole_topic, $callback, $retain_request ) {
				$ids = array_values( array_unique( array_merge( array( $root_id ), $whole_topic ? $this->roots( $context, $titles, $retain_request ) : array() ) ) );
				sort( $ids, SORT_NUMERIC );
				return $this->fence->run( $ids, function () use ( $activity_id, $source, $root, $root_id, $context, $old, $titles, $whole_topic, $ids, $callback, $retain_request ) {
					$current = $this->row( (int) $activity_id, true );
					$current_root = $root_id === (int) $activity_id ? $current : $this->row( $root_id, true );
					if ( ! $current || ! $current_root || $this->tuple( $current ) !== $this->tuple( $source ) || $this->tuple( $current_root ) !== $this->tuple( $root ) ) return $this->error();
					if ( $whole_topic && ( $this->topic( $root_id, true ) !== $old || array_diff( $this->roots( $context, $titles, true ), $ids ) ) ) return $this->error();
					if ( $retain_request ) {
						$held = $this->retain( $this->scopes( $context, $titles ), $ids );
						if ( is_wp_error( $held ) ) return $held;
					}
					$this->clear( array_merge( $ids, array( (int) $activity_id ) ) );
					return $this->invoke( $callback );
				} );
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** Topic-wide writers lock titles before discovering their canonical roots. */
	public function run_for_topic( $group_id, $title, callable $callback, $retain_request = false ) {
		$context = array( 'component' => (int) $group_id > 0 ? 'groups' : 'activity', 'group_id' => (int) $group_id );
		try {
			return $this->fence->run_topics( $this->scopes( $context, array( (string) $title ) ), function () use ( $context, $title, $callback, $retain_request ) {
				$ids = $this->roots( $context, array( $title ), $retain_request );
				$guarded = function () use ( $context, $title, $ids, $callback, $retain_request ) {
					if ( array_diff( $this->roots( $context, array( $title ), true ), $ids ) ) return $this->error();
					if ( $retain_request ) {
						$held = $this->retain( $this->scopes( $context, array( (string) $title ) ), $ids );
						if ( is_wp_error( $held ) ) return $held;
					}
					$this->clear( $ids );
					return $this->invoke( $callback );
				};
				return $ids ? $this->fence->run( $ids, $guarded ) : $guarded();
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** Retain already-admitted scopes until the caller's request/borrowed transaction ends. */
	private function retain( $scopes, $ids ) {
		$result = $this->fence->hold_topics( $scopes );
		if ( is_wp_error( $result ) ) return $result;
		foreach ( $ids as $id ) {
			$result = $this->fence->hold_root( $id );
			if ( is_wp_error( $result ) ) return $result;
		}
		return true;
	}

	/** Request lease for a writer whose caller owns the surrounding transaction. */
	public function hold_for_activity( $activity_id, $whole_topic = false, $replacement_topic = null ) {
		return $this->run_for_activity( $activity_id, function () use ( $activity_id, $whole_topic, $replacement_topic ) {
			$current = $this->row( (int) $activity_id, true );
			if ( ! $current ) return $this->error( true );
			$root_id = 'activity_comment' === $current['type'] ? (int) $current['item_id'] : (int) $current['id'];
			if ( $whole_topic ) {
				$root = $root_id === (int) $current['id'] ? $current : $this->row( $root_id, true );
				if ( ! $root ) return $this->error();
				$titles = array( $this->topic( $root_id, true ) );
				if ( is_string( $replacement_topic ) ) $titles[] = $replacement_topic;
				$held = $this->fence->hold_topics( $this->scopes( $this->context( $root ), $titles ) );
				if ( is_wp_error( $held ) ) return $held;
			}
			return $this->fence->hold_root( $root_id );
		}, $replacement_topic, $whole_topic );
	}
}
