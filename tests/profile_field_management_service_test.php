<?php
/**
 * Synthetic acceptance fixture for the inactive profile field coordinator.
 * Run with: php tests/profile_field_management_service_test.php
 */

define( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true );
require_once __DIR__ . '/profile_foundation_contract_test.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-field-management-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/identity/class-google-identity-configuration.php';
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! function_exists( 'bp_xprofile_get_visibility_levels' ) ) {
	function bp_xprofile_get_visibility_levels(): array {
		return $GLOBALS['field_management_visibility_levels'] ?? [
			'public' => [ 'id' => 'public', 'label' => 'Public' ],
			'adminsonly' => [ 'id' => 'adminsonly', 'label' => 'Administrators only' ],
		];
	}
}
if ( ! function_exists( 'bp_get_member_types' ) ) {
	function bp_get_member_types( $args = [], $output = 'names' ): array {
		$GLOBALS['field_management_member_type_calls'][] = [ $args, $output ];
		return $GLOBALS['field_management_member_types'] ?? [];
	}
}

function field_management_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, mixed $default = false ): mixed {
		return $GLOBALS['field_management_options'][ $name ] ?? $default;
	}
}

function field_management_test_google_required_field_stays_open(): void {
	$GLOBALS['field_management_options'] = [ IARF_Google_Identity_Configuration::OPTION => [ 'schema_version' => 1, 'enabled' => false, 'required_fields' => [ 'profile.name' ], 'apply_to_existing' => false ] ];
	$env = field_management_environment( false, false, true );
	[ $revision, $signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$archived = field_management_patch( $definition, $definition['name'], array_merge( $env['policy'], [ 'archived' => true ] ) );
	field_management_error( $env['service']->preview_update( $env['key'], $archived, $revision, $signature ), 'google_required_field', 409 );
	$restricted = field_management_patch( $definition, $definition['name'], array_merge( $env['policy'], [ 'edit_contexts' => [ 'admin' ] ] ) );
	field_management_error( $env['service']->preview_update( $env['key'], $restricted, $revision, $signature ), 'google_required_field', 409 );
	$GLOBALS['field_management_options'] = [ IARF_Google_Identity_Configuration::OPTION => '{not json' ];
	field_management_error( $env['service']->preview_update( $env['key'], $archived, $revision, $signature ), 'profile_management_unavailable', 503 );
	$renamed = field_management_patch( $definition, 'Your pronouns', $env['policy'] );
	field_management_assert( ! is_wp_error( $env['service']->preview_update( $env['key'], $renamed, $revision, $signature ) ), 'A name-only edit still previews when the Google settings cannot be read.' );
	$GLOBALS['field_management_options'] = [];
}

function field_management_error( $result, string $code, int $status ): WP_Error {
	field_management_assert( is_wp_error( $result ), 'Expected a WP_Error with code ' . $code . '.' );
	$data = $result->get_error_data();
	field_management_assert( $code === $result->get_error_code() && is_array( $data ) && $status === ( $data['status'] ?? null ), 'Expected error ' . $code . ' with status ' . $status . '.' );
	return $result;
}

function field_management_policy( array $overrides = [] ): array {
	return array_merge( profile_foundation_policy(), [ 'retired_choices' => [] ], $overrides );
}

function field_management_form( string $field_key = 'buddypress.42' ): array {
	return [
		'schema_version' => 1,
		'form_key' => 'main',
		'title' => 'Register',
		'description' => '',
		'sections' => [
			[
				'id' => 'main',
				'title' => 'Registration',
				'description' => '',
				'items' => array_merge(
					[ [ 'id' => 'profile-value', 'kind' => 'profile', 'field_key' => $field_key, 'required' => false ] ],
					profile_foundation_registration_composition()['sections'][0]['items']
				),
			],
		],
	];
}

final class FieldManagementConfigurationDouble {
	public array $configuration;
	public string $revision;
	public int $read_count = 0;
	public int $write_count = 0;
	public int $validate_count = 0;
	public bool $write_failure = false;

	public function __construct( array $configuration ) {
		$this->configuration = $configuration;
		$this->revision = $this->revision_for( $configuration );
	}

	public function read(): array {
		++$this->read_count;
		$json = json_encode( $this->configuration, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return [ 'ok' => true, 'exists' => true, 'raw' => $json, 'configuration' => $this->configuration, 'revision' => $this->revision, 'status' => 200 ];
	}

	public function validate( array $configuration ): array {
		++$this->validate_count;
		$keys = array_keys( $configuration );
		$expected = [ 'bindings', 'policies', 'registration', 'schema_version' ];
		if ( 3 === ( $configuration['schema_version'] ?? null ) && array_key_exists( 'directory', $configuration ) ) {
			$expected[] = 'directory';
		}
		sort( $keys, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $expected === $keys ? [] : [ 'invalid configuration shape' ];
	}

	public function write( array $snapshot, array $configuration ): array|WP_Error {
		if ( $this->write_failure ) {
			return new WP_Error( 'profile_configuration_conflict', 'Profile configuration changed.', [ 'status' => 409 ] );
		}
		if ( ! hash_equals( $this->revision, (string) ( $snapshot['revision'] ?? '' ) ) || [] !== $this->validate( $configuration ) ) {
			return new WP_Error( 'profile_configuration_conflict', 'Profile configuration changed.', [ 'status' => 409 ] );
		}
		++$this->write_count;
		$this->configuration = $configuration;
		$this->revision = $this->revision_for( $configuration );
		return [ 'ok' => true, 'snapshot' => $this->read() ];
	}

	public function transaction_snapshot(): array {
		return [ $this->configuration, $this->revision, $this->write_count ];
	}

	public function transaction_restore( array $snapshot ): void {
		[ $this->configuration, $this->revision, $this->write_count ] = $snapshot;
	}

	public function replace_configuration( array $configuration ): void {
		$this->configuration = $configuration;
		$this->revision = $this->revision_for( $configuration );
	}

	private function revision_for( array $configuration ): string {
		return hash( 'sha256', (string) json_encode( $configuration, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}

final class FieldManagementNativeDouble {
	public array $definitions;
	public int $detail_reads = 0;
	public int $create_calls = 0;
	public int $update_calls = 0;
	public array $invalidations = [];
	public bool $fail_update = false;
	public bool $fail_create = false;
	public ?WP_Error $prepare_update_error = null;
	private int $next_field_id = 43;
	private int $next_choice_id = 4301;

	public function __construct( array $definitions ) {
		$this->definitions = $definitions;
	}

	public function list_groups(): array {
		return [ [ 'id' => 7, 'name' => 'Members', 'order' => 1 ] ];
	}

	public function read_definition( int $field_id ): array|WP_Error {
		++$this->detail_reads;
		return $this->definitions[ $field_id ] ?? new WP_Error( 'profile_native_not_found', 'This profile field is unavailable.', [ 'status' => 404 ] );
	}

	public function prepare_create( array $definition ): array|WP_Error {
		$keys = array_keys( $definition );
		sort( $keys, SORT_STRING );
		return [ 'choices', 'description', 'group_id', 'name', 'native_type', 'order' ] === $keys ? $definition : new WP_Error( 'profile_native_invalid', 'Profile field settings are invalid.', [ 'status' => 400 ] );
	}

	public function prepare_update( array $original, array $definition ): array|WP_Error {
		if ( null !== $this->prepare_update_error ) return $this->prepare_update_error;
		$keys = array_keys( $definition );
		sort( $keys, SORT_STRING );
		if ( [ 'choices', 'description', 'member_types', 'name', 'native_required', 'order', 'visibility' ] !== $keys ) {
			return new WP_Error( 'profile_native_invalid', 'Profile field settings are invalid.', [ 'status' => 400 ] );
		}
		return array_replace( $definition, [ 'group_id' => $original['group_id'], 'native_type' => $original['native_type'] ] );
	}

	public function create_field( array $definition ): array|WP_Error {
		++$this->create_calls;
		if ( $this->fail_create ) return new WP_Error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', [ 'status' => 503 ] );
		$id = $this->next_field_id++;
		$choices = [];
		foreach ( $definition['choices'] as $index => $choice ) {
			$choices[] = [ 'id' => $this->next_choice_id++, 'value' => $choice['value'], 'order' => $index + 1, 'default' => false ];
		}
		$actual = [
			'id' => $id,
			'group_id' => $definition['group_id'],
			'native_type' => $definition['native_type'],
			'name' => $definition['name'],
			'description' => $definition['description'],
			'native_required' => false,
			'order' => $definition['order'],
			'choices' => $choices,
			'visibility' => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ],
			'member_types' => [],
			'can_delete' => true,
			'supports_required' => true,
			'supports_options' => in_array( $definition['native_type'], [ 'selectbox', 'radio', 'multiselectbox', 'checkbox' ], true ),
			'wp_user_key' => null,
			'management_revision' => hash( 'sha256', 'create:' . $id ),
		];
		$this->definitions[ $id ] = $actual;
		return [ 'success' => true, 'field_id' => $id, 'definition' => $actual ];
	}

	public function update_field( array $original, array $prepared ): array|WP_Error {
		++$this->update_calls;
		if ( $this->fail_update ) return new WP_Error( 'profile_native_conflict', 'Profile field settings changed.', [ 'status' => 409 ] );
		$id = $original['id'];
		$old_by_value = [];
		foreach ( $original['choices'] as $choice ) $old_by_value[ 'v:' . $choice['value'] ] = $choice;
		$choices = [];
		foreach ( $prepared['choices'] as $choice ) {
			$old = $old_by_value[ 'v:' . $choice['value'] ] ?? null;
			$choice_id = is_array( $old ) ? $old['id'] : $this->next_choice_id++;
			$default = is_array( $old ) ? $old['default'] : false;
			$choices[] = [ 'id' => $choice_id, 'value' => $choice['value'], 'order' => $choice['order'], 'default' => $default ];
		}
		$actual = array_replace( $original, $prepared, [ 'id' => $id, 'choices' => $choices, 'management_revision' => hash( 'sha256', 'update:' . $id . ':' . $prepared['name'] ) ] );
		$this->definitions[ $id ] = $actual;
		return [ 'success' => true, 'field_id' => $id, 'definition' => $actual ];
	}

	public function invalidate_definitions( array $ids = [] ): void {
		$this->invalidations[] = $ids;
	}

	public function transaction_snapshot(): array {
		return [ $this->definitions, $this->next_field_id, $this->next_choice_id, $this->create_calls, $this->update_calls ];
	}

	public function transaction_restore( array $snapshot ): void {
		[ $this->definitions, $this->next_field_id, $this->next_choice_id, $this->create_calls, $this->update_calls ] = $snapshot;
	}

	public function signature(): string {
		return hash( 'sha256', (string) json_encode( $this->definitions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}

final class FieldManagementCatalogueDouble {
	public array $projected_fields = [];
	public function __construct( private FieldManagementConfigurationDouble $configuration, private FieldManagementNativeDouble $native ) {}

	public function snapshot(): array {
		$stored = $this->configuration->read();
		$fields = [];
		foreach ( $this->native->definitions as $id => $definition ) {
			$key = 'buddypress.' . $id;
			$binding = null;
			foreach ( $stored['configuration']['bindings'] as $bound_key => $candidate_binding ) {
				if ( ( $candidate_binding['field_id'] ?? null ) === $id ) {
					$key = $bound_key;
					$binding = $candidate_binding;
					break;
				}
			}
			$policy = $stored['configuration']['policies'][ $key ] ?? field_management_policy();
			$kind_map = [ 'textbox' => 'text', 'textarea' => 'textarea', 'wp-biography' => 'textarea', 'telephone' => 'phone', 'url' => 'url', 'number' => 'number', 'datebox' => 'date', 'selectbox' => 'single_choice', 'radio' => 'single_choice', 'multiselectbox' => 'multi_choice', 'checkbox' => 'multi_choice' ];
			$choices = [];
			foreach ( $definition['choices'] as $choice ) $choices[] = [ 'id' => $choice['id'], 'value' => $choice['value'], 'label' => $choice['value'], 'order' => $choice['order'], 'is_default' => $choice['default'] ];
			$fields[ $key ] = [
				'field_key' => $key,
				'source' => [ 'provider' => 'buddypress', 'field_id' => $id ],
				'semantic_role' => is_array( $binding ) ? ( $binding['semantic_role'] ?? null ) : null,
				'name' => $definition['name'],
				'description' => $definition['description'],
				'group' => [ 'id' => $definition['group_id'], 'name' => 'Members', 'order' => 1 ],
				'order' => $definition['order'],
				'native_type' => $definition['native_type'],
				'kind' => $kind_map[ $definition['native_type'] ] ?? null,
				'native_required' => $definition['native_required'],
				'supports_required' => $definition['supports_required'],
				'supports_options' => $definition['supports_options'],
				'choices' => $choices,
				'visibility' => $definition['visibility'],
				'member_types' => $definition['member_types'],
				'wp_user_key' => $definition['wp_user_key'],
				'policy' => $policy,
			];
		}
		$native_signature = $this->native->signature();
		return [
			'configuration_revision' => $stored['revision'],
			'native_signature' => $native_signature,
			'catalogue_revision' => hash( 'sha256', $stored['revision'] . $native_signature ),
			'fields' => $fields,
		];
	}

	public function policy_is_compatible( array $policy, array $field ): bool {
		if ( ! is_bool( $policy['enabled'] ?? null ) || ! is_bool( $policy['archived'] ?? null ) || ! is_array( $policy['edit_contexts'] ?? null ) || ! is_array( $policy['validation'] ?? null ) || ! is_array( $policy['retired_choices'] ?? null ) ) return false;
		$values = array_column( $field['choices'] ?? [], 'value' );
		foreach ( $policy['retired_choices'] as $value ) if ( ! in_array( $value, $values, true ) ) return false;
		return true;
	}

	public function project_field( array $field, array $policy ): array|WP_Error {
		$this->projected_fields[] = $field;
		$field['policy'] = $policy;
		return ( new IARF_Profile_Choice_Policy() )->apply( $field, $policy, new IARF_Profile_Choice_Sources() );
	}
}

final class FieldManagementSnapshotDouble {
	public array $snapshots = [];
	public int $read_count = 0;

	public function read( string $revision ): array|null {
		++$this->read_count;
		return $this->snapshots[ $revision ] ?? null;
	}
}

final class FieldManagementClaimDouble {
	public function __construct( public string $record_key, public bool $fresh, public string $effect ) {}
	public function is_fresh(): bool { return $this->fresh; }
	public function effect_key( string $purpose ): string { return 'iarf-' . $purpose . '-' . $this->effect; }
}

final class FieldManagementLedgerDouble {
	public array $records = [];
	public int $claim_count = 0;
	public int $complete_count = 0;
	public bool $complete_failure = false;

	public function claim( int $actor_id, string $operation, string $key, array $payload ): FieldManagementClaimDouble|WP_Error {
		++$this->claim_count;
		$record_key = $actor_id . '|' . $operation . '|' . $key;
		$payload_hash = hash( 'sha256', (string) json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		if ( isset( $this->records[ $record_key ] ) ) {
			if ( ! hash_equals( $this->records[ $record_key ]['payload_hash'], $payload_hash ) ) return new WP_Error( 'idempotency_conflict', 'This idempotency key was already used with different input.', [ 'status' => 409 ] );
			return new FieldManagementClaimDouble( $record_key, false, substr( hash( 'sha256', $record_key ), 0, 48 ) );
		}
		$effect = substr( hash( 'sha256', $record_key ), 0, 48 );
		$this->records[ $record_key ] = [ 'payload_hash' => $payload_hash, 'state' => 'processing', 'response' => null ];
		return new FieldManagementClaimDouble( $record_key, true, $effect );
	}

	public function complete( FieldManagementClaimDouble $claim, array $response ): bool {
		if ( $this->complete_failure ) return false;
		++$this->complete_count;
		$this->records[ $claim->record_key ]['state'] = 'completed';
		$this->records[ $claim->record_key ]['response'] = $response;
		return true;
	}

	public function replay( FieldManagementClaimDouble $claim ): array {
		return $this->records[ $claim->record_key ]['response'];
	}

	public function transaction_snapshot(): array { return [ $this->records, $this->complete_count ]; }
	public function transaction_restore( array $snapshot ): void { [ $this->records, $this->complete_count ] = $snapshot; }
}

final class FieldManagementDatabaseDouble {
	public string $options = 'wp_options';
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	public string $engine = 'InnoDB';
	public bool $transaction_active = false;
	public bool $errors_suppressed = false;
	public bool $option_present = true;
	public bool $fail_rollback = false;
	public bool $fail_commit = false;
	public bool $unknown_transaction_state = false;
	public bool $unknown_after_failed_commit = false;
	public array $lock_events = [];
	public array $queries = [];
	private array $participants = [];
	private array $transaction_snapshots = [];
	private ?FieldManagementNativeDouble $native = null;

	public function register( object $participant ): void { $this->participants[] = $participant; }
	public function set_native( FieldManagementNativeDouble $native ): void { $this->native = $native; }

	public function prepare( string $query, ...$args ): string {
		return (string) json_encode( [ 'query' => $query, 'args' => $args ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	public function get_var( string $query ) {
		$data = $this->unpack( $query );
		$this->queries[] = $data['query'];
		if ( 'SELECT @@session.autocommit' === $data['query'] ) return $this->unknown_transaction_state ? null : 1;
		if ( str_contains( $data['query'], 'information_schema.TABLES' ) ) return $this->engine;
		$this->last_error = 'unexpected get_var';
		return null;
	}

	public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			$this->last_error = '';
			return [ 'Code' => 1305 ];
		}
		$data = $this->unpack( $query );
		$sql = $data['query'];
		$args = $data['args'];
		$this->queries[] = $sql;
		if ( str_contains( $sql, 'FROM %i WHERE id = %d FOR UPDATE' ) ) {
			$this->lock_events[] = 'groups';
			return 7 === (int) ( $args[1] ?? 0 ) ? (object) [ 'id' => 7 ] : null;
		}
		if ( str_contains( $sql, 'FROM %i WHERE option_name = %s LIMIT 1 FOR UPDATE' ) ) {
			$this->lock_events[] = 'options';
			return $this->option_present ? (object) [ 'option_name' => $args[1] ] : null;
		}
		$this->last_error = 'unexpected get_row';
		return false;
	}

	public function get_results( string $query ) {
		$data = $this->unpack( $query );
		$sql = $data['query'];
		$args = $data['args'];
		$this->queries[] = $sql;
		if ( str_contains( $sql, 'SELECT id, group_id, parent_id FROM %i' ) ) {
			$this->lock_events[] = 'fields';
			$field_id = (int) ( $args[1] ?? 0 );
			$definition = $this->native?->definitions[ $field_id ] ?? null;
			if ( ! is_array( $definition ) ) return [];
			$rows = [ (object) [ 'id' => $field_id, 'group_id' => $definition['group_id'], 'parent_id' => 0 ] ];
			foreach ( $definition['choices'] as $choice ) $rows[] = (object) [ 'id' => $choice['id'], 'group_id' => $definition['group_id'], 'parent_id' => $field_id ];
			return $rows;
		}
		if ( str_contains( $sql, 'object_type = %s AND object_id IN (' ) ) {
			$this->lock_events[] = 'meta';
			return [];
		}
		$this->last_error = 'unexpected get_results';
		return false;
	}

	public function query( string $query ) {
		$data = $this->unpack( $query );
		$sql = $data['query'];
		$this->queries[] = $sql;
		if ( 'START TRANSACTION' === $sql ) {
			if ( $this->transaction_active ) { $this->last_error = 'already active'; return false; }
			$this->transaction_active = true;
			$this->transaction_snapshots = [];
			foreach ( $this->participants as $participant ) $this->transaction_snapshots[] = $participant->transaction_snapshot();
			return 0;
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
			if ( $this->fail_commit ) {
				$this->last_error = 'commit acknowledgement unavailable';
				if ( $this->unknown_after_failed_commit ) $this->unknown_transaction_state = true;
				return false;
			}
			if ( ! $this->transaction_active ) { $this->last_error = 'not active'; return false; }
			$this->transaction_active = false;
			$this->transaction_snapshots = [];
			return 0;
		}
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
			if ( ! $this->transaction_active || $this->fail_rollback ) { $this->last_error = 'rollback failure'; return false; }
			foreach ( $this->participants as $index => $participant ) $participant->transaction_restore( $this->transaction_snapshots[ $index ] );
			$this->transaction_active = false;
			$this->transaction_snapshots = [];
			return 0;
		}
		if ( str_starts_with( $sql, 'SAVEPOINT ' ) ) return 0;
		if ( str_starts_with( $sql, 'RELEASE SAVEPOINT ' ) ) {
			if ( ! $this->transaction_active ) { $this->last_error = 'savepoint does not exist'; return false; }
			return 0;
		}
		$this->last_error = 'unexpected query';
		return false;
	}

	public function suppress_errors( $suppress = null ): bool {
		$previous = $this->errors_suppressed;
		if ( null !== $suppress ) $this->errors_suppressed = (bool) $suppress;
		return $previous;
	}

	private function unpack( string $query ): array {
		$data = json_decode( $query, true );
		if ( ! is_array( $data ) ) return [ 'query' => $query, 'args' => [] ];
		return [ 'query' => (string) ( $data['query'] ?? '' ), 'args' => is_array( $data['args'] ?? null ) ? $data['args'] : [] ];
	}
}

final class FieldManagementVisibilityDb {
	public string $usermeta = 'wp_usermeta';
	public string $last_error = '';
	public int $count = 0;
	public bool $fail = false;
	public int $queries = 0;
	public array $args = [];
	public function esc_like( $value ): string { return addcslashes( (string) $value, '_%\\' ); }
	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$this->args = $args;
		return (string) json_encode( [ 'query' => $query, 'args' => $args ] );
	}
	public function get_var( string $query ) {
		$this->queries++;
		$this->last_error = $this->fail ? 'Synthetic choices failure' : '';
		return $this->fail ? null : (string) $this->count;
	}
}

function field_management_biography_environment( array $visibility = [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ], bool $bound = false ): array {
	$env = field_management_environment( false, false, $bound );
	$env['native']->definitions[42] = array_replace( field_management_native_definition(), [
		'native_type' => 'wp-biography',
		'visibility' => $visibility,
		'wp_user_key' => 'description',
		'supports_required' => false,
	] );
	return $env;
}

function field_management_visibility_patch( array $original, array $visibility ): array {
	$patch = field_management_patch( $original, $original['name'], field_management_policy() );
	$patch['definition']['visibility'] = $visibility;
	return $patch;
}

function field_management_native_definition( string $name = 'Name', string $description = 'Help' ): array {
	return [
		'id' => 42,
		'group_id' => 7,
		'native_type' => 'textbox',
		'name' => $name,
		'description' => $description,
		'native_required' => false,
		'order' => 1,
		'choices' => [],
		'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
		'member_types' => [],
		'can_delete' => true,
		'supports_required' => true,
		'supports_options' => false,
		'wp_user_key' => null,
		'management_revision' => hash( 'sha256', $name . '|' . $description ),
	];
}

function field_management_environment( bool $active = false, bool $registration_enabled = false, bool $bound = false, bool $field_enabled = true ): array {
	$policy = field_management_policy( array_merge( $active ? [ 'edit_contexts' => [ 'registration', 'profile', 'admin' ] ] : [], [ 'enabled' => $field_enabled ] ) );
	$key = $bound ? 'profile.name' : 'buddypress.42';
	$configuration = profile_foundation_config(
		$bound ? [ $key => [ 'provider' => 'buddypress', 'field_id' => 42, 'semantic_role' => null ] ] : [],
		$bound ? [ $key => $policy ] : []
	);
	$configuration['registration']['enabled'] = $registration_enabled;
	$revision = hash( 'sha256', 'active-registration-form' );
	if ( $active ) $configuration['registration']['active_revision'] = $revision;
	$configuration_store = new FieldManagementConfigurationDouble( $configuration );
	$native = new FieldManagementNativeDouble( [ 42 => field_management_native_definition() ] );
	$catalogue = new FieldManagementCatalogueDouble( $configuration_store, $native );
	$snapshot_store = new FieldManagementSnapshotDouble();
	if ( $active ) $snapshot_store->snapshots[ $revision ] = [ 'revision' => $revision, 'composition' => field_management_form( $key ) ];
	$ledger = new FieldManagementLedgerDouble();
	$database = new FieldManagementDatabaseDouble();
	$database->set_native( $native );
	$database->register( $configuration_store );
	$database->register( $native );
	$database->register( $ledger );
	$service = new IARF_Profile_Field_Management_Service( $configuration_store, $catalogue, $native, new IARF_Registration_Form_Compiler(), $snapshot_store, $ledger, $database );
	return compact( 'service', 'configuration_store', 'native', 'catalogue', 'snapshot_store', 'ledger', 'database', 'key', 'policy' );
}

function field_management_patch( array $original, string $name, array $policy ): array {
	return [
		'definition' => [
			'name' => $name,
			'description' => $original['description'],
			'native_required' => $original['native_required'],
			'order' => $original['order'],
			'choices' => array_map( static fn( array $choice ): array => array_intersect_key( $choice, array_flip( [ 'id', 'value', 'order' ] ) ), $original['choices'] ),
			'visibility' => $original['visibility'],
			'member_types' => $original['member_types'],
		],
		'policy' => $policy,
	];
}

function field_management_tokens( IARF_Profile_Field_Management_Service $service, string $field_key ): array {
	$field = $service->read_field( $field_key );
	field_management_assert( ! is_wp_error( $field ), 'The current field and its tokens must be readable.' );
	return [ $field['configuration_revision'], $field['native_signature'], $field['definition'] ];
}

function field_management_test_choice_preview_native_defaults(): void {
	$env = field_management_environment( false, false, true );
	$env['native']->definitions[42]['native_type'] = 'selectbox';
	$env['native']->definitions[42]['supports_options'] = true;
	$env['native']->definitions[42]['choices'] = [
		[ 'id' => 4201, 'value' => ' Option A ', 'order' => 1, 'default' => true ],
		[ 'id' => 4202, 'value' => 'Option B', 'order' => 2, 'default' => false ],
	];
	[ $revision, $signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$patch = field_management_patch( $definition, $definition['name'], $env['policy'] );
	$patch['definition']['choices'][] = [ 'id' => 0, 'value' => 'Option C', 'order' => 3 ];
	set_error_handler( static function( int $severity, string $message, string $file, int $line ): never {
		throw new ErrorException( $message, 0, $severity, $file, $line );
	} );
	try {
		$preview = $env['service']->preview_update( $env['key'], $patch, $revision, $signature );
	} finally {
		restore_error_handler();
	}
	field_management_assert( ! is_wp_error( $preview ) && $preview['compatible'], 'The real Native request shape must preview existing and new choices without warnings.' );
	$candidate = end( $env['catalogue']->projected_fields );
	field_management_assert( [ true, false, false ] === array_column( $candidate['choices'], 'is_default' ), 'Preview defaults come from existing Native IDs; a new choice is not a default.' );
	field_management_assert( [ 4201, 4202, 0 ] === array_column( $candidate['choices'], 'id' ) && [ ' Option A ', 'Option B', 'Option C' ] === array_column( $candidate['choices'], 'value' ), 'Preview retains exact choice IDs and values.' );
	field_management_assert( 0 === $env['native']->update_calls && 0 === $env['configuration_store']->write_count && 0 === $env['ledger']->claim_count, 'Choice preview performs no writes or idempotency claim.' );
	$saved = $env['service']->update_field( $env['key'], $patch, $revision, $signature, $preview['impact']['token'], 9, 'management-choice-default-0001' );
	field_management_assert( ! is_wp_error( $saved ) && [ true, false, false ] === array_column( $env['native']->definitions[42]['choices'], 'default' ), 'The accepted preview commits with existing defaults and a non-default new choice.' );
}

function field_management_test_read_preview_and_wrapper(): void {
	$env = field_management_environment();
	$admin = $env['service']->read_admin_state();
	field_management_assert( ! is_wp_error( $admin ) && [ 'catalogue', 'groups', 'visibility_levels', 'semantic_roles', 'member_types', 'integrations' ] === array_keys( $admin ), 'Admin state must return only the documented catalogue and registries.' );
	field_management_assert( [ [ 'id' => 'public', 'label' => 'Public' ], [ 'id' => 'adminsonly', 'label' => 'Administrators only' ] ] === $admin['visibility_levels'] && [ [ 'id' => 'registered-member', 'label' => 'Registered member' ] ] === $admin['member_types'], 'Admin state must emit validated visibility IDs and human member-type labels.' );
	$role_choices = $admin['semantic_roles'];
	field_management_assert( [ 'country', 'chapter', 'organisation', 'function', 'bio', 'display_name' ] === array_values( array_intersect( array_column( $role_choices, 'role' ), [ 'country', 'chapter', 'organisation', 'function', 'bio', 'display_name' ] ) ) && in_array( 'link.linkedin', array_column( $role_choices, 'role' ), true ), 'Admin roles include existing roles and link types.' );
	field_management_assert( ! str_contains( json_encode( $role_choices ), 'IARF' ), 'Admin role labels contain no IARF text.' );
	field_management_assert( [ [], 'objects' ] === end( $GLOBALS['field_management_member_type_calls'] ), 'Member type lookup must request Native objects with the exact BuddyPress arguments.' );
	field_management_assert( 0 === $env['native']->detail_reads, 'Admin listing must not issue detail reads.' );
	[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$patch = field_management_patch( $definition, 'Renamed', $env['policy'] );
	$preview = $env['service']->preview_update( $env['key'], $patch, $configuration_revision, $native_signature );
	field_management_assert( ! is_wp_error( $preview ) && true === $preview['compatible'] && true === $preview['impact']['requires_confirmation'], 'A changed compatible field must return a confirmation impact: ' . var_export( $preview, true ) );
	field_management_assert( 0 === $env['ledger']->claim_count && 0 === $env['configuration_store']->write_count && 0 === $env['native']->update_calls, 'Preview must not claim a request or write Native/configuration state.' );
	$field = $env['service']->read_field( $env['key'] );
	field_management_assert( ! is_wp_error( $field ) && 3 === $env['native']->detail_reads, 'Preview and single-field reads must obtain the Native definition on demand.' );
	$noop_env = field_management_environment( false, false, true );
	[ $noop_revision, $noop_native, $noop_definition ] = field_management_tokens( $noop_env['service'], $noop_env['key'] );
	$noop = $noop_env['service']->preview_update( $noop_env['key'], field_management_patch( $noop_definition, 'Name', $noop_env['policy'] ), $noop_revision, $noop_native );
	field_management_assert( ! is_wp_error( $noop ) && false === $noop['impact']['requires_confirmation'] && [ 'No field settings will change.' ] === $noop['impact']['summary'], 'A verified no-op must not ask for confirmation.' );
	$order_patch = field_management_patch( $noop_definition, 'Name', $noop_env['policy'] );
	$order_patch['definition']['order'] = 2;
	$order_preview = $noop_env['service']->preview_update( $noop_env['key'], $order_patch, $noop_revision, $noop_native );
	field_management_assert( ! is_wp_error( $order_preview ) && true === $order_preview['impact']['requires_confirmation'] && 'The field\'s position within its profile group will change.' === $order_preview['impact']['summary'][0], 'A root position change must use the approved impact statement immediately after description.' );

	$store = new IARF_Profile_Configuration_Store( new ProfileFoundationDatabase() );
	$adapter = new IARF_BuddyPress_Field_Adapter( new ProfileFoundationDatabase() );
	$catalogue = new IARF_Profile_Field_Catalogue( $store, $adapter );
	$choice_field = [ 'kind' => 'single_choice', 'choices' => [ [ 'value' => 'one' ] ] ];
	field_management_assert( true === $catalogue->policy_is_compatible( field_management_policy( [ 'retired_choices' => [ 'one' ] ] ), $choice_field ) && false === $catalogue->policy_is_compatible( field_management_policy( [ 'retired_choices' => [ 'missing' ] ] ), $choice_field ), 'The public policy compatibility wrapper must preserve catalogue validation.' );
}

function field_management_test_native_registry_validation(): void {
	$env = field_management_environment();
	$valid_levels = [ 'public' => [ 'id' => 'public', 'label' => 'Public' ] ];
	$GLOBALS['field_management_member_types'] = [ 'registered-member' => (object) [ 'name' => 'registered-member', 'labels' => (object) [ 'singular_name' => 'Registered member' ] ] ];
	$invalid_levels = [
		[ 'public' => [ 'id' => 'private', 'label' => 'Public' ] ],
		[ 'public' => [ 'id' => '', 'label' => 'Public' ] ],
		[ 'public' => [ 'id' => 'public', 'label' => '' ] ],
		[ 'public' => [ 'id' => 'public', 'label' => 7 ] ],
	];
	foreach ( $invalid_levels as $levels ) {
		$GLOBALS['field_management_visibility_levels'] = $levels;
		field_management_error( $env['service']->read_admin_state(), 'profile_management_unavailable', 503 );
	}

	$GLOBALS['field_management_visibility_levels'] = $valid_levels;
	$GLOBALS['field_management_member_types'] = [ 'registered-member' => (object) [ 'name' => 'registered-member', 'labels' => [ 'singular_name' => 'Registered member' ] ] ];
	$array_labels = $env['service']->read_admin_state();
	field_management_assert( ! is_wp_error( $array_labels ) && [ [ 'id' => 'registered-member', 'label' => 'Registered member' ] ] === $array_labels['member_types'], 'Native BuddyPress array labels must retain the human singular name.' );
	$GLOBALS['field_management_member_types'] = [ 'registered-member' => (object) [ 'name' => 'other-member', 'labels' => (object) [ 'singular_name' => 'Registered member' ] ] ];
	field_management_error( $env['service']->read_admin_state(), 'profile_management_unavailable', 503 );
	$GLOBALS['field_management_member_types'] = [ 'registered-member' => (object) [ 'name' => '', 'labels' => (object) [ 'singular_name' => 'Registered member' ] ] ];
	field_management_error( $env['service']->read_admin_state(), 'profile_management_unavailable', 503 );

	$GLOBALS['field_management_member_types'] = [ 'registered-member' => (object) [ 'name' => 'registered-member' ] ];
	$fallback = $env['service']->read_admin_state();
	field_management_assert( ! is_wp_error( $fallback ) && [ [ 'id' => 'registered-member', 'label' => 'registered-member' ] ] === $fallback['member_types'], 'A missing singular label may fall back only to the validated member-type name.' );
	$GLOBALS['field_management_visibility_levels'] = [
		'public' => [ 'id' => 'public', 'label' => 'Public' ],
		'adminsonly' => [ 'id' => 'adminsonly', 'label' => 'Administrators only' ],
	];
	$GLOBALS['field_management_member_types'] = [ 'registered-member' => (object) [ 'name' => 'registered-member', 'labels' => (object) [ 'singular_name' => 'Registered member' ] ] ];
}

function field_management_test_update_replay_and_conflict(): void {
	$env = field_management_environment();
	[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$patch = field_management_patch( $definition, 'Renamed', $env['policy'] );
	$preview = $env['service']->preview_update( $env['key'], $patch, $configuration_revision, $native_signature );
	field_management_assert( ! is_wp_error( $preview ), 'A valid update preview must succeed.' );
	$key = 'management-update-key-0001';
	$result = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, $key );
	field_management_assert( ! is_wp_error( $result ) && true === $result['success'] && str_starts_with( $result['field_key'], 'custom.' ), 'An unbound Native read key must be persisted under its stable custom key.' );
	field_management_assert( 'Renamed' === $env['native']->definitions[42]['name'] && isset( $env['configuration_store']->configuration['bindings'][ $result['field_key'] ] ), 'Native and configuration effects must commit together.' );
	field_management_assert( [ 'groups', 'fields', 'meta', 'options' ] === $env['database']->lock_events, 'Update locks must follow groups, root/children, field metadata, then the exact option.' );
	field_management_assert( false === $env['database']->errors_suppressed && false === $env['database']->transaction_active, 'Success must restore wpdb error state and leave no owned transaction open.' );
	$replay = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, $key );
	field_management_assert( ! is_wp_error( $replay ) && $result === $replay && 1 === $env['native']->update_calls && 1 === $env['configuration_store']->write_count, 'A completed request must replay before stale-token checks and never repeat effects.' );
	$changed_patch = field_management_patch( $definition, 'Different', $env['policy'] );
	$conflict = $env['service']->update_field( $env['key'], $changed_patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, $key );
	field_management_error( $conflict, 'idempotency_conflict', 409 );
	field_management_assert( 1 === $env['native']->update_calls && false === $env['database']->errors_suppressed, 'A reused key with a different payload must not run another effect or leak suppression state.' );
}

function field_management_test_create_stable_binding(): void {
	$env = field_management_environment();
	$state = $env['service']->read_admin_state();
	field_management_assert( ! is_wp_error( $state ), 'Creation starts from a readable configuration state.' );
	[ $configuration_revision, $native_signature ] = field_management_tokens( $env['service'], $env['key'] );
	$input = [
		'definition' => [ 'group_id' => 7, 'native_type' => 'textbox', 'name' => 'New field', 'description' => '', 'order' => 3, 'choices' => [] ],
		'policy' => field_management_policy(),
	];
	$result = $env['service']->create_field( $input, $configuration_revision, $native_signature, 9, 'management-create-key-0001' );
	field_management_assert( ! is_wp_error( $result ) && true === $result['success'] && str_starts_with( $result['field_key'], 'custom.' ) && 43 === $result['field_id'], 'Creation must bind the new root under the request-derived stable key.' );
	field_management_assert( [ 'groups', 'options' ] === $env['database']->lock_events, 'Creation locks its group and master option without inventing a field row.' );
	field_management_assert( isset( $env['configuration_store']->configuration['bindings'][ $result['field_key'] ] ) && ! isset( $env['configuration_store']->configuration['bindings']['buddypress.43'] ), 'Creation must not persist a Native read key.' );
}

function field_management_test_choice_extension_merge_and_schema_upgrade(): void {
	$env = field_management_environment( false, false, true );
	$configuration = $env['configuration_store']->configuration;
	$existing_policy = array_merge( $env['policy'], [
		'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'DE', 'label' => 'German source label' ] ] ],
		'choice_labels' => [ [ 'value' => 'DE', 'label' => 'Germany' ] ],
		'presentation' => [ 'widget' => 'select', 'width' => 'half' ],
	] );
	$configuration['schema_version'] = 2;
	$configuration['policies'][ $env['key'] ] = $existing_policy;
	$env['configuration_store']->replace_configuration( $configuration );
	[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$partial_policy = array_merge( $env['policy'], [ 'presentation' => [ 'widget' => 'tiles' ] ] );
	$patch = [ 'definition' => null, 'policy' => $partial_policy ];
	$preview = $env['service']->preview_update( $env['key'], $patch, $configuration_revision, $native_signature );
	field_management_assert( ! is_wp_error( $preview ), 'A partial v2 policy update should preview after merging omitted extensions.' );
	$result = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, 'management-choice-policy-0001' );
	$stored = $env['configuration_store']->configuration;
	$stored_policy = $stored['policies'][ $env['key'] ] ?? [];
	field_management_assert( ! is_wp_error( $result ) && 2 === $stored['schema_version'] && $existing_policy['choice_source'] === $stored_policy['choice_source'] && $existing_policy['choice_labels'] === $stored_policy['choice_labels'], 'Saving a partial extension update must retain omitted source and label declarations in schema version 2.' );
	field_management_assert( [ 'widget' => 'tiles', 'width' => 'half' ] === $stored_policy['presentation'], 'A partial presentation update must retain omitted width metadata.' );
}

function field_management_test_directory_impact_and_root_v3_preservation(): void {
	$env = field_management_environment( false, false, true );
	$env['native']->definitions[42] = array_replace(
		$env['native']->definitions[42],
		[
			'native_type' => 'selectbox',
			'supports_options' => true,
			'choices' => [ [ 'id' => 4201, 'value' => 'public', 'order' => 1, 'default' => false ] ],
		]
	);
	$configuration = $env['configuration_store']->configuration;
	$configuration['schema_version'] = 3;
	$configuration['directory'] = IARF_Directory_Configuration::empty();
	$configuration['directory']['filters'][] = [ 'field_key' => $env['key'], 'label' => '' ];
	$env['configuration_store']->replace_configuration( $configuration );

	[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$patch = field_management_patch( $definition, 'Directory label source', $env['policy'] );
	$preview = $env['service']->preview_update( $env['key'], $patch, $configuration_revision, $native_signature );
	field_management_assert( ! is_wp_error( $preview ) && true === $preview['compatible'], 'A compatible selected-field edit previews.' );
	field_management_assert( [ $env['key'] ] === $preview['impact']['directory_references'], 'Field-change previews name the affected directory references.' );
	$result = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, 'management-directory-impact-0001' );
	field_management_assert( ! is_wp_error( $result ) && 3 === $env['configuration_store']->configuration['schema_version'] && $configuration['directory'] === $env['configuration_store']->configuration['directory'], 'A compatible field edit preserves root schema v3 and directory configuration.' );

	[ $configuration_revision, $native_signature ] = field_management_tokens( $env['service'], $env['key'] );
	$disabled_policy = array_replace( $env['policy'], [ 'enabled' => false ] );
	$incompatible_patch = [ 'definition' => null, 'policy' => $disabled_policy ];
	$incompatible_preview = $env['service']->preview_update( $env['key'], $incompatible_patch, $configuration_revision, $native_signature );
	field_management_assert( ! is_wp_error( $incompatible_preview ) && false === $incompatible_preview['compatible'] && isset( $incompatible_preview['errors']['directory.filters.0.field_key'] ), 'Disabling a selected directory filter is reported as incompatible.' );
	$writes_before_reject = $env['configuration_store']->write_count;
	$blocked = $env['service']->update_field( $env['key'], $incompatible_patch, $configuration_revision, $native_signature, $incompatible_preview['impact']['token'], 9, 'management-directory-incompatible-0001' );
	field_management_error( $blocked, 'profile_management_invalid', 400 );
	field_management_assert( $writes_before_reject === $env['configuration_store']->write_count && true === $env['configuration_store']->configuration['policies'][ $env['key'] ]['enabled'], 'Incompatible directory field changes fail before field policy writes.' );
}

function field_management_test_active_registration_guard_and_closed_update(): void {
	$enabled = field_management_environment( true, true, true );
	[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $enabled['service'], $enabled['key'] );
	$disabled_policy = array_replace( $enabled['policy'], [ 'enabled' => false ] );
	$patch = [ 'definition' => null, 'policy' => $disabled_policy ];
	$preview = $enabled['service']->preview_update( $enabled['key'], $patch, $configuration_revision, $native_signature );
	field_management_assert( ! is_wp_error( $preview ) && false === $preview['compatible'] && [ 'profile-value' ] === $preview['impact']['active_form_items'], 'Preview must identify the affected item and report incompatible active compilation.' );
	$blocked = $enabled['service']->update_field( $enabled['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, 'management-blocked-key-0001' );
	field_management_error( $blocked, 'profile_registration_incompatible', 400 );
	field_management_assert( 0 === $enabled['configuration_store']->write_count && 0 === $enabled['native']->update_calls && [] === $enabled['ledger']->records, 'An enabled registration form must block incompatible changes before Native/configuration effects.' );

	$closed = field_management_environment( true, false, true );
	[ $closed_revision, $closed_native, $closed_definition ] = field_management_tokens( $closed['service'], $closed['key'] );
	$closed_policy = array_replace( $closed['policy'], [ 'enabled' => false ] );
	$closed_patch = [ 'definition' => null, 'policy' => $closed_policy ];
	$closed_preview = $closed['service']->preview_update( $closed['key'], $closed_patch, $closed_revision, $closed_native );
	field_management_assert( ! is_wp_error( $closed_preview ) && in_array( 'The published form must be updated before registration can reopen.', $closed_preview['impact']['summary'], true ), 'A closed incompatible form must surface the exact repair summary.' );
	$closed_result = $closed['service']->update_field( $closed['key'], $closed_patch, $closed_revision, $closed_native, $closed_preview['impact']['token'], 9, 'management-closed-key-0001' );
	field_management_assert( ! is_wp_error( $closed_result ) && false === $closed['configuration_store']->configuration['policies'][ $closed['key'] ]['enabled'], 'A closed registration form may accept an incompatible policy update.' );

	$repair = field_management_environment( true, true, true, false );
	[ $repair_revision, $repair_native ] = field_management_tokens( $repair['service'], $repair['key'] );
	$repair_policy = array_replace( $repair['policy'], [ 'enabled' => true ] );
	$repair_patch = [ 'definition' => null, 'policy' => $repair_policy ];
	$repair_preview = $repair['service']->preview_update( $repair['key'], $repair_patch, $repair_revision, $repair_native );
	field_management_assert( ! is_wp_error( $repair_preview ) && true === $repair_preview['compatible'], 'An already invalid active form must be repairable while registration remains open: ' . var_export( $repair_preview, true ) );
	$repair_result = $repair['service']->update_field( $repair['key'], $repair_patch, $repair_revision, $repair_native, $repair_preview['impact']['token'], 9, 'management-repair-key-0001' );
	field_management_assert( ! is_wp_error( $repair_result ) && true === $repair['configuration_store']->configuration['policies'][ $repair['key'] ]['enabled'], 'A repair that restores compatibility may proceed while registration is open.' );
}

function field_management_test_atomic_rollback_and_admission(): void {
	$env = field_management_environment();
	[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$patch = field_management_patch( $definition, 'Will rollback', $env['policy'] );
	$preview = $env['service']->preview_update( $env['key'], $patch, $configuration_revision, $native_signature );
	$env['configuration_store']->write_failure = true;
	$failure = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, 'management-rollback-key-0001' );
	field_management_error( $failure, 'profile_management_unavailable', 503 );
	field_management_assert( 'Name' === $env['native']->definitions[42]['name'] && [] === $env['configuration_store']->configuration['bindings'] && [] === $env['ledger']->records, 'A verified rollback must restore Native, configuration, and ledger state.' );
	field_management_assert( false === $env['database']->transaction_active && false === $env['database']->errors_suppressed, 'Rollback must release the owned transaction and restore error suppression.' );

	$unavailable = field_management_environment();
	$unavailable['database']->engine = 'MyISAM';
	[ $bad_revision, $bad_native ] = field_management_tokens( $unavailable['service'], $unavailable['key'] );
	$input = [ 'definition' => [ 'group_id' => 7, 'native_type' => 'textbox', 'name' => 'No write', 'description' => '', 'order' => 2, 'choices' => [] ], 'policy' => field_management_policy() ];
	$engine_error = $unavailable['service']->create_field( $input, $bad_revision, $bad_native, 9, 'management-engine-key-0001' );
	field_management_error( $engine_error, 'profile_management_unavailable', 503 );
	field_management_assert( 0 === $unavailable['ledger']->claim_count && 0 === $unavailable['native']->create_calls && false === $unavailable['database']->errors_suppressed, 'A nontransactional table must fail before claim and effects.' );

	$ambient = field_management_environment();
	$ambient['database']->transaction_active = true;
	[ $ambient_revision, $ambient_native ] = field_management_tokens( $ambient['service'], $ambient['key'] );
	$ambient_error = $ambient['service']->create_field( $input, $ambient_revision, $ambient_native, 9, 'management-ambient-key-0001' );
	field_management_error( $ambient_error, 'profile_management_unavailable', 503 );
	field_management_assert( true === $ambient['database']->transaction_active && 0 === $ambient['ledger']->claim_count, 'The service must refuse an ambient transaction without joining or mutating it.' );
}

function field_management_test_uncertain_rollback_and_safe_pre_effect_error(): void {
	$env = field_management_environment();
	[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$patch = field_management_patch( $definition, 'Uncertain', $env['policy'] );
	$preview = $env['service']->preview_update( $env['key'], $patch, $configuration_revision, $native_signature );
	$env['configuration_store']->write_failure = true;
	$env['database']->fail_rollback = true;
	$uncertain = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, 'management-uncertain-key-0001' );
	field_management_error( $uncertain, 'profile_management_uncertain', 503 );
	field_management_assert( true === $env['database']->transaction_active && false === $env['database']->errors_suppressed, 'An unverified rollback must remain uncertain while error suppression is restored.' );

	$pre_effect = field_management_environment();
	$pre_effect['native']->fail_update = true;
	[ $pre_revision, $pre_native, $pre_definition ] = field_management_tokens( $pre_effect['service'], $pre_effect['key'] );
	$bad_patch = field_management_patch( $pre_definition, 'Rejected', $pre_effect['policy'] );
	$pre_preview = $pre_effect['service']->preview_update( $pre_effect['key'], $bad_patch, $pre_revision, $pre_native );
	$native_error = $pre_effect['service']->update_field( $pre_effect['key'], $bad_patch, $pre_revision, $pre_native, $pre_preview['impact']['token'], 9, 'management-native-error-key-0001' );
	field_management_error( $native_error, 'profile_management_unavailable', 503 );
	field_management_assert( 'Name' === $pre_effect['native']->definitions[42]['name'] && [] === $pre_effect['configuration_store']->configuration['bindings'], 'A Native failure must roll back the claim and leave the root unchanged.' );
}

function field_management_test_pre_effect_conflicts_and_protection(): void {
	$env = field_management_environment();
	[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$patch = field_management_patch( $definition, 'Changed', $env['policy'] );
	$preview = $env['service']->preview_update( $env['key'], $patch, $configuration_revision, $native_signature );
	field_management_assert( ! is_wp_error( $preview ), 'The baseline impact preview must be available.' );
	$stale_token = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, str_repeat( '0', 64 ), 9, 'management-stale-impact-key-0001' );
	field_management_error( $stale_token, 'profile_management_confirmation_required', 409 );
	field_management_assert( 0 === $env['native']->update_calls && [] === $env['ledger']->records, 'A stale impact token must be rejected before Native effects and its fresh claim rolled back.' );

	$changed_configuration = $env['configuration_store']->configuration;
	$changed_configuration['registration']['enabled'] = true;
	$env['configuration_store']->replace_configuration( $changed_configuration );
	$stale_configuration = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, 'management-stale-config-key-0001' );
	field_management_error( $stale_configuration, 'profile_management_conflict', 409 );
	field_management_assert( 0 === $env['native']->update_calls && [] === $env['ledger']->records, 'Configuration-token conflicts must preserve collaborator state and roll back their claims.' );

	$protected = field_management_environment( false, false, true );
	$protected['native']->definitions[42]['native_required'] = true;
	$protected['native']->definitions[42]['can_delete'] = false;
	[ $protected_revision, $protected_native ] = field_management_tokens( $protected['service'], $protected['key'] );
	$protected_policy = array_replace( $protected['policy'], [ 'enabled' => false ] );
	$protected_result = $protected['service']->preview_update( $protected['key'], [ 'definition' => null, 'policy' => $protected_policy ], $protected_revision, $protected_native );
	field_management_error( $protected_result, 'profile_management_invalid', 400 );
	field_management_assert( 0 === $protected['ledger']->claim_count && 0 === $protected['configuration_store']->write_count, 'A protected required root must refuse policy disablement during preview.' );

	$safe = field_management_environment();
	$safe['native']->prepare_update_error = new WP_Error( 'profile_native_invalid', 'Profile field settings are invalid.', [ 'status' => 400 ] );
	[ $safe_revision, $safe_native, $safe_definition ] = field_management_tokens( $safe['service'], $safe['key'] );
	$safe_patch = field_management_patch( $safe_definition, 'Bad', $safe['policy'] );
	$safe_result = $safe['service']->preview_update( $safe['key'], $safe_patch, $safe_revision, $safe_native );
	field_management_assert( $safe['native']->prepare_update_error === $safe_result, 'Established safe Native validation errors must propagate unchanged before effects.' );
}

function field_management_test_ledger_and_commit_uncertainty(): void {
	$completion = field_management_environment();
	[ $completion_revision, $completion_native, $completion_definition ] = field_management_tokens( $completion['service'], $completion['key'] );
	$completion_patch = field_management_patch( $completion_definition, 'Ledger failure', $completion['policy'] );
	$completion_preview = $completion['service']->preview_update( $completion['key'], $completion_patch, $completion_revision, $completion_native );
	$completion['ledger']->complete_failure = true;
	$completion_error = $completion['service']->update_field( $completion['key'], $completion_patch, $completion_revision, $completion_native, $completion_preview['impact']['token'], 9, 'management-ledger-failure-key-0001' );
	field_management_error( $completion_error, 'profile_management_unavailable', 503 );
	field_management_assert( 'Name' === $completion['native']->definitions[42]['name'] && [] === $completion['configuration_store']->configuration['bindings'] && [] === $completion['ledger']->records, 'A failed ledger completion must roll back all verified module writes.' );

	$commit = field_management_environment();
	[ $commit_revision, $commit_native, $commit_definition ] = field_management_tokens( $commit['service'], $commit['key'] );
	$commit_patch = field_management_patch( $commit_definition, 'Commit uncertain', $commit['policy'] );
	$commit_preview = $commit['service']->preview_update( $commit['key'], $commit_patch, $commit_revision, $commit_native );
	$commit['database']->fail_commit = true;
	$commit['database']->unknown_after_failed_commit = true;
	$commit_error = $commit['service']->update_field( $commit['key'], $commit_patch, $commit_revision, $commit_native, $commit_preview['impact']['token'], 9, 'management-commit-uncertain-key-0001' );
	field_management_error( $commit_error, 'profile_management_uncertain', 503 );
	field_management_assert( true === $commit['database']->transaction_active && false === $commit['database']->errors_suppressed && 1 === $commit['native']->update_calls, 'An unknown commit outcome must be reported as uncertain without a second effect attempt.' );
}

function field_management_test_database_lock_and_forbidden_query_bounds(): void {
	$env = field_management_environment();
	[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
	$patch = field_management_patch( $definition, 'Bounded', $env['policy'] );
	$preview = $env['service']->preview_update( $env['key'], $patch, $configuration_revision, $native_signature );
	$updated = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, 'management-bounds-key-0001' );
	field_management_assert( ! is_wp_error( $updated ), 'A bounded update must complete.' );
	foreach ( $env['database']->queries as $query ) {
		field_management_assert( ! preg_match( '/\b(?:CREATE|ALTER|DROP|DELETE FROM|UPDATE .*usermeta|SELECT .*value_id)\b/i', $query ), 'The coordinator must not issue DDL, deletion, usermeta, or member-value SQL.' );
	}
	field_management_assert( in_array( 'SELECT id, group_id, parent_id FROM %i WHERE id = %d OR parent_id = %d ORDER BY id ASC FOR UPDATE', $env['database']->queries, true ), 'Definition locks must use a prepared ordered root/child query.' );
}

function field_management_test_catalogue_wrapper(): void {
	$store = new IARF_Profile_Configuration_Store( new ProfileFoundationDatabase() );
	$adapter = new IARF_BuddyPress_Field_Adapter( new ProfileFoundationDatabase() );
	$catalogue = new IARF_Profile_Field_Catalogue( $store, $adapter );
	$field = [ 'kind' => 'text', 'choices' => [] ];
	field_management_assert( true === $catalogue->policy_is_compatible( field_management_policy(), $field ) && false === $catalogue->policy_is_compatible( field_management_policy( [ 'retired_choices' => [ 'old' ] ] ), $field ), 'The public wrapper must expose the existing field-policy compatibility rule unchanged.' );
}

function field_management_test_semantic_roles(): void {
	$env = field_management_environment( false, false, true );
	$env['native']->definitions[42]['native_type'] = 'url';
	[ $rev, $sig, $def ] = field_management_tokens( $env['service'], $env['key'] );
	$patch = field_management_patch( $def, 'Role renamed', $env['policy'] );
	$patch['semantic_role'] = 'link.linkedin';
	$preview = $env['service']->preview_update( $env['key'], $patch, $rev, $sig );
	field_management_assert( ! is_wp_error( $preview ) && true === $preview['impact']['requires_confirmation'] && in_array( 'The field will be assigned a different profile role.', $preview['impact']['summary'], true ), 'A role change must require confirmation with its own summary.' );
	$updated = $env['service']->update_field( $env['key'], $patch, $rev, $sig, $preview['impact']['token'], 9, 'management-role-update-0001' );
	field_management_assert( ! is_wp_error( $updated ) && true === $updated['success'] && 'link.linkedin' === $env['configuration_store']->configuration['bindings'][ $env['key'] ]['semantic_role'], 'An update must persist a valid role.' );

	[ $rev2, $sig2, $def2 ] = field_management_tokens( $env['service'], $env['key'] );
	$omit = field_management_patch( $def2, 'Role retained', $env['policy'] );
	$preview2 = $env['service']->preview_update( $env['key'], $omit, $rev2, $sig2 );
	field_management_assert( ! is_wp_error( $preview2 ), 'An update without a role must preview.' );
	$kept = $env['service']->update_field( $env['key'], $omit, $rev2, $sig2, $preview2['impact']['token'], 9, 'management-role-retain-0001' );
	field_management_assert( ! is_wp_error( $kept ) && 'link.linkedin' === $env['configuration_store']->configuration['bindings'][ $env['key'] ]['semantic_role'], 'Leaving the role out of an update keeps the current role.' );

	[ $rev3, $sig3, $def3 ] = field_management_tokens( $env['service'], $env['key'] );
	$clear = field_management_patch( $def3, 'Role cleared', $env['policy'] );
	$clear['semantic_role'] = null;
	$preview3 = $env['service']->preview_update( $env['key'], $clear, $rev3, $sig3 );
	$cleared = $env['service']->update_field( $env['key'], $clear, $rev3, $sig3, $preview3['impact']['token'], 9, 'management-role-clear-0001' );
	field_management_assert( ! is_wp_error( $cleared ) && null === $env['configuration_store']->configuration['bindings'][ $env['key'] ]['semantic_role'], 'An explicit null role clears the current role.' );

	$non_url = field_management_environment();
	[ $non_url_rev, $non_url_sig, $non_url_def ] = field_management_tokens( $non_url['service'], $non_url['key'] );
	$non_url_patch = field_management_patch( $non_url_def, 'Not a URL', $non_url['policy'] );
	$non_url_patch['semantic_role'] = 'link.facebook';
	field_management_error( $non_url['service']->preview_update( $non_url['key'], $non_url_patch, $non_url_rev, $non_url_sig ), 'profile_management_invalid', 400 );
	field_management_assert( 0 === $non_url['native']->update_calls && 0 === $non_url['configuration_store']->write_count, 'A link role on a non-URL field is refused before writes.' );

	$unknown = field_management_environment( false, false, true );
	$unknown['native']->definitions[42]['native_type'] = 'url';
	[ $unknown_rev, $unknown_sig, $unknown_def ] = field_management_tokens( $unknown['service'], $unknown['key'] );
	$unknown_patch = field_management_patch( $unknown_def, 'Unknown link', $unknown['policy'] );
	$unknown_patch['semantic_role'] = 'link.tiktok';
	field_management_error( $unknown['service']->preview_update( $unknown['key'], $unknown_patch, $unknown_rev, $unknown_sig ), 'profile_management_invalid', 400 );
	field_management_assert( 0 === $unknown['native']->update_calls && 0 === $unknown['configuration_store']->write_count, 'An unknown link type is refused before writes.' );

	$create = field_management_environment( false, false, true );
	$configuration = $create['configuration_store']->configuration;
	$configuration['bindings'][ $create['key'] ]['semantic_role'] = 'country';
	$create['configuration_store']->replace_configuration( $configuration );
	[ $create_rev, $create_sig ] = field_management_tokens( $create['service'], $create['key'] );
	$duplicate_error = $create['service']->create_field( [
		'definition' => [ 'group_id' => 7, 'native_type' => 'url', 'name' => 'Website', 'description' => '', 'order' => 2, 'choices' => [] ],
		'policy' => field_management_policy(),
		'semantic_role' => 'country',
	], $create_rev, $create_sig, 9, 'management-role-duplicate-0001' );
	field_management_error( $duplicate_error, 'profile_management_invalid', 400 );
	field_management_assert( str_contains( $duplicate_error->get_error_message(), $create['key'] ) && 0 === $create['native']->create_calls && [] === $create['ledger']->records, 'A duplicate role names the field that already has it and creates nothing.' );

	$created = field_management_environment();
	[ $create_ok_rev, $create_ok_sig ] = field_management_tokens( $created['service'], $created['key'] );
	$created_result = $created['service']->create_field( [
		'definition' => [ 'group_id' => 7, 'native_type' => 'url', 'name' => 'LinkedIn profile', 'description' => '', 'order' => 2, 'choices' => [] ],
		'policy' => field_management_policy(),
		'semantic_role' => 'link.linkedin',
	], $create_ok_rev, $create_ok_sig, 9, 'management-role-create-0001' );
	field_management_assert( ! is_wp_error( $created_result ) && true === $created_result['success'] && 'link.linkedin' === $created['configuration_store']->configuration['bindings'][ $created_result['field_key'] ]['semantic_role'], 'Creation accepts a known link role on a URL field.' );

	$created_non_url = field_management_environment();
	[ $bad_rev, $bad_sig ] = field_management_tokens( $created_non_url['service'], $created_non_url['key'] );
	field_management_error( $created_non_url['service']->create_field( [
		'definition' => [ 'group_id' => 7, 'native_type' => 'textbox', 'name' => 'Not URL', 'description' => '', 'order' => 2, 'choices' => [] ],
		'policy' => field_management_policy(),
		'semantic_role' => 'link.linkedin',
	], $bad_rev, $bad_sig, 9, 'management-role-create-bad-0001' ), 'profile_management_invalid', 400 );
	field_management_assert( 0 === $created_non_url['native']->create_calls && [] === $created_non_url['ledger']->records, 'Creation refuses a link role on a non-URL field before creating it.' );
}

function field_management_test_summary_counts_unlocked_choices(): void {
	$database = new FieldManagementVisibilityDb();
	$GLOBALS['wpdb'] = $database;
	$sentences = [
		[ 0, false, null ],
		[ 1, false, '1 member has a different setting of their own for this field, from joining or from a choice. It will apply instead of the default.' ],
		[ 3, false, '3 members have a different setting of their own for this field, from joining or from a choice. It will apply instead of the default.' ],
		[ 3, true, 'Members may have a setting of their own for this field, from joining or from a choice. It will apply instead of the default. They could not be counted.' ],
	];
	foreach ( $sentences as [ $count, $fail, $sentence ] ) {
		$env = field_management_biography_environment();
		[ $configuration_revision, $native_signature, $definition ] = field_management_tokens( $env['service'], $env['key'] );
		$patch = field_management_visibility_patch( $definition, [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ] );
		$database->count = $count;
		$database->fail = $fail;
		$database->queries = 0;
		$preview = $env['service']->preview_update( $env['key'], $patch, $configuration_revision, $native_signature );
		field_management_assert( ! is_wp_error( $preview ) && true === $preview['compatible'], 'A biography visibility preview must succeed: ' . ( is_wp_error( $preview ) ? $preview->get_error_code() : '' ) );
		field_management_assert( 1 === $database->queries && 'bp_xprofile_visibility_levels' === ( $database->args[0] ?? null ) && count( array_filter( array_slice( $database->args, 1 ), static fn( string $pattern ): bool => str_contains( $pattern, 'i:42;' ) ) ) === 3, 'Unlocking must run one stored-choice count for field 42 and known levels.' );
		$summary = $preview['impact']['summary'];
		field_management_assert( in_array( 'The default profile visibility will change. Individual privacy choices are preserved.', $summary, true ), 'Unlocking must keep the existing visibility sentence.' );
		if ( null === $sentence ) {
			field_management_assert( ! in_array( 'Members may have a setting of their own for this field, from joining or from a choice. It will apply instead of the default. They could not be counted.', $summary, true ) && [] === array_filter( $summary, static fn( string $line ): bool => str_contains( $line, 'setting of their own' ) ), 'Zero stored choices must add no unlocked sentence.' );
		} else {
			field_management_assert( in_array( $sentence, $summary, true ), 'Unlocking must report the expected stored-choice sentence: ' . $sentence );
		}
		if ( 3 === $count && ! $fail ) {
			$result = $env['service']->update_field( $env['key'], $patch, $configuration_revision, $native_signature, $preview['impact']['token'], 9, 'management-biography-visibility-0001' );
			field_management_assert( ! is_wp_error( $result ) && 'allowed' === $env['native']->definitions[42]['visibility']['allow_custom_visibility'], 'A biography visibility change must save through the service.' );
		}
	}

	$disabled = field_management_biography_environment( [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ] );
	[ $revision, $native, $definition ] = field_management_tokens( $disabled['service'], $disabled['key'] );
	$database->count = 3;
	$database->fail = false;
	$database->queries = 0;
	$patch = field_management_visibility_patch( $definition, [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] );
	$preview = $disabled['service']->preview_update( $disabled['key'], $patch, $revision, $native );
	field_management_assert( ! is_wp_error( $preview ) && [] === array_filter( $preview['impact']['summary'], static fn( string $line ): bool => str_contains( $line, 'setting of their own' ) ) && 0 === $database->queries, 'Locking a field must add no unlocked sentence and run no count.' );

	$default = field_management_biography_environment( [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ] );
	[ $revision, $native, $definition ] = field_management_tokens( $default['service'], $default['key'] );
	$preview = $default['service']->preview_update( $default['key'], field_management_visibility_patch( $definition, [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ] ), $revision, $native );
	field_management_assert( ! is_wp_error( $preview ) && in_array( '3 members have a different setting of their own for this field, from joining or from a choice. It will apply instead of the default.', $preview['impact']['summary'], true ), 'A new default says how many members it does not reach.' );

	$unchanged = field_management_biography_environment( [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ], true );
	[ $revision, $native, $definition ] = field_management_tokens( $unchanged['service'], $unchanged['key'] );
	$database->queries = 0;
	$preview = $unchanged['service']->preview_update( $unchanged['key'], field_management_visibility_patch( $definition, $definition['visibility'] ), $revision, $native );
	field_management_assert( ! is_wp_error( $preview ) && [ 'No field settings will change.' ] === $preview['impact']['summary'] && 0 === $database->queries, 'An unchanged visibility setting must add no unlocked sentence and run no count.' );
}

function field_management_test_all(): void {
	$GLOBALS['bp'] = null;
	$GLOBALS['profile_foundation_member_types'] = [];
	$GLOBALS['field_management_visibility_levels'] = [
		'public' => [ 'id' => 'public', 'label' => 'Public' ],
		'adminsonly' => [ 'id' => 'adminsonly', 'label' => 'Administrators only' ],
	];
	$GLOBALS['field_management_member_types'] = [ 'registered-member' => (object) [ 'name' => 'registered-member', 'labels' => (object) [ 'singular_name' => 'Registered member' ] ] ];
	$GLOBALS['field_management_member_type_calls'] = [];
	field_management_test_read_preview_and_wrapper();
	field_management_test_choice_preview_native_defaults();
	field_management_test_native_registry_validation();
field_management_test_update_replay_and_conflict();
field_management_test_create_stable_binding();
field_management_test_choice_extension_merge_and_schema_upgrade();
	field_management_test_directory_impact_and_root_v3_preservation();
field_management_test_active_registration_guard_and_closed_update();
field_management_test_google_required_field_stays_open();
	field_management_test_atomic_rollback_and_admission();
	field_management_test_uncertain_rollback_and_safe_pre_effect_error();
	field_management_test_pre_effect_conflicts_and_protection();
	field_management_test_ledger_and_commit_uncertainty();
	field_management_test_database_lock_and_forbidden_query_bounds();
	field_management_test_catalogue_wrapper();
	field_management_test_semantic_roles();
	field_management_test_summary_counts_unlocked_choices();
}

if ( ! defined( 'IARF_FIELD_MANAGEMENT_FIXTURE_ONLY' ) ) {
	field_management_test_all();
	echo "profile field management service fixtures passed\n";
}
