<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One rule for which of a member's profile fields a viewer may not see.
 *
 * A failed read maps each requested owner to null, meaning every field except
 * the name field is hidden.
 */
final class IARF_Profile_Visibility {
	public const OWNER = 'owner';
	public const ADMINISTRATOR = 'administrator';
	public const FRIEND = 'friend';
	public const MEMBER = 'member';
	public const VISITOR = 'visitor';

	private const LEVEL_META_KEY = 'bp_xprofile_visibility_levels';
	private const LEVELS = [ 'public', 'loggedin', 'friends', 'adminsonly' ];
	private const STRICTNESS = [ 'public' => 0, 'loggedin' => 1, 'friends' => 2, 'adminsonly' => 3 ];
	private const PUBLIC_ROLES = [ 'bio' ];
	/** @var array<int, array{default:string, allow_custom:string}>|null */
	private static ?array $fields = null;

	public static function register_hooks(): void {
		// First of all, because it replaces BuddyPress's answer: what other plugins hide is added after it.
		add_filter( 'bp_xprofile_get_hidden_fields_for_user', [ self::class, 'filter_hidden_fields' ], PHP_INT_MIN, 3 );
		add_filter( 'bp_rest_xprofile_fields_prepare_value', [ self::class, 'withhold_levels' ], 10, 2 );
		add_filter( 'bp_rest_xprofile_field_groups_prepare_value', [ self::class, 'withhold_levels' ], 10, 2 );
		$forget = static function (): void {
			self::$fields = null;
		};
		add_action( 'xprofile_fields_saved_field', $forget );
		add_action( 'xprofile_fields_deleted_field', $forget );
	}

	public static function relationship( int $owner_id, int $viewer_id ): string {
		if ( $viewer_id <= 0 ) return self::VISITOR;
		if ( $owner_id > 0 && $viewer_id === $owner_id ) return self::OWNER;
		if ( iarf_user_is_site_administrator( $viewer_id ) ) return self::ADMINISTRATOR;
		if ( self::friends_active() && in_array( $owner_id, self::friend_ids( $viewer_id ), true ) ) return self::FRIEND;
		return self::MEMBER;
	}

	/** @param int[] $owner_ids @return array<int, int[]|null> */
	public static function hidden_fields_as( array $owner_ids, string $relationship ): array {
		$owners = self::owners( $owner_ids );
		if ( [] === $owners ) return [];
		if ( self::OWNER === $relationship || self::ADMINISTRATOR === $relationship ) return array_fill_keys( $owners, [] );
		if ( ! in_array( $relationship, [ self::FRIEND, self::MEMBER, self::VISITOR ], true ) ) $relationship = self::VISITOR;
		return self::hidden_for_relationships( $owners, array_fill_keys( $owners, $relationship ) );
	}

	/** @param int[] $owner_ids @return array<int, int[]|null> */
	public static function hidden_fields( array $owner_ids, int $viewer_id ): array {
		$owners = self::owners( $owner_ids );
		if ( [] === $owners ) return [];
		$viewer_id = max( 0, $viewer_id );
		$administrator = $viewer_id > 0 && iarf_user_is_site_administrator( $viewer_id );
		$friends_active = $viewer_id > 0 && ! $administrator && self::friends_active();
		$friends = $friends_active ? self::friend_ids( $viewer_id ) : [];
		$relationships = [];
		foreach ( $owners as $owner_id ) {
			if ( $viewer_id <= 0 ) $relationships[ $owner_id ] = self::VISITOR;
			elseif ( $owner_id === $viewer_id ) $relationships[ $owner_id ] = self::OWNER;
			elseif ( $administrator ) $relationships[ $owner_id ] = self::ADMINISTRATOR;
			elseif ( $friends_active && in_array( $owner_id, $friends, true ) ) $relationships[ $owner_id ] = self::FRIEND;
			else $relationships[ $owner_id ] = self::MEMBER;
		}
		return self::hidden_for_relationships( $owners, $relationships );
	}

	public static function level( int $owner_id, int $field_id ): string {
		$fields = self::fields();
		if ( null === $fields || ! isset( $fields[ $field_id ] ) ) return '';
		$levels = self::levels( [ $owner_id ] );
		if ( null === ( $levels[ $owner_id ] ?? null ) ) return '';
		return self::effective_level( $field_id, $fields[ $field_id ], $levels[ $owner_id ] );
	}

