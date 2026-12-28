<?php

/**
 * The LMS course edit route callbacks and the policy kernel agree, or the pair is listed.
 *
 *   php tests/route_policy_callback_agreement_lms_course_test.php
 *
 * Family "lms-course": the course routes of iarf-lms/v1 that the course edit check guards, the 74 route methods that
 * IARF_LMS_API_Controller::check_edit_permission answers. The real controller reads course 1001 through
 * IARF_Course_Service and its staff row through IARF_LMS_Course_Staff_Repository, over an in-memory database answer
 * for course 1001 (instructor 39, staff 40 with editing rights). The other LMS callbacks are not in this family.
 * The rules are in tests/fixtures/route_policy_callback_agreement_support.php; the list is in
 * tests/fixtures/route-policy-known-differences.json.
 */

declare(strict_types=1);

require __DIR__ . '/fixtures/route_policy_callback_agreement_support.php';

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';

if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}

function __( $text, $domain = 'default' ) {
    return $text;
}

function absint( $value ) {
    return abs( (int) $value );
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function add_action( ...$args ) {
    return true;
}

function add_filter( ...$args ) {
    return true;
}

function apply_filters( $hook, $value, ...$args ) {
    return $value;
}

function do_action( ...$args ) {
}

function get_option( $name, $default = false ) {
    return $default;
}

function get_current_user_id() {
    return (int) $GLOBALS['route_policy_callback_user'];
}

function is_user_logged_in() {
    return (int) $GLOBALS['route_policy_callback_user'] > 0;
}

function lms_callback_has_capability( $user_id, $capability ) {
    return (int) $user_id === 42 && in_array( $capability, [ 'manage_options', 'edit_posts', 'edit_others_posts', 'bp_moderate' ], true );
}

function user_can( $user_id, $capability ) {
    return lms_callback_has_capability( $user_id, $capability );
}

function current_user_can( $capability ) {
    return lms_callback_has_capability( get_current_user_id(), $capability );
}

// The approval meta of the matrix world: account 31 is pending, every other account is approved.
function get_user_meta( $user_id, $key, $single = false ) {
    if ( $key === 'iarf_approval_status' ) {
        return (int) $user_id === 31 ? 'pending' : 'approved';
    }
    return '';
}

/**
 * The course rows of the matrix world: course 1001 has instructor 39 (the course author) and staff member 40, who
 * may edit the course content. The tables answer only what the course edit check reads.
 */
final class LMS_Course_Callback_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';

    public function prepare( $query, ...$args ) {
        $index = 0;
        return preg_replace_callback(
            '/%(d|s|i)/',
            static function ( $match ) use ( &$index, $args ) {
                $value = $args[ $index++ ] ?? '';
                if ( $match[1] === 'd' ) {
                    return (string) (int) $value;
                }
                return $match[1] === 'i' ? (string) $value : "'" . addslashes( (string) $value ) . "'";
            },
            (string) $query
        );
    }

    public function get_var( $query ) {
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", (string) $query, $match ) ) {
            return $match[1];
        }
        return null;
    }

    public function get_row( $query ) {
        $query = (string) $query;
        if ( preg_match( '/FROM wp_iarf_lms_courses WHERE id = (\d+)/', $query, $match ) && (int) $match[1] === 1001 ) {
            return (object) [
                'id'                    => 1001,
                'instructor_id'         => 39,
                'manager_user_id'       => 0,
                'access_mode'           => 'open',
                'requires_enrollment'   => 0,
                'status'                => 'published',
            ];
        }
        if ( preg_match( '/FROM wp_iarf_lms_course_staff WHERE course_id = (\d+) AND user_id = (\d+)/', $query, $match )
            && (int) $match[1] === 1001 && (int) $match[2] === 40 ) {
            return (object) [
                'course_id'               => 1001,
                'user_id'                 => 40,
                'role'                    => 'staff',
                'status'                  => 'active',
                'can_edit_course_content' => 1,
                'can_manage_course_staff' => 0,
            ];
        }
        return null;
    }

    public function get_results( $query ) {
        return [];
    }

    public function get_col( $query ) {
        return [];
    }
}

$GLOBALS['wpdb'] = new LMS_Course_Callback_Wpdb();

require_once $plugin . '/inc/lms/services/class-course-service.php';
require_once $plugin . '/inc/lms/services/class-access-policy.php';
require_once $plugin . '/inc/lms/staff/class-course-staff-repository.php';
require_once $plugin . '/inc/lms/api/class-lms-api-controller.php';

$controller = ( new ReflectionClass( 'IARF_LMS_API_Controller' ) )->newInstanceWithoutConstructor();
$course_service = new IARF_Course_Service();
$property = new ReflectionProperty( 'IARF_LMS_API_Controller', 'course_service' );
$property->setAccessible( true );
$property->setValue( $controller, $course_service );

route_policy_agreement_run(
    'lms-course',
    static fn( array $entry ): bool => $entry['permission_callback'] === 'IARF_LMS_API_Controller::check_edit_permission',
    [
        'IARF_LMS_API_Controller::check_edit_permission' => static fn( object $request ) => $controller->check_edit_permission( $request ),
    ]
);
