<?php
/** Policy for avoiding invalid Zoom updates to completed historical sessions. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_LMS_Zoom_Historical_Meeting_Policy {
    /**
     * Historical sessions retain their original Zoom meeting records.
     * Moving a past session into the future is not historical and must update Zoom.
     */
    public static function both_dates_past( $old_start, $new_start, $now = null ) {
        $now = null === $now ? time() : (int) $now;
        $old = self::timestamp( $old_start );
        $new = self::timestamp( $new_start );
        return null !== $old && null !== $new && $old <= $now && $new <= $now;
    }

    public static function date_past( $start, $now = null ) {
        $timestamp = self::timestamp( $start );
        return null !== $timestamp && $timestamp <= ( null === $now ? time() : (int) $now );
    }

    private static function timestamp( $value ) {
        if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) return null;
        $timestamp = strtotime( (string) $value . ' UTC' );
        return false === $timestamp ? null : $timestamp;
    }
}
