<?php
/**
 * The shared image importer's text-figure policy (P6, review round 2): a raster
 * figure upload is authorised and tagged exactly like a working course image,
 * with the `text_figure_working` role and private visibility.
 *
 *   php ../tests/lms_page_figure_import_policy_test.php
 */

declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code, $message = '', $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) ); }
function sanitize_mime_type( $value ) { return strtolower( (string) $value ); }
function absint( $value ) { return abs( (int) $value ); }
function user_can( $user_id, $capability ) {
	if ( 'manage_options' === $capability ) return false;
	return in_array( (int) $user_id, $GLOBALS['readers'] ?? array(), true );
}
function apply_filters( $name, $value ) { return $value; }

final class IARF_LMS_Access_Policy {
	public static $workers = array();
	public static function can_work_with_course_id( $course_id, $user_id = null ) {
		return in_array( (int) $user_id, self::$workers, true );
	}
}
final class IARF_LMS_Page_Translation_Service {
	public function allowed_translation_languages( $course_id, $user_id ) {
		return 9 === (int) $user_id ? array( 'de' ) : array();
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-image-import-service.php';

$checks = 0;
function figure_policy_check( $condition, $message ) {
	global $checks;
	if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
	++$checks;
}

$GLOBALS['readers'] = array( 7, 8, 9 );
IARF_LMS_Access_Policy::$workers = array( 7 );
$importer = new IARF_Image_Import_Service();

$policy = $importer->policy( IARF_Image_Import_Service::DESTINATION_PROTECTED, array( 'usage' => 'lms_page_figure', 'course_id' => 5 ), 7 );
figure_policy_check( is_array( $policy )
	&& 'lms_course' === $policy['reference_type']
	&& 5 === $policy['reference_id']
	&& 'text_figure_working' === $policy['role']
	&& 'user_private' === $policy['visibility'], 'the figure raster policy is not a private working course reference' );

$refused = $importer->policy( IARF_Image_Import_Service::DESTINATION_PROTECTED, array( 'usage' => 'lms_page_figure', 'course_id' => 5 ), 8 );
figure_policy_check( is_wp_error( $refused ) && 403 === ( $refused->get_error_data()['status'] ?? null ), 'a non-worker could import a course text figure' );

$translator = $importer->policy( IARF_Image_Import_Service::DESTINATION_PROTECTED, array( 'usage' => 'lms_page_figure', 'course_id' => 5 ), 9 );
figure_policy_check( is_array( $translator ) && 'text_figure_working' === $translator['role'], 'an invitation-granted translator could not import a figure' );

$missing = $importer->policy( IARF_Image_Import_Service::DESTINATION_PROTECTED, array( 'usage' => 'lms_page_figure' ), 7 );
figure_policy_check( is_wp_error( $missing ) && 'image_import_course_required' === $missing->get_error_code(), 'a figure import without a course was accepted' );

$public = $importer->policy( IARF_Image_Import_Service::DESTINATION_PROTECTED, array( 'usage' => 'lms_page_figure', 'course_id' => 5, 'visibility' => 'public' ), 7 );
figure_policy_check( is_wp_error( $public ) && 'image_import_visibility_invalid' === $public->get_error_code(), 'a working figure could be imported public' );

echo "LMS page figure import policy: {$checks} checks passed.\n";
