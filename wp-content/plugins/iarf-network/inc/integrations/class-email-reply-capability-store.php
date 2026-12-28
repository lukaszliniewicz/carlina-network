<?php

if ( ! defined( 'ABSPATH' ) ) exit;

interface IARF_Email_Reply_Capability_Repository {
    public function insert( array $row );
    public function find_by_token_hash( string $token_hash );
    public function claim_issued( int $id, string $source_hash, int $now );
    public function reclaim_processing( int $id, string $source_hash, int $now, int $lease_before );
    public function finish( int $id, string $source_hash, string $state, string $result_json, int $now );
    public function release( int $id, string $source_hash, int $now );
    public function expire( int $id, int $now );
    public function cleanup( int $before, int $limit );
}

/**
 * An opaque lease returned only after a capability transition succeeds.
 */
final class IARF_Email_Reply_Claim {
    private $id;
    private $user_id;
    private $target_type;
    private $target_id;
    private $source_hash;
    private $fresh;
    private $result;

    public function __construct(
        $id,
        $user_id,
        $target_type,
        $target_id,
        $source_hash,
        $fresh,
        $result = null
    ) {
        $this->id = (int) $id;
        $this->user_id = (int) $user_id;
        $this->target_type = (string) $target_type;
        $this->target_id = (int) $target_id;
        $this->source_hash = (string) $source_hash;
        $this->fresh = (bool) $fresh;
        $this->result = $result;
    }

    public function id() { return $this->id; }
    public function user_id() { return $this->user_id; }
    public function target_type() { return $this->target_type; }
    public function target_id() { return $this->target_id; }
    public function source_hash() { return $this->source_hash; }
    public function is_fresh() { return $this->fresh; }
    public function is_idempotent() { return ! $this->fresh; }
    public function result() { return $this->result; }
}

/**
 * One notification address authorizes at most one domain mutation.
 *
 * The raw random token is returned once at issuance and is never persisted.
 * A source identifier becomes bound on the first atomic claim. The same source
 * can safely retry; a different source can never take over a released lease.
 */
final class IARF_Email_Reply_Capability_Store {
    /**
     * 160 random bits as 40 hex characters. A reply address carries the token
     * after "reply+", which must fit the 64 octets RFC 5321 allows for a local
     * part. Capabilities issued before this carry 256 bits and stay valid.
     */
    const TOKEN_BYTES = 20;

    private $repository;
    private $clock;
    private $random;
    private $processing_lease;

    public function __construct(
        IARF_Email_Reply_Capability_Repository $repository,
        $clock = null,
        $random = null,
        $processing_lease = 300
    ) {
        $this->repository = $repository;
        $this->clock = is_callable( $clock ) ? $clock : static fn() => time();
        $this->random = is_callable( $random ) ? $random : static fn( $bytes ) => random_bytes( $bytes );
        $this->processing_lease = max( 60, min( 900, (int) $processing_lease ) );
    }

    public function issue( $user_id, $target_type, $target_id, $ttl = null, $expected_sender = '' ) {
        $user_id = (int) $user_id;
        $target_id = (int) $target_id;
        $target_type = $this->key( $target_type );
        $expected_sender = strtolower( trim( (string) $expected_sender ) );
        if (
            $user_id <= 0
            || $target_id <= 0
            || ! in_array( $target_type, [ 'activity', 'message' ], true )
            || (
                $expected_sender !== ''
                && (
                    ! filter_var( $expected_sender, FILTER_VALIDATE_EMAIL )
                    || strlen( $expected_sender ) > 254
                )
            )
        ) {
            return $this->error( 'invalid_reply_capability', 400 );
        }

        $default_ttl = defined( 'DAY_IN_SECONDS' ) ? 30 * DAY_IN_SECONDS : 2592000;
        $minimum_ttl = defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600;
        $ttl = $ttl === null ? $default_ttl : (int) $ttl;
        $ttl = max( $minimum_ttl, min( $default_ttl, $ttl ) );
        $now = $this->now();

        for ( $attempt = 0; $attempt < 4; $attempt++ ) {
            try {
                $bytes = call_user_func( $this->random, self::TOKEN_BYTES );
            } catch ( Throwable $error ) {
                return $this->error( 'reply_capability_unavailable', 503 );
            }
            if ( ! is_string( $bytes ) || strlen( $bytes ) !== self::TOKEN_BYTES ) {
                return $this->error( 'reply_capability_unavailable', 503 );
            }

            $token = bin2hex( $bytes );
            $inserted = $this->repository->insert( [
                'token_hash'    => hash( 'sha256', $token ),
                'user_id'       => $user_id,
                'target_type'   => $target_type,
                'target_id'     => $target_id,
                'sender_hash'   => $expected_sender === '' ? '' : hash( 'sha256', $expected_sender ),
                'expires_at'    => $now + $ttl,
                'state'         => 'issued',
                'source_id_hash'=> '',
                'result_json'   => '',
                'attempts'      => 0,
                'processing_at' => 0,
                'consumed_at'   => 0,
                'created_at'    => $now,
                'updated_at'    => $now,
            ] );
            if ( $inserted ) return $token;
        }

        return $this->error( 'reply_capability_unavailable', 503 );
    }

