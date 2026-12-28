<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';

function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); }
function is_email( $value ) { return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ): string { return (string) $value; }

final class IARF_Email_Settings_Service {
    public static string $mode = 'enabled';

    public static function effective_settings(): array {
        if ( 'error' === self::$mode ) throw new RuntimeException( 'protected settings detail' );
        return [
            'streams' => [
                'digest' => [ 'enabled' => 'disabled' !== self::$mode ],
                // Simulate stale storage: delivery must still send mandatory
                // account mail even when the option says disabled.
                'account' => [ 'enabled' => false ],
            ],
        ];
    }
}

$base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/';
foreach ( [
    'class-email-stream-registry.php',
    'class-email-identity.php',
    'class-outbound-email.php',
    'class-email-transport-result.php',
    'interface-email-transport.php',
    'class-email-delivery-service.php',
] as $file ) require_once $base . $file;

final class Email_Stream_Enabled_Test_Transport implements IARF_Email_Transport {
    public int $calls = 0;
    public function key(): string { return 'test'; }
    public function capabilities(): array { return []; }
    public function send( IARF_Outbound_Email $email ) {
        unset( $email );
        $this->calls++;
        return IARF_Email_Transport_Result::accepted();
    }
}

function email_stream_enabled_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Email stream-enabled test failed: {$message}\n" );
        exit( 1 );
    }
}

$identity = new IARF_Email_Identity( 'updates', 'Example Network', 'updates@example.test' );
$envelope = static function( string $stream ) use ( $identity ): IARF_Outbound_Email {
    return new IARF_Outbound_Email( [
        'stream' => $stream,
        'to' => 'member@example.test',
        'subject' => 'Status',
        'html' => '<p>Status</p>',
        'identity' => $identity,
    ] );
};

$transport = new Email_Stream_Enabled_Test_Transport();
$delivery = new IARF_Email_Delivery_Service( $transport );

IARF_Email_Settings_Service::$mode = 'disabled';
$disabled = $delivery->deliver( $envelope( 'digest' ) );
email_stream_enabled_assert(
    $disabled->is_success() && $disabled->is_skipped() && 'stream_disabled' === $disabled->message(),
    'disabled optional stream must be terminally skipped'
);
email_stream_enabled_assert( 0 === $transport->calls, 'disabled stream must not reach the transport' );

$mandatory = $delivery->deliver( $envelope( 'account' ) );
email_stream_enabled_assert( $mandatory->is_success() && ! $mandatory->is_skipped(), 'stale-disabled mandatory stream must still submit' );
email_stream_enabled_assert( 1 === $transport->calls, 'mandatory stream must reach the transport exactly once' );

IARF_Email_Settings_Service::$mode = 'error';
$configuration_error = $delivery->deliver( $envelope( 'digest' ) );
email_stream_enabled_assert(
    $configuration_error->is_failure()
        && 'email_configuration_unavailable' === $configuration_error->code()
        && $configuration_error->is_retryable()
        && ! str_contains( $configuration_error->message(), 'protected settings detail' ),
    'configuration failures must be retryable and must not expose protected details'
);
email_stream_enabled_assert( 1 === $transport->calls, 'configuration failure must not reach the transport' );

echo "Email stream-enabled test passed.\n";
