<?php
/**
 * wp iarf-cal roster repair-items: a roster child stored with roster_id 0 takes the roster of its parent session or
 * course. Counting writes nothing; applying writes only those rows, and a second run changes nothing. A child whose
 * owner has no roster, or whose owner is missing, stays as it is.
 */
declare(strict_types=1);

require __DIR__ . '/fixtures/roster_server_support.php';

/** A stored roster item row with every column the repair reads. */
function repair_test_item( int $id, int $roster_id, array $overrides = [] ): array {
    return array_merge( [
        'id' => $id, 'roster_id' => $roster_id, 'course_id' => 0, 'parent_id' => 0, 'item_type' => 'single', 'name' => 'Item ' . $id,
        'timezone' => 'Europe/Warsaw', 'date' => '2027-03-10 16:00:00', 'end_date' => null, 'created_by' => 9, 'manager_id' => 9,
        'participants' => '[]', 'notes' => '', 'status' => 'Planned', 'zoom_link' => null, 'edit_token' => null, 'recurrence_id' => null,
    ], $overrides );
}

$db = new Roster_Test_WPDB();
$GLOBALS['wpdb'] = $db;
$db->tables['items'] = [
    401 => repair_test_item( 401, 75, [ 'item_type' => 'course', 'name' => 'Course' ] ),
    402 => repair_test_item( 402, 0, [ 'course_id' => 401, 'name' => 'Lesson without roster' ] ),
    403 => repair_test_item( 403, 75, [ 'item_type' => 'parent', 'name' => 'Parent' ] ),
    404 => repair_test_item( 404, 0, [ 'parent_id' => 403, 'item_type' => 'session', 'name' => 'Session A' ] ),
    405 => repair_test_item( 405, 0, [ 'parent_id' => 403, 'item_type' => 'session', 'name' => 'Session B' ] ),
    406 => repair_test_item( 406, 0, [ 'parent_id' => 407, 'item_type' => 'session', 'name' => 'Owner without roster' ] ),
    407 => repair_test_item( 407, 0, [ 'item_type' => 'parent', 'name' => 'Parent without roster' ] ),
    408 => repair_test_item( 408, 0, [ 'name' => 'Orphan' ] ),
    409 => repair_test_item( 409, 0, [ 'course_id' => 410, 'name' => 'Child of another roster' ] ),
    410 => repair_test_item( 410, 76, [ 'item_type' => 'course', 'name' => 'Other course' ] ),
    411 => repair_test_item( 411, 0, [ 'parent_id' => 999, 'item_type' => 'session', 'name' => 'Missing parent' ] ),
];
roster_test_load_classes();

$before = $db->tables['items'];

/* 1. Counting reports what would change and writes nothing ---------------------- */
$counted = IARF_Cal_Database::repair_roster_children( false );
roster_test_assert( is_array( $counted ), 'the count must read the rows' );
roster_test_assert( 8 === $counted['without_roster'], 'eight rows must have no roster' );
roster_test_assert( 4 === $counted['would_repair'], 'four rows must belong to a roster through their parent or course' );
roster_test_assert( [ 75 => 3, 76 => 1 ] === $counted['by_roster'], 'the count must say which roster each row would take' );
roster_test_assert( 0 === $counted['repaired'], 'counting must repair nothing' );
roster_test_assert( $before === $db->tables['items'], 'counting must not change any row' );
roster_test_assert( ! array_filter( $db->statements, fn( $sql ) => str_starts_with( $sql, 'UPDATE' ) ), 'counting must not issue an update' );

/* 2. Applying gives each such row its owner's roster, and only those rows -------- */
$applied = IARF_Cal_Database::repair_roster_children( true );
roster_test_assert( 4 === $applied['repaired'], 'applying must repair the four rows' );
foreach ( [ 402 => 75, 404 => 75, 405 => 75, 409 => 76 ] as $id => $roster ) {
    roster_test_assert( $roster === (int) $db->item( $id )['roster_id'], "row {$id} must take roster {$roster}" );
}
foreach ( [ 401, 403, 406, 407, 408, 410, 411 ] as $id ) {
    roster_test_assert( $before[ $id ] === $db->item( $id ), "row {$id} must be left as it was" );
}

/* 3. A second run finds nothing to do ------------------------------------------- */
$again = IARF_Cal_Database::repair_roster_children( true );
roster_test_assert( 0 === $again['would_repair'] && 0 === $again['repaired'], 'a second run must change nothing' );

/* 4. The command counts without --apply and writes with it ----------------------- */
if ( ! class_exists( 'WP_CLI' ) ) {
    final class WP_CLI {
        public static array $lines = [];
        public static function line( $message ): void { self::$lines[] = (string) $message; }
        public static function error( $message ): void { throw new RuntimeException( (string) $message ); }
    }
}
$db->tables['items'] = $before;
$db->statements = [];
WP_CLI::$lines = [];
IARF_Cal_Database::cli_repair_roster_items( [], [] );
$counted_text = implode( "\n", WP_CLI::$lines );
roster_test_assert( 4 === json_decode( WP_CLI::$lines[0], true )['would_repair'] && str_contains( $counted_text, 'Nothing was written' ), 'the command without --apply must report the count and say nothing was written' );
roster_test_assert( $before === $db->tables['items'], 'the command without --apply must change no row' );

WP_CLI::$lines = [];
IARF_Cal_Database::cli_repair_roster_items( [], [ 'apply' => true ] );
$applied_text = implode( "\n", WP_CLI::$lines );
roster_test_assert( 4 === json_decode( WP_CLI::$lines[0], true )['repaired'] && ! str_contains( $applied_text, 'Nothing was written' ), 'the command with --apply must report the repair' );
roster_test_assert( 75 === (int) $db->item( 402 )['roster_id'] && 0 === (int) $db->item( 408 )['roster_id'], 'the command with --apply must repair the owned rows and leave the orphan' );

echo 'Roster repair items test passed (' . $GLOBALS['roster_test_assertions'] . " assertions).\n";
