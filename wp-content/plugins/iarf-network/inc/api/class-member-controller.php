<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/site-languages.php';

class IARF_Member_Controller {
    private $service;
    
    public function __construct( IARF_Member_Service $service ) {
        $this->service = $service;
    }
    
    public function register_routes() {
        $ns = 'iarf/v1';

        register_rest_route($ns, '/members/(?P<slug>[\w.-]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_full_profile'],
            'permission_callback' => [$this, 'can_read_member_profile'],
            'args' => [
                'view_as' => [
                    'type' => 'string',
                    'enum' => [ 'member', 'friend' ],
                    'required' => false,
                ],
            ],
            'iarf_mcp' => [
                'summary' => 'Read a viewer-scoped member profile as a signed-in, approved member; the slug me reads the signed-in account at any approval status. profile_email is the XProfile contact address and follows profile visibility; account_email is the canonical WordPress account address and is returned only to the member or a site administrator. email remains a compatibility alias of account_email.',
                'side_effects' => 'none',
                'privacy' => 'Member profiles are for signed-in, approved members only; signed-out callers are refused. Ordinary member reads never expose account_email. Site administrators may inspect both account_email and profile_email for support and administration.',
            ],
        ]);

        register_rest_route($ns, '/members/(?P<id>\d+)/profile', [
            'methods' => 'POST',
            'callback' => [$this, 'update_member_profile'],
            'permission_callback' => [$this, 'is_me_or_admin'],
            'args' => [
                'fields' => [ 'type' => 'object', 'required' => true ],
                'visibility' => [ 'type' => 'object', 'required' => false ],
                'catalogue_revision' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
                'native_signature' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
            ],
            'iarf_mcp' => [
                'summary' => 'Validate and save a profile patch. Fields use stable catalogue keys or legacy native root IDs; fields may be empty when visibility changes are supplied. Supply both catalogue_revision and native_signature when using an editor schema. Visibility optionally maps the same field keys to allowed visibility level names and is owner-only.',
                'side_effects' => 'Native profile setters run only after complete validation. All stricter visibility levels are written before any value, and looser ones after every value. Partial persistence is reported with persisted, failed and pending field keys, for levels under visibility; retry skips values already matching canonical readback.',
                'privacy' => 'Only an approved owner or a site administrator/moderator can edit a profile, subject to field policy and target member-type applicability. Only the owner may submit visibility changes; other callers, including administrators, are refused with profile_visibility_owner_only and nothing is saved. Profile patches cannot edit account credentials, roles or capabilities.',
            ],
        ]);

        register_rest_route($ns, '/members/(?P<id>\d+)/account', [
            'methods' => 'POST',
            'callback' => [$this, 'update_member_account'],
            'permission_callback' => [$this, 'is_me_or_admin'],
        ]);

        register_rest_route($ns, '/members/(?P<id>\d+)/account', [
            'methods' => 'GET',
            'callback' => [$this, 'get_member_account'],
            'permission_callback' => [$this, 'is_me_or_admin'],
        ]);

        register_rest_route($ns, '/bookmarks', [
            'methods' => 'GET',
            'callback' => [$this, 'get_user_bookmarks'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/bookmarks', [
            'methods' => 'POST',
            'callback' => [$this, 'add_user_bookmark'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/bookmarks/(?P<id>[\w-]+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'delete_user_bookmark'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/bookmarks/(?P<id>[\w-]+)', [
            'methods' => 'PATCH',
            'callback' => [$this, 'update_user_bookmark'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/register', [
            'methods' => 'POST',
            'callback' => [$this, 'register_user'],
            'permission_callback' => '__return_true',
            'args' => [
                'schema_revision' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'required' => false ],
                'answers' => [ 'type' => 'object', 'required' => false ],
                'iarf_registration_guard' => [ 'type' => 'string', 'maxLength' => 0, 'required' => false ],
                'challenge' => [ 'type' => 'object', 'required' => false ],
                'language' => [ 'type' => 'string', 'enum' => iarf_network_interface_languages(), 'required' => false ],
            ],
            'iarf_mcp' => [
                'summary' => 'Submit answers addressed by item ID from the current public registration schema, its schema_revision and an Idempotency-Key header.',
                'side_effects' => 'Creates and activates one pending Native account. Exact retries reconcile the owned signup and cannot reset an existing account password. Interrupted or uncertain accounts remain pending for administrator recovery.',
                'privacy' => 'Anonymous only. Passwords, raw request bodies and caller keys are excluded from the attempt journal. Newsletter consent is optional and defaults to false.',
            ],
        ]);

        register_rest_route($ns, '/members/me/group-order', [
            'methods' => 'POST',
            'callback' => [$this, 'update_user_group_order'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/friends/add', [
            'methods' => 'POST',
            'callback' => [$this, 'friend_add'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'friend_id' => [ 'type' => 'integer', 'required' => true, 'minimum' => 1 ],
            ],
        ]);

        register_rest_route($ns, '/friends/accept', [
            'methods' => 'POST',
            'callback' => [$this, 'friend_accept'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/friends/remove', [
            'methods' => 'POST',
            'callback' => [$this, 'friend_remove'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/members/me/group-invites', [
            'methods' => 'GET',
            'callback' => [$this, 'get_my_group_invites'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/members/me/friend-requests', [
            'methods' => 'GET',
            'callback' => [$this, 'get_my_friend_requests'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/members/me/topic-invitations', [
            'methods' => 'GET',
            'callback' => [$this, 'get_my_topic_invitations'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/members/me/meetings', [
            'methods' => 'GET',
            'callback' => [$this, 'get_my_meetings'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'view' => [
                    'type' => 'string',
                    'default' => 'planned',
                    'enum' => [ 'planned' ],
                ],
                'page' => [
                    'type' => 'integer',
                    'default' => 1,
                    'minimum' => 1,
                ],
                'per_page' => [
                    'type' => 'integer',
                    'default' => 100,
                    'minimum' => 1,
                    'maximum' => 100,
                ],
            ],
            'iarf_mcp' => [
                'summary' => 'List the authenticated member’s planned group and private meetings with a privacy-safe summary.',
                'side_effects' => 'none',
                'privacy' => 'Actor-scoped meeting projection. It omits descriptions, agendas, join links, and participant identities.',
            ],
        ]);

        register_rest_route($ns, '/members/me/notifications', [
            'methods' => 'GET',
            'callback' => [$this, 'get_notification_prefs'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'iarf_mcp' => [
                'summary' => 'Read notification preferences and structured email subscriptions for the MCP credential owner before changing them.',
                'side_effects' => 'none',
            ],
        ]);

        register_rest_route($ns, '/members/me/notifications', [
            'methods' => 'POST',
            'callback' => [$this, 'update_notification_prefs'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => self::notification_preference_args(),
            'iarf_mcp' => [
                'summary' => 'Partially update notification preferences and allowlisted optional email subscriptions for the MCP credential owner, including global channels, messages, scheduling-poll organiser alerts, and per-group overrides.',
                'semantics' => 'merge',
                'patch_supported' => false,
                'side_effects' => 'Changes future email, push, in-app, digest, and scheduling-poll organiser delivery preferences. Optional email subscription updates may create or revoke only the credential owner’s reversible suppression records; hard-bounce, complaint, provider, and mandatory policies are never cleared. Global channel-off settings remain a ceiling over group activity overrides; organiser-alert channels are controlled by their dedicated category.',
            ],
        ]);

        register_rest_route($ns, '/members/me/device-timezone', [
            'methods' => 'POST',
            'callback' => [$this, 'update_device_timezone'],
            'permission_callback' => [$this, 'can_update_device_timezone'],
            'args' => [
                'timezone' => [
                    'type' => 'string',
                    'required' => true,
                    'maxLength' => 64,
                ],
            ],
        ]);

        register_rest_route($ns, '/admin/users', [
            'methods' => 'GET',
            'callback' => [$this->service, 'admin_get_users'],
            'permission_callback' => function() { return current_user_can('manage_options'); },
            'args' => [
                'page' => [
                    'type' => 'integer',
                    'default' => 1,
                    'minimum' => 1,
                ],
                'per_page' => [
                    'type' => 'integer',
                    'default' => 20,
                    'minimum' => 1,
                    'maximum' => 100,
                ],
                'status' => [
                    'type' => 'string',
                    'default' => 'all',
                    'enum' => [ 'all', 'pending', 'address_overdue', 'suspended' ],
                ],
                'search' => [
                    'type' => 'string',
                    'maxLength' => 100,
                ],
            ],
        ]);

        register_rest_route($ns, '/admin/users/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this->service, 'admin_get_user'],
            'permission_callback' => function() { return current_user_can('manage_options'); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                ],
            ],
        ]);

        register_rest_route($ns, '/admin/users/(?P<id>\d+)/approve', [
            'methods' => 'POST',
            'callback' => [$this->service, 'admin_approve_user'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route($ns, '/admin/users/(?P<id>\d+)/reject', [
            'methods' => 'POST',
            'callback' => [$this->service, 'admin_reject_user'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);

        register_rest_route($ns, '/admin/users/(?P<id>\d+)/suspend', [
            'methods' => 'POST',
            'callback' => [$this->service, 'admin_suspend_user'],
            'permission_callback' => function() { return current_user_can('manage_options'); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'The approved member to suspend.',
                ],
                'reason' => [
                    'type' => 'string',
                    'required' => true,
                    'minLength' => 3,
                    'maxLength' => 1000,
                    'description' => 'Why the account is suspended, from 3 to 1000 characters. The member sees it when they are mailed.',
                ],
                'notify' => [
                    'type' => 'boolean',
                    'default' => true,
                    'description' => 'Whether to mail the member about the suspension.',
                ],
                'hide_posts' => [
                    'type' => 'boolean',
                    'default' => false,
                    'description' => 'Whether the member\'s posts are hidden for as long as the suspension lasts.',
                ],
            ],
        ]);

        register_rest_route($ns, '/admin/users/(?P<id>\d+)/restore', [
            'methods' => 'POST',
            'callback' => [$this->service, 'admin_restore_user'],
            'permission_callback' => function() { return current_user_can('manage_options'); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'The suspended member to restore to the state held before the suspension.',
                ],
            ],
        ]);

        register_rest_route($ns, '/admin/users/(?P<id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this->service, 'admin_delete_user'],
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ]);
    }

    private static function notification_preference_args() {
        $email_frequency = [
            'type' => 'string',
            'enum' => [ 'immediate', 'daily', 'threedays', 'weekly', 'none' ],
        ];
        $channel_override = [
            'type' => 'object',
            'properties' => [
                'email_frequency' => [ 'type' => 'string', 'enum' => [ 'inherit', 'immediate', 'daily', 'threedays', 'weekly', 'none' ] ],
                'push_enabled' => [ 'type' => [ 'boolean', 'null' ], 'description' => 'Use null to inherit the global channel setting.' ],
                'in_app_enabled' => [ 'type' => [ 'boolean', 'null' ], 'description' => 'Use null to inherit the global channel setting.' ],
            ],
        ];

        return [
            'email_frequency' => $email_frequency,
            'push_enabled' => [ 'type' => 'boolean' ],
            'in_app_enabled' => [ 'type' => 'boolean' ],
            'network_digest_frequency' => [ 'type' => 'string', 'enum' => [ 'daily', 'threedays', 'weekly', 'never' ] ],
            'comment_view_mode' => [ 'type' => 'string', 'enum' => [ 'flat', 'threaded' ] ],
            'messages' => [
                'type' => 'object',
                'description' => 'Partial direct-message channel preferences.',
                'properties' => [
                    'email_frequency' => $email_frequency,
                    'push_enabled' => [ 'type' => 'boolean' ],
                ],
            ],
            'scheduling_poll_organizer' => [
                'type' => 'object',
                'description' => 'Alerts when participants submit, update, or remove availability in scheduling polls you organise. Email is aggregated into at most one summary per poll per hour.',
                'properties' => [
                    'email_enabled' => [ 'type' => 'boolean' ],
                    'push_enabled' => [ 'type' => 'boolean' ],
                    'in_app_enabled' => [ 'type' => 'boolean' ],
                ],
            ],
            'library_sharing' => [
                'type' => 'object',
                'properties' => [
                    'email_enabled' => [ 'type' => 'boolean' ],
                    'in_app_enabled' => [ 'type' => 'boolean' ],
                    'push_enabled' => [ 'type' => 'boolean' ],
                ],
            ],
            'coursework' => [
                'type' => 'object',
                'properties' => [
                    'email_enabled' => [ 'type' => 'boolean' ],
                    'in_app_enabled' => [ 'type' => 'boolean' ],
                    'push_enabled' => [ 'type' => 'boolean' ],
                ],
            ],
            'groups' => [
                'type' => 'object',
                'description' => 'Partial map keyed by numeric group ID. Existing unspecified group overrides are preserved.',
                'additionalProperties' => $channel_override,
            ],
            'courses' => [
                'type' => 'object',
                'description' => 'Partial map keyed by numeric course ID.',
                'additionalProperties' => [ 'type' => 'string' ],
            ],
            'email_subscriptions' => [
                'type' => 'object',
                'description' => 'Strict member-owned optional email controls. Account, security, and operational categories remain mandatory.',
                'properties' => [
                    'global_optional' => [ 'type' => 'boolean' ],
                    'streams' => [
                        'type' => 'object',
                        'additionalProperties' => [ 'type' => 'boolean' ],
                    ],
                ],
            ],
        ];
    }
    
    /**
     * Member profiles are for signed-in, approved members. The account's own
     * profile (`me`) stays readable at any approval status: the pending
     * screen reads it, and the account-approval gate exempts it too.
     */
    public function can_read_member_profile( $request ) {
        if ( $request->get_param( 'slug' ) === 'me' ) {
            return get_current_user_id() > 0
                ? true
                : new WP_Error( 'rest_not_logged_in', 'Authentication is required.', [ 'status' => 401 ] );
        }
        return iarf_rest_require_approved_user();
    }

    public function is_me_or_admin($request) {
        $target_id = (int) $request['id'];
        $current_id = get_current_user_id();
        return $current_id && ($current_id === $target_id || current_user_can('bp_moderate') || current_user_can('manage_options'));
    }

    /** Signed-in, approved members only: the personal calendar's own check. */
    public function can_update_device_timezone() {
        if ( ! is_user_logged_in() ) {
            return new WP_Error( 'rest_not_logged_in', 'Sign in to save your time zone.', [ 'status' => 401 ] );
        }
        if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( get_current_user_id() ) ) {
            return new WP_Error( 'rest_account_pending', 'Your Network account must be approved.', [ 'status' => 403 ] );
        }
        return true;
    }

    /**
     * Remember the browser's time zone for message times when the member has
     * not chosen one in the Calendar. The Calendar choice is never touched.
     */
    public function update_device_timezone($request) {
        $user_id = get_current_user_id();
        $requested = $request->get_param( 'timezone' );
        $timezone = is_string( $requested ) ? iarf_canonical_iana_timezone( $requested ) : '';
        if ( '' === $timezone ) {
            return new WP_Error( 'invalid_timezone', 'Choose a valid IANA time zone.', [ 'status' => 422 ] );
        }

        $changed = get_user_meta( $user_id, 'iarf_network_device_timezone', true ) !== $timezone;
        if ( $changed ) update_user_meta( $user_id, 'iarf_network_device_timezone', $timezone );

        return rest_ensure_response( [ 'timezone' => $timezone, 'changed' => $changed ] );
    }

    public function get_full_profile($request) { return $this->service->get_full_profile($request); }
    public function update_member_profile($request) { return $this->service->update_member_profile($request); }
    public function update_member_account($request) { return $this->service->update_member_account($request); }
    public function get_member_account($request) { return $this->service->get_member_account($request); }
    public function update_user_group_order($request) { return $this->service->update_user_group_order($request); }
    public function get_my_group_invites($request) { return $this->service->get_my_group_invites($request); }
    public function get_my_topic_invitations($request) { return $this->service->get_my_topic_invitations($request); }
    public function get_my_meetings($request) { return $this->service->get_my_meetings($request); }
    public function get_notification_prefs($request) { return $this->service->get_notification_prefs($request); }
    public function update_notification_prefs($request) { return $this->service->update_notification_prefs($request); }
    public function get_user_bookmarks($request) { return $this->service->get_user_bookmarks($request); }
    public function add_user_bookmark($request) { return $this->service->add_user_bookmark($request); }
    public function update_user_bookmark($request) { return $this->service->update_user_bookmark($request); }
    public function delete_user_bookmark($request) { return $this->service->delete_user_bookmark($request); }
    public function register_user($request) { return $this->service->register_user($request); }
    public function get_my_friend_requests() { return $this->service->get_my_friend_requests(); }
    public function friend_add($request) { return $this->service->friend_add($request); }
    public function friend_accept($request) { return $this->service->friend_accept($request); }
    public function friend_remove($request) { return $this->service->friend_remove($request); }
}
