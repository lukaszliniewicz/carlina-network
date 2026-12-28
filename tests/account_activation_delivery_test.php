<?php

declare(strict_types=1);
function iarf_network_short_name(): string { return 'IARF'; }

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

final class WP_REST_Response {
	public function __construct( private $data ) {}
	public function get_data() { return $this->data; }
}

final class AccountDeliveryRequest {
	public function __construct( private array $params = [] ) {}
	public function get_param( $name ) { return $this->params[ $name ] ?? null; }
}

final class AccountDeliveryDatabase {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $rows = [];
	public bool $fail_next_read = false;
	public string $posts = 'wp_posts';

	// The rejected applicant has no uploads, so no attached files are read.
	public function get_col( $query ): array {
		return [];
	}

	public function prepare( $query, ...$arguments ): string {
		$index = 0;
		return preg_replace_callback( '/%[sdi]/', function( $match ) use ( &$index, $arguments ) {
			$value = $arguments[ $index++ ] ?? '';
			if ( 'd' === $match[0][1] ) return (string) (int) $value;
			if ( 'i' === $match[0][1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $query );
	}

	public function get_row( $query ) {
		if ( $this->fail_next_read ) {
			$this->fail_next_read = false;
			$this->last_error = 'simulated database failure';
			return false;
		}
		$this->last_error = '';
		if ( ! preg_match( "/WHERE source_type = '([^']+)' AND source_id = (\\d+) AND recipient_id = (\\d+) AND channel = '([^']+)'/s", $query, $matches ) ) {
			$this->last_error = 'unexpected test query';
			return false;
		}
		$key = account_delivery_key( $matches[1], (int) $matches[2], (int) $matches[3], $matches[4] );
		return isset( $this->rows[ $key ] ) ? (object) $this->rows[ $key ] : null;
	}
}

final class IARF_Profile_Manager_Module {}

$GLOBALS['wpdb'] = new AccountDeliveryDatabase();
$GLOBALS['account_users'] = [];
$GLOBALS['account_meta'] = [];
$GLOBALS['account_caps'] = [ 'manage_options' => true, 'delete_users' => true ];
$GLOBALS['account_actor'] = 99;
$GLOBALS['account_privileged_users'] = [ 99 => true ];
$GLOBALS['account_meta_interceptor'] = null;
$GLOBALS['account_delete_results'] = [];
$GLOBALS['account_delete_state_changes'] = [];
$GLOBALS['account_delete_calls'] = [];
$GLOBALS['account_producer_calls'] = [];
$GLOBALS['account_sender_calls'] = [];
$GLOBALS['account_send_results'] = [];
$GLOBALS['account_schedules'] = [];
$GLOBALS['account_routes'] = [];
$GLOBALS['account_actions'] = [];
$GLOBALS['account_admin_email'] = '';

function account_assert( bool $condition, string $message ): void {
	if ( ! $condition ) throw new RuntimeException( $message );
}

function account_delivery_key( $source_type, $source_id, $recipient_id, $channel ): string {
	return implode( ':', [ $source_type, (int) $source_id, (int) $recipient_id, $channel ] );
}

function account_add_user( int $user_id, string $status, string $incomplete = '0', bool $privileged = false ): void {
	$GLOBALS['account_users'][ $user_id ] = (object) [
		'ID' => $user_id,
		'display_name' => 'Account ' . $user_id,
		'user_login' => 'account-' . $user_id,
		'user_email' => 'account-' . $user_id . '@example.test',
		'user_nicename' => 'account-' . $user_id,
		'user_registered' => '2026-01-01 00:00:00',
	];
	$GLOBALS['account_meta'][ $user_id ] = [
		'iarf_approval_status' => $status,
		'iarf_registration_incomplete' => $incomplete,
	];
	if ( $privileged ) $GLOBALS['account_privileged_users'][ $user_id ] = true;
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = 'iarf-network' ): string { return (string) $text; }
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void { $GLOBALS['account_actions'][] = [ $hook, $callback, $priority, $accepted_args ]; }
function get_userdata( $user_id ) { return $GLOBALS['account_users'][ (int) $user_id ] ?? false; }
function get_user_meta( $user_id, $key, $single = false ) { return $GLOBALS['account_meta'][ (int) $user_id ][ $key ] ?? ''; }
function get_current_user_id(): int { return (int) $GLOBALS['account_actor']; }
function current_user_can( $capability ): bool { return ! empty( $GLOBALS['account_caps'][ $capability ] ); }
function get_option( $key, $default = false ) { return 'admin_email' === $key ? $GLOBALS['account_admin_email'] : $default; }
// The sign-up route lists the site's languages: an English site that names no others.
function get_locale(): string { return 'en_US'; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function is_email( $email ): bool { return false !== filter_var( (string) $email, FILTER_VALIDATE_EMAIL ); }
function get_user_by( $field, $value ) {
	if ( 'email' !== $field ) return false;
	foreach ( $GLOBALS['account_users'] as $user ) {
		if ( (string) $user->user_email === (string) $value ) return $user;
	}
	return false;
}
function user_can( $user, $capability ): bool {
	$user_id = is_object( $user ) ? (int) ( $user->ID ?? 0 ) : (int) $user;
	return 'manage_options' === $capability && ! empty( $GLOBALS['account_privileged_users'][ $user_id ] );
}
function iarf_user_approval_status( $user_id ): string { return (string) get_user_meta( $user_id, 'iarf_approval_status', true ); }
function update_user_meta( $user_id, $key, $value, $previous_value = null ): bool {
	$interceptor = $GLOBALS['account_meta_interceptor'];
	if ( is_callable( $interceptor ) ) {
		$result = $interceptor( (int) $user_id, (string) $key, $value, $previous_value, func_num_args() );
		if ( null !== $result ) return (bool) $result;
	}
	if ( func_num_args() >= 4 && get_user_meta( $user_id, $key, true ) !== $previous_value ) return false;
	$GLOBALS['account_meta'][ (int) $user_id ][ $key ] = $value;
	return true;
}
function wp_delete_user( $user_id ): bool {
	$user_id = (int) $user_id;
	$GLOBALS['account_delete_calls'][] = $user_id;
	if ( isset( $GLOBALS['account_delete_state_changes'][ $user_id ] ) ) {
		$GLOBALS['account_meta'][ $user_id ]['iarf_approval_status'] = $GLOBALS['account_delete_state_changes'][ $user_id ];
	}
	$deleted = $GLOBALS['account_delete_results'][ $user_id ] ?? true;
	if ( $deleted ) {
		unset( $GLOBALS['account_users'][ $user_id ], $GLOBALS['account_meta'][ $user_id ] );
	}
	return (bool) $deleted;
}
function get_avatar_url( $user_id ): string { return 'https://example.test/avatar/' . (int) $user_id; }
function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function register_rest_route( $namespace, $route, $definition ): bool {
	$GLOBALS['account_routes'][] = [ $namespace, $route, $definition ];
	return true;
}
function iarf_get_extended_member_data( $user_id, $viewer_id = null ): array { return []; }

final class WP_User_Query {
	private array $results;
	private int $total;
	public function __construct( array $args ) {
		$users = array_values( $GLOBALS['account_users'] );
		if ( 'pending' === ( $args['meta_value'] ?? '' ) ) {
			$users = array_values( array_filter( $users, static fn( $user ) => 'pending' === iarf_user_approval_status( $user->ID ) ) );
		}
		$this->total = count( $users );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$number = (int) ( $args['number'] ?? -1 );
		$this->results = -1 === $number ? array_slice( $users, $offset ) : array_slice( $users, $offset, $number );
	}
	public function get_results(): array { return $this->results; }
	public function get_total(): int { return $this->total; }
}

function iarf_notification_delivery_table(): string { return $GLOBALS['wpdb']->prefix . 'iarf_notification_deliveries'; }
function iarf_notification_schedule_action( $hook, $args, $delay = 0, $group = 'iarf-notifications' ): bool {
	$GLOBALS['account_schedules'][] = [ $hook, $args, (int) $delay, $group ];
	return true;
}
function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ): bool {
	$key = account_delivery_key( $source_type, $source_id, $recipient_id, $channel );
	$row = $GLOBALS['wpdb']->rows[ $key ] ?? null;
	if ( is_array( $row ) && in_array( $row['status'], [ 'sent', 'skipped' ], true ) ) return true;
	if ( is_array( $row ) && 'processing' === $row['status'] && empty( $row['stale'] ) ) return true;
	if ( is_array( $row ) ) {
		$row['status'] = 'processing';
		$row['attempts'] = (int) $row['attempts'] + 1;
		unset( $row['stale'] );
	} else {
		$row = [ 'status' => 'processing', 'attempts' => 1 ];
	}
	$GLOBALS['wpdb']->rows[ $key ] = $row;
	$result = call_user_func( $callback );
	$row['status'] = false === $result ? 'failed' : 'sent';
	$GLOBALS['wpdb']->rows[ $key ] = $row;
	return false !== $result;
}

function account_email_transport_result( string $kind ): bool {
	$GLOBALS['account_sender_calls'][] = $kind;
	$results = &$GLOBALS['account_send_results'][ $kind ];
	return is_array( $results ) && count( $results ) > 0 ? (bool) array_shift( $results ) : false;
}

function iarf_send_pending_email( $user_id ): bool {
	$GLOBALS['account_producer_calls'][] = [ 'pending', (int) $user_id ];
	return iarf_account_email_delivery( 'account_registration', $user_id, $user_id, static fn() => account_email_transport_result( 'account_registration' ) );
}
function iarf_send_registration_admin_email( $user_id ): bool {
	$GLOBALS['account_producer_calls'][] = [ 'registration_admin', (int) $user_id ];
	return iarf_account_email_delivery( 'account_registration_admin', $user_id, iarf_account_email_admin_recipient_id(), static fn() => account_email_transport_result( 'account_registration_admin' ) );
}
function iarf_send_approval_welcome_email( $user_id ): bool {
	$GLOBALS['account_producer_calls'][] = [ 'approved', (int) $user_id ];
	return iarf_account_email_delivery( 'account_approved', $user_id, $user_id, static fn() => account_email_transport_result( 'account_approved' ) );
}

if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); } }
if ( ! function_exists( 'iarf_user_is_site_administrator' ) ) { function iarf_user_is_site_administrator( $user_id ): bool { return user_can( (int) $user_id, 'manage_options' ); } }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/account-delivery.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-member-controller.php';

