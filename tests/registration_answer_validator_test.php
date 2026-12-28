<?php

declare(strict_types=1);

if ( ! function_exists( 'sanitize_user' ) ) {
	function sanitize_user( $username, $strict = false ): string {
		$pattern = $strict ? '/[^a-zA-Z0-9 _\.@-]/' : '/[^a-zA-Z0-9 _\.@-]/';
		return (string) preg_replace( $pattern, '', (string) $username );
	}
}
if ( ! function_exists( 'validate_username' ) ) {
	function validate_username( $username ): bool {
		return is_string( $username ) && '' !== $username && sanitize_user( $username, false ) === $username;
	}
}
if ( ! function_exists( 'is_email' ) ) {
	function is_email( $email ): bool {
		return is_string( $email ) && false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
	}
}
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $email ): string {
		$sanitized = filter_var( (string) $email, FILTER_SANITIZE_EMAIL );
		return is_string( $sanitized ) ? $sanitized : '';
	}
}

define( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true );
require_once __DIR__ . '/profile_foundation_contract_test.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/rules/class-registration-rule-engine.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-registration-answer-validator.php';

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain ): string { return $text; }
}
if ( ! function_exists( 'bp_core_validate_email_address' ) ) {
	function bp_core_validate_email_address( $user_email ) {
		if ( str_ends_with( (string) $user_email, '@blocked.example.test' ) ) return [ 'domain_not_allowed' => 1 ];
		if ( str_starts_with( (string) $user_email, 'taken@' ) ) return [ 'in_use' => 1 ];
		return true;
	}
}
function registration_answer_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function registration_answer_policy( array $overrides = [] ): array {
	return array_merge( profile_foundation_policy( [ 'edit_contexts' => [ 'registration' ] ] ), $overrides );
}

function registration_answer_bindings(): array {
	return [
		'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ],
		'profile.birth_date' => [ 'provider' => 'buddypress', 'field_id' => 2, 'semantic_role' => null ],
		'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => 'country' ],
		'profile.website' => [ 'provider' => 'buddypress', 'field_id' => 12, 'semantic_role' => 'link.website' ],
		'profile.interests' => [ 'provider' => 'buddypress', 'field_id' => 4, 'semantic_role' => null ],
		'profile.count' => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => null ],
		'profile.choice_text' => [ 'provider' => 'buddypress', 'field_id' => 100, 'semantic_role' => null ],
		'profile.conditional' => [ 'provider' => 'buddypress', 'field_id' => 101, 'semantic_role' => null ],
		'profile.date_conditional' => [ 'provider' => 'buddypress', 'field_id' => 102, 'semantic_role' => null ],
		'profile.optional' => [ 'provider' => 'buddypress', 'field_id' => 103, 'semantic_role' => null ],
		'profile.admin_only' => [ 'provider' => 'buddypress', 'field_id' => 10, 'semantic_role' => null ],
		'profile.restricted' => [ 'provider' => 'buddypress', 'field_id' => 7, 'semantic_role' => null ],
	];
}

function registration_answer_policies(): array {
	$policies = [];
	foreach ( array_keys( registration_answer_bindings() ) as $field_key ) {
		$policies[ $field_key ] = registration_answer_policy();
	}
	$policies['profile.country']['retired_choices'] = [ 'pl' ];
	$policies['profile.interests']['retired_choices'] = [ 'music' ];
	$policies['profile.admin_only'] = registration_answer_policy( [ 'edit_contexts' => [ 'admin' ] ] );
	return $policies;
}

function registration_answer_control( string $kind, array $choices = [] ): array {
	return [ 'kind' => $kind, 'label' => 'Control ' . $kind, 'help' => '', 'choices' => $choices ];
}

function registration_answer_registry(): array {
	return [
		'choice_sources' => [ 'countries' => [ 'Japan', 'Poland' ] ],
		'controls' => [
			'plain_text' => registration_answer_control( 'text' ),
			'transformed_text' => registration_answer_control( 'text' ),
			'date_text' => registration_answer_control( 'text' ),
			'required_text' => registration_answer_control( 'text' ),
			'unconditional_text' => registration_answer_control( 'text' ),
			'optional_text' => registration_answer_control( 'text' ),
			'quantity' => registration_answer_control( 'number' ),
			'flag' => registration_answer_control( 'boolean' ),
			'single' => registration_answer_control( 'single_choice', [ 'yes', 'no' ] ),
			'multi' => registration_answer_control( 'multi_choice', [ 'red', 'blue' ] ),
		],
		'consents' => [ 'privacy' => [ 'label' => 'Privacy terms', 'help' => '' ] ],
	];
}

function registration_answer_profile_item( string $id, string $key, array $overrides = [] ): array {
	return array_replace( [ 'id' => $id, 'kind' => 'profile', 'field_key' => $key, 'required' => false ], $overrides );
}

