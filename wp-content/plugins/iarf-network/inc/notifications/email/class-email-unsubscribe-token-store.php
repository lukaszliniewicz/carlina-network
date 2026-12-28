<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Hash-only storage for single-use RFC 8058 capability tokens. */
class IARF_Email_Unsubscribe_Token_Store {
    private $wpdb;
    private $clock;
    private $memory;
    private $available;

    public function __construct( $wpdb = null, &$memory = null, $clock = null ) {
        $this->wpdb = $wpdb ?: ( $GLOBALS['wpdb'] ?? null );
        $this->clock = is_callable( $clock ) ? $clock : static function() { return time(); };
        if ( null === $memory ) $memory = [];
        $this->memory =& $memory;
        $this->available = ! $this->wpdb;
        if ( $this->wpdb ) $this->available = class_exists( 'IARF_Email_Schema' ) && IARF_Email_Schema::is_ready( $this->wpdb );
    }

    public function is_available() { return (bool) $this->available; }

    public function issue( array $args ) {
        if ( ! $this->available ) return false;
        $email_hash = strtolower( trim( (string) ( $args['email_hash'] ?? '' ) ) );
        $stream = sanitize_key( (string) ( $args['stream'] ?? '' ) );
        $scope = IARF_Email_Suppression_Repository::valid_scope( $args['scope'] ?? '' );
        if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $email_hash ) || ! class_exists( 'IARF_Email_Stream_Registry' ) || ! IARF_Email_Stream_Registry::has( $stream ) ) return false;
        $policy = IARF_Email_Stream_Registry::get( $stream );
        if ( empty( $policy['one_click'] ) || '' === $scope ) return false;
        try { $raw = bin2hex( random_bytes( 32 ) ); } catch ( Throwable $error ) { return false; }
        if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $raw ) ) return false;
        $now = $this->now();
        $expires = $now + max( HOUR_IN_SECONDS, min( 90 * DAY_IN_SECONDS, (int) ( $args['ttl'] ?? 30 * DAY_IN_SECONDS ) ) );
        $row = [
            'token_hash' => hash( 'sha256', $raw ),
            'email_hash' => $email_hash,
            'user_id' => max( 0, (int) ( $args['user_id'] ?? 0 ) ),
            'stream' => $stream,
            'scope' => $scope,
            'expires_at' => gmdate( 'Y-m-d H:i:s', $expires ),
            'consumed_at' => null,
            'consumed_result' => '',
            'message_identity' => self::safe_message_identity( $args['message_identity'] ?? '' ),
            'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
        ];
        if ( $this->wpdb ) {
            $inserted = $this->wpdb->insert( IARF_Email_Schema::token_table( $this->wpdb ), $row );
            return false === $inserted ? false : [ 'token' => $raw, 'id' => (int) $this->wpdb->insert_id, 'expires_at' => $row['expires_at'] ];
        }
        $id = count( $this->memory ) + 1;
        $row['id'] = $id;
        $this->memory[ $id ] = $row;
        return [ 'token' => $raw, 'id' => $id, 'expires_at' => $row['expires_at'] ];
    }

    /** Return opaque-token status without returning token/hash data. */
    public function inspect( $raw ) {
        $hash = self::hash_token( $raw );
        if ( '' === $hash || ! $this->available ) return [ 'status' => '' === $hash ? 'invalid' : 'unavailable' ];
        $row = $this->find_by_hash( $hash );
        if ( ! $row ) return [ 'status' => 'invalid' ];
        if ( ! empty( $row['consumed_at'] ) ) return [ 'status' => 'replay' ];
        if ( strtotime( (string) $row['expires_at'] ) <= $this->now() ) return [ 'status' => 'expired' ];
        return [ 'status' => 'valid', 'record' => $this->public_record( $row ) ];
    }

    /**
     * Atomically consume and, when supplied, apply the bound suppression. A
     * used link within its life applies the suppression again and reports the
     * same generic replay, so the callback must be idempotent. A used link past
     * its life applies nothing.
     */
    public function consume( $raw, $callback = null ) {
        $hash = self::hash_token( $raw );
        if ( '' === $hash || ! $this->available ) return [ 'status' => '' === $hash ? 'invalid' : 'unavailable' ];
        if ( $this->wpdb ) {
            $table = IARF_Email_Schema::token_table( $this->wpdb );
            $transaction = method_exists( $this->wpdb, 'query' );
            if ( $transaction ) $this->wpdb->query( 'START TRANSACTION' );
            try {
                $row = $this->wpdb->get_row( $this->wpdb->prepare( "SELECT * FROM {$table} WHERE token_hash = %s LIMIT 1 FOR UPDATE", $hash ), ARRAY_A );
                if ( ! $row ) { if ( $transaction ) $this->wpdb->query( 'ROLLBACK' ); return [ 'status' => 'invalid' ]; }
                $used = ! empty( $row['consumed_at'] );
                if ( strtotime( (string) $row['expires_at'] ) <= $this->now() ) {
                    // A used link past its life is acknowledged without applying anything.
                    if ( $transaction ) $this->wpdb->query( $used ? 'COMMIT' : 'ROLLBACK' );
                    return [ 'status' => $used ? 'replay' : 'expired' ];
                }
                $result = null === $callback ? true : (bool) call_user_func( $callback, $this->public_record( $row ) );
                if ( ! $result ) { if ( $transaction ) $this->wpdb->query( 'ROLLBACK' ); return [ 'status' => 'failed' ]; }
                if ( $used ) {
                    if ( $transaction ) $this->wpdb->query( 'COMMIT' );
                    return [ 'status' => 'replay' ];
                }
                $now = gmdate( 'Y-m-d H:i:s', $this->now() );
                $updated = $this->wpdb->update( $table, [ 'consumed_at' => $now, 'consumed_result' => 'suppressed' ], [ 'id' => (int) $row['id'], 'consumed_at' => null ] );
                if ( false === $updated || 1 !== (int) $updated ) { if ( $transaction ) $this->wpdb->query( 'ROLLBACK' ); return [ 'status' => 'replay' ]; }
                if ( $transaction ) $this->wpdb->query( 'COMMIT' );
                return [ 'status' => 'consumed' ];
            } catch ( Throwable $error ) {
                if ( $transaction ) $this->wpdb->query( 'ROLLBACK' );
                return [ 'status' => 'failed' ];
            }
        }

        $id = null;
        foreach ( $this->memory as $candidate_id => $row ) {
            if ( hash_equals( (string) ( $row['token_hash'] ?? '' ), $hash ) ) { $id = $candidate_id; break; }
        }
        if ( null === $id ) return [ 'status' => 'invalid' ];
        $row =& $this->memory[ $id ];
        $used = ! empty( $row['consumed_at'] );
        if ( strtotime( (string) $row['expires_at'] ) <= $this->now() ) return [ 'status' => $used ? 'replay' : 'expired' ];
        if ( null !== $callback && ! call_user_func( $callback, $this->public_record( $row ) ) ) return [ 'status' => 'failed' ];
        if ( $used ) return [ 'status' => 'replay' ];
        $row['consumed_at'] = gmdate( 'Y-m-d H:i:s', $this->now() );
        $row['consumed_result'] = 'suppressed';
        return [ 'status' => 'consumed' ];
    }

    public function cleanup_expired( $before = null, $limit = 5000 ) {
        if ( ! $this->available ) return false;
        $before = null === $before ? $this->now() - 180 * DAY_IN_SECONDS : (int) $before;
        $limit = max( 1, min( 5000, (int) $limit ) );
        $cutoff = gmdate( 'Y-m-d H:i:s', $before );
        if ( $this->wpdb ) {
            $table = IARF_Email_Schema::token_table( $this->wpdb );
            return $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %s LIMIT %d", $cutoff, $limit ) );
        }
        $removed = 0;
        foreach ( $this->memory as $id => $row ) {
            if ( $removed >= $limit ) break;
            if ( strtotime( (string) ( $row['expires_at'] ?? '' ) ) < $before ) { unset( $this->memory[ $id ] ); $removed++; }
        }
        return $removed;
    }

    public static function hash_token( $raw ) {
        $raw = (string) $raw;
        return preg_match( '/\A[a-f0-9]{64}\z/', $raw ) ? hash( 'sha256', $raw ) : '';
    }

    private function find_by_hash( $hash ) {
        if ( $this->wpdb ) {
            return $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT * FROM ' . IARF_Email_Schema::token_table( $this->wpdb ) . ' WHERE token_hash = %s LIMIT 1', $hash ), ARRAY_A );
        }
        foreach ( $this->memory as $row ) if ( hash_equals( (string) ( $row['token_hash'] ?? '' ), $hash ) ) return $row;
        return null;
    }

    private function public_record( array $row ) {
        return [
            'id' => (int) ( $row['id'] ?? 0 ),
            'email_hash' => (string) ( $row['email_hash'] ?? '' ),
            'user_id' => (int) ( $row['user_id'] ?? 0 ),
            'stream' => sanitize_key( $row['stream'] ?? '' ),
            'scope' => IARF_Email_Suppression_Repository::valid_scope( $row['scope'] ?? '' ),
            'message_identity' => self::safe_message_identity( $row['message_identity'] ?? '' ),
        ];
    }

    private static function safe_message_identity( $value ) {
        $value = trim( (string) $value );
        return preg_match( '/\A[A-Za-z0-9._:-]{0,191}\z/', $value ) ? $value : '';
    }

    private function now() { return (int) call_user_func( $this->clock ); }
}
