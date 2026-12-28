<?php
/**
 * The group roster endpoint and the container update change only the settings a request sends.
 * A group can hold several rosters: the group endpoint changes the first one and leaves the others
 * alone. A nullable setting sent as null or '' is cleared, and an invalid contact email is refused
 * before anything is written.
 */
declare(strict_types=1);

require __DIR__ . '/fixtures/roster_server_support.php';

/** A stored roster row with every column the roster reads. */
function group_settings_row( int $id, int $group_id, array $overrides = [] ): array {
    return array_merge( [
        'id' => $id, 'group_id' => $group_id, 'name' => 'Duty ' . $id, 'item_name_singular' => 'Shift',
        'item_name_plural' => 'Shifts', 'name_field_label' => 'Title', 'role_fields' => '["Host","Guest"]',
        'share_token' => null, 'guest_role_map' => 'Host,Guest', 'one_per_weekend' => 0, 'enable_courses' => 1,
        'guest_start_date' => '2027-01-01', 'guest_end_date' => '2027-12-31', 'contact_email' => 'duty@example.test',
        'notify_on_submission' => 0, 'reminder_hours_before' => 24, 'period_type' => 'weekly', 'container_type' => 'duty_roster',
    ], $overrides );
}

$db = new Roster_Test_WPDB();
$GLOBALS['wpdb'] = $db;
$db->tables['rosters'] = [
    74 => group_settings_row( 74, 30 ),
    75 => group_settings_row( 75, 31, [ 'name' => 'First duty' ] ),
    76 => group_settings_row( 76, 31, [ 'name' => 'Second duty', 'contact_email' => 'second@example.test', 'guest_start_date' => '2027-02-01' ] ),
];

roster_test_load_classes();
$controller = new IARF_Cal_REST_Roster_Controller();

/* 1. A name sent for a group with two rosters changes only the first one ------- */
$before_second = $db->tables['rosters'][76];
$before_other_group = $db->tables['rosters'][74];
$renamed = $controller->update_group_roster( new Roster_Test_Request( [ 'group_id' => 31 ], [ 'name' => 'Renamed duty' ] ) );
roster_test_assert( ! is_wp_error( $renamed ), 'a group roster name change must be accepted' );
roster_test_assert( 'Renamed duty' === $db->tables['rosters'][75]['name'], 'the first roster of the group must take the sent name' );
roster_test_assert( $before_second === $db->tables['rosters'][76], 'the second roster of the group must keep every setting' );
roster_test_assert( $before_other_group === $db->tables['rosters'][74], 'a roster of another group must not change' );
roster_test_assert( 'duty@example.test' === $db->tables['rosters'][75]['contact_email'] && '2027-01-01' === $db->tables['rosters'][75]['guest_start_date'], 'settings the request did not send must be kept' );

/* 2. null and '' clear the nullable settings the request names ------------------ */
$cleared = $controller->update_group_roster( new Roster_Test_Request( [ 'group_id' => 31 ], [
    'contact_email'    => null,
    'guest_start_date' => '',
    'guest_end_date'   => null,
    'guest_role_map'   => '',
] ) );
roster_test_assert( ! is_wp_error( $cleared ), 'clearing nullable group settings must be accepted' );
$first = $db->tables['rosters'][75];
roster_test_assert( null === $first['contact_email'], 'a null contact email must be stored as NULL' );
roster_test_assert( null === $first['guest_start_date'] && null === $first['guest_end_date'], 'empty and null guest dates must be stored as NULL' );
roster_test_assert( null === $first['guest_role_map'], 'an empty guest role map must be stored as NULL' );
roster_test_assert( 'Renamed duty' === $first['name'], 'a setting the request did not send must survive a clearing request' );
roster_test_assert( $before_second === $db->tables['rosters'][76], 'clearing the first roster must still leave the second alone' );

/* 3. An invalid contact email is refused and writes nothing ---------------------- */
$before_refused = $db->tables['rosters'][75];
$refused = $controller->update_group_roster( new Roster_Test_Request( [ 'group_id' => 31 ], [ 'name' => 'Should not be saved', 'contact_email' => 'not-an-email' ] ) );
roster_test_assert( is_wp_error( $refused ) && 400 === ( $refused->get_error_data()['status'] ?? 0 ), 'an invalid contact email must answer 400' );
roster_test_assert( $before_refused === $db->tables['rosters'][75], 'a refused contact email must write nothing' );

/* 4. A group without a roster gets one with defaults for what was not sent ------- */
$created = $controller->update_group_roster( new Roster_Test_Request( [ 'group_id' => 33 ], [ 'name' => 'New duty' ] ) );
roster_test_assert( ! is_wp_error( $created ), 'a group without a roster must get one' );
$new_rows = array_values( array_filter( $db->tables['rosters'], fn( $row ) => 33 === (int) $row['group_id'] ) );
roster_test_assert( 1 === count( $new_rows ), 'exactly one roster must be created for the group' );
roster_test_assert( 'New duty' === $new_rows[0]['name'] && 'Item' === $new_rows[0]['item_name_singular'], 'a new roster must take the sent name and the default item name' );
roster_test_assert( '["Host","Guest"]' === $new_rows[0]['role_fields'] && 24 === (int) $new_rows[0]['reminder_hours_before'], 'a new roster must take the default roles and reminder' );

/* 5. A container update clears the cadence and the guest window when they are sent as null or '' -- */
$db->tables['rosters'][75] = group_settings_row( 75, 31, [ 'name' => 'Renamed duty', 'period_type' => 'weekly', 'guest_start_date' => '2027-01-01', 'guest_end_date' => '2027-12-31', 'guest_role_map' => 'Host' ] );
$container = $controller->update_container( new Roster_Test_Request( [ 'id' => 75 ], [
    'period_type'      => null,
    'guest_start_date' => null,
    'guest_end_date'   => '',
    'guest_role_map'   => null,
    'contact_email'    => '',
] ) );
roster_test_assert( ! is_wp_error( $container ), 'clearing a container cadence and guest window must be accepted' );
$container_row = $db->tables['rosters'][75];
roster_test_assert( null === $container_row['period_type'], 'a null cadence must be stored as NULL' );
roster_test_assert( null === $container_row['guest_start_date'] && null === $container_row['guest_end_date'], 'a null or empty guest window must be stored as NULL' );
roster_test_assert( null === $container_row['guest_role_map'] && null === $container_row['contact_email'], 'a null role map and an empty contact email must be stored as NULL' );
roster_test_assert( 'Renamed duty' === $container_row['name'] && 'Shift' === $container_row['item_name_singular'], 'a container setting the request did not send must be kept' );

echo 'Roster group settings test passed (' . $GLOBALS['roster_test_assertions'] . " assertions).\n";
