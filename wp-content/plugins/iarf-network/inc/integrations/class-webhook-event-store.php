<?php

if ( ! defined( 'ABSPATH' ) ) exit;

interface IARF_Webhook_Event_Repository {
    public function insert_processing( array $row );
    public function find( string $provider, string $event_key );
    public function reclaim( int $id, int $now, int $lease_before );
    public function finish( int $id, string $state, string $result_json, int $now );
    public function release( int $id, int $now );
    public function claim_retryable( int $id, int $now );
    public function cleanup( int $before, int $limit );
}

final class IARF_Webhook_Event_Claim {
    private $id;
    private $provider;
    private $event_type;
    private $fresh;
    private $result;

    public function __construct( $id, $provider, $event_type, $fresh, $result = null ) {
        $this->id = (int) $id;
        $this->provider = (string) $provider;
        $this->event_type = (string) $event_type;
        $this->fresh = (bool) $fresh;
        $this->result = $result;
    }

    public function id() { return $this->id; }
    public function provider() { return $this->provider; }
    public function event_type() { return $this->event_type; }
    public function is_fresh() { return $this->fresh; }
    public function is_idempotent() { return ! $this->fresh; }
    public function result() { return $this->result; }
}

/**
 * Durable event-id/result ledger shared by external webhook adapters.
 */
final class IARF_Webhook_Event_Store {
    private $repository;
    private $clock;
    private $processing_lease;

    public function __construct(
        IARF_Webhook_Event_Repository $repository,
        $clock = null,
        $processing_lease = 300
    ) {
        $this->repository = $repository;
        $this->clock = is_callable( $clock ) ? $clock : static fn() => time();
        $this->processing_lease = max( 60, min( 900, (int) $processing_lease ) );
    }

    public function claim( $provider, $event_id, $event_type, $account_id, $body_hash ) {
        $provider = $this->key( $provider );
        $event_id = trim( (string) $event_id );
        $event_type = $this->event_type( $event_type );
        $account_id = trim( (string) $account_id );
        $body_hash = strtolower( trim( (string) $body_hash ) );
        if (
            $provider === ''
            || $event_id === ''
            || strlen( $event_id ) > 512
            || $event_type === ''
            || strlen( $account_id ) > 512
            || ! preg_match( '/^[a-f0-9]{64}$/', $body_hash )
        ) {
            return $this->error( 'invalid_webhook_event', 400 );
        }

        $event_key = hash( 'sha256', $event_id );
        $account_hash = $account_id === '' ? '' : hash( 'sha256', $account_id );
        $now = $this->now();
        $row = [
            'provider'       => $provider,
            'event_key'      => $event_key,
            'event_type'     => $event_type,
            'account_hash'   => $account_hash,
            'body_hash'      => $body_hash,
            'state'          => 'processing',
            'result_json'    => '',
            'attempts'       => 1,
            'processing_at'  => $now,
            'completed_at'   => 0,
            'created_at'     => $now,
            'updated_at'     => $now,
        ];
        $inserted = $this->repository->insert_processing( $row );
        if ( $inserted ) {
            return new IARF_Webhook_Event_Claim( $inserted, $provider, $event_type, true );
        }

        $lease_before = $now - $this->processing_lease;
        for ( $attempt = 0; $attempt < 4; $attempt++ ) {
            $existing = $this->repository->find( $provider, $event_key );
            if ( ! is_array( $existing ) ) return $this->error( 'webhook_event_unavailable', 503 );
            $existing = $this->normalize_row( $existing );
            if (
                ! hash_equals( $existing['body_hash'], $body_hash )
                || ! hash_equals( $existing['account_hash'], $account_hash )
                || ! hash_equals( $existing['event_type'], $event_type )
            ) {
                return $this->error( 'webhook_event_conflict', 409 );
            }

            if ( $existing['state'] === 'completed' ) {
                $stored = $this->decode( $existing['result_json'] );
                if ( ! is_array( $stored ) || ( $stored['kind'] ?? '' ) !== 'success' ) {
                    return $this->error( 'webhook_event_unavailable', 503 );
                }
                return new IARF_Webhook_Event_Claim(
                    $existing['id'],
                    $provider,
                    $event_type,
                    false,
                    $stored['value'] ?? []
                );
            }

            if ( $existing['state'] === 'rejected' ) {
                $stored = $this->decode( $existing['result_json'] );
                if ( is_array( $stored ) && ( $stored['kind'] ?? '' ) === 'error' ) {
                    return new WP_Error(
                        $this->key( $stored['code'] ?? 'webhook_event_rejected' ),
                        (string) ( $stored['message'] ?? 'The webhook event was rejected.' ),
                        [ 'status' => max( 400, min( 499, (int) ( $stored['status'] ?? 422 ) ) ) ]
                    );
                }
                return $this->error( 'webhook_event_rejected', 422 );
            }

            if ( $existing['state'] === 'retryable' ) {
                if ( $this->repository->claim_retryable( $existing['id'], $now ) ) {
                    return new IARF_Webhook_Event_Claim(
                        $existing['id'],
                        $provider,
                        $event_type,
                        true
                    );
                }
                continue;
            }

            if ( $existing['state'] === 'processing' ) {
                if (
                    $existing['processing_at'] < $lease_before
                    && $this->repository->reclaim(
                        $existing['id'],
                        $now,
                        $lease_before
                    )
                ) {
                    return new IARF_Webhook_Event_Claim(
                        $existing['id'],
                        $provider,
                        $event_type,
                        true
                    );
                }
                return $this->error( 'webhook_event_processing', 425 );
            }

            return $this->error( 'webhook_event_unavailable', 503 );
        }

        return $this->error( 'webhook_event_processing', 425 );
    }

