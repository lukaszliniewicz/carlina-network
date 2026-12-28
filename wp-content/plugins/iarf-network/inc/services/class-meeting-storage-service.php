<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-read-store.php';
require_once __DIR__ . '/class-meeting-command-store.php';
require_once __DIR__ . '/class-meeting-resource-lock.php';

/** Prepare verified local or Google Drive storage for one canonical meeting. */
final class IARF_Meeting_Storage_Service {
    private static function failure_message(): string {
        return __( 'The meeting storage could not be prepared. Reconcile this meeting before retrying.', 'iarf-network' );
    }

    /**
     * Prepare storage and return the verified canonical meeting row.
     *
     * @return object|WP_Error
     */
    public function setup( $group, $meeting_id, array $params, array $shared_defaults, callable $create_agenda ) {
        $group_id = is_object( $group ) ? self::positive_integer_value( $group->id ?? null ) : null;
        $meeting_id = self::positive_integer_value( $meeting_id );
        if ( null === $group_id || null === $meeting_id ) {
            return $this->storage_failed_error( $meeting_id, $group_id );
        }

        $meeting = $this->read_meeting( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;

        $requested_provider = sanitize_key( $params['storage_provider'] ?? '' );
        if ( 'local' === $requested_provider || ! empty( $params['use_local_storage'] ) ) {
            return $this->save_storage( $meeting, $group_id, $meeting_id, [
                'storage_provider' => 'local',
                'local_storage_key' => 'group-' . $group_id . '/meeting-' . $meeting_id,
            ] );
        }

        if ( 'gdrive' === $requested_provider && '' !== $this->tracked_folder_id( $meeting ) ) {
            return $this->save_storage( $meeting, $group_id, $meeting_id, [ 'storage_provider' => 'gdrive' ], $this->tracked_folder_id( $meeting ) );
        }

        try {
            $parent_id = $this->select_parent_id( $group_id, $params );
        } catch ( Throwable $throwable ) {
            return $this->storage_failed_error( $meeting_id, $group_id );
        }
        if ( '' === $parent_id ) {
            return $this->save_storage( $meeting, $group_id, $meeting_id, [
                'storage_provider' => 'local',
                'local_storage_key' => 'group-' . $group_id . '/meeting-' . $meeting_id,
            ] );
        }

        try {
            $gdrive = new IARF_GDrive_Service();
            if ( ! $gdrive->is_active() ) {
                return $this->save_local_storage( $meeting, $group_id, $meeting_id );
            }
        } catch ( Throwable $throwable ) {
            return $this->storage_failed_error( $meeting_id, $group_id );
        }

        $parent = $gdrive->resolve_meeting_object( $parent_id, $group_id, true );
        if ( is_wp_error( $parent ) ) return $parent;
        $parent_id = $parent;

        global $wpdb;
        $wpdb->last_error = '';
        $known_folder_id = '';
        try {
            $result = IARF_Meeting_Resource_Lock::run(
                'storage',
                $meeting_id,
                function() use ( $gdrive, $group_id, $meeting_id, $parent_id, $params, $shared_defaults, $create_agenda, &$known_folder_id ) {
                    $fresh = $this->read_meeting( $group_id, $meeting_id );
                    if ( is_wp_error( $fresh ) ) return $fresh;

                    if ( '' !== $this->tracked_folder_id( $fresh ) ) {
                        $known_folder_id = $this->tracked_folder_id( $fresh );
                        return $this->save_storage( $fresh, $group_id, $meeting_id, [ 'storage_provider' => 'gdrive' ], $known_folder_id );
                    }

                    return $this->prepare_drive_storage(
                        $gdrive,
                        $fresh,
                        $group_id,
                        $meeting_id,
                        $parent_id,
                        $params,
                        $shared_defaults,
                        $create_agenda,
                        $known_folder_id
                    );
                }
            );
        } catch ( Throwable $throwable ) {
            return $this->storage_failed_error( $meeting_id, $group_id, $known_folder_id );
        }

        if ( is_wp_error( $result ) ) {
            return $this->with_storage_context( $result, $meeting_id, $group_id, $known_folder_id );
        }
        if ( ! $this->same_scope( $result, $meeting_id, $group_id ) ) {
            return $this->storage_failed_error( $meeting_id, $group_id, $known_folder_id );
        }
        return $result;
    }

    private function prepare_drive_storage( $gdrive, $meeting, $group_id, $meeting_id, $parent_id, array $params, array $shared_defaults, callable $create_agenda, &$known_folder_id ) {
        try {
            $folder_ts = $this->meeting_folder_timestamp( $meeting );
            $folder_date = gmdate( 'Y-m-d', $folder_ts );
            $folder_year = gmdate( 'Y', $folder_ts );
            $folder_title = $this->meeting_folder_title_segment( $meeting->title ?? '', $meeting_id );
            $folder_name = trim( $folder_date . ' ' . $folder_title );
            if ( '' === $folder_name ) {
                $folder_name = $folder_date . ' Meeting ' . $meeting_id;
            }

            $target_parent_id = $parent_id;
            $meetings_folder = $gdrive->create_folder( 'Meetings', $target_parent_id );
            $meetings_folder_id = $this->hierarchy_folder_id( $meetings_folder );
            if ( '' !== $meetings_folder_id ) $target_parent_id = $meetings_folder_id;

            $year_folder = $gdrive->create_folder( $folder_year, $target_parent_id );
            $year_folder_id = $this->hierarchy_folder_id( $year_folder );
            if ( '' !== $year_folder_id ) $target_parent_id = $year_folder_id;

            $folder = method_exists( $gdrive, 'create_unique_folder' )
                ? $gdrive->create_unique_folder( $folder_name, $target_parent_id )
                : $gdrive->create_folder( $folder_name, $target_parent_id );
        } catch ( Throwable $throwable ) {
            return $this->storage_failed_error( $meeting_id, $group_id, $known_folder_id );
        }

        if ( is_wp_error( $folder ) ) {
            return $this->save_local_storage( $meeting, $group_id, $meeting_id );
        }

        $folder_id = is_object( $folder ) ? $this->nonempty_string( $folder->id ?? null ) : '';
        if ( '' !== $folder_id ) $known_folder_id = $folder_id;
        $folder_leaf_name = is_object( $folder ) ? ( $folder->name ?? null ) : null;
        if ( '' === $folder_id || ! is_string( $folder_leaf_name ) ) {
            return $this->storage_failed_error( $meeting_id, $group_id, $known_folder_id );
        }

        $saved = $this->save_storage( $meeting, $group_id, $meeting_id, [
            'storage_provider' => 'gdrive',
            'gdrive_parent_id' => $parent_id,
            'gdrive_folder_id' => $folder_id,
            'gdrive_folder_name' => $folder_leaf_name,
        ], $known_folder_id );
        if ( is_wp_error( $saved ) ) return $saved;

        if ( ! empty( $params['create_agenda'] ) ) {
            try {
                $agenda = $create_agenda( $meeting_id, $group_id, $folder_id, in_array( 'agenda', $shared_defaults, true ) );
                if ( is_wp_error( $agenda ) ) {
                    return $this->with_storage_context( $agenda, $meeting_id, $group_id, $folder_id );
                }
            } catch ( Throwable $throwable ) {
                return $this->storage_failed_error( $meeting_id, $group_id, $folder_id );
            }
        }

        return $saved;
    }

    private function save_local_storage( $meeting, $group_id, $meeting_id ) {
        return $this->save_storage( $meeting, $group_id, $meeting_id, [
            'storage_provider' => 'local',
            'local_storage_key' => 'group-' . $group_id . '/meeting-' . $meeting_id,
        ] );
    }

    private function save_storage( $meeting, $group_id, $meeting_id, array $data, $known_folder_id = '' ) {
        try {
            $saved = ( new IARF_Meeting_Command_Store() )->save( $meeting, $data );
        } catch ( Throwable $throwable ) {
            return $this->storage_failed_error( $meeting_id, $group_id, $known_folder_id );
        }
        if ( is_wp_error( $saved ) ) {
            return $this->with_storage_context( $saved, $meeting_id, $group_id, $known_folder_id, self::failure_message(), false );
        }
        if ( ! $this->same_scope( $saved, $meeting_id, $group_id ) ) {
            return $this->storage_failed_error( $meeting_id, $group_id, $known_folder_id );
        }
        return $saved;
    }

    private function read_meeting( $group_id, $meeting_id ) {
        global $wpdb;
        $wpdb->last_error = '';
        try {
            $meeting = ( new IARF_Meeting_Read_Store() )->find_for_group( $group_id, $meeting_id );
        } catch ( Throwable $throwable ) {
            return $this->storage_failed_error( $meeting_id, $group_id );
        }
        if ( is_wp_error( $meeting ) || ! $this->same_scope( $meeting, $meeting_id, $group_id ) || ! empty( $wpdb->last_error ) ) {
            return $this->storage_failed_error( $meeting_id, $group_id );
        }
        foreach ( [ 'title', 'start_at', 'created_at', 'status', 'scheduling_poll_id', 'storage_provider', 'local_storage_key', 'gdrive_parent_id', 'gdrive_folder_id', 'gdrive_folder_name' ] as $field ) {
            if (
                ! property_exists( $meeting, $field )
                || ( ! is_scalar( $meeting->{$field} ) && null !== $meeting->{$field} )
            ) {
                return $this->storage_failed_error( $meeting_id, $group_id );
            }
        }
        return $meeting;
    }

    private function same_scope( $meeting, $meeting_id, $group_id ) {
        return is_object( $meeting )
            && self::positive_integer_value( $meeting->id ?? null ) === $meeting_id
            && self::positive_integer_value( $meeting->group_id ?? null ) === $group_id;
    }

    private function tracked_folder_id( $meeting ) {
        return is_object( $meeting ) ? $this->nonempty_string( $meeting->gdrive_folder_id ?? null ) : '';
    }

    private function select_parent_id( $group_id, array $params ) {
        $parent_id = sanitize_text_field( $params['gdrive_parent_id'] ?? '' );
        if ( ! $parent_id ) {
            $parent_id = groups_get_groupmeta( $group_id, 'iarf_meetings_gdrive_parent_id', true );
        }
        if ( ! $parent_id ) {
            $folders = groups_get_groupmeta( $group_id, 'iarf_gdrive_folders', true );
            if ( is_array( $folders ) && ! empty( $folders[0]['id'] ) ) {
                $parent_id = $folders[0]['id'];
            } else {
                $parent_id = groups_get_groupmeta( $group_id, 'iarf_gdrive_folder_id', true );
            }
        }
        if ( ! is_scalar( $parent_id ) || is_bool( $parent_id ) || ! $parent_id ) return '';
        return (string) $parent_id;
    }

    private function hierarchy_folder_id( $folder ) {
        if ( is_wp_error( $folder ) || ! is_object( $folder ) ) return '';
        $id = $folder->id ?? null;
        if ( ! is_scalar( $id ) || is_bool( $id ) ) return '';
        $id = (string) $id;
        return '' === trim( $id ) ? '' : $id;
    }

    private function nonempty_string( $value ) {
        return is_string( $value ) && '' !== trim( $value ) ? $value : '';
    }

    private function meeting_folder_timestamp( $meeting ) {
        $start_ts = ! empty( $meeting->start_at ) ? strtotime( (string) $meeting->start_at ) : 0;
        if ( $start_ts ) return $start_ts;

        $created_ts = ! empty( $meeting->created_at ) ? strtotime( (string) $meeting->created_at ) : 0;
        if ( $created_ts ) return $created_ts;

        return time();
    }

    private function meeting_folder_title_segment( $title, $meeting_id ) {
        $meeting_id = (int) $meeting_id;
        $clean = sanitize_text_field( wp_strip_all_tags( (string) $title ) );
        $clean = preg_replace( '/\s+/', ' ', $clean );
        $clean = str_replace( [ '/', '\\' ], '-', (string) $clean );
        $clean = trim( (string) $clean );

        if ( '' === $clean ) {
            return 'Meeting ' . $meeting_id;
        }

        if ( function_exists( 'mb_substr' ) ) {
            return mb_substr( $clean, 0, 120 );
        }
        return substr( $clean, 0, 120 );
    }

    private function with_storage_context( WP_Error $error, $meeting_id, $group_id, $folder_id = '', $message = null, $retryable = null ) {
        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) {
            $data = null === $data ? [] : [ 'original_data' => $data ];
        }
        if ( ! array_key_exists( 'status', $data ) ) $data['status'] = 503;
        if ( null !== $retryable ) $data['retryable'] = $retryable;
        elseif ( ! array_key_exists( 'retryable', $data ) ) $data['retryable'] = false;
        $data['reconciliation_required'] = true;
        $data['reconciliation_stage'] = 'storage';
        if ( null !== $meeting_id ) $data['meeting_id'] = (int) $meeting_id;
        if ( null !== $group_id ) $data['group_id'] = (int) $group_id;
        $folder_id = $this->nonempty_string( $folder_id );
        if ( '' !== $folder_id ) $data['gdrive_folder_id'] = $folder_id;
        return new WP_Error(
            $error->get_error_code(),
            null === $message ? $error->get_error_message() : $message,
            $data
        );
    }

    private function storage_failed_error( $meeting_id, $group_id, $folder_id = '' ) {
        $data = [
            'status' => 503,
            'retryable' => false,
            'reconciliation_required' => true,
            'reconciliation_stage' => 'storage',
        ];
        if ( null !== $meeting_id ) $data['meeting_id'] = (int) $meeting_id;
        if ( null !== $group_id ) $data['group_id'] = (int) $group_id;
        $folder_id = $this->nonempty_string( $folder_id );
        if ( '' !== $folder_id ) $data['gdrive_folder_id'] = $folder_id;
        return new WP_Error( 'meeting_storage_failed', self::failure_message(), $data );
    }

    private static function positive_integer_value( $value ) {
        if ( is_int( $value ) ) return $value > 0 ? $value : null;
        if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) return null;

        $digits = ltrim( $value, '0' );
        if ( '' === $digits ) return null;
        $limit = (string) PHP_INT_MAX;
        if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) {
            return null;
        }
        return (int) $digits;
    }
}
