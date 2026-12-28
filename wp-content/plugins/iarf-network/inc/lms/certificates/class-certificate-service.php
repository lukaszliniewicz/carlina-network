<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Certificate template lifecycle, issuance, learner access, and revocation. */
final class IARF_LMS_Certificate_Service {
    private $repository;
    private $learning;

    public function __construct( $repository = null, $learning = null ) {
        $this->repository = $repository ?: new IARF_LMS_Certificate_Repository();
        $this->learning = $learning ?: new IARF_LMS_Learning_Repository();
    }

    public static function register_hooks() {
        add_action( 'iarf_lms_completion_achieved', [ __CLASS__, 'issue_completed_learner' ], 10, 4 );
    }

    /** Whether an award's validity has run out. Lists, filters, the public page and the verifier all decide expiry here. */
    public static function award_expired( array $award, $now = null ) {
        if ( 'issued' !== ( $award['status'] ?? '' ) || empty( $award['expires_at'] ) ) return false;
        return strtotime( $award['expires_at'] . ' UTC' ) < ( null === $now ? time() : (int) $now );
    }

    /** The status a participant, a manager or the public page sees: expired, or the stored status. */
    public static function effective_status( array $award, $now = null ) {
        return self::award_expired( $award, $now ) ? 'expired' : (string) ( $award['status'] ?? '' );
    }

    public static function issue_completed_learner( $course_id, $user_id, $enrollment_id, $evaluation ) {
        ( new self() )->issue( absint( $course_id ), absint( $user_id ), [ 'enrollment_id' => absint( $enrollment_id ), 'evaluation' => (array) $evaluation ], 0 );
    }

    public function list_templates( $course_id, $actor_user_id ) {
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        return [ 'templates' => $this->repository->list_templates( $actor_user_id, true ), 'starter' => IARF_LMS_Certificate_Renderer::default_template() ];
    }

    public function create_template( $course_id, array $params, $actor_user_id ) {
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $template = $this->normalize_template( $params, $actor_user_id );
        if ( is_wp_error( $template ) ) return $template;
        $saved = $this->repository->insert_template( $template, $actor_user_id, 1 );
        if ( ! $saved ) return new WP_Error( 'certificate_template_save_failed', 'Could not create the certificate template.', [ 'status' => 500 ] );
        IARF_LMS_Learning_Audit_Service::record( 'certificate_template_created', $course_id, 'certificate_template', (int) $saved['id'], [], '', [], $saved, $actor_user_id );
        return $saved;
    }

    public function revise_template( $course_id, $template_id, array $params, $actor_user_id ) {
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $existing = $this->repository->template( $template_id );
        if ( ! $existing ) return new WP_Error( 'certificate_template_not_found', 'Certificate template not found.', [ 'status' => 404 ] );
        if ( ! current_user_can( 'manage_options' ) && (int) $existing['created_by'] !== (int) $actor_user_id ) return new WP_Error( 'certificate_template_forbidden', 'Only the template author or an administrator may revise it.', [ 'status' => 403 ] );
        $template = $this->normalize_template( array_merge( $existing, $params ), $actor_user_id );
        if ( is_wp_error( $template ) ) return $template;
        $saved = $this->repository->insert_template( $template, $actor_user_id, (int) $existing['revision_number'] + 1 );
        if ( ! $saved ) return new WP_Error( 'certificate_template_save_failed', 'Could not create the template revision.', [ 'status' => 500 ] );
        IARF_LMS_Learning_Audit_Service::record( 'certificate_template_revised', $course_id, 'certificate_template', (int) $saved['id'], [ 'previous_template_id' => (int) $existing['id'] ], (string) ( $params['reason'] ?? '' ), $existing, $saved, $actor_user_id );
        return $saved;
    }

