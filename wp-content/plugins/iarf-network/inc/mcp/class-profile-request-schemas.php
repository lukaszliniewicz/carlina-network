<?php

/**
 * Closed machine-readable request contracts for profile management.
 *
 * These schemas describe the REST/MCP boundary. Controller and domain checks
 * remain authoritative so WordPress argument validation cannot change the
 * profile controller's admission and envelope-check order.
 */
final class IARF_Profile_Request_Schemas {
	private const HASH_PATTERN = '^[a-f0-9]{64}$';
	private const REFERENCE_PATTERN = '^[a-z][a-z0-9_.-]{1,127}$';
	private const ID_PATTERN = '^[a-z][a-z0-9_-]{0,63}$';

	/** Return an endpoint's declared argument schemas without enabling WP validation. */
	public static function rest_args( string $action ): array {
		$body = self::body_schema( $action );
		if ( null === $body ) {
			return [];
		}

		$args = [];
		foreach ( $body['properties'] as $name => $schema ) {
			$schema['mcp_required'] = in_array( $name, $body['required'] ?? [], true );
			if ( isset( $schema['required'] ) && is_array( $schema['required'] ) ) {
				$object_required = $schema['required'];
				unset( $schema['required'] );
				if ( $object_required ) {
					$schema['allOf'][] = [ 'type' => 'object', 'required' => $object_required ];
				}
			}
			$schema['validate_callback'] = static function( $value ): bool {
				return true;
			};
			// Preserve the exact raw JSON value; controller guards own normalization.
			$schema['sanitize_callback'] = null;
			$args[ $name ] = $schema;
		}
		return $args;
	}

	/** Return the strict body contract for one MCP action, or null for bodyless actions. */
	public static function body_schema( string $action ): ?array {
		switch ( $action ) {
			case 'create_field':
				return self::object( [
					'definition' => self::create_definition_schema(),
					'policy' => self::policy_schema(),
					'semantic_role' => self::semantic_role_schema(),
					'configuration_revision' => self::hash_schema(),
					'native_signature' => self::hash_schema(),
				], [ 'definition', 'policy', 'configuration_revision', 'native_signature' ] );
			case 'preview_field':
				return self::field_patch_envelope( false, true );
			case 'update_field':
				return self::field_patch_envelope( true, true );
			case 'preview_form':
			case 'save_draft':
				return self::form_composition_envelope();
			case 'publish':
				return self::object( [
					'configuration_revision' => self::hash_schema(),
					'native_signature' => self::hash_schema(),
				], [ 'configuration_revision', 'native_signature' ] );
			case 'restore':
				return self::object( [
					'revision' => self::hash_schema(),
					'configuration_revision' => self::hash_schema(),
					'native_signature' => self::hash_schema(),
				], [ 'revision', 'configuration_revision', 'native_signature' ] );
			case 'set_enabled':
				return self::object( [
					'enabled' => [ 'type' => 'boolean' ],
					'configuration_revision' => self::hash_schema(),
					'native_signature' => self::hash_schema(),
				], [ 'enabled', 'configuration_revision', 'native_signature' ] );
			case 'test_form':
				return self::object( [
					'composition' => self::composition_schema(),
					'answers' => self::answers_schema(),
					'configuration_revision' => self::hash_schema(),
					'native_signature' => self::hash_schema(),
				], [ 'composition', 'answers', 'configuration_revision', 'native_signature' ] );
			case 'draft_operations':
			case 'preview_draft_operations':
				return self::object( [
					'operations' => [
						'type' => 'array',
						'minItems' => 1,
						'maxItems' => 32,
					'items' => self::operation_schema(),
				],
					'configuration_revision' => self::hash_schema(),
					'native_signature' => self::hash_schema(),
				], [ 'operations', 'configuration_revision', 'native_signature' ] );
			case 'save_policy':
			case 'save_identity_settings':
				return self::object( [
					'settings' => [ 'type' => 'object', 'additionalProperties' => true ],
					'revision' => self::hash_schema(),
				], [ 'settings', 'revision' ] );
			case 'preview_integrations':
				return self::integration_envelope( false );
			case 'save_integrations':
				return self::integration_envelope( true );
		}
		return null;
	}

