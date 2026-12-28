<?php
/**
 * Synthetic acceptance fixture for inactive native profile-field commands.
 * Run with: php tests/profile_native_field_commands_test.php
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

$GLOBALS['profile_native_registry'] = [
	'textbox' => true,
	'textarea' => true,
	'telephone' => true,
	'url' => true,
	'number' => true,
	'datebox' => true,
	'selectbox' => true,
	'radio' => true,
	'multiselectbox' => true,
	'checkbox' => true,
	'wp-textbox' => true,
	'wp-biography' => true,
	'unknown_native_kind' => true,
];
$GLOBALS['profile_native_member_types'] = [
	'staff' => (object) [ 'name' => 'staff' ],
	'volunteer' => (object) [ 'name' => 'volunteer' ],
];
$GLOBALS['profile_native_visibility_levels'] = [
	'public' => 'Public',
	'adminsonly' => 'Admins Only',
	'loggedin' => 'Logged In Users',
	'friends' => 'My Friends',
];
$GLOBALS['profile_native_meta'] = [];
$GLOBALS['profile_native_filters'] = [];
$GLOBALS['profile_native_actions'] = [];
$GLOBALS['profile_native_action_handlers'] = [];
$GLOBALS['profile_native_registered_actions'] = [];
$GLOBALS['profile_native_temporary_action_calls'] = 0;
$GLOBALS['profile_native_action_registration_events'] = [];
$GLOBALS['profile_native_action_removal_events'] = [];
$GLOBALS['profile_native_groups_args'] = [];
$GLOBALS['profile_native_cache_deletes'] = [];
$GLOBALS['profile_native_incrementor_resets'] = [];
$GLOBALS['profile_native_read_field_calls'] = 0;
$GLOBALS['profile_native_value_reads'] = 0;
$GLOBALS['profile_native_user_reads'] = 0;
$GLOBALS['profile_native_user_meta_reads'] = 0;
$GLOBALS['profile_native_relationship_reads'] = 0;
$GLOBALS['profile_native_option_writes'] = 0;
$GLOBALS['profile_native_deletion_calls'] = 0;
$GLOBALS['profile_native_external_calls'] = 0;
$GLOBALS['profile_native_save_false_positive_id'] = null;
$GLOBALS['profile_native_post_update_mutation'] = null;
$GLOBALS['profile_native_meta_failure_key'] = null;
$GLOBALS['profile_native_member_type_meta_failure'] = null;
$GLOBALS['profile_native_meta_helper_calls'] = [];
$GLOBALS['profile_native_meta_update_calls'] = [];
$GLOBALS['profile_native_set_member_types_calls'] = 0;
$GLOBALS['profile_native_bp'] = (object) [
	'profile' => (object) [ 'table_name_fields' => 'wp_bp_xprofile_fields' ],
];
$GLOBALS['profile_native_groups'] = [
	(object) [ 'id' => 1, 'name' => 'Profile', 'group_order' => 1 ],
	(object) [ 'id' => 2, 'name' => 'Empty group', 'group_order' => 2 ],
];

final class Profile_Native_Test_Type {
	public bool $supports_options;
	public ?string $wp_user_key = null;
	public array $supported_features = [];
	public $field_obj = null;

	public function __construct( string $type ) {
		$this->supports_options = in_array( $type, [ 'selectbox', 'radio', 'multiselectbox', 'checkbox' ], true );
		$this->supported_features = [
			'required' => true,
			'allow_custom_visibility' => ! in_array( $type, [ 'wp-textbox', 'wp-biography' ], true ),
			'member_types' => true,
		];
		if ( 'wp-textbox' === $type ) {
			$this->wp_user_key = 'user_url';
		}
		if ( 'wp-biography' === $type ) {
			$this->wp_user_key = 'description';
		}
	}
}

final class Profile_Native_Test_DB {
	public string $last_error = '';
	public int $insert_id = 0;
	public array $rows = [];
	public array $queries = [];
	public array $native_insert_events = [];
	public int $next_id = 100;
	public bool $fail_select = false;
	public bool $fail_update = false;
	private bool $suppressed = false;

	public function suppress_errors( ?bool $suppress = null ): bool {
		$previous = $this->suppressed;
		if ( null !== $suppress ) {
			$this->suppressed = $suppress;
		}
		return $previous;
	}

	public function prepare( string $query, ...$arguments ): string {
		return 'PROFILE_NATIVE_PREPARED:' . base64_encode( serialize( [ $query, $arguments ] ) );
	}

	public function get_row( string $prepared ) {
		[ $query, $arguments ] = $this->decode( $prepared );
		$this->queries[] = [ 'read', $query, $arguments ];
		if ( $this->fail_select ) {
			$this->last_error = 'synthetic select error';
			return false;
		}
		if ( str_contains( $query, 'WHERE id = %d AND parent_id = %d' ) ) {
			$id = (int) ( $arguments[1] ?? 0 );
			$parent_id = (int) ( $arguments[2] ?? 0 );
			$row = $this->rows[ $id ] ?? null;
			return is_array( $row ) && (int) $row['parent_id'] === $parent_id ? (object) $row : null;
		}
		if ( str_contains( $query, 'WHERE id = %d' ) ) {
			$id = (int) ( $arguments[1] ?? 0 );
			return isset( $this->rows[ $id ] ) ? (object) $this->rows[ $id ] : null;
		}
		$this->last_error = 'unexpected synthetic SELECT';
		return false;
	}

	public function get_results( string $prepared ): array|false {
		[ $query, $arguments ] = $this->decode( $prepared );
		$this->queries[] = [ 'read', $query, $arguments ];
		if ( $this->fail_select ) {
			$this->last_error = 'synthetic select error';
			return false;
		}
		$rows = [];
		if ( str_contains( $query, 'WHERE parent_id = %d AND group_id = %d' ) ) {
			$parent_id = (int) ( $arguments[1] ?? 0 );
			$group_id = (int) ( $arguments[2] ?? 0 );
			foreach ( $this->rows as $row ) {
				if ( (int) $row['parent_id'] === $parent_id && (int) $row['group_id'] === $group_id ) {
					$rows[] = $row;
				}
			}
		} elseif ( preg_match( '/WHERE parent_id IN \((?:%d(?:, )?)+\)/', $query ) ) {
			$parent_ids = array_map( 'intval', array_slice( $arguments, 1 ) );
			foreach ( $this->rows as $row ) {
				if ( in_array( (int) $row['parent_id'], $parent_ids, true ) ) {
					$rows[] = [ 'id' => (int) $row['id'], 'parent_id' => (int) $row['parent_id'] ];
				}
			}
		} else {
			$this->last_error = 'unexpected synthetic SELECT';
			return false;
		}
		usort( $rows, static function( array $left, array $right ): int {
			$order = ( (int) ( $left['option_order'] ?? 0 ) ) <=> ( (int) ( $right['option_order'] ?? 0 ) );
			return 0 !== $order ? $order : ( (int) $left['id'] <=> (int) $right['id'] );
		} );
		return array_map( static fn( array $row ) => (object) $row, $rows );
	}

	public function query( string $prepared ): int|false {
		[ $query, $arguments ] = $this->decode( $prepared );
		$this->queries[] = [ 'write', $query, $arguments ];
		if ( $this->fail_update ) {
			$this->last_error = 'synthetic update error';
			return false;
		}
		if ( ! str_starts_with( $query, 'UPDATE %i SET ' ) ) {
			$this->last_error = 'unexpected synthetic query';
			return false;
		}
		$where_at = strpos( $query, ' WHERE ' );
		if ( false === $where_at ) {
			$this->last_error = 'missing synthetic WHERE';
			return false;
		}
		$set_text = substr( $query, strlen( 'UPDATE %i SET ' ), $where_at - strlen( 'UPDATE %i SET ' ) );
		preg_match_all( '/([a-z_]+)\s*=\s*(%d|%s)/', $set_text, $set_matches, PREG_SET_ORDER );
		$updates = [];
		$argument_offset = 1;
		foreach ( $set_matches as $match ) {
			$updates[ $match[1] ] = '%d' === $match[2] ? (int) $arguments[ $argument_offset ] : (string) $arguments[ $argument_offset ];
			$argument_offset++;
		}
		$where_text = substr( $query, $where_at + strlen( ' WHERE ' ) );
		preg_match_all( '/(?:BINARY\s+)?([a-z_]+)\s*=\s*(?:BINARY\s*)?(%d|%s)/', $where_text, $where_matches, PREG_SET_ORDER );
		$expected = [];
		foreach ( $where_matches as $match ) {
			$expected[ $match[1] ] = '%d' === $match[2] ? (int) $arguments[ $argument_offset ] : (string) $arguments[ $argument_offset ];
			$argument_offset++;
		}
		if ( 12 !== count( $where_matches ) || 12 !== count( $expected ) ) {
			$this->last_error = 'incomplete synthetic CAS predicate';
			return false;
		}
		$matched = [];
		foreach ( $this->rows as $id => $row ) {
			$does_match = true;
			foreach ( $expected as $column => $value ) {
				if ( '%s' === $this->placeholder_for( $where_matches, $column ) ) {
					$does_match = $does_match && (string) $row[ $column ] === (string) $value;
				} else {
					$does_match = $does_match && (int) $row[ $column ] === (int) $value;
				}
			}
			if ( $does_match ) {
				$matched[ $id ] = $row;
			}
		}
		if ( count( $matched ) > 1 ) {
			$this->last_error = 'CAS matched multiple rows';
			return false;
		}
		if ( [] === $matched ) {
			return 0;
		}
		$id = array_key_first( $matched );
		$old = $this->rows[ $id ];
		$this->rows[ $id ] = array_replace( $old, $updates );
		$changed = $old !== $this->rows[ $id ];
		$mutation = $GLOBALS['profile_native_post_update_mutation'];
		if ( is_callable( $mutation ) ) {
			$mutation( $this, $id );
		}
		return $changed ? 1 : 0;
	}

	public function insert_native_field( array $values ): int {
		$id = $this->next_id++;
		$row = array_merge(
			[
				'id' => $id,
				'group_id' => 1,
				'parent_id' => 0,
				'type' => 'textbox',
				'name' => '',
				'description' => '',
				'is_required' => 0,
				'order_by' => '',
				'field_order' => 0,
				'option_order' => 0,
				'can_delete' => 1,
				'is_default_option' => 0,
			],
			$values,
			[ 'id' => $id ]
		);
		$this->rows[ $id ] = $row;
		$this->insert_id = $id;
		$this->native_insert_events[] = $row;
		return $id;
	}

	public function seed( array $row ): void {
		$this->rows[ (int) $row['id'] ] = $row;
		$this->next_id = max( $this->next_id, (int) $row['id'] + 1 );
	}

	private function decode( string $prepared ): array {
		$prefix = 'PROFILE_NATIVE_PREPARED:';
		if ( ! str_starts_with( $prepared, $prefix ) ) {
			$this->last_error = 'unprepared synthetic SQL';
			return [ '', [] ];
		}
		$decoded = unserialize( base64_decode( substr( $prepared, strlen( $prefix ) ), true ), [ 'allowed_classes' => false ] );
		if ( ! is_array( $decoded ) || 2 !== count( $decoded ) || ! is_string( $decoded[0] ) || ! is_array( $decoded[1] ) ) {
			$this->last_error = 'invalid synthetic prepared SQL';
			return [ '', [] ];
		}
		return $decoded;
	}

	private function placeholder_for( array $matches, string $column ): string {
		foreach ( $matches as $match ) {
			if ( $match[1] === $column ) {
				return $match[2];
			}
		}
		return '';
	}
}

class BP_XProfile_Field {
	protected $member_types = null;
	public $id = null;
	public $group_id = 0;
	public $parent_id = 0;
	public $type = 'textbox';
	public $name = '';
	public $description = '';
	public $is_required = 0;
	public $order_by = '';
	public $field_order = 0;
	public $option_order = 0;
	public $can_delete = 1;
	public $is_default_option = 0;
	public $type_obj;

	public function __construct() {
		$this->type_obj = bp_xprofile_create_field_type( $this->type );
		$this->type_obj->field_obj = $this;
	}

	public function fill_data( $args ): void {
		$values = is_object( $args ) ? get_object_vars( $args ) : $args;
		foreach ( $values as $key => $value ) {
			if ( in_array( $key, [ 'name', 'description' ], true ) ) {
				$value = stripslashes( $value );
			}
			if ( in_array( $key, [ 'id', 'is_required', 'group_id', 'parent_id', 'is_default_option', 'field_order', 'option_order', 'can_delete' ], true ) ) {
				$value = (int) $value;
			}
			$this->{$key} = $value;
		}
		$this->type_obj = bp_xprofile_create_field_type( $this->type );
		$this->type_obj->field_obj = $this;
	}

	public function field_type_supports( string $support ): bool {
		return (bool) ( $this->type_obj->supported_features[ $support ] ?? true );
	}

	public function get_default_visibility(): string {
		$value = bp_xprofile_get_meta( (int) $this->id, 'field', 'default_visibility' );
		return is_string( $value ) && '' !== $value ? $value : 'public';
	}

	public function get_allow_custom_visibility(): string {
		return 'disabled' === bp_xprofile_get_meta( (int) $this->id, 'field', 'allow_custom_visibility' ) ? 'disabled' : 'allowed';
	}

	public function set_member_types( array $member_types, bool $append = false ): array {
		$GLOBALS['profile_native_set_member_types_calls']++;
		$types = [];
		foreach ( $member_types as $member_type ) {
			if ( 'null' === $member_type || bp_get_member_type_object( $member_type ) ) {
				$types[] = $member_type;
			}
		}
		if ( ! $append ) {
			bp_xprofile_delete_meta( (int) $this->id, 'field', 'member_type' );
			if ( [] === $types ) {
				bp_xprofile_add_meta( (int) $this->id, 'field', 'member_type', '_none' );
			}
		}
		$unrestricted = array_keys( bp_get_member_types() );
		$unrestricted[] = 'null';
		sort( $types );
		sort( $unrestricted );
		if ( $types !== $unrestricted ) {
			foreach ( $types as $member_type ) {
				bp_xprofile_add_meta( (int) $this->id, 'field', 'member_type', $member_type );
			}
		}
		$this->member_types = null;
		do_action_ref_array( 'bp_xprofile_field_set_member_type', [ $this ] );
		return $this->get_member_types();
	}

	public function get_member_types(): array {
		if ( null !== $this->member_types ) {
			return $this->member_types;
		}
		$raw = bp_xprofile_get_meta( (int) $this->id, 'field', 'member_type', false );
		if ( ! is_array( $raw ) ) {
			$raw = [];
		}
		$types = [];
		if ( ! in_array( '_none', $raw, true ) ) {
			$registered = bp_get_member_types();
			foreach ( $raw as $member_type ) {
				if ( 'null' === $member_type || isset( $registered[ $member_type ] ) ) {
					$types[] = $member_type;
				}
			}
			if ( [] === $types ) {
				$types = array_values( $registered );
				$types[] = 'null';
			}
		}
		$this->member_types = $types;
		return $this->member_types;
	}

	public function member_types_cache_is_unset(): bool {
		return null === $this->member_types;
	}

	public function save() {
		$filters = [
			'group_id' => 'xprofile_field_group_id_before_save',
			'parent_id' => 'xprofile_field_parent_id_before_save',
			'type' => 'xprofile_field_type_before_save',
			'name' => 'xprofile_field_name_before_save',
			'description' => 'xprofile_field_description_before_save',
			'is_required' => 'xprofile_field_is_required_before_save',
			'order_by' => 'xprofile_field_order_by_before_save',
			'field_order' => 'xprofile_field_field_order_before_save',
			'option_order' => 'xprofile_field_option_order_before_save',
			'can_delete' => 'xprofile_field_can_delete_before_save',
		];
		foreach ( $filters as $property => $filter ) {
			$this->{$property} = apply_filters( $filter, $this->{$property}, $this->id );
		}
		$this->type_obj = bp_xprofile_create_field_type( $this->type );
		do_action_ref_array( 'xprofile_field_before_save', [ $this ] );
		if ( null !== $this->id ) {
			$GLOBALS['profile_native_deletion_calls']++;
			foreach ( $GLOBALS['wpdb']->rows as $id => $row ) {
				if ( (int) $row['parent_id'] === (int) $this->id ) {
					unset( $GLOBALS['wpdb']->rows[ $id ] );
				}
			}
			return false;
		}
		$false_positive_id = $GLOBALS['profile_native_save_false_positive_id'];
		if ( is_int( $false_positive_id ) ) {
			$this->id = $false_positive_id;
			$GLOBALS['wpdb']->insert_id = $false_positive_id;
			$this->type_obj->field_obj = $this;
			do_action_ref_array( 'xprofile_field_after_save', [ $this ] );
			return $this->id;
		}
		$this->id = $GLOBALS['wpdb']->insert_native_field( [
			'group_id' => (int) $this->group_id,
			'parent_id' => (int) $this->parent_id,
			'type' => (string) $this->type,
			'name' => (string) $this->name,
			'description' => (string) $this->description,
			'is_required' => (int) $this->is_required,
			'order_by' => (string) $this->order_by,
			'field_order' => (int) $this->field_order,
			'option_order' => (int) $this->option_order,
			'can_delete' => (int) $this->can_delete,
			'is_default_option' => (int) $this->is_default_option,
		] );
		$this->type_obj->field_obj = $this;
		if ( $this->type_obj->supports_options ) {
			$option_key = $this->type . '_option';
			$default_key = 'isDefault_' . $this->type . '_option';
			$options = apply_filters( 'xprofile_field_options_before_save', $_POST[ $option_key ] ?? '', $this->type );
			$defaults = apply_filters( 'xprofile_field_default_before_save', $_POST[ $default_key ] ?? '', $this->type );
			$counter = 1;
			foreach ( (array) $options as $option_key => $option_value ) {
				if ( '' === $option_value ) {
					continue;
				}
				$default = is_array( $defaults ) && isset( $defaults[ $option_key ] ) ? 1 : 0;
				$GLOBALS['wpdb']->insert_native_field( [
					'group_id' => (int) $this->group_id,
					'parent_id' => (int) $this->id,
					'type' => 'option',
					'name' => (string) $option_value,
					'description' => '',
					'is_required' => 0,
					'order_by' => '',
					'field_order' => 0,
					'option_order' => $counter,
					'can_delete' => 1,
					'is_default_option' => $default,
				] );
				$counter++;
			}
		}
		do_action_ref_array( 'xprofile_field_after_save', [ $this ] );
		return $this->id;
	}
}

function apply_filters( string $tag, $value, ...$arguments ) {
	if ( in_array( $tag, [ 'xprofile_field_is_required_before_save', 'xprofile_field_field_order_before_save', 'xprofile_field_option_order_before_save', 'xprofile_field_can_delete_before_save' ], true ) ) {
		$value = abs( (int) $value );
	}
	$callback = $GLOBALS['profile_native_filters'][ $tag ] ?? null;
	return is_callable( $callback ) ? $callback( $value, ...$arguments ) : $value;
}

function do_action_ref_array( string $tag, array $arguments ): void {
	$GLOBALS['profile_native_actions'][] = $tag;
	$callback = $GLOBALS['profile_native_action_handlers'][ $tag ] ?? null;
	if ( is_callable( $callback ) ) {
		$callback( ...$arguments );
	}
	$callbacks = $GLOBALS['profile_native_registered_actions'][ $tag ] ?? [];
	if ( [] === $callbacks ) {
		return;
	}
	usort( $callbacks, static fn( array $left, array $right ): int => $left['priority'] <=> $right['priority'] );
	foreach ( $callbacks as $entry ) {
		$callback_arguments = array_slice( $arguments, 0, $entry['accepted_args'] );
		$GLOBALS['profile_native_temporary_action_calls']++;
		( $entry['callback'] )( ...$callback_arguments );
	}
}

function add_action( string $tag, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['profile_native_registered_actions'][ $tag ] ??= [];
	$GLOBALS['profile_native_registered_actions'][ $tag ][] = [
		'callback' => $callback,
		'priority' => $priority,
		'accepted_args' => $accepted_args,
	];
	$GLOBALS['profile_native_action_registration_events'][] = [ $tag, $callback, $priority, $accepted_args ];
	return true;
}

function remove_action( string $tag, $callback, int $priority = 10 ): bool {
	$removed = false;
	foreach ( $GLOBALS['profile_native_registered_actions'][ $tag ] ?? [] as $index => $entry ) {
		if ( $entry['callback'] === $callback && $entry['priority'] === $priority ) {
			unset( $GLOBALS['profile_native_registered_actions'][ $tag ][ $index ] );
			$GLOBALS['profile_native_registered_actions'][ $tag ] = array_values( $GLOBALS['profile_native_registered_actions'][ $tag ] );
			$removed = true;
			break;
		}
	}
	$GLOBALS['profile_native_action_removal_events'][] = [ $tag, $callback, $priority, $removed ];
	return $removed;
}

function buddypress() {
	return $GLOBALS['profile_native_bp'];
}

function bp_xprofile_get_groups( array $args = [] ): array {
	$GLOBALS['profile_native_groups_args'][] = $args;
	return array_map( static fn( object $group ) => clone $group, $GLOBALS['profile_native_groups'] );
}

function bp_xprofile_get_field_types(): array {
	return $GLOBALS['profile_native_registry'];
}

function bp_xprofile_create_field_type( string $type ): Profile_Native_Test_Type {
	return new Profile_Native_Test_Type( $type );
}

function xprofile_get_field( $field, $user_id = null, bool $get_data = true ) {
	$GLOBALS['profile_native_read_field_calls']++;
	if ( true === $get_data ) {
		$GLOBALS['profile_native_value_reads']++;
	}
	if ( ! is_object( $field ) ) {
		return false;
	}
	$native_field = new BP_XProfile_Field();
	$native_field->fill_data( $field );
	return $native_field;
}

function bp_xprofile_get_meta( int $object_id, string $object_type, string $meta_key, bool $single = true ) {
	$values = $GLOBALS['profile_native_meta'][ $object_id ][ $meta_key ] ?? [];
	if ( ! is_array( $values ) || [] === $values ) {
		return false;
	}
	return $single ? $values[0] : $values;
}

function bp_xprofile_update_meta( int $object_id, string $object_type, string $meta_key, string $meta_value ) {
	$GLOBALS['profile_native_meta_update_calls'][] = [ $object_id, $meta_key, $meta_value ];
	if ( $GLOBALS['profile_native_meta_failure_key'] === $meta_key ) {
		return false;
	}
	$GLOBALS['profile_native_meta'][ $object_id ][ $meta_key ] = [ $meta_value ];
	return true;
}

function bp_xprofile_delete_meta( int $object_id, string $object_type, string $meta_key ): bool {
	$GLOBALS['profile_native_meta_helper_calls'][] = [ 'delete', $object_id, $object_type, $meta_key, null ];
	if ( 'field' === $object_type && 'member_type' === $meta_key && 'delete' === $GLOBALS['profile_native_member_type_meta_failure'] ) {
		return false;
	}
	$stored = $GLOBALS['profile_native_meta'][ $object_id ][ $meta_key ] ?? null;
	if ( ! is_array( $stored ) || [] === $stored ) {
		return false;
	}
	unset( $GLOBALS['profile_native_meta'][ $object_id ][ $meta_key ] );
	return true;
}

function bp_xprofile_add_meta( int $object_id, string $object_type, string $meta_key, string $meta_value ): bool {
	$GLOBALS['profile_native_meta_helper_calls'][] = [ 'add', $object_id, $object_type, $meta_key, $meta_value ];
	if ( 'field' === $object_type && 'member_type' === $meta_key && in_array( $GLOBALS['profile_native_member_type_meta_failure'], [ 'add', 'add:' . $meta_value ], true ) ) {
		return false;
	}
	$GLOBALS['profile_native_meta'][ $object_id ][ $meta_key ] ??= [];
	$GLOBALS['profile_native_meta'][ $object_id ][ $meta_key ][] = $meta_value;
	return true;
}

function bp_xprofile_get_visibility_levels(): array {
	return $GLOBALS['profile_native_visibility_levels'];
}

function bp_get_member_types(): array {
	return $GLOBALS['profile_native_member_types'];
}

function bp_get_member_type_object( string $member_type ) {
	return $GLOBALS['profile_native_member_types'][ $member_type ] ?? false;
}

function bp_xprofile_get_wp_user_keys(): array {
	return [ 'first_name', 'last_name', 'nickname', 'description', 'user_url' ];
}

/** Stands for WordPress's kses entity normalisation: a bare ampersand becomes &amp;. */
function wp_kses_normalize_entities( string $content ): string {
	return str_replace( '&', '&amp;', $content );
}

