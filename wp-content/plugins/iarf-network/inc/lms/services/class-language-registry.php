<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__, 2 ) . '/class-database-transaction-control.php';

/**
 * Owns language registry normalization, selection, reads, and saves for LMS data.
 */
class IARF_LMS_Language_Registry {
    private $default_language_loaded = false;
    private $default_language_code = '';

    public static function normalize_language( $value ) {
        $value = trim( str_replace( '_', '-', (string) $value ) );
        $legacy = [
            'en' => 'en', 'english' => 'en',
            'du' => 'nl', 'dutch' => 'nl',
            'ge' => 'de', 'german' => 'de',
            'hu' => 'hu', 'hungarian' => 'hu',
        ];
        $legacy_key = strtolower( $value );
        if ( isset( $legacy[ $legacy_key ] ) ) $value = $legacy[ $legacy_key ];
        if ( $value === '' ) return 'und';

        $parts = explode( '-', $value );
        if ( ! preg_match( '/^[A-Za-z]{2,8}$/', $parts[0] ) ) return '';
        $parts[0] = strtolower( $parts[0] );
        foreach ( $parts as $index => $part ) {
            if ( $index === 0 ) continue;
            if ( ! preg_match( '/^[A-Za-z0-9]{1,8}$/', $part ) ) return '';
            if ( strlen( $part ) === 4 && ctype_alpha( $part ) ) $parts[$index] = ucfirst( strtolower( $part ) );
            elseif ( ( strlen( $part ) === 2 && ctype_alpha( $part ) ) || ( strlen( $part ) === 3 && ctype_digit( $part ) ) ) $parts[$index] = strtoupper( $part );
            else $parts[$index] = strtolower( $part );
        }
        $normalized = implode( '-', $parts );
        return strlen( $normalized ) <= 35 ? $normalized : '';
    }

    /**
     * RFC 4647-style lookup candidates, retaining script and region specificity.
     * A dangling extension singleton is removed with the subtag to its right.
     */
    public static function language_fallback_chain( $value ) {
        if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) return [];
        $language = self::normalize_language( $value );
        if ( ! $language ) return [];
        if ( 'und' === $language ) return [ 'und' ];

