<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Turns a JPEG, PNG or WebP picture upright and takes out its metadata (EXIF with the position, XMP,
 * IPTC, comments) before it is stored. The colour profile stays.
 *
 * A picture that already stands upright only loses its metadata segments and chunks, so its pixels
 * are not touched. A picture that has to be turned is re-encoded once at high quality, with Imagick
 * when it is available and GD otherwise. Anything else is not a picture this step handles.
 */
final class IARF_Media_Image_Normaliser {
	const JPEG_QUALITY = 95;
	const WEBP_QUALITY = 95;
	/** GD holds the decoded picture in memory, so larger pictures are refused rather than exhausting it. */
	const GD_MAX_PIXELS = 40000000;
	/** Chunks that decide how a PNG is drawn or coloured. Everything else, metadata included, goes. */
	const PNG_KEPT_CHUNKS = [ 'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'bKGD', 'hIST', 'pHYs', 'sPLT', 'cICP', 'mDCv', 'cLLI', 'acTL', 'fcTL', 'fdAT' ];
	/** Chunks that decide how a WebP is drawn or coloured, and its animation. */
	const WEBP_KEPT_CHUNKS = [ 'VP8X', 'ICCP', 'ANIM', 'ANMF', 'ALPH', 'VP8 ', 'VP8L' ];
	/** Turning failures that are about this server, not the picture: it is stored without its metadata instead. */
	const UNTURNABLE_CODES = [ 'image_too_large', 'image_turn_unavailable', 'image_turn_limit' ];

	/**
	 * Writes the normalised picture to $destination, which must not exist yet.
	 *
	 * A picture whose structure cannot be followed is read once more by an image library and written
	 * again; it is refused only if the library cannot read it either. A picture that must be turned but
	 * cannot be here (too large, over the library's limits, animated without support) is stored without
	 * its metadata: a JPEG keeps its orientation in a minimal EXIF block, a PNG or WebP is stored unturned.
	 *
	 * @param string $engine 'auto', 'imagick' or 'gd'. Auto prefers Imagick.
	 * @return array{path:string,mime_type:string,width:int,height:int}|WP_Error|null
	 *         Null when the file is not a JPEG, PNG or WebP picture. Nothing is written then.
	 */
	public static function normalise( string $source, string $destination, string $engine = 'auto' ) {
		$bytes = is_file( $source ) ? file_get_contents( $source ) : false;
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return new WP_Error( 'image_unreadable', 'The picture could not be read.', [ 'status' => 422 ] );
		}
		$format = self::format( $bytes );
		if ( null === $format ) {
			return null;
		}
		$items = self::parse( $format, $bytes );
		if ( null === $items ) {
			$reencoded = self::reencode_unparsed( $format, $bytes, $engine );
			if ( is_wp_error( $reencoded ) ) {
				return $reencoded;
			}
			$items = self::parse( $format, $reencoded );
			if ( null === $items ) {
				return new WP_Error( 'image_turn_failed', 'The picture could not be turned.', [ 'status' => 422 ] );
			}
			return self::store( $destination, $format, self::keep( $format, $items ) );
		}

		$orientation = self::orientation( $format, $items );
		if ( $orientation > 1 ) {
			$turned = self::turn( $format, $bytes, $items, $engine );
			if ( is_wp_error( $turned ) ) {
				if ( ! in_array( $turned->get_error_code(), self::UNTURNABLE_CODES, true ) ) {
					return $turned;
				}
				return self::store(
					$destination,
					$format,
					self::with_orientation_only( $format, self::keep( $format, $items ), $orientation )
				);
			}
			$items = self::parse( $format, $turned );
			if ( null === $items ) {
				return new WP_Error( 'image_turn_failed', 'The picture could not be turned.', [ 'status' => 422 ] );
			}
		}

		return self::store( $destination, $format, self::keep( $format, $items ) );
	}

	/** Writes the cleaned picture to $destination and reads its size back. */
	private static function store( string $destination, string $format, string $clean ) {
		$handle = @fopen( $destination, 'xb' );
		if ( false === $handle ) {
			return new WP_Error( 'image_stage_failed', 'The picture could not be written.', [ 'status' => 503 ] );
		}
		$written = fwrite( $handle, $clean );
		fclose( $handle );
		$size = strlen( $clean ) === $written ? @getimagesize( $destination ) : false;
		if ( ! is_array( $size ) || empty( $size[0] ) || empty( $size[1] ) ) {
			wp_delete_file( $destination );
			return new WP_Error( 'image_unreadable', 'The picture could not be read.', [ 'status' => 422 ] );
		}

		return [
			'path'      => $destination,
			'mime_type' => self::mime_type( $format ),
			'width'     => (int) $size[0],
			'height'    => (int) $size[1],
		];
	}

