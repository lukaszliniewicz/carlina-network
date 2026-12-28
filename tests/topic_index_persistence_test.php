<?php
/** Strict SQL fixture for topic-index persistence and admitted meeting backfill. */
declare(strict_types=1);

if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private array $errors = array();
		private array $data = array();
		public function __construct( string $code = '', string $message = '', $data = null ) {
			if ( '' !== $code ) { $this->errors[$code] = $message; $this->data[$code] = $data; }
		}
		public function get_error_code(): string { return (string) ( array_key_first( $this->errors ) ?? '' ); }
		public function get_error_message(): string { return (string) ( reset( $this->errors ) ?: '' ); }
		public function get_error_data() { return $this->data[$this->get_error_code()] ?? null; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ): bool { return $value instanceof WP_Error; } }

final class TopicIndexFixtureState {
	public array $activities = array();
	public array $metadata = array();
	public array $meetings = array();
	public array $forum_themes = array();
	public array $index = array();
	public array $locks = array();
	public array $events = array();
	public array $faults = array();
	public bool $meeting_table_exists = true;
	public $mutate_on_resource_lock = null;
	public $mutate_before_fresh = null;
	public ?string $fail_upsert_title = null;
	public ?array $transaction_snapshot = null;

	public function add_activity( array $row ): void { $this->activities[(int) $row['id']] = $row; }
	public function set_meta( int $activity_id, string $key, string $value ): void { $this->metadata[$activity_id][$key] = array( $value ); }
	public function meta_values( int $activity_id, string $key ): array { return $this->metadata[$activity_id][$key] ?? array(); }
	public function meta_value( int $activity_id, string $key ) {
		$values = $this->meta_values( $activity_id, $key );
		return $values ? $values[0] : null;
	}
	public function index_key( string $title, int $group_id ): string { return $title . "\0" . $group_id; }
	public function record( string $operation, string $kind, array $details = array() ): void {
		$this->events[] = array_merge( array( 'op' => $operation, 'kind' => $kind ), $details );
	}
}

/** Strict SQL fake: recognized statements are evaluated; every other statement throws. */
final class TopicIndexFixtureDB {
	public string $last_error = '';
	public string $prefix = 'wp_';
	public string $dbname = 'topic_fixture';
	private TopicIndexFixtureState $state;
	private int $connection;

	public function __construct( TopicIndexFixtureState $state, int $connection = 101 ) {
		$this->state = $state;
		$this->connection = $connection;
	}
	public function shared_state_for_fixture(): TopicIndexFixtureState { return $this->state; }
	public function consume_fixture_fault( string $stage ): array {
		if ( ! array_key_exists( $stage, $this->state->faults ) ) return array( false, null );
		$mode = $this->state->faults[$stage];
		unset( $this->state->faults[$stage] );
		$this->state->record( 'fault', $stage, array( 'mode' => $mode ) );
		return array( true, $mode );
	}
	public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4'; }
	public function esc_like( string $value ): string { return $value; }

