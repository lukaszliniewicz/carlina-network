<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/fixtures/wp/' );

final class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( string $code = '', string $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function get_current_user_id(): int { return 10; }
function get_avatar_url( $user_id ): string { return 'https://example.test/avatar/' . absint( $user_id ); }

$GLOBALS['lms_global_users'] = [
    10 => (object) [ 'ID' => 10, 'display_name' => 'Admin', 'user_email' => 'admin@example.test' ],
    20 => (object) [ 'ID' => 20, 'display_name' => 'Legacy author', 'user_email' => 'legacy@example.test' ],
    30 => (object) [ 'ID' => 30, 'display_name' => 'Candidate', 'user_email' => 'candidate@example.test' ],
];
$GLOBALS['lms_global_admins'] = [ 10 => true ];
$GLOBALS['lms_global_meta'] = [
    20 => [ 'iarf_lms_instructor' => '1' ],
];
$GLOBALS['lms_global_audit'] = [];
$GLOBALS['lms_global_audit_should_fail'] = false;
$GLOBALS['lms_global_filters'] = [];

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ): void {
    $GLOBALS['lms_global_filters'][ $tag ][ $priority ][] = [ $callback, $accepted_args ];
}

function get_userdata( $user_id ) {
    return $GLOBALS['lms_global_users'][(int) $user_id] ?? null;
}

function user_can( $user, $capability ): bool {
    $user_id = is_object( $user ) ? (int) ( $user->ID ?? 0 ) : (int) $user;
    return 'manage_options' === $capability && ! empty( $GLOBALS['lms_global_admins'][ $user_id ] );
}

function get_user_meta( $user_id, $key, $single = true ) {
    unset( $single );
    return $GLOBALS['lms_global_meta'][(int) $user_id][$key] ?? '';
}

function update_user_meta( $user_id, $key, $value ): bool {
    $GLOBALS['lms_global_meta'][(int) $user_id][$key] = (string) $value;
    return true;
}

function delete_user_meta( $user_id, $key ): bool {
    unset( $GLOBALS['lms_global_meta'][(int) $user_id][$key] );
    return true;
}

function get_users( array $args = [] ): array {
    $users = array_values( $GLOBALS['lms_global_users'] );
    $query = strtolower( trim( (string) ( $args['search'] ?? '' ), '*' ) );
    if ( '' !== $query ) {
        $users = array_values( array_filter( $users, static function ( $user ) use ( $query ): bool {
            return false !== strpos( strtolower( (string) $user->display_name ), $query )
                || false !== strpos( strtolower( (string) $user->user_email ), $query );
        } ) );
    }
    $meta_query = (array) ( $args['meta_query'] ?? [] );
    $relation = strtoupper( (string) ( $meta_query['relation'] ?? 'AND' ) );
    $clauses = array_values( array_filter( $meta_query, 'is_array' ) );
    if ( $clauses ) {
        $users = array_values( array_filter( $users, static function ( $user ) use ( $clauses, $relation ): bool {
            $matches = [];
            foreach ( $clauses as $clause ) {
                $present = array_key_exists( $clause['key'], $GLOBALS['lms_global_meta'][(int) $user->ID] ?? [] );
                $matches[] = 'NOT EXISTS' === ( $clause['compare'] ?? '' )
                    ? ! $present
                    : $present && (string) ( $GLOBALS['lms_global_meta'][(int) $user->ID][ $clause['key'] ] ?? '' ) === (string) ( $clause['value'] ?? '' );
            }
            return 'OR' === $relation ? in_array( true, $matches, true ) : ! in_array( false, $matches, true );
        } ) );
    }
    usort( $users, static fn ( $left, $right ): int => strcmp( $left->display_name, $right->display_name ) );
    return array_slice( $users, (int) ( $args['offset'] ?? 0 ), (int) ( $args['number'] ?? count( $users ) ) );
}

final class IARF_LMS_Learning_Audit_Service {
    public static function record( ...$args ): bool {
        if ( $GLOBALS['lms_global_audit_should_fail'] ) return false;
        $GLOBALS['lms_global_audit'][] = $args;
        return true;
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-global-authorization-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';

function assert_lms_global_authorization( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS global authorization test failed: {$message}\n" );
        exit( 1 );
    }
}

$service = new IARF_LMS_Global_Authorization_Service();
$GLOBALS['lms_global_meta'][30]['iarf_lms_course_author'] = '1';
$capability_filter = $GLOBALS['lms_global_filters']['user_has_cap'][10][0][0];
$projected_caps = $capability_filter(
    [],
    [ 'iarf_manage_lms_courses' ],
    [ 'iarf_manage_lms_courses' ],
    get_userdata( 30 )
);
assert_lms_global_authorization( ! empty( $projected_caps['iarf_manage_lms_courses'] ), 'canonical entitlement projects to the formal capability' );
unset( $GLOBALS['lms_global_meta'][30]['iarf_lms_course_author'] );

$grants = $service->list_grants();
assert_lms_global_authorization( 1 === count( $grants ) && 20 === $grants[0]['id'], 'legacy grants remain visible' );
assert_lms_global_authorization( 'legacy' === $grants[0]['grant_source'], 'legacy grant source is explained' );

$candidates = $service->list_candidates();
assert_lms_global_authorization( 1 === count( $candidates ) && 30 === $candidates[0]['id'], 'candidates exclude legacy grants and admins' );

$forbidden = $service->grant( 30, 30 );
assert_lms_global_authorization( is_wp_error( $forbidden ) && 'forbidden' === $forbidden->get_error_code(), 'non-admin cannot grant access' );

$granted = $service->grant( 30, 10, 'Editorial onboarding' );
assert_lms_global_authorization( is_array( $granted ) && true === $granted['changed'], 'admin grant succeeds' );
assert_lms_global_authorization( '1' === get_user_meta( 30, 'iarf_lms_course_author', true ), 'canonical grant marker is written' );
assert_lms_global_authorization( '1' === get_user_meta( 30, 'iarf_lms_instructor', true ), 'legacy grant marker remains compatible' );
assert_lms_global_authorization( 1 === count( $GLOBALS['lms_global_audit'] ), 'grant has one durable audit event' );

$replayed = $service->grant( 30, 10 );
assert_lms_global_authorization( is_array( $replayed ) && false === $replayed['changed'] && true === $replayed['idempotent'], 'grant replay is idempotent' );
assert_lms_global_authorization( 1 === count( $GLOBALS['lms_global_audit'] ), 'grant replay does not duplicate audit' );

$revoked = $service->revoke( 30, 10, 'Role changed' );
assert_lms_global_authorization( is_array( $revoked ) && true === $revoked['changed'], 'admin revoke succeeds' );
assert_lms_global_authorization( '' === get_user_meta( 30, 'iarf_lms_course_author', true ) && '' === get_user_meta( 30, 'iarf_lms_instructor', true ), 'revoke removes both markers' );
assert_lms_global_authorization( 2 === count( $GLOBALS['lms_global_audit'] ), 'revoke has one durable audit event' );

$GLOBALS['lms_global_audit_should_fail'] = true;
$failed = $service->grant( 30, 10 );
assert_lms_global_authorization( is_wp_error( $failed ) && 'authorization_audit_failed' === $failed->get_error_code(), 'audit failure blocks grant' );
assert_lms_global_authorization( '' === get_user_meta( 30, 'iarf_lms_course_author', true ) && '' === get_user_meta( 30, 'iarf_lms_instructor', true ), 'audit failure restores entitlement state' );

echo "LMS global authorization test passed.\n";
