<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['lms_identity_users'] = array( 7 => (object) array( 'ID' => 7 ) );
$GLOBALS['lms_identity_global_allowed'] = true;
$GLOBALS['lms_identity_course_allowed'] = true;
$GLOBALS['lms_identity_throw'] = false;

function get_userdata( $user_id ) {
	return $GLOBALS['lms_identity_users'][ (int) $user_id ] ?? null;
}

function iarf_user_can_manage_lms_courses( $user_id = 0 ) {
	if ( $GLOBALS['lms_identity_throw'] ) throw new RuntimeException( 'global policy failed' );
	return $GLOBALS['lms_identity_global_allowed'] && 7 === (int) $user_id;
}

final class IARF_LMS_Library_Authoring_Gateway {
	public static $version = 1;
	public static $readiness = array( 'ready' => true );
	public static $throw = false;

	public static function contract_version() {
		return self::$version;
	}

	public static function readiness() {
		if ( self::$throw ) throw new RuntimeException( 'authoring readiness failed' );
		return self::$readiness;
	}
}

final class IARF_LMS_Access_Policy {
	public static $allowed = true;
	public static $throw = false;

	public static function can_manage_course_id( $course_id, $actor_id = null ) {
		if ( self::$throw ) throw new RuntimeException( 'course policy failed' );
		return self::$allowed && 41 === (int) $course_id && 7 === (int) $actor_id;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-author-identity-gateway.php';

function lms_library_identity_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS Library author identity contract test failed: {$message}\n" );
		exit( 1 );
	}
}

lms_library_identity_assert(
	IARF_LMS_Library_Author_Identity_Gateway::readiness() === array( 'contract_version' => 1, 'ready' => true ),
	'readiness must expose only the version and ready flag'
);
lms_library_identity_assert(
	IARF_LMS_Library_Author_Identity_Gateway::authorize( 0, 7 ) === array( 'contract_version' => 1, 'decision' => 'allow', 'course_id' => 0, 'actor_id' => 7 ),
	'global authoring authority did not use the explicit actor'
);
lms_library_identity_assert(
	IARF_LMS_Library_Author_Identity_Gateway::authorize( 41, 7 ) === array( 'contract_version' => 1, 'decision' => 'allow', 'course_id' => 41, 'actor_id' => 7 ),
	'course authority did not use the course policy'
);

$GLOBALS['lms_identity_users'][8] = (object) array( 'ID' => 8 );
$GLOBALS['lms_identity_global_allowed'] = false;
lms_library_identity_assert( IARF_LMS_Library_Author_Identity_Gateway::authorize( 0, 8 )['decision'] === 'deny', 'unauthorized global actors must be denied' );
lms_library_identity_assert( IARF_LMS_Library_Author_Identity_Gateway::authorize( 0, 99 )['decision'] === 'deny', 'nonexistent actors must be denied' );

IARF_LMS_Library_Authoring_Gateway::$readiness = array( 'ready' => false );
lms_library_identity_assert( IARF_LMS_Library_Author_Identity_Gateway::authorize( 0, 7 )['decision'] === 'unavailable', 'unready authoring authority must not grant identity authority' );

IARF_LMS_Library_Authoring_Gateway::$readiness = array( 'ready' => true );
IARF_LMS_Library_Authoring_Gateway::$throw = true;
lms_library_identity_assert( IARF_LMS_Library_Author_Identity_Gateway::authorize( 0, 7 )['decision'] === 'unavailable', 'throwing readiness must fail closed' );

echo "LMS Library author identity contract test passed.\n";
