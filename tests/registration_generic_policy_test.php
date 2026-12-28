<?php

declare(strict_types=1);

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $value, $flags, $depth );
	}
}

$GLOBALS['registration_generic_hooks'] = [];
$GLOBALS['registration_generic_options'] = [];
$GLOBALS['registration_generic_roles'] = [];
$GLOBALS['registration_generic_users'] = [];
$GLOBALS['registration_generic_user_meta'] = [];
$GLOBALS['registration_generic_events'] = [];
$GLOBALS['registration_generic_writes'] = [];
$GLOBALS['registration_generic_pending_notices'] = 0;
$GLOBALS['registration_generic_activation_mode'] = 'success';
$GLOBALS['registration_generic_next_user_id'] = 3000;
$GLOBALS['registration_generic_root_blog_id'] = 1;
$GLOBALS['registration_generic_current_blog_id'] = 1;
$GLOBALS['registration_generic_validated'] = [];
$GLOBALS['registration_generic_assertions'] = 0;

function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['registration_generic_hooks'][ $tag ][ $priority ][] = [ $callback, $accepted_args ];
	return true;
}

function has_filter( string $tag, $callback = false ) {
	return empty( $GLOBALS['registration_generic_hooks'][ $tag ] ) ? false : 10;
}

function add_action( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function remove_filter( string $tag, callable $callback, int $priority = 10 ): bool {
	if ( empty( $GLOBALS['registration_generic_hooks'][ $tag ][ $priority ] ) ) {
		return false;
	}
	foreach ( $GLOBALS['registration_generic_hooks'][ $tag ][ $priority ] as $index => $entry ) {
		if ( $entry[0] === $callback ) {
			unset( $GLOBALS['registration_generic_hooks'][ $tag ][ $priority ][ $index ] );
			if ( [] === $GLOBALS['registration_generic_hooks'][ $tag ][ $priority ] ) {
				unset( $GLOBALS['registration_generic_hooks'][ $tag ][ $priority ] );
			}
			if ( empty( $GLOBALS['registration_generic_hooks'][ $tag ] ) ) {
				unset( $GLOBALS['registration_generic_hooks'][ $tag ] );
			}
			return true;
		}
	}
	return false;
}

function remove_action( string $tag, callable $callback, int $priority = 10 ): bool {
	return remove_filter( $tag, $callback, $priority );
}

function apply_filters( string $tag, mixed $value, mixed ...$extra ): mixed {
	$priorities = $GLOBALS['registration_generic_hooks'][ $tag ] ?? [];
	ksort( $priorities );
	foreach ( $priorities as $entries ) {
		foreach ( $entries as [ $callback, $accepted_args ] ) {
			$args = array_merge( [ $value ], array_slice( $extra, 0, max( 0, $accepted_args - 1 ) ) );
			$value = call_user_func_array( $callback, $args );
		}
	}
	return $value;
}

function do_action( string $tag, mixed ...$args ): void {
	$priorities = $GLOBALS['registration_generic_hooks'][ $tag ] ?? [];
	ksort( $priorities );
	foreach ( $priorities as $entries ) {
		foreach ( $entries as [ $callback, $accepted_args ] ) {
			call_user_func_array( $callback, array_slice( $args, 0, $accepted_args ) );
		}
	}
}

function registration_generic_hook_count( string $tag ): int {
	$count = 0;
	foreach ( $GLOBALS['registration_generic_hooks'][ $tag ] ?? [] as $entries ) {
		$count += count( $entries );
	}
	return $count;
}

function get_option( string $name, mixed $default = false ): mixed {
	$value = array_key_exists( $name, $GLOBALS['registration_generic_options'] )
		? $GLOBALS['registration_generic_options'][ $name ] : $default;
	return apply_filters( 'option_' . $name, $value );
}

function get_current_blog_id(): int { return $GLOBALS['registration_generic_current_blog_id']; }
function bp_get_root_blog_id(): int { return $GLOBALS['registration_generic_root_blog_id']; }

function get_blog_option( int $blog_id, string $option, mixed $default = false ): mixed {
	$value = get_option( $option, $default );
	if ( $blog_id !== get_current_blog_id() ) {
		$value = apply_filters( 'blog_option_' . $option, $value, $blog_id );
	}
	return $value;
}

function bp_get_option( string $option, mixed $default = '' ): mixed {
	return apply_filters( 'bp_get_option', get_blog_option( bp_get_root_blog_id(), $option, $default ) );
}

function get_role( string $role ): object|null {
	return $GLOBALS['registration_generic_roles'][ $role ] ?? null;
}

function is_multisite(): bool { return false; }
function wp_hash_password( string $password ): string { return '$generic-policy$' . hash( 'sha256', $password ); }
function wp_check_password( string $password, string $hash ): bool { return hash_equals( wp_hash_password( $password ), $hash ); }
function wp_generate_password( int $length = 12, bool $special_chars = true ): string { return str_pad( 'policy-activation', $length, 'x' ); }
function wp_cache_delete( int $key, string $group = '' ): bool { return true; }
function username_exists( string $username ): int|false {
	foreach ( $GLOBALS['registration_generic_users'] ?? [] as $user ) {
		if ( $user->user_login === $username ) {
			return (int) $user->ID;
		}
	}
	return false;
}
function email_exists( string $email ): int|false {
	foreach ( $GLOBALS['registration_generic_users'] ?? [] as $user ) {
		if ( 0 === strcasecmp( $user->user_email, $email ) ) {
			return (int) $user->ID;
		}
	}
	return false;
}
function get_transient( string $key ): false { return false; }
function set_transient( string $key, mixed $value, int $expiration ): bool { return true; }
function sanitize_text_field( string $value ): string { return $value; }
function wp_unslash( string $value ): string { return $value; }
function iarf_rate_limit_identity( ...$arguments ): bool { return false; }
function get_current_user_id(): int { return 0; }
function wp_salt( string $scheme = 'auth' ): string { return str_repeat( 'synthetic-salt-', 4 ); }

function get_userdata( int $user_id ): object|false {
	return $GLOBALS['registration_generic_users'][ $user_id ] ?? false;
}

function get_user_by( string $field, string $value ): object|false {
	if ( 'login' !== $field ) {
		return false;
	}
	foreach ( $GLOBALS['registration_generic_users'] as $user ) {
		if ( $user->user_login === $value ) {
			return $user;
		}
	}
	return false;
}

function get_user_meta( int $user_id, string $key, bool $single = true ): mixed {
	return $GLOBALS['registration_generic_user_meta'][ $user_id ][ $key ] ?? '';
}

function update_user_meta( int $user_id, string $key, mixed $value ): bool {
	$GLOBALS['registration_generic_user_meta'][ $user_id ][ $key ] = $value;
	$GLOBALS['registration_generic_writes'][] = [ $user_id, $key, $value ];
	return true;
}

function iarf_send_pending_email( int $user_id ): bool {
	$GLOBALS['registration_generic_pending_notices']++;
	// TR-52b1: the locale the mail is written under is the stored meta
	// at the moment the notice runs, so recording it here proves the
	// sign-up language was stored before the received mail.
	$GLOBALS['registration_generic_pending_locale'] = get_user_meta( $user_id, 'locale', true );
	return true;
}

function iarf_send_registration_admin_email( int $user_id ): bool { return true; }

final class RegistrationGenericPolicyUser {
	public array $roles = [];
	public string $display_name = '';
	public array $allcaps = [];
	public function __construct(
		public int $ID,
		public string $user_login,
		public string $user_email,
		public string $user_pass
	) {}
	public function set_role( string $role ): void {
		$this->roles = [ $role ];
		$definition = get_role( $role );
		$this->allcaps = is_object( $definition ) ? $definition->capabilities : [];
		$this->allcaps[ $role ] = true;
	}
}

/** Deterministic BP_Signup fixture with the Native 14.5 metadata defaults. */
final class BP_Signup {
	public int $id = 0;
	public string $user_login = '';
	public string $user_email = '';
	public string $activation_key = '';
	public array $meta = [];
	public bool $active = false;
	public static array $rows = [];
	public static int $add_calls = 0;
	public static int $next_id = 81;

	public function __construct( int $signup_id = 0 ) {
		if ( $signup_id > 0 ) {
			$this->populate( $signup_id );
		}
	}

	public function populate( int $signup_id ): bool {
		$row = self::$rows[ $signup_id ] ?? null;
		if ( ! is_array( $row ) ) {
			return false;
		}
		$this->id = $signup_id;
		$this->user_login = $row['user_login'];
		$this->user_email = $row['user_email'];
		$this->activation_key = $row['activation_key'];
		$this->meta = $row['meta'];
		$this->active = (bool) $row['active'];
		return true;
	}

	public static function add( array $args ): int|false {
		self::$add_calls++;
		$id = self::$next_id++;
		$meta = $args['meta'];
		$meta['sent_date'] ??= '0000-00-00 00:00:00';
		$meta['count_sent'] ??= 0;
		self::$rows[ $id ] = [
			'id' => $id,
			'user_login' => $args['user_login'],
			'user_email' => $args['user_email'],
			'activation_key' => $args['activation_key'],
			'meta' => $meta,
			'active' => false,
		];
		return $id;
	}

	public static function reset(): void {
		self::$rows = [];
		self::$add_calls = 0;
		self::$next_id = 81;
	}
}

function bp_core_activate_signup( string $activation_key ): int|WP_Error {
	if ( 'throw' === $GLOBALS['registration_generic_activation_mode'] ) {
		throw new RuntimeException( 'synthetic activation interruption' );
	}
	if ( 'error' === $GLOBALS['registration_generic_activation_mode'] ) {
		return new WP_Error( 'fixture_activation_error', 'Activation was refused.' );
	}
	$signup_id = 0;
	foreach ( BP_Signup::$rows as $id => $row ) {
		if ( $row['activation_key'] === $activation_key ) {
			$signup_id = (int) $id;
			break;
		}
	}
	if ( $signup_id <= 0 ) {
		return new WP_Error( 'fixture_signup_missing', 'Signup unavailable.' );
	}
	$row = BP_Signup::$rows[ $signup_id ];
	$user_id = $GLOBALS['registration_generic_next_user_id']++;
	$user = new RegistrationGenericPolicyUser( $user_id, $row['user_login'], $row['user_email'], $row['meta']['password'] );
	$GLOBALS['registration_generic_users'][ $user_id ] = $user;
	$filtered_meta = apply_filters( 'insert_user_meta', [], $user, false, [] );
	foreach ( $filtered_meta as $key => $value ) {
		update_user_meta( $user_id, (string) $key, $value );
	}
	BP_Signup::$rows[ $signup_id ]['active'] = true;
	do_action( 'user_register', $user_id );
	$GLOBALS['registration_generic_events']['native_admin_notification'] = apply_filters( 'bp_core_send_user_registration_admin_notification', true );
	do_action( 'bp_core_activated_user', $user_id );
	$email = (object) [ 'fixture_user_id' => $user_id ];
	do_action( 'bp_send_email', $email, 'core-user-activation', $user_id );
	$GLOBALS['registration_generic_events']['bp_email_validate'] = apply_filters( 'bp_email_validate', 'valid', $email );
	$GLOBALS['registration_generic_events']['pre_wp_mail'] = apply_filters( 'pre_wp_mail', false, [ 'to' => [ $user->user_email ] ] );
	return $user_id;
}

/** Mirrors BuddyPress's priority-1 default-role callback for Native activation. */
function registration_generic_assign_default_role( int $user_id ): void {
	$user = get_userdata( $user_id );
	if ( $user ) {
		$user->set_role( (string) bp_get_option( 'default_role' ) );
	}
}

final class IARF_BuddyPress_Field_Adapter {
	public static function with_native_wordpress_setters( callable $operation ): mixed { return $operation(); }
	public function prepare_native_value( int $field_id, mixed $value ): mixed { return $value; }
	public function read_value( int $field_id, int $user_id ): mixed { return false; }
	public function write_value( int $field_id, int $user_id, mixed $value, bool $required ): bool { return false; }
}

final class IARF_Registration_Form_Service {
	public function __construct( private array $context ) {}
	public function read_submission_context(): array { return $this->context; }
}

final class IARF_Registration_Answer_Validator {
	public function validate( array $schema, array $catalogue, array $answers ): array { return $GLOBALS['registration_generic_validated']; }
}

final class IARF_Profile_Value_Validator {
	public function validate_values( array $fields, array $values, string $context, array $required_keys = [] ): array { return $values; }
}

final class IARF_Registration_Attempt_Store {
	public ?array $record = null;
	public array $checkpoints = [];
	public function acquire(): bool { return true; }
	public function acquire_identity( string $username, string $email ): bool { return true; }
	public function release(): bool { return true; }
	public function read( string $key_hash ): ?array { return $this->record; }
	public function claim( string $key_hash, string $payload_hash, string $schema_revision ): array {
		$this->record = [ 'payload_hash' => $payload_hash, 'schema_revision' => $schema_revision, 'state' => 'claimed' ];
		return [ 'record' => $this->record ];
	}
	public function checkpoint( array $record, string $next_state, ?int $signup_id = null, ?int $user_id = null ): array|WP_Error {
		$this->record = $record;
		$this->record['state'] = $next_state;
		if ( null !== $signup_id ) $this->record['signup_id'] = $signup_id;
		if ( null !== $user_id ) $this->record['user_id'] = $user_id;
		$this->checkpoints[] = $next_state;
		return $this->record;
	}
}

function buddypress(): object {
	return (object) [ 'profile' => (object) [ 'table_name_fields' => 'fields', 'table_name_meta' => 'meta' ] ];
}
// This database answers the field settings only, so the clean-up after each completed registration fails:
// every registration below must report its success all the same.
$GLOBALS['wpdb'] = new class {
	public string $last_error = '';
	public function get_results( string $query ): array {
		return [ (object) [ 'id' => '1', 'type' => 'textbox', 'meta_key' => null, 'meta_value' => null ] ];
	}
};

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-presets.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-registration-newsletter-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-native-adapter.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-email-challenge.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-access-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-address-confirmation.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-address-confirmation-page.php';

function registration_generic_assert( bool $condition, string $message ): void {
	$GLOBALS['registration_generic_assertions']++;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function registration_generic_policy( string $mode, string $notifications, bool $newsletter ): array {
	return [ 'schema_version' => 1, 'approval_mode' => $mode, 'notifications' => $notifications, 'newsletter_integration' => $newsletter ];
}

function registration_generic_setup(): void {
	BP_Signup::reset();
	$GLOBALS['registration_generic_hooks'] = [];
	$GLOBALS['registration_generic_options'] = [];
	$GLOBALS['registration_generic_roles'] = [
		'subscriber' => (object) [ 'capabilities' => [ 'read' => true ] ],
		'administrator' => (object) [ 'capabilities' => [ 'read' => true, 'manage_options' => true, 'edit_users' => true ] ],
	];
	$GLOBALS['registration_generic_users'] = [];
	$GLOBALS['registration_generic_user_meta'] = [];
	$GLOBALS['registration_generic_events'] = [];
	$GLOBALS['registration_generic_writes'] = [];
	$GLOBALS['registration_generic_pending_notices'] = 0;
	$GLOBALS['registration_generic_activation_mode'] = 'success';
	$GLOBALS['registration_generic_next_user_id'] = 3000;
	$GLOBALS['registration_generic_root_blog_id'] = 1;
	$GLOBALS['registration_generic_current_blog_id'] = 1;
	add_action( 'bp_core_activated_user', 'registration_generic_assign_default_role', 1, 1 );
}

function registration_generic_context( string $revision ): array {
	return [
		'schema' => [ 'revision' => $revision, 'sections' => [] ],
		'catalogue' => [ 'native_signature' => str_repeat( 'b', 64 ), 'fields' => [] ],
		'configuration_revision' => str_repeat( 'c', 64 ),
		'profile_outputs' => [],
	];
}

function registration_generic_service( array $validated, string $revision, string $attempt_hash, string $payload_hash ): array {
	$GLOBALS['registration_generic_validated'] = $validated;
	$context = registration_generic_context( $revision );
	$forms = new IARF_Registration_Form_Service( $context );
	$native = new IARF_Registration_Native_Adapter();
	$attempts = new IARF_Registration_Attempt_Store();
	$service = new IARF_Registration_Service(
		$forms,
		new IARF_Registration_Answer_Validator(),
		new IARF_Profile_Value_Validator(),
		new IARF_BuddyPress_Field_Adapter(),
		$native,
		$attempts
	);
	$run = new ReflectionMethod( $service, 'run' );
	$run->setAccessible( true );
	return [ $service, $native, $attempts, $run, $revision, $attempt_hash, $payload_hash ];
}

function registration_generic_run( array $fixture, ?string $account_locale = null ): mixed {
	[ $service, , , $run, $revision, $attempt_hash, $payload_hash ] = $fixture;
	$pending_notice = null;
	$owner_notice = null;
	$result = $run->invokeArgs( $service, [ [], $revision, $attempt_hash, $payload_hash, $payload_hash, null, $account_locale, &$pending_notice, &$owner_notice ] );
	// submit() sends the registration mail once the locks are released. This fixture takes no locks, so it sends the mail here, as submit() does after the release.
	if ( null !== $pending_notice && is_array( $result ) ) {
		$notify = new ReflectionMethod( $service, 'notify_pending_once' );
		$notify->setAccessible( true );
		$result['email_sent'] = $notify->invoke( $service, $pending_notice );
	}
	if ( null !== $owner_notice ) {
		$owner = new ReflectionMethod( $service, 'notify_address_owner' );
		$owner->setAccessible( true );
		$owner->invoke( $service, $owner_notice );
	}
	return $result;
}

function registration_generic_validated( string $username, string $email ): array {
	return [
		'account' => [ 'username' => $username, 'email' => $email, 'password' => 'Fixture-password-19!' ],
		'consents' => [ 'newsletter' => false ],
		'controls' => [],
		'profiles' => [],
	];
}

registration_generic_setup();
registration_generic_assert( ! class_exists( 'Newsletter', false ), 'the generic policy fixture models Newsletter being absent' );
$policy_read = IARF_Registration_Policy::read();
registration_generic_assert( registration_generic_policy( 'automatic', 'native', false ) === $policy_read, 'the neutral preset defaults to automatic native notifications without Newsletter integration' );
$GLOBALS['registration_generic_options']['iarf_profile_preset_v1'] = '1';
registration_generic_assert( false === has_filter( IARF_Profile_Presets::FILTER ) && registration_generic_policy( 'manual', 'review', true ) === IARF_Registration_Policy::read(), 'a switched-on preset keeps manual approval while nothing supplies it' );
unset( $GLOBALS['registration_generic_options']['iarf_profile_preset_v1'] );
registration_generic_assert( registration_generic_policy( 'manual', 'review', true ) === IARF_Registration_Policy::from_signup_meta( [] ), 'legacy signup metadata retains the original IARF policy' );
registration_generic_assert( [] === $GLOBALS['registration_generic_writes'], 'policy construction and reads do not write options or member metadata' );
$policy_reader_calls = 0;
new IARF_Registration_Native_Adapter( static function() use ( &$policy_reader_calls ) {
	$policy_reader_calls++;
	return registration_generic_policy( 'automatic', 'native', false );
} );
registration_generic_assert( 0 === $policy_reader_calls, 'the optional policy collaborator causes no constructor I/O' );

// The current IARF preset produces a manual snapshot that survives option changes and replay.
registration_generic_setup();
$GLOBALS['registration_generic_options']['iarf_profile_preset_v1'] = '1';
add_filter( IARF_Profile_Presets::FILTER, static fn( $answer ) => $answer, 10, 2 );
$GLOBALS['registration_generic_options']['default_role'] = 'administrator';
$revision = str_repeat( 'a', 64 );
$attempt_hash = str_repeat( 'd', 64 );
$payload_hash = str_repeat( 'e', 64 );
$manual = registration_generic_service( registration_generic_validated( 'manual-member', 'manual@example.test' ), $revision, $attempt_hash, $payload_hash );
$result = registration_generic_run( $manual );
registration_generic_assert( is_array( $result ) && 'manual' === $result['approval_mode'] && 'Account created successfully!' === $result['message'], 'IARF manual registration returns its completed recorded mode and existing message' );
$signup_id = $manual[2]->record['signup_id'];
$user_id = $manual[2]->record['user_id'];
$signup_meta = BP_Signup::$rows[ $signup_id ]['meta'];
registration_generic_assert( registration_generic_policy( 'manual', 'review', true ) === $signup_meta['iarf_registration_policy'], 'Native signup snapshots the complete IARF policy' );
registration_generic_assert( 'manual' === get_user_meta( $user_id, 'iarf_registration_approval_mode', true ) && 'pending' === get_user_meta( $user_id, 'iarf_approval_status', true ), 'manual activation stamps the recorded approval mode and pending status' );
registration_generic_assert( '0' === get_user_meta( $user_id, 'iarf_registration_incomplete', true ), 'completed registration clears only its incomplete marker' );
registration_generic_assert( $attempt_hash === get_user_meta( $user_id, 'iarf_registration_attempt', true ) && $revision === get_user_meta( $user_id, 'iarf_registration_schema_revision', true ), 'registration provenance survives account creation' );
registration_generic_assert( wp_check_password( 'Fixture-password-19!', $GLOBALS['registration_generic_users'][ $user_id ]->user_pass ), 'the original signup credential hash survives activation' );
registration_generic_assert( [ 'subscriber' ] === $GLOBALS['registration_generic_users'][ $user_id ]->roles, 'a configured administrator default is overridden to subscriber' );
registration_generic_assert( ! array_intersect( [ 'manage_options', 'edit_users', 'promote_users', 'create_users', 'delete_users', 'activate_plugins', 'install_plugins', 'update_plugins', 'edit_plugins', 'edit_others_posts', 'publish_posts', 'manage_network', 'manage_network_users' ], array_keys( array_filter( $GLOBALS['registration_generic_users'][ $user_id ]->allcaps ) ) ), 'activated subscriber capabilities contain no privileged grants' );
registration_generic_assert( is_wp_error( $GLOBALS['registration_generic_events']['bp_email_validate'] ) && true === $GLOBALS['registration_generic_events']['pre_wp_mail'], 'manual registration holds the Native account welcome' );
registration_generic_assert( false === $GLOBALS['registration_generic_events']['native_admin_notification'], 'manual review suppresses the early Native administrator notification for ledger-controlled delivery' );
registration_generic_assert( 1 === $GLOBALS['registration_generic_pending_notices'], 'manual review sends its pending notice once' );
registration_generic_assert( '' === ( $GLOBALS['registration_generic_pending_locale'] ?? null ) && '' === get_user_meta( $user_id, 'locale', true ), 'without a sign-up language, no account locale is stored and the notice reads none' );
registration_generic_assert( false === get_user_meta( $user_id, 'iarf_newsletter_subscribed', true ) && 'unavailable' === get_user_meta( $user_id, 'iarf_newsletter_registration_sync_status', true ), 'IARF newsletter integration preserves consent while tolerating an absent provider' );

$before_recovery_writes = count( $GLOBALS['registration_generic_writes'] );
$password_before_recovery = $GLOBALS['registration_generic_users'][ $user_id ]->user_pass;
$GLOBALS['registration_generic_user_meta'][ $user_id ]['iarf_approval_status'] = 'approved';
$external_approval = $manual[1]->owned_account( $signup_id, registration_generic_validated( 'manual-member', 'manual@example.test' )['account'], $attempt_hash, $revision );
registration_generic_assert( is_wp_error( $external_approval ) && 'registration_incomplete' === $external_approval->get_error_code(), 'manual account approved outside the pipeline remains an incomplete recovery boundary' );
registration_generic_assert( 'approved' === get_user_meta( $user_id, 'iarf_approval_status', true ) && $password_before_recovery === $GLOBALS['registration_generic_users'][ $user_id ]->user_pass && $before_recovery_writes === count( $GLOBALS['registration_generic_writes'] ), 'recovery never resets external approval, credentials, or account metadata' );
$GLOBALS['registration_generic_user_meta'][ $user_id ]['iarf_approval_status'] = 'pending';

$GLOBALS['registration_generic_options'][ IARF_Registration_Policy::OPTION ] = json_encode( registration_generic_policy( 'automatic', 'none', false ) );
$replayed = registration_generic_run( $manual );
registration_generic_assert( is_array( $replayed ) && 'manual' === $replayed['approval_mode'], 'completed replay uses the account and recorded signup policy, not the current option' );
registration_generic_assert( 1 === BP_Signup::$add_calls && 2 === $GLOBALS['registration_generic_pending_notices'], 'completed replay creates no duplicate signup and rechecks idempotent mail delivery' );

// TR-52b1: a sign-up language is stored as the account locale before
// the registration-received mail runs, and a completed replay stores
// it again before re-notifying when the first attempt never reached it.
registration_generic_setup();
$GLOBALS['registration_generic_options']['iarf_profile_preset_v1'] = '1';
add_filter( IARF_Profile_Presets::FILTER, static fn( $answer ) => $answer, 10, 2 );
$GLOBALS['registration_generic_options']['default_role'] = 'subscriber';
$GLOBALS['registration_generic_pending_locale'] = null;
$polish = registration_generic_service( registration_generic_validated( 'polish-member', 'polish@example.test' ), str_repeat( 'a', 64 ), str_repeat( 'd', 64 ), str_repeat( 'e', 64 ) );
$polish_result = registration_generic_run( $polish, 'pl_PL' );
$polish_user = $polish[2]->record['user_id'];
registration_generic_assert( is_array( $polish_result ) && 'manual' === $polish_result['approval_mode'], 'a registration with a sign-up language completes in manual mode' );
registration_generic_assert( 'pl_PL' === $GLOBALS['registration_generic_pending_locale'], 'the sign-up language is stored before the registration-received mail is written' );
registration_generic_assert( 'pl_PL' === get_user_meta( $polish_user, 'locale', true ), 'the account locale meta holds the mapped sign-up language' );
unset( $GLOBALS['registration_generic_user_meta'][ $polish_user ]['locale'] );
$GLOBALS['registration_generic_pending_locale'] = null;
registration_generic_run( $polish, 'pl_PL' );
registration_generic_assert( 'pl_PL' === $GLOBALS['registration_generic_pending_locale'] && 'pl_PL' === get_user_meta( $polish_user, 'locale', true ), 'a completed replay stores the language again before its notice runs' );

// TR-52b1 defect: the sign-up locale is stored under every approval
// policy, not only manual review. Automatic approval sends no review
// notice of ours, but the chosen language must still be stored.
registration_generic_setup();
$GLOBALS['registration_generic_options']['default_role'] = 'subscriber';
$automatic_locale = registration_generic_service( registration_generic_validated( 'german-member', 'german@example.test' ), str_repeat( 'a', 64 ), str_repeat( 'd', 64 ), str_repeat( 'e', 64 ) );
$automatic_locale_result = registration_generic_run( $automatic_locale, 'de_DE_formal' );
$automatic_locale_user = $automatic_locale[2]->record['user_id'];
registration_generic_assert( is_array( $automatic_locale_result ) && 'automatic' === $automatic_locale_result['approval_mode'], 'automatic registration with a sign-up language completes automatically' );
registration_generic_assert( 'de_DE_formal' === get_user_meta( $automatic_locale_user, 'locale', true ), 'automatic approval stores the sign-up language as the account locale' );
registration_generic_assert( 0 === $GLOBALS['registration_generic_pending_notices'], 'automatic approval sends no review notice' );

// TR-52b1 defect: the attempt payload hash keeps its pre-deploy shape
// for a request without a language, so an attempt journaled before
// deploy still replays instead of conflicting; a request with a
// language hashes differently.
$legacy_payload_hash = static function( array $payload ): string {
	ksort( $payload );
	return hash_hmac( 'sha256', json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ), wp_salt( 'auth' ) );
};
$hash_revision = str_repeat( 'b', 64 );
registration_generic_setup();
$GLOBALS['registration_generic_options']['default_role'] = 'subscriber';
$no_language = registration_generic_service( registration_generic_validated( 'hash-legacy-member', 'hash-legacy@example.test' ), $hash_revision, str_repeat( 'd', 64 ), str_repeat( 'e', 64 ) );
$no_language_result = $no_language[0]->submit( [], $hash_revision, 'hash-legacy-key-0001' );
registration_generic_assert( is_array( $no_language_result ) && true === $no_language_result['success'], 'a no-language submission through submit() completes' );
registration_generic_assert(
	$legacy_payload_hash( [ 'schema_revision' => $hash_revision, 'answers' => [] ] ) === $no_language[2]->record['payload_hash'],
	'a no-language payload hashes with the pre-change shape, so pre-deploy attempts still replay'
);
registration_generic_setup();
$GLOBALS['registration_generic_options']['default_role'] = 'subscriber';
$with_language = registration_generic_service( registration_generic_validated( 'hash-polish-member', 'hash-polish@example.test' ), $hash_revision, str_repeat( 'd', 64 ), str_repeat( 'e', 64 ) );
$with_language_result = $with_language[0]->submit( [], $hash_revision, 'hash-polish-key-0001', 'pl_PL' );
registration_generic_assert( is_array( $with_language_result ) && true === $with_language_result['success'], 'a submission with a language through submit() completes' );
registration_generic_assert(
	$legacy_payload_hash( [ 'schema_revision' => $hash_revision, 'answers' => [], 'account_locale' => 'pl_PL' ] ) === $with_language[2]->record['payload_hash'],
	'a payload with a language hashes with the locale included'
);
registration_generic_assert(
	$legacy_payload_hash( [ 'schema_revision' => $hash_revision, 'answers' => [] ] ) !== $with_language[2]->record['payload_hash'],
	'a payload with a language hashes differently from the no-language shape'
);

// With no IARF preset, generic registration is automatic and does not invoke Newsletter.
registration_generic_setup();
$GLOBALS['registration_generic_options']['default_role'] = 'administrator';
$revision = str_repeat( 'f', 64 );
$automatic = registration_generic_service( registration_generic_validated( 'automatic-member', 'automatic@example.test' ), $revision, str_repeat( '1', 64 ), str_repeat( '2', 64 ) );
$automatic_result = registration_generic_run( $automatic );
$automatic_id = $automatic[2]->record['user_id'];
registration_generic_assert( is_array( $automatic_result ) && 'automatic' === $automatic_result['approval_mode'], 'neutral registration completes in automatic mode' );
registration_generic_assert( 'automatic' === get_user_meta( $automatic_id, 'iarf_registration_approval_mode', true ) && 'approved' === get_user_meta( $automatic_id, 'iarf_approval_status', true ), 'automatic activation stamps approved status without changing provenance' );
$written_first = array_flip( array_keys( $GLOBALS['registration_generic_user_meta'][ $automatic_id ] ) );
registration_generic_assert( $written_first['iarf_registration_incomplete'] < $written_first['iarf_approval_status'], 'the account is marked unfinished before it is marked approved, because approval sets things off at once' );
registration_generic_assert( [ 'subscriber' ] === $GLOBALS['registration_generic_users'][ $automatic_id ]->roles, 'automatic Native activation cannot retain the configured administrator role' );
registration_generic_assert( 'valid' === $GLOBALS['registration_generic_events']['bp_email_validate'] && false === $GLOBALS['registration_generic_events']['pre_wp_mail'] && true === $GLOBALS['registration_generic_events']['native_admin_notification'], 'automatic native notification policy preserves both Native welcome paths' );
registration_generic_assert( '' === get_user_meta( $automatic_id, 'iarf_newsletter_subscribed', true ) && 0 === $GLOBALS['registration_generic_pending_notices'], 'automatic neutral registration leaves newsletter metadata and review notices untouched' );
registration_generic_assert( 'administrator' === bp_get_option( 'default_role' ) && 0 === registration_generic_hook_count( 'option_default_role' ), 'the scoped role override is removed after successful activation' );

// A real site has the approval cutoff, and then the access policy writes a status one step before the sign-up does.
registration_generic_setup();
$GLOBALS['registration_generic_options'][ IARF_Registration_Access_Policy::CUTOFF_OPTION ] = '2026-01-01 00:00:00';
IARF_Registration_Access_Policy::register_hooks();
$with_cutoff = registration_generic_service( registration_generic_validated( 'cutoff-member', 'cutoff@example.test' ), $revision, str_repeat( '3', 64 ), str_repeat( '4', 64 ) );
registration_generic_run( $with_cutoff );
$cutoff_meta = $GLOBALS['registration_generic_user_meta'][ $with_cutoff[2]->record['user_id'] ];
registration_generic_assert( 'iarf_registration_incomplete' === array_key_first( $cutoff_meta ) && 'approved' === $cutoff_meta['iarf_approval_status'], 'with the approval cutoff set, the account is still marked unfinished before anything else' );

// BuddyPress reads the root-blog option when its root differs from the current blog.
registration_generic_setup();
$GLOBALS['registration_generic_options']['default_role'] = 'administrator';
$GLOBALS['registration_generic_root_blog_id'] = 9;
$GLOBALS['registration_generic_current_blog_id'] = 1;
$root_blog = registration_generic_service( registration_generic_validated( 'root-blog-member', 'root-blog@example.test' ), str_repeat( '6', 64 ), str_repeat( '7', 64 ), str_repeat( '8', 64 ) );
$root_blog_result = registration_generic_run( $root_blog );
$root_blog_user = $root_blog[2]->record['user_id'];
registration_generic_assert( is_array( $root_blog_result ) && [ 'subscriber' ] === $GLOBALS['registration_generic_users'][ $root_blog_user ]->roles, 'a differing BuddyPress root blog still assigns the safe subscriber role' );
registration_generic_assert( 0 === registration_generic_hook_count( 'option_default_role' ) && 0 === registration_generic_hook_count( 'blog_option_default_role' ), 'both current and root-blog role filters are removed after activation' );

// Legacy active accounts are verified without changing their prior role or approval state.
registration_generic_setup();
$legacy_account = [ 'username' => 'legacy-member', 'email' => 'legacy@example.test', 'password' => 'Legacy-password-28!' ];
$legacy_attempt = str_repeat( '9', 64 );
$legacy_revision = str_repeat( '8', 64 );
$legacy_signup_id = BP_Signup::add( [
	'user_login' => $legacy_account['username'],
	'user_email' => $legacy_account['email'],
	'activation_key' => 'legacy-key',
	'meta' => [
		'password' => wp_hash_password( $legacy_account['password'] ),
		'iarf_registration_attempt' => $legacy_attempt,
		'iarf_registration_schema_revision' => $legacy_revision,
	],
] );
BP_Signup::$rows[ $legacy_signup_id ]['active'] = true;
$legacy_user = new RegistrationGenericPolicyUser( 3777, $legacy_account['username'], $legacy_account['email'], wp_hash_password( $legacy_account['password'] ) );
$legacy_user->set_role( 'administrator' );
$GLOBALS['registration_generic_users'][3777] = $legacy_user;
$GLOBALS['registration_generic_user_meta'][3777] = [
	'iarf_registration_attempt' => $legacy_attempt,
	'iarf_registration_schema_revision' => $legacy_revision,
	'iarf_approval_status' => 'pending',
];
$legacy_role_before = $legacy_user->roles;
$legacy_meta_before = $GLOBALS['registration_generic_user_meta'][3777];
$legacy_recovered = ( new IARF_Registration_Native_Adapter() )->owned_account( $legacy_signup_id, $legacy_account, $legacy_attempt, $legacy_revision );
registration_generic_assert( 3777 === $legacy_recovered, 'legacy active account recovery accepts its recorded provenance and compatibility status' );
registration_generic_assert( $legacy_role_before === $legacy_user->roles && $legacy_meta_before === $GLOBALS['registration_generic_user_meta'][3777], 'legacy recovery leaves the existing role and approval metadata unchanged' );

// Explicit no-notification policy holds targeted Native messages and skips review notices.
registration_generic_setup();
$GLOBALS['registration_generic_options']['default_role'] = 'administrator';
$GLOBALS['registration_generic_options'][ IARF_Registration_Policy::OPTION ] = json_encode( registration_generic_policy( 'automatic', 'none', false ) );
$none = registration_generic_service( registration_generic_validated( 'quiet-member', 'quiet@example.test' ), str_repeat( '3', 64 ), str_repeat( '4', 64 ), str_repeat( '5', 64 ) );
$none_result = registration_generic_run( $none );
$none_user = $none[2]->record['user_id'];
registration_generic_assert( is_array( $none_result ) && 'automatic' === $none_result['approval_mode'], 'no-notification automatic registration still completes' );
registration_generic_assert( is_wp_error( $GLOBALS['registration_generic_events']['bp_email_validate'] ) && true === $GLOBALS['registration_generic_events']['pre_wp_mail'] && false === $GLOBALS['registration_generic_events']['native_admin_notification'], 'notifications none suppresses targeted Native account and administrator messages' );
registration_generic_assert( 0 === $GLOBALS['registration_generic_pending_notices'] && '' === get_user_meta( $none_user, 'iarf_newsletter_subscribed', true ), 'none and no-integration modes produce no pending notice or newsletter metadata' );

// Malformed current configuration and unsafe subscriber definitions fail before Native signup.
registration_generic_setup();
$GLOBALS['registration_generic_options'][ IARF_Registration_Policy::OPTION ] = '{"schema_version":1,"approval_mode":"automatic","notifications":"native","newsletter_integration":false,"unexpected":true}';
$native = new IARF_Registration_Native_Adapter();
$preflight_policy = $native->preflight();
registration_generic_assert( is_wp_error( $preflight_policy ) && 'registration_policy_unavailable' === $preflight_policy->get_error_code() && 503 === $preflight_policy->get_error_data()['status'], 'preflight returns the current stored policy WP_Error unchanged' );
$malformed = $native->create_signup( registration_generic_validated( 'bad-policy-member', 'bad-policy@example.test' )['account'], [], [], str_repeat( '6', 64 ), str_repeat( '7', 64 ) );
registration_generic_assert( is_wp_error( $malformed ) && 'registration_policy_unavailable' === $malformed->get_error_code() && 503 === $malformed->get_error_data()['status'], 'wrong stored policy shape fails closed with 503' );
registration_generic_assert( 0 === BP_Signup::$add_calls, 'malformed policy is rejected before Native signup creation' );

registration_generic_setup();
unset( $GLOBALS['registration_generic_roles']['subscriber'] );
$missing_role = ( new IARF_Registration_Native_Adapter() )->create_signup( registration_generic_validated( 'missing-role-member', 'missing-role@example.test' )['account'], [], [], str_repeat( '8', 64 ), str_repeat( '9', 64 ) );
registration_generic_assert( is_wp_error( $missing_role ) && 0 === BP_Signup::$add_calls, 'missing subscriber role prevents Native signup creation' );

registration_generic_setup();
$GLOBALS['registration_generic_roles']['subscriber']->capabilities['manage_options'] = true;
$modified_role = ( new IARF_Registration_Native_Adapter() )->create_signup( registration_generic_validated( 'modified-role-member', 'modified-role@example.test' )['account'], [], [], str_repeat( 'a', 64 ), str_repeat( 'b', 64 ) );
registration_generic_assert( is_wp_error( $modified_role ) && 0 === BP_Signup::$add_calls, 'privileged or modified subscriber role prevents signup before Native writes' );

// Activation exceptions restore every temporary hook; ambiguous retry never creates another signup.
registration_generic_setup();
$GLOBALS['registration_generic_options']['default_role'] = 'administrator';
$GLOBALS['registration_generic_options'][ IARF_Registration_Policy::OPTION ] = json_encode( registration_generic_policy( 'automatic', 'none', false ) );
$GLOBALS['registration_generic_activation_mode'] = 'throw';
$retry = registration_generic_service( registration_generic_validated( 'retry-member', 'retry@example.test' ), str_repeat( 'c', 64 ), str_repeat( 'd', 64 ), str_repeat( 'e', 64 ) );
$retry_result = registration_generic_run( $retry );
registration_generic_assert( is_wp_error( $retry_result ) && 'registration_incomplete' === $retry_result->get_error_code(), 'interrupted Native activation retains the existing incomplete error boundary' );
$temporary_hooks = [ 'option_default_role', 'blog_option_default_role', 'insert_user_meta', 'bp_core_send_user_registration_admin_notification', 'bp_send_email', 'bp_email_validate', 'pre_wp_mail', 'newsletter_subscription', 'user_register' ];
foreach ( $temporary_hooks as $hook ) {
	registration_generic_assert( 0 === registration_generic_hook_count( $hook ), 'temporary hook is removed after activation failure: ' . $hook );
}
$retry_again = registration_generic_run( $retry );
registration_generic_assert( is_wp_error( $retry_again ) && 'registration_incomplete' === $retry_again->get_error_code(), 'ambiguous retry stays fail-closed' );
registration_generic_assert( 1 === BP_Signup::$add_calls && 0 === count( $GLOBALS['registration_generic_users'] ), 'ambiguous retry never creates a duplicate signup or account' );
registration_generic_assert( 'administrator' === bp_get_option( 'default_role' ), 'role override is absent after an exception' );

// The address check. A sign-up made while it is on waits for its link: the link is the only mail at sign-up, and the
// review mails or the welcome follow once the link is opened. With the check off, or with an address Google has proven,
// the sign-up keeps today's mails.
final class IARF_Mail_Locale {
	public static function in_locale( int $user_id, callable $callback ) { return $callback(); }
}
function wp_login_url(): string { return 'https://example.test/wp-login.php'; }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function admin_url( string $path = '' ): string { return 'https://example.test/wp-admin/' . $path; }
function wp_create_nonce( string $action ): string { return 'nonce-' . $action; }
function add_query_arg( ...$args ): string {
	if ( is_array( $args[0] ) ) { $params = $args[0]; $url = (string) $args[1]; } else { $params = [ $args[0] => $args[1] ]; $url = (string) $args[2]; }
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $params );
}
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_attr( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_url( string $url ): string { return $url; }
function esc_html__( string $text, string $domain = '' ): string { return $text; }
function esc_attr__( string $text, string $domain = '' ): string { return $text; }
function sanitize_key( string $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $key ) ); }
function iarf_email_effective_brand(): array { return [ 'legal_name' => 'IARF Legal', 'organisation_name' => 'IARF' ]; }
function iarf_send_notification_email( array $args ): bool { $GLOBALS['registration_generic_link_mails'][] = $args; return true; }
function iarf_send_approval_welcome_email( int $user_id ): bool { $GLOBALS['registration_generic_welcomes'][] = $user_id; return true; }
function delete_user_meta( int $user_id, string $key ): bool { unset( $GLOBALS['registration_generic_user_meta'][ $user_id ][ $key ] ); return true; }

