<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/directory/class-directory-configuration.php';
require_once __DIR__ . '/choices/class-profile-choice-option-sync.php';
require_once __DIR__ . '/class-profile-semantic-roles.php';
require_once __DIR__ . '/class-profile-visibility.php';

/**
 * Coordinates guarded updates to native profile definitions and Network policy.
 *
 * This service deliberately has no route registration and never reads or writes
 * member values. All primary writes share one checked database transaction.
 */
final class IARF_Profile_Field_Management_Service {
	private const OP_CREATE = 'profile_field_create';
	private const OP_UPDATE = 'profile_field_update';
	private const MAX_TABLES = 5;

	private const SUMMARY_NAME = 'The field label will change wherever this profile field appears.';
	private const SUMMARY_DESCRIPTION = 'The field help text will change.';
	private const SUMMARY_FIELD_ORDER = "The field's position within its profile group will change.";
	private const SUMMARY_REQUIRED = 'The profile requirement will change.';
	private const SUMMARY_VISIBILITY = 'The default profile visibility will change. Individual privacy choices are preserved.';
	private const SUMMARY_OWN_LEVEL_ONE = '1 member has a different setting of their own for this field, from joining or from a choice. It will apply instead of the default.';
	private const SUMMARY_OWN_LEVEL_MANY = '%d members have a different setting of their own for this field, from joining or from a choice. It will apply instead of the default.';
	private const SUMMARY_OWN_LEVEL_UNKNOWN = 'Members may have a setting of their own for this field, from joining or from a choice. It will apply instead of the default. They could not be counted.';
	private const SUMMARY_RESTRICTIONS = "This field's member type restrictions will change.";
	private const SUMMARY_CHOICES = 'The available profile choices or their order will change. Existing choice values are preserved.';
	private const SUMMARY_RETIREMENT = 'New selections of retired choices will be unavailable. Existing selections can be retained.';
	private const SUMMARY_CONTEXTS = 'The places where this field can be edited will change.';
	private const SUMMARY_ARCHIVE_ON = 'The field will be archived. Members will no longer see it; stored profile values are preserved.';
	private const SUMMARY_ARCHIVE_OFF = 'The field will become available again, subject to its editing permissions.';
	private const SUMMARY_ENABLED_OFF = 'Editing of this field will be disabled.';
	private const SUMMARY_ENABLED_ON = 'Editing of this field will be enabled, subject to its permissions.';
	private const SUMMARY_VALIDATION = 'The validation rules for new profile edits will change.';
	private const SUMMARY_ACTIVE_FORM = 'The published registration form uses this field and will reflect these settings.';
	private const SUMMARY_CLOSED_INCOMPATIBLE = 'The published form must be updated before registration can reopen.';
	private const SUMMARY_BINDING = 'The field will receive a stable configuration key.';
	private const SUMMARY_ROLE = 'The field will be assigned a different profile role.';
	private const SUMMARY_NOOP = 'No field settings will change.';

	/** @var object */
	private $configuration_store;
	/** @var object */
	private $catalogue;
	/** @var object */
	private $native_commands;
	/** @var object */
	private $compiler;
	/** @var object */
	private $snapshot_store;
	/** @var object */
	private $idempotency_store;
	/** @var object|null */
	private $database;
	private array $registry;
	private array $prospective_member_types;

	/**
	 * @param object $configuration_store Configuration store.
	 * @param object $catalogue Field catalogue.
	 * @param object $native_commands Native definition commands.
	 * @param object $compiler Registration compiler.
	 * @param object $snapshot_store Registration snapshot store.
	 * @param object $idempotency_store Authenticated request idempotency store.
	 * @param object|null $database Optional wpdb-shaped connection.
	 * @param array $registry Registered integration definitions.
	 * @param array $prospective_member_types Prospective member types.
	 */
	public function __construct(
		$configuration_store,
		$catalogue,
		$native_commands,
		$compiler,
		$snapshot_store,
		$idempotency_store,
		$database = null,
		array $registry = [],
		array $prospective_member_types = []
	) {
		$this->configuration_store = $configuration_store;
		$this->catalogue = $catalogue;
		$this->native_commands = $native_commands;
		$this->compiler = $compiler;
		$this->snapshot_store = $snapshot_store;
		$this->idempotency_store = $idempotency_store;
		$this->database = $database;
		$this->registry = $registry;
		$this->prospective_member_types = $prospective_member_types;
	}

	/** @return array|WP_Error */
	public function read_admin_state(): array|WP_Error {
		$current = $this->read_current_state();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$groups = $this->native_commands->list_groups();
		if ( is_wp_error( $groups ) || ! is_array( $groups ) ) {
			return is_wp_error( $groups ) ? $groups : $this->unavailable_error();
		}
		$visibility_levels = $this->visibility_registry();
		if ( is_wp_error( $visibility_levels ) ) {
			return $visibility_levels;
		}
		$member_types = $this->member_type_registry();
		if ( is_wp_error( $member_types ) ) {
			return $member_types;
		}
		$integrations = $this->integration_registry();
		if ( is_wp_error( $integrations ) ) {
			return $integrations;
		}
		$semantic_roles = IARF_Profile_Semantic_Roles::choices( $current['catalogue']['fields'] ?? [] );
		return [
			'catalogue' => $current['catalogue'],
			'groups' => $groups,
			'visibility_levels' => $visibility_levels,
			'semantic_roles' => $semantic_roles,
			'member_types' => $member_types,
			'integrations' => $integrations,
		];
	}

	/** @return array|WP_Error */
	public function read_field( string $field_key ): array|WP_Error {
		if ( ! $this->valid_field_reference( $field_key ) ) {
			return $this->invalid_error();
		}
		$current = $this->read_current_state();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$field = $current['catalogue']['fields'][ $field_key ] ?? null;
		if ( ! is_array( $field ) ) {
			return $this->not_found_error();
		}
		$field_id = $this->catalogue_field_id( $field );
		if ( null === $field_id ) {
			return $this->unavailable_error();
		}
		$definition = $this->native_commands->read_definition( $field_id );
		if ( is_wp_error( $definition ) ) {
			return $definition;
		}
		if ( ! is_array( $definition ) || ( $definition['id'] ?? null ) !== $field_id || ( $definition['group_id'] ?? null ) !== $this->catalogue_group_id( $field ) ) {
			return $this->unavailable_error();
		}
		$missing_options = IARF_Profile_Choice_Option_Sync::missing_options( $field, array_column( $definition['choices'] ?? [], 'value' ), is_array( $this->registry['choice_sources'] ?? null ) ? $this->registry['choice_sources'] : [] );
		if ( is_wp_error( $missing_options ) ) {
			return $missing_options;
		}
		$after = $this->read_current_state();
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		if ( ! hash_equals( $current['configuration_revision'], $after['configuration_revision'] )
			|| ! hash_equals( $current['native_signature'], $after['native_signature'] )
		) {
			return $this->conflict_error();
		}
		return [
			'field_key' => $field_key,
			'definition' => $definition,
			'policy' => is_array( $field['policy'] ?? null ) ? $field['policy'] : [],
			'configuration_revision' => $current['configuration_revision'],
			'native_signature' => $current['native_signature'],
			'missing_options' => $missing_options,
		];
	}

	/** @return array|WP_Error */
	public function preview_update( string $field_key, array $patch, string $configuration_revision, string $native_signature ): array|WP_Error {
		if ( ! $this->valid_field_reference( $field_key ) || ! $this->valid_patch( $patch ) || ! $this->valid_revision( $configuration_revision ) || ! $this->valid_revision( $native_signature ) ) {
			return $this->invalid_error();
		}
		$current = $this->read_current_state( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$field = $current['catalogue']['fields'][ $field_key ] ?? null;
		$field_id = is_array( $field ) ? $this->catalogue_field_id( $field ) : null;
		if ( null === $field_id ) {
			return $this->not_found_error();
		}
		$original = $this->native_commands->read_definition( $field_id );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		if ( ! is_array( $original ) || ( $original['id'] ?? null ) !== $field_id || ( $original['group_id'] ?? null ) !== $this->catalogue_group_id( $field ) ) {
			return $this->unavailable_error();
		}
		$normalized_policy = $this->normalize_policy_envelope( $patch['policy'], $field['policy'] ?? [] );
		if ( is_wp_error( $normalized_policy ) ) {
			return $normalized_policy;
		}
		$patch['policy'] = $normalized_policy;
		$prepared = null;
		if ( is_array( $patch['definition'] ) ) {
			$prepared = $this->native_commands->prepare_update( $original, $patch['definition'] );
			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}
			if ( ! is_array( $prepared ) ) {
				return $this->unavailable_error();
			}
		}
		return $this->build_update_preview( $current, $field_key, $field, $original, $prepared, $patch );
	}

	/** @return array|WP_Error */
	public function create_field( array $input, string $configuration_revision, string $native_signature, int $actor_id, string $idempotency_key ): array|WP_Error {
		if ( ! $this->valid_create_input( $input ) || ! $this->valid_revision( $configuration_revision ) || ! $this->valid_revision( $native_signature ) || $actor_id <= 0 || ! $this->valid_idempotency_key( $idempotency_key ) ) {
			return $this->invalid_error();
		}
		$payload = [
			'operation' => self::OP_CREATE,
			'input' => $input,
			'configuration_revision' => $configuration_revision,
			'native_signature' => $native_signature,
		];
		return $this->run_mutation(
			self::OP_CREATE,
			$actor_id,
			$idempotency_key,
			$payload,
			function( $claim, array &$affected_ids, bool &$effects_attempted ) use ( $input, $configuration_revision, $native_signature ) {
				return $this->execute_create( $claim, $input, $configuration_revision, $native_signature, $affected_ids, $effects_attempted );
			}
		);
	}

