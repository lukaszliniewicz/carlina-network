<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Prepared persistence operations for certificate templates and awards. */
final class IARF_LMS_Certificate_Repository {
    public function list_templates( $actor_user_id, $include_drafts = false ) {
        global $wpdb;
        $where = $include_drafts && current_user_can( 'manage_options' )
            ? "status<>'retired'"
            : $wpdb->prepare( "status='published' OR (status='draft' AND created_by=%d)", absint( $actor_user_id ) );
        $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}iarf_lms_certificate_templates WHERE {$where} ORDER BY title ASC,revision_number DESC,id DESC", ARRAY_A );
        return array_map( [ $this, 'normalize_template' ], (array) $rows );
    }

    public function template( $template_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_certificate_templates WHERE id=%d", absint( $template_id ) ), ARRAY_A );
        return $row ? $this->normalize_template( $row ) : null;
    }

    public function insert_template( array $template, $actor_user_id, $revision_number = 1 ) {
        global $wpdb;
        $saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_certificate_templates', [
            'title' => $template['title'],
            'status' => 'draft',
            'revision_number' => absint( $revision_number ),
            'template_html' => $template['template_html'],
            'template_styles' => $template['template_styles'],
            'locale' => $template['locale'],
            'issuer_snapshot' => wp_json_encode( $template['issuer_snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            'created_by' => absint( $actor_user_id ),
            'created_at' => gmdate( 'Y-m-d H:i:s' ),
        ] );
        return false === $saved ? null : $this->template( (int) $wpdb->insert_id );
    }

    public function list_awards( $course_id, array $filters = [] ) {
        global $wpdb;
        $where = [ 'a.course_id=%d' ];
        $values = [ absint( $course_id ) ];
        $status = sanitize_key( (string) ( $filters['status'] ?? '' ) );
        // Expired is an issued award whose validity has run out: the same rule as IARF_LMS_Certificate_Service::award_expired().
        $now = current_time( 'mysql', true );
        if ( 'expired' === $status ) {
            $where[] = "(a.status='issued' AND a.expires_at IS NOT NULL AND a.expires_at < %s)";
            $values[] = $now;
        } elseif ( 'issued' === $status ) {
            $where[] = "(a.status='issued' AND (a.expires_at IS NULL OR a.expires_at >= %s))";
            $values[] = $now;
        } elseif ( 'revoked' === $status ) {
            $where[] = 'a.status=%s';
            $values[] = $status;
        }
        $user_id = absint( $filters['user_id'] ?? 0 );
        if ( $user_id ) { $where[] = 'a.user_id=%d'; $values[] = $user_id; }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT a.*,u.display_name FROM {$wpdb->prefix}iarf_lms_certificate_awards a
             LEFT JOIN {$wpdb->users} u ON u.ID=a.user_id
             WHERE " . implode( ' AND ', $where ) . ' ORDER BY a.issued_at DESC,a.id DESC LIMIT 500',
            ...$values
        ), ARRAY_A );
        return array_map( [ $this, 'normalize_award' ], (array) $rows );
    }

    public function learner_awards( $course_id, $user_id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_certificate_awards WHERE course_id=%d AND user_id=%d ORDER BY issued_at DESC,id DESC",
            absint( $course_id ), absint( $user_id )
        ), ARRAY_A );
        return array_map( [ $this, 'normalize_award' ], (array) $rows );
    }

    public function award( $course_id, $award_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_certificate_awards WHERE id=%d AND course_id=%d", absint( $award_id ), absint( $course_id ) ), ARRAY_A );
        return $row ? $this->normalize_award( $row ) : null;
    }

    public function award_by_public_code( $public_code ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_certificate_awards WHERE public_code=%s", (string) $public_code ), ARRAY_A );
        return $row ? $this->normalize_award( $row ) : null;
    }

    public function award_by_idempotency( $key ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_certificate_awards WHERE idempotency_key=%s", (string) $key ), ARRAY_A );
        return $row ? $this->normalize_award( $row ) : null;
    }

    /** The newest award for this enrolment, course, revision and credential mode, whatever its status. */
    public function latest_award( $course_id, $enrollment_id, $revision_id, $mode ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_certificate_awards
             WHERE course_id=%d AND enrollment_id=%d AND course_revision_id=%d AND credential_mode=%s
             ORDER BY id DESC LIMIT 1",
            absint( $course_id ), absint( $enrollment_id ), absint( $revision_id ), (string) $mode
        ), ARRAY_A );
        return $row ? $this->normalize_award( $row ) : null;
    }

    public function insert_award( array $record ) {
        global $wpdb;
        $record += array( 'issued_at' => gmdate( 'Y-m-d H:i:s' ) );
        $saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_certificate_awards', $record );
        return false === $saved ? 0 : (int) $wpdb->insert_id;
    }

    private function normalize_template( array $row ) {
        foreach ( [ 'id', 'revision_number', 'created_by' ] as $key ) $row[ $key ] = (int) $row[ $key ];
        $issuer = json_decode( (string) $row['issuer_snapshot'], true );
        $row['issuer_snapshot'] = is_array( $issuer ) ? $issuer : [];
        $row['checksum'] = hash( 'sha256', wp_json_encode( [
            'title' => $row['title'],
            'revision_number' => $row['revision_number'],
            'template_html' => $row['template_html'],
            'template_styles' => $row['template_styles'],
            'locale' => $row['locale'],
            'issuer_snapshot' => $row['issuer_snapshot'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
        return $row;
    }

    private function normalize_award( array $row ) {
        foreach ( [ 'id', 'course_id', 'enrollment_id', 'user_id', 'course_revision_id', 'completion_rule_set_id', 'certificate_template_id', 'revoked_by', 'artifact_media_object_id' ] as $key ) if ( array_key_exists( $key, $row ) ) $row[ $key ] = (int) $row[ $key ];
        $evidence = json_decode( (string) $row['evidence_snapshot'], true );
        $row['evidence_snapshot'] = is_array( $evidence ) ? $evidence : [];
        unset( $row['idempotency_key'] );
        return $row;
    }
}
