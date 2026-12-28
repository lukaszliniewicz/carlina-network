<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Persistence boundary for recipient suppression.  Only normalized email
 * hashes are stored.  Passing no $wpdb selects an in-memory adapter, which is
 * useful for unit tests and keeps policy logic independent of WordPress DB.
 */
class IARF_Email_Suppression_Repository {
    const REASONS = [ 'unsubscribe', 'hard_bounce', 'complaint', 'manual', 'provider' ];
    const SOURCES = [ 'unsubscribe', 'provider', 'manual', 'system', 'migration' ];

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
        if ( $this->wpdb ) {
            $this->available = class_exists( 'IARF_Email_Schema' )
                ? IARF_Email_Schema::is_ready( $this->wpdb )
                : false;
        }
    }

    public static function normalize_email( $email ) {
        $email = trim( strtolower( (string) $email ) );
        if ( '' === $email || preg_match( '/[\r\n\x00]/', $email ) ) return '';
        if ( preg_match( '/<([^<>]+)>\s*$/', $email, $matches ) ) $email = trim( $matches[1] );
        if ( function_exists( 'sanitize_email' ) ) $email = sanitize_email( $email );
        return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
    }

    public static function hash_email( $email ) {
        $normalized = self::normalize_email( $email );
        return '' === $normalized ? '' : hash( 'sha256', $normalized );
    }

    public static function valid_scope( $scope ) {
        $scope = strtolower( trim( (string) $scope ) );
        if ( in_array( $scope, [ 'global_all', 'global_optional' ], true ) ) return $scope;
        if ( 0 === strpos( $scope, 'stream:' ) ) {
            $stream = substr( $scope, 7 );
            return class_exists( 'IARF_Email_Stream_Registry' ) && IARF_Email_Stream_Registry::has( $stream )
                ? 'stream:' . sanitize_key( $stream )
                : '';
        }
        return '';
    }

    public static function valid_reason( $reason ) {
        $reason = sanitize_key( (string) $reason );
        return in_array( $reason, self::REASONS, true ) ? $reason : '';
    }

    public static function valid_source( $source ) {
        $source = sanitize_key( (string) $source );
        return in_array( $source, self::SOURCES, true ) ? $source : '';
    }

    public static function valid_provider_event_id( $event_id ) {
        $raw = (string) $event_id;
        if ( '' === $raw ) return null;
        $event_id = trim( $raw );
        if ( '' === $event_id ) return '';
        return preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,190}\z/', $event_id ) ? $event_id : '';
    }

    public function is_available() { return (bool) $this->available; }

    public function add( $email, $scope, $reason, $source = 'manual', $provider_event_id = '', $user_id = 0 ) {
        $hash = self::hash_email( $email );
        return $this->add_hash( $hash, $scope, $reason, $source, $provider_event_id, $user_id );
    }

    public function add_hash( $email_hash, $scope, $reason, $source = 'manual', $provider_event_id = '', $user_id = 0 ) {
        if ( ! $this->available ) return false;
        $email_hash = strtolower( trim( (string) $email_hash ) );
        $scope = self::valid_scope( $scope );
        $reason = self::valid_reason( $reason );
        $source = self::valid_source( $source );
        if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $email_hash ) || '' === $scope || '' === $reason || '' === $source ) return false;
        if ( 'hard_bounce' === $reason && 'global_all' !== $scope ) return false;
        if ( 'complaint' === $reason && 'global_optional' !== $scope && 0 !== strpos( $scope, 'stream:' ) ) return false;
        if ( 'unsubscribe' === $reason && 'global_all' === $scope ) return false;
        $provider_event_id = self::valid_provider_event_id( $provider_event_id );
        if ( '' === $provider_event_id ) return false;

        $now = $this->now();
        if ( $this->wpdb ) {
            $table = IARF_Email_Schema::suppression_table( $this->wpdb );
            if ( null !== $provider_event_id ) {
                $existing = $this->wpdb->get_var( $this->wpdb->prepare(
                    "SELECT id FROM {$table} WHERE provider_event_id = %s LIMIT 1", $provider_event_id
                ) );
                if ( $existing ) return (int) $existing;
            }
            $inserted = $this->wpdb->insert( $table, [
                'email_hash' => $email_hash,
                'user_id' => max( 0, (int) $user_id ),
                'scope' => $scope,
                'reason' => $reason,
                'source' => $source,
                'provider_event_id' => $provider_event_id,
                'active_at' => gmdate( 'Y-m-d H:i:s', $now ),
                'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
                'updated_at' => gmdate( 'Y-m-d H:i:s', $now ),
            ] );
            if ( false !== $inserted ) return (int) $this->wpdb->insert_id;
            // A concurrent provider replay can win the unique-key race. Do
            // not expose or log the event ID; resolve the existing row only.
            if ( null !== $provider_event_id ) {
                $existing = $this->wpdb->get_var( $this->wpdb->prepare(
                    "SELECT id FROM {$table} WHERE provider_event_id = %s LIMIT 1", $provider_event_id
                ) );
                if ( $existing ) return (int) $existing;
            }
            return false;
        }

        foreach ( $this->memory as $id => $row ) {
            if ( null !== $provider_event_id && $provider_event_id === (string) ( $row['provider_event_id'] ?? '' ) ) return (int) $id;
            // A missing provider event ID is intentionally not an idempotency
            // key; multiple independent records may share a recipient/scope.
        }
        $id = count( $this->memory ) + 1;
        $this->memory[ $id ] = [
            'id' => $id,
            'email_hash' => $email_hash,
            'user_id' => max( 0, (int) $user_id ),
            'scope' => $scope,
            'reason' => $reason,
            'source' => $source,
            'provider_event_id' => $provider_event_id,
            'active_at' => gmdate( 'Y-m-d H:i:s', $now ),
            'revoked_at' => null,
            'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
            'updated_at' => gmdate( 'Y-m-d H:i:s', $now ),
        ];
        return $id;
    }

    public function revoke( $id ) {
        if ( ! $this->available ) return false;
        $id = max( 0, (int) $id );
        if ( $id <= 0 ) return false;
        $now = gmdate( 'Y-m-d H:i:s', $this->now() );
        if ( $this->wpdb ) {
            return false !== $this->wpdb->update(
                IARF_Email_Schema::suppression_table( $this->wpdb ),
                [ 'revoked_at' => $now, 'updated_at' => $now ],
                [ 'id' => $id ]
            );
        }
        if ( ! isset( $this->memory[ $id ] ) ) return false;
        $this->memory[ $id ]['revoked_at'] = $now;
        $this->memory[ $id ]['updated_at'] = $now;
        return true;
    }

    /**
     * Lift the blocks that delivery put on an address: a bounce, a complaint or a provider's refusal. What the person
     * chose (an unsubscribe, a pause) stays; that is theirs to change. Returns the lifted
     * records, or null when the storage could not be read or written.
     */
    public function lift_delivery_blocks( $email ) {
        $hash = self::hash_email( $email );
        if ( '' === $hash ) return [];
        $rows = $this->active_for_hash( $hash );
        if ( null === $rows ) return null;
        $lifted = [];
        foreach ( $rows as $row ) {
            if ( ! in_array( self::valid_reason( $row['reason'] ?? '' ), [ 'hard_bounce', 'complaint', 'provider' ], true ) ) continue;
            if ( ! $this->revoke( $row['id'] ?? 0 ) ) return null;
            $lifted[] = $row;
        }
        return $lifted;
    }

    /**
     * Revoke only a member-owned optional opt-out.  This deliberately does
     * not accept arbitrary reasons or sources: a member must never be able to
     * clear a provider complaint, hard bounce, or an administrator decision.
     */
    public function revoke_user_optional_opt_out( $user_id, $email_hash, $scope = 'global_optional' ) {
        $scope = self::valid_scope( $scope );
        if ( 'global_optional' !== $scope ) return false;
        return $this->revoke_user_records(
            $user_id,
            $email_hash,
            $scope,
            [ [ 'manual', 'manual' ], [ 'unsubscribe', 'unsubscribe' ] ]
        );
    }

    /**
     * Revoke an exact one-click stream unsubscribe belonging to this member:
     * one made on the member's account, or one made on the member's current
     * address before any account was recorded for it. The caller must supply
     * the current member ID and the normalized hash; no lookup by raw email or
     * cross-user revoke is permitted here.
     */
    public function revoke_user_stream_unsubscribe( $user_id, $email_hash, $stream ) {
        $stream = sanitize_key( (string) $stream );
        if ( ! class_exists( 'IARF_Email_Stream_Registry' ) || ! IARF_Email_Stream_Registry::has( $stream ) ) return false;
        return $this->revoke_user_records(
            $user_id,
            $email_hash,
            'stream:' . $stream,
            [ [ 'unsubscribe', 'unsubscribe' ] ],
            true
        );
    }

    /** Return active matching records without exposing the email address. */
    public function active_for_hash( $email_hash ) {
        if ( ! $this->available ) return null;
        $email_hash = strtolower( trim( (string) $email_hash ) );
        if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $email_hash ) ) return [];
        if ( $this->wpdb ) {
            $table = IARF_Email_Schema::suppression_table( $this->wpdb );
            try {
                $results = $this->wpdb->get_results( $this->wpdb->prepare(
                    "SELECT id, email_hash, user_id, scope, reason, source, provider_event_id, active_at, revoked_at FROM {$table} WHERE email_hash = %s AND revoked_at IS NULL ORDER BY id ASC",
                    $email_hash
                ), ARRAY_A );
            } catch ( Throwable $error ) {
                return null;
            }
            if ( false === $results || ( ! empty( $this->wpdb->last_error ) ) ) return null;
            return is_array( $results ) ? $results : [];
        }
        return array_values( array_filter( $this->memory, static function( $row ) use ( $email_hash ) {
            return (string) ( $row['email_hash'] ?? '' ) === $email_hash && empty( $row['revoked_at'] );
        } ) );
    }

    /**
     * Active records that belong to one member: the records of the address the
     * member uses now, and the optional refusals the member made on an earlier
     * address. An unsubscribe or a pause follows the member; a bounce or a
     * complaint stays with the address it happened on.
     */
    public function active_for_member( $user_id, $email_hash ) {
        $rows = $this->active_for_hash( $email_hash );
        $user_id = max( 0, (int) $user_id );
        if ( null === $rows || $user_id <= 0 ) return $rows;
        $own = $this->active_for_user( $user_id );
        if ( null === $own ) return null;
        $known = array_map( 'intval', array_column( $rows, 'id' ) );
        foreach ( $own as $row ) {
            if ( self::follows_member( $row ) && ! in_array( (int) ( $row['id'] ?? 0 ), $known, true ) ) $rows[] = $row;
        }
        return $rows;
    }

    public function check( $email, $stream, $user_id = 0 ) {
        $hash = self::hash_email( $email );
        $stream = sanitize_key( (string) $stream );
        if ( '' === $hash || ! class_exists( 'IARF_Email_Stream_Registry' ) || ! IARF_Email_Stream_Registry::has( $stream ) ) {
            return [ 'available' => true, 'suppressed' => false, 'reason' => '', 'scope' => '' ];
        }
        $rows = $this->active_for_member( $user_id, $hash );
        if ( null === $rows ) return [ 'available' => false, 'suppressed' => false, 'reason' => 'suppression_repository_unavailable', 'scope' => '' ];
        $policy = IARF_Email_Stream_Registry::get( $stream );
        foreach ( $rows as $row ) {
            $scope = self::valid_scope( $row['scope'] ?? '' );
            if ( 'global_all' === $scope || ( ! empty( $policy['optional'] ) && ( 'global_optional' === $scope || 'stream:' . $stream === $scope ) ) ) {
                return [
                    'available' => true,
                    'suppressed' => true,
                    'reason' => self::valid_reason( $row['reason'] ?? '' ) ?: 'manual',
                    'scope' => $scope,
                ];
            }
        }
        return [ 'available' => true, 'suppressed' => false, 'reason' => '', 'scope' => '' ];
    }

    public function cleanup_revoked( $older_than = null, $limit = 5000 ) {
        if ( ! $this->available ) return false;
        $older_than = null === $older_than ? $this->now() - 180 * ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ) : (int) $older_than;
        $limit = max( 1, min( 5000, (int) $limit ) );
        $cutoff = gmdate( 'Y-m-d H:i:s', $older_than );
        if ( $this->wpdb ) {
            $table = IARF_Email_Schema::suppression_table( $this->wpdb );
            return $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$table} WHERE revoked_at IS NOT NULL AND revoked_at < %s LIMIT %d", $cutoff, $limit ) );
        }
        $removed = 0;
        foreach ( $this->memory as $id => $row ) {
            if ( $removed >= $limit ) break;
            if ( ! empty( $row['revoked_at'] ) && strtotime( $row['revoked_at'] ) < $older_than ) { unset( $this->memory[ $id ] ); $removed++; }
        }
        return $removed;
    }

    /**
     * Attribute active one-click unsubscribes recorded with no account to the
     * account whose present address they were made on. The map is account ID
     * to address. Returns the number that match and, when $apply is true, the
     * number changed; nothing is written otherwise. Null when storage is unavailable.
     */
    public function attribute_unowned_unsubscribes( array $accounts, $apply = false ) {
        if ( ! $this->available ) return null;
        $matched = 0;
        $updated = 0;
        foreach ( $accounts as $account_id => $email ) {
            $account_id = (int) $account_id;
            $hash = self::hash_email( $email );
            if ( $account_id <= 0 || '' === $hash ) continue;
            if ( $this->wpdb ) {
                $table = IARF_Email_Schema::suppression_table( $this->wpdb );
                $where = "user_id = 0 AND revoked_at IS NULL AND email_hash = %s AND reason = 'unsubscribe' AND source = 'unsubscribe'";
                $count = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $hash ) );
                $matched += $count;
                if ( $apply && $count > 0 ) {
                    $changed = $this->wpdb->query( $this->wpdb->prepare( "UPDATE {$table} SET user_id = %d WHERE {$where}", $account_id, $hash ) );
                    $updated += max( 0, (int) $changed );
                }
                continue;
            }
            foreach ( $this->memory as $id => $row ) {
                if (
                    0 === (int) ( $row['user_id'] ?? 0 )
                    && empty( $row['revoked_at'] )
                    && (string) ( $row['email_hash'] ?? '' ) === $hash
                    && 'unsubscribe' === ( $row['reason'] ?? '' )
                    && 'unsubscribe' === ( $row['source'] ?? '' )
                ) {
                    $matched++;
                    if ( $apply ) {
                        $this->memory[ $id ]['user_id'] = $account_id;
                        $updated++;
                    }
                }
            }
        }
        return [ 'matched' => $matched, 'updated' => $updated ];
    }

    /** Active records made for one account, whatever address they were made on. */
    private function active_for_user( $user_id ) {
        $user_id = max( 0, (int) $user_id );
        if ( ! $this->available ) return null;
        if ( $user_id <= 0 ) return [];
        if ( $this->wpdb ) {
            $table = IARF_Email_Schema::suppression_table( $this->wpdb );
            try {
                $results = $this->wpdb->get_results( $this->wpdb->prepare(
                    "SELECT id, email_hash, user_id, scope, reason, source, provider_event_id, active_at, revoked_at FROM {$table} WHERE user_id = %d AND revoked_at IS NULL ORDER BY id ASC",
                    $user_id
                ), ARRAY_A );
            } catch ( Throwable $error ) {
                return null;
            }
            if ( ! is_array( $results ) || ! empty( $this->wpdb->last_error ) ) return null;
            return $results;
        }
        return array_values( array_filter( $this->memory, static function( $row ) use ( $user_id ) {
            return (int) ( $row['user_id'] ?? 0 ) === $user_id && empty( $row['revoked_at'] );
        } ) );
    }

    /**
     * Whether a record on an earlier address goes with the member: an optional
     * unsubscribe or pause made on the member's account. Bounces, complaints
     * and provider records stay with the address they belong to.
     */
    private static function follows_member( array $row ) {
        $scope = self::valid_scope( $row['scope'] ?? '' );
        return ( 'global_optional' === $scope || 0 === strpos( $scope, 'stream:' ) )
            && in_array( self::valid_reason( $row['reason'] ?? '' ), [ 'unsubscribe', 'manual' ], true )
            && in_array( self::valid_source( $row['source'] ?? '' ), [ 'unsubscribe', 'manual' ], true );
    }

    private function now() { return (int) call_user_func( $this->clock ); }

    private function revoke_user_records( $user_id, $email_hash, $scope, array $reason_source_pairs, $unowned_on_address = false ) {
        $user_id = max( 0, (int) $user_id );
        $email_hash = strtolower( trim( (string) $email_hash ) );
        $scope = self::valid_scope( $scope );
        if ( $user_id <= 0 || ! preg_match( '/\A[a-f0-9]{64}\z/', $email_hash ) || '' === $scope ) return false;

        $rows = $this->active_for_member( $user_id, $email_hash );
        if ( null === $rows ) return false;
        $count = 0;
        foreach ( $rows as $row ) {
            $owner = (int) ( $row['user_id'] ?? 0 );
            $owned = $owner === $user_id
                || ( $unowned_on_address && 0 === $owner && (string) ( $row['email_hash'] ?? '' ) === $email_hash );
            if (
                ! $owned
                || self::valid_scope( $row['scope'] ?? '' ) !== $scope
                || ! in_array(
                    [
                        self::valid_reason( $row['reason'] ?? '' ),
                        self::valid_source( $row['source'] ?? '' ),
                    ],
                    $reason_source_pairs,
                    true
                )
            ) continue;
            if ( $this->revoke( (int) ( $row['id'] ?? 0 ) ) ) $count++;
        }
        return $count;
    }
}
