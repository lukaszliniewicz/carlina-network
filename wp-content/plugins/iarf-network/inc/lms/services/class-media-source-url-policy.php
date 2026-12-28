<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Delivery endpoints are projections, not durable physical media sources. */
final class IARF_LMS_Media_Source_URL_Policy {
    public static function is_delivery_url( $url ) {
        $parts = parse_url( trim( (string) $url ) );
        if ( ! is_array( $parts ) ) return false;
        $query = [];
        parse_str( $parts['query'] ?? '', $query );
        $path = rawurldecode( (string) ( $parts['path'] ?? '' ) );
        if ( isset( $query['rest_route'] ) && is_string( $query['rest_route'] ) ) {
            $route = $query['rest_route'];
        } elseif ( false !== ( $offset = strpos( $path, '/wp-json/' ) ) ) {
            $route = substr( $path, $offset + strlen( '/wp-json' ) );
        } else {
            return false;
        }
        // Match route identities rather than the current host: dev clones and
        // migrated data may still carry a production hostname.
        return (bool) preg_match(
            '~^/(?:iarf-lms/v1/courses/[0-9]+/(?:attachments/[0-9]+/download|syllabus/[0-9]+/download/(?:media|subtitle))|free-library/v1/downloads/(?:item|version)/[0-9]+)/?$~',
            $route
        );
    }
}
