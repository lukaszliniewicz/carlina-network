<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/profiles/class-profile-visibility.php';
require_once dirname( __DIR__ ) . '/profiles/class-address-confirmation.php';
require_once __DIR__ . '/class-activity-topic-repository.php';
require_once __DIR__ . '/class-member-profile-reader.php';
require_once dirname( __DIR__ ) . '/privacy/class-media-privacy.php';
require_once __DIR__ . '/class-sign-up-review-service.php';

class IARF_Member_Service {

    private ?IARF_Profile_Manager_Module $profile_manager = null;
    private ?IARF_Member_Profile_Reader $profile_reader = null;

    public function __construct( ?IARF_Profile_Manager_Module $profile_manager = null ) {
        $this->profile_manager = $profile_manager;
    }

    public function get_full_profile($request, bool $complete_admin_fields = false) {
        return $this->profile_reader()->get_full_profile( $request, $complete_admin_fields );
    }

    private function profile_reader(): IARF_Member_Profile_Reader {
        return $this->profile_reader ??= new IARF_Member_Profile_Reader( $this->profile_manager );
    }

    public function update_member_profile($request) {
        return ( new IARF_Profile_Value_Controller() )->update_member_profile( $request );
    }

    /** Credentials changes are proved and confirmed by IARF_Account_Credentials_Service. */
    public function update_member_account($request) {
        $body = $request->get_json_params();
        if ( ! is_array( $body ) ) {
            return new WP_Error( 'account_request_invalid', __('Account request is invalid.', 'iarf-network'), [ 'status' => 400 ] );
        }
        return ( new IARF_Account_Credentials_Service() )->update( (int) $request['id'], get_current_user_id(), $body );
    }

    public function get_member_account($request) {
        return ( new IARF_Account_Credentials_Service() )->state( (int) $request['id'] );
    }

    public function update_user_group_order($request) {
        $user_id = get_current_user_id();
        $params = $request->get_json_params();
        $order = isset($params['order']) ? $params['order'] : [];

        if ( ! is_array($order) ) return new WP_Error('invalid_data', __('Order must be an array', 'iarf-network'), ['status' => 400]);

        $order = array_map('intval', $order);
        update_user_meta($user_id, 'iarf_user_group_order', $order);

        return ['success' => true];
    }

    public function get_my_group_invites($request) {
        $user_id = get_current_user_id();
        $invites = groups_get_invites_for_user( $user_id, 50 ); 
        
        $data = [];
        if ( !empty($invites['groups']) ) {
            // A group carries neither the sender nor the date; the sent invitation does. The latest one counts.
            $sent = [];
            foreach ( groups_get_invites( [ 'user_id' => $user_id, 'invite_sent' => 'sent' ] ) as $invitation ) {
                $group_id = (int) $invitation->item_id;
                if ( ! isset( $sent[ $group_id ] ) || (string) $invitation->date_modified > (string) $sent[ $group_id ]->date_modified ) {
                    $sent[ $group_id ] = $invitation;
                }
            }
            foreach ( $invites['groups'] as $group ) {
                $invitation = $sent[ (int) $group->id ] ?? null;
                $inviter_id = $invitation ? (int) $invitation->inviter_id : 0;
                $inviter_name = bp_core_get_user_displayname($inviter_id);
                if ( ! $inviter_name ) {
                    $inviter_name = __('a member', 'iarf-network');
                }

                $avatar = class_exists( 'IARF_Group_Avatar_Derivative_Service' )
                    ? IARF_Group_Avatar_Derivative_Service::get_group_avatar_url( $group->id, 'full' )
                    : bp_core_fetch_avatar(['item_id' => $group->id, 'object' => 'group', 'type' => 'full', 'html' => false]);
                
                $message_html = sprintf( __('You have been invited to join <strong>%1$s</strong> by %2$s.', 'iarf-network'), esc_html($group->name), esc_html($inviter_name) );

                $data[] = [
                    'id' => $group->id, 
                    'group_id' => $group->id,
                    'group_name' => stripslashes( $group->name ),
                    'group_avatar' => $avatar,
                    'inviter_name' => $inviter_name,
                    'date_modified' => IARF_BP_REST_Date_Offsets::utc_iso( $invitation->date_modified ?? null ),
                    'message' => [
                        'rendered' => $message_html
                    ]
                ];
            }
        }
        
        return rest_ensure_response($data);
    }

