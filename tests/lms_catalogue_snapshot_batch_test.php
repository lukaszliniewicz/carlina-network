<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

/**
 * Exercise the real course-list projection and immutable snapshot reader with
 * an inert, strict wpdb double. Candidate-course rows are scenario fixtures
 * that stand in for already-filtered database results; this test does not
 * emulate or certify the candidate SQL's database filtering or driver speed.
 */
final class Catalogue_Snapshot_Batch_Test_Results {
    public static int $assertions = 0;
    public static array $failures = [ 'behavior' => [], 'cardinality' => [], 'stub' => [] ];

    public static function check( bool $condition, string $name, string $message, string $category = 'behavior' ): void {
        self::$assertions++;
        if ( ! $condition ) self::$failures[ $category ][] = "{$name}: {$message}";
    }

    public static function run( string $name, callable $case ): void {
        try {
            $case();
        } catch ( Throwable $error ) {
            self::$failures['stub'][] = "{$name}: unexpected exception " . get_class( $error ) . ': ' . $error->getMessage();
        }
    }
}

function catalogue_snapshot_check( bool $condition, string $name, string $message, string $category = 'behavior' ): void {
    Catalogue_Snapshot_Batch_Test_Results::check( $condition, $name, $message, $category );
}

function catalogue_snapshot_run( string $name, callable $case ): void {
    Catalogue_Snapshot_Batch_Test_Results::run( $name, $case );
}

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
    return 'manage_options' === $capability && ! empty( $GLOBALS['catalogue_snapshot_is_admin'] );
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

final class Catalogue_Snapshot_Batch_Test_Access_Policy {
    public const ACCESS_ENROLLMENT = 'enrollment';
    public const ACCESS_MEMBERS = 'members';
    public const ACCESS_PUBLIC = 'public';

    public static array $network_members = [];
    public static ?array $manage_grants = null;

    public static function is_network_member( $user_id ): bool {
        return in_array( (int) $user_id, self::$network_members, true );
    }

    public static function course( $course_id ) {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        foreach ( (array) ( $wpdb->candidate_rows ?? [] ) as $row ) {
            if ( (int) $row->id === (int) $course_id ) return $row;
        }
        $current = $wpdb->current_courses[ (int) $course_id ] ?? null;
        return null === $current ? null : (object) $current;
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
class_alias( Catalogue_Snapshot_Batch_Test_Access_Policy::class, 'IARF_LMS_Access_Policy' );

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

final class Catalogue_Snapshot_Batch_Test_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $tables = [ 'wp_iarf_lms_course_languages' => true ];
    public array $candidate_rows = [];
    public array $current_courses = [];
    public array $revisions = [];
    public array $assignments = [];
    public array $enrollments = [];
    public array $working_syllabus = [];
    public array $prepared_calls = [];
    public array $executed_snapshot_queries = [];
    public array $executed_snapshot_scalar_queries = [];
    public array $snapshot_scalar_course_ids = [];
    public array $counters = [];
    public int $writes = 0;
    public $after_snapshot_read = null;
    public int $after_snapshot_read_calls = 0;

    public function __construct() {
        $this->reset_read_recording();
    }

    public function reset_read_recording(): void {
        $this->prepared_calls = [];
        $this->executed_snapshot_queries = [];
        $this->executed_snapshot_scalar_queries = [];
        $this->snapshot_scalar_course_ids = [];
        $this->counters = [
            'get_results_total' => 0,
            'candidate_get_results' => 0,
            'assignment_get_results' => 0,
            'enrollment_status_get_results' => 0,
            'working_syllabus_get_results' => 0,
            'snapshot_batch_get_results' => 0,
            'other_get_results' => 0,
            'get_var_total' => 0,
            'table_probe_get_var' => 0,
            'session_layout_probe_get_var' => 0,
            'snapshot_scalar_get_var' => 0,
            'other_get_var' => 0,
            'get_col_total' => 0,
        ];
    }

    public function prepare( $query, ...$arguments ): string {
        if ( 1 === count( $arguments ) && is_array( $arguments[0] ) ) $arguments = $arguments[0];
        $source_query = (string) $query;
        $argument_index = 0;
        $prepared_query = preg_replace_callback(
            '/(?<!%)%([ids])/',
            function( $match ) use ( &$arguments, &$argument_index ): string {
                if ( ! array_key_exists( $argument_index, $arguments ) ) {
                    throw new RuntimeException( 'wpdb prepare received too few bound values.' );
                }
                $value = $arguments[ $argument_index++ ];
                if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
                if ( 'd' === $match[1] ) return (string) (int) $value;
                return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value ) . "'";
            },
            $source_query
        );
        if ( $argument_index !== count( $arguments ) ) {
            throw new RuntimeException( 'wpdb prepare received an unexpected bound value.' );
        }
        $this->prepared_calls[] = [
            'source_query' => $source_query,
            'arguments' => array_values( $arguments ),
            'query' => (string) $prepared_query,
        ];
        return (string) $prepared_query;
    }