	/** @return array|WP_Error */
	public function update_field( string $field_key, array $patch, string $configuration_revision, string $native_signature, string $impact_token, int $actor_id, string $idempotency_key ): array|WP_Error {
		if ( ! $this->valid_field_reference( $field_key ) || ! $this->valid_patch( $patch ) || ! $this->valid_revision( $configuration_revision ) || ! $this->valid_revision( $native_signature ) || ! $this->valid_revision( $impact_token ) || $actor_id <= 0 || ! $this->valid_idempotency_key( $idempotency_key ) ) {
			return $this->invalid_error();
		}
		$payload = [
			'operation' => self::OP_UPDATE,
			'field_key' => $field_key,
			'patch' => $patch,
			'configuration_revision' => $configuration_revision,
			'native_signature' => $native_signature,
			'impact_token' => $impact_token,
		];
		return $this->run_mutation(
			self::OP_UPDATE,
			$actor_id,
			$idempotency_key,
			$payload,
			function( $claim, array &$affected_ids, bool &$effects_attempted ) use ( $field_key, $patch, $configuration_revision, $native_signature, $impact_token ) {
				return $this->execute_update( $claim, $field_key, $patch, $configuration_revision, $native_signature, $impact_token, $affected_ids, $effects_attempted );
			}
		);
	}

	private function build_update_preview( array $current, string $field_key, array $catalogue_field, array $original, ?array $prepared_definition, array $patch ): array|WP_Error {
		$policy = $patch['policy'];
		$current_role = is_string( $catalogue_field['semantic_role'] ?? null ) ? $catalogue_field['semantic_role'] : null;
		$role = IARF_Profile_Semantic_Roles::effective_role( $patch, $current_role );
		if ( array_key_exists( 'semantic_role', $patch ) ) {
			$role_check = IARF_Profile_Semantic_Roles::validate_assignment( $role, (string) ( $original['native_type'] ?? '' ), $field_key, $current['configuration'] );
			if ( is_wp_error( $role_check ) ) return $role_check;
		}
		$role_changed = array_key_exists( 'semantic_role', $patch ) && $role !== $current_role;
		$field_id = $original['id'] ?? null;
		if ( ! is_int( $field_id ) || $field_id <= 0 || ( $catalogue_field['source']['field_id'] ?? null ) !== $field_id ) {
			return $this->unavailable_error();
		}
		$candidate_field = $this->candidate_catalogue_field( $catalogue_field, $prepared_definition ?? $original, $policy, $original['choices'], $role );
		if ( is_wp_error( $candidate_field ) ) {
			return $candidate_field;
		}
		$configuration_key = $this->is_unbound_key( $field_key ) ? $this->temporary_key( 'preview', $field_id, $current['configuration']['bindings'] ) : $field_key;
		$candidate_configuration = $this->candidate_configuration( $current['configuration'], $configuration_key, $field_id, $policy, $this->is_unbound_key( $field_key ), $role );
		if ( [] !== $this->configuration_store->validate( $candidate_configuration ) || ! $this->catalogue->policy_is_compatible( $policy, $candidate_field ) ) {
			return $this->invalid_error();
		}
		if ( $this->protected_required_root( $original ) && ( false === $policy['enabled'] || true === $policy['archived'] ) ) {
			return $this->invalid_error();
		}
		if ( $this->open_to_members( $catalogue_field['policy'] ?? [] ) && ! $this->open_to_members( $policy ) ) {
			$google_required = $this->google_requires_field( $field_key );
			if ( is_wp_error( $google_required ) ) {
				return $google_required;
			}
			if ( $google_required ) {
				return new WP_Error( 'google_required_field', __( 'This field is required by Google sign-in and cannot be archived, disabled or restricted to administrators.', 'iarf-network' ), [ 'status' => 409 ] );
			}
		}

		$active = $this->read_active_snapshot( $current['configuration'] );
		if ( is_wp_error( $active ) ) {
			return $active;
		}
		$before = null;
		$after = null;
		$compatible = true;
		$errors = [];
		$active_form_items = [];
		$candidate_catalogue = $this->candidate_catalogue( $current['catalogue'], $field_key, $candidate_field, $candidate_configuration );
		if ( is_array( $active ) ) {
			$before = $this->compile_outcome( $active['composition'], $current['catalogue'] );
			$after = $this->compile_outcome( $active['composition'], $candidate_catalogue );
			$compatible = (bool) $after['ok'];
			$errors = $after['errors'];
			$active_form_items = $this->affected_active_items( $active['composition'], $field_key );
		}

		$directory_before = null;
		$directory_after = null;
		$directory_references = [];
		$directory = $current['configuration']['directory'] ?? null;
		if ( is_array( $directory ) && in_array( $field_key, IARF_Directory_Configuration::references( $directory ), true ) ) {
			$directory_references[] = $field_key;
			$member_types = $this->member_type_registry();
			if ( is_wp_error( $member_types ) ) {
				$directory_before = [ 'member_types' => 'Directory member-type registry is unavailable.' ];
				$directory_after = $directory_before;
			} else {
				$directory_before = IARF_Directory_Configuration::validate_catalogue( $directory, $current['catalogue'], $member_types );
				$directory_after = IARF_Directory_Configuration::validate_catalogue( $directory, $candidate_catalogue, $member_types );
			}
			if ( [] !== $directory_after ) {
				$compatible = false;
				foreach ( $directory_after as $path => $message ) {
					$errors[ 'directory.' . $path ] = $message;
				}
			}
		}

		$summary = $this->update_summary( $original, $prepared_definition, $catalogue_field['policy'] ?? [], $policy, $active_form_items, ! empty( $current['registration']['enabled'] ), ! $compatible, $this->is_unbound_key( $field_key ) );
		if ( $role_changed ) {
			$summary = array_values( array_diff( $summary, [ self::SUMMARY_NOOP ] ) );
			$summary[] = self::SUMMARY_ROLE;
			$summary = array_slice( array_values( array_unique( $summary ) ), 0, 17 );
		}
		$requires_confirmation = [] !== $summary && [ self::SUMMARY_NOOP ] !== $summary;
		$token = $this->impact_hash( [
			'operation' => self::OP_UPDATE,
			'key' => $field_key,
			'patch' => $patch,
			'configuration_revision' => $current['configuration_revision'],
			'native_signature' => $current['native_signature'],
			'active_snapshot' => is_array( $active ) ? $active['revision'] : null,
			'before' => $before,
			'after' => $after,
			'directory_before' => $directory_before,
			'directory_after' => $directory_after,
		] );
		if ( null === $token ) {
			return $this->unavailable_error();
		}
		return [
			'compatible' => $compatible,
			'impact' => [
				'token' => $token,
				'requires_confirmation' => $requires_confirmation,
				'active_form_items' => $active_form_items,
				'directory_references' => $directory_references,
				'summary' => $summary,
			],
			'errors' => $errors,
		];
	}

