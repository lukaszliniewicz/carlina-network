<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores, serves and removes a member's own cover picture on the private media layer.
 */
final class IARF_Profile_Cover_Picture_Service {
	public const KIND             = 'profile_cover';
	public const REFERENCE_TYPE   = 'profile_cover';
	public const ROLE             = 'cover';
	public const VISIBILITY       = 'members';
	public const UPLOADS_PER_HOUR = 20;

	/**
	 * The picture in the cover shape for one viewer, or null when that viewer may not see it.
	 *
	 * @param array{uuid:string, x:int|float, y:int|float} $stored
	 * @return array{url:string, srcset:string, width:int, height:int, x:int|float, y:int|float}|null
	 */
	public static function present( int $owner_id, array $stored, int $viewer_id ): ?array {
		$object = IARF_Media_Registry::get_object_by_uuid( $stored['uuid'] );
		if ( ! is_array( $object )
			|| ( $object['state'] ?? '' ) !== 'ready'
			|| self::KIND !== ( $object['kind'] ?? '' )
			|| (int) ( $object['owner_user_id'] ?? 0 ) !== $owner_id
		) {
			return null;
		}
		$references = IARF_Media_Registry::get_references( (int) $object['id'] );
		if ( ! IARF_Media_Access_Policy::can_view_object( $object, $references, $viewer_id ) ) {
			return null;
		}
		$variants = [];
		foreach ( array_keys( IARF_Profile_Cover_Image::WIDTHS ) as $profile ) {
			$variant = IARF_Media_Registry::get_variant( (int) $object['id'], $profile );
			if ( ! is_array( $variant )
				|| ( $variant['state'] ?? '' ) !== 'ready'
				|| (int) ( $variant['source_generation'] ?? 0 ) !== (int) ( $object['source_generation'] ?? 1 )
			) {
				return null;
			}
			$url = IARF_Media_Delivery_Service::url_for( $object, $profile, $viewer_id );
			if ( '' === $url ) {
				return null;
			}
			$variants[ $profile ] = [
				'url'    => $url,
				'width'  => (int) $variant['width'],
				'height' => (int) $variant['height'],
			];
		}
		$main = $variants['2400'];
		$by_width = [];
		foreach ( $variants as $variant ) {
			if ( $variant['width'] > 0 && ! isset( $by_width[ $variant['width'] ] ) ) {
				$by_width[ $variant['width'] ] = $variant['url'];
			}
		}
		ksort( $by_width, SORT_NUMERIC );
		$srcset = [];
		foreach ( $by_width as $width => $url ) {
			$srcset[] = $url . ' ' . $width . 'w';
		}
		return [
			'url'    => $main['url'],
			'srcset' => implode( ', ', $srcset ),
			'width'  => (int) $main['width'],
			'height' => (int) $main['height'],
			'x'      => $stored['x'],
			'y'      => $stored['y'],
		];
	}

