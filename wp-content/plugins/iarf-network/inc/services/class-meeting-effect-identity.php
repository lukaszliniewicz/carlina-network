<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Stable resource identities shared by direct commands and poll completion. */
final class IARF_Meeting_Effect_Identity {
    public static function called_poll( int $poll_id, int $meeting_id, string $selected_option, string $selected_start_at ): string {
        return hash( 'sha256', implode( '|', [
            'iarf-poll-completion-v1', $poll_id, $meeting_id, $selected_option, $selected_start_at,
        ] ) );
    }

    public static function effect( string $call_identity, string $effect ): string {
        return hash( 'sha256', $call_identity . '|effect|' . $effect );
    }

    /** @return string|WP_Error */
    public static function zoom_for_meeting( $meeting, string $site_scope ) {
        if ( ! is_object( $meeting ) ) {
            return self::invalid();
        }
        $meeting_id = self::positive_id( $meeting->id ?? null );
        $group_id = self::positive_id( $meeting->group_id ?? null );
        if ( null === $meeting_id || null === $group_id ) return self::invalid();
        $timestamp = is_string( $meeting->start_at ?? null ) ? strtotime( $meeting->start_at ) : false;
        if ( false === $timestamp ) return self::invalid();
        $start_at = gmdate( 'Y-m-d H:i:s', $timestamp );
        $raw_poll_id = $meeting->scheduling_poll_id ?? 0;
        $poll_id = self::positive_id( $raw_poll_id );
        if ( null !== $poll_id ) {
            $option = $meeting->scheduled_poll_option ?? '';
            if ( ! is_string( $option ) && ! is_int( $option ) ) return self::invalid();
            return self::effect( self::called_poll(
                $poll_id, $meeting_id, (string) $option, $start_at
            ), 'zoom' );
        }
        if ( 0 !== $raw_poll_id && '0' !== $raw_poll_id && '' !== $raw_poll_id ) return self::invalid();
        if ( '' === trim( $site_scope ) ) return self::invalid();

        return hash( 'sha256', implode( '|', [
            'iarf-meeting-zoom-v1', $site_scope, $group_id, $meeting_id, $start_at,
        ] ) );
    }

    private static function positive_id( $value ) {
        if ( is_int( $value ) ) return $value > 0 ? $value : null;
        if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) return null;
        $digits = ltrim( $value, '0' );
        $limit = (string) PHP_INT_MAX;
        if ( '' === $digits || strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) return null;
        return (int) $digits;
    }

    private static function invalid() {
        return new WP_Error(
            'meeting_zoom_identity_invalid',
            __( 'Could not identify the meeting Zoom request.', 'iarf-network' ),
            [ 'status' => 409, 'retryable' => false ]
        );
    }
}
