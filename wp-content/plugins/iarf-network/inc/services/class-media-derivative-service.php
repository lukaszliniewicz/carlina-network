<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Media_Derivative_Service {
    const PROFILE_SCHEMA_VERSION = 5;
    const META_REGISTRY = '_iarf_network_media_derivatives';
    const META_STATUS = '_iarf_network_media_derivative_status';
    const META_ERROR = '_iarf_network_media_derivative_error';
    const META_UPDATED = '_iarf_network_media_derivative_updated_at';
    const META_STATUS_AT = '_iarf_network_media_derivative_status_at';
    const META_STALLED_TAKE_UPS = '_iarf_network_media_stalled_take_ups';
    const STALLED_SWEEP_HOOK = 'iarf_network_media_stalled_sweep';
    const STALLED_SWEEP_LIMIT = 50;
    const STALLED_CANDIDATE_LIMIT = 500;
    const STALLED_MAX_TAKE_UPS = 3;
    const STALLED_ERROR = 'The small versions could not be made. The job stopped three times without finishing.';
    const SIGNED_URL_TTL = 15 * MINUTE_IN_SECONDS;
    const SIGNED_URL_MAX_TTL = HOUR_IN_SECONDS;
    private const NETWORK_META_KEY = '_iarf_app_media';
    private const NETWORK_FILE_META_KEY = '_wp_attached_file';
    private const NETWORK_FILE_PREFIXES = [ 'iarf-app-media/', 'iarf-activity/' ];

    private static $hooks_registered = false;
    private static $cli_registered = false;
    private static $resolving_protected_url = false;

    public static function register_hooks() {
        if ( self::$hooks_registered ) {
            return;
        }

        self::$hooks_registered = true;

        add_action( 'rest_api_init', [ __CLASS__, 'register_rest_routes' ] );
        add_filter( 'rest_prepare_attachment', [ __CLASS__, 'filter_rest_attachment' ], 10, 3 );
        add_filter( 'wp_get_attachment_url', [ __CLASS__, 'filter_attachment_url' ], 10, 2 );
        add_filter( 'wp_get_attachment_image_src', [ __CLASS__, 'filter_attachment_image_src' ], 10, 3 );
        add_filter( 'wp_prepare_attachment_for_js', [ __CLASS__, 'filter_prepare_attachment_for_js' ], 10, 2 );
        add_action( 'delete_attachment', [ __CLASS__, 'cleanup_attachment' ] );
        add_action( self::STALLED_SWEEP_HOOK, [ __CLASS__, 'sweep_stalled_pictures' ] );
        self::schedule_stalled_sweep();

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            self::register_cli();
        }
    }

    public static function register_rest_routes() {
        register_rest_route( 'iarf/v1', '/media/(?P<id>\d+)/derivative/(?P<profile>[a-z0-9_-]+)', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'serve_derivative_route' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( 'iarf/v1', '/media/(?P<id>\d+)/file', [
            'methods'             => [ 'GET', 'HEAD' ],
            'callback'            => [ __CLASS__, 'serve_file_route' ],
            'permission_callback' => '__return_true',
        ] );
    }

    private static function register_cli() {
        if ( self::$cli_registered ) {
            return;
        }

        self::$cli_registered = true;
    }

    public static function queue_attachment( $attachment_id, $reason = 'updated', $force = false ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 || ! self::is_supported_image_attachment( $attachment_id ) ) {
            return false;
        }

        $source = self::locate_source( $attachment_id );
        if ( is_wp_error( $source ) ) {
            self::write_status( $attachment_id, 'failed' );
            update_post_meta( $attachment_id, self::META_ERROR, $source->get_error_message() );
            return false;
        }

        $existing = self::get_registry( $attachment_id );
        if ( ! $force
            && self::registry_matches_source( $existing, self::build_fingerprint( $source ), self::stored_profiles( $attachment_id, $existing ) )
            && self::canonical_variants_ready( $attachment_id, $existing )
        ) {
            self::write_status( $attachment_id, 'ready' );
            return false;
        }

        // A deliberate queue starts a fresh count of stalled take-ups. The daily clean-up's own queue keeps it.
        if ( 'stalled' !== $reason ) {
            delete_post_meta( $attachment_id, self::META_STALLED_TAKE_UPS );
        }
        self::write_status( $attachment_id, 'queued' );
        delete_post_meta( $attachment_id, self::META_ERROR );
        return IARF_Media_Job_Dispatcher::schedule_media_derivative( $attachment_id, $reason, 0, 0 );
    }

    public static function queue_attachment_for_refresh( $attachment_id, $reason = 'refreshed' ) {
        return self::queue_attachment( $attachment_id, $reason, true );
    }

    public static function schedule_stalled_sweep() {
        if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) {
            return;
        }
        if ( ! wp_next_scheduled( self::STALLED_SWEEP_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::STALLED_SWEEP_HOOK );
        }
    }

    public static function deactivate_stalled_sweep() {
        wp_clear_scheduled_hook( self::STALLED_SWEEP_HOOK );
    }

    /**
     * The daily clean-up for pictures whose job died. A picture still marked queued or retrying, whose status has not
     * changed for an hour and which has no job waiting, is queued once more with the reason stalled. After three such
     * take-ups it is marked failed instead, so it cannot circle for ever. A run acts on at most STALLED_SWEEP_LIMIT
     * pictures, in ID order.
     *
     * @return array{requeued: int, failed: int, settled: int} What the run did. settled counts pictures that a queue
     *                                                         found ready or unusable, so they need no job.
     */
    public static function sweep_stalled_pictures( $limit = self::STALLED_SWEEP_LIMIT ) {
        $limit = max( 1, (int) $limit );
        $cutoff = time() - HOUR_IN_SECONDS;
        $handled = [ 'requeued' => 0, 'failed' => 0, 'settled' => 0 ];

        foreach ( self::stalled_candidate_ids() as $attachment_id ) {
            if ( array_sum( $handled ) >= $limit ) {
                break;
            }
            if ( ! self::is_stalled_picture( $attachment_id, $cutoff ) ) {
                continue;
            }

            $take_ups = (int) get_post_meta( $attachment_id, self::META_STALLED_TAKE_UPS, true );
            if ( $take_ups >= self::STALLED_MAX_TAKE_UPS ) {
                self::write_status( $attachment_id, 'failed' );
                update_post_meta( $attachment_id, self::META_ERROR, self::STALLED_ERROR );
                $handled['failed']++;
                continue;
            }

            update_post_meta( $attachment_id, self::META_STALLED_TAKE_UPS, $take_ups + 1 );
            $queued = self::queue_attachment( $attachment_id, 'stalled' );
            $handled[ $queued ? 'requeued' : 'settled' ]++;
        }

        return $handled;
    }

    private static function is_stalled_picture( $attachment_id, $cutoff ) {
        $status = sanitize_key( (string) get_post_meta( $attachment_id, self::META_STATUS, true ) );
        if ( ! in_array( $status, [ 'queued', 'retrying' ], true ) ) {
            return false;
        }
        // A picture whose status time was never stored counts as old, as one queued before the time was written does.
        if ( (int) get_post_meta( $attachment_id, self::META_STATUS_AT, true ) > $cutoff ) {
            return false;
        }
        return ! IARF_Media_Job_Dispatcher::has_media_derivative( $attachment_id );
    }

    private static function stalled_candidate_ids() {
        $ids = get_posts( [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => self::STALLED_CANDIDATE_LIMIT,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'no_found_rows'  => true,
            'meta_query'     => [ [ 'key' => self::META_STATUS, 'value' => [ 'queued', 'retrying' ], 'compare' => 'IN' ] ],
        ] );
        return array_map( 'intval', (array) $ids );
    }

    /**
     * Writes a picture's status and the time it was written, so the daily clean-up can tell a new status from an old one.
     * A status that is not queued or retrying ends any run of stalled take-ups.
     */
    private static function write_status( $attachment_id, $status ) {
        $attachment_id = (int) $attachment_id;
        update_post_meta( $attachment_id, self::META_STATUS, $status );
        update_post_meta( $attachment_id, self::META_STATUS_AT, time() );
        if ( ! in_array( $status, [ 'queued', 'retrying' ], true ) ) {
            delete_post_meta( $attachment_id, self::META_STALLED_TAKE_UPS );
        }
    }

    public static function process_attachment_job( $attachment_id, $reason = 'updated', $attempt = 0 ) {
        unset( $reason );
        $result = self::process_attachment( (int) $attachment_id, false, false );
        if ( is_array( $result ) && ( $result['status'] ?? '' ) === 'failed' && empty( $result['permanent'] ) ) {
            self::write_status( (int) $attachment_id, (int) $attempt + 1 >= IARF_Media_Job_Dispatcher::MAX_ATTEMPTS ? 'failed' : 'retrying' );
        }
        return $result;
    }

    private static function process_attachment( $attachment_id, $dry_run = false, $force = false ) {
        $attachment_id = (int) $attachment_id;

        if ( ! self::is_supported_image_attachment( $attachment_id ) ) {
            self::write_status( $attachment_id, 'unsupported' );
            return [
                'status' => 'skipped',
                'sample' => [
                    'attachment_id' => $attachment_id,
                    'status'        => 'unsupported',
                ],
            ];
        }

        $source = self::get_source_file( $attachment_id );
        if ( is_wp_error( $source ) ) {
            self::write_status( $attachment_id, 'failed' );
            update_post_meta( $attachment_id, self::META_ERROR, $source->get_error_message() );
            return [
                'status' => 'failed',
                'sample' => [
                    'attachment_id' => $attachment_id,
                    'status'        => 'failed',
                    'error'         => $source->get_error_message(),
                ],
            ];
        }

        try {
        // A picture over the size limits is refused from its header before any profile decodes it. Retrying cannot help.
        if ( IARF_Media_Picture_Limits::is_raster_mime( (string) get_post_mime_type( $attachment_id ) ) ) {
            $measured = IARF_Media_Picture_Limits::inspect( (string) $source['path'] );
            if ( is_wp_error( $measured ) ) {
                self::write_status( $attachment_id, 'failed' );
                update_post_meta( $attachment_id, self::META_ERROR, $measured->get_error_message() );
                return [
                    'status'    => 'failed',
                    'permanent' => true,
                    'sample'    => [
                        'attachment_id' => $attachment_id,
                        'status'        => 'failed',
                        'error'         => $measured->get_error_message(),
                    ],
                ];
            }
        }
        $fingerprint = self::build_fingerprint( $source );
        $existing = self::get_registry( $attachment_id );
        if ( ! $force && self::registry_matches_source( $existing, $fingerprint ) ) {
            $synced = self::sync_canonical_variants( $attachment_id, $existing );
            if ( is_wp_error( $synced ) ) {
                self::write_status( $attachment_id, 'failed' );
                update_post_meta( $attachment_id, self::META_ERROR, $synced->get_error_message() );
                return [
                    'status' => 'failed',
                    'sample' => [
                        'attachment_id' => $attachment_id,
                        'status'        => 'failed',
                        'error'         => $synced->get_error_message(),
                    ],
                ];
            }
            self::write_status( $attachment_id, 'ready' );
            return [
                'status' => 'ready',
                'sample' => [
                    'attachment_id' => $attachment_id,
                    'status'        => 'ready',
                    'cached'        => true,
                ],
            ];
        }

        $visibility = self::get_visibility( $attachment_id );
        $profiles = self::profiles();
        $sample = [
            'attachment_id' => $attachment_id,
            'visibility'    => $visibility,
            'fingerprint'   => $fingerprint,
            'profiles'      => array_keys( $profiles ),
        ];

        if ( $dry_run ) {
            return [
                'status' => 'ready',
                'sample' => $sample,
            ];
        }

        $dir = self::attachment_dir( $attachment_id );
        if ( '' === $dir || ! IARF_Media_Private_Folder::make_dir( $dir ) ) {
            $message = self::folder_refusal_message();
            self::write_status( $attachment_id, 'failed' );
            update_post_meta( $attachment_id, self::META_ERROR, $message );
            return [
                'status' => 'failed',
                'sample' => $sample + [ 'error' => $message ],
            ];
        }

        @file_put_contents( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" );
        @file_put_contents( trailingslashit( $dir ) . '.htaccess', "Deny from all\n" );

        $registry = [
            'attachment_id' => $attachment_id,
            'visibility'    => $visibility,
            'fingerprint'   => $fingerprint,
            'updated_at'    => current_time( 'mysql' ),
            'source'        => [
                'path' => $source['path'],
                'mime' => $source['mime'],
            ],
            'profiles'      => [],
        ];

        foreach ( $profiles as $profile => $definition ) {
            $built = self::build_profile( $attachment_id, $source, $profile, $definition, $dir );
            if ( is_wp_error( $built ) ) {
                self::write_status( $attachment_id, 'failed' );
                update_post_meta( $attachment_id, self::META_ERROR, $built->get_error_message() );
                return [
                    'status' => 'failed',
                    'sample' => $sample + [ 'error' => $built->get_error_message() ],
                ];
            }

            $registry['profiles'][ $profile ] = $built;
        }

        update_post_meta( $attachment_id, self::META_REGISTRY, $registry );
        update_post_meta( $attachment_id, self::META_UPDATED, time() );

        $synced = self::sync_canonical_variants( $attachment_id, $registry );
        if ( is_wp_error( $synced ) ) {
            self::write_status( $attachment_id, 'failed' );
            update_post_meta( $attachment_id, self::META_ERROR, $synced->get_error_message() );
            return [
                'status' => 'failed',
                'sample' => $sample + [ 'error' => $synced->get_error_message() ],
            ];
        }

        // Written last. A picture marked ready before its rows are stored would be queued again by whoever looks at it.
        self::write_status( $attachment_id, 'ready' );
        delete_post_meta( $attachment_id, self::META_ERROR );

        return [
            'status' => 'ready',
            'sample' => $sample,
        ];
        } finally {
            self::cleanup_source_file( $source );
        }
    }

    /** The profile's file, closed to other accounts before its row is recorded. */
    private static function build_profile( $attachment_id, $source, $profile, $definition, $dir ) {
        $built = self::build_profile_file( $attachment_id, $source, $profile, $definition, $dir );
        if ( ! is_wp_error( $built ) && ! empty( $built['path'] ) ) {
            IARF_Media_Private_Folder::protect_file( (string) $built['path'] );
        }
        return $built;
    }

    private static function build_profile_file( $attachment_id, $source, $profile, $definition, $dir ) {
        if ( IARF_Network_Media_SVG_Helper::is_svg_mime( $source['mime'] ) ) {
            $built = IARF_Network_Media_SVG_Helper::build_profile(
                $source['path'],
                $profile,
                $definition,
                $dir,
                sprintf( 'attachment %d', (int) $attachment_id )
            );
            if ( ! is_wp_error( $built ) && ( empty( $built['width'] ) || empty( $built['height'] ) ) ) {
                $svg_metadata = get_post_meta( (int) $attachment_id, IARF_Network_Media_SVG_Helper::META_KEY, true );
                if ( is_array( $svg_metadata ) ) {
                    $built['width'] = (int) ( $svg_metadata['width'] ?? 0 );
                    $built['height'] = (int) ( $svg_metadata['height'] ?? 0 );
                }
            }
            return $built;
        }
        if ( 'email' === $profile ) {
            return IARF_Network_Media_Image_Helper::build_email_profile(
                $source['path'],
                $source['mime'],
                $dir,
                sprintf( 'attachment %d', (int) $attachment_id )
            );
        }
        return IARF_Network_Media_Image_Helper::build_webp_profile(
            $source['path'],
            $source['mime'],
            $profile,
            $definition,
            $dir,
            sprintf( 'attachment %d', (int) $attachment_id )
        );
    }

    public static function filter_rest_attachment( $response, $post, $request ) {
        unset( $request );
        if ( ! ( $response instanceof WP_REST_Response ) ) {
            return $response;
        }

        $attachment_id = (int) $post->ID;
        if ( $attachment_id <= 0 || ! self::is_network_attachment( $attachment_id ) ) {
            return $response;
        }

        $data = $response->get_data();
        if ( ! is_array( $data ) ) {
            return $response;
        }

        $file_url = self::get_file_url( $attachment_id );
        $data['iarf_network_file_url'] = $file_url;
        $data['iarf_viewer_url'] = $file_url;
        $data['source_url'] = $file_url;

        $mime = (string) get_post_mime_type( $attachment_id );
        $is_svg = IARF_Network_Media_SVG_Helper::is_svg_mime( $mime );
        $data['iarf_media_kind'] = $is_svg ? 'diagram' : ( 0 === strpos( $mime, 'image/' ) ? 'photo' : 'file' );
        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        $data['filename'] = sanitize_text_field( (string) ( ! empty( $object['original_name'] )
            ? $object['original_name']
            : wp_basename( (string) get_attached_file( $attachment_id ) ) ) );
        $is_document = 0 !== strpos( $mime, 'image/' ) && 0 !== strpos( $mime, 'video/' );
        $data['iarf_download_url'] = ! $is_document && is_array( $object ) && ( $object['state'] ?? '' ) === 'ready'
            ? IARF_Media_Delivery_Service::download_url_for( $object )
            : esc_url_raw( add_query_arg( 'download', '1', $file_url ) );

        if ( ! wp_attachment_is_image( $attachment_id ) && ! $is_svg ) {
            $response->set_data( $data );
            return $response;
        }

        $display = self::get_display_payload( $attachment_id );
        $data['iarf_network_derivative_status'] = $display['status'];
        $data['iarf_network_derivative_visibility'] = $display['visibility'];
        $data['iarf_network_derivatives'] = $display['profiles'];

        if ( ! isset( $data['media_details'] ) || ! is_array( $data['media_details'] ) ) {
            $data['media_details'] = [];
        }
        if ( ! isset( $data['media_details']['sizes'] ) || ! is_array( $data['media_details']['sizes'] ) ) {
            $data['media_details']['sizes'] = [];
        }

        foreach ( $display['profiles'] as $profile => $profile_data ) {
            $data['media_details']['sizes'][ $profile ] = array_merge(
                $data['media_details']['sizes'][ $profile ] ?? [],
                $profile_data
            );
        }

        foreach ( $data['media_details']['sizes'] as $profile => $profile_data ) {
            if ( ! is_array( $profile_data ) ) {
                continue;
            }

            if ( $is_svg || self::is_protected_app_media_url( $profile_data['source_url'] ?? '' ) ) {
                $data['media_details']['sizes'][ $profile ]['source_url'] = $file_url;
            }
        }

        if ( ! $is_svg ) {
            foreach ( [ 'large', 'card', 'medium', 'thumbnail' ] as $profile ) {
                if ( ! empty( $display['profiles'][ $profile ]['source_url'] ) ) {
                    $data['source_url'] = $display['profiles'][ $profile ]['source_url'];
                    break;
                }
            }
        }

        $response->set_data( $data );
        return $response;
    }

    /**
     * Protected ingests keep their canonical bytes in private storage and
     * are addressed through the delivery service, never through uploads.
     * The classic media library does not use the REST filter above, so its
     * URL, image sizes and thumbnails are rewritten here instead.
     */
    public static function filter_attachment_url( $url, $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 || self::$resolving_protected_url || ! self::is_protected_attachment( $attachment_id ) ) {
            return $url;
        }
        $file_url = self::protected_file_url( $attachment_id );
        return '' !== $file_url ? $file_url : $url;
    }

    public static function filter_attachment_image_src( $image, $attachment_id, $size ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 || self::$resolving_protected_url || ! self::is_protected_attachment( $attachment_id ) ) {
            return $image;
        }
        $file_url = self::protected_file_url( $attachment_id );
        if ( '' === $file_url ) {
            return $image;
        }
        $url = self::protected_profile_url( $attachment_id, $size, $file_url );
        return [
            esc_url_raw( $url ),
            is_array( $image ) ? (int) ( $image[1] ?? 0 ) : 0,
            is_array( $image ) ? (int) ( $image[2] ?? 0 ) : 0,
            is_array( $image ) ? (bool) ( $image[3] ?? true ) : 'full' !== $size,
        ];
    }

    public static function filter_prepare_attachment_for_js( $response, $attachment ) {
        if ( ! is_array( $response ) ) {
            return $response;
        }
        $attachment_id = (int) ( $response['id'] ?? ( is_object( $attachment ) ? ( $attachment->ID ?? 0 ) : 0 ) );
        if ( $attachment_id <= 0 || self::$resolving_protected_url || ! self::is_protected_attachment( $attachment_id ) ) {
            return $response;
        }
        $file_url = self::protected_file_url( $attachment_id );
        if ( '' === $file_url ) {
            return $response;
        }

        $response['url'] = $file_url;
        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if ( is_array( $object ) && ! empty( $object['original_name'] ) ) {
            $response['filename'] = sanitize_text_field( (string) $object['original_name'] );
        }
        if ( isset( $response['sizes'] ) && is_array( $response['sizes'] ) ) {
            foreach ( $response['sizes'] as $size => $size_data ) {
                if ( is_array( $size_data ) && isset( $size_data['url'] ) ) {
                    $response['sizes'][ $size ]['url'] = self::protected_profile_url( $attachment_id, (string) $size, $file_url );
                }
            }
        }
        if ( isset( $response['thumb']['src'] ) ) {
            $response['thumb']['src'] = self::protected_profile_url( $attachment_id, 'thumbnail', $file_url );
        }
        return $response;
    }

    private static function is_protected_attachment( $attachment_id ) {
        if ( '1' === (string) get_post_meta( (int) $attachment_id, '_iarf_protected_source_quarantined', true ) ) {
            return true;
        }
        $attached_file = (string) get_post_meta( (int) $attachment_id, '_wp_attached_file', true );
        if ( '' === $attached_file ) {
            return false;
        }
        $normalized = str_replace( '\\', '/', $attached_file );
        return '/' === $normalized[0] || (bool) preg_match( '/^[A-Za-z]:\//', $normalized );
    }

    private static function protected_file_url( $attachment_id ) {
        if ( self::$resolving_protected_url ) {
            return '';
        }
        self::$resolving_protected_url = true;
        try {
            return self::get_file_url( (int) $attachment_id );
        } finally {
            self::$resolving_protected_url = false;
        }
    }

    private static function protected_profile_url( $attachment_id, $size, $file_url ) {
        $profile = is_array( $size ) ? self::profile_for_dimensions( $size ) : sanitize_key( (string) $size );
        if ( 'full' === $profile || ! in_array( $profile, array_keys( self::profiles() ), true ) ) {
            return $file_url;
        }
        $registry = self::get_registry( (int) $attachment_id );
        if ( self::profile_is_available( $registry, $profile, self::stored_profiles( $attachment_id, $registry ) ) ) {
            $url = self::derivative_url( (int) $attachment_id, $profile );
            if ( '' !== $url ) {
                return $url;
            }
        }
        return $file_url;
    }

    /**
     * The smallest stored variant that covers a size given as width and height, or the original.
     *
     * @param array $size Width and height in pixels, as WordPress accepts them.
     */
    private static function profile_for_dimensions( array $size ): string {
        $longest = max( absint( $size[0] ?? 0 ), absint( $size[1] ?? 0 ) );
        foreach ( [ 'thumbnail', 'medium', 'large' ] as $profile ) {
            if ( $longest > 0 && $longest <= self::profiles()[ $profile ]['width'] ) {
                return $profile;
            }
        }
        return 'full';
    }

    private static function is_protected_app_media_url( $url ) {
        $path = wp_parse_url( (string) $url, PHP_URL_PATH );
        return is_string( $path )
            && (bool) preg_match( '#/wp-content/uploads/(?:iarf-app-media|iarf-activity)/#', rawurldecode( $path ) );
    }

    public static function get_activity_attachment_fields( $attachment_id, $fallback_url = '', $fallback_thumbnail = null ) {
        $attachment_id = (int) $attachment_id;
        $fallback_url = (string) $fallback_url;
        $display = self::get_display_payload( $attachment_id );
        $file_url = self::get_file_url( $attachment_id );
        $mime = (string) get_post_mime_type( $attachment_id );
        $is_svg = IARF_Network_Media_SVG_Helper::is_svg_mime( $mime );

        if ( $is_svg ) {
            $large = $file_url;
            $card = $file_url;
            $thumb = $file_url;
        } else {
            $large = $display['profiles']['large']['source_url'] ?? $file_url;
            $card = $display['profiles']['card']['source_url']
                ?? $display['profiles']['medium']['source_url']
                ?? $file_url;
            $thumb = $display['profiles']['medium']['source_url']
                ?? $display['profiles']['thumbnail']['source_url']
                ?? $file_url;
        }

        $metadata = wp_get_attachment_metadata( $attachment_id );
        $width = is_array( $metadata ) ? (int) ( $metadata['width'] ?? 0 ) : 0;
        $height = is_array( $metadata ) ? (int) ( $metadata['height'] ?? 0 ) : 0;
        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        $download_url = is_array( $object ) && ( $object['state'] ?? '' ) === 'ready'
            ? IARF_Media_Delivery_Service::download_url_for( $object )
            : esc_url_raw( add_query_arg( 'download', '1', $file_url ) );

        return [
            'url'                => $large ?: $file_url ?: $fallback_url,
            'original_url'       => $file_url ?: $fallback_url,
            'card_url'           => $card ?: $large ?: $file_url ?: $fallback_url,
            'thumbnail'          => $thumb ? esc_url_raw( $thumb ) : null,
            'viewer_url'         => esc_url_raw( $file_url ?: $fallback_url ),
            'download_url'       => esc_url_raw( $download_url ?: $file_url ?: $fallback_url ),
            'media_kind'         => $is_svg ? 'diagram' : 'photo',
            'width'              => $width,
            'height'             => $height,
            'aspect_ratio'       => $width > 0 && $height > 0 ? $width / $height : null,
            'derivative_status'  => $display['status'],
            'derivative_profiles'=> array_keys( $display['profiles'] ),
        ];
    }

    public static function get_display_payload( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        $visibility = self::get_visibility( $attachment_id );
        $audit = self::get_audit_payload( $attachment_id );
        $registry = self::get_registry( $attachment_id );

        $payload = [
            'status'    => (string) ( $audit['status'] ?? 'pending' ),
            'visibility'=> $visibility,
            'profiles'  => [],
        ];

        // A stale or rebuilding picture keeps answering with the variants it has; the new ones are queued as before.
        if ( 'stale' === $payload['status'] && empty( $audit['queued'] ) ) {
            self::queue_attachment( $attachment_id, 'stale_profile_schema', false );
        }
        if ( $payload['status'] !== 'ready' && ! self::keeps_older_variants( $payload['status'] ) ) {
            return $payload;
        }

        $stored = self::stored_profiles( $attachment_id, $registry );
        foreach ( (array) ( $registry['profiles'] ?? [] ) as $profile => $profile_data ) {
            if ( empty( $profile_data['path'] ) || ! self::profile_is_available( $registry, $profile, $stored ) ) {
                continue;
            }

            $payload['profiles'][ $profile ] = [
                'file'       => basename( $profile_data['path'] ),
                'width'      => ! empty( $profile_data['width'] ) ? (int) $profile_data['width'] : 0,
                'height'     => ! empty( $profile_data['height'] ) ? (int) $profile_data['height'] : 0,
                'mime_type'  => sanitize_mime_type( (string) ( $profile_data['mime_type'] ?? 'image/webp' ) ),
                'filesize'   => ! empty( $profile_data['bytes'] ) ? (int) $profile_data['bytes'] : (int) @filesize( $profile_data['path'] ),
                'source_url' => self::derivative_url( $attachment_id, $profile ),
            ];
        }

        if ( ! empty( $payload['profiles'] ) ) {
            $payload['status'] = 'ready';
        }

        return $payload;
    }

    public static function get_audit_payload( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        $meta_status = sanitize_key( (string) get_post_meta( $attachment_id, self::META_STATUS, true ) );
        $registry = self::get_registry( $attachment_id );
        $stored = self::stored_profiles( $attachment_id, $registry );
        $audit = [
            'status'               => 'pending',
            'meta_status'          => $meta_status,
            'queued'               => in_array( $meta_status, [ 'queued', 'retrying' ], true ),
            'registry_ready'       => self::registry_is_ready( $registry, $stored ),
            'registry_fingerprint' => ! empty( $registry['fingerprint'] ) ? (string) $registry['fingerprint'] : '',
            'fingerprint'          => '',
            'fingerprint_matches'  => false,
            'error'                => (string) get_post_meta( $attachment_id, self::META_ERROR, true ),
        ];

        $mime = (string) get_post_mime_type( $attachment_id );
        $is_svg = IARF_Network_Media_SVG_Helper::is_svg_mime( $mime );
        if ( ! self::is_network_attachment( $attachment_id ) || ( ! wp_attachment_is_image( $attachment_id ) && ! $is_svg ) ) {
            $audit['status'] = 'not_applicable';
            return $audit;
        }

        if ( ! self::is_supported_image_attachment( $attachment_id ) ) {
            $audit['status'] = 'unsupported';
            return $audit;
        }

        $source = self::locate_source( $attachment_id );
        if ( is_wp_error( $source ) ) {
            $audit['status'] = $source->get_error_code() === 'unsupported_source' ? 'unsupported' : 'missing_source';
            $audit['error'] = $source->get_error_message();
            return $audit;
        }

        $audit['fingerprint'] = self::build_fingerprint( $source );
        $audit['fingerprint_matches'] = self::registry_matches_source( $registry, $audit['fingerprint'], $stored );

        if ( $audit['fingerprint_matches'] ) {
            $audit['status'] = 'ready';
            return $audit;
        }

        if ( $audit['queued'] ) {
            $audit['status'] = 'queued';
            return $audit;
        }

        if ( $meta_status === 'failed' ) {
            $audit['status'] = 'failed';
            return $audit;
        }

        if ( $audit['registry_ready'] || $meta_status === 'ready' ) {
            $audit['status'] = 'stale';
            return $audit;
        }

        if ( $meta_status === 'unsupported' ) {
            $audit['status'] = 'unsupported';
        }

        return $audit;
    }

    public static function serve_derivative_route( WP_REST_Request $request ) {
        $attachment_id = (int) $request['id'];
        $profile = sanitize_key( (string) $request['profile'] );
        $viewer_id = self::resolve_route_viewer_id( $request, $attachment_id, $profile );

        if ( ! self::viewer_can_access_attachment( $attachment_id, $viewer_id ) ) {
            return new WP_Error( 'rest_forbidden', 'You do not have access to this derivative.', [ 'status' => 403 ] );
        }

        $audit = self::get_audit_payload( $attachment_id );
        $registry = self::get_registry( $attachment_id );
        if ( ! self::profile_can_be_served( $audit, $registry, $profile ) ) {
            self::queue_missing_profile( $attachment_id, $profile, $audit );
            return new WP_Error( 'derivative_not_ready', 'The requested derivative is not ready yet.', [
                'status'       => $audit['status'] === 'missing_source' ? 404 : 503,
                'audit_status' => $audit['status'],
            ] );
        }

        $path = $registry['profiles'][ $profile ]['path'];
        if ( ! file_exists( $path ) ) {
            self::queue_missing_profile( $attachment_id, $profile, $audit );
            return new WP_Error( 'derivative_missing', 'The requested derivative could not be found.', [ 'status' => 404 ] );
        }

        $cache_control = self::viewer_can_access_attachment( $attachment_id, 0 )
            ? 'public, max-age=0, must-revalidate'
            : 'private, max-age=300';

        nocache_headers();
        $mime_type = sanitize_mime_type( (string) ( $registry['profiles'][ $profile ]['mime_type'] ?? 'image/webp' ) );
        header( 'Content-Type: ' . $mime_type );
        header( 'Content-Length: ' . (string) filesize( $path ) );
        header( 'Cache-Control: ' . $cache_control );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'X-Robots-Tag: noindex, noimageindex' );
        if ( IARF_Network_Media_SVG_Helper::is_svg_mime( $mime_type ) ) {
            IARF_Media_Delivery_Service::send_svg_security_headers();
        }
        readfile( $path );
        exit;
    }

    public static function get_file_url( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( ! self::is_network_attachment( $attachment_id ) ) {
            return (string) wp_get_attachment_url( $attachment_id );
        }

        $mime = (string) get_post_mime_type( $attachment_id );
        if ( 0 !== strpos( $mime, 'image/' ) && 0 !== strpos( $mime, 'video/' ) ) {
            // Documents in replies and email need a durable identity. This
            // route resolves current storage and permissions on every click.
            return esc_url_raw( rest_url( sprintf( 'iarf/v1/media/%d/file', $attachment_id ) ) );
        }

        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if ( is_array( $object ) && ( $object['state'] ?? '' ) === 'ready' ) {
            $url = IARF_Media_Delivery_Service::url_for( $object, 'original' );
            if ( '' !== $url ) return $url;
        }

        return self::file_url( $attachment_id );
    }

    public static function serve_file_route( WP_REST_Request $request ) {
        $attachment_id = (int) $request['id'];
        $viewer_id = self::resolve_route_viewer_id( $request, $attachment_id, 'file' );

        if ( ! self::is_network_attachment( $attachment_id ) ) {
            return new WP_Error( 'network_media_not_found', 'The requested Network media file was not found.', [ 'status' => 404 ] );
        }

        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if ( is_array( $object ) ) {
            if ( ( $object['state'] ?? '' ) !== 'ready' ) {
                return new WP_Error( 'network_media_not_found', 'The requested Network media file was not found.', [ 'status' => 404 ] );
            }
            $url = $request->get_param( 'download' )
                ? IARF_Media_Delivery_Service::download_url_for( $object, $viewer_id )
                : IARF_Media_Delivery_Service::url_for( $object, 'original', $viewer_id );
            if ( '' === $url ) {
                return new WP_Error( 'rest_forbidden', 'You do not have access to this media file.', [ 'status' => 403 ] );
            }
            return new WP_REST_Response( null, 302, [
                'Location'        => $url,
                'Cache-Control'   => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
            ] );
        }

        if ( ! self::viewer_can_access_attachment( $attachment_id, $viewer_id ) ) {
            return new WP_Error( 'rest_forbidden', 'You do not have access to this media file.', [ 'status' => 403 ] );
        }

        $file_path = get_attached_file( $attachment_id );
        $real_file = $file_path ? realpath( $file_path ) : false;
        $uploads = wp_upload_dir();
        $real_uploads = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
        if ( ! $real_file || ! is_file( $real_file ) || ! $real_uploads ) {
            return new WP_Error( 'network_media_file_missing', 'The requested Network media file is missing.', [ 'status' => 404 ] );
        }

        $uploads_prefix = trailingslashit( wp_normalize_path( $real_uploads ) );
        $normalized_file = wp_normalize_path( $real_file );
        if ( strpos( $normalized_file, $uploads_prefix ) !== 0 ) {
            return new WP_Error( 'network_media_path_invalid', 'The requested media path is invalid.', [ 'status' => 403 ] );
        }

        $relative_path = ltrim( substr( $normalized_file, strlen( $uploads_prefix ) ), '/' );
        if ( ! preg_match( '#^(?:iarf-app-media|iarf-activity)/#', $relative_path ) ) {
            return new WP_Error( 'network_media_path_invalid', 'The requested media path is not app-owned.', [ 'status' => 403 ] );
        }

        $mime_type = (string) get_post_mime_type( $attachment_id );
        if ( $mime_type === '' ) {
            $mime_type = 'application/octet-stream';
        }

        $public_attachment = self::viewer_can_access_attachment( $attachment_id, 0 );
        $cache_control = $public_attachment
            ? 'public, max-age=0, must-revalidate'
            : 'private, max-age=300';

        $size = (int) filesize( $real_file );
        $modified = max( 1, (int) filemtime( $real_file ) );
        $etag = '"' . hash( 'sha256', implode( '|', [ $attachment_id, $relative_path, $size, $modified ] ) ) . '"';
        $range_header = trim( (string) $request->get_header( 'range' ) );
        if ( '' === $range_header && isset( $_SERVER['HTTP_RANGE'] ) ) {
            $range_header = trim( (string) wp_unslash( $_SERVER['HTTP_RANGE'] ) );
        }
        $range = IARF_Media_Delivery_Service::parse_range_header( $range_header, $size );
        if ( is_wp_error( $range ) ) {
            status_header( 416 );
            header( 'Content-Range: bytes */' . $size );
            header( 'Accept-Ranges: bytes' );
            exit;
        }

        $handle = fopen( $real_file, 'rb' );
        if ( false === $handle ) {
            return new WP_Error( 'network_media_file_unreadable', 'The requested Network media file could not be read.', [ 'status' => 503 ] );
        }

        $offset = (int) $range['start'];
        $length = (int) $range['length'];
        $partial = ! empty( $range['partial'] );

        nocache_headers();
        status_header( $partial ? 206 : 200 );
        header( 'Content-Type: ' . $mime_type );
        $disposition = $request->get_param( 'download' ) ? 'attachment' : 'inline';
        header( 'Content-Disposition: ' . $disposition . '; filename*=UTF-8\'\'' . rawurlencode( wp_basename( $real_file ) ) );
        header( 'Content-Length: ' . $length );
        header( 'Accept-Ranges: bytes' );
        header( 'Cache-Control: ' . $cache_control );
        header( 'ETag: ' . $etag );
        header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $modified ) . ' GMT' );
        header( 'X-Content-Type-Options: nosniff' );
        $registered = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        IARF_Media_Delivery_Service::send_robots_headers(
            $public_attachment && is_array( $registered )
                && IARF_Media_Access_Policy::is_site_publication( IARF_Media_Registry::get_references( (int) $registered['id'] ) )
        );
        header( 'Referrer-Policy: no-referrer' );
        if ( IARF_Network_Media_SVG_Helper::is_svg_mime( $mime_type ) ) {
            IARF_Media_Delivery_Service::send_svg_security_headers();
        }
        if ( $partial ) {
            header( sprintf( 'Content-Range: bytes %d-%d/%d', $offset, $offset + $length - 1, $size ) );
        }

        if ( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) !== 'HEAD' && $length > 0 ) {
            self::stream_file_range( $handle, $offset, $length );
        }
        fclose( $handle );
        exit;
    }

    private static function stream_file_range( $handle, $offset, $length ) {
        if ( $offset > 0 ) {
            fseek( $handle, $offset );
        }

        $remaining = max( 0, (int) $length );
        while ( $remaining > 0 && ! feof( $handle ) ) {
            $chunk = fread( $handle, min( 1048576, $remaining ) );
            if ( false === $chunk || '' === $chunk ) {
                break;
            }
            echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            $remaining -= strlen( $chunk );
        }
    }

    /** Whether this is a member upload the current user may not open. */
    public static function is_restricted_attachment( int $attachment_id ): bool {
        return self::is_network_attachment( $attachment_id ) && ! self::viewer_can_access_attachment( $attachment_id );
    }

    /** Whether this upload was sent in a private conversation. */
    public static function is_chat_attachment( int $attachment_id ): bool {
        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        return is_array( $object )
            ? IARF_Media_Access_Policy::is_chat_attachment( IARF_Media_Registry::get_references( (int) $object['id'] ) )
            : 'chat_private' === self::get_visibility( $attachment_id );
    }

    /**
     * The decision the file route makes for one attachment. The importer makes the same decision when it copies an
     * app-media file that has no registry object yet.
     */
    public static function viewer_can_access_attachment( $attachment_id, $user_id = null ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 ) {
            return false;
        }

        $user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if ( is_array( $object ) ) {
            return ( $object['state'] ?? '' ) === 'ready'
                && IARF_Media_Access_Policy::can_view_object(
                    $object,
                    IARF_Media_Registry::get_references( (int) $object['id'] ),
                    $user_id
                );
        }

        $activity_ids = function_exists( 'iarf_get_attachment_activity_refs' )
            ? iarf_get_attachment_activity_refs( $attachment_id )
            : [];
        if ( $activity_ids ) {
            // Unmigrated attachments use the same live activity policy as
            // registry objects; historical summary metadata is not a grant.
            $references = array_map( static function( $activity_id ) {
                return [ 'reference_type' => 'activity', 'reference_id' => (int) $activity_id ];
            }, $activity_ids );
            return IARF_Media_Access_Policy::can_view_object( [
                'id'            => $attachment_id,
                'owner_user_id' => (int) get_post_field( 'post_author', $attachment_id ),
                'state'         => 'ready',
            ], $references, $user_id );
        }

        $visibility = self::get_visibility( $attachment_id );
        $author_id = (int) get_post_field( 'post_author', $attachment_id );
        $is_logged_in = $user_id > 0;

        if ( self::visibility_is_public( $visibility ) ) {
            if ( $visibility === 'group_public' ) {
                return self::viewer_can_access_group_context( $attachment_id, true, $user_id );
            }
            return true;
        }

        if ( in_array( $visibility, [ 'members', 'network_members' ], true ) ) {
            return $is_logged_in;
        }

        if ( $visibility === 'group_private' ) {
            return $is_logged_in && self::viewer_can_access_group_context( $attachment_id, false, $user_id );
        }

        // Without a registry object nothing says which conversation the file belongs to, so only its sender opens it.
        if ( $visibility === 'chat_private' ) {
            return $is_logged_in && $author_id === $user_id;
        }

        if ( $visibility === 'admin_private' ) {
            return $user_id > 0 && IARF_Media_Access_Policy::is_media_administrator( $user_id );
        }

        if ( $visibility === 'user_private' ) {
            if ( $user_id > 0 && ( $author_id === $user_id || IARF_Media_Access_Policy::is_media_administrator( $user_id ) ) ) {
                return true;
            }

            return $is_logged_in && self::viewer_can_access_group_context( $attachment_id, false, $user_id );
        }

        return $user_id > 0 && ( $author_id === $user_id || IARF_Media_Access_Policy::is_media_administrator( $user_id ) );
    }

    private static function viewer_can_access_group_context( $attachment_id, $allow_public_group, $user_id ) {
        $attachment_id = (int) $attachment_id;
        $user_id = (int) $user_id;
        $refs = function_exists( 'iarf_get_attachment_activity_refs' ) ? iarf_get_attachment_activity_refs( $attachment_id ) : [];
        foreach ( (array) $refs as $activity_id ) {
            if ( self::viewer_can_access_activity( (int) $activity_id, $allow_public_group, $user_id ) ) {
                return true;
            }
        }

        $object_id = (int) get_post_meta( $attachment_id, IARF_NETWORK_MEDIA_OBJECT_META, true );
        if ( $object_id > 0 && self::viewer_can_access_activity( $object_id, $allow_public_group, $user_id ) ) {
            return true;
        }

        $group_id = (int) get_post_meta( $attachment_id, IARF_NETWORK_MEDIA_GROUP_META, true );
        if ( $group_id <= 0 ) {
            return false;
        }

        if ( $allow_public_group && function_exists( 'iarf_user_has_full_group_access' ) ) {
            return iarf_user_has_full_group_access( $user_id, $group_id );
        }

        return $user_id > 0 && function_exists( 'iarf_user_has_full_group_access' ) && iarf_user_has_full_group_access( $user_id, $group_id );
    }

    private static function viewer_can_access_activity( $activity_id, $allow_public_group, $user_id ) {
        $user_id = (int) $user_id;
        if ( ! class_exists( 'BP_Activity_Activity' ) ) {
            return $user_id > 0;
        }

        $activity = new BP_Activity_Activity( (int) $activity_id );
        if ( empty( $activity->id ) ) {
            return false;
        }

        $root_id = ( $activity->type === 'activity_comment' && ! empty( $activity->item_id ) )
            ? (int) $activity->item_id
            : (int) $activity->id;

        $root = new BP_Activity_Activity( $root_id );
        if ( empty( $root->id ) ) {
            return false;
        }

        if ( $root->component !== 'groups' || empty( $root->item_id ) ) {
            return $user_id > 0;
        }

        $group_id = (int) $root->item_id;
        $topic_title = bp_activity_get_meta( $root_id, 'iarf_topic_title', true );
        $topic_title = function_exists( 'iarf_topic_access_normalize_title' )
            ? iarf_topic_access_normalize_title( $topic_title )
            : sanitize_text_field( (string) $topic_title );

        if ( $topic_title !== '' && function_exists( 'iarf_can_view_group_topic' ) ) {
            return iarf_can_view_group_topic( $user_id, $group_id, $topic_title );
        }

        if ( ! function_exists( 'iarf_user_has_full_group_access' ) ) {
            return $user_id > 0;
        }

        if ( $allow_public_group ) {
            return iarf_user_has_full_group_access( $user_id, $group_id );
        }

        return $user_id > 0 && iarf_user_has_full_group_access( $user_id, $group_id );
    }

    private static function get_visibility( $attachment_id ) {
        $visibility = sanitize_key( (string) get_post_meta( (int) $attachment_id, IARF_NETWORK_MEDIA_VISIBILITY_META, true ) );
        return $visibility !== '' ? $visibility : 'user_private';
    }

    private static function visibility_is_public( $visibility ) {
        return in_array( sanitize_key( (string) $visibility ), [ 'public', 'group_public' ], true );
    }

    /**
     * A Network upload carries the app media mark or lives in an app folder. network_attachment_ids() asks the
     * database for the same two rules, so change both together.
     */
    public static function is_network_attachment( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 || get_post_type( $attachment_id ) !== 'attachment' ) {
            return false;
        }

        if ( get_post_meta( $attachment_id, self::NETWORK_META_KEY, true ) ) {
            return true;
        }

        $attached_file = (string) get_post_meta( $attachment_id, self::NETWORK_FILE_META_KEY, true );
        foreach ( self::NETWORK_FILE_PREFIXES as $prefix ) {
            if ( strpos( $attached_file, $prefix ) === 0 ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every Network upload's attachment ID, from one query. The query is wider than is_network_attachment() where
     * the PHP check is narrower: an empty or "0" mark, and a folder name in another letter case. Each ID is still
     * checked by is_network_attachment(), so the extra rows are dropped there and none is missed.
     *
     * @return int[]
     */
    public static function network_attachment_ids(): array {
        global $wpdb;

        $patterns = array_map(
            static fn( string $prefix ): string => $wpdb->esc_like( $prefix ) . '%',
            self::NETWORK_FILE_PREFIXES
        );
        $file_match = implode( ' OR ', array_fill( 0, count( $patterns ), 'pm.meta_value LIKE %s' ) );
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT pm.post_id
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE p.post_type = %s
               AND ( pm.meta_key = %s OR ( pm.meta_key = %s AND ( {$file_match} ) ) )",
            'attachment',
            self::NETWORK_META_KEY,
            self::NETWORK_FILE_META_KEY,
            ...$patterns
        ) );

        return array_map( 'intval', (array) $ids );
    }

    private static function is_supported_image_attachment( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( ! self::is_network_attachment( $attachment_id ) ) {
            return false;
        }

        $mime = (string) get_post_mime_type( $attachment_id );
        return IARF_Network_Media_SVG_Helper::is_svg_mime( $mime )
            || ( wp_attachment_is_image( $attachment_id ) && IARF_Network_Media_Image_Helper::is_supported_image_mime( $mime ) );
    }

    /**
     * Where a picture's original is, without opening it. One in uploads is identified by its file, a stored one by
     * the checksum and generation in its row: its decrypted copy gets a new name at every read.
     */
    private static function locate_source( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        $path = (string) get_attached_file( $attachment_id );
        $mime = (string) get_post_mime_type( $attachment_id );

        if ( ! IARF_Network_Media_Image_Helper::is_supported_image_mime( $mime )
            && ! IARF_Network_Media_SVG_Helper::is_svg_mime( $mime )
        ) {
            return new WP_Error( 'unsupported_source', sprintf( 'Attachment %d mime type is not supported for image derivatives.', $attachment_id ) );
        }

        $source = [ 'path' => $path, 'mime' => $mime, 'identity' => '', 'object' => null ];
        if ( $path !== '' && file_exists( $path ) ) {
            return $source;
        }

        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if ( ! is_array( $object )
            || ( $object['state'] ?? '' ) !== 'ready'
            || empty( $object['storage_driver'] )
            || empty( $object['storage_key'] )
        ) {
            return new WP_Error( 'missing_source', sprintf( 'Attachment %d source file is missing.', $attachment_id ) );
        }

        $source['path'] = '';
        $source['identity'] = 'stored:' . ( $object['checksum_sha256'] ?? '' ) . ':' . (int) ( $object['source_generation'] ?? 0 );
        $source['object'] = $object;
        return $source;
    }

    /** The original itself, for the job that makes the variants. A stored one is decrypted and its bytes are checked. */
    private static function get_source_file( $attachment_id ) {
        $source = self::locate_source( $attachment_id );
        if ( is_wp_error( $source ) || null === $source['object'] ) return $source;

        $driver = IARF_Media_Storage_Manager::driver( $source['object']['storage_driver'] );
        if ( is_wp_error( $driver ) ) return $driver;
        $materialized = $driver->materialize( $source['object']['storage_key'] );
        if ( is_wp_error( $materialized ) ) return $materialized;
        $path = (string) ( $materialized['path'] ?? '' );
        if ( '' === $path || ! is_file( $path ) ) {
            return new WP_Error( 'missing_source', sprintf( 'Attachment %d canonical source could not be materialized.', $attachment_id ) );
        }
        $source['path'] = $path;
        $source['cleanup'] = ! empty( $materialized['cleanup'] );
        $checksum = hash_file( 'sha256', $path );
        if ( ! is_string( $checksum )
            || ( ! empty( $source['object']['checksum_sha256'] )
                && ! hash_equals( (string) $source['object']['checksum_sha256'], $checksum ) )
        ) {
            self::cleanup_source_file( $source );
            return new WP_Error( 'source_checksum_mismatch', sprintf( 'Attachment %d canonical source checksum is invalid.', $attachment_id ) );
        }
        return $source;
    }

    private static function cleanup_source_file( $source ) {
        if ( is_array( $source ) && ! empty( $source['cleanup'] ) && ! empty( $source['path'] ) && is_file( $source['path'] ) ) {
            wp_delete_file( $source['path'] );
        }
    }

    /**
     * What the derivatives were made from. A local original is fingerprinted by its file, as before; a decrypted
     * copy by the stored original it came from, because its temporary path never matches twice.
     */
    private static function build_fingerprint( array $source ) {
        $source_identity = ! empty( $source['identity'] )
            ? (string) $source['identity']
            : IARF_Network_Media_Image_Helper::build_fingerprint( (string) $source['path'] );
        return md5( $source_identity . '|profile-schema:' . self::PROFILE_SCHEMA_VERSION );
    }

    private static function registry_matches_source( $registry, $fingerprint, ?array $stored = null ) {
        if ( ! self::registry_is_ready( $registry, $stored ) ) {
            return false;
        }
        if ( array_diff( array_keys( self::profiles() ), array_keys( $registry['profiles'] ) ) ) {
            return false;
        }

        return ! empty( $registry['fingerprint'] ) && (string) $registry['fingerprint'] === (string) $fingerprint;
    }

    /**
     * Statuses in which a picture is shown with the variants it has: it is stale, waits to be made again, or could
     * not be made again. An older variant is better than none, and one that is not there is never listed.
     */
    private static function keeps_older_variants( $status ): bool {
        return in_array( (string) $status, [ 'stale', 'queued', 'failed' ], true );
    }

    /** Whether the delivery route can send one variant from the work directory. */
    private static function profile_can_be_served( array $audit, array $registry, string $profile ): bool {
        $status = (string) ( $audit['status'] ?? '' );
        return self::profile_is_available( $registry, $profile, null )
            && ( 'ready' === $status || self::keeps_older_variants( $status ) );
    }

    /**
     * Looking at a picture asks for a missing variant once. One that is waited for, or that could not be made, is
     * asked for again by a change to the picture or by the audit command.
     */
    private static function queue_missing_profile( $attachment_id, string $profile, array $audit ): void {
        if ( isset( self::profiles()[ $profile ] ) && ! in_array( $audit['meta_status'], [ 'queued', 'retrying', 'failed' ], true ) ) {
            self::queue_attachment( $attachment_id, 'missing_derivative', true );
        }
    }

    /**
     * What the rows say about a picture's variants (IARF_Media_Registry::variants_ready()). Null when the original is
     * not stored, or when no variant was ever made.
     *
     * @return array<string,bool>|null
     */
    private static function stored_profiles( $attachment_id, array $registry ): ?array {
        $profiles = array_keys( (array) ( $registry['profiles'] ?? [] ) );
        $object = $profiles ? IARF_Media_Registry::get_object_by_attachment_id( (int) $attachment_id ) : null;
        return is_array( $object ) ? IARF_Media_Registry::variants_ready( $object, $profiles ) : null;
    }

    /** Whether one variant can be sent. Its row decides; without a row it is still only a file in the work directory. */
    private static function profile_is_available( array $registry, string $profile, ?array $stored ): bool {
        $path = (string) ( $registry['profiles'][ $profile ]['path'] ?? '' );
        return $stored[ $profile ] ?? ( '' !== $path && file_exists( $path ) );
    }

    /**
     * Whether every variant is there. The rows say so for a stored original. Without $stored the files in the work
     * directory are looked for: the job stores those files, and a picture that is only in uploads has no rows.
     */
    private static function registry_is_ready( $registry, ?array $stored = null ) {
        if ( ! is_array( $registry ) || empty( $registry['profiles'] ) || ! is_array( $registry['profiles'] ) ) {
            return false;
        }

        foreach ( array_keys( $registry['profiles'] ) as $profile ) {
            $ready = null === $stored
                ? self::profile_is_available( $registry, (string) $profile, null )
                : ! empty( $stored[ $profile ] );
            if ( ! $ready ) {
                return false;
            }
        }

        return true;
    }

    private static function get_registry( $attachment_id ) {
        $registry = get_post_meta( (int) $attachment_id, self::META_REGISTRY, true );
        return is_array( $registry ) ? $registry : [];
    }

    private static function canonical_variants_ready( $attachment_id, $registry ) {
        $object = IARF_Media_Registry::get_object_by_attachment_id( (int) $attachment_id );
        if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' ) return true;
        foreach ( array_keys( (array) ( $registry['profiles'] ?? [] ) ) as $profile ) {
            $variant = IARF_Media_Registry::get_variant( (int) $object['id'], $profile );
            if ( ! is_array( $variant )
                || ( $variant['state'] ?? '' ) !== 'ready'
                || (int) ( $variant['source_generation'] ?? 0 ) !== (int) $object['source_generation']
            ) {
                return false;
            }
            $driver = IARF_Media_Storage_Manager::driver( $variant['storage_driver'] ?? '' );
            if ( is_wp_error( $driver ) || ! $driver->exists( $variant['storage_key'] ?? '' ) ) return false;
        }
        return true;
    }

    private static function sync_canonical_variants( $attachment_id, $registry ) {
        $object = IARF_Media_Registry::get_object_by_attachment_id( (int) $attachment_id );
        if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' ) return true;
        $driver = IARF_Media_Storage_Manager::driver( $object['storage_driver'] ?? '' );
        if ( is_wp_error( $driver ) || ! $driver->is_available() ) {
            return new WP_Error( 'media_variant_storage_unavailable', 'The canonical variant storage driver is unavailable.' );
        }

        foreach ( (array) ( $registry['profiles'] ?? [] ) as $profile => $profile_data ) {
            $path = (string) ( $profile_data['path'] ?? '' );
            if ( '' === $path || ! is_file( $path ) ) {
                return new WP_Error( 'media_variant_source_missing', 'A generated media variant is missing.' );
            }
            $checksum = hash_file( 'sha256', $path );
            $storage_profile = sanitize_key( (string) $profile ) . '-' . substr( $checksum, 0, 12 );
            $storage_key = IARF_Media_Storage_Manager::object_key(
                $object['uuid'],
                $storage_profile,
                (int) $object['source_generation']
            );
            $stored = $driver->put( $storage_key, $path );
            if ( is_wp_error( $stored ) ) return $stored;
            if ( ! hash_equals( $checksum, (string) $stored['checksum_sha256'] ) ) {
                return new WP_Error( 'media_variant_verification_failed', 'Canonical media variant verification failed.' );
            }
            $variant = IARF_Media_Registry::upsert_variant( $object['id'], $profile, [
                'source_generation' => (int) $object['source_generation'],
                'mime_type'         => sanitize_mime_type( (string) ( $profile_data['mime_type'] ?? 'image/webp' ) ),
                'width'             => (int) ( $profile_data['width'] ?? 0 ),
                'height'            => (int) ( $profile_data['height'] ?? 0 ),
                'bytes'             => (int) $stored['bytes'],
                'checksum_sha256'   => $stored['checksum_sha256'],
                'storage_driver'    => $stored['driver'],
                'storage_key'       => $stored['storage_key'],
                'encryption_key_id' => $stored['encryption_key_id'],
                'state'             => 'ready',
                'error'             => '',
            ] );
            if ( is_wp_error( $variant ) ) return $variant;
        }
        return true;
    }

    private static function profiles() {
        return [
            'thumbnail' => [
                'width'   => 150,
                'height'  => 150,
                'crop'    => true,
                'quality' => 80,
            ],
            'medium' => [
                'width'   => 480,
                'height'  => 480,
                'crop'    => false,
                'quality' => 82,
            ],
            'large' => [
                'width'   => 1600,
                'height'  => 1600,
                'crop'    => false,
                'quality' => 84,
            ],
            'card' => [
                'width'   => 960,
                'height'  => 640,
                'crop'    => true,
                'quality' => 82,
            ],
            'email' => [
                'width'   => 600,
                'height'  => 600,
                'crop'    => false,
                'quality' => 82,
            ],
        ];
    }

    /** Why a picture's folder cannot be made: the refusal of the work folder when that is the cause. */
    private static function folder_refusal_message() {
        $refusal = IARF_Media_Storage_Manager::work_refusal();
        return is_wp_error( $refusal ) ? $refusal->get_error_message() : 'Could not create Network derivative directory.';
    }

    private static function attachment_dir( $attachment_id ) {
        $base = self::base_dir();
        return '' === $base ? '' : $base . '/attachment-' . (int) $attachment_id;
    }

    private static function base_dir() {
        return IARF_Media_Storage_Manager::work_dir( 'app-media' );
    }

    private static function derivative_url( $attachment_id, $profile ) {
        $object = IARF_Media_Registry::get_object_by_attachment_id( (int) $attachment_id );
        if ( is_array( $object ) && ( $object['state'] ?? '' ) === 'ready' ) {
            $url = IARF_Media_Delivery_Service::url_for( $object, sanitize_key( (string) $profile ) );
            if ( '' !== $url ) return $url;
        }

        $version = (int) get_post_meta( (int) $attachment_id, self::META_UPDATED, true );
        $profile = sanitize_key( (string) $profile );
        $url = rest_url( sprintf( 'iarf/v1/media/%d/derivative/%s', (int) $attachment_id, $profile ) );
        return self::build_signed_route_url( $url, (int) $attachment_id, $profile, $version );
    }

    private static function file_url( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        $file_path = get_attached_file( $attachment_id );
        $version = $file_path && is_file( $file_path ) ? (int) filemtime( $file_path ) : 0;
        $url = rest_url( sprintf( 'iarf/v1/media/%d/file', $attachment_id ) );
        return self::build_signed_route_url( $url, $attachment_id, 'file', $version );
    }

    private static function build_signed_route_url( $url, $attachment_id, $resource, $version = 0 ) {
        $attachment_id = (int) $attachment_id;
        $resource = sanitize_key( (string) $resource );
        $args = [];
        if ( (int) $version > 0 ) {
            $args['v'] = (int) $version;
        }

        if ( ! self::viewer_can_access_attachment( $attachment_id, 0 ) ) {
            $viewer_id = get_current_user_id();
            if ( $viewer_id > 0 && self::viewer_can_access_attachment( $attachment_id, $viewer_id ) ) {
                $expires = time() + self::SIGNED_URL_TTL;
                $args['viewer'] = $viewer_id;
                $args['expires'] = $expires;
                $args['signature'] = self::route_signature( $attachment_id, $resource, $viewer_id, $expires );
            }
        }

        return esc_url_raw( $args ? add_query_arg( $args, $url ) : $url );
    }

    private static function resolve_route_viewer_id( WP_REST_Request $request, $attachment_id, $resource ) {
        $current_user_id = IARF_Media_URL_Signer::authenticated_viewer_id( $request );
        if ( $current_user_id > 0 ) {
            return $current_user_id;
        }

        $viewer_id = absint( $request->get_param( 'viewer' ) );
        $expires = (int) $request->get_param( 'expires' );
        $signature = sanitize_text_field( (string) $request->get_param( 'signature' ) );
        $now = time();
        if ( $viewer_id <= 0 || $expires < $now || $expires > $now + self::SIGNED_URL_MAX_TTL || strlen( $signature ) !== 64 ) {
            return 0;
        }

        $expected = self::route_signature( (int) $attachment_id, sanitize_key( (string) $resource ), $viewer_id, $expires );
        // An address minted before the account was suspended stops working at once.
        return hash_equals( $expected, $signature ) ? IARF_Media_URL_Signer::approved_viewer_id( $viewer_id ) : 0;
    }

    private static function route_signature( $attachment_id, $resource, $viewer_id, $expires ) {
        $payload = implode( '|', [ (int) $attachment_id, sanitize_key( (string) $resource ), (int) $viewer_id, (int) $expires ] );
        return hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
    }

    public static function cleanup_attachment( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 ) {
            return;
        }

        IARF_Media_Job_Dispatcher::cancel_media_derivative( $attachment_id );

        $dir = self::attachment_dir( $attachment_id );
        if ( is_dir( $dir ) ) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ( $iterator as $item ) {
                if ( $item->isDir() ) {
                    @rmdir( $item->getPathname() );
                } else {
                    @unlink( $item->getPathname() );
                }
            }

            @rmdir( $dir );
        }
    }

}
