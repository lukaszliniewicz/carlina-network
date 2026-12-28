<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Gravatar is off across the Network. Its image URLs carry a hash of the
 * member's email address, so every page would tell a third party who is on
 * it. A site that wants Gravatar can return true from the
 * iarf_gravatar_enabled filter.
 *
 * With Gravatar off, an uploaded photo still shows. A member without one gets
 * the local picture of a person, whose URL contains mystery-man, which the
 * clients already treat as "no photo".
 */
if ( ! function_exists( 'iarf_gravatar_enabled' ) ) {
    function iarf_gravatar_enabled() {
        /**
         * Lets a site switch Gravatar pictures back on; they are off across the Network.
         * Return true to allow them, which sends Gravatar a hash of each member's e-mail address.
         */
        return (bool) apply_filters( 'iarf_gravatar_enabled', false );
    }
}

if ( ! function_exists( 'iarf_without_gravatar_addresses' ) ) {
    /**
     * A published course and a calendar entry keep the photo addresses of the day they were stored. One that
     * leads to Gravatar is emptied when the record is read, so its reader sees no photo and no hash.
     *
     * @param mixed $value A stored record, or a list of them.
     * @return mixed The same record without Gravatar pictures. A link to somebody's Gravatar profile stays.
     */
    function iarf_without_gravatar_addresses( $value ) {
        if ( iarf_gravatar_enabled() || ! is_array( $value ) ) return $value;
        array_walk_recursive( $value, static function ( &$item ) {
            if ( is_string( $item ) && preg_match( '#^\s*(?:https?:)?//(?:[a-z0-9-]+\.)*gravatar\.com/avatar/#i', $item ) ) $item = '';
        } );
        return $value;
    }
}

// BuddyPress builds its own Gravatar URLs unless told otherwise.
add_filter( 'bp_core_fetch_avatar_no_grav', function ( $no_grav ) {
    return iarf_gravatar_enabled() ? $no_grav : true;
} );

// Safety net for WordPress' own avatar data, which is built from the email hash.
// Hooked on get_avatar_data, which every return path of get_avatar_data() passes through.
add_filter( 'get_avatar_data', function ( $args, $id_or_email ) {
    unset( $id_or_email );
    $url = $args['url'] ?? null;
    if ( iarf_gravatar_enabled() || ! is_string( $url ) || ! str_contains( $url, 'gravatar.com/' ) ) return $args;
    $args['url'] = function_exists( 'bp_core_avatar_default' )
        ? bp_core_avatar_default( 'local', [ 'width' => (int) ( $args['size'] ?? 96 ) ] )
        : '';
    return $args;
}, 20, 2 );