	public function prepare( string $format, ...$args ): string {
		$index = 0;
		$quote = chr( 96 );
		$sql = preg_replace_callback( '/%([isd])/', function ( $match ) use ( $args, &$index, $quote ) {
			if ( ! array_key_exists( $index, $args ) ) throw new RuntimeException( 'Missing SQL fixture parameter.' );
			$value = $args[$index++];
			if ( '%i' === $match[0] ) return $quote . str_replace( $quote, $quote . $quote, (string) $value ) . $quote;
			if ( '%d' === $match[0] ) return (string) (int) $value;
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $format );
		if ( ! is_string( $sql ) || $index !== count( $args ) ) throw new RuntimeException( 'Unexpected fixture preparation.' );
		return $sql;
	}

	private function normalize( string $sql ): string {
		return preg_replace( '/\s+/', ' ', str_replace( chr( 96 ), '', trim( $sql ) ) );
	}
	private function text_value( string $value ): string { return str_replace( "''", "'", $value ); }
	private function fault( string $stage ): array {
		if ( ! array_key_exists( $stage, $this->state->faults ) ) return array( false, null );
		$mode = $this->state->faults[$stage];
		unset( $this->state->faults[$stage] );
		$this->state->record( 'fault', $stage, array( 'mode' => $mode ) );
		if ( 'throw' === $mode ) throw new RuntimeException( 'Injected fixture failure.' );
		if ( 'diagnostic' === $mode ) { $this->last_error = 'fixture diagnostic'; return array( true, null ); }
		if ( 'false' === $mode ) return array( true, false );
		if ( 'null' === $mode ) return array( true, null );
		throw new RuntimeException( 'Unknown fixture failure mode.' );
	}
	private function select_topics( string $title, string $component, ?int $group_id, bool $visible_only, bool $roots_only ): array {
		$rows = array();
		foreach ( $this->state->activities as $activity ) {
			if ( $activity['component'] !== $component
				|| ( null !== $group_id && (int) $activity['item_id'] !== $group_id )
				|| (int) ( $activity['is_spam'] ?? 0 ) !== 0
				|| ( $roots_only && 'activity_comment' === $activity['type'] )
				|| ( $visible_only && 'groups' !== $component && ! empty( $activity['hide_sitewide'] ) )
				|| ! in_array( $title, $this->state->meta_values( (int) $activity['id'], 'iarf_topic_title' ), true ) ) continue;
			$rows[] = $activity;
		}
		usort( $rows, static function ( $left, $right ) { return strcmp( $left['date_recorded'], $right['date_recorded'] ); } );
		return $rows;
	}
	private function query_context( string $sql ): array {
		if ( ! preg_match( "/\\b[ar]\\.component\\s*=\\s*'((?:[^']|'')*)'/", $sql, $component_match )
			|| ! preg_match( "/AND m\\.meta_value\\s*=\\s*'((?:[^']|'')*)'/", $sql, $title_match ) ) {
			throw new RuntimeException( 'Malformed topic fixture query: ' . $sql );
		}
		$component = $this->text_value( $component_match[1] );
		$title = $this->text_value( $title_match[1] );
		$group_id = null;
		if ( preg_match( '/AND [ar]\\.item_id\\s*=\\s*(\\d+)/', $sql, $group_match ) ) $group_id = (int) $group_match[1];
		return array( $title, $component, $group_id, str_contains( $sql, 'a.hide_sitewide = 0' ) || str_contains( $sql, 'r.hide_sitewide = 0' ) );
	}
	private function shape( array $rows, $format ): array {
		if ( ARRAY_A === $format ) return $rows;
		return array_map( static function ( $row ) { return (object) $row; }, $rows );
	}

	public function get_var( string $statement ) {
		$sql = $this->normalize( $statement );
		if ( preg_match( "/^SELECT GET_LOCK\\('((?:[^']|'')*)',0\\)$/", $sql, $match ) ) {
			$name = $this->text_value( $match[1] );
			$this->state->record( 'lock', 'get', array( 'connection' => $this->connection, 'name' => $name ) );
			if ( isset( $this->state->locks[$name] ) && $this->state->locks[$name] !== $this->connection ) return 0;
			$this->state->locks[$name] = $this->connection;
			if ( str_starts_with( $name, 'iarf_resource_activity_' ) && is_callable( $this->state->mutate_on_resource_lock ) ) {
				$mutate = $this->state->mutate_on_resource_lock;
				$this->state->mutate_on_resource_lock = null;
				$mutate( $this->state );
			}
			return 1;
		}
		if ( preg_match( "/^SELECT RELEASE_LOCK\\('((?:[^']|'')*)'\\)$/", $sql, $match ) ) {
			$name = $this->text_value( $match[1] );
			$this->state->record( 'lock', 'release', array( 'connection' => $this->connection, 'name' => $name ) );
			if ( ( $this->state->locks[$name] ?? null ) !== $this->connection ) return 0;
			unset( $this->state->locks[$name] );
			return 1;
		}
		if ( preg_match( "/^SHOW TABLES LIKE '((?:[^']|'')*)'$/", $sql, $match ) ) {
			$this->state->record( 'read', 'meeting_table_exists' );
			$injected = $this->fault( 'meeting_table_discovery' );
			if ( $injected[0] ) return $injected[1];
			return $this->state->meeting_table_exists && 'wp_iarf_group_meetings' === $this->text_value( $match[1] ) ? 'wp_iarf_group_meetings' : null;
		}
		if ( 'SELECT COUNT(*) FROM wp_iarf_topics_index' === $sql ) {
			$this->state->record( 'read', 'index_count' );
			return count( $this->state->index );
		}
		throw new RuntimeException( 'Unexpected fixture scalar SQL: ' . $sql );
	}

	public function get_row( string $statement, $format = null ) {
		$sql = $this->normalize( $statement );
		if ( preg_match( "/^SELECT IS_USED_LOCK\\('((?:[^']|'')*)'\\) AS owner,CONNECTION_ID\\(\\) AS connection$/", $sql, $match ) ) {
			$name = $this->text_value( $match[1] );
			$this->state->record( 'lock', 'owner', array( 'connection' => $this->connection, 'name' => $name ) );
			return array( 'owner' => $this->state->locks[$name] ?? null, 'connection' => $this->connection );
		}
		if ( preg_match( '/^SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM wp_bp_activity WHERE id=(\\d+)(?: FOR UPDATE)?$/', $sql, $match ) ) {
			$row = $this->state->activities[(int) $match[1]] ?? null;
			$this->state->record( 'read', 'activity_row', array( 'id' => (int) $match[1] ) );
			return null === $row ? null : $this->shape_activity( $row );
		}
		if ( str_starts_with( $sql, 'SELECT a.id, a.user_id, m2.meta_value as theme_slug FROM wp_bp_activity a' ) ) {
			$this->state->record( 'read', 'root', array( 'for_update' => str_ends_with( $sql, 'FOR UPDATE' ) ) );
			$injected = $this->fault( 'root_read' );
			if ( $injected[0] ) return $injected[1];
			[ $title, $component, $group_id, $visible ] = $this->query_context( $sql );
			$rows = $this->select_topics( $title, $component, $group_id, $visible, true );
			if ( ! $rows ) return null;
			$root = $rows[0];
			return (object) array(
				'id' => $root['id'],
				'user_id' => $root['user_id'],
				'theme_slug' => $this->state->meta_value( (int) $root['id'], 'iarf_theme_slug' ),
			);
		}
		if ( str_starts_with( $sql, 'SELECT COUNT(DISTINCT a.id) as post_count, MAX(a.date_recorded) as last_active FROM wp_bp_activity a' ) ) {
			$this->state->record( 'read', 'stats', array( 'for_update' => str_ends_with( $sql, 'FOR UPDATE' ) ) );
			$injected = $this->fault( 'stats_read' );
			if ( $injected[0] ) return $injected[1];
			[ $title, $component, $group_id, $visible ] = $this->query_context( $sql );
			$rows = $this->select_topics( $title, $component, $group_id, $visible, false );
			if ( str_contains( $sql, 'c.item_id = r.id' ) ) {
				// The query counts replies through their post (item_id), not through their own meta.
				$post_ids = array_column( $this->select_topics( $title, $component, $group_id, $visible, true ), 'id' );
				$rows = array_filter( $this->state->activities, static function ( $activity ) use ( $post_ids ) {
					return 'activity_comment' === $activity['type'] && (int) ( $activity['is_spam'] ?? 0 ) === 0
						&& in_array( $activity['item_id'], $post_ids, true );
				} );
				$rows = array_merge( $this->select_topics( $title, $component, $group_id, $visible, true ), array_values( $rows ) );
			}
			$dates = array_column( $rows, 'date_recorded' );
			return (object) array( 'post_count' => count( array_unique( array_column( $rows, 'id' ) ) ), 'last_active' => $dates ? max( $dates ) : null );
		}
		throw new RuntimeException( 'Unexpected fixture row SQL: ' . $sql );
	}

	private function shape_activity( array $activity ): array {
		return array_intersect_key( $activity, array_flip( array( 'id', 'type', 'component', 'item_id', 'secondary_item_id', 'hide_sitewide' ) ) );
	}

	public function get_results( string $statement, $format = null ) {
		$sql = $this->normalize( $statement );

		if ( preg_match( "/^SELECT meta_value FROM wp_bp_activity_meta WHERE activity_id=(\\d+) AND meta_key='((?:[^']|'')*)' ORDER BY id(?: FOR UPDATE)?$/", $sql, $match ) ) {
			$activity_id = (int) $match[1];
			$key = $this->text_value( $match[2] );
			$stage = 'iarf_theme_slug' === $key ? 'meta_read_theme' : 'meta_read_title';
			$this->state->record( 'read', 'meta', array( 'activity_id' => $activity_id, 'key' => $key ) );
			$injected = $this->fault( $stage );
			if ( $injected[0] ) return $injected[1];
			return $this->shape( array_map( static function ( $value ) { return array( 'meta_value' => $value ); }, $this->state->meta_values( $activity_id, $key ) ), $format );
		}

		if ( str_starts_with( $sql, 'SELECT a.id, a.type, a.component, a.item_id, a.secondary_item_id, a.is_spam, m.id AS meeting_id' ) ) {
			if ( ! str_ends_with( $sql, 'FOR UPDATE' ) ) throw new RuntimeException( 'Fresh meeting source was not locked.' );
			$this->state->record( 'read', 'fresh_meeting_source', array( 'for_update' => true ) );
			$injected = $this->fault( 'fresh_meeting_read' );
			if ( $injected[0] ) return $injected[1];
			if ( ! preg_match( '/WHERE a\\.id = (\\d+)/', $sql, $match ) ) throw new RuntimeException( 'Malformed fresh source query.' );
			if ( is_callable( $this->state->mutate_before_fresh ) ) {
				$mutate = $this->state->mutate_before_fresh;
				$this->state->mutate_before_fresh = null;
				$mutate( $this->state );
			}
			$activity = $this->state->activities[(int) $match[1]] ?? null;
			if ( ! $activity ) return array();
			$meeting = $this->state->meetings[(int) $activity['secondary_item_id']] ?? null;
			if ( ! $meeting || 'groups' !== $activity['component'] || 'new_group_meeting' !== $activity['type']
				|| (int) ( $activity['is_spam'] ?? 0 ) !== 0
				|| (int) $meeting['group_id'] !== (int) $activity['item_id'] ) return array();
			return $this->shape( array( array(
				'id' => $activity['id'], 'type' => $activity['type'], 'component' => $activity['component'],
				'item_id' => $activity['item_id'], 'secondary_item_id' => $activity['secondary_item_id'],
				'is_spam' => $activity['is_spam'] ?? 0, 'meeting_id' => $activity['secondary_item_id'],
				'meeting_group_id' => $meeting['group_id'], 'title' => $meeting['title'],
			) ), $format );
		}

		if ( str_starts_with( $sql, 'SELECT a.id, a.item_id AS group_id, m.title, m.id AS meeting_id FROM wp_bp_activity a' ) ) {
			$this->state->record( 'read', 'meeting_discovery' );
			$injected = $this->fault( 'meeting_discovery' );
			if ( $injected[0] ) return $injected[1];
			$rows = array();
			foreach ( $this->state->activities as $activity ) {
				if ( 'new_group_meeting' !== $activity['type'] || 'groups' !== $activity['component'] || (int) ( $activity['is_spam'] ?? 0 ) !== 0 ) continue;
				$meeting = $this->state->meetings[(int) $activity['secondary_item_id']] ?? null;
				if ( ! $meeting ) continue;
				$rows[] = array( 'id' => $activity['id'], 'group_id' => $activity['item_id'], 'title' => $meeting['title'], 'meeting_id' => $meeting['id'] );
			}
			return $this->shape( $rows, $format );
		}

		if ( str_starts_with( $sql, 'SELECT DISTINCT m.meta_value as title, IF(a.component = ' ) ) {
			$this->state->record( 'read', 'source_combinations' );
			$injected = $this->fault( 'source_combinations' );
			if ( $injected[0] ) return $injected[1];
			$scopes = array();
			foreach ( $this->state->activities as $activity ) {
				if ( 'activity_comment' === $activity['type'] || (int) ( $activity['is_spam'] ?? 0 ) !== 0
					|| ( 'groups' !== $activity['component'] && ! empty( $activity['hide_sitewide'] ) ) ) continue;
				$group_id = 'groups' === $activity['component'] ? (int) $activity['item_id'] : 0;
				foreach ( $this->state->meta_values( (int) $activity['id'], 'iarf_topic_title' ) as $title ) {
					if ( '' === $title ) continue;
					$scopes[$this->state->index_key( (string) $title, $group_id )] = array( 'title' => (string) $title, 'group_id' => $group_id );
				}
			}
			return $this->shape( array_values( $scopes ), $format );
		}

		if ( str_starts_with( $sql, 'SELECT DISTINCT a.id FROM wp_bp_activity a JOIN wp_bp_activity_meta m ON m.activity_id=a.id WHERE a.component=' ) ) {
			$component = '';
			if ( ! preg_match( "/WHERE a\\.component='((?:[^']|'')*)'/", $sql, $component_match ) ) throw new RuntimeException( 'Malformed root-scope query.' );
			$component = $this->text_value( $component_match[1] );
			$group_id = null;
			if ( preg_match( '/AND a\\.item_id=(\\d+)/', $sql, $group_match ) ) $group_id = (int) $group_match[1];
			if ( ! preg_match( "/m\\.meta_value IN \\((.*)\\) ORDER BY a\\.id(?: FOR UPDATE)?/", $sql, $titles_match ) ) throw new RuntimeException( 'Malformed title-scope query.' );
			preg_match_all( "/'((?:[^']|'')*)'/", $titles_match[1], $title_matches );
			$titles = array_map( fn( $value ) => $this->text_value( $value ), $title_matches[1] );
			$rows = array();
			foreach ( $this->state->activities as $activity ) {
				if ( 'activity_comment' === $activity['type'] || $activity['component'] !== $component
					|| ( null !== $group_id && (int) $activity['item_id'] !== $group_id ) ) continue;
				foreach ( $this->state->meta_values( (int) $activity['id'], 'iarf_topic_title' ) as $title ) {
					if ( in_array( $title, $titles, true ) ) { $rows[] = array( 'id' => $activity['id'] ); break; }
				}
			}
			usort( $rows, static function ( $left, $right ) { return (int) $left['id'] <=> (int) $right['id']; } );
			return $this->shape( $rows, $format );
		}

		if ( preg_match( '/^SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM wp_bp_activity WHERE id=(\\d+)(?: FOR UPDATE)?$/', $sql, $match ) ) {
			$row = $this->state->activities[(int) $match[1]] ?? null;
			$this->state->record( 'read', 'activity_rows', array( 'id' => (int) $match[1] ) );
			return $this->shape( null === $row ? array() : array( $this->shape_activity( $row ) ), $format );
		}
		throw new RuntimeException( 'Unexpected fixture result SQL: ' . $sql );
	}

	private function parse_upsert( string $sql ): array {
		$pattern = "/^INSERT INTO wp_iarf_topics_index \\(title, group_id, theme_slug, author_id, post_count, last_active\\) VALUES \\('((?:[^']|'')*)', (\\d+), '((?:[^']|'')*)', (\\d+), (\\d+), '((?:[^']|'')*)'\\) ON DUPLICATE KEY UPDATE /";
		if ( ! preg_match( $pattern, $sql, $match ) ) throw new RuntimeException( 'Malformed fixture upsert: ' . $sql );
		return array(
			'title' => $this->text_value( $match[1]), 'group_id' => (int) $match[2],
			'theme_slug' => $this->text_value( $match[3]), 'author_id' => (int) $match[4],
			'post_count' => (int) $match[5], 'last_active' => $this->text_value( $match[6]),
		);
	}

	public function query( string $statement ) {
		$sql = $this->normalize( $statement );
		// Transaction control returns 0 on success, as wpdb does for statements it does not classify.
		if ( 'START TRANSACTION' === $sql ) {
			$this->state->record( 'transaction', 'start' );
			$this->state->transaction_snapshot = $this->state->index;
			return 0;
		}
		if ( 'COMMIT' === $sql ) {
			$this->state->record( 'transaction', 'commit' );
			$injected = $this->fault( 'commit' );
			if ( $injected[0] ) return $injected[1];
			$this->state->transaction_snapshot = null;
			return 0;
		}
		if ( 'ROLLBACK' === $sql ) {
			$this->state->record( 'transaction', 'rollback' );
			if ( null !== $this->state->transaction_snapshot ) $this->state->index = $this->state->transaction_snapshot;
			$this->state->transaction_snapshot = null;
			return 0;
		}
		// wpdb returns true for TRUNCATE (a DDL statement), not a row count.
		if ( 'TRUNCATE TABLE wp_iarf_topics_index' === $sql ) {
			$this->state->record( 'write', 'truncate' );
			$injected = $this->fault( 'truncate' );
			if ( $injected[0] ) return $injected[1];
			$this->state->index = array();
			return true;
		}
		// wpdb returns the number of rows a DELETE removed.
		if ( 'DELETE FROM wp_iarf_topics_index' === $sql ) {
			$this->state->record( 'write', 'clear' );
			$injected = $this->fault( 'clear_index' );
			if ( $injected[0] ) return $injected[1];
			$cleared = count( $this->state->index );
			$this->state->index = array();
			return $cleared;
		}
		if ( str_starts_with( $sql, 'INSERT INTO wp_iarf_topics_index ' ) ) {
			$row = $this->parse_upsert( $sql );
			$this->state->record( 'write', 'upsert', array( 'title' => $row['title'], 'group_id' => $row['group_id'] ) );
			if ( null === $this->state->fail_upsert_title || $this->state->fail_upsert_title === $row['title'] ) {
				$injected = $this->fault( 'upsert' );
				if ( $injected[0] ) return $injected[1];
			}
			$key = $this->state->index_key( $row['title'], $row['group_id'] );
			$old = $this->state->index[$key] ?? null;
			if ( null === $old ) {
				$this->state->index[$key] = $row;
				$this->state->record( 'write', 'upsert_result', array( 'result' => 1 ) );
				return 1;
			}
			$unchanged = $old['theme_slug'] === $row['theme_slug'] && $old['post_count'] === $row['post_count'] && $old['last_active'] === $row['last_active'];
			if ( $unchanged ) { $this->state->record( 'write', 'upsert_result', array( 'result' => 0 ) ); return 0; }
			$row['author_id'] = $old['author_id'];
			$this->state->index[$key] = $row;
			$this->state->record( 'write', 'upsert_result', array( 'result' => 2 ) );
			return 2;
		}
		throw new RuntimeException( 'Unexpected fixture query SQL: ' . $sql );
	}

	public function delete( string $table, array $where ) {
		if ( 'wp_iarf_topics_index' !== $table || ! isset( $where['title'], $where['group_id'] ) ) {
			throw new RuntimeException( 'Unexpected fixture delete.' );
		}
		$key = $this->state->index_key( (string) $where['title'], (int) $where['group_id'] );
		$this->state->record( 'write', 'delete', array( 'title' => (string) $where['title'], 'group_id' => (int) $where['group_id'] ) );
		$existed = array_key_exists( $key, $this->state->index );
		unset( $this->state->index[$key] );
		return $existed ? 1 : 0;
	}
}

/* Minimal WordPress/BuddyPress seams used by the real persistence functions. */
if ( ! function_exists( 'buddypress' ) ) { function buddypress() { return $GLOBALS['topic_index_bp']; } }
if ( ! function_exists( 'wp_cache_delete' ) ) { function wp_cache_delete( $key, string $group ): bool { return true; } }
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( 'wp_slash' ) ) { function wp_slash( $value ) { return $value; } }
if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( string $sql ): array {
		$GLOBALS['wpdb']->shared_state_for_fixture()->record( 'install', 'dbDelta' );
		return array();
	}
}
if ( ! function_exists( 'groups_get_groupmeta' ) ) {
	function groups_get_groupmeta( int $group_id, string $key, bool $single = false ) {
		$state = $GLOBALS['wpdb']->shared_state_for_fixture();
		$state->record( 'read', 'group_themes', array( 'group_id' => $group_id ) );
		return $state->forum_themes[$group_id] ?? array();
	}
}
if ( ! function_exists( 'bp_activity_get_meta' ) ) {
	function bp_activity_get_meta( int $activity_id, string $key, bool $single = false ) {
		$values = $GLOBALS['wpdb']->shared_state_for_fixture()->meta_values( $activity_id, $key );
		return $values ? $values[0] : '';
	}
}
if ( ! function_exists( 'bp_activity_update_meta' ) ) {
	function bp_activity_update_meta( int $activity_id, string $key, $value ) {
		$db = $GLOBALS['wpdb'];
		$state = $db->shared_state_for_fixture();
		$state->record( 'write', 'metadata', array( 'activity_id' => $activity_id, 'key' => $key ) );
		$injected = $db->consume_fixture_fault( 'metadata_write' );
		if ( $injected[0] ) {
			if ( 'diagnostic' === $injected[1] ) $db->last_error = 'fixture metadata diagnostic';
			if ( 'throw' === $injected[1] ) throw new RuntimeException( 'Injected metadata write failure.' );
			if ( 'false' === $injected[1] || 'diagnostic' === $injected[1] ) return false;
		}
		$state->set_meta( $activity_id, $key, (string) $value );
		return true;
	}
}
if ( ! function_exists( 'bp_activity_delete_meta' ) ) {
	function bp_activity_delete_meta( int $activity_id, string $key ): bool {
		$state = $GLOBALS['wpdb']->shared_state_for_fixture();
		unset( $state->metadata[$activity_id][$key] );
		return true;
	}
}

