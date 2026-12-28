<?php

declare(strict_types=1);

// A course tag names a course only as a whole tag ("course-12"). The course notification and the mention of
// course participants must follow the same rule as the permission check: "xcourse-12", "my-course-12-notes"
// and "course-123" are not "course-12", and a notification goes out only for courses the author may join.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function add_action( mixed ...$args ): void {}
function add_filter( mixed ...$args ): void {}
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function user_can( mixed $user, string $capability ): bool { return false; }
function current_user_can( string $capability ): bool { return false; }
function is_super_admin( mixed $user_id = null ): bool { return false; }
function get_current_user_id(): int { return 0; }
function bp_core_get_user_displayname( int $user_id ): string { return 'Member ' . $user_id; }
function bp_activity_get_meta( int $activity_id, string $key, bool $single = true ): mixed {
    return $GLOBALS['ct']['meta'][ $activity_id ][ $key ] ?? '';
}
function bp_activity_update_meta( int $activity_id, string $key, mixed $value ): bool {
    $GLOBALS['ct']['meta'][ $activity_id ][ $key ] = $value;
    return true;
}
function iarf_notification_activity_is_force_notify_all( $activity ): bool { return false; }
function iarf_notification_channel_is_enabled( ...$args ): bool { return true; }
function iarf_notification_get_preferences( $user_id, ...$rest ): array { return [ 'courses' => [] ]; }
function iarf_notification_schedule_action( string $hook, array $args, int $delay = 0 ): void {
    $GLOBALS['ct']['scheduled'][] = [ $hook, $args ];
}

final class BP_Activity_Activity {
    public int $id = 0;
    public int $user_id = 0;
    public string $content = '';
    public string $component = 'activity';
    public int $item_id = 0;
    public string $type = 'activity_update';
    public function __construct( int $id = 0 ) {
        foreach ( $GLOBALS['ct']['activities'][ $id ] ?? [] as $field => $value ) {
            $this->$field = $value;
        }
    }
}

/** Answers the course, enrolment and manager queries that the hook and the mention handler make. */
final class Course_Tag_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';

    public function prepare( string $sql, mixed ...$args ): array {
        return [ 'sql' => $sql, 'args' => $args ];
    }

    private function course( array $query ): ?object {
        return $GLOBALS['ct']['courses'][ (int) ( $query['args'][0] ?? 0 ) ] ?? null;
    }

    public function get_row( mixed $query ): ?object {
        return str_contains( $query['sql'], 'iarf_lms_courses' ) ? $this->course( $query ) : null;
    }

    public function get_col( mixed $query ): array {
        return str_contains( $query['sql'], 'iarf_lms_enrollment' ) ? ( $this->course( $query )->participants ?? [] ) : [];
    }

    public function get_var( mixed $query ): mixed {
        if ( ! is_array( $query ) || ! str_contains( $query['sql'], 'iarf_lms_courses' ) ) return null;
        $course = $this->course( $query );
        return $course ? ( $course->manager_user_id ?: $course->instructor_id ) : null;
    }

    public function get_results( mixed $query ): array { return []; }
}

final class IARF_LMS_Access_Policy {
    public static function can_join_discussion( object $course, int $user_id, mixed $is_enrolled = null ): bool {
        return $user_id === (int) ( $course->manager_user_id ?: $course->instructor_id )
            || in_array( $user_id, $course->participants, true );
    }
}

$GLOBALS['wpdb'] = new Course_Tag_Test_DB();
$GLOBALS['ct'] = [
    'courses' => [
        12 => (object) [ 'id' => 12, 'title' => 'Course Twelve', 'manager_user_id' => 7, 'instructor_id' => 0, 'participants' => [ 7, 8 ] ],
        123 => (object) [ 'id' => 123, 'title' => 'Course One Twenty-Three', 'manager_user_id' => 3, 'instructor_id' => 0, 'participants' => [ 3, 9 ] ],
    ],
];

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $plugin . 'class-course-tags.php';
require $plugin . 'lms/class-lms-hooks.php';
require $plugin . 'notifications/handlers-mentions.php';

$checks = 0;
function ct_check( bool $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "Course tag notification failed: {$message}\n" );
        exit( 1 );
    }
    $checks++;
}