final class AccountDeliveryMemberService extends IARF_Member_Service {
	public function get_full_profile( $request, bool $complete_admin_fields = false ) {
		return [ 'xprofile_groups' => [] ];
	}
}

function account_response_data( $response ): array {
	return $response instanceof WP_REST_Response ? (array) $response->get_data() : (array) $response;
}

foreach ( [
	1 => [ 'pending', '0', false ],
	2 => [ 'pending', '0', false ],
	3 => [ 'approved', '1', false ],
	4 => [ 'pending', '0', false ],
	5 => [ 'approved', '0', false ],
	6 => [ 'pending', '0', false ],
	7 => [ 'pending', '0', false ],
	8 => [ 'pending', '0', false ],
	9 => [ 'pending', '0', false ],
	10 => [ 'pending', '0', false ],
	99 => [ 'approved', '0', true ],
] as $user_id => $fixture ) {
	account_add_user( (int) $user_id, $fixture[0], $fixture[1], $fixture[2] );
}

$service = new AccountDeliveryMemberService();

$GLOBALS['account_caps']['manage_options'] = false;
$before = count( $GLOBALS['account_producer_calls'] );
$result = $service->admin_approve_user( [ 'id' => 2 ] );
account_assert( is_wp_error( $result ) && 403 === $result->get_error_data()['status'] && count( $GLOBALS['account_producer_calls'] ) === $before, 'approval requires manage_options without side effects' );
$GLOBALS['account_caps']['manage_options'] = true;

