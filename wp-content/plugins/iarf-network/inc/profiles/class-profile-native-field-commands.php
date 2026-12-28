<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-visibility.php';

/**
 * Inactive command primitives for safely managing native xProfile definitions.
 */
final class IARF_Profile_Native_Field_Commands {
	private const FIELD_TABLE_COLUMNS = [
		'id'                 => 'integer',
		'group_id'           => 'integer',
		'parent_id'          => 'integer',
		'type'               => 'text',
		'name'               => 'text',
		'description'        => 'text',
		'is_required'        => 'integer',
		'order_by'           => 'text',
		'field_order'        => 'integer',
		'option_order'       => 'integer',
		'can_delete'         => 'integer',
		'is_default_option'  => 'integer',
	];
	private const CREATE_TYPES = [
		'textbox', 'textarea', 'telephone', 'url', 'number', 'datebox',
		'selectbox', 'radio', 'multiselectbox', 'checkbox',
	];
	private const CHOICE_TYPES = [ 'selectbox', 'radio', 'multiselectbox', 'checkbox' ];
	private const MAX_CHOICES = 1000;
	private const MAX_CHOICE_VALUE_CHARS = 200;
	private const MAX_FIELD_NAME_CHARS = 200;
	private const MAX_DESCRIPTION_CHARS = 4000;
	private const MAX_FIELD_ORDER = 1000000;

	/** @var object|null */
	private $database;

	/**
	 * @param object|null $database Optional wpdb-shaped database.
	 */
	public function __construct( $database = null ) {
		$this->database = $database;
	}

