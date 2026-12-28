<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
function iarf_network_short_name(): string { return 'IARF'; }
if ( ! defined( 'NEWSLETTER_LIST_MAX' ) ) define( 'NEWSLETTER_LIST_MAX', 40 );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_email( $value ): string { return trim( strtolower( (string) $value ) ); }
function home_url( $path = '' ): string { return 'https://example.test' . (string) $path; }

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ): bool {
    $GLOBALS['fake_hooks'][ $tag ][ (int) $priority ][] = [ $callback, (int) $accepted_args ];
    return true;
}
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ): bool {
    return add_action( $tag, $callback, $priority, $accepted_args );
}
function remove_action( $tag, $callback, $priority = 10 ): bool {
    return remove_filter( $tag, $callback, $priority );
}
function remove_filter( $tag, $callback, $priority = 10 ): bool {
    if ( empty( $GLOBALS['fake_hooks'][ $tag ][ (int) $priority ] ) ) return false;
    foreach ( $GLOBALS['fake_hooks'][ $tag ][ (int) $priority ] as $index => $entry ) {
        if ( $entry[0] === $callback ) {
            unset( $GLOBALS['fake_hooks'][ $tag ][ (int) $priority ][ $index ] );
            if ( empty( $GLOBALS['fake_hooks'][ $tag ][ (int) $priority ] ) ) unset( $GLOBALS['fake_hooks'][ $tag ][ (int) $priority ] );
            if ( empty( $GLOBALS['fake_hooks'][ $tag ] ) ) unset( $GLOBALS['fake_hooks'][ $tag ] );
            return true;
        }
    }
    return false;
}
function do_action( $tag, ...$args ): void {
    $priorities = $GLOBALS['fake_hooks'][ $tag ] ?? [];
    ksort( $priorities );
    foreach ( $priorities as $entries ) {
        foreach ( $entries as [ $callback, $accepted_args ] ) {
            call_user_func_array( $callback, array_slice( $args, 0, $accepted_args ) );
        }
    }
}
function apply_filters( $tag, ...$args ) {
    $value = $args[0] ?? null;
    $extra = array_slice( $args, 1 );
    $priorities = $GLOBALS['fake_hooks'][ $tag ] ?? [];
    ksort( $priorities );
    foreach ( $priorities as $entries ) {
        foreach ( $entries as [ $callback, $accepted_args ] ) {
            $callback_args = array_merge( [ $value ], array_slice( $extra, 0, max( 0, $accepted_args - 1 ) ) );
            $value = call_user_func_array( $callback, $callback_args );
        }
    }
    return $value;
}
function fake_hook_count( string $tag ): int {
    $count = 0;
    foreach ( $GLOBALS['fake_hooks'][ $tag ] ?? [] as $entries ) $count += count( $entries );
    return $count;
}

function get_option( $key, $default = false ) { return $GLOBALS['fake_options'][ (string) $key ] ?? $default; }
function get_userdata( $user_id ) { return $GLOBALS['fake_users'][ (int) $user_id ] ?? null; }
function get_user_meta( $user_id, $key, $single = true ) { return $GLOBALS['fake_user_meta'][ (int) $user_id ][ (string) $key ] ?? ''; }
function delete_user_meta( $user_id, $key ): bool {
    unset( $GLOBALS['fake_user_meta'][ (int) $user_id ][ (string) $key ] );
    return true;
}
function update_user_meta( $user_id, $key, $value ): bool {
    $GLOBALS['fake_user_meta'][ (int) $user_id ][ (string) $key ] = $value;
    $GLOBALS['fake_meta_writes'][] = [ (int) $user_id, (string) $key, $value ];
    return true;
}
final class BP_Signup {
    public static array $last = [];
    public static int $calls = 0;
    public static function add( array $args ) {
        self::$calls++;
        self::$last = $args;
        return self::$calls;
    }
}

function bp_core_activate_signup( $activation_key ) {
    if ( 'error' === $GLOBALS['fake_activation_mode'] ) return new WP_Error( 'activation_failed', 'Activation failed.' );
    if ( 'throw' === $GLOBALS['fake_activation_mode'] ) throw new RuntimeException( 'simulated activation exception' );

    $id = (int) $GLOBALS['fake_next_user_id']++;
    $signup = BP_Signup::$last;
    $GLOBALS['fake_users'][ $id ] = (object) [
        'ID' => $id,
        'user_email' => (string) ( $signup['user_email'] ?? '' ),
        'user_login' => (string) ( $signup['user_login'] ?? '' ),
        'display_name' => (string) ( $signup['meta']['field_1'] ?? '' ),
    ];
    do_action( 'user_register', $id );

    foreach ( (array) ( $signup['meta'] ?? [] ) as $meta_key => $meta_value ) {
        update_user_meta( $id, (string) $meta_key, $meta_value );
    }

    foreach ( (array) $GLOBALS['fake_activation_unrelated_emails'] as $unrelated_email ) {
        $subscription = NewsletterSubscription::instance()->get_default_subscription();
        $subscription->data->email = (string) $unrelated_email;
        $subscription->data->name = 'Unrelated';
        $subscription->data->wp_user_id = 0;
        $subscription->data->referrer = 'unrelated_test';
        NewsletterSubscription::instance()->subscribe2( $subscription );
    }
    return $id;
}

final class TNP_Subscription_Data {
    public string $email = '';
    public string $name = '';
    public int $wp_user_id = 0;
    public string $referrer = '';
    public array $lists = [];
    public string $language = 'en';
    public function merge_in( object $target ): void {
        foreach ( [ 'email', 'name', 'wp_user_id', 'referrer', 'language' ] as $field ) {
            $target->$field = $this->$field;
        }
        foreach ( $this->lists as $list_id => $enabled ) {
            if ( $enabled ) $target->{'list_' . (int) $list_id} = 1;
        }
    }
}

final class TNP_Subscription {
    public TNP_Subscription_Data $data;
    public string $optin = '';
    public bool $send_emails = true;
    public function __construct() { $this->data = new TNP_Subscription_Data(); }
}

#[AllowDynamicProperties]
final class TNP_User {
    public const STATUS_COMPLAINED = 'P';
    public int $id = 0;
    public string $email = '';
    public string $name = '';
    public int $wp_user_id = 0;
    public string $status = '';
    public string $referrer = '';
}

