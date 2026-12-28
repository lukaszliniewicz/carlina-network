<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-visibility.php';

/**
 * Adapts BuddyPress xProfile definitions and canonical values to the profile
 * configuration and validation contracts.
 */
final class IARF_BuddyPress_Field_Adapter {
	/** @var object|null */
	private $database;

	/**
	 * Run a Native xProfile operation without leaking its transient WordPress
	 * field-type setter callbacks into later reads or writes.
	 */
	public static function with_native_wordpress_setters( callable $operation ): mixed {
		$hook = 'bp_xprofile_set_field_data_pre_save';
		$before = self::native_wordpress_setter_callbacks( $hook );
		$existing = [];
		foreach ( $before as $callback ) {
			$existing[ $callback['priority'] ][ $callback['id'] ] = true;
		}

		try {
			return $operation();
		} finally {
			try {
				$current = self::native_wordpress_setter_callbacks( $hook );
				foreach ( $current as $callback ) {
					if ( self::is_native_wordpress_setter_callback( $callback )
						&& ! isset( $existing[ $callback['priority'] ][ $callback['id'] ] )
					) {
						if ( ! function_exists( 'remove_filter' ) ) {
							throw new RuntimeException( 'Native profile setter callbacks could not be restored.' );
						}
						remove_filter( $hook, $callback['function'], $callback['priority'] );
					}
				}

				$remaining = self::native_wordpress_setter_callbacks( $hook );
				foreach ( $remaining as $callback ) {
					if ( self::is_native_wordpress_setter_callback( $callback )
						&& ! isset( $existing[ $callback['priority'] ][ $callback['id'] ] )
					) {
						throw new RuntimeException( 'Native profile setter callbacks could not be restored.' );
					}
				}
			} catch ( Throwable $error ) {
				throw new RuntimeException( 'Native profile setter callbacks could not be restored.' );
			}
		}
	}

	/** @return array<int, array{id: string, priority: int, function: mixed, accepted_args: int}> */
	private static function native_wordpress_setter_callbacks( string $hook ): array {
		global $wp_filter;
		if ( ! isset( $wp_filter ) ) {
			return [];
		}
		if ( ! is_array( $wp_filter ) ) {
			throw new RuntimeException( 'Native profile setter callbacks could not be inspected.' );
		}
		if ( ! array_key_exists( $hook, $wp_filter ) ) {
			return [];
		}

		$registered = $wp_filter[ $hook ];
		if ( is_object( $registered ) && isset( $registered->callbacks ) && is_array( $registered->callbacks ) ) {
			$groups = $registered->callbacks;
		} elseif ( is_array( $registered ) ) {
			$groups = $registered;
		} else {
			throw new RuntimeException( 'Native profile setter callbacks could not be inspected.' );
		}

		$callbacks = [];
		foreach ( $groups as $priority => $entries ) {
			if ( ! is_int( $priority ) || ! is_array( $entries ) ) {
				throw new RuntimeException( 'Native profile setter callbacks could not be inspected.' );
			}
			foreach ( $entries as $id => $entry ) {
				$callback = self::normalized_native_wordpress_setter_callback( $id, $priority, $entry );
				if ( null === $callback ) {
					throw new RuntimeException( 'Native profile setter callbacks could not be inspected.' );
				}
				$callbacks[] = $callback;
			}
		}

		return $callbacks;
	}

	/** @return array{id: string, priority: int, function: mixed, accepted_args: int}|null */
	private static function normalized_native_wordpress_setter_callback( mixed $id, mixed $priority, mixed $entry ): ?array {
		if ( ( ! is_int( $id ) && ! is_string( $id ) ) || ! is_int( $priority ) || ! is_array( $entry )
			|| ! array_key_exists( 'function', $entry ) || ! array_key_exists( 'accepted_args', $entry )
			|| ! is_int( $entry['accepted_args'] )
		) {
			return null;
		}

		return [
			'id' => (string) $id,
			'priority' => $priority,
			'function' => $entry['function'],
			'accepted_args' => $entry['accepted_args'],
		];
	}

	/** @param array{id: string, priority: int, function: mixed, accepted_args: int} $callback */
	private static function is_native_wordpress_setter_callback( array $callback ): bool {
		return 10 === $callback['priority'] && 2 === $callback['accepted_args']
			&& is_array( $callback['function'] ) && array_is_list( $callback['function'] ) && 2 === count( $callback['function'] )
			&& is_object( $callback['function'][0] )
			&& $callback['function'][0] instanceof BP_XProfile_Field_Type_WordPress
			&& 'set_field_value' === $callback['function'][1];
	}

	/**
	 * The optional database is intended for deterministic fixtures. Production
	 * reads use the current WordPress database.
	 *
	 * @param object|null $database Optional wpdb-shaped database.
	 */
	public function __construct( $database = null ) {
		$this->database = $database;
	}