    public function publish_template( $course_id, $template_id, $actor_user_id ) {
        global $wpdb;
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $template = $this->repository->template( $template_id );
        if ( ! $template ) return new WP_Error( 'certificate_template_not_found', 'Certificate template not found.', [ 'status' => 404 ] );
        if ( ! current_user_can( 'manage_options' ) && (int) $template['created_by'] !== (int) $actor_user_id ) return new WP_Error( 'certificate_template_forbidden', 'Only the template author or an administrator may publish it.', [ 'status' => 403 ] );
        if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_certificate_templates', [ 'status' => 'published', 'published_at' => current_time( 'mysql', true ) ], [ 'id' => absint( $template_id ), 'status' => 'draft' ] ) ) return new WP_Error( 'certificate_template_publish_failed', 'Could not publish the certificate template.', [ 'status' => 500 ] );
        $published = $this->repository->template( $template_id );
        IARF_LMS_Learning_Audit_Service::record( 'certificate_template_published', $course_id, 'certificate_template', $template_id, [], '', $template, $published, $actor_user_id );
        return $published;
    }

    public function publication_snapshot( $course_id, array $profile ) {
        if ( 'none' === ( $profile['credential_mode'] ?? 'none' ) ) return null;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'certificates', $course_id ) ) return new WP_Error( 'certificates_disabled', 'Enable certificates before publishing a credential-bearing item.', [ 'status' => 409 ] );
        $template = $this->repository->template( absint( $profile['certificate_template_id'] ?? 0 ) );
        if ( ! $template || 'published' !== $template['status'] ) return new WP_Error( 'published_certificate_template_required', 'Choose a certificate template before publication: in Certificates, publish one and select "Use for this course".', [ 'status' => 409 ] );
        return [
            'id' => (int) $template['id'],
            'revision_number' => (int) $template['revision_number'],
            'checksum' => (string) $template['checksum'],
            'title' => (string) $template['title'],
            'template_html' => (string) $template['template_html'],
            'template_styles' => (string) $template['template_styles'],
            'locale' => (string) $template['locale'],
            'issuer_snapshot' => (array) $template['issuer_snapshot'],
        ];
    }

    public function list_management( $course_id, array $params, $actor_user_id ) {
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $awards = array_map( static function( $award ) {
            $award['expired'] = IARF_LMS_Certificate_Service::award_expired( $award );
            $award['status'] = IARF_LMS_Certificate_Service::effective_status( $award );
            return $award;
        }, $this->repository->list_awards( $course_id, $params ) );
        if ( ! IARF_LMS_Access_Policy::can_view_participant_identity( $course, $actor_user_id ) ) {
            foreach ( $awards as &$award ) {
                $award['recipient_name_snapshot'] = 'Participant ' . substr( hash_hmac( 'sha256', (string) $award['user_id'], wp_salt( 'auth' ) ), 0, 8 );
                unset( $award['display_name'], $award['user_id'], $award['public_code'] );
            }
            unset( $award );
        }
        return [ 'awards' => $awards ];
    }

    public function issue( $course_id, $user_id, array $params, $actor_user_id ) {
        global $wpdb;
        if ( $actor_user_id ) {
            $course = $this->authorized_course( $course_id, $actor_user_id );
            if ( is_wp_error( $course ) ) return $course;
        }
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'certificates', $course_id ) ) return new WP_Error( 'certificates_disabled', 'Certificates are not enabled for this item.', [ 'status' => 503 ] );
        $enrollment = $this->learning->enrollment( $course_id, $user_id );
        if ( ! $enrollment ) return new WP_Error( 'enrollment_not_found', 'Participant enrolment not found.', [ 'status' => 404 ] );
        $rollup = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_participant_rollups WHERE enrollment_id=%d", (int) $enrollment['id'] ), ARRAY_A );
        $override = ! empty( $params['override'] );
        $reason = sanitize_text_field( (string) ( $params['reason'] ?? '' ) );
        if ( 'completed' !== ( $rollup['completion_status'] ?? '' ) && ! $override ) return new WP_Error( 'certificate_not_eligible', 'The participant has not completed the published requirements.', [ 'status' => 409 ] );
        if ( $override && strlen( $reason ) < 5 ) return new WP_Error( 'certificate_override_reason_required', 'Give a reason for overriding certificate eligibility.', [ 'status' => 400 ] );
        $course_row = $wpdb->get_row( $wpdb->prepare( "SELECT id,title,status,published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", absint( $course_id ) ), ARRAY_A );
        if ( ! $course_row || 'published' !== $course_row['status'] || empty( $course_row['published_revision_id'] ) ) return new WP_Error( 'course_not_published', 'Certificates can only be issued from a published item revision.', [ 'status' => 409 ] );
        $snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( $course_id );
        $learning = is_array( $snapshot ) ? (array) ( $snapshot['learning_operations'] ?? [] ) : [];
        $profile = (array) ( $learning['profile'] ?? [] );
        $mode = (string) ( $profile['credential_mode'] ?? 'none' );
        if ( 'none' === $mode ) return new WP_Error( 'credential_not_configured', 'The published item does not award a credential.', [ 'status' => 409 ] );
        $template = (array) ( $learning['certificate_template'] ?? [] );
        $rule_set = (array) ( $learning['completion_rule_set'] ?? [] );
        if ( ! $template || ! $rule_set ) return new WP_Error( 'certificate_publication_snapshot_invalid', 'The published credential snapshot is incomplete.', [ 'status' => 409 ] );
        $base = hash( 'sha256', implode( '|', [ $course_id, $course_row['published_revision_id'], $enrollment['id'], $mode ] ) );
        // A live award is returned as it stands. A revoked or expired one does not block a new one, but only a staff
        // issue replaces it; an automatic issue on completion keeps returning what is held.
        $replaces = $this->repository->latest_award( $course_id, (int) $enrollment['id'], (int) $course_row['published_revision_id'], $mode );
        if ( $replaces && ( ! $actor_user_id || ( 'issued' === $replaces['status'] && ! self::award_expired( $replaces ) ) ) ) return $this->held( $replaces );
        $idempotency = $replaces ? hash( 'sha256', implode( '|', [ $base, 'replaces', (int) $replaces['id'] ] ) ) : $base;
        $existing = $this->repository->award_by_idempotency( $idempotency );
        if ( $existing ) return $this->held( $existing );
        $user = get_userdata( $user_id );
        if ( ! $user ) return new WP_Error( 'participant_not_found', 'Participant account not found.', [ 'status' => 404 ] );
        $issued_at = current_time( 'mysql', true );
        $validity_days = max( 0, (int) ( $template['issuer_snapshot']['validity_days'] ?? 0 ) );
        $expires_at = $validity_days ? gmdate( 'Y-m-d H:i:s', strtotime( $issued_at . ' UTC +' . $validity_days . ' days' ) ) : null;
        $evidence = [
            'schema' => 1,
            'credential_mode' => $mode,
            'criteria_summary' => $this->criteria_summary( (array) ( $rule_set['rules'] ?? [] ) ),
            'completion_evaluation' => (array) ( $params['evaluation'] ?? [] ),
            'override' => $override,
            'override_reason' => $override ? $reason : '',
            'issuer' => (array) $template['issuer_snapshot'],
            'template' => $template,
            'replaces_award_uuid' => $replaces ? (string) $replaces['award_uuid'] : null,
        ];
        $award_uuid = wp_generate_uuid4();
        $public_code = bin2hex( random_bytes( 16 ) );
        $wpdb->query( 'START TRANSACTION' );
        try {
            $existing = $this->repository->award_by_idempotency( $idempotency );
            if ( $existing ) {
                $wpdb->query( 'ROLLBACK' );
                return $this->held( $existing );
            }
            $award_id = $this->repository->insert_award( [
                'award_uuid' => $award_uuid,
                'public_code' => $public_code,
                'course_id' => absint( $course_id ),
                'enrollment_id' => (int) $enrollment['id'],
                'user_id' => absint( $user_id ),
                'course_revision_id' => (int) $course_row['published_revision_id'],
                'completion_rule_set_id' => (int) $rule_set['id'],
                'certificate_template_id' => (int) $template['id'],
                'credential_mode' => $mode,
                'recipient_name_snapshot' => (string) $user->display_name,
                // Awards must remain faithful to the immutable revision that
                // established eligibility, even if the working draft title
                // has already changed by the time an asynchronous issue runs.
                'course_title_snapshot' => (string) ( $snapshot['course']['title'] ?? $course_row['title'] ),
                'evidence_snapshot' => wp_json_encode( $evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
                'status' => 'issued',
                'issued_at' => $issued_at,
                'expires_at' => $expires_at,
                'idempotency_key' => $idempotency,
            ] );
            if ( ! $award_id ) throw new RuntimeException( 'Could not issue the certificate award.' );
            if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_participant_rollups', [ 'certificate_status' => 'issued', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'enrollment_id' => (int) $enrollment['id'] ] ) ) throw new RuntimeException( 'Could not update certificate status.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit certificate issuance.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'certificate_issue_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        $award = $this->repository->award( $course_id, $award_id );
        IARF_LMS_Learning_Audit_Service::record( 'certificate_issued', $course_id, 'certificate_award', $award_id, [ 'credential_mode' => $mode, 'override' => $override ], $reason, [], $award, $actor_user_id );
        $this->learning->recompute_daily_rollup( $course_id, gmdate( 'Y-m-d' ) );
        $award['existing'] = false;
        return $award;
    }

    /** An award that was already held, returned as it stands and marked so that the caller can say so. */
    private function held( array $award ) {
        $award['existing'] = true;
        return $award;
    }

    public function revoke( $course_id, $award_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $reason = sanitize_text_field( (string) ( $params['reason'] ?? '' ) );
        if ( strlen( $reason ) < 5 ) return new WP_Error( 'revocation_reason_required', 'Give a reason for revoking the certificate.', [ 'status' => 400 ] );
        $award = $this->repository->award( $course_id, $award_id );
        if ( ! $award ) return new WP_Error( 'certificate_not_found', 'Certificate award not found.', [ 'status' => 404 ] );
        if ( 'revoked' === $award['status'] ) return $award;
        if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_certificate_awards', [ 'status' => 'revoked', 'revoked_at' => current_time( 'mysql', true ), 'revoked_by' => absint( $actor_user_id ), 'revocation_reason' => $reason ], [ 'id' => absint( $award_id ), 'course_id' => absint( $course_id ), 'status' => 'issued' ] ) ) return new WP_Error( 'certificate_revoke_failed', 'Could not revoke the certificate.', [ 'status' => 500 ] );
        $remaining = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_certificate_awards WHERE enrollment_id=%d AND status='issued'", (int) $award['enrollment_id'] ) );
        $wpdb->update( $wpdb->prefix . 'iarf_lms_participant_rollups', [ 'certificate_status' => $remaining ? 'issued' : 'revoked', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'enrollment_id' => (int) $award['enrollment_id'] ] );
        $revoked = $this->repository->award( $course_id, $award_id );
        IARF_LMS_Learning_Audit_Service::record( 'certificate_revoked', $course_id, 'certificate_award', $award_id, [], $reason, $award, $revoked, $actor_user_id );
        return $revoked;
    }

    public function my_awards( $course_id, $user_id ) {
        $awards = $this->repository->learner_awards( $course_id, $user_id );
        return [ 'awards' => array_map( [ $this, 'learner_award_projection' ], $awards ) ];
    }

    public function render_award( $course_id, $award_id, $actor_user_id ) {
        $award = $this->repository->award( $course_id, $award_id );
        if ( ! $award ) return new WP_Error( 'certificate_not_found', 'Certificate award not found.', [ 'status' => 404 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( (int) $award['user_id'] !== (int) $actor_user_id && ( ! $course || ! IARF_LMS_Access_Policy::can_manage_certificates( $course, $actor_user_id ) ) ) return new WP_Error( 'certificate_forbidden', 'You cannot render this certificate.', [ 'status' => 403 ] );
        $template = (array) ( $award['evidence_snapshot']['template'] ?? [] );
        if ( ! $template ) return new WP_Error( 'certificate_template_snapshot_missing', 'The certificate template snapshot is unavailable.', [ 'status' => 500 ] );
        return [ 'html' => IARF_LMS_Certificate_Renderer::render( $template, $award ), 'filename' => sanitize_file_name( $award['course_title_snapshot'] . '-certificate.html' ) ];
    }

    public function verify( $public_code ) {
        if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $public_code ) ) return new WP_Error( 'certificate_not_found', 'Certificate not found.', [ 'status' => 404 ] );
        $award = $this->repository->award_by_public_code( $public_code );
        if ( ! $award ) return new WP_Error( 'certificate_not_found', 'Certificate not found.', [ 'status' => 404 ] );
        $issuer = (array) ( $award['evidence_snapshot']['issuer'] ?? [] );
        $display = (string) ( $issuer['recipient_display'] ?? 'full_name' );
        $name  = (string) $award['recipient_name_snapshot'];
        $expired = self::award_expired( $award );
        $valid = 'issued' === $award['status'] && ! $expired;
        // The name goes with the holder's erasure. The certificate stays as issued, and the answer says so.
        if ( '' === $name ) {
            $recipient = $valid ? 'Name removed; the certificate remains valid.' : 'Name removed.';
        } else {
            $recipient = 'initials' === $display ? $this->initials( $name ) : ( 'hidden' === $display ? 'Credential holder' : $name );
        }
        return [
            'valid' => $valid,
            'status' => self::effective_status( $award ),
            'expired' => $expired,
            'public_code' => (string) $award['public_code'],
            'recipient' => $recipient,
            'course' => (string) $award['course_title_snapshot'],
            'credential_mode' => (string) $award['credential_mode'],
            'issuer' => [ 'name' => (string) ( $issuer['name'] ?? iarf_network_short_name() ), 'website' => esc_url_raw( (string) ( $issuer['website'] ?? '' ) ) ],
            'issued_at' => mysql_to_rfc3339( (string) $award['issued_at'] ),
            'expires_at' => $award['expires_at'] ? mysql_to_rfc3339( (string) $award['expires_at'] ) : null,
            'criteria_summary' => (array) ( $award['evidence_snapshot']['criteria_summary'] ?? [] ),
            'revoked_at' => $award['revoked_at'] ? mysql_to_rfc3339( (string) $award['revoked_at'] ) : null,
        ];
    }

    private function normalize_template( array $params, $actor_user_id ) {
        $default = IARF_LMS_Certificate_Renderer::default_template();
        $title = sanitize_text_field( (string) ( $params['title'] ?? $default['title'] ) );
        $html = wp_kses_post( substr( (string) ( $params['template_html'] ?? $default['template_html'] ), 0, 100000 ) );
        if ( '' === $title || false === strpos( $html, '{{recipient_name}}' ) || false === strpos( $html, '{{course_title}}' ) ) return new WP_Error( 'invalid_certificate_template', 'A template needs a title plus recipient_name and course_title placeholders.', [ 'status' => 400 ] );
        $issuer = (array) ( $params['issuer_snapshot'] ?? $default['issuer_snapshot'] );
        $logo = $this->normalize_image_asset( (array) ( $issuer['logo'] ?? [] ), $actor_user_id, 'logo' );
        if ( is_wp_error( $logo ) ) return $logo;
        $signature = $this->normalize_image_asset( (array) ( $issuer['signature'] ?? [] ), $actor_user_id, 'signature' );
        if ( is_wp_error( $signature ) ) return $signature;
        return [
            'title' => $title,
            'template_html' => $html,
            'template_styles' => IARF_LMS_Certificate_Renderer::sanitize_styles( (string) ( $params['template_styles'] ?? $default['template_styles'] ) ),
            'locale' => sanitize_text_field( (string) ( $params['locale'] ?? 'en' ) ),
            'issuer_snapshot' => [
                'name' => sanitize_text_field( (string) ( $issuer['name'] ?? iarf_network_organisation_name() ) ),
                'website' => esc_url_raw( (string) ( $issuer['website'] ?? home_url( '/' ) ) ),
                'recipient_display' => in_array( $issuer['recipient_display'] ?? '', [ 'full_name', 'initials', 'hidden' ], true ) ? $issuer['recipient_display'] : 'full_name',
                'validity_days' => max( 0, min( 36500, (int) ( $issuer['validity_days'] ?? 0 ) ) ),
                'logo' => $logo,
                'signature' => $signature,
                'signatory_name' => sanitize_text_field( substr( (string) ( $issuer['signatory_name'] ?? '' ), 0, 190 ) ),
            ],
        ];
    }

    /**
     * Resolve certificate artwork through WordPress media so stored template
     * snapshots contain both a stable attachment identity and a renderable URL.
     */
    private function normalize_image_asset( array $asset, $actor_user_id, $kind ) {
        $attachment_id = absint( $asset['attachment_id'] ?? 0 );
        if ( ! $attachment_id ) return [ 'attachment_id' => 0, 'url' => '', 'alt' => '' ];

        $attachment = get_post( $attachment_id );
        $mime = (string) get_post_mime_type( $attachment_id );
        if ( ! $attachment || 'attachment' !== $attachment->post_type || 0 !== strpos( $mime, 'image/' ) ) {
            return new WP_Error( 'invalid_certificate_asset', 'Certificate artwork must be an image from the WordPress media library.', [ 'status' => 400, 'asset' => sanitize_key( $kind ) ] );
        }
        if ( (int) $attachment->post_author !== (int) $actor_user_id && ! user_can( $actor_user_id, 'edit_post', $attachment_id ) && ! user_can( $actor_user_id, 'manage_options' ) ) {
            return new WP_Error( 'certificate_asset_forbidden', 'You cannot use this media item in a certificate template.', [ 'status' => 403, 'asset' => sanitize_key( $kind ) ] );
        }

        $url = wp_get_attachment_url( $attachment_id );
        if ( ! $url ) return new WP_Error( 'certificate_asset_unavailable', 'The selected certificate artwork is unavailable.', [ 'status' => 409, 'asset' => sanitize_key( $kind ) ] );
        $default_alt = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
        return [
            'attachment_id' => $attachment_id,
            'url' => esc_url_raw( $url ),
            'alt' => sanitize_text_field( substr( (string) ( $asset['alt'] ?? $default_alt ), 0, 250 ) ),
        ];
    }

    private function authorized_course( $course_id, $actor_user_id ) {
        $course = IARF_LMS_Access_Policy::course( absint( $course_id ) );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_manage_certificates( $course, absint( $actor_user_id ) ) ) return new WP_Error( 'certificates_forbidden', 'You cannot manage certificates for this item.', [ 'status' => 403 ] );
        return $course;
    }

    private function criteria_summary( array $rules ) {
        $labels = [
            'syllabus_item_completed' => 'Required learning item completed',
            'media_coverage' => 'Required media viewed',
            'attendance_minutes' => 'Attendance requirement met',
            'assessment_placement_passed' => 'Required assessment passed',
            'assignment_placement_graded' => 'Required assignment grade achieved',
            'overall_points' => 'Overall score requirement met',
            'manager_approval' => 'Completion approved by course staff',
        ];
        $result = [];
        $walk = function( $node ) use ( &$walk, &$result, $labels ) {
            if ( isset( $node['operator'] ) ) { foreach ( (array) ( $node['rules'] ?? [] ) as $child ) $walk( $child ); return; }
            $type = (string) ( $node['type'] ?? '' );
            if ( isset( $labels[ $type ] ) ) $result[] = $labels[ $type ];
        };
        $walk( $rules );
        return array_values( array_unique( $result ) );
    }

    private function learner_award_projection( array $award ) {
        return [
            'id' => (int) $award['id'],
            'public_code' => (string) $award['public_code'],
            'course_title' => (string) $award['course_title_snapshot'],
            'credential_mode' => (string) $award['credential_mode'],
            'status' => self::effective_status( $award ),
            'expired' => self::award_expired( $award ),
            'issued_at' => mysql_to_rfc3339( (string) $award['issued_at'] ),
            'expires_at' => $award['expires_at'] ? mysql_to_rfc3339( (string) $award['expires_at'] ) : null,
        ];
    }

    private function initials( $name ) { $parts = preg_split( '/\s+/u', trim( (string) $name ) ); return implode( '', array_map( static function( $part ) { return function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $part, 0, 1 ) ) : strtoupper( substr( $part, 0, 1 ) ); }, array_filter( $parts ) ) ); }
}
