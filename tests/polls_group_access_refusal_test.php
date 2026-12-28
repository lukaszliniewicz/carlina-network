<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

final class Polls_Refusal_Request implements ArrayAccess {
    public function __construct( private array $values ) {}
    public function offsetExists( mixed $offset ): bool { return isset( $this->values[ $offset ] ); }
    public function offsetGet( mixed $offset ): mixed { return $this->values[ $offset ] ?? null; }
    public function offsetSet( mixed $offset, mixed $value ): void {}
    public function offsetUnset( mixed $offset ): void {}
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function current_user_can( string $capability ): bool { return $capability === 'manage_options' && ! empty( $GLOBALS['polls_refusal_admin'] ); }
function is_super_admin( $user_id = 0 ): bool { return false; }
function get_current_user_id(): int { return (int) ( $GLOBALS['polls_refusal_viewer'] ?? 0 ); }
function groups_get_group( array $args ) { return $GLOBALS['polls_refusal_groups'][ (int) $args['group_id'] ] ?? (object) [ 'id' => 0 ]; }
function groups_is_user_member( int $user_id, int $group_id ): bool { return ! empty( $GLOBALS['polls_refusal_roles'][ $user_id . ':' . $group_id ]['member'] ); }
function groups_is_user_admin( int $user_id, int $group_id ): bool { return ! empty( $GLOBALS['polls_refusal_roles'][ $user_id . ':' . $group_id ]['admin'] ); }
function groups_is_user_mod( int $user_id, int $group_id ): bool { return ! empty( $GLOBALS['polls_refusal_roles'][ $user_id . ':' . $group_id ]['mod'] ); }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/group-access.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-polls-controller.php';

function polls_refusal_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Poll access refusal check failed: {$message}\n" );
        exit( 1 );
    }
}

function polls_refusal_same( $answer, WP_Error $missing ): bool {
    return $answer instanceof WP_Error
        && $answer->get_error_code() === $missing->get_error_code()
        && $answer->get_error_message() === $missing->get_error_message()
        && $answer->get_error_data() === $missing->get_error_data();
}

$GLOBALS['polls_refusal_groups'] = [
    10 => (object) [ 'id' => 10, 'status' => 'public' ],
    11 => (object) [ 'id' => 11, 'status' => 'private' ],
];
$GLOBALS['polls_refusal_roles'] = [
    '6:11' => [ 'member' => true ],
    '7:11' => [ 'mod' => true ],
];

$controller = ( new ReflectionClass( IARF_Polls_Controller::class ) )->newInstanceWithoutConstructor();
$check      = static fn( int $group_id ) => $controller->check_group_access( new Polls_Refusal_Request( [ 'id' => $group_id ] ) );

$missing = $check( 99 );
polls_refusal_assert( $missing instanceof WP_Error && 404 === ( $missing->get_error_data()['status'] ?? null ), 'a missing group is answered with a 404' );

$GLOBALS['polls_refusal_viewer'] = 0;
polls_refusal_assert( polls_refusal_same( $check( 11 ), $missing ), 'a signed-out visitor gets for a private group the answer a missing group gets' );

$GLOBALS['polls_refusal_viewer'] = 5;
polls_refusal_assert( polls_refusal_same( $check( 11 ), $missing ), 'an outsider gets for a private group the answer a missing group gets' );
polls_refusal_assert( true === $check( 10 ), 'anyone may read the polls of a public group' );

$GLOBALS['polls_refusal_viewer'] = 6;
polls_refusal_assert( true === $check( 11 ), 'a member may read the polls of a private group' );

$GLOBALS['polls_refusal_viewer'] = 7;
polls_refusal_assert( true === $check( 11 ), 'a moderator may read the polls of a private group' );

echo "Poll access refusal checks passed.\n";
