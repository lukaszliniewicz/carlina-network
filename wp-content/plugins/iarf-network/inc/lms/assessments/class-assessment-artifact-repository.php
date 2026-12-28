<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Prepared persistence operations for protected assignment artifacts. */
final class IARF_LMS_Assessment_Artifact_Repository {
    public function get( $artifact_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_artifacts WHERE id=%d",
            absint( $artifact_id )
        ), ARRAY_A );
        return $row ? $this->normalize( $row ) : null;
    }

    /** An active file with this content on this question. The same file may sit on another question. */
    public function find_by_hash_for_item( $attempt_id, $item_uuid, $sha256 ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_artifacts
             WHERE attempt_id=%d AND item_uuid=%s AND sha256=%s AND removed_at IS NULL ORDER BY id DESC LIMIT 1",
            absint( $attempt_id ), (string) $item_uuid, (string) $sha256
        ), ARRAY_A );
        return $row ? $this->normalize( $row ) : null;
    }

    public function list_for_attempt( $attempt_id, $include_removed = false ) {
        global $wpdb;
        $removed = $include_removed ? '' : ' AND removed_at IS NULL';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_artifacts
             WHERE attempt_id=%d{$removed} ORDER BY id ASC",
            absint( $attempt_id )
        ), ARRAY_A );
        return array_map( [ $this, 'normalize' ], (array) $rows );
    }

    public function list_for_item( $attempt_id, $item_uuid ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_artifacts
             WHERE attempt_id=%d AND item_uuid=%s AND removed_at IS NULL ORDER BY id ASC",
            absint( $attempt_id ), (string) $item_uuid
        ), ARRAY_A );
        return array_map( [ $this, 'normalize' ], (array) $rows );
    }

    public function active_ids_for_item( $attempt_id, $item_uuid ) {
        return array_values( array_map( 'intval', wp_list_pluck( $this->list_for_item( $attempt_id, $item_uuid ), 'id' ) ) );
    }

    public function create( array $record ) {
        global $wpdb;
        $record += array( 'uploaded_at' => gmdate( 'Y-m-d H:i:s' ) );
        $saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_assessment_artifacts', $record );
        return false === $saved ? 0 : (int) $wpdb->insert_id;
    }

    public function mark_removed( $artifact_id ) {
        global $wpdb;
        return 1 === $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_assessment_artifacts
             SET removed_at=%s WHERE id=%d AND removed_at IS NULL",
            current_time( 'mysql', true ), absint( $artifact_id )
        ) );
    }

    private function normalize( array $row ) {
        foreach ( [ 'id', 'attempt_id', 'response_id', 'media_object_id', 'byte_size' ] as $key ) $row[ $key ] = (int) $row[ $key ];
        return $row;
    }
}
