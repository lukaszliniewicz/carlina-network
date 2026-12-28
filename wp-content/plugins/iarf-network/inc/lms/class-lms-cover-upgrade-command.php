<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Courses imported before the full Library cover was taken still show the Library's
 * 300-pixel thumbnail. This command counts them, and with --apply points each one at the
 * Library's full cover. Only a picture that is exactly the item's current thumbnail is
 * replaced, and only where the Library still has a different full cover. Published
 * revisions keep their picture until the course is published again.
 */
final class IARF_LMS_Cover_Upgrade_Command {
    /**
     * Replace imported courses' thumbnail pictures with the Library's full cover.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Write the full cover into each course. Without it the command only counts.
     *
     * @param array $args       Unused.
     * @param array $assoc_args Options.
     */
    public function upgrade( $args, $assoc_args ) {
        global $wpdb;

        if ( ! class_exists( 'Free_Library_Database' ) || ! function_exists( 'free_library_get_local_file_url' ) ) {
            WP_CLI::error( 'The Library is not active, so its covers cannot be read.' );
        }

        $apply       = ! empty( $assoc_args['apply'] );
        $courses     = (array) $wpdb->get_results(
            "SELECT id, library_item_id, image_url FROM {$wpdb->prefix}iarf_lms_courses WHERE library_item_id > 0 AND image_url <> ''",
            ARRAY_A
        );
        $item_ids    = array_values( array_unique( array_map( static fn( $course ) => (int) $course['library_item_id'], $courses ) ) );
        $items_table = Free_Library_Database::instance()->get_table_name( 'items' );
        $items       = array();
        if ( array() !== $item_ids ) {
            $rows = (array) $wpdb->get_results(
                "SELECT id, thumbnail_path, og_image_path, visibility FROM {$items_table} WHERE id IN (" . implode( ',', array_map( 'intval', $item_ids ) ) . ')',
                OBJECT
            );
            foreach ( $rows as $row ) {
                $items[ (int) $row->id ] = $row;
            }
        }

        $report = array(
            'courses'      => count( $courses ),
            'thumbnail'    => 0,
            'upgradable'   => 0,
            'updated'      => 0,
            'no_library'   => 0,
        );
        foreach ( $courses as $course ) {
            $item = $items[ (int) $course['library_item_id'] ] ?? null;
            if ( null === $item ) {
                ++$report['no_library'];
                continue;
            }
            // A private cover is served through a token minted per request, so no stored address can match it.
            if ( 'private' === (string) $item->visibility ) {
                continue;
            }
            $thumbnail = (string) free_library_get_local_file_url( (string) $item->thumbnail_path );
            if ( '' === $thumbnail || $thumbnail !== (string) $course['image_url'] ) {
                continue;
            }
            ++$report['thumbnail'];
            $full = (string) free_library_get_local_file_url( (string) $item->og_image_path );
            if ( '' === $full || $full === $thumbnail ) {
                continue;
            }
            ++$report['upgradable'];
            if ( $apply ) {
                $written = $wpdb->update(
                    $wpdb->prefix . 'iarf_lms_courses',
                    array( 'image_url' => $full, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ),
                    array( 'id' => (int) $course['id'] )
                );
                if ( false === $written ) {
                    WP_CLI::error( sprintf( 'Could not update course %d. The %d course(s) updated before it keep their new picture.', (int) $course['id'], $report['updated'] ) );
                }
                ++$report['updated'];
            }
        }

        WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT ) );
        if ( $apply ) {
            WP_CLI::success( sprintf( '%d course picture(s) now use the Library\'s full cover.', $report['updated'] ) );
        } else {
            WP_CLI::success( sprintf( '%d course picture(s) would use the full cover. Run with --apply to change them.', $report['upgradable'] ) );
        }
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf-lms covers', 'IARF_LMS_Cover_Upgrade_Command' );
}
