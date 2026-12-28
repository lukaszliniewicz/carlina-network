<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-member-demographics.php';

class IARF_Analytics_Service {

    public function get_stats_overview($days) {
        global $wpdb;
        $days = min( 3650, max( 1, (int) $days ) );
        $exclude_ids = $this->normalize_user_ids( get_option( 'iarf_analytics_excluded_users', [] ) );
        $cache_key = iarf_analytics_overview_cache_key( $days, $exclude_ids );
        $cached = get_transient( $cache_key );
        if ( $cached !== false ) return $cached;

        $exclude_sql = "";
        if ( ! empty( $exclude_ids ) ) {
            $ids_sql = implode( ',', $exclude_ids );
            $exclude_sql = "AND user_id NOT IN ($ids_sql)";
        }

        $date_limit = iarf_analytics_range_start_date( $days );
        $today = iarf_analytics_site_date();
        $table_daily = $wpdb->prefix . 'iarf_analytics_daily';
        $sql = "SELECT date, metric, SUM(value) as total FROM $table_daily WHERE date >= %s $exclude_sql GROUP BY date, metric ORDER BY date ASC";
        $results = $wpdb->get_results( $wpdb->prepare( $sql, $date_limit ) );

        $active_exclude_sql = '';
        if ( ! empty( $exclude_ids ) ) {
            $ids_sql = implode( ',', $exclude_ids );
            $active_exclude_sql = "AND daily.user_id NOT IN ($ids_sql)";
        }
        $active_users = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT daily.user_id) FROM $table_daily daily INNER JOIN {$wpdb->users} users ON users.ID = daily.user_id WHERE daily.metric = %s AND daily.value > 0 AND daily.user_id > 0 AND daily.date >= %s $active_exclude_sql",
            'visit',
            $date_limit
        ) );

        $chart_data = [];
        $totals = ['visit' => 0, 'active_users' => (int) $active_users, 'post_global' => 0, 'post_group' => 0, 'comment' => 0, 'items_viewed' => 0];

        foreach ( $results as $row ) {
            if ( ! isset( $chart_data[ $row->date ] ) ) $chart_data[ $row->date ] = ['date' => $row->date];
            $chart_data[ $row->date ][ $row->metric ] = (int) $row->total;
            if ( isset( $totals[$row->metric] ) ) $totals[$row->metric] += (int) $row->total;
        }

        $final_chart = [];
        foreach ( iarf_analytics_date_range( $date_limit, $today ) as $d ) {
            $final_chart[] = isset( $chart_data[$d] ) ? $chart_data[$d] : ['date' => $d, 'visit' => 0];
        }

        $periods = $this->build_overview_periods( $final_chart, $table_daily, $active_exclude_sql );

        $count_users = count_users();
        $excluded_registered = 0;
        if ( ! empty( $exclude_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $exclude_ids ), '%d' ) );
            $excluded_registered = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->users} WHERE ID IN ({$placeholders})",
                ...$exclude_ids
            ) );
        }
        $totals['total_registered'] = max( 0, (int) ( $count_users['total_users'] ?? 0 ) - $excluded_registered );

        $table_search = $wpdb->prefix . 'iarf_analytics_search';
        $search_sql = "SELECT term, SUM(count) as count FROM $table_search WHERE date >= %s GROUP BY term ORDER BY count DESC LIMIT 10";
        $top_searches = $wpdb->get_results( $wpdb->prepare( $search_sql, $date_limit ) );

        $response = [
            'chart' => $final_chart,
            'totals' => $totals,
            'top_searches' => $top_searches,
            'periods' => $periods
        ];

        set_transient( $cache_key, $response, 5 * MINUTE_IN_SECONDS );
        return $response;
    }

    private function build_overview_periods( $chart, $table_daily, $active_exclude_sql ) {
        global $wpdb;

        $first_chart_date = $chart[0]['date'];
        $last_chart_date = $chart[ count( $chart ) - 1 ]['date'];
        $summed_fields = [ 'items_viewed', 'post_global', 'post_group', 'comment' ];
        $periods = [ 'week' => [], 'month' => [] ];

        foreach ( $chart as $daily_row ) {
            $date = iarf_analytics_parse_date( $daily_row['date'] );
            if ( ! $date ) continue;
            $day_of_week = (int) $date->format( 'N' );
            $week_start_date = $date->modify( '-' . ( $day_of_week - 1 ) . ' days' );
            $week_start = $week_start_date->format( 'Y-m-d' );
            $month_start = $date->format( 'Y-m-01' );
            $definitions = [
                'week' => [
                    'key' => $week_start,
                    'calendar_start' => $week_start,
                    'calendar_end' => $week_start_date->modify( '+6 days' )->format( 'Y-m-d' ),
                ],
                'month' => [
                    'key' => $month_start,
                    'calendar_start' => $month_start,
                    'calendar_end' => $date->format( 'Y-m-t' ),
                ],
            ];

            foreach ( $definitions as $period_name => $definition ) {
                $period_key = $definition['key'];
                if ( ! isset( $periods[ $period_name ][ $period_key ] ) ) {
                    $periods[ $period_name ][ $period_key ] = [
                        'start' => max( $definition['calendar_start'], $first_chart_date ),
                        'end' => min( $definition['calendar_end'], $last_chart_date ),
                        'active_users' => 0,
                        'items_viewed' => 0,
                        'post_global' => 0,
                        'post_group' => 0,
                        'comment' => 0,
                    ];
                }

                foreach ( $summed_fields as $field ) {
                    $periods[ $period_name ][ $period_key ][ $field ] += isset( $daily_row[ $field ] ) ? (int) $daily_row[ $field ] : 0;
                }
            }
        }

        $grouping_expressions = [
            'week' => 'DATE_SUB(daily.date, INTERVAL WEEKDAY(daily.date) DAY)',
            'month' => "DATE_FORMAT(daily.date,'%%Y-%%m-01')",
        ];
        foreach ( $grouping_expressions as $period_name => $grouping_expression ) {
            $query = "SELECT {$grouping_expression} AS period_start, COUNT(DISTINCT daily.user_id) AS active_users FROM {$table_daily} daily INNER JOIN {$wpdb->users} users ON users.ID = daily.user_id WHERE daily.metric = %s AND daily.value > 0 AND daily.user_id > 0 AND daily.date >= %s AND daily.date <= %s {$active_exclude_sql} GROUP BY {$grouping_expression} ORDER BY period_start ASC";
            $active_periods = $wpdb->get_results( $wpdb->prepare( $query, 'visit', $first_chart_date, $last_chart_date ) );
            foreach ( (array) $active_periods as $row ) {
                $period_key = (string) $row->period_start;
                if ( isset( $periods[ $period_name ][ $period_key ] ) ) {
                    $periods[ $period_name ][ $period_key ]['active_users'] = (int) ( $row->active_users ?? 0 );
                }
            }
        }

        return [
            'week' => array_values( $periods['week'] ),
            'month' => array_values( $periods['month'] ),
        ];
    }

    public function get_stats_log($page, $exclude_str) {
        global $wpdb;
        $per_page = 50;
        $page = $this->normalize_page( $page );
        $offset = ($page - 1) * $per_page;

        $exclude_sql = "";
        $saved_ids = get_option( 'iarf_analytics_excluded_users', [] );
        $explicit_ids = is_string( $exclude_str ) ? explode( ',', $exclude_str ) : ( is_array( $exclude_str ) ? $exclude_str : [] );
        $exclude_ids = $this->normalize_user_ids( array_merge( is_array( $saved_ids ) ? $saved_ids : [], $explicit_ids ) );
        if ( ! empty( $exclude_ids ) ) {
            $ids_sql = implode( ',', $exclude_ids );
            $exclude_sql = "AND user_id NOT IN ($ids_sql)";
        }

        $table = $wpdb->prefix . 'iarf_analytics_events';
        $results = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM $table WHERE 1=1 $exclude_sql ORDER BY created_at DESC, id DESC LIMIT %d, %d",
            $offset, $per_page + 1
        ));
        $has_more = count( $results ) > $per_page;
        if ( $has_more ) array_pop( $results );

        $user_ids = [];
        foreach ( $results as $row ) {
            $user_id = (int) ( $row->user_id ?? 0 );
            if ( $user_id > 0 ) $user_ids[ $user_id ] = $user_id;
        }
        $user_ids = array_values( $user_ids );
        if ( $user_ids ) {
            if ( function_exists( 'cache_users' ) ) cache_users( $user_ids );
            if ( class_exists( 'IARF_User_Avatar_Media_Service' ) && method_exists( 'IARF_User_Avatar_Media_Service', 'prime_user_avatars' ) ) {
                IARF_User_Avatar_Media_Service::prime_user_avatars( $user_ids, [ 'thumb' ] );
            }
        }

        $course_id_by_event_id = [];
        $course_ids = [];
        foreach ( $results as $row ) {
            $course_id = null;
            if ( $row->event_type === 'course_enrollment' ) {
                $course_id = $this->positive_integer( $row->reference_id ?? null );
            } elseif ( $row->event_type === 'lesson_complete' ) {
                $meta = json_decode( (string) ( $row->meta ?? '' ), true );
                if ( JSON_ERROR_NONE === json_last_error() && is_array( $meta ) ) {
                    $course_id = $this->positive_integer( $meta['course_id'] ?? null );
                }
            }
            if ( $course_id === null ) continue;

            $course_id_by_event_id[ (int) $row->id ] = $course_id;
            $course_ids[] = $course_id;
        }

        $course_titles = [];
        $course_ids = $this->normalize_user_ids( $course_ids );
        if ( ! empty( $course_ids ) ) {
            $courses_table = $wpdb->prefix . 'iarf_lms_courses';
            $table_pattern = $wpdb->esc_like( $courses_table );
            $existing_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_pattern ) );
            if ( $existing_table === $courses_table ) {
                $placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
                $course_rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT id, title FROM {$courses_table} WHERE id IN ({$placeholders})",
                    $course_ids
                ) );
                foreach ( $course_rows as $course ) {
                    if ( isset( $course->id, $course->title ) && is_string( $course->title ) ) {
                        $plain_title = wp_strip_all_tags( html_entity_decode( $course->title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
                        $course_titles[ (int) $course->id ] = $plain_title;
                    }
                }
            }
        }

        $data = [];
        foreach ( $results as $row ) {
            $user = get_userdata( $row->user_id );
            $course_id = $course_id_by_event_id[ (int) $row->id ] ?? null;
            $data[] = [
                'id' => $row->id,
                'user_name' => $user ? $user->display_name : 'Unknown',
                'user_avatar' => get_avatar_url( $row->user_id, ['size' => 24] ),
                'event_type' => $row->event_type,
                'reference_id' => (int) ( $row->reference_id ?? 0 ),
                'reference_label' => $course_id !== null && isset( $course_titles[ $course_id ] ) ? $course_titles[ $course_id ] : null,
                'created_at' => $row->created_at,
                'meta' => json_decode( (string) ( $row->meta ?? '' ) )
            ];
        }
        return [
            'items' => $data,
            'has_more' => $has_more,
        ];
    }

    public function get_stats_users($page, $search, $orderby) {
        global $wpdb;
        $per_page = 20;
        $page = $this->normalize_page( $page );
        $offset = ( $page - 1 ) * $per_page;

        $users_table = $wpdb->users;
        $search = is_string( $search ) ? trim( $search ) : '';
        $where = '';
        $search_args = [];
        if ( $search !== '' ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $where = ' WHERE (u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s)';
            $search_args = [ $like, $like, $like ];
        }

        $count_sql = "SELECT COUNT(*) FROM {$users_table} u{$where}";
        $total_users = (int) ( $search_args
            ? $wpdb->get_var( $wpdb->prepare( $count_sql, ...$search_args ) )
            : $wpdb->get_var( $count_sql ) );

        if ( $orderby === 'last_login' ) {
            $from = "{$users_table} u LEFT JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key = 'last_login'";
            $order = "(um.meta_value IS NULL OR um.meta_value = '') ASC, um.meta_value DESC, u.ID ASC";
        } else {
            $from = "{$users_table} u";
            $order = 'u.user_registered DESC, u.ID ASC';
        }
        $list_sql = "SELECT u.ID FROM {$from}{$where} ORDER BY {$order} LIMIT %d, %d";
        $ids = $wpdb->get_col( $wpdb->prepare( $list_sql, ...array_merge( $search_args, [ $offset, $per_page ] ) ) );
        $ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
        if ( $ids && function_exists( 'cache_users' ) ) cache_users( $ids );

        $data = [];
        foreach ( $ids as $user_id ) {
            $u = get_userdata( $user_id );
            if ( ! $u ) continue;
            $shows_last_login = function_exists( 'iarf_member_shows_last_activity' )
                && iarf_member_shows_last_activity( $u->ID, get_current_user_id() );
            $data[] = [
                'id' => $u->ID,
                'name' => $u->display_name,
                'email' => $u->user_email,
                'avatar' => get_avatar_url( $u->ID ),
                'registered' => $u->user_registered,
                'last_login' => $shows_last_login ? get_user_meta( $u->ID, 'last_login', true ) : null,
                'last_login_hidden' => ! $shows_last_login,
                'roles' => $u->roles
            ];
        }

        return [
            'users' => $data,
            'total' => $total_users,
            'pages' => (int) ceil( $total_users / $per_page )
        ];
    }

    public function get_stats_demographics() {
        global $wpdb;

        $cache_key = 'iarf_stats_demographics_v6';
        $cached = get_transient( $cache_key );
        if ( $cached !== false ) return $cached;

        $demographics = IARF_Member_Demographics::read();

        $digest_results = $wpdb->get_col( $wpdb->prepare("SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", 'iarf_notification_prefs') );
        $digest_counts = ['Weekly' => 0, 'Daily' => 0, 'Every 3 Days' => 0, 'Never' => 0];
        $total_meta_found = 0;

        foreach($digest_results as $serialized) {
            $data = maybe_unserialize($serialized);
            if ( ! is_array($data) ) continue;
            $total_meta_found++;
            $freq = isset($data['network_digest_frequency']) ? $data['network_digest_frequency'] : 'never';
            switch($freq) {
                case 'daily': $digest_counts['Daily']++; break;
                case 'threedays': $digest_counts['Every 3 Days']++; break;
                case 'weekly': $digest_counts['Weekly']++; break;
                default: $digest_counts['Never']++; break;
            }
        }

        $count_users = count_users();
        $users_without_meta = max(0, $count_users['total_users'] - $total_meta_found);
        $digest_counts['Never'] += $users_without_meta;

        $digest_final = [];
        foreach($digest_counts as $k => $v) {
            if($v > 0) $digest_final[] = ['name' => $k, 'value' => $v];
        }

        $response = [
            'demographics' => $demographics ?? [],
            'digests' => $digest_final,
        ];

        // What could not be read is asked again next time.
        if ( null !== $demographics ) set_transient( $cache_key, $response, HOUR_IN_SECONDS );
        return $response;
    }

    public function get_stats_prefs() {
        $excluded = get_option( 'iarf_analytics_excluded_users', [] );
        $hydrated = [];
        if ( is_array( $excluded ) ) {
            foreach ( $excluded as $uid ) {
                $u = get_userdata( $uid );
                if ( $u ) $hydrated[] = ['id' => $uid, 'name' => $u->display_name, 'avatar' => get_avatar_url( $uid )];
            }
        }
        return $hydrated;
    }

    public function get_stats_settings() {
        $days = function_exists( 'iarf_analytics_get_raw_retention_days' )
            ? iarf_analytics_get_raw_retention_days()
            : 90;
        return [
            'raw_retention_days' => (int) $days,
            'min_raw_retention_days' => 30,
            'max_raw_retention_days' => 3650,
        ];
    }

    public function update_stats_settings( $params ) {
        $days = $params['raw_retention_days'];
        update_option( 'iarf_analytics_raw_retention_days', $days );
        $stored_days = function_exists( 'iarf_analytics_normalize_raw_retention_days' )
            ? iarf_analytics_normalize_raw_retention_days( get_option( 'iarf_analytics_raw_retention_days', null ) )
            : get_option( 'iarf_analytics_raw_retention_days', null );
        if ( $stored_days !== $days ) {
            return new WP_Error(
                'analytics_settings_not_persisted',
                'Analytics retention settings could not be saved.',
                [ 'status' => 500 ]
            );
        }
        iarf_analytics_bump_overview_cache_generation();
        return $this->get_stats_settings();
    }

    public function update_stats_prefs($params) {
        update_option( 'iarf_analytics_excluded_users', $params['excluded_ids'] );
        iarf_analytics_bump_overview_cache_generation();
        return ['success' => true];
    }

    public function record_visit($user_id) {
        $today = current_time( 'Ymd' );
        update_user_meta( $user_id, 'last_login', current_time( 'mysql' ) );

        $cache_key = "iarf_stat_visit_lock_{$user_id}_{$today}";
        if ( false === get_transient( $cache_key ) ) {
            if (function_exists('iarf_record_metric')) iarf_record_metric( $user_id, 'visit' );
            set_transient( $cache_key, 1, DAY_IN_SECONDS );
            return ['recorded' => true];
        }
        return ['recorded' => false];
    }

    public function record_search($user_id, $params) {
        if ( function_exists( 'iarf_is_user_excluded' ) && iarf_is_user_excluded( $user_id ) ) return ['recorded' => false];
        $term = sanitize_text_field( $params['term'] ?? '' );
        if ( strlen($term) < 3 ) return ['recorded' => false];

        if ( function_exists('iarf_record_search_term') ) iarf_record_search_term( $term );

        return ['recorded' => true];
    }

    public function record_impressions($user_id, $params) {
        $ids = is_array( $params ) && is_array( $params['ids'] ?? null ) ? $params['ids'] : [];
        // Each post once, and at most as many as the page sends in one go.
        $ids = array_unique( array_map( 'intval', array_filter( $ids, 'is_scalar' ) ) );
        $ids = array_filter( $ids, static fn( $id ) => $id > 0 );
        $count = min( 50, count( $ids ) );
        if ( $count > 0 && function_exists( 'iarf_record_metric' ) ) {
            iarf_record_metric( $user_id, 'items_viewed', $count );
        }
        return ['success' => true];
    }

    public function purge_stats() {
        if ( function_exists('iarf_analytics_purge_all') ) {
            $purged = iarf_analytics_purge_all();
            if ( is_wp_error( $purged ) ) return $purged;
            if ( $purged !== true ) {
                return new WP_Error('analytics_purge_failed', 'Analytics data could not be purged.', ['status' => 500]);
            }
            return ['success' => true];
        }
        return new WP_Error('missing_func', 'Purge function not found', ['status' => 500]);
    }

    private function normalize_page( $page ) {
        if ( is_int( $page ) ) {
            $normalized = $page;
        } elseif ( is_string( $page ) && preg_match( '/^-?[0-9]+$/D', $page ) ) {
            $normalized = (int) $page;
        } else {
            $normalized = 1;
        }
        return min( 100000, max( 1, $normalized ) );
    }

    private function normalize_user_ids( $values ) {
        if ( function_exists( 'iarf_analytics_normalize_excluded_user_ids' ) ) {
            return iarf_analytics_normalize_excluded_user_ids( $values );
        }
        if ( ! is_array( $values ) ) return [];
        $normalized = [];
        foreach ( $values as $value ) {
            $id = $this->positive_integer( $value );
            if ( $id !== null ) $normalized[ $id ] = $id;
        }
        $ids = array_values( $normalized );
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    private function positive_integer( $value ) {
        if ( is_int( $value ) ) return $value > 0 ? $value : null;
        if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) return null;
        $digits = ltrim( $value, '0' );
        if ( $digits === '' ) return null;
        $maximum = (string) PHP_INT_MAX;
        if ( strlen( $digits ) > strlen( $maximum ) || ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 ) ) return null;
        return (int) $digits;
    }
}