	/**
	 * A picture whose structure cannot be followed, read by an image library and written again once. Auto and
	 * Imagick try Imagick first, then GD; a library that cannot read the picture passes it on to the other.
	 * Its orientation comes from an EXIF block found by search, or is 1.
	 *
	 * @return string|WP_Error The re-encoded picture, or a refusal when no library reads it.
	 */
	private static function reencode_unparsed( string $format, string $bytes, string $engine ) {
		$orientation = self::unparsed_orientation( $format, $bytes );
		$animated = ( 'webp' === $format && str_contains( $bytes, 'ANIM' ) )
			|| ( 'png' === $format && str_contains( $bytes, 'acTL' ) );
		$libraries = 'gd' === $engine ? [ 'gd', 'imagick' ] : [ 'imagick', 'gd' ];
		foreach ( $libraries as $library ) {
			if ( is_wp_error( self::engine( $library, $format, $animated ) ) ) {
				continue;
			}
			$encoded = 'imagick' === $library
				? self::turn_with_imagick( $format, $bytes, $orientation, '', $animated, false )
				: self::turn_with_gd( $format, $bytes, $orientation, '' );
			if ( ! is_wp_error( $encoded ) && '' !== $encoded ) {
				return $encoded;
			}
		}
		return new WP_Error( 'image_unreadable', 'The picture could not be read.', [ 'status' => 422 ] );
	}

	/** The orientation of a picture whose structure cannot be followed: from an EXIF block found by search, or 1. */
	private static function unparsed_orientation( string $format, string $bytes ): int {
		$found = match ( $format ) {
			'jpeg' => strpos( $bytes, "Exif\0\0" ),
			'png' => strpos( $bytes, 'eXIf' ),
			default => strpos( $bytes, 'EXIF' ),
		};
		if ( false === $found ) {
			return 1;
		}
		$start = match ( $format ) {
			'jpeg' => $found + 6,
			'png' => $found + 4,
			default => $found + 8,
		};
		return self::exif_orientation( (string) substr( $bytes, $start, 65536 ) );
	}

	/**
	 * The stored copy of a picture that could not be turned, with a minimal EXIF block that holds only its
	 * orientation tag. The place and the camera stay out, and the pixels are not touched.
	 */
	private static function with_orientation_only( string $format, string $clean, int $orientation ): string {
		$tiff = 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', 1 )
			. pack( 'vvVv', 0x0112, 3, 1, $orientation ) . "\0\0" . pack( 'V', 0 );
		return match ( $format ) {
			'jpeg' => self::jpeg_with_exif( $clean, "Exif\0\0" . $tiff ),
			'png' => self::png_with_exif( $clean, $tiff ),
			default => self::webp_with_exif( $clean, $tiff ),
		};
	}

	/** The JPEG with its EXIF segment after the header and the JFIF segment, when it has one. */
	private static function jpeg_with_exif( string $jpeg, string $exif ): string {
		$at = 2;
		if ( str_starts_with( substr( $jpeg, 2 ), "\xFF\xE0" ) ) {
			$at = 4 + unpack( 'n', substr( $jpeg, 4, 2 ) )[1];
		}
		return substr( $jpeg, 0, $at ) . "\xFF\xE1" . pack( 'n', 2 + strlen( $exif ) ) . $exif . substr( $jpeg, $at );
	}

	/** The PNG with an eXIf chunk straight after IHDR, the first chunk. */
	private static function png_with_exif( string $png, string $tiff ): string {
		$at = 8 + 12 + (int) unpack( 'N', substr( $png, 8, 4 ) )[1];
		$chunk = pack( 'N', strlen( $tiff ) ) . 'eXIf' . $tiff . pack( 'N', crc32( 'eXIf' . $tiff ) );
		return substr( $png, 0, $at ) . $chunk . substr( $png, $at );
	}

