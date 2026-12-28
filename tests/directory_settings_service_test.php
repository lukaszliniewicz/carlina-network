<?php
declare(strict_types=1);

require_once __DIR__ . '/fixtures/directory_settings_service_fixture.php';

$assertions = 0;
$assert = static function ( bool $condition, string $message ) use ( &$assertions ): void {
	++$assertions;
	directory_settings_test_check( $condition, $message );
};
$assert_error = static function ( $result, string $code, string $message ) use ( &$assertions ): void {
	++$assertions;
	directory_settings_test_error( $result, $code, $message );
};

$GLOBALS['directory_settings_actor_id'] = 25;
$GLOBALS['directory_settings_options'] = [];
$field = directory_settings_test_field();

// Empty/default state remains readable while registration is closed and has
// no active revision. A read must not persist the opt-in-safe composition.
$service = directory_settings_test_service( null, $store, $catalogue, $idempotency );
$current = $service->current();
$assert( is_array( $current ), 'current() should return a context with registration disabled.' );
$assert( $current['source'] === 'default', 'The absent directory setting should use the generic default source.' );
$assert( $current['composition'] === IARF_Directory_Configuration::empty(), 'The generic default should be the exact empty composition.' );
$assert( isset( $current['snapshot']['configuration'], $current['catalogue']['fields'] ) && [] === $current['member_types'], 'current() should expose the full consistent collaborators needed by runtime callers.' );
$assert( $store->write_count === 0, 'Reading the effective default must not persist it.' );
$state = $service->read_admin_state();
$assert( is_array( $state ) && $state['source'] === 'default', 'Admin state should remain available while registration is closed.' );

// Native member types can have empty labels; their stable slug remains usable.
foreach ( [ [ 'name' => '', 'singular_name' => '' ], (object) [ 'name' => '', 'singular_name' => '' ] ] as $native_labels ) {
	$GLOBALS['directory_settings_native_types'] = [ 'volunteer' => (object) [ 'name' => 'volunteer', 'labels' => $native_labels ] ];
	$native_service = new IARF_Directory_Settings_Service( $store, $catalogue, null, $idempotency );
	$native_current = $native_service->current();
	$assert( is_array( $native_current ) && [ [ 'id' => 'volunteer', 'label' => 'volunteer' ] ] === $native_current['member_types'], 'Empty native labels must fall back to the stable member-type slug.' );
}
$GLOBALS['directory_settings_native_types']['volunteer']->labels = [ 'singular_name' => 'Volunteer' ];
$assert( 'Volunteer' === $native_service->current()['member_types'][0]['label'], 'A nonempty native label should remain authoritative.' );
$GLOBALS['directory_settings_native_types']['volunteer']->name = 'different';
$assert_error( $native_service->current(), 'directory_settings_unavailable', 'An inconsistent native type name must still fail closed.' );
unset( $GLOBALS['directory_settings_native_types'] );

// The profile preset is opt-in and is evaluated against the live registry.
$GLOBALS['directory_settings_options']['iarf_profile_preset_v1'] = '1';
$service = directory_settings_test_service( null, $store, $catalogue, $idempotency, [ 'profile.country' => $field ] );
$preset = $service->current();
$assert( is_array( $preset ) && $preset['source'] === 'iarf_preset', 'The enabled profile preset should select the directory preset.' );
$assert( [ [ 'field_key' => 'profile.country', 'label' => 'Country' ] ] === $preset['composition']['filters'], 'The preset should include only its currently registered country filter with the existing short label.' );
$preset_state = $service->read_admin_state();
$assert( is_array( $preset_state ) && [ 'field_key' => 'profile.country', 'filter' => true, 'detail' => true, 'reason' => null ] === $preset_state['eligibility'][0], 'Admin eligibility should use the shared configuration eligibility helpers.' );
$assert( $store->write_count === 0, 'Selecting the preset during a read must not persist it.' );
$GLOBALS['directory_settings_options'] = [];

// An explicitly configured empty composition is authoritative over the opt-in preset.
$GLOBALS['directory_settings_options']['iarf_profile_preset_v1'] = '1';
$explicit_empty = directory_settings_test_configuration();
$explicit_empty['schema_version'] = 3;
$explicit_empty['directory'] = IARF_Directory_Configuration::empty();
$service = directory_settings_test_service( $explicit_empty, $store, $catalogue, $idempotency, [ 'profile.country' => $field ] );
$effective_empty = $service->current();
$assert( is_array( $effective_empty ) && 'configured' === $effective_empty['source'] && IARF_Directory_Configuration::empty() === $effective_empty['composition'], 'An explicit empty composition should override the enabled preset.' );
$GLOBALS['directory_settings_options'] = [];

