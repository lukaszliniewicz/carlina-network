<?php
/**
 * Project BuddyPress profile and group URLs onto the Network app's screens.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Network_Url_Filters {

	public static function register() {
		add_filter( 'bp_members_get_user_url', [ __CLASS__, 'member_url' ], 10, 4 );
		add_filter( 'bp_get_group_url', [ __CLASS__, 'group_url' ], 10, 4 );
	}

	public static function member_url( $url, $user_id, $slug = '', $path_chunks = [] ) {
		$user_nicename = $slug;
		if ( ! $user_nicename ) {
			$user_nicename = function_exists( 'bp_members_get_user_slug' )
				? bp_members_get_user_slug( $user_id )
				: ( function_exists( 'bp_core_get_username' ) ? bp_core_get_username( $user_id ) : '' );
		}
		if ( ! $user_nicename ) return $url;

		$subpage = self::member_subpage( $path_chunks );
		return home_url( '/network/members/' . $user_nicename . '/' . ( '' !== $subpage ? $subpage . '/' : '' ) );
	}

	public static function group_url( $url, $group, $slug = '', $path_chunks = [] ) {
		if ( is_numeric( $group ) ) {
			$group = function_exists( 'groups_get_group' ) ? groups_get_group( [ 'group_id' => $group ] ) : null;
		}
		$group_slug = $slug ? $slug : ( is_object( $group ) && ! empty( $group->slug ) ? $group->slug : '' );
		if ( ! $group_slug ) return $url;

		$subpage = self::group_subpage( $path_chunks );
		return home_url( '/network/groups/' . $group_slug . '/' . ( '' !== $subpage ? $subpage . '/' : '' ) );
	}

	private static function member_subpage( $path_chunks ) {
		if ( ! is_array( $path_chunks ) ) return '';
		$component = isset( $path_chunks['single_item_component'] ) ? (string) $path_chunks['single_item_component'] : '';
		$action = isset( $path_chunks['single_item_action'] ) ? (string) $path_chunks['single_item_action'] : '';

		if ( 'groups' === $component && ( '' === $action || 'invites' === $action ) ) return 'groups';
		if ( 'friends' === $component && 'requests' === $action ) return 'friends';
		if ( 'notifications' === $component && '' === $action ) return 'notifications';
		if ( 'settings' === $component && 'notifications' === $action ) return 'settings/notifications';

		return '';
	}

	private static function group_subpage( $path_chunks ) {
		if ( ! is_array( $path_chunks ) ) return '';
		$action = isset( $path_chunks['single_item_action'] ) ? (string) $path_chunks['single_item_action'] : '';
		$variables = isset( $path_chunks['single_item_action_variables'] ) && is_array( $path_chunks['single_item_action_variables'] )
			? $path_chunks['single_item_action_variables']
			: [];

		if ( in_array( 'membership-requests', $variables, true ) && ( '' === $action || 'admin' === $action ) ) {
			return 'manage';
		}

		return '';
	}
}
