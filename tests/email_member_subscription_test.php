<?php

declare(strict_types=1);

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
    return (int) $user_id === 7 ? (object) [ 'ID' => 7, 'user_email' => $GLOBALS['member_subscription_email'] ?? 'member@example.test' ] : null;
}
function get_current_user_id(): int { return 7; }
function get_user_meta( $user_id, $key, $single = true ) { return $GLOBALS['member_subscription_meta'][ (int) $user_id ][ (string) $key ] ?? ''; }
function update_user_meta( $user_id, $key, $value ): bool { $GLOBALS['member_subscription_meta'][ (int) $user_id ][ (string) $key ] = $value; return true; }
function rest_ensure_response( $value ) { return new class( $value ) { public function __construct( private $data ) {} public function get_data() { return $this->data; } }; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-schema.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-suppression-repository.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-member-subscription-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-service.php';

function member_subscription_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Member subscription test failed: {$message}\n" );
        exit( 1 );
    }
}

$memory = [];
$repo = new IARF_Email_Suppression_Repository( null, $memory );
$service = new IARF_Email_Member_Subscription_Service( $repo );
$prefs = iarf_notification_default_preferences();

$projection = $service->get( 7, $prefs );
member_subscription_assert( isset( $projection['global_optional'], $projection['streams'] ), 'projection has stable root resources' );
$projected_keys = array_keys( $projection['streams'] );
// The Library's stream and the newsletter switch are listed only where their plugins are installed, and this run starts without either.
$registered_keys = array_values( array_diff( IARF_Email_Stream_Registry::keys(), class_exists( 'Free_Library', false ) ? [] : [ 'library_share' ], class_exists( 'Newsletter' ) ? [] : [ 'newsletter' ] ) );
sort( $projected_keys );
sort( $registered_keys );
member_subscription_assert( $projected_keys === $registered_keys, 'projection covers every registered stream' );
member_subscription_assert( $projection['streams']['account']['mandatory'] === true && $projection['streams']['account']['configurable'] === false, 'account mail is visibly mandatory' );
member_subscription_assert( $projection['streams']['reminder']['label'] === 'Calendar and course reminders' && $projection['streams']['reminder']['configurable'] === false && $projection['streams']['reminder']['preference_key'] === null, 'generic reminders do not masquerade as scheduling-poll preferences' );
member_subscription_assert( $projection['streams']['scheduling_poll']['label'] === 'Scheduling poll summaries' && $projection['streams']['scheduling_poll']['preference_key'] === 'scheduling_poll_organizer.email_enabled', 'scheduling-poll summaries have their own preference projection' );
member_subscription_assert( $projection['streams']['coursework']['label'] === 'Coursework' && $projection['streams']['coursework']['description'] === 'Email about coursework that is due, that has been graded or returned, and that waits for you to grade.' && $projection['streams']['coursework']['preference_key'] === 'coursework.email_enabled', 'coursework email has its own preference projection' );
member_subscription_assert( $projection['streams']['coursework']['enabled'] === true && $projection['streams']['coursework']['effective_enabled'] === true, 'coursework email is on by default' );
$coursework_capped_prefs = $prefs;
$coursework_capped_prefs['email_frequency'] = 'none';
member_subscription_assert( $service->get( 7, $coursework_capped_prefs )['streams']['coursework']['enabled'] === false, 'the global email switch caps the coursework stream' );
$coursework_disabled = $service->apply( 7, $prefs, [ 'streams' => [ 'coursework' => false ] ] );
member_subscription_assert( ! is_wp_error( $coursework_disabled ) && $coursework_disabled['coursework']['email_enabled'] === false, 'coursework stream opt-out updates its canonical preference' );
$coursework_restored = $service->apply( 7, $coursework_disabled, [ 'streams' => [ 'coursework' => true ] ] );
member_subscription_assert( ! is_wp_error( $coursework_restored ) && $coursework_restored['coursework']['email_enabled'] === true, 'coursework stream opt-in updates its canonical preference' );
member_subscription_assert( $projection['streams']['calendar_subscription']['source'] === 'calendar' && $projection['streams']['calendar_subscription']['configurable'] === true, 'calendar delivery pause/resume is exposed separately from Calendar criteria management' );
member_subscription_assert( $projection['streams']['calendar_subscription']['criteria_active'] === false && $projection['streams']['calendar_subscription']['delivery_effective'] === false, 'missing Calendar criteria are projected separately from delivery permission' );
member_subscription_assert( isset( $projection['streams']['digest']['composite']['contributors']['network'], $projection['streams']['digest']['composite']['contributors']['messages'], $projection['streams']['digest']['composite']['contributors']['groups_meetings'], $projection['streams']['digest']['composite']['contributors']['courses_sessions'] ), 'Digest projection explains each composite contributor' );
member_subscription_assert( $projection['streams']['digest']['enabled'] === true && $projection['streams']['digest']['effective_enabled'] === true, 'Digest envelope state is independent of the Network section cadence' );
member_subscription_assert( $projection['streams']['digest']['composite']['contributors']['network']['policy_enabled'] === false && $projection['streams']['digest']['composite']['contributors']['messages']['policy_enabled'] === true, 'Digest contributor policy reflects normalized section preferences' );
$empty_digest_prefs = iarf_notification_default_preferences();
$empty_digest_prefs['email_frequency'] = 'none';
$empty_digest_prefs['messages']['email_frequency'] = 'none';
$empty_digest_projection = $service->get( 7, $empty_digest_prefs )['streams']['digest']['composite']['whole_envelope'];
member_subscription_assert( $empty_digest_projection['paused'] === false && $empty_digest_projection['delivery_allowed'] === true && $empty_digest_projection['content_policy_enabled'] === false && $empty_digest_projection['content_policy_reason'] === 'section_cadence_or_eligibility', 'Digest projection distinguishes an allowed envelope from disabled section policy' );
member_subscription_assert( ! array_key_exists( 'newsletter', $projection['streams'] ), 'without the Newsletter plugin there is no newsletter switch' );
member_subscription_assert( ! str_contains( $projection['global_optional']['description'], 'newsletter' ), 'without the Newsletter plugin the optional email description does not mention it' );
member_subscription_assert( ! preg_match( '/member@example|[a-f0-9]{64}/i', json_encode( $projection ) ), 'projection contains no raw email or hash' );
$unavailable_repo = new IARF_Email_Suppression_Repository( (object) [] );
$unavailable_projection = ( new IARF_Email_Member_Subscription_Service( $unavailable_repo ) )->get( 7, $prefs );
member_subscription_assert( $unavailable_projection['suppression_available'] === false && $unavailable_projection['streams']['activity']['effective_enabled'] === false, 'optional delivery fails closed in the unavailable projection' );

