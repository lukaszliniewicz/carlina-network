<?php

declare(strict_types=1);

// The newsletter switch is the Newsletter plugin's. Without that plugin the member sees no switch and no mention of
// a newsletter. With it, the switch shows the member's state. A plugin that is installed but cannot be used keeps the
// switch and says so. The class is either defined or not, so each case runs in its own process:
// php tests/email_member_newsletter_stream_test.php [--case=absent|installed|broken]

define( 'ABSPATH', __DIR__ . '/' );
function iarf_network_short_name(): string { return 'IARF'; }

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}

function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_email( $value ): string { return trim( strtolower( (string) $value ) ); }
function add_action( ...$args ): void {}
function get_option( $key, $default = false ) { return $default; }
function update_option( ...$args ): bool { return true; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function home_url( $path = '' ): string { return 'https://example.test' . (string) $path; }
function get_userdata( $user_id ) {
    return (int) $user_id === 7 ? (object) [ 'ID' => 7, 'user_email' => 'member@example.test' ] : null;
}
function get_current_user_id(): int { return 7; }
function get_user_meta( $user_id, $key, $single = true ) { return ''; }
function update_user_meta( $user_id, $key, $value ): bool { return true; }
function rest_ensure_response( $value ) { return new class( $value ) { public function __construct( private $data ) {} public function get_data() { return $this->data; } }; }

$case = 'absent';
foreach ( array_slice( $argv, 1 ) as $argument ) {
    if ( preg_match( '/^--case=(absent|installed|broken)$/', $argument, $matches ) ) {
        $case = $matches[1];
    }
}

// The Newsletter plugin's entry point. The installed case answers with an instance that knows no subscriber; the
// broken case answers with one that lacks the methods the network needs.
if ( 'absent' !== $case ) {
    final class NewsletterStandIn {
        public function get_user( $email ) { return null; }
        public function get_user_by_wp_user_id( $user_id ) { return null; }
        public function save_user( $user ) { return true; }
    }
    final class Newsletter {
        public static function instance() {
            return 'broken' === $GLOBALS['newsletter_case'] ? new stdClass() : new NewsletterStandIn();
        }
    }
}
$GLOBALS['newsletter_case'] = $case;

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-schema.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-suppression-repository.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-member-subscription-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-registration-newsletter-service.php';

function newsletter_switch_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Newsletter switch test ({$GLOBALS['case']}) failed: {$message}\n" );
        exit( 1 );
    }
}

$memory = [];
$service = new IARF_Email_Member_Subscription_Service( new IARF_Email_Suppression_Repository( null, $memory ) );
$projection = $service->get( 7, iarf_notification_default_preferences() );
$streams = $projection['streams'];
$optional_description = $projection['global_optional']['description'];

if ( 'absent' === $case ) {
    newsletter_switch_assert( ! array_key_exists( 'newsletter', $streams ), 'no newsletter switch is offered' );
    newsletter_switch_assert( ! str_contains( $optional_description, 'newsletter' ), 'the optional email description does not mention a newsletter' );
} elseif ( 'installed' === $case ) {
    newsletter_switch_assert( array_key_exists( 'newsletter', $streams ), 'the newsletter switch is offered' );
    newsletter_switch_assert( $streams['newsletter']['label'] === 'Receive the IARF newsletter', 'the switch carries its label' );
    newsletter_switch_assert( $streams['newsletter']['reason'] === 'not_subscribed' && $streams['newsletter']['configurable'] === true, 'a member who is not subscribed can switch it on' );
    newsletter_switch_assert( str_contains( $optional_description, 'IARF newsletter subscription' ), 'the optional email description names the newsletter' );
} else {
    newsletter_switch_assert( array_key_exists( 'newsletter', $streams ), 'an installed plugin that cannot be used keeps its switch' );
    newsletter_switch_assert( $streams['newsletter']['reason'] === 'provider_unavailable' && $streams['newsletter']['source'] === 'unavailable', 'the switch says the provider is unavailable' );
    newsletter_switch_assert( $streams['newsletter']['configurable'] === false, 'the switch cannot be used while the provider is unavailable' );
}

echo "Newsletter switch test passed ({$case}).\n";
