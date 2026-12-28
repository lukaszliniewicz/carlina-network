<?php

declare(strict_types=1);

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

// Predefine the WordPress/BuddyPress stubs the shared fixture checks for.
$GLOBALS['visibility_test_actions'] = [];
$GLOBALS['visibility_test_filters'] = [];
$GLOBALS['visibility_test_levels'] = [];
$GLOBALS['visibility_test_unreadable'] = [];
$GLOBALS['visibility_test_meta_cache'] = [];
$GLOBALS['visibility_test_meta_prime_calls'] = 0;
$GLOBALS['visibility_test_meta_reads'] = 0;
$GLOBALS['visibility_test_call_log'] = [];
$GLOBALS['visibility_test_level_behavior'] = [];
$GLOBALS['visibility_test_friends_active'] = true;
$GLOBALS['visibility_test_caps'] = [];
$GLOBALS['visibility_test_field_settings'] = [];
$GLOBALS['visibility_test_field_types'] = [ 6 => 'wp-biography' ];
$GLOBALS['visibility_test_wpdb_calls'] = 0;
$GLOBALS['visibility_test_failing_values'] = [];
$GLOBALS['visibility_test_stale_list'] = null;
$GLOBALS['visibility_test_lock_log'] = [];
define( 'DB_NAME', 'visibility_test' );

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['visibility_test_actions'][ $hook ][] = $callback;
	return true;
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['visibility_test_filters'][ $hook ][] = $callback;
	return true;
}
function do_action( $hook, ...$args ): void {
	foreach ( $GLOBALS['visibility_test_actions'][ $hook ] ?? [] as $callback ) {
		$callback( ...$args );
	}
}
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['visibility_test_filters'][ $hook ] ?? [] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	$foundation = $GLOBALS['profile_foundation_filters'][ $hook ] ?? null;
	if ( is_callable( $foundation ) ) {
		$value = $foundation( $value, ...$args );
	}
	return $value;
}
function update_meta_cache( $meta_type, $object_ids ) {
	$GLOBALS['visibility_test_meta_prime_calls']++;
	foreach ( (array) $object_ids as $object_id ) {
		$object_id = (int) $object_id;
		if ( ! array_key_exists( $object_id, $GLOBALS['visibility_test_meta_cache'] ) ) {
			$GLOBALS['visibility_test_meta_cache'][ $object_id ] = $GLOBALS['visibility_test_levels'][ $object_id ] ?? [];
		}
	}
	return [];
}
function get_user_meta( $user_id, $key = '', $single = false ) {
	if ( 'bp_xprofile_visibility_levels' === $key ) $GLOBALS['visibility_test_meta_reads']++;
	$user_id = (int) $user_id;
	if ( '' === $key ) return empty( $GLOBALS['visibility_test_unreadable'][ $user_id ] ) ? [ 'nickname' => [ 'Member' ] ] : [];
	if ( 'bp_xprofile_visibility_levels' !== $key ) return '';
	if ( ! empty( $GLOBALS['visibility_test_unreadable'][ $user_id ] ) ) return '';
	if ( ! array_key_exists( $user_id, $GLOBALS['visibility_test_meta_cache'] ) ) {
		$GLOBALS['visibility_test_meta_cache'][ $user_id ] = $GLOBALS['visibility_test_levels'][ $user_id ] ?? [];
	}
	return $GLOBALS['visibility_test_meta_cache'][ $user_id ];
}
function wp_cache_delete( $key, $group = '' ): bool {
	$GLOBALS['visibility_test_cache_deletes'][] = [ $key, $group ];
	unset( $GLOBALS['profile_foundation_object_cache'][ (string) $group ][ $key ] );
	if ( 'user_meta' === $group ) unset( $GLOBALS['visibility_test_meta_cache'][ (int) $key ] );
	return true;
}
function bp_is_active( $component ) {
	return 'friends' === $component && ! empty( $GLOBALS['visibility_test_friends_active'] );
}
function bp_xprofile_fullname_field_id() {
	return 1;
}
function xprofile_set_field_data( $field_id, $user_id, $value, $required = false ): bool {
	$field_id = (int) $field_id;
	$user_id = (int) $user_id;
	$GLOBALS['profile_foundation_setter_calls'][] = [ $field_id, $user_id, $value, (bool) $required ];
	$GLOBALS['visibility_test_call_log'][] = [ 'value', $field_id, $user_id, $value ];
	// Another request can put an old list back into the shared cache at any moment.
	if ( null !== $GLOBALS['visibility_test_stale_list'] ) $GLOBALS['visibility_test_meta_cache'][ $user_id ] = $GLOBALS['visibility_test_stale_list'];
	if ( in_array( $field_id, $GLOBALS['visibility_test_failing_values'], true ) ) return false;
	$stored_value = is_array( $value ) ? serialize( $value ) : $value;
	$GLOBALS['profile_foundation_values'][ $field_id ][ $user_id ] = $stored_value;
	return true;
}
function xprofile_set_field_visibility_level( $field_id, $user_id, $visibility_level ) {
	$field_id = (int) $field_id;
	$user_id = (int) $user_id;
	$GLOBALS['visibility_test_call_log'][] = [ 'level', $field_id, $user_id, $visibility_level ];
	$behavior = $GLOBALS['visibility_test_level_behavior'][ $field_id ] ?? 'normal';
	if ( 'throw' === $behavior ) throw new RuntimeException( 'Synthetic visibility setter failure.' );
	if ( 'no_write' === $behavior ) return false;
	$current = get_user_meta( $user_id, 'bp_xprofile_visibility_levels', true );
	if ( ! is_array( $current ) ) $current = [];
	unset( $GLOBALS['visibility_test_meta_cache'][ $user_id ] );
	$previous = $current[ $field_id ] ?? null;
	if ( 'wrong' === $behavior ) {
		$current[ $field_id ] = 'adminsonly' === $visibility_level ? 'public' : 'adminsonly';
		$GLOBALS['visibility_test_levels'][ $user_id ] = $current;
		return true;
	}
	$current[ $field_id ] = $visibility_level;
	$GLOBALS['visibility_test_levels'][ $user_id ] = $current;
	return $previous !== $visibility_level;
}
function current_user_can( $capability ): bool {
	$user_id = (int) ( $GLOBALS['profile_foundation_current_user'] ?? 0 );
	return ! empty( $GLOBALS['visibility_test_caps'][ $user_id ][ (string) $capability ] );
}
function iarf_rest_require_approved_user() {
	return true;
}
function iarf_user_is_approved( $user_id ): bool {
	return true;
}
function get_user_by( $field, $value ) {
	if ( 'slug' !== $field ) return false;
	foreach ( $GLOBALS['profile_foundation_user_ids'] as $user ) {
		if ( ( $user->user_nicename ?? '' ) === $value ) return $user;
	}
	return false;
}
function bp_get_profile_field_data( $args ): string {
	return 'Rendered field ' . (int) ( $args['field'] ?? 0 );
}
function xprofile_get_field_data( $field_id, $user_id = 0 ) {
	return '';
}
function bp_get_user_has_avatar( $user_id ): bool {
	return true;
}
function get_avatar_url( $user_id, $args = [] ): string {
	return 'https://example.test/avatar/' . (int) $user_id;
}
function is_user_logged_in(): bool {
	return get_current_user_id() > 0;
}
function sanitize_email( $value ): string {
	return (string) $value;
}
function iarf_get_entity_url_by_name( $name ): string {
	return 'https://example.test/entity/' . rawurlencode( (string) $name );
}

define( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true );
require __DIR__ . '/profile_foundation_contract_test.php';

final class WP_REST_Response {
	private array $headers = [];
	public function __construct( private mixed $data = null, private int $status = 200 ) {}
	public function get_data() { return $this->data; }
	public function set_data( $data ): void { $this->data = $data; }
	public function get_status(): int { return $this->status; }
	public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
	public function get_headers(): array { return $this->headers; }
}
final class WP_REST_Request implements ArrayAccess {
	public function __construct( private string $body, private $id = 2 ) {}
	public function get_param( string $name ) { return 'user_id' === $name ? $this->id : null; }
	public function get_body(): string { return $this->body; }
	public function offsetGet( mixed $offset ): mixed { return 'id' === $offset ? $this->id : null; }
	public function offsetExists( mixed $offset ): bool { return 'id' === $offset; }
	public function offsetSet( mixed $offset, mixed $value ): void { throw new LogicException( 'Unexpected request mutation.' ); }
	public function offsetUnset( mixed $offset ): void { throw new LogicException( 'Unexpected request mutation.' ); }
}
function rest_ensure_response( $value ) {
	return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}
function rest_convert_error_to_response( WP_Error $error ): WP_REST_Response {
	$data = $error->get_error_data();
	return new WP_REST_Response(
		[ 'code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'data' => $data ],
		is_array( $data ) ? (int) ( $data['status'] ?? 500 ) : 500
	);
}

class VisibilityTestWpdb {
	public string $last_error = '';
	public bool $fail = false;
	public string $prefix = 'wp_';
	public string $lock_answer = '1';
	public function prepare( string $query, ...$args ): array { return [ $query, $args ]; }
	/** Notes how many writes had happened when the lock was taken and when it was released. */
	public function get_var( array $prepared ) {
		[ $query, $args ] = $prepared;
		$taken = str_contains( $query, 'GET_LOCK' );
		$GLOBALS['visibility_test_lock_log'][] = [ $taken ? 'take' : 'release', $args[0], count( $GLOBALS['visibility_test_call_log'] ) ];
		return $taken ? $this->lock_answer : '1';
	}
	public function get_results( $query ) {
		$GLOBALS['visibility_test_wpdb_calls']++;
		if ( $this->fail ) {
			$this->last_error = 'Synthetic field list failure';
			return [];
		}
		$this->last_error = '';
		$rows = [];
		foreach ( $GLOBALS['visibility_test_field_settings'] as $field_id => $meta ) {
			foreach ( $meta as $key => $value ) {
				$rows[] = (object) [ 'id' => (string) $field_id, 'type' => $GLOBALS['visibility_test_field_types'][ $field_id ] ?? 'textbox', 'meta_key' => $key, 'meta_value' => $value ];
			}
		}
		return $rows;
	}
}
$GLOBALS['visibility_test_wpdb'] = new VisibilityTestWpdb();
$GLOBALS['wpdb'] = $GLOBALS['visibility_test_wpdb'];

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-value-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/api/class-profile-value-controller.php';

final class VisibilityProjectionStub {
	public array $roles = [];
	public bool $available = true;
	public function project_visible_groups( array $groups, int $owner_id, string $context ) {
		if ( ! $this->available ) return new WP_Error( 'profile_projection_unavailable', '', [ 'status' => 503 ] );
		foreach ( $groups as &$group ) {
			foreach ( $group['fields'] as &$field ) {
				$id = (int) $field['id'];
				$field['field_key'] = 'test.field.' . $id;
				$field['semantic_role'] = $this->roles[ $id ] ?? null;
				$field['value_kind'] = null;
				if ( 'public' !== $context ) $field['editable'] = true;
			}
			unset( $field );
		}
		unset( $group );
		return [
			'groups' => $groups,
			'catalogue_revision' => 'visibility-revision',
			'native_signature' => 'visibility-signature',
			'semantics_managed' => true,
		];
	}
}
final class VisibilityTestReadField {
	public object $data;
	public function __construct(
		public int $id,
		public string $name,
		public string $description = '',
		public string $type = 'textbox',
		public bool $is_required = false,
		mixed $raw = ''
	) {
		$this->data = (object) [ 'value' => $raw ];
	}
	public function get_children(): array { return []; }
}
if ( ! class_exists( 'IARF_Profile_Manager_Module' ) ) {
	final class IARF_Profile_Manager_Module {
		public function __construct( private VisibilityProjectionStub $projection ) {}
		public function projections(): VisibilityProjectionStub { return $this->projection; }
	}
}
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-member-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/security/class-access-context.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/security/class-resource-reference.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/security/class-projection-registry.php';

IARF_Profile_Visibility::register_hooks();

function visibility_test_assert( bool $condition, string $message ): void {
	static $assertions = 0;
	$assertions++;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test failure only.
	}
	$GLOBALS['visibility_test_assertions'] = $assertions;
}

function visibility_test_settings(): array {
	return [
		1  => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
		3  => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
		4  => [ 'default_visibility' => 'loggedin', 'allow_custom_visibility' => 'allowed' ],
		5  => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
		6  => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
		7  => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'disabled' ],
	];
}

function visibility_test_reset_env(): void {
	$GLOBALS['visibility_test_levels'] = [];
	$GLOBALS['visibility_test_unreadable'] = [];
	$GLOBALS['visibility_test_meta_cache'] = [];
	$GLOBALS['visibility_test_meta_prime_calls'] = 0;
	$GLOBALS['visibility_test_meta_reads'] = 0;
	$GLOBALS['visibility_test_call_log'] = [];
	$GLOBALS['visibility_test_level_behavior'] = [];
	$GLOBALS['visibility_test_failing_values'] = [];
	$GLOBALS['visibility_test_stale_list'] = null;
	$GLOBALS['visibility_test_lock_log'] = [];
	$GLOBALS['visibility_test_wpdb']->lock_answer = '1';
	$GLOBALS['visibility_test_filters'] = [];
	$GLOBALS['visibility_test_caps'] = [ 2 => [], 9 => [ 'manage_options' => true ] ];
	$GLOBALS['visibility_test_friends_active'] = true;
	$GLOBALS['visibility_test_field_settings'] = visibility_test_settings();
	$GLOBALS['visibility_test_field_types'] = [ 6 => 'wp-biography' ];
	$GLOBALS['visibility_test_wpdb_calls'] = 0;
	$GLOBALS['visibility_test_cache_deletes'] = [];
	$GLOBALS['visibility_test_wpdb']->fail = false;
	$GLOBALS['visibility_test_wpdb']->last_error = '';
	$GLOBALS['wpdb'] = $GLOBALS['visibility_test_wpdb'];
	do_action( 'xprofile_fields_saved_field' );
}

