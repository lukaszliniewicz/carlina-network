<?php
/**
 * The catalogue calendar's upcoming_occurrences: every upcoming time slot of a
 * published course, from the published snapshot only, for every reader.
 *
 * Runs the real course-list projection against a strict wpdb double whose
 * working syllabus differs from the published snapshot. Modelled on
 * lms_catalogue_snapshot_batch_test.php.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

function absint( $value ): int {
    return abs( (int) $value );
}

function wp_list_pluck( $list, $field ): array {
    $values = [];
    foreach ( (array) $list as $row ) {
        $values[] = is_object( $row ) ? ( $row->{$field} ?? null ) : ( $row[ $field ] ?? null );
    }
    return $values;
}

function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
}

function sanitize_title( $value ): string {
    $title = strtolower( trim( strip_tags( (string) $value ) ) );
    $title = preg_replace( '/[^a-z0-9\-_]+/', '-', $title );
    return trim( (string) $title, '-' );
}

function current_user_can( $capability ): bool {
    return 'manage_options' === $capability && ! empty( $GLOBALS['catalogue_occurrences_is_admin'] );
}

function esc_url_raw( $url, $protocols = null ): string {
    unset( $protocols );
    return trim( (string) $url );
}

function wp_normalize_path( $path ): string {
    return str_replace( '\\', '/', (string) $path );
}

function wp_upload_dir(): array {
    return [ 'baseurl' => '', 'error' => 'No upload storage in this isolated test.' ];
}

function trailingslashit( $value ): string {
    return rtrim( (string) $value, '/\\' ) . '/';
}

function home_url( $path = '' ): string {
    return 'https://network.example' . (string) $path;
}

function get_post_mime_type( $post_id ): string {
    unset( $post_id );
    return '';
}

function get_post_type( $post_id ): string {
    unset( $post_id );
    return '';
}

function attachment_url_to_postid( $url ): int {
    unset( $url );
    return 0;
}

final class Catalogue_Occurrences_Test_Access_Policy {
    public const ACCESS_ENROLLMENT = 'enrollment';
    public const ACCESS_MEMBERS = 'members';
    public const ACCESS_PUBLIC = 'public';

    public static array $network_members = [];
    public static ?array $manage_grants = null;

    public static function is_network_member( $user_id ): bool {
        return in_array( (int) $user_id, self::$network_members, true );
    }

    public static function can_manage( $course, $user_id ): bool {
        if ( current_user_can( 'manage_options' ) ) return true;
        if ( null !== self::$manage_grants ) {
            return ! empty( self::$manage_grants[ (int) $user_id ][ (int) ( $course->id ?? 0 ) ] );
        }
        return (int) ( $course->manager_user_id ?? 0 ) > 0
            && (int) $course->manager_user_id === (int) $user_id;
    }

    public static function is_published_lifecycle( $course ): bool {
        return is_object( $course ) && in_array( (string) ( $course->status ?? '' ), [ 'published', 'archived' ], true );
    }

    public static function normalize_access_mode( $course ): string {
        $mode = (string) ( $course->access_mode ?? '' );
        return in_array( $mode, [ self::ACCESS_ENROLLMENT, self::ACCESS_MEMBERS, self::ACCESS_PUBLIC ], true )
            ? $mode
            : ( ! empty( $course->requires_enrollment ) ? self::ACCESS_ENROLLMENT : self::ACCESS_MEMBERS );
    }

    public static function is_course_instructor( $course, $user_id ): bool {
        return (int) ( $course->instructor_id ?? 0 ) > 0 && (int) $course->instructor_id === (int) $user_id;
    }

    public static function is_course_manager( $course, $user_id ): bool {
        return (int) ( $course->manager_user_id ?? 0 ) > 0 && (int) $course->manager_user_id === (int) $user_id;
    }

    public static function can_view_overview( $course, $user_id ): bool {
        return self::can_manage( $course, $user_id ) || self::is_published_lifecycle( $course );
    }

    public static function capabilities( $course, $user_id, $is_enrolled = null, $stored_enrollment_status = null ): array {
        $can_manage = self::can_manage( $course, $user_id );
        $mode = self::normalize_access_mode( $course );
        if ( null === $stored_enrollment_status ) {
            $stored_enrollment_status = null === $is_enrolled ? '' : ( $is_enrolled ? 'active' : '' );
        }
        if ( null === $is_enrolled ) {
            $is_enrolled = in_array( $stored_enrollment_status, [ 'active', 'completed' ], true );
        }
        $can_view_content = $can_manage || ( self::is_published_lifecycle( $course ) && (
            self::ACCESS_PUBLIC === $mode
            || ( self::ACCESS_MEMBERS === $mode && self::is_network_member( $user_id ) )
            || ( self::ACCESS_ENROLLMENT === $mode && (bool) $is_enrolled && self::is_network_member( $user_id ) )
        ) );

        return [
            'can_view_overview' => self::can_view_overview( $course, $user_id ),
            'can_view_content' => $can_view_content,
            'can_manage_course' => $can_manage,
            'can_leave' => self::is_network_member( $user_id ) && in_array( $stored_enrollment_status, [ 'active', 'completed' ], true ),
            'can_enroll' => self::is_network_member( $user_id )
                && ! $is_enrolled
                && in_array( $stored_enrollment_status, [ '', 'withdrawn', 'withdrawn_completed' ], true )
                && self::is_published_lifecycle( $course )
                && empty( $course->is_full ),
        ];
    }
}

// Keep the exact production symbol used by the projection service while
// isolating this test from live user metadata and course-staff storage.
class_alias( Catalogue_Occurrences_Test_Access_Policy::class, 'IARF_LMS_Access_Policy' );

final class IARF_LMS_Localization_Service {
    public static function normalize_language( $value ): string {
        return strtolower( trim( (string) $value ) );
    }
}

final class IARF_LMS_Contributor_Service {
    public function attach_to_courses( $courses, $viewer_user_id ) {
        unset( $viewer_user_id );
        return (array) $courses;
    }
}


final class Catalogue_Occurrences_Test_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $candidates = [];
    public array $courses = [];
    public array $revisions = [];
    public array $working = [];
    public array $enrollments = [];
    public int $snapshot_reads = 0;
    public int $writes = 0;

    public function prepare( $query, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
        $index = 0;
        return (string) preg_replace_callback( '/(?<!%)%([dsi])/', static function ( $match ) use ( &$index, $args ) {
            $value = $args[ $index++ ] ?? null;
            if ( 'd' === $match[1] ) return (string) (int) $value;
            if ( 'i' === $match[1] ) return '`' . $value . '`';
            return "'" . addslashes( (string) $value ) . "'";
        }, (string) $query );
    }

    public function get_var( $query ) {
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", (string) $query ) ) return null;
        throw new RuntimeException( 'Unexpected get_var SQL: ' . $query );
    }

    public function get_results( $query, $output = OBJECT ): array {
        $query = (string) $query;
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_courses c WHERE 1=1' ) ) {
            return array_map( static function ( $row ) { return clone $row; }, $this->candidates );
        }
        if ( false !== strpos( $query, 'SELECT id,course_id,parent_id,title,start_date' ) ) {
            return array_values( $this->working );
        }
        if ( false !== strpos( $query, 'SELECT course_id,status FROM wp_iarf_lms_enrollment' ) ) {
            preg_match( '/WHERE user_id = (\d+)/', $query, $match );
            return array_values( array_filter( $this->enrollments, static function ( $row ) use ( $match ) {
                return (int) $row['user_id'] === (int) ( $match[1] ?? 0 );
            } ) );
        }
        if ( false !== strpos( $query, 'SELECT c.id AS course_id,r.payload' ) ) {
            ++$this->snapshot_reads;
            if ( false === strpos( $query, "c.status = 'published'" ) || false === strpos( $query, "r.revision_state = 'published'" ) ) {
                throw new RuntimeException( 'Snapshot read lost its published fences.' );
            }
            preg_match( '/c\.id IN \(([0-9,]+)\)/', $query, $match );
            $rows = [];
            foreach ( array_map( 'intval', explode( ',', $match[1] ?? '' ) ) as $id ) {
                $course = $this->courses[ $id ] ?? null;
                if ( ! $course || 'published' !== $course['status'] || empty( $this->revisions[ $course['revision'] ] ) ) continue;
                $rows[] = [ 'course_id' => $id, 'payload' => $this->revisions[ $course['revision'] ] ];
            }
            return $rows;
        }
        throw new RuntimeException( 'Unexpected get_results SQL: ' . $query );
    }

    public function get_col( $query ): array {
        throw new RuntimeException( 'Unexpected get_col SQL: ' . $query );
    }

    public function query( $query ) { ++$this->writes; return false; }
    public function insert( ...$args ) { ++$this->writes; return false; }
    public function update( ...$args ) { ++$this->writes; return false; }
    public function delete( ...$args ) { ++$this->writes; return false; }
}

$assertions = 0;
$check = static function ( bool $condition, string $message ) use ( &$assertions ): void {
    ++$assertions;
    if ( ! $condition ) {
        fwrite( STDERR, "Catalogue occurrences test failed: {$message}\n" );
        exit( 1 );
    }
};

$wpdb = new Catalogue_Occurrences_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['catalogue_occurrences_is_admin'] = false;
// 11 member, 22 enrolled member, 30 pending account (not a Network member), 81 manager of 10.
Catalogue_Occurrences_Test_Access_Policy::$network_members = [ 11, 22, 81 ];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-contract.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-permalink-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php';

$at = static function ( string $modify ): string {
    return ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->modify( $modify )->format( 'Y-m-d H:i:s' );
};
$iso = static function ( string $mysql ): string {
    return ( new DateTimeImmutable( $mysql, new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s\Z' );
};
$course_row = static function ( int $id, array $overrides = [] ): object {
    return (object) array_merge( [
        'id' => $id,
        'slug' => 'course-' . $id,
        'title' => 'Working title ' . $id,
        'description' => '',
        'type' => 'series',
        'status' => 'published',
        'instructor_id' => 0,
        'manager_user_id' => 80 + ( $id % 10 ),
        'access_mode' => 'enrollment',
        'requires_enrollment' => 1,
        'public_preview' => 0,
        'image_url' => '',
        'image_attachment_id' => 0,
        'timezone' => 'Europe/Warsaw',
        'source_language' => 'en',
        'content_revision' => 3,
        'published_revision_id' => 0,
        'publication_state' => 'published',
        'sync_state' => 'idle',
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
        'first_session_date' => null,
        'last_session_date' => null,
        'next_session_date' => null,
        'next_session_id' => 0,
        'next_session_title' => '',
        'next_session_duration_minutes' => 0,
    ], $overrides );
};
$slot = static function ( int $id, int $parent, ?string $start, string $title, array $extra = [] ): array {
    return array_merge( [
        'id' => $id,
        'course_id' => 10,
        'parent_id' => $parent,
        'slug' => 'slot-' . $id,
        'title' => $title,
        'description' => 'Private description ' . $id,
        'start_date' => $start,
        'duration_minutes' => 60,
        'sort_order' => 0,
        'zoom_meeting_id' => '987654321',
        'zoom_join_url' => 'https://zoom.example/j/987654321',
        'zoom_passcode' => 'secret',
        'calendar_event_id' => 44,
    ], $extra );
};

$running = $at( '-30 minutes' );
$single = $at( '+3 days' );
$morning = $at( '+5 days' );
$evening = $at( '+5 days +8 hours' );
$finished = $at( '-3 hours' );
$beyond = $at( '+13 months' );
$published_syllabus = [
    $slot( 101, 0, $single, 'Opening session', [ 'duration_minutes' => 90 ] ),
    $slot( 102, 0, $morning, 'Repeated session' ),
    $slot( 1021, 102, $morning, 'Morning slot', [ 'duration_minutes' => 0 ] ),
    $slot( 1022, 102, $evening, '' ),
    $slot( 103, 0, null, 'To be confirmed' ),
    $slot( 104, 0, $running, 'Running now' ),
    $slot( 105, 0, $finished, 'Finished' ),
    $slot( 106, 0, $beyond, 'Too far ahead' ),
];
$wpdb->courses[10] = [ 'status' => 'published', 'revision' => 701 ];
$wpdb->revisions[701] = (string) json_encode( [
    'course' => (array) $course_row( 10, [ 'title' => 'Published course', 'published_revision_id' => 701 ] ),
    'syllabus' => $published_syllabus,
    'localizations' => [],
] );
// Course 20: a repeated session with 130 slots, to show the cap.
$many = [ $slot( 200, 0, $at( '+1 day' ), 'Daily practice', [ 'course_id' => 20 ] ) ];
for ( $day = 1; $day <= 130; ++$day ) {
    $many[] = $slot( 2000 + $day, 200, $at( '+' . $day . ' days' ), 'Day ' . $day, [ 'course_id' => 20 ] );
}
$wpdb->courses[20] = [ 'status' => 'published', 'revision' => 702 ];
$wpdb->revisions[702] = (string) json_encode( [ 'course' => (array) $course_row( 20, [ 'access_mode' => 'public' ] ), 'syllabus' => $many ] );
// Course 30 never published; 40 archived with an old revision; 50 a draft with an old revision.
$wpdb->courses[30] = [ 'status' => 'published', 'revision' => 0 ];
$wpdb->courses[40] = [ 'status' => 'archived', 'revision' => 704 ];
$wpdb->revisions[704] = (string) json_encode( [ 'course' => (array) $course_row( 40 ), 'syllabus' => [ $slot( 401, 0, $single, 'Archived session', [ 'course_id' => 40 ] ) ] ] );
$wpdb->courses[50] = [ 'status' => 'draft', 'revision' => 705 ];
$wpdb->revisions[705] = (string) json_encode( [ 'course' => (array) $course_row( 50 ), 'syllabus' => [ $slot( 501, 0, $single, 'Draft session', [ 'course_id' => 50 ] ) ] ] );

$wpdb->candidates = [
    $course_row( 10, [ 'published_revision_id' => 701 ] ),
    $course_row( 20, [ 'published_revision_id' => 702, 'access_mode' => 'public', 'requires_enrollment' => 0 ] ),
    $course_row( 30 ),
    $course_row( 40, [ 'status' => 'archived', 'published_revision_id' => 704 ] ),
    $course_row( 50, [ 'status' => 'draft', 'published_revision_id' => 705 ] ),
];
// Unpublished edits in the working syllabus: 101 moved, a new session 107.
$wpdb->working = [
    [ 'id' => 101, 'course_id' => 10, 'parent_id' => 0, 'title' => 'Renamed opening', 'start_date' => $at( '+4 days' ), 'duration_minutes' => 30, 'sort_order' => 0, 'image_attachment_id' => 0, 'image_position_x' => 50, 'image_position_y' => 50, 'image_fit' => null ],
    [ 'id' => 107, 'course_id' => 10, 'parent_id' => 0, 'title' => 'New unpublished session', 'start_date' => $at( '+6 days' ), 'duration_minutes' => 30, 'sort_order' => 1, 'image_attachment_id' => 0, 'image_position_x' => 50, 'image_position_y' => 50, 'image_fit' => null ],
];
$wpdb->enrollments = [ [ 'user_id' => 22, 'course_id' => 10, 'status' => 'active' ] ];

$projection = new IARF_LMS_Course_Projection_Service();
$read = static function ( int $user_id, string $scope = 'all' ) use ( $wpdb, $projection ): array {
    $wpdb->snapshot_reads = 0;
    $by_id = [];
    foreach ( $projection->get_courses( $scope, $user_id ) as $course ) $by_id[ (int) $course->id ] = $course;
    return $by_id;
};
$slots = static function ( $course ): array {
    return array_map( static function ( $item ) { return ( $item['occurrence_id'] ?: $item['session_id'] ); }, (array) ( $course->upcoming_occurrences ?? [] ) );
};

$expected_course_10 = [ 104, 101, 1021, 1022 ];
$readers = [ 'visitor' => 0, 'pending' => 30, 'member' => 11, 'enrolled' => 22, 'manager' => 81 ];
foreach ( $readers as $label => $user_id ) {
    $courses = $read( $user_id );
    $check( 1 === $wpdb->snapshot_reads, "{$label}: one snapshot batch serves the list and the calendar" );
    $check( 0 === $wpdb->writes, "{$label}: the read writes nothing" );
    $check( isset( $courses[10] ) && $expected_course_10 === $slots( $courses[10] ), "{$label}: published leaf slots only, in time order; got " . implode( ',', $slots( $courses[10] ?? null ) ) );
    $by_slot = [];
    foreach ( (array) $courses[10]->upcoming_occurrences as $item ) $by_slot[ $item['occurrence_id'] ?: $item['session_id'] ] = $item;
    $check( [ 'session_id', 'occurrence_id', 'title', 'session_title', 'start_time', 'duration_minutes', 'permalink' ] === array_keys( $by_slot[1021] ), "{$label}: entries are allow-listed" );
    $encoded = (string) json_encode( $courses[10]->upcoming_occurrences );
    $check( ! preg_match( '/zoom|passcode|987654321|secret|calendar_event|description/i', $encoded ), "{$label}: no Zoom field, join link, passcode or description reaches the calendar" );
    $check( 'Opening session' === $by_slot[101]['title'] && $iso( $single ) === $by_slot[101]['start_time'] && 90 === $by_slot[101]['duration_minutes'], "{$label}: a session edited after publication keeps its published title, time and length" );
    $check( 101 === $by_slot[101]['session_id'] && 0 === $by_slot[101]['occurrence_id'] && 'Opening session' === $by_slot[101]['session_title'], "{$label}: a single session is its own slot" );
    $check( 102 === $by_slot[1021]['session_id'] && 1021 === $by_slot[1021]['occurrence_id'] && 'Morning slot' === $by_slot[1021]['title'] && 'Repeated session' === $by_slot[1021]['session_title'], "{$label}: an occurrence carries its own title and its session's" );
    $check( 60 === $by_slot[1021]['duration_minutes'], "{$label}: an occurrence without a length takes its session's" );
    $check( 'Repeated session' === $by_slot[1022]['title'], "{$label}: an untitled occurrence takes its session's title" );
    $check( 'https://network.example/network/courses/course-10/content/slot-1022/' === $by_slot[1022]['permalink'], "{$label}: the permalink opens the course at that slot" );
    $check( ! isset( $by_slot[102] ) && ! isset( $by_slot[103] ) && ! isset( $by_slot[105] ) && ! isset( $by_slot[106] ) && ! isset( $by_slot[107] ), "{$label}: no parent row, undated, finished, out-of-range or unpublished session" );
    $check( isset( $courses[20] ) && 100 === count( $courses[20]->upcoming_occurrences ) && 2001 === $courses[20]->upcoming_occurrences[0]['occurrence_id'], "{$label}: a course lists at most 100 slots, earliest first" );
    foreach ( [ 30, 40, 50 ] as $absent ) {
        $check( ! isset( $courses[ $absent ] ) || [] === $courses[ $absent ]->upcoming_occurrences, "{$label}: course {$absent} (never published, archived or draft) has no calendar slots" );
    }
}

$GLOBALS['catalogue_occurrences_is_admin'] = true;
$admin = $read( 1 );
$check( isset( $admin[50] ) && [] === $admin[50]->upcoming_occurrences, 'an administrator sees a draft course in the list but not in the calendar' );
$check( $expected_course_10 === $slots( $admin[10] ), 'an administrator reads published slots, not working rows' );
$GLOBALS['catalogue_occurrences_is_admin'] = false;

$mine = $read( 22, 'mine' );
$check( ! property_exists( $mine[10] ?? new stdClass(), 'upcoming_occurrences' ), 'other scopes do not carry the calendar list' );

echo "Catalogue occurrences test passed ({$assertions} assertions).\n";
