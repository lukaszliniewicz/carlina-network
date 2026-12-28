<?php
/**
 * Durable, actor-scoped idempotency ledger for explicitly adopted REST writes.
 *
 * A row is claimed before effects begin.  Completed rows replay their bounded
 * response; a concurrent equivalent request is deliberately retryable rather
 * than allowed to run its effects a second time.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Request_Idempotency_Claim {
    private $id;
    private $actor_id;
    private $operation;
    private $key_hash;
    private $claim_token;
    private $fresh;
    private $response;
    private $status;

    private $state;
    public function __construct( $id, $actor_id, $operation, $key_hash, $claim_token, $fresh, $response = null, $status = 200, $state = 'processing' ) {
        $this->id = (int) $id;
        $this->actor_id = (int) $actor_id;
        $this->operation = (string) $operation;
        $this->key_hash = (string) $key_hash;
        $this->claim_token = (string) $claim_token;
        $this->fresh = (bool) $fresh;
        $this->response = $response;
        $this->status = (int) $status;
        $this->state = (string) $state;
    }

    public function id() { return $this->id; }
    public function is_fresh() { return $this->fresh; }
    public function response() { return $this->response; }
    public function status() { return $this->status; }
    public function token() { return $this->claim_token; }
    public function is_checkpoint() { return $this->state === 'checkpointed'; }
    public function is_recovery() { return $this->state === 'recovering'; }

    /** Stable provider-effect identity; never exposes the caller's raw key. */
    public function effect_key( $effect ) {
        return 'iarf-' . sanitize_key( (string) $effect ) . '-' . substr(
            hash( 'sha256', $this->actor_id . '|' . $this->operation . '|' . $this->key_hash ),
            0,
            48
        );
    }
}

final class IARF_Request_Idempotency_Store {
    public const DB_VERSION = '1.1.0';
    public const TTL = 604800; // Seven days.
    public const MAX_KEY_LENGTH = 128;
    public const MIN_KEY_LENGTH = 16;
    public const MAX_RESPONSE_BYTES = 262144;
    public const PROCESSING_LEASE = 300;
    public const KEY_PATTERN = '^[A-Za-z0-9_.:-]{16,128}$';
    private const CLEANUP_HOOK = 'iarf_request_idempotency_cleanup';