    public function claim( $token, $source_id, $sender = '' ) {
        $token = strtolower( trim( (string) $token ) );
        $source_id = strtolower( trim( (string) $source_id ) );
        $sender = strtolower( trim( (string) $sender ) );
        if (
            ! preg_match( '/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/', $token )
            || ! preg_match( '/^email:[a-f0-9]{64}$/', $source_id )
            || (
                $sender !== ''
                && (
                    ! filter_var( $sender, FILTER_VALIDATE_EMAIL )
                    || strlen( $sender ) > 254
                )
            )
        ) {
            return $this->error( 'invalid_inbound_reply_token', 404 );
        }

        $token_hash = hash( 'sha256', $token );
        $source_hash = hash( 'sha256', $source_id );
        $now = $this->now();
        $lease_before = $now - $this->processing_lease;

        // A failed conditional update means another request won the transition.
        // Re-read a bounded number of times and classify the resulting state.
        for ( $attempt = 0; $attempt < 4; $attempt++ ) {
            $row = $this->repository->find_by_token_hash( $token_hash );
            if ( ! is_array( $row ) ) {
                return $this->error( 'invalid_inbound_reply_token', 404 );
            }
            $row = $this->normalize_row( $row );
            $state = $row['state'];
            if (
                $row['sender_hash'] !== ''
                && (
                    $sender === ''
                    || ! hash_equals( $row['sender_hash'], hash( 'sha256', $sender ) )
                )
            ) {
                return $this->error( 'inbound_reply_sender_mismatch', 403 );
            }
            $same_source = $row['source_id_hash'] !== ''
                && hash_equals( $row['source_id_hash'], $source_hash );

            if (
                $row['expires_at'] <= $now
                && (
                    $state === 'issued'
                    || ( $state === 'processing' && $row['processing_at'] < $lease_before )
                )
            ) {
                $this->repository->expire( $row['id'], $now );
                return $this->error( 'inbound_reply_token_expired', 410 );
            }

            if ( $state === 'issued' ) {
                if ( $row['source_id_hash'] !== '' && ! $same_source ) {
                    return $this->error( 'inbound_reply_token_used', 409 );
                }
                if ( $this->repository->claim_issued( $row['id'], $source_hash, $now ) ) {
                    return $this->fresh_claim( $row, $source_hash );
                }
                continue;
            }

            if ( $state === 'processing' ) {
                if ( ! $same_source ) return $this->error( 'inbound_reply_token_used', 409 );
                if (
                    $row['processing_at'] < $lease_before
                    && $this->repository->reclaim_processing(
                        $row['id'],
                        $source_hash,
                        $now,
                        $lease_before
                    )
                ) {
                    return $this->fresh_claim( $row, $source_hash );
                }
                return $this->error( 'inbound_reply_processing', 425 );
            }

            if ( $state === 'consumed' ) {
                if ( ! $same_source ) return $this->error( 'inbound_reply_token_used', 409 );
                $stored = $this->decode_result( $row['result_json'] );
                if ( ! is_array( $stored ) || ( $stored['kind'] ?? '' ) !== 'success' ) {
                    return $this->error( 'inbound_reply_state_invalid', 500 );
                }
                return new IARF_Email_Reply_Claim(
                    $row['id'],
                    $row['user_id'],
                    $row['target_type'],
                    $row['target_id'],
                    $source_hash,
                    false,
                    $stored['value'] ?? []
                );
            }

            if ( $state === 'revoked' ) {
                if ( ! $same_source ) return $this->error( 'inbound_reply_token_used', 409 );
                $stored = $this->decode_result( $row['result_json'] );
                if ( is_array( $stored ) && ( $stored['kind'] ?? '' ) === 'error' ) {
                    return new WP_Error(
                        $this->key( $stored['code'] ?? 'inbound_reply_rejected' ),
                        (string) ( $stored['message'] ?? 'This reply is no longer permitted.' ),
                        [ 'status' => max( 400, min( 499, (int) ( $stored['status'] ?? 403 ) ) ) ]
                    );
                }
                return $this->error( 'inbound_reply_rejected', 403 );
            }

            if ( $state === 'expired' ) return $this->error( 'inbound_reply_token_expired', 410 );
            return $this->error( 'inbound_reply_state_invalid', 500 );
        }

        return $this->error( 'inbound_reply_processing', 425 );
    }

