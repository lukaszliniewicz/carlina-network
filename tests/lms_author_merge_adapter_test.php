<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private $code;
    private $data;
    public function __construct( $code, $message = '', $data = array() ) { $this->code = $code; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}

final class LMS_Author_Merge_WPDB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $course_rows = array();
    public $session_rows = array();
    public $current_course_rows = array();
    public $current_session_rows = array();
    public $existing_course;
    public $existing_session;
    public $current_existing_course;
    public $current_existing_session;
    public $read_failures = array();
    public $prepared_calls = array();
    public $selects = array();
    public $fail_update = false;
    public $updates = array();
    public $deletes = array();
    public $counts = array( 0, 0 );

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
        $this->prepared_calls[] = array( 'query' => (string) $query, 'params' => $args );
        $arg_index = 0;
        $prepared = preg_replace_callback(
            '/%%|%[ds]/',
            function ( $match ) use ( &$arg_index, $args ) {
                if ( '%%' === $match[0] ) return '%';
                if ( ! array_key_exists( $arg_index, $args ) ) return $match[0];
                $value = $args[ $arg_index++ ];
                if ( '%d' === $match[0] ) return (string) (int) $value;
                return "'" . str_replace( "'", "''", (string) $value ) . "'";
            },
            (string) $query
        );
        return is_string( $prepared ) ? $prepared : (string) $query;
    }

    public function get_results( $query ) {
        $is_session = false !== strpos( (string) $query, 'syllabus_contributors' );
        $family = $is_session ? 'syllabus_sources' : 'course_sources';
        $locked = false !== stripos( (string) $query, 'FOR UPDATE' );
        $index = $this->record_select( $family, $query, $locked );
        if ( $locked && ! empty( $this->read_failures[ $family ] ) ) {
            $this->last_error = 'Injected current-read failure.';
            $this->selects[ $index ]['failed'] = true;
            return false;
        }
        return $is_session
            ? ( $locked ? $this->current_session_rows : $this->session_rows )
            : ( $locked ? $this->current_course_rows : $this->course_rows );
    }

    public function get_row( $query ) {
        $is_session = false !== strpos( (string) $query, 'syllabus_contributors' );
        $family = $is_session ? 'syllabus_target' : 'course_target';
        $locked = false !== stripos( (string) $query, 'FOR UPDATE' );
        $index = $this->record_select( $family, $query, $locked );
        if ( $locked && ! empty( $this->read_failures[ $family ] ) ) {
            $this->last_error = 'Injected current-read failure.';
            $this->selects[ $index ]['failed'] = true;
            return false;
        }
        return $is_session
            ? ( $locked ? $this->current_existing_session : $this->existing_session )
            : ( $locked ? $this->current_existing_course : $this->existing_course );
    }

    private function record_select( $family, $query, $locked ) {
        $this->last_error = '';
        $params = array();
        $prepared_index = count( $this->prepared_calls ) - 1;
        if ( $prepared_index >= 0 ) $params = $this->prepared_calls[ $prepared_index ]['params'];
        $this->selects[] = array(
            'family' => $family,
            'query' => (string) $query,
            'params' => $params,
            'locked' => (bool) $locked,
            'failed' => false,
        );
        return count( $this->selects ) - 1;
    }

    public function get_var( $query ) { return array_shift( $this->counts ); }
    public function update( $table, $data, $where ) {
        $this->updates[] = array( $table, $data, $where );
        return $this->fail_update ? false : 1;
    }
    public function delete( $table, $where ) { $this->deletes[] = array( $table, $where ); return 1; }
}

function __( $value, $domain = null ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }

function merge_adapter_assert( $condition, $label ) {
    if ( ! $condition ) {
        fwrite( STDERR, 'FAIL: ' . $label . "\n" );
        exit( 1 );
    }
}

function merge_current_check( $condition, $label ) {
    if ( ! $condition ) $GLOBALS['merge_current_failures'][] = $label;
}

function merge_reset_fake_database() {
    $wpdb = $GLOBALS['wpdb'];
    $wpdb->last_error = '';
    $wpdb->course_rows = array();
    $wpdb->session_rows = array();
    $wpdb->current_course_rows = array();
    $wpdb->current_session_rows = array();
    $wpdb->existing_course = null;
    $wpdb->existing_session = null;
    $wpdb->current_existing_course = null;
    $wpdb->current_existing_session = null;
    $wpdb->read_failures = array();
    $wpdb->prepared_calls = array();
    $wpdb->selects = array();
    $wpdb->fail_update = false;
    $wpdb->updates = array();
    $wpdb->deletes = array();
    $wpdb->counts = array( 0, 0 );
}

