<?php
declare( strict_types = 1 );

/** Fresh shared-compiler contexts and restricted profile-only completion. */
function iarf_user_approval_status( $id ): string { return $GLOBALS['identity_context_status'] ?? 'approved'; }
function get_user_meta( $id, $key = '', $single = false ): mixed { return $GLOBALS['identity_context_meta'][ $id ][ $key ] ?? ''; }
function delete_user_meta( $id, $key ): void { unset( $GLOBALS['identity_context_meta'][ $id ][ $key ] ); }
function wp_set_current_user( $id ): void { $GLOBALS['profile_foundation_current_user'] = $id; $GLOBALS['identity_context_actor_events'][] = $id; }
require __DIR__ . '/registration_answer_validator_test.php';
$identity_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/';
foreach ( [ 'google-identity-configuration', 'registration-context-compiler', 'profile-completion-service' ] as $name ) { require $identity_root . 'class-' . $name . '.php'; }
$identity_context_assertions = 0;
function identity_context_assert( bool $ok, string $message ): void { global $identity_context_assertions; if ( ! $ok ) { throw new RuntimeException( $message ); } ++$identity_context_assertions; }
$context_compiler = new IARF_Registration_Context_Compiler( $compiler );
$form = registration_answer_form();
$form['sections'][0]['items'] = array_values( array_filter( $form['sections'][0]['items'], static fn( $item ) => ( $item['field_key'] ?? '' ) !== 'profile.optional' ) );
$local = [ 'composition' => $form, 'schema' => $compiler->compile( $form, $catalogue, $registry ), 'catalogue' => $catalogue, 'registry' => $registry, 'prospective_member_types' => [], 'configuration_revision' => str_repeat( 'c', 64 ), 'profile_outputs' => [] ];
$original = $local;
$fed = $context_compiler->compile( $local, [ 'profile.optional', 'profile.date_conditional' ] );
identity_context_assert( is_array( $fed ) && 2 === $fed['schema']['schema_version'] && $original === $local, 'Federated compile leaves local context unchanged.' );
$items = []; foreach ( $fed['schema']['sections'] as $section ) { foreach ( $section['items'] as $item ) { $items[ $item['id'] ] = $item; } }
$extra = array_values( array_filter( $items, static fn( $item ) => 'profile.optional' === $item['key'] ) );
identity_context_assert( 1 === count( $extra ) && $extra[0]['required'] && 2 === count( $fed['schema']['sections'] ), 'Required outside published form gets stable ordinary profile item/section.' );
identity_context_assert( true === $items['date-dependent-profile-item']['required'] && null === $items['date-dependent-profile-item']['when'], 'Configured field is unconditionally required in federated context.' );
$again = $context_compiler->compile( $local, [ 'profile.date_conditional', 'profile.optional' ] );
identity_context_assert( $fed['context_revision'] !== $local['schema']['revision'], 'Context revision is domain-specific.' );
$public = $context_compiler->public_schema( $fed ); $serialized = json_encode( $public );
identity_context_assert( ! str_contains( $serialized, '"kind":"account"' ) && ! str_contains( $serialized, 'confirm_password' ), 'Public federated schema strips all account items.' );
$account = [ 'username' => 'synthetic_google', 'email' => 'synthetic@example.test', 'password' => str_repeat( 'x', 64 ) ];
$input = registration_answer_valid_input(); foreach ( registration_answer_account_items() as $item ) { unset( $input[ $item['id'] ] ); }
$input[ $extra[0]['id'] ] = 'Required profile'; $input['date-dependent-profile-item'] = 'Always supplied';
$admitted = $context_compiler->account_answers( $fed, $input, $account );
identity_context_assert( is_array( $admitted ) && str_repeat( 'x', 64 ) === $admitted['signup-password'] && $admitted['signup-password'] === $admitted['signup-confirm'], 'Trusted account answers inserted by compiled IDs.' );
$normalized = $validator->validate( $fed['schema'], $fed['catalogue'], $admitted );
identity_context_assert( is_array( $normalized ), 'Derived context passes actual shared answer/profile validation.' );
$missing = $admitted; unset( $missing[ $extra[0]['id'] ] ); identity_context_assert( $validator->validate( $fed['schema'], $fed['catalogue'], $missing ) instanceof WP_Error, 'Outside required field cannot be omitted.' );
$wrong_country = $admitted; $wrong_country['country-item'] = 'Not a country'; identity_context_assert( $validator->validate( $fed['schema'], $fed['catalogue'], $wrong_country ) instanceof WP_Error, 'Country policy remains authoritative.' );
foreach ( [ 'signup-email', 'signup-password', 'unknown', 'identity', 'user_id' ] as $forged ) { identity_context_assert( $context_compiler->account_answers( $fed, $input + [ $forged => 'FORGED' ], $account ) instanceof WP_Error, 'Forged account/identity/unknown item rejected: ' . $forged ); }
identity_context_assert( $context_compiler->compile( $local, [ 'profile.missing' ] ) instanceof WP_Error, 'Unknown configured profile rejects.' );
$bad_local = $local; $bad_local['catalogue']['fields']['profile.optional']['member_types'] = [ '_none' ]; identity_context_assert( $context_compiler->compile( $bad_local, [ 'profile.optional' ] ) instanceof WP_Error, 'Nonapplicable required profile rejects.' );
$bad_local = $local; $bad_local['catalogue']['fields']['profile.optional']['policy']['edit_contexts'] = [ 'profile' ]; identity_context_assert( $context_compiler->compile( $bad_local, [ 'profile.optional' ] ) instanceof WP_Error, 'Ineligible registration field rejects.' );
// A site's own membership question writes organisation and chapter: a required key one of the form's integrations
// fills stays with that integration, instead of a second field the form compiler refuses.
$integrated = $local; $integrated['composition']['sections'][0]['items'][] = [ 'id' => 'membership', 'kind' => 'control', 'control_key' => 'membership', 'required' => true ];
$integrated['registry']['controls']['membership'] = [ 'kind' => 'multi_choice', 'profile_outputs' => [ 'profile.optional' ] ];
$identity_sections = static fn( array $form ): array => array_values( array_filter( $form['sections'], static fn( $section ) => str_starts_with( $section['id'], 'identity-required-section' ) ) );
identity_context_assert( [] === $identity_sections( $context_compiler->federated_form( $integrated, [ 'profile.optional' ] ) ), 'A required key an integration fills adds no second field.' );
unset( $integrated['registry']['controls']['membership']['profile_outputs'] );
$asked = $identity_sections( $context_compiler->federated_form( $integrated, [ 'profile.optional' ] ) );
identity_context_assert( 1 === count( $asked ) && 'profile.optional' === $asked[0]['items'][0]['field_key'], 'Without that integration the required key is still asked for.' );
$changed = $context_compiler->compile( $local, [] ); identity_context_assert( $fed['context_revision'] !== $changed['context_revision'], 'Required configuration invalidates revision.' );
$values = [ 'profile.optional' => '' ]; $read_owners = [];
$completion_catalogue = new class( $catalogue ) { public function __construct( public array $snapshot ) {} public function snapshot(): array { return $this->snapshot; } public function is_applicable( $field, $id ): bool { return 31 === $id; } public function allows_edit( $field, $context, $id ): bool { return 'profile' === $context && 31 === $id; } };
$completion_adapter = new class( $catalogue ) { public function __construct( private array $snapshot ) {} public function read_value( $field_id, $owner ): mixed { $GLOBALS['read_owners'][] = $owner; foreach ( $this->snapshot['fields'] as $key => $field ) { if ( $field['source']['field_id'] === $field_id ) { return $GLOBALS['values'][ $key ] ?? ''; } } return new WP_Error( 'unexpected', '' ); } };
$completion_values = new class { public array $writes = []; public bool $throw = false; public function update_values( $owner, $submitted, $catalogue_revision, $signature ): array { $this->writes[] = [ $owner, $submitted, get_current_user_id() ]; if ( $this->throw ) { throw new RuntimeException( 'synthetic owner write failed' ); } $GLOBALS['values'] = array_replace( $GLOBALS['values'], $submitted ); return [ 'success' => true ]; } };
$completion = new IARF_Profile_Completion_Service( $completion_catalogue, $completion_adapter, $profile_value_validator, $completion_values );
$complete_context = $completion->read( 31, [ 'profile.optional' ] );
identity_context_assert( is_array( $complete_context ) && [ 'profile.optional' ] === $complete_context['missing'] && count( $complete_context['answers'] ) === 1 && array_unique( $read_owners ) === [ 31 ], 'Completion reads/prefills only configured owned fields.' );
$id = array_key_first( $complete_context['answers'] );
identity_context_assert( $completion->complete( 31, [ 'profile.optional' ], [ $id => 'Filled', 'owner' => 32 ], $complete_context['context_revision'] ) instanceof WP_Error && [] === $completion_values->writes, 'Forged owner/extra answer rejects before write.' );
identity_context_assert( $completion->complete( 31, [ 'profile.optional' ], [ $id => 'Filled' ], str_repeat( 'a', 64 ) ) instanceof WP_Error && [] === $completion_values->writes, 'Stale completion rejects before write.' );
$GLOBALS['profile_foundation_current_user'] = 0; $GLOBALS['identity_context_meta'][31][ IARF_Profile_Completion_Service::MARKER ] = '1';
$result = $completion->complete( 31, [ 'profile.optional' ], [ $id => 'Filled' ], $complete_context['context_revision'] );
identity_context_assert( is_array( $result ) && [ 31, [ 'profile.optional' => 'Filled' ], 31 ] === $completion_values->writes[0] && 0 === get_current_user_id() && '' === get_user_meta( 31, IARF_Profile_Completion_Service::MARKER, true ), 'Guarded owner scope restores actor and clears marker only after readback.' );
$completion_values->throw = true; $before = get_current_user_id(); try { $completion->complete( 31, [ 'profile.optional' ], [ $id => 'Another' ], $complete_context['context_revision'] ); } catch ( RuntimeException $error ) {} identity_context_assert( $before === get_current_user_id(), 'Actor scope restores even on exception.' );
$GLOBALS['values']['profile.country'] = 'UnknownLegacy';
$country_context = $completion->read( 31, [ 'profile.country' ] );
identity_context_assert( is_array( $country_context ) && [ 'profile.country' ] === $country_context['missing'], 'Configured legacy country must be currently valid, not merely nonempty/grandfathered.' );
$country_id = array_key_first( $country_context['answers'] ); $count = count( $completion_values->writes );
identity_context_assert( $completion->complete( 31, [ 'profile.country' ], [ $country_id => 'UnknownLegacy' ], $country_context['context_revision'] ) instanceof WP_Error && $count === count( $completion_values->writes ), 'Completion cannot grandfather an invalid configured country.' );
$GLOBALS['identity_context_status'] = 'pending'; $count = count( $completion_values->writes ); identity_context_assert( $completion->read( 31, [ 'profile.optional' ] ) instanceof WP_Error && count( $completion_values->writes ) === $count, 'Pending approval cannot open/write completion.' );
printf( "Google identity context/completion fixtures passed (%d assertions).\n", $identity_context_assertions );
