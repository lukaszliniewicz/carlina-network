<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-meeting-draft-service.php';
require_once __DIR__ . '/class-meeting-publication-plan.php';
require_once __DIR__ . '/class-meeting-creation-service.php';
require_once __DIR__ . '/class-meeting-creation-transaction.php';

/** Scoped publication commands over one permanent draft-to-operation mapping. */
final class IARF_Meeting_Draft_Publication_Service {
    public function preview( $group_id, $draft_id, $expected_revision ) {
        $draft = ( new IARF_Meeting_Draft_Service() )->get( $group_id, $draft_id );
        if ( is_wp_error( $draft ) ) return $draft;
        $revision = IARF_Meeting_Draft_Service::revision( $expected_revision );
        if ( null === $revision ) return $this->invalid();
        if ( $revision !== (int) $draft['revision'] ) return $this->conflict();
        $report = ( new IARF_Meeting_Publication_Plan() )->preview( (int) $group_id, $draft['payload'] );
        return array_merge( [ 'draft_id' => (int) $draft_id, 'revision' => $revision ], $report );
    }

    public function publish( $group_id, $draft_id, array $params ) {
        return $this->publish_once( $group_id, $draft_id, $params, [], true );
    }

    /**
     * A correction after a stopped attempt settles that attempt first, so the new publication carries its warnings.
     * The clean-up runs outside the transaction; a refusal leaves the attempt as it was.
     */
    private function publish_once( $group_id, $draft_id, array $params, array $carried, bool $may_settle ) {
        $draft = ( new IARF_Meeting_Draft_Service() )->get( $group_id, $draft_id );
        if ( is_wp_error( $draft ) ) return $draft;
        $revision = IARF_Meeting_Draft_Service::revision( $params['expected_revision'] ?? null );
        $hash = $params['preview_hash'] ?? null;
        $key = IARF_Request_Idempotency_Store::validate_key( $params['idempotency_key'] ?? '' );
        if ( is_wp_error( $key ) ) return $key;
        if ( null === $revision || '' === $key || ! is_string( $hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) ) return $this->invalid();
        global $wpdb;
        $ledger = new IARF_Request_Idempotency_Store();
        $operations = new IARF_Meeting_Creation_Operation_Store();
        $ready = IARF_Meeting_Creation_Transaction::assert_ready( [ IARF_Meeting_Draft_Store::table(), IARF_Meeting_Creation_Operation_Store::table(), IARF_Request_Idempotency_Store::table() ] );
        if ( is_wp_error( $ready ) ) return $ready;
        $wpdb->last_error = '';
        if ( false === $wpdb->query( 'START TRANSACTION' ) || ! empty( $wpdb->last_error ) ) return $this->attention();
        try {
            $claim = $ledger->claim( get_current_user_id(), 'POST:/iarf/v1/groups/' . (int) $group_id . '/meeting-drafts/' . (int) $draft_id . '/publish', $key, [ 'expected_revision' => $revision, 'preview_hash' => $hash ] );
            if ( is_wp_error( $claim ) ) return $this->rollback( $claim );
            if ( ! $claim->is_fresh() ) {
                // Current durable status is authoritative; the HTTP response may be queued.
                $operation = $operations->find_draft( (int) $group_id, (int) $draft_id );
                $wpdb->query( 'ROLLBACK' );
                // An abandoned publication leaves its draft without an operation; the status says so.
                if ( is_wp_error( $operation ) && 'meeting_draft_operation_missing' === $operation->get_error_code() ) return $this->get_status( $group_id, $draft_id );
                return is_wp_error( $operation ) ? $operation : IARF_Meeting_Creation_Service::receipt( $operation );
            }
            $operation = $operations->find_draft( (int) $group_id, (int) $draft_id );
            if ( is_wp_error( $operation ) && 'meeting_draft_operation_missing' !== $operation->get_error_code() ) return $this->rollback( $operation );
            if ( is_wp_error( $operation ) ) {
                $operation = $this->start_publication( (int) $group_id, (int) $draft_id, $draft, $revision, $hash, $key, $carried );
                if ( is_wp_error( $operation ) ) return $this->rollback( $operation );
            } elseif ( 'failed' === $operation['state'] ) {
                if ( $revision !== (int) $draft['revision'] ) return $this->rollback( $this->conflict() );
                if ( 'draft' === $draft['state'] && ! $this->holds_draft( $draft, $operation ) && (int) $draft['revision'] !== (int) $operation['draft_revision'] ) {
                    // The draft was corrected after the stop: the new publication is checked before anything is settled.
                    if ( ! $may_settle ) return $this->rollback( $this->stopped_conflict() );
                    $ready = $this->check_publication( (int) $group_id, $draft, $hash );
                    if ( is_wp_error( $ready ) ) return $this->rollback( $ready );
                    $wpdb->query( 'ROLLBACK' ); // Provider calls must not run inside the transaction.
                    $settled = $this->settle_stopped( $operation, $draft );
                    if ( is_wp_error( $settled ) ) return $settled;
                    return $this->publish_once( $group_id, $draft_id, $params, array_merge( $carried, $settled['warnings'] ), false );
                }
                $operation = $this->reopen( $draft, $operation );
                if ( is_wp_error( $operation ) ) return $this->rollback( $operation );
            }
            $receipt = IARF_Meeting_Creation_Service::receipt( $operation );
            if ( true !== $ledger->complete( $claim, $receipt, 200 ) ) return $this->rollback( $this->attention() );
            if ( false === $wpdb->query( 'COMMIT' ) || ! empty( $wpdb->last_error ) ) return $this->rollback( $this->attention() );
            if ( ! in_array( $operation['state'], [ 'completed', 'needs_attention' ], true ) ) IARF_Meeting_Creation_Service::enqueue( $operation['operation_id'] );
            return $receipt;
        } catch ( Throwable $error ) {
            return $this->rollback( $this->attention() );
        }
    }

