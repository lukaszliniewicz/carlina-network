<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Internal-only ingestion of a trusted local file into canonical Network media.
 *
 * This service deliberately has no REST route and never accepts a caller-supplied
 * filesystem path through MCP. REST-facing importers first acquire and validate
 * a source into a Network-owned work directory, then call this service.
 */
final class IARF_Protected_Media_Ingest_Service {
    const DEFAULT_REFERENCE_TYPE = 'user_library';
    const DEFAULT_ROLE = 'attachment';

    /**
     * Copy a validated source into a private staging directory, create the
     * compatibility attachment, copy it to canonical storage, and remove the
     * staging source.
     *
     * @param string $source_path Trusted readable local source.
     * @param array  $args        Ingestion metadata and access reference.
     * @return array|WP_Error
     */
    public static function ingest_file( $source_path, $args = [] ) {
        $source_path = (string) $source_path;
        if ( '' === $source_path || ! is_file( $source_path ) || ! is_readable( $source_path ) ) {
            return new WP_Error(
                'protected_media_source_missing',
                'The protected media source file is unavailable.',
                [ 'status' => 400 ]
            );
        }
        if ( ! class_exists( 'IARF_Media_Attachment_Bridge' )
            || ! class_exists( 'IARF_Media_Registry' )
            || ! class_exists( 'IARF_Media_Storage_Manager' )
        ) {
            return new WP_Error(
                'protected_media_unavailable',
                'Protected Network media storage is unavailable.',
                [ 'status' => 503 ]
            );
        }

        $args = wp_parse_args( is_array( $args ) ? $args : [], [
            'filename'         => basename( $source_path ),
            'mime_type'        => '',
            'title'            => '',
            'caption'          => '',
            'description'      => '',
            'alt_text'         => '',
            'owner_user_id'    => 0,
            'kind'             => 'app_media',
            'usage'            => 'media_library',
            'visibility'       => 'user_private',
            'group_id'         => 0,
            'reference_type'   => self::DEFAULT_REFERENCE_TYPE,
            'reference_id'     => 0,
            'reference_sub_id' => 0,
            'role'             => self::DEFAULT_ROLE,
            'width'            => 0,
            'height'           => 0,
            'checksum_sha256'  => '',
            'metadata'         => [],
        ] );
        $args['metadata'] = is_array( $args['metadata'] ) ? $args['metadata'] : [];

        $filename = sanitize_file_name( (string) $args['filename'] );
        $mime_type = sanitize_mime_type( (string) $args['mime_type'] );
        if ( '' === $filename || '' === $mime_type ) {
            return new WP_Error(
                'protected_media_metadata_required',
                'A validated filename and MIME type are required.',
                [ 'status' => 400 ]
            );
        }

        $actual_bytes = (int) filesize( $source_path );
        $actual_checksum = hash_file( 'sha256', $source_path );
        if ( $actual_bytes <= 0 || ! is_string( $actual_checksum ) || ! preg_match( '/^[a-f0-9]{64}$/', $actual_checksum ) ) {
            return new WP_Error(
                'protected_media_source_unreadable',
                'The protected media source could not be measured or checksummed.',
                [ 'status' => 400 ]
            );
        }
        $expected_checksum = strtolower( trim( (string) $args['checksum_sha256'] ) );
        if ( '' !== $expected_checksum
            && ( ! preg_match( '/^[a-f0-9]{64}$/', $expected_checksum )
                || ! hash_equals( $expected_checksum, $actual_checksum ) )
        ) {
            return new WP_Error(
                'protected_media_checksum_mismatch',
                'The protected media source checksum does not match the validated source.',
                [ 'status' => 409 ]
            );
        }

        // The size comes from the header, before the picture is copied or decoded.
        if ( IARF_Media_Picture_Limits::is_raster_mime( $mime_type ) ) {
            $measured = IARF_Media_Picture_Limits::inspect( $source_path );
            if ( is_wp_error( $measured ) ) return $measured;
        }

        $staged = self::stage_private_copy( $source_path, $filename, $actual_bytes, $actual_checksum );
        if ( is_wp_error( $staged ) ) return $staged;

        // A picture is stored upright and without its metadata. The result replaces the verified copy,
        // so the checksum, size and dimensions below are those of what is stored.
        $picture = IARF_Media_Image_Normaliser::normalise( $staged, self::normalised_path( $staged ) );
        if ( is_wp_error( $picture ) ) {
            wp_delete_file( $staged );
            return $picture;
        }
        if ( is_array( $picture ) ) {
            wp_delete_file( $staged );
            $staged = $picture['path'];
            @chmod( $staged, 0600 );
            $actual_bytes = (int) filesize( $staged );
            $actual_checksum = hash_file( 'sha256', $staged );
            $args['width'] = $picture['width'];
            $args['height'] = $picture['height'];
        }

        $attachment_id = 0;
        $object = null;
        try {
            $attachment_id = self::create_attachment( $staged, $args, $filename, $mime_type, $actual_bytes );
            if ( is_wp_error( $attachment_id ) ) return $attachment_id;

            $registered = IARF_Media_Attachment_Bridge::register_attachment( $attachment_id );
            if ( is_wp_error( $registered ) ) {
                $rolled_back = self::rollback_attachment( $attachment_id );
                if ( is_wp_error( $rolled_back ) ) return $rolled_back;
                return new WP_Error(
                    'protected_media_storage_failed',
                    $registered->get_error_message(),
                    [ 'status' => 503, 'source_code' => $registered->get_error_code() ]
                );
            }
            $object = $registered;

            // Canonical bytes are verified in private storage now, so the
            // compatibility attachment must not keep the staged absolute
            // path: the staged file is deleted below and WordPress would
            // publish that server path in uploads URLs. Store the basename,
            // matching the attachment metadata file set in create_attachment().
            update_post_meta( $attachment_id, '_wp_attached_file', basename( $staged ) );

            $object_metadata = is_array( $object['metadata'] ?? null ) ? $object['metadata'] : [];
            $object_metadata = array_replace( $object_metadata, [
                'width'             => max( 0, (int) $args['width'] ),
                'height'            => max( 0, (int) $args['height'] ),
                'usage'             => sanitize_key( (string) $args['usage'] ),
                'visibility'        => sanitize_key( (string) $args['visibility'] ),
                'source_quarantined'=> true,
            ], is_array( $args['metadata'] ) ? $args['metadata'] : [] );
            $updated = IARF_Media_Registry::update_object( (int) $object['id'], [
                'kind'             => sanitize_key( (string) $args['kind'] ),
                'owner_user_id'    => max( 0, (int) $args['owner_user_id'] ),
                'original_name'    => $filename,
                'metadata'         => $object_metadata,
            ] );
            if ( is_wp_error( $updated ) ) {
                $rolled_back = self::rollback_attachment( $attachment_id, $object );
                if ( is_wp_error( $rolled_back ) ) return $rolled_back;
                return $updated;
            }
            $object = $updated;

            $reference_type = sanitize_key( (string) $args['reference_type'] );
            $reference_object_id = max( 0, (int) $args['reference_id'] );
            if ( 'activity_pending' === $reference_type && $reference_object_id <= 0 ) {
                $reference_object_id = (int) $attachment_id;
            }
            $reference_id = IARF_Media_Registry::upsert_reference( (int) $object['id'], [
                'reference_type'   => $reference_type,
                'reference_id'     => $reference_object_id,
                'reference_sub_id' => max( 0, (int) $args['reference_sub_id'] ),
                'role'             => sanitize_key( (string) $args['role'] ),
                'visibility'       => sanitize_key( (string) $args['visibility'] ),
                'owner_user_id'    => max( 0, (int) $args['owner_user_id'] ),
                'group_id'         => max( 0, (int) $args['group_id'] ),
            ] );
            if ( is_wp_error( $reference_id ) ) {
                $rolled_back = self::rollback_attachment( $attachment_id, $object );
                if ( is_wp_error( $rolled_back ) ) return $rolled_back;
                return $reference_id;
            }

            return [
                'attachment_id' => (int) $attachment_id,
                'object'        => $object,
                'reference_id'  => (int) $reference_id,
                'checksum_sha256' => $actual_checksum,
                'bytes'         => $actual_bytes,
            ];
        } catch ( Throwable $error ) {
            if ( $attachment_id > 0 ) {
                $rolled_back = self::rollback_attachment( $attachment_id, $object );
                if ( is_wp_error( $rolled_back ) ) return $rolled_back;
            }
            error_log( sprintf( 'iarf-network: protected media ingestion failed: %s', $error->getMessage() ) );
            return new WP_Error(
                'protected_media_ingest_failed',
                'The protected media file could not be ingested.',
                [ 'status' => 500 ]
            );
        } finally {
            if ( is_file( $staged ) ) wp_delete_file( $staged );
        }
    }

