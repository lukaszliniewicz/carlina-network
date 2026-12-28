<?php

declare(strict_types=1);

/**
 * Overlap items name the existing events the staff member may see, read in one query.
 *
 * Run with:
 *   php tests/calendar_worship_clash_details_test.php
 */

$repository_root = dirname( __DIR__ );
$calendar       = $repository_root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';
$controller     = $calendar . '/includes/rest-api/class-iarf-cal-rest-worship-series-preview-controller.php';
$revision_trait = $calendar . '/includes/rest-api/trait-iarf-cal-worship-series-revision.php';

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', $repository_root . '/' );
}

if ( ! class_exists( 'WP_REST_Controller' ) ) {
    class WP_REST_Controller {
    }
}

$GLOBALS['clash_details_visible']  = array();
$GLOBALS['clash_details_queries'] = array();

/** The Calendar's visibility rule, reduced to the answer each fixture needs. */
class IARF_Cal_Database {
    public static function current_user_can_view_event( $event ) {
        return in_array( (int) $event->id, $GLOBALS['clash_details_visible'], true );
    }
}

/** The event URL helper: no slug, no link. */
class IARF_Cal_Helpers {
    public static function get_event_url( $event ) {
        return empty( $event->slug ) ? '#' : 'https://calendar.test/event/' . $event->slug . '/';
    }
}

/** Records each query and returns the rows whose IDs it is asked for. */
class Clash_Details_Test_Wpdb {
    public $prefix = 'wp_';
    public $rows   = array();

    public function prepare( $query, $args ) {
        return array( 'query' => $query, 'args' => $args );
    }

    public function get_results( $prepared ) {
        $GLOBALS['clash_details_queries'][] = $prepared;
        $found                              = array();
        foreach ( array_slice( $prepared['args'], 1 ) as $id ) {
            if ( isset( $this->rows[ $id ] ) ) {
                $found[] = (object) $this->rows[ $id ];
            }
        }
        return $found;
    }
}

require_once $controller;

$failures = array();
$expect   = static function ( bool $ok, string $label ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $label;
    }
};

$wpdb       = new Clash_Details_Test_Wpdb();
$wpdb->rows = array(
    11 => array( 'id' => 11, 'title' => 'Morning service', 'slug' => 'morning-service', 'status' => 'approved' ),
    12 => array( 'id' => 12, 'title' => 'Private meeting', 'slug' => 'private-meeting', 'status' => 'approved' ),
    14 => array( 'id' => 14, 'title' => 'Unlisted service', 'slug' => '', 'status' => 'approved' ),
);
$GLOBALS['wpdb']                  = $wpdb;
$GLOBALS['clash_details_visible'] = array( 11, 14 );

$items = array(
    array( 'event_id' => 11, 'state' => 'approved', 'event_start_utc' => '2027-01-03 09:00:00' ),
    array( 'event_id' => 12, 'state' => 'approved', 'event_start_utc' => '2027-01-03 10:00:00' ),
    array( 'event_id' => 12, 'state' => 'approved', 'event_start_utc' => '2027-01-10 10:00:00' ),
    array( 'event_id' => 14, 'state' => 'approved', 'event_start_utc' => '2027-01-17 09:00:00' ),
    array( 'event_id' => 15, 'state' => 'approved', 'event_start_utc' => '2027-01-24 09:00:00' ),
);

$method = new ReflectionMethod( IARF_Cal_Worship_Series_Preview::class, 'with_visible_event_details' );
$result = $method->invoke( null, $items );

$expect( 1 === count( $GLOBALS['clash_details_queries'] ), 'one query reads every clashing event' );
$expect(
    array( 'wp_iarf_cal_events', 11, 12, 14, 15 ) === ( $GLOBALS['clash_details_queries'][0]['args'] ?? array() ),
    'the query asks for each distinct event once'
);
$expect( 5 === count( $result ), 'every overlap item is kept' );
$expect(
    'Morning service' === $result[0]['event_title'] && 'https://calendar.test/event/morning-service/' === $result[0]['event_url'],
    'a visible event gives its title and link'
);
$expect( 'approved' === $result[0]['state'] && '2027-01-03 09:00:00' === $result[0]['event_start_utc'], 'existing item fields are kept' );
$expect( null === $result[1]['event_title'] && null === $result[1]['event_url'], 'a hidden event gives nothing' );
$expect( null === $result[2]['event_title'] && null === $result[2]['event_url'], 'the same hidden event gives nothing on each clash' );
$expect( 'Unlisted service' === $result[3]['event_title'] && null === $result[3]['event_url'], 'a visible event without a slug gives no link' );
$expect( null === $result[4]['event_title'] && null === $result[4]['event_url'], 'an event that is not found gives nothing' );

$GLOBALS['clash_details_queries'] = array();
$empty                            = $method->invoke( null, array() );
$expect( array() === $empty, 'an empty list stays empty' );
$expect( array() === $GLOBALS['clash_details_queries'], 'an empty list makes no query' );

$check = new ReflectionMethod( IARF_Cal_Worship_Series_Preview::class, 'check_overlaps' );
$flag  = $check->getParameters()[4] ?? null;
$expect( null !== $flag && 'with_event_details' === $flag->getName() && false === $flag->getDefaultValue(), 'the details are opt-in' );

$preview_source = file_get_contents( $controller );
$expect(
    is_string( $preview_source ) && str_contains( $preview_source, '$category_id, 0, true );' ),
    'the preview path asks for the details'
);
$revision_source = file_get_contents( $revision_trait );
$expect(
    is_string( $revision_source ) && str_contains( $revision_source, '(int) $category_id, (int) $excluded, true );' ),
    'the revision path asks for the details'
);

if ( array() !== $failures ) {
    foreach ( $failures as $label ) {
        fwrite( STDERR, "FAILED: {$label}\n" );
    }
    exit( 1 );
}

echo "calendar worship clash details: all checks passed\n";
