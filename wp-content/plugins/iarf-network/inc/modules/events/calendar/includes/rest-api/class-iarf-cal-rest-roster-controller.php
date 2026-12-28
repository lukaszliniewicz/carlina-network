<?php
/**
 * Calendar REST API Roster Controller
 *
 * @package IARF_Calendar
 */

class IARF_Cal_REST_Roster_Controller extends WP_REST_Controller {

    private const IDEMPOTENCY_KEY_MIN_LENGTH = 16;
    private const IDEMPOTENCY_KEY_MAX_LENGTH = 128;
    private const IDEMPOTENCY_KEY_PATTERN = '^[A-Za-z0-9_.:-]{16,128}$';
    protected $namespace = 'iarf-cal/v1';
    protected $rest_base = 'rosters';

    public function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    public function register_routes() {
        // Roster Management
        register_rest_route($this->namespace, '/groups/(?P<group_id>[\d]+)/roster', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_group_roster'),
                'permission_callback' => array($this, 'check_group_read_permission'),
                'iarf_mcp'            => array('summary' => 'Read the roster configuration owned by a BuddyPress group.', 'side_effects' => 'none'),
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'update_group_roster'),
                'permission_callback' => array($this, 'check_group_admin_permission'),
                'args'                => $this->get_roster_schema_properties(),
                'iarf_mcp'            => array('summary' => 'Create or replace the roster configuration for a BuddyPress group.', 'semantics' => 'replace', 'side_effects' => 'Creates or updates the group roster and its visibility/token settings.'),
            ),
        ));

        register_rest_route($this->namespace, '/groups/(?P<group_id>[\d]+)/containers', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_group_containers'),
                'permission_callback' => array($this, 'check_group_read_permission'),
                'iarf_mcp'            => array('summary' => 'List a group roster and its nested containers.', 'side_effects' => 'none'),
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'create_group_container'),
                'permission_callback' => array($this, 'check_group_admin_permission'),
                'args'                => $this->get_container_args( true ),
                'iarf_mcp'            => array('summary' => 'Create a nested roster container for a group.', 'semantics' => 'create'),
            ),
        ));

        register_rest_route($this->namespace, '/containers/(?P<id>[\d]+)', array(
            array(
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => array($this, 'update_container'),
                'permission_callback' => array($this, 'check_container_admin_permission'),
                'args'                => $this->get_container_args( false ),
                'iarf_mcp'            => array('summary' => 'Update a roster container.', 'semantics' => 'merge', 'patch_supported' => false),
            ),
            array(
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => array($this, 'delete_container'),
                'permission_callback' => array($this, 'check_container_admin_permission'),
                'iarf_mcp'            => array('summary' => 'Delete a roster container after reading its group roster.', 'side_effects' => 'May remove nested roster structure.'),
            ),
        ));

        register_rest_route($this->namespace, '/containers/(?P<id>[\d]+)/generate-blocks', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'generate_blocks'),
                'permission_callback' => array($this, 'check_container_admin_permission'),
                'args'                => $this->get_generation_args(),
                'iarf_mcp'            => array('summary' => 'Legacy alias for generating missing anchored duty periods in this explicit roster ID.', 'semantics' => 'create_missing_only', 'idempotency' => 'A retry reads existing periods and does not duplicate matching periods.', 'side_effects' => 'Creates only missing all-day duty periods.'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<roster_id>[\d]+)/context', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_roster_context'),
                'permission_callback' => array($this, 'check_read_permission'),
                'args'                => $this->get_context_args(),
                'iarf_mcp'            => array('summary' => 'Read compact roster configuration, instructions, local-date contract, nearby periods, gaps, open roles, reminders, and actor capabilities.', 'side_effects' => 'none', 'response_contract' => 'Use this focused context before assignment or period generation.'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<roster_id>[\d]+)/generate', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'generate_blocks'),
                'permission_callback' => array($this, 'check_roster_manager_permission'),
                'args'                => $this->get_generation_args(),
                'iarf_mcp'            => array('summary' => 'Generate only missing future duty periods for an explicit roster, preserving the supplied anchor weekday or calendar-month sequence.', 'semantics' => 'create_missing_only', 'idempotency' => 'Matching periods are returned as existing on retry; overlaps conflict rather than creating duplicates.', 'side_effects' => 'Creates empty all-day duty periods only.'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<roster_id>[\d]+)/assignments', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'assign_roster_member'),
                'permission_callback' => array($this, 'check_roster_manager_permission'),
                'args'                => $this->get_assignment_args(),
                'iarf_mcp'            => array('summary' => 'Assign a specific user to an explicit role in one explicit roster period, or its next unassigned period.', 'semantics' => 'transition', 'idempotency' => 'Retrying a completed identical assignment returns the assigned item without a duplicate.', 'side_effects' => 'Changes an operational duty assignment; read the returned item to verify.'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/items/(?P<id>[\d]+)/volunteer', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'volunteer_for_item'),
                'permission_callback' => 'is_user_logged_in',
                'args'                => array( 'action' => array( 'type' => 'string', 'enum' => array( 'join', 'leave' ), 'description' => 'join claims the primary role, leave releases it when it is the current user\'s, and repeating either changes nothing. Without it the route toggles the role as before.' ), 'id' => array( 'type' => 'integer', 'required' => true, 'description' => 'Roster item ID. This member-scoped route only claims the primary role for the current actor.' ) ),
                'iarf_mcp'            => array('summary' => 'Volunteer the current actor for an available roster item.', 'semantics' => 'transition', 'side_effects' => 'Assigns the current Network user to the roster slot.'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_roster'),
                'permission_callback' => array($this, 'check_read_permission'),
                'iarf_mcp'            => array('summary' => 'Read one roster by numeric ID with permission-aware fields.', 'side_effects' => 'none'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/token/(?P<token>[a-zA-Z0-9]+)', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_roster_by_token'),
                'permission_callback' => '__return_true',
                'iarf_mcp'            => array('summary' => 'Read a token-shared roster. Treat the token as a secret capability.', 'side_effects' => 'none'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<roster_id>[\d]+)/items', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_items'),
                'permission_callback' => array($this, 'check_read_permission'),
                'args'                => array(
                    'view' => array(
                        'description'       => 'upcoming (default) or past according to stored UTC boundaries; all and calendar apply no date filter.',
                        'sanitize_callback' => 'sanitize_text_field',
                        'default'           => 'upcoming',
                        'enum'              => array( 'upcoming', 'past', 'all', 'calendar' ),
                    ),
                    'days_of_week' => array(
                        'description' => 'Optional comma-separated local weekday indexes (0=Sunday through 6=Saturday); mainly for non-duty schedule items.',
                        'type'        => 'string',
                    ),
                ),
                'iarf_mcp'            => array('summary' => 'List roster items with upcoming/history filtering.', 'side_effects' => 'none'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/items', array(
             array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'create_item'),
                'permission_callback' => array($this, 'check_create_permission'),
                'args'                => $this->get_endpoint_args_for_item_schema(WP_REST_Server::CREATABLE),
                'iarf_mcp'            => array('summary' => 'Create a roster item in an accessible roster.', 'semantics' => 'create'),
            ),
            'schema' => array($this, 'get_public_item_schema'),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/items/(?P<id>[\d]+)', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_item'),
                'permission_callback' => array($this, 'check_read_item_permission'),
                'iarf_mcp'            => array('summary' => 'Read one roster item.', 'side_effects' => 'none'),
            ),
            array(
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => array($this, 'update_item'),
                'permission_callback' => array($this, 'check_edit_item_permission'),
                'args'                => $this->get_endpoint_args_for_item_schema(WP_REST_Server::EDITABLE),
                'iarf_mcp'            => array('summary' => 'Update a roster item.', 'semantics' => 'merge', 'patch_supported' => false),
            ),
            array(
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => array($this, 'delete_item'),
                'permission_callback' => array($this, 'check_edit_item_permission'),
                'iarf_mcp'            => array('summary' => 'Delete a roster item after reading it.', 'side_effects' => 'Permanently removes the roster slot and its assignment.'),
            ),
            'schema' => array($this, 'get_public_item_schema'),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<roster_id>[\d]+)/contact', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'send_contact_message'),
                'permission_callback' => '__return_true', // Token check inside
                'args'                => array(
                    'roster_id' => array( 'type' => 'integer', 'required' => true, 'description' => 'Explicit roster ID matched to the X-IARF-Roster-Token header.' ),
                    'name'      => array( 'type' => 'string', 'required' => true, 'description' => 'Sender display name.' ),
                    'email'     => array( 'type' => 'string', 'required' => true, 'format' => 'email', 'description' => 'Reply-to email address.' ),
                    'message'   => array( 'type' => 'string', 'required' => true, 'description' => 'Contact message body. This sends real email.' ),
                ),
                'iarf_mcp'            => array('summary' => 'Send a contact message through a token-shared roster.', 'semantics' => 'create', 'side_effects' => 'Sends email to the roster contact.'),
            ),
        ));
    }

    private function check_roster_permissions($roster_id, $request = null, $context = 'write') {
        // A share token opens the roster it was issued for, and nothing else.
        $token = $request ? (string) $request->get_header('X-IARF-Roster-Token') : '';
        if ('' !== $token && $this->roster_token_matches((int) $roster_id, $token)) {
            return 'token_access';
        }

        global $wpdb;
        $rosters_table = $wpdb->prefix . 'iarf_cal_rosters';
        $group_id = $wpdb->get_var($wpdb->prepare("SELECT group_id FROM $rosters_table WHERE id = %d", $roster_id));

        if (!$group_id) return false;

        if (IARF_Cal_Database::current_user_can_moderate_events()) return $group_id;

        if ($context === 'read' && function_exists('groups_get_group')) {
            $group = groups_get_group(array('group_id' => $group_id));
            if ($group && $group->status === 'public') {
                return $group_id;
            }
        }

        if (!is_user_logged_in() || !function_exists('groups_is_user_member') || !groups_is_user_member(get_current_user_id(), $group_id)) {
            return false;
        }
        return $group_id;
    }

    /** A share token matches only the roster's own token, compared in constant time. */
    private function roster_token_matches($roster_id, $presented) {
        if (!$this->roster_is_enabled_for_group($this->get_group_id_for_roster((int) $roster_id))) return false;
        $stored = IARF_Cal_Database::get_roster_share_token((int) $roster_id);
        return null !== $stored && '' !== $presented && hash_equals($stored, $presented);
    }

    /** An item's edit token matches only the item's own token, compared in constant time. */
    private function item_token_matches($item, $request) {
        $presented = $request ? (string) $request->get_header('X-IARF-Roster-Item-Token') : '';
        $stored = (string) ($item->edit_token ?? '');
        return '' !== $stored && '' !== $presented && hash_equals($stored, $presented);
    }

    /**
     * Whether a group's roster is switched on, as the group's roster tab shows it. A share link of a roster that is
     * switched off answers as not found, so the link stops working when the roster is switched off.
     */
    private function roster_is_enabled_for_group($group_id) {
        $group_id = (int) $group_id;
        return $group_id > 0 && function_exists('groups_get_groupmeta') && (bool) groups_get_groupmeta($group_id, 'iarf_cal_roster_enabled', true);
    }

    /** Whether a signed-in user manages an item: a site manager, its manager, or an administrator of its group. */
    private function user_manages_item($item, $user_id) {
        if (!$user_id) return false;
        if (current_user_can('manage_options') || (int) $user_id === (int) $item->manager_id) return true;
        $group_id = $this->get_group_id_for_roster($item->roster_id);
        return (bool) ($group_id && function_exists('groups_is_user_admin') && groups_is_user_admin($user_id, $group_id));
    }

    /**
     * Read the roster named by the route's own URL segment.
     *
     * The read routes name the roster roster_id (context, items) or id (the
     * roster itself). A query or body value of the other name must not
     * redirect the permission check to a different roster than the handler
     * serves: the segment comes from get_url_params() only, with the merged
     * bag kept only for callers that carry neither segment there.
     */
    private function route_roster_id($request) {
        $url_params = is_object($request) && method_exists($request, 'get_url_params')
            ? (array) $request->get_url_params()
            : array();
        foreach (array('roster_id', 'id') as $segment) {
            if (isset($url_params[$segment]) && is_scalar($url_params[$segment])) {
                return (int) $url_params[$segment];
            }
        }
        $value = $request['roster_id'] ?? $request['id'] ?? null;
        return is_scalar($value) ? (int) $value : 0;
    }

    public function check_read_permission($request) {
        $roster_id = $this->route_roster_id($request);
        return (bool) $this->check_roster_permissions($roster_id, $request, 'read');
    }

    public function check_group_read_permission($request) {
        $group_id = (int) $request['group_id'];
        if (IARF_Cal_Database::current_user_can_moderate_events()) return true;

        if (function_exists('groups_get_group')) {
            $group = groups_get_group(array('group_id' => $group_id));
            if ($group && $group->status === 'public') {
                return true;
            }
        }

        if (!is_user_logged_in() || !function_exists('groups_is_user_member') || !groups_is_user_member(get_current_user_id(), $group_id)) {
            return false;
        }
        return true;
    }

    public function check_group_admin_permission($request) {
        $group_id = (int) $request['group_id'];
        if (!function_exists('groups_is_user_admin') || !groups_is_user_admin(get_current_user_id(), $group_id)) {
            if (current_user_can('manage_options')) return true;
            return false;
        }
        return true;
    }

    /** Manager operations intentionally include group moderators, unlike the
     * legacy container settings endpoints which remain administrator-only. */
    public function check_roster_manager_permission( $request ) {
        $roster_id = (int) $request['roster_id'];
        $group_id = $this->get_group_id_for_roster( $roster_id );
        if ( ! $group_id ) return false;
        if ( current_user_can( 'manage_options' ) ) return true;
        $user_id = get_current_user_id();
        return function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( $user_id, $group_id )
            || function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id );
    }

    public function check_container_admin_permission($request) {
        $container_id = $this->route_roster_id($request);
        global $wpdb;
        $group_id = $wpdb->get_var($wpdb->prepare("SELECT group_id FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", $container_id));
        if (!$group_id) return false;
        if (!function_exists('groups_is_user_admin') || !groups_is_user_admin(get_current_user_id(), $group_id)) {
            if (current_user_can('manage_options')) return true;
            return false;
        }
        return true;
    }

    private function roster_for_request( $roster_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", (int) $roster_id ) );
    }

    public function get_group_containers($request) {
        $group_id = (int) $request['group_id'];
        $rosters = IARF_Cal_Database::get_rosters_for_group($group_id);
        $data = array();
        foreach ($rosters as $roster) {
            $data[] = $this->prepare_roster_for_response($roster, $request)->get_data();
        }
        return new WP_REST_Response($data, 200);
    }

    public function create_group_container($request) {
        $group_id = (int) $request['group_id'];
        $params = $request->get_json_params();

        $data = array(
            'group_id' => $group_id,
            'container_type' => !empty($params['container_type']) ? sanitize_text_field($params['container_type']) : 'schedule',
            'period_type' => !empty($params['period_type']) ? sanitize_text_field($params['period_type']) : null,
            'name' => !empty($params['name']) ? sanitize_text_field($params['name']) : 'New Container',
            'item_name_singular' => !empty($params['item_name_singular']) ? sanitize_text_field($params['item_name_singular']) : 'Item',
            'item_name_plural' => !empty($params['item_name_plural']) ? sanitize_text_field($params['item_name_plural']) : 'Items',
            'name_field_label' => !empty($params['name_field_label']) ? sanitize_text_field($params['name_field_label']) : 'Title',
            'role_fields' => !empty($params['role_fields']) ? json_encode(array_map('sanitize_text_field', $params['role_fields'])) : json_encode(['Host', 'Guest']),
            'guest_role_map' => !empty($params['guest_role_map']) ? sanitize_text_field($params['guest_role_map']) : null,
        );

        // Include optional fields for Schedule types
        if (isset($params['enable_courses'])) $data['enable_courses'] = rest_sanitize_boolean($params['enable_courses']) ? 1 : 0;
        if (isset($params['one_per_weekend'])) $data['one_per_weekend'] = rest_sanitize_boolean($params['one_per_weekend']) ? 1 : 0;
        if (isset($params['notify_on_submission'])) $data['notify_on_submission'] = rest_sanitize_boolean($params['notify_on_submission']) ? 1 : 0;
        if (!empty($params['guest_start_date'])) $data['guest_start_date'] = sanitize_text_field($params['guest_start_date']);
        if (!empty($params['guest_end_date'])) $data['guest_end_date'] = sanitize_text_field($params['guest_end_date']);
        if (!empty($params['contact_email'])) $data['contact_email'] = sanitize_email($params['contact_email']);
        if (isset($params['reminder_hours_before'])) $data['reminder_hours_before'] = (int) $params['reminder_hours_before'];
        if (isset($params['enable_sharing']) && rest_sanitize_boolean($params['enable_sharing'])) {
            $data['share_token'] = wp_generate_password(32, false);
        }

        global $wpdb;
        $utc_now = gmdate( 'Y-m-d H:i:s' );
        $result = $wpdb->insert("{$wpdb->prefix}iarf_cal_rosters", $data + array( 'created_at' => $utc_now, 'updated_at' => $utc_now ));

        if ($result) {
            $new_id = $wpdb->insert_id;
            $new_roster = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", $new_id));
            return $this->prepare_roster_for_response($new_roster, $request);
        }
        return new WP_Error('rest_db_error', __('Could not create container.', 'iarf-network'), array('status' => 500));
    }

    public function update_container($request) {
        $id = $this->route_roster_id($request);
        $params = $request->get_json_params();

        global $wpdb;
        $current_roster = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", $id));
        if (!$current_roster) return new WP_Error('rest_not_found', __('Container not found.', 'iarf-network'), array('status' => 404));

        $data = array();
        foreach (array('name', 'container_type', 'item_name_singular', 'item_name_plural', 'name_field_label') as $field) {
            if (isset($params[$field])) {
                $data[$field] = sanitize_text_field($params[$field]);
            }
        }
        // A nullable setting sent as null or '' is cleared, so a guest window or a cadence can be removed.
        foreach (array('period_type', 'guest_role_map', 'guest_start_date', 'guest_end_date') as $field) {
            if (array_key_exists($field, $params)) {
                $data[$field] = self::clean_nullable_text($params[$field]);
            }
        }
        if (array_key_exists('contact_email', $params)) {
            $data['contact_email'] = self::clean_nullable_email($params['contact_email']);
        }

        if (isset($params['role_fields']) && is_array($params['role_fields'])) {
            $data['role_fields'] = json_encode(array_map('sanitize_text_field', $params['role_fields']));
        }

        if (isset($params['reminder_hours_before'])) {
            $data['reminder_hours_before'] = (int) $params['reminder_hours_before'];
        }

        $bool_fields = ['one_per_weekend', 'enable_courses', 'notify_on_submission'];
        foreach ($bool_fields as $field) {
            if (isset($params[$field])) {
                $data[$field] = rest_sanitize_boolean($params[$field]) ? 1 : 0;
            }
        }

        if (isset($params['regenerate_token']) && rest_sanitize_boolean($params['regenerate_token'])) {
            $data['share_token'] = wp_generate_password(32, false);
        } elseif (isset($params['enable_sharing'])) {
            $enable_sharing = rest_sanitize_boolean($params['enable_sharing']);
            if ($enable_sharing && empty($current_roster->share_token)) {
                $data['share_token'] = wp_generate_password(32, false);
            } elseif (!$enable_sharing) {
                $data['share_token'] = null;
            }
        }

        if (!empty($data)) {
            $wpdb->update("{$wpdb->prefix}iarf_cal_rosters", $data + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array('id' => $id));
        }

        $updated_roster = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", $id));
        return $this->prepare_roster_for_response($updated_roster, $request);
    }

    public function delete_container($request) {
        $id = $this->route_roster_id($request);
        global $wpdb;
        $wpdb->delete("{$wpdb->prefix}iarf_cal_roster_items", array('roster_id' => $id));
        $result = $wpdb->delete("{$wpdb->prefix}iarf_cal_rosters", array('id' => $id));
        if ($result) {
            return new WP_REST_Response(array('deleted' => true), 200);
        }
        return new WP_Error('rest_db_error', __('Could not delete container.', 'iarf-network'), array('status' => 500));
    }

    public function generate_blocks($request) {
        // Both generation routes name their roster in the URL (id on the
        // containers route, roster_id on the roster route), and the
        // permission callbacks check that segment. A body roster_id is never
        // a fallback: on the containers route it is not a segment the route
        // policy enforcer can compare, so honouring it would let a manager
        // of one roster generate periods in another. A client that sends a
        // roster_id equal to the URL segment still works, unchanged.
        $roster_id = $this->route_roster_id($request);
        $roster = $this->roster_for_request( $roster_id );
        if ( ! $roster ) return new WP_Error( 'rest_not_found', __( 'Roster not found.', 'iarf-network' ), array( 'status' => 404 ) );

        $start_date = sanitize_text_field( (string) $request->get_param( 'start_date' ) );
        $count = (int) $request->get_param( 'count' );
        $period_type = sanitize_text_field( (string) $request->get_param( 'period_type' ) );
        $timezone = sanitize_text_field( (string) $request->get_param( 'timezone' ) );
        if ( $count < 1 || $count > 52 ) return new WP_Error( 'rest_invalid_count', __( 'count must be between 1 and 52.', 'iarf-network' ), array( 'status' => 400 ) );

        $current = IARF_Cal_Roster_Operations::local_period( $start_date, $timezone, $period_type );
        if ( is_wp_error( $current ) ) return $current;

        $idempotency_claim = $this->begin_roster_idempotency(
            $request,
            'POST:/iarf-cal/v1/rosters/' . $roster_id . '/generate',
            array(
                'start_date' => $start_date,
                'count' => $count,
                'period_type' => $period_type,
                'timezone' => $timezone,
            )
        );
        if ( is_wp_error( $idempotency_claim ) ) return $idempotency_claim;
        if ( $idempotency_claim instanceof IARF_Request_Idempotency_Claim && ! $idempotency_claim->is_fresh() ) {
            return new WP_REST_Response(
                ( new IARF_Request_Idempotency_Store() )->replay( $idempotency_claim ),
                $idempotency_claim->status()
            );
        }

        global $wpdb;
        $lock_name = 'iarf-roster-generate-' . $roster_id;
        $lock_acquired = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) ) === 1;
        if ( ! $lock_acquired ) {
            $this->release_roster_idempotency( $idempotency_claim );
            return new WP_Error( 'rest_roster_busy', __( 'This roster is being generated by another request. Please retry.', 'iarf-network' ), array( 'status' => 409 ) );
        }

        try {
            $created = array();
            $existing = array();
            for ( $index = 0; $index < $count; $index++ ) {
                $same_start = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_cal_roster_items WHERE roster_id = %d AND item_type = 'single' AND date = %s LIMIT 1", $roster_id, $current['start_utc'] ) );
                if ( $same_start ) {
                    if ( $same_start->end_date !== $current['end_utc'] || $same_start->timezone !== $timezone ) {
                        $this->release_roster_idempotency( $idempotency_claim );
                        return new WP_Error( 'rest_roster_period_conflict', __( 'An existing period has the same start but different local boundaries or timezone.', 'iarf-network' ), array( 'status' => 409, 'item_id' => (int) $same_start->id ) );
                    }
                    $existing[] = array( 'id' => (int) $same_start->id ) + $current;
                } else {
                    $overlaps = IARF_Cal_Roster_Operations::overlaps( $roster_id, $current );
                    if ( ! empty( $overlaps ) ) {
                        $this->release_roster_idempotency( $idempotency_claim );
                        return new WP_Error( 'rest_roster_period_overlap', __( 'A requested duty period overlaps an existing roster item.', 'iarf-network' ), array( 'status' => 409, 'item_ids' => array_map( 'intval', wp_list_pluck( $overlaps, 'id' ) ) ) );
                    }
                    $item_id = IARF_Cal_Database::save_roster_item( array(
                        'roster_id'  => $roster_id,
                        'name'       => $roster->item_name_singular ? $roster->item_name_singular : 'Duty Block',
                        'date'       => $current['start_utc'],
                        'end_date'   => $current['end_utc'],
                        'timezone'   => $timezone,
                        'manager_id' => 0,
                        'created_by' => get_current_user_id(),
                        'item_type'  => 'single',
                    ) );
                    if ( ! $item_id ) {
                        $this->release_roster_idempotency( $idempotency_claim );
                        return new WP_Error( 'rest_cannot_create', __( 'Could not create roster period.', 'iarf-network' ), array( 'status' => 500 ) );
                    }
                    $created[] = array( 'id' => (int) $item_id ) + $current;
                }
                $next_date = IARF_Cal_Roster_Operations::next_period_start( $current );
                $current = IARF_Cal_Roster_Operations::local_period( $next_date, $timezone, $period_type );
                if ( is_wp_error( $current ) ) {
                    $this->release_roster_idempotency( $idempotency_claim );
                    return $current;
                }
            }
            $response = new WP_REST_Response( array(
                'roster_id' => $roster_id,
                'created' => $created,
                'existing' => $existing,
                'replayed' => empty( $created ),
                'timezone_contract' => 'start_date is ISO local date; responses include local boundaries and stored UTC instants.',
            ), empty( $created ) ? 200 : 201 );
            return $this->complete_roster_idempotency( $idempotency_claim, $response );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    public function get_roster_context( $request ) {
        $roster_id = (int) $request['roster_id'];
        $roster = $this->roster_for_request( $roster_id );
        if ( ! $roster ) return new WP_Error( 'rest_not_found', __( 'Roster not found.', 'iarf-network' ), array( 'status' => 404 ) );
        $access = $this->check_roster_permissions($roster_id, $request, 'read');
        if (!$access || 'token_access' === $access) {
            return new WP_Error('rest_forbidden', __('You do not have access to this roster.', 'iarf-network'), array('status' => 403));
        }

        $timezone = sanitize_text_field( (string) $request->get_param( 'timezone' ) );
        $date = sanitize_text_field( (string) $request->get_param( 'date' ) );
        $anchor = IARF_Cal_Roster_Operations::local_period( $date, $timezone, 'daily' );
        if ( is_wp_error( $anchor ) ) return $anchor;

        $items = IARF_Cal_Database::get_roster_items( $roster_id, 'all' );
        $periods = array();
        $open_roles = array();
        $uncovered = array();
        $can_manage_assignments = $this->check_roster_manager_permission( $request );
        $previous = $current = $next = null;
        foreach ( $items as $item ) {
            if ( $item->timezone !== $timezone || $item->item_type !== 'single' ) continue;
            $period = IARF_Cal_Roster_Operations::period_for_item( $item );
            if ( ! $period ) continue;
            $participants = json_decode( $item->participants, true ) ?: array();
            $period['id'] = (int) $item->id;
            $participant_projection = $this->project_roster_item_for_response(
                array( 'participants' => $participants ),
                $can_manage_assignments
            );
            $period['participants'] = $participant_projection['participants'] ?? array();
            $period['open_roles'] = array_values( array_filter( json_decode( $roster->role_fields, true ) ?: array(), function( $role ) use ( $participants ) {
                return empty( $participants[ $role ]['id'] );
            } ) );
            if ( ! empty( $period['open_roles'] ) ) {
                $uncovered[] = $period;
                foreach ( $period['open_roles'] as $role ) $open_roles[ $role ] = true;
            }
            if ( $period['local_end_date'] < $date && ( ! $previous || $period['local_end_date'] > $previous['local_end_date'] ) ) $previous = $period;
            if ( $period['local_start_date'] <= $date && $period['local_end_date'] >= $date ) $current = $period;
            if ( $period['local_start_date'] > $date && ( ! $next || $period['local_start_date'] < $next['local_start_date'] ) ) $next = $period;
            $periods[] = $period;
        }
        usort( $periods, function( $left, $right ) { return strcmp( $left['start_utc'], $right['start_utc'] ); } );
        $gaps = array();
        for ( $index = 0, $length = count( $periods ) - 1; $index < $length; $index++ ) {
            $expected_start = IARF_Cal_Roster_Operations::next_period_start( $periods[ $index ] );
            if ( $expected_start && $periods[ $index + 1 ]['local_start_date'] > $expected_start ) {
                try {
                    $gap_end = ( new DateTimeImmutable( $periods[ $index + 1 ]['local_start_date'], new DateTimeZone( $timezone ) ) )->modify( '-1 day' )->format( 'Y-m-d' );
                    $gaps[] = array( 'after_item_id' => $periods[ $index ]['id'], 'before_item_id' => $periods[ $index + 1 ]['id'], 'local_start_date' => $expected_start, 'local_end_date' => $gap_end );
                } catch ( Exception $e ) {
                    // The surrounding period already passed strict conversion; omit an unrepresentable diagnostic rather than inventing a date.
                }
            }
        }
        $bounded_uncovered = array_slice( $uncovered, 0, 12 );
        $description = function_exists( 'wp_kses_post' ) ? wp_kses_post( (string) get_option( 'iarf_network_roster_description_' . $roster_id, '' ) ) : '';
        $prepared = $this->prepare_roster_for_response( $roster, $request )->get_data();

        return new WP_REST_Response( array(
            'roster_id' => $roster_id,
            'group_id' => (int) $roster->group_id,
            'config' => $prepared,
            'instructions' => array( 'description' => $description, 'links_are_embedded_in_description' => $description !== '' ),
            'timezone_contract' => array(
                'input' => 'Use ISO local calendar date YYYY-MM-DD and an explicit IANA timezone for duty generation.',
                'timezone' => $timezone,
                'anchor_date' => $date,
                'storage' => 'Returned start_utc and end_utc are inclusive stored UTC instants; local boundaries are authoritative for all-day duty display.',
            ),
            'periods' => array( 'previous' => $previous, 'current' => $current, 'next' => $next ),
            'gaps' => array( 'count' => count( $gaps ), 'periods' => array_slice( $gaps, 0, 12 ), 'truncated' => count( $gaps ) > 12 ),
            'uncovered' => array( 'count' => count( $uncovered ), 'periods' => $bounded_uncovered, 'truncated' => count( $uncovered ) > count( $bounded_uncovered ) ),
            'open_roles' => array_keys( $open_roles ),
            'reminders' => array( 'hours_before' => (int) $roster->reminder_hours_before, 'state' => 'Existing roster reminder processing; this context does not claim delivery or create reminders.' ),
            'capabilities' => array(
                'can_read' => true,
                'can_manage_assignments' => $can_manage_assignments,
                'can_generate_periods' => $can_manage_assignments,
                'can_volunteer_current_actor' => is_user_logged_in(),
            ),
        ), 200 );
    }

    public function assign_roster_member( $request ) {
        $roster_id = (int) $request['roster_id'];
        $roster = $this->roster_for_request( $roster_id );
        if ( ! $roster ) return new WP_Error( 'rest_not_found', __( 'Roster not found.', 'iarf-network' ), array( 'status' => 404 ) );
        $role = sanitize_text_field( (string) $request->get_param( 'role' ) );
        $user_id = (int) $request->get_param( 'user_id' );
        $roles = json_decode( $roster->role_fields, true ) ?: array();
        if ( ! in_array( $role, $roles, true ) ) return new WP_Error( 'rest_invalid_role', __( 'role must be configured on this roster.', 'iarf-network' ), array( 'status' => 400 ) );
        $user = get_user_by( 'id', $user_id );
        if ( ! $user ) return new WP_Error( 'rest_invalid_user', __( 'The requested user does not exist.', 'iarf-network' ), array( 'status' => 400 ) );

        $requested_item_id = (int) $request->get_param( 'item_id' );
        $next_unassigned = rest_sanitize_boolean( $request->get_param( 'next_unassigned' ) );

        $idempotency_claim = $this->begin_roster_idempotency(
            $request,
            'POST:/iarf-cal/v1/rosters/' . $roster_id . '/assignments',
            array(
                'item_id' => $requested_item_id,
                'next_unassigned' => $next_unassigned,
                'role' => $role,
                'user_id' => $user_id,
            )
        );
        if ( is_wp_error( $idempotency_claim ) ) return $idempotency_claim;
        if ( $idempotency_claim instanceof IARF_Request_Idempotency_Claim && ! $idempotency_claim->is_fresh() ) {
            return new WP_REST_Response(
                ( new IARF_Request_Idempotency_Store() )->replay( $idempotency_claim ),
                $idempotency_claim->status()
            );
        }

        global $wpdb;
        // Assignment only takes this lock; generation takes only its distinct
        // generation lock. Neither operation nests locks, so the two scopes
        // cannot form a lock-order cycle.
        $lock_name = 'iarf-roster-assignment-' . $roster_id;
        $lock_acquired = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) ) === 1;
        if ( ! $lock_acquired ) {
            $this->release_roster_idempotency( $idempotency_claim );
            return new WP_Error( 'rest_roster_busy', __( 'This roster is being assigned by another request. Please retry.', 'iarf-network' ), array( 'status' => 409 ) );
        }

        try {
            // Resolve next_unassigned only while serialized, then re-read the
            // selected row and its overlapping rows before the optimistic write.
            $item_id = $requested_item_id;
            if ( ! $item_id && $next_unassigned ) {
                foreach ( IARF_Cal_Database::get_roster_items( $roster_id, 'upcoming' ) as $candidate ) {
                    $candidate_participants = json_decode( $candidate->participants, true ) ?: array();
                    if ( empty( $candidate_participants[ $role ]['id'] ) ) { $item_id = (int) $candidate->id; break; }
                }
            }
            if ( ! $item_id ) {
                $this->release_roster_idempotency( $idempotency_claim );
                return new WP_Error( 'rest_missing_assignment_target', __( 'Provide item_id or next_unassigned=true.', 'iarf-network' ), array( 'status' => 400 ) );
            }
            $item = IARF_Cal_Database::get_roster_item( $item_id );
            if ( ! $item || (int) $item->roster_id !== $roster_id ) {
                $this->release_roster_idempotency( $idempotency_claim );
                return new WP_Error( 'rest_not_found', __( 'Roster period not found in this explicit roster.', 'iarf-network' ), array( 'status' => 404 ) );
            }
            $participants = json_decode( $item->participants, true ) ?: array();
            if ( ! empty( $participants[ $role ]['id'] ) ) {
                if ( (int) $participants[ $role ]['id'] === $user_id ) {
                    return $this->complete_roster_idempotency( $idempotency_claim, $this->assignment_response( $item, $request, true ) );
                }
                $this->release_roster_idempotency( $idempotency_claim );
                return new WP_Error( 'rest_taken', __( 'That roster role is already assigned for this period.', 'iarf-network' ), array( 'status' => 409 ) );
            }
            $period = IARF_Cal_Roster_Operations::period_for_item( $item );
            if ( ! $period ) {
                $this->release_roster_idempotency( $idempotency_claim );
                return new WP_Error( 'rest_invalid_period', __( 'This roster item has no valid duty-period boundaries.', 'iarf-network' ), array( 'status' => 409 ) );
            }
            foreach ( IARF_Cal_Roster_Operations::overlaps( $roster_id, $period, $item_id ) as $overlapping ) {
                $other = json_decode( $overlapping->participants, true ) ?: array();
                if ( (int) ( $other[ $role ]['id'] ?? 0 ) === $user_id ) {
                    $this->release_roster_idempotency( $idempotency_claim );
                    return new WP_Error( 'rest_assignment_overlap', __( 'This user is already assigned to the same role in an overlapping duty period.', 'iarf-network' ), array( 'status' => 409, 'item_id' => (int) $overlapping->id ) );
                }
            }
            $participants[ $role ] = array( 'id' => $user_id, 'name' => $user->display_name, 'email' => $user->user_email );
            $fields = array( 'participants' => wp_json_encode( $participants ) );
            if ( $fields['participants'] !== (string) $item->participants ) $fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
            $result = $wpdb->update( "{$wpdb->prefix}iarf_cal_roster_items", $fields, array( 'id' => $item_id, 'updated_at' => $item->updated_at ) );
            if ( false === $result ) {
                $this->release_roster_idempotency( $idempotency_claim );
                return new WP_Error( 'rest_db_error', __( 'The roster assignment could not be saved.', 'iarf-network' ), array( 'status' => 500 ) );
            }
            if ( $result === 0 ) {
                $latest = IARF_Cal_Database::get_roster_item( $item_id );
                $latest_participants = $latest ? json_decode( $latest->participants, true ) ?: array() : array();
                if ( $latest && (int) ( $latest_participants[ $role ]['id'] ?? 0 ) === $user_id ) {
                    return $this->complete_roster_idempotency( $idempotency_claim, $this->assignment_response( $latest, $request, true ) );
                }
                $this->release_roster_idempotency( $idempotency_claim );
                return new WP_Error( 'rest_concurrency_error', __( 'This roster period changed before the assignment could be saved. Read it and retry deliberately.', 'iarf-network' ), array( 'status' => 409 ) );
            }
            return $this->complete_roster_idempotency(
                $idempotency_claim,
                $this->assignment_response( IARF_Cal_Database::get_roster_item( $item_id ), $request, false )
            );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    private function assignment_response( $item, $request, $replayed ) {
        $response = $this->prepare_item_for_response( $item, $request );
        $data = $response->get_data();
        $data['assignment'] = array( 'replayed' => (bool) $replayed, 'verified_item_id' => (int) $item->id );
        return new WP_REST_Response( $data, 200 );
    }

    /**
     * Claim against the operation's normalized semantic payload, never a
     * transport-specific JSON body.  WP_REST_Request::get_param() covers JSON
     * and form-encoded writes, while the ledger still compares a body key with
     * the Idempotency-Key header when both are present.
     */
    private function begin_roster_idempotency( $request, $operation, array $payload ) {
        $key_params = array( 'idempotency_key' => $request->get_param( 'idempotency_key' ) );
        $key = IARF_Request_Idempotency_Store::key_from_request( $request, $key_params );
        if ( is_wp_error( $key ) || $key === '' ) return $key;
        return ( new IARF_Request_Idempotency_Store() )->claim(
            get_current_user_id(),
            $operation,
            $key,
            $payload
        );
    }

    private function complete_roster_idempotency( $claim, $response ) {
        if ( ! $claim instanceof IARF_Request_Idempotency_Claim ) return $response;
        $data = $response->get_data();
        if ( ! is_array( $data ) ) {
            $this->release_roster_idempotency( $claim );
            return new WP_Error( 'idempotency_store_failed', __( 'The roster operation completed without a replayable response.', 'iarf-network' ), array( 'status' => 500 ) );
        }
        $data['idempotency_replay'] = false;
        $response->set_data( $data );
        if ( ! ( new IARF_Request_Idempotency_Store() )->complete( $claim, $data, $response->get_status() ) ) {
            return new WP_Error( 'idempotency_store_failed', __( 'The roster operation completed but its idempotent response could not be recorded.', 'iarf-network' ), array( 'status' => 500 ) );
        }
        return $response;
    }

    private function release_roster_idempotency( $claim ) {
        if ( $claim instanceof IARF_Request_Idempotency_Claim ) {
            ( new IARF_Request_Idempotency_Store() )->release( $claim );
        }
    }

    public function volunteer_for_item($request) {
        $item_id = (int) $request['id'];
        $item = IARF_Cal_Database::get_roster_item($item_id);
        if (!$item) return new WP_Error('rest_not_found', __('Item not found.', 'iarf-network'), array('status' => 404));

        $group_id = $this->check_roster_permissions($item->roster_id);
        if (!$group_id) {
            // An item the caller cannot read answers as a missing one does.
            if (!$this->check_roster_permissions($item->roster_id, null, 'read')) return $this->item_not_found_error();
            return new WP_Error('rest_forbidden', __('You do not have permission to volunteer.', 'iarf-network'), array('status' => 403));
        }

        $user = wp_get_current_user();
        $participants = json_decode($item->participants, true) ?: array();

        // Assuming the first role is the primary duty role for now
        global $wpdb;
        $roster = $wpdb->get_row($wpdb->prepare("SELECT role_fields FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", $item->roster_id));
        $roles = json_decode($roster->role_fields, true);
        $primary_role = !empty($roles) ? $roles[0] : 'Volunteer';

        // Check if already assigned
        $holds_slot = isset($participants[$primary_role]) && !empty($participants[$primary_role]['id']);
        $is_holder = $holds_slot && (int) $participants[$primary_role]['id'] === (int) $user->ID;
        $action = $request['action'] ?? null;

        if ($holds_slot) {
            if ('join' === $action) {
                if ($is_holder) return $this->prepare_item_for_response($item, $request);
                return new WP_Error('rest_taken', __('This slot is already taken.', 'iarf-network'), array('status' => 409));
            }
            if ('leave' === $action) {
                if (!$is_holder) return $this->prepare_item_for_response($item, $request);
                unset($participants[$primary_role]);
            } elseif ($is_holder || (function_exists('groups_is_user_admin') && groups_is_user_admin($user->ID, $group_id))) {
                // Withdraw / Remove
                unset($participants[$primary_role]);
            } else {
                return new WP_Error('rest_taken', __('This slot is already taken.', 'iarf-network'), array('status' => 409));
            }
        } else {
            if ('leave' === $action) return $this->prepare_item_for_response($item, $request);
            // Assign
            $participants[$primary_role] = array(
                'id' => $user->ID,
                'name' => $user->display_name,
                'email' => $user->user_email
            );
        }

        $fields = array('participants' => wp_json_encode($participants));
        if ($fields['participants'] !== (string) $item->participants) $fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        $result = $wpdb->update(
            "{$wpdb->prefix}iarf_cal_roster_items",
            $fields,
            array(
                'id' => $item_id,
                'updated_at' => $item->updated_at
            )
        );

        if ($result === 0) {
            $current_updated_at = $wpdb->get_var($wpdb->prepare(
                "SELECT updated_at FROM {$wpdb->prefix}iarf_cal_roster_items WHERE id = %d",
                $item_id
            ));
            if ($current_updated_at !== $item->updated_at) {
                return new WP_Error(
                    'rest_concurrency_error',
                    __('This slot was updated by another user in the meantime. Please reload the page and try again.', 'iarf-network'),
                    array('status' => 409)
                );
            }
        }

        $updated_item = IARF_Cal_Database::get_roster_item($item_id);
        return $this->prepare_item_for_response($updated_item, $request);
    }

    public function check_create_permission($request) {
        $roster_id = $request['roster_id'];
        return (bool) $this->check_roster_permissions($roster_id, $request, 'write');
    }

    public function check_read_item_permission($request) {
        $item = IARF_Cal_Database::get_roster_item($request['id']);
        if (!$item) return true; // Let get_item handle the 404
        if ($this->item_token_matches($item, $request)) return true;
        // A share link for the roster lists it; it does not open one item.
        $access = $this->check_roster_permissions($item->roster_id, $request, 'read');
        if ($access && 'token_access' !== $access) return true;
        return $this->item_not_found_error();
    }

    public function check_edit_item_permission($request) {
        $item = IARF_Cal_Database::get_roster_item($request['id']);
        if (!$item) return true; // Let the method handle the 404

        if ($this->item_token_matches($item, $request)) {
            return true;
        }

        $group_id = $this->check_roster_permissions($item->roster_id, $request, 'write');
        if (!$group_id || $group_id === 'token_access') return $this->item_not_found_error();

        if (IARF_Cal_Database::current_user_can_moderate_events()) return true;

        // Only group admins or the item manager can edit/delete
        if (groups_is_user_admin(get_current_user_id(), $group_id) || get_current_user_id() == $item->manager_id) return true;
        return $this->item_not_found_error();
    }

    /**
     * An item the caller may not reach answers exactly as a missing item does,
     * so a response never reveals whether another roster holds that id.
     */
    private function item_not_found_error() {
        return new WP_Error('rest_not_found', __('Item not found.', 'iarf-network'), array('status' => 404));
    }

    public function get_roster($request) {
        $id = $this->route_roster_id($request);
        global $wpdb;
        $roster = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", $id));

        if (!$roster) return new WP_Error('rest_not_found', __('Roster not found.', 'iarf-network'), array('status' => 404));

        // The permission callback normally refuses unreadable rosters first;
        // recheck on the roster actually loaded here so this handler never
        // serves a roster its caller may not read, whatever named it.
        $access = $this->check_roster_permissions((int) $roster->id, $request, 'read');
        if (!$access || 'token_access' === $access) {
            return new WP_Error('rest_forbidden', __('You do not have access to this roster.', 'iarf-network'), array('status' => 403));
        }

        return $this->prepare_roster_for_response($roster, $request);
    }

    public function get_roster_by_token($request) {
        $token = $request['token'];
        $roster = IARF_Cal_Database::get_roster_by_token($token);

        if (!$roster || !$this->roster_is_enabled_for_group($roster->group_id)) return new WP_Error('rest_not_found', __('Roster not found.', 'iarf-network'), array('status' => 404));

        $roster->enabled = true; // Implied by a share link of a roster that is switched on
        return $this->prepare_roster_for_response($roster, $request);
    }

    public function get_group_roster($request) {
        $group_id = (int) $request['group_id'];
        $roster = IARF_Cal_Database::get_roster_for_group($group_id);

        $enabled = false;
        if (function_exists('groups_get_groupmeta')) {
            $enabled = (bool) groups_get_groupmeta($group_id, 'iarf_cal_roster_enabled', true);
        }

        if (!$roster) {
            // Return defaults if roster not set up yet
            $defaults = array(
                'id' => 0,
                'group_id' => $group_id,
                'enabled' => $enabled,
                'name' => 'Planning Roster',
                'item_name_singular' => 'Episode',
                'item_name_plural' => 'Episodes',
                'name_field_label' => 'Title',
                'role_fields' => ['Guest', 'Host'],
                'guest_role_map' => '',
                'one_per_weekend' => false,
                'share_token' => null,
                'share_url' => null,
            );
            return new WP_REST_Response($defaults, 200);
        }

        $roster->enabled = $enabled;
        return $this->prepare_roster_for_response($roster, $request);
    }

    /** A nullable text setting: null or '' clears it. */
    private static function clean_nullable_text( $value ) {
        return null === $value || '' === $value ? null : sanitize_text_field( $value );
    }

    /** A nullable email setting: null or '' clears it. */
    private static function clean_nullable_email( $value ) {
        return null === $value || '' === $value ? null : sanitize_email( $value );
    }

    public function update_group_roster($request) {
        $group_id = (int) $request['group_id'];
        $params = $request->get_json_params();

        // Update enabled status via BuddyPress Group Meta
        if (isset($params['enabled'])) {
            $is_enabled = rest_sanitize_boolean($params['enabled']);
            if (function_exists('groups_update_groupmeta')) {
                groups_update_groupmeta($group_id, 'iarf_cal_roster_enabled', $is_enabled ? 1 : 0);
            }
        }

        $current_roster = IARF_Cal_Database::get_roster_for_group($group_id);

        // Only the settings the caller sent change; every other stored setting is kept. A nullable setting
        // sent as null or '' is cleared.
        $changes = array();
        foreach (array('name', 'item_name_singular', 'item_name_plural', 'name_field_label') as $field) {
            if (isset($params[$field])) $changes[$field] = sanitize_text_field($params[$field]);
        }
        foreach (array('guest_role_map', 'guest_start_date', 'guest_end_date') as $field) {
            if (array_key_exists($field, $params)) $changes[$field] = self::clean_nullable_text($params[$field]);
        }
        if (array_key_exists('contact_email', $params)) {
            $email = $params['contact_email'];
            if (null !== $email && '' !== $email && (!is_string($email) || !is_email($email))) {
                return new WP_Error('rest_invalid_param', __('Enter a valid email address for the contact, or leave it empty to clear it.', 'iarf-network'), array('status' => 400, 'params' => array('contact_email' => 'invalid')));
            }
            $changes['contact_email'] = self::clean_nullable_email($email);
        }
        foreach (array('one_per_weekend', 'enable_courses', 'notify_on_submission') as $field) {
            if (isset($params[$field])) $changes[$field] = rest_sanitize_boolean($params[$field]) ? 1 : 0;
        }
        if (isset($params['reminder_hours_before'])) $changes['reminder_hours_before'] = (int) $params['reminder_hours_before'];
        if (isset($params['role_fields']) && is_array($params['role_fields'])) {
            $changes['role_fields'] = json_encode(array_map('sanitize_text_field', $params['role_fields']));
        }

        // Token management
        $token = $current_roster ? $current_roster->share_token : null;
        if (isset($params['regenerate_token']) && rest_sanitize_boolean($params['regenerate_token'])) {
            $token = wp_generate_password(32, false);
        } elseif (isset($params['enable_sharing'])) {
            $enable_sharing = rest_sanitize_boolean($params['enable_sharing']);
            if ($enable_sharing && !$token) {
                $token = wp_generate_password(32, false);
            } elseif (!$enable_sharing) {
                $token = null;
            }
        }
        if (!$current_roster || $token !== $current_roster->share_token) {
            $changes['share_token'] = $token;
        }

        if ($current_roster) {
            $data = $changes;
        } else {
            // A group without a roster gets one with defaults for the settings that were not sent.
            $data = array_merge(array(
                'name' => 'Roster',
                'item_name_singular' => 'Item',
                'item_name_plural' => 'Items',
                'name_field_label' => 'Title',
                'guest_role_map' => '',
                'one_per_weekend' => 0,
                'enable_courses' => 0,
                'notify_on_submission' => 0,
                'reminder_hours_before' => 24,
                'role_fields' => json_encode(['Host', 'Guest']),
            ), $changes);
        }
        $data['group_id'] = $group_id;

        // An existing roster with nothing sent has nothing to write.
        $result = ($current_roster && empty($changes)) ? 0 : IARF_Cal_Database::create_or_update_roster($data);

        if ($result !== false) {
            $updated_roster = IARF_Cal_Database::get_roster_for_group($group_id);
            // Ensure enabled status is returned in response
            $updated_roster->enabled = (isset($is_enabled) ? (bool)$is_enabled : (function_exists('groups_get_groupmeta') ? (bool)groups_get_groupmeta($group_id, 'iarf_cal_roster_enabled', true) : false));
            return $this->prepare_roster_for_response($updated_roster, $request);
        }

        return new WP_Error('rest_db_error', __('Could not save roster settings.', 'iarf-network'), array('status' => 500));
    }

    public function get_items($request) {
        $roster_id = (int) $request['roster_id'];

        $filters = array();
        if ($request['days_of_week']) {
            $filters['days_of_week'] = array_map('intval', explode(',', $request['days_of_week']));
        }

        $items = IARF_Cal_Database::get_roster_items($roster_id, $request['view'], $filters);

        $data = array();
        foreach ($items as $item) {
            $response = $this->prepare_item_for_response($item, $request);
            $item_data = $response->get_data();

            if ($item_data['date'] !== null) {
                $data[] = $this->prepare_response_for_collection($response);
            }
        }
        return new WP_REST_Response($data, 200);
    }

    public function get_item($request) {
        $item = IARF_Cal_Database::get_roster_item((int) $request['id']);
        if (!$item) {
            return new WP_Error('rest_not_found', __('Item not found.', 'iarf-network'), array('status' => 404));
        }
        return $this->prepare_item_for_response($item, $request);
    }

    public function create_item($request) {
        $roster_id = $request['roster_id'];
        $permission = $this->check_roster_permissions($roster_id, $request);

        $is_recurring = isset($request['is_recurring']) && rest_sanitize_boolean($request['is_recurring']);
        $is_course = isset($request['is_course']) && rest_sanitize_boolean($request['is_course']);

        $base_data = $this->prepare_item_for_database($request);

        if (is_wp_error($base_data)) {
            return $base_data;
        }
        $canonical_timezone = iarf_canonical_iana_timezone((string) ($base_data['timezone'] ?? ''));
        if ('' === $canonical_timezone) {
             return new WP_Error('rest_invalid_timezone', __('Invalid timezone selected. Please select a valid timezone from the list.', 'iarf-network'), array('status' => 400, 'params' => array('timezone' => 'invalid')));
        }
        $base_data['timezone'] = $canonical_timezone;
        if ('token_access' === $permission) {
            $guest_error = $this->guest_proposal_error($roster_id, $request, $canonical_timezone, $base_data);
            if (is_wp_error($guest_error)) return $guest_error;
        }
        // After the guest rules, so that a share link gets the same answer for a member and for anyone else.
        if (isset($base_data['participants'])) {
            $participants = $this->writer_participants($base_data['participants'], $roster_id, '');
            if (is_wp_error($participants)) {
                return $participants;
            }
            $base_data['participants'] = $participants;
        }
        // Each row reads its own end from the request, so the shared data never carries one.
        $requested_end = $base_data['end_date'] ?? null;
        unset($base_data['end_date']);

        $edit_token = null;
        if ($permission === 'token_access') {
            $base_data['created_by'] = 0; // Guest creation
            $base_data['manager_id'] = 0;
            unset($base_data['status']); // A guest never sets the status, so the column default applies, as it does for an organiser who sends none.
            $edit_token = wp_generate_password(32, false);
            $base_data['edit_token'] = $edit_token;
        } else {
            $base_data['created_by'] = get_current_user_id();
            if (!isset($base_data['manager_id']) || $base_data['manager_id'] === '') {
                $base_data['manager_id'] = get_current_user_id();
            }
        }

        if ($is_course) {
            $course_items = $request['items'];
            if (empty($course_items) || !is_array($course_items)) {
                return new WP_Error('rest_missing_params', __('Course items are required.', 'iarf-network'), array('status' => 400));
            }

            $lessons = $this->read_course_lessons($course_items, new DateTimeZone($base_data['timezone']));
            if (is_wp_error($lessons)) return $lessons;

            // Create the Course container
            $course_data = $base_data;
            $course_data['item_type'] = 'course';
            // Use a placeholder date for the course container to satisfy NOT NULL constraint
            $course_data['date'] = current_time('mysql', true);
            $course_id = IARF_Cal_Database::save_roster_item($course_data);

            if (!$course_id) return new WP_Error('rest_cannot_create', __('Could not create course.', 'iarf-network'), array('status' => 500));

            $created_count = 0;
            foreach ($lessons as $lesson) {
                if (empty($lesson['sessions'])) {
                    // Single instance item within course
                    $item_data = $base_data;
                    $item_data['course_id'] = $course_id;
                    $item_data['name'] = $lesson['name'];
                    $item_data['date'] = self::utc_string($lesson['start']);
                    $item_data['end_date'] = null === $lesson['end'] ? null : self::utc_string($lesson['end']);
                    if (IARF_Cal_Database::save_roster_item($item_data)) $created_count++;
                } else {
                    // Item with multiple sessions within course (e.g. repeated instance)
                    $parent_data = $base_data;
                    $parent_data['course_id'] = $course_id;
                    $parent_data['name'] = $lesson['name'];
                    $parent_data['item_type'] = 'parent';
                    // Use first session date for parent sort order
                    $parent_data['date'] = self::utc_string($lesson['start']);

                    $parent_id = IARF_Cal_Database::save_roster_item($parent_data);
                    if ($parent_id) {
                        $created_count++;
                        foreach ($lesson['sessions'] as $session) {
                            $session_data = $base_data;
                            $session_data['course_id'] = $course_id;
                            $session_data['parent_id'] = $parent_id;
                            $session_data['item_type'] = 'session';
                            $session_data['name'] = $session['has_name'] ? $session['name'] : $lesson['name'];
                            $session_data['date'] = self::utc_string($session['start']);
                            IARF_Cal_Database::save_roster_item($session_data);
                        }
                    }
                }
            }

            if ($permission === 'token_access') {
                $course_item = IARF_Cal_Database::get_roster_item($course_id);
                $guest_email = $request->get_param('guest_email');
                if (!empty($guest_email) && is_email($guest_email)) {
                    // Send confirmation for the course container item.
                    if ($course_item) {
                        IARF_Cal_Helpers::send_roster_guest_confirmation($guest_email, $course_item, $edit_token);
                    }
                }

                // Notify admin if configured
                if ($course_item) {
                    global $wpdb;
                    $roster_data = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", $course_item->roster_id));
                    if ($roster_data) {
                        IARF_Cal_Helpers::send_roster_submission_notification($roster_data, $course_item);
                    }
                }
            }

            if ($created_count === 0) {
                // If no items were created, something went wrong (likely date parsing or timezone).
                // Delete the empty course container to clean up.
                IARF_Cal_Database::delete_roster_item($course_id);
                return new WP_Error('rest_no_items_created', __('No course items could be created. Please check your dates and timezone.', 'iarf-network'), array('status' => 400));
            }

            return new WP_REST_Response(array('message' => sprintf('Course created with %d items.', $created_count)), 201);
        }

        $has_sessions = isset($request['has_sessions']) && rest_sanitize_boolean($request['has_sessions']);

        $zone = new DateTimeZone($base_data['timezone']);
        if (!$has_sessions) {
            $date_local = IARF_Cal_Roster_Operations::local_datetime($base_data['date'] ?? null, $zone, 'date');
            if (is_wp_error($date_local)) return $date_local;
        } else {
            // For multi-session, check sessions
            $sessions = $request['sessions'];
            if (empty($sessions) || !is_array($sessions)) {
                return new WP_Error('rest_missing_params', __('Sessions are required.', 'iarf-network'), array('status' => 400));
            }
            $session_entries = $this->read_session_entries($sessions, $zone, 'sessions', null);
            if (is_wp_error($session_entries)) return $session_entries;
            // Use first session date for parent
            $date_local = $session_entries[0]['start'];
        }

        $end_local = $this->read_end_time($requested_end, $date_local, $zone, 'end_date');
        if (is_wp_error($end_local)) return $end_local;
        $span = null !== $end_local ? IARF_Cal_Roster_Operations::local_span($date_local, $end_local) : null;

        if ($is_recurring) {
            $recurrence_type = sanitize_text_field($request['recurrence_type']);
            $recurrence_occurrences = intval($request['recurrence_occurrences']);
            if ($recurrence_occurrences < 2 || $recurrence_occurrences > 52) $recurrence_occurrences = 10;

            $base_data['recurrence_id'] = uniqid('rec-roster-');
            $current_date = $date_local;
            $created_count = 0;
            // Monthly items keep their day of the month, skipping months
            // without it, as calendar events do: modify('+1 month') turned
            // 31 January into 3 March.
            $monthly_dates = ('monthly' === $recurrence_type)
                ? IARF_Cal_REST_Events_Controller::generic_monthly_recurrence_starts($date_local, $recurrence_occurrences)
                : null;

            for ($i = 0; $i < $recurrence_occurrences; $i++) {
                if (null !== $monthly_dates) {
                    if (!isset($monthly_dates[$i])) break;
                    $current_date = clone $monthly_dates[$i];
                }
                $instance_data = $base_data;
                $instance_data['date'] = (clone $current_date)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $instance_data['end_date'] = null === $span ? null : self::utc_string(IARF_Cal_Roster_Operations::local_span_end($current_date, $span));
                if (IARF_Cal_Database::save_roster_item($instance_data)) $created_count++;

                switch ($recurrence_type) {
                    case 'weekly': $current_date->modify('+1 week'); break;
                    case 'biweekly': $current_date->modify('+2 weeks'); break;
                    case 'triweekly': $current_date->modify('+3 weeks'); break;
                    case 'fourweekly': $current_date->modify('+4 weeks'); break;
                }
            }

            if ($created_count > 0) return new WP_REST_Response(array('message' => sprintf('%d items created successfully.', $created_count)), 201);
            return new WP_Error('rest_cannot_create', __('Could not create recurring items.', 'iarf-network'), array('status' => 500));
        }

        if ($has_sessions) {
            $base_data['item_type'] = 'parent';
            $base_data['date'] = (clone $date_local)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $base_data['end_date'] = null === $end_local ? null : self::utc_string($end_local);

            $parent_id = IARF_Cal_Database::save_roster_item($base_data);
            if (!$parent_id) return new WP_Error('rest_cannot_create', __('Could not create parent item.', 'iarf-network'), array('status' => 500));

            foreach ($session_entries as $session) {
                $session_data = $base_data;
                $session_data['parent_id'] = $parent_id;
                $session_data['item_type'] = 'session';
                $session_data['name'] = $session['has_name'] ? $session['name'] : $base_data['name'];
                $session_data['date'] = self::utc_string($session['start']);
                $session_data['end_date'] = null;
                IARF_Cal_Database::save_roster_item($session_data);
            }
            $id = $parent_id;
        } else {
            $data = $base_data;
            $data['date'] = (clone $date_local)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $data['end_date'] = null === $end_local ? null : self::utc_string($end_local);
            $id = IARF_Cal_Database::save_roster_item($data);
        }

        if ($id) {
            $item = IARF_Cal_Database::get_roster_item($id);

            $guest_email = $request->get_param('guest_email');
            if ($permission === 'token_access') {
                if (!empty($guest_email) && is_email($guest_email)) {
                    IARF_Cal_Helpers::send_roster_guest_confirmation($guest_email, $item, $edit_token);
                }

                // Notify admin if configured
                global $wpdb;
                $roster_data = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", $item->roster_id));
                if ($roster_data) {
                    IARF_Cal_Helpers::send_roster_submission_notification($roster_data, $item);
                }
            }

            $response = $this->prepare_item_for_response($item, $request);
            $response->set_status(201);
            return $response;
        }
        return new WP_Error('rest_cannot_create', __('Could not save item.', 'iarf-network'), array('status' => 500));
    }

    /** A local time as the UTC text the roster rows store. */
    private static function utc_string( DateTime $local ) {
        return ( clone $local )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
    }

    /**
     * Read every session of a list before anything is written. A session with a known id keeps its stored
     * date when the list does not send one; a new session must carry its date.
     *
     * @param array<int, object>|null $stored The sessions the list may change, by id. Null when creating.
     * @return array<int, array{id: int, name: string, has_name: bool, start: DateTime}>|WP_Error
     */
    private function read_session_entries( array $sessions, DateTimeZone $zone, $prefix, ?array $stored ) {
        $entries = array();
        foreach ( array_values( $sessions ) as $index => $session ) {
            $session = is_array( $session ) ? $session : array();
            $session_id = $this->known_child_id( $session, $stored, "{$prefix}[{$index}].id" );
            if ( is_wp_error( $session_id ) ) return $session_id;
            $known = $session_id > 0 ? $stored[ $session_id ] : null;
            if ( isset( $session['date'] ) ) {
                $start = IARF_Cal_Roster_Operations::local_datetime( $session['date'], $zone, "{$prefix}[{$index}].date" );
            } elseif ( null !== $known && ! empty( $known->date ) ) {
                $start = ( new DateTime( $known->date, new DateTimeZone( 'UTC' ) ) )->setTimezone( $zone );
            } else {
                $start = IARF_Cal_Roster_Operations::local_datetime( null, $zone, "{$prefix}[{$index}].date" );
            }
            if ( is_wp_error( $start ) ) return $start;
            $entries[] = array(
                'id'       => $session_id,
                'name'     => isset( $session['name'] ) ? sanitize_text_field( $session['name'] ) : '',
                'has_name' => isset( $session['name'] ),
                'date_sent' => null === $known || isset( $session['date'] ),
                'start'    => $start,
            );
        }
        return $entries;
    }

    /**
     * The id a list names for one of a parent's children. Zero means a new child. A create has no stored
     * children, so the ids it is sent are ignored.
     *
     * @param array<int, object>|null $stored
     * @return int|WP_Error
     */
    private function known_child_id( array $child, ?array $stored, $field ) {
        if ( null === $stored || ! isset( $child['id'] ) || '' === $child['id'] ) return 0;
        $id = filter_var( $child['id'], FILTER_VALIDATE_INT );
        if ( false === $id || $id < 1 || ! isset( $stored[ $id ] ) ) {
            return new WP_Error(
                'rest_invalid_param',
                sprintf(
                    /* translators: %s: name of the id field that names an item outside this roster, for example items[0].id. */
                    __( 'Invalid parameter(s): %s. That item is not part of this roster.', 'iarf-network' ),
                    $field
                ),
                array( 'status' => 400, 'params' => array( $field => 'unknown' ) )
            );
        }
        return (int) $id;
    }

    /** @return array<int, object> The rows keyed by id. */
    /** Whether the ids are exactly those of a course's stored lessons and their sessions. */
    private function names_every_child( array $ids, array $lessons ): bool {
        $stored = array_keys( $lessons );
        foreach ( $lessons as $lesson ) {
            foreach ( $lesson->sessions ?? array() as $session ) $stored[] = (int) $session->id;
        }
        $ids = array_map( 'intval', $ids );
        return array() === array_diff( $stored, $ids ) && array() === array_diff( $ids, $stored );
    }

    private function children_by_id( array $children ) {
        $by_id = array();
        foreach ( $children as $child ) {
            $by_id[ (int) $child->id ] = $child;
        }
        return $by_id;
    }

    /**
     * Read a row's local end. An empty value means no end. An end before the start is refused.
     *
     * @return DateTime|null|WP_Error
     */
    private function read_end_time( $value, DateTime $start, DateTimeZone $zone, $field ) {
        if (null === $value || '' === $value) return null;
        $end = IARF_Cal_Roster_Operations::local_datetime($value, $zone, $field);
        if (is_wp_error($end)) return $end;
        if ($end < $start) {
            return new WP_Error(
                'rest_invalid_end',
                sprintf(
                    /* translators: %s: name of the field whose value is before the start, for example end_date. */
                    __( 'Invalid parameter(s): %s. The end must not be before the start.', 'iarf-network' ),
                    $field
                ),
                array('status' => 400, 'params' => array($field => 'before_start'))
            );
        }
        return $end;
    }

    /**
     * Set the stored end of a row an update changes. An end the request sends is read and checked
     * against the start, and an empty one clears it. An end that was not sent moves with a start that
     * was sent, so a moved item does not keep an end on its old day.
     *
     * @return null|WP_Error
     */
    private function apply_update_end( $request, array &$data, $existing_item, DateTime $start, DateTimeZone $zone ) {
        if (array_key_exists('end_date', $request->get_params())) {
            $end = $this->read_end_time($request->get_param('end_date'), $start, $zone, 'end_date');
            if (is_wp_error($end)) return $end;
            $data['end_date'] = null === $end ? null : self::utc_string($end);
            return null;
        }
        if (isset($data['date']) && !empty($existing_item->end_date)) {
            $existing_start = (new DateTime($existing_item->date, new DateTimeZone('UTC')))->setTimezone($zone);
            $existing_end = (new DateTime($existing_item->end_date, new DateTimeZone('UTC')))->setTimezone($zone);
            $span = IARF_Cal_Roster_Operations::local_span($existing_start, $existing_end);
            $data['end_date'] = self::utc_string(IARF_Cal_Roster_Operations::local_span_end($start, $span));
        }
        return null;
    }

    /**
     * Read every local time of a course's lessons and their sessions before the course is written.
     *
     * @return array<int, array{name: string, start: DateTime, end: DateTime|null, sessions: array}>|WP_Error
     */
    private function read_course_lessons( array $course_items, DateTimeZone $zone, ?array $existing = null ) {
        $lessons = array();
        foreach ( array_values( $course_items ) as $index => $c_item ) {
            if ( ! is_array( $c_item ) ) {
                return IARF_Cal_Roster_Operations::local_datetime( null, $zone, "items[{$index}]" );
            }
            $lesson_id = $this->known_child_id( $c_item, $existing, "items[{$index}].id" );
            if ( is_wp_error( $lesson_id ) ) return $lesson_id;
            $stored = $lesson_id > 0 ? $existing[ $lesson_id ] : null;

            $sessions = null;
            if ( isset( $c_item['sessions'] ) && is_array( $c_item['sessions'] ) ) {
                $stored_sessions = null === $stored ? null : $this->children_by_id( $stored->sessions ?? array() );
                $sessions = $this->read_session_entries( $c_item['sessions'], $zone, "items[{$index}].sessions", $stored_sessions );
                if ( is_wp_error( $sessions ) ) return $sessions;
            }

            // A lesson with sessions takes its start from its first session, as a course created with sessions does.
            $date_sent = isset( $c_item['date'] );
            if ( ! empty( $sessions ) ) {
                $start = $sessions[0]['start'];
            } elseif ( $date_sent ) {
                $start = IARF_Cal_Roster_Operations::local_datetime( $c_item['date'], $zone, "items[{$index}].date" );
            } elseif ( null !== $stored && ! empty( $stored->date ) ) {
                $start = ( new DateTime( $stored->date, new DateTimeZone( 'UTC' ) ) )->setTimezone( $zone );
            } else {
                $start = IARF_Cal_Roster_Operations::local_datetime( null, $zone, "items[{$index}].date" );
            }
            if ( is_wp_error( $start ) ) return $start;

            $end_sent = array_key_exists( 'end_date', $c_item );
            $end = null;
            if ( $end_sent && empty( $sessions ) ) {
                $end = $this->read_end_time( $c_item['end_date'], $start, $zone, "items[{$index}].end_date" );
                if ( is_wp_error( $end ) ) return $end;
            }

            $lessons[] = array(
                'id'        => $lesson_id,
                'name'      => isset( $c_item['name'] ) ? sanitize_text_field( $c_item['name'] ) : '',
                'has_name'  => isset( $c_item['name'] ),
                'start'     => $start,
                'date_sent' => $date_sent,
                'end_sent'  => $end_sent,
                'end'       => $end,
                'sessions'  => $sessions,
            );
        }
        return $lessons;
    }

    /**
     * The participants a signed-in writer may store. A role with a user id names an account that is a member of the
     * roster's group, or a person already stored on this entry in some role, so an entry stays editable after its
     * person leaves the group. A new person must have an account, and must be a member of the group when the roster
     * has one; a roster without a group has no membership to check. The name and address of an account are the
     * account's own as they are read now, whatever the request sent. When the account no longer exists, the name
     * stored for it on the entry is kept and no address is. A role without an account keeps the name and address
     * typed for it: the reminders mail accounts only, so such a role is never mailed.
     *
     * @param string $participants        The participants as JSON, as prepare_item_for_database() gives them.
     * @param mixed  $roster_id           The roster the item belongs to.
     * @param string $stored_participants The participants the entry stores now, as JSON; empty for a new entry.
     * @return string|WP_Error The participants as JSON to store.
     */
    private function writer_participants($participants, $roster_id, $stored_participants = '') {
        $roles = json_decode((string) $participants, true);
        if (!is_array($roles)) {
            return new WP_Error('rest_invalid_param', __('The participants must be a list of roles.', 'iarf-network'), array('status' => 400, 'params' => array('participants' => 'list')));
        }
        $group_id = (int) $this->get_group_id_for_roster((int) $roster_id);
        $stored_names = array();
        $stored_roles = json_decode((string) $stored_participants, true);
        foreach (is_array($stored_roles) ? $stored_roles : array() as $stored_role) {
            $stored_id = is_array($stored_role) ? (int) ($stored_role['id'] ?? 0) : 0;
            if ($stored_id > 0 && !isset($stored_names[$stored_id])) {
                $stored_names[$stored_id] = sanitize_text_field((string) ($stored_role['name'] ?? ''));
            }
        }
        $stored = array();
        foreach ($roles as $role => $participant) {
            if (!is_array($participant)) {
                continue;
            }
            $user_id = (int) ($participant['id'] ?? 0);
            if ($user_id > 0) {
                $account = get_userdata($user_id);
                $on_entry = array_key_exists($user_id, $stored_names);
                $member = $group_id > 0 && function_exists('groups_is_user_member') && groups_is_user_member($user_id, $group_id);
                if (!$on_entry && (!$account || ($group_id > 0 && !$member))) {
                    return new WP_Error('rest_invalid_param', __('Each role with a person must name a member of this group.', 'iarf-network'), array('status' => 400, 'params' => array('participants' => 'member')));
                }
                if (!$account) {
                    $stored[$role] = array('id' => $user_id, 'name' => $stored_names[$user_id]);
                    continue;
                }
                $stored[$role] = array(
                    'id'    => $user_id,
                    'name'  => (string) $account->display_name,
                    'email' => (string) $account->user_email,
                );
                continue;
            }
            $name = sanitize_text_field((string) ($participant['name'] ?? ''));
            $checked = is_email(trim((string) ($participant['email'] ?? '')));
            $email = is_string($checked) ? $checked : '';
            if ('' !== $name || '' !== $email) {
                $stored[$role] = array_filter(array('name' => $name, 'email' => $email), 'strlen');
            }
        }
        return wp_json_encode((object) $stored);
    }

    /**
     * What a share link may not do with a proposal, checked before anything is written: name a manager,
     * put a member in a role, or propose a date outside the roster's guest window.
     */
    private function guest_proposal_error($roster_id, $request, $timezone, array $data, $stored_participants = '') {
        if (!empty($data['manager_id'])) {
            return new WP_Error('rest_invalid_param', __('A guest cannot name a manager for a proposal.', 'iarf-network'), array('status' => 400, 'params' => array('manager_id' => 'guest')));
        }
        $stored = json_decode((string) $stored_participants, true);
        $stored = is_array($stored) ? $stored : array();
        $participants = $request->get_param('participants');
        if (is_array($participants)) {
            foreach ($participants as $role => $participant) {
                $member_id = is_array($participant) ? (int) ($participant['id'] ?? 0) : 0;
                if ($member_id > 0 && (int) ($stored[$role]['id'] ?? 0) !== $member_id) {
                    return new WP_Error('rest_invalid_param', __('A guest cannot name a member in a role.', 'iarf-network'), array('status' => 400, 'params' => array('participants' => 'member')));
                }
            }
        }
        return $this->guest_window_error($roster_id, $request, $timezone);
    }

    /**
     * The roles after a guest's change. A guest is never shown the other people's addresses or their own, so
     * what the change leaves out stays: every other role, a member an organiser has put in a role, and the
     * guest's stored address.
     */
    private function guest_participants($sent, $stored) {
        $roles = json_decode((string) $stored, true);
        $roles = is_array($roles) ? $roles : array();
        $sent = json_decode((string) $sent, true);
        foreach (is_array($sent) ? $sent : array() as $role => $participant) {
            if (!is_array($participant) || !empty($roles[$role]['id'])) continue;
            $known = isset($roles[$role]) && is_array($roles[$role]) ? $roles[$role] : array();
            $roles[$role] = array_merge($known, array_filter($participant, static function ($value) {
                return null !== $value && '' !== $value;
            }));
        }
        return wp_json_encode((object) $roles);
    }

    /**
     * A share link proposes only dates inside the roster's guest window. A time that cannot be read is left to
     * the reader of its field, which refuses it by name.
     */
    private function guest_window_error($roster_id, $request, $timezone) {
        global $wpdb;
        $window = $wpdb->get_row($wpdb->prepare("SELECT guest_start_date, guest_end_date FROM {$wpdb->prefix}iarf_cal_rosters WHERE id = %d", (int) $roster_id));
        $first = $window && !empty($window->guest_start_date) ? (string) $window->guest_start_date : null;
        $last = $window && !empty($window->guest_end_date) ? (string) $window->guest_end_date : null;
        if (null === $first && null === $last) return null;

        $zone = new DateTimeZone($timezone);
        foreach ($this->guest_date_fields($request) as $field => $value) {
            $local = IARF_Cal_Roster_Operations::local_datetime($value, $zone, $field);
            if (is_wp_error($local)) continue;
            $day = $local->format('Y-m-d');
            if ((null !== $first && $day < $first) || (null !== $last && $day > $last)) {
                return new WP_Error('rest_invalid_param', sprintf(
                    /* translators: %s: the date field that is outside the window, for example sessions[0].date. */
                    __('Invalid parameter(s): %s. That date is outside the dates this roster takes proposals for.', 'iarf-network'),
                    $field
                ), array('status' => 400, 'params' => array($field => 'outside_window')));
            }
        }
        return null;
    }

    /** The local start times a request sends, keyed by the field that names them. */
    private function guest_date_fields($request) {
        $params = $request->get_params();
        $fields = array();
        if (isset($params['date'])) $fields['date'] = $params['date'];
        foreach ((array) ($params['sessions'] ?? array()) as $index => $session) {
            if (is_array($session) && isset($session['date'])) $fields["sessions[{$index}].date"] = $session['date'];
        }
        foreach ((array) ($params['items'] ?? array()) as $index => $lesson) {
            if (!is_array($lesson)) continue;
            if (isset($lesson['date'])) $fields["items[{$index}].date"] = $lesson['date'];
            foreach ((array) ($lesson['sessions'] ?? array()) as $session_index => $session) {
                if (is_array($session) && isset($session['date'])) $fields["items[{$index}].sessions[{$session_index}].date"] = $session['date'];
            }
        }
        return $fields;
    }

    /**
     * Update a course and its lessons by id, in one transaction. A list that is not sent leaves the lessons
     * alone. A sent list makes them match it: a known id is changed and keeps what the list does not send, an
     * id-less lesson is new, and a stored lesson the list leaves out is removed. With `known_ids`, the ids of all
     * lessons and sessions the list was made from, a course that has gained or lost one since answers 409.
     */
    private function update_course( $id, $existing_item, array $data, $request, $timezone ) {
        $zone = new DateTimeZone($timezone);
        $existing = $this->children_by_id(IARF_Cal_Database::get_course_items($id));

        $known_ids = $request->get_param('known_ids');
        if (is_array($known_ids) && !$this->names_every_child($known_ids, $existing)) {
            return new WP_Error('roster_course_changed', __('Someone else changed this in the meantime. Reload it and try again.', 'iarf-network'), array('status' => 409));
        }

        $lessons = null;
        if (array_key_exists('items', $request->get_params())) {
            $course_items = $request->get_param('items');
            if (!is_array($course_items)) {
                return new WP_Error('rest_missing_params', __('Course items must be a list.', 'iarf-network'), array('status' => 400));
            }
            $lessons = $this->read_course_lessons($course_items, $zone, $existing);
            if (is_wp_error($lessons)) return $lessons;
        }

        if (empty($data['date'])) {
            unset($data['date']);
        } else {
            $course_date = IARF_Cal_Roster_Operations::local_datetime($data['date'], $zone, 'date');
            if (is_wp_error($course_date)) return $course_date;
            $data['date'] = self::utc_string($course_date);
        }
        // A course is a container without an end of its own.
        unset($data['end_date']);

        $written = $this->write_roster_change(function () use ($data, $existing_item, $lessons, $existing, $timezone) {
            if (count($data) > 1 && false === IARF_Cal_Database::save_roster_item($data)) return false;
            return null === $lessons || $this->write_course_lessons($existing_item, $lessons, $existing, $timezone);
        });
        if (is_wp_error($written)) return $written;

        return $this->prepare_item_for_response(IARF_Cal_Database::get_roster_item($id), $request);
    }

    /**
     * Run a roster write as one transaction. The callable reports whether every write it made succeeded.
     *
     * @return true|WP_Error
     */
    private function write_roster_change(callable $write) {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        if (true === $write()) {
            $wpdb->query('COMMIT');
            return true;
        }
        $wpdb->query('ROLLBACK');
        return new WP_Error('rest_db_error', __('The roster change could not be saved, so nothing was changed.', 'iarf-network'), array('status' => 500));
    }

    /** Make a course's lessons match a list that was read and checked before any write. */
    private function write_course_lessons(object $course, array $lessons, array $existing, $timezone) {
        $listed = array();
        foreach ($lessons as $lesson) {
            if ($lesson['id'] > 0) $listed[$lesson['id']] = true;
        }
        foreach ($existing as $lesson_id => $stored) {
            if (!isset($listed[$lesson_id]) && false === IARF_Cal_Database::delete_roster_item($lesson_id)) return false;
        }

        foreach ($lessons as $lesson) {
            $stored = $lesson['id'] > 0 ? $existing[$lesson['id']] : null;
            $row = null === $stored
                ? $this->lesson_insert_row($lesson, $course, $timezone)
                : $this->lesson_update_row($lesson, $stored, $timezone);
            $lesson_id = IARF_Cal_Database::save_roster_item($row);
            if (false === $lesson_id) return false;
            if (null === $lesson['sessions']) continue;

            $owner = $stored ?? $course;
            $parent = (object) array(
                'id'         => (int) $lesson_id,
                'roster_id'  => (int) $course->roster_id,
                'course_id'  => (int) $course->id,
                'name'       => $lesson['has_name'] || null === $stored ? $lesson['name'] : (string) $stored->name,
                'created_by' => (int) $owner->created_by,
                'manager_id' => (int) $owner->manager_id,
                'edit_token' => $owner->edit_token,
            );
            $stored_sessions = null === $stored ? array() : ($stored->sessions ?? array());
            if (false === $this->sync_sessions($parent, $lesson['sessions'], $stored_sessions, $timezone)) return false;
        }
        return true;
    }

    /** The columns a stored lesson changes. A column the list does not send keeps its stored value. */
    private function lesson_update_row(array $lesson, object $stored, $timezone) {
        $row = array('id' => (int) $stored->id);
        if ($lesson['has_name']) $row['name'] = $lesson['name'];
        if (null !== $lesson['sessions']) {
            $row['item_type'] = empty($lesson['sessions']) ? 'single' : 'parent';
        }
        if (!empty($lesson['sessions'])) {
            if ($lesson['sessions'][0]['date_sent']) $row['timezone'] = $timezone;
            $row['date'] = self::utc_string($lesson['sessions'][0]['start']);
            $row['end_date'] = null;
            return $row;
        }
        // The zone only changes with a time the list sends, so a course's new zone does not re-zone a lesson.
        if ($lesson['date_sent'] || $lesson['end_sent']) {
            $row['timezone'] = $timezone;
        }
        if ($lesson['date_sent']) {
            $row['date'] = self::utc_string($lesson['start']);
        }
        if ($lesson['end_sent']) {
            $row['end_date'] = null === $lesson['end'] ? null : self::utc_string($lesson['end']);
        } elseif ($lesson['date_sent'] && !empty($stored->end_date)) {
            // An end the list does not send moves with the start it sends.
            $zone = new DateTimeZone($timezone);
            $old_start = (new DateTime($stored->date, new DateTimeZone('UTC')))->setTimezone($zone);
            $old_end = (new DateTime($stored->end_date, new DateTimeZone('UTC')))->setTimezone($zone);
            $span = IARF_Cal_Roster_Operations::local_span($old_start, $old_end);
            $row['end_date'] = self::utc_string(IARF_Cal_Roster_Operations::local_span_end($lesson['start'], $span));
        }
        return $row;
    }

    /** The columns of a new lesson. It belongs to the course's roster and takes the course's owner. */
    private function lesson_insert_row(array $lesson, object $course, $timezone) {
        $has_sessions = !empty($lesson['sessions']);
        $start = $has_sessions ? $lesson['sessions'][0]['start'] : $lesson['start'];
        return array(
            'roster_id'  => (int) $course->roster_id,
            'course_id'  => (int) $course->id,
            'parent_id'  => 0,
            'name'       => $lesson['name'],
            'item_type'  => $has_sessions ? 'parent' : 'single',
            'date'       => self::utc_string($start),
            'end_date'   => ($has_sessions || null === $lesson['end']) ? null : self::utc_string($lesson['end']),
            'timezone'   => $timezone,
            'created_by' => (int) $course->created_by,
            'manager_id' => (int) $course->manager_id,
            'edit_token' => $course->edit_token,
        );
    }

    /**
     * Make a parent's sessions match a list read before the write. A session with a known id is changed and
     * keeps what the list does not send (its zone goes with its time), an id-less session is new, and a stored
     * session the list leaves out is removed. A session has no end of its own and always belongs to the parent's roster.
     */
    private function sync_sessions(object $parent, array $sessions, array $stored, $timezone) {
        $listed = array();
        foreach ($sessions as $session) {
            if ($session['id'] > 0) $listed[$session['id']] = true;
        }
        foreach ($stored as $session) {
            if (!isset($listed[(int) $session->id]) && false === IARF_Cal_Database::delete_roster_item((int) $session->id)) return false;
        }

        foreach ($sessions as $session) {
            $row = array(
                'roster_id' => (int) $parent->roster_id,
                'course_id' => (int) $parent->course_id,
                'parent_id' => (int) $parent->id,
                'item_type' => 'session',
                'end_date'  => null,
            );
            if ($session['date_sent']) {
                $row['timezone'] = $timezone;
                $row['date'] = self::utc_string($session['start']);
            }
            if ($session['has_name']) $row['name'] = $session['name'];
            if ($session['id'] > 0) {
                $row['id'] = $session['id'];
            } else {
                $row['name'] = $session['has_name'] ? $session['name'] : (string) $parent->name;
                $row['created_by'] = (int) $parent->created_by;
                $row['manager_id'] = (int) $parent->manager_id;
                $row['edit_token'] = $parent->edit_token;
            }
            if (false === IARF_Cal_Database::save_roster_item($row)) return false;
        }
        return true;
    }

    public function send_contact_message($request) {
        $roster_id = $request['roster_id'];
        $params = $request->get_json_params();

        // Verify token manually since this is a public endpoint but scoped to a roster token
        $token = $request->get_header('X-IARF-Roster-Token');
        if (!$token) return new WP_Error('rest_forbidden', __('Missing roster token.', 'iarf-network'), array('status' => 403));

        $roster = IARF_Cal_Database::get_roster_by_token($token);
        if ($roster && !$this->roster_is_enabled_for_group($roster->group_id)) {
            return new WP_Error('rest_not_found', __('Roster not found.', 'iarf-network'), array('status' => 404));
        }
        if (!$roster || $roster->id != $roster_id) {
            return new WP_Error('rest_forbidden', __('Invalid roster token.', 'iarf-network'), array('status' => 403));
        }

        $name = sanitize_text_field($params['name']);
        $email = sanitize_email($params['email']);
        $message = sanitize_textarea_field($params['message']);

        if (empty($name) || empty($email) || empty($message)) {
            return new WP_Error('rest_missing_params', __('All fields are required.', 'iarf-network'), array('status' => 400));
        }

        if (!is_email($email)) {
            return new WP_Error('rest_invalid_email', __('Invalid email address.', 'iarf-network'), array('status' => 400));
        }

        if (IARF_Cal_Helpers::send_roster_contact_message($roster, $name, $email, $message)) {
            return new WP_REST_Response(array('message' => __('Message sent successfully.', 'iarf-network')), 200);
        } else {
             return new WP_Error('rest_email_error', __('Could not send message. Please check the contact settings.', 'iarf-network'), array('status' => 500));
        }
    }

    public function update_item($request) {
        $id = (int) $request['id'];
        $existing_item = IARF_Cal_Database::get_roster_item($id);
        if (!$existing_item) return new WP_Error('rest_not_found', __('Item not found.', 'iarf-network'), array('status' => 404));

        $data = $this->prepare_item_for_database($request);

        if (is_wp_error($data)) {
            return $data;
        }

        // Item permissions are scoped to its current roster.  Moving it through
        // this endpoint could otherwise bypass the destination roster's manager
        // checks, so roster membership is intentionally immutable here.
        if ( isset( $data['roster_id'] ) && (int) $data['roster_id'] !== (int) $existing_item->roster_id ) {
            return new WP_Error( 'rest_roster_immutable', __( 'Move a roster item through an explicit destination workflow; this mutation cannot change roster_id.', 'iarf-network' ), array( 'status' => 400 ) );
        }
        unset( $data['roster_id'] );

        // Validate timezone if provided
        if (isset($data['timezone'])) {
            $canonical_timezone = iarf_canonical_iana_timezone((string) $data['timezone']);
            if ('' === $canonical_timezone) {
                 return new WP_Error('rest_invalid_timezone', __('Invalid timezone selected. Please select a valid timezone from the list.', 'iarf-network'), array('status' => 400, 'params' => array('timezone' => 'invalid')));
            }
            $data['timezone'] = $canonical_timezone;
        }

        $timezone_to_use = isset($data['timezone']) ? $data['timezone'] : $existing_item->timezone;

        $data['id'] = $id;

        $is_course = isset($request['is_course']) && rest_sanitize_boolean($request['is_course']);
        $has_sessions = isset($request['has_sessions']) && rest_sanitize_boolean($request['has_sessions']);

        $is_guest_edit = $this->item_token_matches($existing_item, $request) && !$this->user_manages_item($existing_item, get_current_user_id());
        if (!$is_guest_edit && isset($data['participants'])) {
            $participants = $this->writer_participants($data['participants'], $existing_item->roster_id, $existing_item->participants);
            if (is_wp_error($participants)) {
                return $participants;
            }
            $data['participants'] = $participants;
        }

        if ($is_guest_edit) {
            $guest_error = $this->guest_proposal_error($existing_item->roster_id, $request, $timezone_to_use, $data, $existing_item->participants);
            if (is_wp_error($guest_error)) return $guest_error;
            if (isset($data['status'])) {
                /* translators: %s: the name of the field a guest may not set, here status. */
                return new WP_Error('rest_invalid_param', sprintf(__('Invalid parameter(s): %s. A guest cannot set the status of a proposal.', 'iarf-network'), 'status'), array('status' => 400, 'params' => array('status' => 'guest')));
            }
            if (isset($data['notes']) && '' !== trim((string) $data['notes'])) {
                return new WP_Error('rest_invalid_param', __('A guest cannot change the notes of a proposal.', 'iarf-network'), array('status' => 400, 'params' => array('notes' => 'guest')));
            }
            unset($data['notes']); // Guests write no notes on an edit, so an empty value cannot clear them.
            if (isset($data['participants'])) {
                $data['participants'] = $this->guest_participants($data['participants'], $existing_item->participants);
            }
        }

        if ($is_course) {
            return $this->update_course($id, $existing_item, $data, $request, $timezone_to_use);
        } elseif ($has_sessions) {
            $data['item_type'] = 'parent';
            if (empty($request['sessions']) || !is_array($request['sessions'])) {
                return new WP_Error('rest_missing_params', __('Sessions are required.', 'iarf-network'), array('status' => 400));
            }

            $zone = new DateTimeZone($timezone_to_use);
            $stored_sessions = $existing_item->sessions ?? array();
            $sessions = $this->read_session_entries($request['sessions'], $zone, 'sessions', $this->children_by_id($stored_sessions));
            if (is_wp_error($sessions)) return $sessions;

            // Calculate parent date
            $data['date'] = self::utc_string($sessions[0]['start']);
            $end_error = $this->apply_update_end($request, $data, $existing_item, $sessions[0]['start'], $zone);
            if (is_wp_error($end_error)) return $end_error;

            $parent = clone $existing_item;
            if (isset($data['name'])) $parent->name = $data['name'];
            $written = $this->write_roster_change(function () use ($data, $parent, $sessions, $stored_sessions, $timezone_to_use) {
                return false !== IARF_Cal_Database::save_roster_item($data)
                    && $this->sync_sessions($parent, $sessions, $stored_sessions, $timezone_to_use);
            });
            if (is_wp_error($written)) return $written;
        } else {
            $zone = new DateTimeZone($timezone_to_use);
            if (isset($data['date'])) {
                $date_local = IARF_Cal_Roster_Operations::local_datetime($data['date'], $zone, 'date');
                if (is_wp_error($date_local)) return $date_local;
                $data['date'] = self::utc_string($date_local);
                $start = $date_local;
            } else {
                $start = new DateTime($existing_item->date, new DateTimeZone('UTC'));
                $start->setTimezone($zone);
            }
            $end_error = $this->apply_update_end($request, $data, $existing_item, $start, $zone);
            if (is_wp_error($end_error)) return $end_error;
            $data['item_type'] = 'single';
            IARF_Cal_Database::save_roster_item($data);
        }

        $item = IARF_Cal_Database::get_roster_item($id);
        return $this->prepare_item_for_response($item, $request);
    }

    public function delete_item($request) {
        $id = (int) $request['id'];
        $previous_item = IARF_Cal_Database::get_roster_item($id);
        if (!$previous_item) return $this->item_not_found_error();
        $result = IARF_Cal_Database::delete_roster_item($id);

        if ($result) {
            return new WP_REST_Response(array('deleted' => true, 'previous' => $previous_item), 200);
        }
        return new WP_Error('rest_cannot_delete', __('Could not delete item.', 'iarf-network'), array('status' => 500));
    }

    public function prepare_item_for_response($item, $request) {
        $prepared_item = IARF_Cal_Helpers::prepare_roster_item_for_display($item);

        if ($item->item_type === 'course') {
            $course_items = IARF_Cal_Database::get_course_items($item->id);
            $prepared_item->course_items = array_map(function($ci) {
                $p = IARF_Cal_Helpers::prepare_roster_item_for_display($ci);
                if (!empty($p->sessions)) {
                    foreach ($p->sessions as $k => $s) {
                        $p->sessions[$k] = IARF_Cal_Helpers::prepare_roster_item_for_display($s);
                    }
                }
                return $p;
            }, $course_items);
        }

        if (!empty($prepared_item->sessions) && is_array($prepared_item->sessions)) {
            foreach ($prepared_item->sessions as $key => $session) {
                // Manually set timezone if missing in session (inherit from parent)
                if (empty($session->timezone) && !empty($prepared_item->timezone)) {
                    $session->timezone = $prepared_item->timezone;
                }
                $prepared_item->sessions[$key] = IARF_Cal_Helpers::prepare_roster_item_for_display($session);
            }
        }

        // Contacts and participants' email addresses go to people who manage the item, never to a share link.
        $user_id = get_current_user_id();
        $can_manage = $this->user_manages_item($item, $user_id);
        $can_edit = $can_manage || $this->item_token_matches($item, $request);

        $prepared_item->can_edit = $can_edit;
        $prepared_item->can_delete = $can_edit;

        // Organisers' notes go to people who manage the item or belong to its group, never to a share link.
        $data = $this->project_roster_item_for_response( $prepared_item, $can_manage, $can_manage || $this->user_belongs_to_item_group( $item, $user_id ) );
        $response = new WP_REST_Response($data);
        return $response;
    }

    private function project_roster_item_for_response( $item, $include_contacts, $include_notes = true ) {
        $data = is_object( $item ) ? (array) $item : (array) $item;
        unset( $data['edit_token'] );
        if ( ! $include_notes ) unset( $data['notes'] );
        $data = self::with_integer_ids( $data, array( 'id', 'roster_id', 'course_id', 'parent_id', 'manager_id', 'created_by' ) );

        if ( ! $include_contacts && isset( $data['participants'] ) && is_array( $data['participants'] ) ) {
            foreach ( $data['participants'] as $role => $participant ) {
                if ( ! is_array( $participant ) ) continue;
                unset(
                    $participant['email'],
                    $participant['phone'],
                    $participant['telephone']
                );
                $data['participants'][ $role ] = $participant;
            }
        }

        foreach ( [ 'sessions', 'course_items' ] as $children_key ) {
            if ( empty( $data[ $children_key ] ) || ! is_array( $data[ $children_key ] ) ) continue;
            $data[ $children_key ] = array_map( function( $child ) use ( $include_contacts, $include_notes ) {
                return $this->project_roster_item_for_response( $child, $include_contacts, $include_notes );
            }, $data[ $children_key ] );
        }
        return $data;
    }

    /** The database hands ids out as text, and the text "0" would read as an id. */
    private static function with_integer_ids( array $data, array $keys ): array {
        foreach ( $keys as $key ) {
            if ( isset( $data[ $key ] ) && is_numeric( $data[ $key ] ) ) $data[ $key ] = (int) $data[ $key ];
        }
        return $data;
    }

    private function user_belongs_to_item_group($item, $user_id) {
        if (!$user_id) return false;
        $group_id = $this->get_group_id_for_roster($item->roster_id);
        return (bool) ($group_id && function_exists('groups_is_user_member') && groups_is_user_member($user_id, $group_id));
    }

    private function get_group_id_for_roster($roster_id) {
        global $wpdb;
        static $cache = array();
        if (isset($cache[$roster_id])) return $cache[$roster_id];

        $rosters_table = $wpdb->prefix . 'iarf_cal_rosters';
        $group_id = $wpdb->get_var($wpdb->prepare("SELECT group_id FROM $rosters_table WHERE id = %d", $roster_id));
        $cache[$roster_id] = $group_id;
        return $group_id;
    }

    public function prepare_roster_for_response($roster, $request) {
        $data = self::with_integer_ids( (array) $roster, array( 'id', 'group_id', 'reminder_hours_before' ) );
        $data['role_fields'] = json_decode($data['role_fields']);
        $data['one_per_weekend'] = (bool) $data['one_per_weekend'];
        $data['enable_courses'] = (bool) $data['enable_courses'];
        $data['notify_on_submission'] = (bool) $data['notify_on_submission'];
        $data['share_url'] = $data['share_token'] ? home_url( iarf_cal_roster_share_path( (string) $data['share_token'] ) ) : null;

        if (isset($roster->enabled)) {
            $data['enabled'] = $roster->enabled;
        } elseif (isset($data['group_id']) && function_exists('groups_get_groupmeta')) {
             $data['enabled'] = (bool) groups_get_groupmeta($data['group_id'], 'iarf_cal_roster_enabled', true);
        }

        $data['can_manage'] = false;
        if (is_user_logged_in()) {
            if (current_user_can('manage_options')) {
                $data['can_manage'] = true;
            } elseif (isset($data['group_id']) && function_exists('groups_is_user_admin')) {
                $data['can_manage'] = groups_is_user_admin(get_current_user_id(), $data['group_id']);
            }
        }

        if ( ! $data['can_manage'] ) {
            unset( $data['share_token'], $data['contact_email'] );
            $data['share_url'] = null;
            $is_member = is_user_logged_in() && isset( $data['group_id'] ) && function_exists( 'groups_is_user_member' )
                && groups_is_user_member( get_current_user_id(), $data['group_id'] );
            if ( ! $is_member ) {
                unset( $data['notify_on_submission'], $data['reminder_hours_before'], $data['period_type'] );
            }
        }

        return new WP_REST_Response($data);
    }

    /**
     * The item's columns from the request body. Read-only fields are never copied.
     *
     * @param WP_REST_Request $request Request object.
     * @return array<string, mixed>|WP_Error
     */
    protected function prepare_item_for_database($request) {
        $prepared_item = array();
        $schema = $this->get_public_item_schema();

        foreach($schema['properties'] as $field => $props) {
            // Readonly fields (the id, the parent and course links, the item type)
            // are set by the server, never copied from a request body.
            if (!empty($props['readonly'])) {
                continue;
            }
            if (isset($request[$field])) {
                $prepared_item[$field] = $request[$field];
            }
        }

        if (isset($prepared_item['participants']) && is_array($prepared_item['participants'])) {
            foreach ($prepared_item['participants'] as $role => $participant) {
                if (!is_array($participant) || empty($participant['id']) || !empty($participant['name'])) continue;
                $member = get_user_by('id', (int) $participant['id']);
                if ($member) $prepared_item['participants'][$role]['name'] = $member->display_name;
            }
            $prepared_item['participants'] = wp_json_encode($prepared_item['participants']);
        }

        unset($prepared_item['is_recurring']);
        unset($prepared_item['recurrence_type']);
        unset($prepared_item['recurrence_occurrences']);
        unset($prepared_item['has_sessions']);
        unset($prepared_item['sessions']);
        unset($prepared_item['known_ids']);

        return $prepared_item;
    }

    public function get_public_item_schema() {
        return array(
            '$schema'    => 'http://json-schema.org/draft-04/schema#',
            'title'      => 'roster-item',
            'type'       => 'object',
            'properties' => array(
                'id' => array( 'type' => 'integer', 'readonly' => true, 'context' => array('view', 'edit', 'embed') ),
                'roster_id' => array( 'type' => 'integer', 'required' => true, 'context' => array('view', 'edit') ),
                'course_id' => array( 'type' => 'integer', 'readonly' => true, 'context' => array('view', 'edit') ),
                'name' => array( 'type' => 'string', 'context' => array('view', 'edit') ),
                // No format here: WordPress's date-time check needs seconds and refuses the
                // local YYYY-MM-DDTHH:mm the app sends; the times are read by IARF_Cal_Roster_Operations::local_datetime().
                'date' => array( 'type' => 'string', 'context' => array('view', 'edit') ),
                'end_date' => array( 'type' => 'string', 'context' => array('view', 'edit') ),
                'timezone' => array( 'type' => 'string', 'context' => array('view', 'edit') ),
                'zoom_link' => array( 'type' => 'string', 'format' => 'uri', 'context' => array('view', 'edit') ),
                'manager_id' => array( 'type' => 'integer', 'context' => array('view', 'edit') ),
                'participants' => array( 'type' => 'object', 'context' => array('view', 'edit') ),
                'status' => array(
                    'type' => 'string',
                    'context' => array('view', 'edit'),
                    'enum' => array('Planned', 'Needs Speaker', 'Confirmed', 'Cancelled'),
                ),
                'notes' => array( 'type' => 'string', 'context' => array('view', 'edit') ),
                'is_recurring' => array( 'type' => 'boolean', 'context' => array('edit') ),
                'recurrence_type' => array( 'type' => 'string', 'context' => array('edit') ),
                'recurrence_occurrences' => array( 'type' => 'integer', 'context' => array('edit') ),
                'has_sessions' => array( 'type' => 'boolean', 'context' => array('edit') ),
                'parent_id' => array( 'type' => 'integer', 'context' => array('view', 'edit'), 'readonly' => true ),
                'item_type' => array( 'type' => 'string', 'context' => array('view', 'edit'), 'enum' => array('single', 'parent', 'session'), 'readonly' => true ),
                'sessions' => array(
                    'type' => 'array',
                    'context' => array('view', 'edit'),
                    'items' => array(
                        'type' => 'object',
                        'properties' => array(
                            'id' => array('type' => 'integer'),
                            'name' => array('type' => 'string'),
                            'date' => array('type' => 'string'),
                        )
                    )
                ),
                // The lessons and sessions a course's `items` were made from: 409 when the stored ones differ.
                'known_ids' => array( 'type' => 'array', 'context' => array('edit'), 'items' => array('type' => 'integer') ),
            ),
        );
    }

    public function get_roster_schema_properties() {
        return array(
            'enabled' => array('type' => 'boolean', 'description' => 'Whether the legacy group roster feature is enabled.'),
            'container_type' => array('type' => 'string', 'enum' => array( 'schedule', 'duty_roster', 'roster' ), 'description' => 'schedule for timed events; duty_roster/roster for all-day operational periods.'),
            'period_type' => array('type' => ['string', 'null'], 'enum' => array( 'daily', 'weekly', 'monthly', null ), 'description' => 'Default cadence for a duty roster. Generation always supplies its own explicit period_type.'),
            'name' => array('type' => 'string', 'description' => 'Visible roster or schedule name.'),
            'item_name_singular' => array('type' => 'string'),
            'item_name_plural' => array('type' => 'string'),
            'name_field_label' => array('type' => 'string'),
            'role_fields' => array('type' => 'array', 'items' => array('type' => 'string')),
            'guest_role_map' => array('type' => ['string', 'null']),
            'one_per_weekend' => array('type' => 'boolean'),
            'enable_courses' => array('type' => 'boolean'),
            'enable_sharing' => array('type' => 'boolean'),
            'regenerate_token' => array('type' => 'boolean'),
            'guest_start_date' => array('type' => ['string', 'null'], 'format' => 'date'),
            'guest_end_date' => array('type' => ['string', 'null'], 'format' => 'date'),
            'contact_email' => array('type' => ['string', 'null']),
            'notify_on_submission' => array('type' => 'boolean'),
            'reminder_hours_before' => array('type' => 'integer'),
        );
    }

    private function get_container_args( $creating ) {
        $args = $this->get_roster_schema_properties();
        foreach ( $args as $field => &$arg ) {
            if ( $field === 'container_type' || $field === 'name' ) $arg['required'] = (bool) $creating;
            if ( $field === 'role_fields' ) $arg['description'] = 'Complete ordered role list. The first role remains the member volunteer role; manager assignment may target any exact configured role.';
            // An empty address clears the contact. WordPress's format check would refuse '', so the address is checked here.
            if ( $field === 'contact_email' ) $arg['validate_callback'] = static fn( $value ): bool => null === $value || '' === $value || ( is_string( $value ) && (bool) is_email( $value ) );
        }
        return $args;
    }

    private function get_generation_args() {
        return array(
            'start_date' => array( 'type' => 'string', 'required' => true, 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'Required ISO local calendar date (YYYY-MM-DD). It is the supplied anchor; weekly periods retain its weekday and monthly periods retain the existing/supplied calendar sequence.' ),
            'count' => array( 'type' => 'integer', 'required' => true, 'minimum' => 1, 'maximum' => 52, 'description' => 'Number of anchored periods to ensure. Existing exact periods are read back instead of duplicated.' ),
            'period_type' => array( 'type' => 'string', 'required' => true, 'enum' => array( 'daily', 'weekly', 'monthly' ), 'description' => 'Duty cadence. No implicit ISO-Monday normalization is applied.' ),
            'timezone' => array( 'type' => 'string', 'required' => true, 'description' => 'Required IANA timezone, for example Europe/Warsaw. Offset-only values are rejected.' ),
            'idempotency_key' => array(
                'type'        => 'string',
                'minLength'   => self::IDEMPOTENCY_KEY_MIN_LENGTH,
                'maxLength'   => self::IDEMPOTENCY_KEY_MAX_LENGTH,
                'pattern'     => self::IDEMPOTENCY_KEY_PATTERN,
                'description' => 'Optional caller retry key, also accepted as Idempotency-Key. An identical retry replays the original response; changed input conflicts.',
            ),
        );
    }

    private function get_assignment_args() {
        return array(
            'item_id' => array( 'type' => 'integer', 'description' => 'Explicit roster item ID inside roster_id. Supply this or next_unassigned=true, not an item from another roster.' ),
            'next_unassigned' => array( 'type' => 'boolean', 'description' => 'When true and item_id is omitted, select the next upcoming period with this role open.' ),
            'role' => array( 'type' => 'string', 'required' => true, 'description' => 'Exact configured roster role to assign.' ),
            'user_id' => array( 'type' => 'integer', 'required' => true, 'description' => 'Existing WordPress user ID to assign. Managers may not provide arbitrary participant contact data.' ),
            'idempotency_key' => array(
                'type'        => 'string',
                'minLength'   => self::IDEMPOTENCY_KEY_MIN_LENGTH,
                'maxLength'   => self::IDEMPOTENCY_KEY_MAX_LENGTH,
                'pattern'     => self::IDEMPOTENCY_KEY_PATTERN,
                'description' => 'Optional caller retry key, also accepted as Idempotency-Key. An identical retry replays the original assignment response; changed input conflicts.',
            ),
        );
    }

    private function get_context_args() {
        return array(
            'date' => array( 'type' => 'string', 'required' => true, 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'ISO local calendar date used to select previous/current/next periods.' ),
            'timezone' => array( 'type' => 'string', 'required' => true, 'description' => 'IANA timezone used for local period boundaries and gap analysis.' ),
        );
    }

    /** REST route args derived from the public item schema, with useful write semantics. */
    public function get_endpoint_args_for_item_schema( $method = WP_REST_Server::CREATABLE ) {
        $args = $this->get_public_item_schema()['properties'];
        foreach ( $args as $field => &$arg ) {
            unset( $arg['readonly'], $arg['context'] );
            if ( $field === 'roster_id' && $method === WP_REST_Server::CREATABLE ) {
                $arg['required'] = true;
                $arg['description'] = 'Explicit target roster ID; never inferred from a group.';
            }
        }
        $args['date']['description'] = 'Local date-time text paired with timezone for normal schedule items. For all-day duty periods use the explicit roster generation route instead.';
        $args['end_date']['description'] = 'Local end date-time paired with timezone for normal schedule items.';
        $args['timezone']['description'] = 'Required IANA timezone for date/date-time input; offsets are not accepted.';
        $args['is_course'] = array( 'type' => 'boolean', 'description' => 'Create/update a course container with items.' );
        $args['items'] = array( 'type' => 'array', 'description' => 'Course items when is_course=true.' );
        $args['guest_email'] = array( 'type' => 'string', 'format' => 'email', 'description' => 'Guest confirmation recipient for token-authorized creation only.' );
        $args['idempotency_key'] = array( 'type' => 'string', 'maxLength' => 255, 'description' => 'Optional caller retry key. Use a stable key for a retried write; item routes otherwise retain existing semantics.' );
        return $args;
    }
}
