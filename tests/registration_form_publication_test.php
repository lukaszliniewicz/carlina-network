<?php
/**
 * Synthetic acceptance fixtures for immutable registration publication.
 * Run with: php tests/registration_form_publication_test.php
 */

define( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true );
require_once __DIR__ . '/profile_foundation_contract_test.php';

final class ProfileRegistrationSnapshotDatabase {
	public string $options = 'wp_options';
	public string $last_error = '';
	public array $rows = [];
	public array $autoload = [];
	public array $queries = [];
	public int $select_count = 0;
	public int $batch_select_count = 0;
	public int $insert_count = 0;
	public int $read_failures = 0;
	public bool $insert_failure = false;
	public $before_insert = null;
	private bool $errors_suppressed = false;

	public function prepare( string $query, ...$args ): string {
		return (string) wp_json_encode( [ 'query' => $query, 'args' => $args ] );
	}

	public function get_row( string $prepared ) {
		$data = $this->unpack( $prepared );
		$this->queries[] = $data['query'];
		if ( ! str_starts_with( $data['query'], 'SELECT option_value' ) ) {
			$this->last_error = 'unexpected query';
			return false;
		}
		++$this->select_count;
		if ( $this->read_failures > 0 ) {
			--$this->read_failures;
			$this->last_error = 'synthetic snapshot read failure';
			return false;
		}
		$this->last_error = '';
		$name = $data['args'][1] ?? null;
		return is_string( $name ) && array_key_exists( $name, $this->rows ) ? (object) [ 'option_value' => $this->rows[ $name ] ] : null;
	}

	public function get_results( string $prepared ) {
		$data = $this->unpack( $prepared );
		$this->queries[] = $data['query'];
		if ( ! str_starts_with( $data['query'], 'SELECT option_name, option_value' ) ) {
			$this->last_error = 'unexpected query';
			return false;
		}
		++$this->batch_select_count;
		if ( $this->read_failures > 0 ) {
			--$this->read_failures;
			$this->last_error = 'synthetic snapshot batch failure';
			return false;
		}
		$this->last_error = '';
		$names = array_slice( $data['args'], 1 );
		$rows = [];
		foreach ( $names as $name ) {
			if ( is_string( $name ) && array_key_exists( $name, $this->rows ) ) {
				$rows[] = (object) [ 'option_name' => $name, 'option_value' => $this->rows[ $name ] ];
			}
		}
		return $rows;
	}

	public function query( string $prepared ) {
		$data = $this->unpack( $prepared );
		$query = $data['query'];
		$args = $data['args'];
		$this->queries[] = $query;
		if ( ! str_starts_with( $query, 'INSERT' ) ) {
			$this->last_error = 'unexpected query';
			return false;
		}
		++$this->insert_count;
		if ( is_callable( $this->before_insert ) ) {
			$callback = $this->before_insert;
			$this->before_insert = null;
			$callback( $this );
		}
		$name = $args[1] ?? null;
		$value = $args[2] ?? null;
		if ( $this->insert_failure || ! is_string( $name ) || ! is_string( $value ) || array_key_exists( $name, $this->rows ) ) {
			$this->last_error = 'synthetic snapshot insert failure';
			return false;
		}
		$this->rows[ $name ] = $value;
		$this->autoload[ $name ] = 'off';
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

	public function remove( string $name ): void {
		unset( $this->rows[ $name ], $this->autoload[ $name ] );
	}

	private function unpack( string $prepared ): array {
		$data = json_decode( $prepared, true );
		if ( ! is_array( $data ) || ! is_string( $data['query'] ?? null ) || ! is_array( $data['args'] ?? null ) ) {
			throw new RuntimeException( 'Invalid synthetic snapshot query.' );
		}
		return $data;
	}
}

function registration_publication_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function registration_publication_form( bool $explicit_account_copy = false, string $title = 'Register' ): array {
	$items = [
		[ 'id' => 'account-email', 'kind' => 'account', 'account_key' => 'email' ],
		[ 'id' => 'account-password', 'kind' => 'account', 'account_key' => 'password' ],
		[ 'id' => 'account-username', 'kind' => 'account', 'account_key' => 'username' ],
		[ 'id' => 'account-confirm', 'kind' => 'account', 'account_key' => 'confirm_password' ],
		[ 'id' => 'profile-count', 'kind' => 'profile', 'field_key' => 'profile.count', 'required' => false ],
	];
	if ( $explicit_account_copy ) {
		$items[0]['label'] = 'Account email';
	}
	return [
		'schema_version' => 1,
		'form_key'       => 'main',
		'title'          => $title,
		'description'    => '',
		'sections'       => [ [ 'id' => 'main', 'title' => 'Registration', 'description' => '', 'items' => $items ] ],
	];
}

function registration_publication_service( ProfileFoundationDatabase $configuration_database, ProfileRegistrationSnapshotDatabase $snapshot_database ): array {
	profile_foundation_setup_native();
	$native_database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $native_database;
	$adapter = new IARF_BuddyPress_Field_Adapter( $native_database );
	$configuration_store = new IARF_Profile_Configuration_Store( $configuration_database );
	$initial = $configuration_store->read();
	$configuration = profile_foundation_config(
		[ 'profile.count' => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => null ] ],
		[ 'profile.count' => profile_foundation_policy( [ 'edit_contexts' => [ 'registration' ] ] ) ]
	);
	$written = $configuration_store->write( $initial, $configuration );
	registration_publication_assert( true === $written['ok'], 'The service configuration fixture must persist.' );
	$catalogue = new IARF_Profile_Field_Catalogue( $configuration_store, $adapter );
	$compiler = new IARF_Registration_Form_Compiler();
	$snapshot_store = new IARF_Registration_Snapshot_Store( $snapshot_database );
	$service = new IARF_Registration_Form_Service( $configuration_store, $catalogue, $compiler, $snapshot_store );
	return [ 'service' => $service, 'configuration_store' => $configuration_store, 'configuration_database' => $configuration_database, 'catalogue' => $catalogue, 'compiler' => $compiler, 'snapshot_store' => $snapshot_store, 'snapshot_database' => $snapshot_database, 'native_database' => $native_database ];
}