final class BP_Activity_Activity {
	public $id = 0;
	public $type = '';
	public $component = '';
	public $item_id = 0;
	public $secondary_item_id = 0;
	public $hide_sitewide = 0;
	public function __construct( $id ) {
		$row = $GLOBALS['wpdb']->shared_state_for_fixture()->activities[(int) $id] ?? null;
		if ( ! $row ) return;
		foreach ( array( 'id', 'type', 'component', 'item_id', 'secondary_item_id', 'hide_sitewide' ) as $field ) $this->$field = $row[$field] ?? 0;
	}
}

if ( ! defined( 'ABSPATH' ) ) {
	$scratch = sys_get_temp_dir() . '/iarf-topic-index-' . bin2hex( random_bytes( 6 ) ) . '/';
	$upgrade_dir = $scratch . 'wp-admin/includes/';
	if ( ! mkdir( $upgrade_dir, 0777, true ) || false === file_put_contents( $upgrade_dir . 'upgrade.php', "<?php\n" ) ) {
		throw new RuntimeException( 'Could not create the temporary dbDelta include.' );
	}
	define( 'ABSPATH', $scratch );
	register_shutdown_function( static function () use ( $upgrade_dir, $scratch ) {
		@unlink( $upgrade_dir . 'upgrade.php' );
		@rmdir( $upgrade_dir );
		@rmdir( dirname( $upgrade_dir ) );
		@rmdir( dirname( dirname( $upgrade_dir ) ) );
		@rmdir( $scratch );
	} );
}


