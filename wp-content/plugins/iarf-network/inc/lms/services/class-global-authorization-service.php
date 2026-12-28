<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Global LMS course-author entitlements.
 *
 * This is deliberately separate from course staff. A global course author may
 * create a course (which is assigned to them as its private manager), but this
 * entitlement never grants access to another course's private workspace.
 *
 * The legacy `iarf_lms_instructor` marker is read and written for compatibility
 * with existing clients. `iarf_lms_course_author` is the canonical marker and
 * is projected to the `iarf_manage_lms_courses` capability by helpers.php.
 */
final class IARF_LMS_Global_Authorization_Service {
    public const CAPABILITY = 'iarf_manage_lms_courses';
    public const META_KEY = 'iarf_lms_course_author';
    public const LEGACY_META_KEY = 'iarf_lms_instructor';
    private const AUDIT_TARGET = 'lms_global_authorization';
    private const AUDIT_GRANT = 'global_lms_course_author_granted';
    private const AUDIT_REVOKE = 'global_lms_course_author_revoked';

    public function list_grants( $search = '', $per_page = 100, $page = 1 ) {
        $per_page = max( 1, min( 100, absint( $per_page ) ?: 100 ) );
        $page = max( 1, absint( $page ) ?: 1 );
        $args = [
            'number' => $per_page,
            'offset' => ( $page - 1 ) * $per_page,
            'orderby' => 'display_name',
            'order' => 'ASC',
            'meta_query' => [
                'relation' => 'OR',
                [ 'key' => self::META_KEY, 'value' => '1' ],
                [ 'key' => self::LEGACY_META_KEY, 'value' => '1' ],
            ],
        ];
        if ( '' !== trim( (string) $search ) ) {
            $args['search'] = '*' . sanitize_text_field( $search ) . '*';
            $args['search_columns'] = [ 'user_login', 'user_nicename', 'display_name', 'user_email' ];
        }

        $users = get_users( $args );
        return array_values( array_map( [ $this, 'present_user' ], (array) $users ) );
    }

    public function list_candidates( $search = '', $per_page = 50, $page = 1 ) {
        $per_page = max( 1, min( 100, absint( $per_page ) ?: 50 ) );
        $page = max( 1, absint( $page ) ?: 1 );
        $args = [
            // Filter implicit site administrators before applying pagination;
            // applying a database offset first can duplicate candidates across
            // pages when administrators occur in the skipped window.
            'number' => 1000,
            'offset' => 0,
            'orderby' => 'display_name',
            'order' => 'ASC',
            'meta_query' => [
                'relation' => 'AND',
                [ 'key' => self::META_KEY, 'compare' => 'NOT EXISTS' ],
                [ 'key' => self::LEGACY_META_KEY, 'compare' => 'NOT EXISTS' ],
            ],
        ];
        if ( '' !== trim( (string) $search ) ) {
            $args['search'] = '*' . sanitize_text_field( $search ) . '*';
            $args['search_columns'] = [ 'user_login', 'user_nicename', 'display_name', 'user_email' ];
        }

        $candidates = [];
        foreach ( (array) get_users( $args ) as $user ) {
            // Site administrators already have the capability and should not
            // be presented as grant candidates.
            if ( $this->is_site_admin( $user ) ) continue;
            $candidates[] = $this->present_user( $user, false );
        }
        return array_slice( $candidates, ( $page - 1 ) * $per_page, $per_page );
    }

    public function grant( $user_id, $actor_user_id, $reason = '' ) {
        $authorization = $this->authorize_admin( $actor_user_id );
        if ( is_wp_error( $authorization ) ) return $authorization;
        $user_id = absint( $user_id );
        if ( ! $user_id || ! get_userdata( $user_id ) ) {
            return new WP_Error( 'invalid_user', 'Choose an existing WordPress user.', [ 'status' => 400 ] );
        }

        $before = $this->state( $user_id );
        $after = [ 'canonical' => true, 'legacy' => true ];
        $changed = ! $before['canonical'] || ! $before['legacy'];
        if ( ! $changed ) {
            return [
                'success' => true,
                'changed' => false,
                'idempotent' => true,
                'user' => $this->present_user( get_userdata( $user_id ), true ),
            ];
        }

        update_user_meta( $user_id, self::META_KEY, '1' );
        update_user_meta( $user_id, self::LEGACY_META_KEY, '1' );
        if ( ! $this->state_matches( $user_id, $after ) ) {
            $this->restore_state( $user_id, $before );
            return new WP_Error( 'authorization_update_failed', 'Could not grant LMS course-author access.', [ 'status' => 500 ] );
        }

        $audit = $this->audit( self::AUDIT_GRANT, $user_id, $reason, $before, $after, $actor_user_id );
        if ( ! $audit ) {
            // Never report a successful entitlement mutation without its
            // durable audit record. Restore the previous state on failure.
            $this->restore_state( $user_id, $before );
            return new WP_Error( 'authorization_audit_failed', 'LMS course-author access was not changed because the audit record could not be written.', [ 'status' => 503 ] );
        }

        return [
            'success' => true,
            'changed' => true,
            'idempotent' => false,
            'user' => $this->present_user( get_userdata( $user_id ), true ),
        ];
    }

