<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-deletion-store.php';
require_once __DIR__ . '/class-meeting-resource-lock.php';
require_once __DIR__ . '/class-meeting-artifact-command-service.php';

/** Verified local deletion, followed by explicitly separate resource cleanup. */
final class IARF_Meeting_Deletion_Service {
    // Local steps run first, then the provider steps. Every step is attempted, so one failure never
    // leaves a visible leftover behind; each failed step is reported for reconciliation.
    private const STAGES = [ 'poll', 'calendar', 'activity', 'zoom', 'folder' ];

    public function delete( $expected, array $cleanup ) {
        if ( ! is_object( $expected ) || (int) ( $expected->id ?? 0 ) <= 0 || (int) ( $expected->group_id ?? 0 ) <= 0 ) {
            return new WP_Error( 'meeting_delete_invalid', __( 'The meeting deletion request is invalid.', 'iarf-network' ), [ 'status' => 400, 'retryable' => false ] );
        }
        foreach ( self::STAGES as $key ) {
            if ( ! isset( $cleanup[$key] ) || ! is_callable( $cleanup[$key] ) ) {
                return new WP_Error( 'meeting_delete_unavailable', __( 'Could not verify meeting deletion.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
            }
        }

        $snapshot = null;
        $result = IARF_Meeting_Resource_Lock::run( 'calendar', (int) $expected->id, function() use ( $expected, $cleanup, &$snapshot ) {
            return IARF_Meeting_Resource_Lock::run( 'zoom', (int) $expected->id, function() use ( $expected, $cleanup, &$snapshot ) {
                return IARF_Meeting_Resource_Lock::run( 'activity', (int) $expected->id, function() use ( $expected, $cleanup, &$snapshot ) {
                    $deleted = ( new IARF_Meeting_Deletion_Store() )->delete( $expected );
                    if ( is_wp_error( $deleted ) ) return $deleted;
                    $snapshot = $deleted;
                    $meeting = $deleted['meeting'];

                    $failed = [];
                    foreach ( self::STAGES as $stage ) {
                        try {
                            $cleaned = $cleanup[$stage]( $meeting );
                        } catch ( Throwable $throwable ) {
                            $cleaned = false;
                        }
                        if ( true !== $cleaned ) $failed[] = $stage;
                    }
                    // The artefact files are kept until every step has succeeded, so reconciliation can still reach them.
                    if ( $failed ) return $this->cleanup_error( $deleted, $failed );

                    foreach ( $deleted['artifacts'] as $artifact ) {
                        try {
                            $cleaned = ( new IARF_Meeting_Artifact_Command_Service() )->cleanup_deleted( $artifact, 'meeting_deleted' );
                        } catch ( Throwable $throwable ) {
                            return $this->cleanup_error( $deleted, [ 'artifacts' ] );
                        }
                        if ( true !== $cleaned ) return $this->cleanup_error( $deleted, [ 'artifacts' ] );
                    }
                    try {
                        IARF_Meeting_Artifact_Media_Service::remove_empty_local_meeting_dir( (int) $meeting->group_id, (int) $meeting->id );
                    } catch ( Throwable $throwable ) {
                        return $this->cleanup_error( $deleted, [ 'local_directory' ] );
                    }
                    return [ 'success' => true ];
                } );
            } );
        } );

        // A resource-lock release can fail after the committed deletion or a
        // cleanup callback. Preserve that outcome instead of claiming the row
        // still exists or suggesting another destructive request.
        if ( is_wp_error( $result ) && is_array( $snapshot ) ) {
            if ( 'meeting_deletion_cleanup_failed' === $result->get_error_code() ) return $result;
            return $this->cleanup_error( $snapshot, [ 'resource_lock' ] );
        }
        return $result;
    }

    /** @param string[] $stages The steps that failed, in run order; the first one is the reconciliation stage. */
    private function cleanup_error( array $snapshot, array $stages ) {
        $meeting = $snapshot['meeting'];
        $data = [
            'status' => 503,
            'retryable' => false,
            'primary_deleted' => true,
            'reconciliation_required' => true,
            'reconciliation_stage' => (string) $stages[0],
            'meeting_id' => (int) $meeting->id,
            'group_id' => (int) $meeting->group_id,
            'artifact_ids' => array_map( static function( $artifact ) { return (int) $artifact->id; }, $snapshot['artifacts'] ),
        ];
        // A step that succeeded has removed its resource, so only the ids of failed steps are reported.
        foreach ( [ 'poll' => 'scheduling_poll_id', 'calendar' => 'calendar_event_id', 'activity' => 'activity_id' ] as $stage => $field ) {
            if ( in_array( $stage, $stages, true ) && (int) ( $meeting->{$field} ?? 0 ) > 0 ) $data[$field] = (int) $meeting->{$field};
        }
        $folder_id = $meeting->gdrive_folder_id ?? '';
        if ( in_array( 'folder', $stages, true ) && is_string( $folder_id ) && preg_match( '/^[A-Za-z0-9_-]{1,255}$/D', $folder_id ) ) $data['gdrive_folder_id'] = $folder_id;
        $zoom_id = is_scalar( $meeting->zoom_meeting_id ?? null ) ? (string) $meeting->zoom_meeting_id : '';
        if ( in_array( 'zoom', $stages, true ) && ! empty( $meeting->zoom_created ) && preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $zoom_id ) ) $data['zoom_meeting_id'] = $zoom_id;

        return new WP_Error( 'meeting_deletion_cleanup_failed', __( 'The meeting was deleted, but cleanup needs attention.', 'iarf-network' ), $data );
    }
}
