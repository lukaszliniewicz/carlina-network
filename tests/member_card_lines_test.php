<?php
/**
 * The chapter line of a group member card is decided on the server. The real card-lines class and the real group
 * member enrichment run over small stand-ins for WordPress and the xprofile reader. Answers are shown as they are
 * stored; a site names the answers that mean something else through a filter, and nothing is matched by its words.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['card_filters'] = [];
$GLOBALS['card_extended'] = [];
$GLOBALS['card_viewer'] = 0;

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

function add_filter( string $hook, callable $callback ): void {
	$GLOBALS['card_filters'][ $hook ][] = $callback;
}

function apply_filters( string $hook, $value, ...$args ) {
	foreach ( $GLOBALS['card_filters'][ $hook ] ?? [] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

function get_current_user_id(): int {
	return (int) $GLOBALS['card_viewer'];
}

function iarf_get_extended_member_data( $user_id, int $viewer_id, $hidden_field_ids = null ): array {
	return $GLOBALS['card_extended'][ (int) $user_id ] ?? [];
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-member-card-lines.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php';

$assertions = 0;
function card_assert( bool $condition, string $name ): void {
	global $assertions;
	$assertions++;
	if ( ! $condition ) {
		throw new RuntimeException( $name );
	}
}

$individual = "Example's individual member";
$hidden = [ 'Example, not a member', 'Example chapter only' ];
$lines = static fn( array $card ): array => array_map( static fn( array $line ): array => [ $line['label'], $line['icon'] ], $card );

// A new site: nothing is configured, so every stored chapter is its own line.
card_assert( [ [ 'Example Chapter', 'users' ] ] === $lines( IARF_Member_Card_Lines::for_chapter( 'Example Chapter' ) ), 'a stored chapter is shown as it is' );
card_assert( [ [ 'Society for Individual Freedom', 'users' ] ] === $lines( IARF_Member_Card_Lines::for_chapter( 'Society for Individual Freedom' ) ), 'a word such as individual is not matched without a rule' );
card_assert( [ [ 'I am not a member and not a chapter', 'users' ] ] === $lines( IARF_Member_Card_Lines::for_chapter( 'I am not a member and not a chapter' ) ), 'a phrase such as not a member is not matched without a rule' );
card_assert( [] === IARF_Member_Card_Lines::for_chapter( false ), 'an unavailable chapter shows nothing' );
card_assert( [] === IARF_Member_Card_Lines::for_chapter( '' ), 'an empty chapter shows nothing' );
card_assert( [] === IARF_Member_Card_Lines::for_chapter( null ), 'a missing chapter shows nothing' );

// A site that names its own answers: the individual answer gets the individual label, the hidden answers show nothing.
add_filter( 'iarf_member_card_rules', static fn( array $rules ): array => [
	'individual' => [ $individual ],
	'hidden'     => $hidden,
] );
card_assert( [ [ 'Individual Member', 'user' ] ] === $lines( IARF_Member_Card_Lines::for_chapter( $individual ) ), 'the configured individual answer shows the individual label' );
card_assert( [] === IARF_Member_Card_Lines::for_chapter( 'Example, not a member' ), 'a configured hidden answer shows nothing' );
card_assert( [ [ 'Example Chapter', 'users' ] ] === $lines( IARF_Member_Card_Lines::for_chapter( 'Example Chapter' ) ), 'other chapters are still shown' );
card_assert( [ [ 'Individual Example Plus', 'users' ] ] === $lines( IARF_Member_Card_Lines::for_chapter( 'Individual Example Plus' ) ), 'a rule matches the whole stored answer, not a part of it' );

// The group endpoint sends the card lines beside the raw answers, which keep their keys.
$GLOBALS['card_extended'] = [
	7 => [ 'country' => 'Example Land', 'chapter' => $individual, 'organisation' => 'Example Org', 'function' => 'Example role', 'bio' => 'A short example.' ],
	8 => [ 'country' => false, 'chapter' => 'Example, not a member', 'organisation' => false, 'function' => false, 'bio' => false ],
	9 => [ 'country' => false, 'chapter' => 'Example Chapter', 'organisation' => 'Example Org', 'function' => false, 'bio' => false ],
];
$enrichment = ( new ReflectionClass( IARF_API_Enrichment::class ) )->newInstanceWithoutConstructor();
$request = new class {
	public function get_param( string $name ) {
		return null;
	}

	public function get_route(): string {
		return '/buddypress/v1/members';
	}
};
$answer = static function ( int $id ) use ( $enrichment, $request ): array {
	return $enrichment->enrich_group_member( new class( [ 'id' => $id, 'name' => 'Example member' ] ) {
		private array $data;

		public function __construct( array $data ) {
			$this->data = $data;
		}

		public function get_data(): array {
			return $this->data;
		}

		public function set_data( array $data ): void {
			$this->data = $data;
		}
	}, $request, null )->get_data();
};

$seven = $answer( 7 );
card_assert( [ [ 'Individual Member', 'user' ] ] === $lines( $seven['iarf_card'] ), 'the group endpoint sends the individual line for the configured answer' );
card_assert( $individual === $seven['iarf_extended']['chapter'], 'the raw chapter answer is sent unchanged' );
card_assert( 'Example Org' === $seven['iarf_extended']['organisation'], 'the raw organisation answer keeps its key' );
$eight = $answer( 8 );
card_assert( [] === $eight['iarf_card'], 'a hidden answer gives an empty card line list' );
$nine = $answer( 9 );
card_assert( [ [ 'Example Chapter', 'users' ] ] === $lines( $nine['iarf_card'] ), 'the group endpoint sends a stored chapter as its own line' );

card_assert( [ [ 'Individual Member', 'user' ] ] === $lines( IARF_Member_Card_Lines::for_chapter( addslashes( $individual ) ) ), 'an individual answer stored with an escaping slash shows the individual label' );
card_assert( [] === IARF_Member_Card_Lines::for_chapter( '  Example, not a member  ' ), 'a hidden answer with surrounding spaces shows nothing' );
card_assert( [ [ "Example's Group", 'users' ] ] === $lines( IARF_Member_Card_Lines::for_chapter( "Example's Group" ) ), 'a stored chapter keeps its stored text' );

echo "member_card_lines_test: {$assertions} assertions passed\n";