    public function get_var( $query ) {
        $query = (string) $query;
        $this->counters['get_var_total']++;
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $query, $match ) ) {
            $this->counters['table_probe_get_var']++;
            return ! empty( $this->tables[ $match[1] ] ) ? $match[1] : null;
        }
        if ( preg_match( "/^SHOW COLUMNS FROM `wp_iarf_lms_syllabus` LIKE 'header_layout'$/", $query ) ) {
            // The session layout column is absent in these fixtures, so the
            // catalogue syllabus query must omit it exactly as before.
            $this->counters['session_layout_probe_get_var']++;
            return null;
        }
        if ( false !== strpos( $query, 'SELECT r.payload FROM' ) ) {
            $this->counters['snapshot_scalar_get_var']++;
            if ( ! preg_match( '/WHERE c\.id = (\d+)/', $query, $match ) ) {
                throw new RuntimeException( 'Scalar snapshot SQL did not bind one course ID.' );
            }
            if ( false === strpos( $query, 'r.id = c.published_revision_id' ) || false === strpos( $query, "r.revision_state = 'published'" ) ) {
                throw new RuntimeException( 'Scalar snapshot SQL omitted the pointer or revision-state fence.' );
            }
            $require_active = false !== strpos( $query, "c.status = 'published'" );
            $course_id = (int) $match[1];
            $bound_query = null;
            foreach ( $this->prepared_calls as $prepared_call ) {
                if ( $prepared_call['query'] === $query && false !== strpos( $prepared_call['source_query'], 'SELECT r.payload FROM' ) ) {
                    $bound_query = $prepared_call;
                }
            }
            if ( ! $bound_query || [ $course_id ] !== $bound_query['arguments'] || false === strpos( $bound_query['source_query'], 'WHERE c.id = %d' ) || ! $require_active ) {
                throw new RuntimeException( 'Scalar snapshot SQL did not preserve the prepared active-read course ID binding.' );
            }
            $this->executed_snapshot_scalar_queries[] = $query;
            $this->snapshot_scalar_course_ids[] = $course_id;
            $row = $this->visible_revision( (int) $match[1], $require_active );
            $payload = $row['payload'] ?? null;
            $this->notify_after_snapshot_read( [ $course_id ] );
            return $payload;
        }
        $this->counters['other_get_var']++;
        throw new RuntimeException( 'Unexpected get_var SQL: ' . $query );
    }

    public function get_results( $query, $output = OBJECT ): array {
        $query = (string) $query;
        $this->counters['get_results_total']++;

        if ( false !== strpos( $query, 'SELECT c.id AS course_id,r.payload' ) ) {
            $this->counters['snapshot_batch_get_results']++;
            $this->executed_snapshot_queries[] = $query;
            if ( false === strpos( $query, 'r.id = c.published_revision_id' )
                || false === strpos( $query, "c.status = 'published'" )
                || false === strpos( $query, "r.revision_state = 'published'" ) ) {
                throw new RuntimeException( 'Bulk snapshot SQL omitted its active published-pointer fences.' );
            }
            if ( ! preg_match( '/c\.id IN \(([0-9,]+)\)/', $query, $match ) ) {
                throw new RuntimeException( 'Bulk snapshot SQL did not execute normalized numeric ID bindings.' );
            }
            $requested_ids = array_map( 'intval', explode( ',', $match[1] ) );
            $rows = [];
            foreach ( $requested_ids as $course_id ) {
                $row = $this->visible_revision( $course_id, true );
                if ( null !== $row ) $rows[] = $row;
            }
            $response = $this->format_rows( $rows, $output );
            $this->notify_after_snapshot_read( $requested_ids );
            return $response;
        }

        if ( false !== strpos( $query, 'SELECT course_id,language_code FROM' )
            && false !== strpos( $query, 'translator_user_id = ' ) ) {
            $this->counters['assignment_get_results']++;
            if ( ! preg_match( '/translator_user_id = (\d+)/', $query, $match ) ) {
                throw new RuntimeException( 'Translator assignment query did not bind a user ID.' );
            }
            $rows = array_values( array_filter( $this->assignments, static function( $assignment ) use ( $match ): bool {
                return (int) ( $assignment['translator_user_id'] ?? 0 ) === (int) $match[1];
            } ) );
            return $this->format_rows( $rows, $output );
        }

        if ( false !== strpos( $query, 'SELECT course_id,status FROM wp_iarf_lms_enrollment' ) ) {
            $this->counters['enrollment_status_get_results']++;
            if ( ! preg_match( '/WHERE user_id = (\d+)/', $query, $match ) ) {
                throw new RuntimeException( 'Enrollment status batch did not bind one user ID.' );
            }
            if ( false !== strpos( $query, 'status IN' ) ) {
                throw new RuntimeException( 'Enrollment status batch filtered out historical states.' );
            }
            $rows = array_values( array_filter( $this->enrollments, static function( $enrollment ) use ( $match ): bool {
                return (int) ( $enrollment['user_id'] ?? 0 ) === (int) $match[1];
            } ) );
            return $this->format_rows( $rows, $output );
        }

        if ( false !== strpos( $query, 'SELECT id,course_id,parent_id,title,start_date,duration_minutes,sort_order' )
            && false !== strpos( $query, 'FROM wp_iarf_lms_syllabus' ) ) {
            $this->counters['working_syllabus_get_results']++;
            $course_ids = $this->parse_in_ids( $query, 'course_id' );
            $rows = [];
            foreach ( $this->working_syllabus as $row ) {
                if ( in_array( (int) ( $row['course_id'] ?? 0 ), $course_ids, true ) ) $rows[] = $row;
            }
            return $this->format_rows( $rows, $output );
        }

        if ( false !== strpos( $query, 'FROM wp_iarf_lms_courses c WHERE 1=1' ) ) {
            $this->counters['candidate_get_results']++;
            return array_map( static function( $row ) { return clone $row; }, $this->candidate_rows );
        }

        $this->counters['other_get_results']++;
        throw new RuntimeException( 'Unexpected get_results SQL: ' . $query );
    }

    public function get_col( $query ): array {
        $this->counters['get_col_total']++;
        $query = (string) $query;
        if ( false !== strpos( $query, 'iarf_lms_course_languages' ) ) {
            if ( false !== strpos( $query, 'SELECT DISTINCT course_id FROM' ) ) {
                // Catalogue access map: courses this user translates/reviews.
                if ( ! preg_match( '/translator_user_id = (\d+)/', $query, $match ) ) return [];
                $out = [];
                foreach ( $this->assignments as $assignment ) {
                    if ( (int) ( $assignment['translator_user_id'] ?? 0 ) === (int) $match[1] ) $out[] = (string) $assignment['course_id'];
                }
                return array_values( array_unique( $out ) );
            }
            if ( false !== strpos( $query, 'SELECT DISTINCT language_code FROM' ) ) {
                $out = [];
                foreach ( $this->assignments as $assignment ) $out[] = (string) $assignment['language_code'];
                return array_values( array_unique( $out ) );
            }
            if ( false !== strpos( $query, 'SELECT language_code FROM' ) ) {
                $course_id = preg_match( '/course_id = (\d+)/', $query, $match ) ? (int) $match[1] : 0;
                $out = [];
                foreach ( $this->assignments as $assignment ) {
                    if ( (int) $assignment['course_id'] === $course_id ) $out[] = (string) $assignment['language_code'];
                }
                return array_values( array_unique( $out ) );
            }
            return [];
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_courses' ) && false !== strpos( $query, 'manager_user_id' ) ) {
            $manager = preg_match( '/manager_user_id = (\d+)/', $query, $match ) ? (int) $match[1] : 0;
            $instructor = preg_match( '/instructor_id = (\d+)/', $query, $match ) ? (int) $match[1] : 0;
            $out = [];
            foreach ( $this->candidate_rows as $row ) {
                if ( (int) ( $row->manager_user_id ?? 0 ) === $manager || (int) ( $row->instructor_id ?? 0 ) === $instructor ) $out[] = (string) $row->id;
            }
            return $out;
        }
        if ( false === strpos( $query, 'FROM wp_iarf_lms_enrollment' ) ) {
            throw new RuntimeException( 'Unexpected get_col SQL: ' . $query );
        }
        return [];
    }

    public function get_row( $query, $output = null ) {
        $query = (string) $query;
        if ( false !== strpos( $query, 'iarf_lms_course_languages' ) ) {
            $course_id = preg_match( '/course_id = (\d+)/', $query, $match ) ? (int) $match[1] : 0;
            $language = preg_match( "/language_code = '([^']*)'/", $query, $match ) ? $match[1] : '';
            foreach ( $this->assignments as $assignment ) {
                if ( (int) $assignment['course_id'] === $course_id && (string) $assignment['language_code'] === $language ) {
                    $row = [ 'translator_user_id' => (int) $assignment['translator_user_id'], 'reviewer_user_id' => (int) ( $assignment['reviewer_user_id'] ?? 0 ) ];
                    return 'ARRAY_A' === $output ? $row : (object) $row;
                }
            }
            return null;
        }
        return null;
    }

    public function query( $query ) {
        unset( $query );
        $this->writes++;
        return false;
    }

    public function insert( ...$arguments ) {
        unset( $arguments );
        $this->writes++;
        return false;
    }

    public function update( ...$arguments ) {
        unset( $arguments );
        $this->writes++;
        return false;
    }

    public function delete( ...$arguments ) {
        unset( $arguments );
        $this->writes++;
        return false;
    }

    private function parse_in_ids( string $query, string $column ): array {
        $pattern = '/' . preg_quote( $column, '/' ) . ' IN \(([0-9,]+)\)/';
        if ( ! preg_match( $pattern, $query, $match ) ) {
            throw new RuntimeException( "{$column} query did not execute numeric ID bindings." );
        }
        return array_values( array_filter( array_map( 'intval', explode( ',', $match[1] ) ) ) );
    }

    private function visible_revision( int $course_id, bool $require_active ): ?array {
        $course = $this->current_courses[ $course_id ] ?? null;
        if ( ! $course ) return null;
        if ( $require_active && 'published' !== (string) ( $course['status'] ?? '' ) ) return null;
        $revision_id = (int) ( $course['published_revision_id'] ?? 0 );
        if ( $revision_id < 1 ) return null;
        $revision = $this->revisions[ $revision_id ] ?? null;
        if ( ! $revision || 'published' !== (string) ( $revision['revision_state'] ?? '' ) ) return null;
        return [ 'course_id' => $course_id, 'payload' => (string) ( $revision['payload'] ?? '' ) ];
    }

    private function notify_after_snapshot_read( array $course_ids ): void {
        if ( ! is_callable( $this->after_snapshot_read ) ) return;
        $callback = $this->after_snapshot_read;
        $this->after_snapshot_read = null;
        $this->after_snapshot_read_calls++;
        $callback( $course_ids );
    }

    private function format_rows( array $rows, $output ): array {
        if ( ARRAY_A === $output ) return array_map( static function( $row ): array { return (array) $row; }, $rows );
        return array_map( static function( $row ) { return (object) $row; }, $rows );
    }
}

