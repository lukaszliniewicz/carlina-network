<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Takes the metadata out of pictures stored before the picture step existed. A stored original that a
 * copy would change is written again under the next generation, its record is pointed at the new file,
 * and only then is the old file removed. Anything that fails leaves the old file and its record as they
 * were. Nothing is written unless the caller asks for it.
 */
final class IARF_Media_Original_Cleanup {
	const PICTURE_MIMES = [ 'image/jpeg', 'image/png', 'image/webp' ];
	const BATCH_SIZE = 50;
	/** What a row says about its file. */
	private const FILE_FIELDS = [ 'storage_driver' => true, 'storage_key' => true, 'encryption_key_id' => true, 'bytes' => true, 'checksum_sha256' => true, 'source_generation' => true ];

	/**
	 * @return array<string,int>|WP_Error
	 */
	public static function run( bool $apply ): array|WP_Error {
		$stats = [
			'checked'     => 0,
			'clean'       => 0,
			'skipped'     => 0,
			'error'       => 0,
			'pending'     => 0,
			'stripped'    => 0,
			'failed'      => 0,
			'bytes_before' => 0,
			'bytes_after'  => 0,
		];
		$after_id = 0;
		while ( true ) {
			$objects = IARF_Media_Registry::ready_objects_by_mime( $after_id, self::BATCH_SIZE, self::PICTURE_MIMES );
			if ( null === $objects ) {
				return new WP_Error( 'media_registry_unreadable', 'The media registry could not be read.' );
			}
			if ( [] === $objects ) {
				break;
			}
			foreach ( $objects as $object ) {
				$after_id = (int) $object['id'];
				$result = self::strip_object( $object, $apply );
				$stats['checked']++;
				$stats[ $result['outcome'] ]++;
				if ( in_array( $result['outcome'], [ 'pending', 'stripped', 'failed' ], true ) ) {
					$stats['bytes_before'] += $result['before'];
					$stats['bytes_after'] += $result['after'];
				}
			}
		}
		return $stats;
	}

	/**
	 * @return array{outcome:string,before:int,after:int}
	 */
	private static function strip_object( array $object, bool $apply ): array {
		$none = [ 'before' => 0, 'after' => 0 ];
		$driver = IARF_Media_Storage_Manager::driver( (string) $object['storage_driver'] );
		if ( is_wp_error( $driver ) ) {
			return [ 'outcome' => 'error' ] + $none;
		}
		$local = $driver->materialize( (string) $object['storage_key'] );
		if ( is_wp_error( $local ) || ! is_array( $local ) || ! is_file( (string) ( $local['path'] ?? '' ) ) ) {
			return [ 'outcome' => 'error' ] + $none;
		}
		$original = (string) $local['path'];
		try {
			$picture = IARF_Media_Picture_Copy::prepare( $original );
			if ( is_wp_error( $picture ) ) {
				return [ 'outcome' => 'error' ] + $none;
			}
			if ( $picture->path() === $original ) {
				return [ 'outcome' => 'skipped' ] + $none;
			}
			if ( hash_file( 'sha256', $picture->path() ) === hash_file( 'sha256', $original ) ) {
				return [ 'outcome' => 'clean' ] + $none;
			}
			$sizes = [ 'before' => (int) filesize( $original ), 'after' => (int) filesize( $picture->path() ) ];
			if ( ! $apply ) {
				return [ 'outcome' => 'pending' ] + $sizes;
			}
			$replaced = self::replace_original( $object, $driver, $picture->path() );
			return [ 'outcome' => $replaced ? 'stripped' : 'failed' ] + $sizes;
		} finally {
			if ( ! empty( $local['cleanup'] ) ) {
				wp_delete_file( $original );
			}
		}
	}

	private static function replace_original( array $object, object $driver, string $clean ): bool {
		$target = IARF_Media_Storage_Manager::preferred_driver();
		if ( is_wp_error( $target ) ) {
			return false;
		}
		$generation = max( 1, (int) ( $object['source_generation'] ?? 1 ) ) + 1;
		$key = IARF_Media_Storage_Manager::object_key( (string) $object['uuid'], 'original', $generation );
		if ( '' === $key ) {
			return false;
		}
		$variants = IARF_Media_Registry::variants_of_generation( (int) $object['id'], $generation - 1 );
		if ( null === $variants ) {
			return false;
		}
		$checksum = (string) hash_file( 'sha256', $clean );
		$bytes = (int) filesize( $clean );
		$stored = $target->put( $key, $clean );
		if ( is_wp_error( $stored ) || ! is_array( $stored ) ) {
			return false;
		}
		$stored_key = (string) ( $stored['storage_key'] ?? $key );
		if ( ! hash_equals( $checksum, (string) ( $stored['checksum_sha256'] ?? '' ) ) || $bytes !== (int) ( $stored['bytes'] ?? -1 ) ) {
			$target->delete( $stored_key );
			return false;
		}
		$updated = IARF_Media_Registry::update_object( (int) $object['id'], [
			'bytes'             => $bytes,
			'checksum_sha256'   => $checksum,
			'storage_driver'    => (string) ( $stored['driver'] ?? $target->id() ),
			'storage_key'       => $stored_key,
			'encryption_key_id' => (string) ( $stored['encryption_key_id'] ?? '' ),
			'source_generation' => $generation,
		] );
		if ( is_wp_error( $updated ) ) {
			$target->delete( $stored_key );
			return false;
		}
		if ( ! is_array( $updated ) || ! self::carry_variants( $variants, $object, $updated, $clean ) ) {
			if ( self::restore( $object, $variants ) ) {
				$target->delete( $stored_key );
			} else {
				error_log( 'iarf-network: a media original could not be put back after a failed clean-up of object ' . (int) $object['id'] . '; both files were kept.' );
			}
			return false;
		}
		if ( ! $driver->delete( (string) $object['storage_key'] ) ) {
			error_log( 'iarf-network: a stripped media original could not remove its previous file for object ' . (int) $object['id'] . '.' );
		}
		return true;
	}

	/**
	 * The smaller versions show the same picture, so those made from the old original stay valid under the new
	 * generation. A version that is the original's own file, as the full profile picture is, moves to the new file.
	 */
	private static function carry_variants( array $variants, array $before, array $after, string $clean ): bool {
		$size = getimagesize( $clean );
		foreach ( $variants as $variant ) {
			$fields = [ 'source_generation' => (int) $after['source_generation'] ];
			if ( (string) $variant['storage_key'] === (string) $before['storage_key'] && (string) $variant['storage_driver'] === (string) $before['storage_driver'] ) {
				$fields = array_intersect_key( $after, self::FILE_FIELDS );
				if ( is_array( $size ) ) {
					$fields['width'] = $size[0];
					$fields['height'] = $size[1];
				}
			}
			if ( is_wp_error( IARF_Media_Registry::upsert_variant( (int) $before['id'], (string) $variant['profile'], $fields ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** Puts the old record and the versions made from it back as they were. False when a row could not be written. */
	private static function restore( array $before, array $variants ): bool {
		if ( is_wp_error( IARF_Media_Registry::update_object( (int) $before['id'], array_intersect_key( $before, self::FILE_FIELDS ) ) ) ) {
			return false;
		}
		$restored = true;
		foreach ( $variants as $variant ) {
			$fields = array_intersect_key( $variant, self::FILE_FIELDS + [ 'width' => true, 'height' => true ] );
			$restored = ! is_wp_error( IARF_Media_Registry::upsert_variant( (int) $before['id'], (string) $variant['profile'], $fields ) ) && $restored;
		}
		return $restored;
	}
}
