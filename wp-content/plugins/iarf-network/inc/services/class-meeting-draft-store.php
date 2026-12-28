<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-draft-contract.php';

/** SQL persistence for private group meeting drafts. */
final class IARF_Meeting_Draft_Store {
    public const DB_VERSION = '1.0.0';
    public const DB_VERSION_OPTION = 'iarf_meeting_drafts_db_version';
    private const PAYLOAD_SCHEMA_VERSION = 1;

    /** Return the prefixed preparation table name. */
    public static function table(): string {
        global $wpdb;
        return is_object( $wpdb ) && isset( $wpdb->prefix )
            ? (string) $wpdb->prefix . 'iarf_group_meeting_drafts'
            : '';
    }

    /** Install the additive draft table and record readiness only after verification. */
    public static function install_schema(): true|WP_Error {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_charset_collate' ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return self::storage_unavailable();
        }

        if ( function_exists( 'get_option' ) && self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
            return true;
        }

        if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) ) {
            $upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
            if ( is_readable( $upgrade ) ) require_once $upgrade;
        }
        if ( ! function_exists( 'dbDelta' ) ) return self::storage_unavailable();

        try {
            $table = self::table();
            $charset_collate = $wpdb->get_charset_collate();
            $sql = "CREATE TABLE {$table} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                group_id bigint(20) unsigned NOT NULL,
                revision int(10) unsigned NOT NULL DEFAULT 1,
                payload_schema_version int(10) unsigned NOT NULL DEFAULT 1,
                payload_json longtext NOT NULL,
                state varchar(20) NOT NULL DEFAULT 'draft',
                publication_operation_id bigint(20) unsigned DEFAULT NULL,
                published_meeting_id bigint(20) unsigned DEFAULT NULL,
                created_by bigint(20) unsigned NOT NULL,
                updated_by bigint(20) unsigned NOT NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY group_state_updated_id (group_id,state,updated_at,id)
            ) {$charset_collate};";
            dbDelta( $sql );
        } catch ( Throwable $throwable ) {
            return self::storage_unavailable();
        }

        if ( ! self::schema_is_ready( $wpdb, self::table() ) ) return self::storage_unavailable();
        if ( ! function_exists( 'update_option' ) ) return self::storage_unavailable();
        $updated = update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
        if ( ! $updated && ( ! function_exists( 'get_option' ) || self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) ) {
            return self::storage_unavailable();
        }
        return true;
    }

    /** Create one incomplete draft. */
    public function create( int $groupId, int $actorId, array $payload ): array|WP_Error {
        if ( $groupId < 1 ) return self::invalid( '/group_id' );
        if ( $actorId < 1 ) return self::invalid( '/actor_id' );
        $normalized = IARF_Meeting_Draft_Contract::normalize( $payload );
        if ( is_wp_error( $normalized ) ) return $normalized;
        $json = self::encode_payload( $normalized );
        if ( is_wp_error( $json ) ) return $json;

        global $wpdb;
        if ( ! self::database_ready( $wpdb, [ 'insert', 'get_row', 'prepare' ] ) ) return self::storage_unavailable();
        $now = gmdate( 'Y-m-d H:i:s' );
        $data = [
            'group_id' => $groupId,
            'revision' => 1,
            'payload_schema_version' => self::PAYLOAD_SCHEMA_VERSION,
            'payload_json' => $json,
            'state' => 'draft',
            'publication_operation_id' => null,
            'published_meeting_id' => null,
            'created_by' => $actorId,
            'updated_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $wpdb->last_error = '';
        $wpdb->insert_id = 0;
        try {
            $inserted = $wpdb->insert( self::table(), $data, [ '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s' ] );
        } catch ( Throwable $throwable ) {
            $inserted = false;
        }
        $draft_id = self::positive_integer( $wpdb->insert_id ?? null );
        if ( 1 !== $inserted || null === $draft_id || ! empty( $wpdb->last_error ) ) {
            return self::write_error_for_database( $wpdb );
        }

        $record = $this->read_record( $groupId, $draft_id, true );
        if ( is_wp_error( $record ) ) return self::as_write_failure( $record );
        if ( ! self::matches( $record, [
            'group_id' => $groupId,
            'revision' => 1,
            'payload_schema_version' => self::PAYLOAD_SCHEMA_VERSION,
            'payload' => $normalized,
            'state' => 'draft',
            'publication_operation_id' => null,
            'published_meeting_id' => null,
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ] ) ) {
            return self::write_failed();
        }
        return $record;
    }

    /** Read one draft within its group scope. */
    public function get( int $groupId, int $draftId ): array|WP_Error {
        if ( $groupId < 1 || $draftId < 1 ) return self::not_found();
        return $this->read_record( $groupId, $draftId );
    }

    /** Read one bounded page of editable or currently publishing drafts. */
    public function page( int $groupId, int $page = 1, int $perPage = 25 ): array|WP_Error {
        if ( $groupId < 1 ) return self::invalid( '/group_id' );
        $page = max( 1, $page );
        $perPage = max( 1, min( 100, $perPage ) );
        if ( $page > intdiv( PHP_INT_MAX, $perPage ) ) return self::invalid( '/page' );
        $offset = ( $page - 1 ) * $perPage;

        global $wpdb;
        if ( ! self::database_ready( $wpdb, [ 'get_results', 'prepare' ] ) ) return self::storage_unavailable();
        $wpdb->last_error = '';
        try {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM %i WHERE group_id = %d AND state IN ('draft','publishing') ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d",
                self::table(),
                $groupId,
                $perPage + 1,
                $offset
            ) );
        } catch ( Throwable $throwable ) {
            return self::storage_unavailable();
        }
        if ( ! empty( $wpdb->last_error ) ) return self::database_read_error( $wpdb );
        if ( ! is_array( $rows ) ) return self::write_failed();

        $has_more = count( $rows ) > $perPage;
        if ( $has_more ) $rows = array_slice( $rows, 0, $perPage );
        $items = [];
        foreach ( $rows as $row ) {
            $formatted = self::format_row( $row );
            if ( is_wp_error( $formatted ) ) return $formatted;
            $items[] = [
                'id' => $formatted['id'],
                'draft_id' => $formatted['draft_id'],
                'group_id' => $formatted['group_id'],
                'revision' => $formatted['revision'],
                'payload_schema_version' => $formatted['payload_schema_version'],
                'state' => $formatted['state'],
                'publication_operation_id' => $formatted['publication_operation_id'],
                'published_meeting_id' => $formatted['published_meeting_id'],
                'created_by' => $formatted['created_by'],
                'updated_by' => $formatted['updated_by'],
                'created_at' => $formatted['created_at'],
                'updated_at' => $formatted['updated_at'],
                'title' => $formatted['payload']['title'],
                'schedule_mode' => $formatted['payload']['schedule_mode'],
                'start_at' => $formatted['payload']['start_at'],
                'timezone' => $formatted['payload']['timezone'],
            ];
        }

        return [ 'items' => $items, 'has_more' => $has_more, 'page' => $page, 'per_page' => $perPage ];
    }

    /** Compare-and-save a partial payload update. */
    public function save( int $groupId, int $draftId, int $expectedRevision, int $actorId, array $payload ): array|WP_Error {
        if ( $groupId < 1 || $draftId < 1 ) return self::not_found();
        if ( $expectedRevision < 1 ) return self::conflict();
        if ( $actorId < 1 ) return self::invalid( '/actor_id' );

        $current = $this->read_record( $groupId, $draftId );
        if ( is_wp_error( $current ) ) return $current;
        $guard = self::assert_editable_revision( $current, $expectedRevision );
        if ( is_wp_error( $guard ) ) return $guard;

        $normalized = IARF_Meeting_Draft_Contract::normalize( $payload, $current['payload'] );
        if ( is_wp_error( $normalized ) ) return $normalized;
        $json = self::encode_payload( $normalized );
        if ( is_wp_error( $json ) ) return $json;

        global $wpdb;
        if ( ! self::database_ready( $wpdb, [ 'query', 'prepare', 'get_row' ] ) ) return self::storage_unavailable();
        $wpdb->last_error = '';
        try {
            $changed = $wpdb->query( $wpdb->prepare(
                "UPDATE %i SET payload_json = %s, updated_by = %d, updated_at = %s, revision = revision + 1 WHERE id = %d AND group_id = %d AND state = 'draft' AND revision = %d AND publication_operation_id IS NULL AND published_meeting_id IS NULL",
                self::table(),
                $json,
                $actorId,
                gmdate( 'Y-m-d H:i:s' ),
                $draftId,
                $groupId,
                $expectedRevision
            ) );
        } catch ( Throwable $throwable ) {
            $changed = false;
        }
        if ( 1 !== $changed || ! empty( $wpdb->last_error ) ) {
            if ( ! empty( $wpdb->last_error ) ) return self::write_error_for_database( $wpdb );
            return $this->classify_edit_race( $groupId, $draftId, $expectedRevision );
        }

        $saved = $this->read_record( $groupId, $draftId, true );
        if ( is_wp_error( $saved ) ) return self::as_write_failure( $saved );
        if ( ! self::matches( $saved, [
            'group_id' => $groupId,
            'revision' => $expectedRevision + 1,
            'payload' => $normalized,
            'state' => 'draft',
            'publication_operation_id' => null,
            'published_meeting_id' => null,
            'updated_by' => $actorId,
        ] ) ) {
            return self::write_failed();
        }
        return $saved;
    }

    /** Delete only an idle draft at the requested revision. */
    public function discard( int $groupId, int $draftId, int $expectedRevision ): true|WP_Error {
        if ( $groupId < 1 || $draftId < 1 ) return self::not_found();
        if ( $expectedRevision < 1 ) return self::conflict();
        $current = $this->read_record( $groupId, $draftId );
        if ( is_wp_error( $current ) ) return $current;
        $guard = self::assert_editable_revision( $current, $expectedRevision );
        if ( is_wp_error( $guard ) ) return $guard;

        global $wpdb;
        if ( ! self::database_ready( $wpdb, [ 'query', 'prepare', 'get_row' ] ) ) return self::storage_unavailable();
        $wpdb->last_error = '';
        try {
            $deleted = $wpdb->query( $wpdb->prepare(
                "DELETE FROM %i WHERE id = %d AND group_id = %d AND state = 'draft' AND revision = %d AND publication_operation_id IS NULL AND published_meeting_id IS NULL",
                self::table(),
                $draftId,
                $groupId,
                $expectedRevision
            ) );
        } catch ( Throwable $throwable ) {
            $deleted = false;
        }
        if ( 1 === $deleted && empty( $wpdb->last_error ) ) return true;
        if ( ! empty( $wpdb->last_error ) ) return self::write_error_for_database( $wpdb );
        return $this->classify_edit_race( $groupId, $draftId, $expectedRevision );
    }

    /** Atomically freeze a draft for a claimed publication operation. */
    public function claim_publication( int $groupId, int $draftId, int $expectedRevision, int $actorId, int $operationId ): array|WP_Error {
        if ( $groupId < 1 || $draftId < 1 ) return self::not_found();
        if ( $expectedRevision < 1 ) return self::conflict();
        if ( $actorId < 1 || $operationId < 1 ) return self::invalid( '/publication_operation_id' );

        global $wpdb;
        if ( ! self::database_ready( $wpdb, [ 'query', 'prepare', 'get_row' ] ) ) return self::storage_unavailable();
        $wpdb->last_error = '';
        try {
            $claimed = $wpdb->query( $wpdb->prepare(
                "UPDATE %i SET state = 'publishing', publication_operation_id = %d, updated_by = %d, updated_at = %s WHERE id = %d AND group_id = %d AND state = 'draft' AND revision = %d AND publication_operation_id IS NULL AND published_meeting_id IS NULL",
                self::table(),
                $operationId,
                $actorId,
                gmdate( 'Y-m-d H:i:s' ),
                $draftId,
                $groupId,
                $expectedRevision
            ) );
        } catch ( Throwable $throwable ) {
            $claimed = false;
        }
        if ( 1 !== $claimed || ! empty( $wpdb->last_error ) ) {
            if ( ! empty( $wpdb->last_error ) ) return self::write_error_for_database( $wpdb );
            return $this->classify_claim_race( $groupId, $draftId, $expectedRevision );
        }

        $record = $this->read_record( $groupId, $draftId, true );
        if ( is_wp_error( $record ) ) return self::as_write_failure( $record );
        if ( ! self::matches( $record, [
            'group_id' => $groupId,
            'revision' => $expectedRevision,
            'state' => 'publishing',
            'publication_operation_id' => $operationId,
            'published_meeting_id' => null,
            'updated_by' => $actorId,
        ] ) ) {
            return self::write_failed();
        }
        return $record;
    }

    /** Complete a claimed publication; a matching retry returns the same receipt. */
    public function complete_publication( int $groupId, int $draftId, int $operationId, int $meetingId ): array|WP_Error {
        if ( $groupId < 1 || $draftId < 1 ) return self::not_found();
        if ( $operationId < 1 || $meetingId < 1 ) return self::invalid( '/publication_operation_id' );
        $current = $this->read_record( $groupId, $draftId );
        if ( is_wp_error( $current ) ) return $current;
        if (
            'published' === $current['state']
            && $operationId === $current['publication_operation_id']
            && $meetingId === $current['published_meeting_id']
        ) {
            return $current;
        }
        if ( 'publishing' !== $current['state'] || $operationId !== $current['publication_operation_id'] || null !== $current['published_meeting_id'] ) {
            return self::locked();
        }

        global $wpdb;
        if ( ! self::database_ready( $wpdb, [ 'query', 'prepare', 'get_row' ] ) ) return self::storage_unavailable();
        $wpdb->last_error = '';
        try {
            $completed = $wpdb->query( $wpdb->prepare(
                "UPDATE %i SET state = 'published', published_meeting_id = %d, updated_at = %s WHERE id = %d AND group_id = %d AND state = 'publishing' AND publication_operation_id = %d AND published_meeting_id IS NULL",
                self::table(),
                $meetingId,
                gmdate( 'Y-m-d H:i:s' ),
                $draftId,
                $groupId,
                $operationId
            ) );
        } catch ( Throwable $throwable ) {
            $completed = false;
        }
        if ( 1 !== $completed || ! empty( $wpdb->last_error ) ) {
            if ( ! empty( $wpdb->last_error ) ) return self::write_error_for_database( $wpdb );
            $after_race = $this->read_record( $groupId, $draftId );
            if ( ! is_wp_error( $after_race ) && 'published' === $after_race['state']
                && $operationId === $after_race['publication_operation_id']
                && $meetingId === $after_race['published_meeting_id'] ) {
                return $after_race;
            }
            if ( is_wp_error( $after_race ) ) return $after_race;
            return self::locked();
        }

        $record = $this->read_record( $groupId, $draftId, true );
        if ( is_wp_error( $record ) ) return self::as_write_failure( $record );
        if ( ! self::matches( $record, [
            'group_id' => $groupId,
            'state' => 'published',
            'publication_operation_id' => $operationId,
            'published_meeting_id' => $meetingId,
        ] ) ) {
            return self::write_failed();
        }
        return $record;
    }

    /** Returns a claimed draft to editing; a draft already released by this operation is left as it is. */
    public function release_publication( int $groupId, int $draftId, int $operationId, int $actorId ): true|WP_Error {
        if ( $groupId < 1 || $draftId < 1 || $operationId < 1 || $actorId < 1 ) return self::not_found();
        global $wpdb;
        if ( ! self::database_ready( $wpdb, [ 'query', 'prepare', 'get_row' ] ) ) return self::storage_unavailable();
        $wpdb->last_error = '';
        try {
            $released = $wpdb->query( $wpdb->prepare(
                "UPDATE %i SET state = 'draft', publication_operation_id = NULL, updated_by = %d, updated_at = %s WHERE id = %d AND group_id = %d AND state = 'publishing' AND publication_operation_id = %d AND published_meeting_id IS NULL",
                self::table(),
                $actorId,
                gmdate( 'Y-m-d H:i:s' ),
                $draftId,
                $groupId,
                $operationId
            ) );
        } catch ( Throwable $throwable ) {
            $released = false;
        }
        if ( ! empty( $wpdb->last_error ) ) return self::write_error_for_database( $wpdb );
        if ( 1 === $released ) return true;
        $current = $this->read_record( $groupId, $draftId );
        if ( is_wp_error( $current ) ) return $current;
        if ( 'draft' === $current['state'] && null === $current['publication_operation_id'] ) return true;
        return self::locked();
    }

    private function classify_edit_race( int $groupId, int $draftId, int $expectedRevision ): WP_Error {
        $current = $this->read_record( $groupId, $draftId );
        if ( is_wp_error( $current ) ) return $current;
        $guard = self::assert_editable_revision( $current, $expectedRevision );
        return is_wp_error( $guard ) ? $guard : self::write_failed();
    }

    private function classify_claim_race( int $groupId, int $draftId, int $expectedRevision ): WP_Error {
        $current = $this->read_record( $groupId, $draftId );
        if ( is_wp_error( $current ) ) return $current;
        if ( 'draft' !== $current['state'] || null !== $current['publication_operation_id'] || null !== $current['published_meeting_id'] ) {
            return self::locked();
        }
        if ( $current['revision'] !== $expectedRevision ) return self::conflict( $current['revision'] );
        return self::write_failed();
    }

    private function read_record( int $groupId, int $draftId, bool $readback = false ): array|WP_Error {
        global $wpdb;
        if ( ! self::database_ready( $wpdb, [ 'get_row', 'prepare' ] ) ) return self::storage_unavailable();
        $wpdb->last_error = '';
        try {
            $row = $wpdb->get_row( $wpdb->prepare(
                'SELECT * FROM %i WHERE id = %d AND group_id = %d LIMIT 1',
                self::table(),
                $draftId,
                $groupId
            ) );
        } catch ( Throwable $throwable ) {
            return $readback ? self::write_failed() : self::storage_unavailable();
        }
        if ( ! empty( $wpdb->last_error ) ) {
            $error = self::database_read_error( $wpdb );
            return $readback ? self::as_write_failure( $error ) : $error;
        }
        if ( null === $row ) return self::not_found();
        if ( ! is_object( $row ) ) return self::write_failed();
        return self::format_row( $row );
    }

    private static function format_row( $row ): array|WP_Error {
        if ( ! is_object( $row ) ) return self::write_failed();
        $id = self::positive_integer( $row->id ?? null );
        $group_id = self::positive_integer( $row->group_id ?? null );
        $revision = self::positive_integer( $row->revision ?? null );
        $payload_version = self::positive_integer( $row->payload_schema_version ?? null );
        $created_by = self::positive_integer( $row->created_by ?? null );
        $updated_by = self::positive_integer( $row->updated_by ?? null );
        $state = $row->state ?? null;
        if ( null === $id || null === $group_id || null === $revision || null === $payload_version
            || self::PAYLOAD_SCHEMA_VERSION !== $payload_version || null === $created_by || null === $updated_by
            || ! in_array( $state, [ 'draft', 'publishing', 'published' ], true ) ) {
            return self::write_failed();
        }

        $raw_payload = $row->payload_json ?? null;
        if ( ! is_string( $raw_payload ) ) return self::write_failed();
        $decoded = json_decode( $raw_payload, true );
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) return self::write_failed();
        $payload = IARF_Meeting_Draft_Contract::normalize( [], $decoded );
        if ( is_wp_error( $payload ) ) return self::write_failed();

        $operation_id = self::nullable_positive_integer( $row->publication_operation_id ?? null );
        $meeting_id = self::nullable_positive_integer( $row->published_meeting_id ?? null );
        if ( ( null !== ( $row->publication_operation_id ?? null ) && null === $operation_id )
            || ( null !== ( $row->published_meeting_id ?? null ) && null === $meeting_id ) ) {
            return self::write_failed();
        }
        $created_at = self::utc_iso8601( $row->created_at ?? null );
        $updated_at = self::utc_iso8601( $row->updated_at ?? null );
        if ( null === $created_at || null === $updated_at ) return self::write_failed();

        return [
            'id' => $id,
            'draft_id' => $id,
            'group_id' => $group_id,
            'revision' => $revision,
            'payload_schema_version' => $payload_version,
            'payload' => $payload,
            'state' => (string) $state,
            'publication_operation_id' => $operation_id,
            'published_meeting_id' => $meeting_id,
            'created_by' => $created_by,
            'updated_by' => $updated_by,
            'created_at' => $created_at,
            'updated_at' => $updated_at,
        ];
    }

    private static function schema_is_ready( $wpdb, string $table ): bool {
        try {
            $wpdb->last_error = '';
            $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table ) );
            if ( $table !== $found || ! empty( $wpdb->last_error ) ) return false;
            $columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
        } catch ( Throwable $throwable ) {
            return false;
        }
        if ( ! is_array( $columns ) || ! empty( $wpdb->last_error ) ) return false;
        $names = [];
        foreach ( $columns as $column ) {
            $name = is_object( $column ) ? ( $column->Field ?? null ) : ( is_array( $column ) ? ( $column['Field'] ?? null ) : null );
            if ( is_string( $name ) ) $names[] = $name;
        }
        $required = [
            'id', 'group_id', 'revision', 'payload_schema_version', 'payload_json', 'state',
            'publication_operation_id', 'published_meeting_id', 'created_by', 'updated_by', 'created_at', 'updated_at',
        ];
        return [] === array_diff( $required, $names );
    }

    private static function database_ready( $wpdb, array $methods ): bool {
        if ( ! is_object( $wpdb ) || '' === self::table() || ! isset( $wpdb->last_error ) || ! isset( $wpdb->prefix ) ) return false;
        foreach ( $methods as $method ) if ( ! method_exists( $wpdb, $method ) ) return false;
        return true;
    }

    private static function encode_payload( array $payload ): string|WP_Error {
        $json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $payload ) : json_encode( $payload );
        return is_string( $json ) ? $json : self::write_failed();
    }

    private static function matches( array $row, array $expected ): bool {
        foreach ( $expected as $key => $value ) {
            if ( ! array_key_exists( $key, $row ) ) return false;
            if ( 'payload' === $key ) {
                if ( $row['payload'] !== $value ) return false;
            } elseif ( $row[ $key ] !== $value ) {
                return false;
            }
        }
        return true;
    }

    private static function assert_editable_revision( array $row, int $expectedRevision ): true|WP_Error {
        if ( 'draft' !== $row['state'] || null !== $row['publication_operation_id'] || null !== $row['published_meeting_id'] ) {
            return self::locked();
        }
        if ( $row['revision'] !== $expectedRevision ) return self::conflict( $row['revision'] );
        return true;
    }

    private static function utc_iso8601( $value ): ?string {
        if ( ! is_string( $value ) || '' === $value ) return null;
        try {
            $date = new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
            return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'c' );
        } catch ( Throwable $throwable ) {
            return null;
        }
    }

    private static function positive_integer( $value ): ?int {
        if ( is_int( $value ) && $value > 0 ) return $value;
        if ( is_string( $value ) && preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
            $integer = filter_var( $value, FILTER_VALIDATE_INT );
            return false === $integer ? null : $integer;
        }
        return null;
    }

    private static function nullable_positive_integer( $value ): ?int {
        return null === $value || '' === $value ? null : self::positive_integer( $value );
    }

    private static function write_error_for_database( $wpdb ): WP_Error {
        $message = strtolower( (string) ( $wpdb->last_error ?? '' ) );
        if ( self::looks_like_missing_table( $message ) ) return self::storage_unavailable();
        return self::write_failed();
    }

    private static function database_read_error( $wpdb ): WP_Error {
        $message = strtolower( (string) ( $wpdb->last_error ?? '' ) );
        if ( self::looks_like_missing_table( $message ) ) return self::storage_unavailable();
        return self::storage_unavailable();
    }

    private static function looks_like_missing_table( string $message ): bool {
        foreach ( [ "doesn't exist", 'does not exist', 'no such table', 'unknown table' ] as $needle ) {
            if ( false !== strpos( $message, $needle ) ) return true;
        }
        return false;
    }

    private static function as_write_failure( WP_Error $error ): WP_Error {
        if ( 'meeting_draft_storage_unavailable' === $error->get_error_code() ) return $error;
        return self::write_failed();
    }

    private static function invalid( string $path ): WP_Error {
        return new WP_Error( 'meeting_draft_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400, 'path' => $path ] );
    }

    private static function not_found(): WP_Error {
        return new WP_Error( 'meeting_draft_not_found', __( 'Meeting draft not found.', 'iarf-network' ), [ 'status' => 404 ] );
    }

    private static function conflict( ?int $currentRevision = null ): WP_Error {
        $data = [ 'status' => 409 ];
        if ( null !== $currentRevision ) $data['current_revision'] = $currentRevision;
        return new WP_Error( 'meeting_draft_conflict', __( 'This draft changed. Reload it before saving.', 'iarf-network' ), $data );
    }

    private static function locked(): WP_Error {
        return new WP_Error( 'meeting_draft_locked', __( 'This draft is being published.', 'iarf-network' ), [ 'status' => 409 ] );
    }

    private static function write_failed(): WP_Error {
        return new WP_Error( 'meeting_draft_write_failed', __( 'Could not save the meeting draft.', 'iarf-network' ), [ 'status' => 500 ] );
    }

    private static function storage_unavailable(): WP_Error {
        return new WP_Error( 'meeting_draft_storage_unavailable', __( 'Meeting draft storage is unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
    }
}