function registration_publication_v2_service( ProfileFoundationDatabase $configuration_database, ProfileRegistrationSnapshotDatabase $snapshot_database ): array {
	profile_foundation_setup_native();
	$native_database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $native_database;
	$adapter = new IARF_BuddyPress_Field_Adapter( $native_database );
	$configuration_store = new IARF_Profile_Configuration_Store( $configuration_database );
	$initial = $configuration_store->read();
	$bindings = [
		'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => null ],
		'profile.interests' => [ 'provider' => 'buddypress', 'field_id' => 4, 'semantic_role' => null ],
		'profile.count' => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => null ],
	];
	$policies = [];
	foreach ( array_keys( $bindings ) as $field_key ) {
		$policies[ $field_key ] = profile_foundation_policy( [ 'edit_contexts' => [ 'registration' ] ] );
	}
	$policies['profile.country']['presentation'] = [ 'widget' => 'select', 'width' => 'half' ];
	$configuration = profile_foundation_config( $bindings, $policies );
	$configuration['schema_version'] = 2;
	$written = $configuration_store->write( $initial, $configuration );
	registration_publication_assert( true === $written['ok'], 'The V2 service configuration fixture must persist.' );
	$catalogue = new IARF_Profile_Field_Catalogue( $configuration_store, $adapter );
	$compiler = new IARF_Registration_Form_Compiler();
	$snapshot_store = new IARF_Registration_Snapshot_Store( $snapshot_database );
	$registry = [
		'choice_sources' => [],
		'controls' => [
			'availability' => [ 'kind' => 'boolean', 'label' => 'Available', 'help' => '', 'choices' => [] ],
			'pair_choice' => [ 'kind' => 'multi_choice', 'label' => 'Membership', 'help' => '', 'choices' => [ 'organisation', 'chapter', 'individual', 'invited' ] ],
			'hint_text' => [ 'kind' => 'text', 'label' => 'Hint', 'help' => '', 'choices' => [] ],
		],
		'consents' => [ 'privacy' => [ 'label' => 'Privacy terms', 'help' => '' ] ],
	];
	$service = new IARF_Registration_Form_Service( $configuration_store, $catalogue, $compiler, $snapshot_store, $registry );
	return [ 'service' => $service, 'configuration_store' => $configuration_store, 'configuration_database' => $configuration_database, 'catalogue' => $catalogue, 'compiler' => $compiler, 'snapshot_store' => $snapshot_store, 'snapshot_database' => $snapshot_database, 'native_database' => $native_database, 'registry' => $registry ];
}

function registration_publication_v2_form( string $title = 'V2 Registration' ): array {
	return [
		'schema_version' => 2,
		'form_key' => 'main',
		'title' => $title,
		'description' => '',
		'sections' => [ [
			'id' => 'main',
			'title' => 'Registration',
			'description' => '',
			'items' => [
				[ 'id' => 'account-email', 'kind' => 'account', 'account_key' => 'email' ],
				[ 'id' => 'account-password', 'kind' => 'account', 'account_key' => 'password' ],
				[ 'id' => 'account-username', 'kind' => 'account', 'account_key' => 'username' ],
				[ 'id' => 'account-confirm', 'kind' => 'account', 'account_key' => 'confirm_password' ],
				[ 'id' => 'availability-item', 'kind' => 'control', 'control_key' => 'availability', 'required' => false ],
				[ 'id' => 'country-item', 'kind' => 'profile', 'field_key' => 'profile.country', 'required' => false, 'selection' => [], 'presentation' => [ 'width' => 'full' ], 'when' => [ 'item_id' => 'availability-item', 'op' => 'neq', 'value' => true ] ],
				[ 'id' => 'interests-item', 'kind' => 'profile', 'field_key' => 'profile.interests', 'required' => false, 'presentation' => [ 'width' => 'half' ], 'selection' => [
					'min' => null,
					'max' => null,
					'exclusive_groups' => [ [ 'reading', 'music' ] ],
					'exclude_when' => [ [ 'values' => [ 'music' ], 'when' => [ 'item_id' => 'availability-item', 'op' => 'eq', 'value' => true ] ] ],
				] ],
				[ 'id' => 'pair-choice-item', 'kind' => 'control', 'control_key' => 'pair_choice', 'required' => false, 'selection' => [
					'min' => null,
					'max' => null,
					'exclusive_groups' => [ [ 'individual', 'invited' ] ],
				] ],
				[ 'id' => 'hint-item', 'kind' => 'control', 'control_key' => 'hint_text', 'required' => false, 'when' => [ 'item_id' => 'availability-item', 'op' => 'not_answered' ] ],
				[ 'id' => 'profile-count-item', 'kind' => 'profile', 'field_key' => 'profile.count', 'required' => false ],
				[ 'id' => 'privacy-consent-item', 'kind' => 'consent', 'consent_key' => 'privacy' ],
			],
		] ],
	];
}

function registration_publication_expect_error( $value, string $code, int $status, string $message ): WP_Error {
	registration_publication_assert( is_wp_error( $value ), $message . ' should return WP_Error.' );
	registration_publication_assert( $code === $value->get_error_code(), $message . ' should use ' . $code . '.' );
	$data = $value->get_error_data();
	registration_publication_assert( is_array( $data ) && $status === ( $data['status'] ?? null ), $message . ' should return HTTP ' . $status . '.' );
	return $value;
}

