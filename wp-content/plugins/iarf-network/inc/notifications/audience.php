<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-meeting-notification-policy.php';
require_once __DIR__ . '/../class-course-tags.php';
require_once __DIR__ . '/member-view.php';

const IARF_NOTIFICATION_AUDIENCE_META_KEY = '_iarf_notification_audience_v1';
const IARF_NOTIFICATION_AUDIENCE_MAX_USERS = 100;

function iarf_notification_normalize_audience( $raw ) {
    if ( ! is_array( $raw ) ) {
        return [ 'version' => 1, 'mode' => 'normal', 'user_ids' => [] ];
    }

    $mode = sanitize_key( (string) ( $raw['mode'] ?? 'normal' ) );
    if ( ! in_array( $mode, [ 'normal', 'only', 'except' ], true ) ) {
        $mode = 'normal';
    }

    $user_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $raw['user_ids'] ?? [] ) ) ) ) );
    sort( $user_ids, SORT_NUMERIC );

    if ( 'normal' === $mode ) $user_ids = [];

    return [
        'version'  => 1,
        'mode'     => $mode,
        'user_ids' => array_slice( $user_ids, 0, IARF_NOTIFICATION_AUDIENCE_MAX_USERS ),
    ];
}

function iarf_notification_get_activity_audience( $activity_id ) {
    $raw = bp_activity_get_meta( (int) $activity_id, IARF_NOTIFICATION_AUDIENCE_META_KEY, true );
    return iarf_notification_normalize_audience( $raw );
}

function iarf_notification_save_activity_audience( $activity_id, $audience, $actor_id ) {
    $audience = iarf_notification_normalize_audience( $audience );
    if ( 'normal' === $audience['mode'] ) {
        bp_activity_delete_meta( (int) $activity_id, IARF_NOTIFICATION_AUDIENCE_META_KEY );
        return $audience;
    }

    $audience['created_by'] = (int) $actor_id;
    $audience['created_at'] = gmdate( 'c' );
    bp_activity_update_meta( (int) $activity_id, IARF_NOTIFICATION_AUDIENCE_META_KEY, $audience );
    return $audience;
}

function iarf_notification_user_is_active( $user_id ) {
    $user = get_userdata( (int) $user_id );
    if ( ! $user ) return false;
    if ( isset( $user->user_status ) && (int) $user->user_status !== 0 ) return false;
    if ( isset( $user->spam ) && (int) $user->spam === 1 ) return false;
    if ( isset( $user->deleted ) && (int) $user->deleted === 1 ) return false;
    return true;
}

function iarf_notification_user_can_view_scope( $user_id, $group_id = 0, $topic_title = '', $root_activity_id = 0, $course_id = 0, $course_readers = null ) {
    $user_id = (int) $user_id;
    $group_id = (int) $group_id;
    if ( ! iarf_notification_user_is_active( $user_id ) ) return false;
    if ( $group_id <= 0 ) {
        $course_id = (int) $course_id;
        if ( $course_id <= 0 && $root_activity_id > 0 ) {
            $course_ids = IARF_Course_Tags::course_ids( bp_activity_get_meta( (int) $root_activity_id, 'iarf_activity_tags', true ) );
            if ( $course_ids ) {
                $course_id = $course_ids[0];
            }
        }
        if ( $course_id > 0 ) {
            if ( null !== $course_readers ) return in_array( $user_id, $course_readers, true );
            return iarf_notification_course_reader( $course_id, $user_id );
        }
        return true;
    }

    if ( user_can( $user_id, 'manage_options' ) ) return true;
    if (
        groups_is_user_member( $user_id, $group_id )
        || groups_is_user_admin( $user_id, $group_id )
        || groups_is_user_mod( $user_id, $group_id )
    ) {
        return true;
    }

    // Meeting-only participants are allowed to view the exact meeting activity
    // without becoming members of its private group. Keep notification audience
    // checks aligned with the canonical activity visibility rule so invitation
    // delivery is not discarded before channel preferences are evaluated.
    if ( $root_activity_id > 0 && function_exists( 'iarf_meetings_user_is_participant' ) ) {
        $meeting_id = (int) bp_activity_get_meta( (int) $root_activity_id, 'iarf_meeting_id', true );
        if ( $meeting_id > 0 && iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id ) ) {
            return true;
        }
    }

    if ( $topic_title && function_exists( 'iarf_can_view_group_topic' ) ) {
        return (bool) iarf_can_view_group_topic( $user_id, $group_id, $topic_title );
    }

    if ( $root_activity_id > 0 && function_exists( 'iarf_get_topic_guest_user_ids' ) ) {
        return in_array( $user_id, array_map( 'intval', iarf_get_topic_guest_user_ids( $group_id, $topic_title ) ), true );
    }

    return false;
}