final class Newsletter {
    public static function instance() {
        if ( ! $GLOBALS['provider']['available'] ) return null;
        if ( 'throw' === $GLOBALS['provider']['instance_mode'] ) throw new RuntimeException( 'provider instance failure' );
        return new self();
    }
    public function get_user( $email ) {
        if ( 'throw' === $GLOBALS['provider']['lookup_mode'] ) throw new RuntimeException( 'provider lookup failure' );
        if ( 'wp_error' === $GLOBALS['provider']['lookup_mode'] ) return new WP_Error( 'lookup_failed', 'lookup failed' );
        return $GLOBALS['provider']['rows'][ strtolower( trim( (string) $email ) ) ] ?? null;
    }
    public function get_user_by_wp_user_id( $user_id ) {
        if ( 'throw' === $GLOBALS['provider']['lookup_mode'] ) throw new RuntimeException( 'provider lookup failure' );
        if ( 'wp_error' === $GLOBALS['provider']['lookup_mode'] ) return new WP_Error( 'lookup_failed', 'lookup failed' );
        foreach ( $GLOBALS['provider']['rows'] as $row ) {
            if ( (int) ( $row->wp_user_id ?? 0 ) === (int) $user_id ) return $row;
        }
        return null;
    }
    public function save_user( $subscriber ) {
        $mode = $GLOBALS['provider']['save_mode'];
        if ( 'throw' === $mode ) throw new RuntimeException( 'provider save failure' );
        if ( 'wp_error' === $mode ) return new WP_Error( 'save_failed', 'save failed' );
        if ( 'false' === $mode ) return false;
        if ( 'race_email' === $mode ) {
            $GLOBALS['provider']['save_mode'] = 'none';
            fake_provider_insert_row( $GLOBALS['provider']['race_email'], 'C', 0, [ 'name' => 'Concurrent row' ] );
            return false;
        }

        if ( is_array( $subscriber ) && array_key_exists( 'id', $subscriber ) ) {
            foreach ( $GLOBALS['provider']['rows'] as $row ) {
                if ( (int) $row->id === (int) $subscriber['id'] ) {
                    $GLOBALS['provider']['writes'][] = $subscriber;
                    // Like Newsletter: an update by ID writes only the given columns.
                    if ( array_key_exists( 'status', $subscriber ) ) $row->status = (string) $subscriber['status'];
                    if ( array_key_exists( 'wp_user_id', $subscriber ) ) $row->wp_user_id = (int) $subscriber['wp_user_id'];
                    if ( array_key_exists( 'email', $subscriber ) ) {
                        $new_email = strtolower( trim( (string) $subscriber['email'] ) );
                        if ( isset( $GLOBALS['provider']['rows'][ $new_email ] ) && $GLOBALS['provider']['rows'][ $new_email ] !== $row ) return new WP_Error( 'email_exists', 'email already in use' );
                        unset( $GLOBALS['provider']['rows'][ $row->email ] );
                        $row->email = $new_email;
                        $GLOBALS['provider']['rows'][ $new_email ] = $row;
                    }
                    return $row;
                }
            }
            return false;
        }

        if ( is_array( $subscriber ) ) {
            $email = strtolower( trim( (string) ( $subscriber['email'] ?? '' ) ) );
            if ( isset( $GLOBALS['provider']['rows'][ $email ] ) ) return false;
            $row = new TNP_User();
            $row->id = (int) $GLOBALS['provider']['next_row_id']++;
            $row->email = $email;
            $row->status = (string) ( $subscriber['status'] ?? '' );
            $row->wp_user_id = (int) ( $subscriber['wp_user_id'] ?? 0 );
            $GLOBALS['provider']['rows'][ $email ] = $row;
            $GLOBALS['provider']['writes'][] = $subscriber;
            return $row;
        }

        if ( ! is_object( $subscriber ) || empty( $subscriber->email ) ) return false;
        $email = strtolower( trim( (string) $subscriber->email ) );
        if ( isset( $GLOBALS['provider']['rows'][ $email ] ) ) return false;
        $subscriber->id = (int) $GLOBALS['provider']['next_row_id']++;
        $GLOBALS['provider']['rows'][ $email ] = $subscriber;
        $GLOBALS['provider']['writes'][] = $subscriber;
        return $subscriber;
    }
}

final class NewsletterSubscription {
    public static function instance() {
        if ( ! $GLOBALS['provider']['subscription_service_available'] ) return null;
        return new self();
    }
    public function get_default_subscription(): TNP_Subscription {
        $GLOBALS['provider']['default_subscription_calls']++;
        $subscription = new TNP_Subscription();
        $subscription->data->lists = $GLOBALS['provider']['default_lists'];
        $subscription->data->language = 'en';
        return $subscription;
    }
    public function subscribe2( TNP_Subscription $subscription ) {
        $GLOBALS['provider']['subscribe_calls'][] = $subscription->data->email;
        $newsletter = Newsletter::instance();
        if ( ! $newsletter ) return new WP_Error( 'provider_unavailable', 'provider unavailable' );
        $existing = $newsletter->get_user( $subscription->data->email );
        $filtered = apply_filters( 'newsletter_subscription', $subscription, $existing );
        if ( null === $filtered || false === $filtered || is_wp_error( $filtered ) ) {
            return new WP_Error( 'subscription_vetoed', 'subscription blocked' );
        }

        $row = new TNP_User();
        $subscription->data->merge_in( $row );
        $row->status = 'C';
        $row->wp_user_id = (int) $subscription->data->wp_user_id;
        $saved = $newsletter->save_user( $row );
        if ( ! $saved || is_wp_error( $saved ) ) return new WP_Error( 'subscription_failed', 'subscription failed' );
        $GLOBALS['provider']['events'][] = [ 'kind' => 'confirmed_hook', 'email' => $row->email ];
        $GLOBALS['provider']['events'][] = [ 'kind' => 'admin_notification', 'email' => $row->email ];
        $GLOBALS['provider']['events'][] = [ 'kind' => 'provider_email', 'email' => $row->email ];
        return $saved;
    }
}

function fake_provider_insert_row( string $email, string $status, int $wp_user_id = 0, array $extra = [] ): object {
    $row = new TNP_User();
    $row->id = (int) ( $extra['id'] ?? $GLOBALS['provider']['next_row_id']++ );
    $row->email = strtolower( trim( $email ) );
    $row->status = $status;
    $row->wp_user_id = $wp_user_id;
    foreach ( $extra as $key => $value ) $row->$key = $value;
    $GLOBALS['provider']['rows'][ $row->email ] = $row;
    return $row;
}

function fake_newsletter_wpusers_register( $user_id ): void {
    if ( ! isset( $_REQUEST['newsletter'] ) ) return;
    $user = get_userdata( $user_id );
    if ( ! $user ) return;

    $consent = get_user_meta( $user_id, 'iarf_newsletter_registration_consent', true );
    $GLOBALS['provider']['preference_seen'][] = $consent['subscribed'] ?? null;

    $profile = [ 'email' => $user->user_email, 'wp_user_id' => (int) $user_id ];
    // The installed add-on ignores this veto result; it still calls subscribe2.
    apply_filters( 'newsletter_wpusers_register', $profile, $user_id );

    $subscription = NewsletterSubscription::instance()->get_default_subscription();
    $subscription->data->email = (string) $user->user_email;
    $subscription->data->name = (string) ( $user->display_name ?? '' );
    $subscription->data->wp_user_id = (int) $user_id;
    $subscription->data->referrer = 'newsletter_wpusers';
    NewsletterSubscription::instance()->subscribe2( $subscription );
}

