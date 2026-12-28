<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Catalogue grouping is presentation, never enrolment/completion or publication authority. */
final class IARF_LMS_Catalogue_Presentation {
    const OVERRIDES_OPTION = 'iarf_lms_catalogue_group_overrides';

    public static function overrides() {
        $raw = get_option( self::OVERRIDES_OPTION, array() );
        if ( ! is_array( $raw ) ) return array();
        return array_filter( $raw, static function ( $group ) { return in_array( $group, array( 'current', 'past' ), true ); } );
    }

    public static function group( $course, $now = null, $override = 'auto' ) {
        $course = (array) $course;
        if ( in_array( $override, array( 'current', 'past' ), true ) ) return $override;
        if ( ! empty( $course['is_completed'] ) ) return 'past';
        $type = $course['type'] ?? '';
        if ( 'self-paced' === $type ) return 'past';
        // Open-ended discussion series can be between scheduled sessions.
        if ( 'series' === $type ) return 'current';
        $now = null === $now ? time() : (int) $now;
        $next = self::end_of_day( $course['next_session_date'] ?? '', $course['timezone'] ?? 'UTC' );
        if ( null !== $next && $next >= $now ) return 'current';
        $last = $course['last_session_date'] ?? '';
        if ( ! $last && in_array( $type, array( 'webinar', 'event' ), true ) ) $last = $course['first_session_date'] ?? '';
        $end = self::end_of_day( $last, $course['timezone'] ?? 'UTC' );
        return null !== $end && $end < $now ? 'past' : 'current';
    }

    /** Preserve the API's array/object shape, including errors and nulls. */
    public static function annotate( $course, $overrides = null ) {
        if ( ! is_array( $course ) && ! is_object( $course ) ) return $course;
        if ( function_exists( 'is_wp_error' ) && is_wp_error( $course ) ) return $course;
        $row = (array) $course;
        if ( empty( $row['id'] ) ) return $course;
        $overrides = null === $overrides ? self::overrides() : $overrides;
        $override = $overrides[ (int) $row['id'] ] ?? 'auto';
        $group = self::group( $row, null, $override );
        if ( is_object( $course ) ) {
            $course->catalogue_group = $group;
            $course->catalogue_group_override = $override;
        } else {
            $course['catalogue_group'] = $group;
            $course['catalogue_group_override'] = $override;
        }
        return $course;
    }

    /** Upcoming sessions first; stable ties preserve the source's editorial order. */
    public static function sort_running( $courses, $now = null ) {
        $now = null === $now ? time() : (int) $now;
        usort( $courses, static function ( $a, $b ) use ( $now ) {
            return self::next_session_timestamp( $a, $now ) <=> self::next_session_timestamp( $b, $now );
        } );
        return $courses;
    }

    private static function next_session_timestamp( $course, $now ) {
        $row = (array) $course;
        foreach ( array( 'next', 'first' ) as $which ) {
            $timestamp = self::session_timestamp( $row[ $which . '_session_time' ] ?? '' );
            if ( null === $timestamp ) $timestamp = self::session_timestamp( $row[ $which . '_session_date' ] ?? '' );
            if ( null !== $timestamp && $timestamp >= $now ) return $timestamp;
        }
        return PHP_INT_MAX;
    }

    /** Database date fields are UTC; ISO offsets retain their explicit instant. */
    private static function session_timestamp( $raw ) {
        if ( ! is_string( $raw ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?)?$/D', $raw, $parts ) ) return null;
        if ( ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] )
            || (int) ( $parts[4] ?? 0 ) > 23 || (int) ( $parts[5] ?? 0 ) > 59 || (int) ( $parts[6] ?? 0 ) > 59 ) return null;
        try { return ( new DateTimeImmutable( $raw, new DateTimeZone( 'UTC' ) ) )->getTimestamp(); }
        catch ( Throwable $error ) { return null; }
    }

    /**
     * The last second of the course-zone day that a session falls on. A UTC date-time is converted to the course zone
     * first, so a session late in one UTC day can fall on the next local day. A bare date is already a day in the course zone.
     */
    private static function end_of_day( $raw, $timezone ) {
        if ( ! is_string( $raw ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/', $raw, $matches ) ) return null;
        if ( ! checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] ) ) return null;
        try { $zone = new DateTimeZone( is_string( $timezone ) && $timezone ? $timezone : 'UTC' ); }
        catch ( Throwable $error ) { $zone = new DateTimeZone( 'UTC' ); }
        $day = substr( $raw, 0, 10 );
        $instant = strlen( $raw ) > 10 ? self::session_timestamp( $raw ) : null;
        if ( null !== $instant ) $day = ( new DateTimeImmutable( '@' . $instant ) )->setTimezone( $zone )->format( 'Y-m-d' );
        return ( new DateTimeImmutable( $day . ' 23:59:59', $zone ) )->getTimestamp();
    }
}
