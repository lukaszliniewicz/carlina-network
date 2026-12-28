<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'HOUR_IN_SECONDS', 3600 );

final class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action( $hook, $callback ) { $GLOBALS['test_actions'][ $hook ][] = $callback; }
function get_option( $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['test_options'] ) ? $GLOBALS['test_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
    if ( ! empty( $GLOBALS['fail_option_updates'][ $name ] ) ) return false;
    $stored = is_int( $value ) ? (string) $value : $value;
    if ( array_key_exists( $name, $GLOBALS['test_options'] ) && $GLOBALS['test_options'][ $name ] === $stored ) return false;
    $GLOBALS['test_options'][ $name ] = $stored;
    return true;
}
function get_transient( $key ) {
    return array_key_exists( $key, $GLOBALS['test_transients'] ) ? $GLOBALS['test_transients'][ $key ] : false;
}
function set_transient( $key, $value, $expiration = 0 ) {
    $GLOBALS['test_transients'][ $key ] = $value;
    return true;
}
function delete_transient( $key ) {
    unset( $GLOBALS['test_transients'][ $key ] );
    return true;
}
$GLOBALS['test_site_now'] = new DateTimeImmutable( '2026-12-23 00:30:00', new DateTimeZone( 'UTC' ) );
function current_time( $format ) {
    $now = $GLOBALS['test_site_now'] ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
    return $format === 'mysql' ? $now->format( 'Y-m-d H:i:s' ) : $now->format( $format );
}
function get_userdata( $user_id ) { return $GLOBALS['test_users'][ (int) $user_id ] ?? false; }
function get_avatar_url( $user_id, $args = [] ) { return 'avatar-' . (int) $user_id; }
$GLOBALS['test_cache_users_calls'] = [];
function cache_users( $ids ) { $GLOBALS['test_cache_users_calls'][] = array_values( $ids ); }
final class IARF_User_Avatar_Media_Service {
    public static $prime_calls = [];
    public static function prime_user_avatars( $ids, $profiles = [] ) { self::$prime_calls[] = [ array_values( $ids ), $profiles ]; }
}
function count_users() { return [ 'total_users' => 500 ]; }
function buddypress() { return (object) [ 'profile' => (object) [ 'table_name_data' => 'wp_bp_xprofile_data' ] ]; }
function maybe_unserialize( $value ) { if ( ! is_string( $value ) ) return $value; $decoded = @unserialize( $value ); return false === $decoded && 'b:0;' !== $value ? $value : $decoded; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function rest_ensure_response( $value ) { return $value; }
function current_user_can( $capability ) { return $capability === 'manage_options' && ! empty( $GLOBALS['test_is_admin'] ); }
function register_rest_route( $namespace, $route, $definition ) {
    $GLOBALS['test_routes'][ $namespace . $route ] = $definition;
    return true;
}
function iarf_dispatch_admin_rest_command( $command, $request, $payload = null ) {
    $GLOBALS['test_dispatched_command'] = $command;
    return [ 'command' => $command ];
}

final class Analytics_Test_Request {
    private $params;
    private $method;

    public function __construct( array $params = [], string $method = 'GET' ) {
        $this->params = $params;
        $this->method = $method;
    }

    public function get_param( $name ) { return $this->params[ $name ] ?? null; }
    public function get_method() { return $this->method; }
}

final class Analytics_Test_Database {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public $usermeta = 'wp_usermeta';
    public $overview_rows = [];
    public $search_rows = [];
    public $period_active_user_rows = [ 'week' => [], 'month' => [] ];
    public $event_rows = [];
    public $course_rows = [];
    public $active_user_count = 0;
    public $course_table_exists = true;
    public $prepared = [];
    public $queries = [];
    public $aggregate_queries = [];
    public $demographic_error = '';
    public $last_error = '';
    public $active_queries = [];
    public $period_queries = [];
    public $event_queries = [];
    public $course_lookup_queries = [];
    public $table_lookup_count = 0;
    public $insert_count = 0;

    public function esc_like( $value ) { return addcslashes( $value, '_%\\' ); }

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $this->prepared[] = [ 'query' => $query, 'args' => $args ];
        $index = 0;
        $prepared = preg_replace_callback( '/%[sd]/', static function( $match ) use ( &$index, $args ) {
            $value = $args[ $index ] ?? null;
            $index++;
            if ( $match[0] === '%d' ) return (string) (int) $value;
            return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value ) . "'";
        }, $query );
        return str_replace( '%%', '%', $prepared );
    }

    public function query( $query ) {
        $this->queries[] = $query;
        return true;
    }

    public function insert( $table, $data ) {
        $this->insert_count++;
        return 1;
    }

    public function get_results( $query ) {
        if ( strpos( $query, 'SELECT date, metric, SUM(value)' ) !== false ) {
            $this->aggregate_queries[] = $query;
            return $this->overview_rows;
        }
        if ( strpos( $query, 'COUNT(DISTINCT daily.user_id)' ) !== false && strpos( $query, 'GROUP BY' ) !== false ) {
            $this->period_queries[] = $query;
            $period = strpos( $query, 'GROUP BY DATE_SUB(daily.date, INTERVAL WEEKDAY(daily.date) DAY)' ) !== false ? 'week' : 'month';
            return $this->period_active_user_rows[ $period ];
        }
        if ( strpos( $query, 'SELECT term, SUM(count)' ) !== false ) return $this->search_rows;
        if ( strpos( $query, 'SELECT id, title FROM wp_iarf_lms_courses' ) !== false ) {
            $this->course_lookup_queries[] = $query;
            return $this->course_rows;
        }
        if ( strpos( $query, 'FROM wp_iarf_analytics_events' ) !== false ) {
            $this->event_queries[] = $query;
            return $this->event_rows;
        }
        if ( strpos( $query, 'FROM wp_bp_xprofile_data' ) !== false ) {
            $this->aggregate_queries[] = $query;
            $this->last_error = $this->demographic_error;
            return '' === $this->demographic_error ? $this->demographic_rows : [];
        }
        return [];
    }

    public function get_col( $query ) { return []; }

    public function get_var( $query ) {
        if ( strpos( $query, 'SHOW TABLES LIKE' ) === 0 ) {
            $this->table_lookup_count++;
            return $this->course_table_exists ? 'wp_iarf_lms_courses' : null;
        }
        if ( strpos( $query, 'COUNT(DISTINCT daily.user_id)' ) !== false ) {
            $this->active_queries[] = $query;
            return $this->active_user_count;
        }
        return null;
    }
}

