<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/trait-activity-poll-edit.php';

/**
 * Activity creation and editing workflows, including attachment and notification policy application.
 *
 * Composed into IARF_Activity_Service to preserve the established REST-facing API.
 */
trait IARF_Activity_Write_Operations_Trait {
use IARF_Activity_Poll_Edit_Trait;

public function create_activity_custom($request) {
    $params = $this->normalized_activity_request( $request );
    if ( is_wp_error( $params ) ) {
        return $params;
    }
    $request_key = IARF_Request_Idempotency_Store::key_from_request( $request, $params );
    if ( is_wp_error( $request_key ) ) return $request_key;
    if ( $request_key !== '' ) $params['idempotency_key'] = $request_key;


    $write = function () use ( $request, $params ) { return $this->create_activity_admitted( $request, $params ); };
    if ( ! empty( $params['dry_run'] ) ) return $write();
    if ( 'activity_comment' === $params['type'] ) {
        return $this->mutation_coordinator()->run_for_reply( (int) $params['primary_item_id'], (int) $params['secondary_item_id'], $write );
    }
    $group_id = 'groups' === $params['component'] ? (int) $params['item_id'] : 0;
    return $this->mutation_coordinator()->run_for_topic( $group_id, (string) $params['title'], $write );
}

/**
 * The database would fill created_at in its own zone, so the poll row is stamped in UTC here.
 */
private function insert_poll_row( $user_id, array $poll_data ) {
    global $wpdb;
    return $wpdb->insert( $wpdb->prefix . 'iarf_activity_polls', [
        'user_id' => $user_id,
        'question' => $poll_data['question'],
        'is_anonymous' => ! empty( $poll_data['is_anonymous'] ) ? 1 : 0,
        'is_multiple' => ! empty( $poll_data['is_multiple'] ) ? 1 : 0,
        'max_choices' => isset( $poll_data['max_choices'] ) ? max( 0, (int) $poll_data['max_choices'] ) : 0,
        'allow_vote_change' => empty( $poll_data['is_anonymous'] ) && ! empty( $poll_data['allow_vote_change'] ) ? 1 : 0,
        'created_at' => gmdate( 'Y-m-d H:i:s' ),
    ] );
}

private function create_activity_admitted( $request, array $params ) {
    global $wpdb;
    $bp = buddypress();
    $user_id = get_current_user_id();

    $permission = $this->check_create_activity_permissions( $request );
    if ( is_wp_error( $permission ) ) {
        return $permission;
    }
    if ( ! $permission ) {
        return new WP_Error( 'rest_forbidden', 'You do not have permission to post in this discussion.', [ 'status' => 403 ] );
    }

    if ( ! empty( $params['dry_run'] ) ) {
        return $this->preview_activity_custom( $params, $user_id );
    }

    $content = $params['content'];
    $type = $params['type'];
    $attachments = $params['attachments'];
    $resource_card_types = [ 'new_scheduling_poll', 'new_course' ];
    $resource_id = (int) $params['secondary_item_id'];
    $notification_audience = [ 'version' => 1, 'mode' => 'normal', 'user_ids' => [] ];

    if ( in_array( $type, $resource_card_types, true ) ) {
        if ( $resource_id <= 0 ) {
            return new WP_Error( 'missing_resource', 'A resource ID is required for this activity type.', [ 'status' => 400 ] );
        }
        if ( ! function_exists( 'iarf_find_resource_activity_id' ) ) {
            return new WP_Error( 'activity_unavailable', 'Resource activity lookup is unavailable.', [ 'status' => 500 ] );
        }
        $existing_id = iarf_find_resource_activity_id( $type, $resource_id );
        if ( $existing_id ) {
            $existing = new BP_Activity_Activity( $existing_id );
            if (
                ! empty( $existing->id )
                && $existing->component === 'groups'
                && ! iarf_user_can_post_to_group( $user_id, (int) $existing->item_id )
            ) {
                return new WP_Error( 'rest_forbidden', 'You do not have permission to access this resource activity.', [ 'status' => 403 ] );
            }
            $response = $this->activity_write_response( $existing_id, true );
            if ( is_wp_error( $response ) ) return $response;
            $response['existing'] = true;
            return $response;
        }
        return new WP_Error(
            'resource_activity_owned',
            'Resource activity cards are created by their resource endpoint.',
            [ 'status' => 409 ]
        );
    }

    $notification_context = $this->activity_notification_context( $params );
    if ( is_wp_error( $notification_context ) ) return $notification_context;

    $theme = $this->resolve_activity_theme( $params, $notification_context );
    if ( is_wp_error( $theme ) ) return $theme;

    $notification_policy = $this->validate_activity_notification_policy( $params, $notification_context, $user_id );
    if ( is_wp_error( $notification_policy ) ) return $notification_policy;

    $preflight_group_id = (int) $notification_context['group_id'];
    $preflight_topic = (string) $notification_context['topic_title'];
    $preflight_root = $notification_context['root_activity'];
    $preflight_course_id = 0;
    $preflight_tags = isset( $params['tags'] ) && is_array( $params['tags'] )
        ? implode( ',', $params['tags'] )
        : (string) ( $params['tags'] ?? '' );
    $preflight_course_ids = IARF_Course_Tags::course_ids( $preflight_tags );
    if ( $preflight_group_id <= 0 && $preflight_course_ids ) {
        $preflight_course_id = $preflight_course_ids[0];
    }
    if ( function_exists( 'iarf_notification_validate_audience' ) ) {
        $notification_audience = iarf_notification_validate_audience(
            $params['notification_audience'] ?? null,
            $user_id,
            $preflight_group_id,
            $preflight_topic,
            $preflight_root && ! empty( $preflight_root->id ) ? (int) $preflight_root->id : 0,
            $preflight_course_id
        );
        if ( is_wp_error( $notification_audience ) ) return $notification_audience;
    }

    $mention_check = $this->validate_group_topic_mentions(
        $content,
        $user_id,
        $preflight_group_id,
        $preflight_topic
    );
    if ( is_wp_error( $mention_check ) ) return $mention_check;

    // Validation Fix: Allow empty content if it's a "Card" type that relies on metadata
    $card_types = ['new_scheduling_poll', 'new_course', 'iarf_poll', 'poll', 'activity_share'];

    if ( empty($content) && empty($attachments) && !in_array($type, $card_types) ) {
        return new WP_Error('missing_content', 'Content or attachment is required', ['status' => 400]);
    }

    $clean_attachments = [];
    if ( ! empty( $attachments ) ) {
        $clean_attachments = $this->clean_and_validate_activity_attachments( $attachments, $user_id );
        if ( is_wp_error( $clean_attachments ) ) {
            return $clean_attachments;
        }
    }

    if ( $type === 'activity_share' ) {
        $original_activity_id = isset($params['secondary_item_id']) ? (int)$params['secondary_item_id'] : 0;
        if ( ! $original_activity_id ) {
            return new WP_Error('missing_original', 'Original activity ID is required to share', ['status' => 400]);
        }

        $original_activity = new BP_Activity_Activity( $original_activity_id );
        if ( empty( $original_activity->id ) || ! iarf_user_can_view_activity( $original_activity, $user_id ) ) {
            return new WP_Error('not_found', 'The original activity is unavailable.', ['status' => 404]);
        }

        // Privacy check
        if ( $original_activity->component === 'groups' && $original_activity->item_id ) {
            $group = groups_get_group( ['group_id' => $original_activity->item_id] );
            if ( $group && in_array( $group->status, ['private', 'hidden'] ) ) {
                if ( $original_activity->user_id != $user_id ) {
                    return new WP_Error('rest_forbidden', 'You cannot share someone else\'s post from a private or hidden group.', ['status' => 403]);
                }
            }
        }
    }

    $poll_id = 0;
    $poll_data = [];
    $poll_options = [];
    if ( $type === 'poll' ) {
        $poll_data = isset($params['poll']) ? (array) $params['poll'] : [];
        $poll_options = array_values( array_filter(
            array_map( static function ( $option ) { return trim( (string) $option ); }, (array) ( $poll_data['options'] ?? [] ) ),
            static function ( $option ) { return '' !== $option; }
        ) );
        if ( empty( $poll_data['question'] ) || count( $poll_options ) < 2 ) {
            return new WP_Error('invalid_poll', 'A poll requires a question and at least two non-empty options.', ['status'=>400]);
        }
    }

    $replay = $this->activity_idempotency_replay( $user_id, $params );
    if ( is_wp_error( $replay ) || is_array( $replay ) ) return $replay;

    $idempotency_claim = $this->begin_activity_idempotency( $user_id, $params );
    if ( is_wp_error( $idempotency_claim ) ) return $idempotency_claim;
    if ( $idempotency_claim instanceof IARF_Request_Idempotency_Claim && ! $idempotency_claim->is_fresh() ) {
        return ( new IARF_Request_Idempotency_Store() )->replay( $idempotency_claim );
    }

    // Every ordinary validation/authorization failure below is pre-primary
    // and must release its claim. Once a durable activity survives creation
    // (and poll linkage, when applicable), preserve the claim so a checkpoint
    // or explicit recovery can prevent duplicate effects after interruption.
    $idempotency_primary_created = false;
    try {

    // Rate limiting follows complete validation and idempotency replay so an
    // uncertain-response retry is never turned into a duplicate or a 429.
    $rate_limit_key = 'iarf_activity_rate_limit_' . $user_id;
    if ( get_transient( $rate_limit_key ) ) {
        $this->release_activity_idempotency( $idempotency_claim );
        return new WP_Error( 'rate_limited', __( 'Please wait a moment before posting again.', 'iarf-network' ), [ 'status' => 429 ] );
    }
    set_transient( $rate_limit_key, 1, 10 );

    $activity_id = 0;

    // --- HANDLING COMMENTS/REPLIES ---
    if ( $type === 'activity_comment' ) {
        if ( empty($content) && empty($attachments) ) return new WP_Error('missing_content', 'Content or attachment is required', ['status' => 400]);
        if ( empty($params['primary_item_id']) ) return new WP_Error('missing_root', 'Root Activity ID required', ['status' => 400]);

        $root_activity = new BP_Activity_Activity( (int) $params['primary_item_id'] );
        if ( empty( $root_activity->id ) ) {
            return new WP_Error('missing_root', 'Root Activity ID required', ['status' => 400]);
        }

        if ( $root_activity->component === 'groups' && ! empty( $root_activity->item_id ) ) {
            $root_topic = bp_activity_get_meta( $root_activity->id, 'iarf_topic_title', true );
            $mention_check = $this->validate_group_topic_mentions( $content, $user_id, (int) $root_activity->item_id, $root_topic );
            if ( is_wp_error( $mention_check ) ) {
                return $mention_check;
            }
        }

        if ( function_exists( 'iarf_notification_validate_audience' ) ) {
            $reply_group_id = ( $root_activity->component === 'groups' ) ? (int) $root_activity->item_id : 0;
            $reply_topic = bp_activity_get_meta( $root_activity->id, 'iarf_topic_title', true );
            $notification_audience = iarf_notification_validate_audience(
                $params['notification_audience'] ?? null,
                $user_id,
                $reply_group_id,
                $reply_topic,
                (int) $root_activity->id
            );
            if ( is_wp_error( $notification_audience ) ) return $notification_audience;
        }

        remove_filter( 'bp_activity_content_before_save', 'bp_activity_filter_kses', 1 );
        $custom_filter = function( $content ) {
            if ( function_exists('iarf_allowed_activity_tags') ) {
                return wp_kses( $content, iarf_allowed_activity_tags( [] ) );
            }
            return $content;
        };
        add_filter( 'bp_activity_content_before_save', $custom_filter, 1 );

        $args = [
            'content'     => $content,
            'user_id'     => $user_id,
            'activity_id' => (int) $params['primary_item_id'],
            'parent_id'   => ! empty( $params['secondary_item_id'] )
                ? (int) $params['secondary_item_id']
                : (int) $params['primary_item_id'],
        ];

        $activity_id = bp_activity_new_comment( $args + [ 'error_type' => 'wp_error' ] );

        remove_filter( 'bp_activity_content_before_save', $custom_filter, 1 );
        add_filter( 'bp_activity_content_before_save', 'bp_activity_filter_kses', 1 );

        if ( ! $activity_id || is_wp_error( $activity_id ) ) {
            $this->release_activity_idempotency( $idempotency_claim );
            return is_wp_error( $activity_id ) && iarf_activity_held_by_site_words( $activity_id ) ? iarf_activity_site_words_error() : new WP_Error('comment_failed', 'Could not create reply. Check permissions or content.', ['status' => 500]);
        }
        $idempotency_primary_created = true;

        $this->apply_activity_notification_policy( $activity_id, $notification_policy );

        if ( function_exists( 'iarf_notification_save_activity_audience' ) ) {
            iarf_notification_save_activity_audience( $activity_id, $notification_audience, $user_id );
        }
    } else {
        // --- LOGIC FOR UPDATES ---
        $component = isset($params['component']) ? $params['component'] : 'activity';
        $item_id = isset($params['item_id']) ? (int)$params['item_id'] : 0;

        if ( $component === 'groups' && $item_id > 0 && ! iarf_user_can_post_to_group( $user_id, $item_id ) ) {
            return new WP_Error('rest_forbidden', 'You do not have permission to post in this group.', ['status' => 403]);
        }

        if ( $component === 'groups' && $item_id > 0 ) {
            $topic_title = isset($params['iarf_topic_title']) ? $params['iarf_topic_title'] : '';
            $mention_check = $this->validate_group_topic_mentions( $content, $user_id, $item_id, $topic_title );
            if ( is_wp_error( $mention_check ) ) {
                return $mention_check;
            }
        }

        if ( function_exists( 'iarf_notification_validate_audience' ) ) {
            $audience_group_id = ( $component === 'groups' ) ? $item_id : 0;
            $audience_topic = isset( $params['iarf_topic_title'] ) ? sanitize_text_field( $params['iarf_topic_title'] ) : '';
            $audience_course_id = 0;
            $audience_tags = isset( $params['tags'] ) && is_array( $params['tags'] )
                ? implode( ',', $params['tags'] )
                : (string) ( $params['tags'] ?? '' );
            $audience_course_ids = IARF_Course_Tags::course_ids( $audience_tags );
            if ( $audience_group_id <= 0 && $audience_course_ids ) {
                $audience_course_id = $audience_course_ids[0];
            }
            $notification_audience = iarf_notification_validate_audience(
                $params['notification_audience'] ?? null,
                $user_id,
                $audience_group_id,
                $audience_topic,
                0,
                $audience_course_id
            );
            if ( is_wp_error( $notification_audience ) ) return $notification_audience;
        }

        $hide_sitewide = isset($params['hide_sitewide']) ? (bool)$params['hide_sitewide'] : false;

        // Force hide_sitewide for private/hidden groups to prevent BuddyPress rejection or global leakage
        if ( $component === 'groups' && $item_id > 0 ) {
            $group = groups_get_group( ['group_id' => $item_id] );
            if ( $group && in_array( $group->status, ['private', 'hidden'] ) ) {
                $hide_sitewide = true;
            }
        }

        // Persist the poll only after all destination, audience, and mention
        // checks have passed. Every write is checked and compensated so a
        // failed activity cannot leave orphaned poll rows behind.
        if ( 'poll' === $type ) {
            $poll_inserted = $this->insert_poll_row( $user_id, $poll_data );
            $poll_id = false === $poll_inserted ? 0 : (int) $wpdb->insert_id;
            if ( $poll_id <= 0 ) {
                return new WP_Error( 'poll_create_failed', 'Could not create the poll.', [ 'status' => 500 ] );
            }

            foreach ( $poll_options as $index => $option ) {
                $option_inserted = $wpdb->insert( $wpdb->prefix . 'iarf_activity_poll_options', [
                    'poll_id' => $poll_id,
                    'text' => $option,
                    'sort_order' => $index,
                ] );
                if ( false === $option_inserted ) {
                    if ( ! $this->cleanup_failed_activity_poll( $poll_id ) ) {
                        $idempotency_primary_created = true;
                    }
                    return new WP_Error( 'poll_options_create_failed', 'Could not create all poll options.', [ 'status' => 500 ] );
                }
            }

            $type = 'iarf_poll';
        }

        remove_filter( 'bp_activity_content_before_save', 'bp_activity_filter_kses', 1 );
        $custom_filter = function( $content ) {
            if ( function_exists('iarf_allowed_activity_tags') ) {
                return wp_kses( $content, iarf_allowed_activity_tags( [] ) );
            }
            return $content;
        };
        add_filter( 'bp_activity_content_before_save', $custom_filter, 1 );

        remove_action( 'bp_activity_posted_update', 'iarf_trigger_new_activity_from_bp', 10 );

        $args = [
            'user_id' => $user_id,
            'content' => $content,
            'component' => $component,
            'type' => $type,
            'item_id' => $item_id,
            'secondary_item_id' => isset($params['secondary_item_id']) ? (int)$params['secondary_item_id'] : 0,
            'hide_sitewide' => $hide_sitewide
        ];

        // Custom Action for Shares
        if ( 'activity_share' === $type ) {
            $args['action'] = iarf_activity_share_action( (object) $args, $params['tags'] ?? '' );
        }

        $saved = $this->save_allowing_attachment_only_post(
            '' === $content && ! empty( $clean_attachments ),
            static fn() => bp_activity_add( $args + [ 'error_type' => 'wp_error' ] )
        );

        remove_filter( 'bp_activity_content_before_save', $custom_filter, 1 );
        add_filter( 'bp_activity_content_before_save', 'bp_activity_filter_kses', 1 );
        add_action( 'bp_activity_posted_update', 'iarf_trigger_new_activity_from_bp', 10, 3 );
        $activity_id = is_wp_error( $saved ) ? 0 : $saved;
        if ( ! $activity_id ) {
            if ( $poll_id > 0 && ! $this->cleanup_failed_activity_poll( $poll_id ) ) {
                $idempotency_primary_created = true;
            }
            return is_wp_error( $saved ) && iarf_activity_held_by_site_words( $saved ) ? iarf_activity_site_words_error() : new WP_Error('create_failed', 'Could not create activity', ['status' => 500]);
        }

        if ( $poll_id > 0 && false === bp_activity_update_meta( $activity_id, 'iarf_poll_id', $poll_id ) ) {
            $activity_deleted = (bool) bp_activity_delete( [ 'id' => (int) $activity_id ] );
            $poll_deleted = $this->cleanup_failed_activity_poll( $poll_id );
            if ( ! $activity_deleted || ! $poll_deleted ) {
                $idempotency_primary_created = true;
            }
            return new WP_Error( 'poll_link_failed', 'Could not link the poll to its activity.', [ 'status' => 500 ] );
        }
        $idempotency_primary_created = true;

        $this->apply_activity_notification_policy( $activity_id, $notification_policy );

        if ( function_exists( 'iarf_notification_save_activity_audience' ) ) {
            iarf_notification_save_activity_audience( $activity_id, $notification_audience, $user_id );
        }

    }

    // Save durable activity metadata for posts AND replies before explicit effects so
    // a post-effect crash can replay the primary activity rather than recreate it.
    if ( ! empty( $clean_attachments ) ) {
        iarf_set_activity_attachments( $activity_id, $clean_attachments, $attachments );
    }

    if ( $type !== 'activity_comment' ) {
        if ( ! empty($params['tags']) ) {
            $this->save_activity_tags_meta( $activity_id, $params['tags'] );
        }

        if ( ! empty($params['iarf_topic_title']) ) {
            bp_activity_update_meta( $activity_id, 'iarf_topic_title', trim( sanitize_text_field($params['iarf_topic_title']) ) );
        }

        $theme = isset($params['theme']) ? $params['theme'] : '';
        if ( ! empty( $theme ) && $theme !== 'general' ) {
            bp_activity_update_meta( $activity_id, 'iarf_theme_slug', sanitize_key( $theme ) );
        }
    }

    if ( isset( $params['notification_subject'] ) && '' !== $params['notification_subject'] ) {
        bp_activity_update_meta( $activity_id, 'iarf_notification_subject', $params['notification_subject'] );
    }

    iarf_topic_access_remember_guest_answer( $activity_id, ! empty( $params['grant_guest_access'] ) );

    if ( function_exists( 'iarf_notification_mark_activity_publication_quiet' ) ) {
        iarf_notification_mark_activity_publication_quiet( $activity_id );
    }

    $checkpoint_response = $this->activity_write_response( $activity_id, false );
    if ( is_wp_error( $checkpoint_response ) || ! $this->checkpoint_activity_idempotency( $idempotency_claim, $checkpoint_response ) ) {
        return new WP_Error( 'idempotency_checkpoint_failed', 'The activity was created but its replay checkpoint could not be recorded.', [ 'status' => 500 ] );
    }

    if (
        $type === 'activity_share'
        && ! empty( $args['secondary_item_id'] )
        && 'none' !== $notification_policy['requested']
        && function_exists( 'iarf_notification_schedule_action' )
    ) {
        iarf_notification_schedule_action(
            'iarf_async_share_notification',
            [ (int) $activity_id, 0 ]
        );
    }

    if ( 'none' !== $notification_policy['requested'] ) {
        do_action( 'iarf_new_activity', $activity_id );
    }

    if ( function_exists('iarf_trigger_index_sync_for_activity') ) {
        iarf_trigger_index_sync_for_activity( $activity_id );
    }

    $response = $this->activity_write_response( $activity_id, false );
    if ( is_array( $response ) && ! $this->complete_activity_idempotency( $idempotency_claim, $response ) ) {
        return new WP_Error( 'idempotency_store_failed', 'The activity was created but its idempotent response could not be recorded.', [ 'status' => 500 ] );
    }
    return $response;
    } finally {
        if ( ! $idempotency_primary_created ) {
            $this->release_activity_idempotency( $idempotency_claim );
        }
    }
}

private function cleanup_failed_activity_poll( int $poll_id ): bool {
    if ( $poll_id <= 0 ) return true;
    global $wpdb;
    $options_deleted = $wpdb->delete( $wpdb->prefix . 'iarf_activity_poll_options', [ 'poll_id' => $poll_id ] );
    $poll_deleted = $wpdb->delete( $wpdb->prefix . 'iarf_activity_polls', [ 'id' => $poll_id ] );
    return false !== $options_deleted && false !== $poll_deleted;
}

/**
 * Public reach for the course-tag posting rule, so other write boundaries
 * (the BuddyPress REST tags field and its write adapter) can apply the
 * same check without duplicating the course-tag matching in the service.
 * Callers pass the sanitised tag value that will actually be saved.
 */
public function user_can_post_to_course_discussions( $tags, $user_id = null ) {
    return $this->can_post_to_course_discussions( $tags, $user_id === null ? get_current_user_id() : (int) $user_id );
}

public function update_activity_content($request) {
    $params = $request->get_json_params();
    $topic = is_array( $params ) && isset( $params['topic'] ) ? sanitize_text_field( $params['topic'] ) : null;
    return $this->mutation_coordinator()->run_for_activity( (int) $request['id'], function () use ( $request ) {
        if ( ! $this->check_update_activity_permissions( $request ) ) return new WP_Error( 'rest_forbidden', 'You cannot edit this activity.', [ 'status' => 403 ] );
        return $this->update_activity_admitted( $request );
    }, $topic );
}

private function update_activity_admitted($request) {
    $activity_id = $request['id'];
    $params = $request->get_json_params();
    $attachments = isset($params['attachments']) ? $params['attachments'] : null;

    if ( array_key_exists( 'notification_audience', $params ) ) {
        return new WP_Error(
            'notification_audience_immutable',
            'Notification recipients cannot be changed after publication.',
            [ 'status' => 409 ]
        );
    }

    $existing = new BP_Activity_Activity($activity_id);
    if ( ! $existing->id ) {
         return new WP_Error('not_found', 'Activity not found', ['status' => 404]);
    }

    // An edit that does not send the body keeps the stored body.
    $content = isset( $params['content'] ) ? $params['content'] : (string) $existing->content;

    // A poll an edit sends is checked before anything is written, so a refused edit saves nothing. Only its author may change it.
    if ( isset( $params['poll'] ) && is_array( $params['poll'] ) ) {
        if ( get_current_user_id() != $existing->user_id ) return new WP_Error( 'rest_forbidden', 'Only the author can change this poll.', [ 'status' => 403 ] );
        $poll_check = $this->validate_activity_poll_edit( $params['poll'] );
        if ( is_wp_error( $poll_check ) ) return $poll_check;
    }

    // Retagging must not move a post into a course discussion the author may
    // only read. Refuse before any content, topic or tag write, using the
    // sanitised tag value that would be saved and the error the create path
    // uses for a refused course post. The whole resulting tag set is
    // checked, not only newly added course tags: simpler, and it also stops
    // an author who has lost posting rights keeping a course tag on edit.
    if ( array_key_exists( 'tags', $params ) ) {
        $update_tags = is_array( $params['tags'] ) ? implode( ',', $params['tags'] ) : (string) $params['tags'];
        if ( ! $this->can_post_to_course_discussions( sanitize_text_field( $update_tags ), get_current_user_id() ) ) {
            return new WP_Error( 'rest_forbidden', 'You do not have permission to post in this discussion.', [ 'status' => 403 ] );
        }
    }

    if ( 'activity_comment' === $existing->type && isset( $params['topic'] ) ) {
        $root_topic = (string) bp_activity_get_meta( (int) $existing->item_id, 'iarf_topic_title', true );
        if ( sanitize_text_field( $params['topic'] ) !== $root_topic ) return new WP_Error( 'reply_topic_inherited', 'Replies inherit their root topic.', [ 'status' => 409, 'root_id' => (int) $existing->item_id ] );
        unset( $params['topic'] );
    }

    $resolved_update_theme = null;
    if ( array_key_exists( 'theme', $params ) ) {
        if ( 'activity_comment' === (string) $existing->type ) {
            return new WP_Error(
                'reply_theme_inherited',
                'Replies inherit their root theme. Reclassify the root activity or use the dedicated change-theme route.',
                [ 'status' => 409, 'path' => '/theme', 'root_id' => (int) $existing->item_id ]
            );
        }
        // A theme the activity already carries is kept without a check, so a theme retired from
        // the configuration does not block an edit that leaves it alone.
        $theme_group_id = 'groups' === (string) $existing->component ? (int) $existing->item_id : 0;
        $theme_unchanged = sanitize_key( (string) $params['theme'] ) === (string) bp_activity_get_meta( $activity_id, 'iarf_theme_slug', true );
        if ( ! $theme_unchanged ) {
            $resolved_update_theme = $this->resolve_activity_theme(
                [ 'type' => (string) $existing->type, 'theme' => (string) $params['theme'] ],
                [ 'group_id' => $theme_group_id, 'root_activity' => $existing ]
            );
            if ( is_wp_error( $resolved_update_theme ) ) return $resolved_update_theme;
        }
    }

    $is_author = ( get_current_user_id() == $existing->user_id );
    $clean_attachments = null;
    if ( $is_author && $attachments !== null ) {
        $clean_attachments = $this->clean_and_validate_activity_attachments( $attachments, $existing->user_id );
        if ( is_wp_error( $clean_attachments ) ) {
            return $clean_attachments;
        }
    }

    // Capture old topic before any modifications
    $old_topic = bp_activity_get_meta( $activity_id, 'iarf_topic_title', true );
    $new_topic_title = $old_topic;
    $topic_changed = false;

    $mention_group_id = 0;
    $mention_topic_title = $old_topic;

    if ( $existing->component === 'groups' && ! empty( $existing->item_id ) ) {
        $mention_group_id = (int) $existing->item_id;
        if ( isset( $params['topic'] ) && $existing->type !== 'activity_comment' ) {
            $mention_topic_title = sanitize_text_field( $params['topic'] );
        }
    } elseif ( $existing->type === 'activity_comment' && ! empty( $existing->item_id ) ) {
        $root_activity = new BP_Activity_Activity( $existing->item_id );
        if ( ! empty( $root_activity->id ) && $root_activity->component === 'groups' ) {
            $mention_group_id = (int) $root_activity->item_id;
            $mention_topic_title = bp_activity_get_meta( $root_activity->id, 'iarf_topic_title', true );
        }
    }

    $mention_check = $this->validate_group_topic_mentions( $content, get_current_user_id(), $mention_group_id, $mention_topic_title );
    if ( is_wp_error( $mention_check ) ) {
        return $mention_check;
    }

    // A discussion (a post in a theme) keeps its title, so clearing it is refused before anything is written.
    $clears_topic = isset( $params['topic'] ) && '' === trim( sanitize_text_field( $params['topic'] ) ) && '' !== trim( (string) $old_topic );
    $final_theme = null !== $resolved_update_theme
        ? (string) ( $resolved_update_theme['slug'] ?? '' )
        : (string) bp_activity_get_meta( $activity_id, 'iarf_theme_slug', true );
    if ( $clears_topic && '' !== $final_theme && 'general' !== $final_theme ) {
        return new WP_Error( 'missing_topic', __( 'Topic title is required for posts in a theme.', 'iarf-network' ), [ 'status' => 400 ] );
    }

    // The poll is written before the post, so a poll that cannot be saved changes nothing else.
    if ( isset( $params['poll'] ) && is_array( $params['poll'] ) ) {
        $poll_id = bp_activity_get_meta( $activity_id, 'iarf_poll_id', true );
        if ( $poll_id ) {
            global $wpdb;
            // Check votes
            $has_votes = $wpdb->get_var( $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->prefix}iarf_activity_poll_votes WHERE poll_id = %d LIMIT 1",
                $poll_id
            ));

            // Also check tracking for anonymous
            if (!$has_votes) {
                $has_votes = $wpdb->get_var( $wpdb->prepare(
                    "SELECT 1 FROM {$wpdb->prefix}iarf_activity_poll_tracking WHERE poll_id = %d LIMIT 1",
                    $poll_id
                ));
            }

            // A poll people have voted on keeps its question, options and rules. The rest of the post may change.
            if ( $has_votes ) {
                if ( $this->activity_poll_edit_changes( (int) $poll_id, $params['poll'] ) ) {
                    return new WP_Error( 'poll_has_votes', __( 'People have already voted, so this poll can no longer be changed.', 'iarf-network' ), [ 'status' => 409 ] );
                }
            } else {
                $poll_saved = $this->update_activity_poll( (int) $poll_id, $params['poll'] );
                if ( is_wp_error( $poll_saved ) ) return $poll_saved;
            }
        }
    }

    // Close the publication window before exposing updated content or any
    // explicit metadata. A final refresh below covers all successful edits.
    if ( function_exists( 'iarf_notification_mark_activity_publication_quiet' ) ) {
        iarf_notification_mark_activity_publication_quiet( $activity_id );
    }

    // Only author can update the actual content and attachments
    if ( $is_author ) {
        $existing->content = $content;
        // The text may be cleared only when the post still has attachments.
        $attachment_only = '' === $content && ( $attachments !== null
            ? ! empty( $clean_attachments )
            : ! empty( iarf_get_activity_attachments( (int) $activity_id ) ) );

        if ( ! $this->save_allowing_attachment_only_post( $attachment_only, static fn() => $existing->save() ) ) {
             return new WP_Error('update_failed', 'Could not save activity', ['status' => 500]);
        }

        // Update Attachments
        if ( $attachments !== null ) {
            iarf_set_activity_attachments( $activity_id, $clean_attachments ?: [], $attachments );
        }
    }

    iarf_topic_access_remember_guest_answer( $activity_id, true === ( $params['grant_guest_access'] ?? null ) );
    // Update Topic Meta if provided
    if ( isset( $params['topic'] ) ) {
        $topic = trim( sanitize_text_field( $params['topic'] ) );

        if ( $topic !== $old_topic ) {
            $topic_changed = true;
            $new_topic_title = $topic;

            if ( ! empty( $topic ) ) {
                bp_activity_update_meta( $activity_id, 'iarf_topic_title', $topic );
            } else {
                bp_activity_delete_meta( $activity_id, 'iarf_topic_title' );
            }

            // Sync new topic to all comments/replies of this activity
            if ( $existing->type !== 'activity_comment' ) {
                $comments = bp_activity_get([
                    'display_comments' => 'stream',
                    'filter' => ['primary_id' => $activity_id],
                    'show_hidden' => true,
                    'per_page' => false
                ]);

                if (!empty($comments['activities'])) {
                    foreach ($comments['activities'] as $comment) {
                        if ( ! empty( $topic ) ) {
                            bp_activity_update_meta( $comment->id, 'iarf_topic_title', $topic );
                        } else {
                            bp_activity_delete_meta( $comment->id, 'iarf_topic_title' );
                        }
                    }
                }
            }
        }
    }

    // The topic index counts a topic by its title within its group, so the old and the new title are counted again.
    if ( $topic_changed && $existing->type !== 'activity_comment' ) {
        $index_group_id = 'groups' === $existing->component ? (int) $existing->item_id : 0;
        if ( '' !== (string) $old_topic ) iarf_recalculate_topic_index( (string) $old_topic, $index_group_id );
        if ( '' !== (string) $new_topic_title ) iarf_recalculate_topic_index( (string) $new_topic_title, $index_group_id );
    }

    if ( $topic_changed && $existing->component === 'groups' && $existing->type !== 'activity_comment' ) {
        iarf_topic_access_rename_topic( (int) $existing->item_id, $old_topic, $new_topic_title, (int) $activity_id );
    }

    // Update Tags if provided
    if ( isset( $params['tags'] ) ) {
        $this->save_activity_tags_meta( $activity_id, $params['tags'], true );
    }

    // Update Theme & Sync to Topic
    if ( null !== $resolved_update_theme ) {
        $theme = (string) ( $resolved_update_theme['slug'] ?? '' );
        $current_theme = bp_activity_get_meta( $activity_id, 'iarf_theme_slug', true );
        // An author moves their own post; the other posts of its topic and the topic index follow only for an administrator.
        $may_sync_topic_theme = current_user_can( 'manage_options' ) || ( 'groups' === (string) $existing->component && (int) $existing->item_id > 0 && groups_is_user_admin( get_current_user_id(), (int) $existing->item_id ) );

        if ( $theme !== $current_theme ) {
            // 1. Update the single post
            if ( ! empty( $theme ) && $theme !== 'general' ) {
                bp_activity_update_meta( $activity_id, 'iarf_theme_slug', $theme );
            } else {
                bp_activity_delete_meta( $activity_id, 'iarf_theme_slug' );
            }

            // 2. Sync theme to all activities in this same topic
            $topic_to_sync = isset($params['topic']) ? sanitize_text_field($params['topic']) : bp_activity_get_meta( $activity_id, 'iarf_topic_title', true );

            if ( $topic_to_sync && $may_sync_topic_theme ) {
                global $wpdb;
                $bp = buddypress();
                $sql = $wpdb->prepare("
                    SELECT a.id FROM {$bp->activity->table_name} a
                    JOIN {$bp->activity->table_name_meta} m ON a.id = m.activity_id
                    WHERE a.component = %s AND a.item_id = %d
                    AND m.meta_key = 'iarf_topic_title' AND m.meta_value = %s
                ", $existing->component, $existing->item_id, $topic_to_sync);

                $activity_ids = $wpdb->get_col($sql);

                if (!empty($activity_ids)) {
                    foreach ($activity_ids as $act_id) {
                        if ($act_id == $activity_id) continue;
                        if ( ! empty( $theme ) && $theme !== 'general' ) {
                            bp_activity_update_meta($act_id, 'iarf_theme_slug', $theme);
                        } else {
                            bp_activity_delete_meta($act_id, 'iarf_theme_slug');
                        }
                    }
                }

                // 3. Keep the custom Topic Directory Index synced immediately
                $clean_new_theme = ($theme === 'general') ? '' : $theme;
                $group_id = ($existing->component === 'groups') ? $existing->item_id : 0;

                $wpdb->update( $wpdb->prefix . 'iarf_topics_index',
                    ['theme_slug' => $clean_new_theme],
                    ['title' => $topic_to_sync, 'group_id' => $group_id]
                );
            }
        }
    }

    if ( function_exists( 'iarf_notification_mark_activity_publication_quiet' ) ) {
        iarf_notification_mark_activity_publication_quiet( $activity_id );
    }

    if ( function_exists( 'iarf_handle_mentions' ) ) {
        iarf_handle_mentions( new BP_Activity_Activity( $activity_id ) );
    }

    // Retrieve updated meta for response (or null if not present)
    $topic_meta = bp_activity_get_meta( $activity_id, 'iarf_topic_title', true );
    $atts_meta = iarf_get_activity_attachments( $activity_id );

    // Remove the strict HTML stripping filter that BuddyPress runs on display
    remove_filter( 'bp_get_activity_content_body', 'bp_activity_filter_kses', 1 );

    // Apply filters (this runs Shortcodes, Mentions, etc., but won't strip your <p> tags now)
    // We also ensure that we don't strip images/videos if they were manually added to content
    $rendered_content = apply_filters('bp_get_activity_content_body', $content, $existing);

    // Re-add the filter to not break other parts of BuddyPress
    add_filter( 'bp_get_activity_content_body', 'bp_activity_filter_kses', 1 );

    return new WP_REST_Response([
        'success' => true,
        'content' => ['rendered' => $rendered_content],
        'iarf_topic_title' => $topic_meta ? $topic_meta : null,
        'iarf_attachments' => is_array($atts_meta) ? $atts_meta : []
    ], 200);
}

}
