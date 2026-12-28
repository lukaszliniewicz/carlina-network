<?php
/**
 * The old roster links: a share link leads to the app's guest page and keeps only the edit link's
 * query, and a group's roster page leads to the app's roster of that group.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/roster-share-redirect.php';

$failures = [];
$check    = static function ( string $name, string $actual, string $expected ) use ( &$failures ): void {
	if ( $actual !== $expected ) {
		$failures[] = $name . ': got ' . $actual . ', expected ' . $expected;
	}
};

$check( 'bare share link', iarf_cal_roster_share_path( 'abc123' ), '/network/roster/share/abc123/' );
$check(
	'edit link keeps its two parameters and nothing else',
	iarf_cal_roster_share_path( 'abc123', [ 'utm_source' => 'mail', 'edit_item' => '21', 'token' => 'own-token' ] ),
	'/network/roster/share/abc123/?edit_item=21&token=own-token'
);
$check( 'token is one encoded path segment', iarf_cal_roster_share_path( 'a b/c' ), '/network/roster/share/a%20b%2Fc/' );

if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo "roster share redirect: ok\n";