member_subscription_assert( $repo->add( 'member@example.test', 'global_optional', 'manual', 'manual', '', 7 ) > 0, 'member can create global optional opt-out' );
$suppressed = $service->get( 7, $prefs );
member_subscription_assert( $suppressed['global_optional']['enabled'] === false && $suppressed['global_optional']['configurable'] === true, 'global opt-out is shown as reversible' );
member_subscription_assert( $suppressed['streams']['conversation']['effective_enabled'] === false, 'global optional opt-out affects optional streams' );
member_subscription_assert( empty( $suppressed['streams']['conversation']['protected'] ), 'a member-owned global opt-out is not mislabelled as a protected stream block' );
member_subscription_assert( $suppressed['streams']['account']['effective_enabled'] === true, 'global optional opt-out does not affect account mail' );

$restored = $service->apply( 7, $prefs, [ 'global_optional' => true ] );
member_subscription_assert( ! is_wp_error( $restored ), 'member can re-enable own optional opt-out' );
member_subscription_assert( $service->get( 7, $restored )['global_optional']['enabled'] === true, 'global optional opt-out was revoked' );

member_subscription_assert( $repo->add( 'member@example.test', 'stream:digest', 'unsubscribe', 'unsubscribe', '', 7 ) > 0, 'stream unsubscribe can be represented' );
$stream_restored = $service->apply( 7, $prefs, [ 'streams' => [ 'digest' => true ] ] );
member_subscription_assert( ! is_wp_error( $stream_restored ), 'member can explicitly re-enable own stream unsubscribe' );
member_subscription_assert( $service->get( 7, $stream_restored )['streams']['digest']['effective_enabled'] === true, 'stream unsubscribe is revoked by exact stream action' );

