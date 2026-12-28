<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Network_Media_Image_Helper {
    private static $cwebp_path = null;

    public static function supported_image_mimes() {
        return [ 'image/jpeg', 'image/png', 'image/webp' ];
    }

    public static function is_supported_image_mime( $mime ) {
        return in_array( (string) $mime, self::supported_image_mimes(), true );
    }

    public static function build_fingerprint( $path ) {
        $path = (string) $path;
        $mtime = @filemtime( $path );
        $bytes = @filesize( $path );
        return md5( $path . '|' . ( $mtime ?: 0 ) . '|' . ( $bytes ?: 0 ) );
    }

    public static function build_webp_profile( $source_path, $source_mime, $profile, $definition, $dir, $context_label = 'source' ) {
        $upright = self::upright_copy( $source_path, $dir );
        if ( is_wp_error( $upright ) ) {
            return $upright;
        }
        try {
            return self::build_webp_profile_from( $upright, $source_mime, $profile, $definition, $dir, $context_label );
        } finally {
            if ( $upright !== (string) $source_path ) {
                wp_delete_file( $upright );
            }
        }
    }

    private static function build_webp_profile_from( $source_path, $source_mime, $profile, $definition, $dir, $context_label ) {
        $destination = trailingslashit( $dir ) . sanitize_key( (string) $profile ) . '.webp';
        if ( file_exists( $destination ) ) {
            @unlink( $destination );
        }

        $quality = isset( $definition['quality'] ) ? (int) $definition['quality'] : 82;
        $width = isset( $definition['width'] ) ? (int) $definition['width'] : 0;
        $height = isset( $definition['height'] ) ? (int) $definition['height'] : 0;
        $crop = ! empty( $definition['crop'] );
        $source_size = @getimagesize( $source_path );
        if ( $crop ) {
            list( $width, $height ) = self::normalize_crop_dimensions( $width, $height, $source_size );
        } else {
            list( $width, $height ) = self::normalize_contain_dimensions( $width, $height, $source_size );
        }

        $converted = self::convert_with_cwebp( $source_path, $destination, $quality, $width, $height, $crop, $source_size );

        if ( ! $converted ) {
            $converted = self::convert_with_wp_editor( $source_path, $source_mime, $destination, $quality, $width, $height, $crop );
        }

        if ( ! $converted || ! file_exists( $destination ) ) {
            return new WP_Error(
                'derivative_failed',
                sprintf( 'Could not generate %s derivative for %s.', sanitize_key( (string) $profile ), (string) $context_label )
            );
        }

        $size = @getimagesize( $destination );
        $bytes = @filesize( $destination );

        return [
            'profile'   => sanitize_key( (string) $profile ),
            'path'      => $destination,
            'width'     => ! empty( $size[0] ) ? (int) $size[0] : $width,
            'height'    => ! empty( $size[1] ) ? (int) $size[1] : $height,
            'mime_type' => 'image/webp',
            'bytes'     => $bytes ? (int) $bytes : 0,
        ];
    }

    public static function build_email_profile( $source_path, $source_mime, $dir, $context_label = 'source' ) {
        $upright = self::upright_copy( $source_path, $dir );
        if ( is_wp_error( $upright ) ) {
            return $upright;
        }
        try {
            return self::build_email_profile_from( $upright, $source_mime, $dir, $context_label );
        } finally {
            if ( $upright !== (string) $source_path ) {
                wp_delete_file( $upright );
            }
        }
    }

    /**
     * The picture as the viewer sees it. A stored picture whose EXIF orientation turns it is copied
     * turned, without its metadata, so every size is cut from the right way round. Cameras set the
     * tag on portrait photos; the stored original keeps it until the cleanup command has run.
     *
     * @return string|WP_Error The source itself when it is already upright, else a turned copy in $dir
     *                         that the caller deletes.
     */
    public static function upright_copy( $source_path, $dir ) {
        $source_path = (string) $source_path;
        if ( IARF_Media_Image_Normaliser::stored_orientation( $source_path ) <= 1 ) {
            return $source_path;
        }
        $size = @getimagesize( $source_path );
        $extension = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' ][ (string) ( $size['mime'] ?? '' ) ] ?? '';
        if ( '' === $extension ) {
            return $source_path;
        }
        $copy = trailingslashit( $dir ) . 'upright-' . bin2hex( random_bytes( 8 ) ) . '.' . $extension;
        $turned = IARF_Media_Image_Normaliser::normalise( $source_path, $copy );
        if ( is_wp_error( $turned ) ) {
            return $turned;
        }
        return is_array( $turned ) ? $turned['path'] : $source_path;
    }

    private static function build_email_profile_from( $source_path, $source_mime, $dir, $context_label ) {
        $use_png = in_array( (string) $source_mime, [ 'image/png', 'image/webp' ], true );
        $mime = $use_png ? 'image/png' : 'image/jpeg';
        $extension = $use_png ? 'png' : 'jpg';
        $destination = trailingslashit( $dir ) . 'email.' . $extension;
        @unlink( $destination );

        $dimensions = $use_png ? [ 600, 480, 360, 240, 180 ] : [ 600 ];
        $qualities = $use_png ? [ 82 ] : [ 82, 74, 66, 58 ];
        $source_size = @getimagesize( $source_path );
        foreach ( $dimensions as $dimension ) {
            foreach ( $qualities as $quality ) {
                $editor = wp_get_image_editor( $source_path );
                if ( is_wp_error( $editor ) ) break 2;
                if ( method_exists( $editor, 'set_quality' ) ) $editor->set_quality( $quality );
                if ( (int) ( $source_size[0] ?? 0 ) > $dimension || (int) ( $source_size[1] ?? 0 ) > $dimension ) {
                    $resized = $editor->resize( $dimension, $dimension, false );
                    if ( is_wp_error( $resized ) ) break 2;
                }
                $saved = $editor->save( $destination, $mime );
                if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_file( $saved['path'] ) ) continue;
                if ( filesize( $saved['path'] ) <= 250 * 1024 ) break 2;
            }
        }

        if ( ! is_file( $destination ) ) {
            return new WP_Error( 'email_derivative_failed', sprintf( 'Could not generate an email derivative for %s.', (string) $context_label ) );
        }
        $size = @getimagesize( $destination );
        return [
            'profile' => 'email', 'path' => $destination,
            'width' => (int) ( $size[0] ?? 0 ), 'height' => (int) ( $size[1] ?? 0 ),
            'mime_type' => $mime, 'bytes' => (int) filesize( $destination ),
        ];
    }

    public static function normalize_crop_dimensions( $width, $height, $source_size ) {
        $width = max( 0, (int) $width );
        $height = max( 0, (int) $height );
        $source_width = ! empty( $source_size[0] ) ? (int) $source_size[0] : 0;
        $source_height = ! empty( $source_size[1] ) ? (int) $source_size[1] : 0;

        if ( $source_width <= 0 || $source_height <= 0 ) {
            return [ $width, $height ];
        }

        if ( $width > 0 ) {
            $width = min( $width, $source_width );
        }
        if ( $height > 0 ) {
            $height = min( $height, $source_height );
        }

        return [ $width, $height ];
    }

    public static function normalize_contain_dimensions( $width, $height, $source_size ) {
        $width = max( 0, (int) $width );
        $height = max( 0, (int) $height );
        $source_width = ! empty( $source_size[0] ) ? (int) $source_size[0] : 0;
        $source_height = ! empty( $source_size[1] ) ? (int) $source_size[1] : 0;

        if ( $source_width <= 0 || $source_height <= 0 ) {
            return [ $width, $height ];
        }

        $width_scale = $width > 0 ? $width / $source_width : 1;
        $height_scale = $height > 0 ? $height / $source_height : 1;
        $scale = min( 1, $width_scale, $height_scale );

        return [
            max( 1, (int) round( $source_width * $scale ) ),
            max( 1, (int) round( $source_height * $scale ) ),
        ];
    }

    public static function convert_with_wp_editor( $source_path, $source_mime, $destination, $quality, $width, $height, $crop ) {
        $editor = wp_get_image_editor( $source_path );
        if ( is_wp_error( $editor ) ) {
            return false;
        }

        if ( method_exists( $editor, 'set_quality' ) ) {
            $editor->set_quality( $quality );
        }

        $resized = $editor->resize( $width, $height, $crop );
        if ( is_wp_error( $resized ) ) {
            return false;
        }

        $saved = $editor->save( $destination, 'image/webp' );
        if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) && file_exists( $saved['path'] ) ) {
            return true;
        }

        $temp_extension = self::mime_to_extension( $source_mime );
        if ( $temp_extension === '' ) {
            return false;
        }

        $temp_path = trailingslashit( dirname( $destination ) ) . wp_unique_filename( dirname( $destination ), 'tmp-' . wp_generate_uuid4() . '.' . $temp_extension );
        $saved_temp = $editor->save( $temp_path, $source_mime );
        if ( is_wp_error( $saved_temp ) || empty( $saved_temp['path'] ) || ! file_exists( $saved_temp['path'] ) ) {
            return false;
        }

        $converted = self::convert_with_cwebp( $saved_temp['path'], $destination, $quality );
        @unlink( $saved_temp['path'] );

        return $converted;
    }

    public static function convert_with_cwebp( $source_path, $destination, $quality, $width = 0, $height = 0, $crop = false, $source_size = [] ) {
        $binary = self::detect_cwebp_binary();
        if ( ! $binary ) {
            return false;
        }

        $command = escapeshellarg( $binary ) . ' -quiet -q ' . (int) $quality;
        if ( $crop && $width > 0 && $height > 0 && ! empty( $source_size[0] ) && ! empty( $source_size[1] ) ) {
            $source_width = (int) $source_size[0];
            $source_height = (int) $source_size[1];
            $target_ratio = $width / $height;
            $source_ratio = $source_width / $source_height;
            if ( $source_ratio > $target_ratio ) {
                $crop_width = max( 1, (int) round( $source_height * $target_ratio ) );
                $crop_height = $source_height;
                $crop_x = max( 0, (int) floor( ( $source_width - $crop_width ) / 2 ) );
                $crop_y = 0;
            } else {
                $crop_width = $source_width;
                $crop_height = max( 1, (int) round( $source_width / $target_ratio ) );
                $crop_x = 0;
                $crop_y = max( 0, (int) floor( ( $source_height - $crop_height ) / 2 ) );
            }
            $command .= sprintf( ' -crop %d %d %d %d', $crop_x, $crop_y, $crop_width, $crop_height );
        }
        if ( $width > 0 && $height > 0 ) {
            $command .= ' -resize ' . (int) $width . ' ' . (int) $height;
        }
        $command .= ' ' . escapeshellarg( $source_path ) . ' -o ' . escapeshellarg( $destination ) . ' 2>&1';

        $output = [];
        $code = 1;
        @exec( $command, $output, $code );

        return $code === 0 && file_exists( $destination ) && filesize( $destination ) > 0;
    }

    public static function mime_to_extension( $mime ) {
        switch ( (string) $mime ) {
            case 'image/jpeg':
                return 'jpg';
            case 'image/png':
                return 'png';
            case 'image/webp':
                return 'webp';
            default:
                return '';
        }
    }

    /**
     * The WordPress image editor class that converts pictures to WebP, or '' when none does.
     */
    public static function webp_editor(): string {
        if ( ! function_exists( '_wp_image_editor_choose' ) ) {
            return '';
        }
        return (string) _wp_image_editor_choose( [ 'mime_type' => 'image/webp' ] );
    }

    /**
     * The converter that makes the WebP versions of pictures: cwebp when it runs, else the image editor that
     * WordPress chooses for WebP, else none.
     *
     * @return 'cwebp'|'imagick'|'gd'|'none'
     */
    public static function picture_converter(): string {
        if ( '' !== self::detect_cwebp_binary() ) {
            return 'cwebp';
        }
        $editor = self::webp_editor();
        if ( '' === $editor ) {
            return 'none';
        }
        return 'WP_Image_Editor_Imagick' === $editor ? 'imagick' : 'gd';
    }

    public static function detect_cwebp_binary() {
        if ( self::$cwebp_path !== null ) {
            return self::$cwebp_path;
        }

        // A host that disables exec cannot run cwebp, so the WordPress image editor does the conversion.
        if ( ! function_exists( 'exec' ) ) {
            self::$cwebp_path = '';
            return self::$cwebp_path;
        }

        $commands = strtoupper( substr( PHP_OS, 0, 3 ) ) === 'WIN'
            ? [ 'where cwebp' ]
            : [ 'command -v cwebp 2>/dev/null', 'which cwebp 2>/dev/null' ];

        foreach ( $commands as $command ) {
            $output = [];
            $code = 1;
            @exec( $command, $output, $code );
            $result = trim( (string) ( $output[0] ?? '' ) );
            if ( $result !== '' ) {
                self::$cwebp_path = $result;
                return self::$cwebp_path;
            }
        }

        self::$cwebp_path = '';
        return self::$cwebp_path;
    }
}