function catalogue_snapshot_base_course( int $course_id, array $overrides = [] ): object {
    $working_start = '2098-01-01 10:00:00';
    $row = array_merge( [
        'id' => $course_id,
        'slug' => 'course-' . $course_id,
        'title' => 'Working title ' . $course_id,
        'description' => 'Working description ' . $course_id,
        'type' => 'series',
        'status' => 'published',
        'instructor_id' => 7000 + $course_id,
        'manager_user_id' => 8000 + $course_id,
        'access_mode' => 'members',
        'requires_enrollment' => 0,
        'public_preview' => 0,
        'image_url' => '',
        'image_attachment_id' => 0,
        'image_thumbnail_path' => '',
        'image_position_x' => 5.0,
        'image_position_y' => 6.0,
        'catalogue_image_url' => '',
        'catalogue_image_attachment_id' => 0,
        'catalogue_image_thumbnail_path' => '',
        'catalogue_image_position_x' => 7.0,
        'catalogue_image_position_y' => 8.0,
        'timezone' => 'Europe/Warsaw',
        'library_item_id' => 0,
        'source_language' => 'en',
        'content_revision' => 4,
        'published_revision_id' => 0,
        'publication_state' => 'published',
        'sync_state' => 'idle',
        'created_at' => sprintf( '2026-01-%02d 00:00:00', ( $course_id % 28 ) + 1 ),
        'updated_at' => '2026-01-01 00:00:00',
        'first_session_date' => $working_start,
        'last_session_date' => $working_start,
        'next_session_date' => $working_start,
        'next_session_id' => 100000 + $course_id,
        'next_session_title' => 'Working session ' . $course_id,
        'next_session_duration_minutes' => 30,
    ], $overrides );
    return (object) $row;
}

function catalogue_snapshot_payload( int $course_id, array $course_overrides = [], ?array $syllabus = null ): array {
    $raw = catalogue_snapshot_base_course( $course_id );
    $raw->title = 'Published title ' . $course_id;
    $raw->description = 'Published description ' . $course_id;
    $raw->access_mode = 0 === $course_id % 2 ? 'public' : 'enrollment';
    $raw->requires_enrollment = 'enrollment' === $raw->access_mode ? 1 : 0;
    $raw->image_position_x = 20.0 + ( $course_id % 50 ) + 0.25;
    $raw->image_position_y = 30.0 + ( $course_id % 40 ) + 0.5;
    $raw->catalogue_image_position_x = 40.0 + ( $course_id % 30 ) + 0.75;
    $raw->catalogue_image_position_y = 50.0 + ( $course_id % 20 ) + 0.125;
    $course = array_merge( (array) $raw, $course_overrides );
    if ( null === $syllabus ) {
        $start = ( new DateTimeImmutable( '2099-01-01 12:00:00', new DateTimeZone( 'UTC' ) ) )
            ->modify( '+' . ( $course_id % 28 ) . ' days' )
            ->format( 'Y-m-d H:i:s' );
        $syllabus = [ [
            'id' => 600000 + $course_id,
            'course_id' => $course_id,
            'parent_id' => 0,
            'title' => 'Published session ' . $course_id,
            'start_date' => $start,
            'duration_minutes' => 45 + ( $course_id % 10 ),
            'sort_order' => 0,
        ] ];
    }
    return [ 'course' => $course, 'syllabus' => $syllabus ];
}

function catalogue_snapshot_seed( Catalogue_Snapshot_Batch_Test_Wpdb $wpdb, int $course_id, int $revision_id, $payload, string $status = 'published', string $revision_state = 'published' ): void {
    $wpdb->current_courses[ $course_id ] = [
        'id' => $course_id,
        'status' => $status,
        'published_revision_id' => $revision_id,
    ];
    if ( $payload instanceof stdClass ) $payload = (array) $payload;
    $wpdb->revisions[ $revision_id ] = [
        'id' => $revision_id,
        'course_id' => $course_id,
        'revision_state' => $revision_state,
        'payload' => is_string( $payload ) ? $payload : json_encode( $payload, JSON_THROW_ON_ERROR ),
    ];
}

function catalogue_snapshot_set_candidates( Catalogue_Snapshot_Batch_Test_Wpdb $wpdb, array $courses ): void {
    $wpdb->candidate_rows = $courses;
    $ids = array_map( static function( $course ): int { return (int) $course->id; }, $courses );
    $id_lookup = array_fill_keys( $ids, true );
    $wpdb->working_syllabus = array_values( array_filter( $wpdb->working_syllabus, static function( $row ) use ( $id_lookup ): bool {
        return isset( $id_lookup[ (int) ( $row['course_id'] ?? 0 ) ] );
    } ) );
    foreach ( $courses as $course ) {
        $course_id = (int) $course->id;
        $has_working = false;
        foreach ( $wpdb->working_syllabus as $row ) {
            if ( (int) ( $row['course_id'] ?? 0 ) === $course_id ) { $has_working = true; break; }
        }
        if ( ! $has_working ) {
            $wpdb->working_syllabus[] = [
                'id' => 100000 + $course_id,
                'course_id' => $course_id,
                'parent_id' => 0,
                'title' => 'Working session ' . $course_id,
                'start_date' => '2098-01-01 10:00:00',
                'duration_minutes' => 30,
                'sort_order' => 0,
            ];
        }
    }
}