    public function revoke( $user_id, $actor_user_id, $reason = '' ) {
        $authorization = $this->authorize_admin( $actor_user_id );
        if ( is_wp_error( $authorization ) ) return $authorization;
        $user_id = absint( $user_id );
        if ( ! $user_id || ! get_userdata( $user_id ) ) {
            return new WP_Error( 'invalid_user', 'Choose an existing WordPress user.', [ 'status' => 400 ] );
        }

        $before = $this->state( $user_id );
        $after = [ 'canonical' => false, 'legacy' => false ];
        if ( ! $before['canonical'] && ! $before['legacy'] ) {
            return [
                'success' => true,
                'changed' => false,
                'idempotent' => true,
                'user' => $this->present_user( get_userdata( $user_id ), false ),
            ];
        }

        delete_user_meta( $user_id, self::META_KEY );
        delete_user_meta( $user_id, self::LEGACY_META_KEY );
        if ( ! $this->state_matches( $user_id, $after ) ) {
            $this->restore_state( $user_id, $before );
            return new WP_Error( 'authorization_update_failed', 'Could not revoke LMS course-author access.', [ 'status' => 500 ] );
        }

        $audit = $this->audit( self::AUDIT_REVOKE, $user_id, $reason, $before, $after, $actor_user_id );
        if ( ! $audit ) {
            $this->restore_state( $user_id, $before );
            return new WP_Error( 'authorization_audit_failed', 'LMS course-author access was not changed because the audit record could not be written.', [ 'status' => 503 ] );
        }

        return [
            'success' => true,
            'changed' => true,
            'idempotent' => false,
            'user' => $this->present_user( get_userdata( $user_id ), false ),
        ];
    }

    private function authorize_admin( $actor_user_id ) {
        $actor_user_id = absint( $actor_user_id ) ?: get_current_user_id();
        if ( ! $actor_user_id || ! $this->is_site_admin( $actor_user_id ) ) {
            return new WP_Error( 'forbidden', 'Only site administrators can manage global LMS course-author access.', [ 'status' => 403 ] );
        }
        return true;
    }

    private function state( $user_id ) {
        return [
            'canonical' => '1' === (string) get_user_meta( $user_id, self::META_KEY, true ),
            'legacy' => '1' === (string) get_user_meta( $user_id, self::LEGACY_META_KEY, true ),
        ];
    }

    private function state_matches( $user_id, array $expected ) {
        $state = $this->state( $user_id );
        return $state === [
            'canonical' => ! empty( $expected['canonical'] ),
            'legacy' => ! empty( $expected['legacy'] ),
        ];
    }

    private function restore_state( $user_id, array $state ) {
        foreach ( [ 'canonical' => self::META_KEY, 'legacy' => self::LEGACY_META_KEY ] as $key => $meta_key ) {
            if ( ! empty( $state[ $key ] ) ) update_user_meta( $user_id, $meta_key, '1' );
            else delete_user_meta( $user_id, $meta_key );
        }
    }

    private function audit( $event_type, $user_id, $reason, array $before, array $after, $actor_user_id ) {
        if ( ! class_exists( 'IARF_LMS_Learning_Audit_Service' ) ) return false;
        return IARF_LMS_Learning_Audit_Service::record(
            $event_type,
            0,
            self::AUDIT_TARGET,
            $user_id,
            [ 'role' => 'course_author', 'source' => 'global_authorization_service' ],
            substr( sanitize_text_field( (string) $reason ), 0, 500 ),
            $before,
            $after,
            $actor_user_id
        );
    }

    private function present_user( $user, $granted = null ) {
        $user_id = absint( $user->ID ?? 0 );
        $state = $this->state( $user_id );
        $granted = null === $granted ? ( $state['canonical'] || $state['legacy'] ) : (bool) $granted;
        $source = $state['canonical'] && $state['legacy']
            ? 'canonical_and_legacy'
            : ( $state['canonical'] ? 'canonical' : ( $state['legacy'] ? 'legacy' : 'none' ) );
        return [
            'id' => $user_id,
            'name' => (string) ( $user->display_name ?? '' ),
            'email' => (string) ( $user->user_email ?? '' ),
            'avatar' => get_avatar_url( $user_id ),
            'granted' => $granted,
            'grant_source' => $source,
            'is_site_admin' => $this->is_site_admin( $user ),
            'capability' => self::CAPABILITY,
            'permission_label' => 'Global LMS course author',
            'permission_explanation' => 'Can create and edit courses they own. Existing courses remain governed by their course manager or staff assignment.',
        ];
    }

    private function is_site_admin( $user ) {
        $user_id = is_object( $user ) ? absint( $user->ID ?? 0 ) : absint( $user );
        if ( function_exists( 'user_can' ) ) return (bool) user_can( $user_id, 'manage_options' );
        return $user_id > 0 && $user_id === absint( get_current_user_id() ) && current_user_can( 'manage_options' );
    }
}
