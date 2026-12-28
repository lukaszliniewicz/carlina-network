<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Meeting creation transaction admission; never owns or ends a caller transaction. */
final class IARF_Meeting_Creation_Transaction {
    public static function assert_ready( array $table_names ): true|WP_Error {
        global $wpdb;
        if ( false !== self::transaction_state( $wpdb ) ) return self::error( 'connection' );
        if ( ! self::tables_are_transactional( $wpdb, $table_names ) ) return self::error( 'engine' );
        return true;
    }

    private static function tables_are_transactional( $wpdb, array $tables ): bool {
        if ( ! $tables || count( $tables ) !== count( array_unique( $tables, SORT_REGULAR ) ) ) return false;
        foreach ( $tables as $table ) {
            if ( ! is_string( $table ) || '' === $table ) return false;
        }
        try {
            $wpdb->last_error = '';
            $placeholders = implode( ', ', array_fill( 0, count( $tables ), '%s' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only literal %s placeholders are interpolated; each table name is bound through prepare.
            $prepared = $wpdb->prepare( "SELECT TABLE_NAME AS table_name, ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})", $tables );
            if ( ! is_string( $prepared ) ) return false;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The fixed metadata SELECT and each table-name value are prepared immediately above.
            $rows = $wpdb->get_results( $prepared );
            if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) || count( $tables ) !== count( $rows ) ) return false;
            $seen = [];
            foreach ( $rows as $row ) {
                if ( ! is_object( $row ) || ! is_string( $row->table_name ?? null ) || ! is_string( $row->table_engine ?? null ) || ! in_array( $row->table_name, $tables, true ) || isset( $seen[$row->table_name] ) || 'innodb' !== strtolower( $row->table_engine ) ) return false;
                $seen[$row->table_name] = true;
            }
            return count( $seen ) === count( $tables );
        } catch ( Throwable $error ) {
            return false;
        }
    }

    /** MySQL savepoint admission probe: true active, false idle, null unknown. */
    private static function transaction_state( $wpdb ): ?bool {
        $previous_suppression = null;
        try {
            $wpdb->last_error = '';
            $autocommit = $wpdb->get_var( 'SELECT @@session.autocommit' );
            if ( ! empty( $wpdb->last_error ) || ! in_array( $autocommit, [ 1, '1' ], true ) ) return null;
            $name = 'iarf_meeting_creation_probe_' . bin2hex( random_bytes( 16 ) );
            $previous_suppression = $wpdb->suppress_errors( true );
            $wpdb->last_error = '';
            $savepoint_sql = $wpdb->prepare( 'SAVEPOINT %i', $name );
            if ( ! is_string( $savepoint_sql ) ) return null;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The generated safe identifier is bound above.
            $saved = $wpdb->query( $savepoint_sql );
            if ( ! is_int( $saved ) || $saved < 0 || ! empty( $wpdb->last_error ) ) return null;
            $wpdb->last_error = '';
            $release_sql = $wpdb->prepare( 'RELEASE SAVEPOINT %i', $name );
            if ( ! is_string( $release_sql ) ) return null;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The same generated identifier is bound above.
            $released = $wpdb->query( $release_sql );
            if ( is_int( $released ) && $released >= 0 && empty( $wpdb->last_error ) ) return true;
            if ( false !== $released && empty( $wpdb->last_error ) ) return null;
            $wpdb->last_error = '';
            $diagnostic = $wpdb->get_row( 'SHOW ERRORS LIMIT 1', ARRAY_A );
            if ( ! empty( $wpdb->last_error ) || ! is_array( $diagnostic ) ) return null;
            return in_array( $diagnostic['Code'] ?? null, [ 1305, '1305' ], true ) ? false : null;
        } catch ( Throwable $error ) {
            return null;
        } finally {
            if ( is_object( $wpdb ) ) $wpdb->last_error = '';
            if ( is_bool( $previous_suppression ) ) {
                try { $wpdb->suppress_errors( $previous_suppression ); } catch ( Throwable $error ) { $wpdb->last_error = ''; }
            }
        }
    }

    private static function error( string $stage ): WP_Error {
        return new WP_Error( 'meeting_draft_transaction_unavailable', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'stage' => $stage ] );
    }
}
