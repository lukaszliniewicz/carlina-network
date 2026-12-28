<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

$GLOBALS['catalogue_record_user_id'] = 0;
$GLOBALS['catalogue_record_is_admin'] = false;
$GLOBALS['catalogue_record_approval'] = [];
$GLOBALS['catalogue_record_failures'] = [];
$GLOBALS['catalogue_record_events'] = [];
$GLOBALS['catalogue_record_equivalents_asks'] = [];

/**
 * The course-equivalents decision, as course_equivalents_test.php proves it:
 * only `equivalents=1` with a launched prefix language asks for equivalents.
 */
function iarf_network_list_read_wants_equivalents( $requested_flag, $language ): bool {
    $GLOBALS['catalogue_record_equivalents_asks'][] = [ $requested_flag, $language ];
    return '1' === (string) $requested_flag && 'pl' === $language;
}

function iarf_network_annotate_course_equivalents( $course ) {
    $GLOBALS['catalogue_record_events'][] = 'annotate:' . (int) $course->id;
    $course->equivalents = [ 'pl' => 'https://iarf.test/pl/network/courses/' . (int) $course->id . '/' ];
    return $course;
}

function get_current_user_id(): int {
    return (int) $GLOBALS['catalogue_record_user_id'];
}

function current_user_can( $capability ): bool {
    return 'manage_options' === $capability && ! empty( $GLOBALS['catalogue_record_is_admin'] );
}

/**
 * Bind the fixture's current capability data to its exact named actor.
 *
 * @param int    $user_id Explicit principal.
 * @param string $capability Requested capability.
 * @return bool
 */
function user_can( $user_id, $capability ): bool {
	return (int) $user_id > 0 && (int) $user_id === (int) $GLOBALS['catalogue_record_user_id'] && 'manage_options' === $capability && ! empty( $GLOBALS['catalogue_record_is_admin'] );
}

function get_user_meta( $user_id, $key, $single ) {
    unset( $single );
    if ( 'iarf_approval_status' !== $key ) return '';
    return $GLOBALS['catalogue_record_approval'][ (int) $user_id ] ?? 'approved';
}

function get_option( $key, $default = false ) {
    if ( 'iarf_lms_localization_migration_pending' === $key ) return '0';
    if ( 'iarf_lms_db_version' === $key ) return '1.11.1';
    if ( 'iarf_lms_catalogue_group_overrides' === $key ) return [];
    return $default;
}

function absint( $value ): int {
    return abs( (int) $value );
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
}

function rest_ensure_response( $value ) {
    return $value;
}

final class Catalogue_Permission_Record_Test_Request {
    private array $params;

    public function __construct( array $params ) {
        $this->params = $params;
    }

    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }
}

final class IARF_LMS_Localization_Service {
    public array $enrich_calls = [];
    public function enrich_course_response( $course, $requested, $include_working, $site_default_fallback ) {
        $this->enrich_calls[] = [ 'id' => (int) $course->id, 'include_working' => (bool) $include_working ];
        $GLOBALS['catalogue_record_events'][] = 'enrich:' . (int) $course->id;
        unset( $requested, $site_default_fallback );
        return $course;
    }

    public static function normalize_language( $value ): string {
        return strtolower( trim( (string) $value ) );
    }
}

final class Catalogue_Permission_Record_Test_Wpdb {
    public string $prefix = 'wp_';
    public bool $staff_table_available = false;
    public array $staff_rows = [];
    public array $course_rows = [];
    public int $course_record_reads = 0;
    public array $staff_row_reads = [];
    public int $table_checks = 0;

    public function prepare( $query, ...$arguments ): string {
        if ( 1 === count( $arguments ) && is_array( $arguments[0] ) ) $arguments = $arguments[0];
        foreach ( $arguments as $argument ) {
            $replacement = is_int( $argument )
                ? (string) $argument
                : "'" . addslashes( (string) $argument ) . "'";
            $query = preg_replace_callback( '/%[ds]/', static function() use ( $replacement ): string { return $replacement; }, (string) $query, 1 );
        }
        return (string) $query;
    }

    public function get_var( $query ) {
        if ( false !== strpos( (string) $query, 'SHOW TABLES LIKE' ) ) {
            $this->table_checks++;
            return $this->staff_table_available ? $this->prefix . 'iarf_lms_course_staff' : null;
        }
        throw new RuntimeException( 'Unexpected get_var query: ' . (string) $query );
    }