function registration_newsletter_assert( bool $condition, string $message ): void {
    $GLOBALS['fake_assertions']++;
    if ( ! $condition ) {
        fwrite( STDERR, "Registration newsletter test failed: {$message}\n" );
        exit( 1 );
    }
}

function fake_reset(): void {
    $GLOBALS['fake_users'] = [];
    $GLOBALS['fake_user_meta'] = [];
    $GLOBALS['fake_meta_writes'] = [];
    $GLOBALS['fake_next_user_id'] = 1000;
    $GLOBALS['fake_activation_mode'] = 'success';
    $GLOBALS['fake_activation_unrelated_emails'] = [];
    $_REQUEST = [];
    BP_Signup::$last = [];
    BP_Signup::$calls = 0;
    $GLOBALS['fake_options'] = [ 'newsletter_wpusers' => [ 'lists' => [ 4, 6, 41, 0, 'invalid' ] ] ];
    $GLOBALS['provider'] = [
        'available' => true,
        'instance_mode' => 'ok',
        'subscription_service_available' => true,
        'lookup_mode' => 'ok',
        'save_mode' => 'none',
        'race_email' => 'concurrent@example.test',
        'rows' => [],
        'next_row_id' => 100,
        'default_lists' => [ 5 => 1 ],
        'default_subscription_calls' => 0,
        'subscribe_calls' => [],
        'writes' => [],
        'events' => [],
        'preference_seen' => [],
    ];
}

function fake_add_user( int $user_id, string $email, string $login = '' ): void {
    $GLOBALS['fake_users'][ $user_id ] = (object) [
        'ID' => $user_id,
        'user_email' => $email,
        'user_login' => $login,
        'display_name' => $login,
    ];
}

function fake_activate_member( string $email, string $username, bool $subscribed = false ) {
    BP_Signup::add( [
        'user_email' => $email,
        'user_login' => $username,
        'meta' => [ 'field_1' => 'Member Name' ],
    ] );

    $result = IARF_Registration_Newsletter_Service::activate_signup( 'fixture-activation-key', [
        'subscribed' => $subscribed,
        'email' => $email,
        'name' => 'Member Name',
        'source' => 'registration',
    ] );
    if ( is_wp_error( $result ) || ! is_int( $result ) || $result <= 0 ) return $result;

    return [ 'success' => true, 'user_id' => $result ];
}