$GLOBALS['topic_index_bp'] = (object) array(
	'activity' => (object) array( 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ),
);
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/activity/class-resource-activity-service.php';

$source_override = getenv( 'IARF_TOPIC_INDEX_TEST_SOURCE' );
$baseline_mode = is_string( $source_override ) && '' !== $source_override;
$source_path = $baseline_mode ? $source_override : __DIR__ . '/../wp-content/plugins/iarf-network/inc/topic-index-core.php';
if ( ! is_file( $source_path ) ) throw new RuntimeException( 'Topic-index source path does not exist.' );
require_once $source_path;

$checks = 0;
$states = array();
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	$checks++;
	if ( ! $condition ) throw new RuntimeException( $label );
};
$new_state = static function () use ( &$states ): TopicIndexFixtureState {
	$state = new TopicIndexFixtureState();
	$states[] = $state;
	return $state;
};
$activate = static function ( TopicIndexFixtureState $state, int $connection = 101 ): TopicIndexFixtureDB {
	$GLOBALS['wpdb'] = new TopicIndexFixtureDB( $state, $connection );
	return $GLOBALS['wpdb'];
};
$seed_topic = static function ( TopicIndexFixtureState $state, int $id, string $title, int $group_id = 7, string $component = 'groups', string $type = 'activity_update' ): void {
	$state->add_activity( array(
		'id' => $id, 'type' => $type, 'component' => $component, 'item_id' => $group_id,
		'secondary_item_id' => 0, 'hide_sitewide' => 0, 'is_spam' => 0, 'user_id' => 31,
		'date_recorded' => '2026-10-06 10:20:30',
	) );
	$state->set_meta( $id, 'iarf_topic_title', $title );
};
$event_count = static function ( TopicIndexFixtureState $state, string $operation, ?string $kind = null ): int {
	return count( array_filter( $state->events, static function ( $event ) use ( $operation, $kind ) {
		return $event['op'] === $operation && ( null === $kind || $event['kind'] === $kind );
	} ) );
};
$release_locks = static function (): void { IARF_Activity_Thread_Fence::release_request( true ); };
$error_status = static function ( $value, string $code, int $status = 503 ): bool {
	if ( ! is_wp_error( $value ) || $value->get_error_code() !== $code ) return false;
	$data = $value->get_error_data();
	return is_array( $data ) && ( $data['status'] ?? null ) === $status;
};