function registration_publication_test_configuration_and_snapshot_store(): void {
	$composition = registration_publication_form();
	$catalogue_revision = str_repeat( 'b', 64 );
	$compiler = new IARF_Registration_Form_Compiler();
	$catalogue = [
		'configuration_revision' => str_repeat( 'c', 64 ),
		'native_signature'       => str_repeat( 'd', 64 ),
		'catalogue_revision'     => $catalogue_revision,
		'fields'                 => [ 'profile.count' => [
			'field_key' => 'profile.count', 'kind' => 'number', 'native_required' => true, 'name' => 'Count', 'description' => '',
			'choices' => [], 'member_types' => [], 'policy' => [ 'enabled' => true, 'archived' => false, 'edit_contexts' => [ 'registration' ], 'validation' => [ 'format' => 'native' ] ],
		] ],
	];
	$compiled_first = $compiler->compile( $composition, $catalogue );
	registration_publication_assert( ! is_wp_error( $compiled_first ), 'The base composition must compile for snapshot identity tests.' );
	$compiled_revision = $compiled_first['revision'];
	$database = new ProfileRegistrationSnapshotDatabase();
	$store = new IARF_Registration_Snapshot_Store( $database );
	$invalid = $store->read( 'bad-revision' );
	registration_publication_expect_error( $invalid, 'registration_configuration_invalid', 400, 'An arbitrary reference' );
	registration_publication_assert( 0 === $database->select_count, 'Invalid references must not reach the options table.' );

	$first = $store->create( $composition, $catalogue_revision, $compiled_revision, 9 );
	registration_publication_assert( ! is_wp_error( $first ) && 9 === $first['published_by'] && 'off' === $database->autoload[ 'iarf_registration_snapshot_' . $first['revision'] ], 'Snapshot creation must persist one non-autoloaded immutable document.' );
	registration_publication_assert( '285b444c47348d291911127ebe10bf1344434bbb9a3516d652a6f6f8c504cf15' === $first['revision'], 'The established V1 composition keeps its known immutable content identity.' );
	$first_hooks = array_values( array_filter( $GLOBALS['profile_foundation_actions'], static function( $action ) use ( $first ) {
		return 'add_option' === $action[0] || 'add_option_iarf_registration_snapshot_' . $first['revision'] === $action[0] || 'added_option' === $action[0];
	} ) );
	registration_publication_assert( 3 === count( $first_hooks ) && 'add_option' === $first_hooks[0][0] && 'added_option' === $first_hooks[2][0], 'Snapshot creation must use the attempt action and both committed native actions.' );
	registration_publication_assert( in_array( [ 'iarf_registration_snapshot_' . $first['revision'], 'options' ], $GLOBALS['profile_foundation_cache_deletes'], true ) && in_array( [ 'alloptions', 'options' ], $GLOBALS['profile_foundation_cache_deletes'], true ) && in_array( [ 'notoptions', 'options' ], $GLOBALS['profile_foundation_cache_deletes'], true ), 'Verified snapshot creation must invalidate all three option caches.' );
	$actions_before_reuse = count( $GLOBALS['profile_foundation_actions'] );
	$reuse = $store->create( $composition, $catalogue_revision, $compiled_revision, 8 );
	registration_publication_assert( ! is_wp_error( $reuse ) && $reuse['revision'] === $first['revision'] && 9 === $reuse['published_by'] && $actions_before_reuse === count( $GLOBALS['profile_foundation_actions'] ), 'Identical snapshots must reuse the first receipt without hooks.' );
	$reordered_composition = array_reverse( $composition, true );
	$reordered_composition['sections'][0] = array_reverse( $reordered_composition['sections'][0], true );
	foreach ( $reordered_composition['sections'][0]['items'] as &$item ) {
		$item = array_reverse( $item, true );
	}
	unset( $item );
	$reordered_reuse = $store->create( $reordered_composition, $catalogue_revision, $compiled_revision, 8 );
	registration_publication_assert( ! is_wp_error( $reordered_reuse ) && $reordered_reuse['revision'] === $first['revision'] && 9 === $reordered_reuse['published_by'], 'Associative key order must not change immutable snapshot identity.' );
	registration_publication_assert( $first['revision'] !== $first['compiled_revision'], 'Snapshot identity must remain separate from the compiled public-schema revision.' );

	$second_composition = registration_publication_form( true );
	$compiled_second = $compiler->compile( $second_composition, $catalogue );
	registration_publication_assert( ! is_wp_error( $compiled_first ) && ! is_wp_error( $compiled_second ) && $compiled_first['revision'] === $compiled_second['revision'], 'A harmless explicit default copy should produce the same compiled public schema.' );
	$second = $store->create( $second_composition, $catalogue_revision, $compiled_second['revision'], 7 );
	registration_publication_assert( ! is_wp_error( $second ) && $second['revision'] !== $first['revision'] && $second['compiled_revision'] === $first['compiled_revision'], 'Distinct compositions with the same public schema must receive distinct snapshot identities.' );
	$batch_before = $database->batch_select_count;
	$cache_changes_before_read = count( $GLOBALS['profile_foundation_cache_deletes'] );
	$many = $store->read_many( [ $first['revision'], $second['revision'] ] );
	registration_publication_assert( ! is_wp_error( $many ) && $many[ $first['revision'] ]['revision'] === $first['revision'] && $many[ $second['revision'] ]['revision'] === $second['revision'] && $database->batch_select_count === $batch_before + 1 && $cache_changes_before_read === count( $GLOBALS['profile_foundation_cache_deletes'] ), 'History snapshots must use one prepared read without cache mutation.' );
	$queries_before_duplicate = count( $database->queries );
	$batch_before_duplicate = $database->batch_select_count;
	registration_publication_expect_error( $store->read_many( [ $first['revision'], $first['revision'] ] ), 'registration_configuration_invalid', 400, 'Duplicate history references' );
	registration_publication_assert( $queries_before_duplicate === count( $database->queries ) && $batch_before_duplicate === $database->batch_select_count, 'Duplicate history references must be rejected before a database query.' );
	registration_publication_expect_error( $store->read_many( array_fill( 0, 21, str_repeat( 'e', 64 ) ) ), 'registration_configuration_invalid', 400, 'An oversized history request' );

	$before_insert = $database->insert_count;
	$GLOBALS['profile_foundation_sanitizers']['*'] = static function( string $value ): string {
		$document = json_decode( $value );
		$document->published_by = 4;
		return (string) json_encode( $document );
	};
	$sanitizer = $store->create( registration_publication_form( false, 'Sanitizer' ), $catalogue_revision, $compiled_revision, 9 );
	unset( $GLOBALS['profile_foundation_sanitizers']['*'] );
	registration_publication_expect_error( $sanitizer, 'registration_storage_unavailable', 503, 'A sanitizer that changes the decoded snapshot' );
	registration_publication_assert( $before_insert === $database->insert_count, 'A changed sanitized document must not be inserted.' );
	$throwing_database = new ProfileRegistrationSnapshotDatabase();
	$throwing_store = new IARF_Registration_Snapshot_Store( $throwing_database );
	$GLOBALS['profile_foundation_sanitizers']['*'] = static function( string $value ): string {
		throw new RuntimeException( 'raw sanitizer failure detail' );
	};
	$throwing_sanitizer = $throwing_store->create( registration_publication_form( false, 'Throwing sanitizer' ), $catalogue_revision, $compiled_revision, 9 );
	unset( $GLOBALS['profile_foundation_sanitizers']['*'] );
	$throwing_error = registration_publication_expect_error( $throwing_sanitizer, 'registration_storage_uncertain', 503, 'A throwing native option sanitizer' );
	registration_publication_assert( 0 === $throwing_database->insert_count && [] === $throwing_database->rows && 'Registration configuration could not be verified after saving.' === $throwing_error->get_error_message() && ! str_contains( $throwing_error->get_error_message(), 'raw sanitizer failure detail' ), 'A throwing sanitizer must fail closed without an insert or raw exception disclosure.' );
	$readback_database = new ProfileRegistrationSnapshotDatabase();
	$readback_store = new IARF_Registration_Snapshot_Store( $readback_database );
	$readback_database->before_insert = static function( ProfileRegistrationSnapshotDatabase $db ): void {
		$db->read_failures = 1;
	};
	$cache_deletes_before_readback = count( $GLOBALS['profile_foundation_cache_deletes'] );
	$uncertain_snapshot = $readback_store->create( registration_publication_form( false, 'Persisted before failed readback' ), $catalogue_revision, $compiled_revision, 9 );
	registration_publication_expect_error( $uncertain_snapshot, 'registration_storage_uncertain', 503, 'A persisted snapshot with failed post-insert readback' );
	$readback_cache_deletes = array_slice( $GLOBALS['profile_foundation_cache_deletes'], $cache_deletes_before_readback );
	$readback_name = array_key_first( $readback_database->rows );
	registration_publication_assert( 1 === $readback_database->insert_count && is_string( $readback_name ) && in_array( [ $readback_name, 'options' ], $readback_cache_deletes, true ) && in_array( [ 'alloptions', 'options' ], $readback_cache_deletes, true ) && in_array( [ 'notoptions', 'options' ], $readback_cache_deletes, true ), 'A confirmed insert must invalidate option caches before a failed readback can return uncertainty.' );

	$database->read_failures = 1;
	registration_publication_expect_error( $store->read( $first['revision'] ), 'registration_storage_unavailable', 503, 'An unreadable snapshot' );
	$failed_database = new ProfileRegistrationSnapshotDatabase();
	$failed_database->insert_failure = true;
	$failed_store = new IARF_Registration_Snapshot_Store( $failed_database );
	registration_publication_expect_error( $failed_store->create( $composition, $catalogue_revision, $compiled_revision, 9 ), 'registration_storage_unavailable', 503, 'A failed snapshot insert' );
	registration_publication_assert( [] === $failed_database->rows, 'A failed snapshot insert must leave no row.' );

	$race_database = new ProfileRegistrationSnapshotDatabase();
	$race_store = new IARF_Registration_Snapshot_Store( $race_database );
	$race_database->before_insert = static function( ProfileRegistrationSnapshotDatabase $db ) use ( $race_store, $composition, $catalogue_revision, $compiled_revision ): void {
		$winner = $race_store->create( $composition, $catalogue_revision, $compiled_revision, 7 );
		registration_publication_assert( ! is_wp_error( $winner ), 'The synthetic snapshot race winner must commit.' );
	};
	$committed_before_race = count( array_filter( $GLOBALS['profile_foundation_actions'], static function( $action ) { return 'added_option' === $action[0]; } ) );
	$race_winner = $race_store->create( $composition, $catalogue_revision, $compiled_revision, 9 );
	$committed_after_race = count( array_filter( $GLOBALS['profile_foundation_actions'], static function( $action ) { return 'added_option' === $action[0]; } ) );
	registration_publication_assert( ! is_wp_error( $race_winner ) && 7 === $race_winner['published_by'] && $committed_after_race === $committed_before_race + 1 && 1 === count( $race_database->rows ), 'A concurrent identical insert must reuse the race winner without a second committed action.' );

	$hook_database = new ProfileRegistrationSnapshotDatabase();
	$hook_store = new IARF_Registration_Snapshot_Store( $hook_database );
	$GLOBALS['profile_foundation_action_handlers']['added_option'] = static function(): void { throw new RuntimeException( 'Synthetic committed hook failure.' ); };
	$hook_result = $hook_store->create( registration_publication_form( false, 'Hook failure' ), $catalogue_revision, $compiled_revision, 9 );
	unset( $GLOBALS['profile_foundation_action_handlers']['added_option'] );
	registration_publication_expect_error( $hook_result, 'registration_storage_uncertain', 503, 'A throwing committed snapshot hook' );
	registration_publication_assert( 1 === count( $hook_database->rows ), 'A committed hook failure must not claim that the already-inserted row was rolled back.' );
}

