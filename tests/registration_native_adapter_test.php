<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private string $code;
		private string $message;
		private $data;

		public function __construct( string $code = '', string $message = '', $data = null ) {
			$this->code = $code;
			$this->message = $message;
			$this->data = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite(): bool {
		return false;
	}
}

if ( ! function_exists( 'wp_hash_password' ) ) {
	function wp_hash_password( string $password ): string {
		return '$native-adapter-test$' . hash( 'sha256', $password );
	}
}

if ( ! function_exists( 'wp_check_password' ) ) {
	function wp_check_password( string $password, string $hash ): bool {
		$GLOBALS['registration_native_adapter_events']['password_checks']++;
		return hash_equals( wp_hash_password( $password ), $hash );
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( int $length = 12, bool $special_chars = true ): string {
		return str_pad( 'native-adapter-activation', $length, 'x' );
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, string $group = '' ): bool {
		$GLOBALS['registration_native_adapter_events']['cache_delete'][] = [ $key, $group ];
		return true;
	}
}

if ( ! function_exists( 'maybe_serialize' ) ) {
	function maybe_serialize( $value ): string {
		return serialize( $value );
	}
}

if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		$decoded = @unserialize( $value, [ 'allowed_classes' => false ] );
		return false !== $decoded || 'b:0;' === $value ? $decoded : $value;
	}
}

if ( ! function_exists( 'bp_core_activate_signup' ) ) {
	function bp_core_activate_signup( string $activation_key ) {
		$GLOBALS['registration_native_adapter_events']['activation_calls']++;
		return new WP_Error( 'unexpected_activation', 'Activation must not run in this fixture.' );
	}
}

if ( ! function_exists( 'wp_insert_user' ) ) {
	function wp_insert_user( array $userdata ) {
		$GLOBALS['registration_native_adapter_events']['user_insert_calls']++;
		return new WP_Error( 'unexpected_user_insert', 'User insertion must not run in this fixture.' );
	}
}

if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message = '', $headers = '', $attachments = [] ): bool {
		$GLOBALS['registration_native_adapter_events']['mail_calls']++;
		return false;
	}
}

if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( string $url, array $args = [] ) {
		$GLOBALS['registration_native_adapter_events']['http_calls']++;
		return new WP_Error( 'unexpected_http', 'HTTP must not run in this fixture.' );
	}
}

$GLOBALS['registration_native_adapter_events'] = [
	'password_checks' => 0,
	'activation_calls' => 0,
	'user_insert_calls' => 0,
	'mail_calls' => 0,
	'http_calls' => 0,
	'cache_delete' => [],
];

function get_option( string $name, $default = false ) {
	return $GLOBALS['registration_native_adapter_options'][ $name ] ?? $default;
}

function get_role( string $role ) {
	$capabilities = $GLOBALS['registration_native_adapter_role_capabilities'] ?? [ 'read' => true, 'level_0' => true ];
	return 'subscriber' === $role ? (object) [ 'capabilities' => $capabilities ] : null;
}

$GLOBALS['registration_native_adapter_options'] = [];

/**
 * Deterministic BP_Signup fake. BP 14.5.0's
 * BP_Signup::add() at class-bp-signup.php:484-489 inserts sent_date and
 * count_sent defaults before serializing metadata; this fake mirrors that
 * order, then populate() mirrors Native metadata deserialization.
 */
final class BP_Signup {
	public int $id = 0;
	public string $user_login = '';
	public string $user_email = '';
	public string $activation_key = '';
	public array $meta = [];
	public bool $active = false;
	public static array $rows = [];
	public static int $add_calls = 0;
	public static int $next_id = 71;
	/** @var callable|null */
	public static $meta_mutator = null;

	public function __construct( int $signup_id = 0 ) {
		if ( $signup_id > 0 ) {
			$this->populate( $signup_id );
		}
	}

	public function populate( ?int $signup_id = null ): bool {
		$signup_id = $signup_id ?? $this->id;
		$row = self::$rows[ $signup_id ] ?? null;
		if ( ! is_array( $row ) ) {
			return false;
		}
		$this->id = $signup_id;
		$this->user_login = $row['user_login'];
		$this->user_email = $row['user_email'];
		$this->activation_key = $row['activation_key'];
		$this->active = (bool) $row['active'];
		$this->meta = maybe_unserialize( $row['meta'] );
		return is_array( $this->meta );
	}