$selected_case = null;
foreach ( $argv ?? array() as $argument ) {
	if ( str_starts_with( $argument, '--case=' ) ) $selected_case = substr( $argument, 7 );
}
if ( null !== $selected_case && 'root_read_fault' !== $selected_case ) {
	throw new RuntimeException( 'Unknown topic-index fixture case: ' . $selected_case );
}
if ( 'root_read_fault' === $selected_case ) {
	$root_fault = $new_state();
	$activate( $root_fault );
	$seed_topic( $root_fault, 31, 'Root fault' );
	$key = $root_fault->index_key( 'Root fault', 7 );
	$root_fault->index[$key] = array(
		'title' => 'Root fault', 'group_id' => 7, 'theme_slug' => '',
		'author_id' => 8, 'post_count' => 1, 'last_active' => '2026-10-01 00:00:00',
	);
	$original_index_row = $root_fault->index[$key];
	$root_fault->faults['root_read'] = 'diagnostic';
	$result = iarf_recalculate_topic_index( 'Root fault', 7 );
	$assert( $error_status( $result, 'topic_index_unavailable' )
		&& $original_index_row === $root_fault->index[$key]
		&& 0 === $event_count( $root_fault, 'write', 'delete' )
		&& 0 === $event_count( $root_fault, 'write', 'upsert' ), 'A root-read diagnostic was treated as a clean missing root.' );
	$reads = $event_count( $root_fault, 'read' );
	$writes = $event_count( $root_fault, 'write' );
	$clears = $event_count( $root_fault, 'write', 'clear' );
	$lock_gets = $event_count( $root_fault, 'lock', 'get' );
	echo 'PASS topic-index persistence case=root_read_fault source=' . ( $baseline_mode ? 'baseline' : 'candidate' )
		. ' reads=' . $reads . ' writes=' . $writes . ' clear=' . $clears . ' lock_gets=' . $lock_gets . PHP_EOL;
	exit( 0 );
}