final class IARF_Profile_Manager_Module {
    public function directory_settings(): object {
        return new class {
            public function current(): array { return $GLOBALS['test_directory_context']; }
        };
    }
}

$GLOBALS['test_actions'] = [];
$GLOBALS['test_options'] = [];
$GLOBALS['test_transients'] = [];
$GLOBALS['fail_option_updates'] = [];
$GLOBALS['test_users'] = [ 12 => (object) [ 'display_name' => 'Analyst' ] ];
$GLOBALS['test_routes'] = [];
$GLOBALS['test_is_admin'] = true;
$GLOBALS['wpdb'] = new Analytics_Test_Database();
$wpdb = $GLOBALS['wpdb'];

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/analytics-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-analytics-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-analytics-controller.php';

$passes = 0;
$assert = static function( bool $condition, string $message ) use ( &$passes ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
};

unset( $GLOBALS['test_options']['iarf_analytics_raw_retention_days'] );
$assert( iarf_analytics_get_raw_retention_days() === 90, 'missing retention setting uses the historical 90-day default' );
foreach ( [ 0, 29, 3651, -1, 'not-a-number', '90.0', '029', [] ] as $corrupt_days ) {
    $GLOBALS['test_options']['iarf_analytics_raw_retention_days'] = $corrupt_days;
    $assert( iarf_analytics_get_raw_retention_days() === 90, 'corrupt or out-of-range retention value falls back to 90' );
}
foreach ( [ 30, 3650, '30', '3650', '730' ] as $valid_days ) {
    $GLOBALS['test_options']['iarf_analytics_raw_retention_days'] = $valid_days;
    $assert( iarf_analytics_get_raw_retention_days() === (int) $valid_days, 'valid stored retention integer or canonical DB string is accepted' );
}

$service = new IARF_Analytics_Service();
$GLOBALS['test_options']['iarf_analytics_raw_retention_days'] = 90;
$saved_settings = $service->update_stats_settings( [ 'raw_retention_days' => 730 ] );
$assert( $saved_settings === [ 'raw_retention_days' => 730, 'min_raw_retention_days' => 30, 'max_raw_retention_days' => 3650 ], 'settings update returns the normalized settings object after a database string readback' );
$assert( $GLOBALS['test_options']['iarf_analytics_raw_retention_days'] === '730', 'WordPress-style scalar option storage is read back as a string' );
$assert( ! is_wp_error( $service->update_stats_settings( [ 'raw_retention_days' => 730 ] ) ), 'same-value option update succeeds when readback matches' );
$GLOBALS['fail_option_updates']['iarf_analytics_raw_retention_days'] = true;
$failed_save = $service->update_stats_settings( [ 'raw_retention_days' => 3650 ] );
$assert( is_wp_error( $failed_save ) && $failed_save->get_error_code() === 'analytics_settings_not_persisted', 'settings update reports a failed stored-option readback' );
unset( $GLOBALS['fail_option_updates']['iarf_analytics_raw_retention_days'] );

