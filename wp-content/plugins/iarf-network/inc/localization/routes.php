<?php
/** Native routes; inclusion and lifecycle are owned by the plugin bootstrap. */
if ( ! defined( 'ABSPATH' ) ) exit;

function iarf_register_activity_translation_routes() {
    $controller = new IARF_Translation_Controller();
    $routes = [
        '/translations/settings' => [ 'GET' => 'settings', 'POST' => 'settings' ],
        '/translations/activity/(?P<id>\d+)' => [ 'GET' => 'source' ],
        '/translations/activity/(?P<id>\d+)/draft' => [ 'POST' => 'save_draft' ],
        '/translations/activity/(?P<id>\d+)/transition' => [ 'POST' => 'transition' ],
        '/translations/runs' => [ 'POST' => 'start', 'GET' => 'runs_list' ],
        '/translations/runs/overview' => [ 'GET' => 'overview' ],
        '/translations/runs/(?P<run_id>[a-f0-9-]{36})' => [ 'GET' => 'status' ],
        '/translations/runs/(?P<run_id>[a-f0-9-]{36})/(?P<action>claim|get_batch|renew|release|submit|cancel)' => [ 'POST' => 'claim' ],
    ];
    foreach ( $routes as $path => $methods ) {
        $endpoints = [];
        foreach ( $methods as $method => $action ) {
            $schema = IARF_Translation_Controller::schema( $action );
            $args = $schema['properties'];
            foreach ( $schema['required'] as $key ) $args[ $key ]['required'] = true;
            if ( str_contains( $path, '(?P<id>' ) ) {
                unset( $args['activity_id'] );
                $args['id'] = [ 'type' => 'integer', 'minimum' => 1 ];
                if ( 'GET' === $method ) $args['action'] = [ 'type' => 'string', 'enum' => [ 'source', 'list' ], 'default' => 'source' ];
            }
            if ( 'GET' === $method && 'settings' === $action ) $args = [];
            // Run action requirements differ; the controller validates the selected closed schema.
            if ( str_contains( $path, '(?P<action>' ) ) {
                $args = [];
                foreach ( [ 'claim', 'get_batch', 'renew', 'release', 'submit', 'cancel' ] as $run_action ) {
                    $args = array_merge( $args, IARF_Translation_Controller::schema( $run_action )['properties'] );
                }
                // WordPress merges route defaults into get_params(), so a default from one
                // action would become an unknown parameter for every other action here.
                foreach ( $args as $name => $arg ) unset( $args[ $name ]['default'] );
                $args['action'] = [ 'type' => 'string', 'enum' => [ 'claim', 'get_batch', 'renew', 'release', 'submit', 'cancel' ] ];
            }
            $endpoints[] = [ 'methods' => $method, 'callback' => [ $controller, 'handle' ], 'permission_callback' => [ $controller, 'authorize_admin' ], 'args' => $args ];
        }
        register_rest_route( 'iarf/v1', $path, $endpoints );
    }
}
add_action( 'rest_api_init', 'iarf_register_activity_translation_routes' );

/** Event review routes live under the calendar namespace and stay administrator-only. */
function iarf_register_event_translation_routes() {
    IARF_Event_Translation_Controller::register_routes();
}
add_action( 'rest_api_init', 'iarf_register_event_translation_routes' );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf-cal translations', 'IARF_Event_Translation_Command' );
}
