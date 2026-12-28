<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/services/class-quote-heading.php';

require_once __DIR__ . '/member-view.php';
require_once __DIR__ . '/../class-course-tags.php';
require_once __DIR__ . '/class-mail-locale.php';
require_once __DIR__ . '/mention-audience.php';

// Handle generic BuddyPress saves after metadata-producing request handlers have
// had time to persist topic and selective-audience state.
add_action( 'bp_activity_after_save', 'iarf_schedule_mention_scan', 10, 1 );
add_action( 'iarf_async_mention_scan', 'iarf_process_scheduled_mention_scan', 10, 1 );

function iarf_schedule_mention_scan( $activity ) {
    if ( class_exists( 'IARF_Meeting_Activity_Service', false ) && IARF_Meeting_Activity_Service::defer_mention_scan( $activity ) ) return;
    if ( class_exists( 'IARF_Resource_Activity_Service', false ) && IARF_Resource_Activity_Service::defer_mention_scan( $activity ) ) return;
    $activity_id = is_object( $activity ) ? (int) $activity->id : (int) $activity;
    if ( $activity_id <= 0 ) return;
    iarf_notification_schedule_action( 'iarf_async_mention_scan', [ $activity_id ], 1 );
}

function iarf_process_scheduled_mention_scan( $activity_id ) {
    $activity = new BP_Activity_Activity( (int) $activity_id );
    if ( empty( $activity->id ) ) return;
    if ( function_exists( 'iarf_notification_activity_is_suppressed' ) && iarf_notification_activity_is_suppressed( $activity ) ) return;
    iarf_handle_mentions( $activity );
}

// Async Processors
add_action( 'iarf_async_mention_processing', 'iarf_process_mention_notification', 10, 4 );
add_action( 'iarf_async_notify_cohort_batch', function( $target_ids, $actor_id, $activity_id, $title, $message_part, $bp_action, $attempt = 0, $mention_detail = [] ) {
    $mention_detail = is_array( $mention_detail ) ? $mention_detail : [];
    $quiet_state = function_exists( 'iarf_notification_defer_until_activity_quiet' )
        ? iarf_notification_defer_until_activity_quiet(
            $activity_id,
            'iarf_async_notify_cohort_batch',
            [ $target_ids, $actor_id, $activity_id, $title, $message_part, $bp_action, (int) $attempt, $mention_detail ]
        )
        : 'ready';
    if ( 'ready' !== $quiet_state ) return;

    // The cohort arms its watchdog once the quiet window has passed, as a group post batch does. A run that dies is taken
    // up when the watchdog fires; a run that returns, having sent or queued its retry, removes it.
    $requeue_args = [ $target_ids, $actor_id, $activity_id, $title, $message_part, $bp_action, (int) $attempt, $mention_detail ];
    $watchdog_armed = iarf_notification_batch_watchdog_start( 'iarf_async_notify_cohort_batch', $requeue_args, 'iarf-notifications' );
    iarf_send_mention_cohort( $target_ids, $actor_id, $activity_id, $title, $message_part, $bp_action, (int) $attempt, $mention_detail );
    if ( $watchdog_armed ) iarf_notification_batch_watchdog_stop( 'iarf_async_notify_cohort_batch', $requeue_args, 'iarf-notifications' );
}, 10, 8 );

/** Sends one cohort to the members still owed the mention. A cohort that cannot finish is queued again as a retry. */
function iarf_send_mention_cohort( $target_ids, $actor_id, $activity_id, $title, $message_part, $bp_action, $attempt, $mention_detail ) {
    $activity = new BP_Activity_Activity( $activity_id );
    if ( empty( $activity->id ) ) return;
    if ( function_exists( 'iarf_handle_mentions' ) ) {
        iarf_handle_mentions( $activity );
        $activity = new BP_Activity_Activity( (int) $activity_id );
        if ( empty( $activity->id ) ) return;
    }
    $target_ids = iarf_mention_batch_targets_current( $activity, $target_ids, $bp_action, $mention_detail );
    if ( empty( $target_ids ) ) return;
    if ( ! iarf_notify_cohort( $target_ids, $actor_id, $activity, $title, $message_part, $bp_action, '', null, $mention_detail ) ) {
        iarf_notification_schedule_retry( 'iarf_async_notify_cohort_batch', [
            $target_ids, $actor_id, $activity_id, $title, $message_part, $bp_action, $attempt + 1, $mention_detail,
        ], $attempt );
    }
}