	/** The WebP with an EXIF chunk after its image data, and the EXIF flag set in a VP8X header. */
	private static function webp_with_exif( string $webp, string $tiff ): string {
		$body = substr( $webp, 12 );
		if ( str_starts_with( $body, 'VP8X' ) ) {
			$body[8] = chr( ord( $body[8] ) | 0x08 );
		} else {
			$size = self::header_size( 'webp', $webp );
			if ( null === $size ) {
				return $webp;
			}
			$body = 'VP8X' . pack( 'V', 10 ) . chr( 0x08 ) . "\0\0\0"
				. substr( pack( 'V', $size[0] - 1 ), 0, 3 ) . substr( pack( 'V', $size[1] - 1 ), 0, 3 ) . $body;
		}
		$exif = 'EXIF' . pack( 'V', strlen( $tiff ) ) . $tiff . ( strlen( $tiff ) % 2 ? "\0" : '' );
		return 'RIFF' . pack( 'V', 4 + strlen( $body ) + strlen( $exif ) ) . 'WEBP' . $body . $exif;
	}

	/** Orientation 1 to 8 of a stored picture, read from its EXIF; 1 when it has none. */
	public static function stored_orientation( string $path ): int {
		$bytes = is_file( $path ) ? file_get_contents( $path ) : false;
		$format = is_string( $bytes ) ? self::format( $bytes ) : null;
		$items = null === $format ? null : self::parse( $format, $bytes );
		return null === $items ? 1 : self::orientation( $format, $items );
	}

	/** The MIME type of a file that is a JPEG, PNG or WebP by its content, or null for anything else. */
	public static function picture_mime( string $path ): ?string {
		$head = is_file( $path ) ? file_get_contents( $path, false, null, 0, 12 ) : false;
		$format = is_string( $head ) ? self::format( $head ) : null;
		return null === $format ? null : self::mime_type( $format );
	}

	public static function mime_type( string $format ): string {
		return match ( $format ) {
			'jpeg' => 'image/jpeg',
			'png' => 'image/png',
			default => 'image/webp',
		};
	}

	private static function format( string $bytes ): ?string {
		// Only the start-of-image marker is needed: a damaged first segment must still be taken as a JPEG, so that
		// its metadata is not stored with it.
		if ( str_starts_with( $bytes, "\xFF\xD8" ) ) {
			return 'jpeg';
		}
		if ( str_starts_with( $bytes, "\x89PNG\r\n\x1a\n" ) ) {
			return 'png';
		}
		if ( str_starts_with( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			return 'webp';
		}
		return null;
	}

	/** @return list<array{id:string,raw:string}>|null The file in order, each part with its bytes. */
	private static function parse( string $format, string $bytes ): ?array {
		return match ( $format ) {
			'jpeg' => self::parse_jpeg( $bytes ),
			'png' => self::parse_png( $bytes ),
			default => self::parse_webp( $bytes ),
		};
	}

	/** Segments up to the end of the picture. The entropy-coded data after each SOS is one part. */
	private static function parse_jpeg( string $bytes ): ?array {
		$length = strlen( $bytes );
		$items = [ [ 'id' => 'FFD8', 'raw' => "\xFF\xD8" ] ];
		$pos = 2;
		while ( $pos < $length ) {
			if ( "\xFF" !== $bytes[ $pos ] ) {
				return null;
			}
			$pos++;
			while ( $pos < $length && "\xFF" === $bytes[ $pos ] ) {
				$pos++;
			}
			if ( $pos >= $length ) {
				return null;
			}
			$marker = ord( $bytes[ $pos ] );
			$pos++;
			if ( 0xD9 === $marker ) {
				$items[] = [ 'id' => 'FFD9', 'raw' => "\xFF\xD9" ];
				return $items;
			}
			if ( 0x00 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) || 0x01 === $marker ) {
				return null;
			}
			if ( $pos + 2 > $length ) {
				return null;
			}
			$size = unpack( 'n', substr( $bytes, $pos, 2 ) )[1];
			if ( $size < 2 || $pos + $size > $length ) {
				return null;
			}
			$items[] = [ 'id' => sprintf( 'FF%02X', $marker ), 'raw' => "\xFF" . chr( $marker ) . substr( $bytes, $pos, $size ) ];
			$pos += $size;
			if ( 0xDA === $marker ) {
				$end = self::jpeg_scan_end( $bytes, $pos );
				if ( $end > $pos ) {
					$items[] = [ 'id' => 'SCAN', 'raw' => substr( $bytes, $pos, $end - $pos ) ];
				}
				$pos = $end;
			}
		}
		// The file ends after its entropy-coded data with no end marker. Browsers show such a picture, so it is
		// kept, with the end marker written.
		$last = end( $items );
		if ( is_array( $last ) && in_array( $last['id'], [ 'SCAN', 'FFDA' ], true ) ) {
			$items[] = [ 'id' => 'FFD9', 'raw' => "\xFF\xD9" ];
			return $items;
		}
		return null;
	}

