<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['notification_bulk_logged_in'] = false;
$GLOBALS['notification_bulk_current_user_id'] = 0;
$GLOBALS['notification_bulk_routes'] = [];
$GLOBALS['notification_bulk_cache_clear_calls'] = 0;
$GLOBALS['notification_bulk_cache_clear_users'] = [];
$GLOBALS['notification_bulk_count_calls'] = 0;
$GLOBALS['notification_bulk_count_user_id'] = 0;
$GLOBALS['notification_bulk_count_value'] = 0;

function is_user_logged_in(): bool {
	return (bool) $GLOBALS['notification_bulk_logged_in'];
}

function get_current_user_id(): int {
	return (int) $GLOBALS['notification_bulk_current_user_id'];
}

function register_rest_route( $namespace, $route, $args ): void {
	$GLOBALS['notification_bulk_routes'][] = [
		'namespace' => $namespace,
		'route'    => $route,
		'args'     => $args,
	];
}

function bp_notifications_clear_all_for_user_cache( $user_id ): void {
	++$GLOBALS['notification_bulk_cache_clear_calls'];
	$GLOBALS['notification_bulk_cache_clear_users'][] = (int) $user_id;
}

function bp_notifications_get_unread_notification_count( $user_id ): int {
	++$GLOBALS['notification_bulk_count_calls'];
	$GLOBALS['notification_bulk_count_user_id'] = (int) $user_id;
	return (int) $GLOBALS['notification_bulk_count_value'];
}

final class WP_Error {
	public function __construct(
		private string $code,
		private string $message = '',
		private mixed $data = null
	) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_data(): mixed {
		return $this->data;
	}
}

final class WP_REST_Response {
	private array $data;
	public array $headers = [];

	public function __construct( array $data, public int $status = 200 ) {
		$this->data = $data;
	}

	public function header( string $key, string $value ): void {
		$this->headers[ $key ] = $value;
	}

	public function get_data(): array {
		return $this->data;
	}
}

final class BP_Notifications_Notification {
	public static array $rows = [];
	public static int $delete_calls = 0;
	public static array $delete_args = [];
	public static mixed $delete_result = null;
	public static int $update_calls = 0;
	public static array $update_args = [];
	public static mixed $update_result = null;
	public static int $get_calls = 0;

	public static function reset(): void {
		self::$rows = [];
		self::$delete_calls = 0;
		self::$delete_args = [];
		self::$delete_result = null;
		self::$update_calls = 0;
		self::$update_args = [];
		self::$update_result = null;
		self::$get_calls = 0;
	}

	public static function delete( array $args ): int|false {
		++self::$delete_calls;
		self::$delete_args = $args;
		if ( false === self::$delete_result ) return false;
		if ( null !== self::$delete_result ) return (int) self::$delete_result;

		$user_id = (int) ( $args['user_id'] ?? 0 );
		$affected = 0;
		self::$rows = array_values( array_filter( self::$rows, static function ( array $row ) use ( $user_id, &$affected ): bool {
			if ( (int) $row['user_id'] !== $user_id ) return true;
			++$affected;
			return false;
		} ) );
		return $affected;
	}

	public static function update( array $data, array $where ): int|false {
		++self::$update_calls;
		self::$update_args = [ $data, $where ];
		if ( false === self::$update_result ) return false;
		if ( null !== self::$update_result ) return (int) self::$update_result;

		$affected = 0;
		foreach ( self::$rows as &$row ) {
			if (
				(int) $row['user_id'] === (int) ( $where['user_id'] ?? 0 )
				&& (int) $row['is_new'] === (int) ( $where['is_new'] ?? -1 )
			) {
				$row['is_new'] = (int) $data['is_new'];
				++$affected;
			}
		}
		unset( $row );
		return $affected;
	}