    public function complete( IARF_Email_Reply_Claim $claim, array $result ) {
        if ( ! $claim->is_fresh() ) return true;
        $safe_result = $this->bounded_result( $result );
        $encoded = $this->encode_result( [ 'kind' => 'success', 'value' => $safe_result ] );
        if ( $encoded === '' ) return false;
        return (bool) $this->repository->finish(
            $claim->id(),
            $claim->source_hash(),
            'consumed',
            $encoded,
            $this->now()
        );
    }

    public function reject( IARF_Email_Reply_Claim $claim, $error ) {
        if ( ! $claim->is_fresh() || ! is_wp_error( $error ) ) return false;
        $data = method_exists( $error, 'get_error_data' ) ? $error->get_error_data() : [];
        $message = method_exists( $error, 'get_error_message' )
            ? (string) $error->get_error_message()
            : 'This reply is no longer permitted.';
        $message = function_exists( 'sanitize_text_field' )
            ? sanitize_text_field( $message )
            : trim( strip_tags( $message ) );
        $encoded = $this->encode_result( [
            'kind'    => 'error',
            'code'    => $this->key( $error->get_error_code() ?: 'inbound_reply_rejected' ),
            'message' => substr( $message, 0, 240 ),
            'status'  => max( 400, min( 499, (int) ( is_array( $data ) ? ( $data['status'] ?? 403 ) : 403 ) ) ),
        ] );
        if ( $encoded === '' ) return false;
        return (bool) $this->repository->finish(
            $claim->id(),
            $claim->source_hash(),
            'revoked',
            $encoded,
            $this->now()
        );
    }

    public function release( IARF_Email_Reply_Claim $claim ) {
        if ( ! $claim->is_fresh() ) return true;
        return (bool) $this->repository->release(
            $claim->id(),
            $claim->source_hash(),
            $this->now()
        );
    }

    public function cleanup( $retention = null, $limit = 1000 ) {
        $default = defined( 'DAY_IN_SECONDS' ) ? 30 * DAY_IN_SECONDS : 2592000;
        $retention = $retention === null ? $default : max( $default, (int) $retention );
        return (int) $this->repository->cleanup(
            $this->now() - $retention,
            max( 1, min( 5000, (int) $limit ) )
        );
    }

    private function fresh_claim( array $row, $source_hash ) {
        return new IARF_Email_Reply_Claim(
            $row['id'],
            $row['user_id'],
            $row['target_type'],
            $row['target_id'],
            $source_hash,
            true
        );
    }

