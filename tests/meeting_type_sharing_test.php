<?php
/**
 * Which kinds of document a meeting type shares with the calendar.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

function add_action( ...$args ): void {}
function sanitize_key( $value ): string {
	return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $value ) );
}

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/meetings-core.php';

$wpdb = new Calendar_Reminder_Sqlite_Database();
$wpdb->exec_schema( "
	CREATE TABLE wp_iarf_group_meeting_types (id INTEGER PRIMARY KEY, group_id INTEGER, default_shared_artifacts TEXT);
	INSERT INTO wp_iarf_group_meeting_types VALUES (1,5,'[\"minutes\",\"recording\"]'),(2,5,NULL),(3,6,'[\"minutes\"]'),(4,5,'broken');
" );
$GLOBALS['wpdb'] = $wpdb;

foreach ( [
	'a kind the type shares'         => [ true, 5, 1, 'minutes' ],
	'a kind it does not share'       => [ false, 5, 1, 'agenda' ],
	'an unknown kind counts as other' => [ false, 5, 1, 'poem' ],
	'a type without a choice'        => [ false, 5, 2, 'minutes' ],
	'a type of another group'        => [ false, 5, 3, 'minutes' ],
	'a value that cannot be read'    => [ false, 5, 4, 'minutes' ],
	'a type that is gone'            => [ false, 5, 9, 'minutes' ],
	'a meeting without a type'       => [ false, 5, 0, 'minutes' ],
] as $what => [ $expected, $group_id, $type_id, $kind ] ) {
	if ( $expected !== iarf_meetings_type_shares_artifact( $group_id, $type_id, $kind ) ) throw new RuntimeException( $what ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion.
}

fwrite( STDOUT, "meeting_type_sharing_test: passed\n" );
