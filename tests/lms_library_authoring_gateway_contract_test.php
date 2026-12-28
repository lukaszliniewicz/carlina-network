<?php

declare(strict_types=1);

$root    = dirname( __DIR__ );
$gateway = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-authoring-gateway.php' );
$loader  = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-loader.php' );
if ( false === $gateway || false === $loader ) {
	exit( 1 );
}
$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS Library authoring gateway contract failed: {$message}\n" );
		exit( 1 );
	} };
foreach ( array( 'final class IARF_LMS_Library_Authoring_Gateway', 'CONTRACT_VERSION = 1', 'preflight_media_upload', 'authorize_working_media_read', 'inspect_library_reference_deletion', 'validate_recoverable_upload_claim', 'authorize_library_operation', "'lms_item_create'", "'lms_item_group_hardening_bypass'", "'lms_staged_media_claim'", "'lms_localization_publish'", "'legacy_global_lms_authoring'", "'iarf_lms_media_sources'", "'iarf_lms_course_revisions'" ) as $needle ) {
	$assert( str_contains( $gateway, $needle ), "missing {$needle}" );
}
$assert( ! preg_match( '/\$wpdb->(?:insert|update|delete)\s*\(/', $gateway ), 'authoring gateway must remain read-only' );
$assert( ! preg_match( '/(?:file_put_contents|fopen|wp_remote_|curl_|error_log|add_action|register_rest_route)\s*\(/', $gateway ), 'authoring gateway must not own provider, filesystem, log, or hook side effects' );
$assert( strpos( $loader, 'services/class-library-authoring-gateway.php' ) > strpos( $loader, 'services/class-localization-service.php' ) && strpos( $loader, 'services/class-library-authoring-gateway.php' ) > strpos( $loader, 'services/class-publication-service.php' ) && strpos( $loader, 'services/class-library-authoring-gateway.php' ) < strpos( $loader, 'api/class-lms-api-controller.php' ), 'authoring gateway load boundary is wrong' );
echo "LMS Library authoring gateway contract test passed.\n";