function fake_member_subscription_service( $repository = null ): IARF_Email_Member_Subscription_Service {
    if ( null === $repository ) {
        $memory = [];
        $repository = new IARF_Email_Suppression_Repository( null, $memory );
    }
    return new IARF_Email_Member_Subscription_Service( $repository );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-schema.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-suppression-repository.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-registration-newsletter-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-member-subscription-service.php';

$GLOBALS['fake_hooks'] = [];
$GLOBALS['fake_assertions'] = 0;
fake_reset();
add_action( 'user_register', 'fake_newsletter_wpusers_register', 10, 1 );
add_filter( 'newsletter_wpusers_register', static function( $profile ) { return false; }, 10, 1 );

// Omitted means false and consent is present before Newsletter WPUsers priority 10.
fake_reset();
$omitted_result = fake_activate_member( 'omitted@example.test', 'omitted-member' );
$omitted_id = 1000;
registration_newsletter_assert( is_array( $omitted_result ) && true === $omitted_result['success'], 'omitted preference preserves successful registration' );
registration_newsletter_assert( false === get_user_meta( $omitted_id, 'iarf_newsletter_subscribed', true ), 'omitted preference defaults to false in user meta' );
registration_newsletter_assert( false === get_user_meta( $omitted_id, 'iarf_newsletter_registration_consent', true )['subscribed'], 'omitted preference has a versioned false consent record' );
registration_newsletter_assert( 'declined' === get_user_meta( $omitted_id, 'iarf_newsletter_registration_sync_status', true ), 'omitted preference records provider suppression status' );
registration_newsletter_assert( [ 'email', 'status', 'wp_user_id' ] === array_keys( $GLOBALS['provider']['writes'][0] ), 'opt-out raw save contains only email, status, and WordPress user ID' );
registration_newsletter_assert( 'U' === $GLOBALS['provider']['rows']['omitted@example.test']->status, 'opt-out creates an unsubscribed provider row' );
registration_newsletter_assert( ! $GLOBALS['provider']['subscribe_calls'], 'direct opt-out creation does not call subscribe2' );

// Both false and true $_REQUEST values trigger the add-on's isset hazard, but the activation filter blocks it.
foreach ( [ false, true ] as $request_newsletter ) {
    fake_reset();
    $_REQUEST['newsletter'] = $request_newsletter;
    $email = 'hazard-' . ( $request_newsletter ? 'true' : 'false' ) . '@example.test';
    $result = fake_activate_member( $email, 'hazard-member', true );
    $id = 1000;
    registration_newsletter_assert( is_array( $result ) && true === $result['success'], 'strict true preference creates the account' );
    registration_newsletter_assert( $_REQUEST['newsletter'] === $request_newsletter, 'activation leaves the existing request flag unchanged' );
    registration_newsletter_assert( [ true ] === $GLOBALS['provider']['preference_seen'], 'consent is persisted before provider user_register priority 10' );
    registration_newsletter_assert( [ $email ] === $GLOBALS['provider']['subscribe_calls'], 'the isset false hazard reaches subscribe2 exactly once during activation' );
    registration_newsletter_assert( 'C' === $GLOBALS['provider']['rows'][ $email ]->status, 'explicit positive registration creates one confirmed provider row' );
    registration_newsletter_assert( 1000 === (int) $GLOBALS['provider']['rows'][ $email ]->wp_user_id, 'confirmed provider row uses the activated WordPress user ID' );
    registration_newsletter_assert( 'Member Name' === $GLOBALS['provider']['rows'][ $email ]->name, 'confirmed provider row carries the submitted name' );
    registration_newsletter_assert( 1 === $GLOBALS['provider']['rows'][ $email ]->list_5 && 1 === $GLOBALS['provider']['rows'][ $email ]->list_4 && 1 === $GLOBALS['provider']['rows'][ $email ]->list_6, 'confirmed direct save merges provider defaults and selected WPUsers lists' );
    registration_newsletter_assert( ! isset( $GLOBALS['provider']['rows'][ $email ]->list_41 ), 'unsupported configured list IDs are not copied' );
    registration_newsletter_assert( 'subscribed' === get_user_meta( $id, 'iarf_newsletter_registration_sync_status', true ), 'positive sync status is durable' );
    registration_newsletter_assert( [] === array_values( array_filter( $GLOBALS['provider']['events'], static function( $event ) use ( $email ) { return $event['email'] === $email; } ) ), 'direct confirmed creation fires no confirmed, admin-notification, or provider-email hooks' );
    registration_newsletter_assert( ! property_exists( $GLOBALS['provider']['rows'][ $email ], 'data' ), 'provider TNP_User fake has the installed plain-field shape' );
}

// A false request flag also triggers the add-on. Priority-1 consent and U suppression precede it.
fake_reset();
$_REQUEST['newsletter'] = false;
$opt_out_result = fake_activate_member( 'choice-false@example.test', 'choice-false', false );
registration_newsletter_assert( is_array( $opt_out_result ), 'false preference does not fail account creation' );
registration_newsletter_assert( [ false ] === $GLOBALS['provider']['preference_seen'], 'false consent is present before the add-on callback' );
registration_newsletter_assert( 'U' === $GLOBALS['provider']['rows']['choice-false@example.test']->status, 'later add-on attempt cannot upgrade the opt-out row' );
NewsletterSubscription::instance()->get_default_subscription();
$later_import_row = $GLOBALS['provider']['rows']['choice-false@example.test'];
$later_import_row->wp_user_id = 1000;
registration_newsletter_assert( 'U' === $later_import_row->status, 'modeled later WPUsers import links an existing row without upgrading U' );

// Unrelated subscriber emails still pass through during activation.
fake_reset();
$GLOBALS['fake_activation_unrelated_emails'] = [ 'unrelated@example.test' ];
$unrelated_result = fake_activate_member( 'related@example.test', 'related-member', false );
registration_newsletter_assert( is_array( $unrelated_result ), 'registration remains successful with an unrelated provider subscription attempt' );
registration_newsletter_assert( 'C' === $GLOBALS['provider']['rows']['unrelated@example.test']->status, 'target-only activation filter leaves unrelated subscription unchanged' );

// Existing provider states and identities are never rewritten by registration.
foreach ( [ 'C', 'S', 'U', 'B', 'P' ] as $status ) {
    foreach ( [ false, true ] as $choice ) {
        fake_reset();
        $email = 'existing-' . $status . '-' . ( $choice ? 'yes' : 'no' ) . '@example.test';
        $old = fake_provider_insert_row( $email, $status, 0, [ 'name' => 'Existing name' ] );
        $old_id = $old->id;
        $old_name = $old->name;
        $result = fake_activate_member( $email, 'existing-' . $status . '-' . ( $choice ? 'yes' : 'no' ), $choice );
        registration_newsletter_assert( is_array( $result ), 'pre-existing ' . $status . ' row does not fail registration' );
        registration_newsletter_assert( $old->status === $status && $old->id === $old_id && $old->wp_user_id === 0 && $old->name === $old_name, 'pre-existing ' . $status . ' row identity and fields are preserved' );
        registration_newsletter_assert( [] === $GLOBALS['provider']['writes'], 'registration does not rewrite a pre-existing ' . $status . ' row' );
    }
}

// A recorded no-integration policy still blocks target auto-add without touching Newsletter state.
fake_reset();
$unrelated_email = 'unrelated-no-integration@example.test';
$unrelated_before = clone fake_provider_insert_row( $unrelated_email, 'C', 42, [ 'name' => 'Keep unrelated record', 'list_5' => 1 ] );
$GLOBALS['provider']['available'] = false;
$GLOBALS['fake_activation_unrelated_emails'] = [ $unrelated_email ];
$_REQUEST['newsletter'] = true;
BP_Signup::add( [ 'user_login' => 'no-integration-member', 'user_email' => 'no-integration@example.test', 'meta' => [ 'field_1' => 'Member Name' ] ] );
$no_integration_result = IARF_Registration_Newsletter_Service::activate_signup( 'fixture-activation-key', [
    'subscribed' => true,
    'email' => 'no-integration@example.test',
    'name' => 'Member Name',
], false );
$newsletter_meta_writes = array_values( array_filter( $GLOBALS['fake_meta_writes'], static function( $write ) {
    return str_starts_with( $write[1], 'iarf_newsletter_' );
} ) );
registration_newsletter_assert( 1000 === $no_integration_result, 'no-integration activation returns the unchanged Native user ID' );
registration_newsletter_assert( [] === $newsletter_meta_writes, 'no-integration activation writes no newsletter consent or sync metadata' );
registration_newsletter_assert( [] === $GLOBALS['provider']['writes'] && count( $GLOBALS['provider']['rows'] ) === 1, 'no-integration activation creates no provider rows when unconfigured' );
registration_newsletter_assert( get_object_vars( $unrelated_before ) === get_object_vars( $GLOBALS['provider']['rows'][ $unrelated_email ] ), 'unrelated provider record remains byte-for-byte equivalent in fields' );
registration_newsletter_assert( ! isset( $GLOBALS['provider']['rows']['no-integration@example.test'] ), 'target add-on auto-subscription remains suppressed' );

// A row already linked to the new account ID under an older address is not stolen.
fake_reset();
fake_provider_insert_row( 'old-address@example.test', 'S', 1000, [ 'name' => 'Old address' ] );
$conflicting_registration = fake_activate_member( 'new-address@example.test', 'changed-address', false );
registration_newsletter_assert( is_array( $conflicting_registration ), 'foreign linked provider row does not block the account itself' );
registration_newsletter_assert( ! isset( $GLOBALS['provider']['rows']['new-address@example.test'] ), 'registration does not create a second row for a WordPress ID linked elsewhere' );
registration_newsletter_assert( 'old-address@example.test' === $GLOBALS['provider']['rows']['old-address@example.test']->email && 1000 === $GLOBALS['provider']['rows']['old-address@example.test']->wp_user_id, 'linked old address remains untouched' );
registration_newsletter_assert( 'preserved' === get_user_meta( 1000, 'iarf_newsletter_registration_sync_status', true ), 'identity conflict is recorded as preserved without provider mutation' );

// Provider absence and provider errors do not fail or grant the account incorrectly.
fake_reset();
$GLOBALS['provider']['available'] = false;
$unavailable_result = fake_activate_member( 'unavailable@example.test', 'unavailable-member', true );
registration_newsletter_assert( is_array( $unavailable_result ), 'missing optional provider does not fail account creation' );
registration_newsletter_assert( true === get_user_meta( 1000, 'iarf_newsletter_subscribed', true ) && 'unavailable' === get_user_meta( 1000, 'iarf_newsletter_registration_sync_status', true ), 'provider absence preserves consent but records unavailable sync' );

fake_reset();
$GLOBALS['provider']['save_mode'] = 'wp_error';
$provider_error_result = fake_activate_member( 'provider-error@example.test', 'provider-error', true );
registration_newsletter_assert( is_array( $provider_error_result ), 'provider WP_Error does not fail account creation' );
registration_newsletter_assert( true === get_user_meta( 1000, 'iarf_newsletter_subscribed', true ) && 'failed' === get_user_meta( 1000, 'iarf_newsletter_registration_sync_status', true ), 'provider WP_Error does not create an incorrect subscription' );

fake_reset();
$GLOBALS['provider']['save_mode'] = 'throw';
$provider_throw_result = fake_activate_member( 'provider-throw@example.test', 'provider-throw', false );
registration_newsletter_assert( is_array( $provider_throw_result ), 'provider exception during opt-out sync does not fail account creation' );
registration_newsletter_assert( false === get_user_meta( 1000, 'iarf_newsletter_subscribed', true ) && 'failed' === get_user_meta( 1000, 'iarf_newsletter_registration_sync_status', true ), 'provider exception leaves account opted out and records failure' );

// Insert races preserve provider state and never relink another subscriber.
fake_reset();
$GLOBALS['provider']['save_mode'] = 'race_email';
$GLOBALS['provider']['race_email'] = 'race-registration@example.test';
$race_registration = fake_activate_member( 'race-registration@example.test', 'race-registration', true );
registration_newsletter_assert( is_array( $race_registration ), 'registration survives provider duplicate-insert race' );
registration_newsletter_assert( 'C' === $GLOBALS['provider']['rows']['race-registration@example.test']->status && 0 === $GLOBALS['provider']['rows']['race-registration@example.test']->wp_user_id, 'duplicate-insert race preserves the concurrent standalone row' );
registration_newsletter_assert( 'preserved' === get_user_meta( 1000, 'iarf_newsletter_registration_sync_status', true ), 'registration race is reflected as preserved' );

// BuddyPress failure and exception clean up only the wrapper's temporary hooks.
fake_reset();
$GLOBALS['fake_activation_mode'] = 'error';
$activation_error = fake_activate_member( 'bp-error@example.test', 'bp-error', true );
registration_newsletter_assert( is_wp_error( $activation_error ) && 'activation_failed' === $activation_error->get_error_code(), 'BuddyPress activation failure keeps the existing error result' );
registration_newsletter_assert( 0 === fake_hook_count( 'newsletter_subscription' ) && 1 === fake_hook_count( 'user_register' ), 'activation error removes only the helper hooks' );
registration_newsletter_assert( [] === $GLOBALS['provider']['subscribe_calls'] && [] === $GLOBALS['provider']['writes'], 'failed activation never creates the positive subscription' );

fake_reset();
$GLOBALS['fake_activation_mode'] = 'throw';
try {
    fake_activate_member( 'bp-throw@example.test', 'bp-throw', true );
    registration_newsletter_assert( false, 'BuddyPress exception should propagate' );
} catch ( RuntimeException $error ) {
    registration_newsletter_assert( 'simulated activation exception' === $error->getMessage(), 'BuddyPress exception propagates unchanged' );
}
registration_newsletter_assert( 0 === fake_hook_count( 'newsletter_subscription' ) && 1 === fake_hook_count( 'user_register' ), 'activation exception removes only the helper hooks' );
registration_newsletter_assert( [] === $GLOBALS['provider']['subscribe_calls'] && [] === $GLOBALS['provider']['writes'], 'activation exception performs no positive provider save' );
$after_throw = NewsletterSubscription::instance()->get_default_subscription();
$after_throw->data->email = 'bp-throw@example.test';
$after_throw->data->wp_user_id = 1234;
registration_newsletter_assert( ! is_wp_error( NewsletterSubscription::instance()->subscribe2( $after_throw ) ), 'no stale filter context blocks a later independent subscription' );

// Read-only provider projection maps provider states, conflicts, and availability.
fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$prefs = iarf_notification_default_preferences();
foreach ( [
    'C' => [ true, true, true, false, 'confirmed' ],
    'S' => [ true, false, true, false, 'confirmation_pending' ],
    'U' => [ false, false, true, false, 'unsubscribed' ],
    'B' => [ false, false, false, true, 'bounced' ],
    'P' => [ false, false, false, true, 'complained' ],
] as $status => [ $enabled, $effective, $configurable, $protected, $reason ] ) {
    fake_reset();
    fake_add_user( 7, 'member-settings@example.test' );
    fake_provider_insert_row( 'member-settings@example.test', $status, 7 );
    $before_meta_writes = count( $GLOBALS['fake_meta_writes'] );
    $projection = fake_member_subscription_service()->get( 7, $prefs )['streams']['newsletter'];
    registration_newsletter_assert( $projection['enabled'] === $enabled && $projection['effective_enabled'] === $effective, 'read projection maps provider status ' . $status );
    registration_newsletter_assert( $projection['configurable'] === $configurable && $projection['protected'] === $protected && $projection['reason'] === $reason, 'read projection exposes provider protection for ' . $status );
    registration_newsletter_assert( $projection['provider_status'] === $status && $projection['source'] === 'provider', 'read projection includes provider status ' . $status );
    registration_newsletter_assert( $before_meta_writes === count( $GLOBALS['fake_meta_writes'] ) && [] === $GLOBALS['provider']['writes'], 'provider projection for ' . $status . ' has no metadata or provider writes' );
}

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$not_subscribed = fake_member_subscription_service()->get( 7, $prefs )['streams']['newsletter'];
registration_newsletter_assert( false === $not_subscribed['enabled'] && false === $not_subscribed['effective_enabled'] && 'not_subscribed' === $not_subscribed['reason'], 'absent provider row projects as not subscribed' );

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$GLOBALS['provider']['available'] = false;
$provider_unavailable = fake_member_subscription_service()->get( 7, $prefs )['streams']['newsletter'];
registration_newsletter_assert( false === $provider_unavailable['configurable'] && 'unavailable' === $provider_unavailable['source'] && 'provider_unavailable' === $provider_unavailable['reason'], 'provider absence is read-only and unavailable' );

$identity_conflict_cases = [
    'foreign-linked-email' => static function() {
        fake_add_user( 999, 'someone-else@example.test' );
        fake_provider_insert_row( 'member-settings@example.test', 'C', 999 );
    },
    'current-address-linked-elsewhere' => static function() {
        fake_add_user( 999, 'someone-else@example.test' );
        fake_provider_insert_row( 'member-settings@example.test', 'C', 999 );
        fake_provider_insert_row( 'old-member@example.test', 'S', 7 );
    },
    'unknown-status' => static function() { fake_provider_insert_row( 'member-settings@example.test', 'X', 7 ); },
    'missing-email' => static function() {
        $row = fake_provider_insert_row( 'member-settings@example.test', 'C', 7 );
        $row->email = '';
    },
    'missing-row-id' => static function() {
        $row = fake_provider_insert_row( 'member-settings@example.test', 'C', 7 );
        $row->id = 0;
    },
];
foreach ( $identity_conflict_cases as $case => $prepare ) {
    fake_reset();
    fake_add_user( 7, 'member-settings@example.test' );
    $prepare();
    $before_meta_writes = count( $GLOBALS['fake_meta_writes'] );
    $projection = fake_member_subscription_service()->get( 7, $prefs )['streams']['newsletter'];
    registration_newsletter_assert( 'identity_conflict' === $projection['reason'] && false === $projection['configurable'], 'unsafe ' . $case . ' projects as identity conflict' );
    registration_newsletter_assert( $before_meta_writes === count( $GLOBALS['fake_meta_writes'] ) && [] === $GLOBALS['provider']['writes'], 'unsafe ' . $case . ' remains read-only' );
}

// A row linked to an account that no longer exists is unlinked, not someone else's.
fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$stale = fake_provider_insert_row( 'member-settings@example.test', 'U', 555, [ 'name' => 'Kept name' ] );
$before_meta_writes = count( $GLOBALS['fake_meta_writes'] );
$stale_projection = IARF_Registration_Newsletter_Service::get_member_subscription( 7 );
registration_newsletter_assert( true === $stale_projection['configurable'] && 'unsubscribed' === $stale_projection['reason'], 'a row linked to a deleted account projects as the member\'s own row' );
registration_newsletter_assert( [] === $GLOBALS['provider']['writes'] && $before_meta_writes === count( $GLOBALS['fake_meta_writes'] ), 'reading a stale link stays read-only' );
$stale_save = IARF_Registration_Newsletter_Service::update_member_subscription( 7, true );
registration_newsletter_assert( true === $stale_save, 'a member can subscribe through a row linked to a deleted account' );
registration_newsletter_assert( [ [ 'id' => $stale->id, 'status' => 'C', 'wp_user_id' => 7 ] ] === $GLOBALS['provider']['writes'], 'the save sets status and relinks the row to the member in one update' );
registration_newsletter_assert( 7 === $stale->wp_user_id && 'C' === $stale->status && 'Kept name' === $stale->name, 'the relinked row keeps its other fields' );

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$stale = fake_provider_insert_row( 'member-settings@example.test', 'C', 555 );
$stale_noop = IARF_Registration_Newsletter_Service::update_member_subscription( 7, true );
registration_newsletter_assert( true === $stale_noop && [ [ 'id' => $stale->id, 'wp_user_id' => 7 ] ] === $GLOBALS['provider']['writes'] && 7 === $stale->wp_user_id, 'a choice that keeps the status still relinks a stale row' );
registration_newsletter_assert( true === get_user_meta( 7, 'iarf_newsletter_subscribed', true ), 'the relinking no-op records the member\'s choice' );

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
fake_add_user( 999, 'someone-else@example.test' );
fake_provider_insert_row( 'member-settings@example.test', 'C', 999 );
$foreign_save = IARF_Registration_Newsletter_Service::update_member_subscription( 7, false );
registration_newsletter_assert( is_wp_error( $foreign_save ) && 409 === ( $foreign_save->get_error_data()['status'] ?? null ) && [] === $GLOBALS['provider']['writes'], 'a row linked to another existing account stays a conflict and is not written' );

// A row linked to the member that still holds their old address is theirs: it shows its status, and the member can switch it off.
fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$own_old = fake_provider_insert_row( 'old-member@example.test', 'C', 7 );
$own_projection = IARF_Registration_Newsletter_Service::get_member_subscription( 7 );
registration_newsletter_assert( 'confirmed' === $own_projection['reason'] && true === $own_projection['configurable'] && true === $own_projection['enabled'], 'a row linked to the member with their old address projects as their own row' );
registration_newsletter_assert( [] === $GLOBALS['provider']['writes'], 'reading a row with an old address stays read-only' );
$own_off = IARF_Registration_Newsletter_Service::update_member_subscription( 7, false );
registration_newsletter_assert( true === $own_off && [ [ 'id' => $own_old->id, 'status' => 'U' ] ] === $GLOBALS['provider']['writes'], 'the member can switch off a row with their old address, and the write only sets its status' );

// Another subscriber already on the current address is left alone; the member manages the row linked to them.
fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$current_address_row = fake_provider_insert_row( 'member-settings@example.test', 'C', 0 );
$own_row = fake_provider_insert_row( 'old-member@example.test', 'S', 7 );
$both_projection = IARF_Registration_Newsletter_Service::get_member_subscription( 7 );
registration_newsletter_assert( 'confirmation_pending' === $both_projection['reason'] && true === $both_projection['configurable'], 'with another subscriber on the current address, the row linked to the member is the one shown' );
$both_off = IARF_Registration_Newsletter_Service::update_member_subscription( 7, false );
registration_newsletter_assert( true === $both_off && [ [ 'id' => $own_row->id, 'status' => 'U' ] ] === $GLOBALS['provider']['writes'] && 'C' === $current_address_row->status, 'the member\'s choice changes only the row linked to them' );

// The subscriber linked to the member moves to their confirmed address; a bounce stays with the address it happened on.
fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$moving = fake_provider_insert_row( 'old-member@example.test', 'U', 7 );
registration_newsletter_assert( true === IARF_Registration_Newsletter_Service::move_member_subscriber( 7, 'Member-Settings@example.test' ), 'an unsubscribed row linked to the member moves to the new address' );
registration_newsletter_assert( 'member-settings@example.test' === $moving->email && 'U' === $moving->status && 7 === $moving->wp_user_id && ! isset( $GLOBALS['provider']['rows']['old-member@example.test'] ), 'the move re-keys the same row and keeps its status and link' );

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$bounced = fake_provider_insert_row( 'old-member@example.test', 'B', 7 );
registration_newsletter_assert( false === IARF_Registration_Newsletter_Service::move_member_subscriber( 7, 'member-settings@example.test' ) && 'old-member@example.test' === $bounced->email && [] === $GLOBALS['provider']['writes'], 'a bounce stays with the address it happened on' );

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
fake_provider_insert_row( 'member-settings@example.test', 'C', 0 );
$leftover = fake_provider_insert_row( 'old-member@example.test', 'C', 7 );
registration_newsletter_assert( false === IARF_Registration_Newsletter_Service::move_member_subscriber( 7, 'member-settings@example.test' ) && 'old-member@example.test' === $leftover->email && [] === $GLOBALS['provider']['writes'], 'when another subscriber holds the new address, both rows are left as they are' );

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
fake_provider_insert_row( 'member-settings@example.test', 'C', 7 );
registration_newsletter_assert( true === IARF_Registration_Newsletter_Service::move_member_subscriber( 7, 'member-settings@example.test' ) && [] === $GLOBALS['provider']['writes'], 'a row already on the new address needs no move' );

// Deleting a WordPress account unlinks its Newsletter rows, only where the table exists.
final class Fake_Newsletter_Wpdb {
    public string $prefix = 'wp_';
    public array $tables = [ 'wp_newsletter' ];
    public array $updates = [];
    public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
    public function prepare( $query, ...$args ) { return [ $query, $args ]; }
    public function get_var( $prepared ) {
        $like = stripslashes( (string) ( $prepared[1][0] ?? '' ) );
        return in_array( $like, $this->tables, true ) ? $like : null;
    }
    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        $this->updates[] = [ $table, $data, $where, $format, $where_format ];
        return 1;
    }
}
fake_reset();
$saved_hooks = $GLOBALS['fake_hooks'] ?? [];
$GLOBALS['fake_hooks'] = [];
IARF_Registration_Newsletter_Service::register_hooks();
$GLOBALS['wpdb'] = new Fake_Newsletter_Wpdb();
do_action( 'deleted_user', 555 );
registration_newsletter_assert( [ [ 'wp_newsletter', [ 'wp_user_id' => 0 ], [ 'wp_user_id' => 555 ], [ '%d' ], [ '%d' ] ] ] === $GLOBALS['wpdb']->updates, 'deleting an account clears wp_user_id on its Newsletter rows' );
$GLOBALS['wpdb'] = new Fake_Newsletter_Wpdb();
$GLOBALS['wpdb']->tables = [];
do_action( 'deleted_user', 555 );
registration_newsletter_assert( [] === $GLOBALS['wpdb']->updates, 'without the Newsletter table, deleting an account writes nothing' );
unset( $GLOBALS['wpdb'] );
$GLOBALS['fake_hooks'] = $saved_hooks;

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$GLOBALS['provider']['lookup_mode'] = 'wp_error';
$lookup_unavailable = IARF_Registration_Newsletter_Service::get_member_subscription( 7 );
registration_newsletter_assert( 'unavailable' === $lookup_unavailable['source'] && 'provider_unavailable' === $lookup_unavailable['reason'], 'provider lookup WP_Error produces unavailable read state' );

