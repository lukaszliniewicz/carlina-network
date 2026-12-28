<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    private string $code;

    public function __construct( string $code, $message = '', $data = [] ) {
        $this->code = $code;
        unset( $message, $data );
    }

    public function get_error_code(): string {
        return $this->code;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function absint( $value ): int {
    return abs( (int) $value );
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
}

function get_current_user_id(): int {
    return 7;
}

function get_option( $key, $default = false ) {
    if ( 'iarf_lms_localization_migration_pending' === $key ) {
        return $GLOBALS['catalogue_staff_migration_pending'] ?? $default;
    }
    if ( 'iarf_lms_db_version' === $key ) {
        return $GLOBALS['catalogue_staff_db_version'] ?? $default;
    }
    return $default;
}

function rest_ensure_response( $value ) {
    return $value;
}

final class Catalogue_Staff_Read_Cache_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $table_exists = true;
    public bool $fail_availability = false;
    public bool $fail_row = false;
    public bool $commit_then_fail_insert = false;
    public bool $commit_then_fail_update = false;
    public array $rows = [];
    public int $table_checks = 0;
    public int $row_reads = 0;
    public int $list_reads = 0;
    public int $count_reads = 0;
    public int $user_id_reads = 0;
    public int $insert_attempts = 0;
    public int $update_attempts = 0;

    public function prepare( $query, ...$arguments ): string {
        if ( 1 === count( $arguments ) && is_array( $arguments[0] ) ) $arguments = $arguments[0];
        foreach ( $arguments as $argument ) {
            $replacement = is_int( $argument )
                ? (string) $argument
                : "'" . addslashes( (string) $argument ) . "'";
            $query = preg_replace_callback(
                '/%[ds]/',
                static function() use ( $replacement ): string { return $replacement; },
                (string) $query,
                1
            );
        }
        return (string) $query;
    }

    public function get_var( $query ) {
        $query = (string) $query;
        if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) {
            $this->table_checks++;
            if ( $this->fail_availability ) {
                $this->last_error = 'simulated SHOW TABLES failure';
                return null;
            }
            $this->last_error = '';
            if ( ! preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $match ) ) {
                throw new RuntimeException( 'Availability query did not include a prepared table name.' );
            }
            return $this->table_exists ? $match[1] : null;
        }
        if ( false !== strpos( $query, 'SELECT COUNT(*)' ) ) {
            $this->count_reads++;
            $this->last_error = '';
            return 2;
        }
        throw new RuntimeException( 'Unexpected get_var query in the strict fixture.' );
    }

    public function get_row( $query, $output = null ) {
        $query = (string) $query;
        $expected_table = 'FROM ' . $this->prefix . 'iarf_lms_course_staff';
        if ( false === strpos( $query, $expected_table ) ) {
            throw new RuntimeException( 'Unexpected get_row query in the strict fixture.' );
        }
        $this->row_reads++;
        if ( $this->fail_row ) {
            $this->last_error = 'simulated relationship read failure';
            return null;
        }
        $this->last_error = '';
        if ( ! preg_match( '/WHERE course_id = (\\d+) AND user_id = (\\d+)/', $query, $match ) ) {
            throw new RuntimeException( 'Relationship query did not retain course and user identity.' );
        }
        $key = (int) $match[1] . ':' . (int) $match[2];
        $row = $this->rows[ $key ] ?? null;
        if ( false !== strpos( $query, "AND status = 'active'" ) && 'active' !== ( $row['status'] ?? '' ) ) {
            $row = null;
        }
        if ( null !== $row && ARRAY_A !== $output ) {
            throw new RuntimeException( 'Relationship reads must retain associative output.' );
        }
        return $row;
    }

    public function get_results( $query, $output = null ): array {
        $query = (string) $query;
        if ( false === strpos( $query, 'FROM ' . $this->prefix . 'iarf_lms_course_staff cs' ) ) {
            throw new RuntimeException( 'Unexpected get_results query in the strict fixture.' );
        }
        $this->list_reads++;
        $this->last_error = '';
        unset( $output );
        return [];
    }

    public function get_col( $query ): array {
        $query = (string) $query;
        if ( false === strpos( $query, 'FROM ' . $this->prefix . 'iarf_lms_course_staff' ) ) {
            throw new RuntimeException( 'Unexpected get_col query in the strict fixture.' );
        }
        $this->user_id_reads++;
        $this->last_error = '';
        return [ 9, 11 ];
    }

    public function insert( $table, $data ) {
        if ( $table !== $this->prefix . 'iarf_lms_course_staff' ) {
            throw new RuntimeException( 'Unexpected insert table in the strict fixture.' );
        }
        $this->insert_attempts++;
        $key = (int) $data['course_id'] . ':' . (int) $data['user_id'];
        if ( $this->commit_then_fail_insert ) {
            $this->commit_then_fail_insert = false;
            $this->rows[ $key ] = array_merge( [ 'id' => count( $this->rows ) + 1 ], $data );
            $this->last_error = 'simulated uncertain insert';
            return false;
        }
        $this->rows[ $key ] = array_merge( [ 'id' => count( $this->rows ) + 1 ], $data );
        $this->last_error = '';
        return 1;
    }

    public function update( $table, $data, $where ) {
        if ( $table !== $this->prefix . 'iarf_lms_course_staff' ) {
            throw new RuntimeException( 'Unexpected update table in the strict fixture.' );
        }
        $this->update_attempts++;
        $key = (int) $where['course_id'] . ':' . (int) $where['user_id'];
        if ( $this->commit_then_fail_update ) {
            $this->commit_then_fail_update = false;
            if ( isset( $this->rows[ $key ] ) ) $this->rows[ $key ] = array_merge( $this->rows[ $key ], $data );
            $this->last_error = 'simulated uncertain update';
            return false;
        }
        if ( isset( $this->rows[ $key ] ) ) $this->rows[ $key ] = array_merge( $this->rows[ $key ], $data );
        $this->last_error = '';
        return isset( $this->rows[ $key ] ) ? 1 : 0;
    }

    public function clear_read_counts(): void {
        $this->table_checks = 0;
        $this->row_reads = 0;
        $this->list_reads = 0;
        $this->count_reads = 0;
        $this->user_id_reads = 0;
    }
}

