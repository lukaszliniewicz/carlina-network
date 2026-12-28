<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$notification_filters = [];
$notification_bp = new stdClass();
$notification_bp->active_components = [
	'activity' => true,
	'friends'  => true,
	'groups'   => true,
	'members'  => true,
];
foreach ( array_keys( $notification_bp->active_components ) as $notification_component ) {
	$notification_bp->{$notification_component} = (object) [ 'notification_callback' => 'bp_' . $notification_component . '_format_notification' ];
}

function add_action( ...$args ): void {}
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	global $notification_filters;
	$notification_filters[ $hook ][ $priority ][] = [ $callback, $accepted_args ];
}
function apply_filters( string $hook, $value, ...$args ) {
	global $notification_filters;
	if ( empty( $notification_filters[ $hook ] ) ) return $value;
	ksort( $notification_filters[ $hook ] );
	foreach ( $notification_filters[ $hook ] as $callbacks ) {
		foreach ( $callbacks as [ $callback, $accepted_args ] ) {
			$value = $callback( $value, ...array_slice( $args, 0, max( 0, $accepted_args - 1 ) ) );
		}
	}
	return $value;
}
function buddypress(): object {
	global $notification_bp;
	return $notification_bp;
}

// Mirrors bp_notifications_get_registered_components() and
// bp_notifications_get_unread_notification_count() in BuddyPress 14.5.8.
function bp_notifications_get_registered_components() {
	$bp = buddypress();
	$component_names = [];
	$active_components = array_keys( $bp->active_components );
	foreach ( $active_components as $component ) {
		if ( ! empty( $bp->{$component}->notification_callback ) ) {
			$component_names[] = $component;
		}
	}
	return apply_filters( 'bp_notifications_get_registered_components', $component_names, $active_components );
}
function bp_notifications_get_unread_notification_count( $user_id = 0 ) {
	return BP_Notifications_Notification::get_total_count( [ 'user_id' => $user_id, 'is_new' => true ] );
}

function is_user_logged_in(): bool { return true; }
function get_current_user_id(): int { return 37; }
function bp_notifications_clear_all_for_user_cache( $user_id ): void {}

final class WP_Error {
	public function __construct( private string $code, private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
}
final class WP_REST_Response {
	public array $headers = [];
	public function __construct( private array $data ) {}
	public function header( string $key, string $value ): void { $this->headers[ $key ] = $value; }
	public function get_data(): array { return $this->data; }
}

// Mirrors BP_Notifications_Notification::parse_args(): the count query defaults
// component_name to registered components, while the list passes false.
final class BP_Notifications_Notification {
	public static array $rows = [];

	public static function parse_args( $args = '' ) {
		return array_merge(
			[
				'user_id'        => false,
				'component_name' => bp_notifications_get_registered_components(),
				'is_new'         => true,
			],
			is_array( $args ) ? $args : []
		);
	}

	public static function get_total_count( $args ) {
		$r = self::parse_args( $args );
		$allowed = false === $r['component_name'] ? null : (array) $r['component_name'];
		$count = 0;
		foreach ( self::$rows as $row ) {
			if ( (int) $row['user_id'] !== (int) $r['user_id'] ) continue;
			if ( true === $r['is_new'] && empty( $row['is_new'] ) ) continue;
			if ( null !== $allowed && ! in_array( $row['component_name'], $allowed, true ) ) continue;
			++$count;
		}
		return $count;
	}

	public static function get( $args ) {
		$r = self::parse_args( $args );
		$allowed = false === $r['component_name'] ? null : (array) $r['component_name'];
		return array_values( array_filter( self::$rows, static function ( $row ) use ( $r, $allowed ) {
			if ( (int) $row['user_id'] !== (int) $r['user_id'] ) return false;
			if ( true === $r['is_new'] && empty( $row['is_new'] ) ) return false;
			return null === $allowed || in_array( $row['component_name'], $allowed, true );
		} ) );
	}

	public static function update( $fields, $where ) {
		$affected = 0;
		foreach ( self::$rows as &$row ) {
			if ( (int) $row['user_id'] !== (int) $where['user_id'] || empty( $row['is_new'] ) ) continue;
			$row = array_merge( $row, $fields );
			++$affected;
		}
		return $affected;
	}

	public static function delete( $where ) {
		$before = count( self::$rows );
		self::$rows = array_values( array_filter( self::$rows, static function ( $row ) use ( $where ) {
			return (int) $row['user_id'] !== (int) $where['user_id'];
		} ) );
		return $before - count( self::$rows );
	}
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/class-notification-controller.php';

function lms_notification_assert( bool $condition ): void {
	if ( $condition ) return;
	throw new RuntimeException( 'lms notification contract failed' );
}

BP_Notifications_Notification::$rows = [
	[ 'id' => 1, 'user_id' => 37, 'component_name' => 'activity', 'is_new' => 1 ],
	[ 'id' => 2, 'user_id' => 37, 'component_name' => 'lms', 'is_new' => 1 ],
	[ 'id' => 3, 'user_id' => 37, 'component_name' => 'lms', 'is_new' => 0 ],
];

$registered = bp_notifications_get_registered_components();
lms_notification_assert( in_array( 'lms', $registered, true ) );
lms_notification_assert( count( $registered ) === count( array_unique( $registered ) ) );

$response = IARF_Notification_Controller::get_unread_count();
lms_notification_assert( ! ( $response instanceof WP_Error ) );
lms_notification_assert( 2 === $response->get_data()['count'] );
lms_notification_assert( 2 === count( BP_Notifications_Notification::get( [ 'user_id' => 37, 'component_name' => false, 'is_new' => true ] ) ) );

$marked = IARF_Notification_Controller::mark_all_read();
lms_notification_assert( 2 === $marked->get_data()['affected'] );
lms_notification_assert( 0 === IARF_Notification_Controller::get_unread_count()->get_data()['count'] );

$cleared = IARF_Notification_Controller::clear();
lms_notification_assert( 3 === $cleared->get_data()['affected'] );

echo "lms notification component registered, counted, marked read and cleared\n";
