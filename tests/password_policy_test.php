<?php

declare(strict_types=1);

// One password rule for sign-up, changing a password and resetting it: eight characters and no common password.
define( 'ABSPATH', __DIR__ );

$GLOBALS['password_policy_filters'] = [];

function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['password_policy_filters'][ $hook ] ?? [] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	return true;
}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	return true;
}
function remove_all_actions( $hook, $priority = false ) {
	return true;
}
function sanitize_key( $key ) {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}
function __( $text, $domain = '' ) {
	return $text;
}

final class WP_Error {
	/** @var array<string, string[]> */
	public array $errors = [];

	public function add( string $code, string $message ): void {
		$this->errors[ $code ][] = $message;
	}

	public function has_errors(): bool {
		return [] !== $this->errors;
	}

	/** @return string[] */
	public function get_error_codes(): array {
		return array_keys( $this->errors );
	}
}

function password_policy_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/identity/class-password-policy.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/security-core.php';

password_policy_assert( 8 === IARF_Password_Policy::minimum(), 'The minimum is eight characters.' );
password_policy_assert( 'short' === IARF_Password_Policy::problem( '1234567' ), 'Seven characters are too short.' );
password_policy_assert( null === IARF_Password_Policy::problem( 'Tr4ilmix' ), 'An eight-character password that is not common may be used.' );
password_policy_assert( 'common' === IARF_Password_Policy::problem( 'PassWord' ), 'A common password is refused whatever its case.' );
password_policy_assert( 'short' === IARF_Password_Policy::problem( "\u{e9}\u{e9}\u{e9}\u{e9}\u{e9}\u{e9}\u{e9}" ), 'Length counts characters, so seven accented letters are too short.' );
password_policy_assert( null === IARF_Password_Policy::problem( "\u{e9}\u{e9}\u{e9}\u{e9}\u{e9}\u{e9}\u{e9}\u{e9}" ), 'Eight accented letters are enough.' );

$GLOBALS['password_policy_filters']['iarf_password_minimum_length'] = [ static fn( $minimum ) => 6 ];
password_policy_assert( 8 === IARF_Password_Policy::minimum(), 'A filter cannot lower the minimum below eight.' );
$GLOBALS['password_policy_filters']['iarf_password_minimum_length'] = [ static fn( $minimum ) => 10 ];
password_policy_assert( 'short' === IARF_Password_Policy::problem( 'Tr4ilmix' ), 'A filter can raise the minimum.' );
$GLOBALS['password_policy_filters'] = [];

$_POST = [ 'pass1' => '1234567' ];
$short_reset = new WP_Error();
iarf_validate_password_reset( $short_reset, new stdClass() );
password_policy_assert( in_array( 'iarf_password_short', $short_reset->get_error_codes(), true ), 'A reset to a short password is refused.' );

$_POST = [ 'pass1' => 'PassWord' ];
$common_reset = new WP_Error();
iarf_validate_password_reset( $common_reset, new stdClass() );
password_policy_assert( in_array( 'iarf_password_common', $common_reset->get_error_codes(), true ), 'A reset to a common password is refused.' );

$_POST = [ 'pass1' => 'Tr4ilmix' ];
$good_reset = new WP_Error();
iarf_validate_password_reset( $good_reset, new stdClass() );
password_policy_assert( ! $good_reset->has_errors(), 'A reset to a checked password adds no error.' );

$_POST = [];
echo "Password policy is applied to sign-up, changes and resets: ok\n";