    private static function create_attachment( $staged, $args, $filename, $mime_type, $bytes ) {
        $title = sanitize_text_field( (string) $args['title'] );
        if ( '' === $title ) $title = sanitize_text_field( pathinfo( $filename, PATHINFO_FILENAME ) );
        $attachment_id = wp_insert_attachment( [
            'post_mime_type' => $mime_type,
            'post_title'     => $title,
            'post_excerpt'   => sanitize_textarea_field( (string) $args['caption'] ),
            'post_content'   => wp_kses_post( (string) $args['description'] ),
            'post_status'    => 'inherit',
            'post_author'    => max( 0, (int) $args['owner_user_id'] ),
        ], $staged, 0, true );
        if ( is_wp_error( $attachment_id ) ) return $attachment_id;
        if ( (int) $attachment_id < 1 ) {
            return new WP_Error(
                'protected_media_attachment_failed',
                'The protected media attachment could not be created.',
                [ 'status' => 500 ]
            );
        }

        update_post_meta( $attachment_id, '_iarf_app_media', '1' );
        update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( (string) $args['alt_text'] ) );
        update_post_meta( $attachment_id, '_iarf_protected_source_quarantined', '1' );
        if ( function_exists( 'iarf_network_update_attachment_media_metadata' ) ) {
            iarf_network_update_attachment_media_metadata( $attachment_id, [
                'owner_user_id' => max( 0, (int) $args['owner_user_id'] ),
                'usage'         => sanitize_key( (string) $args['usage'] ),
                'visibility'    => sanitize_key( (string) $args['visibility'] ),
                'group_id'      => max( 0, (int) $args['group_id'] ),
                'object_id'     => max( 0, (int) $args['reference_id'] ),
            ] );
        }

