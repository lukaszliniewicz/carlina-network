<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Serialize meeting resources with a named database lock. */
final class IARF_Meeting_Resource_Lock {
    public static function run( $resource, $meeting_id, callable $callback ) {
        global $wpdb;

        $resource = sanitize_key( (string) $resource );
        $meeting_id = (int) $meeting_id;
        $lock_name = 'iarfpc-' . substr( hash( 'sha256', $wpdb->prefix . '|' . $resource . '|' . $meeting_id ), 0, 48 );

        try {
            $acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'completion_resource_busy', __( 'Another worker is reconciling this meeting follow-up.', 'iarf-network' ), [ 'status' => 409, 'retryable' => true ] );
        }
        if ( ( 1 !== $acquired && '1' !== $acquired ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'completion_resource_busy', __( 'Another worker is reconciling this meeting follow-up.', 'iarf-network' ), [ 'status' => 409, 'retryable' => true ] );
        }

        $result = null;
        $callback_error = null;
        try {
            $result = $callback();
        } catch ( Throwable $throwable ) {
            $callback_error = $throwable;
        }

        $released = null;
        $release_error = null;
        try {
            $released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        } catch ( Throwable $throwable ) {
            $release_error = $throwable;
        }

        if ( $callback_error ) throw $callback_error;

        if ( $release_error || ( 1 !== $released && '1' !== $released ) || ! empty( $wpdb->last_error ) ) {
            if ( is_wp_error( $result ) ) {
                $data = $result->get_error_data();
                if ( ! is_array( $data ) ) {
                    $data = null === $data ? [] : [ 'original_data' => $data ];
                }
                $data['resource_lock_release_failed'] = true;
                $data['reconciliation_required'] = true;
                return new WP_Error( $result->get_error_code(), $result->get_error_message(), $data );
            }

            return new WP_Error(
                'completion_resource_release_failed',
                __( 'The meeting follow-up lock could not be released.', 'iarf-network' ),
                [ 'status' => 503, 'retryable' => true, 'resource_lock_release_failed' => true, 'reconciliation_required' => true ]
            );
        }

        return $result;
    }
}
