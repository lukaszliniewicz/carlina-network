<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Course/language-scoped translation invitation and grant repository.
 *
 * Raw bearer tokens exist only at create/claim time. The database stores a
 * SHA-256 digest, while authorization always joins the invitation lifecycle so
 * revocation takes effect without a cache delay.
 */
final class IARF_LMS_Translation_Invitation_Service {
    public const CAPABILITY_TARGET_TRANSLATION = 'target_translation';
    public const CAPABILITY_SOURCE_SUBTITLES = 'source_subtitles';
    public const DEFAULT_EXPIRY_HOURS = 168;
    public const MIN_EXPIRY_HOURS = 1;
    public const MAX_EXPIRY_HOURS = 168;
    private $schema_ready = null;

    public static function normalize_capabilities( $capabilities ) {
        $input = is_array( $capabilities ) ? $capabilities : [];
        $normalized = [ self::CAPABILITY_TARGET_TRANSLATION ];
        if ( ! empty( $input[ self::CAPABILITY_SOURCE_SUBTITLES ] ) || in_array( self::CAPABILITY_SOURCE_SUBTITLES, $input, true ) ) {
            $normalized[] = self::CAPABILITY_SOURCE_SUBTITLES;
        }
        return $normalized;
    }

    /**
     * @param array $options Optional keys: `recipient_user_id` (the one person
     *                       who may claim; required by the route for new
     *                       invitations) and `access_until` (UTC datetime
     *                       string; defaults to 30 days, capped at 365).
     *                       Both are stored only once the translation-access
     *                       columns exist; on the old schema they are ignored
     *                       and the invitation behaves as before.
     */
    public function create( $course_id, $language, $capabilities, $expires_in_hours, $actor_user_id, $idempotency_key = '', $options = [] ) {
        global $wpdb;
        if ( ! $this->has_schema() ) return new WP_Error( 'translation_invites_unavailable', 'Translator invitations are unavailable until the LMS migration completes.', [ 'status' => 503 ] );
        $course_id = absint( $course_id );
        $actor_user_id = absint( $actor_user_id );
        $language = IARF_LMS_Localization_Service::normalize_language( $language );
        if ( ! $course_id || ! $actor_user_id || ! IARF_LMS_Access_Policy::can_manage_course_id( $course_id, $actor_user_id ) ) {
            return new WP_Error( 'forbidden', 'Only a course manager may create translator invitations.', [ 'status' => 403 ] );
        }
        if ( ! $this->is_target_language( $course_id, $language ) ) {
            return new WP_Error( 'course_target_language_required', 'Choose an enabled target language for this course.', [ 'status' => 409 ] );
        }
        if ( ! empty( $capabilities[ self::CAPABILITY_SOURCE_SUBTITLES ] ) || in_array( self::CAPABILITY_SOURCE_SUBTITLES, (array) $capabilities, true ) ) {
            $availability = self::source_subtitles_availability();
            if ( is_wp_error( $availability ) ) return $availability;
        }
        $hours = $this->bounded_expiry_hours( $expires_in_hours );
        $capabilities = self::normalize_capabilities( $capabilities );
        $recipient_user_id = isset( $options['recipient_user_id'] ) ? absint( $options['recipient_user_id'] ) : 0;
        if ( $recipient_user_id && function_exists( 'get_userdata' ) && ! get_userdata( $recipient_user_id ) ) {
            return new WP_Error( 'translation_invite_recipient_unknown', 'Choose the person this invitation is for.', [ 'status' => 400 ] );
        }
        $access_until = $this->bounded_access_until( $options['access_until'] ?? null );
        if ( is_wp_error( $access_until ) ) return $access_until;
        $idempotency_key = trim( (string) $idempotency_key );
        if ( ! preg_match( '/^[A-Za-z0-9_.:-]{16,128}$/', $idempotency_key ) ) {
            return new WP_Error( 'invalid_idempotency_key', 'A valid Idempotency-Key header is required to create a translator invitation.', [ 'status' => 400 ] );
        }
        $idempotency_hash = hash( 'sha256', $idempotency_key );
        // Fingerprint what the caller sent, not the computed default end
        // date: a same-key retry a second later must replay, not conflict.
        $sent_access_until = null;
        if ( array_key_exists( 'access_until', $options ) && false !== $options['access_until'] && '' !== trim( (string) $options['access_until'] ) ) {
            $sent_access_until = trim( (string) $options['access_until'] );
        }
        $request_hash = $this->request_hash( $course_id, $language, $capabilities, $hours, $recipient_user_id, $sent_access_until );
        $token = $this->derived_token( $actor_user_id, $idempotency_hash, $request_hash );
        $hash = hash( 'sha256', $token );
        $expires_at = gmdate( 'Y-m-d H:i:s', time() + ( $hours * HOUR_IN_SECONDS ) );
        $existing = $this->invite_for_idempotency_key( $actor_user_id, $idempotency_hash );
        if ( $existing ) return $this->replay_or_conflict( $existing, $request_hash, $hash, $token );
        $row = [
            'course_id' => $course_id,
            'language_code' => $language,
            'token_hash' => $hash,
            'idempotency_key_hash' => $idempotency_hash,
            'request_hash' => $request_hash,
            'capabilities_json' => wp_json_encode( $capabilities ),
            'status' => 'pending',
            'expires_at' => $expires_at,
            'created_by_user_id' => $actor_user_id,
        ];
        if ( $this->access_columns_ready() ) {
            $row['recipient_user_id'] = $recipient_user_id > 0 ? $recipient_user_id : null;
            $row['access_until'] = $access_until;
        }
        $row += array( 'created_at' => gmdate( 'Y-m-d H:i:s' ) );
        $ok = $wpdb->insert( $wpdb->prefix . 'iarf_lms_translation_invites', $row );
        if ( false === $ok ) {
            // A concurrent request with the same idempotency key loses the
            // unique-index race and deterministically replays the same secret.
            $existing = $this->invite_for_idempotency_key( $actor_user_id, $idempotency_hash );
            if ( $existing ) return $this->replay_or_conflict( $existing, $request_hash, $hash, $token );
            return new WP_Error( 'translation_invite_create_failed', 'Could not create the translator invitation.', [ 'status' => 500 ] );
        }
        return [
            'invite' => $this->format_invite( [
                'id' => (int) $wpdb->insert_id,
                'course_id' => $course_id,
                'language_code' => $language,
                'capabilities_json' => wp_json_encode( $capabilities ),
                'status' => 'pending',
                'expires_at' => $expires_at,
                'created_by_user_id' => $actor_user_id,
                'created_at' => current_time( 'mysql', true ),
                'recipient_user_id' => $recipient_user_id > 0 ? $recipient_user_id : null,
                'access_until' => $access_until,
            ] ),
            // Returned exactly once to the manager that explicitly created it.
            // A same-key/same-payload retry derives this value again, but it is
            // never persisted or exposed through audit/status APIs.
            'token' => $token,
        ];
    }