$digest_memory = [];
$digest_repo = new IARF_Email_Suppression_Repository( null, $digest_memory );
$digest_service = new IARF_Email_Member_Subscription_Service( $digest_repo );
$digest_prefs = iarf_notification_default_preferences();
$digest_prefs['network_digest_frequency'] = 'weekly';
$digest_prefs['messages']['email_frequency'] = 'daily';
$digest_prefs['email_frequency'] = 'weekly';
$digest_prefs['groups'][12] = [ 'email_frequency' => 'daily', 'push_enabled' => null, 'in_app_enabled' => null ];
$digest_prefs['courses'][42] = 'weekly';
$digest_off = $digest_service->apply( 7, $digest_prefs, [ 'streams' => [ 'digest' => false ] ] );
member_subscription_assert( ! is_wp_error( $digest_off ), 'whole-Digest pause is accepted' );
member_subscription_assert( $digest_off['network_digest_frequency'] === 'weekly' && $digest_off['messages']['email_frequency'] === 'daily' && $digest_off['groups'][12]['email_frequency'] === 'daily' && $digest_off['courses'][42] === 'weekly', 'whole-Digest pause preserves every section preference' );
$digest_paused = $digest_service->get( 7, $digest_off )['streams']['digest'];
member_subscription_assert( $digest_paused['enabled'] === false && $digest_paused['effective_enabled'] === false && $digest_paused['composite']['whole_envelope']['reason'] === 'unsubscribe', 'whole-Digest pause is represented by the member-owned stream suppression' );
$digest_service->apply( 7, $digest_off, [ 'streams' => [ 'digest' => false ] ] );
$active_digest_unsubscribes = array_filter( $digest_memory, static function ( $row ) {
    return empty( $row['revoked_at'] ) && ( $row['scope'] ?? '' ) === 'stream:digest' && ( $row['reason'] ?? '' ) === 'unsubscribe';
} );
member_subscription_assert( count( $active_digest_unsubscribes ) === 1, 'repeating whole-Digest pause is idempotent' );
$digest_on = $digest_service->apply( 7, $digest_off, [ 'streams' => [ 'digest' => true ] ] );
member_subscription_assert( ! is_wp_error( $digest_on ) && $digest_on['network_digest_frequency'] === $digest_prefs['network_digest_frequency'] && $digest_on['messages'] === $digest_prefs['messages'], 'whole-Digest resume preserves section preferences exactly' );
member_subscription_assert( count( array_filter( $digest_memory, static function ( $row ) { return empty( $row['revoked_at'] ) && ( $row['scope'] ?? '' ) === 'stream:digest'; } ) ) === 0, 'whole-Digest resume revokes only the member unsubscribe' );
member_subscription_assert( $digest_repo->add( 'member@example.test', 'global_optional', 'manual', 'manual', '', 7 ) > 0, 'global optional pause can coexist with a Digest stream pause' );
member_subscription_assert( $digest_repo->add( 'member@example.test', 'stream:digest', 'unsubscribe', 'unsubscribe', '', 7 ) > 0, 'a member Digest pause can coexist with a broader pause' );
$digest_precedence = $digest_service->get( 7, $digest_prefs )['streams']['digest']['composite']['whole_envelope'];
member_subscription_assert( $digest_precedence['reason'] === 'manual' && $digest_precedence['precedence'][0] === 'global_all/provider_safety', 'Digest projection reports the broader optional pause before the stream pause' );
$digest_service->apply( 7, $digest_prefs, [ 'streams' => [ 'digest' => true ] ] );
member_subscription_assert( count( array_filter( $digest_memory, static function ( $row ) { return empty( $row['revoked_at'] ) && ( $row['scope'] ?? '' ) === 'global_optional'; } ) ) === 1, 'Digest resume does not clear the broader optional pause' );
member_subscription_assert( $digest_repo->add( 'member@example.test', 'stream:digest', 'complaint', 'provider', 'digest-complaint', 7 ) > 0, 'Digest provider complaint can be represented' );
$digest_protected_on = $digest_service->apply( 7, $digest_prefs, [ 'streams' => [ 'digest' => true ] ] );
member_subscription_assert( ! is_wp_error( $digest_protected_on ) && $digest_service->get( 7, $digest_protected_on )['streams']['digest']['protected'] === true, 'whole-Digest resume never clears protected provider suppression' );