    public function get_status( $group_id, $draft_id ) {
        $draft = ( new IARF_Meeting_Draft_Service() )->get( $group_id, $draft_id );
        if ( is_wp_error( $draft ) ) return $draft;
        $operation = ( new IARF_Meeting_Creation_Operation_Store() )->find_draft( (int) $group_id, (int) $draft_id );
        if ( is_wp_error( $operation ) && 'meeting_draft_operation_missing' === $operation->get_error_code() ) return [ 'draft_id' => (int) $draft_id, 'revision' => (int) $draft['revision'], 'operation_id' => null, 'state' => 'draft', 'meeting_id' => null, 'recommended_action' => 'preview', 'errors' => [], 'warnings' => [], 'effects' => [] ];
        return is_wp_error( $operation ) ? $operation : IARF_Meeting_Creation_Service::receipt( $operation );
    }

    public function retry( $group_id, $draft_id, array $params = [] ) {
        $draft = ( new IARF_Meeting_Draft_Service() )->get( $group_id, $draft_id );
        if ( is_wp_error( $draft ) ) return $draft;
        $store = new IARF_Meeting_Creation_Operation_Store();
        $operation = $store->find_draft( (int) $group_id, (int) $draft_id );
        if ( is_wp_error( $operation ) ) return $operation;
        if ( 'completed' === $operation['state'] ) return IARF_Meeting_Creation_Service::receipt( $operation );
        if ( 'needs_attention' === $operation['state'] ) return new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 409, 'operation_id' => $operation['operation_id'], 'draft_id' => (int) $draft_id, 'group_id' => (int) $group_id ] );
        $operation = $this->reopen( $draft, $operation );
        if ( is_wp_error( $operation ) ) return $operation;
        IARF_Meeting_Creation_Service::enqueue( $operation['operation_id'] );
        return IARF_Meeting_Creation_Service::receipt( $operation );
    }
    /** An administrator resumes a stopped publication or abandons it; a failed one is retried. */
    public function resolve( $group_id, $draft_id, $action ) {
        $draft = ( new IARF_Meeting_Draft_Service() )->get( $group_id, $draft_id );
        if ( is_wp_error( $draft ) ) return $draft;
        $store = new IARF_Meeting_Creation_Operation_Store();
        $operation = $store->find_draft( (int) $group_id, (int) $draft_id );
        if ( is_wp_error( $operation ) ) return $operation;
        if ( ! in_array( $operation['state'], [ 'needs_attention', 'failed' ], true ) ) return new WP_Error( 'meeting_draft_not_stopped', __( 'This publication is not waiting for a decision.', 'iarf-network' ), [ 'status' => 409 ] );
        if ( ! iarf_meetings_user_can_manage_group( get_current_user_id(), (int) $group_id ) ) return new WP_Error( 'meeting_draft_forbidden', __( 'Only group admins and moderators can manage meeting drafts.', 'iarf-network' ), [ 'status' => 403 ] );
        if ( 'failed' === $operation['state'] && 'resume' === $action ) return $this->retry( $group_id, $draft_id );
        $locked = $store->lock_stopped( $operation );
        if ( is_wp_error( $locked ) ) return $locked;
        $result = 'resume' === $action ? $this->resume_locked( $locked, $draft ) : $this->abandon_locked( $locked, $draft );
        if ( is_wp_error( $result ) ) $store->unlock( $locked );
        return $result;
    }

    /** The steps that stopped run again; the publication goes on from where it stopped. */
    private function resume_locked( array $operation, array $draft ) {
        if ( ! $this->holds_draft( $draft, $operation ) ) return $this->stopped_conflict();
        $checkpoint = $operation['checkpoint'];
        $checkpoint['steps'] = array_filter( $checkpoint['steps'] ?? [], static function( $step ) { return 'started' !== ( $step['state'] ?? '' ); } );
        $checkpoint['errors'] = [];
        $saved = ( new IARF_Meeting_Creation_Operation_Store() )->checkpoint( $operation, $checkpoint, null === $operation['meeting_id'] ? 'queued' : 'materialized', $operation['meeting_id'], true );
        if ( is_wp_error( $saved ) ) return $saved;
        IARF_Meeting_Creation_Service::enqueue( $saved['operation_id'] );
        return IARF_Meeting_Creation_Service::receipt( $saved );
    }

    /**
     * Removes what the publication made and can be removed. The Google Drive folder and any e-mail already
     * sent stay, and are listed in the warnings; the draft is released so it can be published again.
     */
    private function abandon_locked( array $operation, array $draft ) {
        $steps = $operation['checkpoint']['steps'] ?? [];
        $warnings = [];
        $meeting_id = (int) ( $operation['meeting_id'] ?? 0 );
        if ( $meeting_id > 0 ) {
            $removed = ( new IARF_Meetings_Service() )->abandon_publication_meeting( (int) $operation['group_id'], $meeting_id );
            $data = is_wp_error( $removed ) ? $removed->get_error_data() : null;
            if ( is_wp_error( $removed ) && 404 !== (int) ( is_array( $data ) ? ( $data['status'] ?? 0 ) : 0 ) ) {
                if ( ! is_array( $data ) || true !== ( $data['primary_deleted'] ?? false ) ) return $removed;
                $warnings[] = [ 'code' => 'cleanup_needs_attention', 'message' => __( 'Some items linked to this meeting could not be removed. An administrator must check them.', 'iarf-network' ) ];
            }
        } elseif ( 'completed' === ( $steps['zoom']['state'] ?? '' ) && ! empty( $steps['zoom']['result']['zoom_created'] ) && is_scalar( $steps['zoom']['result']['zoom_meeting_id'] ?? null ) ) {
            $warnings = array_merge( $warnings, $this->remove_zoom_of_stopped_publication( (string) $steps['zoom']['result']['zoom_meeting_id'] ) );
        }
        if ( 'started' === ( $steps['zoom']['state'] ?? '' ) && 0 === $meeting_id ) $warnings[] = $this->zoom_unknown_warning();
        foreach ( $steps as $key => $step ) {
            if ( 0 === strpos( (string) $key, 'drive_' ) && 'completed' === ( $step['state'] ?? '' ) ) {
                $warnings[] = [ 'code' => 'drive_folder_kept', 'message' => __( 'The Google Drive folder of this meeting stays in Google Drive. Delete it there if you do not need it.', 'iarf-network' ) ];
                break;
            }
        }
        if ( in_array( $steps['activity']['state'] ?? '', [ 'started', 'completed' ], true ) ) {
            $warnings[] = [ 'code' => 'notifications_kept', 'message' => __( 'Any e-mail already sent about this meeting stays sent.', 'iarf-network' ) ];
        }
        $released = ( new IARF_Meeting_Draft_Store() )->release_publication( (int) $draft['group_id'], (int) $draft['id'], (int) $operation['operation_id'], get_current_user_id() );
        if ( is_wp_error( $released ) ) return $released;
        $checkpoint = $operation['checkpoint'];
        $checkpoint['warnings'] = $warnings;
        $retired = ( new IARF_Meeting_Creation_Operation_Store() )->retire( $operation, $checkpoint );
        return is_wp_error( $retired ) ? $retired : IARF_Meeting_Creation_Service::receipt( $retired );
    }

    /** A Zoom meeting made before its meeting row existed is removed now, or queued when Zoom refuses. */
    private function remove_zoom_of_stopped_publication( string $zoom_id ): array {
        $deleted = class_exists( 'IARF_LMS_Zoom_Service' ) ? ( new IARF_LMS_Zoom_Service() )->delete_meeting( $zoom_id ) : new WP_Error( 'zoom_cleanup_unavailable', __( 'Zoom cleanup is unavailable.', 'iarf-network' ) );
        if ( ! is_wp_error( $deleted ) ) return [];
        $queued = class_exists( 'IARF_Personal_Meeting_Zoom_Cleanup_Service' ) ? IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue( $zoom_id, 'publication_abandoned' ) : false;
        return $queued ? [ [ 'code' => 'zoom_queued', 'message' => __( 'A Zoom meeting made for this publication is queued for removal.', 'iarf-network' ) ] ] : [ $this->zoom_unknown_warning() ];
    }
    private function zoom_unknown_warning(): array {
        return [ 'code' => 'zoom_unknown', 'message' => __( 'A Zoom meeting may have been made for this publication. Check Zoom and remove it if it is there.', 'iarf-network' ) ];
    }

    /** The publication the draft would make must be ready, and must match the preview the publisher saw. */
    private function check_publication( int $group_id, array $draft, string $hash ) {
        $report = ( new IARF_Meeting_Publication_Plan() )->preview( $group_id, $draft['payload'] );
        if ( ! $report['ready'] ) return new WP_Error( 'meeting_draft_notready', __( 'Some details still need attention before this meeting can be published.', 'iarf-network' ), [ 'status' => 400, 'errors' => $report['errors'] ] );
        if ( ! hash_equals( $report['preview_hash'], $hash ) ) return new WP_Error( 'meeting_draft_staleplan', __( 'The publication preview changed. Review it again.', 'iarf-network' ), [ 'status' => 409 ] );
        return $report;
    }

    /** Starts a publication of the draft at its current revision, carrying the warnings of a settled attempt. */
    private function start_publication( int $group_id, int $draft_id, array $draft, int $revision, string $hash, string $key, array $carried ) {
        if ( $revision !== (int) $draft['revision'] ) return $this->conflict();
        if ( 'draft' !== $draft['state'] ) return new WP_Error( 'meeting_draft_locked', __( 'This draft is being published.', 'iarf-network' ), [ 'status' => 409 ] );
        $report = $this->check_publication( $group_id, $draft, $hash );
        if ( is_wp_error( $report ) ) return $report;
        $report['source_payload'] = $draft['payload'];
        $operation = ( new IARF_Meeting_Creation_Service() )->start( $report, [ 'group_id' => $group_id, 'draft_id' => $draft_id, 'revision' => $revision, 'actor_id' => get_current_user_id(), 'key' => $key, 'warnings' => $carried ] );
        if ( is_wp_error( $operation ) ) return $operation;
        $claimed = ( new IARF_Meeting_Draft_Store() )->claim_publication( $group_id, $draft_id, $revision, get_current_user_id(), $operation['operation_id'] );
        return is_wp_error( $claimed ) ? $claimed : $operation;
    }

    /**
     * Removes what a stopped attempt made, as abandon does, and detaches it from the draft. When that cannot be
     * done, the caller gets the conflict and the attempt keeps its state.
     */
    private function settle_stopped( array $operation, array $draft ) {
        $store = new IARF_Meeting_Creation_Operation_Store();
        $locked = $store->lock_stopped( $operation );
        if ( is_wp_error( $locked ) ) return $this->stopped_conflict();
        try {
            $settled = $this->abandon_locked( $locked, $draft );
        } catch ( Throwable $error ) {
            $settled = $this->stopped_conflict();
        }
        if ( is_wp_error( $settled ) ) {
            $store->unlock( $locked );
            return $this->stopped_conflict();
        }
        return $settled;
    }

    /** Takes a stopped publication's draft back for it and queues the publication again. */
    private function reopen( array $draft, array $operation ) {
        $taken = $this->take_draft_for_operation( $draft, $operation );
        if ( is_wp_error( $taken ) ) return $taken;
        $store = new IARF_Meeting_Creation_Operation_Store();
        $operation = $store->reauthorize( $operation, get_current_user_id() );
        if ( is_wp_error( $operation ) ) return $operation;
        return 'failed' === $operation['state'] ? $store->requeue( $operation ) : $operation;
    }

    /** A failed publication released its draft; a retry takes it again when the draft has not changed since it started. */
    private function take_draft_for_operation( array $draft, array $operation ) {
        if ( 'failed' !== $operation['state'] || $this->holds_draft( $draft, $operation ) ) return true;
        if ( 'draft' !== $draft['state'] || (int) $draft['revision'] !== (int) $operation['draft_revision'] ) return $this->stopped_conflict();
        $claimed = ( new IARF_Meeting_Draft_Store() )->claim_publication( (int) $draft['group_id'], (int) $draft['id'], (int) $draft['revision'], get_current_user_id(), (int) $operation['operation_id'] );
        return is_wp_error( $claimed ) ? $claimed : true;
    }
    /** The draft is still claimed by this publication, at the revision it started from. */
    private function holds_draft( array $draft, array $operation ): bool {
        return 'publishing' === $draft['state'] && (int) $draft['publication_operation_id'] === (int) $operation['operation_id'] && (int) $draft['revision'] === (int) $operation['draft_revision'];
    }
    private function stopped_conflict() { return new WP_Error( 'meeting_draft_conflict', __( 'This draft changed after its publication stopped. Choose “Stop and go back to the draft”, then publish again.', 'iarf-network' ), [ 'status' => 409 ] ); }
    private function rollback( $error ) { global $wpdb; $wpdb->query( 'ROLLBACK' ); return $error; }
    private function invalid() { return new WP_Error( 'meeting_draft_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400 ] ); }
    private function conflict() { return new WP_Error( 'meeting_draft_conflict', __( 'This draft changed. Reload it before saving.', 'iarf-network' ), [ 'status' => 409 ] ); }
    private function attention() { return new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ] ); }
}
