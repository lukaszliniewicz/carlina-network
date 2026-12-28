<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-group-documents-access.php';
require_once __DIR__ . '/class-meeting-zoom-service.php';

/** Provider-only preparation: no canonical meeting rows, hooks, or transactions. */
final class IARF_Meeting_Creation_Resources {
    public function prepare( array $operation, callable $effect ) {
        $plan = $operation['plan'];
        $payload = $plan['effective_payload'];
        $resolved = $plan['resolved'];
        // Every Drive ID is resolved before anything is created, so a refusal leaves nothing behind.
        $references = $this->resolve_drive_references( $resolved, $payload );
        if ( is_wp_error( $references ) ) return $references;
        $op_id = $operation['operation_id'];
        $zoom = [ 'zoom_meeting_id' => '', 'zoom_join_url' => esc_url_raw( $payload['zoom_join_url'] ?? '' ), 'zoom_start_url' => '', 'zoom_passcode' => sanitize_text_field( $payload['zoom_passcode'] ?? '' ), 'zoom_created' => 0 ];
        if ( ! empty( $resolved['zoom_requested'] ) ) {
            $zoom = $effect( 'zoom', static function() use ( $payload, $op_id ) {
                return ( new IARF_Meeting_Zoom_Service() )->create_for_command( $payload['title'], $payload['start_at'], $payload['duration_minutes'], $payload['timezone'], 'meeting-creation-' . $op_id );
            } );
            if ( is_wp_error( $zoom ) ) return $zoom;
        }
        $storage = [ 'storage_provider' => $resolved['storage_provider'] ];
        $artifacts = [];
        $gdrive = $references['drive'];
        // Meeting material follows the group's Documents setting, as every file in the group's folders does.
        $open_to = IARF_Group_Documents_Access::for_group( (int) $resolved['group_id'] );
        if ( 'gdrive' === $resolved['storage_provider'] ) {
            $resolved['gdrive_parent_id'] = $references['parent_id'];
            $parent_id = $resolved['gdrive_parent_id'];
            foreach ( [ 'Meetings', substr( $payload['start_at'] ?? $operation['created_at'], 0, 4 ) ] as $index => $folder_name ) {
                $folder = $effect( 'drive_hierarchy_' . $index, function() use ( $gdrive, $folder_name, $parent_id ) { return $this->metadata( $gdrive->create_folder( $folder_name, $parent_id ) ); } );
                if ( is_wp_error( $folder ) ) return $folder;
                $parent_id = $folder['id'];
            }
            $folder_name = substr( $payload['start_at'] ?? $operation['created_at'], 0, 10 ) . ' ' . $payload['title'] . ' [' . $op_id . ']';
            $folder = $effect( 'drive_folder', function() use ( $gdrive, $folder_name, $parent_id ) { return $this->metadata( $gdrive->create_unique_folder( $folder_name, $parent_id ) ); } );
            if ( is_wp_error( $folder ) ) return $folder;
            $storage += [ 'gdrive_parent_id' => $resolved['gdrive_parent_id'], 'gdrive_folder_id' => $folder['id'], 'gdrive_folder_name' => $folder['name'] ];
            if ( ! empty( $payload['create_agenda'] ) ) {
                $agenda = $effect( 'agenda', function() use ( $gdrive, $folder, $open_to ) { return $this->metadata( $gdrive->create_google_file( 'Agenda', 'application/vnd.google-apps.document', $folder['id'], $open_to ) ); } );
                if ( is_wp_error( $agenda ) ) return $agenda;
                $shared = in_array( 'agenda', $resolved['type']['default_shared_artifacts'] ?? [], true );
                $artifacts[] = $this->artifact_data( [ 'kind' => 'agenda', 'title' => 'Agenda', 'shared_with_calendar' => $shared ], $agenda, 'created_google' );
            }
        }
        foreach ( $payload['artifacts'] ?? [] as $index => $artifact ) {
            $kind = $artifact['kind'] ?? 'other';
            $artifact += [ 'shared_with_calendar' => in_array( $kind, $resolved['type']['default_shared_artifacts'] ?? [], true ) ];
            $title = $artifact['title'] ?? ucfirst( $kind );
            $origin = '';
            $call = null;
            if ( ! empty( $artifact['create_google_file'] ) ) {
                $origin = 'created_google';
                $mime = 'sheet' === ( $artifact['google_type'] ?? '' ) ? 'application/vnd.google-apps.spreadsheet' : 'application/vnd.google-apps.document';
                $call = static function() use ( $gdrive, $title, $mime, $storage, $open_to ) { return $gdrive->create_google_file( $title, $mime, $storage['gdrive_folder_id'], $open_to ); };
            } elseif ( ! empty( $artifact['gdrive_file_id'] ) ) {
                if ( ! isset( $references['sources'][ $index ] ) ) return $this->attention();
                $source = $references['sources'][ $index ];
                if ( ! empty( $artifact['create_shortcut'] ) ) {
                    $origin = 'shortcut_gdrive';
                    $call = static function() use ( $gdrive, $title, $source, $storage, $open_to ) { return $gdrive->create_shortcut( $title, $source, $storage['gdrive_folder_id'], $open_to ); };
                } elseif ( ! empty( $artifact['link_existing'] ) ) {
                    $origin = 'existing_gdrive';
                    $call = static function() use ( $gdrive, $source ) { return $gdrive->get_file_metadata( $source ); };
                } else {
                    $origin = 'selected_gdrive';
                    $call = static function() use ( $gdrive, $title, $source, $storage, $open_to ) { return $gdrive->copy_file( $source, $title, $storage['gdrive_folder_id'], $open_to ); };
                }
            }
            if ( $call ) {
                $metadata = $effect( 'artifact_' . $index, function() use ( $call ) { return $this->metadata( $call() ); } );
                if ( is_wp_error( $metadata ) ) return $metadata;
                if ( 'application/vnd.google-apps.folder' === $metadata['mime_type'] ) return $this->attention();
                $artifacts[] = $this->artifact_data( $artifact, $metadata, $origin );
            } else {
                $url = esc_url_raw( $artifact['url'] ?? '' );
                if ( '' === $url ) return $this->attention();
                $artifacts[] = [ 'kind' => $kind, 'title' => $title, 'provider' => 'external', 'origin' => $artifact['origin'] ?? 'external_link', 'url' => $url, 'shared_with_calendar' => empty( $artifact['shared_with_calendar'] ) ? 0 : 1, 'sort_order' => (int) ( $artifact['sort_order'] ?? 10 ) ];
            }
        }
        return [ 'zoom' => $zoom, 'storage' => $storage, 'artifacts' => $artifacts ];
    }

