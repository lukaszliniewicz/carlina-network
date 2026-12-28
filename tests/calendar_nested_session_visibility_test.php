<?php

declare(strict_types=1);

/**
 * Nested Calendar session visibility at REST response preparation.
 *
 * Run with:
 *   php tests/calendar_nested_session_visibility_test.php
 *
 * The controller source can be overridden for the frozen pre-change baseline:
 *   IARF_CALENDAR_NESTED_VISIBILITY_CONTROLLER_SOURCE=/var/tmp/iarf-calendar-routes/baseline-controller.php php tests/calendar_nested_session_visibility_test.php
 */

$repository_root = dirname( __DIR__ );
$calendar_includes = $repository_root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
$controller_source = getenv( 'IARF_CALENDAR_NESTED_VISIBILITY_CONTROLLER_SOURCE' ) ?: $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', $repository_root . '/' );
}

if ( ! is_file( $controller_source ) ) {
    throw new RuntimeException( 'Calendar REST controller source is missing: ' . $controller_source );
}

$GLOBALS['calendar_nested_visibility_filters'] = array();
$GLOBALS['calendar_nested_visibility_actor'] = 0;
$GLOBALS['calendar_nested_visibility_approved_users'] = array();
$GLOBALS['calendar_nested_visibility_editors'] = array();
$GLOBALS['calendar_nested_visibility_group_members'] = array();
$GLOBALS['calendar_nested_visibility_group_admins'] = array();
$GLOBALS['calendar_nested_visibility_group_mods'] = array();

if ( ! class_exists( 'WP_REST_Controller' ) ) {
    class WP_REST_Controller {
    }
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
    class WP_REST_Response {
        private $data;
        public $status;
        public $links = array();

        public function __construct( $data = null, $status = 200 ) {
            $this->data = $data;
            $this->status = $status;
        }

        public function get_data() {
            return $this->data;
        }

        public function set_data( $data ) {
            $this->data = $data;
        }

        public function add_links( $links ) {
            $this->links = $links;
        }
    }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $message;
        private $data;

        public function __construct( $code = '', $message = '', $data = '' ) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code() {
            return $this->code;
        }

        public function get_error_message() {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ) {
        return $thing instanceof WP_Error;
    }
}

if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) {
        return $text;
    }
}

if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability ) {
        return user_can( get_current_user_id(), $capability );
    }
}

class Calendar_Nested_Visibility_Request {
    private $params;

    public function __construct( array $params = array() ) {
        $this->params = $params;
    }

    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }

    public function set_param( $key, $value ) {
        $this->params[ $key ] = $value;
    }
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    // Route registration is outside this focused response-preparation test.
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['calendar_nested_visibility_filters'][ $hook ][] = array(
        'callback' => $callback,
        'priority' => (int) $priority,
        'accepted_args' => (int) $accepted_args,
    );
}

function apply_filters( $hook, $value, ...$args ) {
    $filters = $GLOBALS['calendar_nested_visibility_filters'][ $hook ] ?? array();
    usort( $filters, static function ( $left, $right ) {
        return $left['priority'] <=> $right['priority'];
    } );

    foreach ( $filters as $filter ) {
        $accepted = array_slice( $args, 0, max( 0, $filter['accepted_args'] - 1 ) );
        $value = call_user_func_array( $filter['callback'], array_merge( array( $value ), $accepted ) );
    }

    return $value;
}

function absint( $value ) {
    return abs( (int) $value );
}

function get_current_user_id() {
    return (int) $GLOBALS['calendar_nested_visibility_actor'];
}

function user_can( $user_id, $capability ) {
    return in_array($capability, array('edit_posts', 'edit_others_posts'), true) && ! empty( $GLOBALS['calendar_nested_visibility_editors'][ (int) $user_id ] );
}

function iarf_user_is_approved( $user_id ) {
    return ! empty( $GLOBALS['calendar_nested_visibility_approved_users'][ (int) $user_id ] );
}

function groups_is_user_member( $user_id, $group_id ) {
    return in_array( (int) $user_id, $GLOBALS['calendar_nested_visibility_group_members'][ (int) $group_id ] ?? array(), true );
}

function groups_is_user_admin( $user_id, $group_id ) {
    return in_array( (int) $user_id, $GLOBALS['calendar_nested_visibility_group_admins'][ (int) $group_id ] ?? array(), true );
}

