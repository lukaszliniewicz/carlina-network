<?php
/**
 * Focused acceptance fixtures for registration test and draft-operation commands.
 * Run with: php tests/registration_form_commands_test.php
 */

define( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true );
require_once __DIR__ . '/profile_foundation_contract_test.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/forms/class-registration-draft-operations.php';

final class RegistrationCommandsSnapshotDatabase {
	public string $options = 'wp_options';
	public string $last_error = '';
	public array $rows = [];
	private bool $errors_suppressed = false;

	public function prepare( string $query, ...$args ): string {
		return (string) json_encode( [ 'query' => $query, 'args' => $args ] );
	}

	public function get_row( string $prepared ) {
		$data = $this->unpack( $prepared );
		$name = $data['args'][1] ?? null;
		return is_string( $name ) && array_key_exists( $name, $this->rows )
			? (object) [ 'option_value' => $this->rows[ $name ] ]
			: null;
	}

	public function get_results( string $prepared ) {
		$data = $this->unpack( $prepared );
		$rows = [];
		foreach ( array_slice( $data['args'], 1 ) as $name ) {
			if ( is_string( $name ) && array_key_exists( $name, $this->rows ) ) {
				$rows[] = (object) [ 'option_name' => $name, 'option_value' => $this->rows[ $name ] ];
			}
		}
		return $rows;
	}

	public function query( string $prepared ) {
		$data = $this->unpack( $prepared );
		if ( ! str_starts_with( $data['query'], 'INSERT' ) ) {
			$this->last_error = 'unexpected query';
			return false;
		}
		$name = $data['args'][1] ?? null;
		$value = $data['args'][2] ?? null;
		if ( ! is_string( $name ) || ! is_string( $value ) || array_key_exists( $name, $this->rows ) ) {
			$this->last_error = 'synthetic snapshot insert failure';
			return false;
		}
		$this->rows[ $name ] = $value;
		$this->last_error = '';
		return 1;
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
			throw new RuntimeException( 'Invalid synthetic snapshot query.' );
		}
		return $data;
	}
}

function registration_commands_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	$GLOBALS['registration_commands_passes'] = ( $GLOBALS['registration_commands_passes'] ?? 0 ) + 1;
}

function registration_commands_expect_error( $value, string $code, int $status, string $context ): WP_Error {
	registration_commands_assert( is_wp_error( $value ), "{$context} returns WP_Error" );
	if ( ! is_wp_error( $value ) ) {
		return new WP_Error( 'test_failed', 'Test failed.', [ 'status' => 500 ] );
	}
	$data = $value->get_error_data();
	registration_commands_assert( $code === $value->get_error_code(), "{$context} uses {$code}" );
	registration_commands_assert( is_array( $data ) && $status === ( $data['status'] ?? null ), "{$context} uses HTTP {$status}" );
	return $value;
}

function registration_commands_form(): array {
	return [
		'schema_version' => 1,
		'form_key'       => 'main',
		'title'          => 'Join',
		'description'    => '',
		'sections'       => [
			[
				'id'          => 'main',
				'title'       => 'Registration',
				'description' => '',
				'items'       => [
					[ 'id' => 'account-username', 'kind' => 'account', 'account_key' => 'username' ],
					[ 'id' => 'account-email', 'kind' => 'account', 'account_key' => 'email' ],
					[ 'id' => 'account-password', 'kind' => 'account', 'account_key' => 'password' ],
					[ 'id' => 'account-confirm', 'kind' => 'account', 'account_key' => 'confirm_password' ],
					[ 'id' => 'profile-count', 'kind' => 'profile', 'field_key' => 'profile.count', 'required' => true ],
					[ 'id' => 'profile-name', 'kind' => 'profile', 'field_key' => 'profile.name', 'required' => false, 'when' => [ 'item_id' => 'profile-count', 'op' => 'eq', 'value' => 5 ] ],
					[ 'id' => 'profile-website', 'kind' => 'profile', 'field_key' => 'profile.website', 'required' => false, 'when' => [ 'item_id' => 'profile-count', 'op' => 'eq', 'value' => 999 ] ],
				],
			],
		],
	];
}

