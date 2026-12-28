<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Fresh course revision storage; callers own transactions and notifications. */
final class IARF_LMS_Course_Revision_Store {
    /** Read the owning record, optionally under the caller's transaction lock. */
    public function get_record( $course_id, $lock_for_update = false ) {
        global $wpdb;
        $course = $lock_for_update
            ? $wpdb->get_row( $wpdb->prepare( "SELECT id, source_language, content_revision, published_revision_id, publication_state, sync_state FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE", (int) $course_id ) )
            : $wpdb->get_row( $wpdb->prepare( "SELECT id, source_language, content_revision, published_revision_id, publication_state, sync_state FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", (int) $course_id ) );
        if ( ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'course_revision_read_failed', 'The course revision could not be read.', [ 'status' => 503 ] );
        }
        return $course;
    }

    public function assert_expected_revision( $course_id, $expected_revision, $lock_for_update = false ) {
        $course = $this->get_record( $course_id, $lock_for_update );
        if ( is_wp_error( $course ) ) return $course;
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( null === $expected_revision || $expected_revision === '' ) return new WP_Error( 'expected_revision_required', 'expected_revision is required for this write.', [ 'status' => 428, 'content_revision' => (int) $course->content_revision ] );
        if ( (int) $expected_revision !== (int) $course->content_revision ) return new WP_Error( 'course_revision_conflict', 'The course changed after it was read.', [ 'status' => 409, 'expected_revision' => (int) $expected_revision, 'content_revision' => (int) $course->content_revision ] );
        return true;
    }

    /** Advance storage only, preserving zero affected rows as valid. */
    public function advance_course_revision( $course_id, $sync_state ) {
        global $wpdb;
        $ok = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_courses SET content_revision = content_revision + 1, updated_at = UTC_TIMESTAMP(), sync_state = %s, publication_state = CASE WHEN status = 'published' AND published_revision_id > 0 THEN 'published' ELSE 'draft' END WHERE id = %d",
            sanitize_key( $sync_state ), (int) $course_id
        ) );
        if ( false === $ok ) return new WP_Error( 'course_revision_failed', 'Could not advance course revision.', [ 'status' => 500 ] );
        $revision = $wpdb->get_var( $wpdb->prepare( "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) );
        if ( ! empty( $wpdb->last_error ) || null === $revision || false === $revision ) {
            return new WP_Error( 'course_revision_read_failed', 'The advanced course revision could not be read.', [ 'status' => 503 ] );
        }
        return (int) $revision;
    }

}
