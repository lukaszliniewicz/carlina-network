<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The one writer for iCalendar files (RFC 5545): text escaping, folding to 75 octets, CRLF line endings and the
 * order of the VEVENT properties. Each caller keeps what its file says: its events, their dates, and which optional
 * properties an event has.
 */
final class IARF_ICS_Writer {
    /**
     * A whole calendar.
     *
     * @param string[]             $envelope Lines between VERSION and the first event, such as PRODID and CALSCALE. The caller escapes any text in them.
     * @param array<int, array>    $events   Events as event() takes them.
     */
    public static function calendar( array $envelope, array $events ): string {
        $lines = array_merge( array( 'BEGIN:VCALENDAR', 'VERSION:2.0' ), $envelope );
        foreach ( $events as $event ) {
            $lines = array_merge( $lines, self::event( $event ) );
        }
        $lines[] = 'END:VCALENDAR';
        return self::document( $lines );
    }

    /**
     * One VEVENT as unfolded lines. The text fields (summary, description, location, categories) are escaped here;
     * uid, stamp, start, end, url, status and transp are written as given. A null optional field is left out.
     *
     * @param array<string, mixed> $fields
     * @return string[]
     */
    public static function event( array $fields ): array {
        $date  = ! empty( $fields['all_day'] ) ? ';VALUE=DATE' : '';
        $lines = array(
            'BEGIN:VEVENT',
            'UID:' . (string) $fields['uid'],
            'DTSTAMP:' . (string) $fields['stamp'],
        );
        if ( isset( $fields['sequence'] ) ) {
            $lines[] = 'SEQUENCE:' . (int) $fields['sequence'];
        }
        $lines[] = 'DTSTART' . $date . ':' . (string) $fields['start'];
        $lines[] = 'DTEND' . $date . ':' . (string) $fields['end'];
        $lines[] = 'SUMMARY:' . self::text( $fields['summary'] );
        if ( isset( $fields['description'] ) ) {
            $lines[] = 'DESCRIPTION:' . self::text( $fields['description'] );
        }
        if ( isset( $fields['location'] ) ) {
            $lines[] = 'LOCATION:' . self::text( $fields['location'] );
        }
        if ( isset( $fields['url'] ) ) {
            $lines[] = 'URL:' . (string) $fields['url'];
        }
        if ( isset( $fields['categories'] ) ) {
            $lines[] = 'CATEGORIES:' . self::text( $fields['categories'] );
        }
        if ( isset( $fields['status'] ) ) {
            $lines[] = 'STATUS:' . (string) $fields['status'];
        }
        if ( isset( $fields['transp'] ) ) {
            $lines[] = 'TRANSP:' . (string) $fields['transp'];
        }
        $lines[] = 'END:VEVENT';
        return $lines;
    }

    /** TEXT value escaping (RFC 5545 3.3.11): the backslash first, then line breaks, then ";" and ",". */
    public static function text( $value ): string {
        $value = str_replace( '\\', '\\\\', (string) $value );
        $value = str_replace( array( "\r\n", "\r", "\n" ), '\\n', $value );
        return str_replace( array( ';', ',' ), array( '\\;', '\\,' ), $value );
    }

    /**
     * Folds a content line into parts of at most 75 octets, each continuation starting with a space. A UTF-8
     * character is never split; a line that is not valid UTF-8 is folded by byte.
     *
     * @return string[]
     */
    public static function fold( string $line ): array {
        if ( strlen( $line ) <= 75 ) {
            return array( $line );
        }
        $characters = preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY );
        if ( false === $characters ) {
            $characters = str_split( $line );
        }
        $parts   = array();
        $current = '';
        $limit   = 75;
        foreach ( $characters as $character ) {
            if ( '' !== $current && strlen( $current . $character ) > $limit ) {
                $parts[] = ( $parts ? ' ' : '' ) . $current;
                $current = '';
                $limit   = 74;
            }
            $current .= $character;
        }
        if ( '' !== $current ) {
            $parts[] = ( $parts ? ' ' : '' ) . $current;
        }
        return $parts;
    }

    /**
     * The content lines as a file: each folded, joined with CRLF, and the last line ended with CRLF too.
     *
     * @param array<int, string> $lines
     */
    public static function document( array $lines ): string {
        $folded = array();
        foreach ( $lines as $line ) {
            foreach ( self::fold( (string) $line ) as $part ) {
                $folded[] = $part;
            }
        }
        return implode( "\r\n", $folded ) . "\r\n";
    }
}
