<?php
/** Acceptance checks for the shared language list, safe shared choices and option sync. */

define( 'IARF_FIELD_MANAGEMENT_FIXTURE_ONLY', true );
require __DIR__ . '/profile_field_management_service_test.php';

$GLOBALS['profile_language_choices_locale'] = 'en_US';
if ( ! function_exists( 'determine_locale' ) ) {
	function determine_locale(): string {
		return (string) $GLOBALS['profile_language_choices_locale'];
	}
}

$assertions = 0;
function language_choice_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "Profile language choices test failed: {$message}\n" );
		exit( 1 );
	}
}

$languages = IARF_Profile_Choice_Sources::languages();
language_choice_assert( 184 === count( $languages ) && 184 === count( array_unique( $languages, SORT_STRING ) ), 'The shared language list contains exactly 184 unique values.' );
$sorted_languages = $languages;
sort( $sorted_languages, SORT_STRING );
language_choice_assert( $sorted_languages === $languages, 'The shared language list is sorted by name.' );
language_choice_assert( hash_equals( 'af1dc7029849af2d36c828d7cefafee6b6e1a7a64dfb7c42a761a8be057ab77f', hash( 'sha256', json_encode( $languages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ), 'The shared language list matches the pinned ordered English names.' );
foreach ( [ 'ab', 'en', 'fil', 'haw', 'yue' ] as $code ) {
	language_choice_assert( ! in_array( $code, $languages, true ), 'Stored language values are names, not codes.' );
}
language_choice_assert( IARF_Profile_Choice_Sources::defaults()['core.languages'] === $languages, 'The shared language source retains the same values.' );
$language_options = ( new IARF_Profile_Choice_Sources() )->resolve( 'core.languages' );
language_choice_assert( is_array( $language_options ) && $languages === array_column( $language_options, 'value' ) && [ 'value' => 'Abkhazian', 'label' => 'Abkhazian' ] === $language_options[0], 'The shared language source resolves distinct stored values and readable labels.' );
$GLOBALS['profile_language_choices_locale'] = 'pl_PL';
language_choice_assert( ( new IARF_Profile_Choice_Sources() )->resolve( 'core.languages' ) === $language_options, 'Shared language labels stay English regardless of the reader locale.' );
$GLOBALS['profile_language_choices_locale'] = 'en_US';

$countries = IARF_Profile_Choice_Sources::countries();
language_choice_assert( 194 === count( $countries ) && hash_equals( '79c04cda898c44d0c80467217944e7fab027a3df76d2b5c658cc4d1ce1d4a500', hash( 'sha256', json_encode( $countries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ), 'The shared country list is unchanged.' );
$country_options = ( new IARF_Profile_Choice_Sources() )->resolve( 'core.countries' );
language_choice_assert( is_array( $country_options ) && [ 'value' => 'Afghanistan', 'label' => 'Afghanistan' ] === $country_options[0] && $countries === array_column( $country_options, 'value' ), 'Countries keep their previous English labels and values.' );

profile_foundation_setup_native();
$baseline_policy_name = profile_foundation_policy( [ 'choice_source' => [ 'kind' => 'catalogue', 'key' => 'core.countries' ], 'presentation' => [ 'widget' => 'select', 'width' => 'half' ] ] );
$baseline_policy_country = profile_foundation_policy( [ 'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'pl', 'label' => 'Poland' ], [ 'value' => 'nl', 'label' => 'Netherlands' ] ] ] ] );
$baseline_policy_interests = profile_foundation_policy( [ 'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'reading', 'label' => 'Reading' ], [ 'value' => 'music', 'label' => 'Music' ] ] ], 'presentation' => [ 'widget' => 'checkboxes', 'width' => 'full' ] ] );
$baseline_config = profile_foundation_config(
	[
		'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ],
		'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'country' ],
		'profile.interests' => [ 'provider' => 'buddypress', 'field_id' => 4, 'semantic_role' => null ],
	],
	[ 'profile.name' => $baseline_policy_name, 'profile.country' => $baseline_policy_country, 'profile.interests' => $baseline_policy_interests ]
);
$baseline_config['schema_version'] = 2;
$baseline_db = new ProfileFoundationDatabase();
$baseline_store = new IARF_Profile_Configuration_Store( $baseline_db );
$baseline_store->write( $baseline_store->read(), $baseline_config );
$baseline_snapshot = ( new IARF_Profile_Field_Catalogue( $baseline_store, new IARF_BuddyPress_Field_Adapter( $baseline_db ) ) )->snapshot();
language_choice_assert( ! is_wp_error( $baseline_snapshot ) && hash_equals( '19e00ab9e652838d96e2877ac811b65bc1ea8763869c46750dc22bbeaa3bd0fe', hash( 'sha256', json_encode( $baseline_snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ), 'A configuration that does not use the language list keeps exactly the same catalogue.' );

profile_foundation_setup_native();
$locale_policy = profile_foundation_policy( [ 'choice_source' => [ 'kind' => 'catalogue', 'key' => 'core.languages' ], 'presentation' => [ 'widget' => 'select', 'width' => 'half' ] ] );
$locale_config = profile_foundation_config(
	[ 'profile.languages' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => null ] ],
	[ 'profile.languages' => $locale_policy ]
);
$locale_config['schema_version'] = 2;
$locale_db = new ProfileFoundationDatabase();
$locale_store = new IARF_Profile_Configuration_Store( $locale_db );
$locale_store->write( $locale_store->read(), $locale_config );
$locale_catalogue = new IARF_Profile_Field_Catalogue( $locale_store, new IARF_BuddyPress_Field_Adapter( $locale_db ) );
$GLOBALS['profile_language_choices_locale'] = 'en_US';
$locale_snapshot_en = $locale_catalogue->snapshot();
$GLOBALS['profile_language_choices_locale'] = 'pl_PL';
$locale_snapshot_pl = $locale_catalogue->snapshot();
$GLOBALS['profile_language_choices_locale'] = 'en_US';
language_choice_assert( ! is_wp_error( $locale_snapshot_en ) && ! is_wp_error( $locale_snapshot_pl ) && $locale_snapshot_en === $locale_snapshot_pl && $locale_snapshot_en['catalogue_revision'] === $locale_snapshot_pl['catalogue_revision'], 'A catalogue using core.languages and its revision are identical under two locales.' );
language_choice_assert( [] === array_filter( $locale_snapshot_en['fields']['profile.languages']['choices'], static fn( array $choice ): bool => $choice['label'] !== $choice['value'] ), 'The server keeps both language values and labels as the English names.' );

profile_foundation_setup_native();
$missing_policy = profile_foundation_policy( [
	'choice_source' => [ 'kind' => 'catalogue', 'key' => 'test.languages' ],
	'choice_labels' => [ [ 'value' => 'French', 'label' => 'Français' ] ],
	'presentation' => [ 'widget' => 'checkboxes', 'width' => 'full' ],
] );
$missing_config = profile_foundation_config(
	[ 'profile.interests' => [ 'provider' => 'buddypress', 'field_id' => 4, 'semantic_role' => null ] ],
	[ 'profile.interests' => $missing_policy ]
);
$missing_config['schema_version'] = 2;
$missing_db = new ProfileFoundationDatabase();
$missing_store = new IARF_Profile_Configuration_Store( $missing_db );
$missing_store->write( $missing_store->read(), $missing_config );
$native_rows_before = serialize( $GLOBALS['profile_foundation_choice_rows'] );
$missing_snapshot = ( new IARF_Profile_Field_Catalogue( $missing_store, new IARF_BuddyPress_Field_Adapter( $missing_db ), new IARF_Profile_Choice_Sources( [ 'test.languages' => [ 'music', 'French', 'Polish' ] ] ) ) )->snapshot();
language_choice_assert( ! is_wp_error( $missing_snapshot ), 'A shared list with missing Native options no longer fails the catalogue.' );
$missing_field = $missing_snapshot['fields']['profile.interests'];
language_choice_assert( [ [ 'id' => 42, 'value' => 'music', 'label' => 'music', 'order' => 2, 'is_default' => false ] ] === $missing_field['choices'], 'A choice field offers only the shared and Native options that exist on both sides.' );
language_choice_assert( $native_rows_before === serialize( $GLOBALS['profile_foundation_choice_rows'] ), 'Catalogue projection leaves Native options and stored answers untouched.' );

$GLOBALS['bp'] = null;
$GLOBALS['profile_foundation_member_types'] = [];
$GLOBALS['field_management_visibility_levels'] = [
	'public' => [ 'id' => 'public', 'label' => 'Public' ],
	'adminsonly' => [ 'id' => 'adminsonly', 'label' => 'Administrators only' ],
];
$GLOBALS['field_management_member_types'] = [ 'registered-member' => (object) [ 'name' => 'registered-member', 'labels' => (object) [ 'singular_name' => 'Registered member' ] ] ];
$GLOBALS['field_management_member_type_calls'] = [];
$env = field_management_environment( false, false, true );
$env['native']->definitions[42] = array_replace(
	$env['native']->definitions[42],
	[
		'native_type' => 'multiselectbox',
		'supports_options' => true,
		'choices' => [
			[ 'id' => 4202, 'value' => 'English', 'order' => 2, 'default' => false ],
			[ 'id' => 4203, 'value' => 'Spanish', 'order' => 4, 'default' => false ],
			[ 'id' => 4201, 'value' => 'Polish', 'order' => 5, 'default' => true ],
		],
	]
);
$configured = $env['configuration_store']->configuration;
$configured['schema_version'] = 2;
$configured['policies'][ $env['key'] ] = array_merge(
	$env['policy'],
	[
		'choice_source' => [ 'kind' => 'fixed', 'options' => [
			[ 'value' => 'Polish', 'label' => 'Polish' ],
			[ 'value' => 'English', 'label' => 'English' ],
			[ 'value' => 'French', 'label' => 'French' ],
			[ 'value' => 'German', 'label' => 'German' ],
		] ],
		'choice_labels' => [],
		'presentation' => [ 'widget' => 'checkboxes', 'width' => 'full' ],
	]
);
$env['configuration_store']->replace_configuration( $configured );
$read = $env['service']->read_field( $env['key'] );
language_choice_assert( ! is_wp_error( $read ) && [ 'French', 'German' ] === $read['missing_options'], 'The admin field state reports the missing shared-list options.' );

echo "Profile language choices acceptance checks passed ({$assertions} assertions).\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone CLI assertion receipt.