$GLOBALS['test_options']['iarf_analytics_raw_retention_days'] = '3650';
$expected_cutoff = ( new DateTimeImmutable( current_time( 'mysql' ), new DateTimeZone( 'UTC' ) ) )->modify( '-3650 days' )->format( 'Y-m-d H:i:s' );
$wpdb->queries = [];
$GLOBALS['test_actions']['iarf_analytics_prune_cron'][0]();
$event_delete = null;
foreach ( $wpdb->queries as $query ) {
    if ( strpos( $query, 'DELETE FROM wp_iarf_analytics_events WHERE created_at <' ) === 0 ) $event_delete = $query;
}
$assert( null !== $event_delete, 'retention cron deletes only raw event rows' );
$assert( strpos( $event_delete, "'{$expected_cutoff}'" ) !== false, 'retention cron cutoff uses the configured period and existing timestamp convention' );

$controller = new IARF_Analytics_Controller( $service );
$controller->register_routes();
$settings_route = $GLOBALS['test_routes']['iarf/v1/admin/stats/settings'] ?? null;
$assert( is_array( $settings_route ) && $settings_route['methods'] === [ 'GET', 'POST' ], 'settings endpoint registers additive GET and POST methods' );
$assert( $settings_route['permission_callback']() === true, 'settings endpoint permits manage_options users' );
$GLOBALS['test_is_admin'] = false;
$assert( $settings_route['permission_callback']() === false, 'settings endpoint denies users without manage_options' );
$GLOBALS['test_is_admin'] = true;
$overview_route = $GLOBALS['test_routes']['iarf/v1/admin/stats/overview'] ?? [];
$assert( ( $overview_route['args']['days']['type'] ?? null ) === 'integer' && $overview_route['args']['days']['minimum'] === 1 && $overview_route['args']['days']['maximum'] === 3650, 'overview REST schema bounds days to integer 1 through 3650' );

$GLOBALS['test_options']['iarf_analytics_raw_retention_days'] = '730';
$settings_get = $controller->manage_stats_settings( new Analytics_Test_Request() );
$assert( $settings_get === [ 'raw_retention_days' => 730, 'min_raw_retention_days' => 30, 'max_raw_retention_days' => 3650 ], 'settings GET returns the retention range and bounds' );
$settings_post = $controller->manage_stats_settings( new Analytics_Test_Request( [], 'POST' ) );
$assert( $settings_post === [ 'command' => 'analytics.settings.update' ] && $GLOBALS['test_dispatched_command'] === 'analytics.settings.update', 'settings POST dispatches through the admin command bus' );
$GLOBALS['test_options']['iarf_analytics_excluded_users'] = [ 12 ];
$prefs_get = $controller->manage_stats_prefs( new Analytics_Test_Request() );
$assert( $prefs_get === [ [ 'id' => 12, 'name' => 'Analyst', 'avatar' => 'avatar-12' ] ], 'preferences GET retains its existing hydrated array contract' );
$controller->manage_stats_prefs( new Analytics_Test_Request( [], 'POST' ) );
$assert( $GLOBALS['test_dispatched_command'] === 'analytics.preferences.update', 'preferences POST retains its existing command contract' );