    /** Friend requests waiting for the caller's answer, newest first, with what the sender's member card says. */
    public function get_my_friend_requests() {
        $user_id = (int) get_current_user_id();
        if ( $user_id <= 0 || ! class_exists( 'BP_Friends_Friendship' ) ) return rest_ensure_response( [] );
        $hidden = iarf_unapproved_user_ids();
        if ( false === $hidden ) {
            return new WP_Error( 'friend_requests_unavailable', __( 'Your friend requests could not be loaded.', 'iarf-network' ), [ 'status' => 503 ] );
        }

        $requests = [];
        foreach ( BP_Friends_Friendship::get_friendships( $user_id, [ 'friend_user_id' => $user_id, 'is_confirmed' => false ] ) as $friendship ) {
            $sender_id = (int) $friendship->initiator_user_id;
            // An account that is gone or not approved cannot be befriended, so there is nothing to answer.
            $sender = in_array( $sender_id, $hidden, true ) ? false : get_userdata( $sender_id );
            if ( ! $sender ) continue;
            $extended   = iarf_get_extended_member_data( $sender_id, $user_id );
            $requests[] = [
                'id'      => (int) $friendship->id,
                'user_id' => $sender_id,
                'name'    => (string) $sender->display_name,
                'slug'    => (string) $sender->user_nicename,
                'avatar'  => (string) bp_core_fetch_avatar( [ 'item_id' => $sender_id, 'type' => 'full', 'html' => false ] ),
                'card'    => IARF_Member_Card_Lines::for_chapter( $extended['chapter'] ?? false ),
                'date'    => IARF_BP_REST_Date_Offsets::utc_iso( $friendship->date_created ),
            ];
        }
        return rest_ensure_response( $requests );
    }

