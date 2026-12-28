<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

final class WP_Error {
	private string $code;
	private string $message;
	private mixed $data;

	public function __construct( string $code = '', string $message = '', mixed $data = null ) {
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

	public function get_error_data(): mixed {
		return $this->data;
	}
}

final class WP_Hook {
	/** @var array<int, array<string, array{function: mixed, accepted_args: int}>> */
	public array $callbacks = [];
}

$GLOBALS['profile_scope_events'] = [
	'constructors' => 0,
	'field_gets' => 0,
	'native_setter_calls' => 0,
	'native_activation_calls' => 0,
	'active_callbacks_during_setter' => 0,
	'active_callbacks_during_activation' => 0,
	'activation_guard_counts' => [],
	'persisted_value' => null,
	'cache_deletes' => [],
	'users' => [],
	'user_meta' => [],
	'block_remove' => false,
];
$GLOBALS['wp_filter'] = [];
$GLOBALS['profile_scope_cache'] = [];

function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['registration_test_options'][ $name ] ?? $default; }
function profile_scope_callback_id( mixed $callback ): string {
	if ( is_string( $callback ) ) {
		return $callback;
	}
	if ( is_array( $callback ) && 2 === count( $callback ) ) {
		if ( is_object( $callback[0] ) ) {
			return spl_object_hash( $callback[0] ) . $callback[1];
		}
		return (string) $callback[0] . '::' . (string) $callback[1];
	}
	if ( is_object( $callback ) ) {
		return spl_object_hash( $callback );
	}
	return 'invalid:' . get_debug_type( $callback );
}

function add_filter( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
		$GLOBALS['wp_filter'][ $hook ] = new WP_Hook();
	}
	$id = profile_scope_callback_id( $callback );
	$GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $id ] = [
		'function' => $callback,
		'accepted_args' => $accepted_args,
	];
	ksort( $GLOBALS['wp_filter'][ $hook ]->callbacks, SORT_NUMERIC );
	return true;
}

function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $hook, $callback, $priority, $accepted_args );
}

function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
	if ( 'bp_xprofile_set_field_data_pre_save' === $hook && $GLOBALS['profile_scope_events']['block_remove'] ) {
		return false;
	}
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) || ! $GLOBALS['wp_filter'][ $hook] instanceof WP_Hook ) {
		return false;
	}
	$id = profile_scope_callback_id( $callback );
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $id ] ) ) {
		return false;
	}
	unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $id ] );
	if ( [] === $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ) {
		unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] );
	}
	return true;
}

function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool {
	return remove_filter( $hook, $callback, $priority );
}

function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	$registered = $GLOBALS['wp_filter'][ $hook ] ?? null;
	if ( ! $registered instanceof WP_Hook ) {
		return $value;
	}
	foreach ( $registered->callbacks as $entries ) {
		foreach ( $entries as $entry ) {
			$call_args = array_slice( array_merge( [ $value ], $args ), 0, $entry['accepted_args'] );
			$value = ( $entry['function'] )( ...$call_args );
		}
	}
	return $value;
}

