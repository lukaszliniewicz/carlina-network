<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Version-gated, additive schema for email suppression and unsubscribe
 * capabilities.  Installation is version-gated and only records readiness
 * after both tables verify successfully.
 */
final class IARF_Email_Schema {
    const VERSION = '1.0.0';
    const OPTION = 'iarf_email_schema_version';
    const AUTO_BOOTSTRAP_CONSTANT = 'IARF_EMAIL_SCHEMA_AUTO_BOOTSTRAP';
    const MANAGED_CONSTANT = 'IARF_EMAIL_SCHEMA_MANAGED';

    /**
     * The schema contract is intentionally kept here, next to the additive
     * installer, so operational tooling can verify it without exposing rows.
     * Values are names only; no data is returned by these helpers.
     */
    public static function contract( $wpdb = null ) {
        return [
            self::suppression_table( $wpdb ) => [
                'columns' => [
                    'id', 'email_hash', 'user_id', 'scope', 'reason', 'source',
                    'provider_event_id', 'active_at', 'revoked_at', 'created_at', 'updated_at',
                ],
                'indexes' => [ 'PRIMARY', 'email_hash_active', 'scope_active', 'provider_event_unique', 'user_id_active' ],
                'unique_indexes' => [ 'PRIMARY', 'provider_event_unique' ],
            ],
            self::token_table( $wpdb ) => [
                'columns' => [
                    'id', 'token_hash', 'email_hash', 'user_id', 'stream', 'scope',
                    'expires_at', 'consumed_at', 'consumed_result', 'message_identity', 'created_at',
                ],
                'indexes' => [ 'PRIMARY', 'token_hash', 'email_hash_stream', 'expiry_consumed' ],
                'unique_indexes' => [ 'PRIMARY', 'token_hash' ],
            ],
        ];
    }

