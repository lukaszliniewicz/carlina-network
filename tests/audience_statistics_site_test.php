<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action( $hook, $callback ) { $GLOBALS['site_test_actions'][ $hook ][] = $callback; return true; }
function add_filter( $hook, $callback ) { return true; }
function wp_next_scheduled( $hook ) { return true; }
function wp_schedule_event() { return true; }
function get_option( $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['site_test_options'] ) ? $GLOBALS['site_test_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
    $GLOBALS['site_test_options'][ $name ] = is_int( $value ) ? (string) $value : $value;
    return true;
}
function get_transient( $key ) {
    return array_key_exists( $key, $GLOBALS['site_test_transients'] ) ? $GLOBALS['site_test_transients'][ $key ] : false;
}
function set_transient( $key, $value, $expiration = 0 ) { $GLOBALS['site_test_transients'][ $key ] = $value; return true; }
function delete_transient( $key ) { unset( $GLOBALS['site_test_transients'][ $key ] ); return true; }
function current_time( $format, $gmt = false ) {
    unset( $gmt );
    $now = $GLOBALS['site_test_now'];
    return $format === 'mysql' ? $now->format( 'Y-m-d H:i:s' ) : $now->format( $format );
}
function get_userdata( $user_id ) { return $GLOBALS['site_test_users'][ (int) $user_id ] ?? false; }
function get_user_meta( $user_id, $key = '', $single = false ) {
    if ( $key === 'last_login' ) return $GLOBALS['site_test_last_login'][ (int) $user_id ] ?? '';
    return '';
}
function get_avatar_url( $user_id, $args = [] ) { return 'avatar-' . (int) $user_id; }
function count_users() { return [ 'total_users' => $GLOBALS['site_test_total_users'] ?? 0 ]; }
function cache_users( $ids ) { $GLOBALS['site_test_cache_users'][] = array_values( array_map( 'intval', (array) $ids ) ); }
function iarf_member_shows_last_activity( $member_id, $viewer_id ) { return true; }
function get_current_user_id() { return (int) ( $GLOBALS['site_test_current_user'] ?? 12 ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function rest_ensure_response( $value ) { return $value; }
function current_user_can( $capability ) { return true; }
function is_user_logged_in() { return true; }
function register_rest_route( $namespace, $route, $definition ) {
    $GLOBALS['site_test_routes'][ $namespace . $route ] = $definition;
    return true;
}
function iarf_rate_limit_current_user( $bucket, $limit, $window ) {
    $GLOBALS['site_test_rate_calls'][] = [ $bucket, $limit, $window ];
    if ( ! empty( $GLOBALS['site_test_rate_limited'] ) ) {
        return new WP_Error( 'rate_limited', 'Too many requests.', [ 'status' => 429 ] );
    }
    return false;
}
function apply_filters( $hook, $value ) { return $value; }

final class Site_Test_Request {
    public function __construct( private ?array $json = [] ) {}
    public function get_json_params() { return $this->json; }
    public function get_param( $name ) { return $this->json[ $name ] ?? null; }
}

final class Site_Test_Database {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public $usermeta = 'wp_usermeta';
    public $queries = [];
    public $aggregate_queries = [];
    public $active_queries = [];
    public $period_queries = [];
    public $event_queries = [];
    public $search_rows = [];
    public $overview_rows = [];
    public $event_rows = [];
    public $active_user_count = 0;
    public $existing_user_ids = [];
    public $accounts = [];
    public $inserts = [];
    public $last_login = [];
    private array $last_args = [];

    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $this->last_args = $args;
        $index = 0;
        return preg_replace_callback( '/%[sdf]/', static function( $match ) use ( &$index, $args ) {
            $value = $args[ $index ] ?? '';
            $index++;
            if ( $match[0] === '%d' ) return (string) (int) $value;
            if ( $match[0] === '%f' ) return (string) (float) $value;
            return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value ) . "'";
        }, $query );
    }

    public function query( $sql ) {
        $this->queries[] = $sql;
        return true;
    }

    public function insert( $table, $data ) {
        $this->inserts[] = [ $table, $data ];
        return 1;
    }

    public function get_results( $sql ) {
        if ( strpos( $sql, 'SELECT date, metric, SUM(value)' ) !== false ) {
            $this->aggregate_queries[] = $sql;
            return $this->overview_rows;
        }
        if ( strpos( $sql, 'COUNT(DISTINCT daily.user_id)' ) !== false && strpos( $sql, 'GROUP BY' ) !== false ) {
            $this->period_queries[] = $sql;
            return [];
        }
        if ( strpos( $sql, 'SELECT term, SUM(count)' ) !== false ) return $this->search_rows;
        if ( strpos( $sql, 'FROM wp_iarf_analytics_events' ) !== false ) {
            $this->event_queries[] = $sql;
            $rows = $this->event_rows;
            if ( preg_match( '/LIMIT\s+(\d+)\s*,\s*(\d+)/i', $sql, $match ) ) {
                $rows = array_slice( $rows, (int) $match[1], (int) $match[2] );
            }
            return $rows;
        }
        return [];
    }

    public function get_col( $sql ) {
        if ( strpos( $sql, 'SELECT u.ID FROM wp_users u' ) !== 0 ) return [];
        $accounts = $this->accounts;
        if ( preg_match( "/LIKE\s+'%([^']*)%'/i", $sql, $match ) ) {
            $needle = strtolower( stripslashes( $match[1] ) );
            $accounts = array_values( array_filter( $accounts, static function( $account ) use ( $needle ) {
                return str_contains( strtolower( $account->user_login ), $needle )
                    || str_contains( strtolower( $account->user_email ), $needle )
                    || str_contains( strtolower( $account->display_name ), $needle );
            } ) );
        }
        $last_login = $this->last_login;
        if ( str_contains( $sql, 'LEFT JOIN wp_usermeta um' ) ) {
            usort( $accounts, static function( $left, $right ) use ( $last_login ) {
                $left_value = (string) ( $last_login[ (int) $left->ID ] ?? '' );
                $right_value = (string) ( $last_login[ (int) $right->ID ] ?? '' );
                $left_missing = $left_value === '' ? 1 : 0;
                $right_missing = $right_value === '' ? 1 : 0;
                if ( $left_missing !== $right_missing ) return $left_missing <=> $right_missing;
                if ( ! $left_missing && $left_value !== $right_value ) return strcmp( $right_value, $left_value );
                return (int) $left->ID <=> (int) $right->ID;
            } );
        } else {
            usort( $accounts, static function( $left, $right ) {
                $by_registered = strcmp( (string) $right->user_registered, (string) $left->user_registered );
                return $by_registered !== 0 ? $by_registered : (int) $left->ID <=> (int) $right->ID;
            } );
        }
        $offset = 0;
        $limit = 20;
        if ( preg_match( '/LIMIT\s+(\d+)\s*,\s*(\d+)/i', $sql, $limit_match ) ) {
            $offset = (int) $limit_match[1];
            $limit = (int) $limit_match[2];
        }
        return array_map( static fn( $account ) => (string) $account->ID, array_slice( $accounts, $offset, $limit ) );
    }

    public function get_var( $sql ) {
        if ( strpos( $sql, 'SHOW TABLES LIKE' ) === 0 ) return null;
        if ( strpos( $sql, 'COUNT(DISTINCT daily.user_id)' ) !== false ) {
            $this->active_queries[] = $sql;
            return $this->active_user_count;
        }
        if ( strpos( $sql, 'SELECT COUNT(*) FROM wp_users WHERE ID IN' ) === 0 ) {
            preg_match( '/IN\s*\(([^)]*)\)/i', $sql, $match );
            $ids = array_map( 'intval', array_filter( array_map( 'trim', explode( ',', $match[1] ?? '' ) ) ) );
            return count( array_intersect( $ids, $this->existing_user_ids ) );
        }
        if ( strpos( $sql, 'SELECT COUNT(*) FROM wp_users u' ) === 0 ) {
            $accounts = $this->accounts;
            if ( preg_match( "/LIKE\s+'%([^']*)%'/i", $sql, $match ) ) {
                $needle = strtolower( stripslashes( $match[1] ) );
                $accounts = array_values( array_filter( $accounts, static function( $account ) use ( $needle ) {
                    return str_contains( strtolower( $account->user_login ), $needle )
                        || str_contains( strtolower( $account->user_email ), $needle )
                        || str_contains( strtolower( $account->display_name ), $needle );
                } ) );
            }
            return count( $accounts );
        }
        return null;
    }
}

