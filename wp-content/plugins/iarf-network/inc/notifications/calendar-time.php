<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The zone a member's calendar times are counted and read in: the member's own
 * zone, or the item's zone when the member's zone is unknown, never UTC.
 */
function iarf_calendar_member_zone( int $user_id, string $item_zone ): string {
    $item_zone = iarf_canonical_iana_timezone( $item_zone );
    if ( '' === $item_zone ) $item_zone = 'UTC';
    $member = iarf_member_message_timezone( $user_id );
    return 'utc' === $member['source'] ? $item_zone : $member['zone'];
}

/**
 * How a calendar time reads in a message to one member: the member's own zone
 * first, then the item's own clock time and zone in brackets when they differ.
 * A span is read from its start to its end. The item's zone stands in when the
 * member's zone is unknown, never UTC. An all-day item is named by its date
 * alone. Call it inside the recipient's mail locale.
 *
 * @param string $start     UTC instant (Y-m-d H:i:s), or the date (Y-m-d) of an all-day item.
 * @param bool   $all_day   Whether $start is a date.
 * @param string $item_zone IANA zone of the item, or '' when it has none.
 * @param int    $user_id   Recipient, or 0.
 * @param string $end       Optional end, in the same form as $start.
 */
function iarf_calendar_time_wording( string $start, bool $all_day, string $item_zone, int $user_id, string $end = '' ): string {
    $item_zone = iarf_canonical_iana_timezone( $item_zone );
    if ( '' === $item_zone ) $item_zone = 'UTC';

    if ( $all_day ) {
        $first_day = substr( $start, 0, 10 );
        $last_day = substr( $end, 0, 10 );
        if ( '' === $last_day || $last_day === $first_day ) return iarf_calendar_day_wording( $first_day );
        return sprintf( __( '%1$s to %2$s', 'iarf-network' ), iarf_calendar_day_wording( $first_day ), iarf_calendar_day_wording( $last_day ) );
    }

    $member = new DateTimeZone( iarf_calendar_member_zone( $user_id, $item_zone ) );
    $item = new DateTimeZone( $item_zone );
    $from = new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) );
    $to = '' === $end ? null : new DateTimeImmutable( $end, new DateTimeZone( 'UTC' ) );
    $label = iarf_calendar_span_wording( $from, $to, $member );
    if ( iarf_calendar_span_key( $from, $to, $member, 'Y-m-d H:i' ) !== iarf_calendar_span_key( $from, $to, $item, 'Y-m-d H:i' ) ) {
        $with_date = iarf_calendar_span_key( $from, $to, $member, 'Y-m-d' ) !== iarf_calendar_span_key( $from, $to, $item, 'Y-m-d' );
        $label .= ' (' . iarf_calendar_span_wording( $from, $to, $item, $with_date ) . ')';
    }

    return $label;
}

/**
 * When something happened, such as a message that was sent: the recipient's own clock and zone,
 * or UTC while their zone is unknown. Call it inside the recipient's mail locale.
 */
function iarf_mail_moment_wording( int $timestamp, int $user_id ): string {
    $zone = new DateTimeZone( iarf_calendar_member_zone( $user_id, '' ) );
    return iarf_calendar_span_wording( new DateTimeImmutable( '@' . $timestamp ), null, $zone );
}

function iarf_calendar_day_wording( string $day ): string {
    $instant = new DateTimeImmutable( $day . ' 00:00:00', new DateTimeZone( 'UTC' ) );
    return wp_date( _x( 'D, M j, Y', 'date of an all-day item in a mail', 'iarf-network' ), $instant->getTimestamp(), new DateTimeZone( 'UTC' ) );
}

/**
 * A time or a span in one zone. The date is left out of a bracketed reading whose
 * days match the member's own; the clock and zone stay.
 */
function iarf_calendar_span_wording( DateTimeImmutable $from, ?DateTimeImmutable $to, DateTimeZone $zone, bool $with_date = true ): string {
    $dated = _x( 'D, M j, Y g:i A T', 'digest date and time', 'iarf-network' );
    $clock = _x( 'g:i A T', 'time of day with its zone in a mail', 'iarf-network' );
    $first = wp_date( $with_date ? $dated : $clock, $from->getTimestamp(), $zone );
    if ( null === $to ) return $first;

    $same_day = $from->setTimezone( $zone )->format( 'Y-m-d' ) === $to->setTimezone( $zone )->format( 'Y-m-d' );
    $last = wp_date( $with_date && ! $same_day ? $dated : $clock, $to->getTimestamp(), $zone );
    return sprintf( __( '%1$s to %2$s', 'iarf-network' ), $first, $last );
}

/** The local form of a span in one zone, to tell whether two zones show the same clock or day. */
function iarf_calendar_span_key( DateTimeImmutable $from, ?DateTimeImmutable $to, DateTimeZone $zone, string $format ): string {
    return $from->setTimezone( $zone )->format( $format ) . '|'
        . ( null === $to ? '' : $to->setTimezone( $zone )->format( $format ) );
}