	/** Where the entropy-coded data after an SOS ends: at the next marker, not at a stuffed zero or a restart. */
	private static function jpeg_scan_end( string $bytes, int $pos ): int {
		$length = strlen( $bytes );
		while ( true ) {
			$next = strpos( $bytes, "\xFF", $pos );
			if ( false === $next || $next + 1 >= $length ) {
				return $length;
			}
			$code = ord( $bytes[ $next + 1 ] );
			if ( 0x00 === $code || 0xFF === $code || ( $code >= 0xD0 && $code <= 0xD7 ) ) {
				$pos = $next + 1;
				continue;
			}
			return $next;
		}
	}

	/** @return list<array{id:string,raw:string}>|null Every chunk, from the first after the signature to IEND. */
	private static function parse_png( string $bytes ): ?array {
		$length = strlen( $bytes );
		$items = [];
		$pos = 8;
		while ( $pos + 12 <= $length ) {
			$size = unpack( 'N', substr( $bytes, $pos, 4 ) )[1];
			$type = substr( $bytes, $pos + 4, 4 );
			$end = $pos + 12 + $size;
			if ( $end > $length ) {
				return null;
			}
			// A critical chunk this step does not know could be needed to draw the picture, so it is not dropped.
			if ( 0 === ( ord( $type[0] ) & 0x20 ) && ! in_array( $type, [ 'IHDR', 'PLTE', 'IDAT', 'IEND' ], true ) ) {
				return null;
			}
			$items[] = [ 'id' => $type, 'raw' => substr( $bytes, $pos, $end - $pos ) ];
			$pos = $end;
			if ( 'IEND' === $type ) {
				return $items;
			}
		}
		return null;
	}

	/** @return list<array{id:string,raw:string}>|null Every chunk after the RIFF header. */
	private static function parse_webp( string $bytes ): ?array {
		$riff_size = unpack( 'V', substr( $bytes, 4, 4 ) )[1];
		$end = 8 + $riff_size;
		if ( $riff_size < 4 || $end > strlen( $bytes ) ) {
			return null;
		}
		$items = [];
		$pos = 12;
		while ( $pos + 8 <= $end ) {
			$id = substr( $bytes, $pos, 4 );
			$size = unpack( 'V', substr( $bytes, $pos + 4, 4 ) )[1];
			if ( $pos + 8 + $size > $end ) {
				return null;
			}
			$chunk_end = min( $end, $pos + 8 + $size + ( $size & 1 ) );
			$items[] = [ 'id' => $id, 'raw' => substr( $bytes, $pos, $chunk_end - $pos ) ];
			$pos = $chunk_end;
		}
		return $items;
	}

	/** The picture with only what draws it and colours it: the header rebuilt, the metadata gone. */
	private static function keep( string $format, array $items ): string {
		$kept = [];
		foreach ( $items as $item ) {
			$raw = $item['raw'];
			if ( 'jpeg' === $format && ! self::jpeg_keeps( $item['id'], $raw ) ) {
				continue;
			}
			if ( 'png' === $format && ! in_array( $item['id'], self::PNG_KEPT_CHUNKS, true ) ) {
				continue;
			}
			if ( 'webp' === $format ) {
				if ( ! in_array( $item['id'], self::WEBP_KEPT_CHUNKS, true ) ) {
					continue;
				}
				if ( 'VP8X' === $item['id'] ) {
					// The EXIF and XMP flags describe chunks that are no longer there.
					$raw[8] = chr( ord( $raw[8] ) & ~0x0C );
				}
			}
			$kept[] = [ 'id' => $item['id'], 'raw' => $raw ];
		}
		return self::join( $format, $kept );
	}

	private static function join( string $format, array $items ): string {
		$body = implode( '', array_column( $items, 'raw' ) );
		return match ( $format ) {
			'jpeg' => $body,
			'png' => "\x89PNG\r\n\x1a\n" . $body,
			default => 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body,
		};
	}

	private static function jpeg_keeps( string $id, string $raw ): bool {
		if ( 'FFD8' === $id || 'FFD9' === $id || 'SCAN' === $id || 'FFEE' === $id ) {
			return true;
		}
		if ( 'FFE0' === $id ) {
			return str_starts_with( substr( $raw, 4 ), "JFIF\0" );
		}
		if ( 'FFE2' === $id ) {
			return str_starts_with( substr( $raw, 4 ), "ICC_PROFILE\0" );
		}
		$marker = hexdec( substr( $id, 2 ) );
		return $marker >= 0xC0 && $marker <= 0xDF;
	}

