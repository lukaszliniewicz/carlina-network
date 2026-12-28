<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_test_is_admin'] = false;
$GLOBALS['iarf_test_approval_status'] = [];
$GLOBALS['iarf_test_admin_capabilities'] = array();

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function absint( $value ) {
    return abs( (int) $value );
}

function current_user_can( $capability ) {
    return $capability === 'manage_options' && ! empty( $GLOBALS['iarf_test_is_admin'] );
}

/**
 * Resolve the named principal independently of the ambient administrator.
 *
 * @param int    $user_id Explicit synthetic principal.
 * @param string $capability Requested capability.
 * @return bool
 */
function user_can( $user_id, $capability ) {
	return 'manage_options' === $capability && ! empty( $GLOBALS['iarf_test_admin_capabilities'][ (int) $user_id ] );
}

// A site's filters, applied as WordPress applies them (in registration order).
$GLOBALS['iarf_test_filters'] = array();
function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
    $GLOBALS['iarf_test_filters'][ $hook ][] = $callback;
    return true;
}
function apply_filters( string $hook, $value, ...$args ) {
    foreach ( $GLOBALS['iarf_test_filters'][ $hook ] ?? array() as $callback ) {
        $value = $callback( $value, ...$args );
    }
    return $value;
}
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}

function get_user_meta( $user_id, $key, $single ) {
    if ( $key !== 'iarf_approval_status' ) return '';
    return $GLOBALS['iarf_test_approval_status'][(int) $user_id] ?? 'approved';
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';

function assert_policy( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS access policy test failed: {$message}\n" );
        exit( 1 );
    }
}

function test_course( string $mode, string $status = 'published', int $preview = 0 ): object {
    return (object) [
        'id' => 41,
        'status' => $status,
        // A course holds a published revision once it has been published, and keeps it when archived.
        'published_revision_id' => in_array( $status, [ 'published', 'archived' ], true ) ? 1201 : 0,
        'access_mode' => $mode,
        'requires_enrollment' => $mode === 'enrollment' ? 1 : 0,
        'public_preview' => $preview,
        'instructor_id' => 99,
    ];
}

$public = test_course( 'public' );
assert_policy( IARF_LMS_Access_Policy::can_view_overview( $public, 0 ), 'public overview must be anonymous' );
assert_policy( IARF_LMS_Access_Policy::can_view_content( $public, 0, false ), 'public content must be anonymous' );
assert_policy( ! IARF_LMS_Access_Policy::can_join_discussion( $public, 0, false ), 'public discussion must require login' );
assert_policy( IARF_LMS_Access_Policy::can_join_discussion( $public, 7, false ), 'a logged-in user may join a public discussion' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_participants( $public, 7, false ), 'public participants remain private' );

$GLOBALS['iarf_test_approval_status'][8] = 'pending';
assert_policy( IARF_LMS_Access_Policy::can_view_content( $public, 8, false ), 'pending accounts still receive anonymous public content' );
assert_policy( ! IARF_LMS_Access_Policy::can_join_discussion( $public, 8, false ), 'pending accounts cannot join community discussions' );
assert_policy( IARF_LMS_Access_Policy::can_view_overview( test_course( 'members' ), 8 ), 'published overview metadata is public even while an account is pending' );
assert_policy( ! IARF_LMS_Access_Policy::capabilities( $public, 8, false )['can_enroll'], 'pending accounts cannot enroll' );

$members = test_course( 'members' );
assert_policy( IARF_LMS_Access_Policy::can_view_overview( $members, 0 ), 'published member overview must be anonymous' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $members, 0, false ), 'member content must not be anonymous' );
assert_policy( IARF_LMS_Access_Policy::can_view_content( $members, 7, false ), 'member content must be available after login' );

$enrollment = test_course( 'enrollment' );
assert_policy( IARF_LMS_Access_Policy::can_view_overview( $enrollment, 0 ), 'published enrollment overview must be anonymous' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $enrollment, 0, false ), 'enrollment content must not be anonymous' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $enrollment, 7, false ), 'enrollment content must reject nonparticipants' );
assert_policy( IARF_LMS_Access_Policy::can_view_content( $enrollment, 7, true ), 'enrollment content must accept participants' );
assert_policy( IARF_LMS_Access_Policy::can_view_participants( $enrollment, 7, true ), 'participants may view the participant list' );

$draft = test_course( 'public', 'draft', 1 );
assert_policy( ! IARF_LMS_Access_Policy::can_view_overview( $draft, 0 ), 'draft previews must not be public' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $draft, 0, false ), 'draft content must not be public' );
assert_policy( IARF_LMS_Access_Policy::can_view_content( $draft, 99, false ), 'the owning instructor may view a draft' );
assert_policy( ! IARF_LMS_Access_Policy::capabilities( $public, 99, false )['can_enroll'], 'course instructors must remain represented by their instructor row rather than enroll as participants' );