function registration_publication_test_service(): void {
	$GLOBALS['profile_foundation_actions'] = [];
	$GLOBALS['profile_foundation_cache_deletes'] = [];
	$GLOBALS['profile_foundation_action_handlers'] = [];
	$GLOBALS['profile_foundation_sanitizers'] = [];
	$configuration_database = new ProfileFoundationDatabase();
	$snapshot_database = new ProfileRegistrationSnapshotDatabase();
	$fixture = registration_publication_service( $configuration_database, $snapshot_database );
	$service = $fixture['service'];
	$initial = $service->read_admin_state();
	registration_publication_assert( ! is_wp_error( $initial ) && [ 'configuration_revision', 'native_signature', 'catalogue_revision', 'enabled', 'draft', 'draft_compilation', 'active_revision', 'active_composition', 'active_compilation', 'history' ] === array_keys( $initial ), 'Administrator state must expose exactly the publication contract.' );
	registration_publication_assert( true === $initial['enabled'] && null === $initial['draft'] && false === $initial['draft_compilation']['ok'] && null === $initial['active_revision'] && [] === $initial['history'], 'Legacy registration defaults must be readable without a write.' );
	registration_publication_expect_error( $service->read_public_schema(), 'registration_unavailable', 503, 'A public read without an active form' );
	registration_publication_assert( null === $service->read_active_schema(), 'Without a published form there is no registration text to declare.' );
	registration_publication_expect_error( $service->set_enabled( true, $initial['configuration_revision'], $initial['native_signature'] ), 'registration_unavailable', 503, 'Enabling without a valid active form' );
	registration_publication_assert( 1 === $configuration_database->insert_count && 0 === $snapshot_database->insert_count && 0 === $fixture['native_database']->update_count, 'Service reads must not create snapshots or perform native profile writes.' );

	$form = registration_publication_form();
	$form_before = serialize( $form );
	$preview_writes = $configuration_database->insert_count + $configuration_database->update_count + $snapshot_database->insert_count + $fixture['native_database']->update_count;
	$preview = $service->preview_draft( $form, $initial['configuration_revision'], $initial['native_signature'] );
	registration_publication_assert( ! is_wp_error( $preview ) && true === $preview['ok'] && is_array( $preview['schema'] ) && null === $preview['error_code'] && [] === $preview['errors'], 'Draft preview must return the compilation DTO without publication.' );
	$invalid_preview_form = $form;
	$invalid_preview_form['title'] = '';
	$invalid_preview = $service->preview_draft( $invalid_preview_form, $initial['configuration_revision'], $initial['native_signature'] );
	registration_publication_assert( ! is_wp_error( $invalid_preview ) && false === $invalid_preview['ok'] && null === $invalid_preview['schema'] && 'registration_form_invalid' === $invalid_preview['error_code'] && [] !== $invalid_preview['errors'], 'Invalid draft previews must return usable compilation errors.' );
	registration_publication_expect_error( $service->preview_draft( $form, str_repeat( 'f', 64 ), $initial['native_signature'] ), 'registration_configuration_conflict', 409, 'A stale preview token' );
	registration_publication_assert( $preview_writes === $configuration_database->insert_count + $configuration_database->update_count + $snapshot_database->insert_count + $fixture['native_database']->update_count && $form_before === serialize( $form ), 'Valid, invalid and stale previews must perform no writes and preserve input.' );
	$draft = $service->save_draft( $form, $initial['configuration_revision'], $initial['native_signature'] );
	registration_publication_assert( ! is_wp_error( $draft ) && true === $draft['success'] && $draft['state']['draft'] === $form && true === $draft['state']['draft_compilation']['ok'] && null === $draft['state']['active_revision'] && [] === $draft['state']['history'], 'Saving a draft must leave the live registration state unchanged.' );
	registration_publication_assert( $form_before === serialize( $form ) && 0 === $fixture['native_database']->update_count, 'Draft publication must preserve input data and avoid member-value writes.' );
	$catalogue_revision = $draft['state']['catalogue_revision'];
	$configuration_writes = $configuration_database->update_count + $configuration_database->insert_count;
	$draft_noop = $service->save_draft( $form, $draft['state']['configuration_revision'], $draft['state']['native_signature'] );
	registration_publication_assert( ! is_wp_error( $draft_noop ) && true === $draft_noop['success'] && $configuration_writes === $configuration_database->update_count + $configuration_database->insert_count, 'Saving a canonical no-op draft must not write configuration.' );
	$invalid_form = $form;
	$invalid_form['title'] = '';
	$invalid = $service->save_draft( $invalid_form, $draft['state']['configuration_revision'], $draft['state']['native_signature'] );
	registration_publication_expect_error( $invalid, 'registration_form_invalid', 400, 'An invalid draft composition' );
	$stale = $service->save_draft( $form, str_repeat( 'f', 64 ), $draft['state']['native_signature'] );
	registration_publication_expect_error( $stale, 'registration_configuration_conflict', 409, 'A stale draft token' );

	$published = $service->publish( $draft['state']['configuration_revision'], $draft['state']['native_signature'], 9 );
	registration_publication_assert( ! is_wp_error( $published ) && true === $published['success'] && is_string( $published['state']['active_revision'] ) && $published['state']['active_revision'] === $published['state']['history'][0]['revision'], 'Publication must activate a snapshot and place it first in bounded history.' );
	registration_publication_assert( $catalogue_revision === $published['state']['catalogue_revision'] && true === $published['state']['enabled'] && $published['state']['draft'] === $form, 'Publication must preserve the effective catalogue, enabled state, and saved draft.' );
	$first_revision = $published['state']['active_revision'];
	$public = $service->read_public_schema();
	registration_publication_assert( ! is_wp_error( $public ) && $public['revision'] === $published['state']['active_compilation']['schema']['revision'], 'Public reads must return the compiled active schema only.' );
	$first_snapshot = $fixture['snapshot_store']->read( $first_revision );
	registration_publication_assert( ! is_wp_error( $first_snapshot ) && 9 === $first_snapshot['published_by'], 'Publication receipts must identify the explicit positive administrator.' );
	$GLOBALS['profile_foundation_user_ids'][9] = (object) [ 'ID' => 9, 'display_name' => 'Ada Administrator' ];
	$named_state = $service->read_admin_state();
	registration_publication_assert( ! is_wp_error( $named_state ) && 'Ada Administrator' === ( $named_state['history'][0]['published_by_name'] ?? null ), 'History names the publisher from the current display name.' );
	unset( $GLOBALS['profile_foundation_user_ids'][9] );
	$unnamed_state = $service->read_admin_state();
	registration_publication_assert( ! is_wp_error( $unnamed_state ) && array_key_exists( 'published_by_name', $unnamed_state['history'][0] ) && null === $unnamed_state['history'][0]['published_by_name'], 'An unavailable publisher user leaves no display name.' );
	$GLOBALS['profile_foundation_user_ids'][9] = (object) [ 'ID' => 9 ];

	$explicit_default = registration_publication_form( true );
	$alternate_saved = $service->save_draft( $explicit_default, $published['state']['configuration_revision'], $published['state']['native_signature'] );
	registration_publication_assert( ! is_wp_error( $alternate_saved ) && $catalogue_revision === $alternate_saved['state']['catalogue_revision'], 'Draft-only edits must keep the field catalogue fingerprint stable.' );
	$second_published = $service->publish( $alternate_saved['state']['configuration_revision'], $alternate_saved['state']['native_signature'], 8 );
	registration_publication_assert( ! is_wp_error( $second_published ) && $second_published['state']['active_revision'] !== $first_revision && $second_published['state']['history'][0]['revision'] === $second_published['state']['active_revision'] && $second_published['state']['history'][1]['revision'] === $first_revision, 'Semantically identical compositions must remain separate newest-first history entries.' );
	$second_snapshot = $fixture['snapshot_store']->read( $second_published['state']['active_revision'] );
	registration_publication_assert( ! is_wp_error( $second_snapshot ) && 8 === $second_snapshot['published_by'] && $second_snapshot['compiled_revision'] === $first_snapshot['compiled_revision'], 'Equivalent public schemas retain distinct composition receipts.' );
	$second_stale_publisher = $service->publish( $alternate_saved['state']['configuration_revision'], $alternate_saved['state']['native_signature'], 8 );
	registration_publication_expect_error( $second_stale_publisher, 'registration_configuration_conflict', 409, 'A competing stale publisher' );

	$orphan_form = registration_publication_form( false, 'Orphan' );
	$orphan_compiled = $fixture['compiler']->compile( $orphan_form, $fixture['catalogue']->snapshot() );
	registration_publication_assert( ! is_wp_error( $orphan_compiled ), 'The orphan test composition must compile.' );
	$orphan = $fixture['snapshot_store']->create( $orphan_form, $catalogue_revision, $orphan_compiled['revision'], 9 );
	registration_publication_assert( ! is_wp_error( $orphan ), 'The orphan snapshot fixture must be stored.' );
	$reads_before_unlisted_restore = $snapshot_database->select_count;
	$unlisted_restore = $service->restore( $orphan['revision'], $second_published['state']['configuration_revision'], $second_published['state']['native_signature'], 9 );
	registration_publication_expect_error( $unlisted_restore, 'registration_configuration_invalid', 400, 'An unlisted immutable snapshot restore' );
	registration_publication_assert( $reads_before_unlisted_restore === $snapshot_database->select_count, 'An unlisted revision must be rejected before snapshot access.' );
	$reads_before_stale_restore = $snapshot_database->select_count;
	$stale_restore = $service->restore( $first_revision, str_repeat( 'f', 64 ), $second_published['state']['native_signature'], 9 );
	registration_publication_expect_error( $stale_restore, 'registration_configuration_conflict', 409, 'A restore with stale current tokens' );
	registration_publication_assert( $reads_before_stale_restore === $snapshot_database->select_count, 'Restore concurrency tokens must be checked before snapshot access.' );

	$restored = $service->restore( $first_revision, $second_published['state']['configuration_revision'], $second_published['state']['native_signature'], 9 );
	registration_publication_assert( ! is_wp_error( $restored ) && $restored['state']['active_revision'] === $first_revision && $restored['state']['draft'] === $form && $restored['state']['history'][0]['revision'] === $first_revision && $restored['state']['history'][1]['revision'] === $second_published['state']['active_revision'], 'A compatible listed restore must reactivate its composition and reorder history.' );
	$restored_snapshot = $fixture['snapshot_store']->read( $first_revision );
	registration_publication_assert( ! is_wp_error( $restored_snapshot ) && 9 === $restored_snapshot['published_by'], 'Restoring an identical snapshot must retain its original receipt.' );

	$closed = $service->set_enabled( false, $restored['state']['configuration_revision'], $restored['state']['native_signature'] );
	registration_publication_assert( ! is_wp_error( $closed ) && false === $closed['state']['enabled'] && $closed['state']['active_revision'] === $restored['state']['active_revision'] && $closed['state']['draft'] === $restored['state']['draft'] && $closed['state']['history'] === $restored['state']['history'] && $closed['state']['catalogue_revision'] === $restored['state']['catalogue_revision'], 'Disabling registration must change only enabled state and preserve the field catalogue fingerprint.' );
	registration_publication_expect_error( $service->read_public_schema(), 'registration_closed', 403, 'A public read while registration is disabled' );
	$closed_active = $service->read_active_schema();
	registration_publication_assert( is_array( $closed_active ) && $closed_active === $published['state']['active_compilation']['schema'], 'A closed form still declares its published text, compiled exactly as visitors would read it.' );
	$opened = $service->set_enabled( true, $closed['state']['configuration_revision'], $closed['state']['native_signature'] );
	registration_publication_assert( ! is_wp_error( $opened ) && true === $opened['state']['enabled'] && $opened['state']['catalogue_revision'] === $closed['state']['catalogue_revision'] && ! is_wp_error( $service->read_public_schema() ), 'Reopening requires a valid active composition and restores public availability without changing the catalogue fingerprint.' );

	$missing_revision = $second_published['state']['active_revision'];
	$snapshot_database = $fixture['snapshot_database'];
	$snapshot_database->remove( 'iarf_registration_snapshot_' . $missing_revision );
	$missing_state = $service->read_admin_state();
	registration_publication_assert( ! is_wp_error( $missing_state ) && 'missing' === $missing_state['history'][1]['status'] && null === $missing_state['history'][1]['published_at'], 'A missing listed snapshot must be represented as a missing history entry.' );
	$missing_restore = $service->restore( $missing_revision, $missing_state['configuration_revision'], $missing_state['native_signature'], 9 );
	registration_publication_expect_error( $missing_restore, 'registration_storage_unavailable', 503, 'A listed but missing snapshot restore' );
	registration_publication_assert( ! is_wp_error( $service->read_public_schema() ), 'A missing older history snapshot must not break the still-available active form.' );
	$snapshot_database->remove( 'iarf_registration_snapshot_' . $first_revision );
	registration_publication_expect_error( $service->read_public_schema(), 'registration_unavailable', 503, 'An active reference whose immutable row is missing' );
	registration_publication_assert( null === $service->read_active_schema(), 'An active reference without its snapshot declares no registration text.' );

	$GLOBALS['profile_foundation_userdata_reads'] = 0;
	$bounded_state = $service->read_admin_state();
	$available_publishers = is_wp_error( $bounded_state ) ? -1 : count( array_filter( $bounded_state['history'], static fn( array $entry ): bool => 'available' === ( $entry['status'] ?? null ) ) );
	registration_publication_assert( ! is_wp_error( $bounded_state ) && $available_publishers === $GLOBALS['profile_foundation_userdata_reads'], 'Publisher display names are the only user lookups and are bounded by the available history entries.' );
	registration_publication_assert( [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_wp_reads'] && [] === $GLOBALS['profile_foundation_setter_calls'] && [] === $GLOBALS['profile_foundation_hidden_calls'] && 0 === $GLOBALS['profile_foundation_user_meta_reads'] && 0 === $GLOBALS['profile_foundation_relationship_reads'], 'Publication service operations must not read or mutate member values, accounts, privacy, approvals, or relationships.' );
	registration_publication_assert( [] === array_filter( $snapshot_database->queries, static function( $query ) { return preg_match( '/\A\s*(CREATE|ALTER|DROP|DELETE)\b/i', $query ) === 1; } ), 'Snapshot reads and writes must not perform DDL, deletion, or cleanup.' );
	registration_publication_assert( [] === array_filter( $snapshot_database->queries, static function( $query ) { return str_contains( $query, 'iarf_profile_configuration_v1' ); } ), 'Snapshot reads must never accept or query an arbitrary configuration option name.' );
}

function registration_publication_test_v2_snapshot(): void {
	$GLOBALS['profile_foundation_actions'] = [];
	$GLOBALS['profile_foundation_cache_deletes'] = [];
	$GLOBALS['profile_foundation_action_handlers'] = [];
	$GLOBALS['profile_foundation_sanitizers'] = [];
	$configuration_database = new ProfileFoundationDatabase();
	$snapshot_database = new ProfileRegistrationSnapshotDatabase();
	$fixture = registration_publication_v2_service( $configuration_database, $snapshot_database );
	$service = $fixture['service'];
	$initial = $service->read_admin_state();
	registration_publication_assert( ! is_wp_error( $initial ) && null === $initial['active_revision'], 'The actual V2 service fixture starts without an active composition.' );
	$form = registration_publication_v2_form();
	$form_before = serialize( $form );
	$preview = $service->preview_draft( $form, $initial['configuration_revision'], $initial['native_signature'] );
	registration_publication_assert( ! is_wp_error( $preview ) && true === $preview['ok'] && 2 === ( $preview['schema']['schema_version'] ?? null ), 'The actual FormService previews the V2 composition: ' . var_export( $preview, true ) );
	$saved = $service->save_draft( $form, $initial['configuration_revision'], $initial['native_signature'] );
	registration_publication_assert( ! is_wp_error( $saved ) && $saved['state']['draft'] === $form && true === $saved['state']['draft_compilation']['ok'], 'The actual configuration store saves the V2 draft with its compiled rules.' );
	$published = $service->publish( $saved['state']['configuration_revision'], $saved['state']['native_signature'], 9 );
	registration_publication_assert( ! is_wp_error( $published ) && 2 === $published['state']['active_compilation']['schema']['schema_version'], 'The actual FormService publishes and compiles the V2 snapshot.' );
	$first_revision = $published['state']['active_revision'];
	$first_snapshot = $fixture['snapshot_store']->read( $first_revision );
	registration_publication_assert( ! is_wp_error( $first_snapshot ) && $form === $first_snapshot['composition'] && 9 === $first_snapshot['published_by'], 'A published V2 composition reads back exactly and retains its original receipt.' );
	$document_name = 'iarf_registration_snapshot_' . $first_revision;
	$document = json_decode( $snapshot_database->rows[ $document_name ] );
	registration_publication_assert( JSON_ERROR_NONE === json_last_error() && 1 === $document->schema_version && 2 === $document->composition->schema_version, 'The immutable snapshot envelope remains V1 while its composition is V2.' );
	$stored_items = [];
	foreach ( $document->composition->sections[0]->items as $item ) {
		$stored_items[ $item->id ] = $item;
	}
	registration_publication_assert( $stored_items['country-item']->selection instanceof stdClass && [] === get_object_vars( $stored_items['country-item']->selection ), 'An empty selection map persists as an empty JSON object.' );
	registration_publication_assert( null === $stored_items['interests-item']->selection->min && null === $stored_items['interests-item']->selection->max && is_array( $stored_items['interests-item']->selection->exclusive_groups ) && array_is_list( $stored_items['interests-item']->selection->exclusive_groups ) && is_array( $stored_items['interests-item']->selection->exclude_when ) && array_is_list( $stored_items['interests-item']->selection->exclude_when ), 'Null bounds and selection lists preserve their JSON types.' );
	registration_publication_assert( 'neq' === $stored_items['country-item']->when->op && 'not_answered' === $stored_items['hint-item']->when->op, 'Negative and presence conditions persist as V2 composition data.' );
	$composition_validator = new IARF_Profile_Configuration_Store();
	registration_publication_assert( $composition_validator->validate_composition_json( $document->composition ), 'The shared JSON validator accepts the stored V2 composition shape.' );
	$list_selection = json_decode( json_encode( $document->composition ) );
	foreach ( $list_selection->sections[0]->items as $item ) {
		if ( 'country-item' === $item->id ) {
			$item->selection = [];
			break;
		}
	}
	registration_publication_assert( ! $composition_validator->validate_composition_json( $list_selection ), 'An empty list cannot substitute for the V2 selection object.' );
	$mislabelled_v1 = json_decode( json_encode( $document->composition ) );
	$mislabelled_v1->schema_version = 1;
	registration_publication_assert( ! $composition_validator->validate_composition_json( $mislabelled_v1 ), 'V2 predicates and selection extensions cannot be mislabeled as V1.' );
	$unknown_version = json_decode( json_encode( $document->composition ) );
	$unknown_version->schema_version = 3;
	registration_publication_assert( ! $composition_validator->validate_composition_json( $unknown_version ), 'Unknown future composition versions are rejected.' );
	$valid_document_json = $snapshot_database->rows[ $document_name ];
	$invalid_document = json_decode( $valid_document_json );
	foreach ( $invalid_document->composition->sections[0]->items as $item ) {
		if ( 'country-item' === $item->id ) {
			$item->selection = [];
			break;
		}
	}
	$snapshot_database->rows[ $document_name ] = (string) json_encode( $invalid_document );
	registration_publication_expect_error( $fixture['snapshot_store']->read( $first_revision ), 'registration_storage_unavailable', 503, 'A V2 snapshot with a list-shaped selection object' );
	$snapshot_database->rows[ $document_name ] = $valid_document_json;
	$many = $fixture['snapshot_store']->read_many( [ $first_revision ] );
	registration_publication_assert( ! is_wp_error( $many ) && $many[ $first_revision ]['composition'] === $form, 'History batch reads retain strict V2 composition shapes.' );
	$public = $service->read_public_schema();
	registration_publication_assert( ! is_wp_error( $public ) && 2 === $public['schema_version'], 'Public schema reads recompile the V2 snapshot.' );
	$public_items = [];
	foreach ( $public['sections'][0]['items'] as $item ) {
		$public_items[ $item['id'] ] = $item;
	}
	registration_publication_assert( [ 'width' => 'full' ] === $public_items['country-item']['presentation'] && [ 'width' => 'half' ] === $public_items['interests-item']['presentation'], 'Published V2 width values retain item overrides and field-policy defaults: ' . var_export( [ $public_items['country-item']['presentation'], $public_items['interests-item']['presentation'] ], true ) );
	registration_publication_assert( [ 'value' => 'pl', 'label' => 'pl' ] === $public_items['country-item']['choices'][0], 'The public schema retains Native choice storage values and labels.' );
	registration_publication_assert( $form_before === serialize( $form ) && ! property_exists( $document, 'answers' ) && ! str_contains( $snapshot_database->rows[ $document_name ], 'member@example.test' ) && ! str_contains( $snapshot_database->rows[ $document_name ], 'member-secret' ), 'Snapshots remain immutable, composition-only, and free of account answers.' );

	$second_form = registration_publication_v2_form( 'V2 Registration Two' );
	$second_saved = $service->save_draft( $second_form, $published['state']['configuration_revision'], $published['state']['native_signature'] );
	registration_publication_assert( ! is_wp_error( $second_saved ), 'A distinct V2 composition remains saveable.' );
	$second_published = $service->publish( $second_saved['state']['configuration_revision'], $second_saved['state']['native_signature'], 8 );
	registration_publication_assert( ! is_wp_error( $second_published ) && $second_published['state']['history'][1]['revision'] === $first_revision, 'V2 publication adds a distinct immutable history entry.' );
	$history = $fixture['snapshot_store']->read_many( [ $second_published['state']['active_revision'], $first_revision ] );
	registration_publication_assert( ! is_wp_error( $history ) && $history[ $first_revision ]['composition'] === $form, 'V2 history snapshots batch-read the earlier exact composition.' );
	$restored = $service->restore( $first_revision, $second_published['state']['configuration_revision'], $second_published['state']['native_signature'], 7 );
	registration_publication_assert( ! is_wp_error( $restored ) && $restored['state']['active_revision'] === $first_revision && $restored['state']['active_composition'] === $form, 'The actual FormService restores a V2 snapshot from history.' );
	$restored_receipt = $fixture['snapshot_store']->read( $first_revision );
	registration_publication_assert( ! is_wp_error( $restored_receipt ) && 9 === $restored_receipt['published_by'], 'V2 restore/reuse preserves the first publication receipt.' );

	$raced_form = registration_publication_v2_form( 'V2 Raced Composition' );
	$raced_saved = $service->save_draft( $raced_form, $restored['state']['configuration_revision'], $restored['state']['native_signature'] );
	registration_publication_assert( ! is_wp_error( $raced_saved ), 'A new V2 candidate saves before the synthetic race.' );
	$snapshot_database->before_insert = static function() use ( $configuration_database ): void {
		$raw = $configuration_database->raw();
		if ( is_string( $raw ) ) {
			$configuration_database->set_raw( "\n" . $raw );
		}
	};
	$raced_publish = $service->publish( $raced_saved['state']['configuration_revision'], $raced_saved['state']['native_signature'], 7 );
	registration_publication_expect_error( $raced_publish, 'registration_configuration_conflict', 409, 'A V2 publish racing a configuration change' );
	$after_race = $service->read_admin_state();
	registration_publication_assert( ! is_wp_error( $after_race ) && $after_race['active_revision'] === $first_revision && $after_race['history'][0]['revision'] === $first_revision, 'A raced V2 publication cannot replace the active snapshot or history.' );
	$GLOBALS['profile_foundation_userdata_reads'] = 0;
	$v2_bounded_state = $service->read_admin_state();
	$v2_available_publishers = is_wp_error( $v2_bounded_state ) ? -1 : count( array_filter( $v2_bounded_state['history'], static fn( array $entry ): bool => 'available' === ( $entry['status'] ?? null ) ) );
	registration_publication_assert( ! is_wp_error( $v2_bounded_state ) && $v2_available_publishers === $GLOBALS['profile_foundation_userdata_reads'], 'V2 publisher display names are the only user lookups and are bounded by the available history entries.' );
	registration_publication_assert( [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_wp_reads'] && [] === $GLOBALS['profile_foundation_setter_calls'] && [] === $GLOBALS['profile_foundation_hidden_calls'] && 0 === $GLOBALS['profile_foundation_user_meta_reads'] && 0 === $GLOBALS['profile_foundation_relationship_reads'], 'V2 snapshot publication and restore do not read or mutate member answers.' );
}

function registration_publication_test_orphan_and_uncertainty(): void {
	$configuration_database = new ProfileFoundationDatabase();
	$snapshot_database = new ProfileRegistrationSnapshotDatabase();
	$fixture = registration_publication_service( $configuration_database, $snapshot_database );
	$state = $fixture['service']->read_admin_state();
	$form = registration_publication_form();
	$draft = $fixture['service']->save_draft( $form, $state['configuration_revision'], $state['native_signature'] );
	registration_publication_assert( ! is_wp_error( $draft ), 'The race fixture must save a draft.' );
	$snapshot_database->before_insert = static function() use ( $configuration_database ): void {
		$raw = $configuration_database->raw();
		if ( is_string( $raw ) ) {
			$configuration_database->set_raw( "\n" . $raw );
		}
	};
	$orphaned_publish = $fixture['service']->publish( $draft['state']['configuration_revision'], $draft['state']['native_signature'], 9 );
	registration_publication_expect_error( $orphaned_publish, 'registration_configuration_conflict', 409, 'A stale publisher racing after snapshot creation' );
	$after_race = $fixture['service']->read_admin_state();
	registration_publication_assert( ! is_wp_error( $after_race ) && null === $after_race['active_revision'] && [] === $after_race['history'] && 1 === count( $snapshot_database->rows ), 'A created orphan snapshot must not activate or enter history after a stale configuration race.' );

	$orphan_name = array_key_first( $snapshot_database->rows );
	$orphan_form = $form;
	$catalogue_revision = $draft['state']['catalogue_revision'];
	$orphan_compiled = $fixture['compiler']->compile( $orphan_form, $fixture['catalogue']->snapshot() );
	registration_publication_assert( ! is_wp_error( $orphan_compiled ), 'The raced orphan composition must remain compatible.' );
	$orphan_document = json_decode( $snapshot_database->rows[ $orphan_name ] );
	$orphan_document->composition->title = 'Contradictory';
	$snapshot_database->rows[ $orphan_name ] = (string) json_encode( $orphan_document );
	$revision = substr( $orphan_name, strlen( 'iarf_registration_snapshot_' ) );
	registration_publication_expect_error( $fixture['snapshot_store']->read( $revision ), 'registration_storage_unavailable', 503, 'A contradictory snapshot collision' );
	$before = $snapshot_database->insert_count;
	$collision = $fixture['snapshot_store']->create( $orphan_form, $catalogue_revision, $orphan_compiled['revision'], 9 );
	registration_publication_assert( is_wp_error( $collision ) && $before === $snapshot_database->insert_count, 'A corrupt immutable row must not be overwritten or repaired.' );

	$uncertain_db = new ProfileFoundationDatabase();
	$uncertain_snapshots = new ProfileRegistrationSnapshotDatabase();
	$uncertain_fixture = registration_publication_service( $uncertain_db, $uncertain_snapshots );
	$initial = $uncertain_fixture['service']->read_admin_state();
	$GLOBALS['profile_foundation_filters']['pre_update_option_iarf_profile_configuration_v1'] = static function( string $json ): string {
		$document = json_decode( $json );
		$document->registration->draft->title = 'Filtered after validation';
		return (string) json_encode( $document );
	};
	$filtered = $uncertain_fixture['service']->save_draft( $form, $initial['configuration_revision'], $initial['native_signature'] );
	unset( $GLOBALS['profile_foundation_filters']['pre_update_option_iarf_profile_configuration_v1'] );
	registration_publication_expect_error( $filtered, 'registration_storage_uncertain', 503, 'A configuration filter that changes the intended draft' );
	$filtered_state = $uncertain_fixture['service']->read_admin_state();
	registration_publication_assert( ! is_wp_error( $filtered_state ) && 'Filtered after validation' === $filtered_state['draft']['title'], 'An altered committed filter result must be visible to readback while the service withholds success.' );

	$native_config = new ProfileFoundationDatabase();
	$native_snapshots = new ProfileRegistrationSnapshotDatabase();
	$native_fixture = registration_publication_service( $native_config, $native_snapshots );
	$native_initial = $native_fixture['service']->read_admin_state();
	$native_draft = $native_fixture['service']->save_draft( $form, $native_initial['configuration_revision'], $native_initial['native_signature'] );
	registration_publication_assert( ! is_wp_error( $native_draft ), 'The native-race fixture must save a draft.' );
	$GLOBALS['profile_foundation_action_handlers']['add_option'] = static function( string $option_name ): void {
		if ( str_starts_with( $option_name, 'iarf_registration_snapshot_' ) ) {
			$GLOBALS['profile_foundation_fields'][1]->can_delete = '0';
		}
	};
	$native_race = $native_fixture['service']->publish( $native_draft['state']['configuration_revision'], $native_draft['state']['native_signature'], 9 );
	unset( $GLOBALS['profile_foundation_action_handlers']['add_option'] );
	registration_publication_expect_error( $native_race, 'registration_configuration_conflict', 409, 'A native definition changed between compilation and configuration CAS' );
	$native_after = $native_fixture['service']->read_admin_state();
	registration_publication_assert( ! is_wp_error( $native_after ) && null === $native_after['active_revision'] && [] === $native_after['history'] && 1 === count( $native_snapshots->rows ), 'A native-signature race may leave an orphan snapshot but must not activate it.' );

	$policy_fixture = registration_publication_service( new ProfileFoundationDatabase(), new ProfileRegistrationSnapshotDatabase() );
	$policy_initial = $policy_fixture['service']->read_admin_state();
	$policy_draft = $policy_fixture['service']->save_draft( $form, $policy_initial['configuration_revision'], $policy_initial['native_signature'] );
	$policy_published = $policy_fixture['service']->publish( $policy_draft['state']['configuration_revision'], $policy_draft['state']['native_signature'], 9 );
	$policy_snapshot = $policy_fixture['configuration_store']->read();
	$changed_policy = $policy_snapshot['configuration'];
	$changed_policy['policies']['profile.count']['enabled'] = false;
	$policy_write = $policy_fixture['configuration_store']->write( $policy_snapshot, $changed_policy );
	$changed_policy_state = $policy_fixture['service']->read_admin_state();
	registration_publication_assert( ! is_wp_error( $policy_published ) && true === $policy_write['ok'] && ! is_wp_error( $changed_policy_state ) && $policy_published['state']['catalogue_revision'] !== $changed_policy_state['catalogue_revision'], 'A field policy change must invalidate the published form compatibility fingerprint.' );
	registration_publication_expect_error( $policy_fixture['service']->read_public_schema(), 'registration_unavailable', 503, 'An active composition made incompatible by a current field policy' );
}

function registration_publication_test_config_faults(): void {
	$GLOBALS['profile_foundation_action_handlers'] = [];
	$race_configuration = new ProfileFoundationDatabase();
	$race_snapshots = new ProfileRegistrationSnapshotDatabase();
	$race_fixture = registration_publication_service( $race_configuration, $race_snapshots );
	$race_state = $race_fixture['service']->read_admin_state();
	$race_configuration->force_zero_update = true;
	$no_rows = $race_fixture['service']->save_draft( registration_publication_form(), $race_state['configuration_revision'], $race_state['native_signature'] );
	$race_configuration->force_zero_update = false;
	registration_publication_expect_error( $no_rows, 'registration_storage_unavailable', 503, 'A configuration CAS that updates no row' );
	$unchanged = $race_fixture['service']->read_admin_state();
	registration_publication_assert( ! is_wp_error( $unchanged ) && null === $unchanged['draft'], 'A failed pre-commit configuration CAS must not report or persist a draft.' );

	$readback_configuration = new ProfileFoundationDatabase();
	$readback_snapshots = new ProfileRegistrationSnapshotDatabase();
	$readback_fixture = registration_publication_service( $readback_configuration, $readback_snapshots );
	$readback_state = $readback_fixture['service']->read_admin_state();
	$readback_configuration->before_update = static function( ProfileFoundationDatabase $database ): void { $database->read_failures = 1; };
	$uncertain_readback = $readback_fixture['service']->save_draft( registration_publication_form(), $readback_state['configuration_revision'], $readback_state['native_signature'] );
	registration_publication_expect_error( $uncertain_readback, 'registration_storage_uncertain', 503, 'A failed post-commit configuration readback' );
	$persisted = $readback_fixture['configuration_store']->read();
	registration_publication_assert( ! empty( $persisted['ok'] ) && 'Register' === $persisted['configuration']['registration']['draft']['title'], 'An uncertain post-commit readback may leave the candidate persisted and must not imply rollback.' );

	$hook_configuration = new ProfileFoundationDatabase();
	$hook_snapshots = new ProfileRegistrationSnapshotDatabase();
	$hook_fixture = registration_publication_service( $hook_configuration, $hook_snapshots );
	$hook_state = $hook_fixture['service']->read_admin_state();
	$GLOBALS['profile_foundation_action_handlers']['update_option_iarf_profile_configuration_v1'] = static function(): void { throw new RuntimeException( 'Synthetic committed configuration hook failure.' ); };
	$hook_failure = $hook_fixture['service']->save_draft( registration_publication_form(), $hook_state['configuration_revision'], $hook_state['native_signature'] );
	unset( $GLOBALS['profile_foundation_action_handlers']['update_option_iarf_profile_configuration_v1'] );
	registration_publication_expect_error( $hook_failure, 'registration_storage_uncertain', 503, 'A throwing committed configuration hook' );
	$hook_persisted = $hook_fixture['configuration_store']->read();
	registration_publication_assert( ! empty( $hook_persisted['ok'] ) && 'Register' === $hook_persisted['configuration']['registration']['draft']['title'], 'Committed hook exceptions must preserve evidence that the draft may already be stored.' );
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( string $name ) {
		return $GLOBALS['publication_transients'][ $name ] ?? false;
	}
	function set_transient( string $name, $value, int $expiration = 0 ): bool {
		$GLOBALS['publication_transients'][ $name ] = $value;
		return true;
	}
}

registration_publication_test_configuration_and_snapshot_store();
registration_publication_test_service();
registration_publication_test_v2_snapshot();
registration_publication_test_orphan_and_uncertainty();
registration_publication_test_config_faults();
echo "registration form publication fixtures passed\n";