function catalogue_snapshot_call( Catalogue_Snapshot_Batch_Test_Wpdb $wpdb, IARF_LMS_Course_Projection_Service $projection, string $scope, int $user_id, string $case_name, ?array &$course_records = null ): array {
    $wpdb->reset_read_recording();
    if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
    if ( class_exists( 'IARF_LMS_DB_Installer' ) ) IARF_LMS_DB_Installer::reset_translation_access_cache();
    $wpdb->last_error = 'preserve test database error';
    $writes_before = $wpdb->writes;
    $courses = $projection->get_courses( $scope, $user_id, [], $course_records );
    catalogue_snapshot_check( 'preserve test database error' === $wpdb->last_error, "{$case_name}.last_error", 'read projection changed the existing wpdb last_error' );
    catalogue_snapshot_check( $writes_before === $wpdb->writes, "{$case_name}.readonly", 'read projection performed a write' );
    catalogue_snapshot_check( 0 === $wpdb->counters['other_get_results'] && 0 === $wpdb->counters['other_get_var'], "{$case_name}.known-sql", 'strict wpdb observed an unclassified SQL query', 'stub' );
    $expected_status_reads = in_array( $user_id, Catalogue_Snapshot_Batch_Test_Access_Policy::$network_members, true ) ? 1 : 0;
    catalogue_snapshot_check(
        $expected_status_reads === $wpdb->counters['enrollment_status_get_results'],
        "{$case_name}.enrollment-status-query-cardinality",
        "expected {$expected_status_reads} batch enrollment-status reads; observed {$wpdb->counters['enrollment_status_get_results']}",
        'cardinality'
    );
    if ( $expected_status_reads ) {
        $status_bindings = [];
        foreach ( $wpdb->prepared_calls as $call ) {
            if ( false !== strpos( $call['source_query'], 'SELECT course_id,status FROM' ) ) {
                $status_bindings[] = $call['arguments'];
            }
        }
        catalogue_snapshot_check(
            [ [ $user_id ] ] === $status_bindings,
            "{$case_name}.enrollment-status-user-binding",
            'batch enrollment-status read did not bind exactly the viewer ID',
            'stub'
        );
    }
    return (array) $courses;
}

function catalogue_snapshot_check_cardinality( Catalogue_Snapshot_Batch_Test_Wpdb $wpdb, string $case_name, int $expected_batch_count, int $expected_scalar_count = 0, array $expected_scalar_ids = [] ): void {
    $actual_batch = (int) $wpdb->counters['snapshot_batch_get_results'];
    $actual_scalar = (int) $wpdb->counters['snapshot_scalar_get_var'];
    catalogue_snapshot_check(
        $expected_batch_count === $actual_batch && $expected_scalar_count === $actual_scalar,
        $case_name . '.snapshot-query-cardinality',
        "expected batch get_results={$expected_batch_count} and scalar get_var={$expected_scalar_count}; observed batch={$actual_batch}, scalar={$actual_scalar}",
        'cardinality'
    );
    if ( $actual_scalar > 0 ) {
        catalogue_snapshot_check( $expected_scalar_ids === $wpdb->snapshot_scalar_course_ids, $case_name . '.scalar-id-provenance', 'old scalar reader did not execute exactly the eligible bound course IDs', 'stub' );
        $scalar_bindings = [];
        foreach ( $wpdb->prepared_calls as $call ) {
            if ( false !== strpos( $call['source_query'], 'SELECT r.payload FROM' ) ) $scalar_bindings[] = $call['arguments'][0] ?? null;
        }
        catalogue_snapshot_check( $expected_scalar_ids === $scalar_bindings, $case_name . '.scalar-prepared-bindings', 'old scalar SQL did not retain prepared course ID bindings in request order', 'stub' );
    }
}

function catalogue_snapshot_find_bulk_bindings( Catalogue_Snapshot_Batch_Test_Wpdb $wpdb ): ?array {
    foreach ( $wpdb->prepared_calls as $call ) {
        if ( false !== strpos( $call['source_query'], 'FROM %i c INNER JOIN %i r' ) ) return $call['arguments'];
    }
    return null;
}

function catalogue_snapshot_check_bulk_contract( Catalogue_Snapshot_Batch_Test_Wpdb $wpdb, string $case_name, array $expected_ids ): void {
    // On the captured scalar baseline, missing batch SQL is reported by the
    // cardinality assertion. Binding checks apply once a batch query exists.
    if ( 0 === (int) $wpdb->counters['snapshot_batch_get_results'] ) return;
    catalogue_snapshot_check(
        [ 'wp_iarf_lms_courses', 'wp_iarf_lms_course_revisions', ...$expected_ids ] === catalogue_snapshot_find_bulk_bindings( $wpdb ),
        $case_name . '.bindings',
        'actual bulk reader did not bind its table identifiers and normalized requested course IDs'
    );
    catalogue_snapshot_check( 1 === count( $wpdb->executed_snapshot_queries ), $case_name . '.reader-sql', 'the actual reader did not execute exactly one bulk SQL query' );
}

$wpdb = new Catalogue_Snapshot_Batch_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['catalogue_snapshot_is_admin'] = false;
Catalogue_Snapshot_Batch_Test_Access_Policy::$network_members = [ 11, 22, 55, 77 ];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-contract.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-permalink-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php';

$projection = new IARF_LMS_Course_Projection_Service();

