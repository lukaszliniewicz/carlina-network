<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-draft-contract.php';
require_once __DIR__ . '/class-meeting-draft-store.php';
require_once dirname( __DIR__ ) . '/lms/services/class-lms-connections.php';
require_once __DIR__ . '/class-request-idempotency-store.php';
require_once __DIR__ . '/class-meeting-publication-plan.php';
require_once __DIR__ . '/class-meeting-creation-transaction.php';
require_once __DIR__ . '/class-meeting-creation-operation-store.php';

/** Collaborative draft commands. These never call operational meeting owners. */
final class IARF_Meeting_Draft_Service {
    public function create( $group_id, array $params ) {
        $allowed = $this->authorize( $group_id );
        if ( is_wp_error( $allowed ) ) return $allowed;
        $key = IARF_Request_Idempotency_Store::validate_key( $params['idempotency_key'] ?? '' );
        if ( is_wp_error( $key ) ) return $key;
        unset( $params['idempotency_key'], $params['expected_revision'] );
        $initial = ( new IARF_Meeting_Publication_Plan() )->initial_payload( (int) $group_id, $params );
        if ( is_wp_error( $initial ) ) return $initial;
        // A new draft keeps its files on Drive only when Drive is connected and the group has its meeting folder.
        if ( ! isset( $initial['storage_provider'] ) ) {
            $initial['storage_provider'] = IARF_LMS_Connections::google_drive() && '' !== IARF_Meeting_Publication_Plan::group_drive_folder( (int) $group_id ) ? 'gdrive' : 'local';
        }
        $payload = IARF_Meeting_Draft_Contract::normalize( $initial, IARF_Meeting_Draft_Contract::defaults( iarf_default_iana_timezone() ) );
        if ( is_wp_error( $payload ) ) return $payload;
        if ( '' === $key ) return ( new IARF_Meeting_Draft_Store() )->create( (int) $group_id, get_current_user_id(), $payload );

        // Claim, draft insertion, and replay binding are one database unit.
        global $wpdb;
        $ledger = new IARF_Request_Idempotency_Store();
        $ready = IARF_Meeting_Creation_Transaction::assert_ready( [ IARF_Meeting_Draft_Store::table(), IARF_Request_Idempotency_Store::table() ] );
        if ( is_wp_error( $ready ) ) return $ready;
        if ( false === $wpdb->query( 'START TRANSACTION' ) || ! empty( $wpdb->last_error ) ) return $this->persistence_error();
        try {
            $claim = $ledger->claim( get_current_user_id(), 'POST:/iarf/v1/groups/' . (int) $group_id . '/meeting-drafts', $key, $params );
            if ( is_wp_error( $claim ) ) return $this->rollback( $claim );
            if ( ! $claim->is_fresh() ) {
                $replay = $ledger->replay( $claim );
                $wpdb->query( 'ROLLBACK' );
                return $replay;
            }
            $draft = ( new IARF_Meeting_Draft_Store() )->create( (int) $group_id, get_current_user_id(), $payload );
            if ( is_wp_error( $draft ) ) return $this->rollback( $draft );
            if ( true !== $ledger->complete( $claim, $draft, 200 ) ) return $this->rollback( $this->persistence_error() );
            if ( false === $wpdb->query( 'COMMIT' ) || ! empty( $wpdb->last_error ) ) return $this->rollback( $this->persistence_error() );
            return $draft;
        } catch ( Throwable $error ) {
            return $this->rollback( $this->persistence_error() );
        }
    }

    public function get( $group_id, $draft_id ) {
        $allowed = $this->authorize( $group_id );
        return is_wp_error( $allowed ) ? $allowed : ( new IARF_Meeting_Draft_Store() )->get( (int) $group_id, (int) $draft_id );
    }

    public function page( $group_id, array $params = [] ) {
        $allowed = $this->authorize( $group_id );
        if ( is_wp_error( $allowed ) ) return $allowed;
        $page = ( new IARF_Meeting_Draft_Store() )->page( (int) $group_id, max( 1, (int) ( $params['page'] ?? 1 ) ), min( 100, max( 1, (int) ( $params['per_page'] ?? 25 ) ) ) );
        if ( is_wp_error( $page ) ) return $page;
        $stopped = ( new IARF_Meeting_Creation_Operation_Store() )->stopped( (int) $group_id );
        foreach ( $page['items'] as &$item ) $item['stopped'] = in_array( $item['publication_operation_id'], $stopped, true );
        return $page;
    }

    public function update( $group_id, $draft_id, array $params ) {
        $draft = $this->get( $group_id, $draft_id );
        if ( is_wp_error( $draft ) ) return $draft;
        $revision = self::revision( $params['expected_revision'] ?? null );
        if ( null === $revision ) return new WP_Error( 'meeting_draft_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400 ] );
        if ( (int) $draft['revision'] !== $revision ) return new WP_Error( 'meeting_draft_conflict', __( 'This draft changed. Reload it before saving.', 'iarf-network' ), [ 'status' => 409 ] );
        if ( 'draft' !== $draft['state'] ) return new WP_Error( 'meeting_draft_locked', __( 'This draft is being published.', 'iarf-network' ), [ 'status' => 409 ] );
        unset( $params['expected_revision'], $params['idempotency_key'] );
        $payload = IARF_Meeting_Draft_Contract::normalize( $params, $draft['payload'] );
        if ( is_wp_error( $payload ) ) return $payload;
        return ( new IARF_Meeting_Draft_Store() )->save( (int) $group_id, (int) $draft_id, $revision, get_current_user_id(), $payload );
    }

    public function delete( $group_id, $draft_id, $expected_revision ) {
        $allowed = $this->authorize( $group_id );
        if ( is_wp_error( $allowed ) ) return $allowed;
        $revision = self::revision( $expected_revision );
        if ( null === $revision ) return new WP_Error( 'meeting_draft_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400 ] );
        return ( new IARF_Meeting_Draft_Store() )->discard( (int) $group_id, (int) $draft_id, $revision );
    }

    private function authorize( $group_id ) {
        $actor = get_current_user_id();
        if ( $actor <= 0 || (int) $group_id <= 0 || ! iarf_meetings_user_can_manage_group( $actor, (int) $group_id ) ) {
            return new WP_Error( 'meeting_draft_forbidden', __( 'Only group admins and moderators can manage meeting drafts.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $group = groups_get_group( [ 'group_id' => (int) $group_id ] );
        if ( (int) ( $group->id ?? 0 ) !== (int) $group_id ) return new WP_Error( 'meeting_draft_missing', __( 'Meeting draft not found.', 'iarf-network' ), [ 'status' => 404 ] );
        return true;
    }

    public static function revision( $value ) {
        if ( ! is_int( $value ) && ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', $value ) ) ) return null;
        $filtered = filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
        return false === $filtered ? null : $filtered;
    }

    private function persistence_error() {
        return new WP_Error( 'meeting_draft_write_failed', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ] );
    }

    private function rollback( $error ) {
        global $wpdb;
        $wpdb->query( 'ROLLBACK' );
        return $error;
    }
}
