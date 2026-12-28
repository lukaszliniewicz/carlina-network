<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/class-database-transaction-control.php';
require_once __DIR__ . '/class-translation-record.php';

/**
 * Installation is explicit. Read/status paths never execute schema operations.
 *
 * Version 2 adds the queryable record columns. The version history lives in
 * the activity store, which already owns the shared run and batch tables.
 */
final class IARF_Content_Translation_Schema {
    public const VERSION = 2;

    /** Column definitions shared by CREATE, ALTER and verification. */
    private const COLUMNS = [
        'source_kind' => [ 'varchar(32) NOT NULL', 'varchar(32)', false ],
        'source_key' => [ 'varchar(64) NOT NULL', 'varchar(64)', false ],
        'target_language' => [ 'varchar(35) NOT NULL', 'varchar(35)', false ],
        'working_revision' => [ 'bigint unsigned NOT NULL DEFAULT 0', 'bigint unsigned', false ],
        'published_revision' => [ 'bigint unsigned NOT NULL DEFAULT 0', 'bigint unsigned', false ],
        'state_json' => [ 'longtext NOT NULL', 'longtext', false ],
        'updated_at' => [ 'datetime NOT NULL', 'datetime', false ],
        'working_status' => [ 'varchar(16) NULL', 'varchar(16)', true ],
        'working_written_as' => [ 'varchar(6) NULL', 'varchar(6)', true ],
        'working_source_digest' => [ 'char(64) NULL', 'char(64)', true ],
        'has_draft' => [ 'tinyint(1) NOT NULL DEFAULT 0', 'tinyint(1)', false ],
        'live_mode' => [ 'varchar(6) NULL', 'varchar(6)', true ],
        'live_source_digest' => [ 'char(64) NULL', 'char(64)', true ],
        'live_version_id' => [ 'bigint unsigned NULL', 'bigint unsigned', true ],
    ];

    public static function tables( $database = null ): array {
        global $wpdb;
        $database = $database ?? $wpdb;
        return [ 'translations' => $database->prefix . 'iarf_content_translations' ];
    }

    public static function status( $database = null ): array {
        $version = (int) self::option( 'iarf_content_translations_schema_version', 0 );
        // The version history lives in the activity store beside the run journal.
        $current = self::VERSION === $version && self::VERSION === (int) self::option( 'iarf_activity_translations_schema_version', 0 );
        return [ 'ready' => $current, 'enabled' => $current && (bool) get_option( 'iarf_event_translations_enabled', false ), 'schema_version' => $version, 'contract_version' => 'translation/v1' ];
    }

    /** @phpstan-impure Options may change during explicit installation. */
    private static function option( string $name, $default ) { return get_option( $name, $default ); }

    public static function install( $database = null ): true|WP_Error {
        global $wpdb;
        $database = $database ?? $wpdb;
        try {
            if ( false !== ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() ) throw new RuntimeException();
            if ( (int) self::option( 'iarf_content_translations_schema_version', 0 ) > self::VERSION ) throw new RuntimeException();
            self::prepare_schema( $database );
            self::verify_schema( $database );
            if ( null === self::option( 'iarf_event_translations_enabled', null ) ) {
                add_option( 'iarf_event_translations_enabled', false, '', false );
                if ( false !== self::option( 'iarf_event_translations_enabled', null ) && '' !== self::option( 'iarf_event_translations_enabled', null ) && '0' !== self::option( 'iarf_event_translations_enabled', null ) ) throw new RuntimeException();
            }
            update_option( 'iarf_content_translations_schema_version', self::VERSION, false );
            if ( self::VERSION !== (int) self::option( 'iarf_content_translations_schema_version', 0 ) ) throw new RuntimeException();
            return true;
        } catch ( Throwable $error ) {
            return new WP_Error( 'translation_schema_unavailable', 'Translation schema installation was not verified.', [ 'status' => 503 ] );
        }
    }

    /** Add whatever version 2 needs to a store that may already hold version 1. */
    public static function ensure( $database = null ): true|WP_Error {
        global $wpdb;
        $database = $database ?? $wpdb;
        try {
            self::prepare_schema( $database );
            return true;
        } catch ( Throwable $error ) {
            return new WP_Error( 'translation_schema_unavailable', 'Translation schema installation was not verified.', [ 'status' => 503 ] );
        }
    }

