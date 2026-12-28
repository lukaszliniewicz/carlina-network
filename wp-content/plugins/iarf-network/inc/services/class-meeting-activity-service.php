<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-read-store.php';
require_once __DIR__ . '/class-meeting-command-store.php';
require_once __DIR__ . '/class-meeting-resource-lock.php';
require_once __DIR__ . '/activity/class-resource-activity-service.php';

/** Resolve and verify group-meeting activity references under a resource lock. */
final class IARF_Meeting_Activity_Service {
    private static function failure_message(): string {
        return __( 'The meeting activity could not be prepared. Reconcile this meeting before retrying.', 'iarf-network' );
    }
    private static $mention_scopes = [];
    private static $factory_hook_registered = false;

    /** Remove only the scoped source after the primary meeting is gone. */
    public function delete_for_deleted_meeting( $meeting ) {
        $meeting_id = is_object( $meeting ) ? self::positive_integer_value( $meeting->id ?? null ) : null;
        $group_id = is_object( $meeting ) ? self::positive_integer_value( $meeting->group_id ?? null ) : null;
        if ( null === $meeting_id || null === $group_id ) return $this->activity_error( 'meeting_activity_invalid', 400, $group_id, $meeting_id, null, false );
        return IARF_Meeting_Resource_Lock::run( 'activity', $meeting_id, function() use ( $meeting, $meeting_id, $group_id ) {
            global $wpdb;
            try {
                $wpdb->last_error = '';
                $primary = ( new IARF_Meeting_Read_Store() )->find( $meeting_id );
                if ( ! empty( $wpdb->last_error ) || ! is_wp_error( $primary ) || 'meeting_not_found' !== $primary->get_error_code() ) {
                    return $this->activity_error( 'meeting_activity_delete_unverified', 503, $group_id, $meeting_id, null, false );
                }
                $table = $this->activity_table();
                if ( is_wp_error( $table ) ) return $table;
                $activity_id = $this->resolve_source( $table, $group_id, $meeting_id, (int) ( $meeting->activity_id ?? 0 ), false );
                if ( is_wp_error( $activity_id ) ) return $activity_id;
                if ( null === $activity_id ) return true;
                $bp = buddypress();
                $coordinator = new IARF_Activity_Mutation_Coordinator( $wpdb, $table, $bp->activity->table_name_meta );
                $deleted = $coordinator->run_for_activity( $activity_id, function() use ( $table, $group_id, $meeting_id, $activity_id ) {
                    global $wpdb;
                    $current = $this->resolve_source( $table, $group_id, $meeting_id, $activity_id, false );
                    if ( is_wp_error( $current ) ) return $current;
                    if ( $current !== $activity_id ) return $this->activity_error( 'meeting_activity_delete_unverified', 503, $group_id, $meeting_id, $activity_id, false );
                    // Prove absence even when the BuddyPress helper returns false.
                    bp_activity_delete( [ 'id' => $activity_id ] );
                    $wpdb->last_error = '';
                    $remaining = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d LIMIT 1', $table, $activity_id ) );
                    if ( null !== $remaining || ! empty( $wpdb->last_error ) ) return $this->activity_error( 'meeting_activity_delete_failed', 503, $group_id, $meeting_id, $activity_id, false );
                    return true;
                } );
                if ( is_wp_error( $deleted ) ) return $this->safe_existing_error( $deleted, $group_id, $meeting_id, $activity_id, false, false );
            } catch ( Throwable $throwable ) {
                return $this->activity_error( 'meeting_activity_delete_failed', 503, $group_id, $meeting_id, null, false );
            }
            return true;
        } );
    }

