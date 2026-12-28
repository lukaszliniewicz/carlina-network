<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-cover-image.php';

/**
 * The cover a member chose for their profile page: one of the app's drawings or a picture of
 * their own kept on the private media layer. The app draws the member's usual cover when null.
 */
final class IARF_Profile_Cover {
	public const META_KEY    = 'iarf_profile_cover';
	public const PICTURE_KEY = 'iarf_profile_cover_picture';
	public const ART         = '^[a-z][a-z-]{0,31}$';
	private const UUID       = '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D';

	public static function register_hooks(): void {
		add_action( 'delete_user', [ self::class, 'delete_account_cover' ], 10, 1 );
		add_action( 'deleted_user', [ self::class, 'delete_account_cover' ], 10, 1 );
		add_action( 'wpmu_delete_user', [ self::class, 'delete_account_cover' ], 10, 1 );
	}

	public static function delete_account_cover( int $user_id ): void {
		self::erase_picture( $user_id );
		delete_user_meta( $user_id, self::META_KEY );
	}

	/** @return array{art:string}|array{picture:array<string,mixed>}|null */
	public static function read( int $owner_id, int $viewer_id ): ?array {
		$stored = self::stored_picture( $owner_id );
		if ( null !== $stored ) {
			$picture = IARF_Profile_Cover_Picture_Service::present( $owner_id, $stored, $viewer_id );
			return null === $picture ? null : [ 'picture' => $picture ];
		}
		$art = self::stored_art( $owner_id );
		return '' === $art ? null : [ 'art' => $art ];
	}

	public static function choose( int $user_id, string $art ): bool {
		if ( ! self::is_art( $art ) ) {
			return false;
		}
		$row = IARF_Profile_Cover_Picture_Service::with_user_lock( $user_id, static function () use ( $user_id, $art ) {
			[, $failed] = IARF_Profile_Cover_Picture_Service::remove_pictures( $user_id );
			if ( $failed ) {
				return false;
			}
			update_user_meta( $user_id, self::META_KEY, $art );
			return self::stored_art( $user_id ) === $art;
		} );
		return true === $row;
	}

	/** @return true|WP_Error */
	public static function set_position( int $user_id, mixed $x, mixed $y ): true|WP_Error {
		$position = self::position( $x, $y );
		if ( is_wp_error( $position ) ) {
			return $position;
		}
		$result = IARF_Profile_Cover_Picture_Service::with_user_lock( $user_id, static function () use ( $user_id, $position ) {
			$stored = self::stored_picture( $user_id );
			if ( null === $stored ) {
				return new WP_Error( 'profile_cover_no_picture', __( 'Upload a cover picture before choosing its position.', 'iarf-network' ), [ 'status' => 400 ] );
			}
			$meta = [ 'uuid' => $stored['uuid'], 'x' => $position[0], 'y' => $position[1] ];
			update_user_meta( $user_id, self::PICTURE_KEY, $meta );
			if ( self::stored_picture( $user_id ) !== $meta ) {
				return new WP_Error( 'profile_cover_not_saved', __( 'Your cover could not be saved.', 'iarf-network' ), [ 'status' => 500 ] );
			}
			return true;
		} );
		return is_wp_error( $result ) ? $result : true;
	}

	/** @return true|WP_Error */
	public static function reset( int $user_id ): true|WP_Error {
		$result = IARF_Profile_Cover_Picture_Service::with_user_lock( $user_id, static function () use ( $user_id ) {
			[, $failed] = IARF_Profile_Cover_Picture_Service::remove_pictures( $user_id );
			if ( '' !== get_user_meta( $user_id, self::META_KEY, true ) && ! delete_user_meta( $user_id, self::META_KEY ) ) {
				$failed = true;
			}
			return $failed
				? new WP_Error( 'profile_cover_not_removed', __( 'Your cover could not be removed.', 'iarf-network' ), [ 'status' => 500 ] )
				: true;
		} );
		return is_wp_error( $result ) ? $result : true;
	}