function wp_strip_all_tags( string $value ): string {
	return trim( strip_tags( $value ) );
}

function wp_cache_delete( $key, string $group = '' ): bool {
	$GLOBALS['profile_native_cache_deletes'][] = [ $key, $group ];
	return true;
}

function bp_core_reset_incrementor( string $key ): void {
	$GLOBALS['profile_native_incrementor_resets'][] = $key;
}

function get_userdata( $user_id ) {
	$GLOBALS['profile_native_user_reads']++;
	return false;
}

function get_user_meta( $user_id, $key = '', $single = false ) {
	$GLOBALS['profile_native_user_meta_reads']++;
	return false;
}

function friends_get_friend_user_ids( $user_id ) {
	$GLOBALS['profile_native_relationship_reads']++;
	return [];
}

function xprofile_get_field_data( $field, $user_id = 0 ) {
	$GLOBALS['profile_native_value_reads']++;
	return '';
}

function update_option( $option, $value ) {
	$GLOBALS['profile_native_option_writes']++;
	return true;
}

function wp_remote_request( $url, $arguments = [] ) {
	$GLOBALS['profile_native_external_calls']++;
	return new WP_Error();
}

function wp_mail( ...$arguments ): bool {
	$GLOBALS['profile_native_external_calls']++;
	return true;
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-native-field-commands.php';

function profile_native_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function profile_native_status( $result ): ?int {
	if ( ! is_wp_error( $result ) ) {
		return null;
	}
	$data = $result->get_error_data();
	return is_array( $data ) ? ( $data['status'] ?? null ) : null;
}

function profile_native_reset_observations( Profile_Native_Test_DB $database ): void {
	$database->queries = [];
	$database->native_insert_events = [];
	$database->fail_select = false;
	$database->fail_update = false;
	$GLOBALS['profile_native_filters'] = [];
	$GLOBALS['profile_native_actions'] = [];
	$GLOBALS['profile_native_action_handlers'] = [];
	$GLOBALS['profile_native_registered_actions'] = [];
	$GLOBALS['profile_native_temporary_action_calls'] = 0;
	$GLOBALS['profile_native_action_registration_events'] = [];
	$GLOBALS['profile_native_action_removal_events'] = [];
	$GLOBALS['profile_native_cache_deletes'] = [];
	$GLOBALS['profile_native_incrementor_resets'] = [];
	$GLOBALS['profile_native_meta_failure_key'] = null;
	$GLOBALS['profile_native_member_type_meta_failure'] = null;
	$GLOBALS['profile_native_meta_helper_calls'] = [];
	$GLOBALS['profile_native_meta_update_calls'] = [];
$GLOBALS['profile_native_meta_update_calls'] = [];
	$GLOBALS['profile_native_set_member_types_calls'] = 0;
	$GLOBALS['profile_native_save_false_positive_id'] = null;
	$GLOBALS['profile_native_post_update_mutation'] = null;
}

function profile_native_row( int $id, string $type, string $name, array $overrides = [] ): array {
	return array_merge(
		[
			'id' => $id,
			'group_id' => 1,
			'parent_id' => 0,
			'type' => $type,
			'name' => $name,
			'description' => '',
			'is_required' => 0,
			'order_by' => '',
			'field_order' => 1,
			'option_order' => 0,
			'can_delete' => 1,
			'is_default_option' => 0,
		],
		$overrides
	);
}

function profile_native_update_request( array $definition, array $member_types ): array {
	return [
		'name' => $definition['name'],
		'description' => $definition['description'],
		'native_required' => $definition['native_required'],
		'order' => $definition['order'],
		'choices' => array_map(
			static fn( array $choice ): array => [ 'id' => $choice['id'], 'value' => $choice['value'], 'order' => $choice['order'] ],
			$definition['choices']
		),
		'visibility' => $definition['visibility'],
		'member_types' => $member_types,
	];
}

$database = new Profile_Native_Test_DB();
$GLOBALS['wpdb'] = $database;
$commands = new IARF_Profile_Native_Field_Commands( $database );

$setter_probe = new BP_XProfile_Field();
$setter_probe->fill_data( profile_native_row( 90, 'textbox', 'Native setter probe' ) );
$setter_probe->set_member_types( [ 'volunteer', 'staff', 'null' ] );
profile_native_assert( false === bp_xprofile_get_meta( 90, 'field', 'member_type', false ), 'The Native setter fixture should collapse all current types plus null to unrestricted metadata.' );
$setter_probe->set_member_types( [ 'volunteer', 'staff' ] );
profile_native_assert( [ 'staff', 'volunteer' ] === bp_xprofile_get_meta( 90, 'field', 'member_type', false ), 'The Native setter fixture should sort partial member type metadata.' );
$registered_member_types = $GLOBALS['profile_native_member_types'];
$GLOBALS['profile_native_member_types'] = [];
$setter_probe->set_member_types( [] );
profile_native_assert( [ '_none' ] === bp_xprofile_get_meta( 90, 'field', 'member_type', false ), 'With no registered types, the Native setter should encode an empty selection as none.' );
$setter_probe->set_member_types( [ 'null' ] );
profile_native_assert( false === bp_xprofile_get_meta( 90, 'field', 'member_type', false ), 'With no registered types, the Native setter should collapse the explicit null selection to unrestricted.' );
$GLOBALS['profile_native_member_types'] = $registered_member_types;
profile_native_assert( 4 === $GLOBALS['profile_native_set_member_types_calls'], 'The setter-semantics fixture should exercise each Native collapse/sort case.' );
profile_native_reset_observations( $database );

$groups = $commands->list_groups();
profile_native_assert( is_array( $groups ) && [ [ 'id' => 1, 'name' => 'Profile', 'order' => 1 ], [ 'id' => 2, 'name' => 'Empty group', 'order' => 2 ] ] === $groups, 'Native group enumeration should retain ordered empty groups.' );
$group_args = $GLOBALS['profile_native_groups_args'][0] ?? [];
profile_native_assert( 0 === ( $group_args['user_id'] ?? null ) && false === ( $group_args['member_type'] ?? null ) && false === ( $group_args['fetch_fields'] ?? null ) && false === ( $group_args['fetch_field_data'] ?? null ) && false === ( $group_args['fetch_visibility_level'] ?? null ) && false === ( $group_args['update_meta_cache'] ?? null ), 'Native group reads must not fetch fields, values, visibility, or user metadata.' );

$prepared_create_input = [
	'group_id' => 1,
	'native_type' => 'textbox',
	'name' => 'Prepared textbox',
	'description' => 'Read-only preparation',
	'order' => 3,
	'choices' => [],
];
$before_prepare_post = [ 'ambient' => [ 'preserved' ] ];
$_POST = $before_prepare_post;
profile_native_reset_observations( $database );
$prepared_create = $commands->prepare_create( $prepared_create_input );
profile_native_assert( $prepared_create === $prepared_create_input, 'Creation preparation should return the exact normalized input shape.' );
profile_native_assert( [] === $database->queries && [] === $database->native_insert_events && [] === $GLOBALS['profile_native_actions'] && [] === $GLOBALS['profile_native_registered_actions'] && [] === $GLOBALS['profile_native_action_registration_events'] && $_POST === $before_prepare_post, 'Creation preparation must not write, invoke save hooks, register callbacks, or change POST.' );

profile_native_reset_observations( $database );
$baseline_before_save_calls = 0;
$baseline_before_save = static function ( object $field ) use ( &$baseline_before_save_calls ): void {
	$baseline_before_save_calls++;
};
$GLOBALS['profile_native_action_handlers']['xprofile_field_before_save'] = $baseline_before_save;
$baseline_creation = $commands->create_field( $prepared_create_input );
profile_native_assert( is_array( $baseline_creation ) && 1 === $baseline_before_save_calls && 1 === $GLOBALS['profile_native_temporary_action_calls'] && $GLOBALS['profile_native_action_handlers']['xprofile_field_before_save'] === $baseline_before_save, 'Scoped creation guard should run after and preserve existing native callbacks.' );
profile_native_assert( [] === ( $GLOBALS['profile_native_registered_actions']['xprofile_field_before_save'] ?? [] ) && 1 === count( $GLOBALS['profile_native_action_registration_events'] ) && 1 === count( $GLOBALS['profile_native_action_removal_events'] ) && true === $GLOBALS['profile_native_action_removal_events'][0][3], 'A successful native creation must remove its exact temporary guard.' );


$root_mutations = [
	[ 'id zero', [ 'id' => 0 ] ],
	[ 'existing ID', [ 'id' => 10 ] ],
	[ 'name', [ 'name' => 'Hook-mutated root' ] ],
	[ 'foreign field association', [ 'type_obj_field_obj' => new stdClass() ] ],
];
foreach ( $root_mutations as [ $mutation_label, $mutation_properties ] ) {
	profile_native_reset_observations( $database );
	$before_rows = $database->rows;
	$root_mutation_callback = static function ( object $field ) use ( $mutation_properties ): void {
		if ( 0 === (int) $field->parent_id ) {
			foreach ( $mutation_properties as $property => $value ) {
				if ( 'type_obj_field_obj' === $property && is_object( $field->type_obj ?? null ) && property_exists( $field->type_obj, 'field_obj' ) ) {
					$field->type_obj->field_obj = $value;
				} else {
					$field->{$property} = $value;
				}
			}
		}
	};
	$GLOBALS['profile_native_action_handlers']['xprofile_field_before_save'] = $root_mutation_callback;
	$_POST = [ 'textbox_option' => [ 'ambient' ], 'untouched' => true ];
	$before_guard_post = $_POST;
	$guarded_root = $commands->create_field( [
		'group_id' => 1,
		'native_type' => 'textbox',
		'name' => 'Guarded root ' . $mutation_label,
		'description' => '',
		'order' => 4,
		'choices' => [],
	] );
	profile_native_assert( is_wp_error( $guarded_root ) && 503 === profile_native_status( $guarded_root ), 'A new root mutation by a before-save callback must fail generically: ' . $mutation_label );
	profile_native_assert( 1 === $GLOBALS['profile_native_temporary_action_calls'], 'The root object should reach its scoped identity guard: ' . $mutation_label );
	profile_native_assert( $database->rows === $before_rows && [] === $database->native_insert_events && [] === $database->queries && 0 === $GLOBALS['profile_native_deletion_calls'] && $_POST === $before_guard_post, 'The root guard must stop before SQL, deletion, or lasting POST changes.' );
	profile_native_assert( null === ( $guarded_root->get_error_data()['field_id'] ?? null ), 'A callback-supplied root ID is not a known affected field ID.' );
	profile_native_assert( $GLOBALS['profile_native_action_handlers']['xprofile_field_before_save'] === $root_mutation_callback && [] === ( $GLOBALS['profile_native_registered_actions']['xprofile_field_before_save'] ?? [] ) && true === $GLOBALS['profile_native_action_removal_events'][0][3], 'Root guard cleanup must preserve the baseline callback and remove its exact temporary callback.' );
}

$supported_types = [ 'textbox', 'textarea', 'telephone', 'url', 'number', 'datebox', 'selectbox', 'radio', 'multiselectbox', 'checkbox' ];
foreach ( $supported_types as $type_index => $type ) {
	profile_native_reset_observations( $database );
	$choices = in_array( $type, [ 'selectbox', 'radio', 'multiselectbox', 'checkbox' ], true ) ? [ [ 'value' => 'First option' ], [ 'value' => 'Second option' ] ] : [];
	$before_post = [ 'selectbox_option' => [ 'ambient-only' ], 'unrelated' => 'preserved' ];
	$_POST = $before_post;
	$result = $commands->create_field( [
		'group_id' => 1,
		'native_type' => $type,
		'name' => 'Native ' . $type,
		'description' => 'Synthetic creation',
		'order' => $type_index,
		'choices' => $choices,
	] );
	profile_native_assert( is_array( $result ) && true === $result['success'] && $result['field_id'] > 0, 'Supported native type should create and verify: ' . $type );
	profile_native_assert( $result['definition']['native_type'] === $type && $result['definition']['native_required'] === false && $result['definition']['can_delete'] === true && $result['definition']['visibility'] === [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ] && [] === $result['definition']['member_types'], 'New native fields should receive exact private optional unrestricted defaults: ' . $type );
	profile_native_assert( count( $result['definition']['choices'] ) === count( $choices ), 'Choice rows should be created only for the native type: ' . $type );
	profile_native_assert( count( $database->native_insert_events ) === 1 + count( $choices ), 'The root and each requested choice should use an individual native save: ' . $type );
	profile_native_assert( 0 === $database->native_insert_events[0]['is_required'], 'Native absint filters should normalize an optional root before the exact creation guard: ' . $type );
	profile_native_assert( count( $GLOBALS['profile_native_action_registration_events'] ) === 1 + count( $choices ) && count( $GLOBALS['profile_native_action_removal_events'] ) === 1 + count( $choices ) && [] === ( $GLOBALS['profile_native_registered_actions']['xprofile_field_before_save'] ?? [] ), 'Every new root and choice should use and remove its own scoped before-save guard: ' . $type );
	profile_native_assert( 1 + count( $choices ) === $GLOBALS['profile_native_temporary_action_calls'], 'The root and every requested choice should reach its scoped identity guard: ' . $type );
	foreach ( $result['definition']['choices'] as $choice_index => $choice ) {
		profile_native_assert( $choice['id'] > 0 && $choice['value'] === $choices[ $choice_index ]['value'] && $choice['order'] === $choice_index + 1 && false === $choice['default'], 'Created choice should retain its exact native value and order: ' . $type );
	}
	foreach ( $GLOBALS['profile_native_action_registration_events'] as $registration ) {
		profile_native_assert( 'xprofile_field_before_save' === $registration[0] && PHP_INT_MAX === $registration[2] && 1 === $registration[3], 'Each creation guard should run at highest priority for one object: ' . $type );
	}
	profile_native_assert( $_POST === $before_post, 'Ambient POST data must be restored after creation: ' . $type );
	profile_native_assert( in_array( $result['field_id'], array_column( $GLOBALS['profile_native_cache_deletes'], 0 ), true ), 'Creation should invalidate the affected native field cache: ' . $type );
}

profile_native_reset_observations( $database );
$GLOBALS['profile_native_action_handlers']['xprofile_field_before_save'] = static function ( object $field ): void {
	if ( 'option' === $field->type ) {
		$GLOBALS['profile_native_save_false_positive_id'] = 9888;
	}
};
$partial_creation = $commands->create_field( [
	'group_id' => 1,
	'native_type' => 'selectbox',
	'name' => 'Partial choice failure',
	'description' => '',
	'order' => 5,
	'choices' => [ [ 'value' => 'One' ], [ 'value' => 'Two' ] ],
] );
$partial_root_id = is_wp_error( $partial_creation ) && is_array( $partial_creation->get_error_data() ) ? ( $partial_creation->get_error_data()['field_id'] ?? null ) : null;
profile_native_assert( is_wp_error( $partial_creation ) && 503 === profile_native_status( $partial_creation ) && is_int( $partial_root_id ) && $partial_root_id > 0 && isset( $database->rows[ $partial_root_id ] ), 'A partially created definition should return the known root ID for recovery.' );
profile_native_assert( ! array_filter( $database->rows, static fn( array $row ): bool => (int) $row['parent_id'] === $partial_root_id ) && 9888 === $GLOBALS['profile_native_save_false_positive_id'], 'A failed individual child save should not be mistaken for a persisted option.' );
profile_native_assert( in_array( $partial_root_id, array_column( $GLOBALS['profile_native_cache_deletes'], 0 ), true ) && in_array( 9888, array_column( $GLOBALS['profile_native_cache_deletes'], 0 ), true ), 'Partial creation should invalidate the known root and failed child caches.' );
profile_native_assert( 2 === count( $GLOBALS['profile_native_action_registration_events'] ) && 2 === count( $GLOBALS['profile_native_action_removal_events'] ) && 2 === $GLOBALS['profile_native_temporary_action_calls'] && [] === ( $GLOBALS['profile_native_registered_actions']['xprofile_field_before_save'] ?? [] ), 'Partial creation should guard and clean up both the root and first option save.' );

profile_native_reset_observations( $database );
$invalid_creation_cases = [
	[ 'type alias', [ 'group_id' => 1, 'native_type' => 'multiselect', 'name' => 'Alias', 'description' => '', 'order' => 0, 'choices' => [ [ 'value' => 'One' ] ] ] ],
	[ 'backed type', [ 'group_id' => 1, 'native_type' => 'wp-textbox', 'name' => 'Backed', 'description' => '', 'order' => 0, 'choices' => [] ] ],
	[ 'html name', [ 'group_id' => 1, 'native_type' => 'textbox', 'name' => '<b>bad</b>', 'description' => '', 'order' => 0, 'choices' => [] ] ],
	[ 'whitespace-only name', [ 'group_id' => 1, 'native_type' => 'textbox', 'name' => " \t ", 'description' => '', 'order' => 0, 'choices' => [] ] ],
	[ 'invalid utf8 name', [ 'group_id' => 1, 'native_type' => 'textbox', 'name' => "bad\xC3", 'description' => '', 'order' => 0, 'choices' => [] ] ],
	[ 'empty choice value', [ 'group_id' => 1, 'native_type' => 'selectbox', 'name' => 'Bad choice', 'description' => '', 'order' => 0, 'choices' => [ [ 'value' => '' ] ] ] ],
	[ 'whitespace-only choice value', [ 'group_id' => 1, 'native_type' => 'selectbox', 'name' => 'Bad choice', 'description' => '', 'order' => 0, 'choices' => [ [ 'value' => " \t " ] ] ] ],
	[ 'html choice value', [ 'group_id' => 1, 'native_type' => 'selectbox', 'name' => 'Bad choice', 'description' => '', 'order' => 0, 'choices' => [ [ 'value' => '<b>bad</b>' ] ] ] ],
	[ 'nul choice', [ 'group_id' => 1, 'native_type' => 'selectbox', 'name' => 'Bad choice', 'description' => '', 'order' => 0, 'choices' => [ [ 'value' => "bad\0choice" ] ] ] ],
	[ 'duplicate choices', [ 'group_id' => 1, 'native_type' => 'checkbox', 'name' => 'Duplicate', 'description' => '', 'order' => 0, 'choices' => [ [ 'value' => 'Same' ], [ 'value' => 'Same' ] ] ] ],
	[ 'missing group', [ 'group_id' => 99, 'native_type' => 'textbox', 'name' => 'Missing group', 'description' => '', 'order' => 0, 'choices' => [] ] ],
];
foreach ( $invalid_creation_cases as [ $label, $definition ] ) {
	$result = $commands->create_field( $definition );
	profile_native_assert( is_wp_error( $result ) && 400 === profile_native_status( $result ), 'Invalid creation should return 400: ' . $label );
}
profile_native_assert( [] === $database->native_insert_events && [] === $database->queries, 'Invalid creation cases must stop before native writes or database access.' );

$database->seed( profile_native_row( 10, 'selectbox', 'Favorite', [ 'description' => 'Current description ' ] ) );
$database->seed( profile_native_row( 11, 'option', ' Option A ', [ 'parent_id' => 10, 'option_order' => 1, 'is_default_option' => 1 ] ) );
$database->seed( profile_native_row( 12, 'option', 'Option B ', [ 'parent_id' => 10, 'option_order' => 2, 'is_default_option' => 0 ] ) );
$GLOBALS['profile_native_meta'][10] = [ 'default_visibility' => [ 'public' ], 'allow_custom_visibility' => [ 'allowed' ] ];
$commands = new IARF_Profile_Native_Field_Commands( $database );
$original = $commands->read_definition( 10 );
profile_native_assert( is_array( $original ) && [
	[ 'id' => 11, 'value' => ' Option A ', 'order' => 1, 'default' => true ],
	[ 'id' => 12, 'value' => 'Option B ', 'order' => 2, 'default' => false ],
] === $original['choices'] && 'Current description ' === $original['description'], 'Read should return the exact native description and ordered choice strings.' );
profile_native_assert( 0 === $GLOBALS['profile_native_value_reads'] && 0 === $GLOBALS['profile_native_user_reads'] && 0 === $GLOBALS['profile_native_user_meta_reads'] && 0 === $GLOBALS['profile_native_relationship_reads'], 'Definition reads must not access member values, users, user metadata, or relationships.' );

$update = [
	'name' => 'Favorite topic',
	'description' => 'Updated description',
	'native_required' => true,
	'order' => 4,
	'choices' => [
		[ 'id' => 11, 'value' => ' Option A ', 'order' => 2 ],
		[ 'id' => 12, 'value' => 'Option B ', 'order' => 1 ],
		[ 'id' => 0, 'value' => 'Other', 'order' => 3 ],
	],
	'visibility' => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'disabled' ],
	'member_types' => [ 'staff', 'null' ],
];