$GLOBALS['wpdb']->overview_rows = [
    (object) [ 'date' => current_time( 'Y-m-d' ), 'metric' => 'visit', 'total' => 400 ],
    (object) [ 'date' => current_time( 'Y-m-d' ), 'metric' => 'duration_seconds', 'total' => 24000 ],
];
$GLOBALS['wpdb']->active_user_count = 298;
$GLOBALS['wpdb']->search_rows = [];
$GLOBALS['test_options']['iarf_analytics_excluded_users'] = [ 3, 1, 3, 0, '02', -4, 'invalid' ];
$GLOBALS['test_transients'] = [];
$overview = $service->get_stats_overview( 1234 );
$assert( $overview['totals']['visit'] === 400 && $overview['totals']['active_users'] === 298, 'overview preserves visit totals and adds the distinct active-user count' );
$assert( ! array_key_exists( 'avg_session_minutes', $overview['totals'] ) && ! array_key_exists( 'duration_seconds', $overview['totals'] ), 'overview no longer reports time on site' );
$assert( strpos( end( $GLOBALS['wpdb']->aggregate_queries ), 'user_id NOT IN (1,2,3)' ) !== false, 'overview saved exclusions are normalized, sorted, and deduplicated' );
$assert( strpos( end( $GLOBALS['wpdb']->active_queries ), 'INNER JOIN wp_users users ON users.ID = daily.user_id' ) !== false && strpos( end( $GLOBALS['wpdb']->active_queries ), "daily.metric = 'visit' AND daily.value > 0" ) !== false && strpos( end( $GLOBALS['wpdb']->active_queries ), 'daily.user_id NOT IN (1,2,3)' ) !== false, 'active-user query joins existing users and applies the same date and exclusion filters' );
$assert( iarf_analytics_overview_cache_key( 1234, [ 3, 1, 3, 0, '02' ] ) === iarf_analytics_overview_cache_key( 1234, [ 2, 3, 1 ] ), 'overview cache key normalizes sorted unique positive exclusions' );
$assert( strpos( iarf_analytics_overview_cache_key( 1234 ), 'iarf_stats_overview_v2_' ) === 0, 'overview cache schema version prevents returning pre-period payloads' );
$same_range_query_count = count( $GLOBALS['wpdb']->aggregate_queries );
$GLOBALS['test_options']['iarf_analytics_excluded_users'] = [ 2, 3, 1 ];
$service->get_stats_overview( 1234 );
$assert( count( $GLOBALS['wpdb']->aggregate_queries ) === $same_range_query_count, 'equivalent saved exclusion lists share the normalized cache key' );
$GLOBALS['test_options']['iarf_analytics_excluded_users'] = [ 9 ];
$service->get_stats_overview( 1234 );
$assert( count( $GLOBALS['wpdb']->aggregate_queries ) === $same_range_query_count + 1, 'arbitrary overview ranges use a distinct cache key after exclusions change' );
$service->get_stats_overview( 0 );
$assert( iarf_analytics_overview_cache_key( 0, [ 9 ] ) === iarf_analytics_overview_cache_key( 1, [ 9 ] ), 'overview service clamps its lower day range to one' );
$service->get_stats_overview( 99999 );
$assert( iarf_analytics_overview_cache_key( 99999, [ 9 ] ) === iarf_analytics_overview_cache_key( 3650, [ 9 ] ), 'overview service clamps its upper day range to 3650' );
$valid_overview = $controller->get_stats_overview( new Analytics_Test_Request( [ 'days' => '3650' ] ) );
$assert( ! is_wp_error( $valid_overview ), 'overview controller accepts the maximum integer query value' );
foreach ( [ 0, 3651, 30.0, '30.5', 'not-an-integer' ] as $invalid_days ) {
    $assert( is_wp_error( $controller->get_stats_overview( new Analytics_Test_Request( [ 'days' => $invalid_days ] ) ) ), 'overview controller rejects out-of-range or noninteger days' );
}

