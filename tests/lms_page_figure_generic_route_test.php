<?php
/**
 * The generic image-import route must never carry the course text figure usage
 * (P6, review round 3): that usage is reserved for the figure upload service's
 * direct call, not for any approved member who can reach POST
 * /iarf/v1/media/image-import.
 *
 *   php ../tests/lms_page_figure_generic_route_test.php
 */

declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code, $message = '', $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) ); }
function rest_ensure_response( $value ) { return $value; }
function get_current_user_id() { return 9; }
function current_user_can( $capability ) { return true; }
function iarf_rest_require_approved_user() { return true; }

final class WP_REST_Request {
	private $body;
	public function __construct( $body ) { $this->body = $body; }
	public function get_json_params() { return $this->body; }
}

/** Records every import the generic route would perform. */
final class IARF_Image_Import_Service {
	const DESTINATION_PROTECTED = 'protected';
	const DESTINATION_EDITORIAL = 'editorial';
	const DEFAULT_MAX_BYTES = 8388608;
	public static $imports = array();
	public static $previews = array();
	public function import( $destination, $params, $actor ) {
		self::$imports[] = array( $destination, $params, $actor );
		return array( 'success' => true, 'attachment_id' => 300 );
	}
	public function preview( $destination, $params, $actor ) {
		self::$previews[] = array( $destination, $params, $actor );
		return array( 'success' => true, 'preview' => true );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-image-import-controller.php';

$checks = 0;
function figure_generic_route_check( $condition, $message ) {
	global $checks;
	if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
	++$checks;
}

$figure_usage = array( 'usage' => 'lms_page_figure', 'course_id' => 5, 'content_base64' => 'AAAA' );
$import = IARF_Image_Import_Controller::import_protected( new WP_REST_Request( $figure_usage ) );
figure_generic_route_check( is_wp_error( $import ) && 'image_import_usage_forbidden' === $import->get_error_code() && 403 === ( $import->get_error_data()['status'] ?? null ), 'the generic import route accepted the text-figure usage' );
figure_generic_route_check( array() === IARF_Image_Import_Service::$imports, 'the generic import route reached the importer with the text-figure usage' );

$preview = IARF_Image_Import_Controller::preview_protected( new WP_REST_Request( $figure_usage ) );
figure_generic_route_check( is_wp_error( $preview ) && 'image_import_usage_forbidden' === $preview->get_error_code(), 'the generic preview route accepted the text-figure usage' );
figure_generic_route_check( array() === IARF_Image_Import_Service::$previews, 'the generic preview route reached the importer with the text-figure usage' );

// An ordinary protected usage still reaches the importer.
$ordinary = IARF_Image_Import_Controller::import_protected( new WP_REST_Request( array( 'usage' => 'user_library', 'content_base64' => 'AAAA' ) ) );
figure_generic_route_check( is_array( $ordinary ) && 1 === count( IARF_Image_Import_Service::$imports ) && 'user_library' === IARF_Image_Import_Service::$imports[0][1]['usage'], 'an ordinary protected usage was refused' );

echo "LMS page figure generic route: {$checks} checks passed.\n";
