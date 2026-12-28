<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Effective content language for a calendar event.
 *
 * Events carry an optional `content_language` column. When it is empty the
 * site default applies. Rows owned by the LMS use their course's source
 * language, which is computed rather than stored on the event.
 *
 * The helper deliberately depends on nothing but WordPress when the LMS
 * registry is absent, so calendar read paths stay usable in isolation.
 */

/** Normalise one language tag, returning '' for absent or unusable values. */
function iarf_cal_normalize_content_language( $value ): string {
    if ( ! is_scalar( $value ) ) return '';
    $raw = trim( (string) $value );
    if ( '' === $raw ) return '';
    $normalized = '';
    if ( function_exists( 'iarf_network_normalize_language' ) ) {
        $normalized = iarf_network_normalize_language( $raw );
    } elseif ( class_exists( 'IARF_LMS_Language_Registry' ) ) {
        $normalized = IARF_LMS_Language_Registry::normalize_language( $raw );
    } elseif ( class_exists( 'IARF_Translation_Contract_V1' ) ) {
        try {
            $normalized = IARF_Translation_Contract_V1::normalize_language( $raw );
        } catch ( InvalidArgumentException $error ) {
            $normalized = '';
        }
    } else {
        $normalized = iarf_cal_fallback_normalize_language( $raw );
    }
    $normalized = is_string( $normalized ) ? trim( $normalized ) : '';
    // Whatever normaliser ran, the result must still be a BCP 47 tag: a bare
    // trim() must never let an arbitrary string reach the column.
    if ( '' !== $normalized && ! iarf_cal_language_tag_is_valid( $normalized ) ) return '';
    return 'und' === $normalized ? '' : $normalized;
}

/** The fallback normaliser's BCP 47 shape check, shared with normalisation. */
function iarf_cal_language_tag_is_valid( string $value ): bool {
    if ( '' === $value || strlen( $value ) > 35 ) return false;
    $parts = explode( '-', $value );
    if ( ! preg_match( '/^[A-Za-z]{2,8}$/', $parts[0] ) ) return false;
    foreach ( array_slice( $parts, 1 ) as $part ) if ( ! preg_match( '/^[A-Za-z0-9]{1,8}$/', $part ) ) return false;
    return true;
}

/** Minimal BCP 47 normalisation for installs without the LMS registry. */
function iarf_cal_fallback_normalize_language( string $value ): string {
    $value = trim( str_replace( '_', '-', $value ) );
    $legacy = [ 'du' => 'nl', 'dutch' => 'nl', 'ge' => 'de', 'german' => 'de', 'english' => 'en' ];
    $key = strtolower( $value );
    if ( isset( $legacy[ $key ] ) ) $value = $legacy[ $key ];
    if ( '' === $value ) return 'und';
    $parts = explode( '-', $value );
    if ( ! preg_match( '/^[A-Za-z]{2,8}$/', $parts[0] ) ) return '';
    $parts[0] = strtolower( $parts[0] );
    foreach ( $parts as $index => $part ) {
        if ( 0 === $index ) continue;
        if ( ! preg_match( '/^[A-Za-z0-9]{1,8}$/', $part ) ) return '';
        if ( 4 === strlen( $part ) && ctype_alpha( $part ) ) $parts[$index] = ucfirst( strtolower( $part ) );
        elseif ( ( 2 === strlen( $part ) && ctype_alpha( $part ) ) || ( 3 === strlen( $part ) && ctype_digit( $part ) ) ) $parts[$index] = strtoupper( $part );
        else $parts[$index] = strtolower( $part );
    }
    $normalized = implode( '-', $parts );
    return iarf_cal_language_tag_is_valid( $normalized ) ? $normalized : '';
}

/**
 * The LMS language registry's default language, or `en` when it is unavailable.
 * Memoised for the request: event lists call this once per row.
 */
function iarf_cal_default_content_language(): string {
    if ( isset( $GLOBALS['iarf_cal_default_content_language_cache'] ) && is_string( $GLOBALS['iarf_cal_default_content_language_cache'] ) ) {
        return $GLOBALS['iarf_cal_default_content_language_cache'];
    }
    $language = 'en';
    if ( class_exists( 'IARF_LMS_Language_Registry' ) ) {
        try {
            $default = iarf_cal_normalize_content_language( ( new IARF_LMS_Language_Registry() )->get_default_language() );
            if ( '' !== $default ) $language = $default;
        } catch ( Throwable $error ) {
            // Keep the documented default.
        }
    }
    $GLOBALS['iarf_cal_default_content_language_cache'] = $language;
    return $language;
}

/**
 * Choices for the event-form language field, or null while event translations
 * are switched off, in which case the forms show no field at all.
 *
 * Names are endonyms with the English name added when it differs, so a member
 * can find the language they wrote in whatever the interface language is.
 *
 * @return array{default: string, languages: list<array{code: string, name: string}>}|null
 */