	public static function add( array $args = [] ): int|false {
		++self::$add_calls;
		$values = array_merge(
			[
				'user_login' => '',
				'user_email' => '',
				'activation_key' => '',
				'meta' => [],
			],
			$args
		);
		if ( ! is_array( $values['meta'] ) ) {
			return false;
		}
		if ( ! isset( $values['meta']['sent_date'] ) ) {
			$values['meta']['sent_date'] = '0000-00-00 00:00:00';
		}
		if ( ! isset( $values['meta']['count_sent'] ) ) {
			$values['meta']['count_sent'] = 0;
		}
		if ( is_callable( self::$meta_mutator ) ) {
			$values['meta'] = ( self::$meta_mutator )( $values['meta'] );
		}
		$id = self::$next_id++;
		self::$rows[ $id ] = [
			'id' => $id,
			'user_login' => $values['user_login'],
			'user_email' => $values['user_email'],
			'activation_key' => $values['activation_key'],
			'active' => 0,
			'meta' => maybe_serialize( $values['meta'] ),
		];
		return $id;
	}

	public static function reset(): void {
		self::$rows = [];
		self::$add_calls = 0;
		self::$next_id = 71;
		self::$meta_mutator = null;
	}
}

function buddypress(): object {
	return (object) [ 'profile' => (object) [ 'table_name_fields' => 'fields', 'table_name_meta' => 'meta' ] ];
}

/** The settings of the submitted fields. The biography's differ from what BuddyPress would store. */
$GLOBALS['wpdb'] = new class {
	public string $last_error = '';
	public bool $fail = false;
	public function get_results( string $query ): array {
		$this->last_error = $this->fail ? 'fixture settings unavailable' : '';
		if ( $this->fail ) return [];
		return [
			(object) [ 'id' => '3', 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'loggedin' ],
			(object) [ 'id' => '4', 'type' => 'checkbox', 'meta_key' => null, 'meta_value' => null ],
			(object) [ 'id' => '5', 'type' => 'wp-biography', 'meta_key' => 'default_visibility', 'meta_value' => 'friends' ],
			(object) [ 'id' => '9', 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'adminsonly' ],
		];
	}
};

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-buddypress-field-adapter.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-presets.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-native-adapter.php';

