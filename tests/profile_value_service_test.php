<?php

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}
$profile_value_service_missing_approval_mode = in_array( '--missing-approval', $argv ?? [], true );
$GLOBALS['profile_value_service_setter_behaviors'] = [];
$GLOBALS['profile_value_service_approval_result'] = true;
$GLOBALS['profile_value_service_capabilities'] = [];
$GLOBALS['profile_value_service_approval_calls'] = 0;
$GLOBALS['profile_value_service_capability_calls'] = [];

// The foundation fixture's conditional native setter is extended here so the
// service test can observe readback and native partial-failure behavior.
if ( ! function_exists( 'xprofile_set_field_data' ) ) {
	function xprofile_set_field_data( $field_id, $user_id, $value, $required = false ) {
		$GLOBALS['profile_foundation_setter_calls'][] = [ (int) $field_id, (int) $user_id, $value, (bool) $required ];
		$behavior = $GLOBALS['profile_value_service_setter_behaviors'][ (int) $field_id ] ?? [];
		if ( ! is_array( $behavior ) ) {
			$behavior = [];
		}
		if ( true !== ( $behavior['persist'] ?? true ) ) {
			return $behavior['result'] ?? true;
		}
		$stored_value = array_key_exists( 'stored_value', $behavior ) ? $behavior['stored_value'] : $value;
		if ( is_array( $stored_value ) ) {
			$stored_value = serialize( $stored_value );
		}
		$GLOBALS['profile_foundation_values'][ (int) $field_id ][ (int) $user_id ] = $stored_value;
		return $behavior['result'] ?? true;
	}
}

if ( ! $profile_value_service_missing_approval_mode ) {
	function iarf_rest_require_approved_user() {
		$GLOBALS['profile_value_service_approval_calls']++;
		return $GLOBALS['profile_value_service_approval_result'];
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ): bool {
		$GLOBALS['profile_value_service_capability_calls'][] = (string) $capability;
		return true === ( $GLOBALS['profile_value_service_capabilities'][ (string) $capability ] ?? false );
	}
}

define( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true );
require_once __DIR__ . '/profile_foundation_contract_test.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-value-service.php';

function profile_value_service_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function profile_value_service_is_error( $value, string $code, int $status, string $message ): WP_Error {
	profile_value_service_assert( is_wp_error( $value ), $message );
	profile_value_service_assert( $code === $value->get_error_code(), $message . ' (code)' );
	profile_value_service_assert( $status === ( $value->get_error_data()['status'] ?? null ), $message . ' (status)' );
	return $value;
}

function profile_value_service_bindings(): array {
	return [
		'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ],
		'profile.birth_date' => [ 'provider' => 'buddypress', 'field_id' => 2, 'semantic_role' => 'birth_date' ],
		'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'country' ],
		'profile.interests' => [ 'provider' => 'buddypress', 'field_id' => 4, 'semantic_role' => 'interests' ],
		'profile.count' => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => 'count' ],
		'profile.staff_phone' => [ 'provider' => 'buddypress', 'field_id' => 10, 'semantic_role' => 'staff_phone' ],
	];
}

function profile_value_service_policies(): array {
	return [
		'profile.name' => profile_foundation_policy(),
		'profile.birth_date' => profile_foundation_policy(),
		'profile.country' => profile_foundation_policy( [ 'retired_choices' => [ 'pl' ] ] ),
		'profile.interests' => profile_foundation_policy( [ 'retired_choices' => [ 'music' ] ] ),
		'profile.count' => profile_foundation_policy(),
		'profile.staff_phone' => profile_foundation_policy( [ 'edit_contexts' => [ 'admin' ] ] ),
	];
}