$GLOBALS['wpdb']->overview_rows = [
    (object) [ 'date' => '2023-12-31', 'metric' => 'visit', 'total' => 1 ],
    (object) [ 'date' => '2023-12-31', 'metric' => 'items_viewed', 'total' => 2 ],
    (object) [ 'date' => '2023-12-31', 'metric' => 'post_global', 'total' => 3 ],
    (object) [ 'date' => '2023-12-31', 'metric' => 'post_group', 'total' => 4 ],
    (object) [ 'date' => '2023-12-31', 'metric' => 'comment', 'total' => 5 ],
    (object) [ 'date' => '2024-01-01', 'metric' => 'visit', 'total' => 1 ],
    (object) [ 'date' => '2024-01-01', 'metric' => 'items_viewed', 'total' => 6 ],
    (object) [ 'date' => '2024-01-01', 'metric' => 'post_global', 'total' => 7 ],
    (object) [ 'date' => '2024-01-01', 'metric' => 'post_group', 'total' => 8 ],
    (object) [ 'date' => '2024-01-01', 'metric' => 'comment', 'total' => 9 ],
    (object) [ 'date' => '2024-02-28', 'metric' => 'visit', 'total' => 1 ],
    (object) [ 'date' => '2024-02-28', 'metric' => 'items_viewed', 'total' => 10 ],
    (object) [ 'date' => '2024-02-28', 'metric' => 'comment', 'total' => 11 ],
    (object) [ 'date' => '2024-02-29', 'metric' => 'visit', 'total' => 1 ],
    (object) [ 'date' => '2024-02-29', 'metric' => 'items_viewed', 'total' => 12 ],
    (object) [ 'date' => '2024-02-29', 'metric' => 'post_global', 'total' => 13 ],
    (object) [ 'date' => '2024-03-01', 'metric' => 'visit', 'total' => 1 ],
    (object) [ 'date' => '2024-03-01', 'metric' => 'items_viewed', 'total' => 14 ],
    (object) [ 'date' => '2024-03-01', 'metric' => 'post_group', 'total' => 15 ],
];
$GLOBALS['wpdb']->period_active_user_rows = [
    'week' => [
        (object) [ 'period_start' => '2023-12-25', 'active_users' => '2' ],
        (object) [ 'period_start' => '2024-01-01', 'active_users' => '1' ],
        (object) [ 'period_start' => '2024-02-26', 'active_users' => '3' ],
    ],
    'month' => [
        (object) [ 'period_start' => '2023-12-01', 'active_users' => '2' ],
        (object) [ 'period_start' => '2024-01-01', 'active_users' => '1' ],
        (object) [ 'period_start' => '2024-02-01', 'active_users' => '3' ],
        (object) [ 'period_start' => '2024-03-01', 'active_users' => '1' ],
    ],
];
$GLOBALS['test_options']['iarf_analytics_excluded_users'] = [ 3, 1, 3, 0, '02', -4, 'invalid' ];
$legacy_key = 'iarf_stats_overview_3650_' . md5( '1,2,3' ) . '_0';
$GLOBALS['test_transients'][ $legacy_key ] = [ 'chart' => [], 'totals' => [], 'top_searches' => [] ];
$period_query_offset = count( $GLOBALS['wpdb']->period_queries );
$period_overview = $service->get_stats_overview( 3650 );
$period_queries = array_slice( $GLOBALS['wpdb']->period_queries, $period_query_offset );
$assert( isset( $period_overview['periods']['week'], $period_overview['periods']['month'] ) && count( $period_queries ) === 2, 'overview returns both period groupings using one aggregate query per grouping' );
$assert( $period_overview['totals']['visit'] === 5 && $period_overview['totals']['active_users'] === 298, 'period calculation preserves existing daily totals and overall active-user behavior' );
$assert( count( $period_overview['periods']['month'] ) > 0 && $period_overview['periods']['week'][0]['start'] === $period_overview['chart'][0]['date'] && $period_overview['periods']['month'][0]['start'] === $period_overview['chart'][0]['date'], 'first weekly and monthly rows clip their starts to the first chart date' );
$last_chart_date = $period_overview['chart'][ count( $period_overview['chart'] ) - 1 ]['date'];
$last_week = $period_overview['periods']['week'][ count( $period_overview['periods']['week'] ) - 1 ];
$last_month = $period_overview['periods']['month'][ count( $period_overview['periods']['month'] ) - 1 ];
$assert( $last_week['end'] === $last_chart_date && $last_month['end'] === $last_chart_date, 'last weekly and monthly rows clip their ends to the last chart date' );
$find_period = static function( $rows, $start ) {
    foreach ( $rows as $row ) if ( $row['start'] === $start ) return $row;
    return null;
};
$december_week = $find_period( $period_overview['periods']['week'], '2023-12-25' );
$january_week = $find_period( $period_overview['periods']['week'], '2024-01-01' );
$leap_week = $find_period( $period_overview['periods']['week'], '2024-02-26' );
$february_month = $find_period( $period_overview['periods']['month'], '2024-02-01' );
$assert( $december_week['active_users'] === 2 && $december_week['items_viewed'] === 2 && $december_week['post_global'] === 3 && $december_week['post_group'] === 4 && $december_week['comment'] === 5, 'Sunday period maps to its ISO Monday week and sums daily metrics' );
$assert( $january_week['active_users'] === 1 && $january_week['items_viewed'] === 6, 'Monday at the year boundary starts the next ISO week' );
$assert( $leap_week['active_users'] === 3 && $leap_week['items_viewed'] === 36 && $leap_week['post_global'] === 13 && $leap_week['post_group'] === 15 && $leap_week['comment'] === 11, 'leap day and adjacent dates sum into their correct week' );
$assert( $february_month['active_users'] === 3 && $february_month['items_viewed'] === 22 && $february_month['post_global'] === 13 && $february_month['comment'] === 11, 'leap day sums into its calendar month' );
$zero_week = $find_period( $period_overview['periods']['week'], '2024-03-04' );
$zero_month = $find_period( $period_overview['periods']['month'], '2024-04-01' );
$assert( $zero_week === [ 'start' => '2024-03-04', 'end' => '2024-03-10', 'active_users' => 0, 'items_viewed' => 0, 'post_global' => 0, 'post_group' => 0, 'comment' => 0 ], 'empty periods remain present with integer zero metrics' );
$assert( $zero_month === [ 'start' => '2024-04-01', 'end' => '2024-04-30', 'active_users' => 0, 'items_viewed' => 0, 'post_global' => 0, 'post_group' => 0, 'comment' => 0 ], 'empty calendar months remain present with integer zero metrics' );
$expected_period_fields = [ 'start', 'end', 'active_users', 'items_viewed', 'post_global', 'post_group', 'comment' ];
$all_period_rows = array_merge( $period_overview['periods']['week'], $period_overview['periods']['month'] );
$exact_period_rows = true;
foreach ( $all_period_rows as $row ) {
    if ( array_keys( $row ) !== $expected_period_fields ) $exact_period_rows = false;
    foreach ( array_slice( $expected_period_fields, 2 ) as $field ) if ( ! is_int( $row[ $field ] ) ) $exact_period_rows = false;
}
$assert( $exact_period_rows, 'period rows expose only the specified fields and integer metrics' );
$periods_ascending = true;
foreach ( [ $period_overview['periods']['week'], $period_overview['periods']['month'] ] as $rows ) {
    for ( $index = 1; $index < count( $rows ); $index++ ) {
        if ( $rows[ $index - 1 ]['start'] >= $rows[ $index ]['start'] ) $periods_ascending = false;
    }
}
$assert( $periods_ascending, 'weekly and monthly periods are returned in ascending order' );
$period_start_date = $period_overview['chart'][0]['date'];
$period_end_date = $last_chart_date;
$week_period_query = $period_queries[0];
$month_period_query = $period_queries[1];
foreach ( [ $week_period_query, $month_period_query ] as $query ) {
    $assert( strpos( $query, 'COUNT(DISTINCT daily.user_id)' ) !== false && strpos( $query, 'INNER JOIN wp_users users ON users.ID = daily.user_id' ) !== false && strpos( $query, "daily.metric = 'visit' AND daily.value > 0" ) !== false, 'period active-user aggregation counts distinct qualifying existing users' );
    $assert( strpos( $query, "daily.date >= '{$period_start_date}' AND daily.date <= '{$period_end_date}'" ) !== false && strpos( $query, 'daily.user_id NOT IN (1,2,3)' ) !== false, 'period active-user aggregation applies both chart bounds and normalized exclusions' );
}
$assert( strpos( $week_period_query, 'GROUP BY DATE_SUB(daily.date, INTERVAL WEEKDAY(daily.date) DAY)' ) !== false && strpos( $month_period_query, "GROUP BY DATE_FORMAT(daily.date,'%Y-%m-01')" ) !== false, 'period SQL uses the specified ISO-week and calendar-month grouping expressions' );
$assert( strpos( json_encode( $period_overview['periods'] ), 'user_id' ) === false, 'period response contains no raw user identifiers' );
$assert( isset( $GLOBALS['test_transients'][ $legacy_key ] ) && $period_overview['periods']['week'] !== [], 'legacy cached overview without periods is not returned after cache versioning' );