$unchanged_whitespace_definition = profile_native_update_request( $original, $original['member_types'] );
profile_native_reset_observations( $database );
$whitespace_preview = $commands->prepare_update( $original, $unchanged_whitespace_definition );
profile_native_assert( is_array( $whitespace_preview ) && $whitespace_preview['description'] === 'Current description ' && [ ' Option A ', 'Option B ' ] === array_column( $whitespace_preview['choices'], 'value' ), 'Unchanged update preparation should preserve native description and choice whitespace.' );
$whitespace_update = $commands->update_field( $original, $unchanged_whitespace_definition );
profile_native_assert( is_array( $whitespace_update ) && 'Current description ' === $database->rows[10]['description'] && ' Option A ' === $database->rows[11]['name'] && 'Option B ' === $database->rows[12]['name'], 'An unchanged update should accept and retain exact native description and stored choice strings.' );

// Refresh the original revision after the unchanged update before the normal mutation.
$original = $commands->read_definition( 10 );
profile_native_reset_observations( $database );
$update_before_prepare = $update;
$prepared_update = $commands->prepare_update( $original, $update );
profile_native_assert( $prepared_update === $update_before_prepare, 'Update preparation should return the exact normalized input shape.' );
profile_native_assert( [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ) && [] === $GLOBALS['profile_native_actions'] && [] === $GLOBALS['profile_native_registered_actions'] && [] === $GLOBALS['profile_native_action_registration_events'] && 0 === $GLOBALS['profile_native_deletion_calls'] && $update === $update_before_prepare, 'Update preparation may read native definitions but must not write, invoke save hooks, or alter its input.' );
$member_type_action_fields = [];
$GLOBALS['profile_native_action_handlers']['bp_xprofile_field_set_member_type'] = static function ( BP_XProfile_Field $field ) use ( &$member_type_action_fields ): void {
	$member_type_action_fields[] = [ 'id' => $field->id, 'name' => $field->name, 'cache_unset' => $field->member_types_cache_is_unset() ];
};
$updated = $commands->update_field( $original, $update );
profile_native_assert( is_array( $updated ) && true === $updated['success'] && $updated['field_id'] === 10, 'Supported update should verify root and choices.' );
profile_native_assert( 'Favorite topic' === $database->rows[10]['name'] && 'Updated description' === $database->rows[10]['description'] && 1 === $database->rows[10]['is_required'] && 4 === $database->rows[10]['field_order'], 'Root update should persist exact requested mutable columns.' );
profile_native_assert( isset( $database->rows[11], $database->rows[12] ) && 2 === $database->rows[11]['option_order'] && 1 === $database->rows[12]['option_order'] && 1 === $database->rows[11]['is_default_option'] && 0 === $database->rows[12]['is_default_option'], 'Existing choice IDs, values, and defaults must survive reorder edits.' );
profile_native_assert( 1 === count( array_filter( $database->rows, static fn( array $row ): bool => 10 === (int) $row['parent_id'] && 'Other' === $row['name'] ) ), 'Update should append exactly one new native choice.' );
profile_native_assert( [ 'staff', 'null' ] === $updated['definition']['member_types'] && 'adminsonly' === $updated['definition']['visibility']['default_visibility'] && 'disabled' === $updated['definition']['visibility']['allow_custom_visibility'], 'Update should verify native visibility and member-type metadata.' );
profile_native_assert( [ [ 'id' => 10, 'name' => 'Favorite topic', 'cache_unset' => true ] ] === $member_type_action_fields && 1 === count( array_filter( $GLOBALS['profile_native_actions'], static fn( string $action ): bool => 'bp_xprofile_field_set_member_type' === $action ) ), 'A changed raw restriction should emit the Native singular action once with a fresh field reflecting current values and an unset member-type cache.' );
profile_native_assert( 0 === $GLOBALS['profile_native_set_member_types_calls'] && [ [ 'add', 10, 'field', 'member_type', 'staff' ], [ 'add', 10, 'field', 'member_type', 'null' ] ] === $GLOBALS['profile_native_meta_helper_calls'], 'Restriction changes from an absent raw key should add only the requested target metadata rows and bypass the collapsing Native setter.' );
profile_native_assert( 0 === $GLOBALS['profile_native_deletion_calls'], 'Existing root or choice updates must never invoke native save/delete_children.' );
profile_native_assert( 3 === count( array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ) ), 'Root and each reordered existing choice must use prepared CAS writes.' );
profile_native_assert( in_array( 10, array_column( $GLOBALS['profile_native_cache_deletes'], 0 ), true ) && in_array( 11, array_column( $GLOBALS['profile_native_cache_deletes'], 0 ), true ) && in_array( 12, array_column( $GLOBALS['profile_native_cache_deletes'], 0 ), true ), 'Update should invalidate root and child caches.' );
profile_native_assert( in_array( 'bp_xprofile_groups', $GLOBALS['profile_native_incrementor_resets'], true ) && in_array( 'bp_xprofile_fields_by_name', $GLOBALS['profile_native_incrementor_resets'], true ), 'Update should invalidate field and group incrementors.' );