function profile_value_service_fixture(): array {
	profile_foundation_setup_native();
	$GLOBALS['profile_foundation_filters']['bp_xprofile_set_field_data_pre_validate'] = static function( $value, $field = null, $type_object = null ) {
		$hook = $GLOBALS['profile_value_service_validation_hook'] ?? null;
		return is_callable( $hook ) ? $hook( $value, $field, $type_object ) : $value;
	};
	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$config = profile_foundation_config( profile_value_service_bindings(), profile_value_service_policies() );
	$database->set_raw( json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	$adapter = new IARF_BuddyPress_Field_Adapter( $database );
	$store = new IARF_Profile_Configuration_Store( $database );
	$catalogue = new IARF_Profile_Field_Catalogue( $store, $adapter );
	$validator = new IARF_Profile_Value_Validator( $adapter );
	$service = new IARF_Profile_Value_Service( $catalogue, $adapter, $validator );
	$GLOBALS['profile_value_service_setter_behaviors'] = [];
	$GLOBALS['profile_value_service_approval_result'] = true;
	$GLOBALS['profile_value_service_capabilities'] = [];
	$GLOBALS['profile_value_service_approval_calls'] = 0;
	$GLOBALS['profile_value_service_capability_calls'] = [];
	$GLOBALS['profile_foundation_current_user'] = 1;
	$GLOBALS['profile_foundation_displayed_user_id'] = 0;
	return compact( 'database', 'adapter', 'store', 'catalogue', 'validator', 'service' );
}

function profile_value_service_reset_observations(): void {
	$GLOBALS['profile_foundation_raw_reads'] = [];
	$GLOBALS['profile_foundation_wp_reads'] = [];
	$GLOBALS['profile_foundation_setter_calls'] = [];
	$GLOBALS['profile_foundation_userdata_reads'] = 0;
	$GLOBALS['profile_foundation_current_user_reads'] = 0;
	$GLOBALS['profile_value_service_approval_calls'] = 0;
	$GLOBALS['profile_value_service_capability_calls'] = [];
}

function profile_value_service_tokens( array $fixture ): array {
	$snapshot = $fixture['catalogue']->snapshot();
	profile_value_service_assert( ! is_wp_error( $snapshot ), 'The fixture catalogue should produce a current snapshot.' );
	return [ $snapshot['catalogue_revision'], $snapshot['native_signature'] ];
}

function profile_value_service_test_missing_approval_child(): void {
	$fixture = profile_value_service_fixture();
	$GLOBALS['profile_foundation_current_user'] = 1;
	$result = $fixture['service']->update_values( 1, [ 'profile.name' => 'Changed' ] );
	profile_value_service_is_error( $result, 'profile_values_unavailable', 503, 'A missing central approval helper must fail closed.' );
	profile_value_service_assert( 0 === $GLOBALS['profile_foundation_userdata_reads'] && 0 === $fixture['database']->select_count && [] === $GLOBALS['profile_foundation_raw_reads'], 'Missing approval must be checked before target, catalogue, or private-value reads.' );
	echo "profile value service missing-approval fixture passed\n";
}

function profile_value_service_test_admission(): void {
	$fixture = profile_value_service_fixture();
	profile_value_service_reset_observations();
	$before = [ $fixture['database']->select_count, $GLOBALS['profile_foundation_userdata_reads'], count( $GLOBALS['profile_foundation_raw_reads'] ), count( $GLOBALS['profile_foundation_setter_calls'] ) ];
	new IARF_Profile_Value_Service( $fixture['catalogue'], $fixture['adapter'], $fixture['validator'] );
	profile_value_service_assert( $before === [ $fixture['database']->select_count, $GLOBALS['profile_foundation_userdata_reads'], count( $GLOBALS['profile_foundation_raw_reads'] ), count( $GLOBALS['profile_foundation_setter_calls'] ) ], 'Construction must perform no catalogue, target, or value I/O.' );

	$GLOBALS['profile_foundation_current_user'] = 0;
	$anonymous = $fixture['service']->update_values( 1, [ 'profile.name' => 'changed' ] );
	profile_value_service_is_error( $anonymous, 'rest_not_logged_in', 401, 'Anonymous callers must be rejected.' );
	profile_value_service_assert( 0 === $fixture['database']->select_count && 0 === $GLOBALS['profile_foundation_userdata_reads'] && [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_setter_calls'], 'Anonymous admission must precede target, catalogue, and private-value reads.' );

	$GLOBALS['profile_foundation_current_user'] = 1;
	$pending = new WP_Error( 'iarf_account_pending', 'Pending approval.', [ 'status' => 403 ] );
	$GLOBALS['profile_value_service_approval_result'] = $pending;
	profile_value_service_reset_observations();
	$pending_result = $fixture['service']->update_values( 1, [ 'profile.name' => 'changed' ] );
	profile_value_service_assert( $pending === $pending_result, 'The central approval error must pass through unchanged.' );
	profile_value_service_assert( 0 === $fixture['database']->select_count && 0 === $GLOBALS['profile_foundation_userdata_reads'] && [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_setter_calls'], 'Pending approval must precede target, catalogue, and private-value reads.' );

	$GLOBALS['profile_value_service_approval_result'] = true;
	$GLOBALS['profile_foundation_current_user'] = 3;
	profile_value_service_reset_observations();
	$peer = $fixture['service']->update_values( 1, [ 'profile.name' => 'changed' ] );
	profile_value_service_is_error( $peer, 'rest_forbidden', 403, 'A peer without moderator capability must be rejected.' );
	profile_value_service_assert( 0 === $fixture['database']->select_count && 0 === $GLOBALS['profile_foundation_userdata_reads'] && [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_setter_calls'], 'A forbidden peer must not trigger target, catalogue, or private-value reads.' );

	$GLOBALS['profile_foundation_current_user'] = 9;
	$GLOBALS['profile_value_service_capabilities'] = [ 'manage_options' => true ];
	profile_value_service_reset_observations();
	$missing_owner = $fixture['service']->update_values( 99, [ 'profile.name' => 'changed' ] );
	profile_value_service_is_error( $missing_owner, 'profile_owner_unavailable', 404, 'A missing target account must be unavailable.' );
	profile_value_service_assert( 1 === $GLOBALS['profile_foundation_userdata_reads'] && 0 === $fixture['database']->select_count && [] === $GLOBALS['profile_foundation_raw_reads'], 'A missing target must be checked after moderator admission and before catalogue or value reads.' );
}

function profile_value_service_test_context_and_applicability(): void {
	$fixture = profile_value_service_fixture();
	$GLOBALS['profile_foundation_current_user'] = 2;
	profile_value_service_reset_observations();
	$owner_admin_only = $fixture['service']->update_values( 2, [ 'profile.staff_phone' => '456' ] );
	profile_value_service_is_error( $owner_admin_only, 'profile_values_invalid', 400, 'Ordinary owners must use profile context.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_setter_calls'], 'A field outside owner context must be rejected before value reads.' );

	$GLOBALS['profile_foundation_current_user'] = 9;
	$GLOBALS['profile_value_service_capabilities'] = [ 'bp_moderate' => true ];
	profile_value_service_reset_observations();
	$moderator = $fixture['service']->update_values( 2, [ 'profile.staff_phone' => '456' ] );
	profile_value_service_assert( is_array( $moderator ) && true === $moderator['success'], 'Moderators must use admin context for an applicable target field.' );
	profile_value_service_assert( 1 === count( $GLOBALS['profile_foundation_setter_calls'] ) && 10 === $GLOBALS['profile_foundation_setter_calls'][0][0] && 2 === $GLOBALS['profile_foundation_setter_calls'][0][1], 'Native writes must use the resolved field ID and requested target owner.' );

	$GLOBALS['profile_value_service_capabilities'] = [ 'manage_options' => true ];
	$administrator = $fixture['service']->update_values( 2, [ 'profile.staff_phone' => '789' ] );
	profile_value_service_assert( is_array( $administrator ) && true === $administrator['success'], 'Administrators must also use admin context for an applicable target field.' );

	$GLOBALS['profile_foundation_current_user'] = 9;
	$GLOBALS['profile_foundation_member_types'][3] = [];
	profile_value_service_reset_observations();
	$wrong_member_type = $fixture['service']->update_values( 3, [ 'profile.staff_phone' => '789' ] );
	profile_value_service_is_error( $wrong_member_type, 'profile_values_invalid', 400, 'A native field restricted to staff must not apply to an untyped target.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_setter_calls'], 'An inapplicable native field must be rejected before value reads.' );
}

function profile_value_service_test_mapping_and_tokens(): void {
	$fixture = profile_value_service_fixture();
	[$catalogue_revision, $native_signature] = profile_value_service_tokens( $fixture );
	$invalid_patches = [
		[],
		[ 'email' => 'private-secret' ],
		[ 'buddypress.2.22' => 'child' ],
		[ '01' => 'noncanonical' ],
		[ '1.0' => 'noncanonical' ],
		[ '1e0' => 'noncanonical' ],
		[ '+1' => 'noncanonical' ],
		[ 0 => 'zero' ],
		[ 999 => 'unknown-id' ],
		[ 1 => 'duplicate-a', 'profile.name' => 'duplicate-b' ],
	];
	foreach ( $invalid_patches as $patch ) {
		profile_value_service_reset_observations();
		$error = $fixture['service']->update_values( 1, $patch );
		$invalid = profile_value_service_is_error( $error, 'profile_values_invalid', 400, 'Malformed profile patches must be rejected.' );
		profile_value_service_assert( 'This field is unavailable.' === ( $invalid->get_error_data()['errors']['fields'] ?? null ), 'Malformed patches must use the static field error.' );
		profile_value_service_assert( 'profile_field_unavailable' === ( $invalid->get_error_data()['codes']['fields'] ?? null ), 'Malformed patches carry the field code beside the sentence.' );
		profile_value_service_assert( [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_setter_calls'], 'Malformed patches must not read values or call setters.' );
		profile_value_service_assert( ! str_contains( serialize( $invalid->get_error_data() ), 'private-secret' ), 'Error data must not include submitted values.' );
	}

	$too_many = [];
	for ( $index = 0; $index < 129; $index++ ) {
		$too_many[ 'unknown.' . $index ] = 'x';
	}
	profile_value_service_is_error( $fixture['service']->update_values( 1, $too_many ), 'profile_values_invalid', 400, 'Patches over 128 entries must be rejected.' );

	profile_value_service_is_error( $fixture['service']->update_values( 1, [ 'profile.name' => 'x' ], $catalogue_revision, null ), 'profile_values_invalid', 400, 'One-sided revision tokens must be rejected.' );
	profile_value_service_is_error( $fixture['service']->update_values( 1, [ 'profile.name' => 'x' ], strtoupper( $catalogue_revision ), $native_signature ), 'profile_values_invalid', 400, 'Revision tokens must be exact lowercase SHA-256 strings.' );
	profile_value_service_reset_observations();
	profile_value_service_is_error( $fixture['service']->update_values( 1, [ 'profile.name' => 'x' ], str_repeat( 'a', 64 ), $native_signature ), 'profile_values_conflict', 409, 'Stale initial tokens must conflict.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_setter_calls'], 'Stale tokens must conflict before private reads and setters.' );

	profile_value_service_reset_observations();
	$canonical_numeric = $fixture['service']->update_values( 1, [ 1 => 'Canonical numeric key' ], $catalogue_revision, $native_signature );
	profile_value_service_assert( is_array( $canonical_numeric ) && true === $canonical_numeric['success'], 'Canonical positive numeric root IDs must remain accepted.' );
	profile_value_service_assert( [ 1 ] === array_column( $GLOBALS['profile_foundation_setter_calls'], 0 ), 'Numeric caller keys must resolve to native root IDs.' );
}

function profile_value_service_test_validation_and_retired_choices(): void {
	$fixture = profile_value_service_fixture();
	profile_value_service_reset_observations();
	$invalid_patch = $fixture['service']->update_values( 1, [ 'profile.name' => 'would be valid', 'profile.birth_date' => '2024-02-30' ] );
	$invalid = profile_value_service_is_error( $invalid_patch, 'profile_values_invalid', 400, 'A field validation error must reject the complete patch.' );
	profile_value_service_assert( isset( $invalid->get_error_data()['errors']['profile.birth_date'] ) && [] === $GLOBALS['profile_foundation_setter_calls'], 'Whole-patch validation must finish before the first setter.' );

	profile_value_service_reset_observations();
	$required_clear = $fixture['service']->update_values( 1, [ 'profile.count' => null ] );
	profile_value_service_is_error( $required_clear, 'profile_values_invalid', 400, 'A supplied native-required clear must fail.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_setter_calls'], 'A required clear must not call a setter.' );

	profile_value_service_reset_observations();
	$omitted_required = $fixture['service']->update_values( 1, [ 'profile.name' => 'Required historical fields are untouched' ] );
	profile_value_service_assert( is_array( $omitted_required ) && true === $omitted_required['success'], 'An omitted historical required field must remain unchanged.' );
	profile_value_service_assert( '0' === $GLOBALS['profile_foundation_values'][5][1], 'An omitted required field must preserve its prior value.' );

	profile_value_service_reset_observations();
	$valid_date_and_zero = $fixture['service']->update_values( 1, [ 'profile.birth_date' => '2024-02-29', 'profile.count' => 0 ] );
	profile_value_service_assert( is_array( $valid_date_and_zero ) && true === $valid_date_and_zero['success'], 'A valid leap date and numeric zero must survive validation and storage.' );
	profile_value_service_assert( '2024-02-29 00:00:00' === $GLOBALS['profile_foundation_values'][2][1] && '0' === $GLOBALS['profile_foundation_values'][5][1], 'Date and zero writes must use canonical native values.' );

	profile_value_service_reset_observations();
	$retained_single = $fixture['service']->update_values( 1, [ 'profile.country' => 'pl' ] );
	profile_value_service_assert( is_array( $retained_single ) && true === $retained_single['success'] && [ 'profile.country' ] === $retained_single['skipped'], 'An existing retired single selection may be retained without a setter.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_setter_calls'], 'An unchanged retired selection must not call a setter.' );

	$GLOBALS['profile_foundation_values'][3][2] = 'nl';
	$GLOBALS['profile_foundation_values'][4][2] = serialize( [ 'reading' ] );
	$GLOBALS['profile_foundation_current_user'] = 2;
	profile_value_service_reset_observations();
	$new_retired_single = $fixture['service']->update_values( 2, [ 'profile.country' => 'pl' ] );
	profile_value_service_is_error( $new_retired_single, 'profile_values_invalid', 400, 'A newly selected retired single choice must fail.' );
	$new_retired_multi = $fixture['service']->update_values( 2, [ 'profile.interests' => [ 'music' ] ] );
	profile_value_service_is_error( $new_retired_multi, 'profile_values_invalid', 400, 'A newly selected retired multiple choice must fail.' );
	$unknown_choice = $fixture['service']->update_values( 2, [ 'profile.country' => 'mars' ] );
	profile_value_service_is_error( $unknown_choice, 'profile_values_invalid', 400, 'An unknown native choice must fail.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_setter_calls'], 'New retired selections must fail before writes.' );
}

function profile_value_service_test_snapshot_races(): void {
	$fixture = profile_value_service_fixture();
	$GLOBALS['profile_value_service_validation_hook'] = static function( $value ) {
		$GLOBALS['profile_foundation_fields'][1]->can_delete = '0';
		return $value;
	};
	profile_value_service_reset_observations();
	$definition_race = $fixture['service']->update_values( 1, [ 'profile.name' => 'changed' ] );
	$GLOBALS['profile_value_service_validation_hook'] = null;
	profile_value_service_is_error( $definition_race, 'profile_values_conflict', 409, 'A native definition change during validation must conflict.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_setter_calls'], 'A definition race must prevent all setters.' );

	$fixture = profile_value_service_fixture();
	$changed_config = profile_foundation_config( profile_value_service_bindings(), profile_value_service_policies() );
	$changed_config['policies']['profile.name']['enabled'] = false;
	$GLOBALS['profile_value_service_validation_hook'] = static function( $value ) use ( $fixture, $changed_config ) {
		$fixture['database']->set_raw( json_encode( $changed_config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		return $value;
	};
	profile_value_service_reset_observations();
	$policy_race = $fixture['service']->update_values( 1, [ 'profile.name' => 'changed' ] );
	$GLOBALS['profile_value_service_validation_hook'] = null;
	profile_value_service_is_error( $policy_race, 'profile_values_conflict', 409, 'A policy change during validation must conflict.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_setter_calls'], 'A policy race must prevent all setters.' );
}

function profile_value_service_test_storage_retry_and_invariants(): void {
	$fixture = profile_value_service_fixture();
	[$catalogue_revision, $native_signature] = profile_value_service_tokens( $fixture );
	profile_value_service_reset_observations();
	$saved = $fixture['service']->update_values(
		1,
		[
			'profile.name' => 'Updated name',
			'profile.birth_date' => '2024-02-29',
			'profile.country' => 'pl',
			'profile.interests' => [ 'music', 'reading' ],
			'profile.count' => 0,
		],
		$catalogue_revision,
		$native_signature
	);
	profile_value_service_assert( is_array( $saved ) && true === $saved['success'] && 'saved' === $saved['status'] && false === $saved['recoverable'], 'A fully verified patch must report a complete save.' );
	profile_value_service_assert( [ 'profile.name', 'profile.birth_date', 'profile.country', 'profile.interests', 'profile.count' ] === $saved['persisted'], 'Verified stable keys must retain submission order.' );
	profile_value_service_assert( [ 'profile.birth_date', 'profile.country', 'profile.interests', 'profile.count' ] === $saved['skipped'], 'Equivalent date, retired choice, multi-choice set and zero values must skip setters.' );
	profile_value_service_assert( [ 1 ] === array_column( $GLOBALS['profile_foundation_setter_calls'], 0 ), 'Only a changed field may call the setter.' );
	profile_value_service_assert( 'Updated name' === $fixture['adapter']->read_value( 1, 1 ), 'Successful writes must be confirmed through canonical readback.' );
	profile_value_service_assert( 1 === $GLOBALS['profile_foundation_current_user'] && 0 === $GLOBALS['profile_foundation_displayed_user_id'], 'Saving must preserve actor and displayed-user state.' );
	profile_value_service_assert( 0 === $fixture['database']->update_count && 0 === $fixture['database']->insert_count && [] === $GLOBALS['profile_foundation_actions'], 'Value saves must not write configuration or unrelated WordPress state.' );

	$fixture = profile_value_service_fixture();
	$GLOBALS['profile_foundation_values'][5][1] = '9007199254740992';
	profile_value_service_reset_observations();
	$distinct_large_integer = $fixture['service']->update_values( 1, [ 'profile.count' => '9007199254740993' ] );
	profile_value_service_assert( is_array( $distinct_large_integer ) && true === $distinct_large_integer['success'] && [ 'profile.count' ] === $distinct_large_integer['persisted'], 'Distinct large integer strings must not compare equal through floating-point rounding.' );
	profile_value_service_assert( [ 5 ] === array_column( $GLOBALS['profile_foundation_setter_calls'], 0 ) && '9007199254740993' === $GLOBALS['profile_foundation_values'][5][1], 'A distinct large integer request must call the native setter and preserve the requested value.' );

	$fixture = profile_value_service_fixture();
	$GLOBALS['profile_foundation_values'][5][1] = '1.00';
	profile_value_service_reset_observations();
	$equivalent_decimal = $fixture['service']->update_values( 1, [ 'profile.count' => '1e0' ] );
	profile_value_service_assert( is_array( $equivalent_decimal ) && true === $equivalent_decimal['success'] && [ 'profile.count' ] === $equivalent_decimal['skipped'], 'Equivalent decimal and exponent forms accepted by Native must skip storage.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_setter_calls'], 'An equivalent numeric representation must not call the native setter.' );

	$fixture = profile_value_service_fixture();
	$GLOBALS['profile_foundation_values'][5][1] = '-0.0';
	profile_value_service_reset_observations();
	$negative_zero = $fixture['service']->update_values( 1, [ 'profile.count' => 0 ] );
	profile_value_service_assert( is_array( $negative_zero ) && true === $negative_zero['success'] && [ 'profile.count' ] === $negative_zero['skipped'], 'Negative zero and zero must compare as the same numeric value.' );
	profile_value_service_assert( [] === $GLOBALS['profile_foundation_setter_calls'], 'Negative zero equivalence must not call the native setter.' );

	$fixture = profile_value_service_fixture();
	$GLOBALS['profile_value_service_setter_behaviors'] = [ 2 => [ 'result' => false, 'persist' => false ] ];
	$partial = $fixture['service']->update_values( 1, [ 'profile.name' => 'first', 'profile.birth_date' => '2025-01-02', 'profile.country' => 'nl' ] );
	profile_value_service_assert( is_array( $partial ) && false === $partial['success'] && 'partial_failure' === $partial['status'] && true === $partial['recoverable'], 'A stopped write sequence must report a recoverable partial failure.' );
	profile_value_service_assert( [ 'profile.name' ] === $partial['persisted'] && [ 'profile.birth_date' ] === $partial['failed'] && [ 'profile.country' ] === $partial['pending'], 'Partial results must distinguish persisted, failed, and pending fields.' );
	profile_value_service_assert( [ 2, 3 ] === $partial['errors'] && [ 1 ] === $partial['updated'] && [ 1, 2 ] === array_column( $GLOBALS['profile_foundation_setter_calls'], 0 ), 'Partial results must report native IDs and stop after the first failed field.' );

	$fixture = profile_value_service_fixture();
	$GLOBALS['profile_value_service_setter_behaviors'] = [ 1 => [ 'result' => false, 'persist' => true ] ];
	$reported_failure = $fixture['service']->update_values( 1, [ 'profile.name' => 'persisted despite false', 'profile.birth_date' => '2025-01-02' ] );
	profile_value_service_assert( is_array( $reported_failure ) && [ 'profile.name' ] === $reported_failure['persisted'] && [ 'profile.name' ] === $reported_failure['failed'] && [ 'profile.birth_date' ] === $reported_failure['pending'], 'A false setter result must remain a failure even when readback verifies persistence.' );
	profile_value_service_assert( 'persisted despite false' === $fixture['adapter']->read_value( 1, 1 ), 'Readback must record a value persisted by a setter that reported failure.' );

	$GLOBALS['profile_value_service_setter_behaviors'] = [];
	$GLOBALS['profile_foundation_setter_calls'] = [];
	$retry = $fixture['service']->update_values( 1, [ 'profile.name' => 'persisted despite false', 'profile.birth_date' => '2025-01-02' ] );
	profile_value_service_assert( is_array( $retry ) && true === $retry['success'] && [ 'profile.name' ] === $retry['skipped'], 'An explicit retry must skip a value verified after a reported setter failure.' );
	profile_value_service_assert( [ 2 ] === array_column( $GLOBALS['profile_foundation_setter_calls'], 0 ), 'Retry must write only the remaining field.' );

	$fixture = profile_value_service_fixture();
	$GLOBALS['profile_value_service_setter_behaviors'] = [ 1 => [ 'result' => true, 'persist' => true, 'stored_value' => 'wrong' ] ];
	$wrong_readback = $fixture['service']->update_values( 1, [ 'profile.name' => 'requested', 'profile.birth_date' => '2025-01-02' ] );
	profile_value_service_assert( is_array( $wrong_readback ) && false === $wrong_readback['success'] && 'partial_failure' === $wrong_readback['status'] && [ 'profile.name' ] === $wrong_readback['failed'] && [ 'profile.birth_date' ] === $wrong_readback['pending'], 'A successful setter with mismatched readback must stop the patch as a partial failure.' );
	profile_value_service_assert( [] === $wrong_readback['persisted'] && [ 1, 2 ] === $wrong_readback['errors'] && [ 1 ] === array_column( $GLOBALS['profile_foundation_setter_calls'], 0 ), 'A mismatched readback must not be reported as persisted or allow later setters.' );
}

function profile_value_service_test_missing_approval_helper(): void {
	if ( ! function_exists( 'proc_open' ) ) {
		profile_value_service_assert( false, 'The CLI runtime must support a child process to verify missing-helper admission.' );
	}
	$process = proc_open(
		[ PHP_BINARY, __FILE__, '--missing-approval' ],
		[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
		$pipes
	);
	profile_value_service_assert( is_resource( $process ), 'The missing-approval child fixture must start.' );
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$status = proc_close( $process );
	profile_value_service_assert( 0 === $status && is_string( $stdout ) && str_contains( $stdout, 'missing-approval fixture passed' ), 'The missing-approval child fixture must pass.' . ( is_string( $stderr ) ? ' ' . $stderr : '' ) );
}

if ( $profile_value_service_missing_approval_mode ) {
	profile_value_service_test_missing_approval_child();
	return;
}

profile_value_service_test_admission();
profile_value_service_test_context_and_applicability();
profile_value_service_test_mapping_and_tokens();
profile_value_service_test_validation_and_retired_choices();
profile_value_service_test_snapshot_races();
profile_value_service_test_storage_retry_and_invariants();
profile_value_service_test_missing_approval_helper();
echo "profile value service fixtures passed\n";
