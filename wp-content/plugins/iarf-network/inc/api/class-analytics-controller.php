<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Analytics_Controller {
    private $service;

    public function __construct( IARF_Analytics_Service $service ) {
        $this->service = $service;
    }

    public function register_routes() {
        $ns = 'iarf/v1';

        register_rest_route( $ns, '/admin/stats/overview', [
            'methods' => 'GET',
            'callback' => [$this, 'get_stats_overview'],
            'args' => [
                'days' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 3650,
                ],
            ],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route( $ns, '/admin/stats/activity', [
            'methods' => 'GET',
            'callback' => [$this, 'get_stats_log'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route( $ns, '/admin/stats/users', [
            'methods' => 'GET',
            'callback' => [$this, 'get_stats_users'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route( $ns, '/admin/stats/demographics', [
            'methods' => 'GET',
            'callback' => [$this, 'get_stats_demographics'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route( $ns, '/admin/stats/prefs', [
            'methods' => ['GET', 'POST'],
            'callback' => [$this, 'manage_stats_prefs'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route( $ns, '/admin/stats/settings', [
            'methods' => ['GET', 'POST'],
            'callback' => [$this, 'manage_stats_settings'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route( $ns, '/analytics/visit', [
            'methods' => 'POST',
            'callback' => [$this, 'record_visit'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route( $ns, '/analytics/search', [
            'methods' => 'POST',
            'callback' => [$this, 'record_search'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route( $ns, '/analytics/impressions', [
            'methods' => 'POST',
            'callback' => [$this, 'record_impressions'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route( $ns, '/admin/stats/purge', [
            'methods' => 'POST',
            'callback' => [$this, 'purge_stats'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
    }

    public function get_stats_overview($request) {
        $raw_days = $request->get_param('days');
        if ( $raw_days === null ) {
            $days = 30;
        } elseif ( is_int( $raw_days ) ) {
            $days = $raw_days;
        } elseif ( is_string( $raw_days ) && preg_match( '/^[0-9]+$/D', $raw_days ) ) {
            $days = (int) $raw_days;
        } else {
            return new WP_Error( 'invalid_analytics_days', 'The analytics range must be an integer between 1 and 3650 days.', [ 'status' => 400 ] );
        }
        if ( $days < 1 || $days > 3650 ) {
            return new WP_Error( 'invalid_analytics_days', 'The analytics range must be an integer between 1 and 3650 days.', [ 'status' => 400 ] );
        }
        return rest_ensure_response($this->service->get_stats_overview($days));
    }

    public function get_stats_log($request) {
        $page = $request->get_param('page') ?? 1;
        $exclude_str = $request->get_param('exclude');
        return rest_ensure_response($this->service->get_stats_log($page, $exclude_str));
    }

    public function get_stats_users($request) {
        $page = $request->get_param('page') ?: 1;
        $search = $request->get_param('search');
        $orderby = $request->get_param('orderby') ?: 'last_login';
        return rest_ensure_response($this->service->get_stats_users($page, $search, $orderby));
    }

    public function get_stats_demographics() {
        return rest_ensure_response($this->service->get_stats_demographics());
    }

    public function manage_stats_prefs($request) {
        if ($request->get_method() === 'POST') {
            return rest_ensure_response( iarf_dispatch_admin_rest_command(
                'analytics.preferences.update',
                $request
            ) );
        }
        return rest_ensure_response($this->service->get_stats_prefs());
    }

    public function manage_stats_settings($request) {
        if ( $request->get_method() === 'POST' ) {
            return rest_ensure_response( iarf_dispatch_admin_rest_command(
                'analytics.settings.update',
                $request
            ) );
        }
        return rest_ensure_response( $this->service->get_stats_settings() );
    }

    public function record_visit() {
        $limited = $this->rate_limited( 'analytics_visit', 120 );
        if ( is_wp_error( $limited ) ) return $limited;
        return rest_ensure_response($this->service->record_visit(get_current_user_id()));
    }

    public function record_search($request) {
        $limited = $this->rate_limited( 'analytics_search', 60 );
        if ( is_wp_error( $limited ) ) return $limited;
        $params = $request->get_json_params();
        return rest_ensure_response($this->service->record_search(get_current_user_id(), $params));
    }

    public function record_impressions($request) {
        $limited = $this->rate_limited( 'analytics_impressions', 120 );
        if ( is_wp_error( $limited ) ) return $limited;
        $params = $request->get_json_params();
        return rest_ensure_response($this->service->record_impressions(get_current_user_id(), $params));
    }

    private function rate_limited( $bucket, $limit ) {
        if ( ! function_exists( 'iarf_rate_limit_current_user' ) ) return false;
        $window = defined( 'MINUTE_IN_SECONDS' ) ? MINUTE_IN_SECONDS : 60;
        return iarf_rate_limit_current_user( $bucket, $limit, $window );
    }

    public function purge_stats($request) {
        return rest_ensure_response( iarf_dispatch_admin_rest_command(
            'analytics.stats.purge',
            $request
        ) );
    }
}