	/** Return the oneOf action selector used by the focused MCP command. */
	public static function profile_command_input_schema(): array {
		$actions = [
			'read_fields', 'read_form', 'read_integrations', 'preview_field', 'update_field', 'create_field',
			'preview_form', 'save_draft', 'publish', 'restore', 'set_enabled', 'test_form', 'draft_operations',
			'preview_draft_operations', 'read_policy', 'save_policy', 'read_identity_settings', 'save_identity_settings',
			'preview_integrations', 'save_integrations',
		];
		$action_groups = [
			[ 'read_fields' ],
			[ 'read_form', 'read_integrations', 'read_policy', 'read_identity_settings' ],
			[ 'preview_field' ],
			[ 'update_field' ],
			[ 'create_field' ],
			[ 'preview_form', 'save_draft' ],
			[ 'publish' ],
			[ 'restore' ],
			[ 'set_enabled' ],
			[ 'test_form' ],
			[ 'draft_operations', 'preview_draft_operations' ],
			[ 'save_policy', 'save_identity_settings' ],
			[ 'preview_integrations' ],
			[ 'save_integrations' ],
		];
		$branches = [];
		foreach ( $action_groups as $action_group ) {
			$action = $action_group[0];
			$properties = [
				'action' => [ 'type' => 'string', 'enum' => $action_group ],
				'view' => self::view_schema(),
			];
			$required = [ 'action' ];
			if ( in_array( $action, [ 'read_fields', 'preview_field', 'update_field' ], true ) ) {
				$properties['field_key'] = self::reference_schema( 'Native field key returned by the profile catalogue.' );
				if ( 'read_fields' !== $action ) {
					$required[] = 'field_key';
				}
			}
			$body = self::body_schema( $action );
			if ( null !== $body ) {
				$properties['body'] = $body;
				$required[] = 'body';
			}
			if ( in_array( $action, [ 'create_field', 'update_field' ], true ) ) {
				$properties['idempotency_key'] = [
					'type' => 'string',
					'pattern' => '^[A-Za-z0-9_.:-]{16,128}$',
					'minLength' => 16,
					'maxLength' => 128,
					'description' => 'Required for this native field mutation and sent as the Idempotency-Key header.',
				];
				$required[] = 'idempotency_key';
			}
			$branches[] = self::object( $properties, $required );
		}

		$properties = [
			'action' => [ 'type' => 'string', 'enum' => $actions ],
			'view' => self::view_schema(),
			'field_key' => self::reference_schema( 'Native field key returned by the profile catalogue.' ),
			'body' => [ 'type' => 'object', 'description' => 'Closed request body for the selected action; the outer oneOf ties its exact shape to action.' ],
			'idempotency_key' => [
				'type' => 'string',
				'pattern' => '^[A-Za-z0-9_.:-]{16,128}$',
				'minLength' => 16,
				'maxLength' => 128,
				'description' => 'Required only for create_field and update_field; sent as the Idempotency-Key header.',
			],
		];
		return [
			'type' => 'object',
			'properties' => $properties,
			'required' => [ 'action' ],
			'additionalProperties' => false,
			'oneOf' => $branches,
		];
	}

	/**
	 * The catalogue entry for the command: the actions and an open body. The exact
	 * contract of one action is served as a resource and still checked on each call.
	 */
	public static function profile_command_tool_schema(): array {
		$schema = self::profile_command_input_schema();
		unset( $schema['oneOf'] );
		$schema['properties']['body'] = [ 'type' => 'object', 'description' => 'Request body for the action. Read its exact fields at network://profiles/schema/{action}.' ];
		return $schema;
	}

	/** The exact input of one action, or null for a name that is not an action. */
	public static function action_input_schema( string $action ): ?array {
		foreach ( self::profile_command_input_schema()['oneOf'] as $branch ) {
			if ( in_array( $action, $branch['properties']['action']['enum'], true ) ) {
				$branch['properties']['action']['enum'] = [ $action ];
				return $branch;
			}
		}
		return null;
	}

	/** Every action with its required arguments and where its exact input is described. */
	public static function action_index(): array {
		$actions = [];
		foreach ( self::profile_command_input_schema()['properties']['action']['enum'] as $action ) {
			$actions[ $action ] = [
				'required' => self::action_input_schema( $action )['required'],
				'schema' => 'network://profiles/schema/' . $action,
			];
		}
		return $actions;
	}

	/** Response detail selector shared by every action branch. */
	private static function view_schema(): array {
		return [
			'type' => 'string',
			'enum' => [ 'summary', 'full' ],
			'default' => 'summary',
			'description' => 'summary (default) returns what an agent needs to decide and confirm; full returns the complete REST payload.',
		];
	}

