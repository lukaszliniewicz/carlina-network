<?php
/**
 * Optional Library delegation source for bounded native LMS service dispatch.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** Scope aliases convey no native course, group or editorial permission. */
final class IARF_MCP_Library_Delegation_Source {
    private static bool $registered = false;

    public static function register(): void {
        if ( self::$registered ) return;
        add_filter( 'free_library_oauth_delegation_sources', [ __CLASS__, 'sources' ] );
        self::$registered = true;
    }

    /** @param array<string,array<string,string>> $sources Trusted source registrations. */
    public static function sources( array $sources ): array {
        $mapping = [
            'library.read' => 'network.read',
            'library.content.write' => 'network.write',
            'library.import' => 'network.write',
        ];
        if ( isset( $sources['network'] ) && $sources['network'] !== $mapping ) {
            throw new InvalidArgumentException( 'Conflicting Library delegation source.' );
        }
        $sources['network'] = $mapping;
        return $sources;
    }
}