function registration_answer_control_item( string $id, string $key, array $overrides = [] ): array {
	return array_replace( [ 'id' => $id, 'kind' => 'control', 'control_key' => $key, 'required' => false ], $overrides );
}

function registration_answer_account_items(): array {
	return [
		[ 'id' => 'signup-username', 'kind' => 'account', 'account_key' => 'username' ],
		[ 'id' => 'signup-email', 'kind' => 'account', 'account_key' => 'email' ],
		[ 'id' => 'signup-password', 'kind' => 'account', 'account_key' => 'password' ],
		[ 'id' => 'signup-confirm', 'kind' => 'account', 'account_key' => 'confirm_password' ],
	];
}

function registration_answer_form( array $extra_items = [] ): array {
	$items = [
		registration_answer_profile_item( 'display-label-item', 'profile.name', [ 'label' => 'Your chosen name' ] ),
		registration_answer_profile_item( 'birth-date-item', 'profile.birth_date' ),
		registration_answer_profile_item( 'country-item', 'profile.country' ),
		registration_answer_profile_item( 'interests-item', 'profile.interests' ),
		registration_answer_profile_item( 'count-item', 'profile.count' ),
		registration_answer_profile_item( 'country-source-item', 'profile.choice_text', [ 'widget' => 'country_picker', 'choice_source' => 'countries' ] ),
		registration_answer_profile_item( 'conditional-profile-item', 'profile.conditional', [
			'required_when' => [ 'item_id' => 'signup-flag', 'op' => 'eq', 'value' => true ],
		] ),
		registration_answer_profile_item( 'date-dependent-profile-item', 'profile.date_conditional', [
			'when' => [ 'item_id' => 'birth-date-item', 'op' => 'eq', 'value' => '2024-02-29' ],
		] ),
		registration_answer_profile_item( 'optional-profile-item', 'profile.optional' ),
		registration_answer_control_item( 'plain-control-item', 'plain_text' ),
		registration_answer_control_item( 'number-control-item', 'quantity' ),
		registration_answer_control_item( 'signup-flag', 'flag' ),
		registration_answer_control_item( 'single-control-item', 'single' ),
		registration_answer_control_item( 'multi-control-item', 'multi' ),
		registration_answer_control_item( 'transform-dependent-control-item', 'transformed_text', [
			'when' => [ 'item_id' => 'display-label-item', 'op' => 'eq', 'value' => 'After' ],
		] ),
		registration_answer_control_item( 'date-dependent-control-item', 'date_text', [
			'when' => [ 'item_id' => 'birth-date-item', 'op' => 'eq', 'value' => '2024-02-29' ],
		] ),
		registration_answer_control_item( 'required-control-item', 'required_text', [
			'required_when' => [ 'item_id' => 'signup-flag', 'op' => 'eq', 'value' => true ],
		] ),
		registration_answer_control_item( 'unconditional-required-control-item', 'unconditional_text', [ 'required' => true ] ),
		registration_answer_control_item( 'optional-control-item', 'optional_text' ),
		[ 'id' => 'privacy-consent-item', 'kind' => 'consent', 'consent_key' => 'privacy' ],
	];
	$items = array_merge( $items, $extra_items, registration_answer_account_items() );
	return [
		'schema_version' => 1,
		'form_key' => 'main',
		'title' => 'Join',
		'description' => '',
		'sections' => [ [ 'id' => 'main', 'title' => 'Registration', 'description' => '', 'items' => $items ] ],
	];
}

function registration_answer_valid_input(): array {
	return [
		'display-label-item' => ' before ',
		'birth-date-item' => '2024-02-29',
		'country-item' => 'nl',
		'interests-item' => [ 'reading', 'reading' ],
		'count-item' => '0',
		'country-source-item' => ' Poland ',
		'conditional-profile-item' => 'Conditional profile value',
		'date-dependent-profile-item' => 'Date dependent profile value',
		'plain-control-item' => '  plain control  ',
		'number-control-item' => '9007199254740993',
		'signup-flag' => true,
		'single-control-item' => ' yes ',
		'multi-control-item' => [ ' red ', 'red', 'blue ' ],
		'transform-dependent-control-item' => '  visible after transform  ',
		'date-dependent-control-item' => '  visible after date  ',
		'required-control-item' => 'Conditional control value',
		'unconditional-required-control-item' => 'Required control value',
		'signup-username' => ' new_member ',
		'signup-email' => ' member@example.test ',
		'signup-password' => 'secret-password-1',
		'signup-confirm' => 'secret-password-1',
	];
}

function registration_answer_compile( IARF_Registration_Form_Compiler $compiler, array $catalogue, array $registry, array $form ): array {
	$schema = $compiler->compile( $form, $catalogue, $registry );
	if ( is_wp_error( $schema ) || ! is_array( $schema ) ) {
		$details = is_wp_error( $schema ) ? var_export( $schema->get_error_data(), true ) : get_debug_type( $schema );
		throw new RuntimeException( 'The synthetic valid registration composition did not compile: ' . $details );
	}
	return $schema;
}

