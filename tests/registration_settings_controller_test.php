<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

final class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}

final class Registration_Settings_Request {
	public function __construct( private array $json ) {}
	public function get_json_params(): array { return $this->json; }
}

$GLOBALS['registration_settings_routes'] = [];
$GLOBALS['registration_settings_user_id'] = 7;
$GLOBALS['registration_settings_admin'] = true;
$GLOBALS['registration_settings_fields'] = [];
$GLOBALS['registration_settings_provider_status'] = [
	'configured' => false,
	'start_url' => 'https://example.test/wp-json/iarf/v1/identity/google/start',
	'callback_url' => 'https://example.test/wp-json/iarf/v1/identity/google/callback',
	'client_id' => 'private-client-marker',
	'client_secret' => 'private-secret-marker',
];
$GLOBALS['registration_settings_provider_reads'] = 0;
$GLOBALS['registration_settings_schema_calls'] = 0;
$GLOBALS['registration_settings_schema_calls_at_write'] = [];
$GLOBALS['registration_settings_schema_error'] = null;
$GLOBALS['registration_settings_assertions'] = 0;
$GLOBALS['registration_settings_option_refuses'] = false;

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_current_user_id(): int { return (int) $GLOBALS['registration_settings_user_id']; }
function current_user_can( $capability ): bool { return 'manage_options' === $capability && $GLOBALS['registration_settings_admin']; }
function register_rest_route( $namespace, $route, $definitions ): void { $GLOBALS['registration_settings_routes'][] = [ $namespace, $route, $definitions ]; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function wp_cache_delete( $key, $group ): void { $GLOBALS['wpdb']->cache_deletes[] = [ $key, $group ]; }
function update_option( $name, $value, $autoload = null ): bool {
	global $wpdb;
	if ( $GLOBALS['registration_settings_option_refuses'] ) { return false; }
	$wpdb->rows[ $name ] = $value;
	return true;
}
function get_option( $name, $default = false ) {
	global $wpdb;
	return array_key_exists( $name, $wpdb->rows ) ? $wpdb->rows[ $name ] : $default;
}

$GLOBALS['wpdb'] = new class {
	public string $options = 'wp_options';
	public string $last_error = '';
	public array $rows = [];
	public array $cache_deletes = [];
	public int $selects = 0;
	public int $writes = 0;
	public int $queries = 0;
	public bool $race_next_insert = false;
	public ?string $race_raw = null;
	public bool $fail_readback_after_write = false;
	public bool $readback_failure_used = false;

	public function prepare( $query, ...$args ): array { return [ 'query' => $query, 'args' => $args ]; }
	public function get_row( $statement ) {
		$this->last_error = '';
		$this->selects++;
		if ( $this->fail_readback_after_write && $this->writes > 0 && ! $this->readback_failure_used ) {
			$this->readback_failure_used = true;
			$this->last_error = 'synthetic readback failure';
			return null;
		}
		$name = $statement['args'][0] ?? '';
		return array_key_exists( $name, $this->rows ) ? (object) [ 'option_value' => $this->rows[ $name ] ] : null;
	}
	public function query( $statement ): int|false {
		$this->last_error = '';
		$this->queries++;
		$GLOBALS['registration_settings_schema_calls_at_write'][] = $GLOBALS['registration_settings_schema_calls'];
		$sql = $statement['query'];
		$args = $statement['args'];
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			$name = $args[0];
			if ( $this->race_next_insert ) {
				$this->race_next_insert = false;
				$this->rows[ $name ] = (string) $this->race_raw;
				return 0;
			}
			if ( array_key_exists( $name, $this->rows ) ) { return 0; }
			$this->rows[ $name ] = $args[1];
			$this->writes++;
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			$name = $args[1];
			if ( ! array_key_exists( $name, $this->rows ) || $this->rows[ $name ] !== $args[2] ) { return 0; }
			$this->rows[ $name ] = $args[0];
			$this->writes++;
			return 1;
		}
		$this->last_error = 'unexpected synthetic SQL';
		return false;
	}
};

