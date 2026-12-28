<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Lets the cover and the recommended books of a profile page through, in their known shapes only. */
final class IARF_Profile_Page_Projection {
	private const BOOK_SHAPES = [
		[ 'library_id' => 'is_int', 'why' => 'is_string' ],
		[ 'title' => 'is_string', 'author' => 'is_string', 'url' => 'is_string', 'why' => 'is_string' ],
	];

	/** @param bool $private Whether the reader may know who sees the list: its owner or an administrator. */
	public static function add( array $projected, array $data, bool $private ): array {
		if ( array_key_exists( 'cover', $data ) ) {
			$projected['cover'] = self::cover( $data['cover'] );
		}
		$list = $data['recommended_books'] ?? null;
		if ( ! is_array( $list ) || ! is_array( $list['items'] ?? null ) ) {
			return $projected;
		}
		$items = [];
		foreach ( $list['items'] as $item ) {
			foreach ( self::BOOK_SHAPES as $shape ) {
				$book = self::shaped( $item, $shape );
				if ( null !== $book ) {
					$items[] = $book;
				}
			}
		}
		$projected['recommended_books'] = [ 'items' => $items ];
		$visibility = self::shaped( $list['visibility'] ?? null, [ 'level' => 'is_string', 'can_change' => 'is_bool', 'choices' => 'is_array' ] );
		if ( $private && null !== $visibility ) {
			$projected['recommended_books']['visibility'] = $visibility;
		}
		return $projected;
	}

	private static function cover( mixed $value ): ?array {
		if ( null === $value ) {
			return null;
		}
		$art = self::shaped( $value, [ 'art' => 'is_string' ] );
		if ( null !== $art ) {
			return $art;
		}
		if ( ! is_array( $value ) || count( $value ) !== 1 || ! is_array( $value['picture'] ?? null ) ) {
			return null;
		}
		$number = static fn( mixed $axis ): bool => ( is_int( $axis ) || is_float( $axis ) ) && is_finite( (float) $axis ) && $axis >= 0 && $axis <= 100;
		$size   = static fn( mixed $side ): bool => is_int( $side ) && $side > 0;
		$picture = self::shaped( $value['picture'], [
			'url'    => 'is_string',
			'srcset' => 'is_string',
			'width'  => $size,
			'height' => $size,
			'x'      => $number,
			'y'      => $number,
		] );
		return null === $picture ? null : [ 'picture' => $picture ];
	}

	/** @param array<string, callable> $shape */
	private static function shaped( mixed $value, array $shape ): ?array {
		if ( ! is_array( $value ) || [] !== array_diff_key( $value, $shape ) || [] !== array_diff_key( $shape, $value ) ) {
			return null;
		}
		foreach ( $shape as $key => $is ) {
			if ( ! $is( $value[ $key ] ) ) {
				return null;
			}
		}
		return $value;
	}
}