function registration_native_adapter_assert( bool $condition, string $message ): void {
	$GLOBALS['registration_native_adapter_assertions'] = ( $GLOBALS['registration_native_adapter_assertions'] ?? 0 ) + 1;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function registration_native_adapter_account(): array {
	return [
		'username' => 'native_adapter_fixture_member',
		'email' => 'native-adapter-fixture@example.test',
		'password' => 'synthetic-fixture-password-17',
	];
}

function registration_native_adapter_reset(): void {
	BP_Signup::reset();
	$GLOBALS['registration_native_adapter_events'] = [
		'activation_calls' => 0,
		'user_insert_calls' => 0,
		'mail_calls' => 0,
		'http_calls' => 0,
		'cache_delete' => [],
	];
}

function registration_native_adapter_assert_no_activation_side_effects(): void {
	registration_native_adapter_assert( 0 === $GLOBALS['registration_native_adapter_events']['activation_calls'], 'Signup creation must not activate an account.' );
	registration_native_adapter_assert( 0 === $GLOBALS['registration_native_adapter_events']['user_insert_calls'], 'Signup creation must not insert a WordPress account.' );
	registration_native_adapter_assert( 0 === $GLOBALS['registration_native_adapter_events']['mail_calls'], 'Signup creation must not send mail.' );
	registration_native_adapter_assert( 0 === $GLOBALS['registration_native_adapter_events']['http_calls'], 'Signup creation must not make an HTTP request.' );
}

function registration_native_adapter_submit(): int|WP_Error {
	$adapter = new IARF_Registration_Native_Adapter();
	return $adapter->create_signup(
		registration_native_adapter_account(),
		[ 3 => 'Canonical synthetic name', 4 => [ 'alpha', 'beta' ], 5 => 0 ],
		[ 'newsletter' => false, 'privacy' => true ],
		str_repeat( 'a', 64 ),
		str_repeat( 'b', 64 )
	);
}

registration_native_adapter_reset();
$GLOBALS['registration_native_adapter_assertions'] = 0;
$preflight_adapter = new IARF_Registration_Native_Adapter();
registration_native_adapter_assert( true === $preflight_adapter->preflight(), 'The baseline Native runtime, safe Subscriber role, and policy pass preflight.' );
$GLOBALS['registration_native_adapter_role_capabilities'] = [ 'read' => true, 'level_0' => true, 'manage_options' => true ];
$polluted_preflight = $preflight_adapter->preflight();
registration_native_adapter_assert( is_wp_error( $polluted_preflight ) && 'registration_native_unavailable' === $polluted_preflight->get_error_code(), 'A Subscriber role with a dangerous capability is rejected during preflight.' );
registration_native_adapter_assert( 0 === BP_Signup::$add_calls, 'Unsafe Subscriber preflight rejects before BP_Signup::add.' );
$GLOBALS['registration_native_adapter_role_capabilities'] = [ 'read' => true, 'level_0' => true, 'edit_posts' => true ];
$non_allowlisted_preflight = $preflight_adapter->preflight();
registration_native_adapter_assert( is_wp_error( $non_allowlisted_preflight ) && 'registration_native_unavailable' === $non_allowlisted_preflight->get_error_code(), 'A Subscriber role with a non-allowlisted capability is rejected.' );
$GLOBALS['registration_native_adapter_role_capabilities'] = [ 'read' => true, 'level_0' => true ];
$GLOBALS['wpdb']->fail = true;
$unreadable = registration_native_adapter_submit();
registration_native_adapter_assert( is_wp_error( $unreadable ) && 0 === BP_Signup::$add_calls, 'Nobody is registered while it is unknown who would see their answers.' );
$GLOBALS['wpdb']->fail = false;
$created = registration_native_adapter_submit();
registration_native_adapter_assert( is_int( $created ) && $created > 0, 'A valid Native signup must survive BP 14.5 metadata defaults.' );
registration_native_adapter_assert( 1 === BP_Signup::$add_calls, 'The adapter must create exactly one signup.' );
$stored = BP_Signup::$rows[ $created ] ?? null;
registration_native_adapter_assert( is_array( $stored ), 'The created signup must remain available for readback.' );
$meta = maybe_unserialize( $stored['meta'] );
registration_native_adapter_assert( is_array( $meta ), 'Native populate must return array metadata.' );
registration_native_adapter_assert( '0000-00-00 00:00:00' === $meta['sent_date'], 'The Native sent_date default must retain its exact string value.' );
registration_native_adapter_assert( 0 === $meta['count_sent'], 'The Native count_sent default must retain its integer type and zero value.' );
registration_native_adapter_assert( 'native_adapter_fixture_member' === $stored['user_login'], 'The requested account login must be retained.' );
registration_native_adapter_assert( 'native-adapter-fixture@example.test' === $stored['user_email'], 'The requested account email must be retained.' );
registration_native_adapter_assert( 'Canonical synthetic name' === $meta['field_3'], 'The submitted profile value must be retained.' );
registration_native_adapter_assert( [ 'alpha', 'beta' ] === $meta['field_4'], 'The submitted list value must be retained exactly.' );
registration_native_adapter_assert( 0 === $meta['field_5'], 'The submitted zero value must be retained.' );
registration_native_adapter_assert( [ 'loggedin', 'public', 'friends' ] === [ $meta['field_3_visibility'], $meta['field_4_visibility'], $meta['field_5_visibility'] ] && ! isset( $meta['field_9_visibility'] ), 'Each answer is stored with the level that the form showed.' );
registration_native_adapter_assert( '3,4,5' === $meta['profile_field_ids'], 'The exact owned Native field ID list must be retained.' );
registration_native_adapter_assert( str_repeat( 'a', 64 ) === $meta['iarf_registration_attempt'], 'Attempt ownership metadata must be retained.' );
registration_native_adapter_assert( str_repeat( 'b', 64 ) === $meta['iarf_registration_schema_revision'], 'Schema ownership metadata must be retained.' );
registration_native_adapter_assert( [ 'newsletter' => false, 'privacy' => true ] === $meta['iarf_registration_consents'], 'Consent metadata must be retained exactly.' );
registration_native_adapter_assert( false === $meta['iarf_newsletter_subscribed'], 'The explicit newsletter preference must remain false.' );
registration_native_adapter_assert( is_string( $meta['password'] ) && wp_check_password( registration_native_adapter_account()['password'], $meta['password'] ), 'The chosen password must verify against the stored Native hash.' );
registration_native_adapter_assert( 0 === (int) $stored['active'], 'The signup must remain inactive pending Native activation.' );
registration_native_adapter_assert( is_string( $stored['activation_key'] ) && '' !== $stored['activation_key'], 'The Native activation key must be present without activating the signup.' );
registration_native_adapter_assert( is_string( $meta['iarf_registration_recorded_at'] ) && preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $meta['iarf_registration_recorded_at'] ) === 1, 'The registration timestamp must retain its UTC wire format.' );
registration_native_adapter_assert( $meta['iarf_registration_recorded_at'] === $meta['iarf_newsletter_registration_consent']['recorded_at'], 'Newsletter consent must reuse the registration timestamp.' );
registration_native_adapter_assert( [ 'privacy' => [ 'accepted_at' => $meta['iarf_registration_recorded_at'], 'form_revision' => str_repeat( 'b', 64 ) ] ] === $meta['iarf_consent_records'], 'An accepted consent records when it was given and the form revision that carried its text; a declined one records nothing.' );
registration_native_adapter_assert_no_activation_side_effects();

