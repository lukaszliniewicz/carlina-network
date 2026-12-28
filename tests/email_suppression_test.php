<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['email_suppression_filter_enabled'] = true;
$GLOBALS['email_suppression_options'] = [ 'iarf_email_schema_version' => '1.0.0' ];
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); }
function apply_filters( $tag, $value ) { return 'iarf_email_unsubscribe_enabled' === $tag ? $GLOBALS['email_suppression_filter_enabled'] : $value; }
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function get_option( $key, $default = false ) { return $GLOBALS['email_suppression_options'][ $key ] ?? $default; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function esc_url( $url ) { return (string) $url; }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false; }
function register_rest_route( ...$args ) {}
function get_bloginfo( $key = '' ) { return 'Example Network'; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
$GLOBALS['email_suppression_strings'] = [];
function __( $text, $domain = '' ) { $GLOBALS['email_suppression_strings'][] = [ $text, IARF_Mail_Locale::active_locale() ]; return $text; }
function get_user_meta( $user_id, $key, $single = false ) { return 'locale' === $key && in_array( (int) $user_id, [ 9, 21 ], true ) ? 'pl_PL' : ''; }
function get_user_by( $field, $value ) { return 'email' === $field && 'calendar-member@example.test' === $value ? (object) [ 'ID' => 21 ] : false; }

if ( ! class_exists( 'WP_REST_Response' ) ) {
    class WP_REST_Response {
        private $data;
        private $status;
        private $headers = [];
        public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
        public function get_data() { return $this->data; }
        public function get_status() { return $this->status; }
        public function header( $name, $value ) { $this->headers[ $name ] = $value; }
        public function get_headers() { return $this->headers; }
    }
}

$base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/';
foreach ( [
    'class-email-stream-registry.php',
    'class-email-identity.php',
    'class-email-identity-resolver.php',
    'class-outbound-email.php',
    'class-email-transport-result.php',
    'class-email-schema.php',
    'class-email-suppression-repository.php',
    'class-email-unsubscribe-token-store.php',
    'class-email-subscription-service.php',
    'class-email-unsubscribe-controller.php',
] as $file ) require_once $base . $file;
require_once dirname( $base ) . '/class-mail-locale.php';

function email_suppression_assert( $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Email suppression test failed: {$message}\n" ); exit( 1 ); }
}

$now = 1_750_000_000;
$clock = static function() use ( &$now ) { return $now; };
$rows = [];
$tokens = [];
$repo = new IARF_Email_Suppression_Repository( null, $rows, $clock );
$store = new IARF_Email_Unsubscribe_Token_Store( null, $tokens, $clock );
$service = new IARF_Email_Subscription_Service(
    $repo,
    $store,
    static function( $token ) { return 'https://example.test/wp-json/iarf/v1/email/unsubscribe?token=' . rawurlencode( $token ); }
);
IARF_Email_Subscription_Service::set_instance_for_tests( $service );

$hash = IARF_Email_Suppression_Repository::hash_email( 'Member@Example.test' );
email_suppression_assert( strlen( $hash ) === 64 && $hash === hash( 'sha256', 'member@example.test' ), 'email normalization and hashing are stable' );
email_suppression_assert( $repo->add( 'member@example.test', 'global_optional', 'manual', 'manual', 'event-1', 7 ) > 0, 'manual optional suppression inserts' );
email_suppression_assert( $repo->add( 'member@example.test', 'global_optional', 'manual', 'manual', 'event-1', 7 ) === 1, 'provider/manual event deduplication is idempotent' );
email_suppression_assert( $repo->check( 'member@example.test', 'digest' )['suppressed'] === true, 'global optional suppresses optional stream' );
email_suppression_assert( $repo->check( 'member@example.test', 'account' )['suppressed'] === false, 'ordinary optional suppression does not block mandatory mail' );
email_suppression_assert( $repo->add( 'member@example.test', 'global_all', 'hard_bounce', 'provider', 'bounce-1' ) > 0, 'hard bounce global suppression inserts' );
email_suppression_assert( $repo->check( 'member@example.test', 'account' )['suppressed'] === true, 'hard bounce blocks mandatory mail' );
email_suppression_assert( $repo->revoke( 1 ) === true, 'suppression records can be revoked' );
email_suppression_assert( $repo->check( 'member@example.test', 'digest' )['suppressed'] === true, 'revoking one scope leaves the other active' );

$policy_rows = [];
$policy_repo = new IARF_Email_Suppression_Repository( null, $policy_rows, $clock );
$schema_source = (string) file_get_contents( $base . 'class-email-schema.php' );
email_suppression_assert( strpos( $schema_source, 'provider_event_id varchar(191) DEFAULT NULL' ) !== false && strpos( $schema_source, 'UNIQUE KEY provider_event_unique' ) !== false, 'schema stores nullable provider IDs with a unique replay key' );
email_suppression_assert( false === $policy_repo->add( 'policy@example.test', 'global_all', 'complaint', 'provider', 'complaint-1' ), 'complaints cannot create global-all suppression' );
email_suppression_assert( false === $policy_repo->add( 'policy@example.test', 'global_optional', 'hard_bounce', 'provider', 'bounce-2' ), 'hard bounces cannot use ordinary optional scope' );
email_suppression_assert( false === $policy_repo->add( 'policy@example.test', 'global_optional', 'manual', 'provider', "bad/id" ), 'provider event IDs reject unsafe opaque values' );
email_suppression_assert( false === $policy_repo->add( 'policy@example.test', 'global_optional', 'manual', 'provider', ' ' ), 'provider event IDs reject whitespace-only values' );
email_suppression_assert( false === $policy_repo->add( 'policy@example.test', 'global_optional', 'manual', 'provider', str_repeat( 'a', 192 ) ), 'provider event IDs are bounded' );
$provider_first = $policy_repo->add( 'policy@example.test', 'global_optional', 'provider', 'provider', 'event-opaque-1' );
$provider_replay = $policy_repo->add( 'policy@example.test', 'global_optional', 'provider', 'provider', 'event-opaque-1' );
$provider_no_id_one = $policy_repo->add( 'policy@example.test', 'global_optional', 'manual', 'manual' );
$provider_no_id_two = $policy_repo->add( 'policy@example.test', 'global_optional', 'manual', 'manual' );
email_suppression_assert( $provider_first > 0 && $provider_replay === $provider_first, 'provider event replay is idempotent' );
email_suppression_assert( $provider_no_id_one > 0 && $provider_no_id_two > $provider_no_id_one, 'multiple records without provider IDs remain legal' );

$fresh = 'fresh@example.test';
$email = new IARF_Outbound_Email( [
    'stream' => 'digest',
    'to' => $fresh,
    'subject' => 'Digest',
    'html' => '<p>Digest body.</p>',
    'plain_text' => 'Digest body.',
    'recipient_user_id' => 9,
    'message_id' => 'Message-ID: <digest-9@example.test>',
] );
$prepared = $service->prepare( $email );
email_suppression_assert( $prepared['status'] === 'send' && $prepared['email'] instanceof IARF_Outbound_Email, 'one-click stream preflight sends an enriched envelope' );
$enriched = $prepared['email'];
$headers = implode( "\n", $enriched->headers() );
email_suppression_assert( substr_count( $headers, 'List-Unsubscribe:' ) === 1 && substr_count( $headers, 'List-Unsubscribe-Post:' ) === 1, 'RFC 8058 headers are present exactly once' );
email_suppression_assert( strpos( $headers, 'List-Unsubscribe-Post: List-Unsubscribe=One-Click' ) !== false, 'RFC 8058 method header is exact' );
email_suppression_assert( strpos( $enriched->html(), 'Stop this digest email' ) !== false, 'HTML contains a stream-scoped unsubscribe link' );
email_suppression_assert( strpos( $enriched->plain_text(), 'Stop this digest email:' ) !== false, 'plain text contains a stream-scoped unsubscribe link' );
email_suppression_assert( strpos( $enriched->html(), 'Manage email preferences' ) !== false, 'HTML contains a separate preference-centre link' );
email_suppression_assert( strpos( $enriched->plain_text(), 'Manage email preferences:' ) !== false, 'plain text contains a separate preference-centre link' );
email_suppression_assert( false === strpos( $enriched->html(), 'Unsubscribe or manage email subscriptions' ) && false === strpos( $enriched->plain_text(), 'Unsubscribe or manage email subscriptions' ), 'generic unsubscribe copy is not emitted' );
email_suppression_assert( count( $tokens ) === 1 && ! isset( $tokens[1]['token'] ), 'token storage contains no raw token' );
$raw_token = (string) ( preg_match( '/token=([a-f0-9]{64})/', $headers, $match ) ? $match[1] : '' );
email_suppression_assert( preg_match( '/\A[a-f0-9]{64}\z/', $raw_token ) === 1, 'issued token is exactly 64 lowercase hex characters' );
$poll_tokens = [];
$poll_service = new IARF_Email_Subscription_Service(
    $repo,
    new IARF_Email_Unsubscribe_Token_Store( null, $poll_tokens, $clock ),
    static function( $token ) { return 'https://example.test/wp-json/iarf/v1/email/unsubscribe?token=' . rawurlencode( $token ); }
);
$poll_result = $poll_service->prepare( new IARF_Outbound_Email( [ 'stream' => 'scheduling_poll', 'to' => 'poll@example.test', 'subject' => 'Poll', 'html' => '<p>Poll</p>' ] ) );
email_suppression_assert( $poll_result['status'] === 'send' && ( $poll_tokens[1]['scope'] ?? '' ) === 'stream:scheduling_poll', 'scheduling-poll one-click tokens are bound to the exact scheduling-poll scope' );
email_suppression_assert( $poll_service->suppression_repository()->check( 'poll@example.test', 'digest' )['suppressed'] === false, 'scheduling-poll one-click scope does not suppress digest mail' );
$http_tokens = [];
$http_service = new IARF_Email_Subscription_Service(
    $repo,
    new IARF_Email_Unsubscribe_Token_Store( null, $http_tokens, $clock ),
    static function( $token ) { return 'http://evil.example.com/wp-json/iarf/v1/email/unsubscribe?token=' . rawurlencode( $token ); }
);
$http_result = $http_service->prepare( new IARF_Outbound_Email( [ 'stream' => 'digest', 'to' => 'http@example.test', 'subject' => 'Digest', 'html' => '<p>Digest</p>' ] ) );
email_suppression_assert( $http_result['status'] === 'fail' && $http_result['reason'] === 'unsubscribe_uri_unavailable', 'arbitrary HTTP unsubscribe hosts are rejected' );
$lookalike_tokens = [];
$lookalike_service = new IARF_Email_Subscription_Service(
    $repo,
    new IARF_Email_Unsubscribe_Token_Store( null, $lookalike_tokens, $clock ),
    static function( $token ) { return 'https://example.test/wp-json/iarf/v1/email/unsubscribe/extra?token=' . rawurlencode( $token ); }
);
$lookalike_result = $lookalike_service->prepare( new IARF_Outbound_Email( [ 'stream' => 'digest', 'to' => 'lookalike@example.test', 'subject' => 'Digest', 'html' => '<p>Digest</p>' ] ) );
email_suppression_assert( $lookalike_result['status'] === 'fail' && $lookalike_result['reason'] === 'unsubscribe_uri_unavailable', 'lookalike unsubscribe paths are rejected' );
$extra_query_tokens = [];
$extra_query_service = new IARF_Email_Subscription_Service(
    $repo,
    new IARF_Email_Unsubscribe_Token_Store( null, $extra_query_tokens, $clock ),
    static function( $token ) { return 'https://example.test/wp-json/iarf/v1/email/unsubscribe?token=' . rawurlencode( $token ) . '&recipient=leak'; }
);
$extra_query_result = $extra_query_service->prepare( new IARF_Outbound_Email( [ 'stream' => 'digest', 'to' => 'query@example.test', 'subject' => 'Digest', 'html' => '<p>Digest</p>' ] ) );
email_suppression_assert( $extra_query_result['status'] === 'fail' && $extra_query_result['reason'] === 'unsubscribe_uri_unavailable', 'unsubscribe URLs reject extra query data' );
email_suppression_assert(
    false === $service->apply_token_record( [
        'email_hash' => IARF_Email_Suppression_Repository::hash_email( 'scope-confusion@example.test' ),
        'user_id' => 13,
        'stream' => 'digest',
        'scope' => 'stream:newsletter',
    ] ),
    'token application rejects a scope that is valid but does not match its bound stream'
);

class Email_Suppression_Test_Request {
    public function __construct( private array $params, private array $body = [] ) {}
    public function get_param( $name ) { return $this->params[ $name ] ?? null; }
    public function get_body_params() { return $this->body; }
    public function get_route() { return '/iarf/v1/email/unsubscribe'; }
    public function get_method() { return isset( $this->body['List-Unsubscribe'] ) ? 'POST' : 'GET'; }
    public function get_header( $name ) { return 'Accept' === $name ? 'text/html' : ''; }
}
$before_get = $tokens[1]['consumed_at'];
$get = IARF_Email_Unsubscribe_Controller::get( new Email_Suppression_Test_Request( [ 'token' => $raw_token ] ) );
email_suppression_assert( $get->get_status() === 200 && $tokens[1]['consumed_at'] === $before_get, 'GET is informational and does not mutate' );
$browser_request = new Email_Suppression_Test_Request( [ 'token' => $raw_token ] );
ob_start();
$browser_served = IARF_Email_Unsubscribe_Controller::serve_browser_response( false, $get, $browser_request );
$browser_html = ob_get_clean();
email_suppression_assert( $browser_served === true && strpos( $browser_html, '<form method="post"' ) !== false, 'browser GET renders a confirmation form on the exact route' );
email_suppression_assert( strpos( $browser_html, 'Example Network' ) !== false && strpos( $browser_html, 'preference centre' ) !== false, 'browser page uses configured branding and direct preference link' );
email_suppression_assert( strpos( $browser_html, 'List-Unsubscribe' ) !== false && strpos( $browser_html, 'noindex,nofollow,noarchive' ) !== false, 'browser form and crawler controls are present' );
email_suppression_assert( strpos( $browser_html, '<meta name="referrer" content="no-referrer">' ) !== false, 'browser confirmation suppresses bearer-token referrers in markup' );
$response_headers = $get->get_headers();
email_suppression_assert( ( $response_headers['Referrer-Policy'] ?? '' ) === 'no-referrer', 'REST response suppresses bearer-token referrers at the HTTP boundary' );
$post = IARF_Email_Unsubscribe_Controller::post( new Email_Suppression_Test_Request( [ 'token' => $raw_token ], [ 'List-Unsubscribe' => 'One-Click' ] ) );
email_suppression_assert( $post->get_status() === 200 && $post->get_data()['success'] === true, 'RFC 8058 POST consumes a valid token' );
email_suppression_assert( $repo->check( $fresh, 'digest' )['suppressed'] === true, 'POST applies the token-bound stream suppression' );
$replay = IARF_Email_Unsubscribe_Controller::post( new Email_Suppression_Test_Request( [ 'token' => $raw_token ], [ 'List-Unsubscribe' => 'One-Click' ] ) );
email_suppression_assert( $replay->get_status() === 200 && $replay->get_data()['success'] === true && count( $rows ) === 3, 'replay is generic/idempotent and creates no duplicate active record' );
$browser_post_request = new Email_Suppression_Test_Request( [ 'token' => $raw_token ], [ 'List-Unsubscribe' => 'One-Click' ] );
ob_start();
$browser_post_served = IARF_Email_Unsubscribe_Controller::serve_browser_response( false, $replay, $browser_post_request );
$browser_post_html = ob_get_clean();
email_suppression_assert( $browser_post_served === true && strpos( $browser_post_html, 'Email preferences updated' ) !== false && strpos( $browser_post_html, 'The unsubscribe request could not be completed' ) === false, 'browser POST renders generic success without token or identity data' );
$bad_body = IARF_Email_Unsubscribe_Controller::post( new Email_Suppression_Test_Request( [ 'token' => $raw_token ], [] ) );
email_suppression_assert( $bad_body->get_status() === 400, 'POST requires the RFC body field' );

$coursework = $service->prepare( new IARF_Outbound_Email( [ 'stream' => 'coursework', 'to' => 'coursework@example.test', 'subject' => 'Coursework', 'html' => '<p>Coursework</p>' ] ) );
email_suppression_assert( $coursework['status'] === 'send' && preg_match( '/List-Unsubscribe:/', implode( "\n", $coursework['email']->headers() ) ), 'coursework is a one-click stream' );
email_suppression_assert( strpos( $coursework['email']->html(), 'Stop these coursework emails' ) !== false && strpos( $coursework['email']->plain_text(), 'Stop these coursework emails:' ) !== false, 'coursework one-click copy names the stream' );
preg_match( '/token=([a-f0-9]{64})/', implode( "\n", $coursework['email']->headers() ), $coursework_match );
$coursework_token = $coursework_match[1] ?? '';
$coursework_post = IARF_Email_Unsubscribe_Controller::post( new Email_Suppression_Test_Request( [ 'token' => $coursework_token ], [ 'List-Unsubscribe' => 'One-Click' ] ) );
email_suppression_assert( $coursework_post->get_status() === 200 && $coursework_post->get_data()['success'] === true, 'a coursework one-click POST consumes its token' );
email_suppression_assert( $repo->check( 'coursework@example.test', 'coursework' )['suppressed'] === true, 'a coursework one-click unsubscribe stops the coursework stream' );
email_suppression_assert( $repo->check( 'coursework@example.test', 'digest' )['suppressed'] === false && $repo->check( 'coursework@example.test', 'library_share' )['suppressed'] === false && $repo->check( 'coursework@example.test', 'scheduling_poll' )['suppressed'] === false, 'a coursework one-click unsubscribe stops no other stream' );

$lapsed = 'lapsed@example.test';
$lapsed_email = $service->prepare( new IARF_Outbound_Email( [ 'stream' => 'digest', 'to' => $lapsed, 'subject' => 'Digest', 'html' => '<p>Digest</p>' ] ) );
email_suppression_assert( $lapsed_email['status'] === 'send', 'a digest can be prepared for the replay-after-resubscribe scenario' );
preg_match( '/token=([a-f0-9]{64})/', implode( "\n", $lapsed_email['email']->headers() ), $lapsed_match );
$lapsed_token = $lapsed_match[1] ?? '';
email_suppression_assert( preg_match( '/\A[a-f0-9]{64}\z/', $lapsed_token ) === 1, 'the scenario token is a 64-character capability' );
$first_lapsed = IARF_Email_Unsubscribe_Controller::post( new Email_Suppression_Test_Request( [ 'token' => $lapsed_token ], [ 'List-Unsubscribe' => 'One-Click' ] ) );
email_suppression_assert( $first_lapsed->get_data()['success'] === true && $repo->check( $lapsed, 'digest' )['suppressed'] === true, 'the first one-click POST suppresses the digest' );
foreach ( $rows as $row_id => $row ) {
    if ( $row['email_hash'] === IARF_Email_Suppression_Repository::hash_email( $lapsed ) ) $repo->revoke( $row_id );
}
email_suppression_assert( $repo->check( $lapsed, 'digest' )['suppressed'] === false, 'a member who switches the digest back on has no digest suppression' );
$replayed_lapsed = IARF_Email_Unsubscribe_Controller::post( new Email_Suppression_Test_Request( [ 'token' => $lapsed_token ], [ 'List-Unsubscribe' => 'One-Click' ] ) );
email_suppression_assert( $replayed_lapsed->get_data()['success'] === true && $repo->check( $lapsed, 'digest' )['suppressed'] === true, 'a used unsubscribe link within its life applies the unsubscribe again' );
IARF_Email_Unsubscribe_Controller::post( new Email_Suppression_Test_Request( [ 'token' => $lapsed_token ], [ 'List-Unsubscribe' => 'One-Click' ] ) );
$lapsed_active = array_filter( $repo->active_for_hash( IARF_Email_Suppression_Repository::hash_email( $lapsed ) ) ?? [], static fn( $row ) => 'stream:digest' === $row['scope'] );
email_suppression_assert( count( $lapsed_active ) === 1, 'repeated replays keep exactly one active digest suppression' );

$mandatory = $service->prepare( new IARF_Outbound_Email( [ 'stream' => 'account', 'to' => $fresh, 'subject' => 'Account', 'html' => '<p>Account</p>' ] ) );
email_suppression_assert( $mandatory['status'] === 'send' && ! preg_match( '/List-Unsubscribe:/', implode( "\n", $mandatory['email']->headers() ) ), 'mandatory streams have no one-click headers' );
email_suppression_assert( false === strpos( $mandatory['email']->html(), 'Manage email preferences' ) && false === strpos( $mandatory['email']->plain_text(), 'Manage email preferences:' ), 'mandatory streams have no visible preference link' );
$conversation = $service->prepare( new IARF_Outbound_Email( [ 'stream' => 'conversation', 'to' => 'conversation@example.test', 'subject' => 'Conversation', 'html' => '<p>Conversation</p>' ] ) );
email_suppression_assert( $conversation['status'] === 'send' && ! preg_match( '/List-Unsubscribe:/', implode( "\n", $conversation['email']->headers() ) ), 'optional transactional streams without one-click have no unsubscribe headers' );
email_suppression_assert( strpos( $conversation['email']->html(), 'Manage email preferences' ) !== false && strpos( $conversation['email']->plain_text(), 'Manage email preferences:' ) !== false, 'optional transactional streams expose only preference management' );
email_suppression_assert( false === strpos( $conversation['email']->html(), 'Stop this conversation email' ) && false === strpos( $conversation['email']->plain_text(), 'Stop this conversation email:' ), 'optional transactional streams do not claim stream unsubscribe copy' );
$calendar = $service->prepare( new IARF_Outbound_Email( [ 'stream' => 'calendar_subscription', 'to' => 'calendar@example.test', 'subject' => 'Calendar', 'html' => '<p>Calendar</p>' ] ) );
email_suppression_assert( strpos( $calendar['email']->html(), 'Stop this calendar subscription email' ) !== false && strpos( $calendar['email']->plain_text(), 'Stop this calendar subscription email:' ) !== false, 'calendar one-click copy names the exact stream' );
$mail_strings = $GLOBALS['email_suppression_strings'];
email_suppression_assert( in_array( [ 'Stop this digest email', 'pl_PL' ], $mail_strings, true ), 'the digest unsubscribe line is worded in the recipient locale' );
email_suppression_assert( in_array( [ 'Manage email preferences', 'pl_PL' ], $mail_strings, true ), 'the preference-centre line is worded in the recipient locale' );
email_suppression_assert( in_array( [ 'Stop this calendar subscription email', 'en_US' ], $mail_strings, true ), 'mail with no recipient account keeps the site English' );
$digest_again = $service->prepare( new IARF_Outbound_Email( [ 'stream' => 'digest', 'to' => 'again@example.test', 'subject' => 'Digest', 'html' => '<p>Digest</p>', 'plain_text' => 'Digest body.' ] ) );
email_suppression_assert( substr_count( $digest_again['email']->html(), 'class="iarf-email-unsubscribe"' ) === 1 && substr_count( $digest_again['email']->html(), 'class="iarf-email-manage"' ) === 1, 'one-click HTML contains one unsubscribe and one manage link' );
$GLOBALS['email_suppression_filter_enabled'] = false;
$disabled = $service->prepare( new IARF_Outbound_Email( [ 'stream' => 'newsletter', 'to' => 'other@example.test', 'subject' => 'News', 'html' => '<p>News</p>' ] ) );
email_suppression_assert( $disabled['status'] === 'send' && ! preg_match( '/List-Unsubscribe:/', implode( "\n", $disabled['email']->headers() ) ), 'feature gate disables enrichment without disabling suppression checks' );
email_suppression_assert( strpos( $disabled['email']->html(), 'Manage email preferences' ) !== false && false === strpos( $disabled['email']->html(), 'Stop this newsletter email' ), 'disabled one-click streams retain only preference management copy' );

class Email_Suppression_Failing_WPDB {
    public $prefix = 'wp_';
    public $last_error = 'simulated read failure';
    public function prepare( $query, ...$args ) { return $query; }
    public function get_results( $query, $output = null ) { return false; }
}
$failing_repo = new IARF_Email_Suppression_Repository( new Email_Suppression_Failing_WPDB(), $policy_rows, $clock );
$failing_service = new IARF_Email_Subscription_Service( $failing_repo, $store, static function( $token ) { return 'https://example.test/wp-json/iarf/v1/email/unsubscribe?token=' . $token; } );
$optional_outage = $failing_service->prepare( new IARF_Outbound_Email( [ 'stream' => 'digest', 'to' => 'outage@example.test', 'subject' => 'Digest', 'html' => '<p>Digest</p>' ] ) );
$mandatory_outage = $failing_service->prepare( new IARF_Outbound_Email( [ 'stream' => 'account', 'to' => 'outage@example.test', 'subject' => 'Account', 'html' => '<p>Account</p>' ] ) );
email_suppression_assert( $optional_outage['status'] === 'fail' && $optional_outage['reason'] === 'suppression_unavailable' && ! empty( $optional_outage['retryable'] ), 'suppression DB read failure fails optional preflight retryably' );
email_suppression_assert( $mandatory_outage['status'] === 'send', 'suppression DB read failure does not block mandatory mail' );

// A Calendar announcement sent without an account is recorded against the member who owns the address,
// so that the member can lift the unsubscribe and it follows them if their address changes.
$GLOBALS['email_suppression_filter_enabled'] = true;
$owned_tokens = [];
$owned_service = new IARF_Email_Subscription_Service(
    $repo,
    new IARF_Email_Unsubscribe_Token_Store( null, $owned_tokens, $clock ),
    static function( $token ) { return 'https://example.test/wp-json/iarf/v1/email/unsubscribe?token=' . rawurlencode( $token ); }
);
$owned = $owned_service->prepare( new IARF_Outbound_Email( [ 'stream' => 'calendar_subscription', 'to' => 'calendar-member@example.test', 'subject' => 'Calendar', 'html' => '<p>Calendar</p>' ] ) );
email_suppression_assert( $owned['status'] === 'send' && ( $owned_tokens[1]['user_id'] ?? 0 ) === 21, 'a Calendar announcement to a member\'s address records that member as the owner of its unsubscribe' );
$unowned = $owned_service->prepare( new IARF_Outbound_Email( [ 'stream' => 'calendar_subscription', 'to' => 'nobody@example.test', 'subject' => 'Calendar', 'html' => '<p>Calendar</p>' ] ) );
email_suppression_assert( $unowned['status'] === 'send' && ( $owned_tokens[2]['user_id'] ?? 0 ) === 0, 'an address with no account is recorded with no owner' );

// The manage line of a message without a one-click link is in the language of the account its address belongs to.
$GLOBALS['email_suppression_strings'] = [];
$managed = $owned_service->prepare( new IARF_Outbound_Email( [ 'stream' => 'activity', 'to' => 'calendar-member@example.test', 'subject' => 'Activity', 'html' => '<p>Activity</p>' ] ) );
$manage_locales = array_values( array_map( static fn( $entry ) => $entry[1], array_filter( $GLOBALS['email_suppression_strings'], static fn( $entry ) => 'Manage email preferences' === $entry[0] ) ) );
email_suppression_assert( $managed['status'] === 'send' && $manage_locales === [ 'pl_PL' ], 'the manage line of a message to a member\'s address is in that member\'s language' );

// The repair of earlier unsubscribes recorded with no account counts by default and writes only when asked.
$owner_memory = [];
$owner_repo = new IARF_Email_Suppression_Repository( null, $owner_memory );
$owner_repo->add( 'calendar-member@example.test', 'stream:calendar_subscription', 'unsubscribe', 'unsubscribe', '', 0 );
$owner_repo->add( 'calendar-member@example.test', 'stream:calendar_subscription', 'complaint', 'provider', 'owner-complaint', 0 );
$owner_repo->add( 'nobody@example.test', 'stream:calendar_subscription', 'unsubscribe', 'unsubscribe', '', 0 );
$counted = $owner_repo->attribute_unowned_unsubscribes( [ 21 => 'calendar-member@example.test' ] );
email_suppression_assert( $counted === [ 'matched' => 1, 'updated' => 0 ] && $owner_memory[1]['user_id'] === 0, 'the owner repair counts without writing unless it is asked to apply' );
$applied = $owner_repo->attribute_unowned_unsubscribes( [ 21 => 'calendar-member@example.test' ], true );
email_suppression_assert( $applied === [ 'matched' => 1, 'updated' => 1 ] && $owner_memory[1]['user_id'] === 21 && $owner_memory[2]['user_id'] === 0 && $owner_memory[3]['user_id'] === 0, 'the owner repair attributes only the member\'s own unsubscribe, not complaints or other addresses' );

echo "Email suppression test passed.\n";
