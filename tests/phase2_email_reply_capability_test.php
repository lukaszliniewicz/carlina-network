<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
    return json_encode( $value, $flags, $depth );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-email-reply-capability-store.php';

final class Phase2_Email_Reply_Memory_Repository implements IARF_Email_Reply_Capability_Repository {
    public array $rows = [];
    private int $next_id = 1;

    public function insert( array $row ) {
        foreach ( $this->rows as $existing ) {
            if ( $existing['token_hash'] === $row['token_hash'] ) return false;
        }
        $row['id'] = $this->next_id++;
        $this->rows[$row['id']] = $row;
        return $row['id'];
    }

    public function find_by_token_hash( string $token_hash ) {
        foreach ( $this->rows as $row ) {
            if ( hash_equals( $row['token_hash'], $token_hash ) ) return $row;
        }
        return null;
    }

    public function claim_issued( int $id, string $source_hash, int $now ): bool {
        $row =& $this->rows[$id];
        if (
            $row['state'] !== 'issued'
            || $row['expires_at'] <= $now
            || ( $row['source_id_hash'] !== '' && ! hash_equals( $row['source_id_hash'], $source_hash ) )
        ) {
            return false;
        }
        $row['state'] = 'processing';
        $row['source_id_hash'] = $source_hash;
        $row['processing_at'] = $now;
        $row['updated_at'] = $now;
        $row['attempts']++;
        return true;
    }

    public function reclaim_processing( int $id, string $source_hash, int $now, int $lease_before ): bool {
        $row =& $this->rows[$id];
        if (
            $row['state'] !== 'processing'
            || ! hash_equals( $row['source_id_hash'], $source_hash )
            || $row['processing_at'] >= $lease_before
        ) {
            return false;
        }
        $row['processing_at'] = $now;
        $row['updated_at'] = $now;
        $row['attempts']++;
        return true;
    }

    public function finish(
        int $id,
        string $source_hash,
        string $state,
        string $result_json,
        int $now
    ): bool {
        $row =& $this->rows[$id];
        if ( $row['state'] !== 'processing' || ! hash_equals( $row['source_id_hash'], $source_hash ) ) {
            return false;
        }
        $row['state'] = $state;
        $row['result_json'] = $result_json;
        $row['processing_at'] = 0;
        $row['consumed_at'] = $now;
        $row['updated_at'] = $now;
        return true;
    }

    public function release( int $id, string $source_hash, int $now ): bool {
        $row =& $this->rows[$id];
        if ( $row['state'] !== 'processing' || ! hash_equals( $row['source_id_hash'], $source_hash ) ) {
            return false;
        }
        $row['state'] = 'issued';
        $row['processing_at'] = 0;
        $row['updated_at'] = $now;
        return true;
    }

    public function expire( int $id, int $now ): bool {
        $row =& $this->rows[$id];
        if ( in_array( $row['state'], [ 'consumed', 'revoked', 'expired' ], true ) ) return false;
        $row['state'] = 'expired';
        $row['processing_at'] = 0;
        $row['updated_at'] = $now;
        return true;
    }

    public function cleanup( int $before, int $limit ): int {
        $deleted = 0;
        foreach ( array_keys( $this->rows ) as $id ) {
            if ( $deleted >= $limit ) break;
            if (
                in_array( $this->rows[$id]['state'], [ 'consumed', 'revoked', 'expired' ], true )
                && $this->rows[$id]['updated_at'] < $before
            ) {
                unset( $this->rows[$id] );
                $deleted++;
            }
        }
        return $deleted;
    }
}

function phase2_email_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['phase2_email_passes'] = ++$passes;
}

$now = 1_780_000_000;
$random_counter = 0;
$random = static function( int $bytes ) use ( &$random_counter ): string {
    $random_counter++;
    return str_repeat( chr( $random_counter ), $bytes );
};
$repo = new Phase2_Email_Reply_Memory_Repository();
$store = new IARF_Email_Reply_Capability_Store(
    $repo,
    static function() use ( &$now ): int { return $now; },
    $random
);

$token = $store->issue( 42, 'message', 17, 7 * DAY_IN_SECONDS, 'member@example.test' );
phase2_email_assert( is_string( $token ) && preg_match( '/^[a-f0-9]{40}$/', $token ) === 1, 'issued tokens contain 160 random bits encoded as 40 hex characters' );
phase2_email_assert( count( $repo->rows ) === 1, 'issuance creates exactly one capability row' );
$stored = reset( $repo->rows );
phase2_email_assert( $stored['token_hash'] === hash( 'sha256', $token ), 'only a one-way token hash is stored' );
phase2_email_assert( ! str_contains( json_encode( $repo->rows ), $token ), 'raw reply tokens never appear in persistence' );
phase2_email_assert(
    $stored['user_id'] === 42 && $stored['target_type'] === 'message' && $stored['target_id'] === 17,
    'the capability binds the intended actor and target'
);

