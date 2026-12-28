<?php
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
final class WP_Error {
    private $data;
    public function __construct( $code, $message = '', $data = null ) { $this->data = $data; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function private_admission_check( $value, string $message ): void { if ( ! $value ) throw new RuntimeException( $message ); }
$mode = $argv[1] ?? '';
if ( '--incompatible' === $mode ) {
    final class Free_Library_Course_Resource_Copy_Service {
        public static function describe_source() { return array(); }
        public static function stage_copy() { return array(); }
    }
} elseif ( ! in_array( $mode, array( '--missing', '--throwing-discovery' ), true ) ) {
    final class Free_Library_Course_Resource_Copy_Service {
        public static $descriptor;
        public static $receipt;
        public static bool $throws = false;
        public static function describe_source( $id, array $pins = array() ) {
            if ( self::$throws ) throw new RuntimeException( 'sensitive provider detail' );
            return self::$descriptor;
        }
        public static function stage_copy( $course, $resource, $item, $version ) { return self::$receipt; }
    }
}
require __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-iarf-lms-library-private-resource-admission.php';

if ( '--throwing-discovery' === $mode ) {
    $loader = static function( string $class ): void {
        if ( 'Free_Library_Course_Resource_Copy_Service' === $class ) throw new RuntimeException( 'synthetic optional authority autoload failure' );
    };
    spl_autoload_register( $loader );
    try {
        foreach ( array( IARF_LMS_Library_Private_Resource_Admission::describe( 701 ), IARF_LMS_Library_Private_Resource_Admission::stage_copy( 5, 200, 701, 950 ) ) as $error ) private_admission_check( is_wp_error( $error ) && 503 === $error->get_error_data()['status'], 'throwing authority discovery failed open' );
    } finally {
        spl_autoload_unregister( $loader );
    }
    fwrite( STDOUT, "PASS: throwing private authority discovery fails closed\n" );
    exit;
}
if ( in_array( $mode, array( '--missing', '--incompatible' ), true ) ) {
    $error = IARF_LMS_Library_Private_Resource_Admission::describe( 701 );
    private_admission_check( is_wp_error( $error ) && 503 === $error->get_error_data()['status'], 'missing/incompatible private authority failed open' );
    fwrite( STDOUT, "PASS: optional private copy authority fails closed\n" );
    exit;
}
$good = array( 'item_id' => 701, 'content_access' => 'private', 'versions' => array( array( 'id' => 950 ) ) );
Free_Library_Course_Resource_Copy_Service::$descriptor = $good;
private_admission_check( $good === IARF_LMS_Library_Private_Resource_Admission::describe( 701, array( 950 ) ), 'valid exact private descriptor changed' );
foreach ( array( null, array_replace( $good, array( 'item_id' => '701' ) ), array_replace( $good, array( 'content_access' => 'public' ) ), array_replace( $good, array( 'versions' => array() ) ), array_replace( $good, array( 'versions' => array( array( 'id' => 951 ) ) ) ) ) as $bad ) {
    Free_Library_Course_Resource_Copy_Service::$descriptor = $bad;
    $error = IARF_LMS_Library_Private_Resource_Admission::describe( 701, array( 950 ) );
    private_admission_check( is_wp_error( $error ) && 503 === $error->get_error_data()['status'], 'malformed private descriptor was accepted' );
}
foreach ( array( null, array(), array( 'version_id' => '951' ), array( 'version_id' => 950 ), array( 'version_id' => 951, 'extra' => true ) ) as $bad ) {
    Free_Library_Course_Resource_Copy_Service::$receipt = $bad;
    $error = IARF_LMS_Library_Private_Resource_Admission::stage_copy( 5, 200, 701, 950 );
    private_admission_check( is_wp_error( $error ) && 503 === $error->get_error_data()['status'], 'malformed stage receipt was accepted' );
}
Free_Library_Course_Resource_Copy_Service::$throws = true;
private_admission_check( is_wp_error( IARF_LMS_Library_Private_Resource_Admission::describe( 701 ) ), 'throwing authority was accepted' );
fwrite( STDOUT, "PASS: private copy admission envelopes\n" );