$database->seed( profile_native_row( 30, 'textbox', 'Exact raw member types' ) );
$GLOBALS['profile_native_meta'][30] = [ 'default_visibility' => [ 'public' ], 'allow_custom_visibility' => [ 'allowed' ], 'member_type' => [ 'null' ] ];
$registered_member_types = $GLOBALS['profile_native_member_types'];
$GLOBALS['profile_native_member_types'] = [];
foreach ( [ [], [ '_none' ], [ 'null' ] ] as $raw_member_types ) {
	$member_type_original = $commands->read_definition( 30 );
	$member_type_update = profile_native_update_request( $member_type_original, $raw_member_types );
	profile_native_reset_observations( $database );
	$member_type_action_fields = [];
	$GLOBALS['profile_native_action_handlers']['bp_xprofile_field_set_member_type'] = static function ( BP_XProfile_Field $field ) use ( &$member_type_action_fields ): void {
		$member_type_action_fields[] = [ 'id' => $field->id, 'name' => $field->name, 'cache_unset' => $field->member_types_cache_is_unset() ];
	};
	$member_type_result = $commands->update_field( $member_type_original, $member_type_update );
	$expected_raw = [] === $raw_member_types ? false : $raw_member_types;
	profile_native_assert( is_array( $member_type_result ) && $raw_member_types === $member_type_result['definition']['member_types'] && $expected_raw === bp_xprofile_get_meta( 30, 'field', 'member_type', false ), 'No-registered-type updates must preserve each exact raw token list: ' . json_encode( $raw_member_types ) );
	profile_native_assert( [ [ 'id' => 30, 'name' => 'Exact raw member types', 'cache_unset' => true ] ] === $member_type_action_fields && 1 === count( array_filter( $GLOBALS['profile_native_actions'], static fn( string $action ): bool => 'bp_xprofile_field_set_member_type' === $action ) ) && 0 === $GLOBALS['profile_native_set_member_types_calls'], 'Each raw-token replacement should emit one Native action on a fresh field without invoking the collapsing setter.' );
	profile_native_assert( in_array( [ 'field_member_types', 'bp_xprofile' ], $GLOBALS['profile_native_cache_deletes'], true ) && in_array( [ 30, 'xprofile_field_meta' ], $GLOBALS['profile_native_cache_deletes'], true ), 'Raw-token writes should clear Native member-type and field metadata caches.' );
	if ( [] === $member_type_original['member_types'] ) {
		profile_native_assert( [] === array_filter( $GLOBALS['profile_native_meta_helper_calls'], static fn( array $call ): bool => 'delete' === $call[0] && 30 === $call[1] && 'field' === $call[2] && 'member_type' === $call[3] ), 'The empty raw list to none transition must skip Native deletion of an absent key.' );
	}
}
$GLOBALS['profile_native_member_types'] = $registered_member_types;