        $width = max( 0, (int) $args['width'] );
        $height = max( 0, (int) $args['height'] );
        if ( 0 === strpos( $mime_type, 'image/' ) && $width > 0 && $height > 0 ) {
            wp_update_attachment_metadata( $attachment_id, [
                'width'    => $width,
                'height'   => $height,
                'file'     => basename( $staged ),
                'filesize' => max( 0, (int) $bytes ),
                'sizes'    => [],
            ] );
        }

        foreach ( [
            '_iarf_media_creator'       => 'creator',
            '_iarf_media_source_label'  => 'source_label',
            '_iarf_media_source_url'    => 'source_url_attribution',
            '_iarf_media_licence'       => 'licence',
            '_iarf_media_rights_note'   => 'rights_note',
            '_iarf_media_import_source' => 'import_source',
        ] as $meta_key => $argument_key ) {
            $value = (string) ( $args['metadata'][ $argument_key ] ?? '' );
            if ( '' === trim( $value ) ) continue;
            $value = 'source_url_attribution' === $argument_key
                ? esc_url_raw( $value, [ 'http', 'https' ] )
                : sanitize_textarea_field( $value );
            if ( '' !== $value ) update_post_meta( $attachment_id, $meta_key, $value );
        }
        update_post_meta( $attachment_id, '_iarf_media_checksum_sha256', hash_file( 'sha256', $staged ) );

