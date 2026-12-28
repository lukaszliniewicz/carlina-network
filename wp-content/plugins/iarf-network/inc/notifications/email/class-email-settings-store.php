<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Performs compare-and-set reads and writes for the public email settings
 * option. This bypasses the option cache so every write is guarded by the
 * exact bytes that were read from the options table.
 */
final class IARF_Email_Settings_Store {
    const OPTION = 'iarf_email_settings_v1';

    /**
     * Read the option row once, retaining the exact serialized database value.
     *
     * @return array{ok:bool,exists:bool,raw:?string,settings:array}
     */
    public function read() {
        $wpdb = $this->database();
        if ( ! $wpdb ) return $this->empty_snapshot( false );

        return $this->with_suppressed_errors( $wpdb, function() use ( $wpdb ) {
            $row = $wpdb->get_row( $wpdb->prepare(
                'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
                $wpdb->options,
                self::OPTION
            ) );
            if ( $this->has_database_error( $wpdb ) || false === $row ) return $this->empty_snapshot( false );
            if ( null === $row ) return $this->empty_snapshot( true );
            if ( ! is_object( $row ) || ! property_exists( $row, 'option_value' ) || ! is_string( $row->option_value ) ) {
                return $this->empty_snapshot( false );
            }

            $raw = $row->option_value;
            $decoded = maybe_unserialize( $raw );
            return [
                'ok' => true,
                'exists' => true,
                'raw' => $raw,
                'settings' => is_array( $decoded ) ? $decoded : [],
            ];
        } );
    }

    /**
     * Apply WordPress pre-update filters, then persist only if the supplied
     * snapshot is still the current row.
     *
     * @param array         $snapshot Snapshot returned by read().
     * @param array         $value    Candidate settings value.
     * @param callable      $validate Returns a field-error map; an empty map accepts.
     * @param callable|null $persist  Maps the validated value to the value to store; the default stores it as it is.
     * @return array{ok:bool,status:int,errors:array,snapshot:?array}
     */
    public function write( array $snapshot, array $value, callable $validate, ?callable $persist = null ) {
        if ( empty( $snapshot['ok'] ) ) {
            return $this->failure( 503, [ 'settings' => 'Email settings storage is unavailable.' ] );
        }
        if ( ! isset( $snapshot['exists'] ) || ! is_bool( $snapshot['exists'] ) || ! is_array( $snapshot['settings'] ?? null ) ) {
            return $this->failure( 503, [ 'settings' => 'Email settings storage is unavailable.' ] );
        }
        if ( $snapshot['exists'] && ! is_string( $snapshot['raw'] ?? null ) ) {
            return $this->failure( 503, [ 'settings' => 'Email settings storage is unavailable.' ] );
        }

        $wpdb = $this->database();
        if ( ! $wpdb ) return $this->failure( 503, [ 'settings' => 'Email settings storage is unavailable.' ] );

        return $this->with_suppressed_errors( $wpdb, function() use ( $wpdb, $snapshot, $value, $validate, $persist ) {
            $old_value = $snapshot['exists'] ? maybe_unserialize( $snapshot['raw'] ) : false;
            $value = sanitize_option( self::OPTION, $value );
            $value = apply_filters( 'pre_update_option_' . self::OPTION, $value, $old_value, self::OPTION );
            $value = apply_filters( 'pre_update_option', $value, self::OPTION, $old_value );

            $errors = call_user_func( $validate, $value );
            if ( ! is_array( $value ) || ! is_array( $errors ) ) {
                return $this->failure( 400, [ 'settings' => 'Email settings are invalid.' ] );
            }
            if ( ! empty( $errors ) ) return $this->failure( 400, $errors );
            if ( null !== $persist ) $value = call_user_func( $persist, $value );

            if ( $value === $old_value || maybe_serialize( $value ) === maybe_serialize( $old_value ) ) {
                $current = $this->read();
                if ( empty( $current['ok'] ) ) return $this->failure( 503, [ 'settings' => 'Email settings storage is unavailable.' ] );
                if ( ! $this->same_snapshot( $current, $snapshot ) ) {
                    return $this->failure( 409, [ 'settings' => 'Email settings changed while the update was in progress.' ] );
                }
                return [ 'ok' => true, 'status' => 200, 'errors' => [], 'snapshot' => $current ];
            }

            $serialized = maybe_serialize( $value );

            if ( $snapshot['exists'] ) {
                do_action( 'update_option', self::OPTION, $old_value, $value );
                $updated = $wpdb->query( $wpdb->prepare(
                    "UPDATE %i SET option_value = %s, autoload = 'off' WHERE option_name = %s AND BINARY option_value = BINARY %s",
                    $wpdb->options,
                    $serialized,
                    self::OPTION,
                    $snapshot['raw']
                ) );
                if ( false === $updated || $this->has_database_error( $wpdb ) ) {
                    return $this->failure( 503, [ 'settings' => 'Email settings could not be saved.' ] );
                }
                if ( 0 === (int) $updated ) {
                    if ( $serialized === $snapshot['raw'] ) {
                        $current = $this->read();
                        if ( empty( $current['ok'] ) ) return $this->failure( 503, [ 'settings' => 'Email settings storage is unavailable.' ] );
                        if ( $this->same_snapshot( $current, $snapshot ) ) {
                            return [ 'ok' => true, 'status' => 200, 'errors' => [], 'snapshot' => $current ];
                        }
                    }
                    return $this->failure( 409, [ 'settings' => 'Email settings changed while the update was in progress.' ] );
                }
                if ( 1 !== (int) $updated ) return $this->failure( 503, [ 'settings' => 'Email settings could not be saved.' ] );

                $committed = $this->committed_snapshot( $serialized );
                $this->invalidate_option_caches();
                do_action( 'update_option_' . self::OPTION, $old_value, $value, self::OPTION );
                do_action( 'updated_option', self::OPTION, $old_value, $value );
                return [ 'ok' => true, 'status' => 200, 'errors' => [], 'snapshot' => $committed ];
            }

            do_action( 'add_option', self::OPTION, $value );
            $inserted = $wpdb->query( $wpdb->prepare(
                "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
                $wpdb->options,
                self::OPTION,
                $serialized
            ) );
            if ( false === $inserted || 1 !== (int) $inserted || $this->has_database_error( $wpdb ) ) {
                $current = $this->read();
                if ( ! empty( $current['ok'] ) && ! empty( $current['exists'] ) ) {
                    return $this->failure( 409, [ 'settings' => 'Email settings changed while the update was in progress.' ] );
                }
                return $this->failure( 503, [ 'settings' => 'Email settings could not be saved.' ] );
            }

            $committed = $this->committed_snapshot( $serialized );
            $this->invalidate_option_caches();
            do_action( 'add_option_' . self::OPTION, self::OPTION, $value );
            do_action( 'added_option', self::OPTION, $value );
            return [ 'ok' => true, 'status' => 200, 'errors' => [], 'snapshot' => $committed ];
        } );
    }

