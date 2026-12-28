<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-visibility.php';

/**
 * The biography that public pages may print for a member.
 *
 * Course and event pages are open to visitors, so they print what a visitor may
 * read on the profile, whoever is looking. WordPress's own author biography,
 * which themes, archives and public posts print, follows the same choice.
 */
final class IARF_Profile_Public_Biography {
	private const ROLE = 'bio';
	/** Field names used before sites could say which field holds the biography. */
	private const NAMES = [ 'Bio', 'Biography', 'Bio (required)', 'About Me', 'Biographical Info', 'About' ];
	private const LEVEL_META_KEY = 'bp_xprofile_visibility_levels';

	/** @var array<int, array{member:int, bio:string}|null> Library authors read so far, null when there is no record. */
	private static array $authors = [];
	private static ?int $unbound_field_id = null;

	public static function register_hooks(): void {
		add_filter( 'get_the_author_description', [ self::class, 'filter_author_description' ], 10, 2 );
		add_filter( 'rest_prepare_user', [ self::class, 'filter_rest_user' ], 10, 2 );
		add_filter( 'profile_field_on_public_pages', [ self::class, 'is_printed' ], 10, 2 );
		foreach ( [ 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ] as $hook ) {
			add_action( $hook, [ self::class, 'member_meta_changed' ], 10, 3 );
		}
		foreach ( [ 'xprofile_fields_saved_field', 'xprofile_fields_deleted_field', 'updated_xprofile_field_meta', 'added_xprofile_field_meta', 'deleted_xprofile_field_meta' ] as $hook ) {
			add_action( $hook, [ self::class, 'fields_changed' ], 10, 0 );
		}
	}

	/** A site that has not said which field is the biography still has one printed. */
	public static function is_printed( bool $printed, int $field_id ): bool {
		return $printed || $field_id === self::field_id();
	}

	/** @param mixed $meta_id @param mixed $user_id @param mixed $meta_key */
	public static function member_meta_changed( $meta_id, $user_id, $meta_key ): void {
		if ( self::LEVEL_META_KEY === $meta_key ) self::forget_public_events();
	}

	public static function fields_changed(): void {
		self::$unbound_field_id = null;
		self::forget_public_events();
	}

	public static function for_user( int $user_id ): string {
		$field_id = self::field_id();
		// The WordPress biography is no substitute for one that is hidden, or may be.
		if ( $user_id <= 0 || self::is_hidden( $user_id, $field_id ) ) return '';

		$value = $field_id > 0 ? (string) xprofile_get_field_data( $field_id, $user_id, 'comma' ) : '';
		return '' !== $value ? $value : (string) get_the_author_meta( 'description', $user_id );
	}

	/** @param mixed $description @param mixed $user_id @return mixed */
	public static function filter_author_description( $description, $user_id ) {
		return '' !== (string) $description && self::is_hidden( (int) $user_id, self::field_id() ) ? '' : $description;
	}

