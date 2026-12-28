<?php

/**
 * The meeting route callbacks and the policy kernel agree, or the pair is listed.
 *
 *   php tests/route_policy_callback_agreement_meetings_test.php
 *
 * Family "meetings": group meetings, group meeting types and drafts, the admin Zoom meeting creation, and the
 * member's personal meetings. The real controllers answer for the thirteen actors of the actor matrix. Meeting 1001
 * belongs to group 1001, and the personal meeting 1001 is owned by actor 37, who invites actor 38. The database
 * reads are the same rows the matrix world uses. The rules are in
 * tests/fixtures/route_policy_callback_agreement_support.php; the list is in
 * tests/fixtures/route-policy-known-differences.json.
 */

declare(strict_types=1);

require __DIR__ . '/fixtures/route_policy_callback_agreement_support.php';

$plugin_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';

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

function is_super_admin( $user_id = 0 ) {
    $user_id = $user_id ?: get_current_user_id();
    return (int) $user_id === 42;
}

function current_user_can( $capability ) {
    return user_can( get_current_user_id(), $capability );
}

function user_can( $user_id, $capability ) {
    $capabilities = [
        41 => [ 'edit_posts' ],
        42 => [ 'edit_posts', 'manage_options', 'bp_moderate', 'edit_others_posts' ],
    ];
    return in_array( $capability, $capabilities[ (int) $user_id ] ?? [], true );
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

// Meetings are switched on for the two groups of the matrix world.
function groups_get_groupmeta( $group_id, $key = '', $single = true ) {
    return $key === 'iarf_meetings_enabled' && isset( route_policy_actor_matrix_groups()[ (int) $group_id ] ) ? '1' : '';
}

/**
 * The reads the meeting and participant services make. Meeting 1001 is in group 1001; personal meeting 1001 is owned by
 * actor 37; actor 38 is invited to both. Any other id is missing.
 */
class Meetings_Callback_Wpdb {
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

    public function get_row( $query ) {
        $query = (string) $query;
        if ( str_contains( $query, 'iarf_group_meetings' ) && preg_match( '/m\.id = (\d+) AND m\.group_id = (\d+)/', $query, $match ) ) {
            if ( (int) $match[1] === 1001 && (int) $match[2] === 1001 ) {
                return (object) [ 'id' => 1001, 'group_id' => 1001, 'type_id' => 0, 'status' => 'scheduled' ];
            }
            return null;
        }
        if ( preg_match( '/WHERE id=(\d+)/', $query, $match ) && str_contains( $query, 'personal' ) && (int) $match[1] === 1001 ) {
            return (object) [ 'id' => 1001, 'owner_user_id' => 37, 'status' => 'scheduled' ];
        }
        return null;
    }

    public function get_var( $query ) {
        $query = (string) $query;
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'/", $query, $table ) ) {
            return $table[1];
        }
        if ( ! preg_match( '/meeting_id\s*=\s*(\d+)/', $query, $meeting ) || ! preg_match( '/user_id\s*=\s*(\d+)/', $query, $user ) ) {
            return null;
        }
        $invited = [ 38 ];
        return (int) $meeting[1] === 1001 && in_array( (int) $user[1], $invited, true ) ? '1' : null;
    }

    // The personal meeting tables and the columns the migration checks for, as the database reports them.
    public function get_col( $query ) {
        $columns = [
            'wp_iarf_personal_meetings' => [ 'id', 'owner_user_id', 'title', 'start_at', 'timezone', 'duration_minutes', 'status', 'zoom_effect_key', 'created_at', 'updated_at' ],
            'wp_iarf_personal_meeting_participants' => [ 'id', 'meeting_id', 'user_id', 'role', 'status', 'invited_by', 'created_at', 'updated_at' ],
            'wp_iarf_personal_meeting_artifacts' => [ 'id', 'meeting_id', 'kind', 'title', 'provider', 'url', 'created_at', 'updated_at' ],
            'wp_iarf_personal_meeting_zoom_cleanup' => [ 'id', 'zoom_meeting_id', 'zoom_effect_key', 'state', 'reason', 'attempts', 'claim_token', 'last_error_code', 'next_attempt_at', 'created_at', 'updated_at' ],
        ];
        preg_match( '/^SHOW COLUMNS FROM `([^`]+)`/', (string) $query, $table );
        return $columns[ $table[1] ?? '' ] ?? [];
    }

    // The unique keys the migration checks for, as SHOW INDEX reports them.
    public function get_results( $query, $output = null ) {
        $keys = [
            'wp_iarf_personal_meeting_participants' => [
                [ 'Key_name' => 'meeting_user', 'Seq_in_index' => 1, 'Column_name' => 'meeting_id' ],
                [ 'Key_name' => 'meeting_user', 'Seq_in_index' => 2, 'Column_name' => 'user_id' ],
            ],
            'wp_iarf_personal_meetings' => [ [ 'Key_name' => 'zoom_effect', 'Seq_in_index' => 1, 'Column_name' => 'zoom_effect_key' ] ],
            'wp_iarf_personal_meeting_zoom_cleanup' => [ [ 'Key_name' => 'zoom_effect', 'Seq_in_index' => 1, 'Column_name' => 'zoom_effect_key' ] ],
        ];
        preg_match( '/^SHOW INDEX FROM `([^`]+)`/', (string) $query, $table );
        return array_map( static fn( array $row ): array => $row + [ 'Non_unique' => 0 ], $keys[ $table[1] ?? '' ] ?? [] );
    }
}

