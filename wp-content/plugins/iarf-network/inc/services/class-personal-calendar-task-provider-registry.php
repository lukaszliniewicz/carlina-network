<?php
/**
 * Optional task-deadline projection boundary for the personal calendar.
 *
 * Network deliberately does not know how a task plugin stores work. A task
 * integration registers a provider and returns only deadlines the current
 * actor is allowed to see. An empty registry is a supported, healthy state.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Personal_Calendar_Task_Provider_Registry {
    const REGISTER_ACTION = 'iarf_personal_calendar_register_task_deadline_providers';
    const PROVIDERS_FILTER = 'iarf_personal_calendar_task_deadline_providers';

    /** @var array<string,mixed> */
    private static $providers = array();
    private static $bootstrapped = false;

    /**
     * Register a provider using the stable Network integration contract.
     *
     * Providers may be objects exposing list_for_range(), callables, or an
     * array containing list_callback. The callback receives actor ID and UTC
     * MySQL range boundaries and must return actor-authorized raw deadlines.
     */
    public static function register_provider( $provider_key, $provider ) {
        $provider_key = self::normalize_provider_key( $provider_key );
        if ( ! $provider_key || ! self::provider_callback( $provider ) ) return false;
        self::$providers[ $provider_key ] = $provider;
        return true;
    }

    /** Short alias for integrations that use a registry-style API. */
    public static function register( $provider_key, $provider ) {
        return self::register_provider( $provider_key, $provider );
    }

    /**
     * Return registered provider metadata without invoking providers.
     */
    public static function providers() {
        self::bootstrap();
        $providers = self::$providers;
        if ( function_exists( 'apply_filters' ) ) {
            /**
             * Filters the task deadline providers that feed the personal calendar. Return an array keyed by provider
             * name; entries with a bad key or no usable callback are dropped.
             */
            $providers = apply_filters( self::PROVIDERS_FILTER, $providers );
        }
        if ( ! is_array( $providers ) ) return array();
        $normalized = array();
        foreach ( $providers as $provider_key => $provider ) {
            $provider_key = self::normalize_provider_key( $provider_key );
            if ( $provider_key && self::provider_callback( $provider ) ) {
                $normalized[ $provider_key ] = $provider;
            }
        }
        return $normalized;
    }

    /**
     * Describe optional task capability for API metadata.
     */
    public static function capabilities() {
        $providers = self::providers();
        $keys = array_keys( $providers );
        $labels = array();
        foreach ( $providers as $key => $provider ) {
            $label = is_array( $provider ) ? (string) ( $provider['label'] ?? '' ) : '';
            $labels[ (string) $key ] = sanitize_text_field( $label ?: (string) $key );
        }
        return array(
            'available' => ! empty( $keys ),
            'providers' => array_values( array_map( 'strval', $keys ) ),
            'labels'    => $labels,
            'source'    => 'registered_provider',
            'reason'    => $keys ? '' : 'No task deadline provider is registered.',
        );
    }

    /**
     * Collect normalized deadlines from all registered providers.
     *
     * Invalid rows are dropped rather than allowed to weaken the calendar's
     * actor/range/status contract. Provider failures are isolated so one
     * optional integration cannot make the personal calendar unavailable.
     */
    public static function list_for_range( $user_id, $from_mysql, $to_mysql ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) return array();

        $from = self::parse_utc( $from_mysql );
        $to = self::parse_utc( $to_mysql );
        if ( ! $from || ! $to || $to <= $from ) return array();

        $deadlines = array();
        foreach ( self::providers() as $provider_key => $provider ) {
            $callback = self::provider_callback( $provider );
            if ( ! $callback ) continue;
            try {
                $rows = call_user_func( $callback, $user_id, $from_mysql, $to_mysql );
            } catch ( Throwable $error ) {
                continue;
            }
            if ( is_wp_error( $rows ) || ! is_array( $rows ) ) continue;
            if ( isset( $rows['items'] ) && is_array( $rows['items'] ) ) $rows = $rows['items'];
            foreach ( $rows as $row ) {
                $normalized = self::normalize_deadline( $row, $provider_key, $user_id, $from, $to );
                if ( $normalized ) $deadlines[] = $normalized;
            }
        }

        usort( $deadlines, static function( $left, $right ) {
            $date_order = strcmp( (string) $left['due_at'], (string) $right['due_at'] );
            return 0 !== $date_order ? $date_order : strcmp( (string) $left['id'], (string) $right['id'] );
        } );
        $unique = array();
        foreach ( $deadlines as $deadline ) $unique[ $deadline['id'] ] = $deadline;
        return array_values( $unique );
    }

    private static function bootstrap() {
        if ( self::$bootstrapped ) return;
        self::$bootstrapped = true;
        if ( function_exists( 'do_action' ) ) {
            /**
             * Fires once, when task deadline providers are first needed, so that plugins can register one. Call
             * register_provider() on the registry class passed.
             */
            do_action( self::REGISTER_ACTION, __CLASS__ );
        }
    }

    private static function normalize_provider_key( $provider_key ) {
        $provider_key = strtolower( trim( (string) $provider_key ) );
        return preg_match( '/^[a-z0-9][a-z0-9_-]{0,47}$/', $provider_key ) ? $provider_key : '';
    }

    private static function provider_callback( $provider ) {
        if ( is_array( $provider ) && ! empty( $provider['list_callback'] ) && is_callable( $provider['list_callback'] ) ) {
            return $provider['list_callback'];
        }
        if ( is_object( $provider ) && is_callable( array( $provider, 'list_for_range' ) ) ) {
            return array( $provider, 'list_for_range' );
        }
        return is_callable( $provider ) ? $provider : null;
    }

    private static function normalize_deadline( $row, $provider_key, $user_id, DateTimeImmutable $from, DateTimeImmutable $to ) {
        if ( ! is_array( $row ) && ! is_object( $row ) ) return null;
        $row = (array) $row;
        if (
            array_key_exists( 'authorized', $row )
            && in_array( $row['authorized'], array( false, 0, '0', 'false', 'no' ), true )
        ) return null;
        foreach ( array( 'user_id', 'owner_user_id', 'actor_id' ) as $owner_field ) {
            if ( isset( $row[ $owner_field ] ) && absint( $row[ $owner_field ] ) !== $user_id ) return null;
        }

        $external_id = (string) ( $row['external_id'] ?? $row['task_id'] ?? $row['id'] ?? '' );
        if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/', $external_id ) ) return null;
        $title = sanitize_text_field( (string) ( $row['title'] ?? $row['name'] ?? '' ) );
        if ( '' === $title ) return null;

        $status = strtolower( trim( (string) ( $row['status'] ?? '' ) ) );
        $status = str_replace( array( '-', ' ' ), '_', $status );
        if ( ! in_array( $status, array( 'open', 'in_progress' ), true ) ) return null;

        $all_day = ! empty( $row['all_day'] );
        $timezone = sanitize_text_field( (string) ( $row['timezone'] ?? 'UTC' ) );
        if ( ! self::valid_timezone( $timezone ) ) return null;
        $due_value = (string) ( $row['due_at'] ?? $row['due'] ?? $row['deadline'] ?? '' );
        if ( '' === $due_value ) return null;
        $due_date = $all_day ? substr( $due_value, 0, 10 ) : '';
        if ( $all_day && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due_date ) ) return null;
        $due = self::parse_date( $due_value, $timezone );
        if ( ! $due ) return null;
        if ( $all_day ) {
            $due_end = $due->modify( '+1 day' );
            if ( $due >= $to || $due_end <= $from ) return null;
        } elseif ( $due < $from || $due >= $to ) {
            return null;
        }

        $action_url = esc_url_raw( (string) ( $row['action_url'] ?? '' ) );
        if ( $action_url && ! preg_match( '#^https?://#i', $action_url ) ) return null;
        $id = 'task:' . $provider_key . ':' . $external_id;
        return array(
            'id'          => $id,
            'provider'    => $provider_key,
            'external_id' => $external_id,
            'title'       => $title,
            'description' => wp_trim_words( wp_strip_all_tags( (string) ( $row['description'] ?? '' ) ), 36, '…' ),
            'due_at'      => $due->format( 'Y-m-d\\TH:i:s\\Z' ),
            'due_date'    => $due_date,
            'all_day'     => $all_day,
            'timezone'    => $timezone,
            'action_url'  => $action_url,
            'status'      => $status,
            'external_title'  => sanitize_text_field( (string) ( $row['external_title'] ?? '' ) ),
            'external_hidden' => ! empty( $row['external_hidden'] ),
        );
    }

    private static function parse_date( $value, $timezone ) {
        try {
            $value = trim( (string) $value );
            $zone = new DateTimeZone( $timezone );
            if ( preg_match( '/(?:Z|[+-]\\d{2}:?\\d{2})$/i', $value ) ) {
                return ( new DateTimeImmutable( $value ) )->setTimezone( new DateTimeZone( 'UTC' ) );
            }
            return ( new DateTimeImmutable( $value, $zone ) )->setTimezone( new DateTimeZone( 'UTC' ) );
        } catch ( Exception $error ) {
            return null;
        }
    }

    private static function parse_utc( $value ) {
        try {
            return ( new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );
        } catch ( Exception $error ) {
            return null;
        }
    }

    private static function valid_timezone( $timezone ) {
        static $valid = null;
        if ( null === $valid ) $valid = array_fill_keys( DateTimeZone::listIdentifiers(), true );
        return isset( $valid[ (string) $timezone ] ) || 'UTC' === $timezone;
    }
}