/** The sign-up's link, opened as the person would open it from the mail. */
function registration_generic_open_link( int $index, int $user_id ): mixed {
	parse_str( (string) parse_url( $GLOBALS['registration_generic_link_mails'][ $index ]['link'], PHP_URL_QUERY ), $query );
	return IARF_Address_Confirmation::confirm( $user_id, $query['key'] );
}

// A waiting manual sign-up: one link at sign-up, a second on replay, and the review mails only once the link is opened.
registration_generic_setup();
$GLOBALS['registration_generic_options'][ IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION ] = '1';
$GLOBALS['registration_generic_options']['iarf_profile_preset_v1'] = '1';
add_filter( IARF_Profile_Presets::FILTER, static fn( $answer ) => $answer, 10, 2 );
$GLOBALS['registration_generic_link_mails'] = [];
$GLOBALS['registration_generic_welcomes'] = [];
$waiting_revision = str_repeat( 'f', 64 );
$waiting = registration_generic_service( registration_generic_validated( 'waiting-member', 'waiting@example.test' ), $waiting_revision, str_repeat( '1', 64 ), str_repeat( '2', 64 ) );
$waiting_result = registration_generic_run( $waiting );
$waiting_user = (int) $waiting[2]->record['user_id'];
registration_generic_assert( is_array( $waiting_result ) && true === $waiting_result['success'] && 'manual' === $waiting_result['approval_mode'], 'a waiting sign-up answers as a sign-up with its recorded approval mode' );
registration_generic_assert( 'We have sent an e-mail to waiting@example.test. Open the link in it to confirm your address.' === $waiting_result['message'] && true === $waiting_result['email_sent'], 'a waiting sign-up tells the person where the link went' );
registration_generic_assert( 1 === count( $GLOBALS['registration_generic_link_mails'] ) && 0 === $GLOBALS['registration_generic_pending_notices'], 'the link is the only mail at sign-up; the review mail waits for the address' );
$link_mail = $GLOBALS['registration_generic_link_mails'][0];
registration_generic_assert( 'waiting@example.test' === $link_mail['to'] && 'Confirm your e-mail address' === $link_mail['subject'] && 'account' === $link_mail['stream'], 'the link mail goes to the new address on the account stream' );
registration_generic_assert( 'unconfirmed' === get_user_meta( $waiting_user, 'iarf_address_state', true ) && 'pending' === get_user_meta( $waiting_user, 'iarf_approval_status', true ) && 'review' === get_user_meta( $waiting_user, 'iarf_registration_notifications', true ), 'a waiting account is unconfirmed, pending and keeps its mail policy' );
registration_generic_assert( true === ( BP_Signup::$rows[ $waiting[2]->record['signup_id'] ]['meta']['iarf_registration_address_check'] ?? false ) && 1 === BP_Signup::$add_calls, 'the signup records that its address waits, and one signup is created' );
$waiting_replay = registration_generic_run( $waiting );
registration_generic_assert( is_array( $waiting_replay ) && $waiting_replay['message'] === $waiting_result['message'] && 1 === BP_Signup::$add_calls, 'a replayed sign-up gives the same answer and creates no second signup' );
registration_generic_assert( 2 === count( $GLOBALS['registration_generic_link_mails'] ) && 0 === $GLOBALS['registration_generic_pending_notices'], 'a replay sends a fresh link, still with no review mail' );
registration_generic_assert( registration_generic_open_link( 0, $waiting_user )['outcome'] === 'invalid', 'the first link stops working once the second is sent' );
$opened = registration_generic_open_link( 1, $waiting_user );
registration_generic_assert( $opened === [ 'outcome' => 'confirmed', 'approval' => 'manual' ], 'opening the fresh link confirms a manual sign-up' );
registration_generic_assert( 'pending' === get_user_meta( $waiting_user, 'iarf_approval_status', true ) && 1 === $GLOBALS['registration_generic_pending_notices'], 'manual review keeps the account pending and sends its review mail once the address is proven' );
registration_generic_assert( registration_generic_open_link( 1, $waiting_user )['outcome'] === 'already', 'the same link cannot confirm twice' );