// Newsletter projection remains independent of Network-wide suppression state.
fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
fake_provider_insert_row( 'member-settings@example.test', 'C', 7 );
$suppression_memory = [];
$suppression_repo = new IARF_Email_Suppression_Repository( null, $suppression_memory );
$suppression_repo->add( 'member-settings@example.test', 'global_all', 'hard_bounce', 'provider', 'provider-event', 7 );
$paused_newsletter = ( new IARF_Email_Member_Subscription_Service( $suppression_repo ) )->get( 7, $prefs )['streams']['newsletter'];
registration_newsletter_assert( true === $paused_newsletter['effective_enabled'] && 'provider' === $paused_newsletter['source'], 'global Network suppression does not rewrite provider newsletter state' );
$unavailable_repo = new IARF_Email_Suppression_Repository( (object) [] );
$unavailable_suppression_newsletter = ( new IARF_Email_Member_Subscription_Service( $unavailable_repo ) )->get( 7, $prefs )['streams']['newsletter'];
registration_newsletter_assert( true === $unavailable_suppression_newsletter['effective_enabled'] && 'provider' === $unavailable_suppression_newsletter['source'], 'suppression repository outage does not rewrite provider newsletter state' );

// Explicit member status changes alter only status on existing rows.
fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$existing_c = fake_provider_insert_row( 'member-settings@example.test', 'C', 0, [ 'name' => 'Keep name', 'list_5' => 1, 'profile_field' => 'keep' ] );
$original_row = clone $existing_c;
$GLOBALS['fake_user_meta'][7]['iarf_newsletter_registration_consent'] = [ 'subscribed' => true, 'source' => 'network_registration', 'recorded_at' => 'old', 'version' => 1 ];
$original_registration_consent = $GLOBALS['fake_user_meta'][7]['iarf_newsletter_registration_consent'];
$settings_service = fake_member_subscription_service();
$updated_preferences = $settings_service->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => false ] ] );
registration_newsletter_assert( ! is_wp_error( $updated_preferences ) && $updated_preferences === iarf_notification_normalize_preferences( $prefs ), 'newsletter-only patch returns normalized existing preferences unchanged' );
registration_newsletter_assert( 'U' === $existing_c->status && $existing_c->email === $original_row->email && $existing_c->wp_user_id === $original_row->wp_user_id && $existing_c->name === $original_row->name && $existing_c->list_5 === $original_row->list_5 && $existing_c->profile_field === $original_row->profile_field, 'existing C to U changes preserve identity and all non-status fields' );
registration_newsletter_assert( [ [ 'id' => $original_row->id, 'status' => 'U' ] ] === $GLOBALS['provider']['writes'], 'existing status update sends only id and status to save_user' );
registration_newsletter_assert( $original_registration_consent === get_user_meta( 7, 'iarf_newsletter_registration_consent', true ), 'settings consent does not overwrite registration history' );
$settings_consent = get_user_meta( 7, 'iarf_newsletter_preference_consent', true );
registration_newsletter_assert( false === $settings_consent['subscribed'] && 'network_notification_settings' === $settings_consent['source'] && 1 === $settings_consent['version'] && str_ends_with( $settings_consent['recorded_at'], 'Z' ), 'explicit update records a separate versioned UTC consent event' );

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$existing_u = fake_provider_insert_row( 'member-settings@example.test', 'U', 0 );
$settings_service = fake_member_subscription_service();
$enable_result = $settings_service->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => true ] ] );
registration_newsletter_assert( ! is_wp_error( $enable_result ) && 'C' === $existing_u->status, 'existing U can be explicitly confirmed' );
registration_newsletter_assert( [ [ 'id' => $existing_u->id, 'status' => 'C' ] ] === $GLOBALS['provider']['writes'], 'existing U to C update sends only id and status' );