    /**
     * Verify or create one group activity and its canonical meeting pointer.
     *
     * @return array{meeting:object,activity_id:int,created:bool,linked:bool}|WP_Error
     */
    public function prepare( $group_id, $meeting_id, callable $create_activity, callable $after_verified, array $reference_data = [], $retryable = false, ?callable $topic_projection = null ) {
        $group_id = self::positive_integer_value( $group_id );
        $meeting_id = self::positive_integer_value( $meeting_id );
        if ( null === $group_id || null === $meeting_id || ! is_bool( $retryable ) || ! $this->valid_reference_data( $reference_data ) ) {
            return $this->activity_error( 'meeting_activity_invalid', 400, $group_id, $meeting_id, null, false );
        }

        global $wpdb;
        $wpdb->last_error = '';
        $known_activity_id = null;
        $table = $this->activity_table();
        if ( is_wp_error( $table ) ) return $table;
        $resource = ( new IARF_Activity_Thread_Fence( $wpdb, $table ) )->hold_resource( 'new_group_meeting', $meeting_id );
        if ( is_wp_error( $resource ) ) return $this->safe_existing_error( $resource, $group_id, $meeting_id, null, $retryable, true );
        try {
            $result = IARF_Meeting_Resource_Lock::run(
                'activity',
                $meeting_id,
                function() use ( $group_id, $meeting_id, $create_activity, $after_verified, $reference_data, $retryable, &$known_activity_id, $topic_projection ) {
                    return $this->prepare_locked( $group_id, $meeting_id, $create_activity, $after_verified, $reference_data, $retryable, $known_activity_id, $topic_projection );
                }
            );
        } catch ( Throwable $throwable ) {
            return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $known_activity_id, $retryable );
        }

