<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Return a validated raw-event retention period.
 *
 * Invalid stored values fall back to the historical default so a damaged
 * option cannot unexpectedly remove a wider range of events.
 */
function iarf_analytics_normalize_raw_retention_days( $value ) {
    if ( is_string( $value ) && preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) && strlen( $value ) <= 4 ) {
        $value = (int) $value;
    }
    return is_int( $value ) && $value >= 30 && $value <= 3650 ? $value : null;
}

function iarf_analytics_get_raw_retention_days() {
    $days = iarf_analytics_normalize_raw_retention_days( get_option( 'iarf_analytics_raw_retention_days', 90 ) );
    return $days === null ? 90 : $days;
}

/** Current date in the site's local timezone, formatted as Y-m-d. */
function iarf_analytics_site_date() {
    return (string) current_time( 'Y-m-d' );
}

/** Current local site time, stored in the same wall-clock convention as analytics rows. */
function iarf_analytics_site_datetime() {
    return (string) current_time( 'mysql' );
}

/** Parse a Y-m-d calendar date without applying a PHP default timezone. */
function iarf_analytics_parse_date( $date ) {
    $parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $date, new DateTimeZone( 'UTC' ) );
    return $parsed instanceof DateTimeImmutable ? $parsed : null;
}

/**
 * First calendar day of a "last N days" range in the site's timezone.
 * N includes today, so N=1 is today and N=30 is today plus the previous 29 days.
 */
function iarf_analytics_range_start_date( $days ) {
    $days = min( 3650, max( 1, (int) $days ) );
    $today = iarf_analytics_site_date();
    $parsed = iarf_analytics_parse_date( $today );
    if ( ! $parsed ) return $today;
    return $parsed->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );
}

/** Every calendar day from start through end, inclusive. */
function iarf_analytics_date_range( $start, $end ) {
    $first = iarf_analytics_parse_date( $start );
    $last = iarf_analytics_parse_date( $end );
    if ( ! $first || ! $last || $first > $last ) return [];
    $dates = [];
    while ( $first <= $last ) {
        $dates[] = $first->format( 'Y-m-d' );
        $first = $first->modify( '+1 day' );
    }
    return $dates;
}

/** Local site date the given number of calendar months ago. */
function iarf_analytics_months_ago_date( $months ) {
    $today = iarf_analytics_site_date();
    $parsed = iarf_analytics_parse_date( $today );
    if ( ! $parsed ) return $today;
    $month_index = ( (int) $parsed->format( 'Y' ) ) * 12 + ( (int) $parsed->format( 'n' ) - 1 ) - max( 0, (int) $months );
    $year = intdiv( $month_index, 12 );
    $month = ( $month_index % 12 ) + 1;
    $first = sprintf( '%04d-%02d-01', $year, $month );
    $first_date = iarf_analytics_parse_date( $first );
    $last_day = $first_date ? (int) $first_date->format( 't' ) : 1;
    $day = min( (int) $parsed->format( 'j' ), $last_day );
    return sprintf( '%04d-%02d-%02d', $year, $month, $day );
}

/** Local site timestamp the given number of days ago, matching stored local datetimes. */
function iarf_analytics_days_ago_datetime( $days ) {
    $now = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', iarf_analytics_site_datetime(), new DateTimeZone( 'UTC' ) );
    if ( ! $now ) return iarf_analytics_site_datetime();
    return $now->modify( '-' . max( 0, (int) $days ) . ' days' )->format( 'Y-m-d H:i:s' );
}

function iarf_analytics_normalize_excluded_user_ids( $values ) {
    if ( ! is_array( $values ) ) return [];
    $ids = [];
    foreach ( $values as $value ) {
        if ( is_string( $value ) && preg_match( '/^[0-9]+$/D', $value ) ) {
            $digits = ltrim( $value, '0' );
            if ( $digits === '' ) continue;
            $maximum = (string) PHP_INT_MAX;
            if ( strlen( $digits ) > strlen( $maximum ) || ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 ) ) continue;
            $value = (int) $digits;
        }
        if ( ! is_int( $value ) || $value <= 0 ) continue;
        $ids[ $value ] = $value;
    }
    $ids = array_values( $ids );
    sort( $ids, SORT_NUMERIC );
    return $ids;
}