    public function complete( IARF_Webhook_Event_Claim $claim, array $result ) {
        if ( ! $claim->is_fresh() ) return true;
        $encoded = $this->encode( [
            'kind' => 'success',
            'value'=> $this->bounded( $result ),
        ] );
        return $encoded !== '' && (bool) $this->repository->finish(
            $claim->id(),
            'completed',
            $encoded,
            $this->now()
        );
    }

    public function reject( IARF_Webhook_Event_Claim $claim, $error ) {
        if ( ! $claim->is_fresh() || ! is_wp_error( $error ) ) return false;
        $data = method_exists( $error, 'get_error_data' ) ? $error->get_error_data() : [];
        $message = method_exists( $error, 'get_error_message' )
            ? (string) $error->get_error_message()
            : 'The webhook event was rejected.';
        $message = function_exists( 'sanitize_text_field' )
            ? sanitize_text_field( $message )
            : trim( strip_tags( $message ) );
        $encoded = $this->encode( [
            'kind'    => 'error',
            'code'    => $this->key( $error->get_error_code() ?: 'webhook_event_rejected' ),
            'message' => substr( $message, 0, 240 ),
            'status'  => max( 400, min( 499, (int) ( is_array( $data ) ? ( $data['status'] ?? 422 ) : 422 ) ) ),
        ] );
        return $encoded !== '' && (bool) $this->repository->finish(
            $claim->id(),
            'rejected',
            $encoded,
            $this->now()
        );
    }

    public function release( IARF_Webhook_Event_Claim $claim ) {
        return ! $claim->is_fresh()
            || (bool) $this->repository->release( $claim->id(), $this->now() );
    }

    public function cleanup( $retention = null, $limit = 1000 ) {
        $day = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
        $retention = $retention === null ? 90 * $day : max( 7 * $day, (int) $retention );
        return (int) $this->repository->cleanup(
            $this->now() - $retention,
            max( 1, min( 5000, (int) $limit ) )
        );
    }