	/**
	 * The stored visibility levels for one member, or null when they cannot be read.
	 *
	 * @return array<int, string>|null
	 */
	public static function stored_levels( int $owner_id ): ?array {
		if ( $owner_id <= 0 ) return null;
		try {
			$levels = self::levels( [ $owner_id ] );
		} catch ( Throwable $error ) {
			return null;
		}
		return $levels[ $owner_id ] ?? null;
	}

	public static function strictness( string $level ): ?int {
		return self::STRICTNESS[ $level ] ?? null;
	}

	/**
	 * A field's default level and whether members may choose their own.
	 *
	 * BuddyPress fixes the fields that WordPress stores at "everyone", because it cannot hide
	 * them elsewhere. This plugin hides the biography everywhere, so its stored settings count.
	 *
	 * @return array{default_visibility:mixed, allow_custom_visibility:mixed}
	 */
	public static function settings( object $field ): array {
		$type = (string) ( $field->type ?? '' );
		if ( 'wp-biography' === $type ) {
			$default = self::meta_value( (int) $field->id, 'default_visibility' );
			$custom = self::meta_value( (int) $field->id, 'allow_custom_visibility' );
			return [
				'default_visibility' => in_array( $default, self::LEVELS, true ) ? $default : 'public',
				'allow_custom_visibility' => in_array( $custom, [ 'allowed', 'disabled' ], true ) ? $custom : 'disabled',
			];
		}
		if ( true === $field->field_type_supports( 'allow_custom_visibility' ) ) {
			return [
				'default_visibility' => $field->get_default_visibility(),
				'allow_custom_visibility' => $field->get_allow_custom_visibility(),
			];
		}
		return [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ];
	}

	private static function meta_value( int $field_id, string $key ): string {
		$value = bp_xprofile_get_meta( $field_id, 'field', $key );
		return is_string( $value ) ? strtolower( trim( $value ) ) : '';
	}

	/**
	 * The levels a member can choose for something of theirs that is not a profile field.
	 *
	 * @return list<string>
	 */
	public static function member_choices(): array {
		return self::friends_active() ? [ 'loggedin', 'friends', 'adminsonly' ] : [ 'loggedin', 'adminsonly' ];
	}

	/** Whether a level lets this relationship see what it was set for. */
	public static function shows( string $level, string $relationship ): bool {
		return self::level_visible( $level, $relationship, self::friends_active() );
	}