function registration_answer_expect_invalid( $result, string $message ): WP_Error {
	registration_answer_assert( is_wp_error( $result ), $message );
	registration_answer_assert( 'registration_values_invalid' === $result->get_error_code(), $message . ' (code)' );
	registration_answer_assert( 'Check the highlighted registration fields.' === $result->get_error_message(), $message . ' (message)' );
	$data = $result->get_error_data();
	registration_answer_assert( is_array( $data ) && 400 === ( $data['status'] ?? null ) && is_array( $data['errors'] ?? null ), $message . ' (shape)' );
	return $result;
}

function registration_answer_expect_unavailable( $result, string $message ): WP_Error {
	registration_answer_assert( is_wp_error( $result ), $message );
	registration_answer_assert( 'registration_values_unavailable' === $result->get_error_code(), $message . ' (code)' );
	registration_answer_assert( 'Registration is unavailable. Please try again.' === $result->get_error_message(), $message . ' (message)' );
	$data = $result->get_error_data();
	registration_answer_assert( is_array( $data ) && 503 === ( $data['status'] ?? null ), $message . ' (status)' );
	return $result;
}

function registration_answer_assert_secret_absent( WP_Error $error, string $secret ): void {
	$wire = var_export( [ $error->get_error_message(), $error->get_error_data() ], true );
	registration_answer_assert( false === strpos( $wire, $secret ), 'Error output exposed a submitted-value sentinel.' );
}

