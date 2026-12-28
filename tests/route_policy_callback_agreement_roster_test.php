<?php

/**
 * The roster route callbacks and the policy kernel agree, or the pair is listed.
 *
 *   php tests/route_policy_callback_agreement_roster_test.php
 *
 * Family "roster": the roster, roster item and roster container routes of the calendar. The real roster controller
 * answers for the thirteen actors of the actor matrix. Roster 1001 belongs to group 1001 and item 1001 is in roster
 * 1001; the reads the controller makes are answered from that world. The routes whose kernel answer reads the roster
 * ID from the request body are not covered here. The rules are in tests/fixtures/route_policy_callback_agreement_support.php;
 * the list is in tests/fixtures/route-policy-known-differences.json.
 */

declare(strict_types=1);

require __DIR__ . '/fixtures/route_policy_callback_agreement_support.php';

$calendar_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';

if ( ! class_exists( 'WP_REST_Controller', false ) ) {
    class WP_REST_Controller {
    }
}

function __( $text, $domain = 'default' ) {
    return $text;
}

function absint( $value ) {
    return abs( (int) $value );
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    return true;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    return true;
}

function apply_filters( $hook, $value, ...$args ) {
    return $value;
}

function do_action( $hook, ...$args ) {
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

function roster_callback_has_capability( $user_id, $capability ) {
    $capabilities = [
        41 => [ 'edit_posts', 'edit_others_posts' ],
        42 => [ 'edit_posts', 'edit_others_posts', 'manage_options', 'bp_moderate' ],
    ];
    return in_array( $capability, $capabilities[ (int) $user_id ] ?? [], true );
}

function current_user_can( $capability ) {
    return roster_callback_has_capability( get_current_user_id(), $capability );
}

function groups_is_user_member( $user_id, $group_id ) {
    return in_array( (int) $user_id, route_policy_actor_matrix_groups()[ (int) $group_id ]['members'] ?? [], true );
}

function groups_is_user_admin( $user_id, $group_id ) {
    return in_array( (int) $user_id, route_policy_actor_matrix_groups()[ (int) $group_id ]['admins'] ?? [], true );
}

function groups_is_user_mod( $user_id, $group_id ) {
    return in_array( (int) $user_id, route_policy_actor_matrix_groups()[ (int) $group_id ]['mods'] ?? [], true );
}

function groups_get_group( $args ) {
    $group_id = (int) ( $args['group_id'] ?? 0 );
    $group = route_policy_actor_matrix_groups()[ $group_id ] ?? null;
    return $group === null ? false : (object) [ 'id' => $group_id, 'status' => $group['visibility'] ];
}

/**
 * The roster reads the controller makes: a roster's group, and a roster item with its roster. Roster 1001 is in group
 * 1001; item 1001 is in roster 1001.
 */
class Roster_Callback_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';

    public function prepare( $query, ...$args ) {
        $index = 0;
        return preg_replace_callback(
            '/%(d|s)/',
            static function ( $match ) use ( &$index, $args ) {
                $value = $args[ $index++ ] ?? '';
                return $match[1] === 'd' ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
            },
            (string) $query
        );
    }

    public function get_var( $query ) {
        if ( preg_match( '/FROM wp_iarf_cal_rosters WHERE id = (\d+)/', (string) $query, $match ) && (int) $match[1] === 1001 ) {
            return '1001';
        }
        return null;
    }

    public function get_row( $query ) {
        if ( preg_match( '/FROM wp_iarf_cal_roster_items i\s.*WHERE i\.id = (\d+)/s', (string) $query, $match ) && (int) $match[1] === 1001 ) {
            // The item's manager is actor 37, the owner the matrix world gives the roster record.
            return (object) [ 'id' => 1001, 'roster_id' => 1001, 'course_id' => 0, 'item_type' => 'role', 'manager_id' => 37, 'edit_token' => 'matrix-item-token' ];
        }
        return null;
    }

    public function get_results( $query ) {
        return [];
    }
}

$GLOBALS['wpdb'] = new Roster_Callback_Wpdb();

require $calendar_root . '/includes/class-iarf-cal-database.php';
require $calendar_root . '/includes/rest-api/class-iarf-cal-rest-roster-controller.php';

$roster = ( new ReflectionClass( 'IARF_Cal_REST_Roster_Controller' ) )->newInstanceWithoutConstructor();

route_policy_agreement_run(
    'roster',
    static fn( array $entry ): bool => ( str_starts_with( (string) $entry['callback'], 'IARF_Cal_REST_Roster_Controller::' )
            || str_starts_with( (string) $entry['path'], '/iarf-cal/v1/rosters/' ) )
        && ! str_starts_with( (string) $entry['resource']['resolver'], 'request_roster_to_group:' ),
    [
        'IARF_Cal_REST_Roster_Controller::check_read_permission'            => static fn( object $request ) => $roster->check_read_permission( $request ),
        'IARF_Cal_REST_Roster_Controller::check_roster_manager_permission'  => static fn( object $request ) => $roster->check_roster_manager_permission( $request ),
        'IARF_Cal_REST_Roster_Controller::check_edit_item_permission'       => static fn( object $request ) => $roster->check_edit_item_permission( $request ),
        'IARF_Cal_REST_Roster_Controller::check_read_item_permission'       => static fn( object $request ) => $roster->check_read_item_permission( $request ),
        'IARF_Cal_REST_Roster_Controller::check_group_read_permission'      => static fn( object $request ) => $roster->check_group_read_permission( $request ),
        'IARF_Cal_REST_Roster_Controller::check_group_admin_permission'     => static fn( object $request ) => $roster->check_group_admin_permission( $request ),
        'IARF_Cal_REST_Roster_Controller::check_container_admin_permission' => static fn( object $request ) => $roster->check_container_admin_permission( $request ),
    ]
);
fwrite( STDOUT, "  not covered here: the roster create route reads its roster ID from the request body (resolver request_roster_to_group)\n" );
