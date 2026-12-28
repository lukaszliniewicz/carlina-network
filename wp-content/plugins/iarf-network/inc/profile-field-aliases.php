<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Generic profile-field label aliases for unmanaged installations.
 *
 * Installations may add their own historical field labels through the
 * iarf_profile_field_aliases filter.
 */
function iarf_profile_field_aliases( $role ) {
    $role = is_string( $role ) ? $role : '';
    $aliases = [
        'country'      => [ 'Country' ],
        'location'     => [ 'Location', 'Country' ],
        'chapter'      => [ 'Chapter' ],
        'organisation' => [ 'Member Organisation', 'Organisation' ],
        'organization' => [ 'Member Organisation', 'Organisation' ],
        'function'     => [ 'Function', 'Role' ],
        'bio'          => [ 'Bio', 'Biography', 'About Me', 'Biographical Info', 'Bio (required)', 'Bio (required) ' ],
    ];
    $resolved = $aliases[ $role ] ?? [];
    /**
     * Adds a site's own profile field labels for a role such as country, chapter or biography.
     * Return an array of labels, as any other value keeps the default list.
     */
    $filtered = function_exists( 'apply_filters' )
        ? apply_filters( 'iarf_profile_field_aliases', $resolved, $role )
        : $resolved;
    if ( ! is_array( $filtered ) ) return $resolved;
    return array_values( array_filter( $filtered, static function( $alias ) {
        return is_string( $alias ) && $alias !== '';
    } ) );
}