function iarf_analytics_get_overview_cache_generation() {
    $generation = iarf_analytics_normalize_nonnegative_integer( get_option( 'iarf_analytics_overview_cache_generation', 0 ) );
    return $generation === null ? 0 : $generation;
}

function iarf_analytics_normalize_nonnegative_integer( $value ) {
    if ( is_int( $value ) ) return $value >= 0 ? $value : null;
    if ( ! is_string( $value ) || ! preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) ) return null;
    $maximum = (string) PHP_INT_MAX;
    if ( strlen( $value ) > strlen( $maximum ) || ( strlen( $value ) === strlen( $maximum ) && strcmp( $value, $maximum ) > 0 ) ) return null;
    return (int) $value;
}

function iarf_analytics_overview_cache_key( $days, $excluded_ids = null ) {
    $days = min( 3650, max( 1, (int) $days ) );
    if ( $excluded_ids === null ) $excluded_ids = get_option( 'iarf_analytics_excluded_users', [] );
    $excluded_ids = iarf_analytics_normalize_excluded_user_ids( $excluded_ids );
    return 'iarf_stats_overview_v2_' . $days . '_' . md5( implode( ',', $excluded_ids ) ) . '_' . iarf_analytics_get_overview_cache_generation();
}

function iarf_analytics_bump_overview_cache_generation() {
    $generation = iarf_analytics_get_overview_cache_generation();
    if ( $generation === PHP_INT_MAX ) return false;
    $next = $generation + 1;
    update_option( 'iarf_analytics_overview_cache_generation', $next, false );
    $stored = get_option( 'iarf_analytics_overview_cache_generation', null );
    return iarf_analytics_normalize_nonnegative_integer( $stored ) === $next;
}

const IARF_ANALYTICS_DB_VERSION = '1.1.0';

/** @return string[] */
function iarf_analytics_tables() {
    global $wpdb;
    return [ $wpdb->prefix . 'iarf_analytics_events', $wpdb->prefix . 'iarf_analytics_daily', $wpdb->prefix . 'iarf_analytics_search' ];
}

/** Installs the tables when the stored version is not the code's. The version is stored only once every table is there. */
function iarf_analytics_ensure_schema() {
    if ( get_option( 'iarf_analytics_db_version' ) === IARF_ANALYTICS_DB_VERSION ) {
        return true;
    }
    iarf_analytics_install();
    if ( ! IARF_Schema_Migrator::tables_exist( ...iarf_analytics_tables() ) ) {
        error_log( 'iarf-network: analytics tables could not be created.' );
        return false;
    }
    update_option( 'iarf_analytics_db_version', IARF_ANALYTICS_DB_VERSION );
    return true;
}

/**
 * Install Analytics Tables
 */
function iarf_analytics_install() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

    // Table A: Raw Logs (Hot Data - Tactical)
    $table_events = $wpdb->prefix . 'iarf_analytics_events';
    $sql_events = "CREATE TABLE $table_events (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        user_id bigint(20) NOT NULL,
        event_type varchar(50) NOT NULL,
        reference_id bigint(20) DEFAULT 0,
        meta json,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY user_id (user_id),
        KEY event_type (event_type),
        KEY created_at (created_at)
    ) $charset_collate;";
    dbDelta( $sql_events );

    // Table B: Daily Aggregates (Cold Data - Strategic)
    $table_daily = $wpdb->prefix . 'iarf_analytics_daily';
    $sql_daily = "CREATE TABLE $table_daily (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        date date NOT NULL,
        user_id bigint(20) NOT NULL,
        metric varchar(50) NOT NULL,
        value int(11) DEFAULT 1,
        PRIMARY KEY  (id),
        UNIQUE KEY unique_daily_entry (date, user_id, metric),
        KEY metric (metric)
    ) $charset_collate;";

    // NEW: Search Terms Aggregation (Performance Fix)
    // Stores aggregated counts per term per day
    $table_search = $wpdb->prefix . 'iarf_analytics_search';
    $sql_search = "CREATE TABLE $table_search (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        date date NOT NULL,
        term varchar(100) NOT NULL,
        count int(11) DEFAULT 1,
        PRIMARY KEY  (id),
        UNIQUE KEY unique_term_day (date, term)
    ) $charset_collate;";

    dbDelta( $sql_events );
    dbDelta( $sql_daily );
    dbDelta( $sql_search );
}