foreach ( [ 'C', 'S' ] as $status ) {
    fake_reset();
    fake_add_user( 7, 'member-settings@example.test' );
    $row = fake_provider_insert_row( 'member-settings@example.test', $status, 0 );
    $settings_service = fake_member_subscription_service();
    $result = $settings_service->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => true ] ] );
    registration_newsletter_assert( ! is_wp_error( $result ) && $row->status === $status && [] === $GLOBALS['provider']['writes'], $status . ' to true is a provider-state no-op' );
}

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$existing_s = fake_provider_insert_row( 'member-settings@example.test', 'S', 0 );
$settings_service = fake_member_subscription_service();
$pending_off = $settings_service->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => false ] ] );
registration_newsletter_assert( ! is_wp_error( $pending_off ) && 'U' === $existing_s->status && [ [ 'id' => $existing_s->id, 'status' => 'U' ] ] === $GLOBALS['provider']['writes'], 'S to false changes only status to U' );

foreach ( [ 'B', 'P' ] as $protected_status ) {
    fake_reset();
    fake_add_user( 7, 'member-settings@example.test' );
    $protected_row = fake_provider_insert_row( 'member-settings@example.test', $protected_status, 7 );
    $settings_service = fake_member_subscription_service();
    $false_result = $settings_service->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => false ] ] );
    registration_newsletter_assert( ! is_wp_error( $false_result ) && $protected_row->status === $protected_status && [] === $GLOBALS['provider']['writes'], $protected_status . ' false is a protected no-op' );
    $true_result = $settings_service->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => true ] ] );
    registration_newsletter_assert( is_wp_error( $true_result ) && 409 === ( $true_result->get_error_data()['status'] ?? null ) && $protected_row->status === $protected_status && [] === $GLOBALS['provider']['writes'], $protected_status . ' true is rejected without mutation' );
}

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$settings_service = fake_member_subscription_service();
$no_row_off = $settings_service->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => false ] ] );
registration_newsletter_assert( ! is_wp_error( $no_row_off ) && 'U' === $GLOBALS['provider']['rows']['member-settings@example.test']->status && 7 === $GLOBALS['provider']['rows']['member-settings@example.test']->wp_user_id, 'absent false creates a durable U row for this account' );
registration_newsletter_assert( [ [ 'email' => 'member-settings@example.test', 'status' => 'U', 'wp_user_id' => 7 ] ] === $GLOBALS['provider']['writes'], 'absent false uses raw save with only email, status, and user ID' );
$bulk_linked = $GLOBALS['provider']['rows']['member-settings@example.test'];
$bulk_linked->wp_user_id = 7;
registration_newsletter_assert( 'U' === $bulk_linked->status, 'modeled later WPUsers import cannot upgrade absent false U row' );

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$settings_service = fake_member_subscription_service();
$no_row_on = $settings_service->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => true ] ] );
$new_confirmed = $GLOBALS['provider']['rows']['member-settings@example.test'] ?? null;
registration_newsletter_assert( ! is_wp_error( $no_row_on ) && $new_confirmed && 'C' === $new_confirmed->status && 7 === $new_confirmed->wp_user_id, 'absent true creates a confirmed provider subscriber' );
registration_newsletter_assert( 1 === $new_confirmed->list_5 && 1 === $new_confirmed->list_4 && 1 === $new_confirmed->list_6 && ! isset( $new_confirmed->list_41 ), 'settings direct save merges defaults and selected valid lists' );
registration_newsletter_assert( [] === $GLOBALS['provider']['subscribe_calls'] && [] === $GLOBALS['provider']['events'], 'settings direct save fires no subscription, confirmed, admin-notification, or email hooks' );

