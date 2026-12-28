<?php
/**
 * Path comparisons for the MCP guards.
 *
 * WordPress matches REST routes without regard to case, so the gateway decides
 * on a path as WordPress routes it. Every guard that compares a path goes
 * through these helpers, so the rule lives in one place. Values captured from
 * a path are validated by their own rules, as written.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_MCP_Path {
    /** Match a delimited pattern without regard to case. */
    public static function match( string $pattern, string $path, ?array &$captures = null ): bool {
        return 1 === preg_match( $pattern . 'i', $path, $captures );
    }

    public static function starts_with( string $path, string $prefix ): bool {
        return 0 === strncasecmp( $path, $prefix, strlen( $prefix ) );
    }

    /** The boundary itself, or a path below it. */
    public static function within( string $path, string $boundary ): bool {
        return self::equals( $path, $boundary ) || self::starts_with( $path, rtrim( $boundary, '/' ) . '/' );
    }

    public static function equals( string $path, string $expected ): bool {
        return 0 === strcasecmp( $path, $expected );
    }

    /** @param string[] $expected */
    public static function one_of( string $path, array $expected ): bool {
        foreach ( $expected as $candidate ) {
            if ( self::equals( $path, $candidate ) ) return true;
        }
        return false;
    }
}