profile_foundation_setup_native();
$database = new ProfileFoundationDatabase();
$GLOBALS['profile_foundation_native_database'] = $database;
$bindings = registration_answer_bindings();
$policies = registration_answer_policies();
$configuration = profile_foundation_config( $bindings, $policies );
$database->set_raw( (string) json_encode( $configuration, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
$database->autoload = 'off';
$adapter = new IARF_BuddyPress_Field_Adapter( $database );
$store = new IARF_Profile_Configuration_Store( $database );
$catalogue_service = new IARF_Profile_Field_Catalogue( $store, $adapter );
$catalogue = $catalogue_service->snapshot();
registration_answer_assert( is_array( $catalogue ), 'The real foundation catalogue should produce a snapshot.' );
$profile_value_validator = new IARF_Profile_Value_Validator( $adapter );
$compiler = new IARF_Registration_Form_Compiler();
$registry = registration_answer_registry();
$schema = registration_answer_compile( $compiler, $catalogue, $registry, registration_answer_form() );

$GLOBALS['registration_answer_transform_calls'] = 0;
$GLOBALS['profile_foundation_prevalidate'] = static function( $value ) {
	$GLOBALS['registration_answer_transform_calls']++;
	return 'before' === $value ? 'After' : $value;
};
$GLOBALS['profile_foundation_filters']['bp_xprofile_set_field_data_pre_validate'] = static function( $value, $field = null, $type_object = null ) {
	$callback = $GLOBALS['profile_foundation_prevalidate'] ?? null;
	return is_callable( $callback ) ? $callback( $value, $field, $type_object ) : $value;
};

$validator = new IARF_Registration_Answer_Validator( $compiler, $profile_value_validator );
$before_observation = [
	$database->select_count,
	$database->update_count,
	$database->insert_count,
	count( $GLOBALS['profile_foundation_actions'] ),
	count( $GLOBALS['profile_foundation_setter_calls'] ),
	count( $GLOBALS['profile_foundation_raw_reads'] ),
	count( $GLOBALS['profile_foundation_wp_reads'] ),
];
new IARF_Registration_Answer_Validator( $compiler, $profile_value_validator );
registration_answer_assert(
	$before_observation === [
		$database->select_count,
		$database->update_count,
		$database->insert_count,
		count( $GLOBALS['profile_foundation_actions'] ),
		count( $GLOBALS['profile_foundation_setter_calls'] ),
		count( $GLOBALS['profile_foundation_raw_reads'] ),
		count( $GLOBALS['profile_foundation_wp_reads'] ),
	],
	'Construction performs no option, action, setter, or private-value I/O.'
);

$valid_input = registration_answer_valid_input();
$valid = $validator->validate( $schema, $catalogue, $valid_input );
registration_answer_assert( is_array( $valid ), 'A normalized complete answer map should succeed.' );
registration_answer_assert( [ 'account', 'profiles', 'controls', 'consents', 'answers' ] === array_keys( $valid ), 'Success returns exactly the five documented top-level maps.' );
registration_answer_assert( [ 'username', 'email', 'password' ] === array_keys( $valid['account'] ), 'Account output contains no confirmation attribute.' );
registration_answer_assert(
	[ 'username' => 'new_member', 'email' => 'member@example.test', 'password' => 'secret-password-1' ] === $valid['account'],
	'Account values are required and normalized without consulting account storage.'
);
registration_answer_assert( 'After' === $valid['profiles']['profile.name'] && 'After' === $valid['answers']['display-label-item'], 'Native profile normalization is keyed separately by item ID and stable profile key.' );
registration_answer_assert( '2024-02-29 00:00:00' === $valid['profiles']['profile.birth_date'], 'Native date validation returns the midnight storage value.' );
registration_answer_assert( 'Date dependent profile value' === $valid['profiles']['profile.date_conditional'], 'The normalized Native date feeds the compiled visibility condition.' );
registration_answer_assert( 'plain control' === $valid['controls']['plain_text'], 'The registered text control is trimmed.' );
registration_answer_assert( 'visible after transform' === $valid['controls']['transformed_text'], 'A Native profile transformation feeds compiled visibility conditions.' );
registration_answer_assert( 'visible after date' === $valid['controls']['date_text'], 'A Native date value feeds compiled visibility conditions.' );
registration_answer_assert( '2024-02-29 00:00:00' === $valid['answers']['birth-date-item'], 'The Native date round-trip is retained in the item-ID answer map.' );
registration_answer_assert( '0' === $valid['profiles']['profile.count'], 'Numeric zero in a profile field is preserved as a numeric string.' );
registration_answer_assert( '9007199254740993' === $valid['controls']['quantity'] && '9007199254740993' === $valid['answers']['number-control-item'], 'Large control integer strings remain exact and are not converted to floats.' );
registration_answer_assert( [ 'reading' ] === $valid['profiles']['profile.interests'], 'Native multi-choice values are deduplicated in order.' );
registration_answer_assert( 'Poland' === $valid['profiles']['profile.choice_text'], 'Country-source profile text is trimmed and retained.' );
registration_answer_assert( 'plain control' === $valid['controls']['plain_text'] && 'yes' === $valid['controls']['single'], 'Text and single-choice control strings are trimmed.' );
registration_answer_assert( [ 'red', 'blue' ] === $valid['controls']['multi'], 'Multi-choice control strings are trimmed and deduplicated in order.' );
registration_answer_assert( true === $valid['controls']['flag'] && true === $valid['answers']['signup-flag'], 'Strict boolean true is preserved.' );
registration_answer_assert( false === $valid['consents']['privacy'] && false === $valid['answers']['privacy-consent-item'], 'An omitted consent is explicitly false in both consent and item maps.' );
registration_answer_assert( ! array_key_exists( 'profile.optional', $valid['profiles'] ) && ! array_key_exists( 'optional-profile-item', $valid['answers'] ), 'Omitted optional profile answers are omitted.' );
registration_answer_assert( ! array_key_exists( 'optional_text', $valid['controls'] ) && ! array_key_exists( 'optional-control-item', $valid['answers'] ), 'Omitted optional control answers are omitted.' );

// A link-role URL question is cleaned, refused in the cleaner's own words, and optional.
$website_form = registration_answer_form( [ registration_answer_profile_item( 'website-item', 'profile.website' ) ] );
$website_schema = registration_answer_compile( $compiler, $catalogue, $registry, $website_form );
$website_clean = $validator->validate( $website_schema, $catalogue, $valid_input + [ 'website-item' => '  example.org/path?utm_source=x&a=1  ' ] );
registration_answer_assert( is_array( $website_clean ) && 'https://example.org/path?a=1' === $website_clean['profiles']['profile.website'] && 'https://example.org/path?a=1' === $website_clean['answers']['website-item'], 'A typed website is cleaned before it reaches answers and the pending signup.' );
$website_empty = $validator->validate( $website_schema, $catalogue, $valid_input + [ 'website-item' => '   ' ] );
registration_answer_assert( is_array( $website_empty ) && '' === $website_empty['profiles']['profile.website'] && '' === $website_empty['answers']['website-item'], 'An empty optional website question passes.' );
$website_omitted = $validator->validate( $website_schema, $catalogue, $valid_input );
registration_answer_assert( is_array( $website_omitted ) && ! array_key_exists( 'profile.website', $website_omitted['profiles'] ), 'An omitted optional website question passes.' );
$website_wrong_scheme = registration_answer_expect_invalid( $validator->validate( $website_schema, $catalogue, $valid_input + [ 'website-item' => 'ftp://example.org' ] ), 'A non-http website is refused.' );
registration_answer_assert( 'Enter an http or https address.' === $website_wrong_scheme->get_error_data()['errors']['website-item'], 'A refused website keeps the cleaner message beside the question.' );
$website_bad_input = registration_answer_expect_invalid( $validator->validate( $website_schema, $catalogue, $valid_input + [ 'website-item' => 'not a link' ] ), 'A malformed website is refused.' );
registration_answer_assert( 'Enter a valid link for this field.' === $website_bad_input->get_error_data()['errors']['website-item'], 'A malformed website keeps the cleaner fallback beside the question.' );

$large_profile_input = $valid_input;
$large_profile_input['count-item'] = '9007199254740993';
$large_profile = $validator->validate( $schema, $catalogue, $large_profile_input );
registration_answer_assert( is_array( $large_profile ) && '9007199254740993' === $large_profile['profiles']['profile.count'], 'Large profile integer strings remain exact through Native validation.' );

$false_input = $valid_input;
$false_input['signup-flag'] = false;
unset( $false_input['conditional-profile-item'], $false_input['required-control-item'] );
$false_result = $validator->validate( $schema, $catalogue, $false_input );
registration_answer_assert( is_array( $false_result ) && false === $false_result['controls']['flag'] && false === $false_result['answers']['signup-flag'], 'Boolean false is a supplied answer and disables its required condition.' );

$true_consent_input = $valid_input;
$true_consent_input['privacy-consent-item'] = true;
$true_consent = $validator->validate( $schema, $catalogue, $true_consent_input );
registration_answer_assert( is_array( $true_consent ) && true === $true_consent['consents']['privacy'] && true === $true_consent['answers']['privacy-consent-item'], 'A supplied true consent remains a strict boolean.' );

$zero_control_input = $valid_input;
$zero_control_input['number-control-item'] = '0';
$zero_control = $validator->validate( $schema, $catalogue, $zero_control_input );
registration_answer_assert( is_array( $zero_control ) && '0' === $zero_control['controls']['quantity'], 'Numeric string zero remains a nonempty control answer.' );

// A false condition hides the dependent item; a submitted hidden answer is rejected.
$hidden_input = $valid_input;
$hidden_input['display-label-item'] = 'other';
$hidden = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $hidden_input ), 'Hidden supplied fields return the fixed field error.' );
registration_answer_assert( 'This field is unavailable.' === $hidden->get_error_data()['errors']['transform-dependent-control-item'], 'A condition-hidden answer is rejected by its composition item ID.' );

