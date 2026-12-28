<?php
/** One language-pair policy for the direct activity actions and both run kinds. */
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! class_exists( 'IARF_Translation_Contract_V1', false ) ) {
	require_once dirname( __DIR__ ) . '/translation-v1/class-translation-contract-v1.php';
}

/**
 * Registry membership and source/target equality the same way everywhere.
 *
 * The registry advertises enabled primary subtags, so a regional tag such as
 * `en-GB` belongs to `en`. Comparing full tags on one side and primary subtags
 * on the other made such events untranslatable.
 */
final class IARF_Translation_Language_Policy {
	/** Activity sources are the site's source language; the target is another enabled language. */
	public static function activity_pair( $source, $target ): true|WP_Error {
		$pair = self::pair( $source, $target );
		if ( is_wp_error( $pair ) ) return $pair;
		if ( self::source_language() !== self::primary( $pair[0] ) || ! self::enabled( $pair[1] ) ) return self::error();
		return true;
	}

	/** Any enabled source to another enabled target, both compared by primary subtag. */
	public static function event_pair( $source, $target ): true|WP_Error {
		$pair = self::pair( $source, $target );
		if ( is_wp_error( $pair ) ) return $pair;
		if ( ! self::enabled( $pair[0] ) || ! self::enabled( $pair[1] ) ) return self::error();
		return true;
	}

	public static function kind_pair( string $kind, $source, $target ): true|WP_Error {
		return 'activity' === $kind ? self::activity_pair( $source, $target ) : self::event_pair( $source, $target );
	}

	/**
	 * The site's source language by primary subtag, as the Network answers it; English where the Network is not loaded.
	 *
	 * @return string
	 */
	public static function source_language(): string {
		if ( ! function_exists( 'iarf_network_source_language' ) ) return 'en';
		return self::primary( (string) iarf_network_source_language() );
	}

	/**
	 * The target a request names when it names none: the first launched language other than the source, unless a
	 * filter names another.
	 *
	 * Filter: `iarf_network_default_target_language` (a language tag, or empty for none). Default: the first launched
	 * language other than the source.
	 *
	 * @return string Empty when no other language is launched.
	 */
	public static function default_target(): string {
		$source   = self::source_language();
		$default  = '';
		$launched = function_exists( 'iarf_network_public_content_languages' ) ? iarf_network_public_content_languages() : [];
		foreach ( $launched as $language ) {
			$primary = self::primary( (string) $language );
			if ( '' !== $primary && $primary !== $source ) {
				$default = $primary;
				break;
			}
		}
		// The language a request names when it names none. A filter may name another one, or none.
		$target = function_exists( 'apply_filters' ) ? apply_filters( 'iarf_network_default_target_language', $default, $source ) : $default;
		return is_string( $target ) ? self::primary( $target ) : '';
	}

	/** The lowercased primary subtag, through the Network helper when it is loaded. */
	public static function primary( string $language ): string {
		if ( function_exists( 'iarf_network_primary_language' ) ) return iarf_network_primary_language( $language );
		$parts = explode( '-', trim( $language ) );
		return strtolower( (string) $parts[0] );
	}

	/** Whether a tag belongs to the enabled registry; an empty registry is not a filter. */
	public static function enabled( string $language ): bool {
		if ( ! function_exists( 'iarf_network_enabled_registry_languages' ) ) return true;
		$enabled = iarf_network_enabled_registry_languages();
		return [] === $enabled || in_array( self::primary( $language ), $enabled, true );
	}

	/** Whether two tags name the same language, whatever their region. */
	public static function same( string $left, string $right ): bool {
		return self::primary( $left ) === self::primary( $right );
	}

	/**
	 * A target is one tag readers serve: a bare primary subtag.
	 *
	 * Readers key activity translations by the exact stored tag and ask only
	 * for the primary subtag, so a regional target would be stored and never
	 * shown. Source languages may carry a region.
	 */
	public static function target( $target ): true|WP_Error {
		try {
			$normalised = IARF_Translation_Contract_V1::normalize_language( (string) $target );
		} catch ( InvalidArgumentException $error ) {
			return self::error();
		}
		$primary = self::primary( $normalised );
		if ( '' === $primary || 1 !== preg_match( '/^[a-z]{2,8}$/D', $normalised ) ) {
			return new WP_Error( 'translation_language_unsupported', 'Use the bare language tag "' . $primary . '".', [ 'status' => 400 ] );
		}
		return true;
	}

	/** @return array{0:string,1:string}|WP_Error */
	private static function pair( $source, $target ): array|WP_Error {
		try {
			$source = IARF_Translation_Contract_V1::normalize_language( (string) $source );
			$target = IARF_Translation_Contract_V1::normalize_language( (string) $target );
		} catch ( InvalidArgumentException $error ) {
			return self::error();
		}
		if ( 'und' === $source || 'und' === $target || self::same( $source, $target ) ) return self::error();
		$supported = self::target( $target );
		if ( is_wp_error( $supported ) ) return $supported;
		return [ $source, $target ];
	}

	/** The code the run service already returns for an unusable pair. */
	private static function error(): WP_Error {
		return new WP_Error( 'translation_run_invalid_request', 'Translation run operation failed.', [ 'status' => 400, 'reason' => 'invalid_request' ] );
	}
}