function iarf_cal_event_language_choices(): ?array {
    if ( ! class_exists( 'IARF_Content_Translation_Schema' ) || empty( IARF_Content_Translation_Schema::status()['enabled'] ) ) return null;
    $languages = array();
    if ( class_exists( 'IARF_LMS_Language_Registry' ) ) {
        try {
            foreach ( ( new IARF_LMS_Language_Registry() )->get_languages( true ) as $row ) {
                $code = iarf_cal_normalize_content_language( $row['language_code'] ?? '' );
                if ( '' === $code ) continue;
                $native  = trim( (string) ( $row['native_name'] ?? '' ) );
                $english = trim( (string) ( $row['english_name'] ?? '' ) );
                $name    = '' !== $native ? $native : ( '' !== $english ? $english : $code );
                if ( '' !== $english && 0 !== strcasecmp( $english, $name ) ) $name .= ' (' . $english . ')';
                $languages[] = array( 'code' => $code, 'name' => $name );
            }
        } catch ( Throwable $error ) {
            $languages = array();
        }
    }
    $default = iarf_cal_default_content_language();
    if ( ! in_array( $default, array_column( $languages, 'code' ), true ) ) {
        array_unshift( $languages, array( 'code' => $default, 'name' => $default ) );
    }
    return array( 'default' => $default, 'languages' => $languages );
}

/** The source language of an LMS course, or '' when it cannot be read. */
function iarf_cal_lms_course_source_language( int $course_id ): string {
    if ( $course_id < 1 || ! function_exists( 'iarf_network_course_source_language' ) ) return '';
    try {
        return iarf_cal_normalize_content_language( iarf_network_course_source_language( $course_id ) );
    } catch ( Throwable $error ) {
        return '';
    }
}

/** Read one field from an event object or array. */
function iarf_cal_event_field( $event, string $field ) {
    if ( is_object( $event ) ) return $event->{$field} ?? null;
    if ( is_array( $event ) ) return $event[$field] ?? null;
    return null;
}

/**
 * The effective language of an event: stored value, LMS course source, or the
 * site default.
 */
function iarf_cal_event_content_language( $event ): string {
    $source_type = (string) iarf_cal_event_field( $event, 'source_type' );
    if ( 'iarf_lms' === $source_type ) {
        $course_language = iarf_cal_lms_course_source_language( (int) iarf_cal_event_field( $event, 'source_id' ) );
        if ( '' !== $course_language ) return $course_language;
    }
    $stored = iarf_cal_normalize_content_language( iarf_cal_event_field( $event, 'content_language' ) );
    if ( '' !== $stored ) return $stored;
    return iarf_cal_default_content_language();
}

/**
 * Validate a caller-supplied `content_language`.
 *
 * An empty value means "no explicit language". Otherwise the tag must be a
 * normalised BCP 47 tag and, when the registry advertises enabled languages,
 * one of them. Re-sending the event's currently stored value is always
 * accepted, even after that language was disabled in the registry.
 *
 * @param mixed  $value  The supplied value.
 * @param string $stored The stored language of the event being updated.
 * @return string|null|WP_Error The stored value ('' becomes null) or an error.
 */
function iarf_cal_validate_content_language( $value, $stored = '' ) {
    if ( null === $value || '' === $value ) return null;
    if ( ! is_string( $value ) ) {
        return new WP_Error( 'invalid_content_language', __( 'The event language is not a valid language tag.', 'iarf-network' ), array( 'status' => 400 ) );
    }
    $language = iarf_cal_normalize_content_language( $value );
    if ( '' === $language ) {
        return new WP_Error( 'invalid_content_language', __( 'The event language is not a valid language tag.', 'iarf-network' ), array( 'status' => 400 ) );
    }
    $current = iarf_cal_normalize_content_language( $stored );
    if ( '' !== $current && $current === $language ) return $language;
    if ( function_exists( 'iarf_network_enabled_registry_languages' ) ) {
        $enabled = iarf_network_enabled_registry_languages();
        $primary = function_exists( 'iarf_network_primary_language' ) ? iarf_network_primary_language( $language ) : strtolower( explode( '-', $language )[0] );
        if ( array() !== $enabled && ! in_array( $primary, $enabled, true ) ) {
            return new WP_Error( 'invalid_content_language', __( 'The event language is not enabled on this site.', 'iarf-network' ), array( 'status' => 400 ) );
        }
    }
    return $language;
}

/**
 * A ` lang="…"` attribute for event text written in another language than
 * the page, or ''.
 *
 * The page language is the accepted prefix language on a translated event
 * page and the site locale everywhere else. Primary subtags are compared, so
 * `en` text on an `en-GB` page needs no attribute, while a German
 * congregation's service on the English page is marked `de` for screen
 * readers and spell checkers.
 */
function iarf_cal_text_language_attribute( $event ): string {
    $text = iarf_cal_normalize_content_language( iarf_cal_event_field( $event, 'text_language' ) );
    if ( '' === $text ) return '';
    $page = function_exists( 'iarf_network_content_language' ) ? (string) iarf_network_content_language() : '';
    if ( '' === $page && function_exists( 'get_bloginfo' ) ) $page = (string) get_bloginfo( 'language' );
    $primary = static function ( string $tag ): string {
        return strtolower( (string) strtok( str_replace( '_', '-', $tag ), '-' ) );
    };
    if ( '' !== $page && $primary( $text ) === $primary( $page ) ) return '';
    return ' lang="' . esc_attr( $text ) . '"';
}