/** The write stamp is checked separately: it must be the UTC time of the write; the other columns must match exactly. */
function merge_update_exists( $table, $data, $where ) {
    foreach ( $GLOBALS['wpdb']->updates as $update ) {
        $stamp = $update[1]['updated_at'] ?? null;
        unset( $update[1]['updated_at'] );
        if ( $table === $update[0] && $data === $update[1] && $where === $update[2] && merge_is_utc_now( $stamp ) ) return true;
    }
    return false;
}

function merge_is_utc_now( $stamp ): bool {
    return is_string( $stamp ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stamp ) && abs( strtotime( $stamp . ' UTC' ) - time() ) < 120;
}

function merge_delete_exists( $table, $where ) {
    foreach ( $GLOBALS['wpdb']->deletes as $delete ) {
        if ( $table === $delete[0] && $where === $delete[1] ) return true;
    }
    return false;
}

function merge_every_update_omits_display_name() {
    foreach ( $GLOBALS['wpdb']->updates as $update ) {
        if ( array_key_exists( 'display_name', $update[1] ) ) return false;
    }
    return true;
}

function merge_has_locked_select( $family, $params ) {
    foreach ( $GLOBALS['wpdb']->selects as $select ) {
        if ( $family === $select['family'] && true === $select['locked'] && $params === $select['params'] ) return true;
    }
    return false;
}

function merge_failed_locked_select_is_last( $family, $params ) {
    $selects = $GLOBALS['wpdb']->selects;
    $last_index = count( $selects ) - 1;
    if ( $last_index < 0 ) return false;
    $last = $selects[ $last_index ];
    return $family === $last['family']
        && true === $last['locked']
        && true === $last['failed']
        && $params === $last['params'];
}

function merge_current_source_rows() {
    return array(
        (object) array(
            'id' => 101,
            'course_id' => 71,
            'library_author_id' => 8,
            'role' => 'instructor',
            'sort_order' => 4,
            'grant_access' => 1,
            'receive_notifications' => 0,
            'display_name' => 'Course source name',
        ),
    );
}

function merge_current_session_rows() {
    return array(
        (object) array(
            'id' => 201,
            'syllabus_id' => 91,
            'library_author_id' => 8,
            'role' => 'speaker',
            'sort_order' => 3,
            'display_name' => 'Syllabus source name',
        ),
    );
}

