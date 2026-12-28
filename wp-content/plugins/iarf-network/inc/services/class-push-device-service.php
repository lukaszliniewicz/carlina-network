<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Canonical lifecycle for Web Push devices stored in user meta.
 */
final class IARF_Push_Device_Service {
    public const META_KEY = 'iarf_push_subscriptions';
    public const SCHEMA_VERSION = 2;
    public const MAX_DEVICES = 8;
    public const STALE_DAYS = 180;

    public function subscribe( $user_id, array $payload ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) {
            return new WP_Error( 'authentication_required', 'Sign in to enable notifications.', [ 'status' => 401 ] );
        }

        $validated = $this->validate_transport( $payload );
        if ( is_wp_error( $validated ) ) return $validated;

        $devices = $this->load( $user_id, true );
        $device_id = self::device_id( $validated['endpoint'] );
        $now = current_time( 'mysql', true );
        $existing_index = null;

        foreach ( $devices as $index => $device ) {
            if ( hash_equals( (string) $device['id'], $device_id ) ) {
                $existing_index = $index;
                break;
            }
        }

        if ( null === $existing_index && count( $devices ) >= self::MAX_DEVICES ) {
            return new WP_Error(
                'push_device_limit',
                'The device limit has been reached. Revoke an old device before adding another.',
                [ 'status' => 409, 'limit' => self::MAX_DEVICES ]
            );
        }

        $existing = null !== $existing_index ? $devices[ $existing_index ] : [];
        $record = array_merge(
            $validated,
            [
                'schema_version'  => self::SCHEMA_VERSION,
                'id'              => $device_id,
                'label'           => self::device_label( $payload['device_name'] ?? ( $existing['label'] ?? '' ) ),
                'status'          => 'active',
                'created_at'      => (string) ( $existing['created_at'] ?? $now ),
                'updated_at'      => $now,
                'last_used_at'    => $now,
                'last_success_at' => (string) ( $existing['last_success_at'] ?? '' ),
                'last_failure_at' => '',
                'failure_count'   => 0,
                'expires_at'      => self::normalize_expiration( $payload['expirationTime'] ?? ( $existing['expires_at'] ?? null ) ),
            ]
        );

        if ( null === $existing_index ) $devices[] = $record;
        else $devices[ $existing_index ] = $record;

        $this->release_from_other_accounts( $user_id, $device_id, $validated['endpoint'] );
        $this->save( $user_id, $devices );

