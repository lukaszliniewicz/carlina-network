<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['feed_actor'] = 7;
$GLOBALS['feed_filters'] = [];
$GLOBALS['feed_filter_accepted_args'] = [];
$GLOBALS['feed_groups'] = [
    10 => (object) [ 'id' => 10, 'status' => 'public' ],
    20 => (object) [ 'id' => 20, 'status' => 'private' ],
    30 => (object) [ 'id' => 30, 'status' => 'hidden' ],
];
$GLOBALS['feed_memberships'] = [ 7 => [ 20 ] ];
$GLOBALS['feed_admins'] = [ 99 => true ];
$GLOBALS['feed_network_members'] = [ 7 => true, 8 => true, 99 => true ];
$GLOBALS['feed_courses'] = [
    1 => (object) [ 'id' => 1, 'manager_user_id' => 0, 'instructor_id' => 40, 'status' => 'published' ],
    2 => (object) [ 'id' => 2, 'manager_user_id' => 50, 'instructor_id' => 50, 'status' => 'published' ],
    3 => (object) [ 'id' => 3, 'manager_user_id' => 7, 'instructor_id' => 0, 'status' => 'published' ],
    4 => (object) [ 'id' => 4, 'manager_user_id' => 50, 'instructor_id' => 50, 'status' => 'draft' ],
    10 => (object) [ 'id' => 10, 'manager_user_id' => 50, 'instructor_id' => 50, 'status' => 'published' ],
    100 => (object) [ 'id' => 100, 'manager_user_id' => 50, 'instructor_id' => 50, 'status' => 'published' ],
];
$GLOBALS['feed_staff_available'] = false;
$GLOBALS['feed_staff'] = [];
$GLOBALS['feed_enrollments'] = [
    [ 'course_id' => 1, 'user_id' => 7, 'status' => 'active' ],
    [ 'course_id' => 2, 'user_id' => 7, 'status' => 'completed' ],
    [ 'course_id' => 10, 'user_id' => 7, 'status' => 'pending' ],
    [ 'course_id' => 999, 'user_id' => 7, 'status' => 'active' ],
];
$GLOBALS['feed_courses_available'] = true;
$GLOBALS['feed_db_queries'] = [];
$GLOBALS['feed_bp'] = (object) [
    'groups' => (object) [ 'table_name' => 'wp_bp_groups' ],
    'activity' => (object) [ 'table_name_meta' => 'wp_bp_activity_meta' ],
];

final class FeedVisibilityRequest {
    public function __construct( private array $params = [] ) {}
    public function get_param( string $name ) { return $this->params[ $name ] ?? null; }
}

final class FeedVisibilityDatabase {
    public string $prefix = 'wp_';
    public array $prepared_queries = [];
    public array $course_queries = [];

    public function prepare( $query, ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        $prepared = preg_replace_callback(
            '/%[dsf]/',
            function ( array $match ) use ( &$index, $args ): string {
                $value = $args[ $index++ ] ?? null;
                if ( '%d' === $match[0] ) return (string) (int) $value;
                if ( '%f' === $match[0] ) return (string) (float) $value;
                return "'" . str_replace( "'", "''", (string) $value ) . "'";
            },
            (string) $query
        );
        $this->prepared_queries[] = $prepared;
        return $prepared;
    }

