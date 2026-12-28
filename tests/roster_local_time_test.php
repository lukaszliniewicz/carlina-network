<?php
/**
 * A roster request names its times as the app sends them: a local date and time
 * YYYY-MM-DDTHH:mm (seconds allowed) in the item's own IANA zone. The route
 * accepts that text, and a time that cannot be read is refused by the field's
 * name before anything is written.
 */
declare(strict_types=1);

require __DIR__ . '/fixtures/roster_server_support.php';

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-display-projection.php';

/** Runs the real display projection over a stored row, to read its local times. */
final class Roster_Display_Probe {
    use IARF_Cal_Display_Projection_Trait;
}

$GLOBALS['wpdb'] = new Roster_Test_WPDB();
$GLOBALS['wpdb']->tables['rosters'] = [
    75 => [ 'id' => 75, 'group_id' => 31, 'name' => 'Duty', 'item_name_singular' => 'Shift', 'item_name_plural' => 'Shifts', 'name_field_label' => 'Title', 'role_fields' => '["Host","Guest"]', 'share_token' => null, 'guest_role_map' => null, 'one_per_weekend' => 0, 'enable_courses' => 1, 'guest_start_date' => null, 'guest_end_date' => null, 'contact_email' => null, 'notify_on_submission' => 0, 'reminder_hours_before' => 24, 'period_type' => null, 'container_type' => 'schedule' ],
];
roster_test_load_classes();

$controller = new IARF_Cal_REST_Roster_Controller();
$db = $GLOBALS['wpdb'];

/* 1. The route accepts the text the app sends ----------------------------- */
// WordPress checks a declared date-time format with seconds, so YYYY-MM-DDTHH:mm
// is refused before the handler runs unless no date argument declares that format.
$args = $controller->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE );
foreach ( array( 'date', 'end_date' ) as $field ) {
    roster_test_assert( ! isset( $args[ $field ]['format'] ), "{$field} must not declare a date-time format" );
}
roster_test_assert( ! isset( $args['sessions']['items']['properties']['date']['format'] ), 'a session date must not declare a date-time format' );

/* 2. A single item is stored at the UTC instant of the local time ---------- */
$created = $controller->create_item( new Roster_Test_Request( array( 'roster_id' => 75 ), array(
    'roster_id' => 75,
    'name'      => 'Evening call',
    'date'      => '2027-07-01T18:00',
    'timezone'  => 'Europe/Warsaw',
    'status'    => 'Planned',
) ) );
roster_test_assert( ! is_wp_error( $created ), 'a single item sent with a datetime-local value must be created' );
$item_id = (int) ( $created->get_data()['id'] ?? 0 );
roster_test_assert( '2027-07-01 16:00:00' === $db->item( $item_id )['date'], 'the local time must be stored as its UTC instant' );

$updated = $controller->update_item( new Roster_Test_Request( array( 'id' => $item_id ), array(
    'date'     => '2027-07-02T18:00:30',
    'timezone' => 'Europe/Warsaw',
) ) );
roster_test_assert( ! is_wp_error( $updated ), 'an update with a local time and seconds must be accepted' );
roster_test_assert( '2027-07-02 16:00:30' === $db->item( $item_id )['date'], 'an update must store its local time as UTC' );

/* 3. An unreadable time is refused by name, and nothing is written ---------- */
$before = count( $db->tables['items'] );
foreach ( array( '2027-07-01 18:00', '2027-13-01T10:00', '2027-07-01T18:00+02:00', 'tomorrow' ) as $bad ) {
    $refused = $controller->create_item( new Roster_Test_Request( array( 'roster_id' => 75 ), array(
        'roster_id' => 75,
        'name'      => 'Refused',
        'date'      => $bad,
        'timezone'  => 'Europe/Warsaw',
    ) ) );
    roster_test_assert( is_wp_error( $refused ), "the date '{$bad}' must be refused" );
    roster_test_assert( 400 === ( $refused->get_error_data()['status'] ?? 0 ), "the date '{$bad}' must answer 400" );
    roster_test_assert( str_contains( $refused->get_error_message(), 'date' ), "the refusal of '{$bad}' must name the field" );
}
roster_test_assert( $before === count( $db->tables['items'] ), 'a refused single item must write nothing' );