function merge_run_current_reference_tests() {
    $GLOBALS['merge_current_failures'] = array();
    $course_table = 'wp_iarf_lms_course_contributors';
    $session_table = 'wp_iarf_lms_syllabus_contributors';

    merge_reset_fake_database();
    $GLOBALS['wpdb']->current_course_rows = merge_current_source_rows();
    $GLOBALS['wpdb']->current_session_rows = merge_current_session_rows();
    $result = IARF_LMS_Contributor_Service::rewrite_merged_author( true, 5, array( 8, 8, 0 ) );
    merge_current_check( true === $result, 'Current source reference rewrite returns success.' );
    merge_current_check(
        2 === count( $GLOBALS['wpdb']->updates )
            && merge_update_exists( $course_table, array( 'library_author_id' => 5 ), array( 'id' => 101 ) )
            && merge_update_exists( $session_table, array( 'library_author_id' => 5 ), array( 'id' => 201 ) ),
        'Ordinary source snapshots must not suppress current course and syllabus references.'
    );
    merge_current_check( 0 === count( $GLOBALS['wpdb']->deletes ), 'Non-duplicate current source rows retain their original IDs.' );
    merge_current_check(
        merge_has_locked_select( 'course_sources', array( 8 ) )
            && merge_has_locked_select( 'course_target', array( 71, 5, 'instructor' ) )
            && merge_has_locked_select( 'syllabus_sources', array( 8 ) )
            && merge_has_locked_select( 'syllabus_target', array( 91, 5, 'speaker' ) ),
        'Current source, course, syllabus, target, and role bindings must be supplied to locked reads.'
    );
    merge_current_check( merge_every_update_omits_display_name(), 'Every contributor update must preserve distinct display names.' );

    merge_reset_fake_database();
    $course_source = (object) array(
        'id' => 111,
        'course_id' => 71,
        'library_author_id' => 8,
        'role' => 'instructor',
        'sort_order' => 3,
        'grant_access' => 1,
        'receive_notifications' => 0,
        'display_name' => 'Course source name',
    );
    $course_target = (object) array(
        'id' => 112,
        'course_id' => 71,
        'library_author_id' => 5,
        'role' => 'instructor',
        'sort_order' => 5,
        'grant_access' => 0,
        'receive_notifications' => 1,
        'display_name' => 'Course target name',
    );
    $session_source = (object) array(
        'id' => 211,
        'syllabus_id' => 91,
        'library_author_id' => 8,
        'role' => 'speaker',
        'sort_order' => 1,
        'display_name' => 'Syllabus source name',
    );
    $session_target = (object) array(
        'id' => 212,
        'syllabus_id' => 91,
        'library_author_id' => 5,
        'role' => 'speaker',
        'sort_order' => 2,
        'display_name' => 'Syllabus target name',
    );
    $GLOBALS['wpdb']->course_rows = array( $course_source );
    $GLOBALS['wpdb']->session_rows = array( $session_source );
    $GLOBALS['wpdb']->current_course_rows = array( $course_source );
    $GLOBALS['wpdb']->current_session_rows = array( $session_source );
    $GLOBALS['wpdb']->current_existing_course = $course_target;
    $GLOBALS['wpdb']->current_existing_session = $session_target;
    $result = IARF_LMS_Contributor_Service::rewrite_merged_author( true, 5, array( 8 ) );
    merge_current_check( true === $result, 'Current duplicate reconciliation returns success.' );
    merge_current_check(
        2 === count( $GLOBALS['wpdb']->updates )
            && merge_update_exists( $course_table, array( 'sort_order' => 3, 'grant_access' => 1, 'receive_notifications' => 1 ), array( 'id' => 112 ) )
            && merge_update_exists( $session_table, array( 'sort_order' => 1 ), array( 'id' => 212 ) ),
        'Current course and syllabus duplicates must update the exact target IDs with minimum sort and merged flags.'
    );
    merge_current_check(
        2 === count( $GLOBALS['wpdb']->deletes )
            && merge_delete_exists( $course_table, array( 'id' => 111 ) )
            && merge_delete_exists( $session_table, array( 'id' => 211 ) ),
        'Current course and syllabus duplicates must delete only the exact source IDs.'
    );
    merge_current_check(
        merge_has_locked_select( 'course_sources', array( 8 ) )
            && merge_has_locked_select( 'course_target', array( 71, 5, 'instructor' ) )
            && merge_has_locked_select( 'syllabus_sources', array( 8 ) )
            && merge_has_locked_select( 'syllabus_target', array( 91, 5, 'speaker' ) ),
        'Duplicate lookup reads must bind source, target, course, syllabus, and role values.'
    );
    merge_current_check( merge_every_update_omits_display_name(), 'Duplicate updates must preserve both display names.' );

    $error_cases = array(
        array( 'course_sources', array( 8 ), merge_current_source_rows(), array() ),
        array( 'syllabus_sources', array( 8 ), array(), merge_current_session_rows() ),
        array( 'course_target', array( 71, 5, 'instructor' ), merge_current_source_rows(), array() ),
        array( 'syllabus_target', array( 91, 5, 'speaker' ), array(), merge_current_session_rows() ),
    );
    foreach ( $error_cases as $error_case ) {
        list( $family, $params, $course_rows, $session_rows ) = $error_case;
        merge_reset_fake_database();
        $GLOBALS['wpdb']->course_rows = $course_rows;
        $GLOBALS['wpdb']->current_course_rows = $course_rows;
        $GLOBALS['wpdb']->session_rows = $session_rows;
        $GLOBALS['wpdb']->current_session_rows = $session_rows;
        $GLOBALS['wpdb']->read_failures[ $family ] = true;
        $failed = IARF_LMS_Contributor_Service::rewrite_merged_author( true, 5, array( 8 ) );
        merge_current_check(
            is_wp_error( $failed ) && 'lms_author_merge_failed' === $failed->get_error_code()
                && 500 === (int) ( $failed->get_error_data()['status'] ?? 0 ),
            'A failed ' . $family . ' read must return lms_author_merge_failed with status 500.'
        );
        merge_current_check(
            merge_failed_locked_select_is_last( $family, $params ),
            'A failed ' . $family . ' read must be immediate and stop dependent reads.'
        );
        merge_current_check(
            0 === count( $GLOBALS['wpdb']->updates ) && 0 === count( $GLOBALS['wpdb']->deletes ),
            'A failed ' . $family . ' read must stop contributor writes.'
        );
    }

    if ( ! empty( $GLOBALS['merge_current_failures'] ) ) {
        foreach ( $GLOBALS['merge_current_failures'] as $failure ) fwrite( STDERR, 'FAIL current reads: ' . $failure . "\n" );
        exit( 1 );
    }
    fwrite( STDOUT, "LMS author merge current-reference tests passed.\n" );
}

