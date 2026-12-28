<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = [] ) {
		$this->code = (string) $code;
		$this->message = (string) $message;
		$this->data = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function do_action( ...$args ) { $GLOBALS['catalogue_text_actions'][] = $args; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function wp_kses_post( $value ) {
	$value = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $value );
	return strip_tags( $value, '<p><strong><em><a><br>' );
}
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function maybe_serialize( $value ) { return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value; }
function maybe_unserialize( $value ) {
	if ( ! is_string( $value ) ) return $value;
	$unserialized = @unserialize( $value, [ 'allowed_classes' => false ] );
	return false !== $unserialized || 'b:0;' === $value ? $unserialized : $value;
}
function absint( $value ) { return abs( (int) $value ); }
function esc_url_raw( $value ) { return (string) $value; }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function rest_ensure_response( $value ) { return $value; }
function rest_sanitize_boolean( $value ) { return (bool) $value; }
function get_current_user_id() { return 42; }
function current_user_can( $capability ) { return 'manage_options' === $capability && ! empty( $GLOBALS['catalogue_can_manage'] ); }
function user_can( $user_id, $capability, ...$args ) {
	if ( 'read_post' === $capability ) return ! in_array( (int) ( $args[0] ?? 0 ), $GLOBALS['catalogue_unreadable_ids'], true );
	return 42 === (int) $user_id && current_user_can( $capability );
}
function is_super_admin( $user_id = null ) { return false; }
function wp_cache_delete( $key, $group = '' ) { $GLOBALS['catalogue_cache_deletes'][] = [ $key, $group ]; return true; }
function wp_verify_nonce( $nonce, $action ) { return 'valid-rest-nonce' === $nonce && 'wp_rest' === $action ? 1 : false; }
function wp_get_attachment_image_src( $attachment_id, $size = 'thumbnail' ) {
	$post = $GLOBALS['catalogue_posts'][(int) $attachment_id] ?? null;
	return is_object( $post ) && 'image/' === substr( (string) ( $post->post_mime_type ?? '' ), 0, 6 )
		? [ 'https://ordinary.test/' . (int) $attachment_id . '-' . $size . '.jpg', 640, 360, true ]
		: false;
}
function wp_get_attachment_url( $attachment_id ) {
	$post = $GLOBALS['catalogue_posts'][(int) $attachment_id] ?? null;
	return is_object( $post ) && 'image/' === substr( (string) ( $post->post_mime_type ?? '' ), 0, 6 )
		? 'https://ordinary.test/' . (int) $attachment_id . '.jpg'
		: false;
}
function get_post_type( $post_id ) { return (string) ( $GLOBALS['catalogue_posts'][(int) $post_id]->post_type ?? '' ); }
function get_post( $post_id ) { return $GLOBALS['catalogue_posts'][(int) $post_id] ?? null; }
function get_post_mime_type( $post_id ) { return (string) ( $GLOBALS['catalogue_posts'][(int) $post_id]->post_mime_type ?? '' ); }
function iarf_is_network_app_media_attachment( $attachment_id ) { return in_array( (int) $attachment_id, $GLOBALS['catalogue_network_ids'], true ); }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php';

function get_option( $name, $default = false ) {
	if ( array_key_exists( (string) $name, $GLOBALS['catalogue_option_cache'] ) ) return $GLOBALS['catalogue_option_cache'][(string) $name];
	$row = $GLOBALS['wpdb']->option_rows[(string) $name] ?? null;
	return null === $row ? $default : maybe_unserialize( $row['option_value'] );
}
function update_option( $name, $value, $autoload = null ) {
	$name = (string) $name;
	if ( 'iarf_lms_intro_html' === $name && ! empty( $GLOBALS['catalogue_fail_intro_write'] ) ) {
		$GLOBALS['catalogue_fail_intro_write'] = false;
		return false;
	}
	$GLOBALS['wpdb']->option_rows[$name] = [
		'option_value' => maybe_serialize( $value ),
		'autoload' => false === $autoload ? 'no' : 'yes',
	];
	$GLOBALS['catalogue_option_cache'][$name] = $value;
	return true;
}

final class Catalogue_Fake_WPDB {
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public $last_error = '';
	public $option_rows = [];
	public $active = false;
	public $suppressed = false;
	public $next_prepared = 0;
	public $prepared = [];
	public $header_writes = 0;
	public $fail_next_header_write = false;
	public $queries = [];

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$key = '__catalogue_prepared_' . ++$this->next_prepared . '__';
		$this->prepared[$key] = [ (string) $query, $args ];
		return $key;
	}
	private function unpack( $query ) { return $this->prepared[(string) $query] ?? [ (string) $query, [] ]; }
	public function get_var( $query ) {
		if ( 'SELECT @@session.autocommit' === $query ) return 1;
		$this->last_error = 'Unexpected get_var query.';
		return null;
	}
	public function get_row( $query, $output = null ) {
		[ $sql, $args ] = $this->unpack( $query );
		$this->queries[] = $sql;
		if ( false !== strpos( $sql, 'SHOW ERRORS' ) ) return [ 'Code' => 1305 ];
		if ( false !== strpos( $sql, 'WHERE option_name = %s' ) ) {
			if ( false !== strpos( $sql, 'FOR UPDATE' ) && ! $this->active ) {
				$this->last_error = 'FOR UPDATE outside transaction';
				return null;
			}
			$name = (string) ( $args[0] ?? '' );
			return $this->option_rows[$name] ?? null;
		}
		$this->last_error = 'Unexpected get_row query.';
		return null;
	}
	public function get_results( $query, $output = null ) {
		[ $sql, $args ] = $this->unpack( $query );
		$this->queries[] = $sql;
		if ( false !== strpos( $sql, 'WHERE option_name IN (%s, %s)' ) ) {
			$rows = [];
			foreach ( $args as $name ) {
				if ( isset( $this->option_rows[(string) $name] ) ) {
					$rows[] = [ 'option_name' => (string) $name, 'option_value' => $this->option_rows[(string) $name]['option_value'] ];
				}
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'FROM wp_iarf_media_references' ) ) {
			[ $type, $reference_id, $sub_id, $role ] = $args;
			$rows = [];
			foreach ( $GLOBALS['catalogue_refs'] as $reference ) {
				if ( $reference['reference_type'] === $type && $reference['reference_id'] === (int) $reference_id
					&& $reference['reference_sub_id'] === (int) $sub_id && $reference['role'] === $role
				) {
					$rows[] = [ 'id' => $reference['id'], 'object_id' => $reference['object_id'] ];
				}
			}
			usort( $rows, static fn( $a, $b ) => $a['id'] <=> $b['id'] );
			return $rows;
		}
		$this->last_error = 'Unexpected get_results query.';
		return null;
	}
	public function query( $query ) {
		[ $sql, $args ] = $this->unpack( $query );
		$this->queries[] = $sql;
		$this->last_error = '';
		if ( 0 === strpos( $sql, 'SAVEPOINT ' ) || 0 === strpos( $sql, 'RELEASE SAVEPOINT ' ) ) {
			if ( ! $this->active ) {
				$this->last_error = 'SAVEPOINT does not exist';
				return false;
			}
			return 0;
		}
		if ( false !== strpos( $sql, 'INSERT INTO wp_options' ) && false !== strpos( $sql, 'ON DUPLICATE KEY UPDATE' ) ) {
			if ( $this->fail_next_header_write ) {
				$this->fail_next_header_write = false;
				$this->last_error = 'Simulated option storage failure';
				return false;
			}
			[ $name, $value, $autoload ] = $args;
			$this->option_rows[(string) $name] = [ 'option_value' => (string) $value, 'autoload' => (string) $autoload ];
			$this->header_writes++;
			return 1;
		}
		$this->last_error = 'Unexpected query.';
		return false;
	}
	public function suppress_errors( $suppress = null ) {
		$previous = $this->suppressed;
		if ( null !== $suppress ) $this->suppressed = (bool) $suppress;
		return $previous;
	}
}