    public function get_my_topic_invitations($request) {
        global $wpdb;

        $user_id = get_current_user_id();
        $bp = buddypress();

        $table_access = $wpdb->prefix . 'iarf_topic_access';
        $table_topics = $wpdb->prefix . 'iarf_topics_index';
        $groups_table = $bp->groups->table_name;

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT
                a.group_id,
                a.topic_title,
                a.granted_by,
                a.source_activity_id,
                a.created_at,
                a.updated_at,
                t.post_count,
                t.last_active,
                g.name AS group_name,
                g.slug AS group_slug
             FROM {$table_access} a
             INNER JOIN {$groups_table} g
                ON g.id = a.group_id
             LEFT JOIN {$table_topics} t
                ON t.group_id = a.group_id
               AND t.title = a.topic_title
             WHERE a.user_id = %d
               AND a.status = 'active'
             ORDER BY COALESCE(t.last_active, a.updated_at) DESC",
            $user_id
        ) );

        // Counts, activity and the post an invitation opens at are what the guest can see.
        $hidden_owner_ids = iarf_activity_hidden_owner_ids( (int) $user_id );
        if ( empty( $rows ) || false === $hidden_owner_ids ) {
            return rest_ensure_response( [] );
        }
        $visible_stats = [];
        $topic_repository = new IARF_Activity_Topic_Repository();
        if ( $hidden_owner_ids ) {
            $index_rows = array_map( static fn( $row ) => (object) [ 'title' => $row->topic_title, 'group_id' => (int) $row->group_id ], $rows );
            $visible_stats = $topic_repository->visible_stats( $topic_repository->scopes_for_rows( $index_rows ), false, $hidden_owner_ids );
        }

        $data = [];

        foreach ( $rows as $row ) {
            if ( $hidden_owner_ids ) {
                $stats = $visible_stats[ $topic_repository->row_key( $row->topic_title, (int) $row->group_id ) ] ?? null;
                $row->post_count = $stats ? $stats->post_count : 0;
                $row->last_active = $stats ? $stats->last_active : null;
            }
            $group_id = (int) $row->group_id;
            $topic_title = iarf_topic_access_normalize_title( $row->topic_title );

            if ( $group_id <= 0 || $topic_title === '' ) {
                continue;
            }

            $access_mode = iarf_get_group_topic_access_mode( $user_id, $group_id, $topic_title );
            if ( $access_mode !== 'topic_guest' ) {
                continue;
            }

            $granted_by = (int) $row->granted_by;
            $inviter_name = $granted_by ? bp_core_get_user_displayname( $granted_by ) : __('a moderator', 'iarf-network');

            $root_id = iarf_topic_access_get_root_activity_id( $group_id, $topic_title, $hidden_owner_ids );

            $message_html = sprintf(
                __('You were invited to the discussion <strong>%1$s</strong> in <strong>%2$s</strong> by %3$s.', 'iarf-network'),
                esc_html( $topic_title ),
                esc_html( stripslashes( $row->group_name ) ),
                esc_html( $inviter_name )
            );

            $data[] = [
                'id' => md5( $group_id . '|' . $topic_title . '|' . $user_id ),
                'group_id' => $group_id,
                'group_name' => stripslashes( $row->group_name ),
                'group_slug' => $row->group_slug,
                'group_avatar' => class_exists( 'IARF_Group_Avatar_Derivative_Service' )
                    ? IARF_Group_Avatar_Derivative_Service::get_group_avatar_url( $group_id, 'full' )
                    : bp_core_fetch_avatar([
                        'item_id' => $group_id,
                        'object' => 'group',
                        'type' => 'full',
                        'html' => false,
                    ]),
                'topic_title' => $topic_title,
                'root_id' => (int) $root_id,
                'post_count' => isset( $row->post_count ) ? (int) $row->post_count : 0,
                'last_active' => $row->last_active ? gmdate( 'c', strtotime( $row->last_active ) ) : null,
                'granted_by' => $granted_by,
                'inviter_name' => $inviter_name,
                'source_activity_id' => (int) $row->source_activity_id,
                'updated_at' => $row->updated_at ? gmdate( 'c', strtotime( $row->updated_at ) ) : null,
                'message' => [
                    'rendered' => $message_html,
                ],
                'access_mode' => $access_mode,
            ];
        }

        return rest_ensure_response( $data );
    }

    /**
     * Project the authenticated actor's planned group and private meetings.
     *
     * This is intentionally a summary projection. Meeting detail, agenda,
     * provider links, and participant identities remain on their existing
     * exact-resource routes.
     */
    public function get_my_meetings($request) {
        global $wpdb;

        $user_id = get_current_user_id();
        if ( $user_id <= 0 ) {
            return new WP_Error( 'rest_forbidden', __('Sign in to view planned meetings.', 'iarf-network'), [ 'status' => 401 ] );
        }

        $view = method_exists( $request, 'get_param' ) ? $request->get_param( 'view' ) : ( $request['view'] ?? 'planned' );
        $view = sanitize_key( (string) ( $view ?: 'planned' ) );
        if ( 'planned' !== $view ) {
            return new WP_Error( 'unsupported_view', __('Only the planned meetings view is supported.', 'iarf-network'), [ 'status' => 400 ] );
        }

        $page = method_exists( $request, 'get_param' ) ? $request->get_param( 'page' ) : ( $request['page'] ?? 1 );
        $per_page = method_exists( $request, 'get_param' ) ? $request->get_param( 'per_page' ) : ( $request['per_page'] ?? 100 );
        $page = max( 1, (int) ( $page ?: 1 ) );
        $per_page = max( 1, min( 100, (int) ( $per_page ?: 100 ) ) );
        $now = gmdate( 'Y-m-d H:i:s' );

        $items = [];
        $group_access = [];
        $group_manage = [];
        $group_projection = [];
        $meetings = class_exists( 'IARF_Meetings_Service' ) ? new IARF_Meetings_Service() : null;

        // The candidate query narrows the work to the actor's current group
        // memberships and exact participant grants. The service check below
        // remains the authority for group visibility and meeting access,
        // including the meetings-enabled and moderator/admin rules.
        if ( $meetings && function_exists( 'buddypress' ) ) {
            $bp = buddypress();
            $groups_table = $bp->groups->table_name;
            $members_table = $bp->groups->table_name_members;
            $meeting_table = $wpdb->prefix . 'iarf_group_meetings';
            $participants_table = $wpdb->prefix . 'iarf_group_meeting_participants';
            $is_super_admin = function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) ? 1 : 0;

            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT DISTINCT
                    m.id AS meeting_id,
                    m.group_id,
                    m.title,
                    m.status,
                    m.start_at,
                    m.timezone,
                    m.duration_minutes,
                    m.scheduling_poll_id,
                    m.updated_at,
                    g.name AS group_name,
                    g.slug AS group_slug
                 FROM {$meeting_table} m
                 INNER JOIN {$groups_table} g
                    ON g.id = m.group_id
                 LEFT JOIN {$members_table} gm
                    ON gm.group_id = m.group_id
                   AND gm.user_id = %d
                   AND gm.is_confirmed = 1
                   AND gm.is_banned = 0
                 LEFT JOIN {$participants_table} p
                    ON p.meeting_id = m.id
                   AND p.group_id = m.group_id
                   AND p.user_id = %d
                   AND p.status IN ('invited', 'accepted', 'active')
                 WHERE (
                    gm.user_id IS NOT NULL
                    OR p.user_id IS NOT NULL
                    OR %d = 1
                 )
                   AND (
                    (m.status = 'polling' AND m.start_at IS NULL)
                    OR (m.status = 'scheduled' AND m.start_at >= %s)
                 )
                 ORDER BY m.start_at ASC, m.id ASC",
                $user_id,
                $user_id,
                $is_super_admin,
                $now
            ) );

            foreach ( (array) $rows as $row ) {
                $meeting_id = (int) $row->meeting_id;
                $group_id = (int) $row->group_id;
                if ( $meeting_id <= 0 || $group_id <= 0 ) continue;

                // Reuse the exact direct-meeting policy primitives rather
                // than treating a group membership or an invitation as a
                // general-purpose permission outside the existing route.
                if ( ! array_key_exists( $group_id, $group_access ) ) {
                    $group_access[ $group_id ] = (bool) $meetings->can_view_group_meetings( $group_id, $user_id );
                    $group_manage[ $group_id ] = (bool) $meetings->can_manage_group_meetings( $group_id, $user_id );
                }
                $direct_access = function_exists( 'iarf_meetings_user_is_participant' )
                    && iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id );
                if ( ! $group_access[ $group_id ] && ! $direct_access ) continue;

                if ( ! isset( $group_projection[ $group_id ] ) ) {
                    $avatar_url = class_exists( 'IARF_Group_Avatar_Derivative_Service' )
                        ? IARF_Group_Avatar_Derivative_Service::get_group_avatar_url( $group_id, 'full' )
                        : bp_core_fetch_avatar([
                            'item_id' => $group_id,
                            'object' => 'group',
                            'type' => 'full',
                            'html' => false,
                        ]);
                    $group_projection[ $group_id ] = [
                        'id' => $group_id,
                        'name' => stripslashes( (string) $row->group_name ),
                        'slug' => (string) $row->group_slug,
                        'avatar_url' => is_string( $avatar_url ) && '' !== $avatar_url ? $avatar_url : null,
                    ];
                }

                $start_at = ! empty( $row->start_at ) ? gmdate( 'c', strtotime( (string) $row->start_at ) ) : null;
                $items[] = [
                    'key' => 'group:' . $meeting_id,
                    'meeting_id' => $meeting_id,
                    'kind' => 'group',
                    'title' => sanitize_text_field( (string) $row->title ),
                    'status' => 'polling' === (string) $row->status ? 'polling' : 'scheduled',
                    'start_at' => $start_at,
                    'timezone' => (string) ( $row->timezone ?: 'UTC' ),
                    'duration_minutes' => max( 1, (int) $row->duration_minutes ),
                    'access' => $group_access[ $group_id ] ? 'group_member' : 'meeting_guest',
                    'can_manage' => (bool) $group_manage[ $group_id ],
                    'group' => $group_projection[ $group_id ],
                    'scheduling_poll_id' => (int) $row->scheduling_poll_id > 0 ? (int) $row->scheduling_poll_id : null,
                    '_sort_updated_at' => (string) ( $row->updated_at ?? '' ),
                ];
            }
        }

        // Private meetings have an independent storage and access model. A
        // missing optional schema should not make the group projection fail;
        // once available, this query stays actor-scoped and returns only the
        // owner or an active exact invitee's future scheduled rows.
        if (
            class_exists( 'IARF_Personal_Meetings_Migration' )
            && IARF_Personal_Meetings_Migration::schema_ready()
        ) {
            $tables = IARF_Personal_Meetings_Migration::tables();
            $private_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT
                    m.id AS meeting_id,
                    m.title,
                    m.start_at,
                    m.timezone,
                    m.duration_minutes,
                    m.updated_at,
                    CASE WHEN m.owner_user_id = %d THEN 'private_owner' ELSE 'private_guest' END AS access
                 FROM {$tables['meetings']} m
                 WHERE m.status = 'scheduled'
                   AND m.start_at >= %s
                   AND (
                    m.owner_user_id = %d
                    OR EXISTS (
                        SELECT 1
                        FROM {$tables['participants']} p
                        WHERE p.meeting_id = m.id
                          AND p.user_id = %d
                          AND p.status IN ('invited', 'accepted', 'active')
                    )
                 )
                 ORDER BY m.start_at ASC, m.id ASC",
                $user_id,
                $now,
                $user_id,
                $user_id
            ) );

            foreach ( (array) $private_rows as $row ) {
                $meeting_id = (int) $row->meeting_id;
                if ( $meeting_id <= 0 ) continue;
                $items[] = [
                    'key' => 'personal:' . $meeting_id,
                    'meeting_id' => $meeting_id,
                    'kind' => 'personal',
                    'title' => sanitize_text_field( (string) $row->title ),
                    'status' => 'scheduled',
                    'start_at' => gmdate( 'c', strtotime( (string) $row->start_at ) ),
                    'timezone' => (string) ( $row->timezone ?: 'UTC' ),
                    'duration_minutes' => max( 1, (int) $row->duration_minutes ),
                    'access' => 'private_owner' === (string) $row->access ? 'private_owner' : 'private_guest',
                    'can_manage' => 'private_owner' === (string) $row->access,
                    'group' => null,
                    'scheduling_poll_id' => null,
                    '_sort_updated_at' => (string) ( $row->updated_at ?? '' ),
                ];
            }
        }

        // DISTINCT protects the SQL result from join multiplication. Keep a
        // second application-level guard so future storage changes cannot
        // duplicate an actor's namespaced meeting key in this projection.
        $deduplicated = [];
        foreach ( $items as $item ) {
            $key = (string) $item['kind'] . ':' . (int) $item['meeting_id'];
            if ( ! isset( $deduplicated[ $key ] ) ) $deduplicated[ $key ] = $item;
        }
        $items = array_values( $deduplicated );

        usort( $items, static function( array $left, array $right ): int {
            $left_polling = 'polling' === (string) $left['status'];
            $right_polling = 'polling' === (string) $right['status'];
            if ( $left_polling !== $right_polling ) return $left_polling ? -1 : 1;

            if ( $left_polling ) {
                $updated = strcmp( (string) ( $right['_sort_updated_at'] ?? '' ), (string) ( $left['_sort_updated_at'] ?? '' ) );
                if ( 0 !== $updated ) return $updated;
            } else {
                $start = strcmp( (string) ( $left['start_at'] ?? '' ), (string) ( $right['start_at'] ?? '' ) );
                if ( 0 !== $start ) return $start;
            }

            return strcmp( (string) $left['key'], (string) $right['key'] );
        } );

        foreach ( $items as &$item ) unset( $item['_sort_updated_at'] );
        unset( $item );

        $total = count( $items );
        $offset = ( $page - 1 ) * $per_page;
        return rest_ensure_response([
            'items' => array_slice( $items, $offset, $per_page ),
            'meta' => [
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'has_more' => $offset + $per_page < $total,
            ],
        ]);
    }

    public function get_notification_prefs($request) {
        $user_id = get_current_user_id();
        $prefs = function_exists( 'iarf_notification_get_preferences' )
            ? iarf_notification_get_preferences( $user_id )
            : get_user_meta( $user_id, 'iarf_notification_prefs', true );

        if ( function_exists( 'iarf_notification_preferences_for_api' ) ) {
            $prefs = iarf_notification_preferences_for_api( $prefs );
        }

        if ( empty( $prefs['groups'] ) ) $prefs['groups'] = (object) [];
        if ( empty( $prefs['courses'] ) ) $prefs['courses'] = (object) [];
        if ( class_exists( 'IARF_Email_Member_Subscription_Service' ) && function_exists( 'iarf_notification_normalize_preferences' ) ) {
            $prefs['email_subscriptions'] = ( new IARF_Email_Member_Subscription_Service() )->get( $user_id, $prefs );
        }
        return rest_ensure_response( $prefs );
    }

    public function update_notification_prefs($request) {
        $user_id = get_current_user_id();
        $params = $request->get_json_params();

        $current = function_exists( 'iarf_notification_get_preferences' )
            ? iarf_notification_get_preferences( $user_id, false )
            : ( get_user_meta( $user_id, 'iarf_notification_prefs', true ) ?: [] );

        $shows_online_before = ! empty( $current['privacy']['show_online'] );
        $receipts_before = ! empty( $current['privacy']['read_receipts'] );
        if ( function_exists( 'iarf_notification_apply_preferences_update' ) ) {
            $current = iarf_notification_apply_preferences_update( $current, $params );
        }

        if (
            isset( $params['email_subscriptions'] )
            && is_array( $params['email_subscriptions'] )
            && class_exists( 'IARF_Email_Member_Subscription_Service' )
        ) {
            $subscription_update = ( new IARF_Email_Member_Subscription_Service() )->apply(
                $user_id,
                $current,
                $params['email_subscriptions']
            );
            if ( is_wp_error( $subscription_update ) ) return $subscription_update;
            if ( is_array( $subscription_update ) ) $current = $subscription_update;
        }

        if ( class_exists( 'IARF_Email_Member_Subscription_Service' ) ) {
            $poll_lift = ( new IARF_Email_Member_Subscription_Service() )->lift_for_preferences( $user_id, is_array( $params ) ? $params : [] );
            if ( is_wp_error( $poll_lift ) ) return $poll_lift;
        }

        update_user_meta( $user_id, 'iarf_notification_prefs', $current );
        $shows_online_now = ! empty( $current['privacy']['show_online'] );
        $receipts_now = ! empty( $current['privacy']['read_receipts'] );
        if (
            ( $shows_online_now !== $shows_online_before || $receipts_now !== $receipts_before )
            && function_exists( 'iarf_publish_socket_event' )
        ) {
            // The relay applies both switches at once: the online list and the read receipts it passes on.
            iarf_publish_socket_event( 'presence_visibility_changed', [
                'user_id'        => (int) $user_id,
                'shows_online'   => $shows_online_now,
                'sends_receipts' => $receipts_now,
            ] );
        }
        $api_preferences = function_exists( 'iarf_notification_preferences_for_api' )
            ? iarf_notification_preferences_for_api( $current )
            : $current;
        if ( class_exists( 'IARF_Email_Member_Subscription_Service' ) && function_exists( 'iarf_notification_normalize_preferences' ) ) {
            $api_preferences['email_subscriptions'] = ( new IARF_Email_Member_Subscription_Service() )->get( $user_id, $current );
        }
        $response = [
            'success' => true,
            'preferences' => $api_preferences,
        ];
        if ( isset( $api_preferences['email_subscriptions'] ) ) {
            // Keep the legacy POST envelope while making the new resource
            // discoverable without requiring clients to unwrap it.
            $response['email_subscriptions'] = $api_preferences['email_subscriptions'];
        }
        return rest_ensure_response( $response );
    }

    public function get_user_bookmarks($request) {
        $user_id = get_current_user_id();
        $bookmarks = get_user_meta($user_id, 'iarf_bookmarks', true);
        return rest_ensure_response(is_array($bookmarks) ? $bookmarks : []);
    }

    public function add_user_bookmark($request) {
        $user_id = get_current_user_id();
        $params = $request->get_json_params();
        
        $title = sanitize_text_field($params['title']);
        $url = esc_url_raw($params['url']);
        
        if (empty($title) || empty($url)) {
            return new WP_Error('invalid_data', __('Title and URL required', 'iarf-network'), ['status' => 400]);
        }

        $bookmarks = get_user_meta($user_id, 'iarf_bookmarks', true);
        if (!is_array($bookmarks)) $bookmarks = [];

        $id = uniqid();
        $new_bookmark = [
            'id' => $id,
            'title' => $title,
            'url' => $url,
            'created' => time()
        ];

        array_unshift($bookmarks, $new_bookmark);
        update_user_meta($user_id, 'iarf_bookmarks', $bookmarks);

        return rest_ensure_response($new_bookmark);
    }

    public function delete_user_bookmark($request) {
        $user_id = get_current_user_id();
        $id = $request['id'];

        $bookmarks = get_user_meta($user_id, 'iarf_bookmarks', true);
        if (!is_array($bookmarks)) return ['success' => false];

        $filtered = array_values(array_filter($bookmarks, function($b) use ($id) {
            return isset($b['id']) && (string) $b['id'] !== (string) $id;
        }));

        update_user_meta($user_id, 'iarf_bookmarks', $filtered);
        return ['success' => true];
    }

    public function update_user_bookmark($request) {
        $user_id = get_current_user_id();
        $id = (string) $request['id'];
        $params = $request->get_json_params();
        $params = is_array($params) ? $params : [];

        if (!array_key_exists('title', $params) && !array_key_exists('position', $params)) {
            return new WP_Error('invalid_data', __('A title or position is required.', 'iarf-network'), ['status' => 400]);
        }

        $bookmarks = get_user_meta($user_id, 'iarf_bookmarks', true);
        if (!is_array($bookmarks)) $bookmarks = [];

        $bookmark_index = null;
        foreach ($bookmarks as $index => $bookmark) {
            if (isset($bookmark['id']) && (string) $bookmark['id'] === $id) {
                $bookmark_index = $index;
                break;
            }
        }

        if (null === $bookmark_index) {
            return new WP_Error('bookmark_not_found', __('Bookmark not found.', 'iarf-network'), ['status' => 404]);
        }

        if (array_key_exists('title', $params)) {
            $title = sanitize_text_field((string) $params['title']);
            if ('' === $title) {
                return new WP_Error('invalid_title', __('Bookmark title is required.', 'iarf-network'), ['status' => 400]);
            }
            $bookmarks[$bookmark_index]['title'] = function_exists('mb_substr')
                ? mb_substr($title, 0, 160)
                : substr($title, 0, 160);
        }

        if (array_key_exists('position', $params) && count($bookmarks) > 1) {
            $position = max(0, min((int) $params['position'], count($bookmarks) - 1));
            if ($position !== $bookmark_index) {
                $moved = array_splice($bookmarks, $bookmark_index, 1);
                array_splice($bookmarks, $position, 0, $moved);
            }
        }

        $bookmarks = array_values($bookmarks);
        update_user_meta($user_id, 'iarf_bookmarks', $bookmarks);
        return rest_ensure_response($bookmarks);
    }

    public function register_user($request) {
        return ( new IARF_Registration_Controller( function() {
            return $this->profile_manager ?? new IARF_Profile_Manager_Module();
        } ) )->register_user( $request );
    }

    public function friend_add($request) {
        $friend_id = (int) $request->get_param('friend_id');
        $user_id = get_current_user_id();

        if ( ! $friend_id ) return new WP_Error('missing_id', __('Friend ID required', 'iarf-network'), ['status' => 400]);
        if ( $friend_id === $user_id ) return new WP_Error('self_friend', __('You cannot add yourself as a friend.', 'iarf-network'), ['status' => 400]);
        // An unapproved account gets the same answer as one that does not exist.
        if ( ! get_userdata( $friend_id ) || ! iarf_user_is_approved( $friend_id ) ) return new WP_Error('not_found', __('Member not found', 'iarf-network'), ['status' => 404]);

        if ( friends_add_friend( $user_id, $friend_id ) ) {
            return ['success' => true];
        }
        return new WP_Error('failed', __('Could not add friend', 'iarf-network'), ['status' => 500]);
    }

    public function friend_accept($request) {
        $friend_id = $request->get_param('friend_id');
        $user_id = get_current_user_id();

        if ( ! $friend_id ) return new WP_Error('missing_id', __('Friend ID required', 'iarf-network'), ['status' => 400]);

        $friendship_id = friends_get_friendship_id( $user_id, $friend_id );
        if ( ! $friendship_id ) return new WP_Error('not_found', __('This friend request has been withdrawn.', 'iarf-network'), ['status' => 404]);
        // Accepted a moment ago, in another window for example.
        if ( friends_check_friendship( $user_id, $friend_id ) ) return ['success' => true];

        if ( friends_accept_friendship( $friendship_id ) ) {
            return ['success' => true];
        }
        return new WP_Error('failed', __('The friend request could not be accepted.', 'iarf-network'), ['status' => 500]);
    }

    public function friend_remove($request) {
        $friend_id = $request->get_param('friend_id');
        $user_id = get_current_user_id();

        if ( ! $friend_id ) return new WP_Error('missing_id', __('Friend ID required', 'iarf-network'), ['status' => 400]);

        // Declining or taking back a request must not end a friendship that has begun in the meantime.
        $request_only = (bool) $request->get_param( 'request_only' );
        if ( friends_check_friendship( $user_id, $friend_id ) ) {
            if ( $request_only ) return new WP_Error( 'already_friends', __( 'You are friends already.', 'iarf-network' ), [ 'status' => 409 ] );
            if ( friends_remove_friend( $user_id, $friend_id ) ) {
                return ['success' => true];
            }
        } else {
            $friendship_id = friends_get_friendship_id( $user_id, $friend_id );
            if ( $friendship_id ) {
                $friendship = new BP_Friends_Friendship( $friendship_id );
                if ( $friendship->initiator_user_id == $user_id ) {
                    if ( friends_withdraw_friendship( $user_id, $friend_id ) ) return ['success' => true];
                } else {
                    if ( friends_reject_friendship( $friendship_id ) ) return ['success' => true];
                }
            } elseif ( $request_only ) {
                return ['success' => true];
            }
        }

        return new WP_Error('failed', __('Could not remove friendship', 'iarf-network'), ['status' => 500]);
    }

    public function admin_get_users( $request ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'forbidden', __('Administrator access is required.', 'iarf-network'), [ 'status' => 403 ] );
        }

        $page_value = $request->get_param( 'page' );
        $page = max( 1, null === $page_value ? 1 : (int) $page_value );
        $per_page_value = $request->get_param( 'per_page' );
        $per_page = min( 100, max( 1, null === $per_page_value ? 20 : (int) $per_page_value ) );
        $status = (string) $request->get_param( 'status' );
        $status = '' === $status ? 'all' : $status;
        if ( ! in_array( $status, [ 'all', 'pending', 'address_overdue', 'suspended' ], true ) ) {
            return new WP_Error( 'invalid_status', __('User status must be all, pending, address_overdue or suspended.', 'iarf-network'), [ 'status' => 400 ] );
        }

        $search = trim( (string) $request->get_param( 'search' ) );
        if ( function_exists( 'sanitize_text_field' ) ) {
            $search = trim( sanitize_text_field( $search ) );
        }
        if ( function_exists( 'mb_substr' ) ) {
            $search = mb_substr( $search, 0, 100 );
        } elseif ( preg_match_all( '/./us', $search, $search_characters ) ) {
            $search = implode( '', array_slice( $search_characters[0], 0, 100 ) );
        } else {
            $search = substr( $search, 0, 100 );
        }

        $query_args = [
            'number'      => $per_page,
            'offset'      => ( $page - 1 ) > intdiv( PHP_INT_MAX, $per_page )
                ? PHP_INT_MAX
                : ( $page - 1 ) * $per_page,
            'count_total' => true,
            'orderby'     => [ 'user_registered' => 'DESC', 'ID' => 'DESC' ],
            'order'       => 'DESC',
        ];
        if ( in_array( $status, [ 'pending', 'suspended' ], true ) ) {
            $query_args['meta_key'] = 'iarf_approval_status';
            $query_args['meta_value'] = $status;
        }
        if ( 'address_overdue' === $status ) {
            // Accounts whose address is still unconfirmed fourteen days after sign-up. Nothing is changed for them.
            $query_args['meta_key'] = IARF_Address_Confirmation::STATE_META;
            $query_args['meta_value'] = 'unconfirmed';
            $query_args['date_query'] = [ [ 'column' => 'user_registered', 'before' => IARF_Address_Confirmation::OVERDUE_DAYS . ' days ago' ] ];
        }
        if ( '' !== $search ) {
            $query_args['search'] = '*' . $search . '*';
            $query_args['search_columns'] = [ 'display_name', 'user_login', 'user_email' ];
        }

        $user_query = new WP_User_Query( $query_args );
        $total = max( 0, (int) $user_query->get_total() );
        $users = [];
        foreach ( (array) $user_query->get_results() as $user ) {
            $user_id = (int) ( $user->ID ?? 0 );
            if ( $user_id <= 0 ) continue;

            $approval_status = function_exists( 'iarf_user_approval_status' )
                ? iarf_user_approval_status( $user_id )
                : (string) get_user_meta( $user_id, 'iarf_approval_status', true );
            if ( '' === $approval_status ) $approval_status = 'approved';

            $users[] = [
                'id'              => $user_id,
                'name'            => (string) $user->display_name,
                'email'           => (string) $user->user_email,
                'registered'      => (string) $user->user_registered,
                'slug'            => (string) $user->user_nicename,
                'login'           => (string) $user->user_login,
                'avatar'          => get_avatar_url( $user_id ),
                'approval_status' => $approval_status,
                'address_state'   => IARF_Address_Confirmation::state( $user_id ),
                'approval_email_status' => function_exists( 'iarf_account_email_status' )
                    ? iarf_account_email_status( 'account_approved', $user_id, $user_id )
                    : '',
                'registration_incomplete' => get_user_meta( $user_id, 'iarf_registration_incomplete', true ) === '1',
                'extended'        => function_exists( 'iarf_get_extended_member_data' )
                    ? iarf_get_extended_member_data( $user_id, get_current_user_id() )
                    : [],
            ];
        }

        return rest_ensure_response( [
            'users'       => $users,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $per_page,
            'total_pages' => (int) ceil( $total / $per_page ),
        ] );
    }

    public function admin_get_user( $request ) {
        return $this->profile_reader()->admin_get_user( $request, [ $this, 'get_full_profile' ] );
    }

    public function admin_approve_user($request) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'rest_forbidden', __('Administrator access is required.', 'iarf-network'), [ 'status' => 403 ] );
        }
        $user_id = (int) $request['id'];
        if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
            return new WP_Error( 'member_not_found', __('This member is unavailable.', 'iarf-network'), [ 'status' => 404 ] );
        }

        return IARF_Sign_Up_Review_Service::approve( $user_id, get_current_user_id() );
    }

    public function admin_suspend_user( $request ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'rest_forbidden', __('Administrator access is required.', 'iarf-network'), [ 'status' => 403 ] );
        }

        // The schema's defaults are written out here too: a missing notify must mail, not silently skip the mail.
        $notify = $request['notify'];
        $hide_posts = $request['hide_posts'];
        return IARF_Account_Suspension::suspend(
            (int) $request['id'],
            get_current_user_id(),
            (string) $request['reason'],
            null !== $hide_posts && (bool) $hide_posts,
            null === $notify || (bool) $notify
        );
    }

    public function admin_restore_user( $request ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'rest_forbidden', __('Administrator access is required.', 'iarf-network'), [ 'status' => 403 ] );
        }

        return IARF_Account_Suspension::restore( (int) $request['id'], get_current_user_id() );
    }

    private function admin_deletion_target( $request ) {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'delete_users' ) ) {
            return new WP_Error( 'rest_forbidden', __('Administrator access is required.', 'iarf-network'), [ 'status' => 403 ] );
        }

        $user_id = (int) $request['id'];
        $user = $user_id > 0 ? get_userdata( $user_id ) : false;
        if ( ! $user ) {
            return new WP_Error( 'member_not_found', __('This member is unavailable.', 'iarf-network'), [ 'status' => 404 ] );
        }

        if ( $user_id === (int) get_current_user_id() || ! function_exists( 'user_can' ) || user_can( $user, 'manage_options' ) ) {
            return new WP_Error( 'user_delete_forbidden', __('This account cannot be deleted.', 'iarf-network'), [ 'status' => 403 ] );
        }

        return [ 'id' => $user_id, 'user' => $user ];
    }

    public function admin_reject_user($request) {
        $target = $this->admin_deletion_target( $request );
        if ( is_wp_error( $target ) ) return $target;

        return IARF_Sign_Up_Review_Service::reject( (int) $target['id'], get_current_user_id() );
    }

    public function admin_delete_user($request) {
        $target = $this->admin_deletion_target( $request );
        if ( is_wp_error( $target ) ) return $target;

        $user_id = (int) $target['id'];
        if ( ! IARF_Media_Privacy::retain_referenced_media_for_deletion( $user_id ) ) {
            return new WP_Error( 'delete_failed', __('Could not delete user', 'iarf-network'), [ 'status' => 500 ] );
        }
        if ( ! function_exists( 'wp_delete_user' ) ) require_once ABSPATH . 'wp-admin/includes/user.php';
        try {
            $deleted = wp_delete_user( $user_id );
        } catch ( RuntimeException $error ) {
            return new WP_Error( 'delete_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        if ( $deleted ) {
            return [ 'success' => true ];
        }

        return new WP_Error( 'delete_failed', __('Could not delete user', 'iarf-network'), [ 'status' => 500 ] );
    }

}