$result = $service->admin_approve_user( [ 'id' => 0 ] );
account_assert( is_wp_error( $result ) && 404 === $result->get_error_data()['status'], 'approval requires an existing positive account ID' );
$result = $service->admin_approve_user( [ 'id' => 3 ] );
account_assert( is_wp_error( $result ) && 409 === $result->get_error_data()['status'], 'incomplete accounts cannot be approved or emailed' );
$GLOBALS['account_meta'][2]['iarf_approval_status'] = 'rejected';
$before = count( $GLOBALS['account_producer_calls'] );
$result = $service->admin_approve_user( [ 'id' => 2 ] );
account_assert( is_wp_error( $result ) && 409 === $result->get_error_data()['status'] && count( $GLOBALS['account_producer_calls'] ) === $before, 'approval refuses non-pending states other than approved replay' );
$GLOBALS['account_meta'][2]['iarf_approval_status'] = 'pending';

$GLOBALS['account_meta_interceptor'] = static function( $user_id, $key, $value, $previous_value, $argument_count ) {
	if ( 2 === $user_id && 'iarf_approval_status' === $key && 'approved' === $value ) {
		$GLOBALS['account_meta'][2]['iarf_approval_status'] = 'approved';
		return false;
	}
	return null;
};
$before = count( $GLOBALS['account_producer_calls'] );
$result = $service->admin_approve_user( [ 'id' => 2 ] );
account_assert( is_wp_error( $result ) && 409 === $result->get_error_data()['status'] && count( $GLOBALS['account_producer_calls'] ) === $before, 'approval compare-and-swap loss does not invoke the welcome producer' );
$GLOBALS['account_meta_interceptor'] = null;
$GLOBALS['account_meta'][2]['iarf_approval_status'] = 'pending';
$GLOBALS['account_send_results']['account_approved'] = [ false, true ];