$live = $new_state();
$activate( $live );
$seed_topic( $live, 11, 'Live topic' );
$live->set_meta( 11, 'iarf_theme_slug', 'meetings' );
$live_result = iarf_recalculate_topic_index( 'Live topic', 7 );
$live_row = $live->index[$live->index_key( 'Live topic', 7 )] ?? null;
$root_reads_locked = count( array_filter( $live->events, static fn( $event ) => 'read' === $event['op'] && in_array( $event['kind'], array( 'root', 'stats' ), true ) && ! empty( $event['for_update'] ) ) );
$assert( ( $baseline_mode ? null === $live_result : true === $live_result )
	&& is_array( $live_row ) && 'meetings' === $live_row['theme_slug'] && 31 === $live_row['author_id']
	&& 1 === $live_row['post_count'] && '2026-10-06 10:20:30' === $live_row['last_active']
	&& ( $baseline_mode || 2 === $root_reads_locked ), 'Healthy topic upsert or locked source reads failed.' );

// A reply is filed under component 'activity' with its post's id as item_id and, if written before
// October 2026, has no topic meta: a group topic still counts it and takes its time.
$replied = $new_state();
$activate( $replied );
$seed_topic( $replied, 12, 'Replied topic' );
$replied->add_activity( array(
	'id' => 13, 'type' => 'activity_comment', 'component' => 'activity', 'item_id' => 12,
	'secondary_item_id' => 12, 'hide_sitewide' => 1, 'is_spam' => 0, 'user_id' => 32,
	'date_recorded' => '2026-10-07 08:00:00',
) );
$replied_result = iarf_recalculate_topic_index( 'Replied topic', 7 );
$replied_row = $replied->index[$replied->index_key( 'Replied topic', 7 )] ?? null;
$assert( ( $baseline_mode ? null === $replied_result : true === $replied_result )
	&& is_array( $replied_row ) && ( $baseline_mode ? 1 : 2 ) === $replied_row['post_count']
	&& ( $baseline_mode ? '2026-10-06 10:20:30' : '2026-10-07 08:00:00' ) === $replied_row['last_active'], 'A group topic did not count its reply.' );

$dead = $new_state();
$activate( $dead );
$dead->index[$dead->index_key( 'Dead topic', 4 )] = array(
	'title' => 'Dead topic', 'group_id' => 4, 'theme_slug' => '', 'author_id' => 2,
	'post_count' => 3, 'last_active' => '2026-09-01 01:02:03',
);
$dead_result = iarf_recalculate_topic_index( 'Dead topic', 4 );
$assert( ( $baseline_mode ? null === $dead_result : true === $dead_result )
	&& ! isset( $dead->index[$dead->index_key( 'Dead topic', 4 )] )
	&& 1 === $event_count( $dead, 'write', 'delete' ), 'A clean missing root did not delete its dead index row.' );