    public static function register_hooks() {
        add_action( 'init', [ __CLASS__, 'install_schema' ], 5 );
        add_action( self::CLEANUP_HOOK, [ __CLASS__, 'cleanup' ] );
        add_action( 'init', static function() {
            if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
                wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
            }
        }, 10 );
    }

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_request_idempotency';
    }

    public static function install_schema() {
        if ( get_option( 'iarf_request_idempotency_db_version' ) === self::DB_VERSION ) return;
        global $wpdb;
        if ( ! defined( 'ABSPATH' ) || ! file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) return;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        if ( ! function_exists( 'dbDelta' ) ) return;

        $table = self::table();
        $charset_collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            actor_id bigint(20) unsigned NOT NULL,
            operation varchar(191) NOT NULL,
            key_hash char(64) NOT NULL,
            payload_hash char(64) NOT NULL,
            state varchar(16) NOT NULL DEFAULT 'processing',
            http_status smallint(5) unsigned NOT NULL DEFAULT 200,
            response_json longtext NOT NULL,
            claim_token char(64) NOT NULL,
            created_at datetime NOT NULL,
            lease_expires_at datetime DEFAULT NULL,
            checkpointed_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY actor_operation_key (actor_id, operation, key_hash),
            KEY expiry (expires_at),
            KEY state_expiry (state, expires_at)
        ) {$charset_collate};" );
        $installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $installed === $table ) update_option( 'iarf_request_idempotency_db_version', self::DB_VERSION, false );
    }

    /** Extract one caller key from JSON body and/or standard REST header. */
    public static function key_from_request( $request, array $params = [] ) {
        $body_key = trim( (string) ( $params['idempotency_key'] ?? '' ) );
        $header_key = is_object( $request ) && method_exists( $request, 'get_header' )
            ? trim( (string) $request->get_header( 'Idempotency-Key' ) )
            : '';
        if ( $body_key !== '' && $header_key !== '' && ! hash_equals( $body_key, $header_key ) ) {
            return self::error( 'idempotency_key_mismatch', 'body.idempotency_key and Idempotency-Key must match when both are supplied.', 400 );
        }
        $key = $body_key !== '' ? $body_key : $header_key;
        return self::validate_key( $key );
    }

    public static function validate_key( $key ) {
        $key = trim( (string) $key );
        if ( $key === '' ) return '';
        if ( ! preg_match( '/' . self::KEY_PATTERN . '/', $key ) ) {
            return self::error( 'invalid_idempotency_key', 'idempotency_key must contain 16-128 letters, numbers, dots, underscores, colons, or hyphens.', 400 );
        }
        return $key;
    }

    public function claim( $actor_id, $operation, $key, array $payload ) {
        $actor_id = (int) $actor_id;
        $operation = $this->operation( $operation );
        $key = self::validate_key( $key );
        if ( is_wp_error( $key ) ) return $key;
        if ( $actor_id <= 0 || $operation === '' || $key === '' ) {
            return self::error( 'idempotency_unavailable', 'A valid actor, operation, and idempotency key are required.', 400 );
        }

        $key_hash = hash( 'sha256', $key );
        $payload_hash = self::payload_hash( $payload );
        $now = $this->now_mysql();
        $lease_expires = gmdate( 'Y-m-d H:i:s', time() + self::PROCESSING_LEASE );
        $expires = gmdate( 'Y-m-d H:i:s', time() + self::TTL );
        global $wpdb;
        $table = self::table();

        // The unique index is the atomic first-writer-wins primitive.
        for ( $attempt = 0; $attempt < 3; $attempt++ ) {
            $token = hash( 'sha256', wp_generate_uuid4() . '|' . microtime( true ) );
            $wpdb->last_error = '';
            try {
                $inserted = $wpdb->insert( $table, [
                    'actor_id'         => $actor_id,
                    'operation'        => $operation,
                    'key_hash'         => $key_hash,
                    'payload_hash'     => $payload_hash,
                    'state'            => 'processing',
                    'http_status'      => 200,
                    'response_json'    => '',
                    'claim_token'      => $token,
                    'created_at'       => $now,
                    'lease_expires_at' => $lease_expires,
                    'expires_at'       => $expires,
                ], [ '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' ] );
            } catch ( Throwable $throwable ) {
                return self::error( 'idempotency_unavailable', 'The idempotency record could not be claimed.', 503 );
            }

            if ( 1 === $inserted && empty( $wpdb->last_error ) ) {
                $insert_id = self::positive_integer_value( $wpdb->insert_id ?? null );
                if ( null === $insert_id ) {
                    return self::error( 'idempotency_unavailable', 'The idempotency record could not be claimed.', 503 );
                }
                $row = $this->find( $actor_id, $operation, $key_hash );
                if ( is_wp_error( $row ) ) return $row;
                if (
                    null === $row
                    || self::positive_integer_value( $row->id ) !== $insert_id
                    || 'processing' !== $row->state
                    || $token !== $row->claim_token
                    || $payload_hash !== $row->payload_hash
                    || '' !== $row->response_json
                    || 200 !== self::integer_value( $row->http_status )
                ) {
                    return self::error( 'idempotency_unavailable', 'The idempotency record could not be claimed.', 503 );
                }
                return new IARF_Request_Idempotency_Claim( $insert_id, $actor_id, $operation, $key_hash, $token, true );
            }
            if ( false !== $inserted ) {
                return self::error( 'idempotency_unavailable', 'The idempotency record could not be claimed.', 503 );
            }

            $row = $this->find( $actor_id, $operation, $key_hash );
            if ( is_wp_error( $row ) ) return $row;
            if ( null === $row ) return self::error( 'idempotency_unavailable', 'The idempotency record could not be claimed.', 503 );
            if ( ! hash_equals( (string) $row->payload_hash, $payload_hash ) ) {
                return self::error( 'idempotency_conflict', 'This idempotency key was already used with different input.', 409 );
            }
            if ( (string) $row->expires_at <= $now ) {
                $deleted = $this->delete_expired( $row, $now );
                if ( false === $deleted ) {
                    return self::error( 'idempotency_unavailable', 'The idempotency record could not be claimed.', 503 );
                }
                continue;
            }
            if ( 'retryable' === (string) $row->state ) {
                $token = hash( 'sha256', wp_generate_uuid4() . '|' . microtime( true ) );
                $updated = $this->checked_update( [
                    'state'            => 'processing',
                    'claim_token'      => $token,
                    'lease_expires_at' => $lease_expires,
                ], [
                    'id'            => (int) $row->id,
                    'state'         => 'retryable',
                    'claim_token'   => (string) $row->claim_token,
                    'payload_hash'  => $payload_hash,
                    'expires_at'    => (string) $row->expires_at,
                ], [ '%s', '%s', '%s' ], [ '%d', '%s', '%s', '%s', '%s' ] );
                if ( false === $updated ) {
                    return self::error( 'idempotency_unavailable', 'The idempotency record could not be claimed.', 503 );
                }
                if ( 0 === $updated ) {
                    return self::error( 'idempotency_in_progress', 'Another request already claimed this retryable operation.', 409, [
                        'claim_id' => (int) $row->id,
                    ] );
                }
                $reclaimed = $this->find( $actor_id, $operation, $key_hash );
                if ( is_wp_error( $reclaimed ) ) return $reclaimed;
                if (
                    null === $reclaimed
                    || self::positive_integer_value( $reclaimed->id ) !== self::positive_integer_value( $row->id )
                    || 'processing' !== $reclaimed->state
                    || $token !== $reclaimed->claim_token
                    || $payload_hash !== $reclaimed->payload_hash
                    || $lease_expires !== $reclaimed->lease_expires_at
                    || 200 !== self::integer_value( $reclaimed->http_status )
                    || '' !== $reclaimed->response_json
                    || (string) $row->expires_at !== $reclaimed->expires_at
                ) {
                    return self::error( 'idempotency_unavailable', 'The idempotency record could not be claimed.', 503 );
                }
                return new IARF_Request_Idempotency_Claim( (int) $reclaimed->id, $actor_id, $operation, $key_hash, $token, true );
            }
            if ( in_array( (string) $row->state, [ 'completed', 'checkpointed' ], true ) ) {
                $response = $this->decode_response( (string) $row->response_json );
                if ( is_array( $response ) ) {
                    return new IARF_Request_Idempotency_Claim( (int) $row->id, $actor_id, $operation, $key_hash, '', false, $response, (int) $row->http_status, (string) $row->state );
                }
                return self::error( 'idempotency_unavailable', 'The original idempotent response is unavailable.', 503 );
            }
            if ( in_array( (string) $row->state, [ 'processing', 'ambiguous' ], true ) && (string) ( $row->lease_expires_at ?? '' ) > $now ) {
                return self::error( 'idempotency_in_progress', 'An equivalent request is still in progress; retry with the same key after its short processing lease.', 409, [
                    'retry_after' => max( 1, strtotime( (string) $row->lease_expires_at . ' UTC' ) - time() ),
                    'claim_id' => (int) $row->id,
                ] );
            }
            return self::error( 'idempotency_recovery_required', 'The prior request stopped before a durable replay checkpoint was recorded. Inspect the referenced operation before attempting recovery; it will not be rerun automatically.', 409, [
                'claim_id' => (int) $row->id,
                'operation' => $operation,
                'created_at' => (string) $row->created_at,
            ] );
        }
        return self::error( 'idempotency_unavailable', 'The idempotency record could not be claimed.', 503 );
    }

    /**
     * Mark an external provider outcome as ambiguous without making the claim
     * replayable. Only the original claim owner may make this transition.
     */
    public function mark_ambiguous( IARF_Request_Idempotency_Claim $claim ) {
        if ( ! $claim->is_fresh() ) return false;
        return 1 === $this->checked_update( [
            'state' => 'ambiguous',
        ], [
            'id'          => $claim->id(),
            'state'       => 'processing',
            'claim_token' => $claim->token(),
        ], [ '%s' ], [ '%d', '%s', '%s' ] );
    }

    /**
     * Reclaim only an explicitly ambiguous, expired provider operation.
     * Callers must reconcile their stable provider effect before attempting a
     * second provider write. Ordinary crashed operations remain fail-closed.
     */
    public function recover_ambiguous( $actor_id, $operation, $key, array $payload ) {
        $actor_id = (int) $actor_id;
        $operation = $this->operation( $operation );
        $key = self::validate_key( $key );
        if ( is_wp_error( $key ) ) return $key;
        if ( $actor_id <= 0 || '' === $operation || '' === $key ) {
            return self::error( 'idempotency_unavailable', 'A valid actor, operation, and idempotency key are required.', 400 );
        }

        $key_hash = hash( 'sha256', $key );
        $payload_hash = self::payload_hash( $payload );
        $row = $this->find( $actor_id, $operation, $key_hash );
        if ( is_wp_error( $row ) ) return $row;
        if ( null === $row || 'ambiguous' !== $row->state ) {
            return self::error( 'idempotency_recovery_required', 'The prior request is not eligible for automatic provider reconciliation.', 409 );
        }
        if ( ! hash_equals( (string) $row->payload_hash, $payload_hash ) ) {
            return self::error( 'idempotency_conflict', 'This idempotency key was already used with different input.', 409 );
        }

        $now = $this->now_mysql();
        if ( (string) ( $row->lease_expires_at ?? '' ) > $now ) {
            return self::error( 'idempotency_in_progress', 'The ambiguous provider operation is still within its reconciliation delay.', 409, [
                'retry_after' => max( 1, strtotime( (string) $row->lease_expires_at . ' UTC' ) - time() ),
                'claim_id'    => (int) $row->id,
            ] );
        }

        $token = hash( 'sha256', wp_generate_uuid4() . '|' . microtime( true ) );
        $lease_expires = gmdate( 'Y-m-d H:i:s', time() + self::PROCESSING_LEASE );
        $updated = $this->checked_update( [
            'state'            => 'processing',
            'claim_token'      => $token,
            'lease_expires_at' => $lease_expires,
        ], [
            'id'          => (int) $row->id,
            'state'       => 'ambiguous',
            'claim_token' => (string) $row->claim_token,
        ], [ '%s', '%s', '%s' ], [ '%d', '%s', '%s' ] );
        if ( false === $updated ) {
            return self::error( 'idempotency_unavailable', 'The idempotency record could not be recovered.', 503 );
        }
        if ( 0 === $updated ) {
            return self::error( 'idempotency_in_progress', 'Another request already started provider reconciliation.', 409 );
        }
        $recovered = $this->find( $actor_id, $operation, $key_hash );
        if ( is_wp_error( $recovered ) ) return $recovered;
        if (
            null === $recovered
            || self::positive_integer_value( $recovered->id ) !== self::positive_integer_value( $row->id )
            || 'processing' !== $recovered->state
            || $token !== $recovered->claim_token
            || $payload_hash !== $recovered->payload_hash
            || $lease_expires !== $recovered->lease_expires_at
        ) {
            return self::error( 'idempotency_unavailable', 'The idempotency record could not be recovered.', 503 );
        }
        return new IARF_Request_Idempotency_Claim( (int) $row->id, $actor_id, $operation, $key_hash, $token, true, null, 200, 'recovering' );
    }

    public function complete( IARF_Request_Idempotency_Claim $claim, array $response, $http_status = 200 ) {
        if ( ! $claim->is_fresh() ) return true;
        $json = $this->encode_response( $response );
        if ( $json === '' ) return false;
        $data = [
            'state'         => 'completed',
            'http_status'   => max( 200, min( 299, (int) $http_status ) ),
            'response_json' => $json,
            'completed_at'  => $this->now_mysql(),
        ];
        $where = [
            'id'          => $claim->id(),
            'claim_token' => $claim->token(),
        ];
        // A checkpoint is intentionally still owned by the original claim and
        // can be promoted to the final result after non-primary effects finish.
        $updated = $this->checked_update( $data, $where + [ 'state' => 'checkpointed' ], [ '%s', '%d', '%s', '%s' ], [ '%d', '%s', '%s' ] );
        if ( 1 === $updated ) return true;
        if ( 0 !== $updated ) return false;
        return 1 === $this->checked_update( $data, $where + [ 'state' => 'processing' ], [ '%s', '%d', '%s', '%s' ], [ '%d', '%s', '%s' ] );
    }

    /** Keep an external file identity until explicit lifecycle retirement, including ambiguity. */
    public function retain_provider_effect( IARF_Request_Idempotency_Claim $claim ) {
        if ( ! $claim->is_fresh() ) return false;
        $expires = '9999-12-31 23:59:59';
        $updated = $this->checked_update( [ 'expires_at' => $expires ], [
            'id' => $claim->id(), 'state' => 'processing', 'claim_token' => $claim->token(),
        ], [ '%s' ], [ '%d', '%s', '%s' ] );
        if ( false === $updated ) return false;
        global $wpdb;
        $wpdb->last_error = '';
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT state, claim_token, expires_at FROM %i WHERE id = %d', self::table(), $claim->id() ) );
        return empty( $wpdb->last_error ) && is_object( $row ) && 'processing' === $row->state
            && $claim->token() === $row->claim_token && $expires === $row->expires_at;
    }

    /** Finish a replayed checkpoint after its remaining local effect is verified. */
    public function complete_checkpoint( IARF_Request_Idempotency_Claim $claim, array $response, $http_status = 200 ) {
        if ( $claim->is_fresh() || ! $claim->is_checkpoint() ) return false;
        $original_json = $this->encode_response( (array) $claim->response() );
        $json = $this->encode_response( $response );
        if ( '' === $original_json || '' === $json ) return false;
        $status = max( 200, min( 299, (int) $http_status ) );
        $updated = $this->checked_update( [
            'state' => 'completed',
            'http_status' => $status,
            'response_json' => $json,
            'completed_at' => $this->now_mysql(),
        ], [
            'id' => $claim->id(),
            'state' => 'checkpointed',
            'response_json' => $original_json,
        ], [ '%s', '%d', '%s', '%s' ], [ '%d', '%s', '%s' ] );
        if ( false === $updated ) return false;

        global $wpdb;
        $wpdb->last_error = '';
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT state, http_status, response_json FROM %i WHERE id = %d', self::table(), $claim->id() ) );
        return empty( $wpdb->last_error ) && is_object( $row ) && 'completed' === $row->state
            && $status === (int) $row->http_status && $json === $row->response_json;
    }

    /** Store a durable replay point before non-primary side effects begin. */
    public function checkpoint( IARF_Request_Idempotency_Claim $claim, array $response, $http_status = 200 ) {
        if ( ! $claim->is_fresh() ) return true;
        $json = $this->encode_response( $response );
        if ( $json === '' ) return false;
        return 1 === $this->checked_update( [
            'state'          => 'checkpointed',
            'http_status'    => max( 200, min( 299, (int) $http_status ) ),
            'response_json'  => $json,
            'checkpointed_at'=> $this->now_mysql(),
        ], [
            'id'          => $claim->id(),
            'state'       => 'processing',
            'claim_token' => $claim->token(),
        ], [ '%s', '%d', '%s', '%s' ], [ '%d', '%s', '%s' ] );
    }

    public function release( IARF_Request_Idempotency_Claim $claim ) {
        if ( ! $claim->is_fresh() ) return true;
        global $wpdb;
        $table = self::table();
        $wpdb->last_error = '';
        try {
            $deleted = $wpdb->delete( $table, [
                'id'          => $claim->id(),
                'state'       => 'processing',
                'claim_token' => $claim->token(),
            ], [ '%d', '%s', '%s' ] );
        } catch ( Throwable $throwable ) {
            return false;
        }
        return 1 === $deleted && empty( $wpdb->last_error );
    }

    /**
     * Release a claim after the caller has proved that no primary effects
     * occurred. This is not a reconciliation path for ambiguous outcomes.
     */
    public function release_without_effects( IARF_Request_Idempotency_Claim $claim ) {
        if ( $this->release( $claim ) ) return true;
        return 1 === $this->checked_update( [
            'state' => 'retryable',
        ], [
            'id'            => $claim->id(),
            'state'         => 'processing',
            'claim_token'   => $claim->token(),
            'response_json' => '',
        ], [ '%s' ], [ '%d', '%s', '%s', '%s' ] );
    }

    public function replay( IARF_Request_Idempotency_Claim $claim ) {
        $response = is_array( $claim->response() ) ? $claim->response() : [];
        $response['idempotency_replay'] = true;
        $response['replayed'] = true;
        if ( $claim->is_checkpoint() ) $response['idempotency_checkpoint'] = true;
        return $response;
    }

    public static function payload_hash( array $payload ) {
        $payload = self::without_idempotency_key( $payload );
        self::sort_recursive( $payload );
        return hash( 'sha256', (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
    }

    public static function cleanup() {
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->query( $wpdb->prepare(
            'DELETE FROM %i WHERE expires_at <= %s LIMIT 1000',
            $table,
            gmdate( 'Y-m-d H:i:s' )
        ) );
    }

    /** @phpstan-impure */
    private function find( $actor_id, $operation, $key_hash ) {
        global $wpdb;
        $table = self::table();
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare(
                'SELECT * FROM %i WHERE actor_id = %d AND operation = %s AND key_hash = %s LIMIT 1',
                $table,
                $actor_id,
                $operation,
                $key_hash
            );
            if ( ! is_string( $prepared ) ) return self::error( 'idempotency_unavailable', 'The idempotency record could not be loaded.', 503 );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The preceding prepare is checked as a string before this read.
            $row = $wpdb->get_row( $prepared );
        } catch ( Throwable $throwable ) {
            return self::error( 'idempotency_unavailable', 'The idempotency record could not be loaded.', 503 );
        }
        if ( ! empty( $wpdb->last_error ) || ( null !== $row && ! is_object( $row ) ) ) {
            return self::error( 'idempotency_unavailable', 'The idempotency record could not be loaded.', 503 );
        }
        if ( null === $row ) return null;
        if ( ! $this->valid_row( $row, $actor_id, $operation, $key_hash ) ) {
            return self::error( 'idempotency_unavailable', 'The idempotency record could not be loaded.', 503 );
        }
        return $row;
    }

    private function valid_row( $row, $actor_id, $operation, $key_hash ) {
        $required = [
            'id',
            'actor_id',
            'operation',
            'key_hash',
            'payload_hash',
            'state',
            'http_status',
            'response_json',
            'claim_token',
            'created_at',
            'expires_at',
        ];
        foreach ( $required as $field ) {
            if ( ! property_exists( $row, $field ) ) return false;
        }
        if (
            null === self::positive_integer_value( $row->id )
            || self::integer_value( $row->actor_id ) !== (int) $actor_id
            || ! is_string( $row->operation )
            || $operation !== $row->operation
            || ! is_string( $row->key_hash )
            || $key_hash !== $row->key_hash
            || ! is_string( $row->payload_hash )
            || '' === $row->payload_hash
            || ! is_string( $row->state )
            || ! in_array( $row->state, [ 'processing', 'retryable', 'ambiguous', 'checkpointed', 'completed' ], true )
            || ! is_int( self::integer_value( $row->http_status ) )
            || self::integer_value( $row->http_status ) < 200
            || self::integer_value( $row->http_status ) > 299
            || ! is_string( $row->response_json )
            || ! is_string( $row->claim_token )
            || '' === $row->claim_token
            || ! is_string( $row->created_at )
            || '' === $row->created_at
            || ! is_string( $row->expires_at )
            || '' === $row->expires_at
        ) {
            return false;
        }
        if ( property_exists( $row, 'lease_expires_at' ) && null !== $row->lease_expires_at && ! is_string( $row->lease_expires_at ) ) {
            return false;
        }
        return true;
    }

    /** @phpstan-impure */
    private function delete_expired( $row, $now ) {
        global $wpdb;
        $table = self::table();
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare(
                'DELETE FROM %i WHERE id = %d AND state = %s AND claim_token = %s AND expires_at = %s AND expires_at <= %s',
                $table,
                (int) $row->id,
                (string) $row->state,
                (string) $row->claim_token,
                (string) $row->expires_at,
                $now
            );
            if ( ! is_string( $prepared ) ) return false;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The preceding prepare binds the identifier and all values.
            $deleted = $wpdb->query( $prepared );
        } catch ( Throwable $throwable ) {
            return false;
        }
        if ( ! empty( $wpdb->last_error ) || ! is_int( $deleted ) || ! in_array( $deleted, [ 0, 1 ], true ) ) {
            return false;
        }
        return $deleted;
    }

    /** @phpstan-impure */
    private function checked_update( array $data, array $where, array $formats, array $where_formats ) {
        global $wpdb;
        $table = self::table();
        $wpdb->last_error = '';
        try {
            $updated = $wpdb->update( $table, $data, $where, $formats, $where_formats );
        } catch ( Throwable $throwable ) {
            return false;
        }
        if ( ! empty( $wpdb->last_error ) || ! is_int( $updated ) || ! in_array( $updated, [ 0, 1 ], true ) ) {
            return false;
        }
        return $updated;
    }

    private static function positive_integer_value( $value ) {
        $integer = self::integer_value( $value );
        return null !== $integer && $integer > 0 ? $integer : null;
    }

    private static function integer_value( $value ) {
        if ( is_int( $value ) ) return $value;
        if ( ! is_string( $value ) || ! preg_match( '/^-?[0-9]+$/D', $value ) ) return null;

        $negative = '-' === $value[0];
        $digits = ltrim( $negative ? substr( $value, 1 ) : $value, '0' );
        if ( '' === $digits ) $digits = '0';
        $normalized = $negative && '0' !== $digits ? '-' . $digits : $digits;
        $limit = $negative ? substr( (string) PHP_INT_MIN, 1 ) : (string) PHP_INT_MAX;
        $magnitude = $negative ? substr( $normalized, 1 ) : $normalized;
        if ( strlen( $magnitude ) > strlen( $limit ) || ( strlen( $magnitude ) === strlen( $limit ) && strcmp( $magnitude, $limit ) > 0 ) ) {
            return null;
        }
        return (int) $normalized;
    }

    private function operation( $operation ) {
        $operation = trim( (string) $operation );
        return strlen( $operation ) <= 191 && preg_match( '~^[A-Za-z0-9_\-./:{}]+$~', $operation ) ? $operation : '';
    }

    private function now_mysql() { return gmdate( 'Y-m-d H:i:s' ); }
    private function encode_response( array $response ) {
        $json = wp_json_encode( $response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return is_string( $json ) && strlen( $json ) <= self::MAX_RESPONSE_BYTES ? $json : '';
    }
    private function decode_response( $json ) {
        $value = json_decode( (string) $json, true );
        return is_array( $value ) ? $value : null;
    }
    private static function without_idempotency_key( $value ) {
        if ( ! is_array( $value ) ) return $value;
        unset( $value['idempotency_key'] );
        foreach ( $value as $key => $child ) $value[ $key ] = self::without_idempotency_key( $child );
        return $value;
    }
    private static function sort_recursive( array &$value ) {
        if ( ! self::is_list( $value ) ) ksort( $value, SORT_STRING );
        foreach ( $value as &$child ) if ( is_array( $child ) ) self::sort_recursive( $child );
        unset( $child );
    }
    private static function is_list( array $value ) {
        return array_keys( $value ) === range( 0, count( $value ) - 1 );
    }
    private static function error( $code, $message, $status, array $extra = [] ) {
        return new WP_Error( $code, $message, array_merge( [ 'status' => (int) $status ], $extra ) );
    }
}