        return [
            'success' => true,
            'device'  => $this->redact( $record ),
        ];
    }

    public function list_devices( $user_id ) {
        return array_map( [ $this, 'redact' ], $this->load( (int) $user_id, true ) );
    }

    public function revoke( $user_id, $device_id ) {
        $user_id = (int) $user_id;
        $device_id = self::normalize_device_id( $device_id );
        if ( $device_id === '' ) {
            return new WP_Error( 'invalid_push_device', 'A valid device identifier is required.', [ 'status' => 400 ] );
        }

        $devices = $this->load( $user_id, true );
        $remaining = array_values( array_filter( $devices, static function( $device ) use ( $device_id ) {
            return ! hash_equals( (string) $device['id'], $device_id );
        } ) );

        if ( count( $remaining ) === count( $devices ) ) {
            return new WP_Error( 'push_device_not_found', 'That notification device is no longer registered.', [ 'status' => 404 ] );
        }

        $this->save( $user_id, $remaining );
        return [ 'success' => true, 'revoked' => $device_id ];
    }

    /**
     * The devices a notification goes to. Without ids, a device marked as failing is left out until
     * its daily retry is due. With ids, only those devices are returned, failing or not.
     */
    public function transport_devices( $user_id, $only_device_id = [] ) {
        $requested = array_values( array_filter( (array) $only_device_id, static function( $value ) {
            return (string) $value !== '';
        } ) );
        $only = [];
        foreach ( $requested as $candidate ) {
            $device_id = self::normalize_device_id( $candidate );
            if ( $device_id !== '' ) $only[] = $device_id;
        }
        if ( $requested !== [] && $only === [] ) return [];

        $result = [];
        $devices = $this->load( (int) $user_id, true );
        $now = time();
        foreach ( $devices as $device ) {
            if ( $only !== [] && ! in_array( (string) $device['id'], $only, true ) ) continue;
            if ( $only === [] && self::waiting_for_daily_retry( $device, $now ) ) continue;
            if ( self::expiration_is_expired( $device['expires_at'] ?? '', $now ) ) continue;
            $result[] = [
                'id'              => (string) $device['id'],
                'endpoint'        => (string) $device['endpoint'],
                'keys'            => [
                    'p256dh' => (string) $device['keys']['p256dh'],
                    'auth'   => (string) $device['keys']['auth'],
                ],
                'contentEncoding' => (string) $device['contentEncoding'],
            ];
        }
        return $result;
    }

    public function record_delivery( $user_id, $endpoint, $success, $expired = false ) {
        $device_id = self::device_id( (string) $endpoint );
        $devices = $this->load( (int) $user_id, false );
        $now = current_time( 'mysql', true );
        $changed = false;

        foreach ( $devices as $index => $device ) {
            if ( ! hash_equals( (string) ( $device['id'] ?? '' ), $device_id ) ) continue;
            if ( $expired ) {
                unset( $devices[ $index ] );
                $changed = true;
            } elseif ( $success ) {
                $devices[ $index ]['last_success_at'] = $now;
                $devices[ $index ]['last_used_at'] = $now;
                $devices[ $index ]['failure_count'] = 0;
                $devices[ $index ]['status'] = 'active';
                $changed = true;
            } elseif ( ! self::failed_within_day( $device, time() ) ) {
                // One failure counts per day. The retries of one notification, or a push service
                // that is down for a quarter of an hour, must not add up to the removal threshold.
                $failures = (int) ( $device['failure_count'] ?? 0 ) + 1;
                $devices[ $index ]['last_failure_at'] = $now;
                $devices[ $index ]['failure_count'] = $failures;
                $devices[ $index ]['status'] = $failures >= 5 ? 'failing' : 'active';
                $changed = true;
            }
            break;
        }

        if ( $changed ) $this->save( (int) $user_id, array_values( $devices ) );
    }

    public function prune_user( $user_id ) {
        $devices = $this->load( (int) $user_id, false );
        $before = count( $devices );
        $now = time();
        $stale_before = $now - self::STALE_DAYS * DAY_IN_SECONDS;

        $devices = array_values( array_filter( $devices, function( $device ) use ( $stale_before, $now ) {
            if ( ! is_array( $device ) ) return false;
            if ( is_wp_error( $this->validate_transport( $device ) ) ) return false;
            if ( self::expiration_is_expired( $device['expires_at'] ?? '', $now ) ) return false;
            $last_seen = strtotime( (string) ( $device['last_success_at'] ?: $device['last_used_at'] ?: $device['updated_at'] ?: $device['created_at'] ) . ' UTC' );
            if ( $last_seen && $last_seen < $stale_before ) return false;
            return ! ( (int) ( $device['failure_count'] ?? 0 ) >= 10 );
        } ) );

        if ( count( $devices ) !== $before ) $this->save( (int) $user_id, $devices );
        return $before - count( $devices );
    }

    public function prune_all() {
        global $wpdb;
        $removed = 0;
        $after_user_id = 0;
        do {
            $user_ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT user_id
                 FROM {$wpdb->usermeta}
                 WHERE meta_key = %s AND user_id > %d
                 ORDER BY user_id ASC
                 LIMIT 500",
                self::META_KEY,
                $after_user_id
            ) );
            foreach ( $user_ids as $user_id ) $removed += $this->prune_user( $user_id );
            if ( ! empty( $user_ids ) ) $after_user_id = (int) end( $user_ids );
        } while ( count( $user_ids ) === 500 );
        return $removed;
    }

    private function load( $user_id, $persist_migration ) {
        $raw = get_user_meta( (int) $user_id, self::META_KEY, true );
        if ( ! is_array( $raw ) ) return [];
        $devices = [];
        $migrated = false;

        foreach ( $raw as $item ) {
            if ( ! is_array( $item ) ) {
                $migrated = true;
                continue;
            }
            $validated = $this->validate_transport( $item );
            if ( is_wp_error( $validated ) ) {
                $migrated = true;
                continue;
            }
            $now = current_time( 'mysql', true );
            $record = array_merge( $validated, [
                'schema_version'  => self::SCHEMA_VERSION,
                'id'              => self::device_id( $validated['endpoint'] ),
                'label'           => self::device_label( $item['label'] ?? $item['device_name'] ?? '' ),
                'status'          => in_array( (string) ( $item['status'] ?? 'active' ), [ 'active', 'failing' ], true ) ? (string) ( $item['status'] ?? 'active' ) : 'active',
                'created_at'      => self::mysql_datetime( $item['created_at'] ?? $now, $now ),
                'updated_at'      => self::mysql_datetime( $item['updated_at'] ?? $now, $now ),
                'last_used_at'    => self::mysql_datetime( $item['last_used_at'] ?? $item['updated_at'] ?? $now, $now ),
                'last_success_at' => self::mysql_datetime( $item['last_success_at'] ?? '', '' ),
                'last_failure_at' => self::mysql_datetime( $item['last_failure_at'] ?? '', '' ),
                'failure_count'   => max( 0, min( 100, (int) ( $item['failure_count'] ?? 0 ) ) ),
                'expires_at'      => self::normalize_expiration( $item['expires_at'] ?? $item['expirationTime'] ?? null ),
            ] );
            if ( (int) ( $item['schema_version'] ?? 0 ) !== self::SCHEMA_VERSION ) $migrated = true;
            $devices[ $record['id'] ] = $record;
        }

        $devices = array_values( $devices );
        if ( $persist_migration && $migrated ) $this->save( (int) $user_id, $devices );
        return $devices;
    }

    private function validate_transport( array $payload ) {
        $endpoint = esc_url_raw( trim( (string) ( $payload['endpoint'] ?? '' ) ), [ 'https' ] );
        if (
            $endpoint === ''
            || strlen( $endpoint ) > 2048
            || strtolower( (string) wp_parse_url( $endpoint, PHP_URL_SCHEME ) ) !== 'https'
            || ! wp_parse_url( $endpoint, PHP_URL_HOST )
            || ( function_exists( 'wp_http_validate_url' ) && ! wp_http_validate_url( $endpoint ) )
        ) {
            return new WP_Error( 'invalid_push_endpoint', 'The push endpoint is invalid.', [ 'status' => 400 ] );
        }

        $keys = is_array( $payload['keys'] ?? null ) ? $payload['keys'] : [];
        $p256dh = trim( (string) ( $keys['p256dh'] ?? '' ) );
        $auth = trim( (string) ( $keys['auth'] ?? '' ) );
        if (
            ! preg_match( '/\A[A-Za-z0-9_-]{40,512}\z/', $p256dh )
            || ! preg_match( '/\A[A-Za-z0-9_-]{8,128}\z/', $auth )
        ) {
            return new WP_Error( 'invalid_push_keys', 'The browser push keys are invalid.', [ 'status' => 400 ] );
        }

        $encoding = (string) ( $payload['contentEncoding'] ?? $payload['content_encoding'] ?? 'aes128gcm' );
        if ( ! in_array( $encoding, [ 'aes128gcm', 'aesgcm' ], true ) ) $encoding = 'aes128gcm';

        return [
            'endpoint'        => $endpoint,
            'keys'            => [ 'p256dh' => $p256dh, 'auth' => $auth ],
            'contentEncoding' => $encoding,
        ];
    }

    private function save( $user_id, array $devices ) {
        if ( empty( $devices ) ) {
            delete_user_meta( (int) $user_id, self::META_KEY );
            return;
        }
        update_user_meta( (int) $user_id, self::META_KEY, array_values( $devices ) );
    }

    /** A browser is one device: the account that registers it now takes it from every other account. */
    private function release_from_other_accounts( $user_id, $device_id, $endpoint ) {
        global $wpdb;
        $holders = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND user_id <> %d AND meta_value LIKE %s",
            self::META_KEY,
            (int) $user_id,
            '%' . $wpdb->esc_like( $device_id ) . '%'
        ) );
        foreach ( (array) $holders as $holder_id ) {
            $holder_id = (int) $holder_id;
            $devices = $this->load( $holder_id, false );
            $remaining = array_values( array_filter( $devices, static function( $device ) use ( $device_id, $endpoint ) {
                return ! hash_equals( (string) $device['id'], $device_id ) && (string) $device['endpoint'] !== $endpoint;
            } ) );
            if ( count( $remaining ) !== count( $devices ) ) {
                $this->save( $holder_id, $remaining );
            }
        }
    }

    private function redact( array $device ) {
        return [
            'id'              => (string) $device['id'],
            'label'           => (string) $device['label'],
            'provider'        => strtolower( (string) wp_parse_url( $device['endpoint'], PHP_URL_HOST ) ),
            'status'          => (string) $device['status'],
            'created_at'      => (string) $device['created_at'],
            'updated_at'      => (string) $device['updated_at'],
            'last_success_at' => (string) $device['last_success_at'],
            'last_failure_at' => (string) $device['last_failure_at'],
            'failure_count'   => (int) $device['failure_count'],
            'expires_at'      => (string) $device['expires_at'],
        ];
    }

    public static function device_id( $endpoint ) {
        return substr( hash( 'sha256', (string) $endpoint ), 0, 24 );
    }

    /** Whether the device has a counted failure in the last day. */
    private static function failed_within_day( array $device, $now ) {
        $value = (string) ( $device['last_failure_at'] ?? '' );
        if ( $value === '' ) return false;
        $failed_at = strtotime( $value . ' UTC' );
        return false !== $failed_at && (int) $now - $failed_at < DAY_IN_SECONDS;
    }

    /**
     * A device marked as failing is tried again once a day, until a delivery to it succeeds. One with fewer failures
     * stays in use: a single error of the push service must not silence it, nor turn the retry of that alert into
     * "no device".
     */
    private static function waiting_for_daily_retry( array $device, $now ) {
        return 'failing' === ( $device['status'] ?? 'active' ) && self::failed_within_day( $device, $now );
    }

    private static function normalize_device_id( $device_id ) {
        $device_id = strtolower( trim( (string) $device_id ) );
        return preg_match( '/\A[a-f0-9]{24}\z/', $device_id ) ? $device_id : '';
    }

    private static function device_label( $label ) {
        $label = sanitize_text_field( (string) $label );
        if ( $label === '' ) $label = 'Browser device';
        return function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 80 ) : substr( $label, 0, 80 );
    }

    private static function mysql_datetime( $value, $fallback ) {
        if ( $value === '' || $value === null ) return $fallback;
        $timestamp = strtotime( (string) $value );
        return $timestamp ? gmdate( 'Y-m-d H:i:s', $timestamp ) : $fallback;
    }

    private static function normalize_expiration( $value ) {
        if ( $value === null || $value === '' ) return '';
        $timestamp = is_numeric( $value ) ? (int) floor( (float) $value / 1000 ) : strtotime( (string) $value );
        return $timestamp > 0 ? gmdate( 'Y-m-d H:i:s', $timestamp ) : '';
    }

    private static function expiration_is_expired( $expires_at, $now ) {
        if ( $expires_at === null || trim( (string) $expires_at ) === '' ) return false;
        $timestamp = strtotime( (string) $expires_at . ' UTC' );
        return false !== $timestamp && $timestamp <= (int) $now;
    }
}