	private function execute_create( $claim, array $input, string $configuration_revision, string $native_signature, array &$affected_ids, bool &$effects_attempted ): array|WP_Error {
		$current = $this->read_current_state( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$definition = $this->native_commands->prepare_create( $input['definition'] );
		if ( is_wp_error( $definition ) ) {
			return $definition;
		}
		if ( ! is_array( $definition ) ) {
			return $this->unavailable_error();
		}
		$policy = $input['policy'];
		if ( false === $policy['enabled'] || true === $policy['archived'] ) {
			return $this->invalid_error();
		}
		$role = is_string( $input['semantic_role'] ?? null ) ? $input['semantic_role'] : null;
		$role_check = IARF_Profile_Semantic_Roles::validate_assignment( $role, (string) ( $definition['native_type'] ?? '' ), '', $current['configuration'] );
		if ( is_wp_error( $role_check ) ) {
			return $role_check;
		}
		$field = $this->project_created_field( $definition, $current['catalogue'], $policy, $role );
		if ( is_wp_error( $field ) ) {
			return $field;
		}
		$temp_key = $this->temporary_key( 'create', 0, $current['configuration']['bindings'] );
		$temp_config = $this->candidate_configuration( $current['configuration'], $temp_key, $this->unused_field_id( $current['configuration'] ), $policy, true, $role );
		if ( [] !== $this->configuration_store->validate( $temp_config ) || ! $this->catalogue->policy_is_compatible( $policy, $field ) ) {
			return $this->invalid_error();
		}
		$before_active = $this->read_active_snapshot( $current['configuration'] );
		if ( is_wp_error( $before_active ) ) {
			return $before_active;
		}
		$before_outcome = is_array( $before_active ) ? $this->compile_outcome( $before_active['composition'], $current['catalogue'] ) : null;
		$effect_key = $this->stable_effect_key( $claim );
		if ( null === $effect_key || array_key_exists( $effect_key, $current['configuration']['bindings'] ) || array_key_exists( $effect_key, $current['configuration']['policies'] ) ) {
			return $this->unavailable_error();
		}

		$effects_attempted = true;
		$created = $this->native_commands->create_field( $definition );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		if ( ! is_array( $created ) || true !== ( $created['success'] ?? null ) || ! is_int( $created['field_id'] ?? null ) || $created['field_id'] <= 0 || ! is_array( $created['definition'] ?? null ) ) {
			return $this->unavailable_error();
		}
		$field_id = $created['field_id'];
		$affected_ids[] = $field_id;
		$this->invalidate_native_caches( $affected_ids );
		$readback = $this->native_commands->read_definition( $field_id );
		if ( is_wp_error( $readback ) || ! is_array( $readback ) || ! $this->created_definition_matches( $readback, $definition ) || ! $this->same_value( $readback, $created['definition'] ) ) {
			return $this->unavailable_error();
		}
		$candidate = $this->candidate_configuration( $current['configuration'], $effect_key, $field_id, $policy, true, $role );
		if ( [] !== $this->configuration_store->validate( $candidate ) ) {
			return $this->invalid_error();
		}
		$write = $this->configuration_store->write( $current['snapshot'], $candidate );
		if ( is_wp_error( $write ) ) {
			return $write;
		}
		if ( empty( $write['ok'] ) || ! is_array( $write['snapshot']['configuration'] ?? null ) || ! $this->same_value( $candidate, $write['snapshot']['configuration'] ) ) {
			return $this->unavailable_error();
		}
		$this->invalidate_configuration_cache();
		$this->native_commands->invalidate_definitions( $affected_ids );
		$after = $this->read_current_state();
		if ( is_wp_error( $after ) || ! $this->same_value( $candidate, $after['configuration'] ?? null ) ) {
			return $this->unavailable_error();
		}
		$final_field = $after['catalogue']['fields'][ $effect_key ] ?? null;
		if ( ! is_array( $final_field ) || ( $final_field['source']['field_id'] ?? null ) !== $field_id || ! $this->catalogue->policy_is_compatible( $policy, $final_field ) ) {
			return $this->unavailable_error();
		}
		$after_active = $this->read_active_snapshot( $after['configuration'] );
		if ( is_wp_error( $after_active ) ) {
			return $after_active;
		}
		$after_outcome = is_array( $after_active ) ? $this->compile_outcome( $after_active['composition'], $after['catalogue'] ) : null;
		$impact_token = $this->impact_hash( [
			'operation' => self::OP_CREATE,
			'key' => $effect_key,
			'input' => $input,
			'configuration_revision' => $configuration_revision,
			'native_signature' => $native_signature,
			'active_snapshot' => is_array( $after_active ) ? $after_active['revision'] : null,
			'before' => $before_outcome,
			'after' => $after_outcome,
		] );
		if ( null === $impact_token ) {
			return $this->unavailable_error();
		}
		return [
			'success' => true,
			'field_key' => $effect_key,
			'field_id' => $field_id,
			'configuration_revision' => $after['configuration_revision'],
			'native_signature' => $after['native_signature'],
			'catalogue_revision' => $after['catalogue']['catalogue_revision'],
			'impact' => [
				'token' => $impact_token,
				'requires_confirmation' => false,
				'active_form_items' => [],
				'summary' => [ self::SUMMARY_BINDING ],
			],
		];
	}

	private function execute_update( $claim, string $field_key, array $patch, string $configuration_revision, string $native_signature, string $impact_token, array &$affected_ids, bool &$effects_attempted ): array|WP_Error {
		$current = $this->read_current_state( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$field = $current['catalogue']['fields'][ $field_key ] ?? null;
		if ( ! is_array( $field ) ) {
			return $this->not_found_error();
		}
		$normalized_policy = $this->normalize_policy_envelope( $patch['policy'], $field['policy'] ?? [] );
		if ( is_wp_error( $normalized_policy ) ) {
			return $normalized_policy;
		}
		$patch['policy'] = $normalized_policy;
		$field_id = $this->catalogue_field_id( $field );
		$group_id = $this->catalogue_group_id( $field );
		if ( null === $field_id || null === $group_id ) {
			return $this->unavailable_error();
		}
		$original = $this->native_commands->read_definition( $field_id );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		if ( ! is_array( $original ) || ( $original['id'] ?? null ) !== $field_id || ( $original['group_id'] ?? null ) !== $group_id ) {
			return $this->unavailable_error();
		}
		$affected_ids = array_merge( [ $field_id ], $this->definition_choice_ids( $original ) );
		$prepared = null;
		if ( is_array( $patch['definition'] ) ) {
			$prepared = $this->native_commands->prepare_update( $original, $patch['definition'] );
			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}
			if ( ! is_array( $prepared ) ) {
				return $this->unavailable_error();
			}
		}
		$preview = $this->build_update_preview( $current, $field_key, $field, $original, $prepared, $patch );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		if ( ! hash_equals( $preview['impact']['token'], $impact_token ) ) {
			return $this->confirmation_error();
		}
		if ( ! $preview['compatible'] ) {
			if ( [] !== ( $preview['impact']['directory_references'] ?? [] ) ) {
				return $this->invalid_error();
			}
			if ( ! empty( $current['registration']['enabled'] ) && is_string( $current['registration']['active_revision'] ?? null ) ) {
				return $this->registration_incompatible_error();
			}
		}
		$first_binding = $this->is_unbound_key( $field_key );
		$current_role = is_string( $field['semantic_role'] ?? null ) ? $field['semantic_role'] : null;
		$role = IARF_Profile_Semantic_Roles::effective_role( $patch, $current_role );
		$role_changed = array_key_exists( 'semantic_role', $patch ) && $role !== $current_role;
		$definition_changed = null !== $prepared && ! $this->definition_matches_update( $original, $prepared );
		$policy_changed = ! $this->policy_effectively_same( $field['policy'] ?? [], $patch['policy'] );
		$has_changes = $first_binding || $definition_changed || $policy_changed || $role_changed;
		$persist_key = $field_key;
		if ( $first_binding ) {
			$persist_key = $this->stable_effect_key( $claim );
			if ( null === $persist_key || array_key_exists( $persist_key, $current['configuration']['bindings'] ) || array_key_exists( $persist_key, $current['configuration']['policies'] ) ) {
				return $this->unavailable_error();
			}
		}

		if ( ! $has_changes ) {
			return $this->verified_response( $field_key, $field_id, $current, $preview['impact'] );
		}

		$candidate = $this->candidate_configuration( $current['configuration'], $persist_key, $field_id, $patch['policy'], $first_binding, $role );
		if ( [] !== $this->configuration_store->validate( $candidate ) ) {
			return $this->invalid_error();
		}
		if ( $definition_changed ) {
			$effects_attempted = true;
			$updated = $this->native_commands->update_field( $original, $prepared );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			if ( ! is_array( $updated ) || true !== ( $updated['success'] ?? null ) || ( $updated['field_id'] ?? null ) !== $field_id || ! is_array( $updated['definition'] ?? null ) ) {
				return $this->unavailable_error();
			}
			$this->native_commands->invalidate_definitions( $affected_ids );
			$readback = $this->native_commands->read_definition( $field_id );
			if ( is_wp_error( $readback ) || ! is_array( $readback ) || ! $this->updated_definition_matches( $original, $readback, $prepared ) || ! $this->same_value( $readback, $updated['definition'] ) ) {
				return $this->unavailable_error();
			}
		}
		if ( $policy_changed || $first_binding || $role_changed ) {
			$effects_attempted = true;
			$write = $this->configuration_store->write( $current['snapshot'], $candidate );
			if ( is_wp_error( $write ) ) {
				return $write;
			}
			if ( empty( $write['ok'] ) || ! is_array( $write['snapshot']['configuration'] ?? null ) || ! $this->same_value( $candidate, $write['snapshot']['configuration'] ) ) {
				return $this->unavailable_error();
			}
		}
		$this->invalidate_configuration_cache();
		$this->native_commands->invalidate_definitions( $affected_ids );
		$after = $this->read_current_state();
		if ( is_wp_error( $after ) || ! $this->same_value( $candidate, $after['configuration'] ?? null ) ) {
			return $this->unavailable_error();
		}
		$after_field = $after['catalogue']['fields'][ $persist_key ] ?? null;
		if ( ! is_array( $after_field ) || ( $after_field['source']['field_id'] ?? null ) !== $field_id || ! $this->catalogue->policy_is_compatible( $patch['policy'], $after_field ) ) {
			return $this->unavailable_error();
		}
		$final_definition = $this->native_commands->read_definition( $field_id );
		if ( is_wp_error( $final_definition ) || ! is_array( $final_definition ) ) {
			return $this->unavailable_error();
		}
		if ( $definition_changed && ! $this->updated_definition_matches( $original, $final_definition, $prepared ) ) {
			return $this->unavailable_error();
		}
		$after_active = $this->read_active_snapshot( $after['configuration'] );
		if ( is_wp_error( $after_active ) ) {
			return $after_active;
		}
		if ( is_array( $after_active ) ) {
			$after_compile = $this->compiler->compile( $after_active['composition'], $after['catalogue'], $this->integration_registry_value(), $this->prospective_member_types );
			if ( is_wp_error( $after_compile ) && ! empty( $after['registration']['enabled'] ) ) {
				return $this->registration_incompatible_error();
			}
		}
		return $this->verified_response( $persist_key, $field_id, $after, $preview['impact'] );
	}

	private function verified_response( string $field_key, int $field_id, array $current, array $impact ): array {
		return [
			'success' => true,
			'field_key' => $field_key,
			'field_id' => $field_id,
			'configuration_revision' => $current['configuration_revision'],
			'native_signature' => $current['native_signature'],
			'catalogue_revision' => $current['catalogue']['catalogue_revision'],
			'impact' => $impact,
		];
	}

	/**
	 * Run one claim and mutation inside a checked owned transaction.
	 *
	 * @param callable $work Receives claim, affected IDs and effect marker.
	 * @return array|WP_Error
	 */
	private function run_mutation( string $operation, int $actor_id, string $idempotency_key, array $payload, callable $work ): array|WP_Error {
		$database = $this->database();
		if ( null === $database ) {
			return $this->unavailable_error();
		}
		$previous_suppression = null;
		$suppression_changed = false;
		$transaction = null;
		$owned = false;
		$affected_ids = [];
		$effects_attempted = false;
		$response = null;
		try {
			if ( ! method_exists( $database, 'suppress_errors' ) || ! property_exists( $database, 'last_error' ) ) {
				$response = $this->unavailable_error();
			} else {
				$previous_suppression = $database->suppress_errors( true );
				if ( ! is_bool( $previous_suppression ) ) {
					$response = $this->unavailable_error();
				} else {
					$suppression_changed = true;
					$response = $this->run_owned_mutation( $database, $operation, $actor_id, $idempotency_key, $payload, $work, $transaction, $owned, $affected_ids, $effects_attempted );
				}
			}
		} catch ( Throwable $error ) {
			if ( $owned && is_object( $transaction ) ) {
				$response = $this->rollback_failure( $transaction, $owned, $this->unavailable_error(), $effects_attempted, $affected_ids );
			} else {
				$response = $this->unavailable_error();
			}
		} finally {
			if ( $owned && is_object( $transaction ) ) {
				$response = $this->rollback_failure( $transaction, $owned, $this->uncertain_error(), true, $affected_ids );
			}
			if ( $effects_attempted ) {
				$this->invalidate_native_caches( $affected_ids );
				$this->invalidate_configuration_cache();
			}
			if ( $suppression_changed ) {
				try {
					$restored_from = $database->suppress_errors( $previous_suppression );
					$restored_state = $database->suppress_errors( $previous_suppression );
					if ( ! is_bool( $restored_from ) || true !== $restored_from || ! is_bool( $restored_state ) || $previous_suppression !== $restored_state ) $response = $this->uncertain_error();
				} catch ( Throwable $error ) {
					$response = $this->uncertain_error();
				}
			}
		}
		return $response;
	}

	/**
	 * The error state is already suppressed and no caller transaction is active.
	 *
	 * @param callable $work Receives claim, affected IDs and effect marker.
	 * @return array|WP_Error
	 */
	private function run_owned_mutation( $database, string $operation, int $actor_id, string $idempotency_key, array $payload, callable $work, &$transaction, bool &$owned, array &$affected_ids, bool &$effects_attempted ): array|WP_Error {
		$tables = $this->definition_tables( $database );
		if ( is_wp_error( $tables ) || ! $this->tables_are_transactional( $database, $tables ) || ! class_exists( 'IARF_Database_Transaction_Control' ) ) {
			return $this->unavailable_error();
		}
		$transaction = new IARF_Database_Transaction_Control( $database );
		if ( false !== $transaction->transaction_state() ) {
			return $this->unavailable_error();
		}
		[ $begin_ok, $begin_state ] = $transaction->run_control_and_observe( 'START TRANSACTION' );
		$owned = true === $begin_state;
		if ( ! $begin_ok || true !== $begin_state ) {
			if ( $owned ) return $this->rollback_failure( $transaction, $owned, $this->unavailable_error(), false, $affected_ids );
			return null === $begin_state ? $this->uncertain_error() : $this->unavailable_error();
		}

		$claim = $this->idempotency_store->claim( $actor_id, $operation, $idempotency_key, $payload );
		if ( is_wp_error( $claim ) ) return $this->rollback_failure( $transaction, $owned, $claim, false, $affected_ids );
		if ( ! is_object( $claim ) || ! method_exists( $claim, 'is_fresh' ) ) return $this->rollback_failure( $transaction, $owned, $this->unavailable_error(), false, $affected_ids );
		if ( ! $claim->is_fresh() ) {
			if ( ! method_exists( $this->idempotency_store, 'replay' ) ) return $this->rollback_failure( $transaction, $owned, $this->unavailable_error(), false, $affected_ids );
			$replay = $this->idempotency_store->replay( $claim );
			if ( ! is_array( $replay ) ) return $this->rollback_failure( $transaction, $owned, $this->unavailable_error(), false, $affected_ids );
			$committed = $this->commit_owned_transaction( $transaction, $owned );
			return is_wp_error( $committed ) ? $committed : $replay;
		}

		$lock_target = $this->mutation_lock_target( $operation, $payload );
		if ( is_wp_error( $lock_target ) ) return $this->rollback_failure( $transaction, $owned, $lock_target, false, $affected_ids );
		$affected_ids = $lock_target['affected_ids'];
		if ( ! $this->lock_definitions( $database, $tables, $lock_target['group_id'], $lock_target['field_id'] ) ) return $this->rollback_failure( $transaction, $owned, $this->conflict_error(), false, $affected_ids );
		$this->invalidate_native_caches( $affected_ids );
		$this->invalidate_configuration_cache();
		$locked_state = $this->read_current_state( $payload['configuration_revision'] ?? null, $payload['native_signature'] ?? null );
		if ( is_wp_error( $locked_state ) ) return $this->rollback_failure( $transaction, $owned, $locked_state, false, $affected_ids );
		if ( ! $this->same_lock_target( $lock_target, $locked_state, $operation, $payload ) ) return $this->rollback_failure( $transaction, $owned, $this->conflict_error(), false, $affected_ids );

		$result = $work( $claim, $affected_ids, $effects_attempted );
		if ( is_wp_error( $result ) ) return $this->rollback_failure( $transaction, $owned, $result, $effects_attempted, $affected_ids );
		if ( ! is_array( $result ) || true !== ( $result['success'] ?? null ) ) return $this->rollback_failure( $transaction, $owned, $this->unavailable_error(), true, $affected_ids );
		$completed = $this->idempotency_store->complete( $claim, $result );
		if ( true !== $completed ) return $this->rollback_failure( $transaction, $owned, $this->uncertain_error(), true, $affected_ids );
		$committed = $this->commit_owned_transaction( $transaction, $owned );
		return is_wp_error( $committed ) ? $committed : $result;
	}

	/**
	 * Resolve the lock rows from a stable catalogue view before taking locks.
	 * The caller clears Native/configuration caches and rereads this identity
	 * after the fixed-order locks have been acquired.
	 *
	 * @return array|WP_Error
	 */
	private function mutation_lock_target( string $operation, array $payload ): array|WP_Error {
		$configuration_revision = $payload['configuration_revision'] ?? null;
		$native_signature = $payload['native_signature'] ?? null;
		if ( ! $this->valid_revision( $configuration_revision ) || ! $this->valid_revision( $native_signature ) ) {
			return $this->invalid_error();
		}
		$current = $this->read_current_state( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( self::OP_CREATE === $operation ) {
			$group_id = $this->strict_int( $payload['input']['definition']['group_id'] ?? null );
			if ( null === $group_id || $group_id <= 0 ) {
				return $this->invalid_error();
			}
			return [ 'group_id' => $group_id, 'field_id' => null, 'field_key' => null, 'affected_ids' => [] ];
		}
		if ( self::OP_UPDATE !== $operation || ! is_string( $payload['field_key'] ?? null ) ) {
			return $this->invalid_error();
		}
		$field_key = $payload['field_key'];
		$field = $current['catalogue']['fields'][ $field_key ] ?? null;
		if ( ! is_array( $field ) ) {
			return $this->not_found_error();
		}
		$field_id = $this->catalogue_field_id( $field );
		$group_id = $this->catalogue_group_id( $field );
		if ( null === $field_id || null === $group_id ) {
			return $this->unavailable_error();
		}
		$affected_ids = [ $field_id ];
		foreach ( $field['choices'] ?? [] as $choice ) {
			if ( is_array( $choice ) && is_int( $choice['id'] ?? null ) && $choice['id'] > 0 ) {
				$affected_ids[] = $choice['id'];
			}
		}
		$affected_ids = array_values( array_unique( $affected_ids ) );
		return [ 'group_id' => $group_id, 'field_id' => $field_id, 'field_key' => $field_key, 'affected_ids' => $affected_ids ];
	}

	private function same_lock_target( array $target, array $current, string $operation, array $payload ): bool {
		if ( self::OP_CREATE === $operation ) {
			return null === $target['field_id']
				&& is_int( $target['group_id'] )
				&& $target['group_id'] === $this->strict_int( $payload['input']['definition']['group_id'] ?? null );
		}
		$field_key = $target['field_key'] ?? null;
		$field = is_string( $field_key ) ? ( $current['catalogue']['fields'][ $field_key ] ?? null ) : null;
		return is_array( $field )
			&& $target['field_id'] === $this->catalogue_field_id( $field )
			&& $target['group_id'] === $this->catalogue_group_id( $field );
	}

	private function read_current_state( ?string $expected_configuration_revision = null, ?string $expected_native_signature = null ): array|WP_Error {
		$before = $this->configuration_store->read();
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		if ( ! is_array( $before ) || empty( $before['ok'] ) || ! is_array( $before['configuration'] ?? null ) || ! $this->valid_revision( $before['revision'] ?? null ) ) {
			return $this->unavailable_error();
		}
		$catalogue = $this->catalogue->snapshot();
		if ( is_wp_error( $catalogue ) ) {
			return $catalogue;
		}
		$after = $this->configuration_store->read();
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		if ( ! is_array( $after ) || empty( $after['ok'] ) || ! is_array( $after['configuration'] ?? null ) || ! $this->valid_revision( $after['revision'] ?? null ) ) {
			return $this->unavailable_error();
		}
		$stable = hash_equals( $before['revision'], $after['revision'] )
			&& hash_equals( $before['revision'], (string) ( $catalogue['configuration_revision'] ?? '' ) );
		$native = $catalogue['native_signature'] ?? null;
		if ( ! $stable || ! $this->valid_revision( $native ) || ! $this->valid_revision( $catalogue['catalogue_revision'] ?? null ) || ! is_array( $catalogue['fields'] ?? null ) ) {
			return null !== $expected_configuration_revision && null !== $expected_native_signature ? $this->conflict_error() : $this->unavailable_error();
		}
		if ( null !== $expected_configuration_revision && ( ! hash_equals( $before['revision'], $expected_configuration_revision ) || ! hash_equals( $native, (string) $expected_native_signature ) ) ) {
			return $this->conflict_error();
		}
		return [
			'snapshot' => $before,
			'configuration' => $before['configuration'],
			'configuration_revision' => $before['revision'],
			'native_signature' => $native,
			'catalogue' => $catalogue,
			'registration' => $this->registration_projection( $before['configuration'] ),
		];
	}

	private function registration_projection( array $configuration ): array {
		$registration = is_array( $configuration['registration'] ?? null ) ? $configuration['registration'] : [];
		return [
			'enabled' => $registration['enabled'] ?? true,
			'active_revision' => $registration['active_revision'] ?? null,
			'draft' => $registration['draft'] ?? null,
			'history' => $registration['history'] ?? [],
		];
	}

	private function read_active_snapshot( array $configuration ): array|null|WP_Error {
		$registration = $this->registration_projection( $configuration );
		$revision = $registration['active_revision'];
		if ( null === $revision ) {
			return null;
		}
		if ( ! is_string( $revision ) || ! $this->valid_revision( $revision ) ) {
			return $this->unavailable_error();
		}
		$snapshot = $this->snapshot_store->read( $revision );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		if ( ! is_array( $snapshot ) || ( $snapshot['revision'] ?? null ) !== $revision || ! is_array( $snapshot['composition'] ?? null ) ) {
			return $this->unavailable_error();
		}
		return [ 'revision' => $revision, 'composition' => $snapshot['composition'] ];
	}

	private function compile_outcome( array $composition, array $catalogue ): array {
		try {
			$stored = $this->configuration_store->read();
			$data = $stored['configuration']['registration']['integrations'] ?? null;
			if ( is_array( $data ) ) {
				$valid = IARF_Registration_Integration_Configuration::validate_catalogue( $data, $catalogue, $this->prospective_member_types );
				if ( is_wp_error( $valid ) ) return [ 'ok' => false, 'errors' => $valid->get_error_data()['errors'] ?? [] ];
			}
			$result = $this->compiler->compile( $composition, $catalogue, $this->integration_registry_value(), $this->prospective_member_types );
		} catch ( Throwable $error ) {
			return [ 'ok' => false, 'errors' => [] ];
		}
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$errors = is_array( $data ) && is_array( $data['errors'] ?? null ) ? $this->safe_compiler_errors( $data['errors'] ) : [];
			return [ 'ok' => false, 'errors' => $errors ];
		}
		return [ 'ok' => true, 'revision' => (string) ( $result['revision'] ?? '' ), 'errors' => [] ];
	}

	private function candidate_catalogue( array $current, string $field_key, array $candidate_field, array $candidate_configuration ): array {
		$catalogue = $current;
		$catalogue['fields'][ $field_key ] = $candidate_field;
		$canonical = $this->canonical_json( [
			'field_key' => $field_key,
			'field' => $candidate_field,
			'configuration' => $candidate_configuration,
			'current_catalogue_revision' => $current['catalogue_revision'],
			'current_native_signature' => $current['native_signature'],
		] );
		$synthetic = hash( 'sha256', (string) $canonical );
		$catalogue['native_signature'] = hash( 'sha256', $current['native_signature'] . $synthetic );
		$catalogue['catalogue_revision'] = hash( 'sha256', $current['catalogue_revision'] . $synthetic );
		return $catalogue;
	}

	private function candidate_catalogue_field( array $field, ?array $definition, array $policy, array $original_choices, ?string $semantic_role = null ): array|WP_Error {
		$candidate = $field;
		if ( null !== $definition ) {
			$candidate['name'] = $definition['name'];
			$candidate['description'] = $definition['description'];
			$candidate['native_required'] = $definition['native_required'];
			$candidate['order'] = $definition['order'];
			$candidate['visibility'] = $definition['visibility'];
			$candidate['member_types'] = $definition['member_types'];
			$candidate['choices'] = [];
			$defaults = array_column( $original_choices, 'default', 'id' );
			foreach ( $definition['choices'] as $choice ) {
				// The writable request excludes defaults; retain them from Native IDs.
				$default = 0 === $choice['id'] ? false : ( $defaults[ $choice['id'] ] ?? null );
				if ( ! is_bool( $default ) ) return $this->unavailable_error();
				$candidate['choices'][] = [
					'id' => $choice['id'],
					'value' => $choice['value'],
					'label' => $choice['value'],
					'order' => $choice['order'],
					'is_default' => $default,
				];
			}
		}
		$candidate['policy'] = $policy;
		$candidate['semantic_role'] = $semantic_role;
		return $this->catalogue->project_field( $candidate, $policy );
	}

	private function project_created_field( array $definition, array $catalogue, array $policy, ?string $semantic_role = null ): array|WP_Error {
		$group_id = $definition['group_id'] ?? null;
		$groups = $this->native_commands->list_groups();
		if ( is_wp_error( $groups ) ) {
			return $groups;
		}
		if ( ! is_array( $groups ) ) {
			return $this->unavailable_error();
		}
		$group = null;
		foreach ( $groups as $candidate_group ) {
			if ( is_array( $candidate_group ) && ( $candidate_group['id'] ?? null ) === $group_id ) {
				$group = $candidate_group;
				break;
			}
		}
		if ( null === $group || ! is_int( $group_id ) || ! is_string( $definition['native_type'] ?? null ) ) {
			return $this->invalid_error();
		}
		$kind_map = [
			'textbox' => 'text', 'textarea' => 'textarea', 'telephone' => 'phone',
			'url' => 'url', 'number' => 'number', 'datebox' => 'date',
			'selectbox' => 'single_choice', 'radio' => 'single_choice',
			'multiselectbox' => 'multi_choice', 'checkbox' => 'multi_choice',
		];
		$kind = $kind_map[ $definition['native_type'] ] ?? null;
		$supports_options = in_array( $definition['native_type'], [ 'selectbox', 'radio', 'multiselectbox', 'checkbox' ], true );
		$choices = [];
		foreach ( $definition['choices'] as $index => $choice ) {
			$choices[] = [
				'id' => 0,
				'value' => $choice['value'],
				'label' => $choice['value'],
				'order' => $index + 1,
				'is_default' => false,
			];
		}
		$field = [
			'source' => [ 'provider' => 'buddypress', 'field_id' => 1 ],
			'name' => $definition['name'],
			'description' => $definition['description'],
			'group' => $group,
			'order' => $definition['order'],
			'native_type' => $definition['native_type'],
			'kind' => $kind,
			'native_required' => false,
			'supports_required' => true,
			'supports_options' => $supports_options,
			'choices' => $choices,
			'visibility' => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ],
			'member_types' => [],
			'wp_user_key' => null,
			'field_key' => 'custom.preview',
			'semantic_role' => $semantic_role,
			'policy' => $policy,
		];
		return $this->catalogue->project_field( $field, $policy );
	}