$calendar_memory = [];
$calendar_repo = new IARF_Email_Suppression_Repository( null, $calendar_memory );
$calendar_service = new IARF_Email_Member_Subscription_Service( $calendar_repo );
$calendar_off = $calendar_service->apply( 7, $prefs, [ 'streams' => [ 'calendar_subscription' => false ] ] );
member_subscription_assert( ! is_wp_error( $calendar_off ), 'member can pause Calendar announcement delivery' );
$calendar_paused = $calendar_service->get( 7, $calendar_off )['streams']['calendar_subscription'];
member_subscription_assert( $calendar_paused['enabled'] === false && $calendar_paused['delivery_pause_reason'] === 'unsubscribe', 'Calendar pause is represented as a stream suppression' );
$calendar_on = $calendar_service->apply( 7, $calendar_off, [ 'streams' => [ 'calendar_subscription' => true ] ] );
member_subscription_assert( ! is_wp_error( $calendar_on ), 'member can resume Calendar announcement delivery' );
$calendar_resumed = $calendar_service->get( 7, $calendar_on )['streams']['calendar_subscription'];
member_subscription_assert( $calendar_resumed['enabled'] === true && $calendar_resumed['criteria_active'] === false, 'resuming delivery does not create or alter Calendar criteria' );
member_subscription_assert( count( array_filter( $calendar_memory, static function ( $row ) { return empty( $row['revoked_at'] ); } ) ) === 0, 'repeating Calendar pause/resume leaves no active duplicate suppression' );
member_subscription_assert( $calendar_repo->add( 'member@example.test', 'stream:calendar_subscription', 'complaint', 'provider', 'calendar-complaint', 7 ) > 0, 'Calendar provider complaint can be represented' );
$calendar_protected = $calendar_service->apply( 7, $prefs, [ 'streams' => [ 'calendar_subscription' => true ] ] );
member_subscription_assert( ! is_wp_error( $calendar_protected ) && $calendar_service->get( 7, $calendar_protected )['streams']['calendar_subscription']['protected'] === true, 'member resume never clears protected Calendar suppression' );

$poll_memory = [];
$poll_repo = new IARF_Email_Suppression_Repository( null, $poll_memory );
$poll_service = new IARF_Email_Member_Subscription_Service( $poll_repo );
$poll_baseline = $poll_service->get( 7, $prefs );
member_subscription_assert( $poll_repo->add( 'member@example.test', 'stream:scheduling_poll', 'unsubscribe', 'unsubscribe', '', 7 ) > 0, 'scheduling-poll stream unsubscribe can be represented' );
$poll_suppressed = $poll_service->get( 7, $prefs );
member_subscription_assert( $poll_suppressed['streams']['scheduling_poll']['effective_enabled'] === false && $poll_suppressed['streams']['digest']['effective_enabled'] === $poll_baseline['streams']['digest']['effective_enabled'], 'scheduling-poll suppression does not affect the digest stream' );
$poll_restored = $poll_service->apply( 7, $prefs, [ 'streams' => [ 'scheduling_poll' => true ] ] );
member_subscription_assert( ! is_wp_error( $poll_restored ) && $poll_service->get( 7, $poll_restored )['streams']['scheduling_poll']['effective_enabled'] === true, 'scheduling-poll stream unsubscribe is revoked by its exact stream action' );

member_subscription_assert( $repo->add( 'member@example.test', 'stream:digest', 'complaint', 'provider', 'complaint-1', 7 ) > 0, 'provider complaint can suppress a stream' );
$protected = $service->apply( 7, $prefs, [ 'streams' => [ 'digest' => true ] ] );
member_subscription_assert( ! is_wp_error( $protected ), 'protected stream re-enable remains a valid request' );
$protected_projection = $service->get( 7, $protected );
member_subscription_assert( $protected_projection['streams']['digest']['effective_enabled'] === false, 'provider complaint is never cleared by member action' );
member_subscription_assert( $protected_projection['streams']['digest']['configurable'] === false, 'protected stream suppression is not presented as member-reenableable' );
member_subscription_assert( $repo->add( 'member@example.test', 'global_optional', 'manual', 'manual', '', 7 ) > 0, 'a broader reversible opt-out can coexist with a protected stream complaint' );
$combined_projection = $service->get( 7, $prefs );
member_subscription_assert( $combined_projection['streams']['digest']['protected'] === true && $combined_projection['streams']['digest']['reason'] === 'complaint', 'strongest protected stream restriction remains visible behind a broader manual opt-out' );
member_subscription_assert( ! is_wp_error( $service->apply( 7, $prefs, [ 'global_optional' => true ] ) ), 'member can still revoke the broader manual opt-out' );
member_subscription_assert( $repo->add( 'member@example.test', 'global_all', 'hard_bounce', 'provider', 'bounce-1', 7 ) > 0, 'global hard bounce can suppress every stream' );
$hard_bounce_projection = $service->get( 7, $prefs );
member_subscription_assert( $hard_bounce_projection['streams']['account']['effective_enabled'] === false, 'mandatory delivery state reflects a global hard bounce' );
member_subscription_assert( $hard_bounce_projection['global_optional']['effective_enabled'] === false && $hard_bounce_projection['global_optional']['protected'] === true, 'global optional projection surfaces a stronger global hard-bounce restriction' );