function registration_commands_service(): array {
	profile_foundation_setup_native();
	$native_database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $native_database;
	$configuration_database = new ProfileFoundationDatabase();
	$configuration_store = new IARF_Profile_Configuration_Store( $configuration_database );
	$initial = $configuration_store->read();
	$bindings = [
		'profile.count'   => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => null ],
		'profile.name'    => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => null ],
		'profile.website' => [ 'provider' => 'buddypress', 'field_id' => 12, 'semantic_role' => null ],
	];
	$policies = [];
	foreach ( array_keys( $bindings ) as $field_key ) {
		$policies[ $field_key ] = profile_foundation_policy( [ 'edit_contexts' => [ 'registration' ] ] );
	}
	$written = $configuration_store->write( $initial, profile_foundation_config( $bindings, $policies ) );
	registration_commands_assert( true === $written['ok'], 'service fixture configuration persists' );
	$adapter = new IARF_BuddyPress_Field_Adapter( $native_database );
	$catalogue = new IARF_Profile_Field_Catalogue( $configuration_store, $adapter );
	$compiler = new IARF_Registration_Form_Compiler();
	$snapshot_database = new RegistrationCommandsSnapshotDatabase();
	$snapshot_store = new IARF_Registration_Snapshot_Store( $snapshot_database );
	$service = new IARF_Registration_Form_Service( $configuration_store, $catalogue, $compiler, $snapshot_store );
	return compact( 'service', 'configuration_store', 'configuration_database', 'native_database', 'compiler', 'snapshot_store', 'snapshot_database' );
}

function registration_commands_read_only_counters(): array {
	// Publisher display names are presentation reads, not Native values.
	return [
		$GLOBALS['profile_foundation_native_database']->update_count,
		$GLOBALS['profile_foundation_native_database']->insert_count,
		$GLOBALS['profile_foundation_user_meta_reads'] ?? 0,
		$GLOBALS['profile_foundation_current_user_reads'] ?? 0,
		count( $GLOBALS['profile_foundation_raw_reads'] ?? [] ),
		count( $GLOBALS['profile_foundation_wp_reads'] ?? [] ),
		count( $GLOBALS['profile_foundation_setter_calls'] ?? [] ),
	];
}

$fixture = registration_commands_service();
$service = $fixture['service'];
$initial = $service->read_admin_state();
registration_commands_assert( ! is_wp_error( $initial ) && null === $initial['draft'] && null === $initial['active_revision'], 'initial form state has no draft or published revision' );

$no_draft_operations = $service->apply_draft_operations(
	[ [ 'op' => 'update_section', 'section_id' => 'main', 'patch' => [ 'title' => 'No draft' ] ] ],
	$initial['configuration_revision'],
	$initial['native_signature']
);
registration_commands_expect_error( $no_draft_operations, 'registration_draft_missing', 409, 'operations without draft or active snapshot' );

$form = registration_commands_form();
$counters_before_test = registration_commands_read_only_counters();
$configuration_writes_before_test = $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count;
$snapshot_writes_before_test = count( $fixture['snapshot_database']->rows );
$tested = $service->test_draft( $form, [ 'profile-count' => '5' ], $initial['configuration_revision'], $initial['native_signature'] );
registration_commands_assert( ! is_wp_error( $tested ) && true === $tested['compilation']['ok'] && null === $tested['compilation']['error_code'] && [] === $tested['compilation']['errors'], 'valid form test returns the compiler DTO' );
registration_commands_assert( [ 'account-username', 'account-email', 'account-password', 'account-confirm', 'profile-count', 'profile-name' ] === $tested['evaluation']['visible_item_ids'], 'test predicts visible items from synthetic profile answers and excludes the unmet condition' );
registration_commands_assert( [ 'profile.count', 'profile.name' ] === $tested['evaluation']['allowed_profile_keys'] && [ 'profile.count' ] === $tested['evaluation']['required_profile_keys'], 'test predicts permitted and required profile keys without returning values' );
registration_commands_assert( $configuration_writes_before_test === $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count && $snapshot_writes_before_test === count( $fixture['snapshot_database']->rows ), 'test performs no configuration or snapshot writes' );
registration_commands_assert( $counters_before_test === registration_commands_read_only_counters(), 'test performs no Native value reads or writes' );

$invalid_form = $form;
$invalid_form['title'] = '';
$invalid_compilation = $service->test_draft( $invalid_form, [], $initial['configuration_revision'], $initial['native_signature'] );
registration_commands_assert( ! is_wp_error( $invalid_compilation ) && false === $invalid_compilation['compilation']['ok'] && null === $invalid_compilation['evaluation'] && 'registration_form_invalid' === $invalid_compilation['compilation']['error_code'] && [] !== $invalid_compilation['compilation']['errors'], 'invalid compilation preserves field errors and skips evaluation' );