$separated = test_course( 'members', 'draft' );
$separated->manager_user_id = 7;
$separated->instructor_id = 99;
assert_policy( IARF_LMS_Access_Policy::can_manage( $separated, 7 ), 'private manager must receive course-specific management' );
assert_policy( ! IARF_LMS_Access_Policy::is_course_instructor( $separated, 7 ), 'manager must not be projected as public instructor' );
assert_policy( ! IARF_LMS_Access_Policy::can_manage( $separated, 99 ), 'public contributor must not receive management without manager assignment' );

$GLOBALS['iarf_test_is_admin'] = true;
$GLOBALS['iarf_test_admin_capabilities'] = array(
	1  => true,
	99 => true,
);
assert_policy( IARF_LMS_Access_Policy::can_view_content( $draft, 1, false ), 'a site admin may view a draft' );
assert_policy( IARF_LMS_Access_Policy::capabilities( $public, 1, false )['can_enroll'], 'a site admin who is not the course instructor may enroll as a participant' );
assert_policy( ! IARF_LMS_Access_Policy::capabilities( $public, 99, false )['can_enroll'], 'an admin who is also the course instructor must remain represented by their instructor row' );
$GLOBALS['iarf_test_is_admin'] = false;
$GLOBALS['iarf_test_admin_capabilities'] = array();

$archived = test_course( 'public', 'archived' );
assert_policy( IARF_LMS_Access_Policy::can_view_content( $archived, 0, false ), 'archived public content remains readable' );
$archived_members = test_course( 'members', 'archived' );
assert_policy( IARF_LMS_Access_Policy::can_view_overview( $archived_members, 0 ), 'archived member overview remains public' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $archived_members, 0, false ), 'archived member content remains login-protected' );

// An archived course that was never published is not published, and a withdrawn course is a draft.
$archived_unpublished = test_course( 'public', 'archived' );
$archived_unpublished->published_revision_id = 0;
assert_policy( ! IARF_LMS_Access_Policy::can_view_overview( $archived_unpublished, 0 ), 'an archived course that was never published has no public overview' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $archived_unpublished, 0, false ), 'an archived course that was never published serves no content' );
$withdrawn = test_course( 'public', 'draft' );
$withdrawn->published_revision_id = 1201;
assert_policy( ! IARF_LMS_Access_Policy::can_view_overview( $withdrawn, 0 ), 'a withdrawn course keeps no public overview' );

$caps = IARF_LMS_Access_Policy::capabilities( $public, 0, false );
assert_policy( $caps['can_view_content'] === true, 'public capability must expose content' );
assert_policy( $caps['can_join_discussion'] === false, 'anonymous capability must lock discussion' );
assert_policy( $caps['login_required_for_discussion'] === true, 'anonymous discussion must explain login' );

$legacy_restricted = (object) [ 'requires_enrollment' => 1 ];
$legacy_open = (object) [ 'requires_enrollment' => 0 ];
assert_policy( IARF_LMS_Access_Policy::normalize_access_mode( $legacy_restricted ) === 'enrollment', 'legacy restricted migration' );
assert_policy( IARF_LMS_Access_Policy::normalize_access_mode( $legacy_open ) === 'members', 'legacy open content must not become public' );

// Ambient capability and the explicit target are intentionally different.
$principal_course                  = test_course( 'enrollment' );
$principal_course->manager_user_id = 99;
foreach ( array( true, false ) as $ambient_admin ) {
	$GLOBALS['iarf_test_is_admin']           = $ambient_admin;
	$GLOBALS['iarf_test_admin_capabilities'] = array( 1 => true );
	$target                                  = $ambient_admin ? 7 : 1;
	$allow                                   = ! $ambient_admin;
	assert_policy( IARF_LMS_Access_Policy::can_manage( $principal_course, $target ) === $allow, 'management follows the explicit principal' );
	assert_policy( IARF_LMS_Access_Policy::is_course_staff( $principal_course, $target ) === $allow, 'staff follows the explicit principal' );
	assert_policy( IARF_LMS_Access_Policy::can_view_learning_analytics( $principal_course, $target ) === $allow, 'operational authority follows the explicit principal' );
	assert_policy( IARF_LMS_Access_Policy::can_view_content( $principal_course, $target, false ) === $allow, 'enrollment content follows the explicit principal' );
	$principal_caps = IARF_LMS_Access_Policy::capabilities( $principal_course, $target, false );
	assert_policy( $allow === $principal_caps['can_manage_course'] && $allow === $principal_caps['can_view_content'] && $allow === $principal_caps['can_view_learning_analytics'], 'capability projection follows the explicit principal' );
}
// The independent site-admin field must not let an ordinary manager enroll.
$principal_course->manager_user_id = 7;
$GLOBALS['iarf_test_is_admin']     = true;
assert_policy( ! IARF_LMS_Access_Policy::capabilities( $principal_course, 7, false )['can_enroll'], 'ambient admin cannot make an ordinary manager eligible to enroll' );
$GLOBALS['iarf_test_is_admin']           = false;
$GLOBALS['iarf_test_admin_capabilities'] = array( 7 => true );
assert_policy( IARF_LMS_Access_Policy::capabilities( $principal_course, 7, false )['can_enroll'], 'explicit admin manager remains eligible without ambient privilege' );
$GLOBALS['iarf_test_admin_capabilities'] = array();