    /** Verify the full version 2 table; throws when anything is missing or different. */
    public static function verify_schema( $database = null ): void {
        global $wpdb;
        $database = $database ?? $wpdb;
        $table = self::tables( $database )['translations'];
        $database->last_error = '';
        $engine = $database->get_var( self::prepared( $database, 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', [ $table ] ) );
        if ( 'InnoDB' !== $engine || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        $database->last_error = '';
        $actual = $database->get_results( self::prepared( $database, 'SHOW COLUMNS FROM %i', [ $table ] ), ARRAY_A );
        if ( ! is_array( $actual ) || ! self::clean( $database->last_error ?? null ) || array_column( $actual, 'Field' ) !== array_keys( self::COLUMNS ) ) throw new RuntimeException();
        foreach ( array_values( self::COLUMNS ) as $index => $definition ) {
            $column = $actual[$index];
            $type = preg_replace( '/\b(bigint|int)\(\d+\)/', '$1', strtolower( (string) $column['Type'] ) );
            $null = true === $definition[2] ? 'YES' : 'NO';
            if ( $type !== $definition[1] || $null !== $column['Null'] ) throw new RuntimeException();
        }
        $database->last_error = '';
        $index_rows = $database->get_results( self::prepared( $database, 'SHOW INDEX FROM %i', [ $table ] ), ARRAY_A );
        if ( ! is_array( $index_rows ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        $actual_keys = [];
        foreach ( $index_rows as $key ) {
            if ( null !== $key['Sub_part'] ) throw new RuntimeException();
            $name = (string) $key['Key_name'];
            if ( isset( $actual_keys[$name] ) && $actual_keys[$name]['unique'] !== ( 0 === (int) $key['Non_unique'] ) ) throw new RuntimeException();
            $actual_keys[$name]['unique'] = 0 === (int) $key['Non_unique'];
            $actual_keys[$name]['columns'][(int) $key['Seq_in_index']] = (string) $key['Column_name'];
        }
        foreach ( $actual_keys as &$key_columns ) { ksort( $key_columns['columns'], SORT_NUMERIC ); $key_columns['columns'] = array_values( $key_columns['columns'] ); }
        unset( $key_columns );
        ksort( $actual_keys );
        $expected = [ 'PRIMARY' => [ 'unique' => true, 'columns' => [ 'source_kind', 'source_key', 'target_language' ] ], 'queue' => [ 'unique' => false, 'columns' => [ 'target_language', 'live_mode', 'has_draft' ] ] ];
        ksort( $expected );
        if ( $actual_keys !== $expected ) throw new RuntimeException();
    }

    private static function prepare_schema( $database ): void {
        $table = self::tables( $database )['translations'];
        $parts = [];
        foreach ( self::COLUMNS as $name => $definition ) $parts[] = $name . ' ' . $definition[0];
        // The identifier is product-local; the schema body is a fixed literal.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed developer-owned schema, never request data.
        $sql = self::prepared( $database, 'CREATE TABLE IF NOT EXISTS %i (' . implode( ',', $parts ) . ',PRIMARY KEY (source_kind,source_key,target_language),KEY queue (target_language,live_mode,has_draft)) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin', [ $table ] );
        $result = $database->query( $sql );
        if ( ( true !== $result && ( ! is_int( $result ) || $result < 0 ) ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        foreach ( self::COLUMNS as $name => $definition ) {
            $database->last_error = '';
            $present = $database->get_var( self::prepared( $database, 'SHOW COLUMNS FROM %i LIKE %s', [ $table, $name ] ) );
            if ( ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
            if ( null !== $present ) continue;
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed developer-owned schema, never request data.
            $alter = self::prepared( $database, 'ALTER TABLE %i ADD COLUMN ' . $name . ' ' . $definition[0], [ $table ] );
            $altered = $database->query( $alter );
            if ( ( true !== $altered && ( ! is_int( $altered ) || $altered < 0 ) ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        }
        $database->last_error = '';
        $rows = $database->get_results( self::prepared( $database, 'SHOW INDEX FROM %i', [ $table ] ), ARRAY_A );
        if ( ! is_array( $rows ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        foreach ( $rows as $row ) if ( is_array( $row ) && 'queue' === ( $row['Key_name'] ?? null ) ) return;
        $alter = self::prepared( $database, 'ALTER TABLE %i ADD KEY queue (target_language,live_mode,has_draft)', [ $table ] );
        $altered = $database->query( $alter );
        if ( ( true !== $altered && ( ! is_int( $altered ) || $altered < 0 ) ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
    }

    /** @phpstan-impure Clears diagnostics before preparing checked explicit DDL. */
    private static function prepared( $database, string $format, array $params ): string {
        $database->last_error = '';
        $sql = $database->prepare( $format, ...$params );
        if ( ! is_string( $sql ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        return $sql;
    }

    private static function clean( $diagnostic ): bool {
        return is_string( $diagnostic ) && '' === $diagnostic;
    }
}
