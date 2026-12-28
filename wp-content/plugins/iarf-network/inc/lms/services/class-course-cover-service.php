<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Pure UTC schedule selection; an active cover remains until that session ends. */
final class IARF_LMS_Course_Cover_Service {
    public static function select_session( array $rows, int $now ) {
        $children = [];
        foreach ( $rows as $row ) {
            $row = (array) $row;
            if ( (int) ( $row['parent_id'] ?? 0 ) > 0 ) $children[(int) $row['parent_id']] = true;
        }
        $active = [];
        $future = [];
        foreach ( $rows as $row ) {
            $row = (array) $row;
            $id = (int) ( $row['id'] ?? 0 );
            if ( $id < 1 || isset( $children[$id] ) ) continue;
            $date = (string) ( $row['start_date'] ?? '' );
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date ) ) continue;
            $parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date, new DateTimeZone( 'UTC' ) );
            if ( ! $parsed || $parsed->format( 'Y-m-d H:i:s' ) !== $date ) continue;
            $start = $parsed->getTimestamp();
            $duration = max( 1, (int) ( empty( $row['duration_minutes'] ) ? 60 : $row['duration_minutes'] ) );
            $end = $start + $duration * 60;
            $entry = [ 'row' => $row, 'start' => $start, 'end' => $end ];
            if ( $start <= $now && $now < $end ) $active[] = $entry;
            elseif ( $start > $now ) $future[] = $entry;
        }
        if ( $active ) {
            usort( $active, static function( $a, $b ) {
                return ( $a['start'] <=> $b['start'] ) ?: ( (int) $a['row']['id'] <=> (int) $b['row']['id'] );
            } );
            return [ 'session' => $active[0]['row'], 'phase' => 'current', 'changes_at' => gmdate( 'Y-m-d\TH:i:s\Z', $active[0]['end'] ) ];
        }
        if ( $future ) {
            usort( $future, static function( $a, $b ) {
                return ( $a['start'] <=> $b['start'] ) ?: ( (int) $a['row']['id'] <=> (int) $b['row']['id'] );
            } );
            return [ 'session' => $future[0]['row'], 'phase' => 'upcoming', 'changes_at' => gmdate( 'Y-m-d\TH:i:s\Z', $future[0]['start'] ) ];
        }
        return [ 'session' => null, 'phase' => 'fixed', 'changes_at' => null ];
    }
}