	private function update_summary( array $original, ?array $prepared, array $old_policy, array $new_policy, array $active_items, bool $registration_enabled, bool $incompatible, bool $first_binding ): array {
		$old_definition = $original;
		$new_definition = null === $prepared ? $original : array_replace( $original, $prepared );
		$definition_changed = null !== $prepared && ! $this->definition_matches_update( $original, $prepared );
		$policy_changed = ! $this->policy_effectively_same( $old_policy, $new_policy );
		$settings_changed = $first_binding || $definition_changed || $policy_changed;
		$summary = [];
		if ( $settings_changed ) {
			if ( $old_definition['name'] !== $new_definition['name'] ) $summary[] = self::SUMMARY_NAME;
			if ( $old_definition['description'] !== $new_definition['description'] ) $summary[] = self::SUMMARY_DESCRIPTION;
			if ( $old_definition['order'] !== $new_definition['order'] ) $summary[] = self::SUMMARY_FIELD_ORDER;
			if ( $old_definition['native_required'] !== $new_definition['native_required'] ) $summary[] = self::SUMMARY_REQUIRED;
			if ( ! $this->same_value( $old_definition['visibility'], $new_definition['visibility'] ) ) {
				$summary[] = self::SUMMARY_VISIBILITY;
				if ( 'allowed' === $new_definition['visibility']['allow_custom_visibility'] ) {
					$own = IARF_Profile_Visibility::stored_choices( (int) $old_definition['id'], (string) $new_definition['visibility']['default_visibility'] );
					if ( null === $own ) $summary[] = self::SUMMARY_OWN_LEVEL_UNKNOWN;
					elseif ( 1 === $own ) $summary[] = self::SUMMARY_OWN_LEVEL_ONE;
					elseif ( $own > 1 ) $summary[] = sprintf( self::SUMMARY_OWN_LEVEL_MANY, $own );
				}
			}
			if ( ! $this->same_value( $old_definition['member_types'], $new_definition['member_types'] ) ) $summary[] = self::SUMMARY_RESTRICTIONS;
			if ( ! $this->same_native_choices( $old_definition['choices'], $new_definition['choices'] ) ) $summary[] = self::SUMMARY_CHOICES;
			if ( ! $this->same_choice_set( $old_policy['retired_choices'] ?? [], $new_policy['retired_choices'] ?? [] ) ) $summary[] = self::SUMMARY_RETIREMENT;
			if ( ! $this->same_value( $old_policy['edit_contexts'] ?? [], $new_policy['edit_contexts'] ?? [] ) ) $summary[] = self::SUMMARY_CONTEXTS;
			if ( ( $old_policy['archived'] ?? false ) !== ( $new_policy['archived'] ?? false ) ) $summary[] = true === $new_policy['archived'] ? self::SUMMARY_ARCHIVE_ON : self::SUMMARY_ARCHIVE_OFF;
			if ( ( $old_policy['enabled'] ?? true ) !== ( $new_policy['enabled'] ?? true ) ) $summary[] = false === $new_policy['enabled'] ? self::SUMMARY_ENABLED_OFF : self::SUMMARY_ENABLED_ON;
			if ( ! $this->same_value( $old_policy['validation'] ?? [], $new_policy['validation'] ?? [] ) ) $summary[] = self::SUMMARY_VALIDATION;
			if ( [] !== $active_items ) $summary[] = self::SUMMARY_ACTIVE_FORM;
			if ( ! $registration_enabled && $incompatible ) $summary[] = self::SUMMARY_CLOSED_INCOMPATIBLE;
			if ( $first_binding ) $summary[] = self::SUMMARY_BINDING;
		}
		if ( [] === $summary ) $summary[] = self::SUMMARY_NOOP;
		return array_slice( array_values( array_unique( $summary ) ), 0, 17 );
	}

