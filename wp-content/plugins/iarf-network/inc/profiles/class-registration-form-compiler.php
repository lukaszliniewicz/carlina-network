<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-registration-integration-configuration.php';
require_once dirname( __DIR__ ) . '/identity/class-password-policy.php';
require_once __DIR__ . '/forms/class-registration-presentation.php';

/**
 * Compiles an inactive registration form draft into a safe public projection.
 *
 * This class is intentionally pure: it does not access WordPress services,
 * native profile storage, providers, or member values.
 */
final class IARF_Registration_Form_Compiler {
	private const FORM_INVALID = 'Registration form is invalid.';
	private const FIELD_UNAVAILABLE = 'This field is unavailable.';
	private const REQUIRED_FIELD_UNAVAILABLE = 'This required field is not available for registration. Allow registration in its field settings: a required field cannot be left off the form.';
	private const INTEGRATION_UNAVAILABLE = 'This integration is unavailable.';
	private const CHOOSE_OPTION = 'Choose a configured option.';
	private const CONDITION_INVALID = 'This condition is invalid.';
	private const COPY_INVALID = 'The label or help text has HTML, a broken link or is too long.';
	/** Presentation rule slugs an administrator can act on; the rest stay generic. */
	private const PRESENTATION_MESSAGES = [
		'presentation_empty_group' => 'Each answer group needs at least one answer.',
		'presentation_group_title' => 'Group titles are plain text of up to 120 characters, without links.',
		'presentation_group_description' => 'A group description has a broken link, HTML or more than 500 characters.',
		'presentation_choice_description' => 'An answer description has a broken link, HTML or more than 500 characters.',
		'presentation_duplicate_value' => 'An answer can belong to only one group.',
		'presentation_choices_unsupported' => 'Only choice questions can have answer groups or descriptions.',
	];
	private const SELECTION_MISMATCH = "Answers the integration refuses together must be in one set of answers that can't be chosen together.";
	private const COUNTRY_SOURCES = [ 'core.countries', 'iarf.countries' ];
	private const MAX_COMPOSITION_BYTES = 131072;
	private const MAX_COMPILED_DOCUMENT_BYTES = 1048576;
	private const MAX_ITEMS = 128;
	private const MAX_PROFILE_OUTPUTS = 16;
	private const EDITABLE_KINDS = [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ];
	private const CHOICE_KINDS = [ 'single_choice', 'multi_choice' ];
	private const ACCOUNT_KEYS = [ 'username', 'email', 'password', 'confirm_password' ];