    private function artifact_data( array $artifact, array $metadata, $origin ) {
        return [ 'kind' => $artifact['kind'] ?? 'other', 'title' => $artifact['title'] ?? $metadata['name'], 'provider' => 'gdrive', 'origin' => $origin, 'file_id' => $metadata['id'], 'file_name' => $metadata['name'], 'mime_type' => $metadata['mime_type'], 'url' => $metadata['url'], 'shared_with_calendar' => empty( $artifact['shared_with_calendar'] ) ? 0 : 1, 'sort_order' => (int) ( $artifact['sort_order'] ?? 10 ) ];
    }
    private function metadata( $file ) {
        if ( is_wp_error( $file ) ) return $file;
        if ( ! is_object( $file ) || ! is_string( $file->id ?? null ) || '' === $file->id || ! is_string( $file->name ?? null ) ) return $this->attention();
        return [ 'id' => $file->id, 'name' => $file->name, 'mime_type' => (string) ( $file->mimeType ?? '' ), 'url' => (string) ( $file->webViewLink ?? ( 'https://drive.google.com/open?id=' . rawurlencode( $file->id ) ) ) ];
    }
    /**
     * The Drive IDs this publication uses, checked before anything is created. A
     * refusal is final; a Drive that did not answer is retryable.
     *
     * @return array|WP_Error
     */
    private function resolve_drive_references( array $resolved, array $payload ) {
        $wants_parent = 'gdrive' === $resolved['storage_provider'];
        $sources = [];
        foreach ( $payload['artifacts'] ?? [] as $index => $artifact ) {
            if ( empty( $artifact['create_google_file'] ) && ! empty( $artifact['gdrive_file_id'] ) ) {
                $sources[ $index ] = $artifact['gdrive_file_id'];
            }
        }
        if ( ! $wants_parent && empty( $sources ) ) return [ 'drive' => null, 'parent_id' => '', 'sources' => [] ];

        $drive = new IARF_GDrive_Service();
        if ( ! $drive->is_active() ) return $this->provider_unavailable();

        $parent = '';
        if ( $wants_parent ) {
            $parent = $drive->resolve_meeting_object( $resolved['gdrive_parent_id'], $resolved['group_id'], true );
            if ( is_wp_error( $parent ) ) return $this->drive_reference_error( $parent );
        }
        foreach ( $sources as $index => $file_id ) {
            $source = $drive->resolve_meeting_object( $file_id, $resolved['group_id'], false );
            if ( is_wp_error( $source ) ) return $this->drive_reference_error( $source );
            $sources[ $index ] = $source;
        }
        return [ 'drive' => $drive, 'parent_id' => $parent, 'sources' => $sources ];
    }

    private function drive_reference_error( WP_Error $error ) {
        return 'gdrive_unavailable' === $error->get_error_code() ? $this->provider_unavailable() : $error;
    }

    private function provider_unavailable() { return new WP_Error( 'meeting_draft_provider_unavailable', __( 'Google Drive is unavailable. Reconnect it and retry publication.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true, 'reconciliation_required' => false ] ); }
    private function attention() { return new WP_Error( 'meeting_draft_attention', __( 'Publication requires attention before it can continue.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ] ); }
}
