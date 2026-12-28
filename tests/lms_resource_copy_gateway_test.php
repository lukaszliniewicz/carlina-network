<?php
/** Exact read-only copy-target authorization; readiness is a controlled boundary input. */
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
function get_current_user_id(): int { return (int) ( $GLOBALS['copy_gateway_actor'] ?? 7 ); }
final class IARF_LMS_Access_Policy {
    public static bool $manage = true;
    public static bool $missing = false;
    public static bool $fail = false;
    public static $after_manage = null;
    public static function course( $id ) {
        if ( self::$fail ) $GLOBALS['wpdb']->last_error = 'synthetic course lookup error';
        return self::$missing ? null : (object) array( 'id' => $id );
    }
    public static function can_manage( $course, $user ) { if ( is_callable( self::$after_manage ) ) call_user_func( self::$after_manage ); return self::$manage; }
}
final class Copy_Gateway_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $fail = false;
    public $row;
    public $after_lookup = null;
    public int $lookup_calls = 0;
    public function prepare( $sql, ...$args ) { return $sql; }
    public function get_row( $query ) {
        ++$this->lookup_calls;
        if ( is_callable( $this->after_lookup ) ) call_user_func( $this->after_lookup );
        if ( $this->fail ) $this->last_error = 'synthetic target lookup error';
        return $this->row;
    }
}
require __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-library-authoring-gateway.php';
function copy_gateway_check( bool $value, string $message ): void { if ( ! $value ) throw new RuntimeException( $message ); }
function copy_gateway_reset(): void {
    $GLOBALS['copy_gateway_actor'] = 7;
    IARF_LMS_Access_Policy::$after_manage = null;
    $GLOBALS['wpdb'] = new Copy_Gateway_DB();
    $GLOBALS['wpdb']->row = (object) array( 'id' => '200', 'course_id' => '5', 'library_item_id' => '0', 'library_sync_mode' => 'owned' );
    IARF_LMS_Access_Policy::$manage = true;
    IARF_LMS_Access_Policy::$missing = false;
    IARF_LMS_Access_Policy::$fail = false;
    ( new ReflectionProperty( IARF_LMS_Library_Authoring_Gateway::class, 'readiness_cache' ) )->setValue( null, array( 'ready' => true, 'status' => 'ready' ) );
}
function copy_gateway_result( string $decision, string $reason, $user = null ): void {
    $result = IARF_LMS_Library_Authoring_Gateway::authorize_resource_copy( 5, 200, $user );
    copy_gateway_check( array( 'decision' => $decision, 'reason' => $reason, 'course_id' => 5, 'resource_id' => 200, 'contract_version' => 1 ) === $result, 'copy gateway envelope or finite decision/reason differs: ' . json_encode( $result ) );
}
copy_gateway_reset();
copy_gateway_result( 'allow', 'manager_allowed' );
copy_gateway_result( 'deny', 'invalid_request', 8 );
IARF_LMS_Access_Policy::$manage = false;
copy_gateway_result( 'deny', 'manager_required' );
copy_gateway_reset();
IARF_LMS_Access_Policy::$missing = true;
copy_gateway_result( 'deny', 'course_not_found' );
copy_gateway_reset();
$GLOBALS['wpdb']->row = null;
copy_gateway_result( 'deny', 'resource_not_found' );
foreach ( array( array( 'library_item_id' => 701 ), array( 'library_sync_mode' => 'linked' ) ) as $fields ) {
    copy_gateway_reset();
    $GLOBALS['wpdb']->row = (object) array_replace( (array) $GLOBALS['wpdb']->row, $fields );
    copy_gateway_result( 'deny', 'resource_not_owned' );
}
foreach ( array( array( 'course_id' => 6 ), array( 'id' => 201 ) ) as $fields ) {
    copy_gateway_reset();
    $GLOBALS['wpdb']->row = (object) array_replace( (array) $GLOBALS['wpdb']->row, $fields );
    copy_gateway_result( 'unavailable', 'resource_lookup_failed' );
}
copy_gateway_reset();
$GLOBALS['wpdb']->fail = true;
copy_gateway_result( 'unavailable', 'resource_lookup_failed' );
copy_gateway_reset();
IARF_LMS_Access_Policy::$fail = true;
copy_gateway_result( 'unavailable', 'resource_lookup_failed' );
foreach ( array( 'incompatible', 'schema_unready', 'migration_pending', 'degraded' ) as $status ) {
    copy_gateway_reset();
    ( new ReflectionProperty( IARF_LMS_Library_Authoring_Gateway::class, 'readiness_cache' ) )->setValue( null, array( 'ready' => false, 'status' => $status ) );
    copy_gateway_result( 'unavailable', $status );
}

foreach ( array( 'manage_driver', 'manage_actor', 'lookup_driver', 'lookup_actor', 'lookup_driver_error' ) as $fault ) {
    copy_gateway_reset();
    $original = $GLOBALS['wpdb'];
    $swapped = new Copy_Gateway_DB();
    $swapped->row = clone $original->row;
    $callback = static function() use ( $fault, $original, $swapped ): void {
        if ( str_contains( $fault, 'driver' ) ) $GLOBALS['wpdb'] = $swapped;
        else $GLOBALS['copy_gateway_actor'] = 8;
        if ( 'lookup_driver_error' === $fault ) $original->last_error = 'captured driver failed after global replacement';
    };
    if ( str_starts_with( $fault, 'manage' ) ) IARF_LMS_Access_Policy::$after_manage = $callback;
    else $original->after_lookup = $callback;
    copy_gateway_result( 'unavailable', 'lookup_driver_error' === $fault ? 'resource_lookup_failed' : 'authorization_failed' );
    copy_gateway_check( 0 === $swapped->lookup_calls && ( str_starts_with( $fault, 'manage' ) ? 0 : 1 ) === $original->lookup_calls, 'copy lookup used a substituted driver or continued after management drift: ' . $fault );
}
fwrite( STDOUT, "PASS: exact resource copy gateway envelope\n" );
