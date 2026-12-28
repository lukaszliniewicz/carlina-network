<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/services/class-reminder-service.php';
require_once __DIR__ . '/../class-course-tags.php';

class IARF_LMS_Hooks {
    private const MAIN_FEED_VISIBILITY_MARKER = '_iarf_lms_main_feed_course_activity_visibility';
    private const MAIN_FEED_VISIBILITY_MARKER_VALUE = 'main_feed';
    private const COURSE_ACTIVITY_VISIBILITY_CLEANUP_PRIORITY = PHP_INT_MAX;

    private static $course_activity_visibility_scope = null;

    public static function init() {
        IARF_LMS_Reminder_Service::register_hooks();
        add_filter( 'bp_rest_activity_get_items_query_args', [__CLASS__, 'filter_course_activity'], 20, 2 );
        add_action( 'iarf_lms_check_reminders', [__CLASS__, 'check_reminders'] );
        add_action( 'iarf_async_course_notification', [__CLASS__, 'worker_course_notification'], 10, 3 );
        add_action( 'iarf_async_course_update_retry', [__CLASS__, 'worker_course_update'], 10, 3 );
        add_action( 'iarf_new_activity', [__CLASS__, 'trigger_course_activity_notification'] );

        add_action( 'wp_head', [__CLASS__, 'add_safari_youtube_referrer_meta'], 1 );
    }

    /**
     * Print a referrer policy for the whole page.
     *
     * YouTube refuses an embedded video, with error 153, when the request carries no referrer. A server
     * that sends a stricter Referrer-Policy, such as same-origin, leaves video embeds without one. Video
     * embeds from other plugins on the site rely on this tag too. A site that sets its own policy, or
     * that embeds no YouTube video, can switch the tag off with the iarf_network_print_referrer_meta filter.
     */
    public static function add_safari_youtube_referrer_meta() {
        /**
         * Controls whether the Network prints the referrer policy tag that YouTube embeds need.
         * Return false on a site that sets its own policy or embeds no YouTube video.
         */
        if ( ! apply_filters( 'iarf_network_print_referrer_meta', true ) ) return;
        echo '<meta name="referrer" content="strict-origin-when-cross-origin" />' . "\n";
    }

