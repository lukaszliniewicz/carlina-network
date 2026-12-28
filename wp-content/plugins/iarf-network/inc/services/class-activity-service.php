<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/activity/class-activity-response-fields.php';
require_once __DIR__ . '/../activity-share-core.php';
require_once __DIR__ . '/../class-course-tags.php';
require_once __DIR__ . '/../plain-text.php';
require_once __DIR__ . '/class-activity-topic-repository.php';
require_once __DIR__ . '/activity/class-activity-move-store.php';
require_once __DIR__ . '/activity/class-activity-mutation-coordinator.php';
require_once __DIR__ . '/activity/traits/trait-activity-topic-endpoints.php';
require_once __DIR__ . '/activity/traits/trait-activity-write-operations.php';
require_once __DIR__ . '/activity/traits/trait-activity-moderation-subscriptions.php';
require_once __DIR__ . '/activity/traits/trait-activity-content-tools.php';

class IARF_Activity_Service {
    use IARF_Activity_Topic_Endpoints_Trait;
    use IARF_Activity_Write_Operations_Trait;
    use IARF_Activity_Moderation_Subscriptions_Trait;
    use IARF_Activity_Content_Tools_Trait;

    private const ACTIVITY_TAGS_CACHE_KEY = 'iarf_activity_tags_public_v2';
    private const ACTIVITY_TAGS_CACHE_TTL = 12 * 60 * 60;

    private array $activity_attachment_cache = [];
    private array $activity_meta_cache = [];
    private array $avatar_cache = [];
    private array $group_cache = [];
    private array $group_meta_cache = [];
    private array $user_cache = [];
    private array $user_favorites_cache = [];
    private ?IARF_Activity_Topic_Repository $topic_repository = null;

    private function mutation_coordinator(): IARF_Activity_Mutation_Coordinator {
        global $wpdb;
        $bp = buddypress();
        return new IARF_Activity_Mutation_Coordinator( $wpdb, $bp->activity->table_name, $bp->activity->table_name_meta );
    }

    public function check_update_activity_permissions( $request ) {
        if ( ! is_user_logged_in() ) return false;
        $activity = new BP_Activity_Activity( (int) $request['id'] );
        if ( empty( $activity->id ) ) return false;
        if ( (int) $activity->user_id === get_current_user_id() || current_user_can( 'manage_options' ) ) return true;
        if ( 'activity_comment' === $activity->type ) $activity = new BP_Activity_Activity( (int) $activity->item_id );
        return ! empty( $activity->id ) && 'groups' === $activity->component && groups_is_user_admin( get_current_user_id(), (int) $activity->item_id );
    }

    private function topic_repository(): IARF_Activity_Topic_Repository {
        if ( null === $this->topic_repository ) {
            $this->topic_repository = new IARF_Activity_Topic_Repository();
        }
        return $this->topic_repository;
    }

    private function user( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return false;

        if ( ! array_key_exists( $user_id, $this->user_cache ) ) {
            $this->user_cache[ $user_id ] = get_userdata( $user_id );
        }

        return $this->user_cache[ $user_id ];
    }

    private function user_avatar_url( $user_id, $size = 48 ) {
        $user_id = (int) $user_id;
        $size = (int) $size;
        if ( $user_id <= 0 ) return '';

        $cache_key = $user_id . ':' . $size;
        if ( ! array_key_exists( $cache_key, $this->avatar_cache ) ) {
            $this->avatar_cache[ $cache_key ] = get_avatar_url( $user_id, [ 'size' => $size ] );
        }

        return $this->avatar_cache[ $cache_key ];
    }

    private function bp_avatar_url( $item_id, $type = 'thumb', $object = 'user' ) {
        $item_id = (int) $item_id;
        if ( $item_id <= 0 ) return '';

        $cache_key = $object . ':' . $type . ':' . $item_id;
        if ( ! array_key_exists( $cache_key, $this->avatar_cache ) ) {
            if ( $object === 'group' && class_exists( 'IARF_Group_Avatar_Derivative_Service' ) ) {
                $this->avatar_cache[ $cache_key ] = IARF_Group_Avatar_Derivative_Service::get_group_avatar_url( $item_id, $type );
            } else {
                $args = [ 'item_id' => $item_id, 'type' => $type, 'html' => false ];
                if ( $object !== 'user' ) {
                    $args['object'] = $object;
                }
                $this->avatar_cache[ $cache_key ] = bp_core_fetch_avatar( $args );
            }
        }

        return $this->avatar_cache[ $cache_key ];
    }

