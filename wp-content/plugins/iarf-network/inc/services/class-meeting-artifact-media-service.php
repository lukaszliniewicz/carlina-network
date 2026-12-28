<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-media-private-folder.php';

require_once __DIR__ . '/class-meeting-artifact-command-store.php';

/**
 * Canonical storage, migration, derivative, preview, and cleanup pipeline
 * for meeting artifacts.
 */
final class IARF_Meeting_Artifact_Media_Service {

    private static $artifact_media_hooks_registered = false;
    private static $artifact_media_cli_registered = false;

    private function artifacts_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_group_meeting_artifacts';
    }

    public static function register_artifact_media_hooks() {
        if ( self::$artifact_media_hooks_registered ) {
            return;
        }

        self::$artifact_media_hooks_registered = true;

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            self::register_artifact_media_cli();
        }
    }

    private static function register_artifact_media_cli() {
        if ( self::$artifact_media_cli_registered ) {
            return;
        }

        self::$artifact_media_cli_registered = true;

        WP_CLI::add_command( 'iarf-network-media local-meeting-originals', function( $args, $assoc_args ) {
            unset( $args );
            WP_CLI::line( wp_json_encode( self::local_originals_report( ! empty( $assoc_args['apply'] ) ), JSON_PRETTY_PRINT ) );
        } );

        WP_CLI::add_command( 'iarf-network-media audit-meeting-artifacts', function( $args, $assoc_args ) {
            unset( $args );
            $limit = isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 50;
            $cursor = isset( $assoc_args['cursor'] ) ? (int) $assoc_args['cursor'] : 0;
            $write = ! empty( $assoc_args['write'] );
            $force = ! empty( $assoc_args['force'] );
            $report = self::audit_meeting_artifacts( [
                'limit'         => $limit,
                'cursor'        => $cursor,
                'write'         => $write,
                'force'         => $force,
                'artifact_id'   => isset( $assoc_args['artifact-id'] ) ? (int) $assoc_args['artifact-id'] : 0,
                'group_id'      => isset( $assoc_args['group-id'] ) ? (int) $assoc_args['group-id'] : 0,
                'meeting_id'    => isset( $assoc_args['meeting-id'] ) ? (int) $assoc_args['meeting-id'] : 0,
                'status_filter' => $assoc_args['status'] ?? '',
            ] );
            WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT ) );
        } );

        WP_CLI::add_command( 'iarf-network-media migrate-meeting-artifacts', function( $args, $assoc_args ) {
            unset( $args );
            $report = self::migrate_local_artifacts( [
                'limit'       => isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 50,
                'cursor'      => isset( $assoc_args['cursor'] ) ? (int) $assoc_args['cursor'] : 0,
                'write'       => ! empty( $assoc_args['write'] ),
                'force'       => ! empty( $assoc_args['force'] ),
                'artifact_id' => isset( $assoc_args['artifact-id'] ) ? (int) $assoc_args['artifact-id'] : 0,
            ] );
            WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT ) );
        } );
    }

    public static function process_artifact_job( $artifact_id, $reason = 'updated', $attempt = 0 ) {
        unset( $reason );
        $result = self::process_single_artifact_derivative( (int) $artifact_id, false, false );
        if ( is_array( $result ) && ( $result['status'] ?? '' ) === 'failed' ) {
            self::update_artifact_derivative_fields( (int) $artifact_id, [
                'derivative_status' => (int) $attempt + 1 >= IARF_Media_Job_Dispatcher::MAX_ATTEMPTS ? 'failed' : 'retrying',
            ] );
        }
        return $result;
    }

    public static function queue_local_image_artifact( $artifact_id, $reason = 'updated', $force = false ) {
        $artifact_id = (int) $artifact_id;
        if ( $artifact_id <= 0 ) {
            return false;
        }

        $artifact = self::get_artifact_row_by_id( $artifact_id );
        if ( ! self::artifact_supports_preview( $artifact ) ) {
            return false;
        }

        $source = self::get_artifact_source( $artifact );
        if ( is_wp_error( $source ) ) {
            self::update_artifact_derivative_fields( $artifact_id, [
                'derivative_status' => 'failed',
                'derivative_error'  => $source->get_error_message(),
            ] );
            return false;
        }

        $object = self::register_local_artifact( $artifact_id, $force );
        if ( is_wp_error( $object ) ) {
            self::update_artifact_derivative_fields( $artifact_id, [
                'derivative_status' => 'failed',
                'derivative_error'  => $object->get_error_message(),
            ] );
            return false;
        }
        $artifact = self::get_artifact_row_by_id( $artifact_id );

        $fingerprint = IARF_Network_Media_Image_Helper::build_fingerprint( $source['path'] );
        $registry = self::get_artifact_registry( $artifact );
        if ( ! $force && self::artifact_registry_matches_source( $registry, $fingerprint ) && self::canonical_artifact_variants_ready( $artifact, $registry ) ) {
            self::update_artifact_derivative_fields( $artifact_id, [
                'derivative_status' => 'ready',
                'derivative_error'  => '',
            ] );
            return false;
        }

        self::update_artifact_derivative_fields( $artifact_id, [
            'derivative_status' => 'queued',
            'derivative_error'  => '',
        ] );
        return IARF_Media_Job_Dispatcher::schedule_meeting_artifact( $artifact_id, $reason, 0, 0 );
    }

    public static function audit_meeting_artifacts( $args = [] ) {
        global $wpdb;

        $limit = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 50;
        $cursor = isset( $args['cursor'] ) ? max( 0, (int) $args['cursor'] ) : 0;
        $write = ! empty( $args['write'] );
        $force = ! empty( $args['force'] );
        $artifact_id = isset( $args['artifact_id'] ) ? (int) $args['artifact_id'] : 0;
        $group_id = isset( $args['group_id'] ) ? max( 0, (int) $args['group_id'] ) : 0;
        $meeting_id = isset( $args['meeting_id'] ) ? max( 0, (int) $args['meeting_id'] ) : 0;
        $status_filter = self::parse_audit_filter_values( $args['status_filter'] ?? '' );

        if ( $artifact_id > 0 ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_group_meeting_artifacts WHERE id = %d",
                $artifact_id
            ) );
        } else {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_group_meeting_artifacts WHERE id > %d ORDER BY id ASC LIMIT %d",
                $cursor,
                $limit
            ) );
        }

        $counts = [
            'local_images'     => 0,
            'ready'            => 0,
            'pending'          => 0,
            'queued'           => 0,
            'failed'           => 0,
            'stale'            => 0,
            'unsupported'      => 0,
            'missing_source'   => 0,
            'queued_for_write' => 0,
        ];
        $sample = [];
        $next_cursor = $cursor;
        $matched = 0;

        foreach ( (array) $rows as $artifact ) {
            $next_cursor = (int) $artifact->id;

            if ( self::artifact_supports_preview( $artifact ) ) {
                $counts['local_images']++;
            }

            $audit = self::artifact_preview_audit_state( $artifact );
            $source = self::get_artifact_source( $artifact );
            $status = sanitize_key( (string) ( $audit['status'] ?? 'pending' ) );

            if ( isset( $counts[ $status ] ) ) {
                $counts[ $status ]++;
            } else {
                $counts['pending']++;
            }

            $matches_filter = self::audit_filter_matches( $status, $status_filter )
                && ( $group_id <= 0 || (int) $artifact->group_id === $group_id )
                && ( $meeting_id <= 0 || (int) $artifact->meeting_id === $meeting_id );

            if ( $matches_filter ) {
                $matched++;
            }

            if ( $write
                && $matches_filter
                && ! is_wp_error( $source )
                && ( $force || in_array( $status, [ 'pending', 'failed', 'stale' ], true ) ) ) {
                if ( self::queue_local_image_artifact( (int) $artifact->id, 'meeting_artifact_audit', $force ) ) {
                    $counts['queued_for_write']++;
                    $status = 'queued';
                }
            }

            if ( $matches_filter && count( $sample ) < 10 ) {
                $sample[] = [
                    'artifact_id' => (int) $artifact->id,
                    'meeting_id'  => (int) $artifact->meeting_id,
                    'group_id'    => (int) $artifact->group_id,
                    'title'       => $artifact->title,
                    'mime_type'   => $artifact->mime_type,
                    'status'      => $status,
                    // The status says that the preview is waited for; only the queue knows whether a job will still come for it.
                    'queued'      => IARF_Media_Job_Dispatcher::has_meeting_artifact( (int) $artifact->id ),
                    'registry_ready' => ! empty( $audit['registry_ready'] ),
                    'fingerprint_matches' => ! empty( $audit['fingerprint_matches'] ),
                    'derivative_error' => (string) ( $audit['error'] ?? '' ),
                ];
            }
        }

        return [
            'limit'       => $limit,
            'cursor'      => $cursor,
            'next_cursor' => $artifact_id > 0 ? $artifact_id : $next_cursor,
            'dry_run'     => ! $write,
            'force'       => $force,
            'done'        => $artifact_id > 0 ? true : count( $rows ) < $limit,
            'matched'     => $matched,
            'filters'     => [
                'status'      => $status_filter,
                'group_id'    => $group_id,
                'meeting_id'  => $meeting_id,
                'artifact_id' => $artifact_id,
            ],
            'counts'      => $counts,
            'sample'      => $sample,
        ];
    }

    public static function migrate_local_artifacts( $args = [] ) {
        global $wpdb;
        $args = wp_parse_args( $args, [ 'limit' => 50, 'cursor' => 0, 'write' => false, 'force' => false, 'artifact_id' => 0 ] );
        $limit = max( 1, min( 500, (int) $args['limit'] ) );
        $rows = (int) $args['artifact_id'] > 0
            ? [ self::get_artifact_row_by_id( (int) $args['artifact_id'] ) ]
            : $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_group_meeting_artifacts WHERE provider = 'local' AND id > %d ORDER BY id ASC LIMIT %d",
                max( 0, (int) $args['cursor'] ),
                $limit
            ) );
        $rows = array_values( array_filter( (array) $rows ) );
        $report = [
            'success' => true, 'dry_run' => ! $args['write'], 'scanned' => count( $rows ),
            'ready' => 0, 'needs_copy' => 0, 'copied' => 0, 'failed' => 0,
            'next_cursor' => $rows ? max( array_map( static function( $row ) { return (int) $row->id; }, $rows ) ) : (int) $args['cursor'],
            'done' => (int) $args['artifact_id'] > 0 || count( $rows ) < $limit, 'sample' => [],
        ];
        foreach ( $rows as $artifact ) {
            $object = self::artifact_object( $artifact );
            $status = is_array( $object ) && ( $object['state'] ?? '' ) === 'ready' ? 'ready' : 'needs_copy';
            $report[ 'ready' === $status ? 'ready' : 'needs_copy' ]++;
            if ( $args['write'] && ( $args['force'] || 'ready' !== $status ) ) {
                $result = self::register_local_artifact( (int) $artifact->id, (bool) $args['force'] );
                if ( is_wp_error( $result ) ) {
                    $status = 'failed';
                    $report['failed']++;
                } else {
                    $status = 'copied';
                    $report['copied']++;
                    if ( self::artifact_supports_preview( $artifact ) ) self::queue_local_image_artifact( (int) $artifact->id, 'migration', (bool) $args['force'] );
                }
            }
            if ( count( $report['sample'] ) < 20 ) $report['sample'][] = [ 'artifact_id' => (int) $artifact->id, 'status' => $status ];
        }
        return $report;
    }

    public static function store_local_upload( $meeting, $file ) {
        if ( empty( $file['tmp_name'] ) || ! file_exists( $file['tmp_name'] ) ) {
            return new WP_Error( 'upload_missing', __( 'Uploaded file is missing.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $allowed_mimes = [
            'jpg|jpeg|jpe' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            'doc|docx' => 'application/msword',
            'xls|xlsx' => 'application/vnd.ms-excel',
            'ppt|pptx' => 'application/vnd.ms-powerpoint',
            'txt' => 'text/plain',
            'vtt' => 'text/vtt',
            'zip' => 'application/zip',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
        ];
        $file_type = wp_check_filetype( $file['name'], $allowed_mimes );
        if ( empty( $file_type['ext'] ) ) {
            return new WP_Error( 'invalid_type', __( 'File type not allowed.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        if ( ! empty( $file['size'] ) && (int) $file['size'] > 500 * 1024 * 1024 ) {
            return new WP_Error( 'file_too_large', __( 'File exceeds the 500MB limit.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $base = self::local_base_choice();
        if ( is_wp_error( $base ) ) {
            return $base;
        }
        $dir = self::local_meeting_dir( (int) $meeting->group_id, (int) $meeting->id );
        if ( ! IARF_Media_Private_Folder::make_dir( $dir ) ) {
            return new WP_Error( 'mkdir_failed', __( 'Could not create meeting storage directory.', 'iarf-network' ), [ 'status' => 500 ] );
        }
        @file_put_contents( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" );

        $target_name = wp_unique_filename( $dir, sanitize_file_name( $file['name'] ) );
        $target_path = trailingslashit( $dir ) . $target_name;
        $moved = @move_uploaded_file( $file['tmp_name'], $target_path );
        if ( ! $moved ) {
            $moved = @rename( $file['tmp_name'], $target_path );
        }
        if ( ! $moved ) {
            return new WP_Error( 'move_failed', __( 'Could not store uploaded file.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        return [
            'path' => $target_path,
            'file_name' => $file['name'],
            'mime_type' => $file_type['type'],
            'size' => filesize( $target_path ),
        ];
    }

    /**
     * The folder that holds meeting files as they are uploaded, or the reason none may be used.
     *
     * @return string|WP_Error
     */
    private static function local_base_choice() {
        return IARF_Media_Private_Folder::choose(
            IARF_Media_Private_Folder::constant_value( 'IARF_NETWORK_MEETING_STORAGE_DIR' ),
            IARF_Media_Private_Folder::default_dir( 'meetings' ),
            'meetings'
        );
    }

    private static function local_base_dir() {
        $base = self::local_base_choice();
        return is_wp_error( $base ) ? '' : untrailingslashit( $base );
    }

    private static function legacy_local_base_dir() {
        return WP_CONTENT_DIR . '/iarf-meetings';
    }

    private static function local_meeting_dir( $group_id, $meeting_id ) {
        $base = self::local_base_dir();
        return '' === $base ? '' : $base . '/group-' . (int) $group_id . '/meeting-' . (int) $meeting_id;
    }

    private static function process_single_artifact_derivative( $artifact_id, $dry_run = false, $force = false ) {
        $artifact_id = (int) $artifact_id;
        $artifact = self::get_artifact_row_by_id( $artifact_id );
        if ( ! $artifact ) {
            return [
                'status' => 'skipped',
                'sample' => [
                    'artifact_id' => $artifact_id,
                    'reason'      => 'missing_row',
                ],
            ];
        }

        if ( ! self::artifact_supports_preview( $artifact ) ) {
            return [
                'status' => 'skipped',
                'sample' => [
                    'artifact_id' => $artifact_id,
                    'reason'      => 'unsupported',
                ],
            ];
        }

        $source = self::get_artifact_source( $artifact );
        $sample = [
            'artifact_id' => (int) $artifact->id,
            'meeting_id'  => (int) $artifact->meeting_id,
            'group_id'    => (int) $artifact->group_id,
            'mime_type'   => (string) $artifact->mime_type,
            'profiles'    => array_keys( self::artifact_profiles() ),
        ];

        if ( is_wp_error( $source ) ) {
            self::update_artifact_derivative_fields( $artifact_id, [
                'derivative_status' => 'failed',
                'derivative_error'  => $source->get_error_message(),
            ] );

            return [
                'status' => 'failed',
                'sample' => $sample + [ 'error' => $source->get_error_message() ],
            ];
        }

        if ( ! $dry_run ) {
            $canonical = self::register_local_artifact( $artifact_id, $force );
            if ( is_wp_error( $canonical ) ) {
                self::update_artifact_derivative_fields( $artifact_id, [ 'derivative_status' => 'failed', 'derivative_error' => $canonical->get_error_message() ] );
                return [ 'status' => 'failed', 'sample' => $sample + [ 'error' => $canonical->get_error_message() ] ];
            }
            $artifact = self::get_artifact_row_by_id( $artifact_id );
        }

        $fingerprint = IARF_Network_Media_Image_Helper::build_fingerprint( $source['path'] );
        $registry = self::get_artifact_registry( $artifact );
        if ( ! $force && self::artifact_registry_matches_source( $registry, $fingerprint ) ) {
            if ( ! $dry_run ) {
                $synced = self::sync_artifact_variants( $artifact, $registry );
                if ( is_wp_error( $synced ) ) {
                    self::update_artifact_derivative_fields( $artifact_id, [ 'derivative_status' => 'failed', 'derivative_error' => $synced->get_error_message() ] );
                    return [ 'status' => 'failed', 'sample' => $sample + [ 'error' => $synced->get_error_message() ] ];
                }
            }
            self::update_artifact_derivative_fields( $artifact_id, [
                'derivative_status' => 'ready',
                'derivative_error'  => '',
            ] );

            return [
                'status' => 'ready',
                'sample' => $sample,
            ];
        }

        if ( $dry_run ) {
            return [
                'status' => 'ready',
                'sample' => $sample,
            ];
        }

        $dir = self::artifact_derivative_dir( $artifact_id );
        if ( '' === $dir || ! IARF_Media_Private_Folder::make_dir( $dir ) ) {
            $message = 'Could not create meeting artifact derivative directory.';
            self::update_artifact_derivative_fields( $artifact_id, [
                'derivative_status' => 'failed',
                'derivative_error'  => $message,
            ] );

            return [
                'status' => 'failed',
                'sample' => $sample + [ 'error' => $message ],
            ];
        }

        @file_put_contents( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" );
        @file_put_contents( trailingslashit( $dir ) . '.htaccess', "Deny from all\n" );

        $registry = [
            'artifact_id' => $artifact_id,
            'fingerprint' => $fingerprint,
            'updated_at'  => current_time( 'mysql' ),
            'source'      => [
                'path' => $source['path'],
                'mime' => $source['mime'],
            ],
            'profiles'    => [],
        ];

        foreach ( self::artifact_profiles() as $profile => $definition ) {
            $built = IARF_Network_Media_Image_Helper::build_webp_profile(
                $source['path'],
                $source['mime'],
                $profile,
                $definition,
                $dir,
                sprintf( 'meeting artifact %d', $artifact_id )
            );
            if ( is_wp_error( $built ) ) {
                self::update_artifact_derivative_fields( $artifact_id, [
                    'derivative_status' => 'failed',
                    'derivative_error'  => $built->get_error_message(),
                ] );

                return [
                    'status' => 'failed',
                    'sample' => $sample + [ 'error' => $built->get_error_message() ],
                ];
            }

            $registry['profiles'][ $profile ] = $built;
        }

        $synced = self::sync_artifact_variants( $artifact, $registry );
        if ( is_wp_error( $synced ) ) {
            self::update_artifact_derivative_fields( $artifact_id, [ 'derivative_status' => 'failed', 'derivative_error' => $synced->get_error_message() ] );
            return [ 'status' => 'failed', 'sample' => $sample + [ 'error' => $synced->get_error_message() ] ];
        }

        self::update_artifact_derivative_fields( $artifact_id, [
            'derivative_status'     => 'ready',
            'derivative_error'      => '',
            'derivative_registry'   => wp_json_encode( $registry ),
            'derivative_updated_at' => current_time( 'mysql' ),
        ] );
        // The previews are stored now. A local copy that cannot be removed is kept, and the count command reports it.
        self::retire_local_original( $artifact );

        return [
            'status' => 'ready',
            'sample' => $sample,
        ];
    }

    private static function get_artifact_row_by_id( $artifact_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_group_meeting_artifacts WHERE id = %d",
            (int) $artifact_id
        ) );
    }

    public static function register_local_artifact( $artifact_id, $force = false ) {
        $artifact = self::get_artifact_row_by_id( (int) $artifact_id );
        if ( ! $artifact || ( $artifact->provider ?? '' ) !== 'local' ) {
            return new WP_Error( 'meeting_artifact_invalid', __( 'The meeting artifact is not a local file.', 'iarf-network' ) );
        }
        $failure = static function() use ( $artifact ) {
            return new WP_Error( 'meeting_artifact_media_failed', __( 'Could not verify meeting artifact media registration.', 'iarf-network' ), [
                'status' => 503,
                'retryable' => false,
                'reconciliation_required' => true,
                'artifact_id' => (int) $artifact->id,
                'meeting_id' => (int) $artifact->meeting_id,
                'group_id' => (int) $artifact->group_id,
            ] );
        };
        $path = (string) ( $artifact->path ?? '' );
        if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
            // A retired local original is registered already when its stored copy still reads back the same.
            $object = self::artifact_object( $artifact );
            if ( is_array( $object ) && 'ready' === ( $object['state'] ?? '' ) && ! is_wp_error( self::stored_original( $artifact ) ) ) {
                return $object;
            }
            return new WP_Error( 'meeting_artifact_source_missing', __( 'The meeting artifact source is missing.', 'iarf-network' ) );
        }
        $picture = IARF_Media_Picture_Copy::prepare( $path );
        if ( is_wp_error( $picture ) ) return $picture;
        $stored_path = $picture->path();

        $checksum = hash_file( 'sha256', $stored_path );
        $size = filesize( $stored_path );
        if ( ! is_string( $checksum ) || ! is_int( $size ) ) return $failure();
        $bytes = $size;
        $object = self::artifact_object( $artifact );
        if ( ! is_array( $object ) ) {
            $object = IARF_Media_Registry::create_object( [
                'owner_user_id' => (int) $artifact->created_by,
                'kind' => 'meeting_artifact',
                'original_name' => (string) ( $artifact->file_name ?: basename( $path ) ),
                'mime_type' => (string) $artifact->mime_type,
                'bytes' => $bytes,
                'checksum_sha256' => $checksum,
                'state' => 'copying',
                'metadata' => [ 'artifact_id' => (int) $artifact->id, 'meeting_id' => (int) $artifact->meeting_id, 'group_id' => (int) $artifact->group_id, 'legacy_source_retained' => true ],
            ] );
            if ( is_wp_error( $object ) || ! is_array( $object ) || ! is_string( $object['uuid'] ?? null ) || '' === $object['uuid']
                || ! is_int( $object['id'] ?? null ) || $object['id'] <= 0 ) return $failure();
            $artifact = ( new IARF_Meeting_Artifact_Command_Store() )->save( $artifact, [ 'media_object_uuid' => $object['uuid'] ] );
            if ( is_wp_error( $artifact ) || ! is_object( $artifact ) || ( $artifact->media_object_uuid ?? null ) !== $object['uuid'] ) return $failure();
        } elseif ( ! is_string( $object['uuid'] ?? null ) || '' === $object['uuid'] || ! is_int( $object['id'] ?? null ) || $object['id'] <= 0 ) {
            return $failure();
        }

        $generation = max( 1, (int) $object['source_generation'] );
        if ( ! empty( $object['checksum_sha256'] ) && ! hash_equals( (string) $object['checksum_sha256'], $checksum ) ) $generation++;
        $driver = IARF_Media_Storage_Manager::driver( $object['storage_driver'] ?? '' );
        $current = ! $force && ! is_wp_error( $driver ) && $driver->is_available()
            && ( $object['state'] ?? '' ) === 'ready'
            && hash_equals( (string) ( $object['checksum_sha256'] ?? '' ), $checksum )
            && $driver->exists( $object['storage_key'] ?? '' );
        if ( ! $current ) {
            $driver = IARF_Media_Storage_Manager::preferred_driver();
            if ( is_wp_error( $driver ) ) return $driver;
            $stored = $driver->put( IARF_Media_Storage_Manager::object_key( $object['uuid'], 'original', $generation ), $stored_path );
            if ( is_wp_error( $stored ) ) return $stored;
            if ( ! is_array( $stored ) || ! is_string( $stored['checksum_sha256'] ?? null ) || ! is_int( $stored['bytes'] ?? null )
                || ! is_string( $stored['driver'] ?? null ) || ! is_string( $stored['storage_key'] ?? null )
                || ! is_string( $stored['encryption_key_id'] ?? null )
                || ! hash_equals( $checksum, $stored['checksum_sha256'] ) || $bytes !== $stored['bytes'] ) {
                return new WP_Error( 'meeting_artifact_storage_verification_failed', __( 'Meeting artifact storage verification failed.', 'iarf-network' ) );
            }
        } else {
            $stored = [ 'driver' => $object['storage_driver'], 'storage_key' => $object['storage_key'], 'encryption_key_id' => $object['encryption_key_id'] ];
        }
        if ( ! is_string( $stored['driver'] ?? null ) || ! is_string( $stored['storage_key'] ?? null )
            || ! is_string( $stored['encryption_key_id'] ?? null ) ) return $failure();
        $object_id = $object['id'];
        $object = IARF_Media_Registry::update_object( $object_id, [
            'owner_user_id' => (int) $artifact->created_by,
            'kind' => 'meeting_artifact',
            'original_name' => (string) ( $artifact->file_name ?: basename( $path ) ),
            'mime_type' => (string) $artifact->mime_type,
            'bytes' => $bytes,
            'checksum_sha256' => $checksum,
            'storage_driver' => $stored['driver'],
            'storage_key' => $stored['storage_key'],
            'encryption_key_id' => $stored['encryption_key_id'],
            'source_generation' => $generation,
            'state' => 'ready',
            'metadata' => [ 'artifact_id' => (int) $artifact->id, 'meeting_id' => (int) $artifact->meeting_id, 'group_id' => (int) $artifact->group_id, 'legacy_source_retained' => true ],
        ] );
        if ( is_wp_error( $object ) || ! is_array( $object ) || ( $object['id'] ?? null ) !== $object_id || ( $object['uuid'] ?? '' ) !== ( $artifact->media_object_uuid ?? '' ) ) return $failure();
        try {
            $reference = IARF_Media_Registry::upsert_reference( $object_id, [
            'reference_type' => 'meeting_artifact',
            'reference_id' => (int) $artifact->id,
            'reference_sub_id' => (int) $artifact->meeting_id,
            'role' => 'attachment',
            'visibility' => 'group_private',
            'owner_user_id' => (int) $artifact->created_by,
            'group_id' => (int) $artifact->group_id,
            ] );
            if ( ! is_int( $reference ) || $reference <= 0 ) return $failure();
            $references = IARF_Media_Registry::get_references( $object_id );
            if ( ! is_array( $references ) ) return $failure();
            $reference_verified = false;
            foreach ( $references as $row ) {
                if ( is_array( $row )
                    && ( $row['id'] ?? null ) === $reference
                    && ( $row['object_id'] ?? null ) === $object_id
                    && ( $row['reference_type'] ?? null ) === 'meeting_artifact'
                    && ( $row['reference_id'] ?? null ) === (int) $artifact->id
                    && ( $row['reference_sub_id'] ?? null ) === (int) $artifact->meeting_id
                    && ( $row['role'] ?? null ) === 'attachment'
                    && ( $row['visibility'] ?? null ) === 'group_private'
                    && ( $row['group_id'] ?? null ) === (int) $artifact->group_id
                    && ( $row['owner_user_id'] ?? null ) === (int) $artifact->created_by ) {
                    $reference_verified = true;
                    break;
                }
            }
            if ( ! $reference_verified ) return $failure();
            $verified = IARF_Media_Registry::get_object( $object_id );
        } catch ( Throwable $throwable ) {
            return $failure();
        }
        if ( ! is_array( $verified )
            || ( $verified['id'] ?? null ) !== $object_id
            || ( $verified['uuid'] ?? null ) !== ( $object['uuid'] ?? null )
            || ( $verified['state'] ?? null ) !== 'ready'
            || ( $verified['checksum_sha256'] ?? null ) !== $checksum
            || ( $verified['bytes'] ?? null ) !== $bytes
            || ( $verified['source_generation'] ?? null ) !== $generation
            || ( $verified['storage_driver'] ?? null ) !== $stored['driver']
            || ( $verified['storage_key'] ?? null ) !== $stored['storage_key']
            || ( $verified['encryption_key_id'] ?? null ) !== $stored['encryption_key_id'] ) {
            return $failure();
        }
        return $verified;
    }

    public static function get_artifact_job_state( $artifact_id ) {
        $artifact = self::get_artifact_row_by_id( (int) $artifact_id );
        return [
            'attempt' => $artifact ? max( 0, (int) ( $artifact->media_job_attempt ?? 0 ) ) : 0,
            'reason' => $artifact ? sanitize_key( (string) ( $artifact->media_job_reason ?? '' ) ) : '',
        ];
    }

    public static function set_artifact_job_state( $artifact_id, $attempt = null, $reason = null ) {
        global $wpdb;
        $data = [];
        if ( null !== $attempt ) $data['media_job_attempt'] = max( 0, (int) $attempt );
        if ( null !== $reason ) $data['media_job_reason'] = sanitize_key( (string) $reason );
        if ( $data ) $wpdb->update( ( new self() )->artifacts_table(), $data + [ 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $artifact_id ] );
    }

    public static function clear_artifact_job_state( $artifact_id ) {
        self::set_artifact_job_state( $artifact_id, 0, '' );
    }

    /**
     * The stored original of a local meeting file, as a path in the private storage. The stored copy is read back and
     * compared with the record before it is given out. Only a driver that keeps objects as plain files is used, so no
     * temporary copy is made.
     *
     * @return string|WP_Error
     */
    public static function stored_original( $artifact ) {
        $object = self::artifact_object( $artifact );
        if ( ! is_array( $object ) || 'ready' !== ( $object['state'] ?? '' ) ) {
            return new WP_Error( 'meeting_artifact_no_stored_copy', __( 'The stored copy of this meeting file is not ready.', 'iarf-network' ) );
        }
        $driver = IARF_Media_Storage_Manager::driver( (string) ( $object['storage_driver'] ?? '' ) );
        if ( is_wp_error( $driver ) || ! $driver->is_available() || 'local_private' !== $driver->id() ) {
            return new WP_Error( 'meeting_artifact_no_stored_copy', __( 'The stored copy of this meeting file is not kept as a plain file.', 'iarf-network' ) );
        }
        $materialized = $driver->materialize( (string) ( $object['storage_key'] ?? '' ) );
        if ( is_wp_error( $materialized ) || ! empty( $materialized['cleanup'] ) ) {
            return new WP_Error( 'meeting_artifact_no_stored_copy', __( 'The stored copy of this meeting file cannot be read.', 'iarf-network' ) );
        }
        $path = (string) $materialized['path'];
        if ( hash_file( 'sha256', $path ) !== (string) ( $object['checksum_sha256'] ?? '' ) || filesize( $path ) !== (int) ( $object['bytes'] ?? -1 ) ) {
            return new WP_Error( 'meeting_artifact_stored_copy_differs', __( 'The stored copy of this meeting file does not match its record.', 'iarf-network' ) );
        }
        return $path;
    }

    /**
     * Remove the local original of a meeting file, once the stored copy reads back the same as the local file.
     * Nothing is removed when they differ, or when the file is not in one of the meeting folders.
     *
     * @return bool|WP_Error True when the original was removed, false when there was nothing to remove.
     */
    public static function retire_local_original( $artifact ) {
        $real = (string) ( $artifact->path ?? '' ) !== '' ? realpath( (string) $artifact->path ) : false;
        if ( false === $real || ! is_file( $real ) || ! self::is_safe_local_path( $real ) ) {
            return false;
        }
        $stored = self::stored_original( $artifact );
        if ( is_wp_error( $stored ) ) {
            return $stored;
        }
        if ( hash_file( 'sha256', $real ) !== hash_file( 'sha256', $stored ) || filesize( $real ) !== filesize( $stored ) ) {
            return new WP_Error( 'meeting_artifact_local_differs', __( 'The local file of this meeting file does not match its stored copy.', 'iarf-network' ) );
        }
        if ( ! @unlink( $real ) ) {
            return new WP_Error( 'meeting_artifact_local_remove_failed', __( 'The local file of this meeting file could not be removed.', 'iarf-network' ) );
        }
        $object = self::artifact_object( $artifact );
        if ( is_array( $object ) ) {
            $metadata = is_array( $object['metadata'] ?? null ) ? $object['metadata'] : [];
            $metadata['legacy_source_retained'] = false;
            IARF_Media_Registry::update_object( (int) $object['id'], [ 'metadata' => $metadata ] );
        }
        return true;
    }

    /**
     * Count the local originals of meeting files, and with $apply remove those whose stored copy reads back the same.
     * Without $apply nothing is removed.
     *
     * @return array<string,int|bool>
     */
    public static function local_originals_report( bool $apply ): array {
        global $wpdb;
        $report = [ 'local_originals' => 0, 'verified' => 0, 'unverified' => 0, 'removed' => 0, 'failed' => 0, 'applied' => $apply ];
        $cursor = 0;
        do {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_group_meeting_artifacts WHERE provider = 'local' AND id > %d ORDER BY id ASC LIMIT %d",
                $cursor,
                100
            ) );
            foreach ( (array) $rows as $row ) {
                $cursor = (int) $row->id;
                $real = '' !== (string) ( $row->path ?? '' ) ? realpath( (string) $row->path ) : false;
                if ( false === $real || ! is_file( $real ) || ! self::is_safe_local_path( $real ) ) {
                    continue;
                }
                $report['local_originals']++;
                if ( is_wp_error( self::stored_original( $row ) ) ) {
                    $report['unverified']++;
                    continue;
                }
                $report['verified']++;
                if ( ! $apply ) {
                    continue;
                }
                $retired = self::retire_local_original( $row );
                if ( true === $retired ) {
                    $report['removed']++;
                } elseif ( is_wp_error( $retired ) ) {
                    $report['failed']++;
                }
            }
        } while ( count( (array) $rows ) === 100 );
        return $report;
    }

    public static function artifact_object( $artifact ) {
        $uuid = is_object( $artifact ) ? (string) ( $artifact->media_object_uuid ?? '' ) : '';
        return '' !== $uuid ? IARF_Media_Registry::get_object_by_uuid( $uuid ) : null;
    }

    public static function orphan_artifact_object( $artifact, $reason ) {
        try {
            $object = self::artifact_object( $artifact );
            if ( null === $object ) return true;
            if ( ! is_array( $object ) || ! is_int( $object['id'] ?? null ) || $object['id'] <= 0 ) {
                return new WP_Error( 'meeting_artifact_orphan_failed', __( 'Could not safely orphan meeting artifact media.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
            }
            if ( true !== IARF_Media_Registry::delete_all_references( $object['id'] ) ) {
                return new WP_Error( 'meeting_artifact_orphan_failed', __( 'Could not safely orphan meeting artifact media.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
            }
            $updated = IARF_Media_Registry::update_object( $object['id'], [
                'state' => 'orphaned',
                'metadata' => [ 'artifact_id' => (int) $artifact->id, 'orphaned_at' => time(), 'reason' => is_scalar( $reason ) ? sanitize_key( (string) $reason ) : '' ],
            ] );
            if ( is_array( $updated ) && ( $updated['id'] ?? null ) === $object['id'] && ( $updated['state'] ?? null ) === 'orphaned' ) return true;
        } catch ( Throwable $throwable ) {
            // Return the same safe failure for thrown registry operations.
        }
        return new WP_Error( 'meeting_artifact_orphan_failed', __( 'Could not safely orphan meeting artifact media.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
    }

    private static function canonical_artifact_variants_ready( $artifact, $registry ) {
        $object = self::artifact_object( $artifact );
        if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' ) return false;
        foreach ( array_keys( (array) ( $registry['profiles'] ?? [] ) ) as $profile ) {
            $variant = IARF_Media_Registry::get_variant( $object['id'], $profile );
            if ( ! is_array( $variant ) || ( $variant['state'] ?? '' ) !== 'ready'
                || (int) $variant['source_generation'] !== (int) $object['source_generation'] ) return false;
            $driver = IARF_Media_Storage_Manager::driver( $variant['storage_driver'] ?? '' );
            if ( is_wp_error( $driver ) || ! $driver->exists( $variant['storage_key'] ?? '' ) ) return false;
        }
        return true;
    }

    private static function sync_artifact_variants( $artifact, $registry ) {
        $object = self::artifact_object( $artifact );
        if ( ! is_array( $object ) ) return new WP_Error( 'meeting_artifact_not_canonical', __( 'The meeting artifact has not been copied to canonical storage.', 'iarf-network' ) );
        $driver = IARF_Media_Storage_Manager::driver( $object['storage_driver'] );
        if ( is_wp_error( $driver ) || ! $driver->is_available() ) return new WP_Error( 'meeting_artifact_storage_unavailable', __( 'Meeting artifact storage is unavailable.', 'iarf-network' ) );
        foreach ( (array) ( $registry['profiles'] ?? [] ) as $profile => $profile_data ) {
            $path = (string) ( $profile_data['path'] ?? '' );
            if ( '' === $path || ! is_file( $path ) ) return new WP_Error( 'meeting_artifact_variant_missing', __( 'A meeting artifact derivative is missing.', 'iarf-network' ) );
            $checksum = hash_file( 'sha256', $path );
            $key = IARF_Media_Storage_Manager::object_key( $object['uuid'], $profile . '-' . substr( $checksum, 0, 12 ), $object['source_generation'] );
            $stored = $driver->put( $key, $path );
            if ( is_wp_error( $stored ) ) return $stored;
            if ( ! hash_equals( $checksum, (string) $stored['checksum_sha256'] ) ) return new WP_Error( 'meeting_artifact_variant_verification_failed', __( 'Meeting artifact derivative verification failed.', 'iarf-network' ) );
            $variant = IARF_Media_Registry::upsert_variant( $object['id'], $profile, [
                'source_generation' => $object['source_generation'], 'mime_type' => 'image/webp',
                'width' => (int) ( $profile_data['width'] ?? 0 ), 'height' => (int) ( $profile_data['height'] ?? 0 ),
                'bytes' => (int) $stored['bytes'], 'checksum_sha256' => $stored['checksum_sha256'],
                'storage_driver' => $stored['driver'], 'storage_key' => $stored['storage_key'],
                'encryption_key_id' => $stored['encryption_key_id'], 'state' => 'ready', 'error' => '',
            ] );
            if ( is_wp_error( $variant ) ) return $variant;
        }
        return true;
    }

    private static function update_artifact_derivative_fields( $artifact_id, $fields ) {
        global $wpdb;
        $service = new self();
        if ( empty( $fields ) ) {
            return;
        }

        $data = [];
        if ( array_key_exists( 'derivative_status', $fields ) ) {
            $data['derivative_status'] = sanitize_key( (string) $fields['derivative_status'] );
        }
        if ( array_key_exists( 'derivative_error', $fields ) ) {
            $data['derivative_error'] = sanitize_textarea_field( (string) $fields['derivative_error'] );
        }
        if ( array_key_exists( 'derivative_registry', $fields ) ) {
            $data['derivative_registry'] = (string) $fields['derivative_registry'];
        }
        if ( array_key_exists( 'derivative_updated_at', $fields ) ) {
            $data['derivative_updated_at'] = $fields['derivative_updated_at']
                ? sanitize_text_field( (string) $fields['derivative_updated_at'] )
                : null;
        }

        if ( empty( $data ) ) {
            return;
        }

        $wpdb->update( $service->artifacts_table(), $data + [ 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $artifact_id ] );
    }

    public static function artifact_profiles() {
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
        ];
    }

    public static function artifact_supports_preview( $artifact ) {
        return ! empty( $artifact )
            && ( $artifact->provider ?? '' ) === 'local'
            && IARF_Network_Media_Image_Helper::is_supported_image_mime( (string) ( $artifact->mime_type ?? '' ) );
    }

    public static function get_artifact_source( $artifact ) {
        if ( ! self::artifact_supports_preview( $artifact ) ) {
            return new WP_Error( 'unsupported_source', __( 'This artifact does not support image previews.', 'iarf-network' ) );
        }

        $path = (string) ( $artifact->path ?? '' );
        if ( $path === '' || ! file_exists( $path ) ) {
            $stored = self::stored_original( $artifact );
            if ( is_wp_error( $stored ) ) {
                return new WP_Error( 'missing_source', sprintf( __( 'Meeting artifact %d source file is missing.', 'iarf-network' ), (int) ( $artifact->id ?? 0 ) ) );
            }
            $path = $stored;
        }

        return [
            'path' => $path,
            'mime' => (string) $artifact->mime_type,
        ];
    }

    public static function get_artifact_registry( $artifact ) {
        if ( empty( $artifact->derivative_registry ) ) {
            return [];
        }

        $decoded = json_decode( (string) $artifact->derivative_registry, true );
        return is_array( $decoded ) ? $decoded : [];
    }

    /**
     * What the rows say about a picture's previews (IARF_Media_Registry::variants_ready()). Null when the file is not
     * in the media store, or when no preview was ever made.
     *
     * @return array<string,bool>|null
     */
    private static function stored_previews( $artifact ): ?array {
        $profiles = array_keys( (array) ( self::get_artifact_registry( $artifact )['profiles'] ?? [] ) );
        $object = $profiles ? self::artifact_object( $artifact ) : null;
        return is_array( $object ) ? IARF_Media_Registry::variants_ready( $object, $profiles ) : null;
    }

    private static function artifact_registry_matches_source( $registry, $fingerprint, ?array $stored = null ) {
        if ( ! self::artifact_registry_is_ready( $registry, $stored ) ) {
            return false;
        }

        return ! empty( $registry['fingerprint'] ) && (string) $registry['fingerprint'] === (string) $fingerprint;
    }

    /**
     * Whether every preview is there. The rows say so for a stored file. Without $stored the files in the work
     * directory are looked for: the job stores those files, and a file that is not stored has no rows.
     */
    private static function artifact_registry_is_ready( $registry, ?array $stored = null ) {
        if ( ! is_array( $registry ) || empty( $registry['profiles'] ) || ! is_array( $registry['profiles'] ) ) {
            return false;
        }

        foreach ( $registry['profiles'] as $name => $profile ) {
            $ready = null === $stored
                ? ! empty( $profile['path'] ) && file_exists( $profile['path'] )
                : ! empty( $stored[ $name ] );
            if ( ! $ready ) {
                return false;
            }
        }

        return true;
    }

    public static function artifact_preview_audit_state( $artifact ) {
        $registry = self::get_artifact_registry( $artifact );
        $stored = self::stored_previews( $artifact );
        $meta_status = sanitize_key( (string) ( $artifact->derivative_status ?? '' ) );
        $audit = [
            'status'               => 'pending',
            'meta_status'          => $meta_status,
            'queued'               => self::artifact_is_queued( $meta_status ),
            'registry_ready'       => self::artifact_registry_is_ready( $registry, $stored ),
            'registry_fingerprint' => ! empty( $registry['fingerprint'] ) ? (string) $registry['fingerprint'] : '',
            'fingerprint'          => '',
            'fingerprint_matches'  => false,
            'error'                => sanitize_textarea_field( (string) ( $artifact->derivative_error ?? '' ) ),
        ];

        if ( ! self::artifact_supports_preview( $artifact ) ) {
            $audit['status'] = 'unsupported';
            return $audit;
        }

        $source = self::get_artifact_source( $artifact );
        if ( is_wp_error( $source ) ) {
            $audit['status'] = 'missing_source';
            $audit['error'] = $source->get_error_message();
            return $audit;
        }

        $audit['fingerprint'] = IARF_Network_Media_Image_Helper::build_fingerprint( $source['path'] );
        $audit['fingerprint_matches'] = self::artifact_registry_matches_source( $registry, $audit['fingerprint'], $stored );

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

        return $audit;
    }

    public static function get_artifact_preview_payload( $artifact ) {
        $audit = self::artifact_preview_audit_state( $artifact );
        $payload = [
            'status'   => sanitize_key( (string) ( $audit['status'] ?? 'pending' ) ),
            'profiles' => [],
        ];

        if ( $payload['status'] !== 'ready' ) {
            return $payload;
        }

        foreach ( self::get_artifact_registry( $artifact )['profiles'] as $profile => $profile_data ) {
            if ( empty( $profile_data['path'] ) ) {
                continue;
            }

            $payload['profiles'][ $profile ] = [
                'file'       => basename( $profile_data['path'] ),
                'width'      => ! empty( $profile_data['width'] ) ? (int) $profile_data['width'] : 0,
                'height'     => ! empty( $profile_data['height'] ) ? (int) $profile_data['height'] : 0,
                'mime_type'  => 'image/webp',
                'filesize'   => ! empty( $profile_data['bytes'] ) ? (int) $profile_data['bytes'] : (int) @filesize( $profile_data['path'] ),
                'source_url' => self::artifact_preview_url( $artifact, $profile ),
            ];
        }

        if ( ! empty( $payload['profiles'] ) ) {
            $payload['status'] = 'ready';
        }

        return $payload;
    }

    private static function parse_audit_filter_values( $values ) {
        if ( is_array( $values ) ) {
            $raw_values = $values;
        } else {
            $raw_values = preg_split( '/[\s,]+/', (string) $values );
        }

        return array_values( array_unique( array_filter( array_map(
            static function( $value ) {
                return sanitize_key( (string) $value );
            },
            (array) $raw_values
        ) ) ) );
    }

    private static function audit_filter_matches( $value, $allowed ) {
        $allowed = is_array( $allowed ) ? $allowed : [];
        if ( empty( $allowed ) ) {
            return true;
        }

        return in_array( sanitize_key( (string) $value ), $allowed, true );
    }

    public static function artifact_preview_url( $artifact, $profile ) {
        $object = self::artifact_object( $artifact );
        // A preview of an earlier file still has its row, and the asset route refuses it. The preview route answers.
        if ( is_array( $object ) && false !== ( self::stored_previews( $artifact )[ $profile ] ?? null ) ) {
            $url = IARF_Media_Delivery_Service::url_for( $object, sanitize_key( (string) $profile ) );
            if ( '' !== $url ) return $url;
        }
        $query = [
            '_wpnonce' => wp_create_nonce( 'wp_rest' ),
        ];

        $version = ! empty( $artifact->derivative_updated_at ) ? strtotime( (string) $artifact->derivative_updated_at ) : 0;
        if ( $version > 0 ) {
            $query['v'] = $version;
        }

        return esc_url_raw( add_query_arg(
            $query,
            rest_url( sprintf(
                'iarf/v1/groups/%d/meetings/%d/artifacts/%d/preview/%s',
                (int) $artifact->group_id,
                (int) $artifact->meeting_id,
                (int) $artifact->id,
                sanitize_key( (string) $profile )
            ) )
        ) );
    }

    private static function artifact_derivative_base_dir() {
        return IARF_Media_Storage_Manager::work_dir( 'meeting-artifacts' );
    }

    private static function artifact_derivative_dir( $artifact_id ) {
        $base = self::artifact_derivative_base_dir();
        return '' === $base ? '' : $base . '/artifact-' . (int) $artifact_id;
    }

    private static function artifact_is_queued( string $derivative_status ): bool {
        return in_array( $derivative_status, [ 'queued', 'retrying' ], true );
    }

    /**
     * Upgrade step for the retired derivative queue: its option is deleted only when it holds no entry. A queue that
     * still holds entries keeps its option, so nothing stored is lost, and the counting query shows them.
     */
    public static function retire_derivative_queue(): bool {
        if ( [] === get_option( 'iarf_network_meeting_artifact_derivative_queue', false ) ) {
            delete_option( 'iarf_network_meeting_artifact_derivative_queue' );
        }
        return true;
    }

    public static function cleanup_artifact_derivative_files( $artifact_id ) {
        $dir = self::artifact_derivative_dir( $artifact_id );
        if ( ! is_dir( $dir ) ) {
            return;
        }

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

    public static function serve_artifact_file( $path, $mime, $cache_control ) {
        nocache_headers();
        header( 'Content-Type: ' . (string) $mime );
        header( 'Content-Length: ' . (string) filesize( $path ) );
        header( 'Cache-Control: ' . (string) $cache_control );
        header( 'X-Robots-Tag: noindex, noimageindex' );
        header( 'Content-Disposition: inline; filename="' . basename( $path ) . '"' );
        readfile( $path );
        exit;
    }
    public static function delete_local_file_if_safe( $path ) {
        $real = realpath( $path );
        if ( $real && self::is_safe_local_path( $real ) && file_exists( $real ) ) {
            @unlink( $real );
        }
    }

    public static function remove_empty_local_meeting_dir( $group_id, $meeting_id ) {
        $dir = self::local_meeting_dir( (int) $group_id, (int) $meeting_id );
        $real_dir = realpath( $dir );
        if ( ! $real_dir || ! is_dir( $real_dir ) || ! self::is_safe_local_path( $real_dir . DIRECTORY_SEPARATOR . 'placeholder' ) ) {
            return;
        }

        // The guard file is the only non-artifact file created in this directory.
        // Leave any unexpected content untouched rather than recursively deleting it.
        $guard = trailingslashit( $real_dir ) . 'index.php';
        if ( is_file( $guard ) ) @unlink( $guard );

        $entries = @scandir( $real_dir );
        if ( is_array( $entries ) && count( array_diff( $entries, [ '.', '..' ] ) ) === 0 ) {
            @rmdir( $real_dir );
        }
    }

    public static function is_safe_local_path( $path ) {
        $path = wp_normalize_path( (string) $path );
        foreach ( [ self::local_base_dir(), self::legacy_local_base_dir() ] as $base ) {
            $real_base = realpath( $base );
            if ( $real_base && 0 === strpos( $path, trailingslashit( wp_normalize_path( $real_base ) ) ) ) return true;
        }
        return false;
    }
}
