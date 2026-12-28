<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The size limits of every picture the Network stores. Width, height and frames come from the header, so a
 * picture over a limit is refused before any pixel is decoded. Ordinary uploads, the importer, figure and cover
 * uploads and the derivative service all use these limits.
 *
 * The filter names predate this class; sites that already set them keep their values.
 */
final class IARF_Media_Picture_Limits {
    const MAX_DIMENSION = 12000;
    const MAX_PIXELS = 80000000;
    const MAX_PIXELS_GD_ONLY = 40000000;
    const MAX_FRAMES = 100;
    const MAX_EXPANDED_PIXELS = 40000000;
    const REFUSED_STATUS = 413;
    const IMAGICK_MEMORY_BYTES = 536870912;
    const IMAGICK_MAP_BYTES = 1073741824;

    const CODE_DIMENSIONS = 'image_import_dimensions_exceeded';
    const CODE_FRAMES = 'image_import_frames_exceeded';
    const CODE_EXPANSION = 'image_import_animation_expansion_exceeded';
    const CODE_UNREADABLE = 'image_import_invalid_content';

    /** Whether a MIME type names a picture that is decoded. SVG is checked by its own sanitiser. */
    public static function is_raster_mime( string $mime ): bool {
        return 0 === strpos( $mime, 'image/' ) && 'image/svg+xml' !== $mime;
    }

    /** Whether an error is one of this class's refusals, so that its code and data reach the caller. */
    public static function is_refusal( $error ): bool {
        return is_wp_error( $error ) && in_array( $error->get_error_code(), [
            self::CODE_DIMENSIONS,
            self::CODE_FRAMES,
            self::CODE_EXPANSION,
            self::CODE_UNREADABLE,
        ], true );
    }

    /**
     * The width, height, frame count and MIME type of a picture, read from its header, or the refusal when it is
     * over a limit or its header cannot be read. Nothing is decoded.
     *
     * @return array{width:int,height:int,frames:int,mime:string}|WP_Error
     */
    public static function inspect( string $path ) {
        $info = @getimagesize( $path );
        if ( is_array( $info ) && ! empty( $info[0] ) && ! empty( $info[1] ) && ! empty( $info['mime'] ) ) {
            $width = (int) $info[0];
            $height = (int) $info[1];
            $mime = strtolower( (string) $info['mime'] );
        } else {
            // A JPEG may have stray bytes before its header, which the size reader cannot skip.
            $size = IARF_Media_Image_Normaliser::picture_size( $path );
            $mime = (string) IARF_Media_Image_Normaliser::picture_mime( $path );
            if ( null === $size || '' === $mime ) {
                return new WP_Error( self::CODE_UNREADABLE, 'The source is not a decodable raster image.', [ 'status' => 400, 'path' => '/source' ] );
            }
            [ $width, $height ] = $size;
        }

        $pixels = $width * $height;
        $gd_only = self::gd_only();
        /**
         * Sets the largest width or height, in pixels, of a picture the Network accepts.
         * Values below 1024 are raised to 1024.
         */
        $max_dimension = max( 1024, (int) apply_filters( 'iarf_image_import_max_dimension', self::MAX_DIMENSION ) );
        /**
         * Sets the largest total number of pixels of a picture the Network accepts.
         * The default is lower where GD decodes pictures, and values below one million are raised to it.
         */
        $max_pixels = max( 1000000, (int) apply_filters( 'iarf_image_import_max_pixels', $gd_only ? self::MAX_PIXELS_GD_ONLY : self::MAX_PIXELS ) );
        if ( $width <= 0 || $height <= 0 || $width > $max_dimension || $height > $max_dimension || $pixels > $max_pixels ) {
            return self::refusal( self::CODE_DIMENSIONS, __( 'This picture is too large for this server to process. Please choose a smaller picture.', 'iarf-network' ), [
                'width' => $width,
                'height' => $height,
                'maximum_dimension' => $max_dimension,
                'maximum_pixels' => $max_pixels,
            ] );
        }

        $frames = self::frame_count( $path, $mime );
        /**
         * Sets the largest number of frames an animated picture may have.
         * Values below one are raised to one.
         */
        $max_frames = max( 1, (int) apply_filters( 'iarf_image_import_max_frames', self::MAX_FRAMES ) );
        if ( $frames > $max_frames ) {
            return self::refusal( self::CODE_FRAMES, __( 'This animation has too many frames for this server to process. Please choose a shorter one.', 'iarf-network' ), [
                'frames' => $frames,
                'maximum_frames' => $max_frames,
            ] );
        }

        // Only an animation expands: a still is held to the pixel limit alone.
        if ( $frames > 1 ) {
            $expanded_pixels = $pixels * $frames;
            /**
             * Sets the largest total number of pixels across all frames of an animated picture.
             * Values below one million are raised to one million.
             */
            $max_expanded_pixels = max( 1000000, (int) apply_filters( 'iarf_image_import_max_expanded_pixels', self::MAX_EXPANDED_PIXELS ) );
            if ( $expanded_pixels > $max_expanded_pixels ) {
                return self::refusal( self::CODE_EXPANSION, __( 'This animation is too large for this server to process. Please choose a smaller picture.', 'iarf-network' ), [
                    'pixels_per_frame' => $pixels,
                    'frames' => $frames,
                    'expanded_pixels' => $expanded_pixels,
                    'maximum_expanded_pixels' => $max_expanded_pixels,
                ] );
            }
        }

        return [ 'width' => $width, 'height' => $height, 'frames' => $frames, 'mime' => $mime ];
    }