    private function normalize_row( array $row ) {
        foreach ( [ 'id', 'attempts', 'processing_at', 'completed_at', 'created_at', 'updated_at' ] as $key ) {
            $value = $row[ $key ] ?? 0;
            $row[ $key ] = is_numeric( $value )
                ? (int) $value
                : (int) strtotime( (string) $value . ' UTC' );
        }
        foreach ( [ 'provider', 'state' ] as $key ) $row[ $key ] = $this->key( $row[ $key ] ?? '' );
        $row['event_type'] = $this->event_type( $row['event_type'] ?? '' );
        foreach ( [ 'event_key', 'account_hash', 'body_hash' ] as $key ) {
            $row[ $key ] = strtolower( (string) ( $row[ $key ] ?? '' ) );
        }
        $row['result_json'] = (string) ( $row['result_json'] ?? '' );
        return $row;
    }

    private function bounded( array $value, $depth = 0 ) {
        if ( $depth > 3 ) return null;
        $result = [];
        $count = 0;
        foreach ( $value as $key => $item ) {
            if ( ++$count > 32 ) break;
            $safe_key = is_int( $key )
                ? $key
                : substr( preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $key ), 0, 64 );
            if ( ! is_int( $safe_key ) && $safe_key === '' ) continue;
            if ( is_array( $item ) ) $result[ $safe_key ] = $this->bounded( $item, $depth + 1 );
            elseif ( is_bool( $item ) || is_int( $item ) || is_float( $item ) || $item === null ) $result[ $safe_key ] = $item;
            elseif ( is_scalar( $item ) ) $result[ $safe_key ] = substr( (string) $item, 0, 1024 );
        }
        return $result;
    }

    private function encode( array $value ) {
        $encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $value ) : json_encode( $value );
        return is_string( $encoded ) && strlen( $encoded ) <= 16384 ? $encoded : '';
    }

    private function decode( $value ) {
        if ( ! is_string( $value ) || $value === '' || strlen( $value ) > 16384 ) return null;
        $decoded = json_decode( $value, true, 8 );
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

    private function event_type( $value ) {
        return preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $value );
    }

    private function error( $code, $status ) {
        $messages = [
            'invalid_webhook_event'     => 'The webhook event is invalid.',
            'webhook_event_conflict'    => 'The webhook event identifier conflicts with an earlier event.',
            'webhook_event_processing'  => 'The webhook event is still being processed.',
            'webhook_event_rejected'    => 'The webhook event was rejected.',
            'webhook_event_unavailable' => 'The webhook event could not be processed safely.',
        ];
        return new WP_Error(
            $code,
            $messages[ $code ] ?? 'The webhook event could not be processed.',
            [ 'status' => (int) $status ]
        );
    }
}

final class IARF_WordPress_Webhook_Event_Repository implements IARF_Webhook_Event_Repository {
    private $table;

    public function __construct( $table = '' ) {
        global $wpdb;
        $this->table = $table !== '' ? (string) $table : $wpdb->prefix . 'iarf_webhook_events';
    }

    public function insert_processing( array $row ) {
        global $wpdb;
        $inserted = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$this->table}
                (provider, event_key, event_type, account_hash, body_hash, state,
                 attempts, processing_at, created_at, updated_at)
             VALUES (%s, %s, %s, NULLIF(%s, ''), %s, 'processing', 1, %s, %s, %s)",
            $row['provider'],
            $row['event_key'],
            $row['event_type'],
            $row['account_hash'],
            $row['body_hash'],
            $this->date( $row['processing_at'] ),
            $this->date( $row['created_at'] ),
            $this->date( $row['updated_at'] )
        ) );
        return 1 === (int) $inserted ? (int) $wpdb->insert_id : false;
    }

    public function find( string $provider, string $event_key ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, provider, event_key, event_type, account_hash, body_hash,
                    state, result_json, attempts, processing_at, completed_at,
                    created_at, updated_at
             FROM {$this->table}
             WHERE provider = %s AND event_key = %s
             LIMIT 1",
            $provider,
            $event_key
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    public function reclaim( int $id, int $now, int $lease_before ) {
        global $wpdb;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table}
             SET processing_at = %s, attempts = attempts + 1, updated_at = %s
             WHERE id = %d AND state = 'processing' AND processing_at < %s",
            $this->date( $now ),
            $this->date( $now ),
            $id,
            $this->date( $lease_before )
        ) );
    }

    public function finish( int $id, string $state, string $result_json, int $now ) {
        global $wpdb;
        if ( ! in_array( $state, [ 'completed', 'rejected' ], true ) ) return false;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table}
             SET state = %s, result_json = %s, processing_at = NULL,
                 completed_at = %s, updated_at = %s
             WHERE id = %d AND state = 'processing'",
            $state,
            $result_json,
            $this->date( $now ),
            $this->date( $now ),
            $id
        ) );
    }

    public function release( int $id, int $now ) {
        global $wpdb;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table}
             SET state = 'retryable', processing_at = NULL, updated_at = %s
             WHERE id = %d AND state = 'processing'",
            $this->date( $now ),
            $id
        ) );
    }

    public function claim_retryable( int $id, int $now ) {
        global $wpdb;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table}
             SET state = 'processing', processing_at = %s,
                 attempts = attempts + 1, updated_at = %s
             WHERE id = %d AND state = 'retryable'",
            $this->date( $now ),
            $this->date( $now ),
            $id
        ) );
    }

    public function cleanup( int $before, int $limit ) {
        global $wpdb;
        $deleted = $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$this->table}
             WHERE state IN ('completed', 'rejected')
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