function iarf_handle_mentions( $activity ) {
    global $wpdb;
    $activity_id = is_object( $activity ) ? (int) ( $activity->id ?? 0 ) : (int) $activity;
    $quiet_state = function_exists( 'iarf_notification_defer_until_activity_quiet' )
        ? iarf_notification_defer_until_activity_quiet(
            $activity_id,
            'iarf_async_mention_scan',
            [ $activity_id ]
        )
        : 'ready';
    if ( 'ready' !== $quiet_state ) return;

    $activity = new BP_Activity_Activity( $activity_id );
    if ( empty( $activity->id ) ) return;
    if ( function_exists( 'iarf_notification_activity_is_suppressed' ) && iarf_notification_activity_is_suppressed( $activity ) ) return;
    $content = stripslashes($activity->content);
    $user_id = (int) $activity->user_id;
    $activity_id = (int) $activity->id;
    
    $processed = bp_activity_get_meta( $activity_id, 'iarf_processed_mentions', true ) ?: [];
    $new_processed = [];
    $notified_users = [];

    $text = strip_tags( $content );
    $is_site_admin = user_can( $user_id, 'manage_options' );
    
    $group_id = 0;
    $root_id = 0;
    $root_activity = null;
    if ( $activity->component === 'groups' && $activity->type !== 'activity_comment' ) {
        $group_id = $activity->item_id;
        $root_id = $activity_id;
        $root_activity = $activity;
    } elseif ( $activity->type === 'activity_comment' ) {
        $root_id = $activity->item_id;
        $root_activity = new BP_Activity_Activity( $root_id );
        if ( isset($root_activity->component) && $root_activity->component === 'groups' ) {
            $group_id = $root_activity->item_id;
        }
    }

    $group = null;
    $group_is_private_scope = false;
    $topic_title = '';

    if ( $group_id > 0 ) {
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( $group && in_array( $group->status, [ 'private', 'hidden' ], true ) ) {
            $group_is_private_scope = true;
        }
    }

    if ( $root_id > 0 ) {
        $topic_title = bp_activity_get_meta( $root_id, 'iarf_topic_title', true );
    }

    $can_mention_group = false;
    if ( $group_id > 0 ) {
        if ( groups_is_user_admin( $user_id, $group_id ) || $is_site_admin ) {
            $can_mention_group = true;
        } else {
            $allow_members = groups_get_groupmeta( $group_id, 'allow_member_group_mentions', true );
            if ( $allow_members ) $can_mention_group = true;
        }
    }

    // 1. @group
    $is_group_mention = ( stripos( $text, '@group' ) !== false ) || preg_match( '/data-id\s*=\s*["\']group["\']?/i', $content );
    if ( $is_group_mention && $group_id && $can_mention_group ) {
        if ( $activity->type === 'activity_comment' ) {
            $key = 'group:' . $group_id;
            if ( ! in_array( $key, $processed ) ) {
                iarf_notification_schedule_action( 'iarf_async_mention_processing', [ $activity_id, 'group', $group_id ], 2 );
                $new_processed[] = $key;
            }
        }
    }

    // 2. Special Mentions (Admin)
    if ( $is_site_admin ) {
        // @everyone
        if ( stripos( $text, '@everyone' ) !== false || stripos( $text, '@members' ) !== false || preg_match( '/data-id\s*=\s*["\'](everyone|members)["\']?/i', $content ) ) {
            if ( ! in_array( 'everyone', $processed ) ) {
                iarf_notification_schedule_action( 'iarf_async_mention_processing', [ $activity_id, 'everyone' ], 2 );
                $new_processed[] = 'everyone';
            }
        }
        // Countries
        if ( preg_match_all( '/data-id\s*=\s*["\']country:([^"\']+)["\']?/i', $content, $matches ) ) {
            foreach ( array_unique( $matches[1] ) as $country ) {
                $key = 'country:' . urldecode($country);
                if ( ! in_array( $key, $processed ) ) {
                    iarf_notification_schedule_action( 'iarf_async_mention_processing', [ $activity_id, 'country', urldecode($country) ], 2 );
                    $new_processed[] = $key;
                }
            }
        }
        // Chapters
        if ( preg_match_all( '/data-id\s*=\s*["\']chapter:([^"\']+)["\']?/i', $content, $matches ) ) {
            foreach ( array_unique( $matches[1] ) as $chapter ) {
                $key = 'chapter:' . urldecode($chapter);
                if ( ! in_array( $key, $processed ) ) {
                    iarf_notification_schedule_action( 'iarf_async_mention_processing', [ $activity_id, 'chapter', urldecode($chapter) ], 2 );
                    $new_processed[] = $key;
                }
            }
        }
        // Orgs
        if ( preg_match_all( '/data-id\s*=\s*["\']org:([^"\']+)["\']?/i', $content, $matches ) ) {
            foreach ( array_unique( $matches[1] ) as $org ) {
                $key = 'org:' . urldecode($org);
                if ( ! in_array( $key, $processed ) ) {
                    iarf_notification_schedule_action( 'iarf_async_mention_processing', [ $activity_id, 'org', urldecode($org) ], 2 );
                    $new_processed[] = $key;
                }
            }
        }
        // Individual
        if ( preg_match( '/data-id\s*=\s*["\']type:individual["\']?/i', $content ) ) {
            $key = 'badge:individual';
            if ( ! in_array( $key, $processed ) && ! in_array( 'individual', $processed ) && ! in_array( $key, $new_processed ) ) {
                iarf_notification_schedule_action( 'iarf_async_mention_processing', [ $activity_id, 'badge', 'individual' ], 2 );
                $new_processed[] = $key;
            }
        }
        // Badges
        if ( preg_match_all( '/data-id\s*=\s*["\']badge:([^"\']+)["\']?/i', $content, $matches ) ) {
            foreach ( array_unique( $matches[1] ) as $badge ) {
                $badge = urldecode( $badge );
                $key = 'badge:' . $badge;
                if ( ! in_array( $key, $processed ) && ! ( 'individual' === $badge && in_array( 'individual', $processed ) ) && ! in_array( $key, $new_processed ) ) {
                    iarf_notification_schedule_action( 'iarf_async_mention_processing', [ $activity_id, 'badge', $badge ], 2 );
                    $new_processed[] = $key;
                }
            }
        }
    }

    $force_notify_all = iarf_notification_activity_is_force_notify_all( $activity );

    // 3. Course Participants
    if ( preg_match( '/data-id\s*=\s*["\']course:participants["\']?/i', $content ) ) {
        $course_ids = IARF_Course_Tags::course_ids( bp_activity_get_meta( $activity_id, 'iarf_activity_tags', true ) );
        if ( $course_ids ) {
            $course_id = $course_ids[0];
            $manager_id = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(NULLIF(manager_user_id, 0), instructor_id) FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) );
            if ( $is_site_admin || (int)$manager_id === $user_id ) {
                $key = 'course_participants:' . $course_id;
                if ( ! in_array( $key, $processed ) ) {
                    // Recorded now, before the queued batch runs, so the course's own notice leaves these members out.
                    iarf_mention_publication_record_reached( $activity_id, array_filter(
                        iarf_course_participant_mention_targets( $course_id, $activity ),
                        static fn( $uid ) => iarf_mention_has_open_channel( $uid, 0, $force_notify_all )
                    ) );
                    iarf_notification_schedule_action( 'iarf_async_mention_processing', [ $activity_id, 'course_participants', $course_id ], 2 );
                    $new_processed[] = $key;
                }
            }
        }
    }

    // 4. Standard @mentions
    if ( function_exists( 'bp_activity_find_mentions' ) ) {
        $mentioned_users = bp_activity_find_mentions( $content );
        if ( ! empty( $mentioned_users ) ) {
            $user_ids = array_keys( $mentioned_users );
            $user_ids = array_diff( $user_ids, [$user_id] );

            $new_users = [];
            $external_invite_users = [];

            // Only a post whose author answered yes to the guest question grants access.
            $can_grant_external = (
                $group_id > 0
                && $group_is_private_scope
                && ! empty( $topic_title )
                && iarf_can_invite_external_to_topic( $user_id, $group_id )
                && (bool) bp_activity_get_meta( $activity_id, '_iarf_grant_guest_access', true )
            );

            foreach ( $user_ids as $uid ) {
                $key = 'user:' . $uid;
                if ( in_array( $key, $processed ) ) {
                    continue;
                }

                $uid = (int) $uid;
                $is_external_group_user = false;

                if ( $group_id > 0 && $group_is_private_scope ) {
                    $already_has_topic_access = false;
                    if ( ! empty( $topic_title ) ) {
                        $already_has_topic_access = iarf_can_view_group_topic( $uid, $group_id, $topic_title );
                    }

                    $is_external_group_user = ! (
                        groups_is_user_member( $uid, $group_id )
                        || groups_is_user_admin( $uid, $group_id )
                        || groups_is_user_mod( $uid, $group_id )
                        || iarf_topic_access_is_site_admin( $uid )
                        || $already_has_topic_access
                    );
                }

                if ( $is_external_group_user ) {
                    if ( $can_grant_external ) {
                        iarf_topic_access_grant( $group_id, $topic_title, $uid, $user_id, $activity_id );
                        if ( $root_id > 0 ) {
                            iarf_topic_access_subscribe_user_to_root( $root_id, $uid );
                        }
                        $external_invite_users[] = $uid;
                        $new_processed[] = $key;
                        $notified_users[] = $uid;
                    }
                    continue;
                }

                $new_users[] = $uid;
                $new_processed[] = $key;
                $notified_users[] = $uid;
            }

            if ( ! empty( $new_users ) ) {
                $title = "New Mention";
                if ( $activity->type === 'activity_comment' ) {
                    $title = "Mentioned in a comment";
                } elseif ( $group_id > 0 ) {
                    if ( $group ) $title = "Mentioned in {$group->name}";
                }
                if ( ! iarf_notify_cohort( $new_users, $user_id, $activity, $title, 'You were mentioned', 'new_at_mention', '', null, [ 'mention_kind' => 'standard' ] ) ) {
                    iarf_notification_schedule_action( 'iarf_async_notify_cohort_batch', [
                        $new_users, $user_id, $activity_id, $title, 'You were mentioned', 'new_at_mention', 1, [ 'mention_kind' => 'standard' ],
                    ], 30 );
                }
            }

            if ( ! empty( $external_invite_users ) ) {
                $invite_title = "Invited to a discussion";
                if ( $group ) {
                    $invite_title = "Invited to a discussion in {$group->name}";
                }

                $invite_sent = iarf_notify_cohort(
                    $external_invite_users,
                    $user_id,
                    $activity,
                    $invite_title,
                    'You were invited to a discussion',
                    'topic_discussion_invite',
                    '',
                    null,
                    [ 'mention_kind' => 'topic_invite' ]
                );
                if ( ! $invite_sent ) {
                    iarf_notification_schedule_action( 'iarf_async_notify_cohort_batch', [
                        $external_invite_users, $user_id, $activity_id, $invite_title,
                        'You were invited to a discussion', 'topic_discussion_invite', 1, [ 'mention_kind' => 'topic_invite' ],
                    ], 30 );
                }
            }
        }
    }

    // 5. Save State
    if ( ! empty( $new_processed ) ) {
        bp_activity_update_meta( $activity_id, 'iarf_processed_mentions', array_merge( $processed, $new_processed ) );
    }
    
    // A member is left out of this publication's general notice only when a channel they chose can carry the mention.
    $reached_users = array_filter( $notified_users, static fn( $uid ) => iarf_mention_has_open_channel( $uid, $group_id, $force_notify_all ) );
    iarf_mention_publication_record_reached( $activity_id, $reached_users );
}

