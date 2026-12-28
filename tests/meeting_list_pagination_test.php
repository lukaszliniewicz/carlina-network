<?php

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}
/**
 * Isolated behavioral fixture for the real meetings service and controller.
 * Run with: php tests/meeting_list_pagination_test.php
 */

if ( PHP_SAPI !== 'cli' ) {
    exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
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

class WP_REST_Response {
    public $data;
    public $status;
    private $headers = [];

    public function __construct( $data = null, $status = 200 ) {
        $this->data = $data;
        $this->status = $status;
    }

    public function header( $name, $value, $replace = true ) {
        $key = strtolower( (string) $name );
        if ( ! $replace && isset( $this->headers[ $key ] ) ) {
            $this->headers[ $key ] .= ', ' . (string) $value;
            return;
        }
        $this->headers[ $key ] = (string) $value;
    }

    public function get_data() {
        return $this->data;
    }

    public function get_headers() {
        return $this->headers;
    }
}

class WP_REST_Request implements ArrayAccess {
    private $params;

    public function __construct( array $params = [] ) {
        $this->params = $params;
    }

    public function get_params() {
        return $this->params;
    }

    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }

    public function offsetExists( $offset ): bool {
        return isset( $this->params[ $offset ] );
    }

    public function offsetGet( $offset ): mixed {
        return $this->params[ $offset ] ?? null;
    }

    public function offsetSet( $offset, $value ): void {
        $this->params[ $offset ] = $value;
    }

    public function offsetUnset( $offset ): void {
        unset( $this->params[ $offset ] );
    }
}

