<?php
/**
 * Passive canonical group route helper for the Library adapter.
 *
 * @package IARF_Network
 */

/**
 * Return the enabled group's canonical Library route.
 *
 * Network owns this application path; the native BuddyPress tab redirects to it.
 * Changing the application root requires updating its routes together.
 *
 * @param int $group_id Group ID.
 * @return string|null Validated group library URL, or null when unavailable.
 */
function iarf_get_group_library_url( int $group_id ): ?string {
	try {
		if (
			$group_id <= 0
			|| ! class_exists( 'Free_Library', false )
			|| ! function_exists( 'groups_get_groupmeta' )
			|| ! function_exists( 'groups_get_group' )
			|| ! function_exists( 'home_url' )
			|| ! function_exists( 'wp_parse_url' )
		) {
			return null;
		}

		if ( '1' !== groups_get_groupmeta( $group_id, 'iarf_library_enabled', true ) ) {
			return null;
		}

		$admit_group_slug = static function ( mixed $group, int $expected_id ): ?string {
			if ( ! is_object( $group ) || ( class_exists( 'WP_Error', false ) && $group instanceof WP_Error ) ) {
				return null;
			}

			$canonical_group_id = $group->id ?? null;
			if ( is_int( $canonical_group_id ) ) {
				if ( $canonical_group_id !== $expected_id ) {
					return null;
				}
			} elseif ( is_string( $canonical_group_id ) ) {
				if (
					1 !== preg_match( '/\A[1-9][0-9]*\z/', $canonical_group_id )
					|| $canonical_group_id !== (string) $expected_id
				) {
					return null;
				}
			} else {
				return null;
			}

			$slug = $group->slug ?? null;
			if ( ! is_string( $slug ) || '' === $slug || in_array( $slug, array( '.', '..' ), true ) || trim( $slug ) !== $slug ) {
				return null;
			}

			$slug_has_disallowed_chars = preg_match( '~[\x00-\x20\x7F/\\\\?#\p{Z}]~u', $slug );
			if ( false === $slug_has_disallowed_chars || 1 === $slug_has_disallowed_chars ) {
				return null;
			}

			return $slug;
		};

		$slug = $admit_group_slug( groups_get_group( array( 'group_id' => $group_id ) ), $group_id );
		if ( null === $slug ) {
			return null;
		}

		$admit_url = static function ( mixed $url ): ?string {
			if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048 ) {
				return null;
			}

			$url_has_disallowed_chars = preg_match( '~[\x00-\x20\x7F\\\\\p{Z}]~u', $url );
			if ( false === $url_has_disallowed_chars || 1 === $url_has_disallowed_chars ) {
				return null;
			}

			$url_parts = wp_parse_url( $url );
			if (
				! is_array( $url_parts )
				|| ! isset( $url_parts['scheme'] )
				|| ! in_array( strtolower( $url_parts['scheme'] ), array( 'http', 'https' ), true )
				|| ! isset( $url_parts['host'] )
				|| '' === trim( $url_parts['host'] )
				|| array_key_exists( 'user', $url_parts )
				|| array_key_exists( 'pass', $url_parts )
			) {
				return null;
			}

			return $url;
		};

		return $admit_url( home_url( '/network/groups/' . rawurlencode( $slug ) . '/library/' ) );
	} catch ( Throwable ) {
		return null;
	}
}
