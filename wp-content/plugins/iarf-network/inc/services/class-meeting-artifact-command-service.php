<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-group-documents-access.php';

require_once __DIR__ . '/class-meeting-artifact-command-store.php';
require_once __DIR__ . '/class-meeting-artifact-read-store.php';
require_once __DIR__ . '/class-meeting-artifact-media-service.php';
require_once __DIR__ . '/class-meeting-read-store.php';
require_once __DIR__ . '/class-meeting-resource-lock.php';

/** Artifact provider and lifecycle commands for a previously scoped meeting. */
final class IARF_Meeting_Artifact_Command_Service {
    /** Create a Drive-backed or external-link artifact. */
    public function create( $meeting, $params ) {
        $scope = $this->meeting_scope( $meeting );
        if ( is_wp_error( $scope ) ) return $scope;
        [ $meeting_id, $group_id ] = $scope;
        if ( ! is_array( $params ) ) return $this->invalid_artifact_error( $meeting_id, $group_id );

        return $this->creation_lock(
            $meeting,
            $meeting_id,
            $group_id,
            [ 'gdrive_folder_id', 'local_storage_key' ],
            function ( $fresh ) use ( $params ) {
                return $this->create_locked( $fresh, $params );
            }
        );
    }

    private function create_locked( $meeting, $params ) {
        $scope = $this->meeting_scope( $meeting );
        if ( is_wp_error( $scope ) ) return $scope;
        if ( ! is_array( $params ) ) return $this->invalid_artifact_error( $scope[0], $scope[1] );
        [ $meeting_id, $group_id ] = $scope;

        $kind_value = $params['kind'] ?? 'other';
        $provider_value = $params['provider'] ?? '';
        $origin_value = $params['origin'] ?? '';
        if ( ! is_scalar( $kind_value )
            || ! is_scalar( $provider_value )
            || ! is_scalar( $origin_value ) ) {
            return $this->invalid_artifact_error( $meeting_id, $group_id );
        }
        $kind = iarf_meetings_sanitize_artifact_kind( (string) $kind_value );
        $title_value = $params['title'] ?? '';
        if ( ! is_scalar( $title_value ) ) return $this->invalid_artifact_error( $meeting_id, $group_id );
        $title = sanitize_text_field( (string) $title_value );
        $title_given = '' !== $title;
        if ( ! $title_given ) $title = ucfirst( $kind );
        $shared = rest_sanitize_boolean( $params['shared_with_calendar'] ?? false );
        $provider = sanitize_key( (string) $provider_value );
        $origin = sanitize_key( (string) $origin_value );

        if ( ! empty( $params['create_google_file'] ) ) {
            if ( empty( $meeting->gdrive_folder_id ) ) {
                return new WP_Error( 'no_meeting_folder', __( 'This meeting does not have a Google Drive folder.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $mime = ( isset( $params['google_type'] ) && $params['google_type'] === 'sheet' )
                ? 'application/vnd.google-apps.spreadsheet'
                : 'application/vnd.google-apps.document';
            $folder_id = $this->group_drive_object( $meeting->gdrive_folder_id, $group_id, $meeting_id, true );
            if ( is_wp_error( $folder_id ) ) return $folder_id;
            $file = $this->drive_call( 'create_google_file', [ $title, $mime, $folder_id, IARF_Group_Documents_Access::for_group( $group_id ) ], $meeting_id, $group_id, true );
            if ( is_wp_error( $file ) ) return $file;
            $metadata = $this->drive_metadata( $file, $meeting_id, $group_id, true );
            if ( is_wp_error( $metadata ) ) return $metadata;

            return $this->persist_new_artifact( $meeting, [
                'kind' => $kind,
                'title' => $title,
                'provider' => 'gdrive',
                'origin' => 'created_google',
                'file_id' => $metadata['id'],
                'file_name' => $metadata['name'],
                'mime_type' => $metadata['mime_type'],
                'url' => $metadata['url'],
                'shared_with_calendar' => $shared ? 1 : 0,
            ], $metadata['id'] );
        }

        if ( ! empty( $params['gdrive_file_id'] ) ) {
            $link_existing = ! empty( $params['link_existing'] );
            if ( ! $link_existing && empty( $meeting->gdrive_folder_id ) ) {
                return new WP_Error( 'no_meeting_folder', __( 'This meeting does not have a Google Drive folder.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $source_value = $params['gdrive_file_id'];
            if ( ! is_scalar( $source_value ) ) return $this->invalid_artifact_error( $meeting_id, $group_id );
            $source_id = $this->group_drive_object( sanitize_text_field( (string) $source_value ), $group_id, $meeting_id, false );
            if ( is_wp_error( $source_id ) ) return $source_id;
            if ( ! $link_existing ) {
                $folder_id = $this->group_drive_object( $meeting->gdrive_folder_id, $group_id, $meeting_id, true );
                if ( is_wp_error( $folder_id ) ) return $folder_id;
            }

            if ( ! $title_given && ! $link_existing ) {
                $source = $this->drive_call( 'get_file_metadata', [ $source_id ], $meeting_id, $group_id, false );
                if ( is_wp_error( $source ) ) return $source;
                $source_metadata = $this->drive_metadata( $source, $meeting_id, $group_id, false );
                if ( is_wp_error( $source_metadata ) ) return $source_metadata;
                if ( '' !== $source_metadata['name'] ) $title = $source_metadata['name'];
            }

            if ( ! $link_existing && ! empty( $params['create_shortcut'] ) ) {
                $shortcut = $this->drive_call( 'create_shortcut', [ $title, $source_id, $folder_id, IARF_Group_Documents_Access::for_group( $group_id ) ], $meeting_id, $group_id, true );
                if ( is_wp_error( $shortcut ) ) return $shortcut;
                $metadata = $this->drive_metadata( $shortcut, $meeting_id, $group_id, true );
                if ( is_wp_error( $metadata ) ) return $metadata;

                return $this->persist_new_artifact( $meeting, [
                    'kind' => $kind,
                    'title' => $title,
                    'provider' => 'gdrive',
                    'origin' => 'shortcut_gdrive',
                    'file_id' => $metadata['id'],
                    'file_name' => $metadata['name'],
                    'mime_type' => $metadata['mime_type'],
                    'url' => $metadata['url'],
                    'shared_with_calendar' => $shared ? 1 : 0,
                ], $metadata['id'] );
            }

            if ( $link_existing ) {
                $meta = $this->drive_call( 'get_file_metadata', [ $source_id ], $meeting_id, $group_id, false );
                if ( is_wp_error( $meta ) ) return $meta;
                $metadata = $this->drive_metadata( $meta, $meeting_id, $group_id, false );
                if ( is_wp_error( $metadata ) ) return $metadata;
                if ( 'application/vnd.google-apps.folder' === $metadata['mime_type'] ) {
                    return new WP_Error( 'invalid_gdrive_file', __( 'Select a Google Drive file, not a folder.', 'iarf-network' ), [ 'status' => 400 ] );
                }

                $final_title = ( ! empty( $params['title'] ) && $params['title'] !== ucfirst( $kind ) )
                    ? $title
                    : $metadata['name'];

                return $this->persist_new_artifact( $meeting, [
                    'kind' => $kind,
                    'title' => $final_title,
                    'provider' => 'gdrive',
                    'origin' => 'existing_gdrive',
                    'file_id' => $metadata['id'],
                    'file_name' => $metadata['name'],
                    'mime_type' => $metadata['mime_type'],
                    'url' => $metadata['url'],
                    'shared_with_calendar' => $shared ? 1 : 0,
                ], $metadata['id'] );
            }
            $copied = $this->drive_call( 'copy_file', [ $source_id, $title, $folder_id, IARF_Group_Documents_Access::for_group( $group_id ) ], $meeting_id, $group_id, true );
            if ( is_wp_error( $copied ) ) return $copied;
            $metadata = $this->drive_metadata( $copied, $meeting_id, $group_id, true );
            if ( is_wp_error( $metadata ) ) return $metadata;

            return $this->persist_new_artifact( $meeting, [
                'kind' => $kind,
                'title' => $title,
                'provider' => 'gdrive',
                'origin' => 'selected_gdrive',
                'file_id' => $metadata['id'],
                'file_name' => $metadata['name'],
                'mime_type' => $metadata['mime_type'],
                'url' => $metadata['url'],
                'shared_with_calendar' => $shared ? 1 : 0,
            ], $metadata['id'] );
        }

        if ( 'external' === $provider || ! empty( $params['url'] ) ) {
            $url_value = $params['url'] ?? '';
            if ( ! is_scalar( $url_value ) ) return $this->invalid_artifact_error( $meeting_id, $group_id );
            $url = esc_url_raw( (string) $url_value );
            if ( ! $url ) return new WP_Error( 'invalid_artifact_url', __( 'A valid external URL is required.', 'iarf-network' ), [ 'status' => 400 ] );

            return $this->persist_new_artifact( $meeting, [
                'kind' => $kind,
                'title' => $title,
                'provider' => 'external',
                'origin' => $origin ?: 'external_link',
                'url' => $url,
                'shared_with_calendar' => $shared ? 1 : 0,
            ] );
        }

        return new WP_Error( 'invalid_artifact', __( 'Select a valid artifact source.', 'iarf-network' ), [ 'status' => 400 ] );
    }

    /** Store an upload and finish local media registration before queueing work. */
    public function upload( $meeting, $files, $params = [] ) {
        $scope = $this->meeting_scope( $meeting );
        if ( is_wp_error( $scope ) ) return $scope;
        [ $meeting_id, $group_id ] = $scope;
        if ( ! is_array( $files ) || empty( $files['file'] ) ) return new WP_Error( 'no_file', __( 'No file provided.', 'iarf-network' ), [ 'status' => 400 ] );
        if ( ! is_array( $params ) ) return $this->invalid_artifact_error( $meeting_id, $group_id );
        $file = $files['file'];
        if ( ! is_array( $file ) || ! is_string( $file['name'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) ) {
            return new WP_Error( 'upload_missing', __( 'Uploaded file is missing.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        return $this->creation_lock(
            $meeting,
            $meeting_id,
            $group_id,
            [ 'gdrive_folder_id', 'local_storage_key' ],
            function ( $fresh ) use ( $files, $params ) {
                return $this->upload_locked( $fresh, $files, $params );
            }
        );
    }

    private function upload_locked( $meeting, $files, $params = [] ) {
        $scope = $this->meeting_scope( $meeting );
        if ( is_wp_error( $scope ) ) return $scope;
        [ $meeting_id, $group_id ] = $scope;
        if ( ! is_array( $files ) || empty( $files['file'] ) ) return new WP_Error( 'no_file', __( 'No file provided.', 'iarf-network' ), [ 'status' => 400 ] );
        if ( ! is_array( $params ) ) return $this->invalid_artifact_error( $meeting_id, $group_id );

        $file = $files['file'];
        if ( ! is_array( $file ) || ! is_string( $file['name'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) ) {
            return new WP_Error( 'upload_missing', __( 'Uploaded file is missing.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $kind_value = $params['kind'] ?? 'other';
        if ( ! is_scalar( $kind_value ) ) return $this->invalid_artifact_error( $meeting_id, $group_id );
        $kind = iarf_meetings_sanitize_artifact_kind( (string) $kind_value );
        $title_value = $params['title'] ?? $file['name'];
        if ( ! is_scalar( $title_value ) ) return $this->invalid_artifact_error( $meeting_id, $group_id );
        $title = sanitize_text_field( (string) $title_value );
        if ( '' === $title ) $title = sanitize_text_field( (string) $file['name'] );
        $shared = rest_sanitize_boolean( $params['shared_with_calendar'] ?? false );
        $provider_value = $params['provider'] ?? '';
        $storage_value = $params['storage_provider'] ?? '';
        if ( ! is_scalar( $provider_value ) || ! is_scalar( $storage_value ) ) {
            return $this->invalid_artifact_error( $meeting_id, $group_id );
        }
        $force_local = 'local' === sanitize_key( (string) $provider_value ) || 'local' === sanitize_key( (string) $storage_value );

        if ( ! $force_local && ! empty( $meeting->gdrive_folder_id ) ) {
            $folder_id = $this->group_drive_object( $meeting->gdrive_folder_id, $group_id, $meeting_id, true );
            if ( is_wp_error( $folder_id ) ) return $folder_id;
            $uploaded = $this->drive_call( 'upload_file', [ $file, $folder_id ], $meeting_id, $group_id, true );
            if ( is_wp_error( $uploaded ) ) return $uploaded;
            $metadata = $this->drive_metadata( $uploaded, $meeting_id, $group_id, true );
            if ( is_wp_error( $metadata ) ) return $metadata;
            return $this->persist_new_artifact( $meeting, [
                'kind' => $kind,
                'title' => $title,
                'provider' => 'gdrive',
                'origin' => 'uploaded_gdrive',
                'file_id' => $metadata['id'],
                'file_name' => $metadata['name'],
                'mime_type' => $metadata['mime_type'],
                'url' => $metadata['url'],
                'shared_with_calendar' => $shared ? 1 : 0,
            ], $metadata['id'] );
        }

        try {
            $local = IARF_Meeting_Artifact_Media_Service::store_local_upload( $meeting, $file );
        } catch ( Throwable $throwable ) {
            return $this->upload_failure_error( $meeting_id, $group_id );
        }
        if ( is_wp_error( $local ) ) return $local;
        if ( ! is_array( $local ) || ! is_string( $local['path'] ?? null ) || '' === $local['path']
            || ! is_string( $local['file_name'] ?? null ) || ! is_string( $local['mime_type'] ?? null )
            || null === self::nonnegative_integer_value( $local['size'] ?? null ) ) {
            return $this->upload_failure_error( $meeting_id, $group_id );
        }

        $artifact = $this->persist_new_artifact( $meeting, [
            'kind' => $kind,
            'title' => $title,
            'provider' => 'local',
            'origin' => 'uploaded_local',
            'file_name' => $local['file_name'],
            'mime_type' => $local['mime_type'],
            'path' => $local['path'],
            'size' => self::nonnegative_integer_value( $local['size'] ),
            'shared_with_calendar' => $shared ? 1 : 0,
        ] );
        if ( is_wp_error( $artifact ) ) return $artifact;

        try {
            $registered = IARF_Meeting_Artifact_Media_Service::register_local_artifact( (int) $artifact->id, true );
        } catch ( Throwable $throwable ) {
            return $this->media_failure_error( $artifact, $meeting_id, $group_id );
        }
        if ( is_wp_error( $registered ) || ! $this->media_object_is_ready( $registered ) ) {
            return $this->media_failure_error( $artifact, $meeting_id, $group_id );
        }

        $artifact_id = (int) $artifact->id;
        $artifact = $this->read_canonical_artifact( $artifact_id, $meeting_id, $group_id, 'artifact_media' );
        if ( is_wp_error( $artifact ) || ! is_string( $artifact->media_object_uuid ?? null ) || '' === $artifact->media_object_uuid
            || $artifact->media_object_uuid !== ( $registered['uuid'] ?? null ) ) {
            return $this->media_failure_error( is_wp_error( $artifact ) ? null : $artifact, $meeting_id, $group_id, $artifact_id );
        }

        try {
            IARF_Meeting_Artifact_Media_Service::queue_local_image_artifact( (int) $artifact->id, 'meeting_artifact_uploaded', true );
        } catch ( Throwable $throwable ) {
            // Queueing is best effort after canonical registration has succeeded.
        }

        return $this->read_canonical_artifact( (int) $artifact->id, $meeting_id, $group_id, 'artifact_media' );
    }

    /** Update editable artifact metadata through the checked command store. */
    public function update( $expected, $params ) {
        $scope = $this->artifact_scope( $expected );
        if ( is_wp_error( $scope ) ) return $scope;
        [ $artifact_id, $meeting_id, $group_id ] = $scope;
        if ( ! is_array( $params ) ) return $this->invalid_artifact_error( $meeting_id, $group_id, $artifact_id );

        $data = [ 'updated_at' => current_time( 'mysql', true ) ];
        if ( array_key_exists( 'title', $params ) ) {
            if ( ! is_scalar( $params['title'] ) && null !== $params['title'] ) return $this->invalid_artifact_error( $meeting_id, $group_id, $artifact_id );
            $data['title'] = sanitize_text_field( (string) $params['title'] );
        }
        if ( array_key_exists( 'kind', $params ) ) {
            if ( ! is_scalar( $params['kind'] ) && null !== $params['kind'] ) return $this->invalid_artifact_error( $meeting_id, $group_id, $artifact_id );
            $data['kind'] = iarf_meetings_sanitize_artifact_kind( (string) $params['kind'] );
        }
        if ( array_key_exists( 'shared_with_calendar', $params ) ) {
            if ( ! is_scalar( $params['shared_with_calendar'] ) && null !== $params['shared_with_calendar'] ) return $this->invalid_artifact_error( $meeting_id, $group_id, $artifact_id );
            $data['shared_with_calendar'] = rest_sanitize_boolean( $params['shared_with_calendar'] ) ? 1 : 0;
        }
        if ( array_key_exists( 'sort_order', $params ) ) {
            if ( ! is_scalar( $params['sort_order'] ) && null !== $params['sort_order'] ) return $this->invalid_artifact_error( $meeting_id, $group_id, $artifact_id );
            $data['sort_order'] = (int) $params['sort_order'];
        }

        return ( new IARF_Meeting_Artifact_Command_Store() )->save( $expected, $data );
    }

    /** Delete the canonical reference before best-effort media cleanup. */
    public function delete( $expected, $reason = 'artifact_deleted' ) {
        $scope = $this->artifact_scope( $expected );
        if ( is_wp_error( $scope ) ) return $scope;
        [ $artifact_id, $meeting_id, $group_id ] = $scope;
        $deleted = ( new IARF_Meeting_Artifact_Command_Store() )->delete( $expected );
        if ( is_wp_error( $deleted ) ) return $deleted;

        return $this->cleanup_deleted_artifact( $expected, $reason, $artifact_id, $meeting_id, $group_id );
    }

    /** Verify global absence before cleaning resources removed by a larger transaction. */
    public function cleanup_deleted( $expected, $reason = 'artifact_deleted' ) {
        $scope = $this->artifact_scope( $expected );
        if ( is_wp_error( $scope ) ) return $scope;
        [ $artifact_id, $meeting_id, $group_id ] = $scope;
        $absent = ( new IARF_Meeting_Artifact_Command_Store() )->assert_absent( $expected );
        if ( is_wp_error( $absent ) ) return $absent;

        return $this->cleanup_deleted_artifact( $expected, $reason, $artifact_id, $meeting_id, $group_id );
    }

    private function cleanup_deleted_artifact( $expected, $reason, $artifact_id, $meeting_id, $group_id ) {
        try {
            IARF_Media_Job_Dispatcher::cancel_meeting_artifact( $artifact_id );
            $orphaned = IARF_Meeting_Artifact_Media_Service::orphan_artifact_object( $expected, $reason );
        } catch ( Throwable $throwable ) {
            return $this->cleanup_failure_error( $artifact_id, $meeting_id, $group_id );
        }
        if ( is_wp_error( $orphaned ) || true !== $orphaned ) return $this->cleanup_failure_error( $artifact_id, $meeting_id, $group_id );

        $path = ( 'local' === ( $expected->provider ?? '' ) && is_string( $expected->path ?? null ) ) ? $expected->path : '';
        try {
            if ( '' !== $path ) {
                IARF_Meeting_Artifact_Media_Service::delete_local_file_if_safe( $path );
                clearstatcache( true, $path );
                if ( file_exists( $path ) ) return $this->cleanup_failure_error( $artifact_id, $meeting_id, $group_id );
            }
            IARF_Meeting_Artifact_Media_Service::cleanup_artifact_derivative_files( $artifact_id );
        } catch ( Throwable $throwable ) {
            return $this->cleanup_failure_error( $artifact_id, $meeting_id, $group_id );
        }

        return true;
    }

    /** Create a canonical agenda artifact for the existing meeting folder. */
    public function create_agenda( $meeting_id, $group_id, $folder_id, $shared = false ) {
        $meeting_id = self::positive_integer_value( $meeting_id );
        $group_id = self::positive_integer_value( $group_id );
        if ( null === $meeting_id || null === $group_id || ! is_string( $folder_id ) || '' === $folder_id ) {
            return $this->invalid_artifact_error( $meeting_id, $group_id );
        }

        $expected = (object) [
            'id' => $meeting_id,
            'group_id' => $group_id,
            'gdrive_folder_id' => $folder_id,
        ];
        return $this->creation_lock(
            $expected,
            $meeting_id,
            $group_id,
            [ 'gdrive_folder_id' ],
            function ( $fresh ) use ( $folder_id, $shared ) {
                return $this->create_agenda_locked( $fresh, $folder_id, $shared );
            }
        );
    }

    private function create_agenda_locked( $meeting, $folder_id, $shared ) {
        $meeting_id = self::positive_integer_value( $meeting->id ?? null );
        $group_id = self::positive_integer_value( $meeting->group_id ?? null );
        if ( null === $meeting_id || null === $group_id ) return $this->invalid_artifact_error( $meeting_id, $group_id );

        $file = $this->drive_call( 'create_google_file', [ 'Agenda', 'application/vnd.google-apps.document', $folder_id, IARF_Group_Documents_Access::for_group( $group_id ) ], $meeting_id, $group_id, true );
        if ( is_wp_error( $file ) ) return $file;
        $metadata = $this->drive_metadata( $file, $meeting_id, $group_id, true );
        if ( is_wp_error( $metadata ) ) return $metadata;
        $data = [
            'meeting_id' => $meeting_id,
            'group_id' => $group_id,
            'kind' => 'agenda',
            'title' => 'Agenda',
            'provider' => 'gdrive',
            'origin' => 'created_google',
            'file_id' => $metadata['id'],
            'file_name' => $metadata['name'],
            'mime_type' => $metadata['mime_type'],
            'url' => $metadata['url'],
            'shared_with_calendar' => $shared ? 1 : 0,
            'sort_order' => 10,
            'created_by' => get_current_user_id(),
            'created_at' => current_time( 'mysql', true ),
            'updated_at' => current_time( 'mysql', true ),
        ];
        $artifact = ( new IARF_Meeting_Artifact_Command_Store() )->create( $data );
        if ( is_wp_error( $artifact ) ) return $this->store_failure( $artifact, $meeting_id, $group_id, null, $metadata['id'], 'artifact_reference' );
        return $artifact;
    }

    private function creation_lock( $expected, $meeting_id, $group_id, array $resource_fields, callable $callback ) {
        $callback_result = null;
        try {
            $result = IARF_Meeting_Resource_Lock::run(
                'calendar',
                $meeting_id,
                function () use ( $expected, $meeting_id, $group_id, $resource_fields, $callback, &$callback_result ) {
                    $fresh = $this->read_creation_parent( $meeting_id, $group_id );
                    if ( is_wp_error( $fresh ) ) {
                        $callback_result = $fresh;
                        return $fresh;
                    }

                    $context = $this->validate_creation_context( $expected, $fresh, $meeting_id, $group_id, $resource_fields );
                    if ( is_wp_error( $context ) ) {
                        $callback_result = $context;
                        return $context;
                    }

                    $callback_result = $callback( $fresh );
                    return $callback_result;
                }
            );
        } catch ( Throwable $throwable ) {
            return $this->creation_failed_error( $meeting_id, $group_id );
        }

        if ( ! is_wp_error( $result ) ) return $result;

        $data = $result->get_error_data();
        if (
            is_array( $data )
            && ! empty( $data['resource_lock_release_failed'] )
            && $this->is_verified_artifact_result( $callback_result, $meeting_id, $group_id )
        ) {
            return $this->creation_incomplete_error( $callback_result, $meeting_id, $group_id );
        }

        return $this->error_with_scope( $result, $meeting_id, $group_id );
    }

    private function read_creation_parent( $meeting_id, $group_id ) {
        global $wpdb;
        $wpdb->last_error = '';
        try {
            $meeting = ( new IARF_Meeting_Read_Store() )->find( $meeting_id );
        } catch ( Throwable $throwable ) {
            return $this->parent_read_failed_error( $meeting_id, $group_id );
        }

        if ( ! empty( $wpdb->last_error ) ) return $this->parent_read_failed_error( $meeting_id, $group_id );
        if ( is_wp_error( $meeting ) ) {
            if ( 'meeting_not_found' === $meeting->get_error_code() ) {
                $data = $meeting->get_error_data();
                if ( ! is_array( $data ) ) $data = [];
                $data['status'] = 404;
                $this->add_ids( $data, $meeting_id, $group_id );
                return new WP_Error( 'meeting_not_found', $meeting->get_error_message(), $data );
            }
            return $this->parent_read_failed_error( $meeting_id, $group_id );
        }
        if ( ! is_object( $meeting ) ) return $this->parent_read_failed_error( $meeting_id, $group_id );
        return $meeting;
    }

    private function validate_creation_context( $expected, $fresh, $meeting_id, $group_id, array $resource_fields ) {
        if ( ! is_object( $expected ) || ! is_object( $fresh ) ) {
            return $this->context_changed_error( $meeting_id, $group_id );
        }

        $fresh_id = self::positive_integer_value( $fresh->id ?? null );
        $fresh_group_id = self::positive_integer_value( $fresh->group_id ?? null );
        if ( $fresh_id !== $meeting_id || $fresh_group_id !== $group_id ) {
            return $this->context_changed_error( $meeting_id, $group_id );
        }

        foreach ( $resource_fields as $field ) {
            $expected_value = property_exists( $expected, $field ) ? $expected->{$field} : null;
            $fresh_value = property_exists( $fresh, $field ) ? $fresh->{$field} : null;
            if (
                ( null !== $expected_value && ! is_string( $expected_value ) )
                || ( null !== $fresh_value && ! is_string( $fresh_value ) )
                || $expected_value !== $fresh_value
            ) {
                return $this->context_changed_error( $meeting_id, $group_id );
            }
        }

        return true;
    }

    private function is_verified_artifact_result( $artifact, $meeting_id, $group_id ) {
        return is_object( $artifact )
            && self::positive_integer_value( $artifact->id ?? null ) !== null
            && self::positive_integer_value( $artifact->meeting_id ?? null ) === $meeting_id
            && self::positive_integer_value( $artifact->group_id ?? null ) === $group_id;
    }

    private function error_with_scope( WP_Error $error, $meeting_id, $group_id ) {
        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) return $error;
        $this->add_ids( $data, $meeting_id, $group_id );
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }

    private function parent_read_failed_error( $meeting_id, $group_id ) {
        $data = [ 'status' => 503, 'retryable' => true ];
        $this->add_ids( $data, $meeting_id, $group_id );
        return new WP_Error( 'meeting_artifact_parent_read_failed', __( 'Could not load the meeting for this artifact.', 'iarf-network' ), $data );
    }

    private function context_changed_error( $meeting_id, $group_id ) {
        $data = [ 'status' => 409, 'retryable' => true ];
        $this->add_ids( $data, $meeting_id, $group_id );
        return new WP_Error( 'meeting_artifact_context_changed', __( 'The meeting storage changed. Reload the meeting before adding an artifact.', 'iarf-network' ), $data );
    }

    private function creation_failed_error( $meeting_id, $group_id ) {
        $data = [
            'status' => 503,
            'retryable' => false,
            'reconciliation_required' => true,
            'reconciliation_stage' => 'artifact_command',
        ];
        $this->add_ids( $data, $meeting_id, $group_id );
        return new WP_Error( 'meeting_artifact_creation_failed', __( 'Could not safely finish the meeting artifact operation.', 'iarf-network' ), $data );
    }

    private function creation_incomplete_error( $artifact, $meeting_id, $group_id ) {
        $artifact_id = self::positive_integer_value( $artifact->id ?? null );
        $data = [
            'status' => 503,
            'retryable' => false,
            'reconciliation_required' => true,
            'reconciliation_stage' => 'artifact_resource_lock',
            'resource_lock_release_failed' => true,
            'artifact_saved' => true,
        ];
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        $file_id = self::validated_drive_file_id( $artifact->file_id ?? null );
        if ( null !== $file_id ) $data['file_id'] = $file_id;
        return new WP_Error( 'meeting_artifact_creation_incomplete', __( 'The artifact was saved, but the operation could not be confirmed.', 'iarf-network' ), $data );
    }

    private function persist_new_artifact( $meeting, array $fields, $file_id = null ) {
        $scope = $this->meeting_scope( $meeting );
        if ( is_wp_error( $scope ) ) return $scope;
        [ $meeting_id, $group_id ] = $scope;
        $data = $fields + [
            'meeting_id' => $meeting_id,
            'group_id' => $group_id,
            'created_by' => get_current_user_id(),
            'created_at' => current_time( 'mysql', true ),
            'updated_at' => current_time( 'mysql', true ),
        ];
        $artifact = ( new IARF_Meeting_Artifact_Command_Store() )->create( $data );
        if ( is_wp_error( $artifact ) ) return $this->store_failure( $artifact, $meeting_id, $group_id, null, $file_id, 'artifact_reference' );
        return $artifact;
    }

    /**
     * The Drive object a write may use for this group, or a refusal. Each Drive
     * ID that reaches a write passes through here, so one rule covers them all.
     */
    private function group_drive_object( $object_id, $group_id, $meeting_id, $allow_root ) {
        try {
            $drive = new IARF_GDrive_Service();
            return $drive->resolve_meeting_object( (string) $object_id, $group_id, $allow_root );
        } catch ( Throwable $throwable ) {
            return $this->provider_failure_error( $meeting_id, $group_id, false );
        }
    }

    private function drive_call( $method, array $args, $meeting_id, $group_id, $may_have_created ) {
        try {
            $drive = new IARF_GDrive_Service();
            if ( ! method_exists( $drive, $method ) ) {
                if ( 'create_shortcut' === $method ) return new WP_Error( 'shortcut_unavailable', __( 'Google Drive shortcut is not available.', 'iarf-network' ), [ 'status' => 500 ] );
                if ( 'copy_file' === $method ) return new WP_Error( 'copy_unavailable', __( 'Google Drive copy is not available.', 'iarf-network' ), [ 'status' => 500 ] );
                return $this->provider_failure_error( $meeting_id, $group_id, false );
            }
            $result = $drive->{$method}( ...$args );
        } catch ( Throwable $throwable ) {
            return $this->provider_failure_error( $meeting_id, $group_id, $may_have_created );
        }
        if ( is_wp_error( $result ) ) return $this->provider_failure_error( $meeting_id, $group_id, $may_have_created );
        return $result;
    }

    private function drive_metadata( $file, $meeting_id, $group_id, $may_have_created ) {
        $known_file_id = is_object( $file ) ? self::validated_drive_file_id( $file->id ?? null ) : null;
        if ( null === $known_file_id || ! isset( $file->id, $file->name, $file->mimeType )
            || ! is_string( $file->id ) || '' === $file->id || ! is_string( $file->name ) || ! is_string( $file->mimeType ) ) {
            return $this->provider_failure_error( $meeting_id, $group_id, $may_have_created, $known_file_id );
        }
        $url = isset( $file->webViewLink ) ? $file->webViewLink : '';
        if ( ! is_string( $url ) ) return $this->provider_failure_error( $meeting_id, $group_id, $may_have_created, $known_file_id );
        return [ 'id' => $file->id, 'name' => $file->name, 'mime_type' => $file->mimeType, 'url' => $url ];
    }

    private function read_canonical_artifact( $artifact_id, $meeting_id, $group_id, $stage ) {
        try {
            $artifact = ( new IARF_Meeting_Artifact_Read_Store() )->find( $artifact_id, $meeting_id, $group_id );
        } catch ( Throwable $throwable ) {
            return $this->media_failure_error( null, $meeting_id, $group_id, $artifact_id, $stage );
        }
        if ( is_wp_error( $artifact ) || ! is_object( $artifact )
            || self::positive_integer_value( $artifact->id ?? null ) !== $artifact_id
            || self::positive_integer_value( $artifact->meeting_id ?? null ) !== $meeting_id
            || self::positive_integer_value( $artifact->group_id ?? null ) !== $group_id ) {
            return $this->media_failure_error( null, $meeting_id, $group_id, $artifact_id, $stage );
        }
        return $artifact;
    }

    private function media_object_is_ready( $object ) {
        return is_array( $object ) && self::positive_integer_value( $object['id'] ?? null ) !== null
            && is_string( $object['uuid'] ?? null ) && '' !== $object['uuid']
            && 'ready' === ( $object['state'] ?? '' );
    }

    private function provider_failure_error( $meeting_id, $group_id, $may_have_created, $file_id = null ) {
        $data = [ 'status' => 503, 'retryable' => ! $may_have_created ];
        if ( $may_have_created ) {
            $data['reconciliation_required'] = true;
            $data['reconciliation_stage'] = 'artifact_provider';
        }
        $this->add_ids( $data, $meeting_id, $group_id );
        $file_id = self::validated_drive_file_id( $file_id );
        if ( null !== $file_id ) $data['file_id'] = $file_id;
        return new WP_Error( 'meeting_artifact_provider_failed', __( 'Could not prepare the meeting artifact.', 'iarf-network' ), $data );
    }

    private function upload_failure_error( $meeting_id, $group_id ) {
        $data = [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true, 'reconciliation_stage' => 'artifact_media' ];
        $this->add_ids( $data, $meeting_id, $group_id );
        return new WP_Error( 'meeting_artifact_upload_failed', __( 'Could not safely store the meeting artifact upload.', 'iarf-network' ), $data );
    }

    private function media_failure_error( $artifact, $meeting_id, $group_id, $artifact_id = null, $stage = 'artifact_media' ) {
        if ( null === $artifact_id && is_object( $artifact ) ) $artifact_id = self::positive_integer_value( $artifact->id ?? null );
        $data = [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true, 'reconciliation_stage' => $stage ];
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_media_failed', __( 'The meeting artifact was saved, but its media registration could not be verified.', 'iarf-network' ), $data );
    }

    private function cleanup_failure_error( $artifact_id, $meeting_id, $group_id ) {
        $data = [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true, 'reconciliation_stage' => 'artifact_cleanup', 'primary_deleted' => true ];
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_cleanup_failed', __( 'The artifact was deleted, but its associated storage could not be fully cleaned up.', 'iarf-network' ), $data );
    }

    private function store_failure( WP_Error $error, $meeting_id, $group_id, $artifact_id = null, $file_id = null, $stage = 'artifact_reference' ) {
        $source_data = $error->get_error_data();
        $data = is_array( $source_data ) ? $source_data : [];
        $data['status'] = isset( $data['status'] ) && is_int( $data['status'] ) && $data['status'] >= 400 && $data['status'] <= 599 ? $data['status'] : 503;
        $data['retryable'] = false;
        $data['reconciliation_required'] = true;
        $data['reconciliation_stage'] = $stage;
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        $file_id = self::validated_drive_file_id( $file_id );
        if ( null !== $file_id ) $data['file_id'] = $file_id;
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }

    private function meeting_scope( $meeting ) {
        if ( ! is_object( $meeting ) ) return $this->invalid_artifact_error( null, null );
        $meeting_id = self::positive_integer_value( $meeting->id ?? null );
        $group_id = self::positive_integer_value( $meeting->group_id ?? null );
        if ( null === $meeting_id || null === $group_id ) return $this->invalid_artifact_error( $meeting_id, $group_id );
        return [ $meeting_id, $group_id ];
    }

    private function artifact_scope( $artifact ) {
        if ( ! is_object( $artifact ) ) return $this->invalid_artifact_error( null, null );
        $artifact_id = self::positive_integer_value( $artifact->id ?? null );
        $meeting_id = self::positive_integer_value( $artifact->meeting_id ?? null );
        $group_id = self::positive_integer_value( $artifact->group_id ?? null );
        if ( null === $artifact_id || null === $meeting_id || null === $group_id ) return $this->invalid_artifact_error( $meeting_id, $group_id, $artifact_id );
        return [ $artifact_id, $meeting_id, $group_id ];
    }

    private function invalid_artifact_error( $meeting_id, $group_id, $artifact_id = null ) {
        $data = [ 'status' => 400, 'retryable' => false ];
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_invalid', __( 'The meeting artifact data is invalid.', 'iarf-network' ), $data );
    }

    private function add_ids( array &$data, $meeting_id, $group_id, $artifact_id = null ) {
        if ( null !== $meeting_id && $meeting_id > 0 ) $data['meeting_id'] = (int) $meeting_id;
        if ( null !== $group_id && $group_id > 0 ) $data['group_id'] = (int) $group_id;
        if ( null !== $artifact_id && $artifact_id > 0 ) $data['artifact_id'] = (int) $artifact_id;
    }

    private static function integer_value( $value ) {
        if ( is_int( $value ) ) return $value;
        if ( ! is_string( $value ) || ! preg_match( '/^-?[0-9]+$/D', $value ) ) return null;
        $negative = '-' === $value[0];
        $digits = $negative ? substr( $value, 1 ) : $value;
        $digits = ltrim( $digits, '0' );
        if ( '' === $digits ) return 0;
        $limit = (string) PHP_INT_MAX;
        if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) return null;
        $integer = (int) $digits;
        return $negative ? -$integer : $integer;
    }

    private static function positive_integer_value( $value ) {
        $integer = self::integer_value( $value );
        return null !== $integer && $integer > 0 ? $integer : null;
    }

    private static function nonnegative_integer_value( $value ) {
        $integer = self::integer_value( $value );
        return null !== $integer && $integer >= 0 ? $integer : null;
    }

    private static function validated_drive_file_id( $value ) {
        return is_string( $value ) && preg_match( '/^[A-Za-z0-9_-]{1,255}$/D', $value ) ? $value : null;
    }
}
