<?php
/**
 * Updating a course changes its lessons and their sessions by id, in one transaction.
 * A lesson keeps the columns the list does not send (participants, notes, status, links,
 * creator, edit token), a lesson the list leaves out is removed, a list that is not sent
 * leaves the lessons alone, and an id outside the course or an unreadable time refuses the
 * whole change before anything is written.
 */
declare(strict_types=1);

require __DIR__ . '/fixtures/roster_server_support.php';

$db = new Roster_Test_WPDB();
$GLOBALS['wpdb'] = $db;
$db->tables['rosters'] = [
    74 => [ 'id' => 74, 'group_id' => 30, 'name' => 'Private duty', 'item_name_singular' => 'Shift', 'item_name_plural' => 'Shifts', 'name_field_label' => 'Title', 'role_fields' => '["Host","Guest"]', 'share_token' => null, 'guest_role_map' => null, 'one_per_weekend' => 0, 'enable_courses' => 1, 'guest_start_date' => null, 'guest_end_date' => null, 'contact_email' => null, 'notify_on_submission' => 0, 'reminder_hours_before' => 24, 'period_type' => null, 'container_type' => 'schedule' ],
    75 => [ 'id' => 75, 'group_id' => 31, 'name' => 'Public duty', 'item_name_singular' => 'Shift', 'item_name_plural' => 'Shifts', 'name_field_label' => 'Title', 'role_fields' => '["Host","Guest"]', 'share_token' => null, 'guest_role_map' => null, 'one_per_weekend' => 0, 'enable_courses' => 1, 'guest_start_date' => null, 'guest_end_date' => null, 'contact_email' => null, 'notify_on_submission' => 0, 'reminder_hours_before' => 24, 'period_type' => null, 'container_type' => 'schedule' ],
];

/** A stored row with every column the roster reads. */
function course_test_row( int $id, array $overrides ): array {
    return array_merge( [
        'id' => $id, 'roster_id' => 75, 'course_id' => 0, 'parent_id' => 0, 'item_type' => 'single',
        'name' => '', 'timezone' => 'Europe/Warsaw', 'date' => '2027-09-01 16:00:00', 'end_date' => null,
        'created_by' => 9, 'manager_id' => 9, 'participants' => '[]', 'notes' => '', 'status' => 'Planned',
        'zoom_link' => null, 'edit_token' => null, 'recurrence_id' => null,
    ], $overrides );
}

$db->tables['items'] = [
    200 => course_test_row( 200, [ 'item_type' => 'course', 'name' => 'Course', 'date' => '2027-09-01 16:00:00' ] ),
    201 => course_test_row( 201, [ 'course_id' => 200, 'name' => 'Lesson one', 'date' => '2027-09-01 16:00:00', 'end_date' => '2027-09-01 17:00:00', 'participants' => '{"Host":{"id":7,"name":"Member Seven"}}', 'notes' => 'Bring the slides', 'status' => 'Confirmed', 'zoom_link' => 'https://zoom.example.test/one', 'edit_token' => 'lesson-token' ] ),
    202 => course_test_row( 202, [ 'course_id' => 200, 'item_type' => 'parent', 'name' => 'Lesson two', 'date' => '2027-09-08 16:00:00', 'notes' => 'Keep this' ] ),
    203 => course_test_row( 203, [ 'course_id' => 200, 'parent_id' => 202, 'item_type' => 'session', 'name' => 'Part A', 'date' => '2027-09-08 16:00:00' ] ),
    204 => course_test_row( 204, [ 'course_id' => 200, 'parent_id' => 202, 'item_type' => 'session', 'name' => 'Part B', 'date' => '2027-09-15 16:00:00' ] ),
    205 => course_test_row( 205, [ 'course_id' => 200, 'name' => 'Lesson gone', 'date' => '2027-09-29 16:00:00' ] ),
    999 => course_test_row( 999, [ 'roster_id' => 74, 'name' => 'Private session', 'timezone' => 'UTC', 'date' => '2027-09-02 10:00:00', 'created_by' => 5, 'manager_id' => 5 ] ),
];