	/** Orientation of the first EXIF block, which is what browsers turn by. */
	private static function orientation( string $format, array $items ): int {
		foreach ( $items as $item ) {
			$data = match ( $format ) {
				'jpeg' => 'FFE1' === $item['id'] && str_starts_with( substr( $item['raw'], 4 ), "Exif\0\0" ) ? substr( $item['raw'], 10 ) : null,
				'png' => 'eXIf' === $item['id'] ? self::chunk_data( 'png', $item['raw'] ) : null,
				default => 'EXIF' === $item['id'] ? self::chunk_data( 'webp', $item['raw'] ) : null,
			};
			if ( null !== $data ) {
				return self::exif_orientation( (string) $data );
			}
		}
		return 1;
	}

	/** The orientation tag (0x0112) of the first image file directory, or 1. */
	public static function exif_orientation( string $tiff ): int {
		if ( str_starts_with( $tiff, "Exif\0\0" ) ) {
			$tiff = substr( $tiff, 6 );
		}
		$length = strlen( $tiff );
		if ( $length < 8 ) {
			return 1;
		}
		$order = substr( $tiff, 0, 2 );
		if ( 'II' !== $order && 'MM' !== $order ) {
			return 1;
		}
		$short = 'II' === $order ? 'v' : 'n';
		$long = 'II' === $order ? 'V' : 'N';
		$directory = unpack( $long, substr( $tiff, 4, 4 ) )[1];
		if ( $directory + 2 > $length ) {
			return 1;
		}
		$count = unpack( $short, substr( $tiff, $directory, 2 ) )[1];
		for ( $entry = 0; $entry < $count; $entry++ ) {
			$at = $directory + 2 + 12 * $entry;
			if ( $at + 12 > $length ) {
				break;
			}
			if ( 0x0112 === unpack( $short, substr( $tiff, $at, 2 ) )[1] ) {
				$value = unpack( $short, substr( $tiff, $at + 8, 2 ) )[1];
				return $value >= 1 && $value <= 8 ? $value : 1;
			}
		}
		return 1;
	}

	/** The data of a chunk: PNG keeps its length big-endian in front, WebP its length little-endian after the id. */
	private static function chunk_data( string $format, string $raw ): string {
		if ( 'webp' === $format ) {
			return substr( $raw, 8, (int) unpack( 'V', substr( $raw, 4, 4 ) )[1] );
		}
		return substr( $raw, 8, (int) unpack( 'N', substr( $raw, 0, 4 ) )[1] );
	}

	/** The ICC profile in full, or '' when there is none. */
	private static function icc_profile( string $format, array $items ): string {
		if ( 'webp' === $format ) {
			foreach ( $items as $item ) {
				if ( 'ICCP' === $item['id'] ) {
					return self::chunk_data( 'webp', $item['raw'] );
				}
			}
			return '';
		}
		if ( 'png' === $format ) {
			foreach ( $items as $item ) {
				if ( 'iCCP' !== $item['id'] ) {
					continue;
				}
				$data = self::chunk_data( 'png', $item['raw'] );
				$name_end = strpos( $data, "\0" );
				$profile = false === $name_end ? false : @gzuncompress( substr( $data, $name_end + 2 ) );
				return is_string( $profile ) ? $profile : '';
			}
			return '';
		}
		$parts = [];
		foreach ( $items as $item ) {
			if ( 'FFE2' === $item['id'] && str_starts_with( substr( $item['raw'], 4 ), "ICC_PROFILE\0" ) && strlen( $item['raw'] ) > 18 ) {
				$parts[ ord( $item['raw'][16] ) ] = substr( $item['raw'], 18 );
			}
		}
		ksort( $parts );
		return implode( '', $parts );
	}