// Exercise the actual staff repository too: its read owns the availability
// guard, including during a migration and after a relationship changes.
define( 'ARRAY_A', 'ARRAY_A' );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/staff/class-course-staff-repository.php';

final class Policy_Staff_Read_DB {
    public string $prefix = 'wp_';
    public bool $available = false;
    public ?array $staff = null;
    public array $availability_queries = [];
    public array $row_queries = [];
    public array $enrollment_statuses = [];
    public array $enrollment_queries = [];

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $value ) {
            $replacement = is_int( $value ) ? (string) $value : "'" . addslashes( (string) $value ) . "'";
            $query = preg_replace_callback( '/%[ds]/', static fn() => $replacement, $query, 1 );
        }
        return $query;
    }

    public function get_var( $query ) {
        if ( str_contains( $query, 'SELECT status FROM wp_iarf_lms_enrollment' ) ) {
            $this->enrollment_queries[] = $query;
            preg_match( '/course_id = (\d+) AND user_id = (\d+)/', $query, $matches );
            return $this->enrollment_statuses[(int) ( $matches[1] ?? 0 )][(int) ( $matches[2] ?? 0 )] ?? null;
        }
        $this->availability_queries[] = $query;
        return $this->available ? $this->prefix . 'iarf_lms_course_staff' : null;
    }

    public function get_row( $query, $output ) {
        $this->row_queries[] = $query;
        assert_policy( $output === ARRAY_A, 'staff reads retain associative rows' );
        assert_policy( str_contains( $query, "WHERE course_id = 41 AND user_id = 7 AND status = 'active' LIMIT 1" ), 'staff reads retain course, actor and active-status fences' );
        return ( $this->staff['status'] ?? '' ) === 'active' ? $this->staff : null;
    }

    public function reset_counts(): void {
        $this->availability_queries = [];
        $this->row_queries = [];
        $this->enrollment_queries = [];
    }
}

$wpdb = new Policy_Staff_Read_DB();
$GLOBALS['wpdb'] = $wpdb;
$staff_course = test_course( 'members', 'draft' );
$staff_course->manager_user_id = 7;
assert_policy( IARF_LMS_Access_Policy::is_course_manager( $staff_course, 7 ), 'a missing staff table retains legacy manager compatibility' );
assert_policy( count( $wpdb->availability_queries ) === 1 && $wpdb->row_queries === [], 'missing-table reads stop after one availability check' );

$wpdb->available = true;
$wpdb->staff = [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'course_manager', 'status' => 'active', 'can_edit_course_content' => 1, 'can_manage_course_staff' => 1 ];
$staff_course->manager_user_id = 99;
$wpdb->reset_counts();
assert_policy( IARF_LMS_Access_Policy::is_course_manager( $staff_course, 7 ), 'an active staff manager overrides the legacy manager field after schema activation' );
assert_policy( count( $wpdb->availability_queries ) === 1 && count( $wpdb->row_queries ) === 1, 'one staff lookup performs one availability query and one row read' );

$capability_course = test_course( 'enrollment' );
$capability_course->is_full = false;
$wpdb->staff = null;
foreach ( [ 'active', 'completed' ] as $participating_status ) {
    $wpdb->enrollment_statuses[41][7] = $participating_status;
    $capabilities = IARF_LMS_Access_Policy::capabilities( $capability_course, 7, true, $participating_status );
    assert_policy( $capabilities['can_leave'] && ! $capabilities['can_enroll'], $participating_status . ' account may leave but cannot enroll again' );
}
foreach ( [ 'pending', 'dropped' ] as $nonparticipating_status ) {
    $wpdb->enrollment_statuses[41][7] = $nonparticipating_status;
    $capabilities = IARF_LMS_Access_Policy::capabilities( $capability_course, 7, false, $nonparticipating_status );
    assert_policy( ! $capabilities['can_leave'] && ! $capabilities['can_enroll'], $nonparticipating_status . ' row grants neither leave nor self-reactivation' );
}
foreach ( [ 'withdrawn', 'withdrawn_completed' ] as $withdrawn_status ) {
    $wpdb->enrollment_statuses[41][7] = $withdrawn_status;
    $capabilities = IARF_LMS_Access_Policy::capabilities( $capability_course, 7, false, $withdrawn_status );
    assert_policy( ! $capabilities['can_leave'] && $capabilities['can_enroll'], $withdrawn_status . ' account may rejoin but cannot leave twice as a participant' );
}
unset( $wpdb->enrollment_statuses[41][7] );
$capabilities = IARF_LMS_Access_Policy::capabilities( $capability_course, 7, false, '' );
assert_policy( ! $capabilities['can_leave'] && $capabilities['can_enroll'], 'an account without an enrollment may enroll but cannot leave' );
$wpdb->enrollment_statuses[41][7] = 'active';
$wpdb->reset_counts();
$capabilities = IARF_LMS_Access_Policy::capabilities( $capability_course, 7 );
assert_policy( $capabilities['can_leave'] && 1 === count( $wpdb->enrollment_queries ), 'omitted enrollment inputs read the stored status once' );
$wpdb->reset_counts();
$capabilities = IARF_LMS_Access_Policy::capabilities( $capability_course, 7, true );
assert_policy( $capabilities['can_leave'] && [] === $wpdb->enrollment_queries, 'boolean-only compatibility treats true as active without an enrollment read' );
$wpdb->reset_counts();
$capabilities = IARF_LMS_Access_Policy::capabilities( $capability_course, 7, false, 'dropped' );
assert_policy( ! $capabilities['can_leave'] && ! $capabilities['can_enroll'] && [] === $wpdb->enrollment_queries, 'a supplied raw dropped status preserves enrollment restrictions without a read' );
$wpdb->reset_counts();
$capabilities = IARF_LMS_Access_Policy::capabilities( $capability_course, 7, false, 'withdrawn_completed' );
assert_policy( ! $capabilities['can_leave'] && $capabilities['can_enroll'] && [] === $wpdb->enrollment_queries, 'a supplied voluntary-completion status permits eligible rejoin without a read' );
$wpdb->reset_counts();
$GLOBALS['iarf_test_approval_status'][7] = 'pending';
$wpdb->enrollment_statuses[41][7] = 'active';
$capabilities = IARF_LMS_Access_Policy::capabilities( $capability_course, 7, true, 'active' );
assert_policy( ! $capabilities['can_leave'], 'an unapproved participant receives no self-leave capability' );
$GLOBALS['iarf_test_approval_status'][7] = 'approved';
unset( $wpdb->enrollment_statuses[41][7] );