$member_type_original = $commands->read_definition( 30 );
$all_types_and_null = [ 'volunteer', 'staff', 'null' ];
$member_type_update = profile_native_update_request( $member_type_original, $all_types_and_null );
profile_native_reset_observations( $database );
$member_type_result = $commands->update_field( $member_type_original, $member_type_update );
profile_native_assert( is_array( $member_type_result ) && $all_types_and_null === $member_type_result['definition']['member_types'] && $all_types_and_null === bp_xprofile_get_meta( 30, 'field', 'member_type', false ), 'An explicit all-current-types-plus-null list must remain distinguishable from unrestricted metadata and retain its order.' );
profile_native_assert( 1 === count( array_filter( $GLOBALS['profile_native_actions'], static fn( string $action ): bool => 'bp_xprofile_field_set_member_type' === $action ) ) && 0 === $GLOBALS['profile_native_set_member_types_calls'], 'Explicit all-type restrictions should emit one Native action and bypass the lossy setter.' );

$member_type_original = $commands->read_definition( 30 );
$unsorted_member_types = [ 'volunteer', 'staff' ];
$member_type_update = profile_native_update_request( $member_type_original, $unsorted_member_types );
profile_native_reset_observations( $database );
$member_type_result = $commands->update_field( $member_type_original, $member_type_update );
profile_native_assert( is_array( $member_type_result ) && $unsorted_member_types === $member_type_result['definition']['member_types'] && $unsorted_member_types === bp_xprofile_get_meta( 30, 'field', 'member_type', false ), 'An unsorted subset must preserve the exact requested token order.' );
profile_native_assert( 1 === count( array_filter( $GLOBALS['profile_native_actions'], static fn( string $action ): bool => 'bp_xprofile_field_set_member_type' === $action ) ) && 0 === $GLOBALS['profile_native_set_member_types_calls'], 'Unsorted restriction writes should emit one Native action and bypass the lossy setter.' );