$shared_memory = [];
$shared_repo = new IARF_Email_Suppression_Repository( null, $shared_memory );
member_subscription_assert( $shared_repo->add( 'member@example.test', 'global_optional', 'manual', 'manual', '', 99 ) > 0, 'another account can own a suppression for a shared mailbox' );
$shared_projection = ( new IARF_Email_Member_Subscription_Service( $shared_repo ) )->get( 7, $prefs );
member_subscription_assert( $shared_projection['global_optional']['protected'] === true && $shared_projection['global_optional']['configurable'] === false, 'another account suppression is never presented as member-reenableable' );

$legacy_reminder_patch = $service->apply( 7, $prefs, [ 'streams' => [ 'reminder' => false ] ] );
member_subscription_assert( ! is_wp_error( $legacy_reminder_patch ) && $legacy_reminder_patch['scheduling_poll_organizer']['email_enabled'] === $prefs['scheduling_poll_organizer']['email_enabled'], 'generic reminder updates do not mutate scheduling-poll preferences' );

$mixed_newsletter_patch = $service->apply( 7, $prefs, [ 'global_optional' => false, 'streams' => [ 'activity' => false, 'newsletter' => false ] ] );
member_subscription_assert( is_wp_error( $mixed_newsletter_patch ) && $mixed_newsletter_patch->get_error_data()['status'] === 400, 'newsletter changes must be submitted separately from Network changes' );
$missing_newsletter_provider = $service->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => false ] ] );
member_subscription_assert( is_wp_error( $missing_newsletter_provider ) && $missing_newsletter_provider->get_error_data()['status'] === 503, 'missing provider prevents an explicit newsletter change' );
$off = $service->apply( 7, $prefs, [ 'global_optional' => false, 'streams' => [ 'conversation' => false, 'activity' => false, 'scheduling_poll' => false, 'digest' => false, 'account' => false ] ] );
member_subscription_assert( ! is_wp_error( $off ), 'optional settings update accepts an allowlisted patch' );
member_subscription_assert( $off['messages']['email_frequency'] === 'none' && $off['email_frequency'] === 'none' && $off['scheduling_poll_organizer']['email_enabled'] === false, 'stream booleans map to existing preferences' );
$off_by_number = $service->apply( 7, $prefs, [ 'streams' => [ 'activity' => 0, 'digest' => 0.0 ] ] );
member_subscription_assert( ! is_wp_error( $off_by_number ) && $off_by_number['email_frequency'] === 'none' && $off_by_number['network_digest_frequency'] === 'never', 'a client that sends 0 for off is understood' );
$on_by_number = $service->apply( 7, $off_by_number, [ 'streams' => [ 'activity' => 1 ] ] );
member_subscription_assert( ! is_wp_error( $on_by_number ) && $on_by_number['email_frequency'] !== 'none', 'a client that sends 1 for on is understood' );
member_subscription_assert( $off['network_digest_frequency'] === 'never', 'digest toggle maps to legacy cadence' );
member_subscription_assert( $off['schema_version'] === IARF_NOTIFICATION_PREFERENCES_VERSION, 'legacy preference schema remains normalized' );
member_subscription_assert( $service->get( 7, $off )['streams']['account']['enabled'] === true, 'mandatory categories cannot be disabled by the update payload' );
$repeat_off = $service->apply( 7, $off, [ 'global_optional' => false ] );
$active_manual_opt_outs = array_filter( $memory, static function( $row ) {
    return empty( $row['revoked_at'] )
        && (int) ( $row['user_id'] ?? 0 ) === 7
        && ( $row['scope'] ?? '' ) === 'global_optional'
        && ( $row['reason'] ?? '' ) === 'manual'
        && ( $row['source'] ?? '' ) === 'manual';
} );
member_subscription_assert( ! is_wp_error( $repeat_off ) && count( $active_manual_opt_outs ) === 1, 'repeating the global opt-out is idempotent and does not create duplicate active rows' );
$strict = $service->apply( 7, $prefs, [ 'global_optional' => 'maybe', 'streams' => [ 'activity' => 2, 'unknown' => true ] ] );
member_subscription_assert( ! is_wp_error( $strict ) && $strict['email_frequency'] === $prefs['email_frequency'], 'unknown and non-boolean subscription values are ignored' );