$result = $service->admin_approve_user( [ 'id' => 2 ] );
account_assert( [ 'success' => true, 'email_sent' => false, 'email_status' => 'failed' ] === $result, 'saved approval remains successful when the first welcome send fails' );
$approved_key = account_delivery_key( 'account_approved', 2, 2, 'email' );
account_assert( 'failed' === $GLOBALS['wpdb']->rows[ $approved_key ]['status'] && 1 === $GLOBALS['wpdb']->rows[ $approved_key ]['attempts'], 'failed welcome delivery is written to the ledger' );
account_assert( [ 'iarf_retry_account_email', [ 'account_approved', 2 ], 300, 'iarf-notifications' ] === end( $GLOBALS['account_schedules'] ), 'first failed welcome attempt schedules the bounded retry' );

$result = $service->admin_approve_user( [ 'id' => 2 ] );
account_assert( [ 'success' => true, 'email_sent' => true, 'email_status' => 'sent' ] === $result, 'approved replay retries a failed welcome delivery' );
$callback_count_after_retry = count( $GLOBALS['account_sender_calls'] );
$result = $service->admin_approve_user( [ 'id' => 2 ] );
account_assert( [ 'success' => true, 'email_sent' => true, 'email_status' => 'sent' ] === $result, 'sent welcome replay reports the verified ledger result' );
account_assert( count( $GLOBALS['account_sender_calls'] ) === $callback_count_after_retry && 3 === count( $GLOBALS['account_producer_calls'] ), 'approved replays invoke the producer while the sent ledger prevents duplicate transport calls' );

$list = account_response_data( $service->admin_get_users( new AccountDeliveryRequest( [ 'status' => 'all' ] ) ) );
$summary = array_values( array_filter( $list['users'], static fn( $user ) => 2 === $user['id'] ) )[0];
account_assert( 'sent' === $summary['approval_email_status'], 'admin member list exposes approval email delivery status' );
$detail = account_response_data( $service->admin_get_user( new AccountDeliveryRequest( [ 'id' => 2 ] ) ) );
account_assert( 'sent' === $detail['approval_email_status'], 'admin member detail exposes approval email delivery status' );