function do_action( string $hook, mixed ...$args ): void {
	$registered = $GLOBALS['wp_filter'][ $hook ] ?? null;
	if ( ! $registered instanceof WP_Hook ) {
		return;
	}
	foreach ( $registered->callbacks as $entries ) {
		foreach ( $entries as $entry ) {
			( $entry['function'] )( ...array_slice( $args, 0, $entry['accepted_args'] ) );
		}
	}
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

class BP_XProfile_Field_Type_WordPress {
	public string $wp_user_key = 'description';
	public bool $supports_options = false;
	public static int $set_calls = 0;

	public function __construct( bool $register_setter = true ) {
		++$GLOBALS['profile_scope_events']['constructors'];
		if ( $register_setter ) {
			add_filter( 'bp_xprofile_set_field_data_pre_save', [ $this, 'set_field_value' ], 10, 2 );
		}
	}

	public function set_field_value( mixed $value, mixed $field = null ): mixed {
		++self::$set_calls;
		return $value;
	}

	public function other_method( mixed $value, mixed $field = null ): mixed {
		return $value;
	}

	public function get_field_value( int $user_id, int $field_id ): array {
		return [ 'value' => 'canonical fixture profile value' ];
	}

	public function is_valid( mixed $value ): bool {
		return is_string( $value );
	}
}

final class ProfileScopeUnrelatedHandler {
	public function set_field_value( mixed $value, mixed $field = null ): mixed {
		return $value;
	}

	public function other_method( mixed $value, mixed $field = null ): mixed {
		return $value;
	}
}

final class ProfileScopeField {
	public int $id = 4;
	public int $group_id = 2;
	public int $parent_id = 0;
	public int $field_order = 0;
	public string $type = 'wp-biography';
	public string $name = 'Biography';
	public string $description = '';
	public bool $is_required = false;
	public bool $can_delete = true;
	public mixed $type_obj = null;

	public function get_field_type_supports(): array {
		return [ 'required' => false, 'allow_custom_visibility' => false ];
	}

	public function field_type_supports( string $feature ): bool {
		return false;
	}

	public function get_default_visibility(): string {
		return 'public';
	}

	public function get_allow_custom_visibility(): string {
		return 'disabled';
	}
}

final class ProfileScopeDatabase {
	public string $last_error = '';

	public function prepare( string $query, mixed ...$args ): string {
		return $query;
	}

	public function get_results( string $query ): array {
		if ( str_contains( $query, 'f.type' ) ) {
			return [ (object) [ 'id' => 4, 'type' => 'wp-biography', 'meta_key' => null, 'meta_value' => null ] ];
		}
		if ( str_contains( $query, 'SELECT * FROM' ) ) {
			return [ (object) [
				'id' => 4,
				'group_id' => 2,
				'parent_id' => 0,
				'type' => 'wp-biography',
				'name' => 'Biography',
				'description' => '',
				'is_required' => 0,
				'field_order' => 0,
				'option_order' => 0,
				'can_delete' => 1,
				'is_default_option' => 0,
			] ];
		}
		return [];
	}
}

final class BP_Signup {
	public int $id = 0;
	public string $user_login = '';
	public string $user_email = '';
	public string $activation_key = '';
	public array $meta = [];
	public bool $active = false;
	public static array $rows = [];
	public static int $next_id = 80;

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
		$this->active = $row['active'];
		return true;
	}

	public static function add( array $args ): int|false {
		if ( ! isset( $args['meta'] ) || ! is_array( $args['meta'] ) ) {
			return false;
		}
		$id = self::$next_id++;
		$meta = $args['meta'];
		$meta['sent_date'] ??= '0000-00-00 00:00:00';
		$meta['count_sent'] ??= 0;
		self::$rows[ $id ] = [
			'user_login' => $args['user_login'],
			'user_email' => $args['user_email'],
			'activation_key' => $args['activation_key'],
			'meta' => $meta,
			'active' => false,
		];
		return $id;
	}
}

function bp_xprofile_get_groups( array $args ): array {
	return [ (object) [ 'id' => 2, 'name' => 'General', 'group_order' => 0 ] ];
}

function bp_xprofile_get_field_types(): array {
	return [ 'wp-biography' => true ];
}

function bp_xprofile_create_field_type( string $type ): object {
	return new BP_XProfile_Field_Type_WordPress();
}

function bp_xprofile_get_wp_user_keys(): array {
	return [ 'description' ];
}

function xprofile_get_field( int $field_id, mixed $args = null, bool $get_data = false ): object {
	++$GLOBALS['profile_scope_events']['field_gets'];
	new BP_XProfile_Field_Type_WordPress();
	return new ProfileScopeField();
}

function xprofile_set_field_data( int $field_id, int $user_id, mixed $value, bool $required = false ): bool {
	++$GLOBALS['profile_scope_events']['native_setter_calls'];
	new BP_XProfile_Field_Type_WordPress();
	$GLOBALS['profile_scope_events']['active_callbacks_during_setter'] = profile_scope_target_callback_count();
	$stored = apply_filters( 'bp_xprofile_set_field_data_pre_save', $value, new ProfileScopeField() );
	$GLOBALS['profile_scope_events']['persisted_value'] = $stored;
	return true;
}