foreach ( [ 10, 25, 50 ] as $size ) {
    catalogue_snapshot_run( "published-batch-size-{$size}", static function() use ( $size, $wpdb, $projection ): void {
        $courses = [];
        $expected_ids = [];
        for ( $offset = 1; $offset <= $size; ++$offset ) {
            $course_id = 1000 + $offset;
            $revision_id = 500000 + $course_id;
            $courses[] = catalogue_snapshot_base_course( $course_id, [ 'published_revision_id' => $revision_id ] );
            $wpdb->current_courses[ $course_id ] = [ 'id' => $course_id, 'status' => 'published', 'published_revision_id' => $revision_id ];
            $wpdb->revisions[ $revision_id ] = [
                'id' => $revision_id,
                'course_id' => $course_id,
                'revision_state' => 'published',
                'payload' => json_encode( catalogue_snapshot_payload( $course_id ), JSON_THROW_ON_ERROR ),
            ];
            $working_start = '2098-01-01 10:00:00';
            $wpdb->working_syllabus[] = [
                'id' => 100000 + $course_id,
                'course_id' => $course_id,
                'parent_id' => 0,
                'title' => 'Working session ' . $course_id,
                'start_date' => $working_start,
                'duration_minutes' => 30,
                'sort_order' => 0,
            ];
        }
        // The stub supplies database-ordered, prefiltered rows; the projection
        // must preserve their order while applying published payloads.
        $courses = array_reverse( $courses );
        catalogue_snapshot_set_candidates( $wpdb, $courses );
        $expected_ids = array_map( static function( $course ): int { return (int) $course->id; }, $courses );
        $course_records = [];
        $actual = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 11, "published-batch-size-{$size}", $course_records );

        catalogue_snapshot_check( $expected_ids === array_map( static function( $course ): int { return (int) $course->id; }, $actual ), "published-batch-size-{$size}.order", 'published projection changed the candidate order' );
        catalogue_snapshot_check( $expected_ids === array_keys( $course_records ), "published-batch-size-{$size}.raw-record-visible-ids", 'capture map must contain only returned course IDs in return order' );
        catalogue_snapshot_check_cardinality( $wpdb, "published-batch-size-{$size}", 1, 0, $expected_ids );
        catalogue_snapshot_check_bulk_contract( $wpdb, "published-batch-size-{$size}", $expected_ids );

        $actual_by_id = [];
        foreach ( $actual as $course ) $actual_by_id[ (int) $course->id ] = $course;
        foreach ( $expected_ids as $course_id ) {
            $course = $actual_by_id[ $course_id ] ?? null;
            $payload = catalogue_snapshot_payload( $course_id );
            $published = $payload['course'];
            $session = $payload['syllabus'][0];
            $canonical_time = ( new DateTimeImmutable( $session['start_date'], new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\\TH:i:s\\Z' );
            $message_prefix = "published-batch-size-{$size}.course-{$course_id}";
            catalogue_snapshot_check( is_object( $course ), $message_prefix . '.present', 'course was omitted from the result' );
            if ( ! is_object( $course ) ) continue;
            catalogue_snapshot_check( $published['title'] === $course->title, $message_prefix . '.title', 'published title was not projected' );
            catalogue_snapshot_check( $published['access_mode'] === $course->access_mode, $message_prefix . '.access', 'published access mode was not projected' );
            catalogue_snapshot_check(
                [ 'x' => (float) $published['image_position_x'], 'y' => (float) $published['image_position_y'] ] === $course->image_position,
                $message_prefix . '.cover-crop',
                'published cover crop did not match the immutable payload'
            );
            catalogue_snapshot_check(
                [ 'x' => round( (float) $published['catalogue_image_position_x'], 2 ), 'y' => round( (float) $published['catalogue_image_position_y'], 2 ) ] === $course->catalogue_image_position,
                $message_prefix . '.catalogue-crop',
                'published catalogue crop did not match the immutable payload'
            );
            catalogue_snapshot_check( $session['start_date'] === $course->first_session_date && $session['start_date'] === $course->last_session_date, $message_prefix . '.syllabus-dates', 'first/last session dates did not come from the published syllabus' );
            catalogue_snapshot_check( $canonical_time === $course->first_session_time && $canonical_time === $course->last_session_time && $canonical_time === $course->next_session_time, $message_prefix . '.syllabus-times', 'catalogue times did not use the canonical syllabus UTC instant' );
            catalogue_snapshot_check(
                [ [
                    'session_id' => (int) $session['id'],
                    'occurrence_id' => 0,
                    'title' => $session['title'],
                    'start_date' => $session['start_date'],
                    'start_time' => $canonical_time,
                    'duration_minutes' => (int) $session['duration_minutes'],
                ] ] === $course->upcoming_sessions,
                $message_prefix . '.upcoming-session',
                'upcoming syllabus projection did not preserve published session identity, order, and time'
            );
            catalogue_snapshot_check( 8000 + $course_id === (int) $course->manager_user_id, $message_prefix . '.manager-id', 'snapshot overlay changed the working manager ID' );
            catalogue_snapshot_check( 7000 + $course_id === (int) $course->instructor_id, $message_prefix . '.instructor-id', 'snapshot overlay changed the working instructor ID' );
            $raw_record = $course_records[ $course_id ] ?? null;
            catalogue_snapshot_check(
                is_object( $raw_record )
                    && $raw_record !== $course
                    && 'Working title ' . $course_id === $raw_record->title
                    && 'members' === $raw_record->access_mode
                    && 8000 + $course_id === (int) $raw_record->manager_user_id
                    && 7000 + $course_id === (int) $raw_record->instructor_id,
                $message_prefix . '.raw-record-before-overlay',
                'captured record did not preserve its original title, access mode, manager, and instructor'
            );
            if ( $course_id === $expected_ids[0] && is_object( $raw_record ) ) {
                $course->title = 'Mutated returned course';
                catalogue_snapshot_check(
                    'Working title ' . $course_id === $raw_record->title,
                    $message_prefix . '.raw-record-clone-independent',
                    'mutating the returned course changed its captured original record'
                );
            }
            catalogue_snapshot_check(
                [
                    'canonical_field' => 'start_time',
                    'canonical_format' => 'RFC3339',
                    'canonical_timezone' => 'UTC',
                    'round_trip_rule' => 'Send start_time back unchanged to preserve the scheduled instant.',
                    'local_display_field' => 'start_time_local',
                    'display_timezone' => 'Europe/Warsaw',
                    'legacy_field' => 'start_date',
                    'legacy_field_timezone' => 'UTC',
                    'legacy_field_deprecated' => true,
                ] === $course->time_contract,
                $message_prefix . '.time-contract',
                'course projection did not expose the actual syllabus response time contract'
            );
        }

        catalogue_snapshot_set_candidates( $wpdb, $courses );
        $uncaptured_case = "published-batch-size-{$size}.uncaptured";
        $uncaptured = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 11, $uncaptured_case );
        catalogue_snapshot_check(
            $expected_ids === array_map( static function( $course ): int { return (int) $course->id; }, $uncaptured ),
            $uncaptured_case . '.order',
            'an uncaptured call changed the existing course order'
        );
        foreach ( $uncaptured as $course ) {
            catalogue_snapshot_check(
                'Published title ' . (int) $course->id === $course->title,
                $uncaptured_case . '.course-' . (int) $course->id . '.published-title',
                'an uncaptured call changed the existing projected course output'
            );
        }
        catalogue_snapshot_check_cardinality( $wpdb, $uncaptured_case, 1, 0, $expected_ids );

        // Keep the original member case above. Exercise public filtering separately.
        $excluded_id = 900000 + $size;
        $public_candidates = $courses;
        array_unshift( $public_candidates, catalogue_snapshot_base_course( $excluded_id, [
            'status' => 'draft', 'instructor_id' => 0, 'manager_user_id' => 0,
        ] ) );
        catalogue_snapshot_set_candidates( $wpdb, $public_candidates );
        $public_records = [];
        $public_case = "published-batch-size-{$size}.public-filtered-capture";
        $public = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 0, $public_case, $public_records );
        catalogue_snapshot_check( $expected_ids === array_map( static function( $course ): int { return (int) $course->id; }, $public ), $public_case . '.visible-order', 'public filtering changed published course order' );
        catalogue_snapshot_check( $expected_ids === array_keys( $public_records ) && ! isset( $public_records[$excluded_id] ), $public_case . '.visible-records-only', 'the private record map retained a filtered candidate' );
        catalogue_snapshot_check_cardinality( $wpdb, $public_case, 1, 0, $expected_ids );
    } );
}

catalogue_snapshot_run( 'empty-candidate-list', static function() use ( $wpdb, $projection ): void {
    $course_records = [ 812 => (object) [ 'id' => 812 ] ];
    catalogue_snapshot_set_candidates( $wpdb, [] );
    $actual = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 0, 'empty-candidate-list', $course_records );
    catalogue_snapshot_check( [] === $actual, 'empty-candidate-list.result', 'empty candidate input returned courses' );
    catalogue_snapshot_check( [] === $course_records, 'empty-candidate-list.raw-record-reset', 'an empty list retained stale captured records' );
    catalogue_snapshot_check_cardinality( $wpdb, 'empty-candidate-list', 0 );
} );

catalogue_snapshot_run( 'manager-skip', static function() use ( $wpdb, $projection ): void {
    $course_id = 201;
    $revision_id = 700201;
    $working = catalogue_snapshot_base_course( $course_id, [ 'manager_user_id' => 11, 'published_revision_id' => $revision_id ] );
    catalogue_snapshot_set_candidates( $wpdb, [ $working ] );
    catalogue_snapshot_seed( $wpdb, $course_id, $revision_id, catalogue_snapshot_payload( $course_id, [ 'title' => 'Manager should not see this snapshot title' ] ) );
    $actual = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 11, 'manager-skip' );
    catalogue_snapshot_check( 1 === count( $actual ) && 'Working title 201' === $actual[0]->title, 'manager-skip.working-title', 'manager list did not retain working title' );
    catalogue_snapshot_check( 'members' === ( $actual[0]->access_mode ?? null ), 'manager-skip.working-access', 'manager list did not retain working access mode' );
    catalogue_snapshot_check( 'Working session 201' === ( $actual[0]->upcoming_sessions[0]['title'] ?? null ), 'manager-skip.working-syllabus', 'manager list did not retain working syllabus content' );
    catalogue_snapshot_check_cardinality( $wpdb, 'manager-skip', 0 );
} );