$separated->manager_user_id = 7;
$separated->status = 'published';
$separated->published_revision_id = 1201;
$wpdb->enrollment_statuses[41][7] = 'withdrawn';
$leader_capabilities = IARF_LMS_Access_Policy::capabilities( $separated, 7, false, 'withdrawn' );
assert_policy( $leader_capabilities['can_manage_course'], 'a voluntary leave does not remove existing leader management permission' );
assert_policy( $leader_capabilities['can_enroll'], 'a leader who voluntarily left may rejoin their preserved participant enrollment' );
unset( $wpdb->enrollment_statuses[41][7] );

$wpdb->staff = [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'course_manager', 'status' => 'active', 'can_edit_course_content' => 1, 'can_manage_course_staff' => 1 ];
$wpdb->staff['role'] = 'analyst';
$wpdb->staff['can_edit_course_content'] = 0;
$wpdb->staff['can_manage_course_staff'] = 0;
$wpdb->staff['can_view_learning_analytics'] = 1;
assert_policy( ! IARF_LMS_Access_Policy::can_manage( $staff_course, 7 ), 'an analyst is not a course editor or manager' );
assert_policy( IARF_LMS_Access_Policy::can_view_learning_analytics( $staff_course, 7 ), 'an analyst retains the assigned operational capability' );
assert_policy( ! IARF_LMS_Access_Policy::can_grade_assessments( $staff_course, 7 ), 'an analyst does not gain unassigned grading access' );

$wpdb->staff['status'] = 'inactive';
assert_policy( ! IARF_LMS_Access_Policy::can_view_learning_analytics( $staff_course, 7 ), 'a deactivated relationship is observed by the next read' );
$wpdb->staff['status'] = 'active';
$GLOBALS['iarf_test_approval_status'][7] = 'pending';
$wpdb->reset_counts();
assert_policy( ! IARF_LMS_Access_Policy::can_view_learning_analytics( $staff_course, 7 ), 'pending membership blocks an active operational grant' );
assert_policy( $wpdb->availability_queries === [] && $wpdb->row_queries === [], 'pending membership fails before private staff reads' );
$GLOBALS['iarf_test_approval_status'][7] = 'approved';

$wpdb->available = false;
$wpdb->reset_counts();
assert_policy( ! IARF_LMS_Access_Policy::can_view_learning_analytics( $staff_course, 7 ), 'schema disappearance is observed without retaining the prior staff grant' );
assert_policy( count( $wpdb->availability_queries ) === 1 && $wpdb->row_queries === [], 'the repository guards a later unavailable schema once' );
$GLOBALS['iarf_test_is_admin'] = true;
$GLOBALS['iarf_test_admin_capabilities'][7] = true;
$wpdb->reset_counts();
assert_policy( IARF_LMS_Access_Policy::can_manage( $staff_course, 7 ), 'site administrators retain management access' );
assert_policy( $wpdb->availability_queries === [] && $wpdb->row_queries === [], 'site administrator management does not read private staff rows' );