function visibility_test_save_fixture( array $levels = [], array $overrides = [] ): array {
	visibility_test_reset_env();
	profile_foundation_setup_native();
	$GLOBALS['profile_foundation_fields'][1]->default_visibility = 'public';
	$GLOBALS['profile_foundation_fields'][1]->custom_visibility = 'disabled';
	$GLOBALS['profile_foundation_fields'][3]->default_visibility = 'public';
	$GLOBALS['profile_foundation_fields'][3]->custom_visibility = 'disabled';
	$GLOBALS['profile_foundation_fields'][4]->default_visibility = 'loggedin';
	$GLOBALS['profile_foundation_fields'][4]->custom_visibility = 'allowed';
	$GLOBALS['profile_foundation_fields'][5]->default_visibility = 'public';
	$GLOBALS['profile_foundation_fields'][5]->custom_visibility = 'allowed';
	$GLOBALS['profile_foundation_fields'][6]->default_visibility = 'public';
	$GLOBALS['profile_foundation_fields'][6]->custom_visibility = 'allowed';
	$GLOBALS['profile_foundation_fields'][7]->default_visibility = 'adminsonly';
	$GLOBALS['profile_foundation_fields'][7]->custom_visibility = 'disabled';
	$GLOBALS['visibility_test_levels'][2] = $levels;
	$GLOBALS['visibility_test_levels'][3] = $levels;

	$bindings = [
		'profile.name'      => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ],
		'profile.bio'       => [ 'provider' => 'buddypress', 'field_id' => 6, 'semantic_role' => 'bio' ],
		'profile.country'   => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'country' ],
		'profile.interests' => [ 'provider' => 'buddypress', 'field_id' => 4, 'semantic_role' => 'interests' ],
		'profile.count'     => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => 'count' ],
		'profile.notes'     => [ 'provider' => 'buddypress', 'field_id' => 7, 'semantic_role' => 'notes' ],
	];
	$policies = [];
	foreach ( array_keys( $bindings ) as $field_key ) {
		$policies[ $field_key ] = profile_foundation_policy( $overrides[ $field_key ] ?? [] );
	}
	$database = new ProfileFoundationDatabase();
	$GLOBALS['profile_foundation_native_database'] = $database;
	$database->set_raw( json_encode( profile_foundation_config( $bindings, $policies ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	$adapter = new IARF_BuddyPress_Field_Adapter( $database );
	$store = new IARF_Profile_Configuration_Store( $database );
	$catalogue = new IARF_Profile_Field_Catalogue( $store, $adapter );
	$validator = new IARF_Profile_Value_Validator( $adapter );
	$service = new IARF_Profile_Value_Service( $catalogue, $adapter, $validator );
	$GLOBALS['profile_foundation_current_user'] = 2;
	return compact( 'database', 'adapter', 'store', 'catalogue', 'validator', 'service' );
}

function visibility_test_owner_saves_and_order(): void {
	$fixture = visibility_test_save_fixture( [ 5 => 'loggedin', 4 => 'friends', 6 => 'public' ] );
	$service = $fixture['service'];

	// A stricter level is written before its value.
	$result = $service->update_values( 2, [ 'profile.count' => '42' ], null, null, [ 'profile.count' => 'adminsonly' ] );
	visibility_test_assert( is_array( $result ) && true === $result['success'] && 'saved' === $result['status'], 'Owner save with visibility should succeed.' );
	visibility_test_assert( [ 'profile.count' ] === $result['persisted'] && [ 'profile.count' ] === $result['visibility']['persisted'] && [] === $result['visibility']['failed'], 'Owner save should report value and visibility persistence.' );
	visibility_test_assert(
		[ [ 'level', 5, 2, 'adminsonly' ], [ 'value', 5, 2, '42' ] ] === $GLOBALS['visibility_test_call_log'],
		'A stricter level should be written before its field value.'
	);
	visibility_test_assert( 'adminsonly' === $GLOBALS['visibility_test_levels'][2][5] && '42' === $GLOBALS['profile_foundation_values'][5][2], 'The saved level and value should both be stored.' );
	visibility_test_assert( 'friends' === $GLOBALS['visibility_test_levels'][2][4] && 'public' === $GLOBALS['visibility_test_levels'][2][6], 'Other stored field levels should survive.' );

	// A looser level is written after its value.
	$fixture = visibility_test_save_fixture( [ 5 => 'adminsonly', 4 => 'friends' ] );
	$result = $fixture['service']->update_values( 2, [ 'profile.count' => '42' ], null, null, [ 'profile.count' => 'loggedin' ] );
	visibility_test_assert( is_array( $result ) && true === $result['success'] && [ 'profile.count' ] === $result['visibility']['persisted'], 'Looser level save should succeed.' );
	visibility_test_assert(
		[ [ 'value', 5, 2, '42' ], [ 'level', 5, 2, 'loggedin' ] ] === $GLOBALS['visibility_test_call_log'],
		'A looser level should be written after its field value.'
	);

	// An unchanged level still counts as saved even when BuddyPress returns false.
	$fixture = visibility_test_save_fixture( [ 5 => 'loggedin' ] );
	$result = $fixture['service']->update_values( 2, [], null, null, [ 'profile.count' => 'loggedin' ] );
	visibility_test_assert( is_array( $result ) && true === $result['success'] && [ 'profile.count' ] === $result['visibility']['persisted'], 'An unchanged level should count as saved.' );
	visibility_test_assert( [ [ 'level', 5, 2, 'loggedin' ] ] === $GLOBALS['visibility_test_call_log'], 'An unchanged level should still be written and read back.' );

	// Numeric keys resolve through the same code and report the stable key.
	$fixture = visibility_test_save_fixture( [ 5 => 'adminsonly', 4 => 'friends' ] );
	$result = $fixture['service']->update_values( 2, [], null, null, [ 5 => 'loggedin' ] );
	visibility_test_assert( is_array( $result ) && [ 'profile.count' ] === $result['visibility']['persisted'], 'A numeric visibility key should resolve to its stable field key.' );
	visibility_test_assert( 'friends' === $GLOBALS['visibility_test_levels'][2][4] && 'loggedin' === $GLOBALS['visibility_test_levels'][2][5], 'Saving one numeric key should preserve the rest of the stored list.' );

	// No visibility means the old response shape and keys, unchanged.
	$fixture = visibility_test_save_fixture();
	$result = $fixture['service']->update_values( 2, [ 'profile.count' => '42' ] );
	visibility_test_assert(
		is_array( $result ) && ! array_key_exists( 'visibility', $result )
			&& [ 'success', 'status', 'persisted', 'failed', 'pending', 'skipped', 'recoverable', 'updated', 'errors' ] === array_keys( $result )
			&& true === $result['success'] && [ 'profile.count' ] === $result['persisted'],
		'A request without visibility should keep the previous response unchanged.'
	);
}

function visibility_test_refusals_and_owner_only(): void {
	$fixture = visibility_test_save_fixture( [ 4 => 'friends', 5 => 'adminsonly' ], [ 'profile.interests' => [ 'archived' => true ] ] );
	$service = $fixture['service'];
	$refusals = [
		'unknown field' => [ [ 'profile.missing' => 'public' ], 'profile.missing' ],
		'disabled setting' => [ [ 'profile.country' => 'public' ], 'profile.country' ],
		'name field' => [ [ 'profile.name' => 'public' ], 'profile.name' ],
		'level outside choices' => [ [ 'profile.count' => 'public' ], 'profile.count' ],
		'invalid level value' => [ [ 'profile.count' => 'secret' ], 'profile.count' ],
		'archived field' => [ [ 'profile.interests' => 'loggedin' ], 'profile.interests' ],
	];
	foreach ( $refusals as $label => [ $visibility, $offending_key ] ) {
		$GLOBALS['visibility_test_call_log'] = [];
		$error = $service->update_values( 2, [ 'profile.count' => '42' ], null, null, $visibility );
		visibility_test_assert( is_wp_error( $error ) && 'profile_values_invalid' === $error->get_error_code(), "{$label} should be refused." );
		$data = $error->get_error_data();
		visibility_test_assert( 400 === ( $data['status'] ?? null ) && isset( $data['errors'][ $offending_key ] ), "{$label} should name the offending field key." );
		visibility_test_assert( is_string( $data['codes'][ $offending_key ] ?? null ), "{$label} should carry a code beside the offending field key." );
		visibility_test_assert( [] === $GLOBALS['visibility_test_call_log'], "{$label} must write nothing." );
		visibility_test_assert( 'friends' === $GLOBALS['visibility_test_levels'][2][4] && 'adminsonly' === $GLOBALS['visibility_test_levels'][2][5], "{$label} must keep stored levels intact." );
	}

	$GLOBALS['profile_foundation_current_user'] = 4;
	$GLOBALS['visibility_test_caps'][4] = [];
	$error = $service->update_values( 2, [], null, null, [ 'profile.count' => 'loggedin' ] );
	visibility_test_assert(
		is_wp_error( $error ) && 'profile_visibility_owner_only' === $error->get_error_code() && 403 === ( $error->get_error_data()['status'] ?? null ),
		'An ordinary non-owner must also be refused with profile_visibility_owner_only.'
	);

	$GLOBALS['profile_foundation_current_user'] = 9;
	$GLOBALS['visibility_test_caps'][9] = [ 'manage_options' => true ];
	$GLOBALS['visibility_test_call_log'] = [];
	$error = $service->update_values( 2, [ 'profile.count' => '42' ], null, null, [ 'profile.count' => 'loggedin' ] );
	visibility_test_assert(
		is_wp_error( $error ) && 'profile_visibility_owner_only' === $error->get_error_code() && 403 === ( $error->get_error_data()['status'] ?? null ),
		'An administrator must be refused when sending visibility for another member.'
	);
	visibility_test_assert( [] === $GLOBALS['visibility_test_call_log'], 'A refused administrator must write nothing.' );
	visibility_test_assert( 'adminsonly' === $GLOBALS['visibility_test_levels'][2][5], 'A refused administrator must keep stored levels intact.' );
}

function visibility_test_failures_and_unreadable(): void {
	// A failed stricter level blocks the value write.
	$fixture = visibility_test_save_fixture( [ 5 => 'loggedin' ] );
	$GLOBALS['visibility_test_level_behavior'][5] = 'no_write';
	$result = $fixture['service']->update_values( 2, [ 'profile.count' => '42' ], null, null, [ 'profile.count' => 'adminsonly' ] );
	visibility_test_assert( is_array( $result ) && false === $result['success'] && 'partial_failure' === $result['status'], 'A failed stricter level must not report success.' );
	visibility_test_assert( [ 'profile.count' ] === $result['visibility']['failed'] && [] === $result['visibility']['persisted'], 'A failed level should be reported in visibility.failed.' );
	visibility_test_assert( [ [ 'level', 5, 2, 'adminsonly' ] ] === $GLOBALS['visibility_test_call_log'], 'A failed stricter level must stop the field value write.' );
	visibility_test_assert( 'loggedin' === $GLOBALS['visibility_test_levels'][2][5], 'A failed level write must leave the stored level intact.' );

	// The readback, not the setter result, decides success.
	$fixture = visibility_test_save_fixture( [ 5 => 'adminsonly' ] );
	$GLOBALS['visibility_test_level_behavior'][5] = 'wrong';
	$result = $fixture['service']->update_values( 2, [], null, null, [ 'profile.count' => 'loggedin' ] );
	visibility_test_assert( is_array( $result ) && false === $result['success'] && [ 'profile.count' ] === $result['visibility']['failed'], 'A mismatched readback must fail the level save.' );

	// Unreadable stored levels refuse with the existing 503 and write nothing.
	$fixture = visibility_test_save_fixture( [ 5 => 'adminsonly', 4 => 'friends' ] );
	$GLOBALS['visibility_test_unreadable'][2] = true;
	$error = $fixture['service']->update_values( 2, [ 'profile.count' => '42' ], null, null, [ 'profile.count' => 'loggedin' ] );
	visibility_test_assert(
		is_wp_error( $error ) && 'profile_values_unavailable' === $error->get_error_code() && 503 === ( $error->get_error_data()['status'] ?? null ),
		'Unreadable stored levels must use the existing 503 error.'
	);
	visibility_test_assert( [] === $GLOBALS['visibility_test_call_log'], 'Unreadable stored levels must write nothing.' );
	visibility_test_assert( 'adminsonly' === $GLOBALS['visibility_test_levels'][2][5] && 'friends' === $GLOBALS['visibility_test_levels'][2][4], 'Unreadable stored levels must stay intact.' );

	// Unreadable field settings also fail closed before any write.
	$fixture = visibility_test_save_fixture( [ 5 => 'adminsonly' ] );
	do_action( 'xprofile_fields_saved_field' );
	$GLOBALS['visibility_test_wpdb']->fail = true;
	$error = $fixture['service']->update_values( 2, [ 'profile.count' => '42' ], null, null, [ 'profile.count' => 'loggedin' ] );
	visibility_test_assert(
		is_wp_error( $error ) && 'profile_values_unavailable' === $error->get_error_code() && 503 === ( $error->get_error_data()['status'] ?? null ),
		'Unreadable field settings must fail closed with 503.'
	);
	visibility_test_assert( [] === $GLOBALS['visibility_test_call_log'] && 'adminsonly' === $GLOBALS['visibility_test_levels'][2][5], 'Unreadable field settings must write nothing.' );
	$GLOBALS['visibility_test_wpdb']->fail = false;
	do_action( 'xprofile_fields_saved_field' );
}

/** @return string[] Such as "level 5" and "value 4", in the order they were written. */
function visibility_test_written(): array {
	return array_map( static fn( array $call ): string => $call[0] . ' ' . $call[1], $GLOBALS['visibility_test_call_log'] );
}

function visibility_test_several_fields_and_overlapping_saves(): void {
	$values = [ 'profile.count' => '42', 'profile.interests' => [ 'reading' ] ];
	$levels = [ 'profile.interests' => 'loggedin', 'profile.count' => 'adminsonly', 'profile.bio' => 'friends' ];

	// Whatever the order of the request: stricter levels, values, looser levels.
	$fixture = visibility_test_save_fixture( [ 4 => 'adminsonly', 5 => 'loggedin', 6 => 'public' ] );
	$result = $fixture['service']->update_values( 2, $values, null, null, $levels );
	visibility_test_assert( true === $result['success'] && [] === $result['visibility']['pending'] && [] === $result['pending'], 'Several fields should save together.' );
	visibility_test_assert( [ 'level 5', 'level 6', 'value 5', 'value 4', 'level 4' ] === visibility_test_written(), 'Every stricter level comes before any value, every looser one after them all.' );
	visibility_test_assert( [ 4 => 'loggedin', 5 => 'adminsonly', 6 => 'friends' ] === $GLOBALS['visibility_test_levels'][2], 'All three levels should be stored.' );
	$locks = $GLOBALS['visibility_test_lock_log'];
	visibility_test_assert( [ 'take', 'release' ] === array_column( $locks, 0 ) && [ 0, 5 ] === array_column( $locks, 2 ) && $locks[0][1] === $locks[1][1] && strlen( $locks[0][1] ) <= 64, 'One lock should cover the whole save.' );

	// Nothing that was not attempted goes unreported.
	$fixture = visibility_test_save_fixture( [ 4 => 'adminsonly', 5 => 'loggedin', 6 => 'public' ] );
	$GLOBALS['visibility_test_level_behavior'][5] = 'no_write';
	$result = $fixture['service']->update_values( 2, $values, null, null, $levels );
	visibility_test_assert( [ 'level 5' ] === visibility_test_written(), 'A level that fails stops everything after it.' );
	visibility_test_assert( [ 'persisted' => [], 'failed' => [ 'profile.count' ], 'pending' => [ 'profile.bio', 'profile.interests' ] ] === $result['visibility'], 'Levels that were not attempted should be reported as pending.' );
	visibility_test_assert( false === $result['success'] && true === $result['recoverable'] && [] === $result['failed'] && [ 'profile.count', 'profile.interests' ] === $result['pending'] && [ 5, 4 ] === $result['errors'], 'Values that were not attempted should be reported as pending.' );
	visibility_test_assert( 'release' === end( $GLOBALS['visibility_test_lock_log'] )[0], 'A failed save should release the lock.' );

	// A value that fails never leaves the old one more open than before.
	$fixture = visibility_test_save_fixture( [ 4 => 'adminsonly', 5 => 'adminsonly', 6 => 'public' ] );
	$GLOBALS['visibility_test_failing_values'] = [ 5 ];
	$result = $fixture['service']->update_values( 2, $values, null, null, [ 'profile.count' => 'loggedin', 'profile.bio' => 'friends', 'profile.interests' => 'loggedin' ] );
	visibility_test_assert( [ 'level 6', 'value 5' ] === visibility_test_written() && [ 4 => 'adminsonly', 5 => 'adminsonly', 6 => 'friends' ] === $GLOBALS['visibility_test_levels'][2], 'A failed value should keep looser levels from being written.' );
	visibility_test_assert( [ 'persisted' => [ 'profile.bio' ], 'failed' => [], 'pending' => [ 'profile.count', 'profile.interests' ] ] === $result['visibility'] && [ 'profile.count' ] === $result['failed'], 'The looser levels should be reported as pending.' );

	// "Everyone" reads as "all members" for most fields, but is still the looser of the two.
	$fixture = visibility_test_save_fixture( [ 5 => 'public' ] );
	$fixture['service']->update_values( 2, [ 'profile.count' => '42' ], null, null, [ 'profile.count' => 'loggedin' ] );
	visibility_test_assert( [ 'level 5', 'value 5' ] === visibility_test_written(), 'Moving from a stored public level to all members should come before the value.' );

	// Another save changed the stored list after this request had read it.
	$fixture = visibility_test_save_fixture( [ 4 => 'adminsonly', 5 => 'loggedin' ] );
	$GLOBALS['visibility_test_meta_cache'][2] = [ 4 => 'loggedin', 5 => 'loggedin' ];
	$fixture['service']->update_values( 2, [], null, null, [ 'profile.count' => 'adminsonly' ] );
	visibility_test_assert( [ 4 => 'adminsonly', 5 => 'adminsonly' ] === $GLOBALS['visibility_test_levels'][2], 'A list remembered from before must not undo what another save stored.' );

	$fixture = visibility_test_save_fixture( [ 4 => 'loggedin', 5 => 'adminsonly' ] );
	$GLOBALS['visibility_test_stale_list'] = $GLOBALS['visibility_test_levels'][2];
	$fixture['service']->update_values( 2, [ 'profile.count' => '42' ], null, null, [ 'profile.count' => 'loggedin', 'profile.interests' => 'adminsonly' ] );
	visibility_test_assert( [ 4 => 'adminsonly', 5 => 'loggedin' ] === $GLOBALS['visibility_test_levels'][2], 'An old list that returns half-way must not undo the levels stored before it.' );

	// Which way a level moves is judged by what is stored, not by what was remembered.
	$fixture = visibility_test_save_fixture( [ 5 => 'public' ] );
	$GLOBALS['visibility_test_meta_cache'][2] = [ 5 => 'adminsonly' ];
	$fixture['service']->update_values( 2, [ 'profile.count' => '42' ], null, null, [ 'profile.count' => 'loggedin' ] );
	visibility_test_assert( [ 'level 5', 'value 5' ] === visibility_test_written(), 'The stored level should decide the order.' );

	// While another save holds the lock, nothing is written.
	$fixture = visibility_test_save_fixture( [ 5 => 'loggedin' ] );
	$GLOBALS['visibility_test_wpdb']->lock_answer = '0';
	$error = $fixture['service']->update_values( 2, $values, null, null, [ 'profile.count' => 'adminsonly' ] );
	visibility_test_assert( is_wp_error( $error ) && 503 === $error->get_error_data()['status'] && [] === visibility_test_written() && 1 === count( $GLOBALS['visibility_test_lock_log'] ), 'Without the lock the save should be refused whole.' );

	// Saving values alone takes no lock.
	$fixture = visibility_test_save_fixture();
	$fixture['service']->update_values( 2, [ 'profile.count' => '42' ] );
	visibility_test_assert( [] === $GLOBALS['visibility_test_lock_log'], 'A save without levels should not take the lock.' );
}

/** BuddyPress's own profile routes, whose answers pass through the rule's filter. */
function visibility_test_native_routes(): void {
	visibility_test_reading_fixture();
	$field = [ 'id' => 5, 'name' => 'Count', 'visibility_level' => 'loggedin' ];
	foreach ( [ 2 => true, 9 => true, 3 => false, 4 => false, 0 => false ] as $viewer_id => $told ) {
		$GLOBALS['profile_foundation_current_user'] = $viewer_id;
		$request = new WP_REST_Request( '', '2' );
		$single = IARF_Profile_Visibility::withhold_levels( new WP_REST_Response( $field ), $request )->get_data();
		$group = IARF_Profile_Visibility::withhold_levels( new WP_REST_Response( [ 'id' => 8, 'fields' => [ $field ] ] ), $request )->get_data();
		visibility_test_assert( $told === isset( $single['visibility_level'] ) && $told === isset( $group['fields'][0]['visibility_level'] ), "Viewer {$viewer_id} should " . ( $told ? '' : 'not ' ) . 'be told the level.' );
		visibility_test_assert( 'Count' === $single['name'] && 'Count' === $group['fields'][0]['name'], 'The rest of the answer should be left alone.' );
	}
}

function visibility_test_controller_boundary(): void {
	$fixture = visibility_test_save_fixture( [ 5 => 'adminsonly' ] );
	$GLOBALS['profile_foundation_current_user'] = 2;
	$controller = new IARF_Profile_Value_Controller( static fn() => $fixture['service'] );
	$request = static fn( string $body, $id = 2 ) => new WP_REST_Request( $body, $id );
	$response = $controller->update_member_profile( $request( '{"fields":{},"visibility":{"profile.count":"loggedin"}}' ) );
	visibility_test_assert( 200 === $response->get_status() && [ 'profile.count' ] === ( $response->get_data()['visibility']['persisted'] ?? null ), 'The controller should accept visibility with empty fields.' );

	$GLOBALS['profile_foundation_current_user'] = 9;
	$GLOBALS['visibility_test_call_log'] = [];
	$response = $controller->update_member_profile( $request( '{"fields":{"profile.count":"42"},"visibility":{"profile.count":"loggedin"}}' ) );
	visibility_test_assert( 403 === $response->get_status() && 'profile_visibility_owner_only' === ( $response->get_data()['code'] ?? null ), 'The controller should refuse a non-owner visibility request with 403.' );
	visibility_test_assert( [] === $GLOBALS['visibility_test_call_log'], 'A controller-refused visibility request must write nothing.' );

	$GLOBALS['profile_foundation_current_user'] = 2;
	foreach ( [ '{"fields":{}}', '{"fields":{},"visibility":[]}', '{"fields":{"profile.count":"42"},"visibility":"public"}' ] as $body ) {
		$response = $controller->update_member_profile( $request( $body ) );
		visibility_test_assert( 400 === $response->get_status() && 'profile_values_invalid' === ( $response->get_data()['code'] ?? null ), 'Malformed visibility envelopes should be refused.' );
	}
	$too_many = [];
	for ( $index = 0; $index < 129; $index++ ) $too_many[ 'profile.count' . $index ] = 'loggedin';
	$response = $controller->update_member_profile( $request( json_encode( [ 'fields' => (object) [], 'visibility' => (object) $too_many ] ) ) );
	visibility_test_assert( 400 === $response->get_status() && 'profile_values_invalid' === ( $response->get_data()['code'] ?? null ), 'More than 128 visibility entries should be refused.' );
}

function visibility_test_reading_fixture( array $levels = [], bool $friends_active = true ): array {
	visibility_test_reset_env();
	$GLOBALS['visibility_test_friends_active'] = $friends_active;
	$GLOBALS['visibility_test_levels'][2] = $levels;
	$GLOBALS['profile_foundation_current_user'] = 0;
	$GLOBALS['profile_foundation_admin_ids'] = [ 9 ];
	$GLOBALS['profile_foundation_hidden'] = [ 2 => [] ];
	$GLOBALS['profile_foundation_user_ids'] = [
		2 => (object) [ 'ID' => 2, 'display_name' => 'Member Two', 'user_nicename' => 'member-two', 'user_email' => 'private@example.test' ],
		3 => (object) [ 'ID' => 3, 'display_name' => 'Member Three', 'user_nicename' => 'member-three', 'user_email' => 'friend@example.test' ],
		4 => (object) [ 'ID' => 4, 'display_name' => 'Member Four', 'user_nicename' => 'member-four', 'user_email' => 'peer@example.test' ],
		9 => (object) [ 'ID' => 9, 'display_name' => 'Administrator', 'user_nicename' => 'administrator', 'user_email' => 'admin@example.test' ],
	];
	$fields = [
		new VisibilityTestReadField( 1, 'Display name', '', 'textbox', true, 'Member Two' ),
		new VisibilityTestReadField( 4, 'Interests', '', 'multiselectbox', false, [ 'reading' ] ),
		new VisibilityTestReadField( 5, 'Count', '', 'number', false, '0' ),
		new VisibilityTestReadField( 6, 'Biography', '', 'wp-biography', false, 'Biography text' ),
		new VisibilityTestReadField( 7, 'Restricted', '', 'textarea', false, 'Restricted text' ),
	];
	$GLOBALS['profile_foundation_groups'] = [ (object) [ 'id' => 8, 'name' => 'Profile', 'fields' => $fields ] ];
	$projection = new VisibilityProjectionStub();
	$projection->roles = [ 1 => 'display_name', 4 => 'interests', 5 => 'count', 6 => 'bio', 7 => 'notes' ];
	$service = new IARF_Member_Service( new IARF_Profile_Manager_Module( $projection ) );
	return compact( 'service', 'projection' );
}

function visibility_test_read_profile( array $fixture, int $viewer_id ): array {
	$GLOBALS['profile_foundation_current_user'] = $viewer_id;
	$response = $fixture['service']->get_full_profile( [ 'slug' => 2 === $viewer_id ? 'me' : 'member-two' ] );
	if ( $response instanceof WP_REST_Response ) $response = $response->get_data();
	return is_array( $response ) ? $response : [];
}

function visibility_test_fields( array $profile ): array {
	$fields = [];
	foreach ( $profile['xprofile_groups'] ?? [] as $group ) {
		foreach ( $group['fields'] ?? [] as $field ) $fields[ (int) $field['id'] ] = $field;
	}
	return $fields;
}

function visibility_test_project( string $projection, array $data, int $viewer_id, array $caps = [], string $state = 'approved' ): array {
	$registry = new IARF_Projection_Registry();
	$actor = new IARF_Access_Context( $viewer_id, $state, $caps );
	$resource = new IARF_Resource_Reference( 'member', 2 );
	$result = $registry->project( $projection, $data, $actor, $resource );
	return is_array( $result ) ? $result : [];
}

function visibility_test_reading_shapes_and_queries(): void {
	$fixture = visibility_test_reading_fixture( [ 4 => 'friends' ], true );
	$profile = visibility_test_read_profile( $fixture, 2 );
	$fields = visibility_test_fields( $profile );
	visibility_test_assert( ! array_key_exists( 'visibility', $fields[1] ), 'The name field must not carry visibility.' );
	visibility_test_assert(
		[ 'level' => 'public', 'can_change' => true, 'choices' => [ 'public', 'loggedin', 'friends', 'adminsonly' ] ] === $fields[6]['visibility'],
		'A public role field should start choices with public and keep its effective public level.'
	);
	visibility_test_assert(
		[ 'level' => 'loggedin', 'can_change' => true, 'choices' => [ 'loggedin', 'friends', 'adminsonly' ] ] === $fields[5]['visibility'],
		'A non-public field should map public to loggedin and omit public from its choices.'
	);
	visibility_test_assert( 'friends' === $fields[4]['visibility']['level'], 'A stored friends level should be reported while friends are active.' );
	visibility_test_assert(
		[ 'level' => 'adminsonly', 'can_change' => false, 'choices' => [] ] === $fields[7]['visibility'],
		'A field that disallows custom visibility should be fixed with no choices.'
	);
	visibility_test_assert( 1 === $GLOBALS['visibility_test_wpdb_calls'] && 1 === $GLOBALS['visibility_test_meta_prime_calls'], 'A whole profile read should look up settings and levels once, not once per field.' );

	// Through the real projection registry: owner and administrator keep it only where valid.
	$owner_projected = visibility_test_project( 'member.viewer', $profile, 2 );
	$owner_fields = visibility_test_fields( $owner_projected );
	visibility_test_assert( $owner_fields[6]['visibility'] === $fields[6]['visibility'] && $owner_fields[5]['visibility'] === $fields[5]['visibility'], 'The owner should receive the visibility metadata through the registry.' );
	$owner_public = visibility_test_project( 'member.public', $profile, 2 );
	foreach ( visibility_test_fields( $owner_public ) as $field ) {
		visibility_test_assert( ! array_key_exists( 'visibility', $field ), 'member.public must not carry visibility.' );
	}

	$admin_profile = visibility_test_read_profile( $fixture, 9 );
	$admin_fields = visibility_test_fields( $admin_profile );
	visibility_test_assert(
		[ 'level' => 'public', 'can_change' => false, 'choices' => [] ] === $admin_fields[6]['visibility']
			&& [ 'level' => 'loggedin', 'can_change' => false, 'choices' => [] ] === $admin_fields[5]['visibility']
			&& false === $admin_fields[4]['visibility']['can_change'],
		'An administrator viewing another member should receive levels with can_change false and no choices.'
	);
	$admin_projected = visibility_test_project( 'member.viewer', $admin_profile, 9, [ 'manage_options' ] );
	visibility_test_assert( false === visibility_test_fields( $admin_projected )[6]['visibility']['can_change'], 'The registry should keep an administrator visibility shape with can_change false.' );
	$admin_public = visibility_test_project( 'member.public', $admin_profile, 9, [ 'manage_options' ] );
	foreach ( visibility_test_fields( $admin_public ) as $field ) {
		visibility_test_assert( ! array_key_exists( 'visibility', $field ), 'member.public must not carry visibility for administrators either.' );
	}

	foreach ( [
		[ 3, 'friend' ],
		[ 4, 'member' ],
		[ 0, 'visitor' ],
	] as [ $viewer_id, $label ] ) {
		$other = visibility_test_read_profile( $fixture, $viewer_id );
		foreach ( visibility_test_fields( $other ) as $field ) {
			visibility_test_assert( ! array_key_exists( 'visibility', $field ), "A {$label} must never receive visibility from the service." );
		}
		$state = $viewer_id > 0 ? 'approved' : 'anonymous';
		$other_projected = visibility_test_project( 'member.viewer', $other, $viewer_id, [], $state );
		foreach ( visibility_test_fields( $other_projected ) as $field ) {
			visibility_test_assert( ! array_key_exists( 'visibility', $field ), "A {$label} must never receive visibility through the registry." );
		}
	}

	// Even a forged valid shape is stripped for non-owners and in member.public.
	$forged = $profile;
	$forged['xprofile_groups'][0]['fields'][2]['visibility'] = $fields[6]['visibility'];
	foreach ( [
		[ 'member.viewer', 3, [], 'approved' ],
		[ 'member.viewer', 4, [], 'approved' ],
		[ 'member.viewer', 0, [], 'anonymous' ],
		[ 'member.public', 2, [], 'approved' ],
		[ 'member.public', 9, [ 'manage_options' ], 'approved' ],
	] as [ $projection, $viewer_id, $caps, $state ] ) {
		$projected = visibility_test_project( $projection, $forged, $viewer_id, $caps, $state );
		visibility_test_assert( ! array_key_exists( 'visibility', visibility_test_fields( $projected )[5] ), "Forged visibility must be dropped for {$projection} viewer {$viewer_id}." );
	}

	// One lookup per request is independent of the number of fields.
	$fixture_small = visibility_test_reading_fixture( [ 4 => 'friends' ], true );
	$GLOBALS['profile_foundation_groups'][0]->fields = [ new VisibilityTestReadField( 6, 'Biography', '', 'wp-biography', false, 'Biography text' ) ];
	$fixture_small['projection'] = new VisibilityProjectionStub();
	$fixture_small['projection']->roles = [ 6 => 'bio' ];
	$fixture_small['service'] = new IARF_Member_Service( new IARF_Profile_Manager_Module( $fixture_small['projection'] ) );
	$GLOBALS['visibility_test_wpdb_calls'] = 0;
	$GLOBALS['visibility_test_meta_prime_calls'] = 0;
	$GLOBALS['visibility_test_meta_reads'] = 0;
	visibility_test_read_profile( $fixture_small, 2 );
	$small_counts = [ $GLOBALS['visibility_test_wpdb_calls'], $GLOBALS['visibility_test_meta_prime_calls'], $GLOBALS['visibility_test_meta_reads'] ];
	$large_fixture = visibility_test_reading_fixture( [ 4 => 'friends' ], true );
	$GLOBALS['visibility_test_wpdb_calls'] = 0;
	$GLOBALS['visibility_test_meta_prime_calls'] = 0;
	$GLOBALS['visibility_test_meta_reads'] = 0;
	visibility_test_read_profile( $large_fixture, 2 );
	$large_counts = [ $GLOBALS['visibility_test_wpdb_calls'], $GLOBALS['visibility_test_meta_prime_calls'], $GLOBALS['visibility_test_meta_reads'] ];
	visibility_test_assert( $small_counts === $large_counts && [ 1, 1, 1 ] === $large_counts, 'One-field and five-field profile reads must use one settings lookup and one level lookup.' );
}

function visibility_test_friends_inactive_and_public_roles(): void {
	$fixture = visibility_test_reading_fixture( [ 4 => 'friends' ], false );
	$profile = visibility_test_read_profile( $fixture, 2 );
	$fields = visibility_test_fields( $profile );
	visibility_test_assert( 'adminsonly' === $fields[4]['visibility']['level'], 'A stored friends level must become adminsonly while friends are inactive.' );
	visibility_test_assert( [ 'level' => 'public', 'can_change' => true, 'choices' => [ 'public', 'loggedin', 'adminsonly' ] ] === $fields[6]['visibility'], 'Friends should be absent from public-role choices while inactive.' );
	visibility_test_assert( [ 'loggedin', 'adminsonly' ] === $fields[5]['visibility']['choices'], 'Friends should be absent from non-public choices while inactive.' );

	$GLOBALS['visibility_test_filters']['profile_public_roles'] = [ static fn( $roles ) => [ 'count' ] ];
	$filtered = visibility_test_read_profile( $fixture, 2 );
	$filtered_fields = visibility_test_fields( $filtered );
	visibility_test_assert(
		[ 'level' => 'public', 'can_change' => true, 'choices' => [ 'public', 'loggedin', 'adminsonly' ] ] === $filtered_fields[5]['visibility'],
		'A field whose role the filter makes public should gain the public choice.'
	);
	visibility_test_assert(
		[ 'level' => 'loggedin', 'can_change' => true, 'choices' => [ 'loggedin', 'adminsonly' ] ] === $filtered_fields[6]['visibility'],
		'A field whose role is not public should lose the public choice.'
	);

	// Without the catalogue no field has a role, and a retired field cannot be told from a current one.
	$unavailable = visibility_test_reading_fixture( [ 6 => 'public' ] );
	$unavailable['projection']->available = false;
	$fields = visibility_test_fields( visibility_test_read_profile( $unavailable, 2 ) );
	visibility_test_assert( [] === $fields, 'An unavailable catalogue must show a member no field.' );

	// Unreadable levels or settings omit visibility from every field.
	$GLOBALS['visibility_test_filters'] = [];
	$unreadable = visibility_test_reading_fixture( [ 4 => 'friends' ], true );
	$GLOBALS['visibility_test_unreadable'][2] = true;
	$profile = visibility_test_read_profile( $unreadable, 2 );
	foreach ( visibility_test_fields( $profile ) as $field ) {
		visibility_test_assert( ! array_key_exists( 'visibility', $field ), 'Unreadable levels must omit visibility altogether.' );
	}
	$failed = visibility_test_reading_fixture( [ 4 => 'friends' ], true );
	do_action( 'xprofile_fields_saved_field' );
	$GLOBALS['visibility_test_wpdb']->fail = true;
	$profile = visibility_test_read_profile( $failed, 2 );
	foreach ( visibility_test_fields( $profile ) as $field ) {
		visibility_test_assert( ! array_key_exists( 'visibility', $field ), 'Unreadable settings must omit visibility altogether.' );
	}
	$GLOBALS['visibility_test_wpdb']->fail = false;
	do_action( 'xprofile_fields_saved_field' );

	// Malformed visibility from a payload is dropped by the registry.
	$fixture = visibility_test_reading_fixture( [ 4 => 'friends' ], true );
	$profile = visibility_test_read_profile( $fixture, 2 );
	$malformed = [
		'string' => 'adminsonly',
		'extra key' => [ 'level' => 'loggedin', 'can_change' => true, 'choices' => [ 'loggedin', 'adminsonly' ], 'extra' => true ],
		'missing key' => [ 'level' => 'loggedin', 'can_change' => true ],
		'wrong type' => [ 'level' => 'loggedin', 'can_change' => 'yes', 'choices' => [ 'loggedin', 'adminsonly' ] ],
		'unknown level' => [ 'level' => 'secret', 'can_change' => true, 'choices' => [ 'loggedin', 'adminsonly' ] ],
		'non-list choices' => [ 'level' => 'loggedin', 'can_change' => true, 'choices' => [ 'a' => 'loggedin' ] ],
		'choice not allowed' => [ 'level' => 'loggedin', 'can_change' => true, 'choices' => [ 'loggedin', 'secret' ] ],
		'choices not ordered' => [ 'level' => 'loggedin', 'can_change' => true, 'choices' => [ 'adminsonly', 'loggedin' ] ],
		'fixed with choices' => [ 'level' => 'adminsonly', 'can_change' => false, 'choices' => [ 'adminsonly' ] ],
		'level not offered' => [ 'level' => 'friends', 'can_change' => true, 'choices' => [ 'loggedin', 'adminsonly' ] ],
	];
	foreach ( $malformed as $label => $value ) {
		$payload = $profile;
		$payload['xprofile_groups'][0]['fields'][2]['visibility'] = $value;
		$projected = visibility_test_project( 'member.viewer', $payload, 2 );
		visibility_test_assert( ! array_key_exists( 'visibility', visibility_test_fields( $projected )[5] ), "Malformed visibility ({$label}) must be dropped by the registry." );
	}
}

try {
	visibility_test_owner_saves_and_order();
	visibility_test_refusals_and_owner_only();
	visibility_test_failures_and_unreadable();
	visibility_test_several_fields_and_overlapping_saves();
	visibility_test_native_routes();
	visibility_test_controller_boundary();
	visibility_test_reading_shapes_and_queries();
	visibility_test_friends_inactive_and_public_roles();
	echo 'profile visibility save test passed (' . ( $GLOBALS['visibility_test_assertions'] ?? 0 ) . " assertions)\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI diagnostic only.
} catch ( Throwable $error ) {
	fwrite( STDERR, 'profile visibility save test failed: ' . $error->getMessage() . "\n" ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI diagnostic only.
	exit( 1 );
}