$database->seed( profile_native_row( 31, 'textbox', 'Member type failure cases' ) );
$GLOBALS['profile_native_meta'][31] = [ 'default_visibility' => [ 'public' ], 'allow_custom_visibility' => [ 'allowed' ], 'member_type' => [ 'staff' ] ];
$member_type_original = $commands->read_definition( 31 );
$member_type_update = profile_native_update_request( $member_type_original, [ 'volunteer' ] );
profile_native_reset_observations( $database );
$GLOBALS['profile_native_member_type_meta_failure'] = 'delete';
$member_type_delete_failure = $commands->update_field( $member_type_original, $member_type_update );
profile_native_assert( is_wp_error( $member_type_delete_failure ) && 503 === profile_native_status( $member_type_delete_failure ) && [ 'staff' ] === bp_xprofile_get_meta( 31, 'field', 'member_type', false ) && [] === array_filter( $GLOBALS['profile_native_actions'], static fn( string $action ): bool => 'bp_xprofile_field_set_member_type' === $action ), 'A failed Native metadata delete must return a generic uncertain error without firing the action.' );
profile_native_assert( in_array( [ 31, 'xprofile_field_meta' ], $GLOBALS['profile_native_cache_deletes'], true ), 'A failed raw metadata write should invalidate the affected field metadata cache.' );

$member_type_original = $commands->read_definition( 31 );
$member_type_update = profile_native_update_request( $member_type_original, [ 'volunteer', 'staff' ] );
profile_native_reset_observations( $database );
$GLOBALS['profile_native_member_type_meta_failure'] = 'add:staff';
$member_type_add_failure = $commands->update_field( $member_type_original, $member_type_update );
profile_native_assert( is_wp_error( $member_type_add_failure ) && 503 === profile_native_status( $member_type_add_failure ) && [ 'volunteer' ] === bp_xprofile_get_meta( 31, 'field', 'member_type', false ) && [] === array_filter( $GLOBALS['profile_native_actions'], static fn( string $action ): bool => 'bp_xprofile_field_set_member_type' === $action ), 'A partial Native metadata add must return a generic uncertain error without firing the action.' );
profile_native_assert( in_array( [ 31, 'xprofile_field_meta' ], $GLOBALS['profile_native_cache_deletes'], true ), 'A partial raw metadata write should invalidate the affected field metadata cache.' );

$member_type_original = $commands->read_definition( 31 );
$member_type_update = profile_native_update_request( $member_type_original, [ 'staff' ] );
profile_native_reset_observations( $database );
$GLOBALS['profile_native_action_handlers']['bp_xprofile_field_set_member_type'] = static function ( BP_XProfile_Field $field ): void {
	if ( ! $field->member_types_cache_is_unset() ) {
		throw new RuntimeException( 'cached field supplied to action' );
	}
	throw new RuntimeException( 'private member type hook failure' );
};
$member_type_hook_failure = $commands->update_field( $member_type_original, $member_type_update );
profile_native_assert( is_wp_error( $member_type_hook_failure ) && 503 === profile_native_status( $member_type_hook_failure ) && false === str_contains( $member_type_hook_failure->get_error_message(), 'private member type hook failure' ) && [ 'staff' ] === bp_xprofile_get_meta( 31, 'field', 'member_type', false ), 'A throwing Native member-type action must yield a generic uncertain error after metadata replacement.' );
profile_native_assert( 1 === count( array_filter( $GLOBALS['profile_native_actions'], static fn( string $action ): bool => 'bp_xprofile_field_set_member_type' === $action ) ) && in_array( [ 31, 'xprofile_field_meta' ], $GLOBALS['profile_native_cache_deletes'], true ), 'A throwing Native action should be attempted once and leave affected caches invalidated.' );


$choice_mutations = [
	[ 'ID zero', [ 'id' => 0 ], null ],
	[ 'existing ID', [ 'id' => 11 ], 11 ],
	[ 'name', [ 'name' => 'Hook-mutated option' ], null ],
];
foreach ( $choice_mutations as [ $mutation_label, $mutation_properties, $possibly_affected_id ] ) {
	$guard_original = $commands->read_definition( 10 );
	$guard_choices = array_map(
		static fn( array $choice ): array => [ 'id' => $choice['id'], 'value' => $choice['value'], 'order' => $choice['order'] ],
		$guard_original['choices']
	);
	$guard_choices[] = [ 'id' => 0, 'value' => 'Guarded option ' . $mutation_label, 'order' => count( $guard_choices ) + 1 ];
	$guard_update = [
		'name' => $guard_original['name'],
		'description' => $guard_original['description'],
		'native_required' => $guard_original['native_required'],
		'order' => $guard_original['order'],
		'choices' => $guard_choices,
		'visibility' => $guard_original['visibility'],
		'member_types' => $guard_original['member_types'],
	];
	profile_native_reset_observations( $database );
	$before_rows = $database->rows;
	$choice_mutation_callback = static function ( object $field ) use ( $mutation_properties ): void {
		if ( 'option' === $field->type ) {
			foreach ( $mutation_properties as $property => $value ) {
				$field->{$property} = $value;
			}
		}
	};
	$GLOBALS['profile_native_action_handlers']['xprofile_field_before_save'] = $choice_mutation_callback;
	$guarded_choice = $commands->update_field( $guard_original, $guard_update );
	profile_native_assert( is_wp_error( $guarded_choice ) && 503 === profile_native_status( $guarded_choice ), 'A new option mutation by a before-save callback must fail generically: ' . $mutation_label );
	if ( null !== $possibly_affected_id ) {
		profile_native_assert( $database->rows[ $possibly_affected_id ] === $before_rows[ $possibly_affected_id ], 'The option guard must preserve an existing row when a callback supplies its ID.' );
	}
	profile_native_assert( [] === $database->native_insert_events && 0 === $GLOBALS['profile_native_deletion_calls'] && [] === ( $GLOBALS['profile_native_registered_actions']['xprofile_field_before_save'] ?? [] ), 'The option guard must abort before native save or delete_children and remove its callback.' );
	profile_native_assert( $GLOBALS['profile_native_action_handlers']['xprofile_field_before_save'] === $choice_mutation_callback && true === $GLOBALS['profile_native_action_removal_events'][0][3], 'Option guard cleanup must preserve baseline native callbacks.' );
	$database->rows = $before_rows;
}

$nested_original = $commands->read_definition( 10 );
$nested_input = [
	'name' => $nested_original['name'],
	'description' => $nested_original['description'],
	'native_required' => $nested_original['native_required'],
	'order' => $nested_original['order'],
	'choices' => array_map( static fn( array $choice ): array => [ 'id' => $choice['id'], 'value' => $choice['value'], 'order' => $choice['order'] ], $nested_original['choices'] ),
	'visibility' => $nested_original['visibility'],
	'member_types' => $nested_original['member_types'],
];
$nested_child_id = max( array_keys( $database->rows ) ) + 1;
$database->seed( profile_native_row( $nested_child_id, 'option', 'Nested child', [ 'parent_id' => 11, 'option_order' => 1 ] ) );
profile_native_reset_observations( $database );
$nested_result = $commands->update_field( $nested_original, $nested_input );
profile_native_assert( is_wp_error( $nested_result ) && 400 === profile_native_status( $nested_result ) && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ) && [] === $GLOBALS['profile_native_actions'], 'Nested native children must block updates before hooks or writes.' );
unset( $database->rows[ $nested_child_id ] );

$database->seed( profile_native_row( 40, 'wp-textbox', 'Backed text' ) );
$database->seed( profile_native_row( 41, 'unknown_native_kind', 'Unknown type' ) );
$backed_definition = $commands->read_definition( 40 );
$unknown_definition = $commands->read_definition( 41 );
profile_native_assert( is_array( $backed_definition ) && 'user_url' === $backed_definition['wp_user_key'] && is_array( $unknown_definition ) && 'unknown_native_kind' === $unknown_definition['native_type'], 'WordPress-backed and unknown native types remain definition-readable.' );
$backed_input = [
	'name' => $backed_definition['name'],
	'description' => $backed_definition['description'],
	'native_required' => $backed_definition['native_required'],
	'order' => $backed_definition['order'],
	'choices' => [],
	'visibility' => $backed_definition['visibility'],
	'member_types' => $backed_definition['member_types'],
];
profile_native_reset_observations( $database );
$backed_update = $commands->update_field( $backed_definition, $backed_input );
profile_native_assert( is_wp_error( $backed_update ) && 400 === profile_native_status( $backed_update ) && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ), 'WordPress-backed types must stay read-only.' );