/**
 * Record a Daily Metric (Upsert)
 */
function iarf_record_metric( $user_id, $metric, $count = 1 ) {
    global $wpdb;
    $table = $wpdb->prefix . 'iarf_analytics_daily';
    $date = current_time( 'Y-m-d' );

    $sql = "INSERT INTO $table (date, user_id, metric, value) 
            VALUES (%s, %d, %s, %d) 
            ON DUPLICATE KEY UPDATE value = value + %d";
    
    $wpdb->query( $wpdb->prepare( $sql, $date, $user_id, $metric, $count, $count ) );
}

/**
 * Log a Raw Event
 */
function iarf_log_event( $user_id, $type, $ref_id = 0, $meta = [] ) {
    if ( iarf_is_user_excluded( $user_id ) ) return;

    global $wpdb;
    $table = $wpdb->prefix . 'iarf_analytics_events';
    
    $wpdb->insert( $table, [
        'user_id'      => $user_id,
        'event_type'   => $type,
        'reference_id' => $ref_id,
        'meta'         => !empty($meta) ? json_encode($meta) : null,
        'created_at'   => current_time( 'mysql' )
    ]);
}

/**
 * Check if a user is excluded from analytics
 */
function iarf_is_user_excluded( $user_id ) {
    $excluded_ids = get_option( 'iarf_analytics_excluded_users', [] );
    return is_array($excluded_ids) && in_array( $user_id, $excluded_ids );
}

/**
 * NEW: Record Search Term efficiently
 */
function iarf_record_search_term( $term ) {
    global $wpdb;
    
    // Normalize: lowercase, trim, max 100 chars
    $term = mb_substr( trim( mb_strtolower( $term ) ), 0, 100 );
    if ( empty( $term ) ) return;

    $table = $wpdb->prefix . 'iarf_analytics_search';
    $date = current_time( 'Y-m-d' );

    // Upsert: Insert 1, or increment if exists for today
    $sql = "INSERT INTO $table (date, term, count) 
            VALUES (%s, %s, 1) 
            ON DUPLICATE KEY UPDATE count = count + 1";
            
    $wpdb->query( $wpdb->prepare( $sql, $date, $term ) );
    
    // Clear overview caches as search stats are part of the overview response
}

/** Delete old rows in bounded batches; safe to interrupt and repeat. */
function iarf_analytics_delete_old_rows( $table, $column, $cutoff, $batch_size = 1000, $max_batches = 100 ) {
    global $wpdb;
    $batch_size = max( 1, (int) $batch_size );
    $max_batches = max( 1, (int) $max_batches );
    for ( $batch = 0; $batch < $max_batches; $batch++ ) {
        $deleted = $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$table} WHERE {$column} < %s LIMIT %d",
            $cutoff,
            $batch_size
        ) );
        if ( false === $deleted ) return false;
        if ( (int) $deleted < $batch_size ) return true;
    }
    return true;
}

/**
 * Fold per-member daily rows older than the cutoff into user_id 0 totals.
 * Each batch adds totals and deletes the folded rows in one transaction, so an
 * interruption or repeat never loses or double-counts a row.
 */