// Both decisions consume one current staff-row observation, then use only the
// legacy compatibility projection when no active staff row grants the result.
$GLOBALS['iarf_test_is_admin'] = false;
$GLOBALS['iarf_test_admin_capabilities'] = array();
$GLOBALS['iarf_test_approval_status'][7] = 'approved';
$decision_cases = [
    'active editor' => [
        'staff' => [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'teaching_assistant', 'status' => 'active', 'can_edit_course_content' => 1, 'can_manage_course_staff' => 0 ],
        'manager_id' => 99, 'instructor_id' => 98, 'can_manage' => true, 'is_course_staff' => true,
    ],
    'role manager without edit flag' => [
        'staff' => [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'course_manager', 'status' => 'active', 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0 ],
        'manager_id' => 99, 'instructor_id' => 98, 'can_manage' => true, 'is_course_staff' => true,
    ],
    'staff management grant on non-manager role' => [
        'staff' => [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'instructor', 'status' => 'active', 'can_edit_course_content' => 0, 'can_manage_course_staff' => 1 ],
        'manager_id' => 99, 'instructor_id' => 98, 'can_manage' => true, 'is_course_staff' => true,
    ],
    'active analyst without management flags' => [
        'staff' => [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'analyst', 'status' => 'active', 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0 ],
        'manager_id' => 99, 'instructor_id' => 98, 'can_manage' => false, 'is_course_staff' => true,
    ],
    'inactive manager row without compatibility assignment' => [
        'staff' => [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'course_manager', 'status' => 'inactive', 'can_edit_course_content' => 1, 'can_manage_course_staff' => 1 ],
        'manager_id' => 99, 'instructor_id' => 98, 'can_manage' => false, 'is_course_staff' => false,
    ],
    'absent row without compatibility assignment' => [
        'staff' => null,
        'manager_id' => 99, 'instructor_id' => 98, 'can_manage' => false, 'is_course_staff' => false,
    ],
    'legacy manager compatibility' => [
        'staff' => null,
        'manager_id' => 7, 'instructor_id' => 99, 'can_manage' => true, 'is_course_staff' => true,
    ],
    'legacy instructor fallback' => [
        'staff' => null,
        'manager_id' => 0, 'instructor_id' => 7, 'can_manage' => true, 'is_course_staff' => true,
    ],
    'foreign manager overrides instructor fallback' => [
        'staff' => null,
        'manager_id' => 8, 'instructor_id' => 7, 'can_manage' => false, 'is_course_staff' => false,
    ],
];
foreach ( $decision_cases as $case_name => $case ) {
    $wpdb->available = true;
    $wpdb->staff = $case['staff'];
    $case_course = test_course( 'members' );
    $case_course->manager_user_id = $case['manager_id'];
    $case_course->instructor_id = $case['instructor_id'];
    foreach ( [ 'can_manage', 'is_course_staff' ] as $decision ) {
        $wpdb->reset_counts();
        $actual = IARF_LMS_Access_Policy::$decision( $case_course, 7 );
        assert_policy( $actual === $case[ $decision ], "{$decision} behavior for {$case_name}" );
        assert_policy(
            count( $wpdb->availability_queries ) === 1 && count( $wpdb->row_queries ) === 1,
            "{$decision} reads one fresh available-schema row for {$case_name}"
        );
    }
}

// Invalid actors and courses stop before repository access. Membership is
// checked before the admin shortcut in is_course_staff, while can_manage keeps
// its established admin-before-membership guard order.
$guard_course = test_course( 'members' );
$guard_course->manager_user_id = 99;
$guard_course->instructor_id = 98;
$wpdb->available = true;
$wpdb->staff = [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'teaching_assistant', 'status' => 'active', 'can_edit_course_content' => 1, 'can_manage_course_staff' => 0 ];
$wpdb->reset_counts();
assert_policy( ! IARF_LMS_Access_Policy::can_manage( null, 7 ), 'can_manage rejects an invalid course' );
assert_policy( ! IARF_LMS_Access_Policy::is_course_staff( null, 7 ), 'is_course_staff rejects an invalid course' );
assert_policy( ! IARF_LMS_Access_Policy::can_manage( $guard_course, 0 ), 'can_manage rejects a missing actor' );
assert_policy( ! IARF_LMS_Access_Policy::is_course_staff( $guard_course, 0 ), 'is_course_staff rejects a missing actor' );
assert_policy( $wpdb->availability_queries === [] && $wpdb->row_queries === [], 'invalid courses and actors cause no private staff reads' );

$GLOBALS['iarf_test_approval_status'][7] = 'pending';
$wpdb->reset_counts();
assert_policy( ! IARF_LMS_Access_Policy::can_manage( $guard_course, 7 ), 'pending membership blocks can_manage' );
assert_policy( ! IARF_LMS_Access_Policy::is_course_staff( $guard_course, 7 ), 'pending membership blocks is_course_staff' );
assert_policy( $wpdb->availability_queries === [] && $wpdb->row_queries === [], 'pending membership fails before private staff reads' );
$GLOBALS['iarf_test_is_admin'] = true;
$GLOBALS['iarf_test_admin_capabilities'][7] = true;
$wpdb->reset_counts();
assert_policy( IARF_LMS_Access_Policy::can_manage( $guard_course, 7 ), 'can_manage preserves its admin-before-membership shortcut' );
assert_policy( ! IARF_LMS_Access_Policy::is_course_staff( $guard_course, 7 ), 'is_course_staff preserves its membership-before-admin guard' );
assert_policy( $wpdb->availability_queries === [] && $wpdb->row_queries === [], 'admin guard paths do not read private staff rows' );
$GLOBALS['iarf_test_is_admin'] = false;
$GLOBALS['iarf_test_admin_capabilities'] = array();
$GLOBALS['iarf_test_approval_status'][7] = 'approved';