    private function normalize_row( array $row ) {
        foreach ( [ 'id', 'user_id', 'target_id', 'expires_at', 'attempts', 'processing_at', 'consumed_at', 'created_at', 'updated_at' ] as $key ) {
            $value = $row[ $key ] ?? 0;
            $row[ $key ] = is_numeric( $value ) ? (int) $value : (int) strtotime( (string) $value . ' UTC' );
        }
        $row['target_type'] = $this->key( $row['target_type'] ?? '' );
        $row['state'] = $this->key( $row['state'] ?? '' );
        $row['sender_hash'] = strtolower( (string) ( $row['sender_hash'] ?? '' ) );
        $row['source_id_hash'] = strtolower( (string) ( $row['source_id_hash'] ?? '' ) );
        $row['result_json'] = (string) ( $row['result_json'] ?? '' );
        return $row;
    }

    private function bounded_result( array $value, $depth = 0 ) {
        if ( $depth > 3 ) return null;
        $bounded = [];
        $count = 0;
        foreach ( $value as $key => $item ) {
            if ( ++$count > 32 ) break;
            $safe_key = is_int( $key ) ? $key : substr( $this->key( $key ), 0, 64 );
            if ( is_array( $item ) ) {
                $bounded[ $safe_key ] = $this->bounded_result( $item, $depth + 1 );
            } elseif ( is_bool( $item ) || is_int( $item ) || is_float( $item ) || $item === null ) {
                $bounded[ $safe_key ] = $item;
            } elseif ( is_scalar( $item ) ) {
                $bounded[ $safe_key ] = substr( (string) $item, 0, 1024 );
            }
        }
        return $bounded;
    }

    private function encode_result( array $result ) {
        $encoded = function_exists( 'wp_json_encode' )
            ? wp_json_encode( $result )
            : json_encode( $result );
        return is_string( $encoded ) && strlen( $encoded ) <= 8192 ? $encoded : '';
    }

    private function decode_result( $encoded ) {
        if ( ! is_string( $encoded ) || $encoded === '' || strlen( $encoded ) > 8192 ) return null;
        $decoded = json_decode( $encoded, true, 8 );
        return is_array( $decoded ) ? $decoded : null;
    }

    private function now() {
        return max( 1, (int) call_user_func( $this->clock ) );
    }

    private function key( $value ) {
        return function_exists( 'sanitize_key' )
            ? sanitize_key( (string) $value )
            : preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
    }

    private function error( $code, $status ) {
        $messages = [
            'invalid_reply_capability'       => 'The reply target is invalid.',
            'reply_capability_unavailable'   => 'Reply by email is temporarily unavailable.',
            'invalid_inbound_reply_token'    => 'The reply address is not valid.',
            'inbound_reply_sender_mismatch'  => 'The sender does not match the intended recipient.',
            'inbound_reply_token_expired'    => 'This reply address has expired.',
            'inbound_reply_token_used'       => 'This reply address has already been used.',
            'inbound_reply_processing'       => 'This reply is still being processed.',
            'inbound_reply_rejected'         => 'This reply is no longer permitted.',
            'inbound_reply_state_invalid'    => 'The reply could not be processed safely.',
        ];
        return new WP_Error(
            (string) $code,
            $messages[ $code ] ?? 'The reply could not be processed.',
            [ 'status' => (int) $status ]
        );
    }
}

/**
 * WordPress/MySQL repository. Every state change has a conditional WHERE
 * clause, so concurrent workers cannot both acquire or complete a token.
 */
final class IARF_WordPress_Email_Reply_Capability_Repository implements IARF_Email_Reply_Capability_Repository {
    private $table;

    public function __construct( $table = '' ) {
        global $wpdb;
        $this->table = $table !== '' ? (string) $table : $wpdb->prefix . 'iarf_email_reply_capabilities';
    }

    public function insert( array $row ) {
        global $wpdb;
        $inserted = $wpdb->insert( $this->table, [
            'token_hash'     => (string) $row['token_hash'],
            'user_id'        => (int) $row['user_id'],
            'target_type'    => (string) $row['target_type'],
            'target_id'      => (int) $row['target_id'],
            'sender_hash'    => (string) ( $row['sender_hash'] ?? '' ),
            'expires_at'     => $this->date( $row['expires_at'] ),
            'state'          => 'issued',
            'source_id_hash' => null,
            'result_json'    => null,
            'attempts'       => 0,
            'processing_at'  => null,
            'consumed_at'    => null,
            'created_at'     => $this->date( $row['created_at'] ),
            'updated_at'     => $this->date( $row['updated_at'] ),
        ] );
        return $inserted === 1 ? (int) $wpdb->insert_id : false;
    }