catalogue_snapshot_run( 'administrator-skip', static function() use ( $wpdb, $projection ): void {
    $course_id = 202;
    $revision_id = 700202;
    $working = catalogue_snapshot_base_course( $course_id, [ 'status' => 'draft', 'manager_user_id' => 99, 'published_revision_id' => $revision_id ] );
    catalogue_snapshot_set_candidates( $wpdb, [ $working ] );
    catalogue_snapshot_seed( $wpdb, $course_id, $revision_id, catalogue_snapshot_payload( $course_id, [ 'title' => 'Administrator should retain draft' ] ), 'draft' );
    $GLOBALS['catalogue_snapshot_is_admin'] = true;
    $actual = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 99, 'administrator-skip' );
    $GLOBALS['catalogue_snapshot_is_admin'] = false;
    catalogue_snapshot_check( 1 === count( $actual ) && 'Working title 202' === $actual[0]->title, 'administrator-skip.working-title', 'administrator list overlaid published snapshot on working draft' );
    catalogue_snapshot_check( 'Working session 202' === ( $actual[0]->upcoming_sessions[0]['title'] ?? null ), 'administrator-skip.working-syllabus', 'administrator list did not retain working syllabus content' );
    catalogue_snapshot_check_cardinality( $wpdb, 'administrator-skip', 0 );
} );

catalogue_snapshot_run( 'eligible-snapshot-id-selection', static function() use ( $wpdb, $projection ): void {
    $manager = catalogue_snapshot_base_course( 301, [ 'manager_user_id' => 11, 'published_revision_id' => 7301 ] );
    $visitor = catalogue_snapshot_base_course( 302, [ 'manager_user_id' => 9002, 'published_revision_id' => 7302 ] );
    $no_pointer = catalogue_snapshot_base_course( 303, [ 'published_revision_id' => 0 ] );
    catalogue_snapshot_set_candidates( $wpdb, [ $manager, $visitor, $no_pointer ] );
    catalogue_snapshot_seed( $wpdb, 301, 7301, catalogue_snapshot_payload( 301 ) );
    catalogue_snapshot_seed( $wpdb, 302, 7302, catalogue_snapshot_payload( 302 ) );
    $actual = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 11, 'eligible-snapshot-id-selection' );
    $by_id = [];
    foreach ( $actual as $course ) $by_id[ (int) $course->id ] = $course;
    catalogue_snapshot_check( 'Working title 301' === ( $by_id[301]->title ?? null ), 'eligible-snapshot-id-selection.manager', 'manager course was overlaid' );
    catalogue_snapshot_check( 'Published title 302' === ( $by_id[302]->title ?? null ), 'eligible-snapshot-id-selection.nonmanager', 'eligible nonmanager course was not overlaid' );
    catalogue_snapshot_check( ! isset( $by_id[303] ), 'eligible-snapshot-id-selection.no-pointer', 'course without a published revision was listed for a non-manager' );
    catalogue_snapshot_check_cardinality( $wpdb, 'eligible-snapshot-id-selection', 1, 0, [ 302 ] );
    catalogue_snapshot_check_bulk_contract( $wpdb, 'eligible-snapshot-id-selection', [ 301, 302 ] );
    catalogue_snapshot_check( 11 === (int) ( $by_id[301]->manager_user_id ?? 0 ) && 7000 + 301 === (int) ( $by_id[301]->instructor_id ?? 0 ), 'eligible-snapshot-id-selection.manager-identities', 'snapshot logic changed manager/instructor IDs on a managed row' );
    catalogue_snapshot_check( 9002 === (int) ( $by_id[302]->manager_user_id ?? 0 ) && 7000 + 302 === (int) ( $by_id[302]->instructor_id ?? 0 ), 'eligible-snapshot-id-selection.published-identities', 'published course overlay changed manager/instructor IDs' );
} );

catalogue_snapshot_run( 'mid-list-management-revocation-remains-fresh', static function() use ( $wpdb, $projection ): void {
    $first_id = 1;
    $second_id = 2;
    $first_pointer = 8801;
    $second_pointer = 8802;
    $first = catalogue_snapshot_base_course( $first_id, [ 'published_revision_id' => $first_pointer ] );
    $second = catalogue_snapshot_base_course( $second_id, [ 'published_revision_id' => $second_pointer ] );
    catalogue_snapshot_set_candidates( $wpdb, [ $first, $second ] );
    catalogue_snapshot_seed( $wpdb, $first_id, $first_pointer, catalogue_snapshot_payload( $first_id ) );
    catalogue_snapshot_seed( $wpdb, $second_id, $second_pointer, catalogue_snapshot_payload( $second_id ) );

    // Both rows have non-legacy manager IDs. A separate, revocable grant makes
    // course 2 manageable only until the first snapshot read finishes.
    Catalogue_Snapshot_Batch_Test_Access_Policy::$manage_grants = [ 9 => [ $second_id => true ] ];
    $wpdb->after_snapshot_read_calls = 0;
    $wpdb->after_snapshot_read = static function( array $requested_ids ) use ( $first_id, $second_id ): void {
        if ( ! in_array( $first_id, $requested_ids, true ) ) return;
        $grants = Catalogue_Snapshot_Batch_Test_Access_Policy::$manage_grants;
        $grants[9][ $second_id ] = false;
        Catalogue_Snapshot_Batch_Test_Access_Policy::$manage_grants = $grants;
    };

    try {
        $actual = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 9, 'mid-list-management-revocation-remains-fresh' );
        $by_id = [];
        foreach ( $actual as $course ) $by_id[ (int) $course->id ] = $course;
        catalogue_snapshot_check( 'Published title 1' === ( $by_id[ $first_id ]->title ?? null ), 'mid-list-management-revocation.first-published', 'first non-manager row did not use its published snapshot' );
        catalogue_snapshot_check( 'Published title 2' === ( $by_id[ $second_id ]->title ?? null ), 'mid-list-management-revocation.second-published', 'course 2 reused an earlier manager decision after its grant was revoked' );
        catalogue_snapshot_check( false === ( $by_id[ $second_id ]->capabilities['can_manage_course'] ?? true ), 'mid-list-management-revocation.second-capability', 'course 2 retained a manage capability after the grant was revoked' );
        catalogue_snapshot_check( 8000 + $second_id === (int) ( $by_id[ $second_id ]->manager_user_id ?? 0 ) && 7000 + $second_id === (int) ( $by_id[ $second_id ]->instructor_id ?? 0 ), 'mid-list-management-revocation.raw-identities', 'revocation fixture changed the raw manager/instructor identities' );
        catalogue_snapshot_check_cardinality( $wpdb, 'mid-list-management-revocation-remains-fresh', 1, 0, [ $first_id, $second_id ] );
        catalogue_snapshot_check_bulk_contract( $wpdb, 'mid-list-management-revocation-remains-fresh', [ $first_id, $second_id ] );
        catalogue_snapshot_check( 1 === $wpdb->after_snapshot_read_calls && null === $wpdb->after_snapshot_read, 'mid-list-management-revocation.one-shot', 'after-snapshot-read revocation callback did not run exactly once' );
    } finally {
        Catalogue_Snapshot_Batch_Test_Access_Policy::$manage_grants = null;
        $wpdb->after_snapshot_read = null;
    }
} );