final class IARF_Google_Identity_Configuration {
	public const OPTION = 'iarf_google_identity_v1';
	public static function defaults(): array { return [ 'schema_version' => 1, 'enabled' => false, 'required_fields' => [], 'apply_to_existing' => false ]; }
	public static function validate_settings( array $settings ): array|WP_Error {
		$keys = array_keys( $settings );
		sort( $keys );
		if ( [ 'apply_to_existing', 'enabled', 'required_fields', 'schema_version' ] !== $keys
			|| 1 !== ( $settings['schema_version'] ?? null )
			|| ! is_bool( $settings['enabled'] ?? null )
			|| ! is_bool( $settings['apply_to_existing'] ?? null )
			|| ! is_array( $settings['required_fields'] ?? null )
			|| ! array_is_list( $settings['required_fields'] )
			|| count( $settings['required_fields'] ) > 128
		) { return new WP_Error( 'google_identity_configuration_invalid', 'Identity configuration is invalid.', [ 'status' => 400 ] ); }
		$seen = [];
		foreach ( $settings['required_fields'] as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/\A[a-z][a-z0-9_.:-]{0,127}\z/D', $key ) || isset( $seen[ $key ] ) ) { return new WP_Error( 'google_identity_configuration_invalid', 'Identity configuration is invalid.', [ 'status' => 400 ] ); }
			$seen[ $key ] = true;
		}
		return $settings;
	}
	public function read(): array|WP_Error { $GLOBALS['registration_settings_provider_reads']++; return $GLOBALS['registration_settings_provider_status']; }
}

final class IARF_Profile_Manager_Module {
	public function catalogue() {
		return new class {
			public function snapshot(): array { return [ 'fields' => $GLOBALS['registration_settings_fields'] ]; }
		};
	}
}

