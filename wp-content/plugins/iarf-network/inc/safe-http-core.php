<?php
/**
 * Bounded, SSRF-resistant metadata fetching for user-supplied links.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! function_exists( 'iarf_safe_http_resolve_host' ) ) {
    function iarf_safe_http_resolve_host( $host ) {
        $host = strtolower( rtrim( (string) $host, '.' ) );
        if ( $host === '' || $host === 'localhost' || str_ends_with( $host, '.localhost' ) ) {
            return new WP_Error( 'unsafe_url', 'The requested URL is not publicly reachable.', [ 'status' => 400 ] );
        }

        if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
            $addresses = [ $host ];
        } else {
            if ( ! function_exists( 'dns_get_record' ) ) {
                return new WP_Error( 'unsafe_url', 'The requested URL is not publicly reachable.', [ 'status' => 400 ] );
            }
            $records = @dns_get_record( $host, DNS_A | DNS_AAAA );
            $addresses = [];
            foreach ( is_array( $records ) ? $records : [] as $record ) {
                $address = (string) ( $record['ip'] ?? $record['ipv6'] ?? '' );
                if ( $address !== '' ) $addresses[] = $address;
            }
        }

        if ( empty( $addresses ) ) {
            return new WP_Error( 'unsafe_url', 'The requested URL is not publicly reachable.', [ 'status' => 400 ] );
        }
        foreach ( array_unique( $addresses ) as $address ) {
            if (
                filter_var(
                    $address,
                    FILTER_VALIDATE_IP,
                    FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
                ) === false
            ) {
                return new WP_Error( 'unsafe_url', 'The requested URL is not publicly reachable.', [ 'status' => 400 ] );
            }
        }

        return array_values( array_unique( $addresses ) );
    }
}

function iarf_normalize_public_http_url( $url ) {
    $client = $GLOBALS['iarf_safe_http_client'] ?? null;
    if ( $client instanceof IARF_Safe_HTTP_Client ) {
        return $client->normalize( $url );
    }

    $url = trim( (string) $url );
    if ( $url === '' || strlen( $url ) > 2048 ) {
        return new WP_Error( 'invalid_url', 'A valid public URL is required.', [ 'status' => 400 ] );
    }

    $parts = wp_parse_url( $url );
    $scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
    if (
        ! is_array( $parts )
        || ! in_array( $scheme, [ 'http', 'https' ], true )
        || empty( $parts['host'] )
        || isset( $parts['user'] )
        || isset( $parts['pass'] )
    ) {
        return new WP_Error( 'invalid_url', 'A valid public URL is required.', [ 'status' => 400 ] );
    }

    $url = esc_url_raw( $url, [ 'http', 'https' ] );
    if ( $url === '' || ! wp_http_validate_url( $url ) ) {
        return new WP_Error( 'unsafe_url', 'The requested URL is not publicly reachable.', [ 'status' => 400 ] );
    }
    $resolved = iarf_safe_http_resolve_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
    if ( is_wp_error( $resolved ) ) return $resolved;

    return $url;
}

function iarf_get_safe_link_preview( $url ) {
    $client = $GLOBALS['iarf_safe_http_client'] ?? null;
    if ( ! $client instanceof IARF_Safe_HTTP_Client ) {
        return new WP_Error( 'safe_http_unavailable', 'The public-resource fetch service is unavailable.', [ 'status' => 503 ] );
    }
    $preview = $client->get_link_preview( $url );
    return is_wp_error( $preview ) ? $preview : rest_ensure_response( $preview );
}

/**
 * Shared fail-closed boundary for ecosystem plugins that fetch a member-
 * supplied public resource.
 */
function iarf_fetch_safe_public_resource( $url, array $options ) {
    $client = $GLOBALS['iarf_safe_http_client'] ?? null;
    if ( ! $client instanceof IARF_Safe_HTTP_Client ) {
        return new WP_Error(
            'safe_http_unavailable',
            'The public-resource fetch service is unavailable.',
            [ 'status' => 503 ]
        );
    }
    return $client->get_public_resource( $url, $options );
}