catalogue_snapshot_run( 'translation-workspace-versus-catalogue', static function() use ( $wpdb, $projection ): void {
    $course_id = 401;
    $revision_id = 7401;
    $working = catalogue_snapshot_base_course( $course_id, [ 'published_revision_id' => $revision_id ] );
    catalogue_snapshot_set_candidates( $wpdb, [ $working ] );
    $wpdb->assignments = [ [ 'course_id' => $course_id, 'translator_user_id' => 55, 'language_code' => 'fr' ] ];
    catalogue_snapshot_seed( $wpdb, $course_id, $revision_id, catalogue_snapshot_payload( $course_id ) );

    $translation_cards = catalogue_snapshot_call( $wpdb, $projection, 'translations', 55, 'translation-workspace' );
    catalogue_snapshot_check( 1 === count( $translation_cards ) && 'Working title 401' === $translation_cards[0]->title, 'translation-workspace.working-data', 'assigned translator workspace did not retain working content' );
    catalogue_snapshot_check( [ 'fr' ] === ( $translation_cards[0]->capabilities['assigned_translation_languages'] ?? null ), 'translation-workspace.assignment', 'assigned language was not projected for the translator fixture' );
    catalogue_snapshot_check_cardinality( $wpdb, 'translation-workspace', 0 );

    $catalogue_cards = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 55, 'translator-ordinary-catalogue' );
    catalogue_snapshot_check( 1 === count( $catalogue_cards ) && 'Published title 401' === $catalogue_cards[0]->title, 'translator-ordinary-catalogue.published-data', 'ordinary catalogue did not use the same assigned course published snapshot' );
    catalogue_snapshot_check_cardinality( $wpdb, 'translator-ordinary-catalogue', 1, 0, [ $course_id ] );
    catalogue_snapshot_check_bulk_contract( $wpdb, 'translator-ordinary-catalogue', [ $course_id ] );
} );

catalogue_snapshot_run( 'invalid-or-unavailable-snapshots-fall-back', static function() use ( $wpdb, $projection ): void {
    $fixtures = [
        [ 'id' => 501, 'pointer' => 0, 'status' => 'published', 'payload' => null, 'state' => 'published', 'label' => 'missing pointer' ],
        [ 'id' => 502, 'pointer' => 7502, 'status' => 'published', 'payload' => null, 'state' => 'published', 'label' => 'missing revision' ],
        [ 'id' => 503, 'pointer' => 7503, 'status' => 'published', 'payload' => catalogue_snapshot_payload( 503 ), 'state' => 'candidate', 'label' => 'candidate revision' ],
        [ 'id' => 504, 'pointer' => 7504, 'status' => 'archived', 'payload' => catalogue_snapshot_payload( 504 ), 'state' => 'published', 'label' => 'archived active read' ],
        [ 'id' => 505, 'pointer' => 7505, 'status' => 'published', 'payload' => '{malformed json', 'state' => 'published', 'label' => 'malformed JSON' ],
        [ 'id' => 506, 'pointer' => 7506, 'status' => 'published', 'payload' => '[]', 'state' => 'published', 'label' => 'empty decoded array' ],
    ];
    $courses = [];
    $requested_ids = [];
    foreach ( $fixtures as $fixture ) {
        $courses[] = catalogue_snapshot_base_course( $fixture['id'], [
            'status' => $fixture['status'],
            'published_revision_id' => $fixture['pointer'],
        ] );
        $wpdb->current_courses[ $fixture['id'] ] = [
            'id' => $fixture['id'],
            'status' => $fixture['status'],
            'published_revision_id' => $fixture['pointer'],
        ];
        if ( $fixture['pointer'] > 0 ) {
            $requested_ids[] = $fixture['id'];
            if ( null !== $fixture['payload'] ) {
                $wpdb->revisions[ $fixture['pointer'] ] = [
                    'id' => $fixture['pointer'],
                    'course_id' => $fixture['id'],
                    'revision_state' => $fixture['state'],
                    'payload' => is_string( $fixture['payload'] ) ? $fixture['payload'] : json_encode( $fixture['payload'], JSON_THROW_ON_ERROR ),
                ];
            }
        }
    }
    catalogue_snapshot_set_candidates( $wpdb, $courses );
    $actual = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 77, 'invalid-or-unavailable-snapshots-fall-back' );
    $by_id = [];
    foreach ( $actual as $course ) $by_id[ (int) $course->id ] = $course;
    foreach ( $fixtures as $fixture ) {
        $course = $by_id[ $fixture['id'] ] ?? null;
        // A published course whose snapshot cannot be read is left out for a visitor. An archived course
        // keeps the working read it has always had.
        $expected_listed = 'archived' === $fixture['status'];
        catalogue_snapshot_check( $expected_listed === is_object( $course ), 'fallback.' . $fixture['id'] . '.present', $fixture['label'] . ( $expected_listed ? ' fixture was omitted' : ' fixture was listed' ) );
        if ( is_object( $course ) ) {
            catalogue_snapshot_check( 'Working title ' . $fixture['id'] === $course->title, 'fallback.' . $fixture['id'] . '.title', $fixture['label'] . ' did not keep working title' );
            catalogue_snapshot_check( 'members' === $course->access_mode, 'fallback.' . $fixture['id'] . '.access', $fixture['label'] . ' did not keep working access mode' );
            catalogue_snapshot_check( 'Working session ' . $fixture['id'] === ( $course->upcoming_sessions[0]['title'] ?? null ), 'fallback.' . $fixture['id'] . '.syllabus', $fixture['label'] . ' did not retain working syllabus' );
        }
    }
    catalogue_snapshot_check_cardinality( $wpdb, 'invalid-or-unavailable-snapshots-fall-back', 1, 0, $requested_ids );
    catalogue_snapshot_check_bulk_contract( $wpdb, 'invalid-or-unavailable-snapshots-fall-back', $requested_ids );
} );

catalogue_snapshot_run( 'anonymous-uses-published-access-mode', static function() use ( $wpdb, $projection ): void {
    $course_id = 601;
    $revision_id = 7601;
    $working = catalogue_snapshot_base_course( $course_id, [ 'access_mode' => 'members', 'published_revision_id' => $revision_id ] );
    $payload = catalogue_snapshot_payload( $course_id, [ 'access_mode' => 'public', 'requires_enrollment' => 0 ] );
    catalogue_snapshot_set_candidates( $wpdb, [ $working ] );
    catalogue_snapshot_seed( $wpdb, $course_id, $revision_id, $payload );
    $actual = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 0, 'anonymous-uses-published-access-mode' );
    catalogue_snapshot_check( 1 === count( $actual ), 'anonymous-uses-published-access-mode.visible', 'published public course was hidden from anonymous catalogue' );
    if ( 1 === count( $actual ) ) {
        catalogue_snapshot_check( 'public' === $actual[0]->access_mode, 'anonymous-uses-published-access-mode.overlay', 'working members access mode replaced published public mode' );
        catalogue_snapshot_check( true === ( $actual[0]->capabilities['can_view_content'] ?? false ), 'anonymous-uses-published-access-mode.capability', 'anonymous content capability was calculated from working access instead of published access' );
    }
    catalogue_snapshot_check_cardinality( $wpdb, 'anonymous-uses-published-access-mode', 1, 0, [ $course_id ] );
} );

