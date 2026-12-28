<?php
/**
 * The calendar personal-data export may only select columns its tables have.
 *
 * The events export once selected `visibility` and `calendar_audience`, which
 * the events table never had, so every export silently left events out.
 */
declare( strict_types=1 );

$root       = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events';
$schema     = (string) file_get_contents( $root . '/calendar/includes/class-iarf-cal-database.php' );
$repository = (string) file_get_contents( $root . '/class-events-repository.php' );
$failures   = array();
$checks     = 0;

/** Column names declared in one CREATE TABLE block. */
function cal_schema_columns( string $schema, string $variable ): array {
	if ( ! preg_match( '/\$' . preg_quote( $variable, '/' ) . '\s*=\s*"CREATE TABLE \$\w+ \((.*?)\)\s*\$charset_collate/s', $schema, $match ) ) {
		throw new RuntimeException( "Schema block not found: {$variable}" );
	}
	$columns = array();
	foreach ( preg_split( '/\R/', $match[1] ) as $line ) {
		if ( preg_match( '/^\s*([a-z_][a-z0-9_]*)\s+(bigint|int|tinyint|smallint|varchar|char|text|longtext|mediumtext|datetime|date|time|decimal|float|double|enum|json)\b/i', $line, $column ) ) {
			$columns[] = strtolower( $column[1] );
		}
	}
	return $columns;
}

/** Plain column names in a SELECT list, ignoring expressions and aliases. */
function cal_selected_columns( string $list ): array {
	$columns = array();
	foreach ( explode( ',', preg_replace( '/IF\(.*?\)\s+AS\s+\w+/s', '', $list ) ) as $part ) {
		$part = trim( $part );
		if ( preg_match( '/^[a-z_][a-z0-9_]*$/', $part ) ) {
			$columns[] = $part;
		}
	}
	return $columns;
}

if ( ! preg_match( '/function personal_data_rows\(.*?\n    }\n/s', $repository, $function ) ) {
	fwrite( STDERR, "personal_data_rows() not found\n" );
	exit( 1 );
}
$body = $function[0];

$expected = array(
	'events'        => array( 'sql_events', null ),
	'roster_items'  => array( 'sql_roster_items', null ),
	'subscriptions' => array( 'sql_subscriptions', 'subscriptions' ),
	'reminders'     => array( 'sql_reminder_subscriptions', 'reminders' ),
	'notifications' => array( 'sql_notifications', 'notifications' ),
);

// Direct SELECTs for events and roster items.
preg_match_all( '/"SELECT (.*?)\s+FROM \{\$(events|items)\}/s', $body, $selects, PREG_SET_ORDER );
$direct = array();
foreach ( $selects as $select ) {
	$direct[ 'events' === $select[2] ? 'events' : 'roster_items' ] = cal_selected_columns( $select[1] );
}
// Identity queries declare their column lists in an array.
preg_match_all( "/'(subscriptions|reminders|notifications)' => array\(\s*'table' => '\w+',\s*'columns' => '([^']+)'/s", $body, $identity, PREG_SET_ORDER );
foreach ( $identity as $query ) {
	$direct[ $query[1] ] = cal_selected_columns( $query[2] );
}

foreach ( $expected as $key => list( $variable ) ) {
	++$checks;
	if ( empty( $direct[ $key ] ) ) {
		$failures[] = "{$key}: no SELECT list found";
		continue;
	}
	$available = cal_schema_columns( $schema, $variable );
	$missing   = array_diff( $direct[ $key ], $available );
	if ( array() !== $missing ) {
		$failures[] = "{$key}: selects missing columns " . implode( ', ', $missing );
	}
}

++$checks;
if ( false !== strpos( $body, 'calendar_audience' ) || preg_match( '/\bvisibility\b/', $body ) ) {
	$failures[] = 'events export still names visibility or calendar_audience';
}

if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo "Calendar personal-data export columns test passed ({$checks} checks).\n";