roster_test_load_classes();
$controller = new IARF_Cal_REST_Roster_Controller();

function course_test_put( int $id, array $body ) {
    global $controller;
    return $controller->update_item( new Roster_Test_Request( array( 'id' => $id ), $body ) );
}

/** The stored rows with the given name. */
function course_test_named( string $name ): array {
    global $db;
    return array_values( array_filter( $db->tables['items'], fn( $row ) => $name === $row['name'] ) );
}

/* 1. Lessons and sessions named by id change, and keep what the list does not send */
$renamed = course_test_put( 200, array(
    'is_course' => true,
    'name'      => 'Course renamed',
    'timezone'  => 'Europe/Warsaw',
    'items'     => array(
        array( 'id' => 201, 'name' => 'Lesson one, moved', 'date' => '2027-09-01T19:00' ),
        array( 'id' => 202, 'name' => 'Lesson two', 'sessions' => array(
            array( 'id' => 203, 'name' => 'Part A', 'date' => '2027-09-08T18:00' ),
            array( 'name' => 'Part C', 'date' => '2027-09-15T18:00' ),
        ) ),
        array( 'name' => 'Lesson three', 'date' => '2027-09-22T18:00' ),
    ),
) );
roster_test_assert( ! is_wp_error( $renamed ), 'a course update with a list must be accepted: ' . ( is_wp_error( $renamed ) ? $renamed->get_error_message() : '' ) );
roster_test_assert( 'Course renamed' === $db->item( 200 )['name'], 'the course row must take the sent name' );

$lesson = $db->item( 201 );
roster_test_assert( null !== $lesson, 'a lesson named by its id must keep its id' );
roster_test_assert( 'Lesson one, moved' === $lesson['name'], 'a lesson named by its id must take the sent name' );
roster_test_assert( '2027-09-01 17:00:00' === $lesson['date'], 'a moved lesson must store its new start as UTC' );
roster_test_assert( '2027-09-01 18:00:00' === $lesson['end_date'], 'an end the list does not send must keep the lesson length' );
roster_test_assert( '{"Host":{"id":7,"name":"Member Seven"}}' === $lesson['participants'], 'participants the list does not send must be kept' );
roster_test_assert( 'Bring the slides' === $lesson['notes'] && 'Confirmed' === $lesson['status'], 'notes and status the list does not send must be kept' );
roster_test_assert( 'https://zoom.example.test/one' === $lesson['zoom_link'] && 'lesson-token' === $lesson['edit_token'], 'links and edit tokens the list does not send must be kept' );
roster_test_assert( 75 === (int) $lesson['roster_id'] && 200 === (int) $lesson['course_id'], 'a lesson must stay in its roster and course' );

roster_test_assert( 'parent' === $db->item( 202 )['item_type'], 'a lesson with sessions must stay a parent' );
roster_test_assert( '2027-09-08 16:00:00' === $db->item( 202 )['date'], 'a parent starts with its first session' );
roster_test_assert( 'Keep this' === $db->item( 202 )['notes'], 'a parent keeps the notes the list does not send' );
roster_test_assert( 'Part A' === $db->item( 203 )['name'] && '2027-09-08 16:00:00' === $db->item( 203 )['date'], 'a session named by its id must change' );
roster_test_assert( ! isset( $db->tables['items'][204] ), 'a session the list leaves out must be removed' );

$new_session = course_test_named( 'Part C' );
roster_test_assert( 1 === count( $new_session ), 'a session without an id must be created once' );
roster_test_assert( 202 === (int) $new_session[0]['parent_id'] && 75 === (int) $new_session[0]['roster_id'], 'a new session must carry its parent and the parent\'s roster' );
roster_test_assert( '2027-09-15 16:00:00' === $new_session[0]['date'], 'a new session must store its local time as UTC' );