function groups_is_user_mod( $user_id, $group_id ) {
    return in_array( (int) $user_id, $GLOBALS['calendar_nested_visibility_group_mods'][ (int) $group_id ] ?? array(), true );
}

function rest_url( $path = '' ) {
    return 'https://calendar.test/wp-json/' . ltrim( (string) $path, '/' );
}

function wp_parse_slug_list( $input ) {
    if ( is_array( $input ) ) {
        return array_values( array_filter( array_map( 'trim', $input ), static function ( $value ) {
            return '' !== $value;
        } ) );
    }

    return array_values( array_filter( array_map( 'trim', explode( ',', (string) $input ) ), static function ( $value ) {
        return '' !== $value;
    } ) );
}

require_once $calendar_includes . '/class-iarf-cal-database.php';
require_once $controller_source;

class Calendar_Nested_Visibility_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function get_public_item_schema() {
        return array(
            'properties' => array(
                'all_day' => array( 'type' => 'boolean' ),
            ),
        );
    }
}

function calendar_nested_visibility_assert( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}

function calendar_nested_visibility_ids( $sessions ) {
    return array_map( static function ( $session ) {
        return (int) $session['id'];
    }, $sessions );
}

/** Apply the small subset of WordPress _fields projection exercised here. */
function calendar_nested_visibility_project_fields( $response, $request ) {
    $fields = wp_parse_slug_list( $request->get_param( '_fields' ) );
    if ( empty( $fields ) ) {
        return $response->get_data();
    }

    $data = $response->get_data();
    $top_level = array();
    $nested_sessions = array();
    foreach ( $fields as $field ) {
        if ( 0 === strpos( $field, 'sessions.' ) ) {
            $nested_sessions[] = substr( $field, strlen( 'sessions.' ) );
            $top_level[] = 'sessions';
        } elseif ( false === strpos( $field, '.' ) ) {
            $top_level[] = $field;
        }
    }

    $top_level = array_unique( $top_level );
    foreach ( array_keys( $data ) as $key ) {
        if ( ! in_array( $key, $top_level, true ) ) {
            unset( $data[ $key ] );
        }
    }

    if ( ! empty( $nested_sessions ) && isset( $data['sessions'] ) && is_array( $data['sessions'] ) ) {
        foreach ( $data['sessions'] as &$session ) {
            foreach ( array_keys( $session ) as $key ) {
                if ( ! in_array( 'sessions.' . $key, $fields, true ) ) {
                    unset( $session[ $key ] );
                }
            }
        }
        unset( $session );
    }

    return $data;
}

function calendar_nested_visibility_item() {
    return (object) array(
        'id' => 900,
        'title' => 'Approved parent remains visible',
        'status' => 'approved',
        'event_type' => 'parent',
        'created_by' => 80,
        'sessions' => array(
            (object) array( 'id' => 101, 'title' => 'Public approved child', 'status' => 'approved', 'created_by' => 80, 'working_group_id' => 0, 'allowed_users' => '' ),
            (object) array( 'id' => 102, 'title' => 'Pending creator child', 'status' => 'pending', 'created_by' => 41, 'working_group_id' => 0, 'allowed_users' => '' ),
            (object) array( 'id' => 103, 'title' => 'Allowed user child', 'status' => 'approved', 'created_by' => 80, 'working_group_id' => 0, 'allowed_users' => '31' ),
            (object) array( 'id' => 104, 'title' => 'Member group child', 'status' => 'approved', 'created_by' => 80, 'working_group_id' => 7, 'allowed_users' => '' ),
            (object) array( 'id' => 105, 'title' => 'Trashed child', 'status' => 'trash', 'created_by' => 80, 'working_group_id' => 0, 'allowed_users' => '' ),
            (object) array( 'id' => 106, 'title' => 'Other user only child', 'status' => 'approved', 'created_by' => 80, 'working_group_id' => 0, 'allowed_users' => '77' ),
            (object) array( 'id' => 107, 'title' => 'Private group child', 'status' => 'approved', 'created_by' => 80, 'working_group_id' => 8, 'allowed_users' => '' ),
            (object) array( 'id' => 108, 'title' => 'Pending manager child', 'status' => 'pending', 'created_by' => 80, 'working_group_id' => 7, 'allowed_users' => '' ),
        ),
    );
}

