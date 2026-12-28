<?php

define( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true );
require_once __DIR__ . '/profile_foundation_contract_test.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-projection-service.php';

function profile_projection_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function profile_projection_error( $value, string $message ): WP_Error {
	profile_projection_assert( is_wp_error( $value ), $message );
	profile_projection_assert( 'profile_projection_unavailable' === $value->get_error_code(), $message . ' (code)' );
	profile_projection_assert( 'Profile fields are unavailable. Please reload the profile.' === $value->get_error_message(), $message . ' (message)' );
	profile_projection_assert( 503 === ( $value->get_error_data()['status'] ?? null ), $message . ' (status)' );
	profile_projection_assert( ! str_contains( serialize( [ $value->get_error_message(), $value->get_error_data() ] ), 'projection-private-sentinel' ), $message . ' (no input values)' );
	return $value;
}

function profile_projection_bindings(): array {
	return [
		'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ],
		'profile.birth_date' => [ 'provider' => 'buddypress', 'field_id' => 2, 'semantic_role' => 'birth_date' ],
		'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'country' ],
		'profile.interests' => [ 'provider' => 'buddypress', 'field_id' => 4, 'semantic_role' => 'interests' ],
		'profile.count' => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => 'count' ],
		'profile.staff_phone' => [ 'provider' => 'buddypress', 'field_id' => 10, 'semantic_role' => 'staff_phone' ],
	];
}

function profile_projection_policies(): array {
	return [
		'profile.name' => profile_foundation_policy(),
		'profile.birth_date' => profile_foundation_policy(),
		'profile.country' => profile_foundation_policy( [ 'archived' => true, 'retired_choices' => [ 'pl' ] ] ),
		'profile.interests' => profile_foundation_policy( [ 'retired_choices' => [ 'music' ] ] ),
		'profile.count' => profile_foundation_policy(),
		'profile.staff_phone' => profile_foundation_policy(),
	];
}