function bp_xprofile_get_meta( int $id, string $object_type, string $meta_key, bool $single = false ): mixed {
	return false;
}

function bp_xprofile_update_meta_cache( array $object_ids ): void {}

function buddypress(): object {
	return (object) [ 'profile' => (object) [ 'table_name_fields' => 'wp_bp_xprofile_fields', 'table_name_meta' => 'wp_bp_xprofile_meta' ] ];
}

function wp_cache_get( mixed $key, string $group = '', bool $force = false, mixed &$found = null ): mixed {
	$found = array_key_exists( $group, $GLOBALS['profile_scope_cache'] ) && array_key_exists( $key, $GLOBALS['profile_scope_cache'][ $group ] );
	return $found ? $GLOBALS['profile_scope_cache'][ $group ][ $key ] : false;
}

function wp_cache_add( mixed $key, mixed $value, string $group = '' ): bool {
	if ( ! isset( $GLOBALS['profile_scope_cache'][ $group ] ) ) {
		$GLOBALS['profile_scope_cache'][ $group ] = [];
	}
	if ( array_key_exists( $key, $GLOBALS['profile_scope_cache'][ $group ] ) ) {
		return false;
	}
	$GLOBALS['profile_scope_cache'][ $group ][ $key ] = $value;
	return true;
}

function get_userdata( int $user_id ): object|false {
	return $GLOBALS['profile_scope_events']['users'][ $user_id ] ?? false;
}

function get_role( string $role ): object|null {
	return 'subscriber' === $role ? (object) [ 'capabilities' => [ 'read' => true, 'level_0' => true ] ] : null;
}

function get_user_by( string $field, string $value ): object|false {
	foreach ( $GLOBALS['profile_scope_events']['users'] as $user ) {
		if ( 'login' === $field && $user->user_login === $value ) {
			return $user;
		}
	}
	return false;
}

function get_user_meta( int $user_id, string $key, bool $single = false ): mixed {
	return $GLOBALS['profile_scope_events']['user_meta'][ $user_id ][ $key ] ?? '';
}

function update_user_meta( int $user_id, string $key, mixed $value ): bool {
	$GLOBALS['profile_scope_events']['user_meta'][ $user_id ][ $key ] = $value;
	return true;
}

function is_multisite(): bool {
	return false;
}

function wp_hash_password( string $password ): string {
	return '$fixture$' . hash( 'sha256', $password );
}

function wp_check_password( string $password, string $hash ): bool {
	return hash_equals( wp_hash_password( $password ), $hash );
}

function wp_generate_password( int $length = 12, bool $special_chars = true ): string {
	// Unique per call, as in WordPress, so each signup gets its own activation key.
	static $calls = 0;
	return str_pad( 'native-scope-activation-' . ++$calls, $length, 'x' );
}

function wp_cache_delete( mixed $key, string $group = '' ): bool {
	$GLOBALS['profile_scope_events']['cache_deletes'][] = [ $key, $group ];
	return true;
}

function username_exists( string $username ): bool {
	return false;
}

function email_exists( string $email ): bool {
	return false;
}

function bp_core_activate_signup( string $activation_key ): int|WP_Error {
	++$GLOBALS['profile_scope_events']['native_activation_calls'];
	new BP_XProfile_Field_Type_WordPress();
	$GLOBALS['profile_scope_events']['active_callbacks_during_activation'] = profile_scope_target_callback_count();
	foreach ( [ 'insert_user_meta', 'bp_core_send_user_registration_admin_notification', 'bp_send_email', 'bp_email_validate', 'pre_wp_mail', 'newsletter_subscription', 'user_register' ] as $hook ) {
		$GLOBALS['profile_scope_events']['activation_guard_counts'][ $hook ] = profile_scope_hook_callback_count( $hook );
	}
	$signup_id = 0;
	foreach ( BP_Signup::$rows as $id => &$row ) {
		if ( $row['activation_key'] === $activation_key ) {
			$row['active'] = true;
			$signup_id = (int) $id;
			break;
		}
	}
	unset( $row );
	if ( $signup_id <= 0 ) {
		return new WP_Error( 'missing_signup', 'Missing fixture signup.' );
	}
	$signup = BP_Signup::$rows[ $signup_id ];
	$user_id = 501;
	$user = (object) [
		'ID' => $user_id,
		'user_login' => $signup['user_login'],
		'user_email' => $signup['user_email'],
		'user_pass' => $signup['meta']['password'],
		'roles' => [ apply_filters( 'option_default_role', 'subscriber' ) ],
		'allcaps' => [ 'read' => true ],
	];
	$GLOBALS['profile_scope_events']['users'][ $user_id ] = $user;
	$meta = apply_filters( 'insert_user_meta', [], $user, false, [] );
	$GLOBALS['profile_scope_events']['user_meta'][ $user_id ] = $meta;
	do_action( 'user_register', $user_id );
	return $user_id;
}