// A waiting automatic sign-up: approved when its link is opened, with its welcome.
registration_generic_setup();
$GLOBALS['registration_generic_options'][ IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION ] = '1';
$GLOBALS['registration_generic_link_mails'] = [];
$GLOBALS['registration_generic_welcomes'] = [];
$auto = registration_generic_service( registration_generic_validated( 'auto-member', 'auto@example.test' ), str_repeat( '3', 64 ), str_repeat( '4', 64 ), str_repeat( '5', 64 ) );
$auto_result = registration_generic_run( $auto );
$auto_user = (int) $auto[2]->record['user_id'];
registration_generic_assert( is_array( $auto_result ) && 'automatic' === $auto_result['approval_mode'] && 1 === count( $GLOBALS['registration_generic_link_mails'] ), 'an automatic sign-up that waits sends its link and nothing else' );
registration_generic_assert( 'pending' === get_user_meta( $auto_user, 'iarf_approval_status', true ) && [] === $GLOBALS['registration_generic_welcomes'], 'an automatic sign-up is not approved before its address is proven' );
registration_generic_assert( [ 'outcome' => 'confirmed', 'approval' => 'automatic' ] === registration_generic_open_link( 0, $auto_user ) && 'approved' === get_user_meta( $auto_user, 'iarf_approval_status', true ), 'opening the link approves an automatic sign-up' );
registration_generic_assert( [ $auto_user ] === $GLOBALS['registration_generic_welcomes'], 'the approval sends the welcome once' );

