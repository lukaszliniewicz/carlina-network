<?php
declare( strict_types = 1 );

/**
 * The memo of a complete Google sign-in answer, with the real gate and the real completion service over small
 * stand-ins for the catalogue, the profile store and the configuration. Each change below is made to the thing
 * it concerns, and the gate must answer from the new state at once.
 */
function iarf_user_approval_status( $id ): string { return 'approved'; }
function get_current_user_id(): int { return 31; }
function wp_set_current_user( $id ): void {}
function get_user_meta( $id, $key = '', $single = false ): mixed { return $GLOBALS['memo_meta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ): bool { $GLOBALS['memo_meta'][ $id ][ $key ] = $value; return true; }
function delete_user_meta( $id, $key ): bool { unset( $GLOBALS['memo_meta'][ $id ][ $key ] ); return true; }
function wp_salt( string $scheme = 'auth' ): string { return $GLOBALS['memo_salt']; }
require __DIR__ . '/registration_answer_validator_test.php';
$identity_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/';
foreach ( [ 'google-identity-configuration', 'registration-context-compiler', 'external-identity-repository', 'profile-completion-service', 'profile-completion-gate' ] as $name ) { require $identity_root . 'class-' . $name . '.php'; }

function memo_assert( bool $ok, string $message ): void {
	global $memo_assertions;
	if ( ! $ok ) { throw new RuntimeException( $message ); }
	++$memo_assertions;
}
$memo_assertions = 0;

/** The catalogue as the store projects it, with the revision and the member types the case sets. */
final class Memo_Catalogue {
	public function __construct( private array $snapshot ) {}
	public function snapshot(): array {
		return [ 'catalogue_revision' => $GLOBALS['memo_catalogue_revision'] ?? $this->snapshot['catalogue_revision'] ] + $this->snapshot;
	}
	public function is_applicable( array $field, int $owner_id ): bool { return $GLOBALS['memo_applicable']; }
	public function allows_edit( array $field, string $context, int $owner_id ): bool { return 'profile' === $context; }
}
/** The stored profile values, read as BuddyPress reads them. */
final class Memo_Adapter {
	public function __construct( private array $snapshot ) {}
	public function read_value( $field_id, $owner_id ): mixed {
		foreach ( $this->snapshot['fields'] as $key => $field ) {
			if ( $field['source']['field_id'] === $field_id ) { return $GLOBALS['memo_values'][ $key ] ?? ''; }
		}
		return new WP_Error( 'unexpected', '' );
	}
}
/** The real validator, counted: each full evaluation of the form is one call. */
final class Memo_Validator {
	public int $evaluations = 0;
	public function __construct( private object $inner ) {}
	public function validate_values( array $fields, array $values, string $context, array $required_keys = [], array $current_values = [] ): array|WP_Error {
		++$this->evaluations;
		return $this->inner->validate_values( $fields, $values, $context, $required_keys, $current_values );
	}
}
final class Memo_Config {
	public function read(): array { return $GLOBALS['memo_settings']; }
}
final class Memo_Identities {
	public function for_user( int $owner ): array {
		return [ 'user_id' => $owner, 'issuer' => IARF_External_Identity_Repository::GOOGLE_ISSUER, 'subject' => 'synthetic' ];
	}
}

$validator = new Memo_Validator( $profile_value_validator );
$service = new IARF_Profile_Completion_Service( new Memo_Catalogue( $catalogue ), new Memo_Adapter( $catalogue ), $validator, new stdClass() );
$gate = new IARF_Profile_Completion_Gate( new Memo_Config(), new Memo_Identities(), static fn() => $service );

/** One request of the gate: its own per-request decision is cleared, as a new request starts with none. */
function memo_request( IARF_Profile_Completion_Gate $gate ): bool|WP_Error {
	IARF_Profile_Completion_Gate::clear_decision( 31 );
	return $gate->required( 31 );
}
function memo_reset( array $values, bool $applicable = true ): void {
	$GLOBALS['memo_meta'] = [];
	$GLOBALS['memo_salt'] = 'synthetic-site-secret';
	$GLOBALS['memo_catalogue_revision'] = null;
	$GLOBALS['memo_applicable'] = $applicable;
	$GLOBALS['memo_values'] = $values;
	$GLOBALS['memo_settings'] = [ 'enabled' => true, 'apply_to_existing' => true, 'required_fields' => [ 'profile.optional' ] ];
}
$marker = IARF_Profile_Completion_Service::MARKER;
$memo = IARF_Profile_Completion_Service::COMPLETE_MEMO;

// A complete member is remembered: the next request answers from the memo, without compiling the form again.
memo_reset( [ 'profile.optional' => 'Filled' ] );
memo_assert( false === memo_request( $gate ), 'a complete member is not gated' );
$evaluations = $validator->evaluations;
memo_assert( 1 === $evaluations && '' !== get_user_meta( 31, $memo, true ), 'the first answer is judged once and remembered' );
memo_assert( false === memo_request( $gate ) && $evaluations === $validator->evaluations, 'the next request answers from the memo' );

// A required value emptied by a profile write blocks at once, though the member was complete a moment ago.
$GLOBALS['memo_values']['profile.optional'] = '';
memo_assert( true === memo_request( $gate ) && '1' === get_user_meta( 31, $marker, true ), 'a required value emptied by a profile write blocks the member at once' );
memo_assert( $evaluations + 1 === $validator->evaluations, 'and the form is judged again' );

// Completing the profile clears the marker, and the member is complete again.
$GLOBALS['memo_values']['profile.optional'] = 'Filled';
delete_user_meta( 31, $marker );
memo_assert( false === memo_request( $gate ) && '' === get_user_meta( 31, $marker, true ), 'a value written back lets the member through again' );

// A required field added to the configuration blocks at once, when it is empty.
$GLOBALS['memo_settings']['required_fields'] = [ 'profile.optional', 'profile.country' ];
$GLOBALS['memo_values']['profile.country'] = '';
memo_assert( true === memo_request( $gate ) && '1' === get_user_meta( 31, $marker, true ), 'a newly required empty field blocks the member at once' );
delete_user_meta( 31, $marker );
$GLOBALS['memo_values']['profile.country'] = 'Ireland';
$GLOBALS['memo_settings']['required_fields'] = [ 'profile.optional' ];

// A member whose type makes a required field apply to them is blocked at once, though the field was not asked of them.
memo_reset( [ 'profile.optional' => '' ], false );
memo_assert( false === memo_request( $gate ), 'a field that does not apply to the member is not asked for' );
$GLOBALS['memo_applicable'] = true;
memo_assert( true === memo_request( $gate ), 'a member whose type makes the empty field apply is blocked at once' );

// A changed catalogue is judged again, and the member's answer follows it.
memo_reset( [ 'profile.optional' => 'Filled' ] );
memo_assert( false === memo_request( $gate ), 'the member is complete before the catalogue changes' );
$before = $validator->evaluations;
$GLOBALS['memo_catalogue_revision'] = str_repeat( 'e', 64 );
memo_assert( false === memo_request( $gate ) && $before + 1 === $validator->evaluations, 'a changed catalogue is judged again' );

// Without a site secret nothing is remembered, so every request judges the form.
memo_reset( [ 'profile.optional' => 'Filled' ] );
$GLOBALS['memo_salt'] = '';
$before = $validator->evaluations;
memo_assert( false === memo_request( $gate ) && false === memo_request( $gate ), 'without a site secret the member is still answered' );
memo_assert( '' === get_user_meta( 31, $memo, true ) && $before + 2 === $validator->evaluations, 'and nothing is remembered without one' );

printf( "Profile completion memo fixtures passed (%d assertions).\n", $memo_assertions );
