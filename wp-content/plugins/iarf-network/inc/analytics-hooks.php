<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 1. DAILY VISITS
 * Moved to explicit API endpoint /analytics/visit called by Frontend App.
 */

function iarf_analytics_update_user_last_activity( $user_id ) {
    if ( ! function_exists( 'bp_update_user_last_activity' ) ) return;
    $timestamp = function_exists( 'bp_core_current_time' )
        ? bp_core_current_time()
        : current_time( 'mysql', true );
    bp_update_user_last_activity( (int) $user_id, $timestamp );
}

/**
 * 2. REGISTRATIONS
 */
add_action( 'user_register', function( $user_id ) {
    iarf_record_metric( $user_id, 'registration' );
    iarf_log_event( $user_id, 'register', 0, ['method' => 'web'] );
});

/**
 * 3. LOGINS & LAST ACTIVE TRACKING
 */
add_action( 'wp_login', function( $user_login, $user ) {
    // Record Metric for Charts
    iarf_record_metric( $user->ID, 'login' );
    
    // Store Timestamp for User Directory Sorting
    update_user_meta( $user->ID, 'last_login', current_time( 'mysql' ) );
}, 10, 2 );

/**
 * 4. ACTIVITY POSTS
 */
add_action( 'bp_activity_add', function( $args ) {
    $user_id = $args['user_id'];
    $type = $args['type'];
    $component = $args['component'];

    // Whitelist all "Creation" events
    $creation_types = [
        'activity_update',      
        'new_course',           
        'new_scheduling_poll',  
        'iarf_poll',            
        'new_recommendation'    
    ];

    if ( in_array($type, $creation_types) ) {
        // 1. Record specific context metric
        if ( $component === 'groups' ) {
            iarf_record_metric( $user_id, 'post_group' );
        } else {
            iarf_record_metric( $user_id, 'post_global' );
        }
        
        // 2. Log Raw Event
        iarf_log_event( $user_id, 'post_created', 0, ['type' => $type, 'component' => $component] );

        // 3. Update Last Active
        iarf_analytics_update_user_last_activity( $user_id );
    } 
    elseif ( $type === 'activity_comment' ) {
        iarf_record_metric( $user_id, 'comment' );
        iarf_analytics_update_user_last_activity( $user_id );
    }
});

/**
 * 5. MESSAGE SENT
 */
add_action( 'messages_message_sent', function( $message ) {
    iarf_record_metric( $message->sender_id, 'message_sent' );
} );

/**
 * 6. ACTIVITY DELETION
 */
add_action( 'bp_activity_after_delete', function( $activity ) {
    if ( empty($activity->user_id) ) return;
    iarf_log_event( $activity->user_id, 'post_deleted', $activity->id, ['type' => $activity->type] );
} );

/**
 * 7. LMS ENROLLMENT
 */
add_action( 'iarf_lms_user_enrolled', function( $course_id, $user_id ) {
    iarf_record_metric( $user_id, 'course_enrollment' );
    iarf_log_event( $user_id, 'course_enrollment', $course_id );
}, 10, 2 );

/**
 * 8. LMS COMPLETION
 */
add_action( 'iarf_lms_syllabus_completed', function( $course_id, $syllabus_id, $user_id ) {
    iarf_record_metric( $user_id, 'lesson_complete' );
    iarf_log_event( $user_id, 'lesson_complete', $syllabus_id, ['course_id' => $course_id] );
}, 10, 3 );

/**
 * 9. USER DELETION CLEANUP
 */
add_action( 'delete_user', function( $user_id ) {
    global $wpdb;
    
    // 1. Remove from Daily Metrics
    $wpdb->delete( 
        $wpdb->prefix . 'iarf_analytics_daily', 
        [ 'user_id' => $user_id ] 
    );
    
    // 2. Remove from Raw Events
    $wpdb->delete( 
        $wpdb->prefix . 'iarf_analytics_events', 
        [ 'user_id' => $user_id ] 
    );
} );