        return (int) $attachment_id;
    }

    private static function normalised_path( $staged ) {
        $extension = sanitize_key( pathinfo( (string) $staged, PATHINFO_EXTENSION ) );
        return trailingslashit( dirname( (string) $staged ) ) . 'normalised-' . bin2hex( random_bytes( 16 ) ) . ( $extension ? '.' . $extension : '' );
    }

    private static function stage_private_copy( $source_path, $filename, $expected_bytes, $expected_checksum ) {
        $dir = IARF_Media_Storage_Manager::prepare_work_dir( 'imports' );
        if ( is_wp_error( $dir ) ) return $dir;
        @file_put_contents( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" );
        @file_put_contents( trailingslashit( $dir ) . '.htaccess', "Deny from all\n" );

        try {
            $random = bin2hex( random_bytes( 16 ) );
        } catch ( Throwable $error ) {
            $random = wp_generate_password( 32, false, false );
        }
        $extension = sanitize_key( pathinfo( $filename, PATHINFO_EXTENSION ) );
        $target = trailingslashit( $dir ) . 'import-' . $random . ( $extension ? '.' . $extension : '' );

        $input = fopen( $source_path, 'rb' );
        $output = fopen( $target, 'xb' );
        if ( false === $input || false === $output ) {
            if ( is_resource( $input ) ) fclose( $input );
            if ( is_resource( $output ) ) fclose( $output );
            if ( is_file( $target ) ) wp_delete_file( $target );
            return new WP_Error(
                'protected_media_stage_failed',
                'Could not open private import staging.',
                [ 'status' => 503 ]
            );
        }

        $copied = stream_copy_to_stream( $input, $output );
        fclose( $input );
        if ( function_exists( 'fsync' ) ) fsync( $output );
        fclose( $output );
        $staged_bytes = is_file( $target ) ? (int) filesize( $target ) : 0;
        $staged_checksum = is_file( $target ) ? hash_file( 'sha256', $target ) : false;
        if ( false === $copied
            || (int) $copied !== (int) $expected_bytes
            || $staged_bytes !== (int) $expected_bytes
            || ! is_string( $staged_checksum )
            || ! hash_equals( (string) $expected_checksum, $staged_checksum )
        ) {
            if ( is_file( $target ) ) wp_delete_file( $target );
            return new WP_Error(
                'protected_media_stage_failed',
                'Could not verify private import staging.',
                [ 'status' => 503 ]
            );
        }
        @chmod( $target, 0600 );
        return $target;
    }

    /**
     * Permanently compensate an ingest that has not been committed by its
     * owner service. This removes the canonical bytes as well as the
     * compatibility attachment and registry rows.
     *
     * @return true|WP_Error
     */
    public static function compensate_attachment( $attachment_id ) {
        $attachment_id = max( 0, (int) $attachment_id );
        if ( $attachment_id <= 0 ) return true;
        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        return self::rollback_attachment( $attachment_id, $object );
    }

    private static function rollback_attachment( $attachment_id, $object = null ) {
        $attachment_id = max( 0, (int) $attachment_id );
        if ( ! is_array( $object ) && $attachment_id > 0 ) {
            $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        }
        if ( is_array( $object ) && ! empty( $object['id'] ) && ! empty( $object['storage_key'] ) ) {
            $driver = IARF_Media_Storage_Manager::driver( (string) ( $object['storage_driver'] ?? '' ) );
            if ( is_wp_error( $driver ) ) return $driver;
            if ( ! $driver->delete( (string) $object['storage_key'] ) ) {
                return new WP_Error(
                    'protected_media_compensation_failed',
                    'The canonical protected media object could not be removed.',
                    [ 'status' => 503 ]
                );
            }
        }
        if ( $attachment_id > 0 && false === wp_delete_attachment( $attachment_id, true ) ) {
            return new WP_Error(
                'protected_media_attachment_compensation_failed',
                'The incomplete protected media attachment could not be removed.',
                [ 'status' => 500 ]
            );
        }
        if ( is_array( $object ) && ! empty( $object['id'] ) && method_exists( 'IARF_Media_Registry', 'purge_object' ) ) {
            if ( ! IARF_Media_Registry::purge_object( (int) $object['id'] ) ) {
                return new WP_Error(
                    'protected_media_registry_compensation_failed',
                    'The protected media registry rows could not be removed.',
                    [ 'status' => 500 ]
                );
            }
        }
        return true;
    }
}