    /**
     * The 40 million limit applies where PHP decodes with GD: ImageMagick is not loaded, or WordPress converts the
     * WebP versions with GD. cwebp only encodes, so running it does not lift the limit.
     */
    private static function gd_only(): bool {
        return ! IARF_Media_Image_Normaliser::imagick_available()
            || 'gd' === IARF_Network_Media_Image_Helper::picture_converter();
    }

    /**
     * Sets the ImageMagick memory and map limits for one decode, so that an animation which needs more memory
     * fails instead of exhausting the server. The limits are process-wide: the caller passes the returned values
     * to restore_imagick_limits() once the decode is done.
     *
     * @return array{memory:int,map:int}|null The limits that were in force, or null when ImageMagick is not there.
     */
    public static function apply_imagick_limits(): ?array {
        if ( ! class_exists( 'Imagick' ) ) {
            return null;
        }
        $previous = [
            'memory' => (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_MEMORY ),
            'map'    => (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_MAP ),
        ];
        Imagick::setResourceLimit( Imagick::RESOURCETYPE_MEMORY, self::IMAGICK_MEMORY_BYTES );
        Imagick::setResourceLimit( Imagick::RESOURCETYPE_MAP, self::IMAGICK_MAP_BYTES );
        return $previous;
    }

    /** @param array{memory:int,map:int}|null $previous The values apply_imagick_limits() returned. */
    public static function restore_imagick_limits( ?array $previous ): void {
        if ( null === $previous ) {
            return;
        }
        Imagick::setResourceLimit( Imagick::RESOURCETYPE_MEMORY, $previous['memory'] );
        Imagick::setResourceLimit( Imagick::RESOURCETYPE_MAP, $previous['map'] );
    }

    /** Frames of a picture: the header-only Imagick ping when it is there, otherwise the markers of the format. */
    public static function frame_count( string $path, string $mime ): int {
        if ( class_exists( 'Imagick' ) ) {
            try {
                $image = new Imagick();
                $image->pingImage( $path );
                $frames = max( 1, (int) $image->getNumberImages() );
                $image->clear();
                $image->destroy();
                return $frames;
            } catch ( Throwable $error ) {
                // Fall through to bounded format markers.
            }
        }
        if ( ! in_array( $mime, [ 'image/gif', 'image/webp', 'image/png' ], true ) ) return 1;
        $body = file_get_contents( $path );
        if ( ! is_string( $body ) ) return 1;
        if ( 'image/gif' === $mime ) return max( 1, self::gif_image_count( $body ) );
        if ( 'image/webp' === $mime ) return max( 1, substr_count( $body, 'ANMF' ) );
        return max( 1, substr_count( $body, 'fcTL' ) );
    }

