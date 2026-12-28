<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Media_Attachment_Bridge {
    private static $hooks_registered = false;
    private static $syncing = [];

    public static function register_hooks() {
        if ( self::$hooks_registered ) return;
        self::$hooks_registered = true;
        add_action( 'delete_attachment', [ __CLASS__, 'handle_attachment_deleted' ], 50, 1 );
        if ( defined( 'WP_CLI' ) && WP_CLI ) self::register_cli();
    }

    public static function register_attachment( $attachment_id, $force = false ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 || get_post_type( $attachment_id ) !== 'attachment' || ! self::is_network_attachment( $attachment_id ) ) {
            return new WP_Error( 'media_attachment_invalid', 'The attachment is not owned by Network.' );
        }

        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        $source_path = get_attached_file( $attachment_id );
        if ( ! $source_path || ! is_file( $source_path ) || ! is_readable( $source_path ) ) {
            // New protected ingests deliberately remove their compatibility
            // attachment source after canonical storage has been verified.
            if ( ! $force && self::object_storage_is_ready( $object ) ) {
                $object = self::sync_references( $attachment_id, $object );
                if ( is_wp_error( $object ) ) return $object;
                self::queue_derivatives( $attachment_id );
                return $object;
            }
            return new WP_Error( 'media_attachment_source_missing', 'The attachment source file is missing.' );
        }

        // A picture is stored without its position and other metadata. The copy is deleted when this method returns.
        $picture = IARF_Media_Picture_Copy::prepare( $source_path );
        if ( is_wp_error( $picture ) ) return $picture;
        $stored_path = $picture->path();

        $checksum = hash_file( 'sha256', $stored_path );
        $bytes = (int) filesize( $stored_path );
        if ( ! is_string( $checksum ) || ! preg_match( '/^[a-f0-9]{64}$/', $checksum ) || $bytes <= 0 ) {
            return new WP_Error( 'media_attachment_source_unreadable', 'The attachment source could not be measured or checksummed.' );
        }
        if ( is_array( $object ) && ! $force && self::object_storage_is_current( $object, $checksum ) ) {
            $object = self::sync_references( $attachment_id, $object );
            if ( is_wp_error( $object ) ) return $object;
            self::queue_derivatives( $attachment_id );
            return $object;
        }

        if ( ! is_array( $object ) ) {
            $object = IARF_Media_Registry::create_object( [
                'legacy_attachment_id' => $attachment_id,
                'owner_user_id'        => (int) get_post_field( 'post_author', $attachment_id ),
                'kind'                 => 'app_media',
                'original_name'        => get_the_title( $attachment_id ) . self::source_extension( $source_path ),
                'mime_type'            => (string) get_post_mime_type( $attachment_id ),
                'bytes'                => $bytes,
                'checksum_sha256'      => $checksum,
                'state'                => 'copying',
            ] );
            if ( is_wp_error( $object ) ) return $object;
        }

        $generation = max( 1, (int) $object['source_generation'] );
        if ( ! empty( $object['checksum_sha256'] ) && ! hash_equals( (string) $object['checksum_sha256'], $checksum ) ) {
            $generation++;
        }
        $driver = IARF_Media_Storage_Manager::preferred_driver();
        if ( is_wp_error( $driver ) ) {
            IARF_Media_Registry::update_object( $object['id'], [ 'state' => 'failed' ] );
            return $driver;
        }
        $storage_key = IARF_Media_Storage_Manager::object_key( $object['uuid'], 'original', $generation );
        if ( '' === $storage_key ) {
            return new WP_Error( 'media_storage_key_invalid', 'Could not create a canonical media storage key.' );
        }

        IARF_Media_Registry::update_object( $object['id'], [ 'state' => 'copying' ] );
        $stored = $driver->put( $storage_key, $stored_path );
        if ( is_wp_error( $stored ) ) {
            IARF_Media_Registry::update_object( $object['id'], [ 'state' => 'failed' ] );
            return $stored;
        }
        if ( ! hash_equals( $checksum, (string) $stored['checksum_sha256'] ) || $bytes !== (int) $stored['bytes'] ) {
            $driver->delete( $storage_key );
            IARF_Media_Registry::update_object( $object['id'], [ 'state' => 'failed' ] );
            return new WP_Error( 'media_storage_verification_failed', 'Canonical media storage verification failed.' );
        }

        $updated = IARF_Media_Registry::update_object( $object['id'], [
            'owner_user_id'     => (int) get_post_field( 'post_author', $attachment_id ),
            'original_name'     => get_the_title( $attachment_id ) . self::source_extension( $source_path ),
            'mime_type'         => (string) get_post_mime_type( $attachment_id ),
            'bytes'             => $bytes,
            'checksum_sha256'   => $checksum,
            'storage_driver'    => $stored['driver'],
            'storage_key'       => $stored['storage_key'],
            'encryption_key_id' => $stored['encryption_key_id'],
            'source_generation' => $generation,
            'state'             => 'ready',
        ] );
        if ( is_wp_error( $updated ) ) {
            $driver->delete( (string) ( $stored['storage_key'] ?? $storage_key ) );
            IARF_Media_Registry::update_object( $object['id'], [ 'state' => 'failed' ] );
            return $updated;
        }

        $updated = self::sync_references( $attachment_id, $updated );
        if ( is_wp_error( $updated ) ) return $updated;
        self::queue_derivatives( $attachment_id );
        return $updated;
    }

    public static function sync_attachment_references( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( isset( self::$syncing[ $attachment_id ] ) ) return;
        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if ( is_array( $object ) ) return self::sync_references( $attachment_id, $object );
        return null;
    }

    public static function migrate_batch( $args = [] ) {
        $args = wp_parse_args( $args, [
            'limit'         => 50,
            'cursor'        => 0,
            'attachment_id' => 0,
            'dry_run'       => true,
            'force'         => false,
        ] );
        $limit = max( 1, min( 500, (int) $args['limit'] ) );
        $attachment_id = (int) $args['attachment_id'];
        $ids = $attachment_id > 0
            ? [ $attachment_id ]
            : ( function_exists( 'iarf_network_query_app_media_attachment_ids' )
                ? iarf_network_query_app_media_attachment_ids( $limit, (int) $args['cursor'] )
                : [] );
        $stats = [
            'success'       => true,
            'dry_run'       => (bool) $args['dry_run'],
            'force'         => (bool) $args['force'],
            'cursor'        => (int) $args['cursor'],
            'next_cursor'   => $ids ? max( array_map( 'intval', $ids ) ) : (int) $args['cursor'],
            'done'          => $attachment_id > 0 || count( $ids ) < $limit,
            'scanned'       => 0,
            'ready'         => 0,
            'needs_copy'    => 0,
            'copied'        => 0,
            'failed'        => 0,
            'sample'        => [],
        ];

        foreach ( $ids as $id ) {
            $id = (int) $id;
            $stats['scanned']++;
            $object = IARF_Media_Registry::get_object_by_attachment_id( $id );
            $source = get_attached_file( $id );
            $checksum = $source && is_file( $source ) ? hash_file( 'sha256', $source ) : '';
            $current = is_array( $object ) && '' !== $checksum && self::object_storage_is_current( $object, $checksum );
            $status = $current ? 'ready' : ( $checksum ? 'needs_copy' : 'missing_source' );
            $current ? $stats['ready']++ : $stats['needs_copy']++;

            if ( ! $args['dry_run'] && 'missing_source' !== $status ) {
                $result = self::register_attachment( $id, (bool) $args['force'] );
                if ( is_wp_error( $result ) ) {
                    $status = 'failed';
                    $stats['failed']++;
                } else {
                    $status = 'copied';
                    $stats['copied']++;
                }
            }
            if ( count( $stats['sample'] ) < 20 ) $stats['sample'][] = [ 'attachment_id' => $id, 'status' => $status ];
        }
        return $stats;
    }

    public static function status_report() {
        global $wpdb;
        $resvg_status = IARF_Network_Media_SVG_Helper::resvg_status();
        $objects_table = $wpdb->prefix . 'iarf_media_objects';
        $variants_table = $wpdb->prefix . 'iarf_media_variants';
        $references_table = $wpdb->prefix . 'iarf_media_references';
        $report = [
            'storage' => IARF_Media_Storage_Manager::health(),
            'svg' => [
                'sanitizer_available' => class_exists( '\\enshrined\\svgSanitize\\Sanitizer' ),
                'resvg_available' => ! empty( $resvg_status['available'] ),
                'resvg_compatible' => ! empty( $resvg_status['compatible'] ),
                'resvg_path' => (string) ( $resvg_status['path'] ?? '' ),
                'resvg_version' => (string) ( $resvg_status['version'] ?? '' ),
                'resvg_minimum_version' => (string) ( $resvg_status['minimum_version'] ?? '' ),
                'resvg_recommended_version' => (string) ( $resvg_status['recommended_version'] ?? '' ),
                'resvg_font_families' => IARF_Network_Media_SVG_Helper::resvg_font_families(),
            ],
            'objects' => [],
            'variants' => [],
            'references' => [],
            'jobs' => [],
        ];
        foreach ( (array) $wpdb->get_results( "SELECT kind, state, COUNT(*) AS total FROM {$objects_table} GROUP BY kind, state ORDER BY kind, state", ARRAY_A ) as $row ) {
            $report['objects'][ sanitize_key( $row['kind'] ) ][ sanitize_key( $row['state'] ) ] = (int) $row['total'];
        }
        foreach ( (array) $wpdb->get_results( "SELECT profile, state, COUNT(*) AS total FROM {$variants_table} GROUP BY profile, state ORDER BY profile, state", ARRAY_A ) as $row ) {
            $report['variants'][ sanitize_key( $row['profile'] ) ][ sanitize_key( $row['state'] ) ] = (int) $row['total'];
        }
        foreach ( (array) $wpdb->get_results( "SELECT visibility, COUNT(*) AS total FROM {$references_table} GROUP BY visibility ORDER BY visibility", ARRAY_A ) as $row ) {
            $report['references'][ sanitize_key( $row['visibility'] ) ] = (int) $row['total'];
        }

        $actions_table = $wpdb->prefix . 'actionscheduler_actions';
        $groups_table = $wpdb->prefix . 'actionscheduler_groups';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $actions_table ) ) === $actions_table ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT a.hook, a.status, COUNT(*) AS total
                 FROM {$actions_table} a
                 INNER JOIN {$groups_table} g ON g.group_id = a.group_id
                 WHERE g.slug = %s
                 GROUP BY a.hook, a.status
                 ORDER BY a.hook, a.status",
                IARF_Media_Job_Dispatcher::GROUP
            ), ARRAY_A );
            foreach ( (array) $rows as $row ) {
                $report['jobs'][ sanitize_key( $row['hook'] ) ][ sanitize_key( $row['status'] ) ] = (int) $row['total'];
            }
        }
        if ( class_exists( 'IARF_Group_Avatar_Derivative_Service' ) ) {
            $report['private_group_avatar_sources'] = IARF_Group_Avatar_Derivative_Service::private_source_status();
        }
        return $report;
    }

    public static function handle_attachment_deleted( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if ( ! is_array( $object ) ) return;
        $object_id = (int) $object['id'];
        $owner_id = (int) ( $object['owner_user_id'] ?? 0 );

        // Only what this attachment put on the object goes. Anything else that still uses the
        // object (a group, chat, course or cover) keeps its bytes and its reference.
        $others = 0;
        foreach ( IARF_Media_Registry::get_references( $object_id ) as $reference ) {
            if ( self::is_attachment_reference( $reference, $attachment_id, $owner_id ) ) {
                IARF_Media_Registry::delete_reference( (int) $reference['id'] );
            } else {
                $others++;
            }
        }
        if ( $others > 0 ) {
            IARF_Media_Registry::update_object( $object_id, [ 'legacy_attachment_id' => 0 ] );
            return;
        }

        IARF_Media_Registry::update_object( $object_id, [
            'legacy_attachment_id' => 0,
            'state'                => 'orphaned',
            'metadata'             => [ 'orphaned_at' => time(), 'reason' => 'attachment_deleted' ],
        ] );
        if ( ! IARF_Media_Object_Removal::remove( $object_id ) ) {
            error_log( sprintf( 'iarf-network: media object %d is orphaned but some of its files could not be removed; retrying.', $object_id ) );
            IARF_Media_Job_Dispatcher::schedule_object_removal( $object_id, 1, IARF_Media_Job_Dispatcher::OBJECT_REMOVAL_DELAYS[0] );
        }
    }

    /** What an attachment itself put on its object: its owner's master entry and its pending-upload mark. */
    private static function is_attachment_reference( array $reference, int $attachment_id, int $owner_id ): bool {
        $type = (string) ( $reference['reference_type'] ?? '' );
        $reference_id = (int) ( $reference['reference_id'] ?? 0 );
        if ( 'activity_pending' === $type ) {
            return $reference_id === $attachment_id;
        }
        return 'user_library' === $type
            && 'master' === ( $reference['role'] ?? '' )
            && $owner_id > 0
            && $reference_id === $owner_id;
    }

    /**
     * Counts the orphaned objects and their bytes, and removes them only when asked to.
     *
     * @return array{objects:int,bytes:int,removed:int,failed:int}|WP_Error
     */
    public static function remove_orphaned_objects( bool $apply ) {
        $orphans = IARF_Media_Registry::orphaned_objects();
        if ( null === $orphans ) {
            return new WP_Error( 'media_orphans_unreadable', 'The orphaned media objects could not be read.' );
        }
        $report = [
            'objects' => count( $orphans ),
            'bytes'   => array_sum( array_column( $orphans, 'bytes' ) ),
            'removed' => 0,
            'failed'  => 0,
        ];
        if ( ! $apply ) return $report;

        foreach ( $orphans as $orphan ) {
            if ( IARF_Media_Object_Removal::remove( $orphan['id'] ) ) {
                $report['removed']++;
            } else {
                $report['failed']++;
            }
        }
        return $report;
    }

    private static function sync_references( $attachment_id, $object ) {
        $attachment_id = (int) $attachment_id;
        if ( isset( self::$syncing[ $attachment_id ] ) ) {
            $current = IARF_Media_Registry::get_object( (int) ( $object['id'] ?? 0 ) );
            return is_array( $current ) ? $current : $object;
        }
        self::$syncing[ $attachment_id ] = true;

        try {
            $object_id = (int) ( $object['id'] ?? 0 );
            $owner_user_id = (int) get_post_field( 'post_author', $attachment_id );

            if ( $object_id <= 0 ) {
                return new WP_Error( 'media_attachment_owner_sync_failed', 'Media ownership could not be reconciled. Please retry.' );
            }

            if ( (int) ( $object['owner_user_id'] ?? 0 ) !== $owner_user_id ) {
                $policy_generation = IARF_Media_Registry::bump_policy_generation( $object_id );
                if ( $policy_generation <= 0 ) {
                    return new WP_Error( 'media_attachment_owner_sync_failed', 'Media ownership could not be reconciled. Please retry.' );
                }
                $updated_object = IARF_Media_Registry::update_object( $object_id, [ 'owner_user_id' => $owner_user_id ] );
                if ( is_wp_error( $updated_object )
                    || ! is_array( $updated_object )
                    || (int) ( $updated_object['owner_user_id'] ?? 0 ) !== $owner_user_id
                    || (int) ( $updated_object['policy_generation'] ?? 0 ) !== $policy_generation
                ) {
                    return new WP_Error( 'media_attachment_owner_sync_failed', 'Media ownership could not be reconciled. Please retry.' );
                }
                $object = $updated_object;
            }

            $owner_reference = IARF_Media_Registry::upsert_reference( $object_id, [
                'reference_type' => 'user_library',
                'reference_id'   => $owner_user_id,
                'role'           => 'master',
                'visibility'     => 'user_private',
                'owner_user_id'  => $owner_user_id,
            ] );
            if ( is_wp_error( $owner_reference ) ) {
                return new WP_Error( 'media_attachment_owner_sync_failed', 'Media ownership could not be reconciled. Please retry.' );
            }

            $activity_ids = function_exists( 'iarf_get_attachment_activity_refs' )
                ? array_values( array_unique( array_map( 'intval', iarf_get_attachment_activity_refs( $attachment_id ) ) ) )
                : [];
            $existing = IARF_Media_Registry::get_references( $object_id );
            foreach ( $existing as $reference ) {
                if ( ( $reference['reference_type'] ?? '' ) === 'user_library'
                    && ( $reference['role'] ?? '' ) === 'master'
                    && (int) ( $reference['reference_sub_id'] ?? 0 ) === 0
                    && ( $reference['visibility'] ?? '' ) === 'user_private'
                    && (int) ( $reference['owner_user_id'] ?? 0 ) === (int) ( $reference['reference_id'] ?? 0 )
                    && (int) ( $reference['reference_id'] ?? 0 ) !== $owner_user_id
                ) {
                    if ( ! IARF_Media_Registry::delete_reference( (int) $reference['id'] ) ) {
                        return new WP_Error( 'media_attachment_owner_sync_failed', 'Media ownership could not be reconciled. Please retry.' );
                    }
                }
                if ( ( $reference['reference_type'] ?? '' ) === 'activity'
                    && ! in_array( (int) $reference['reference_id'], $activity_ids, true )
                ) {
                    IARF_Media_Registry::delete_reference( (int) $reference['id'] );
                }
                if ( ( $reference['reference_type'] ?? '' ) === 'activity_pending'
                    && ! get_post_meta( $attachment_id, IARF_ACTIVITY_UPLOAD_PENDING_META, true )
                ) {
                    IARF_Media_Registry::delete_reference( (int) $reference['id'] );
                }
            }

            if ( get_post_meta( $attachment_id, IARF_ACTIVITY_UPLOAD_PENDING_META, true ) ) {
                IARF_Media_Registry::upsert_reference( $object_id, [
                    'reference_type' => 'activity_pending',
                    'reference_id'   => $attachment_id,
                    'visibility'     => 'user_private',
                    'owner_user_id'  => $owner_user_id,
                ] );
            }
            foreach ( $activity_ids as $activity_id ) {
                $context = function_exists( 'iarf_network_activity_media_context' )
                    ? iarf_network_activity_media_context( $activity_id )
                    : [];
                IARF_Media_Registry::upsert_reference( $object_id, [
                    'reference_type' => 'activity',
                    'reference_id'   => $activity_id,
                    'visibility'     => $context['visibility'] ?? 'members',
                    'owner_user_id'  => $context['owner_user_id'] ?? $owner_user_id,
                    'group_id'       => $context['group_id'] ?? 0,
                ] );
            }

            $object = IARF_Media_Registry::get_object( $object_id );
            if ( ! is_array( $object ) || (int) ( $object['owner_user_id'] ?? 0 ) !== $owner_user_id ) {
                return new WP_Error( 'media_attachment_owner_sync_failed', 'Media ownership could not be reconciled. Please retry.' );
            }
            return $object;
        } finally {
            unset( self::$syncing[ $attachment_id ] );
        }
    }

    private static function register_cli() {
        WP_CLI::add_command( 'iarf-network-media migrate-storage', function( $args, $assoc_args ) {
            unset( $args );
            $stats = IARF_Media_Attachment_Bridge::migrate_batch( [
                'limit'         => isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 50,
                'cursor'        => isset( $assoc_args['cursor'] ) ? (int) $assoc_args['cursor'] : 0,
                'attachment_id' => isset( $assoc_args['attachment-id'] ) ? (int) $assoc_args['attachment-id'] : 0,
                'dry_run'       => empty( $assoc_args['write'] ),
                'force'         => ! empty( $assoc_args['force'] ),
            ] );
            WP_CLI::line( wp_json_encode( $stats, JSON_PRETTY_PRINT ) );
        } );
        WP_CLI::add_command( 'iarf-network-media strip-originals', function( $args, $assoc_args ) {
            unset( $args );
            $apply = ! empty( $assoc_args['apply'] );
            $report = IARF_Media_Original_Cleanup::run( $apply );
            if ( is_wp_error( $report ) ) WP_CLI::error( $report->get_error_message() );
            WP_CLI::line( wp_json_encode( [ 'applied' => $apply ] + $report, JSON_PRETTY_PRINT ) );
            if ( ! $apply ) WP_CLI::line( 'Counted only. Run again with --apply to store the stripped copies.' );
            if ( $report['failed'] > 0 || $report['error'] > 0 ) WP_CLI::warning( 'Some originals were left as they were; see the counts above.' );
        } );
        WP_CLI::add_command( 'iarf-network-media status', function() {
            WP_CLI::line( wp_json_encode( IARF_Media_Attachment_Bridge::status_report(), JSON_PRETTY_PRINT ) );
        } );
        WP_CLI::add_command( 'iarf-network-media remove-orphans', function( $args, $assoc_args ) {
            unset( $args );
            $apply = ! empty( $assoc_args['apply'] );
            $report = IARF_Media_Attachment_Bridge::remove_orphaned_objects( $apply );
            if ( is_wp_error( $report ) ) WP_CLI::error( $report->get_error_message() );
            WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT ) );
            if ( ! $apply ) WP_CLI::line( 'Counted only. Run again with --apply to remove these objects.' );
            if ( $report['failed'] > 0 ) WP_CLI::warning( 'Some objects could not be removed; their rows stay for another run.' );
        } );
    }

    private static function is_network_attachment( $attachment_id ) {
        if ( function_exists( 'iarf_is_network_app_media_attachment' ) ) {
            return iarf_is_network_app_media_attachment( $attachment_id );
        }
        return (bool) get_post_meta( (int) $attachment_id, '_iarf_app_media', true );
    }

    private static function source_extension( $source_path ) {
        $extension = pathinfo( (string) $source_path, PATHINFO_EXTENSION );
        return $extension ? '.' . sanitize_key( $extension ) : '';
    }

    private static function queue_derivatives( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        $is_visual_media = wp_attachment_is_image( $attachment_id ) || get_post_mime_type( $attachment_id ) === 'image/svg+xml';
        if ( $is_visual_media && class_exists( 'IARF_Media_Derivative_Service' ) ) {
            IARF_Media_Derivative_Service::queue_attachment( $attachment_id, 'canonical_storage_sync', false );
        }
    }

    private static function object_storage_is_current( $object, $checksum ) {
        if ( ! is_array( $object )
            || ( $object['state'] ?? '' ) !== 'ready'
            || ! preg_match( '/^[a-f0-9]{64}$/', (string) $checksum )
            || ! hash_equals( (string) ( $object['checksum_sha256'] ?? '' ), (string) $checksum )
            || empty( $object['storage_driver'] )
            || empty( $object['storage_key'] )
        ) {
            return false;
        }
        $driver = IARF_Media_Storage_Manager::driver( $object['storage_driver'] );
        return ! is_wp_error( $driver ) && $driver->exists( $object['storage_key'] );
    }

    private static function object_storage_is_ready( $object ) {
        if ( ! is_array( $object )
            || ( $object['state'] ?? '' ) !== 'ready'
            || empty( $object['storage_driver'] )
            || empty( $object['storage_key'] )
            || ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $object['checksum_sha256'] ?? '' ) )
        ) {
            return false;
        }
        $driver = IARF_Media_Storage_Manager::driver( $object['storage_driver'] );
        return ! is_wp_error( $driver ) && $driver->exists( $object['storage_key'] );
    }
}