function profile_scope_target_callback_count(): int {
	$hook = $GLOBALS['wp_filter']['bp_xprofile_set_field_data_pre_save'] ?? null;
	if ( ! $hook instanceof WP_Hook ) {
		return 0;
	}
	$count = 0;
	foreach ( $hook->callbacks as $priority => $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$function = $entry['function'];
			if ( 10 === $priority && 2 === $entry['accepted_args']
				&& is_array( $function ) && isset( $function[0], $function[1] )
				&& $function[0] instanceof BP_XProfile_Field_Type_WordPress
				&& 'set_field_value' === $function[1]
			) {
				++$count;
			}
		}
	}
	return $count;
}

function profile_scope_hook_callback_count( string $hook_name ): int {
	$hook = $GLOBALS['wp_filter'][ $hook_name ] ?? null;
	if ( ! $hook instanceof WP_Hook ) {
		return 0;
	}
	$count = 0;
	foreach ( $hook->callbacks as $entries ) {
		$count += count( $entries );
	}
	return $count;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-buddypress-field-adapter.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-native-adapter.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-registration-newsletter-service.php';
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $value ): string {
		return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
	}
}
// The real preference rules, so the digest choice is checked against the shape delivery reads.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';

function profile_scope_assert( bool $condition, string $message ): void {
	$GLOBALS['profile_scope_assertions'] = ( $GLOBALS['profile_scope_assertions'] ?? 0 ) + 1;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function profile_scope_callbacks(): array {
	$hook = $GLOBALS['wp_filter']['bp_xprofile_set_field_data_pre_save'] ?? null;
	return $hook instanceof WP_Hook ? $hook->callbacks : [];
}

function profile_scope_reset_callbacks(): void {
	$GLOBALS['wp_filter']['bp_xprofile_set_field_data_pre_save'] = new WP_Hook();
}

function profile_scope_add_unrelated_baseline(): array {
	$baseline = new BP_XProfile_Field_Type_WordPress();
	add_filter( 'bp_xprofile_set_field_data_pre_save', [ $baseline, 'set_field_value' ], 5, 2 );
	$args_one = new BP_XProfile_Field_Type_WordPress( false );
	add_filter( 'bp_xprofile_set_field_data_pre_save', [ $args_one, 'set_field_value' ], 10, 1 );
	$unrelated = new ProfileScopeUnrelatedHandler();
	add_filter( 'bp_xprofile_set_field_data_pre_save', [ $unrelated, 'set_field_value' ], 10, 2 );
	add_filter( 'bp_xprofile_set_field_data_pre_save', [ $baseline, 'other_method' ], 10, 2 );
	add_filter( 'bp_xprofile_set_field_data_pre_save', static fn( $value, $field = null ) => $value, 10, 1 );
	return profile_scope_callbacks();
}

function profile_scope_account(): array {
	return [ 'username' => 'scope_fixture_member', 'email' => 'scope-fixture@example.test', 'password' => 'scope-password-123' ];
}

function profile_scope_native_adapter(): IARF_Registration_Native_Adapter {
	return new IARF_Registration_Native_Adapter( static fn() => [
		'schema_version' => 1, 'approval_mode' => 'manual', 'notifications' => 'none', 'newsletter_integration' => true,
	] );
}

$GLOBALS['profile_scope_assertions'] = 0;
$hook = 'bp_xprofile_set_field_data_pre_save';

// A callback created inside the utility is removed, while pre-existing and
// unrelated callback identities, priorities, accepted args, and order survive.
profile_scope_reset_callbacks();
$baseline = profile_scope_add_unrelated_baseline();
$result = IARF_BuddyPress_Field_Adapter::with_native_wordpress_setters(
	static function (): string {
		new BP_XProfile_Field_Type_WordPress();
		new BP_XProfile_Field_Type_WordPress();
		$nonmatching = new BP_XProfile_Field_Type_WordPress( false );
		add_filter( 'bp_xprofile_set_field_data_pre_save', [ $nonmatching, 'set_field_value' ], 9, 2 );
		add_filter( 'bp_xprofile_set_field_data_pre_save', [ $nonmatching, 'set_field_value' ], 10, 1 );
		$other = new ProfileScopeUnrelatedHandler();
		add_filter( 'bp_xprofile_set_field_data_pre_save', [ $other, 'set_field_value' ], 10, 2 );
		return 'operation-result';
	}
);
$after = profile_scope_callbacks();
profile_scope_assert( 'operation-result' === $result, 'The utility must return the operation result unchanged.' );
profile_scope_assert( $baseline !== $after, 'New nonmatching callbacks should remain registered.' );
foreach ( $baseline as $priority => $entries ) {
	foreach ( $entries as $id => $entry ) {
		profile_scope_assert( isset( $after[ $priority ][ $id ] ) && $after[ $priority ][ $id ] === $entry, 'Every pre-existing callback identity and entry must be preserved.' );
	}
}
profile_scope_assert( 1 === profile_scope_target_callback_count(), 'Only the pre-existing priority-10/two-argument WordPress setter may remain.' );
profile_scope_assert( isset( $after[9] ) && 1 === count( $after[9] ), 'New callbacks outside the exact Native signature must remain.' );
profile_scope_assert( 2 === count( $after[10] ) - count( $baseline[10] ), 'New nonmatching priority-10 callbacks must remain.' );

// Cleanup still runs when the wrapped operation throws, and the original
// exception is preserved when cleanup succeeds.
profile_scope_reset_callbacks();
$throw_baseline = profile_scope_add_unrelated_baseline();
$operation_exception = null;
try {
	IARF_BuddyPress_Field_Adapter::with_native_wordpress_setters(
		static function (): never {
			new BP_XProfile_Field_Type_WordPress();
			throw new RuntimeException( 'operation sentinel' );
		}
	);
} catch ( RuntimeException $error ) {
	$operation_exception = $error;
}
profile_scope_assert( $operation_exception instanceof RuntimeException && 'operation sentinel' === $operation_exception->getMessage(), 'Successful cleanup must preserve the operation exception.' );
profile_scope_assert( $throw_baseline === profile_scope_callbacks(), 'Throwing operations must still restore the pre-existing callback map.' );

// An unremovable newly-owned callback fails closed with a sanitized error.
profile_scope_reset_callbacks();
$failure_baseline = profile_scope_add_unrelated_baseline();
$GLOBALS['profile_scope_events']['block_remove'] = true;
$cleanup_error = null;
try {
	IARF_BuddyPress_Field_Adapter::with_native_wordpress_setters(
		static function (): void {
			new BP_XProfile_Field_Type_WordPress();
		}
	);
} catch ( RuntimeException $error ) {
	$cleanup_error = $error;
}
$GLOBALS['profile_scope_events']['block_remove'] = false;
profile_scope_assert( $cleanup_error instanceof RuntimeException, 'An unremovable Native setter callback must fail closed.' );
profile_scope_assert( 'Native profile setter callbacks could not be restored.' === $cleanup_error->getMessage(), 'Cleanup failures must use the sanitized message.' );
profile_scope_assert( ! str_contains( $cleanup_error->getMessage(), 'sentinel' ), 'Cleanup failures must not leak the wrapped error.' );
foreach ( $failure_baseline as $priority => $entries ) {
	foreach ( $entries as $id => $entry ) {
		profile_scope_assert( isset( profile_scope_callbacks()[ $priority ][ $id ] ), 'Cleanup failure must leave existing callbacks intact.' );
	}
}
profile_scope_reset_callbacks();
profile_scope_add_unrelated_baseline();
foreach ( profile_scope_callbacks() as $priority => $entries ) {
	foreach ( $entries as $entry ) {
		$function = $entry['function'];
		if ( is_array( $function ) && $function[0] instanceof BP_XProfile_Field_Type_WordPress && 'set_field_value' === $function[1] && 10 === $priority && 2 === $entry['accepted_args'] ) {
			remove_filter( $hook, $function, $priority );
		}
	}
}

// An absent hook is a valid no-op environment when no Native callback appears.
unset( $GLOBALS['wp_filter'][ $hook ] );
profile_scope_assert( 'no-hook' === IARF_BuddyPress_Field_Adapter::with_native_wordpress_setters( static fn() => 'no-hook' ), 'The utility must support a genuinely absent hook.' );

// Real adapter definition, value, validation and write paths scope each Native
// getter/constructor/setter call; only the actual write executes the callback.
profile_scope_reset_callbacks();
$baseline = profile_scope_add_unrelated_baseline();
$GLOBALS['profile_scope_events']['users'][101] = (object) [ 'ID' => 101, 'user_login' => 'profile_scope_owner', 'user_email' => 'owner@example.test' ];
$adapter = new IARF_BuddyPress_Field_Adapter( new ProfileScopeDatabase() );
$definitions = $adapter->read_definitions();
profile_scope_assert( is_array( $definitions ) && 1 === count( $definitions['fields'] ?? [] ), 'Definition reading should succeed through the Native-backed fallback constructor: ' . ( is_wp_error( $definitions ) ? $definitions->get_error_code() : get_debug_type( $definitions ) ) . '.' );
profile_scope_assert( $baseline === profile_scope_callbacks(), 'Definition getters and fallback constructors must not leak setter callbacks.' );

$value = $adapter->read_value( 4, 101 );
profile_scope_assert( 'canonical fixture profile value' === $value, 'Canonical value reads should continue to work: ' . ( is_wp_error( $value ) ? $value->get_error_code() : get_debug_type( $value ) ) . '.' );
profile_scope_assert( $baseline === profile_scope_callbacks(), 'Value getters and type fallback constructors must not leak setter callbacks.' );

$definition = [
	'source' => [ 'provider' => 'buddypress', 'field_id' => 4 ],
	'native_type' => 'wp-biography',
	'supports_options' => false,
	'choices' => [],
];
$validated = $adapter->validate_native( $definition, 'validated profile value', false );
profile_scope_assert( 'validated profile value' === $validated, 'Native validation should preserve a valid canonical value.' );
profile_scope_assert( $baseline === profile_scope_callbacks(), 'Validation field reads and fallback constructors must not leak setter callbacks.' );

$setter_calls_before = BP_XProfile_Field_Type_WordPress::$set_calls;
$written = $adapter->write_value( 4, 101, 'write through Native', false );
profile_scope_assert( true === $written, 'The Native write path should preserve its success result.' );
profile_scope_assert( 1 === $GLOBALS['profile_scope_events']['native_setter_calls'], 'The Native setter should be invoked exactly once.' );
profile_scope_assert( 2 <= $GLOBALS['profile_scope_events']['active_callbacks_during_setter'], 'Native setter callbacks must remain active while the Native setter runs.' );
profile_scope_assert( BP_XProfile_Field_Type_WordPress::$set_calls > $setter_calls_before, 'The Native callback chain should execute during the setter.' );
profile_scope_assert( 'write through Native' === $GLOBALS['profile_scope_events']['persisted_value'], 'The Native callback chain should persist the requested value.' );
profile_scope_assert( $baseline === profile_scope_callbacks(), 'Getter, constructor and write callbacks must be removed after the Native write returns.' );

// The actual registration adapter encloses the newsletter wrapper around
// Native activation, so callbacks created during activation are also removed.
profile_scope_reset_callbacks();
$activation_baseline = profile_scope_add_unrelated_baseline();
$signup_adapter = profile_scope_native_adapter();
$account = profile_scope_account();
$attempt = str_repeat( 'a', 64 );
$revision = str_repeat( 'b', 64 );
$GLOBALS['wpdb'] = new ProfileScopeDatabase();
$signup_id = $signup_adapter->create_signup( $account, [ 4 => 'Biography' ], [ 'newsletter' => false ], $attempt, $revision );
profile_scope_assert( is_int( $signup_id ) && $signup_id > 0, 'The fixture should create an owned Native signup before activation.' );
$activated = $signup_adapter->activate( $signup_id, $account, [ 'newsletter' => false ], $attempt, $revision );
profile_scope_assert( 501 === $activated, 'The Native activation path should retain its verified account result.' );
profile_scope_assert( 1 === $GLOBALS['profile_scope_events']['native_activation_calls'], 'Native activation should be invoked exactly once.' );
profile_scope_assert( 2 <= $GLOBALS['profile_scope_events']['active_callbacks_during_activation'], 'New field-type setters must remain registered during Native activation.' );
profile_scope_assert( $activation_baseline === profile_scope_callbacks(), 'Setter callbacks created during activation must be removed afterward.' );
profile_scope_assert( 'pending' === get_user_meta( 501, 'iarf_approval_status', true ), 'The existing pending-approval guard must remain active during activation.' );
foreach ( [ 'insert_user_meta', 'bp_core_send_user_registration_admin_notification', 'bp_send_email', 'bp_email_validate', 'pre_wp_mail', 'newsletter_subscription', 'user_register' ] as $hook ) {
	profile_scope_assert( ( $GLOBALS['profile_scope_events']['activation_guard_counts'][ $hook ] ?? 0 ) > 0, 'The existing consent or notification wrapper must remain active during Native activation.' );
}
profile_scope_assert( '' === get_user_meta( 501, IARF_NOTIFICATION_PREFERENCES_META_KEY, true ), 'An account without the digest choice must keep the default preferences untouched.' );

// A ticked digest choice starts the weekly Network digest; an unticked one changes nothing.
foreach ( [ 'c' => true, 'd' => false ] as $attempt_char => $digest ) {
	$digest_account = [ 'username' => 'scope_digest_' . $attempt_char, 'email' => 'scope-digest-' . $attempt_char . '@example.test', 'password' => 'scope-password-123' ];
	$digest_signup = $signup_adapter->create_signup( $digest_account, [ 4 => 'Biography' ], [ 'newsletter' => false, 'network_digest' => $digest ], str_repeat( $attempt_char, 64 ), $revision );
	profile_scope_assert( is_int( $digest_signup ) && $digest_signup > 0, 'The digest fixture should create an owned Native signup.' );
	$digest_user = $signup_adapter->activate( $digest_signup, $digest_account, [ 'newsletter' => false, 'network_digest' => $digest ], str_repeat( $attempt_char, 64 ), $revision );
	profile_scope_assert( 501 === $digest_user, "Activation with a digest choice should still return the verified account: " . ( is_wp_error( $digest_user ) ? $digest_user->get_error_code() : var_export( $digest_user, true ) ) );
	$digest_preferences = get_user_meta( 501, IARF_NOTIFICATION_PREFERENCES_META_KEY, true );
	if ( $digest ) {
		profile_scope_assert( is_array( $digest_preferences ) && 'weekly' === iarf_notification_normalize_preferences( $digest_preferences )['network_digest_frequency'], 'A ticked digest choice must store the weekly Network digest.' );
		profile_scope_assert( IARF_NOTIFICATION_PREFERENCES_VERSION === ( $digest_preferences['schema_version'] ?? null ), 'The digest choice must store complete, normalised preferences.' );
	} else {
		profile_scope_assert( '' === $digest_preferences, 'An unticked digest choice must leave the preferences untouched.' );
	}
	profile_scope_assert( 'pending' === get_user_meta( 501, 'iarf_approval_status', true ), 'The digest choice must not change the pending-approval state.' );
}

echo 'profile_native_wordpress_hook_scope_test: passed ' . $GLOBALS['profile_scope_assertions'] . " assertions\n";