	/**
	 * Validate, rebuild and store an uploaded picture, then switch the member's cover to it.
	 *
	 * @param array<string, mixed> $file Entry from WP_REST_Request::get_file_params().
	 * @return array{uuid:string, x:int|float, y:int|float}|WP_Error
	 */
	public static function upload( int $owner_id, array $file, mixed $x, mixed $y ): array|WP_Error {
		$position = IARF_Profile_Cover::position( $x, $y );
		if ( is_wp_error( $position ) ) {
			return $position;
		}
		if ( function_exists( 'iarf_rate_limit_current_user' ) ) {
			$limited = iarf_rate_limit_current_user( 'profile_cover_picture', self::UPLOADS_PER_HOUR, HOUR_IN_SECONDS );
			if ( is_wp_error( $limited ) ) {
				return $limited;
			}
		}
		$error = (int) ( $file['error'] ?? UPLOAD_ERR_OK );
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return self::too_large();
		}
		if ( empty( $file['tmp_name'] ) || ! is_string( $file['tmp_name'] ) || UPLOAD_ERR_OK !== $error ) {
			return new WP_Error( 'profile_cover_missing', __( 'Choose a JPEG, PNG or WebP picture to upload.', 'iarf-network' ), [ 'status' => 400 ] );
		}
		$work_dir = IARF_Media_Storage_Manager::prepare_work_dir( 'profile-cover' );
		if ( is_wp_error( $work_dir ) ) {
			return new WP_Error( 'profile_cover_storage_unavailable', __( 'Your cover picture could not be stored. Please try again.', 'iarf-network' ), [ 'status' => 503 ] );
		}
		$built = IARF_Profile_Cover_Image::build( $file['tmp_name'], $work_dir );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		try {
			return self::with_user_lock( $owner_id, static fn() => self::switch_to( $owner_id, $built, $position ) );
		} finally {
			foreach ( $built as $variant ) {
				@unlink( $variant['path'] );
			}
		}
	}

	/** The refusal for a picture over the Network's limit or the server's upload limit, whichever is smaller. */
	public static function too_large(): WP_Error {
		$limit = min( IARF_Profile_Cover_Image::MAX_BYTES, (int) wp_max_upload_size() );
		/* translators: %s: a file size with its unit, such as 2 MB. */
		return new WP_Error( 'profile_cover_too_large', sprintf( __( 'Choose a picture no larger than %s.', 'iarf-network' ), size_format( $limit ) ), [ 'status' => 400 ] );
	}

	/**
	 * @param array<string, array{path:string, width:int, height:int, bytes:int}> $built
	 * @param array{0:int|float, 1:int|float} $position
	 * @return array{uuid:string, x:int|float, y:int|float}|WP_Error
	 */
	private static function switch_to( int $owner_id, array $built, array $position ): array|WP_Error {
		$object = self::store_new_object( $owner_id, $built );
		if ( is_wp_error( $object ) ) {
			return $object;
		}
		$meta = [ 'uuid' => $object['uuid'], 'x' => $position[0], 'y' => $position[1] ];
		update_user_meta( $owner_id, IARF_Profile_Cover::PICTURE_KEY, $meta );
		if ( IARF_Profile_Cover::stored_picture( $owner_id ) !== $meta ) {
			IARF_Media_Object_Removal::remove( (int) $object['id'] );
			return new WP_Error( 'profile_cover_not_saved', __( 'Your cover could not be saved.', 'iarf-network' ), [ 'status' => 500 ] );
		}
		delete_user_meta( $owner_id, IARF_Profile_Cover::META_KEY );
		// An earlier picture that cannot be deleted now is out of reach, and goes with the next change.
		IARF_Media_Object_Removal::remove_owned( $owner_id, [ self::KIND ], (int) $object['id'] );
		return $meta;
	}

	/** @return array{0:bool, 1:bool} Removed, failed. */
	public static function erase_picture( int $owner_id ): array {
		$result = self::with_user_lock( $owner_id, static fn(): array => self::remove_pictures( $owner_id ) );
		return is_wp_error( $result ) ? [ false, true ] : $result;
	}

	/**
	 * Every cover picture of a member, for a caller that holds the lock. The account points at its picture
	 * until the files are gone, so that a failure is not forgotten.
	 *
	 * @return array{0:bool, 1:bool} Removed, failed.
	 */
	public static function remove_pictures( int $owner_id ): array {
		[ $removed, $failed ] = IARF_Media_Object_Removal::remove_owned( $owner_id, [ self::KIND ] );
		if ( $failed || '' === get_user_meta( $owner_id, IARF_Profile_Cover::PICTURE_KEY, true ) ) {
			return [ $removed, $failed ];
		}
		return delete_user_meta( $owner_id, IARF_Profile_Cover::PICTURE_KEY ) ? [ true, false ] : [ $removed, true ];
	}

	/**
	 * Serialise one member's cover changes so two uploads cannot leave two pictures or orphans.
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T|WP_Error
	 */
	public static function with_user_lock( int $user_id, callable $callback ): mixed {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return $callback();
		}
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$name = 'iarf_profile_cover_' . $blog . '_' . $user_id;
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 10 ) );
		if ( '1' !== (string) $locked ) {
			return new WP_Error( 'profile_cover_busy', __( 'Your cover could not be saved. Please try again.', 'iarf-network' ), [ 'status' => 503 ] );
		}
		// What this request read before it had to wait may be out of date.
		wp_cache_delete( $user_id, 'user_meta' );
		try {
			return $callback();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * @param array<string, array{path:string, width:int, height:int, bytes:int}> $profiles
	 * @return array<string, mixed>|WP_Error
	 */
	private static function store_new_object( int $owner_id, array $profiles ): array|WP_Error {
		$driver = IARF_Media_Storage_Manager::preferred_driver();
		if ( is_wp_error( $driver ) ) {
			return new WP_Error( 'profile_cover_storage_unavailable', __( 'Your cover picture could not be stored. Please try again.', 'iarf-network' ), [ 'status' => 503 ] );
		}
		$largest = $profiles['2400'];
		$checksum = hash_file( 'sha256', $largest['path'] );
		$object = IARF_Media_Registry::create_object( [
			'owner_user_id'   => $owner_id,
			'kind'            => self::KIND,
			'original_name'   => 'profile-cover.webp',
			'mime_type'       => 'image/webp',
			'bytes'           => (int) $largest['bytes'],
			'checksum_sha256' => $checksum,
			'state'           => 'copying',
			'metadata'        => [ 'width' => $largest['width'], 'height' => $largest['height'] ],
		] );
		if ( is_wp_error( $object ) ) {
			return new WP_Error( 'profile_cover_storage_failed', __( 'Your cover picture could not be stored. Please try again.', 'iarf-network' ), [ 'status' => 503 ] );
		}
		$stored_keys = [];
		try {
			foreach ( IARF_Profile_Cover_Image::WIDTHS as $profile => $unused ) {
				$variant = $profiles[ $profile ];
				$variant_checksum = hash_file( 'sha256', $variant['path'] );
				$key = IARF_Media_Storage_Manager::object_key( $object['uuid'], $profile, $object['source_generation'] );
				$put = $driver->put( $key, $variant['path'] );
				if ( is_wp_error( $put )
					|| ! hash_equals( $variant_checksum, (string) ( $put['checksum_sha256'] ?? '' ) )
					|| (int) ( $put['bytes'] ?? 0 ) !== (int) $variant['bytes']
				) {
					throw new RuntimeException( 'storage' );
				}
				$stored_keys[] = $key;
				$saved = IARF_Media_Registry::upsert_variant( (int) $object['id'], $profile, [
					'source_generation' => (int) $object['source_generation'],
					'mime_type'         => 'image/webp',
					'width'             => (int) $variant['width'],
					'height'            => (int) $variant['height'],
					'bytes'             => (int) $put['bytes'],
					'checksum_sha256'   => $put['checksum_sha256'],
					'storage_driver'    => $put['driver'],
					'storage_key'       => $put['storage_key'],
					'encryption_key_id' => $put['encryption_key_id'] ?? '',
					'state'             => 'ready',
					'error'             => '',
				] );
				if ( is_wp_error( $saved ) ) {
					throw new RuntimeException( 'variant' );
				}
			}
			$updated = IARF_Media_Registry::update_object( (int) $object['id'], [
				'state'           => 'ready',
				'bytes'           => (int) $largest['bytes'],
				'checksum_sha256' => $checksum,
				'metadata'        => [ 'width' => $largest['width'], 'height' => $largest['height'] ],
			] );
			if ( is_wp_error( $updated ) ) {
				throw new RuntimeException( 'object' );
			}
			$reference = IARF_Media_Registry::upsert_reference( (int) $object['id'], [
				'reference_type' => self::REFERENCE_TYPE,
				'reference_id'   => $owner_id,
				'role'           => self::ROLE,
				'visibility'     => self::VISIBILITY,
				'owner_user_id'  => $owner_id,
			] );
			if ( is_wp_error( $reference ) ) {
				throw new RuntimeException( 'reference' );
			}
			$fresh = IARF_Media_Registry::get_object( (int) $object['id'] );
			if ( ! is_array( $fresh ) ) {
				throw new RuntimeException( 'fresh' );
			}
			return $fresh;
		} catch ( Throwable ) {
			foreach ( $stored_keys as $key ) {
				$driver->delete( $key );
			}
			IARF_Media_Object_Removal::remove( (int) $object['id'] );
			return new WP_Error( 'profile_cover_storage_failed', __( 'Your cover picture could not be stored. Please try again.', 'iarf-network' ), [ 'status' => 503 ] );
		}
	}
}