function profile_projection_fixture( array $policy_overrides = [] ): array {
	profile_foundation_setup_native();
	$database = new ProfileFoundationDatabase();
	$policies = profile_projection_policies();
	foreach ( $policy_overrides as $field_key => $policy ) {
		$policies[ $field_key ] = array_replace( $policies[ $field_key ] ?? profile_foundation_policy(), $policy );
	}
	$config = profile_foundation_config( profile_projection_bindings(), $policies );
	foreach ( $policy_overrides as $policy ) {
		if ( [] !== array_intersect( [ 'choice_source', 'choice_labels', 'presentation' ], array_keys( $policy ) ) ) {
			$config['schema_version'] = 2;
			break;
		}
	}
	$database->set_raw( json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	$GLOBALS['profile_foundation_native_database'] = $database;
	$adapter = new IARF_BuddyPress_Field_Adapter( $database );
	$store = new IARF_Profile_Configuration_Store( $database );
	$catalogue = new IARF_Profile_Field_Catalogue( $store, $adapter );
	$before = [
		$database->select_count,
		$database->root_field_query_count,
		$database->field_meta_query_count,
		$database->choice_query_count,
		$GLOBALS['profile_foundation_raw_reads'],
		$GLOBALS['profile_foundation_wp_reads'],
		$GLOBALS['profile_foundation_setter_calls'],
		$GLOBALS['profile_foundation_actions'],
	];
	$service = new IARF_Profile_Projection_Service( $catalogue );
	$after = [
		$database->select_count,
		$database->root_field_query_count,
		$database->field_meta_query_count,
		$database->choice_query_count,
		$GLOBALS['profile_foundation_raw_reads'],
		$GLOBALS['profile_foundation_wp_reads'],
		$GLOBALS['profile_foundation_setter_calls'],
		$GLOBALS['profile_foundation_actions'],
	];
	profile_projection_assert( $before === $after, 'Construction must perform no snapshot, value, setter, option or action I/O.' );
	return compact( 'database', 'adapter', 'store', 'catalogue', 'service' );
}

function profile_projection_input_groups(): array {
	return [
		[
			'id' => 50,
			'name' => 'First supplied group',
			'fields' => [
				[ 'id' => 1, 'name' => 'Renamed display label', 'type' => 'textbox', 'value' => 0, 'raw_value' => null, 'is_required' => true ],
				[ 'id' => 2, 'name' => 'Birth label', 'type' => 'datebox', 'value' => null, 'raw_value' => [ 'date' => null ], 'is_required' => true ],
				[ 'id' => 3, 'name' => 'Country label', 'type' => 'selectbox', 'value' => [ 'pl', 'nl' ], 'raw_value' => [ 'native' => [ 'pl', 'nl' ] ], 'options' => [ (object) [ 'id' => 999, 'name' => 'Old choice' ] ] ],
				[ 'id' => 4, 'name' => 'Interest label', 'type' => 'multiselectbox', 'value' => [ 'reading' ], 'raw_value' => null, 'options' => [ 'stale choices' ] ],
				[ 'id' => 8, 'name' => 'Legacy label', 'type' => 'future-type', 'value' => 'legacy', 'raw_value' => [ 'legacy' => true ] ],
				[ 'id' => 10, 'name' => 'Staff phone label', 'type' => 'telephone', 'value' => '123', 'raw_value' => null ],
				[ 'id' => 999, 'name' => 'Unknown label', 'type' => 'textbox', 'field_key' => 'stale.key', 'semantic_role' => 'stale_role', 'value_kind' => 'text', 'editable' => true, 'value' => 'projection-private-sentinel', 'raw_value' => [ 'kept' => true ], 'options' => [ 'keep existing option data' ] ],
			],
		],
		[
			'id' => 40,
			'name' => 'Second supplied group',
			'fields' => [
				[ 'id' => 5, 'name' => 'Count label', 'type' => 'number', 'value' => 0, 'raw_value' => 0 ],
				[ 'id' => 6, 'name' => 'Biography label', 'type' => 'wp-biography', 'value' => [ 'retained' ], 'raw_value' => null ],
			],
		],
	];
}

function profile_projection_assert_one_snapshot( array $fixture ): void {
	profile_projection_assert( 1 === $fixture['database']->select_count, 'A projection operation must read configuration once.' );
	profile_projection_assert( 1 === $fixture['database']->root_field_query_count && 1 === $fixture['database']->field_meta_query_count && 1 === $fixture['database']->choice_query_count, 'A projection operation must take exactly one native catalogue snapshot.' );
}

function profile_projection_assert_no_value_io( array $fixture ): void {
	profile_projection_assert( [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_wp_reads'], 'Projection must not call member-value getters.' );
	profile_projection_assert( [] === $GLOBALS['profile_foundation_setter_calls'], 'Projection must not call native setters.' );
	profile_projection_assert( 0 === $fixture['database']->update_count && 0 === $fixture['database']->insert_count && [] === $GLOBALS['profile_foundation_actions'], 'Projection must not write options or fire actions.' );
	profile_projection_assert( 0 === $GLOBALS['profile_foundation_current_user'] && 0 === $GLOBALS['profile_foundation_displayed_user_id'], 'Projection must not impersonate an actor or change displayed-user state.' );
}

function profile_projection_test_private_metadata_and_preservation(): void {
	$fixture = profile_projection_fixture();
	$groups = profile_projection_input_groups();
	$result = $fixture['service']->project_visible_groups( $groups, 2, 'profile' );
	profile_projection_assert( is_array( $result ) && [ 'groups', 'catalogue_revision', 'native_signature', 'semantics_managed' ] === array_keys( $result ), 'Projection must return only the documented envelope.' );
	profile_projection_assert( true === $result['semantics_managed'], 'Configured roles must make profile semantics authoritative.' );
	profile_projection_assert( [ 50, 40 ] === array_column( $result['groups'], 'id' ) && [ [ 1, 2, 4, 8, 10, 999 ], [ 5, 6 ] ] === array_map( static fn( $group ) => array_column( $group['fields'], 'id' ), $result['groups'] ), 'Projection must preserve the provided group and field order, leaving out only the archived field.' );
	profile_projection_assert( array_is_list( $result['groups'][0]['fields'] ), 'Leaving a field out must not leave a gap in the field list.' );

	$fields = [];
	foreach ( $result['groups'] as $group ) {
		foreach ( $group['fields'] as $field ) {
			$fields[ $field['id'] ] = $field;
		}
	}
	profile_projection_assert( 'Renamed display label' === $fields[1]['name'] && 'profile.name' === $fields[1]['field_key'] && 'display_name' === $fields[1]['semantic_role'] && 'text' === $fields[1]['value_kind'], 'Stable keys and configured roles must survive a renamed input label.' );
	profile_projection_assert( 0 === $fields[1]['value'] && null === $fields[1]['raw_value'] && null === $fields[2]['value'] && [ 'date' => null ] === $fields[2]['raw_value'], 'Projection must preserve zero, null and raw values exactly.' );
	profile_projection_assert( [ 'reading' ] === $fields[4]['value'] && null === $fields[4]['raw_value'], 'Projection must preserve list and raw values exactly.' );
	profile_projection_assert( false === $fields[4]['archived'] && true === $fields[4]['editable'] && true === $fields[4]['applicable'] && [ 'format' => 'native' ] === $fields[4]['validation'], 'Private metadata must report the current archived, applicability and validation policy.' );
	profile_projection_assert( [ [ 'id' => 41, 'name' => 'reading' ], [ 'id' => 42, 'name' => 'music' ] ] === $fields[4]['options'] && [ 'music' ] === $fields[4]['retired_choices'], 'Multi-choice options and retired values must retain their current Native and policy order.' );
	profile_projection_assert( false === $fields[8]['editable'] && null === $fields[8]['value_kind'] && 'future-type' === $fields[8]['type'], 'Unsupported native fields must remain readable and non-editable without replacing their native type.' );
	profile_projection_assert( true === $fields[10]['editable'] && true === $fields[10]['applicable'], 'A profile field restricted to the target member type must be editable for that explicit owner.' );
	profile_projection_assert( 'buddypress.6' === $fields[6]['field_key'] && null === $fields[6]['semantic_role'] && 'textarea' === $fields[6]['value_kind'], 'Unbound roots must receive their catalogue numeric-fallback key.' );
	profile_projection_assert( null === $fields[999]['field_key'] && null === $fields[999]['semantic_role'] && null === $fields[999]['value_kind'] && false === $fields[999]['editable'], 'Unknown roots must remain unbound and non-editable.' );
	profile_projection_assert( 'projection-private-sentinel' === $fields[999]['value'] && [ 'kept' => true ] === $fields[999]['raw_value'] && [ 'keep existing option data' ] === $fields[999]['options'], 'Unknown-root values and existing metadata must be preserved.' );
	profile_projection_assert( 'saved' !== ( $fields[1]['status'] ?? null ) && ! array_key_exists( 'member_types', $fields[1] ) && ! array_key_exists( 'policy', $fields[1] ), 'Projection must not add administrative source metadata.' );
	profile_projection_assert( is_string( $result['catalogue_revision'] ) && is_string( $result['native_signature'] ), 'The private projection envelope must carry both current snapshot tokens.' );
	profile_projection_assert_one_snapshot( $fixture );
	profile_projection_assert_no_value_io( $fixture );
}

function profile_projection_test_public_metadata_boundary(): void {
	$fixture = profile_projection_fixture( [ 'profile.country' => [ 'archived' => false ] ] );
	$groups = [
		[ 'id' => 8, 'name' => 'Public group', 'fields' => [
			[ 'id' => 1, 'name' => 'Public renamed name', 'type' => 'textbox', 'value' => 0 ],
			[ 'id' => 3, 'name' => 'Public country', 'type' => 'selectbox', 'value' => [ 'pl' ], 'raw_value' => null ],
		] ],
	];
	$result = $fixture['service']->project_visible_groups( $groups, 1, 'public' );
	profile_projection_assert( is_array( $result ) && [ 'groups', 'catalogue_revision', 'native_signature', 'semantics_managed' ] === array_keys( $result ), 'Public projection must use the same exact envelope.' );
	profile_projection_assert( true === $result['semantics_managed'], 'Public semantic authority must not depend on which fields are visible.' );
	$public_fields = $result['groups'][0]['fields'];
	profile_projection_assert( [ 1, 3 ] === array_column( $public_fields, 'id' ) && 'profile.name' === $public_fields[0]['field_key'] && 'display_name' === $public_fields[0]['semantic_role'] && 'text' === $public_fields[0]['value_kind'], 'Public fields may receive stable identity, role and supported kind.' );
	foreach ( $public_fields as $field ) {
		foreach ( [ 'editable', 'archived', 'applicable', 'validation', 'retired_choices', 'options', 'member_types', 'policy' ] as $private_key ) {
			profile_projection_assert( ! array_key_exists( $private_key, $field ), 'Public projection must not add private field metadata.' );
		}
	}
	profile_projection_assert( 0 === $public_fields[0]['value'] && [ 'pl' ] === $public_fields[1]['value'] && null === $public_fields[1]['raw_value'], 'Public projection must preserve existing values.' );
	profile_projection_assert_one_snapshot( $fixture );
	profile_projection_assert_no_value_io( $fixture );
}

function profile_projection_test_choice_storage_values_labels_and_presentation(): void {
	$fixture = profile_projection_fixture( [ 'profile.country' => [
		'archived' => false,
		'retired_choices' => [],
		'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'pl', 'label' => 'Polish name' ] ] ],
		'choice_labels' => [ [ 'value' => 'pl', 'label' => 'Poland' ] ],
		'presentation' => [ 'widget' => 'select', 'width' => 'half' ],
	] ] );
	$result = $fixture['service']->project_visible_groups( [ [ 'id' => 8, 'name' => 'Profile', 'fields' => [ [ 'id' => 3, 'name' => 'Country', 'type' => 'selectbox', 'value' => 'pl' ] ] ] ], 1, 'profile' );
	profile_projection_assert( is_array( $result ), 'A private profile projection must accept a validated choice policy.' );
	$field = $result['groups'][0]['fields'][0];
	profile_projection_assert( [ [ 'id' => 31, 'name' => 'Poland', 'value' => 'pl' ] ] === $field['options'], 'Profile options must expose the configured label and retain the exact storage value separately.' );
	profile_projection_assert( [ 'widget' => 'select', 'width' => 'half' ] === $field['presentation'], 'Private profile metadata must carry the configured widget and width.' );
	profile_projection_assert_one_snapshot( $fixture );
	profile_projection_assert_no_value_io( $fixture );
}

function profile_projection_test_admin_target_and_applicability(): void {
	$fixture = profile_projection_fixture();
	$groups = [ [ 'id' => 1, 'name' => 'Admin target', 'fields' => [
		[ 'id' => 1, 'name' => 'Name', 'type' => 'textbox', 'value' => 'name' ],
		[ 'id' => 10, 'name' => 'Staff phone', 'type' => 'telephone', 'value' => '123' ],
	] ] ];
	$result = $fixture['service']->project_visible_groups( $groups, 1, 'admin' );
	profile_projection_assert( is_array( $result ), 'Admin projection for a valid explicit target should succeed.' );
	$fields = array_column( $result['groups'][0]['fields'], null, 'id' );
	profile_projection_assert( true === $fields[1]['editable'] && false === $fields[10]['applicable'] && false === $fields[10]['editable'], 'Admin projection must still apply native target applicability rather than ambient or moderator status.' );
	profile_projection_assert_one_snapshot( $fixture );
	profile_projection_assert_no_value_io( $fixture );
}

function profile_projection_test_archived_fields_stay_with_administrators(): void {
	$fixture = profile_projection_fixture();
	$result = $fixture['service']->project_visible_groups( profile_projection_input_groups(), 2, 'admin' );
	profile_projection_assert( is_array( $result ) && [ [ 1, 2, 3, 4, 8, 10, 999 ], [ 5, 6 ] ] === array_map( static fn( $group ) => array_column( $group['fields'], 'id' ), $result['groups'] ), 'An administrator must still receive an archived field, in its place.' );
	$country = $result['groups'][0]['fields'][2];
	profile_projection_assert( [ 'pl', 'nl' ] === $country['value'] && [ 'native' => [ 'pl', 'nl' ] ] === $country['raw_value'], 'An archived field must keep its stored values for administrators.' );
	profile_projection_assert( 'profile.country' === $country['field_key'] && 'country' === $country['semantic_role'] && 'single_choice' === $country['value_kind'], 'Bound choice fields must use their current stable catalogue identity.' );
	profile_projection_assert( true === $country['archived'] && false === $country['editable'] && true === $country['applicable'] && [ 'pl' ] === $country['retired_choices'] && [ 'format' => 'native' ] === $country['validation'], 'An archived field must be reported as archived and not editable, with its retired and validation policy.' );
	profile_projection_assert( [ [ 'id' => 31, 'name' => 'pl' ], [ 'id' => 32, 'name' => 'nl' ], [ 'id' => 33, 'name' => "King's" ] ] === $country['options'], 'Native options must replace the supplied definitions in Native order with only IDs and names.' );
	profile_projection_assert_one_snapshot( $fixture );
	profile_projection_assert_no_value_io( $fixture );

	// Other readers and the member: the archived field is gone, and so is a group that held nothing else.
	$groups = [
		[ 'id' => 8, 'name' => 'Only an archived field', 'fields' => [
			[ 'id' => 3, 'name' => 'Country', 'type' => 'selectbox', 'value' => 'projection-private-sentinel' ],
		] ],
		[ 'id' => 9, 'name' => 'Mixed', 'fields' => [
			[ 'id' => 3, 'name' => 'Country', 'type' => 'selectbox', 'value' => 'projection-private-sentinel' ],
			[ 'id' => 1, 'name' => 'Name', 'type' => 'textbox', 'value' => 'kept' ],
		] ],
		[ 'id' => 10, 'name' => 'Supplied empty', 'fields' => [] ],
	];
	foreach ( [ 'public', 'profile' ] as $context ) {
		$fixture = profile_projection_fixture();
		$result = $fixture['service']->project_visible_groups( $groups, 1, $context );
		profile_projection_assert( is_array( $result ) && array_is_list( $result['groups'] ) && [ 9, 10 ] === array_column( $result['groups'], 'id' ), "A group left with no fields must be dropped from the {$context} projection, and a group supplied empty must stay." );
		profile_projection_assert( [ [ 1 ], [] ] === array_map( static fn( $group ) => array_column( $group['fields'], 'id' ), $result['groups'] ) && array_is_list( $result['groups'][0]['fields'] ), "An archived field must be left out of the {$context} projection." );
		profile_projection_assert( ! str_contains( serialize( $result ), 'projection-private-sentinel' ), "An archived field's value must not reach the {$context} projection." );
		profile_projection_assert( true === $result['semantics_managed'], 'Semantic authority must not depend on which fields are left out.' );
		profile_projection_assert_one_snapshot( $fixture );
		profile_projection_assert_no_value_io( $fixture );
	}
}

function profile_projection_test_malformed_inputs_and_snapshot_failures(): void {
	$fixture = profile_projection_fixture();
	$malformed_groups = [
		[ [ 'id' => 7, 'name' => 'Missing fields' ] ],
		[ [ 'fields' => [ 'projection-private-sentinel' ] ] ],
		[ [ 'fields' => [ 'named' => [ 'id' => 1, 'value' => 'projection-private-sentinel' ] ] ] ],
		[ [ 'fields' => [ [ 'id' => 0, 'value' => 'projection-private-sentinel' ] ] ] ],
	];
	foreach ( $malformed_groups as $groups ) {
		profile_projection_error( $fixture['service']->project_visible_groups( $groups, 1, 'profile' ), 'Malformed group or field input must fail with the generic projection error.' );
	}
	profile_projection_error( $fixture['service']->project_visible_groups( [], 0, 'profile' ), 'A nonpositive target must fail with the generic projection error.' );
	profile_projection_error( $fixture['service']->project_visible_groups( [], 1, 'owner' ), 'An unsupported context must fail with the generic projection error.' );
	profile_projection_assert( 0 === $fixture['database']->select_count && 0 === $fixture['database']->root_field_query_count, 'Malformed input must be rejected before reading the catalogue.' );
	profile_projection_assert_no_value_io( $fixture );

	$fixture = profile_projection_fixture();
	$fixture['database']->read_failures = 1;
	$failed_snapshot = profile_projection_error( $fixture['service']->project_visible_groups( profile_projection_input_groups(), 1, 'profile' ), 'A failed catalogue snapshot must return a generic projection error.' );
	profile_projection_assert( 1 === $fixture['database']->select_count && 0 === $fixture['database']->root_field_query_count, 'A failed snapshot must stop before native definitions or member values.' );
	profile_projection_assert( ! str_contains( serialize( [ $failed_snapshot->get_error_message(), $failed_snapshot->get_error_data() ] ), 'synthetic read failure' ), 'Snapshot exception details must not be returned.' );
	profile_projection_assert_no_value_io( $fixture );

	$fixture = profile_projection_fixture();
	$fixture['database']->root_field_query_malformed = 'duplicate';
	profile_projection_error( $fixture['service']->project_visible_groups( profile_projection_input_groups(), 1, 'profile' ), 'An ambiguous native root snapshot must fail closed with a generic projection error.' );
	profile_projection_assert( 1 === $fixture['database']->root_field_query_count, 'An ambiguous snapshot must be checked in the single catalogue read.' );
	profile_projection_assert_no_value_io( $fixture );
}

profile_projection_test_private_metadata_and_preservation();
profile_projection_test_public_metadata_boundary();
profile_projection_test_choice_storage_values_labels_and_presentation();
profile_projection_test_admin_target_and_applicability();
profile_projection_test_archived_fields_stay_with_administrators();
profile_projection_test_malformed_inputs_and_snapshot_failures();
echo "profile projection service fixtures passed\n";