$GLOBALS['test_options']['iarf_analytics_excluded_users'] = [ 5, 2, 5, '02' ];
$wpdb->event_rows = [
    (object) [ 'id' => 1, 'user_id' => 12, 'event_type' => 'course_enrollment', 'reference_id' => 100, 'meta' => null, 'created_at' => '2026-09-27 12:00:00' ],
    (object) [ 'id' => 2, 'user_id' => 12, 'event_type' => 'lesson_complete', 'reference_id' => 77, 'meta' => '{"course_id":200}', 'created_at' => '2026-09-27 11:00:00' ],
    (object) [ 'id' => 3, 'user_id' => 12, 'event_type' => 'course_enrollment', 'reference_id' => 300, 'meta' => null, 'created_at' => '2026-09-27 10:00:00' ],
    (object) [ 'id' => 4, 'user_id' => 12, 'event_type' => 'future_event', 'reference_id' => 100, 'meta' => null, 'created_at' => '2026-09-27 09:00:00' ],
];
$wpdb->course_rows = [
    (object) [ 'id' => 100, 'title' => '<strong>Course One &amp; More</strong>' ],
    (object) [ 'id' => 200, 'title' => 'Course Two' ],
];
$wpdb->course_table_exists = true;
$log = $service->get_stats_log( '2', '3,2,0,-7,foo,0004,3' );
$event_query = end( $wpdb->event_queries );
$assert( strpos( $event_query, 'user_id NOT IN (2,3,4,5)' ) !== false, 'raw log unions and normalizes saved and explicit exclusions' );
$log_items = $log['items'] ?? [];
$assert( strpos( $event_query, 'ORDER BY created_at DESC, id DESC LIMIT 50, 51' ) !== false, 'raw log reads one extra row to decide has_more' );
$assert( $log['has_more'] === false, 'raw log reports no next page when the extra row is absent' );
$assert( count( $wpdb->course_lookup_queries ) === 1 && strpos( end( $wpdb->course_lookup_queries ), 'IN (100,200,300)' ) !== false, 'raw log resolves page course IDs with one bounded batch lookup' );
$assert( $log_items[0]['reference_id'] === 100 && $log_items[0]['reference_label'] === 'Course One & More', 'enrollment projection keeps its ID and resolves the current plain-text course title' );
$assert( $log_items[1]['reference_id'] === 77 && $log_items[1]['reference_label'] === 'Course Two' && is_object( $log_items[1]['meta'] ) && $log_items[1]['meta']->course_id === 200, 'lesson projection retains lesson ID and resolves course from valid meta' );
$assert( $log_items[2]['reference_label'] === null && $log_items[3]['reference_label'] === null, 'deleted course and unknown event references have null labels' );
$assert( count( $log_items ) === 4 && ! array_key_exists( 'url', $log_items[0] ) && strpos( json_encode( $log_items ), 'SELECT ' ) === false, 'raw log preserves item shape without URLs or SQL' );
$assert( count( $GLOBALS['test_cache_users_calls'] ) === 1 && $GLOBALS['test_cache_users_calls'][0] === [ 12 ], 'raw log primes page users in one batch' );
$assert( count( IARF_User_Avatar_Media_Service::$prime_calls ) === 1 && IARF_User_Avatar_Media_Service::$prime_calls[0][0] === [ 12 ], 'raw log primes page avatars in one batch' );
$assert( $wpdb->table_lookup_count === 1, 'course table availability is checked once per page' );