$GLOBALS['account_send_results']['account_registration'] = [ false, true ];
account_assert( false === iarf_send_pending_email( 1 ), 'pending applicant delivery reports a transport failure' );
$pending_key = account_delivery_key( 'account_registration', 1, 1, 'email' );
account_assert( 300 === end( $GLOBALS['account_schedules'] )[2], 'pending applicant retry starts at five minutes' );
account_assert( true === iarf_retry_account_email( 'account_registration', 1 ), 'retry hook calls the pending applicant producer' );
account_assert( 'sent' === $GLOBALS['wpdb']->rows[ $pending_key ]['status'] && 2 === $GLOBALS['wpdb']->rows[ $pending_key ]['attempts'], 'pending applicant retry records the accepted send' );

$GLOBALS['account_send_results']['account_registration_admin'] = [ false, true ];
account_assert( false === iarf_send_registration_admin_email( 1 ), 'registration admin delivery failure is recorded' );
$admin_email_key = account_delivery_key( 'account_registration_admin', 1, 0, 'email' );
account_assert( 'failed' === iarf_account_email_status( 'account_registration_admin', 1, 0 ), 'site admin recipient zero is valid for status reads' );
account_assert( true === iarf_retry_account_email( 'account_registration_admin', 1 ), 'retry hook calls the registration admin producer with applicant identity' );
account_assert( 'sent' === $GLOBALS['wpdb']->rows[ $admin_email_key ]['status'], 'registration admin retry completes the same ledger identity' );
account_assert( '' === iarf_account_email_status( 'account_registration_admin', 1, 1 ), 'registration admin status rejects an applicant recipient ID' );
account_assert( false === iarf_account_email_delivery( 'account_registration', 1, 0, static fn() => true ), 'applicant delivery rejects a zero recipient ID' );

$GLOBALS['account_admin_email'] = $GLOBALS['account_users'][99]->user_email;
$GLOBALS['account_send_results']['account_registration_admin'] = [ false, true ];
account_assert( 99 === iarf_account_email_admin_recipient_id(), 'site admin email resolves to its user ID when one exists' );
account_assert( false === iarf_send_registration_admin_email( 1 ), 'registered site admin delivery failure uses the resolved recipient identity' );
$registered_admin_key = account_delivery_key( 'account_registration_admin', 1, 99, 'email' );
account_assert( true === iarf_retry_account_email( 'account_registration_admin', 1 ), 'admin retry resolves the same registered recipient identity' );
account_assert( 'sent' === $GLOBALS['wpdb']->rows[ $registered_admin_key ]['status'], 'registered admin retry records the accepted send' );
$GLOBALS['account_admin_email'] = '';

$GLOBALS['account_send_results']['account_registration'] = [ false, false ];
account_assert( false === iarf_send_pending_email( 6 ), 'pending account has a failed delivery before its status changes' );
$account_schedules_before_second_failure = count( $GLOBALS['account_schedules'] );
account_assert( false === iarf_retry_account_email( 'account_registration', 6 ), 'second scheduled retry records another failed delivery' );
account_assert( 600 === end( $GLOBALS['account_schedules'] )[2] && count( $GLOBALS['account_schedules'] ) === $account_schedules_before_second_failure + 1, 'second failed attempt uses the exponential ten-minute delay' );
$GLOBALS['account_meta'][6]['iarf_approval_status'] = 'approved';
$producer_calls_before_stale_retry = count( $GLOBALS['account_producer_calls'] );
account_assert( false === iarf_retry_account_email( 'account_registration', 6 ), 'retry is stopped after the account leaves pending status' );
account_assert( count( $GLOBALS['account_producer_calls'] ) === $producer_calls_before_stale_retry, 'lifecycle-changed retry does not invoke a producer' );
account_assert( false === iarf_account_email_delivery( 'account_registration', 2, 2, static fn() => true ), 'approved account cannot receive a pending registration message' );
account_assert( false === iarf_account_email_delivery( 'account_approved', 4, 4, static fn() => true ), 'pending account cannot receive an approval welcome message' );
account_assert( false === iarf_account_email_delivery( 'account_registration', 3, 3, static fn() => true ), 'incomplete account cannot receive a registration message' );