// Every invocation sees deactivation, membership changes, and schema removal
// made after the preceding decision; no row is retained across calls.
$transition_course = test_course( 'members' );
$transition_course->manager_user_id = 99;
$transition_course->instructor_id = 98;
$wpdb->available = true;
$wpdb->staff = [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'teaching_assistant', 'status' => 'active', 'can_edit_course_content' => 1, 'can_manage_course_staff' => 0 ];
foreach ( [ 'can_manage', 'is_course_staff' ] as $decision ) {
    $wpdb->reset_counts();
    assert_policy( IARF_LMS_Access_Policy::$decision( $transition_course, 7 ), "{$decision} sees the active grant" );
    assert_policy( count( $wpdb->availability_queries ) === 1 && count( $wpdb->row_queries ) === 1, "{$decision} uses one row observation before deactivation" );
}
$wpdb->staff['status'] = 'inactive';
foreach ( [ 'can_manage', 'is_course_staff' ] as $decision ) {
    $wpdb->reset_counts();
    assert_policy( ! IARF_LMS_Access_Policy::$decision( $transition_course, 7 ), "{$decision} sees grant deactivation on the next call" );
    assert_policy( count( $wpdb->availability_queries ) === 1 && count( $wpdb->row_queries ) === 1, "{$decision} reads current membership after deactivation" );
}

$wpdb->staff['status'] = 'active';
foreach ( [ 'can_manage', 'is_course_staff' ] as $decision ) {
    $wpdb->reset_counts();
    assert_policy( IARF_LMS_Access_Policy::$decision( $transition_course, 7 ), "{$decision} sees approved membership before the membership transition" );
}
$GLOBALS['iarf_test_approval_status'][7] = 'pending';
foreach ( [ 'can_manage', 'is_course_staff' ] as $decision ) {
    $wpdb->reset_counts();
    assert_policy( ! IARF_LMS_Access_Policy::$decision( $transition_course, 7 ), "{$decision} sees pending membership on the next call" );
    assert_policy( $wpdb->availability_queries === [] && $wpdb->row_queries === [], "{$decision} stops before staff reads for pending membership" );
}
$GLOBALS['iarf_test_approval_status'][7] = 'approved';

foreach ( [ 'can_manage', 'is_course_staff' ] as $decision ) {
    $wpdb->available = true;
    $wpdb->staff['status'] = 'active';
    $wpdb->reset_counts();
    assert_policy( IARF_LMS_Access_Policy::$decision( $transition_course, 7 ), "{$decision} sees the available staff schema before removal" );
    $wpdb->available = false;
    $wpdb->reset_counts();
    assert_policy( ! IARF_LMS_Access_Policy::$decision( $transition_course, 7 ), "{$decision} sees schema disappearance on the next call" );
    assert_policy( count( $wpdb->availability_queries ) === 1 && $wpdb->row_queries === [], "{$decision} checks unavailable schema once and reads no row" );
}

