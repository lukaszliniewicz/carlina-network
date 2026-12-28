<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Repair protected attachments whose _wp_attached_file still holds the
 * absolute staging path from before protected ingestion stored a basename.
 * Canonical bytes live in private storage, so the repair only changes the
 * stored path value, never the stored file.
 *
 * Usage:
 *   wp iarf-network-media repair-protected-attached-files            # dry run
 *   wp iarf-network-media repair-protected-attached-files --apply    # apply
 */
class IARF_Protected_Media_Attached_File_Repair {
    public function __invoke( $args, $assoc_args ) {
        unset( $args );
        $result = self::run( ! empty( $assoc_args['apply'] ) );
        WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
        if ( $result['dry_run'] ) {
            WP_CLI::success( sprintf( '%d attachment(s) would be repaired. Re-run with --apply to change them.', (int) $result['count'] ) );
        } else {
            WP_CLI::success( sprintf( '%d attachment(s) repaired.', (int) $result['count'] ) );
        }
    }

    public static function run( $apply = false ) {
        global $wpdb;

        $work_base = self::work_base_dir();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id AS attachment_id, meta_value AS attached_file FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
            '_wp_attached_file',
            $wpdb->esc_like( $work_base ) . '/%'
        ), ARRAY_A );

        $attachment_ids = [];
        $replacements = [];
        foreach ( (array) $rows as $row ) {
            $repaired = self::affected_value( (string) ( $row['attached_file'] ?? '' ), $work_base );
            if ( null === $repaired ) {
                continue;
            }
            $attachment_id = (int) ( $row['attachment_id'] ?? 0 );
            if ( $attachment_id <= 0 ) {
                continue;
            }
            $attachment_ids[] = $attachment_id;
            $replacements[ $attachment_id ] = $repaired;
            if ( $apply ) {
                update_post_meta( $attachment_id, '_wp_attached_file', $repaired );
            }
        }
        sort( $attachment_ids );

        return [
            'dry_run'        => ! $apply,
            'count'          => count( $attachment_ids ),
            'attachment_ids' => $attachment_ids,
            'replacements'   => $replacements,
        ];
    }

    /**
     * The value new protected ingests store: the basename alone. Returns
     * null when the stored value is not an absolute path inside the media
     * work directory, so other attachments are never touched.
     */
    public static function affected_value( $attached_file, $work_base = null ) {
        $attached_file = self::normalize_path( (string) $attached_file );
        $work_base = self::normalize_path( null === $work_base ? self::work_base_dir() : (string) $work_base );
        if ( '' === $attached_file || '' === $work_base ) {
            return null;
        }
        $is_absolute = '/' === $attached_file[0] || (bool) preg_match( '/^[A-Za-z]:\//', $attached_file );
        if ( ! $is_absolute || 0 !== strpos( $attached_file, $work_base . '/' ) ) {
            return null;
        }
        $repaired = basename( $attached_file );
        return '' !== $repaired && '.' !== $repaired ? $repaired : null;
    }

    public static function work_base_dir() {
        return self::normalize_path( dirname( IARF_Media_Storage_Manager::work_dir( 'imports' ) ) );
    }

    private static function normalize_path( $path ) {
        $path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
        return rtrim( (string) $path, '/' );
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf-network-media repair-protected-attached-files', 'IARF_Protected_Media_Attached_File_Repair' );
}