function iarf_notification_validate_audience( $raw, $actor_id, $group_id = 0, $topic_title = '', $root_activity_id = 0, $course_id = 0 ) {
    if ( null === $raw || '' === $raw || [] === $raw ) {
        return [ 'version' => 1, 'mode' => 'normal', 'user_ids' => [] ];
    }
    if ( ! is_array( $raw ) ) {
        return new WP_Error( 'invalid_notification_audience', 'Notification audience must be an object.', [ 'status' => 422 ] );
    }

    $mode = sanitize_key( (string) ( $raw['mode'] ?? '' ) );
    if ( ! in_array( $mode, [ 'normal', 'only', 'except' ], true ) ) {
        return new WP_Error( 'invalid_notification_audience_mode', 'Choose either notify only or notify everyone except.', [ 'status' => 422 ] );
    }

    $submitted_ids = (array) ( $raw['user_ids'] ?? [] );
    if ( count( $submitted_ids ) > IARF_NOTIFICATION_AUDIENCE_MAX_USERS ) {
        return new WP_Error(
            'notification_audience_too_large',
            sprintf( 'Selective notifications are limited to %d members.', IARF_NOTIFICATION_AUDIENCE_MAX_USERS ),
            [ 'status' => 422 ]
        );
    }

    $audience = iarf_notification_normalize_audience( $raw );
    $audience['user_ids'] = array_values( array_diff( $audience['user_ids'], [ (int) $actor_id ] ) );

    if ( 'normal' !== $mode && empty( $audience['user_ids'] ) ) {
        return new WP_Error( 'empty_notification_audience', 'Select at least one member for selective notifications.', [ 'status' => 422 ] );
    }

    $invalid_ids = [];
    foreach ( $audience['user_ids'] as $user_id ) {
        if ( ! iarf_notification_user_can_view_scope( $user_id, $group_id, $topic_title, $root_activity_id, $course_id ) ) {
            $invalid_ids[] = $user_id;
        }
    }

    if ( $invalid_ids ) {
        return new WP_Error(
            'invalid_notification_audience_members',
            'One or more selected members cannot view this discussion.',
            [ 'status' => 422, 'user_ids' => $invalid_ids ]
        );
    }

    return $audience;
}

/**
 * Apply the audience boundary to an event's natural candidates. Main activity
 * events may replace their candidate set for @only; mention sub-events only
 * intersect so selected users are never told they were mentioned when they were not.
 */
function iarf_notification_filter_audience_candidates( $activity_id, $candidate_ids, $force_notify_all = false, $replace_for_only = true ) {
    $candidate_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $candidate_ids ) ) ) );
    if ( $force_notify_all ) {
        return IARF_Meeting_Notification_Policy::filter_for_activity( (int) $activity_id, $candidate_ids );
    }

    $audience = iarf_notification_get_activity_audience( $activity_id );
    if ( 'normal' === $audience['mode'] ) {
        return IARF_Meeting_Notification_Policy::filter_for_activity( (int) $activity_id, $candidate_ids );
    }
    if ( 'except' === $audience['mode'] ) {
        $candidate_ids = array_values( array_diff( $candidate_ids, $audience['user_ids'] ) );
        return IARF_Meeting_Notification_Policy::filter_for_activity( (int) $activity_id, $candidate_ids );
    }

    if ( $replace_for_only ) {
        $candidate_ids = $audience['user_ids'];
    } else {
        $candidate_ids = array_values( array_intersect( $candidate_ids, $audience['user_ids'] ) );
    }
    return IARF_Meeting_Notification_Policy::filter_for_activity( (int) $activity_id, $candidate_ids );
}