$invalid_update_base = [
	'name' => 'Favorite topic',
	'description' => 'Updated description',
	'native_required' => true,
	'order' => 4,
	'choices' => array_map( static fn( array $choice ): array => [ 'id' => $choice['id'], 'value' => $choice['value'], 'order' => $choice['order'] ], $updated['definition']['choices'] ),
	'visibility' => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'disabled' ],
	'member_types' => [ 'staff', 'null' ],
];
$current_definition = $updated['definition'];
$invalid_update_cases = [];
$removed = $invalid_update_base;
array_pop( $removed['choices'] );
$invalid_update_cases['remove existing choice'] = $removed;
$renamed = $invalid_update_base;
$renamed['choices'][0]['value'] = 'Renamed option';
$invalid_update_cases['rename existing choice'] = $renamed;
$foreign = $invalid_update_base;
$foreign['choices'][0]['id'] = 9999;
$invalid_update_cases['foreign choice ID'] = $foreign;
$bad_order = $invalid_update_base;
$bad_order['choices'][1]['order'] = $bad_order['choices'][0]['order'];
$invalid_update_cases['duplicate choice order'] = $bad_order;
$bad_member_type = $invalid_update_base;
$bad_member_type['member_types'] = [ '_none', 'staff' ];
$invalid_update_cases['mixed none restriction'] = $bad_member_type;
$bad_visibility = $invalid_update_base;
$bad_visibility['visibility']['default_visibility'] = 'not-a-native-level';
$invalid_update_cases['unregistered visibility'] = $bad_visibility;
$changed_type = $invalid_update_base;
$changed_type['native_type'] = 'textbox';
$invalid_update_cases['type conversion'] = $changed_type;
foreach ( $invalid_update_cases as $label => $input ) {
	profile_native_reset_observations( $database );
	$result = $commands->update_field( $current_definition, $input );
	profile_native_assert( is_wp_error( $result ) && 400 === profile_native_status( $result ), 'Invalid update should return 400: ' . $label );
	profile_native_assert( [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ) && [] === $database->native_insert_events && [] === $GLOBALS['profile_native_actions'], 'Invalid update must stop before hooks or writes: ' . $label );
}

$protected_id = 30;
$database->seed( profile_native_row( $protected_id, 'textbox', 'Protected', [ 'can_delete' => 0 ] ) );
$protected = $commands->read_definition( $protected_id );
$protected_update = [
	'name' => 'Protected',
	'description' => '',
	'native_required' => true,
	'order' => 1,
	'choices' => [],
	'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
	'member_types' => [],
];
profile_native_reset_observations( $database );
$protected_result = $commands->update_field( $protected, $protected_update );
profile_native_assert( is_wp_error( $protected_result ) && 400 === profile_native_status( $protected_result ) && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ), 'Protected required state must not be changed.' );

$stale = $commands->read_definition( 10 );
$database->rows[10]['description'] = 'changed concurrently';
profile_native_reset_observations( $database );
$stale_result = $commands->update_field( $stale, $update );
profile_native_assert( is_wp_error( $stale_result ) && 409 === profile_native_status( $stale_result ) && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ) && [] === $GLOBALS['profile_native_actions'], 'Stale originals must conflict before hooks or effects.' );
$database->rows[10]['description'] = 'Updated description';

$database->fail_select = true;
$read_error = $commands->read_definition( 10 );
profile_native_assert( is_wp_error( $read_error ) && 503 === profile_native_status( $read_error ), 'Database read failures must return generic 503.' );
$database->fail_select = false;

$filter_failure_original = $commands->read_definition( 10 );
$failure_update = [
	'name' => 'Favorite follow-up',
	'description' => 'Verified update target',
	'native_required' => true,
	'order' => 5,
	'choices' => array_map( static fn( array $choice ): array => [ 'id' => $choice['id'], 'value' => $choice['value'], 'order' => $choice['order'] ], $filter_failure_original['choices'] ),
	'visibility' => $filter_failure_original['visibility'],
	'member_types' => $filter_failure_original['member_types'],
];
profile_native_reset_observations( $database );
$GLOBALS['profile_native_filters']['xprofile_field_name_before_save'] = static function() {
	throw new RuntimeException( 'private filter message' );
};
$filter_failure = $commands->update_field( $filter_failure_original, $failure_update );
profile_native_assert( is_wp_error( $filter_failure ) && 503 === profile_native_status( $filter_failure ) && false === str_contains( $filter_failure->get_error_message(), 'private filter message' ) && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ), 'Filter exceptions must become generic uncertain errors without writes or raw exception text.' );

$hook_failure_original = $commands->read_definition( 10 );
$failure_update['choices'] = array_map( static fn( array $choice ): array => [ 'id' => $choice['id'], 'value' => $choice['value'], 'order' => $choice['order'] ], $hook_failure_original['choices'] );
$failure_update['name'] = 'Favorite hook follow-up';
$failure_update['order'] = 6;
profile_native_reset_observations( $database );
$GLOBALS['profile_native_action_handlers']['xprofile_field_before_save'] = static function( object $field ): void {
	$field->group_id = 2;
};
$hook_failure = $commands->update_field( $hook_failure_original, $failure_update );
profile_native_assert( is_wp_error( $hook_failure ) && 503 === profile_native_status( $hook_failure ) && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ), 'A native before-save hook that mutates protected columns must fail closed before CAS.' );

$database_failure_original = $commands->read_definition( 10 );
$failure_update['choices'] = array_map( static fn( array $choice ): array => [ 'id' => $choice['id'], 'value' => $choice['value'], 'order' => $choice['order'] ], $database_failure_original['choices'] );
$failure_update['name'] = 'Favorite database follow-up';
$failure_update['order'] = 7;
profile_native_reset_observations( $database );
$database->fail_update = true;
$database_failure = $commands->update_field( $database_failure_original, $failure_update );
profile_native_assert( is_wp_error( $database_failure ) && 503 === profile_native_status( $database_failure ) && 0 === $GLOBALS['profile_native_deletion_calls'], 'CAS database errors must be generic uncertain failures without native deletion.' );
$database->fail_update = false;

$readback_original = $commands->read_definition( 10 );
$failure_update['choices'] = array_map( static fn( array $choice ): array => [ 'id' => $choice['id'], 'value' => $choice['value'], 'order' => $choice['order'] ], $readback_original['choices'] );
$failure_update['name'] = 'Favorite readback target';
$failure_update['order'] = 8;
profile_native_reset_observations( $database );
$GLOBALS['profile_native_post_update_mutation'] = static function( Profile_Native_Test_DB $db, int $id ): void {
	if ( 10 === $id ) {
		$db->rows[ $id ]['name'] = 'unverified concurrent value';
	}
};
$readback_failure = $commands->update_field( $readback_original, $failure_update );
profile_native_assert( is_wp_error( $readback_failure ) && 503 === profile_native_status( $readback_failure ) && 'profile_native_uncertain' === $readback_failure->get_error_code(), 'Changed post-write readback must be reported as an uncertain outcome.' );
$GLOBALS['profile_native_post_update_mutation'] = null;
$database->rows[10]['name'] = 'Favorite topic';

profile_native_reset_observations( $database );
$false_positive_id = 9888;
$GLOBALS['profile_native_save_false_positive_id'] = $false_positive_id;
$false_positive = $commands->create_field( [
	'group_id' => 1,
	'native_type' => 'textbox',
	'name' => 'False-positive save',
	'description' => '',
	'order' => 8,
	'choices' => [],
] );
profile_native_assert( is_wp_error( $false_positive ) && 503 === profile_native_status( $false_positive ) && $false_positive_id === ( $false_positive->get_error_data()['field_id'] ?? null ) && ! isset( $database->rows[ $false_positive_id ] ), 'A native save false-positive without a row must not be accepted as creation.' );
profile_native_assert( false === str_contains( $false_positive->get_error_message(), 'synthetic' ), 'Uncertain errors must not leak database or exception details.' );

$not_found = $commands->read_definition( 987654 );
profile_native_assert( is_wp_error( $not_found ) && 404 === profile_native_status( $not_found ), 'Missing root fields should return 404.' );

// BuddyPress's real wp_filter_kses callbacks return slashed name/help text.
profile_native_reset_observations( $database );
$GLOBALS['profile_native_filters']['xprofile_field_name_before_save'] = static fn( string $value ): string => addslashes( wp_kses_normalize_entities( stripslashes( $value ) ) );
$GLOBALS['profile_native_filters']['xprofile_field_description_before_save'] = $GLOBALS['profile_native_filters']['xprofile_field_name_before_save'];
$database->seed( profile_native_row( 900, 'selectbox', 'IARF Member Organisation' ) );
$database->seed( profile_native_row( 901, 'option', 'De Remonstrantse Broederschap', [ 'parent_id' => 900, 'option_order' => 1 ] ) );
$database->seed( profile_native_row( 902, 'option', 'Free Congregation of Sauk County', [ 'parent_id' => 900, 'option_order' => 2 ] ) );
$sentinel_value = "I'm not a member, I was invited to join the Community";
$database->seed( profile_native_row( 903, 'option', addslashes( $sentinel_value ), [ 'parent_id' => 900, 'option_order' => 3 ] ) );
$transport_original = $commands->read_definition( 900 );
$transport_update = profile_native_update_request( $transport_original, $transport_original['member_types'] );
foreach ( $transport_update['choices'] as &$transport_choice ) {
	if ( $transport_choice['order'] >= 2 ) ++$transport_choice['order'];
}
unset( $transport_choice );
$transport_update['choices'][] = [ 'id' => 0, 'value' => 'European Unitarian Universalists (EUU)', 'order' => 2 ];
$transport_result = $commands->update_field( $transport_original, $transport_update );
profile_native_assert( is_array( $transport_result ) && true === $transport_result['success'], 'Inserting EUU before existing quoted sentinel choices must accept BuddyPress filter escaping.' );
$transport_after = $commands->read_definition( 900 );
$transport_by_id = array_column( $transport_after['choices'], null, 'id' );
foreach ( $transport_original['choices'] as $transport_choice ) {
	profile_native_assert( $transport_by_id[ $transport_choice['id'] ]['value'] === $transport_choice['value'] && $transport_by_id[ $transport_choice['id'] ]['default'] === $transport_choice['default'], 'Reordering with native escaping preserves every existing choice ID, value and default.' );
}
profile_native_assert( $database->rows[903]['name'] === addslashes( $sentinel_value ) && $transport_by_id[903]['order'] === 4, 'Reordering a quoted option changes its order without rewriting its stored name.' );