	/** Public posts can be asked for with their author embedded. */
	public static function filter_rest_user( WP_REST_Response $response, WP_User $user ): WP_REST_Response {
		$data = $response->get_data();
		if ( empty( $data['description'] ) || current_user_can( 'edit_user', $user->ID ) ) return $response;
		$data['description'] = self::filter_author_description( $data['description'], $user->ID );
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Replace the biographies in stored contributor rows by what may be shown now.
	 *
	 * Published courses and synced events keep a copy that does not say where its
	 * text came from. It is trusted only for a hand-entered person, or when the
	 * copy and the author's record agree that the author is not a member.
	 *
	 * @param array<int|string, mixed> $rows Stored contributor rows.
	 * @return array<int|string, mixed>
	 */
	public static function refresh( array $rows ): array {
		self::prime( $rows );
		foreach ( $rows as $index => $row ) {
			if ( ! is_array( $row ) ) continue;
			$author_id = (int) ( $row['library_author_id'] ?? 0 );
			$type = $row['author_type'] ?? null;
			$author = self::$authors[ $author_id ] ?? null;
			if ( 'network' !== $type && $author_id <= 0 ) continue;
			if ( null !== $type && 'network' !== $type && 0 === ( $author['member'] ?? 0 ) ) continue;

			// Merging two authors removes one record, but the copy still knows its member.
			$author ??= [ 'member' => (int) ( $row['network_user_id'] ?? 0 ), 'bio' => '' ];
			$bio = $author['member'] > 0 ? self::for_user( $author['member'] ) : $author['bio'];
			$rows[ $index ]['bio'] = wp_kses_post( $bio );
		}
		return $rows;
	}

	/**
	 * The same for several lists of rows, such as contributors and organisers.
	 *
	 * @param array<int|string, mixed> $lists Lists of stored contributor rows.
	 * @return array<int|string, mixed>
	 */
	public static function refresh_lists( array $lists ): array {
		self::prime( array_merge( [], ...array_values( array_filter( $lists, 'is_array' ) ) ) );
		return array_map( static fn( $rows ) => is_array( $rows ) ? self::refresh( $rows ) : $rows, $lists );
	}

	/**
	 * Read the authors behind many stored rows in one query.
	 *
	 * @param array<int|string, mixed> $rows Stored contributor rows.
	 */
	public static function prime( array $rows ): void {
		global $wpdb;
		$missing = [];
		foreach ( $rows as $row ) {
			$author_id = is_array( $row ) ? (int) ( $row['library_author_id'] ?? 0 ) : 0;
			if ( $author_id > 0 && ! array_key_exists( $author_id, self::$authors ) ) $missing[ $author_id ] = null;
		}
		if ( [] === $missing ) return;

		$placeholders = implode( ',', array_fill( 0, count( $missing ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fixed table and generated placeholders.
		$records = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, author_type, network_user_id, override_bio, bio FROM {$wpdb->prefix}free_library_authors WHERE id IN ({$placeholders})",
			array_keys( $missing )
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		foreach ( (array) $records as $record ) {
			$from_profile = 'network' === $record->author_type && empty( $record->override_bio );
			$missing[ (int) $record->id ] = [
				'member' => $from_profile ? (int) $record->network_user_id : 0,
				'bio'    => (string) $record->bio,
			];
		}
		self::$authors += $missing;
	}

	private static function is_hidden( int $user_id, ?int $field_id ): bool {
		if ( null === $field_id ) return true;
		$hidden = IARF_Profile_Visibility::hidden_fields_as( [ $user_id ], IARF_Profile_Visibility::VISITOR )[ $user_id ] ?? null;
		return null === $hidden || in_array( $field_id, $hidden, true );
	}

	/** @return int|null The biography field, 0 when the site has none, null when that cannot be read. */
	private static function field_id(): ?int {
		// Members' choices stay stored when BuddyPress's profile fields are switched off, but cannot be read.
		if ( ! function_exists( 'xprofile_get_field_data' ) ) return null;
		$roles = iarf_get_profile_semantic_fields();
		if ( $roles['managed'] && null === $roles['catalogue_revision'] ) return null;
		return $roles['fields'][ self::ROLE ]['source']['field_id'] ?? self::unbound_field_id();
	}

	/** On a site that has not said which field it is: BuddyPress's own biography field, or a familiar name. */
	private static function unbound_field_id(): ?int {
		if ( null !== self::$unbound_field_id ) return self::$unbound_field_id;
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( self::NAMES ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Generated placeholders.
		$field_id = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM %i WHERE parent_id = 0 AND ( type = 'wp-biography' OR name IN ({$placeholders}) ) ORDER BY type = 'wp-biography' DESC, id LIMIT 1",
			array_merge( [ buddypress()->profile->table_name_fields ], self::NAMES )
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( '' !== $wpdb->last_error ) return null;
		return self::$unbound_field_id = (int) $field_id;
	}

	/** Public event answers are kept for a few minutes and contain biographies. */
	private static function forget_public_events(): void {
		if ( function_exists( 'iarf_cal_bump_public_cache_version' ) ) iarf_cal_bump_public_cache_version();
	}
}