    public function list_for_course( $course_id, $actor_user_id ) {
        global $wpdb;
        if ( ! $this->has_schema() ) return new WP_Error( 'translation_invites_unavailable', 'Translator invitations are unavailable until the LMS migration completes.', [ 'status' => 503 ] );
        $course_id = absint( $course_id );
        if ( ! $course_id || ! IARF_LMS_Access_Policy::can_manage_course_id( $course_id, absint( $actor_user_id ) ) ) {
            return new WP_Error( 'forbidden', 'Only a course manager may view translator invitations.', [ 'status' => 403 ] );
        }
        $this->expire_pending( $course_id );
        $access_columns = $this->access_columns_ready() ? ',recipient_user_id,access_until' : '';
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT id,course_id,language_code,capabilities_json,status,expires_at{$access_columns},created_by_user_id,created_at,claimed_by_user_id,claimed_at,revoked_by_user_id,revoked_at
             FROM {$wpdb->prefix}iarf_lms_translation_invites WHERE course_id = %d ORDER BY created_at DESC,id DESC",
            $course_id
        ), ARRAY_A );
        return array_map( [ $this, 'format_invite' ], $rows );
    }

    public function revoke( $course_id, $invite_id, $actor_user_id ) {
        global $wpdb;
        if ( ! $this->has_schema() ) return new WP_Error( 'translation_invites_unavailable', 'Translator invitations are unavailable until the LMS migration completes.', [ 'status' => 503 ] );
        $course_id = absint( $course_id );
        $invite_id = absint( $invite_id );
        $actor_user_id = absint( $actor_user_id );
        if ( ! $course_id || ! $invite_id ) {
            return new WP_Error( 'forbidden', 'Only a course manager may revoke translator invitations.', [ 'status' => 403 ] );
        }
        $wpdb->last_error = '';
        if ( false === $wpdb->query( 'START TRANSACTION' ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'translation_invite_revoke_transaction_failed', 'Could not begin the translator invitation revocation.', [ 'status' => 500 ] );
        }
        $rollback = static function() use ( $wpdb ) {
            $wpdb->query( 'ROLLBACK' );
        };

        // Serialize invitation revocation with subtitle draft saves by taking
        // the canonical course lock first. Authorization is deliberately
        // repeated after that lock so a concurrent manager change cannot race
        // the invite/grant row locks below.
        $wpdb->last_error = '';
        $course = $wpdb->get_row( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE",
            $course_id
        ), ARRAY_A );
        if ( false === $course || ! empty( $wpdb->last_error ) ) {
            $rollback();
            return new WP_Error( 'translation_invite_revoke_transaction_failed', 'Could not lock the course for translator invitation revocation.', [ 'status' => 500 ] );
        }
        if ( ! $course || ! IARF_LMS_Access_Policy::can_manage_course_id( $course_id, $actor_user_id ) ) {
            $rollback();
            return new WP_Error( $course ? 'forbidden' : 'course_not_found', $course ? 'Only a course manager may revoke translator invitations.' : 'Course not found.', [ 'status' => $course ? 403 : 404 ] );
        }

        $wpdb->last_error = '';
        $invite = $wpdb->get_row( $wpdb->prepare(
            "SELECT id,status FROM {$wpdb->prefix}iarf_lms_translation_invites WHERE id = %d AND course_id = %d FOR UPDATE",
            $invite_id,
            $course_id
        ), ARRAY_A );
        if ( false === $invite || ! empty( $wpdb->last_error ) ) {
            $rollback();
            return new WP_Error( 'translation_invite_revoke_transaction_failed', 'Could not lock the translator invitation.', [ 'status' => 500 ] );
        }
        if ( ! $invite ) {
            $rollback();
            return new WP_Error( 'translation_invite_not_found', 'Translator invitation not found.', [ 'status' => 404 ] );
        }
        if ( 'revoked' !== $invite['status'] ) {
            $wpdb->last_error = '';
            $ok = $wpdb->update( $wpdb->prefix . 'iarf_lms_translation_invites', [
                'status' => 'revoked',
                'revoked_by_user_id' => $actor_user_id,
                'revoked_at' => current_time( 'mysql', true ),
            ], [ 'id' => $invite_id, 'course_id' => $course_id ] );
            if ( false === $ok || ! empty( $wpdb->last_error ) ) {
                $rollback();
                return new WP_Error( 'translation_invite_revoke_failed', 'Could not revoke the translator invitation.', [ 'status' => 500 ] );
            }
        }
        // Defense in depth: authorization joins the invite state, but persisting
        // revocation on the grant makes it robust to future query changes too.
        $wpdb->last_error = '';
        $grant_update = $wpdb->update( $wpdb->prefix . 'iarf_lms_translation_grants', [
            'revoked_at' => current_time( 'mysql', true ),
            'revoked_by_user_id' => $actor_user_id,
        ], [ 'invite_id' => $invite_id ] );
        if ( false === $grant_update || ! empty( $wpdb->last_error ) ) {
            $rollback();
            return new WP_Error( 'translation_invite_revoke_failed', 'Could not revoke the translator grant.', [ 'status' => 500 ] );
        }
        $wpdb->last_error = '';
        if ( false === $wpdb->query( 'COMMIT' ) || ! empty( $wpdb->last_error ) ) {
            $rollback();
            return new WP_Error( 'translation_invite_revoke_transaction_failed', 'Could not commit the translator invitation revocation.', [ 'status' => 500 ] );
        }
        return [ 'success' => true, 'invite_id' => $invite_id, 'status' => 'revoked' ];
    }

    public function claim( $token, $actor_user_id ) {
        global $wpdb;
        if ( ! $this->has_schema() ) return new WP_Error( 'translation_invites_unavailable', 'Translator invitations are unavailable until the LMS migration completes.', [ 'status' => 503 ] );
        $actor_user_id = absint( $actor_user_id );
        $token = trim( (string) $token );
        if ( ! $actor_user_id ) return new WP_Error( 'login_required', 'Sign in before claiming a translator invitation.', [ 'status' => 401 ] );
        if ( ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ) ) return new WP_Error( 'invalid_translation_invite', 'That translator invitation is invalid.', [ 'status' => 400 ] );
        $hash = hash( 'sha256', $token );
        $invites = $wpdb->prefix . 'iarf_lms_translation_invites';
        $grants = $wpdb->prefix . 'iarf_lms_translation_grants';
        $wpdb->query( 'START TRANSACTION' );
        $invite = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$invites} WHERE token_hash = %s FOR UPDATE", $hash ), ARRAY_A );
        if ( ! $invite ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'translation_invite_not_found', 'That translator invitation is invalid or no longer available.', [ 'status' => 404 ] );
        }
        if ( ! $this->is_target_language( (int) $invite['course_id'], (string) $invite['language_code'] ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'translation_invite_scope_removed', 'This translator invitation’s target language is no longer configured for the course.', [ 'status' => 409 ] );
        }
        $now = current_time( 'mysql', true );
        if ( 'pending' === $invite['status'] && strtotime( $invite['expires_at'] . ' UTC' ) <= time() ) {
            $wpdb->update( $invites, [ 'status' => 'expired' ], [ 'id' => (int) $invite['id'] ] );
            $invite['status'] = 'expired';
        }
        $recipient_user_id = isset( $invite['recipient_user_id'] ) ? (int) $invite['recipient_user_id'] : 0;
        if ( $recipient_user_id > 0 && $recipient_user_id !== $actor_user_id ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'translation_invite_recipient_required', 'This invitation is for someone else.', [ 'status' => 403 ] );
        }
        if ( ! empty( $invite['access_until'] ) && strtotime( (string) $invite['access_until'] . ' UTC' ) <= time() ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'translation_invite_access_ended', 'The access period for this invitation has ended.', [ 'status' => 409 ] );
        }
        if ( 'claimed' === $invite['status'] ) {
            if ( (int) $invite['claimed_by_user_id'] !== $actor_user_id ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'translation_invite_claimed', 'This translator invitation was already claimed by another user.', [ 'status' => 409 ] );
            }
            if ( ! $this->grant_is_active( (int) $invite['id'], $actor_user_id ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'translation_invite_revoked', 'This translator invitation is no longer active.', [ 'status' => 409 ] );
            }
            $wpdb->query( 'COMMIT' );
            return $this->claim_response( $invite, true );
        }
        if ( 'pending' !== $invite['status'] ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'translation_invite_unavailable', 'This translator invitation has expired or was revoked.', [ 'status' => 409 ] );
        }
        $claimed = $wpdb->update( $invites, [
            'status' => 'claimed',
            'claimed_by_user_id' => $actor_user_id,
            'claimed_at' => $now,
        ], [ 'id' => (int) $invite['id'], 'status' => 'pending' ] );
        if ( 1 !== (int) $claimed ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'translation_invite_claim_race', 'The invitation changed while it was being claimed. Try again.', [ 'status' => 409 ] );
        }
        $grant_data = [
            'invite_id' => (int) $invite['id'],
            'course_id' => (int) $invite['course_id'],
            'language_code' => (string) $invite['language_code'],
            'user_id' => $actor_user_id,
            'capabilities_json' => (string) $invite['capabilities_json'],
            'granted_by_user_id' => (int) $invite['created_by_user_id'],
            'granted_at' => $now,
        ];
        $grant = $wpdb->insert( $grants, $grant_data );
        if ( false === $grant ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'translation_grant_create_failed', 'Could not activate translator access.', [ 'status' => 500 ] );
        }
        $invite['status'] = 'claimed';
        $invite['claimed_by_user_id'] = $actor_user_id;
        $invite['claimed_at'] = $now;
        $wpdb->query( 'COMMIT' );
        return $this->claim_response( $invite, false );
    }

    public function capabilities_for_user( $course_id, $language, $user_id ) {
        global $wpdb;
        if ( ! $this->has_schema() ) return [];
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        $language = IARF_LMS_Localization_Service::normalize_language( $language );
        if ( ! $course_id || ! $user_id || ! $language || 'und' === $language ) return [];
        $access_until_clause = $this->access_until_clause();
        $rows = (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT g.capabilities_json
             FROM {$wpdb->prefix}iarf_lms_translation_grants g
             INNER JOIN {$wpdb->prefix}iarf_lms_translation_invites i ON i.id = g.invite_id
             INNER JOIN {$wpdb->prefix}iarf_lms_course_languages cl ON cl.course_id = g.course_id AND cl.language_code = g.language_code
             WHERE g.course_id = %d AND g.language_code = %s AND g.user_id = %d
               AND g.revoked_at IS NULL AND i.status = 'claimed' AND i.claimed_by_user_id = %d
               AND i.revoked_at IS NULL{$access_until_clause}",
            $course_id,
            $language,
            $user_id,
            $user_id
        ) );
        $capabilities = [];
        foreach ( $rows as $encoded ) {
            foreach ( self::normalize_capabilities( json_decode( (string) $encoded, true ) ) as $capability ) $capabilities[$capability] = true;
        }
        return array_keys( $capabilities );
    }

    public function granted_languages_for_user( $course_id, $user_id ) {
        global $wpdb;
        if ( ! $this->has_schema() ) return [];
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        if ( ! $course_id || ! $user_id ) return [];
        $access_until_clause = $this->access_until_clause();
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT DISTINCT g.language_code,g.capabilities_json
             FROM {$wpdb->prefix}iarf_lms_translation_grants g
             INNER JOIN {$wpdb->prefix}iarf_lms_translation_invites i ON i.id = g.invite_id
             INNER JOIN {$wpdb->prefix}iarf_lms_course_languages cl ON cl.course_id = g.course_id AND cl.language_code = g.language_code
             WHERE g.course_id = %d AND g.user_id = %d AND g.revoked_at IS NULL
               AND i.status = 'claimed' AND i.claimed_by_user_id = %d
               AND i.revoked_at IS NULL{$access_until_clause}",
            $course_id,
            $user_id,
            $user_id
        ), ARRAY_A );
        $languages = [];
        foreach ( $rows as $row ) {
            $capabilities = self::normalize_capabilities( json_decode( (string) $row['capabilities_json'], true ) );
            if ( in_array( self::CAPABILITY_TARGET_TRANSLATION, $capabilities, true ) ) {
                $language = IARF_LMS_Localization_Service::normalize_language( $row['language_code'] ?? '' );
                if ( $language && 'und' !== $language ) $languages[] = $language;
            }
        }
        return array_values( array_unique( $languages ) );
    }

    /**
     * Resolve one active exact-scope grant for a capability. Callers only get
     * durable audit IDs after authenticating the current actor; no bearer
     * material or broader course authority crosses this boundary.
     */
    public function active_grant_for_capability( $course_id, $language, $user_id, $capability ) {
        global $wpdb;
        if ( ! $this->has_schema() ) return null;
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        $language = IARF_LMS_Localization_Service::normalize_language( $language );
        $capability = sanitize_key( $capability );
        if ( ! $course_id || ! $user_id || ! $language || ! $capability ) return null;
        $access_until_clause = $this->access_until_clause();
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT g.id,g.invite_id,g.course_id,g.language_code,g.capabilities_json
             FROM {$wpdb->prefix}iarf_lms_translation_grants g
             INNER JOIN {$wpdb->prefix}iarf_lms_translation_invites i ON i.id = g.invite_id
             INNER JOIN {$wpdb->prefix}iarf_lms_course_languages cl ON cl.course_id = g.course_id AND cl.language_code = g.language_code
             WHERE g.course_id = %d AND g.language_code = %s AND g.user_id = %d
               AND g.revoked_at IS NULL AND i.status = 'claimed' AND i.claimed_by_user_id = %d
               AND i.revoked_at IS NULL{$access_until_clause}
             ORDER BY g.id ASC",
            $course_id,
            $language,
            $user_id,
            $user_id
        ), ARRAY_A );
        foreach ( $rows as $row ) {
            if ( ! in_array( $capability, self::normalize_capabilities( json_decode( (string) $row['capabilities_json'], true ) ), true ) ) continue;
            return [
                'grant_id' => (int) $row['id'],
                'invite_id' => (int) $row['invite_id'],
                'course_id' => (int) $row['course_id'],
                'language_code' => (string) $row['language_code'],
            ];
        }
        return null;
    }

    /** Fail closed until the installed Library primitive and schema are ready. */
    public static function source_subtitles_availability() {
        if ( ! class_exists( 'IARF_LMS_Source_Subtitle_Revision_Service' ) ) {
            return new WP_Error( 'source_subtitles_not_available', 'Source subtitle invitations require the LMS subtitle revision service.', [ 'status' => 503 ] );
        }
        return IARF_LMS_Source_Subtitle_Revision_Service::availability();
    }

    private function bounded_expiry_hours( $value ) {
        $hours = is_numeric( $value ) ? (int) $value : self::DEFAULT_EXPIRY_HOURS;
        return max( self::MIN_EXPIRY_HOURS, min( self::MAX_EXPIRY_HOURS, $hours ) );
    }

    private function has_schema() {
        if ( null !== $this->schema_ready ) return $this->schema_ready;
        global $wpdb;
        $tables = [
            $wpdb->prefix . 'iarf_lms_translation_invites',
            $wpdb->prefix . 'iarf_lms_translation_grants',
        ];
        foreach ( $tables as $table ) {
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
                $this->schema_ready = false;
                return false;
            }
        }
        $this->schema_ready = true;
        return true;
    }

    private function is_target_language( $course_id, $language ) {
        global $wpdb;
        return $language && 'und' !== $language && (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d AND language_code = %s",
            (int) $course_id,
            $language
        ) ) > 0;
    }

    private function expire_pending( $course_id ) {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_translation_invites SET status = 'expired'
             WHERE course_id = %d AND status = 'pending' AND expires_at <= UTC_TIMESTAMP()",
            (int) $course_id
        ) );
    }

    private function grant_is_active( $invite_id, $user_id ) {
        global $wpdb;
        $access_until_clause = $this->access_until_clause( 'i' );
        $has_invite_join = '' !== $access_until_clause;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_translation_grants g
             INNER JOIN {$wpdb->prefix}iarf_lms_course_languages cl ON cl.course_id = g.course_id AND cl.language_code = g.language_code"
             . ( $has_invite_join ? " INNER JOIN {$wpdb->prefix}iarf_lms_translation_invites i ON i.id = g.invite_id" : '' ) . "
             WHERE g.invite_id = %d AND g.user_id = %d AND g.revoked_at IS NULL{$access_until_clause}",
            $invite_id,
            $user_id
        ) ) > 0;
    }

    /**
     * How many invitations are open links (no named recipient). Read-only;
     * also reported by `wp iarf-lms translation-access preflight`. Null
     * while the recipient column does not exist yet.
     */
    public function count_open_link_invitations() {
        global $wpdb;
        if ( ! $this->has_schema() || ! $this->access_columns_ready() ) return null;
        $count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_translation_invites WHERE recipient_user_id IS NULL AND revoked_at IS NULL AND ( ( status = 'pending' AND expires_at > UTC_TIMESTAMP() ) OR status = 'claimed' )" );
        return '' === (string) ( $wpdb->last_error ?? '' ) ? (int) $count : null;
    }

    /** Whether the translation-access columns on invitations exist. */
    private function access_columns_ready() {
        if ( ! class_exists( 'IARF_LMS_DB_Installer' ) ) return false;
        return IARF_LMS_DB_Installer::translation_access_column_ready( 'iarf_lms_translation_invites', 'recipient_user_id' )
            && IARF_LMS_DB_Installer::translation_access_column_ready( 'iarf_lms_translation_invites', 'access_until' );
    }

    /**
     * Reader fragment: a claimed invitation stops granting access at its
     * access end date. Empty on the old schema (no column, no end date) and
     * for invitations made before the column existed (NULL).
     */
    private function access_until_clause( $alias = 'i' ) {
        if ( ! $this->access_columns_ready() ) return '';
        $alias = 'i' === $alias ? 'i' : 'i';
        return " AND ({$alias}.access_until IS NULL OR {$alias}.access_until > UTC_TIMESTAMP())";
    }

    /**
     * The access end date to store: the caller's UTC datetime, defaulting
     * to 30 days from now and capped at 365 days. Null (no end date) only
     * when the caller explicitly passes false.
     *
     * @return string|null|WP_Error
     */
    private function bounded_access_until( $value ) {
        if ( null === $value || '' === $value ) {
            // Not sent (or sent empty by the panel) means the default: a new
            // invitation never stores a NULL access end date.
            return gmdate( 'Y-m-d H:i:s', time() + ( 30 * DAY_IN_SECONDS ) );
        }
        if ( false === $value ) return null;
        if ( is_int( $value ) || is_float( $value ) ) {
            $timestamp = (int) $value;
        } elseif ( is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/D', trim( $value ) ) ) {
            $timestamp = strtotime( trim( $value ) );
        } elseif ( is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', trim( $value ) ) ) {
            $timestamp = strtotime( trim( $value ) . ' UTC' );
        } elseif ( is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', trim( $value ) ) ) {
            $timestamp = strtotime( trim( $value ) . ' 23:59:59 UTC' );
            $date_only = true;
        } else {
            return new WP_Error( 'translation_invite_access_until_invalid', 'Choose a valid access end date.', [ 'status' => 400, 'field' => 'access_until' ] );
        }
        if ( false === $timestamp || $timestamp <= time() ) {
            return new WP_Error( 'translation_invite_access_until_invalid', 'The access end date must be in the future.', [ 'status' => 400, 'field' => 'access_until' ] );
        }
        $max_timestamp = ! empty( $date_only )
            // A date-only end on day 365 itself is within the allowance.
            ? strtotime( gmdate( 'Y-m-d', time() + ( 365 * DAY_IN_SECONDS ) ) . ' 23:59:59 UTC' )
            : time() + ( 365 * DAY_IN_SECONDS );
        if ( $timestamp > $max_timestamp ) {
            return new WP_Error( 'translation_invite_access_until_invalid', 'The access end date may be at most 365 days ahead.', [ 'status' => 400, 'field' => 'access_until' ] );
        }
        return gmdate( 'Y-m-d H:i:s', $timestamp );
    }

    private function invite_for_idempotency_key( $actor_user_id, $idempotency_hash ) {
        global $wpdb;
        $access_columns = $this->access_columns_ready() ? ',recipient_user_id,access_until' : '';
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT id,course_id,language_code,token_hash,request_hash,capabilities_json,status,expires_at{$access_columns},created_by_user_id,created_at,claimed_by_user_id,claimed_at,revoked_by_user_id,revoked_at
             FROM {$wpdb->prefix}iarf_lms_translation_invites WHERE created_by_user_id = %d AND idempotency_key_hash = %s",
            (int) $actor_user_id,
            (string) $idempotency_hash
        ), ARRAY_A );
    }

    private function replay_or_conflict( array $invite, $request_hash, $token_hash, $token ) {
        if ( ! hash_equals( (string) ( $invite['request_hash'] ?? '' ), (string) $request_hash ) ) {
            return new WP_Error( 'translation_invite_idempotency_conflict', 'That Idempotency-Key was already used with different invitation details.', [ 'status' => 409 ] );
        }
        if ( ! hash_equals( (string) ( $invite['token_hash'] ?? '' ), (string) $token_hash ) ) {
            return new WP_Error( 'translation_invite_integrity_mismatch', 'The stored invitation cannot be safely replayed.', [ 'status' => 500 ] );
        }
        return [
            'invite' => $this->format_invite( $invite ),
            'token' => $token,
            'idempotent' => true,
        ];
    }

    private function request_hash( $course_id, $language, array $capabilities, $hours, $recipient_user_id = 0, $access_until = null ) {
        return hash( 'sha256', (string) wp_json_encode( [
            'course_id' => (int) $course_id,
            'language' => (string) $language,
            'capabilities' => array_values( $capabilities ),
            'expires_in_hours' => (int) $hours,
            'recipient_user_id' => (int) $recipient_user_id,
            'access_until' => $access_until,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
    }

    private function derived_token( $actor_user_id, $idempotency_hash, $request_hash ) {
        $material = implode( '|', [ 'iarf-lms-translation-invite-v1', (int) $actor_user_id, (string) $idempotency_hash, (string) $request_hash ] );
        $bytes = hash_hmac( 'sha256', $material, wp_salt( 'iarf_lms_translation_invitation' ), true );
        return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
    }

    private function claim_response( array $invite, $idempotent ) {
        return [
            'success' => true,
            'idempotent' => (bool) $idempotent,
            'course_id' => (int) $invite['course_id'],
            'language' => (string) $invite['language_code'],
            'capabilities' => self::normalize_capabilities( json_decode( (string) $invite['capabilities_json'], true ) ),
        ];
    }

    private function format_invite( array $row ) {
        $status = sanitize_key( $row['status'] ?? 'pending' );
        $recipient_user_id = isset( $row['recipient_user_id'] ) && null !== $row['recipient_user_id'] ? (int) $row['recipient_user_id'] : null;
        $recipient_name = null;
        if ( $recipient_user_id && function_exists( 'get_userdata' ) ) {
            $recipient = get_userdata( $recipient_user_id );
            if ( $recipient ) $recipient_name = (string) ( $recipient->display_name ?: $recipient->user_login );
        }
        return [
            'id' => (int) ( $row['id'] ?? 0 ),
            'course_id' => (int) ( $row['course_id'] ?? 0 ),
            'language' => (string) ( $row['language_code'] ?? '' ),
            'capabilities' => self::normalize_capabilities( json_decode( (string) ( $row['capabilities_json'] ?? '[]' ), true ) ),
            'status' => in_array( $status, [ 'pending', 'claimed', 'expired', 'revoked' ], true ) ? $status : 'expired',
            'expires_at' => (string) ( $row['expires_at'] ?? '' ),
            'access_until' => isset( $row['access_until'] ) ? (string) $row['access_until'] : null,
            'recipient_user_id' => $recipient_user_id,
            'recipient_name' => $recipient_name,
            // An invitation made before recipients existed: anyone signed
            // in may claim it, and it has no access end date.
            'open_link' => ! $recipient_user_id,
            'created_at' => (string) ( $row['created_at'] ?? '' ),
            'created_by_user_id' => (int) ( $row['created_by_user_id'] ?? 0 ),
            'claimed_by_user_id' => (int) ( $row['claimed_by_user_id'] ?? 0 ),
            'claimed_at' => (string) ( $row['claimed_at'] ?? '' ),
            'revoked_at' => (string) ( $row['revoked_at'] ?? '' ),
        ];
    }
}
