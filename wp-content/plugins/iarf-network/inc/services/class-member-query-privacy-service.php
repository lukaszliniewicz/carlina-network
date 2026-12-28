<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-member-identity-search.php';
require_once dirname( __DIR__ ) . '/profile-field-aliases.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-visibility.php';
require_once dirname( __DIR__ ) . '/profiles/class-country-codes.php';

/**
 * Member collection filters, query exclusions and native xProfile redaction.
 */
final class IARF_Member_Query_Privacy_Service {

	private static ?self $instance = null;
	private array $member_profile_field_cache = [];

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'bp_rest_members_collection_params', [ $this, 'member_collection_params' ] );
		add_filter( 'bp_rest_members_get_items_query_args', [ $this, 'filter_member_query_args' ], 10, 2 );
		add_filter( 'bp_rest_group_members_get_items_query_args', [ $this, 'filter_group_member_query_args' ], 10, 2 );
		foreach ( [ 'friends', 'members', 'activity' ] as $collection ) {
			add_filter( "bp_rest_{$collection}_get_items_permissions_check", [ $this, 'keep_friends_private' ], 10, 2 );
		}
		add_filter( 'bp_after_has_members_parse_args', [ $this, 'keep_listed_friends_private' ] );
		add_filter( 'bp_after_has_activities_parse_args', [ $this, 'keep_listed_friends_private' ] );
		add_action( 'bp_init', [ $this, 'stop_friendship_posts' ] );
		add_filter( 'bp_rest_members_get_item_permissions_check', [ $this, 'member_item_permission' ], 10, 2 );
		add_filter( 'rest_pre_dispatch', [ $this, 'hide_unapproved_user_item' ], 10, 3 );
		add_filter( 'rest_user_query', [ $this, 'hide_unapproved_users' ], 10, 2 );
	}

	/**
	 * Add concise, server-side directory filters to the BuddyPress members API.
	 *
	 * The exact-profile filter intentionally exposes only fields used in the
	 * public member directory. Allowing arbitrary XProfile field names here
	 * could reveal the existence of values that BuddyPress later redacts.
	 */
	public function member_collection_params( $params ) {
		$params['countries'] = [
			'description'       => 'Match members in any of these countries. Accepts stored names or ISO 3166-1 alpha-2 codes such as UA.',
			'type'              => 'array',
			'items'             => [
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 100,
			],
			'maxItems'          => 25,
			'uniqueItems'       => true,
			'sanitize_callback' => [ $this, 'sanitize_member_countries' ],
		];
		$params['profile_fields'] = [
			'description'       => 'Exact matches for approved public directory fields: country, chapter, organisation (or organization), and function.',
			'type'              => 'object',
			'properties'        => [
				'country'      => [ 'type' => 'string', 'maxLength' => 200 ],
				'chapter'      => [ 'type' => 'string', 'maxLength' => 200 ],
				'organisation' => [ 'type' => 'string', 'maxLength' => 200 ],
				'organization' => [ 'type' => 'string', 'maxLength' => 200 ],
				'function'     => [ 'type' => 'string', 'maxLength' => 200 ],
			],
			'additionalProperties' => false,
			'validate_callback' => [ $this, 'validate_member_profile_fields' ],
			'sanitize_callback' => [ $this, 'sanitize_member_profile_fields' ],
		];

		return $params;
	}

	public function sanitize_member_countries( $countries ) {
		$clean = [];
		foreach ( array_slice( (array) $countries, 0, 25 ) as $country ) {
			if ( ! is_scalar( $country ) ) continue;
			$country = trim( sanitize_text_field( (string) $country ) );
			if ( '' !== $country && strlen( $country ) <= 100 ) $clean[] = $country;
		}
		return array_values( array_unique( $clean ) );
	}

	public function validate_member_profile_fields( $fields ) {
		if ( ! is_array( $fields ) ) return false;
		$allowed = array_keys( $this->member_profile_field_map() );
		foreach ( $fields as $key => $value ) {
			if ( ! in_array( (string) $key, $allowed, true ) || ! is_scalar( $value ) || strlen( (string) $value ) > 200 ) {
				return false;
			}
		}
		return true;
	}

	public function sanitize_member_profile_fields( $fields ) {
		if ( ! is_array( $fields ) ) return [];
		$clean = [];
		foreach ( $fields as $key => $value ) {
			if ( ! array_key_exists( $key, $this->member_profile_field_map() ) || ! is_scalar( $value ) ) continue;
			$value = trim( sanitize_text_field( (string) $value ) );
			if ( '' !== $value && strlen( $value ) <= 200 ) $clean[ $key ] = $value;
		}
		return $clean;
	}

	/**
	 * Apply friendly filters as an AND group while preserving a native nested
	 * BuddyPress xprofile query, including its own OR semantics.
	 */
	public function filter_member_query_args( $args, $request ) {
		$countries = $this->sanitize_member_countries( $request->get_param( 'countries' ) );
		$profile_fields = $this->sanitize_member_profile_fields( $request->get_param( 'profile_fields' ) );
		$viewer_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$viewer_is_admin = $this->viewer_is_admin( $viewer_id );
		if ( $countries || $profile_fields ) {
			$filter_query = [ 'relation' => 'AND' ];
			$unresolved_filter = false;
			if ( $countries ) {
				$values = $this->member_country_values( $countries );
				if ( $values ) {
					$field_id = $this->resolve_member_profile_field( [ 'Country' ], 'country' );
					if ( $field_id > 0 ) {
						$filter_query[] = [
							'field'   => $field_id,
							'value'   => $values,
							'compare' => 'IN',
						];
					} else {
						$unresolved_filter = true;
					}
				}
			}

			foreach ( $profile_fields as $alias => $value ) {
				$field_names = $this->member_profile_field_map()[ $alias ];
				$values = 'country' === $alias ? $this->member_country_values( [ $value ] ) : [ $value ];
				if ( ! $values ) continue;
				$role = 'organization' === $alias ? 'organisation' : $alias;
				$field_id = $this->resolve_member_profile_field( $field_names, $role );
				if ( $field_id > 0 ) {
					$filter_query[] = [
						'field'   => $field_id,
						'value'   => count( $values ) > 1 ? $values : reset( $values ),
						'compare' => count( $values ) > 1 ? 'IN' : '=',
					];
				} else {
					$unresolved_filter = true;
				}
			}

			if ( $unresolved_filter ) {
				// BuddyPress/WordPress normalize include IDs to positive values;
				// -1 can therefore become user 1. Zero remains an empty result.
				$args = $this->match_no_members( $args );
			} elseif ( count( $filter_query ) > 1 ) {
				$existing = isset( $args['xprofile_query'] ) && is_array( $args['xprofile_query'] )
					? $args['xprofile_query']
					: [];
				$args['xprofile_query'] = $existing
					? [ 'relation' => 'AND', $existing, $filter_query ]
					: $filter_query;
			}
		}

		$search = $request->get_param( 'search' );
		if ( null !== $search && false !== $search ) {
			$args['search_terms'] = false;
			if ( ! is_string( $search ) ) {
				$args = $this->match_no_members( $args );
			} else {
				$search = trim( $search );
				if ( '' !== $search ) {
					$identity_ids = IARF_Member_Identity_Search::ids( $search );
					$args = is_wp_error( $identity_ids )
						? $this->match_no_members( $args )
						: IARF_Member_Identity_Search::constrain( $args, $identity_ids );
				}
			}
		}

		$viewer_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $viewer_is_admin ) return $args;

		$excluded_ids = [];
		$unapproved_ids = iarf_unapproved_user_ids();
		if ( false === $unapproved_ids ) {
			$args = $this->match_no_members( $args );
		} else {
			foreach ( $unapproved_ids as $candidate_id ) {
				if ( $candidate_id > 0 ) $excluded_ids[] = $candidate_id;
			}
		}

		$privacy_exclusions = $this->member_xprofile_visibility_excluded_user_ids( $args['xprofile_query'] ?? [], $viewer_id );
		if ( null === $privacy_exclusions ) {
			return $this->match_no_members( $args );
		}
		// The viewer's own account is never hidden from them.
		$hidden_ids = array_values( array_diff( $excluded_ids, [ $viewer_id ] ) );
		if ( $this->is_client_request( $request ) ) {
			// BuddyPress reads user_ids in place of the query, so exclude cannot reach ids asked for by name.
			$args = $this->without_user_ids( $args, $hidden_ids );
		}
		$excluded_ids = array_merge( $hidden_ids, $privacy_exclusions );

		if ( $excluded_ids ) {
			$existing_excludes = $args['exclude'] ?? [];
			if ( is_string( $existing_excludes ) ) {
				$existing_excludes = preg_split( '/[\\s,]+/', $existing_excludes, -1, PREG_SPLIT_NO_EMPTY );
			}
			$args['exclude'] = array_values( array_unique( array_filter( array_map(
				'intval',
				array_merge( (array) $existing_excludes, $excluded_ids )
			), static function( $id ) { return $id > 0; } ) ) );
		}

		return $args;
	}

	/**
	 * An account that is not approved answers as an unknown ID does: the same
	 * 404 that BuddyPress gives for a member who does not exist. Administrators
	 * and the account itself are not hidden, and neither are the Network's own
	 * dispatches, such as the embedded author of an activity.
	 */
	public function member_item_permission( $retval, $request ) {
		if ( ! $this->is_client_request( $request ) ) return $retval;
		// Without member access BuddyPress refuses every ID alike, so its refusal stands.
		if ( ! bp_current_user_can( 'bp_view', [ 'bp_component' => 'members' ] ) ) return $retval;

		if ( ! $this->hidden_from_viewer( (int) $request->get_param( 'id' ) ) ) return $retval;
		return new WP_Error( 'bp_rest_member_invalid_id', self::borrowed_text( 'Invalid member ID.', 'buddypress' ), [ 'status' => 404 ] );
	}

	/**
	 * Who somebody is friends with, or has asked, is theirs to know. BuddyPress tells any member in three
	 * collections: the friendships themselves, the members who are friends of a user_id, and what those friends posted.
	 */
	public function keep_friends_private( $allowed, $request ) {
		if ( true !== $allowed || ! $this->is_client_request( $request ) ) return $allowed;
		if ( str_contains( (string) $request->get_route(), '/activity' ) && 'friends' !== $request->get_param( 'scope' ) ) return $allowed;

		$viewer_id = (int) get_current_user_id();
		$owner_id  = (int) $request->get_param( 'user_id' );
		// No user_id means the reader's own friends, or a member list that has nothing to do with friends.
		if ( $owner_id <= 0 || $owner_id === $viewer_id || $this->viewer_is_admin( $viewer_id ) ) return $allowed;
		return new WP_Error( 'friends_private', __( 'Only the member can see their own friends.', 'iarf-network' ), [ 'status' => 403 ] );
	}

	/**
	 * The same for the lists of BuddyPress's own templates. The app does not show them, but BuddyPress still answers
	 * for them in the background (admin-ajax.php), and takes the member from the page the request says it comes from.
	 */
	public function keep_listed_friends_private( $args ) {
		if ( ! is_array( $args ) ) return $args;
		$is_activity = 'bp_after_has_activities_parse_args' === current_filter();
		if ( $is_activity && ! in_array( 'friends', wp_parse_list( $args['scope'] ?? '' ), true ) ) return $args;

		$viewer_id = (int) get_current_user_id();
		$owner_id  = (int) ( $args['user_id'] ?? 0 );
		if ( $owner_id <= 0 || $owner_id === $viewer_id || $this->viewer_is_admin( $viewer_id ) ) return $args;
		// The member's own posts may be read; of their friends, nobody is listed.
		if ( $is_activity ) $args['scope'] = 'just-me';
		else $args['include'] = [ 0 ];
		return $args;
	}

	/** A new friendship is no longer posted for everybody to read. The two people are told by their notifications. */
	public function stop_friendship_posts(): void {
		remove_action( 'friends_friendship_accepted', 'bp_friends_friendship_accepted_activity', 10 );
	}

	/** The WordPress user route answers an unapproved account as it answers an unknown ID. */
	public function hide_unapproved_user_item( $result, $server, $request ) {
		if ( ! empty( $result ) || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) return $result;
		if ( 1 !== preg_match( '#\A/wp/v2/users/(\d+)/?\z#', (string) $request->get_route(), $match ) ) return $result;
		if ( ! $this->is_client_request( $request ) || ! $this->hidden_from_viewer( (int) $match[1] ) ) return $result;
		return new WP_Error( 'rest_user_invalid_id', self::borrowed_text( 'Invalid user ID.', 'default' ), [ 'status' => 404 ] );
	}

	/**
	 * A message of BuddyPress or WordPress in the reader's language, taken from their own catalogue. With wording of
	 * our own, the answer for a hidden account would differ from the one for an unknown ID.
	 */
	private static function borrowed_text( string $text, string $domain ): string {
		return (string) get_translations_for_domain( $domain )->translate( $text );
	}

	/**
	 * A group's member list leaves out an account that is not approved, as the member collection does. The
	 * exclusion is part of the query, so the total and the paging follow it.
	 */
	public function filter_group_member_query_args( $args, $request ) {
		if ( ! $this->is_client_request( $request ) ) return $args;
		$viewer_id = (int) get_current_user_id();
		if ( $this->viewer_is_admin( $viewer_id ) ) return $args;

		$unapproved_ids = iarf_unapproved_user_ids();
		if ( false === $unapproved_ids ) {
			// No group has ID 0, so the member query matches nobody.
			$args['group_id'] = 0;
			return $args;
		}

		$hidden_ids = array_values( array_diff( $unapproved_ids, [ $viewer_id ] ) );
		if ( ! $hidden_ids ) return $args;
		$existing_excludes = $args['exclude'] ?? [];
		if ( is_string( $existing_excludes ) ) {
			$existing_excludes = preg_split( '/[\s,]+/', $existing_excludes, -1, PREG_SPLIT_NO_EMPTY );
		}
		$args['exclude'] = array_values( array_unique( array_filter( array_map(
			'intval',
			array_merge( (array) $existing_excludes, $hidden_ids )
		), static function( $id ) { return $id > 0; } ) ) );
		return $args;
	}

	/** The WordPress user list leaves out unapproved accounts, as the member directory does. */
	public function hide_unapproved_users( $args, $request ) {
		$viewer_id = (int) get_current_user_id();
		if ( ! $this->is_client_request( $request ) || $this->viewer_is_admin( $viewer_id ) ) return $args;

		$unapproved_ids = iarf_unapproved_user_ids();
		if ( false === $unapproved_ids ) return $this->match_no_members( $args );

		$hidden_ids = array_values( array_diff( $unapproved_ids, [ $viewer_id ] ) );
		$args['exclude'] = array_values( array_unique( array_merge( (array) ( $args['exclude'] ?? [] ), $hidden_ids ) ) );
		return $args;
	}

	/** Without the Network's gate every request is treated as a client's. */
	private function is_client_request( $request ): bool {
		return iarf_rest_is_client_request( $request );
	}

	private function viewer_is_admin( int $viewer_id ): bool {
		return $viewer_id > 0 && (
			( function_exists( 'iarf_user_is_site_administrator' ) && iarf_user_is_site_administrator( $viewer_id ) )
			|| ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) )
		);
	}

	/**
	 * An account that is not approved is hidden from everyone except the account
	 * itself and administrators.
	 */
	private function hidden_from_viewer( int $user_id ): bool {
		$viewer_id = (int) get_current_user_id();
		return $user_id > 0
			&& $user_id !== $viewer_id
			&& ! $this->viewer_is_admin( $viewer_id )
			&& ! iarf_user_is_approved( $user_id );
	}

	/** Drop hidden accounts from ids asked for by name. Nobody is left when none remain. */
	private function without_user_ids( array $args, array $hidden_ids ): array {
		if ( ! is_array( $args['user_ids'] ?? null ) || ! $args['user_ids'] ) return $args;
		$remaining = array_values( array_diff( $args['user_ids'], $hidden_ids ) );
		$args['user_ids'] = $remaining ?: [ 0 ];
		return $args;
	}

	/**
	 * Match nobody. BuddyPress reads user_ids in place of the query, so an
	 * empty answer must clear those ids as well as include.
	 */
	private function match_no_members( array $args ): array {
		$args['include'] = [ 0 ];
		if ( is_array( $args['user_ids'] ?? null ) && $args['user_ids'] ) $args['user_ids'] = [ 0 ];
		return $args;
	}

	/**
	 * Exclude member matches when the current viewer cannot see every profile
	 * field referenced by the native xprofile query. BuddyPress applies
	 * xprofile_query before collection pagination, so exclude those owners here.
	 */
	private function member_xprofile_visibility_excluded_user_ids( $query, $viewer_id ) {
		$field_ids = [];
		$unknown_field = false;
		$this->collect_member_xprofile_query_fields( $query, $field_ids, $unknown_field );
		$field_ids = array_values( array_unique( array_filter( array_map( 'intval', $field_ids ) ) ) );
		if ( ! $field_ids && ! $unknown_field ) return [];

		if ( ! function_exists( 'bp_xprofile_get_hidden_fields_for_user' ) ) {
			// Without the Extended Profiles component no profile value can be read, so the filter matches nobody.
			return null;
		}

		$candidate_ids = [];
		$has_foreign_filter = function_exists( 'has_filter' )
			&& false !== has_filter( 'bp_xprofile_get_hidden_fields_for_user' )
			&& ( ! class_exists( 'IARF_Profile_Visibility' ) || IARF_Profile_Visibility::has_other_filter() );
		$use_all_owners = $unknown_field
			|| ! function_exists( 'bp_xprofile_get_meta' )
			|| ! isset( $GLOBALS['wpdb'] )
			|| ! is_object( $GLOBALS['wpdb'] )
			|| ! isset( $GLOBALS['wpdb']->usermeta )
			|| ! method_exists( $GLOBALS['wpdb'], 'prepare' )
			|| ! method_exists( $GLOBALS['wpdb'], 'get_results' )
			|| $has_foreign_filter;

		$visible_defaults = $viewer_id > 0 ? [ 'public', 'loggedin' ] : [ 'public' ];
		$custom_fields = [];
		if ( ! $use_all_owners ) {
			foreach ( $field_ids as $field_id ) {
				$default = bp_xprofile_get_meta( $field_id, 'field', 'default_visibility' );
				$allow_custom = bp_xprofile_get_meta( $field_id, 'field', 'allow_custom_visibility' );
				if ( ! is_string( $default ) || '' === $default || false === $allow_custom ) {
					$use_all_owners = true;
					break;
				}

				$default = strtolower( $default );
				if ( ! in_array( $default, $visible_defaults, true ) ) {
					$use_all_owners = true;
					break;
				}

				if ( 'disabled' !== $allow_custom ) {
					$custom_fields[ $field_id ] = true;
				}
			}
		}

		if ( ! $use_all_owners && ! $custom_fields ) {
			return [];
		}

		if ( ! $use_all_owners ) {
			global $wpdb;
			$meta_key = 'bp_xprofile_visibility_levels';
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", $meta_key )
			);
			// A failed query returns an empty list, which must not read as "nobody hides anything".
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				$use_all_owners = true;
			} else {
				foreach ( $rows as $row ) {
					$owner_id = (int) ( is_object( $row ) ? ( $row->user_id ?? 0 ) : ( $row['user_id'] ?? 0 ) );
					$raw_levels = is_object( $row ) ? ( $row->meta_value ?? null ) : ( $row['meta_value'] ?? null );
					if ( $owner_id < 1 ) continue;

					if ( is_array( $raw_levels ) ) {
						$levels = $raw_levels;
					} elseif ( function_exists( 'maybe_unserialize' ) && is_string( $raw_levels ) ) {
						$levels = maybe_unserialize( $raw_levels );
					} else {
						$use_all_owners = true;
						break;
					}

					if ( ! is_array( $levels ) ) {
						$use_all_owners = true;
						break;
					}

					foreach ( $custom_fields as $field_id => $_enabled ) {
						if ( ! array_key_exists( $field_id, $levels ) ) continue;
						$level = strtolower( (string) $levels[ $field_id ] );
						if ( ! in_array( $level, $visible_defaults, true ) ) {
							$candidate_ids[ $owner_id ] = true;
							break;
						}
					}
				}
			}
		}

		if ( $use_all_owners ) {
			$candidate_ids = $this->member_xprofile_all_user_ids();
			if ( false === $candidate_ids ) {
				// The caller suppresses the result set if it cannot discover
				// owners needed for a safe visibility decision.
				return null;
			}
		}

		$candidate_owner_ids = array_map( 'intval', array_keys( $candidate_ids ) );
		$excluded = [];
		if ( $has_foreign_filter ) {
			foreach ( $candidate_owner_ids as $owner_id ) {
				if ( $owner_id < 1 ) continue;
				if ( $unknown_field ) {
					$excluded[] = $owner_id;
					continue;
				}
				$hidden = bp_xprofile_get_hidden_fields_for_user( $owner_id, (int) $viewer_id );
				if ( ! is_array( $hidden ) ) {
					$excluded[] = $owner_id;
					continue;
				}
				if ( array_intersect( $field_ids, array_map( 'intval', $hidden ) ) ) {
					$excluded[] = $owner_id;
				}
			}
			return $excluded;
		}

		$hidden_by_owner = IARF_Profile_Visibility::hidden_fields( $candidate_owner_ids, (int) $viewer_id );
		foreach ( $candidate_owner_ids as $owner_id ) {
			if ( $owner_id < 1 ) continue;
			if ( $unknown_field ) {
				$excluded[] = $owner_id;
				continue;
			}

			$hidden = $hidden_by_owner[ $owner_id ] ?? null;
			if ( ! is_array( $hidden ) ) {
				$excluded[] = $owner_id;
				continue;
			}

			if ( array_intersect( $field_ids, array_map( 'intval', $hidden ) ) ) {
				$excluded[] = $owner_id;
			}
		}

		return $excluded;
	}

	/** Collect numeric IDs and resolvable field names from any native query tree. */
	private function collect_member_xprofile_query_fields( $query, &$field_ids, &$unknown_field ) {
		if ( ! is_array( $query ) ) return;

		if ( array_key_exists( 'field', $query ) ) {
			$field = $query['field'];
			if ( is_numeric( $field ) && (int) $field > 0 ) {
				$field_ids[] = (int) $field;
			} elseif ( is_string( $field ) && '' !== trim( $field ) && function_exists( 'iarf_get_xprofile_field_id' ) ) {
				$field_id = (int) iarf_get_xprofile_field_id( $field );
				if ( $field_id > 0 ) $field_ids[] = $field_id;
				else $unknown_field = true;
			} else {
				$unknown_field = true;
			}
		} elseif ( array_key_exists( 'value', $query ) ) {
			// A value-only clause can match any profile field, including hidden ones.
			$unknown_field = true;
		}

		foreach ( $query as $key => $clause ) {
			if ( 'field' === $key || 'relation' === $key ) continue;
			if ( is_array( $clause ) ) {
				$this->collect_member_xprofile_query_fields( $clause, $field_ids, $unknown_field );
			}
		}
	}

	/** Return a map of all site user IDs, or false when the query cannot run. */
	private function member_xprofile_all_user_ids() {
		if ( ! class_exists( 'WP_User_Query' ) ) return false;
		$query = new WP_User_Query( [
			'fields'      => 'ID',
			'number'      => -1,
			'count_total' => false,
			'cache_results' => false,
		] );
		if ( '' !== (string) $GLOBALS['wpdb']->last_error ) return false;
		$ids = [];
		foreach ( (array) $query->get_results() as $candidate ) {
			$id = is_object( $candidate ) ? (int) ( $candidate->ID ?? 0 ) : (int) $candidate;
			if ( $id > 0 ) $ids[ $id ] = true;
		}
		return $ids;
	}

	/** Redact all raw and rendered values in the native REST xprofile payload. */
	public function redact_member_xprofile_projection( &$data, $user_id, $viewer_id, &$hidden_field_ids = null ) {
		$user_id = (int) $user_id;
		$viewer_id = (int) $viewer_id;
		$trusted = $viewer_id === $user_id || (
			$viewer_id > 0
			&& function_exists( 'iarf_user_is_site_administrator' )
			&& iarf_user_is_site_administrator( $viewer_id )
		);
		if ( $trusted || ! isset( $data['xprofile'] ) ) return;
		if ( ! is_array( $data['xprofile'] ) ) {
			unset( $data['xprofile'] );
			return;
		}
		if ( ! isset( $data['xprofile']['groups'] ) ) return;

		$has_hidden_api = function_exists( 'bp_xprofile_get_hidden_fields_for_user' );
		if ( $has_hidden_api ) {
			$hidden_field_ids = bp_xprofile_get_hidden_fields_for_user( $user_id, $viewer_id );
			if ( ! is_array( $hidden_field_ids ) ) $hidden_field_ids = false;
		}
		$hidden_lookup = is_array( $hidden_field_ids )
			? array_fill_keys( array_map( 'intval', $hidden_field_ids ), true )
			: [];

		if ( ! is_array( $data['xprofile']['groups'] ) ) {
			$data['xprofile']['groups'] = [];
			return;
		}

		foreach ( $data['xprofile']['groups'] as $group_key => &$group ) {
			if ( ! is_array( $group ) ) {
				unset( $data['xprofile']['groups'][ $group_key ] );
				continue;
			}
			if ( ! isset( $group['fields'] ) ) continue;
			if ( ! is_array( $group['fields'] ) ) {
				$group['fields'] = [];
				continue;
			}

			foreach ( $group['fields'] as $field_key => $field ) {
				$field_id = is_array( $field ) && isset( $field['id'] ) && is_numeric( $field['id'] )
					? (int) $field['id']
					: 0;
				if ( $field_id < 1 || ! is_numeric( $field_key ) || (int) $field_key !== $field_id ) {
					unset( $group['fields'][ $field_key ] );
					continue;
				}

				if ( $has_hidden_api ) {
					if ( ! is_array( $hidden_field_ids ) || isset( $hidden_lookup[ $field_id ] ) ) {
						unset( $group['fields'][ $field_key ] );
					}
				} elseif (
					! function_exists( 'xprofile_get_field_visibility_level' )
					|| 'public' !== xprofile_get_field_visibility_level( $field_id, $user_id )
				) {
					unset( $group['fields'][ $field_key ] );
				}
			}
		}
		unset( $group );
	}

	private function member_profile_field_map() {
		return [
			'country'      => iarf_profile_field_aliases( 'country' ),
			'chapter'      => iarf_profile_field_aliases( 'chapter' ),
			'organisation' => iarf_profile_field_aliases( 'organisation' ),
			'organization' => iarf_profile_field_aliases( 'organization' ),
			'function'     => iarf_profile_field_aliases( 'function' ),
		];
	}

	private function resolve_member_profile_field( $names, $role ) {
		$names = is_array( $names ) ? $names : [];
		$role = is_string( $role ) ? $role : '';
		$semantic_fields = function_exists( 'iarf_get_profile_semantic_fields' )
			? iarf_get_profile_semantic_fields()
			: [ 'managed' => false, 'fields' => [], 'catalogue_revision' => null ];
		$cache_key = serialize( [ $role, $names, $semantic_fields['catalogue_revision'], $semantic_fields['managed'] ] );
		if ( array_key_exists( $cache_key, $this->member_profile_field_cache ) ) {
			$field_id = $this->member_profile_field_cache[ $cache_key ];
		} else {
			if ( function_exists( 'iarf_get_profile_field_id' ) ) {
				$field_id = (int) iarf_get_profile_field_id( $role, $names );
			} elseif ( function_exists( 'iarf_get_xprofile_field_id' ) ) {
				$field_id = (int) iarf_get_xprofile_field_id( $names );
			} else {
				$field_id = 0;
			}

			// Keep the cached value independent of the current viewer so an
			// administrator can use a Native member-type-restricted field.
			$this->member_profile_field_cache[ $cache_key ] = $field_id > 0 ? $field_id : 0;
		}

		if ( $field_id > 0 && ! empty( $semantic_fields['managed'] ) ) {
			$viewer_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			$viewer_is_admin = $viewer_id > 0 && (
				( function_exists( 'iarf_user_is_site_administrator' ) && iarf_user_is_site_administrator( $viewer_id ) )
				|| ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) )
			);
			$field = $semantic_fields['fields'][ $role ] ?? null;
			$member_types = is_array( $field ) ? ( $field['member_types'] ?? null ) : null;
			if ( ! $viewer_is_admin && ( ! is_array( $member_types ) || ! array_is_list( $member_types ) || [] !== $member_types ) ) {
				$field_id = 0;
			}
		}

		// An unresolved semantic field is authoritative. Never return a label
		// that BuddyPress could reinterpret as a different field.
		return $field_id > 0 ? $field_id : 0;
	}

	/**
	 * Return the caller's input together with the canonical English names of the countries it names, and their codes
	 * where a name was given, so that stored profile names and ISO codes find each other. The names come from the ISO
	 * table that the Network ships, and a site may add or replace entries through the iarf_member_country_data filter.
	 * A site list that must come first answers that filter at priority 1, ahead of its other callbacks.
	 */
	private function member_country_values( $countries ) {
		$country_data = IARF_Country_Codes::table();
		// Filters the country data that member queries use.
		$country_data = (array) apply_filters( 'iarf_member_country_data', $country_data );
		$values = [];
		foreach ( $countries as $country ) {
			$country = trim( (string) $country );
			if ( '' === $country ) continue;
			$values[] = $country;

			$code = strtoupper( $country );
			if ( isset( $country_data[ $code ]['name'] ) ) {
				$values[] = (string) $country_data[ $code ]['name'];
				continue;
			}
			foreach ( $country_data as $candidate_code => $candidate ) {
				$name = isset( $candidate['name'] ) ? (string) $candidate['name'] : '';
				if ( $name && 0 === strcasecmp( $name, $country ) ) {
					$values[] = $name;
					$values[] = (string) $candidate_code;
					break;
				}
			}
		}
		return array_values( array_unique( array_filter( $values, 'strlen' ) ) );
	}
}