final class IARF_Course_Service {
	// No default organiser is offered in this test.
	public static function default_organiser_summary(): ?array {
		return null;
	}
}
final class IARF_LMS_Enrollment_Service {}
final class IARF_LMS_Zoom_Service {
	// Zoom is not configured in this test, so the settings answer reports it as not connected.
	public function get_settings(): array {
		return array();
	}
}
final class IARF_LMS_Library_Sync_Service {}
final class IARF_LMS_Contributor_Service {}

final class IARF_LMS_Course_Image_Media_Service {
	public static function is_network_attachment( $attachment_id ) { return iarf_is_network_app_media_attachment( $attachment_id ); }
}

final class IARF_Media_Registry {
	public static $fail_upsert_after_write = false;
	public static $fail_delete_after_write = false;
	public static $mutation_count = 0;
	public static $released_ids = [];

	public static function get_object_by_attachment_id( $attachment_id ) {
		foreach ( $GLOBALS['catalogue_objects'] as $object ) {
			if ( (int) $object['legacy_attachment_id'] === (int) $attachment_id ) return $object;
		}
		return null;
	}
	public static function release_request_cache_for_object( $object_id ) { self::$released_ids[] = (int) $object_id; }
	public static function get_references( $object_id ) {
		return array_values( array_filter( $GLOBALS['catalogue_refs'], static fn( $row ) => (int) $row['object_id'] === (int) $object_id ) );
	}
	public static function upsert_reference( $object_id, $args ) {
		$identity = [
			'object_id' => (int) $object_id,
			'reference_type' => (string) $args['reference_type'],
			'reference_id' => (int) $args['reference_id'],
			'reference_sub_id' => (int) $args['reference_sub_id'],
			'role' => (string) $args['role'],
		];
		foreach ( $GLOBALS['catalogue_refs'] as &$reference ) {
			if ( self::same_identity( $reference, $identity ) ) {
				$changed = ( $reference['visibility'] ?? '' ) !== $args['visibility'] || (int) ( $reference['owner_user_id'] ?? 0 ) !== (int) $args['owner_user_id'];
				$reference_id = (int) $reference['id'];
				$reference = array_merge( $reference, $identity, [ 'visibility' => $args['visibility'], 'owner_user_id' => (int) $args['owner_user_id'] ] );
				if ( $changed ) self::$mutation_count++;
				unset( $reference );
				if ( self::$fail_upsert_after_write ) { self::$fail_upsert_after_write = false; return new WP_Error( 'media_reference_write_failed', 'Simulated post-write failure.' ); }
				return $reference_id;
			}
		}
		unset( $reference );
		$id = ++$GLOBALS['catalogue_next_ref_id'];
		$GLOBALS['catalogue_refs'][] = array_merge( $identity, [
			'id' => $id,
			'visibility' => (string) $args['visibility'],
			'owner_user_id' => (int) $args['owner_user_id'],
			'group_id' => (int) ( $args['group_id'] ?? 0 ),
		] );
		self::$mutation_count++;
		if ( self::$fail_upsert_after_write ) { self::$fail_upsert_after_write = false; return new WP_Error( 'media_reference_write_failed', 'Simulated post-write failure.' ); }
		return $id;
	}
	public static function delete_reference( $reference_id ) {
		foreach ( $GLOBALS['catalogue_refs'] as $index => $reference ) {
			if ( (int) $reference['id'] !== (int) $reference_id ) continue;
			array_splice( $GLOBALS['catalogue_refs'], $index, 1 );
			self::$mutation_count++;
			if ( self::$fail_delete_after_write ) { self::$fail_delete_after_write = false; return false; }
			return true;
		}
		return false;
	}
	public static function get_variant( $object_id, $profile ) {
		return 'large' === $profile ? [ 'state' => 'ready', 'source_generation' => 1 ] : null;
	}
	private static function same_identity( $reference, $identity ) {
		foreach ( $identity as $key => $value ) if ( ( $reference[$key] ?? null ) !== $value ) return false;
		return true;
	}
}

final class IARF_Media_URL_Signer {
	public static $calls = [];
	public static function build_url( $url, $purpose, $identity, $profile, $viewer_id, $policy_generation, $content_generation ) {
		self::$calls[] = [ 'profile' => $profile, 'viewer_id' => (int) $viewer_id ];
		return $url . '?viewer=' . (int) $viewer_id;
	}
}