$invalid = registration_answer_expect_invalid(
	$validator->validate( $schema, $catalogue, array_replace( $valid_input, [ 'country-source-item' => 'Mars' ] ) ),
	'Compiled country choices restrict text-backed profile answers.'
);
registration_answer_assert( 'Choose a configured option.' === $invalid->get_error_data()['errors']['country-source-item'], 'A text-backed country choice is rejected against the compiled source.' );

foreach ( [
	[ [ 'country-item' => 'pl' ], 'country-item' ],
	[ [ 'interests-item' => [ 'music' ] ], 'interests-item' ],
	[ [ 'single-control-item' => 'maybe' ], 'single-control-item' ],
	[ [ 'multi-control-item' => [ 'red', 'unknown' ] ], 'multi-control-item' ],
] as [ $replacement, $expected_item_id ] ) {
	$result = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, array_replace( $valid_input, $replacement ) ), 'Retired or unknown configured choices are rejected.' );
	registration_answer_assert( isset( $result->get_error_data()['errors'][ $expected_item_id ] ), 'Choice errors map to their composition item IDs.' );
}

foreach ( [
	[ [ 'display-label-item' => null ], 'display-label-item' ],
	[ [ 'plain-control-item' => new stdClass() ], 'plain-control-item' ],
	[ [ 'number-control-item' => true ], 'number-control-item' ],
	[ [ 'number-control-item' => INF ], 'number-control-item' ],
	[ [ 'signup-flag' => 'false' ], 'signup-flag' ],
	[ [ 'privacy-consent-item' => 'true' ], 'privacy-consent-item' ],
	[ [ 'multi-control-item' => [ 'red' => 'red' ] ], 'multi-control-item' ],
	[ [ 'multi-control-item' => [ 'red', 4 ] ], 'multi-control-item' ],
] as [ $replacement, $expected_item_id ] ) {
	$result = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, array_replace( $valid_input, $replacement ) ), 'Wrong answer shapes are rejected.' );
	registration_answer_assert( isset( $result->get_error_data()['errors'][ $expected_item_id ] ), 'Shape errors map to their composition item IDs.' );
}

$unknown_answer = registration_answer_expect_invalid(
	$validator->validate( $schema, $catalogue, $valid_input + [ 'unknown-answer-key' => 'UNKNOWN_SECRET_SENTINEL' ] ),
	'Unknown composition answer keys are rejected.'
);
registration_answer_assert( isset( $unknown_answer->get_error_data()['errors']['answers'] ), 'Unknown answer keys use the generic answers error key.' );
registration_answer_assert_secret_absent( $unknown_answer, 'UNKNOWN_SECRET_SENTINEL' );
$non_string_key_input = $valid_input;
$non_string_key_input[42] = 'INTEGER_KEY_SENTINEL';
$non_string_key = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $non_string_key_input ), 'Non-string composition answer keys are rejected.' );
registration_answer_assert( isset( $non_string_key->get_error_data()['errors']['answers'] ), 'Non-string answer keys use the generic answers error key.' );
registration_answer_assert_secret_absent( $non_string_key, 'INTEGER_KEY_SENTINEL' );
$too_many_answers = [];
for ( $index = 0; $index < 129; $index++ ) {
	$too_many_answers[ 'unknown-' . $index ] = 'sentinel';
}
$too_many = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $too_many_answers ), 'More than 128 answers are rejected.' );
registration_answer_assert( isset( $too_many->get_error_data()['errors']['answers'] ), 'Answer-limit errors use the generic answers key.' );