roster_test_assert( ! isset( $db->tables['items'][205] ), 'a lesson the list leaves out must be removed' );
$new_lesson = course_test_named( 'Lesson three' );
roster_test_assert( 1 === count( $new_lesson ), 'a lesson without an id must be created once' );
roster_test_assert( 200 === (int) $new_lesson[0]['course_id'] && 75 === (int) $new_lesson[0]['roster_id'], 'a new lesson must belong to the course and its roster' );
roster_test_assert( '2027-09-22 16:00:00' === $new_lesson[0]['date'] && 'single' === $new_lesson[0]['item_type'], 'a new lesson must be a single item at its UTC start' );
roster_test_assert( 9 === (int) $new_lesson[0]['created_by'], 'a new lesson must take the course\'s creator' );

roster_test_assert( 999 === (int) $db->item( 999 )['id'] && 74 === (int) $db->item( 999 )['roster_id'] && 'Private session' === $db->item( 999 )['name'], 'a lesson of another roster must not be touched' );

/* 2. A course update without a list leaves the lessons alone ------------------- */
$before = $db->tables['items'];
$without_list = course_test_put( 200, array( 'is_course' => true, 'name' => 'Course again' ) );
roster_test_assert( ! is_wp_error( $without_list ), 'a course update without a list must be accepted' );
$after = $db->tables['items'];
roster_test_assert( 'Course again' === $after[200]['name'], 'the course row must still change' );
unset( $before[200], $after[200] );
roster_test_assert( $before === $after, 'a course update without a list must leave every lesson unchanged' );

/* 3. A list that leaves out a session keeps that lesson's sessions when it has no sessions key */
$no_sessions_key = course_test_put( 200, array(
    'is_course' => true,
    'items'     => array(
        array( 'id' => 202, 'name' => 'Lesson two again' ),
        array( 'id' => 201, 'name' => 'Lesson one again' ),
    ),
) );
roster_test_assert( ! is_wp_error( $no_sessions_key ), 'a list without a sessions key must be accepted' );
roster_test_assert( 'Lesson two again' === $db->item( 202 )['name'], 'a listed parent must change its name' );
roster_test_assert( 'Part A' === $db->item( 203 )['name'] && 'Part C' === course_test_named( 'Part C' )[0]['name'], 'sessions of a lesson with no sessions key must be kept' );
roster_test_assert( 0 === count( course_test_named( 'Lesson three' ) ), 'a lesson the list leaves out must be removed' );

/* 4. An id outside the course refuses the change and writes nothing ------------- */
$before = $db->tables['items'];
$foreign = course_test_put( 200, array(
    'is_course' => true,
    'items'     => array(
        array( 'id' => 201, 'name' => 'Should not be saved' ),
        array( 'id' => 999, 'name' => 'Stolen' ),
    ),
) );
roster_test_assert( is_wp_error( $foreign ) && 400 === ( $foreign->get_error_data()['status'] ?? 0 ), 'an id outside the course must answer 400' );
roster_test_assert( str_contains( $foreign->get_error_message(), 'items[1].id' ), 'the refusal must name the id field' );
roster_test_assert( $before === $db->tables['items'], 'a refused course change must write nothing' );

/* 5. An unreadable lesson time refuses the change and writes nothing ------------ */
$before = $db->tables['items'];
$unreadable = course_test_put( 200, array(
    'is_course' => true,
    'items'     => array(
        array( 'id' => 201, 'name' => 'Should not be saved either' ),
        array( 'name' => 'New lesson', 'date' => '2027-09-30 18:00' ),
    ),
) );
roster_test_assert( is_wp_error( $unreadable ) && str_contains( $unreadable->get_error_message(), 'items[1].date' ), 'an unreadable lesson time must refuse the change by name' );
roster_test_assert( $before === $db->tables['items'], 'a refused lesson time must write nothing' );

/* 5b. A bad session time names the session and refuses the change ------------- */
$before = $db->tables['items'];
$bad_session = course_test_put( 200, array(
    'is_course' => true,
    'items'     => array(
        array( 'id' => 201, 'name' => 'Should not be saved' ),
        array( 'id' => 202, 'sessions' => array( array( 'id' => 203, 'date' => 'tomorrow' ) ) ),
    ),
) );
roster_test_assert( is_wp_error( $bad_session ) && str_contains( $bad_session->get_error_message(), 'items[1].sessions[0].date' ), 'an unreadable session time must refuse the change by name' );
roster_test_assert( $before === $db->tables['items'], 'a refused session time must write nothing' );