function calendar_nested_visibility_prepare( $controller, $user_id, $fields = null, $context = null ) {
    $GLOBALS['calendar_nested_visibility_actor'] = (int) $user_id;
    $item = calendar_nested_visibility_item();
    $before = serialize( $item->sessions );
    $params = array();
    if ( null !== $fields ) {
        $params['_fields'] = $fields;
    }
    if ( null !== $context ) {
        $params['context'] = $context;
    }
    $request = new Calendar_Nested_Visibility_Request( $params );
    $response = $controller->prepare_item_for_response( $item, $request );
    calendar_nested_visibility_assert( $response instanceof WP_REST_Response, 'REST prepare did not return WP_REST_Response' );
    calendar_nested_visibility_assert( $before === serialize( $item->sessions ), 'response preparation mutated the original item session rows' );

    return array( $response, $request );
}

$GLOBALS['calendar_nested_visibility_approved_users'] = array_fill_keys( array( 31, 41, 52, 99 ), true );
$GLOBALS['calendar_nested_visibility_editors'] = array( 99 => true );
$GLOBALS['calendar_nested_visibility_group_members'] = array( 7 => array( 31 ) );
$GLOBALS['calendar_nested_visibility_group_admins'] = array( 7 => array( 52 ) );

$controller = new Calendar_Nested_Visibility_Test_Controller();
$assertions = 0;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 0 );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( 900 === (int) $data['id'] && 'Approved parent remains visible' === $data['title'], 'parent event response changed while filtering nested sessions' );
calendar_nested_visibility_assert( 'Public approved child' === $data['sessions'][0]['title'], 'visible public session controls did not survive full response preparation' );
calendar_nested_visibility_assert( array( 101 ) === calendar_nested_visibility_ids( $data['sessions'] ), 'guest received a non-public nested session under an approved parent' );
calendar_nested_visibility_assert(
    false === strpos( serialize( $data ), 'Pending creator child' )
        && false === strpos( serialize( $data ), 'Allowed user child' )
        && false === strpos( serialize( $data ), 'Member group child' )
        && false === strpos( serialize( $data ), 'Trashed child' )
        && false === strpos( serialize( $data ), 'Other user only child' )
        && false === strpos( serialize( $data ), 'Private group child' )
        && false === strpos( serialize( $data ), 'Pending manager child' ),
    'guest response contained a hidden child title'
);
$assertions += 4;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 42 );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( array( 101 ) === calendar_nested_visibility_ids( $data['sessions'] ), 'non-approved account received a restricted child session' );
$assertions++;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 31 );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( array( 101, 103, 104 ) === calendar_nested_visibility_ids( $data['sessions'] ), 'approved member did not receive exactly public, allowed-user, and member-group sessions' );
$assertions++;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 99 );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( array( 101, 102, 103, 104, 106, 107, 108 ) === calendar_nested_visibility_ids( $data['sessions'] ), 'editor did not receive viewable non-trash child sessions or received a trashed child' );
$assertions++;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 41 );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( ! in_array( 102, calendar_nested_visibility_ids( $data['sessions'] ), true ), 'creator received a pending child in the default view context' );
$assertions++;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 41, null, 'edit' );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( in_array( 102, calendar_nested_visibility_ids( $data['sessions'] ), true ), 'creator edit context did not expose their pending child' );
$assertions++;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 52, null, 'edit' );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( in_array( 108, calendar_nested_visibility_ids( $data['sessions'] ), true ), 'group manager edit context did not expose the pending group child' );
$assertions++;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 0, 'title' );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( false !== strpos( (string) $request->get_param( '_fields' ), 'sessions' ), 'top-level _fields did not retain the sessions field through the registered rest_prepare filter' );
calendar_nested_visibility_assert( array( array( 'title' => 'Public approved child' ) ) === $data['sessions'], 'top-level _fields leaked or lost session titles' );
$assertions++;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 0, 'sessions.id,sessions.title' );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( array( array( 'id' => 101, 'title' => 'Public approved child' ) ) === $data['sessions'], 'nested sessions.id/title projection leaked or lost child data' );
$assertions++;

list( $response, $request ) = calendar_nested_visibility_prepare( $controller, 0, 'sessions' );
$data = calendar_nested_visibility_project_fields( $response, $request );
calendar_nested_visibility_assert( array( 101 ) === calendar_nested_visibility_ids( $data['sessions'] ), 'sessions-only _fields response reintroduced a hidden child' );
$assertions++;

echo 'Calendar nested session visibility test passed (' . $assertions . " assertions).\n";
