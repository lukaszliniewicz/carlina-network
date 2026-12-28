<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

function current_user_can( $capability ) {
    unset( $capability );
    return false;
}

function wp_list_pluck( array $list, $field ) {
    return array_map( static function( $row ) use ( $field ) {
        return is_object( $row ) ? ( $row->{$field} ?? null ) : ( $row[$field] ?? null );
    }, $list );
}

function absint( $value ) {
    return abs( (int) $value );
}

class IARF_LMS_Access_Policy {
    public static $network_member = false;

    public static function is_network_member( $user_id ) {
        unset( $user_id );
        return self::$network_member;
    }

    public static function course( $course_id ) {
        return (object) [ 'id' => (int) $course_id, 'manager_user_id' => 0, 'instructor_id' => 0 ];
    }

    public static function can_manage( $course, $user_id ) {
        return is_object( $course ) && (int) ( $course->manager_user_id ?? 0 ) > 0
            && (int) $course->manager_user_id === (int) $user_id;
    }
}

class IARF_LMS_Course_Staff_Repository {
    public static $available = false;
    public static $availability_calls = 0;

    public function is_available() {
        ++self::$availability_calls;
        return self::$available;
    }
}

class IARF_LMS_Localization_Service {
    public static function normalize_language( $language ) {
        return strtolower( trim( (string) $language ) );
    }
}

class IARF_LMS_Contributor_Service {
    public function attach_to_courses( array $courses, $user_id ) {
        unset( $user_id );
        return $courses;
    }
}

class Search_Candidate_DB {
    public $prefix = 'wp_';
    public $queries = [];
    public $column_queries = [];
    public $prepare_calls = [];
    public $available_tables = [];
    public $translation_assignments = [];
    public $calendar_rows = [];
    public $reminder_course_ids = [];
    public $library_version_rows = [];
    public $get_var_calls = 0;
    public $get_results_calls = 0;
    public $get_col_calls = 0;
    public $result_modes = [];
    public $last_error = '';

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $this->prepare_calls[] = [ 'query' => (string) $query, 'arguments' => $args ];
        foreach ( $args as $value ) {
            $query = preg_replace_callback( '/(?<!%)%[sdi]/', static function( $match ) use ( &$value ) {
                $placeholder = $match[0];
                $replacement = $placeholder === '%d'
                    ? (string) (int) $value
                    : ( $placeholder === '%i' ? (string) $value : "'" . addslashes( (string) $value ) . "'" );
                $value = null;
                return $replacement;
            }, $query, 1 );
        }
        return $query;
    }

    public function get_var( $query ) {
        ++$this->get_var_calls;
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", (string) $query, $matches ) ) {
            return in_array( $matches[1], $this->available_tables, true ) ? $matches[1] : null;
        }
        return null;
    }

    public function get_results( $query, $output = null ) {
        ++$this->get_results_calls;
        $this->queries[] = (string) $query;
        $this->result_modes[] = $output;
        if ( false !== strpos( (string) $query, 'SELECT course_id,language_code FROM' ) ) return $this->translation_assignments;
        if ( false !== strpos( (string) $query, 'SELECT c.id AS course_id,r.payload' ) ) return $this->calendar_rows;
        if ( false !== strpos( (string) $query, 'SELECT id,start_date,reminder_sent FROM wp_iarf_lms_syllabus' ) ) return [];
        if ( false !== strpos( (string) $query, 'FROM wp_free_library_item_versions' ) ) return $this->library_version_rows;
        return [];
    }

    public function get_col( $query ) {
        ++$this->get_col_calls;
        $this->column_queries[] = (string) $query;
        if ( false !== strpos( (string) $query, 'SELECT DISTINCT course_id FROM' ) && false !== strpos( (string) $query, 'iarf_lms_course_languages' ) ) {
            return array_map( static fn( $row ) => (string) $row['course_id'], $this->translation_assignments );
        }
        if ( false !== strpos( (string) $query, 'SELECT language_code FROM' ) && false !== strpos( (string) $query, 'iarf_lms_course_languages' ) ) {
            $course_id = preg_match( '/course_id = (\d+)/', (string) $query, $match ) ? (int) $match[1] : 0;
            $out = [];
            foreach ( $this->translation_assignments as $row ) {
                if ( (int) $row['course_id'] === $course_id ) $out[] = (string) $row['language_code'];
            }
            return $out;
        }
        if ( false !== strpos( (string) $query, 'SELECT id FROM wp_iarf_lms_courses' ) ) return $this->reminder_course_ids;
        return [];
    }

    public function get_row( $query, $output = null ) {
        if ( false !== strpos( (string) $query, 'iarf_lms_course_languages' ) ) {
            $course_id = preg_match( '/course_id = (\d+)/', (string) $query, $match ) ? (int) $match[1] : 0;
            $language = preg_match( "/language_code = '([^']*)'/", (string) $query, $match ) ? $match[1] : '';
            foreach ( $this->translation_assignments as $row ) {
                if ( (int) $row['course_id'] === $course_id && (string) $row['language_code'] === $language ) {
                    $found = [ 'translator_user_id' => 88, 'reviewer_user_id' => 0 ];
                    return 'ARRAY_A' === $output ? $found : (object) $found;
                }
            }
            return null;
        }
        return null;
    }

    public function reset_recording() {
        $this->queries = [];
        $this->column_queries = [];
        $this->prepare_calls = [];
        $this->get_var_calls = 0;
        $this->get_results_calls = 0;
        $this->get_col_calls = 0;
        $this->result_modes = [];
    }
}

