<?php
/**
 * A post in a theme reaches the members who follow that theme and no others. A theme whose slug
 * extends another ('art' and 'arts') must not reach the followers of the shorter one. Runs the real
 * theme-subscriber worker over an SQLite copy of the usermeta table, with the delivery steps as
 * stand-ins that record who reached the per-recipient check.
 */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class ThemeFollowerDB {
	public string $prefix = 'wp_';
	public string $usermeta = 'wp_usermeta';
	public string $last_error = '';
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_usermeta (umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)' );
	}

	public function prepare( string $sql, ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? null;
			if ( '%d' === $match[0] ) return (string) (int) $value;
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $sql );
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function get_col( string $sql ): array {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN );
	}

	public function get_results( string $sql ): array {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ );
	}
}

$GLOBALS['wpdb'] = new ThemeFollowerDB();

function maybe_unserialize( $value ) {
	$data = @unserialize( (string) $value );
	return ( false === $data && 'b:0;' !== $value ) ? $value : $data;
}
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function do_action( ...$args ) {}
function bp_activity_get_meta( $activity_id, $key = '', $single = false ) {
	$meta = [ 'iarf_theme_slug' => 'art' ];
	return $meta[ $key ] ?? ( $single ? '' : [] );
}
function iarf_activity_share_course_id( $activity ) { return 0; }
function iarf_notification_get_activity_audience( $activity_id ) { return [ 'mode' => 'normal', 'user_ids' => [] ]; }
function iarf_notification_activity_is_force_notify_all( $activity ) { return false; }
function iarf_notification_filter_audience_candidates( $activity_id, $candidate_ids, $force_notify_all = false, $replace_for_only = true ) {
	return array_values( (array) $candidate_ids );
}
function bp_core_get_user_displayname( $user_id ) { return 'Author'; }
function get_avatar_url( $user_id ) { return ''; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function iarf_email_reply_audience( $activity, $author_id, $author_name ) { return []; }
/** The per-recipient check is the boundary: the real worker stops here and the test records who reached it. */
function iarf_notification_activity_course_readers( $activity, array $user_ids ) { return null; }
function iarf_notification_recipient_can_view_activity( $user_id, $activity, $course_readers = null ) {
	$GLOBALS['reached'][] = (int) $user_id;
	return false;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php';

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Theme follower exact-match test failed: {$message}\n" );
		exit( 1 );
	}
}

$members = [
	1 => [ 'global:art' ],
	2 => [ 'global:arts' ],
	3 => [ 'global:art-therapy' ],
	4 => [ 'global:music', 'global:art' ],
	6 => [ 'global:music' ],
];
foreach ( $members as $user_id => $subscriptions ) {
	$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (?, ?, ?)' )
		->execute( [ $user_id, 'iarf_theme_subscriptions', serialize( $subscriptions ) ] );
}

$GLOBALS['reached'] = [];
$activity = (object) [ 'id' => 90, 'user_id' => 5, 'component' => 'activity', 'type' => 'activity_update', 'content' => '<p>Hello</p>' ];
iarf_notify_theme_subscribers( $activity );

$reached = array_values( array_unique( $GLOBALS['reached'] ) );
sort( $reached );
check( [ 1, 4 ] === $reached, 'The followers reached were ' . json_encode( $reached ) . ', expected only the two who follow global:art' );

echo "Theme follower exact-match test passed ({$checks} assertions).\n";
