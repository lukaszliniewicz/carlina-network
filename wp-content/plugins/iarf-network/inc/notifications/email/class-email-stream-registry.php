<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The application-level meaning of an outbound email.
 *
 * Streams deliberately do not contain provider configuration.  A stream
 * chooses policy and a visible identity; a transport only submits the
 * resulting envelope.
 */
class IARF_Email_Stream_Registry {
    private static $streams = null;

    public static function all() {
        if ( null === self::$streams ) {
            self::$streams = [
                'account' => [
                    'key' => 'account',
                    'identity' => 'account',
                    'optional' => false,
                    'reply_mode' => 'fixed',
                    'one_click' => false,
                ],
                'security' => [
                    'key' => 'security',
                    'identity' => 'account',
                    'optional' => false,
                    'reply_mode' => 'fixed',
                    'one_click' => false,
                ],
                'conversation' => [
                    'key' => 'conversation',
                    'identity' => 'notifications',
                    'optional' => true,
                    'reply_mode' => 'capability',
                    'one_click' => false,
                ],
                'activity' => [
                    'key' => 'activity',
                    'identity' => 'notifications',
                    'optional' => true,
                    'reply_mode' => 'capability',
                    'one_click' => false,
                ],
                'library_share' => [
                    'key' => 'library_share',
                    'identity' => 'notifications',
                    'optional' => true,
                    'reply_mode' => 'fixed',
                    'one_click' => false,
                ],
                'coursework' => [
                    'key' => 'coursework',
                    'identity' => 'notifications',
                    'optional' => true,
                    'reply_mode' => 'fixed',
                    'one_click' => true,
                ],
                'reminder' => [
                    'key' => 'reminder',
                    'identity' => 'notifications',
                    'optional' => true,
                    'reply_mode' => 'fixed',
                    'one_click' => false,
                ],
                'scheduling_poll' => [
                    'key' => 'scheduling_poll',
                    'identity' => 'updates',
                    'optional' => true,
                    'reply_mode' => 'fixed',
                    'one_click' => true,
                ],
                'digest' => [
                    'key' => 'digest',
                    'identity' => 'updates',
                    'optional' => true,
                    'reply_mode' => 'fixed',
                    'one_click' => true,
                ],
                'calendar_subscription' => [
                    'key' => 'calendar_subscription',
                    'identity' => 'updates',
                    'optional' => true,
                    'reply_mode' => 'fixed',
                    'one_click' => true,
                ],
                'newsletter' => [
                    'key' => 'newsletter',
                    'identity' => 'newsletter',
                    'optional' => true,
                    'reply_mode' => 'fixed',
                    'one_click' => true,
                ],
                'operational_roster' => [
                    'key' => 'operational_roster',
                    'identity' => 'account',
                    'optional' => false,
                    'reply_mode' => 'fixed',
                    'one_click' => false,
                ],
            ];
        }

        return self::$streams;
    }

    public static function keys() {
        return array_keys( self::all() );
    }

    public static function has( $key ) {
        $key = self::normalize_key( $key );
        return isset( self::all()[ $key ] );
    }

    /**
     * A mandatory stream is application-critical mail that cannot be
     * disabled by deployment settings or an administrator.
     */
    public static function is_mandatory( $key ) {
        $stream = self::get( $key );
        return is_array( $stream ) && empty( $stream['optional'] );
    }

    public static function mandatory_keys() {
        $keys = [];
        foreach ( self::all() as $key => $stream ) {
            if ( empty( $stream['optional'] ) ) $keys[] = $key;
        }
        return $keys;
    }

    public static function get( $key ) {
        $key = self::normalize_key( $key );
        return self::all()[ $key ] ?? null;
    }

    public static function default_stream() {
        return 'activity';
    }

    public static function reset_for_tests() {
        self::$streams = null;
    }

    private static function normalize_key( $key ) {
        $key = (string) $key;
        return function_exists( 'sanitize_key' )
            ? sanitize_key( $key )
            : strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $key ) );
    }
}