// Google has proven the address: no link, and the sign-up keeps its approval as today.
registration_generic_setup();
$GLOBALS['registration_generic_options'][ IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION ] = '1';
$GLOBALS['registration_generic_link_mails'] = [];
$google = registration_generic_service( registration_generic_validated( 'google-member', 'google@example.test' ), str_repeat( '6', 64 ), str_repeat( '7', 64 ), str_repeat( '8', 64 ) );
$google_pending = null;
$google_result = $google[3]->invokeArgs( $google[0], [ [], str_repeat( '6', 64 ), str_repeat( '7', 64 ), str_repeat( '8', 64 ), str_repeat( '8', 64 ), registration_generic_context( str_repeat( '6', 64 ) ), null, &$google_pending ] );
$google_user = (int) $google[2]->record['user_id'];
registration_generic_assert( is_array( $google_result ) && 'Account created successfully!' === $google_result['message'] && null === $google_pending, 'a sign-up that Google has proven keeps its answer and sends nothing at sign-up' );
registration_generic_assert( [] === $GLOBALS['registration_generic_link_mails'] && '' === get_user_meta( $google_user, 'iarf_address_state', true ), 'a proven address gets no link and no waiting state' );

// With the check off, a sign-up is exactly as before: its answer, its review mail, no link.
registration_generic_setup();
$GLOBALS['registration_generic_options']['iarf_profile_preset_v1'] = '1';
add_filter( IARF_Profile_Presets::FILTER, static fn( $answer ) => $answer, 10, 2 );
$GLOBALS['registration_generic_link_mails'] = [];
$off = registration_generic_service( registration_generic_validated( 'off-member', 'off@example.test' ), str_repeat( '9', 64 ), str_repeat( 'a', 64 ), str_repeat( 'b', 64 ) );
$off_result = registration_generic_run( $off );
$off_user = (int) $off[2]->record['user_id'];
registration_generic_assert( is_array( $off_result ) && 'Account created successfully!' === $off_result['message'] && 'manual' === $off_result['approval_mode'], 'with the check off the answer is the one it has always been' );
registration_generic_assert( 1 === $GLOBALS['registration_generic_pending_notices'] && [] === $GLOBALS['registration_generic_link_mails'] && '' === get_user_meta( $off_user, 'iarf_address_state', true ), 'with the check off the review mail is sent at sign-up and no link is made' );