$missing_account = $valid_input;
unset( $missing_account['signup-username'] );
$missing_account_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $missing_account ), 'Missing account inputs are reported as required.' );
registration_answer_assert( 'This field is required.' === $missing_account_error->get_error_data()['errors']['signup-username'], 'Missing account errors use the username item ID.' );
$bad_username = array_replace( $valid_input, [ 'signup-username' => 'invalid/USERNAME_SECRET' ] );
$bad_username_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $bad_username ), 'Strict username sanitization is enforced.' );
registration_answer_assert_secret_absent( $bad_username_error, 'USERNAME_SECRET' );
$long_username = array_replace( $valid_input, [ 'signup-username' => str_repeat( 'u', 61 ) ] );
registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $long_username ), 'Usernames longer than 60 characters are rejected.' );
foreach ( [ 'abc' => 'registration_username_short', '12345' => 'registration_username_digits', 'Support' => 'registration_username_reserved' ] as $username => $code ) {
	$refused = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, array_replace( $valid_input, [ 'signup-username' => (string) $username ] ) ), "A username of {$username} is refused." );
	registration_answer_assert( $code === ( $refused->get_error_data()['codes']['signup-username'] ?? null ), "A username of {$username} is refused with its own code." );
}
$GLOBALS['profile_foundation_filters']['iarf_registration_reserved_usernames'] = static fn( array $names ): array => [ ...$names, 'ada.reserved' ];
$filtered = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, array_replace( $valid_input, [ 'signup-username' => 'ada.reserved' ] ) ), 'A name the reserved-name filter adds is refused.' );
registration_answer_assert( 'registration_username_reserved' === ( $filtered->get_error_data()['codes']['signup-username'] ?? null ), 'A name the filter adds is refused with the reserved code.' );
unset( $GLOBALS['profile_foundation_filters']['iarf_registration_reserved_usernames'] );
$blocked_domain = array_replace( $valid_input, [ 'signup-email' => 'member@blocked.example.test' ] );
registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $blocked_domain ), 'An address on a domain that BuddyPress does not allow is refused.' );
registration_answer_assert( is_array( $validator->validate( $schema, $catalogue, array_replace( $valid_input, [ 'signup-email' => 'taken@example.test' ] ) ) ), 'An address already in use is left for the sign-up to answer.' );
$bad_email = array_replace( $valid_input, [ 'signup-email' => 'EMAIL_SECRET_SENTINEL' ] );
$bad_email_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $bad_email ), 'Invalid account emails are rejected.' );
registration_answer_assert_secret_absent( $bad_email_error, 'EMAIL_SECRET_SENTINEL' );
$long_email_value = str_repeat( 'e', 90 ) . '@example.test';
$long_email = array_replace( $valid_input, [ 'signup-email' => $long_email_value ] );
$long_email_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $long_email ), 'Emails longer than 100 bytes are rejected.' );
registration_answer_assert_secret_absent( $long_email_error, $long_email_value );
$bad_confirmation = array_replace( $valid_input, [ 'signup-confirm' => 'DIFFERENT_PASSWORD_SENTINEL' ] );
$bad_confirmation_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $bad_confirmation ), 'Password confirmation must match exactly.' );
registration_answer_assert_secret_absent( $bad_confirmation_error, 'DIFFERENT_PASSWORD_SENTINEL' );
$bad_password = array_replace( $valid_input, [ 'signup-password' => "short\0SECRET" ] );
$bad_password_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $bad_password ), 'Passwords reject NUL bytes and short values.' );
registration_answer_assert_secret_absent( $bad_password_error, 'SECRET' );
$short_password = array_replace( $valid_input, [ 'signup-password' => 'short', 'signup-confirm' => 'short' ] );
registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $short_password ), 'Passwords shorter than six characters are rejected.' );
$long_password_sentinel = str_repeat( 'p', 4090 ) . 'PASSWORD_SENTINEL';
$long_password = array_replace( $valid_input, [ 'signup-password' => $long_password_sentinel, 'signup-confirm' => $long_password_sentinel ] );
$long_password_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $long_password ), 'Passwords larger than 4,096 bytes are rejected.' );
registration_answer_assert_secret_absent( $long_password_error, 'PASSWORD_SENTINEL' );