final class Catalogue_Fake_Event_Repository implements IARF_Webhook_Event_Repository {
	public $rows = [];
	private $next_id = 1;
	public function insert_processing( array $row ) {
		foreach ( $this->rows as $existing ) if ( $existing['provider'] === $row['provider'] && $existing['event_key'] === $row['event_key'] ) return false;
		$row['id'] = $this->next_id++;
		$this->rows[$row['id']] = $row;
		return $row['id'];
	}
	public function find( string $provider, string $event_key ) {
		foreach ( $this->rows as $row ) if ( $row['provider'] === $provider && $row['event_key'] === $event_key ) return $row;
		return null;
	}
	public function reclaim( int $id, int $now, int $lease_before ) { return false; }
	public function finish( int $id, string $state, string $result_json, int $now ) {
		if ( ( $this->rows[$id]['state'] ?? '' ) !== 'processing' ) return false;
		$this->rows[$id]['state'] = $state;
		$this->rows[$id]['result_json'] = $result_json;
		$this->rows[$id]['processing_at'] = 0;
		$this->rows[$id]['completed_at'] = $now;
		$this->rows[$id]['updated_at'] = $now;
		return true;
	}
	public function release( int $id, int $now ) {
		if ( ( $this->rows[$id]['state'] ?? '' ) !== 'processing' ) return false;
		$this->rows[$id]['state'] = 'retryable';
		return true;
	}
	public function claim_retryable( int $id, int $now ) { return false; }
	public function cleanup( int $before, int $limit ) { return 0; }
}

final class Catalogue_Fake_Transactions implements IARF_Webhook_Transaction_Boundary {
	public $begins = 0;
	public $commits = 0;
	public $rollbacks = 0;
	public $fail_commit = false;
	private $snapshot;
	public function begin() {
		global $wpdb;
		$this->begins++;
		$this->snapshot = [ $wpdb->option_rows, $GLOBALS['catalogue_refs'], $GLOBALS['catalogue_objects'], $GLOBALS['catalogue_next_ref_id'] ];
		$wpdb->active = true;
		return true;
	}
	public function commit() {
		global $wpdb;
		$this->commits++;
		if ( $this->fail_commit ) return false;
		$wpdb->active = false;
		$this->snapshot = null;
		return true;
	}
	public function rollback() {
		global $wpdb;
		$this->rollbacks++;
		if ( is_array( $this->snapshot ) ) {
			[ $wpdb->option_rows, $GLOBALS['catalogue_refs'], $GLOBALS['catalogue_objects'], $GLOBALS['catalogue_next_ref_id'] ] = $this->snapshot;
		}
		$wpdb->active = false;
		$this->snapshot = null;
		return true;
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-bus.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-registry.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-delivery-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-catalogue-header-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

function catalogue_assert( $condition, $message ) {
	static $count = 0;
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . "\n" );
		exit( 1 );
	}
	$GLOBALS['catalogue_assertions'] = ++$count;
}

function catalogue_ref( $id, $object_id, $type, $reference_id, $role, $visibility = 'public', $owner_user_id = 0 ) {
	return [
		'id' => $id,
		'object_id' => $object_id,
		'reference_type' => $type,
		'reference_id' => $reference_id,
		'reference_sub_id' => 0,
		'role' => $role,
		'visibility' => $visibility,
		'owner_user_id' => $owner_user_id,
		'group_id' => 0,
	];
}

function catalogue_command( array $payload, $manage = true, $nonce = true ) {
	$GLOBALS['catalogue_can_manage'] = (bool) $manage;
	$GLOBALS['catalogue_request_id']++;
	$context = new IARF_Admin_Command_Context(
		42,
		'rest',
		(bool) $nonce,
		'catalogue-setting-request-' . str_pad( (string) $GLOBALS['catalogue_request_id'], 8, '0', STR_PAD_LEFT ),
		static fn( $capability ) => 'manage_options' === $capability && ! empty( $GLOBALS['catalogue_can_manage'] )
	);
	return $GLOBALS['iarf_admin_command_bus']->execute( 'lms.settings.update', $payload, $context );
}

function catalogue_service_transaction( array $patch ) {
	$transactions = $GLOBALS['catalogue_fixture_transactions'];
	if ( ! $transactions->begin() ) return new WP_Error( 'fixture_transaction_begin_failed', 'Fixture transaction could not begin.' );
	$result = IARF_LMS_Catalogue_Header_Service::apply_settings_payload( $patch );
	if ( is_wp_error( $result ) ) {
		$transactions->rollback();
		return $result;
	}
	if ( ! $transactions->commit() ) {
		$transactions->rollback();
		return new WP_Error( 'fixture_transaction_commit_failed', 'Fixture transaction could not commit.' );
	}
	return $result;
}

function catalogue_header_value() {
	$row = $GLOBALS['wpdb']->option_rows['iarf_lms_catalogue_header'] ?? null;
	return is_array( $row ) ? maybe_unserialize( $row['option_value'] ) : null;
}

function catalogue_header_snapshot() {
	return [
		'header' => catalogue_header_value(),
		'intro' => $GLOBALS['wpdb']->option_rows['iarf_lms_intro_html']['option_value'] ?? null,
		'refs' => $GLOBALS['catalogue_refs'],
	];
}