// Provider errors and insert races do not claim a settings update.
foreach ( [ 'false', 'wp_error', 'throw' ] as $save_mode ) {
    fake_reset();
    fake_add_user( 7, 'member-settings@example.test' );
    $row = fake_provider_insert_row( 'member-settings@example.test', 'C', 7 );
    $GLOBALS['provider']['save_mode'] = $save_mode;
    $before_meta_writes = count( $GLOBALS['fake_meta_writes'] );
    $result = fake_member_subscription_service()->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => false ] ] );
    registration_newsletter_assert( is_wp_error( $result ) && 503 === ( $result->get_error_data()['status'] ?? null ) && 'C' === $row->status, 'failed existing provider save ' . $save_mode . ' is reported without changing status' );
    registration_newsletter_assert( $before_meta_writes === count( $GLOBALS['fake_meta_writes'] ), 'failed existing provider save ' . $save_mode . ' does not claim consent' );
}

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$GLOBALS['provider']['save_mode'] = 'false';
$before_meta_writes = count( $GLOBALS['fake_meta_writes'] );
$failed_absent = fake_member_subscription_service()->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => false ] ] );
registration_newsletter_assert( is_wp_error( $failed_absent ) && 503 === ( $failed_absent->get_error_data()['status'] ?? null ) && ! isset( $GLOBALS['provider']['rows']['member-settings@example.test'] ), 'failed absent opt-out save returns 503 without claiming success' );
registration_newsletter_assert( $before_meta_writes === count( $GLOBALS['fake_meta_writes'] ), 'failed absent opt-out does not write consent metadata' );