$GLOBALS['member_subscription_meta'][7]['iarf_notification_prefs'] = iarf_notification_default_preferences();
$member_service = new IARF_Member_Service();
$endpoint_get = $member_service->get_notification_prefs( null )->get_data();
member_subscription_assert( isset( $endpoint_get['email_subscriptions']['streams']['conversation'] ), 'self endpoint includes structured email subscriptions' );
$endpoint_update_request = new class {
    public function get_json_params(): array { return [ 'email_subscriptions' => [ 'streams' => [ 'conversation' => false ] ] ]; }
};
$endpoint_update = $member_service->update_notification_prefs( $endpoint_update_request )->get_data();
member_subscription_assert( $endpoint_update['success'] === true && isset( $endpoint_update['preferences']['email_subscriptions'], $endpoint_update['email_subscriptions'] ), 'self endpoint returns the updated subscription projection' );
member_subscription_assert( $endpoint_update['preferences']['messages']['email_frequency'] === 'none', 'endpoint stream update preserves the legacy preference response' );
member_subscription_assert( ! array_key_exists( 'in_app_enabled', $endpoint_update['preferences']['messages'] ), 'API output omits the retired direct-message in-app field' );

// A change to either switch tells the relay once; repeating the same choices tells it nothing more.
function iarf_publish_socket_event( $type, $data ) { $GLOBALS['member_subscription_published'][] = [ $type, $data ]; }
$GLOBALS['member_subscription_published'] = [];
$switch_request = static fn( array $privacy ) => new class( $privacy ) {
    public function __construct( private array $privacy ) {}
    public function get_json_params(): array { return [ 'privacy' => $this->privacy ]; }
};
$member_service->update_notification_prefs( $switch_request( [ 'show_online' => false ] ) );
member_subscription_assert( $GLOBALS['member_subscription_published'] === [ [ 'presence_visibility_changed', [ 'user_id' => 7, 'shows_online' => false, 'sends_receipts' => true ] ] ], 'turning the listing off publishes the change for the relay, with the receipts switch' );
$member_service->update_notification_prefs( $switch_request( [ 'show_online' => false ] ) );
member_subscription_assert( count( $GLOBALS['member_subscription_published'] ) === 1, 'repeating the same listing choice publishes nothing' );
$member_service->update_notification_prefs( $switch_request( [ 'read_receipts' => false ] ) );
member_subscription_assert( count( $GLOBALS['member_subscription_published'] ) === 2 && $GLOBALS['member_subscription_published'][1][1] === [ 'user_id' => 7, 'shows_online' => false, 'sends_receipts' => false ], 'turning read receipts off publishes the change even when the listing stays off' );
$member_service->update_notification_prefs( $switch_request( [ 'show_online' => true, 'read_receipts' => true ] ) );
member_subscription_assert( count( $GLOBALS['member_subscription_published'] ) === 3 && $GLOBALS['member_subscription_published'][2][1]['shows_online'] === true && $GLOBALS['member_subscription_published'][2][1]['sends_receipts'] === true, 'turning both switches back on publishes both states' );