final class Retention_Fake_Wpdb {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public $usermeta = 'wp_usermeta';
    public $queries = [];
    public $daily_rows = [];
    public $search_rows = [];
    public $event_rows = [];
    public $tables = [ 'iarf_analytics_daily', 'iarf_analytics_search', 'iarf_analytics_events' ];
    public $fail_upsert_on = 0;
    public $upsert_count = 0;
    public $snapshot = null;
    public $next_id = 1000;

    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }
    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        return preg_replace_callback( '/%[sdf]/', static function( $match ) use ( &$index, $args ) {
            $value = $args[ $index ] ?? '';
            $index++;
            if ( $match[0] === '%d' ) return (string) (int) $value;
            if ( $match[0] === '%f' ) return (string) (float) $value;
            return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value ) . "'";
        }, $query );
    }
    public function get_var( $sql ) {
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", trim( $sql ), $match ) ) {
            return in_array( str_replace( 'wp_', '', $match[1] ), $this->tables, true ) ? $match[1] : null;
        }
        if ( strpos( $sql, 'SELECT COUNT(*) FROM wp_iarf_analytics_daily' ) === 0 ) return count( $this->daily_rows );
        if ( strpos( $sql, 'SELECT COUNT(*) FROM wp_iarf_analytics_search' ) === 0 ) return count( $this->search_rows );
        if ( strpos( $sql, 'SELECT COUNT(*) FROM wp_iarf_analytics_events' ) === 0 ) return count( $this->event_rows );
        return 0;
    }
    public function get_results( $sql, $output = null ) {
        unset( $output );
        if ( strpos( $sql, 'SELECT id, date, metric, value FROM wp_iarf_analytics_daily' ) !== false ) {
            preg_match( "/date\s*<\s*'([^']+)'/", $sql, $date_match );
            preg_match( '/LIMIT\s+(\d+)/i', $sql, $limit_match );
            $cutoff = $date_match[1] ?? '';
            $limit = (int) ( $limit_match[1] ?? 500 );
            $rows = array_values( array_filter( $this->daily_rows, static function( $row ) use ( $cutoff ) {
                return (int) $row['user_id'] > 0 && strcmp( (string) $row['date'], $cutoff ) < 0;
            } ) );
            usort( $rows, static fn( $left, $right ) => (int) $left['id'] <=> (int) $right['id'] );
            return array_slice( $rows, 0, $limit );
        }
        return [];
    }
    public function get_col( $sql ) { return []; }
    public function query( $sql ) {
        $this->queries[] = $sql;
        if ( str_starts_with( $sql, 'START TRANSACTION' ) ) {
            $this->snapshot = [ $this->daily_rows, $this->search_rows, $this->event_rows ];
            return true;
        }
        if ( str_starts_with( $sql, 'ROLLBACK' ) ) {
            if ( is_array( $this->snapshot ) ) [ $this->daily_rows, $this->search_rows, $this->event_rows ] = $this->snapshot;
            $this->snapshot = null;
            return true;
        }
        if ( str_starts_with( $sql, 'COMMIT' ) ) { $this->snapshot = null; return true; }
        if ( str_starts_with( $sql, 'TRUNCATE TABLE ' ) ) {
            if ( str_contains( $sql, 'iarf_analytics_events' ) ) $this->event_rows = [];
            if ( str_contains( $sql, 'iarf_analytics_daily' ) ) $this->daily_rows = [];
            if ( str_contains( $sql, 'iarf_analytics_search' ) ) $this->search_rows = [];
            return true;
        }
        if ( str_starts_with( $sql, 'INSERT INTO wp_iarf_analytics_daily' ) ) {
            $this->upsert_count++;
            if ( $this->fail_upsert_on > 0 && $this->upsert_count === $this->fail_upsert_on ) return false;
            if ( preg_match( "/VALUES\s*\('([^']+)',\s*0,\s*'([^']+)',\s*(-?\d+)\)/", $sql, $match ) ) {
                $found = false;
                foreach ( $this->daily_rows as &$row ) {
                    if ( (string) $row['date'] === $match[1] && (int) $row['user_id'] === 0 && (string) $row['metric'] === $match[2] ) {
                        $row['value'] = (int) $row['value'] + (int) $match[3];
                        $found = true;
                        break;
                    }
                }
                unset( $row );
                if ( ! $found ) {
                    $this->daily_rows[] = [ 'id' => $this->next_id++, 'date' => $match[1], 'user_id' => 0, 'metric' => $match[2], 'value' => (int) $match[3] ];
                }
            }
            return 1;
        }
        if ( str_starts_with( $sql, 'DELETE FROM wp_iarf_analytics_daily WHERE id IN' ) ) {
            preg_match( '/IN\s*\(([^)]*)\)/i', $sql, $match );
            $ids = array_map( 'intval', array_filter( array_map( 'trim', explode( ',', $match[1] ?? '' ) ) ) );
            $before = count( $this->daily_rows );
            $this->daily_rows = array_values( array_filter( $this->daily_rows, static function( $row ) use ( $ids ) {
                return (int) $row['user_id'] === 0 || ! in_array( (int) $row['id'], $ids, true );
            } ) );
            return $before - count( $this->daily_rows );
        }
        if ( str_starts_with( $sql, 'DELETE FROM wp_iarf_analytics_search WHERE date <' ) ) {
            preg_match( "/date\s*<\s*'([^']+)'/", $sql, $date_match );
            preg_match( '/LIMIT\s+(\d+)/i', $sql, $limit_match );
            $cutoff = $date_match[1] ?? '';
            $limit = (int) ( $limit_match[1] ?? 1000 );
            $matched = array_values( array_filter( $this->search_rows, static fn( $row ) => strcmp( (string) $row['date'], $cutoff ) < 0 ) );
            $delete = array_slice( $matched, 0, $limit );
            $ids = array_column( $delete, 'id' );
            $this->search_rows = array_values( array_filter( $this->search_rows, static fn( $row ) => ! in_array( $row['id'], $ids, true ) ) );
            return count( $delete );
        }
        if ( str_starts_with( $sql, 'DELETE FROM wp_iarf_analytics_events WHERE created_at <' ) ) {
            preg_match( "/created_at\s*<\s*'([^']+)'/", $sql, $date_match );
            preg_match( '/LIMIT\s+(\d+)/i', $sql, $limit_match );
            $cutoff = $date_match[1] ?? '';
            $limit = (int) ( $limit_match[1] ?? 1000 );
            $matched = array_values( array_filter( $this->event_rows, static fn( $row ) => strcmp( (string) $row['created_at'], $cutoff ) < 0 ) );
            $delete = array_slice( $matched, 0, $limit );
            $ids = array_column( $delete, 'id' );
            $this->event_rows = array_values( array_filter( $this->event_rows, static fn( $row ) => ! in_array( $row['id'], $ids, true ) ) );
            return count( $delete );
        }
        return true;
    }
}

