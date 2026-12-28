<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Group_Controller {
    protected $service;

    public function __construct( IARF_Group_Service $service ) {
        $this->service = $service;
    }

    public function register_routes() {
        $ns = 'iarf/v1';

        register_rest_route($ns, '/groups/(?P<id>\d+)/settings', [
            'methods' => 'GET',
            'callback' => [$this, 'get_settings'],
            'permission_callback' => [$this, 'check_group_access'],
            'iarf_mcp' => [
                'summary' => 'Read group details, enabled features, Drive roots, meeting Drive parent, hierarchy, and the configured broad discussion themes. Before posting group activity, choose an exact forum_themes[].slug or omit theme for General.',
                'side_effects' => 'none',
                'response_contract' => 'iarf_settings.forum_themes entries contain slug, label, description, and color. A theme is a broad editorial/navigation lane; a post title/topic names the specific discussion.',
            ],
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/parent-options', [
            'methods' => 'GET',
            'callback' => [$this, 'get_parent_options'],
            'permission_callback' => [$this, 'check_group_admin']
        ]);

        register_rest_route($ns, '/groups/parent-options', [
            'methods' => 'GET',
            'callback' => [$this, 'get_create_parent_options'],
            'permission_callback' => 'is_user_logged_in'
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/parents', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_parents'],
                'permission_callback' => [$this, 'check_group_admin']
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'request_parent'],
                'permission_callback' => [$this, 'check_group_admin']
            ]
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/parents/(?P<parent_id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'remove_parent'],
            'permission_callback' => 'is_user_logged_in'
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/parents/(?P<parent_id>\d+)/approve', [
            'methods' => 'POST',
            'callback' => [$this, 'approve_parent'],
            'permission_callback' => 'is_user_logged_in'
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/parents/(?P<parent_id>\d+)/reject', [
            'methods' => 'POST',
            'callback' => [$this, 'remove_parent'],
            'permission_callback' => 'is_user_logged_in'
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/settings', [
            'methods' => 'POST',
            'callback' => [$this, 'update_settings'],
            'permission_callback' => [$this, 'check_group_admin'],
            'args' => [
                'name' => [ 'type' => 'string', 'minLength' => 1 ],
                'description' => [ 'type' => 'string', 'description' => 'Safe HTML is accepted.' ],
                'status' => [ 'type' => 'string', 'enum' => [ 'public', 'private', 'hidden' ] ],
                'parent_group_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Compatibility parent relationship field.' ],
                'forum_themes' => [
                    'type' => 'array',
                    'maxItems' => 100,
                    'description' => 'Complete broad discussion-theme taxonomy when supplied. This is group administration and affects authoring choices, navigation, and subscriptions; do not change it merely to publish a post.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'slug' => [ 'type' => 'string', 'maxLength' => 64, 'description' => 'Stable machine slug used by activity.theme and subscriptions.' ],
                            'label' => [ 'type' => 'string', 'maxLength' => 160, 'description' => 'Human-facing navigation label.' ],
                            'color' => [ 'type' => 'string', 'pattern' => '^(#[A-Fa-f0-9]{6})?$', 'description' => 'Navigation accent color.' ],
                            'description' => [ 'type' => 'string', 'maxLength' => 500, 'description' => 'When authors should use this broad theme.' ],
                        ],
                        'required' => [ 'slug', 'label' ],
                        'additionalProperties' => false,
                    ],
                ],
                'features' => [
                    'type' => 'object',
                    'description' => 'Partial feature map; accepted keys are calendar, roster, tasks, work_logs, allow_member_group_mentions, library, meetings, and contacts (where the site offers contacts to groups).',
                    'properties' => [
                        'calendar' => [ 'type' => 'boolean' ],
                        'roster' => [ 'type' => 'boolean' ],
                        'tasks' => [ 'type' => 'boolean' ],
                        'work_logs' => [ 'type' => 'boolean' ],
                        'allow_member_group_mentions' => [ 'type' => 'boolean' ],
                        'library' => [ 'type' => 'boolean' ],
                        'meetings' => [ 'type' => 'boolean' ],
                        'contacts' => [ 'type' => 'boolean' ],
                    ],
                ],
                'meetings_intro' => [
                    'type' => 'string',
                    'maxLength' => 20000,
                    'description' => 'Optional rich text shown above the group Meetings collections; safe HTML is accepted.',
                ],
                'meeting_gdrive_parent' => [
                    'type' => 'object',
                    'description' => 'Drive folder used as the parent for new meeting folders.',
                    'properties' => [
                        'id' => [ 'type' => 'string' ],
                        'name' => [ 'type' => 'string' ],
                    ],
                ],
            ],
            'iarf_mcp' => [
                'summary' => 'Partially update group details, features, hierarchy settings, the Meetings-page introduction, or deliberately replace the group discussion-theme taxonomy. Read settings first; ordinary activity posting should select an existing theme instead.',
                'semantics' => 'merge',
                'patch_supported' => false,
                'replacement_fields' => [ 'forum_themes' ],
                'side_effects' => 'May change group visibility/navigation, hierarchy, the Meetings-page introduction, Drive placement for future meetings, and create a Library collection when enabling the library.',
            ],
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/rosters/(?P<roster_id>\d+)/metadata', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_roster_metadata'],
                'permission_callback' => [$this, 'check_group_access'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'update_roster_metadata'],
                'permission_callback' => [$this, 'check_group_admin'],
                'args' => [
                    'description' => [
                        'type' => 'string',
                        'required' => true,
                        'maxLength' => 20000,
                    ],
                ],
            ],
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/gdrive/search', [
            'methods' => 'GET',
            'callback' => [$this, 'gdrive_search'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route($ns, '/admin/groups-drive', [
            'methods' => 'GET',
            'callback' => [$this, 'admin_get_groups_drive_settings'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route($ns, '/admin/groups/(?P<id>\d+)/drive', [
            'methods' => 'POST',
            'callback' => [$this, 'admin_update_group_drive_settings'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/invites', [
            'methods' => 'POST',
            'callback' => [$this, 'send_invite'],
            'permission_callback' => [$this, 'check_group_member'] 
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/invites/bulk', [
            'methods' => 'POST',
            'callback' => [$this, 'invite_members_bulk'],
            'permission_callback' => [$this, 'check_group_member']
        ]);

        register_rest_route($ns, '/groups/invites/(?P<id>\d+)/accept', [
            'methods' => 'POST',
            'callback' => [$this, 'accept_invite'],
            'permission_callback' => 'is_user_logged_in'
        ]);

        register_rest_route($ns, '/groups/invites/(?P<id>\d+)/reject', [
            'methods' => 'POST',
            'callback' => [$this, 'reject_invite'],
            'permission_callback' => 'is_user_logged_in'
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/members/(?P<user_id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'remove_member'],
            'permission_callback' => [$this, 'check_group_admin']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/members/(?P<user_id>\d+)/promote', [
            'methods' => 'POST',
            'callback' => [$this, 'promote_member'],
            'permission_callback' => [$this, 'check_group_admin']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/add-member', [
            'methods' => 'POST',
            'callback' => [$this, 'add_member_direct'],
            'permission_callback' => [$this, 'check_group_admin']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/add-members', [
            'methods' => 'POST',
            'callback' => [$this, 'add_members_bulk'],
            'permission_callback' => [$this, 'check_group_admin']
        ]);

        register_rest_route( $ns, '/groups/(?P<id>\d+)/pages', [
            'methods' => 'GET',
            'callback' => [$this, 'get_pages'],
            'permission_callback' => [$this, 'check_group_access'],
            'iarf_mcp' => [
                'summary' => 'Read published custom group pages. Mermaid figures use safe stored source; administrators should use /pages/manage before editing.',
                'side_effects' => 'none',
            ],
        ]);

        register_rest_route( $ns, '/groups/(?P<id>\d+)/pages', [
            'methods' => 'POST',
            'callback' => [$this, 'create_page'],
            'permission_callback' => [$this, 'check_group_admin'],
            'args' => self::group_page_args(),
            'iarf_mcp' => [
                'summary' => 'Create a draft or published custom group page. Read iarf://editorial/mermaid-guidance before adding [iarf_mermaid] source.',
                'semantics' => 'create',
                'patch_supported' => false,
                'side_effects' => 'A published standard page changes group navigation and becomes visible to the group audience immediately.',
            ],
        ]);

        register_rest_route( $ns, '/groups/(?P<id>\d+)/pages/manage', [
            'methods' => 'GET',
            'callback' => [$this, 'manage_pages'],
            'permission_callback' => [$this, 'check_group_admin'],
            'iarf_mcp' => [
                'summary' => 'Read all group pages, raw content, render modes, statuses, and expected revisions before a page write.',
                'side_effects' => 'none',
            ],
        ]);

        register_rest_route( $ns, '/groups/(?P<id>\d+)/pages/preview', [
            'methods' => 'POST',
            'callback' => [$this, 'preview_page'],
            'permission_callback' => [$this, 'check_group_admin'],
            'args' => self::group_page_args(),
            'iarf_mcp' => [
                'summary' => 'Preview sanitized standard-page or sandboxed code-page rendering without saving. Use this before Mermaid group-page writes.',
                'semantics' => 'preview',
                'dry_run' => true,
                'side_effects' => 'none',
            ],
        ]);

        register_rest_route( $ns, '/group-pages/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [$this, 'update_page'],
            'permission_callback' => [$this, 'check_page_admin'],
            'args' => self::group_page_args( true ),
            'iarf_mcp' => [
                'summary' => 'Update one owned group page after reading /groups/{group_id}/pages/manage. Mermaid content follows iarf://editorial/mermaid-guidance.',
                'semantics' => 'replace',
                'patch_supported' => false,
                'replacement_fields' => [ 'content' ],
                'concurrency' => 'expected_revision must match the latest management read.',
                'side_effects' => 'Updating a published page changes the live group page immediately and creates a WordPress revision.',
            ],
        ]);

        register_rest_route( $ns, '/group-pages/(?P<id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'delete_page'],
            'permission_callback' => [$this, 'check_page_admin']
        ]);

        register_rest_route( $ns, '/group-pages/(?P<id>\d+)/restore', [
            'methods' => 'POST',
            'callback' => [$this, 'restore_page'],
            'permission_callback' => [$this, 'check_page_admin']
        ]);

        register_rest_route( $ns, '/group-pages/(?P<id>\d+)/revisions', [
            'methods' => 'GET',
            'callback' => [$this, 'page_revisions'],
            'permission_callback' => [$this, 'check_page_admin']
        ]);

        register_rest_route( $ns, '/group-pages/(?P<id>\d+)/revisions/(?P<revision_id>\d+)/restore', [
            'methods' => 'POST',
            'callback' => [$this, 'restore_page_revision'],
            'permission_callback' => [$this, 'check_page_admin']
        ]);

        register_rest_route( $ns, '/groups/(?P<id>\d+)/pages/reorder', [
            'methods' => 'POST',
            'callback' => [$this, 'reorder_pages'],
            'permission_callback' => [$this, 'check_group_admin']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs', [
            'methods' => 'GET',
            'callback' => [$this, 'docs_list_files'],
            'permission_callback' => [$this, 'check_docs_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/folder', [
            'methods' => 'POST',
            'callback' => [$this, 'docs_create_folder'],
            'permission_callback' => [$this, 'check_docs_write_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/create-file', [
            'methods' => 'POST',
            'callback' => [$this, 'docs_create_google_file'],
            'permission_callback' => [$this, 'check_docs_write_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/upload', [
            'methods' => 'POST',
            'callback' => [$this, 'docs_upload_file'],
            'permission_callback' => [$this, 'check_docs_write_access']
        ]);

        // Members reach these; the service decides from the folder's choice who may change the item.
        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/(?P<file_id>[\w-]+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'docs_delete_file'],
            'permission_callback' => [$this, 'check_docs_write_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/(?P<file_id>[\w-]+)/rename', [
            'methods' => 'POST',
            'callback' => [$this, 'docs_rename_file'],
            'permission_callback' => [$this, 'check_docs_write_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/(?P<file_id>[\w-]+)/move', [
            'methods' => 'POST',
            'callback' => [$this, 'docs_move_file'],
            'permission_callback' => [$this, 'check_docs_write_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/(?P<file_id>[\w-]+)/change-policy', [
            'methods' => 'POST',
            'callback' => [$this, 'docs_set_change_policy'],
            'permission_callback' => [$this, 'check_docs_settings_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/sharing/retry', [
            'methods' => 'POST',
            'callback' => [$this, 'docs_retry_sharing'],
            'permission_callback' => [$this, 'check_docs_settings_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/(?P<file_id>[\w-]+)/share', [
            'methods' => 'POST',
            'callback' => [$this, 'docs_share_file'],
            'permission_callback' => [$this, 'check_docs_write_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/(?P<file_id>[\w-]+)/share', [
            'methods' => 'DELETE',
            'callback' => [$this, 'docs_unshare_file'],
            'permission_callback' => [$this, 'check_docs_write_access']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/docs/access', [
            'methods' => 'POST',
            'callback' => [$this, 'docs_set_access'],
            'permission_callback' => [$this, 'check_docs_settings_access']
        ]);

        register_rest_route($ns, '/admin/docs-access', [
            'methods' => 'POST',
            'callback' => [$this, 'admin_docs_set_access'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/forum/move', [
            'methods' => 'POST',
            'callback' => [$this->service, 'group_theme_batch_move'],
            'permission_callback' => [$this, 'check_group_admin']
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/nav-order', [
            'methods' => 'POST',
            'callback' => [$this->service, 'update_group_nav_order'],
            'permission_callback' => [$this, 'check_group_admin']
        ]);
    }

    public function check_group_access($request) {
        $group_id = (int)$request['id'];
        return iarf_viewer_can_access_group( groups_get_group(['group_id' => $group_id]) );
    }

    public function check_group_member($request) {
        $group_id = (int)$request['id'];
        $user_id = get_current_user_id();
        if (!$user_id) return false;
        return groups_is_user_member($user_id, $group_id) || groups_is_user_admin($user_id, $group_id) || current_user_can('manage_options') || is_super_admin();
    }

    public function check_group_admin($request) {
        $group_id = (int)$request['id'];
        $user_id = get_current_user_id();
        if (!$user_id) return false;
        return groups_is_user_admin($user_id, $group_id) || current_user_can('manage_options') || is_super_admin();
    }

    public function check_page_admin($request) {
        $page = get_post($request['id']);
        if (!$page || $page->post_type !== 'bp_group_page') return false;
        $gid = get_post_meta($page->ID, '_bp_group_id', true);
        return groups_is_user_admin(get_current_user_id(), $gid) || current_user_can('manage_options') || is_super_admin();
    }

    public function check_docs_access($request) {
        $group_id = (int)$request['id'];
        $user_id = get_current_user_id();

        if ( $this->docs_switched_off( $group_id ) ) return false;

        if ( groups_is_user_member( $user_id, $group_id ) || groups_is_user_admin( $user_id, $group_id ) || is_super_admin() ) return true;

        $group = groups_get_group( ['group_id' => $group_id] );
        if ( $group && $group->status === 'public' ) return true;

        return false;
    }

    public function check_docs_write_access($request) {
        $group_id = (int)$request['id'];
        $user_id = get_current_user_id();
        if ( $this->docs_switched_off( $group_id ) ) return false;
        return groups_is_user_member( $user_id, $group_id ) || groups_is_user_admin( $user_id, $group_id ) || is_super_admin();
    }

    /** Documents switched off by a group administrator stay closed to everyone except site administrators, for reads and writes alike. */
    private function docs_switched_off( int $group_id ): bool {
        return ! IARF_Group_Service::documents_switched_on( groups_get_groupmeta( $group_id, 'iarf_docs_enabled', true ) ) && ! current_user_can( 'manage_options' );
    }

    /** Who the group's files are open to is for its administrators and for site administrators, and waits while Documents are off. */
    public function check_docs_settings_access($request) {
        $group_id = (int)$request['id'];
        if ( $this->docs_switched_off( $group_id ) ) return false;
        return groups_is_user_admin( get_current_user_id(), $group_id ) || current_user_can( 'manage_options' ) || is_super_admin();
    }

    public function get_settings($request) { return rest_ensure_response($this->service->get_group_settings((int)$request['id'])); }
    public function get_parent_options($request) { return rest_ensure_response($this->service->get_parent_options((int)$request['id'])); }
    public function get_create_parent_options($request) { return rest_ensure_response($this->service->get_parent_options(0)); }
    public function get_parents($request) {
        return rest_ensure_response(IARF_Group_Hierarchy_Service::instance()->get_hierarchy_data((int)$request['id'], true, true, true));
    }
    public function request_parent($request) {
        $parent_id = (int)$request->get_param('parent_id');
        if (!$parent_id) return new WP_Error('parent_required', __( 'Parent group is required.', 'iarf-network' ), ['status' => 400]);
        return rest_ensure_response($this->service->request_parent((int)$request['id'], $parent_id));
    }
    public function approve_parent($request) {
        return rest_ensure_response($this->service->approve_parent((int)$request['id'], (int)$request['parent_id']));
    }
    public function remove_parent($request) {
        return rest_ensure_response($this->service->remove_parent((int)$request['id'], (int)$request['parent_id']));
    }
    public function update_settings($request) { return rest_ensure_response($this->service->update_group_settings((int)$request['id'], $request->get_json_params())); }
    public function get_roster_metadata($request) {
        return rest_ensure_response($this->service->get_roster_metadata((int)$request['id'], (int)$request['roster_id']));
    }
    public function update_roster_metadata($request) {
        return rest_ensure_response($this->service->update_roster_metadata(
            (int)$request['id'],
            (int)$request['roster_id'],
            $request->get_param('description')
        ));
    }
    public function gdrive_search($request) {
        $query = $request->get_param('q');
        if ( empty($query) ) return rest_ensure_response([]);
        $gdrive = new IARF_GDrive_Service();
        $results = $gdrive->search_folders($query);
        if ( is_wp_error($results) ) return rest_ensure_response($results);
        $data = [];
        foreach ($results as $folder) $data[] = [ 'id' => $folder->id, 'name' => $folder->name, 'webViewLink' => $folder->webViewLink ];
        return rest_ensure_response($data);
    }
    public function admin_get_groups_drive_settings($request) { return rest_ensure_response($this->service->admin_get_groups_drive_settings()); }
    public function admin_update_group_drive_settings($request) { return rest_ensure_response($this->service->admin_update_group_drive_settings((int)$request['id'], $request->get_json_params())); }
    public function send_invite($request) { return rest_ensure_response($this->service->send_invite((int)$request['id'], (int)$request->get_param('user_id'), get_current_user_id())); }
    public function accept_invite($request) { return rest_ensure_response($this->service->accept_invite((int)$request['id'], get_current_user_id())); }
    public function reject_invite($request) { return rest_ensure_response($this->service->reject_invite((int)$request['id'], get_current_user_id())); }
    public function remove_member($request) { return rest_ensure_response($this->service->remove_member((int)$request['id'], (int)$request['user_id'])); }
    public function promote_member($request) { $params = $request->get_json_params(); return rest_ensure_response($this->service->promote_member((int)$request['id'], (int)$request['user_id'], $params['role'] ?? 'admin')); }
    public function add_member_direct($request) { return rest_ensure_response($this->service->add_member_direct((int)$request['id'], (int)$request->get_param('user_id'), get_current_user_id())); }
    /** The people a bulk request names: a list of at most 100 ids. */
    private function bulk_user_ids( $request ) {
        $ids = $request->get_param('user_ids');
        if ( ! is_array( $ids ) || count( $ids ) > 100 ) {
            return new WP_Error( 'invalid_user_ids', __( 'Send a list of up to 100 people at a time.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        return $ids;
    }

    public function invite_members_bulk($request) {
        $ids = $this->bulk_user_ids($request);
        if ( is_wp_error( $ids ) ) return $ids;
        return rest_ensure_response($this->service->invite_members((int)$request['id'], $ids, get_current_user_id()));
    }

    public function add_members_bulk($request) {
        $ids = $this->bulk_user_ids($request);
        if ( is_wp_error( $ids ) ) return $ids;
        return rest_ensure_response($this->service->add_members_direct((int)$request['id'], $ids, get_current_user_id()));
    }
    public function get_pages($request) { return rest_ensure_response($this->service->get_pages((int)$request['id'])); }
    public function manage_pages($request) { return rest_ensure_response($this->service->get_pages((int)$request['id'], true)); }
    public function preview_page($request) { return rest_ensure_response($this->service->preview_page($request->get_json_params(), true)); }
    public function create_page($request) { return rest_ensure_response($this->service->create_page((int)$request['id'], $request->get_json_params(), true)); }
    public function update_page($request) {
        return rest_ensure_response($this->service->update_page((int)$request['id'], $request->get_json_params(), true));
    }

    private static function group_page_args( $require_revision = false ) {
        $args = [
            'title' => [
                'type' => 'string',
                'required' => true,
                'minLength' => 1,
                'maxLength' => 200,
            ],
            'content' => [
                'type' => 'string',
                'maxLength' => 200000,
                'description' => 'Visual-editor HTML or standard-page shortcode source. Mermaid uses the namespaced [iarf_mermaid] shortcode documented at iarf://editorial/mermaid-guidance.',
            ],
            'code_mode' => [
                'type' => 'boolean',
                'description' => 'When true, content runs only inside the opaque-origin custom-code sandbox. Built-in Mermaid shortcodes belong on standard pages with code_mode=false.',
            ],
            'parent_id' => [ 'type' => 'integer', 'minimum' => 0 ],
            'page_type' => [ 'type' => 'string', 'enum' => [ 'standard', 'heading', 'link' ] ],
            'custom_link' => [ 'type' => 'string', 'maxLength' => 2048 ],
            'navigation_slug' => [
                'type' => 'string',
                'maxLength' => 80,
                'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
                'description' => 'Optional stable standard-page route segment. Omit it to preserve the existing permalink; title changes never change it.',
            ],
            'status' => [ 'type' => 'string', 'enum' => [ 'publish', 'draft' ] ],
        ];
        if ( $require_revision ) {
            $args['expected_revision'] = [
                'type' => 'string',
                'required' => true,
                'pattern' => '^[a-f0-9]{64}$',
                'description' => 'SHA-256 revision returned by the latest management read.',
            ];
        }
        return $args;
    }
    public function delete_page($request) {
        return rest_ensure_response($this->service->delete_page(
            (int)$request['id'],
            (string)$request->get_param('expected_revision')
        ));
    }
    public function restore_page($request) {
        return rest_ensure_response($this->service->restore_page(
            (int)$request['id'],
            (string)$request->get_param('expected_revision')
        ));
    }
    public function page_revisions($request) { return rest_ensure_response($this->service->get_page_revisions((int)$request['id'])); }
    public function restore_page_revision($request) {
        return rest_ensure_response($this->service->restore_page_revision(
            (int)$request['id'],
            (int)$request['revision_id'],
            (string)$request->get_param('expected_revision')
        ));
    }
    public function reorder_pages($request) { return rest_ensure_response($this->service->reorder_pages((int)$request['id'], $request->get_json_params())); }
    public function docs_list_files($request) { return rest_ensure_response($this->service->docs_list_files((int)$request['id'], $request->get_param('folder_id'))); }
    public function docs_create_folder($request) { return rest_ensure_response($this->service->docs_create_folder((int)$request['id'], $request->get_param('parent_id'), sanitize_text_field($request->get_param('name')))); }
    public function docs_create_google_file($request) { return rest_ensure_response($this->service->docs_create_google_file((int)$request['id'], $request->get_param('parent_id'), sanitize_text_field($request->get_param('name')), $request->get_param('type'))); }
    public function docs_upload_file($request) { return rest_ensure_response($this->service->docs_upload_file((int)$request['id'], $request->get_param('parent_id'), $request->get_file_params())); }
    public function docs_delete_file($request) { return rest_ensure_response($this->service->docs_delete_file((int)$request['id'], $request['file_id'])); }
    public function docs_set_access($request) { return rest_ensure_response($this->service->docs_set_group_access((int)$request['id'], $request->get_param('open_to'))); }
    public function admin_docs_set_access($request) { return rest_ensure_response($this->service->docs_set_site_access($request->get_param('open_to'))); }
    public function docs_unshare_file($request) { return rest_ensure_response($this->service->docs_unshare_file((int)$request['id'], (string)$request['file_id'])); }
    public function docs_retry_sharing($request) { return rest_ensure_response($this->service->docs_retry_sharing((int)$request['id'], (int)$request->get_param('user_id'))); }
    public function docs_set_change_policy($request) { return rest_ensure_response($this->service->docs_set_change_policy((int)$request['id'], (string)$request['file_id'], (string)$request->get_param('policy'))); }
    public function docs_rename_file($request) { 
        $name = sanitize_text_field($request->get_param('name'));
        if ( ! $name ) return new WP_Error('no_name', __( 'Name required', 'iarf-network' ), ['status' => 400]);
        return rest_ensure_response($this->service->docs_rename_file((int)$request['id'], $request['file_id'], $name));
    }
    public function docs_move_file($request) {
        $new_parent_id = sanitize_text_field($request->get_param('new_parent_id'));
        if ( ! $new_parent_id ) return new WP_Error('no_target', __( 'Destination folder required', 'iarf-network' ), ['status' => 400]);
        return rest_ensure_response($this->service->docs_move_file((int)$request['id'], $request['file_id'], $new_parent_id));
    }
    public function docs_share_file($request) {
        return rest_ensure_response($this->service->docs_share_file((int)$request['id'], $request['file_id']));
    }
}