	private static function is_animated( string $format, array $items ): bool {
		if ( 'png' === $format ) {
			return in_array( 'acTL', array_column( $items, 'id' ), true );
		}
		if ( 'webp' !== $format ) {
			return false;
		}
		foreach ( $items as $item ) {
			if ( 'ANIM' === $item['id'] || ( 'VP8X' === $item['id'] && 0 !== ( ord( $item['raw'][8] ) & 0x02 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return string|WP_Error The turned picture, as the engine wrote it. */
	private static function turn( string $format, string $bytes, array $items, string $engine ) {
		$animated = self::is_animated( $format, $items );
		$chosen = self::engine( $engine, $format, $animated );
		if ( is_wp_error( $chosen ) ) {
			return $chosen;
		}
		$icc = self::icc_profile( $format, $items );
		$orientation = self::orientation( $format, $items );
		$lossless = 'webp' === $format && in_array( 'VP8L', array_column( $items, 'id' ), true );
		return 'imagick' === $chosen
			? self::turn_with_imagick( $format, $bytes, $orientation, self::usable_icc( $icc ), $animated, $lossless )
			: self::turn_with_gd( $format, $bytes, $orientation, $icc );
	}

	/**
	 * The colour profile without padding, or nothing for a damaged one: ImageMagick refuses to write a picture
	 * with a profile whose header is wrong, and the turn matters more.
	 */
	private static function usable_icc( string $icc ): string {
		$size = strlen( $icc ) >= 132 ? unpack( 'N', $icc )[1] : 0;
		return $size >= 132 && $size <= strlen( $icc ) && 'acsp' === substr( $icc, 36, 4 ) ? substr( $icc, 0, $size ) : '';
	}

	/** Whether ImageMagick is loaded with the calls a turn needs. */
	public static function imagick_available(): bool {
		return class_exists( 'Imagick' ) && method_exists( 'Imagick', 'rotateImage' ) && method_exists( 'Imagick', 'getImageProfiles' );
	}

	/** @return 'imagick'|'gd'|WP_Error */
	private static function engine( string $engine, string $format, bool $animated ) {
		$can_imagick = self::imagick_available();
		$can_gd = function_exists( 'imagerotate' ) && ! $animated && self::gd_writes( $format );
		$use_imagick = 'imagick' === $engine || ( 'auto' === $engine && $can_imagick );
		if ( $use_imagick ? $can_imagick : $can_gd ) {
			return $use_imagick ? 'imagick' : 'gd';
		}
		return new WP_Error( 'image_turn_unavailable', 'This picture needs turning, and this server cannot turn it.', [ 'status' => 503 ] );
	}

	private static function gd_writes( string $format ): bool {
		return match ( $format ) {
			'jpeg' => function_exists( 'imagejpeg' ),
			'png' => function_exists( 'imagepng' ),
			default => function_exists( 'imagewebp' ),
		};
	}

	/**
	 * Imagick does not always read an orientation that the picture holds in a PNG or an animated WebP,
	 * so the turn is taken from the value the parser read, as GD does. Mirrors come first, as in GD.
	 */
	private static function imagick_orient( Imagick $frame, int $orientation ): void {
		if ( in_array( $orientation, [ 2, 5, 7 ], true ) ) {
			$frame->flopImage();
		}
		if ( 4 === $orientation ) {
			$frame->flipImage();
		}
		$degrees = match ( $orientation ) {
			3 => 180,
			5, 8 => 270,
			6, 7 => 90,
			default => 0,
		};
		if ( $degrees > 0 ) {
			$frame->rotateImage( new ImagickPixel( 'transparent' ), $degrees );
		}
	}

	/**
	 * Not stripImage(): ImageMagick then writes no profile at all, the colour one included. The
	 * profiles that carry metadata are removed one by one, and the colour profile is kept.
	 */
	private static function turn_with_imagick( string $format, string $bytes, int $orientation, string $icc, bool $animated, bool $lossless ) {
		try {
			$image = new Imagick();
			$image->readImageBlob( $bytes );
			if ( $animated ) {
				$image = $image->coalesceImages();
			}
			$target = match ( $format ) {
				'jpeg' => 'JPEG',
				'png' => $animated ? 'APNG' : 'PNG',
				default => 'WEBP',
			};
			if ( $animated && ! in_array( $target, $image->queryFormats( $target ), true ) ) {
				return new WP_Error( 'image_turn_unavailable', 'This animated picture needs turning, and this server cannot turn it.', [ 'status' => 503 ] );
			}
			if ( 'webp' === $format && $lossless ) {
				$image->setOption( 'webp:lossless', 'true' );
			}
			foreach ( $image as $frame ) {
				self::imagick_orient( $frame, $orientation );
				foreach ( $frame->getImageProfiles( '*', false ) as $name ) {
					if ( 'icc' !== $name ) {
						$frame->removeImageProfile( $name );
					}
				}
				if ( '' !== $icc && ! in_array( 'icc', $frame->getImageProfiles( '*', false ), true ) ) {
					// Attached as it is. profileImage() checks it first, and ImageMagick 6 then refuses the picture.
					$frame->setImageProfile( 'icc', $icc );
				}
				$frame->setImagePage( 0, 0, 0, 0 );
				$frame->setImageFormat( $target );
				if ( 'jpeg' === $format ) {
					$frame->setImageCompressionQuality( self::JPEG_QUALITY );
				} elseif ( 'webp' === $format && ! $lossless ) {
					$frame->setImageCompressionQuality( self::WEBP_QUALITY );
				}
			}
			$blob = $image->getImagesBlob();
			$image->clear();
			$image->destroy();
			return '' === $blob ? new WP_Error( 'image_turn_failed', 'The picture could not be turned.', [ 'status' => 422 ] ) : $blob;
		} catch ( Throwable $error ) {
			if ( 1 === preg_match( '/limit|resource|memory|cache|disk|exhaust/i', $error->getMessage() ) ) {
				return new WP_Error( 'image_turn_limit', 'This server cannot turn this picture within its image limits.', [ 'status' => 503 ] );
			}
			return new WP_Error( 'image_turn_failed', 'The picture could not be turned.', [ 'status' => 422 ] );
		}
	}

	/**
	 * Width and height of a picture file from its header, for a JPEG whose stray bytes the size reader cannot skip.
	 *
	 * @return array{0:int,1:int}|null Null when the file is not a JPEG, PNG or WebP picture with a readable header.
	 */
	public static function picture_size( string $path ): ?array {
		$bytes = is_file( $path ) ? file_get_contents( $path ) : false;
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return null;
		}
		$format = self::format( $bytes );
		return null === $format ? null : self::header_size( $format, $bytes );
	}

	/**
	 * Width and height from the header, before any pixel is decoded. Where the library cannot read a JPEG's
	 * header because stray bytes precede it, the frame header is searched for instead.
	 *
	 * @return array{0:int,1:int}|null
	 */
	private static function header_size( string $format, string $bytes ): ?array {
		$size = @getimagesizefromstring( $bytes );
		if ( is_array( $size ) && ! empty( $size[0] ) && ! empty( $size[1] ) ) {
			return [ (int) $size[0], (int) $size[1] ];
		}
		if ( 'jpeg' !== $format ) {
			return null;
		}
		for ( $at = 2; false !== ( $at = strpos( $bytes, "\xFF", $at ) ); $at++ ) {
			if ( strlen( $bytes ) >= $at + 9 && in_array( $bytes[ $at + 1 ], [ "\xC0", "\xC1", "\xC2" ], true ) ) {
				$height = (int) unpack( 'n', substr( $bytes, $at + 5, 2 ) )[1];
				$width = (int) unpack( 'n', substr( $bytes, $at + 7, 2 ) )[1];
				if ( $width > 0 && $height > 0 ) {
					return [ $width, $height ];
				}
			}
		}
		return null;
	}

	/** @return string|WP_Error */
	private static function turn_with_gd( string $format, string $bytes, int $orientation, string $icc ) {
		// The size comes from the header, so a picture too large for GD is refused before any pixel is decoded.
		$size = self::header_size( $format, $bytes );
		if ( null === $size ) {
			return new WP_Error( 'image_unreadable', 'The picture could not be read.', [ 'status' => 422 ] );
		}
		if ( $size[0] * $size[1] > self::GD_MAX_PIXELS ) {
			return new WP_Error( 'image_too_large', 'This picture is too large for this server to turn.', [ 'status' => 422 ] );
		}
		$image = @imagecreatefromstring( $bytes );
		if ( ! $image instanceof GdImage ) {
			return new WP_Error( 'image_unreadable', 'The picture could not be read.', [ 'status' => 422 ] );
		}
		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}
		if ( 'jpeg' !== $format ) {
			imagealphablending( $image, false );
			imagesavealpha( $image, true );
		}
		$turned = self::gd_orient( $image, $orientation );
		if ( ! $turned instanceof GdImage ) {
			return new WP_Error( 'image_turn_failed', 'The picture could not be turned.', [ 'status' => 422 ] );
		}

		ob_start();
		match ( $format ) {
			'jpeg' => imagejpeg( $turned, null, self::JPEG_QUALITY ),
			'png' => imagepng( $turned, null, 6 ),
			default => imagewebp( $turned, null, self::WEBP_QUALITY ),
		};
		$encoded = (string) ob_get_clean();
		if ( '' === $encoded ) {
			return new WP_Error( 'image_turn_failed', 'The picture could not be turned.', [ 'status' => 422 ] );
		}
		return '' === $icc ? $encoded : self::with_icc( $format, $encoded, $icc, imagesx( $turned ), imagesy( $turned ) );
	}

	/** The picture turned as EXIF orientation $orientation asks: mirrored first where the value says so. */
	private static function gd_orient( GdImage $image, int $orientation ) {
		$clear = imagecolorallocatealpha( $image, 0, 0, 0, 127 );
		return match ( $orientation ) {
			2 => self::mirrored( $image ),
			3 => imagerotate( $image, 180, $clear ),
			4 => self::flipped( $image ),
			5 => imagerotate( self::mirrored( $image ), 90, $clear ),
			6 => imagerotate( $image, -90, $clear ),
			7 => imagerotate( self::mirrored( $image ), -90, $clear ),
			8 => imagerotate( $image, 90, $clear ),
			default => $image,
		};
	}

	private static function mirrored( GdImage $image ): GdImage {
		imageflip( $image, IMG_FLIP_HORIZONTAL );
		return $image;
	}

	private static function flipped( GdImage $image ): GdImage {
		imageflip( $image, IMG_FLIP_VERTICAL );
		return $image;
	}

	/** GD does not write the colour profile back, so it is put in again. */
	private static function with_icc( string $format, string $bytes, string $icc, int $width, int $height ): string {
		$items = self::parse( $format, $bytes );
		if ( null === $items ) {
			return $bytes;
		}
		return match ( $format ) {
			'jpeg' => self::join( 'jpeg', self::jpeg_with_icc( $items, $icc ) ),
			'png' => self::join( 'png', self::png_with_icc( $items, $icc ) ),
			default => self::join( 'webp', self::webp_with_icc( $items, $icc, $width, $height ) ),
		};
	}

	private static function jpeg_with_icc( array $items, string $icc ): array {
		$chunks = str_split( $icc, 65519 );
		$segments = [];
		foreach ( $chunks as $index => $chunk ) {
			$payload = "ICC_PROFILE\0" . chr( $index + 1 ) . chr( count( $chunks ) ) . $chunk;
			$segments[] = [ 'id' => 'FFE2', 'raw' => "\xFF\xE2" . pack( 'n', strlen( $payload ) + 2 ) . $payload ];
		}
		$out = [];
		$placed = false;
		foreach ( $items as $item ) {
			if ( ! $placed && ! in_array( $item['id'], [ 'FFD8', 'FFE0' ], true ) ) {
				array_push( $out, ...$segments );
				$placed = true;
			}
			$out[] = $item;
		}
		return $out;
	}

	private static function png_with_icc( array $items, string $icc ): array {
		$data = "ICC Profile\0\0" . gzcompress( $icc, 9 );
		$chunk = [ 'id' => 'iCCP', 'raw' => pack( 'N', strlen( $data ) ) . 'iCCP' . $data . pack( 'N', crc32( 'iCCP' . $data ) ) ];
		$out = [];
		foreach ( $items as $item ) {
			$out[] = $item;
			if ( 'IHDR' === $item['id'] ) {
				$out[] = $chunk;
			}
		}
		return $out;
	}

	private static function webp_with_icc( array $items, string $icc, int $width, int $height ): array {
		$icc_chunk = [ 'id' => 'ICCP', 'raw' => 'ICCP' . pack( 'V', strlen( $icc ) ) . $icc . ( strlen( $icc ) & 1 ? "\0" : '' ) ];
		$out = [];
		$has_header = in_array( 'VP8X', array_column( $items, 'id' ), true );
		if ( ! $has_header ) {
			$canvas = substr( pack( 'V', $width - 1 ), 0, 3 ) . substr( pack( 'V', $height - 1 ), 0, 3 );
			$out[] = [ 'id' => 'VP8X', 'raw' => 'VP8X' . pack( 'V', 10 ) . chr( 0x20 ) . "\0\0\0" . $canvas ];
			$out[] = $icc_chunk;
		}
		foreach ( $items as $item ) {
			if ( 'VP8X' === $item['id'] ) {
				$raw = $item['raw'];
				$raw[8] = chr( ord( $raw[8] ) | 0x20 );
				$out[] = [ 'id' => 'VP8X', 'raw' => $raw ];
				$out[] = $icc_chunk;
				continue;
			}
			$out[] = $item;
		}
		return $out;
	}
}