    public function get_row( $query, $output = OBJECT ) {
        $query = (string) $query;
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_course_staff' ) ) {
            $this->staff_row_reads[] = $query;
            if ( ! preg_match( '/course_id = (\d+) AND user_id = (\d+)/', $query, $match ) ) {
                throw new RuntimeException( 'Staff lookup did not retain course and user identity.' );
            }
            $key = (int) $match[1] . ':' . (int) $match[2];
            $row = $this->staff_rows[ $key ] ?? null;
            if ( false !== strpos( $query, "AND status = 'active'" ) && 'active' !== ( $row['status'] ?? '' ) ) $row = null;
            return null === $row ? null : ( ARRAY_A === $output ? $row : (object) $row );
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_courses WHERE id =' ) ) {
            $this->course_record_reads++;
            if ( ! preg_match( '/WHERE id = (\d+)/', $query, $match ) ) {
                throw new RuntimeException( 'Course record lookup did not retain its requested ID.' );
            }
            $row = $this->course_rows[ (int) $match[1] ] ?? null;
            return null === $row ? null : (object) $row;
        }
        throw new RuntimeException( 'Unexpected get_row query: ' . $query );
    }
}

final class Catalogue_Permission_Record_Test_Record_Reader {
    public array $records = [];
    public array $read_ids = [];

    public function get_course_record( $course_id ) {
        $course_id = (int) $course_id;
        $this->read_ids[] = $course_id;
        $record = $this->records[ $course_id ] ?? null;
        return is_object( $record ) ? clone $record : $record;
    }
}

final class Catalogue_Permission_Record_Test_Projection {
    public array $courses = [];
    public array $records = [];
    public array $calls = [];
    public bool $fail_before_capture = false;

    public function get_courses( $scope, $user_id, array $options = [], ?array &$course_records = null ) {
        $this->calls[] = [ 'scope' => $scope, 'user_id' => (int) $user_id, 'options' => $options, 'capture' => null !== $course_records ];
        if ( $this->fail_before_capture ) throw new RuntimeException( 'Projection preparation failed.' );
        if ( null !== $course_records ) $course_records = $this->records;
        return $this->courses;
    }
}

final class Catalogue_Permission_Record_Test_Results {
    public static int $assertions = 0;

    public static function check( bool $condition, string $name, string $message ): void {
        self::$assertions++;
        if ( ! $condition ) $GLOBALS['catalogue_record_failures'][] = "{$name}: {$message}";
    }
}

function catalogue_permission_record_check( bool $condition, string $name, string $message ): void {
    Catalogue_Permission_Record_Test_Results::check( $condition, $name, $message );
}

function catalogue_permission_record_controller( $course_service ): IARF_LMS_API_Controller {
    $controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
    $course_service_property = new ReflectionProperty( IARF_LMS_API_Controller::class, 'course_service' );
    $course_service_property->setAccessible( true );
    $course_service_property->setValue( $controller, $course_service );
    return $controller;
}