function iarf_analytics_fold_daily_rows( $cutoff, $batch_size = 500, $max_batches = 100 ) {
    global $wpdb;
    $table = $wpdb->prefix . 'iarf_analytics_daily';
    $batch_size = max( 1, (int) $batch_size );
    $max_batches = max( 1, (int) $max_batches );
    for ( $batch = 0; $batch < $max_batches; $batch++ ) {
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) return false;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, date, metric, value FROM {$table}
             WHERE date < %s AND user_id > 0
             ORDER BY id ASC LIMIT %d FOR UPDATE",
            $cutoff,
            $batch_size
        ), ARRAY_A );
        if ( ! is_array( $rows ) ) {
            $wpdb->query( 'ROLLBACK' );
            return false;
        }
        if ( ! $rows ) {
            $wpdb->query( 'COMMIT' );
            return true;
        }
        $totals = [];
        $ids = [];
        foreach ( $rows as $row ) {
            $id = (int) ( $row['id'] ?? 0 );
            if ( $id <= 0 ) continue;
            $ids[] = $id;
            $date = (string) ( $row['date'] ?? '' );
            $metric = (string) ( $row['metric'] ?? '' );
            if ( $date === '' || $metric === '' ) continue;
            $key = $date . "\0" . $metric;
            if ( ! isset( $totals[ $key ] ) ) $totals[ $key ] = [ 'date' => $date, 'metric' => $metric, 'value' => 0 ];
            $totals[ $key ]['value'] += (int) ( $row['value'] ?? 0 );
        }
        $failed = false;
        foreach ( $totals as $total ) {
            $upsert = $wpdb->prepare(
                "INSERT INTO {$table} (date, user_id, metric, value)
                 VALUES (%s, 0, %s, %d)
                 ON DUPLICATE KEY UPDATE value = value + VALUES(value)",
                $total['date'],
                $total['metric'],
                $total['value']
            );
            if ( false === $wpdb->query( $upsert ) ) {
                $failed = true;
                break;
            }
        }
        if ( ! $failed && $ids ) {
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $failed = false === $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$table} WHERE id IN ({$placeholders}) AND user_id > 0",
                ...$ids
            ) );
        }
        if ( $failed || false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            return false;
        }
        if ( count( $rows ) < $batch_size ) return true;
    }
    return true;
}

/**
 * Pruning Cron Job
 */
add_action( 'iarf_analytics_prune_cron', function() {
    global $wpdb;
    $events_table = $wpdb->prefix . 'iarf_analytics_events';
    $retention_days = iarf_analytics_get_raw_retention_days();
    iarf_analytics_delete_old_rows(
        $events_table,
        'created_at',
        iarf_analytics_days_ago_datetime( $retention_days ),
        1000
    );

    $cutoff_date = iarf_analytics_months_ago_date( 13 );
    iarf_analytics_fold_daily_rows( $cutoff_date );
    iarf_analytics_delete_old_rows( $wpdb->prefix . 'iarf_analytics_search', 'date', $cutoff_date, 1000 );

    if ( class_exists( 'IARF_LMS_Learning_Repository' ) && method_exists( 'IARF_LMS_Learning_Repository', 'prune_expired_events' ) ) {
        IARF_LMS_Learning_Repository::prune_expired_events();
    }
});

add_action( 'init', function() {
    if ( ! wp_next_scheduled( 'iarf_analytics_prune_cron' ) ) {
        wp_schedule_event( time(), 'daily', 'iarf_analytics_prune_cron' );
    }
});

/**
 * Purge all analytics data (Testing Tool)
 */
function iarf_analytics_purge_all() {
    global $wpdb;
    foreach ( [ 'events', 'daily', 'search' ] as $suffix ) {
        if ( false === $wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}iarf_analytics_{$suffix}" ) ) {
            return new WP_Error(
                'analytics_purge_failed',
                'Analytics data could not be purged.',
                [ 'status' => 500 ]
            );
        }
    }
    if ( class_exists( 'IARF_Audience_Recorder' ) && method_exists( 'IARF_Audience_Recorder', 'purge' ) ) {
        $audience_result = IARF_Audience_Recorder::purge();
        if ( is_wp_error( $audience_result ) ) return $audience_result;
        if ( false === $audience_result ) {
            return new WP_Error(
                'analytics_purge_failed',
                'Analytics data could not be purged.',
                [ 'status' => 500 ]
            );
        }
    }

    if ( ! iarf_analytics_bump_overview_cache_generation() ) {
        return new WP_Error(
            'analytics_cache_invalidation_failed',
            'Analytics data was purged, but cached overview data could not be invalidated.',
            [ 'status' => 500 ]
        );
    }
    return true;
}