// A taken address. With the check on, it gets the answer a new address gets and its owner is told once by mail. With the
// check off, or a taken username, the sign-up is refused as before.
registration_generic_setup();
$GLOBALS['registration_generic_options'][ IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION ] = '1';
$GLOBALS['registration_generic_link_mails'] = [];
$owner_member = new RegistrationGenericPolicyUser( 4001, 'existing-member', 'taken@example.test', 'stored' );
$owner_member->display_name = 'Existing Member';
$GLOBALS['registration_generic_users'][4001] = $owner_member;
$taken = registration_generic_service( registration_generic_validated( 'fresh-name', 'taken@example.test' ), str_repeat( 'e', 64 ), str_repeat( 'c', 64 ), str_repeat( 'd', 64 ) );
$signups_before = BP_Signup::$add_calls;
$taken_result = registration_generic_run( $taken );
registration_generic_assert( is_array( $taken_result ) && 'We have sent an e-mail to taken@example.test. Open the link in it to confirm your address.' === $taken_result['message'] && true === $taken_result['email_sent'] && 'automatic' === $taken_result['approval_mode'], 'a taken address answers as a new address does' );
registration_generic_assert( ['success', 'message', 'approval_mode', 'address_confirmation', 'email_sent'] === array_keys( $taken_result ), 'the taken answer has the same keys as a new answer' );
registration_generic_assert( $signups_before === BP_Signup::$add_calls && null === $taken[2]->record && 1 === count( $GLOBALS['registration_generic_users'] ), 'a taken address creates no signup, journal or account' );
registration_generic_assert( 1 === count( $GLOBALS['registration_generic_link_mails'] ) && 'You already have an account' === $GLOBALS['registration_generic_link_mails'][0]['subject'] && 'taken@example.test' === $GLOBALS['registration_generic_link_mails'][0]['to'], 'the owner of the address is told once, by mail' );

