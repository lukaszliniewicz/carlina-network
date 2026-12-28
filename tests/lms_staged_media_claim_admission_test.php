<?php
declare(strict_types=1);

/**
 * A staged Library upload that the Library names is taken into an item by its uploader, an editor, or someone who
 * can manage the course the Library names for it. Without a named version, the global course-author answer stays
 * as it was. The gateway runs for real; the course policy, the editor check and the Library version row are stubbed.
 */

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct( public string $code, public string $message = '' ) {}
}

$GLOBALS['admission_user'] = 0;
function get_current_user_id(): int {
    return (int) $GLOBALS['admission_user'];
}
function free_library_is_editor_or_admin( $user_id ): bool {
    return 10 === (int) $user_id;
}
function iarf_user_can_manage_lms_courses( $user_id ): bool {
    return in_array( (int) $user_id, [ 7, 8 ], true );
}

final class IARF_LMS_Access_Policy {
    /** @var array<int,int[]> Managers by course ID. */
    public static array $managers = [ 41 => [ 9 ] ];

    public static function course( $course_id ) {
        return 41 === (int) $course_id ? (object) [ 'id' => 41 ] : null;
    }

    public static function can_manage( $course, $user_id ): bool {
        return in_array( (int) $user_id, self::$managers[ (int) $course->id ] ?? [], true );
    }
}

final class Admission_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var array<int,int> The uploader of each staged Library version. */
    public array $versions = [ 501 => 7, 502 => 8 ];

    public function prepare( $query, ...$args ) {
        $values = ( 1 === count( $args ) && is_array( $args[0] ) ) ? $args[0] : $args;
        return (string) preg_replace_callback( '/%[id]/', static function () use ( &$values ) {
            return (string) array_shift( $values );
        }, $query );
    }

    public function get_row( $query ) {
        if ( ! str_contains( $query, 'free_library_item_versions' ) ) {
            return null;
        }
        preg_match( '/id = (\d+)/', $query, $match );
        $id = (int) ( $match[1] ?? 0 );
        return array_key_exists( $id, $this->versions ) ? (object) [ 'id' => $id, 'author_id' => $this->versions[ $id ] ] : null;
    }
}

function admission_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}

$GLOBALS['wpdb'] = new Admission_DB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-authoring-gateway.php';

// The gateway's own schema and service readiness is not under test here; the claim rule is.
$readiness = new ReflectionProperty( IARF_LMS_Library_Authoring_Gateway::class, 'readiness_cache' );
$readiness->setAccessible( true );
$readiness->setValue( null, [ 'ready' => true, 'status' => 'ready' ] );

function admission_decision( int $user_id, array $context ): array {
    return IARF_LMS_Library_Authoring_Gateway::authorize_library_operation( 'lms_staged_media_claim', $user_id, $context );
}

// Version 501 belongs to user 7, and course 41 is managed by user 9.
$uploader = admission_decision( 7, [ 'version_id' => 501, 'course_id' => 41 ] );
admission_assert( 'allow' === $uploader['decision'] && 'staged_media_claim' === $uploader['reason'], 'the uploader may take their own staged version' );
admission_assert( 'allow' === admission_decision( 9, [ 'version_id' => 501, 'course_id' => 41 ] )['decision'], 'a manager of the named course may take its staged version' );
admission_assert( 'allow' === admission_decision( 10, [ 'version_id' => 501, 'course_id' => 41 ] )['decision'], 'an editor may take a staged version' );

$other_author = admission_decision( 8, [ 'version_id' => 501, 'course_id' => 41 ] );
admission_assert( 'deny' === $other_author['decision'] && 'policy_denied' === $other_author['reason'], 'another course author may take someone else\'s staged version' );
admission_assert( 'deny' === admission_decision( 8, [ 'version_id' => 501 ] )['decision'], 'a course author who did not upload a staged version may not take it without a named course' );
admission_assert( 'deny' === admission_decision( 8, [ 'version_id' => 501, 'course_id' => 42 ] )['decision'], 'a named course the actor does not manage does not open someone else\'s staged version' );
admission_assert( 'deny' === admission_decision( 8, [ 'version_id' => 999, 'course_id' => 41 ] )['decision'], 'a version that cannot be read is refused' );
admission_assert( 'allow' === admission_decision( 8, [ 'version_id' => 502, 'course_id' => 41 ] )['decision'], 'a course author may take their own staged version' );

// Without a named version, the answer is the global course-author mark, as before.
$legacy = IARF_LMS_Library_Authoring_Gateway::authorize_library_operation( 'lms_staged_media_claim', 8 );
admission_assert( 'allow' === $legacy['decision'] && 'legacy_global_lms_authoring' === $legacy['reason'], 'an unnamed staged claim still answers as the global course-author mark' );
admission_assert( 'allow' === admission_decision( 8, [ 'course_id' => 41 ] )['decision'], 'a context without a version still answers as before' );
admission_assert( 'deny' === IARF_LMS_Library_Authoring_Gateway::authorize_library_operation( 'lms_staged_media_claim', 11 )['decision'], 'a non-author may not take a staged version' );

echo "LMS staged media claim admission test passed.\n";