/**
 * The members a @course:participants mention reaches: the enrolled members who take this post at once.
 *
 * @return int[]
 */
function iarf_course_participant_mention_targets( $course_id, $activity ): array {
    global $wpdb;
    $tags = bp_activity_get_meta( (int) $activity->id, 'iarf_activity_tags', true );
    if ( is_array( $tags ) ) $tags = implode( ',', $tags );
    $is_announcement = IARF_Course_Tags::has_tag( (string) $tags, 'type:announcement' );

    $enrolled = $wpdb->get_col( $wpdb->prepare(
        "SELECT user_id FROM {$wpdb->prefix}iarf_lms_enrollment WHERE course_id = %d AND status IN ('active', 'completed')",
        (int) $course_id
    ) );
    $targets = [];
    foreach ( array_map( 'intval', (array) $enrolled ) as $user_id ) {
        $prefs = iarf_notification_get_preferences( $user_id );
        if ( IARF_Course_Tags::takes_post_at_once( $prefs['courses'][ (int) $course_id ] ?? 'all_posts', $is_announcement ) ) {
            $targets[] = $user_id;
        }
    }
    return $targets;
}

/** A mention reaches its members in cohorts of this size, each sent on its own run after the planning run. */
const IARF_MENTION_COHORT_BATCH_SIZE = 50;