    public function get_col( $query ): array {
        $query = (string) $query;
        $this->course_queries[] = $query;
        $GLOBALS['feed_db_queries'][] = $query;
        if ( ! $GLOBALS['feed_courses_available'] ) return [];

        if ( preg_match( '/^SELECT id FROM wp_iarf_lms_courses$/', $query ) ) {
            return array_map( 'strval', array_keys( $GLOBALS['feed_courses'] ) );
        }

        $manager_user_id = 0;
        $enrollment_user_id = 0;
        preg_match( '/COALESCE\(NULLIF\(manager_user_id, 0\), instructor_id\) = (\d+)/', $query, $manager_match );
        preg_match( '/e\.user_id = (\d+)/', $query, $enrollment_match );
        if ( isset( $manager_match[1] ) ) $manager_user_id = (int) $manager_match[1];
        if ( isset( $enrollment_match[1] ) ) $enrollment_user_id = (int) $enrollment_match[1];

        $ids = [];
        foreach ( $GLOBALS['feed_courses'] as $course ) {
            $manager = (int) $course->manager_user_id > 0
                ? (int) $course->manager_user_id
                : (int) $course->instructor_id;
            if ( $manager_user_id > 0 && $manager === $manager_user_id ) $ids[] = (int) $course->id;
        }
        foreach ( $GLOBALS['feed_enrollments'] as $enrollment ) {
            if (
                (int) $enrollment['user_id'] === $enrollment_user_id
                && in_array( $enrollment['status'], [ 'active', 'completed' ], true )
                && isset( $GLOBALS['feed_courses'][ (int) $enrollment['course_id'] ] )
            ) {
                $ids[] = (int) $enrollment['course_id'];
            }
        }
        $staff_user_id = 0;
        preg_match( '/cs\.user_id = (\d+)/', $query, $staff_match );
        if ( isset( $staff_match[1] ) ) $staff_user_id = (int) $staff_match[1];
        foreach ( $GLOBALS['feed_staff'] as $staff_row ) {
            $staff_course = $GLOBALS['feed_courses'][ (int) $staff_row['course_id'] ] ?? null;
            if (
                $staff_user_id > 0
                && (int) $staff_row['user_id'] === $staff_user_id
                && 'active' === $staff_row['status']
                && $staff_course
                && in_array( $staff_course->status ?? 'published', [ 'published', 'archived' ], true )
            ) {
                $ids[] = (int) $staff_row['course_id'];
            }
        }

        return array_map( 'strval', array_values( array_unique( $ids ) ) );
    }
}
$GLOBALS['wpdb'] = new FeedVisibilityDatabase();

final class IARF_LMS_Course_Staff_Repository {
    public function is_available(): bool { return ! empty( $GLOBALS['feed_staff_available'] ); }
}

final class IARF_LMS_Access_Policy {
    public static function is_network_member( $user_id ): bool {
        return ! empty( $GLOBALS['feed_network_members'][ (int) $user_id ] );
    }
}

function absint( $value ): int { return abs( (int) $value ); }
function esc_sql( $value ): string { return str_replace( "'", "\\'", (string) $value ); }
function get_current_user_id(): int { return (int) $GLOBALS['feed_actor']; }
function user_can( $user_id, $capability ): bool { return ! empty( $GLOBALS['feed_admins'][ (int) $user_id ] ); }
function buddypress(): object { return $GLOBALS['feed_bp']; }
function groups_get_user_groups( $user_id ): array {
    return [ 'groups' => $GLOBALS['feed_memberships'][ (int) $user_id ] ?? [] ];
}
function add_filter( $name, $callback, $priority = 10, $accepted_args = 1 ): bool {
    $GLOBALS['feed_filters'][ $name ][ $priority ] ??= [];
    foreach ( $GLOBALS['feed_filters'][ $name ][ $priority ] as $registered ) {
        if ( $registered === $callback ) return true;
    }
    $GLOBALS['feed_filters'][ $name ][ $priority ][] = $callback;
    $GLOBALS['feed_filter_accepted_args'][ $name ][ $priority ][] = (int) $accepted_args;
    return true;
}
function remove_filter( $name, $callback, $priority = 10 ): bool {
    if ( empty( $GLOBALS['feed_filters'][ $name ][ $priority ] ) ) return false;
    foreach ( $GLOBALS['feed_filters'][ $name ][ $priority ] as $index => $registered ) {
        if ( $registered === $callback ) {
            unset( $GLOBALS['feed_filters'][ $name ][ $priority ][ $index ] );
            unset( $GLOBALS['feed_filter_accepted_args'][ $name ][ $priority ][ $index ] );
            $GLOBALS['feed_filters'][ $name ][ $priority ] = array_values( $GLOBALS['feed_filters'][ $name ][ $priority ] );
            $GLOBALS['feed_filter_accepted_args'][ $name ][ $priority ] = array_values( $GLOBALS['feed_filter_accepted_args'][ $name ][ $priority ] );
            return true;
        }
    }
    return false;
}
function feed_apply_filters( string $name, $value, ...$args ) {
    $priorities = $GLOBALS['feed_filters'][ $name ] ?? [];
    ksort( $priorities );
    foreach ( $priorities as $priority => $callbacks ) {
        $accepted_args = $GLOBALS['feed_filter_accepted_args'][ $name ][ $priority ] ?? [];
        foreach ( $callbacks as $index => $callback ) {
            $extra_args = array_slice( $args, 0, max( 0, ( $accepted_args[ $index ] ?? 1 ) - 1 ) );
            $value = $callback( $value, ...$extra_args );
        }
    }
    return $value;
}