/* 5c. A course's new zone leaves a lesson whose times the list does not send in its own zone */
$zone_before = $db->item( 201 )['timezone'];
$zone_changed = course_test_put( 200, array(
    'is_course' => true,
    'timezone'  => 'America/New_York',
    'items'     => array(
        array( 'id' => 201, 'name' => 'Lesson one, renamed again' ),
        array( 'id' => 202, 'name' => 'Lesson two' ),
    ),
) );
roster_test_assert( ! is_wp_error( $zone_changed ), 'a course zone change with a list must be accepted' );
roster_test_assert( $zone_before === $db->item( 201 )['timezone'], 'a lesson whose times are not sent must keep its own zone' );
roster_test_assert( '2027-09-01 17:00:00' === $db->item( 201 )['date'], 'a lesson whose times are not sent must keep its stored instant' );

/* 6. A write the database refuses rolls the whole change back -------------------- */
$db->statements = array();
$db->refuse_writes = true;
$failed = course_test_put( 200, array(
    'is_course' => true,
    'items'     => array(
        array( 'id' => 201, 'name' => 'Refused write' ),
        array( 'id' => 202, 'name' => 'Refused parent' ),
    ),
) );
$db->refuse_writes = false;
roster_test_assert( is_wp_error( $failed ) && 500 === ( $failed->get_error_data()['status'] ?? 0 ), 'a refused write must answer 500' );
$start = array_search( 'START TRANSACTION', $db->statements, true );
roster_test_assert( false !== $start, 'a course change must run in a transaction' );
roster_test_assert( in_array( 'ROLLBACK', array_slice( $db->statements, (int) $start ), true ), 'a refused write must roll the transaction back' );
roster_test_assert( ! in_array( 'COMMIT', array_slice( $db->statements, (int) $start ), true ), 'a refused write must not commit' );

/* 7. A multi-session item created under a parent keeps the parent's roster -------- */
$sessions = course_test_put( 202, array(
    'has_sessions' => true,
    'sessions'     => array(
        array( 'id' => 203, 'name' => 'Part A', 'date' => '2027-09-08T18:00' ),
        array( 'name' => 'Extra', 'date' => '2027-09-22T18:00' ),
    ),
) );
roster_test_assert( ! is_wp_error( $sessions ), 'a session update must be accepted: ' . ( is_wp_error( $sessions ) ? $sessions->get_error_message() : '' ) );
$extra = course_test_named( 'Extra' );
roster_test_assert( 1 === count( $extra ) && 75 === (int) $extra[0]['roster_id'], 'a session created under a parent must carry the parent\'s roster_id' );
roster_test_assert( 202 === (int) $extra[0]['parent_id'] && null === $extra[0]['end_date'], 'a new session must point at its parent and carry no end' );

