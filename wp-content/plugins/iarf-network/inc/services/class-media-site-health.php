<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Site Health checks for the media files of the Network. They run only on the Site Health screen.
 */
final class IARF_Media_Site_Health {
    public static function register_hooks(): void {
        add_filter( 'site_status_tests', [ __CLASS__, 'add_tests' ] );
    }

    public static function add_tests( array $tests ): array {
        $tests['direct']['iarf_network_private_folder'] = [
            'label' => /* translators: %s: name of the Network. */ sprintf( __( '%s protected files folder', 'iarf-network' ), iarf_network_name() ),
            'test'  => [ __CLASS__, 'private_folder_result' ],
        ];
        $tests['direct']['iarf_network_picture_conversion'] = [
            'label' => /* translators: %s: name of the Network. */ sprintf( __( '%s picture conversion', 'iarf-network' ), iarf_network_name() ),
            'test'  => [ __CLASS__, 'picture_conversion_result' ],
        ];
        // Listed only when a folder that other accounts can open is in use, so the page shows nothing otherwise.
        if ( [] !== IARF_Media_Private_Folder::other_readable_folders()['folders'] ) {
            $tests['direct']['iarf_network_folder_modes'] = [
                'label' => /* translators: %s: name of the Network. */ sprintf( __( '%s folders that other accounts can open', 'iarf-network' ), iarf_network_name() ),
                'test'  => [ __CLASS__, 'folder_modes_result' ],
            ];
        }
        return $tests;
    }

    /**
     * Says where protected files are kept. When they are kept in the fallback folder in the uploads directory, the
     * web server is asked for a test file in it, and the answer is stored for the uploads that use the folder.
     */
    public static function private_folder_result(): array {
        $explicit = IARF_Media_Private_Folder::constant_value( 'IARF_NETWORK_MEDIA_PRIVATE_DIR' );
        $default = dirname( untrailingslashit( wp_normalize_path( ABSPATH ) ) ) . '/.iarf-network-media';
        $chosen = IARF_Media_Private_Folder::choose( $explicit, $default, 'private-media' );

        $root = null;
        if ( is_wp_error( $chosen ) && 'media_fallback_unverified' === $chosen->get_error_code() ) {
            $root = IARF_Media_Private_Folder::fallback_root();
        } elseif ( ! is_wp_error( $chosen ) && IARF_Media_Private_Folder::is_public( $chosen ) ) {
            $root = dirname( $chosen );
        }
        $probe = null;
        if ( is_string( $root ) ) {
            $probe = self::probe_fallback_root( $root );
            IARF_Media_Private_Folder::record_check( $root, $probe['result'] );
            $chosen = IARF_Media_Private_Folder::choose( $explicit, $default, 'private-media' );
        }

        if ( null !== $probe && 'served' === $probe['result'] ) {
            $label = __( 'The web serves the folder for protected files', 'iarf-network' );
            /* translators: %s: the folder inside the uploads directory that the web server serves. */
            $detail = sprintf( __( 'The web server returned a test file from %s. Protected files are refused until the server closes that folder, or a folder outside the site is named in IARF_NETWORK_MEDIA_PRIVATE_DIR.', 'iarf-network' ), $root );
            $status = 'critical';
        } elseif ( null !== $probe && 'unknown' === $probe['result'] ) {
            $label = __( 'The folder for protected files could not be checked', 'iarf-network' );
            /* translators: %s: the reason the web server did not answer the check. */
            $detail = sprintf( __( 'The check asks the web server for a test file and got no usable answer (%s). Protected files are refused until the check passes.', 'iarf-network' ), $probe['detail'] );
            $status = 'recommended';
        } elseif ( is_wp_error( $chosen ) ) {
            $label = __( 'Protected files cannot be stored', 'iarf-network' );
            $detail = $chosen->get_error_message();
            $status = 'critical';
        } elseif ( ! IARF_Media_Private_Folder::is_owner_only( $chosen ) ) {
            $label = __( 'Protected files cannot be stored', 'iarf-network' );
            /* translators: %s: the folder for protected files. */
            $detail = sprintf( __( 'The folder %s is open to other accounts. Protected files are refused until it is set to 0700.', 'iarf-network' ), $chosen );
            $status = 'critical';
        } elseif ( IARF_Media_Private_Folder::is_public( $chosen ) ) {
            $label = __( 'Protected files are kept in a folder the web does not serve', 'iarf-network' );
            $detail = __( 'The folder is inside the uploads directory. Its rules close it to the web, and the web server has been checked to return nothing from it.', 'iarf-network' );
            $status = 'good';
        } else {
            $label = __( 'Protected files are kept outside the public folders', 'iarf-network' );
            /* translators: %s: the folder for protected files. */
            $detail = sprintf( __( 'The folder is %s.', 'iarf-network' ), $chosen );
            $status = 'good';
        }

        return [
            'label'       => $label,
            'status'      => $status,
            'badge'       => [ 'label' => __( 'Media', 'iarf-network' ), 'color' => 'blue' ],
            'description' => '<p>' . esc_html( $detail ) . '</p>',
            'actions'     => '',
            'test'        => 'iarf_network_private_folder',
        ];
    }

