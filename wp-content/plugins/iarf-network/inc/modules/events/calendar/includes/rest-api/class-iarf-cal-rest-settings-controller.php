<?php
/**
 * Calendar REST API Settings Controller
 *
 * @package IARF_Calendar
 */

class IARF_Cal_REST_Settings_Controller extends WP_REST_Controller {

    protected $namespace = 'iarf-cal/v1';

    public function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    public function register_routes() {
        register_rest_route($this->namespace, '/settings', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'get_settings'), 'permission_callback' => array($this, 'permission_check'), 'iarf_mcp' => array('summary' => 'Read Network-owned calendar page and event permalink settings.', 'side_effects' => 'none')),
            array('methods' => WP_REST_Server::EDITABLE, 'callback' => array($this, 'update_settings'), 'permission_callback' => array($this, 'permission_check'), 'args' => $this->get_settings_schema()['properties'], 'iarf_mcp' => array('summary' => 'Partially update calendar page and event permalink settings.', 'semantics' => 'merge', 'patch_supported' => false, 'side_effects' => 'Changes public calendar routing; flush rewrite rules after changing event_url_base.')),
            'schema' => array($this, 'get_settings_schema'),
        ));
    }

    public function permission_check($request) {
        return current_user_can('manage_options');
    }

    public function get_settings($request) {
        $settings = array(
            'default_page'   => (int) get_option('iarf_cal_default_page', 0),
            'event_url_base' => get_option('iarf_cal_event_url_base', 'event'),
        );
        return new WP_REST_Response($settings, 200);
    }

    public function update_settings($request) {
        if (isset($request['default_page'])) update_option('iarf_cal_default_page', intval($request['default_page']));
        if (isset($request['event_url_base'])) update_option('iarf_cal_event_url_base', sanitize_text_field($request['event_url_base']));
        return $this->get_settings($request);
    }

    public function get_settings_schema() {
        return array(
            '$schema'    => 'http://json-schema.org/draft-04/schema#',
            'title'      => 'settings',
            'type'       => 'object',
            'properties' => array(
                'default_page' => array('type' => 'integer'),
                'event_url_base' => array('type' => 'string'),
            ),
        );
    }
}
