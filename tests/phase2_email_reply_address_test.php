<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-email-reply-capability-store.php';

final class Phase2_Email_Address_Repository implements IARF_Email_Reply_Capability_Repository {
    public array $rows = [];

    public function insert( array $row ) {
        $this->rows[] = $row;
        return count( $this->rows );
    }
    public function find_by_token_hash( string $token_hash ) { return null; }
    public function claim_issued( int $id, string $source_hash, int $now ): bool { return false; }
    public function reclaim_processing( int $id, string $source_hash, int $now, int $lease_before ): bool { return false; }
    public function finish( int $id, string $source_hash, string $state, string $result_json, int $now ): bool { return false; }
    public function release( int $id, string $source_hash, int $now ): bool { return false; }
    public function expire( int $id, int $now ): bool { return false; }
    public function cleanup( int $before, int $limit ): int { return 0; }
}

function sanitize_key( $value ): string {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function sanitize_email( $value ): string { return trim( (string) $value ); }
function get_userdata( $user_id ) { return (object) [ 'ID' => (int) $user_id, 'user_email' => 'Member@Example.Test' ]; }
function apply_filters( $hook, $value, ...$args ) {
    if ( 'iarf_email_reply_current_domain' === $hook && isset( $GLOBALS['phase2_reply_current'] ) ) {
        return $GLOBALS['phase2_reply_current'];
    }
    if ( 'iarf_email_reply_accepted_domains' === $hook && isset( $GLOBALS['phase2_reply_accepted'] ) ) {
        return $GLOBALS['phase2_reply_accepted'];
    }
    return $value;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-reply-address.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';

function phase2_reply_address_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['phase2_reply_address_passes'] = ++$passes;
}

phase2_reply_address_assert(
    false === IARF_Email_Reply_Address::current_domain()
        && false === IARF_Email_Reply_Address::format_token( str_repeat( 'a', 64 ) ),
    'an unconfigured open-source installation does not assume an IARF reply domain'
);

$GLOBALS['phase2_reply_current'] = 'Mail.EXAMPLE.ORG.';
$GLOBALS['phase2_reply_accepted'] = 'EXAMPLE.ORG, legacy.example.org, LEGACY.EXAMPLE.ORG';
$repository = new Phase2_Email_Address_Repository();
$GLOBALS['iarf_email_reply_capability_store'] = new IARF_Email_Reply_Capability_Store(
    $repository,
    static fn(): int => 1_780_000_000,
    static fn( int $bytes ): string => str_repeat( "\x01", $bytes )
);

$issued = iarf_generate_reply_to( 42, 'activity', 17 );
phase2_reply_address_assert(
    is_string( $issued ) && preg_match( '/^reply\+[a-f0-9]{40}@mail\.example\.org$/', $issued ) === 1,
    'issuance uses the normalized configured current domain and an opaque 40-character token'
);
phase2_reply_address_assert(
    is_string( $issued ) && strlen( strstr( $issued, '@', true ) ) <= 64,
    'the local part of an issued reply address stays within the 64 octets RFC 5321 allows'
);
$issued_parts = is_string( $issued ) ? IARF_Email_Reply_Address::parse( $issued ) : false;
phase2_reply_address_assert(
    is_array( $issued_parts ) && $issued_parts['token'] === str_repeat( '01', 20 ),
    'an issued reply address is accepted by the inbound parser with the same token'
);
phase2_reply_address_assert( count( $repository->rows ) === 1, 'issuance creates one capability row' );
phase2_reply_address_assert(
    $repository->rows[0]['sender_hash'] === hash( 'sha256', 'member@example.test' )
        && $repository->rows[0]['expires_at'] === 1_780_000_000 + 30 * DAY_IN_SECONDS,
    'issuance preserves sender binding and the 30-day capability TTL'
);
$GLOBALS['phase2_reply_current'] = "mail.example.org\r\nBcc: attacker@example.test";
phase2_reply_address_assert(
    false === IARF_Email_Reply_Address::current_domain()
        && false === iarf_generate_reply_to( 42, 'activity', 18 ),
    'a CR/LF-injected current domain fails closed for issuance'
);
$GLOBALS['phase2_reply_current'] = 'Mail.EXAMPLE.ORG.';

$token = str_repeat( 'A', 64 );
$current = IARF_Email_Reply_Address::parse( "REPLY+{$token}@MAIL.EXAMPLE.ORG" );
phase2_reply_address_assert(
    is_array( $current )
        && $current['token'] === str_repeat( 'a', 64 )
        && $current['address'] === 'reply+' . str_repeat( 'a', 64 ) . '@mail.example.org',
    'mailbox and domain matching is case-insensitive while output is canonical'
);
$legacy = IARF_Email_Reply_Address::parse( 'IARF Network <reply+' . str_repeat( 'b', 64 ) . '@LEGACY.EXAMPLE.ORG>' );
phase2_reply_address_assert(
    is_array( $legacy ) && $legacy['domain'] === 'legacy.example.org',
    'a configured legacy domain is accepted in display-name form'
);
phase2_reply_address_assert(
    false === IARF_Email_Reply_Address::parse( 'reply+' . str_repeat( 'c', 64 ) . '@other.example' ),
    'an unconfigured inbound domain is rejected'
);
phase2_reply_address_assert(
    false === IARF_Email_Reply_Address::parse( "reply+" . str_repeat( 'd', 64 ) . "@legacy.example.org\r\nBcc: attacker@example.test" ),
    'header injection is rejected'
);
phase2_reply_address_assert(
    false === IARF_Email_Reply_Address::parse( 'One <reply+' . str_repeat( 'e', 64 ) . '@legacy.example.org>, Two <reply+' . str_repeat( 'f', 64 ) . '@legacy.example.org>' ),
    'ambiguous multiple-address values are rejected'
);
phase2_reply_address_assert(
    false === IARF_Email_Reply_Address::parse( 'reply+message_17_42_' . str_repeat( '0', 32 ) . '@legacy.example.org' ),
    'legacy deterministic token formats are rejected'
);

echo 'Phase 2 reply-address tests passed (' . (int) $GLOBALS['phase2_reply_address_passes'] . " assertions).\n";