fake_reset();
fake_add_user( 7, 'member-settings@example.test' );
$GLOBALS['provider']['save_mode'] = 'race_email';
$GLOBALS['provider']['race_email'] = 'member-settings@example.test';
$before_meta_writes = count( $GLOBALS['fake_meta_writes'] );
$race_settings = fake_member_subscription_service()->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => false ] ] );
registration_newsletter_assert( is_wp_error( $race_settings ) && 'C' === $GLOBALS['provider']['rows']['member-settings@example.test']->status, 'settings duplicate-email race preserves the concurrent C row and reports failure' );
registration_newsletter_assert( $before_meta_writes === count( $GLOBALS['fake_meta_writes'] ), 'settings duplicate-email race does not claim an update' );

// Newsletter patches are strictly boolean and isolated before suppression checks or writes.
foreach ( [ null, 'true', 0, 1, [], [ 'subscribed' => true ] ] as $invalid ) {
    fake_reset();
    fake_add_user( 7, 'member-settings@example.test' );
    $unavailable_repo = new IARF_Email_Suppression_Repository( (object) [] );
    $before_meta_writes = count( $GLOBALS['fake_meta_writes'] );
    $result = ( new IARF_Email_Member_Subscription_Service( $unavailable_repo ) )->apply( 7, $prefs, [ 'streams' => [ 'newsletter' => $invalid ] ] );
    registration_newsletter_assert( is_wp_error( $result ) && 400 === ( $result->get_error_data()['status'] ?? null ), 'invalid settings preference is rejected before provider/repository availability checks' );
    registration_newsletter_assert( [] === $GLOBALS['provider']['writes'] && $before_meta_writes === count( $GLOBALS['fake_meta_writes'] ), 'invalid settings preference causes no provider or metadata writes' );
}

foreach ( [
    [ 'streams' => [ 'newsletter' => false, 'activity' => false ] ],
    [ 'global_optional' => null, 'streams' => [ 'newsletter' => false ] ],
] as $mixed_payload ) {
    fake_reset();
    fake_add_user( 7, 'member-settings@example.test' );
    $memory = [];
    $repo = new IARF_Email_Suppression_Repository( null, $memory );
    $before_meta_writes = count( $GLOBALS['fake_meta_writes'] );
    $result = ( new IARF_Email_Member_Subscription_Service( $repo ) )->apply( 7, $prefs, $mixed_payload );
    registration_newsletter_assert( is_wp_error( $result ) && 400 === ( $result->get_error_data()['status'] ?? null ), 'mixed newsletter patch is rejected with status 400' );
    registration_newsletter_assert( [] === $GLOBALS['provider']['writes'] && [] === $memory && $before_meta_writes === count( $GLOBALS['fake_meta_writes'] ), 'mixed newsletter patch performs no provider, suppression, or consent writes' );
}

// A sign-up choice to subscribe is carried out at approval: a pending account is not subscribed, and an approved one is.
$pending_result = fake_activate_member( 'pending-approval@example.test', 'pending-approval', false );
update_user_meta( $pending_result['user_id'], 'iarf_newsletter_intent', [ 'subscribed' => true, 'recorded_at' => '2026-12-26T10:00:00Z' ] );
registration_newsletter_assert( 'U' === $GLOBALS['provider']['rows']['pending-approval@example.test']->status, 'a pending sign-up choice does not subscribe before approval' );
IARF_Registration_Newsletter_Service::apply_approved_intent( $pending_result['user_id'] );
registration_newsletter_assert( 'C' === $GLOBALS['provider']['rows']['pending-approval@example.test']->status, 'approval carries out a sign-up choice to subscribe' );
registration_newsletter_assert( ! is_array( get_user_meta( $pending_result['user_id'], 'iarf_newsletter_intent', true ) ), 'a sign-up choice is used once' );
$plain_result = fake_activate_member( 'plain-approval@example.test', 'plain-approval', false );
IARF_Registration_Newsletter_Service::apply_approved_intent( $plain_result['user_id'] );
registration_newsletter_assert( 'U' === $GLOBALS['provider']['rows']['plain-approval@example.test']->status, 'approval without a sign-up choice subscribes nobody' );

echo 'Registration newsletter tests passed (' . $GLOBALS['fake_assertions'] . " assertions).\n";
