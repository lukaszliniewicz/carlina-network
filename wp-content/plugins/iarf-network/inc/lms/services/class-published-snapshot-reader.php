<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Read immutable published LMS snapshots through their current revision pointer. */
final class IARF_LMS_Published_Snapshot_Reader {
    public function get( $course_id, $require_active_course = true ) {
        global $wpdb;

        if ( $require_active_course ) {
            $payload = $wpdb->get_var( $wpdb->prepare(
                "SELECT r.payload FROM {$wpdb->prefix}iarf_lms_courses c INNER JOIN {$wpdb->prefix}iarf_lms_course_revisions r ON r.id = c.published_revision_id WHERE c.id = %d AND c.status = 'published' AND r.revision_state = 'published'",
                $course_id
            ) );
        } else {
            $payload = $wpdb->get_var( $wpdb->prepare(
                "SELECT r.payload FROM {$wpdb->prefix}iarf_lms_courses c INNER JOIN {$wpdb->prefix}iarf_lms_course_revisions r ON r.id = c.published_revision_id WHERE c.id = %d AND r.revision_state = 'published'",
                $course_id
            ) );
        }

        return $this->decode_payload( $payload );
    }

    /**
     * Read active snapshots; positive requested IDs remain present with null when unavailable.
     * Empty input returns without a database query.
     *
     * Archived courses are still published content: members keep reading
     * them. Readers that show a member their own courses (Calendar, digest)
     * pass $include_archived; drafts never have a snapshot here either way.
     *
     * @param array $course_ids       Requested course IDs.
     * @param bool  $include_archived Also read archived courses' snapshots.
     * @return array<int, array|null>
     */
    public function get_many( array $course_ids, $include_archived = false ) {
        global $wpdb;

        $ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ), static function ( $course_id ) {
            return $course_id > 0;
        } ) ) );
        if ( empty( $ids ) ) return [];

        $snapshots = array_fill_keys( $ids, null );
        $params = array_merge( [ $wpdb->prefix . 'iarf_lms_courses', $wpdb->prefix . 'iarf_lms_course_revisions' ], $ids );
        $rows = $include_archived
            ? $wpdb->get_results(
                $wpdb->prepare(
                    sprintf( "SELECT c.id AS course_id,r.payload FROM %%i c INNER JOIN %%i r ON r.id = c.published_revision_id WHERE c.id IN (%s) AND c.status IN ('published','archived') AND r.revision_state = 'published'", implode( ',', array_fill( 0, count( $ids ), '%d' ) ) ),
                    $params
                ),
                ARRAY_A
            )
            : $wpdb->get_results(
                $wpdb->prepare(
                    sprintf( "SELECT c.id AS course_id,r.payload FROM %%i c INNER JOIN %%i r ON r.id = c.published_revision_id WHERE c.id IN (%s) AND c.status = 'published' AND r.revision_state = 'published'", implode( ',', array_fill( 0, count( $ids ), '%d' ) ) ),
                    $params
                ),
                ARRAY_A
            );

        foreach ( (array) $rows as $row ) {
            $course_id = (int) ( $row['course_id'] ?? 0 );
            if ( ! array_key_exists( $course_id, $snapshots ) ) continue;
            $snapshots[$course_id] = $this->decode_payload( $row['payload'] ?? null );
        }

        return $snapshots;
    }

    /**
     * Dated leaf rows of a published syllabus: one row per time slot.
     *
     * A repeated session publishes a parent row and one child row per
     * occurrence; the parent is a container and never a slot of its own.
     * Containers, children of a missing parent and rows without a valid start
     * are left out. Every reader that turns published sessions into times
     * (reminders, member Calendars, digests, the catalogue calendar) uses this.
     *
     * @param mixed $snapshot Decoded snapshot payload.
     * @return array<int,array> Leaf rows in payload order.
     */
    public static function leaf_rows( $snapshot ) {
        $rows = is_array( $snapshot ) && is_array( $snapshot['syllabus'] ?? null ) ? $snapshot['syllabus'] : [];
        $ids = [];
        $parent_ids = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) continue;
            $id = (int) ( $row['id'] ?? 0 );
            $parent_id = (int) ( $row['parent_id'] ?? 0 );
            if ( $id > 0 ) $ids[$id] = true;
            if ( $parent_id > 0 ) $parent_ids[$parent_id] = true;
        }

        $leaves = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) continue;
            $id = (int) ( $row['id'] ?? 0 );
            $parent_id = (int) ( $row['parent_id'] ?? 0 );
            if ( $id < 1 || isset( $parent_ids[$id] ) ) continue;
            if ( $parent_id > 0 && ! isset( $ids[$parent_id] ) ) continue;
            if ( null === self::start_timestamp( $row['start_date'] ?? null ) ) continue;
            $leaves[] = $row;
        }

        return $leaves;
    }

    /** Convert a stored UTC or offset date-time string to a Unix instant, or null. */
    public static function start_timestamp( $value ) {
        if ( ! is_string( $value ) || '' === trim( $value ) ) return null;
        $value = trim( $value );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?$/D', $value ) ) return null;

        try {
            $date = new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
        } catch ( Throwable $error ) {
            return null;
        }
        $errors = DateTimeImmutable::getLastErrors();
        if ( is_array( $errors ) && ( ! empty( $errors['warning_count'] ) || ! empty( $errors['error_count'] ) ) ) return null;
        return $date->getTimestamp();
    }

    private function decode_payload( $payload ) {
        if ( ! $payload ) return null;
        $decoded = json_decode( $payload, true );
        if ( ! is_array( $decoded ) ) return null;
        return str_contains( (string) $payload, 'gravatar.com' ) ? iarf_without_gravatar_addresses( $decoded ) : $decoded;
    }
}