final class Preview_Fake_Wpdb {
    public $prefix = 'wp_';
    public array $tables = [];
    public array $counts = [];
    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $arg ) $query = preg_replace( '/%s/', "'" . $arg . "'", (string) $query, 1 );
        return $query;
    }
    public function get_var( $sql ) {
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", trim( $sql ), $match ) ) {
            return in_array( $match[1], $this->tables, true ) ? $match[1] : null;
        }
        if ( preg_match( '/^SELECT COUNT\(\*\) FROM (\S+)$/', trim( $sql ), $match ) ) {
            return $this->counts[ $match[1] ] ?? 0;
        }
        return null;
    }
}

final class IARF_User_Avatar_Media_Service {
    public static array $prime_calls = [];
    public static function prime_user_avatars( $ids, $profiles = [] ) {
        self::$prime_calls[] = [ array_values( (array) $ids ), $profiles ];
    }
}

final class IARF_Audience_Recorder {
    public static array $calls = [];
    public static function purge() {
        self::$calls[] = true;
        return $GLOBALS['site_test_audience_purge_result'] ?? true;
    }
}

$GLOBALS['site_test_now'] = new DateTimeImmutable( '2099-12-31 23:45:00', new DateTimeZone( 'UTC' ) );
$GLOBALS['site_test_options'] = [
    'iarf_analytics_excluded_users' => [],
    'iarf_analytics_raw_retention_days' => 90,
];
$GLOBALS['site_test_transients'] = [];
$GLOBALS['site_test_actions'] = [];
$GLOBALS['site_test_routes'] = [];
$GLOBALS['site_test_users'] = [];
$GLOBALS['site_test_last_login'] = [];
$GLOBALS['site_test_cache_users'] = [];
$GLOBALS['site_test_rate_calls'] = [];
$GLOBALS['site_test_rate_limited'] = false;
$GLOBALS['site_test_audience_purge_result'] = true;
$GLOBALS['site_test_total_users'] = 10;
$GLOBALS['site_test_current_user'] = 12;
$GLOBALS['wpdb'] = new Site_Test_Database();
$wpdb = $GLOBALS['wpdb'];

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/analytics-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-analytics-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-analytics-controller.php';

