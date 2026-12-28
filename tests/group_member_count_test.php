<?php
/**
 * A group's stored number of members is the number its list shows.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$count_hooks = [];
$count_meta  = [ 1 => 2, 2 => 1, 3 => 7 ];
$count_saves = [];

function add_action( string $hook, callable $callback, int $priority = 10, int $arguments = 1 ): void {
	$GLOBALS['count_hooks'][ $hook ] = [ $callback, $priority, $arguments ];
}
function buddypress(): object {
	return (object) [ 'groups' => (object) [ 'table_name' => 'wp_bp_groups', 'table_name_members' => 'wp_bp_groups_members' ] ];
}
function groups_get_groupmeta( int $group_id, string $key ) {
	return 'total_member_count' === $key ? $GLOBALS['count_meta'][ $group_id ] ?? '' : '';
}
function groups_update_groupmeta( int $group_id, string $key, $value ): bool {
	$GLOBALS['count_meta'][ $group_id ] = $value;
	$GLOBALS['count_saves'][]           = "{$key} {$group_id}";
	return true;
}

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-member-count.php';

$check = static function ( $expected, $actual, string $message ): void {
	if ( $expected !== $actual ) throw new RuntimeException( $message . ': ' . var_export( $actual, true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion.
};

$wpdb = new Calendar_Reminder_Sqlite_Database();
$wpdb->exec_schema( '
	CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, user_status INTEGER DEFAULT 0);
	CREATE TABLE wp_bp_groups (id INTEGER PRIMARY KEY);
	CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER, is_confirmed INTEGER DEFAULT 1, is_banned INTEGER DEFAULT 0);
	INSERT INTO wp_users VALUES (10,0),(11,0),(12,0),(13,2);
	INSERT INTO wp_bp_groups VALUES (1),(2),(3);
	INSERT INTO wp_bp_groups_members (group_id,user_id,is_confirmed,is_banned) VALUES (1,10,1,0),(1,11,1,0),(1,12,1,0),(1,13,1,0),(1,14,1,0),(2,10,1,0),(2,11,0,0),(2,12,1,1);
' );
$GLOBALS['wpdb'] = $wpdb;

IARF_Group_Member_Count::register_hooks();
$check( [ 11, 11, 11, 20 ], array_column( $count_hooks, 1 ), 'the count follows the one of BuddyPress' );

call_user_func( $count_hooks['groups_member_after_save'][0], (object) [ 'group_id' => 1 ] );
$check( [ 1 => 3, 2 => 1, 3 => 7 ], $count_meta, 'members who were never active count; marked and deleted accounts do not' );
call_user_func( $count_hooks['bp_groups_member_after_delete'][0], 11, 2 );
$check( [ 'total_member_count 1' ], $count_saves, 'requests and banned people are not members, and a right number is not written again' );
call_user_func( $count_hooks['iarf_group_hierarchy_reconcile'][0] );
$check( [ 1 => 3, 2 => 1, 3 => 0 ], $count_meta, 'the daily run corrects every group, an empty one too' );

fwrite( STDOUT, "group_member_count_test: passed\n" );
