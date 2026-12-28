<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

class WP_Error {
    public function __construct( public string $code, public string $message ) {}
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-delivery-service.php';

function assert_range( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Media range parser test failed: {$message}\n" );
        exit( 1 );
    }
}

$full = IARF_Media_Delivery_Service::parse_range_header( '', 1000 );
assert_range( $full === [ 'start' => 0, 'length' => 1000, 'partial' => false ], 'an absent range must return the complete representation' );

$first = IARF_Media_Delivery_Service::parse_range_header( 'bytes=0-0', 1000 );
assert_range( $first === [ 'start' => 0, 'length' => 1, 'partial' => true ], 'a one-byte range must be inclusive' );

$open = IARF_Media_Delivery_Service::parse_range_header( 'bytes=900-', 1000 );
assert_range( $open === [ 'start' => 900, 'length' => 100, 'partial' => true ], 'an open range must end at the representation boundary' );

$suffix = IARF_Media_Delivery_Service::parse_range_header( 'bytes=-125', 1000 );
assert_range( $suffix === [ 'start' => 875, 'length' => 125, 'partial' => true ], 'a suffix range must return the requested tail' );

$clamped = IARF_Media_Delivery_Service::parse_range_header( 'bytes=950-1200', 1000 );
assert_range( $clamped === [ 'start' => 950, 'length' => 50, 'partial' => true ], 'an oversized end must be clamped to the representation' );

assert_range( is_wp_error( IARF_Media_Delivery_Service::parse_range_header( 'bytes=1000-', 1000 ) ), 'a start at the representation length must be rejected' );
assert_range( is_wp_error( IARF_Media_Delivery_Service::parse_range_header( 'bytes=10-9', 1000 ) ), 'a reversed range must be rejected' );
assert_range( is_wp_error( IARF_Media_Delivery_Service::parse_range_header( 'bytes=0-1,5-6', 1000 ) ), 'multiple ranges must be rejected explicitly' );
assert_range( is_wp_error( IARF_Media_Delivery_Service::parse_range_header( 'items=0-1', 1000 ) ), 'unsupported range units must be rejected' );
assert_range( is_wp_error( IARF_Media_Delivery_Service::parse_range_header( 'bytes=-1', 0 ) ), 'ranges against an empty object must be rejected' );

echo "Media range parser test passed.\n";