$exhausted_key = account_delivery_key( 'account_approved', 5, 5, 'email' );
$GLOBALS['wpdb']->rows[ $exhausted_key ] = [ 'status' => 'failed', 'attempts' => 5 ];
$sender_calls_before_exhausted = count( $GLOBALS['account_sender_calls'] );
$schedule_count_before_exhausted = count( $GLOBALS['account_schedules'] );
account_assert( false === iarf_retry_account_email( 'account_approved', 5 ), 'retry hook refuses an exhausted delivery' );
$GLOBALS['account_send_results']['account_approved'] = [ true ];
$result = $service->admin_approve_user( [ 'id' => 5 ] );
account_assert( [ 'success' => true, 'email_sent' => true, 'email_status' => 'sent' ] === $result, 'explicit approved replay may deliver after automatic retries are exhausted' );
account_assert( 'sent' === $GLOBALS['wpdb']->rows[ $exhausted_key ]['status'] && 6 === $GLOBALS['wpdb']->rows[ $exhausted_key ]['attempts'], 'explicit retry succeeds on the sixth ledger attempt' );
$sender_calls_after_exhausted_retry = count( $GLOBALS['account_sender_calls'] );
$result = $service->admin_approve_user( [ 'id' => 5 ] );
account_assert( [ 'success' => true, 'email_sent' => true, 'email_status' => 'sent' ] === $result, 'sent exhausted-row replay still reports the ledger result' );
account_assert( count( $GLOBALS['account_sender_calls'] ) === $sender_calls_after_exhausted_retry, 'explicit sent replay does not invoke transport twice' );
account_assert( $sender_calls_after_exhausted_retry === $sender_calls_before_exhausted + 1 && count( $GLOBALS['account_schedules'] ) === $schedule_count_before_exhausted, 'explicit sixth attempt sends once without creating another automatic retry' );

foreach ( [ 'skipped', 'processing' ] as $status ) {
	$key = account_delivery_key( 'account_approved', 10, 10, 'email' );
	$GLOBALS['wpdb']->rows[ $key ] = [ 'status' => $status, 'attempts' => 1 ];
	$GLOBALS['account_meta'][10]['iarf_approval_status'] = 'approved';
	$sender_calls_before = count( $GLOBALS['account_sender_calls'] );
	$schedule_count_before = count( $GLOBALS['account_schedules'] );
	account_assert( false === iarf_account_email_delivery( 'account_approved', 10, 10, static fn() => true ), $status . ' delivery is never reported as sent' );
	account_assert( count( $GLOBALS['account_sender_calls'] ) === $sender_calls_before, $status . ' ledger row does not invoke the transport callback' );
	account_assert( count( $GLOBALS['account_schedules'] ) === $schedule_count_before, $status . ' ledger row does not schedule an automatic retry' );
	account_assert( $status === iarf_account_email_status( 'account_approved', 10, 10 ), $status . ' status remains visible through the account helper' );
}

$stale_processing_key = account_delivery_key( 'account_approved', 10, 10, 'email' );
$GLOBALS['wpdb']->rows[ $stale_processing_key ] = [ 'status' => 'processing', 'attempts' => 1, 'stale' => true ];
$GLOBALS['account_send_results']['account_approved'] = [ true ];
$sender_calls_before_stale_reclaim = count( $GLOBALS['account_sender_calls'] );
account_assert( true === iarf_account_email_delivery( 'account_approved', 10, 10, static fn() => account_email_transport_result( 'account_approved' ) ), 'stale processing delivery is reclaimed and sent' );
account_assert( 'sent' === $GLOBALS['wpdb']->rows[ $stale_processing_key ]['status'] && 2 === $GLOBALS['wpdb']->rows[ $stale_processing_key ]['attempts'], 'stale processing reclaim increments attempts and records sent' );
account_assert( count( $GLOBALS['account_sender_calls'] ) === $sender_calls_before_stale_reclaim + 1, 'stale processing reclaim invokes the transport once' );

$GLOBALS['wpdb']->fail_next_read = true;
account_assert( '' === iarf_account_email_status( 'account_approved', 2, 2 ), 'ledger read errors return an empty status' );