class Fake_Meeting_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $queries = [];
    public $prepare_calls = [];
    public $artifact_selects = 0;
    public $result_counts = [];
    public $rows = [];
    public $fail_main_select = false;
    public $force_main_result = false;
    public $forced_main_result = null;
    public $forced_main_error = '';

    public function __construct( array $rows = [] ) {
        $this->rows = $rows;
    }

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $this->prepare_calls[] = [ 'query' => $query, 'args' => $args ];
        $position = 0;
        return preg_replace_callback( '/(?<!%)%([dfs])/', function( $matches ) use ( $args, &$position ) {
            $value = $args[ $position ] ?? null;
            $position++;
            if ( $matches[1] === 'd' ) {
                return (string) (int) $value;
            }
            if ( $matches[1] === 'f' ) {
                return (string) (float) $value;
            }
            return "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, $query );
    }

    public function get_results( $query ) {
        $query = (string) $query;
        $this->queries[] = $query;
        $this->last_error = '';

        if ( strpos( $query, 'FROM wp_iarf_group_meetings m' ) === false ) {
            if ( strpos( $query, 'wp_iarf_group_meeting_artifacts' ) !== false ) {
                $this->artifact_selects++;
            }
            return [];
        }

        if ( $this->fail_main_select ) {
            $this->last_error = 'fixture database read failure';
            return null;
        }
        if ( $this->force_main_result ) {
            $this->last_error = $this->forced_main_error;
            return $this->forced_main_result;
        }

        $rows = $this->rows;
        if ( preg_match( '/m\.group_id\s*=\s*(\d+)/', $query, $matches ) ) {
            $group_id = (int) $matches[1];
            $rows = array_values( array_filter( $rows, function( $row ) use ( $group_id ) {
                return (int) $row->group_id === $group_id;
            } ) );
        }
        if ( preg_match( '/m\.type_id\s*=\s*(\d+)/', $query, $matches ) ) {
            $type_id = (int) $matches[1];
            $rows = array_values( array_filter( $rows, function( $row ) use ( $type_id ) {
                return (int) $row->type_id === $type_id;
            } ) );
        }

        $now = gmdate( 'Y-m-d H:i:s' );
        $ends_at = function( $row ) {
            return gmdate( 'Y-m-d H:i:s', strtotime( $row->start_at . ' UTC' ) + 60 * ( max( 1, (int) ( $row->duration_minutes ?? 60 ) ) + IARF_Meeting_Read_Store::OVERRUN_MINUTES ) );
        };
        if ( strpos( $query, 'm.start_at IS NULL OR TIMESTAMPADD(' ) !== false ) {
            $rows = array_values( array_filter( $rows, function( $row ) use ( $now, $ends_at ) {
                return empty( $row->start_at ) || $ends_at( $row ) > $now;
            } ) );
        } elseif ( strpos( $query, 'm.start_at IS NOT NULL AND TIMESTAMPADD(' ) !== false ) {
            $rows = array_values( array_filter( $rows, function( $row ) use ( $now, $ends_at ) {
                return ! empty( $row->start_at ) && $ends_at( $row ) <= $now;
            } ) );
        }

        $past_order = strpos( $query, 'ORDER BY m.start_at DESC' ) !== false;
        usort( $rows, function( $left, $right ) use ( $past_order ) {
            $left_start = (string) ( $left->start_at ?? '' );
            $right_start = (string) ( $right->start_at ?? '' );
            if ( $left_start === '' && $right_start !== '' ) return -1;
            if ( $right_start === '' && $left_start !== '' ) return 1;
            if ( $left_start !== $right_start ) {
                $compare = strcmp( $left_start, $right_start );
                return $past_order ? -$compare : $compare;
            }
            return (int) $right->id <=> (int) $left->id;
        } );

        if ( preg_match( '/\bLIMIT\s+(\d+)\s+OFFSET\s+(\d+)/i', $query, $matches ) ) {
            $rows = array_slice( $rows, (int) $matches[2], (int) $matches[1] );
        }
        $this->result_counts[] = count( $rows );
        return $rows;
    }
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function absint( $value ) {
    return abs( (int) $value );
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function groups_get_groupmeta( $group_id, $key, $single = true ) {
    return $GLOBALS['meeting_fixture']['enabled'] ?? '1';
}

function iarf_meetings_user_can_manage_group( $user_id, $group_id ) {
    $GLOBALS['meeting_fixture']['format_permission_calls'] = ( $GLOBALS['meeting_fixture']['format_permission_calls'] ?? 0 ) + 1;
    return false;
}

function iarf_meetings_user_can_view_group( $user_id, $group_id ) {
    return $GLOBALS['meeting_fixture']['can_view'] ?? true;
}

function wp_remote_get( ...$args ) {
    $GLOBALS['meeting_fixture']['provider_calls'][] = 'wp_remote_get';
    return new WP_Error( 'unexpected_provider_call', 'Provider access is outside this fixture.' );
}

function wp_remote_post( ...$args ) {
    $GLOBALS['meeting_fixture']['provider_calls'][] = 'wp_remote_post';
    return new WP_Error( 'unexpected_provider_call', 'Provider access is outside this fixture.' );
}

function wp_remote_request( ...$args ) {
    $GLOBALS['meeting_fixture']['provider_calls'][] = 'wp_remote_request';
    return new WP_Error( 'unexpected_provider_call', 'Provider access is outside this fixture.' );
}

function get_current_user_id() {
    return 77;
}

function register_rest_route( $namespace, $route, $args ) {
    $GLOBALS['meeting_fixture']['routes'][ $namespace . $route ] = $args;
}

function rest_ensure_response( $value ) {
    if ( is_wp_error( $value ) || $value instanceof WP_REST_Response ) {
        return $value;
    }
    return new WP_REST_Response( $value );
}

function wp_kses_post( $value ) { return (string) $value; }
/** Stand-in for WordPress's paragraph function: blank lines split paragraphs, and text that is already a paragraph is left as it is. */
function wpautop( string $text ): string {
    if ( str_starts_with( trim( $text ), '<p' ) ) return $text;
    $paragraphs = preg_split( "/\n\s*\n/", trim( $text ) ) ?: [];
    return implode( "\n", array_map( static fn( string $paragraph ): string => '<p>' . $paragraph . '</p>', $paragraphs ) );
}
function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
    return json_encode( $value, $flags | JSON_UNESCAPED_SLASHES, $depth );
}

function meeting_fixture_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['meeting_fixture_checks'] = ( $GLOBALS['meeting_fixture_checks'] ?? 0 ) + 1;
}