$refused_update = $controller->update_item( new Roster_Test_Request( array( 'id' => $item_id ), array(
    'date'     => '2027-07-03 18:00',
    'timezone' => 'Europe/Warsaw',
) ) );
roster_test_assert( is_wp_error( $refused_update ), 'an update with an unreadable date must be refused' );
roster_test_assert( '2027-07-02 16:00:30' === $db->item( $item_id )['date'], 'a refused update must leave the stored time unchanged' );

/* 4. A session with an unreadable time refuses the whole item ---------------- */
$before = count( $db->tables['items'] );
$series = $controller->create_item( new Roster_Test_Request( array( 'roster_id' => 75 ), array(
    'roster_id'    => 75,
    'name'         => 'Series',
    'timezone'     => 'Europe/Warsaw',
    'has_sessions' => true,
    'sessions'     => array(
        array( 'name' => 'One', 'date' => '2027-08-01T18:00' ),
        array( 'name' => 'Two', 'date' => '2027-08-08 18:00' ),
    ),
) ) );
roster_test_assert( is_wp_error( $series ), 'a session with an unreadable time must refuse the item' );
roster_test_assert( str_contains( $series->get_error_message(), 'sessions[1].date' ), 'the refusal must name the session field' );
roster_test_assert( $before === count( $db->tables['items'] ), 'nothing may be written when a session time is unreadable' );

/* 5. A course lesson with an unreadable time refuses the whole course --------- */
$before = count( $db->tables['items'] );
$course = $controller->create_item( new Roster_Test_Request( array( 'roster_id' => 75 ), array(
    'roster_id' => 75,
    'name'      => 'Course',
    'timezone'  => 'Europe/Warsaw',
    'is_course' => true,
    'items'     => array(
        array( 'name' => 'Lesson one', 'date' => '2027-09-01T18:00' ),
        array( 'name' => 'Lesson two', 'date' => '2027-09-08 18:00' ),
    ),
) ) );
roster_test_assert( is_wp_error( $course ), 'a lesson with an unreadable time must refuse the course' );
roster_test_assert( str_contains( $course->get_error_message(), 'items[1].date' ), 'the refusal must name the lesson field' );
roster_test_assert( $before === count( $db->tables['items'] ), 'nothing may be written when a lesson time is unreadable' );

/* 6. An end is stored at the UTC instant of its local time ------------------- */
$ended = $controller->create_item( new Roster_Test_Request( array( 'roster_id' => 75 ), array(
    'roster_id' => 75,
    'name'      => 'Call with an end',
    'date'      => '2027-07-01T18:00',
    'end_date'  => '2027-07-01T19:00',
    'timezone'  => 'Europe/Warsaw',
) ) );
roster_test_assert( ! is_wp_error( $ended ), 'a single item with a local end must be created' );
$ended_id = (int) ( $ended->get_data()['id'] ?? 0 );
roster_test_assert( '2027-07-01 17:00:00' === $db->item( $ended_id )['end_date'], 'the end must be stored at the UTC instant of its local time' );

$projected = Roster_Display_Probe::prepare_roster_item_for_display( (object) $db->item( $ended_id ) );
roster_test_assert( '2027-07-01 18:00:00' === $projected->date_local, 'the start must be read back in the item\'s own zone' );
roster_test_assert( '2027-07-01 19:00:00' === $projected->end_date_local, 'the end must be read back in the item\'s own zone' );

/* 7. A repeated item keeps its local clock times across a daylight-saving change */
$weekly = $controller->create_item( new Roster_Test_Request( array( 'roster_id' => 75 ), array(
    'roster_id'             => 75,
    'name'                  => 'Weekly call',
    'date'                  => '2027-03-27T20:00',
    'end_date'              => '2027-03-28T20:00',
    'timezone'              => 'Europe/Warsaw',
    'is_recurring'          => true,
    'recurrence_type'       => 'weekly',
    'recurrence_occurrences' => 2,
) ) );
roster_test_assert( ! is_wp_error( $weekly ), 'a recurring item with an end must be created' );
$instances = array_values( array_filter( $db->tables['items'], fn( $row ) => 'Weekly call' === $row['name'] ) );
usort( $instances, fn( $a, $b ) => $a['id'] <=> $b['id'] );
roster_test_assert( 2 === count( $instances ), 'two instances must be created' );
roster_test_assert( '2027-03-27 19:00:00' === $instances[0]['date'] && '2027-03-28 18:00:00' === $instances[0]['end_date'], 'the first instance must carry its own end' );
roster_test_assert( '2027-04-03 18:00:00' === $instances[1]['date'] && '2027-04-04 18:00:00' === $instances[1]['end_date'], 'the second instance must end at 20:00 local on its own day' );