/** Stores one activity with its author and tags, and clears what earlier runs scheduled. */
function ct_post( int $activity_id, int $author_id, string $tags, string $content = '<p>Hello</p>' ): void {
    $GLOBALS['ct']['activities'][ $activity_id ] = [ 'id' => $activity_id, 'user_id' => $author_id, 'content' => $content ];
    $GLOBALS['ct']['meta'][ $activity_id ] = [ 'iarf_activity_tags' => $tags ];
    $GLOBALS['ct']['scheduled'] = [];
}

/** The course ids the course notification is scheduled for. */
function ct_notified_courses( int $activity_id ): array {
    ct_post_reset( $activity_id );
    IARF_LMS_Hooks::trigger_course_activity_notification( $activity_id );
    $courses = [];
    foreach ( $GLOBALS['ct']['scheduled'] as [ $hook, $args ] ) {
        if ( $hook === 'iarf_async_course_notification' ) $courses[] = (int) $args[1];
    }
    return $courses;
}

/** The course ids whose participants the mention of course participants is scheduled for. */
function ct_mentioned_courses( int $activity_id ): array {
    $GLOBALS['ct']['scheduled'] = [];
    iarf_handle_mentions( $activity_id );
    $courses = [];
    foreach ( $GLOBALS['ct']['scheduled'] as [ $hook, $args ] ) {
        if ( $hook === 'iarf_async_mention_processing' && ( $args[1] ?? '' ) === 'course_participants' ) $courses[] = (int) $args[2];
    }
    return $courses;
}

function ct_post_reset( int $activity_id ): void {
    $GLOBALS['ct']['scheduled'] = [];
    unset( $activity_id );
}

// The matcher itself.
ct_check( IARF_Course_Tags::course_ids( 'course-12' ) === [ 12 ], 'a whole course tag names its course' );
ct_check( IARF_Course_Tags::course_ids( 'xcourse-12' ) === [], 'a tag that ends in course-12 names no course' );
ct_check( IARF_Course_Tags::course_ids( 'course-123' ) === [ 123 ], 'course-123 names course 123, not 12' );
ct_check( IARF_Course_Tags::course_ids( 'my-course-12-notes' ) === [], 'a tag with words around course-12 names no course' );
ct_check( IARF_Course_Tags::course_ids( 'COURSE-12' ) === [ 12 ], 'letter case does not change the course' );
ct_check( IARF_Course_Tags::course_ids( ' news , course-12 ,course-34,course-12' ) === [ 12, 34 ], 'several tags, spaces and repeats' );
ct_check( IARF_Course_Tags::course_ids( [ 'course-5', 'x' ] ) === [ 5 ], 'a list of tags is read like the comma-separated text' );
ct_check( IARF_Course_Tags::course_ids( null ) === [], 'a post without tags names no course' );

// The course notification: only whole tags, and only for courses the author may join.
$cases = [
    [ 5, 'course-12', [] ],
    [ 7, 'course-12', [ 12 ] ],
    [ 7, 'COURSE-12', [ 12 ] ],
    [ 7, 'xcourse-12', [] ],
    [ 7, 'my-course-12-notes', [] ],
    [ 7, 'course-123', [] ],
    [ 3, 'course-123', [ 123 ] ],
    [ 7, 'course-12,course-123', [ 12 ] ],
    [ 7, 'news, course-12 ,type:discussion', [ 12 ] ],
];
$next_id = 501;
foreach ( $cases as [ $author, $tags, $expected ] ) {
    ct_post( $next_id, $author, $tags );
    ct_check( ct_notified_courses( $next_id ) === $expected, "course notification for '{$tags}' by {$author}" );
    $next_id++;
}

// The mention of course participants follows the same rule; only the course's manager may use it.
$mention = '<p>For <span data-id="course:participants">@course</span></p>';
$mention_cases = [
    [ 7, 'course-12', [ 12 ] ],
    [ 7, 'COURSE-12', [ 12 ] ],
    [ 7, 'xcourse-12', [] ],
    [ 7, 'my-course-12-notes', [] ],
    [ 3, 'course-123', [ 123 ] ],
    [ 7, 'course-123', [] ],
];
foreach ( $mention_cases as [ $author, $tags, $expected ] ) {
    ct_post( $next_id, $author, $tags, $mention );
    ct_check( ct_mentioned_courses( $next_id ) === $expected, "participant mention for '{$tags}' by {$author}" );
    $next_id++;
}

fwrite( STDOUT, "Course tag notification passed ({$checks} checks).\n" );