registration_native_adapter_reset();
BP_Signup::$meta_mutator = static function( array $meta ): array {
	$meta['field_3'] = 'Native changed this submitted profile value';
	return $meta;
};
$modified = registration_native_adapter_submit();
registration_native_adapter_assert( is_wp_error( $modified ), 'Modified submitted profile metadata must be refused.' );
registration_native_adapter_assert( 'registration_incomplete' === $modified->get_error_code(), 'Modified metadata must map to the existing safe incomplete result.' );
$error_data = $modified->get_error_data();
registration_native_adapter_assert( is_array( $error_data ) && 409 === ( $error_data['status'] ?? null ), 'The refusal must retain its existing 409 status.' );
registration_native_adapter_assert( 1 === BP_Signup::$add_calls, 'Metadata mismatch must not trigger a second signup attempt.' );
registration_native_adapter_assert_no_activation_side_effects();

registration_native_adapter_reset();
$link_adapter = new IARF_Registration_Native_Adapter();
$link_signup_id = $link_adapter->create_signup(
	registration_native_adapter_account(),
	[ 12 => 'https://example.org/path?a=1' ],
	[ 'newsletter' => false ],
	str_repeat( 'c', 64 ),
	str_repeat( 'd', 64 )
);
$link_signup_meta = is_int( $link_signup_id ) ? maybe_unserialize( BP_Signup::$rows[ $link_signup_id ]['meta'] ) : [];
registration_native_adapter_assert( 'https://example.org/path?a=1' === ( $link_signup_meta['field_12'] ?? null ), 'The pending signup stores the cleaned website address.' );
registration_native_adapter_reset();
$password_adapter = new IARF_Registration_Native_Adapter();
$password_account = registration_native_adapter_account();
$password_signup_id = $password_adapter->create_signup( $password_account, [ 3 => 'Canonical synthetic name' ], [ 'newsletter' => false ], str_repeat( 'e', 64 ), str_repeat( 'f', 64 ) );
registration_native_adapter_assert( is_int( $password_signup_id ) && $password_signup_id > 0, 'The password check needs an existing sign-up.' );
$other_password = $password_account;
$other_password['password'] = 'Another synthetic password 9!';
$changed = $password_adapter->read_owned_signup( $password_signup_id, $other_password, str_repeat( 'e', 64 ), str_repeat( 'f', 64 ) );
registration_native_adapter_assert( is_wp_error( $changed ) && 'registration_attempt_conflict' === $changed->get_error_code(), 'A different password on a sign-up in progress is a changed request, not a failed account.' );
$same_password = $password_adapter->read_owned_signup( $password_signup_id, $password_account, str_repeat( 'e', 64 ), str_repeat( 'f', 64 ) );
registration_native_adapter_assert( $same_password instanceof BP_Signup, 'The sign-up still reads with its own password.' );
// The sign-up's password is compared with its stored hash once per request, however often the signup is read.
$verifier = new IARF_Registration_Native_Adapter();
$verifications_before = $GLOBALS['registration_native_adapter_events']['password_checks'];
for ( $read = 0; $read < 3; ++$read ) {
	$verified = $verifier->read_owned_signup( $password_signup_id, $password_account, str_repeat( 'e', 64 ), str_repeat( 'f', 64 ) );
	registration_native_adapter_assert( $verified instanceof BP_Signup, 'A repeated read of the sign-up accepts its own password.' );
}
registration_native_adapter_assert( 1 === $GLOBALS['registration_native_adapter_events']['password_checks'] - $verifications_before, 'The sign-up checks its password once per stored hash in a request.' );

echo 'registration_native_adapter_test: passed ' . $GLOBALS['registration_native_adapter_assertions'] . " assertions\n";
