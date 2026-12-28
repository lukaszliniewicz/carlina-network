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
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-authoring-gateway.php';
$result = IARF_LMS_Library_Authoring_Gateway::readiness();
if ( $result !== array(
	'ready'                => false,
	'status'               => 'incompatible',
	'reason'               => 'service_unavailable',
	'installed_db_version' => '',
	'required_db_version'  => '',
	'contract_version'     => 1,
) ) {
	fwrite( STDERR, "LMS Library authoring missing-dependency test failed.\n" );
	exit( 1 ); }
echo "LMS Library authoring missing-dependency test passed.\n";