        if ( is_wp_error( $result ) ) {
            $data = $result->get_error_data();
            // Pointer errors already use the caller's policy; keep admission/projection refusals explicit.
            $preserve_retryable = in_array( $result->get_error_code(), [ 'completion_resource_busy', 'activity_thread_busy' ], true )
                || ( is_array( $data ) && false === ( $data['retryable'] ?? null ) );
            return $this->safe_existing_error( $result, $group_id, $meeting_id, $known_activity_id, $retryable, $preserve_retryable );
        }
        if ( ! is_array( $result ) || ! isset( $result['meeting'], $result['activity_id'], $result['created'], $result['linked'] ) ) {
            return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, null, $retryable );
        }
        return $result;
    }

    /**
     * A deleted feed card leaves the meeting unlinked, so the next edit does not post it again.
     * Only a deliberate republish creates the card once more.
     *
     * @param mixed $activities Activities BuddyPress has just deleted; any other value changes nothing.
     */
    public static function forget_deleted_activities( $activities ) {
        global $wpdb;
        if ( ! is_array( $activities ) ) return;
        foreach ( $activities as $activity ) {
            $id = is_object( $activity ) ? self::positive_integer_value( $activity->id ?? null ) : null;
            if ( null === $id || 'new_group_meeting' !== ( $activity->type ?? null ) ) continue;
            $wpdb->update( $wpdb->prefix . 'iarf_group_meetings', [ 'activity_id' => 0, 'publish_activity' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'activity_id' => $id ] );
        }
    }

    /** Admit a new root before later BuddyPress hooks produce derived state. */
    public static function admit_created_root( $activity ) {
        if ( ! self::defer_mention_scan( $activity ) ) return;
        global $wpdb;
        $bp = buddypress();
        $id = self::positive_integer_value( $activity->id ?? null );
        if ( null === $id ) throw new RuntimeException();
        foreach ( self::$mention_scopes as &$scope ) {
            if ( $scope['group_id'] === (int) $activity->item_id && $scope['meeting_id'] === (int) $activity->secondary_item_id ) $scope['activity_id'] = $id;
        }
        unset( $scope );
        $held = ( new IARF_Activity_Thread_Fence( $wpdb, $bp->activity->table_name ) )->hold_root( $id );
        if ( is_wp_error( $held ) ) throw new RuntimeException();
    }

    /** True only while a matching activity factory callback is active. */
    public static function defer_mention_scan( $activity ): bool {
        if ( ! is_object( $activity ) || 'groups' !== ( $activity->component ?? null ) || 'new_group_meeting' !== ( $activity->type ?? null ) ) {
            return false;
        }
        $group_id = self::positive_integer_value( $activity->item_id ?? null );
        $meeting_id = self::positive_integer_value( $activity->secondary_item_id ?? null );
        if ( null === $group_id || null === $meeting_id ) return false;

        foreach ( self::$mention_scopes as $scope ) {
            if ( $scope['group_id'] === $group_id && $scope['meeting_id'] === $meeting_id ) return true;
        }
        return false;
    }

    /**
     * Persist and verify the source activity's republish timestamp.
     *
     * @return true|WP_Error
     */
    public function set_recorded_time( $group_id, $meeting_id, $activity_id, $date_recorded ) {
        $group_id = self::positive_integer_value( $group_id );
        $meeting_id = self::positive_integer_value( $meeting_id );
        $activity_id = self::positive_integer_value( $activity_id );
        if ( null === $group_id || null === $meeting_id || null === $activity_id || ! is_string( $date_recorded ) || '' === trim( $date_recorded ) ) {
            return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $activity_id, false );
        }

        $table = $this->activity_table();
        if ( is_wp_error( $table ) ) {
            return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $activity_id, false );
        }

        global $wpdb;
        try {
            $wpdb->last_error = '';
            $prepared = $wpdb->prepare(
                'UPDATE %i SET date_recorded = %s WHERE id = %d AND component = %s AND type = %s AND item_id = %d AND secondary_item_id = %d',
                $table,
                $date_recorded,
                $activity_id,
                'groups',
                'new_group_meeting',
                $group_id,
                $meeting_id
            );
            if ( ! is_string( $prepared ) || ! empty( $wpdb->last_error ) ) {
                return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $activity_id, false );
            }

            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed statement above binds its validated table and every value; preparation is checked before execution.
            $updated = $wpdb->query( $prepared );
            if ( ! is_int( $updated ) || ! in_array( $updated, [ 0, 1 ], true ) || ! empty( $wpdb->last_error ) ) {
                return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $activity_id, false );
            }

            $wpdb->last_error = '';
            $prepared = $wpdb->prepare(
                'SELECT date_recorded FROM %i WHERE id = %d AND component = %s AND type = %s AND item_id = %d AND secondary_item_id = %d LIMIT 1 FOR UPDATE',
                $table,
                $activity_id,
                'groups',
                'new_group_meeting',
                $group_id,
                $meeting_id
            );
            if ( ! is_string( $prepared ) || ! empty( $wpdb->last_error ) ) {
                return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $activity_id, false );
            }

            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed scoped SELECT above binds its validated table and all source identities; preparation is checked.
            $recorded = $wpdb->get_var( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $activity_id, false );
        }
        if ( ! is_string( $recorded ) || $recorded !== $date_recorded || ! empty( $wpdb->last_error ) ) {
            return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $activity_id, false );
        }
        return true;
    }

    private function prepare_locked( $group_id, $meeting_id, callable $create_activity, callable $after_verified, array $reference_data, $retryable, &$known_activity_id, ?callable $topic_projection ) {
        $meeting = $this->read_meeting( $group_id, $meeting_id, $retryable );
        if ( is_wp_error( $meeting ) ) return $meeting;

        $original_activity_id = null === $meeting->activity_id ? 0 : self::nonnegative_integer_value( $meeting->activity_id );
        if ( $original_activity_id > 0 ) $known_activity_id = $original_activity_id;

        $table = $this->activity_table();
        if ( is_wp_error( $table ) ) {
            return $this->activity_error( 'meeting_activity_unavailable', 503, $group_id, $meeting_id, $original_activity_id, $retryable );
        }

        $resolved_activity_id = $this->resolve_source( $table, $group_id, $meeting_id, $original_activity_id, $retryable );
        if ( is_wp_error( $resolved_activity_id ) ) return $resolved_activity_id;
        if ( null !== $resolved_activity_id ) $known_activity_id = $resolved_activity_id;

        global $wpdb;
        $bp = buddypress();
        $title = $topic_projection ? $topic_projection( $meeting ) : ( $meeting->title ?? '' );
        if ( ! is_string( $title ) ) return $this->activity_error( 'meeting_activity_invalid', 400, $group_id, $meeting_id, $known_activity_id, false );
        $title = sanitize_text_field( $title );
        $canonical_title = $meeting->title ?? '';
        $admitted = function() use ( $group_id, $meeting_id, $create_activity, $after_verified, $reference_data, $retryable, &$known_activity_id, $topic_projection, $title, $canonical_title, $table, $resolved_activity_id, $original_activity_id ) {
            $fresh = $this->read_meeting( $group_id, $meeting_id, $retryable, $known_activity_id );
            if ( is_wp_error( $fresh ) ) return $fresh;
            $fresh_title = $topic_projection ? $topic_projection( $fresh ) : ( $fresh->title ?? '' );
            $fresh_source = $this->resolve_source( $table, $group_id, $meeting_id, $original_activity_id, $retryable );
            if ( is_wp_error( $fresh_source ) ) return $fresh_source;
            if ( ( $fresh->title ?? '' ) !== $canonical_title || ! is_string( $fresh_title ) || sanitize_text_field( $fresh_title ) !== $title || $fresh_source !== $resolved_activity_id || self::nonnegative_integer_value( $fresh->activity_id ?? 0 ) !== $original_activity_id ) {
                return $this->activity_error( 'activity_thread_changed', 409, $group_id, $meeting_id, $known_activity_id, false );
            }
            return $this->prepare_admitted( $fresh, $table, $group_id, $meeting_id, $original_activity_id, $resolved_activity_id, $create_activity, $after_verified, $reference_data, $retryable, $known_activity_id );
        };
        $coordinator = new IARF_Activity_Mutation_Coordinator( $wpdb, $table, $bp->activity->table_name_meta );
        return null === $resolved_activity_id
            ? $coordinator->run_for_topic( $group_id, $title, $admitted, true )
            : $coordinator->run_for_activity( $resolved_activity_id, $admitted, $title, true, true );
    }

    private function prepare_admitted( $meeting, $table, $group_id, $meeting_id, $original_activity_id, $resolved_activity_id, callable $create_activity, callable $after_verified, array $reference_data, $retryable, &$known_activity_id ) {
        $created = false;
        if ( null === $resolved_activity_id ) {
            if ( ! self::$factory_hook_registered ) {
                add_action( 'bp_activity_after_save', [ self::class, 'admit_created_root' ], 1, 1 );
                self::$factory_hook_registered = true;
            }
            self::$mention_scopes[] = [ 'group_id' => $group_id, 'meeting_id' => $meeting_id, 'activity_id' => 0 ];
            try {
                $created_value = $create_activity( $meeting );
            } catch ( Throwable $throwable ) {
                $scope = self::$mention_scopes[count( self::$mention_scopes ) - 1];
                if ( $scope['activity_id'] > 0 ) $known_activity_id = $scope['activity_id'];
                return $this->activity_error( 'meeting_activity_create_failed', 503, $group_id, $meeting_id, $known_activity_id, $retryable );
            } finally {
                array_pop( self::$mention_scopes );
            }

            $created_activity_id = self::positive_integer_value( $created_value );
            if ( is_wp_error( $created_value ) ) {
                $error_data = $created_value->get_error_data();
                $known_factory_id = is_array( $error_data ) ? self::positive_integer_value( $error_data['activity_id'] ?? null ) : null;
                if ( null !== $known_factory_id ) $known_activity_id = $known_factory_id;
                return $this->activity_error( 'meeting_activity_create_failed', 503, $group_id, $meeting_id, $known_factory_id, $retryable );
            }
            if ( null === $created_activity_id ) {
                return $this->activity_error( 'meeting_activity_create_failed', 503, $group_id, $meeting_id, null, $retryable );
            }
            $created = true;
            $known_activity_id = $created_activity_id;
            $source = $this->query_source( $table, $group_id, $meeting_id, $created_activity_id, $retryable );
            if ( is_wp_error( $source ) ) {
                return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $created_activity_id, $retryable );
            }
            if ( null === $source || $source !== $created_activity_id ) {
                return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $created_activity_id, $retryable );
            }
            global $wpdb;
            $held = ( new IARF_Activity_Thread_Fence( $wpdb, $table ) )->hold_root( $created_activity_id );
            if ( is_wp_error( $held ) ) return $held;
            $resolved_activity_id = $created_activity_id;
        }

        $linked = $resolved_activity_id !== $original_activity_id;
        if ( $linked ) {
            $write_data = array_merge( [ 'activity_id' => $resolved_activity_id ], $reference_data );
            try {
                $saved = ( new IARF_Meeting_Command_Store() )->save( $meeting, $write_data );
            } catch ( Throwable $throwable ) {
                return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $resolved_activity_id, $retryable );
            }
            if ( is_wp_error( $saved ) ) {
                return $this->safe_existing_error( $saved, $group_id, $meeting_id, $resolved_activity_id, $retryable );
            }
            if ( ! $this->same_scope( $saved, $group_id, $meeting_id ) || ! $this->valid_meeting_guards( $saved ) || self::positive_integer_value( $saved->activity_id ?? null ) !== $resolved_activity_id ) {
                return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $resolved_activity_id, $retryable );
            }
            $meeting = $saved;
        } else {
            $fresh = $this->read_meeting( $group_id, $meeting_id, $retryable, $resolved_activity_id );
            if ( is_wp_error( $fresh ) ) return $fresh;
            if ( self::nonnegative_integer_value( $fresh->activity_id ?? null ) !== $resolved_activity_id ) {
                return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $resolved_activity_id, $retryable );
            }
            $meeting = $fresh;
        }

        $prepared = [
            'meeting' => $meeting,
            'activity_id' => $resolved_activity_id,
            'created' => $created,
            'linked' => $linked,
        ];
        try {
            $after_result = $after_verified( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $resolved_activity_id, $retryable );
        }
        if ( is_wp_error( $after_result ) ) {
            $checked_projection = in_array( $after_result->get_error_code(), [ 'resource_activity_projection_failed', 'topic_index_unavailable' ], true );
            // Required derived persistence needs reconciliation even in an automatic completion worker.
            return $this->safe_existing_error( $after_result, $group_id, $meeting_id, $resolved_activity_id, $checked_projection ? false : $retryable, $checked_projection );
        }
        if ( false === $after_result || ( null !== $after_result && true !== $after_result ) ) {
            return $this->activity_error( 'meeting_activity_save_failed', 503, $group_id, $meeting_id, $resolved_activity_id, $retryable );
        }

        return $prepared;
    }

    private function read_meeting( $group_id, $meeting_id, $retryable, $activity_id = null ) {
        global $wpdb;
        $wpdb->last_error = '';
        try {
            $meeting = ( new IARF_Meeting_Read_Store() )->find_for_group( $group_id, $meeting_id, true );
        } catch ( Throwable $throwable ) {
            return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $activity_id, $retryable );
        }
        if ( is_wp_error( $meeting ) ) {
            if ( 'meeting_not_found' === $meeting->get_error_code() ) {
                return $this->safe_existing_error( $meeting, $group_id, $meeting_id, $activity_id, $retryable );
            }
            return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $activity_id, $retryable );
        }
        if ( ! $this->same_scope( $meeting, $group_id, $meeting_id ) || ! empty( $wpdb->last_error ) ) {
            return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $activity_id, $retryable );
        }
        if ( ! $this->valid_meeting_guards( $meeting ) ) {
            return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $activity_id, $retryable );
        }
        return $meeting;
    }

    private function valid_meeting_guards( $meeting ) {
        foreach ( [ 'activity_id', 'status', 'start_at', 'scheduling_poll_id' ] as $field ) {
            if ( ! property_exists( $meeting, $field ) ) return false;
        }
        return ( null === $meeting->activity_id || null !== self::nonnegative_integer_value( $meeting->activity_id ) )
            && is_string( $meeting->status ) && '' !== $meeting->status
            && ( null === $meeting->start_at || ( is_string( $meeting->start_at ) && '' !== $meeting->start_at ) )
            && ( null === $meeting->scheduling_poll_id || null !== self::nonnegative_integer_value( $meeting->scheduling_poll_id ) );
    }

    private function resolve_source( $table, $group_id, $meeting_id, $activity_id, $retryable ) {
        if ( $activity_id > 0 ) {
            $found = $this->query_source( $table, $group_id, $meeting_id, $activity_id, $retryable );
            if ( is_wp_error( $found ) ) return $found;
            if ( null !== $found ) return $found;
        }
        return $this->query_source( $table, $group_id, $meeting_id, null, $retryable );
    }

    private function query_source( $table, $group_id, $meeting_id, $activity_id, $retryable ) {
        global $wpdb;
        try {
            $wpdb->last_error = '';
            if ( null !== $activity_id ) {
                $prepared = $wpdb->prepare(
                    'SELECT id FROM %i WHERE id = %d AND component = %s AND type = %s AND item_id = %d AND secondary_item_id = %d LIMIT 1 FOR UPDATE',
                    $table,
                    $activity_id,
                    'groups',
                    'new_group_meeting',
                    $group_id,
                    $meeting_id
                );
            } else {
                $prepared = $wpdb->prepare(
                    'SELECT id FROM %i WHERE component = %s AND type = %s AND item_id = %d AND secondary_item_id = %d ORDER BY id ASC LIMIT 1 FOR UPDATE',
                    $table,
                    'groups',
                    'new_group_meeting',
                    $group_id,
                    $meeting_id
                );
            }
            if ( ! is_string( $prepared ) || ! empty( $wpdb->last_error ) ) {
                return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $activity_id, $retryable );
            }

            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both fixed SELECT variants bind the validated table and all scope values before this checked execution.
            $result = $wpdb->get_var( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $activity_id, $retryable );
        }
        if ( ! empty( $wpdb->last_error ) ) {
            return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $activity_id, $retryable );
        }
        if ( null === $result ) return null;
        $resolved = self::positive_integer_value( $result );
        if ( null === $resolved || ( null !== $activity_id && $resolved !== $activity_id ) ) {
            return $this->activity_error( 'meeting_activity_read_failed', 503, $group_id, $meeting_id, $activity_id, $retryable );
        }
        return $resolved;
    }

    private function activity_table() {
        if ( ! function_exists( 'buddypress' ) ) {
            return new WP_Error( 'meeting_activity_unavailable', self::failure_message(), [ 'status' => 503 ] );
        }
        try {
            $bp = buddypress();
            $activity = is_object( $bp ) ? ( $bp->activity ?? null ) : null;
            $table = is_object( $activity ) ? ( $activity->table_name ?? null ) : null;
        } catch ( Throwable $throwable ) {
            $table = null;
        }
        if ( ! is_string( $table ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $table ) ) {
            return new WP_Error( 'meeting_activity_unavailable', self::failure_message(), [ 'status' => 503 ] );
        }
        return $table;
    }

    private function valid_reference_data( array $reference_data ) {
        foreach ( $reference_data as $field => $value ) {
            if ( 'updated_by' === $field ) {
                if ( null === self::positive_integer_value( $value ) ) return false;
            } elseif ( 'updated_at' === $field ) {
                if ( ! is_string( $value ) || '' === trim( $value ) ) return false;
            } else {
                return false;
            }
        }
        return true;
    }

    private function same_scope( $meeting, $group_id, $meeting_id ) {
        return is_object( $meeting )
            && self::positive_integer_value( $meeting->id ?? null ) === $meeting_id
            && self::positive_integer_value( $meeting->group_id ?? null ) === $group_id;
    }

    private function safe_existing_error( WP_Error $source, $group_id, $meeting_id, $activity_id, $retryable, $preserve_retryable = false ) {
        $source_data = $source->get_error_data();
        if ( null === $activity_id && is_array( $source_data ) ) {
            $activity_id = self::positive_integer_value( $source_data['activity_id'] ?? null );
        }
        $status = is_array( $source_data ) ? self::http_status_value( $source_data['status'] ?? null ) : null;
        if ( null === $status ) $status = 503;
        $terminal = in_array( $status, [ 400, 403, 404 ], true );
        $safe_retryable = $terminal ? false : ( $preserve_retryable && is_array( $source_data ) && is_bool( $source_data['retryable'] ?? null ) ? $source_data['retryable'] : $retryable );
        return $this->activity_error( $source->get_error_code(), $status, $group_id, $meeting_id, $activity_id, $safe_retryable );
    }

    private function activity_error( $code, $status, $group_id, $meeting_id, $activity_id, $retryable ) {
        $status = self::http_status_value( $status );
        if ( null === $status ) $status = 503;
        if ( in_array( $status, [ 400, 403, 404 ], true ) ) $retryable = false;
        $data = [
            'status' => $status,
            'retryable' => true === $retryable,
            'reconciliation_required' => true,
            'reconciliation_stage' => 'activity',
        ];
        if ( null !== $group_id ) $data['group_id'] = (int) $group_id;
        if ( null !== $meeting_id ) $data['meeting_id'] = (int) $meeting_id;
        $activity_id = self::positive_integer_value( $activity_id );
        if ( null !== $activity_id ) $data['activity_id'] = $activity_id;
        return new WP_Error( (string) $code, self::failure_message(), $data );
    }

    private static function http_status_value( $value ) {
        $status = self::nonnegative_integer_value( $value );
        return null !== $status && $status >= 100 && $status <= 599 ? $status : null;
    }

    private static function positive_integer_value( $value ) {
        $integer = self::nonnegative_integer_value( $value );
        return null !== $integer && $integer > 0 ? $integer : null;
    }

    private static function nonnegative_integer_value( $value ) {
        if ( is_int( $value ) ) return $value >= 0 ? $value : null;
        if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) return null;

        $digits = ltrim( $value, '0' );
        if ( '' === $digits ) return 0;
        $limit = (string) PHP_INT_MAX;
        if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) {
            return null;
        }
        return (int) $digits;
    }
}
