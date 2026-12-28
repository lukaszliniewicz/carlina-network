<?php
/**
 * Activity Core - Custom Activity Types Registration
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/activity-share-core.php';

/**
 * Register Custom Activity Types
 * In BuddyPress, "Types" are registered as "Actions".
 */
function iarf_register_activity_types() {
    
    $component_id = 'iarf_rich_media';

    // 1. Scheduling Poll
    bp_activity_set_action(
        'groups',
        'new_scheduling_poll',
        __( 'Created a scheduling poll in a group', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Scheduling Polls', 'iarf-network' ),
        array( 'activity', 'groups', 'member' )
    );

    bp_activity_set_action(
        'activity',
        'new_scheduling_poll',
        __( 'Created a scheduling poll', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Scheduling Polls', 'iarf-network' ),
        array( 'activity', 'member' )
    );

    // 1b. Group and sitewide poll
    bp_activity_set_action(
        'groups',
        'iarf_poll',
        __( 'Posted a poll in a group', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Polls', 'iarf-network' ),
        array( 'activity', 'groups', 'member' )
    );

    bp_activity_set_action(
        'activity',
        'iarf_poll',
        __( 'Posted a poll', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Polls', 'iarf-network' ),
        array( 'activity', 'member' )
    );

    // 2. LMS Course Created
    bp_activity_set_action(
        $component_id,
        'new_course',
        __( 'Published a new course', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Courses', 'iarf-network' ),
        array( 'activity', 'groups', 'member' )
    );

    // 3. LMS Session Added
    bp_activity_set_action(
        $component_id,
        'new_session',
        __( 'Added a course session', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Course Updates', 'iarf-network' ),
        array( 'activity', 'groups', 'member' )
    );

    // LMS recording revision
    bp_activity_set_action(
        $component_id,
        'course_recording_added',
        __( 'Added a course recording', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Course Recording Updates', 'iarf-network' ),
        array( 'activity', 'groups', 'member' )
    );

    bp_activity_set_action(
        'activity',
        'new_recommendation',
        __( 'Recommended a resource', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Recommendations', 'iarf-network' ),
        array( 'activity', 'groups', 'member' )
    );

    // 4. Activity Share
    bp_activity_set_action(
        'activity',
        'activity_share',
        __( 'Shared a post', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Shared Posts', 'iarf-network' ),
        array( 'activity', 'groups', 'member' )
    );

    // 5. Group Meeting
    bp_activity_set_action(
        'groups',
        'new_group_meeting',
        __( 'Created a group meeting', 'iarf-network' ),
        'iarf_format_activity_action_fallback',
        __( 'Meetings', 'iarf-network' ),
        array( 'activity', 'groups', 'member' )
    );
}
add_action( 'bp_register_activity_actions', 'iarf_register_activity_types' );

/**
 * Fallback string for RSS feeds and legacy views
 */
function iarf_format_activity_action_fallback( $action, $activity ) {
    $user_link = function_exists('bp_core_get_userlink') 
        ? bp_core_get_userlink( $activity->user_id ) 
        : 'User ' . $activity->user_id;
    
    switch ( $activity->type ) {
        case 'new_scheduling_poll':
            /* translators: %s: member display name link. */
            return sprintf( __( '%s created a new scheduling poll.', 'iarf-network' ), $user_link );
        case 'new_course':
            if ( empty( $activity->user_id ) ) {
                /* translators: %s: short name of the organisation. */
                return sprintf( _x( '%s published a new course.', 'by the organisation', 'iarf-network' ), esc_html( iarf_network_short_name() ) );
            }
            /* translators: %s: member display name link. */
            return sprintf( __( '%s published a new course.', 'iarf-network' ), $user_link );
        case 'new_session':
            /* translators: %s: member display name link. */
            return sprintf( __( '%s added a new session.', 'iarf-network' ), $user_link );
        case 'course_recording_added':
            /* translators: %s: member display name link. */
            return sprintf( __( '%s added a course recording.', 'iarf-network' ), $user_link );
        case 'new_recommendation':
            /* translators: %s: member display name link. */
            return sprintf( __( '%s recommended a resource.', 'iarf-network' ), $user_link );
        case 'activity_share':
            /* translators: %s: member display name link. */
            return iarf_activity_share_action( $activity ) ?: sprintf( __( '%s shared a post.', 'iarf-network' ), $user_link );
        case 'new_group_meeting':
            /* translators: %s: member display name link. */
            return sprintf( __( '%s created a new group meeting.', 'iarf-network' ), $user_link );
        case 'iarf_poll':
            /* translators: %s: member display name link. */
            return sprintf( __( '%s posted a poll.', 'iarf-network' ), $user_link );
        default:
            /* translators: %s: member display name link. */
            return sprintf( __( '%s posted an update.', 'iarf-network' ), $user_link );
    }
}