if ( ! defined( 'IARF_WEBHOOK_EVENT_DB_VERSION' ) ) {
    define( 'IARF_WEBHOOK_EVENT_DB_VERSION', '1.0.0' );
}

function iarf_webhook_event_table() {
    global $wpdb;
    return $wpdb->prefix . 'iarf_webhook_events';
}

function iarf_install_webhook_event_schema() {
    // The stored version is read before upgrade.php is loaded, so an ordinary request loads nothing.
    if (
        ! function_exists( 'get_option' )
        || ! function_exists( 'update_option' )
        || IARF_Schema_Version::is_current( 'iarf_webhook_event_db_version', IARF_WEBHOOK_EVENT_DB_VERSION )
    ) return;
    if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    }
    if ( ! function_exists( 'dbDelta' ) ) return;

    global $wpdb;
    $table = iarf_webhook_event_table();
    $charset_collate = $wpdb->get_charset_collate();
    dbDelta( "CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        provider varchar(32) NOT NULL,
        event_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        event_type varchar(128) NOT NULL,
        account_hash char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
        body_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        state varchar(16) NOT NULL DEFAULT 'processing',
        result_json longtext DEFAULT NULL,
        attempts smallint(5) unsigned NOT NULL DEFAULT 1,
        processing_at datetime DEFAULT NULL,
        completed_at datetime DEFAULT NULL,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY provider_event (provider, event_key),
        KEY state_updated (state, updated_at),
        KEY event_type (provider, event_type)
    ) {$charset_collate};" );
    $installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
    if ( $installed === $table ) {
        update_option( 'iarf_webhook_event_db_version', IARF_WEBHOOK_EVENT_DB_VERSION, true );
    } else {
        error_log( 'iarf-network: webhook event ledger installation failed.' );
    }
}

function iarf_cleanup_webhook_events() {
    $store = $GLOBALS['iarf_webhook_event_store'] ?? null;
    return $store instanceof IARF_Webhook_Event_Store ? $store->cleanup() : 0;
}

if ( function_exists( 'add_action' ) ) {
    add_action( 'init', 'iarf_install_webhook_event_schema', 5 );
    add_action( 'iarf_webhook_event_cleanup', 'iarf_cleanup_webhook_events' );
    add_action( 'init', static function() {
        $hook = 'iarf_webhook_event_cleanup';
        if ( IARF_Recurring_Job_Check::fresh( 'webhook_event_cleanup' ) ) return;
        IARF_Recurring_Job_Check::mark( 'webhook_event_cleanup' );
        $day = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
        if ( function_exists( 'as_schedule_recurring_action' ) ) {
            if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( $hook, [], 'iarf-integrations' ) ) {
                as_schedule_recurring_action( time() + $day, $day, $hook, [], 'iarf-integrations', true );
            }
        } elseif ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( $hook ) ) {
            wp_schedule_event( time() + $day, 'daily', $hook );
        }
    }, 25 );
}
