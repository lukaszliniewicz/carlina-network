<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_System_Service {

    public function get_global_settings() {
        return [
            'feed_image_style' => get_option('iarf_feed_image_style', 'full'),
            'forum_themes'     => get_option('iarf_global_forum_themes', [])
        ];
    }

    public function get_current_actor() {
        $user = wp_get_current_user();
        if ( ! $user || empty( $user->ID ) ) {
            return new WP_Error( 'iarf_not_authenticated', 'Authentication is required.', [ 'status' => 401 ] );
        }

        $permission_projection = IARF_Frontend_Capability_Projection::for_current_user();
        $permissions = (array) ( $permission_projection['actions'] ?? [] );
        $capabilities = [];
        foreach ( [ 'manage_options', 'bp_moderate' ] as $capability ) {
            if ( current_user_can( $capability ) ) $capabilities[] = $capability;
        }
        if ( function_exists( 'is_super_admin' ) && is_super_admin( (int) $user->ID ) ) {
            $capabilities[] = 'super_admin';
        }
        if ( ! empty( $permissions['manage_learning']['allowed'] ) ) {
            $capabilities[] = 'lms_instructor';
        }
        $capabilities = array_values( array_unique( $capabilities ) );
        sort( $capabilities, SORT_STRING );

        $allowed_actions = [];
        foreach ( $permissions as $action => $decision ) {
            if ( ! empty( $decision['allowed'] ) ) $allowed_actions[] = (string) $action;
        }
        sort( $allowed_actions, SORT_STRING );

        $gateway_access = current_user_can( 'manage_options' );
        if ( function_exists( 'is_super_admin' ) ) {
            $gateway_access = $gateway_access || is_super_admin( (int) $user->ID );
        }

        return [
            'id'            => (int) $user->ID,
            'login'         => (string) $user->user_login,
            'slug'          => (string) $user->user_nicename,
            'name'          => (string) $user->display_name,
            'roles'         => array_values( array_map( 'strval', (array) $user->roles ) ),
            'capabilities'  => $capabilities,
            'account_state' => (string) ( $permission_projection['account_state'] ?? '' ),
            'policy_version' => (string) ( $permission_projection['policy_version'] ?? '' ),
            'profile_completion_required' => ( static function() use ( $user ) { $required = ( new IARF_Profile_Completion_Gate() )->required( (int) $user->ID ); return true === $required || is_wp_error( $required ); } )(),
            'permissions'   => $permissions,
            'mcp_scope'     => [
                'gateway_access'      => $gateway_access,
                'route_authorization' => 'per-route',
                'allowed_actions'     => $allowed_actions,
            ],
        ];
    }

    public function update_global_settings($params) {
        if ( isset($params['feed_image_style']) ) {
            $style = in_array($params['feed_image_style'], ['full', 'half']) ? $params['feed_image_style'] : 'full';
            update_option('iarf_feed_image_style', $style);
        }
    
        if ( isset($params['forum_themes']) && is_array($params['forum_themes']) ) {
            $clean_themes = [];
            foreach($params['forum_themes'] as $h) {
                if(!empty($h['slug']) && !empty($h['label'])) {
                    $clean_themes[] = [
                        'slug' => sanitize_key($h['slug']),
                        'label' => sanitize_text_field($h['label']),
                        'color' => sanitize_hex_color($h['color'] ?? ''),
                        'description' => sanitize_text_field($h['description'] ?? '')
                    ];
                }
            }
            update_option('iarf_global_forum_themes', $clean_themes);
        }
        return ['success' => true];
    }

    /**
     * Sets the e-mail frequency of members who still receive e-mail and resets
     * their single-group e-mail choices. Push and in-app settings, global and
     * per group, are left as they are.
     */
    public function admin_bulk_set_group_prefs($params) {
        $value = $params['value']; 
        if ( ! in_array($value, ['immediate', 'daily', 'threedays', 'weekly', 'none'], true) ) {
            return new WP_Error('invalid_value', 'Invalid preference value', ['status' => 400]);
        }
    
        $plan = $this->admin_bulk_group_email_plan();
    
        foreach ( $plan['members'] as $uid ) {
            $prefs = iarf_notification_get_preferences( $uid, false );
            $prefs = iarf_notification_apply_preferences_update( $prefs, [ 'email_frequency' => $value ] );
            foreach ( array_keys( $prefs['groups'] ) as $group_id ) {
                $prefs['groups'][ $group_id ]['email_frequency'] = 'inherit';
            }
    
            update_user_meta( $uid, 'iarf_notification_prefs', $prefs );
        }
        return [
            'success'       => true,
            'updated_count' => count( $plan['members'] ),
            'skipped_count' => $plan['skipped'],
        ];
    }

    public function admin_bulk_set_group_prefs_preview($params) {
        $plan = $this->admin_bulk_group_email_plan();
        return [
            'affected_user_count'         => count( $plan['members'] ),
            'skipped_user_count'          => $plan['skipped'],
            'email_frequency'             => $params['value'],
            'group_email_overrides_reset' => true,
        ];
    }

    /**
     * Members who have turned e-mail off are skipped, so this command never
     * switches their e-mail back on.
     */
    private function admin_bulk_group_email_plan() {
        $members = [];
        $skipped = 0;
        foreach ( get_users(['fields' => 'ID']) as $uid ) {
            $uid = (int) $uid;
            $prefs = iarf_notification_get_preferences( $uid, false );
            if ( 'none' === $prefs['email_frequency'] ) {
                $skipped++;
                continue;
            }
            $members[] = $uid;
        }
        return ['members' => $members, 'skipped' => $skipped];
    }

    public function save_push_subscription($params) {
        $service = new IARF_Push_Device_Service();
        return $service->subscribe( get_current_user_id(), is_array( $params ) ? $params : [] );
    }

    public function get_link_preview($url) {
        if ( ! function_exists( 'iarf_get_safe_link_preview' ) ) {
            return new WP_Error( 'integration_not_configured', 'Link previews are unavailable.', [ 'status' => 503 ] );
        }
        return iarf_get_safe_link_preview( $url );
    }
}