function iarf_process_mention_notification( $activity_id, $type, $value = null, $attempt = 0 ) {
    global $wpdb;

    if ( 'individual' === $type ) {
        $type = 'badge';
        $value = 'individual';
    }

    $quiet_state = function_exists( 'iarf_notification_defer_until_activity_quiet' )
        ? iarf_notification_defer_until_activity_quiet(
            $activity_id,
            'iarf_async_mention_processing',
            $attempt > 0 ? [ (int) $activity_id, $type, $value, (int) $attempt ] : [ (int) $activity_id, $type, $value ]
        )
        : 'ready';
    if ( 'ready' !== $quiet_state ) return;

    $bp = buddypress();
    
    $activity = new BP_Activity_Activity( $activity_id );
    if ( empty( $activity->id ) ) return;
    if ( function_exists( 'iarf_notification_activity_is_suppressed' ) && iarf_notification_activity_is_suppressed( $activity ) ) return;

    if ( ! iarf_mention_is_current( (string) $type, (string) $value, $activity ) ) return;
    
    // Planning sends nothing: this run queues each cohort, and a cohort sends on its own run. The watchdog covers this run
    // until every cohort is queued, so a run that dies before then is planned again when it fires.
    $requeue_args = (int) $attempt > 0 ? [ (int) $activity_id, $type, $value, (int) $attempt ] : [ (int) $activity_id, $type, $value ];
    $watchdog_armed = iarf_notification_batch_watchdog_start( 'iarf_async_mention_processing', $requeue_args, 'iarf-notifications' );

    $actor_id = $activity->user_id;
    $target_ids = [];
    $title = '';
    $message_part = '';
    $bp_action = 'new_at_mention';
    $mention_detail = [ 'mention_kind' => (string) $type, 'mention_value' => is_scalar($value) ? (string) $value : '' ];

    switch( $type ) {
        case 'everyone':
            $sql_where = "WHERE ID != %d AND user_status = 0"; 
            if ( is_multisite() ) $sql_where .= " AND spam = 0 AND deleted = 0";
            $target_ids = $wpdb->get_col( $wpdb->prepare("SELECT ID FROM {$wpdb->users} $sql_where", $actor_id) );
            $title = "Announcement";
            $message_part = "All users were mentioned";
            break;

        case 'group':
            $group_id = (int)$value;
            $group = bp_is_active( 'groups' ) ? groups_get_group( ['group_id' => $group_id] ) : null;
            if ( $group ) {
                $target_ids = $wpdb->get_col( $wpdb->prepare( 
                    "SELECT user_id FROM {$bp->groups->table_name_members} WHERE group_id = %d AND is_confirmed = 1 AND is_banned = 0", 
                    $group_id 
                ) );
                $title = "Group Announcement";
                $message_part = "The group " . $group->name . " was mentioned";
                $mention_detail['mention_value'] = (string) $group->name;
                $bp_action = 'new_group_mention';
            }
            break;

        case 'country':
        case 'chapter':
        case 'org':
            $role = 'org' === $type ? 'organisation' : $type;
            $context = iarf_mention_directory_context();
            $target_ids = null === $context
                ? null
                : iarf_mention_users_for_answer( iarf_get_profile_field_id( $role ), iarf_mention_field_kind( $role, $context ), (string) $value );
            $title = 'org' === $type ? 'New Mention for your Organisation' : "New Mention for {$value}";
            $message_part = 'country' === $type
                ? "Members in {$value} were mentioned"
                : "Members of {$value} were mentioned";
            break;

        case 'badge':
            $context = iarf_mention_directory_context();
            $label = '';
            if ( null === $context ) $target_ids = null;
            foreach ( iarf_mention_badges( (string) $value, $context ?? [] ) as $badge ) {
                if ( '' === $label ) $label = $badge['label'];
                $holders = iarf_mention_users_for_answer( $badge['field_id'], $badge['kind'], $badge['value'] );
                $target_ids = null === $target_ids || null === $holders ? null : array_values( array_unique( array_merge( $target_ids, $holders ) ) );
            }
            $label = '' !== $label ? trim( strip_tags( html_entity_decode( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) : (string) $value;
            $mention_detail['mention_kind'] = 'badge';
            $mention_detail['mention_value'] = $label;
            $mention_detail['mention_badge'] = (string) $value;
            $title = "New Mention for {$label}";
            $message_part = "Members with the badge {$label} were mentioned";
            break;

        case 'course_participants':
            $course_id = (int)$value;
            $course_title = $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) );
            if ( $course_title ) {
                $target_ids = iarf_course_participant_mention_targets( $course_id, $activity );
                $title = "Update for {$course_title}";
                $message_part = "Participants of {$course_title} were mentioned";
                $mention_detail['mention_value'] = (string) $course_title;
                $mention_detail['mention_course'] = $course_id;
            }
            break;
    }

    if ( null === $target_ids ) {
        // The mention is already marked as dealt with, so nobody else would come back to it. The retry, or the decision
        // that there is none, ends this run, so its watchdog goes whatever the outcome.
        iarf_notification_schedule_retry( 'iarf_async_mention_processing', [ (int) $activity_id, $type, $value, (int) $attempt + 1 ], $attempt );
        if ( $watchdog_armed ) iarf_notification_batch_watchdog_stop( 'iarf_async_mention_processing', $requeue_args, 'iarf-notifications' );
        return;
    }
    $target_ids = array_diff( $target_ids, [$actor_id] );

    $planned = true;
    foreach ( array_chunk( $target_ids, IARF_MENTION_COHORT_BATCH_SIZE ) as $index => $chunk_ids ) {
        // Each cohort is due in turn, thirty seconds apart, and sends on its own run.
        if ( ! iarf_notification_schedule_action( 'iarf_async_notify_cohort_batch', [
            $chunk_ids, $actor_id, (int) $activity_id, $title, $message_part, $bp_action, 0, $mention_detail,
        ], $index * 30 ) ) {
            $planned = false;
        }
    }

    $continued = $planned;
    if ( ! $planned ) {
        $continued = (bool) iarf_notification_schedule_retry( 'iarf_async_mention_processing', [ (int) $activity_id, $type, $value, (int) $attempt + 1 ], $attempt );
    }
    // The cohorts (or the retry that takes their place) are queued, so the planning watchdog can go. When neither was queued,
    // the watchdog stays and plans the mention again when it fires, as the group planner does.
    if ( $watchdog_armed && $continued ) {
        iarf_notification_batch_watchdog_stop( 'iarf_async_mention_processing', $requeue_args, 'iarf-notifications' );
    }
}