function meeting_fixture_rows( $count = 100 ) {
    $rows = [];
    for ( $index = 0; $index < $count; $index++ ) {
        $id = 1000 + $index;
        $start_at = ( $index % 10 === 0 ) ? null : '2099-01-01 12:00:00';
        $rows[] = (object) [
            'id' => $id,
            'group_id' => 42,
            'type_id' => 7 + ( $index % 2 ),
            'type_name' => 'Type ' . ( 7 + ( $index % 2 ) ),
            'type_slug' => 'type-' . ( 7 + ( $index % 2 ) ),
            'type_color' => '#336699',
            'title' => 'Meeting ' . $id,
            'description' => 'Description ' . $id,
            'announcement' => 'Announcement ' . $id,
            'status' => null === $start_at ? 'polling' : 'scheduled',
            'start_at' => $start_at,
            'timezone' => 'UTC',
            'duration_minutes' => 60,
            'scheduling_poll_id' => 0,
            'scheduled_poll_option' => '',
            'zoom_meeting_id' => '',
            'zoom_join_url' => '',
            'zoom_passcode' => '',
            'zoom_created' => 0,
            'storage_provider' => 'local',
            'gdrive_parent_id' => '',
            'gdrive_folder_id' => '',
            'gdrive_folder_name' => '',
            'activity_id' => 0,
            'calendar_event_id' => 0,
            'calendar_category_id' => 0,
            'export_to_calendar' => 0,
            'calendar_audience' => 'network_members',
            'share_zoom_with_calendar' => 0,
            'notify_all' => 0,
            'publish_activity' => 1,
            'created_by' => 77,
            'created_at' => '2026-10-01 12:00:00',
            'updated_at' => '2026-10-02 12:00:00',
        ];
    }
    return $rows;
}

function meeting_fixture_reset( array $rows ) {
    $GLOBALS['meeting_fixture'] = [
        'enabled' => '1',
        'can_view' => true,
        'format_permission_calls' => 0,
        'routes' => [],
        'provider_calls' => [],
    ];
    $GLOBALS['wpdb'] = new Fake_Meeting_Wpdb( $rows );
}

function meeting_fixture_ids( $items ) {
    return array_values( array_map( function( $item ) {
        return (int) $item['id'];
    }, (array) $items ) );
}

function meeting_fixture_all_have_group_notification_audience( $items ) {
    foreach ( (array) $items as $item ) {
        if ( ! is_array( $item ) || ( $item['notification_audience'] ?? null ) !== 'group' ) return false;
    }
    return true;
}

function meeting_fixture_error_status( $error ) {
    $data = is_wp_error( $error ) ? $error->get_error_data() : null;
    return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
}

function meeting_fixture_prepare_call( $wpdb, $query_fragment ) {
    foreach ( $wpdb->prepare_calls as $call ) {
        if ( strpos( $call['query'], $query_fragment ) !== false ) return $call;
    }
    return null;
}