$quoted_creation = $commands->create_field( [
	'group_id' => 1,
	'native_type' => 'selectbox',
	'name' => "Members' organisations",
	'description' => "Select your organisation's name",
	'order' => 9,
	'choices' => [ [ 'value' => "O'Brien Fellowship" ] ],
] );
profile_native_assert( is_array( $quoted_creation ) && $quoted_creation['definition']['name'] === "Members' organisations" && $quoted_creation['definition']['choices'][0]['value'] === "O'Brien Fellowship", 'Native creation guards accept transport escaping while requiring exact canonical field and choice text.' );
$quoted_update = profile_native_update_request( $quoted_creation['definition'], $quoted_creation['definition']['member_types'] );
$quoted_update['description'] = "Choose your organisation's name";
$quoted_result = $commands->update_field( $quoted_creation['definition'], $quoted_update );
profile_native_assert( is_array( $quoted_result ) && $quoted_result['definition']['description'] === $quoted_update['description'], 'Quoted labels and help text survive a native update without added backslashes.' );
$quoted_noop = $commands->update_field( $quoted_result['definition'], $quoted_update );
profile_native_assert( is_array( $quoted_noop ) && $quoted_noop['definition']['name'] === "Members' organisations", 'A zero-row CAS readback accepts the same escaped native text representation.' );

// Text with & passes BuddyPress's wp_filter_kses, which stores a bare ampersand as &amp;.
profile_native_reset_observations( $database );
$GLOBALS['profile_native_filters']['xprofile_field_name_before_save'] = $GLOBALS['profile_native_filters']['xprofile_field_description_before_save'] = static fn( string $value ): string => addslashes( wp_kses_normalize_entities( stripslashes( $value ) ) );
$ampersand_creation = $commands->create_field( [
	'group_id' => 1,
	'native_type' => 'selectbox',
	'name' => 'Phone & apps',
	'description' => 'Arts & Culture, and the rest',
	'order' => 10,
	'choices' => [ [ 'value' => 'Arts & Culture' ] ],
] );
$ampersand_stored = array_column( $database->rows, 'name' );
profile_native_assert( is_array( $ampersand_creation ) && in_array( 'Phone &amp; apps', $ampersand_stored, true ) && in_array( 'Arts &amp; Culture', $ampersand_stored, true ), 'Native creation accepts a name and an option with & once BuddyPress has encoded them.' );
$ampersand_update = profile_native_update_request( $ampersand_creation['definition'], $ampersand_creation['definition']['member_types'] );
$ampersand_update['name'] = 'Phone & apps (updated)';
$ampersand_result = $commands->update_field( $ampersand_creation['definition'], $ampersand_update );
profile_native_assert( is_array( $ampersand_result ) && in_array( 'Phone &amp; apps (updated)', array_column( $database->rows, 'name' ), true ), 'Renaming a field to text with & is accepted and stored in the same encoded form.' );

$database->seed( profile_native_row( 50, 'wp-biography', 'Biography' ) );
$database->seed( profile_native_row( 51, 'wp-textbox', 'Website' ) );
$GLOBALS['profile_native_meta'][51] = [ 'default_visibility' => [ 'adminsonly' ], 'allow_custom_visibility' => [ 'allowed' ] ];
unset( $GLOBALS['profile_native_meta'][50] );
$biography = $commands->read_definition( 50 );
profile_native_assert( is_array( $biography ) && 'wp-biography' === $biography['native_type'] && 'description' === $biography['wp_user_key'] && [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] === $biography['visibility'], 'A biography without stored meta must read as public and fixed.' );
$textbox = $commands->read_definition( 51 );
profile_native_assert( is_array( $textbox ) && [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] === $textbox['visibility'], 'A wp-textbox must stay public and fixed whatever meta is stored.' );
$GLOBALS['profile_native_meta'][50] = [ 'default_visibility' => [ 'friends' ], 'allow_custom_visibility' => [ 'allowed' ] ];
$biography = $commands->read_definition( 50 );
profile_native_assert( is_array( $biography ) && [ 'default_visibility' => 'friends', 'allow_custom_visibility' => 'allowed' ] === $biography['visibility'], 'A biography must read its stored visibility settings.' );
$GLOBALS['profile_native_meta'][50] = [ 'default_visibility' => [ 'mystery' ], 'allow_custom_visibility' => [ 'sometimes' ] ];
$biography = $commands->read_definition( 50 );
profile_native_assert( is_array( $biography ) && [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] === $biography['visibility'], 'A biography must fall back from unknown stored visibility values.' );
$GLOBALS['profile_native_meta'][50] = [ 'default_visibility' => [ 'loggedin' ], 'allow_custom_visibility' => [ 'disabled' ] ];
$biography = $commands->read_definition( 50 );

$request = profile_native_update_request( $biography, $biography['member_types'] );
$request['visibility']['default_visibility'] = 'adminsonly';
profile_native_reset_observations( $database );
$prepared = $commands->prepare_update( $biography, $request );
profile_native_assert( is_array( $prepared ) && 'adminsonly' === $prepared['visibility']['default_visibility'], 'A biography visibility-only update must prepare.' );
$saved = $commands->update_field( $biography, $request );
profile_native_assert( is_array( $saved ) && true === $saved['success'] && [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'disabled' ] === $saved['definition']['visibility'], 'Saving the biography default visibility must verify readback.' );
profile_native_assert( 'adminsonly' === bp_xprofile_get_meta( 50, 'field', 'default_visibility' ) && 'disabled' === bp_xprofile_get_meta( 50, 'field', 'allow_custom_visibility' ), 'Saving the biography default visibility must write only that meta.' );
profile_native_assert( [ [ 50, 'default_visibility', 'adminsonly' ] ] === $GLOBALS['profile_native_meta_update_calls'] && [] === $GLOBALS['profile_native_actions'] && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ), 'A biography visibility update must skip row, choice, member-type and save hooks.' );

$biography = $commands->read_definition( 50 );
$request = profile_native_update_request( $biography, $biography['member_types'] );
$request['visibility']['allow_custom_visibility'] = 'allowed';
profile_native_reset_observations( $database );
$saved = $commands->update_field( $biography, $request );
profile_native_assert( is_array( $saved ) && true === $saved['success'] && [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ] === $saved['definition']['visibility'], 'Unlocking the biography must verify readback.' );
profile_native_assert( [ [ 50, 'allow_custom_visibility', 'allowed' ] ] === $GLOBALS['profile_native_meta_update_calls'] && [] === $GLOBALS['profile_native_actions'] && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ), 'Unlocking the biography must write only the custom-visibility meta.' );

$biography = $commands->read_definition( 50 );
foreach ( [
	'name' => [ 'name' => 'Changed biography' ],
	'description' => [ 'description' => 'Changed help' ],
	'native_required' => [ 'native_required' => true ],
	'order' => [ 'order' => 9 ],
	'choices' => [ 'choices' => [ [ 'id' => 0, 'value' => 'Choice', 'order' => 1 ] ] ],
	'member_types' => [ 'member_types' => [ 'staff' ] ],
] as $label => $changes ) {
	$request = profile_native_update_request( $biography, $biography['member_types'] );
	$request['visibility']['default_visibility'] = 'public';
	foreach ( $changes as $key => $value ) $request[ $key ] = $value;
	$before_meta = $GLOBALS['profile_native_meta'][50];
	profile_native_reset_observations( $database );
	$prepared = $commands->prepare_update( $biography, $request );
	profile_native_assert( is_wp_error( $prepared ) && 400 === profile_native_status( $prepared ) && 'profile_native_invalid_definition' === $prepared->get_error_code(), 'A biography ' . $label . ' change must be refused during preparation.' );
	$result = $commands->update_field( $biography, $request );
	profile_native_assert( is_wp_error( $result ) && 400 === profile_native_status( $result ) && 'profile_native_invalid_definition' === $result->get_error_code(), 'A biography ' . $label . ' change must be refused.' );
	profile_native_assert( $before_meta === $GLOBALS['profile_native_meta'][50] && [] === $GLOBALS['profile_native_meta_update_calls'] && [] === $GLOBALS['profile_native_actions'] && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ), 'A refused biography ' . $label . ' change must write nothing.' );
}

$request = profile_native_update_request( $biography, $biography['member_types'] );
$request['visibility']['default_visibility'] = 'not-a-native-level';
profile_native_reset_observations( $database );
$invalid_level = $commands->update_field( $biography, $request );
profile_native_assert( is_wp_error( $invalid_level ) && 400 === profile_native_status( $invalid_level ) && [] === $GLOBALS['profile_native_meta_update_calls'], 'A biography visibility level must still be checked against the registry.' );

$stale_biography = $biography;
$GLOBALS['profile_native_meta'][50]['default_visibility'] = [ 'public' ];
$request = profile_native_update_request( $stale_biography, $stale_biography['member_types'] );
$request['visibility']['allow_custom_visibility'] = 'disabled';
profile_native_reset_observations( $database );
$stale_result = $commands->update_field( $stale_biography, $request );
profile_native_assert( is_wp_error( $stale_result ) && 409 === profile_native_status( $stale_result ) && [] === $GLOBALS['profile_native_meta_update_calls'] && [] === array_filter( $database->queries, static fn( array $query ): bool => 'write' === $query[0] ), 'A stale biography revision must be refused without writing.' );

foreach ( $database->queries as [ $kind, $query ] ) {
	profile_native_assert( str_starts_with( $query, 'SELECT ' ) || str_starts_with( $query, 'UPDATE ' ), 'Only definition SELECT and prepared CAS UPDATE statements are permitted.' );
	profile_native_assert( ! preg_match( '/\b(?:DELETE|INSERT|CREATE|ALTER|DROP|BEGIN|COMMIT|ROLLBACK)\b/i', $query ), 'Command database statements must not delete, insert directly, use DDL, or manage transactions.' );
}
profile_native_assert( 0 === $GLOBALS['profile_native_deletion_calls'] && 0 === $GLOBALS['profile_native_value_reads'] && 0 === $GLOBALS['profile_native_user_reads'] && 0 === $GLOBALS['profile_native_user_meta_reads'] && 0 === $GLOBALS['profile_native_relationship_reads'] && 0 === $GLOBALS['profile_native_option_writes'] && 0 === $GLOBALS['profile_native_external_calls'], 'Commands must not delete existing rows or access values, account state, options, or external services.' );

echo "profile native field commands fixtures passed\n";
