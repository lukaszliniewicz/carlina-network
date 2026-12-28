<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The one read of a course's syllabus write snapshot: every syllabus row
 * with its contributors, and every attachment of the course.
 *
 * Both the course service's snapshot read and the resource draft writer's
 * syllabus token take their rows from here, so the token a resource write
 * reports from just before its change cannot drift from the token a
 * syllabus read hands the plan step. The course service holds the draft
 * writer, so the shared read lives in neither: it sits beside them.
 */
final class IARF_LMS_Syllabus_Write_Snapshot {

    /**
     * Read the write snapshot of one course.
     *
     * @param int $course_id Course ID.
     * @return array{items:array,course_materials:array,revision_attachments:array}|WP_Error
     */
    public static function read( $course_id ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $wpdb->last_error = '';
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            $course_id
        ) );
        if ( ! empty( $wpdb->last_error ) ) return self::read_failed();
        if ( ! $exists ) return new WP_Error( 'not_found', 'Course not found.', [ 'status' => 404 ] );

        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The snapshot must hash and write back the rows as they stand, not a cached copy.
        $items = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE course_id = %d ORDER BY id ASC',
            $wpdb->prefix . 'iarf_lms_syllabus',
            $course_id
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) || ! is_array( $items ) ) return self::read_failed();
        if ( ! empty( $items ) ) {
            $ids = array_map( static function( $item ) { return (int) ( $item['id'] ?? 0 ); }, $items );
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder list is built from the course's own integer IDs; every value is bound through prepare().
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT syllabus_id, library_author_id, role, display_name, sort_order FROM {$wpdb->prefix}iarf_lms_syllabus_contributors WHERE course_id = %d AND syllabus_id IN ({$placeholders}) ORDER BY syllabus_id ASC, sort_order ASC, id ASC",
                array_merge( [ $course_id ], $ids )
            ), ARRAY_A );
            if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) return self::read_failed();
            $by_syllabus = [];
            foreach ( $rows as $row ) {
                $by_syllabus[(int) $row['syllabus_id']][] = [
                    'library_author_id' => (int) $row['library_author_id'],
                    'role' => (string) $row['role'],
                    'display_name' => (string) ( $row['display_name'] ?? '' ),
                    'sort_order' => (int) $row['sort_order'],
                ];
            }
            foreach ( $items as &$item ) $item['contributors'] = $by_syllabus[(int) $item['id']] ?? [];
            unset( $item );
        }
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The snapshot must hash and write back the rows as they stand, not a cached copy.
        $attachments = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE course_id = %d ORDER BY syllabus_id ASC, sort_order ASC, id ASC',
            $wpdb->prefix . 'iarf_lms_attachments',
            $course_id
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) || ! is_array( $attachments ) ) return self::read_failed();
        $course_materials = array_values( array_filter( (array) $attachments, function( $attachment ) {
            return empty( $attachment['syllabus_id'] );
        } ) );

        return [
            'items' => (array) $items,
            'course_materials' => $course_materials,
            'revision_attachments' => (array) $attachments,
        ];
    }

    private static function read_failed() {
        return new WP_Error( 'syllabus_snapshot_read_failed', 'The syllabus snapshot could not be read.', [ 'status' => 503 ] );
    }
}