function meeting_fixture_expected_ids_113() {
    $ids = [];
    for ( $index = 112; $index >= 0; $index-- ) {
        if ( $index % 10 === 0 ) $ids[] = 1000 + $index;
    }
    for ( $index = 112; $index >= 0; $index-- ) {
        if ( $index % 10 !== 0 ) $ids[] = 1000 + $index;
    }
    return $ids;
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php';

$service = new IARF_Meetings_Service();

$GLOBALS['meeting_fixture_checks'] = 0;
$controller = new IARF_Meetings_Controller( $service );

// Default pagination is bounded and preserves the old formatter projection.
meeting_fixture_reset( meeting_fixture_rows( 100 ) );
$default_page = $service->list_meetings_page( 42 );
meeting_fixture_assert( is_array( $default_page ), 'default page returns metadata' );
meeting_fixture_assert( array_keys( $default_page ) === [ 'items', 'has_more', 'page', 'per_page' ], 'metadata keys are stable' );
meeting_fixture_assert( count( $default_page['items'] ) === 25 && $default_page['has_more'] === true, 'default page is 25 rows with lookahead' );
meeting_fixture_assert( $default_page['page'] === 1 && $default_page['per_page'] === 25, 'default page metadata is normalized' );
meeting_fixture_assert( $GLOBALS['wpdb']->result_counts === [ 26 ], 'default query fetches 25 rows plus one lookahead row' );
meeting_fixture_assert( count( $GLOBALS['wpdb']->queries ) === 1 && strpos( $GLOBALS['wpdb']->queries[0], 'LIMIT 26 OFFSET 0' ) !== false, 'default page uses one bounded select' );
meeting_fixture_assert( $GLOBALS['meeting_fixture']['format_permission_calls'] === 25, 'lookahead row is not formatted' );
$baseline_projection_hash = '64d89ff2c55a5ded20537d496ffe700f032ad42c1a8fdb67a63a36c2b89aedbe';
$legacy_default_projection = array_map( static function( $item ) {
    unset( $item['notification_audience'], $item['reminders'], $item['ends_at'], $item['phase'], $item['description_html'] );
    return $item;
}, $default_page['items'] );
meeting_fixture_assert(
    meeting_fixture_all_have_group_notification_audience( $default_page['items'] ),
    'every default-page item projects the group notification audience'
);
meeting_fixture_assert(
    hash( 'sha256', wp_json_encode( $legacy_default_projection ) ) === $baseline_projection_hash,
    'first 25 formatted items match the frozen baseline after removing only the additive audience, reminder, end, phase and paragraph fields'
);
$default_metrics = [
    'fixture_rows' => 100,
    'sql_call_count' => count( $GLOBALS['wpdb']->queries ),
    'rows_fetched' => $GLOBALS['wpdb']->result_counts[0],
    'formatted_permission_calls' => $GLOBALS['meeting_fixture']['format_permission_calls'],
    'json_bytes' => strlen( wp_json_encode( $default_page['items'] ) ),
    'returned_ids' => meeting_fixture_ids( $default_page['items'] ),
];
meeting_fixture_assert( $GLOBALS['wpdb']->artifact_selects === 0, 'default list does not query meeting artifacts' );
meeting_fixture_assert( $GLOBALS['meeting_fixture']['provider_calls'] === [], 'default list makes no provider calls' );

// The legacy facade remains a plain item array and is bounded by default.
meeting_fixture_reset( meeting_fixture_rows( 100 ) );
$facade_items = $service->list_meetings( 42 );
meeting_fixture_assert( is_array( $facade_items ) && count( $facade_items ) === 25, 'service facade returns a bounded item array' );
meeting_fixture_assert( ! array_key_exists( 'items', $facade_items ), 'service facade does not expose page metadata' );
meeting_fixture_assert( meeting_fixture_ids( $facade_items ) === meeting_fixture_ids( $default_page['items'] ), 'service facade preserves the page projection' );

// Low, high, and page inputs are normalized in the service boundary.
meeting_fixture_reset( meeting_fixture_rows( 10 ) );
$minimum_page = $service->list_meetings_page( 42, [ 'per_page' => 0, 'page' => 0 ] );
meeting_fixture_assert( $minimum_page['per_page'] === 1 && $minimum_page['page'] === 1, 'per_page and page clamp to their minimums' );
meeting_fixture_assert( strpos( $GLOBALS['wpdb']->queries[0], 'LIMIT 2 OFFSET 0' ) !== false, 'minimum page requests one row plus lookahead' );

// Explicit 5-row pages progress through a distinct 113-row fixture exactly once.
meeting_fixture_reset( meeting_fixture_rows( 113 ) );
$progression_ids = [];
$progression_pages = 0;
do {
    $progression_pages++;
    $page_result = $service->list_meetings_page( 42, [ 'per_page' => 5, 'page' => $progression_pages ] );
    meeting_fixture_assert( ! is_wp_error( $page_result ), '5-row progression page succeeds' );
    meeting_fixture_assert( $page_result['page'] === $progression_pages && $page_result['per_page'] === 5, '5-row progression metadata is accurate' );
    $progression_ids = array_merge( $progression_ids, meeting_fixture_ids( $page_result['items'] ) );
} while ( $page_result['has_more'] );
meeting_fixture_assert( $progression_pages === 23 && count( $progression_ids ) === 113, '5-row pages traverse all 113 rows' );
meeting_fixture_assert( $progression_ids === meeting_fixture_expected_ids_113(), '5-row pages preserve stable ordering without gaps or duplicates' );
meeting_fixture_assert( count( $GLOBALS['wpdb']->queries ) === 23, 'each 5-row page issues one select' );
meeting_fixture_assert( $GLOBALS['meeting_fixture']['format_permission_calls'] === 113, 'only delivered rows are formatted across all pages' );

// Maximum-size pages fetch one lookahead row and bind the exact page-two offset.
meeting_fixture_reset( meeting_fixture_rows( 113 ) );
$page_100 = $service->list_meetings_page( 42, [ 'per_page' => 500, 'page' => 1 ] );
meeting_fixture_assert( $page_100['per_page'] === 100 && count( $page_100['items'] ) === 100 && $page_100['has_more'] === true, 'maximum page size clamps to 100 and reports lookahead' );
meeting_fixture_assert( meeting_fixture_all_have_group_notification_audience( $page_100['items'] ), 'every maximum-page item projects the group notification audience' );
meeting_fixture_assert( $GLOBALS['wpdb']->result_counts === [ 101 ], 'maximum page reads 101 rows to detect another page' );
meeting_fixture_assert( strpos( $GLOBALS['wpdb']->queries[0], 'LIMIT 101 OFFSET 0' ) !== false, 'maximum page limit includes one lookahead row' );
meeting_fixture_assert( $GLOBALS['meeting_fixture']['format_permission_calls'] === 100, 'maximum page does not format its lookahead row' );
$final_100_metrics = [
    'fixture_rows' => 113,
    'sql_call_count' => count( $GLOBALS['wpdb']->queries ),
    'rows_fetched' => $GLOBALS['wpdb']->result_counts[0],
    'returned_count' => count( $page_100['items'] ),
    'formatted_permission_calls' => $GLOBALS['meeting_fixture']['format_permission_calls'],
    'json_bytes' => strlen( wp_json_encode( $page_100['items'] ) ),
    'has_more' => $page_100['has_more'],
    'first_id' => $page_100['items'][0]['id'],
    'last_id' => $page_100['items'][99]['id'],
];

meeting_fixture_reset( meeting_fixture_rows( 113 ) );
$page_100_second = $service->list_meetings_page( 42, [ 'per_page' => 500, 'page' => 2 ] );
$limit_call = meeting_fixture_prepare_call( $GLOBALS['wpdb'], 'LIMIT %d OFFSET %d' );
meeting_fixture_assert( $page_100_second['per_page'] === 100 && $page_100_second['page'] === 2, 'page-two metadata retains normalized values' );
meeting_fixture_assert( is_array( $limit_call ) && $limit_call['args'] === [ 101, 100 ], 'page two binds LIMIT 101 and OFFSET 100' );
meeting_fixture_assert( strpos( $GLOBALS['wpdb']->queries[0], 'LIMIT 101 OFFSET 100' ) !== false, 'page-two SQL offset is 100 rather than 101' );
meeting_fixture_assert( count( $page_100_second['items'] ) === 13 && $page_100_second['has_more'] === false, 'last maximum page returns remaining rows without a false extra page' );
meeting_fixture_assert( meeting_fixture_ids( $page_100_second['items'] ) === array_slice( meeting_fixture_expected_ids_113(), 100 ), 'page-two rows continue after the first 100' );

// Controller returns the plain array body and pagination headers.
meeting_fixture_reset( meeting_fixture_rows( 10 ) );
$exact_multiple_response = $controller->list_meetings( new WP_REST_Request( [ 'id' => 42, 'per_page' => 5, 'page' => 2 ] ) );
meeting_fixture_assert( $exact_multiple_response instanceof WP_REST_Response, 'controller returns a REST response' );
meeting_fixture_assert( is_array( $exact_multiple_response->get_data() ) && count( $exact_multiple_response->get_data() ) === 5, 'controller body is the plain item array' );
$exact_headers = $exact_multiple_response->get_headers();
meeting_fixture_assert( $exact_headers['x-iarf-has-more'] === 'false', 'exact-multiple final page advertises no next page' );
meeting_fixture_assert( $exact_headers['x-iarf-page'] === '2' && $exact_headers['x-iarf-per-page'] === '5', 'controller returns page metadata headers' );

// Empty results are healthy reads; database failures and malformed returns are not.
meeting_fixture_reset( [] );
$empty_page = $service->list_meetings_page( 42 );
meeting_fixture_assert( is_array( $empty_page ) && $empty_page['items'] === [] && $empty_page['has_more'] === false, 'healthy empty query returns an empty page' );

meeting_fixture_reset( meeting_fixture_rows( 100 ) );
$GLOBALS['wpdb']->fail_main_select = true;
$failed_page = $service->list_meetings_page( 42 );
meeting_fixture_assert( is_wp_error( $failed_page ) && $failed_page->get_error_code() === 'meeting_list_read_failed', 'failed select returns the stable read error' );
meeting_fixture_assert( meeting_fixture_error_status( $failed_page ) === 503, 'failed select reports HTTP 503' );
meeting_fixture_assert( $GLOBALS['meeting_fixture']['format_permission_calls'] === 0, 'failed select formats no rows' );

meeting_fixture_reset( meeting_fixture_rows( 100 ) );
$GLOBALS['wpdb']->fail_main_select = true;
$facade_error = $service->list_meetings( 42 );
meeting_fixture_assert( is_wp_error( $facade_error ) && $facade_error->get_error_code() === 'meeting_list_read_failed', 'service facade propagates read errors' );

foreach ( [ false, null ] as $malformed_result ) {
    meeting_fixture_reset( meeting_fixture_rows( 10 ) );
    $GLOBALS['wpdb']->force_main_result = true;
    $GLOBALS['wpdb']->forced_main_result = $malformed_result;
    $malformed_page = $service->list_meetings_page( 42 );
    meeting_fixture_assert( is_wp_error( $malformed_page ) && $malformed_page->get_error_code() === 'meeting_list_read_failed', 'false or null query results fail without last_error' );
    meeting_fixture_assert( meeting_fixture_error_status( $malformed_page ) === 503, 'false or null query results report HTTP 503' );
    meeting_fixture_assert( $GLOBALS['meeting_fixture']['format_permission_calls'] === 0, 'malformed query results format no rows' );
}

meeting_fixture_reset( meeting_fixture_rows( 10 ) );
$GLOBALS['wpdb']->force_main_result = true;
$GLOBALS['wpdb']->forced_main_result = meeting_fixture_rows( 10 );
$GLOBALS['wpdb']->forced_main_error = 'fixture query error despite returned rows';
$array_with_error_page = $service->list_meetings_page( 42 );
meeting_fixture_assert( is_wp_error( $array_with_error_page ) && $array_with_error_page->get_error_code() === 'meeting_list_read_failed', 'last_error rejects an array result returned alongside a database error' );
meeting_fixture_assert( meeting_fixture_error_status( $array_with_error_page ) === 503, 'array result with last_error reports HTTP 503' );
meeting_fixture_assert( $GLOBALS['meeting_fixture']['format_permission_calls'] === 0, 'array result with last_error formats no rows' );

meeting_fixture_reset( meeting_fixture_rows( 10 ) );
$GLOBALS['wpdb']->fail_main_select = true;
$controller_error = $controller->list_meetings( new WP_REST_Request( [ 'id' => 42 ] ) );
meeting_fixture_assert( is_wp_error( $controller_error ) && $controller_error->get_error_code() === 'meeting_list_read_failed', 'controller propagates the service read error' );
meeting_fixture_assert( meeting_fixture_error_status( $controller_error ) === 503, 'controller preserves the service error status' );

// View authorization blocks the list query before the service reads or formats.
meeting_fixture_reset( meeting_fixture_rows( 100 ) );
$GLOBALS['meeting_fixture']['can_view'] = false;
$forbidden_page = $service->list_meetings_page( 42 );
meeting_fixture_assert( is_wp_error( $forbidden_page ) && $forbidden_page->get_error_code() === 'rest_forbidden', 'page method uses the existing group-view authorization' );
meeting_fixture_assert( meeting_fixture_error_status( $forbidden_page ) === 403, 'forbidden page retains HTTP 403' );
meeting_fixture_assert( $GLOBALS['wpdb']->queries === [] && $GLOBALS['meeting_fixture']['format_permission_calls'] === 0, 'forbidden request does not query or format' );

// Time scopes, type filtering, grouping, and deterministic ID tie order stay intact.
$scope_rows = meeting_fixture_rows( 8 );
$scope_config = [
    [ 200, 42, 7, '2000-01-01 12:00:00' ],
    [ 201, 42, 7, '2001-01-01 12:00:00' ],
    [ 202, 42, 7, '2001-01-01 12:00:00' ],
    [ 203, 42, 7, '2099-01-01 12:00:00' ],
    [ 204, 42, 8, '2099-01-01 12:00:00' ],
    [ 205, 42, 7, null ],
    [ 206, 43, 7, '2099-01-01 12:00:00' ],
    [ 207, 42, 7, '2099-01-01 12:00:00' ],
];
foreach ( $scope_config as $index => $config ) {
    [ $id, $group_id, $type_id, $start_at ] = $config;
    $scope_rows[ $index ]->id = $id;
    $scope_rows[ $index ]->group_id = $group_id;
    $scope_rows[ $index ]->type_id = $type_id;
    $scope_rows[ $index ]->title = 'Meeting ' . $id;
    $scope_rows[ $index ]->start_at = $start_at;
}

meeting_fixture_reset( $scope_rows );
$upcoming_typed = $service->list_meetings_page( 42, [ 'scope' => 'upcoming', 'type_id' => 7, 'per_page' => 10 ] );
meeting_fixture_assert( meeting_fixture_ids( $upcoming_typed['items'] ) === [ 205, 207, 203 ], 'upcoming type filter retains null starts and ID-descending ties' );
$upcoming_sql = $GLOBALS['wpdb']->queries[0];
meeting_fixture_assert( strpos( $upcoming_sql, 'm.group_id = 42' ) !== false && strpos( $upcoming_sql, 'm.type_id = 7' ) !== false, 'upcoming SQL scopes group and meeting type' );
meeting_fixture_assert( strpos( $upcoming_sql, 'm.start_at IS NULL OR TIMESTAMPADD(MINUTE, GREATEST(COALESCE(m.duration_minutes, 60), 1) + 60, m.start_at) >' ) !== false, 'upcoming SQL keeps a meeting until an hour after its end, so one that runs over stays upcoming' );
meeting_fixture_assert( strpos( $upcoming_sql, 'CASE WHEN m.start_at IS NULL THEN 0 ELSE 1 END ASC, m.start_at ASC, m.id DESC' ) !== false, 'upcoming SQL retains time order and ID-descending ties' );
$group_bind = meeting_fixture_prepare_call( $GLOBALS['wpdb'], 'm.group_id = %d' );
$type_bind = meeting_fixture_prepare_call( $GLOBALS['wpdb'], 'm.type_id = %d' );
$scope_bind = meeting_fixture_prepare_call( $GLOBALS['wpdb'], 'm.start_at IS NULL OR TIMESTAMPADD(' );
meeting_fixture_assert( is_array( $group_bind ) && $group_bind['args'] === [ 42 ], 'group scope remains a prepared bind' );
meeting_fixture_assert( is_array( $type_bind ) && $type_bind['args'] === [ 7 ], 'type scope remains a prepared bind' );
meeting_fixture_assert( is_array( $scope_bind ) && count( $scope_bind['args'] ) === 2 && $scope_bind['args'][0] === 60, 'the overrun minutes and the upcoming timestamp remain prepared binds' );

meeting_fixture_reset( $scope_rows );
$past_typed = $service->list_meetings_page( 42, [ 'scope' => 'past', 'type_id' => 7, 'per_page' => 10 ] );
meeting_fixture_assert( meeting_fixture_ids( $past_typed['items'] ) === [ 202, 201, 200 ], 'past type filter keeps descending date and ID tie order' );
$past_sql = $GLOBALS['wpdb']->queries[0];
meeting_fixture_assert( strpos( $past_sql, 'm.start_at IS NOT NULL AND TIMESTAMPADD(MINUTE, GREATEST(COALESCE(m.duration_minutes, 60), 1) + 60, m.start_at) <=' ) !== false, 'past SQL lists a meeting only once it can no longer be running over' );
meeting_fixture_assert( strpos( $past_sql, 'ORDER BY m.start_at DESC, m.id DESC' ) !== false, 'past SQL retains descending time and ID order' );
$past_scope_bind = meeting_fixture_prepare_call( $GLOBALS['wpdb'], 'm.start_at IS NOT NULL AND TIMESTAMPADD(' );
meeting_fixture_assert( is_array( $past_scope_bind ) && count( $past_scope_bind['args'] ) === 2, 'the overrun minutes and the past timestamp remain prepared binds' );

// An hour-long meeting that began 90 minutes ago runs over: it is still upcoming, says it is now, and is not past.
$running_rows = meeting_fixture_rows( 2 );
$running_rows[0]->id = 301;
$running_rows[0]->title = 'Running meeting';
$running_rows[0]->start_at = gmdate( 'Y-m-d H:i:s', time() - 5400 );
$running_rows[1]->id = 302;
$running_rows[1]->title = 'Ended meeting';
$running_rows[1]->start_at = gmdate( 'Y-m-d H:i:s', time() - 10800 );
foreach ( $running_rows as $running_row ) {
    $running_row->group_id = 42;
    $running_row->type_id = 7;
}
meeting_fixture_reset( $running_rows );
$running_upcoming = $service->list_meetings_page( 42, [ 'scope' => 'upcoming', 'per_page' => 10 ] );
meeting_fixture_assert( meeting_fixture_ids( $running_upcoming['items'] ) === [ 301 ], 'a meeting that runs over is listed as upcoming, not past' );
meeting_fixture_assert( 'now' === $running_upcoming['items'][0]['phase'] && is_string( $running_upcoming['items'][0]['ends_at'] ), 'a running meeting is phased now and says when it ends' );
meeting_fixture_reset( $running_rows );
$running_past = $service->list_meetings_page( 42, [ 'scope' => 'past', 'per_page' => 10 ] );
meeting_fixture_assert( meeting_fixture_ids( $running_past['items'] ) === [ 302 ], 'past lists only the meeting that has ended' );
meeting_fixture_assert( 'past' === $running_past['items'][0]['phase'], 'an ended meeting is phased past' );

// Actual route registration documents default and continuation behavior.
meeting_fixture_reset( [] );
$controller->register_routes();
$list_route = $GLOBALS['meeting_fixture']['routes']['iarf/v1/groups/(?P<id>\d+)/meetings'][0];
meeting_fixture_assert( $list_route['args']['per_page']['default'] === 25, 'route default per_page is 25' );
meeting_fixture_assert( $list_route['args']['page']['default'] === 1, 'route default page is 1' );
meeting_fixture_assert( strpos( $list_route['args']['page']['description'], 'Increase page' ) !== false, 'page argument explains how to continue paging' );
meeting_fixture_assert( strpos( $list_route['args']['page']['description'], 'descending' ) !== false, 'page guidance states the tie ordering' );
meeting_fixture_assert( strpos( $list_route['iarf_mcp']['summary'], 'Read this before creating or changing meetings.' ) !== false, 'MCP workflow guard remains in route guidance' );
meeting_fixture_assert( strpos( $list_route['iarf_mcp']['summary'], 'page=2' ) !== false, 'MCP guidance explicitly explains page continuation' );

meeting_fixture_assert( $GLOBALS['meeting_fixture']['provider_calls'] === [], 'list read paths never call HTTP providers' );
meeting_fixture_assert( $GLOBALS['wpdb']->artifact_selects === 0, 'route registration does not query meeting artifacts' );

meeting_fixture_reset( meeting_fixture_rows( 100 ) );
$same_fixture_items = $service->list_meetings( 42, [ 'per_page' => 100 ] );
meeting_fixture_assert( is_array( $same_fixture_items ) && count( $same_fixture_items ) === 100, 'explicit maximum page returns all 100 control rows' );
meeting_fixture_assert( meeting_fixture_all_have_group_notification_audience( $same_fixture_items ), 'every 100-row facade item projects the group notification audience' );
$same_fixture_100 = [
    'fixture_rows' => 100,
    'sql_call_count' => count( $GLOBALS['wpdb']->queries ),
    'formatted_permission_calls' => $GLOBALS['meeting_fixture']['format_permission_calls'],
    'json_bytes' => strlen( wp_json_encode( $same_fixture_items ) ),
    'returned_ids' => meeting_fixture_ids( $same_fixture_items ),
];
$old_omitted_json_bytes = 85951;
$audience_property_json_bytes = strlen( wp_json_encode( [ 'notification_audience' => 'group' ] ) ) - 2 + 1;
$reminder_property_json_bytes = strlen( wp_json_encode( [ 'reminders' => IARF_Meeting_Reminder_Service::defaults() ] ) ) - 2 + 1;
$end_and_phase_json_bytes = 0;
foreach ( $same_fixture_items as $item ) {
    $end_and_phase_json_bytes += strlen( wp_json_encode( [ 'ends_at' => $item['ends_at'] ] ) ) - 2 + 1;
    $end_and_phase_json_bytes += strlen( wp_json_encode( [ 'phase' => $item['phase'] ] ) ) - 2 + 1;
}
$description_html_json_bytes = 0;
foreach ( $same_fixture_items as $item ) {
    $description_html_json_bytes += strlen( wp_json_encode( [ 'description_html' => $item['description_html'] ] ) ) - 2 + 1;
}
$expected_100_json_bytes = $old_omitted_json_bytes + ( 100 * ( $audience_property_json_bytes + $reminder_property_json_bytes ) ) + $end_and_phase_json_bytes + $description_html_json_bytes;
meeting_fixture_assert( $same_fixture_100['json_bytes'] === $expected_100_json_bytes, 'explicit 100-row response adds only the per-item audience, reminder, end, phase and paragraph fields over the historical baseline' );

echo wp_json_encode( [
    'status' => 'passed',
    'checks' => $GLOBALS['meeting_fixture_checks'],
    'baseline' => [
        'commit' => '47fe473c401a58645fec81911441ab28d3eaa6fa',
        'artifact' => 'docs/audit-evidence/2026-10-03/phase7-meeting-pagination-acceptance.json',
        'old_omitted_list_rows' => 100,
        'old_omitted_list_sql_calls' => 1,
        'old_omitted_formatted_permission_calls' => 100,
        'old_omitted_json_bytes' => $old_omitted_json_bytes,
        'reminders_added_bytes_per_item' => $reminder_property_json_bytes,
        'notification_audience_added_bytes_per_item' => $audience_property_json_bytes,
        'notification_audience_added_bytes_for_100_items' => 100 * $audience_property_json_bytes,
        'first25_projection_sha256' => $baseline_projection_hash,
    ],
    'default_page_metrics' => $default_metrics,
    'final_100_scenario_metrics' => $final_100_metrics,
    'same_fixture_100_metrics' => $same_fixture_100,
], JSON_PRETTY_PRINT ) . "\n";