	public static function get( array $args ): array {
		++self::$get_calls;
		return [];
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-notification-controller.php';

function notification_bulk_assert( bool $condition, string $message ): void {
	static $passes = 0;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	$GLOBALS['notification_bulk_passes'] = ++$passes;
}

function notification_bulk_reset_runtime(): void {
	$GLOBALS['notification_bulk_cache_clear_calls'] = 0;
	$GLOBALS['notification_bulk_cache_clear_users'] = [];
	$GLOBALS['notification_bulk_count_calls'] = 0;
	$GLOBALS['notification_bulk_count_user_id'] = 0;
	$GLOBALS['notification_bulk_count_value'] = 0;
	BP_Notifications_Notification::reset();
}

function notification_bulk_response_data( mixed $response ): array {
	return $response instanceof WP_REST_Response ? $response->get_data() : [];
}

function notification_bulk_error_status( mixed $response ): int {
	$data = $response instanceof WP_Error ? $response->get_error_data() : [];
	return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
}

$GLOBALS['notification_bulk_logged_in'] = false;
$GLOBALS['notification_bulk_current_user_id'] = 42;
notification_bulk_assert(
	false === IARF_Notification_Controller::permissions_check(),
	'signed-out users fail the notification permission callback'
);
notification_bulk_assert(
	IARF_Notification_Controller::clear( [ 'user_id' => 77 ] ) instanceof WP_Error
		&& 401 === notification_bulk_error_status( IARF_Notification_Controller::clear( [ 'user_id' => 77 ] ) ),
	'signed-out users are denied by the defensive mutation check'
);

$GLOBALS['notification_bulk_logged_in'] = true;
$GLOBALS['notification_bulk_current_user_id'] = 0;
notification_bulk_assert(
	false === IARF_Notification_Controller::permissions_check(),
	'a logged-in state without a positive current user is denied'
);

$GLOBALS['notification_bulk_current_user_id'] = 42;
notification_bulk_assert(
	true === IARF_Notification_Controller::permissions_check(),
	'a positive current user passes the self permission callback'
);

IARF_Notification_Controller::register_routes();
$registered_by_path = [];
foreach ( $GLOBALS['notification_bulk_routes'] as $registered ) {
	$registered_by_path[ $registered['route'] ] = $registered;
}
notification_bulk_assert( 3 === count( $registered_by_path ), 'all three notification routes are registered' );
notification_bulk_assert(
	$registered_by_path['/notifications/unread-count']['args']['methods'] === 'GET'
		&& $registered_by_path['/notifications/clear']['args']['methods'] === 'POST'
		&& $registered_by_path['/notifications/read-all']['args']['methods'] === 'POST',
	'notification routes use the required HTTP methods'
);
notification_bulk_assert(
	$registered_by_path['/notifications/unread-count']['args']['callback'] === [ 'IARF_Notification_Controller', 'get_unread_count' ]
		&& $registered_by_path['/notifications/clear']['args']['callback'] === [ 'IARF_Notification_Controller', 'clear' ]
		&& $registered_by_path['/notifications/read-all']['args']['callback'] === [ 'IARF_Notification_Controller', 'mark_all_read' ],
	'notification routes use the required controller callbacks'
);
notification_bulk_assert(
	$registered_by_path['/notifications/unread-count']['args']['permission_callback'] === [ 'IARF_Notification_Controller', 'permissions_check' ]
		&& $registered_by_path['/notifications/clear']['args']['permission_callback'] === [ 'IARF_Notification_Controller', 'permissions_check' ]
		&& $registered_by_path['/notifications/read-all']['args']['permission_callback'] === [ 'IARF_Notification_Controller', 'permissions_check' ],
	'notification routes use the self permission callback'
);

notification_bulk_reset_runtime();
$GLOBALS['notification_bulk_count_value'] = 17;
$count_response = IARF_Notification_Controller::get_unread_count( [ 'user_id' => 77 ] );
notification_bulk_assert(
	notification_bulk_response_data( $count_response ) === [ 'count' => 17 ]
		&& $GLOBALS['notification_bulk_count_calls'] === 1
		&& $GLOBALS['notification_bulk_count_user_id'] === 42
		&& BP_Notifications_Notification::$get_calls === 0,
	'the unread count uses only BuddyPress count data and the current user'
);
notification_bulk_assert(
	$count_response->headers === [ 'Cache-Control' => 'no-store, private', 'Vary' => 'Cookie' ],
	'unread count responses are private and uncached'
);

notification_bulk_reset_runtime();
foreach ( range( 1, 120 ) as $index ) {
	BP_Notifications_Notification::$rows[] = [
		'user_id' => 42,
		'is_new'  => $index % 2,
	];
}
BP_Notifications_Notification::$rows[] = [ 'user_id' => 77, 'is_new' => 1 ];
$clear_response = IARF_Notification_Controller::clear( [ 'user_id' => 77 ] );
notification_bulk_assert(
	notification_bulk_response_data( $clear_response ) === [ 'affected' => 120 ]
		&& BP_Notifications_Notification::$delete_calls === 1
		&& BP_Notifications_Notification::$delete_args === [ 'user_id' => 42 ],
	'clear removes a large current-user set with one BuddyPress bulk delete'
);
notification_bulk_assert(
	count( BP_Notifications_Notification::$rows ) === 1
		&& BP_Notifications_Notification::$rows[0]['user_id'] === 77
		&& $GLOBALS['notification_bulk_cache_clear_calls'] === 1
		&& $GLOBALS['notification_bulk_cache_clear_users'] === [ 42 ],
	'clear preserves foreign rows and clears the current-user caches once'
);

notification_bulk_reset_runtime();
foreach ( range( 1, 60 ) as $index ) {
	BP_Notifications_Notification::$rows[] = [ 'user_id' => 42, 'is_new' => 1 ];
	BP_Notifications_Notification::$rows[] = [ 'user_id' => 42, 'is_new' => 0 ];
}
BP_Notifications_Notification::$rows[] = [ 'user_id' => 77, 'is_new' => 1 ];
$read_all_response = IARF_Notification_Controller::mark_all_read( [ 'user_id' => 77 ] );
notification_bulk_assert(
	notification_bulk_response_data( $read_all_response ) === [ 'affected' => 60 ]
		&& BP_Notifications_Notification::$update_calls === 1
		&& BP_Notifications_Notification::$update_args === [
			[ 'is_new' => 0 ],
			[ 'user_id' => 42, 'is_new' => 1 ],
		],
	'read-all updates only current-user unread rows with one BuddyPress bulk update'
);
$current_rows = array_values( array_filter( BP_Notifications_Notification::$rows, static fn ( array $row ): bool => 42 === $row['user_id'] ) );
$foreign_rows = array_values( array_filter( BP_Notifications_Notification::$rows, static fn ( array $row ): bool => 77 === $row['user_id'] ) );
notification_bulk_assert(
	count( array_filter( $current_rows, static fn ( array $row ): bool => 1 === $row['is_new'] ) ) === 0
		&& count( array_filter( $current_rows, static fn ( array $row ): bool => 0 === $row['is_new'] ) ) === 120
		&& $foreign_rows[0]['is_new'] === 1
		&& $GLOBALS['notification_bulk_cache_clear_calls'] === 1,
	'read-all leaves already-read and foreign rows intact and clears caches once'
);

notification_bulk_reset_runtime();
$empty_clear_response = IARF_Notification_Controller::clear( [ 'user_id' => 77 ] );
$empty_read_all_response = IARF_Notification_Controller::mark_all_read( [ 'user_id' => 77 ] );
notification_bulk_assert(
	notification_bulk_response_data( $empty_clear_response ) === [ 'affected' => 0 ]
		&& notification_bulk_response_data( $empty_read_all_response ) === [ 'affected' => 0 ]
		&& BP_Notifications_Notification::$delete_calls === 1
		&& BP_Notifications_Notification::$update_calls === 1
		&& $GLOBALS['notification_bulk_cache_clear_calls'] === 2,
	'empty mutations are successful idempotent operations and still clear caches'
);

notification_bulk_reset_runtime();
BP_Notifications_Notification::$rows = [ [ 'user_id' => 42, 'is_new' => 1 ] ];
BP_Notifications_Notification::$delete_result = false;
$failed_clear_response = IARF_Notification_Controller::clear( [ 'user_id' => 77 ] );
notification_bulk_assert(
	$failed_clear_response instanceof WP_Error
		&& 500 === notification_bulk_error_status( $failed_clear_response )
		&& 0 === $GLOBALS['notification_bulk_cache_clear_calls'],
	'a failed bulk delete returns status 500 without clearing success caches'
);
BP_Notifications_Notification::$update_result = false;
$failed_read_all_response = IARF_Notification_Controller::mark_all_read( [ 'user_id' => 77 ] );
notification_bulk_assert(
	$failed_read_all_response instanceof WP_Error
		&& 500 === notification_bulk_error_status( $failed_read_all_response )
		&& 0 === $GLOBALS['notification_bulk_cache_clear_calls'],
	'a failed bulk update returns status 500 without clearing success caches'
);

$inventory = json_decode(
	(string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ),
	true
);
notification_bulk_assert( count( $inventory['routes'] ) === (int) $inventory['route_count'], 'route inventory count matches its entries' );
$inventory_by_path = [];
foreach ( $inventory['routes'] as $route ) {
	if ( in_array( $route['path'], [
		'/iarf/v1/notifications/unread-count',
		'/iarf/v1/notifications/clear',
		'/iarf/v1/notifications/read-all',
	], true ) ) {
		$inventory_by_path[ $route['path'] ] = $route;
	}
}
notification_bulk_assert( 3 === count( $inventory_by_path ), 'all notification routes have inventory entries' );
notification_bulk_assert(
	$inventory_by_path['/iarf/v1/notifications/unread-count']['callback'] === 'IARF_Notification_Controller::get_unread_count'
		&& $inventory_by_path['/iarf/v1/notifications/clear']['callback'] === 'IARF_Notification_Controller::clear'
		&& $inventory_by_path['/iarf/v1/notifications/read-all']['callback'] === 'IARF_Notification_Controller::mark_all_read'
		&& $inventory_by_path['/iarf/v1/notifications/unread-count']['permission_callback'] === 'IARF_Notification_Controller::permissions_check'
		&& $inventory_by_path['/iarf/v1/notifications/clear']['permission_callback'] === 'IARF_Notification_Controller::permissions_check'
		&& $inventory_by_path['/iarf/v1/notifications/read-all']['permission_callback'] === 'IARF_Notification_Controller::permissions_check',
	'inventory callbacks and permission callbacks are explicit controller methods'
);
$expected_inventory_policies = [
	'/iarf/v1/notifications/unread-count' => [ 'GET', 'list', 'self-read', 'safe' ],
	'/iarf/v1/notifications/clear'        => [ 'POST', 'delete', 'self-write', 'not-declared' ],
	'/iarf/v1/notifications/read-all'     => [ 'POST', 'edit', 'self-write', 'not-declared' ],
];
foreach ( $inventory_by_path as $path => $route ) {
	notification_bulk_assert(
		$route['methods'] === [ $expected_inventory_policies[ $path ][0] ]
			&& $route['action'] === $expected_inventory_policies[ $path ][1]
			&& $route['rate_policy'] === $expected_inventory_policies[ $path ][2]
			&& $route['idempotency'] === $expected_inventory_policies[ $path ][3]
			&&
		$route['owner'] === 'iarf_network'
			&& $route['namespace'] === 'iarf/v1'
			&& $route['permission_model'] === 'self'
			&& $route['auth_class'] === 'self'
			&& $route['resource'] === [ 'type' => 'generic', 'resolver' => 'current_actor', 'scope' => '' ]
			&& $route['data_class'] === 'private'
			&& $route['projection'] === 'generic.self'
			&& $route['cache_policy'] === 'no-store'
			&& $route['schema'] === [ 'source' => 'registered_args', 'request' => [], 'response' => 'projection:generic.self' ]
			&& $route['classification_rule'] === 'current-actor-resource'
			&& false === $route['public_mutation']
			&& null === $route['required_capability']
			&& null === $route['service_scope'],
		"inventory fields are private self-scoped metadata for {$path}"
	);
}

echo 'Notification bulk action tests passed (' . (int) $GLOBALS['notification_bulk_passes'] . " assertions).\n";