	/**
	 * Read all unscoped definitions without member values.
	 *
	 * @return array|WP_Error
	 */
	public function read_definitions(): array|WP_Error {
		if ( ! function_exists( 'bp_xprofile_get_groups' ) || ! function_exists( 'bp_xprofile_get_field_types' ) || ! function_exists( 'xprofile_get_field' ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}

		try {
			$groups = bp_xprofile_get_groups(
				[
					'user_id'                => 0,
					'member_type'            => false,
					'fetch_fields'           => false,
					'fetch_field_data'       => false,
					'fetch_visibility_level' => false,
					'update_meta_cache'      => true,
					'hide_empty_groups'      => false,
					'hide_empty_fields'      => false,
				]
			);
			if ( is_wp_error( $groups ) || ! is_array( $groups ) ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}

			$type_map = bp_xprofile_get_field_types();
			if ( ! is_array( $type_map ) ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}

			$group_rows = [];
			$group_ids = [];
			foreach ( $groups as $group ) {
				if ( ! is_object( $group ) || ! isset( $group->id, $group->name ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
				}
				$group_id = $this->positive_integer( $group->id );
				if ( null === $group_id || array_key_exists( $group_id, $group_rows ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
				}
				$group_order = $this->integer( $group->group_order ?? 0 );
				if ( null === $group_order || ! is_string( $group->name ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
				}

				$group_rows[ $group_id ] = [
					'id' => $group_id,
					'name' => $group->name,
					'order' => $group_order,
					'fields' => [],
				];
				$group_ids[] = $group_id;
			}

			$root_fields = $this->read_root_field_rows( $group_ids );
			if ( is_wp_error( $root_fields ) ) {
				return $root_fields;
			}
			$field_ids = [];
			foreach ( $group_rows as $group_id => &$group_row ) {
				$group_row['fields'] = $root_fields[ $group_id ] ?? [];
				foreach ( $group_row['fields'] as $row ) {
					$field_ids[] = (int) $row->id;
				}
			}
			unset( $group_row );

			if ( ! function_exists( 'bp_xprofile_update_meta_cache' ) ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
			$meta_cache = $this->prime_field_meta_cache( $field_ids );
			if ( is_wp_error( $meta_cache ) ) {
				return $meta_cache;
			}

			$flat = [];
			foreach ( $group_rows as $group_id => $group_row ) {
				foreach ( $group_row['fields'] as $row ) {
					$field_id = (int) $row->id;
					$field = $this->get_field( $field_id );
					if ( is_wp_error( $field ) ) {
						return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
					}
					if ( ! is_object( $field ) || $this->positive_integer( $field->id ?? null ) !== $field_id || $this->positive_integer( $field->group_id ?? null ) !== (int) $group_id || 0 !== $this->integer( $field->parent_id ?? null ) ) {
						return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
					}
					$field_order = $this->integer( $field->field_order ?? null );
					if ( null === $field_order || ! is_string( $field->type ?? null ) || ! is_string( $field->name ?? null ) || ! is_string( $field->description ?? null ) ) {
						return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
					}
					$raw_type = $field->type;
					$registered = array_key_exists( $raw_type, $type_map );
					$type_object = $field->type_obj ?? null;
					if ( $registered && ! is_object( $type_object ) && function_exists( 'bp_xprofile_create_field_type' ) ) {
						$type_object = self::with_native_wordpress_setters(
							static fn() => bp_xprofile_create_field_type( $raw_type )
						);
					}
					if ( $registered && ! is_object( $type_object ) ) {
						return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
					}

					$flat[] = [
						'field'        => $field,
						'group_id'     => (int) $group_id,
						'group_name'   => $group_row['name'],
						'group_order'  => $group_row['order'],
						'field_id'     => $field_id,
						'field_order'  => $field_order,
						'native_type'  => $raw_type,
						'type_object'  => $type_object,
						'registered'   => $registered,
						'member_types' => null,
						'visibility'   => null,
						'wp_user_key'  => null,
					];
				}
			}

			foreach ( $flat as &$entry ) {
				$member_types = $this->raw_member_types( $entry['field_id'] );
				if ( is_wp_error( $member_types ) ) {
					return $member_types;
				}
				$visibility = $this->visibility_projection( $entry['field'] );
				if ( is_wp_error( $visibility ) ) {
					return $visibility;
				}
				$entry['member_types'] = $member_types;
				$entry['visibility'] = $visibility;
				$entry['wp_user_key'] = $entry['registered'] ? $this->safe_wp_user_key( $entry['type_object'], $entry['native_type'] ) : null;
			}
			unset( $entry );

			$choices = $this->read_choices( $flat );
			if ( is_wp_error( $choices ) ) {
				return $choices;
			}

			$definitions = [];
			$signature_metadata = [];
			foreach ( $flat as $entry ) {
				$field = $entry['field'];
				if ( ! method_exists( $field, 'get_field_type_supports' ) || ! property_exists( $field, 'can_delete' ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
				}
				$capabilities = $field->get_field_type_supports();
				if ( ! is_array( $capabilities ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
				}
				foreach ( $capabilities as $capability => $supported ) {
					if ( ! is_string( $capability ) || ! is_bool( $supported ) ) {
						return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
					}
				}
				$can_delete = $field->can_delete;
				if ( ! is_bool( $can_delete ) && ! in_array( $can_delete, [ 0, 1, '0', '1' ], true ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
				}
				$capabilities = $this->sort_map( $capabilities );
				$supports_required = $entry['registered']
					&& method_exists( $field, 'field_type_supports' )
					&& (bool) $field->field_type_supports( 'required' );
				$supports_options = $entry['registered']
					&& isset( $entry['type_object']->supports_options )
					&& is_bool( $entry['type_object']->supports_options )
					&& $entry['type_object']->supports_options;
				$definition = [
					'source' => [ 'provider' => 'buddypress', 'field_id' => $entry['field_id'] ],
					'name' => $field->name,
					'description' => $field->description,
					'group' => [ 'id' => $entry['group_id'], 'name' => $entry['group_name'], 'order' => $entry['group_order'] ],
					'order' => $entry['field_order'],
					'native_type' => $entry['native_type'],
					'kind' => $this->definition_kind( $entry ),
					'native_required' => ! empty( $field->is_required ),
					'supports_required' => $supports_required,
					'supports_options' => $supports_options,
					'choices' => $supports_options ? ( $choices[ $entry['field_id'] ] ?? [] ) : [],
					'visibility' => $entry['visibility'],
					'member_types' => $entry['member_types'],
					'wp_user_key' => $entry['wp_user_key'],
				];
				$definitions[] = $definition;
				$signature_metadata[] = [
					'definition' => $definition,
					'management' => [
						'can_delete'          => (bool) $can_delete,
						'field_type_supports' => $capabilities,
					],
				];
			}

			$signature_json = json_encode( $signature_metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
			if ( ! is_string( $signature_json ) ) {
				return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
			}

			return [ 'fields' => $definitions, 'native_signature' => hash( 'sha256', $signature_json ) ];
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
	}

	/**
	 * Read one canonical value for an explicit owner.
	 *
	 * @return mixed|WP_Error
	 */
	public function read_value( int $field_id, int $user_id ): mixed {
		if ( $field_id <= 0 || $user_id <= 0 || ! function_exists( 'get_userdata' ) || ! get_userdata( $user_id ) ) {
			return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 404 );
		}
		$field = $this->get_field( $field_id );
		if ( is_wp_error( $field ) ) {
			return $field;
		}
		if ( ! is_string( $field->type ) ) {
			return $this->error( 'profile_field_type_unavailable', 'Profile field type is unavailable.', 503 );
		}
		$type_object = $this->checked_type_object( $field );
		if ( is_wp_error( $type_object ) ) {
			return $type_object;
		}
		$has_wp_backing = $this->has_wp_user_key( $type_object );
		if ( $has_wp_backing || $this->is_wordpress_backed_type( $field->type ) ) {
			$wp_user_key = $this->safe_wp_user_key( $type_object, $field->type );
			if ( null === $wp_user_key || ! is_object( $type_object ) || ! method_exists( $type_object, 'get_field_value' ) ) {
				return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
			}
			if ( 'user_url' === $wp_user_key ) {
				if ( ! function_exists( 'bp_displayed_user_id' ) ) {
					return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
				}
				try {
					$displayed_user_id = bp_displayed_user_id();
				} catch ( Throwable $error ) {
					return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
				}
				if ( ! is_int( $displayed_user_id ) || ( 0 !== $displayed_user_id && $displayed_user_id !== $user_id ) ) {
					return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
				}
			}
			try {
				$native_value = $type_object->get_field_value( $user_id, $field_id );
			} catch ( Throwable $error ) {
				return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
			}
			if ( is_wp_error( $native_value ) || ! is_array( $native_value ) || ! array_key_exists( 'value', $native_value ) ) {
				return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
			}
			return $this->canonical_wordpress_value( $native_value['value'] );
		}

		if ( ! class_exists( 'BP_XProfile_ProfileData' ) ) {
			return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
		}
		try {
			$raw = BP_XProfile_ProfileData::get_value_byid( $field_id, $user_id );
		} catch ( Throwable $error ) {
			return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
		}
		if ( ! is_string( $raw ) && ! is_int( $raw ) && ! is_float( $raw ) ) {
			return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
		}
		$value = $this->decode_native_value( $raw );
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		$kind = $this->kind_for_type( $field->type );
		if ( ! in_array( $kind, [ 'single_choice', 'multi_choice' ], true ) ) {
			return self::canonical_stored_value( $field->type, $value );
		}
		return $this->canonicalize_native_choice_value( $field, $value );
	}

	/**
	 * Whether the text of this type is encoded before BuddyPress saves it.
	 * WordPress-backed types keep their text in user fields instead.
	 */
	public static function is_encoded_text_type( string $type ): bool {
		return in_array( $type, [ 'textbox', 'textarea', 'telephone', 'url' ], true );
	}

	/**
	 * Return the text of a stored value of a BuddyPress field type. Choice
	 * lists hold one stored name per entry, so each entry is decoded.
	 */
	public static function canonical_stored_value( string $type, mixed $value ): mixed {
		if ( ! in_array( $type, [ 'textbox', 'textarea', 'telephone', 'url', 'selectbox', 'radio', 'checkbox', 'multiselectbox' ], true ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return self::decode_stored_text( $value );
		}
		if ( is_array( $value ) && array_is_list( $value ) ) {
			return array_map( static fn( $item ) => is_string( $item ) ? self::decode_stored_text( $item ) : $item, $value );
		}
		return $value;
	}

	/**
	 * Encode typed text before BuddyPress saves it. wp_kses() keeps the
	 * entities, and wp_rel_nofollow() takes the slashes out and puts them
	 * back, so decode_stored_text() returns the text as typed.
	 */
	public static function encode_text_for_storage( string $text ): string {
		return addslashes( strtr( $text, [ '&' => '&amp;', '<' => '&lt;', '>' => '&gt;' ] ) );
	}

	/**
	 * Return the text a stored value was saved from. This undoes the slashes
	 * and entities that BuddyPress' save filter adds, for new rows and for
	 * rows saved before encode_text_for_storage() existed.
	 */
	public static function decode_stored_text( string $stored ): string {
		return htmlspecialchars_decode( stripslashes( $stored ), ENT_QUOTES );
	}

	/**
	 * Convert canonical choice values into the exact option names currently
	 * accepted by BuddyPress' native field setter.
	 *
	 * @return mixed|WP_Error
	 */
	public function prepare_native_value( int $field_id, mixed $value ): mixed {
		if ( $field_id <= 0 ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}
		$field = $this->get_field( $field_id );
		if ( is_wp_error( $field ) ) {
			return $field;
		}
		$type = is_string( $field->type ?? null ) ? $field->type : '';
		$kind = $this->kind_for_type( $type );
		if ( ! in_array( $kind, [ 'single_choice', 'multi_choice' ], true ) ) {
			return is_string( $value ) && self::is_encoded_text_type( $type ) ? self::encode_text_for_storage( $value ) : $value;
		}

		if ( 'single_choice' === $kind ) {
			if ( ! is_string( $value ) ) {
				return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
			}
			if ( '' === $value ) {
				return $value;
			}
		} elseif ( '' === $value || [] === $value ) {
			return $value;
		} elseif ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}

		$children = $this->native_choice_children( $field );
		if ( is_wp_error( $children ) ) {
			return $children;
		}
		if ( 'single_choice' === $kind ) {
			return $this->native_value_for_canonical_choice( $children, $value );
		}

		$prepared = [];
		foreach ( $value as $choice ) {
			if ( ! is_string( $choice ) ) {
				return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
			}
			$native_choice = $this->native_value_for_canonical_choice( $children, $choice );
			if ( is_wp_error( $native_choice ) ) {
				return $native_choice;
			}
			$prepared[] = $native_choice;
		}
		return $prepared;
	}

	/**
	 * Write an already validated value through the native setter.
	 *
	 * @return bool|WP_Error
	 */
	public function write_value( int $field_id, int $user_id, mixed $value, bool $required ): bool|WP_Error {
		if ( $field_id <= 0 || $user_id <= 0 || ! function_exists( 'get_userdata' ) || ! get_userdata( $user_id ) ) {
			return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 404 );
		}
		$field = $this->get_field( $field_id );
		if ( is_wp_error( $field ) ) {
			return $field;
		}
		$type_object = $this->checked_type_object( $field );
		if ( is_wp_error( $type_object ) ) {
			return $type_object;
		}
		$type_map = function_exists( 'bp_xprofile_get_field_types' ) ? bp_xprofile_get_field_types() : null;
		if ( ! is_array( $type_map ) || ! array_key_exists( (string) $field->type, $type_map ) || null === $this->kind_for_type( (string) $field->type ) ) {
			return $this->error( 'profile_field_type_unsupported', 'Profile field type is not supported for editing.', 400 );
		}
		if ( ! is_object( $type_object ) ) {
			return $this->error( 'profile_field_type_unsupported', 'Profile field type is not supported for editing.', 503 );
		}
		if ( ! function_exists( 'xprofile_set_field_data' ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile value could not be saved.', 503 );
		}
		$native_value = $this->prepare_native_value( $field_id, $value );
		if ( is_wp_error( $native_value ) ) {
			return $native_value;
		}
		try {
			$saved = self::with_native_wordpress_setters(
				static fn() => xprofile_set_field_data( $field_id, $user_id, $native_value, $required )
			);
		} catch ( Throwable $error ) {
			return $this->error( 'profile_value_storage_failed', 'Profile value could not be saved.', 503 );
		}
		if ( is_wp_error( $saved ) ) {
			return $this->error( 'profile_value_storage_failed', 'Profile value could not be saved.', 503 );
		}
		if ( true !== $saved ) {
			return $this->error( 'profile_value_storage_failed', 'Profile value could not be saved.', 503 );
		}
		return true;
	}

	/**
	 * Apply the native pre-validation filter and validator without a setter call.
	 *
	 * @return mixed|WP_Error
	 */
	public function validate_native( array $definition, mixed $value, bool $required ): mixed {
		$field_id = $this->definition_field_id( $definition );
		if ( null === $field_id ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}
		$field = $this->get_field( $field_id );
		if ( is_wp_error( $field ) ) {
			return $field;
		}
		if ( (string) $field->type !== (string) ( $definition['native_type'] ?? '' ) ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}
		$type_object = $this->checked_type_object( $field );
		if ( is_wp_error( $type_object ) ) {
			return $type_object;
		}
		$type_map = function_exists( 'bp_xprofile_get_field_types' ) ? bp_xprofile_get_field_types() : null;
		if ( ! is_array( $type_map ) || ! array_key_exists( (string) $field->type, $type_map ) ) {
			return $this->error( 'profile_field_type_unsupported', 'This field type is not supported for editing.', 400 );
		}
		$kind = $this->kind_for_type( (string) $field->type );
		if ( null === $kind ) {
			return $this->error( 'profile_field_type_unsupported', 'This field type is not supported for editing.', 400 );
		}
		if ( ! is_object( $type_object ) ) {
			return $this->error( 'profile_field_type_unsupported', 'Profile field type is not supported.', 503 );
		}
		if ( ! method_exists( $type_object, 'is_valid' ) ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}
		if ( ! $this->valid_internal_shape( $kind, $value ) ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}
		if ( $required && $this->is_empty_value( $kind, $value ) ) {
			return $this->error( 'profile_native_required', 'This field is required.', 400 );
		}

		try {
			if ( function_exists( 'apply_filters' ) ) {
				$value = apply_filters( 'bp_xprofile_set_field_data_pre_validate', $value, $field, $type_object );
			}
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}
		if ( is_wp_error( $value ) || ! $this->valid_internal_shape( $kind, $value ) ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}
		if ( $required && $this->is_empty_value( $kind, $value ) ) {
			return $this->error( 'profile_native_required', 'This field is required.', 400 );
		}

		if ( $this->is_empty_value( $kind, $value ) && ! $required ) {
			return $value;
		}

		if ( ! empty( $definition['supports_options'] ) ) {
			$allowed_values = [];
			foreach ( (array) ( $definition['choices'] ?? [] ) as $choice ) {
				if ( is_array( $choice ) && is_string( $choice['value'] ?? null ) ) {
					$allowed_values[] = $choice['value'];
				}
			}
			if ( method_exists( $type_object, 'set_allowed_values' ) ) {
				$type_object->set_allowed_values( $allowed_values );
			}
		}

		try {
			$valid = $type_object->is_valid( $value );
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}
		if ( true !== $valid ) {
			return $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 );
		}
		return $value;
	}

	/**
	 * Check raw member-type restrictions against the target owner's native
	 * member types. `_none` remains distinct from unrestricted metadata.
	 */
	public function is_applicable( array $definition, int $user_id ): bool {
		if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) || ! get_userdata( $user_id ) ) {
			return false;
		}
		$restrictions = $definition['member_types'] ?? null;
		if ( ! is_array( $restrictions ) || ! array_is_list( $restrictions ) ) {
			return false;
		}
		foreach ( $restrictions as $restriction ) {
			if ( ! is_string( $restriction ) ) {
				return false;
			}
		}
		if ( in_array( '_none', $restrictions, true ) ) {
			return false;
		}
		if ( [] === $restrictions ) {
			return true;
		}
		if ( ! function_exists( 'bp_get_member_type' ) ) {
			return false;
		}
		try {
			$owner_types = bp_get_member_type( $user_id, false );
		} catch ( Throwable $error ) {
			return false;
		}
		if ( false === $owner_types || null === $owner_types || [] === $owner_types ) {
			$owner_types = [];
		} elseif ( ! is_array( $owner_types ) || ! array_is_list( $owner_types ) ) {
			return false;
		} else {
			foreach ( $owner_types as $owner_type ) {
				if ( ! is_string( $owner_type ) || '' === $owner_type ) {
					return false;
				}
			}
		}
		if ( [] === $owner_types ) {
			$owner_types = [ 'null' ];
		}
		return (bool) array_intersect( $restrictions, $owner_types );
	}

	/**
	 * Read root field rows without invoking the native user-scoped field query.
	 *
	 * @param int[] $group_ids Validated native group IDs in native group order.
	 * @return array<int, object[]>|WP_Error Rows grouped by native group ID.
	 */
	private function read_root_field_rows( array $group_ids ): array|WP_Error {
		$rows_by_group = [];
		foreach ( $group_ids as $group_id ) {
			$group_id = $this->positive_integer( $group_id );
			if ( null === $group_id || array_key_exists( $group_id, $rows_by_group ) ) {
				return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
			}
			$rows_by_group[ $group_id ] = [];
		}
		if ( [] === $rows_by_group ) {
			return $rows_by_group;
		}
		if ( ! function_exists( 'buddypress' ) || ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_add' ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}

		$database = $this->database();
		if ( null === $database || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'get_results' ) || ! property_exists( $database, 'last_error' ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
		try {
			$bp = buddypress();
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
		$table = is_object( $bp ) && isset( $bp->profile->table_name_fields ) ? $bp->profile->table_name_fields : null;
		if ( ! is_string( $table ) || '' === $table ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}

		$seen_field_ids = [];
		foreach ( array_chunk( array_keys( $rows_by_group ), 500 ) as $batch ) {
			$placeholders = implode( ',', array_fill( 0, count( $batch ), '%d' ) );
			$sql = "SELECT * FROM %i WHERE parent_id = 0 AND group_id IN ({$placeholders}) ORDER BY group_id ASC, field_order ASC, id ASC";
			try {
				$database->last_error = '';
				$prepared = $database->prepare( $sql, ...array_merge( [ $table ], $batch ) );
				if ( ! is_string( $prepared ) ) {
					return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
				}
				$rows = $database->get_results( $prepared );
			} catch ( Throwable $error ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
			if ( ! is_array( $rows ) || ! array_is_list( $rows ) || '' !== trim( $database->last_error ) ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}

			foreach ( $rows as $row ) {
				if ( ! $this->valid_root_field_row( $row ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
				}
				$field_id = $this->positive_integer( $row->id );
				$group_id = $this->positive_integer( $row->group_id );
				if ( null === $field_id || null === $group_id || ! in_array( $group_id, $batch, true ) || ! array_key_exists( $group_id, $rows_by_group ) || array_key_exists( $field_id, $seen_field_ids ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
				}
				$seen_field_ids[ $field_id ] = true;
				$rows_by_group[ $group_id ][] = $row;
			}
		}

		foreach ( $rows_by_group as $rows ) {
			foreach ( $rows as $row ) {
				$cached = $this->prime_field_definition_cache( $row );
				if ( is_wp_error( $cached ) ) {
					return $cached;
				}
			}
		}

		return $rows_by_group;
	}

	/**
	 * Validate the native raw root row shape required by BP_XProfile_Field.
	 *
	 * @param mixed $row Candidate row.
	 */
	private function valid_root_field_row( $row ): bool {
		if ( ! is_object( $row ) || ! isset( $row->id, $row->group_id, $row->parent_id, $row->type, $row->name ) ) {
			return false;
		}
		$integer_properties = [ 'id', 'group_id', 'parent_id', 'is_required', 'field_order', 'option_order', 'can_delete', 'is_default_option' ];
		foreach ( $integer_properties as $property ) {
			if ( ! property_exists( $row, $property ) || null === $this->integer( $row->{$property} ) ) {
				return false;
			}
		}
		return null !== $this->positive_integer( $row->id )
			&& null !== $this->positive_integer( $row->group_id )
			&& 0 === $this->integer( $row->parent_id )
			&& is_string( $row->type )
			&& is_string( $row->name )
			&& property_exists( $row, 'description' )
			&& is_string( $row->description );
	}

	/**
	 * Add a verified raw row to BuddyPress' native field cache without replacing
	 * an entry another request has already populated.
	 *
	 * @param object $row Native raw field row.
	 * @return true|WP_Error
	 */
	private function prime_field_definition_cache( object $row ): true|WP_Error {
		$field_id = $this->positive_integer( $row->id ?? null );
		$group_id = $this->positive_integer( $row->group_id ?? null );
		if ( null === $field_id || null === $group_id || ! $this->valid_root_field_row( $row ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
		}

		try {
			$cached = wp_cache_get( $field_id, 'bp_xprofile_fields', false, $found );
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
		if ( ! is_bool( $found ) || ( ! $found && false !== $cached ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
		if ( ! $found ) {
			try {
				wp_cache_add( $field_id, $row, 'bp_xprofile_fields' );
			} catch ( Throwable $error ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
			try {
				$cached = wp_cache_get( $field_id, 'bp_xprofile_fields', false, $found );
			} catch ( Throwable $error ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
		}
		if ( true !== $found || ! is_object( $cached ) || ! $this->valid_root_field_row( $cached ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
		}
		if ( $this->positive_integer( $cached->id ) !== $field_id || $this->positive_integer( $cached->group_id ) !== $group_id || 0 !== $this->integer( $cached->parent_id ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
		}
		$expected = get_object_vars( $row );
		$actual = get_object_vars( $cached );
		ksort( $expected, SORT_STRING );
		ksort( $actual, SORT_STRING );
		if ( $expected !== $actual ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
		}

		return true;
	}

	private function read_choices( array $flat ): array|WP_Error {
		$choice_field_ids = [];
		foreach ( $flat as $entry ) {
			$type_object = $entry['type_object'];
			if ( $entry['registered'] && isset( $type_object->supports_options ) && true === $type_object->supports_options ) {
				$choice_field_ids[] = $entry['field_id'];
			}
		}
		$choice_field_ids = array_values( array_unique( $choice_field_ids ) );
		$output = [];
		foreach ( $choice_field_ids as $field_id ) {
			$output[ $field_id ] = [];
		}
		if ( [] === $choice_field_ids ) {
			return $output;
		}

		$database = $this->database();
		$bp = function_exists( 'buddypress' ) ? buddypress() : null;
		$table = is_object( $bp ) && isset( $bp->profile->table_name_fields ) ? $bp->profile->table_name_fields : null;
		if ( null === $database || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'get_results' ) || ! is_string( $table ) || '' === $table ) {
			return $this->error( 'profile_native_unavailable', 'Profile field choices are unavailable.', 503 );
		}

		foreach ( array_chunk( $choice_field_ids, 500 ) as $batch ) {
			$placeholders = implode( ',', array_fill( 0, count( $batch ), '%d' ) );
			$sql = "SELECT id, parent_id, name, option_order, is_default_option FROM %i WHERE parent_id IN ({$placeholders}) AND type = %s ORDER BY parent_id ASC, option_order ASC, id ASC";
			$args = array_merge( [ $table ], $batch, [ 'option' ] );
			try {
				if ( property_exists( $database, 'last_error' ) ) {
					$database->last_error = '';
				}
				$prepared = $database->prepare( $sql, ...$args );
				if ( ! is_string( $prepared ) ) {
					return $this->error( 'profile_native_unavailable', 'Profile field choices are unavailable.', 503 );
				}
				$rows = $database->get_results( $prepared );
			} catch ( Throwable $error ) {
				return $this->error( 'profile_native_unavailable', 'Profile field choices are unavailable.', 503 );
			}
			if ( false === $rows || ! is_array( $rows ) ) {
				return $this->error( 'profile_native_unavailable', 'Profile field choices are unavailable.', 503 );
			}
			if ( isset( $database->last_error ) && '' !== trim( (string) $database->last_error ) ) {
				return $this->error( 'profile_native_unavailable', 'Profile field choices are unavailable.', 503 );
			}
			foreach ( $rows as $row ) {
				if ( ! is_object( $row ) || ! isset( $row->id, $row->parent_id, $row->name ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field choices are unavailable.', 503 );
				}
				$parent_id = $this->positive_integer( $row->parent_id );
				$id = $this->positive_integer( $row->id );
				$order = $this->integer( $row->option_order ?? null );
				if ( null === $id || null === $parent_id || null === $order || ! array_key_exists( $parent_id, $output ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field choices are unavailable.', 503 );
				}
				if ( ! is_string( $row->name ) ) {
					return $this->error( 'profile_native_invalid_definition', 'Profile field choices are unavailable.', 503 );
				}
				$value = stripslashes( $row->name );
				$output[ $parent_id ][] = [
					'id' => $id,
					'value' => $value,
					'label' => $value,
					'order' => $order,
					'is_default' => ! empty( $row->is_default_option ),
				];
			}
		}
		return $output;
	}

	private function raw_member_types( int $field_id ): array|WP_Error {
		if ( ! function_exists( 'bp_xprofile_get_meta' ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
		try {
			$raw = bp_xprofile_get_meta( $field_id, 'field', 'member_type', false );
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
		if ( false === $raw || null === $raw || '' === $raw ) {
			return [];
		}
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
		}
		foreach ( $raw as $token ) {
			if ( ! is_string( $token ) || '' === $token ) {
				return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
			}
		}
		return $raw;
	}

	/**
	 * Prime BuddyPress field metadata and add negative cache entries in batches.
	 *
	 * BuddyPress only caches object IDs that have metadata rows. Core's metadata
	 * read path then repeats a query for every field without metadata. A checked
	 * definition-only query lets us cache those verified empty results while
	 * preserving rows that BuddyPress or a concurrent request already cached.
	 *
	 * @return true|WP_Error
	 */
	private function prime_field_meta_cache( array $field_ids ): true|WP_Error {
		if ( [] === $field_ids ) {
			return true;
		}
		if ( ! function_exists( 'bp_xprofile_update_meta_cache' ) || ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_add' ) || ! function_exists( 'buddypress' ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}

		$database = $this->database();
		if ( null === $database || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'get_results' ) || ! property_exists( $database, 'last_error' ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}

		try {
			$database->last_error = '';
			bp_xprofile_update_meta_cache( [ 'field' => $field_ids ] );
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
		if ( '' !== trim( $database->last_error ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}

		try {
			$bp = buddypress();
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
		$table = is_object( $bp ) && isset( $bp->profile->table_name_meta ) ? $bp->profile->table_name_meta : null;
		if ( ! is_string( $table ) || '' === $table ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}

		$requested = [];
		foreach ( $field_ids as $field_id ) {
			$valid_id = $this->positive_integer( $field_id );
			if ( null === $valid_id ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
			$requested[ $valid_id ] = $valid_id;
		}

		$missing = [];
		foreach ( $requested as $field_id ) {
			$found = null;
			try {
				$cached = wp_cache_get( $field_id, 'xprofile_field_meta', false, $found );
			} catch ( Throwable $error ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
			if ( ! is_bool( $found ) ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
			if ( $found ) {
				if ( ! is_array( $cached ) ) {
					return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
				}
				continue;
			}
			if ( false !== $cached ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
			$missing[] = $field_id;
		}

		foreach ( array_chunk( $missing, 500 ) as $batch ) {
			$cache = [];
			foreach ( $batch as $field_id ) {
				$cache[ $field_id ] = [];
			}
			$placeholders = implode( ',', array_fill( 0, count( $batch ), '%d' ) );
			$sql = "SELECT object_id, meta_key, meta_value FROM %i WHERE object_type = %s AND object_id IN ({$placeholders})";
			$args = array_merge( [ $table, 'field' ], $batch );
			try {
				$database->last_error = '';
				$prepared = $database->prepare( $sql, ...$args );
				if ( ! is_string( $prepared ) ) {
					return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
				}
				$rows = $database->get_results( $prepared );
			} catch ( Throwable $error ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
			if ( ! is_array( $rows ) || '' !== trim( $database->last_error ) ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}

			foreach ( $rows as $row ) {
				if ( ! is_object( $row ) || ! isset( $row->object_id, $row->meta_key, $row->meta_value ) ) {
					return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
				}
				$field_id = $this->positive_integer( $row->object_id );
				if ( null === $field_id || ! array_key_exists( $field_id, $cache ) || ! is_string( $row->meta_key ) || ! is_string( $row->meta_value ) ) {
					return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
				}
				$cache[ $field_id ][ $row->meta_key ][] = $row->meta_value;
			}

			foreach ( $batch as $field_id ) {
				try {
					$added = wp_cache_add( $field_id, $cache[ $field_id ], 'xprofile_field_meta' );
				} catch ( Throwable $error ) {
					return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
				}
				if ( ! $added ) {
					$found = null;
					try {
						$existing = wp_cache_get( $field_id, 'xprofile_field_meta', false, $found );
					} catch ( Throwable $error ) {
						return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
					}
					if ( true !== $found || ! is_array( $existing ) ) {
						return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
					}
				}
			}
		}

		foreach ( $requested as $field_id ) {
			$found = null;
			try {
				$cached = wp_cache_get( $field_id, 'xprofile_field_meta', false, $found );
			} catch ( Throwable $error ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
			if ( true !== $found || ! is_array( $cached ) ) {
				return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
			}
		}

		return true;
	}

	private function visibility_projection( $field ): array|WP_Error {
		if ( ! method_exists( $field, 'get_default_visibility' ) || ! method_exists( $field, 'get_allow_custom_visibility' ) || ! method_exists( $field, 'field_type_supports' ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field visibility is unavailable.', 503 );
		}
		try {
			$visibility = IARF_Profile_Visibility::settings( $field );
			$default = $visibility['default_visibility'];
			$custom = $visibility['allow_custom_visibility'];
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field visibility is unavailable.', 503 );
		}
		if ( ! is_string( $default ) || ! in_array( $custom, [ 'allowed', 'disabled' ], true ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field visibility is unavailable.', 503 );
		}
		return [ 'default_visibility' => $default, 'allow_custom_visibility' => $custom ];
	}

	private function safe_wp_user_key( $type_object, ?string $raw_type = null ): ?string {
		if ( ! is_object( $type_object ) || ! isset( $type_object->wp_user_key ) || ! is_string( $type_object->wp_user_key ) || '' === $type_object->wp_user_key ) {
			return null;
		}
		$key = $type_object->wp_user_key;
		$sensitive = [
			'user_pass', 'user_activation_key', 'user_email', 'user_login', 'user_nicename', 'user_registered', 'user_status',
			'role', 'roles', 'caps', 'capabilities', 'wp_capabilities', 'wp_user_level', 'session_tokens',
		];
		if ( in_array( strtolower( $key ), $sensitive, true ) ) {
			return null;
		}
		if ( ! in_array( $raw_type, [ 'wp-biography', 'wp-textbox' ], true ) ) {
			return null;
		}
		$allowed_keys = 'wp-biography' === $raw_type
			? [ 'description' ]
			: [ 'first_name', 'last_name', 'nickname', 'description', 'user_url' ];
		if ( ! in_array( $key, $allowed_keys, true ) ) {
			return null;
		}
		if ( function_exists( 'bp_xprofile_get_wp_user_keys' ) ) {
			try {
				$allowed = bp_xprofile_get_wp_user_keys();
			} catch ( Throwable $error ) {
				return null;
			}
			if ( is_array( $allowed ) && in_array( $key, $allowed, true ) ) {
				return $key;
			}
		}
		return null;
	}

	private function is_wordpress_backed_type( string $type ): bool {
		return in_array( $type, [ 'wp-biography', 'wp-textbox' ], true );
	}

	private function kind_for_type( string $type ): ?string {
		$kinds = [
			'textbox' => 'text',
			'textarea' => 'textarea',
			'wp-biography' => 'textarea',
			'telephone' => 'phone',
			'url' => 'url',
			'number' => 'number',
			'datebox' => 'date',
			'selectbox' => 'single_choice',
			'radio' => 'single_choice',
			'multiselectbox' => 'multi_choice',
			'checkbox' => 'multi_choice',
		];
		return $kinds[ $type ] ?? null;
	}

	private function definition_kind( array $entry ): ?string {
		if ( empty( $entry['registered'] ) || ! is_string( $entry['native_type'] ?? null ) ) {
			return null;
		}

		$type = $entry['native_type'];
		$type_object = $entry['type_object'] ?? null;
		$has_wp_backing = $this->has_wp_user_key( $type_object );
		if ( $has_wp_backing || $this->is_wordpress_backed_type( $type ) ) {
			if ( null === $this->safe_wp_user_key( $type_object, $type ) ) {
				return null;
			}
		}

		return $this->kind_for_type( $type );
	}

	private function has_wp_user_key( $type_object ): bool {
		return is_object( $type_object )
			&& property_exists( $type_object, 'wp_user_key' )
			&& null !== $type_object->wp_user_key
			&& '' !== $type_object->wp_user_key;
	}

	/**
	 * Refuse to read or mutate an unapproved WordPress-backed type before the
	 * canonical xProfile getter can fall back to that type's user-meta getter.
	 *
	 * @return object|WP_Error|null
	 */
	private function checked_type_object( $field ) {
		$type = is_string( $field->type ?? null ) ? $field->type : '';
		$type_map = function_exists( 'bp_xprofile_get_field_types' ) ? bp_xprofile_get_field_types() : null;
		$registered = is_array( $type_map ) && array_key_exists( $type, $type_map );
		$type_object = $field->type_obj ?? null;
		if ( $registered ) {
			$resolved = $this->field_type_object( $field );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$type_object = $resolved;
		}
		if ( ( $this->has_wp_user_key( $type_object ) || $this->is_wordpress_backed_type( $type ) ) && null === $this->safe_wp_user_key( $type_object, $type ) ) {
			return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
		}
		return is_object( $type_object ) ? $type_object : null;
	}

	/** @return array<int, array{raw: string, canonical: string}>|WP_Error */
	private function native_choice_children( $field ): array|WP_Error {
		if ( ! is_object( $field ) || ! method_exists( $field, 'get_children' ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field choices are unavailable.', 503 );
		}
		try {
			$children = self::with_native_wordpress_setters(
				static fn() => $field->get_children()
			);
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_unavailable', 'Profile field choices are unavailable.', 503 );
		}
		if ( ! is_array( $children ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field choices are unavailable.', 503 );
		}

		$choices = [];
		foreach ( $children as $child ) {
			if ( ! is_object( $child ) || ! is_string( $child->name ?? null ) ) {
				return $this->error( 'profile_native_invalid_definition', 'Profile field choices are unavailable.', 503 );
			}
			$choices[] = [
				'raw' => $child->name,
				'canonical' => stripslashes( $child->name ),
			];
		}
		return $choices;
	}

	/** @param array<int, array{raw: string, canonical: string}> $children */
	private function native_value_for_canonical_choice( array $children, string $canonical ): string|WP_Error {
		$matches = [];
		foreach ( $children as $child ) {
			if ( $canonical === $child['canonical'] ) {
				$matches[] = $child['raw'];
			}
		}
		if ( 1 !== count( $matches ) ) {
			return 0 === count( $matches )
				? $this->error( 'profile_native_validation_failed', 'Enter a valid value for this field.', 400 )
				: $this->error( 'profile_native_invalid_definition', 'Profile field choices are unavailable.', 503 );
		}
		return $matches[0];
	}

	/** @return mixed|WP_Error */
	private function canonicalize_native_choice_value( $field, mixed $value ): mixed {
		if ( is_string( $value ) ) {
			if ( '' === $value ) {
				return $value;
			}
		} elseif ( is_array( $value ) && array_is_list( $value ) ) {
			if ( [] === $value ) {
				return $value;
			}
			foreach ( $value as $choice ) {
				if ( ! is_string( $choice ) ) {
					return $value;
				}
			}
		} else {
			return $value;
		}

		$children = $this->native_choice_children( $field );
		if ( is_wp_error( $children ) ) {
			return $children;
		}
		$canonicalize = static function( string $selected ) use ( $children ) {
			$text = self::decode_stored_text( $selected );
			$matches = [];
			foreach ( $children as $child ) {
				if ( $selected === $child['raw'] || $selected === addslashes( $child['raw'] ) || $text === $child['canonical'] ) {
					$matches[] = $child['canonical'];
				}
			}
			if ( count( $matches ) > 1 ) {
				return new WP_Error( 'profile_native_invalid_definition', 'Profile field choices are unavailable.', [ 'status' => 503 ] );
			}
			return 1 === count( $matches ) ? $matches[0] : $selected;
		};

		if ( is_string( $value ) ) {
			return $canonicalize( $value );
		}
		$canonical_values = [];
		foreach ( $value as $choice ) {
			$canonical = $canonicalize( $choice );
			if ( is_wp_error( $canonical ) ) {
				return $canonical;
			}
			$canonical_values[] = $canonical;
		}
		return $canonical_values;
	}

	private function get_field( int $field_id ) {
		if ( ! function_exists( 'xprofile_get_field' ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field is unavailable.', 503 );
		}
		try {
			$field = self::with_native_wordpress_setters(
				static fn() => xprofile_get_field( $field_id, null, false )
			);
		} catch ( Throwable $error ) {
			return $this->error( 'profile_native_unavailable', 'Profile field is unavailable.', 503 );
		}
		if ( ! is_object( $field ) || (int) ( $field->id ?? 0 ) !== $field_id ) {
			return $this->error( 'profile_native_unavailable', 'Profile field is unavailable.', 404 );
		}
		return $field;
	}

	private function field_type_object( $field ) {
		$type_map = function_exists( 'bp_xprofile_get_field_types' ) ? bp_xprofile_get_field_types() : null;
		if ( ! is_array( $type_map ) || ! array_key_exists( (string) ( $field->type ?? '' ), $type_map ) ) {
			return $this->error( 'profile_field_type_unsupported', 'Profile field type is not supported.', 503 );
		}
		$type_object = $field->type_obj ?? null;
		if ( ! is_object( $type_object ) && function_exists( 'bp_xprofile_create_field_type' ) ) {
			try {
				$type_object = self::with_native_wordpress_setters(
					static fn() => bp_xprofile_create_field_type( (string) $field->type )
				);
			} catch ( Throwable $error ) {
				return $this->error( 'profile_field_type_unsupported', 'Profile field type is not supported.', 503 );
			}
		}
		if ( ! is_object( $type_object ) ) {
			return $this->error( 'profile_field_type_unsupported', 'Profile field type is not supported.', 503 );
		}
		return $type_object;
	}

	private function canonical_wordpress_value( $value ) {
		if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) {
			if ( is_float( $value ) && ! is_finite( $value ) ) {
				return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
			}
			return $value;
		}
		return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
	}

	private function decode_native_value( $raw ) {
		if ( ! is_string( $raw ) ) {
			return $raw;
		}
		if ( function_exists( 'is_serialized' ) && is_serialized( $raw ) ) {
			$value = @unserialize( $raw, [ 'allowed_classes' => false ] );
			if ( is_array( $value ) ) {
				if ( ! array_is_list( $value ) ) {
					return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
				}
				foreach ( $value as $item ) {
					if ( ! is_string( $item ) ) {
						return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
					}
				}
				return $value;
			}
			if ( is_object( $value ) || is_resource( $value ) || false === $value ) {
				return $this->error( 'profile_value_unavailable', 'Profile value is unavailable.', 503 );
			}
			return $value;
		}
		return $raw;
	}

	private function valid_internal_shape( string $kind, $value ): bool {
		if ( 'multi_choice' === $kind ) {
			if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				return false;
			}
			foreach ( $value as $item ) {
				if ( ! is_string( $item ) ) {
					return false;
				}
			}
			return true;
		}
		if ( 'number' === $kind ) {
			return ( is_string( $value ) && ( '' === trim( $value ) || ( is_numeric( trim( $value ) ) && is_finite( (float) trim( $value ) ) ) ) )
				|| ( ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value ) );
		}
		return is_string( $value );
	}

	private function is_empty_value( string $kind, $value ): bool {
		if ( 'multi_choice' === $kind ) {
			return [] === $value;
		}
		if ( 'number' === $kind ) {
			return is_string( $value ) && '' === trim( $value );
		}
		return is_string( $value ) && '' === trim( $value );
	}

	private function definition_field_id( array $definition ): ?int {
		if ( 'buddypress' !== ( $definition['source']['provider'] ?? null ) ) {
			return null;
		}
		return $this->positive_integer( $definition['source']['field_id'] ?? null );
	}

	private function positive_integer( $value ): ?int {
		if ( is_int( $value ) && $value > 0 ) {
			return $value;
		}
		if ( is_string( $value ) && ctype_digit( $value ) && (int) $value > 0 && (string) (int) $value === $value ) {
			return (int) $value;
		}
		return null;
	}

	private function integer( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/\\A-?(?:0|[1-9][0-9]*)\\z/D', $value ) && (string) (int) $value === $value ) {
			return (int) $value;
		}
		return null;
	}

	private function database(): ?object {
		$database = $this->database;
		if ( null === $database ) {
			$database = $GLOBALS['wpdb'] ?? null;
		}
		return is_object( $database ) ? $database : null;
	}

	private function sort_map( array $values ): array {
		ksort( $values, SORT_STRING );
		return $values;
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
