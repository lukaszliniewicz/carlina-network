<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		public function __construct(
			private string $code = '',
			private string $message = '',
			private mixed $data = null
		) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $value, $flags, $depth );
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( string $scheme = 'auth' ): string {
		return str_repeat( 'registration-service-test-salt-', 2 );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return 0;
	}
}

function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['registration_test_options'][ $name ] ?? $default; }
function get_userdata( int $user_id ): object|false {
	return $user_id > 0 ? (object) [ 'ID' => $user_id ] : false;
}

function bp_xprofile_get_field_types(): array {
	return [ 'selectbox' => true, 'textbox' => true ];
}

function bp_xprofile_get_wp_user_keys(): array {
	return [];
}

function xprofile_get_field( int $field_id, $user_id = null, bool $get_data = true ): object|false {
	$field = $GLOBALS['registration_service_choice_fields'][ $field_id ] ?? null;
	return is_object( $field ) ? clone $field : false;
}

function xprofile_set_field_data( int $field_id, int $user_id, mixed $value, bool $required = false ): bool {
	$GLOBALS['registration_service_choice_events']['setter_calls'][] = [ $field_id, $user_id, $value, $required ];
	$field = $GLOBALS['registration_service_choice_fields'][ $field_id ] ?? null;
	if ( ! is_object( $field ) ) {
		return false;
	}
	if ( 'selectbox' === $field->type ) {
		$allowed = array_map( static fn( $child ) => $child->name ?? null, is_array( $field->children ) ? $field->children : [] );
		if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
			return false;
		}
	}
	$GLOBALS['registration_service_choice_values'][ $field_id ][ $user_id ] = is_array( $value ) ? serialize( $value ) : $value;
	return true;
}

function is_serialized( mixed $value ): bool {
	if ( ! is_string( $value ) || '' === $value ) {
		return false;
	}
	$decoded = @unserialize( $value, [ 'allowed_classes' => false ] );
	return false !== $decoded || 'b:0;' === $value;
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

function username_exists( string $username ): bool {
	$GLOBALS['registration_service_choice_events']['identity_checks']++;
	return ! empty( $GLOBALS['registration_service_account_taken'] );
}

function email_exists( string $email ): bool {
	$GLOBALS['registration_service_choice_events']['identity_checks']++;
	return ! empty( $GLOBALS['registration_service_account_taken'] );
}

function get_transient( string $key ): mixed {
	$GLOBALS['registration_service_choice_events']['transient_reads']++;
	return $GLOBALS['registration_service_transients'][ $key ] ?? false;
}

function set_transient( string $key, mixed $value, int $expiration ): bool {
	$GLOBALS['registration_service_choice_events']['transient_writes']++;
	$GLOBALS['registration_service_transients'][ $key ] = $value;
	return true;
}

function sanitize_key( string $key ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}

if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( string $hook ): bool {
		return isset( $GLOBALS['registration_test_filters'][ $hook ] );
	}
}

function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	$filter = $GLOBALS['registration_test_filters'][ $hook ] ?? null;
	return null === $filter ? $value : $filter( $value, ...$args );
}

