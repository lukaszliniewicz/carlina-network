<?php
/**
 * Share link settings projection and write validation through the real LMS
 * settings controller and admin command validator.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) { return $GLOBALS['share_settings_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ): bool {
	$GLOBALS['share_settings_options'][ $name ] = $value;
	$GLOBALS['share_settings_writes'][] = $name;
	return true;
}
function absint( $value ): int { return abs( (int) $value ); }
function rest_ensure_response( $value ) { return $value; }
function wp_kses_post( $value ) { return $value; }

function share_settings_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Share link settings test failed: {$message}\n" );
		exit( 1 );
	}
}
function share_settings_reset( array $options = array() ): void {
	$GLOBALS['share_settings_options'] = array_merge( array(
		'iarf_lms_localization_migration_pending' => '0',
		'iarf_lms_db_version'                     => '1.14.0',
		'iarf_lms_intro_html'                     => 'before',
		'iarf_lms_partner_learning_enabled'       => '0',
	), $options );
	$GLOBALS['share_settings_writes'] = array();
}
function share_settings_submit( array $payload ) {
	$validated = IARF_Admin_Command_Registry::validate_lms_settings( $payload );
	if ( is_wp_error( $validated ) ) return $validated;
	return $GLOBALS['share_settings_controller']->apply_settings_payload( $validated );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-share-link-schema.php';
// The settings answer carries the default organiser from the course service, which these tests do not load.
if ( ! class_exists( 'IARF_Course_Service', false ) ) {
	final class IARF_Course_Service {
		public static function default_organiser_summary(): ?array {
			return null;
		}
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-registry.php';

$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
$GLOBALS['share_settings_controller'] = $controller;

/* Default off and not ready when the schema marker is absent. */
share_settings_reset();
$settings = $controller->get_settings();
share_settings_assert( false === $settings['share_links_ready'], 'schema reports ready without its marker' );
share_settings_assert( false === $settings['share_links_enabled'], 'share links default on without their option or schema' );
share_settings_assert( array() === $GLOBALS['share_settings_writes'], 'reading settings wrote an option' );

/* A stored on flag still projects off while the schema is not ready. */
share_settings_reset( array( 'iarf_lms_share_links_enabled' => '1' ) );
$settings = $controller->get_settings();
share_settings_assert( false === $settings['share_links_ready'] && false === $settings['share_links_enabled'], 'stored on flag bypassed schema readiness' );

/* Ready with no stored option still defaults off. */
share_settings_reset( array( 'iarf_lms_share_links_schema_version' => '1' ) );
$settings = $controller->get_settings();
share_settings_assert( true === $settings['share_links_ready'] && false === $settings['share_links_enabled'], 'ready schema with no option did not default off' );

/* Turning it on when ready stores 1 and projects true. */
$on = share_settings_submit( array( 'share_links_enabled' => true ) );
share_settings_assert( is_array( $on ) && ! empty( $on['success'] ), 'turning share links on failed' );
share_settings_assert( '1' === get_option( 'iarf_lms_share_links_enabled' ), 'turning share links on did not store 1' );
$settings = $controller->get_settings();
share_settings_assert( true === $settings['share_links_enabled'] && true === $settings['share_links_ready'], 'enabled share links did not project on' );

/* Omitting the field leaves the stored value unchanged. */
share_settings_reset( array(
	'iarf_lms_share_links_schema_version' => '1',
	'iarf_lms_share_links_enabled'        => '1',
) );
$omitted = share_settings_submit( array( 'intro_html' => 'changed-without-share-links' ) );
share_settings_assert( is_array( $omitted ) && ! empty( $omitted['success'] ), 'omitting share_links_enabled blocked another setting' );
share_settings_assert( '1' === get_option( 'iarf_lms_share_links_enabled' ) && 'changed-without-share-links' === get_option( 'iarf_lms_intro_html' ), 'omitting share_links_enabled changed it' );
$settings = $controller->get_settings();
share_settings_assert( true === $settings['share_links_enabled'], 'omitted share_links_enabled projected off after another write' );

/* Turning it off stores 0 and projects false. */
$off = share_settings_submit( array( 'share_links_enabled' => false ) );
share_settings_assert( is_array( $off ) && ! empty( $off['success'] ), 'turning share links off failed' );
share_settings_assert( '0' === get_option( 'iarf_lms_share_links_enabled' ), 'turning share links off did not store 0' );
$settings = $controller->get_settings();
share_settings_assert( false === $settings['share_links_enabled'] && true === $settings['share_links_ready'], 'disabled share links did not project off' );

/* Turning it off while not ready is still allowed. */
share_settings_reset( array( 'iarf_lms_share_links_enabled' => '1' ) );
$off_before_schema = share_settings_submit( array( 'share_links_enabled' => false ) );
share_settings_assert( is_array( $off_before_schema ) && '0' === get_option( 'iarf_lms_share_links_enabled' ), 'turning share links off while not ready was blocked' );

/* Turning it on before the schema is ready returns 409 and writes nothing else. */
share_settings_reset();
$blocked = share_settings_submit( array(
	'share_links_enabled'      => true,
	'intro_html'               => 'must-not-be-written',
	'partner_learning_enabled' => true,
) );
share_settings_assert( is_wp_error( $blocked ) && 'share_links_not_ready' === $blocked->get_error_code(), 'not-ready activation did not return share_links_not_ready' );
share_settings_assert( 409 === ( $blocked->get_error_data()['status'] ?? null ), 'not-ready activation did not return HTTP 409' );
share_settings_assert( 'before' === get_option( 'iarf_lms_intro_html' ) && '0' === get_option( 'iarf_lms_partner_learning_enabled' ), 'not-ready activation wrote other payload fields' );
share_settings_assert( array() === $GLOBALS['share_settings_writes'], 'not-ready activation wrote an option' );
$settings = $controller->get_settings();
share_settings_assert( false === $settings['share_links_enabled'] && false === $settings['share_links_ready'], 'not-ready activation changed projection' );

/* Non-boolean values are refused by the admin command validator. */
share_settings_reset( array( 'iarf_lms_share_links_schema_version' => '1' ) );
foreach ( array( 'yes', 1, '1', null ) as $invalid ) {
	$validated = IARF_Admin_Command_Registry::validate_lms_settings( array( 'share_links_enabled' => $invalid ) );
	share_settings_assert( is_wp_error( $validated ) && 'invalid_command_payload' === $validated->get_error_code(), 'non-boolean share_links_enabled was accepted: ' . var_export( $invalid, true ) );
}
share_settings_assert( array() === $GLOBALS['share_settings_writes'], 'invalid share_links_enabled wrote something' );

echo "Share link settings test passed.\n";
