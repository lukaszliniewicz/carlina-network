<?php
/**
 * The Library checks the shape of the Network's gateways before it trusts them: public, static, and an exact number of
 * parameters. One parameter too many, and it refuses every upload to a course. Here the Library's own code judges the
 * Network's own classes, so neither side is a stand-in.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$library_root = getenv( 'IARF_FREE_LIBRARY_ROOT' );
if ( ! is_string( $library_root ) || '' === $library_root ) {
    fwrite( STDERR, "Library gateway shapes failed: IARF_FREE_LIBRARY_ROOT names no Library checkout.\n" );
    exit( 1 );
}
$library = $library_root . '/free-library/includes/core/';
$network = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
foreach ( [
    $library . 'class-free-library-lms-authoring-adapter.php',
    $library . 'class-free-library-lms-adapter.php',
    $library . 'class-free-library-lms-author-identity-adapter.php',
    $network . 'lms/services/class-library-authoring-gateway.php',
    $network . 'lms/services/class-library-gateway.php',
    $network . 'lms/services/class-library-author-identity-gateway.php',
] as $file ) {
    if ( ! is_readable( $file ) ) {
        fwrite( STDERR, "Library gateway shapes failed: {$file} is not readable.\n" );
        exit( 1 );
    }
    require_once $file;
}

$checks = 0;
function shape_assert( bool $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "Library gateway shapes failed: {$message}\n" );
        exit( 1 );
    }
    $checks++;
}
function call_private( string $class, string $method, array $arguments = [] ) {
    return ( new ReflectionMethod( $class, $method ) )->invokeArgs( null, $arguments );
}

// The database is not the subject here, so the gateway already holds its answer that the tables are in order.
( new ReflectionProperty( 'IARF_LMS_Library_Authoring_Gateway', 'readiness_cache' ) )->setValue( null, [
    'ready'                => true,
    'status'               => 'ready',
    'reason'               => 'ready',
    'installed_db_version' => '1.14.0',
    'required_db_version'  => '1.14.0',
    'contract_version'     => 1,
] );
$state = call_private( 'Free_Library_LMS_Authoring_Adapter', 'gateway_state' );
shape_assert( [ 'ready' => true, 'status' => 'ready' ] === $state, 'the Library does not accept the authoring gateway: ' . json_encode( $state ) );

// Operations the Library checks only when it needs them. Their names and numbers come from the Library's source.
$source = (string) file_get_contents( $library . 'class-free-library-lms-authoring-adapter.php' );
preg_match_all( '/function (\w+)\(|public_static_method\( self::GATEWAY_CLASS, __FUNCTION__, (\d+) \)|optional_gateway_method_state\( self::GATEWAY_CLASS, \'(\w+)\', (\d+) \)/', $source, $found, PREG_SET_ORDER );
$inside = '';
$asked  = 0;
foreach ( $found as $match ) {
    if ( '' !== $match[1] ) {
        $inside = $match[1];
        continue;
    }
    $method = '' !== ( $match[3] ?? '' ) ? $match[3] : $inside;
    $arity  = (int) ( '' !== ( $match[4] ?? '' ) ? $match[4] : $match[2] );
    $asked++;
    shape_assert(
        call_private( 'Free_Library_LMS_Authoring_Adapter', 'public_static_method', [ 'IARF_LMS_Library_Authoring_Gateway', $method, $arity ] ),
        "the Library asks for {$method} with {$arity} parameters"
    );
}
shape_assert( $asked >= 5, "only {$asked} operations were found in the Library's source" );

$source = (string) file_get_contents( $library . 'class-free-library-lms-adapter.php' );
shape_assert( 1 === preg_match( '/function (\w+)\((?:(?!function ).)*?has_exact_media_method\( __FUNCTION__ \)/s', $source, $match ), 'the Library no longer checks the media method' );
shape_assert( call_private( 'Free_Library_LMS_Adapter', 'has_exact_media_method', [ $match[1] ] ), "the Library does not accept {$match[1]}" );
preg_match_all( '/\'(\w+)\'\s*=> array\(\s*\'minimum\' => (\d+),\s*\'maximum\' => (\d+),/', $source, $shapes, PREG_SET_ORDER );
shape_assert( count( $shapes ) >= 3, 'the list of required methods was not found' );
$shapes[] = [ '', 'public_author_courses', '1', '1' ];
foreach ( $shapes as [ , $method, $minimum, $maximum ] ) {
    shape_assert(
        call_private( 'Free_Library_LMS_Adapter', 'has_public_static_method', [ 'IARF_LMS_Library_Gateway', $method, (int) $minimum, (int) $maximum ] ),
        "the Library does not accept {$method}"
    );
}

echo "Library gateway shapes: {$checks} checks passed.\n";