catalogue_snapshot_run( 'same-service-observes-pointer-change-and-revocation', static function() use ( $wpdb, $projection ): void {
    $course_id = 701;
    $first_pointer = 7701;
    $second_pointer = 7702;
    $working = catalogue_snapshot_base_course( $course_id, [ 'published_revision_id' => $first_pointer ] );
    catalogue_snapshot_set_candidates( $wpdb, [ $working ] );
    catalogue_snapshot_seed( $wpdb, $course_id, $first_pointer, catalogue_snapshot_payload( $course_id, [ 'title' => 'Published generation one' ] ) );

    $first = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 77, 'freshness-first-read' );
    catalogue_snapshot_check( 'Published generation one' === ( $first[0]->title ?? null ), 'freshness-first-read.current-payload', 'first read did not expose the current published payload' );
    catalogue_snapshot_check_cardinality( $wpdb, 'freshness-first-read', 1, 0, [ $course_id ] );

    $wpdb->current_courses[ $course_id ]['published_revision_id'] = $second_pointer;
    $wpdb->revisions[ $second_pointer ] = [
        'id' => $second_pointer,
        'course_id' => $course_id,
        'revision_state' => 'published',
        'payload' => json_encode( catalogue_snapshot_payload( $course_id, [ 'title' => 'Published generation two' ] ), JSON_THROW_ON_ERROR ),
    ];
    $working->published_revision_id = $second_pointer;
    $second = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 77, 'freshness-pointer-change' );
    catalogue_snapshot_check( 'Published generation two' === ( $second[0]->title ?? null ), 'freshness-pointer-change.current-payload', 'same projection service reused the previous pointer or snapshot result' );
    catalogue_snapshot_check_cardinality( $wpdb, 'freshness-pointer-change', 1, 0, [ $course_id ] );

    $wpdb->current_courses[ $course_id ]['published_revision_id'] = 0;
    $working->published_revision_id = 0;
    $revoked = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 77, 'freshness-revocation' );
    catalogue_snapshot_check( [] === $revoked, 'freshness-revocation.not-listed', 'a course whose published revision was revoked was still listed for a non-manager' );
    catalogue_snapshot_check_cardinality( $wpdb, 'freshness-revocation', 0 );
} );

catalogue_snapshot_run( 'my-learning-projects-voluntary-enrollment-capabilities', static function() use ( $wpdb, $projection ): void {
    $statuses = [
        801 => 'active',
        802 => 'completed',
        803 => 'pending',
        804 => 'dropped',
        805 => 'withdrawn',
        806 => 'withdrawn_completed',
    ];
    $wpdb->enrollments = [];
    $courses_by_status = [];
    foreach ( $statuses as $course_id => $status ) {
        $wpdb->enrollments[] = [ 'user_id' => 11, 'course_id' => $course_id, 'status' => $status ];
        $courses_by_status[ $status ] = catalogue_snapshot_base_course( $course_id, [ 'access_mode' => 'enrollment' ] );
    }

    // Published courses hold a readable published revision, as the catalogue requires.
    foreach ( $courses_by_status as $course ) {
        $course_id = (int) $course->id;
        $pointer = 8000 + $course_id;
        $course->published_revision_id = $pointer;
        $wpdb->current_courses[ $course_id ] = [ 'id' => $course_id, 'status' => 'published', 'published_revision_id' => $pointer ];
        $wpdb->revisions[ $pointer ] = [
            'id' => $pointer,
            'course_id' => $course_id,
            'revision_state' => 'published',
            'payload' => json_encode( catalogue_snapshot_payload( $course_id ), JSON_THROW_ON_ERROR ),
        ];
    }
    $participating_courses = [ $courses_by_status['active'], $courses_by_status['completed'] ];
    catalogue_snapshot_set_candidates( $wpdb, $participating_courses );
    $my_learning = catalogue_snapshot_call( $wpdb, $projection, 'mine', 11, 'my-learning-participants' );
    $my_learning_by_id = [];
    foreach ( $my_learning as $course ) $my_learning_by_id[ (int) $course->id ] = $course;
    foreach ( [ 801, 802 ] as $course_id ) {
        catalogue_snapshot_check(
            true === ( $my_learning_by_id[ $course_id ]->capabilities['can_leave'] ?? false ),
            "my-learning-participants.{$course_id}.can-leave",
            'active/completed My Learning participant did not receive the leave capability'
        );
        catalogue_snapshot_check(
            false === ( $my_learning_by_id[ $course_id ]->capabilities['can_enroll'] ?? true ),
            "my-learning-participants.{$course_id}.not-enrollable",
            'active/completed My Learning participant remained eligible for a duplicate enrollment'
        );
    }

    catalogue_snapshot_set_candidates( $wpdb, array_values( $courses_by_status ) );
    $catalogue = catalogue_snapshot_call( $wpdb, $projection, 'catalog', 11, 'my-learning-nonparticipant-capabilities' );
    $catalogue_by_id = [];
    foreach ( $catalogue as $course ) $catalogue_by_id[ (int) $course->id ] = $course;
    foreach ( [ 803, 804 ] as $course_id ) {
        catalogue_snapshot_check(
            false === ( $catalogue_by_id[ $course_id ]->capabilities['can_enroll'] ?? true ),
            "my-learning-nonparticipant-capabilities.{$course_id}.not-enrollable",
            'pending/dropped enrollment was allowed to self-reactivate'
        );
        catalogue_snapshot_check(
            false === ( $catalogue_by_id[ $course_id ]->capabilities['can_leave'] ?? true ),
            "my-learning-nonparticipant-capabilities.{$course_id}.not-leavable",
            'pending/dropped enrollment received a leave capability'
        );
    }
    foreach ( [ 805, 806 ] as $course_id ) {
        catalogue_snapshot_check(
            true === ( $catalogue_by_id[ $course_id ]->capabilities['can_enroll'] ?? false ),
            "my-learning-nonparticipant-capabilities.{$course_id}.rejoinable",
            'voluntarily withdrawn enrollment did not remain eligible to rejoin'
        );
        catalogue_snapshot_check(
            false === ( $catalogue_by_id[ $course_id ]->capabilities['can_leave'] ?? true ),
            "my-learning-nonparticipant-capabilities.{$course_id}.not-leavable",
            'withdrawn enrollment received a second leave capability'
        );
    }
    catalogue_snapshot_check(
        1 === $wpdb->counters['enrollment_status_get_results'],
        'my-learning-nonparticipant-capabilities.single-enrollment-query',
        'status projection added more than one enrollment read for the complete course list',
        'cardinality'
    );
} );

$behavior_failures = count( Catalogue_Snapshot_Batch_Test_Results::$failures['behavior'] );
$cardinality_failures = count( Catalogue_Snapshot_Batch_Test_Results::$failures['cardinality'] );
$stub_failures = count( Catalogue_Snapshot_Batch_Test_Results::$failures['stub'] );
printf(
    "Catalogue snapshot batch test: %d assertions; %d cardinality failures; %d behavioral failures; %d stub/runtime failures.\n",
    Catalogue_Snapshot_Batch_Test_Results::$assertions,
    $cardinality_failures,
    $behavior_failures,
    $stub_failures
);
foreach ( Catalogue_Snapshot_Batch_Test_Results::$failures as $category => $failures ) {
    foreach ( $failures as $failure ) fwrite( STDERR, "FAIL [{$category}] {$failure}\n" );
}
if ( $behavior_failures || $cardinality_failures || $stub_failures ) exit( 1 );
echo "Catalogue snapshot batch test passed.\n";