    public static function filter_course_activity( $args, $request ) {
        self::reset_course_activity_visibility_filters();

        $user_id = (int) get_current_user_id();
        $scope = $request->get_param( 'scope' );
        $primary_id = $request->get_param( 'primary_id' );

        if ( $user_id && empty( $scope ) && empty( $primary_id ) ) {
            global $wpdb;

            $courses_table = $wpdb->prefix . 'iarf_lms_courses';
            $enrollment_table = $wpdb->prefix . 'iarf_lms_enrollment';
            $is_authorized_site_admin = function_exists( 'user_can' )
                && user_can( $user_id, 'manage_options' )
                && class_exists( 'IARF_LMS_Access_Policy' )
                && IARF_LMS_Access_Policy::is_network_member( $user_id );

            if ( $is_authorized_site_admin ) {
                // The course policy lets an approved site admin manage every
                // existing course. Selecting from the course table keeps
                // orphaned enrollment rows and missing IDs out of this scope.
                $course_ids = $wpdb->get_col( "SELECT id FROM {$courses_table}" );
            } else {
                // Course staff read a published course's discussion in every
                // access mode (see can_read_discussion), so active staff rows
                // join managers and the enrolled in this scope. The staff arm
                // is omitted until its table exists, as elsewhere.
                $staff_clause = '';
                $staff_params = [];
                if ( class_exists( 'IARF_LMS_Course_Staff_Repository' ) ) {
                    $staff_repository = new IARF_LMS_Course_Staff_Repository();
                    if ( $staff_repository->is_available() ) {
                        $staff_table  = $wpdb->prefix . 'iarf_lms_course_staff';
                        $staff_clause = " UNION (SELECT cs.course_id FROM {$staff_table} cs INNER JOIN {$courses_table} c ON c.id = cs.course_id WHERE cs.user_id = %d AND cs.status = 'active' AND c.status IN ('published', 'archived') AND c.published_revision_id > 0)";
                        $staff_params = [ $user_id ];
                    }
                }
                $course_ids = $wpdb->get_col( $wpdb->prepare(
                    "(SELECT id FROM {$courses_table} WHERE COALESCE(NULLIF(manager_user_id, 0), instructor_id) = %d)
                    UNION
                    (SELECT e.course_id FROM {$enrollment_table} e
                     INNER JOIN {$courses_table} c ON c.id = e.course_id
                     WHERE e.user_id = %d AND e.status IN (%s, %s)){$staff_clause}",
                    $user_id,
                    $user_id,
                    'active',
                    'completed',
                    ...$staff_params
                ) );
            }

            $course_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $course_ids ) ) ) );
            sort( $course_ids, SORT_NUMERIC );

            $group_ids = [];
            if ( function_exists( 'groups_get_user_groups' ) ) {
                $user_groups = groups_get_user_groups( $user_id );
                if ( ! empty( $user_groups['groups'] ) ) {
                    $group_ids = array_values( array_unique( array_filter( array_map( 'absint', $user_groups['groups'] ) ) ) );
                    sort( $group_ids, SORT_NUMERIC );
                }
            }

            self::$course_activity_visibility_scope = [
                'course_tag_regex' => self::course_tag_regex_for_ids( $course_ids ),
                'denied_course_tag_regex' => self::denied_course_tag_regex_for_ids( $course_ids ),
                'group_ids' => $group_ids,
            ];

            $args['show_hidden'] = true;
            $args[self::MAIN_FEED_VISIBILITY_MARKER] = self::MAIN_FEED_VISIBILITY_MARKER_VALUE;
            add_filter( 'bp_activity_get_join_sql', [ __CLASS__, 'join_course_activity_groups' ], 10, 1 );
            add_filter( 'bp_activity_get_where_conditions', [ __CLASS__, 'filter_course_activity_where_conditions' ], 10, 1 );
            add_filter(
                'bp_activity_get',
                [ __CLASS__, 'clear_course_activity_visibility_after_main_feed' ],
                self::COURSE_ACTIVITY_VISIBILITY_CLEANUP_PRIORITY,
                2
            );
        }

        return $args;
    }

    private static function reset_course_activity_visibility_filters() {
        remove_filter( 'bp_activity_get_join_sql', [ __CLASS__, 'join_course_activity_groups' ], 10 );
        remove_filter( 'bp_activity_get_where_conditions', [ __CLASS__, 'filter_course_activity_where_conditions' ], 10 );
        remove_filter(
            'bp_activity_get',
            [ __CLASS__, 'clear_course_activity_visibility_after_main_feed' ],
            self::COURSE_ACTIVITY_VISIBILITY_CLEANUP_PRIORITY
        );
        self::$course_activity_visibility_scope = null;
    }

    public static function clear_course_activity_visibility_after_main_feed( $activities, $args ) {
        if (
            ! is_array( $args )
            || ! isset( $args[self::MAIN_FEED_VISIBILITY_MARKER] )
            || self::MAIN_FEED_VISIBILITY_MARKER_VALUE !== $args[self::MAIN_FEED_VISIBILITY_MARKER]
        ) {
            return $activities;
        }

        self::reset_course_activity_visibility_filters();
        return $activities;
    }

    private static function course_tag_regex_for_ids( array $course_ids ) {
        if ( empty( $course_ids ) ) return null;

        $alternatives = implode( '|', array_map( 'strval', $course_ids ) );
        return '(^|,)[[:space:]]*course-0*(' . $alternatives . ')[[:space:]]*(,|$)';
    }

    private static function denied_course_tag_regex_for_ids( array $course_ids ) {
        if ( empty( $course_ids ) ) {
            return '(^|,)[[:space:]]*course-[0-9]+[[:space:]]*(,|$)';
        }

        $alternatives = implode( '|', array_map( 'strval', $course_ids ) );
        return '(^|,)[[:space:]]*course-(?!0*(' . $alternatives . ')[[:space:]]*(,|$))[0-9]+[[:space:]]*(,|$)';
    }

    /**
     * Without the Groups component there is no groups table, so the feed reads no group rows at all.
     */
    private static function groups_component_active(): bool {
        return function_exists( 'bp_is_active' ) && bp_is_active( 'groups' );
    }

    public static function join_course_activity_groups( $join ) {
        if ( ! is_array( self::$course_activity_visibility_scope ) ) return $join;
        if ( ! self::groups_component_active() ) return $join;

        $bp = buddypress();
        $groups_table = $bp->groups->table_name;
        if ( strpos( $join, "JOIN {$groups_table} g" ) === false ) {
            global $wpdb;
            $join .= $wpdb->prepare(
                " LEFT JOIN {$groups_table} g ON ( a.item_id = g.id AND a.component = %s )",
                'groups'
            );
        }

        return $join;
    }

    public static function filter_course_activity_where_conditions( $where ) {
        if ( ! is_array( self::$course_activity_visibility_scope ) ) return $where;

        global $wpdb;
        $bp = buddypress();
        $meta_table = $bp->activity->table_name_meta;
        $scope = self::$course_activity_visibility_scope;

        $clauses = [];
        $clauses[] = $wpdb->prepare(
            '( a.component != %s AND a.hide_sitewide = %d )',
            'groups',
            0
        );

        // The first clause already keeps group rows out when the component is off; the group clause needs the join.
        if ( self::groups_component_active() ) {
            $group_membership = '1 = 0';
            if ( ! empty( $scope['group_ids'] ) ) {
                $group_placeholders = implode( ',', array_fill( 0, count( $scope['group_ids'] ), '%d' ) );
                $group_membership = $wpdb->prepare(
                    "a.item_id IN ({$group_placeholders})",
                    $scope['group_ids']
                );
            }
            $clauses[] = $wpdb->prepare(
                "( a.component = %s AND g.id IS NOT NULL AND ( ( g.status = %s AND a.hide_sitewide = %d ) OR {$group_membership} ) )",
                'groups',
                'public',
                0
            );
        }

        if ( null !== $scope['course_tag_regex'] ) {
            $clauses[] = $wpdb->prepare(
                "( a.hide_sitewide = %d AND a.component != %s AND EXISTS (
                    SELECT 1 FROM {$meta_table} course_tag_meta
                    WHERE course_tag_meta.activity_id = a.id
                      AND course_tag_meta.meta_key = %s
                      AND course_tag_meta.meta_value REGEXP %s
                ) )",
                1,
                'groups',
                'iarf_activity_tags',
                $scope['course_tag_regex']
            );
        }

        $course_access = $wpdb->prepare(
            "NOT EXISTS (
                SELECT 1 FROM {$meta_table} course_access_meta
                WHERE course_access_meta.activity_id = a.id
                  AND course_access_meta.meta_key = %s
                  AND course_access_meta.meta_value REGEXP %s
            )",
            'iarf_activity_tags',
            $scope['denied_course_tag_regex']
        );

        $where['iarf_lms_course_activity_visibility'] = '( ' . implode( ' OR ', $clauses ) . ' ) AND ' . $course_access;
        return $where;
    }

    public static function check_reminders() {
        $service = new IARF_LMS_Notification_Service();
        $service->process_reminders();
    }

    public static function worker_course_notification( $activity_id, $course_id, $attempt = 0 ) {
        $service = new IARF_LMS_Notification_Service();
        $service->notify_course_post( $activity_id, $course_id, $attempt );
    }

    public static function worker_course_update( $course_id, $events, $attempt = 0 ) {
        global $wpdb;
        $course = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            (int) $course_id
        ) );
        if ( ! $course || ! is_array( $events ) || empty( $events ) ) return;

        $service = new IARF_LMS_Notification_Service();
        $service->dispatch_course_update( $course, $events, $attempt );
    }

    public static function trigger_course_activity_notification( $activity_id ) {
        $course_ids = IARF_Course_Tags::course_ids( bp_activity_get_meta( $activity_id, 'iarf_activity_tags', true ) );
        if ( empty( $course_ids ) || ! class_exists( 'IARF_LMS_Access_Policy' ) ) return;

        $author_id = (int) ( new BP_Activity_Activity( (int) $activity_id ) )->user_id;
        global $wpdb;
        foreach ( $course_ids as $course_id ) {
            $course = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) );
            // Nobody is told of a post its author could not have posted to this course's discussion.
            if ( ! $course || ! IARF_LMS_Access_Policy::can_join_discussion( $course, $author_id ) ) continue;

            iarf_notification_schedule_action( 'iarf_async_course_notification', [ $activity_id, $course_id, 0 ], 2 );
        }
    }
}