    /**
     * Names the folders in use that other accounts on the server can open. The Network still uses them, so this is a
     * recommendation and not a failure.
     */
    public static function folder_modes_result(): array {
        $scan = IARF_Media_Private_Folder::other_readable_folders();
        $items = '';
        foreach ( $scan['folders'] as $folder ) {
            $advice = 'private-media' === $folder['purpose'] ? '0700' : '0750';
            /* translators: 1: a folder path. 2: the mode the folder has now, such as 0755. 3: the mode to set it to. */
            $items .= '<li>' . esc_html( sprintf( __( '%1$s (mode %2$s): set it to %3$s.', 'iarf-network' ), $folder['path'], $folder['mode'], $advice ) ) . '</li>';
        }
        $intro = __( 'Other accounts on this server can open these folders, which hold files of the Network. The Network still uses them, but each one should be closed to other accounts.', 'iarf-network' );
        $more = $scan['truncated'] ? '<p>' . esc_html__( 'The check stopped after a large number of folders, so there may be more.', 'iarf-network' ) . '</p>' : '';

        return [
            'label'       => __( 'Some folders for Network files can be opened by other accounts', 'iarf-network' ),
            'status'      => 'recommended',
            'badge'       => [ 'label' => __( 'Media', 'iarf-network' ), 'color' => 'blue' ],
            'description' => '<p>' . esc_html( $intro ) . '</p><ul>' . $items . '</ul>' . $more,
            'actions'     => '',
            'test'        => 'iarf_network_folder_modes',
        ];
    }

    /**
     * Ask the web server for a test file written into the fallback folder. A server that returns the file does not
     * close the folder, whatever rules are in it. The test file is removed again.
     *
     * @return array{result: string, detail: string} The result is closed, served or unknown.
     */
    public static function probe_fallback_root( string $root ): array {
        $uploads = wp_upload_dir();
        if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
            return [ 'result' => 'unknown', 'detail' => __( 'the uploads directory has no web address', 'iarf-network' ) ];
        }
        $token = bin2hex( random_bytes( 16 ) );
        $file = $root . '/probe-' . bin2hex( random_bytes( 8 ) ) . '.txt';
        if ( false === file_put_contents( $file, $token, LOCK_EX ) ) {
            return [ 'result' => 'unknown', 'detail' => __( 'the test file could not be written', 'iarf-network' ) ];
        }
        @chmod( $file, 0600 );
        $url = trailingslashit( (string) $uploads['baseurl'] ) . basename( $root ) . '/' . basename( $file );
        $response = wp_remote_get( $url, [ 'timeout' => 10, 'redirection' => 0, 'limit_response_size' => 4096 ] );
        @unlink( $file );

        if ( is_wp_error( $response ) ) {
            return [ 'result' => 'unknown', 'detail' => $response->get_error_message() ];
        }
        if ( str_contains( (string) wp_remote_retrieve_body( $response ), $token ) ) {
            return [ 'result' => 'served', 'detail' => '' ];
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( 0 === $code || $code >= 500 ) {
            /* translators: %d: the HTTP status the web server answered with. */
            return [ 'result' => 'unknown', 'detail' => sprintf( __( 'the web server answered with status %d', 'iarf-network' ), $code ) ];
        }
        return [ 'result' => 'closed', 'detail' => '' ];
    }

    /**
     * Says which program converts pictures on this host. A host that does not allow programs to run
     * uses WordPress's image editor, and the result says so.
     */
    public static function picture_conversion_result(): array {
        $converter = IARF_Network_Media_Image_Helper::picture_converter();
        $cwebp = IARF_Network_Media_Image_Helper::detect_cwebp_binary();
        $editor = IARF_Network_Media_Image_Helper::webp_editor();
        $programs_run = function_exists( 'exec' );

        if ( 'cwebp' === $converter ) {
            $label = __( 'Pictures are converted to WebP with cwebp', 'iarf-network' );
            $status = 'good';
            /* translators: %s: the path of the cwebp program. */
            $detail = sprintf( __( 'The cwebp program at %s converts pictures to WebP.', 'iarf-network' ), $cwebp );
        } elseif ( 'none' !== $converter ) {
            $label = __( 'Pictures are converted to WebP by WordPress\'s image editor', 'iarf-network' );
            $status = 'good';
            if ( $programs_run ) {
                /* translators: %s: the image editor class in use, such as WP_Image_Editor_GD. */
                $detail = sprintf( __( 'cwebp was not found, so %s converts pictures.', 'iarf-network' ), $editor );
            } else {
                /* translators: %s: the image editor class in use, such as WP_Image_Editor_GD. */
                $detail = sprintf( __( 'This host does not allow programs to run, so %s converts pictures.', 'iarf-network' ), $editor );
            }
        } else {
            $label = __( 'No WebP conversion is available', 'iarf-network' );
            $status = 'recommended';
            $detail = __( 'Install the cwebp program, or enable WebP support in GD or Imagick. Until then the WebP versions of pictures cannot be made.', 'iarf-network' );
        }

        $svg = IARF_Network_Media_SVG_Helper::resvg_status();
        $svg_detail = ! empty( $svg['available'] )
            ? sprintf( /* translators: %s: the version of the resvg renderer. */ __( 'SVG pictures are rendered by resvg %s.', 'iarf-network' ), (string) ( $svg['version'] ?? '' ) )
            : __( 'SVG pictures are kept as vector files, as no resvg renderer runs on this host.', 'iarf-network' );

        return [
            'label'       => $label,
            'status'      => $status,
            'badge'       => [ 'label' => __( 'Media', 'iarf-network' ), 'color' => 'blue' ],
            'description' => '<p>' . esc_html( $detail ) . '</p><p>' . esc_html( $svg_detail ) . '</p>',
            'actions'     => '',
            'test'        => 'iarf_network_picture_conversion',
        ];
    }
}