	private function affected_active_items( array $composition, string $field_key ): array {
		$items = [];
		foreach ( $composition['sections'] ?? [] as $section ) {
			foreach ( $section['items'] ?? [] as $item ) {
				if ( is_array( $item ) && is_string( $item['id'] ?? null ) ) {
					$items[ $item['id'] ] = $item;
				}
			}
		}
		$affected = [];
		$definitions = $this->integration_registry_value()['controls'] ?? [];
		foreach ( $items as $id => $item ) {
			$definition = $definitions[ $item['control_key'] ?? '' ] ?? [];
			if ( ( 'profile' === ( $item['kind'] ?? null ) && $field_key === ( $item['field_key'] ?? null ) )
				|| ( 'control' === ( $item['kind'] ?? null ) && ( $field_key === ( $definition['choice_source']['field_key'] ?? null ) || in_array( $field_key, $definition['profile_outputs'] ?? [], true ) ) ) ) {
				$affected[ $id ] = true;
			}
		}
		$changed = true;
		while ( $changed ) {
			$changed = false;
			foreach ( $items as $id => $item ) {
				if ( isset( $affected[ $id ] ) ) continue;
				foreach ( [ $item['when'] ?? null, $item['required_when'] ?? null, $item['selection']['exclude_when'] ?? null ] as $expression ) {
					if ( $this->expression_references_any( $expression, $affected ) ) {
						$affected[ $id ] = true;
						$changed = true;
						break;
					}
				}
			}
		}
		$output = [];
		foreach ( $items as $id => $_item ) {
			if ( isset( $affected[ $id ] ) ) $output[] = $id;
		}
		return $output;
	}

