<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Group_Avatar_Derivative_Service {
    const GROUPMETA_REGISTRY = 'iarf_group_avatar_derivatives';
    const GROUPMETA_STATUS = 'iarf_group_avatar_derivative_status';
    const GROUPMETA_ERROR = 'iarf_group_avatar_derivative_error';
    const GROUPMETA_UPDATED = 'iarf_group_avatar_derivative_updated_at';
    const GROUPMETA_POLICY_GENERATION = 'iarf_group_avatar_policy_generation';
    const GROUPMETA_POLICY_VISIBILITY = 'iarf_group_avatar_policy_visibility';
    const GROUPMETA_MEDIA_OBJECT_UUID = 'iarf_group_avatar_media_object_uuid';
    const GROUPMETA_STAGED_SOURCE = 'iarf_group_avatar_staged_source';
    const GROUPMETA_JOB_ATTEMPT = 'iarf_group_avatar_media_job_attempt';
    const GROUPMETA_JOB_REASON = 'iarf_group_avatar_media_job_reason';

    private static $hooks_registered = false;
    private static $cli_registered = false;
    private static $resolving_raw_avatar = false;

    public static function register_hooks() {
        if ( self::$hooks_registered ) {
            return;
        }

        self::$hooks_registered = true;

        add_action( 'rest_api_init', [ __CLASS__, 'register_rest_routes' ] );
        add_action( 'groups_avatar_uploaded', [ __CLASS__, 'handle_avatar_changed' ], 10, 1 );
        // The app uploads through the BuddyPress REST route, which does not fire groups_avatar_uploaded.
        add_action( 'bp_rest_attachments_group_avatar_create_item', [ __CLASS__, 'handle_rest_avatar_changed' ], 10, 3 );
        add_action( 'bp_core_delete_existing_avatar', [ __CLASS__, 'handle_avatar_deleted' ], 10, 1 );
        add_action( 'groups_group_after_save', [ __CLASS__, 'handle_group_saved' ], 20, 1 );
        add_filter( 'bp_core_pre_delete_existing_avatar', [ __CLASS__, 'filter_pre_delete_avatar' ], 20, 2 );
        add_filter( 'bp_core_fetch_avatar_url', [ __CLASS__, 'filter_bp_avatar_url' ], 30, 2 );
        add_filter( 'bp_core_fetch_avatar', [ __CLASS__, 'filter_bp_avatar_html' ], 30, 3 );

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            self::register_cli();
        }
    }

    public static function register_rest_routes() {
        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/avatar/(?P<profile>[a-z0-9_-]+)', [
            'methods'             => [ 'GET', 'HEAD' ],
            'callback'            => [ __CLASS__, 'serve_group_avatar_route' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( 'iarf/v1', '/sidebar/groups', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'get_current_user_group_avatar_projection' ],
            'permission_callback' => static function() { return is_user_logged_in(); },
        ] );
    }

    private static function register_cli() {
        if ( self::$cli_registered ) {
            return;
        }

        self::$cli_registered = true;

        WP_CLI::add_command( 'iarf-network-media audit-group-avatars', function( $args, $assoc_args ) {
            unset( $args );
            $stats = IARF_Group_Avatar_Derivative_Service::audit_group_avatars( [
                'limit'             => isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 50,
                'cursor'            => isset( $assoc_args['cursor'] ) ? (int) $assoc_args['cursor'] : 0,
                'write'             => ! empty( $assoc_args['write'] ),
                'force'             => ! empty( $assoc_args['force'] ),
                'group_id'          => isset( $assoc_args['group-id'] ) ? (int) $assoc_args['group-id'] : 0,
                'status_filter'     => $assoc_args['status'] ?? '',
                'visibility_filter' => $assoc_args['visibility'] ?? '',
            ] );
            WP_CLI::line( wp_json_encode( $stats, JSON_PRETTY_PRINT ) );
        } );

        WP_CLI::add_command( 'iarf-network-media protect-private-group-avatar-sources', function( $args, $assoc_args ) {
            unset( $args );
            $stats = IARF_Group_Avatar_Derivative_Service::protect_private_sources( [
                'limit'    => isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 500,
                'cursor'   => isset( $assoc_args['cursor'] ) ? (int) $assoc_args['cursor'] : 0,
                'write'    => ! empty( $assoc_args['write'] ),
                'group_id' => isset( $assoc_args['group-id'] ) ? (int) $assoc_args['group-id'] : 0,
                'purge_cache' => ! empty( $assoc_args['purge-cache'] ),
                'list_urls'   => ! empty( $assoc_args['list-urls'] ),
            ] );
            WP_CLI::line( wp_json_encode( $stats, JSON_PRETTY_PRINT ) );
        } );
    }

    /**
     * Resolve a canonical avatar URL. Read-only projections may opt out of
     * lifecycle synchronization so a failed refresh never performs a write or
     * schedules derivative work.
     */
    public static function get_group_avatar_url( $group_id, $profile = 'thumb', $allow_lifecycle_sync = true ) {
        $group_id = (int) $group_id;
        $profile = self::normalize_profile( $profile );
        if ( $group_id <= 0 ) {
            return '';
        }

        $object = self::get_canonical_object( $group_id );
        if ( is_array( $object ) ) {
            if ( $allow_lifecycle_sync && self::canonical_reference_needs_sync( $group_id, $object ) ) {
                self::sync_canonical_reference( $group_id, $object );
                $object = self::get_canonical_object( $group_id );
            }
            $canonical_url = IARF_Media_Delivery_Service::url_for( $object, $profile );
            if ( '' !== $canonical_url ) return $canonical_url;
        }

        if ( ! $allow_lifecycle_sync ) {
            return self::raw_group_avatar_url( $group_id, $profile );
        }

        $source = self::get_source_file( $group_id, $profile );
        if ( is_wp_error( $source ) ) {
            return self::raw_group_avatar_url( $group_id, $profile );
        }

        self::queue_group_avatar( $group_id, 'requested', false );
        return self::route_url( $group_id, $profile, $source['path'] );
    }

    /**
     * Prime group metadata and all canonical media reads needed by a sidebar
     * projection. This keeps object, reference, and variant reads batched.
     *
     * @param int[] $group_ids
     * @param string[] $profiles
     */
    public static function prime_group_avatars( $group_ids, $profiles = [ 'thumb' ] ) {
        $group_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $group_ids ) ) ) );
        if ( ! $group_ids ) return;

        if ( function_exists( 'bp_update_meta_cache' ) ) {
            bp_update_meta_cache( $group_ids, 'group' );
        }

        $uuids = [];
        foreach ( $group_ids as $group_id ) {
            $uuid = (string) groups_get_groupmeta( $group_id, self::GROUPMETA_MEDIA_OBJECT_UUID, true );
            if ( '' !== $uuid ) $uuids[] = $uuid;
        }

        $profiles = array_values( array_unique( array_filter( array_map( [ __CLASS__, 'normalize_profile' ], (array) $profiles ) ) ) );
        IARF_Media_Registry::prime_objects_by_uuid( $uuids, $profiles ?: [ 'thumb' ] );
    }

    /**
     * Ordered, authenticated sidebar refresh projection. It intentionally
     * avoids lifecycle synchronization and background jobs.
     */
    public static function get_current_user_group_avatar_projection( $request = null ) {
        unset( $request );
        $user_id = get_current_user_id();
        if ( $user_id <= 0 || ! function_exists( 'groups_get_user_groups' ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You must be signed in to view your groups.', 'iarf-network' ), [ 'status' => 401 ] );
        }

        $group_ids = self::ordered_group_ids_for_user( $user_id );
        self::prime_group_avatars( $group_ids, [ 'thumb' ] );

        $groups = [];
        foreach ( $group_ids as $group_id ) {
            $group = self::get_group( $group_id );
            if ( ! $group ) continue;
            $groups[] = [
                'id'     => (int) $group->id,
                'name'   => (string) $group->name,
                'link'   => '/network/groups/' . (string) $group->slug,
                'avatar' => self::get_group_avatar_url( (int) $group->id, 'thumb', false ),
            ];
        }

        $response = rest_ensure_response( $groups );
        $response->header( 'Cache-Control', 'no-store, private' );
        $response->header( 'Vary', 'Cookie' );
        return $response;
    }

    public static function get_group_avatar_fields( $group_id ) {
        $group_id = (int) $group_id;
        $audit = self::get_audit_payload( $group_id );
        $registry = self::get_registry( $group_id );

        $fields = [
            'thumb_url' => self::get_group_avatar_url( $group_id, 'thumb' ),
            'full_url'  => self::get_group_avatar_url( $group_id, 'full' ),
            'derivative_status' => sanitize_key( (string) ( $audit['status'] ?? 'pending' ) ),
            'derivative_profiles' => [],
        ];

        if ( self::registry_is_ready( $registry ) ) {
            $fields['derivative_profiles'] = array_values( array_map( 'sanitize_key', array_keys( $registry['profiles'] ) ) );
        }

        return $fields;
    }

    public static function handle_avatar_changed( $group_id ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) {
            return;
        }

        self::bump_policy_generation( $group_id );
        if ( 'group_private' === self::group_visibility( $group_id ) ) {
            $protected = self::quarantine_private_source( $group_id, true );
            if ( is_wp_error( $protected ) ) {
                self::update_groupmeta_fields( $group_id, [ 'status' => 'failed', 'error' => $protected->get_error_message() ] );
                return;
            }
        }
        self::queue_group_avatar( $group_id, 'avatar_changed', true );
    }

    public static function handle_rest_avatar_changed( $avatar, $response, $request ) {
        unset( $avatar, $response );
        self::handle_avatar_changed( (int) ( $request['group_id'] ?? 0 ) );
    }

    public static function handle_avatar_deleted( $args ) {
        if ( ! is_array( $args ) || ( $args['object'] ?? '' ) !== 'group' ) {
            return;
        }

        $group_id = (int) ( $args['item_id'] ?? 0 );
        if ( $group_id > 0 ) {
            self::delete_canonical_avatar( $group_id );
        }
    }

    public static function filter_pre_delete_avatar( $should_delete, $args ) {
        if ( ! is_array( $args ) || ( $args['object'] ?? '' ) !== 'group' ) return $should_delete;
        $group_id = (int) ( $args['item_id'] ?? 0 );
        if ( $group_id <= 0 && function_exists( 'bp_get_current_group_id' ) ) {
            $group_id = (int) bp_get_current_group_id();
        }
        if ( $group_id <= 0 || ! is_array( self::get_canonical_object( $group_id ) ) || self::has_legacy_source_dir( $group_id ) ) {
            return $should_delete;
        }
        self::delete_canonical_avatar( $group_id );
        return false;
    }

    public static function filter_bp_avatar_url( $url, $params ) {
        if ( self::$resolving_raw_avatar || sanitize_key( (string) ( $params['object'] ?? '' ) ) !== 'group' ) return $url;
        $canonical = self::get_group_avatar_url(
            (int) ( $params['item_id'] ?? 0 ),
            self::normalize_profile( $params['type'] ?? 'thumb' )
        );
        return '' !== $canonical ? $canonical : $url;
    }

    public static function filter_bp_avatar_html( $html, $params, $item_id ) {
        if ( self::$resolving_raw_avatar || sanitize_key( (string) ( $params['object'] ?? '' ) ) !== 'group' ) return $html;
        $canonical = self::get_group_avatar_url( (int) $item_id, self::normalize_profile( $params['type'] ?? 'thumb' ) );
        if ( '' === $canonical ) return $html;
        return preg_replace( '/\bsrc=(["\']).*?\1/i', 'src="' . esc_url( $canonical ) . '"', (string) $html, 1 );
    }

    public static function handle_group_saved( $group ) {
        $group_id = is_object( $group ) ? (int) ( $group->id ?? 0 ) : 0;
        if ( $group_id <= 0 ) {
            return;
        }

        $visibility = self::group_visibility( $group_id );
        $previous = sanitize_key( (string) groups_get_groupmeta( $group_id, self::GROUPMETA_POLICY_VISIBILITY, true ) );
        if ( $previous === '' ) {
            groups_update_groupmeta( $group_id, self::GROUPMETA_POLICY_VISIBILITY, $visibility );
            self::policy_generation( $group_id );
            self::sync_canonical_reference( $group_id );
            self::protect_after_visibility_change( $group_id, $visibility );
            return;
        }

        if ( $previous !== $visibility ) {
            self::bump_policy_generation( $group_id );
            self::sync_canonical_reference( $group_id );
            self::protect_after_visibility_change( $group_id, $visibility );
        }
    }

    public static function queue_group_avatar( $group_id, $reason = 'updated', $force = false ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) {
            return false;
        }

        $source = self::get_source_file( $group_id, 'full' );
        if ( is_wp_error( $source ) ) {
            if ( self::canonical_profiles_ready( $group_id, self::get_registry( $group_id ) ) ) {
                self::update_groupmeta_fields( $group_id, [ 'status' => 'ready', 'error' => '' ] );
                return false;
            }
            self::update_groupmeta_fields( $group_id, [
                'status' => self::source_error_to_status( $source ),
                'error'  => $source->get_error_message(),
            ] );
            return false;
        }

        $fingerprint = IARF_Network_Media_Image_Helper::build_fingerprint( $source['path'] );
        $existing = self::get_registry( $group_id );
        if ( ! $force && self::registry_matches_source( $existing, $fingerprint ) && self::canonical_profiles_ready( $group_id, $existing ) ) {
            self::update_groupmeta_fields( $group_id, [ 'status' => 'ready', 'error' => '' ] );
            return false;
        }

        self::update_groupmeta_fields( $group_id, [ 'status' => 'queued', 'error' => '' ] );
        return IARF_Media_Job_Dispatcher::schedule_group_avatar( $group_id, $reason, 0, 0 );
    }

    public static function process_group_avatar_job( $group_id, $reason = 'updated', $attempt = 0 ) {
        unset( $reason );
        $result = self::process_group_avatar( (int) $group_id, false, false );
        if ( is_array( $result ) && ( $result['status'] ?? '' ) === 'failed' ) {
            self::update_groupmeta_fields( (int) $group_id, [
                'status' => (int) $attempt + 1 >= IARF_Media_Job_Dispatcher::MAX_ATTEMPTS ? 'failed' : 'retrying',
            ] );
        }
        return $result;
    }

    public static function audit_group_avatars( $args = [] ) {
        $args = is_array( $args ) ? $args : [];
        $limit = isset( $args['limit'] ) ? (int) $args['limit'] : 50;
        $cursor = isset( $args['cursor'] ) ? (int) $args['cursor'] : 0;
        $write = ! empty( $args['write'] );
        $force = ! empty( $args['force'] );
        $group_id = isset( $args['group_id'] ) ? (int) $args['group_id'] : 0;
        $status_filter = self::parse_filter_values( $args['status_filter'] ?? '' );
        $visibility_filter = self::parse_filter_values( $args['visibility_filter'] ?? '' );

        $ids = $group_id > 0 ? [ $group_id ] : self::query_group_ids( $limit, $cursor );
        $stats = [
            'success'                   => true,
            'dry_run'                   => ! $write,
            'force'                     => $force,
            'group_id'                  => $group_id,
            'cursor'                    => max( 0, $cursor ),
            'next_cursor'               => $group_id > 0 ? $group_id : ( $ids ? max( $ids ) : max( 0, $cursor ) ),
            'done'                      => $group_id > 0 ? true : count( $ids ) < max( 1, min( 500, $limit ) ),
            'groups_scanned'            => count( $ids ),
            'groups_matched'            => 0,
            'groups_current'            => 0,
            'groups_needing_derivative_backfill' => 0,
            'groups_queued_for_derivatives' => 0,
            'filters'                   => [
                'status'     => $status_filter,
                'visibility' => $visibility_filter,
            ],
            'status'                    => [],
            'visibility'                => [],
            'sample'                    => [],
        ];

        foreach ( $ids as $candidate_group_id ) {
            $candidate_group_id = (int) $candidate_group_id;
            $group = self::get_group( $candidate_group_id );
            if ( ! $group ) {
                continue;
            }

            $visibility = self::group_visibility( $candidate_group_id );
            $derivative_status = self::group_avatar_derivative_status( $candidate_group_id );
            $row_status = self::audit_row_status( $derivative_status );
            $needs_derivative_backfill = $row_status === 'needs_derivative_backfill';
            $matches_filter = self::filter_matches( $row_status, $status_filter )
                && self::filter_matches( $visibility, $visibility_filter );

            $stats['status'][ $row_status ] = ( $stats['status'][ $row_status ] ?? 0 ) + 1;
            $stats['visibility'][ $visibility ] = ( $stats['visibility'][ $visibility ] ?? 0 ) + 1;
            if ( $row_status === 'current' ) {
                $stats['groups_current']++;
            }
            if ( $needs_derivative_backfill ) {
                $stats['groups_needing_derivative_backfill']++;
            }
            if ( $matches_filter ) {
                $stats['groups_matched']++;
            }

            if ( $matches_filter && count( $stats['sample'] ) < 10 ) {
                $audit = self::get_audit_payload( $candidate_group_id );
                $stats['sample'][] = [
                    'group_id'             => $candidate_group_id,
                    'group_name'           => stripslashes( (string) $group->name ),
                    'status'               => $row_status,
                    'visibility'           => $visibility,
                    'derivative_status'    => $derivative_status,
                    'queued'               => ! empty( $audit['queued'] ),
                    'registry_ready'       => ! empty( $audit['registry_ready'] ),
                    'fingerprint_matches'  => ! empty( $audit['fingerprint_matches'] ),
                    'derivative_error'     => (string) ( $audit['error'] ?? '' ),
                ];
            }

            if ( $write && $matches_filter && class_exists( 'IARF_Group_Avatar_Derivative_Service' ) && ( $force || $needs_derivative_backfill ) ) {
                $queued = $force
                    ? self::queue_group_avatar( $candidate_group_id, 'audit_backfill_force', true )
                    : self::queue_group_avatar( $candidate_group_id, 'audit_backfill', false );

                if ( $queued ) {
                    $stats['groups_queued_for_derivatives']++;
                }
            }
        }

        ksort( $stats['status'] );
        ksort( $stats['visibility'] );

        return $stats;
    }

    public static function get_audit_payload( $group_id ) {
        $group_id = (int) $group_id;
        $meta_status = sanitize_key( (string) groups_get_groupmeta( $group_id, self::GROUPMETA_STATUS, true ) );
        $registry = self::get_registry( $group_id );
        $audit = [
            'status'               => 'pending',
            'meta_status'          => $meta_status,
            'queued'               => self::is_group_queued( $group_id ),
            'registry_ready'       => self::registry_is_ready( $registry ),
            'registry_fingerprint' => ! empty( $registry['fingerprint'] ) ? (string) $registry['fingerprint'] : '',
            'fingerprint'          => '',
            'fingerprint_matches'  => false,
            'error'                => (string) groups_get_groupmeta( $group_id, self::GROUPMETA_ERROR, true ),
        ];

        if ( ! self::group_has_local_avatar( $group_id ) ) {
            $audit['status'] = 'not_applicable';
            return $audit;
        }

        $source = self::get_source_file( $group_id, 'full' );
        if ( is_wp_error( $source ) ) {
            $audit['status'] = self::source_error_to_status( $source );
            $audit['error'] = $source->get_error_message();
            return $audit;
        }

        $audit['fingerprint'] = IARF_Network_Media_Image_Helper::build_fingerprint( $source['path'] );
        $audit['fingerprint_matches'] = self::registry_matches_source( $registry, $audit['fingerprint'] );

        if ( $audit['fingerprint_matches'] ) {
            $audit['status'] = 'ready';
            return $audit;
        }

        if ( $audit['queued'] || $meta_status === 'queued' ) {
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

    public static function serve_group_avatar_route( WP_REST_Request $request ) {
        $group_id = (int) $request['id'];
        $profile = self::normalize_profile( (string) $request['profile'] );
        $policy_generation = self::policy_generation( $group_id );
        $viewer_id = IARF_Media_URL_Signer::resolve_viewer_id( $request, 'group_avatar', $group_id, $profile, $policy_generation );

        if ( ! self::viewer_can_access_group( $group_id, $viewer_id ) ) {
            return new WP_Error( 'avatar_not_found', __( 'The requested group avatar was not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $source = self::get_source_file( $group_id, $profile );
        if ( is_wp_error( $source ) ) {
            return new WP_Error( 'avatar_missing', $source->get_error_message(), [
                'status' => $source->get_error_code() === 'missing_source' ? 404 : 503,
            ] );
        }

        $audit = self::get_audit_payload( $group_id );
        $registry = self::get_registry( $group_id );
        $path = $source['path'];
        $mime = $source['mime'];

        if ( $audit['status'] === 'ready' && self::registry_is_ready( $registry ) && ! empty( $registry['profiles'][ $profile ]['path'] ) && file_exists( $registry['profiles'][ $profile ]['path'] ) ) {
            $path = $registry['profiles'][ $profile ]['path'];
            $mime = 'image/webp';
        } else {
            self::queue_group_avatar( $group_id, 'missing_derivative', false );
        }

        $cache_control = self::group_visibility( $group_id ) === 'group_public'
            ? 'public, max-age=60, must-revalidate'
            : 'private, max-age=300';

        $modified = (int) filemtime( $path );
        $size = (int) filesize( $path );
        $etag = sprintf( '"%x-%x"', $modified, $size );
        $if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';
        $if_modified_since = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? strtotime( (string) wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) : false;

        if ( $if_none_match === $etag || ( false !== $if_modified_since && $if_modified_since >= $modified ) ) {
            status_header( 304 );
            header( 'ETag: ' . $etag );
            header( 'Cache-Control: ' . $cache_control );
            exit;
        }

        header( 'Content-Type: ' . $mime );
        header( 'Content-Length: ' . (string) $size );
        header( 'Cache-Control: ' . $cache_control );
        header( 'ETag: ' . $etag );
        header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $modified ) . ' GMT' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'X-Robots-Tag: noindex, noimageindex' );
        if ( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) !== 'HEAD' ) {
            readfile( $path );
        }
        exit;
    }

    private static function process_group_avatar( $group_id, $dry_run = false, $force = false ) {
        $group_id = (int) $group_id;
        $group = self::get_group( $group_id );
        if ( ! $group ) {
            return [
                'status' => 'skipped',
                'sample' => [
                    'group_id' => $group_id,
                    'status'   => 'missing_group',
                ],
            ];
        }

        if ( ! self::group_has_local_avatar( $group_id ) ) {
            if ( self::canonical_profiles_ready( $group_id, self::get_registry( $group_id ) ) ) {
                self::update_groupmeta_fields( $group_id, [ 'status' => 'ready', 'error' => '' ] );
                return [
                    'status' => 'ready',
                    'sample' => [ 'group_id' => $group_id, 'status' => 'canonical_only' ],
                ];
            }
            self::update_groupmeta_fields( $group_id, [ 'status' => 'not_applicable', 'error' => '' ] );
            return [
                'status' => 'skipped',
                'sample' => [
                    'group_id' => $group_id,
                    'status'   => 'not_applicable',
                ],
            ];
        }

        $source = self::get_source_file( $group_id, 'full' );
        $sample = [
            'group_id'   => $group_id,
            'group_name' => stripslashes( (string) $group->name ),
            'visibility' => self::group_visibility( $group_id ),
            'profiles'   => array_keys( self::profile_definitions() ),
        ];

        if ( is_wp_error( $source ) ) {
            self::update_groupmeta_fields( $group_id, [
                'status' => self::source_error_to_status( $source ),
                'error'  => $source->get_error_message(),
            ] );

            return [
                'status' => 'failed',
                'sample' => $sample + [ 'error' => $source->get_error_message() ],
            ];
        }

        $fingerprint = IARF_Network_Media_Image_Helper::build_fingerprint( $source['path'] );
        $existing = self::get_registry( $group_id );
        if ( ! $force && self::registry_matches_source( $existing, $fingerprint ) ) {
            if ( $dry_run ) {
                return [
                    'status' => 'ready',
                    'sample' => $sample + [ 'cached' => true ],
                ];
            }
            $canonical = self::sync_canonical_storage( $group_id, $source, $existing );
            if ( is_wp_error( $canonical ) ) {
                self::update_groupmeta_fields( $group_id, [ 'status' => 'failed', 'error' => $canonical->get_error_message() ] );
                return [
                    'status' => 'failed',
                    'sample' => $sample + [ 'error' => $canonical->get_error_message() ],
                ];
            }
            $protected = self::protect_canonical_private_source( $group_id );
            if ( is_wp_error( $protected ) ) {
                self::update_groupmeta_fields( $group_id, [ 'status' => 'failed', 'error' => $protected->get_error_message() ] );
                return [ 'status' => 'failed', 'sample' => $sample + [ 'error' => $protected->get_error_message() ] ];
            }
            self::update_groupmeta_fields( $group_id, [ 'status' => 'ready', 'error' => '' ] );
            return [
                'status' => 'ready',
                'sample' => $sample + [ 'cached' => true ],
            ];
        }

        if ( $dry_run ) {
            return [
                'status' => 'ready',
                'sample' => $sample + [ 'fingerprint' => $fingerprint ],
            ];
        }

        $dir = self::derivative_dir( $group_id );
        if ( '' === $dir || ! IARF_Media_Private_Folder::make_dir( $dir ) ) {
            $message = 'Could not create group avatar derivative directory.';
            self::update_groupmeta_fields( $group_id, [ 'status' => 'failed', 'error' => $message ] );
            return [
                'status' => 'failed',
                'sample' => $sample + [ 'error' => $message ],
            ];
        }

        @file_put_contents( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" );
        @file_put_contents( trailingslashit( $dir ) . '.htaccess', "Deny from all\n" );

        $registry = [
            'group_id'     => $group_id,
            'visibility'   => self::group_visibility( $group_id ),
            'fingerprint'  => $fingerprint,
            'updated_at'   => current_time( 'mysql' ),
            'source'       => [
                'path' => $source['path'],
                'mime' => $source['mime'],
            ],
            'profiles'     => [],
        ];

        foreach ( self::profile_definitions() as $profile => $definition ) {
            $built = IARF_Network_Media_Image_Helper::build_webp_profile(
                $source['path'],
                $source['mime'],
                $profile,
                $definition,
                $dir,
                sprintf( 'group avatar %d', $group_id )
            );
            if ( is_wp_error( $built ) ) {
                self::update_groupmeta_fields( $group_id, [ 'status' => 'failed', 'error' => $built->get_error_message() ] );
                return [
                    'status' => 'failed',
                    'sample' => $sample + [ 'error' => $built->get_error_message() ],
                ];
            }

            $registry['profiles'][ $profile ] = $built;
        }

        $canonical = self::sync_canonical_storage( $group_id, $source, $registry );
        if ( is_wp_error( $canonical ) ) {
            self::update_groupmeta_fields( $group_id, [ 'status' => 'failed', 'error' => $canonical->get_error_message() ] );
            return [
                'status' => 'failed',
                'sample' => $sample + [ 'error' => $canonical->get_error_message() ],
            ];
        }

        $protected = self::protect_canonical_private_source( $group_id );
        if ( is_wp_error( $protected ) ) {
            self::update_groupmeta_fields( $group_id, [ 'status' => 'failed', 'error' => $protected->get_error_message() ] );
            return [ 'status' => 'failed', 'sample' => $sample + [ 'error' => $protected->get_error_message() ] ];
        }

        self::update_groupmeta_fields( $group_id, [
            'status'  => 'ready',
            'error'   => '',
            'registry'=> $registry,
            'updated' => current_time( 'mysql' ),
        ] );

        return [
            'status' => 'ready',
            'sample' => $sample,
        ];
    }

    public static function private_source_status() {
        $stats = [ 'private_groups_with_avatar' => 0, 'exposed' => 0, 'protected' => 0, 'not_ready' => 0, 'exposed_group_ids' => [] ];
        $cursor = 0;
        do {
            $ids = self::query_group_ids( 500, $cursor );
            foreach ( $ids as $group_id ) {
                $cursor = max( $cursor, (int) $group_id );
                if ( 'group_private' !== self::group_visibility( $group_id ) ) continue;
                $object = self::get_canonical_object( $group_id );
                $has_exposed = self::has_legacy_source_dir( $group_id );
                if ( ! $has_exposed && ! is_array( $object ) ) continue;
                $stats['private_groups_with_avatar']++;
                if ( $has_exposed ) {
                    $stats['exposed']++;
                    if ( count( $stats['exposed_group_ids'] ) < 20 ) $stats['exposed_group_ids'][] = (int) $group_id;
                } elseif ( self::canonical_profiles_ready( $group_id, self::get_registry( $group_id ) ) ) {
                    $stats['protected']++;
                } else {
                    $stats['not_ready']++;
                }
            }
        } while ( count( $ids ) === 500 );
        return $stats;
    }

    public static function protect_private_sources( $args = [] ) {
        $args = wp_parse_args( $args, [
            'limit' => 500, 'cursor' => 0, 'write' => false, 'group_id' => 0,
            'purge_cache' => false, 'list_urls' => false,
        ] );
        $limit = max( 1, min( 500, (int) $args['limit'] ) );
        $ids = (int) $args['group_id'] > 0
            ? [ (int) $args['group_id'] ]
            : self::query_group_ids( $limit, max( 0, (int) $args['cursor'] ) );
        $stats = [
            'success' => true, 'dry_run' => ! $args['write'], 'scanned' => 0, 'eligible' => 0,
            'protected' => 0, 'already_protected' => 0, 'not_ready' => 0, 'failed' => 0,
            'purge_url_count' => 0, 'cache_purge' => [ 'requested' => (bool) $args['purge_cache'], 'purged' => 0, 'errors' => [] ],
            'next_cursor' => $ids ? max( $ids ) : (int) $args['cursor'],
            'done' => (int) $args['group_id'] > 0 || count( $ids ) < $limit, 'sample' => [],
        ];
        $purge_urls = [];
        foreach ( $ids as $group_id ) {
            $stats['scanned']++;
            if ( 'group_private' !== self::group_visibility( $group_id ) ) continue;
            if ( ! self::has_legacy_source_dir( $group_id ) ) {
                $stats['already_protected']++;
                $purge_urls = array_merge( $purge_urls, self::quarantined_source_urls( $group_id ) );
                continue;
            }
            $purge_urls = array_merge( $purge_urls, self::legacy_source_urls( $group_id ) );
            $stats['eligible']++;
            if ( ! self::canonical_profiles_ready( $group_id, self::get_registry( $group_id ) ) ) {
                $stats['not_ready']++;
                continue;
            }
            $status = 'would_protect';
            if ( $args['write'] ) {
                $result = self::quarantine_private_source( $group_id, false );
                if ( is_wp_error( $result ) ) {
                    $status = 'failed';
                    $stats['failed']++;
                    $stats['success'] = false;
                } else {
                    $status = 'protected';
                    $stats['protected']++;
                }
            }
            if ( count( $stats['sample'] ) < 20 ) $stats['sample'][] = [ 'group_id' => (int) $group_id, 'status' => $status ];
        }
        $purge_urls = array_values( array_unique( array_filter( $purge_urls ) ) );
        sort( $purge_urls, SORT_STRING );
        $stats['purge_url_count'] = count( $purge_urls );
        if ( $args['list_urls'] ) $stats['purge_urls'] = $purge_urls;
        if ( $args['purge_cache'] && $args['write'] && $purge_urls ) {
            if ( ! class_exists( 'IARF_Platform_Cache' ) ) {
                $stats['cache_purge']['errors'][] = 'The ' . iarf_network_short_name() . ' platform cache helper is unavailable.';
            } else {
                foreach ( array_chunk( $purge_urls, 30 ) as $batch ) {
                    $result = IARF_Platform_Cache::purge_urls( $batch );
                    if ( is_wp_error( $result ) ) {
                        $stats['cache_purge']['errors'][] = $result->get_error_message();
                    } else {
                        $stats['cache_purge']['purged'] += count( $batch );
                    }
                }
            }
            if ( $stats['cache_purge']['errors'] ) {
                $stats['success'] = false;
            }
        }
        return $stats;
    }

    private static function query_group_ids( $limit = 50, $cursor = 0 ) {
        global $wpdb;
        $bp = buddypress();
        $limit = max( 1, min( 500, (int) $limit ) );
        $cursor = max( 0, (int) $cursor );

        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id
             FROM {$bp->groups->table_name}
             WHERE id > %d
             ORDER BY id ASC
             LIMIT %d",
            $cursor,
            $limit
        ) ) );
    }

    private static function sync_canonical_storage( $group_id, $source, $registry ) {
        $group_id = (int) $group_id;
        $source_path = (string) ( $source['path'] ?? '' );
        if ( $group_id <= 0 || '' === $source_path || ! is_file( $source_path ) ) {
            return new WP_Error( 'group_avatar_source_missing', __( 'The group avatar source is missing.', 'iarf-network' ) );
        }

        $picture = IARF_Media_Picture_Copy::prepare( $source_path );
        if ( is_wp_error( $picture ) ) return $picture;
        $stored_path = $picture->path();

        $checksum = hash_file( 'sha256', $stored_path );
        $bytes = (int) filesize( $stored_path );
        $object = self::get_canonical_object( $group_id );
        if ( ! is_array( $object ) ) {
            $object = IARF_Media_Registry::create_object( [
                'owner_user_id'     => self::group_owner_id( $group_id ),
                'kind'              => 'group_avatar',
                'original_name'     => 'group-' . $group_id . '-avatar.' . self::mime_extension( $source['mime'] ?? '' ),
                'mime_type'         => (string) ( $source['mime'] ?? '' ),
                'bytes'             => $bytes,
                'checksum_sha256'   => $checksum,
                'state'             => 'copying',
                'policy_generation' => self::policy_generation( $group_id ),
                'metadata'          => [ 'group_id' => $group_id, 'legacy_public_source_retained' => self::has_legacy_source_dir( $group_id ) ],
            ] );
            if ( is_wp_error( $object ) ) return $object;
            groups_update_groupmeta( $group_id, self::GROUPMETA_MEDIA_OBJECT_UUID, $object['uuid'] );
        }

        $generation = max( 1, (int) $object['source_generation'] );
        if ( ! empty( $object['checksum_sha256'] ) && ! hash_equals( (string) $object['checksum_sha256'], $checksum ) ) {
            $generation++;
        }

        $driver = IARF_Media_Storage_Manager::driver( $object['storage_driver'] ?? '' );
        $storage_current = ! is_wp_error( $driver )
            && $driver->is_available()
            && ( $object['state'] ?? '' ) === 'ready'
            && ! empty( $object['checksum_sha256'] )
            && hash_equals( (string) $object['checksum_sha256'], $checksum )
            && $driver->exists( (string) ( $object['storage_key'] ?? '' ) );
        if ( ! $storage_current ) {
            $driver = IARF_Media_Storage_Manager::preferred_driver();
            if ( is_wp_error( $driver ) ) return $driver;
            $storage_key = IARF_Media_Storage_Manager::object_key( $object['uuid'], 'original', $generation );
            $stored = $driver->put( $storage_key, $stored_path );
            if ( is_wp_error( $stored ) ) return $stored;
            if ( ! hash_equals( $checksum, (string) $stored['checksum_sha256'] ) || $bytes !== (int) $stored['bytes'] ) {
                return new WP_Error( 'group_avatar_storage_verification_failed', __( 'Group avatar storage verification failed.', 'iarf-network' ) );
            }
        } else {
            $stored = [
                'driver'            => $object['storage_driver'],
                'storage_key'       => $object['storage_key'],
                'encryption_key_id' => $object['encryption_key_id'],
            ];
        }

        $object = IARF_Media_Registry::update_object( $object['id'], [
            'owner_user_id'     => self::group_owner_id( $group_id ),
            'original_name'     => 'group-' . $group_id . '-avatar.' . self::mime_extension( $source['mime'] ?? '' ),
            'mime_type'         => (string) ( $source['mime'] ?? '' ),
            'bytes'             => $bytes,
            'checksum_sha256'   => $checksum,
            'storage_driver'    => $stored['driver'],
            'storage_key'       => $stored['storage_key'],
            'encryption_key_id' => $stored['encryption_key_id'],
            'source_generation' => $generation,
            'state'             => 'ready',
            'metadata'          => [ 'group_id' => $group_id, 'legacy_public_source_retained' => self::has_legacy_source_dir( $group_id ) ],
        ] );
        if ( is_wp_error( $object ) ) return $object;

        $reference = self::sync_canonical_reference( $group_id, $object );
        if ( is_wp_error( $reference ) ) return $reference;

        foreach ( (array) ( $registry['profiles'] ?? [] ) as $profile => $profile_data ) {
            $path = (string) ( $profile_data['path'] ?? '' );
            if ( '' === $path || ! is_file( $path ) ) {
                return new WP_Error( 'group_avatar_variant_missing', __( 'A group avatar derivative is missing.', 'iarf-network' ) );
            }
            $variant_checksum = hash_file( 'sha256', $path );
            $variant_key = IARF_Media_Storage_Manager::object_key(
                $object['uuid'],
                sanitize_key( (string) $profile ) . '-' . substr( $variant_checksum, 0, 12 ),
                $generation
            );
            $variant_stored = $driver->put( $variant_key, $path );
            if ( is_wp_error( $variant_stored ) ) return $variant_stored;
            if ( ! hash_equals( $variant_checksum, (string) $variant_stored['checksum_sha256'] ) ) {
                return new WP_Error( 'group_avatar_variant_verification_failed', __( 'Group avatar derivative verification failed.', 'iarf-network' ) );
            }
            $variant = IARF_Media_Registry::upsert_variant( $object['id'], $profile, [
                'source_generation' => $generation,
                'mime_type'         => 'image/webp',
                'width'             => (int) ( $profile_data['width'] ?? 0 ),
                'height'            => (int) ( $profile_data['height'] ?? 0 ),
                'bytes'             => (int) $variant_stored['bytes'],
                'checksum_sha256'   => $variant_stored['checksum_sha256'],
                'storage_driver'    => $variant_stored['driver'],
                'storage_key'       => $variant_stored['storage_key'],
                'encryption_key_id' => $variant_stored['encryption_key_id'],
                'state'             => 'ready',
                'error'             => '',
            ] );
            if ( is_wp_error( $variant ) ) return $variant;
        }

        groups_update_groupmeta( $group_id, self::GROUPMETA_MEDIA_OBJECT_UUID, $object['uuid'] );
        return $object;
    }

    private static function get_canonical_object( $group_id ) {
        $uuid = (string) groups_get_groupmeta( (int) $group_id, self::GROUPMETA_MEDIA_OBJECT_UUID, true );
        return '' !== $uuid ? IARF_Media_Registry::get_object_by_uuid( $uuid ) : null;
    }

    private static function sync_canonical_reference( $group_id, $object = null ) {
        $object = is_array( $object ) ? $object : self::get_canonical_object( $group_id );
        if ( ! is_array( $object ) ) return false;
        return IARF_Media_Registry::upsert_reference( $object['id'], [
            'reference_type' => 'group_avatar',
            'reference_id'   => (int) $group_id,
            'role'           => 'display',
            'visibility'     => self::group_visibility( $group_id ),
            'owner_user_id'  => self::group_owner_id( $group_id ),
            'group_id'       => (int) $group_id,
        ] );
    }

    private static function canonical_reference_needs_sync( $group_id, $object ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 || ! is_array( $object ) ) return false;

        $expected_visibility = self::group_visibility( $group_id );
        $expected_owner_id = self::group_owner_id( $group_id );
        foreach ( IARF_Media_Registry::get_references( (int) $object['id'] ) as $reference ) {
            if ( sanitize_key( (string) ( $reference['reference_type'] ?? '' ) ) !== 'group_avatar'
                || (int) ( $reference['reference_id'] ?? 0 ) !== $group_id
                || sanitize_key( (string) ( $reference['role'] ?? '' ) ) !== 'display'
            ) {
                continue;
            }

            return sanitize_key( (string) ( $reference['visibility'] ?? '' ) ) !== $expected_visibility
                || (int) ( $reference['owner_user_id'] ?? 0 ) !== $expected_owner_id
                || (int) ( $reference['group_id'] ?? 0 ) !== $group_id;
        }

        return true;
    }

    private static function canonical_profiles_ready( $group_id, $registry ) {
        $object = self::get_canonical_object( $group_id );
        if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' ) return false;
        $original_driver = IARF_Media_Storage_Manager::driver( $object['storage_driver'] ?? '' );
        if ( is_wp_error( $original_driver ) || ! $original_driver->exists( $object['storage_key'] ?? '' ) ) return false;
        foreach ( array_keys( (array) ( $registry['profiles'] ?? [] ) ) as $profile ) {
            $variant = IARF_Media_Registry::get_variant( $object['id'], $profile );
            if ( ! is_array( $variant )
                || ( $variant['state'] ?? '' ) !== 'ready'
                || (int) ( $variant['source_generation'] ?? 0 ) !== (int) $object['source_generation']
            ) return false;
            $driver = IARF_Media_Storage_Manager::driver( $variant['storage_driver'] ?? '' );
            if ( is_wp_error( $driver ) || ! $driver->exists( $variant['storage_key'] ?? '' ) ) return false;
        }
        return true;
    }

    private static function orphan_canonical_object( $group_id, $reason ) {
        $object = self::get_canonical_object( $group_id );
        if ( ! is_array( $object ) ) return;
        IARF_Media_Registry::delete_all_references( $object['id'] );
        IARF_Media_Registry::update_object( $object['id'], [
            'state'    => 'orphaned',
            'metadata' => [ 'group_id' => (int) $group_id, 'orphaned_at' => time(), 'reason' => sanitize_key( $reason ) ],
        ] );
        groups_delete_groupmeta( (int) $group_id, self::GROUPMETA_MEDIA_OBJECT_UUID );
    }

    private static function group_owner_id( $group_id ) {
        $group = self::get_group( $group_id );
        return $group ? (int) ( $group->creator_id ?? 0 ) : 0;
    }

    private static function mime_extension( $mime ) {
        $map = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp' ];
        return $map[ sanitize_mime_type( (string) $mime ) ] ?? 'img';
    }

    private static function raw_group_avatar_url( $group_id, $profile = 'thumb' ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 || ! function_exists( 'bp_core_fetch_avatar' ) ) {
            return '';
        }

        self::$resolving_raw_avatar = true;
        try {
            return (string) bp_core_fetch_avatar( [
                'item_id' => $group_id,
                'object'  => 'group',
                'type'    => self::normalize_profile( $profile ),
                'html'    => false,
            ] );
        } finally {
            self::$resolving_raw_avatar = false;
        }
    }

    private static function get_source_file( $group_id, $profile = 'full', $allow_staged = true ) {
        $group_id = (int) $group_id;
        $profile = self::normalize_profile( $profile );

        if ( $allow_staged ) {
            $staged = self::get_staged_source( $group_id );
            if ( is_array( $staged ) ) return $staged;
        }

        if ( ! self::group_has_local_avatar( $group_id ) ) {
            return new WP_Error( 'no_local_avatar', sprintf( __( 'Group %d does not have a local avatar.', 'iarf-network' ), $group_id ) );
        }

        if ( ! function_exists( 'bp_core_avatar_upload_path' ) || ! function_exists( 'bp_core_avatar_url' ) ) {
            return new WP_Error( 'unsupported_source', __( 'BuddyPress avatar storage is not available.', 'iarf-network' ) );
        }

        $url = self::raw_group_avatar_url( $group_id, $profile );
        if ( $url === '' ) {
            return new WP_Error( 'missing_source', sprintf( __( 'Group %d avatar URL could not be resolved.', 'iarf-network' ), $group_id ) );
        }

        $clean_url = preg_replace( '/[#?].*$/', '', $url );
        $base_url = untrailingslashit( (string) bp_core_avatar_url() );
        $base_path = untrailingslashit( wp_normalize_path( (string) bp_core_avatar_upload_path() ) );
        $normalized_clean_url = self::normalize_url_for_compare( $clean_url );
        $normalized_base_url = self::normalize_url_for_compare( $base_url );
        if ( $normalized_base_url === '' || $base_path === '' || strpos( $normalized_clean_url, $normalized_base_url ) !== 0 ) {
            return new WP_Error( 'unsupported_source', sprintf( __( 'Group %d avatar is not stored locally.', 'iarf-network' ), $group_id ) );
        }

        $relative_path = substr( $clean_url, strlen( $base_url ) );
        if ( strpos( $relative_path, '/' ) !== 0 ) {
            $relative_path = substr( $normalized_clean_url, strlen( $normalized_base_url ) );
        }
        $path = wp_normalize_path( $base_path . $relative_path );
        if ( $path === '' || ! file_exists( $path ) ) {
            return new WP_Error( 'missing_source', sprintf( __( 'Group %d avatar source file is missing.', 'iarf-network' ), $group_id ) );
        }

        $image = @getimagesize( $path );
        $mime = ! empty( $image['mime'] ) ? (string) $image['mime'] : '';
        if ( ! IARF_Network_Media_Image_Helper::is_supported_image_mime( $mime ) ) {
            return new WP_Error( 'unsupported_source', sprintf( __( 'Group %d avatar mime type is not supported for WebP derivatives.', 'iarf-network' ), $group_id ) );
        }

        return [
            'path' => $path,
            'mime' => $mime,
            'url'  => $url,
        ];
    }

    private static function viewer_can_access_group( $group_id, $user_id = null ) {
        $group = self::get_group( $group_id );
        if ( ! $group ) {
            return false;
        }

        if ( self::group_visibility( $group_id ) === 'group_public' ) {
            return true;
        }

        $user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
        return $user_id > 0
            && function_exists( 'iarf_user_has_full_group_access' )
            && iarf_user_has_full_group_access( $user_id, $group_id );
    }

    private static function get_group( $group_id ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 || ! function_exists( 'groups_get_group' ) ) {
            return null;
        }

        $group = groups_get_group( [ 'group_id' => $group_id ] );
        return ( ! empty( $group ) && ! empty( $group->id ) ) ? $group : null;
    }

    private static function group_visibility( $group_id ) {
        $group = self::get_group( $group_id );
        if ( ! $group ) {
            return 'group_private';
        }

        return ( $group->status ?? '' ) === 'public' ? 'group_public' : 'group_private';
    }

    /** @return int[] */
    private static function ordered_group_ids_for_user( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 || ! function_exists( 'groups_get_user_groups' ) ) return [];

        $group_ids_data = groups_get_user_groups( $user_id );
        $group_ids = ! empty( $group_ids_data['groups'] ) ? array_map( 'absint', (array) $group_ids_data['groups'] ) : [];
        $custom_order = get_user_meta( $user_id, 'iarf_user_group_order', true );
        if ( ! empty( $custom_order ) && is_array( $custom_order ) ) {
            $ordered = array_intersect( array_map( 'absint', $custom_order ), $group_ids );
            $group_ids = array_merge( $ordered, array_diff( $group_ids, $ordered ) );
        }

        return array_values( array_unique( array_filter( $group_ids ) ) );
    }

    private static function group_has_local_avatar( $group_id ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) {
            return false;
        }

        if ( is_array( self::get_staged_source( $group_id ) ) ) return true;

        $url = self::raw_group_avatar_url( $group_id, 'full' );
        $base_url = function_exists( 'bp_core_avatar_url' ) ? untrailingslashit( (string) bp_core_avatar_url() ) : '';
        return $url !== ''
            && $base_url !== ''
            && strpos( self::normalize_url_for_compare( preg_replace( '/[#?].*$/', '', $url ) ), self::normalize_url_for_compare( $base_url ) ) === 0;
    }

    private static function protect_after_visibility_change( $group_id, $visibility ) {
        if ( 'group_private' !== $visibility || ! self::has_legacy_source_dir( $group_id ) ) return;
        $ready = self::canonical_profiles_ready( $group_id, self::get_registry( $group_id ) );
        $protected = self::quarantine_private_source( $group_id, ! $ready );
        if ( is_wp_error( $protected ) ) {
            self::update_groupmeta_fields( $group_id, [ 'status' => 'failed', 'error' => $protected->get_error_message() ] );
            return;
        }
        if ( ! $ready ) self::queue_group_avatar( $group_id, 'visibility_private', true );
    }

    private static function protect_canonical_private_source( $group_id ) {
        if ( 'group_private' !== self::group_visibility( $group_id ) || ! self::has_legacy_source_dir( $group_id ) ) return true;
        return self::quarantine_private_source( $group_id, false );
    }

    private static function quarantine_private_source( $group_id, $stage_source ) {
        if ( 'group_private' !== self::group_visibility( $group_id ) || ! self::has_legacy_source_dir( $group_id ) ) {
            return [ 'status' => 'already_protected' ];
        }
        $source = self::get_source_file( $group_id, 'full', false );
        if ( is_wp_error( $source ) ) return $source;
        $source_dir = wp_normalize_path( dirname( $source['path'] ) );
        $legacy_base = trailingslashit( wp_normalize_path( bp_core_avatar_upload_path() ) ) . 'group-avatars';
        if ( dirname( $source_dir ) !== untrailingslashit( $legacy_base ) || basename( $source_dir ) !== (string) (int) $group_id ) {
            return new WP_Error( 'group_avatar_source_path_invalid', __( 'The legacy group avatar directory is outside the expected uploads path.', 'iarf-network' ) );
        }
        if ( '' === self::quarantine_base_dir() ) return new WP_Error( 'group_avatar_quarantine_unavailable', __( 'The private folder for group avatars cannot be used. Check the folder named in the Site Health report.', 'iarf-network' ) );
        $base = self::quarantine_base_dir() . '/group-' . (int) $group_id;
        if ( ! IARF_Media_Private_Folder::make_dir( $base ) ) return new WP_Error( 'group_avatar_quarantine_create_failed', __( 'Could not create private group avatar staging.', 'iarf-network' ) );
        $destination = trailingslashit( $base ) . gmdate( 'Ymd-His' ) . '-' . substr( wp_generate_uuid4(), 0, 8 );
        $checksum = (string) hash_file( 'sha256', $source['path'] );
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $checksum ) ) {
            return new WP_Error( 'group_avatar_quarantine_checksum_failed', __( 'Could not checksum the private group avatar source.', 'iarf-network' ) );
        }
        if ( ! @rename( $source_dir, $destination ) ) {
            return new WP_Error( 'group_avatar_quarantine_move_failed', __( 'Could not move the private group avatar source out of the webroot.', 'iarf-network' ) );
        }
        @chmod( $destination, 0700 );
        $moved_source = trailingslashit( $destination ) . basename( $source['path'] );
        if ( ! is_file( $moved_source ) || ! hash_equals( $checksum, (string) hash_file( 'sha256', $moved_source ) ) ) {
            @rename( $destination, $source_dir );
            return new WP_Error( 'group_avatar_quarantine_verification_failed', __( 'The private group avatar staging copy could not be verified.', 'iarf-network' ) );
        }
        if ( $stage_source ) {
            groups_update_groupmeta( $group_id, self::GROUPMETA_STAGED_SOURCE, [
                'path' => $moved_source, 'mime' => (string) $source['mime'], 'checksum_sha256' => $checksum,
                'quarantined_at' => time(),
            ] );
        }
        $object = self::get_canonical_object( $group_id );
        if ( is_array( $object ) ) {
            $metadata = is_array( $object['metadata'] ?? null ) ? $object['metadata'] : [];
            $metadata['legacy_public_source_retained'] = false;
            $metadata['legacy_source_quarantined_at'] = time();
            IARF_Media_Registry::update_object( $object['id'], [ 'metadata' => $metadata ] );
        }
        return [ 'status' => 'protected', 'path' => $destination ];
    }

    private static function get_staged_source( $group_id ) {
        $staged = groups_get_groupmeta( (int) $group_id, self::GROUPMETA_STAGED_SOURCE, true );
        if ( ! is_array( $staged ) || empty( $staged['path'] ) ) return null;
        $path = wp_normalize_path( (string) $staged['path'] );
        if ( '' === self::quarantine_base_dir() ) return null;
        $base = trailingslashit( wp_normalize_path( self::quarantine_base_dir() ) );
        if ( 0 !== strpos( $path, $base ) || ! is_file( $path ) ) return null;
        $image = @getimagesize( $path );
        $mime = ! empty( $image['mime'] ) ? (string) $image['mime'] : '';
        if ( ! IARF_Network_Media_Image_Helper::is_supported_image_mime( $mime ) ) return null;
        return [ 'path' => $path, 'mime' => $mime, 'url' => '' ];
    }

    private static function has_legacy_source_dir( $group_id ) {
        if ( ! function_exists( 'bp_core_avatar_upload_path' ) ) return false;
        return is_dir( trailingslashit( (string) bp_core_avatar_upload_path() ) . 'group-avatars/' . (int) $group_id );
    }

    private static function legacy_source_urls( $group_id ) {
        if ( ! function_exists( 'bp_core_avatar_upload_path' ) ) return [];
        $dir = trailingslashit( (string) bp_core_avatar_upload_path() ) . 'group-avatars/' . (int) $group_id;
        return self::source_tree_urls( $dir, $group_id, false );
    }

    private static function quarantined_source_urls( $group_id ) {
        $quarantine = self::quarantine_base_dir();
        if ( '' === $quarantine ) return [];
        $dir = $quarantine . '/group-' . (int) $group_id;
        return self::source_tree_urls( $dir, $group_id, true );
    }

    private static function source_tree_urls( $dir, $group_id, $strip_snapshot ) {
        $dir = untrailingslashit( wp_normalize_path( (string) $dir ) );
        if ( '' === $dir || ! is_dir( $dir ) || ! function_exists( 'bp_core_avatar_url' ) ) return [];
        $urls = [];
        $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
        foreach ( $iterator as $file ) {
            if ( ! $file->isFile() || ! preg_match( '/\.(?:avif|gif|jpe?g|png|webp)$/i', $file->getFilename() ) ) continue;
            $relative = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $dir ) ), '/' );
            if ( $strip_snapshot && false !== strpos( $relative, '/' ) ) {
                $relative = substr( $relative, strpos( $relative, '/' ) + 1 );
            }
            $segments = array_map( 'rawurlencode', explode( '/', $relative ) );
            $urls[] = trailingslashit( (string) bp_core_avatar_url() ) . 'group-avatars/' . (int) $group_id . '/' . implode( '/', $segments );
        }
        return $urls;
    }

    private static function delete_canonical_avatar( $group_id ) {
        self::bump_policy_generation( $group_id );
        IARF_Media_Job_Dispatcher::cancel_group_avatar( $group_id );
        self::orphan_canonical_object( $group_id, 'avatar_deleted' );
        groups_delete_groupmeta( $group_id, self::GROUPMETA_STAGED_SOURCE );
    }

    private static function quarantine_base_dir() {
        return IARF_Media_Storage_Manager::work_dir( 'legacy-group-avatars' );
    }

    private static function route_url( $group_id, $profile, $source_path = '' ) {
        $version = 0;
        $registry = self::get_registry( $group_id );
        if ( ! empty( $registry['profiles'][ $profile ]['path'] ) && file_exists( $registry['profiles'][ $profile ]['path'] ) ) {
            $version = (int) @filemtime( $registry['profiles'][ $profile ]['path'] );
        }

        if ( $version <= 0 && $source_path !== '' && file_exists( $source_path ) ) {
            $version = (int) @filemtime( $source_path );
        }

        $visibility = self::group_visibility( $group_id );
        $viewer_id = $visibility === 'group_public' ? 0 : get_current_user_id();

        return IARF_Media_URL_Signer::build_url(
            rest_url( sprintf( 'iarf/v1/groups/%d/avatar/%s', (int) $group_id, self::normalize_profile( $profile ) ) ),
            'group_avatar',
            (int) $group_id,
            self::normalize_profile( $profile ),
            $viewer_id,
            self::policy_generation( $group_id ),
            $version > 0 ? $version : time()
        );
    }

    private static function policy_generation( $group_id ) {
        $generation = (int) groups_get_groupmeta( (int) $group_id, self::GROUPMETA_POLICY_GENERATION, true );
        if ( $generation <= 0 ) {
            $generation = 1;
            groups_update_groupmeta( (int) $group_id, self::GROUPMETA_POLICY_GENERATION, $generation );
        }
        return $generation;
    }

    private static function bump_policy_generation( $group_id ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) {
            return 0;
        }

        $generation = self::policy_generation( $group_id ) + 1;
        groups_update_groupmeta( $group_id, self::GROUPMETA_POLICY_GENERATION, $generation );
        groups_update_groupmeta( $group_id, self::GROUPMETA_POLICY_VISIBILITY, self::group_visibility( $group_id ) );
        return $generation;
    }

    private static function derivative_base_dir() {
        return IARF_Media_Storage_Manager::work_dir( 'group-avatars' );
    }

    private static function derivative_dir( $group_id ) {
        $base = self::derivative_base_dir();
        return '' === $base ? '' : $base . '/group-' . (int) $group_id;
    }

    private static function profile_definitions() {
        return [
            'thumb' => [
                'width'   => function_exists( 'bp_core_avatar_thumb_width' ) ? (int) bp_core_avatar_thumb_width() : 50,
                'height'  => function_exists( 'bp_core_avatar_thumb_height' ) ? (int) bp_core_avatar_thumb_height() : 50,
                'crop'    => true,
                'quality' => 80,
            ],
            'full' => [
                'width'   => function_exists( 'bp_core_avatar_full_width' ) ? (int) bp_core_avatar_full_width() : 150,
                'height'  => function_exists( 'bp_core_avatar_full_height' ) ? (int) bp_core_avatar_full_height() : 150,
                'crop'    => true,
                'quality' => 84,
            ],
        ];
    }

    private static function normalize_profile( $profile ) {
        return sanitize_key( (string) $profile ) === 'full' ? 'full' : 'thumb';
    }

    private static function get_registry( $group_id ) {
        $registry = groups_get_groupmeta( (int) $group_id, self::GROUPMETA_REGISTRY, true );
        return is_array( $registry ) ? $registry : [];
    }

    private static function registry_matches_source( $registry, $fingerprint ) {
        if ( ! self::registry_is_ready( $registry ) ) {
            return false;
        }

        return ! empty( $registry['fingerprint'] ) && (string) $registry['fingerprint'] === (string) $fingerprint;
    }

    private static function registry_is_ready( $registry ) {
        if ( ! is_array( $registry ) || empty( $registry['profiles'] ) || ! is_array( $registry['profiles'] ) ) {
            return false;
        }

        foreach ( $registry['profiles'] as $profile ) {
            if ( empty( $profile['path'] ) || ! file_exists( $profile['path'] ) ) {
                return false;
            }
        }

        return true;
    }

    private static function is_group_queued( $group_id ) {
        return IARF_Media_Job_Dispatcher::has_group_avatar( $group_id );
    }

    private static function update_groupmeta_fields( $group_id, $fields ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 || ! is_array( $fields ) || empty( $fields ) ) {
            return;
        }

        if ( array_key_exists( 'status', $fields ) ) {
            groups_update_groupmeta( $group_id, self::GROUPMETA_STATUS, sanitize_key( (string) $fields['status'] ) );
        }

        if ( array_key_exists( 'error', $fields ) ) {
            $error = sanitize_textarea_field( (string) $fields['error'] );
            if ( $error === '' ) {
                groups_delete_groupmeta( $group_id, self::GROUPMETA_ERROR );
            } else {
                groups_update_groupmeta( $group_id, self::GROUPMETA_ERROR, $error );
            }
        }

        if ( array_key_exists( 'registry', $fields ) ) {
            groups_update_groupmeta( $group_id, self::GROUPMETA_REGISTRY, is_array( $fields['registry'] ) ? $fields['registry'] : [] );
        }

        if ( array_key_exists( 'updated', $fields ) ) {
            $updated = sanitize_text_field( (string) $fields['updated'] );
            if ( $updated === '' ) {
                groups_delete_groupmeta( $group_id, self::GROUPMETA_UPDATED );
            } else {
                groups_update_groupmeta( $group_id, self::GROUPMETA_UPDATED, $updated );
            }
        }
    }

    private static function source_error_to_status( WP_Error $error ) {
        $code = $error->get_error_code();
        if ( $code === 'no_local_avatar' ) {
            return 'not_applicable';
        }
        if ( $code === 'missing_source' ) {
            return 'missing_source';
        }
        return 'unsupported';
    }

    private static function group_avatar_derivative_status( $group_id ) {
        $audit = self::get_audit_payload( $group_id );
        return sanitize_key( (string) ( $audit['status'] ?? 'pending' ) );
    }

    private static function audit_row_status( $derivative_status ) {
        $derivative_status = sanitize_key( (string) $derivative_status );
        if ( $derivative_status === 'ready' ) {
            return 'current';
        }
        if ( in_array( $derivative_status, [ 'queued', 'failed', 'stale', 'pending' ], true ) ) {
            return 'needs_derivative_backfill';
        }
        return $derivative_status !== '' ? $derivative_status : 'pending';
    }

    private static function parse_filter_values( $values ) {
        if ( is_array( $values ) ) {
            return array_values( array_unique( array_filter( array_map( 'sanitize_key', $values ) ) ) );
        }

        if ( ! is_string( $values ) || trim( $values ) === '' ) {
            return [];
        }

        return array_values( array_unique( array_filter( array_map( 'sanitize_key', preg_split( '/[\s,]+/', $values ) ) ) ) );
    }

    private static function filter_matches( $value, $filters ) {
        $value = sanitize_key( (string) $value );
        return empty( $filters ) || in_array( $value, $filters, true );
    }

    private static function normalize_url_for_compare( $url ) {
        return str_replace( [ 'http://', 'https://' ], '//', untrailingslashit( (string) $url ) );
    }
}