function candidate_limit_assert( bool $condition, string $message ): void {
    ++$GLOBALS['candidate_limit_assertions'];
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function candidate_limit_find_prepare( array $prepare_calls, string $query_fragment ): ?array {
    foreach ( $prepare_calls as $call ) {
        if ( false !== strpos( $call['query'], $query_fragment ) ) return $call;
    }
    return null;
}

function candidate_limit_courses_query( $wpdb ) {
    $found = null;
    foreach ( $wpdb->queries as $executed ) {
        if ( false !== strpos( $executed, 'FROM wp_iarf_lms_courses c' ) ) {
            $found = $executed;
        }
    }
    return $found;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php';

$wpdb = new Search_Candidate_DB();
$GLOBALS['wpdb'] = $wpdb;
$projection = new IARF_LMS_Course_Projection_Service();
$candidate_limit_assertions = 0;

$projection->get_courses( 'catalog', 0 );
$unbounded_query = end( $wpdb->queries );
candidate_limit_assert(
    preg_match( '/ORDER BY c\.created_at DESC\s*$/', $unbounded_query ) === 1,
    'existing callers retain the unbounded catalogue projection'
);

$projection->get_courses( 'catalog', 0, [ 'candidate_limit' => 120 ] );
$bounded_query = end( $wpdb->queries );
candidate_limit_assert(
    preg_match( '/ORDER BY c\.created_at DESC LIMIT 120\s*$/', $bounded_query ) === 1,
    'explicit search projection limit is applied to the course fetch'
);
candidate_limit_assert(
    str_contains( $bounded_query, "c.status IN ('published', 'archived')" ),
    'bounded catalogue fetch preserves the published-snapshot status gate'
);

$projection->get_courses( 'catalog', 0, [ 'candidate_limit' => 999 ] );
candidate_limit_assert(
    preg_match( '/ORDER BY c\.created_at DESC LIMIT 120\s*$/', end( $wpdb->queries ) ) === 1,
    'explicit candidate limits are capped at 120'
);

$projection->get_courses( 'catalog', 0, [ 'candidate_limit' => 0 ] );
candidate_limit_assert(
    preg_match( '/ORDER BY c\.created_at DESC LIMIT 1\s*$/', end( $wpdb->queries ) ) === 1,
    'explicit candidate limits stay finite at the lower bound'
);

$wpdb->reset_recording();
IARF_LMS_Access_Policy::$network_member = true;
IARF_LMS_Course_Staff_Repository::$available = true;
IARF_LMS_Course_Staff_Repository::$availability_calls = 0;
$projection->get_courses( 'instructor', 73 );
$staff_binding = candidate_limit_find_prepare( $wpdb->prepare_calls, 'c.manager_user_id = %d' );
$staff_query = candidate_limit_courses_query( $wpdb );
candidate_limit_assert( 1 === IARF_LMS_Course_Staff_Repository::$availability_calls, 'available staff repository is checked exactly once' );
candidate_limit_assert( null !== $staff_binding && [ 73, 73, 73 ] === $staff_binding['arguments'], 'available instructor branch binds manager, legacy instructor, and staff user IDs in order' );
candidate_limit_assert( null !== $staff_binding && false !== strpos( $staff_binding['query'], 'OR EXISTS (' ) && false !== strpos( $staff_binding['query'], "cs.status = 'active'" ), 'available instructor branch includes the active staff predicate' );
candidate_limit_assert( false !== strpos( $staff_query, 'FROM wp_iarf_lms_course_staff cs' ) && false !== strpos( $staff_query, 'cs.user_id = 73' ), 'available instructor branch retains the staff query and actor binding' );

$wpdb->reset_recording();
IARF_LMS_Course_Staff_Repository::$available = false;
IARF_LMS_Course_Staff_Repository::$availability_calls = 0;
$projection->get_courses( 'instructor', 73 );
$legacy_instructor_binding = candidate_limit_find_prepare( $wpdb->prepare_calls, 'c.manager_user_id = %d' );
$legacy_instructor_query = end( $wpdb->queries );
candidate_limit_assert( 1 === IARF_LMS_Course_Staff_Repository::$availability_calls, 'unavailable staff repository is checked exactly once' );
candidate_limit_assert( null !== $legacy_instructor_binding && [ 73, 73 ] === $legacy_instructor_binding['arguments'], 'unavailable instructor branch retains the two legacy actor bindings' );
candidate_limit_assert( null !== $legacy_instructor_binding && false === strpos( $legacy_instructor_binding['query'], 'EXISTS (' ) && false === strpos( $legacy_instructor_query, 'iarf_lms_course_staff' ), 'unavailable instructor branch omits the staff predicate' );

$wpdb->reset_recording();
$projection->get_courses( 'mine', 81, [ 'candidate_limit' => 37 ] );
$mine_binding = candidate_limit_find_prepare( $wpdb->prepare_calls, ' AND c.id IN (SELECT course_id FROM wp_iarf_lms_enrollment WHERE user_id = %d' );
$candidate_binding = candidate_limit_find_prepare( $wpdb->prepare_calls, ' LIMIT %d' );
$mine_query = candidate_limit_courses_query( $wpdb );
candidate_limit_assert( null !== $mine_binding && [ 81 ] === $mine_binding['arguments'], 'mine scope binds its actor ID' );
candidate_limit_assert( null !== $candidate_binding && [ 37 ] === $candidate_binding['arguments'], 'candidate limit is separately bound as an integer parameter' );
candidate_limit_assert( preg_match( '/ORDER BY c\.created_at DESC LIMIT 37\s*$/', $mine_query ) === 1, 'mine query retains its explicit candidate limit' );

$wpdb->reset_recording();
$wpdb->available_tables = [ 'wp_iarf_lms_course_languages' ];
$wpdb->translation_assignments = [
    [ 'course_id' => 42, 'language_code' => 'fr' ],
    [ 'course_id' => 68, 'language_code' => 'ja' ],
];
IARF_LMS_Translation_Access::reset_cache();
$projection->get_courses( 'translations', 88 );
$translation_binding = candidate_limit_find_prepare( $wpdb->prepare_calls, 'AND c.id IN (%d,%d)' );
$translation_query = candidate_limit_courses_query( $wpdb );
candidate_limit_assert( null !== $translation_binding && [ 42, 68 ] === $translation_binding['arguments'], 'assigned translation course IDs remain bound in assignment order' );
candidate_limit_assert( false !== strpos( $translation_query, 'AND c.id IN (42,68)' ), 'translations query retains its assigned-course filter' );

$wpdb->reset_recording();
$wpdb->calendar_rows = [ [ 'course_id' => 42, 'payload' => json_encode( [
    'course' => [ 'id' => 42, 'slug' => 'course-42', 'title' => 'Published 42', 'timezone' => 'UTC' ],
    'syllabus' => [ [ 'id' => 501, 'parent_id' => 0, 'title' => 'Session', 'start_date' => '2026-10-02 10:00:00', 'duration_minutes' => 60 ] ],
] ) ] ];
$from_mysql = '2026-10-01 00:00:00';
$to_mysql = '2026-11-01 00:00:00';
$calendar_rows = IARF_LMS_Course_Projection_Service::calendar_rows_for_courses( [ 42, 68, 42, 0 ], $from_mysql, $to_mysql );
$calendar_binding = candidate_limit_find_prepare( $wpdb->prepare_calls, 'SELECT c.id AS course_id,r.payload' );
candidate_limit_assert( 1 === count( $calendar_rows ) && 501 === (int) $calendar_rows[0]->id && 42 === (int) $calendar_rows[0]->course_id, 'calendar projection returns published slots of the requested courses' );
candidate_limit_assert( null !== $calendar_binding && [ 'wp_iarf_lms_courses', 'wp_iarf_lms_course_revisions', 42, 68 ] === $calendar_binding['arguments'], 'calendar projection reads deduplicated course IDs in one snapshot batch' );
candidate_limit_assert( 2 === $wpdb->get_results_calls && 0 === $wpdb->get_var_calls, 'calendar projection runs one snapshot batch and one delivery-state read, no table probes' );

$wpdb->reset_recording();
$wpdb->available_tables = [ 'wp_iarf_lms_courses' ];
$wpdb->reminder_course_ids = [ 42, 68 ];
$reminder_ids = IARF_LMS_Course_Projection_Service::reminder_enabled_course_ids( [ 42, 68, 42, 0 ] );
$reminder_binding = candidate_limit_find_prepare( $wpdb->prepare_calls, 'SELECT id FROM wp_iarf_lms_courses' );
$reminder_query = end( $wpdb->column_queries );
candidate_limit_assert( [ 42, 68 ] === $reminder_ids, 'reminder query returns the selected course ID list' );
candidate_limit_assert( null !== $reminder_binding && [ 42, 68 ] === $reminder_binding['arguments'], 'reminder query binds deduplicated positive course IDs once' );
candidate_limit_assert( 1 === $wpdb->get_col_calls && false !== strpos( $reminder_query, 'id IN (42,68)' ), 'reminder IDs are hydrated by one batch query' );

$wpdb->reset_recording();
$wpdb->library_version_rows = [
    (object) [ 'id' => 10, 'original_filename' => 'ten.pdf' ],
    (object) [ 'id' => 20, 'original_filename' => 'twenty.vtt' ],
    (object) [ 'id' => 30, 'original_filename' => 'thirty.pdf' ],
];
$version_loader = new ReflectionMethod( IARF_LMS_Course_Projection_Service::class, 'library_versions_for_ids' );
$version_loader->setAccessible( true );
$version_ids = [ 10, 20, 10, 0, 20, 30 ];
$versions = $version_loader->invoke( $projection, $version_ids );
$version_binding = candidate_limit_find_prepare( $wpdb->prepare_calls, 'SELECT id, original_filename' );
$version_query = end( $wpdb->queries );
candidate_limit_assert( [ 10, 20, 30 ] === array_keys( $versions ) && 'twenty.vtt' === $versions[20]->original_filename, 'Library versions are returned keyed by each unique referenced ID' );
candidate_limit_assert( null !== $version_binding && [ 10, 20, 30 ] === $version_binding['arguments'], 'Library file/subtitle duplicate IDs are normalized and bound once in encounter order' );
candidate_limit_assert( 1 === $wpdb->get_results_calls && false !== strpos( $version_query, 'id IN (10,20,30)' ), 'Library version references use exactly one batch query' );
$wpdb->reset_recording();
candidate_limit_assert( [] === $version_loader->invoke( $projection, [] ), 'empty Library version input returns an empty map' );
$empty_version_query_counts = [ count( $wpdb->prepare_calls ), $wpdb->get_var_calls, $wpdb->get_results_calls, $wpdb->get_col_calls ];
candidate_limit_assert( [ 0, 0, 0, 0 ] === $empty_version_query_counts, 'empty Library version input performs zero database queries: ' . implode( '/', $empty_version_query_counts ) );

echo "Search course candidate limit tests passed ({$candidate_limit_assertions} assertions).\n";