        $parts = explode( '-', $language );
        $chain = [];
        while ( $parts ) {
            $candidate = implode( '-', $parts );
            if ( ! in_array( $candidate, $chain, true ) ) $chain[] = $candidate;
            array_pop( $parts );
            while ( count( $parts ) > 1 && 1 === strlen( (string) end( $parts ) ) ) array_pop( $parts );
        }
        return $chain;
    }

    /** The enabled registry default, cached for this request. */
    public function get_default_language() {
        if ( $this->default_language_loaded ) return $this->default_language_code;
        $this->default_language_loaded = true;

        global $wpdb;
        $raw = $wpdb->get_var(
            "SELECT language_code FROM {$wpdb->prefix}iarf_content_languages WHERE enabled = 1 AND is_default = 1 ORDER BY sort_order ASC, language_code ASC LIMIT 1"
        );
        $language = self::normalize_language( $raw );
        $this->default_language_code = $language && 'und' !== $language ? $language : '';
        return $this->default_language_code;
    }

    /**
     * Resolve the locale response contract without turning an absent request
     * into `und`. Editors with working data default to the canonical source;
     * public reads use the registry default when no viewer choice was supplied.
     * An automatic browser request may explicitly allow the registry default as
     * its next candidate, while explicit URL/saved choices fall back to source.
     */
    public function resolve_language_selection( $requested_language, $source_language, array $available_languages, $use_site_default = true, $site_default_fallback = false ) {
        $source = self::normalize_language( $source_language );
        if ( ! $source ) $source = 'und';

        $raw_requested = is_scalar( $requested_language ) ? trim( (string) $requested_language ) : '';
        $requested = '' !== $raw_requested ? self::normalize_language( $raw_requested ) : '';
        if ( ! $requested ) $requested = $use_site_default ? $this->get_default_language() : '';
        if ( ! $requested ) $requested = $source;

        $available = [];
        foreach ( $available_languages as $row ) {
            $row = (array) $row;
            $code = self::normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
            if ( $code ) $available[strtolower( $code )] = $code;
        }
        if ( ! isset( $available[strtolower( $source )] ) ) $available[strtolower( $source )] = $source;

        $lookup = static function ( $language ) use ( $available ) {
            foreach ( self::language_fallback_chain( $language ) as $candidate ) {
                $key = strtolower( $candidate );
                if ( isset( $available[$key] ) ) return $available[$key];
            }
            return '';
        };

        $resolved = $lookup( $requested );
        if ( ! $resolved && $site_default_fallback ) {
            $default = $this->get_default_language();
            if ( $default && $default !== $requested ) $resolved = $lookup( $default );
        }
        if ( ! $resolved ) $resolved = $source;

        return [
            'source_language' => $source,
            'requested_language' => $requested,
            'resolved_language' => $resolved,
            // A region, script or variant difference is not a fallback: en-US
            // resolved to en is the language asked for. Signed-in members send
            // their interface locale (en-US by default). Matches the course
            // view's courseContentLanguageMatches().
            'fallback_used' => self::primary_language( $requested ) !== self::primary_language( $resolved ),
        ];
    }

    /** The primary subtag of a normalized tag ("en" for "en-US"). */
    private static function primary_language( $language ) {
        return explode( '-', (string) $language, 2 )[0];
    }

    public function get_languages( $enabled_only = true ) {
        global $wpdb;
        if ( $enabled_only ) {
            $rows = $wpdb->get_results( "SELECT language_code, english_name, native_name, text_direction, youtube_code, enabled, is_default, sort_order FROM {$wpdb->prefix}iarf_content_languages WHERE enabled = 1 ORDER BY sort_order ASC, language_code ASC", ARRAY_A );
        } else {
            $rows = $wpdb->get_results( "SELECT language_code, english_name, native_name, text_direction, youtube_code, enabled, is_default, sort_order FROM {$wpdb->prefix}iarf_content_languages  ORDER BY sort_order ASC, language_code ASC", ARRAY_A );
        }
        $rows = (array) $rows;
        foreach ( $rows as &$row ) {
            $row['enabled'] = (bool) $row['enabled'];
            $row['is_default'] = (bool) $row['is_default'];
            $row['sort_order'] = (int) $row['sort_order'];
        }
        unset( $row );
        return (array) $rows;
    }

    public function language_exists( $language, $enabled_only = true ) {
        global $wpdb;
        $language = self::normalize_language( $language );
        if ( ! $language ) return false;
        if ( $enabled_only ) {
            $count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_content_languages WHERE language_code = %s AND enabled = 1", $language ) );
        } else {
            $count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_content_languages WHERE language_code = %s", $language ) );
        }
        return (int) $count > 0;
    }

    public function save_registry_language( $language, $params, $creating = false ) {
        global $wpdb;
        $language = self::normalize_language( $language );
        if ( ! $language || $language === 'und' ) return new WP_Error( 'invalid_content_language', 'A valid BCP 47 language is required.', [ 'status' => 400 ] );
        $table = $wpdb->prefix . 'iarf_content_languages';
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_content_languages WHERE language_code = %s", $language ), ARRAY_A );
        if ( $creating && $existing ) return new WP_Error( 'content_language_exists', 'That language already exists.', [ 'status' => 409 ] );
        if ( ! $creating && ! $existing ) return new WP_Error( 'content_language_not_found', 'Language not found.', [ 'status' => 404 ] );
        $data = [];
        foreach ( [ 'english_name', 'native_name' ] as $field ) if ( array_key_exists( $field, $params ) ) $data[$field] = sanitize_text_field( $params[$field] );
        if ( array_key_exists( 'text_direction', $params ) ) {
            $direction = sanitize_key( $params['text_direction'] );
            if ( ! in_array( $direction, [ 'ltr', 'rtl' ], true ) ) return new WP_Error( 'invalid_text_direction', 'text_direction must be ltr or rtl.', [ 'status' => 400 ] );
            $data['text_direction'] = $direction;
        }
        if ( array_key_exists( 'youtube_code', $params ) ) $data['youtube_code'] = strtolower( sanitize_key( $params['youtube_code'] ) );
        if ( array_key_exists( 'sort_order', $params ) ) $data['sort_order'] = (int) $params['sort_order'];
        if ( array_key_exists( 'enabled', $params ) ) {
            if ( empty( $params['enabled'] ) && ! empty( $existing['is_default'] ) ) return new WP_Error( 'default_language_cannot_be_disabled', 'Choose another default before disabling this language.', [ 'status' => 409 ] );
            $data['enabled'] = ! empty( $params['enabled'] ) ? 1 : 0;
        }
        $make_default = ! empty( $params['is_default'] );
        if ( $make_default && array_key_exists( 'enabled', $data ) && ! $data['enabled'] ) return new WP_Error( 'disabled_language_cannot_be_default', 'The default language must be enabled.', [ 'status' => 409 ] );
        if ( $creating ) {
            if ( empty( $data['english_name'] ) || empty( $data['native_name'] ) ) return new WP_Error( 'language_names_required', 'english_name and native_name are required.', [ 'status' => 400 ] );
            $data = array_merge( [ 'language_code' => $language, 'text_direction' => 'ltr', 'youtube_code' => strtolower( strtok( $language, '-' ) ), 'enabled' => 1, 'is_default' => 0, 'sort_order' => 0 ], $data );
        }
		$transaction_control = new IARF_Database_Transaction_Control( $wpdb );
		if ( false !== $transaction_control->transaction_state() ) {
			return new WP_Error(
				'content_language_save_failed',
				'Could not start language save.',
				array( 'status' => 500 )
			);
		}
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'content_language_save_failed', 'Could not start language save.', [ 'status' => 500 ] );
        }
        if ( $make_default ) {
            if ( false === $wpdb->query( "UPDATE {$wpdb->prefix}iarf_content_languages SET date_modified = CASE WHEN is_default = 1 THEN UTC_TIMESTAMP() ELSE date_modified END, is_default = 0" ) ) {
				$wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
                return new WP_Error( 'content_language_save_failed', 'Could not change the default language.', [ 'status' => 500 ] );
            }
            $data['is_default'] = 1;
            $data['enabled'] = 1;
        }
        if ( $creating ) $data['date_created'] = gmdate( 'Y-m-d H:i:s' );
        $data['date_modified'] = gmdate( 'Y-m-d H:i:s' );
        $ok = $creating ? $wpdb->insert( $table, $data ) : $wpdb->update( $table, $data, [ 'language_code' => $language ] );
		if ( false === $ok ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registry-owned rollback must execute on the current connection; SQL controls cannot use a cache.
			$wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
			return new WP_Error( 'content_language_save_failed', 'Could not save language.', array( 'status' => 500 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registry-owned commit must execute on the current connection; SQL controls cannot use a cache.
		if ( false === $wpdb->query( 'COMMIT AND NO CHAIN NO RELEASE' ) ) {
			$wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
            return new WP_Error( 'content_language_save_failed', 'Could not commit language save.', [ 'status' => 500 ] );
        }
		$this->default_language_loaded = false;
		$this->default_language_code   = '';

		$rows = $this->get_languages( false );
		if ( '' === ( get_object_vars( $wpdb )['last_error'] ?? null ) ) {
			foreach ( $rows as $row ) {
				if ( $row['language_code'] === $language ) {
					return $row;
				}
			}
		}
		return new WP_Error( 'content_language_save_failed', 'Saved language could not be read.', array( 'status' => 500 ) );
    }

}