if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}

$GLOBALS['wpdb'] = new Meetings_Callback_Wpdb();

$group_meetings = $plugin_root . '/inc';
require_once $group_meetings . '/meetings-core.php';
require_once $group_meetings . '/class-schema-version.php';
require_once $group_meetings . '/personal-meetings-core.php';
require_once $group_meetings . '/services/class-meeting-read-store.php';
require_once $group_meetings . '/services/class-meetings-service.php';
require_once $group_meetings . '/services/class-meeting-draft-service.php';
require_once $group_meetings . '/services/class-meeting-draft-publication-service.php';
require_once $group_meetings . '/services/class-personal-meetings-service.php';
require_once $group_meetings . '/api/class-meetings-controller.php';
require_once $group_meetings . '/api/class-meeting-drafts-controller.php';
require_once $group_meetings . '/api/class-personal-meetings-controller.php';
require_once $group_meetings . '/api/class-admin-zoom-controller.php';

$meetings = new IARF_Meetings_Controller( new IARF_Meetings_Service() );
$drafts = ( new ReflectionClass( 'IARF_Meeting_Drafts_Controller' ) )->newInstanceWithoutConstructor();
$personal = new IARF_Personal_Meetings_Controller( new IARF_Personal_Meetings_Service() );
$zoom = ( new ReflectionClass( 'IARF_Admin_Zoom_Controller' ) )->newInstanceWithoutConstructor();

$in_family = static fn( array $entry ): bool => ( str_starts_with( (string) $entry['callback'], 'IARF_Meetings_Controller::' )
        || str_starts_with( (string) $entry['callback'], 'IARF_Meeting_Drafts_Controller::' )
        || str_starts_with( (string) $entry['callback'], 'IARF_Personal_Meetings_Controller::' )
        || str_starts_with( (string) $entry['callback'], 'IARF_Admin_Zoom_Controller::' ) )
    && ! str_starts_with( (string) $entry['resource']['resolver'], 'request_activity:' );

// The republish route's kernel answer depends on primary_item_id in the request body, which the URL-only matrix does not send.
$body_decided = 0;
foreach ( route_policy_agreement_inventory()->entries() as $entry ) {
    if ( str_starts_with( (string) $entry['resource']['resolver'], 'request_activity:' ) && str_starts_with( (string) $entry['callback'], 'IARF_Meetings_Controller::' ) ) {
        $body_decided += count( $entry['methods'] );
    }
}

route_policy_agreement_run(
    'meetings',
    $in_family,
    [
        'IARF_Meetings_Controller::can_manage'            => static fn( object $request ) => $meetings->can_manage( $request ),
        'IARF_Meetings_Controller::can_view'              => static fn( object $request ) => $meetings->can_view( $request ),
        'IARF_Meetings_Controller::can_view_participants' => static fn( object $request ) => $meetings->can_view_participants( $request ),
        'IARF_Meetings_Controller::can_view_ics'          => static fn( object $request ) => $meetings->can_view_ics( $request ),
        'IARF_Meeting_Drafts_Controller::can_manage'      => static fn( object $request ) => $drafts->can_manage( $request ),
        'IARF_Personal_Meetings_Controller::can_list'     => static fn() => $personal->can_list(),
        'IARF_Personal_Meetings_Controller::can_create'   => static fn() => $personal->can_create(),
        'IARF_Personal_Meetings_Controller::can_view'     => static fn( object $request ) => $personal->can_view( $request ),
        'IARF_Personal_Meetings_Controller::can_manage'   => static fn( object $request ) => $personal->can_manage( $request ),
        'IARF_Admin_Zoom_Controller::can_manage'          => static fn( object $request ) => $zoom->can_manage( $request ),
    ]
);
fwrite( STDOUT, "  not covered here: {$body_decided} route method(s) decided by the request body (primary_item_id)\n" );
