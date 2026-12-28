<?php
/** Focused acceptance checks for the shared profile choice helpers. */

define( 'ABSPATH', __DIR__ );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/';
require $plugin . 'choices/class-profile-choice-sources.php';
require $plugin . 'choices/class-profile-choice-policy.php';
require $plugin . 'class-profile-configuration-store.php';

$assertions = 0;
function choice_policy_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "Profile choice policy test failed: {$message}\n" );
		exit( 1 );
	}
}

function choice_policy_document( int $version, array $policy ): array {
	return [
		'schema_version' => $version,
		'bindings' => [ 'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 11, 'semantic_role' => null ] ],
		'policies' => [ 'profile.country' => $policy ],
		'registration' => [ 'draft' => null, 'active_revision' => null ],
	];
}

$base = [
	'enabled' => true,
	'archived' => false,
	'edit_contexts' => [ 'registration', 'profile', 'admin' ],
	'validation' => [ 'format' => 'native' ],
	'retired_choices' => [],
];
$sources = new IARF_Profile_Choice_Sources( [ 'test.states' => [ 'active', 'paused' ] ] );
$policy_helper = new IARF_Profile_Choice_Policy();
$store = new IARF_Profile_Configuration_Store();

$countries = IARF_Profile_Choice_Sources::countries();
choice_policy_assert( 194 === count( $countries ) && 194 === count( array_unique( $countries, SORT_STRING ) ), 'The shared country list contains exactly 194 unique values.' );
choice_policy_assert( hash_equals( '79c04cda898c44d0c80467217944e7fab027a3df76d2b5c658cc4d1ce1d4a500', hash( 'sha256', json_encode( $countries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ), 'The shared country list matches the original ordered country list.' );
choice_policy_assert( IARF_Profile_Choice_Sources::defaults()['core.countries'] === $countries, 'The generic country source resolves to the shared country list.' );
choice_policy_assert( IARF_Profile_Choice_Sources::defaults()['iarf.countries'] === $countries, 'The IARF country alias retains the same values.' );
choice_policy_assert( [ 'value' => 'active', 'label' => 'active' ] === $sources->resolve( 'test.states' )[0], 'Registered sources resolve separate stored values and labels.' );
choice_policy_assert( is_wp_error( $sources->resolve( 'missing.source' ) ), 'An unknown source fails closed.' );
choice_policy_assert( is_wp_error( ( new IARF_Profile_Choice_Sources( [ 'test.bad' => [ 'duplicate', 'duplicate' ] ] ) )->resolve( 'test.bad' ) ), 'Duplicate source values are rejected.' );

choice_policy_assert( [] === $policy_helper->validate( $base, 1 ), 'The unextended policy remains valid as version 1.' );
choice_policy_assert( $policy_helper->normalize( $base, 1 ) === $base, 'Version 1 normalization retains its five-key shape.' );
choice_policy_assert( [] === $store->validate( choice_policy_document( 1, $base ) ), 'An unextended version 1 document remains valid.' );

$fixed_text_policy = array_merge( $base, [
	'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'DE', 'label' => 'Germany' ] ] ],
	'choice_labels' => [],
	'presentation' => [ 'widget' => 'select', 'width' => 'half' ],
] );
choice_policy_assert( [] === $policy_helper->validate( $fixed_text_policy, 2 ), 'A well-formed extended version 2 policy validates.' );
choice_policy_assert( [] === $store->validate( choice_policy_document( 2, $fixed_text_policy ) ), 'Version 2 policy extensions persist through Store validation.' );
choice_policy_assert( [] !== $store->validate( choice_policy_document( 1, $fixed_text_policy ) ), 'Version 1 rejects extensions without read-time migration.' );
choice_policy_assert( [] === $store->validate( choice_policy_document( 3, $fixed_text_policy ) ), 'Root version 3 retains the version 2 choice policy contract.' );
choice_policy_assert( [] !== $store->validate( choice_policy_document( 4, $base ) ), 'Unknown configuration versions are rejected.' );
choice_policy_assert( [] !== $policy_helper->validate( array_merge( $base, [ 'unknown' => true ] ), 2 ), 'Unknown policy keys are rejected.' );

$text_field = [ 'field_key' => 'profile.country', 'kind' => 'text', 'wp_user_key' => null, 'choices' => [] ];
$projected_text = $policy_helper->apply( $text_field, $fixed_text_policy, $sources );
choice_policy_assert( ! is_wp_error( $projected_text ), 'Fixed text choices project onto a text field.' );
choice_policy_assert( [ 'id' => 0, 'value' => 'DE', 'label' => 'Germany', 'order' => 1, 'is_default' => false ] === $projected_text['choices'][0], 'Text source options use zero Native IDs and keep storage values separate from labels.' );
choice_policy_assert( [ 'widget' => 'select', 'width' => 'half' ] === $projected_text['presentation'], 'The effective presentation retains its bounded widget and width.' );
choice_policy_assert( null === $policy_helper->value_error( $projected_text, 'DE', 'registration' ), 'A configured text-backed value is accepted.' );
choice_policy_assert( null !== $policy_helper->value_error( $projected_text, 'Germany', 'registration' ), 'A label cannot be submitted as the stored value.' );
choice_policy_assert( null !== $policy_helper->value_error( $projected_text, 'ZZ', 'registration' ), 'An invented country is rejected during registration.' );
choice_policy_assert( null !== $policy_helper->value_error( $projected_text, 'ZZ', 'profile' ) && null !== $policy_helper->value_error( $projected_text, 'ZZ', 'admin' ), 'Invented country values are rejected in profile and admin edit contexts too.' );
choice_policy_assert( null === $policy_helper->value_error( $projected_text, 'Legacyland', 'profile', [ 'profile.country' => 'Legacyland' ] ), 'An unchanged witnessed legacy value may be preserved for profile edits.' );
choice_policy_assert( null !== $policy_helper->value_error( $projected_text, 'Elsewhere', 'profile', [ 'profile.country' => 'Legacyland' ] ), 'A changed legacy value must be in the current allowed set.' );
choice_policy_assert( null === $policy_helper->value_error( $projected_text, '001.2300', 'admin', [ 'profile.country' => '001.2300' ] ), 'An unchanged historical numeric string is retained exactly for an admin profile edit.' );
choice_policy_assert( is_wp_error( $policy_helper->apply( array_merge( $text_field, [ 'wp_user_key' => 'country' ] ), $fixed_text_policy, $sources ) ), 'Choice sources are incompatible with WordPress-backed fields.' );

$native_field = [
	'field_key' => 'profile.status',
	'kind' => 'single_choice',
	'wp_user_key' => null,
	'choices' => [
		[ 'id' => 45, 'value' => 'active', 'label' => 'Active', 'order' => 1, 'is_default' => false ],
		[ 'id' => 46, 'value' => 'paused', 'label' => 'Paused', 'order' => 2, 'is_default' => false ],
	],
];
$native_policy = array_merge( $base, [
	'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'paused', 'label' => 'Temporarily paused' ] ] ],
	'choice_labels' => [ [ 'value' => 'paused', 'label' => 'On hold' ] ],
	'presentation' => [ 'widget' => 'searchable_select' ],
] );
$projected_native = $policy_helper->apply( $native_field, $native_policy, $sources );
choice_policy_assert( ! is_wp_error( $projected_native ) && 1 === count( $projected_native['choices'] ), 'A Native source narrows rather than widens its declared choice set.' );
choice_policy_assert( 46 === $projected_native['choices'][0]['id'] && 'paused' === $projected_native['choices'][0]['value'] && 'On hold' === $projected_native['choices'][0]['label'], 'Native IDs and stored values survive source and label projection.' );
choice_policy_assert( null !== $policy_helper->value_error( $projected_native, 'active', 'registration' ), 'Values excluded by a field-level source are rejected.' );

$mixed_source_policy = array_merge( $base, [ 'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'invented', 'label' => 'Invented' ], [ 'value' => 'paused', 'label' => 'Paused' ] ] ] ] );
$projected_mixed_source = $policy_helper->apply( $native_field, $mixed_source_policy, $sources );
choice_policy_assert( ! is_wp_error( $projected_mixed_source ) && [ 'paused' ] === array_column( $projected_mixed_source['choices'], 'value' ) && 46 === $projected_mixed_source['choices'][0]['id'], 'A missing Native source option is omitted while shared options keep their Native IDs.' );
choice_policy_assert( $policy_helper->widget_is_compatible( 'multi_choice', 'chips', true ) && ! $policy_helper->widget_is_compatible( 'single_choice', 'chips', true ) && $policy_helper->widget_is_compatible( 'multi_choice', 'select', true ), 'Choice widgets follow the field-kind matrix.' );
choice_policy_assert( ! $policy_helper->widget_is_compatible( 'single_choice', 'select', false ) && $policy_helper->widget_is_compatible( 'single_choice', 'auto', false ), 'A specified choice widget needs an effective choice, while auto preserves empty metadata.' );
choice_policy_assert( is_wp_error( $policy_helper->apply( $text_field, array_merge( $base, [ 'presentation' => [ 'widget' => 'select' ] ] ), $sources ) ), 'Text widgets that require choices reject empty effective choices.' );

$existing = array_merge( $base, [ 'choice_source' => [ 'kind' => 'catalogue', 'key' => 'test.states' ], 'choice_labels' => [], 'presentation' => [ 'widget' => 'select', 'width' => 'half' ] ] );
$partial = array_merge( $base, [ 'presentation' => [ 'widget' => 'tiles' ] ] );
$merged = $policy_helper->normalize( $partial, 2, $existing );
choice_policy_assert( ! is_wp_error( $merged ) && $merged['choice_source'] === $existing['choice_source'] && [ 'widget' => 'tiles', 'width' => 'half' ] === $merged['presentation'], 'An older partial policy envelope retains omitted extensions and width.' );
$cleared = array_merge( $partial, [ 'choice_source' => null, 'choice_labels' => [], 'presentation' => [] ] );
$cleared_result = $policy_helper->normalize( $cleared, 2, $existing );
choice_policy_assert( ! is_wp_error( $cleared_result ) && null === $cleared_result['choice_source'] && [] === $cleared_result['choice_labels'] && [] === $cleared_result['presentation'], 'Explicit null and empty extension values clear the current policy.' );

echo "Profile choice policy acceptance checks passed ({$assertions} assertions).\n";