// Course-owner decision (14 December 2026): on a published course every
// staff role reads the content in every access mode; teaching assistants and
// graders also post in the discussion, analysts read it but cannot post.
$wpdb->available = true;
$wpdb->staff     = null;
$staff_role_presets = [
    'teaching_assistant' => [ 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0, 'can_manage_assessments' => 0, 'can_view_learning_analytics' => 1, 'can_view_participant_identity' => 1, 'can_grade_assessments' => 1, 'can_manage_completion_rules' => 0, 'can_manage_certificates' => 0, 'can_export_learning_data' => 0 ],
    'grader'             => [ 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0, 'can_manage_assessments' => 0, 'can_view_learning_analytics' => 0, 'can_view_participant_identity' => 1, 'can_grade_assessments' => 1, 'can_manage_completion_rules' => 0, 'can_manage_certificates' => 0, 'can_export_learning_data' => 0 ],
    'analyst'            => [ 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0, 'can_manage_assessments' => 0, 'can_view_learning_analytics' => 1, 'can_view_participant_identity' => 0, 'can_grade_assessments' => 0, 'can_manage_completion_rules' => 0, 'can_manage_certificates' => 0, 'can_export_learning_data' => 1 ],
];
foreach ( [ 'public', 'members', 'enrollment' ] as $staff_mode ) {
    $staff_mode_course = test_course( $staff_mode );
    foreach ( $staff_role_presets as $staff_role => $staff_preset ) {
        $wpdb->staff = array_merge(
            [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => $staff_role, 'status' => 'active' ],
            $staff_preset
        );
        $may_post = 'analyst' !== $staff_role;
        assert_policy( IARF_LMS_Access_Policy::can_view_content( $staff_mode_course, 7, false ), "{$staff_role} sees content on a {$staff_mode} course without enrolling" );
        assert_policy( IARF_LMS_Access_Policy::can_manage( $staff_mode_course, 7 ) === false, "{$staff_role} gains no management rights from content access on a {$staff_mode} course" );
        assert_policy( IARF_LMS_Access_Policy::can_read_discussion( $staff_mode_course, 7, false ), "{$staff_role} reads the discussion on a {$staff_mode} course" );
        assert_policy( IARF_LMS_Access_Policy::can_join_discussion( $staff_mode_course, 7, false ) === $may_post, "{$staff_role} discussion posting on a {$staff_mode} course" );
        $role_caps = IARF_LMS_Access_Policy::capabilities( $staff_mode_course, 7, false );
        assert_policy( $role_caps['can_view_content'] === true && $role_caps['can_read_discussion'] === true && $role_caps['can_join_discussion'] === $may_post, "{$staff_role} capability summary on a {$staff_mode} course" );
    }
    // No staff row: a removed staff member, and any non-enrolled member, gets
    // nothing on an enrolment course; an enrolled learner gets both rights.
    $wpdb->staff = null;
    assert_policy( IARF_LMS_Access_Policy::can_read_discussion( $staff_mode_course, 7, false ) === ( 'enrollment' !== $staff_mode ), "non-enrolled member discussion read on a {$staff_mode} course" );
    assert_policy( IARF_LMS_Access_Policy::can_join_discussion( $staff_mode_course, 7, false ) === ( 'enrollment' !== $staff_mode ), "non-enrolled member discussion posting on a {$staff_mode} course" );
    assert_policy( IARF_LMS_Access_Policy::can_view_content( $staff_mode_course, 7, true ), "enrolled learner sees content on a {$staff_mode} course" );
    assert_policy( IARF_LMS_Access_Policy::can_read_discussion( $staff_mode_course, 7, true ), "enrolled learner reads the discussion on a {$staff_mode} course" );
    assert_policy( IARF_LMS_Access_Policy::can_join_discussion( $staff_mode_course, 7, true ), "enrolled learner posts in the discussion on a {$staff_mode} course" );
}
// Drafts stay with managers: a staff row alone opens neither content nor discussion.
foreach ( [ 'teaching_assistant', 'analyst' ] as $draft_role ) {
    $wpdb->staff = array_merge(
        [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => $draft_role, 'status' => 'active' ],
        $staff_role_presets[ $draft_role ]
    );
    $draft_staff_course = test_course( 'enrollment', 'draft' );
    assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $draft_staff_course, 7, true ), "{$draft_role} sees no draft content" );
    assert_policy( ! IARF_LMS_Access_Policy::can_read_discussion( $draft_staff_course, 7, true ), "{$draft_role} reads no draft discussion" );
    assert_policy( ! IARF_LMS_Access_Policy::can_join_discussion( $draft_staff_course, 7, true ), "{$draft_role} posts in no draft discussion" );
}
// A pending analyst is not a staff reader either.
$wpdb->staff = array_merge(
    [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'analyst', 'status' => 'active' ],
    $staff_role_presets['analyst']
);
$GLOBALS['iarf_test_approval_status'][7] = 'pending';
assert_policy( ! IARF_LMS_Access_Policy::can_read_discussion( test_course( 'enrollment' ), 7, false ), 'pending analyst reads no enrolment discussion' );
assert_policy( ! IARF_LMS_Access_Policy::can_join_discussion( test_course( 'enrollment' ), 7, false ), 'pending analyst posts in no enrolment discussion' );
$GLOBALS['iarf_test_approval_status'][7] = 'approved';
// An analyst row that also carries editing rights manages the course, so it posts.
$wpdb->staff = array_merge(
    [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'analyst', 'status' => 'active' ],
    $staff_role_presets['analyst'],
    [ 'can_edit_course_content' => 1 ]
);
assert_policy( IARF_LMS_Access_Policy::can_manage( test_course( 'enrollment' ), 7 ), 'an analyst row with editing rights manages the course' );
assert_policy( IARF_LMS_Access_Policy::can_join_discussion( test_course( 'enrollment' ), 7, false ), 'a managing analyst row still posts in the discussion' );
$wpdb->staff = null;

// A site's refusals take access away once the course's own rules allow it, and never give it.
$GLOBALS['iarf_test_filters'] = array();
$join_error = new WP_Error( 'course_paid', 'Join the members programme to read this course.', array( 'status' => 403, 'link' => 'https://iarf.example/join' ) );
add_filter( 'iarf_lms_may_view', static fn() => $join_error );

$public = test_course( 'public' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $public, 7, false ), 'a site can refuse a public course to a member' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $public, 0, false ), 'a site can refuse a public course to a visitor' );
assert_policy( IARF_LMS_Access_Policy::view_refusal( $public, 7 ) === $join_error, 'the refusal the site returns is the one the policy gives' );
assert_policy(
    IARF_LMS_Access_Policy::capabilities( $public, 7, false )['view_refusal'] === array( 'message' => 'Join the members programme to read this course.', 'link' => 'https://iarf.example/join' ),
    'the app receives the site message and its link'
);

