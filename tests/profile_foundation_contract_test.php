<?php
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}
/**
 * Synthetic acceptance fixtures for the inactive profile foundation classes.
 * Run with: php tests/profile_foundation_contract_test.php
 */

define( 'ABSPATH', __DIR__ );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		private $data;

		public function __construct( string $code = '', string $message = '', $data = null ) {
			$this->code = $code;
			$this->message = $message;
			$this->data = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}

$GLOBALS['profile_foundation_filters'] = [];
$GLOBALS['profile_foundation_actions'] = [];
$GLOBALS['profile_foundation_action_handlers'] = [];
$GLOBALS['profile_foundation_sanitizers'] = [];
$GLOBALS['profile_foundation_cache_deletes'] = [];
$GLOBALS['profile_foundation_groups_args'] = null;
$GLOBALS['profile_foundation_meta_events'] = [];
$GLOBALS['profile_foundation_object_cache'] = [ 'xprofile_field_meta' => [] ];
$GLOBALS['profile_foundation_field_meta_rows'] = [];
$GLOBALS['profile_foundation_field_meta_fallback_queries'] = 0;
$GLOBALS['profile_foundation_native_meta_error'] = '';
$GLOBALS['profile_foundation_fields'] = [];
$GLOBALS['profile_foundation_groups'] = [];
$GLOBALS['profile_foundation_root_field_rows'] = [];
$GLOBALS['profile_foundation_native_field_calls'] = [];
$GLOBALS['profile_foundation_native_field_fallbacks'] = 0;
$GLOBALS['profile_foundation_native_userdata_default_reads'] = 0;
$GLOBALS['profile_foundation_userdata_reads'] = 0;
$GLOBALS['profile_foundation_current_user_reads'] = 0;
$GLOBALS['profile_foundation_user_meta_reads'] = 0;
$GLOBALS['profile_foundation_relationship_reads'] = 0;
$GLOBALS['profile_foundation_display_hidden'] = [];
$GLOBALS['profile_foundation_types'] = [];
$GLOBALS['profile_foundation_meta'] = [];
$GLOBALS['profile_foundation_values'] = [];
$GLOBALS['profile_foundation_wp_values'] = [];
$GLOBALS['profile_foundation_displayed_user_id'] = 0;
$GLOBALS['profile_foundation_wp_supported_keys'] = [ 'first_name', 'last_name', 'user_url', 'description' ];
$GLOBALS['profile_foundation_raw_reads'] = [];
$GLOBALS['profile_foundation_wp_reads'] = [];
$GLOBALS['profile_foundation_setter_calls'] = [];
$GLOBALS['profile_foundation_user_ids'] = [ 1 => (object) [ 'ID' => 1 ], 2 => (object) [ 'ID' => 2 ], 3 => (object) [ 'ID' => 3 ], 9 => (object) [ 'ID' => 9 ] ];
$GLOBALS['profile_foundation_current_user'] = 0;
$GLOBALS['profile_foundation_admin_ids'] = [ 9 ];
$GLOBALS['profile_foundation_hidden'] = [];
$GLOBALS['profile_foundation_hidden_calls'] = [];
$GLOBALS['profile_foundation_member_types'] = [];
$GLOBALS['profile_foundation_choice_rows'] = [];
$GLOBALS['profile_foundation_choice_queries'] = 0;
$GLOBALS['profile_foundation_prevalidate'] = null;

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value, ...$args ) {
		$callback = $GLOBALS['profile_foundation_filters'][ $tag ] ?? null;
		return is_callable( $callback ) ? $callback( $value, ...$args ) : $value;
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $tag, ...$args ): void {
		$GLOBALS['profile_foundation_actions'][] = [ $tag, $args ];
		$callback = $GLOBALS['profile_foundation_action_handlers'][ $tag ] ?? null;
		if ( is_callable( $callback ) ) {
			$callback( ...$args );
		}
	}
}
if ( ! function_exists( 'sanitize_option' ) ) {
	function sanitize_option( $option, $value ) {
		$callback = $GLOBALS['profile_foundation_sanitizers'][ $option ] ?? $GLOBALS['profile_foundation_sanitizers']['*'] ?? null;
		if ( is_callable( $callback ) ) {
			return $callback( $value );
		}
		return $value;
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ): bool {
		$GLOBALS['profile_foundation_cache_deletes'][] = [ $key, $group ];
		unset( $GLOBALS['profile_foundation_object_cache'][ (string) $group ][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
		$cache = $GLOBALS['profile_foundation_object_cache'][ (string) $group ] ?? [];
		$found = array_key_exists( $key, $cache );
		return $found ? $cache[ $key ] : false;
	}
}
if ( ! function_exists( 'wp_cache_add' ) ) {
	function wp_cache_add( $key, $value, $group = '', $expire = 0 ): bool {
		$group = (string) $group;
		$GLOBALS['profile_foundation_object_cache'][ $group ] ??= [];
		if ( array_key_exists( $key, $GLOBALS['profile_foundation_object_cache'][ $group ] ) ) {
			return false;
		}
		$GLOBALS['profile_foundation_object_cache'][ $group ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		$GLOBALS['profile_foundation_userdata_reads']++;
		return $GLOBALS['profile_foundation_user_ids'][ (int) $user_id ] ?? false;
	}
}
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key = '', $single = false ) {
		$GLOBALS['profile_foundation_user_meta_reads']++;
		return '';
	}
}
if ( ! function_exists( 'friends_get_friend_user_ids' ) ) {
	function friends_get_friend_user_ids( $user_id ) {
		$GLOBALS['profile_foundation_relationship_reads']++;
		return [];
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		$GLOBALS['profile_foundation_current_user_reads']++;
		return (int) $GLOBALS['profile_foundation_current_user'];
	}
}
if ( ! function_exists( 'bp_displayed_user_id' ) ) {
	function bp_displayed_user_id(): int {
		return (int) $GLOBALS['profile_foundation_displayed_user_id'];
	}
}
if ( ! function_exists( 'iarf_user_is_site_administrator' ) ) {
	function iarf_user_is_site_administrator( $user_id ): bool {
		return in_array( (int) $user_id, $GLOBALS['profile_foundation_admin_ids'], true );
	}
}
if ( ! function_exists( 'bp_xprofile_get_groups' ) ) {
	function bp_xprofile_get_groups( $args = [] ) {
		$GLOBALS['profile_foundation_groups_args'] = $args;
		$groups = [];
		$hidden_fields = ! empty( $args['fetch_fields'] ) ? bp_xprofile_get_hidden_fields_for_user( $args['user_id'] ?? 0 ) : [];
		foreach ( $GLOBALS['profile_foundation_groups'] as $group ) {
			$copy = clone $group;
			if ( ! empty( $args['fetch_fields'] ) ) {
				$copy->fields = array_values( array_filter( $copy->fields ?? [], static function( $field ) use ( $hidden_fields ) {
					return ! in_array( (int) ( $field->id ?? 0 ), $hidden_fields, true );
				} ) );
			} else {
				unset( $copy->fields );
			}
			$groups[] = $copy;
		}
		return $groups;
	}
}
if ( ! function_exists( 'bp_xprofile_get_field_types' ) ) {
	function bp_xprofile_get_field_types(): array {
		return $GLOBALS['profile_foundation_types'];
	}
}
if ( ! function_exists( 'bp_xprofile_update_meta_cache' ) ) {
	function bp_xprofile_update_meta_cache( $args ): void {
		$GLOBALS['profile_foundation_meta_events'][] = [ 'prime', $args ];
		$database = $GLOBALS['profile_foundation_native_database'] ?? null;
		if ( is_object( $database ) && property_exists( $database, 'last_error' ) && is_string( $GLOBALS['profile_foundation_native_meta_error'] ) && '' !== $GLOBALS['profile_foundation_native_meta_error'] ) {
			$database->last_error = $GLOBALS['profile_foundation_native_meta_error'];
		}
		foreach ( $args['field'] ?? [] as $field_id ) {
			$found = null;
			$existing = wp_cache_get( (int) $field_id, 'xprofile_field_meta', false, $found );
			if ( true === $found && is_array( $existing ) ) {
				continue;
			}
			$cache = [];
			foreach ( $GLOBALS['profile_foundation_field_meta_rows'] as $row ) {
				if ( (int) $row->object_id === (int) $field_id ) {
					$cache[ $row->meta_key ][] = $row->meta_value;
				}
			}
			if ( [] !== $cache ) {
				wp_cache_add( (int) $field_id, $cache, 'xprofile_field_meta' );
			}
		}
	}
}
if ( ! function_exists( 'bp_xprofile_get_meta' ) ) {
	function bp_xprofile_get_meta( $object_id, $object_type, $meta_key, $single = true ) {
		$GLOBALS['profile_foundation_meta_events'][] = [ 'meta', (int) $object_id ];
		$found = null;
		$cache = wp_cache_get( (int) $object_id, 'xprofile_field_meta', false, $found );
		if ( false === $found ) {
			$GLOBALS['profile_foundation_field_meta_fallback_queries']++;
			$cache = [];
			foreach ( $GLOBALS['profile_foundation_field_meta_rows'] as $row ) {
				if ( (int) $row->object_id === (int) $object_id ) {
					$cache[ $row->meta_key ][] = $row->meta_value;
				}
			}
			if ( [] !== $cache ) {
				wp_cache_add( (int) $object_id, $cache, 'xprofile_field_meta' );
			}
		}
		if ( ! is_array( $cache ) ) {
			return false;
		}
		$values = $cache[ $meta_key ] ?? [];
		if ( ! is_array( $values ) ) {
			return false;
		}
		$values = array_map( 'maybe_unserialize', $values );
		return $single ? ( $values[0] ?? false ) : array_values( $values );
	}
}
if ( ! function_exists( 'bp_xprofile_create_field_type' ) ) {
	function bp_xprofile_create_field_type( $type ) {
		$field = $GLOBALS['profile_foundation_fields_by_type'][ $type ] ?? null;
		return is_object( $field ) ? $field->type_obj : null;
	}
}
if ( ! function_exists( 'xprofile_get_field' ) ) {
	function xprofile_get_field( $field_id, $user_id = null, $get_data = true ) {
		$field_id = (int) $field_id;
		$GLOBALS['profile_foundation_native_field_calls'][] = [ $field_id, $user_id, $get_data ];
		$GLOBALS['profile_foundation_meta_events'][] = [ 'field', $field_id ];
		if ( null === $user_id ) {
			$userdata = $GLOBALS['userdata'] ?? null;
			if ( is_object( $userdata ) && isset( $userdata->ID ) ) {
				$unused_default_user_id = $userdata->ID;
				$GLOBALS['profile_foundation_native_userdata_default_reads']++;
			}
		}
		$cached = wp_cache_get( $field_id, 'bp_xprofile_fields', false, $found );
		if ( true !== $found || ! is_object( $cached ) || (int) ( $cached->id ?? 0 ) !== $field_id ) {
			$GLOBALS['profile_foundation_native_field_fallbacks']++;
			return false;
		}
		$field = $GLOBALS['profile_foundation_fields'][ $field_id ] ?? false;
		return is_object( $field ) ? clone $field : false;
	}
}
if ( ! function_exists( 'bp_xprofile_get_wp_user_keys' ) ) {
	function bp_xprofile_get_wp_user_keys(): array {
		return $GLOBALS['profile_foundation_wp_supported_keys'];
	}
}
if ( ! function_exists( 'buddypress' ) ) {
	function buddypress() {
		return (object) [ 'profile' => (object) [ 'table_name_fields' => 'bp_fields', 'table_name_groups' => 'bp_groups', 'table_name_meta' => 'bp_field_meta' ] ];
	}
}
if ( ! function_exists( 'bp_get_member_type' ) ) {
	function bp_get_member_type( $user_id, $single = true ) {
		$types = $GLOBALS['profile_foundation_member_types'][ (int) $user_id ] ?? [];
		return $single ? ( $types[0] ?? false ) : $types;
	}
}
if ( ! function_exists( 'bp_xprofile_get_hidden_fields_for_user' ) ) {
	function bp_xprofile_get_hidden_fields_for_user( $owner_id = 0, $viewer_id = 0 ) {
		$GLOBALS['profile_foundation_hidden_calls'][] = [ (int) $owner_id, (int) $viewer_id ];
		if ( 0 === (int) $owner_id ) {
			$displayed_id = (int) $GLOBALS['profile_foundation_displayed_user_id'];
			return $GLOBALS['profile_foundation_display_hidden'][ $displayed_id ] ?? [];
		}
		return $GLOBALS['profile_foundation_hidden'][ (int) $owner_id ] ?? [];
	}
}
if ( ! function_exists( 'xprofile_get_field_visibility_level' ) ) {
	function xprofile_get_field_visibility_level( $field_id, $user_id = 0 ): string {
		return 'public';
	}
}
if ( ! function_exists( 'xprofile_set_field_data' ) ) {
	function xprofile_set_field_data( $field_id, $user_id, $value, $required = false ): bool {
		$GLOBALS['profile_foundation_setter_calls'][] = [ (int) $field_id, (int) $user_id, $value, (bool) $required ];
		return true;
	}
}
if ( ! function_exists( 'is_email' ) ) {
	function is_email( $value ) {
		return is_string( $value ) && false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : false;
	}
}
if ( ! function_exists( 'is_serialized' ) ) {
	function is_serialized( $value ): bool {
		if ( ! is_string( $value ) || '' === $value ) {
			return false;
		}
		$decoded = @unserialize( $value, [ 'allowed_classes' => false ] );
		return false !== $decoded || 'b:0;' === $value;
	}
}
if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $value ) {
		if ( is_string( $value ) && is_serialized( $value ) ) {
			return @unserialize( $value, [ 'allowed_classes' => false ] );
		}
		return $value;
	}
}

class BP_XProfile_ProfileData {
	public static function get_value_byid( $field_id, $user_ids = null ) {
		$GLOBALS['profile_foundation_raw_reads'][] = [ (int) $field_id, (int) $user_ids ];
		return $GLOBALS['profile_foundation_values'][ (int) $field_id ][ (int) $user_ids ] ?? '';
	}
}

class ProfileFoundationNativeType {
	public string $native_type;
	public bool $supports_options;
	public string $wp_user_key;
	public array $allowed_values = [];

	public function __construct( string $native_type, bool $supports_options = false, string $wp_user_key = '' ) {
		$this->native_type = $native_type;
		$this->supports_options = $supports_options;
		$this->wp_user_key = $wp_user_key;
	}

	public function set_allowed_values( array $values ): void {
		$this->allowed_values = $values;
	}

	public function is_valid( $value ): bool {
		if ( $this->supports_options ) {
			$selected = is_array( $value ) ? $value : [ $value ];
			foreach ( $selected as $item ) {
				if ( ! is_string( $item ) || ! in_array( $item, $this->allowed_values, true ) ) {
					return false;
				}
			}
			return true;
		}
		if ( 'number' === $this->native_type ) {
			return is_numeric( $value ) && is_finite( (float) $value );
		}
		return is_string( $value );
	}

	public function get_field_value( $user_id, $field_id = 0 ): array {
		$GLOBALS['profile_foundation_wp_reads'][] = [ (int) $user_id, (int) $field_id, $this->wp_user_key ];
		$owner_id = (int) $user_id;
		if ( 'user_url' === $this->wp_user_key && 0 !== bp_displayed_user_id() ) {
			$owner_id = bp_displayed_user_id();
		}
		return [ 'id' => 0, 'value' => $GLOBALS['profile_foundation_wp_values'][ $owner_id ][ $this->wp_user_key ] ?? '', 'table_name' => 'wp_usermeta' ];
	}
}

