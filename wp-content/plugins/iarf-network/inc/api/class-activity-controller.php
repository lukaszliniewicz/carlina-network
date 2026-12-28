<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Activity_Controller {
    
    private $service;
    
    public function __construct( IARF_Activity_Service $service ) {
        $this->service = $service;
    }

    public function check_group_admin( $request ) {
        $group_id = (int) $request['id'];
        if (!$group_id) return false;
        return is_user_logged_in() && (groups_is_user_admin(get_current_user_id(), $group_id) || current_user_can('manage_options'));
    }

    /** Group admins, moderators and site admins: the people who may invite guests may also see and withdraw them. */
    public function check_topic_guest_manager( $request ) {
        $group_id = (int) $request['id'];
        return $group_id > 0 && is_user_logged_in() && iarf_can_invite_external_to_topic( get_current_user_id(), $group_id );
    }

    public function check_activity_context_admin( $request ) {
        if ( ! is_user_logged_in() ) return false;
        $activity = new BP_Activity_Activity( (int) $request['id'] );
        if ( empty( $activity->id ) ) return false;
        return self::may_manage_context( $activity );
    }

    /**
     * The rule for moving an activity or a reply: a site administrator, or a group administrator for an
     * activity of that group. A reply is judged by the activity it belongs to. The feed gives the same
     * answer to the Move action, so the menu and the route agree.
     */
    public static function may_manage_context( $activity ) {
        if ( ! is_user_logged_in() ) return false;
        if ( 'activity_comment' === (string) $activity->type && ! empty( $activity->item_id ) ) {
            $activity = new BP_Activity_Activity( (int) $activity->item_id );
            if ( empty( $activity->id ) ) return false;
        }
        if ( current_user_can( 'manage_options' ) ) return true;
        return 'groups' === (string) $activity->component
            && ! empty( $activity->item_id )
            && groups_is_user_admin( get_current_user_id(), (int) $activity->item_id );
    }
    
    public function register_routes() {
        $ns = 'iarf/v1';

        register_rest_route($ns, '/groups/(?P<id>\d+)/topics', [
            'methods' => 'GET',
            'callback' => [$this->service, 'get_group_topics'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/topics/shared-thread', [
            'methods' => 'GET',
            'callback' => [$this->service, 'get_shared_group_topic_thread'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/topics/move-theme', [
            'methods' => 'POST',
            'callback' => [$this->service, 'move_topic_to_theme'],
            'permission_callback' => [$this, 'check_group_admin'],
            'args' => [
                'id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Owning group ID.' ],
                'topic' => [ 'type' => 'string', 'required' => true, 'maxLength' => IARF_Activity_Write_Contract::MAX_TITLE_LENGTH, 'description' => 'Existing topic title in this group.' ],
                'theme' => [ 'type' => 'string', 'required' => true, 'maxLength' => 100, 'description' => 'Exact slug from the group settings forum_themes list, or general/empty to remove the themed classification.' ],
            ],
            'iarf_mcp' => [
                'summary' => 'Assign every activity in an existing group topic to one configured group theme. Read group settings and use an exact returned slug.',
                'side_effects' => 'Changes theme metadata for the complete topic and refreshes its topic-index classification.',
                'targeting' => 'This changes an editorial theme inside one group; it does not move content between groups or rename the topic.',
            ],
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/topics/revoke-guest', [
            'methods' => 'POST',
            'callback' => [$this->service, 'revoke_topic_guest'],
            'permission_callback' => [$this, 'check_topic_guest_manager'],
            'args' => [
                'id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Owning group ID.' ],
                'topic' => [ 'type' => 'string', 'required' => true, 'maxLength' => IARF_Activity_Write_Contract::MAX_TITLE_LENGTH, 'description' => 'Exact topic title in this group.' ],
                'user_id' => [ 'type' => 'integer', 'required' => true, 'minimum' => 1, 'description' => 'Guest to remove from this topic.' ],
            ],
        ]);

        register_rest_route($ns, '/groups/(?P<id>\d+)/topics/notify-all', [
            'methods' => 'POST',
            'callback' => [$this->service, 'toggle_topic_notify_all'],
            'permission_callback' => [$this, 'check_group_admin']
        ]);

        register_rest_route($ns, '/tags/(?P<tag>[\w-]+)/topics', [
            'methods' => 'GET',
            'callback' => [$this->service, 'get_tagged_topics'],
            'permission_callback' => '__return_true',
        ]);
        
        register_rest_route($ns, '/tags', [
            'methods' => 'GET',
            'callback' => [$this->service, 'get_all_tags'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route($ns, '/activity/topics', [
            'methods' => 'GET',
            'callback' => [$this->service, 'get_global_topics'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route($ns, '/topics', [
            'methods' => 'DELETE',
            'callback' => [$this->service, 'delete_whole_topic'],
            'permission_callback' => [$this->service, 'can_delete_topic_permissions']
        ]);

        register_rest_route($ns, '/activity', [
            'methods' => 'POST',
            'callback' => [$this->service, 'create_activity_custom'],
            'permission_callback' => [$this->service, 'check_create_activity_permissions'],
            'args' => IARF_Activity_Write_Contract::create_args(),
            'iarf_mcp' => [
                'summary' => 'Create a titled sitewide or group activity, reply, share, or inline poll. For a root group post use group_id; primary_item_id is only a reply root and is rejected for root posts. Read iarf://activity/guidance first.',
                'targeting' => 'Use group_id for a root group post. The server resolves the group and rejects conflicting component/item_id values. activity_comment inherits its destination from primary_item_id.',
                'rich_content' => 'HTML tables and canonical Mermaid figures are supported. Read iarf://editorial/rich-content-guidance for complete examples; raw Markdown is not parsed.',
                'strict_fields' => true,
                'preview' => 'Send the complete proposal with dry_run=true through iarf_preview before publication. The response is non-mutating and includes rendered content, the resolved destination, and requested/resolved notification policy.',
                'side_effects' => 'Unless dry_run=true, creates an immediately visible activity and may queue mentions and member notifications according to notification_mode, notification_audience, and group topic settings.',
                'idempotency' => 'Optional caller-stable idempotency_key. Identical retries by the same actor replay the original rich response; changed input returns 409.',
                'response_contract' => 'Returns ID, editorial title, generated activity_action, permalink, resolved group ID/name/slug, notification policy, context readback path, and idempotency replay state.',
            ],
        ]);

        register_rest_route($ns, '/activity/(?P<id>\d+)/context', [
            'methods' => 'GET',
            'callback' => [$this->service, 'resolve_activity_context'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Activity ID whose effective root, group, topic, and access context should be resolved.',
                ],
            ],
            'iarf_mcp' => [
                'summary' => 'Read the effective activity destination after a write. Use it to verify root_id, group_id, group slug/name, topic title, and access mode.',
                'side_effects' => 'none',
            ],
        ]);

        register_rest_route($ns, '/activity/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [$this->service, 'update_activity_content'],
            'permission_callback' => [$this->service, 'check_update_activity_permissions'],
            'args' => [
                'id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Existing activity ID.' ],
                'content' => [ 'type' => 'string', 'maxLength' => IARF_Activity_Write_Contract::MAX_CONTENT_LENGTH, 'description' => 'Replacement activity body.' ],
                'attachments' => IARF_Activity_Write_Contract::create_args()['attachments'],
                'topic' => [ 'type' => 'string', 'maxLength' => IARF_Activity_Write_Contract::MAX_TITLE_LENGTH, 'description' => 'Replacement editorial topic/title for a root activity.' ],
                'tags' => IARF_Activity_Write_Contract::create_args()['tags'],
                'theme' => IARF_Activity_Write_Contract::create_args()['theme'],
                'grant_guest_access' => IARF_Activity_Write_Contract::create_args()['grant_guest_access'],
            ],
            'iarf_mcp' => [
                'summary' => 'Update an existing activity body and author-owned attachments; eligible root metadata can also be updated. This route does not move an activity between groups. Use /activity/{id}/notify-all for notification-policy changes.',
                'semantics' => 'merge',
                'side_effects' => 'Changes the existing activity immediately and may refresh topic indexes and mention delivery.',
            ],
        ]);

        register_rest_route($ns, '/activity/pin', [
            'methods' => 'POST',
            'callback' => [$this->service, 'set_pinned_activity'],
            'permission_callback' => [$this->service, 'check_pin_permissions']
        ]);

        register_rest_route($ns, '/activity/pinned', [
            'methods' => 'GET',
            'callback' => [$this->service, 'get_pinned_activity'],
            'permission_callback' => '__return_true'
        ]);

        register_rest_route($ns, '/activity/subscribe', [
            'methods' => 'POST',
            'callback' => [$this->service, 'toggle_activity_subscription'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/activity/(?P<id>\d+)/move', [
            'methods' => 'POST',
            'callback' => [$this->service, 'move_flatten_activity'],
            'permission_callback' => [$this, 'check_activity_context_admin'],
            'args' => IARF_Activity_Write_Contract::move_args(),
            'iarf_mcp' => [
                'summary' => 'Move an activity or reply subtree into an existing topic within its current group or sitewide context. It never transfers an activity between groups.',
                'semantics' => 're-parent-within-context',
                'side_effects' => 'Re-parents the activity subtree, rebuilds the BuddyPress comment tree, refreshes topic indexes, and may remove an emptied source topic.',
                'targeting' => 'topic is an existing topic title in the current context. The activity existing component/item_id remains the ownership boundary.',
            ],
        ]);

        register_rest_route($ns, '/activity/(?P<id>\d+)/notify-all', [
            'methods' => 'POST',
            'callback' => [$this->service, 'set_activity_notify_all'],
            'permission_callback' => [$this, 'check_activity_context_admin'],
            'args' => [
                'enabled' => [
                    'type' => 'boolean',
                    'required' => true,
                    'description' => 'Desired root notification policy. true sets notify-all; false removes the root override and returns to normal/topic policy.',
                ],
            ],
            'iarf_mcp' => [
                'summary' => 'Idempotently set notify-all policy on an existing activity root. A reply ID resolves explicitly to its root.',
                'semantics' => 'set',
                'patch_supported' => false,
                'side_effects' => 'Changes notification-policy metadata for future activity/replies only. It never re-sends or retroactively creates notifications.',
                'targeting' => 'Send enabled=true or enabled=false. The response reports requested_id, effective root_id, whether a reply was resolved, before/after/effective state, and notifications_sent=0.',
                'idempotency' => 'Repeating the same enabled value is safe and leaves the same effective state.',
            ],
        ]);

        register_rest_route($ns, '/activity/(?P<id>\d+)/change-theme', [
            'methods' => 'POST',
            'callback' => [$this->service, 'set_activity_theme'],
            'permission_callback' => [$this, 'check_activity_context_admin'],
            'args' => [
                'id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Activity whose effective root topic should be reclassified.' ],
                'theme' => [ 'type' => 'string', 'required' => true, 'maxLength' => 100, 'description' => 'Exact slug from the resolved group/global forum_themes list, or general/empty to remove the themed classification.' ],
            ],
            'iarf_mcp' => [
                'summary' => 'Reclassify an activity root and its same-context topic using an existing configured theme. Read destination settings first.',
                'side_effects' => 'Changes existing topic/activity theme metadata immediately and refreshes topic indexes.',
                'targeting' => 'A reply ID resolves to its root. Theme assignment never changes the owning group or topic title.',
            ],
        ]);
        
        register_rest_route($ns, '/activity/(?P<id>\d+)/likes', [
            'methods' => 'GET',
            'callback' => [$this->service, 'get_activity_likes'],
            'permission_callback' => 'iarf_rest_require_approved_user'
        ]);

        register_rest_route($ns, '/themes/subscriptions', [
            'methods' => 'GET',
            'callback' => [$this->service, 'get_theme_subscriptions'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/themes/subscribe', [
            'methods' => 'POST',
            'callback' => [$this->service, 'toggle_theme_subscription'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/submit-article', [
            'methods' => 'POST',
            'callback' => [$this->service, 'submit_article'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        // Register REST Fields
        register_rest_field( 'activity', 'tags', array(
            'get_callback'    => function( $object ) {
                $tags = bp_activity_get_meta( $object['id'], 'iarf_activity_tags', true );
                return $tags ? explode(',', $tags) : [];
            },
            'update_callback' => function( $value, $object ) {
                if ( ! empty( $value ) ) {
                    // Saving tags here must not bypass the course posting rule:
                    // check the sanitised value that would be saved, as on create.
                    $tags = is_array( $value ) ? implode( ',', $value ) : (string) $value;
                    if ( ! $this->service->user_can_post_to_course_discussions( sanitize_text_field( $tags ), get_current_user_id() ) ) {
                        return new WP_Error( 'rest_forbidden', 'You do not have permission to post in this discussion.', array( 'status' => 403 ) );
                    }
                    $this->service->save_activity_tags_meta( $object->id, $value );
                }
                return true;
            },
            'schema'          => array(
                'type'        => 'array',
                'items'       => array('type' => 'string'),
                'description' => 'Tags for the activity',
            ),
        ));

        register_rest_field( 'activity', 'iarf_topic_title', array(
            'get_callback'    => function( $object ) {
                return bp_activity_get_meta( $object['id'], 'iarf_topic_title', true );
            },
            'update_callback' => [ IARF_Activity_BuddyPress_Write_Adapter::class, 'update_topic' ],
            'schema'          => array(
                'type'        => 'string',
                'description' => 'Topic title for the activity',
            ),
        ));

        register_rest_field( 'activity', 'iarf_theme', array(
            'get_callback'    => function( $object ) {
                return bp_activity_get_meta( $object['id'], 'iarf_theme_slug', true ) ?: null;
            },
            'schema'          => array(
                'type'        => 'string',
                'description' => 'Theme slug for the activity',
            ),
        ));

        register_rest_field( 'activity', 'iarf_created_at', array(
            'get_callback'    => function( $object ) {
                $created_at = bp_activity_get_meta( $object['id'], 'iarf_created_at', true );
                return $created_at ? gmdate( 'c', strtotime( $created_at ) ) : ( IARF_BP_REST_Date_Offsets::utc_iso( $object['date_gmt'] ?? null ) ?? $object['date'] );
            },
            'schema'          => array(
                'type'        => 'string',
                'format'      => 'date-time',
                'description' => 'Original creation date if post was bumped',
            ),
        ));

        register_rest_field( 'activity', 'favoriters_preview', array(
            'get_callback'    => function( $object ) {
                if ( ! iarf_activity_liker_identities_visible( (int) $object['id'], get_current_user_id() ) ) {
                    return [];
                }
                $favoriters = bp_activity_get_meta( $object['id'], 'iarf_favoriters', true );
                if ( ! is_array( $favoriters ) ) $favoriters = [];
                $preview = [];
                foreach( $favoriters as $uid ) {
                    if ( count($preview) >= 3 ) break;
                    $u = get_userdata($uid);
                    if ($u) {
                        $preview[] = [
                            'id' => $uid,
                            'name' => $u->display_name,
                            'avatar' => get_avatar_url($uid, ['size' => 48])
                        ];
                    }
                }
                return $preview;
            },
            'schema'          => array(
                'type'        => 'array',
                'description' => 'Preview of users who liked the post',
            ),
        ));

        register_rest_field( 'activity', 'group_slug', array(
            'get_callback'    => function( $object ) {
                if ( $object['component'] === 'groups' && !empty($object['primary_item_id']) ) {
                    $group = groups_get_group( ['group_id' => $object['primary_item_id']] );
                    return $group ? $group->slug : null;
                }
                return null;
            },
            'schema'          => array(
                'type'        => 'string',
                'description' => 'Slug of the group if activity belongs to one',
            ),
        ));

        register_rest_field( 'activity', 'is_subscribed', array(
            'get_callback'    => function( $object ) {
                $user_id = get_current_user_id();
                if ( ! $user_id ) return false;
                $subscribers = bp_activity_get_meta( $object['id'], 'iarf_activity_subscribers', true );
                return is_array($subscribers) && in_array($user_id, $subscribers);
            },
            'schema'          => array(
                'type'        => 'boolean',
                'description' => 'Whether current user is subscribed to this thread',
            ),
        ));

        register_rest_field( 'activity', 'is_notify_all', array(
            'get_callback'    => function( $object ) {
                $is_notify_all = (bool) bp_activity_get_meta( $object['id'], '_iarf_notify_all', true );
                if (!$is_notify_all && $object['component'] === 'groups' && !empty($object['primary_item_id'])) {
                    $topic = bp_activity_get_meta( $object['id'], 'iarf_topic_title', true );
                    if ($topic) {
                        $notifies = groups_get_groupmeta($object['primary_item_id'], 'iarf_notify_all_topics', true) ?: [];
                        $is_notify_all = in_array($topic, $notifies);
                    }
                }
                return $is_notify_all;
            },
            'schema'          => array(
                'type'        => 'boolean',
                'description' => 'Whether this post notifies all group members',
            ),
        ));

        register_rest_field( 'activity', 'shared_activity', array(
            'get_callback'    => function( $object ) {
                return IARF_API_Enrichment::instance()->shared_activity_for_response(
                    new BP_Activity_Activity( (int) $object['id'] )
                );
            },
            'schema'          => array(
                'type'        => 'object',
                'description' => 'The original shared activity object',
            ),
        ));

    }
}