    public function find_by_token_hash( string $token_hash ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, token_hash, user_id, target_type, target_id, sender_hash, expires_at, state,
                    source_id_hash, result_json, attempts, processing_at, consumed_at,
                    created_at, updated_at
             FROM {$this->table}
             WHERE token_hash = %s
             LIMIT 1",
            $token_hash
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    public function claim_issued( int $id, string $source_hash, int $now ) {
        global $wpdb;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table}
             SET state = 'processing',
                 source_id_hash = COALESCE(source_id_hash, %s),
                 processing_at = %s,
                 attempts = attempts + 1,
                 updated_at = %s
             WHERE id = %d
               AND state = 'issued'
               AND expires_at > %s
               AND (source_id_hash IS NULL OR source_id_hash = %s)",
            $source_hash,
            $this->date( $now ),
            $this->date( $now ),
            $id,
            $this->date( $now ),
            $source_hash
        ) );
    }

    public function reclaim_processing( int $id, string $source_hash, int $now, int $lease_before ) {
        global $wpdb;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table}
             SET processing_at = %s, attempts = attempts + 1, updated_at = %s
             WHERE id = %d
               AND state = 'processing'
               AND source_id_hash = %s
               AND processing_at < %s",
            $this->date( $now ),
            $this->date( $now ),
            $id,
            $source_hash,
            $this->date( $lease_before )
        ) );
    }

    public function finish( int $id, string $source_hash, string $state, string $result_json, int $now ) {
        global $wpdb;
        if ( ! in_array( $state, [ 'consumed', 'revoked' ], true ) ) return false;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table}
             SET state = %s,
                 result_json = %s,
                 processing_at = NULL,
                 consumed_at = %s,
                 updated_at = %s
             WHERE id = %d
               AND state = 'processing'
               AND source_id_hash = %s",
            $state,
            $result_json,
            $this->date( $now ),
            $this->date( $now ),
            $id,
            $source_hash
        ) );
    }

    public function release( int $id, string $source_hash, int $now ) {
        global $wpdb;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table}
             SET state = 'issued', processing_at = NULL, updated_at = %s
             WHERE id = %d
               AND state = 'processing'
               AND source_id_hash = %s",
            $this->date( $now ),
            $id,
            $source_hash
        ) );
    }

    public function expire( int $id, int $now ) {
        global $wpdb;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table}
             SET state = 'expired', processing_at = NULL, updated_at = %s
             WHERE id = %d
               AND state IN ('issued', 'processing')
               AND expires_at <= %s",
            $this->date( $now ),
            $id,
            $this->date( $now )
        ) );
    }

    public function cleanup( int $before, int $limit ) {
        global $wpdb;
        $deleted = $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$this->table}
             WHERE state IN ('consumed', 'revoked', 'expired')
               AND updated_at < %s
             LIMIT %d",
            $this->date( $before ),
            max( 1, min( 5000, $limit ) )
        ) );
        return $deleted === false ? 0 : (int) $deleted;
    }

    private function date( $timestamp ) {
        return gmdate( 'Y-m-d H:i:s', (int) $timestamp );
    }
}

if ( ! defined( 'IARF_EMAIL_REPLY_CAPABILITY_DB_VERSION' ) ) {
    define( 'IARF_EMAIL_REPLY_CAPABILITY_DB_VERSION', '1.0.0' );
}

function iarf_email_reply_capability_table() {
    global $wpdb;
    return $wpdb->prefix . 'iarf_email_reply_capabilities';
}