/* 8. A list made from an older state of the course is refused, and a time that is not sent keeps its zone --- */
$db->tables['items'][206] = course_test_row( 206, [ 'course_id' => 0, 'parent_id' => 202, 'item_type' => 'session', 'name' => 'Part C', 'timezone' => 'Asia/Tokyo', 'date' => '2027-09-08 22:00:00' ] );
$stored_ids = array_map( 'intval', array_keys( array_filter( $db->tables['items'], fn( $row ) => 200 === (int) $row['course_id'] || 202 === (int) $row['parent_id'] ) ) );
$rows = $db->tables['items'];
$stale = course_test_put( 200, array( 'is_course' => true, 'name' => 'Stale', 'items' => array( array( 'id' => 202 ) ), 'known_ids' => array_values( array_diff( $stored_ids, array( 206 ) ) ) ) );
roster_test_assert( is_wp_error( $stale ) && 409 === ( $stale->get_error_data()['status'] ?? 0 ), 'a course that gained a session since the form opened must answer 409' );
$gone = course_test_put( 200, array( 'is_course' => true, 'name' => 'Stale', 'items' => array( array( 'id' => 202 ) ), 'known_ids' => array_merge( $stored_ids, array( 5555 ) ) ) );
roster_test_assert( is_wp_error( $gone ) && 409 === ( $gone->get_error_data()['status'] ?? 0 ), 'a course that lost a session since the form opened must answer 409' );
roster_test_assert( $rows === $db->tables['items'], 'a refused stale list must change nothing' );
$sessions_of_202 = array_values( array_filter( $db->tables['items'], fn( $row ) => 202 === (int) $row['parent_id'] ) );
$lessons_now = array_map( fn( $row ) => array( 'id' => (int) $row['id'] ), array_values( array_filter( $db->tables['items'], fn( $row ) => 200 === (int) $row['course_id'] && 'session' !== $row['item_type'] ) ) );
foreach ( $lessons_now as &$lesson_now ) {
    if ( 202 === $lesson_now['id'] ) $lesson_now['sessions'] = array_map( fn( $row ) => 203 === (int) $row['id'] ? array( 'id' => 203, 'date' => '2027-09-08T19:00' ) : array( 'id' => (int) $row['id'] ), $sessions_of_202 );
}
unset( $lesson_now );
$fresh = course_test_put( 200, array( 'is_course' => true, 'name' => 'Fresh', 'items' => $lessons_now, 'known_ids' => $stored_ids ) );
roster_test_assert( ! is_wp_error( $fresh ), 'a list made from the stored course must be accepted: ' . ( is_wp_error( $fresh ) ? $fresh->get_error_message() : '' ) );
roster_test_assert( '2027-09-08 23:00:00' === $db->tables['items'][203]['date'], 'the time that is sent must change' );
roster_test_assert( 'Asia/Tokyo' === $db->tables['items'][206]['timezone'] && '2027-09-08 22:00:00' === $db->tables['items'][206]['date'] && 'Part C' === $db->tables['items'][206]['name'], 'a session sent by its id alone must keep its name, time and zone' );

/* 9. A lesson whose times are all removed has one time of its own ----- */
$single = course_test_put( 200, array( 'is_course' => true, 'items' => array_map( fn( $lesson ) => 202 === $lesson['id'] ? array( 'id' => 202, 'date' => '2027-09-10T18:00', 'sessions' => array() ) : array( 'id' => $lesson['id'] ), $lessons_now ), 'known_ids' => $stored_ids ) );
roster_test_assert( ! is_wp_error( $single ) && 'single' === $db->tables['items'][202]['item_type'] && '2027-09-10 22:00:00' === $db->tables['items'][202]['date'], 'a lesson without its times must become a single one' );
roster_test_assert( array() === array_filter( $db->tables['items'], fn( $row ) => 202 === (int) $row['parent_id'] ), 'the removed times must be gone' );

/* 10. A course goes as a whole, a session that does not carry the course included ----- */
$db->tables['items'][202]['item_type'] = 'parent';
$db->tables['items'][206] = course_test_row( 206, [ 'course_id' => 0, 'parent_id' => 202, 'item_type' => 'session', 'name' => 'Part C' ] );
$before = array_keys( $db->tables['items'] );
$deleted = $controller->delete_item( new Roster_Test_Request( array( 'id' => 200 ), array() ) );
roster_test_assert( ! is_wp_error( $deleted ), 'a course must be deletable' );
$left = array_filter( $db->tables['items'], fn( $row ) => 200 === (int) $row['id'] || 200 === (int) $row['course_id'] || 202 === (int) $row['parent_id'] );
roster_test_assert( count( $before ) > count( $db->tables['items'] ) && array() === $left, 'a deleted course must leave no lesson or session behind' );
roster_test_assert( isset( $db->tables['items'][999] ), 'an item outside the course must stay' );

echo 'Roster course update test passed (' . $GLOBALS['roster_test_assertions'] . " assertions).\n";
