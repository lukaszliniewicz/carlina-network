<?php
declare( strict_types = 1 );

/** Real publication/compiler/validators/service with a synthetic Native journal backend. */
function __( string $text, string $domain ): string { return $text; }
function wp_salt( $scheme ): string { return str_repeat( 'federated-fixture-salt-', 8 ); }
function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['registration_test_options'][ $name ] ?? $default; }
function username_exists( $name ): bool { return isset( $GLOBALS['federated_existing'][ $name ] ); }
function email_exists( $email ): bool { return isset( $GLOBALS['federated_existing'][ $email ] ); }
function has_filter( $hook ): bool { return false; }
function get_transient( $key ): bool { return false; }
function set_transient( $key, $value, $ttl ): bool { return true; }
function wp_unslash( $value ): string { return $value; }
function iarf_rate_limit_identity( ...$arguments ): bool { return false; }
function sanitize_text_field( $value ): string { return strip_tags( $value ); }
function get_user_meta( $id, $key = '', $single = false ): mixed { return $GLOBALS['federated_meta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ): void { $GLOBALS['federated_meta'][ $id ][ $key ] = $value; }
function sanitize_user( $username, $strict = false ): string { return preg_replace( '/[^a-zA-Z0-9_.@-]/', '', $username ); }
function validate_username( $username ): bool { return '' !== $username && sanitize_user( $username, true ) === $username; }
function sanitize_email( $email ): string { return $email; }
final class IARF_Registration_Native_Adapter {
	public int $creates = 0; public array $account = []; public array $signup_values = []; public array $policy = [ 'approval_mode' => 'manual', 'notifications' => 'review' ];
	public function available(): bool { return true; }
	public function preflight(): true|WP_Error { return true; }
	public function create_signup( $account, $native_values, $consents, $hash, $revision ): int { ++$this->creates; $this->account = $account; $this->signup_values = $native_values; foreach ( $native_values as $id => $value ) { $GLOBALS['profile_foundation_values'][ $id ][81] = $value; } return 71; }
	public function find_owned_signup( ...$args ): int { return 71; }
	public function read_owned_signup( ...$args ): object { return (object) [ 'active' => false ]; }
	public function activate( $id, $account, $consents, $hash, $revision, $name ): int { $GLOBALS['federated_existing'][ $account['username'] ] = true; $GLOBALS['federated_existing'][ $account['email'] ] = true; $GLOBALS['profile_foundation_user_ids'][81] = (object) [ 'ID' => 81 ]; $GLOBALS['federated_meta'][81] = [ 'iarf_registration_attempt' => $hash, 'iarf_registration_schema_revision' => $revision, 'iarf_registration_incomplete' => '1', 'iarf_approval_status' => 'pending' ]; return 81; }
	public function owned_account( ...$args ): int { return 81; }
	public function recorded_policy_for_signup( ...$args ): array { return $this->policy; }
	public function strip_completed_signup( ...$args ): true { return true; }
	public function approval_mode_for_user( $id ): string { return $this->policy['approval_mode']; }
}
final class IARF_Registration_Attempt_Store {
	public ?array $record = null; public bool $locked = false; public bool $busy = false; public int $claims = 0; public int $acquires = 0; public array $states = [];
	public function acquire(): true|WP_Error { ++$this->acquires; if ( $this->busy ) { return new WP_Error( 'registration_busy', '', [ 'status' => 409 ] ); } $this->locked = true; return true; }
	public function release(): true { $this->locked = false; return true; }
	public function acquire_identity( string $username, string $email ): true { return true; }
	public function read( $hash ): ?array { return $this->record; }
	public function claim( $hash, $payload, $revision ): array { ++$this->claims; return [ 'record' => $this->record = [ 'payload_hash' => $payload, 'schema_revision' => $revision, 'state' => 'claimed' ] ]; }
	public function checkpoint( $record, $state, $signup = null, $user = null ): array { $this->states[] = $state; $record['state'] = $state; if ( null !== $signup ) { $record['signup_id'] = $signup; } if ( null !== $user ) { $record['user_id'] = $user; } return $this->record = $record; }
}
require __DIR__ . '/registration_form_publication_test.php';
$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $root . 'profiles/class-registration-answer-validator.php';
require $root . 'profiles/class-profile-value-service.php';
require $root . 'profiles/class-registration-service.php';
require $root . 'identity/class-google-identity-configuration.php';
require $root . 'identity/class-registration-context-compiler.php';
$assertions = 0;
function federated_assert( bool $ok, string $message ): void { global $assertions; if ( ! $ok ) { throw new RuntimeException( $message ); } ++$assertions; }
$fixture = registration_publication_service( new ProfileFoundationDatabase(), new ProfileRegistrationSnapshotDatabase() ); $forms = $fixture['service'];
$state = $forms->read_admin_state(); $saved = $forms->save_draft( registration_publication_form(), $state['configuration_revision'], $state['native_signature'] ); $forms->publish( $saved['state']['configuration_revision'], $saved['state']['native_signature'], 9 );
$local = $forms->read_submission_context();
federated_assert( is_array( $local ) && isset( $local['composition'], $local['registry'], $local['prospective_member_types'] ), 'Private submission context exposes exact fresh compilation inputs.' );
$public = $forms->read_public_schema(); federated_assert( ! isset( $public['composition'], $public['registry'], $public['prospective_member_types'] ) && $public === $local['schema'], 'Public form schema excludes private compilation inputs.' );
$adapter = new IARF_BuddyPress_Field_Adapter( $fixture['native_database'] ); $value_validator = new IARF_Profile_Value_Validator( $adapter ); $answer_validator = new IARF_Registration_Answer_Validator( $fixture['compiler'], $value_validator ); $native = new IARF_Registration_Native_Adapter(); $attempts = new IARF_Registration_Attempt_Store();
$service = new IARF_Registration_Service( $forms, $answer_validator, $value_validator, $adapter, $native, $attempts );
$fed = ( new IARF_Registration_Context_Compiler() )->compile( $local, [ 'profile.count' ] ); $revision = $fed['context_revision']; $key = 'synthetic-federated-key-0001'; $account = [ 'username' => 'fixture_google', 'email' => 'fixture-google@example.test', 'password' => str_repeat( 'x', 64 ) ];
$GLOBALS['profile_foundation_current_user'] = 0;
$forged = $service->submit_federated( [ 'profile-count' => '2', 'account-email' => 'attacker@example.test' ], $revision, $key, $account, [ 'profile.count' ] ); federated_assert( $forged instanceof WP_Error && 0 === $attempts->acquires && 0 === $native->creates, 'Internal federated API rejects client account values before journal/Native writes.' );
$stale = $service->submit_federated( [ 'profile-count' => '2' ], str_repeat( 'a', 64 ), $key, $account, [ 'profile.count' ] ); federated_assert( $stale instanceof WP_Error && 0 === $attempts->acquires, 'Stale contextual revision rejects before journal acquisition.' );
$attempts->busy = true; $busy = $service->submit_federated( [ 'profile-count' => '2' ], $revision, $key, $account, [ 'profile.count' ] ); federated_assert( $busy instanceof WP_Error && 'registration_busy' === $busy->get_error_code() && 0 === $native->creates, 'Concurrent journal acquisition prevents Native creation.' ); $attempts->busy = false;
$missing = $service->submit_federated( [], $revision, $key, $account, [ 'profile.count' ] ); federated_assert( $missing instanceof WP_Error && 'registration_values_invalid' === $missing->get_error_code() && 0 === $attempts->claims && ! $attempts->locked, 'Actual validator still requires contextual required profile fields and releases mutex.' );
$first = $service->submit_federated( [ 'profile-count' => '2' ], $revision, $key, $account, [ 'profile.count' ] );
federated_assert( is_array( $first ) && 'manual' === $first['approval_mode'] && 1 === $native->creates && $native->account === $account && '0' === get_user_meta( 81, 'iarf_registration_incomplete', true ), 'Valid federated context uses ordinary Native journal, internal credentials and manual policy.' );
federated_assert( [ 'signup_intent', 'signup_created', 'activation_intent', 'activated', 'profiles_saved', 'completed' ] === $attempts->states && ! $attempts->locked, 'Journal lifecycle and release stay authoritative.' );
federated_assert( ! str_contains( json_encode( $first ), str_repeat( 'x', 64 ) ) && ! isset( $first['user_id'], $first['username'], $first['email'], $first['password'] ), 'Success returns only public policy outcome, no account IDs or credentials.' );
$retry = $service->submit_federated( [ 'profile-count' => '2' ], $revision, $key, $account, [ 'profile.count' ] ); federated_assert( $retry === $first && 1 === $native->creates && 1 === $attempts->claims, 'Exact retry reuses one completed registration.' );
$changed = $service->submit_federated( [ 'profile-count' => '3' ], $revision, $key, $account, [ 'profile.count' ] ); federated_assert( $changed instanceof WP_Error && 1 === $native->creates, 'Changed retry body cannot create/update another account.' );
$GLOBALS['profile_foundation_current_user'] = 9; federated_assert( $service->submit_federated( [ 'profile-count' => '2' ], $revision, $key, $account, [ 'profile.count' ] ) instanceof WP_Error && $service->submit( [], $local['schema']['revision'], $key ) instanceof WP_Error, 'Signed-in guards remain unchanged on both submission APIs.' );
// A link-role website question is cleaned before the pending signup and after activation.
$link_config_db = new ProfileFoundationDatabase();
$link_snapshot_db = new ProfileRegistrationSnapshotDatabase();
profile_foundation_setup_native();
$link_native_db = new ProfileFoundationDatabase();
$GLOBALS['profile_foundation_native_database'] = $link_native_db;
$link_adapter = new IARF_BuddyPress_Field_Adapter( $link_native_db );
$link_store = new IARF_Profile_Configuration_Store( $link_config_db );
$link_config = profile_foundation_config(
	[ 'profile.count' => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => null ], 'profile.website' => [ 'provider' => 'buddypress', 'field_id' => 12, 'semantic_role' => 'link.website' ] ],
	[ 'profile.count' => profile_foundation_policy( [ 'edit_contexts' => [ 'registration' ] ] ), 'profile.website' => profile_foundation_policy( [ 'edit_contexts' => [ 'registration' ] ] ) ]
);
federated_assert( true === $link_store->write( $link_store->read(), $link_config )['ok'], 'The link-question configuration persists.' );
$link_catalogue = new IARF_Profile_Field_Catalogue( $link_store, $link_adapter );
$link_compiler = new IARF_Registration_Form_Compiler();
$link_forms = new IARF_Registration_Form_Service( $link_store, $link_catalogue, $link_compiler, new IARF_Registration_Snapshot_Store( $link_snapshot_db ) );
$link_form = registration_publication_form();
$link_form['sections'][0]['items'][] = [ 'id' => 'website-item', 'kind' => 'profile', 'field_key' => 'profile.website', 'required' => false ];
$link_state = $link_forms->read_admin_state();
$link_saved = $link_forms->save_draft( $link_form, $link_state['configuration_revision'], $link_state['native_signature'] );
federated_assert( is_array( $link_saved ) && true === $link_saved['success'], 'The link-question draft saves.' );
$link_published = $link_forms->publish( $link_saved['state']['configuration_revision'], $link_saved['state']['native_signature'], 9 );
federated_assert( is_array( $link_published ) && true === $link_published['success'], 'The link-question form publishes.' );
$link_local = $link_forms->read_submission_context();
$link_validator = new IARF_Profile_Value_Validator( $link_adapter );
$link_answers = new IARF_Registration_Answer_Validator( $link_compiler, $link_validator );
$link_native = new IARF_Registration_Native_Adapter();
$link_attempts = new IARF_Registration_Attempt_Store();
$link_service = new IARF_Registration_Service( $link_forms, $link_answers, $link_validator, $link_adapter, $link_native, $link_attempts );
$GLOBALS['profile_foundation_current_user'] = 0;
$link_result = $link_service->submit( [ 'account-username' => 'link_member', 'account-email' => 'link-member@example.test', 'account-password' => 'Synthetic-password-19!', 'account-confirm' => 'Synthetic-password-19!', 'profile-count' => '2', 'website-item' => 'example.org/path?utm_source=x&a=1' ], $link_local['schema']['revision'], 'link-question-key-0001' );
federated_assert( is_array( $link_result ) && true === $link_result['success'] && 1 === $link_native->creates, 'The link-question registration completes.' );
federated_assert( 'https://example.org/path?a=1' === ( $link_native->signup_values[12] ?? null ), 'The pending signup receives the cleaned website address.' );
federated_assert( 'https://example.org/path?a=1' === ( $GLOBALS['profile_foundation_values'][12][81] ?? null ), 'The activated profile stores the cleaned website address.' );
$link_attempts->record = null;
$link_refused = $link_service->submit( [ 'account-username' => 'link_refused', 'account-email' => 'link-refused@example.test', 'account-password' => 'Synthetic-password-19!', 'account-confirm' => 'Synthetic-password-19!', 'profile-count' => '2', 'website-item' => 'ftp://example.org' ], $link_local['schema']['revision'], 'link-refused-key-0001' );
federated_assert( $link_refused instanceof WP_Error && 'Enter an http or https address.' === ( $link_refused->get_error_data()['errors']['website-item'] ?? null ), 'A wrong website keeps the cleaner message beside the question.' );
$link_attempts->record = null;
$link_empty = $link_service->submit( [ 'account-username' => 'link_empty', 'account-email' => 'link-empty@example.test', 'account-password' => 'Synthetic-password-19!', 'account-confirm' => 'Synthetic-password-19!', 'profile-count' => '2', 'website-item' => '' ], $link_local['schema']['revision'], 'link-empty-key-0001' );
federated_assert( is_array( $link_empty ) && true === $link_empty['success'] && '' === ( $link_native->signup_values[12] ?? null ), 'An empty optional website question passes registration.' );

printf( "Google federated registration service fixtures passed (%d assertions).\n", $assertions );
