<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/class-database-transaction-control.php';
require_once __DIR__ . '/class-translation-record.php';

/**
 * Installation is explicit. Read/status paths never execute schema operations.
 *
 * Version 2 adds the queryable record columns and the append-only version
 * history, which this store owns beside the shared run and batch tables.
 */
final class IARF_Activity_Translation_Schema {
    public const VERSION = 2;

    /** Stamped once the suggestions table is known to exist, so readiness stops probing for it (see suggestions_ready()). */
    public const SUGGESTIONS_STAMP_OPTION = 'iarf_translation_suggestions_schema_version';

    /** Column definitions shared by CREATE, ALTER and verification. */
    private const TRANSLATION_COLUMNS = [
        'activity_id' => [ 'bigint unsigned NOT NULL', 'bigint unsigned', false ],
        'target_language' => [ 'varchar(35) NOT NULL', 'varchar(35)', false ],
        'working_revision' => [ 'bigint unsigned NOT NULL DEFAULT 0', 'bigint unsigned', false ],
        'active_revision' => [ 'bigint unsigned NOT NULL DEFAULT 0', 'bigint unsigned', false ],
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

    private const VERSION_COLUMNS = [
        'id' => [ 'bigint unsigned NOT NULL AUTO_INCREMENT', 'bigint unsigned', false ],
        'source_kind' => [ 'varchar(32) NOT NULL', 'varchar(32)', false ],
        'source_key' => [ 'varchar(64) NOT NULL', 'varchar(64)', false ],
        'target_language' => [ 'varchar(35) NOT NULL', 'varchar(35)', false ],
        'title' => [ 'text NULL', 'text', true ],
        'html' => [ 'longtext NOT NULL', 'longtext', false ],
        'unit_hashes' => [ 'text NULL', 'text', true ],
        'source_hash' => [ 'char(64) NOT NULL', 'char(64)', false ],
        'mode' => [ 'varchar(10) NOT NULL', 'varchar(10)', false ],
        'written_by' => [ 'bigint unsigned NULL', 'bigint unsigned', true ],
        'accepted_by' => [ 'bigint unsigned NULL', 'bigint unsigned', true ],
        'accepted_at' => [ 'datetime NULL', 'datetime', true ],
        'accepted_via' => [ 'varchar(6) NULL', 'varchar(6)', true ],
        'published_by' => [ 'bigint unsigned NULL', 'bigint unsigned', true ],
        'published_at' => [ 'datetime NOT NULL', 'datetime', false ],
        'replaced_at' => [ 'datetime NULL', 'datetime', true ],
        'machine_check' => [ 'longtext NULL', 'longtext', true ],
        'worker' => [ 'varchar(80) NULL', 'varchar(80)', true ],
    ];

    private const RUN_COLUMNS = [
        'id' => [ 'char(36) NOT NULL', 'char(36)', false ],
        'actor_id' => [ 'bigint unsigned NOT NULL', 'bigint unsigned', false ],
        'resource_key' => [ 'varchar(191) NOT NULL', 'varchar(191)', false ],
        'start_key' => [ 'char(64) NOT NULL', 'char(64)', false ],
        'request_hash' => [ 'char(64) NOT NULL', 'char(64)', false ],
        'revision' => [ 'bigint unsigned NOT NULL DEFAULT 0', 'bigint unsigned', false ],
        'state_json' => [ 'longtext NOT NULL', 'longtext', false ],
        'created_at' => [ 'datetime NOT NULL', 'datetime', false ],
        'updated_at' => [ 'datetime NOT NULL', 'datetime', false ],
    ];

    /**
     * Readers' suggestions (review contract section 7.6), owned beside the
     * shared versions table: one row per person per passage, keyed by the
     * store kind and key the versions table uses, so both stores' items are
     * counted by one queue. The content store's exact-column check is
     * untouched.
     */
    private const SUGGESTION_COLUMNS = [
        'id' => [ 'bigint unsigned NOT NULL AUTO_INCREMENT', 'bigint unsigned', false ],
        'source_kind' => [ 'varchar(32) NOT NULL', 'varchar(32)', false ],
        'source_key' => [ 'varchar(64) NOT NULL', 'varchar(64)', false ],
        'target_language' => [ 'varchar(35) NOT NULL', 'varchar(35)', false ],
        'passage_key' => [ 'varchar(191) NOT NULL', 'varchar(191)', false ],
        'fingerprint' => [ 'char(64) NOT NULL', 'char(64)', false ],
        'text' => [ 'longtext NOT NULL', 'longtext', false ],
        'text_hash' => [ 'char(64) NOT NULL', 'char(64)', false ],
        'note' => [ 'text NOT NULL', 'text', false ],
        'state' => [ "varchar(10) NOT NULL DEFAULT 'open'", 'varchar(10)', false ],
        'base_text' => [ 'longtext NULL', 'longtext', true ],
        'suggested_by' => [ 'bigint unsigned NOT NULL', 'bigint unsigned', false ],
        'by_via' => [ "varchar(6) NOT NULL DEFAULT 'person'", 'varchar(6)', false ],
        'created_at' => [ 'datetime NOT NULL', 'datetime', false ],
        'decided_by' => [ 'bigint unsigned NULL', 'bigint unsigned', true ],
        'decided_via' => [ 'varchar(6) NULL', 'varchar(6)', true ],
        'decided_at' => [ 'datetime NULL', 'datetime', true ],
        'decided_note' => [ 'text NULL', 'text', true ],
    ];

    private const BATCH_COLUMNS = [
        'id' => [ 'char(36) NOT NULL', 'char(36)', false ],
        'run_id' => [ 'char(36) NOT NULL', 'char(36)', false ],
        'ordinal' => [ 'int unsigned NOT NULL', 'int unsigned', false ],
        'state_json' => [ 'longtext NOT NULL', 'longtext', false ],
        'updated_at' => [ 'datetime NOT NULL', 'datetime', false ],
    ];

    public static function tables( $database = null ): array {
        global $wpdb;
        $database = $database ?? $wpdb;
        return [ 'translations' => $database->prefix . 'iarf_activity_translations', 'runs' => $database->prefix . 'iarf_translation_runs', 'batches' => $database->prefix . 'iarf_translation_batches', 'versions' => $database->prefix . IARF_Translation_Record::VERSIONS, 'suggestions' => $database->prefix . 'iarf_translation_suggestions' ];
    }

    public static function status( $database = null ): array {
        $version = (int) self::option( 'iarf_activity_translations_schema_version', 0 );
        $ready = self::VERSION === $version;
        return [ 'ready' => $ready, 'enabled' => $ready && (bool) get_option( 'iarf_activity_translations_enabled', false ), 'schema_version' => $version, 'contract_version' => 'translation/v1' ];
    }

    /**
     * Whether the suggestions table is there. The version option alone does
     * not know it: the table joined the activity schema after version 2 was
     * stamped. Once seen, a stamp option records it, so later calls read the
     * option (WordPress caches it for the request) instead of probing the
     * schema on every request; a site with no stamp is probed once, the
     * answer stamped, and a missing table is never stamped.
     *
     * @phpstan-impure Reads the schema and may stamp the option.
     */
    public static function suggestions_ready( $database = null ): bool {
        if ( function_exists( 'get_option' ) && get_option( self::SUGGESTIONS_STAMP_OPTION, false ) ) return true;
        global $wpdb;
        $database = $database ?? $wpdb;
        if ( ! is_object( $database ) || ! isset( $database->prefix ) ) return false;
        $table = self::tables( $database )['suggestions'];
        try {
            $database->last_error = '';
            $found = $database->get_var( self::prepared( $database, 'SHOW TABLES LIKE %s', [ $table ] ) );
        } catch ( Throwable $error ) {
            return false;
        }
        if ( $found !== $table || ! self::clean( $database->last_error ?? null ) ) return false;
        self::stamp_suggestions_present();
        return true;
    }

    /** Record that the suggestions table exists (idempotent; an install or upgrade writes it once). */
    public static function stamp_suggestions_present(): void {
        if ( function_exists( 'get_option' ) && function_exists( 'update_option' ) && ! get_option( self::SUGGESTIONS_STAMP_OPTION, false ) ) {
            update_option( self::SUGGESTIONS_STAMP_OPTION, 1, false );
        }
    }

    /** @phpstan-impure Options may change during explicit installation. */
    private static function option( string $name, $default ) { return get_option( $name, $default ); }

    public static function install( $database = null ): true|WP_Error {
        global $wpdb;
        $database = $database ?? $wpdb;
        try {
            if ( false !== ( new IARF_Database_Transaction_Control( $database ) )->transaction_state() ) throw new RuntimeException();
            if ( (int) self::option( 'iarf_activity_translations_schema_version', 0 ) > self::VERSION ) throw new RuntimeException();
            self::prepare_schema( $database );
            self::verify_schema( $database );
            if ( null === self::option( 'iarf_activity_translations_enabled', null ) ) {
                add_option( 'iarf_activity_translations_enabled', false, '', false );
                if ( false !== self::option( 'iarf_activity_translations_enabled', null ) && '' !== self::option( 'iarf_activity_translations_enabled', null ) && '0' !== self::option( 'iarf_activity_translations_enabled', null ) ) throw new RuntimeException();
            }
            update_option( 'iarf_activity_translations_schema_version', self::VERSION, false );
            if ( self::VERSION !== (int) self::option( 'iarf_activity_translations_schema_version', 0 ) ) throw new RuntimeException();
            self::stamp_suggestions_present();
            return true;
        } catch ( Throwable $error ) {
            return new WP_Error( 'translation_schema_unavailable', 'Translation schema installation was not verified.', [ 'status' => 503 ] );
        }
    }

    /**
     * Add whatever version 2 needs to a store that may already hold version 1.
     * Called by the upgrade before the backfill; it never writes an option.
     */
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

    /** Verify the full version 2 schema; throws when anything is missing or different. */
    public static function verify_schema( $database = null ): void {
        global $wpdb;
        $database = $database ?? $wpdb;
        $tables = self::tables( $database );
        self::assert_table( $database, $tables['translations'], self::TRANSLATION_COLUMNS, [ 'PRIMARY' => [ 'unique' => true, 'columns' => [ 'activity_id', 'target_language' ] ], 'queue' => [ 'unique' => false, 'columns' => [ 'target_language', 'live_mode', 'has_draft' ] ] ] );
        self::assert_table( $database, $tables['runs'], self::RUN_COLUMNS, [ 'PRIMARY' => [ 'unique' => true, 'columns' => [ 'id' ] ], 'actor_resource_start' => [ 'unique' => true, 'columns' => [ 'actor_id', 'resource_key', 'start_key' ] ] ] );
        self::assert_table( $database, $tables['batches'], self::BATCH_COLUMNS, [ 'PRIMARY' => [ 'unique' => true, 'columns' => [ 'id' ] ], 'run_ordinal' => [ 'unique' => true, 'columns' => [ 'run_id', 'ordinal' ] ] ] );
        self::assert_table( $database, $tables['versions'], self::VERSION_COLUMNS, [ 'PRIMARY' => [ 'unique' => true, 'columns' => [ 'id' ] ], 'item' => [ 'unique' => false, 'columns' => [ 'source_kind', 'source_key', 'target_language', 'id' ] ] ] );
        self::assert_table( $database, $tables['suggestions'], self::SUGGESTION_COLUMNS, [ 'PRIMARY' => [ 'unique' => true, 'columns' => [ 'id' ] ], 'queue' => [ 'unique' => false, 'columns' => [ 'target_language', 'state', 'source_kind', 'source_key' ] ], 'person_hour' => [ 'unique' => false, 'columns' => [ 'suggested_by', 'created_at' ] ], 'person_passage' => [ 'unique' => false, 'columns' => [ 'suggested_by', 'source_kind', 'source_key', 'target_language', 'passage_key', 'state', 'text_hash' ] ] ] );
    }

    private static function prepare_schema( $database ): void {
        $tables = self::tables( $database );
        self::create( $database, $tables['translations'], self::body( self::TRANSLATION_COLUMNS ), 'PRIMARY KEY (activity_id,target_language),KEY queue (target_language,live_mode,has_draft)' );
        self::add_missing_columns( $database, $tables['translations'], self::TRANSLATION_COLUMNS );
        self::add_missing_key( $database, $tables['translations'], 'queue', 'target_language,live_mode,has_draft' );
        self::create( $database, $tables['runs'], self::body( self::RUN_COLUMNS ), 'PRIMARY KEY (id),UNIQUE KEY actor_resource_start (actor_id,resource_key,start_key)' );
        self::create( $database, $tables['batches'], self::body( self::BATCH_COLUMNS ), 'PRIMARY KEY (id),UNIQUE KEY run_ordinal (run_id,ordinal)' );
        self::create( $database, $tables['versions'], self::body( self::VERSION_COLUMNS ), 'PRIMARY KEY (id),KEY item (source_kind,source_key,target_language,id)' );
        self::add_missing_columns( $database, $tables['versions'], self::VERSION_COLUMNS );
        self::add_missing_key( $database, $tables['versions'], 'item', 'source_kind,source_key,target_language,id' );
        self::create( $database, $tables['suggestions'], self::body( self::SUGGESTION_COLUMNS ), 'PRIMARY KEY (id),KEY queue (target_language,state,source_kind,source_key),KEY person_hour (suggested_by,created_at),KEY person_passage (suggested_by,source_kind,source_key,target_language,passage_key,state,text_hash)' );
        self::add_missing_columns( $database, $tables['suggestions'], self::SUGGESTION_COLUMNS );
        self::add_missing_key( $database, $tables['suggestions'], 'queue', 'target_language,state,source_kind,source_key' );
        self::add_missing_key( $database, $tables['suggestions'], 'person_hour', 'suggested_by,created_at' );
        self::add_missing_key( $database, $tables['suggestions'], 'person_passage', 'suggested_by,source_kind,source_key,target_language,passage_key,state,text_hash' );
    }

    /** @param array<string,array{0:string,1:string,2:bool}> $columns */
    private static function body( array $columns ): string {
        $parts = [];
        foreach ( $columns as $name => $definition ) $parts[] = $name . ' ' . $definition[0];
        return implode( ',', $parts );
    }

    private static function create( $database, string $table, string $body, string $keys ): void {
        // The identifier is product-local; the schema body is a fixed literal.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed developer-owned schema, never request data.
        $sql = self::prepared( $database, 'CREATE TABLE IF NOT EXISTS %i (' . $body . ',' . $keys . ') ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin', [ $table ] );
        $result = $database->query( $sql );
        // wpdb returns mysqli's boolean true for successful DDL.
        if ( ( true !== $result && ( ! is_int( $result ) || $result < 0 ) ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
    }

    /** @param array<string,array{0:string,1:string,2:bool}> $columns */
    private static function add_missing_columns( $database, string $table, array $columns ): void {
        foreach ( $columns as $name => $definition ) {
            $database->last_error = '';
            $present = $database->get_var( self::prepared( $database, 'SHOW COLUMNS FROM %i LIKE %s', [ $table, $name ] ) );
            if ( ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
            if ( null !== $present ) continue;
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed developer-owned schema, never request data.
            $sql = self::prepared( $database, 'ALTER TABLE %i ADD COLUMN ' . $name . ' ' . $definition[0], [ $table ] );
            $result = $database->query( $sql );
            if ( ( true !== $result && ( ! is_int( $result ) || $result < 0 ) ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        }
    }

    private static function add_missing_key( $database, string $table, string $name, string $columns ): void {
        $database->last_error = '';
        $rows = $database->get_results( self::prepared( $database, 'SHOW INDEX FROM %i', [ $table ] ), ARRAY_A );
        if ( ! is_array( $rows ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        foreach ( $rows as $row ) if ( is_array( $row ) && $name === ( $row['Key_name'] ?? null ) ) return;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed developer-owned schema, never request data.
        $sql = self::prepared( $database, 'ALTER TABLE %i ADD KEY ' . $name . ' (' . $columns . ')', [ $table ] );
        $result = $database->query( $sql );
        if ( ( true !== $result && ( ! is_int( $result ) || $result < 0 ) ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
    }

    /** @param array<string,array{0:string,1:string,2:bool}> $columns @param array<string,array{unique:bool,columns:list<string>}> $keys */
    private static function assert_table( $database, string $table, array $columns, array $keys ): void {
        $database->last_error = '';
        $engine = $database->get_var( self::prepared( $database, 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', [ $table ] ) );
        if ( 'InnoDB' !== $engine || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        $database->last_error = '';
        $actual = $database->get_results( self::prepared( $database, 'SHOW COLUMNS FROM %i', [ $table ] ), ARRAY_A );
        if ( ! is_array( $actual ) || ! self::clean( $database->last_error ?? null ) || array_column( $actual, 'Field' ) !== array_keys( $columns ) ) throw new RuntimeException();
        foreach ( array_values( $columns ) as $index => $definition ) {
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
        $expected = $keys;
        ksort( $expected );
        if ( $actual_keys !== $expected ) throw new RuntimeException();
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