final class Rate_Limit_Stub_Service extends IARF_Analytics_Service {
    public array $calls = [];
    public function record_visit( $user_id ) { $this->calls[] = [ 'visit', $user_id ]; return [ 'recorded' => true ]; }
    public function record_search( $user_id, $params ) { $this->calls[] = [ 'search', $user_id, $params ]; return [ 'recorded' => true ]; }
    public function record_impressions( $user_id, $params ) { $this->calls[] = [ 'impressions', $user_id, $params ]; return [ 'success' => true ]; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-registry.php';

$assertions = 0;
$assert = static function( bool $condition, string $message ) use ( &$assertions ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $assertions++;
};

// Removed time-on-site routes and handlers.
$service = new IARF_Analytics_Service();
$controller = new IARF_Analytics_Controller( $service );
$controller->register_routes();
$assert( ! isset( $GLOBALS['site_test_routes']['iarf/v1/analytics/heartbeat'] ), 'heartbeat route is removed' );
$assert( ! isset( $GLOBALS['site_test_routes']['iarf/v1/analytics/session-end'] ), 'session-end route is removed' );
$assert( ! method_exists( $controller, 'record_heartbeat' ) && ! method_exists( $controller, 'record_session_end' ), 'time-on-site controller methods are removed' );
$assert( ! method_exists( $service, 'record_heartbeat' ) && ! method_exists( $service, 'record_session_end' ), 'time-on-site service methods are removed' );
$assert( isset( $GLOBALS['site_test_routes']['iarf/v1/analytics/visit'], $GLOBALS['site_test_routes']['iarf/v1/analytics/search'], $GLOBALS['site_test_routes']['iarf/v1/analytics/impressions'] ), 'logged-in write routes remain registered' );

// Route policy inventory removes the same routes and advances the version.
$inventory = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
$paths = array_column( $inventory['routes'], 'path' );
$assert( ! in_array( '/iarf/v1/analytics/heartbeat', $paths, true ) && ! in_array( '/iarf/v1/analytics/session-end', $paths, true ), 'route inventory drops removed time-on-site routes' );
$assert( $inventory['route_count'] === count( $inventory['routes'] ) && version_compare( $inventory['policy_version'], '2026-12-23.5', '>=' ), 'route inventory count and policy version match the removal' );

// Site-local date range and chart over a site timezone ahead of UTC near midnight.
$assert( current_time( 'Y-m-d' ) === '2099-12-31' && date( 'Y-m-d' ) !== current_time( 'Y-m-d' ), 'test clock is ahead of UTC near midnight' );
$assert( iarf_analytics_range_start_date( 1 ) === '2099-12-31', 'one day includes today only' );
$assert( iarf_analytics_range_start_date( 7 ) === '2099-12-25', 'seven days means seven calendar days including today' );
$assert( iarf_analytics_date_range( '2099-12-25', '2099-12-31' ) === [ '2099-12-25', '2099-12-26', '2099-12-27', '2099-12-28', '2099-12-29', '2099-12-30', '2099-12-31' ], 'chart dates use local calendar days inclusive' );
$assert( iarf_analytics_days_ago_datetime( 30 ) === '2099-12-01 23:45:00', 'retention cutoff uses local site wall clock' );
$GLOBALS['site_test_options']['iarf_analytics_excluded_users'] = [ 2, 3 ];
$GLOBALS['wpdb']->existing_user_ids = [ 1, 2, 3, 4 ];
$GLOBALS['wpdb']->overview_rows = [
    (object) [ 'date' => '2099-12-25', 'metric' => 'visit', 'total' => 4 ],
    (object) [ 'date' => '2099-12-31', 'metric' => 'items_viewed', 'total' => 2 ],
];
$GLOBALS['wpdb']->active_user_count = 3;
$overview = $service->get_stats_overview( 7 );
$assert( strpos( end( $GLOBALS['wpdb']->aggregate_queries ), "'2099-12-25'" ) !== false, 'overview range starts on the site-local inclusive range' );
$chart_dates = array_column( $overview['chart'], 'date' );
$assert( count( $chart_dates ) === 7 && $chart_dates[0] === '2099-12-25' && $chart_dates[6] === '2099-12-31', 'overview fills exactly N site-local calendar days' );
$assert( $overview['totals']['total_registered'] === 8, 'total_registered excludes existing excluded accounts' );
$assert( array_keys( $overview['totals'] ) === [ 'visit', 'active_users', 'post_global', 'post_group', 'comment', 'items_viewed', 'total_registered' ], 'overview keeps only the agreed totals keys' );
$assert( strpos( end( $GLOBALS['wpdb']->active_queries ), 'daily.user_id > 0' ) !== false, 'active-user report excludes folded user_id 0 totals' );

// Metric writes do not clear the overview cache; settings changes do.
$GLOBALS['site_test_options']['iarf_analytics_excluded_users'] = [];
$GLOBALS['wpdb']->active_user_count = 0;
$GLOBALS['site_test_transients'] = [];
$service->get_stats_overview( 30 );
$preset_key = iarf_analytics_overview_cache_key( 30 );
$assert( get_transient( $preset_key ) !== false, 'overview is cached' );
iarf_record_metric( 12, 'visit' );
$assert( get_transient( $preset_key ) !== false, 'metric writes leave the cached overview alone' );
$generation_before = iarf_analytics_get_overview_cache_generation();
$saved = $service->update_stats_settings( [ 'raw_retention_days' => 120 ] );
$assert( ! is_wp_error( $saved ) && iarf_analytics_get_overview_cache_generation() === $generation_before + 1, 'settings update invalidates overview cache generation' );

// Impression payload validation.
$GLOBALS['wpdb']->queries = [];
$assert( $service->record_impressions( 12, [ 'ids' => [ 3, 1, 2 ] ] ) === [ 'success' => true ], 'impression response shape is unchanged' );
$assert( count( $GLOBALS['wpdb']->queries ) === 1 && strpos( $GLOBALS['wpdb']->queries[0], "'items_viewed'" ) !== false && strpos( $GLOBALS['wpdb']->queries[0], ', 3)' ) !== false, 'valid unique positive impression IDs record one count' );
foreach ( [ [ 'ids' => [] ], [ 'ids' => [ 0, null, [], 'x' ] ], [ 'ids' => 'not-an-array' ], [], null ] as $payload ) {
    $GLOBALS['wpdb']->queries = [];
    $service->record_impressions( 12, $payload );
    $assert( $GLOBALS['wpdb']->queries === [], 'a payload without posts counts nothing' );
}
foreach ( [
    'the page may send ids as strings' => [ [ 1, '2', '3' ], 3 ],
    'a post counts once' => [ [ 7, 7, '7', 8 ], 2 ],
    'what is not an id is left out' => [ [ 5, 0, 'x', [ 9 ] ], 1 ],
    'fifty posts at most' => [ range( 1, 80 ), 50 ],
] as $label => [ $ids, $expected ] ) {
    $GLOBALS['wpdb']->queries = [];
    $service->record_impressions( 12, [ 'ids' => $ids ] );
    $assert( count( $GLOBALS['wpdb']->queries ) === 1 && strpos( $GLOBALS['wpdb']->queries[0], ", {$expected})" ) !== false, $label );
}

// Logged-in write routes apply generous per-route user rate limits.
$rate_service = new Rate_Limit_Stub_Service();
$rate_controller = new IARF_Analytics_Controller( $rate_service );
$GLOBALS['site_test_rate_calls'] = [];
$GLOBALS['site_test_rate_limited'] = false;
$rate_controller->record_visit();
$rate_controller->record_search( new Site_Test_Request( [ 'term' => 'climate change' ] ) );
$rate_controller->record_impressions( new Site_Test_Request( [ 'ids' => [ 1 ] ] ) );
$assert( count( $rate_service->calls ) === 3, 'unlimited requests reach analytics writes' );
$assert( array_column( $GLOBALS['site_test_rate_calls'], 0 ) === [ 'analytics_visit', 'analytics_search', 'analytics_impressions' ], 'each write route uses its own rate-limit bucket' );
foreach ( $GLOBALS['site_test_rate_calls'] as $rate_call ) {
    $assert( $rate_call[1] >= 60 && $rate_call[2] === MINUTE_IN_SECONDS, 'write route limits are generous per minute' );
}
$GLOBALS['site_test_rate_limited'] = true;
$rate_service->calls = [];
$assert( is_wp_error( $rate_controller->record_visit() ) && is_wp_error( $rate_controller->record_search( new Site_Test_Request() ) ) && is_wp_error( $rate_controller->record_impressions( new Site_Test_Request() ) ), 'rate-limited write requests return the rate-limit error' );
$assert( $rate_service->calls === [], 'rate-limited writes do not reach the service' );
$GLOBALS['site_test_rate_limited'] = false;

// Search writes keep daily term counts only, with no per-member event.
$GLOBALS['wpdb'] = new Site_Test_Database();
$wpdb = $GLOBALS['wpdb'];
$service = new IARF_Analytics_Service();
$GLOBALS['site_test_options']['iarf_analytics_excluded_users'] = [];
$search_result = $service->record_search( 12, [ 'term' => 'climate change', 'context' => 'global' ] );
$assert( $search_result === [ 'recorded' => true ], 'search recording keeps its response shape' );
$assert( $GLOBALS['wpdb']->inserts === [], 'search recording stores no per-member raw event' );
$assert( count( $GLOBALS['wpdb']->queries ) === 1 && strpos( $GLOBALS['wpdb']->queries[0], 'INSERT INTO wp_iarf_analytics_search' ) === 0 && strpos( $GLOBALS['wpdb']->queries[0], "'climate change'" ) !== false, 'search recording keeps only the daily term count upsert' );

// User list includes never-signed-in accounts last in a stable order.
$GLOBALS['site_test_options']['iarf_analytics_excluded_users'] = [];
$accounts = [];
$last_login = [];
for ( $id = 1; $id <= 25; $id++ ) {
    $accounts[] = (object) [
        'ID' => $id,
        'user_login' => 'member' . $id,
        'user_email' => 'member' . $id . '@example.test',
        'display_name' => 'Member ' . $id,
        'user_registered' => sprintf( '2026-01-%02d 10:00:00', $id ),
        'roles' => [ 'subscriber' ],
    ];
    $GLOBALS['site_test_users'][ $id ] = $accounts[ $id - 1 ];
}
$last_login[ 9 ] = '2026-12-22 10:00:00';
$last_login[ 5 ] = '2026-12-20 10:00:00';
$last_login[ 2 ] = '2026-12-20 10:00:00';
$last_login[ 11 ] = '2026-12-01 10:00:00';
$GLOBALS['site_test_last_login'] = $last_login;
$GLOBALS['wpdb']->accounts = $accounts;
$GLOBALS['wpdb']->last_login = $last_login;
$page_one = $service->get_stats_users( 1, '', 'last_login' );
$expected_first = [ 9, 2, 5, 11 ];
$assert( array_slice( array_column( $page_one['users'], 'id' ), 0, 4 ) === $expected_first, 'accounts with a last login come first, newest first with ID tie-break' );
$assert( array_slice( array_column( $page_one['users'], 'id' ), 4 ) === [ 1, 3, 4, 6, 7, 8, 10, 12, 13, 14, 15, 16, 17, 18, 19, 20 ], 'accounts that never signed in follow in stable ID order' );
$assert( $page_one['total'] === 25 && $page_one['pages'] === 2 && count( $page_one['users'] ) === 20, 'user list reports correct total and page count' );
$assert( $page_one['users'][0]['last_login'] === '2026-12-22 10:00:00' && $page_one['users'][4]['last_login'] === '', 'user rows keep the last_login field' );
$page_two = $service->get_stats_users( 2, '', 'last_login' );
$assert( array_column( $page_two['users'], 'id' ) === [ 21, 22, 23, 24, 25 ], 'second page carries the remaining never-signed-in accounts' );
$search_page = $service->get_stats_users( 1, 'member1', 'last_login' );
$assert( $search_page['total'] === 11 && $search_page['pages'] === 1 && count( $search_page['users'] ) === 11, 'user search total and pages include accounts without last login' );

// Raw log pagination and batched user/avatar loading.
$GLOBALS['site_test_cache_users'] = [];
IARF_User_Avatar_Media_Service::$prime_calls = [];
$rows = [];
for ( $i = 1; $i <= 51; $i++ ) {
    $rows[] = (object) [
        'id' => $i,
        'user_id' => $i === 51 ? 999 : ( $i % 2 === 0 ? 13 : 12 ),
        'event_type' => 'future_event',
        'reference_id' => 0,
        'meta' => null,
        'created_at' => '2026-12-01 10:00:00',
    ];
}
$GLOBALS['wpdb'] = new Site_Test_Database();
$wpdb = $GLOBALS['wpdb'];
$wpdb->event_rows = $rows;
$GLOBALS['site_test_users'][ 12 ] = (object) [ 'display_name' => 'One' ];
$GLOBALS['site_test_users'][ 13 ] = (object) [ 'display_name' => 'Two' ];
$log = $service->get_stats_log( 1, '' );
$assert( array_keys( $log ) === [ 'items', 'has_more' ], 'raw log returns items and has_more' );
$assert( $log['has_more'] === true && count( $log['items'] ) === 50, 'raw log reads one extra row and reports another page' );
$assert( count( $GLOBALS['site_test_cache_users'] ) === 1 && $GLOBALS['site_test_cache_users'][0] === [ 12, 13 ], 'raw log batches only returned page users' );
$assert( count( IARF_User_Avatar_Media_Service::$prime_calls ) === 1 && IARF_User_Avatar_Media_Service::$prime_calls[0][0] === [ 12, 13 ] && IARF_User_Avatar_Media_Service::$prime_calls[0][1] === [ 'thumb' ], 'raw log batches avatar priming for the page users' );
$wpdb->event_rows = array_slice( $rows, 0, 3 );
$last = $service->get_stats_log( 1, '' );
$assert( $last['has_more'] === false && count( $last['items'] ) === 3, 'raw log reports no next page when no extra row exists' );

// Daily folding and search pruning are transactional, bounded and repeatable.
$GLOBALS['wpdb'] = new Retention_Fake_Wpdb();
$wpdb = $GLOBALS['wpdb'];
$wpdb->daily_rows = [
    [ 'id' => 1, 'date' => '2098-01-01', 'user_id' => 1, 'metric' => 'visit', 'value' => 2 ],
    [ 'id' => 2, 'date' => '2098-01-01', 'user_id' => 2, 'metric' => 'visit', 'value' => 3 ],
    [ 'id' => 3, 'date' => '2098-01-01', 'user_id' => 0, 'metric' => 'visit', 'value' => 10 ],
    [ 'id' => 4, 'date' => '2098-01-01', 'user_id' => 1, 'metric' => 'post_global', 'value' => 4 ],
    [ 'id' => 5, 'date' => '2098-01-01', 'user_id' => 3, 'metric' => 'post_global', 'value' => 1 ],
    [ 'id' => 6, 'date' => '2098-01-01', 'user_id' => 0, 'metric' => 'post_global', 'value' => 1 ],
    [ 'id' => 7, 'date' => '2099-12-30', 'user_id' => 1, 'metric' => 'visit', 'value' => 5 ],
    [ 'id' => 8, 'date' => '2098-01-01', 'user_id' => 1, 'metric' => 'visit', 'value' => 1 ],
];
$wpdb->search_rows = [
    [ 'id' => 1, 'date' => '2098-01-01', 'term' => 'old term', 'count' => 1 ],
    [ 'id' => 2, 'date' => '2099-12-30', 'term' => 'recent term', 'count' => 2 ],
];
$GLOBALS['site_test_options']['iarf_analytics_raw_retention_days'] = 90;
$GLOBALS['site_test_learning_pruned'] = false;
if ( ! class_exists( 'IARF_LMS_Learning_Repository', false ) ) {
    // Stub used only to observe the shared daily cron hand-off.
    eval( 'final class IARF_LMS_Learning_Repository { public static function prune_expired_events() { $GLOBALS["site_test_learning_pruned"] = true; } }' );
}
$GLOBALS['site_test_actions']['iarf_analytics_prune_cron'][0]();
$folded = [];
foreach ( $wpdb->daily_rows as $row ) {
    $folded[ $row['date'] . '|' . $row['user_id'] . '|' . $row['metric'] ] = (int) $row['value'];
}
$assert( ( $folded['2098-01-01|0|visit'] ?? 0 ) === 16, 'daily fold adds per-member visits into user_id 0 including existing totals' );
$assert( ( $folded['2098-01-01|0|post_global'] ?? 0 ) === 6, 'daily fold adds each metric into user_id 0' );
$assert( ! isset( $folded['2098-01-01|1|visit'] ) && ! isset( $folded['2098-01-01|2|visit'] ), 'daily fold deletes folded per-member rows' );
$assert( ( $folded['2099-12-30|1|visit'] ?? 0 ) === 5, 'recent daily rows are left alone' );
$assert( count( $wpdb->search_rows ) === 1 && $wpdb->search_rows[0]['term'] === 'recent term', 'search pruning deletes rows older than thirteen months only' );
$assert( $GLOBALS['site_test_learning_pruned'] === true, 'daily cron calls learning event pruning' );
$assert( count( array_filter( $wpdb->queries, static fn( $sql ) => str_starts_with( $sql, 'START TRANSACTION' ) ) ) >= 1 && count( array_filter( $wpdb->queries, static fn( $sql ) => str_starts_with( $sql, 'COMMIT' ) ) ) >= 1, 'daily fold commits inside a transaction' );
$assert( count( array_filter( $wpdb->queries, static fn( $sql ) => strpos( $sql, 'WHERE date < ' ) !== false && str_starts_with( $sql, 'DELETE FROM wp_iarf_analytics_search' ) ) ) === 1 && strpos( implode( "\n", $wpdb->queries ), "date < '2098-11-30'" ) !== false, 'daily and search cutoffs use the local thirteen-month date' );
$before_repeat = $wpdb->daily_rows;
$wpdb->queries = [];
$wpdb->upsert_count = 0;
$GLOBALS['site_test_actions']['iarf_analytics_prune_cron'][0]();
$assert( $wpdb->daily_rows == $before_repeat && $wpdb->upsert_count === 0, 'repeating the fold does not double count or write again' );

$wpdb->daily_rows = [
    [ 'id' => 20, 'date' => '2098-01-03', 'user_id' => 4, 'metric' => 'visit', 'value' => 2 ],
    [ 'id' => 21, 'date' => '2098-01-03', 'user_id' => 5, 'metric' => 'visit', 'value' => 3 ],
    [ 'id' => 22, 'date' => '2098-01-03', 'user_id' => 6, 'metric' => 'comment', 'value' => 4 ],
    [ 'id' => 23, 'date' => '2098-01-03', 'user_id' => 0, 'metric' => 'visit', 'value' => 1 ],
];
$before_failed = $wpdb->daily_rows;
$wpdb->queries = [];
$wpdb->upsert_count = 0;
$wpdb->fail_upsert_on = 2;
$fold_result = iarf_analytics_fold_daily_rows( '2098-11-30', 2 );
$assert( $fold_result === false, 'a failed fold batch reports failure' );
$after_failure = [];
foreach ( $wpdb->daily_rows as $row ) $after_failure[ $row['id'] ] = $row;
$assert( ! isset( $after_failure[20], $after_failure[21] ) && isset( $after_failure[22], $after_failure[23] ), 'earlier committed batches stay folded and the failed batch stays untouched' );
$has_comment_total = false;
foreach ( $after_failure as $row ) {
    if ( (int) $row['user_id'] === 0 && (string) $row['metric'] === 'comment' ) $has_comment_total = true;
}
$assert( (int) $after_failure[23]['value'] === 6 && ! $has_comment_total, 'a failed transaction rolls back its own totals without touching committed batches' );
$assert( count( array_filter( $wpdb->queries, static fn( $sql ) => str_starts_with( $sql, 'ROLLBACK' ) ) ) >= 1, 'failed batch issues rollback' );
$wpdb->fail_upsert_on = 0;
$wpdb->upsert_count = 0;
$assert( iarf_analytics_fold_daily_rows( '2098-11-30', 2 ) === true, 'repeating an interrupted fold succeeds in bounded batches' );
$assert( count( array_filter( $wpdb->queries, static fn( $sql ) => str_starts_with( $sql, 'START TRANSACTION' ) ) ) >= 2, 'fold processes bounded batches' );
$folded_after = [];
foreach ( $wpdb->daily_rows as $row ) $folded_after[ $row['date'] . '|' . $row['user_id'] . '|' . $row['metric'] ] = (int) $row['value'];
$assert( ( $folded_after['2098-01-03|0|visit'] ?? 0 ) === 6 && ( $folded_after['2098-01-03|0|comment'] ?? 0 ) === 4, 'repeated fold reaches the same totals once' );

// Purge clears audience tables through the recorder when available.
IARF_Audience_Recorder::$calls = [];
$GLOBALS['site_test_audience_purge_result'] = true;
$assert( iarf_analytics_purge_all() === true && count( IARF_Audience_Recorder::$calls ) === 1, 'admin purge calls the audience recorder purge' );
$GLOBALS['site_test_audience_purge_result'] = false;
$assert( is_wp_error( iarf_analytics_purge_all() ) && count( IARF_Audience_Recorder::$calls ) === 2, 'failed audience purge reports an analytics purge failure' );
$GLOBALS['site_test_audience_purge_result'] = true;

// Admin purge preview counts audience rows only where the tables exist.
$GLOBALS['wpdb'] = new Preview_Fake_Wpdb();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_analytics_events', 'wp_iarf_analytics_daily', 'wp_iarf_analytics_search', 'wp_iarf_audience_daily', 'wp_iarf_audience_markers' ];
$wpdb->counts = [
    'wp_iarf_analytics_events' => 2,
    'wp_iarf_analytics_daily' => 3,
    'wp_iarf_analytics_search' => 4,
    'wp_iarf_audience_daily' => 5,
    'wp_iarf_audience_markers' => 6,
];
$preview = IARF_Admin_Command_Registry::preview_analytics_purge();
$assert( ! is_wp_error( $preview ) && ( $preview['row_counts']['audience_daily'] ?? null ) === 5 && ( $preview['row_counts']['audience_markers'] ?? null ) === 6 && $preview['total_rows'] === 20 && ! isset( $preview['row_counts']['audience_monthly'] ), 'purge preview counts existing audience tables and totals them' );
$wpdb->tables = [ 'wp_iarf_analytics_events', 'wp_iarf_analytics_daily', 'wp_iarf_analytics_search' ];
$preview_without = IARF_Admin_Command_Registry::preview_analytics_purge();
$assert( ! is_wp_error( $preview_without ) && $preview_without['total_rows'] === 9 && ! isset( $preview_without['row_counts']['audience_daily'] ), 'purge preview skips absent audience tables' );

echo "Audience statistics site tests passed ({$assertions} assertions).\n";