// Without the Library installed, its sharing stream is not listed at all. The stub then installs the Library for the rest of this run.
member_subscription_assert( ! class_exists( 'Free_Library', false ), 'the run starts without the Library' );
member_subscription_assert( ! array_key_exists( 'library_share', $service->get( 7 )['streams'] ), 'library sharing is not listed without the Library' );
require __DIR__ . '/stubs/free_library_stub.php';
$library_disabled = $service->apply( 7, iarf_notification_default_preferences(), [ 'streams' => [ 'library_share' => false ] ] );
member_subscription_assert( false === $library_disabled['library_sharing']['email_enabled'], 'Library stream opt-out updates its canonical preference' );
$library_projection = $service->get( 7, $library_disabled );
member_subscription_assert( false === $library_projection['streams']['library_share']['enabled'], 'Library stream projection reflects the recipient opt-out' );
// An account that changes address keeps the refusals it made on the old one; a bounce or complaint stays with its address.
$GLOBALS['member_subscription_email'] = 'moved@example.test';
$moved_memory = [];
$moved_repo = new IARF_Email_Suppression_Repository( null, $moved_memory );
$moved_service = new IARF_Email_Member_Subscription_Service( $moved_repo );
$moved_prefs = iarf_notification_default_preferences();
$moved_repo->add( 'member@example.test', 'global_optional', 'manual', 'manual', '', 7 );
$moved_repo->add( 'member@example.test', 'stream:digest', 'unsubscribe', 'unsubscribe', '', 7 );
$moved_repo->add( 'member@example.test', 'stream:calendar_subscription', 'complaint', 'provider', 'calendar-complaint-old', 7 );
$moved = $moved_service->get( 7, $moved_prefs );
member_subscription_assert( $moved['global_optional']['enabled'] === false, 'a pause made on an earlier address follows the account to its new address' );
member_subscription_assert( $moved['streams']['digest']['enabled'] === false, 'an unsubscribe made on an earlier address follows the account to its new address' );
member_subscription_assert( $moved['streams']['calendar_subscription']['protected'] === false && $moved['streams']['calendar_subscription']['reason'] !== 'complaint', 'a complaint stays with the address it happened on' );
$other_memory = [];
$other_repo = new IARF_Email_Suppression_Repository( null, $other_memory );
$other_repo->add( 'member@example.test', 'stream:scheduling_poll', 'unsubscribe', 'unsubscribe', '', 99 );
$other_prefs = $moved_prefs;
$other_prefs['scheduling_poll_organizer']['email_enabled'] = true;
member_subscription_assert( ( new IARF_Email_Member_Subscription_Service( $other_repo ) )->get( 7, $other_prefs )['streams']['scheduling_poll']['enabled'] === true, 'another account\'s record on the old address does not follow this account' );
member_subscription_assert( $moved_repo->check( 'moved@example.test', 'digest', 7 )['suppressed'] === true && $moved_repo->check( 'moved@example.test', 'digest' )['suppressed'] === false, 'a send to the new address is held for the account the refusal belongs to' );
$moved_restored = $moved_service->apply( 7, $moved_prefs, [ 'global_optional' => true, 'streams' => [ 'digest' => true ] ] );
member_subscription_assert( ! is_wp_error( $moved_restored ) && $moved_service->get( 7, $moved_restored )['streams']['digest']['enabled'] === true && $moved_service->get( 7, $moved_restored )['global_optional']['enabled'] === true, 'the account can lift the refusals that followed it to the new address' );
$GLOBALS['member_subscription_email'] = 'member@example.test';

// A Calendar unsubscribe recorded with no account is lifted by the member whose present address it was made on, and never by anyone else.
$unowned_memory = [];
$unowned_repo = new IARF_Email_Suppression_Repository( null, $unowned_memory );
$unowned_service = new IARF_Email_Member_Subscription_Service( $unowned_repo );
$unowned_repo->add( 'member@example.test', 'stream:calendar_subscription', 'unsubscribe', 'unsubscribe', '', 0 );
$unowned_repo->add( 'stranger@example.test', 'stream:calendar_subscription', 'unsubscribe', 'unsubscribe', '', 0 );
$unowned_view = $unowned_service->get( 7, $prefs )['streams']['calendar_subscription'];
member_subscription_assert( $unowned_view['protected'] === false && $unowned_view['configurable'] === true && $unowned_view['enabled'] === false, 'a Calendar unsubscribe with no account on the member\'s own address can be lifted by that member' );
member_subscription_assert( $unowned_service->lift_stream_unsubscribe( 7, 'calendar_subscription' ) === true, 'saving Calendar criteria lifts the member\'s own Calendar unsubscribe' );
member_subscription_assert( $unowned_service->get( 7, $prefs )['streams']['calendar_subscription']['enabled'] === true, 'the lifted Calendar unsubscribe no longer stops the mail' );
member_subscription_assert( $unowned_repo->check( 'stranger@example.test', 'calendar_subscription' )['suppressed'] === true, 'a lift never reaches another address' );