    private function prime_user_avatars( $user_ids, $profiles = [ 'thumb' ] ) {
        $user_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $user_ids ) ) ) );
        if ( ! $user_ids ) return;
        if ( function_exists( 'cache_users' ) ) cache_users( $user_ids );
        if ( class_exists( 'IARF_User_Avatar_Media_Service' ) ) {
            IARF_User_Avatar_Media_Service::prime_user_avatars( $user_ids, $profiles );
        }
    }

    private function activity_tree_user_ids( $activity ) {
        $ids = [];
        if ( ! empty( $activity->user_id ) ) $ids[] = (int) $activity->user_id;
        foreach ( (array) ( $activity->children ?? [] ) as $child ) {
            $ids = array_merge( $ids, $this->activity_tree_user_ids( $child ) );
        }
        return $ids;
    }

    private function group( $group_id ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) return false;

        if ( ! array_key_exists( $group_id, $this->group_cache ) ) {
            $this->group_cache[ $group_id ] = groups_get_group( [ 'group_id' => $group_id ] );
        }

        return $this->group_cache[ $group_id ];
    }

    private function group_meta( $group_id, $key, $single = true ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 || $key === '' ) return $single ? '' : [];

        $cache_key = $group_id . ':' . $key . ':' . ( $single ? '1' : '0' );
        if ( ! array_key_exists( $cache_key, $this->group_meta_cache ) ) {
            $this->group_meta_cache[ $cache_key ] = groups_get_groupmeta( $group_id, $key, $single );
        }

        return $this->group_meta_cache[ $cache_key ];
    }

    private function activity_meta( $activity_id, $key, $single = true ) {
        $activity_id = (int) $activity_id;
        if ( $activity_id <= 0 || $key === '' ) return $single ? '' : [];

        $cache_key = $activity_id . ':' . $key . ':' . ( $single ? '1' : '0' );
        if ( ! array_key_exists( $cache_key, $this->activity_meta_cache ) ) {
            $this->activity_meta_cache[ $cache_key ] = bp_activity_get_meta( $activity_id, $key, $single );
        }

        return $this->activity_meta_cache[ $cache_key ];
    }

    private function current_user_favorites( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return [];

        if ( ! array_key_exists( $user_id, $this->user_favorites_cache ) ) {
            $this->user_favorites_cache[ $user_id ] = array_map( 'intval', (array) bp_activity_get_user_favorites( $user_id ) );
        }

        return $this->user_favorites_cache[ $user_id ];
    }

    private function activity_attachments( $activity_id ) {
        $activity_id = (int) $activity_id;
        if ( $activity_id <= 0 || ! function_exists( 'iarf_get_activity_attachments' ) ) return [];

        if ( ! array_key_exists( $activity_id, $this->activity_attachment_cache ) ) {
            $this->activity_attachment_cache[ $activity_id ] = iarf_get_activity_attachments( $activity_id );
        }

        return $this->activity_attachment_cache[ $activity_id ];
    }

    public function invalidate_activity_tags_cache() {
        delete_transient( self::ACTIVITY_TAGS_CACHE_KEY );
    }

    public function save_activity_tags_meta( $activity_id, $tags, $delete_when_empty = false ) {
        $activity_id = (int) $activity_id;
        if ( $activity_id <= 0 ) return false;

        $tags = IARF_Course_Tags::tags_for_activity( $activity_id, $tags );

        if ( ! empty( $tags ) ) {
            $tags_str = is_array( $tags ) ? implode( ',', $tags ) : $tags;
            bp_activity_update_meta( $activity_id, 'iarf_activity_tags', sanitize_text_field( $tags_str ) );
            $this->invalidate_activity_tags_cache();
            return true;
        }

        if ( $delete_when_empty ) {
            bp_activity_delete_meta( $activity_id, 'iarf_activity_tags' );
            $this->invalidate_activity_tags_cache();
            return true;
        }

        return false;
    }

    private function normalize_activity_tag_values( $tag_values ) {
        $all_tags = [];

        foreach ( (array) $tag_values as $tag_str ) {
            $split = explode( ',', (string) $tag_str );
            foreach ( $split as $tag ) {
                $tag = trim( $tag );
                if ( $tag !== '' ) {
                    $all_tags[] = $tag;
                }
            }
        }

        $all_tags = array_values( array_unique( $all_tags ) );
        sort( $all_tags );

        return $all_tags;
    }

    /**
     * Excerpts and latest lines as the reader may see them; with owners hidden from the reader
     * ($hidden_owner_ids), index rows also take visible stats (repository `visible_index_rows()`).
     */
    private function hydrate_topic_row_summaries( $rows, $hide_sitewide = false, array $hidden_owner_ids = [], $from_index = true ) {
        if ( empty( $rows ) || ! is_array( $rows ) ) return is_array( $rows ) ? $rows : [];

        $repository = $this->topic_repository();
        $scopes = $repository->scopes_for_rows( $rows );
        if ( empty( $scopes ) ) return $rows;

        $roots = $repository->root_rows( $scopes, $hide_sitewide, $hidden_owner_ids );
        $latest_rows = $repository->latest_rows( $scopes, $hide_sitewide, $hidden_owner_ids );
        if ( $from_index && $hidden_owner_ids ) $rows = $repository->visible_index_rows( $rows, $scopes, $roots, $hide_sitewide, $hidden_owner_ids );
        $this->prime_user_avatars( wp_list_pluck( $latest_rows, 'user_id' ), [ 'thumb' ] );

        foreach ( $rows as $row ) {
            $title = isset( $row->title ) ? (string) $row->title : '';
            if ( $title === '' ) continue;

            $group_id = isset( $row->group_id ) ? (int) $row->group_id : 0;
            $key = $repository->row_key( $title, $group_id );

            if ( isset( $roots[ $key ] ) ) {
                $row->root_excerpt = iarf_plain_text_excerpt( stripslashes( $roots[ $key ]->content ), 45 );
                if ( empty( $row->root_excerpt ) ) {
                    $row->root_excerpt = __( 'Media attachment', 'iarf-network' );
                }
            }

            if ( isset( $latest_rows[ $key ] ) ) {
                $latest = $latest_rows[ $key ];
                $row->latest_content = iarf_plain_text_excerpt( stripslashes( $latest->content ), 12 );
                $latest_user = $this->user( $latest->user_id );
                $row->latest_user_name = $latest_user ? $latest_user->display_name : bp_core_get_user_displayname( $latest->user_id );
                $row->latest_avatar = $this->bp_avatar_url( $latest->user_id, 'thumb' );
                $row->latest_date = gmdate( 'c', strtotime( $latest->activity_date ) );
                $row->is_reply = ( $latest->type === 'activity_comment' );

                if ( empty( $row->latest_content ) || $row->latest_content === '...' ) {
                    $atts = $this->activity_attachments( $latest->id );
                    if ( ! empty( $atts ) && is_array( $atts ) ) {
                        if ( strpos( $atts[0]['type'], 'video' ) !== false ) $row->latest_content = __( 'Shared a video', 'iarf-network' );
                        elseif ( ( $atts[0]['media_kind'] ?? '' ) === 'diagram' || ( $atts[0]['type'] ?? '' ) === 'image/svg+xml' ) $row->latest_content = __( 'Shared a diagram', 'iarf-network' );
                        elseif ( strpos( $atts[0]['type'], 'image' ) !== false ) $row->latest_content = __( 'Shared a photo', 'iarf-network' );
                        else $row->latest_content = __( 'Shared an attachment', 'iarf-network' );
                    }
                }

                $row->excerpt = $row->latest_content;
            }
        }

        return $rows;
    }

    private function normalized_activity_request( $request ) {
        $params = null;
        if ( is_object( $request ) && method_exists( $request, 'get_json_params' ) ) {
            $params = $request->get_json_params();
        }
        if ( ! is_array( $params ) && is_object( $request ) && method_exists( $request, 'get_body_params' ) ) {
            $params = $request->get_body_params();
        }
        if ( ! is_array( $params ) && is_object( $request ) && method_exists( $request, 'get_params' ) ) {
            $params = $request->get_params();
        }
        if ( is_array( $request ) ) {
            $params = $request;
        }

        return IARF_Activity_Write_Contract::normalize( $params );
    }

    private function activity_notification_context( array $params ) {
        $type = (string) ( $params['type'] ?? 'activity_update' );
        $group_id = 0;
        $topic_title = (string) ( $params['title'] ?? '' );
        $root_activity = null;
        $group = null;

        if ( 'activity_comment' === $type ) {
            $root_activity = new BP_Activity_Activity( (int) ( $params['primary_item_id'] ?? 0 ) );
            if ( empty( $root_activity->id ) ) {
                return new WP_Error( 'missing_root', 'The reply root activity does not exist.', [ 'status' => 404, 'path' => '/primary_item_id' ] );
            }
            if ( 'activity_comment' === (string) $root_activity->type ) {
                return new WP_Error(
                    'primary_item_id_not_root',
                    'primary_item_id must identify the root activity, not another reply. Use secondary_item_id for the immediate parent reply.',
                    [
                        'status'            => 409,
                        'path'              => '/primary_item_id',
                        'resolved_root_id'  => (int) $root_activity->item_id,
                    ]
                );
            }
            $parent_id = (int) ( $params['secondary_item_id'] ?? 0 );
            if ( $parent_id > 0 && $parent_id !== (int) $root_activity->id ) {
                $parent_activity = new BP_Activity_Activity( $parent_id );
                if (
                    empty( $parent_activity->id )
                    || 'activity_comment' !== (string) $parent_activity->type
                    || (int) $parent_activity->item_id !== (int) $root_activity->id
                ) {
                    return new WP_Error(
                        'invalid_reply_parent',
                        'secondary_item_id must identify a reply inside the primary_item_id root activity.',
                        [ 'status' => 409, 'path' => '/secondary_item_id' ]
                    );
                }
            }
            $asserted_component = (string) ( $params['component'] ?? '' );
            if ( $asserted_component !== '' && $asserted_component !== (string) $root_activity->component ) {
                return new WP_Error(
                    'conflicting_reply_context',
                    'The supplied legacy component does not match the resolved root activity. Omit component and let primary_item_id determine the reply destination.',
                    [
                        'status'             => 409,
                        'path'               => '/component',
                        'supplied_component' => $asserted_component,
                        'resolved_component' => (string) $root_activity->component,
                    ]
                );
            }
            $topic_title = (string) bp_activity_get_meta( (int) $root_activity->id, 'iarf_topic_title', true );
            if ( 'groups' === (string) $root_activity->component ) {
                $group_id = (int) $root_activity->item_id;
            }
        } elseif ( 'groups' === (string) ( $params['component'] ?? 'activity' ) ) {
            $group_id = (int) ( $params['group_id'] ?? $params['item_id'] ?? 0 );
        }

        if ( $group_id > 0 ) {
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            if ( ! $group || empty( $group->id ) ) {
                return new WP_Error( 'group_not_found', 'The destination group does not exist.', [ 'status' => 404, 'path' => '/group_id' ] );
            }
        }

        return [
            'root_activity' => $root_activity,
            'group'         => $group,
            'group_id'      => $group_id,
            'topic_title'   => $topic_title,
        ];
    }

    private function resolve_activity_theme( array $params, array $context ) {
        $group_id = (int) ( $context['group_id'] ?? 0 );
        $requested_slug = sanitize_key( (string) ( $params['theme'] ?? '' ) );

        if ( 'activity_comment' === (string) ( $params['type'] ?? '' ) ) {
            $root = $context['root_activity'] ?? null;
            $requested_slug = $root && ! empty( $root->id )
                ? sanitize_key( (string) bp_activity_get_meta( (int) $root->id, 'iarf_theme_slug', true ) )
                : '';
        }

        $configured = $group_id > 0
            ? groups_get_groupmeta( $group_id, 'iarf_forum_themes', true )
            : get_option( 'iarf_global_forum_themes', [] );
        if ( ! is_array( $configured ) ) $configured = [];

        if ( '' === $requested_slug || 'general' === $requested_slug ) {
            return [
                'slug'        => null,
                'label'       => 'General',
                'description' => 'Default unclassified activity feed.',
                'color'       => null,
                'scope'       => $group_id > 0 ? 'group' : 'sitewide',
            ];
        }

        foreach ( $configured as $theme ) {
            if ( ! is_array( $theme ) || sanitize_key( (string) ( $theme['slug'] ?? '' ) ) !== $requested_slug ) continue;
            return [
                'slug'        => $requested_slug,
                'label'       => sanitize_text_field( (string) ( $theme['label'] ?? $requested_slug ) ),
                'description' => sanitize_text_field( (string) ( $theme['description'] ?? '' ) ),
                'color'       => sanitize_hex_color( (string) ( $theme['color'] ?? '' ) ) ?: null,
                'scope'       => $group_id > 0 ? 'group' : 'sitewide',
            ];
        }

        $available = [];
        foreach ( $configured as $theme ) {
            if ( ! is_array( $theme ) ) continue;
            $slug = sanitize_key( (string) ( $theme['slug'] ?? '' ) );
            if ( '' === $slug ) continue;
            $available[] = [
                'slug'        => $slug,
                'label'       => sanitize_text_field( (string) ( $theme['label'] ?? $slug ) ),
                'description' => sanitize_text_field( (string) ( $theme['description'] ?? '' ) ),
            ];
        }

        return new WP_Error(
            'invalid_activity_theme',
            'The requested theme is not configured for the resolved destination. Read the destination theme list and use a returned slug or omit theme for General.',
            [ 'status' => 400, 'path' => '/theme', 'available_themes' => $available ]
        );
    }

    private function validate_activity_notification_policy( array $params, array $context, $user_id ) {
        $requested = (string) ( $params['notification_mode'] ?? 'normal' );
        $resolved = $requested;
        $group_id = (int) ( $context['group_id'] ?? 0 );
        $topic_title = (string) ( $context['topic_title'] ?? '' );

        if ( 'notify_all' === $requested ) {
            if ( 'activity_comment' === (string) ( $params['type'] ?? '' ) ) {
                return new WP_Error(
                    'notify_all_reply_not_allowed',
                    'Replies inherit notify-all behavior from their root activity. notification_mode=notify_all is valid only for a root post.',
                    [ 'status' => 400, 'path' => '/notification_mode' ]
                );
            }

            $can_force = current_user_can( 'manage_options' );
            if ( $group_id > 0 ) {
                $can_force = $can_force || groups_is_user_admin( (int) $user_id, $group_id );
            }
            if ( ! $can_force ) {
                return new WP_Error(
                    'notify_all_forbidden',
                    'notification_mode=notify_all requires group-administrator or site-administrator authority.',
                    [ 'status' => 403, 'path' => '/notification_mode' ]
                );
            }
        } elseif ( 'normal' === $requested && $group_id > 0 && $topic_title !== '' ) {
            $notify_topics = groups_get_groupmeta( $group_id, 'iarf_notify_all_topics', true );
            if ( is_array( $notify_topics ) && in_array( $topic_title, $notify_topics, true ) ) {
                $resolved = 'notify_all';
            }
        }

        $audience = (array) ( $params['notification_audience'] ?? [] );
        $audience_mode = sanitize_key( (string) ( $audience['mode'] ?? 'normal' ) );
        $audience_ids = array_filter( array_map( 'intval', (array) ( $audience['user_ids'] ?? [] ) ) );
        if ( 'notify_all' === $resolved && ( 'normal' !== $audience_mode || $audience_ids ) ) {
            return new WP_Error(
                'notification_audience_overridden',
                'This post resolves to notify_all, so a selective notification_audience would be ignored. Change the topic setting or omit the selective audience.',
                [ 'status' => 409, 'notification_mode_requested' => $requested, 'notification_mode_resolved' => $resolved ]
            );
        }

        return [
            'requested' => $requested,
            'resolved'  => $resolved,
        ];
    }

    private function apply_activity_notification_policy( $activity_id, array $policy ) {
        $activity_id = (int) $activity_id;
        $requested = (string) ( $policy['requested'] ?? 'normal' );
        bp_activity_update_meta( $activity_id, '_iarf_notification_mode_requested', $requested );

        if ( 'notify_all' === $requested ) {
            bp_activity_update_meta( $activity_id, '_iarf_notify_all', 1 );
        } else {
            bp_activity_delete_meta( $activity_id, '_iarf_notify_all' );
        }
    }

    private function activity_idempotency_replay( $user_id, array $params ) {
        $key = (string) ( $params['idempotency_key'] ?? '' );
        if ( '' === $key ) return null;

        global $wpdb;
        $bp = buddypress();
        $key_hash = IARF_Activity_Write_Contract::key_hash( (int) $user_id, $key );
        $payload_hash = IARF_Activity_Write_Contract::payload_hash( $params );
        $activity_id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT a.id
                 FROM {$bp->activity->table_name} a
                 INNER JOIN {$bp->activity->table_name_meta} m
                    ON m.activity_id = a.id
                   AND m.meta_key = %s
                   AND m.meta_value = %s
                 WHERE a.user_id = %d
                   AND a.is_spam = 0
                 ORDER BY a.id DESC
                 LIMIT 1",
                '_iarf_activity_idempotency_key_hash',
                $key_hash,
                (int) $user_id
            )
        );
        if ( $activity_id <= 0 ) return null;

        $stored_hash = (string) bp_activity_get_meta( $activity_id, '_iarf_activity_idempotency_payload_hash', true );
        if ( ! hash_equals( $stored_hash, $payload_hash ) ) {
            return new WP_Error(
                'activity_idempotency_conflict',
                'This idempotency_key was already used with different activity input.',
                [ 'status' => 409, 'id' => $activity_id ]
            );
        }

        return $this->activity_write_response( $activity_id, true );
    }

    /**
     * New writes use the request ledger.  The legacy activity-meta lookup above
     * remains read-only so pre-ledger caller keys continue to replay correctly.
     */
    private function begin_activity_idempotency( $user_id, array $params ) {
        $key = (string) ( $params['idempotency_key'] ?? '' );
        if ( $key === '' ) return null;
        $store = new IARF_Request_Idempotency_Store();
        return $store->claim( (int) $user_id, 'POST:/iarf/v1/activity', $key, $params );
    }

    private function complete_activity_idempotency( $claim, array $response ) {
        if ( ! $claim instanceof IARF_Request_Idempotency_Claim ) return true;
        return ( new IARF_Request_Idempotency_Store() )->complete( $claim, $response, 200 );
    }

    private function checkpoint_activity_idempotency( $claim, array $response ) {
        if ( ! $claim instanceof IARF_Request_Idempotency_Claim ) return true;
        return ( new IARF_Request_Idempotency_Store() )->checkpoint( $claim, $response, 200 );
    }

    private function release_activity_idempotency( $claim ) {
        if ( ! $claim instanceof IARF_Request_Idempotency_Claim ) return true;
        return ( new IARF_Request_Idempotency_Store() )->release( $claim );
    }

    private function activity_write_response( $activity_id, $idempotency_replay = false ) {
        $activity = new BP_Activity_Activity( (int) $activity_id );
        if ( empty( $activity->id ) ) {
            return new WP_Error( 'activity_not_found', 'The activity could not be read back after creation.', [ 'status' => 500 ] );
        }

        $root = $activity;
        if ( 'activity_comment' === (string) $activity->type && ! empty( $activity->item_id ) ) {
            $candidate = new BP_Activity_Activity( (int) $activity->item_id );
            if ( ! empty( $candidate->id ) ) $root = $candidate;
        }

        $group_id = ( 'groups' === (string) $root->component ) ? (int) $root->item_id : 0;
        $group = $group_id > 0 ? groups_get_group( [ 'group_id' => $group_id ] ) : null;
        $title = (string) bp_activity_get_meta( (int) $root->id, 'iarf_topic_title', true );
        $theme = $this->resolve_activity_theme(
            [
                'type'  => (string) $activity->type,
                'theme' => (string) bp_activity_get_meta( (int) $root->id, 'iarf_theme_slug', true ),
            ],
            [
                'group_id'      => $group_id,
                'root_activity' => $root,
            ]
        );
        if ( is_wp_error( $theme ) ) {
            $theme = [
                'slug'        => (string) bp_activity_get_meta( (int) $root->id, 'iarf_theme_slug', true ) ?: null,
                'label'       => null,
                'description' => '',
                'color'       => null,
                'scope'       => $group_id > 0 ? 'group' : 'sitewide',
            ];
        }
        $requested_mode = (string) bp_activity_get_meta( (int) $activity->id, '_iarf_notification_mode_requested', true );
        if ( '' === $requested_mode ) $requested_mode = 'normal';

        if ( 'none' === $requested_mode ) {
            $resolved_mode = 'none';
        } elseif ( function_exists( 'iarf_notification_activity_is_force_notify_all' )
            && iarf_notification_activity_is_force_notify_all( $activity )
        ) {
            $resolved_mode = 'notify_all';
        } else {
            $resolved_mode = 'normal';
        }

        $audience = function_exists( 'iarf_notification_get_activity_audience' )
            ? iarf_notification_get_activity_audience( (int) $activity->id )
            : [ 'version' => 1, 'mode' => 'normal', 'user_ids' => [] ];
        $actor_name = bp_core_get_user_displayname( (int) $activity->user_id );
        $activity_type = (string) $activity->type;
        if ( 'activity_comment' === $activity_type ) {
            $action_text = $group && ! empty( $group->name )
                ? sprintf( '%s replied in the group %s.', $actor_name, $group->name )
                : sprintf( '%s replied to an activity.', $actor_name );
        } elseif ( 'activity_share' === $activity_type ) {
            $action_text = iarf_activity_share_course_id( $activity )
                ? sprintf( '%s shared to a course.', $actor_name )
                : ( $group && ! empty( $group->name )
                    ? sprintf( '%s shared an activity in the group %s.', $actor_name, $group->name )
                    : sprintf( '%s shared an activity.', $actor_name ) );
        } elseif ( in_array( $activity_type, [ 'poll', 'iarf_poll' ], true ) ) {
            $action_text = $group && ! empty( $group->name )
                ? sprintf( '%s posted a poll in the group %s.', $actor_name, $group->name )
                : sprintf( '%s posted a poll.', $actor_name );
        } elseif ( $group && ! empty( $group->name ) ) {
            $action_text = sprintf( '%s posted an update in the group %s.', $actor_name, $group->name );
        } else {
            $action_text = sprintf( '%s posted an update.', $actor_name );
        }
        $action_rendered = 'activity_share' === $activity_type
            ? iarf_activity_share_action( $activity )
            : (string) $activity->action;
        if ( '' === trim( wp_strip_all_tags( $action_rendered ) ) ) {
            $action_rendered = esc_html( $action_text );
        }

        $group_permalink = $group && function_exists( 'bp_get_group_url' ) ? bp_get_group_url( $group ) : null;

        return [
            'success'                     => true,
            'created'                     => ! $idempotency_replay,
            'idempotency_replay'          => (bool) $idempotency_replay,
            'id'                          => (int) $activity->id,
            'root_id'                     => (int) $root->id,
            'type'                        => (string) $activity->type,
            'component'                   => (string) $root->component,
            'title'                       => $title !== '' ? $title : null,
            'theme'                       => $theme,
            'activity_action'             => [
                'rendered' => $action_rendered,
                'text'     => $action_text,
            ],
            'permalink'                   => home_url( '/network/activity/' . (int) $activity->id . '/' ),
            'group_id'                    => $group_id ?: null,
            'group_name'                  => $group && ! empty( $group->name ) ? (string) $group->name : null,
            'group_slug'                  => $group && ! empty( $group->slug ) ? (string) $group->slug : null,
            'group_permalink'             => $group_permalink,
            'notification_mode_requested' => $requested_mode,
            'notification_mode'           => $resolved_mode,
            'notification_audience'       => $audience,
            'context_path'                => '/iarf/v1/activity/' . (int) $activity->id . '/context',
        ];
    }

    private function preview_activity_custom( array $params, $user_id ) {
        $type = (string) $params['type'];
        $content = (string) $params['content'];
        $attachments = (array) $params['attachments'];
        $card_types = [ 'new_scheduling_poll', 'new_course', 'iarf_poll', 'poll', 'activity_share' ];

        if ( in_array( $type, [ 'new_scheduling_poll', 'new_course' ], true ) ) {
            return new WP_Error(
                'resource_activity_owned',
                'Resource activity cards must be previewed and created through their owning resource endpoint.',
                [ 'status' => 409 ]
            );
        }
        if ( empty( $content ) && empty( $attachments ) && ! in_array( $type, $card_types, true ) ) {
            return new WP_Error( 'missing_content', 'Content or an attachment is required.', [ 'status' => 400 ] );
        }

        $clean_attachments = [];
        if ( $attachments ) {
            $clean_attachments = $this->clean_and_validate_activity_attachments( $attachments, (int) $user_id );
            if ( is_wp_error( $clean_attachments ) ) return $clean_attachments;
        }

        $context = $this->activity_notification_context( $params );
        if ( is_wp_error( $context ) ) return $context;
        $group_id = (int) $context['group_id'];
        $topic_title = (string) $context['topic_title'];
        $root_activity = $context['root_activity'];
        $theme = $this->resolve_activity_theme( $params, $context );
        if ( is_wp_error( $theme ) ) return $theme;

        if ( $group_id > 0 && ! iarf_user_can_post_to_group( (int) $user_id, $group_id ) ) {
            $may_reply = 'activity_comment' === $type
                && ( iarf_can_reply_group_topic( (int) $user_id, $group_id, $topic_title )
                    || iarf_user_can_reply_to_activity( $root_activity, (int) $user_id ) );
            if ( ! $may_reply ) {
                return new WP_Error( 'rest_forbidden', 'You do not have permission to post in the resolved group destination.', [ 'status' => 403 ] );
            }
        }

        $mention_check = $this->validate_group_topic_mentions( $content, (int) $user_id, $group_id, $topic_title );
        if ( is_wp_error( $mention_check ) ) return $mention_check;

        if ( 'activity_share' === $type ) {
            $original = new BP_Activity_Activity( (int) $params['secondary_item_id'] );
            if ( empty( $original->id ) || ! iarf_user_can_view_activity( $original, (int) $user_id ) ) {
                return new WP_Error( 'not_found', 'The original activity is unavailable.', [ 'status' => 404 ] );
            }
        }

        if ( 'poll' === $type ) {
            $poll = (array) ( $params['poll'] ?? [] );
            $options = array_values( array_filter(
                array_map( static function ( $option ) { return trim( (string) $option ); }, (array) ( $poll['options'] ?? [] ) ),
                static function ( $option ) { return '' !== $option; }
            ) );
            if ( trim( (string) ( $poll['question'] ?? '' ) ) === '' || count( $options ) < 2 ) {
                return new WP_Error( 'invalid_poll', 'A poll requires a question and at least two non-empty options.', [ 'status' => 400 ] );
            }
        }

        $policy = $this->validate_activity_notification_policy( $params, $context, (int) $user_id );
        if ( is_wp_error( $policy ) ) return $policy;

        $audience = function_exists( 'iarf_notification_validate_audience' )
            ? iarf_notification_validate_audience(
                $params['notification_audience'] ?? null,
                (int) $user_id,
                $group_id,
                $topic_title,
                $root_activity && ! empty( $root_activity->id ) ? (int) $root_activity->id : 0
            )
            : [ 'version' => 1, 'mode' => 'normal', 'user_ids' => [] ];
        if ( is_wp_error( $audience ) ) return $audience;

        $group = $context['group'];
        $actor_name = bp_core_get_user_displayname( (int) $user_id );
        if ( 'activity_comment' === $type ) {
            $action_text = $group
                ? sprintf( '%s will reply in the group %s.', $actor_name, $group->name )
                : sprintf( '%s will reply to activity %d.', $actor_name, (int) $root_activity->id );
        } elseif ( 'activity_share' === $type ) {
            $action_text = iarf_activity_course_id_from_tags( $params['tags'] ?? '' )
                ? sprintf( '%s will share to a course.', $actor_name )
                : ( $group
                    ? sprintf( '%s will share an activity in the group %s.', $actor_name, $group->name )
                    : sprintf( '%s will share an activity.', $actor_name ) );
        } elseif ( in_array( $type, [ 'poll', 'iarf_poll' ], true ) ) {
            $action_text = $group
                ? sprintf( '%s will post a poll in the group %s.', $actor_name, $group->name )
                : sprintf( '%s will post a poll.', $actor_name );
        } elseif ( $group ) {
            $action_text = sprintf( '%s will post an update in the group %s.', $actor_name, $group->name );
        } else {
            $action_text = sprintf( '%s will post an update.', $actor_name );
        }

        $allowed_tags = function_exists( 'iarf_allowed_activity_tags' ) ? iarf_allowed_activity_tags( [] ) : [];
        $rendered_content = wp_kses( $content, $allowed_tags );
        $rendered_html = '<article class="iarf-activity-preview">'
            . '<p class="iarf-activity-preview__action">' . esc_html( $action_text ) . '</p>'
            . ( $topic_title !== '' ? '<h3 class="iarf-activity-preview__title">' . esc_html( $topic_title ) . '</h3>' : '' )
            . '<div class="iarf-activity-preview__content">' . wpautop( $rendered_content ) . '</div>'
            . '</article>';

        return [
            'success'                     => true,
            'preview'                     => true,
            'mutated'                     => false,
            'type'                        => $type,
            'title'                       => $topic_title !== '' ? $topic_title : null,
            'theme'                       => $theme,
            'activity_action'             => [ 'text' => $action_text ],
            'content'                     => [ 'raw' => $content, 'rendered' => $rendered_content ],
            'rendered_html'               => $rendered_html,
            'attachment_ids'              => $clean_attachments,
            'destination'                 => [
                'kind'      => $group ? 'group' : ( 'activity_comment' === $type ? 'activity' : 'sitewide' ),
                'group_id'  => $group_id ?: null,
                'group_name'=> $group ? (string) $group->name : null,
                'group_slug'=> $group ? (string) $group->slug : null,
                'permalink' => $group && function_exists( 'bp_get_group_url' ) ? bp_get_group_url( $group ) : home_url( '/network/' ),
                'root_id'   => $root_activity && ! empty( $root_activity->id ) ? (int) $root_activity->id : null,
            ],
            'notification_mode_requested' => $policy['requested'],
            'notification_mode'           => $policy['resolved'],
            'notification_audience'       => $audience,
            'warnings'                    => $topic_title === '' ? [ 'No dedicated title was supplied.' ] : [],
        ];
    }

    public function check_create_activity_permissions($request) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        $user_id = get_current_user_id();
        $params = $this->normalized_activity_request( $request );
        if ( is_wp_error( $params ) ) {
            return $params;
        }
        $type = $params['type'];

        if ( $type === 'activity_comment' ) {
            $root_id = isset($params['primary_item_id']) ? (int) $params['primary_item_id'] : 0;
            if ( $root_id <= 0 ) {
                return false;
            }

            $root_activity = new BP_Activity_Activity( $root_id );
            if ( empty( $root_activity->id ) ) {
                return false;
            }

            $root_tags = bp_activity_get_meta( $root_id, 'iarf_activity_tags', true );
            if ( ! $this->can_post_to_course_discussions( $root_tags, $user_id ) ) {
                return false;
            }

            if ( $root_activity->component === 'groups' && ! empty( $root_activity->item_id ) ) {
                $group_id = (int) $root_activity->item_id;
                $topic_title = bp_activity_get_meta( $root_id, 'iarf_topic_title', true );

                // The root decides who may answer: its group, its topic guests and the people invited to its meeting.
                if ( empty( $topic_title ) ) {
                    return iarf_user_can_post_to_group( $user_id, $group_id )
                        || iarf_user_can_reply_to_activity( $root_activity, $user_id );
                }

                return iarf_can_reply_group_topic( $user_id, $group_id, $topic_title )
                    || iarf_user_can_reply_to_activity( $root_activity, $user_id );
            }

            return true;
        }

        $component = $params['component'];
        $item_id = (int) $params['item_id'];

        $tags = isset( $params['tags'] ) ? $params['tags'] : '';
        if ( ! $this->can_post_to_course_discussions( $tags, $user_id ) ) {
            return false;
        }

        // A group destination must not bypass course-tag authorization.
        if ( $component === 'groups' && $item_id > 0 ) {
            return iarf_user_can_post_to_group( $user_id, $item_id );
        }

        return true;
    }

    private function can_post_to_course_discussions( $tags, $user_id ) {
        $course_ids = IARF_Course_Tags::course_ids( $tags );
        if ( empty( $course_ids ) ) return true;
        if ( ! class_exists( 'IARF_LMS_Access_Policy' ) ) return false;

        global $wpdb;
        foreach ( $course_ids as $course_id ) {
            $course = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
                $course_id
            ) );
            if ( ! $course || ! IARF_LMS_Access_Policy::can_join_discussion( $course, $user_id ) ) {
                return false;
            }
        }
        return true;
    }

    private function get_group_topic_root_id($group_id, $topic_title, $requested_root_id = 0) {
        $group_id = (int) $group_id;
        $requested_root_id = (int) $requested_root_id;
        $topic_title = iarf_topic_access_normalize_title( $topic_title );

        // The first post the reader can see: a topic stays open to them while one remains.
        $hidden_owner_ids = iarf_activity_hidden_owner_ids( (int) get_current_user_id() );
        if ( $group_id <= 0 || $topic_title === '' || false === $hidden_owner_ids ) return 0;

        if ( $requested_root_id > 0 ) {
            $root_activity = new BP_Activity_Activity( $requested_root_id );
            if (
                ! empty( $root_activity->id )
                && ! in_array( (int) $root_activity->user_id, $hidden_owner_ids, true )
                && $root_activity->component === 'groups'
                && (int) $root_activity->item_id === $group_id
                && $root_activity->type !== 'activity_comment'
            ) {
                $root_topic = bp_activity_get_meta( $requested_root_id, 'iarf_topic_title', true );
                if ( iarf_topic_access_normalize_title( $root_topic ) === $topic_title ) {
                    return $requested_root_id;
                }
            }
        }

        return iarf_topic_access_get_root_activity_id( $group_id, $topic_title, $hidden_owner_ids );
    }

    private function format_activity_tree_for_response( $activity_obj, $prime_avatars = true ) {
        if ( $prime_avatars ) {
            $this->prime_user_avatars( $this->activity_tree_user_ids( $activity_obj ), [ 'full', 'thumb' ] );
        }
        $data = IARF_Activity_Response_Fields::from( $activity_obj );
        $data['id'] = (int) $activity_obj->id;
        $data['title'] = ['rendered' => $activity_obj->action];
        $data['content'] = ['rendered' => apply_filters('bp_get_activity_content_body', $activity_obj->content, $activity_obj)];
        $data['date'] = date('c', strtotime($activity_obj->date_recorded));
        // The post's own address, as the feed gives it: a pinned post's title and Copy link lead there.
        $data['link'] = (string) bp_activity_get_permalink( (int) $activity_obj->id, $activity_obj );

        if ( !empty($activity_obj->user_id) ) {
            $u = $this->user($activity_obj->user_id);
            if ( $u ) {
                $data['user_name'] = $u->display_name;
                $data['user_nicename'] = $u->user_nicename;
                $data['user_avatar'] = [
                    'full' => $this->bp_avatar_url($activity_obj->user_id, 'full'),
                    'thumb' => $this->bp_avatar_url($activity_obj->user_id, 'thumb'),
                ];
            }
        }

        $topic = $this->activity_meta( $activity_obj->id, 'iarf_topic_title', true );
        $data['iarf_topic_title'] = $topic ? $topic : null;

        $theme = $this->activity_meta( $activity_obj->id, 'iarf_theme_slug', true );
        $data['iarf_theme'] = $theme ? $theme : null;

        $tags = $this->activity_meta( $activity_obj->id, 'iarf_activity_tags', true );
        $data['iarf_activity_tags'] = $tags ? explode(',', $tags) : [];

        $data['favorite_count'] = (int) $this->activity_meta( $activity_obj->id, 'favorite_count', true );
        $my_favs = $this->current_user_favorites( get_current_user_id() );
        $data['favorited'] = in_array( (int) $activity_obj->id, (array) $my_favs, true );

        $favoriters = $this->activity_meta( $activity_obj->id, 'iarf_favoriters', true );
        $preview = [];
        if ( is_array( $favoriters ) && iarf_activity_liker_identities_visible( $activity_obj, get_current_user_id() ) ) {
            foreach ( $favoriters as $uid ) {
                if ( count($preview) >= 3 ) break;
                $u = $this->user($uid);
                if ( $u ) {
                    $preview[] = [
                        'id' => $uid,
                        'name' => $u->display_name,
                        'avatar' => $this->user_avatar_url($uid, 48)
                    ];
                }
            }
        }
        $data['favoriters_preview'] = $preview;

        $data['iarf_attachments'] = $this->activity_attachments( $activity_obj->id );

        $poll_id = $this->activity_meta( $activity_obj->id, 'iarf_poll_id', true );
        if ( $poll_id ) {
            $data['iarf_poll_id'] = (int) $poll_id;
        }

        $meeting_id = $this->activity_meta( $activity_obj->id, 'iarf_meeting_id', true );
        if ( $meeting_id ) {
            $meeting_id = (int) $meeting_id;
            $data['iarf_meeting_id'] = $meeting_id;

            if ( function_exists( 'iarf_meetings_get_activity_card_data' ) ) {
                $meeting = iarf_meetings_get_activity_card_data( $meeting_id );
                if ( $meeting ) {
                    $data['meeting'] = $meeting;
                }
            }
        }

        if ( $activity_obj->component === 'groups' && $activity_obj->item_id ) {
            $group = $this->group( $activity_obj->item_id );
            if ( $group ) $data['group_slug'] = $group->slug;
        }

        $user_id = get_current_user_id();
        if ( $user_id ) {
            $subscribers = $this->activity_meta( $activity_obj->id, 'iarf_activity_subscribers', true );
            $data['is_subscribed'] = is_array( $subscribers ) && in_array( $user_id, array_map( 'intval', $subscribers ), true );
        }

        $is_notify_all = (bool) $this->activity_meta( $activity_obj->id, '_iarf_notify_all', true );
        if ( !$is_notify_all && $activity_obj->component === 'groups' && !empty($data['iarf_topic_title']) ) {
            $notifies = $this->group_meta($activity_obj->item_id, 'iarf_notify_all_topics', true) ?: [];
            $is_notify_all = in_array( $data['iarf_topic_title'], (array) $notifies, true );
        }
        $data['is_notify_all'] = $is_notify_all;

        if ( 'activity_share' === $activity_obj->type ) {
            $data['shared_activity'] = IARF_API_Enrichment::instance()->shared_activity_for_response( $activity_obj );
            if ( iarf_activity_share_course_id( $activity_obj ) ) {
                $data['title'] = iarf_activity_share_action( $activity_obj );
                $data['action'] = $data['title'];
            }
        }

        $data['comments'] = [];
        if ( !empty($activity_obj->children) ) {
            foreach ( $activity_obj->children as $child ) {
                $data['comments'][] = $this->format_activity_tree_for_response( $child, false );
            }
        }

        return $data;
    }

    private function extract_mentioned_user_ids( $content, $exclude_user_id = 0 ) {
        if ( ! function_exists( 'bp_activity_find_mentions' ) ) {
            return [];
        }

        $mentioned = bp_activity_find_mentions( (string) $content );
        if ( empty( $mentioned ) ) {
            return [];
        }

        $exclude_user_id = (int) $exclude_user_id;
        $ids = array_map( 'intval', array_keys( $mentioned ) );

        if ( $exclude_user_id > 0 ) {
            $ids = array_diff( $ids, [ $exclude_user_id ] );
        }

        return array_values( array_unique( $ids ) );
    }

    private function validate_group_topic_mentions( $content, $actor_id, $group_id, $topic_title ) {
        $group_id = (int) $group_id;
        $actor_id = (int) $actor_id;
        $topic_title = iarf_topic_access_normalize_title( $topic_title );

        if ( $group_id <= 0 || $actor_id <= 0 ) {
            return true;
        }

        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( empty( $group ) || empty( $group->id ) ) {
            return true;
        }

        if ( ! in_array( $group->status, [ 'private', 'hidden' ], true ) ) {
            return true;
        }

        $mentioned_user_ids = $this->extract_mentioned_user_ids( $content, $actor_id );
        if ( empty( $mentioned_user_ids ) ) {
            return true;
        }

        $external_ids = [];
        foreach ( $mentioned_user_ids as $uid ) {
            $already_has_topic_access = ( $topic_title !== '' ) && iarf_can_view_group_topic( $uid, $group_id, $topic_title );

            if (
                ! groups_is_user_member( $uid, $group_id )
                && ! groups_is_user_admin( $uid, $group_id )
                && ! groups_is_user_mod( $uid, $group_id )
                && ! iarf_topic_access_is_site_admin( $uid )
                && ! $already_has_topic_access
            ) {
                $external_ids[] = (int) $uid;
            }
        }

        if ( empty( $external_ids ) ) {
            return true;
        }

        if ( $topic_title === '' ) {
            return new WP_Error(
                'external_mentions_require_topic',
                'External mentions are only allowed inside a named discussion topic.',
                [ 'status' => 403 ]
            );
        }

        if ( ! iarf_can_invite_external_to_topic( $actor_id, $group_id ) ) {
            return new WP_Error(
                'forbidden_external_mentions',
                'Only group admins or moderators can mention non-members in private discussions.',
                [ 'status' => 403 ]
            );
        }

        return true;
    }

}