// The sign-up limit is the plugin's own counter, and the address it counts is the plugin's own choice.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/client-address.php';
$registration_rate_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security-core.php' );
$registration_rate_start  = strpos( $registration_rate_source, 'function iarf_rate_limit_identity(' );
$registration_rate_end    = strpos( $registration_rate_source, "\n}\n", (int) $registration_rate_start );
eval( substr( $registration_rate_source, (int) $registration_rate_start, $registration_rate_end - (int) $registration_rate_start + 3 ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Only the counter function is taken, as rate_limit_counter_test does.

function sanitize_text_field( string $value ): string {
	return $value;
}

function wp_unslash( string $value ): string {
	return $value;
}

function get_user_meta( int $user_id, string $key, bool $single = true ): mixed {
	return $GLOBALS['registration_service_choice_user_meta'][ $user_id ][ $key ] ?? '';
}

function update_user_meta( int $user_id, string $key, mixed $value ): bool {
	$GLOBALS['registration_service_choice_user_meta'][ $user_id ][ $key ] = $value;
	return true;
}

final class RegistrationServiceChoiceFieldType {
	public string $wp_user_key = '';
}

final class RegistrationServiceChoiceField {
	public int $id;
	public string $type;
	public RegistrationServiceChoiceFieldType $type_obj;
	public mixed $children;

	public function __construct( int $id, string $type, mixed $children = [] ) {
		$this->id = $id;
		$this->type = $type;
		$this->children = $children;
		$this->type_obj = new RegistrationServiceChoiceFieldType();
	}

	public function get_children(): mixed {
		return $this->children;
	}
}

final class BP_XProfile_ProfileData {
	public static function get_value_byid( int $field_id, int $user_id ): mixed {
		return $GLOBALS['registration_service_choice_values'][ $field_id ][ $user_id ] ?? '';
	}
}

final class IARF_Registration_Form_Service {
	public function __construct( private array $context ) {}

	public function read_submission_context(): array {
		$GLOBALS['registration_service_choice_events']['context_reads']++;
		return $this->context;
	}
}

final class IARF_Registration_Answer_Validator {
	public ?WP_Error $error = null;

	public function validate( array $schema, array $catalogue, array $answers ): array|WP_Error {
		return $this->error ?? $answers;
	}
}

final class IARF_Profile_Value_Validator {
	public int $validate_calls = 0;

	public function validate_values( array $fields, array $values, string $context, array $required_keys = [] ): array {
		++$this->validate_calls;
		return $values;
	}
}

final class IARF_Registration_Native_Adapter {
	public array $signup_calls = [];
	public array $activations = [];
	public int $preflight_calls = 0;
	public mixed $preflight_result = true;
	public array $signup_results = [];
	public bool $insert_before_error = false;
	public int $successful_signup_creations = 0;

	public function available(): bool {
		return true;
	}

	public function preflight(): true|WP_Error {
		++$this->preflight_calls;
		return $this->preflight_result;
	}

	public function create_signup( array $account, array $native_values, array $consents, string $attempt_hash, string $schema_revision ): int|WP_Error {
		$this->signup_calls[] = [ $account, $native_values, $consents ];
		if ( [] !== $this->signup_results ) {
			$result = array_shift( $this->signup_results );
			if ( is_wp_error( $result ) ) {
				if ( $this->insert_before_error ) {
					++$this->successful_signup_creations;
				}
				return $result;
			}
			++$this->successful_signup_creations;
			return $result;
		}
		++$this->successful_signup_creations;
		return 71;
	}

	public function find_owned_signup( array $account, string $attempt_hash, string $schema_revision ): int {
		return 71;
	}

	public function read_owned_signup( int $signup_id, array $account, string $attempt_hash, string $schema_revision ): object {
		return (object) [ 'active' => false ];
	}

	public function activate( int $signup_id, array $account, array $consents, string $attempt_hash, string $schema_revision, string $display_name ): int {
		$this->activations[] = $display_name;
		$GLOBALS['registration_service_choice_user_meta'][81]['iarf_registration_attempt'] = $attempt_hash;
		$GLOBALS['registration_service_choice_user_meta'][81]['iarf_registration_schema_revision'] = $schema_revision;
		return 81;
	}

	public function owned_account( int $signup_id, array $account, string $attempt_hash, string $schema_revision ): int {
		return 81;
	}

	public function recorded_policy_for_signup( int $signup_id, string $attempt_hash, string $schema_revision ): array {
		return [ 'schema_version' => 1, 'approval_mode' => 'manual', 'notifications' => 'review', 'newsletter_integration' => true ];
	}

	public function strip_completed_signup( int $signup_id, string $attempt_hash, string $schema_revision ): bool {
		return true;
	}

	public function approval_mode_for_user( int $user_id ): ?string {
		return null;
	}
}

final class IARF_Registration_Attempt_Store {
	public int $claim_calls = 0;
	public array $checkpoints = [];
	public array|null $record = null;
	public array $checkpoint_errors = [];
	public int $acquire_calls = 0;
	public int $release_calls = 0;
	public array $acquired_keys = [];
	public int $identity_calls = 0;
	public mixed $identity_result = true;
	public bool $released = false;

	public function acquire_identity( string $username, string $email ): true|WP_Error {
		++$this->identity_calls;
		return $this->identity_result;
	}

	public function acquire( string $key_hash = '' ): true|WP_Error {
		++$this->acquire_calls;
		$this->acquired_keys[] = $key_hash;
		$this->released = false;
		return true;
	}

	public function release(): true|WP_Error {
		++$this->release_calls;
		$this->released = true;
		return true;
	}

	public function read( string $key_hash ): array|null {
		return $this->record;
	}

	public function claim( string $key_hash, string $payload_hash, string $schema_revision ): array {
		++$this->claim_calls;
		$record = [
			'key_hash' => $key_hash,
			'payload_hash' => $payload_hash,
			'schema_revision' => $schema_revision,
			'state' => 'claimed',
			'signup_id' => 0,
			'user_id' => 0,
			'created_at' => '2026-10-17 00:00:00',
			'updated_at' => '2026-10-17 00:00:00',
		];
		$this->record = $record;
		return [ 'fresh' => true, 'record' => $record ];
	}

	public function checkpoint( array $record, string $next_state, ?int $signup_id = null, ?int $user_id = null ): array|WP_Error {
		$this->checkpoints[] = $next_state;
		if ( is_wp_error( $this->checkpoint_errors[ $next_state ] ?? null ) ) {
			return $this->checkpoint_errors[ $next_state ];
		}
		$record['state'] = $next_state;
		if ( null !== $signup_id ) {
			$record['signup_id'] = $signup_id;
		}
		if ( null !== $user_id ) {
			$record['user_id'] = $user_id;
		}
		$this->record = $record;
		return $record;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-buddypress-field-adapter.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-value-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-service.php';

$registration_service_choice_assertions = 0;

function registration_service_choice_assert( bool $condition, string $message ): void {
	global $registration_service_choice_assertions;
	++$registration_service_choice_assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function registration_service_choice_context( mixed $choice_children ): array {
	$GLOBALS['registration_service_choice_fields'] = [
		21 => new RegistrationServiceChoiceField( 21, 'selectbox', $choice_children ),
		22 => new RegistrationServiceChoiceField( 22, 'textbox' ),
		23 => new RegistrationServiceChoiceField( 23, 'textbox' ),
	];
	$GLOBALS['registration_service_choice_values'] = [];
	$GLOBALS['registration_service_choice_user_meta'] = [];
	$GLOBALS['registration_service_choice_events'] = [
		'context_reads' => 0,
		'identity_checks' => 0,
		'transient_reads' => 0,
		'transient_writes' => 0,
		'setter_calls' => [],
	];
	$revision = str_repeat( 'a', 64 );
	$native_signature = str_repeat( 'b', 64 );
	$catalogue = [
		'native_signature' => $native_signature,
		'fields' => [
			'profile.country' => [ 'source' => [ 'field_id' => 21 ], 'semantic_role' => 'country', 'kind' => 'single_choice', 'native_required' => false ],
			'profile.name' => [ 'source' => [ 'field_id' => 22 ], 'semantic_role' => 'display_name', 'kind' => 'text', 'native_required' => true ],
			'profile.path' => [ 'source' => [ 'field_id' => 23 ], 'semantic_role' => null, 'kind' => 'text', 'native_required' => false ],
		],
	];
	return [
		'schema' => [ 'revision' => $revision, 'sections' => [] ],
		'catalogue' => $catalogue,
		'configuration_revision' => str_repeat( 'c', 64 ),
		'profile_outputs' => [],
	];
}

function registration_service_choice_run( array $context, array $profiles ): mixed {
	$forms = new IARF_Registration_Form_Service( $context );
	$answers = new IARF_Registration_Answer_Validator();
	$validator = new IARF_Profile_Value_Validator();
	$adapter = new IARF_BuddyPress_Field_Adapter();
	$native = new IARF_Registration_Native_Adapter();
	$attempts = new IARF_Registration_Attempt_Store();
	$service = new IARF_Registration_Service( $forms, $answers, $validator, $adapter, $native, $attempts );
	$run = new ReflectionMethod( $service, 'run' );
	$input = [
		'account' => [ 'username' => 'choice_member', 'email' => 'choice-member@example.test', 'password' => 'Synthetic-password-12!' ],
		'consents' => [ 'newsletter' => false ],
		'controls' => [],
		'profiles' => $profiles,
	];
	$result = $run->invoke( $service, $input, $context['schema']['revision'], str_repeat( 'd', 64 ), str_repeat( 'e', 64 ), str_repeat( 'f', 64 ) );
	return [ $result, $adapter, $native, $attempts ];
}

function registration_service_choice_submit( array $context, array $profiles, IARF_Registration_Native_Adapter $native, IARF_Registration_Attempt_Store $attempts, string $key = 'failure-test-key-12345' ): array {
	$forms = new IARF_Registration_Form_Service( $context );
	$answers = new IARF_Registration_Answer_Validator();
	$validator = new IARF_Profile_Value_Validator();
	$adapter = new IARF_BuddyPress_Field_Adapter();
	$service = new IARF_Registration_Service( $forms, $answers, $validator, $adapter, $native, $attempts );
	$input = [
		'account' => [ 'username' => 'choice_member', 'email' => 'choice-member@example.test', 'password' => 'Synthetic-password-12!' ],
		'consents' => [ 'newsletter' => false ],
		'controls' => [],
		'profiles' => $profiles,
	];
	$result = $service->submit( $input, $context['schema']['revision'], $key );
	return [ $result, $validator, $adapter ];
}

$raw_choice = "O\\'Brien";
$canonical_choice = "O'Brien";
$context = registration_service_choice_context( [ (object) [ 'name' => $raw_choice ] ] );
$profiles = [
	'profile.country' => $canonical_choice,
	'profile.name' => 'Canonical Member',
	'profile.path' => "C:\\Users\\Member",
];
[ $result, $adapter, $native, $attempts ] = registration_service_choice_run( $context, $profiles );
registration_service_choice_assert( is_array( $result ) && true === $result['success'], 'The actual registration coordinator must complete using canonical profile values.' );
registration_service_choice_assert( 1 === count( $native->signup_calls ), 'The actual registration coordinator must call create_signup once.' );
registration_service_choice_assert(
	[ 21 => $raw_choice, 22 => 'Canonical Member', 23 => "C:\\\\Users\\\\Member" ] === $native->signup_calls[0][1],
	'create_signup must receive current raw Native option names and nonchoice text in the form BuddyPress stores.'
);
registration_service_choice_assert( [ 'Canonical Member' ] === $native->activations, 'The canonical display name must reach Native activation unchanged.' );
registration_service_choice_assert( 'Canonical Member' === $adapter->read_value( 22, 81 ), 'Canonical profile text must be retained for post-activation storage.' );
registration_service_choice_assert( $canonical_choice === $adapter->read_value( 21, 81 ), 'Canonical choice values must be retained for profile storage and readback.' );
registration_service_choice_assert( "C:\\Users\\Member" === $adapter->read_value( 23, 81 ), 'Nonchoice Windows-style paths must survive profile persistence unchanged.' );
registration_service_choice_assert( 1 === $attempts->claim_calls && in_array( 'completed', $attempts->checkpoints, true ), 'Successful mapping must follow the claimed registration lifecycle.' );

$ambiguous_context = registration_service_choice_context( [
	(object) [ 'name' => $raw_choice ],
	(object) [ 'name' => $canonical_choice ],
] );
[ $ambiguous_result, $ambiguous_adapter, $ambiguous_native, $ambiguous_attempts ] = registration_service_choice_run( $ambiguous_context, $profiles );
registration_service_choice_assert( is_wp_error( $ambiguous_result ) && 'profile_native_invalid_definition' === $ambiguous_result->get_error_code(), 'An ambiguous live Native option map must fail before registration effects.' );
registration_service_choice_assert( 0 === $ambiguous_attempts->claim_calls && [] === $ambiguous_attempts->checkpoints, 'An encoding failure must happen before claim or attempt checkpoints.' );
registration_service_choice_assert( [] === $ambiguous_native->signup_calls && [] === $ambiguous_native->activations, 'An encoding failure must happen before signup or activation.' );
registration_service_choice_assert(
	0 === $GLOBALS['registration_service_choice_events']['identity_checks']
	&& 0 === $GLOBALS['registration_service_choice_events']['transient_reads']
	&& 0 === $GLOBALS['registration_service_choice_events']['transient_writes']
	&& [] === $GLOBALS['registration_service_choice_events']['setter_calls'],
	'An encoding failure must happen before account checks, rate-limit access, or profile setters.'
);

echo "Registration service choice value tests passed ({$registration_service_choice_assertions} assertions).\n";