// A suppressed scheduling-poll summary shows its switch off; switching it on lifts the unsubscribe, switching it off does not.
$poll_prefs = $prefs;
$poll_prefs['scheduling_poll_organizer']['email_enabled'] = true;
$poll_lift_memory = [];
$poll_lift_repo = new IARF_Email_Suppression_Repository( null, $poll_lift_memory );
$poll_lift_service = new IARF_Email_Member_Subscription_Service( $poll_lift_repo );
$poll_lift_repo->add( 'member@example.test', 'stream:scheduling_poll', 'unsubscribe', 'unsubscribe', 'poll-unsubscribe', 7 );
$poll_off_view = $poll_lift_service->get( 7, $poll_prefs )['streams']['scheduling_poll'];
member_subscription_assert( $poll_off_view['enabled'] === false && $poll_off_view['reason'] === 'unsubscribe', 'a suppressed scheduling-poll summary shows its switch off, with the reason' );
member_subscription_assert( $poll_lift_service->lift_for_preferences( 7, [ 'scheduling_poll_organizer' => [ 'email_enabled' => false ] ] ) === true && $poll_lift_service->get( 7, $poll_prefs )['streams']['scheduling_poll']['enabled'] === false, 'switching the poll summary off leaves its unsubscribe in force' );
member_subscription_assert( $poll_lift_service->lift_for_preferences( 7, [ 'scheduling_poll_organizer' => [ 'email_enabled' => true ] ] ) === true, 'switching the poll summary on is accepted' );
member_subscription_assert( $poll_lift_service->get( 7, $poll_prefs )['streams']['scheduling_poll']['enabled'] === true, 'switching the poll summary on lifts its unsubscribe' );

// A one-click coursework unsubscribe shows Coursework off and stops no other stream; turning it on by either route lifts it.
$coursework_memory = [];
$coursework_repo = new IARF_Email_Suppression_Repository( null, $coursework_memory );
$coursework_service = new IARF_Email_Member_Subscription_Service( $coursework_repo );
$coursework_prefs = iarf_notification_default_preferences();
$coursework_repo->add( 'member@example.test', 'stream:coursework', 'unsubscribe', 'unsubscribe', 'coursework-unsubscribe', 7 );
$coursework_off_view = $coursework_service->get( 7, $coursework_prefs );
member_subscription_assert( $coursework_off_view['streams']['coursework']['enabled'] === false && $coursework_off_view['streams']['coursework']['reason'] === 'unsubscribe', 'a coursework unsubscribe shows its switch off, with the reason' );
member_subscription_assert( $coursework_off_view['streams']['digest']['enabled'] === true && $coursework_off_view['streams']['activity']['enabled'] === true, 'a coursework unsubscribe leaves other streams alone' );
member_subscription_assert( $coursework_service->lift_for_preferences( 7, [ 'coursework' => [ 'email_enabled' => false ] ] ) === true && $coursework_service->get( 7, $coursework_prefs )['streams']['coursework']['enabled'] === false, 'switching coursework off leaves its unsubscribe in force' );
member_subscription_assert( $coursework_service->lift_for_preferences( 7, [ 'coursework' => [ 'email_enabled' => true ] ] ) === true, 'switching coursework on is accepted' );
member_subscription_assert( $coursework_service->get( 7, $coursework_prefs )['streams']['coursework']['enabled'] === true, 'switching coursework on through preferences lifts its unsubscribe' );
$coursework_repo->add( 'member@example.test', 'stream:coursework', 'unsubscribe', 'unsubscribe', 'coursework-unsubscribe-2', 7 );
$coursework_on = $coursework_service->apply( 7, $coursework_prefs, [ 'streams' => [ 'coursework' => true ] ] );
member_subscription_assert( ! is_wp_error( $coursework_on ) && $coursework_service->get( 7, $coursework_on )['streams']['coursework']['enabled'] === true, 'switching coursework on through email subscriptions lifts its unsubscribe' );
$coursework_active = array_filter( $coursework_memory, static function ( $row ) {
    return empty( $row['revoked_at'] ) && ( $row['scope'] ?? '' ) === 'stream:coursework';
} );
member_subscription_assert( count( $coursework_active ) === 0, 'no active coursework unsubscribe remains after it is lifted' );

echo "Email member subscription test passed.\n";
