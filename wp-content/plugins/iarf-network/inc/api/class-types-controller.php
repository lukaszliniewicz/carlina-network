<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Types_Controller {
    private $service;

    public function __construct( IARF_Types_Service $service ) {
        $this->service = $service;
    }

    public function register_routes() {
        $ns = 'iarf/v1';
        
        // --- MEMBER TYPES ---
        register_rest_route($ns, '/admin/member-types', [
            'methods' => 'GET',
            'callback' => [$this, 'get_member_types'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
        register_rest_route($ns, '/admin/member-types', [
            'methods' => 'POST',
            'callback' => [$this, 'save_member_type'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
        register_rest_route($ns, '/admin/member-types/(?P<slug>[\w-]+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'delete_member_type'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
        register_rest_route($ns, '/admin/member-types/(?P<slug>[\w-]+)/members', [
            'methods' => 'GET',
            'callback' => [$this, 'get_type_members'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
        register_rest_route($ns, '/admin/member-types/(?P<slug>[\w-]+)/members', [
            'methods' => 'POST',
            'callback' => [$this, 'set_type_members'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
        
        // --- GROUP TYPES ---
        register_rest_route($ns, '/admin/group-types', [
            'methods' => 'GET',
            'callback' => [$this, 'get_group_types'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
        register_rest_route($ns, '/admin/group-types', [
            'methods' => 'POST',
            'callback' => [$this, 'save_group_type'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
        register_rest_route($ns, '/admin/group-types/(?P<slug>[\w-]+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'delete_group_type'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
        register_rest_route($ns, '/admin/group-types/(?P<slug>[\w-]+)/groups', [
            'methods' => 'GET',
            'callback' => [$this, 'get_type_groups'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
        register_rest_route($ns, '/admin/group-types/(?P<slug>[\w-]+)/groups', [
            'methods' => 'POST',
            'callback' => [$this, 'set_type_groups'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
    }

    public function get_member_types() { return rest_ensure_response($this->service->get_member_types()); }
    public function save_member_type($request) { return rest_ensure_response($this->service->save_member_type($request->get_json_params())); }
    public function delete_member_type($request) { return rest_ensure_response($this->service->delete_member_type($request['slug'])); }
    public function get_type_members($request) { return rest_ensure_response($this->service->get_type_members($request['slug'])); }
    public function set_type_members($request) { return rest_ensure_response($this->service->set_type_members($request['slug'], $request->get_json_params())); }
    
    public function get_group_types() { return rest_ensure_response($this->service->get_group_types()); }
    public function save_group_type($request) { return rest_ensure_response($this->service->save_group_type($request->get_json_params())); }
    public function delete_group_type($request) { return rest_ensure_response($this->service->delete_group_type($request['slug'])); }
    public function get_type_groups($request) { return rest_ensure_response($this->service->get_type_groups($request['slug'])); }
    public function set_type_groups($request) { return rest_ensure_response($this->service->set_type_groups($request['slug'], $request->get_json_params())); }
}