	private function expression_references_any( $expression, array $ids ): bool {
		if ( ! is_array( $expression ) ) return false;
		if ( is_string( $expression['item_id'] ?? null ) && isset( $ids[ $expression['item_id'] ] ) ) return true;
		foreach ( $expression as $child ) {
			if ( $this->expression_references_any( $child, $ids ) ) return true;
		}
		return false;
	}

	private function candidate_configuration( array $configuration, string $field_key, int $field_id, array $policy, bool $add_binding, ?string $semantic_role = null ): array {
		$candidate = $configuration;
		if ( [] !== array_intersect( [ 'choice_source', 'choice_labels', 'presentation' ], array_keys( $policy ) ) ) {
			$candidate['schema_version'] = max( $candidate['schema_version'], 2 );
		}
		if ( $add_binding ) {
			$candidate['bindings'][ $field_key ] = [
				'provider' => 'buddypress',
				'field_id' => $field_id,
				'semantic_role' => $semantic_role,
			];
		} elseif ( array_key_exists( $field_key, $candidate['bindings'] ) && is_array( $candidate['bindings'][ $field_key ] ) ) {
			$candidate['bindings'][ $field_key ]['semantic_role'] = $semantic_role;
		}
		$candidate['policies'][ $field_key ] = $policy;
		return $candidate;
	}

	private function temporary_key( string $purpose, int $field_id, array $bindings ): string {
		$base = 'custom.preview-' . $purpose . ( $field_id > 0 ? '-' . $field_id : '' );
		$key = $base;
		$suffix = 0;
		while ( array_key_exists( $key, $bindings ) ) {
			++$suffix;
			$key = $base . '-' . $suffix;
		}
		return $key;
	}

	private function unused_field_id( array $configuration ): int {
		$used = [];
		foreach ( $configuration['bindings'] ?? [] as $binding ) {
			if ( is_array( $binding ) && is_int( $binding['field_id'] ?? null ) ) $used[ $binding['field_id'] ] = true;
		}
		$id = PHP_INT_MAX;
		while ( isset( $used[ $id ] ) && $id > 1 ) --$id;
		return $id;
	}

	private function stable_effect_key( $claim ): ?string {
		if ( ! is_object( $claim ) || ! method_exists( $claim, 'effect_key' ) ) return null;
		try {
			$effect = $claim->effect_key( 'profile-field' );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_string( $effect ) ) return null;
		$parts = explode( '-', $effect );
		$suffix = end( $parts );
		if ( ! preg_match( '/\A[a-f0-9]{48}\z/D', $suffix ) ) return null;
		return 'custom.' . $suffix;
	}