$GLOBALS['wpdb'] = new Catalogue_Fake_WPDB();
$GLOBALS['catalogue_can_manage'] = true;
$GLOBALS['catalogue_request_id'] = 0;
$GLOBALS['catalogue_option_cache'] = [];
$GLOBALS['catalogue_fail_intro_write'] = false;
$GLOBALS['catalogue_cache_deletes'] = [];
$GLOBALS['catalogue_network_ids'] = [ 10, 11, 12, 13, 14 ];
$GLOBALS['catalogue_unreadable_ids'] = [];
$GLOBALS['catalogue_next_ref_id'] = 30;
$GLOBALS['catalogue_objects'] = [
	10 => [ 'id' => 10, 'legacy_attachment_id' => 10, 'uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'state' => 'ready', 'owner_user_id' => 77, 'policy_generation' => 2, 'source_generation' => 1 ],
	11 => [ 'id' => 11, 'legacy_attachment_id' => 11, 'uuid' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'state' => 'ready', 'owner_user_id' => 77, 'policy_generation' => 1, 'source_generation' => 1 ],
	12 => [ 'id' => 12, 'legacy_attachment_id' => 12, 'uuid' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'state' => 'processing', 'owner_user_id' => 77, 'policy_generation' => 1, 'source_generation' => 1 ],
	14 => [ 'id' => 14, 'legacy_attachment_id' => 14, 'uuid' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 'state' => 'ready', 'owner_user_id' => 77, 'policy_generation' => 1, 'source_generation' => 1 ],
];
$GLOBALS['catalogue_refs'] = [
	catalogue_ref( 1, 10, 'lms_course', 77, 'image_catalogue', 'public', 77 ),
	catalogue_ref( 2, 10, 'library_item', 32, 'thumbnail', 'public', 0 ),
	catalogue_ref( 3, 11, 'lms_course', 88, 'image_catalogue', 'public', 88 ),
];
$GLOBALS['catalogue_posts'] = [
	10 => (object) [ 'ID' => 10, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_parent' => 0 ],
	11 => (object) [ 'ID' => 11, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_parent' => 0 ],
	12 => (object) [ 'ID' => 12, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_parent' => 0 ],
	13 => (object) [ 'ID' => 13, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_parent' => 0 ],
	14 => (object) [ 'ID' => 14, 'post_type' => 'attachment', 'post_status' => 'private', 'post_mime_type' => 'image/jpeg', 'post_parent' => 24 ],
	25 => (object) [ 'ID' => 25, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_parent' => 0 ],
	27 => (object) [ 'ID' => 27, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_parent' => 0 ],
	20 => (object) [ 'ID' => 20, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'text/plain', 'post_parent' => 0 ],
	21 => (object) [ 'ID' => 21, 'post_type' => 'attachment', 'post_status' => 'private', 'post_mime_type' => 'image/png', 'post_parent' => 0 ],
	22 => (object) [ 'ID' => 22, 'post_type' => 'attachment', 'post_status' => 'trash', 'post_mime_type' => 'image/png', 'post_parent' => 0 ],
	23 => (object) [ 'ID' => 23, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/png', 'post_parent' => 24 ],
	24 => (object) [ 'ID' => 24, 'post_type' => 'page', 'post_status' => 'draft', 'post_parent' => 0 ],
];
$GLOBALS['wpdb']->option_rows = [
	'iarf_lms_localization_migration_pending' => [ 'option_value' => '0', 'autoload' => 'yes' ],
	'iarf_lms_db_version' => [ 'option_value' => '1.11.1', 'autoload' => 'yes' ],
];
$GLOBALS['catalogue_option_cache'] = [
	'iarf_lms_localization_migration_pending' => '0',
	'iarf_lms_db_version' => '1.11.1',
];

$repository = new Catalogue_Fake_Event_Repository();
$events = new IARF_Webhook_Event_Store( $repository, static fn() => 1780000000 );
$transactions = new Catalogue_Fake_Transactions();
$GLOBALS['catalogue_fixture_transactions'] = $transactions;
$GLOBALS['iarf_admin_command_bus'] = new IARF_Admin_Command_Bus(
	$events,
	new IARF_Admin_Command_Confirmation( static fn() => 'catalogue-header-fixture-secret-0123456789abcdef' ),
	$transactions
);
IARF_Admin_Command_Registry::register_defaults( $GLOBALS['iarf_admin_command_bus'] );

$controller = new IARF_LMS_API_Controller();
$defaults = $controller->get_settings();
catalogue_assert( $defaults['catalogue_title'] === 'E-Learning Platform' && $defaults['catalogue_image_attachment_id'] === 0, 'missing header option projects product defaults' );
catalogue_assert( $defaults['catalogue_image_position'] === [ 'x' => 50, 'y' => 50 ] && $defaults['catalogue_image_url'] === '' && $defaults['intro_html'] === '', 'missing header and intro project neutral defaults' );
catalogue_assert( $defaults['catalogue_overlay_color'] === '#000000' && $defaults['catalogue_overlay_intensity'] === 80, 'missing header option projects overlay defaults' );

$GLOBALS['wpdb']->option_rows['iarf_lms_catalogue_header'] = [
	'option_value' => maybe_serialize( [ 'title' => 'Legacy title', 'image_attachment_id' => 0, 'image_position' => [ 'x' => 20, 'y' => 30 ] ] ),
	'autoload' => 'no',
];
$legacy_settings = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( $legacy_settings['catalogue_title'] === 'Legacy title' && $legacy_settings['catalogue_overlay_color'] === '#000000' && $legacy_settings['catalogue_overlay_intensity'] === 80, 'older stored header without overlay keys defaults both fields' );
$GLOBALS['wpdb']->option_rows['iarf_lms_catalogue_header'] = [
	'option_value' => maybe_serialize( [ 'title' => 'Legacy title', 'image_attachment_id' => 0, 'image_position' => [ 'x' => 20, 'y' => 30 ], 'overlay_color' => 'blue', 'overlay_intensity' => 27 ] ),
	'autoload' => 'no',
];
$invalid_color_settings = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( $invalid_color_settings['catalogue_overlay_color'] === '#000000' && $invalid_color_settings['catalogue_overlay_intensity'] === 27, 'invalid stored color falls back independently of valid intensity' );
$GLOBALS['wpdb']->option_rows['iarf_lms_catalogue_header'] = [
	'option_value' => maybe_serialize( [ 'title' => 'Legacy title', 'image_attachment_id' => 0, 'image_position' => [ 'x' => 20, 'y' => 30 ], 'overlay_color' => '#AbCdEf', 'overlay_intensity' => '27' ] ),
	'autoload' => 'no',
];
$invalid_intensity_settings = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( $invalid_intensity_settings['catalogue_overlay_color'] === '#abcdef' && $invalid_intensity_settings['catalogue_overlay_intensity'] === 80, 'invalid stored intensity falls back independently of valid color' );
unset( $GLOBALS['wpdb']->option_rows['iarf_lms_catalogue_header'] );

$validated = IARF_Admin_Command_Registry::validate_lms_settings( [
	'catalogue_title' => ' <b>Bridge</b>  Course ',
	'intro_html' => '<p>Start <script>alert(1)</script><strong>here</strong></p>',
] );
catalogue_assert( ! is_wp_error( $validated ) && $validated['catalogue_title'] === 'Bridge Course', 'command validator sanitizes bounded catalogue titles' );
catalogue_assert( ! is_wp_error( $validated ) && $validated['intro_html'] === '<p>Start <strong>here</strong></p>', 'existing intro_html kses path remains active' );
$overlay_validation = IARF_Admin_Command_Registry::validate_lms_settings( [ 'catalogue_overlay_color' => '#Ab12EF', 'catalogue_overlay_intensity' => 0 ] );
catalogue_assert( ! is_wp_error( $overlay_validation ) && $overlay_validation['catalogue_overlay_color'] === '#ab12ef' && $overlay_validation['catalogue_overlay_intensity'] === 0, 'command validator canonicalizes mixed-case color and accepts intensity zero' );
$overlay_max_validation = IARF_Admin_Command_Registry::validate_lms_settings( [ 'catalogue_overlay_intensity' => 100 ] );
catalogue_assert( ! is_wp_error( $overlay_max_validation ) && $overlay_max_validation['catalogue_overlay_intensity'] === 100, 'command validator accepts intensity one hundred' );
$saved = catalogue_command( [
	'catalogue_title' => ' <b>Bridge</b>  Course ',
	'intro_html' => '<p>Start <script>alert(1)</script><strong>here</strong></p>',
] );
catalogue_assert( ! is_wp_error( $saved ), 'real command registry accepts a valid settings request' );
catalogue_assert( [ [ 'iarf_site_text_changed', 'network.lms' ] ] === ( $GLOBALS['catalogue_text_actions'] ?? [] ), 'a saved header announces the catalogue site text group once' );
$settings = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( $settings['catalogue_title'] === 'Bridge Course' && $settings['intro_html'] === '<p>Start <strong>here</strong></p>', 'controller read returns saved, sanitized title and description' );

$ordinary = catalogue_command( [ 'catalogue_image_attachment_id' => 25 ] );
catalogue_assert( ! is_wp_error( $ordinary ), 'readable, publicly displayable ordinary attachment can be selected' );
$ordinary_settings = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( $ordinary_settings['catalogue_image_attachment_id'] === 25 && $ordinary_settings['catalogue_image_url'] === 'https://ordinary.test/25-large.jpg', 'ordinary image projects its public large attachment URL' );
$ordinary_clear = catalogue_command( [ 'catalogue_image_attachment_id' => 0 ] );
catalogue_assert( ! is_wp_error( $ordinary_clear ), 'ordinary attachment selection can be cleared' );

$malformed = [
	[ 'catalogue_image_url' => 'https://attacker.test/image.jpg' ],
	[ 'catalogue_image_attachment_id' => '-1' ],
	[ 'catalogue_image_attachment_id' => -1 ],
	[ 'catalogue_image_attachment_id' => null ],
	[ 'catalogue_image_position' => [ 'x' => 50, 'y' => 50, 'z' => 1 ] ],
	[ 'catalogue_image_position' => [ 'x' => 50, 'y' => null ] ],
	[ 'catalogue_image_position' => [ 'x' => NAN, 'y' => 50 ] ],
	[ 'catalogue_image_position' => [ 'x' => INF, 'y' => 50 ] ],
	[ 'catalogue_image_position' => [ 'x' => -0.1, 'y' => 50 ] ],
	[ 'catalogue_image_position' => [ 'x' => 50, 'y' => 100.1 ] ],
	[ 'catalogue_image_position' => [ 50, 50 ] ],
	[ 'catalogue_title' => str_repeat( 'x', 201 ) ],
	[ 'catalogue_title' => str_repeat( 'x', 801 ) ],
	[ 'catalogue_overlay_color' => 123456 ],
	[ 'catalogue_overlay_color' => true ],
	[ 'catalogue_overlay_color' => null ],
	[ 'catalogue_overlay_color' => '#fff' ],
	[ 'catalogue_overlay_color' => '123456' ],
	[ 'catalogue_overlay_color' => '#12GG56' ],
	[ 'catalogue_overlay_color' => '#1234567' ],
	[ 'catalogue_overlay_color' => "#123456\n" ],
	[ 'catalogue_overlay_intensity' => -1 ],
	[ 'catalogue_overlay_intensity' => 101 ],
	[ 'catalogue_overlay_intensity' => 80.0 ],
	[ 'catalogue_overlay_intensity' => NAN ],
	[ 'catalogue_overlay_intensity' => INF ],
	[ 'catalogue_overlay_intensity' => true ],
	[ 'catalogue_overlay_intensity' => null ],
	[ 'catalogue_overlay_intensity' => '80' ],
];
foreach ( $malformed as $index => $patch ) {
	$result = IARF_Admin_Command_Registry::validate_lms_settings( $patch );
	catalogue_assert( is_wp_error( $result ), 'validator rejects malformed header payload ' . $index );
	$before = catalogue_header_snapshot();
	$begins = $transactions->begins;
	$with_intro = catalogue_command( array_merge( $patch, [ 'intro_html' => '<p>must not save</p>' ] ) );
	catalogue_assert( is_wp_error( $with_intro ) && $transactions->begins === $begins && catalogue_header_snapshot() === $before, 'malformed payload ' . $index . ' is rejected before any option/reference mutation' );
}

$direct_overlay_invalid = [
	[ 'catalogue_overlay_color' => 123456 ],
	[ 'catalogue_overlay_color' => true ],
	[ 'catalogue_overlay_color' => null ],
	[ 'catalogue_overlay_color' => '#fff' ],
	[ 'catalogue_overlay_color' => '#12GG56' ],
	[ 'catalogue_overlay_color' => "#123456\n" ],
	[ 'catalogue_overlay_intensity' => -1 ],
	[ 'catalogue_overlay_intensity' => 101 ],
	[ 'catalogue_overlay_intensity' => 80.0 ],
	[ 'catalogue_overlay_intensity' => NAN ],
	[ 'catalogue_overlay_intensity' => INF ],
	[ 'catalogue_overlay_intensity' => false ],
	[ 'catalogue_overlay_intensity' => '80' ],
];
foreach ( $direct_overlay_invalid as $index => $patch ) {
	$before = catalogue_header_snapshot();
	$result = catalogue_service_transaction( $patch );
	catalogue_assert( is_wp_error( $result ) && catalogue_header_snapshot() === $before, 'direct service rejects invalid overlay value ' . $index . ' without mutation' );
}

$before_bad_request = catalogue_header_snapshot();
$before_bad_begins = $transactions->begins;
$bad_shape_with_intro = catalogue_command( [ 'catalogue_image_attachment_id' => -4, 'intro_html' => '<p>must not save</p>' ] );
catalogue_assert( is_wp_error( $bad_shape_with_intro ) && $transactions->begins === $before_bad_begins, 'schema-invalid header is rejected before transaction or intro mutation' );
catalogue_assert( catalogue_header_snapshot() === $before_bad_request, 'schema-invalid header leaves options and references unchanged' );

$permission_before = $transactions->begins;
$forbidden = catalogue_command( [ 'catalogue_title' => 'Forbidden' ], false, true );
catalogue_assert( is_wp_error( $forbidden ) && 'admin_command_forbidden' === $forbidden->get_error_code() && $transactions->begins === $permission_before, 'real admin command registry retains manage_options authorization' );
$no_nonce = catalogue_command( [ 'catalogue_title' => 'No nonce' ], true, false );
catalogue_assert( is_wp_error( $no_nonce ) && 'admin_command_nonce_required' === $no_nonce->get_error_code(), 'real command bus retains REST nonce authorization' );

$guard_before = catalogue_header_snapshot();
$pending_value = $GLOBALS['wpdb']->option_rows['iarf_lms_localization_migration_pending'];
$GLOBALS['wpdb']->option_rows['iarf_lms_localization_migration_pending'] = [ 'option_value' => '1', 'autoload' => 'yes' ];
$GLOBALS['catalogue_option_cache']['iarf_lms_localization_migration_pending'] = '1';
$guarded = catalogue_command( [ 'async_publication_enabled' => true, 'catalogue_title' => 'Must wait', 'intro_html' => '<p>must wait</p>' ] );
$GLOBALS['wpdb']->option_rows['iarf_lms_localization_migration_pending'] = $pending_value;
$GLOBALS['catalogue_option_cache']['iarf_lms_localization_migration_pending'] = '0';
catalogue_assert( is_wp_error( $guarded ) && catalogue_header_snapshot() === $guard_before, 'existing feature migration guard rejects before header or intro mutation' );

$semantic_cases = [
	[ 999, 'missing attachment' ],
	[ 20, 'non-image attachment' ],
	[ 21, 'private ordinary attachment' ],
	[ 22, 'trashed ordinary attachment' ],
	[ 23, 'attachment with draft parent' ],
	[ 12, 'managed attachment not ready' ],
	[ 13, 'managed attachment without a registered object' ],
];
foreach ( $semantic_cases as [ $attachment_id, $label ] ) {
	$before = catalogue_header_snapshot();
	$rejected = catalogue_command( [ 'catalogue_image_attachment_id' => $attachment_id, 'intro_html' => '<p>must not save</p>' ] );
	catalogue_assert( is_wp_error( $rejected ), 'service rejects ' . $label );
	catalogue_assert( catalogue_header_snapshot() === $before, 'rejected ' . $label . ' cannot partially mutate description, header, or refs' );
}
$GLOBALS['catalogue_unreadable_ids'] = [ 27 ];
$unreadable_before = catalogue_header_snapshot();
$unreadable = catalogue_command( [ 'catalogue_image_attachment_id' => 27, 'intro_html' => '<p>must not save</p>' ] );
catalogue_assert( is_wp_error( $unreadable ) && catalogue_header_snapshot() === $unreadable_before, 'ordinary read_post denial prevents selection before description mutation' );
$GLOBALS['catalogue_unreadable_ids'] = [];

$GLOBALS['catalogue_can_manage'] = false;
$private_managed_denied = catalogue_service_transaction( [ 'catalogue_image_attachment_id' => 14 ] );
$GLOBALS['catalogue_can_manage'] = true;
catalogue_assert( is_wp_error( $private_managed_denied ) && 'lms_catalogue_header_media_forbidden' === $private_managed_denied->get_error_code(), 'managed selection follows actor media policy even when WP post status/parent are private' );
$private_managed_allowed = catalogue_service_transaction( [ 'catalogue_image_attachment_id' => 14 ] );
catalogue_assert( true === $private_managed_allowed && catalogue_header_value()['image_attachment_id'] === 14, 'ready managed image is not blocked by ordinary WP visibility metadata when actor media policy allows it' );
$private_managed_projection = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( str_contains( $private_managed_projection['catalogue_image_url'], '/large?viewer=0' ), 'managed public reference controls anonymous projection regardless of WP parent/status metadata' );
$GLOBALS['catalogue_posts'][14]->post_status = 'trash';
$trashed_managed = catalogue_service_transaction( [ 'catalogue_image_attachment_id' => 14 ] );
catalogue_assert( is_wp_error( $trashed_managed ), 'trashed managed attachment is rejected even with a ready registry object' );
$trashed_projection = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( '' === $trashed_projection['catalogue_image_url'], 'trashed managed attachment is omitted from public projection' );
$GLOBALS['catalogue_posts'][14]->post_status = 'private';
$managed_clear = catalogue_command( [ 'catalogue_image_attachment_id' => 0 ] );
catalogue_assert( ! is_wp_error( $managed_clear ), 'managed fixture selection clears before the course-image reference checks' );

$initial_header = catalogue_command( [ 'catalogue_image_attachment_id' => 10, 'catalogue_image_position' => [ 'x' => 50, 'y' => 50 ] ] );
catalogue_assert( ! is_wp_error( $initial_header ), 'ready, readable managed image can be selected' );
$saved_header = catalogue_header_value();
catalogue_assert( is_array( $saved_header ) && $saved_header['image_attachment_id'] === 10 && $saved_header['image_position'] === [ 'x' => 50, 'y' => 50 ], 'header option stores normalized selection and crop' );
catalogue_assert( 'no' === ( $GLOBALS['wpdb']->option_rows['iarf_lms_catalogue_header']['autoload'] ?? '' ), 'header option is stored non-autoloaded' );
$own_for_10 = array_values( array_filter( $GLOBALS['catalogue_refs'], static fn( $row ) => $row['object_id'] === 10 && $row['reference_type'] === 'lms_catalogue' ) );
catalogue_assert( count( $own_for_10 ) === 1 && $own_for_10[0]['reference_id'] === 1 && $own_for_10[0]['reference_sub_id'] === 0 && $own_for_10[0]['role'] === 'header_cover' && $own_for_10[0]['visibility'] === 'public' && $own_for_10[0]['owner_user_id'] === 77, 'selection creates only the specified owned public reference' );

$write_count = $GLOBALS['wpdb']->header_writes;
$reference_mutations = IARF_Media_Registry::$mutation_count;
$repeat = catalogue_command( [ 'catalogue_image_attachment_id' => 10, 'catalogue_image_position' => [ 'x' => 50, 'y' => 50 ] ] );
catalogue_assert( ! is_wp_error( $repeat ) && $GLOBALS['wpdb']->header_writes === $write_count && IARF_Media_Registry::$mutation_count === $reference_mutations, 'repeating the identical save is storage/reference idempotent' );
$projection_before = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( str_contains( $projection_before['catalogue_image_url'], '/large?viewer=0' ), 'managed image is anonymously projected through the canonical large delivery signer' );
catalogue_assert( end( IARF_Media_URL_Signer::$calls ) === [ 'profile' => 'large', 'viewer_id' => 0 ], 'public delivery URL is signed for anonymous viewer zero' );
$header_before_overlay = catalogue_header_value();
$references_before_overlay = $GLOBALS['catalogue_refs'];
$selected_attachment = $GLOBALS['catalogue_posts'][10];
unset( $GLOBALS['catalogue_posts'][10] );
$overlay_color_saved = catalogue_command( [ 'catalogue_overlay_color' => '#AbC321' ] );
$GLOBALS['catalogue_posts'][10] = $selected_attachment;
catalogue_assert( ! is_wp_error( $overlay_color_saved ), 'overlay-only update succeeds without checking current image availability' );
$after_color_overlay = catalogue_header_value();
catalogue_assert( $after_color_overlay['overlay_color'] === '#abc321' && $after_color_overlay['overlay_intensity'] === 80, 'mixed-case overlay color is stored canonically and omitted intensity is preserved' );
catalogue_assert( $after_color_overlay['title'] === $header_before_overlay['title'] && $after_color_overlay['image_attachment_id'] === $header_before_overlay['image_attachment_id'] && $after_color_overlay['image_position'] === $header_before_overlay['image_position'], 'overlay-only color update preserves title, image, and crop' );
catalogue_assert( $references_before_overlay === $GLOBALS['catalogue_refs'], 'overlay-only color update does not touch any media references' );
$overlay_intensity_saved = catalogue_command( [ 'catalogue_overlay_intensity' => 0 ] );
catalogue_assert( ! is_wp_error( $overlay_intensity_saved ), 'overlay intensity accepts inclusive lower bound zero' );
$overlay_intensity_saved = catalogue_command( [ 'catalogue_overlay_intensity' => 100 ] );
catalogue_assert( ! is_wp_error( $overlay_intensity_saved ), 'overlay intensity accepts inclusive upper bound one hundred' );
$after_intensity_overlay = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( $after_intensity_overlay['catalogue_overlay_color'] === '#abc321' && $after_intensity_overlay['catalogue_overlay_intensity'] === 100, 'overlay-only intensity update preserves the canonical color' );
catalogue_assert( $after_intensity_overlay['intro_html'] === $projection_before['intro_html'] && $after_intensity_overlay['catalogue_image_attachment_id'] === 10, 'overlay-only updates preserve description and selected image' );
$stored_overlay_header = catalogue_header_value();
catalogue_assert( $stored_overlay_header['overlay_color'] === '#abc321' && $stored_overlay_header['overlay_intensity'] === 100, 'overlay settings are stored under canonical keys in the existing header option' );
$saved_header = $stored_overlay_header;
$reads_do_not_write = [ $GLOBALS['wpdb']->header_writes, IARF_Media_Registry::$mutation_count ];
( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( $reads_do_not_write === [ $GLOBALS['wpdb']->header_writes, IARF_Media_Registry::$mutation_count ], 'GET projection does not manufacture a public reference or write the header option' );

$title_only = catalogue_command( [ 'catalogue_title' => 'Updated catalogue' ] );
catalogue_assert( ! is_wp_error( $title_only ), 'title-only update succeeds' );
$crop_only = catalogue_command( [ 'catalogue_image_position' => [ 'x' => 12.5, 'y' => 88 ] ] );
catalogue_assert( ! is_wp_error( $crop_only ), 'crop-only update succeeds' );
$preserved = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( $preserved['catalogue_title'] === 'Updated catalogue' && $preserved['catalogue_image_attachment_id'] === 10 && $preserved['catalogue_image_position'] === [ 'x' => 12.5, 'y' => 88 ], 'omitted header fields preserve the stored title, image, and crop' );
$unrelated = catalogue_command( [ 'async_publication_enabled' => false ] );
catalogue_assert( ! is_wp_error( $unrelated ) && catalogue_header_value() === array_merge( $saved_header, [ 'title' => 'Updated catalogue', 'image_position' => [ 'x' => 12.5, 'y' => 88 ] ] ), 'unrelated settings do not reset or rewrite omitted header values' );

$replaced = catalogue_command( [ 'catalogue_image_attachment_id' => 11 ] );
catalogue_assert( ! is_wp_error( $replaced ), 'managed image replacement succeeds' );
$refs_after_replace = $GLOBALS['catalogue_refs'];
catalogue_assert( count( array_filter( $refs_after_replace, static fn( $row ) => $row['object_id'] === 10 && $row['reference_type'] === 'lms_catalogue' ) ) === 0, 'replacement removes only the obsolete owned catalogue reference' );
catalogue_assert( count( array_filter( $refs_after_replace, static fn( $row ) => $row['object_id'] === 10 && $row['reference_type'] === 'lms_course' ) ) === 1 && count( array_filter( $refs_after_replace, static fn( $row ) => $row['object_id'] === 10 && $row['reference_type'] === 'library_item' ) ) === 1, 'replacement preserves unrelated course and library references on the old object' );
catalogue_assert( count( array_filter( $refs_after_replace, static fn( $row ) => $row['object_id'] === 11 && $row['reference_type'] === 'lms_course' ) ) === 1 && count( array_filter( $refs_after_replace, static fn( $row ) => $row['object_id'] === 11 && $row['reference_type'] === 'lms_catalogue' ) ) === 1, 'replacement preserves unrelated references on the new object' );
$cleared = catalogue_command( [ 'catalogue_image_attachment_id' => 0 ] );
catalogue_assert( ! is_wp_error( $cleared ) && catalogue_header_value()['image_attachment_id'] === 0, 'image selection can be cleared' );
catalogue_assert( count( array_filter( $GLOBALS['catalogue_refs'], static fn( $row ) => $row['reference_type'] === 'lms_catalogue' ) ) === 0, 'clear revokes only the owned catalogue reference' );
catalogue_assert( count( array_filter( $GLOBALS['catalogue_refs'], static fn( $row ) => in_array( $row['reference_type'], [ 'lms_course', 'library_item' ], true ) ) ) === 3, 'clear preserves every unrelated media reference' );

$blank_title = catalogue_command( [ 'catalogue_title' => '   ' ] );
catalogue_assert( ! is_wp_error( $blank_title ) && ( new IARF_LMS_API_Controller() )->get_settings()['catalogue_title'] === 'E-Learning Platform', 'blank stored title projects the default title' );

$failure_baseline = catalogue_command( [ 'catalogue_image_attachment_id' => 10, 'intro_html' => '<p>Failure baseline</p>', 'catalogue_title' => 'Failure baseline' ] );
catalogue_assert( ! is_wp_error( $failure_baseline ), 'fixture establishes prior state for reference and storage failure rollback tests' );

$intro_before = ( new IARF_LMS_API_Controller() )->get_settings()['intro_html'];
$before_failure = catalogue_header_snapshot();
$GLOBALS['catalogue_fail_intro_write'] = true;
$intro_failure = catalogue_command( [
	'catalogue_image_attachment_id' => 11,
	'catalogue_title' => 'Must roll back',
	'catalogue_overlay_color' => '#Ff0000',
	'catalogue_overlay_intensity' => 13,
	'intro_html' => '<p>must roll back</p>',
] );
catalogue_assert( is_wp_error( $intro_failure ) && catalogue_header_snapshot() === $before_failure, 'failed description storage rolls back title, overlay, and public image reference together' );
catalogue_assert( ( new IARF_LMS_API_Controller() )->get_settings()['intro_html'] === $intro_before, 'failed description storage preserves the committed public description' );

IARF_Media_Registry::$fail_upsert_after_write = true;
$reference_failure = catalogue_command( [ 'catalogue_image_attachment_id' => 11, 'intro_html' => '<p>must roll back</p>' ] );
catalogue_assert( is_wp_error( $reference_failure ) && catalogue_header_snapshot() === $before_failure, 'partial media-reference API failure rolls back reference and option mutations' );
catalogue_assert( ( new IARF_LMS_API_Controller() )->get_settings()['intro_html'] === $intro_before, 'reference failure returns before intro_html mutation' );

$GLOBALS['wpdb']->fail_next_header_write = true;
$storage_failure = catalogue_command( [ 'catalogue_image_attachment_id' => 11, 'intro_html' => '<p>must roll back</p>' ] );
catalogue_assert( is_wp_error( $storage_failure ) && catalogue_header_snapshot() === $before_failure, 'option storage failure rolls back prior media-reference changes and leaves old option intact' );

IARF_Media_Registry::$fail_delete_after_write = true;
$delete_failure = catalogue_command( [ 'catalogue_image_attachment_id' => 11, 'intro_html' => '<p>must roll back</p>' ] );
catalogue_assert( is_wp_error( $delete_failure ) && catalogue_header_snapshot() === $before_failure, 'partial obsolete-reference delete failure rolls back all header changes' );

$restore_old = catalogue_command( [ 'catalogue_image_attachment_id' => 10, 'intro_html' => '<p>Committed description</p>', 'catalogue_title' => 'Committed title' ] );
catalogue_assert( ! is_wp_error( $restore_old ), 'fixture establishes prior committed combined header state' );
$old_projection = ( new IARF_LMS_API_Controller() )->get_settings();
$GLOBALS['catalogue_option_cache']['iarf_lms_intro_html'] = '<p>deliberately stale cache</p>';
$transactions->fail_commit = true;
$commit_failure = catalogue_command( [
	'catalogue_title' => 'Uncommitted title',
	'catalogue_image_attachment_id' => 11,
	'catalogue_image_position' => [ 'x' => 9, 'y' => 71 ],
	'intro_html' => '<p>Uncommitted description</p>',
] );
$transactions->fail_commit = false;
catalogue_assert( is_wp_error( $commit_failure ) && 'admin_command_failed' === $commit_failure->get_error_code(), 'outer command bus surfaces commit failure' );
catalogue_assert( $transactions->rollbacks > 0 && catalogue_header_value()['image_attachment_id'] === 10 && catalogue_header_value()['title'] === 'Committed title', 'outer command bus rollback restores the prior header option' );
catalogue_assert( ! count( array_filter( $GLOBALS['catalogue_refs'], static fn( $row ) => $row['object_id'] === 11 && $row['reference_type'] === 'lms_catalogue' ) ), 'outer commit failure leaves no new public catalogue media grant' );
catalogue_assert( get_option( 'iarf_lms_intro_html', '' ) === '<p>Uncommitted description</p>', 'fixture confirms WordPress option cache can retain rolled-back intro value' );
$after_failed_commit = ( new IARF_LMS_API_Controller() )->get_settings();
catalogue_assert( $after_failed_commit['intro_html'] === $old_projection['intro_html'] && $after_failed_commit['catalogue_title'] === 'Committed title' && $after_failed_commit['catalogue_image_attachment_id'] === 10, 'raw DB projection hides stale intro cache and returns prior committed combined header after failed outer commit' );

$state_before_unowned = catalogue_header_snapshot();
$unowned_transaction = IARF_LMS_Catalogue_Header_Service::apply_settings_payload( [ 'catalogue_title' => 'No outer transaction' ] );
catalogue_assert( is_wp_error( $unowned_transaction ) && catalogue_header_snapshot() === $state_before_unowned, 'service refuses header mutation without known active command-owned transaction' );

$projection_query = array_values( array_filter( $GLOBALS['wpdb']->queries, static fn( $sql ) => false !== strpos( $sql, 'option_name IN (%s, %s)' ) ) );
catalogue_assert( count( $projection_query ) > 0, 'projection reads header and intro together in a bounded raw DB query' );

fwrite( STDOUT, 'PASS: LMS catalogue header settings contract (' . (int) $GLOBALS['catalogue_assertions'] . " assertions)\n" );
