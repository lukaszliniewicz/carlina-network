<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Prepared persistence operations for immutable completion rule revisions. */
final class IARF_LMS_Completion_Rule_Repository {
    public function latest( $course_id, $state = '', $for_update = false ) {
        global $wpdb;
        $where = '';
        $values = [ absint( $course_id ) ];
        if ( $state ) {
            $where = ' AND state=%s';
            $values[] = sanitize_key( $state );
        }
        $lock = $for_update ? ' FOR UPDATE' : '';
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_completion_rule_sets
             WHERE course_id=%d{$where} ORDER BY revision_number DESC,id DESC LIMIT 1{$lock}",
            ...$values
        ), ARRAY_A );
        return $row ? $this->normalize( $row ) : null;
    }

    public function get( $course_id, $rule_set_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_completion_rule_sets WHERE id=%d AND course_id=%d",
            absint( $rule_set_id ), absint( $course_id )
        ), ARRAY_A );
        return $row ? $this->normalize( $row ) : null;
    }

    public function create_draft( $course_id, $revision_number, array $rules, $actor_user_id ) {
        global $wpdb;
        $payload = wp_json_encode( $rules, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $payload ) ) return new WP_Error( 'completion_rules_encode_failed', 'Could not encode completion rules.', [ 'status' => 500 ] );
        $saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_completion_rule_sets', [
            'course_id' => absint( $course_id ),
            'revision_number' => absint( $revision_number ),
            'state' => 'draft',
            'rules' => $payload,
            'checksum' => hash( 'sha256', $payload ),
            'created_by' => absint( $actor_user_id ),
            'created_at' => gmdate( 'Y-m-d H:i:s' ),
        ] );
        if ( false === $saved ) return new WP_Error( 'completion_rules_save_failed', 'Could not save completion rules.', [ 'status' => 500 ] );
        return $this->get( $course_id, (int) $wpdb->insert_id );
    }

    public function retire_drafts_except( $course_id, $rule_set_id ) {
        global $wpdb;
        return false !== $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_completion_rule_sets SET state='retired'
             WHERE course_id=%d AND state='draft' AND id<>%d",
            absint( $course_id ), absint( $rule_set_id )
        ) );
    }

    private function normalize( array $row ) {
        foreach ( [ 'id', 'course_id', 'revision_number', 'created_by' ] as $key ) $row[ $key ] = (int) $row[ $key ];
        $row['checksum_valid'] = hash_equals( (string) $row['checksum'], hash( 'sha256', (string) $row['rules'] ) );
        $decoded = json_decode( (string) $row['rules'], true );
        $row['rules'] = is_array( $decoded ) ? $decoded : [];
        return $row;
    }
}
