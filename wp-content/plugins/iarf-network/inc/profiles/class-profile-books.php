<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-link-values.php';
require_once __DIR__ . '/class-profile-visibility.php';

/**
 * The books a member recommends: a few, in their order, with one visibility level for the list.
 *
 * A Library book is kept as its number only. Whether a reader may see it is for the Library to
 * say, when the reader's browser asks for it. Any other book is what the member says about it.
 */
final class IARF_Profile_Books {
	public const META_KEY  = 'iarf_profile_books';
	public const MOST      = 6;
	public const LONGEST   = [ 'title' => 200, 'author' => 200, 'why' => 160 ];
	private const DEFAULT_LEVEL = 'loggedin';

	public static function available(): bool {
		return class_exists( 'Free_Library' );
	}

	/**
	 * The list as this relationship may see it, or null for "no such section".
	 *
	 * @return array{items:list<array<string,int|string>>, visibility?:array{level:string,can_change:bool,choices:list<string>}}|null
	 */
	public static function read( int $owner_id, string $relationship ): ?array {
		if ( ! self::available() ) {
			return null;
		}
		$stored = self::stored( $owner_id );
		if ( ! IARF_Profile_Visibility::shows( $stored['level'], $relationship ) ) {
			return null;
		}
		$own           = IARF_Profile_Visibility::OWNER === $relationship;
		$administrator = IARF_Profile_Visibility::ADMINISTRATOR === $relationship;
		$answer        = [ 'items' => $stored['items'] ];
		if ( $own || $administrator ) {
			$answer['visibility'] = [
				'level'      => $stored['level'],
				'can_change' => $own,
				'choices'    => $own ? IARF_Profile_Visibility::member_choices() : [],
			];
		}
		return $answer;
	}

	/** @param array<mixed> $items */
	public static function save( int $owner_id, array $items, string $level ): true|WP_Error {
		if ( count( $items ) > self::MOST || ! in_array( $level, IARF_Profile_Visibility::member_choices(), true ) ) {
			return self::refusal( __( 'This list cannot be saved.', 'iarf-network' ) );
		}
		$books = [];
		foreach ( $items as $item ) {
			$book = self::clean( $item );
			if ( is_wp_error( $book ) ) {
				return $book;
			}
			$books[] = $book;
		}
		$list = [ 'level' => $level, 'items' => $books ];
		// Unslashed on the way in by WordPress, so a title with a backslash needs one added.
		update_user_meta( $owner_id, self::META_KEY, wp_slash( $list ) );
		return self::stored( $owner_id ) === $list
			? true
			: new WP_Error( 'profile_books_not_saved', __( 'Your books could not be saved.', 'iarf-network' ), [ 'status' => 500 ] );
	}

	/** @return array{level:string, items:list<array<string,int|string>>} */
	private static function stored( int $owner_id ): array {
		$list = get_user_meta( $owner_id, self::META_KEY, true );
		if ( ! is_array( $list ) || ! is_array( $list['items'] ?? null ) || ! is_string( $list['level'] ?? null ) ) {
			return [ 'level' => self::DEFAULT_LEVEL, 'items' => [] ];
		}
		// Where friendships were switched off later, "my friends" means nobody.
		$level = in_array( $list['level'], IARF_Profile_Visibility::member_choices(), true ) ? $list['level'] : 'adminsonly';
		$items = array_values( $list['items'] );
		foreach ( $items as &$item ) {
			// The page makes a link of it, whoever may have written it.
			if ( '' !== ( $item['url'] ?? '' ) && ! IARF_Profile_Link_Values::stored_value_is_valid( 'link.website', $item['url'] ) ) {
				$item['url'] = '';
			}
		}
		unset( $item );
		return [ 'level' => $level, 'items' => $items ];
	}

	/** @return array<string,int|string>|WP_Error */
	private static function clean( mixed $item ): array|WP_Error {
		if ( ! is_array( $item ) ) {
			return self::refusal( __( 'This list cannot be saved.', 'iarf-network' ) );
		}
		$words = [];
		foreach ( self::LONGEST as $part => $longest ) {
			$text           = $item[ $part ] ?? '';
			$words[ $part ] = is_string( $text ) ? mb_substr( sanitize_text_field( $text ), 0, $longest ) : '';
		}
		if ( isset( $item['library_id'] ) ) {
			return is_int( $item['library_id'] ) && $item['library_id'] > 0
				? [ 'library_id' => $item['library_id'], 'why' => $words['why'] ]
				: self::refusal( __( 'This list cannot be saved.', 'iarf-network' ) );
		}
		if ( '' === $words['title'] ) {
			return self::refusal( __( 'Every book needs a title.', 'iarf-network' ) );
		}
		$url = trim( is_string( $item['url'] ?? null ) ? $item['url'] : '' );
		if ( '' !== $url ) {
			$address = IARF_Profile_Link_Values::clean( 'link.website', $url );
			if ( true !== $address['ok'] ) {
				return self::refusal( IARF_Profile_Link_Values::message( $address['code'] ) );
			}
			$url = $address['value'];
		}
		return [ 'title' => $words['title'], 'author' => $words['author'], 'url' => $url, 'why' => $words['why'] ];
	}

	private static function refusal( string $message ): WP_Error {
		return new WP_Error( 'profile_books_invalid', $message, [ 'status' => 400 ] );
	}
}