function iarf_notification_activity_scope( $activity ) {
    $activity = is_object( $activity ) ? $activity : new BP_Activity_Activity( (int) $activity );
    $root = $activity;
    if ( ! empty( $activity->id ) && 'activity_comment' === $activity->type ) {
        $root = new BP_Activity_Activity( (int) $activity->item_id );
    }

    $group_id = ( ! empty( $root->id ) && 'groups' === $root->component ) ? (int) $root->item_id : 0;
    $topic_title = ! empty( $root->id ) ? (string) bp_activity_get_meta( $root->id, 'iarf_topic_title', true ) : '';

    return [
        'root'        => $root,
        'root_id'     => ! empty( $root->id ) ? (int) $root->id : 0,
        'group_id'    => $group_id,
        'topic_title' => $topic_title,
    ];
}

/**
 * Owners a notification about $activity depends on: its author, the authors of the replies above
 * it and the author of the post it belongs to. False when that chain cannot be read.
 *
 * @return int[]|false
 */
function iarf_notification_activity_thread_owner_ids( $activity ) {
    if ( ! is_object( $activity ) || empty( $activity->id ) ) return false;

    $owner_ids = [];
    $current = $activity;
    for ( $depth = 0; $depth <= 20; $depth++ ) {
        $owner_id = filter_var( $current->user_id ?? null, FILTER_VALIDATE_INT );
        if ( false === $owner_id ) return false;
        $owner_ids[] = $owner_id;
        if ( 'activity_comment' !== (string) ( $current->type ?? '' ) ) return array_values( array_unique( $owner_ids ) );

        $parent_id = (int) ( $current->secondary_item_id ?? 0 );
        if ( $parent_id <= 0 ) return false;
        $current = new BP_Activity_Activity( $parent_id );
        if ( empty( $current->id ) ) return false;
    }
    return false;
}

/**
 * Whether $user_id is told about $activity at all. Besides the group, topic and course scope,
 * the recipient must be an approved account, and every author in the activity's thread (its
 * own, the replies above it, the post's) must be visible to them, as the feed would show it.
 */
function iarf_notification_recipient_can_view_activity( $user_id, $activity, $course_readers = null ) {
    $user_id = (int) $user_id;
    $activity = is_object( $activity ) ? $activity : new BP_Activity_Activity( (int) $activity );
    if ( ! function_exists( 'iarf_user_is_approved' ) || ! iarf_user_is_approved( $user_id ) ) return false;
    if ( ! function_exists( 'iarf_activity_owner_is_visible' ) ) return false;
    $owner_ids = iarf_notification_activity_thread_owner_ids( $activity );
    if ( false === $owner_ids ) return false;
    foreach ( $owner_ids as $owner_id ) {
        if ( ! iarf_activity_owner_is_visible( $owner_id, $user_id ) ) return false;
    }

    $scope = iarf_notification_activity_scope( $activity );
    return iarf_notification_user_can_view_scope(
        $user_id,
        $scope['group_id'],
        $scope['topic_title'],
        $scope['root_id'],
        0,
        $course_readers
    );
}

/**
 * Whether $user_id may read the discussion of $course_id, by IARF_LMS_Access_Policy::can_read_discussion().
 * Fails closed when the LMS policy is not loaded or the course does not exist.
 */