    /**
     * Count the images of a GIF by walking its blocks. A byte with the value of an image separator
     * inside compressed data is not an image, so the bytes are not counted directly.
     */
    public static function gif_image_count( string $body ): int {
        $length = strlen( $body );
        if ( $length < 13 || ! in_array( substr( $body, 0, 6 ), [ 'GIF87a', 'GIF89a' ], true ) ) {
            return 0;
        }
        $offset = 13 + self::gif_table_bytes( ord( $body[10] ) );
        $images = 0;
        while ( $offset < $length ) {
            $block = ord( $body[ $offset ] );
            if ( 0x21 === $block ) {
                $offset += 2;
            } elseif ( 0x2C === $block ) {
                if ( $offset + 10 > $length ) {
                    break;
                }
                $images++;
                $offset += 10 + self::gif_table_bytes( ord( $body[ $offset + 9 ] ) ) + 1;
            } else {
                break;
            }
            $offset = self::gif_skip_sub_blocks( $body, $offset );
        }
        return $images;
    }

    /** Bytes of a colour table, from the packed field that says its size. */
    private static function gif_table_bytes( int $packed ): int {
        return ( $packed & 0x80 ) ? 3 * ( 1 << ( ( $packed & 0x07 ) + 1 ) ) : 0;
    }

    private static function gif_skip_sub_blocks( string $body, int $offset ): int {
        $length = strlen( $body );
        while ( $offset < $length ) {
            $size = ord( $body[ $offset ] );
            $offset++;
            if ( 0 === $size ) {
                break;
            }
            $offset += $size;
        }
        return $offset;
    }

    /** @return WP_Error */
    private static function refusal( string $code, string $message, array $params ) {
        return new WP_Error( $code, $message, [ 'status' => self::REFUSED_STATUS, 'params' => $params ] + $params );
    }
    /** The size refusal of the last photo the avatar prefilter refused, for the REST route to answer with. */
    private static ?WP_Error $avatar_refusal = null;

    /**
     * Refuses a profile or group photo that is over the picture limits before WordPress stores it. Only the size
     * refusals are set here: any other fault is left for BuddyPress and WordPress to report as before.
     */
    public static function refuse_avatar_upload( array $file ): array {
        self::$avatar_refusal = null;
        if ( ! empty( $file['error'] ) || ! is_string( $file['tmp_name'] ?? null ) ) {
            return $file;
        }
        $measured = self::inspect( $file['tmp_name'] );
        if ( is_wp_error( $measured ) && in_array( $measured->get_error_code(), [ self::CODE_DIMENSIONS, self::CODE_FRAMES, self::CODE_EXPANSION ], true ) ) {
            self::$avatar_refusal = $measured;
            $file['error'] = $measured->get_error_message();
        }
        return $file;
    }

    /**
     * BuddyPress answers a failed photo with "Upload failed! Error was: ..." and a full stop after the message. The
     * refusal replaces that answer, so the dialog shows the sentence as written.
     *
     * @param mixed $response The answer of the route.
     * @return mixed
     */
    public static function avatar_refusal_response( $response ) {
        if ( ! self::$avatar_refusal instanceof WP_Error || ! $response instanceof WP_Error ) {
            return $response;
        }
        $code = $response->get_error_code();
        if ( ! str_starts_with( $code, 'bp_rest_attachments_' ) || ! str_ends_with( $code, '_avatar_upload_error' ) ) {
            return $response;
        }
        $refusal = self::$avatar_refusal;
        self::$avatar_refusal = null;
        return $refusal;
    }

    /** BuddyPress checks the file type and size at priority 10, so the picture limits follow at 20. */
    public static function register_hooks(): void {
        add_filter( 'bp_avatar_upload_prefilter', [ self::class, 'refuse_avatar_upload' ], 20 );
        add_filter( 'rest_request_after_callbacks', [ self::class, 'avatar_refusal_response' ] );
    }
}
