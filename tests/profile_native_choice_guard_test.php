<?php

declare(strict_types=1);

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

/**
 * Synthetic Native-hook contract tests for the managed profile choice guard.
 * BuddyPress 14.5 passes (false, $field_args), where field_args includes the
 * Native field, owner ID, and proposed value.
 * Run with: php tests/profile_native_choice_guard_test.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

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

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

$GLOBALS['profile_guard_hooks'] = [];
$GLOBALS['profile_guard_state'] = [];

function add_filter( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['profile_guard_hooks'][ $hook ][ $priority ][] = [ 'callback' => $callback, 'accepted_args' => $accepted_args ];
	return true;
}

function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	$callbacks = $GLOBALS['profile_guard_hooks'][ $hook ] ?? [];
	ksort( $callbacks, SORT_NUMERIC );
	foreach ( $callbacks as $entries ) {
		foreach ( $entries as $entry ) {
			$call_args = array_slice( array_merge( [ $value ], $args ), 0, $entry['accepted_args'] );
			$value = ( $entry['callback'] )( ...$call_args );
		}
	}
	return $value;
}

final class IARF_Profile_Configuration_Store {
	public function read(): array {
		++$GLOBALS['profile_guard_state']['configuration_reads'];
		return $GLOBALS['profile_guard_state']['store_result'];
	}
}

final class IARF_Profile_Manager_Module {
	public function __construct() {
		++$GLOBALS['profile_guard_state']['module_constructions'];
	}

	public function catalogue(): object {
		return new class {
			public function snapshot(): array|WP_Error {
				++$GLOBALS['profile_guard_state']['catalogue_reads'];
				return $GLOBALS['profile_guard_state']['catalogue_result'];
			}
		};
	}
}

final class IARF_BuddyPress_Field_Adapter {
	public static function with_native_wordpress_setters( callable $operation ): mixed {
		return $operation();
	}

	public function read_value( int $field_id, int $user_id ): mixed {
		$GLOBALS['profile_guard_state']['value_reads'][] = [ $field_id, $user_id ];
		return $GLOBALS['profile_guard_state']['values'][ $field_id ][ $user_id ] ?? '';
	}
}

final class ProfileNativeChoiceGuardField {
	public function __construct( public int $id, public array $children = [] ) {}

	public function get_children(): array {
		return $this->children;
	}
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-native-choice-guard.php';

function profile_guard_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function profile_guard_error( mixed $value, string $code, int $status, string $message ): WP_Error {
	profile_guard_assert( is_wp_error( $value ), $message . ' (expected WP_Error)' );
	profile_guard_assert( $code === $value->get_error_code(), $message . ' (wrong code)' );
	profile_guard_assert( $status === ( $value->get_error_data()['status'] ?? null ), $message . ' (wrong status)' );
	return $value;
}

function profile_guard_source_policy(): array {
	return [
		'choice_source' => [
			'kind' => 'fixed',
			'options' => [ [ 'value' => 'US', 'label' => 'United States' ] ],
		],
	];
}

function profile_guard_state( int $field_id = 10, string $field_key = 'profile.country', ?array $policy = null, ?array $field = null ): void {
	$policy ??= profile_guard_source_policy();
	$field ??= [
		'field_key' => $field_key,
		'source' => [ 'provider' => 'buddypress', 'field_id' => $field_id ],
		'kind' => 'text',
		'policy' => $policy,
		'choices' => [ [ 'id' => 0, 'value' => 'US', 'label' => 'United States', 'order' => 1, 'is_default' => false ] ],
	];
	$GLOBALS['profile_guard_state'] = [
		'configuration_reads' => 0,
		'module_constructions' => 0,
		'catalogue_reads' => 0,
		'value_reads' => [],
		'values' => [ $field_id => [ 1 => 'Legacy country', 2 => 'US' ] ],
		'store_result' => [
			'ok' => true,
			'configuration' => [
				'schema_version' => 2,
				'bindings' => [ $field_key => [ 'provider' => 'buddypress', 'field_id' => $field_id ] ],
				'policies' => [ $field_key => $policy ],
				'registration' => [ 'draft' => null, 'active_revision' => null ],
			],
		],
		'catalogue_result' => [ 'fields' => [ $field_key => $field ] ],
	];
}

function profile_guard_hook( int $field_id, int $user_id, mixed $value, array $children = [] ): mixed {
	return apply_filters(
		'bp_xprofile_set_field_data_pre_save',
		false,
		[ 'field_type_obj' => new stdClass(), 'field' => new ProfileNativeChoiceGuardField( $field_id, $children ), 'user_id' => $user_id, 'value' => $value, 'is_required' => false ]
	);
}

function profile_guard_test_hook_registration_and_rejection(): void {
	profile_guard_state();
	IARF_Profile_Native_Choice_Guard::register_hooks();
	$registered = $GLOBALS['profile_guard_hooks']['bp_xprofile_set_field_data_pre_save'][ PHP_INT_MAX ] ?? [];
	profile_guard_assert( 1 === count( $registered ) && 2 === $registered[0]['accepted_args'], 'Guard must register at PHP_INT_MAX with two Native arguments.' );

	$invalid = profile_guard_hook( 10, 1, 'Atlantis' );
	$error = profile_guard_error( $invalid, 'profile_values_invalid', 400, 'An invalid nonempty choice must be rejected.' );
	profile_guard_assert( [ 'profile.country' ] === array_keys( $error->get_error_data()['errors'] ?? [] ), 'Validation errors must expose only the fixed field key.' );
	profile_guard_assert( 'profile_option_invalid' === ( $error->get_error_data()['codes']['profile.country'] ?? null ), 'An unconfigured choice carries its option code beside the sentence.' );
	profile_guard_assert( [ [ 10, 1 ] ] === $GLOBALS['profile_guard_state']['value_reads'], 'The guard must read the owner supplied by Native.' );

	$valid = profile_guard_hook( 10, 1, 'US' );
	profile_guard_assert( false === $valid, 'A valid new source value must return false so BuddyPress performs its normal save.' );

	$empty = profile_guard_hook( 10, 1, '' );
	profile_guard_assert( false === $empty, 'An optional blank source value must proceed through Native clearing behavior.' );

	$GLOBALS['profile_guard_state']['values'][10][1] = 'Retired country';
	$retained = profile_guard_hook( 10, 1, 'Retired country' );
	profile_guard_assert( false === $retained, 'An unchanged invalid legacy value must remain saveable.' );

	$other_owner = profile_guard_hook( 10, 2, 'Retired country' );
	profile_guard_error( $other_owner, 'profile_values_invalid', 400, 'Another owner must not inherit the first owner’s retained invalid value.' );
	profile_guard_assert( [ [ 10, 1 ], [ 10, 1 ], [ 10, 1 ], [ 10, 1 ], [ 10, 2 ] ] === $GLOBALS['profile_guard_state']['value_reads'], 'Each validation must use the exact Native owner ID.' );
}

function profile_guard_test_unbound_and_preexisting_results(): void {
	profile_guard_state();
	profile_guard_assert( false === profile_guard_hook( 99, 1, 'anything' ), 'Unbound Native fields must use ordinary Native behavior.' );
	profile_guard_assert( 1 === $GLOBALS['profile_guard_state']['configuration_reads'] && 0 === $GLOBALS['profile_guard_state']['module_constructions'] && [] === $GLOBALS['profile_guard_state']['value_reads'], 'An unbound field must not initialize the catalogue or read member values.' );

	$before_reads = $GLOBALS['profile_guard_state']['configuration_reads'];
	$already_saved = true;
	profile_guard_assert( $already_saved === apply_filters( 'bp_xprofile_set_field_data_pre_save', $already_saved, [ 'invalid' => true ] ), 'A prior true short-circuit result must pass through by identity.' );
	$prior_error = new WP_Error( 'prior_native_result', 'Prior result.' );
	profile_guard_assert( $prior_error === apply_filters( 'bp_xprofile_set_field_data_pre_save', $prior_error, [ 'invalid' => true ] ), 'A prior WP_Error short-circuit result must pass through by identity.' );
	profile_guard_assert( $before_reads === $GLOBALS['profile_guard_state']['configuration_reads'], 'Preexisting results must be preserved before any configuration read.' );

	$GLOBALS['profile_guard_state']['store_result'] = [ 'ok' => false, 'configuration' => null ];
	profile_guard_error( profile_guard_hook( 10, 1, 'US' ), 'profile_configuration_unavailable', 503, 'Unavailable configuration must fail closed before a Native write.' );
}

function profile_guard_test_native_choice_canonicalization(): void {
	$policy = [ 'retired_choices' => [ 'Retired' ] ];
	$field = [
		'field_key' => 'profile.native_choice',
		'source' => [ 'provider' => 'buddypress', 'field_id' => 20 ],
		'kind' => 'single_choice',
		'policy' => $policy,
		'choices' => [
			[ 'id' => 1, 'value' => "O'Brien", 'label' => "O'Brien", 'order' => 1, 'is_default' => false ],
			[ 'id' => 2, 'value' => 'Retired', 'label' => 'Retired', 'order' => 2, 'is_default' => false ],
		],
	];
	profile_guard_state( 20, 'profile.native_choice', $policy, $field );
	$GLOBALS['profile_guard_state']['values'][20] = [ 3 => 'Retired' ];
	$raw_quote = "O\\'Brien";
	$children = [ (object) [ 'name' => $raw_quote ], (object) [ 'name' => 'Retired' ] ];
	profile_guard_assert( false === profile_guard_hook( 20, 3, $raw_quote, $children ), 'Native escaped choice text must canonicalize like adapter readback.' );

	$multi_policy = [ 'retired_choices' => [ 'Retired' ] ];
	$multi_field = [
		'field_key' => 'profile.native_multi',
		'source' => [ 'provider' => 'buddypress', 'field_id' => 21 ],
		'kind' => 'multi_choice',
		'policy' => $multi_policy,
		'choices' => [
			[ 'id' => 1, 'value' => "O'Brien", 'label' => "O'Brien", 'order' => 1, 'is_default' => false ],
			[ 'id' => 2, 'value' => 'Current', 'label' => 'Current', 'order' => 2, 'is_default' => false ],
			[ 'id' => 3, 'value' => 'Retired', 'label' => 'Retired', 'order' => 3, 'is_default' => false ],
		],
	];
	profile_guard_state( 21, 'profile.native_multi', $multi_policy, $multi_field );
	$GLOBALS['profile_guard_state']['values'][21] = [ 3 => [ 'Current' ] ];
	profile_guard_assert( false === profile_guard_hook( 21, 3, [ $raw_quote, 'Current' ], [ (object) [ 'name' => $raw_quote ], (object) [ 'name' => 'Current' ], (object) [ 'name' => 'Retired' ] ] ), 'Native escaped multi-choice values must canonicalize in order.' );
}

profile_guard_test_hook_registration_and_rejection();
profile_guard_test_unbound_and_preexisting_results();
profile_guard_test_native_choice_canonicalization();

echo "Profile Native choice guard tests passed.\n";
