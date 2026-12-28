<?php
declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * When the browser's sign-in cookie stands for a member on a request that carries no REST nonce.
 *
 * WordPress identifies a REST request by its nonce and runs one without a nonce as user 0. Routes
 * a browser reaches without one (an image, a video, a link, the return from Google) read the
 * `logged_in` cookie themselves, and WordPress answers REST with CORS headers that echo the
 * origin and allow credentials. Where a browser sends that cookie with another site's requests,
 * the member's answer would be readable, or observable, there.
 *
 * So the cookie counts only for the site's own pages and for a page the member opens from
 * elsewhere (a link in an email, the redirect back from Google: a top-level navigation). A
 * script, an image, an embed or a frame on another site sends `Sec-Fetch-Site: cross-site` (or
 * `same-site`) without that, and is a visitor. A browser too old to send fetch metadata is taken
 * at its word. Pending and suspended accounts are visitors however they are identified, and so
 * is every account when the approval check is not available.
 *
 * Network's media routes (IARF_Media_URL_Signer) and Google sign-in
 * (IARF_Google_Identity_Coordinator) use it; the Library applies the same rule since 1.7.163.
 */
final class IARF_Session_Cookie_Rule {
	/**
	 * The approved account behind the browser's sign-in cookie, or 0 for a visitor.
	 *
	 * @param mixed $request A REST request, or null for the HTTP request being served.
	 */
	public static function member_id( $request = null ): int {
		if ( ! self::cookie_may_count( $request ) || ! function_exists( 'wp_validate_auth_cookie' ) ) {
			return 0;
		}
		return self::approved( (int) wp_validate_auth_cookie( '', 'logged_in' ) );
	}

	/**
	 * Whether the browser's cookies may identify anyone on this request.
	 *
	 * @param mixed $request A REST request, or null for the HTTP request being served. Anything
	 *                       else, such as an object that cannot report its headers, may not.
	 */
	public static function cookie_may_count( $request = null ): bool {
		if ( null !== $request && ( ! is_object( $request ) || ! method_exists( $request, 'get_header' ) ) ) {
			return false;
		}
		$site = self::header( $request, 'sec_fetch_site' );
		if ( '' === $site || in_array( $site, [ 'same-origin', 'none' ], true ) ) {
			return true;
		}
		return 'navigate' === self::header( $request, 'sec_fetch_mode' )
			&& 'document' === self::header( $request, 'sec_fetch_dest' );
	}

	/**
	 * The account to decide for, or 0 for one that may not act as a member.
	 *
	 * Site administrators and approved accounts keep their identity.
	 */
	public static function approved( $user_id ): int {
		$user_id = (int) $user_id;
		return $user_id > 0 && function_exists( 'iarf_user_is_approved' ) && iarf_user_is_approved( $user_id )
			? $user_id
			: 0;
	}

	/** A fetch metadata header, lower-cased, or '' when the browser did not send it. */
	private static function header( $request, string $name ): string {
		if ( null === $request ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Unslashed below when text; compared with fixed tokens only.
			$value = $_SERVER[ 'HTTP_' . strtoupper( $name ) ] ?? null;
			$value = is_string( $value ) ? wp_unslash( $value ) : $value;
		} else {
			$value = $request->get_header( $name );
		}
		if ( null === $value ) {
			return '';
		}
		// A value that is not text matches no token, so it never widens what the cookie may do.
		return is_string( $value ) ? strtolower( trim( $value ) ) : 'unreadable';
	}
}
