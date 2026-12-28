<?php
/**
 * Output allow-list and URL safety for provider results.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/plain-text.php';

class IARF_Search_Result {
    public static function normalize( $result, array $descriptor ) {
        if ( is_object( $result ) ) $result = (array) $result;
        if ( ! is_array( $result ) ) return null;

        $title = self::plain_text( $result['title'] ?? '', 180 );
        $url = self::safe_url( $result['url'] ?? '' );
        if ( $title === '' || $url === '' ) return null;

        $provider = sanitize_key( $descriptor['key'] ?? ( $result['provider'] ?? '' ) );
        $resource_id = sanitize_text_field( (string) ( $result['id'] ?? md5( $url ) ) );
        $resource_id = mb_substr( $resource_id, 0, 160 );
        $image = self::safe_url( $result['image'] ?? '' );
        $shape = sanitize_key( $result['image_shape'] ?? 'square' );
        if ( ! in_array( $shape, [ 'square', 'portrait', 'circle', 'landscape' ], true ) ) $shape = 'square';

        $badges = [];
        foreach ( array_slice( (array) ( $result['badges'] ?? [] ), 0, 4 ) as $badge ) {
            $badge = self::plain_text( $badge, 40 );
            if ( $badge !== '' ) $badges[] = $badge;
        }

        return [
            'id'           => $provider . ':' . $resource_id,
            'resource_id'  => $resource_id,
            'provider'     => $provider,
            'provider_label'=> sanitize_text_field( $descriptor['label'] ?? $provider ),
            'type'         => sanitize_key( $result['type'] ?? $descriptor['result_noun'] ?? 'result' ),
            'title'        => $title,
            'excerpt'      => self::plain_text( $result['excerpt'] ?? '', 260 ),
            'url'          => $url,
            'image'        => $image ?: null,
            'image_srcset' => $image ? self::safe_srcset( $result['image_srcset'] ?? '' ) : '',
            'image_width'  => $image ? max( 0, (int) ( $result['image_width'] ?? 0 ) ) : 0,
            'image_height' => $image ? max( 0, (int) ( $result['image_height'] ?? 0 ) ) : 0,
            'image_alt'    => $image ? self::plain_text( $result['image_alt'] ?? '', 160 ) : '',
            'image_shape'  => $shape,
            'meta'         => self::plain_text( $result['meta'] ?? '', 180 ),
            'badges'       => $badges,
            '_score'       => (float) ( $result['score'] ?? 0 ),
            '_sort_date'   => self::sort_timestamp( $result['sort_date'] ?? '' ),
            '_provider_order' => (int) ( $descriptor['order'] ?? 100 ),
        ];
    }

    public static function public_projection( array $result ) {
        unset( $result['_score'], $result['_sort_date'], $result['_provider_order'] );
        return $result;
    }

    private static function plain_text( $value, $limit ) {
        $value = iarf_plain_text( $value );
        return mb_substr( $value, 0, (int) $limit );
    }

    private static function safe_url( $value ) {
        $value = trim( (string) $value );
        if ( $value === '' || $value === '#' ) return '';
        if ( str_starts_with( $value, '/' ) && ! str_starts_with( $value, '//' ) ) {
            return esc_url_raw( $value );
        }
        $parts = wp_parse_url( $value );
        $scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) return '';
        return esc_url_raw( $value, [ 'http', 'https' ] );
    }

    private static function safe_srcset( $value ) {
        $safe = [];
        foreach ( explode( ',', (string) $value ) as $candidate ) {
            $candidate = trim( $candidate );
            if ( $candidate === '' ) continue;
            if ( ! preg_match( '/^(\S+)(?:\s+(\d+(?:w|x)))?$/', $candidate, $match ) ) continue;
            $url = self::safe_url( $match[1] );
            if ( $url === '' ) continue;
            $safe[] = $url . ( ! empty( $match[2] ) ? ' ' . $match[2] : '' );
        }
        return implode( ', ', $safe );
    }

    private static function sort_timestamp( $value ) {
        if ( is_numeric( $value ) ) return (int) $value;
        $timestamp = strtotime( (string) $value );
        return $timestamp ?: 0;
    }
}