    private function database() {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) return null;
        foreach ( [ 'prepare', 'get_row', 'query', 'suppress_errors' ] as $method ) {
            if ( ! method_exists( $wpdb, $method ) ) return null;
        }
        return $wpdb;
    }

    private function with_suppressed_errors( $wpdb, $callback ) {
        $previous = $wpdb->suppress_errors();
        $wpdb->suppress_errors( true );
        try {
            return call_user_func( $callback );
        } finally {
            $wpdb->suppress_errors( $previous );
        }
    }

    private function has_database_error( $wpdb ) {
        return isset( $wpdb->last_error ) && '' !== trim( (string) $wpdb->last_error );
    }

    private function empty_snapshot( $ok ) {
        return [ 'ok' => (bool) $ok, 'exists' => false, 'raw' => null, 'settings' => [] ];
    }

    private function same_snapshot( $left, $right ) {
        if ( empty( $left['ok'] ) || empty( $right['ok'] ) || $left['exists'] !== $right['exists'] ) return false;
        return ! $left['exists'] || $left['raw'] === $right['raw'];
    }

    private function committed_snapshot( $raw ) {
        $decoded = maybe_unserialize( $raw );
        return [
            'ok' => true,
            'exists' => true,
            'raw' => $raw,
            'settings' => is_array( $decoded ) ? $decoded : [],
        ];
    }

    private function invalidate_option_caches() {
        if ( ! function_exists( 'wp_cache_delete' ) ) return;
        wp_cache_delete( self::OPTION, 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }

    private function failure( $status, $errors ) {
        return [ 'ok' => false, 'status' => (int) $status, 'errors' => $errors, 'snapshot' => null ];
    }
}
