<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Where a contacts request comes from: the app, an agent or another API client.
 *
 * Agents read outside email and web pages and can be steered by what they
 * read, so a group may keep them out, let them read only, and never lets them
 * loosen a restriction or change settings. The software recognises the routes
 * it can: an MCP session (agent) and an application password (API client). An
 * agent driving a member's signed-in browser looks like the member.
 */
final class IARF_Group_Contacts_Request_Origin {
    public const APP = 'app';
    public const AGENT = 'agent';
    public const API = 'api';

    /** @var string|null Set by tests and by callers that already know the origin. */
    private static $override = null;

    public static function current(): string {
        if ( null !== self::$override ) return self::$override;
        if ( self::has_mcp_context() ) return self::AGENT;
        if ( self::has_application_password() ) return self::API;
        return self::APP;
    }

    public static function is_external(): bool {
        return self::APP !== self::current();
    }

    /** Pin the origin, or pass null to detect it again. */
    public static function override( ?string $origin ): void {
        self::$override = in_array( $origin, [ self::APP, self::AGENT, self::API ], true ) ? $origin : null;
    }

    private static function has_application_password(): bool {
        $uuid = null;
        if ( function_exists( 'rest_get_authenticated_app_password' ) ) {
            $uuid = rest_get_authenticated_app_password();
        } elseif ( ! empty( $GLOBALS['wp_rest_application_password_uuid'] ) ) {
            $uuid = $GLOBALS['wp_rest_application_password_uuid'];
        }
        return is_string( $uuid ) && '' !== $uuid;
    }

    /** Both MCP servers of a site (Network and site administration) authenticate through MCP Connect. */
    private static function has_mcp_context(): bool {
        if ( class_exists( 'IARF_MCP_Connect_Adapter', false ) ) {
            try {
                if ( IARF_MCP_Connect_Adapter::instance()->is_oauth() ) return true;
            } catch ( Throwable $failure ) {
                // An unreadable context is treated as an agent: the narrower rights.
                return true;
            }
        }
        if ( ! class_exists( '\\WpMcpConnect\\WordPress\\Plugin', false ) ) return false;
        try {
            $plugin = \WpMcpConnect\WordPress\Plugin::instance();
            if ( ! is_object( $plugin ) || ! in_array( 'currentContext', get_class_methods( $plugin ), true ) ) {
                return false;
            }
            return is_object( $plugin->currentContext() );
        } catch ( Throwable $failure ) {
            return true;
        }
    }
}
