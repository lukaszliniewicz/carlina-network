<?php

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;

		public function __construct( $code = '', $message = '', $data = array() ) {
			$this->code = $code;
			$this->message = $message;
			$this->data = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! class_exists( 'WP_REST_Controller' ) ) {
	class WP_REST_Controller {
		protected $schema = null;
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;

		public function __construct( $data = null, $status = 200 ) {
			$this->data = $data;
			$this->status = $status;
		}

		public function set_status( $status ) {
			$this->status = (int) $status;
		}

		public function get_status() {
			return $this->status;
		}

		public function get_data() {
			return $this->data;
		}

		public function set_data( $data ) {
			$this->data = $data;
		}
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = null ) {
		return $text;
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}
}
if ( ! function_exists( 'sanitize_title' ) ) {
    function sanitize_title( $value ) { return strtolower( preg_replace( '/[^a-zA-Z0-9]+/', '-', trim( (string) $value ) ) ); }
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $value ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value ) {
		return json_encode( $value );
	}
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $value ) {
		return (string) $value;
	}
}
if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
	function rest_sanitize_boolean( $value ) {
		return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		// An editor holds both the authoring capability and the moderation capability; a contributor only the first.
		if ( 'edit_others_posts' === $capability ) {
			return ! empty( $GLOBALS['calendar_save_can_edit'] ) && empty( $GLOBALS['calendar_save_contributor'] );
		}
		return 'edit_posts' === $capability && ! empty( $GLOBALS['calendar_save_can_edit'] );
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return 31;
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default = false ) {
		return $default;
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return true;
	}
}
if ( ! function_exists( 'wp_trim_words' ) ) {
	function wp_trim_words( $text, $num_words = 55 ) {
		return (string) $text;
	}
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		return $GLOBALS['calendar_save_posts'][ (int) $post_id ] ?? null;
	}
}
if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $post_data, $wp_error = false ) {
		$GLOBALS['calendar_save_effects'][] = 'shadow-update:' . (int) $post_data['ID'];
		if ( 'shadow' === $GLOBALS['calendar_save_projection_failure'] ) {
			return new WP_Error( 'test_shadow_failure', 'projection failure' );
		}
		$post_id = (int) $post_data['ID'];
		$post = get_post( $post_id );
		if ( ! $post ) {
			return $wp_error ? new WP_Error( 'test_post_missing', 'post missing' ) : 0;
		}
		$post->post_name = $post_data['post_name'];
		$post->post_title = $post_data['post_title'];
		return $post_id;
	}
}
if ( ! function_exists( 'wp_insert_post' ) ) {
	function wp_insert_post( $post_data, $wp_error = false ) {
		$GLOBALS['calendar_save_effects'][] = 'shadow-insert';
		if ( 'shadow' === $GLOBALS['calendar_save_projection_failure'] ) {
			return new WP_Error( 'test_shadow_failure', 'projection failure' );
		}
		$post_id = 900;
		$GLOBALS['calendar_save_posts'][ $post_id ] = (object) array(
			'ID'         => $post_id,
			'post_name'  => $post_data['post_name'],
			'post_title' => $post_data['post_title'],
		);
		return $post_id;
	}
}
if ( ! function_exists( 'delete_post_thumbnail' ) ) {
	function delete_post_thumbnail( $post_id ) {
		$GLOBALS['calendar_save_effects'][] = 'thumbnail-delete:' . (int) $post_id;
		return true;
	}
}
if ( ! function_exists( 'set_post_thumbnail' ) ) {
	function set_post_thumbnail( $post_id, $attachment_id ) {
		$GLOBALS['calendar_save_effects'][] = 'thumbnail-set:' . (int) $post_id;
		return true;
	}
}
if ( ! function_exists( 'wp_delete_post' ) ) {
	function wp_delete_post( $post_id, $force_delete = false ) {
		$GLOBALS['calendar_save_effects'][] = 'shadow-delete:' . (int) $post_id;
		$post = get_post( $post_id );
		unset( $GLOBALS['calendar_save_posts'][ (int) $post_id ] );
		return $post;
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		if ( 'iarf_calendar_event_changed' === $hook ) {
			$GLOBALS['calendar_save_effects'][] = 'hook:' . (int) $args[0] . ':' . (string) $args[1];
		}
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}

if ( ! function_exists( 'iarf_canonical_iana_timezone' ) ) {
	require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/helpers.php';
}

function iarf_cal_bump_public_cache_version() {
	$GLOBALS['calendar_save_effects'][] = 'cache';
	return true;
}

function iarf_cal_register_event_image_source( $event, $reason = 'event_saved' ) {
	$GLOBALS['calendar_save_effects'][] = 'image:' . (int) $event->id;
	return true;
}

function iarf_cal_post_event_activity( $event ) {
	$GLOBALS['calendar_save_effects'][] = 'activity:' . (int) $event->id;
	if ( ! empty( $GLOBALS['calendar_save_activity_failure'] ) ) {
		return false;
	}
	return true;
}

class IARF_Cal_Protected_Media {
	/** Pictures handed over after a permanent delete, for tests that look at them. */
	public static array $released = array();

	public static function release_unused_pictures( $attachment_ids ): void {
		self::$released = array_merge( self::$released, (array) $attachment_ids );
	}

	public static function picture_error_for_event( $event ): string {
		unset( $event );
		return '';
	}

	public static function apply_event_save( $event, $picture_changed = true ) {
		unset( $picture_changed );
		return self::sync_event( $event );
	}

	public static function sync_event( $event ) {
		$GLOBALS['calendar_save_effects'][] = 'media:' . (int) $event->id;
		if ( ! empty( $GLOBALS['calendar_save_media_failure'] ) ) {
			return new WP_Error( 'test_media_failure', 'media failure' );
		}
		return true;
	}
}

class IARF_Cal_Helpers {
    public static function get_event_url($event) {
        return 'https://example.test/events/' . (int) $event->id;
    }
    public static function forget_event_announcements($event_id) {
        unset($event_id);
    }
	public static function send_approval_notification( $event ) {
		$GLOBALS['calendar_save_effects'][] = array( 'approval_notification', (int) $event->id );
	}

	public static function prepare_event_for_display( $event ) {
		if ( ! empty( $GLOBALS['calendar_save_prepare_failure'] ) ) {
			throw new RuntimeException( 'response preparation failure' );
		}
		$event->event_url = 'https://example.test/calendar/' . (int) $event->id;
		return $event;
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
    class WP_REST_Request {}
}

class Calendar_Save_Request extends WP_REST_Request implements ArrayAccess {
	private $params;

	public function __construct( $params ) {
		$this->params = $params;
	}

	public function get_params() {
		return $this->params;
	}

	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}

	public function offsetExists( $offset ): bool {
		return isset( $this->params[ $offset ] );
	}

	public function offsetGet( $offset ) {
		return $this->params[ $offset ] ?? null;
	}

	public function offsetSet( $offset, $value ): void {
		$this->params[ $offset ] = $value;
	}

	public function offsetUnset( $offset ): void {
		unset( $this->params[ $offset ] );
	}
}

/**
 * Stateful SQL adapter limited to the statements exercised by this save path.
 */
class Calendar_Save_DB_Adapter {
	public $prefix = 'wp_';
	public $last_error = '';
	public $insert_id = 0;
	public $autocommit = 1;
	public $in_transaction = false;
	public $suppressed = false;
	public $fail_mode = '';
	public $fail_once = false;
	public $fail_rollback = false;
	public $triggered_failures = array();
	public $engine_overrides = array();
	public $control_calls = array();
	public $write_log = array();
	public $source_mutation_after_first_read = false;
	public $snapshot_mutation_field = 'source_revision';
	public $parent_reads = 0;
	public $last_mysql_code = 0;
	public $transaction_marker = false;
	private $transaction_snapshot = null;
	public $tables = array();

	public function __construct() {
		$this->tables = array(
			'wp_iarf_cal_events'        => array(),
			'wp_iarf_cal_tags'          => array(),
			'wp_iarf_cal_event_tags'    => array(),
			'wp_iarf_cal_notifications' => array(),
			'wp_iarf_cal_categories'    => array(),
		);
		$this->seed();
	}

	private function seed() {
		$this->tables['wp_iarf_cal_events'] = array(
			calendar_save_event_row( 1, array(
				'title' => 'Parent', 'event_type' => 'parent', 'parent_id' => 0,
				'start_date' => '2026-10-06 09:00:00', 'end_date' => '2026-10-07 10:00:00',
				'event_timezone' => 'UTC', 'status' => 'approved', 'wp_post_id' => 500,
				'slug' => 'parent', 'source_type' => 'manual', 'source_revision' => 'r1',
			)),
			calendar_save_event_row( 11, array(
				'title' => 'First', 'event_type' => 'session', 'parent_id' => 1,
				'start_date' => '2026-10-06 09:00:00', 'end_date' => '2026-10-06 10:00:00',
				'event_timezone' => 'UTC', 'status' => 'approved', 'slug' => 'first',
			)),
			calendar_save_event_row( 12, array(
				'title' => 'Second', 'event_type' => 'session', 'parent_id' => 1,
				'start_date' => '2026-10-07 09:00:00', 'end_date' => '2026-10-07 10:00:00',
				'event_timezone' => 'UTC', 'status' => 'approved', 'wp_post_id' => 501, 'slug' => 'second',
			)),
			calendar_save_event_row( 99, array(
				'title' => 'Other event', 'event_type' => 'single', 'parent_id' => 0,
				'start_date' => '2026-11-01 09:00:00', 'end_date' => '2026-11-01 10:00:00',
				'event_timezone' => 'UTC', 'status' => 'approved', 'highlighted' => 0,
			)),
		);
		$this->tables['wp_iarf_cal_tags'] = array(
			array( 'id' => 1, 'tag_name' => 'old-tag' ),
			array( 'id' => 2, 'tag_name' => 'child-tag' ),
		);
		$this->tables['wp_iarf_cal_event_tags'] = array(
			array( 'event_id' => 1, 'tag_id' => 1 ),
			array( 'event_id' => 12, 'tag_id' => 2 ),
		);
		$this->tables['wp_iarf_cal_notifications'] = array(
			array( 'id' => 70, 'event_id' => 12, 'email' => 'member@example.test', 'notify_at' => '2026-10-01 00:00:00' ),
		);
	}

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		return preg_replace_callback(
			'/%([idsf])/i',
			function ( $matches ) use ( &$index, $args ) {
				$value = $args[ $index ] ?? null;
				++$index;
				if ( 'i' === strtolower( $matches[1] ) ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				if ( 'd' === strtolower( $matches[1] ) ) {
					return is_numeric( $value ) ? (string) (int) $value : '0';
				}
				if ( 'f' === strtolower( $matches[1] ) ) {
					return is_numeric( $value ) ? (string) (float) $value : '0';
				}
				return "'" . str_replace( array( "\\", "'" ), array( "\\\\", "\\'" ), (string) $value ) . "'";
			},
			$query
		);
	}

	public function suppress_errors( $suppress = true ) {
		$previous = $this->suppressed;
		$this->suppressed = (bool) $suppress;
		return $previous;
	}

	public function get_var( $query ) {
		$this->last_error = '';
		$this->last_mysql_code = 0;
		if ( false !== strpos( $query, '@@session.autocommit' ) ) {
			return $this->autocommit;
		}
		if ( false !== strpos( $query, 'GET_LOCK' ) ) {
			return 1;
		}
		if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			return 1;
		}
		if ( preg_match( '/SELECT\s+id\s+FROM\s+`?wp_iarf_cal_tags`?\s+WHERE\s+tag_name\s*=\s*\'(.*)\'/i', $query, $matches ) ) {
			$row = $this->find_row( 'wp_iarf_cal_tags', 'tag_name', stripslashes( $matches[1] ) );
			return $row ? $row['id'] : null;
		}
		if ( preg_match( '/SELECT\s+status\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $matches ) ) {
			$row = $this->find_row( 'wp_iarf_cal_events', 'id', $matches[1] );
			return $row ? $row['status'] : null;
		}
		return null;
	}

	public function get_results( $query, $output = null ) {
		$this->last_error = '';
		$this->last_mysql_code = 0;
		if ( false !== strpos( $query, 'information_schema.TABLES' ) ) {
			preg_match_all( "/'([^']+)'/", $query, $matches );
			$rows = array();
			foreach ( $matches[1] as $table_name ) {
				if ( ! array_key_exists( $table_name, $this->tables ) || 'missing' === ( $this->engine_overrides[ $table_name ] ?? '' ) ) {
					continue;
				}
				$rows[] = array(
					'TABLE_NAME' => $table_name,
					'ENGINE'     => $this->engine_overrides[ $table_name ] ?? 'InnoDB',
				);
			}
			return $rows;
		}
		if ( preg_match( "/SELECT \* FROM `?wp_iarf_cal_notifications`? WHERE event_id = (\d+) AND status IN \('pending', 'reschedule_expired'\) ORDER BY id FOR UPDATE/i", $query, $matches ) ) {
			return $this->format_rows( array_values( array_filter( $this->tables['wp_iarf_cal_notifications'], static function ( $row ) use ( $matches ) { return (int) $row['event_id'] === (int) $matches[1] && in_array( $row['status'] ?? '', array( 'pending', 'reschedule_expired' ), true ); } ) ), $output );
		}
		if ( false !== strpos( $query, 'wp_iarf_cal_categories' ) ) {
			return array();
		}
		if ( preg_match( '/SELECT\s+id\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+highlighted\s*=\s*1\s+AND\s+id\s*!=\s*(\d+)/i', $query, $matches ) ) {
			$rows = array();
			foreach ( $this->tables['wp_iarf_cal_events'] as $row ) {
				if ( (int) $row['highlighted'] === 1 && (int) $row['id'] !== (int) $matches[1] ) {
					$rows[] = array( 'id' => $row['id'] );
				}
			}
			return $this->format_rows( $rows, $output );
		}
		if ( preg_match( '/SELECT\s+\*\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+recurrence_id\s*=\s*\'(.*?)\'\s+AND\s+id\s*!=\s*(\d+)\s+AND\s+status\s*=\s*\'pending\'/is', $query, $matches ) ) {
			$rows = array();
			foreach ( $this->tables['wp_iarf_cal_events'] as $row ) {
				if ( (string) ( $row['recurrence_id'] ?? '' ) === stripslashes( $matches[1] ) && (int) $row['id'] !== (int) $matches[2] && 'pending' === ( $row['status'] ?? '' ) && 'session' !== ( $row['event_type'] ?? '' ) ) {
					$rows[] = $row;
				}
			}
			return $this->format_rows( $rows, $output );
		}
		if ( preg_match( '/SELECT\s+id\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+recurrence_id\s*=\s*\'(.*)\'/i', $query, $matches ) ) {
			$rows = array();
			foreach ( $this->tables['wp_iarf_cal_events'] as $row ) {
				if ( (string) ( $row['recurrence_id'] ?? '' ) === stripslashes( $matches[1] ) ) {
					$rows[] = array( 'id' => $row['id'] );
				}
			}
			return $this->format_rows( $rows, $output );
		}
		if ( preg_match( '/SELECT\s+\*\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+parent_id\s*=\s*(\d+)\s+AND\s+event_type\s*=\s*\'session\'\s+ORDER\s+BY\s+(?:id|start_date)(?:\s+FOR\s+UPDATE)?/i', $query, $matches ) ) {
			$rows = array_values( array_filter( $this->tables['wp_iarf_cal_events'], static function ( $row ) use ( $matches ) {
				return (int) $row['parent_id'] === (int) $matches[1] && 'session' === $row['event_type'];
			} ) );
			if ( false !== stripos( $query, 'ORDER BY start_date' ) ) {
				usort( $rows, static function ( $left, $right ) {
					return strcmp( (string) $left['start_date'], (string) $right['start_date'] );
				} );
			} else {
				usort( $rows, static function ( $left, $right ) {
					return (int) $left['id'] <=> (int) $right['id'];
				} );
			}
			return $this->format_rows( $rows, $output );
		}
		if ( preg_match( '/SELECT\s+([a-z_,\s]+)\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+parent_id\s*=\s*(\d+)\s+AND\s+event_type\s*=\s*\'session\'(?:\s+ORDER\s+BY\s+(?:id|start_date))?/i', $query, $matches ) ) {
			$columns = array_map( 'trim', explode( ',', str_replace( '`', '', $matches[1] ) ) );
			$rows = array_values( array_filter( $this->tables['wp_iarf_cal_events'], static function ( $row ) use ( $matches ) {
				return (int) $row['parent_id'] === (int) $matches[2] && 'session' === $row['event_type'];
			} ) );
			return $this->format_rows( array_map( static function ( $row ) use ( $columns ) {
				return array_intersect_key( $row, array_flip( $columns ) );
			}, $rows ), $output );
		}
		if ( preg_match( "/SELECT\s+DISTINCT remind_before\s+FROM\s+`?wp_iarf_cal_notifications`?\s+WHERE\s+event_id = (\d+)\s+AND status IN \('pending', 'reschedule_expired'\)/i", $query, $matches ) ) {
			$leads = array();
			foreach ( $this->tables['wp_iarf_cal_notifications'] ?? array() as $row ) {
				if ( (int) $row['event_id'] === (int) $matches[1] && in_array( $row['status'], array( 'pending', 'reschedule_expired' ), true ) ) {
					$leads[ (int) $row['remind_before'] ] = array( 'remind_before' => (int) $row['remind_before'] );
				}
			}
			return $this->format_rows( array_values( $leads ), $output );
		}
		$this->last_error = 'Unsupported test read.';
		return false;
	}

	public function get_row( $query, $output = null ) {
		if ( false !== stripos( $query, 'SHOW ERRORS LIMIT 1' ) ) {
			$code = $this->last_mysql_code;
			$this->last_error = '';
			return $this->format_row( array( 'Code' => $code ), $output );
		}
		$this->last_error = '';
		$this->last_mysql_code = 0;
		if ( preg_match( '/SELECT\s+\*\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $matches ) ) {
			$id = (int) $matches[1];
			$row = $this->find_row( 'wp_iarf_cal_events', 'id', $id );
			if ( 1 === $id && $this->source_mutation_after_first_read ) {
				++$this->parent_reads;
				if ( 1 === $this->parent_reads && $row ) {
					$value = 'working_group_id' === $this->snapshot_mutation_field ? 55 : 'changed-after-read';
					$this->mutate_row( 'wp_iarf_cal_events', 'id', 1, array( $this->snapshot_mutation_field => $value ) );
				}
			}
			return $row ? $this->format_row( $row, $output ) : null;
		}
		if ( preg_match( '/SELECT \* FROM `?wp_iarf_cal_notifications`? WHERE id = (\d+)/i', $query, $matches ) ) {
			$row = $this->find_row( 'wp_iarf_cal_notifications', 'id', (int) $matches[1] );
			return $row ? $this->format_row( $row, $output ) : null;
		}
		if ( preg_match( '/SELECT\s+event_type\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $matches ) ) {
			$row = $this->find_row( 'wp_iarf_cal_events', 'id', (int) $matches[1] );
			return $row ? $this->format_row( array( 'event_type' => $row['event_type'] ), $output ) : null;
		}
		if ( preg_match( '/SELECT\s+id\s+FROM\s+`?wp_iarf_cal_tags`?\s+WHERE\s+tag_name\s*=\s*\'(.*)\'/i', $query, $matches ) ) {
			$name = stripslashes( $matches[1] );
			$row = $this->find_row( 'wp_iarf_cal_tags', 'tag_name', $name );
			return $row ? $this->format_row( array( 'id' => $row['id'] ), $output ) : null;
		}
		$this->last_error = 'Unsupported test row read.';
		return false;
	}

	public function get_col( $query ) {
		$rows = $this->get_results( $query, ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		return array_map( static function ( $row ) {
			return reset( $row );
		}, $rows );
	}

	public function query( $query ) {
		$this->last_error = '';
		$this->last_mysql_code = 0;
		$statement = strtoupper( trim( $query ) );
		if ( 'START TRANSACTION' === $statement ) {
			$this->control_calls[] = 'START';
			if ( 'begin' === $this->fail_mode ) {
				$this->triggered_failures[] = 'begin';
				return $this->fail_query( 'Injected start failure.', 1213 );
			}
			$this->transaction_snapshot = serialize( $this->tables );
			$this->in_transaction = true;
			return 0;
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $statement ) {
			$this->control_calls[] = 'COMMIT';
			if ( 'commit_active' === $this->fail_mode ) {
				$this->triggered_failures[] = 'commit_active';
				return $this->fail_query( 'Injected commit failure.', 1213 );
			}
			if ( 'commit_ambiguous' === $this->fail_mode ) {
				$this->triggered_failures[] = 'commit_ambiguous';
				$this->in_transaction = false;
				$this->transaction_snapshot = null;
				return $this->fail_query( 'Commit outcome is ambiguous.', 2013 );
			}
			$this->in_transaction = false;
			$this->transaction_snapshot = null;
			return 0;
		}
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $statement ) {
			$this->control_calls[] = 'ROLLBACK';
			if ( 'rollback' === $this->fail_mode || $this->fail_rollback ) {
				$this->triggered_failures[] = 'rollback';
				return $this->fail_query( 'Injected rollback failure.', 1213 );
			}
			if ( $this->transaction_snapshot ) {
				$this->tables = unserialize( $this->transaction_snapshot, array( 'allowed_classes' => false ) );
			}
			$this->in_transaction = false;
			$this->transaction_snapshot = null;
			return 0;
		}
		if ( preg_match( '/^SAVEPOINT\s+/i', $query ) ) {
			return 0;
		}
		if ( preg_match( '/^RELEASE\s+SAVEPOINT\s+/i', $query ) ) {
			if ( ! $this->in_transaction ) {
				return $this->fail_query( 'Unknown savepoint.', 1305 );
			}
			return 0;
		}
		if ( preg_match( '/UPDATE\s+`?wp_iarf_cal_events`?\s+SET\s+updated_at\s*=\s*CASE\s+WHEN\s+status\s*=\s*\'trash\'\s+THEN\s+updated_at\s+ELSE\s+UTC_TIMESTAMP\(\)\s+END,\s*status\s*=\s*\'trash\'\s+WHERE\s+id\s+IN\s*\(([\d,\s]+)\)/i', $query, $matches ) ) {
			$ids = array_map( 'intval', explode( ',', $matches[1] ) );
			$count = 0;
			foreach ( $this->tables['wp_iarf_cal_events'] as &$row ) {
				if ( in_array( (int) $row['id'], $ids, true ) && 'trash' !== $row['status'] ) {
					$row['status'] = 'trash';
					$row['updated_at'] = gmdate( 'Y-m-d H:i:s' );
					++$count;
				}
			}
			unset( $row );
			return $count;
		}
		if ( preg_match( '/UPDATE\s+`?wp_iarf_cal_events`?\s+SET\s+highlighted\s*=\s*0,\s*updated_at\s*=\s*UTC_TIMESTAMP\(\)\s+WHERE\s+highlighted\s*=\s*1\s+AND\s+id\s*!=\s*(\d+)/i', $query, $matches ) ) {
			$this->write_log[] = array( 'highlight_clear', (int) $matches[1] );
			$count = 0;
			foreach ( $this->tables['wp_iarf_cal_events'] as &$row ) {
				if ( (int) $row['highlighted'] === 1 && (int) $row['id'] !== (int) $matches[1] ) {
					$row['highlighted'] = 0;
					$row['updated_at'] = gmdate( 'Y-m-d H:i:s' );
					++$count;
				}
			}
			unset( $row );
			return $count;
		}
		if ( preg_match( '/INSERT\s+INTO\s+`?wp_iarf_cal_tags`?\s*\(tag_name\)\s*VALUES\s*\(\'(.*)\'\)\s+ON\s+DUPLICATE\s+KEY\s+UPDATE/i', $query, $matches ) ) {
			$this->write_log[] = array( 'tag_upsert' );
			if ( 'tag_upsert' === $this->fail_mode ) {
				$this->triggered_failures[] = 'tag_upsert';
				return $this->fail_query( 'Injected tag failure.', 1062 );
			}
			$name = stripslashes( $matches[1] );
			$row = $this->find_row( 'wp_iarf_cal_tags', 'tag_name', $name );
			if ( ! $row ) {
				$id = $this->next_id( 'wp_iarf_cal_tags' );
				$this->tables['wp_iarf_cal_tags'][] = array( 'id' => $id, 'tag_name' => $name );
				$this->insert_id = $id;
				return 1;
			}
			$this->insert_id = (int) $row['id'];
			return 0;
		}
		if ( preg_match( '/^DELETE\s+FROM\s+`?([a-zA-Z0-9_]+)`?\s+WHERE\s+([a-zA-Z0-9_]+)\s+IN\s*\(([^)]+)\)/i', trim( $query ), $matches ) ) {
			$table = $matches[1];
			$field = $matches[2];
			$ids = array_map( 'intval', explode( ',', $matches[3] ) );
			$before = count( $this->tables[ $table ] ?? array() );
			$this->tables[ $table ] = array_values( array_filter( $this->tables[ $table ] ?? array(), static function ( $row ) use ( $field, $ids ) {
				return ! in_array( (int) ( $row[ $field ] ?? 0 ), $ids, true );
			} ) );
			return $before - count( $this->tables[ $table ] );
		}
		if ( preg_match( "/^UPDATE\s+`?wp_iarf_cal_notifications`?\s+SET\s.*\sWHERE\s+event_id = (\d+)\s+AND remind_before = (\d+)\s+AND status IN \('pending', 'reschedule_expired'\)/is", $query, $matches ) ) {
			$queued = array_filter( $this->tables['wp_iarf_cal_notifications'] ?? array(), static function ( $row ) use ( $matches ) {
				return (int) $row['event_id'] === (int) $matches[1] && (int) $row['remind_before'] === (int) $matches[2] && in_array( $row['status'], array( 'pending', 'reschedule_expired' ), true );
			} );
			if ( empty( $queued ) ) {
				return 0;
			}
			$this->last_error = 'Unsupported test reminder move.';
			return false;
		}
		$this->last_error = 'Unsupported test query.';
		return false;
	}

	public function update( $table, $data, $where ) {
		$this->last_error = '';
		$this->write_log[] = array( 'update', $table, $where, $data );
		if ( 'notification_update' === $this->fail_mode && 'wp_iarf_cal_notifications' === $table ) {
			$this->triggered_failures[] = 'notification_update';
			return $this->fail_query( 'Injected notification update failure.', 1213 );
		}
		if ( $this->should_fail_update( $table, $where ) ) {
			return $this->fail_query( 'Injected update failure.', 1213 );
		}
		$count = 0;
		foreach ( $this->tables[ $table ] as &$row ) {
			if ( ! $this->matches( $row, $where ) ) {
				continue;
			}
			$changed = false;
			foreach ( $data as $field => $value ) {
				if ( ! array_key_exists( $field, $row ) || $row[ $field ] !== $value ) {
					$changed = true;
				}
				$row[ $field ] = $value;
			}
			if ( $changed ) {
				$row['updated_at'] = '2026-10-06 12:00:00';
				++$count;
			}
		}
		unset( $row );
		return $count;
	}

	public function insert( $table, $data ) {
		$this->last_error = '';
		$this->write_log[] = array( 'insert', $table, $data );
		if ( 'insert' === $this->fail_mode && 'wp_iarf_cal_events' === $table ) {
			$this->triggered_failures[] = 'insert';
			return $this->fail_query( 'Injected insert failure.', 1062 );
		}
		if ( 'tag_link' === $this->fail_mode && 'wp_iarf_cal_event_tags' === $table ) {
			$this->triggered_failures[] = 'tag_link';
			return $this->fail_query( 'Injected tag link failure.', 1062 );
		}
		if ( 'wp_iarf_cal_events' === $table ) {
			$id = $this->next_id( $table );
			$this->insert_id = $id;
			$this->tables[ $table ][] = calendar_save_event_row( $id, $data );
			return 1;
		}
		if ( 'wp_iarf_cal_tags' === $table ) {
			$id = $this->next_id( $table );
			$this->insert_id = $id;
			$this->tables[ $table ][] = array( 'id' => $id, 'tag_name' => $data['tag_name'] );
			return 1;
		}
		$this->tables[ $table ][] = $data;
		$this->insert_id = 0;
		return 1;
	}

	public function delete( $table, $where ) {
		$this->last_error = '';
		$this->write_log[] = array( 'delete', $table, $where );
		if ( 'notification_delete' === $this->fail_mode && 'wp_iarf_cal_notifications' === $table ) {
			$this->triggered_failures[] = 'notification_delete';
			return $this->fail_query( 'Injected notification delete failure.', 1213 );
		}
		$before = count( $this->tables[ $table ] ?? array() );
		$this->tables[ $table ] = array_values( array_filter( $this->tables[ $table ] ?? array(), function ( $row ) use ( $where ) {
			return ! $this->matches( $row, $where );
		} ) );
		return $before - count( $this->tables[ $table ] );
	}

	private function should_fail_update( $table, $where ) {
		if ( 'wp_iarf_cal_events' !== $table || $this->fail_once ) {
			return false;
		}
		$id = isset( $where['id'] ) ? (int) $where['id'] : 0;
		$should_fail = ( 'parent' === $this->fail_mode && 1 === $id ) || ( 'child' === $this->fail_mode && 11 === $id );
		if ( $should_fail ) {
			$this->fail_once = true;
			$this->triggered_failures[] = $this->fail_mode;
		}
		return $should_fail;
	}

	private function fail_query( $message, $code ) {
		$this->last_error = $message;
		$this->last_mysql_code = $code;
		return false;
	}

	private function matches( $row, $where ) {
		foreach ( $where as $field => $value ) {
			if ( ! array_key_exists( $field, $row ) || (string) $row[ $field ] !== (string) $value ) {
				return false;
			}
		}
		return true;
	}

	private function find_row( $table, $field, $value ) {
		foreach ( $this->tables[ $table ] ?? array() as $row ) {
			if ( array_key_exists( $field, $row ) && (string) $row[ $field ] === (string) $value ) {
				return $row;
			}
		}
		return null;
	}

	public function find_test_event( $id ) {
		return $this->find_row( 'wp_iarf_cal_events', 'id', (int) $id );
	}

	private function mutate_row( $table, $field, $value, $data ) {
		foreach ( $this->tables[ $table ] as &$row ) {
			if ( array_key_exists( $field, $row ) && (string) $row[ $field ] === (string) $value ) {
				foreach ( $data as $key => $new_value ) {
					$row[ $key ] = $new_value;
				}
				break;
			}
		}
		unset( $row );
	}

	private function next_id( $table ) {
		$ids = array_map( static function ( $row ) {
			return (int) ( $row['id'] ?? 0 );
		}, $this->tables[ $table ] ?? array() );
		return $ids ? max( $ids ) + 1 : 1;
	}

	private function format_row( $row, $output ) {
		return ARRAY_A === $output ? $row : (object) $row;
	}

	private function format_rows( $rows, $output ) {
		return array_map( function ( $row ) use ( $output ) {
			return $this->format_row( $row, $output );
		}, $rows );
	}
}

function calendar_save_event_row( $id, $overrides = array() ) {
	$defaults = array(
		'id' => (int) $id,
		'title' => 'Event',
		'description' => 'Description',
		'image_id' => 0,
		'image_url' => '',
		'image_position' => 'center center',
		'video_id' => 0,
		'video_url' => '',
		'video_type' => null,
		'working_group_id' => null,
		'organiser_type' => 'community',
		'organiser_detail' => '',
		'organisers' => '',
		'start_date' => '2026-10-06 09:00:00',
		'end_date' => '2026-10-06 10:00:00',
		'location_type' => 'online',
		'location_detail' => '',
		'online_link' => '',
		'online_link_pending' => 0,
		'country' => '',
		'read_more_link' => '',
		'course_link' => null,
		'contact_person' => '',
		'contact_user_id' => null,
		'source_type' => null,
		'source_id' => 0,
		'source_sub_id' => 0,
		'source_revision' => null,
		'contributors' => null,
		'category_id' => 7,
		'created_by' => 31,
		'created_at' => '2026-09-01 10:00:00',
		'updated_at' => '2026-10-01 10:00:00',
		'status' => 'approved',
		'slug' => 'event-' . (int) $id,
		'wp_post_id' => 0,
		'event_timezone' => 'UTC',
		'all_day' => 0,
		'highlighted' => 0,
		'login_not_required' => 0,
		'requires_registration' => 0,
		'ask_attendance' => 0,
		'registration_link' => null,
		'registration_deadline' => null,
		'use_override_link' => 0,
		'override_link' => null,
		'parent_id' => 0,
		'event_type' => 'single',
		'recurrence_id' => null,
		'recurrence_type' => null,
		'recurrence_end_type' => null,
		'recurrence_end_date' => null,
		'recurrence_occurrences' => null,
		'group_reminder_choice' => null,
		'group_reminder_by_admin' => 0,
		'allowed_users' => null,
	);
	return array_merge( $defaults, $overrides );
}

function calendar_save_reset( $fail_mode = '' ) {
	$database = new Calendar_Save_DB_Adapter();
	$database->fail_mode = $fail_mode;
	$GLOBALS['wpdb'] = $database;
	$GLOBALS['calendar_save_can_edit'] = true;
	$GLOBALS['calendar_save_effects'] = array();
	$GLOBALS['calendar_save_projection_failure'] = '';
	$GLOBALS['calendar_save_activity_failure'] = false;
	$GLOBALS['calendar_save_media_failure'] = false;
	$GLOBALS['calendar_save_prepare_failure'] = false;
	$GLOBALS['calendar_save_response_failure'] = false;
	$GLOBALS['calendar_save_posts'] = array(
		500 => (object) array( 'ID' => 500, 'post_name' => 'parent', 'post_title' => 'Parent' ),
		501 => (object) array( 'ID' => 501, 'post_name' => 'second', 'post_title' => 'Second' ),
	);
	return $database;
}

function calendar_save_sessions( $updates = array() ) {
	$sessions = array(
		array( 'id' => 11, 'title' => 'First', 'start_date' => '2026-10-06 09:00:00', 'end_date' => '2026-10-06 10:00:00' ),
		array( 'id' => 12, 'title' => 'Second', 'start_date' => '2026-10-07 09:00:00', 'end_date' => '2026-10-07 10:00:00' ),
	);
	foreach ( $updates as $index => $update ) {
		$sessions[ $index ] = array_merge( $sessions[ $index ], $update );
	}
	return $sessions;
}

function calendar_save_request( $sessions, $extra = array() ) {
	return new Calendar_Save_Request( array_merge(
		array(
			'id' => 1,
			'has_sessions' => true,
			'event_timezone' => 'UTC',
			'sessions' => $sessions,
		),
		$extra
	) );
}