class ProfileFoundationNativeField {
	public int $id;
	public string $type;
	public string $name;
	public string $description;
	public int $group_id;
	public int $parent_id = 0;
	public int $field_order;
	public $is_required;
	public $can_delete = '1';
	public $type_obj;
	public string $default_visibility = 'public';
	public string $custom_visibility = 'disabled';
	public array $capabilities = [];

	public function __construct( int $id, string $type, ProfileFoundationNativeType $type_obj, string $name = '', int $order = 0, $required = false, array $capabilities = [] ) {
		$this->id = $id;
		$this->type = $type;
		$this->name = '' !== $name ? $name : 'Field ' . $id;
		$this->description = 'Description ' . $id;
		$this->group_id = 1;
		$this->field_order = $order;
		$this->is_required = $required;
		$this->type_obj = $type_obj;
		$this->capabilities = array_merge( [ 'required' => true, 'allow_custom_visibility' => true, 'switch_fieldtype' => true ], $capabilities );
	}

	public function get_default_visibility(): string {
		return $this->default_visibility;
	}

	public function get_allow_custom_visibility(): string {
		return $this->custom_visibility;
	}

	public function get_field_type_supports(): array {
		return $this->capabilities;
	}

	public function field_type_supports( $support = '' ): bool {
		return $this->capabilities[ $support ] ?? true;
	}

	public function get_children(): array {
		$children = array_values( array_filter(
			$GLOBALS['profile_foundation_choice_rows'],
			fn( $row ) => is_object( $row ) && (int) ( $row->parent_id ?? 0 ) === $this->id
		) );
		usort(
			$children,
			static fn( $left, $right ) => [ (int) ( $left->option_order ?? 0 ), (int) ( $left->id ?? 0 ) ] <=> [ (int) ( $right->option_order ?? 0 ), (int) ( $right->id ?? 0 ) ]
		);
		return $children;
	}
}

class ProfileFoundationDatabase {
	public string $options = 'wp_options';
	public string $last_error = '';
	public ?string $autoload = null;
	public int $read_failures = 0;
	public bool $force_zero_update = false;
	public int $select_count = 0;
	public int $update_count = 0;
	public int $insert_count = 0;
	public int $choice_query_count = 0;
	public int $root_field_query_count = 0;
	public array $root_field_batch_sizes = [];
	public array $root_field_queries = [];
	public bool $root_field_query_failure = false;
	public string $root_field_query_malformed = '';
	public int $field_meta_query_count = 0;
	public array $field_meta_batch_sizes = [];
	public array $field_meta_batches = [];
	public array $field_meta_queries = [];
	public bool $field_meta_query_failure = false;
	public bool $field_meta_query_malformed = false;
	public $before_update = null;
	public $before_insert = null;
	private ?string $raw_option = null;
	private bool $errors_suppressed = false;

	public function raw(): ?string {
		return $this->raw_option;
	}

	public function set_raw( ?string $raw ): void {
		$this->raw_option = $raw;
	}

	public function prepare( string $query, ...$args ): string {
		return (string) wp_json_encode( [ 'query' => $query, 'args' => $args ] );
	}

	public function get_row( string $prepared ) {
		$data = $this->unpack( $prepared );
		if ( ! str_starts_with( $data['query'], 'SELECT option_value' ) ) {
			$this->last_error = 'unexpected query';
			return false;
		}
		$this->select_count++;
		if ( $this->read_failures > 0 ) {
			$this->read_failures = max( 0, $this->read_failures - 1 );
			$this->last_error = 'synthetic read failure';
			return false;
		}
		$this->last_error = '';
		return null === $this->raw_option ? null : (object) [ 'option_value' => $this->raw_option ];
	}

	public function get_results( string $prepared ) {
		$data = $this->unpack( $prepared );
		$args = $data['args'];
		if ( str_starts_with( $data['query'], 'SELECT * FROM %i WHERE parent_id = 0 AND group_id IN (' ) ) {
			$this->root_field_query_count++;
			$this->root_field_queries[] = $data['query'];
			$group_ids = array_slice( $args, 1 );
			$this->root_field_batch_sizes[] = count( $group_ids );
			if ( $this->root_field_query_failure ) {
				$this->last_error = 'synthetic root field query failure';
				return false;
			}
			$this->last_error = '';
			$rows = array_values( array_filter( $GLOBALS['profile_foundation_root_field_rows'], static function( $row ) use ( $group_ids ) {
				return in_array( (int) ( $row->group_id ?? 0 ), $group_ids, true );
			} ) );
			usort( $rows, static function( $left, $right ) {
				return [ (int) $left->group_id, (int) $left->field_order, (int) $left->id ] <=> [ (int) $right->group_id, (int) $right->field_order, (int) $right->id ];
			} );
			if ( '' !== $this->root_field_query_malformed && isset( $rows[0] ) ) {
				switch ( $this->root_field_query_malformed ) {
					case 'nonroot':
						$rows[0]->parent_id = 77;
						break;
					case 'wronggroup':
						$rows[0]->group_id = 999999;
						break;
					case 'duplicate':
						$rows[] = clone $rows[0];
						break;
					case 'malformed':
						unset( $rows[0]->type );
						break;
					case 'null':
						return null;
				}
			}
			return $rows;
		}
		if ( str_starts_with( $data['query'], 'SELECT object_id, meta_key, meta_value' ) ) {
			$this->field_meta_query_count++;
			$this->field_meta_queries[] = $data['query'];
			$field_ids = array_slice( $args, 2 );
			$this->field_meta_batch_sizes[] = count( $field_ids );
			$this->field_meta_batches[] = $field_ids;
			if ( $this->field_meta_query_failure ) {
				$this->last_error = 'synthetic field metadata query failure';
				return false;
			}
			$this->last_error = '';
			if ( $this->field_meta_query_malformed ) {
				return [ (object) [ 'object_id' => 999999, 'meta_key' => 'member_type', 'meta_value' => 'unexpected' ] ];
			}
			$rows = [];
			foreach ( $GLOBALS['profile_foundation_field_meta_rows'] as $row ) {
				if ( in_array( (int) $row->object_id, $field_ids, true ) ) {
					$rows[] = $row;
				}
			}
			return $rows;
		}
		$this->choice_query_count++;
		$parent_ids = array_slice( $args, 1, -1 );
		$rows = [];
		foreach ( $GLOBALS['profile_foundation_choice_rows'] as $row ) {
			if ( in_array( (int) $row->parent_id, $parent_ids, true ) ) {
				$rows[] = $row;
			}
		}
		$this->last_error = '';
		return $rows;
	}

	public function query( string $prepared ) {
		$data = $this->unpack( $prepared );
		$args = $data['args'];
		$query = $data['query'];
		if ( str_starts_with( $query, 'UPDATE' ) ) {
			$this->update_count++;
			if ( is_callable( $this->before_update ) ) {
				$callback = $this->before_update;
				$this->before_update = null;
				$callback( $this );
			}
			if ( $this->force_zero_update || null === $this->raw_option || $this->raw_option !== $args[3] ) {
				$this->last_error = '';
				return 0;
			}
			$this->raw_option = $args[1];
			$this->autoload = 'off';
			$this->last_error = '';
			return 1;
		}
		if ( str_starts_with( $query, 'INSERT' ) ) {
			$this->insert_count++;
			if ( is_callable( $this->before_insert ) ) {
				$callback = $this->before_insert;
				$this->before_insert = null;
				$callback( $this );
			}
			if ( null !== $this->raw_option ) {
				$this->last_error = 'duplicate option';
				return false;
			}
			$this->raw_option = $args[2];
			$this->autoload = 'off';
			$this->last_error = '';
			return 1;
		}
		$this->last_error = 'unexpected query';
		return false;
	}

	public function suppress_errors( $suppress = null ): bool {
		$previous = $this->errors_suppressed;
		if ( null !== $suppress ) {
			$this->errors_suppressed = (bool) $suppress;
		}
		return $previous;
	}

	private function unpack( string $prepared ): array {
		$data = json_decode( $prepared, true );
		if ( ! is_array( $data ) || ! is_string( $data['query'] ?? null ) || ! is_array( $data['args'] ?? null ) ) {
			throw new RuntimeException( 'Invalid synthetic query.' );
		}
		return $data;
	}
}

function wp_json_encode( $value ) {
	return json_encode( $value );
}

function profile_foundation_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function profile_foundation_error( $value, string $message ): WP_Error {
	profile_foundation_assert( is_wp_error( $value ), $message );
	return $value;
}

function profile_foundation_config( array $bindings = [], array $policies = [] ): array {
	return [
		'schema_version' => 1,
		'bindings'       => $bindings,
		'policies'       => $policies,
		'registration'   => [ 'draft' => null, 'active_revision' => null ],
	];
}

function profile_foundation_registration_composition( bool $explicit_account_copy = false ): array {
	$items = [
		[ 'id' => 'account-email', 'kind' => 'account', 'account_key' => 'email' ],
		[ 'id' => 'account-password', 'kind' => 'account', 'account_key' => 'password' ],
		[ 'id' => 'account-username', 'kind' => 'account', 'account_key' => 'username' ],
		[ 'id' => 'account-confirm', 'kind' => 'account', 'account_key' => 'confirm_password' ],
	];
	if ( $explicit_account_copy ) {
		$items[0]['label'] = 'Account email';
	}
	return [
		'schema_version' => 1,
		'form_key'       => 'main',
		'title'          => 'Register',
		'description'    => '',
		'sections'       => [ [ 'id' => 'main', 'title' => 'Registration', 'description' => '', 'items' => $items ] ],
	];
}

