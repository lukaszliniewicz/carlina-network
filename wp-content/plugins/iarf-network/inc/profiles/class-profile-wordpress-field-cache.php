<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Drops BuddyPress's cached copy of a profile field that WordPress stores itself.
 *
 * BuddyPress keeps the biography and similar fields in the user's own WordPress record, and caches
 * them beside its other profile values. It clears that cache only for values in its own table, so with
 * a persistent object cache an edited or erased biography went on showing its former text.
 */
final class IARF_Profile_WordPress_Field_Cache {
	public static function register_hooks(): void {
		foreach ( [ 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ] as $hook ) {
			add_action( $hook, [ self::class, 'meta_changed' ], 10, 3 );
		}
		// The website address is a column of the users table, which no meta hook reports.
		add_action( 'profile_update', [ self::class, 'forget' ], 10, 1 );
	}

	/** @param mixed $meta_ids One row ID, or several when rows are deleted. */
	public static function meta_changed( mixed $meta_ids, mixed $user_id, mixed $meta_key ): void {
		if ( function_exists( 'bp_xprofile_get_wp_user_keys' )
			&& in_array( $meta_key, bp_xprofile_get_wp_user_keys(), true ) ) {
			self::forget( $user_id );
		}
	}

	public static function forget( mixed $user_id ): void {
		global $wpdb;
		$user_id = (int) $user_id;
		$table   = function_exists( 'buddypress' ) ? ( buddypress()->profile->table_name_fields ?? '' ) : '';
		if ( $user_id <= 0 || '' === $table ) {
			return;
		}
		wp_cache_delete( $user_id, 'bp_user_mid' );
		$field_ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i WHERE parent_id = 0 AND type LIKE %s', $table, $wpdb->esc_like( 'wp-' ) . '%' )
		);
		foreach ( $field_ids as $field_id ) {
			wp_cache_delete( $user_id . ':' . (int) $field_id, 'bp_xprofile_data' );
		}
	}
}