	/**
	 * Read native groups without fields, member values, or visibility filtering.
	 *
	 * @return array|WP_Error
	 */
	public function list_groups(): array|WP_Error {
		if ( ! function_exists( 'bp_xprofile_get_groups' ) ) {
			return $this->backend_error();
		}

		try {
			return $this->with_database_context(
				function() {
					$groups = bp_xprofile_get_groups(
						[
							'user_id'                => 0,
							'member_type'            => false,
							'fetch_fields'           => false,
							'fetch_field_data'       => false,
							'fetch_visibility_level' => false,
							'update_meta_cache'      => false,
							'hide_empty_groups'      => false,
							'hide_empty_fields'      => false,
						]
					);
					if ( is_wp_error( $groups ) || ! is_array( $groups ) || ! array_is_list( $groups ) ) {
						return $this->backend_error();
					}

					$output = [];
					$seen = [];
					foreach ( $groups as $group ) {
						if ( ! is_object( $group ) ) {
							return $this->backend_error();
						}
						$id = $this->positive_integer( $group->id ?? null );
						$order = $this->integer( $group->group_order ?? null );
						if ( null === $id || null === $order || ! is_string( $group->name ?? null ) || array_key_exists( $id, $seen ) ) {
							return $this->backend_error();
						}
						$seen[ $id ] = true;
						$output[] = [ 'id' => $id, 'name' => $group->name, 'order' => $order ];
					}
					return $output;
				}
			);
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
	}

	/**
	 * Read a single root definition without member values or account data.
	 *
	 * @return array|WP_Error
	 */
	public function read_definition( int $field_id ): array|WP_Error {
		if ( $field_id <= 0 ) {
			return $this->invalid_error();
		}
		try {
			return $this->with_database_context( fn() => $this->load_definition( $field_id ) );
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
	}

	/**
	 * Validate a creation request without invoking save hooks or writing data.
	 *
	 * @return array|WP_Error
	 */
	public function prepare_create( array $definition ): array|WP_Error {
		$validated = $this->validate_create_definition( $definition );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		try {
			return $this->with_database_context(
				function() use ( $validated ) {
					$groups = $this->list_groups();
					if ( is_wp_error( $groups ) ) {
						return $groups;
					}
					$group_found = false;
					foreach ( $groups as $group ) {
						if ( $validated['group_id'] === $group['id'] ) {
							$group_found = true;
							break;
						}
					}
					if ( ! $group_found ) {
						return $this->invalid_error();
					}

					$type = $this->checked_create_type( $validated['native_type'] );
					if ( is_wp_error( $type ) ) {
						return $type;
					}
					$visibility_levels = $this->visibility_levels();
					if ( is_wp_error( $visibility_levels ) || ! in_array( 'adminsonly', $visibility_levels, true ) ) {
						return $this->backend_error();
					}

					$field = $this->new_field_object();
					if ( is_wp_error( $field ) ) {
						return $field;
					}
					$field->group_id = $validated['group_id'];
					$field->parent_id = 0;
					$field->type = $validated['native_type'];
						$field->name = $validated['name'];
						$field->description = $validated['description'];
						$field->is_required = 0;
					$field->field_order = $validated['order'];
					$field->option_order = 0;
					$field->order_by = '';
					$field->can_delete = 1;
					$field->is_default_option = 0;
					$field->type_obj = $type['object'];
					if ( property_exists( $field->type_obj, 'field_obj' ) ) {
						$field->type_obj->field_obj = $field;
					}
					if ( ! $this->field_supports_visibility( $field ) ) {
						return $this->backend_error();
					}
					return $validated;
				}
			);
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
	}

	/**
	 * Validate an update request and its current native definition without effects.
	 *
	 * @return array|WP_Error
	 */
	public function prepare_update( array $original, array $definition ): array|WP_Error {
		$original_revision = $this->valid_original_definition( $original );
		if ( is_wp_error( $original_revision ) ) {
			return $original_revision;
		}
		$validated = $this->validate_update_definition( $definition );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$field_id = $original['id'];
		try {
			return $this->with_database_context(
				function() use ( $original_revision, $validated, $field_id ) {
					$current = $this->load_definition_state( $field_id );
					if ( is_wp_error( $current ) ) {
						return $current;
					}
					if ( ! hash_equals( $original_revision, $current['definition']['management_revision'] ) ) {
						return $this->conflict_error();
					}
					$field = $current['field'];
					$type = $this->checked_writable_field_type( $field, $current['definition'] );
					if ( is_wp_error( $type ) ) {
						return $type;
					}
					if ( 'wp-biography' === $current['definition']['native_type'] ) {
						$checked = $this->validate_biography_update( $validated, $current['definition'] );
						return is_wp_error( $checked ) ? $checked : $validated;
					}
					$semantics = $this->validate_update_semantics( $validated, $current['definition'], $field );
					if ( is_wp_error( $semantics ) ) {
						return $semantics;
					}
					$choice_plan = $this->plan_choices( $validated['choices'], $current['choice_rows'], $current['definition']['supports_options'] );
					if ( is_wp_error( $choice_plan ) ) {
						return $choice_plan;
					}
					$nested = $this->validate_no_nested_children( array_column( $current['choice_rows'], 'id' ) );
					if ( is_wp_error( $nested ) ) {
						return $nested;
					}
					return $validated;
				}
			);
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
	}

	/**
	 * Create one supported root and its optional choices.
	 *
	 * @return array|WP_Error
	 */
	public function create_field( array $definition ): array|WP_Error {
		$validated = $this->validate_create_definition( $definition );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$field = null;
		$field_id = null;
		$created_choice_ids = [];
		try {
			$result = $this->with_database_context(
				function( $database ) use ( $validated, &$field, &$field_id, &$created_choice_ids ) {
					$groups = $this->list_groups();
					if ( is_wp_error( $groups ) ) {
						return $groups;
					}
					$group_found = false;
					foreach ( $groups as $group ) {
						if ( $validated['group_id'] === $group['id'] ) {
							$group_found = true;
							break;
						}
					}
					if ( ! $group_found ) {
						return $this->invalid_error();
					}

					$type = $this->checked_create_type( $validated['native_type'] );
					if ( is_wp_error( $type ) ) {
						return $type;
					}
					$visibility_levels = $this->visibility_levels();
					if ( is_wp_error( $visibility_levels ) || ! in_array( 'adminsonly', $visibility_levels, true ) ) {
						return $this->backend_error();
					}

					$field = $this->new_field_object();
					if ( is_wp_error( $field ) ) {
						return $field;
					}
					$field->group_id = $validated['group_id'];
					$field->parent_id = 0;
					$field->type = $validated['native_type'];
						$field->name = $validated['name'];
						$field->description = $validated['description'];
						$field->is_required = 0;
					$field->field_order = $validated['order'];
					$field->option_order = 0;
					$field->order_by = '';
					$field->can_delete = 1;
					$field->is_default_option = 0;
					$field->type_obj = $type['object'];
					if ( property_exists( $field->type_obj, 'field_obj' ) ) {
						$field->type_obj->field_obj = $field;
					}
					if ( ! $this->field_supports_visibility( $field ) ) {
						return $this->unsupported_error();
					}

					if ( ! property_exists( $database, 'insert_id' ) ) {
						return $this->backend_error();
					}
					$database->insert_id = 0;
					$saved = $this->save_new_parent_with_scoped_choices( $field );
					if ( is_wp_error( $saved ) ) {
						return $saved;
					}
					$field_id = $this->positive_integer( $field->id ?? null );
					if ( false === $saved || null === $field_id || $this->positive_integer( $saved ) !== $field_id ) {
						$this->invalidate_definitions( null === $field_id ? [] : [ $field_id ] );
						return $this->uncertain_error( $field_id );
					}

					if ( ! $this->created_root_matches_input( $field, $validated ) ) {
						$this->invalidate_definitions( [ $field_id ] );
						return $this->uncertain_error( $field_id );
					}
					foreach ( [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ] as $meta_key => $meta_value ) {
						$updated = $this->update_field_meta( $field_id, $meta_key, $meta_value );
						if ( is_wp_error( $updated ) ) {
							$this->invalidate_definitions( [ $field_id ] );
							return $this->uncertain_error( $field_id );
						}
					}
					foreach ( $validated['choices'] as $index => $choice ) {
						$choice_id = $this->save_new_choice( $field_id, $validated['group_id'], $choice['value'], $index + 1 );
						if ( is_wp_error( $choice_id ) ) {
							$this->invalidate_definitions( array_merge( [ $field_id ], $created_choice_ids ) );
							return $this->uncertain_error( $field_id );
						}
						$created_choice_ids[] = $choice_id;
					}

					$this->invalidate_definitions( array_merge( [ $field_id ], $created_choice_ids ) );
					$created = $this->load_definition( $field_id );
					if ( is_wp_error( $created ) || ! $this->created_definition_matches_input( $created, $validated ) ) {
						$this->invalidate_definitions( array_merge( [ $field_id ], $created_choice_ids ) );
						return $this->uncertain_error( $field_id );
					}
					return [ 'success' => true, 'field_id' => $field_id, 'definition' => $created ];
				}
			);
			return $result;
		} catch ( Throwable $error ) {
			if ( null === $field_id && is_object( $field ) ) {
				$field_id = $this->positive_integer( $field->id ?? null );
			}
			$this->invalidate_definitions( null === $field_id ? $created_choice_ids : array_merge( [ $field_id ], $created_choice_ids ) );
			return null === $field_id ? $this->backend_error() : $this->uncertain_error( $field_id );
		}
	}

	/**
	 * Update one existing supported root without invoking its destructive save.
	 *
	 * @return array|WP_Error
	 */
	public function update_field( array $original, array $definition ): array|WP_Error {
		$original_revision = $this->valid_original_definition( $original );
		if ( is_wp_error( $original_revision ) ) {
			return $original_revision;
		}
		$validated = $this->validate_update_definition( $definition );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$field_id = $original['id'];
		$effect_started = false;
		$known_choice_ids = [];
		try {
			return $this->with_database_context(
				function( $database ) use ( $original_revision, $validated, $field_id, &$effect_started, &$known_choice_ids ) {
					$current = $this->load_definition_state( $field_id );
					if ( is_wp_error( $current ) ) {
						return $current;
					}
					if ( ! hash_equals( $original_revision, $current['definition']['management_revision'] ) ) {
						return $this->conflict_error();
					}
					$field = $current['field'];
					$root = $current['row'];
					$root_definition = $current['definition'];
					$type = $this->checked_writable_field_type( $field, $root_definition );
					if ( is_wp_error( $type ) ) {
						return $type;
					}
					if ( 'wp-biography' === $root_definition['native_type'] ) {
						return $this->update_biography_visibility( $field_id, $root_definition, $validated, $effect_started );
					}
						$semantics = $this->validate_update_semantics( $validated, $root_definition, $field );
						if ( is_wp_error( $semantics ) ) {
							return $semantics;
						}
					$choice_plan = $this->plan_choices( $validated['choices'], $current['choice_rows'], $root_definition['supports_options'] );
					if ( is_wp_error( $choice_plan ) ) {
						return $choice_plan;
					}
					$known_choice_ids = array_column( $current['choice_rows'], 'id' );
					$nested = $this->validate_no_nested_children( $known_choice_ids );
					if ( is_wp_error( $nested ) ) {
						return $nested;
					}

					$effect_started = true;
						$filtered = $this->run_before_save_contract( $field, [
							'name' => $validated['name'],
							'description' => $validated['description'],
							'is_required' => $validated['native_required'],
							'field_order' => $validated['order'],
						] );
					if ( is_wp_error( $filtered ) ) {
						$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
						return $this->uncertain_error( $field_id );
					}

						$cas = $this->compare_and_set_field_row(
							$database,
							$root,
							[
								'name' => $field->name,
								'description' => $field->description,
								'is_required' => (int) $field->is_required,
								'field_order' => (int) $field->field_order,
							]
						);
					if ( is_wp_error( $cas ) ) {
						$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
						return $this->uncertain_error( $field_id );
					}
					if ( 0 === $cas ) {
						$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
						$latest = $this->read_root_row( $field_id );
						if ( is_wp_error( $latest ) ) {
							return $this->uncertain_error( $field_id );
						}
						if ( null === $latest || ! $this->root_row_immutable_matches( $latest, $root ) ) {
							return $this->conflict_error();
						}
						if ( ! $this->root_row_matches_update( $latest, $validated ) ) {
							return $this->uncertain_error( $field_id );
						}
					}

					foreach ( $choice_plan['existing'] as $choice ) {
						if ( $choice['order'] === $choice['original']['order'] ) {
							continue;
						}
						$child_field = $this->field_from_row( $choice['row'] );
						if ( is_wp_error( $child_field ) ) {
							$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
							return $this->uncertain_error( $field_id );
						}
						$child_filter = $this->run_before_save_contract( $child_field, [ 'option_order' => $choice['order'] ] );
						if ( is_wp_error( $child_filter ) ) {
							$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
							return $this->uncertain_error( $field_id );
						}
						$child_cas = $this->compare_and_set_field_row( $database, $choice['row'], [ 'option_order' => (int) $child_field->option_order ] );
						if ( is_wp_error( $child_cas ) ) {
							$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
							return $this->uncertain_error( $field_id );
						}
						$readback = $this->read_child_row( $choice['id'], $field_id );
						if ( is_wp_error( $readback ) || null === $readback || ! $this->child_row_matches_update( $readback, $choice['row'], $choice['order'] ) ) {
							$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
							return $this->uncertain_error( $field_id );
						}
						$child_after = $this->run_after_save_contract( $child_field );
						if ( is_wp_error( $child_after ) ) {
							$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
							return $this->uncertain_error( $field_id );
						}
					}

					foreach ( $choice_plan['new'] as $choice ) {
						$new_choice_id = $this->save_new_choice( $field_id, $root_definition['group_id'], $choice['value'], $choice['order'] );
						if ( is_wp_error( $new_choice_id ) ) {
							$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
							return $this->uncertain_error( $field_id );
						}
						$known_choice_ids[] = $new_choice_id;
					}

					$after = $this->run_after_save_contract( $field );
					if ( is_wp_error( $after ) ) {
						$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
						return $this->uncertain_error( $field_id );
					}
					$visibility = $this->update_visibility_metadata( $field_id, $root_definition['visibility'], $validated['visibility'] );
					if ( is_wp_error( $visibility ) ) {
						$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
						return $this->uncertain_error( $field_id );
					}
					if ( $validated['member_types'] !== $root_definition['member_types'] ) {
						$member_types = $this->replace_member_types( $field_id, $root, $field, $validated['member_types'] );
						if ( is_wp_error( $member_types ) ) {
							$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
							return $this->uncertain_error( $field_id );
						}
					}

					$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
					$updated = $this->load_definition( $field_id );
					if ( is_wp_error( $updated ) || ! $this->updated_definition_matches_input( $updated, $field_id, $root_definition, $validated ) ) {
						$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
						return $this->uncertain_error( $field_id );
					}
					return [ 'success' => true, 'field_id' => $field_id, 'definition' => $updated ];
				}
			);
		} catch ( Throwable $error ) {
			if ( $effect_started ) {
				$this->invalidate_definitions( array_merge( [ $field_id ], $known_choice_ids ) );
				return $this->uncertain_error( $field_id );
			}
			return $this->backend_error();
		}
	}

	/**
	 * Invalidate bounded native caches for roots and choices.
	 */
	public function invalidate_definitions( array $field_ids ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			$seen = [];
			foreach ( $field_ids as $field_id ) {
				$id = $this->positive_integer( $field_id );
				if ( null === $id || isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				if ( count( $seen ) > self::MAX_CHOICES + 1 ) {
					break;
				}
				foreach ( [ 'bp_xprofile_fields', 'xprofile_field_meta', 'xprofile_meta' ] as $group ) {
					try {
						wp_cache_delete( $id, $group );
					} catch ( Throwable $error ) {
						// Cache cleanup is best effort and never exposes native internals.
					}
				}
			}
			foreach ( [ 'field_member_types', 'default_visibility_levels' ] as $key ) {
				try {
					wp_cache_delete( $key, 'bp_xprofile' );
				} catch ( Throwable $error ) {
					// Cache cleanup is best effort and never exposes native internals.
				}
			}
		}
		if ( function_exists( 'bp_core_reset_incrementor' ) ) {
			foreach ( [ 'bp_xprofile_groups', 'bp_xprofile_fields_by_name' ] as $incrementor ) {
				try {
					bp_core_reset_incrementor( $incrementor );
				} catch ( Throwable $error ) {
					// Cache cleanup is best effort and never exposes native internals.
				}
			}
		}
	}

	private function load_definition( int $field_id ): array|WP_Error {
		$state = $this->load_definition_state( $field_id );
		return is_wp_error( $state ) ? $state : $state['definition'];
	}

	private function load_definition_state( int $field_id ): array|WP_Error {
		$row = $this->read_root_row( $field_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row ) {
			return $this->not_found_error();
		}
		$field = $this->field_from_row( $row );
		if ( is_wp_error( $field ) ) {
			return $field;
		}
		$choice_rows = $this->read_choice_rows( $field_id, $this->positive_integer( $row->group_id ) );
		if ( is_wp_error( $choice_rows ) ) {
			return $choice_rows;
		}
		$definition = $this->definition_from_native( $row, $field, $choice_rows );
		return is_wp_error( $definition ) ? $definition : [ 'definition' => $definition, 'field' => $field, 'row' => $row, 'choice_rows' => $choice_rows ];
	}

	private function read_root_row( int $field_id ) {
		$database = $this->database();
		$table = $this->fields_table();
		if ( null === $database || is_wp_error( $table ) || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'get_row' ) || ! $this->has_last_error( $database ) ) {
			return $this->backend_error();
		}
		try {
			$database->last_error = '';
			$query = $database->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $field_id );
			if ( ! is_string( $query ) ) {
				return $this->backend_error();
			}
			$row = $database->get_row( $query );
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( $this->database_failed( $database ) || false === $row ) {
			return $this->backend_error();
		}
		if ( null === $row ) {
			return null;
		}
		return $this->valid_root_row( $row ) ? $row : $this->backend_error();
	}

	private function read_choice_rows( int $field_id, ?int $group_id ): array|WP_Error {
		$database = $this->database();
		$table = $this->fields_table();
		if ( null === $group_id || null === $database || is_wp_error( $table ) || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'get_results' ) || ! $this->has_last_error( $database ) ) {
			return $this->backend_error();
		}
		try {
			$database->last_error = '';
			$query = $database->prepare( 'SELECT * FROM %i WHERE parent_id = %d AND group_id = %d ORDER BY option_order ASC, id ASC', $table, $field_id, $group_id );
			if ( ! is_string( $query ) ) {
				return $this->backend_error();
			}
			$rows = $database->get_results( $query );
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( $this->database_failed( $database ) || ! is_array( $rows ) ) {
			return $this->backend_error();
		}
		$seen = [];
		foreach ( $rows as $row ) {
			if ( ! $this->valid_choice_row( $row, $field_id, $group_id ) ) {
				return $this->backend_error();
			}
			$id = $this->positive_integer( $row->id );
			if ( null === $id || array_key_exists( $id, $seen ) ) {
				return $this->backend_error();
			}
			$seen[ $id ] = true;
		}
		return $rows;
	}

	private function definition_from_native( object $row, object $field, array $choice_rows ): array|WP_Error {
		$id = $this->positive_integer( $row->id ?? null );
		$group_id = $this->positive_integer( $row->group_id ?? null );
		$order = $this->integer( $row->field_order ?? null );
		$required = $this->native_boolean( $row->is_required ?? null );
		$can_delete = $this->native_boolean( $row->can_delete ?? null );
		$type = $row->type ?? null;
		if ( null === $id || null === $group_id || null === $order || null === $required || null === $can_delete || ! is_string( $type ) || ! is_string( $row->name ?? null ) || ! is_string( $row->description ?? null ) ) {
			return $this->backend_error();
		}
		$type_object = $field->type_obj ?? null;
		if ( ! is_object( $type_object ) || ! method_exists( $field, 'field_type_supports' ) ) {
			return $this->backend_error();
		}
		$supports_options = $type_object->supports_options ?? null;
		if ( ! is_bool( $supports_options ) ) {
			return $this->backend_error();
		}
		try {
			$supports_required = $field->field_type_supports( 'required' );
			$custom_supported = $field->field_type_supports( 'allow_custom_visibility' );
			$visibility = IARF_Profile_Visibility::settings( $field );
			$default_visibility = $visibility['default_visibility'];
			$custom_visibility = $visibility['allow_custom_visibility'];
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( ! is_bool( $supports_required ) || ! is_bool( $custom_supported ) || ! is_string( $default_visibility ) || ! in_array( $custom_visibility, [ 'allowed', 'disabled' ], true ) ) {
			return $this->backend_error();
		}
		$choices = [];
		foreach ( $choice_rows as $choice_row ) {
			$choice_field = $this->field_from_row( $choice_row );
			if ( is_wp_error( $choice_field ) ) {
				return $choice_field;
			}
			$value = $choice_field->name ?? null;
			$choice_id = $this->positive_integer( $choice_row->id ?? null );
			$choice_order = $this->integer( $choice_row->option_order ?? null );
			$default = $this->native_boolean( $choice_row->is_default_option ?? null );
			if ( null === $choice_id || null === $choice_order || null === $default || ! is_string( $value ) ) {
				return $this->backend_error();
			}
			$choices[] = [ 'id' => $choice_id, 'value' => $value, 'order' => $choice_order, 'default' => $default ];
		}
		$member_types = $this->read_member_types( $id );
		if ( is_wp_error( $member_types ) ) {
			return $member_types;
		}
		$dto = [
			'id'                         => $id,
			'group_id'                   => $group_id,
			'native_type'                => $type,
			'name'                       => $field->name,
			'description'                => $field->description,
			'native_required'            => $required,
			'order'                      => $order,
			'choices'                    => $choices,
			'visibility'                 => [ 'default_visibility' => $default_visibility, 'allow_custom_visibility' => $custom_visibility ],
			'member_types'               => $member_types,
			'can_delete'                 => $can_delete,
			'supports_required'          => $supports_required,
			'supports_options'           => $supports_options,
			'wp_user_key'                => $this->safe_wp_user_key( $field, $type_object, $type ),
		];
		if ( ! is_string( $dto['name'] ) || ! is_string( $dto['description'] ) ) {
			return $this->backend_error();
		}
		$revision = $this->canonical_hash( $dto );
		if ( is_wp_error( $revision ) ) {
			return $revision;
		}
		$dto['management_revision'] = $revision;
		return $dto;
	}

	private function read_member_types( int $field_id ): array|WP_Error {
		if ( ! function_exists( 'bp_xprofile_get_meta' ) ) {
			return $this->backend_error();
		}
		try {
			$raw = bp_xprofile_get_meta( $field_id, 'field', 'member_type', false );
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( false === $raw || null === $raw || '' === $raw ) {
			return [];
		}
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			return $this->backend_error();
		}
		foreach ( $raw as $value ) {
			if ( ! is_string( $value ) ) {
				return $this->backend_error();
			}
		}
		return $raw;
	}

	private function validate_create_definition( array $definition ): array|WP_Error {
		if ( ! $this->exact_keys( $definition, [ 'group_id', 'native_type', 'name', 'description', 'order', 'choices' ] ) ) {
			return $this->invalid_error();
		}
		$group_id = $this->positive_integer( $definition['group_id'] );
		$order = $this->integer( $definition['order'] );
		$type = $definition['native_type'];
		if ( null === $group_id || null === $order || $order < 0 || $order > self::MAX_FIELD_ORDER || ! is_string( $type ) || ! in_array( $type, self::CREATE_TYPES, true ) || ! $this->plain_text( $definition['name'], self::MAX_FIELD_NAME_CHARS, false ) || ! $this->plain_text( $definition['description'], self::MAX_DESCRIPTION_CHARS, true ) || ! is_array( $definition['choices'] ) || ! array_is_list( $definition['choices'] ) ) {
			return $this->invalid_error();
		}
		$choices = [];
		$seen = [];
		foreach ( $definition['choices'] as $choice ) {
			if ( ! is_array( $choice ) || ! $this->exact_keys( $choice, [ 'value' ] ) || ! $this->plain_text( $choice['value'], self::MAX_CHOICE_VALUE_CHARS, false ) ) {
				return $this->invalid_error();
			}
			$key = "\0" . $choice['value'];
			if ( array_key_exists( $key, $seen ) ) {
				return $this->invalid_error();
			}
			$seen[ $key ] = true;
			$choices[] = [ 'value' => $choice['value'] ];
		}
		$is_choice_type = in_array( $type, self::CHOICE_TYPES, true );
		if ( ( $is_choice_type && ( count( $choices ) < 1 || count( $choices ) > self::MAX_CHOICES ) ) || ( ! $is_choice_type && [] !== $choices ) ) {
			return $this->invalid_error();
		}
		return [ 'group_id' => $group_id, 'native_type' => $type, 'name' => $definition['name'], 'description' => $definition['description'], 'order' => $order, 'choices' => $choices ];
	}

	private function validate_update_definition( array $definition ): array|WP_Error {
		if ( ! $this->exact_keys( $definition, [ 'name', 'description', 'native_required', 'order', 'choices', 'visibility', 'member_types' ] ) || ! $this->plain_text( $definition['name'] ?? null, self::MAX_FIELD_NAME_CHARS, false ) || ! $this->plain_text( $definition['description'] ?? null, self::MAX_DESCRIPTION_CHARS, true ) || ! is_bool( $definition['native_required'] ?? null ) || ! is_array( $definition['choices'] ?? null ) || ! array_is_list( $definition['choices'] ) || ! is_array( $definition['visibility'] ?? null ) || ! $this->exact_keys( $definition['visibility'], [ 'default_visibility', 'allow_custom_visibility' ] ) || ! is_array( $definition['member_types'] ?? null ) || ! array_is_list( $definition['member_types'] ) ) {
			return $this->invalid_error();
		}
		$order = $this->integer( $definition['order'] );
		if ( null === $order || $order < 0 || $order > self::MAX_FIELD_ORDER ) {
			return $this->invalid_error();
		}
		$visibility = $definition['visibility'];
		if ( ! is_string( $visibility['default_visibility'] ) || ! in_array( $visibility['allow_custom_visibility'], [ 'allowed', 'disabled' ], true ) ) {
			return $this->invalid_error();
		}
		return [
			'name' => $definition['name'],
			'description' => $definition['description'],
			'native_required' => $definition['native_required'],
			'order' => $order,
			'choices' => $definition['choices'],
			'visibility' => [ 'default_visibility' => $visibility['default_visibility'], 'allow_custom_visibility' => $visibility['allow_custom_visibility'] ],
			'member_types' => $definition['member_types'],
		];
	}

	private function checked_create_type( string $type ): array|WP_Error {
		if ( ! function_exists( 'bp_xprofile_get_field_types' ) || ! function_exists( 'bp_xprofile_create_field_type' ) ) {
			return $this->backend_error();
		}
		try {
			$registry = bp_xprofile_get_field_types();
			if ( ! is_array( $registry ) || ! array_key_exists( $type, $registry ) ) {
				return $this->unsupported_error();
			}
			$type_object = bp_xprofile_create_field_type( $type );
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( ! is_object( $type_object ) || ! property_exists( $type_object, 'supports_options' ) || ! is_bool( $type_object->supports_options ) ) {
			return $this->unsupported_error();
		}
		$expects_options = in_array( $type, self::CHOICE_TYPES, true );
		if ( $expects_options !== $type_object->supports_options ) {
			return $this->unsupported_error();
		}
		return [ 'object' => $type_object ];
	}

	private function checked_writable_field_type( object $field, array $definition ): array|WP_Error {
		$type = $definition['native_type'];
		if ( 'wp-biography' !== $type && ( ! in_array( $type, self::CREATE_TYPES, true ) || $this->is_wordpress_backed( $field, $type ) ) ) {
			return $this->unsupported_error();
		}
		$checked = $this->checked_create_type( $type );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		return $checked;
	}

	private function validate_biography_update( array $definition, array $current ): true|WP_Error {
		$levels = $this->visibility_levels();
		if ( is_wp_error( $levels ) ) {
			return $levels;
		}
		if ( ! in_array( $definition['visibility']['default_visibility'], $levels, true ) ) {
			return $this->invalid_error();
		}
		foreach ( [ 'name', 'description', 'native_required', 'order', 'choices', 'member_types' ] as $key ) {
			if ( $definition[ $key ] !== $current[ $key ] ) {
				return $this->invalid_error();
			}
		}
		return true;
	}

	private function update_biography_visibility( int $field_id, array $current, array $definition, bool &$effect_started ): array|WP_Error {
		$checked = $this->validate_biography_update( $definition, $current );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$effect_started = true;
		$visibility = $this->update_visibility_metadata( $field_id, $current['visibility'], $definition['visibility'] );
		if ( is_wp_error( $visibility ) ) {
			$this->invalidate_definitions( [ $field_id ] );
			return $this->uncertain_error( $field_id );
		}
		$this->invalidate_definitions( [ $field_id ] );
		$updated = $this->load_definition( $field_id );
		if ( is_wp_error( $updated ) || ! $this->updated_definition_matches_input( $updated, $field_id, $current, $definition ) ) {
			$this->invalidate_definitions( [ $field_id ] );
			return $this->uncertain_error( $field_id );
		}
		return [ 'success' => true, 'field_id' => $field_id, 'definition' => $updated ];
	}

	private function validate_update_semantics( array $definition, array $current, object $field ): true|WP_Error {
		if ( ( ! $current['supports_required'] || ! $current['can_delete'] ) && $definition['native_required'] !== $current['native_required'] ) {
			return $this->invalid_error();
		}
		$levels = $this->visibility_levels();
		if ( is_wp_error( $levels ) ) {
			return $levels;
		}
		if ( ! in_array( $definition['visibility']['default_visibility'], $levels, true ) ) {
			return $this->invalid_error();
		}
		if ( ! $this->field_supports_visibility( $field ) && $definition['visibility'] !== $current['visibility'] ) {
			return $this->invalid_error();
		}
		$member_types = $this->registered_member_types();
		if ( is_wp_error( $member_types ) ) {
			return $member_types;
		}
		$submitted = $definition['member_types'];
		if ( count( $submitted ) > count( $member_types ) + 1 ) {
			return $this->invalid_error();
		}
		$seen = [];
		foreach ( $submitted as $type ) {
			if ( ! is_string( $type ) || '' === $type || array_key_exists( "\0" . $type, $seen ) ) {
				return $this->invalid_error();
			}
			$seen[ "\0" . $type ] = true;
		}
		if ( in_array( '_none', $submitted, true ) ) {
			return [ '_none' ] === $submitted ? true : $this->invalid_error();
		}
		foreach ( $submitted as $type ) {
			if ( 'null' !== $type && ! in_array( $type, $member_types, true ) ) {
				return $this->invalid_error();
			}
		}
		return true;
	}

	private function plan_choices( array $submitted, array $current_rows, bool $supports_options ): array|WP_Error {
		if ( ! $supports_options ) {
			if ( [] !== $current_rows ) {
				return $this->backend_error();
			}
			return [] === $submitted ? [ 'existing' => [], 'new' => [] ] : $this->invalid_error();
		}
		if ( count( $submitted ) > self::MAX_CHOICES ) {
			return $this->invalid_error();
		}
		$existing = [];
		foreach ( $current_rows as $row ) {
			$id = $this->positive_integer( $row->id ?? null );
			$field = $this->field_from_row( $row );
			if ( null === $id || is_wp_error( $field ) ) {
				return $this->backend_error();
			}
			$existing[ $id ] = [ 'id' => $id, 'value' => $field->name, 'order' => $this->integer( $row->option_order ?? null ), 'default' => $this->native_boolean( $row->is_default_option ?? null ), 'row' => $row ];
			if ( null === $existing[ $id ]['order'] || null === $existing[ $id ]['default'] || ! is_string( $existing[ $id ]['value'] ) ) {
				return $this->backend_error();
			}
		}
		$seen_ids = [];
		$seen_values = [];
		$seen_orders = [];
		$planned_existing = [];
		$planned_new = [];
		foreach ( $submitted as $choice ) {
			if ( ! is_array( $choice ) || ! $this->exact_keys( $choice, [ 'id', 'value', 'order' ] ) || ! is_int( $choice['id'] ) || $choice['id'] < 0 || ! $this->plain_text( $choice['value'], self::MAX_CHOICE_VALUE_CHARS, false ) ) {
				return $this->invalid_error();
			}
			$order = $this->integer( $choice['order'] );
			if ( null === $order || $order <= 0 || $order > 2147483647 || array_key_exists( $order, $seen_orders ) ) {
				return $this->invalid_error();
			}
			$seen_orders[ $order ] = true;
			$value_key = "\0" . $choice['value'];
			if ( array_key_exists( $value_key, $seen_values ) ) {
				return $this->invalid_error();
			}
			$seen_values[ $value_key ] = true;
			if ( 0 === $choice['id'] ) {
				$planned_new[] = [ 'value' => $choice['value'], 'order' => $order ];
				continue;
			}
			$id = $choice['id'];
			if ( ! array_key_exists( $id, $existing ) || array_key_exists( $id, $seen_ids ) || ! self::native_readback_matches( $existing[ $id ]['value'] ?? null, $choice['value'] ) ) {
				return $this->invalid_error();
			}
			$seen_ids[ $id ] = true;
			$planned_existing[] = [ 'id' => $id, 'order' => $order, 'original' => $existing[ $id ], 'row' => $existing[ $id ]['row'] ];
		}
		if ( count( $seen_ids ) !== count( $existing ) ) {
			return $this->invalid_error();
		}
		return [ 'existing' => $planned_existing, 'new' => $planned_new ];
	}

	private function validate_no_nested_children( array $child_ids ): true|WP_Error {
		if ( [] === $child_ids ) {
			return true;
		}
		$database = $this->database();
		$table = $this->fields_table();
		if ( null === $database || is_wp_error( $table ) || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'get_results' ) || ! $this->has_last_error( $database ) ) {
			return $this->backend_error();
		}
		foreach ( array_chunk( array_values( array_unique( $child_ids ) ), 500 ) as $batch ) {
			$placeholders = implode( ', ', array_fill( 0, count( $batch ), '%d' ) );
			$args = array_merge( [ $table ], $batch );
			try {
				$database->last_error = '';
				$query = $database->prepare( "SELECT id, parent_id FROM %i WHERE parent_id IN ({$placeholders}) ORDER BY parent_id ASC, id ASC", ...$args );
				$rows = is_string( $query ) ? $database->get_results( $query ) : false;
			} catch ( Throwable $error ) {
				return $this->backend_error();
			}
			if ( $this->database_failed( $database ) || ! is_array( $rows ) ) {
				return $this->backend_error();
			}
			if ( [] !== $rows ) {
				return $this->invalid_error();
			}
		}
		return true;
	}

	private function compare_and_set_field_row( object $database, object $original_row, array $updates ): int|WP_Error {
		$table = $this->fields_table();
		if ( is_wp_error( $table ) || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'query' ) || ! $this->has_last_error( $database ) ) {
			return $this->backend_error();
		}
		$placeholders = [
			'id' => '%d',
			'group_id' => '%d',
			'parent_id' => '%d',
			'type' => '%s',
			'name' => '%s',
			'description' => '%s',
			'is_required' => '%d',
			'order_by' => '%s',
			'field_order' => '%d',
			'option_order' => '%d',
			'can_delete' => '%d',
			'is_default_option' => '%d',
		];
		if ( [] === $updates || array_diff_key( $updates, $placeholders ) !== [] ) {
			return $this->backend_error();
		}
		$set_clauses = [];
		$args = [ $table ];
		foreach ( $updates as $column => $value ) {
			$kind = self::FIELD_TABLE_COLUMNS[ $column ] ?? null;
			if ( 'integer' === $kind ) {
				$value = $this->integer( $value );
				if ( null === $value ) {
					return $this->backend_error();
				}
			} elseif ( 'text' !== $kind || ! is_string( $value ) ) {
				return $this->backend_error();
			}
			$set_clauses[] = $column . ' = ' . $placeholders[ $column ];
			$args[] = $value;
		}
		$where = [];
		foreach ( self::FIELD_TABLE_COLUMNS as $column => $kind ) {
			if ( ! property_exists( $original_row, $column ) ) {
				return $this->backend_error();
			}
			if ( 'integer' === $kind ) {
				$value = $this->integer( $original_row->{$column} );
				if ( null === $value ) {
					return $this->backend_error();
				}
				$where[] = $column . ' = %d';
				$args[] = $value;
			} else {
				if ( ! is_string( $original_row->{$column} ) ) {
					return $this->backend_error();
				}
				$where[] = 'BINARY ' . $column . ' = BINARY %s';
				$args[] = $original_row->{$column};
			}
		}
		$query_template = 'UPDATE %i SET ' . implode( ', ', $set_clauses ) . ' WHERE ' . implode( ' AND ', $where );
		try {
			$database->last_error = '';
			$query = $database->prepare( $query_template, ...$args );
			$result = is_string( $query ) ? $database->query( $query ) : false;
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( $this->database_failed( $database ) || false === $result || ! is_int( $result ) ) {
			return $this->backend_error();
		}
		if ( $result > 1 ) {
			return $this->backend_error();
		}
		return $result;
	}

	private function run_before_save_contract( object $field, array $updates ): true|WP_Error {
		if ( ! function_exists( 'apply_filters' ) || ! function_exists( 'do_action_ref_array' ) || ! method_exists( $field, 'field_type_supports' ) ) {
			return $this->backend_error();
		}
		$baseline = $this->native_field_snapshot( $field );
		if ( is_wp_error( $baseline ) ) {
			return $baseline;
		}
		foreach ( $updates as $property => $value ) {
			$field->{$property} = $value;
		}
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
		try {
			foreach ( $filters as $property => $filter ) {
				$field->{$property} = apply_filters( $filter, $field->{$property}, $field->id );
			}
			if ( ! function_exists( 'bp_xprofile_create_field_type' ) ) {
				return $this->backend_error();
			}
			$type_object = bp_xprofile_create_field_type( $field->type );
			if ( ! is_object( $type_object ) ) {
				return $this->backend_error();
			}
			$field->type_obj = $type_object;
			if ( property_exists( $type_object, 'field_obj' ) ) {
				$type_object->field_obj = $field;
			}
			do_action_ref_array( 'xprofile_field_before_save', [ $field ] );
		} catch ( Throwable $error ) {
			return $this->uncertain_error( $this->positive_integer( $field->id ?? null ) );
		}
		if ( ! $this->filtered_field_matches_update( $field, $baseline, $updates ) ) {
			return $this->uncertain_error( $this->positive_integer( $field->id ?? null ) );
		}
		return true;
	}

	private function native_field_snapshot( object $field ): array|WP_Error {
		$snapshot = [];
		foreach ( self::FIELD_TABLE_COLUMNS as $column => $kind ) {
			if ( ! property_exists( $field, $column ) ) {
				return $this->backend_error();
			}
			$value = $field->{$column};
			if ( 'integer' === $kind ) {
				$value = $this->integer( $value );
				if ( null === $value ) {
					return $this->backend_error();
				}
			} elseif ( ! is_string( $value ) ) {
				return $this->backend_error();
			}
			$snapshot[ $column ] = $value;
		}
		return $snapshot;
	}

	private function filtered_field_matches_update( object $field, array $baseline, array $updates ): bool {
		foreach ( $baseline as $column => $original_value ) {
			$value = $field->{$column} ?? null;
			$expected = array_key_exists( $column, $updates ) ? $updates[ $column ] : $original_value;
			if ( in_array( $column, [ 'name', 'description' ], true ) ) {
				if ( ! is_string( $expected ) || ! self::native_text_matches( $value, $expected ) ) return false;
				continue;
			}
			if ( array_key_exists( $column, $updates ) ) {
				if ( 'is_required' === $column ) {
					if ( $this->native_boolean( $value ) !== $this->native_boolean( $expected ) ) {
						return false;
					}
				} elseif ( 'integer' === self::FIELD_TABLE_COLUMNS[ $column ] ) {
					if ( $this->integer( $value ) !== $this->integer( $expected ) ) {
						return false;
					}
				} elseif ( $value !== $expected ) {
					return false;
				}
			} elseif ( $value !== $original_value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * BuddyPress save filters add one layer of slashes, and wp_filter_kses stores a bare & as &amp;.
	 */
	private static function native_text_matches( mixed $actual, string $expected ): bool {
		return is_string( $actual ) && in_array( $actual, [ $expected, addslashes( $expected ), addslashes( wp_kses_normalize_entities( $expected ) ) ], true );
	}

	/** A field read back from BuddyPress has its slashes removed, so only the encoded & differs from what was sent. */
	private static function native_readback_matches( mixed $actual, string $expected ): bool {
		return is_string( $actual ) && in_array( $actual, [ $expected, wp_kses_normalize_entities( $expected ) ], true );
	}

	private function run_after_save_contract( object $field ): true|WP_Error {
		if ( ! function_exists( 'do_action_ref_array' ) ) {
			return $this->backend_error();
		}
		try {
			do_action_ref_array( 'xprofile_field_after_save', [ $field ] );
		} catch ( Throwable $error ) {
			return $this->uncertain_error( $this->positive_integer( $field->id ?? null ) );
		}
		return true;
	}

	private function update_visibility_metadata( int $field_id, array $current, array $new ): true|WP_Error {
		foreach ( [ 'default_visibility', 'allow_custom_visibility' ] as $key ) {
			if ( $current[ $key ] === $new[ $key ] ) {
				continue;
			}
			$updated = $this->update_field_meta( $field_id, $key, $new[ $key ] );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		}
		return true;
	}

	private function update_field_meta( int $field_id, string $key, string $value ): true|WP_Error {
		if ( ! function_exists( 'bp_xprofile_update_meta' ) ) {
			return $this->backend_error();
		}
		try {
			$result = bp_xprofile_update_meta( $field_id, 'field', $key, $value );
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		return false === $result ? $this->backend_error() : true;
	}

	private function replace_member_types( int $field_id, object $root_row, object $updated_field, array $member_types ): true|WP_Error {
		if ( ! function_exists( 'bp_xprofile_delete_meta' ) || ! function_exists( 'bp_xprofile_add_meta' ) || ! function_exists( 'do_action_ref_array' ) ) {
			return $this->backend_error();
		}

		$action_row = clone $root_row;
		foreach ( [ 'name', 'description', 'is_required', 'field_order' ] as $property ) {
			if ( ! property_exists( $action_row, $property ) || ! property_exists( $updated_field, $property ) ) {
				return $this->backend_error();
			}
			$action_row->{$property} = $updated_field->{$property};
		}
		$field = $this->field_from_row( $action_row );
		if ( is_wp_error( $field ) || $this->positive_integer( $field->id ?? null ) !== $field_id ) {
			return $this->backend_error();
		}

		try {
			$this->invalidate_definitions( [ $field_id ] );
			$current_member_types = $this->read_member_types( $field_id );
			if ( is_wp_error( $current_member_types ) ) {
				return $current_member_types;
			}
			if ( [] !== $current_member_types && false === bp_xprofile_delete_meta( $field_id, 'field', 'member_type' ) ) {
				return $this->backend_error();
			}

			$this->invalidate_definitions( [ $field_id ] );
			$empty_readback = $this->read_member_types( $field_id );
			if ( is_wp_error( $empty_readback ) || [] !== $empty_readback ) {
				return $this->backend_error();
			}
			foreach ( $member_types as $member_type ) {
				if ( false === bp_xprofile_add_meta( $field_id, 'field', 'member_type', $member_type ) ) {
					return $this->backend_error();
				}
			}

			$this->invalidate_definitions( [ $field_id ] );
			do_action_ref_array( 'bp_xprofile_field_set_member_type', [ $field ] );
			$this->invalidate_definitions( [ $field_id ] );
			$readback = $this->read_member_types( $field_id );
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		return ! is_wp_error( $readback ) && $readback === $member_types ? true : $this->backend_error();
	}

	private function save_new_parent_with_scoped_choices( object $field ) {
		if ( ! method_exists( $field, 'save' ) ) {
			return false;
		}
		$type = $field->type;
		$expected_properties = [
			'group_id' => $field->group_id,
			'parent_id' => 0,
			'type' => $type,
			'name' => $field->name,
			'description' => $field->description,
			'is_required' => 0,
			'order_by' => '',
			'field_order' => $field->field_order,
			'option_order' => 0,
			'can_delete' => 1,
			'is_default_option' => 0,
		];
		$option_key = $type . '_option';
		$default_key = 'isDefault_' . $type . '_option';
		$post_was_set = array_key_exists( '_POST', $GLOBALS );
		$old_post = $GLOBALS['_POST'] ?? null;
		$post = is_array( $old_post ) ? $old_post : [];
		$old_option_exists = array_key_exists( $option_key, $post );
		$old_option = $post[ $option_key ] ?? null;
		$old_default_exists = array_key_exists( $default_key, $post );
		$old_default = $post[ $default_key ] ?? null;
		if ( in_array( $type, self::CHOICE_TYPES, true ) ) {
			$post[ $option_key ] = [];
			$post[ $default_key ] = [];
		}
		$GLOBALS['_POST'] = $post;
		try {
			return $this->save_new_field_with_scoped_guard(
				$field,
				$expected_properties,
				in_array( $type, self::CHOICE_TYPES, true )
			);
		} finally {
			if ( is_array( $old_post ) ) {
				if ( $old_option_exists ) {
					$old_post[ $option_key ] = $old_option;
				} else {
					unset( $old_post[ $option_key ] );
				}
				if ( $old_default_exists ) {
					$old_post[ $default_key ] = $old_default;
				} else {
					unset( $old_post[ $default_key ] );
				}
				$GLOBALS['_POST'] = $old_post;
			} elseif ( $post_was_set ) {
				$GLOBALS['_POST'] = $old_post;
			} else {
				unset( $GLOBALS['_POST'] );
			}
		}
	}

	private function created_root_matches_input( object $field, array $input ): bool {
		return $this->positive_integer( $field->group_id ?? null ) === $input['group_id']
			&& 0 === $this->integer( $field->parent_id ?? null )
			&& ( $field->type ?? null ) === $input['native_type']
			&& self::native_text_matches( $field->name ?? null, $input['name'] )
			&& self::native_text_matches( $field->description ?? null, $input['description'] )
			&& false === $this->native_boolean( $field->is_required ?? null )
			&& $this->integer( $field->field_order ?? null ) === $input['order']
			&& true === $this->native_boolean( $field->can_delete ?? null )
			&& 0 === $this->integer( $field->is_default_option ?? null );
	}

	private function created_definition_matches_input( array $created, array $input ): bool {
		if ( $created['group_id'] !== $input['group_id'] || $created['native_type'] !== $input['native_type'] || ! self::native_readback_matches( $created['name'] ?? null, $input['name'] ) || ! self::native_readback_matches( $created['description'] ?? null, $input['description'] ) || true === $created['native_required'] || $created['order'] !== $input['order'] || false === $created['can_delete'] || $created['visibility'] !== [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ] || [] !== $created['member_types'] || count( $created['choices'] ) !== count( $input['choices'] ) ) {
			return false;
		}
		foreach ( $input['choices'] as $index => $choice ) {
			$actual = $created['choices'][ $index ] ?? null;
			if ( ! is_array( $actual ) || ! self::native_readback_matches( $actual['value'] ?? null, $choice['value'] ) || $actual['order'] !== $index + 1 || true === $actual['default'] ) {
				return false;
			}
		}
		return true;
	}

	private function updated_definition_matches_input( array $updated, int $field_id, array $original, array $input ): bool {
		if ( $updated['id'] !== $field_id || $updated['group_id'] !== $original['group_id'] || $updated['native_type'] !== $original['native_type'] || ! self::native_readback_matches( $updated['name'] ?? null, $input['name'] ) || ! self::native_readback_matches( $updated['description'] ?? null, $input['description'] ) || $updated['native_required'] !== $input['native_required'] || $updated['order'] !== $input['order'] || $updated['visibility'] !== $input['visibility'] || $updated['member_types'] !== $input['member_types'] || $updated['can_delete'] !== $original['can_delete'] || $updated['supports_required'] !== $original['supports_required'] || $updated['supports_options'] !== $original['supports_options'] || $updated['wp_user_key'] !== $original['wp_user_key'] ) {
			return false;
		}
		if ( count( $updated['choices'] ) !== count( $input['choices'] ) ) {
			return false;
		}
		$actual_by_id = [];
		foreach ( $updated['choices'] as $choice ) {
			if ( array_key_exists( $choice['id'], $actual_by_id ) ) {
				return false;
			}
			$actual_by_id[ $choice['id'] ] = $choice;
		}
		$used_ids = [];
		foreach ( $input['choices'] as $choice ) {
			if ( 0 === $choice['id'] ) {
				$matches = [];
				foreach ( $updated['choices'] as $actual ) {
					if ( self::native_readback_matches( $actual['value'] ?? null, $choice['value'] ) && $actual['order'] === $choice['order'] && false === $actual['default'] && ! array_key_exists( $actual['id'], $used_ids ) ) {
						$matches[] = $actual;
					}
				}
				if ( 1 !== count( $matches ) ) {
					return false;
				}
				$used_ids[ $matches[0]['id'] ] = true;
			} else {
				$actual = $actual_by_id[ $choice['id'] ] ?? null;
				$original_choice = null;
				foreach ( $original['choices'] as $candidate ) {
					if ( $candidate['id'] === $choice['id'] ) {
						$original_choice = $candidate;
						break;
					}
				}
				if ( ! is_array( $actual ) || ! is_array( $original_choice ) || $actual['value'] !== $original_choice['value'] || ! self::native_readback_matches( $actual['value'] ?? null, $choice['value'] ) || $actual['order'] !== $choice['order'] || $actual['default'] !== $original_choice['default'] || array_key_exists( $choice['id'], $used_ids ) ) {
					return false;
				}
				$used_ids[ $choice['id'] ] = true;
			}
		}
		return count( $used_ids ) === count( $updated['choices'] );
	}

	private function root_row_matches_update( object $row, array $definition ): bool {
		return self::native_text_matches( $row->name ?? null, $definition['name'] )
			&& self::native_text_matches( $row->description ?? null, $definition['description'] )
			&& $this->native_boolean( $row->is_required ?? null ) === $definition['native_required']
			&& $this->integer( $row->field_order ?? null ) === $definition['order'];
	}

	private function root_row_immutable_matches( object $left, object $right ): bool {
		foreach ( [ 'id', 'group_id', 'parent_id', 'type', 'can_delete', 'order_by', 'option_order', 'is_default_option' ] as $property ) {
			if ( ! property_exists( $left, $property ) || ! property_exists( $right, $property ) ) {
				return false;
			}
			if ( in_array( $property, [ 'id', 'group_id', 'parent_id', 'can_delete', 'option_order', 'is_default_option' ], true ) ) {
				if ( $this->integer( $left->{$property} ) !== $this->integer( $right->{$property} ) ) {
					return false;
				}
			} elseif ( $left->{$property} !== $right->{$property} ) {
				return false;
			}
		}
		return true;
	}

	private function field_from_row( object $row ) {
		if ( ! function_exists( 'xprofile_get_field' ) ) {
			return $this->backend_error();
		}
		try {
			$field = xprofile_get_field( $row, null, false );
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( ! is_object( $field ) || $this->positive_integer( $field->id ?? null ) !== $this->positive_integer( $row->id ?? null ) ) {
			return $this->backend_error();
		}
		return $field;
	}

	private function new_field_object(): object {
		if ( ! class_exists( 'BP_XProfile_Field' ) ) {
			return $this->backend_error();
		}
		try {
			$field = new BP_XProfile_Field();
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		return $field;
	}

	private function save_new_choice( int $parent_id, int $group_id, string $value, int $order ): int|WP_Error {
		$field = $this->new_field_object();
		if ( is_wp_error( $field ) ) {
			return $field;
		}
		$database = $this->database();
		if ( null === $database || ! property_exists( $database, 'insert_id' ) || ! method_exists( $field, 'save' ) ) {
			return $this->backend_error();
		}
		$field->group_id = $group_id;
		$field->parent_id = $parent_id;
		$field->type = 'option';
		$field->name = $value;
		$field->description = '';
		$field->is_required = 0;
		$field->field_order = 0;
		$field->option_order = $order;
		$field->order_by = '';
		$field->can_delete = 1;
		$field->is_default_option = 0;
		try {
			$database->insert_id = 0;
			$result = $this->save_new_field_with_scoped_guard(
				$field,
				[
					'group_id' => $group_id,
					'parent_id' => $parent_id,
					'type' => 'option',
					'name' => $value,
					'description' => '',
					'is_required' => 0,
					'order_by' => '',
					'field_order' => 0,
					'option_order' => $order,
					'can_delete' => 1,
					'is_default_option' => 0,
				],
				false
			);
		} catch ( Throwable $error ) {
			$id = $this->positive_integer( $field->id ?? null );
			$this->invalidate_definitions( null === $id ? [] : [ $id ] );
			return $this->uncertain_error( $id );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$id = $this->positive_integer( $field->id ?? null );
		if ( false === $result || null === $id || $this->positive_integer( $result ) !== $id ) {
			$this->invalidate_definitions( null === $id ? [] : [ $id ] );
			return $this->uncertain_error( $id );
		}
		$row = $this->read_child_row( $id, $parent_id );
		if ( is_wp_error( $row ) || null === $row || ! $this->valid_choice_row( $row, $parent_id, $group_id ) ) {
			$this->invalidate_definitions( [ $id ] );
			return $this->uncertain_error( $id );
		}
		$readback_field = $this->field_from_row( $row );
		if ( is_wp_error( $readback_field ) || ! self::native_readback_matches( $readback_field->name ?? null, $value ) || $this->integer( $row->option_order ) !== $order || false !== $this->native_boolean( $row->is_default_option ) ) {
			$this->invalidate_definitions( [ $id ] );
			return $this->uncertain_error( $id );
		}
		return $id;
	}

	private function save_new_field_with_scoped_guard( object $field, array $expected_properties, bool $supports_options ) {
		if ( ! method_exists( $field, 'save' ) || ! function_exists( 'add_action' ) || ! function_exists( 'remove_action' ) || ! function_exists( 'do_action_ref_array' ) ) {
			return $this->backend_error();
		}
		$expected_keys = array_keys( self::FIELD_TABLE_COLUMNS );
		$expected_keys = array_values( array_diff( $expected_keys, [ 'id' ] ) );
		if ( count( $expected_properties ) !== count( $expected_keys ) || array_diff( $expected_keys, array_keys( $expected_properties ) ) !== [] || array_diff( array_keys( $expected_properties ), $expected_keys ) !== [] ) {
			return $this->backend_error();
		}
		$guard_rejected = false;
		$guard = static function ( $subject ) use ( $field, $expected_properties, $supports_options, &$guard_rejected ): void {
			if ( $subject !== $field ) {
				return;
			}
			if ( ! property_exists( $subject, 'id' ) || null !== $subject->id ) {
				$guard_rejected = true;
				throw new UnexpectedValueException();
			}
			foreach ( $expected_properties as $property => $expected ) {
				if ( in_array( $property, [ 'name', 'description' ], true ) && is_string( $expected ) && self::native_text_matches( $subject->{$property} ?? null, $expected ) ) {
					continue;
				}
				if ( ! property_exists( $subject, $property ) || $subject->{$property} !== $expected ) {
					$guard_rejected = true;
					throw new UnexpectedValueException();
				}
			}
			$type_object = $subject->type_obj ?? null;
			if ( ! is_object( $type_object ) || ! property_exists( $type_object, 'supports_options' ) || $type_object->supports_options !== $supports_options || ( property_exists( $type_object, 'field_obj' ) && null !== $type_object->field_obj && $type_object->field_obj !== $field ) ) {
				$guard_rejected = true;
				throw new UnexpectedValueException();
			}
		};
		try {
			add_action( 'xprofile_field_before_save', $guard, PHP_INT_MAX, 1 );
			try {
				return $field->save();
			} catch ( Throwable $error ) {
				if ( $guard_rejected ) {
					return $this->backend_error();
				}
				throw $error;
			}
		} finally {
			remove_action( 'xprofile_field_before_save', $guard, PHP_INT_MAX );
		}
	}

	private function read_child_row( int $choice_id, int $parent_id ) {
		$database = $this->database();
		$table = $this->fields_table();
		if ( null === $database || is_wp_error( $table ) || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'get_row' ) || ! $this->has_last_error( $database ) ) {
			return $this->backend_error();
		}
		try {
			$database->last_error = '';
			$query = $database->prepare( 'SELECT * FROM %i WHERE id = %d AND parent_id = %d', $table, $choice_id, $parent_id );
			$row = is_string( $query ) ? $database->get_row( $query ) : false;
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( $this->database_failed( $database ) || false === $row ) {
			return $this->backend_error();
		}
		if ( null === $row ) {
			return null;
		}
		return $row;
	}

	private function child_row_matches_update( object $row, object $original, int $order ): bool {
		foreach ( self::FIELD_TABLE_COLUMNS as $column => $kind ) {
			if ( ! property_exists( $row, $column ) || ! property_exists( $original, $column ) ) {
				return false;
			}
			if ( 'option_order' === $column ) {
				if ( $this->integer( $row->{$column} ) !== $order ) {
					return false;
				}
			} elseif ( 'integer' === $kind ) {
				if ( $this->integer( $row->{$column} ) !== $this->integer( $original->{$column} ) ) {
					return false;
				}
			} elseif ( $row->{$column} !== $original->{$column} ) {
				return false;
			}
		}
		return true;
	}

	private function field_supports_visibility( object $field ): bool {
		if ( ! method_exists( $field, 'field_type_supports' ) ) {
			return false;
		}
		try {
			return true === $field->field_type_supports( 'allow_custom_visibility' );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	private function is_wordpress_backed( object $field, string $type ): bool {
		$type_object = $field->type_obj ?? null;
		return in_array( $type, [ 'wp-biography', 'wp-textbox' ], true )
			|| ( is_object( $type_object ) && property_exists( $type_object, 'wp_user_key' ) && is_string( $type_object->wp_user_key ) && '' !== $type_object->wp_user_key );
	}

	private function safe_wp_user_key( object $field, object $type_object, string $type ): ?string {
		if ( ! $this->is_wordpress_backed( $field, $type ) || ! property_exists( $type_object, 'wp_user_key' ) || ! is_string( $type_object->wp_user_key ) ) {
			return null;
		}
		$allowed = 'wp-biography' === $type ? [ 'description' ] : ( 'wp-textbox' === $type ? [ 'first_name', 'last_name', 'nickname', 'description', 'user_url' ] : [] );
		if ( ! in_array( $type_object->wp_user_key, $allowed, true ) ) {
			return null;
		}
		if ( function_exists( 'bp_xprofile_get_wp_user_keys' ) ) {
			try {
				$keys = bp_xprofile_get_wp_user_keys();
			} catch ( Throwable $error ) {
				return null;
			}
			if ( is_array( $keys ) && ! in_array( $type_object->wp_user_key, $keys, true ) ) {
				return null;
			}
		}
		return $type_object->wp_user_key;
	}

	private function visibility_levels(): array|WP_Error {
		if ( ! function_exists( 'bp_xprofile_get_visibility_levels' ) ) {
			return $this->backend_error();
		}
		try {
			$levels = bp_xprofile_get_visibility_levels();
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( ! is_array( $levels ) ) {
			return $this->backend_error();
		}
		return array_is_list( $levels ) ? $levels : array_keys( $levels );
	}

	private function registered_member_types(): array|WP_Error {
		if ( ! function_exists( 'bp_get_member_types' ) ) {
			return $this->backend_error();
		}
		try {
			$types = bp_get_member_types();
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		if ( ! is_array( $types ) ) {
			return $this->backend_error();
		}
		$output = [];
		foreach ( $types as $key => $type ) {
			$slug = is_string( $key ) ? $key : ( is_object( $type ) ? ( $type->name ?? null ) : null );
			if ( ! is_string( $slug ) || '' === $slug ) {
				return $this->backend_error();
			}
			$output[] = $slug;
		}
		return array_values( array_unique( $output ) );
	}

	private function valid_original_definition( array $original ): string|WP_Error {
		$keys = [ 'id', 'group_id', 'native_type', 'name', 'description', 'native_required', 'order', 'choices', 'visibility', 'member_types', 'can_delete', 'supports_required', 'supports_options', 'wp_user_key', 'management_revision' ];
		if ( ! $this->exact_keys( $original, $keys ) || ! is_int( $original['id'] ) || $original['id'] <= 0 || ! is_int( $original['group_id'] ) || $original['group_id'] <= 0 || ! is_string( $original['native_type'] ) || '' === $original['native_type'] || ! is_string( $original['name'] ) || ! is_string( $original['description'] ) || ! is_bool( $original['native_required'] ) || ! is_int( $original['order'] ) || ! is_array( $original['choices'] ) || ! array_is_list( $original['choices'] ) || ! is_array( $original['visibility'] ) || ! $this->exact_keys( $original['visibility'], [ 'default_visibility', 'allow_custom_visibility' ] ) || ! is_string( $original['visibility']['default_visibility'] ) || ! in_array( $original['visibility']['allow_custom_visibility'], [ 'allowed', 'disabled' ], true ) || ! is_array( $original['member_types'] ) || ! array_is_list( $original['member_types'] ) || ! is_bool( $original['can_delete'] ) || ! is_bool( $original['supports_required'] ) || ! is_bool( $original['supports_options'] ) || ( null !== $original['wp_user_key'] && ! is_string( $original['wp_user_key'] ) ) || ! is_string( $original['management_revision'] ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $original['management_revision'] ) ) {
			return $this->invalid_error();
		}
		$choice_ids = [];
		foreach ( $original['choices'] as $choice ) {
			if ( ! is_array( $choice ) || ! $this->exact_keys( $choice, [ 'id', 'value', 'order', 'default' ] ) || ! is_int( $choice['id'] ) || $choice['id'] <= 0 || ! is_string( $choice['value'] ) || ! is_int( $choice['order'] ) || ! is_bool( $choice['default'] ) || array_key_exists( $choice['id'], $choice_ids ) ) {
				return $this->invalid_error();
			}
			$choice_ids[ $choice['id'] ] = true;
		}
		foreach ( $original['member_types'] as $member_type ) {
			if ( ! is_string( $member_type ) ) {
				return $this->invalid_error();
			}
		}
		$revision = $original['management_revision'];
		unset( $original['management_revision'] );
		$computed = $this->canonical_hash( $original );
		return ! is_wp_error( $computed ) && hash_equals( $revision, $computed ) ? $revision : $this->invalid_error();
	}

	private function valid_root_row( $row ): bool {
		return $this->valid_field_row( $row )
			&& null !== $this->positive_integer( $row->id )
			&& null !== $this->positive_integer( $row->group_id )
			&& '' !== $row->type
			&& 0 === $this->integer( $row->parent_id );
	}

	private function valid_field_row( $row ): bool {
		if ( ! is_object( $row ) ) {
			return false;
		}
		foreach ( self::FIELD_TABLE_COLUMNS as $column => $kind ) {
			if ( ! property_exists( $row, $column ) ) {
				return false;
			}
			if ( 'integer' === $kind ? null === $this->integer( $row->{$column} ) : ! is_string( $row->{$column} ) ) {
				return false;
			}
		}
		return true;
	}

	private function valid_choice_row( $row, int $parent_id, int $group_id ): bool {
		return $this->valid_field_row( $row )
			&& $this->positive_integer( $row->id ) !== null
			&& $this->positive_integer( $row->group_id ) === $group_id
			&& $this->positive_integer( $row->parent_id ) === $parent_id
			&& 'option' === $row->type
			&& is_string( $row->name )
			&& null !== $this->integer( $row->option_order )
			&& null !== $this->native_boolean( $row->is_default_option );
	}

	private function plain_text( $value, int $maximum_chars, bool $allow_empty ): bool {
		if ( ! is_string( $value ) || ( ! $allow_empty && '' === trim( $value ) ) || 1 !== preg_match( '//u', $value ) || str_contains( $value, "\0" ) ) {
			return false;
		}
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			try {
				if ( wp_strip_all_tags( $value ) !== trim( $value ) ) {
					return false;
				}
			} catch ( Throwable $error ) {
				return false;
			}
		} elseif ( preg_match( '/<[^>]*>/', $value ) ) {
			return false;
		}
		$count = preg_match_all( '/./us', $value, $matches );
		return false !== $count && $count <= $maximum_chars;
	}

	private function exact_keys( array $value, array $expected ): bool {
		$keys = array_keys( $value );
		sort( $keys, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $keys === $expected;
	}

	private function canonical_hash( array $value ): string|WP_Error {
		$canonical = $this->canonicalize( $value );
		$json = json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) ? hash( 'sha256', $json ) : $this->backend_error();
	}

	private function canonicalize( array $value ): array {
		if ( array_is_list( $value ) ) {
			return array_map( function( $item ) {
				return is_array( $item ) ? $this->canonicalize( $item ) : $item;
			}, $value );
		}
		ksort( $value, SORT_STRING );
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = $this->canonicalize( $item );
			}
		}
		return $value;
	}

	private function fields_table(): string|WP_Error {
		if ( ! function_exists( 'buddypress' ) ) {
			return $this->backend_error();
		}
		try {
			$bp = buddypress();
		} catch ( Throwable $error ) {
			return $this->backend_error();
		}
		$table = is_object( $bp ) && isset( $bp->profile->table_name_fields ) ? $bp->profile->table_name_fields : null;
		return is_string( $table ) && '' !== $table ? $table : $this->backend_error();
	}

	private function database(): ?object {
		$database = $this->database;
		if ( null === $database ) {
			$database = $GLOBALS['wpdb'] ?? null;
		}
		return is_object( $database ) ? $database : null;
	}

	private function with_database_context( callable $callback ) {
		$database = $this->database();
		if ( null === $database ) {
			return $this->backend_error();
		}
		$had_database = array_key_exists( 'wpdb', $GLOBALS );
		$previous_database = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $database;
		$restore_errors = false;
		$previous_suppressed = false;
		try {
			if ( method_exists( $database, 'suppress_errors' ) ) {
				$previous_suppressed = $database->suppress_errors( true );
				$restore_errors = true;
			}
			return $callback( $database );
		} finally {
			try {
				if ( $restore_errors ) {
					$database->suppress_errors( $previous_suppressed );
				}
			} finally {
				if ( $had_database ) {
					$GLOBALS['wpdb'] = $previous_database;
				} else {
					unset( $GLOBALS['wpdb'] );
				}
			}
		}
	}

	private function has_last_error( object $database ): bool {
		return property_exists( $database, 'last_error' );
	}

	private function database_failed( object $database ): bool {
		return ! property_exists( $database, 'last_error' ) || ! is_string( $database->last_error ) || '' !== trim( $database->last_error );
	}

	private function positive_integer( $value ): ?int {
		$integer = $this->integer( $value );
		return null !== $integer && $integer > 0 ? $integer : null;
	}

	private function integer( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/\A-?(?:0|[1-9][0-9]*)\z/D', $value ) && (string) (int) $value === $value ) {
			return (int) $value;
		}
		return null;
	}

	private function native_boolean( $value ): ?bool {
		if ( true === $value || 1 === $value || '1' === $value ) {
			return true;
		}
		if ( false === $value || 0 === $value || '0' === $value ) {
			return false;
		}
		return null;
	}

	private function invalid_error(): WP_Error {
		return $this->error( 'profile_native_invalid_definition', 'Native profile field definition is invalid.', 400 );
	}

	private function unsupported_error(): WP_Error {
		return $this->error( 'profile_native_type_unsupported', 'Native profile field type is not supported.', 400 );
	}

	private function not_found_error(): WP_Error {
		return $this->error( 'profile_native_field_not_found', 'Native profile field is unavailable.', 404 );
	}

	private function conflict_error(): WP_Error {
		return $this->error( 'profile_native_conflict', 'Native profile field has changed.', 409 );
	}

	private function backend_error(): WP_Error {
		return $this->error( 'profile_native_unavailable', 'Native profile field definitions are unavailable.', 503 );
	}

	private function uncertain_error( ?int $field_id = null ): WP_Error {
		$data = [ 'status' => 503 ];
		if ( null !== $field_id && $field_id > 0 ) {
			$data['field_id'] = $field_id;
		}
		return new WP_Error( 'profile_native_uncertain', 'Native profile field changes could not be verified.', $data );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