function profile_foundation_policy( array $overrides = [] ): array {
	return array_merge(
		[ 'enabled' => true, 'archived' => false, 'edit_contexts' => [ 'profile', 'admin' ], 'validation' => [ 'format' => 'native' ] ],
		$overrides
	);
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/rules/class-registration-rule-engine.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-store.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-buddypress-field-adapter.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-field-catalogue.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-value-validator.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-registration-form-compiler.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-registration-snapshot-store.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-registration-form-service.php';

function profile_foundation_setup_native(): void {
	$specs = [
		[ 1, 'textbox', 'Profile Name', false, false, '', [ 'required' => true ] ],
		[ 2, 'datebox', 'Birth Date', false, false, '', [ 'required' => true ] ],
		[ 3, 'selectbox', 'Country', true, false, '', [ 'required' => true ] ],
		[ 4, 'multiselectbox', 'Interests', true, false, '', [ 'required' => true ] ],
		[ 5, 'number', 'Count', false, false, '', [ 'required' => true ] ],
		[ 6, 'wp-biography', 'Biography', false, false, 'description', [ 'required' => false ] ],
		[ 7, 'textarea', 'Restricted', false, false, '', [ 'required' => true ] ],
		[ 8, 'future-type', 'Legacy', false, false, '', [ 'required' => false ] ],
		[ 9, 'wp-textbox', 'Credential', false, false, 'user_pass', [ 'required' => true ] ],
		[ 10, 'telephone', 'Staff Phone', false, false, '', [ 'required' => true ] ],
		[ 11, 'textbox', 'Protected override', false, false, 'user_pass', [ 'required' => false ] ],
		[ 12, 'url', 'Website', false, false, '', [ 'required' => false ] ],
		[ 13, 'wp-textbox', 'Public website', false, false, 'user_url', [ 'required' => false ] ],
		[ 14, 'wp-textbox', 'Expanded custom metadata', false, false, 'custom_meta', [ 'required' => false ] ],
	];
	$fields = [];
	$by_type = [];
	$types = [];
	foreach ( $specs as $index => $spec ) {
		[ $id, $native_type, $name, $options, $unused, $wp_key, $capabilities ] = $spec;
		$type_obj = new ProfileFoundationNativeType( $native_type, $options, $wp_key );
		$field = new ProfileFoundationNativeField( $id, $native_type, $type_obj, $name, $index, $id === 5, $capabilities );
		$field->group_id = 1;
		if ( 7 === $id ) {
			$field->default_visibility = 'adminsonly';
			$field->custom_visibility = 'disabled';
		}
		if ( 'future-type' === $native_type ) {
			$field->type_obj = null;
		} else {
			$types[ $native_type ] = true;
			$by_type[ $native_type ] = $type_obj;
		}
		$fields[ $id ] = $field;
	}
	$fields[10]->can_delete = '0';
	$fields[7]->capabilities['required'] = false;
	for ( $field_id = 100; $field_id < 200; $field_id++ ) {
		$type_obj = new ProfileFoundationNativeType( 'textbox' );
		$field = new ProfileFoundationNativeField( $field_id, 'textbox', $type_obj, 'Empty metadata field ' . $field_id, $field_id - 86 );
		$field->group_id = 1;
		$fields[ $field_id ] = $field;
		$types['textbox'] = true;
		$by_type['textbox'] = $type_obj;
	}
	$GLOBALS['profile_foundation_fields'] = $fields;
	$GLOBALS['profile_foundation_fields_by_type'] = [];
	foreach ( $fields as $field ) {
		$GLOBALS['profile_foundation_fields_by_type'][ $field->type ] = $field;
	}
	$GLOBALS['profile_foundation_root_field_rows'] = [];
	foreach ( $fields as $field ) {
		$GLOBALS['profile_foundation_root_field_rows'][] = (object) [
			'id' => (string) $field->id,
			'group_id' => (string) $field->group_id,
			'parent_id' => '0',
			'type' => $field->type,
			'name' => $field->name,
			'description' => $field->description,
			'is_required' => (string) (int) $field->is_required,
			'order_by' => 'asc',
			'field_order' => (string) $field->field_order,
			'option_order' => '0',
			'can_delete' => (string) $field->can_delete,
			'is_default_option' => '0',
		];
	}
	$GLOBALS['profile_foundation_types'] = $types;
	$GLOBALS['profile_foundation_wp_supported_keys'] = [ 'first_name', 'last_name', 'nickname', 'description', 'user_url', 'custom_meta', 'wp_capabilities' ];
	$GLOBALS['profile_foundation_groups'] = [
		(object) [ 'id' => 1, 'name' => 'Main', 'group_order' => 0, 'fields' => array_values( $fields ) ],
	];
	$GLOBALS['profile_foundation_meta'] = [ 7 => [ '_none' ], 10 => [ 'staff' ] ];
	$GLOBALS['profile_foundation_field_meta_rows'] = [
		(object) [ 'object_id' => 7, 'meta_key' => 'member_type', 'meta_value' => '_none' ],
		(object) [ 'object_id' => 10, 'meta_key' => 'member_type', 'meta_value' => 'staff' ],
	];
	$GLOBALS['profile_foundation_object_cache'] = [
		'xprofile_field_meta' => [ 7 => [ 'member_type' => [ '_none' ], 'preserved_meta' => [ 'keep this cached row' ] ] ],
		'bp_xprofile_fields' => [],
	];
	$GLOBALS['profile_foundation_field_meta_fallback_queries'] = 0;
	$GLOBALS['profile_foundation_native_meta_error'] = '';
	$GLOBALS['profile_foundation_native_field_calls'] = [];
	$GLOBALS['profile_foundation_native_field_fallbacks'] = 0;
	$GLOBALS['profile_foundation_native_userdata_default_reads'] = 0;
	$GLOBALS['userdata'] = null;
	$GLOBALS['profile_foundation_userdata_reads'] = 0;
	$GLOBALS['profile_foundation_current_user_reads'] = 0;
	$GLOBALS['profile_foundation_user_meta_reads'] = 0;
	$GLOBALS['profile_foundation_relationship_reads'] = 0;
	$GLOBALS['profile_foundation_display_hidden'] = [ 9 => [ 7 ], 10 => [ 10 ] ];
	$GLOBALS['profile_foundation_member_types'] = [ 2 => [ 'staff' ], 3 => [] ];
	$GLOBALS['profile_foundation_choice_rows'] = [
		(object) [ 'id' => 31, 'parent_id' => 3, 'name' => 'pl', 'option_order' => 1, 'is_default_option' => 1 ],
		(object) [ 'id' => 32, 'parent_id' => 3, 'name' => 'nl', 'option_order' => 2, 'is_default_option' => 0 ],
		(object) [ 'id' => 33, 'parent_id' => 3, 'name' => 'King' . chr( 92 ) . "'s", 'option_order' => 3, 'is_default_option' => 0 ],
		(object) [ 'id' => 41, 'parent_id' => 4, 'name' => 'reading', 'option_order' => 1, 'is_default_option' => 0 ],
		(object) [ 'id' => 42, 'parent_id' => 4, 'name' => 'music', 'option_order' => 2, 'is_default_option' => 0 ],
	];
	$GLOBALS['profile_foundation_values'] = [
		1 => [ 1 => '0', 2 => 'legacy-name' ],
		2 => [ 1 => '2024-02-29 00:00:00' ],
		3 => [ 1 => 'pl' ],
		4 => [ 1 => serialize( [ 'reading', 'music' ] ) ],
		5 => [ 1 => '0' ],
		7 => [ 1 => 'restricted value' ],
		8 => [ 1 => 'legacy canonical value' ],
		10 => [ 2 => '123' ],
	];
	$GLOBALS['profile_foundation_wp_values'] = [
		1 => [ 'description' => 'Canonical biography', 'user_url' => 'https://example.org/profile' ],
		2 => [ 'description' => 'Ambient biography', 'user_url' => 'https://ambient.example/profile' ],
	];
	$GLOBALS['profile_foundation_raw_reads'] = [];
	$GLOBALS['profile_foundation_wp_reads'] = [];
	$GLOBALS['profile_foundation_setter_calls'] = [];
	$GLOBALS['profile_foundation_meta_events'] = [];
	$GLOBALS['profile_foundation_hidden_calls'] = [];
	$GLOBALS['profile_foundation_wp_values_calls'] = [];
	$GLOBALS['profile_foundation_hidden'] = [ 1 => [ 1 ] ];
	$GLOBALS['profile_foundation_current_user'] = 0;
	$GLOBALS['profile_foundation_displayed_user_id'] = 0;
	$GLOBALS['profile_foundation_prevalidate'] = null;
	$GLOBALS['profile_foundation_choice_queries'] = 0;
}

function profile_foundation_test_store(): void {
	$database = new ProfileFoundationDatabase();
	$store = new IARF_Profile_Configuration_Store( $database );
	$empty = $store->read();
	profile_foundation_assert( true === $empty['ok'] && false === $empty['exists'], 'Absent configuration should be an explicit empty document.' );
	profile_foundation_assert( [] === $empty['configuration']['bindings'] && null === $empty['configuration']['registration']['draft'], 'Absent configuration should use the documented empty schema.' );
	profile_foundation_assert( is_string( $empty['revision'] ), 'Absent snapshots need a revision.' );
	profile_foundation_assert( [] === $store->validate( $empty['configuration'] ), 'The Phase 1 registration shape must remain valid without rewriting.' );
	$composition = profile_foundation_registration_composition();
	$revision = str_repeat( 'a', 64 );
	$extended = profile_foundation_config();
	$extended['registration'] = [ 'draft' => $composition, 'active_revision' => $revision, 'enabled' => false, 'history' => [ $revision ] ];
	profile_foundation_assert( [] === $store->validate( $extended ), 'Registration drafts, active references, enabled state, and bounded history must validate.' );
	$extended_database = new ProfileFoundationDatabase();
	$extended_store = new IARF_Profile_Configuration_Store( $extended_database );
	$extended_write = $extended_store->write( $extended_store->read(), $extended );
	$extended_read = $extended_store->read();
	profile_foundation_assert( true === $extended_write['ok'] && true === $extended_read['ok'] && $composition === $extended_read['configuration']['registration']['draft'] && false === $extended_read['configuration']['registration']['enabled'] && [ $revision ] === $extended_read['configuration']['registration']['history'], 'Extended registration JSON must round-trip with object/list composition shapes intact.' );
	$grouped_composition = profile_foundation_registration_composition();
	$grouped_composition['schema_version'] = 2;
	$grouped_composition['sections'][0]['items'][] = [
		'id' => 'interests',
		'kind' => 'profile',
		'field_key' => 'profile.interests',
		'required' => false,
		'presentation' => [
			'width' => 'full',
			'choice_groups' => [ [ 'title' => 'Culture', 'description' => 'Read [more](/culture/).', 'values' => [ 'reading', 'music' ] ] ],
			'choice_descriptions' => [ [ 'value' => 'reading', 'description' => 'Books and journals.' ] ],
		],
	];
	$grouped = profile_foundation_config();
	$grouped['registration']['draft'] = $grouped_composition;
	profile_foundation_assert( [] === $store->validate( $grouped ), 'A V2 composition presentation with groups must validate.' );
	$grouped_database = new ProfileFoundationDatabase();
	$grouped_store = new IARF_Profile_Configuration_Store( $grouped_database );
	$grouped_write = $grouped_store->write( $grouped_store->read(), $grouped );
	$grouped_raw = $grouped_database->raw();
	$grouped_read = $grouped_store->read();
	profile_foundation_assert( true === $grouped_write['ok'] && true === $grouped_read['ok'] && $grouped_composition === $grouped_read['configuration']['registration']['draft'], 'Presentation choice groups and descriptions round-trip through the store exactly.' );
	profile_foundation_assert( is_string( $grouped_raw ) && str_contains( $grouped_raw, '"choice_groups":[{"title":"Culture"' ) && str_contains( $grouped_raw, '"values":["reading","music"]' ) && str_contains( $grouped_raw, '"choice_descriptions":[{"value":"reading"' ), 'Stored presentation groups stay JSON objects and their values stay a JSON list.' );
	$bad_registration = $extended;
	$bad_registration['registration']['enabled'] = 1;
	profile_foundation_assert( [] !== $store->validate( $bad_registration ), 'Registration enabled state must be boolean.' );
	$bad_registration = $extended;
	$bad_registration['registration']['history'] = [ $revision, $revision ];
	profile_foundation_assert( [] !== $store->validate( $bad_registration ), 'Registration history references must be unique.' );
	$bad_registration = $extended;
	$bad_registration['registration']['history'] = [];
	profile_foundation_assert( [] !== $store->validate( $bad_registration ), 'An active reference must occur in history.' );
	$bad_registration = $extended;
	$bad_registration['registration']['history'] = array_fill( 0, 21, str_repeat( 'b', 64 ) );
	profile_foundation_assert( [] !== $store->validate( $bad_registration ), 'Registration history must be bounded to twenty references.' );
	$bad_registration = $extended;
	$bad_registration['registration']['draft']['sections'] = (object) [];
	profile_foundation_assert( [] !== $store->validate( $bad_registration ), 'Composition section containers must remain lists.' );
	$GLOBALS['profile_foundation_actions'] = [];

	$invalid = profile_foundation_config();
	$invalid['extra'] = true;
	profile_foundation_assert( [] !== $store->validate( $invalid ), 'Unknown configuration keys must fail validation.' );
	$duplicate = profile_foundation_config(
		[
			'profile.first' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'shared' ],
			'profile.second' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'shared' ],
		]
	);
	profile_foundation_assert( [] !== $store->validate( $duplicate ), 'Duplicate native bindings and semantic roles must fail validation.' );
	$bad_policy = profile_foundation_config(
		[ 'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'country' ] ],
		[ 'profile.country' => [ 'enabled' => 1, 'edit_contexts' => [ 'signup' ], 'validation' => [ 'pattern' => '.*' ] ] ]
	);
	profile_foundation_assert( [] !== $store->validate( $bad_policy ), 'Policy booleans, contexts, and executable constraints must be rejected.' );
	$retirement_binding = [ 'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'country' ] ];
	$retirement_config = profile_foundation_config( $retirement_binding, [ 'profile.country' => profile_foundation_policy( [ 'retired_choices' => [ 'pl', 'nl' ] ] ) ] );
	profile_foundation_assert( [] === $store->validate( $retirement_config ), 'A bounded list of retired storage values must be accepted in schema version 1.' );
	foreach ( [
		[ 'pl', 'pl' ],
		[ '' ],
		[ null ],
		[ str_repeat( 'x', 201 ) ],
		[ 'not-a-list' => 'pl' ],
	] as $invalid_retired_choices ) {
		$bad_retirement = profile_foundation_config( $retirement_binding, [ 'profile.country' => profile_foundation_policy( [ 'retired_choices' => $invalid_retired_choices ] ) ] );
		profile_foundation_assert( [] !== $store->validate( $bad_retirement ), 'Malformed, duplicate, empty, and overlong retirement values must fail configuration validation.' );
	}
	$maximum_retired_choices = [];
	for ( $index = 0; $index < 1000; ++$index ) {
		$maximum_retired_choices[] = 'retired-' . $index;
	}
	$maximum_retirement = profile_foundation_config( $retirement_binding, [ 'profile.country' => profile_foundation_policy( [ 'retired_choices' => $maximum_retired_choices ] ) ] );
	profile_foundation_assert( [] === $store->validate( $maximum_retirement ), 'Exactly 1000 unique retirement values must be accepted.' );
	$maximum_retired_choices[] = 'retired-1000';
	$too_many_retirement = profile_foundation_config( $retirement_binding, [ 'profile.country' => profile_foundation_policy( [ 'retired_choices' => $maximum_retired_choices ] ) ] );
	profile_foundation_assert( [] !== $store->validate( $too_many_retirement ), 'More than 1000 retirement values must be rejected.' );
	$large = profile_foundation_config();
	$large['bindings'] = [ 'profile.big' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => str_repeat( 'a', 60000 ) ] ];
	profile_foundation_assert( [] !== $store->validate( $large ), 'Oversized documents or roles must be rejected.' );

	$database->set_raw( '{"schema_version":1}' );
	$malformed = $store->read();
	profile_foundation_assert( false === $malformed['ok'] && true === $malformed['exists'], 'Malformed stored JSON must not look absent or writable.' );
	$bad_write = $store->write( $malformed, profile_foundation_config() );
	profile_foundation_assert( false === $bad_write['ok'] && 400 === $bad_write['status'], 'Malformed read snapshots must never be writable.' );
	$bad_shape_json = '{"schema_version":1,"bindings":{},"policies":{"profile.name":{"edit_contexts":{}}},"registration":{"draft":null,"active_revision":null}}';
	$database->set_raw( $bad_shape_json );
	profile_foundation_assert( false === $store->read()['ok'], 'JSON object shapes must not be accepted where the contract requires a list.' );
	$bad_retirement_shape_json = '{"schema_version":1,"bindings":{"profile.country":{"provider":"buddypress","field_id":3,"semantic_role":"country"}},"policies":{"profile.country":{"retired_choices":{}}},"registration":{"draft":null,"active_revision":null}}';
	$database->set_raw( $bad_retirement_shape_json );
	profile_foundation_assert( false === $store->read()['ok'], 'An object must not be accepted where retired_choices requires a JSON list.' );
	$database->set_raw( null );
	$legacy_database = new ProfileFoundationDatabase();
	$legacy_store = new IARF_Profile_Configuration_Store( $legacy_database );
	$legacy_json = '{"schema_version":1,"bindings":{"profile.name":{"provider":"buddypress","field_id":1,"semantic_role":"display_name"}},"policies":{"profile.name":{"enabled":true,"archived":false,"edit_contexts":["profile","admin"],"validation":{"format":"native"}}},"registration":{"draft":null,"active_revision":null}}';
	$legacy_database->set_raw( $legacy_json );
	$legacy_reads_before = $legacy_database->update_count;
	$legacy_read = $legacy_store->read();
	profile_foundation_assert( true === $legacy_read['ok'] && ! array_key_exists( 'retired_choices', $legacy_read['configuration']['policies']['profile.name'] ) && $legacy_json === $legacy_database->raw() && $legacy_reads_before === $legacy_database->update_count, 'Legacy policies must remain readable without adding a default or writing on read.' );
	$choice_source_policy = profile_foundation_policy( [
		'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'DE', 'label' => 'Germany' ] ] ],
		'choice_labels' => [ [ 'value' => 'DE', 'label' => 'Deutschland' ] ],
		'presentation' => [ 'widget' => 'select', 'width' => 'half' ],
	] );
	$choice_source_config = profile_foundation_config(
		[ 'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'country' ] ],
		[ 'profile.country' => $choice_source_policy ]
	);
	$choice_source_config['schema_version'] = 2;
	$choice_source_database = new ProfileFoundationDatabase();
	$choice_source_store = new IARF_Profile_Configuration_Store( $choice_source_database );
	$choice_source_actions_before = $GLOBALS['profile_foundation_actions'];
	$choice_source_write = $choice_source_store->write( $choice_source_store->read(), $choice_source_config );
	$choice_source_raw = $choice_source_database->raw();
	$choice_source_writes_before_read = $choice_source_database->update_count;
	$choice_source_read = $choice_source_store->read();
	profile_foundation_assert( true === $choice_source_write['ok'] && true === $choice_source_read['ok'] && $choice_source_policy === $choice_source_read['configuration']['policies']['profile.country'] && $choice_source_writes_before_read === $choice_source_database->update_count && $choice_source_raw === $choice_source_database->raw(), 'Version 2 choice policy extensions must round-trip as exact JSON shapes without read-time migration writes.' );
	$empty_extensions_config = $choice_source_config;
	$empty_extensions_config['policies']['profile.country']['choice_source'] = null;
	$empty_extensions_config['policies']['profile.country']['choice_labels'] = [];
	$empty_extensions_config['policies']['profile.country']['presentation'] = [];
	$empty_extensions_database = new ProfileFoundationDatabase();
	$empty_extensions_store = new IARF_Profile_Configuration_Store( $empty_extensions_database );
	$empty_extensions_write = $empty_extensions_store->write( $empty_extensions_store->read(), $empty_extensions_config );
	$empty_extensions_read = $empty_extensions_store->read();
	profile_foundation_assert( true === $empty_extensions_write['ok'] && true === $empty_extensions_read['ok'] && $empty_extensions_config['policies']['profile.country'] === $empty_extensions_read['configuration']['policies']['profile.country'], 'An explicit Native source, empty label list, and empty presentation object must round-trip distinctly and exactly.' );
	$version_one_extension_json = str_replace( '"schema_version":2', '"schema_version":1', (string) $choice_source_raw );
	$choice_source_database->set_raw( $version_one_extension_json );
	profile_foundation_assert( false === $choice_source_store->read()['ok'] && $version_one_extension_json === $choice_source_database->raw() && $choice_source_writes_before_read === $choice_source_database->update_count, 'Version 1 JSON containing extensions must be rejected without being rewritten.' );
	$bad_extension_shape_json = '{"schema_version":2,"bindings":{"profile.country":{"provider":"buddypress","field_id":3,"semantic_role":"country"}},"policies":{"profile.country":{"choice_source":[],"choice_labels":[],"presentation":{}}},"registration":{"draft":null,"active_revision":null}}';
	$choice_source_database->set_raw( $bad_extension_shape_json );
	profile_foundation_assert( false === $choice_source_store->read()['ok'] && $bad_extension_shape_json === $choice_source_database->raw() && $choice_source_writes_before_read === $choice_source_database->update_count, 'Malformed v2 JSON container shapes must be rejected without a repair write.' );
	$choice_source_database->set_raw( null );
	$GLOBALS['profile_foundation_actions'] = $choice_source_actions_before;
	$retirement_database = new ProfileFoundationDatabase();
	$retirement_store = new IARF_Profile_Configuration_Store( $retirement_database );
	$retirement_actions_before = $GLOBALS['profile_foundation_actions'];
	$retirement_write = $retirement_store->write( $retirement_store->read(), $retirement_config );
	$retirement_raw = $retirement_database->raw();
	$retirement_read = $retirement_store->read();
	$GLOBALS['profile_foundation_actions'] = $retirement_actions_before;
	profile_foundation_assert( true === $retirement_write['ok'] && is_string( $retirement_raw ) && str_contains( $retirement_raw, '"retired_choices":["pl","nl"]' ) && [ 'pl', 'nl' ] === $retirement_read['configuration']['policies']['profile.country']['retired_choices'], 'Retired values must round-trip as a JSON list.' );

	$candidate = profile_foundation_config(
		[ 'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ] ],
		[ 'profile.name' => profile_foundation_policy( [ 'edit_contexts' => [ 'profile' ] ] ) ]
	);
	$added = $store->write( $empty, $candidate );
	profile_foundation_assert( true === $added['ok'] && 'off' === $database->autoload, 'The first write must persist the exact JSON option as non-autoloaded.' );
	$first_raw = $database->raw();
	$generic_old_values = [];
	$GLOBALS['profile_foundation_filters']['pre_update_option'] = static function( $value, $option, $old_value ) use ( &$generic_old_values ) {
		$generic_old_values[] = $old_value;
		return $value;
	};
	$second_snapshot = $store->read();
	$store->write( $second_snapshot, $candidate );
	profile_foundation_assert( isset( $generic_old_values[0] ) && $generic_old_values[0] === $first_raw, 'Pre-update filters should receive the prior raw JSON value.' );
	unset( $GLOBALS['profile_foundation_filters']['pre_update_option'] );
	$raw = $database->raw();
	profile_foundation_assert( is_string( $raw ) && str_contains( $raw, '"schema_version":1' ), 'The option representation must remain JSON text.' );
	$hooks = array_values( array_filter( $GLOBALS['profile_foundation_actions'], static function( $action ) {
		return in_array( $action[0], [ 'add_option_iarf_profile_configuration_v1', 'added_option' ], true );
	} ) );
	profile_foundation_assert( 2 === count( $hooks ), 'Successful insert must fire the committed WordPress option hooks.' );
	profile_foundation_assert( is_string( $hooks[0][1][1] ) && $hooks[0][1][1] === $raw, 'Committed option hooks must receive the stored JSON string.' );
	profile_foundation_assert( in_array( [ 'iarf_profile_configuration_v1', 'options' ], $GLOBALS['profile_foundation_cache_deletes'], true ), 'Successful writes must invalidate the option cache.' );

	$before = $database->update_count;
	$no_op = $store->write( $added['snapshot'], $candidate );
	profile_foundation_assert( true === $no_op['ok'] && $before === $database->update_count, 'A no-op write should verify the stored snapshot without mutating it.' );

	$stale = $added['snapshot'];
	$database->set_raw( "\n" . $raw );
	$conflict = $store->write( $stale, $candidate );
	profile_foundation_assert( false === $conflict['ok'] && 409 === $conflict['status'], 'A byte-only JSON change must conflict.' );

	$database->set_raw( $raw );
	$race_snapshot = $store->read();
	$changed = $candidate;
	$changed['policies']['profile.name']['enabled'] = false;
	$database->before_update = static function( ProfileFoundationDatabase $db ) use ( $raw ): void {
		$db->set_raw( "\n" . $raw );
	};
	$race = $store->write( $race_snapshot, $changed );
	profile_foundation_assert( false === $race['ok'] && 409 === $race['status'], 'A concurrent exact-byte compare-and-set race must conflict.' );

	$database->set_raw( $raw );
	$zero_snapshot = $store->read();
	$database->force_zero_update = true;
	$zero = $store->write( $zero_snapshot, $changed );
	$database->force_zero_update = false;
	profile_foundation_assert( false === $zero['ok'] && 503 === $zero['status'], 'An unexplained zero-row update must fail as uncertain storage.' );

	$readback_db = new ProfileFoundationDatabase();
	$readback_store = new IARF_Profile_Configuration_Store( $readback_db );
	$readback_initial = $readback_store->read();
	$readback_added = $readback_store->write( $readback_initial, $candidate );
	$readback_changed = $candidate;
	$readback_changed['policies']['profile.name']['enabled'] = false;
	$readback_db->before_update = static function( ProfileFoundationDatabase $db ): void {
		$db->read_failures = 1;
	};
	$readback_failure = $readback_store->write( $readback_added['snapshot'], $readback_changed );
	profile_foundation_assert( false === $readback_failure['ok'] && 503 === $readback_failure['status'], 'An unreadable post-write state must remain an uncertain failure.' );

	$database->set_raw( null );
	$absent_snapshot = $store->read();
	$database->before_insert = static function( ProfileFoundationDatabase $db ): void {
		$db->set_raw( '{"schema_version":1,"bindings":{},"policies":{},"registration":{"draft":null,"active_revision":null}}' );
	};
	$insert_race = $store->write( $absent_snapshot, $candidate );
	profile_foundation_assert( false === $insert_race['ok'] && 409 === $insert_race['status'], 'An absent-row insert race must report a conflict.' );

	$database->set_raw( null );
	$absent_snapshot = $store->read();
	$GLOBALS['profile_foundation_filters']['pre_update_option_iarf_profile_configuration_v1'] = static function( $value ) {
		return false;
	};
	$non_string = $store->write( $absent_snapshot, $candidate );
	profile_foundation_assert( false === $non_string['ok'] && 400 === $non_string['status'] && null === $database->raw(), 'A nonstring option filter result must be rejected without writing.' );
	$GLOBALS['profile_foundation_filters']['pre_update_option_iarf_profile_configuration_v1'] = static function( $value ) {
		return '{"schema_version":1}';
	};
	$invalid_filtered = $store->write( $absent_snapshot, $candidate );
	profile_foundation_assert( false === $invalid_filtered['ok'] && null === $database->raw(), 'A filter that returns invalid JSON must be rejected.' );
	unset( $GLOBALS['profile_foundation_filters']['pre_update_option_iarf_profile_configuration_v1'] );

}

function profile_foundation_test_adapter_and_catalogue(): array {
	profile_foundation_setup_native();
	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$adapter = new IARF_BuddyPress_Field_Adapter( $database );
	$definitions = $adapter->read_definitions();
	profile_foundation_assert( ! is_wp_error( $definitions ), 'Native definitions should be available.' );
	profile_foundation_assert( 0 === count( $GLOBALS['profile_foundation_raw_reads'] ) && 0 === count( $GLOBALS['profile_foundation_wp_reads'] ), 'Definition enumeration must not read member values.' );
	profile_foundation_assert( [] === $GLOBALS['profile_foundation_hidden_calls'] && 0 === $GLOBALS['profile_foundation_userdata_reads'] && 0 === $GLOBALS['profile_foundation_current_user_reads'] && 0 === $GLOBALS['profile_foundation_user_meta_reads'] && 0 === $GLOBALS['profile_foundation_relationship_reads'], 'Definition enumeration must not inspect ambient users, hidden fields, user metadata, or relationships.' );
	profile_foundation_assert( 0 === $GLOBALS['profile_foundation_native_field_fallbacks'] && 114 === count( $GLOBALS['profile_foundation_native_field_calls'] ) && array_reduce( $GLOBALS['profile_foundation_native_field_calls'], static function( $valid, $call ) { return $valid && null === $call[1] && false === $call[2]; }, true ), 'Every native field object must be constructed from the primed definition cache with data loading disabled.' );
	profile_foundation_assert( 114 === count( $GLOBALS['profile_foundation_object_cache']['bp_xprofile_fields'] ) && is_object( $GLOBALS['profile_foundation_object_cache']['bp_xprofile_fields'][1] ) && 1 === (int) $GLOBALS['profile_foundation_object_cache']['bp_xprofile_fields'][1]->id, 'Native field cache entries must use verified raw rows indexed by field ID.' );
	profile_foundation_assert( 1 === $database->choice_query_count, 'Choice definitions should be fetched in one bounded query.' );
	profile_foundation_assert( 1 === $database->root_field_query_count && [ 1 ] === $database->root_field_batch_sizes && str_contains( $database->root_field_queries[0], 'parent_id = 0' ) && str_contains( $database->root_field_queries[0], 'group_id IN (' ) && str_contains( $database->root_field_queries[0], 'ORDER BY group_id ASC, field_order ASC, id ASC' ), 'Root definitions must use one ordered prepared query for trusted group IDs.' );
	profile_foundation_assert( 1 === $database->field_meta_query_count && [ 112 ] === $database->field_meta_batch_sizes && 112 <= 500, 'Many metadata-free definitions should receive one bounded negative-cache query.' );
	profile_foundation_assert( str_contains( $database->field_meta_queries[0], 'object_type = %s' ) && str_contains( $database->field_meta_queries[0], 'object_id IN (' ), 'The metadata batch must remain a prepared definition-only field query.' );
	profile_foundation_assert( 0 === $GLOBALS['profile_foundation_field_meta_fallback_queries'], 'Successful empty metadata batches must prevent native per-field fallback queries.' );
	profile_foundation_assert( [ 'keep this cached row' ] === $GLOBALS['profile_foundation_object_cache']['xprofile_field_meta'][7]['preserved_meta'], 'A preexisting populated field metadata cache entry must remain intact.' );
	profile_foundation_assert( 1 === count( array_filter( $GLOBALS['profile_foundation_meta_events'], static function( $event ) { return 'prime' === $event[0]; } ) ), 'Field metadata must be bulk-primed once.' );
	$prime_index = null;
	$first_meta_index = null;
	$first_field_index = null;
	foreach ( $GLOBALS['profile_foundation_meta_events'] as $index => $event ) {
		if ( 'prime' === $event[0] && null === $prime_index ) {
			$prime_index = $index;
		}
		if ( 'meta' === $event[0] && null === $first_meta_index ) {
			$first_meta_index = $index;
		}
		if ( 'field' === $event[0] && null === $first_field_index ) {
			$first_field_index = $index;
		}
	}
	profile_foundation_assert( is_int( $prime_index ) && is_int( $first_meta_index ) && $prime_index < $first_meta_index && is_int( $first_field_index ) && $prime_index < $first_field_index, 'Bulk metadata priming must precede native field construction and per-field metadata reads.' );
	profile_foundation_assert( [ 'user_id' => 0, 'member_type' => false, 'fetch_fields' => false, 'fetch_field_data' => false, 'fetch_visibility_level' => false, 'update_meta_cache' => true, 'hide_empty_groups' => false, 'hide_empty_fields' => false ] === $GLOBALS['profile_foundation_groups_args'], 'Definition enumeration must request only unscoped group roots, without fields, visibility, or member values.' );

	$by_id = [];
	foreach ( $definitions['fields'] as $definition ) {
		$by_id[ $definition['source']['field_id'] ] = $definition;
	}
	$expected_keys = [ 'source', 'name', 'description', 'group', 'order', 'native_type', 'kind', 'native_required', 'supports_required', 'supports_options', 'choices', 'visibility', 'member_types', 'wp_user_key' ];
	profile_foundation_assert( $expected_keys === array_keys( $by_id[1] ), 'Adapter definitions must expose exactly the specified projection.' );
	profile_foundation_assert( $by_id[3]['choices'][0] === [ 'id' => 31, 'value' => 'pl', 'label' => 'pl', 'order' => 1, 'is_default' => true ], 'Choice names must remain their canonical values with native order and IDs.' );
	$stored_escaped_choice = $GLOBALS['profile_foundation_choice_rows'][2]->name;
	profile_foundation_assert( "King's" === $by_id[3]['choices'][2]['value'] && stripslashes( $stored_escaped_choice ) === $by_id[3]['choices'][2]['value'], 'Choice storage values must match BuddyPress fill_data slash stripping.' );
	profile_foundation_assert( ! is_wp_error( $adapter->validate_native( $by_id[3], $by_id[3]['choices'][2]['value'], false ) ), 'The projected native choice value must remain accepted by native choice validation.' );
	profile_foundation_assert( null === $by_id[8]['kind'] && null === $by_id[8]['wp_user_key'], 'Unregistered types must remain unclassified and read-only.' );
	profile_foundation_assert( null === $by_id[11]['kind'] && null === $by_id[11]['wp_user_key'] && null === $by_id[14]['kind'] && null === $by_id[14]['wp_user_key'], 'Protected and unapproved backing keys must remain undisclosed and unclassified.' );
	profile_foundation_assert( 'user_url' === $by_id[13]['wp_user_key'] && null === $by_id[13]['kind'], 'Recognized wp-textbox backing keys remain readable but read-only.' );
	profile_foundation_assert( [ '_none' ] === $by_id[7]['member_types'] && 'adminsonly' === $by_id[7]['visibility']['default_visibility'], 'Raw restrictions and private visibility must be preserved.' );
	profile_foundation_assert( false === $by_id[7]['supports_required'], 'Native required capability must come from field type features.' );
	$cached_definitions = $adapter->read_definitions();
	profile_foundation_assert( ! is_wp_error( $cached_definitions ) && $definitions['native_signature'] === $cached_definitions['native_signature'] && [ '_none' ] === $cached_definitions['fields'][6]['member_types'] && 'adminsonly' === $cached_definitions['fields'][6]['visibility']['default_visibility'], 'Negative caching must preserve _none, visibility, and the native signature.' );
	profile_foundation_assert( 1 === $database->field_meta_query_count && 2 === $database->root_field_query_count && 2 === $database->choice_query_count, 'A second definition read should reuse the verified metadata cache while retaining bounded root and choice batches.' );

	$registered_types = $GLOBALS['profile_foundation_types'];
	unset( $GLOBALS['profile_foundation_types']['textbox'] );
	$removed_textbox = $adapter->read_definitions();
	profile_foundation_assert( ! is_wp_error( $removed_textbox ) && null === $removed_textbox['fields'][0]['kind'], 'A supported spelling absent from the registered map must not receive an editable kind.' );
	$GLOBALS['profile_foundation_types'] = $registered_types;

	$signature = $definitions['native_signature'];
	$GLOBALS['profile_foundation_fields'][1]->can_delete = '0';
	$changed_management = $adapter->read_definitions();
	profile_foundation_assert( ! is_wp_error( $changed_management ) && $signature !== $changed_management['native_signature'], 'Management capability changes must invalidate the internal native signature.' );
	$GLOBALS['profile_foundation_fields'][1]->can_delete = '1';
	$GLOBALS['profile_foundation_fields'][1]->capabilities['switch_fieldtype'] = false;
	$changed_features = $adapter->read_definitions();
	profile_foundation_assert( ! is_wp_error( $changed_features ) && $signature !== $changed_features['native_signature'], 'Native field capability changes must invalidate the signature.' );
	$GLOBALS['profile_foundation_fields'][1]->capabilities['switch_fieldtype'] = true;

	profile_foundation_assert( '0' === $adapter->read_value( 1, 1 ), 'String zero must be preserved by canonical raw reads.' );
	profile_foundation_assert( [ 'reading', 'music' ] === $adapter->read_value( 4, 1 ), 'Serialized multi-values must decode to a list.' );
	$single_raw_choice = $GLOBALS['profile_foundation_choice_rows'][2]->name;
	$single_canonical_choice = "King's";
	$single_escaped_choice = addslashes( $single_raw_choice );
	$GLOBALS['profile_foundation_values'][3][1] = $single_raw_choice;
	profile_foundation_assert( $single_canonical_choice === $adapter->read_value( 3, 1 ), 'A listed single-choice Native value must read back canonically.' );
	$GLOBALS['profile_foundation_values'][3][1] = $single_escaped_choice;
	profile_foundation_assert( $single_canonical_choice === $adapter->read_value( 3, 1 ), 'A single-choice value with exactly one extra escaping layer must read back canonically.' );
	$unknown_single_choice = "Unlisted\\' choice";
	$GLOBALS['profile_foundation_values'][3][1] = $unknown_single_choice;
	profile_foundation_assert( $unknown_single_choice === $adapter->read_value( 3, 1 ), 'An unlisted single-choice value must be preserved exactly.' );
	$overescaped_single_choice = addslashes( $single_escaped_choice );
	$GLOBALS['profile_foundation_values'][3][1] = $overescaped_single_choice;
	profile_foundation_assert( $overescaped_single_choice === $adapter->read_value( 3, 1 ), 'A single-choice value with more than one extra escaping layer must remain unrecognized and unchanged.' );

	$multi_raw_choice = 'Publisher' . chr( 92 ) . "'s list";
	$multi_canonical_choice = "Publisher's list";
	$multi_escaped_choice = addslashes( $multi_raw_choice );
	$GLOBALS['profile_foundation_choice_rows'][] = (object) [ 'id' => 43, 'parent_id' => 4, 'name' => $multi_raw_choice, 'option_order' => 3, 'is_default_option' => 0 ];
	$GLOBALS['profile_foundation_values'][4][1] = serialize( [ $multi_raw_choice, 'music' ] );
	profile_foundation_assert( [ $multi_canonical_choice, 'music' ] === $adapter->read_value( 4, 1 ), 'Listed multi-choice Native values must read back canonically in order.' );
	$GLOBALS['profile_foundation_values'][4][1] = serialize( [ $multi_escaped_choice, 'music' ] );
	profile_foundation_assert( [ $multi_canonical_choice, 'music' ] === $adapter->read_value( 4, 1 ), 'Multi-choice values with exactly one extra escaping layer must read back canonically.' );
	$unknown_multi_choice = "Unlisted\\' choice";
	$GLOBALS['profile_foundation_values'][4][1] = serialize( [ $multi_escaped_choice, $unknown_multi_choice ] );
	profile_foundation_assert( [ $multi_canonical_choice, $unknown_multi_choice ] === $adapter->read_value( 4, 1 ), 'Unlisted multi-choice values must be preserved exactly while listed values canonicalize.' );
	$overescaped_multi_choice = addslashes( $multi_escaped_choice );
	$GLOBALS['profile_foundation_values'][4][1] = serialize( [ $overescaped_multi_choice ] );
	profile_foundation_assert( [ $overescaped_multi_choice ] === $adapter->read_value( 4, 1 ), 'A multi-choice value with more than one extra escaping layer must remain unrecognized and unchanged.' );
	$GLOBALS['profile_foundation_choice_rows'][] = (object) [ 'id' => 34, 'parent_id' => 3, 'name' => $single_escaped_choice, 'option_order' => 4, 'is_default_option' => 0 ];
	$GLOBALS['profile_foundation_values'][3][1] = $single_escaped_choice;
	$colliding_choice = $adapter->read_value( 3, 1 );
	profile_foundation_assert( is_wp_error( $colliding_choice ) && 'profile_native_invalid_definition' === $colliding_choice->get_error_code(), 'Choices that collide between raw and exactly-one-layer matches must fail as an invalid definition.' );
	array_pop( $GLOBALS['profile_foundation_choice_rows'] );
	array_pop( $GLOBALS['profile_foundation_choice_rows'] );
	$GLOBALS['profile_foundation_values'][3][1] = 'pl';
	$GLOBALS['profile_foundation_values'][4][1] = serialize( [ 'reading', 'music' ] );
	$GLOBALS['profile_foundation_values'][4][1] = serialize( [ 'reading' => 'music' ] );
	profile_foundation_error( $adapter->read_value( 4, 1 ), 'Associative serialized profile values must fail closed.' );
	$GLOBALS['profile_foundation_values'][4][1] = serialize( new stdClass() );
	profile_foundation_error( $adapter->read_value( 4, 1 ), 'Serialized objects must fail closed.' );
	profile_foundation_values_reset();
	profile_foundation_assert( 'Canonical biography' === $adapter->read_value( 6, 1 ), 'WordPress biography must read through its native backing-field getter.' );
	profile_foundation_assert( [] !== $GLOBALS['profile_foundation_wp_reads'] && [] === array_filter( $GLOBALS['profile_foundation_raw_reads'], static function( $read ) { return 6 === $read[0]; } ), 'Biography must not depend on xProfile data rows.' );
	profile_foundation_assert( 'legacy canonical value' === $adapter->read_value( 8, 1 ), 'Unsupported definitions remain canonically readable.' );
	$raw_reads_before_protected = count( $GLOBALS['profile_foundation_raw_reads'] );
	$wp_reads_before_protected = count( $GLOBALS['profile_foundation_wp_reads'] );
	$setters_before_protected = count( $GLOBALS['profile_foundation_setter_calls'] );
	profile_foundation_error( $adapter->read_value( 11, 1 ), 'A registered textbox override carrying user_pass must be denied before native fallback.' );
	profile_foundation_error( $adapter->write_value( 11, 1, 'never store', false ), 'A protected backing field must be denied before the native setter.' );
	profile_foundation_error( $adapter->validate_native( $by_id[11], 'never validate', false ), 'A protected backing field must be denied before native validation.' );
	profile_foundation_error( $adapter->read_value( 14, 1 ), 'Filter-expanded user metadata must not broaden the safe backing-key allowlist.' );
	profile_foundation_assert( $raw_reads_before_protected === count( $GLOBALS['profile_foundation_raw_reads'] ) && $wp_reads_before_protected === count( $GLOBALS['profile_foundation_wp_reads'] ) && $setters_before_protected === count( $GLOBALS['profile_foundation_setter_calls'] ), 'Protected/unapproved fields must invoke no raw or WordPress value getter and no setter.' );
	$GLOBALS['profile_foundation_displayed_user_id'] = 0;
	profile_foundation_assert( 'https://example.org/profile' === $adapter->read_value( 13, 1 ), 'An explicitly allowlisted wp-textbox key should read its explicit owner when no profile is displayed.' );
	$GLOBALS['profile_foundation_displayed_user_id'] = 1;
	profile_foundation_assert( 'https://example.org/profile' === $adapter->read_value( 13, 1 ), 'A matching displayed owner should allow the native user_url getter.' );
	$GLOBALS['profile_foundation_current_user'] = 3;
	$GLOBALS['profile_foundation_displayed_user_id'] = 2;
	$wp_reads_before_mismatched_url = count( $GLOBALS['profile_foundation_wp_reads'] );
	profile_foundation_error( $adapter->read_value( 13, 1 ), 'A different displayed owner must fail closed before the user_url getter.' );
	profile_foundation_assert( $wp_reads_before_mismatched_url === count( $GLOBALS['profile_foundation_wp_reads'] ) && 3 === $GLOBALS['profile_foundation_current_user'] && 2 === $GLOBALS['profile_foundation_displayed_user_id'], 'A mismatched user_url request must preserve getter count and ambient owner context.' );
	profile_foundation_assert( 'Canonical biography' === $adapter->read_value( 6, 1 ), 'Biography reads must continue to use the explicit owner despite a different displayed profile.' );
	profile_foundation_assert( 3 === $GLOBALS['profile_foundation_current_user'] && 2 === $GLOBALS['profile_foundation_displayed_user_id'], 'Explicit-owner backing reads must not impersonate or change ambient owner context.' );
	$GLOBALS['profile_foundation_current_user'] = 0;
	$GLOBALS['profile_foundation_displayed_user_id'] = 0;
	profile_foundation_error( $adapter->read_value( 9, 1 ), 'Credential WordPress keys must never be exposed.' );
	profile_foundation_error( $adapter->read_value( 0, 1 ), 'Invalid field IDs must return an explicit error.' );

	profile_foundation_assert( false === $adapter->is_applicable( $by_id[7], 2 ), "_none must mean no member type, never unrestricted." );
	profile_foundation_assert( true === $adapter->is_applicable( $by_id[10], 2 ) && false === $adapter->is_applicable( $by_id[10], 3 ), 'Raw member-type restrictions must match native owner types.' );
	profile_foundation_assert( true === $adapter->is_applicable( $by_id[1], 3 ), 'Unrestricted fields must apply to untyped owners.' );
	$untyped_restriction = $by_id[10];
	$untyped_restriction['member_types'] = [ 'null' ];
	profile_foundation_assert( true === $adapter->is_applicable( $untyped_restriction, 3 ) && false === $adapter->is_applicable( $untyped_restriction, 2 ), 'The literal null member-type token must match untyped owners only.' );


	$adapter_field = $by_id[1];
	$GLOBALS['profile_foundation_filters']['bp_xprofile_set_field_data_pre_validate'] = static function( $value, $field, $type_obj ) {
		$callback = $GLOBALS['profile_foundation_prevalidate'];
		return is_callable( $callback ) ? $callback( $value, $field, $type_obj ) : $value;
	};
	$GLOBALS['profile_foundation_prevalidate'] = static function( $value ) { return 'after'; };
	$setter_before = count( $GLOBALS['profile_foundation_setter_calls'] );
	profile_foundation_assert( 'after' === $adapter->validate_native( $adapter_field, 'before', false ), 'Native pre-validation transformations must be returned after native validation.' );
	profile_foundation_assert( $setter_before === count( $GLOBALS['profile_foundation_setter_calls'] ), 'Native validation must not invoke the setter.' );
	profile_foundation_error( $adapter->validate_native( $adapter_field, [], false ), 'Wrong native input shapes must be rejected.' );
	$choice_field = $by_id[3];
	profile_foundation_error( $adapter->validate_native( $choice_field, 'unknown', false ), 'Invalid native choices must be rejected.' );
	$GLOBALS['profile_foundation_prevalidate'] = null;
	profile_foundation_assert( '' === $adapter->validate_native( $adapter_field, '', false ), 'Optional native clears must use the native clear value without requiring a valid nonempty field.' );
	profile_foundation_error( $adapter->validate_native( $adapter_field, '', true ), 'Submitted native-required values cannot be cleared.' );
	profile_foundation_assert( true === $adapter->write_value( 1, 1, 'written', true ), 'Validated values should reach the native setter.' );
	$last_write = end( $GLOBALS['profile_foundation_setter_calls'] );
	profile_foundation_assert( true === $last_write[3], 'The explicit required flag must be passed to BuddyPress.' );

	$repository_db = new ProfileFoundationDatabase();
	$config = profile_foundation_config(
		[ 'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ] ],
		[ 'profile.name' => profile_foundation_policy( [ 'edit_contexts' => [ 'profile' ] ] ) ]
	);
	$repository = new IARF_Profile_Configuration_Store( $repository_db );
	$stored = $repository->write( $repository->read(), $config );
	profile_foundation_assert( true === $stored['ok'], 'Catalogue configuration fixture should persist.' );
	$catalogue = new IARF_Profile_Field_Catalogue( $repository, $adapter );
	$catalogue_snapshot = $catalogue->snapshot();
	profile_foundation_assert( ! is_wp_error( $catalogue_snapshot ), 'Catalogue should compose valid configuration and native definitions.' );
	profile_foundation_assert( 'Profile Name' === $catalogue_snapshot['fields']['profile.name']['name'] && 'display_name' === $catalogue_snapshot['fields']['profile.name']['semantic_role'], 'Catalogue keys and semantic roles must survive native label changes.' );
	$registration_only = $repository->read()['configuration'];
	$registration_only['registration'] = [ 'draft' => profile_foundation_registration_composition(), 'active_revision' => null, 'enabled' => false, 'history' => [] ];
	$registration_only_write = $repository->write( $repository->read(), $registration_only );
	$registration_only_catalogue = $catalogue->snapshot();
	profile_foundation_assert( true === $registration_only_write['ok'] && ! is_wp_error( $registration_only_catalogue ) && $catalogue_snapshot['configuration_revision'] !== $registration_only_catalogue['configuration_revision'] && $catalogue_snapshot['catalogue_revision'] === $registration_only_catalogue['catalogue_revision'], 'Draft and enabled changes must advance the complete configuration revision without invalidating the field catalogue.' );
	$policy_changed = $registration_only;
	$policy_changed['policies']['profile.name'] = profile_foundation_policy( [ 'edit_contexts' => [ 'profile', 'admin' ] ] );
	$policy_write = $repository->write( $repository->read(), $policy_changed );
	$policy_catalogue = $catalogue->snapshot();
	profile_foundation_assert( true === $policy_write['ok'] && ! is_wp_error( $policy_catalogue ) && $registration_only_catalogue['catalogue_revision'] !== $policy_catalogue['catalogue_revision'], 'Field policy changes must invalidate the field catalogue revision.' );
	$native_choice_rows_before_retirement = serialize( $GLOBALS['profile_foundation_choice_rows'] );
	$choice_binding = [ 'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'country' ] ];
	$choice_config = profile_foundation_config( $choice_binding, [ 'profile.country' => profile_foundation_policy() ] );
	$choice_database = new ProfileFoundationDatabase();
	$choice_repository = new IARF_Profile_Configuration_Store( $choice_database );
	$choice_repository->write( $choice_repository->read(), $choice_config );
	$choice_catalogue = new IARF_Profile_Field_Catalogue( $choice_repository, $adapter );
	$choice_without_retirement = $choice_catalogue->snapshot();
	$explicit_empty_retirement = $choice_config;
	$explicit_empty_retirement['policies']['profile.country']['retired_choices'] = [];
	$choice_repository->write( $choice_repository->read(), $explicit_empty_retirement );
	$choice_with_empty_retirement = $choice_catalogue->snapshot();
	profile_foundation_assert( ! is_wp_error( $choice_without_retirement ) && ! is_wp_error( $choice_with_empty_retirement ) && $choice_without_retirement['catalogue_revision'] === $choice_with_empty_retirement['catalogue_revision'] && [] === $choice_with_empty_retirement['fields']['profile.country']['policy']['retired_choices'], 'Absent retirement metadata and its empty default must have the same effective catalogue fingerprint.' );
	$retired_config = $choice_config;
	$retired_config['policies']['profile.country']['retired_choices'] = [ 'nl', 'pl' ];
	$choice_repository->write( $choice_repository->read(), $retired_config );
	$retired_catalogue = $choice_catalogue->snapshot();
	$reordered_retired_config = $retired_config;
	$reordered_retired_config['policies']['profile.country']['retired_choices'] = [ 'pl', 'nl' ];
	$choice_repository->write( $choice_repository->read(), $reordered_retired_config );
	$reordered_retired_catalogue = $choice_catalogue->snapshot();
	profile_foundation_assert( ! is_wp_error( $retired_catalogue ) && ! is_wp_error( $reordered_retired_catalogue ) && $retired_catalogue['catalogue_revision'] !== $choice_without_retirement['catalogue_revision'] && $retired_catalogue['catalogue_revision'] === $reordered_retired_catalogue['catalogue_revision'] && [ 'pl', 'nl' ] === $reordered_retired_catalogue['fields']['profile.country']['policy']['retired_choices'], 'The effective retired set must affect compatibility, while list order must not.' );
	profile_foundation_assert( $native_choice_rows_before_retirement === serialize( $GLOBALS['profile_foundation_choice_rows'] ) && [ 'pl', 'nl' ] === array_slice( array_column( $reordered_retired_catalogue['fields']['profile.country']['choices'], 'value' ), 0, 2 ), 'Catalogue retirement metadata must not mutate native option IDs, values, or order.' );
	$source_policy = profile_foundation_policy( [
		'choice_source' => [ 'kind' => 'catalogue', 'key' => 'test.countries' ],
		'choice_labels' => [ [ 'value' => 'pl', 'label' => 'Polska' ] ],
		'presentation' => [ 'widget' => 'select', 'width' => 'half' ],
	] );
	$source_config = profile_foundation_config( $choice_binding, [ 'profile.country' => $source_policy ] );
	$source_config['schema_version'] = 2;
	$source_database = new ProfileFoundationDatabase();
	$source_store = new IARF_Profile_Configuration_Store( $source_database );
	$source_store->write( $source_store->read(), $source_config );
	$source_catalogue_one = new IARF_Profile_Field_Catalogue( $source_store, $adapter, new IARF_Profile_Choice_Sources( [ 'test.countries' => [ 'pl' ] ] ) );
	$source_catalogue_two = new IARF_Profile_Field_Catalogue( $source_store, $adapter, new IARF_Profile_Choice_Sources( [ 'test.countries' => [ 'pl', 'nl' ] ] ) );
	$source_snapshot_one = $source_catalogue_one->snapshot();
	$source_snapshot_two = $source_catalogue_two->snapshot();
	$source_field = is_array( $source_snapshot_one ) ? $source_snapshot_one['fields']['profile.country'] : [];
	profile_foundation_assert( ! is_wp_error( $source_snapshot_one ) && ! is_wp_error( $source_snapshot_two ) && $source_snapshot_one['catalogue_revision'] !== $source_snapshot_two['catalogue_revision'], 'Resolved catalogue source contents must participate in the catalogue revision.' );
	profile_foundation_assert( [ [ 'id' => 31, 'value' => 'pl', 'label' => 'Polska', 'order' => 1, 'is_default' => true ] ] === $source_field['choices'] && [ 'widget' => 'select', 'width' => 'half' ] === $source_field['presentation'], 'The catalogue must project source values, presentation labels, and width while retaining Native IDs and metadata.' );
	$unknown_retirement_config = $choice_config;
	$unknown_retirement_config['policies']['profile.country']['retired_choices'] = [ 'mars' ];
	$unknown_retirement_db = new ProfileFoundationDatabase();
	$unknown_retirement_store = new IARF_Profile_Configuration_Store( $unknown_retirement_db );
	$unknown_retirement_store->write( $unknown_retirement_store->read(), $unknown_retirement_config );
	$unknown_retirement = ( new IARF_Profile_Field_Catalogue( $unknown_retirement_store, $adapter ) )->snapshot();
	profile_foundation_assert( ! is_wp_error( $unknown_retirement ) && ! isset( $unknown_retirement['fields']['profile.country'] )
		&& [ 'profile.country' => 'incompatible' ] === array_column( $unknown_retirement['issues'], 'reason', 'field_key' ),
		'An unknown retired choice leaves only its own field out, listed as incompatible.' );
	$nonchoice_retirement_config = profile_foundation_config(
		[ 'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ] ],
		[ 'profile.name' => profile_foundation_policy( [ 'retired_choices' => [ 'legacy' ] ] ) ]
	);
	$nonchoice_retirement_db = new ProfileFoundationDatabase();
	$nonchoice_retirement_store = new IARF_Profile_Configuration_Store( $nonchoice_retirement_db );
	$nonchoice_retirement_store->write( $nonchoice_retirement_store->read(), $nonchoice_retirement_config );
	$nonchoice_retirement = ( new IARF_Profile_Field_Catalogue( $nonchoice_retirement_store, $adapter ) )->snapshot();
	profile_foundation_assert( ! is_wp_error( $nonchoice_retirement ) && ! isset( $nonchoice_retirement['fields']['profile.name'] )
		&& [ 'profile.name' => 'incompatible' ] === array_column( $nonchoice_retirement['issues'], 'reason', 'field_key' ),
		'Retirement values on a non-choice field leave that field out, listed as incompatible.' );
	$order_config = profile_foundation_config(
		[
			'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ],
			'profile.count' => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => null ],
		],
		[
			'profile.name' => profile_foundation_policy( [ 'validation' => [ 'format' => 'native', 'max_length' => 80 ] ] ),
			'profile.count' => profile_foundation_policy( [ 'validation' => [ 'format' => 'native', 'min_number' => 0 ] ] ),
		]
	);
	$order_database = new ProfileFoundationDatabase();
	$order_repository = new IARF_Profile_Configuration_Store( $order_database );
	$order_repository->write( $order_repository->read(), $order_config );
	$order_catalogue = new IARF_Profile_Field_Catalogue( $order_repository, $adapter );
	$order_first = $order_catalogue->snapshot();
	$reordered_config = $order_config;
	$reordered_config['bindings'] = array_reverse( $reordered_config['bindings'], true );
	foreach ( $reordered_config['bindings'] as &$binding ) {
		$binding = array_reverse( $binding, true );
	}
	unset( $binding );
	$reordered_config['policies'] = array_reverse( $reordered_config['policies'], true );
	foreach ( $reordered_config['policies'] as &$policy ) {
		$policy = array_reverse( $policy, true );
		$policy['validation'] = array_reverse( $policy['validation'], true );
	}
	unset( $policy );
	$order_repository->write( $order_repository->read(), $reordered_config );
	$order_second = $order_catalogue->snapshot();
	profile_foundation_assert( ! is_wp_error( $order_first ) && ! is_wp_error( $order_second ) && $order_first['configuration_revision'] !== $order_second['configuration_revision'] && $order_first['catalogue_revision'] === $order_second['catalogue_revision'], 'Associative configuration key order must not change the deterministic catalogue fingerprint.' );
	$GLOBALS['profile_foundation_fields'][1]->name = 'Renamed without rebinding';
	$renamed = $catalogue->snapshot();
	profile_foundation_assert( ! is_wp_error( $renamed ) && 'profile.name' === $renamed['fields']['profile.name']['field_key'] && 'display_name' === $renamed['fields']['profile.name']['semantic_role'], 'Renaming native labels must not change persistent keys or semantic roles.' );
	profile_foundation_assert( true === $catalogue->allows_edit( $renamed['fields']['profile.name'], 'profile', 2 ), 'Enabled applicable fields should allow the configured context.' );
	profile_foundation_assert( false === $catalogue->allows_edit( $renamed['fields']['profile.name'], 'registration', 2 ), 'Fields must not edit outside their configured contexts.' );
	profile_foundation_assert( false === $catalogue->allows_edit( $renamed['fields']['buddypress.8'], 'admin', 2 ), 'Unknown types must remain read-only in every context.' );
	profile_foundation_assert( null === $renamed['fields']['buddypress.8']['semantic_role'] && [ 'profile', 'admin' ] === $renamed['fields']['buddypress.8']['policy']['edit_contexts'], 'Unbound definitions should use local read keys and explicit defaults.' );
	profile_foundation_assert( true === $renamed['fields']['profile.name']['policy']['enabled'] && false === $renamed['fields']['profile.name']['policy']['archived'], 'Omitted policy values must receive documented defaults.' );

	$missing_db = new ProfileFoundationDatabase();
	$missing_store = new IARF_Profile_Configuration_Store( $missing_db );
	$missing_config = profile_foundation_config( [ 'profile.missing' => [ 'provider' => 'buddypress', 'field_id' => 999, 'semantic_role' => null ] ] );
	$missing_store->write( $missing_store->read(), $missing_config );
	$missing = ( new IARF_Profile_Field_Catalogue( $missing_store, $adapter ) )->snapshot();
	profile_foundation_assert( ! is_wp_error( $missing ) && ! isset( $missing['fields']['profile.missing'] )
		&& [ 'profile.missing' => 'missing' ] === array_column( $missing['issues'], 'reason', 'field_key' ),
		'A missing binding is listed as missing and left out, without failing the catalogue.' );

	$incompatible_db = new ProfileFoundationDatabase();
	$incompatible_store = new IARF_Profile_Configuration_Store( $incompatible_db );
	$incompatible_config = profile_foundation_config(
		[ 'profile.number' => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => 'number_value' ] ],
		[ 'profile.number' => profile_foundation_policy( [ 'validation' => [ 'format' => 'native', 'min_length' => 2 ] ] ) ]
	);
	$incompatible_store->write( $incompatible_store->read(), $incompatible_config );
	$incompatible = ( new IARF_Profile_Field_Catalogue( $incompatible_store, $adapter ) )->snapshot();
	profile_foundation_assert( ! is_wp_error( $incompatible ) && ! isset( $incompatible['fields']['profile.number'] )
		&& [ 'profile.number' => 'incompatible' ] === array_column( $incompatible['issues'], 'reason', 'field_key' ),
		'Constraints that do not fit the native field leave it out, listed as incompatible.' );

	$signature_before_rename = $renamed['native_signature'];
	$GLOBALS['profile_foundation_fields'][1]->can_delete = '0';
	$management_changed = $catalogue->snapshot();
	profile_foundation_assert( ! is_wp_error( $management_changed ) && $signature_before_rename !== $management_changed['native_signature'] && $policy_catalogue['catalogue_revision'] !== $management_changed['catalogue_revision'], 'Unexposed native management flags must invalidate both native and catalogue signatures.' );

	return [ 'adapter' => $adapter, 'definitions' => $by_id, 'catalogue' => $catalogue_snapshot['fields'] ];
}

function profile_foundation_test_definition_context_independence(): void {
	profile_foundation_setup_native();
	$expected_hidden = [ 9 => 7, 10 => 10 ];
	foreach ( $expected_hidden as $displayed_id => $hidden_field_id ) {
		$GLOBALS['profile_foundation_displayed_user_id'] = $displayed_id;
		$legacy_groups = bp_xprofile_get_groups(
			[
				'user_id' => 0,
				'member_type' => false,
				'fetch_fields' => true,
				'fetch_field_data' => false,
				'fetch_visibility_level' => false,
				'hide_empty_groups' => false,
				'hide_empty_fields' => false,
			]
		);
		$legacy_ids = [];
		foreach ( $legacy_groups as $group ) {
			foreach ( $group->fields as $field ) {
				$legacy_ids[] = (int) $field->id;
			}
		}
		profile_foundation_assert( ! in_array( $hidden_field_id, $legacy_ids, true ), 'The legacy user-zero field expansion must model ambient displayed-member filtering.' );
	}
	profile_foundation_assert( 2 === count( $GLOBALS['profile_foundation_hidden_calls'] ), 'The legacy fixture must exercise the ambient hidden-field helper for both displayed members.' );

	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$adapter = new IARF_BuddyPress_Field_Adapter( $database );
	$GLOBALS['profile_foundation_current_user'] = 9;
	$GLOBALS['userdata'] = (object) [ 'ID' => 9 ];
	$actor = $GLOBALS['profile_foundation_current_user'];
	$user_data = $GLOBALS['userdata'];
	$expected = null;
	foreach ( [ 0, 9, 10 ] as $displayed_id ) {
		$GLOBALS['profile_foundation_displayed_user_id'] = $displayed_id;
		$GLOBALS['profile_foundation_hidden_calls'] = [];
		$GLOBALS['profile_foundation_userdata_reads'] = 0;
		$GLOBALS['profile_foundation_native_userdata_default_reads'] = 0;
		$GLOBALS['profile_foundation_current_user_reads'] = 0;
		$GLOBALS['profile_foundation_user_meta_reads'] = 0;
		$GLOBALS['profile_foundation_relationship_reads'] = 0;
		$GLOBALS['profile_foundation_raw_reads'] = [];
		$GLOBALS['profile_foundation_wp_reads'] = [];
		$result = $adapter->read_definitions();
		profile_foundation_assert( ! is_wp_error( $result ) && 114 === count( $result['fields'] ), 'Unscoped root enumeration must include every native definition.' );
		if ( null === $expected ) {
			$expected = $result;
		} else {
			profile_foundation_assert( $expected === $result, 'Full definitions and their signature must be identical for displayed members zero, nine, and ten.' );
		}
		$by_id = [];
		foreach ( $result['fields'] as $definition ) {
			$by_id[ $definition['source']['field_id'] ] = $definition;
		}
		profile_foundation_assert( [ '_none' ] === $by_id[7]['member_types'] && 'adminsonly' === $by_id[7]['visibility']['default_visibility'] && [ 'staff' ] === $by_id[10]['member_types'], 'Private, restricted, and _none definitions must remain present in the unscoped catalogue.' );
		profile_foundation_assert( [] === $GLOBALS['profile_foundation_hidden_calls'] && 0 === $GLOBALS['profile_foundation_userdata_reads'] && 0 === $GLOBALS['profile_foundation_current_user_reads'] && 0 === $GLOBALS['profile_foundation_user_meta_reads'] && 0 === $GLOBALS['profile_foundation_relationship_reads'] && [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_wp_reads'], 'Definition reads must not invoke hidden, user, value, or relationship getters.' );
		profile_foundation_assert( 114 === $GLOBALS['profile_foundation_native_userdata_default_reads'], 'Native xProfile field construction may resolve its null-user default from userdata but must not load profile data.' );
		profile_foundation_assert( $displayed_id === $GLOBALS['profile_foundation_displayed_user_id'] && $actor === $GLOBALS['profile_foundation_current_user'] && $user_data === $GLOBALS['userdata'], 'Definition reads must leave ambient member and actor context unchanged.' );
	}
}

function profile_foundation_test_definition_query_bounds_and_order(): void {
	$query_totals = [];
	foreach ( [ 10, 40, 100 ] as $field_count ) {
		profile_foundation_setup_native();
		$GLOBALS['profile_foundation_root_field_rows'] = array_slice( $GLOBALS['profile_foundation_root_field_rows'], 0, $field_count );
		$database = new ProfileFoundationDatabase();
		$GLOBALS['profile_foundation_native_database'] = $database;
		$adapter = new IARF_BuddyPress_Field_Adapter( $database );
		$definitions = $adapter->read_definitions();
		profile_foundation_assert( ! is_wp_error( $definitions ) && $field_count === count( $definitions['fields'] ), 'Cold representative definition sets must enumerate all selected roots.' );
		profile_foundation_assert( 1 === $database->root_field_query_count && [ 1 ] === $database->root_field_batch_sizes && 1 === $database->field_meta_query_count && 1 === $database->choice_query_count, 'Definition query counts must stay flat for ten, forty, and one hundred fields.' );
		$query_totals[] = $database->root_field_query_count + $database->field_meta_query_count + $database->choice_query_count;
	}
	profile_foundation_assert( [ 3, 3, 3 ] === $query_totals, 'Definition query growth must remain flat below the documented batch limits.' );

	profile_foundation_setup_native();
	$native_fields = $GLOBALS['profile_foundation_fields'];
	$rows_by_id = [];
	foreach ( $GLOBALS['profile_foundation_root_field_rows'] as $row ) {
		$rows_by_id[ (int) $row->id ] = $row;
	}
	foreach ( [ 1, 2 ] as $field_id ) {
		$native_fields[ $field_id ]->group_id = 20;
		$rows_by_id[ $field_id ]->group_id = '20';
	}
	foreach ( [ 3, 4 ] as $field_id ) {
		$native_fields[ $field_id ]->group_id = 10;
		$rows_by_id[ $field_id ]->group_id = '10';
	}
	$GLOBALS['profile_foundation_fields'] = $native_fields;
	$GLOBALS['profile_foundation_root_field_rows'] = [ $rows_by_id[1], $rows_by_id[2], $rows_by_id[3], $rows_by_id[4] ];
	$GLOBALS['profile_foundation_groups'] = [
		(object) [ 'id' => 20, 'name' => 'First native group', 'group_order' => 0, 'fields' => [ $native_fields[1], $native_fields[2] ] ],
		(object) [ 'id' => 10, 'name' => 'Second native group', 'group_order' => 1, 'fields' => [ $native_fields[3], $native_fields[4] ] ],
	];
	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$ordered = ( new IARF_BuddyPress_Field_Adapter( $database ) )->read_definitions();
	profile_foundation_assert( ! is_wp_error( $ordered ) && [ 1, 2, 3, 4 ] === array_column( array_column( $ordered['fields'], 'source' ), 'field_id' ) && [ 20, 20, 10, 10 ] === array_column( array_column( $ordered['fields'], 'group' ), 'id' ), 'Native group order and field order must survive the SQL group-ID ordering.' );

	profile_foundation_setup_native();
	$fields = [];
	$groups = [];
	$root_rows = [];
	for ( $index = 1; $index <= 501; $index++ ) {
		$field_id = 1000 + $index;
		$group_id = 2000 + $index;
		$type_object = new ProfileFoundationNativeType( 'textbox' );
		$field = new ProfileFoundationNativeField( $field_id, 'textbox', $type_object, 'Batch field ' . $field_id, 0 );
		$field->group_id = $group_id;
		$fields[ $field_id ] = $field;
		$groups[] = (object) [ 'id' => $group_id, 'name' => 'Batch group ' . $group_id, 'group_order' => $index - 1, 'fields' => [ $field ] ];
		$root_rows[] = (object) [
			'id' => (string) $field_id,
			'group_id' => (string) $group_id,
			'parent_id' => '0',
			'type' => 'textbox',
			'name' => $field->name,
			'description' => $field->description,
			'is_required' => '0',
			'order_by' => 'asc',
			'field_order' => '0',
			'option_order' => '0',
			'can_delete' => '1',
			'is_default_option' => '0',
		];
	}
	$GLOBALS['profile_foundation_fields'] = $fields;
	$GLOBALS['profile_foundation_root_field_rows'] = $root_rows;
	$GLOBALS['profile_foundation_groups'] = $groups;
	$GLOBALS['profile_foundation_types'] = [ 'textbox' => true ];
	$GLOBALS['profile_foundation_field_meta_rows'] = [];
	$GLOBALS['profile_foundation_object_cache'] = [ 'xprofile_field_meta' => [], 'bp_xprofile_fields' => [] ];
	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$batched = ( new IARF_BuddyPress_Field_Adapter( $database ) )->read_definitions();
	profile_foundation_assert( ! is_wp_error( $batched ) && 501 === count( $batched['fields'] ) && [ 500, 1 ] === $database->root_field_batch_sizes && [ 500, 1 ] === $database->field_meta_batch_sizes, 'Root and metadata queries must split only at the documented five-hundred-ID boundary.' );
	profile_foundation_assert( 2 === $database->root_field_query_count && 2 === $database->field_meta_query_count && 0 === $database->choice_query_count, 'Five hundred one groups and fields must use two root and metadata batches with no choice query.' );
}

function profile_foundation_test_definition_fail_closed(): void {
	foreach ( [ 'query_failure', 'null', 'malformed', 'nonroot', 'wronggroup', 'duplicate' ] as $failure_mode ) {
		profile_foundation_setup_native();
		$database = new ProfileFoundationDatabase();
		$GLOBALS['profile_foundation_native_database'] = $database;
		if ( 'query_failure' === $failure_mode ) {
			$database->root_field_query_failure = true;
		} else {
			$database->root_field_query_malformed = $failure_mode;
		}
		$adapter = new IARF_BuddyPress_Field_Adapter( $database );
		$result = $adapter->read_definitions();
		profile_foundation_error( $result, 'Root SQL failures and malformed, nonroot, wrong-group, or duplicate rows must fail closed.' );
		profile_foundation_assert( 503 === $result->get_error_data()['status'] && 0 === count( $GLOBALS['profile_foundation_native_field_calls'] ) && 0 === $GLOBALS['profile_foundation_native_field_fallbacks'] && 0 === $database->field_meta_query_count && 0 === $database->choice_query_count, 'Failed root enumeration must stop before metadata, field objects, choices, or a fallback query.' );
	}

	profile_foundation_setup_native();
	$GLOBALS['profile_foundation_root_field_rows'] = [];
	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$empty = ( new IARF_BuddyPress_Field_Adapter( $database ) )->read_definitions();
	profile_foundation_assert( ! is_wp_error( $empty ) && [] === $empty['fields'] && 64 === strlen( $empty['native_signature'] ), 'An empty root query is a valid empty catalogue.' );

	foreach ( [ 'malformed', 'wrong_id', 'wrong_group', 'nonroot', 'stale_value' ] as $cache_failure ) {
		profile_foundation_setup_native();
		$stale = clone $GLOBALS['profile_foundation_root_field_rows'][0];
		switch ( $cache_failure ) {
			case 'malformed':
				unset( $stale->type );
				break;
			case 'wrong_id':
				$stale->id = '2';
				break;
			case 'wrong_group':
				$stale->group_id = '2';
				break;
			case 'nonroot':
				$stale->parent_id = '1';
				break;
			case 'stale_value':
				$stale->name = 'Stale cached name';
				break;
		}
		$GLOBALS['profile_foundation_object_cache']['bp_xprofile_fields'][1] = $stale;
		$database = new ProfileFoundationDatabase();
		$GLOBALS['profile_foundation_native_database'] = $database;
		$cached = ( new IARF_BuddyPress_Field_Adapter( $database ) )->read_definitions();
		profile_foundation_error( $cached, 'Malformed, stale, mismatched-ID/group, or nonroot native cache rows must be rejected.' );
		profile_foundation_assert( 0 === count( $GLOBALS['profile_foundation_native_field_calls'] ) && 0 === $database->field_meta_query_count, 'Malformed field cache entries must fail before metadata priming or native field construction.' );
	}
}

function profile_foundation_test_meta_cache_fail_closed(): void {
	foreach ( [ 'query_failure', 'malformed_row' ] as $failure_mode ) {
		profile_foundation_setup_native();
		$database = new ProfileFoundationDatabase();
		$GLOBALS['profile_foundation_native_database'] = $database;
		if ( 'query_failure' === $failure_mode ) {
			$database->field_meta_query_failure = true;
		} else {
			$database->field_meta_query_malformed = true;
		}
		$adapter = new IARF_BuddyPress_Field_Adapter( $database );
		profile_foundation_error( $adapter->read_definitions(), 'Failed or malformed metadata batches must make definitions unavailable.' );
		profile_foundation_assert( 1 === $database->field_meta_query_count && 0 === $GLOBALS['profile_foundation_field_meta_fallback_queries'], 'Failed metadata batches must stop before per-field native metadata reads.' );
		profile_foundation_assert( 1 === count( $GLOBALS['profile_foundation_meta_events'] ) && 'prime' === $GLOBALS['profile_foundation_meta_events'][0][0], 'Metadata batch failures must occur before native field metadata getters.' );
	}

	profile_foundation_setup_native();
	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$GLOBALS['profile_foundation_native_meta_error'] = 'synthetic native metadata prime failure';
	$adapter = new IARF_BuddyPress_Field_Adapter( $database );
	profile_foundation_error( $adapter->read_definitions(), 'A native metadata prime database error must fail closed.' );
	profile_foundation_assert( 0 === $database->field_meta_query_count && 0 === $GLOBALS['profile_foundation_field_meta_fallback_queries'], 'A failed native metadata prime must not proceed to another query or per-field getters.' );
}

function profile_foundation_values_reset(): void {
	$GLOBALS['profile_foundation_values'][4][1] = serialize( [ 'reading', 'music' ] );
}

function profile_foundation_test_validator( array $fixture ): void {
	$adapter = $fixture['adapter'];
	$definitions = $fixture['definitions'];
	$fields = [];
	foreach ( [ 1, 2, 3, 4, 5, 6, 7, 8, 10, 12 ] as $id ) {
		$field = $definitions[ $id ];
		$field['policy'] = profile_foundation_policy();
		$fields[ 'field.' . $id ] = $field;
	}
	$fields['field.5']['native_required'] = true;
	$fields['field.12']['policy'] = profile_foundation_policy();
	$fields['field.3']['policy'] = profile_foundation_policy( [ 'edit_contexts' => [ 'profile' ], 'validation' => [ 'format' => 'native' ] ] );
	$fields['field.1']['policy'] = profile_foundation_policy( [ 'validation' => [ 'format' => 'native', 'max_length' => 12 ] ] );
	$fields['field.10']['policy'] = profile_foundation_policy( [ 'edit_contexts' => [ 'admin' ] ] );
	$validator = new IARF_Profile_Value_Validator( $adapter );
	$GLOBALS['profile_foundation_prevalidate'] = null;
	$setter_before = count( $GLOBALS['profile_foundation_setter_calls'] );
	$valid = $validator->validate_values(
		$fields,
		[ 'field.1' => '  person  ', 'field.5' => 0, 'field.4' => [ 'reading', 'reading', 'music' ], 'field.2' => '2024-02-29', 'field.3' => 'pl' ],
		'profile'
	);
	profile_foundation_assert( ! is_wp_error( $valid ), 'Valid mixed values should produce a normalized patch.' );
	profile_foundation_assert( 'person' === $valid['field.1'] && '0' === $valid['field.5'], 'Text must trim and numeric zero must normalize to a native string.' );
	profile_foundation_assert( [ 'reading', 'music' ] === $valid['field.4'], 'Multi-choice duplicates must be removed while preserving order.' );
	profile_foundation_assert( '2024-02-29 00:00:00' === $valid['field.2'], 'Valid dates must normalize to native midnight.' );
	profile_foundation_assert( $setter_before === count( $GLOBALS['profile_foundation_setter_calls'] ), 'The value validator must perform no writes.' );
	$source_text_policy = profile_foundation_policy( [
		'edit_contexts' => [ 'registration', 'profile', 'admin' ],
		'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'current', 'label' => 'Current option' ] ] ],
	] );
	$source_text_field = ( new IARF_Profile_Choice_Policy() )->apply( $fields['field.1'], $source_text_policy, new IARF_Profile_Choice_Sources() );
	profile_foundation_assert( ! is_wp_error( $source_text_field ), 'Source-aware numeric-text validation uses a well-formed projected text field.' );
	$historical_numeric = '001.2300';
	$source_text_fields = [ 'field.1' => $source_text_field ];
	$unchanged_source_value = $validator->validate_values( $source_text_fields, [ 'field.1' => $historical_numeric ], 'profile', [], [ 'field.1' => $historical_numeric ] );
	$registration_source_value = $validator->validate_values( $source_text_fields, [ 'field.1' => $historical_numeric ], 'registration' );
	profile_foundation_assert( ! is_wp_error( $unchanged_source_value ) && $historical_numeric === $unchanged_source_value['field.1'] && is_wp_error( $registration_source_value ), 'An unchanged witnessed historical numeric string is preserved for profile edits but remains disallowed for registration.' );

	$clears = $validator->validate_values( $fields, [ 'field.1' => null, 'field.4' => null, 'field.2' => null ], 'profile' );
	profile_foundation_assert( ! is_wp_error( $clears ) && '' === $clears['field.1'] && [] === $clears['field.4'] && '' === $clears['field.2'], 'Optional nulls must normalize to empty values by kind.' );
	$required_clear = $validator->validate_values( $fields, [ 'field.5' => null ], 'profile' );
	profile_foundation_assert( is_wp_error( $required_clear ) && 'This field is required.' === $required_clear->get_error_data()['errors']['field.5'], 'A submitted native-required field cannot be cleared.' );
	$optional_date = $fields;
	$optional_date['field.2']['native_required'] = false;
	$date_clear = $validator->validate_values( $optional_date, [ 'field.2' => '' ], 'profile' );
	profile_foundation_assert( ! is_wp_error( $date_clear ) && '' === $date_clear['field.2'], 'An optional date empty string must normalize as an explicit clear.' );
	$required_date = $fields;
	$required_date['field.2']['native_required'] = true;
	$required_date_clear = $validator->validate_values( $required_date, [ 'field.2' => '' ], 'profile' );
	profile_foundation_assert( is_wp_error( $required_date_clear ) && 'This field is required.' === $required_date_clear->get_error_data()['errors']['field.2'], 'A required date empty string must fail requiredness rather than date parsing.' );
	$required_omitted = $validator->validate_values( $fields, [], 'profile', [ 'field.1' ] );
	profile_foundation_assert( is_wp_error( $required_omitted ) && 'This field is required.' === $required_omitted->get_error_data()['errors']['field.1'], 'Explicit required keys must fail when omitted.' );

	$invalid_inputs = [
		[ 'field.1' => true ],
		[ 'field.5' => INF ],
		[ 'field.5' => '1e999' ],
		[ 'field.4' => 'reading' ],
		[ 'field.4' => [ 'reading' => 'music' ] ],
		[ 'field.4' => [ 'not-configured' ] ],
		[ 'field.3' => 'not-configured' ],
		[ 'field.2' => '2024-02-30' ],
		[ 'field.2' => '2024-02-29T00:00:00Z' ],
		[ 'unknown.field' => 'x' ],
	];
	foreach ( $invalid_inputs as $input ) {
		profile_foundation_assert( is_wp_error( $validator->validate_values( $fields, $input, 'profile' ) ), 'Invalid shapes, values, choices, dates, and keys must be rejected.' );
	}
	$date_error = $validator->validate_values( $fields, [ 'field.2' => '2024-02-30' ], 'profile' );
	profile_foundation_assert( 'Enter a valid calendar date.' === $date_error->get_error_data()['errors']['field.2'], 'Impossible dates should use the selected calendar error.' );
	$choice_error = $validator->validate_values( $fields, [ 'field.3' => 'mars' ], 'profile' );
	profile_foundation_assert( 'Choose a configured option.' === $choice_error->get_error_data()['errors']['field.3'], 'Invalid choices should use the selected option error.' );
	$not_editable = $validator->validate_values( $fields, [ 'field.10' => '123' ], 'profile' );
	profile_foundation_assert( 'This field is unavailable.' === $not_editable->get_error_data()['errors']['field.10'], 'Fields outside the configured context must be unavailable.' );
	$unsupported = $validator->validate_values( $fields, [ 'field.8' => 'legacy' ], 'profile' );
	profile_foundation_assert( 'This field type is not supported for editing.' === $unsupported->get_error_data()['errors']['field.8'], 'Unknown native types must be read-only.' );

	$fields['field.1']['policy'] = profile_foundation_policy( [ 'validation' => [ 'format' => 'email' ] ] );
	$bad_email = $validator->validate_values( $fields, [ 'field.1' => 'not an email' ], 'profile' );
	profile_foundation_assert( 'Enter a valid email address.' === $bad_email->get_error_data()['errors']['field.1'], 'Email policy should use WordPress email validation.' );
	$email = $validator->validate_values( $fields, [ 'field.1' => 'person@example.org' ], 'profile' );
	profile_foundation_assert( ! is_wp_error( $email ), 'A valid email should pass the format policy.' );
	$fields['field.1']['policy'] = profile_foundation_policy( [ 'validation' => [ 'format' => 'url' ] ] );
	profile_foundation_assert( ! is_wp_error( $validator->validate_values( $fields, [ 'field.1' => 'https://example.org/path' ], 'profile' ) ), 'Absolute HTTP URLs should pass without network access.' );
	profile_foundation_assert( is_wp_error( $validator->validate_values( $fields, [ 'field.1' => 'ftp://example.org/file' ], 'profile' ) ), 'Non-HTTP URL schemes must fail.' );
	profile_foundation_assert( is_wp_error( $validator->validate_values( $fields, [ 'field.12' => 'ftp://example.org/file' ], 'profile' ) ), 'A URL-kind field must reject non-HTTP schemes even with native policy.' );
	$GLOBALS['profile_foundation_prevalidate'] = static function( $value ) { return 'ftp://example.org/filtered'; };
	$filtered_url = $validator->validate_values( $fields, [ 'field.12' => 'https://example.org/input' ], 'profile' );
	profile_foundation_assert( is_wp_error( $filtered_url ) && 'Enter a valid value for this field.' === $filtered_url->get_error_data()['errors']['field.12'], 'A native filter must not turn a URL-kind value into a non-HTTP URL.' );
	$GLOBALS['profile_foundation_prevalidate'] = null;

	$fields['field.1']['policy'] = profile_foundation_policy( [ 'validation' => [ 'format' => 'native', 'max_length' => 3 ] ] );
	$GLOBALS['profile_foundation_prevalidate'] = static function( $value ) { return 'filtered beyond limit'; };
	$filtered_constraint = $validator->validate_values( $fields, [ 'field.1' => 'a' ], 'profile' );
	profile_foundation_assert( is_wp_error( $filtered_constraint ) && 'This value does not meet the field constraints.' === $filtered_constraint->get_error_data()['errors']['field.1'], 'Constraints must be reapplied to native-filtered output.' );
	$GLOBALS['profile_foundation_prevalidate'] = static function( $value ) { return 'ok'; };
	$transformed = $validator->validate_values( $fields, [ 'field.1' => 'a' ], 'profile' );
	profile_foundation_assert( ! is_wp_error( $transformed ) && 'ok' === $transformed['field.1'], 'A valid native filter transformation should be returned as canonical output.' );
	$GLOBALS['profile_foundation_prevalidate'] = static function( $value ) { return 'not-configured'; };
	$filtered_choice = $validator->validate_values( $fields, [ 'field.3' => 'pl' ], 'profile' );
	profile_foundation_assert( is_wp_error( $filtered_choice ) && 'Choose a configured option.' === $filtered_choice->get_error_data()['errors']['field.3'], 'Filtered choice values must remain strictly configured.' );
	$GLOBALS['profile_foundation_prevalidate'] = null;
	$retirement_fields = $fields;
	$retirement_fields['field.3']['policy'] = profile_foundation_policy( [ 'retired_choices' => [ 'pl' ] ] );
	$retirement_fields['field.4']['policy'] = profile_foundation_policy( [ 'retired_choices' => [ 'music' ] ] );
	$single_retained = $validator->validate_values( $retirement_fields, [ 'field.3' => 'pl' ], 'profile', [], [ 'field.3' => 'pl' ] );
	profile_foundation_assert( ! is_wp_error( $single_retained ) && 'pl' === $single_retained['field.3'], 'Profile patches may retain a retired single choice already selected on the trusted current record.' );
	$single_added = $validator->validate_values( $retirement_fields, [ 'field.3' => 'pl' ], 'profile', [], [ 'field.3' => 'nl' ] );
	profile_foundation_assert( is_wp_error( $single_added ) && 'Choose a configured option.' === $single_added->get_error_data()['errors']['field.3'], 'A profile patch cannot add a retired single choice absent from the trusted current selection.' );
	$single_without_current = $validator->validate_values( $retirement_fields, [ 'field.3' => 'pl' ], 'profile' );
	profile_foundation_assert( is_wp_error( $single_without_current ) && 'Choose a configured option.' === $single_without_current->get_error_data()['errors']['field.3'], 'Retired selections must fail closed when trusted current values are absent.' );
	$registration_retirement_fields = $retirement_fields;
	$registration_retirement_fields['field.3']['policy'] = profile_foundation_policy( [ 'edit_contexts' => [ 'registration', 'profile', 'admin' ], 'retired_choices' => [ 'pl' ] ] );
	$forged_registration_choice = $validator->validate_values( $registration_retirement_fields, [ 'field.3' => 'pl' ], 'registration', [], [ 'field.3' => 'pl' ] );
	profile_foundation_assert( is_wp_error( $forged_registration_choice ) && 'Choose a configured option.' === $forged_registration_choice->get_error_data()['errors']['field.3'], 'Registration must reject forged retired values even when the trusted current map contains them.' );
	$admin_retirement_fields = $retirement_fields;
	$admin_retirement_fields['field.3']['policy'] = profile_foundation_policy( [ 'edit_contexts' => [ 'admin' ], 'retired_choices' => [ 'pl' ] ] );
	$admin_retained = $validator->validate_values( $admin_retirement_fields, [ 'field.3' => 'pl' ], 'admin', [], [ 'field.3' => 'pl' ] );
	$admin_retirement_fields['field.4']['policy'] = profile_foundation_policy( [ 'edit_contexts' => [ 'admin' ], 'retired_choices' => [ 'music' ] ] );
	$admin_multi_retained = $validator->validate_values( $admin_retirement_fields, [ 'field.4' => [ 'music' ] ], 'admin', [], [ 'field.4' => [ 'music' ] ] );
	profile_foundation_assert( ! is_wp_error( $admin_retained ) && 'pl' === $admin_retained['field.3'] && ! is_wp_error( $admin_multi_retained ) && [ 'music' ] === $admin_multi_retained['field.4'], 'Admin patches may retain retired single and multiple choices already selected on the trusted current record.' );
	$multi_retained = $validator->validate_values( $retirement_fields, [ 'field.4' => [ 'reading', 'music' ] ], 'profile', [], [ 'field.4' => [ 'reading', 'music' ] ] );
	profile_foundation_assert( ! is_wp_error( $multi_retained ) && [ 'reading', 'music' ] === $multi_retained['field.4'], 'Profile patches may retain a retired multiple choice already selected on the trusted current record.' );
	$multi_removed = $validator->validate_values( $retirement_fields, [ 'field.4' => [ 'reading' ] ], 'profile', [], [ 'field.4' => [ 'reading', 'music' ] ] );
	profile_foundation_assert( ! is_wp_error( $multi_removed ) && [ 'reading' ] === $multi_removed['field.4'], 'A retired multiple choice may be removed while current active choices remain.' );
	$multi_added = $validator->validate_values( $retirement_fields, [ 'field.4' => [ 'music' ] ], 'profile', [], [ 'field.4' => [ 'reading' ] ] );
	profile_foundation_assert( is_wp_error( $multi_added ) && 'Choose a configured option.' === $multi_added->get_error_data()['errors']['field.4'], 'A multiple-choice patch cannot add a retired value absent from the trusted current selection.' );
	$bad_current_single = $validator->validate_values( $retirement_fields, [ 'field.3' => 'pl' ], 'profile', [], [ 'field.3' => [ 'pl' ] ] );
	$bad_current_multi = $validator->validate_values( $retirement_fields, [ 'field.4' => [ 'music' ] ], 'profile', [], [ 'field.4' => 'music' ] );
	profile_foundation_assert( is_wp_error( $bad_current_single ) && is_wp_error( $bad_current_multi ), 'Malformed trusted single and multiple current selections must fail closed.' );
	$unknown_current_multi = $validator->validate_values( $retirement_fields, [ 'field.4' => [ 'music' ] ], 'profile', [], [ 'field.4' => [ 'music', 'not-native' ] ] );
	profile_foundation_assert( is_wp_error( $unknown_current_multi ), 'Unknown current native selections must not authorize a retired value.' );
	$malformed_retired_fields = $retirement_fields;
	$malformed_retired_fields['field.3']['policy']['retired_choices'] = [ 'pl', 'pl' ];
	$unknown_retired_fields = $retirement_fields;
	$unknown_retired_fields['field.3']['policy']['retired_choices'] = [ 'mars' ];
	$nonchoice_retired_fields = $retirement_fields;
	$nonchoice_retired_fields['field.1']['policy']['retired_choices'] = [ 'legacy' ];
	profile_foundation_assert( is_wp_error( $validator->validate_values( $malformed_retired_fields, [ 'field.3' => 'nl' ], 'profile' ) ) && is_wp_error( $validator->validate_values( $unknown_retired_fields, [ 'field.3' => 'nl' ], 'profile' ) ) && is_wp_error( $validator->validate_values( $nonchoice_retired_fields, [ 'field.1' => 'name' ], 'profile' ) ), 'Malformed, unknown, and nonchoice retirement metadata must be rejected where consumed.' );
	$multi_error_collection = $validator->validate_values( $retirement_fields, [ 'field.3' => 'pl', 'field.4' => [ 'not-native' ] ], 'profile' );
	profile_foundation_assert( is_wp_error( $multi_error_collection ) && isset( $multi_error_collection->get_error_data()['errors']['field.3'], $multi_error_collection->get_error_data()['errors']['field.4'] ), 'Retirement and native choice errors must be collected for the complete patch.' );

	$invalid_policy = $fields['field.5'];
	$invalid_policy['policy']['validation']['min_length'] = 1;
	$bad_policy_values = $fields;
	$bad_policy_values['field.5'] = $invalid_policy;
	profile_foundation_assert( is_wp_error( $validator->validate_values( $bad_policy_values, [ 'field.5' => 1 ], 'profile' ) ), 'Incompatible field constraints must be rejected at validation time.' );
}

function profile_foundation_test_biography_visibility(): void {
	profile_foundation_setup_native();
	$GLOBALS['profile_foundation_field_meta_rows'] = [
		(object) [ 'object_id' => 6, 'meta_key' => 'default_visibility', 'meta_value' => 'friends' ],
		(object) [ 'object_id' => 6, 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed' ],
		(object) [ 'object_id' => 13, 'meta_key' => 'default_visibility', 'meta_value' => 'loggedin' ],
		(object) [ 'object_id' => 13, 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed' ],
		(object) [ 'object_id' => 7, 'meta_key' => 'member_type', 'meta_value' => '_none' ],
		(object) [ 'object_id' => 10, 'meta_key' => 'member_type', 'meta_value' => 'staff' ],
	];
	$GLOBALS['profile_foundation_fields'][13]->capabilities['allow_custom_visibility'] = false;
	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$adapter = new IARF_BuddyPress_Field_Adapter( $database );
	$definitions = $adapter->read_definitions();
	profile_foundation_assert( is_array( $definitions ), 'Biography visibility definitions should be readable.' );
	$by_id = [];
	foreach ( $definitions['fields'] as $definition ) $by_id[ $definition['source']['field_id'] ] = $definition;
	profile_foundation_assert( [ 'default_visibility' => 'friends', 'allow_custom_visibility' => 'allowed' ] === $by_id[6]['visibility'], 'The adapter must read a biography from its stored visibility meta.' );
	profile_foundation_assert( [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] === $by_id[13]['visibility'], 'The adapter must keep a wp-textbox public and fixed whatever meta is stored.' );

	profile_foundation_setup_native();
	$GLOBALS['profile_foundation_field_meta_rows'] = [
		(object) [ 'object_id' => 6, 'meta_key' => 'default_visibility', 'meta_value' => 'mystery' ],
		(object) [ 'object_id' => 6, 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'sometimes' ],
		(object) [ 'object_id' => 7, 'meta_key' => 'member_type', 'meta_value' => '_none' ],
		(object) [ 'object_id' => 10, 'meta_key' => 'member_type', 'meta_value' => 'staff' ],
	];
	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$adapter = new IARF_BuddyPress_Field_Adapter( $database );
	$definitions = $adapter->read_definitions();
	profile_foundation_assert( is_array( $definitions ), 'Biography fallback definitions should be readable.' );
	$by_id = [];
	foreach ( $definitions['fields'] as $definition ) $by_id[ $definition['source']['field_id'] ] = $definition;
	profile_foundation_assert( [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] === $by_id[6]['visibility'], 'The adapter must fall back from bad biography visibility meta.' );
}
/* A bound field that is gone, or whose policy no longer fits its BuddyPress type,
 * is left out of the catalogue and listed in issues. The rest keeps working. */
function profile_foundation_test_unbound_fields_degrade( array $fixture ): void {
	$catalogue = new IARF_Profile_Field_Catalogue( new IARF_Profile_Configuration_Store( null ), $fixture['adapter'] );
	$native = $fixture['adapter']->read_definitions();
	profile_foundation_assert( ! is_wp_error( $native ), 'Native definitions should be available for the degrade check.' );
	$text_ids = [];
	foreach ( $native['fields'] as $definition ) {
		if ( 'text' === ( $definition['kind'] ?? null ) ) {
			$text_ids[] = $definition['source']['field_id'];
		}
	}
	profile_foundation_assert( count( $text_ids ) >= 2, 'The fixture must contain two text fields for the degrade check.' );
	[ $healthy_id, $stale_id ] = $text_ids;
	$configuration = profile_foundation_config(
		[
			'profile.healthy' => [ 'provider' => 'buddypress', 'field_id' => $healthy_id, 'semantic_role' => null ],
			'profile.deleted' => [ 'provider' => 'buddypress', 'field_id' => 987654, 'semantic_role' => null ],
			'profile.stale'   => [ 'provider' => 'buddypress', 'field_id' => $stale_id, 'semantic_role' => null ],
		],
		[
			'profile.healthy' => profile_foundation_policy(),
			'profile.stale'   => profile_foundation_policy( [ 'retired_choices' => [ 'gone' ] ] ),
		]
	);
	$projection = $catalogue->project_configuration( $configuration, $native, 'degrade-check' );
	profile_foundation_assert( ! is_wp_error( $projection ), 'A deleted or incompatible bound field must not fail the whole catalogue.' );
	$reasons = [];
	foreach ( $projection['issues'] as $issue ) {
		$reasons[ $issue['field_key'] ] = $issue['reason'];
	}
	profile_foundation_assert( [ 'profile.deleted' => 'missing', 'profile.stale' => 'incompatible' ] === $reasons, 'Each unusable bound field must be listed with its reason.' );
	profile_foundation_assert( isset( $projection['fields']['profile.healthy'] ), 'The healthy bound field must stay in the catalogue.' );
	profile_foundation_assert( ! isset( $projection['fields']['profile.deleted'] ) && ! isset( $projection['fields']['profile.stale'] ), 'Unusable bound fields must be left out of the catalogue.' );
}


if ( ! defined( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY' ) ) {
	profile_foundation_test_store();
	$fixture = profile_foundation_test_adapter_and_catalogue();
	profile_foundation_test_validator( $fixture );
	profile_foundation_test_unbound_fields_degrade( $fixture );
	profile_foundation_test_meta_cache_fail_closed();
	profile_foundation_test_definition_context_independence();
	profile_foundation_test_definition_query_bounds_and_order();
	profile_foundation_test_definition_fail_closed();
	profile_foundation_test_biography_visibility();
	echo "profile foundation contract fixtures passed\n";
}