function iarf_notify_cohort( $target_ids, $actor_id, $activity, $title, $message_part, $bp_action = 'new_at_mention', $link_override = '', $delivery_identity = null, $mention_detail = [] ) {
    if ( empty( $target_ids ) ) return true;
    $mention_detail = is_array( $mention_detail ) ? $mention_detail : [];

    if ( function_exists( 'iarf_notification_defer_until_activity_quiet' ) ) {
        $quiet_state = iarf_notification_defer_until_activity_quiet(
            (int) $activity->id,
            'iarf_async_notify_cohort_batch',
            [ $target_ids, $actor_id, (int) $activity->id, $title, $message_part, $bp_action, 0, $mention_detail ]
        );
        if ( 'deferred' === $quiet_state ) return true;
        if ( 'missing' === $quiet_state ) return true;
        $activity = new BP_Activity_Activity( (int) $activity->id );
        if ( empty( $activity->id ) ) return false;
    }

    $is_meeting_invite = $bp_action === 'meeting_invite';
    $force_notify_all = iarf_notification_activity_is_force_notify_all( $activity );
    $target_ids = $is_meeting_invite
        ? array_values( array_unique( array_filter( array_map( 'intval', (array) $target_ids ) ) ) )
        : iarf_notification_filter_audience_candidates(
            $activity->id,
            $target_ids,
            $force_notify_all,
            false
        );
    // Queued invitations must respect the current recipient selection too.
    if ( $is_meeting_invite ) {
        $target_ids = IARF_Meeting_Notification_Policy::filter_for_activity( (int) $activity->id, $target_ids );
    }
    if ( empty( $target_ids ) ) return true;

    $actor_name = bp_core_get_user_displayname( $actor_id );
    $icon = get_avatar_url( $actor_id );
    $reply_audience = iarf_email_reply_audience( $activity, (int) $actor_id, (string) $actor_name );

    // --- Text Cleaner Helper for Snippets ---
    $clean_for_snippet = function($html) {
        return iarf_clean_notification_snippet($html);
    };

    // --- 1. Establish the Root Post ---
    $root_id = $activity->item_id; // Default for comments
    if ( $activity->type !== 'activity_comment' ) {
        $root_id = $activity->id;
    }

    $root_activity = new BP_Activity_Activity( $root_id );
    if ( empty( $root_activity->id ) ) {
        $root_activity = $activity; // Fallback if query fails
        $root_id = $activity->id;
    }

    $link_override = is_string( $link_override ) ? trim( $link_override ) : '';
    $link = $link_override !== ''
        ? esc_url_raw( $link_override )
        : home_url( '/network/activity/' . $root_id . '/' );
    // A meeting invitation asks whether the person is coming when the meeting is dated. A date poll asks the same
    // question, so its invitation, which links to the poll, carries no reply links.
    $invite_meeting_id = $is_meeting_invite && ! str_ends_with( (string) wp_parse_url( $link, PHP_URL_PATH ), '/scheduling' )
        ? (int) bp_activity_get_meta( (int) $activity->id, 'iarf_meeting_id', true )
        : 0;

    // --- 2. Prepare Context (Group & Topic) ---
    $topic_title = bp_activity_get_meta( $root_id, 'iarf_topic_title', true );

    $group_name = "";
    $group_id = 0;
    if ( $root_activity->component === 'groups' ) {
        $group_id = (int) $root_activity->item_id;
        $group = groups_get_group( [ 'group_id' => $root_activity->item_id ] );
        if ( $group ) $group_name = $group->name;
    }

    $delivery_source_type = iarf_activity_share_delivery_source_type( $activity );
    $delivery_source_id = (int) $activity->id;
    if ( is_array( $delivery_identity ) ) {
        $candidate_source_type = sanitize_key( (string) ( $delivery_identity['source_type'] ?? '' ) );
        $candidate_source_id = (int) ( $delivery_identity['source_id'] ?? 0 );
        if ( $candidate_source_type !== '' && $candidate_source_id > 0 ) {
            $delivery_source_type = $candidate_source_type;
            $delivery_source_id = $candidate_source_id;
        }
    }
    // An explicit invitation is a direct relationship notification, not a
    // subscription to the source group's activity stream. Global channel-off
    // remains the user's ceiling, but daily/weekly activity batching must not
    // delay the invitation and stale group overrides must not suppress it.
    $delivery_preference_context = $is_meeting_invite ? 'transactional' : 'activity';
    $delivery_preference_group_id = $is_meeting_invite ? 0 : $group_id;

    // --- 3. Subject facts, recognised before any locale switch ---
    $event_title = function_exists( 'iarf_notification_get_calendar_event_title' )
        ? iarf_notification_get_calendar_event_title( $root_activity->content )
        : '';
    $is_share_root = 'activity_share' === (string) ( $root_activity->type ?? '' );
    $is_share_activity = 'activity_share' === (string) $activity->type;
    $mention_kind = (string) ( $mention_detail['mention_kind'] ?? '' );
    $mention_value = is_scalar( $mention_detail['mention_value'] ?? null ) ? (string) $mention_detail['mention_value'] : '';
    $mention_badge = is_scalar( $mention_detail['mention_badge'] ?? null ) ? (string) $mention_detail['mention_badge'] : '';

    // Title and message are derived from the action and its facts in
    // each recipient's language, never carried across the queue as
    // rendered English (the legacy title/message arguments remain only
    // as the fallback for callers that pass no detail).
    $copy_by_locale = [];
    $copy_for = function( int $target_id ) use ( &$copy_by_locale, $bp_action, $mention_kind, $mention_value, $mention_badge, $title, $message_part, $activity, $root_activity, $topic_title, $event_title, $group_name, $actor_name, $link, $is_meeting_invite ) {
        $locale = IARF_Mail_Locale::locale_for_user( $target_id );
        if ( isset( $copy_by_locale[ $locale ] ) ) return $copy_by_locale[ $locale ];
        $copy_by_locale[ $locale ] = IARF_Mail_Locale::in_locale( $target_id, static function() use ( $bp_action, $mention_kind, $mention_value, $mention_badge, $title, $message_part, $activity, $root_activity, $topic_title, $event_title, $group_name, $actor_name, $link, $is_meeting_invite ) {
            $copy_title = (string) $title;
            $copy_message = ucfirst( (string) $message_part );
            // Recognised here, inside the switch, where the cleaner's
            // book-recommendation label and this label share a language.
            $root_txt = iarf_clean_notification_snippet( $root_activity->content );
            $root_is_book = in_array(
                $root_txt,
                [ 'a book recommendation', function_exists( '__' ) ? __( 'a book recommendation', 'iarf-network' ) : '' ],
                true
            );
            $root_snippet = $root_is_book ? '' : wp_trim_words( $root_txt, 10, '...' );
            if ( 'everyone' === $mention_kind ) {
                $copy_title = __( 'Announcement', 'iarf-network' );
                $copy_message = __( 'All users were mentioned', 'iarf-network' );
            } elseif ( 'group' === $mention_kind ) {
                $copy_title = __( 'Group Announcement', 'iarf-network' );
                /* translators: %s: group name. */
                $copy_message = sprintf( __( 'The group %s was mentioned', 'iarf-network' ), '' !== $mention_value ? $mention_value : $group_name );
            } elseif ( 'country' === $mention_kind ) {
                /* translators: %s: country name. */
                $copy_title = sprintf( __( 'New Mention for %s', 'iarf-network' ), $mention_value );
                /* translators: %s: country name. */
                $copy_message = sprintf( __( 'Members in %s were mentioned', 'iarf-network' ), $mention_value );
            } elseif ( 'chapter' === $mention_kind ) {
                /* translators: %s: chapter name. */
                $copy_title = sprintf( __( 'New Mention for %s', 'iarf-network' ), $mention_value );
                /* translators: %s: chapter name. */
                $copy_message = sprintf( __( 'Members of %s were mentioned', 'iarf-network' ), $mention_value );
            } elseif ( 'org' === $mention_kind ) {
                $copy_title = __( 'New Mention for your Organisation', 'iarf-network' );
                /* translators: %s: organisation name. */
                $copy_message = sprintf( __( 'Members of %s were mentioned', 'iarf-network' ), $mention_value );
            } elseif ( 'badge' === $mention_kind ) {
                if ( 'individual' === $mention_badge ) {
                    $copy_title = __( 'New Mention for Individual Members', 'iarf-network' );
                    $copy_message = __( 'Individual Members were mentioned', 'iarf-network' );
                } else {
                    /* translators: %s: badge label. */
                    $copy_title = sprintf( __( 'New Mention for %s', 'iarf-network' ), '' !== $mention_value ? $mention_value : $mention_badge );
                    /* translators: %s: badge label. */
                    $copy_message = sprintf( __( 'Members with the badge %s were mentioned', 'iarf-network' ), '' !== $mention_value ? $mention_value : $mention_badge );
                }
            } elseif ( 'individual' === $mention_kind ) {
                $copy_title = __( 'New Mention for Individual Members', 'iarf-network' );
                $copy_message = __( 'Individual Members were mentioned', 'iarf-network' );
            } elseif ( 'course_participants' === $mention_kind ) {
                /* translators: %s: course title. */
                $copy_title = sprintf( __( 'Update for %s', 'iarf-network' ), $mention_value );
                /* translators: %s: course title. */
                $copy_message = sprintf( __( 'Participants of %s were mentioned', 'iarf-network' ), $mention_value );
            } elseif ( 'meeting_invite' === $bp_action ) {
                $copy_title = __( 'Invited to a meeting', 'iarf-network' );
                $copy_message = __( 'You were invited to a meeting', 'iarf-network' );
            } elseif ( 'topic_discussion_invite' === $bp_action || 'topic_invite' === $mention_kind ) {
                $copy_title = '' !== $group_name
                    ? sprintf(
                        /* translators: %s: group name. */
                        __( 'Invited to a discussion in %s', 'iarf-network' ),
                        $group_name
                    )
                    : __( 'Invited to a discussion', 'iarf-network' );
                $copy_message = __( 'You were invited to a discussion', 'iarf-network' );
            } elseif ( 'new_group_mention' === $bp_action ) {
                $copy_title = __( 'Group Announcement', 'iarf-network' );
                /* translators: %s: group name. */
                $copy_message = sprintf( __( 'The group %s was mentioned', 'iarf-network' ), $group_name );
            } elseif ( ( 'new_at_mention' === $bp_action && '' !== $mention_kind ) || 'standard' === $mention_kind ) {
                if ( 'activity_comment' === (string) ( $activity->type ?? '' ) ) {
                    $copy_title = __( 'Mentioned in a comment', 'iarf-network' );
                } elseif ( '' !== $group_name ) {
                    /* translators: %s: group name. */
                    $copy_title = sprintf( __( 'Mentioned in %s', 'iarf-network' ), $group_name );
                } else {
                    $copy_title = __( 'New Mention', 'iarf-network' );
                }
                $copy_message = __( 'You were mentioned', 'iarf-network' );
            }

            // Whole-sentence subjects per context, with and without a
            // group, so each language can order message, context,
            // group and actor naturally.
            $with_group = ! empty( $group_name ) && false === stripos( $copy_message, $group_name );
            $context_str = "";
            if ( ! empty( $topic_title ) ) {
                /* translators: %s: topic title. */
                $context_str = sprintf( __( 'Topic: %s', 'iarf-network' ), $topic_title );
                $subject = $with_group
                    ? sprintf(
                        /* translators: 1: mention sentence, 2: topic title, 3: group name, 4: mentioning member. */
                        __( '%1$s under topic “%2$s” in group “%3$s” by %4$s', 'iarf-network' ),
                        $copy_message, $topic_title, $group_name, $actor_name
                    )
                    : sprintf(
                        /* translators: 1: mention sentence, 2: topic title, 3: mentioning member. */
                        __( '%1$s under topic “%2$s” by %3$s', 'iarf-network' ),
                        $copy_message, $topic_title, $actor_name
                    );
            } elseif ( '' !== $event_title ) {
                /* translators: %s: event title. */
                $context_str = sprintf( __( 'Event: %s', 'iarf-network' ), $event_title );
                $subject = $with_group
                    ? sprintf(
                        /* translators: 1: mention sentence, 2: event title, 3: group name, 4: mentioning member. */
                        __( '%1$s under event “%2$s” in group “%3$s” by %4$s', 'iarf-network' ),
                        $copy_message, $event_title, $group_name, $actor_name
                    )
                    : sprintf(
                        /* translators: 1: mention sentence, 2: event title, 3: mentioning member. */
                        __( '%1$s under event “%2$s” by %3$s', 'iarf-network' ),
                        $copy_message, $event_title, $actor_name
                    );
            } elseif ( $root_is_book ) {
                $subject = $with_group
                    ? sprintf(
                        /* translators: 1: mention sentence, 2: group name, 3: mentioning member. */
                        __( '%1$s in a book recommendation in group “%2$s” by %3$s', 'iarf-network' ),
                        $copy_message, $group_name, $actor_name
                    )
                    : sprintf(
                        /* translators: 1: mention sentence, 2: mentioning member. */
                        __( '%1$s in a book recommendation by %2$s', 'iarf-network' ),
                        $copy_message, $actor_name
                    );
            } else {
                $snippet = '' !== $root_snippet ? $root_snippet : __( 'post', 'iarf-network' );
                $subject = $with_group
                    ? sprintf(
                        /* translators: 1: mention sentence, 2: snippet of the post mentioned in, 3: group name, 4: mentioning member. */
                        __( '%1$s in a post “%2$s” in group “%3$s” by %4$s', 'iarf-network' ),
                        $copy_message, $snippet, $group_name, $actor_name
                    )
                    : sprintf(
                        /* translators: 1: mention sentence, 2: snippet of the post mentioned in, 3: mentioning member. */
                        __( '%1$s in a post “%2$s” by %3$s', 'iarf-network' ),
                        $copy_message, $snippet, $actor_name
                    );
            }
            $email_subject = function_exists( 'iarf_notification_activity_email_subject' )
                ? iarf_notification_activity_email_subject( (int) $activity->id, $subject )
                : $subject;
            if ( '' === $context_str && ! empty( $group_name ) ) {
                /* translators: %s: group name. */
                $context_str = sprintf( __( 'Group: %s', 'iarf-network' ), $group_name );
            }
            if ( $is_meeting_invite ) {
                /* translators: %s: display name of the member who invited you. */
                $intro = '<p>' . sprintf( __( '<strong>%s</strong> invited you to this meeting:', 'iarf-network' ), esc_html( $actor_name ) ) . '</p>';
                $display_title = __( 'Meeting invitation', 'iarf-network' );
                $header_label = __( 'Meeting', 'iarf-network' );
                /* translators: %s: display name of the member who invited you. */
                $preheader = sprintf( __( '%s invited you to a meeting.', 'iarf-network' ), $actor_name );
                $button_text = str_ends_with( (string) wp_parse_url( $link, PHP_URL_PATH ), '/scheduling' )
                    ? __( 'Open scheduling poll', 'iarf-network' )
                    : __( 'View meeting', 'iarf-network' );
            } else {
                /* translators: %s: display name of the member who mentioned you. */
                $intro = '<p>' . sprintf( __( 'You were mentioned by <strong>%s</strong>:', 'iarf-network' ), esc_html( $actor_name ) ) . '</p>';
                $display_title = __( 'You were mentioned', 'iarf-network' );
                $header_label = __( 'Discussion', 'iarf-network' );
                /* translators: %s: display name of the member who mentioned you. */
                $preheader = sprintf( __( '%s mentioned you in a conversation.', 'iarf-network' ), $actor_name );
                $button_text = __( 'View Conversation', 'iarf-network' );
            }
            return [
                'title' => $copy_title,
                'message' => $copy_message,
                'subject' => $email_subject,
                'context' => $context_str,
                'intro' => $intro,
                'display_title' => $display_title,
                'header_label' => $header_label,
                'preheader' => $preheader,
                'button_text' => $button_text,
                /* translators: 1: you were mentioned, 2: the mentioning member, 3: snippet of the mentioning post. */
                'push_body_template' => __( '%1$s by %2$s: "%3$s"', 'iarf-network' ),
            ];
        } );
        return $copy_by_locale[ $locale ];
    };

    // --- 4. Build Full Conversation History (Just like replies) ---
    $history_activities = [];
    $history_activities[] = $root_activity;

    // Fetch ALL comments for this root post
    $comments_query = iarf_notification_read_as_member( static fn() => bp_activity_get( [
        'display_comments' => 'stream',
        'show_hidden'      => true,
        'per_page'         => false,
        'sort'             => 'ASC',
        'spam'             => 'ham_only',
        'filter'           => [
            'action'       => 'activity_comment',
            'primary_id'   => $root_id,
        ],
    ] ) );

    if ( ! empty( $comments_query['activities'] ) ) {
        $history_activities = array_merge( $history_activities, $comments_query['activities'] );
    }

    // Deduplicate & ensure current mention activity is present
    $has_new = false;
    $history_map = [];
    foreach ( $history_activities as $act ) {
        if ( is_object($act) && ! empty($act->id) ) {
            $history_map[ $act->id ] = $act;
            if ( $act->id == $activity->id ) $has_new = true;
        }
    }

    if ( ! $has_new && is_object($activity) && ! empty($activity->id) ) {
        $history_map[ $activity->id ] = $activity;
    }

    // Sort Chronologically safely
    usort( $history_map, function( $a, $b ) {
        $time_a = isset($a->date_recorded) ? strtotime( $a->date_recorded ) : 0;
        $time_b = isset($b->date_recorded) ? strtotime( $b->date_recorded ) : 0;
        return $time_a - $time_b;
    } );
    // What an approved member can see, whoever runs this job.
    $history_map = iarf_notification_member_visible_thread( $history_map, (int) $root_id );

    $history_items = [];
    foreach ( $history_map as $act ) {
        $act_author = bp_core_get_user_displayname( $act->user_id );
        $history_items[] = [
            'id'      => $act->id,
            'activity_type' => (string) ( $act->type ?? '' ),
            'name'    => $act_author,
            'content' => isset($act->content) ? IARF_Quote_Heading::for_mail( (string) $act->content ) : '',
            'timestamp' => isset($act->date_recorded) ? strtotime( $act->date_recorded ) : time(),
            'is_root' => ( $act->id == $root_id ),
            'is_new'  => ( $act->id == $activity->id )
        ];
    }
    $history_with_dates = static function( int $target_id ) use ( $history_items ) {
        $dated = [];
        foreach ( $history_items as $item ) {
            $item['date'] = iarf_mail_moment_wording( (int) $item['timestamp'], $target_id );
            $dated[] = $item;
        }
        return $dated;
    };

    // Enriched mention content and ordinary history are written once
    // per language and time zone; shared roots and shared mentions stay per recipient.
    $render_by_reader = [];
    $render_for = function( int $target_id ) use ( &$render_by_reader, $history_with_dates, $activity, $is_share_root, $is_share_activity ) {
        $reader = IARF_Mail_Locale::locale_for_user( $target_id ) . '|' . iarf_calendar_member_zone( $target_id, '' );
        if ( isset( $render_by_reader[ $reader ] ) ) return $render_by_reader[ $reader ];
        $render_by_reader[ $reader ] = IARF_Mail_Locale::in_locale( $target_id, static function() use ( $target_id, $history_with_dates, $activity, $is_share_root, $is_share_activity ) {
            return [
                'history_html' => $is_share_root ? '' : iarf_build_conversation_history_html( $history_with_dates( $target_id ) ),
                'formatted_content' => $is_share_activity ? '' : iarf_enrich_email_content( $activity->id, $activity->content ),
            ];
        } );
        return $render_by_reader[ $reader ];
    };

    // Use the cleaner for the push notification snippet
    $push_txt = $clean_for_snippet( $activity->content );
    $push_snippet = wp_trim_words( $push_txt, 12, '...' );

    // --- 5. Dispatch ---
    // The ledger keeps each channel to one delivery per person, so a retry of this batch reaches only
    // those whose delivery failed. Who else a publication's general notice leaves out is decided there.
    $delivery_failed = false;
    $course_readers = iarf_notification_activity_course_readers( $activity, $target_ids );
    foreach ( $target_ids as $target_id ) {
        $target_id = (int) $target_id;
        if ( $target_id == $actor_id ) continue;
        if ( ! iarf_notification_recipient_can_view_activity( $target_id, $activity, $course_readers ) ) continue;
        $copy = $copy_for( $target_id );
        $render = $render_for( $target_id );
        $history_html = $render['history_html'];
        $formatted_content = $render['formatted_content'];
        if ( $is_share_root ) {
            $history_html = IARF_Mail_Locale::in_locale( $target_id, static function() use ( $history_with_dates, $target_id ) {
                return iarf_build_conversation_history_html( $history_with_dates( $target_id ), $target_id );
            } );
        }
        if ( $is_share_activity ) {
            $shared_payload = IARF_Mail_Locale::in_locale( $target_id, static function() use ( $activity, $target_id ) {
                $payload = iarf_shared_post_notification_payload( $activity, $target_id );
                if ( is_array( $payload ) && isset( $payload['html'] ) ) $payload['html'] = IARF_Quote_Heading::for_mail( (string) $payload['html'] );
                return $payload;
            } );
            $formatted_content = $shared_payload['html'];
            $push_snippet = wp_trim_words( $shared_payload['text'], 12, '...' );
        }

        // In-App
        if ( function_exists('bp_notifications_add_notification') && iarf_notification_channel_is_enabled( $target_id, 'in_app', $delivery_preference_group_id, $delivery_preference_context, $force_notify_all ) ) {
            $delivery_failed = ! iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id, $target_id, 'in_app', function() use ( $target_id, $activity, $actor_id, $bp_action, $is_meeting_invite ) {
                return bp_notifications_add_notification( [
                    'user_id'           => $target_id,
                    'item_id'           => $activity->id,
                    'secondary_item_id' => $actor_id,
                    'component_name'    => 'activity',
                    'component_action'  => $bp_action,
                    'date_notified'     => bp_core_current_time(),
                    'is_new'            => 1,
                    'allow_duplicate'   => $is_meeting_invite,
                ] );
            } ) || $delivery_failed;
        }

        // Push Notification
        if ( function_exists('iarf_send_web_push') && iarf_notification_channel_is_enabled( $target_id, 'push', $delivery_preference_group_id, $delivery_preference_context, $force_notify_all ) ) {
            $delivery_failed = ! iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id, $target_id, 'push', function() use ( $target_id, $copy, $actor_name, $push_snippet, $link, $icon, $activity, $is_meeting_invite, $delivery_source_id ) {
                return IARF_Mail_Locale::in_locale( $target_id, static function() use ( $target_id, $copy, $actor_name, $push_snippet, $link, $icon, $activity, $is_meeting_invite, $delivery_source_id ) {
                    $push_body = sprintf( $copy['push_body_template'], $copy['message'], $actor_name, $push_snippet );
                    return iarf_send_web_push($target_id, [
                        'title' => $copy['title'],
                        'body'  => $push_body,
                        'url'   => $link,
                        'icon'  => $icon,
                        'tag'   => $is_meeting_invite
                            ? 'meeting-invite-' . (int) $delivery_source_id
                            : 'activity-' . (int) $activity->id,
                    ]);
                } );
            } ) || $delivery_failed;
        }

        // Email
        if ( iarf_notification_channel_is_enabled( $target_id, 'email', $delivery_preference_group_id, $delivery_preference_context, $force_notify_all ) ) {
            $user = get_userdata( $target_id );
            if ( $user && function_exists('iarf_send_html_email') ) {
                $reply_to = iarf_generate_reply_to( $target_id, 'activity', $activity->id );

                $delivery_failed = ! iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id, $target_id, 'email', function() use ( $user, $copy, $actor_name, $formatted_content, $history_html, $link, $reply_to, $reply_audience, $target_id, $is_meeting_invite, $invite_meeting_id ) {
                    return IARF_Mail_Locale::in_locale( $target_id, static function() use ( $user, $copy, $actor_name, $formatted_content, $history_html, $link, $reply_to, $reply_audience, $is_meeting_invite, $invite_meeting_id, $target_id ) {
                        if ( $is_meeting_invite ) {
                            $email_content = $copy['intro'] . "
                                <div style='background: #fff; padding: 0; color: #333; margin-bottom: 20px;'>
                                    {$formatted_content}
                                </div>
                            ";
                        } else {
                            $email_content = $copy['intro'] . "
                                <div style='background: #fff; padding: 0; color: #333; margin-bottom: 20px;'>
                                    {$formatted_content}
                                </div>
                            " . $history_html;
                        }
                        // Written in the recipient's language, inside the locale switch, and only for someone who may answer.
                        $reply_html = $invite_meeting_id > 0
                            ? iarf_email_meeting_reply_row( $invite_meeting_id, $target_id, $link )
                            : '';
                        return iarf_send_notification_email( [
                            'stream' => 'activity',
                            'to' => $user->user_email,
                            'subject' => $copy['subject'],
                            'display_title' => $copy['display_title'],
                            'header_label' => $copy['header_label'],
                            'preheader' => $copy['preheader'],
                            'author_name' => $actor_name,
                            'content' => $email_content,
                            'link' => $link,
                            'button_text' => $copy['button_text'],
                            'context' => $copy['context'],
                            'target_user' => $user,
                            'show_author_header' => false,
                            'reply_to' => $reply_to,
                            'reply_audience' => $reply_audience,
                            'reply_html' => $reply_html,
                        ] );
                    } );
                } ) || $delivery_failed;
            }
        }
    }

    return ! $delivery_failed;
}