function iarf_notification_course_reader( $course_id, $user_id ) {
    if ( ! class_exists( 'IARF_LMS_Access_Policy' ) ) return false;
    $course = IARF_LMS_Access_Policy::course( (int) $course_id );
    return is_object( $course ) && IARF_LMS_Access_Policy::can_read_discussion( $course, (int) $user_id );
}

/**
 * The members of $user_ids who may read the discussion of $course_id, decided by the same rule as
 * iarf_notification_course_reader(), read for the whole list at once.
 *
 * @param int[] $user_ids
 * @return int[]
 */
function iarf_notification_course_readers( $course_id, array $user_ids ) {
    if ( ! class_exists( 'IARF_LMS_Access_Policy' ) ) return [];
    return IARF_LMS_Access_Policy::discussion_readers( (int) $course_id, $user_ids );
}

/**
 * The course readers among the recipients of $activity, or null when the activity is not in a course.
 * Pass the result as the last argument of iarf_notification_recipient_can_view_activity() for each
 * recipient of the same list. Every recipient checked must be in $user_ids.
 *
 * @param int[] $user_ids
 * @return int[]|null
 */
function iarf_notification_activity_course_readers( $activity, array $user_ids ) {
    $scope = iarf_notification_activity_scope( $activity );
    if ( $scope['group_id'] > 0 || empty( $scope['root_id'] ) ) return null;
    $course_ids = IARF_Course_Tags::course_ids( bp_activity_get_meta( $scope['root_id'], 'iarf_activity_tags', true ) );
    if ( ! $course_ids ) return null;
    return iarf_notification_course_readers( $course_ids[0], $user_ids );
}

function iarf_notification_activity_is_force_notify_all( $activity ) {
    $scope = iarf_notification_activity_scope( $activity );
    if ( empty( $scope['root_id'] ) ) return false;

    if ( (bool) bp_activity_get_meta( $scope['root_id'], '_iarf_notify_all', true ) ) return true;
    if ( $scope['group_id'] > 0 && $scope['topic_title'] ) {
        $topics = groups_get_groupmeta( $scope['group_id'], 'iarf_notify_all_topics', true );
        return is_array( $topics ) && in_array( $scope['topic_title'], $topics, true );
    }
    return false;
}

/**
 * Initial silent publication must not veto a later, explicit meeting send.
 * Only a validated meeting occurrence can bypass the original silent flag;
 * ordinary activity, replies and non-notifying republications stay silent.
 */
function iarf_notification_activity_is_suppressed( $activity, $occurrence_context = [] ) {
    $activity = is_object( $activity ) ? $activity : new BP_Activity_Activity( (int) $activity );
    if ( empty( $activity->id ) ) return false;
    if ( 'none' !== (string) bp_activity_get_meta( (int) $activity->id, '_iarf_notification_mode_requested', true ) ) return false;

    if (
        'new_group_meeting' === (string) ( $activity->type ?? '' )
        && is_array( $occurrence_context )
        && ! empty( $occurrence_context )
        && function_exists( 'iarf_resolve_meeting_notification_occurrence_identity' )
    ) {
        $meeting_id = (int) bp_activity_get_meta( (int) $activity->id, 'iarf_meeting_id', true );
        $identity = iarf_resolve_meeting_notification_occurrence_identity( $occurrence_context, $meeting_id );
        if (
            is_array( $identity )
            && in_array( (string) ( $identity['occurrence_kind'] ?? '' ), [ 'meeting_republish', 'meeting_schedule' ], true )
        ) {
            return false;
        }
    }

    return true;
}

/**
 * A queued, validated meeting send carries its own email intent. A later
 * silent edit must not cancel the email for that already-queued occurrence.
 */
function iarf_notification_email_is_suppressed( $activity_id, $meeting_occurrence_kind = '' ) {
    if ( in_array( (string) $meeting_occurrence_kind, [ 'meeting_republish', 'meeting_schedule' ], true ) ) return false;
    return (bool) bp_activity_get_meta( (int) $activity_id, '_iarf_suppress_email', true );
}