	/** @return array{0:bool, 1:bool} Removed, failed. */
	public static function erase_picture( int $owner_id ): array {
		return IARF_Profile_Cover_Picture_Service::erase_picture( $owner_id );
	}

	/** @return array{uuid:string, x:int|float, y:int|float}|null */
	public static function stored_picture( int $owner_id ): ?array {
		$stored = get_user_meta( $owner_id, self::PICTURE_KEY, true );
		if ( ! is_array( $stored ) || ! is_string( $stored['uuid'] ?? null ) ) {
			return null;
		}
		$uuid = strtolower( trim( $stored['uuid'] ) );
		if ( 1 !== preg_match( self::UUID, $uuid ) ) {
			return null;
		}
		$position = self::position( $stored['x'] ?? null, $stored['y'] ?? null );
		if ( is_wp_error( $position ) ) {
			return null;
		}
		return [ 'uuid' => $uuid, 'x' => $position[0], 'y' => $position[1] ];
	}

	/** @return array{0:int|float, 1:int|float}|WP_Error */
	public static function position( mixed $x, mixed $y ): array|WP_Error {
		$axis_x = self::axis( $x );
		$axis_y = self::axis( $y );
		if ( null === $axis_x || null === $axis_y ) {
			return new WP_Error( 'profile_cover_position', __( 'Choose a position between 0 and 100.', 'iarf-network' ), [ 'status' => 400 ] );
		}
		return [ $axis_x, $axis_y ];
	}

	public static function picture_export_item( int $user_id ): ?array {
		$stored = self::stored_picture( $user_id );
		if ( null === $stored ) {
			return null;
		}
		$object = IARF_Media_Registry::get_object_by_uuid( $stored['uuid'] );
		if ( ! is_array( $object ) ) {
			return null;
		}
		$cover = self::read( $user_id, $user_id );
		$picture = is_array( $cover ) ? ( $cover['picture'] ?? null ) : null;
		$url = is_array( $picture ) && is_string( $picture['url'] ?? null ) ? $picture['url'] : '';
		$width = is_array( $picture ) ? (int) ( $picture['width'] ?? 0 ) : 0;
		$height = is_array( $picture ) ? (int) ( $picture['height'] ?? 0 ) : 0;
		return IARF_Personal_Data_Support::item(
			'iarf-network-media',
			iarf_network_name() . ' media',
			'profile-cover-picture-' . $user_id,
			[
				IARF_Personal_Data_Support::datum( __( 'Profile cover picture', 'iarf-network' ), $url ),
				IARF_Personal_Data_Support::datum( __( 'Profile cover picture size', 'iarf-network' ), sprintf( __( '%1$dx%2$d pixels, %3$d bytes', 'iarf-network' ), $width, $height, (int) ( $object['bytes'] ?? 0 ) ) ),
				IARF_Personal_Data_Support::datum( __( 'Profile cover picture date', 'iarf-network' ), (string) ( $object['created_at'] ?? '' ) ),
			]
		);
	}

	private static function stored_art( int $user_id ): string {
		$art = get_user_meta( $user_id, self::META_KEY, true );
		return self::is_art( $art ) ? $art : '';
	}

	private static function axis( mixed $value ): int|float|null {
		if ( null === $value || '' === $value ) {
			return 50;
		}
		if ( is_string( $value ) ) {
			$value = trim( $value );
			if ( '' === $value ) {
				return 50;
			}
		}
		if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
			return null;
		}
		$number = (float) $value;
		if ( ! is_finite( $number ) || $number < 0 || $number > 100 ) {
			return null;
		}
		$number = round( $number, 2 );
		return floor( $number ) === $number ? (int) $number : $number;
	}

	private static function is_art( mixed $art ): bool {
		return is_string( $art ) && 1 === preg_match( '/' . self::ART . '/D', $art );
	}
}