$course_query_count = count( $wpdb->course_lookup_queries );
$wpdb->course_table_exists = false;
$service->get_stats_log( 1, '' );
$assert( count( $wpdb->course_lookup_queries ) === $course_query_count, 'missing optional LMS table is never queried for rows' );
$service->get_stats_log( 0, '' );
$assert( strpos( end( $wpdb->event_queries ), 'LIMIT 0, 51' ) !== false, 'raw log clamps page values below one to page one' );
$service->get_stats_log( 999999, '' );
$assert( strpos( end( $wpdb->event_queries ), 'LIMIT 4999950, 51' ) !== false, 'raw log caps pagination at page 100000' );

$GLOBALS['test_options']['iarf_analytics_excluded_users'] = [ 42 ];
$query_count_before_search = count( $wpdb->queries );
$insert_count_before_search = $wpdb->insert_count;
$excluded_search = $service->record_search( 42, [ 'term' => 'long enough search', 'context' => 'global' ] );
$assert( $excluded_search === [ 'recorded' => false ] && count( $wpdb->queries ) === $query_count_before_search && $wpdb->insert_count === $insert_count_before_search, 'excluded user search writes neither raw events nor aggregated terms' );

$GLOBALS['test_options']['iarf_analytics_excluded_users'] = [ 2 ];
$service->update_stats_prefs( [ 'excluded_ids' => [ 8 ] ] );
$assert( iarf_analytics_overview_cache_key( 1234, [ 8 ] ) !== iarf_analytics_overview_cache_key( 1234, [ 2 ] ), 'preference update advances the cache generation for arbitrary ranges' );

$GLOBALS['test_options']['iarf_analytics_excluded_users'] = [ 8 ];
foreach ( [ 7, 30, 90, 180, 365 ] as $preset_days ) {
    set_transient( iarf_analytics_overview_cache_key( $preset_days ), 'stale', 300 );
}
iarf_record_metric( 12, 'visit' );
foreach ( [ 7, 30, 90, 180, 365 ] as $preset_days ) {
    $assert( get_transient( iarf_analytics_overview_cache_key( $preset_days ) ) === 'stale', 'metric writes leave the five-minute overview cache to expire naturally' );
}

$service->get_stats_overview( 1234 );
$arbitrary_key_before_purge = iarf_analytics_overview_cache_key( 1234 );
$aggregate_count_before_purge = count( $wpdb->aggregate_queries );
$purge_result = iarf_analytics_purge_all();
$assert( $purge_result === true && iarf_analytics_overview_cache_key( 1234 ) !== $arbitrary_key_before_purge, 'successful purge advances generation for every cached overview range' );
$service->get_stats_overview( 1234 );
$assert( count( $wpdb->aggregate_queries ) === $aggregate_count_before_purge + 1, 'arbitrary-range overview recomputes after purge' );

