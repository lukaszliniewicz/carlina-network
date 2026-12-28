<?php

/**
 * The public verify answer for a certificate whose holder's name has been removed. The certificate is reported as it is,
 * and the recipient line says that the name was removed.
 */

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ );

function mysql_to_rfc3339( string $value ): string { return gmdate( 'c', strtotime( $value . ' UTC' ) ); }
function esc_url_raw( $url ): string { return (string) $url; }

function iarf_network_short_name(): string { return 'IARF'; }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/certificates/class-certificate-service.php';

final class Certificate_Verify_Test_Repository {
    public function __construct( private array $award ) {}

    public function award_by_public_code( $public_code ): array {
        unset( $public_code );
        return $this->award;
    }
}

$GLOBALS['certificate_verify_checks'] = 0;

function certificate_verify_assert( bool $condition, string $message ): void {
    $GLOBALS['certificate_verify_checks']++;
    if ( ! $condition ) {
        fwrite( STDERR, "Certificate verify check failed: {$message}\n" );
        exit( 1 );
    }
}

function certificate_award( array $changes = [] ): array {
    return array_replace( [
        'public_code'             => str_repeat( 'a', 32 ),
        'status'                  => 'issued',
        'expires_at'              => null,
        'revoked_at'              => null,
        'recipient_name_snapshot' => 'Ada Lovelace',
        'course_title_snapshot'   => 'Engines',
        'credential_mode'         => 'digital',
        'issued_at'               => '2026-12-01 10:00:00',
        'evidence_snapshot'       => [ 'issuer' => [ 'name' => 'IARF', 'website' => 'https://example.test' ], 'criteria_summary' => [] ],
    ], $changes );
}

function certificate_answer( array $award ): array {
    // The learning repository is not used by verify(), so a stand-in keeps the constructor from loading it.
    return ( new IARF_LMS_Certificate_Service( new Certificate_Verify_Test_Repository( $award ), new stdClass() ) )->verify( str_repeat( 'a', 32 ) );
}

$named = certificate_answer( certificate_award() );
certificate_verify_assert( 'Ada Lovelace' === $named['recipient'] && true === $named['valid'], 'a certificate with its holder\'s name shows the name and is valid' );

$removed = certificate_answer( certificate_award( [ 'recipient_name_snapshot' => '' ] ) );
certificate_verify_assert( 'Name removed; the certificate remains valid.' === $removed['recipient'] && true === $removed['valid'] && 'issued' === $removed['status'], 'a certificate whose holder\'s name was removed says so, and stays valid' );

$initials = certificate_answer( certificate_award( [ 'recipient_name_snapshot' => '', 'evidence_snapshot' => [ 'issuer' => [ 'recipient_display' => 'initials' ] ] ] ) );
certificate_verify_assert( 'Name removed; the certificate remains valid.' === $initials['recipient'], 'the initials setting does not hide that the name was removed' );

$revoked = certificate_answer( certificate_award( [ 'recipient_name_snapshot' => '', 'status' => 'revoked', 'revoked_at' => '2026-12-05 09:00:00' ] ) );
certificate_verify_assert( 'Name removed.' === $revoked['recipient'] && false === $revoked['valid'], 'a revoked certificate whose holder\'s name was removed says so, and is not valid' );

echo "Certificate verify name checks passed ({$GLOBALS['certificate_verify_checks']} checks).\n";