$missing_profile = $valid_input;
unset( $missing_profile['count-item'] );
$missing_profile_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $missing_profile ), 'Unconditional Native required profile values are required.' );
registration_answer_assert( 'This field is required.' === $missing_profile_error->get_error_data()['errors']['count-item'], 'Required Native profile errors map to their composition item ID.' );
// Each account refusal has its own code beside its sentence, and account and profile problems come back in one answer.
$codes = static fn( WP_Error $error ): array => $error->get_error_data()['codes'] ?? [];
$required_form = registration_answer_form();
foreach ( $required_form['sections'][0]['items'] as $required_index => $required_item ) {
	if ( 'privacy-consent-item' === ( $required_item['id'] ?? null ) ) {
		$required_form['sections'][0]['items'][ $required_index ]['required'] = true;
	}
}
$required_schema = registration_answer_compile( $compiler, $catalogue, $registry, $required_form );
$required_unticked = registration_answer_expect_invalid( $validator->validate( $required_schema, $catalogue, $valid_input ), 'A required consent that is not ticked is refused.' );
registration_answer_assert( 'registration_consent_required' === $codes( $required_unticked )['privacy-consent-item'], 'A required consent has its own code on its field.' );
$required_ticked = $validator->validate( $required_schema, $catalogue, array_replace( $valid_input, [ 'privacy-consent-item' => true ] ) );
registration_answer_assert( is_array( $required_ticked ) && true === $required_ticked['consents']['privacy'], 'A ticked required consent is accepted.' );
$short_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $short_password ), 'A short password is refused with its code.' );
registration_answer_assert( 'registration_password_short' === $codes( $short_error )['signup-password'] && 'Use at least 8 characters for your password.' === $short_error->get_error_data()['errors']['signup-password'], 'A short password has its own code and sentence.' );
$seven_password = array_replace( $valid_input, [ 'signup-password' => 'Abcdef1', 'signup-confirm' => 'Abcdef1' ] );
$seven_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $seven_password ), 'A seven-character password is refused.' );
registration_answer_assert( 'registration_password_short' === $codes( $seven_error )['signup-password'], 'A seven-character password is refused as short, because the minimum is eight.' );
$common_password = array_replace( $valid_input, [ 'signup-password' => 'Password', 'signup-confirm' => 'Password' ] );
$common_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $common_password ), 'A common password is refused.' );
registration_answer_assert( 'registration_password_common' === $codes( $common_error )['signup-password'], 'A common password has its own code on the password field.' );
$mismatch_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, array_replace( $valid_input, [ 'signup-confirm' => 'different-password-2' ] ) ), 'Mismatched passwords are refused.' );
registration_answer_assert( 'registration_password_mismatch' === $codes( $mismatch_error )['signup-confirm'], 'Mismatched passwords have their own code on the confirmation field.' );
$accented_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, array_replace( $valid_input, [ 'signup-username' => 'Zoë_member' ] ) ), 'An accented username is refused.' );
registration_answer_assert( 'registration_username_characters' === $codes( $accented_error )['signup-username'] && str_contains( $accented_error->get_error_data()['errors']['signup-username'], 'without accents' ), 'Disallowed username characters have their own code and say what to allow.' );
$long_name_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $long_username ), 'An overlong username is refused with its code.' );
registration_answer_assert( 'registration_username_length' === $codes( $long_name_error )['signup-username'], 'An overlong username has its own code.' );
registration_answer_assert( 'registration_password_invalid' === $codes( $bad_password_error )['signup-password'], 'A password with a NUL byte has its own code.' );
$both_problems = $missing_profile;
$both_problems['signup-username'] = 'Zoë_member';
$both_problems['signup-confirm'] = 'different-password-2';
$both_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $both_problems ), 'Account and profile problems are refused together.' );
registration_answer_assert( isset( $both_error->get_error_data()['errors']['signup-username'], $both_error->get_error_data()['errors']['signup-confirm'], $both_error->get_error_data()['errors']['count-item'] ), 'Account and profile errors come back in one answer.' );
// One profile answer that cannot be read is the only one marked: the others were given.
$one_wrong = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, array_replace( $valid_input, [ 'count-item' => 'not a number' ] ) ), 'A profile answer that cannot be read is refused.' );
registration_answer_assert( [ 'count-item' ] === array_keys( $one_wrong->get_error_data()['errors'] ), 'Answers that were given are not called missing: ' . implode( ', ', array_keys( $one_wrong->get_error_data()['errors'] ) ) );
$missing_control = $valid_input;
unset( $missing_control['unconditional-required-control-item'] );
$missing_control_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $missing_control ), 'Required controls cannot be omitted.' );
registration_answer_assert( 'This field is required.' === $missing_control_error->get_error_data()['errors']['unconditional-required-control-item'], 'Required control errors map to their composition item ID.' );

$conditional_missing = $valid_input;
unset( $conditional_missing['conditional-profile-item'], $conditional_missing['required-control-item'] );
$conditional_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $conditional_missing ), 'Conditional requiredness is evaluated after normalized answers.' );
registration_answer_assert(
	'This field is required.' === $conditional_error->get_error_data()['errors']['conditional-profile-item']
		&& 'This field is required.' === $conditional_error->get_error_data()['errors']['required-control-item'],
	'Conditional profile and control errors are preserved together by item ID.'
);

