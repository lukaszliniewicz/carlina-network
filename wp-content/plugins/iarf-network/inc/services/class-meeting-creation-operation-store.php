<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-request-idempotency-store.php';

/** Durable meeting-creation identity and immutable plan, independent of HTTP TTL. */
final class IARF_Meeting_Creation_Operation_Store {
    public const DB_VERSION = '1.0.0';
    public const LEASE_SECONDS = 300;
    public static function table() { global $wpdb; return $wpdb->prefix . 'iarf_meeting_creation_operations'; }
    public static function register_hooks() { add_action( 'init', [ __CLASS__, 'install_schema' ], 5 ); }
    public static function install_schema() {
        if ( get_option( 'iarf_meeting_creation_operations_db_version' ) === self::DB_VERSION ) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            operation_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            group_id bigint(20) unsigned NOT NULL,
            draft_id bigint(20) unsigned DEFAULT NULL,
            draft_revision bigint(20) unsigned DEFAULT NULL,
            request_hash char(64) DEFAULT NULL,
            plan_hash char(64) NOT NULL,
            plan_json longtext NOT NULL,
            checkpoint_json longtext NOT NULL,
            state varchar(30) NOT NULL DEFAULT 'queued',
            actor_id bigint(20) unsigned NOT NULL,
            reauthorized_by bigint(20) unsigned DEFAULT NULL,
            meeting_id bigint(20) unsigned DEFAULT NULL,
            lease_token char(64) NOT NULL DEFAULT '',
            lease_expires_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (operation_id),
            UNIQUE KEY draft_id (draft_id),
            UNIQUE KEY request_hash (request_hash),
            KEY pending (state, lease_expires_at),
            KEY group_created (group_id, created_at)
        ) ENGINE=InnoDB {$charset};" );
        $installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        $columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 );
        $indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
        $keys = [];
        $valid_indexes = is_array( $indexes ) && empty( $wpdb->last_error );
        foreach ( is_array( $indexes ) ? $indexes : [] as $index ) {
            $key_name = $index['Key_name'] ?? null;
            $sequence = $index['Seq_in_index'] ?? null;
            $column = $index['Column_name'] ?? null;
            $non_unique = $index['Non_unique'] ?? null;
            if ( ! is_string( $key_name ) || '' === $key_name || ! is_string( $column ) || ! is_numeric( $sequence ) || (int) $sequence < 1 || ! in_array( $non_unique, [ 0, '0', 1, '1' ], true ) || isset( $keys[$key_name]['columns'][(int) $sequence] ) ) { $valid_indexes = false; continue; }
            if ( isset( $keys[$key_name] ) && $keys[$key_name]['non_unique'] !== (int) $non_unique ) $valid_indexes = false;
            $keys[$key_name]['non_unique'] = (int) $non_unique;
            $keys[$key_name]['columns'][(int) $sequence] = $column;
        }
        $unique_columns = [];
        foreach ( $keys as $key_name => $key ) {
            ksort( $key['columns'] );
            if ( 0 === $key['non_unique'] && 1 === count( $key['columns'] ) && isset( $key['columns'][1] ) ) $unique_columns[] = $key['columns'][1];
        }
        $primary = $keys['PRIMARY'] ?? null;
        $valid_primary = is_array( $primary ) && 0 === $primary['non_unique'] && [ 1 => 'operation_id' ] === $primary['columns'];
        if ( $installed === $table && $valid_indexes && $valid_primary && ! array_diff( [ 'draft_id', 'request_hash' ], $unique_columns ) && is_array( $columns ) && ! array_diff( [ 'operation_id', 'draft_id', 'request_hash', 'plan_json', 'checkpoint_json', 'lease_token', 'meeting_id' ], $columns ) ) update_option( 'iarf_meeting_creation_operations_db_version', self::DB_VERSION, false );
    }

    /** Caller can include this insertion and draft CAS in its own transaction. */
    public function start( array $plan, array $request_identity ) {
        if ( self::DB_VERSION !== get_option( 'iarf_meeting_creation_operations_db_version' ) ) return $this->error();
        $group_id = (int) ( $request_identity['group_id'] ?? 0 );
        $actor_id = (int) ( $request_identity['actor_id'] ?? 0 );
        $draft_id = isset( $request_identity['draft_id'] ) ? (int) $request_identity['draft_id'] : null;
        $identity = $request_identity['key'] ?? '';
        $request_hash = '' === $identity ? null : hash( 'sha256', $actor_id . '|' . $group_id . '|' . $identity );
        $hash = IARF_Request_Idempotency_Store::payload_hash( $plan );
        if ( $group_id < 1 || $actor_id < 1 || ( null !== $draft_id && $draft_id < 1 ) ) return $this->error();
        // Warnings of a settled attempt carry into the publication that replaces it.
        $checkpoint_json = empty( $request_identity['warnings'] ) ? '{}' : wp_json_encode( [ 'warnings' => array_values( $request_identity['warnings'] ) ] );
        global $wpdb;
        $data = [ 'group_id' => $group_id, 'draft_id' => $draft_id, 'draft_revision' => $request_identity['revision'] ?? null, 'request_hash' => $request_hash, 'plan_hash' => $hash, 'plan_json' => wp_json_encode( $plan ), 'checkpoint_json' => $checkpoint_json, 'state' => 'queued', 'actor_id' => $actor_id, 'meeting_id' => null, 'lease_token' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ];
        $wpdb->last_error = '';
        $written = $wpdb->insert( self::table(), $data );
        if ( 1 === $written && empty( $wpdb->last_error ) ) {
            $id = (int) $wpdb->insert_id;
            if ( $id < 1 ) return $this->error();
            $row = $this->get( $id, $group_id );
            if ( is_wp_error( $row ) || $row['plan_hash'] !== $hash ) return $this->error();
            return $row;
        }
        $wpdb->last_error = '';
        $row = null !== $draft_id ? $this->find_draft( $group_id, $draft_id ) : ( null !== $request_hash ? $this->find_request( $group_id, $request_hash ) : $this->error() );
        if ( is_wp_error( $row ) ) return $this->error();
        // A draft has one initial operation even when another actor/key replays it.
        if ( null === $draft_id && ! hash_equals( $row['plan_hash'], $hash ) ) return new WP_Error( 'idempotency_conflict', __( 'This idempotency key was already used with different input.', 'iarf-network' ), [ 'status' => 409 ] );
        return $row;
    }

    public function get( $operation_id, $group_id ) {
        global $wpdb;
        return $this->read( $wpdb->prepare( 'SELECT * FROM %i WHERE operation_id = %s AND group_id = %d LIMIT 1', self::table(), $operation_id, $group_id ) );
    }
    /** Internal worker lookup; transport callers must use scoped get/find_draft. */
    public function get_for_worker( $operation_id ) {
        global $wpdb;
        return $this->read( $wpdb->prepare( 'SELECT * FROM %i WHERE operation_id = %s LIMIT 1', self::table(), $operation_id ) );
    }
    public function pending() {
        global $wpdb;
        $wpdb->last_error = '';
        $rows = $wpdb->get_col( $wpdb->prepare( "SELECT operation_id FROM %i WHERE state IN ('queued','preparing','materialized') AND (lease_expires_at IS NULL OR lease_expires_at < %s) ORDER BY created_at ASC LIMIT 10", self::table(), gmdate( 'Y-m-d H:i:s' ) ) );
        return empty( $wpdb->last_error ) && is_array( $rows ) ? $rows : [];
    }

    /** The publications of a group that have stopped and wait for somebody. A failed read names none. */
    public function stopped( int $group_id ): array {
        global $wpdb;
        $rows = $wpdb->get_col( $wpdb->prepare( "SELECT operation_id FROM %i WHERE group_id = %d AND state IN ('failed','needs_attention')", self::table(), $group_id ) );
        return array_map( 'intval', is_array( $rows ) ? $rows : [] );
    }

    public function find_draft( $group_id, $draft_id ) {
        global $wpdb;
        return $this->read( $wpdb->prepare( 'SELECT * FROM %i WHERE group_id = %d AND draft_id = %d LIMIT 1', self::table(), $group_id, $draft_id ) );
    }
    private function find_request( $group_id, $hash ) {
        global $wpdb;
        return $this->read( $wpdb->prepare( 'SELECT * FROM %i WHERE group_id = %d AND request_hash = %s LIMIT 1', self::table(), $group_id, $hash ) );
    }

    public function acquire( array $operation ) {
        global $wpdb;
        $token = hash( 'sha256', wp_generate_uuid4() . microtime( true ) );
        $now = gmdate( 'Y-m-d H:i:s' );
        $until = gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS );
        $wpdb->last_error = '';
        $written = $wpdb->query( $wpdb->prepare( "UPDATE %i SET lease_token = %s, lease_expires_at = %s, updated_at = %s WHERE operation_id = %s AND group_id = %d AND state NOT IN ('completed','needs_attention') AND (lease_expires_at IS NULL OR lease_expires_at < %s)", self::table(), $token, $until, $now, $operation['operation_id'], $operation['group_id'], $now ) );
        if ( 1 !== $written || ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_draft_locked', __( 'This draft is being published.', 'iarf-network' ), [ 'status' => 409 ] );
        $fresh = $this->get( $operation['operation_id'], $operation['group_id'] );
        return ! is_wp_error( $fresh ) && hash_equals( $token, $fresh['lease_token'] ) ? $fresh : $this->error();
    }

    /** Checked lease-owned checkpoint; safe to call inside materialization transaction. */
    public function checkpoint( array $operation, array $checkpoint, $state, $meeting_id = null, $release = false ) {
        global $wpdb;
        $now = gmdate( 'Y-m-d H:i:s' );
        $data = [ 'checkpoint_json' => wp_json_encode( $checkpoint ), 'state' => $state, 'updated_at' => $now, 'meeting_id' => $meeting_id, 'lease_expires_at' => $release ? null : gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS ) ];
        if ( $release ) $data['lease_token'] = '';
        // Expired owners cannot persist an effect after a new worker took over.
        $wpdb->last_error = '';
        $valid = $wpdb->get_var( $wpdb->prepare( 'SELECT operation_id FROM %i WHERE operation_id = %s AND group_id = %d AND lease_token = %s AND lease_expires_at >= %s FOR UPDATE', self::table(), $operation['operation_id'], $operation['group_id'], $operation['lease_token'], $now ) );
        if ( (string) $valid !== (string) $operation['operation_id'] || ! empty( $wpdb->last_error ) ) return $this->error();
        $written = $wpdb->update( self::table(), $data, [ 'operation_id' => $operation['operation_id'], 'group_id' => (int) $operation['group_id'], 'lease_token' => $operation['lease_token'] ] );
        if ( ! in_array( $written, [ 0, 1 ], true ) || ! empty( $wpdb->last_error ) ) return $this->error();
        $fresh = $this->get( $operation['operation_id'], $operation['group_id'] );
        if ( is_wp_error( $fresh ) || $fresh['checkpoint'] !== $checkpoint || $fresh['state'] !== $state || (int) $fresh['meeting_id'] !== (int) $meeting_id ) return $this->error();
        return $fresh;
    }

    /** Takes the lease of a stopped operation an administrator decides on; running work is refused. */
    public function lock_stopped( array $operation ) {
        global $wpdb;
        $token = hash( 'sha256', wp_generate_uuid4() . microtime( true ) );
        $now = gmdate( 'Y-m-d H:i:s' );
        $until = gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS );
        $wpdb->last_error = '';
        $written = $wpdb->query( $wpdb->prepare( "UPDATE %i SET lease_token = %s, lease_expires_at = %s, updated_at = %s WHERE operation_id = %s AND group_id = %d AND state IN ('needs_attention','failed') AND (lease_expires_at IS NULL OR lease_expires_at < %s)", self::table(), $token, $until, $now, $operation['operation_id'], $operation['group_id'], $now ) );
        if ( 1 !== $written || ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_draft_locked', __( 'This draft is being published.', 'iarf-network' ), [ 'status' => 409 ] );
        $fresh = $this->get( $operation['operation_id'], $operation['group_id'] );
        return ! is_wp_error( $fresh ) && hash_equals( $token, $fresh['lease_token'] ) ? $fresh : $this->error();
    }

    /** Gives back a lease from lock_stopped() when the decision did not finish. */
    public function unlock( array $operation ) {
        global $wpdb;
        $wpdb->last_error = '';
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET lease_token = '', lease_expires_at = NULL, updated_at = %s WHERE operation_id = %s AND group_id = %d AND lease_token = %s", self::table(), gmdate( 'Y-m-d H:i:s' ), $operation['operation_id'], $operation['group_id'], $operation['lease_token'] ) );
        return empty( $wpdb->last_error );
    }

    /** A failed operation that is retried waits in the queue again. */
    public function requeue( array $operation ) {
        global $wpdb;
        $wpdb->last_error = '';
        $written = $wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'queued', updated_at = %s WHERE operation_id = %s AND group_id = %d AND state = 'failed'", self::table(), gmdate( 'Y-m-d H:i:s' ), $operation['operation_id'], $operation['group_id'] ) );
        if ( ! in_array( $written, [ 0, 1 ], true ) || ! empty( $wpdb->last_error ) ) return $this->error();
        $fresh = $this->get( $operation['operation_id'], $operation['group_id'] );
        return is_wp_error( $fresh ) ? $this->error() : $fresh;
    }

    /** Ends an abandoned operation and detaches it from its draft, which may then be published again. */
    public function retire( array $operation, array $checkpoint ) {
        global $wpdb;
        $wpdb->last_error = '';
        $written = $wpdb->update( self::table(), [ 'state' => 'abandoned', 'draft_id' => null, 'checkpoint_json' => wp_json_encode( $checkpoint ), 'lease_token' => '', 'lease_expires_at' => null, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'operation_id' => $operation['operation_id'], 'group_id' => (int) $operation['group_id'], 'lease_token' => $operation['lease_token'] ] );
        if ( 1 !== $written || ! empty( $wpdb->last_error ) ) return $this->error();
        $fresh = $this->get( $operation['operation_id'], $operation['group_id'] );
        return ! is_wp_error( $fresh ) && 'abandoned' === $fresh['state'] ? $fresh : $this->error();
    }

    public function reauthorize( array $operation, $actor_id ) {
        global $wpdb;
        if ( ! iarf_meetings_user_can_manage_group( (int) $actor_id, (int) $operation['group_id'] ) ) return new WP_Error( 'meeting_draft_forbidden', __( 'Only group admins and moderators can manage meeting drafts.', 'iarf-network' ), [ 'status' => 403 ] );
        $wpdb->last_error = '';
        $written = $wpdb->query( $wpdb->prepare( "UPDATE %i SET actor_id = %d, reauthorized_by = %d, updated_at = %s WHERE operation_id = %s AND group_id = %d AND (lease_expires_at IS NULL OR lease_expires_at < %s)", self::table(), $actor_id, $actor_id, gmdate( 'Y-m-d H:i:s' ), $operation['operation_id'], $operation['group_id'], gmdate( 'Y-m-d H:i:s' ) ) );
        if ( ! in_array( $written, [ 0, 1 ], true ) || ! empty( $wpdb->last_error ) ) return $this->error();
        $fresh = $this->get( $operation['operation_id'], $operation['group_id'] );
        return ! is_wp_error( $fresh ) && (int) $fresh['actor_id'] === (int) $actor_id && (int) $fresh['reauthorized_by'] === (int) $actor_id ? $fresh : $this->error();
    }

    private function read( $sql ) {
        global $wpdb;
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller passes a fixed SELECT prepared with identifier and value placeholders.
        $row = $wpdb->get_row( $sql, ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) return $this->error();
        if ( ! is_array( $row ) ) return new WP_Error( 'meeting_draft_operation_missing', __( 'Meeting draft not found.', 'iarf-network' ), [ 'status' => 404 ] );
        $plan = json_decode( $row['plan_json'] ?? '', true );
        $checkpoint = json_decode( $row['checkpoint_json'] ?? '', true );
        if ( ! is_array( $plan ) || ! is_array( $checkpoint ) || ! hash_equals( $row['plan_hash'], IARF_Request_Idempotency_Store::payload_hash( $plan ) ) ) return $this->error();
        $row['plan'] = $plan;
        $row['checkpoint'] = $checkpoint;
        return $row;
    }
    private function error() { return new WP_Error( 'meeting_draft_operation_failed', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ] ); }
}
