<?php
/**
 * REST endpoints for the current user's BuddyPress notifications.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'bp_notifications_get_registered_components', [ 'IARF_Notification_Controller', 'register_lms_component' ] );
}

final class IARF_Notification_Controller {

	public static function register_lms_component( $component_names ) {
		$component_names = is_array( $component_names ) ? $component_names : [];
		if ( ! in_array( 'lms', $component_names, true ) ) {
			$component_names[] = 'lms';
		}
		return $component_names;
	}

	public static function register_routes() {
		if ( ! function_exists( 'register_rest_route' ) ) return;

		register_rest_route( 'iarf/v1', '/notifications/unread-count', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'get_unread_count' ],
			'permission_callback' => [ __CLASS__, 'permissions_check' ],
		] );

		register_rest_route( 'iarf/v1', '/notifications/clear', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'clear' ],
			'permission_callback' => [ __CLASS__, 'permissions_check' ],
		] );

		register_rest_route( 'iarf/v1', '/notifications/read-all', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'mark_all_read' ],
			'permission_callback' => [ __CLASS__, 'permissions_check' ],
		] );
	}

	public static function permissions_check() {
		return self::current_user_id() > 0;
	}

	public static function get_unread_count( $request = null ) {
		$user_id = self::require_current_user();
		if ( $user_id instanceof WP_Error ) return $user_id;

		if ( ! function_exists( 'bp_notifications_get_unread_notification_count' ) ) {
			return self::unavailable_error();
		}

		return self::response( [
			'count' => (int) bp_notifications_get_unread_notification_count( $user_id ),
		] );
	}

	public static function clear( $request = null ) {
		$user_id = self::require_current_user();
		if ( $user_id instanceof WP_Error ) return $user_id;

		if ( ! self::mutation_available( 'delete' ) ) {
			return self::unavailable_error();
		}

		$affected = BP_Notifications_Notification::delete( [
			'user_id' => $user_id,
		] );
		if ( false === $affected ) {
			return self::mutation_error();
		}

		bp_notifications_clear_all_for_user_cache( $user_id );

		return self::response( [
			'affected' => (int) $affected,
		] );
	}

	public static function mark_all_read( $request = null ) {
		$user_id = self::require_current_user();
		if ( $user_id instanceof WP_Error ) return $user_id;

		if ( ! self::mutation_available( 'update' ) ) {
			return self::unavailable_error();
		}

		$affected = BP_Notifications_Notification::update(
			[ 'is_new' => 0 ],
			[ 'user_id' => $user_id, 'is_new' => 1 ]
		);
		if ( false === $affected ) {
			return self::mutation_error();
		}

		bp_notifications_clear_all_for_user_cache( $user_id );

		return self::response( [
			'affected' => (int) $affected,
		] );
	}

	private static function current_user_id() {
		if (
			! function_exists( 'is_user_logged_in' )
			|| ! is_user_logged_in()
			|| ! function_exists( 'get_current_user_id' )
		) {
			return 0;
		}

		$user_id = (int) get_current_user_id();
		return $user_id > 0 ? $user_id : 0;
	}

	private static function require_current_user() {
		$user_id = self::current_user_id();
		if ( $user_id < 1 ) {
			return new WP_Error(
				'rest_not_logged_in',
				'You must be logged in to manage notifications.',
				[ 'status' => 401 ]
			);
		}

		return $user_id;
	}

	private static function mutation_available( $method ) {
		return class_exists( 'BP_Notifications_Notification' )
			&& is_callable( [ 'BP_Notifications_Notification', $method ] )
			&& function_exists( 'bp_notifications_clear_all_for_user_cache' );
	}

	private static function unavailable_error() {
		return new WP_Error(
			'iarf_notifications_unavailable',
			'BuddyPress notifications are unavailable.',
			[ 'status' => 503 ]
		);
	}

	private static function mutation_error() {
		return new WP_Error(
			'iarf_notifications_mutation_failed',
			'BuddyPress could not update notifications.',
			[ 'status' => 500 ]
		);
	}

	private static function response( array $data ) {
		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Vary', 'Cookie' );
		return $response;
	}
}