$combined_errors_input = $valid_input;
unset( $combined_errors_input['birth-date-item'], $combined_errors_input['conditional-profile-item'], $combined_errors_input['required-control-item'], $combined_errors_input['unconditional-required-control-item'] );
$combined_errors_input['date-dependent-profile-item'] = 'HIDDEN_PROFILE_SENTINEL';
$combined_errors = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $combined_errors_input ), 'Hidden and required errors are collected together.' );
$combined_error_map = $combined_errors->get_error_data()['errors'];
registration_answer_assert(
	'This field is unavailable.' === $combined_error_map['date-dependent-profile-item']
		&& 'This field is required.' === $combined_error_map['conditional-profile-item']
		&& 'This field is required.' === $combined_error_map['required-control-item']
		&& 'This field is required.' === $combined_error_map['unconditional-required-control-item'],
	'Previously collected hidden and required errors are preserved.'
);
registration_answer_assert_secret_absent( $combined_errors, 'HIDDEN_PROFILE_SENTINEL' );

$admin_form = registration_answer_form( [ registration_answer_profile_item( 'admin-only-item', 'profile.admin_only' ) ] );
registration_answer_assert( is_wp_error( $compiler->compile( $admin_form, $catalogue, $registry ) ), 'The actual compiler rejects an admin-only field from registration.' );
$restricted_form = registration_answer_form( [ registration_answer_profile_item( 'restricted-item', 'profile.restricted' ) ] );
registration_answer_assert( is_wp_error( $compiler->compile( $restricted_form, $catalogue, $registry ) ), 'The actual compiler rejects a field restricted from prospective members.' );
$unknown_profile_form = registration_answer_form( [ registration_answer_profile_item( 'unknown-profile-item', 'profile.not_configured' ) ] );
registration_answer_assert( is_wp_error( $compiler->compile( $unknown_profile_form, $catalogue, $registry ) ), 'The actual compiler rejects an unknown catalogue field.' );

$mismatched_catalogue = $catalogue;
$mismatched_catalogue['catalogue_revision'] = 'different-catalogue-revision';
registration_answer_expect_unavailable( $validator->validate( $schema, $mismatched_catalogue, $valid_input ), 'Schema and catalogue revisions must match.' );
$missing_field_map = $catalogue;
unset( $missing_field_map['fields'] );
registration_answer_expect_unavailable( $validator->validate( $schema, $missing_field_map, $valid_input ), 'A missing catalogue field map is a server error.' );
$changed_kind_catalogue = $catalogue;
$changed_kind_catalogue['fields']['profile.name']['kind'] = 'number';
registration_answer_expect_unavailable( $validator->validate( $schema, $changed_kind_catalogue, $valid_input ), 'Compiled and catalogue profile kinds must agree.' );
$invalid_schema = $schema;
$invalid_schema['revision'] = 'invalid-server-revision';
registration_answer_expect_unavailable( $validator->validate( $invalid_schema, $catalogue, $valid_input ), 'Invalid server compiled structure returns generic unavailable.' );
$duplicate_schema = $schema;
$duplicate_schema['sections'][0]['items'][] = $duplicate_schema['sections'][0]['items'][0];
registration_answer_expect_unavailable( $validator->validate( $duplicate_schema, $catalogue, $valid_input ), 'Duplicate compiled item IDs fail closed.' );

$GLOBALS['profile_foundation_prevalidate'] = static function() {
	throw new RuntimeException( 'COLLABORATOR_EXCEPTION_SENTINEL' );
};
$caught_native_error = registration_answer_expect_invalid( $validator->validate( $schema, $catalogue, $valid_input ), 'A Native filter exception caught as a validation error remains a safe field error.' );
registration_answer_assert(
	'Enter a valid value for this field.' === $caught_native_error->get_error_data()['errors']['display-label-item'],
	'A caught Native filter exception is returned only as the generic profile field validation error.'
);
registration_answer_assert_secret_absent( $caught_native_error, 'COLLABORATOR_EXCEPTION_SENTINEL' );
$GLOBALS['profile_foundation_prevalidate'] = static function( $value ) {
	return 'before' === $value ? 'After' : $value;
};

registration_answer_assert( 0 === $database->update_count && 0 === $database->insert_count, 'Validation performs no option writes.' );
registration_answer_assert( [] === $GLOBALS['profile_foundation_actions'], 'Validation performs no actions or notifications.' );
registration_answer_assert( [] === $GLOBALS['profile_foundation_setter_calls'], 'Validation performs no native setters.' );
registration_answer_assert( [] === $GLOBALS['profile_foundation_raw_reads'] && [] === $GLOBALS['profile_foundation_wp_reads'], 'Validation performs no private value getters.' );
registration_answer_assert( $before_observation[0] === $database->select_count, 'Validation performs no option or catalogue storage lookups.' );

echo "Registration answer validator fixture passed.\n";