$unknown_answer = registration_commands_expect_error(
	$service->test_draft( $form, [ 'unknown-item' => 'secret-value' ], $initial['configuration_revision'], $initial['native_signature'] ),
	'registration_answers_invalid',
	400,
	'unknown test answer key'
);
$account_answer = registration_commands_expect_error(
	$service->test_draft( $form, [ 'account-email' => 'private@example.org' ], $initial['configuration_revision'], $initial['native_signature'] ),
	'registration_answers_invalid',
	400,
	'account test answer'
);
registration_commands_assert( ! str_contains( $unknown_answer->get_error_message(), 'secret-value' ) && ! str_contains( $account_answer->get_error_message(), 'private@example.org' ), 'answer errors expose no submitted values' );
registration_commands_expect_error(
	$service->test_draft( $form, [ 'profile-count' => [ 'not', 'a', 'scalar' ], 'profile-name' => [ 'nested' => 'no' ] ], $initial['configuration_revision'], $initial['native_signature'] ),
	'registration_answers_invalid',
	400,
	'malformed answer value'
);
registration_commands_expect_error(
	$service->test_draft( $form, array_fill_keys( array_map( static fn( $index ) => 'item-' . $index, range( 0, 128 ) ), 'x' ), $initial['configuration_revision'], $initial['native_signature'] ),
	'registration_answers_invalid',
	400,
	'oversized answer map'
);

$write_count_before_stale = $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count;
registration_commands_expect_error( $service->test_draft( $form, [], str_repeat( 'e', 64 ), $initial['native_signature'] ), 'registration_configuration_conflict', 409, 'stale test configuration revision' );
registration_commands_expect_error( $service->test_draft( $form, [], $initial['configuration_revision'], str_repeat( 'f', 64 ) ), 'registration_configuration_conflict', 409, 'stale test Native signature' );
registration_commands_assert( $write_count_before_stale === $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count, 'stale test revisions do not write configuration' );

$saved = $service->save_draft( $form, $initial['configuration_revision'], $initial['native_signature'] );
registration_commands_assert( ! is_wp_error( $saved ) && $saved['state']['draft'] === $form && null === $saved['state']['active_revision'], 'test fixture draft saves without publication' );
$published = $service->publish( $saved['state']['configuration_revision'], $saved['state']['native_signature'], 9 );
registration_commands_assert( ! is_wp_error( $published ) && is_string( $published['state']['active_revision'] ), 'test fixture publishes an active immutable snapshot' );

$configuration_snapshot = $fixture['configuration_store']->read();
$configuration_without_draft = $configuration_snapshot['configuration'];
$configuration_without_draft['registration']['draft'] = null;
$cleared_draft = $fixture['configuration_store']->write( $configuration_snapshot, $configuration_without_draft );
registration_commands_assert( true === $cleared_draft['ok'], 'fixture can model an active-only legacy state' );
$active_only = $service->read_admin_state();
$active_revision = $active_only['active_revision'];
$configuration_before_operations = $fixture['configuration_store']->read();
$snapshot_count_before_operations = count( $fixture['snapshot_database']->rows );
registration_commands_assert( null === $active_only['draft'] && is_string( $active_revision ), 'active-only state is available for operation seeding' );