function merge_run_legacy_tests() {
    merge_reset_fake_database();
    $course_row = (object) array(
        'id' => 11, 'course_id' => 7, 'role' => 'instructor', 'sort_order' => 4,
        'grant_access' => 1, 'receive_notifications' => 0,
    );
    $session_row = (object) array( 'id' => 21, 'syllabus_id' => 9, 'role' => 'speaker', 'sort_order' => 3 );
    $GLOBALS['wpdb']->course_rows = array( $course_row );
    $GLOBALS['wpdb']->session_rows = array( $session_row );
    $GLOBALS['wpdb']->current_course_rows = array( $course_row );
    $GLOBALS['wpdb']->current_session_rows = array( $session_row );

    $success = IARF_LMS_Contributor_Service::rewrite_merged_author( true, 5, array( 8, 8, 0 ) );
    merge_adapter_assert( true === $success, 'A complete adapter rewrite must succeed.' );
    merge_adapter_assert( 2 === count( $GLOBALS['wpdb']->updates ), 'Course and syllabus contributor rows must both move to the canonical author.' );
    merge_adapter_assert( 5 === (int) $GLOBALS['wpdb']->updates[0][1]['library_author_id'] && 5 === (int) $GLOBALS['wpdb']->updates[1][1]['library_author_id'], 'Every adapter write must use the canonical author ID.' );

    $GLOBALS['wpdb']->updates = array();
    $GLOBALS['wpdb']->fail_update = true;
    $failed = IARF_LMS_Contributor_Service::rewrite_merged_author( true, 5, array( 8 ) );
    merge_adapter_assert( is_wp_error( $failed ) && 'lms_author_merge_failed' === $failed->get_error_code(), 'A failed contributor write must propagate a rollback-triggering error to Free Library.' );
    merge_adapter_assert( 500 === (int) ( $failed->get_error_data()['status'] ?? 0 ), 'Adapter merge failures must retain an explicit server-error status.' );

    $prior = new WP_Error( 'prior_failure', '', array( 'status' => 409 ) );
    merge_adapter_assert( $prior === IARF_LMS_Contributor_Service::rewrite_merged_author( $prior, 5, array( 8 ) ), 'The adapter must preserve a prior filter failure.' );

    $GLOBALS['wpdb']->last_error = '';
    $GLOBALS['wpdb']->counts = array( 1, 0 );
    $delete_blocked = IARF_LMS_Contributor_Service::guard_author_delete( true, 5 );
    merge_adapter_assert( is_wp_error( $delete_blocked ) && 'lms_author_in_use' === $delete_blocked->get_error_code(), 'Course contributor references must block canonical author deletion.' );
    $GLOBALS['wpdb']->counts = array( 0, 0 );
    merge_adapter_assert( true === IARF_LMS_Contributor_Service::guard_author_delete( true, 5 ), 'An unreferenced canonical author must remain deletable.' );
    fwrite( STDOUT, "LMS author merge legacy test passed.\n" );
}

$GLOBALS['wpdb'] = new LMS_Author_Merge_WPDB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php';

$mode = 'all';
foreach ( array_slice( $argv, 1 ) as $argument ) {
    if ( in_array( $argument, array( '--legacy-only', '--current-reads-only' ), true ) ) {
        if ( 'all' !== $mode ) {
            fwrite( STDERR, "Use at most one test-selection option.\n" );
            exit( 2 );
        }
        $mode = '--current-reads-only' === $argument ? 'current' : 'legacy';
    } else {
        fwrite( STDERR, "Usage: php tests/lms_author_merge_adapter_test.php [--legacy-only|--current-reads-only]\n" );
        exit( 2 );
    }
}

if ( 'current' !== $mode ) merge_run_legacy_tests();
if ( 'legacy' !== $mode ) merge_run_current_reference_tests();
