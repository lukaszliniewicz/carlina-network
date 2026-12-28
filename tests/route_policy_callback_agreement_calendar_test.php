<?php

/**
 * The calendar route callbacks and the policy kernel agree, or the pair is listed.
 *
 *   php tests/route_policy_callback_agreement_calendar_test.php
 *
 * Family "calendar": the events routes (iarf-cal/v1/events*), the protected event media, and the member's personal
 * calendar and personal events. The real controllers and permission methods answer for the thirteen actors of the
 * actor matrix. Event 1001 is read through the real IARF_Cal_Database visibility rule, with a stand-in for the single
 * row lookup the database makes. The rules are in tests/fixtures/route_policy_callback_agreement_support.php; the list
 * is in tests/fixtures/route-policy-known-differences.json.
 */

declare(strict_types=1);

require __DIR__ . '/fixtures/route_policy_callback_agreement_support.php';

$calendar_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';
$plugin_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';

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

// The classes register hooks when they load. Nothing here runs a hook: the permission methods are called directly.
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

// The capabilities of the matrix world, as WordPress reports them: an administrator holds every editor capability.
function calendar_callback_has_capability( $user_id, $capability ) {
    $capabilities = [
        41 => [ 'edit_posts', 'edit_others_posts' ],
        42 => [ 'edit_posts', 'edit_others_posts', 'manage_options', 'bp_moderate' ],
    ];
    return in_array( $capability, $capabilities[ (int) $user_id ] ?? [], true );
}

function get_current_user_id() {
    return (int) $GLOBALS['route_policy_callback_user'];
}

function is_user_logged_in() {
    return (int) $GLOBALS['route_policy_callback_user'] > 0;
}

function current_user_can( $capability ) {
    return calendar_callback_has_capability( get_current_user_id(), $capability );
}

function user_can( $user_id, $capability ) {
    return calendar_callback_has_capability( $user_id, $capability );
}

// The account state of the matrix world: account 31 is pending, every other signed-in account is approved.
function iarf_user_is_approved( $user_id ) {
    return (int) $user_id > 0 && (int) $user_id !== 31;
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

/**
 * The database's one lookup for an event by ID, as the SQL reads it. The event 1001 is owned by actor 37, belongs to
 * the private group 1001 and is approved; the visibility rule in the database class decides everything else.
 */
class Calendar_Callback_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';

    public function prepare( $query, ...$args ) {
        $index = 0;
        return preg_replace_callback(
            '/%[sd]/',
            static function () use ( &$index, $args ) {
                return (string) (int) ( $args[ $index++ ] ?? 0 );
            },
            (string) $query
        );
    }

    public function get_row( $query ) {
        if ( preg_match( '/WHERE id = (\d+)/', (string) $query, $match ) && (int) $match[1] === 1001 ) {
            return (object) [
                'id'               => 1001,
                'event_type'       => 'single',
                'parent_id'        => 0,
                'status'           => 'approved',
                'created_by'       => 37,
                'working_group_id' => 1001,
                'allowed_users'    => '',
                'recurrence_id'    => '',
            ];
        }
        return null;
    }

    public function get_results( $query ) {
        return [];
    }
}

$GLOBALS['wpdb'] = new Calendar_Callback_Wpdb();

require $calendar_root . '/includes/class-iarf-cal-database.php';
require $calendar_root . '/includes/rest-api/class-iarf-cal-rest-events-controller.php';
require $calendar_root . '/includes/rest-api/class-iarf-cal-rest-subscriptions-controller.php';
require $calendar_root . '/includes/class-iarf-cal-protected-media.php';
require $plugin_root . '/inc/localization/class-event-translation-controller.php';
require $plugin_root . '/inc/api/class-personal-calendar-controller.php';

$events = ( new ReflectionClass( 'IARF_Cal_REST_Events_Controller' ) )->newInstanceWithoutConstructor();
$subscriptions = ( new ReflectionClass( 'IARF_Cal_REST_Subscriptions_Controller' ) )->newInstanceWithoutConstructor();
$translations = ( new ReflectionClass( 'IARF_Event_Translation_Controller' ) )->newInstanceWithoutConstructor();
$personal = ( new ReflectionClass( 'IARF_Personal_Calendar_Controller' ) )->newInstanceWithoutConstructor();

route_policy_agreement_run(
    'calendar',
    static fn( array $entry ): bool => str_starts_with( (string) $entry['path'], '/iarf-cal/v1/events' )
        || str_starts_with( (string) $entry['path'], '/iarf-calendar/v1/protected-media' )
        || str_starts_with( (string) $entry['path'], '/iarf/v1/members/me/calendar' )
        || str_starts_with( (string) $entry['path'], '/iarf/v1/calendar/feed' ),
    [
        'IARF_Cal_REST_Events_Controller::get_item_permissions_check' => static fn( object $request ) => $events->get_item_permissions_check( $request ),
        'IARF_Cal_REST_Events_Controller::managed_series_revision_permissions_check' => static fn( object $request ) => $events->managed_series_revision_permissions_check( $request ),
        'IARF_Cal_REST_Subscriptions_Controller::authenticated_permission_check' => static fn() => $subscriptions->authenticated_permission_check(),
        'IARF_Event_Translation_Controller::authorize_admin' => static fn() => $translations->authorize_admin(),
        'IARF_Personal_Calendar_Controller::can_use_calendar' => static fn() => $personal->can_use_calendar(),
    ]
);