$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_lms_may_view', static fn() => true );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( test_course( 'enrollment' ), 7, false ), 'a site cannot open enrolment content to a member who is not enrolled' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( test_course( 'members' ), 8, false ), 'a site cannot open members content to a pending account' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( test_course( 'members', 'draft' ), 7, false ), 'a site cannot open a draft course' );
assert_policy( IARF_LMS_Access_Policy::can_view_content( test_course( 'enrollment' ), 7, true ), 'a site that allows an enrolled member does not take the access the rules give' );

// The course's own manager is not refused by a site.
$wpdb->staff = array_merge(
    [ 'id' => 1, 'course_id' => 41, 'user_id' => 7, 'role' => 'analyst', 'status' => 'active' ],
    $staff_role_presets['analyst'],
    [ 'can_edit_course_content' => 1 ]
);
assert_policy( IARF_LMS_Access_Policy::can_manage( test_course( 'enrollment' ), 7 ), 'the fixture: an analyst with editing rights manages the course' );
$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_lms_may_view', static fn() => $join_error );
assert_policy( IARF_LMS_Access_Policy::can_view_content( test_course( 'enrollment' ), 7, false ), 'a site refusal does not reach a manager of the course' );
$wpdb->staff = null;

// Anything but true refuses, and a link that is not an http or https address is not passed on.
$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_lms_may_view', static fn() => 'yes' );
assert_policy( ! IARF_LMS_Access_Policy::can_view_content( $public, 7, false ), 'a site answer other than true refuses' );
assert_policy( 'course_content_refused' === IARF_LMS_Access_Policy::view_refusal( $public, 7 )->get_error_code(), 'a refusal without a message gets the generic one' );
$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_lms_may_view', static fn() => new WP_Error( 'course_paid', 'Join the programme.', array( 'link' => 'javascript:alert(1)' ) ) );
assert_policy(
    IARF_LMS_Access_Policy::capabilities( $public, 7, false )['view_refusal'] === array( 'message' => 'Join the programme.', 'link' => '' ),
    'a link that is not an http or https address is dropped and the message kept'
);

// Every refusal carries an HTTP status: the one the site names, else 403. Without one WordPress would answer 500.
$refusal_cases = array(
    'a refusal with a link and no status' => array( new WP_Error( 'course_paid', 'Join the programme.', array( 'link' => 'https://iarf.example/join' ) ), 'Join the programme.', array( 'status' => 403, 'link' => 'https://iarf.example/join' ) ),
    'a refusal without data'              => array( new WP_Error( 'course_paid', 'Join the programme.' ), 'Join the programme.', array( 'status' => 403 ) ),
    'a refusal that names a status'       => array( new WP_Error( 'course_paid', 'Join the programme.', array( 'status' => 402 ) ), 'Join the programme.', array( 'status' => 402 ) ),
    'an answer other than true'           => array( false, 'You cannot open the content of this course.', array( 'status' => 403 ) ),
);
foreach ( $refusal_cases as $case_name => list( $site_answer, $message, $data ) ) {
    $GLOBALS['iarf_test_filters'] = array();
    add_filter( 'iarf_lms_may_view', static fn() => $site_answer );
    $refusal = IARF_LMS_Access_Policy::view_refusal( $public, 7 );
    assert_policy( is_wp_error( $refusal ) && $message === $refusal->get_error_message(), "{$case_name} refuses with its message" );
    assert_policy( $data === $refusal->get_error_data(), "{$case_name} answers {$data['status']}" );
}

// Enrolment: a site can refuse an enrolment with its message and link, and cannot allow one the membership check refuses.
$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_lms_may_enrol', static fn() => true );
assert_policy( IARF_LMS_Access_Policy::capabilities( $public, 7, false )['can_enroll'], 'a member may enrol when the site allows it' );
assert_policy( ! IARF_LMS_Access_Policy::capabilities( $public, 8, false )['can_enroll'], 'a site allowing an enrolment does not allow a pending account' );
$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_lms_may_enrol', static fn() => new WP_Error( 'paid', 'Enrolment in this course needs a membership.', array( 'status' => 403, 'link' => 'https://iarf.example/membership' ) ) );
assert_policy( is_wp_error( IARF_LMS_Access_Policy::enrolment_refusal( 41, 7 ) ), 'a site can refuse an enrolment' );
$enrol_caps = IARF_LMS_Access_Policy::capabilities( $public, 7, false );
assert_policy( ! $enrol_caps['can_enroll'], 'a refused enrolment is not offered to the member' );
assert_policy(
    $enrol_caps['enrol_refusal'] === array( 'message' => 'Enrolment in this course needs a membership.', 'link' => 'https://iarf.example/membership' ),
    'the app receives the enrolment message and its link'
);

$GLOBALS['iarf_test_filters'] = array();
$wpdb->staff = null;

echo "LMS access policy and staff read boundary tests passed.\n";