	private static function field_patch_envelope( bool $include_impact_token, bool $nullable_definition ): array {
		$properties = [
			'definition' => $nullable_definition ? self::nullable_schema( self::update_definition_schema() ) : self::update_definition_schema(),
			'policy' => self::policy_schema(),
			'semantic_role' => self::semantic_role_schema(),
			'configuration_revision' => self::hash_schema(),
			'native_signature' => self::hash_schema(),
		];
		$required = [ 'definition', 'policy', 'configuration_revision', 'native_signature' ];
		if ( $include_impact_token ) {
			$properties['impact_token'] = self::hash_schema();
			$required[] = 'impact_token';
		}
		return self::object( $properties, $required );
	}

	private static function integration_envelope( bool $include_impact_token ): array {
		$properties = [
			'integrations' => self::integrations_schema(),
			'configuration_revision' => self::hash_schema(),
			'native_signature' => self::hash_schema(),
		];
		$required = [ 'integrations', 'configuration_revision', 'native_signature' ];
		if ( $include_impact_token ) {
			$properties['impact_token'] = self::hash_schema();
			$required[] = 'impact_token';
		}
		return self::object( $properties, $required );
	}

	private static function create_definition_schema(): array {
		return self::object( [
			'group_id' => [ 'type' => 'integer', 'minimum' => 1 ],
			'native_type' => [ 'type' => 'string', 'enum' => [ 'textbox', 'textarea', 'telephone', 'url', 'number', 'datebox', 'selectbox', 'radio', 'multiselectbox', 'checkbox' ] ],
			'name' => self::text_schema( 1, 200, 'Plain-text Native field name.' ),
			'description' => self::text_schema( 0, 4000, 'Plain-text description. Surrounding whitespace is preserved.' ),
			'order' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 1000000 ],
			'choices' => [
				'type' => 'array',
				'maxItems' => 1000,
				'items' => self::object( [ 'value' => self::text_schema( 1, 200, 'Exact stored Native choice value.' ) ], [ 'value' ] ),
			],
		], [ 'group_id', 'native_type', 'name', 'description', 'order', 'choices' ] );
	}

	private static function update_definition_schema(): array {
		return self::object( [
			'name' => self::text_schema( 1, 200, 'Plain-text Native field name.' ),
			'description' => self::text_schema( 0, 4000, 'Plain-text description. Surrounding whitespace is preserved.' ),
			'native_required' => [ 'type' => 'boolean' ],
			'order' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 1000000 ],
			'choices' => [
				'type' => 'array',
				'maxItems' => 1000,
				'items' => self::object( [
					'id' => [ 'type' => 'integer', 'minimum' => 0 ],
					'value' => self::text_schema( 1, 200, 'Existing choice values must remain exact; new choices use id=0.' ),
					'order' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000 ],
				], [ 'id', 'value', 'order' ] ),
			],
			'visibility' => self::object( [
				'default_visibility' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 64 ],
				'allow_custom_visibility' => [ 'type' => 'string', 'enum' => [ 'allowed', 'disabled' ] ],
			], [ 'default_visibility', 'allow_custom_visibility' ] ),
			'member_types' => [ 'type' => 'array', 'maxItems' => 100, 'items' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 64 ] ],
		], [ 'name', 'description', 'native_required', 'order', 'choices', 'visibility', 'member_types' ] );
	}

	private static function semantic_role_schema(): array {
		return self::nullable_schema( [ 'type' => 'string', 'pattern' => '^[a-z][a-z0-9_.-]{0,63}$', 'minLength' => 1, 'maxLength' => 64 ] );
	}

	private static function policy_schema(): array {
		return self::object( [
			'enabled' => [ 'type' => 'boolean' ],
			'archived' => [ 'type' => 'boolean' ],
			'edit_contexts' => [ 'type' => 'array', 'maxItems' => 3, 'items' => [ 'type' => 'string', 'enum' => [ 'registration', 'profile', 'admin' ] ] ],
			'validation' => self::object( [
				'format' => [ 'type' => 'string', 'enum' => [ 'native', 'email', 'url' ] ],
				'min_length' => [ 'type' => 'integer', 'minimum' => 0 ],
				'max_length' => [ 'type' => 'integer', 'minimum' => 0 ],
				'min_number' => [ 'type' => 'number' ],
				'max_number' => [ 'type' => 'number' ],
			] ),
			'retired_choices' => [ 'type' => 'array', 'maxItems' => 1000, 'items' => self::text_schema( 1, 200 ) ],
			'choice_source' => self::nullable_schema( [
				'type' => 'object',
				'oneOf' => [
					self::object( [ 'kind' => [ 'type' => 'string', 'enum' => [ 'catalogue' ] ], 'key' => [ 'type' => 'string', 'pattern' => '^[a-z][a-z0-9_.-]{0,63}$', 'minLength' => 1, 'maxLength' => 64 ] ], [ 'kind', 'key' ] ),
					self::object( [ 'kind' => [ 'type' => 'string', 'enum' => [ 'fixed' ] ], 'options' => [ 'type' => 'array', 'minItems' => 1, 'maxItems' => 1000, 'items' => self::choice_label_schema() ] ], [ 'kind', 'options' ] ),
				],
			] ),
			'choice_labels' => self::nullable_schema( [ 'type' => 'array', 'maxItems' => 1000, 'items' => self::choice_label_schema() ] ),
			'presentation' => self::nullable_schema( self::object( [
				'widget' => [ 'type' => 'string', 'enum' => [ 'auto', 'select', 'searchable_select', 'tiles', 'checkboxes', 'chips' ] ],
				'width' => [ 'type' => 'string', 'enum' => [ 'full', 'half' ] ],
			] ) ),
		], [ 'enabled', 'archived', 'edit_contexts', 'validation', 'retired_choices' ] );
	}

	private static function choice_label_schema(): array {
		return self::object( [ 'value' => self::text_schema( 1, 200 ), 'label' => self::text_schema( 1, 200 ) ], [ 'value', 'label' ] );
	}

	private static function form_composition_envelope(): array {
		return self::object( [
			'composition' => self::composition_schema(),
			'configuration_revision' => self::hash_schema(),
			'native_signature' => self::hash_schema(),
		], [ 'composition', 'configuration_revision', 'native_signature' ] );
	}

	private static function composition_schema(): array {
		return self::object( [
			'schema_version' => [ 'type' => 'integer', 'enum' => [ 1, 2 ], 'description' => 'The compiler enforces version-specific fields and rules.' ],
			'form_key' => [ 'type' => 'string', 'enum' => [ 'main' ] ],
			'title' => self::text_schema( 1, 200 ),
			'description' => self::text_schema( 0, 2000 ),
			'sections' => [
				'type' => 'array', 'minItems' => 1, 'maxItems' => 20,
				'description' => 'The compiler also limits total composition size to 128 items and 131072 JSON bytes.',
				'items' => self::section_schema(),
			],
		], [ 'schema_version', 'form_key', 'title', 'description', 'sections' ] );
	}

	private static function section_schema(): array {
		return self::object( [
			'id' => [ 'type' => 'string', 'pattern' => self::ID_PATTERN, 'minLength' => 1, 'maxLength' => 64 ],
			'title' => self::text_schema( 1, 200 ),
			'description' => self::text_schema( 0, 2000 ),
			'items' => [ 'type' => 'array', 'maxItems' => 128, 'items' => self::form_item_schema() ],
		], [ 'id', 'title', 'description', 'items' ] );
	}

	private static function form_item_schema(): array {
		$condition = self::condition_schema();
		$common_rule_properties = [
			'when' => self::nullable_schema( $condition ),
			'required_when' => self::nullable_schema( $condition ),
		];
		$extensions = [
			'selection' => self::nullable_schema( self::selection_schema() ),
			'presentation' => self::presentation_schema(),
		];
		$base = [
			'id' => [ 'type' => 'string', 'pattern' => self::ID_PATTERN, 'minLength' => 1, 'maxLength' => 64 ],
			'kind' => [ 'type' => 'string' ],
			'label' => self::text_schema( 1, 200 ),
			'help' => self::text_schema( 0, 2000 ),
		];
		$variants = [];
		$variants[] = self::item_variant( $base, [ 'kind' => [ 'type' => 'string', 'enum' => [ 'account' ] ], 'account_key' => [ 'type' => 'string', 'enum' => [ 'username', 'email', 'password', 'confirm_password' ] ] ], [ 'id', 'kind', 'account_key' ] );
		$variants[] = self::item_variant( $base, [ 'kind' => [ 'type' => 'string', 'enum' => [ 'consent' ] ], 'consent_key' => self::reference_schema(), 'required' => [ 'type' => 'boolean' ] ], [ 'id', 'kind', 'consent_key' ] );
		$profile = array_merge( $base, [
			'kind' => [ 'type' => 'string', 'enum' => [ 'profile' ] ],
			'field_key' => self::reference_schema(),
			'required' => [ 'type' => 'boolean' ],
			'widget' => self::text_schema( 1, 64, 'The compiler validates legacy widget and catalogue presentation compatibility.' ),
			'choice_source' => self::reference_schema(),
		], $common_rule_properties, $extensions );
		$variants[] = self::object( $profile, [ 'id', 'kind', 'field_key', 'required' ] );
		$control = array_merge( $base, [
			'kind' => [ 'type' => 'string', 'enum' => [ 'control' ] ],
			'control_key' => self::reference_schema(),
			'required' => [ 'type' => 'boolean' ],
		], $common_rule_properties, $extensions );
		$variants[] = self::object( $control, [ 'id', 'kind', 'control_key', 'required' ] );
		return [ 'type' => 'object', 'oneOf' => $variants ];
	}

	private static function item_variant( array $base, array $extra, array $required ): array {
		return self::object( array_merge( $base, $extra ), $required );
	}

	private static function condition_schema(): array {
		$literal = [ 'anyOf' => [
			[ 'type' => 'string', 'maxLength' => 2000 ],
			[ 'type' => 'integer' ],
			[ 'type' => 'number' ],
			[ 'type' => 'boolean' ],
		] ];
		$leaf = self::object( [
			'item_id' => [ 'type' => 'string', 'pattern' => self::ID_PATTERN, 'minLength' => 1, 'maxLength' => 64 ],
			'op' => [ 'type' => 'string', 'enum' => [ 'eq', 'neq', 'contains', 'not_contains' ] ],
			'value' => $literal,
		], [ 'item_id', 'op', 'value' ] );
		$presence_leaf = self::object( [
			'item_id' => [ 'type' => 'string', 'pattern' => self::ID_PATTERN, 'minLength' => 1, 'maxLength' => 64 ],
			'op' => [ 'type' => 'string', 'enum' => [ 'answered', 'not_answered' ] ],
		], [ 'item_id', 'op' ] );
		$children = [
			'type' => 'array',
			'minItems' => 1,
			'maxItems' => 16,
			'description' => 'Nested condition objects; the compiler enforces maximum depth 4 and 128 total leaf rules.',
			'items' => [ 'type' => 'object', 'description' => 'Child condition validated by the registration compiler.' ],
		];
		$groups = [
			self::object( [ 'all' => $children ], [ 'all' ] ),
			self::object( [ 'any' => $children ], [ 'any' ] ),
		];
		return [ 'type' => 'object', 'oneOf' => array_merge( [ $leaf, $presence_leaf ], $groups ) ];
	}

	private static function selection_schema(): array {
		$condition = self::condition_schema();
		return self::object( [
			'min' => self::nullable_schema( [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 1000 ] ),
			'max' => self::nullable_schema( [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 1000 ] ),
			'exclusive_groups' => [ 'type' => 'array', 'maxItems' => 32, 'items' => [ 'type' => 'array', 'minItems' => 2, 'maxItems' => 16, 'items' => self::text_schema( 1, 200 ) ] ],
			'exclude_when' => [ 'type' => 'array', 'maxItems' => 32, 'items' => self::object( [
				'values' => [ 'type' => 'array', 'minItems' => 1, 'maxItems' => 16, 'items' => self::text_schema( 1, 200 ) ],
				'when' => $condition,
			], [ 'values', 'when' ] ) ],
		], [] );
	}

	private static function presentation_schema(): array {
		$link_copy = 'Plain text. Links: [text](/path) or [text](https://host/path); they open in a new tab.';
		return self::object( [
			'width' => [ 'type' => 'string', 'enum' => [ 'full', 'half' ] ],
			'choice_groups' => [
				'type' => 'array',
				'minItems' => 1,
				'maxItems' => 8,
				'items' => self::object( [
					'title' => self::text_schema( 1, 120 ),
					'description' => self::text_schema( 0, 500, $link_copy ),
					'values' => [
						'type' => 'array',
						'minItems' => 1,
						'maxItems' => 100,
						'items' => self::text_schema( 1, 200 ),
						'description' => "Values must be the question's choice values; values the question no longer offers are ignored.",
					],
				], [ 'title', 'description', 'values' ] ),
			],
			'choice_descriptions' => [
				'type' => 'array',
				'minItems' => 1,
				'maxItems' => 100,
				'items' => self::object( [
					'value' => self::text_schema( 1, 200 ),
					'description' => self::text_schema( 1, 500, $link_copy ),
				], [ 'value', 'description' ] ),
			],
		], [ 'width' ] );
	}

	private static function operation_schema(): array {
		$section_patch = self::object( [ 'title' => self::text_schema( 1, 200 ), 'description' => self::text_schema( 0, 2000 ) ] );
		$item_patch_properties = [
			'required' => [ 'type' => 'boolean' ],
			'label' => self::text_schema( 0, 200 ),
			'help' => self::text_schema( 0, 2000 ),
			'widget' => self::text_schema( 1, 64, 'The compiler validates legacy widget and catalogue presentation compatibility.' ),
			'choice_source' => self::reference_schema(),
			'when' => self::nullable_schema( self::condition_schema() ),
			'required_when' => self::nullable_schema( self::condition_schema() ),
			'selection' => self::nullable_schema( self::selection_schema() ),
			'presentation' => self::nullable_schema( self::presentation_schema() ),
		];
		$item_patch = self::object( $item_patch_properties );
		$index = [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 128 ];
		$section_id = [ 'type' => 'string', 'pattern' => self::ID_PATTERN, 'minLength' => 1, 'maxLength' => 64 ];
		$item_id = [ 'type' => 'string', 'pattern' => self::ID_PATTERN, 'minLength' => 1, 'maxLength' => 64 ];
		$variants = [
			self::operation_variant( 'add_section', [ 'section' => [ 'type' => 'object', 'description' => 'A closed section from composition_schema.sections; see read_form. The registration compiler validates this nested object.' ], 'index' => $index ], [ 'section', 'index' ] ),
			self::operation_variant( 'update_section', [ 'section_id' => $section_id, 'patch' => $section_patch ], [ 'section_id', 'patch' ] ),
			self::operation_variant( 'move_section', [ 'section_id' => $section_id, 'index' => $index ], [ 'section_id', 'index' ] ),
			self::operation_variant( 'remove_section', [ 'section_id' => $section_id ], [ 'section_id' ] ),
			self::operation_variant( 'add_item', [ 'section_id' => $section_id, 'item' => [ 'type' => 'object', 'description' => 'A closed item from composition_schema.sections[].items[]; see read_form. The registration compiler validates this nested object.' ], 'index' => $index ], [ 'section_id', 'item', 'index' ] ),
			self::operation_variant( 'update_item', [ 'item_id' => $item_id, 'patch' => $item_patch ], [ 'item_id', 'patch' ] ),
			self::operation_variant( 'move_item', [ 'item_id' => $item_id, 'section_id' => $section_id, 'index' => $index ], [ 'item_id', 'section_id', 'index' ] ),
			self::operation_variant( 'remove_item', [ 'item_id' => $item_id ], [ 'item_id' ] ),
		];
		return [ 'type' => 'object', 'oneOf' => $variants ];
	}

	private static function operation_variant( string $op, array $properties, array $required ): array {
		$properties = array_merge( [ 'op' => [ 'type' => 'string', 'enum' => [ $op ] ] ], $properties );
		$required[] = 'op';
		return self::object( $properties, $required );
	}

	private static function answers_schema(): array {
		return [
			'type' => 'object',
			'additionalProperties' => [ 'anyOf' => [
				[ 'type' => 'string', 'maxLength' => 4000 ],
				[ 'type' => 'boolean' ],
				[ 'type' => 'integer' ],
			[ 'type' => 'number' ],
			[ 'type' => 'array', 'maxItems' => 1000, 'items' => [ 'type' => 'string', 'maxLength' => 200 ] ],
			] ],
		];
	}

	private static function integrations_schema(): array {
		$control_choice = self::object( [ 'value' => self::text_schema( 1, 200 ), 'label' => self::text_schema( 1, 200 ) ], [ 'value', 'label' ] );
		$choice_source = self::object( [
			'field_key' => self::reference_schema(),
			'exclude_values' => [ 'type' => 'array', 'maxItems' => 1000, 'items' => self::text_schema( 1, 200 ) ],
		], [ 'field_key', 'exclude_values' ] );
		$control = self::object( [
			'kind' => [ 'type' => 'string', 'enum' => [ 'text', 'number', 'single_choice', 'multi_choice', 'boolean' ] ],
			'label' => self::text_schema( 1, 200 ),
			'help' => self::text_schema( 0, 2000 ),
			'choices' => [ 'type' => 'array', 'maxItems' => 1000, 'items' => [ 'anyOf' => [ self::text_schema( 1, 200 ), $control_choice ] ] ],
			'choice_source' => $choice_source,
			'profile_outputs' => [ 'type' => 'array', 'maxItems' => 16, 'items' => self::reference_schema() ],
			'output_revision' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9._-]{1,64}$', 'minLength' => 1, 'maxLength' => 64 ],
		], [ 'kind', 'label', 'help', 'choices' ] );
		$consent = self::object( [ 'label' => self::text_schema( 1, 200 ), 'help' => self::text_schema( 0, 2000 ) ], [ 'label', 'help' ] );
		$condition = self::object( [
			'control_key' => self::reference_schema(),
			'op' => [ 'type' => 'string', 'enum' => [ 'equals', 'contains' ] ],
			'value' => self::text_schema( 1, 200 ),
		], [ 'control_key', 'op', 'value' ] );
		$value = [ 'type' => 'object', 'oneOf' => [
			self::object( [ 'literal' => self::text_schema( 0, 200 ) ], [ 'literal' ] ),
			self::object( [ 'control_key' => self::reference_schema() ], [ 'control_key' ] ),
		] ];
		$output_rule = self::object( [
			'cases' => [ 'type' => 'array', 'maxItems' => 16, 'items' => self::object( [ 'when' => $condition, 'value' => $value ], [ 'when', 'value' ] ) ],
			'default' => $value,
		], [ 'cases', 'default' ] );
		$transform = self::object( [
			'outputs' => self::map_schema( $output_rule, 'Generic native field keys declared in this producer control.' ),
			'reject_when' => [
				'type' => 'array', 'maxItems' => 16,
				'description' => 'Each flat all-group has 1 to 16 control conditions; any matching group rejects the submitted control values.',
				'items' => self::object( [ 'all' => [ 'type' => 'array', 'minItems' => 1, 'maxItems' => 16, 'items' => $condition ] ], [ 'all' ] ),
			],
		], [ 'outputs' ] );
		return self::object( [
			'controls' => self::map_schema( $control, 'Generic control keys; no account, credential, or executable expressions.' ),
			'consents' => self::map_schema( $consent, 'Generic consent keys.' ),
			'transforms' => self::map_schema( $transform, 'Producer control keys only; outputs target declared generic native field keys.' ),
		], [ 'controls', 'consents', 'transforms' ] );
	}

	private static function map_schema( array $value_schema, string $description ): array {
		return [
			'type' => 'object',
			'description' => $description,
			'maxProperties' => 128,
			'propertyNames' => [ 'pattern' => self::REFERENCE_PATTERN ],
			'patternProperties' => [ self::REFERENCE_PATTERN => $value_schema ],
			'additionalProperties' => false,
		];
	}

	private static function nullable_schema( array $schema ): array {
		return [ 'anyOf' => [ $schema, [ 'type' => 'null' ] ] ];
	}

	private static function object( array $properties, array $required = [] ): array {
		return [
			'type' => 'object',
			'properties' => $properties,
			'required' => array_values( $required ),
			'additionalProperties' => false,
		];
	}

	private static function hash_schema(): array {
		return [ 'type' => 'string', 'pattern' => self::HASH_PATTERN, 'minLength' => 64, 'maxLength' => 64 ];
	}

	private static function reference_schema( string $description = '' ): array {
		$schema = [ 'type' => 'string', 'pattern' => self::REFERENCE_PATTERN, 'minLength' => 2, 'maxLength' => 128 ];
		if ( '' !== $description ) {
			$schema['description'] = $description;
		}
		return $schema;
	}

	private static function text_schema( int $minimum, int $maximum, string $description = '' ): array {
		$schema = [ 'type' => 'string', 'minLength' => $minimum, 'maxLength' => $maximum ];
		if ( '' !== $description ) {
			$schema['description'] = $description;
		}
		return $schema;
	}
}
