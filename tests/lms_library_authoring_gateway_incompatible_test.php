<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
function get_option( string $name, $default = false ) {
	return $default; }
final class IARF_LMS_DB_Installer {
	public static function db_version() {
		return '1.13.5'; }
}
final class IARF_LMS_Access_Policy {
	public static function course( $course_id ) {} public static function can_manage( $course, $user_id ) {}
}
// Eight required parameters are incompatible with the v1 seven-argument contract.
final class IARF_LMS_Localization_Service {
	public function assert_media_upload_context( $a, $b, $c, $d, $e, $f, $g, $h ) {}
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-authoring-gateway.php';
$result = IARF_LMS_Library_Authoring_Gateway::readiness();
if ( $result !== array(
	'ready'                => false,
	'status'               => 'incompatible',
	'reason'               => 'service_incompatible',
	'installed_db_version' => '',
	'required_db_version'  => '',
	'contract_version'     => 1,
) ) {
	fwrite( STDERR, "LMS Library authoring incompatible-service test failed.\n" );
	exit( 1 ); }
echo "LMS Library authoring incompatible-service test passed.\n";
