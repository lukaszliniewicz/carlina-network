<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Fresh batched reads for canonical LMS media tracks and sources. */
final class IARF_LMS_Media_Track_Reader {
    public function get_media_tracks( $course_id, $include_working = false ) {
        global $wpdb;
        if ( $include_working ) {
            $tracks = $wpdb->get_results( $wpdb->prepare(
                "SELECT t.* FROM {$wpdb->prefix}iarf_lms_media_tracks t
             WHERE t.course_id = %d" . " \n               AND (
                    (t.entity_type = 'course' AND t.entity_id = t.course_id)
                    OR (t.entity_type = 'syllabus' AND EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_syllabus sy WHERE sy.id = t.entity_id AND sy.course_id = t.course_id))
                    OR (t.entity_type = 'attachment' AND EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_attachments at WHERE at.id = t.entity_id AND at.course_id = t.course_id))
               )
             ORDER BY t.entity_type, t.entity_id, t.is_default DESC, t.sort_order, t.id",
                $course_id
            ), ARRAY_A );
        } else {
            $tracks = $wpdb->get_results( $wpdb->prepare(
                "SELECT t.* FROM {$wpdb->prefix}iarf_lms_media_tracks t
             WHERE t.course_id = %d  AND t.readiness_status = 'ready'
               AND (
                    (t.entity_type = 'course' AND t.entity_id = t.course_id)
                    OR (t.entity_type = 'syllabus' AND EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_syllabus sy WHERE sy.id = t.entity_id AND sy.course_id = t.course_id))
                    OR (t.entity_type = 'attachment' AND EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_attachments at WHERE at.id = t.entity_id AND at.course_id = t.course_id))
               )
             ORDER BY t.entity_type, t.entity_id, t.is_default DESC, t.sort_order, t.id",
                $course_id
            ), ARRAY_A );
        }
        if ( ! $tracks ) return [];
        $ids = array_map( 'intval', wp_list_pluck( $tracks, 'id' ) );
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        if ( $include_working ) {
            $sources = $wpdb->get_results( $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is one %d per integer ID; prepare() binds every ID.
                "SELECT * FROM {$wpdb->prefix}iarf_lms_media_sources WHERE track_id IN ({$placeholders})  ORDER BY is_default DESC, id ASC",
                $ids
            ), ARRAY_A );
        } else {
            $sources = $wpdb->get_results( $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is one %d per integer ID; prepare() binds every ID.
                "SELECT * FROM {$wpdb->prefix}iarf_lms_media_sources WHERE track_id IN ({$placeholders})  AND readiness_status = 'ready' ORDER BY is_default DESC, id ASC",
                $ids
            ), ARRAY_A );
        }
        $map = [];
        foreach ( (array) $sources as $source ) {
            $source['id'] = (int) $source['id'];
            $source['track_id'] = (int) $source['track_id'];
            $source['library_version_id'] = (int) $source['library_version_id'];
            $source['provider_managed'] = (bool) $source['provider_managed'];
            $source['is_default'] = (bool) $source['is_default'];
            $map[$source['track_id']][] = $source;
        }
        foreach ( $tracks as &$track ) {
            foreach ( [ 'id', 'course_id', 'entity_id', 'sort_order' ] as $key ) $track[$key] = (int) $track[$key];
            $track['is_default'] = (bool) $track['is_default'];
            $track['announce_on_publish'] = ! array_key_exists( 'announce_on_publish', $track ) || (bool) $track['announce_on_publish'];
            $track['sources'] = $map[$track['id']] ?? [];
        }
        return $tracks;
    }
}