$wrong_sender = $store->claim(
    $token,
    'email:' . str_repeat( '0', 64 ),
    'attacker@example.test'
);
phase2_email_assert(
    is_wp_error( $wrong_sender ) && $wrong_sender->get_error_code() === 'inbound_reply_sender_mismatch',
    'the signed mailbox assertion must match the notification recipient'
);
$first = $store->claim( $token, 'email:' . str_repeat( 'a', 64 ), 'member@example.test' );
phase2_email_assert( $first instanceof IARF_Email_Reply_Claim && $first->is_fresh(), 'the first source atomically claims the capability' );
phase2_email_assert( $first->user_id() === 42 && $first->target_id() === 17, 'a claim exposes only server-stored authority' );

$racing = $store->claim( $token, 'email:' . str_repeat( 'b', 64 ), 'member@example.test' );
phase2_email_assert(
    is_wp_error( $racing ) && $racing->get_error_code() === 'inbound_reply_token_used',
    'a concurrent different source cannot consume the same capability'
);

$result = [ 'success' => true, 'type' => 'message', 'id' => 991 ];
phase2_email_assert( $store->complete( $first, $result ), 'the claiming source can atomically complete the capability' );
$same_retry = $store->claim( $token, 'email:' . str_repeat( 'a', 64 ), 'member@example.test' );
phase2_email_assert(
    $same_retry instanceof IARF_Email_Reply_Claim
        && $same_retry->is_idempotent()
        && $same_retry->result() === $result,
    'a retry from the same mailbox source receives the stored result without a second mutation'
);
$other_retry = $store->claim( $token, 'email:' . str_repeat( 'b', 64 ), 'member@example.test' );
phase2_email_assert(
    is_wp_error( $other_retry ) && $other_retry->get_error_code() === 'inbound_reply_token_used',
    'a completed token remains unavailable to every other source'
);

$activity_token = $store->issue( 7, 'activity', 88, HOUR_IN_SECONDS );
$activity_claim = $store->claim( $activity_token, 'email:' . str_repeat( 'c', 64 ) );
$denial = new WP_Error( 'forbidden', 'The reply is no longer permitted.', [ 'status' => 403 ] );
phase2_email_assert( $store->reject( $activity_claim, $denial ), 'changed access can terminally revoke an in-flight capability' );
$denied_retry = $store->claim( $activity_token, 'email:' . str_repeat( 'c', 64 ) );
phase2_email_assert(
    is_wp_error( $denied_retry )
        && $denied_retry->get_error_code() === 'forbidden'
        && ( $denied_retry->get_error_data()['status'] ?? 0 ) === 403,
    'same-source retries reproduce the stored terminal denial'
);

$retry_token = $store->issue( 9, 'message', 23, HOUR_IN_SECONDS );
$retry_claim = $store->claim( $retry_token, 'email:' . str_repeat( 'd', 64 ) );
phase2_email_assert( $store->release( $retry_claim ), 'transient domain failures release the processing lease' );
phase2_email_assert(
    is_wp_error( $store->claim( $retry_token, 'email:' . str_repeat( 'e', 64 ) ) ),
    'a released token stays bound to the original mailbox source'
);
$retry_again = $store->claim( $retry_token, 'email:' . str_repeat( 'd', 64 ) );
phase2_email_assert( $retry_again instanceof IARF_Email_Reply_Claim && $retry_again->is_fresh(), 'the original source can safely retry a transient failure' );

$expiring = $store->issue( 11, 'activity', 99, HOUR_IN_SECONDS );
$now += HOUR_IN_SECONDS + 1;
$expired = $store->claim( $expiring, 'email:' . str_repeat( 'f', 64 ) );
phase2_email_assert(
    is_wp_error( $expired ) && $expired->get_error_code() === 'inbound_reply_token_expired',
    'expired reply capabilities fail closed'
);

$invalid = $store->claim( str_repeat( '0', 64 ), 'email:' . str_repeat( 'f', 64 ) );
phase2_email_assert(
    is_wp_error( $invalid ) && $invalid->get_error_code() === 'invalid_inbound_reply_token',
    'unknown tokens expose no encoded user or resource authority'
);
phase2_email_assert(
    is_wp_error( $store->issue( 42, 'course', 17, HOUR_IN_SECONDS ) ),
    'issuance rejects unsupported target types'
);
phase2_email_assert(
    is_wp_error( $store->claim( $token, 'attacker-controlled-source' ) ),
    'claims require a privacy-preserving mailbox source identifier'
);

$legacy_token = str_repeat( 'e', 64 );
$store->issue( 43, 'activity', 18, 7 * DAY_IN_SECONDS );
$legacy_id = array_key_last( $repo->rows );
$repo->rows[ $legacy_id ]['token_hash'] = hash( 'sha256', $legacy_token );
$legacy_claim = $store->claim( $legacy_token, 'email:' . str_repeat( '9', 64 ) );
phase2_email_assert( ! is_wp_error( $legacy_claim ), 'a capability issued with the earlier 64-character token is still claimed' );

echo 'Phase 2 email-reply capability tests passed (' . (int) $GLOBALS['phase2_email_passes'] . " assertions).\n";