function catalogue_staff_cache_assert( bool $condition, string $message ): void {
    $GLOBALS['catalogue_staff_assertions']++;
    if ( ! $condition ) {
        fwrite( STDERR, "LMS catalogue staff read-cache test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/staff/class-course-staff-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

$GLOBALS['catalogue_staff_assertions'] = 0;
$repository = new IARF_LMS_Course_Staff_Repository();
$repository_peer = new IARF_LMS_Course_Staff_Repository();
$database = new Catalogue_Staff_Read_Cache_Test_DB();
$database->rows['1:7'] = [
    'id' => 1,
    'course_id' => 1,
    'user_id' => 7,
    'role' => 'instructor',
    'status' => 'inactive',
    'can_edit_course_content' => 0,
];
$GLOBALS['wpdb'] = $database;

// Calls outside an explicit catalogue scope must keep observing live storage.
$first = $repository->get( 1, 7, false );
$database->rows['1:7']['role'] = 'analyst';
$second = $repository_peer->get( 1, 7, false );
catalogue_staff_cache_assert( 'instructor' === $first['role'] && 'analyst' === $second['role'], 'ordinary repository reads were cached outside a scope' );
catalogue_staff_cache_assert( 2 === $database->table_checks && 2 === $database->row_reads, 'ordinary reads must issue live availability and relationship queries' );

// A bounded scope shares only successful point reads across repository instances.
$database->clear_read_counts();
$database->rows['2:7'] = [ 'id' => 2, 'course_id' => 2, 'user_id' => 7, 'role' => 'grader', 'status' => 'active' ];
$database->rows['1:8'] = [ 'id' => 3, 'course_id' => 1, 'user_id' => 8, 'role' => 'analyst', 'status' => 'active' ];
IARF_LMS_Course_Staff_Repository::begin_read_scope();
$cached = $repository->get( 1, 7, false );
$again = $repository_peer->get( 1, 7, false );
$cached['role'] = 'caller mutation';
$after_mutation = $repository_peer->get( 1, 7, false );
catalogue_staff_cache_assert( 'analyst' === $again['role'] && 'analyst' === $after_mutation['role'], 'returned-array mutation changed the cached row' );
catalogue_staff_cache_assert( 1 === $database->table_checks && 1 === $database->row_reads, 'identical reads across repositories were not memoized' );

$inactive = $repository->get( 1, 7, true );
$different_course = $repository->get( 2, 7, false );
$different_user = $repository->get( 1, 8, false );
catalogue_staff_cache_assert( null === $inactive && 'grader' === $different_course['role'] && 'analyst' === $different_user['role'], 'course, user, or active_only changed the lookup result' );
catalogue_staff_cache_assert( 4 === $database->row_reads, 'course, user, and active_only keys were not isolated' );
catalogue_staff_cache_assert( $repository->is_available() && $repository_peer->is_available() && 1 === $database->table_checks, 'successful availability was not reused inside the scope' );

$other_database = new Catalogue_Staff_Read_Cache_Test_DB();
$other_database->rows['1:7'] = [ 'id' => 10, 'course_id' => 1, 'user_id' => 7, 'role' => 'course_manager', 'status' => 'active' ];
$GLOBALS['wpdb'] = $other_database;
$other_db_row = $repository_peer->get( 1, 7, false );
$repository_peer->get( 1, 7, false );
$GLOBALS['wpdb'] = $database;
$database->prefix = 'tenant_';
$other_prefix_row = $repository->get( 1, 7, false );
$database->prefix = 'wp_';
$repository->get( 1, 7, false );
catalogue_staff_cache_assert( 'course_manager' === $other_db_row['role'] && 'analyst' === $other_prefix_row['role'], 'database object or prefix identity was omitted from the cache key' );
catalogue_staff_cache_assert( 1 === $other_database->table_checks && 1 === $other_database->row_reads
    && 2 === $database->table_checks && 5 === $database->row_reads, 'database or prefix isolation queried the wrong scope cache' );

// List, count, and user-ID methods are still live SQL reads in a scope.
$repository->list_for_course( 1 );
$repository_peer->list_for_course( 1 );
$repository->active_manager_count( 1 );
$repository_peer->active_manager_count( 1 );
$repository->course_ids_for_user( 7 );
$repository_peer->course_ids_for_user( 7 );
catalogue_staff_cache_assert( 2 === $database->list_reads && 2 === $database->count_reads && 2 === $database->user_id_reads, 'list/count/user-ID methods were cached' );
catalogue_staff_cache_assert( 2 === $database->table_checks, 'list/count/user-ID methods did not reuse successful availability' );

// A missing relationship is a cacheable result, but it expires with the scope.
$missing = $repository->get( 99, 4, false );
$database->rows['99:4'] = [ 'id' => 99, 'course_id' => 99, 'user_id' => 4, 'role' => 'grader', 'status' => 'active' ];
$negative_again = $repository_peer->get( 99, 4, false );
catalogue_staff_cache_assert( null === $missing && null === $negative_again && 6 === $database->row_reads, 'a missing row was not negatively cached for the scope' );
IARF_LMS_Course_Staff_Repository::end_read_scope();
$after_scope = $repository_peer->get( 99, 4, false );
catalogue_staff_cache_assert( 'grader' === $after_scope['role'] && 7 === $database->row_reads, 'the negative lookup survived the outer scope' );

// Nested scopes share the outer cache and only the outer end clears it.
$database->clear_read_counts();
IARF_LMS_Course_Staff_Repository::begin_read_scope();
$repository->get( 1, 7, false );
IARF_LMS_Course_Staff_Repository::begin_read_scope();
$repository_peer->get( 1, 7, false );
IARF_LMS_Course_Staff_Repository::end_read_scope();
$repository->get( 1, 7, false );
catalogue_staff_cache_assert( 1 === $database->table_checks && 1 === $database->row_reads, 'nested scope end cleared the still-active outer cache' );
IARF_LMS_Course_Staff_Repository::end_read_scope();
$repository_peer->get( 1, 7, false );
catalogue_staff_cache_assert( 2 === $database->table_checks && 2 === $database->row_reads, 'outer scope end did not release its cache' );

// Missing tables and SQL failures are never memoized as availability success.
$availability_database = new Catalogue_Staff_Read_Cache_Test_DB();
$availability_database->table_exists = false;
$GLOBALS['wpdb'] = $availability_database;
IARF_LMS_Course_Staff_Repository::begin_read_scope();
catalogue_staff_cache_assert( ! $repository->is_available() && ! $repository_peer->is_available(), 'a missing staff table was reported available' );
$repository->get( 5, 7, false );
$repository_peer->get( 5, 7, false );
catalogue_staff_cache_assert( 4 === $availability_database->table_checks && 0 === $availability_database->row_reads, 'missing-table availability or row misses were cached' );
IARF_LMS_Course_Staff_Repository::end_read_scope();

$availability_database = new Catalogue_Staff_Read_Cache_Test_DB();
$availability_database->fail_availability = true;
$GLOBALS['wpdb'] = $availability_database;
IARF_LMS_Course_Staff_Repository::begin_read_scope();
catalogue_staff_cache_assert( ! $repository->is_available() && ! $repository_peer->is_available(), 'a failed availability query was reported available' );
catalogue_staff_cache_assert( 2 === $availability_database->table_checks, 'an availability SQL error was cached' );
$availability_database->fail_availability = false;
catalogue_staff_cache_assert( $repository->is_available() && $repository_peer->is_available()
    && 3 === $availability_database->table_checks, 'a successful availability result was not cached after an error' );
IARF_LMS_Course_Staff_Repository::end_read_scope();

$error_database = new Catalogue_Staff_Read_Cache_Test_DB();
$error_database->rows['6:7'] = [ 'id' => 6, 'course_id' => 6, 'user_id' => 7, 'role' => 'instructor', 'status' => 'active' ];
$error_database->fail_row = true;
$GLOBALS['wpdb'] = $error_database;
IARF_LMS_Course_Staff_Repository::begin_read_scope();
$failed_read = $repository->get( 6, 7, false );
$error_database->fail_row = false;
$recovered_read = $repository_peer->get( 6, 7, false );
catalogue_staff_cache_assert( null === $failed_read && 'instructor' === $recovered_read['role'] && 2 === $error_database->row_reads, 'a failed relationship query was cached' );
IARF_LMS_Course_Staff_Repository::end_read_scope();

// Save invalidates both active variants before writes and preserves unrelated keys.
$write_database = new Catalogue_Staff_Read_Cache_Test_DB();
$write_database->rows['21:7'] = [ 'id' => 21, 'course_id' => 21, 'user_id' => 7, 'role' => 'analyst', 'status' => 'active' ];
$write_database->rows['20:8'] = [ 'id' => 22, 'course_id' => 20, 'user_id' => 8, 'role' => 'grader', 'status' => 'active' ];
$GLOBALS['wpdb'] = $write_database;
IARF_LMS_Course_Staff_Repository::begin_read_scope();
catalogue_staff_cache_assert( null === $repository->get( 20, 7, false ) && null === $repository_peer->get( 20, 7, true ), 'insert test did not prime negative variants' );
$unrelated_before = $repository->get( 21, 7, false );
$other_user_before = $repository_peer->get( 20, 8, false );
$inserted = $repository_peer->save( 20, 7, [ 'role' => 'course_manager', 'status' => 'active', 'can_manage_course_staff' => 1 ] );
$insert_active = $repository->get( 20, 7, true );
$reads_before_unrelated_followup = $write_database->row_reads;
$unrelated_after = $repository_peer->get( 21, 7, false );
$other_user_after = $repository->get( 20, 8, false );
catalogue_staff_cache_assert( 'course_manager' === $inserted['role'] && 'course_manager' === $insert_active['role'], 'successful insert left a stale negative entry' );
catalogue_staff_cache_assert( $unrelated_before === $unrelated_after && $other_user_before === $other_user_after
    && $reads_before_unrelated_followup === $write_database->row_reads, 'save invalidated another course/user cache entry' );
IARF_LMS_Course_Staff_Repository::end_read_scope();

// Successful and uncertain updates must refresh both cached active variants.
$write_database->clear_read_counts();
IARF_LMS_Course_Staff_Repository::begin_read_scope();
$repository->get( 20, 7, false );
$repository_peer->get( 20, 7, true );
$updated = $repository->save( 20, 7, [ 'role' => 'analyst', 'status' => 'inactive' ] );
$updated_active = $repository_peer->get( 20, 7, true );
catalogue_staff_cache_assert( 'analyst' === $updated['role'] && null === $updated_active, 'successful update left stale relationship variants' );
$write_database->rows['22:7'] = [ 'id' => 22, 'course_id' => 22, 'user_id' => 7, 'role' => 'instructor', 'status' => 'active' ];
$uncertain_target = $repository->get( 22, 7, false );
$repository_peer->get( 22, 7, true );
$write_database->commit_then_fail_update = true;
$failed_update = $repository->save( 22, 7, [ 'role' => 'grader', 'status' => 'inactive' ] );
$uncertain_after = $repository_peer->get( 22, 7, false );
$uncertain_active = $repository->get( 22, 7, true );
catalogue_staff_cache_assert( is_wp_error( $failed_update ) && 'grader' === $uncertain_after['role'] && null === $uncertain_active, 'failed uncertain update retained stale cache entries' );
catalogue_staff_cache_assert( 'instructor' === $uncertain_target['role'], 'uncertain update setup did not start from the prior row' );
IARF_LMS_Course_Staff_Repository::end_read_scope();

// An uncertain insert must evict a cached absence before returning its error.
$write_database = new Catalogue_Staff_Read_Cache_Test_DB();
$GLOBALS['wpdb'] = $write_database;
IARF_LMS_Course_Staff_Repository::begin_read_scope();
$repository->get( 30, 9, false );
$repository_peer->get( 30, 9, true );
$write_database->commit_then_fail_insert = true;
$failed_insert = $repository->save( 30, 9, [ 'role' => 'instructor', 'status' => 'active' ] );
$insert_after_error = $repository_peer->get( 30, 9, false );
catalogue_staff_cache_assert( is_wp_error( $failed_insert ) && 'instructor' === $insert_after_error['role'], 'failed uncertain insert retained a negative cache entry' );
IARF_LMS_Course_Staff_Repository::end_read_scope();

// Successful and uncertain deactivation invalidate the active and inactive lookups.
$write_database = new Catalogue_Staff_Read_Cache_Test_DB();
$write_database->rows['32:9'] = [ 'id' => 32, 'course_id' => 32, 'user_id' => 9, 'role' => 'grader', 'status' => 'active' ];
$write_database->rows['33:9'] = [ 'id' => 33, 'course_id' => 33, 'user_id' => 9, 'role' => 'analyst', 'status' => 'active' ];
$GLOBALS['wpdb'] = $write_database;
IARF_LMS_Course_Staff_Repository::begin_read_scope();
$repository->get( 32, 9, false );
$repository_peer->get( 32, 9, true );
catalogue_staff_cache_assert( $repository->deactivate( 32, 9 ), 'deactivation of an existing relationship failed' );
$deactivated = $repository_peer->get( 32, 9, false );
$deactivated_active = $repository->get( 32, 9, true );
catalogue_staff_cache_assert( 'inactive' === $deactivated['status'] && null === $deactivated_active, 'successful deactivation left a stale relationship variant' );
$repository->get( 33, 9, false );
$repository_peer->get( 33, 9, true );
$write_database->commit_then_fail_update = true;
$failed_deactivation = $repository->deactivate( 33, 9 );
$deactivated_after_error = $repository_peer->get( 33, 9, false );
$active_after_error = $repository->get( 33, 9, true );
catalogue_staff_cache_assert( ! $failed_deactivation && 'inactive' === $deactivated_after_error['status'] && null === $active_after_error, 'failed uncertain deactivation retained stale relationship variants' );
IARF_LMS_Course_Staff_Repository::end_read_scope();

final class Catalogue_Staff_Read_Cache_Test_Request {
    private array $params;

    public function __construct( array $params ) {
        $this->params = $params;
    }

    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }
}

final class Catalogue_Staff_Read_Cache_Test_Course_Service {
    public IARF_LMS_Course_Staff_Repository $repository;
    public bool $throw = false;

    public function __construct( IARF_LMS_Course_Staff_Repository $repository ) {
        $this->repository = $repository;
    }

    public function get_courses( $scope, $user_id, array $options = [], ?array &$course_records = null ): array {
        unset( $scope, $user_id, $options );
        $first = $this->repository->get( 11, 7, false );
        $second = ( new IARF_LMS_Course_Staff_Repository() )->get( 11, 7, false );
        catalogue_staff_cache_assert( $first === $second, 'controller callback did not share its request-local staff result' );
        if ( $this->throw ) throw new RuntimeException( 'simulated catalogue projection failure' );
        if ( null !== $course_records ) $course_records = [];
        return [ (object) [
            'id' => 11,
            '_iarf_published_languages' => [ 'en' ],
            '_iarf_published_localizations' => [],
            '_iarf_published_media_tracks' => [],
            '_iarf_published_syllabus' => [],
            '_iarf_working_media_tracks' => [],
        ] ];
    }
}

function catalogue_staff_cache_controller( $course_service ): IARF_LMS_API_Controller {
    $controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
    $property = new ReflectionProperty( IARF_LMS_API_Controller::class, 'course_service' );
    $property->setAccessible( true );
    $property->setValue( $controller, $course_service );
    return $controller;
}

$controller_database = new Catalogue_Staff_Read_Cache_Test_DB();
$controller_database->rows['11:7'] = [ 'id' => 11, 'course_id' => 11, 'user_id' => 7, 'role' => 'instructor', 'status' => 'active' ];
$GLOBALS['wpdb'] = $controller_database;
$GLOBALS['catalogue_staff_migration_pending'] = '1';
$GLOBALS['catalogue_staff_db_version'] = '0';
$projection = new Catalogue_Staff_Read_Cache_Test_Course_Service( $repository );
$controller = catalogue_staff_cache_controller( $projection );
$response = $controller->get_courses( new Catalogue_Staff_Read_Cache_Test_Request( [ 'scope' => 'catalogue' ] ) );
catalogue_staff_cache_assert( is_array( $response ) && 1 === count( $response )
    && ! property_exists( $response[0], '_iarf_published_languages' ), 'early-return catalogue response changed while testing scope cleanup' );
$reads_before_return_followup = $controller_database->row_reads;
$repository_peer->get( 11, 7, false );
catalogue_staff_cache_assert( $reads_before_return_followup + 1 === $controller_database->row_reads, 'early return leaked the catalogue read scope' );

$controller_database->clear_read_counts();
$projection->throw = true;
$thrown = false;
try {
    $controller->get_courses( new Catalogue_Staff_Read_Cache_Test_Request( [ 'scope' => 'catalogue' ] ) );
} catch ( RuntimeException $error ) {
    $thrown = 'simulated catalogue projection failure' === $error->getMessage();
}
catalogue_staff_cache_assert( $thrown && 1 === $controller_database->row_reads, 'throwing projection did not exercise an active catalogue scope' );
$reads_before_throw_followup = $controller_database->row_reads;
$repository_peer->get( 11, 7, false );
catalogue_staff_cache_assert( $reads_before_throw_followup + 1 === $controller_database->row_reads, 'exception leaked the catalogue read scope' );

echo 'LMS catalogue staff read-cache contract passed (' . (int) $GLOBALS['catalogue_staff_assertions'] . " assertions).\n";
