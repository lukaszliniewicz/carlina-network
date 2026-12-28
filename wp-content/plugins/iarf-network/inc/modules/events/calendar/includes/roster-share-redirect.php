<?php
/**
 * Where an old roster share link leads now: to the app's guest page. Kept free of WordPress calls so
 * that a test can load it on its own.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The guest page for a share token. Only the edit link's query (edit_item and token) comes along.
 */
function iarf_cal_roster_share_path( string $token, array $query = array() ): string {
	$path    = '/network/roster/share/' . rawurlencode( $token ) . '/';
	$allowed = array_intersect_key( $query, array_flip( array( 'edit_item', 'token' ) ) );

	return $allowed ? $path . '?' . http_build_query( $allowed, '', '&', PHP_QUERY_RFC3986 ) : $path;
}