// Demographics follow the directory configuration: role fields, multiple-choice elements,
// excluded answers under their badge labels, legacy keys and a fresh cache key.
$GLOBALS['test_directory_context'] = [
    'composition' => [
        'schema_version' => 1,
        'filters' => [
            [ 'field_key' => 'profile.country', 'label' => 'Country' ],
            [ 'field_key' => 'profile.languages', 'label' => 'Languages' ],
            [ 'field_key' => 'profile.chapter', 'label' => '' ],
            [ 'field_key' => 'profile.organisation', 'label' => 'Organisation' ],
        ],
        'details' => [],
        'summary_field' => null,
        'member_types' => [],
        'defaults' => [ 'sort' => 'active', 'view' => 'grid' ],
        'value_rules' => [],
    ],
    'catalogue' => [
        'fields' => [
            'profile.country' => [ 'field_key' => 'profile.country', 'semantic_role' => 'country', 'kind' => 'single_choice', 'name' => 'Country', 'source' => [ 'provider' => 'buddypress', 'field_id' => 101 ], 'choices' => [ [ 'value' => 'Canada', 'label' => 'Canada' ], [ 'value' => 'Kenya', 'label' => 'Kenya' ] ] ],
            'profile.languages' => [ 'field_key' => 'profile.languages', 'semantic_role' => 'languages', 'kind' => 'multi_choice', 'name' => 'Languages', 'source' => [ 'provider' => 'buddypress', 'field_id' => 102 ], 'choices' => [ [ 'value' => 'English', 'label' => 'English' ], [ 'value' => 'Polish', 'label' => 'Polski' ] ] ],
            'profile.chapter' => [ 'field_key' => 'profile.chapter', 'semantic_role' => 'chapter', 'kind' => 'single_choice', 'name' => 'IARF Chapter', 'source' => [ 'provider' => 'buddypress', 'field_id' => 103 ], 'choices' => [ [ 'value' => 'British Chapter', 'label' => 'British Chapter' ] ] ],
            'profile.organisation' => [ 'field_key' => 'profile.organisation', 'semantic_role' => 'organisation', 'kind' => 'single_choice', 'name' => 'Organisation', 'source' => [ 'provider' => 'buddypress', 'field_id' => 104 ], 'choices' => [ [ 'value' => "I'm an individual member", 'label' => 'Individual member' ], [ 'value' => 'ANZUUA', 'label' => 'ANZUUA' ] ] ],
        ],
    ],
    'member_types' => [],
];
$GLOBALS['test_directory_context']['composition']['value_rules'][] = [
    'field_key' => 'profile.organisation',
    'excluded_values' => [ "I'm an individual member" ],
    'labels' => [],
    'badges' => [ [ 'value' => "I'm an individual member", 'id' => 'individual', 'label' => 'Individual', 'icon' => 'user' ] ],
];
$GLOBALS['wpdb']->demographic_rows = [
    (object) [ 'field_id' => 101, 'user_id' => 1, 'value' => 'Canada' ],
    (object) [ 'field_id' => 101, 'user_id' => 2, 'value' => 'Canada' ],
    (object) [ 'field_id' => 101, 'user_id' => 3, 'value' => 'Kenya' ],
    (object) [ 'field_id' => 102, 'user_id' => 1, 'value' => serialize( [ 'English', 'Polish' ] ) ],
    (object) [ 'field_id' => 102, 'user_id' => 2, 'value' => serialize( [ 'Polish', 'Polish' ] ) ],
    (object) [ 'field_id' => 103, 'user_id' => 1, 'value' => 'British Chapter' ],
    (object) [ 'field_id' => 104, 'user_id' => 1, 'value' => "I'm an individual member" ],
    (object) [ 'field_id' => 104, 'user_id' => 2, 'value' => 'ANZUUA' ],
];
$GLOBALS['test_transients']['iarf_stats_demographics_v5'] = [ 'stale' => true ];
$demographics = $service->get_stats_demographics();
$assert( isset( $demographics['demographics'] ) && count( $demographics['demographics'] ) === 4, 'One demographics block per configured filter was not returned' );
$blocks = array_column( $demographics['demographics'], null, 'field_key' );
$assert( 'Country' === $blocks['profile.country']['label'] && [ [ 'value' => 'Canada', 'label' => 'Canada', 'count' => 2 ], [ 'value' => 'Kenya', 'label' => 'Kenya', 'count' => 1 ] ] === $blocks['profile.country']['values'], 'Single-choice demographics were wrong' );
$assert( [ [ 'value' => 'Polish', 'label' => 'Polski', 'count' => 2 ], [ 'value' => 'English', 'label' => 'English', 'count' => 1 ] ] === $blocks['profile.languages']['values'], 'Multiple-choice demographics did not count each member once or use choice labels' );
$assert( 'IARF Chapter' === $blocks['profile.chapter']['label'] && 'British Chapter' === $blocks['profile.chapter']['values'][0]['value'], 'A filter without a label did not inherit the field name' );
$assert( [ [ 'value' => 'ANZUUA', 'label' => 'ANZUUA', 'count' => 1 ], [ 'value' => "I'm an individual member", 'label' => 'Individual', 'count' => 1 ] ] === $blocks['profile.organisation']['values'], 'Excluded answer was not shown under its badge label' );
$assert( isset( $GLOBALS['test_transients']['iarf_stats_demographics_v6'] ) && ! isset( $GLOBALS['test_transients']['iarf_stats_demographics_v5']['demographics'] ), 'Demographics did not switch to a fresh cache key' );
$GLOBALS['wpdb']->demographic_rows = [];
$assert( $service->get_stats_demographics() === $demographics, 'Demographics were not cached under the new key' );

unset( $GLOBALS['test_transients']['iarf_stats_demographics_v6'] );
$GLOBALS['wpdb']->demographic_error = 'Synthetic failure';
$assert( [] === $service->get_stats_demographics()['demographics'] && ! isset( $GLOBALS['test_transients']['iarf_stats_demographics_v6'] ), 'A failed read of the answers was kept for an hour' );

echo 'Analytics retention and log tests passed (' . $passes . " assertions).\n";