	/**
	 * Compile a form composition against one successful Phase 1 snapshot.
	 *
	 * Strict compilation, for administrator saves, previews and publication, also
	 * requires every control an integration reads as a value to be in the form and
	 * the form's exclusive sets to cover the integration's refusals. The public
	 * form and sign-up compile leniently, so a newer rule never takes down a form
	 * that was valid when it was published.
	 *
	 * @return array|WP_Error
	 */
	public function compile( array $composition, array $catalogue, array $registry = [], array $prospective_member_types = [], bool $strict = false ): array|WP_Error {
		$registry = IARF_Registration_Integration_Configuration::resolve( $registry, $catalogue, $prospective_member_types );
		if ( is_wp_error( $registry ) ) return $this->form_error( [ 'integrations' => self::INTEGRATION_UNAVAILABLE ] );
		$schema_version = $composition['schema_version'] ?? null;
		if ( ! $this->json_tree_is_safe( $composition ) || ! $this->json_size_within_limit( $composition, self::MAX_COMPOSITION_BYTES ) ) {
			return $this->form_error( [ 'form' => self::FORM_INVALID ] );
		}
		if ( ! $this->exact_keys( $composition, [ 'schema_version', 'form_key', 'title', 'description', 'sections' ] )
			|| ! in_array( $schema_version, [ 1, 2 ], true )
			|| 'main' !== $composition['form_key']
			|| ! $this->copy_is_valid( $composition['title'], 1, 200 )
			|| ! $this->copy_is_valid( $composition['description'], 0, 2000 )
			|| ! IARF_Registration_Presentation::copy_links_are_valid( $composition['description'] )
			|| ! is_array( $composition['sections'] )
			|| ! array_is_list( $composition['sections'] )
			|| count( $composition['sections'] ) < 1
			|| count( $composition['sections'] ) > 20
		) {
			return $this->form_error( [ 'form' => self::FORM_INVALID ] );
		}

		$composition = $this->without_unbound_profile_items( $composition, $catalogue );

		if ( ! $this->json_tree_is_safe( $registry ) || ! $this->json_tree_is_safe( $catalogue )
			|| ! $this->registry_has_valid_root( $registry )
			|| ! $this->catalogue_has_valid_shape( $catalogue )
			|| ! $this->prospective_types_are_valid( $prospective_member_types )
		) {
			return $this->form_error( [ 'form' => self::FORM_INVALID ] );
		}

		$errors = [];
		$sections = [];
		$items_by_id = [];
		$profile_items_by_key = [];
		$control_keys = [];
		$consent_keys = [];
		$account_keys = [];
		$section_ids = [];
		$total_items = 0;

		foreach ( $composition['sections'] as $section ) {
			if ( ! is_array( $section ) || ! $this->exact_keys( $section, [ 'id', 'title', 'description', 'items' ] ) ) {
				$this->add_error( $errors, 'sections', self::FORM_INVALID );
				continue;
			}
			if ( ! is_string( $section['id'] ) || ! $this->valid_section_id( $section['id'] ) || isset( $section_ids[ $section['id'] ] )
				|| ! $this->copy_is_valid( $section['title'], 1, 200 )
				|| ! $this->copy_is_valid( $section['description'], 0, 2000 )
				|| ! IARF_Registration_Presentation::copy_links_are_valid( $section['description'] )
				|| ! is_array( $section['items'] )
				|| ! array_is_list( $section['items'] )
			) {
				$this->add_error( $errors, 'sections', self::FORM_INVALID );
				continue;
			}
			$section_ids[ $section['id'] ] = true;
			$sections[] = [
				'id' => $section['id'],
				'title' => $section['title'],
				'description' => $section['description'],
				'items' => [],
			];
			$section_index = count( $sections ) - 1;

			foreach ( $section['items'] as $item ) {
				++$total_items;
				if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) || ! $this->valid_item_id( $item['id'] ) ) {
					$this->add_error( $errors, 'items', self::FORM_INVALID );
					continue;
				}
				$item_id = $item['id'];
				if ( isset( $items_by_id[ $item_id ] ) || ! is_string( $item['kind'] ?? null ) ) {
					$this->add_error( $errors, $item_id, self::FORM_INVALID );
					continue;
				}

				$compiled_item = $this->compile_item(
					$item,
					$catalogue,
					$registry,
					$prospective_member_types,
					$schema_version,
					$errors
				);
				if ( null === $compiled_item ) {
					continue;
				}
				if ( 2 === $schema_version ) {
					$compiled_item = $this->add_v2_item_extensions( $compiled_item, $item, $catalogue, $errors );
				}
				if ( 'profile' === $compiled_item['kind'] ) {
					if ( isset( $profile_items_by_key[ $compiled_item['key'] ] ) ) {
						$this->add_error( $errors, $item_id, self::FIELD_UNAVAILABLE );
						continue;
					}
					$profile_items_by_key[ $compiled_item['key'] ] = $item_id;
				} elseif ( 'control' === $compiled_item['kind'] ) {
					if ( isset( $control_keys[ $compiled_item['key'] ] ) ) {
						$this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
						continue;
					}
					$control_keys[ $compiled_item['key'] ] = true;
				} elseif ( 'consent' === $compiled_item['kind'] ) {
					if ( isset( $consent_keys[ $compiled_item['key'] ] ) ) {
						$this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
						continue;
					}
					$consent_keys[ $compiled_item['key'] ] = true;
				} else {
					if ( isset( $account_keys[ $compiled_item['key'] ] ) ) {
						$this->add_error( $errors, $item_id, self::FORM_INVALID );
						continue;
					}
					$account_keys[ $compiled_item['key'] ] = true;
				}

				$sections[ $section_index ]['items'][] = $compiled_item;
				$items_by_id[ $item_id ] = [
					'compiled' => $compiled_item,
					'raw_when' => $item['when'] ?? null,
					'raw_required_when' => $item['required_when'] ?? null,
					'raw_selection' => $item['selection'] ?? null,
				];
			}
		}

		if ( $total_items < 1 || $total_items > self::MAX_ITEMS ) {
			$this->add_error( $errors, 'items', self::FORM_INVALID );
		}
		foreach ( self::ACCOUNT_KEYS as $account_key ) {
			if ( ! isset( $account_keys[ $account_key ] ) ) {
				$this->add_error( $errors, 'account', self::FORM_INVALID );
			}
		}
		if ( count( $account_keys ) !== count( self::ACCOUNT_KEYS ) ) {
			$this->add_error( $errors, 'account', self::FORM_INVALID );
		}

		$declared_outputs = $this->declared_profile_outputs( $items_by_id, $catalogue, $registry, $prospective_member_types, $profile_items_by_key, $errors, $strict );
		$output_field_keys = [];
		foreach ( $declared_outputs as $output_keys ) {
			foreach ( $output_keys as $output_key ) {
				$output_field_keys[ $output_key ] = true;
			}
		}
		$this->check_required_native_fields( $catalogue, $prospective_member_types, $profile_items_by_key, $output_field_keys, $items_by_id, $errors );

		$dependency_graph = [];
		$leaf_count = 0;
		$rule_engine = new IARF_Registration_Rule_Engine();
		$rule_items = [];
		foreach ( $items_by_id as $item_id => $entry ) {
			$rule_items[ $item_id ] = $entry['compiled'];
		}
		foreach ( $items_by_id as $item_id => &$entry ) {
			$compiled_item = $entry['compiled'];
			$when = null;
			$required_when = null;
			if ( 'account' === $compiled_item['kind'] || 'consent' === $compiled_item['kind'] ) {
				if ( null !== $entry['raw_when'] || null !== $entry['raw_required_when'] ) {
					$this->add_error( $errors, $item_id, self::CONDITION_INVALID );
				}
			} else {
				$when = $rule_engine->normalize_condition( $entry['raw_when'], $item_id, $rule_items, $dependency_graph, $leaf_count, 1, false, 1 === $schema_version );
				$required_when = $rule_engine->normalize_condition( $entry['raw_required_when'], $item_id, $rule_items, $dependency_graph, $leaf_count, 1, false, 1 === $schema_version );
				if ( is_wp_error( $when ) || is_wp_error( $required_when )
					|| ( 1 === $schema_version && ( ! $this->condition_is_v1_compatible( $when ) || ! $this->condition_is_v1_compatible( $required_when ) ) )
				) {
					$this->add_error( $errors, $item_id, self::CONDITION_INVALID );
				}
				if ( true === $compiled_item['native_required'] && null !== $when ) {
					$this->add_error( $errors, $item_id, self::CONDITION_INVALID );
				}
			}
			if ( 2 === $schema_version ) {
				$selection = $rule_engine->normalize_selection( $entry['raw_selection'], $item_id, $rule_items, $dependency_graph, $leaf_count );
				if ( is_wp_error( $selection ) ) {
					$this->add_error( $errors, $item_id, self::CONDITION_INVALID );
				} else {
					$compiled_item['selection'] = $selection;
					$rule_items[ $item_id ]['selection'] = $selection;
				}
			}
			$compiled_item['when'] = $when;
			$compiled_item['required_when'] = $required_when;
			$rule_items[ $item_id ]['when'] = $when;
			$rule_items[ $item_id ]['required_when'] = $required_when;
			$entry['compiled'] = $compiled_item;
			$sections_item = $this->find_section_item( $sections, $item_id );
			if ( null !== $sections_item ) {
				$sections[ $sections_item[0] ]['items'][ $sections_item[1] ]['when'] = $when;
				$sections[ $sections_item[0] ]['items'][ $sections_item[1] ]['required_when'] = $required_when;
				if ( 2 === $schema_version ) {
					$sections[ $sections_item[0] ]['items'][ $sections_item[1] ]['selection'] = $compiled_item['selection'];
				}
			}
		}
		unset( $entry );

		if ( $strict && 2 === $schema_version ) {
			$this->check_selection_covers_rejections( $items_by_id, $registry, $errors );
		}

		$topological_order = $rule_engine->order( array_keys( $items_by_id ), $dependency_graph );
		if ( is_wp_error( $topological_order ) ) {
			$this->add_error( $errors, 'conditions', self::CONDITION_INVALID );
		}

		if ( [] !== $errors ) {
			return $this->form_error( $errors );
		}

		$body = [
			'schema_version' => $schema_version,
			'form_key' => 'main',
			'title' => $composition['title'],
			'description' => $composition['description'],
			'catalogue_revision' => $catalogue['catalogue_revision'],
		];
		$integration_revision = $this->integration_revision( $declared_outputs, $registry );
		if ( null !== $integration_revision ) {
			$body['integration_revision'] = $integration_revision;
		}
		$body['sections'] = $sections;
		$revision = $this->content_hash( $body );
		if ( null === $revision ) {
			return $this->form_error( [ 'form' => self::FORM_INVALID ] );
		}
		$compiled = [
			'schema_version' => $schema_version,
			'form_key' => 'main',
			'title' => $composition['title'],
			'description' => $composition['description'],
			'revision' => $revision,
			'catalogue_revision' => $catalogue['catalogue_revision'],
		];
		if ( null !== $integration_revision ) {
			$compiled['integration_revision'] = $integration_revision;
		}
		$compiled['sections'] = $sections;
		if ( ! $this->json_size_within_limit( $compiled, self::MAX_COMPILED_DOCUMENT_BYTES ) ) {
			return $this->form_error( [ 'form' => self::FORM_INVALID ] );
		}
		return $compiled;
	}

	/**
	 * Return the registered outputs for declared controls used by a compiled schema.
	 *
	 * @return array|WP_Error
	 */
	public function profile_outputs( array $schema, array $catalogue, array $registry = [], array $prospective_member_types = [], bool $strict = false ): array|WP_Error {
		$registry = IARF_Registration_Integration_Configuration::resolve( $registry, $catalogue, $prospective_member_types );
		if ( is_wp_error( $registry ) ) return $this->profile_outputs_schema_error();
		$validated = $this->validate_compiled( $schema );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		if ( ! $this->json_tree_is_safe( $registry ) || ! $this->json_tree_is_safe( $catalogue )
			|| ! $this->registry_has_valid_root( $registry )
			|| ! $this->catalogue_has_valid_shape( $catalogue )
			|| ! $this->prospective_types_are_valid( $prospective_member_types )
		) {
			return $this->form_error( [ 'form' => self::FORM_INVALID ] );
		}
		if ( $schema['catalogue_revision'] !== $catalogue['catalogue_revision'] ) {
			return $this->profile_outputs_schema_error();
		}

		$items_by_id = [];
		$profile_items_by_key = [];
		foreach ( $validated['items'] as $item_id => $item ) {
			$items_by_id[ $item_id ] = [
				'compiled' => $item,
				'raw_when' => $item['when'],
				'raw_required_when' => $item['required_when'],
			];
			if ( 'profile' === $item['kind'] ) {
				$profile_items_by_key[ $item['key'] ] = $item_id;
			}
		}

		$errors = [];
		$outputs = $this->declared_profile_outputs( $items_by_id, $catalogue, $registry, $prospective_member_types, $profile_items_by_key, $errors, $strict );
		if ( $strict && 2 === $validated['schema_version'] ) {
			$this->check_selection_covers_rejections( $items_by_id, $registry, $errors );
		}
		$output_field_keys = [];
		foreach ( $outputs as $output_keys ) {
			foreach ( $output_keys as $output_key ) {
				$output_field_keys[ $output_key ] = true;
			}
		}
		$this->check_required_native_fields( $catalogue, $prospective_member_types, $profile_items_by_key, $output_field_keys, $items_by_id, $errors );
		if ( [] !== $errors ) {
			return $this->form_error( $errors );
		}

		$expected_integration_revision = $this->integration_revision( $outputs, $registry );
		if ( null === $expected_integration_revision ) {
			if ( array_key_exists( 'integration_revision', $schema ) ) {
				return $this->profile_outputs_schema_error();
			}
		} elseif ( ! is_string( $schema['integration_revision'] ?? null ) || ! hash_equals( $expected_integration_revision, $schema['integration_revision'] ) ) {
			return $this->profile_outputs_schema_error();
		}

		return $outputs;
	}

	/**
	 * Evaluate visibility and requiredness against normalized answers.
	 *
	 * @return array|WP_Error
	 */
	public function evaluate( array $compiled, array $answers ): array|WP_Error {
		$validated = $this->validate_compiled( $compiled );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$items = $validated['items'];
		foreach ( $answers as $item_id => $answer ) {
			if ( ! is_string( $item_id ) || ! isset( $items[ $item_id ] ) ) {
				return $this->form_error( [ 'answers' => self::FORM_INVALID ] );
			}
			$answer_error = $this->answer_error( $items[ $item_id ], $answer );
			if ( null !== $answer_error ) {
				return $this->form_error( [ 'answers' => $answer_error ] );
			}
		}

		$visible = [];
		$rule_engine = new IARF_Registration_Rule_Engine();
		foreach ( $validated['topological_order'] as $item_id ) {
			$item = $items[ $item_id ];
			$visible[ $item_id ] = null === $item['when'] || $rule_engine->matches( $item['when'], $items, $answers, $visible );
		}

		$visible_ids = [];
		$allowed_profile_keys = [];
		$required_profile_keys = [];
		$required_control_keys = [];
		$required_consent_keys = [];
		$consent_keys = [];
		foreach ( $validated['composition_order'] as $item_id ) {
			if ( empty( $visible[ $item_id ] ) ) {
				continue;
			}
			$item = $items[ $item_id ];
			$visible_ids[] = $item_id;
			$required = $item['required'] || ( null !== $item['required_when'] && $rule_engine->matches( $item['required_when'], $items, $answers, $visible ) );
			if ( 'profile' === $item['kind'] ) {
				$allowed_profile_keys[] = $item['key'];
				if ( $required ) {
					$required_profile_keys[] = $item['key'];
				}
			} elseif ( 'control' === $item['kind'] && $required ) {
				$required_control_keys[] = $item['key'];
			} elseif ( 'consent' === $item['kind'] ) {
				$consent_keys[] = $item['key'];
				if ( $required ) {
					$required_consent_keys[] = $item['key'];
				}
			}
		}

		$result = [
			'visible_item_ids' => $visible_ids,
			'allowed_profile_keys' => $allowed_profile_keys,
			'required_profile_keys' => $required_profile_keys,
			'required_control_keys' => $required_control_keys,
			'required_consent_keys' => $required_consent_keys,
			'consent_keys' => $consent_keys,
		];
		if ( 2 === $validated['schema_version'] ) {
			$result = array_merge( $result, $rule_engine->selection_state( $items, $answers, $visible ) );
		}
		return $result;
	}

	private function compile_item( array $item, array $catalogue, array $registry, array $prospective_member_types, int $schema_version, array &$errors ): ?array {
		$item_id = is_string( $item['id'] ?? null ) && $this->valid_item_id( $item['id'] ) ? $item['id'] : 'items';
		$kind = $item['kind'] ?? null;
		if ( ! is_string( $kind ) ) {
			$this->add_error( $errors, $item_id, self::FORM_INVALID );
			return null;
		}

		if ( 'account' === $kind ) {
			if ( ! $this->keys_are_allowed( $item, [ 'id', 'kind', 'account_key', 'label', 'help' ], [ 'id', 'kind', 'account_key' ] )
				|| ! is_string( $item['account_key'] ?? null )
				|| ! in_array( $item['account_key'], self::ACCOUNT_KEYS, true )
			) {
				$this->add_error( $errors, $item_id, self::FORM_INVALID );
				return null;
			}
			$account_key = $item['account_key'];
			$labels = [ 'username' => 'Username', 'email' => 'Account email', 'password' => 'Password', 'confirm_password' => 'Confirm password' ];
			$value_kind = [ 'username' => 'text', 'email' => 'email', 'password' => 'password', 'confirm_password' => 'password' ][ $account_key ];
			$copy = $this->item_copy( $item, $labels[ $account_key ], '', $item_id, $errors );
			$constraints = [];
			if ( 'email' === $account_key ) {
				$constraints['format'] = 'email';
			} elseif ( 'password' === $account_key ) {
				$constraints['min_length'] = IARF_Password_Policy::DEFAULT_MINIMUM;
			}
			return $this->item_projection( $item_id, 'account', $account_key, $value_kind, $copy, true, false, $value_kind, [], $constraints );
		}

		if ( 'profile' === $kind ) {
			$allowed_keys = [ 'id', 'kind', 'field_key', 'required', 'label', 'help', 'widget', 'choice_source', 'when', 'required_when' ];
			if ( 2 === $schema_version ) {
				$allowed_keys = array_merge( $allowed_keys, [ 'selection', 'presentation' ] );
			}
			if ( ! $this->keys_are_allowed( $item, $allowed_keys, [ 'id', 'kind', 'field_key', 'required' ] )
				|| ! is_string( $item['field_key'] ?? null )
				|| ! $this->valid_reference( $item['field_key'] )
				|| ! is_bool( $item['required'] )
			) {
				$this->add_error( $errors, $item_id, self::FORM_INVALID );
				return null;
			}
			$field_key = $item['field_key'];
			$field = $catalogue['fields'][ $field_key ] ?? null;
			if ( ! is_array( $field ) || ! $this->field_is_eligible( $field, $field_key, $prospective_member_types ) ) {
				$this->add_error( $errors, $item_id, self::FIELD_UNAVAILABLE );
				return null;
			}
			$value_kind = $field['kind'];
			$native_required = $field['native_required'];
			$native_label = $field['name'];
			$native_help = is_string( $field['description'] ?? null ) ? $field['description'] : '';
			$copy = $this->item_copy( $item, $native_label, $native_help, $item_id, $errors );

			$choices = $this->profile_choices( $item, $field, $value_kind, $registry, $item_id, $errors );
			if ( null === $choices ) {
				return null;
			}
			$presentation = $field['presentation'] ?? null;
			$has_presentation = is_array( $presentation ) && [] !== $presentation;
			$widget = $has_presentation ? ( $presentation['widget'] ?? 'auto' ) : ( $item['widget'] ?? $value_kind );
			if ( $has_presentation ) {
				if ( ! is_string( $widget ) || ! ( new IARF_Profile_Choice_Policy() )->widget_is_compatible( $value_kind, $widget, [] !== $choices ) ) {
					$this->add_error( $errors, $item_id, self::FIELD_UNAVAILABLE );
					return null;
				}
			} else {
				$allowed_widget = ! array_key_exists( 'widget', $item )
					|| 'default' === $widget
					|| ( 'country_picker' === $widget && in_array( $value_kind, [ 'text', 'single_choice' ], true ) );
				if ( ! is_string( $widget ) || ! $allowed_widget ) {
					$this->add_error( $errors, $item_id, self::FIELD_UNAVAILABLE );
					return null;
				}
			}
			if ( $this->shows_country_names( $item, $field, $value_kind, $widget ) ) {
				// The browser shows country names in the reader's language; stored values stay the English names.
				$widget = 'country_picker';
			}
			if ( 'country_picker' === $widget && [] === $choices ) {
				$this->add_error( $errors, $item_id, self::CHOOSE_OPTION );
				return null;
			}

			$constraints = $this->profile_constraints( $field );
			if ( null === $constraints || ! $this->profile_constraints_are_valid( $constraints, $value_kind ) ) {
				$this->add_error( $errors, $item_id, self::FIELD_UNAVAILABLE );
				return null;
			}
			return $this->item_projection(
				$item_id,
				'profile',
				$field_key,
				$value_kind,
				$copy,
				$item['required'] || $native_required,
				$native_required,
				$widget,
				$choices,
				$constraints
			);
		}

		if ( 'control' === $kind ) {
			$allowed_keys = [ 'id', 'kind', 'control_key', 'required', 'label', 'help', 'when', 'required_when' ];
			if ( 2 === $schema_version ) {
				$allowed_keys = array_merge( $allowed_keys, [ 'selection', 'presentation' ] );
			}
			if ( ! $this->keys_are_allowed( $item, $allowed_keys, [ 'id', 'kind', 'control_key', 'required' ] )
				|| ! is_string( $item['control_key'] ?? null )
				|| ! $this->valid_reference( $item['control_key'] )
				|| ! is_bool( $item['required'] )
			) {
				$this->add_error( $errors, $item_id, self::FORM_INVALID );
				return null;
			}
			$key = $item['control_key'];
			$definition = $registry['controls'][ $key ] ?? null;
			if ( ! is_array( $definition ) || ! $this->control_definition_is_valid( $definition ) ) {
				$this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
				return null;
			}
			$copy = $this->item_copy( $item, $definition['label'], $definition['help'], $item_id, $errors );
			$choices = $this->string_choices( $definition['choices'] );
			return $this->item_projection( $item_id, 'control', $key, $definition['kind'], $copy, $item['required'], false, $definition['kind'], $choices, [] );
		}

		if ( 'consent' === $kind ) {
			if ( ! $this->keys_are_allowed( $item, [ 'id', 'kind', 'consent_key', 'label', 'help', 'required' ], [ 'id', 'kind', 'consent_key' ] )
				|| ! is_string( $item['consent_key'] ?? null )
				|| ! $this->valid_reference( $item['consent_key'] )
				|| ( array_key_exists( 'required', $item ) && ! is_bool( $item['required'] ) )
			) {
				$this->add_error( $errors, $item_id, self::FORM_INVALID );
				return null;
			}
			$key = $item['consent_key'];
			$definition = $registry['consents'][ $key ] ?? null;
			if ( ! is_array( $definition ) || ! $this->consent_definition_is_valid( $definition ) ) {
				$this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
				return null;
			}
			$copy = $this->item_copy( $item, $definition['label'], $definition['help'], $item_id, $errors );
			$required = true === ( $item['required'] ?? false );
			return $this->item_projection( $item_id, 'consent', $key, 'boolean', $copy, $required, false, 'boolean', [], [] );
		}

		$this->add_error( $errors, $item_id, self::FORM_INVALID );
		return null;
	}

	private function item_projection( string $id, string $kind, string $key, string $value_kind, array $copy, bool $required, bool $native_required, string $widget, array $choices, array $constraints ): array {
		return [
			'id' => $id,
			'kind' => $kind,
			'key' => $key,
			'value_kind' => $value_kind,
			'label' => $copy['label'],
			'help' => $copy['help'],
			'required' => $required,
			'native_required' => $native_required,
			'when' => null,
			'required_when' => null,
			'widget' => $widget,
			'choices' => $choices,
			'constraints' => $constraints,
		];
	}

	private function add_v2_item_extensions( array $compiled_item, array $source_item, array $catalogue, array &$errors ): array {
		$presentation = null;
		if ( array_key_exists( 'presentation', $source_item ) ) {
			$normalized = IARF_Registration_Presentation::normalize(
				$source_item['presentation'],
				$compiled_item['value_kind'],
				$compiled_item['choices']
			);
			// On a copy problem the item keeps its default presentation, so the form still fails
			// with this one message instead of cascading through conditions and outputs.
			if ( is_string( $normalized ) ) {
				$this->add_error( $errors, $compiled_item['id'], self::PRESENTATION_MESSAGES[ $normalized ] ?? self::FORM_INVALID );
			} else {
				$presentation = $normalized;
			}
		}
		if ( null === $presentation ) {
			$width = 'full';
			if ( 'profile' === $compiled_item['kind'] ) {
				$field = $catalogue['fields'][ $compiled_item['key'] ] ?? null;
				$field_presentation = is_array( $field ) && is_array( $field['presentation'] ?? null ) ? $field['presentation'] : [];
				$width = $field_presentation['width'] ?? 'full';
			}
			if ( ! is_string( $width ) || ! in_array( $width, [ 'full', 'half' ], true ) ) {
				$this->add_error( $errors, $compiled_item['id'], self::FIELD_UNAVAILABLE );
				$width = 'full';
			}
			$presentation = [ 'width' => $width ];
		}
		$compiled_item['selection'] = [ 'min' => null, 'max' => null, 'exclusive_groups' => [], 'exclude_when' => [] ];
		$compiled_item['presentation'] = $presentation;
		return $compiled_item;
	}

	private function declared_profile_outputs( array $items_by_id, array $catalogue, array $registry, array $prospective_member_types, array $profile_items_by_key, array &$errors, bool $strict = false ): array {
		$control_definitions = $registry['controls'] ?? [];
		$outputs = [];
		$output_producers = [];
		$compiled_control_keys = [];
		foreach ( $items_by_id as $entry ) {
			if ( 'control' === ( $entry['compiled']['kind'] ?? null ) ) $compiled_control_keys[ $entry['compiled']['key'] ] = true;
		}

		foreach ( $items_by_id as $item_id => $entry ) {
			$item = $entry['compiled'] ?? null;
			if ( ! is_array( $item ) || 'control' !== ( $item['kind'] ?? null ) ) {
				continue;
			}

			$control_key = $item['key'];
			$definition = $control_definitions[ $control_key ] ?? null;
			if ( ! is_array( $definition ) || ! $this->control_definition_is_valid( $definition ) || ! $this->compiled_control_matches_definition( $item, $definition ) ) {
				$this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
				continue;
			}
			if ( ! array_key_exists( 'profile_outputs', $definition ) ) {
				continue;
			}

			if ( true !== $item['required'] || null !== ( $entry['raw_when'] ?? null ) ) {
				$this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
			}

			foreach ( $definition['input_controls'] ?? [] as $input_control ) {
				if ( ! isset( $compiled_control_keys[ $input_control ] ) ) $this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
			}
			if ( $strict ) {
				foreach ( $definition['value_controls'] ?? [] as $value_control ) {
					if ( ! isset( $compiled_control_keys[ $value_control ] ) ) $this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
				}
			}

			$control_outputs = $definition['profile_outputs'];
			foreach ( $control_outputs as $output_key ) {
				if ( isset( $profile_items_by_key[ $output_key ] ) ) {
					$this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
					$this->add_error( $errors, $profile_items_by_key[ $output_key ], self::FIELD_UNAVAILABLE );
				}
				if ( isset( $output_producers[ $output_key ] ) ) {
					$this->add_error( $errors, $item_id, self::INTEGRATION_UNAVAILABLE );
					$this->add_error( $errors, $output_producers[ $output_key ], self::INTEGRATION_UNAVAILABLE );
				} else {
					$output_producers[ $output_key ] = $item_id;
				}

				$field = $catalogue['fields'][ $output_key ] ?? null;
				if ( ! is_array( $field ) || ! $this->derived_output_field_is_eligible( $field, $output_key, $prospective_member_types ) ) {
					$this->add_error( $errors, $item_id, self::FIELD_UNAVAILABLE );
				}
			}
			$outputs[ $control_key ] = $control_outputs;
		}

		ksort( $outputs, SORT_STRING );
		return $outputs;
	}

	/**
	 * Leave out the profile items whose bound field the catalogue lists as unusable, because
	 * its BuddyPress field was deleted or its policy no longer fits. Signup keeps the rest of
	 * the form. A section that held only such items is left out as well. Any other item with
	 * an unknown field still fails the form.
	 */
	private function without_unbound_profile_items( array $composition, array $catalogue ): array {
		if ( ! is_array( $catalogue['fields'] ?? null ) || ! is_array( $composition['sections'] ?? null ) ) {
			return $composition;
		}
		$unbound = [];
		foreach ( is_array( $catalogue['issues'] ?? null ) ? $catalogue['issues'] : [] as $issue ) {
			if ( is_array( $issue ) && is_string( $issue['field_key'] ?? null ) ) {
				$unbound[ $issue['field_key'] ] = true;
			}
		}
		if ( [] === $unbound ) {
			return $composition;
		}
		$sections = [];
		foreach ( $composition['sections'] as $section ) {
			if ( ! is_array( $section ) || ! is_array( $section['items'] ?? null ) ) {
				$sections[] = $section;
				continue;
			}
			$items = array_values( array_filter(
				$section['items'],
				static fn ( $item ): bool => ! is_array( $item ) || 'profile' !== ( $item['kind'] ?? null )
					|| ! is_string( $item['field_key'] ?? null ) || ! isset( $unbound[ $item['field_key'] ] )
					|| array_key_exists( $item['field_key'], $catalogue['fields'] )
			) );
			if ( [] === $items && [] !== $section['items'] ) {
				continue;
			}
			$section['items'] = $items;
			$sections[] = $section;
		}
		$composition['sections'] = $sections;
		return $composition;
	}

	private function compiled_control_matches_definition( array $item, array $definition ): bool {
		return ( $item['value_kind'] ?? null ) === $definition['kind']
			&& ( $item['choices'] ?? null ) === $this->string_choices( $definition['choices'] );
	}

	/**
	 * Refusals that only concern one producer control must be prevented by the
	 * form's own "can't be chosen together" sets, so a user can never answer a
	 * combination the integration rejects.
	 */
	private function check_selection_covers_rejections( array $items_by_id, array $registry, array &$errors ): void {
		$control_definitions = $registry['controls'] ?? [];
		foreach ( $items_by_id as $item_id => $entry ) {
			$item = $entry['compiled'] ?? null;
			if ( ! is_array( $item ) || 'control' !== ( $item['kind'] ?? null ) ) {
				continue;
			}
			$definition = $control_definitions[ $item['key'] ] ?? null;
			if ( ! is_array( $definition ) || ! array_key_exists( 'profile_outputs', $definition ) || ! is_array( $definition['reject_when'] ?? null ) ) {
				continue;
			}
			$selection = is_array( $item['selection'] ?? null ) ? $item['selection'] : [];
			$groups = is_array( $selection['exclusive_groups'] ?? null ) ? $selection['exclusive_groups'] : [];
			foreach ( $definition['reject_when'] as $reject_group ) {
				$values = $this->local_rejection_values( $reject_group, $item['key'] );
				if ( null === $values || $this->exclusive_groups_cover( $groups, $values ) ) {
					continue;
				}
				$this->add_error( $errors, $item_id, self::SELECTION_MISMATCH );
				break;
			}
		}
	}

	/** The values of one "contains" group that only references the producer control itself. */
	private function local_rejection_values( $reject_group, string $control_key ): ?array {
		if ( ! is_array( $reject_group ) || ! is_array( $reject_group['all'] ?? null ) || [] === $reject_group['all'] ) {
			return null;
		}
		$values = [];
		foreach ( $reject_group['all'] as $condition ) {
			if ( ! is_array( $condition ) || 'contains' !== ( $condition['op'] ?? null ) || ( $condition['control_key'] ?? null ) !== $control_key || ! is_string( $condition['value'] ?? null ) ) {
				return null;
			}
			$values[ $condition['value'] ] = true;
		}
		return array_keys( $values );
	}

	private function exclusive_groups_cover( array $groups, array $values ): bool {
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || [] === $values ) {
				continue;
			}
			$covered = true;
			foreach ( $values as $value ) {
				if ( ! in_array( $value, $group, true ) ) {
					$covered = false;
					break;
				}
			}
			if ( $covered ) {
				return true;
			}
		}
		return false;
	}

	private function derived_output_field_is_eligible( array $field, string $field_key, array $prospective_member_types ): bool {
		if ( ! $this->field_is_eligible( $field, $field_key, $prospective_member_types ) ) {
			return false;
		}
		if ( in_array( $field['kind'], self::CHOICE_KINDS, true ) ) {
			if ( ! is_array( $field['choices'] ?? null ) || ! $this->native_choices_are_valid( $field['choices'] ) ) {
				return false;
			}
			$retired_choices = $this->retired_choices_for_field( $field, $field['kind'] );
			if ( null === $retired_choices ) {
				return false;
			}
			foreach ( $field['choices'] as $choice ) {
				if ( ! in_array( $choice['value'], $retired_choices, true ) ) {
					return true;
				}
			}
			return false;
		}
		return true;
	}

	private function integration_revision( array $outputs, array $registry ): ?string {
		if ( [] === $outputs ) {
			return null;
		}

		$controls = $registry['controls'] ?? [];
		$declarations = [];
		foreach ( $outputs as $control_key => $profile_outputs ) {
			$definition = $controls[ $control_key ] ?? null;
			if ( ! is_array( $definition ) || ! is_string( $definition['output_revision'] ?? null ) ) {
				return null;
			}
			$declarations[] = [
				'control_key' => $control_key,
				'profile_outputs' => $profile_outputs,
				'output_revision' => $definition['output_revision'],
			];
		}
		return $this->content_hash( [ 'controls' => $declarations ] );
	}

	private function item_copy( array $item, string $default_label, string $default_help, string $error_key, array &$errors ): array {
		$has_help_override = array_key_exists( 'help', $item );
		$label = array_key_exists( 'label', $item ) ? $item['label'] : $default_label;
		$help = $has_help_override ? $item['help'] : $default_help;
		$copy_is_valid = $this->copy_is_valid( $label, 1, 200 ) && $this->copy_is_valid( $help, 0, 2000 );
		if ( $copy_is_valid && $has_help_override && ! IARF_Registration_Presentation::copy_links_are_valid( $help ) ) {
			$copy_is_valid = false;
		}
		if ( ! $copy_is_valid ) {
			// The default copy stands in, so the error stays on this item alone.
			$this->add_error( $errors, $error_key, self::COPY_INVALID );
			return [ 'label' => $default_label, 'help' => $default_help ];
		}
		return [ 'label' => $label, 'help' => $help ];
	}

	private function profile_choices( array $item, array $field, string $value_kind, array $registry, string $error_key, array &$errors ): ?array {
		$field_choices = $field['choices'] ?? null;
		if ( ! is_array( $field_choices ) || ! array_is_list( $field_choices ) ) {
			$this->add_error( $errors, $error_key, self::FIELD_UNAVAILABLE );
			return null;
		}
		if ( [] !== $field_choices && ! $this->native_choices_are_valid( $field_choices ) ) {
			$this->add_error( $errors, $error_key, self::FIELD_UNAVAILABLE );
			return null;
		}
		$policy = is_array( $field['policy'] ?? null ) ? $field['policy'] : [];
		$has_extensions = [] !== array_intersect( [ 'choice_source', 'choice_labels', 'presentation' ], array_keys( $policy ) );
		if ( in_array( $value_kind, self::CHOICE_KINDS, true ) && [] === $field_choices && ! $has_extensions ) {
			$this->add_error( $errors, $error_key, self::FIELD_UNAVAILABLE );
			return null;
		}
		$allowed_by_value = [];
		foreach ( $field_choices as $choice ) {
			$allowed_by_value[ $choice['value'] ] = [ 'value' => $choice['value'], 'label' => $choice['label'] ];
		}
		$retired_choices = $this->retired_choices_for_field( $field, $value_kind );
		if ( null === $retired_choices ) {
			$this->add_error( $errors, $error_key, self::FIELD_UNAVAILABLE );
			return null;
		}
		$native_choices = [];
		foreach ( $field_choices as $choice ) {
			if ( ! in_array( $choice['value'], $retired_choices, true ) ) {
				$native_choices[] = [ 'value' => $choice['value'], 'label' => $choice['label'] ];
			}
		}

		if ( ! array_key_exists( 'choice_source', $item ) ) {
			if ( in_array( $value_kind, self::CHOICE_KINDS, true ) && [] === $native_choices && ! $has_extensions ) {
				$this->add_error( $errors, $error_key, self::FIELD_UNAVAILABLE );
				return null;
			}
			return $native_choices;
		}
		if ( ! is_string( $item['choice_source'] ) || ! $this->valid_reference( $item['choice_source'] ) || ! in_array( $value_kind, [ 'text', 'single_choice', 'multi_choice' ], true ) ) {
			$this->add_error( $errors, $error_key, self::CHOOSE_OPTION );
			return null;
		}
		$source = ( $registry['choice_sources'] ?? [] )[ $item['choice_source'] ] ?? null;
		if ( ! $this->choice_source_is_valid( $source ) ) {
			$this->add_error( $errors, $error_key, self::INTEGRATION_UNAVAILABLE );
			return null;
		}
		$has_field_choices = [] !== $allowed_by_value;
		if ( in_array( $value_kind, self::CHOICE_KINDS, true ) && ! $has_field_choices ) {
			$this->add_error( $errors, $error_key, self::CHOOSE_OPTION );
			return null;
		}
		foreach ( $source as $value ) {
			if ( $has_field_choices && ! array_key_exists( $value, $allowed_by_value ) ) {
				$this->add_error( $errors, $error_key, self::CHOOSE_OPTION );
				return null;
			}
			if ( in_array( $value, $retired_choices, true ) ) {
				$this->add_error( $errors, $error_key, self::CHOOSE_OPTION );
				return null;
			}
		}
		$output = [];
		if ( in_array( $value_kind, self::CHOICE_KINDS, true ) ) {
			foreach ( $native_choices as $native_choice ) {
				if ( in_array( $native_choice['value'], $source, true ) ) {
					$output[] = $has_extensions ? $native_choice : [ 'value' => $native_choice['value'], 'label' => $native_choice['value'] ];
				}
			}
		} else {
			foreach ( $source as $value ) {
				$output[] = $allowed_by_value[ $value ] ?? [ 'value' => $value, 'label' => $value ];
			}
		}
		return $output;
	}

	/**
	 * Whether a searchable list draws on the shared country catalogue, so the country picker should show it.
	 *
	 * A field presentation (searchable_select, or a width alone) otherwise replaces the item's country_picker.
	 */
	private function shows_country_names( array $item, array $field, string $value_kind, mixed $widget ): bool {
		if ( ! in_array( $value_kind, [ 'text', 'single_choice' ], true ) ) {
			return false;
		}
		$item_asks = 'country_picker' === ( $item['widget'] ?? null );
		if ( 'searchable_select' !== $widget && ! ( 'auto' === $widget && $item_asks ) ) {
			return false;
		}
		if ( $item_asks || in_array( $item['choice_source'] ?? null, self::COUNTRY_SOURCES, true ) ) {
			return true;
		}
		$source = $field['policy']['choice_source'] ?? null;
		return is_array( $source ) && 'catalogue' === ( $source['kind'] ?? null ) && in_array( $source['key'] ?? null, self::COUNTRY_SOURCES, true );
	}

	private function profile_constraints( array $field ): ?array {
		$validation = $field['policy']['validation'] ?? null;
		if ( ! is_array( $validation ) ) {
			return null;
		}
		$output = [];
		foreach ( [ 'format', 'min_length', 'max_length', 'min_number', 'max_number' ] as $key ) {
			if ( array_key_exists( $key, $validation ) ) {
				$output[ $key ] = $validation[ $key ];
			}
		}
		return $output;
	}

	private function field_is_eligible( array $field, string $field_key, array $prospective_member_types ): bool {
		$policy = $field['policy'] ?? null;
		return ( $field['field_key'] ?? null ) === $field_key
			&& is_string( $field['kind'] ?? null )
			&& in_array( $field['kind'], self::EDITABLE_KINDS, true )
			&& is_array( $policy )
			&& true === ( $policy['enabled'] ?? null )
			&& false === ( $policy['archived'] ?? null )
			&& is_array( $policy['edit_contexts'] ?? null )
			&& array_is_list( $policy['edit_contexts'] )
			&& in_array( 'registration', $policy['edit_contexts'], true )
			&& null !== $this->retired_choices_for_field( $field, $field['kind'] )
			&& is_bool( $field['native_required'] ?? null )
			&& is_string( $field['name'] ?? null )
			&& $this->field_applies_to_types( $field['member_types'] ?? null, $prospective_member_types );
	}

	private function field_applies_to_types( $restrictions, array $prospective_member_types ): bool {
		if ( ! is_array( $restrictions ) || ! array_is_list( $restrictions ) ) {
			return false;
		}
		foreach ( $restrictions as $restriction ) {
			if ( ! is_string( $restriction ) || '' === $restriction ) {
				return false;
			}
		}
		if ( in_array( '_none', $restrictions, true ) ) {
			return false;
		}
		if ( [] === $restrictions ) {
			return true;
		}
		if ( [] === $prospective_member_types ) {
			return in_array( 'null', $restrictions, true );
		}
		foreach ( $prospective_member_types as $member_type ) {
			if ( 'null' !== $member_type && in_array( $member_type, $restrictions, true ) ) {
				return true;
			}
		}
		return false;
	}

	private function check_required_native_fields( array $catalogue, array $prospective_member_types, array $profile_items_by_key, array $output_field_keys, array $items_by_id, array &$errors ): void {
		foreach ( $catalogue['fields'] as $field_key => $field ) {
			if ( ! is_array( $field ) || true !== ( $field['native_required'] ?? null ) ) {
				continue;
			}
			if ( ! $this->field_applies_to_types( $field['member_types'] ?? null, $prospective_member_types ) ) {
				continue;
			}
			if ( ! is_string( $field_key ) || ! $this->valid_reference( $field_key ) ) {
				$this->add_error( $errors, 'required_fields', self::FIELD_UNAVAILABLE );
				continue;
			}
			if ( ! $this->field_is_eligible( $field, $field_key, $prospective_member_types ) ) {
				$this->add_error( $errors, $field_key, $this->required_field_refusal( $field ) );
				continue;
			}
			if ( ! isset( $profile_items_by_key[ $field_key ] ) && ! isset( $output_field_keys[ $field_key ] ) ) {
				$this->add_error( $errors, $field_key, self::FIELD_UNAVAILABLE );
				continue;
			}
			if ( isset( $output_field_keys[ $field_key ] ) ) {
				continue;
			}
			$item_id = $profile_items_by_key[ $field_key ];
			if ( null !== ( $items_by_id[ $item_id ]['raw_when'] ?? null ) ) {
				$this->add_error( $errors, $item_id, self::CONDITION_INVALID );
			}
		}
	}

	private function condition_is_v1_compatible( mixed $condition ): bool {
		if ( null === $condition ) {
			return true;
		}
		if ( ! is_array( $condition ) ) {
			return false;
		}
		if ( $this->exact_keys( $condition, [ 'item_id', 'op', 'value' ] ) ) {
			return in_array( $condition['op'] ?? null, [ 'eq', 'contains' ], true );
		}
		if ( 1 !== count( $condition ) || ( ! array_key_exists( 'all', $condition ) && ! array_key_exists( 'any', $condition ) ) ) {
			return false;
		}
		$children = $condition[ array_key_exists( 'all', $condition ) ? 'all' : 'any' ];
		if ( ! is_array( $children ) || ! array_is_list( $children ) ) {
			return false;
		}
		foreach ( $children as $child ) {
			if ( ! $this->condition_is_v1_compatible( $child ) ) {
				return false;
			}
		}
		return true;
	}

	private function registry_has_valid_root( array $registry ): bool {
		if ( [] === $registry ) {
			return true;
		}
		return $this->exact_keys( $registry, [ 'choice_sources', 'controls', 'consents' ] )
			&& $this->is_registry_map( $registry['choice_sources'] )
			&& $this->is_registry_map( $registry['controls'] )
			&& $this->is_registry_map( $registry['consents'] );
	}

	private function is_registry_map( $map ): bool {
		if ( ! is_array( $map ) ) {
			return false;
		}
		foreach ( $map as $key => $_value ) {
			if ( ! is_string( $key ) || ! $this->valid_reference( $key ) ) {
				return false;
			}
		}
		return true;
	}

	private function catalogue_has_valid_shape( array $catalogue ): bool {
		// Issues list the bound fields that were left out; without_unbound_profile_items() drops their items.
		if ( ! $this->exact_keys( array_diff_key( $catalogue, [ 'issues' => true ] ), [ 'configuration_revision', 'native_signature', 'catalogue_revision', 'fields' ] )
			|| ! is_array( $catalogue['issues'] ?? [] ) || ! array_is_list( $catalogue['issues'] ?? [] ) ) {
			return false;
		}
		foreach ( [ 'configuration_revision', 'native_signature', 'catalogue_revision' ] as $revision_key ) {
			if ( ! is_string( $catalogue[ $revision_key ] ) || '' === $catalogue[ $revision_key ] ) {
				return false;
			}
		}
		if ( ! is_array( $catalogue['fields'] ) ) {
			return false;
		}
		foreach ( $catalogue['fields'] as $field_key => $field ) {
			if ( ! is_string( $field_key ) || ! $this->valid_reference( $field_key ) || ! is_array( $field )
				|| ! is_bool( $field['native_required'] ?? null )
				|| ! is_array( $field['member_types'] ?? null )
				|| ! array_is_list( $field['member_types'] )
			) {
				return false;
			}
			foreach ( $field['member_types'] as $member_type ) {
				if ( ! is_string( $member_type ) || '' === $member_type ) {
					return false;
				}
			}
		}
		return true;
	}

	private function prospective_types_are_valid( array $prospective_member_types ): bool {
		if ( ! array_is_list( $prospective_member_types ) ) {
			return false;
		}
		$seen = [];
		foreach ( $prospective_member_types as $member_type ) {
			if ( ! is_string( $member_type ) || '' === $member_type || isset( $seen[ $member_type ] ) ) {
				return false;
			}
			$seen[ $member_type ] = true;
		}
		return true;
	}

	private function choice_source_is_valid( $source ): bool {
		return is_array( $source ) && $this->string_choice_values_are_valid( $source );
	}

	private function string_choice_values_are_valid( array $values ): bool {
		if ( ! array_is_list( $values ) || count( $values ) < 1 || count( $values ) > 1000 ) {
			return false;
		}
		$seen = [];
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || '' === $value || ! $this->string_is_valid( $value ) || $this->character_length( $value ) > 200 || isset( $seen[ $value ] ) ) {
				return false;
			}
			$seen[ $value ] = true;
		}
		return true;
	}

	private function control_definition_is_valid( array $definition ): bool {
		$has_outputs = array_key_exists( 'profile_outputs', $definition );
		$has_output_revision = array_key_exists( 'output_revision', $definition );
		$legacy_shape = $this->exact_keys( $definition, [ 'kind', 'label', 'help', 'choices' ] );
		$derived_keys = [ 'kind', 'label', 'help', 'choices', 'profile_outputs', 'output_revision' ];
		foreach ( [ 'input_controls', 'value_controls', 'reject_when' ] as $optional_key ) {
			if ( array_key_exists( $optional_key, $definition ) ) $derived_keys[] = $optional_key;
		}
		$derived_shape = $has_outputs && $has_output_revision && $this->exact_keys( $definition, $derived_keys );
		if ( ( ! $legacy_shape && ! $derived_shape )
			|| ! is_string( $definition['kind'] )
			|| ! in_array( $definition['kind'], [ 'text', 'number', 'single_choice', 'multi_choice', 'boolean' ], true )
			|| ! $this->copy_is_valid( $definition['label'], 1, 200 )
			|| ! $this->copy_is_valid( $definition['help'], 0, 2000 )
			|| ! is_array( $definition['choices'] )
			|| ! array_is_list( $definition['choices'] )
			|| ( $derived_shape && ! $this->profile_output_declaration_is_valid( $definition['profile_outputs'], $definition['output_revision'] ) )
			|| ( array_key_exists( 'reject_when', $definition ) && ! $this->reject_when_declaration_is_valid( $definition['reject_when'] ) )
		) {
			return false;
		}
		foreach ( [ 'input_controls', 'value_controls' ] as $list_key ) {
			if ( ! array_key_exists( $list_key, $definition ) ) continue;
			$inputs = $definition[ $list_key ];
			if ( ! is_array( $inputs ) || ! array_is_list( $inputs ) || count( $inputs ) > 128 ) return false;
			$seen_inputs = [];
			foreach ( $inputs as $input ) {
				if ( ! is_string( $input ) || ! $this->valid_reference( $input ) || isset( $seen_inputs[ $input ] ) ) return false;
				$seen_inputs[ $input ] = true;
			}
		}
		if ( in_array( $definition['kind'], self::CHOICE_KINDS, true ) ) {
			if ( $this->string_choice_values_are_valid( $definition['choices'] ) ) return true;
			foreach ( $definition['choices'] as $choice ) {
				if ( ! is_array( $choice ) || ! $this->exact_keys( $choice, [ 'value', 'label' ] ) ) return false;
			}
			return $this->native_choices_are_valid( $definition['choices'] );
		}
		return [] === $definition['choices'];
	}

	private function profile_output_declaration_is_valid( $outputs, $revision ): bool {
		if ( ! is_array( $outputs ) || ! array_is_list( $outputs ) || [] === $outputs || count( $outputs ) > self::MAX_PROFILE_OUTPUTS
			|| ! is_string( $revision ) || 1 !== preg_match( '/\A[A-Za-z0-9._-]{1,64}\z/D', $revision )
		) {
			return false;
		}
		$seen = [];
		foreach ( $outputs as $field_key ) {
			if ( ! is_string( $field_key ) || ! $this->valid_reference( $field_key ) || isset( $seen[ $field_key ] ) ) {
				return false;
			}
			$seen[ $field_key ] = true;
		}
		return true;
	}

	/** Rejection groups are a bounded list of flat conjunctions of registered control answers. */
	private function reject_when_declaration_is_valid( $groups ): bool {
		if ( ! is_array( $groups ) || ! array_is_list( $groups ) || count( $groups ) > 16 ) {
			return false;
		}
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || ! $this->exact_keys( $group, [ 'all' ] ) || ! is_array( $group['all'] ) || ! array_is_list( $group['all'] ) || [] === $group['all'] || count( $group['all'] ) > 16 ) {
				return false;
			}
			foreach ( $group['all'] as $condition ) {
				if ( ! is_array( $condition ) || ! $this->exact_keys( $condition, [ 'control_key', 'op', 'value' ] )
					|| ! is_string( $condition['control_key'] ) || ! $this->valid_reference( $condition['control_key'] )
					|| ! in_array( $condition['op'], [ 'equals', 'contains' ], true )
					|| ! $this->copy_is_valid( $condition['value'], 1, 200 )
				) {
					return false;
				}
			}
		}
		return true;
	}

	private function native_choices_are_valid( array $choices ): bool {
		if ( ! array_is_list( $choices ) || count( $choices ) < 1 || count( $choices ) > 1000 ) {
			return false;
		}
		$seen = [];
		foreach ( $choices as $choice ) {
			if ( ! is_array( $choice ) || ! is_string( $choice['value'] ?? null ) || '' === $choice['value']
				|| ! $this->string_is_valid( $choice['value'] ) || $this->character_length( $choice['value'] ) > 200
				|| ! is_string( $choice['label'] ?? null ) || '' === $choice['label']
				|| ! $this->string_is_valid( $choice['label'] ) || $this->character_length( $choice['label'] ) > 200
				|| isset( $seen[ $choice['value'] ] )
			) {
				return false;
			}
			$seen[ $choice['value'] ] = true;
		}
		return true;
	}

	private function retired_choices_for_field( array $field, string $kind ): ?array {
		$policy = $field['policy'] ?? null;
		if ( ! is_array( $policy ) ) {
			return null;
		}
		$retired_choices = array_key_exists( 'retired_choices', $policy ) ? $policy['retired_choices'] : [];
		if ( ! is_array( $retired_choices ) || ! array_is_list( $retired_choices ) || count( $retired_choices ) > 1000 ) {
			return null;
		}
		$seen = [];
		foreach ( $retired_choices as $choice ) {
			if ( ! is_string( $choice ) || '' === $choice || ! $this->string_is_valid( $choice ) || $this->character_length( $choice ) > 200 || isset( $seen[ $choice ] ) ) {
				return null;
			}
			$seen[ $choice ] = true;
		}
		if ( [] === $retired_choices ) {
			return [];
		}
		if ( ! in_array( $kind, self::CHOICE_KINDS, true ) || ! is_array( $field['choices'] ?? null ) || ! $this->native_choices_are_valid( $field['choices'] ) ) {
			return null;
		}
		$native_values = array_map( static fn( array $choice ): string => $choice['value'], $field['choices'] );
		foreach ( $retired_choices as $choice ) {
			if ( ! in_array( $choice, $native_values, true ) ) {
				return null;
			}
		}
		return $retired_choices;
	}

	private function consent_definition_is_valid( array $definition ): bool {
		return $this->exact_keys( $definition, [ 'label', 'help' ] )
			&& $this->copy_is_valid( $definition['label'], 1, 200 )
			&& $this->copy_is_valid( $definition['help'], 0, 2000 );
	}

	private function string_choices( array $values ): array {
		$output = [];
		foreach ( $values as $value ) {
			$output[] = is_array( $value )
				? [ 'value' => $value['value'], 'label' => $value['label'] ]
				: [ 'value' => $value, 'label' => $value ];
		}
		return $output;
	}

	private function find_section_item( array $sections, string $item_id ): ?array {
		foreach ( $sections as $section_index => $section ) {
			foreach ( $section['items'] as $item_index => $item ) {
				if ( $item['id'] === $item_id ) {
					return [ $section_index, $item_index ];
				}
			}
		}
		return null;
	}

	private function validate_compiled( array $compiled ): array|WP_Error {
		$schema_error = static function (): WP_Error {
			return new WP_Error( 'registration_schema_invalid', self::FORM_INVALID, [ 'status' => 400, 'errors' => [ 'schema' => self::FORM_INVALID ] ] );
		};
		$legacy_root = $this->exact_keys( $compiled, [ 'schema_version', 'form_key', 'title', 'description', 'revision', 'catalogue_revision', 'sections' ] );
		$derived_root = $this->exact_keys( $compiled, [ 'schema_version', 'form_key', 'title', 'description', 'revision', 'catalogue_revision', 'integration_revision', 'sections' ] );
		$schema_version = $compiled['schema_version'] ?? null;
		if ( ! $this->json_tree_is_safe( $compiled )
			|| ! $this->json_size_within_limit( $compiled, self::MAX_COMPILED_DOCUMENT_BYTES )
			|| ( ! $legacy_root && ! $derived_root )
			|| ( array_key_exists( 'integration_revision', $compiled ) && ( ! is_string( $compiled['integration_revision'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/D', $compiled['integration_revision'] ) ) )
			|| ! in_array( $schema_version, [ 1, 2 ], true )
			|| 'main' !== $compiled['form_key']
			|| ! $this->copy_is_valid( $compiled['title'], 1, 200 )
			|| ! $this->copy_is_valid( $compiled['description'], 0, 2000 )
			|| ! is_string( $compiled['revision'] )
			|| ! preg_match( '/\A[a-f0-9]{64}\z/D', $compiled['revision'] )
			|| ! is_string( $compiled['catalogue_revision'] )
			|| '' === $compiled['catalogue_revision']
			|| ! is_array( $compiled['sections'] )
			|| ! array_is_list( $compiled['sections'] )
			|| count( $compiled['sections'] ) < 1
			|| count( $compiled['sections'] ) > 20
		) {
			return $schema_error();
		}

		$items = [];
		$composition_order = [];
		$section_ids = [];
		$profile_keys = [];
		$control_keys = [];
		$consent_keys = [];
		$account_keys = [];
		$dependency_graph = [];
		$leaf_count = 0;
		$total_items = 0;
		foreach ( $compiled['sections'] as $section ) {
			if ( ! is_array( $section ) || ! $this->exact_keys( $section, [ 'id', 'title', 'description', 'items' ] )
				|| ! is_string( $section['id'] ) || ! $this->valid_section_id( $section['id'] ) || isset( $section_ids[ $section['id'] ] )
				|| ! $this->copy_is_valid( $section['title'], 1, 200 )
				|| ! $this->copy_is_valid( $section['description'], 0, 2000 )
				|| ! is_array( $section['items'] ) || ! array_is_list( $section['items'] )
			) {
				return $schema_error();
			}
			$section_ids[ $section['id'] ] = true;
			foreach ( $section['items'] as $item ) {
				++$total_items;
				$item_keys = [ 'id', 'kind', 'key', 'value_kind', 'label', 'help', 'required', 'native_required', 'when', 'required_when', 'widget', 'choices', 'constraints' ];
				if ( 2 === $schema_version ) {
					$item_keys = array_merge( $item_keys, [ 'selection', 'presentation' ] );
				}
				if ( ! is_array( $item ) || ! $this->exact_keys( $item, $item_keys )
					|| ! is_string( $item['id'] ) || ! $this->valid_item_id( $item['id'] ) || isset( $items[ $item['id'] ] )
					|| ! is_string( $item['kind'] ) || ! in_array( $item['kind'], [ 'account', 'profile', 'control', 'consent' ], true )
					|| ! is_string( $item['key'] ) || ! $this->valid_reference( $item['key'] )
					|| ! is_string( $item['value_kind'] )
					|| ! $this->copy_is_valid( $item['label'], 1, 200 )
					|| ! $this->copy_is_valid( $item['help'], 0, 2000 )
					|| ! is_bool( $item['required'] ) || ! is_bool( $item['native_required'] )
					|| ! is_string( $item['widget'] )
					|| ! is_array( $item['choices'] ) || ! array_is_list( $item['choices'] )
					|| ! is_array( $item['constraints'] )
				) {
					return $schema_error();
				}
				if ( ! $this->compiled_item_is_valid( $item ) ) {
					return $schema_error();
				}
				if ( 'profile' === $item['kind'] ) {
					if ( isset( $profile_keys[ $item['key'] ] ) ) {
						return $schema_error();
					}
					$profile_keys[ $item['key'] ] = true;
				} elseif ( 'control' === $item['kind'] ) {
					if ( isset( $control_keys[ $item['key'] ] ) ) {
						return $schema_error();
					}
					$control_keys[ $item['key'] ] = true;
				} elseif ( 'consent' === $item['kind'] ) {
					if ( isset( $consent_keys[ $item['key'] ] ) ) {
						return $schema_error();
					}
					$consent_keys[ $item['key'] ] = true;
				} else {
					if ( isset( $account_keys[ $item['key'] ] ) ) {
						return $schema_error();
					}
					$account_keys[ $item['key'] ] = true;
				}
				$items[ $item['id'] ] = $item;
				$composition_order[] = $item['id'];
			}
		}
		if ( $total_items < 1 || $total_items > self::MAX_ITEMS || count( $account_keys ) !== count( self::ACCOUNT_KEYS ) ) {
			return $schema_error();
		}
		foreach ( self::ACCOUNT_KEYS as $account_key ) {
			if ( ! isset( $account_keys[ $account_key ] ) ) {
				return $schema_error();
			}
		}

		$rule_engine = new IARF_Registration_Rule_Engine();
		foreach ( $items as $item_id => $item ) {
			if ( 2 === $schema_version ) {
				if ( ! IARF_Registration_Presentation::compiled_is_valid( $item['presentation'] ?? null, $item['value_kind'], $item['choices'] ) ) {
					return $schema_error();
				}
				$normalized_selection = $rule_engine->normalize_selection( $item['selection'] ?? null, $item_id, $items, $dependency_graph, $leaf_count, true );
				if ( is_wp_error( $normalized_selection ) || $normalized_selection !== $item['selection'] ) {
					return $schema_error();
				}
			} else {
				$item['selection'] = null;
			}
			if ( 'account' === $item['kind'] || 'consent' === $item['kind'] ) {
				if ( null !== $item['when'] || null !== $item['required_when'] ) {
					return $schema_error();
				}
				continue;
			}
			foreach ( [ 'when', 'required_when' ] as $condition_key ) {
				$condition = $rule_engine->normalize_condition( $item[ $condition_key ], $item_id, $items, $dependency_graph, $leaf_count, 1, true, 1 === $schema_version );
				if ( is_wp_error( $condition ) || $condition !== $item[ $condition_key ]
					|| ( 1 === $schema_version && ! $this->condition_is_v1_compatible( $condition ) )
				) {
					return $schema_error();
				}
			}
			if ( true === $item['native_required'] && null !== $item['when'] ) {
				return $schema_error();
			}
		}
		$topological_order = $rule_engine->order( array_keys( $items ), $dependency_graph );
		if ( is_wp_error( $topological_order ) ) {
			return $schema_error();
		}
		$body = $compiled;
		unset( $body['revision'] );
		$revision = $this->content_hash( $body );
		if ( null === $revision || ! hash_equals( $revision, $compiled['revision'] ) ) {
			return $schema_error();
		}
		return [ 'schema_version' => $schema_version, 'items' => $items, 'composition_order' => $composition_order, 'topological_order' => $topological_order ];
	}

	private function compiled_item_is_valid( array $item ): bool {
		if ( 'account' === $item['kind'] ) {
			$expected_value_kinds = [ 'username' => 'text', 'email' => 'email', 'password' => 'password', 'confirm_password' => 'password' ];
			// A form published with six characters is read as the current minimum, so both sizes stay valid.
			$expected_constraints = 'email' === $item['key'] ? [ [ 'format' => 'email' ] ] : ( 'password' === $item['key'] ? [ [ 'min_length' => 6 ], [ 'min_length' => IARF_Password_Policy::DEFAULT_MINIMUM ] ] : [ [] ] );
			return isset( $expected_value_kinds[ $item['key'] ] )
				&& $item['value_kind'] === $expected_value_kinds[ $item['key'] ]
				&& true === $item['required'] && false === $item['native_required']
				&& null === $item['when'] && null === $item['required_when']
				&& $item['widget'] === $item['value_kind'] && [] === $item['choices']
				&& in_array( $item['constraints'], $expected_constraints, true );
		}
		if ( 'consent' === $item['kind'] ) {
			return 'boolean' === $item['value_kind'] && is_bool( $item['required'] ) && false === $item['native_required']
				&& null === $item['when'] && null === $item['required_when'] && 'boolean' === $item['widget']
				&& [] === $item['choices'] && [] === $item['constraints'];
		}
		if ( 'control' === $item['kind'] ) {
			if ( ! in_array( $item['value_kind'], [ 'text', 'number', 'single_choice', 'multi_choice', 'boolean' ], true )
				|| true === $item['native_required'] || $item['widget'] !== $item['value_kind'] || [] !== $item['constraints']
				|| ( ! in_array( $item['value_kind'], self::CHOICE_KINDS, true ) && [] !== $item['choices'] )
			) {
				return false;
			}
			return $this->compiled_choices_are_valid( $item['choices'], in_array( $item['value_kind'], self::CHOICE_KINDS, true ) );
		}
		if ( ! in_array( $item['value_kind'], self::EDITABLE_KINDS, true ) || ! $this->compiled_choices_are_valid( $item['choices'], in_array( $item['value_kind'], self::CHOICE_KINDS, true ) ) ) {
			return false;
		}
		if ( in_array( $item['value_kind'], [ 'textarea', 'phone', 'url', 'number', 'date' ], true ) && [] !== $item['choices'] ) {
			return false;
		}
		if ( true === $item['native_required'] && false === $item['required'] ) {
			return false;
		}
		if ( 'country_picker' === $item['widget'] ) {
			if ( ! in_array( $item['value_kind'], [ 'text', 'single_choice' ], true ) || [] === $item['choices'] ) {
				return false;
			}
		} elseif ( 'default' !== $item['widget'] && $item['widget'] !== $item['value_kind']
			&& ! ( new IARF_Profile_Choice_Policy() )->widget_is_compatible( $item['value_kind'], $item['widget'], [] !== $item['choices'] )
		) {
			return false;
		}
		return $this->profile_constraints_are_valid( $item['constraints'], $item['value_kind'] );
	}

	private function compiled_choices_are_valid( array $choices, bool $must_have_choices ): bool {
		if ( ! array_is_list( $choices ) || count( $choices ) > 1000 || ( $must_have_choices && [] === $choices ) ) {
			return false;
		}
		$seen = [];
		foreach ( $choices as $choice ) {
			if ( ! is_array( $choice ) || ! $this->exact_keys( $choice, [ 'value', 'label' ] )
				|| ! is_string( $choice['value'] ) || '' === $choice['value'] || ! $this->string_is_valid( $choice['value'] ) || $this->character_length( $choice['value'] ) > 200
				|| ! is_string( $choice['label'] ) || '' === $choice['label'] || ! $this->string_is_valid( $choice['label'] ) || $this->character_length( $choice['label'] ) > 200
				|| isset( $seen[ $choice['value'] ] )
			) {
				return false;
			}
			$seen[ $choice['value'] ] = true;
		}
		return true;
	}

	private function profile_constraints_are_valid( array $constraints, string $kind ): bool {
		$allowed = [ 'format', 'min_length', 'max_length', 'min_number', 'max_number' ];
		foreach ( $constraints as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return false;
			}
			if ( 'format' === $key && ( ! is_string( $value ) || ! in_array( $value, [ 'native', 'email', 'url' ], true ) ) ) {
				return false;
			}
			if ( 'format' === $key && ( ( 'email' === $value && 'text' !== $kind ) || ( 'url' === $value && ! in_array( $kind, [ 'text', 'url' ], true ) ) ) ) {
				return false;
			}
			if ( in_array( $key, [ 'min_length', 'max_length' ], true ) && ( ! is_int( $value ) || $value < 0 || ! in_array( $kind, [ 'text', 'textarea', 'phone', 'url' ], true ) ) ) {
				return false;
			}
			if ( in_array( $key, [ 'min_number', 'max_number' ], true ) && ( ! is_int( $value ) && ! is_float( $value ) || ! is_finite( (float) $value ) || 'number' !== $kind ) ) {
				return false;
			}
		}
		if ( isset( $constraints['min_length'], $constraints['max_length'] ) && $constraints['min_length'] > $constraints['max_length'] ) {
			return false;
		}
		if ( isset( $constraints['min_number'], $constraints['max_number'] ) && $constraints['min_number'] > $constraints['max_number'] ) {
			return false;
		}
		return true;
	}

	private function answer_error( array $item, $answer ): ?string {
		$value_kind = $item['value_kind'];
		if ( 'boolean' === $value_kind ) {
			return is_bool( $answer ) ? null : self::FORM_INVALID;
		}
		if ( 'number' === $value_kind ) {
			if ( is_int( $answer ) || is_float( $answer ) ) {
				return is_finite( (float) $answer ) ? null : self::FORM_INVALID;
			}
			if ( ! is_string( $answer ) ) {
				return self::FORM_INVALID;
			}
			if ( '' === $answer ) {
				return null;
			}
			return trim( $answer ) === $answer && is_numeric( $answer ) && is_finite( (float) $answer ) ? null : self::FORM_INVALID;
		}
		if ( 'multi_choice' === $value_kind ) {
			if ( ! is_array( $answer ) || ! array_is_list( $answer ) ) {
				return self::FORM_INVALID;
			}
			$allowed = array_map( static fn( array $choice ): string => $choice['value'], $item['choices'] );
			foreach ( $answer as $value ) {
				if ( ! is_string( $value ) ) {
					return self::FORM_INVALID;
				}
				if ( ! in_array( $value, $allowed, true ) ) {
					return self::CHOOSE_OPTION;
				}
			}
			return null;
		}
		if ( ! is_string( $answer ) ) {
			return self::FORM_INVALID;
		}
		if ( 'date' === $value_kind && '' !== $answer && ! $this->normalized_date_is_valid( $answer ) ) {
			return self::FORM_INVALID;
		}
		if ( ( in_array( $value_kind, self::CHOICE_KINDS, true ) || ( 'text' === $value_kind && [] !== $item['choices'] ) ) && '' !== $answer ) {
			$allowed = array_map( static fn( array $choice ): string => $choice['value'], $item['choices'] );
			if ( ! in_array( $answer, $allowed, true ) ) {
				return self::CHOOSE_OPTION;
			}
		}
		return null;
	}

	private function normalized_date_is_valid( string $value ): bool {
		if ( 1 !== preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2}) 00:00:00\z/D', $value, $matches ) ) {
			return false;
		}
		$year = (int) $matches[1];
		return $year >= 1 && checkdate( (int) $matches[2], (int) $matches[3], $year );
	}

	private function exact_keys( array $value, array $keys ): bool {
		if ( count( $value ) !== count( $keys ) ) {
			return false;
		}
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		return true;
	}

	private function keys_are_allowed( array $value, array $allowed, array $required ): bool {
		foreach ( $value as $key => $_unused ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				return false;
			}
		}
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		return true;
	}

	private function valid_section_id( string $value ): bool {
		return strlen( $value ) <= 64 && 1 === preg_match( '/\A[a-z][a-z0-9_-]{0,63}\z/D', $value );
	}

	private function valid_item_id( string $value ): bool {
		return $this->valid_section_id( $value );
	}

	private function valid_reference( string $value ): bool {
		return 1 === preg_match( '/\A[a-z][a-z0-9_.-]{1,127}\z/D', $value );
	}

	private function copy_is_valid( $value, int $minimum, int $maximum ): bool {
		if ( ! is_string( $value ) || ! $this->string_is_valid( $value ) || $this->contains_markup( $value ) ) {
			return false;
		}
		$length = $this->character_length( $value );
		return $length >= $minimum && $length <= $maximum;
	}

	private function string_is_valid( string $value ): bool {
		return 1 === preg_match( '//u', $value ) && ! str_contains( $value, "\0" );
	}

	private function contains_markup( string $value ): bool {
		return 1 === preg_match( '/<\/?[A-Za-z][^>]*>|<!--[\s\S]*?-->/u', $value );
	}

	private function character_length( string $value ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $value, 'UTF-8' );
		}
		$count = preg_match_all( '/./us', $value, $matches );
		return false === $count ? PHP_INT_MAX : $count;
	}

	private function json_tree_is_safe( $value, int $depth = 0 ): bool {
		if ( $depth > 64 ) {
			return false;
		}
		if ( null === $value || is_string( $value ) || is_bool( $value ) || is_int( $value ) ) {
			return ! is_string( $value ) || $this->string_is_valid( $value );
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $child ) {
			if ( ! is_int( $key ) && ! $this->string_is_valid( $key ) ) {
				return false;
			}
			if ( ! $this->json_tree_is_safe( $child, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	private function json_size_within_limit( array $value, int $maximum_bytes ): bool {
		$json = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) && strlen( $json ) <= $maximum_bytes;
	}

	private function content_hash( array $content ): ?string {
		$canonical = $this->canonicalize_for_hash( $content );
		$json = json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) ? hash( 'sha256', $json ) : null;
	}

	private function canonicalize_for_hash( array $value ): array {
		if ( array_is_list( $value ) ) {
			$output = [];
			foreach ( $value as $child ) {
				$output[] = is_array( $child ) ? $this->canonicalize_for_hash( $child ) : $child;
			}
			return $output;
		}
		ksort( $value, SORT_STRING );
		$output = [];
		foreach ( $value as $key => $child ) {
			$output[ $key ] = is_array( $child ) ? $this->canonicalize_for_hash( $child ) : $child;
		}
		return $output;
	}

	/**
	 * A required field that registration cannot use: the field's key carries the English fallback, a code the screen
	 * translates, and the field's label, so the refusal names the field and says what to do.
	 *
	 * @param array<string, mixed> $field Catalogue entry for the required field.
	 * @return array{message: string, code: string, params: array{label: string}}
	 */
	private function required_field_refusal( array $field ): array {
		return [
			'message' => self::REQUIRED_FIELD_UNAVAILABLE,
			'code'    => 'registration_required_field_unavailable',
			'params'  => [ 'label' => is_string( $field['name'] ?? null ) ? $field['name'] : '' ],
		];
	}

	/** @param string|array{message: string, code: string, params: array{label: string}} $message */
	private function add_error( array &$errors, string $key, string|array $message ): void {
		if ( ! isset( $errors[ $key ] ) ) {
			$errors[ $key ] = $message;
		}
	}

	private function form_error( array $errors ): WP_Error {
		if ( [] === $errors ) {
			$errors = [ 'form' => self::FORM_INVALID ];
		}
		$codes  = [];
		$params = [];
		foreach ( $errors as $key => $value ) {
			if ( is_array( $value ) ) {
				$codes[ $key ]  = $value['code'];
				$params[ $key ] = $value['params'];
				$errors[ $key ] = $value['message'];
			}
		}
		$data = [ 'status' => 400, 'errors' => $errors ];
		if ( [] !== $codes ) {
			$data['codes']  = $codes;
			$data['params'] = $params;
		}
		return new WP_Error( 'registration_form_invalid', self::FORM_INVALID, $data );
	}

	private function profile_outputs_schema_error(): WP_Error {
		return new WP_Error( 'registration_schema_invalid', self::FORM_INVALID, [ 'status' => 400, 'errors' => [ 'schema' => self::FORM_INVALID ] ] );
	}
}