    /**
     * Read-only schema inspection. The report contains table, column and
     * index names only; it deliberately never selects suppression/token rows.
     */
    public static function inspect( $wpdb = null ) {
        $wpdb = $wpdb ?: ( $GLOBALS['wpdb'] ?? null );
        $contract = self::contract( $wpdb );
        $report = [
            'version' => self::VERSION,
            'option_version' => function_exists( 'get_option' ) ? (string) get_option( self::OPTION, '' ) : '',
            'database_available' => false,
            'schema_ready' => false,
            'tables' => [],
            'query_error' => false,
        ];
        if ( ! $wpdb || ! method_exists( $wpdb, 'get_var' ) ) return $report;
        $report['database_available'] = true;

        foreach ( $contract as $table => $requirements ) {
            $table_report = [
                'exists' => false,
                'columns' => [],
                'indexes' => [],
                'required_columns' => array_values( $requirements['columns'] ),
                'required_indexes' => array_values( $requirements['indexes'] ),
                'required_unique_indexes' => array_values( $requirements['unique_indexes'] ),
                'ready' => false,
            ];
            $like = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : addcslashes( $table, '_%\\' );
            $found = $wpdb->get_var( method_exists( $wpdb, 'prepare' ) ? $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) : "SHOW TABLES LIKE '{$like}'" );
            if ( self::db_error( $wpdb ) ) {
                $report['query_error'] = true;
                $report['tables'][ $table ] = $table_report;
                continue;
            }
            $table_report['exists'] = (string) $found === (string) $table;
            if ( $table_report['exists'] && method_exists( $wpdb, 'get_results' ) ) {
                $columns = $wpdb->get_results( "SHOW COLUMNS FROM {$table}" );
                if ( false === $columns || self::db_error( $wpdb ) ) {
                    $report['query_error'] = true;
                    $report['tables'][ $table ] = $table_report;
                    continue;
                }
                foreach ( (array) $columns as $column ) {
                    $name = is_object( $column ) ? (string) ( $column->Field ?? '' ) : (string) ( $column['Field'] ?? '' );
                    if ( '' !== $name ) $table_report['columns'][] = $name;
                }
                $indexes = $wpdb->get_results( "SHOW INDEX FROM {$table}" );
                if ( false === $indexes || self::db_error( $wpdb ) ) {
                    $report['query_error'] = true;
                    $report['tables'][ $table ] = $table_report;
                    continue;
                }
                foreach ( (array) $indexes as $index ) {
                    $name = is_object( $index ) ? (string) ( $index->Key_name ?? '' ) : (string) ( $index['Key_name'] ?? '' );
                    if ( '' !== $name ) $table_report['indexes'][ $name ] = [
                        'unique' => 0 === (int) ( is_object( $index ) ? ( $index->Non_unique ?? 1 ) : ( $index['Non_unique'] ?? 1 ) ),
                    ];
                }
            }
            $table_report['columns'] = array_values( array_unique( $table_report['columns'] ) );
            $unique_indexes_ready = true;
            foreach ( $requirements['unique_indexes'] as $unique_index ) {
                if ( empty( $table_report['indexes'][ $unique_index ]['unique'] ) ) {
                    $unique_indexes_ready = false;
                    break;
                }
            }
            $table_report['ready'] = $table_report['exists']
                && ! array_diff( $table_report['required_columns'], $table_report['columns'] )
                && ! array_diff( $table_report['required_indexes'], array_keys( $table_report['indexes'] ) )
                && $unique_indexes_ready;
            $report['tables'][ $table ] = $table_report;
        }
        // Keep structural readiness separate from the version option. During
        // installation the option must not be trusted (or required) until the
        // complete additive contract has been verified. The option-dependent
        // `schema_ready` flag remains the diagnostic/application readiness
        // result exposed by this deep inspection path.
        $report['structural_ready'] = ! $report['query_error']
            && ! empty( $report['database_available'] )
            && count( $report['tables'] ) === count( $contract )
            && ! in_array( false, array_column( $report['tables'], 'ready' ), true );
        $report['schema_ready'] = ! empty( $report['structural_ready'] )
            && $report['option_version'] === self::VERSION;
        return $report;
    }

    public static function suppression_table( $wpdb = null ) {
        $wpdb = $wpdb ?: ( $GLOBALS['wpdb'] ?? null );
        return $wpdb && isset( $wpdb->prefix ) ? $wpdb->prefix . 'iarf_email_suppressions' : 'iarf_email_suppressions';
    }

    public static function token_table( $wpdb = null ) {
        $wpdb = $wpdb ?: ( $GLOBALS['wpdb'] ?? null );
        return $wpdb && isset( $wpdb->prefix ) ? $wpdb->prefix . 'iarf_email_unsubscribe_tokens' : 'iarf_email_unsubscribe_tokens';
    }

    public static function is_ready( $wpdb = null ) {
        $wpdb = $wpdb ?: ( $GLOBALS['wpdb'] ?? null );
        if ( ! $wpdb || ! method_exists( $wpdb, 'get_var' ) || ! function_exists( 'get_option' ) ) return false;
        // The option is written only after apply() verifies both tables. A
        // normal request can therefore use it as the readiness fast path;
        // actual application reads still fail closed on a DB error.
        return get_option( self::OPTION ) === self::VERSION;
    }

    /**
     * Runtime bootstrap is opt-in and is never available to WP-CLI. Managed
     * deployments must apply migrations explicitly with the CLI command after
     * their backup/preflight gate. An open-source installation can opt in
     * by defining IARF_EMAIL_SCHEMA_AUTO_BOOTSTRAP=true while explicitly
     * keeping IARF_EMAIL_SCHEMA_MANAGED false (or undefined).
     */
    public static function maybe_bootstrap( $wpdb = null ) {
        if ( ! self::runtime_bootstrap_enabled() ) return false;
        return self::apply( $wpdb );
    }

    public static function runtime_bootstrap_enabled() {
        if ( defined( 'WP_CLI' ) && WP_CLI ) return false;
        if ( defined( self::MANAGED_CONSTANT ) && (bool) constant( self::MANAGED_CONSTANT ) ) return false;
        return defined( self::AUTO_BOOTSTRAP_CONSTANT )
            && (bool) constant( self::AUTO_BOOTSTRAP_CONSTANT );
    }

    /**
     * Explicitly apply or upgrade both tables and only mark the version after
     * verifying the complete table contract. dbDelta is intentionally used for
     * additive upgrades, matching the other plugin schema installers.
     *
     * This is the only schema mutation entry point. Read-only callers must use
     * inspect(); ordinary plugin bootstrap uses maybe_bootstrap(), which is
     * disabled unless an installation explicitly opts into local bootstrap.
     */
    public static function apply( $wpdb = null ) {
        $wpdb = $wpdb ?: ( $GLOBALS['wpdb'] ?? null );
        if ( ! $wpdb || ! method_exists( $wpdb, 'get_charset_collate' ) ) return false;
        if ( function_exists( 'get_option' ) && get_option( self::OPTION ) === self::VERSION ) {
            // The version option is the deliberately cheap ordinary-request
            // readiness gate. Deep structural verification belongs to the
            // explicit CLI/admin inspection path; repeating SHOW TABLES,
            // SHOW COLUMNS, and SHOW INDEX on every init defeats the purpose
            // of the version gate and adds avoidable metadata load.
            return true;
        }

        if ( defined( 'ABSPATH' ) ) {
            $upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
            if ( is_readable( $upgrade ) ) require_once $upgrade;
        }
        if ( ! function_exists( 'dbDelta' ) ) return false;

        $charset_collate = $wpdb->get_charset_collate();
        $suppression = self::suppression_table( $wpdb );
        $tokens = self::token_table( $wpdb );
        $suppression_sql = "CREATE TABLE {$suppression} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            email_hash char(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            scope varchar(64) NOT NULL,
            reason varchar(32) NOT NULL,
            source varchar(32) NOT NULL,
            provider_event_id varchar(191) DEFAULT NULL,
            active_at datetime NOT NULL,
            revoked_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY email_hash_active (email_hash, revoked_at),
            KEY scope_active (scope, revoked_at),
            UNIQUE KEY provider_event_unique (provider_event_id),
            KEY user_id_active (user_id, revoked_at)
        ) {$charset_collate};";
        $token_sql = "CREATE TABLE {$tokens} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            token_hash char(64) NOT NULL,
            email_hash char(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            stream varchar(64) NOT NULL,
            scope varchar(64) NOT NULL,
            expires_at datetime NOT NULL,
            consumed_at datetime DEFAULT NULL,
            consumed_result varchar(32) NOT NULL DEFAULT '',
            message_identity varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY email_hash_stream (email_hash, stream),
            KEY expiry_consumed (expires_at, consumed_at)
        ) {$charset_collate};";

        dbDelta( $suppression_sql );
        dbDelta( $token_sql );

        // Verify every required table, column, index, and unique constraint
        // before recording readiness. `inspect()` exposes `structural_ready`
        // specifically so this migration-time check does not require the
        // readiness option that is only written after this check succeeds.
        $verification = self::inspect( $wpdb );
        if ( empty( $verification['structural_ready'] ) ) {
            if ( function_exists( 'error_log' ) ) error_log( 'iarf-network: email schema installation failed structural verification.' );
            return false;
        }

        if ( ! function_exists( 'update_option' ) || ! update_option( self::OPTION, self::VERSION, false ) ) {
            if ( function_exists( 'error_log' ) ) error_log( 'iarf-network: email schema installation failed to record readiness.' );
            return false;
        }
        return true;
    }

    private static function db_error( $wpdb ) {
        return isset( $wpdb->last_error ) && '' !== trim( (string) $wpdb->last_error );
    }
}
