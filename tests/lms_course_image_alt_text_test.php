<?php

declare(strict_types=1);

/**
 * Course-image delivery alternative text, run on the plugin's own delivery code.
 *
 * Only the WordPress attachment accessors are stubbed. An upload's title is its
 * file name, so the delivered alt text must come from stored alternative text
 * alone; callers fall back to the course or session title.
 */

define( 'ABSPATH', __DIR__ . '/' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-media-service.php';

$GLOBALS['alt_fx'] = array(
	'posts' => array(
		501 => array( 'title' => 'IMG_2031.jpg', 'alt' => '' ),
		502 => array( 'title' => 'cover final 2', 'alt' => 'Two pupils reading in the hall' ),
	),
);

function absint( $value ): int {
	return abs( (int) $value );
}

function get_post_type( $id ) {
	return isset( $GLOBALS['alt_fx']['posts'][ (int) $id ] ) ? 'attachment' : false;
}

function get_post_mime_type( $id ): string {
	return isset( $GLOBALS['alt_fx']['posts'][ (int) $id ] ) ? 'image/jpeg' : '';
}

function get_post_meta( $id, $key = '', $single = false ) {
	return '_wp_attachment_image_alt' === $key ? ( $GLOBALS['alt_fx']['posts'][ (int) $id ]['alt'] ?? '' ) : '';
}

function get_the_title( $id ): string {
	return (string) ( $GLOBALS['alt_fx']['posts'][ (int) $id ]['title'] ?? '' );
}

function wp_get_attachment_metadata( $id ): array {
	return array( 'width' => 864, 'height' => 1184 );
}

function wp_get_attachment_image_src( $id, $size = 'thumbnail' ) {
	return array( 'https://site.test/uploads/' . (int) $id . '.jpg', 864, 1184 );
}

function wp_get_attachment_url( $id ): string {
	return 'https://site.test/uploads/' . (int) $id . '.jpg';
}

function wp_get_attachment_image_srcset( $id, $size = 'thumbnail' ): string {
	return '';
}

function wp_get_attachment_image_sizes( $id, $size = 'thumbnail' ): string {
	return '';
}

function iarf_is_network_app_media_attachment( $id ): bool {
	return false;
}

$failures = array();
$check    = static function ( bool $ok, string $message ) use ( &$failures ): void {
	if ( ! $ok ) {
		$failures[] = $message;
	}
};

$untitled = IARF_LMS_Course_Image_Media_Service::delivery_fields( 501 );
$check( is_array( $untitled ) && '' === $untitled['alt'], 'an upload without stored alternative text was delivered with its file name as alt' );

$described = IARF_LMS_Course_Image_Media_Service::delivery_fields( 502 );
$check( is_array( $described ) && 'Two pupils reading in the hall' === $described['alt'], 'stored alternative text was not delivered' );

if ( $failures ) {
	fwrite( STDERR, "LMS course-image alt text failed:\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}

echo "LMS course-image alt text passed (2 checks).\n";