final class IARF_External_Identity_Repository {
	public function install_schema(): true|WP_Error {
		$GLOBALS['registration_settings_schema_calls']++;
		return $GLOBALS['registration_settings_schema_error'] ?? true;
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-presets.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-access-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-revisioned-json-option.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-registration-settings-controller.php';

function registration_settings_assert( bool $condition, string $message ): void {
	$GLOBALS['registration_settings_assertions']++;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}

function registration_settings_error( $value, string $code, int $status ): bool {
	return is_wp_error( $value ) && $code === $value->get_error_code() && $status === ( $value->get_error_data()['status'] ?? null );
}

function registration_settings_request( array $settings, string $revision, array $extra = [] ): Registration_Settings_Request {
	return new Registration_Settings_Request( array_merge( [ 'settings' => $settings, 'revision' => $revision ], $extra ) );
}

function registration_settings_policy( string $mode = 'manual', string $notification = 'review', bool $newsletter = false ): array {
	return [ 'schema_version' => 1, 'approval_mode' => $mode, 'notifications' => $notification, 'newsletter_integration' => $newsletter ];
}

function registration_settings_policy_view( array $policy, bool $confirm_email ): array { return $policy + [ 'confirm_email' => $confirm_email ]; }
function registration_settings_google( bool $enabled, array $fields = [], bool $apply = false ): array {
	return [ 'schema_version' => 1, 'enabled' => $enabled, 'required_fields' => $fields, 'apply_to_existing' => $apply ];
}

function registration_settings_eligible_field( array $changes = [] ): array {
	$field = [
		'kind' => 'single_choice',
		'policy' => [ 'enabled' => true, 'archived' => false, 'edit_contexts' => [ 'registration', 'profile' ] ],
		'member_types' => [],
	];
	foreach ( $changes as $key => $value ) {
		$field[ $key ] = 'policy' === $key && is_array( $value ) ? array_replace( $field['policy'], $value ) : $value;
	}
	return $field;
}

try {
	$controller = new IARF_Registration_Settings_Controller();
	$controller->register_routes();
	registration_settings_assert( 0 === $GLOBALS['wpdb']->queries && 0 === $GLOBALS['registration_settings_schema_calls'], 'Controller construction or route registration performed implicit I/O.' );
	registration_settings_assert( 2 === count( $GLOBALS['registration_settings_routes'] ), 'Exactly two settings route groups must be registered.' );
	foreach ( $GLOBALS['registration_settings_routes'] as [ $namespace, $route, $definitions ] ) {
		registration_settings_assert( 'iarf/v1' === $namespace && in_array( $route, [ '/admin/registration-policy', '/admin/google-identity' ], true ), 'Unexpected settings route registered.' );
		$methods = [];
		foreach ( $definitions as $definition ) {
			$methods[] = $definition['methods'];
			registration_settings_assert( [ $controller, 'authorize' ] === $definition['permission_callback'], 'Settings route does not use administrator permission callback.' );
		}
		sort( $methods );
		registration_settings_assert( [ 'GET', 'PUT' ] === $methods, 'Settings routes must expose only GET and PUT.' );
	}

	$denied_before = $GLOBALS['wpdb']->queries;
	$GLOBALS['registration_settings_admin'] = false;
	registration_settings_assert( registration_settings_error( $controller->read( 'policy' ), 'registration_settings_forbidden', 403 ), 'Unauthorised policy read did not preserve 403.' );
	registration_settings_assert( registration_settings_error( $controller->write( 'google', registration_settings_request( registration_settings_google( false ), str_repeat( 'a', 64 ) ) ), 'registration_settings_forbidden', 403 ), 'Unauthorised identity write did not preserve 403.' );
	registration_settings_assert( $denied_before === $GLOBALS['wpdb']->queries, 'Permission failure touched the settings repository.' );
	$GLOBALS['registration_settings_admin'] = true;
	$GLOBALS['registration_settings_user_id'] = 0;
	registration_settings_assert( registration_settings_error( $controller->read( 'google' ), 'registration_settings_forbidden', 403 ), 'A logged-out caller passed the settings capability check.' );
	$GLOBALS['registration_settings_user_id'] = 7;

	$policy_read = $controller->read( 'policy' );
	registration_settings_assert( is_array( $policy_read ) && registration_settings_policy_view( registration_settings_policy( 'automatic', 'native', false ), false ) === $policy_read['settings'] && 64 === strlen( $policy_read['revision'] ), 'Absent policy option did not return the safe default and CAS revision.' );
	$policy_saved_settings = registration_settings_policy( 'manual', 'review', true );
	$policy_saved = $controller->write( 'policy', registration_settings_request( $policy_saved_settings, $policy_read['revision'] ) );
	registration_settings_assert( is_array( $policy_saved ) && registration_settings_policy_view( $policy_saved_settings, false ) === $policy_saved['settings'] && 64 === strlen( $policy_saved['revision'] ), 'Policy write did not read back the exact saved settings.' );
	$policy_row = $GLOBALS['wpdb']->rows[ IARF_Registration_Policy::OPTION ];
	$policy_queries = $GLOBALS['wpdb']->queries;
	$stale_policy = $controller->write( 'policy', registration_settings_request( registration_settings_policy( 'automatic', 'none', false ), $policy_read['revision'] ) );
	registration_settings_assert( registration_settings_error( $stale_policy, 'registration_settings_conflict', 409 ), 'Stale policy revision did not conflict.' );
	registration_settings_assert( $policy_row === $GLOBALS['wpdb']->rows[ IARF_Registration_Policy::OPTION ] && $policy_queries === $GLOBALS['wpdb']->queries, 'Stale policy write overwrote data or reached SQL mutation.' );
	$extra_policy = $controller->write( 'policy', registration_settings_request( registration_settings_policy(), $policy_saved['revision'], [ 'password' => 'private-test-marker' ] ) );
	registration_settings_assert( registration_settings_error( $extra_policy, 'registration_settings_invalid', 400 ), 'Policy request accepted an unknown top-level field.' );
	registration_settings_assert( $policy_row === $GLOBALS['wpdb']->rows[ IARF_Registration_Policy::OPTION ], 'Malformed policy envelope changed the stored row.' );
	$bad_policy_settings = $controller->write( 'policy', registration_settings_request( registration_settings_policy() + [ 'client_secret' => 'private-test-marker' ], $policy_saved['revision'] ) );
	registration_settings_assert( is_wp_error( $bad_policy_settings ), 'Policy settings accepted an unknown secret field.' );
	registration_settings_assert( $policy_row === $GLOBALS['wpdb']->rows[ IARF_Registration_Policy::OPTION ], 'Unknown policy settings key changed the stored row.' );
	$bad_revision = $controller->write( 'policy', registration_settings_request( registration_settings_policy(), 'not-a-revision' ) );
	registration_settings_assert( registration_settings_error( $bad_revision, 'registration_settings_invalid', 400 ), 'Malformed policy revision was accepted.' );

	// The e-mail address check is a switch beside the policy. It is read with the settings, a save that leaves it out never
	// changes it, and a refused save leaves it as it was.
	$switch = IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION;
	unset( $GLOBALS['wpdb']->rows[ $switch ] );
	$switch_read = $controller->read( 'policy' );
	registration_settings_assert( false === $switch_read['settings']['confirm_email'], 'An existing site without a stored switch did not read the address check as off.' );
	$GLOBALS['wpdb']->rows[ $switch ] = '1';
	$switch_on = $controller->read( 'policy' );
	registration_settings_assert( true === $switch_on['settings']['confirm_email'], 'A stored switch did not read as on.' );
	$without_switch = $controller->write( 'policy', registration_settings_request( registration_settings_policy( 'automatic', 'native', false ), $switch_on['revision'] ) );
	registration_settings_assert( is_array( $without_switch ) && '1' === $GLOBALS['wpdb']->rows[ $switch ], 'A save that left the address check out changed it.' );
	$switch_off = $controller->write( 'policy', registration_settings_request( registration_settings_policy( 'manual', 'review', false ) + [ 'confirm_email' => false ], $without_switch['revision'] ) );
	registration_settings_assert( is_array( $switch_off ) && false === $switch_off['settings']['confirm_email'] && '0' === $GLOBALS['wpdb']->rows[ $switch ], 'Switching the address check off was not stored.' );
	$stored_policy = json_decode( (string) $GLOBALS['wpdb']->rows[ IARF_Registration_Policy::OPTION ], true );
	registration_settings_assert( is_array( $stored_policy ) && ! array_key_exists( 'confirm_email', $stored_policy ), 'The address check was stored inside the policy document.' );
	$not_boolean = $controller->write( 'policy', registration_settings_request( registration_settings_policy() + [ 'confirm_email' => 'yes' ], $switch_off['revision'] ) );
	registration_settings_assert( registration_settings_error( $not_boolean, 'registration_settings_invalid', 400 ) && '0' === $GLOBALS['wpdb']->rows[ $switch ], 'A text value was accepted for the address check.' );
	$stale_switch = $controller->write( 'policy', registration_settings_request( registration_settings_policy() + [ 'confirm_email' => true ], $without_switch['revision'] ) );
	registration_settings_assert( registration_settings_error( $stale_switch, 'registration_settings_conflict', 409 ) && '0' === $GLOBALS['wpdb']->rows[ $switch ], 'A stale save switched the address check on.' );
	$latest = $controller->read( 'policy' );
	$GLOBALS['registration_settings_option_refuses'] = true;
	$refused_switch = $controller->write( 'policy', registration_settings_request( registration_settings_policy() + [ 'confirm_email' => true ], $latest['revision'] ) );
	$GLOBALS['registration_settings_option_refuses'] = false;
	registration_settings_assert( registration_settings_error( $refused_switch, 'registration_settings_unavailable', 503 ) && '0' === $GLOBALS['wpdb']->rows[ $switch ], 'A refused switch write was reported as saved.' );
	$latest = $controller->read( 'policy' );
	$switch_saved = $controller->write( 'policy', registration_settings_request( registration_settings_policy() + [ 'confirm_email' => true ], $latest['revision'] ) );
	registration_settings_assert( is_array( $switch_saved ) && true === $switch_saved['settings']['confirm_email'] && '1' === $GLOBALS['wpdb']->rows[ $switch ], 'Switching the address check on was not stored.' );

	$identity_row = json_encode( registration_settings_google( true, [ 'profile.country' ], true ) );
	$GLOBALS['wpdb']->rows[ IARF_Google_Identity_Configuration::OPTION ] = $identity_row;
	$GLOBALS['registration_settings_provider_status']['configured'] = false;
	$identity_read = $controller->read( 'google' );
	registration_settings_assert( is_array( $identity_read ) && true === $identity_read['settings']['enabled'] && false === $identity_read['provider']['configured'], 'Requested Google enablement was not preserved separately from configured status.' );
	$identity_json = json_encode( $identity_read );
	registration_settings_assert( ! str_contains( $identity_json, 'private-client-marker' ) && ! str_contains( $identity_json, 'private-secret-marker' ) && ! str_contains( $identity_json, 'client_secret' ), 'Identity read exposed credential material.' );
	registration_settings_assert( array_keys( $identity_read['provider'] ) === [ 'configured', 'start_url', 'callback_url' ], 'Identity provider metadata exceeded the public contract.' );
	$identity_queries = $GLOBALS['wpdb']->queries;
	$identity_top_level_secret = $controller->write( 'google', registration_settings_request( registration_settings_google( false ), $identity_read['revision'], [ 'client_secret' => 'private-test-marker' ] ) );
	$identity_nested_secret = $controller->write( 'google', registration_settings_request( registration_settings_google( false ) + [ 'client_secret' => 'private-test-marker' ], $identity_read['revision'] ) );
	registration_settings_assert( registration_settings_error( $identity_top_level_secret, 'registration_settings_invalid', 400 ) && is_wp_error( $identity_nested_secret ), 'Identity settings accepted a credential-shaped extra field.' );
	registration_settings_assert( false === strpos( $identity_nested_secret->get_error_message(), 'private-test-marker' ), 'Identity validation error echoed submitted credential data.' );
	registration_settings_assert( $identity_queries === $GLOBALS['wpdb']->queries && $identity_row === $GLOBALS['wpdb']->rows[ IARF_Google_Identity_Configuration::OPTION ], 'Rejected identity credential fields reached the settings write.' );

	$GLOBALS['wpdb']->rows = [];
	$GLOBALS['wpdb']->queries = 0;
	$GLOBALS['wpdb']->writes = 0;
	$GLOBALS['wpdb']->cache_deletes = [];
	$eligible_kinds = [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ];
	$GLOBALS['registration_settings_fields'] = [];
	foreach ( $eligible_kinds as $kind ) {
		$GLOBALS['registration_settings_fields'][ 'profile.' . $kind ] = registration_settings_eligible_field( [ 'kind' => $kind ] );
	}
	$identity_default = $controller->read( 'google' );
	registration_settings_assert( is_array( $identity_default ) && registration_settings_google( false ) === $identity_default['settings'], 'Missing identity option did not return the safe disabled default.' );
	$disabled_settings = registration_settings_google( false, array_keys( $GLOBALS['registration_settings_fields'] ), true );
	$disabled_saved = $controller->write( 'google', registration_settings_request( $disabled_settings, $identity_default['revision'] ) );
	registration_settings_assert( is_array( $disabled_saved ) && $disabled_settings === $disabled_saved['settings'], 'Disabled identity settings could not save the complete eligible field-kind set.' );
	registration_settings_assert( 0 === $GLOBALS['registration_settings_schema_calls'] && false === $disabled_saved['provider']['configured'], 'Saving disabled requirements created identity schema or implied configuration.' );
	$disabled_row = $GLOBALS['wpdb']->rows[ IARF_Google_Identity_Configuration::OPTION ];
	$enable_denied = $controller->write( 'google', registration_settings_request( registration_settings_google( true, array_keys( $GLOBALS['registration_settings_fields'] ) ), $disabled_saved['revision'] ) );
	registration_settings_assert( registration_settings_error( $enable_denied, 'google_identity_not_configured', 400 ), 'Current unconfigured private client did not block enablement.' );
	registration_settings_assert( 0 === $GLOBALS['registration_settings_schema_calls'] && $disabled_row === $GLOBALS['wpdb']->rows[ IARF_Google_Identity_Configuration::OPTION ], 'Unconfigured enablement created schema or overwrote settings.' );

	$GLOBALS['registration_settings_provider_status']['configured'] = true;
	$GLOBALS['registration_settings_schema_calls'] = 0;
	$GLOBALS['registration_settings_schema_calls_at_write'] = [];
	$ineligible = [
		null,
		[ 'kind' => 'checkbox' ],
		[ 'policy' => [ 'enabled' => false ] ],
		[ 'policy' => [ 'archived' => true ] ],
		[ 'policy' => [ 'edit_contexts' => [ 'registration' ] ] ],
		[ 'member_types' => [ 'student' ] ],
	];
	foreach ( $ineligible as $case => $changes ) {
		$GLOBALS['registration_settings_fields'] = null === $changes ? [] : [ 'profile.required' => registration_settings_eligible_field( $changes ) ];
		$before = $GLOBALS['wpdb']->queries;
		$invalid_field = $controller->write( 'google', registration_settings_request( registration_settings_google( false, [ 'profile.required' ] ), $disabled_saved['revision'] ) );
		registration_settings_assert( registration_settings_error( $invalid_field, 'registration_settings_invalid', 400 ), 'Ineligible Google required profile field case ' . $case . ' was accepted.' );
		registration_settings_assert( $before === $GLOBALS['wpdb']->queries, 'Ineligible profile-field requirement reached the settings write.' );
	}
	$GLOBALS['registration_settings_fields'] = [ 'profile.country' => registration_settings_eligible_field( [ 'member_types' => [ 'null' ] ] ) ];
	$identity_read = $controller->read( 'google' );
	$enabled_settings = registration_settings_google( true, [ 'profile.country' ], false );
	$enabled_saved = $controller->write( 'google', registration_settings_request( $enabled_settings, $identity_read['revision'] ) );
	registration_settings_assert( is_array( $enabled_saved ) && $enabled_settings === $enabled_saved['settings'], 'Configured identity settings with an explicitly eligible default member type did not save.' );
	registration_settings_assert( 1 === $GLOBALS['registration_settings_schema_calls'] && [ 1 ] === $GLOBALS['registration_settings_schema_calls_at_write'], 'Identity schema was not ensured exactly once before enabled settings reached CAS write.' );
	$enabled_row = $GLOBALS['wpdb']->rows[ IARF_Google_Identity_Configuration::OPTION ];
	$enabled_query_count = $GLOBALS['wpdb']->queries;
	$GLOBALS['registration_settings_schema_error'] = new WP_Error( 'identity_schema_unavailable', 'Identity schema is unavailable.', [ 'status' => 503 ] );
	$schema_error = $controller->write( 'google', registration_settings_request( $enabled_settings, $enabled_saved['revision'] ) );
	registration_settings_assert( registration_settings_error( $schema_error, 'identity_schema_unavailable', 503 ), 'Identity schema failure was not preserved.' );
	registration_settings_assert( $enabled_row === $GLOBALS['wpdb']->rows[ IARF_Google_Identity_Configuration::OPTION ] && $enabled_query_count === $GLOBALS['wpdb']->queries, 'Identity schema failure reached settings CAS write.' );
	$GLOBALS['registration_settings_schema_error'] = null;

	$GLOBALS['wpdb']->rows = [];
	$GLOBALS['wpdb']->writes = 0;
	$GLOBALS['wpdb']->queries = 0;
	$GLOBALS['wpdb']->race_next_insert = true;
	$race_read = $controller->read( 'policy' );
	$GLOBALS['wpdb']->race_raw = json_encode( registration_settings_policy( 'automatic', 'none', false ) );
	$race_write = $controller->write( 'policy', registration_settings_request( registration_settings_policy(), $race_read['revision'] ) );
	registration_settings_assert( registration_settings_error( $race_write, 'registration_settings_conflict', 409 ), 'Concurrent insert race did not return the CAS conflict.' );
	registration_settings_assert( $GLOBALS['wpdb']->race_raw === $GLOBALS['wpdb']->rows[ IARF_Registration_Policy::OPTION ] && 0 === $GLOBALS['wpdb']->writes, 'Concurrent option insert was overwritten.' );

	$GLOBALS['wpdb']->rows = [];
	$GLOBALS['wpdb']->writes = 0;
	$GLOBALS['wpdb']->queries = 0;
	$GLOBALS['wpdb']->readback_failure_used = false;
	$GLOBALS['wpdb']->fail_readback_after_write = true;
	$readback_read = $controller->read( 'policy' );
	$readback_settings = registration_settings_policy( 'manual', 'none', true );
	$readback_result = $controller->write( 'policy', registration_settings_request( $readback_settings, $readback_read['revision'] ) );
	registration_settings_assert( registration_settings_error( $readback_result, 'registration_settings_unavailable', 503 ), 'Readback failure was reported as successful settings save.' );
	$reconciled = $controller->read( 'policy' );
	registration_settings_assert( is_array( $reconciled ) && registration_settings_policy_view( $readback_settings, false ) === $reconciled['settings'], 'A readback failure did not leave state available for caller reconciliation.' );

	printf( "Registration settings controller fixtures passed (%d assertions).\n", $GLOBALS['registration_settings_assertions'] );
} catch ( Throwable $error ) {
	fwrite( STDERR, "Registration settings controller test failed: {$error->getMessage()}\n" );
	exit( 1 );
}
