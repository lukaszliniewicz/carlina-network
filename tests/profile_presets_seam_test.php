<?php
/**
 * The Network ships no profile or directory preset. A site switches one on with the option and supplies it through the
 * filter. Without a supplier the option changes nothing, and an administrator is told.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_data() { return $this->data; }
	}
}

$GLOBALS['preset_seam_options'] = [];
$GLOBALS['preset_seam_hooks']   = [];
$GLOBALS['preset_seam_user_can'] = true;

function __( string $text, string $domain = 'default' ): string {
	return $text;
}
function esc_html__( string $text, string $domain = 'default' ): string {
	return $text;
}
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES );
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function get_option( string $name, $default = false ) {
	return $GLOBALS['preset_seam_options'][ $name ] ?? $default;
}
function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['preset_seam_hooks'][ $tag ][] = $callback;
	return true;
}
function has_filter( string $tag, $callback = false ) {
	return empty( $GLOBALS['preset_seam_hooks'][ $tag ] ) ? false : 10;
}
function apply_filters( string $tag, $value, ...$args ) {
	foreach ( $GLOBALS['preset_seam_hooks'][ $tag ] ?? [] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function add_action( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return true;
}
function current_user_can( string $capability ): bool {
	return $GLOBALS['preset_seam_user_can'];
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-presets.php';

$assertions = 0;
function preset_seam_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$catalogue     = [ 'fields' => [ 'profile.organisation' => [ 'field_key' => 'profile.organisation' ] ] ];
$member_types  = [ [ 'id' => 'member-group', 'label' => 'Member group' ] ];
$notice_text   = 'The profile preset is switched on, but this installation supplies none. Nothing was changed.';

// Switch off: nothing is active, nothing is answered, and no notice is shown.
preset_seam_assert( ! IARF_Profile_Presets::active(), 'a site with the switch off has no active preset' );
preset_seam_assert( null === IARF_Profile_Presets::registration_template( $catalogue ), 'with the switch off no registration template is answered' );
preset_seam_assert( null === IARF_Profile_Presets::directory_composition( $catalogue, $member_types ), 'with the switch off no directory composition is answered' );

// Switch on with nothing supplied: the option changes nothing, and the administrator is told.
$GLOBALS['preset_seam_options'][ IARF_Profile_Presets::OPTION ] = '1';
preset_seam_assert( IARF_Profile_Presets::switched_on(), 'the stored value 1 switches the preset on' );
preset_seam_assert( ! IARF_Profile_Presets::active(), 'a switched-on option without a supplier is not an active preset' );
preset_seam_assert( null === IARF_Profile_Presets::registration_template( $catalogue ), 'without a supplier no registration template is answered' );
preset_seam_assert( null === IARF_Profile_Presets::directory_composition( $catalogue, $member_types ), 'without a supplier no directory composition is answered' );
ob_start();
IARF_Profile_Presets::notice_unsupplied();
$notice = (string) ob_get_clean();
preset_seam_assert( str_contains( $notice, $notice_text ) && str_contains( $notice, 'notice-warning' ), 'an administrator is told that the switched-on preset is not supplied' );
$GLOBALS['preset_seam_user_can'] = false;
ob_start();
IARF_Profile_Presets::notice_unsupplied();
preset_seam_assert( '' === ob_get_clean(), 'a user who cannot manage options is not shown the notice' );
$GLOBALS['preset_seam_user_can'] = true;

// Switch on with a supplier: the request reaches it, and its answers come back as they are.
$requests = [];
add_filter(
	IARF_Profile_Presets::FILTER,
	static function ( $answer, $request ) use ( &$requests ) {
		$requests[] = $request;
		if ( null !== $answer ) {
			return $answer;
		}
		return match ( $request['for'] ) {
			'registration' => [ 'controls' => [ 'example.membership' => [] ] ],
			'directory' => [ 'filters' => [ [ 'field_key' => 'profile.organisation', 'label' => 'Organisation' ] ] ],
			default => null,
		};
	},
	10,
	2
);
preset_seam_assert( IARF_Profile_Presets::active(), 'a switched-on option with a supplier is an active preset' );
ob_start();
IARF_Profile_Presets::notice_unsupplied();
preset_seam_assert( '' === ob_get_clean(), 'with a supplier the notice is not shown' );

$template = IARF_Profile_Presets::registration_template( $catalogue );
preset_seam_assert( [ 'controls' => [ 'example.membership' => [] ] ] === $template, 'the registration template is the supplier\'s answer' );
preset_seam_assert( [ 'for' => 'registration', 'catalogue' => $catalogue ] === $requests[0], 'the registration request carries the catalogue' );

$composition = IARF_Profile_Presets::directory_composition( $catalogue, $member_types );
preset_seam_assert( [ 'filters' => [ [ 'field_key' => 'profile.organisation', 'label' => 'Organisation' ] ] ] === $composition, 'the directory composition is the supplier\'s answer' );
preset_seam_assert( [ 'for' => 'directory', 'catalogue' => $catalogue, 'member_types' => $member_types ] === $requests[1], 'the directory request carries the catalogue and member types' );

// A supplier's error reaches the caller, and an answer that is not a preset is treated as none.
$GLOBALS['preset_seam_hooks'][ IARF_Profile_Presets::FILTER ] = [ static fn( $answer, $request ) => 'registration' === $request['for'] ? new WP_Error( 'registration_values_invalid', 'Check the highlighted registration fields.' ) : 'not a composition' ];
preset_seam_assert( is_wp_error( IARF_Profile_Presets::registration_template( $catalogue ) ), 'an error from the supplier reaches the caller' );
preset_seam_assert( null === IARF_Profile_Presets::directory_composition( $catalogue, $member_types ), 'a directory answer that is not an array is treated as none' );

echo "Profile preset seam test passed ({$assertions} assertions).\n";