function iarf_install_email_reply_capability_schema() {
    // The stored version is read before upgrade.php is loaded, so an ordinary request loads nothing.
    if (
        ! function_exists( 'get_option' )
        || ! function_exists( 'update_option' )
        || IARF_Schema_Version::is_current( 'iarf_email_reply_capability_db_version', IARF_EMAIL_REPLY_CAPABILITY_DB_VERSION )
    ) {
        return;
    }
    if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    }
    if ( ! function_exists( 'dbDelta' ) ) {
        return;
    }

    global $wpdb;
    $table = iarf_email_reply_capability_table();
    $charset_collate = $wpdb->get_charset_collate();
    dbDelta( "CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        token_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        user_id bigint(20) unsigned NOT NULL,
        target_type varchar(16) NOT NULL,
        target_id bigint(20) unsigned NOT NULL,
        sender_hash char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
        expires_at datetime NOT NULL,
        state varchar(16) NOT NULL DEFAULT 'issued',
        source_id_hash char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
        result_json longtext DEFAULT NULL,
        attempts smallint(5) unsigned NOT NULL DEFAULT 0,
        processing_at datetime DEFAULT NULL,
        consumed_at datetime DEFAULT NULL,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY token_hash (token_hash),
        KEY state_expires (state, expires_at),
        KEY user_target (user_id, target_type, target_id),
        KEY source_state (source_id_hash, state)
    ) {$charset_collate};" );

    $installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
    if ( $installed === $table ) {
        update_option(
            'iarf_email_reply_capability_db_version',
            IARF_EMAIL_REPLY_CAPABILITY_DB_VERSION,
            true
        );
    } else {
        error_log( 'iarf-network: email-reply capability schema installation failed.' );
    }
}

function iarf_cleanup_email_reply_capabilities() {
    $store = $GLOBALS['iarf_email_reply_capability_store'] ?? null;
    return $store instanceof IARF_Email_Reply_Capability_Store ? $store->cleanup() : 0;
}

if ( function_exists( 'add_action' ) ) {
    add_action( 'init', 'iarf_install_email_reply_capability_schema', 5 );
    add_action( 'iarf_email_reply_capability_cleanup', 'iarf_cleanup_email_reply_capabilities' );
    add_action( 'init', static function() {
        $hook = 'iarf_email_reply_capability_cleanup';
        if ( IARF_Recurring_Job_Check::fresh( 'email_reply_capability_cleanup' ) ) return;
        IARF_Recurring_Job_Check::mark( 'email_reply_capability_cleanup' );
        if ( function_exists( 'as_schedule_recurring_action' ) ) {
            if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( $hook, [], 'iarf-integrations' ) ) {
                as_schedule_recurring_action(
                    time() + ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ),
                    defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400,
                    $hook,
                    [],
                    'iarf-integrations',
                    true
                );
            }
        } elseif ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( $hook ) ) {
            wp_schedule_event(
                time() + ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ),
                'daily',
                $hook
            );
        }
    }, 25 );
}

/** Removes reply tokens that expired more than 90 days ago. Only a run with --apply changes rows; the daily job never does. */
final class IARF_Email_Reply_Token_Prune {
	/** Ninety days: a token that expired this long ago is no longer useful to anyone. */
	public const KEEP_SECONDS = 7776000;
	private const BATCH = 500;
	/** Every state a token can be in: the index on (state, expires_at) serves each one. */
	private const STATES = "'issued', 'processing', 'consumed', 'revoked', 'expired'";

	public static function cli( array $args, array $assoc_args, ?int $now = null ): void {
		global $wpdb;
		$table = iarf_email_reply_capability_table();
		$expired_before = gmdate( 'Y-m-d H:i:s', ( $now ?? time() ) - self::KEEP_SECONDS );
		if ( ! isset( $assoc_args['apply'] ) ) {
			$count = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE state IN (" . self::STATES . ') AND expires_at < %s',
				$expired_before
			) );
			WP_CLI::log( sprintf( 'Reply tokens that expired before %s UTC: %d', $expired_before, $count ) );
			WP_CLI::log( 'Counted only. Run again with --apply to remove them.' );
			return;
		}
		$removed = 0;
		do {
			$batch = (int) $wpdb->query( $wpdb->prepare(
				"DELETE FROM {$table} WHERE state IN (" . self::STATES . ') AND expires_at < %s LIMIT %d',
				$expired_before,
				self::BATCH
			) );
			$removed += $batch;
		} while ( self::BATCH === $batch );
		WP_CLI::log( sprintf( 'Removed reply tokens: %d', $removed ) );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'iarf-network reply-tokens prune', static fn( $args, $assoc_args ) => IARF_Email_Reply_Token_Prune::cli( $args, $assoc_args ) );
}