	/** How many members have a level of their own for a field that differs from its default. */
	public static function stored_choices( int $field_id, string $default ): ?int {
		global $wpdb;
		$patterns = [];
		foreach ( self::LEVELS as $level ) {
			if ( $level === $default ) continue;
			$entry = 'i:' . $field_id . ';s:' . strlen( $level ) . ':"' . $level . '";';
			$patterns[] = '%' . $wpdb->esc_like( $entry ) . '%';
		}
		$where = implode( ' OR ', array_fill( 0, count( $patterns ), 'meta_value LIKE %s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- BuddyPress owns the table name; placeholders are generated above.
		$query = $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s AND ({$where})",
			self::LEVEL_META_KEY,
			...$patterns
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = $wpdb->get_var( $query );
		return '' === $wpdb->last_error && is_numeric( $count ) ? (int) $count : null;
	}

	/**
	 * Visibility metadata for the owner's or an administrator's profile fields.
	 *
	 * Returns null when field settings or stored levels cannot be read.
	 *
	 * @param array<int, string|null> $roles Field ID to configured semantic role.
	 * @return array<int, array{level:string, can_change:bool, choices:list<string>}>|null
	 */
	public static function metadata( array $roles, int $owner_id, int $viewer_id ): ?array {
		try {
			$relationship = self::relationship( $owner_id, $viewer_id );
			if ( self::OWNER !== $relationship && self::ADMINISTRATOR !== $relationship ) return [];
			$fields = self::fields();
			if ( null === $fields ) return null;
			if ( ! function_exists( 'bp_xprofile_fullname_field_id' ) ) return null;
			$name_field_id = (int) bp_xprofile_fullname_field_id();
			if ( $name_field_id < 1 ) return null;
			$levels = self::levels( [ $owner_id ] );
			$owner_levels = $levels[ $owner_id ] ?? null;
			if ( null === $owner_levels ) return null;
			$friends_active = self::friends_active();
			$public_roles = self::public_roles();
			$metadata = [];
			foreach ( $roles as $field_id => $role ) {
				$field_id = (int) $field_id;
				if ( $field_id < 1 || $field_id === $name_field_id || ! isset( $fields[ $field_id ] ) ) continue;
				$settings = $fields[ $field_id ];
				$resolved = self::resolved_level( $field_id, $settings, $owner_levels, $friends_active, $public_roles, $role );
				if ( null === $resolved ) continue;
				$level = $resolved['level'];
				$can_change = self::OWNER === $relationship && 'disabled' !== ( $settings['allow_custom'] ?? 'allowed' );
				$choices = [];
				if ( $can_change ) {
					if ( $resolved['public_printable'] ) $choices[] = 'public';
					$choices[] = 'loggedin';
					if ( $friends_active ) $choices[] = 'friends';
					$choices[] = 'adminsonly';
				}
				$metadata[ $field_id ] = [
					'level'      => $level,
					'can_change' => $can_change,
					'choices'    => $choices,
				];
			}
			return $metadata;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Visibility a newly registered member starts with for each field.
	 *
	 * @param array<int, string|null> $roles Field ID to configured semantic role.
	 * @return array<int, array{level:string, can_change:bool}>|null Null when field settings cannot be read.
	 */
	public static function new_member_visibility( array $roles ): ?array {
		try {
			$fields = self::fields();
			if ( null === $fields ) return null;
			if ( ! function_exists( 'bp_xprofile_fullname_field_id' ) ) return null;
			$name_field_id = (int) bp_xprofile_fullname_field_id();
			if ( $name_field_id < 1 ) return null;
			$friends_active = self::friends_active();
			$public_roles = self::public_roles();
			$visibility = [];
			foreach ( $roles as $field_id => $role ) {
				$field_id = (int) $field_id;
				if ( $field_id < 1 || $field_id === $name_field_id || ! isset( $fields[ $field_id ] ) ) continue;
				$settings = $fields[ $field_id ];
				$resolved = self::resolved_level( $field_id, $settings, [], $friends_active, $public_roles, $role );
				if ( null === $resolved ) continue;
				$visibility[ $field_id ] = [
					'level'      => $resolved['level'],
					'can_change' => 'disabled' !== ( $settings['allow_custom'] ?? 'allowed' ),
				];
			}
			return $visibility;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * The level to store with a new member's answers.
	 *
	 * BuddyPress would store its own default, which for the biography is not the site's.
	 *
	 * @param int[] $field_ids
	 * @return array<int, string>|null Null when field settings cannot be read.
	 */
	public static function default_levels( array $field_ids ): ?array {
		$fields = self::fields();
		return null === $fields ? null : array_map( static fn( array $field ): string => $field['default'], array_intersect_key( $fields, array_flip( $field_ids ) ) );
	}

	/** @return array{level:string, public_printable:bool}|null */
	private static function resolved_level( int $field_id, array $settings, array $levels, bool $friends_active, array $public_roles, $role ): ?array {
		$level = self::effective_level( $field_id, $settings, $levels, $friends_active );
		if ( ! in_array( $level, self::LEVELS, true ) ) return null;
		$public_printable = (bool) apply_filters( 'profile_field_on_public_pages', in_array( $role, $public_roles, true ), $field_id );
		if ( 'public' === $level && ! $public_printable ) $level = 'loggedin';
		return [ 'level' => $level, 'public_printable' => $public_printable ];
	}

	/** @return list<string> */
	private static function public_roles(): array {
		$roles = function_exists( 'apply_filters' ) ? apply_filters( 'profile_public_roles', self::PUBLIC_ROLES ) : self::PUBLIC_ROLES;
		if ( ! is_array( $roles ) ) return [];
		$allowed = [];
		foreach ( $roles as $role ) {
			if ( is_string( $role ) && '' !== $role ) $allowed[ $role ] = true;
		}
		return array_keys( $allowed );
	}

	/**
	 * BuddyPress's own routes tell anyone who asks the level of each field they
	 * can see. Only its owner and administrators have a use for it.
	 */
	public static function withhold_levels( WP_REST_Response $response, WP_REST_Request $request ): WP_REST_Response {
		$viewer_id = get_current_user_id();
		$owner_id = (int) $request->get_param( 'user_id' );
		if ( in_array( self::relationship( $owner_id > 0 ? $owner_id : $viewer_id, $viewer_id ), [ self::OWNER, self::ADMINISTRATOR ], true ) ) return $response;
		$data = $response->get_data();
		unset( $data['visibility_level'] );
		foreach ( is_array( $data['fields'] ?? null ) ? $data['fields'] : [] as $index => $field ) {
			if ( is_array( $field ) ) unset( $data['fields'][ $index ]['visibility_level'] );
		}
		$response->set_data( $data );
		return $response;
	}

	/** @param mixed $hidden @param mixed $displayed_user @param mixed $current_user @return int[] */
	public static function filter_hidden_fields( $hidden, $displayed_user = 0, $current_user = 0 ): array {
		$owner_id = (int) $displayed_user;
		$viewer_id = (int) $current_user;
		if ( $owner_id < 1 ) return array_map( 'intval', (array) $hidden );
		$fields = self::fields();
		if ( null === $fields ) throw new RuntimeException( 'Profile field visibility is unavailable.' );
		$result = self::hidden_fields( [ $owner_id ], $viewer_id );
		$value = $result[ $owner_id ] ?? null;
		if ( is_array( $value ) ) return array_values( array_map( 'intval', $value ) );
		$name_field_id = (int) bp_xprofile_fullname_field_id();
		$ids = array_values( array_filter( array_map( 'intval', array_keys( $fields ) ), static fn( $id ) => $id !== $name_field_id ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	public static function has_other_filter(): bool {
		$hook = 'bp_xprofile_get_hidden_fields_for_user';
		$callbacks = $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [];
		foreach ( $callbacks as $entries ) {
			foreach ( $entries as $entry ) {
				if ( ( $entry['function'] ?? null ) !== [ self::class, 'filter_hidden_fields' ] ) return true;
			}
		}
		return false;
	}

	private static function hidden_for_relationships( array $owner_ids, array $relationships ): array {
		$fields = self::fields();
		if ( null === $fields ) return array_fill_keys( $owner_ids, null );
		$friends_active = self::friends_active();
		$levels = self::levels( $owner_ids );
		$name_field_id = (int) bp_xprofile_fullname_field_id();
		$all_hidden = array_values( array_filter( array_map( 'intval', array_keys( $fields ) ), static fn( $id ) => $id !== $name_field_id ) );
		sort( $all_hidden, SORT_NUMERIC );
		$result = [];
		foreach ( $owner_ids as $owner_id ) {
			$relationship = $relationships[ $owner_id ];
			if ( self::OWNER === $relationship || self::ADMINISTRATOR === $relationship ) {
				$result[ $owner_id ] = [];
				continue;
			}
			if ( null === $levels[ $owner_id ] ) {
				$result[ $owner_id ] = $all_hidden;
				continue;
			}
			$hidden = [];
			foreach ( $fields as $field_id => $settings ) {
				$field_id = (int) $field_id;
				if ( $field_id === $name_field_id ) continue;
				$level = self::effective_level( $field_id, $settings, $levels[ $owner_id ], $friends_active );
				if ( ! self::level_visible( $level, $relationship, $friends_active ) ) $hidden[] = $field_id;
			}
			sort( $hidden, SORT_NUMERIC );
			$result[ $owner_id ] = $hidden;
		}
		return $result;
	}

	/**
	 * Every field with its default level and whether members may choose their own.
	 *
	 * Read directly, because BuddyPress's own list of defaults is cached as
	 * empty when reading it fails. A failure is not remembered.
	 *
	 * @return array<int, array{default:string, allow_custom:string}>|null
	 */
	private static function fields(): ?array {
		if ( null !== self::$fields ) return self::$fields;
		global $wpdb;
		$profile = buddypress()->profile;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- BuddyPress owns the table names.
		$rows = $wpdb->get_results(
			"SELECT f.id, f.type, m.meta_key, m.meta_value FROM {$profile->table_name_fields} f
			LEFT JOIN {$profile->table_name_meta} m ON m.object_id = f.id AND m.object_type = 'field'
				AND m.meta_key IN ( 'default_visibility', 'allow_custom_visibility' )
			WHERE f.parent_id = 0"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// A failed query returns an empty list, which must not read as "nothing is hidden".
		if ( ! $rows || '' !== $wpdb->last_error ) return null;
		$fields = [];
		foreach ( $rows as $row ) {
			$id = (int) $row->id;
			$type = (string) $row->type;
			$fields[ $id ] ??= [
				'default' => 'public',
				'allow_custom' => 'wp-textbox' === $type || 'wp-biography' === $type ? 'disabled' : 'allowed',
			];
			if ( 'wp-textbox' === $type ) continue;
			$value = strtolower( trim( (string) $row->meta_value ) );
			if ( '' === $value ) continue;
			if ( 'wp-biography' === $type ) {
				if ( 'default_visibility' === $row->meta_key && in_array( $value, self::LEVELS, true ) ) $fields[ $id ]['default'] = $value;
				if ( 'allow_custom_visibility' === $row->meta_key && in_array( $value, [ 'allowed', 'disabled' ], true ) ) $fields[ $id ]['allow_custom'] = $value;
				continue;
			}
			$fields[ $id ][ 'default_visibility' === $row->meta_key ? 'default' : 'allow_custom' ] = $value;
		}
		return self::$fields = $fields;
	}

	/** @return array<int, array<int, string>|null> Null for an owner whose levels cannot be read. */
	private static function levels( array $owner_ids ): array {
		$owners = self::owners( $owner_ids );
		update_meta_cache( 'user', $owners );
		$levels = [];
		foreach ( $owners as $owner_id ) {
			$raw = get_user_meta( $owner_id, self::LEVEL_META_KEY, true );
			if ( is_array( $raw ) ) $levels[ $owner_id ] = array_map( static fn( $level ) => strtolower( trim( (string) $level ) ), $raw );
			// Every account has some meta. None at all is how WordPress shows a failed read.
			elseif ( empty( $raw ) && [] !== get_user_meta( $owner_id ) ) $levels[ $owner_id ] = [];
			else $levels[ $owner_id ] = null;
		}
		return $levels;
	}

	private static function friends_active(): bool {
		return (bool) bp_is_active( 'friends' );
	}

	/** @return int[] */
	private static function friend_ids( int $viewer_id ): array {
		return array_values( array_unique( array_map( 'intval', friends_get_friend_user_ids( $viewer_id ) ) ) );
	}

	private static function effective_level( int $field_id, array $settings, array $levels, ?bool $friends_active = null ): string {
		$default = strtolower( trim( (string) ( $settings['default'] ?? 'public' ) ) );
		if ( 'disabled' === ( $settings['allow_custom'] ?? 'allowed' ) ) {
			$level = $default;
		} else {
			$stored = $levels[ $field_id ] ?? null;
			$candidate = is_scalar( $stored ) ? strtolower( trim( (string) $stored ) ) : '';
			$level = in_array( $candidate, self::LEVELS, true ) ? $candidate : $default;
		}
		if ( 'friends' === $level && ! ( $friends_active ?? self::friends_active() ) ) return 'adminsonly';
		return $level;
	}

	private static function level_visible( string $level, string $relationship, bool $friends_active ): bool {
		return self::OWNER === $relationship || self::ADMINISTRATOR === $relationship || match ( $level ) {
			'public' => true,
			'loggedin' => self::FRIEND === $relationship || self::MEMBER === $relationship,
			'friends' => self::FRIEND === $relationship && $friends_active,
			default => false,
		};
	}

	/** @param int[] $owner_ids @return int[] */
	private static function owners( array $owner_ids ): array {
		$owners = [];
		foreach ( $owner_ids as $owner_id ) {
			$owner_id = (int) $owner_id;
			if ( $owner_id > 0 ) $owners[ $owner_id ] = $owner_id;
		}
		return array_values( $owners );
	}
}