$GLOBALS['account_meta'][5]['iarf_approval_status'] = 'approved';
$result = $service->admin_reject_user( [ 'id' => 5 ] );
account_assert( is_wp_error( $result ) && 409 === $result->get_error_data()['status'], 'rejection cannot delete an approved account' );
$GLOBALS['account_actor'] = 4;
$result = $service->admin_reject_user( [ 'id' => 4 ] );
account_assert( is_wp_error( $result ) && 403 === $result->get_error_data()['status'], 'rejection cannot delete the acting administrator account' );
$result = $service->admin_reject_user( [ 'id' => 99 ] );
account_assert( is_wp_error( $result ) && 403 === $result->get_error_data()['status'], 'rejection cannot delete a privileged account' );
$GLOBALS['account_actor'] = 99;

$GLOBALS['account_meta_interceptor'] = static function( $user_id, $key, $value, $previous_value, $argument_count ) {
	if ( 6 === $user_id && 'iarf_approval_status' === $key && 'rejected' === $value ) {
		$GLOBALS['account_meta'][6]['iarf_approval_status'] = 'approved';
		return false;
	}
	return null;
};
$delete_count_before = count( $GLOBALS['account_delete_calls'] );
$result = $service->admin_reject_user( [ 'id' => 6 ] );
account_assert( is_wp_error( $result ) && 409 === $result->get_error_data()['status'] && count( $GLOBALS['account_delete_calls'] ) === $delete_count_before, 'rejection compare-and-swap loss does not delete the account' );
$GLOBALS['account_meta_interceptor'] = null;

$GLOBALS['account_delete_results'][7] = false;
$result = $service->admin_reject_user( [ 'id' => 7 ] );
account_assert( is_wp_error( $result ) && 500 === $result->get_error_data()['status'] && 'pending' === get_user_meta( 7, 'iarf_approval_status', true ), 'failed rejection deletion restores pending only from rejected state' );
$GLOBALS['account_delete_results'][8] = false;
$GLOBALS['account_delete_state_changes'][8] = 'approved';
$result = $service->admin_reject_user( [ 'id' => 8 ] );
account_assert( is_wp_error( $result ) && 'approved' === get_user_meta( 8, 'iarf_approval_status', true ), 'failed rejection does not overwrite a concurrent state change' );

$producer_count_before_reject = count( $GLOBALS['account_producer_calls'] );
$result = $service->admin_reject_user( [ 'id' => 9 ] );
account_assert( [ 'success' => true ] === $result && ! isset( $GLOBALS['account_users'][9] ), 'pending rejection conditionally marks rejected and deletes the account' );
account_assert( count( $GLOBALS['account_producer_calls'] ) === $producer_count_before_reject, 'rejection preserves the no-email policy' );

$GLOBALS['account_caps']['delete_users'] = false;
$delete_count_before = count( $GLOBALS['account_delete_calls'] );
$result = $service->admin_delete_user( [ 'id' => 5 ] );
account_assert( is_wp_error( $result ) && 403 === $result->get_error_data()['status'] && count( $GLOBALS['account_delete_calls'] ) === $delete_count_before, 'deliberate deletion also requires delete_users' );
$GLOBALS['account_caps']['delete_users'] = true;
$result = $service->admin_delete_user( [ 'id' => 5 ] );
account_assert( [ 'success' => true ] === $result && ! isset( $GLOBALS['account_users'][5] ), 'deliberate deletion is available for approved accounts' );

$controller = new IARF_Member_Controller( $service );
$controller->register_routes();
$reject_route = null;
$delete_route = null;
foreach ( $GLOBALS['account_routes'] as $route_entry ) {
	if ( '/admin/users/(?P<id>\d+)/reject' === $route_entry[1] && 'POST' === $route_entry[2]['methods'] ) $reject_route = $route_entry[2];
	if ( '/admin/users/(?P<id>\d+)' === $route_entry[1] && 'DELETE' === $route_entry[2]['methods'] ) $delete_route = $route_entry[2];
}
account_assert( is_array( $reject_route ) && [ $service, 'admin_reject_user' ] === $reject_route['callback'], 'reject POST remains wired to pending-only rejection' );
account_assert( is_array( $delete_route ) && [ $service, 'admin_delete_user' ] === $delete_route['callback'], 'delete route is wired to deliberate account deletion' );

echo "Account activation delivery tests passed.\n";