/* 8. An end before the start is refused by name ------------------------------- */
$before = count( $db->tables['items'] );
$backwards = $controller->create_item( new Roster_Test_Request( array( 'roster_id' => 75 ), array(
    'roster_id' => 75,
    'name'      => 'Backwards',
    'date'      => '2027-07-01T18:00',
    'end_date'  => '2027-07-01T17:30',
    'timezone'  => 'Europe/Warsaw',
) ) );
roster_test_assert( is_wp_error( $backwards ) && 400 === ( $backwards->get_error_data()['status'] ?? 0 ), 'an end before the start must answer 400' );
roster_test_assert( str_contains( $backwards->get_error_message(), 'end_date' ), 'the refusal must name end_date' );
roster_test_assert( $before === count( $db->tables['items'] ), 'a refused end must write nothing' );

/* 9. An update moves an end that was not sent with a new start; '' clears it --- */
// The start moves from 18:00 to 19:00 CEST, so the one-hour item ends at 20:00 CEST.
$moved = $controller->update_item( new Roster_Test_Request( array( 'id' => $ended_id ), array(
    'date'     => '2027-07-08T19:00',
    'timezone' => 'Europe/Warsaw',
) ) );
roster_test_assert( ! is_wp_error( $moved ), 'an update of the start alone must be accepted' );
roster_test_assert( '2027-07-08 17:00:00' === $db->item( $ended_id )['date'], 'the moved start must be stored' );
roster_test_assert( '2027-07-08 18:00:00' === $db->item( $ended_id )['end_date'], 'an end that was not sent must keep its length from the new start' );

$cleared = $controller->update_item( new Roster_Test_Request( array( 'id' => $ended_id ), array(
    'end_date' => '',
    'timezone' => 'Europe/Warsaw',
) ) );
roster_test_assert( ! is_wp_error( $cleared ), 'an empty end must be accepted' );
roster_test_assert( null === $db->item( $ended_id )['end_date'], 'an empty end must clear the stored end' );

$backwards_update = $controller->update_item( new Roster_Test_Request( array( 'id' => $ended_id ), array(
    'end_date' => '2027-07-08T15:00',
    'timezone' => 'Europe/Warsaw',
) ) );
roster_test_assert( is_wp_error( $backwards_update ), 'an update to an end before the start must be refused' );
roster_test_assert( null === $db->item( $ended_id )['end_date'], 'a refused update must leave the stored end unchanged' );

/* 10. A multi-session item keeps its end on the parent only -------------------- */
$series = $controller->create_item( new Roster_Test_Request( array( 'roster_id' => 75 ), array(
    'roster_id'    => 75,
    'name'         => 'Session series',
    'timezone'     => 'Europe/Warsaw',
    'has_sessions' => true,
    'end_date'     => '2027-08-01T20:00',
    'sessions'     => array(
        array( 'name' => 'One', 'date' => '2027-08-01T18:00' ),
        array( 'name' => 'Two', 'date' => '2027-08-08T18:00' ),
    ),
) ) );
roster_test_assert( ! is_wp_error( $series ), 'a multi-session item with an end must be created' );
$parent_id = (int) ( $series->get_data()['id'] ?? 0 );
// 18:00 CEST is 16:00 UTC; the parent ends at 20:00 CEST, which is 18:00 UTC.
roster_test_assert( '2027-08-01 16:00:00' === $db->item( $parent_id )['date'], 'the parent starts with its first session' );
roster_test_assert( '2027-08-01 18:00:00' === $db->item( $parent_id )['end_date'], 'the parent end must be stored at its UTC instant' );
$sessions = array_values( array_filter( $db->tables['items'], fn( $row ) => $parent_id === (int) $row['parent_id'] ) );
roster_test_assert( 2 === count( $sessions ), 'both sessions must point at the parent' );
foreach ( $sessions as $session ) {
    roster_test_assert( null === $session['end_date'], 'a session must not carry the parent end' );
    roster_test_assert( 75 === (int) $session['roster_id'], 'a session must carry roster_id 75, the roster of its parent' );
}

echo 'Roster local time test passed (' . $GLOBALS['roster_test_assertions'] . " assertions).\n";