if ( ! $baseline_mode ) {
	$unchanged = $new_state();
	$activate( $unchanged );
	$seed_topic( $unchanged, 12, 'Unchanged topic' );
	$key = $unchanged->index_key( 'Unchanged topic', 7 );
	$unchanged->index[$key] = array(
		'title' => 'Unchanged topic', 'group_id' => 7, 'theme_slug' => '',
		'author_id' => 999, 'post_count' => 1, 'last_active' => '2026-10-06 10:20:30',
	);
	$unchanged_result = iarf_recalculate_topic_index( 'Unchanged topic', 7 );
	$zero_upsert = count( array_filter( $unchanged->events, static fn( $event ) => 'upsert_result' === $event['kind'] && 0 === ( $event['result'] ?? null ) ) );
	$assert( true === $unchanged_result && 1 === $zero_upsert && 999 === $unchanged->index[$key]['author_id'], 'An unchanged index write was not accepted as zero without changing author_id.' );

	foreach ( array( 'false', 'diagnostic', 'throw' ) as $mode ) {
		$root_fault = $new_state();
		$activate( $root_fault );
		$root_fault->index[$root_fault->index_key( 'Root fault', 7 )] = array( 'title' => 'Root fault', 'group_id' => 7, 'theme_slug' => '', 'author_id' => 8, 'post_count' => 1, 'last_active' => '2026-10-01 00:00:00' );
		$root_fault->faults['root_read'] = $mode;
		$result = iarf_recalculate_topic_index( 'Root fault', 7 );
		$assert( $error_status( $result, 'topic_index_unavailable' )
			&& 0 === $event_count( $root_fault, 'write', 'delete' )
			&& 0 === $event_count( $root_fault, 'write', 'upsert' )
			&& isset( $root_fault->index[$root_fault->index_key( 'Root fault', 7 )] ), 'A root lookup failure deleted or rewrote the projection.' );
	}

	foreach ( array( 'false', 'diagnostic', 'throw' ) as $mode ) {
		$stats_fault = $new_state();
		$activate( $stats_fault );
		$seed_topic( $stats_fault, 13, 'Stats fault' );
		$stats_fault->faults['stats_read'] = $mode;
		$result = iarf_recalculate_topic_index( 'Stats fault', 7 );
		$assert( $error_status( $result, 'topic_index_unavailable' )
			&& 0 === $event_count( $stats_fault, 'write', 'upsert' ), 'A stats lookup failure reached the upsert.' );
	}

	foreach ( array( 'false', 'diagnostic', 'throw' ) as $mode ) {
		$write_fault = $new_state();
		$activate( $write_fault );
		$seed_topic( $write_fault, 14, 'Write fault' );
		$write_fault->faults['upsert'] = $mode;
		$result = iarf_recalculate_topic_index( 'Write fault', 7 );
		$assert( $error_status( $result, 'topic_index_unavailable' )
			&& 1 === $event_count( $write_fault, 'write', 'upsert' )
			&& ! isset( $write_fault->index[$write_fault->index_key( 'Write fault', 7 )] ), 'An upsert failure was not returned as a safe finite error.' );
	}

	$base_meeting = static function ( TopicIndexFixtureState $state, bool $existing_metadata = false ): void {
		$state->meetings[501] = array( 'id' => 501, 'group_id' => 7, 'title' => 'Canonical Meeting' );
		$state->add_activity( array(
			'id' => 101, 'type' => 'new_group_meeting', 'component' => 'groups', 'item_id' => 7,
			'secondary_item_id' => 501, 'hide_sitewide' => 0, 'is_spam' => 0, 'user_id' => 41,
			'date_recorded' => '2026-10-06 11:00:00',
		) );
		$state->forum_themes[7] = array( array( 'slug' => 'meeting' ), array( 'slug' => 'other' ) );
		if ( $existing_metadata ) {
			$state->set_meta( 101, 'iarf_topic_title', 'Keep existing title' );
			$state->set_meta( 101, 'iarf_theme_slug', 'custom-theme' );
		}
	};

	$backfill = $new_state();
	$base_meeting( $backfill );
	$backfill_db = $activate( $backfill );
	$backfill_result = iarf_rebuild_topics_index();
	$backfill_meta = $backfill->metadata[101] ?? array();
	$backfill_gets = array_values( array_filter( $backfill->events, static fn( $event ) => 'lock' === $event['op'] && 'get' === $event['kind'] && 101 === $event['connection'] ) );
	$backfill_get_names = array_column( $backfill_gets, 'name' );
	$expected_resource = IARF_Activity_Thread_Fence::resource_lock_name( $backfill_db, 'new_group_meeting', 501 );
	$expected_topic = 'iarf-act-' . substr( hash( 'sha256', 'wp_bp_activity|topic|groups|7|Canonical Meeting' ), 0, 48 );
	$expected_root = 'iarf-act-' . substr( hash( 'sha256', 'wp_bp_activity|101' ), 0, 48 );
	$resource_first = isset( $backfill_get_names[0] ) && $expected_resource === $backfill_get_names[0];
	$topic_then_root = count( $backfill_get_names ) >= 3 && $expected_topic === $backfill_get_names[1] && $expected_root === $backfill_get_names[2];
	$fresh_for_update = count( array_filter( $backfill->events, static fn( $event ) => 'read' === $event['op'] && 'fresh_meeting_source' === $event['kind'] && ! empty( $event['for_update'] ) ) );
	$backfill_index = $backfill->index[$backfill->index_key( 'Canonical Meeting', 7 )] ?? null;
	$assert( is_array( $backfill_result ), 'The rebuild stopped with an error after replacing the index.' );
	$assert( is_array( $backfill_result ) && 1 === $backfill_result['count']
		&& array( 'Canonical Meeting' ) === ( $backfill_meta['iarf_topic_title'] ?? array() )
		&& array( 'meeting' ) === ( $backfill_meta['iarf_theme_slug'] ?? array() )
		&& is_array( $backfill_index ) && 'meeting' === $backfill_index['theme_slug']
		&& $resource_first && $topic_then_root && 1 === $fresh_for_update
		&& 1 === $event_count( $backfill, 'write', 'clear' ), 'Missing meeting metadata was not repaired and indexed under resource/topic/root admission.' );
	$assert( count( $backfill->locks ) >= 3, 'Successful repair did not retain its request lock leases.' );
	$release_locks();
	$assert( array() === $backfill->locks, 'Successful repair did not release fixture request leases.' );

	$existing = $new_state();
	$base_meeting( $existing, true );
	$activate( $existing );
	$existing_result = iarf_rebuild_topics_index();
	$existing_writes = $event_count( $existing, 'write', 'metadata' );
	$assert( is_array( $existing_result )
		&& array( 'Keep existing title' ) === $existing->metadata[101]['iarf_topic_title']
		&& array( 'custom-theme' ) === $existing->metadata[101]['iarf_theme_slug']
		&& 0 === $existing_writes, 'Repair overwrote nonempty meeting metadata.' );
	$release_locks();

	foreach ( array( 'resource', 'topic', 'root' ) as $scope ) {
		$locked = $new_state();
		$base_meeting( $locked );
		$activate( $locked );
		$competitor_db = new TopicIndexFixtureDB( $locked, 202 );
		$competitor_fence = new IARF_Activity_Thread_Fence( $competitor_db, 'wp_bp_activity' );
		if ( 'resource' === $scope ) $held = $competitor_fence->hold_resource( 'new_group_meeting', 501 );
		elseif ( 'topic' === $scope ) $held = $competitor_fence->hold_topics( array( array( 'component' => 'groups', 'group_id' => 7, 'title' => 'Canonical Meeting' ) ) );
		else $held = $competitor_fence->hold_root( 101 );
		$assert( true === $held, 'Could not acquire competing ' . $scope . ' lock.' );
		$before_index = $locked->index;
		$blocked = iarf_rebuild_topics_index();
		$assert( is_wp_error( $blocked ) && in_array( $blocked->get_error_code(), array( 'activity_thread_busy', 'activity_thread_unavailable' ), true )
			&& 0 === $event_count( $locked, 'write', 'metadata' )
			&& 0 === $event_count( $locked, 'write', 'clear' )
			&& $before_index === $locked->index, 'A competing ' . $scope . ' lock allowed repair writes or the index replacement.' );
		$release_locks();
		$retried = iarf_rebuild_topics_index();
		$assert( is_array( $retried ) && 1 === $retried['count'], 'Repair did not succeed after releasing the competing ' . $scope . ' lock.' );
		$release_locks();
	}

	foreach ( array( 'canonical_title', 'scope', 'source_identity' ) as $stale_case ) {
		$stale = $new_state();
		$base_meeting( $stale );
		$stale->mutate_before_fresh = static function ( TopicIndexFixtureState $state ) use ( $stale_case ): void {
			if ( 'canonical_title' === $stale_case ) $state->meetings[501]['title'] = 'Changed after discovery';
			elseif ( 'scope' === $stale_case ) { $state->activities[101]['item_id'] = 8; $state->meetings[501]['group_id'] = 8; }
			else $state->activities[101]['secondary_item_id'] = 502;
		};
		$activate( $stale );
		$stale_result = iarf_rebuild_topics_index();
		$assert( $error_status( $stale_result, 'topic_index_changed', 409 )
			&& 0 === $event_count( $stale, 'write', 'metadata' )
			&& 0 === $event_count( $stale, 'write', 'clear' ), 'Stale ' . $stale_case . ' source was written or cleared.' );
		$release_locks();
	}

	foreach ( array( array( 'meta_read_theme', 'throw' ), array( 'metadata_write', 'false' ), array( 'metadata_write', 'diagnostic' ), array( 'metadata_write', 'throw' ) ) as $fault_case ) {
		[ $stage, $mode ] = $fault_case;
		$failure = $new_state();
		$base_meeting( $failure );
		$failure->index['primary'] = array( 'title' => 'primary', 'group_id' => 0, 'author_id' => 1 );
		$failure->faults[$stage] = $mode;
		$activate( $failure );
		$result = iarf_rebuild_topics_index();
		$assert( is_wp_error( $result )
			&& 0 === $event_count( $failure, 'write', 'clear' )
			&& 1 === count( $failure->index )
			&& 0 === $event_count( $failure, 'write', 'upsert' ), 'A metadata ' . $stage . ' failure did not preserve the primary index before the index was replaced.' );
		$release_locks();
	}

	$discovery_failure = $new_state();
	$base_meeting( $discovery_failure );
	$discovery_failure->faults['meeting_discovery'] = 'diagnostic';
	$activate( $discovery_failure );
	$discovery_result = iarf_rebuild_topics_index();
	$assert( $error_status( $discovery_result, 'topic_index_unavailable' )
		&& 0 === $event_count( $discovery_failure, 'write', 'clear' ), 'A meeting discovery read error reached the index replacement.' );
	$release_locks();

	$abort = $new_state();
	$seed_topic( $abort, 201, 'First topic' );
	$seed_topic( $abort, 202, 'Second topic' );
	$abort->fail_upsert_title = 'Second topic';
	$abort->faults['upsert'] = 'false';
	$activate( $abort );
	$abort_result = iarf_rebuild_topics_index();
	$successful_upserts = count( array_filter( $abort->events, static fn( $event ) => 'upsert_result' === $event['kind'] ) );
	$assert( $error_status( $abort_result, 'topic_index_unavailable' )
		&& 1 === $successful_upserts
		&& 2 === $event_count( $abort, 'write', 'upsert' )
		&& 1 === $event_count( $abort, 'write', 'clear' )
		&& array() === $abort->index
		&& 1 === $event_count( $abort, 'transaction', 'rollback' ), 'A failed refill was counted as a successful row, looped onward or was not rolled back.' );
	$release_locks();

	// The replacement is all or nothing: a successful run commits once, and any failure keeps the old projection.
	$rebuild_seed = static function ( TopicIndexFixtureState $state ) use ( $seed_topic ): void {
		$seed_topic( $state, 201, 'Alpha topic' );
		$seed_topic( $state, 202, 'Beta topic' );
		$state->index[$state->index_key( 'Stale topic', 0 )] = array(
			'title' => 'Stale topic', 'group_id' => 0, 'theme_slug' => '',
			'author_id' => 2, 'post_count' => 1, 'last_active' => '2026-09-01 01:02:03',
		);
	};

	$replaced = $new_state();
	$rebuild_seed( $replaced );
	$activate( $replaced );
	$replaced_result = iarf_rebuild_topics_index();
	$assert( is_array( $replaced_result ) && 2 === $replaced_result['count']
		&& isset( $replaced->index[$replaced->index_key( 'Alpha topic', 7 )], $replaced->index[$replaced->index_key( 'Beta topic', 7 )] )
		&& ! isset( $replaced->index[$replaced->index_key( 'Stale topic', 0 )] )
		&& 1 === $event_count( $replaced, 'write', 'clear' )
		&& 1 === $event_count( $replaced, 'transaction', 'commit' )
		&& 0 === $event_count( $replaced, 'transaction', 'rollback' ), 'A successful rebuild did not replace the index in one committed transaction.' );

	foreach ( array(
		array( 'clear_index', 'false' ),
		array( 'clear_index', 'diagnostic' ),
		array( 'clear_index', 'throw' ),
		array( 'upsert', 'false' ),
		array( 'upsert', 'throw' ),
		array( 'commit', 'false' ),
		array( 'commit', 'diagnostic' ),
	) as [ $stage, $mode ] ) {
		$failed = $new_state();
		$rebuild_seed( $failed );
		$failed->fail_upsert_title = 'Beta topic';
		$failed->faults[$stage] = $mode;
		$activate( $failed );
		$before_failed = $failed->index;
		$failed_result = iarf_rebuild_topics_index();
		$assert( is_wp_error( $failed_result ) && $before_failed === $failed->index
			&& 1 === $event_count( $failed, 'transaction', 'rollback' ), 'A failed ' . $stage . ' (' . $mode . ') changed the projection or was not rolled back.' );
	}
} else {
	echo "CANDIDATE-ONLY cases skipped with IARF_TOPIC_INDEX_TEST_SOURCE baseline.\n";
}

$reads = 0; $writes = 0; $clears = 0; $lock_gets = 0;
foreach ( $states as $state ) {
	$reads += $event_count( $state, 'read' );
	$writes += $event_count( $state, 'write' );
	$clears += $event_count( $state, 'write', 'clear' );
	$lock_gets += $event_count( $state, 'lock', 'get' );
}
echo 'PASS topic-index persistence checks=' . $checks
	. ' source=' . ( $baseline_mode ? 'baseline' : 'candidate' )
	. ' reads=' . $reads . ' writes=' . $writes . ' clear=' . $clears . ' lock_gets=' . $lock_gets . PHP_EOL;