function bp_is_active( $component ) {
    return 'groups' === $component;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-hooks.php';

function feed_assert( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}

function feed_filter_count( string $name ): int {
    $count = 0;
    foreach ( $GLOBALS['feed_filters'][ $name ] ?? [] as $callbacks ) $count += count( $callbacks );
    return $count;
}

function feed_query( int $actor, array $params = [], array $args = [] ): array {
    $GLOBALS['feed_actor'] = $actor;
    $args = IARF_LMS_Hooks::filter_course_activity( $args, new FeedVisibilityRequest( $params ) );
    $join = feed_apply_filters( 'bp_activity_get_join_sql', ' FROM wp_bp_activity a' );
    $where = feed_apply_filters( 'bp_activity_get_where_conditions', [] );
    return [ 'args' => $args, 'join' => $join, 'where' => $where ];
}

function feed_regex_from_sql( string $sql, string $alias ): ?string {
    $pattern = '/' . preg_quote( $alias, '/' ) . '\.meta_value REGEXP \'([^\']*)\'/';
    return preg_match( $pattern, $sql, $match ) ? $match[1] : null;
}

function feed_assert_query_shape( array $query, bool $require_course_arm = true ): string {
    $where = $query['where']['iarf_lms_course_activity_visibility'] ?? $query['where']['custom_visibility'] ?? '';
    feed_assert( str_contains( $query['join'], 'LEFT JOIN wp_bp_groups g' ), 'The named join callback uses the BuddyPress group table.' );
    feed_assert( str_contains( $query['join'], 'a.component = \'groups\'' ), 'The group join is constrained to group activity.' );
    feed_assert( str_contains( $where, "a.component != 'groups' AND a.hide_sitewide = 0" ), 'Public non-group activity remains in the admission union.' );
    feed_assert( str_contains( $where, "g.status = 'public' AND a.hide_sitewide = 0" ), 'The public-group arm requires sitewide visibility.' );
    feed_assert( str_contains( $where, 'g.id IS NOT NULL' ), 'Group admission requires a real group row.' );
    feed_assert( str_contains( $where, 'a.item_id IN (' ) || str_contains( $where, 'OR 1 = 0' ), 'Explicit member group IDs remain an admission arm, with an always-false arm when no groups are available.' );
    $has_course_arm = str_contains( $where, "a.hide_sitewide = 1 AND a.component != 'groups' AND EXISTS" );
    feed_assert( $require_course_arm ? $has_course_arm : ! $has_course_arm, 'The hidden-course arm exists only when accessible course IDs are available and cannot admit group activity.' );
    feed_assert( str_contains( $where, 'course_access_meta.meta_value REGEXP' ), 'Every numeric course tag is checked conjunctively.' );
    feed_assert( str_contains( $where, 'NOT EXISTS' ), 'A disallowed numeric course tag excludes the row.' );
    feed_assert( ! str_contains( $where, 'LIKE' ), 'Course tags use whole-token regular expressions.' );

    $denied_regex = feed_regex_from_sql( $where, 'course_access_meta' );
    feed_assert( null !== $denied_regex, 'The query has an executable course denial regex.' );
    return $where;
}

/** Execute the emitted admission predicate over fixture rows using its SQL regexes and group ID list. */
function feed_admits( array $query, array $row ): bool {
    $where = $query['where']['iarf_lms_course_activity_visibility'] ?? $query['where']['custom_visibility'] ?? '';
    if ( '' === $where ) return false;

    $denied_regex = feed_regex_from_sql( $where, 'course_access_meta' );
    $tags = (string) ( $row['tags'] ?? '' );
    if ( null !== $denied_regex && preg_match( '~' . $denied_regex . '~', $tags ) === 1 ) return false;

    $group_ids = [];
    if ( preg_match( '/a\.item_id IN \(([^)]*)\)/', $where, $group_match ) ) {
        preg_match_all( '/\d+/', $group_match[1], $id_matches );
        $group_ids = array_map( 'intval', $id_matches[0] );
    }

    $component = (string) ( $row['component'] ?? 'activity' );
    $hidden = ! empty( $row['hide_sitewide'] );
    $admitted = $component !== 'groups' && ! $hidden;

    if ( $component === 'groups' && str_contains( $query['join'], 'LEFT JOIN wp_bp_groups g' ) ) {
        $group_id = (int) ( $row['item_id'] ?? 0 );
        $group = $GLOBALS['feed_groups'][ $group_id ] ?? null;
        if ( $group && str_contains( $where, 'g.id IS NOT NULL' ) ) {
            $public_group_arm = str_contains( $where, "g.status = 'public' AND a.hide_sitewide = 0" )
                && $group->status === 'public'
                && ! $hidden;
            $member_group_arm = str_contains( $where, 'a.item_id IN (' ) && in_array( $group_id, $group_ids, true );
            $admitted = $public_group_arm || $member_group_arm;
        }
    }

    $course_regex = feed_regex_from_sql( $where, 'course_tag_meta' );
    if (
        ! $admitted
        && $component !== 'groups'
        && $hidden
        && null !== $course_regex
        && str_contains( $where, "a.hide_sitewide = 1 AND a.component != 'groups' AND EXISTS" )
        && preg_match( '~' . $course_regex . '~', $tags ) === 1
    ) {
        $admitted = true;
    }

    return $admitted;
}

function feed_row( string $component = 'activity', bool $hidden = false, int $group_id = 0, string $tags = '' ): array {
    return [ 'component' => $component, 'hide_sitewide' => $hidden ? 1 : 0, 'item_id' => $group_id, 'tags' => $tags ];
}

$query = feed_query( 7 );
feed_assert( $query['args']['show_hidden'] === true, 'The unscoped feed may query hidden rows for the visibility predicate.' );
feed_assert(
    ( $query['args']['_iarf_lms_main_feed_course_activity_visibility'] ?? null ) === 'main_feed',
    'The main feed args carry a unique marker for result-filter cleanup.'
);
feed_assert( feed_filter_count( 'bp_activity_get_join_sql' ) === 1, 'Exactly one named group join callback is installed.' );
feed_assert( feed_filter_count( 'bp_activity_get_where_conditions' ) === 1, 'Exactly one named visibility callback is installed.' );
feed_assert( feed_filter_count( 'bp_activity_get' ) === 1, 'One named result cleanup callback is installed.' );
feed_assert(
    $GLOBALS['feed_filters']['bp_activity_get'][PHP_INT_MAX][0] === [ IARF_LMS_Hooks::class, 'clear_course_activity_visibility_after_main_feed' ],
    'Result cleanup uses a named callback at a late priority.'
);
feed_assert(
    $GLOBALS['feed_filter_accepted_args']['bp_activity_get'][PHP_INT_MAX][0] === 2,
    'Result cleanup receives both the activity result and parsed arguments.'
);
$where = feed_assert_query_shape( $query );
feed_assert( $GLOBALS['feed_filters']['bp_activity_get_join_sql'][10][0] === [ IARF_LMS_Hooks::class, 'join_course_activity_groups' ], 'The group callback is named and replaceable.' );
$course_regex = feed_regex_from_sql( $where, 'course_tag_meta' );
feed_assert( null !== $course_regex && preg_match( '~' . $course_regex . '~', ' kind:note, course-0001 ,course-2  ' ) === 1, 'Allowed IDs match comma-delimited tokens with whitespace and leading zeros.' );
feed_assert( null !== $course_regex && preg_match( '~' . $course_regex . '~', 'course-10' ) === 0, 'Course 1 does not match course 10.' );
feed_assert( null !== $course_regex && preg_match( '~' . $course_regex . '~', 'course-100' ) === 0, 'Course 1 does not match course 100.' );

feed_assert( feed_admits( $query, feed_row() ), 'Public non-group activity remains visible.' );
feed_assert( ! feed_admits( $query, feed_row( 'activity', true ) ), 'Hidden non-course non-group activity remains excluded.' );
feed_assert( feed_admits( $query, feed_row( 'activity', false, 0, 'course-1' ) ), 'Public activity with an allowed course tag remains visible.' );
feed_assert( ! feed_admits( $query, feed_row( 'activity', false, 0, 'course-10' ) ), 'A disallowed course tag excludes otherwise public activity.' );
feed_assert( ! feed_admits( $query, feed_row( 'activity', false, 0, 'course-100' ) ), 'A course-100 tag cannot pass through the course-1 substring.' );
feed_assert( feed_admits( $query, feed_row( 'activity', false, 0, 'type:discussion, course-1 ,course-2' ) ), 'Multiple allowed course tags are admitted.' );
feed_assert( ! feed_admits( $query, feed_row( 'activity', false, 0, 'course-1,course-10' ) ), 'A mixed allowed and disallowed tag set is denied.' );
feed_assert( ! feed_admits( $query, feed_row( 'activity', false, 0, 'course-1,course-999' ) ), 'A missing course ID denies a row with multiple course tags.' );
feed_assert( feed_admits( $query, feed_row( 'activity', false, 0, 'not-course-10-extra' ) ), 'Partial non-token text does not become a course access tag.' );
feed_assert( feed_admits( $query, feed_row( 'activity', true, 0, 'course-0001' ) ), 'An enrolled member sees a hidden discussion with a zero-padded course ID.' );
feed_assert( ! feed_admits( $query, feed_row( 'activity', true, 0, 'course-10' ) ), 'A pending enrollment does not admit hidden course activity.' );
feed_assert( ! feed_admits( $query, feed_row( 'activity', true, 0, 'course-999' ) ), 'An orphan course ID is denied.' );
feed_assert( feed_admits( $query, feed_row( 'activity', true, 0, 'course-1, course-2' ) ), 'Active and completed enrollments both contribute to multi-course access.' );
feed_assert( ! feed_admits( $query, feed_row( 'activity', true, 0, 'course-1, course-10' ) ), 'One disallowed course denies a hidden multi-course discussion.' );
feed_assert( feed_admits( $query, feed_row( 'activity', true, 0, 'course-3' ) ), 'A managed course is included in the ordinary viewer scope.' );

feed_assert( feed_admits( $query, feed_row( 'groups', false, 10 ) ), 'Public group activity remains visible.' );
feed_assert( ! feed_admits( $query, feed_row( 'groups', true, 10 ) ), 'Site-hidden public group activity is not admitted by the public-group arm.' );
feed_assert( feed_admits( $query, feed_row( 'groups', true, 20 ) ), 'Explicit members retain access to hidden private-group activity.' );
feed_assert( ! feed_admits( $query, feed_row( 'groups', true, 30 ) ), 'An unrelated hidden group remains private.' );
feed_assert( feed_admits( $query, feed_row( 'groups', true, 20, 'course-1' ) ), 'An explicit group member may see a mixed group/course row when both scopes allow it.' );
feed_assert( ! feed_admits( $query, feed_row( 'groups', true, 20, 'course-1,course-10' ) ), 'Group membership cannot bypass a disallowed course tag.' );
feed_assert( ! feed_admits( $query, feed_row( 'groups', true, 30, 'course-1' ) ), 'A course tag cannot bypass a private group membership boundary.' );

$unmatched_result = (object) [ 'items' => [ 1, 2 ] ];
$unmatched_args = [ 'page' => 2 ];
feed_assert(
    feed_apply_filters( 'bp_activity_get', $unmatched_result, $unmatched_args ) === $unmatched_result,
    'An unrelated activity result passes through unchanged.'
);
feed_assert( feed_filter_count( 'bp_activity_get_join_sql' ) === 1, 'An unmatched result leaves the main feed SQL scope active.' );
feed_assert( feed_filter_count( 'bp_activity_get_where_conditions' ) === 1, 'An unmatched result leaves the visibility scope active.' );
feed_assert( feed_filter_count( 'bp_activity_get' ) === 1, 'An unmatched result leaves the cleanup callback installed.' );
feed_assert(
    str_contains( feed_apply_filters( 'bp_activity_get_join_sql', ' FROM wp_bp_activity a' ), 'LEFT JOIN wp_bp_groups g' ),
    'An unmatched result does not clear the active SQL scope.'
);

$main_feed_result = (object) [ 'items' => [ 'main', 'feed' ] ];
feed_assert(
    feed_apply_filters( 'bp_activity_get', $main_feed_result, $query['args'] ) === $main_feed_result,
    'The matching main-feed result passes through unchanged.'
);
feed_assert( feed_filter_count( 'bp_activity_get_join_sql' ) === 0, 'The matching result removes the group join callback.' );
feed_assert( feed_filter_count( 'bp_activity_get_where_conditions' ) === 0, 'The matching result removes the visibility callback.' );
feed_assert( feed_filter_count( 'bp_activity_get' ) === 0, 'The matching result removes its cleanup callback.' );
$unrelated_join = ' FROM wp_bp_activity unrelated';
$unrelated_where = [ 'unrelated_condition' => 'a.user_id = 123' ];
feed_assert(
    IARF_LMS_Hooks::join_course_activity_groups( $unrelated_join ) === $unrelated_join,
    'The matching result also clears the stored join scope.'
);
feed_assert(
    IARF_LMS_Hooks::filter_course_activity_where_conditions( $unrelated_where ) === $unrelated_where,
    'The matching result also clears the stored visibility scope.'
);
feed_assert(
    feed_apply_filters( 'bp_activity_get_join_sql', $unrelated_join ) === $unrelated_join,
    'A later unrelated BuddyPress query receives its original join.'
);
feed_assert(
    feed_apply_filters( 'bp_activity_get_where_conditions', $unrelated_where ) === $unrelated_where,
    'A later unrelated BuddyPress query receives its original conditions.'
);

$actor_eight_query = feed_query( 8 );
feed_assert( feed_filter_count( 'bp_activity_get_join_sql' ) === 1, 'Repeated feed requests replace rather than stack the join callback.' );
feed_assert( feed_filter_count( 'bp_activity_get_where_conditions' ) === 1, 'Repeated feed requests replace rather than stack the visibility callback.' );
feed_assert( feed_filter_count( 'bp_activity_get' ) === 1, 'Repeated feed requests replace rather than stack the result cleanup callback.' );
feed_assert( ! feed_admits( $actor_eight_query, feed_row( 'activity', true, 0, 'course-1' ) ), 'An actor with no enrollments receives no prior actor course scope.' );
feed_assert( ! feed_admits( $actor_eight_query, feed_row( 'groups', true, 20 ) ), 'An actor change replaces prior group membership scope.' );
feed_assert( feed_admits( $actor_eight_query, feed_row() ), 'An actor without enrollments still sees public activity.' );

$bypass_args = [ 'show_hidden' => false, 'page' => 4 ];
$bypass = feed_query( 8, [ 'scope' => 'mentions' ], $bypass_args );
feed_assert( $bypass['args'] === $bypass_args, 'A scoped request keeps its original query arguments.' );
feed_assert( feed_filter_count( 'bp_activity_get_join_sql' ) === 0, 'A scoped bypass removes the previous join callback.' );
feed_assert( feed_filter_count( 'bp_activity_get_where_conditions' ) === 0, 'A scoped bypass clears the previous visibility callback and actor scope.' );
feed_assert( feed_filter_count( 'bp_activity_get' ) === 0, 'A scoped bypass removes the previous result cleanup callback.' );
feed_assert( ! str_contains( $bypass['join'], 'wp_bp_groups g' ), 'A scoped bypass does not alter the unrelated query join.' );
feed_assert( $bypass['where'] === [], 'A scoped bypass does not alter the unrelated query conditions.' );

$primary_bypass = feed_query( 7, [ 'primary_id' => 123 ], $bypass_args );
feed_assert( $primary_bypass['args'] === $bypass_args, 'A primary-item request also bypasses course feed filters.' );
feed_assert( feed_filter_count( 'bp_activity_get_where_conditions' ) === 0, 'Primary-item bypass leaves no previous actor callback installed.' );
feed_assert( feed_filter_count( 'bp_activity_get' ) === 0, 'Primary-item bypass leaves no result cleanup callback installed.' );

$admin_query = feed_query( 99 );
$admin_where = feed_assert_query_shape( $admin_query );
feed_assert( count( $GLOBALS['wpdb']->course_queries ) > 0, 'Course scope queries were captured by the SQL double.' );
feed_assert( $GLOBALS['wpdb']->course_queries[ count( $GLOBALS['wpdb']->course_queries ) - 1 ] === 'SELECT id FROM wp_iarf_lms_courses', 'An approved site admin receives IDs from existing courses.' );
feed_assert( feed_admits( $admin_query, feed_row( 'activity', true, 0, 'course-10' ) ), 'An approved site admin can see hidden activity in an existing course.' );
feed_assert( feed_admits( $admin_query, feed_row( 'activity', true, 0, 'course-100' ) ), 'An approved site admin can see course 100 with exact token matching.' );
feed_assert( ! feed_admits( $admin_query, feed_row( 'activity', true, 0, 'course-999' ) ), 'An admin still cannot authorize an orphan course ID.' );
feed_assert( ! feed_admits( $admin_query, feed_row( 'activity', true, 0, 'course-10,course-999' ) ), 'An admin needs access to every course tag on a row.' );

$GLOBALS['feed_network_members'][99] = false;
$pending_admin_query = feed_query( 99 );
feed_assert( $GLOBALS['wpdb']->course_queries[ count( $GLOBALS['wpdb']->course_queries ) - 1 ] !== 'SELECT id FROM wp_iarf_lms_courses', 'A pending site admin does not receive the all-courses scope.' );
feed_assert( ! feed_admits( $pending_admin_query, feed_row( 'activity', true, 0, 'course-10' ) ), 'The course policy membership gate still applies to administrators.' );

$GLOBALS['feed_courses_available'] = false;
$unavailable_courses_query = feed_query( 8 );
$unavailable_where = feed_assert_query_shape( $unavailable_courses_query, false );
feed_assert( null === feed_regex_from_sql( $unavailable_where, 'course_tag_meta' ), 'Unavailable course IDs produce no hidden-course admission arm.' );
$deny_all_regex = feed_regex_from_sql( $unavailable_where, 'course_access_meta' );
feed_assert( null !== $deny_all_regex && preg_match( '~' . $deny_all_regex . '~', 'course-1, course-999' ) === 1, 'With no allowed IDs, every numeric course tag is denied.' );
feed_assert( ! feed_admits( $unavailable_courses_query, feed_row( 'activity', false, 0, 'course-1' ) ), 'Unavailable course data denies tagged activity even when the non-course arm is public.' );
$GLOBALS['feed_courses_available'] = true;

// Course-owner decision (14 Dec 2026): an active staff row of any role admits
// that published course's hidden discussion posts in the main feed, matching
// can_read_discussion. The arm is omitted while the staff table is unavailable.
$GLOBALS['feed_staff'] = [
    [ 'course_id' => 10, 'user_id' => 8, 'status' => 'active', 'role' => 'analyst' ],
    [ 'course_id' => 100, 'user_id' => 8, 'status' => 'active', 'role' => 'teaching_assistant' ],
    [ 'course_id' => 3, 'user_id' => 8, 'status' => 'inactive', 'role' => 'grader' ],
    [ 'course_id' => 4, 'user_id' => 8, 'status' => 'active', 'role' => 'grader' ],
];
$GLOBALS['feed_staff_available'] = false;
$staff_unavailable_query = feed_query( 8 );
$course_queries = $GLOBALS['wpdb']->course_queries;
$last_course_query = end( $course_queries );
feed_assert( ! str_contains( (string) $last_course_query, 'iarf_lms_course_staff' ), 'No staff arm is emitted while the staff table is unavailable.' );
feed_assert( ! feed_admits( $staff_unavailable_query, feed_row( 'activity', true, 0, 'course-10' ) ), 'A staff row alone admits nothing while its table is unavailable.' );

$GLOBALS['feed_staff_available'] = true;
$staff_query = feed_query( 8 );
$course_queries = $GLOBALS['wpdb']->course_queries;
$last_course_query = end( $course_queries );
feed_assert( str_contains( (string) $last_course_query, 'iarf_lms_course_staff' ), 'The staff arm selects from the course staff table.' );
feed_assert( str_contains( (string) $last_course_query, "cs.status = 'active'" ), 'The staff arm requires an active staff row.' );
feed_assert( str_contains( (string) $last_course_query, "'published', 'archived'" ), 'The staff arm is limited to published-lifecycle courses.' );
feed_assert( feed_admits( $staff_query, feed_row( 'activity', true, 0, 'course-10' ) ), 'An analyst staff row admits hidden discussion posts in the main feed.' );
feed_assert( feed_admits( $staff_query, feed_row( 'activity', true, 0, 'course-100' ) ), 'A teaching assistant staff row admits hidden discussion posts in the main feed.' );
feed_assert( ! feed_admits( $staff_query, feed_row( 'activity', true, 0, 'course-3' ) ), 'An inactive staff row admits nothing.' );
feed_assert( ! feed_admits( $staff_query, feed_row( 'activity', true, 0, 'course-4' ) ), 'A staff row on a draft course admits nothing.' );
feed_assert( ! feed_admits( $staff_query, feed_row( 'activity', true, 0, 'course-1' ) ), 'A course without a staff row remains denied.' );

$GLOBALS['feed_staff'] = array_values( array_filter(
    $GLOBALS['feed_staff'],
    static fn( array $staff_row ): bool => 10 !== (int) $staff_row['course_id']
) );
$removed_staff_query = feed_query( 8 );
feed_assert( ! feed_admits( $removed_staff_query, feed_row( 'activity', true, 0, 'course-10' ) ), 'A former staff member loses main-feed discussion access.' );
feed_assert( feed_admits( $removed_staff_query, feed_row( 'activity', true, 0, 'course-100' ) ), 'Other staff rows are unaffected by one row removal.' );

echo "Main feed visibility query tests passed.\n";