registration_generic_setup();
$GLOBALS['registration_generic_link_mails'] = [];
$GLOBALS['registration_generic_users'][4001] = $owner_member;
$refused = registration_generic_service( registration_generic_validated( 'fresh-name', 'taken@example.test' ), str_repeat( 'e', 64 ), str_repeat( 'c', 64 ), str_repeat( 'd', 64 ) );
$refused_result = registration_generic_run( $refused );
registration_generic_assert( $refused_result instanceof WP_Error && 'registration_account_unavailable' === $refused_result->get_error_code() && [] === $GLOBALS['registration_generic_link_mails'], 'with the check off a taken address is refused as before, with no mail' );

registration_generic_setup();
$GLOBALS['registration_generic_options'][ IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION ] = '1';
$GLOBALS['registration_generic_link_mails'] = [];
$GLOBALS['registration_generic_users'][4002] = new RegistrationGenericPolicyUser( 4002, 'fresh-name', 'other@example.test', 'stored' );
$name_taken = registration_generic_service( registration_generic_validated( 'fresh-name', 'new-one@example.test' ), str_repeat( 'e', 64 ), str_repeat( 'c', 64 ), str_repeat( 'd', 64 ) );
$name_result = registration_generic_run( $name_taken );
registration_generic_assert( $name_result instanceof WP_Error && 'registration_account_unavailable' === $name_result->get_error_code() && [] === $GLOBALS['registration_generic_link_mails'], 'a taken username is refused whatever the address check says' );

echo 'registration_generic_policy_test: passed ' . $GLOBALS['registration_generic_assertions'] . " assertions\n";