	private function definition_matches_update( array $original, array $prepared ): bool {
		foreach ( [ 'name', 'description', 'native_required', 'order', 'visibility', 'member_types', 'choices' ] as $key ) {
			if ( ! array_key_exists( $key, $prepared ) || ! $this->same_value( $original[ $key ] ?? null, $prepared[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	private function updated_definition_matches( array $original, array $updated, array $prepared ): bool {
		if ( ( $updated['id'] ?? null ) !== ( $original['id'] ?? null ) || ( $updated['group_id'] ?? null ) !== ( $original['group_id'] ?? null ) || ( $updated['native_type'] ?? null ) !== ( $original['native_type'] ?? null ) ) {
			return false;
		}
		foreach ( [ 'name', 'description', 'native_required', 'order', 'visibility', 'member_types' ] as $key ) {
			if ( ! $this->same_value( $updated[ $key ] ?? null, $prepared[ $key ] ?? null ) ) return false;
		}
		$original_choices = $original['choices'] ?? null;
		$prepared_choices = $prepared['choices'] ?? null;
		$updated_choices = $updated['choices'] ?? null;
		if ( ! is_array( $original_choices ) || ! is_array( $prepared_choices ) || ! is_array( $updated_choices ) || count( $updated_choices ) !== count( $prepared_choices ) || count( $updated_choices ) < count( $original_choices ) ) return false;
		$original_by_value = [];
		foreach ( $original_choices as $choice ) {
			if ( ! is_array( $choice ) || ! is_string( $choice['value'] ?? null ) || ! is_int( $choice['id'] ?? null ) || ! is_bool( $choice['default'] ?? null ) ) return false;
			$key = 'v:' . $choice['value'];
			if ( array_key_exists( $key, $original_by_value ) ) return false;
			$original_by_value[ $key ] = $choice;
		}
		$updated_by_value = [];
		$updated_ids = [];
		foreach ( $updated_choices as $choice ) {
			if ( ! is_array( $choice ) || ! is_string( $choice['value'] ?? null ) || ! is_int( $choice['id'] ?? null ) || $choice['id'] <= 0 || ! is_int( $choice['order'] ?? null ) || ! is_bool( $choice['default'] ?? null ) ) return false;
			$key = 'v:' . $choice['value'];
			if ( array_key_exists( $key, $updated_by_value ) || isset( $updated_ids[ $choice['id'] ] ) ) return false;
			$updated_by_value[ $key ] = $choice;
			$updated_ids[ $choice['id'] ] = true;
		}
		foreach ( $prepared_choices as $choice ) {
			if ( ! is_array( $choice ) || ! is_string( $choice['value'] ?? null ) || ! is_int( $choice['order'] ?? null ) ) return false;
			$key = 'v:' . $choice['value'];
			$actual = $updated_by_value[ $key ] ?? null;
			if ( ! is_array( $actual ) || $actual['order'] !== $choice['order'] ) return false;
			$existing = $original_by_value[ $key ] ?? null;
			if ( is_array( $existing ) ) {
				if ( $actual['id'] !== $existing['id'] || $actual['default'] !== $existing['default'] ) return false;
			} elseif ( true === $actual['default'] ) {
				return false;
			}
		}
		foreach ( $original_by_value as $key => $_choice ) {
			if ( ! array_key_exists( $key, $updated_by_value ) ) return false;
		}
		return true;
	}

	private function created_definition_matches( array $actual, array $prepared ): bool {
		$expected_visibility = [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ];
		if ( ( $actual['group_id'] ?? null ) !== $prepared['group_id'] || ( $actual['native_type'] ?? null ) !== $prepared['native_type'] || ( $actual['name'] ?? null ) !== $prepared['name'] || ( $actual['description'] ?? null ) !== $prepared['description'] || ( $actual['native_required'] ?? null ) !== false || ( $actual['order'] ?? null ) !== $prepared['order'] || ! $this->same_value( $actual['visibility'] ?? null, $expected_visibility ) || [] !== ( $actual['member_types'] ?? null ) ) return false;
		$choices = $actual['choices'] ?? null;
		$prepared_choices = $prepared['choices'] ?? null;
		if ( ! is_array( $choices ) || ! is_array( $prepared_choices ) || count( $choices ) !== count( $prepared_choices ) ) return false;
		$actual_by_value = [];
		$actual_ids = [];
		foreach ( $choices as $choice ) {
			if ( ! is_array( $choice ) || ! is_int( $choice['id'] ?? null ) || $choice['id'] <= 0 || ! is_string( $choice['value'] ?? null ) || ! is_int( $choice['order'] ?? null ) || ! is_bool( $choice['default'] ?? null ) ) return false;
			$key = 'v:' . $choice['value'];
			if ( array_key_exists( $key, $actual_by_value ) || isset( $actual_ids[ $choice['id'] ] ) ) return false;
			$actual_by_value[ $key ] = $choice;
			$actual_ids[ $choice['id'] ] = true;
		}
		foreach ( $prepared_choices as $index => $choice ) {
			if ( ! is_array( $choice ) || ! is_string( $choice['value'] ?? null ) ) return false;
			$actual_choice = $actual_by_value[ 'v:' . $choice['value'] ] ?? null;
			if ( ! is_array( $actual_choice ) || $actual_choice['order'] !== $index + 1 || true === $actual_choice['default'] ) return false;
		}
		return true;
	}

	private function same_native_choices( $left, $right ): bool {
		if ( ! is_array( $left ) || ! is_array( $right ) || count( $left ) !== count( $right ) ) return false;
		foreach ( $left as $index => $choice ) {
			$other = $right[ $index ] ?? null;
			if ( ! is_array( $other ) || ( $choice['id'] ?? null ) !== ( $other['id'] ?? null ) || ( $choice['value'] ?? null ) !== ( $other['value'] ?? null ) || ( $choice['order'] ?? null ) !== ( $other['order'] ?? null ) || ( $choice['default'] ?? null ) !== ( $other['default'] ?? null ) ) return false;
		}
		return true;
	}

	private function same_choice_set( $left, $right ): bool {
		if ( ! is_array( $left ) || ! is_array( $right ) ) return false;
		sort( $left, SORT_STRING );
		sort( $right, SORT_STRING );
		return $this->same_value( $left, $right );
	}

	private function policy_effectively_same( array $left, array $right ): bool {
		if ( ! $this->same_choice_set( $left['retired_choices'] ?? [], $right['retired_choices'] ?? [] ) ) return false;
		unset( $left['retired_choices'], $right['retired_choices'] );
		return $this->same_value( $left, $right );
	}

	/** Whether Google sign-in requires the field. Settings that cannot be read are an error, so the change is refused rather than allowed. */
	private function google_requires_field( string $field_key ): bool|WP_Error {
		$settings = get_option( IARF_Google_Identity_Configuration::OPTION, IARF_Google_Identity_Configuration::defaults() );
		if ( is_string( $settings ) && strlen( $settings ) <= 32768 ) { $settings = json_decode( $settings, true ); }
		if ( ! is_array( $settings ) || ! IARF_Google_Identity_Configuration::valid_settings( $settings ) ) {
			return $this->unavailable_error();
		}
		return in_array( $field_key, $settings['required_fields'], true );
	}

	private function open_to_members( array $policy ): bool {
		return true === ( $policy['enabled'] ?? false ) && true !== ( $policy['archived'] ?? false ) && in_array( 'profile', $policy['edit_contexts'] ?? [], true );
	}

	private function protected_required_root( array $definition ): bool {
		return false === ( $definition['can_delete'] ?? true ) && true === ( $definition['native_required'] ?? false );
	}

	private function definition_choice_ids( array $definition ): array {
		$ids = [];
		foreach ( $definition['choices'] ?? [] as $choice ) {
			if ( is_array( $choice ) && is_int( $choice['id'] ?? null ) && $choice['id'] > 0 ) $ids[] = $choice['id'];
		}
		return $ids;
	}

	private function catalogue_field_id( array $field ): ?int {
		$id = $field['source']['field_id'] ?? null;
		return is_int( $id ) && $id > 0 && 'buddypress' === ( $field['source']['provider'] ?? null ) ? $id : null;
	}

	private function catalogue_group_id( array $field ): ?int {
		$id = $field['group']['id'] ?? null;
		return is_int( $id ) && $id > 0 ? $id : null;
	}

	private function is_unbound_key( string $key ): bool {
		return (bool) preg_match( '/\Abuddypress\.[1-9][0-9]*\z/D', $key );
	}

	private function valid_create_input( array $input ): bool {
		$keys = [ 'definition', 'policy' ];
		if ( array_key_exists( 'semantic_role', $input ) ) $keys[] = 'semantic_role';
		return $this->exact_keys( $input, $keys )
			&& IARF_Profile_Semantic_Roles::valid_value( $input['semantic_role'] ?? null )
			&& is_array( $input['definition'] )
			&& is_array( $input['policy'] )
			&& $this->valid_policy_shape( $input['policy'] );
	}

	private function valid_patch( array $patch ): bool {
		$keys = [ 'definition', 'policy' ];
		if ( array_key_exists( 'semantic_role', $patch ) ) $keys[] = 'semantic_role';
		return $this->exact_keys( $patch, $keys )
			&& IARF_Profile_Semantic_Roles::valid_value( $patch['semantic_role'] ?? null )
			&& ( null === $patch['definition'] || is_array( $patch['definition'] ) )
			&& is_array( $patch['policy'] )
			&& $this->valid_policy_shape( $patch['policy'] );
	}

	private function valid_policy_shape( array $policy ): bool {
		$allowed_keys = [ 'enabled', 'archived', 'edit_contexts', 'validation', 'retired_choices', 'choice_source', 'choice_labels', 'presentation' ];
		foreach ( array_keys( $policy ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed_keys, true ) ) {
				return false;
			}
		}
		return $this->has_keys( $policy, [ 'enabled', 'archived', 'edit_contexts', 'validation', 'retired_choices' ] )
			&& is_bool( $policy['enabled'] )
			&& is_bool( $policy['archived'] )
			&& is_array( $policy['edit_contexts'] )
			&& is_array( $policy['validation'] )
			&& is_array( $policy['retired_choices'] )
			&& [] === ( new IARF_Profile_Choice_Policy() )->validate( $policy, 2 );
	}

	private function normalize_policy_envelope( array $policy, array $existing_policy ): array|WP_Error {
		$normalized = ( new IARF_Profile_Choice_Policy() )->normalize( $policy, 2, $existing_policy );
		if ( is_wp_error( $normalized ) ) {
			return $this->invalid_error();
		}
		return $normalized;
	}

	private function has_keys( array $value, array $keys ): bool {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		return true;
	}

	private function valid_field_reference( string $key ): bool {
		return strlen( $key ) >= 2 && strlen( $key ) <= 128 && 1 === preg_match( '/\A[a-z][a-z0-9_.-]*\z/D', $key );
	}

	private function valid_idempotency_key( string $key ): bool {
		return strlen( $key ) >= 16 && strlen( $key ) <= 128 && 1 === preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/D', $key );
	}

	private function valid_revision( $revision ): bool {
		return is_string( $revision ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $revision );
	}

	private function exact_keys( array $value, array $keys ): bool {
		$actual = array_keys( $value );
		$expected = $keys;
		sort( $actual, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $actual === $expected;
	}

	private function same_value( $left, $right ): bool {
		return $this->canonical_json( $left ) === $this->canonical_json( $right );
	}

	private function canonical_json( $value ): ?string {
		$canonical = $this->canonicalize( $value );
		if ( null === $canonical ) return null;
		return json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	}

	private function canonicalize( $value ) {
		if ( is_array( $value ) ) {
			if ( array_is_list( $value ) ) {
				$out = [];
				foreach ( $value as $child ) {
					$canonical = $this->canonicalize( $child );
					if ( null === $canonical && null !== $child ) return null;
					$out[] = $canonical;
				}
				return $out;
			}
			$keys = array_keys( $value );
			sort( $keys, SORT_STRING );
			$out = new stdClass();
			foreach ( $keys as $key ) {
				$canonical = $this->canonicalize( $value[ $key ] );
				if ( null === $canonical && null !== $value[ $key ] ) return null;
				$out->{(string) $key} = $canonical;
			}
			return $out;
		}
		if ( null === $value || is_string( $value ) || is_bool( $value ) || is_int( $value ) || is_float( $value ) && is_finite( $value ) ) return $value;
		return null;
	}

	private function impact_hash( array $data ): ?string {
		$json = $this->canonical_json( $data );
		return is_string( $json ) ? hash( 'sha256', $json ) : null;
	}

	private function safe_compiler_errors( array $errors ): array {
		$out = [];
		foreach ( $errors as $key => $message ) {
			if ( is_string( $key ) && is_string( $message ) && '' !== $message ) $out[ $key ] = $message;
		}
		return $out;
	}

	private function integration_registry(): array|WP_Error {
		$registry = $this->integration_registry_value();
		if ( ! $this->exact_keys( $registry, [ 'choice_sources', 'controls', 'consents' ] ) ) return $this->unavailable_error();
		foreach ( $registry as $map ) {
			if ( ! is_array( $map ) ) return $this->unavailable_error();
		}
		foreach ( $registry['controls'] as &$definition ) {
			if ( is_array( $definition ) ) unset( $definition['input_controls'], $definition['value_controls'] );
		}
		unset( $definition );
		return $registry;
	}

	private function integration_registry_value(): array {
		$base = [] === $this->registry ? [ 'choice_sources' => [], 'controls' => [], 'consents' => [] ] : $this->registry;
		$current = $this->configuration_store->read();
		$data = $current['configuration']['registration']['integrations'] ?? null;
		if ( ! is_array( $data ) ) return IARF_Registration_Integration_Configuration::runtime_registry( $base );
		$registry = IARF_Registration_Integration_Configuration::registry( $base, $data );
		return is_wp_error( $registry ) ? [ 'invalid' => [] ] : $registry;
	}

	private function visibility_registry(): array|WP_Error {
		if ( ! function_exists( 'bp_xprofile_get_visibility_levels' ) ) return $this->unavailable_error();
		try {
			$levels = bp_xprofile_get_visibility_levels();
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
		if ( ! is_array( $levels ) ) return $this->unavailable_error();
		$output = [];
		foreach ( $levels as $key => $level ) {
			if ( ! is_string( $key ) || '' === $key || ! is_array( $level ) || ! is_string( $level['id'] ?? null ) || '' === $level['id'] || $key !== $level['id'] || ! is_string( $level['label'] ?? null ) || '' === $level['label'] ) return $this->unavailable_error();
			$output[] = [ 'id' => $level['id'], 'label' => $level['label'] ];
		}
		return $output;
	}

	private function member_type_registry(): array|WP_Error {
		if ( ! function_exists( 'bp_get_member_types' ) ) return $this->unavailable_error();
		try {
			$types = bp_get_member_types( [], 'objects' );
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
		if ( ! is_array( $types ) ) return $this->unavailable_error();
		$output = [];
		foreach ( $types as $key => $type ) {
			if ( ! is_string( $key ) || '' === $key || ! is_object( $type ) || ! is_string( $type->name ?? null ) || '' === $type->name || $key !== $type->name ) return $this->unavailable_error();
			$name = $type->name;
			$labels = $type->labels ?? null;
			$singular_name = is_array( $labels ) ? ( $labels['singular_name'] ?? null ) : ( is_object( $labels ) ? ( $labels->singular_name ?? null ) : null );
			$label = is_string( $singular_name ) && '' !== $singular_name ? $singular_name : $name;
			$output[] = [ 'id' => $key, 'label' => $label ];
		}
		return $output;
	}

	private function tables_are_transactional( object $database, array $tables ): bool {
		if ( count( $tables ) !== self::MAX_TABLES || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'get_var' ) ) return false;
		foreach ( $tables as $table ) {
			$database->last_error = '';
			try {
				$prepared = $database->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1', $table );
				$engine = is_string( $prepared ) ? $database->get_var( $prepared ) : null;
			} catch ( Throwable $error ) {
				return false;
			}
			if ( $this->has_database_error( $database ) || ! is_string( $engine ) || 'InnoDB' !== $engine ) return false;
		}
		return true;
	}

	private function definition_tables( object $database ): array|WP_Error {
		$bp = $GLOBALS['bp'] ?? null;
		if ( function_exists( 'buddypress' ) ) {
			try { $candidate = buddypress(); if ( is_object( $candidate ) ) $bp = $candidate; } catch ( Throwable $error ) { return $this->unavailable_error(); }
		}
		$profile = is_object( $bp ) ? ( $bp->profile ?? null ) : null;
		$groups = is_object( $profile ) ? ( $profile->table_name_groups ?? null ) : null;
		$fields = is_object( $profile ) ? ( $profile->table_name_fields ?? null ) : null;
		$meta = is_object( $profile ) ? ( $profile->table_name_meta ?? null ) : null;
		$options = $database->options ?? null;
		$prefix = $database->prefix ?? null;
		$ledger = is_string( $prefix ) ? $prefix . 'iarf_request_idempotency' : null;
		if ( class_exists( 'IARF_Request_Idempotency_Store' ) ) {
			try { $ledger = IARF_Request_Idempotency_Store::table(); } catch ( Throwable $error ) { return $this->unavailable_error(); }
		}
		$tables = [ $groups, $fields, $meta, $options, $ledger ];
		foreach ( $tables as $table ) {
			if ( ! is_string( $table ) || ! preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) return $this->unavailable_error();
		}
		return $tables;
	}

	private function lock_definitions( object $database, array $tables, int $group_id, ?int $field_id ): bool {
		[ $groups, $fields, $meta, $options ] = $tables;
		$group = $this->prepared_row( $database, 'SELECT id FROM %i WHERE id = %d FOR UPDATE', [ $groups, $group_id ] );
		if ( is_wp_error( $group ) || null === $group || ! property_exists( $group, 'id' ) || $this->strict_int( $group->id ) !== $group_id ) return false;
		$ids = [];
		if ( null !== $field_id ) {
			$database->last_error = '';
			try {
				$query = $database->prepare( 'SELECT id, group_id, parent_id FROM %i WHERE id = %d OR parent_id = %d ORDER BY id ASC FOR UPDATE', $fields, $field_id, $field_id );
				$rows = is_string( $query ) ? $database->get_results( $query ) : false;
			} catch ( Throwable $error ) {
				return false;
			}
			if ( ! is_array( $rows ) || $this->has_database_error( $database ) ) return false;
			$root = false;
			foreach ( $rows as $row ) {
				if ( ! is_object( $row ) || null === $this->strict_int( $row->id ?? null ) || null === $this->strict_int( $row->group_id ?? null ) || null === $this->strict_int( $row->parent_id ?? null ) ) return false;
				$id = $this->strict_int( $row->id );
				$row_group_id = $this->strict_int( $row->group_id );
				$parent = $this->strict_int( $row->parent_id );
				if ( $id === $field_id && 0 === $parent && $group_id === $row_group_id ) {
					$root = true;
				} elseif ( $field_id !== $parent || $group_id !== $row_group_id ) {
					return false;
				}
				$ids[] = $id;
			}
			if ( ! $root || count( $ids ) > 1001 ) return false;
			sort( $ids, SORT_NUMERIC );
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$args = array_merge( [ $meta, 'field' ], $ids );
			$database->last_error = '';
			try {
				$query = $database->prepare( "SELECT id, object_id FROM %i WHERE object_type = %s AND object_id IN ({$placeholders}) ORDER BY object_id ASC, id ASC FOR UPDATE", ...$args );
				$rows = is_string( $query ) ? $database->get_results( $query ) : false;
			} catch ( Throwable $error ) {
				return false;
			}
			if ( ! is_array( $rows ) || $this->has_database_error( $database ) ) return false;
			foreach ( $rows as $row ) {
				if ( ! is_object( $row ) || null === $this->strict_int( $row->id ?? null ) || ! in_array( $this->strict_int( $row->object_id ?? null ), $ids, true ) ) return false;
			}
		}
		$option = $this->prepared_row( $database, 'SELECT option_name FROM %i WHERE option_name = %s LIMIT 1 FOR UPDATE', [ $options, IARF_Profile_Configuration_Store::OPTION ] );
		return ! is_wp_error( $option ) && ( null === $option || IARF_Profile_Configuration_Store::OPTION === ( $option->option_name ?? null ) );
	}

	/** @return object|null|WP_Error */
	private function prepared_row( object $database, string $sql, array $args ) {
		$database->last_error = '';
		try {
			$query = $database->prepare( $sql, ...$args );
			$row = is_string( $query ) ? $database->get_row( $query ) : false;
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
		if ( false === $row || $this->has_database_error( $database ) || ( null !== $row && ! is_object( $row ) ) ) return $this->unavailable_error();
		return $row;
	}

	/** @phpstan-impure */
	private function has_database_error( object $database ): bool {
		$error = $database->last_error ?? null;
		return ! is_string( $error ) || '' !== $error;
	}

	private function rollback_failure( $transaction, bool &$owned, $error, bool $effects_attempted, array $affected_ids ): WP_Error {
		if ( ! $owned || ! is_object( $transaction ) ) return $this->uncertain_error();
		if ( true !== $transaction->transaction_state() ) {
			$owned = false;
			$this->invalidate_native_caches( $affected_ids );
			$this->invalidate_configuration_cache();
			return $this->uncertain_error();
		}
		[ $ok, $state ] = $transaction->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
		$owned = false;
		$this->invalidate_native_caches( $affected_ids );
		$this->invalidate_configuration_cache();
		if ( ! $ok || false !== $state ) return $this->uncertain_error();
		if ( ! $effects_attempted && is_wp_error( $error ) ) return $error;
		return $this->unavailable_error();
	}

	private function commit_owned_transaction( $transaction, bool &$owned ): true|WP_Error {
		[ $ok, $state ] = $transaction->run_control_and_observe( 'COMMIT AND NO CHAIN NO RELEASE' );
		if ( $ok && false === $state ) {
			$owned = false;
			return true;
		}
		if ( true === $state ) {
			[ $rollback_ok, $rollback_state ] = $transaction->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
			$owned = false;
			return $rollback_ok && false === $rollback_state ? $this->unavailable_error() : $this->uncertain_error();
		}
		$owned = false;
		return $this->uncertain_error();
	}

	private function invalidate_native_caches( array $ids ): void {
		try {
			$this->native_commands->invalidate_definitions( $ids );
		} catch ( Throwable $error ) {
		}
	}

	private function invalidate_configuration_cache(): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) return;
		foreach ( [ [ IARF_Profile_Configuration_Store::OPTION, 'options' ], [ 'alloptions', 'options' ], [ 'notoptions', 'options' ] ] as [ $key, $group ] ) {
			try { wp_cache_delete( $key, $group ); } catch ( Throwable $error ) {}
		}
	}

	private function database(): ?object {
		$database = $this->database;
		if ( null === $database ) $database = $GLOBALS['wpdb'] ?? null;
		if ( ! is_object( $database ) || ! isset( $database->options ) ) return null;
		foreach ( [ 'prepare', 'query', 'get_var', 'get_row', 'get_results', 'suppress_errors' ] as $method ) {
			if ( ! method_exists( $database, $method ) ) return null;
		}
		return $database;
	}

	private function strict_int( $value ): ?int {
		if ( is_int( $value ) ) return $value;
		if ( ! is_string( $value ) || ! preg_match( '/\A-?[0-9]+\z/D', $value ) ) return null;
		$parsed = filter_var( $value, FILTER_VALIDATE_INT );
		return false === $parsed ? null : $parsed;
	}

	private function invalid_error(): WP_Error {
		return new WP_Error( 'profile_management_invalid', 'Profile field settings are invalid.', [ 'status' => 400 ] );
	}

	private function not_found_error(): WP_Error {
		return new WP_Error( 'profile_management_not_found', 'This profile field is unavailable.', [ 'status' => 404 ] );
	}

	private function conflict_error(): WP_Error {
		return new WP_Error( 'profile_management_conflict', 'Profile configuration changed. Reload it before saving.', [ 'status' => 409 ] );
	}

	private function confirmation_error(): WP_Error {
		return new WP_Error( 'profile_management_confirmation_required', 'Review the current impact before saving this field.', [ 'status' => 409 ] );
	}

	private function registration_incompatible_error(): WP_Error {
		return new WP_Error( 'profile_registration_incompatible', 'This change would make the published registration form unavailable. Close registration before changing these settings.', [ 'status' => 400 ] );
	}

	private function unavailable_error(): WP_Error {
		return new WP_Error( 'profile_management_unavailable', 'Profile field management is temporarily unavailable.', [ 'status' => 503 ] );
	}

	private function uncertain_error(): WP_Error {
		return new WP_Error( 'profile_management_uncertain', 'The saved field settings could not be verified. Reload the configuration before trying again.', [ 'status' => 503 ] );
	}
}
