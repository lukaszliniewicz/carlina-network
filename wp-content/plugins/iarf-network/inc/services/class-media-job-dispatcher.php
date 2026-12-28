<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Media_Job_Dispatcher {
    const GROUP = 'iarf-network-media';
    const MEDIA_DERIVATIVE_HOOK = 'iarf_network_generate_media_derivatives';
    const GROUP_AVATAR_HOOK = 'iarf_network_generate_group_avatar_derivatives';
    const USER_AVATAR_HOOK = 'iarf_network_generate_user_avatar_derivatives';
    const MEETING_ARTIFACT_HOOK = 'iarf_network_generate_meeting_artifact_derivatives';
    const OBJECT_REMOVAL_HOOK = 'iarf_network_remove_media_object';
    const OBJECT_REMOVAL_DELAYS = [ 300, 1800, 7200, 43200 ];
    const MAX_ATTEMPTS = 5;
    const META_ATTEMPT = '_iarf_network_media_job_attempt';
    const META_REASON = '_iarf_network_media_job_reason';

    private static $hooks_registered = false;

    public static function register_hooks() {
        if ( self::$hooks_registered ) return;
        self::$hooks_registered = true;
        add_action( self::MEDIA_DERIVATIVE_HOOK, [ __CLASS__, 'process_media_derivative' ], 10, 1 );
        add_action( self::GROUP_AVATAR_HOOK, [ __CLASS__, 'process_group_avatar' ], 10, 1 );
        add_action( self::USER_AVATAR_HOOK, [ __CLASS__, 'process_user_avatar' ], 10, 1 );
        add_action( self::MEETING_ARTIFACT_HOOK, [ __CLASS__, 'process_meeting_artifact' ], 10, 1 );
        add_action( self::OBJECT_REMOVAL_HOOK, [ __CLASS__, 'process_object_removal' ], 10, 2 );
    }

    public static function schedule_media_derivative( $attachment_id, $reason = 'updated', $attempt = 0, $delay = 0 ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 ) return false;
        $attempt = max( 0, (int) $attempt );
        $scheduled = self::schedule_unique( self::MEDIA_DERIVATIVE_HOOK, [ $attachment_id ], max( 0, (int) $delay ), $attempt > 0 );
        if ( ! $scheduled ) return false;
        update_post_meta( $attachment_id, self::META_REASON, sanitize_key( (string) $reason ) );
        update_post_meta( $attachment_id, self::META_ATTEMPT, $attempt );
        return $scheduled;
    }

    public static function has_media_derivative( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( function_exists( 'as_has_scheduled_action' ) ) {
            return (bool) as_has_scheduled_action( self::MEDIA_DERIVATIVE_HOOK, [ $attachment_id ], self::GROUP );
        }
        return (bool) wp_next_scheduled( self::MEDIA_DERIVATIVE_HOOK, [ $attachment_id ] );
    }

    public static function cancel_media_derivative( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::MEDIA_DERIVATIVE_HOOK, [ $attachment_id ], self::GROUP );
        }
        $timestamp = wp_next_scheduled( self::MEDIA_DERIVATIVE_HOOK, [ $attachment_id ] );
        if ( $timestamp ) wp_unschedule_event( $timestamp, self::MEDIA_DERIVATIVE_HOOK, [ $attachment_id ] );
        delete_post_meta( $attachment_id, self::META_ATTEMPT );
        delete_post_meta( $attachment_id, self::META_REASON );
    }

    public static function schedule_group_avatar( $group_id, $reason = 'updated', $attempt = 0, $delay = 0 ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) return false;
        $attempt = max( 0, (int) $attempt );
        $scheduled = self::schedule_unique( self::GROUP_AVATAR_HOOK, [ $group_id ], max( 0, (int) $delay ), $attempt > 0 );
        if ( ! $scheduled ) return false;
        groups_update_groupmeta( $group_id, IARF_Group_Avatar_Derivative_Service::GROUPMETA_JOB_REASON, sanitize_key( (string) $reason ) );
        groups_update_groupmeta( $group_id, IARF_Group_Avatar_Derivative_Service::GROUPMETA_JOB_ATTEMPT, $attempt );
        return $scheduled;
    }

    public static function has_group_avatar( $group_id ) {
        $group_id = (int) $group_id;
        if ( function_exists( 'as_has_scheduled_action' ) ) {
            return (bool) as_has_scheduled_action( self::GROUP_AVATAR_HOOK, [ $group_id ], self::GROUP );
        }
        return (bool) wp_next_scheduled( self::GROUP_AVATAR_HOOK, [ $group_id ] );
    }

    public static function cancel_group_avatar( $group_id ) {
        $group_id = (int) $group_id;
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::GROUP_AVATAR_HOOK, [ $group_id ], self::GROUP );
        }
        $timestamp = wp_next_scheduled( self::GROUP_AVATAR_HOOK, [ $group_id ] );
        if ( $timestamp ) wp_unschedule_event( $timestamp, self::GROUP_AVATAR_HOOK, [ $group_id ] );
        groups_delete_groupmeta( $group_id, IARF_Group_Avatar_Derivative_Service::GROUPMETA_JOB_ATTEMPT );
        groups_delete_groupmeta( $group_id, IARF_Group_Avatar_Derivative_Service::GROUPMETA_JOB_REASON );
    }

    public static function schedule_user_avatar( $user_id, $reason = 'updated', $attempt = 0, $delay = 0 ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return false;
        $attempt = max( 0, (int) $attempt );
        $scheduled = self::schedule_unique( self::USER_AVATAR_HOOK, [ $user_id ], max( 0, (int) $delay ), $attempt > 0 );
        if ( ! $scheduled ) return false;
        update_user_meta( $user_id, IARF_User_Avatar_Media_Service::META_JOB_REASON, sanitize_key( (string) $reason ) );
        update_user_meta( $user_id, IARF_User_Avatar_Media_Service::META_JOB_ATTEMPT, $attempt );
        return $scheduled;
    }

    public static function cancel_user_avatar( $user_id ) {
        $user_id = (int) $user_id;
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::USER_AVATAR_HOOK, [ $user_id ], self::GROUP );
        }
        $timestamp = wp_next_scheduled( self::USER_AVATAR_HOOK, [ $user_id ] );
        if ( $timestamp ) wp_unschedule_event( $timestamp, self::USER_AVATAR_HOOK, [ $user_id ] );
        delete_user_meta( $user_id, IARF_User_Avatar_Media_Service::META_JOB_ATTEMPT );
        delete_user_meta( $user_id, IARF_User_Avatar_Media_Service::META_JOB_REASON );
    }

    public static function schedule_meeting_artifact( $artifact_id, $reason = 'updated', $attempt = 0, $delay = 0 ) {
        $artifact_id = (int) $artifact_id;
        if ( $artifact_id <= 0 ) return false;
        $attempt = max( 0, (int) $attempt );
        $scheduled = self::schedule_unique( self::MEETING_ARTIFACT_HOOK, [ $artifact_id ], max( 0, (int) $delay ), $attempt > 0 );
        if ( ! $scheduled ) return false;
        IARF_Meetings_Service::set_artifact_job_state( $artifact_id, $attempt, $reason );
        return $scheduled;
    }

    public static function has_meeting_artifact( $artifact_id ) {
        $artifact_id = (int) $artifact_id;
        if ( function_exists( 'as_has_scheduled_action' ) ) {
            return (bool) as_has_scheduled_action( self::MEETING_ARTIFACT_HOOK, [ $artifact_id ], self::GROUP );
        }
        return (bool) wp_next_scheduled( self::MEETING_ARTIFACT_HOOK, [ $artifact_id ] );
    }

    public static function cancel_meeting_artifact( $artifact_id ) {
        $artifact_id = (int) $artifact_id;
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::MEETING_ARTIFACT_HOOK, [ $artifact_id ], self::GROUP );
        }
        $timestamp = wp_next_scheduled( self::MEETING_ARTIFACT_HOOK, [ $artifact_id ] );
        if ( $timestamp ) wp_unschedule_event( $timestamp, self::MEETING_ARTIFACT_HOOK, [ $artifact_id ] );
        IARF_Meetings_Service::clear_artifact_job_state( $artifact_id );
    }

    /**
     * Removes an object's stored files, retrying while they cannot be deleted. After the last attempt
     * the row stays for `wp iarf-network-media remove-orphans --apply`.
     */
    public static function schedule_object_removal( $object_id, $attempt = 0, $delay = 0 ) {
        $object_id = (int) $object_id;
        if ( $object_id <= 0 ) return false;
        return self::schedule_unique( self::OBJECT_REMOVAL_HOOK, [ $object_id, max( 0, (int) $attempt ) ], max( 0, (int) $delay ) );
    }

    public static function process_object_removal( $object_id, $attempt = 0 ) {
        $object_id = (int) $object_id;
        $attempt = max( 0, (int) $attempt );
        if ( $object_id <= 0 || IARF_Media_Object_Removal::remove( $object_id ) ) return;

        if ( $attempt + 1 >= self::MAX_ATTEMPTS ) {
            error_log( sprintf( 'iarf-network: media object %d could not be removed after %d attempts.', $object_id, $attempt + 1 ) );
            return;
        }
        self::schedule_object_removal( $object_id, $attempt + 1, self::OBJECT_REMOVAL_DELAYS[ min( $attempt, count( self::OBJECT_REMOVAL_DELAYS ) - 1 ) ] );
    }

    public static function process_media_derivative( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        $reason = sanitize_key( (string) get_post_meta( $attachment_id, self::META_REASON, true ) );
        $attempt = max( 0, (int) get_post_meta( $attachment_id, self::META_ATTEMPT, true ) );
        $result = IARF_Media_Derivative_Service::process_attachment_job( (int) $attachment_id, (string) $reason, (int) $attempt );
        if ( ! is_array( $result ) || ( $result['status'] ?? '' ) !== 'failed' || ! empty( $result['permanent'] ) ) {
            delete_post_meta( $attachment_id, self::META_ATTEMPT );
            delete_post_meta( $attachment_id, self::META_REASON );
            return;
        }

        $next_attempt = (int) $attempt + 1;
        if ( $next_attempt >= self::MAX_ATTEMPTS ) return;
        $delays = [ 60, 300, 1800, 7200 ];
        self::schedule_media_derivative(
            (int) $attachment_id,
            'retry_' . sanitize_key( (string) $reason ),
            $next_attempt,
            $delays[ min( $next_attempt - 1, count( $delays ) - 1 ) ]
        );
    }

    public static function process_group_avatar( $group_id ) {
        $group_id = (int) $group_id;
        $reason = sanitize_key( (string) groups_get_groupmeta( $group_id, IARF_Group_Avatar_Derivative_Service::GROUPMETA_JOB_REASON, true ) );
        $attempt = max( 0, (int) groups_get_groupmeta( $group_id, IARF_Group_Avatar_Derivative_Service::GROUPMETA_JOB_ATTEMPT, true ) );
        $result = IARF_Group_Avatar_Derivative_Service::process_group_avatar_job( $group_id, $reason, $attempt );
        if ( ! is_array( $result ) || ( $result['status'] ?? '' ) !== 'failed' ) {
            groups_delete_groupmeta( $group_id, IARF_Group_Avatar_Derivative_Service::GROUPMETA_JOB_ATTEMPT );
            groups_delete_groupmeta( $group_id, IARF_Group_Avatar_Derivative_Service::GROUPMETA_JOB_REASON );
            return;
        }

        $next_attempt = $attempt + 1;
        if ( $next_attempt >= self::MAX_ATTEMPTS ) return;
        $delays = [ 60, 300, 1800, 7200 ];
        self::schedule_group_avatar(
            $group_id,
            'retry_' . $reason,
            $next_attempt,
            $delays[ min( $next_attempt - 1, count( $delays ) - 1 ) ]
        );
    }

    public static function process_user_avatar( $user_id ) {
        $user_id = (int) $user_id;
        $reason = sanitize_key( (string) get_user_meta( $user_id, IARF_User_Avatar_Media_Service::META_JOB_REASON, true ) );
        $attempt = max( 0, (int) get_user_meta( $user_id, IARF_User_Avatar_Media_Service::META_JOB_ATTEMPT, true ) );
        $result = IARF_User_Avatar_Media_Service::process_user_avatar_job( $user_id, $reason, $attempt );
        if ( ! is_array( $result ) || ( $result['status'] ?? '' ) !== 'failed' ) {
            delete_user_meta( $user_id, IARF_User_Avatar_Media_Service::META_JOB_ATTEMPT );
            delete_user_meta( $user_id, IARF_User_Avatar_Media_Service::META_JOB_REASON );
            return;
        }

        $next_attempt = $attempt + 1;
        if ( $next_attempt >= self::MAX_ATTEMPTS ) return;
        $delays = [ 60, 300, 1800, 7200 ];
        self::schedule_user_avatar(
            $user_id,
            'retry_' . $reason,
            $next_attempt,
            $delays[ min( $next_attempt - 1, count( $delays ) - 1 ) ]
        );
    }

    public static function process_meeting_artifact( $artifact_id ) {
        $artifact_id = (int) $artifact_id;
        $state = IARF_Meetings_Service::get_artifact_job_state( $artifact_id );
        $attempt = max( 0, (int) ( $state['attempt'] ?? 0 ) );
        $reason = sanitize_key( (string) ( $state['reason'] ?? '' ) );
        $result = IARF_Meetings_Service::process_artifact_job( $artifact_id, $reason, $attempt );
        if ( ! is_array( $result ) || ( $result['status'] ?? '' ) !== 'failed' ) {
            IARF_Meetings_Service::clear_artifact_job_state( $artifact_id );
            return;
        }

        $next_attempt = $attempt + 1;
        if ( $next_attempt >= self::MAX_ATTEMPTS ) return;
        $delays = [ 60, 300, 1800, 7200 ];
        self::schedule_meeting_artifact(
            $artifact_id,
            'retry_' . $reason,
            $next_attempt,
            $delays[ min( $next_attempt - 1, count( $delays ) - 1 ) ]
        );
    }

    private static function schedule_unique( $hook, $args, $delay, $allow_running = false ) {
        if ( ! $allow_running && function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
            return false;
        }
        if ( function_exists( 'as_schedule_single_action' ) ) {
            // Action Scheduler's unique flag is hook/group-wide and would collapse different entity IDs.
            return (bool) as_schedule_single_action( time() + $delay, $hook, $args, self::GROUP, false );
        }

        if ( ! wp_next_scheduled( $hook, $args ) ) {
            return (bool) wp_schedule_single_event( time() + max( 1, $delay ), $hook, $args );
        }
        return false;
    }
}
