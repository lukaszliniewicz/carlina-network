<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Privacy-safe, server-authoritative capability hints for the Network UI.
 *
 * These hints improve navigation and recovery messaging. REST permission
 * callbacks and the policy enforcer remain the authorization boundary.
 */
final class IARF_Frontend_Capability_Projection {
    public static function for_current_user() {
        $user_id = get_current_user_id();
        $state = self::account_state( $user_id );
        $capabilities = [];

        if ( $user_id > 0 ) {
            foreach ( [ 'manage_options', 'bp_moderate' ] as $capability ) {
                if ( current_user_can( $capability ) ) {
                    $capabilities[] = $capability;
                }
            }
            if ( is_multisite() && is_super_admin( $user_id ) ) {
                $capabilities[] = 'super_admin';
            }
            if (
                function_exists( 'iarf_user_can_manage_lms_courses' )
                    ? iarf_user_can_manage_lms_courses( $user_id )
                    : (
                        current_user_can( 'manage_options' )
                        || get_user_meta( $user_id, 'iarf_lms_course_author', true ) === '1'
                        || get_user_meta( $user_id, 'iarf_lms_instructor', true ) === '1'
                    )
            ) {
                $capabilities[] = 'lms_instructor';
            }
            if (
                current_user_can( 'manage_options' )
                || current_user_can( 'edit_others_posts' )
                || current_user_can( 'iarf_create_personal_meetings' )
            ) {
                $capabilities[] = 'create_personal_meetings';
            }
        }

        if ( $user_id > 0 && IARF_Sign_Up_Reviewers::may_review( $user_id ) ) {
            $capabilities[] = IARF_Sign_Up_Reviewers::CAPABILITY;
        }
        if ( $user_id > 0 && IARF_Report_Handlers::may_handle_any( $user_id ) ) {
            $capabilities[] = IARF_Report_Handlers::CAPABILITY;
        }

        $actor = new IARF_Access_Context( $user_id, $state, $capabilities );
        $kernel = new IARF_Policy_Kernel();

        $definitions = [
            'use_network' => [
                new IARF_Resource_Reference( 'network_collection', 0, [
                    'auth_class'   => 'approved_member',
                    'visibility'   => 'member',
                    'data_class'   => 'private',
                    'projection'   => 'frontend.capability',
                    'cache_policy' => 'no-store',
                ] ),
                IARF_Policy_Action::VIEW,
            ],
            'create_group' => [
                new IARF_Resource_Reference( 'group_collection', 0, [
                    'auth_class'   => 'approved_member',
                    'visibility'   => 'member',
                    'data_class'   => 'private',
                    'projection'   => 'frontend.capability',
                    'cache_policy' => 'no-store',
                ] ),
                IARF_Policy_Action::CREATE,
            ],
            'submit_content' => [
                new IARF_Resource_Reference( 'post_collection', 0, [
                    'auth_class'   => 'approved_member',
                    'visibility'   => 'member',
                    'data_class'   => 'private',
                    'projection'   => 'frontend.capability',
                    'cache_policy' => 'no-store',
                ] ),
                IARF_Policy_Action::CREATE,
            ],
            'manage_learning' => [
                new IARF_Resource_Reference( 'course_collection', 0, [
                    'auth_class'          => 'role_capability',
                    'required_capability' => 'lms_instructor',
                    'visibility'          => 'member',
                    'data_class'          => 'private',
                    'projection'          => 'frontend.capability',
                    'cache_policy'        => 'no-store',
                ] ),
                IARF_Policy_Action::MANAGE,
            ],
            'create_personal_meetings' => [
                new IARF_Resource_Reference( 'personal_meeting_collection', 0, [
                    'auth_class'          => 'role_capability',
                    'required_capability' => 'create_personal_meetings',
                    'visibility'          => 'member',
                    'data_class'          => 'private',
                    'projection'          => 'frontend.capability',
                    'cache_policy'        => 'no-store',
                ] ),
                IARF_Policy_Action::CREATE,
            ],
            'manage_site' => [
                new IARF_Resource_Reference( 'admin_collection', 0, [
                    'auth_class'          => 'role_capability',
                    'required_capability' => 'manage_options',
                    'visibility'          => 'member',
                    'data_class'          => 'private',
                    'projection'          => 'frontend.capability',
                    'cache_policy'        => 'no-store',
                ] ),
                IARF_Policy_Action::MANAGE,
            ],
            'review_sign_ups' => [
                new IARF_Resource_Reference( 'sign_up_collection', 0, [
                    'auth_class'          => 'role_capability',
                    'required_capability' => IARF_Sign_Up_Reviewers::CAPABILITY,
                    'visibility'          => 'member',
                    'data_class'          => 'private',
                    'projection'          => 'frontend.capability',
                    'cache_policy'        => 'no-store',
                ] ),
                IARF_Policy_Action::MANAGE,
            ],
            'handle_reports' => [
                new IARF_Resource_Reference( 'report_collection', 0, [
                    'auth_class'          => 'role_capability',
                    'required_capability' => IARF_Report_Handlers::CAPABILITY,
                    'visibility'          => 'member',
                    'data_class'          => 'private',
                    'projection'          => 'frontend.capability',
                    'cache_policy'        => 'no-store',
                ] ),
                IARF_Policy_Action::MANAGE,
            ],
            'manage_privacy' => [
                new IARF_Resource_Reference( 'member', $user_id, [
                    'auth_class'   => 'self',
                    'owner_id'     => $user_id,
                    'relationship_scope' => 'account_lifecycle',
                    'visibility'   => 'member',
                    'data_class'   => 'private',
                    'projection'   => 'frontend.capability',
                    'cache_policy' => 'no-store',
                ] ),
                IARF_Policy_Action::MANAGE,
            ],
            'manage_push_devices' => [
                new IARF_Resource_Reference( 'member', $user_id, [
                    'auth_class'   => 'self',
                    'owner_id'     => $user_id,
                    'visibility'   => 'member',
                    'data_class'   => 'private',
                    'projection'   => 'frontend.capability',
                    'cache_policy' => 'no-store',
                ] ),
                IARF_Policy_Action::MANAGE,
            ],
        ];

        $projection = [];
        foreach ( $definitions as $name => [ $resource, $action ] ) {
            $decision = $kernel->decide( $actor, $resource, $action );
            $projection[ $name ] = [
                'allowed'        => $decision->is_allowed(),
                'reason'         => $decision->reason(),
                'policy_version' => $decision->policy_version(),
            ];
        }

        // The kernel lets a site moderator through everywhere; the routes ask IARF_Sign_Up_Reviewers, which does not.
        if ( $projection['review_sign_ups']['allowed'] && ! in_array( IARF_Sign_Up_Reviewers::CAPABILITY, $capabilities, true ) ) {
            $projection['review_sign_ups']['allowed'] = false;
            $projection['review_sign_ups']['reason'] = 'resource_not_found';
        }
        // The report routes read who staffs a group now, so the hint follows the same rule, not the kernel's.
        if ( $projection['handle_reports']['allowed'] && ! in_array( IARF_Report_Handlers::CAPABILITY, $capabilities, true ) ) {
            $projection['handle_reports']['allowed'] = false;
            $projection['handle_reports']['reason'] = 'resource_not_found';
        }

        return [
            'account_state' => $state,
            'policy_version' => IARF_Policy_Kernel::VERSION,
            'actions'        => $projection,
        ];
    }

    private static function account_state( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) {
            return 'anonymous';
        }

        if ( function_exists( 'iarf_user_approval_status' ) ) {
            // The one account state every other check reads; a rejected account is suspended here.
            $state = iarf_user_approval_status( $user_id );
            return in_array( $state, [ 'pending', 'approved', 'deleted', 'suspended' ], true ) ? $state : 'suspended';
        }

        $status = strtolower( trim( (string) get_user_meta( $user_id, 'iarf_approval_status', true ) ) );
        if ( $status === '' || $status === 'approved' ) {
            return 'approved';
        }
        if ( $status === 'pending' ) {
            return 'pending';
        }
        if ( in_array( $status, [ 'deleted', 'suspended' ], true ) ) {
            return $status;
        }
        return 'suspended';
    }
}
