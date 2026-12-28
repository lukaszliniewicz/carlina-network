<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks an uploaded cover picture from its header, turns it upright and writes fresh WebP
 * copies without any metadata. Nothing is decoded before the size and pixel limits are passed.
 */
final class IARF_Profile_Cover_Image {
	public const MAX_BYTES  = 10485760;
	public const MIN_WIDTH  = 1200;
	public const MIN_HEIGHT = 300;
	/** Megapixels: what a phone takes, and less where a picture needs more memory to open. */
	private const MEGAPIXELS = [ 'image/jpeg' => 50, 'image/png' => 25, 'image/webp' => 25 ];
	/** Bytes kept free for the rest of the request while a picture is open. */
	private const MEMORY_HEADROOM = 33554432;
	private const WEBP_LONGEST_SIDE = 16383;
	/** @var array<string, int> Variant profile name to its widest output. */
	public const WIDTHS = [ '2400' => 2400, '1200' => 1200, '640' => 640 ];

	/**
	 * @return array{path:string, mime:string, width:int, height:int, orientation:int}|WP_Error
	 */
	public static function inspect( string $path ): array|WP_Error {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return self::refusal( 'profile_cover_missing', __( 'Choose a JPEG, PNG or WebP picture to upload.', 'iarf-network' ) );
		}
		$bytes = @filesize( $path );
		if ( false === $bytes || $bytes <= 0 ) {
			return self::refusal( 'profile_cover_empty', __( 'Choose a JPEG, PNG or WebP picture.', 'iarf-network' ) );
		}
		if ( $bytes > self::MAX_BYTES ) {
			return self::refusal( 'profile_cover_too_large', __( 'Choose a picture no larger than 10 MB.', 'iarf-network' ) );
		}
		$info = @getimagesize( $path );
		$mime = is_array( $info ) ? (string) ( $info['mime'] ?? '' ) : '';
		if ( ! isset( self::MEGAPIXELS[ $mime ] ) ) {
			return self::refusal( 'profile_cover_type', __( 'Choose a JPEG, PNG or WebP picture.', 'iarf-network' ) );
		}
		$width  = (int) ( $info[0] ?? 0 );
		$height = (int) ( $info[1] ?? 0 );
		if ( $width < 1 || $height < 1 ) {
			return self::refusal( 'profile_cover_type', __( 'Choose a JPEG, PNG or WebP picture.', 'iarf-network' ) );
		}
		$megapixels = self::megapixel_limit( $mime );
		if ( $width * $height > $megapixels * 1000000 ) {
			/* translators: %d: a number of megapixels. */
			return self::refusal( 'profile_cover_pixels', sprintf( __( 'Choose a picture no larger than %d megapixels.', 'iarf-network' ), $megapixels ) );
		}
		if ( self::is_animated( $path, $mime ) ) {
			return self::refusal( 'profile_cover_animated', __( 'Animated pictures are not supported. Choose a still picture.', 'iarf-network' ) );
		}
		$orientation = self::orientation( $path, $mime );
		$upright     = $orientation >= 5 && $orientation <= 8 ? [ $height, $width ] : [ $width, $height ];
		if ( $upright[0] < self::MIN_WIDTH || $upright[1] < self::MIN_HEIGHT ) {
			return self::refusal( 'profile_cover_size', __( 'Choose a picture at least 1200 pixels wide and 300 pixels high.', 'iarf-network' ) );
		}
		if ( $upright[1] * min( 1, max( self::WIDTHS ) / $upright[0] ) > self::WEBP_LONGEST_SIDE ) {
			return self::refusal( 'profile_cover_convert', __( 'This picture could not be prepared. Choose a different JPEG, PNG or WebP picture.', 'iarf-network' ) );
		}
		return [ 'path' => $path, 'mime' => $mime, 'width' => $width, 'height' => $height, 'orientation' => $orientation ];
	}

	/**
	 * @return array<string, array{path:string, width:int, height:int, bytes:int}>|WP_Error
	 */
	public static function build( string $path, string $directory ): array|WP_Error {
		$checked = self::inspect( $path );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$image = match ( $checked['mime'] ) {
			'image/jpeg' => @imagecreatefromjpeg( $path ),
			'image/png'  => @imagecreatefrompng( $path ),
			'image/webp' => @imagecreatefromwebp( $path ),
		};
		if ( ! $image ) {
			return self::refusal( 'profile_cover_unreadable', __( 'This picture could not be read. Choose a different JPEG, PNG or WebP picture.', 'iarf-network' ) );
		}
		// A large photo is reduced before it is turned: two full-size copies would not fit in memory.
		[ 'width' => $width, 'height' => $height, 'orientation' => $orientation ] = $checked;
		$scale  = min( 1, max( self::WIDTHS ) / ( $orientation >= 5 ? $height : $width ) );
		$image  = self::resized( $image, (int) round( $width * $scale ), (int) round( $height * $scale ) );
		$image  = self::upright( $image, $orientation );
		$width  = imagesx( $image );
		$height = imagesy( $image );
		$outputs = [];
		$created = [];
		try {
			foreach ( self::WIDTHS as $profile => $widest ) {
				$target_width  = min( $widest, $width );
				$target_height = max( 1, (int) round( $height * $target_width / $width ) );
				$target = self::resized( $image, $target_width, $target_height );
				$destination = $directory . '/cover-' . bin2hex( random_bytes( 12 ) ) . '-' . $profile . '.webp';
				$saved = imagewebp( $target, $destination, 84 );
				if ( ! $saved || ! is_file( $destination ) || filesize( $destination ) <= 0 ) {
					return self::refusal( 'profile_cover_convert', __( 'This picture could not be prepared. Choose a different JPEG, PNG or WebP picture.', 'iarf-network' ) );
				}
				@chmod( $destination, 0600 );
				$created[] = $destination;
				$outputs[ $profile ] = [
					'path'   => $destination,
					'width'  => $target_width,
					'height' => $target_height,
					'bytes'  => (int) filesize( $destination ),
				];
			}
			return $outputs;
		} finally {
			if ( count( $outputs ) !== count( self::WIDTHS ) ) {
				foreach ( $created as $file ) {
					@unlink( $file );
				}
			}
		}
	}

	private static function resized( GdImage $image, int $width, int $height ): GdImage {
		$resized = imagecreatetruecolor( $width, $height );
		imagealphablending( $resized, false );
		imagesavealpha( $resized, true );
		imagecopyresampled( $resized, $image, 0, 0, 0, 0, $width, $height, imagesx( $image ), imagesy( $image ) );
		return $resized;
	}

	private static function upright( GdImage $image, int $orientation ): GdImage {
		switch ( $orientation ) {
			case 2:
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				return $image;
			case 3:
				return imagerotate( $image, 180, 0 );
			case 4:
				imageflip( $image, IMG_FLIP_VERTICAL );
				return $image;
			case 5:
				$image = imagerotate( $image, -90, 0 );
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				return $image;
			case 6:
				return imagerotate( $image, -90, 0 );
			case 7:
				$image = imagerotate( $image, 90, 0 );
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				return $image;
			case 8:
				return imagerotate( $image, 90, 0 );
			default:
				return $image;
		}
	}

	private static function is_animated( string $path, string $mime ): bool {
		if ( 'image/png' === $mime ) {
			return self::png_is_animated( $path );
		}
		if ( 'image/webp' === $mime ) {
			return self::webp_is_animated( $path );
		}
		return false;
	}

	private static function png_is_animated( string $path ): bool {
		$handle = @fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}
		fseek( $handle, 8 );
		while ( ! feof( $handle ) ) {
			$header = fread( $handle, 8 );
			if ( ! is_string( $header ) || strlen( $header ) < 8 ) {
				break;
			}
			$parts = unpack( 'Nlength', substr( $header, 0, 4 ) );
			$type  = substr( $header, 4, 4 );
			if ( 'acTL' === $type ) {
				fclose( $handle );
				return true;
			}
			if ( 'IDAT' === $type || 'IEND' === $type ) {
				break;
			}
			$length = (int) ( $parts['length'] ?? 0 );
			fseek( $handle, $length + 4, SEEK_CUR );
		}
		fclose( $handle );
		return false;
	}

	private static function webp_is_animated( string $path ): bool {
		$handle = @fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}
		$header = fread( $handle, 12 );
		if ( ! is_string( $header ) || strlen( $header ) < 12 || 'RIFF' !== substr( $header, 0, 4 ) || 'WEBP' !== substr( $header, 8, 4 ) ) {
			fclose( $handle );
			return false;
		}
		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 8 );
			if ( ! is_string( $chunk ) || strlen( $chunk ) < 8 ) {
				break;
			}
			$type = substr( $chunk, 0, 4 );
			$parts = unpack( 'Vlength', substr( $chunk, 4, 4 ) );
			$length = (int) ( $parts['length'] ?? 0 );
			if ( 'ANIM' === $type ) {
				fclose( $handle );
				return true;
			}
			if ( 'VP8X' === $type && $length >= 1 ) {
				$flags = fread( $handle, 1 );
				if ( is_string( $flags ) && ( ord( $flags ) & 0x02 ) ) {
					fclose( $handle );
					return true;
				}
				fseek( $handle, max( 0, $length - 1 ) + ( $length % 2 ), SEEK_CUR );
				continue;
			}
			fseek( $handle, $length + ( $length % 2 ), SEEK_CUR );
		}
		fclose( $handle );
		return false;
	}

	/** How a camera held the picture, 1 to 8. Browsers turn nothing but JPEG, so neither does this. */
	private static function orientation( string $path, string $mime ): int {
		if ( 'image/jpeg' !== $mime || ! function_exists( 'exif_read_data' ) ) {
			return 1;
		}
		$exif        = @exif_read_data( $path );
		$orientation = is_array( $exif ) ? (int) ( $exif['Orientation'] ?? 1 ) : 1;
		return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
	}

	private static function refusal( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => 400 ] );
	}

	/**
	 * The most megapixels this request can open: the type's cap, or fewer where PHP's memory
	 * limit is short, since an open picture takes four bytes for every pixel.
	 */
	private static function megapixel_limit( string $mime ): int {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$memory = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $memory <= 0 ) {
			return self::MEGAPIXELS[ $mime ];
		}
		$pixels = intdiv( max( 0, $memory - memory_get_usage() - self::MEMORY_HEADROOM ), 4 );
		return min( self::MEGAPIXELS[ $mime ], intdiv( $pixels, 1000000 ) );
	}
}