function catalogue_permission_record_invoke_check( IARF_LMS_API_Controller $controller, int $course_id, ?object $record = null, bool $pass_record = true ): bool {
    $method = new ReflectionMethod( IARF_LMS_API_Controller::class, 'check_edit_perm' );
    $method->setAccessible( true );
    $arguments = $pass_record ? [ $course_id, $record ] : [ $course_id ];
    return (bool) $method->invokeArgs( $controller, $arguments );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/staff/class-course-staff-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

$wpdb = new Catalogue_Permission_Record_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;
$record_reader = new Catalogue_Permission_Record_Test_Record_Reader();
$controller = catalogue_permission_record_controller( $record_reader );

$GLOBALS['catalogue_record_user_id'] = 7;
$GLOBALS['catalogue_record_is_admin'] = false;
$record_reader->records[41] = (object) [ 'id' => 41, 'manager_user_id' => 7, 'instructor_id' => 99, 'status' => 'draft' ];
catalogue_permission_record_check( catalogue_permission_record_invoke_check( $controller, 41, null, false ), 'legacy-member-manager.allowed', 'a network member assigned as manager should retain management' );
catalogue_permission_record_check( [ 41 ] === $record_reader->read_ids, 'legacy-member-manager.fresh-read', 'an omitted record should trigger one fresh course read' );

$record_reader->records[41] = (object) [ 'id' => 41, 'manager_user_id' => 99, 'instructor_id' => 98, 'status' => 'draft' ];
catalogue_permission_record_check( ! catalogue_permission_record_invoke_check( $controller, 41, null, false ), 'fresh-read.state-change-denied', 'a later invocation should observe changed manager state' );
catalogue_permission_record_check( [ 41, 41 ] === $record_reader->read_ids, 'fresh-read.per-invocation', 'omitting the optional record should read the course again on every invocation' );

$record_reader->read_ids = [];
$manager_record = (object) [ 'id' => 41, 'manager_user_id' => 7, 'instructor_id' => 99, 'status' => 'draft' ];
catalogue_permission_record_check( catalogue_permission_record_invoke_check( $controller, 41, $manager_record ), 'supplied-manager.allowed', 'a supplied current manager row should be authorized' );
catalogue_permission_record_check( [] === $record_reader->read_ids, 'supplied-manager.no-fallback-read', 'a supplied raw row should avoid the fresh course reader' );

$contributor_record = (object) [ 'id' => 41, 'manager_user_id' => 8, 'instructor_id' => 7, 'status' => 'draft' ];
catalogue_permission_record_check( ! catalogue_permission_record_invoke_check( $controller, 41, $contributor_record ), 'contributor.denied', 'public instructor/contributor identity should not grant management' );
$unrelated_record = (object) [ 'id' => 41, 'manager_user_id' => 8, 'instructor_id' => 99, 'status' => 'draft' ];
catalogue_permission_record_check( ! catalogue_permission_record_invoke_check( $controller, 41, $unrelated_record ), 'unrelated-user.denied', 'an unrelated member should not manage the course' );

$wpdb->staff_table_available = true;
$wpdb->staff_rows['41:7'] = [
    'id' => 1,
    'course_id' => 41,
    'user_id' => 7,
    'role' => 'teaching_assistant',
    'status' => 'active',
    'can_edit_course_content' => 1,
    'can_manage_course_staff' => 0,
];
$active_staff_record = (object) [ 'id' => 41, 'manager_user_id' => 99, 'instructor_id' => 98, 'status' => 'draft' ];
catalogue_permission_record_check( catalogue_permission_record_invoke_check( $controller, 41, $active_staff_record ), 'active-editor-grant.allowed', 'an active edit-content grant should authorize management' );
catalogue_permission_record_check( 1 === count( $wpdb->staff_row_reads ), 'active-editor-grant.policy-read', 'production access policy should read the active staff row' );

$wpdb->staff_rows['41:7'] = [
    'id' => 2,
    'course_id' => 41,
    'user_id' => 7,
    'role' => 'analyst',
    'status' => 'active',
    'can_edit_course_content' => 0,
    'can_manage_course_staff' => 1,
];
catalogue_permission_record_check( catalogue_permission_record_invoke_check( $controller, 41, $active_staff_record ), 'active-staff-grant.allowed', 'an active staff-management grant should authorize management' );

$wpdb->staff_rows['41:7']['status'] = 'inactive';
$wpdb->staff_rows['41:7']['can_edit_course_content'] = 1;
$inactive_staff_record = (object) [ 'id' => 41, 'manager_user_id' => 99, 'instructor_id' => 98, 'status' => 'draft' ];
catalogue_permission_record_check( ! catalogue_permission_record_invoke_check( $controller, 41, $inactive_staff_record ), 'inactive-staff-grant.denied', 'an inactive staff grant should not override unrelated legacy assignments' );

$wpdb->staff_table_available = false;
$legacy_record = (object) [ 'id' => 41, 'manager_user_id' => 7, 'instructor_id' => 99, 'status' => 'draft' ];
catalogue_permission_record_check( catalogue_permission_record_invoke_check( $controller, 41, $legacy_record ), 'legacy-manager-fallback.allowed', 'the existing legacy manager fallback should remain available' );
$foreign_manager_record = (object) [ 'id' => 41, 'manager_user_id' => 8, 'instructor_id' => 7, 'status' => 'draft' ];
catalogue_permission_record_check( ! catalogue_permission_record_invoke_check( $controller, 41, $foreign_manager_record ), 'manager-precedes-instructor.denied', 'a different explicit manager should suppress instructor fallback' );

$record_reader->read_ids = [];
$mismatched_record = (object) [ 'id' => 42, 'manager_user_id' => 7, 'instructor_id' => 7, 'status' => 'draft' ];
catalogue_permission_record_check( ! catalogue_permission_record_invoke_check( $controller, 41, $mismatched_record ), 'identity-mismatch.denied', 'a supplied record for another course should be rejected' );
catalogue_permission_record_check( [] === $record_reader->read_ids, 'identity-mismatch.no-fallback', 'a mismatched supplied record should fail closed without another row lookup' );

$record_reader->read_ids = [];
$wpdb->course_record_reads = 0;
$wpdb->table_checks = 0;
$GLOBALS['catalogue_record_user_id'] = 0;
$GLOBALS['catalogue_record_is_admin'] = true;
catalogue_permission_record_check( ! catalogue_permission_record_invoke_check( $controller, 41, $manager_record ), 'anonymous-precedes-admin.denied', 'the missing-actor guard should precede the administrator shortcut' );
catalogue_permission_record_check( [] === $record_reader->read_ids && 0 === $wpdb->course_record_reads && 0 === $wpdb->table_checks, 'anonymous-precedes-admin.no-reads', 'an anonymous request should stop before all course and staff reads' );

$GLOBALS['catalogue_record_user_id'] = 7;
catalogue_permission_record_check( catalogue_permission_record_invoke_check( $controller, 41, null, false ), 'admin-shortcut.allowed', 'a site administrator should retain the existing shortcut' );
catalogue_permission_record_check( [] === $record_reader->read_ids && 0 === $wpdb->course_record_reads && 0 === $wpdb->table_checks, 'admin-shortcut.no-reads', 'the administrator shortcut should precede course and staff reads' );

$GLOBALS['catalogue_record_is_admin'] = false;
$wpdb->course_rows[83] = [ 'id' => 83, 'manager_user_id' => 7, 'instructor_id' => 99, 'status' => 'published', 'access_mode' => 'members' ];
$projection = new Catalogue_Permission_Record_Test_Projection();
$projection->courses = [ (object) [
    'id' => 83,
    'title' => 'Projected course card',
    'status' => 'published',
    'type' => 'series',
    'access_mode' => 'members',
    'requires_enrollment' => 0,
    'capabilities' => [ 'can_translate' => false ],
    'available_languages' => [],
    'media_tracks' => [],
] ];
$projection->records = [ 83 => (object) [
    'id' => 83,
    'manager_user_id' => 7,
    'instructor_id' => 99,
    'status' => 'published',
    'private_record_marker' => 'raw-course-record-secret',
] ];
$course_service = new IARF_Course_Service();
$projection_property = new ReflectionProperty( IARF_Course_Service::class, 'projection_service' );
$projection_property->setAccessible( true );
$projection_property->setValue( $course_service, $projection );
$api = catalogue_permission_record_controller( $course_service );
$localization_property = new ReflectionProperty( IARF_LMS_API_Controller::class, 'localization_service' );
$localization_property->setAccessible( true );
$localizer = new IARF_LMS_Localization_Service();
$localization_property->setValue( $api, $localizer );
$wpdb->course_record_reads = 0;
$result = $api->get_courses( new Catalogue_Permission_Record_Test_Request( [ 'scope' => 'catalog' ] ) );
catalogue_permission_record_check( 1 === count( $projection->calls ), 'controller-list.projection-called', 'the list should call the production course service once' );
catalogue_permission_record_check( [ 'scope' => 'catalog', 'user_id' => 7, 'options' => [], 'capture' => true ] === $projection->calls[0], 'controller-list.capture-requested', 'the controller should request a fresh raw-record map through the service' );
catalogue_permission_record_check( 0 === $wpdb->course_record_reads, 'controller-list.no-per-course-read', 'a valid captured row should prevent per-course record reloads' );
catalogue_permission_record_check( is_array( $result ) && 1 === count( $result ) && ! property_exists( $result[0], 'private_record_marker' ), 'controller-list.raw-fields-private', 'raw-record-only fields should not appear on returned courses' );
$serialized = json_encode( $result, JSON_THROW_ON_ERROR );
catalogue_permission_record_check( false === strpos( $serialized, 'raw-course-record-secret' ) && false === strpos( $serialized, 'course_records' ), 'controller-list.map-not-serialized', 'the private map and its fields should not enter REST output' );
catalogue_permission_record_check( true === $localizer->enrich_calls[0]['include_working'], 'controller-list.raw-manager-working-read', 'the original manager row should authorize working localization enrichment' );

// A displayed card's manager/capability claim cannot grant a private read.
$projection->courses[0]->manager_user_id = 7;
$projection->courses[0]->capabilities['can_manage_course'] = true;
$projection->records[83]->manager_user_id = 99;
$projection->records[83]->instructor_id = 98;
$wpdb->course_rows[83]['manager_user_id'] = 99;
$wpdb->course_rows[83]['instructor_id'] = 98;
$api->get_courses( new Catalogue_Permission_Record_Test_Request( [ 'scope' => 'catalog' ] ) );
catalogue_permission_record_check( false === $localizer->enrich_calls[1]['include_working'], 'controller-list.projected-grant-ignored', 'projected identity/capabilities must not authorize working localization enrichment' );
catalogue_permission_record_check( 0 === $wpdb->course_record_reads, 'controller-list.denied-without-reload', 'a denied captured row should avoid per-course record reloads too' );

$two_argument_courses = $course_service->get_courses( 'catalog', 7 );
$three_argument_courses = $course_service->get_courses( 'catalog', 7, [] );
$course_service->get_courses( 'catalog', 7, [ 'candidate_limit' => 120 ] );
catalogue_permission_record_check( 1 === count( $two_argument_courses ) && 83 === (int) $two_argument_courses[0]->id, 'service-two-argument-compatibility', 'the production service should retain its two-argument call behavior' );
catalogue_permission_record_check( 1 === count( $three_argument_courses ) && 83 === (int) $three_argument_courses[0]->id, 'service-three-argument-compatibility', 'the production service should retain its options call behavior' );
$legacy_calls = array_slice( $projection->calls, 2 );
catalogue_permission_record_check(
    [
        [ 'scope' => 'catalog', 'user_id' => 7, 'options' => [], 'capture' => false ],
        [ 'scope' => 'catalog', 'user_id' => 7, 'options' => [], 'capture' => false ],
        [ 'scope' => 'catalog', 'user_id' => 7, 'options' => [ 'candidate_limit' => 120 ], 'capture' => false ],
    ] === $legacy_calls,
    'service-legacy-capture-default',
    'legacy calls should preserve empty/default and nonempty options without requesting row capture'
);

// Only the prefixed catalogue's read (equivalents=1) annotates, before enrichment.
$GLOBALS['catalogue_record_events'] = [];
$GLOBALS['catalogue_record_equivalents_asks'] = [];
$bare_result = $api->get_courses( new Catalogue_Permission_Record_Test_Request( [ 'scope' => 'all', 'lang' => 'pl' ] ) );
catalogue_permission_record_check( [ [ null, 'pl' ] ] === $GLOBALS['catalogue_record_equivalents_asks'], 'controller-list.equivalents-asked', 'the list read should pass its equivalents and lang arguments to the decision' );
catalogue_permission_record_check( [ 'enrich:83' ] === $GLOBALS['catalogue_record_events'], 'controller-list.bare-read-not-annotated', 'a bare list read must not annotate equivalents, whatever its language' );
catalogue_permission_record_check( ! property_exists( $bare_result[0], 'equivalents' ), 'controller-list.bare-read-no-field', 'a bare list read must not expose equivalents' );
$GLOBALS['catalogue_record_events'] = [];
$prefixed_result = $api->get_courses( new Catalogue_Permission_Record_Test_Request( [ 'scope' => 'all', 'lang' => 'pl', 'equivalents' => '1' ] ) );
catalogue_permission_record_check( [ 'annotate:83', 'enrich:83' ] === $GLOBALS['catalogue_record_events'], 'controller-list.prefixed-read-annotated-first', 'the prefixed catalogue read must annotate each course before enrichment' );
catalogue_permission_record_check( isset( $prefixed_result[0]->equivalents['pl'] ), 'controller-list.prefixed-read-field', 'the prefixed catalogue read must expose equivalents' );
unset( $projection->courses[0]->equivalents );

// A caller reusing its private map must not keep rows after a failed new list.
$projection->fail_before_capture = true;
$reused_records = [ 91 => (object) [ 'id' => 91, 'manager_user_id' => 7 ] ];
$projection_failed = false;
try {
    $course_service->get_courses( 'catalog', 7, [], $reused_records );
} catch ( RuntimeException $error ) {
    $projection_failed = true;
}
catalogue_permission_record_check( $projection_failed && [] === $reused_records, 'service-failed-list.resets-map', 'a failed list retained private records from a previous call' );

$failures = $GLOBALS['catalogue_record_failures'];
printf( "Catalogue permission record test: %d assertions; %d failures.\n", Catalogue_Permission_Record_Test_Results::$assertions, count( $failures ) );
foreach ( $failures as $failure ) fwrite( STDERR, "FAIL {$failure}\n" );
if ( $failures ) exit( 1 );
echo "Catalogue permission record test passed.\n";