$operations = [ [ 'op' => 'update_section', 'section_id' => 'main', 'patch' => [ 'title' => 'Operations Draft' ] ] ];
$preview_configuration_before = $fixture['configuration_store']->read();
$snapshot_count_before_preview = count( $fixture['snapshot_database']->rows );
$previewed = $service->preview_draft_operations( [ [ 'op' => 'update_section', 'section_id' => 'main', 'patch' => [ 'title' => 'Preview Only' ] ] ], $active_only['configuration_revision'], $active_only['native_signature'] );
$preview_expected = $form;
$preview_expected['sections'][0]['title'] = 'Preview Only';
registration_commands_assert( ! is_wp_error( $previewed ) && true === $previewed['ok'] && $preview_expected === $previewed['composition'] && true === $previewed['compilation']['ok'] && null === $previewed['compilation']['error_code'] && [] === $previewed['compilation']['errors'], 'valid operation preview returns the candidate composition and its compilation' );
registration_commands_assert( $preview_configuration_before['raw'] === $fixture['configuration_store']->read()['raw'] && $snapshot_count_before_preview === count( $fixture['snapshot_database']->rows ), 'operation preview writes no draft, configuration, or snapshot' );
$preview_state = $service->read_admin_state();
registration_commands_assert( null === $preview_state['draft'] && $active_revision === $preview_state['active_revision'], 'operation preview leaves the stored draft and active revision untouched' );
$uncompilable_preview = $service->preview_draft_operations( [
	[ 'op' => 'update_item', 'item_id' => 'profile-name', 'patch' => [ 'when' => [ 'item_id' => 'missing-item', 'op' => 'eq', 'value' => 'x' ] ] ],
], $active_only['configuration_revision'], $active_only['native_signature'] );
registration_commands_assert( ! is_wp_error( $uncompilable_preview ) && false === $uncompilable_preview['ok'] && false === $uncompilable_preview['compilation']['ok'] && 'registration_form_invalid' === $uncompilable_preview['compilation']['error_code'] && [] !== $uncompilable_preview['compilation']['errors'], 'uncompilable preview reports the compilation instead of saving' );
registration_commands_expect_error( $service->preview_draft_operations( [ [ 'op' => 'remove_section', 'section_id' => 'missing-section' ] ], $active_only['configuration_revision'], $active_only['native_signature'] ), 'registration_draft_operation_invalid', 400, 'invalid preview operation' );
registration_commands_expect_error( $service->preview_draft_operations( $operations, str_repeat( 'c', 64 ), $active_only['native_signature'] ), 'registration_configuration_conflict', 409, 'stale preview configuration revision' );
$applied = $service->apply_draft_operations( $operations, $active_only['configuration_revision'], $active_only['native_signature'] );
registration_commands_assert( ! is_wp_error( $applied ) && true === $applied['success'], 'operations applied to an active-only form save a draft' );
$expected_composition = $form;
$expected_composition['sections'][0]['title'] = 'Operations Draft';
registration_commands_assert( $expected_composition === $applied['state']['draft'] && true === $applied['state']['draft_compilation']['ok'], 'operation result is the exact compiled draft readback' );
registration_commands_assert( $active_revision === $applied['state']['active_revision'], 'saving operations leaves the published active revision unchanged' );
$configuration_after_operations = $fixture['configuration_store']->read();
registration_commands_assert( $configuration_before_operations['configuration']['bindings'] === $configuration_after_operations['configuration']['bindings'] && $configuration_before_operations['configuration']['policies'] === $configuration_after_operations['configuration']['policies'] && $configuration_before_operations['configuration']['schema_version'] === $configuration_after_operations['configuration']['schema_version'], 'operations preserve Native field IDs, field policies and root configuration version' );
registration_commands_assert( $snapshot_count_before_operations === count( $fixture['snapshot_database']->rows ), 'saving draft operations creates no published snapshot' );

$writes_before_bad_operations = $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count;
$bad_operations = $service->apply_draft_operations( [
	[ 'op' => 'update_section', 'section_id' => 'main', 'patch' => [ 'title' => 'Partial Must Not Persist' ] ],
	[ 'op' => 'remove_section', 'section_id' => 'main' ],
], $applied['state']['configuration_revision'], $applied['state']['native_signature'] );
registration_commands_expect_error( $bad_operations, 'registration_draft_operation_invalid', 400, 'invalid later draft operation' );
registration_commands_assert( $writes_before_bad_operations === $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count, 'invalid later operation writes no partial draft' );
$after_bad_operations = $service->read_admin_state();
registration_commands_assert( $expected_composition === $after_bad_operations['draft'] && $active_revision === $after_bad_operations['active_revision'], 'failed operation batch leaves exact draft and active revision unchanged' );

$writes_before_compile_failure = $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count;
$compile_failure = $service->apply_draft_operations( [
	[ 'op' => 'update_item', 'item_id' => 'profile-name', 'patch' => [ 'when' => [ 'item_id' => 'missing-item', 'op' => 'eq', 'value' => 'x' ] ] ],
], $after_bad_operations['configuration_revision'], $after_bad_operations['native_signature'] );
registration_commands_assert( is_wp_error( $compile_failure ) && 'registration_form_invalid' === $compile_failure->get_error_code(), 'uncompilable operation candidate returns the compiler error' );
registration_commands_assert( $writes_before_compile_failure === $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count, 'uncompilable candidate is rejected before any configuration write' );

$writes_before_stale_operations = $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count;
registration_commands_expect_error( $service->apply_draft_operations( $operations, str_repeat( 'c', 64 ), $after_bad_operations['native_signature'] ), 'registration_configuration_conflict', 409, 'stale operation configuration revision' );
registration_commands_expect_error( $service->apply_draft_operations( $operations, $after_bad_operations['configuration_revision'], str_repeat( 'd', 64 ) ), 'registration_configuration_conflict', 409, 'stale operation Native signature' );
registration_commands_assert( $writes_before_stale_operations === $fixture['configuration_database']->update_count + $fixture['configuration_database']->insert_count, 'stale operation guards write no configuration' );

$before_command_native = registration_commands_read_only_counters();
$after_commands_state = $service->read_admin_state();
registration_commands_assert( $before_command_native === registration_commands_read_only_counters() && $active_revision === $after_commands_state['active_revision'], 'draft commands preserve Native values and published state' );

fwrite( STDOUT, 'PASS: ' . (int) $GLOBALS['registration_commands_passes'] . " registration form command assertions\n" );
