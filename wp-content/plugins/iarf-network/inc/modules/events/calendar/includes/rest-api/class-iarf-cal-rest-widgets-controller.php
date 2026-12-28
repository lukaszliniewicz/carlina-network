<?php
/**
 * Calendar REST API Widgets Controller
 *
 * @package IARF_Calendar
 */

class IARF_Cal_REST_Widgets_Controller extends WP_REST_Controller {

    protected $namespace = 'iarf-cal/v1';

    public function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    public function register_routes() {
        register_rest_route($this->namespace, '/widgets', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'get_items'), 'permission_callback' => array($this, 'permission_check'), 'iarf_mcp' => array('summary' => 'List reusable calendar shortcode/widget configurations.', 'side_effects' => 'none')),
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'create_item'), 'permission_callback' => array($this, 'permission_check'), 'iarf_mcp' => array('summary' => 'Save a reusable calendar shortcode/widget configuration.', 'semantics' => 'create', 'side_effects' => 'Creates an administrative widget preset; it is not rendered publicly until its shortcode is placed.')),
        ));
        register_rest_route($this->namespace, '/widgets/(?P<id>[\d]+)', array(
            array('methods' => WP_REST_Server::DELETABLE, 'callback' => array($this, 'delete_item'), 'permission_callback' => array($this, 'permission_check'), 'iarf_mcp' => array('summary' => 'Delete a reusable calendar widget configuration.', 'side_effects' => 'Existing placed shortcode text remains but may no longer resolve its saved preset.')),
        ));
    }

    public function permission_check() {
        return current_user_can('edit_posts');
    }

    public function get_items($request) {
        return new WP_REST_Response(IARF_Cal_Database::get_widgets(), 200);
    }

    public function create_item($request) {
        $params = $request->get_json_params();
        $name = sanitize_text_field($params['name']);
        $shortcode = sanitize_text_field($params['shortcode']);
        $config = wp_json_encode($params['config']);

        if (empty($name)) return new WP_Error('rest_invalid_param', 'Name is required', array('status' => 400));

        $id = IARF_Cal_Database::save_widget(array(
            'name' => $name,
            'shortcode' => $shortcode,
            'config' => $config
        ));

        if ($id) {
            return new WP_REST_Response(array('success' => true, 'id' => $id), 201);
        }
        return new WP_Error('rest_db_error', 'Failed to save widget', array('status' => 500));
    }

    public function delete_item($request) {
        $id = (int) $request['id'];
        if (IARF_Cal_Database::delete_widget($id)) {
            return new WP_REST_Response(array('success' => true), 200);
        }
        return new WP_Error('rest_db_error', 'Failed to delete widget', array('status' => 500));
    }
}
