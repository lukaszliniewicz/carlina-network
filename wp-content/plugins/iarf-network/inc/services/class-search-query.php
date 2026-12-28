<?php
/**
 * Immutable, bounded ecosystem-search query and shared relevance helpers.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/plain-text.php';

class IARF_Search_Query {
    const MAX_RAW_LENGTH = 200;
    const MAX_POSITIVE_TERMS = 10;
    const MAX_EXCLUDED_TERMS = 5;
    const MAX_FRAGMENT_LENGTH = 64;
    const MAX_PROVIDERS = 12;
    const MAX_RESULTS_PER_PROVIDER = 10;
    const MAX_PAGE = 10;
    const MAX_CANDIDATES = 120;

    private $raw;
    private $normalized;
    private $include;
    private $exact;
    private $exclude;
    private $providers;
    private $per_provider;
    private $page;
    private $prioritize_titles;
    private $scope;
    private $group_id;
    private $minimum_length;
    private $validation_error;
    private $typed;

    private function __construct( array $values ) {
        $this->raw = $values['raw'];
        $this->normalized = $values['normalized'];
        $this->include = $values['include'];
        $this->exact = $values['exact'];
        $this->exclude = $values['exclude'];
        $this->providers = $values['providers'];
        $this->per_provider = $values['per_provider'];
        $this->page = $values['page'];
        $this->prioritize_titles = $values['prioritize_titles'];
        $this->scope = $values['scope'];
        $this->group_id = $values['group_id'];
        $this->minimum_length = $values['minimum_length'];
        $this->validation_error = $values['validation_error'];
        $this->typed = $values['typed'];
    }

    public static function from_request( $request, IARF_Search_Access_Context $context, $scope = 'global', $group_id = 0 ) {
        $raw = (string) $request->get_param( 'term' );
        $providers = $request->get_param( 'filters' );
        $per_provider = (int) $request->get_param( 'per_page' );
        $page = $request->get_param( 'page' );
        $prioritize = $request->get_param( 'prioritize_titles' );

        return self::from_values( [
            'term'              => $raw,
            'filters'           => is_array( $providers ) ? $providers : [],
            'per_page'          => $per_provider,
            'page'              => $page,
            'prioritize_titles' => rest_sanitize_boolean( $prioritize ),
            'scope'             => $scope,
            'group_id'          => (int) $group_id,
            'minimum_length'    => $context->has_member_access() ? 2 : 3,
        ] );
    }

    /**
     * Testable constructor that does not depend on a REST request object.
     */
    public static function from_values( array $values ) {
        $raw = isset( $values['term'] ) ? wp_unslash( (string) $values['term'] ) : '';
        $raw = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $raw );
        $raw = preg_replace( '/\s+/u', ' ', trim( (string) $raw ) );
        $validation_error = '';

        if ( mb_strlen( $raw ) > self::MAX_RAW_LENGTH ) {
            $raw = mb_substr( $raw, 0, self::MAX_RAW_LENGTH );
            $validation_error = 'Search terms may not exceed 200 characters.';
        }

        $parsed = self::parse( $raw );
        // A quoted copy is the stronger form of the same positive term and
        // should not double-count relevance when repeated unquoted.
        $parsed['include'] = array_values( array_diff( $parsed['include'], $parsed['exact'] ) );
        $positive_count = count( $parsed['exact'] ) + count( $parsed['include'] );
        if ( $positive_count > self::MAX_POSITIVE_TERMS ) {
            // A long title pasted into the search box is looked up by its first words.
            $parsed['exact'] = array_slice( $parsed['exact'], 0, self::MAX_POSITIVE_TERMS );
            $remaining = max( 0, self::MAX_POSITIVE_TERMS - count( $parsed['exact'] ) );
            $parsed['include'] = array_slice( $parsed['include'], 0, $remaining );
        }
        if ( count( $parsed['exclude'] ) > self::MAX_EXCLUDED_TERMS ) {
            $validation_error = 'Search queries may contain at most five excluded terms.';
            $parsed['exclude'] = array_slice( $parsed['exclude'], 0, self::MAX_EXCLUDED_TERMS );
        }

        $filters = isset( $values['filters'] ) && is_array( $values['filters'] )
            ? array_values( array_unique( array_filter( array_map( 'sanitize_key', $values['filters'] ) ) ) )
            : [];
        if ( count( $filters ) > self::MAX_PROVIDERS ) {
            $validation_error = 'At most twelve search providers may be requested.';
            $filters = array_slice( $filters, 0, self::MAX_PROVIDERS );
        }

        $default_limit = ( isset( $values['scope'] ) && $values['scope'] === 'group' ) ? 8 : 5;
        $per_provider = isset( $values['per_page'] ) && (int) $values['per_page'] > 0
            ? (int) $values['per_page']
            : $default_limit;
        $per_provider = max( 1, min( self::MAX_RESULTS_PER_PROVIDER, $per_provider ) );
        $page = isset( $values['page'] ) ? (int) $values['page'] : 1;
        $page = max( 1, min( self::MAX_PAGE, $page ) );
        $minimum_length = isset( $values['minimum_length'] ) ? max( 2, (int) $values['minimum_length'] ) : 3;

        $normalized_parts = [];
        foreach ( $parsed['sequence'] as $entry ) {
            $bucket = $entry['bucket'];
            $value = $entry['value'];
            if (
                in_array( $bucket, [ 'exact', 'include' ], true )
                && in_array( $value, $parsed[ $bucket ], true )
            ) {
                $normalized_parts[] = $value;
            }
        }
        $normalized_parts = array_values( array_unique( $normalized_parts ) );
        $normalized = trim( implode( ' ', $normalized_parts ) );
        if ( preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $normalized ) === 1 ) {
            $minimum_length = 2;
        }

        return new self( [
            'raw'               => $raw,
            'normalized'        => $normalized,
            'include'           => $parsed['include'],
            'exact'             => $parsed['exact'],
            'exclude'           => $parsed['exclude'],
            'providers'         => $filters,
            'per_provider'      => $per_provider,
            'page'              => $page,
            'prioritize_titles' => ! empty( $values['prioritize_titles'] ),
            'scope'             => ( isset( $values['scope'] ) && $values['scope'] === 'group' ) ? 'group' : 'global',
            'group_id'          => max( 0, (int) ( $values['group_id'] ?? 0 ) ),
            'minimum_length'    => $minimum_length,
            'validation_error'  => $validation_error,
            'typed'             => $parsed['typed'],
        ] );
    }

    private static function parse( $raw ) {
        $result = [
            'include' => [],
            'exact'   => [],
            'exclude' => [],
            'sequence'=> [],
            'typed'   => [],
        ];

        if ( $raw === '' ) return $result;

        preg_match_all( '/(-?)"((?:\\\\.|[^"\\\\])*)"|(\S+)/u', $raw, $matches, PREG_SET_ORDER );
        foreach ( $matches as $match ) {
            $is_quoted = isset( $match[2] ) && $match[2] !== '';
            if ( $is_quoted ) {
                $value = str_replace( [ '\\"', '\\\\' ], [ '"', '\\' ], $match[2] );
                $bucket = ( $match[1] ?? '' ) === '-' ? 'exclude' : 'exact';
            } else {
                $value = (string) ( $match[3] ?? '' );
                $bucket = 'include';
                if ( mb_substr( $value, 0, 1 ) === '-' && mb_strlen( $value ) > 1 ) {
                    $bucket = 'exclude';
                    $value = mb_substr( $value, 1 );
                }
            }

            $typed = trim( self::typed_text( $value ), " \t\n\r\0\x0B,.;:!?()[]{}" );
            $value = self::normalize_text( $value );
            $value = trim( $value, " \t\n\r\0\x0B,.;:!?()[]{}" );
            if ( $value === '' || mb_strlen( $value ) < 2 ) continue;
            $value = mb_substr( $value, 0, self::MAX_FRAGMENT_LENGTH );
            $typed = mb_substr( $typed, 0, self::MAX_FRAGMENT_LENGTH );
            if ( ! in_array( $value, $result[ $bucket ], true ) ) {
                $result[ $bucket ][] = $value;
                $result['typed'][ $value ] = $typed;
                $result['sequence'][] = [
                    'bucket' => $bucket,
                    'value'  => $value,
                ];
            }
        }

        return $result;
    }

    /** Folded for comparison: accents and the letters WordPress folds (ł, ø, ß, æ) are removed. */
    public static function normalize_text( $value ) {
        $value = self::typed_text( $value );
        $value = function_exists( 'remove_accents' ) ? remove_accents( $value ) : $value;
        $value = mb_strtolower( $value );
        $value = preg_replace( '/\s+/u', ' ', trim( $value ) );
        return (string) $value;
    }

    /** Lower case, as typed: the letters stay as the member wrote them. */
    public static function typed_text( $value ) {
        $value = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $value = preg_replace( '/\s+/u', ' ', trim( mb_strtolower( $value ) ) );
        return (string) $value;
    }

    public function raw() { return $this->raw; }
    public function normalized() { return $this->normalized; }
    public function include_terms() { return $this->include; }
    public function exact_phrases() { return $this->exact; }
    public function excluded_terms() { return $this->exclude; }
    public function requested_providers() { return $this->providers; }
    public function per_provider() { return $this->per_provider; }
    public function page() { return $this->page; }
    public function result_offset() { return ( $this->page - 1 ) * $this->per_provider; }
    public function candidate_limit() { return self::MAX_CANDIDATES; }
    public function prioritize_titles() { return $this->prioritize_titles; }
    public function scope() { return $this->scope; }
    public function group_id() { return $this->group_id; }
    public function minimum_length() { return $this->minimum_length; }
    public function validation_error() { return $this->validation_error; }

    public function has_positive_terms() {
        return ! empty( $this->exact ) || ! empty( $this->include );
    }

    public function is_empty() {
        return trim( $this->raw ) === '';
    }

    public function is_executable() {
        if ( $this->validation_error !== '' || ! $this->has_positive_terms() ) return false;
        $length = mb_strlen( preg_replace( '/\s+/u', '', $this->normalized ) );
        return $length >= $this->minimum_length;
    }

    public function strongest_term() {
        $terms = array_merge( $this->exact, $this->include );
        if ( empty( $terms ) ) return '';
        usort( $terms, static function( $left, $right ) {
            $length = mb_strlen( $right ) <=> mb_strlen( $left );
            return $length !== 0 ? $length : strcmp( $left, $right );
        } );
        return $terms[0];
    }

    /**
     * The forms of one positive term that a database match should try: as typed and folded.
     * Stored text keeps its letters, and utf8mb4_unicode_ci does not read ł, ø, ß or æ as l,
     * o, s or ae, so either form can be the one stored. Scoring still uses the folded form.
     *
     * @return string[]
     */
    public function database_forms( $term ) {
        $term = (string) $term;
        if ( $term === '' ) return [];
        $typed = (string) ( $this->typed[ $term ] ?? '' );
        return array_values( array_unique( array_filter( [ $typed, $term ], static function( $form ) {
            return $form !== '';
        } ) ) );
    }

    public function matches( $title, $body = '', $meta = '' ) {
        $haystack = self::normalize_text( implode( ' ', [ $title, $body, $meta ] ) );
        if ( $haystack === '' ) return false;

        foreach ( array_merge( $this->exact, $this->include ) as $required ) {
            if ( mb_strpos( $haystack, $required ) === false ) return false;
        }
        foreach ( $this->exclude as $excluded ) {
            if ( mb_strpos( $haystack, $excluded ) !== false ) return false;
        }
        return true;
    }

    public function score( $title, $body = '', $meta = '', $date = '' ) {
        $title_text = self::normalize_text( $title );
        $body_text = self::normalize_text( $body );
        $meta_text = self::normalize_text( $meta );
        $positive = array_merge( $this->exact, $this->include );
        $score = 0.0;

        if ( $title_text !== '' && $title_text === $this->normalized ) {
            $score += 320;
        } elseif ( $this->normalized !== '' && mb_strpos( $title_text, $this->normalized ) === 0 ) {
            $score += 220;
        }

        $all_in_title = ! empty( $positive );
        foreach ( $this->exact as $phrase ) {
            if ( mb_strpos( $title_text, $phrase ) !== false ) {
                $score += $this->prioritize_titles ? 125 : 100;
            } elseif ( mb_strpos( $meta_text, $phrase ) !== false ) {
                $score += 45;
                $all_in_title = false;
            } elseif ( mb_strpos( $body_text, $phrase ) !== false ) {
                $score += 30;
                $all_in_title = false;
            } else {
                $all_in_title = false;
            }
        }
        foreach ( $this->include as $term ) {
            if ( mb_strpos( $title_text, $term ) !== false ) {
                $score += $this->prioritize_titles ? 60 : 45;
            } elseif ( mb_strpos( $meta_text, $term ) !== false ) {
                $score += 22;
                $all_in_title = false;
            } elseif ( mb_strpos( $body_text, $term ) !== false ) {
                $score += 12;
                $all_in_title = false;
            } else {
                $all_in_title = false;
            }
        }
        if ( $all_in_title ) $score += 70;

        $timestamp = is_numeric( $date ) ? (int) $date : strtotime( (string) $date );
        if ( $timestamp ) {
            $age_days = abs( time() - $timestamp ) / DAY_IN_SECONDS;
            if ( $age_days <= 30 ) $score += 10;
            elseif ( $age_days <= 180 ) $score += 7;
            elseif ( $age_days <= 365 ) $score += 4;
            elseif ( $age_days <= 1095 ) $score += 2;
        }

        return round( $score, 3 );
    }

    public function smart_excerpt( $content, $radius = 190 ) {
        $text = iarf_plain_text( strip_shortcodes( (string) $content ) );
        if ( $text === '' ) return '';

        $position = false;
        $matched_length = 0;
        foreach ( array_merge( $this->exact, $this->include ) as $term ) {
            if ( mb_strlen( $term ) < 2 ) continue;
            $found = mb_stripos( $text, $term );
            if ( $found !== false ) {
                $position = $found;
                $matched_length = mb_strlen( $term );
                break;
            }
        }
        if ( $position === false ) $position = 0;

        $half = max( 30, (int) floor( $radius / 2 ) );
        $start = max( 0, $position - $half );
        $end = min( mb_strlen( $text ), $position + $matched_length + $half );
        if ( $start > 0 ) {
            $boundary = mb_strrpos( mb_substr( $text, 0, $start ), ' ' );
            if ( $boundary !== false ) $start = $boundary + 1;
        }
        if ( $end < mb_strlen( $text ) ) {
            $boundary = mb_strpos( $text, ' ', $end );
            if ( $boundary !== false ) $end = $boundary;
        }

        $excerpt = mb_substr( $text, $start, max( 0, $end - $start ) );
        return ( $start > 0 ? '… ' : '' ) . $excerpt . ( $end < mb_strlen( $text ) ? ' …' : '' );
    }
}
