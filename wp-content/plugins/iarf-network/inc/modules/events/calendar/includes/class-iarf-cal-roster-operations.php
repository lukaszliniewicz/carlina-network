<?php
/**
 * Local-date duty-roster operations.
 *
 * Duty periods are all-day local periods.  The database continues to store
 * their inclusive UTC start/end instants; this service is the one place that
 * translates the explicit local-date contract at the REST boundary.
 */
class IARF_Cal_Roster_Operations {
    const PERIOD_TYPES = array( 'daily', 'weekly', 'monthly' );

    public static function local_period( $local_date, $timezone, $period_type ) {
        if ( ! in_array( $period_type, self::PERIOD_TYPES, true ) ) {
            return new WP_Error( 'rest_invalid_period_type', __( 'Period type must be daily, weekly, or monthly.', 'iarf-network' ), array( 'status' => 400 ) );
        }
        $timezone = is_string( $timezone ) ? iarf_canonical_iana_timezone( $timezone ) : '';
        if ( '' === $timezone ) {
            return new WP_Error( 'rest_invalid_timezone', __( 'An IANA timezone is required for duty periods.', 'iarf-network' ), array( 'status' => 400 ) );
        }
        if ( ! is_string( $local_date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $local_date ) ) {
            return new WP_Error( 'rest_invalid_local_date', __( 'Duty-period start_date must be an ISO local date (YYYY-MM-DD).', 'iarf-network' ), array( 'status' => 400 ) );
        }

        try {
            $tz = new DateTimeZone( $timezone );
            $start = DateTimeImmutable::createFromFormat( '!Y-m-d', $local_date, $tz );
            $errors = DateTimeImmutable::getLastErrors();
            if ( ! $start || ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) || $start->format( 'Y-m-d H:i:s' ) !== $local_date . ' 00:00:00' ) {
                return new WP_Error( 'rest_invalid_local_date', __( 'The supplied local date cannot be represented at local midnight in that timezone.', 'iarf-network' ), array( 'status' => 400 ) );
            }

            if ( $period_type === 'daily' ) {
                $end_day = $start;
            } elseif ( $period_type === 'weekly' ) {
                // Keep the supplied weekday; a roster is not implicitly Monday-based.
                $end_day = $start->modify( '+6 days' );
            } else {
                // Calendar-month periods retain the supplied/existing sequence.  A
                // non-first anchor intentionally produces an initial partial month.
                $end_day = $start->modify( 'last day of this month' );
            }
            $end = $end_day->setTime( 23, 59, 59 );
            if ( $end->format( 'Y-m-d H:i:s' ) !== $end_day->format( 'Y-m-d' ) . ' 23:59:59' ) {
                return new WP_Error( 'rest_invalid_local_date', __( 'The supplied local date cannot be represented at the local end of day in that timezone.', 'iarf-network' ), array( 'status' => 400 ) );
            }
            $utc = new DateTimeZone( 'UTC' );
            return array(
                'local_start_date' => $start->format( 'Y-m-d' ),
                'local_end_date'   => $end->format( 'Y-m-d' ),
                'start_local'      => $start->format( 'Y-m-d H:i:s' ),
                'end_local'        => $end->format( 'Y-m-d H:i:s' ),
                'start_utc'        => $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
                'end_utc'          => $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
                'timezone'         => $timezone,
                'period_type'      => $period_type,
            );
        } catch ( Exception $e ) {
            return new WP_Error( 'rest_invalid_local_date', __( 'Invalid local date or timezone.', 'iarf-network' ), array( 'status' => 400 ) );
        }
    }

    /**
     * Read a local date and time as the calendar app sends it: YYYY-MM-DDTHH:mm,
     * with seconds allowed, in the item's own zone. Offsets, spaces and wall-clock
     * times that do not exist in that zone are refused. $field names the value in
     * the refusal, so the caller can say which of its times was unreadable.
     *
     * @return DateTime|WP_Error
     */
    public static function local_datetime( $value, DateTimeZone $zone, $field ) {
        if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/', $value ) ) {
            return self::invalid_datetime( $field );
        }
        $format = 16 === strlen( $value ) ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
        $local = DateTime::createFromFormat( '!' . $format, $value, $zone );
        if ( ! $local || $local->format( $format ) !== $value ) {
            return self::invalid_datetime( $field );
        }
        return $local;
    }

    /**
     * The wall-clock length of an item, in seconds, from its local start to its local end. The clock
     * readings are compared as if both were UTC, so a daylight-saving change between them adds nothing.
     */
    public static function local_span( DateTime $start, DateTime $end ) {
        return self::wall_clock_seconds( $end ) - self::wall_clock_seconds( $start );
    }

    /**
     * The local end of an item that starts at $start and keeps a span's wall-clock length. A repeated item
     * keeps its clock times across a change of daylight saving, and an item moved to another hour keeps its
     * length.
     */
    public static function local_span_end( DateTime $start, int $span ) {
        $end_wall_clock = gmdate( 'Y-m-d H:i:s', self::wall_clock_seconds( $start ) + $span );
        return new DateTime( $end_wall_clock, $start->getTimezone() );
    }

    private static function wall_clock_seconds( DateTime $local ) {
        return ( new DateTime( $local->format( 'Y-m-d H:i:s' ), new DateTimeZone( 'UTC' ) ) )->getTimestamp();
    }

    private static function invalid_datetime( $field ) {
        return new WP_Error(
            'rest_invalid_param',
            sprintf(
                /* translators: %s: name of the field whose value could not be read, for example sessions[1].date. */
                __( 'Invalid parameter(s): %s. Send a local date and time as YYYY-MM-DDTHH:mm in the item\'s timezone.', 'iarf-network' ),
                $field
            ),
            array( 'status' => 400, 'params' => array( $field => 'invalid' ) )
        );
    }

    public static function next_period_start( array $period ) {
        try {
            $end = new DateTimeImmutable( $period['end_local'], new DateTimeZone( $period['timezone'] ) );
            return $end->modify( '+1 day' )->format( 'Y-m-d' );
        } catch ( Exception $e ) {
            return null;
        }
    }

    public static function overlaps( $roster_id, array $period, $exclude_item_id = 0 ) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_roster_items';
        $sql = "SELECT * FROM $table WHERE roster_id = %d AND item_type = 'single' AND date <= %s AND COALESCE(end_date, date) >= %s";
        $args = array( (int) $roster_id, $period['end_utc'], $period['start_utc'] );
        if ( $exclude_item_id ) {
            $sql .= ' AND id != %d';
            $args[] = (int) $exclude_item_id;
        }
        return $wpdb->get_results( $wpdb->prepare( $sql, ...$args ) );
    }

    public static function period_for_item( $item ) {
        if ( empty( $item->date ) || empty( $item->timezone ) ) return null;
        try {
            $tz = new DateTimeZone( $item->timezone );
            $start = ( new DateTimeImmutable( $item->date, new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
            $end_source = ! empty( $item->end_date ) ? $item->end_date : $item->date;
            $end = ( new DateTimeImmutable( $end_source, new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
            return array(
                'id'               => (int) $item->id,
                'local_start_date' => $start->format( 'Y-m-d' ),
                'local_end_date'   => $end->format( 'Y-m-d' ),
                'start_local'      => $start->format( 'Y-m-d H:i:s' ),
                'end_local'        => $end->format( 'Y-m-d H:i:s' ),
                'start_utc'        => ( new DateTimeImmutable( $item->date, new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s' ),
                'end_utc'          => ( new DateTimeImmutable( $end_source, new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s' ),
                'timezone'         => $item->timezone,
            );
        } catch ( Exception $e ) {
            return null;
        }
    }
}