// Preview checks both optimistic tokens and rejects missing bound references.
$service = directory_settings_test_service( null, $store, $catalogue, $idempotency, [ 'profile.country' => $field ] );
$snapshot = $store->read();
$signature = $catalogue->native_signature;
$composition = IARF_Directory_Configuration::empty();
$composition['filters'][] = [ 'field_key' => 'profile.country', 'label' => '' ];
$preview = $service->preview( $composition, $snapshot['revision'], $signature );
$assert( is_array( $preview ) && true === $preview['compatible'] && is_array( $preview['schema'] ), 'A compatible composition should produce the shared synthetic schema.' );
$assert_error( $service->preview( $composition, str_repeat( '0', 64 ), $signature ), 'directory_configuration_conflict', 'A stale configuration revision should conflict.' );
$assert_error( $service->preview( $composition, $snapshot['revision'], str_repeat( '0', 64 ) ), 'directory_configuration_conflict', 'A stale Native signature should conflict.' );
$missing = $composition;
$missing['filters'][0]['field_key'] = 'profile.missing';
$rejected = $service->preview( $missing, $snapshot['revision'], $signature );
$assert( is_array( $rejected ) && false === $rejected['compatible'] && null === $rejected['schema'], 'A rejected reference should return an incompatible preview with no schema.' );
$assert( isset( $rejected['errors']['references.profile.missing'] ), 'The rejected reference should be identified in the preview errors.' );

// Save root v3 exactly once, preserve unrelated sections, and replay the exact
// success before checking now-stale tokens. A changed body under the key fails.
$key = 'directory-settings-key-0001';
$saved = $service->save( $composition, $snapshot['revision'], $signature, $preview['impact_token'], 25, $key );
$assert( is_array( $saved ) && true === ( $saved['success'] ?? false ), 'A valid preview should save successfully.' );
$assert( 1 === $store->write_count && 3 === $store->configuration['schema_version'], 'Save should perform one CAS and write root schema version 3.' );
$assert( $store->configuration['directory'] === $composition, 'Save should persist the exact directory composition.' );
$assert( [] === $store->configuration['bindings'] && [] === $store->configuration['policies'] && false === $store->configuration['registration']['enabled'], 'Save should preserve bindings, policies, and closed registration state.' );
$replay = $service->save( $composition, $snapshot['revision'], $signature, $preview['impact_token'], 25, $key );
$assert( is_array( $replay ) && true === ( $replay['success'] ?? false ) && true === ( $replay['replayed'] ?? false ), 'The exact successful replay should return its stored response before stale-token checks.' );
$assert( ! array_key_exists( 'idempotency_replay', $replay ) && ! array_key_exists( 'idempotency_checkpoint', $replay ), 'The save response should expose only the contract replay marker.' );
$assert( 1 === $store->write_count, 'An exact replay must not issue a second configuration write.' );
$changed = $composition;
$changed['defaults']['view'] = 'list';
$assert_error( $service->save( $changed, $snapshot['revision'], $signature, $preview['impact_token'], 25, $key ), 'idempotency_conflict', 'A changed request body under the same key should conflict.' );

// A write failure proven to have made no change is released safely. A
// readback failure after the write is ambiguous and must keep the claim.
$service = directory_settings_test_service( null, $store, $catalogue, $idempotency, [ 'profile.country' => $field ] );
$snapshot = $store->read();
$preview = $service->preview( $composition, $snapshot['revision'], $catalogue->native_signature );
$store->write_fails_before_effect = true;
$failed_write = $service->save( $composition, $snapshot['revision'], $catalogue->native_signature, $preview['impact_token'], 25, 'directory-settings-write-failure-01' );
$assert_error( $failed_write, 'directory_storage_unavailable', 'A confirmed pre-effect write failure should report storage unavailable.' );
$assert( 1 === $idempotency->release_count && 0 === $idempotency->ambiguous_count, 'A confirmed no-effect failure should release its claim.' );

$service = directory_settings_test_service( null, $store, $catalogue, $idempotency, [ 'profile.country' => $field ] );
$snapshot = $store->read();
$preview = $service->preview( $composition, $snapshot['revision'], $catalogue->native_signature );
$store->read_fails_after_write = true;
$readback_failure = $service->save( $composition, $snapshot['revision'], $catalogue->native_signature, $preview['impact_token'], 25, 'directory-settings-readback-failure-01' );
$assert_error( $readback_failure, 'directory_settings_uncertain', 'A failed post-write readback should report an uncertain result.' );
$assert( 0 === $idempotency->release_count && 1 === $idempotency->ambiguous_count, 'A possibly committed write must not release its idempotency claim.' );

// Failure to finalize the replay record after a verified write is also
// uncertain; the effect-bearing claim must not be released.
$service = directory_settings_test_service( null, $store, $catalogue, $idempotency, [ 'profile.country' => $field ] );
$snapshot = $store->read();
$preview = $service->preview( $composition, $snapshot['revision'], $catalogue->native_signature );
$idempotency->complete_fails = true;
$idempotency->checkpoint_fails = true;
$completion_failure = $service->save( $composition, $snapshot['revision'], $catalogue->native_signature, $preview['impact_token'], 25, 'directory-settings-completion-failure-01' );
$assert_error( $completion_failure, 'directory_settings_uncertain', 'Failure to complete the idempotency record should report an uncertain result.' );
$assert( 0 === $idempotency->release_count && 1 === $idempotency->ambiguous_count, 'A saved configuration with an unconfirmed completion must retain its claim.' );

echo "PASS directory settings service ({$assertions} assertions).\n";
