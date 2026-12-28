<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** WordPress-native export and revocation of owned external sign-in bindings. */
final class IARF_Identity_Privacy {
	public static function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', static function( $items ) {
			$items['network-connected-sign-in'] = [ 'exporter_friendly_name' => __( 'Connected sign-in', 'iarf-network' ), 'callback' => [ self::class, 'export' ] ];
			return $items;
		} );
		add_filter( 'wp_privacy_personal_data_erasers', static function( $items ) {
			$items['network-connected-sign-in'] = [ 'eraser_friendly_name' => __( 'Connected sign-in', 'iarf-network' ), 'callback' => [ self::class, 'erase' ] ];
			return $items;
		} );
		add_action( 'deleted_user', [ self::class, 'on_user_deleted' ], 10, 1 );
		add_action( 'wpmu_delete_user', [ self::class, 'on_user_deleted' ], 10, 1 );
	}

	public static function on_user_deleted( int $owner ): void {
		self::forget_user( $owner );
	}

	public static function export( string $email, int $page = 1 ): array|WP_Error {
		$user = get_user_by( 'email', $email );
		if ( ! $user || $page > 1 ) { return [ 'data' => [], 'done' => true ]; }
		$binding = self::binding( (int) $user->ID );
		if ( is_wp_error( $binding ) ) { return $binding; }
		$data = null === $binding ? [] : [ [ 'group_id' => 'network-connected-sign-in', 'group_label' => __( 'Connected sign-in', 'iarf-network' ), 'item_id' => 'google-' . $user->ID, 'data' => [
			[ 'name' => 'Provider', 'value' => 'Google' ], [ 'name' => 'Identity subject', 'value' => $binding['subject'] ], [ 'name' => 'Connected on', 'value' => $binding['linked_at'] ], [ 'name' => 'Email proof', 'value' => $binding['email_authority'] ],
		] ] ];
		return [ 'data' => $data, 'done' => true ];
	}

	public static function erase( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		$binding = $user ? self::binding( (int) $user->ID ) : null;
		$result = $user && ! is_wp_error( $binding ) ? self::forget_user( (int) $user->ID ) : $binding;
		$failed = is_wp_error( $result );
		return [ 'items_removed' => ! $failed && is_array( $binding ), 'items_retained' => $failed, 'messages' => $failed ? [ 'Connected sign-in data could not be removed. Please try again.' ] : [], 'done' => ! $failed ];
	}

	/** Only trusted deletion/erasure hooks call this owner API. No provider calls. */
	public static function forget_user( int $owner ): true|WP_Error {
		if ( $owner <= 0 ) { return self::unavailable(); }
		$binding = self::binding( $owner );
		if ( is_wp_error( $binding ) ) { return $binding; }
		if ( null !== $binding ) {
			$removed = ( new IARF_External_Identity_Repository() )->unlink( $owner, $binding['subject'] );
			if ( is_wp_error( $removed ) ) { return self::unavailable(); }
		}
		delete_user_meta( $owner, IARF_Profile_Completion_Service::MARKER );
		if ( class_exists( 'IARF_Profile_Completion_Gate', false ) ) { IARF_Profile_Completion_Gate::clear_decision( $owner ); }
		return '' === get_user_meta( $owner, IARF_Profile_Completion_Service::MARKER, true ) ? true : self::unavailable();
	}

	private static function binding( int $owner ): array|null|WP_Error {
		global $wpdb;
		$table = is_object( $wpdb ) ? $wpdb->prefix . 'iarf_external_identities' : '';
		if ( ! preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) { return self::unavailable(); }
		$previous = $wpdb->suppress_errors( true );
		try {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( '' !== $wpdb->last_error ) { return self::unavailable(); }
			return null === $found ? null : ( $found === $table ? ( new IARF_External_Identity_Repository() )->for_user( $owner ) : self::unavailable() );
		} catch ( Throwable $error ) { return self::unavailable(); }
		finally { $wpdb->suppress_errors( $previous ); }
	}
	private static function unavailable(): WP_Error { return new WP_Error( 'identity_privacy_unavailable', 'Connected sign-in data is unavailable.', [ 'status' => 503 ] ); }
}
