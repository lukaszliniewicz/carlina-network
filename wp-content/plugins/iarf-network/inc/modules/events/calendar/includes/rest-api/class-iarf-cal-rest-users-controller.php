<?php
/**
 * Calendar REST API Users Controller
 *
 * @package IARF_Calendar
 */

class IARF_Cal_REST_Users_Controller extends WP_REST_Controller {

    protected $namespace = 'iarf-cal/v1';

    public function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    public function register_routes() {
        register_rest_route($this->namespace, '/users/search', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'search_users'), 'permission_callback' => 'is_user_logged_in', 'args' => array('search' => array('required' => true)), 'iarf_mcp' => array('summary' => 'Search Network users for calendar attendee/contact assignment.', 'side_effects' => 'none')),
        ));
        register_rest_route($this->namespace, '/groups', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'get_groups'), 'permission_callback' => '__return_true', 'iarf_mcp' => array('summary' => 'List BuddyPress groups selectable as event owners.', 'side_effects' => 'none')),
        ));
    }

    public function search_users($request) {
        $search_term = sanitize_text_field($request['search']);
        $length = function_exists('mb_strlen') ? mb_strlen($search_term, 'UTF-8') : strlen($search_term);
        if ($length < 3) return new WP_REST_Response(array(), 200);

        // Accounts that are not approved are not offered. When the approval list cannot be read, nobody is.
        $unapproved_ids = function_exists('iarf_unapproved_user_ids') ? iarf_unapproved_user_ids() : false;
        if (false === $unapproved_ids) return new WP_REST_Response(array(), 200);

        // The roster form copies the address into the participant it saves, so only administrators get it, and only
        // administrators search by login. The term is escaped by get_users() itself, so it is passed as typed.
        $can_view_email = current_user_can('manage_options');
        $users = get_users(array(
            'search' => '*' . $search_term . '*',
            'search_columns' => $can_view_email
                ? array('display_name', 'user_email', 'user_login')
                : array('display_name'),
            'exclude' => $unapproved_ids,
            'number' => 10,
        ));

        $results = array_map(function($user) use ($can_view_email) {
            $result = array(
                'ID' => $user->ID,
                'display_name' => $user->display_name,
                'avatar_url' => get_avatar_url($user->ID),
            );
            if ($can_view_email) $result['user_email'] = $user->user_email;
            return $result;
        }, $users);

        return new WP_REST_Response($results, 200);
    }

    public function get_groups($request) {
        if (!function_exists('groups_get_groups')) return new WP_REST_Response(array(), 200);

        $groups = groups_get_groups(array('per_page' => 100));
        $data = array();
        if (!empty($groups['groups'])) {
            foreach ($groups['groups'] as $group) {
                $data[] = array('id' => $group->id, 'name' => $group->name);
            }
        }
        return new WP_REST_Response($data, 200);
    }
}
