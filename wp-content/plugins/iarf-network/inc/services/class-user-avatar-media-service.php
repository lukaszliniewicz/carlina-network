<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_User_Avatar_Media_Service {
    const META_MASTER_UUID = '_iarf_network_user_avatar_master_uuid';
    const META_DISPLAY_UUID = '_iarf_network_user_avatar_display_uuid';
    private const KIND_MASTER = 'user_avatar_master';
    private const KIND_DISPLAY = 'user_avatar';
    const META_STATUS = '_iarf_network_user_avatar_media_status';
    const META_ERROR = '_iarf_network_user_avatar_media_error';
    const META_JOB_ATTEMPT = '_iarf_network_user_avatar_job_attempt';
    const META_JOB_REASON = '_iarf_network_user_avatar_job_reason';

    private static $hooks_registered = false;
    private static $cli_registered = false;
    private static $url_cache = [];
    private static $display_ready_cache = [];
    private static $queue_attempted = [];

    public static function register_hooks() {
        if ( self::$hooks_registered ) return;
        self::$hooks_registered = true;
        add_action( 'bp_members_avatar_uploaded', [ __CLASS__, 'handle_uploaded' ], 10, 1 );
        add_action( 'xprofile_avatar_uploaded', [ __CLASS__, 'handle_uploaded' ], 10, 1 );
        // The app uploads through the BuddyPress REST route, which fires none of the classic upload actions.
        add_action( 'bp_rest_attachments_member_avatar_create_item', [ __CLASS__, 'handle_rest_uploaded' ], 10, 3 );
        add_action( 'bp_core_delete_existing_avatar', [ __CLASS__, 'handle_deleted' ], 20, 1 );
        add_filter( 'bp_core_fetch_avatar_url', [ __CLASS__, 'filter_bp_avatar_url' ], 20, 2 );
        add_filter( 'bp_core_fetch_avatar', [ __CLASS__, 'filter_bp_avatar_html' ], 20, 3 );
        add_filter( 'get_avatar_url', [ __CLASS__, 'filter_wp_avatar_url' ], 20, 3 );
        if ( defined( 'WP_CLI' ) && WP_CLI ) self::register_cli();
    }

    public static function get_user_avatar_url( $user_id, $profile = 'thumb' ) {
        $user_id = (int) $user_id;
        $profile = self::normalize_profile( $profile );
        if ( $user_id <= 0 ) return '';
        $cache_key = $user_id . ':' . $profile;
        if ( array_key_exists( $cache_key, self::$url_cache ) ) return self::$url_cache[ $cache_key ];

        $object = self::object_from_meta( $user_id, self::META_DISPLAY_UUID );
        if ( self::display_is_ready( $object ) ) {
            self::$url_cache[ $cache_key ] = IARF_Media_Delivery_Service::url_for( $object, $profile, 0 );
            return self::$url_cache[ $cache_key ];
        }
        if ( ! isset( self::$queue_attempted[ $user_id ] ) ) {
            self::$queue_attempted[ $user_id ] = true;
            if ( self::source_file( $user_id ) ) self::queue_user_avatar( $user_id, 'requested', false );
        }
        self::$url_cache[ $cache_key ] = '';
        return self::$url_cache[ $cache_key ];
    }

    /**
     * Prime the WordPress metadata and canonical media projection for a user set.
     *
     * @param int[] $user_ids User identifiers.
     * @param string[] $profiles Avatar profiles that will be rendered.
     */
    public static function prime_user_avatars( $user_ids, $profiles = [ 'thumb' ] ) {
        $user_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $user_ids ) ) ) );
        if ( ! $user_ids ) return;

        update_meta_cache( 'user', $user_ids );
        $uuids = [];
        foreach ( $user_ids as $user_id ) {
            $uuid = (string) get_user_meta( $user_id, self::META_DISPLAY_UUID, true );
            if ( '' !== $uuid ) $uuids[] = $uuid;
        }
        // Readiness checks always verify both canonical derivatives.
        $profiles = array_values( array_unique( array_merge( [ 'full', 'thumb' ], (array) $profiles ) ) );
        IARF_Media_Registry::prime_objects_by_uuid( $uuids, $profiles );
    }

    public static function handle_rest_uploaded( $avatar, $response, $request ) {
        unset( $avatar, $response );
        $user_id = (int) ( $request['user_id'] ?? 0 );
        if ( $user_id > 0 ) {
            self::handle_uploaded( $user_id );
        }
    }

    public static function handle_uploaded( $user_id ) {
        self::invalidate_user_cache( (int) $user_id );
        self::queue_user_avatar( (int) $user_id, 'avatar_uploaded', true );
    }

    public static function handle_deleted( $args ) {
        if ( ! is_array( $args ) || ( $args['object'] ?? 'user' ) !== 'user' ) return;
        $user_id = (int) ( $args['item_id'] ?? 0 );
        if ( $user_id <= 0 ) return;
        self::invalidate_user_cache( $user_id );
        IARF_Media_Job_Dispatcher::cancel_user_avatar( $user_id );
        self::remove_copy( $user_id, self::META_MASTER_UUID );
        self::remove_copy( $user_id, self::META_DISPLAY_UUID );
        delete_user_meta( $user_id, self::META_STATUS );
        delete_user_meta( $user_id, self::META_ERROR );
    }

    public static function filter_bp_avatar_url( $url, $params ) {
        if ( sanitize_key( (string) ( $params['object'] ?? 'user' ) ) !== 'user' ) return $url;
        $profile = self::normalize_profile( $params['type'] ?? 'thumb' );
        $canonical = self::get_user_avatar_url( (int) ( $params['item_id'] ?? 0 ), $profile );
        return '' !== $canonical ? $canonical : $url;
    }

    public static function filter_bp_avatar_html( $html, $params, $item_id ) {
        if ( sanitize_key( (string) ( $params['object'] ?? 'user' ) ) !== 'user' ) return $html;
        $canonical = self::get_user_avatar_url( (int) $item_id, self::normalize_profile( $params['type'] ?? 'thumb' ) );
        if ( '' === $canonical ) return $html;
        return preg_replace( '/\bsrc=(["\']).*?\1/i', 'src="' . esc_url( $canonical ) . '"', (string) $html, 1 );
    }

    public static function filter_wp_avatar_url( $url, $id_or_email, $args ) {
        $user_id = self::resolve_user_id( $id_or_email );
        if ( $user_id <= 0 ) return $url;
        $profile = (int) ( $args['size'] ?? 96 ) > 96 ? 'full' : 'thumb';
        $canonical = self::get_user_avatar_url( $user_id, $profile );
        return '' !== $canonical ? $canonical : $url;
    }

    public static function queue_user_avatar( $user_id, $reason = 'updated', $force = false ) {
        $user_id = (int) $user_id;
        $source = self::source_file( $user_id );
        if ( $user_id <= 0 || ! is_array( $source ) ) return false;
        $checksum = hash_file( 'sha256', $source['path'] );
        $master = self::object_from_meta( $user_id, self::META_MASTER_UUID );
        $display = self::object_from_meta( $user_id, self::META_DISPLAY_UUID );
        if ( ! $force
            && is_array( $master )
            && ( $master['state'] ?? '' ) === 'ready'
            && hash_equals( (string) ( $master['checksum_sha256'] ?? '' ), $checksum )
            && self::display_is_ready( $display )
        ) {
            update_user_meta( $user_id, self::META_STATUS, 'ready' );
            return false;
        }
        update_user_meta( $user_id, self::META_STATUS, 'queued' );
        delete_user_meta( $user_id, self::META_ERROR );
        return IARF_Media_Job_Dispatcher::schedule_user_avatar( $user_id, $reason, 0, 0 );
    }

    public static function process_user_avatar_job( $user_id, $reason = 'updated', $attempt = 0 ) {
        unset( $reason );
        self::invalidate_user_cache( (int) $user_id );
        $result = self::process_user_avatar( (int) $user_id );
        if ( is_wp_error( $result ) ) {
            update_user_meta( (int) $user_id, self::META_STATUS, (int) $attempt + 1 >= IARF_Media_Job_Dispatcher::MAX_ATTEMPTS ? 'failed' : 'retrying' );
            update_user_meta( (int) $user_id, self::META_ERROR, $result->get_error_message() );
            return [ 'status' => 'failed', 'error' => $result->get_error_message() ];
        }
        update_user_meta( (int) $user_id, self::META_STATUS, 'ready' );
        delete_user_meta( (int) $user_id, self::META_ERROR );
        self::invalidate_user_cache( (int) $user_id );
        return [ 'status' => 'ready' ];
    }

    public static function migrate_batch( $args = [] ) {
        global $wpdb;
        $args = wp_parse_args( $args, [ 'limit' => 100, 'cursor' => 0, 'write' => false, 'user_id' => 0, 'force' => false ] );
        $limit = max( 1, min( 500, (int) $args['limit'] ) );
        $ids = (int) $args['user_id'] > 0
            ? [ (int) $args['user_id'] ]
            : array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->users} WHERE ID > %d ORDER BY ID ASC LIMIT %d",
                max( 0, (int) $args['cursor'] ),
                $limit
            ) ) );
        $stats = [
            'success' => true, 'dry_run' => ! $args['write'], 'scanned' => 0, 'with_avatar' => 0,
            'ready' => 0, 'queued' => 0, 'next_cursor' => $ids ? max( $ids ) : (int) $args['cursor'],
            'done' => (int) $args['user_id'] > 0 || count( $ids ) < $limit, 'sample' => [],
        ];
        foreach ( $ids as $user_id ) {
            $stats['scanned']++;
            $source = self::source_file( $user_id );
            if ( ! is_array( $source ) ) continue;
            $stats['with_avatar']++;
            $display = self::object_from_meta( $user_id, self::META_DISPLAY_UUID );
            $status = self::display_is_ready( $display ) ? 'ready' : 'needs_migration';
            if ( 'ready' === $status ) $stats['ready']++;
            if ( $args['write'] && ( $args['force'] || 'ready' !== $status ) ) {
                if ( self::queue_user_avatar( $user_id, 'migration', (bool) $args['force'] ) ) {
                    $status = 'queued';
                    $stats['queued']++;
                }
            }
            if ( count( $stats['sample'] ) < 20 ) $stats['sample'][] = [ 'user_id' => $user_id, 'status' => $status ];
        }
        return $stats;
    }

    private static function register_cli() {
        if ( self::$cli_registered ) return;
        self::$cli_registered = true;
        WP_CLI::add_command( 'iarf-network-media migrate-user-avatars', function( $args, $assoc_args ) {
            unset( $args );
            $stats = IARF_User_Avatar_Media_Service::migrate_batch( [
                'limit'   => isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 100,
                'cursor'  => isset( $assoc_args['cursor'] ) ? (int) $assoc_args['cursor'] : 0,
                'write'   => ! empty( $assoc_args['write'] ),
                'force'   => ! empty( $assoc_args['force'] ),
                'user_id' => isset( $assoc_args['user-id'] ) ? (int) $assoc_args['user-id'] : 0,
            ] );
            WP_CLI::line( wp_json_encode( $stats, JSON_PRETTY_PRINT ) );
        } );
    }

    private static function process_user_avatar( $user_id ) {
        $source = self::source_file( $user_id );
        if ( ! is_array( $source ) ) return new WP_Error( 'user_avatar_source_missing', 'The user avatar source is missing.' );
        $master = self::sync_object(
            $user_id,
            self::META_MASTER_UUID,
            self::KIND_MASTER,
            $source['path'],
            $source['mime'],
            'user-' . $user_id . '-avatar-master.' . IARF_Network_Media_Image_Helper::mime_to_extension( $source['mime'] ),
            'user_private'
        );
        if ( is_wp_error( $master ) ) return $master;

        $dir = trailingslashit( get_temp_dir() ) . 'iarf-network-user-avatar-' . $user_id;
        if ( ! wp_mkdir_p( $dir ) ) return new WP_Error( 'user_avatar_temp_failed', 'Could not create the user avatar work directory.' );
        $profiles = [];
        foreach ( self::profile_definitions() as $profile => $definition ) {
            $built = IARF_Network_Media_Image_Helper::build_webp_profile( $source['path'], $source['mime'], $profile, $definition, $dir, 'user avatar ' . $user_id );
            if ( is_wp_error( $built ) ) return $built;
            $profiles[ $profile ] = $built;
        }

        $display = self::sync_object(
            $user_id,
            self::META_DISPLAY_UUID,
            self::KIND_DISPLAY,
            $profiles['full']['path'],
            'image/webp',
            'user-' . $user_id . '-avatar.webp',
            'user_avatar_public',
            [ 'master_uuid' => $master['uuid'], 'source_checksum' => $master['checksum_sha256'] ]
        );
        if ( is_wp_error( $display ) ) return $display;

        $driver = IARF_Media_Storage_Manager::driver( $display['storage_driver'] );
        if ( is_wp_error( $driver ) ) return $driver;
        foreach ( $profiles as $profile => $profile_data ) {
            if ( 'full' === $profile ) {
                $stored = [
                    'driver' => $display['storage_driver'], 'storage_key' => $display['storage_key'],
                    'encryption_key_id' => $display['encryption_key_id'], 'bytes' => $display['bytes'],
                    'checksum_sha256' => $display['checksum_sha256'],
                ];
            } else {
                $checksum = hash_file( 'sha256', $profile_data['path'] );
                $key = IARF_Media_Storage_Manager::object_key( $display['uuid'], $profile . '-' . substr( $checksum, 0, 12 ), $display['source_generation'] );
                $stored = $driver->put( $key, $profile_data['path'] );
                if ( is_wp_error( $stored ) ) return $stored;
                if ( ! hash_equals( $checksum, (string) $stored['checksum_sha256'] ) ) {
                    return new WP_Error( 'user_avatar_variant_verification_failed', 'User avatar derivative verification failed.' );
                }
            }
            $previous_variant = IARF_Media_Registry::get_variant( $display['id'], $profile );
            $variant = IARF_Media_Registry::upsert_variant( $display['id'], $profile, [
                'source_generation' => $display['source_generation'], 'mime_type' => 'image/webp',
                'width' => (int) $profile_data['width'], 'height' => (int) $profile_data['height'],
                'bytes' => (int) $stored['bytes'], 'checksum_sha256' => $stored['checksum_sha256'],
                'storage_driver' => $stored['driver'], 'storage_key' => $stored['storage_key'],
                'encryption_key_id' => $stored['encryption_key_id'], 'state' => 'ready', 'error' => '',
            ] );
            if ( is_wp_error( $variant ) ) return $variant;
            if ( is_array( $previous_variant ) && ! empty( $previous_variant['storage_key'] )
                && ( $previous_variant['storage_key'] !== $stored['storage_key'] || $previous_variant['storage_driver'] !== $stored['driver'] )
            ) {
                self::delete_storage_key( $previous_variant['storage_driver'], $previous_variant['storage_key'] );
            }
        }
        foreach ( $profiles as $profile_data ) @unlink( $profile_data['path'] );
        @rmdir( $dir );
        return $display;
    }

    private static function sync_object( $user_id, $meta_key, $kind, $path, $mime, $name, $visibility, $metadata = [] ) {
        $picture = IARF_Media_Picture_Copy::prepare( $path );
        if ( is_wp_error( $picture ) ) return $picture;
        $stored_path = $picture->path();

        $checksum = hash_file( 'sha256', $stored_path );
        $bytes = (int) filesize( $stored_path );
        $object = self::object_from_meta( $user_id, $meta_key );
        $previous = $object;
        if ( ! is_array( $object ) ) {
            $object = IARF_Media_Registry::create_object( [
                'owner_user_id' => $user_id, 'kind' => $kind, 'original_name' => $name,
                'mime_type' => $mime, 'bytes' => $bytes, 'checksum_sha256' => $checksum,
                'state' => 'copying', 'metadata' => $metadata,
            ] );
            if ( is_wp_error( $object ) ) return $object;
            update_user_meta( $user_id, $meta_key, $object['uuid'] );
        }
        $generation = max( 1, (int) $object['source_generation'] );
        if ( ! empty( $object['checksum_sha256'] ) && ! hash_equals( (string) $object['checksum_sha256'], $checksum ) ) $generation++;
        $driver = IARF_Media_Storage_Manager::driver( $object['storage_driver'] ?? '' );
        $current = ! is_wp_error( $driver ) && $driver->is_available() && ( $object['state'] ?? '' ) === 'ready'
            && hash_equals( (string) ( $object['checksum_sha256'] ?? '' ), $checksum )
            && $driver->exists( $object['storage_key'] ?? '' );
        if ( ! $current ) {
            $driver = IARF_Media_Storage_Manager::preferred_driver();
            if ( is_wp_error( $driver ) ) return $driver;
            $stored = $driver->put( IARF_Media_Storage_Manager::object_key( $object['uuid'], 'original', $generation ), $stored_path );
            if ( is_wp_error( $stored ) ) return $stored;
            if ( ! hash_equals( $checksum, (string) $stored['checksum_sha256'] ) || $bytes !== (int) $stored['bytes'] ) {
                return new WP_Error( 'user_avatar_storage_verification_failed', 'User avatar storage verification failed.' );
            }
        } else {
            $stored = [ 'driver' => $object['storage_driver'], 'storage_key' => $object['storage_key'], 'encryption_key_id' => $object['encryption_key_id'] ];
        }
        $object = IARF_Media_Registry::update_object( $object['id'], [
            'owner_user_id' => $user_id, 'kind' => $kind, 'original_name' => $name, 'mime_type' => $mime,
            'bytes' => $bytes, 'checksum_sha256' => $checksum, 'storage_driver' => $stored['driver'],
            'storage_key' => $stored['storage_key'], 'encryption_key_id' => $stored['encryption_key_id'],
            'source_generation' => $generation, 'state' => 'ready', 'metadata' => $metadata,
        ] );
        if ( is_wp_error( $object ) ) return $object;
        $reference = IARF_Media_Registry::upsert_reference( $object['id'], [
            'reference_type' => $kind, 'reference_id' => $user_id,
            'role' => 'user_avatar_public' === $visibility ? 'display' : 'master',
            'visibility' => $visibility, 'owner_user_id' => $user_id,
        ] );
        if ( is_wp_error( $reference ) ) return $reference;
        if ( is_array( $previous ) && ! empty( $previous['storage_key'] )
            && ( $previous['storage_key'] !== $stored['storage_key'] || $previous['storage_driver'] !== $stored['driver'] )
        ) {
            self::delete_storage_key( $previous['storage_driver'], $previous['storage_key'] );
        }
        return IARF_Media_Registry::get_object( $object['id'] );
    }

    private static function source_file( $user_id ) {
        if ( (int) $user_id <= 0 || ! function_exists( 'bp_core_avatar_upload_path' ) ) return null;
        $dir = trailingslashit( (string) bp_core_avatar_upload_path() ) . 'avatars/' . (int) $user_id;
        $files = glob( $dir . '/*-bpfull.*' );
        if ( ! $files ) return null;
        usort( $files, static function( $a, $b ) { return (int) @filemtime( $b ) <=> (int) @filemtime( $a ); } );
        $path = (string) $files[0];
        $image = @getimagesize( $path );
        $mime = (string) ( $image['mime'] ?? '' );
        return IARF_Network_Media_Image_Helper::is_supported_image_mime( $mime ) ? [ 'path' => $path, 'mime' => $mime ] : null;
    }

    private static function display_is_ready( $object ) {
        if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' ) return false;
        $cache_key = (int) $object['id'] . ':' . (int) $object['source_generation'];
        if ( array_key_exists( $cache_key, self::$display_ready_cache ) ) return self::$display_ready_cache[ $cache_key ];
        foreach ( [ 'full', 'thumb' ] as $profile ) {
            $variant = IARF_Media_Registry::get_variant( $object['id'], $profile );
            if ( ! is_array( $variant ) || ( $variant['state'] ?? '' ) !== 'ready'
                || (int) $variant['source_generation'] !== (int) $object['source_generation'] ) {
                self::$display_ready_cache[ $cache_key ] = false;
                return false;
            }
            $driver = IARF_Media_Storage_Manager::driver( $variant['storage_driver'] ?? '' );
            if ( is_wp_error( $driver ) || ! $driver->exists( $variant['storage_key'] ?? '' ) ) {
                self::$display_ready_cache[ $cache_key ] = false;
                return false;
            }
        }
        self::$display_ready_cache[ $cache_key ] = true;
        return self::$display_ready_cache[ $cache_key ];
    }

    private static function object_from_meta( $user_id, $meta_key ) {
        $uuid = (string) get_user_meta( (int) $user_id, $meta_key, true );
        return '' !== $uuid ? IARF_Media_Registry::get_object_by_uuid( $uuid ) : null;
    }

    private static function invalidate_user_cache( $user_id ) {
        $prefix = (int) $user_id . ':';
        foreach ( array_keys( self::$url_cache ) as $cache_key ) {
            if ( 0 === strpos( $cache_key, $prefix ) ) unset( self::$url_cache[ $cache_key ] );
        }
        unset( self::$queue_attempted[ (int) $user_id ] );
        self::$display_ready_cache = [];
    }

    /** The account keeps pointing at a copy that could not be deleted, so that it is not forgotten. */
    private static function remove_copy( $user_id, $meta_key ) {
        global $wpdb;
        $object = self::object_from_meta( $user_id, $meta_key );
        if ( is_array( $object ) ? ! IARF_Media_Object_Removal::remove( (int) $object['id'] ) : '' !== (string) $wpdb->last_error ) return;
        delete_user_meta( $user_id, $meta_key );
    }

    /**
     * Every private copy of a member's photos, also of photos they replaced long ago.
     *
     * @return array{0:bool,1:bool} Removed, failed.
     */
    public static function erase_copies( int $user_id ): array {
        [ $removed, $failed ] = IARF_Media_Object_Removal::remove_owned( $user_id, [ self::KIND_MASTER, self::KIND_DISPLAY ] );
        if ( ! $failed ) {
            delete_user_meta( $user_id, self::META_MASTER_UUID );
            delete_user_meta( $user_id, self::META_DISPLAY_UUID );
        }
        self::invalidate_user_cache( $user_id );
        return [ $removed, $failed ];
    }

    private static function delete_storage_key( $driver_id, $storage_key ) {
        if ( '' === (string) $storage_key ) return true;
        $driver = IARF_Media_Storage_Manager::driver( (string) $driver_id );
        if ( is_wp_error( $driver ) ) return false;
        return (bool) $driver->delete( $storage_key );
    }

    private static function resolve_user_id( $value ) {
        if ( is_numeric( $value ) ) return (int) $value;
        if ( $value instanceof WP_User ) return (int) $value->ID;
        if ( $value instanceof WP_Post ) return (int) $value->post_author;
        if ( $value instanceof WP_Comment ) {
            if ( ! empty( $value->user_id ) ) return (int) $value->user_id;
            $value = (string) $value->comment_author_email;
        }
        if ( is_string( $value ) && is_email( $value ) ) {
            $user = get_user_by( 'email', $value );
            return $user ? (int) $user->ID : 0;
        }
        return 0;
    }

    private static function profile_definitions() {
        return [
            'thumb' => [ 'width' => 96, 'height' => 96, 'crop' => true, 'quality' => 80 ],
            'full'  => [ 'width' => 300, 'height' => 300, 'crop' => true, 'quality' => 84 ],
        ];
    }

    private static function normalize_profile( $profile ) {
        return sanitize_key( (string) $profile ) === 'full' ? 'full' : 'thumb';
    }
}
