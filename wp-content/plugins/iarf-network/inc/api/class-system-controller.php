<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_System_Controller {
    private $service;

    public function __construct( IARF_System_Service $service ) {
        $this->service = $service;
    }

    public function register_routes() {
        $ns = 'iarf/v1';
        $forum_themes_arg = [
            'type' => 'array',
            'maxItems' => 100,
            'description' => 'Complete sitewide activity-theme list when supplied. Themes are broad editorial/navigation lanes; changing this list is taxonomy administration, not part of ordinary posting.',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'slug' => [ 'type' => 'string', 'maxLength' => 64, 'description' => 'Stable slug referenced by activity.theme.' ],
                    'label' => [ 'type' => 'string', 'maxLength' => 160, 'description' => 'Human-readable editorial lane name.' ],
                    'description' => [ 'type' => 'string', 'maxLength' => 500, 'description' => 'When authors should use this theme.' ],
                    'color' => [ 'type' => 'string', 'pattern' => '^(#[A-Fa-f0-9]{6})?$', 'description' => 'Navigation accent color.' ],
                ],
                'required' => [ 'slug', 'label' ],
                'additionalProperties' => false,
            ],
        ];

        // Current authenticated actor
        register_rest_route($ns, '/me', [
            'methods' => 'GET',
            'callback' => [$this, 'get_current_actor'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'iarf_mcp' => [
                'summary' => 'Identify the authenticated actor and their effective Network permission scope before performing writes.',
                'side_effects' => 'none',
                'response_contract' => 'Returns actor ID, login, slug, name, roles, curated capabilities, account state, policy decisions, and MCP gateway/action scope.',
            ],
        ]);

        // Global Admin Settings
        register_rest_route($ns, '/admin/settings/global', [
            'methods' => 'GET',
            'callback' => [$this, 'get_global_settings'],
            'permission_callback' => function() { return is_user_logged_in(); }, // Read access to all logged in users for themes
            'iarf_mcp' => [
                'summary' => 'Read the configured sitewide activity themes before choosing activity.theme. Use an exact forum_themes[].slug or omit theme for General.',
                'side_effects' => 'none',
                'response_contract' => 'Returns forum_themes entries with slug, label, description, and color, plus feed_image_style.',
            ],
        ]);

        register_rest_route($ns, '/admin/settings/global', [
            'methods' => 'POST',
            'callback' => [$this, 'update_global_settings'],
            'permission_callback' => function() { return current_user_can('manage_options'); },
            'args' => [
                'feed_image_style' => [ 'type' => 'string', 'enum' => [ 'full', 'half' ] ],
                'forum_themes' => $forum_themes_arg,
            ],
            'iarf_mcp' => [
                'summary' => 'Administer global feed presentation or replace the complete sitewide activity-theme taxonomy. Read first; do not modify themes merely to publish an activity.',
                'semantics' => 'merge',
                'replacement_fields' => [ 'forum_themes' ],
                'side_effects' => 'Changing forum_themes affects activity authoring choices, theme navigation, subscriptions, and how existing theme slugs are presented.',
            ],
        ]);

        // Bulk Notification Prefs
        register_rest_route($ns, '/admin/notifications/bulk-set-groups', [
            'methods' => 'POST',
            'callback' => [$this, 'admin_bulk_set_group_prefs'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        // Push Notifications
        register_rest_route($ns, '/push/subscribe', [
            'methods' => 'POST',
            'callback' => [$this, 'save_push_subscription'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);
        register_rest_route($ns, '/push/devices', [
            'methods' => 'GET',
            'callback' => [$this, 'list_push_devices'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);
        register_rest_route($ns, '/push/devices/(?P<id>[a-f0-9]{24})', [
            'methods' => 'DELETE',
            'callback' => [$this, 'revoke_push_device'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);
        register_rest_route($ns, '/push/devices/(?P<id>[a-f0-9]{24})/test', [
            'methods' => 'POST',
            'callback' => [$this, 'test_push_device'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        // Global Link Preview
        register_rest_route($ns, '/link-preview', [
            'methods' => 'GET',
            'callback' => [$this, 'get_link_preview'],
            'permission_callback' => 'iarf_rest_require_approved_user'
        ]);
    }

    public function get_current_actor($request) {
        return rest_ensure_response($this->service->get_current_actor());
    }

    public function get_global_settings($request) {
        return rest_ensure_response($this->service->get_global_settings());
    }

    public function update_global_settings($request) {
        return rest_ensure_response( iarf_dispatch_admin_rest_command(
            'system.global-settings.update',
            $request
        ) );
    }

    public function admin_bulk_set_group_prefs($request) {
        return rest_ensure_response( iarf_dispatch_admin_rest_command(
            'notifications.preferences.bulk-update',
            $request
        ) );
    }

    public function save_push_subscription($request) {
        return rest_ensure_response($this->service->save_push_subscription($request->get_json_params()));
    }

    public function list_push_devices() {
        $service = new IARF_Push_Device_Service();
        return rest_ensure_response( [
            'devices' => $service->list_devices( get_current_user_id() ),
            'limit'   => IARF_Push_Device_Service::MAX_DEVICES,
        ] );
    }

    public function revoke_push_device($request) {
        $service = new IARF_Push_Device_Service();
        return rest_ensure_response( $service->revoke( get_current_user_id(), $request['id'] ) );
    }

    public function test_push_device($request) {
        $limited = function_exists( 'iarf_rate_limit_current_user' )
            ? iarf_rate_limit_current_user( 'push_device_test', 3, HOUR_IN_SECONDS )
            : false;
        if ( is_wp_error( $limited ) ) return $limited;

        $service = new IARF_Push_Device_Service();
        $devices = $service->transport_devices( get_current_user_id(), $request['id'] );
        if ( empty( $devices ) ) {
            return new WP_Error( 'push_device_not_found', 'That notification device is not active.', [ 'status' => 404 ] );
        }

        $sent = iarf_send_web_push(
            get_current_user_id(),
            [
                'title' => iarf_network_name(),
                'body'  => 'Test notification delivered successfully.',
                'url'   => home_url( '/network/' ),
                'tag'   => 'iarf-push-test',
            ],
            $request['id']
        );
        if ( ! $sent ) {
            return new WP_Error( 'push_test_failed', 'The test notification could not be delivered.', [ 'status' => 502 ] );
        }
        return rest_ensure_response( [ 'success' => true ] );
    }

    public function get_link_preview($request) {
        $limited = function_exists( 'iarf_rate_limit_current_user' )
            ? iarf_rate_limit_current_user( 'link_preview', 30, MINUTE_IN_SECONDS )
            : false;
        if ( is_wp_error( $limited ) ) return $limited;

        $url = $request->get_param('url');
        if ( empty($url) ) return new WP_Error('missing_url', 'URL is required', ['status' => 400]);
        $preview = $this->service->get_link_preview($url);
        if ( $preview instanceof WP_REST_Response && is_array( $preview->get_data() ) ) {
            IARF_Link_Preview_Picture::remember( get_current_user_id(), (string) ( $preview->get_data()['image'] ?? '' ) );
        }
        return $preview;
    }
}
