<?php
/**
 * Inviting or adding several people in one request. Each person is answered on their own, in the order they were
 * named, with their name and, when refused, the code of the refusal. A person named twice is handled once, so one
 * invitation is never sent twice. The real group service runs, with the single-person methods recorded.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName -- Established CLI fixture naming.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

const BULK_GROUP = 35;
const BULK_ACTOR = 9;

$GLOBALS['failures'] = [];

final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = 'default' ): string { return $text; }
function add_action( ...$args ): bool { return true; }
function add_filter( ...$args ): bool { return true; }
function sanitize_key( string $key ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function sanitize_hex_color( string $color ): string { return preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ? $color : ''; }
function remove_accents( string $text ): string { return $text; }
function get_current_user_id(): int { return BULK_ACTOR; }
function groups_get_group( array $args ): object {
	return (object) [ 'id' => (int) $args['group_id'], 'name' => 'Choir', 'status' => 'public', 'slug' => 'choir' ];
}
function bp_core_get_user_displayname( $user_id ) {
	return [ 11 => 'Ana', 12 => 'Ben', 13 => 'Chi', 14 => 'Dan' ][ (int) $user_id ] ?? false;
}

function iarf_user_is_approved( $user_id ) { return 14 !== (int) $user_id; }
function get_userdata( $user_id ) { return in_array( (int) $user_id, [ 11, 12, 13, 14 ], true ) ? (object) [ 'ID' => (int) $user_id ] : false; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

/** The real service, with the two single-person methods recorded and answered from a table. */
final class Recording_Group_Service extends IARF_Group_Service {
	public array $invites = [];
	public array $adds = [];
	public array $answers = [];

	public function send_invite( $group_id, $user_id, $inviter_id ) {
		$this->invites[] = [ $group_id, $user_id, $inviter_id ];
		return $this->answers[ 'invite' . $user_id ] ?? [ 'success' => true ];
	}

	public function add_member_direct( $group_id, $user_id, $inviter_id ) {
		$this->adds[] = [ $group_id, $user_id, $inviter_id ];
		return $this->answers[ 'add' . $user_id ] ?? [ 'success' => true ];
	}
}

/** Every expectation is checked, so one run shows every outcome that differs. */
function bulk_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		$GLOBALS['failures'][] = $message;
	}
}

$service = new Recording_Group_Service();

// Each named person is invited once, in order; a repeated person, a zero and a negative id are not invited at all.
$result = $service->invite_members( BULK_GROUP, [ 11, 12, 11, 0, -4, '12' ], BULK_ACTOR );
bulk_assert(
	[ [ BULK_GROUP, 11, BULK_ACTOR ], [ BULK_GROUP, 12, BULK_ACTOR ] ] === $service->invites,
	'each person is invited once, in the order named: ' . json_encode( $service->invites )
);
bulk_assert(
	[ 11, 12 ] === array_column( $result['results'], 'user_id' ),
	'the answer has one entry per person, in the order named'
);
bulk_assert(
	[ true, true ] === array_column( $result['results'], 'ok' ),
	'people who can be invited are answered as ok'
);
bulk_assert(
	[ 'Ana', 'Ben' ] === array_column( $result['results'], 'name' ),
	'each answer names the person'
);

// A refusal for one person does not stop the people after them, and the refusal says why by its code.
$service->invites = [];
$service->answers = [ 'invite12' => new WP_Error( 'already_member', 'User is already a member', [ 'status' => 400 ] ) ];
$result = $service->invite_members( BULK_GROUP, [ 11, 12, 13 ], BULK_ACTOR );
bulk_assert( 3 === count( $service->invites ), 'a refused person does not stop the people after them' );
bulk_assert(
	[ true, false, true ] === array_column( $result['results'], 'ok' ),
	'only the refused person is answered as not ok'
);
bulk_assert(
	[ null, 'already_member', null ] === array_map( static fn( array $row ) => $row['code'] ?? null, $result['results'] ),
	'a refusal is answered with its error code, and an accepted person with no code'
);
bulk_assert( 'Ben' === $result['results'][1]['name'], 'a refused person is still named' );

// Adding several people directly works the same way.
$service->adds = [];
$service->answers = [ 'add13' => new WP_Error( 'not_found', 'Not found', [ 'status' => 404 ] ) ];
$result = $service->add_members_direct( BULK_GROUP, [ 13, 11, 13 ], BULK_ACTOR );
bulk_assert(
	[ [ BULK_GROUP, 13, BULK_ACTOR ], [ BULK_GROUP, 11, BULK_ACTOR ] ] === $service->adds,
	'each person is added once, in the order named: ' . json_encode( $service->adds )
);
bulk_assert(
	[ 13, 11 ] === array_column( $result['results'], 'user_id' ) && [ false, true ] === array_column( $result['results'], 'ok' ),
	'the add answers one person at a time, with the refusal for the one refused'
);
bulk_assert( 'not_found' === ( $result['results'][0]['code'] ?? null ), 'an added person refused keeps the code of the refusal' );

// A person without an account is refused and never reaches BuddyPress, which would store the row.
$service->adds = [];
$service->answers = [];
$result = $service->add_members_direct( BULK_GROUP, [ 999, 11 ], BULK_ACTOR );
bulk_assert( [ [ BULK_GROUP, 11, BULK_ACTOR ] ] === $service->adds, 'a person without an account is not added' );
bulk_assert( [ 'user_not_found', null ] === array_map( static fn( array $row ) => $row['code'] ?? null, $result['results'] ), 'a person without an account is answered with a code' );

// Whoever may invite could otherwise read the names of applicants and suspended members by their numbers.
$result = $service->invite_members( BULK_GROUP, [ 14, 11 ], BULK_ACTOR );
bulk_assert( [ '', 'Ana' ] === array_column( $result['results'], 'name' ), 'an account that is not an approved member is not named' );

// An empty list asks for nothing.
$service->invites = [];
$result = $service->invite_members( BULK_GROUP, [], BULK_ACTOR );
bulk_assert( [] === $service->invites && [] === $result['results'], 'an empty list invites nobody' );

if ( $GLOBALS['failures'] ) {
	foreach ( $GLOBALS['failures'] as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
	}
	exit( 1 );
}

echo "Bulk invites and adds answer each person once, in order, with the reason for a refusal.\n";
