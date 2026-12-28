<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_CLI {
	/** @var list<string> */
	public static array $lines = [];
	/** @var array<string,callable> */
	public static array $commands = [];

	public static function log( string $message ): void {
		self::$lines[] = $message;
	}

	public static function add_command( string $name, callable $callable ): void {
		self::$commands[ $name ] = $callable;
	}
}

/** Answers the two statements the prune issues: it reads the states and the date bound, and honours LIMIT. */
final class Prune_Test_Wpdb {
	public string $prefix = 'wp_';
	/** @var list<array{id:int,state:string,expires_at:string}> */
	public array $rows = [];
	/** @var list<string> */
	public array $statements = [];

	public function prepare( string $sql, ...$values ): string {
		foreach ( $values as $value ) {
			$literal = is_int( $value ) ? (string) $value : "'" . $value . "'";
			$sql = (string) preg_replace( '/%[sd]/', $literal, $sql, 1 );
		}
		return $sql;
	}

	public function get_var( string $sql ): int {
		$this->statements[] = $sql;
		return count( $this->matching( $sql ) );
	}

	public function query( string $sql ): int {
		$this->statements[] = $sql;
		$limit = preg_match( '/LIMIT (\d+)/', $sql, $found ) === 1 ? (int) $found[1] : PHP_INT_MAX;
		$hit = array_slice( $this->matching( $sql ), 0, $limit );
		$hit_ids = array_column( $hit, 'id' );
		$this->rows = array_values( array_filter( $this->rows, static fn( array $row ): bool => ! in_array( $row['id'], $hit_ids, true ) ) );
		return count( $hit );
	}

	/** @return list<array{id:int,state:string,expires_at:string}> */
	private function matching( string $sql ): array {
		preg_match( '/state IN \(([^)]*)\)/', $sql, $states_found );
		preg_match( "/expires_at < '([^']*)'/", $sql, $before_found );
		$states = array_map( static fn( string $state ): string => trim( $state, " '" ), explode( ',', $states_found[1] ) );
		return array_values( array_filter(
			$this->rows,
			static fn( array $row ): bool => in_array( $row['state'], $states, true ) && $row['expires_at'] < $before_found[1]
		) );
	}
}

$GLOBALS['prune_test_assertions'] = 0;

function prune_test_assert( bool $condition, string $message ): void {
	$GLOBALS['prune_test_assertions']++;
	if ( ! $condition ) {
		fwrite( STDERR, "Reply token prune test failed: {$message}\n" );
		exit( 1 );
	}
}

function prune_test_at( int $timestamp ): string {
	return gmdate( 'Y-m-d H:i:s', $timestamp );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-email-reply-capability-store.php';

$now = 1800000000;
$before = $now - IARF_Email_Reply_Token_Prune::KEEP_SECONDS;
$old = $before - DAY_IN_SECONDS;
$fixture = static function () use ( $now, $before, $old ): array {
	return [
		[ 'id' => 1, 'state' => 'issued', 'expires_at' => prune_test_at( $old ) ],
		[ 'id' => 2, 'state' => 'consumed', 'expires_at' => prune_test_at( $old ) ],
		[ 'id' => 3, 'state' => 'expired', 'expires_at' => prune_test_at( $old ) ],
		[ 'id' => 4, 'state' => 'processing', 'expires_at' => prune_test_at( $before - 10 * DAY_IN_SECONDS ) ],
		[ 'id' => 5, 'state' => 'issued', 'expires_at' => prune_test_at( $before + DAY_IN_SECONDS ) ],
		[ 'id' => 6, 'state' => 'issued', 'expires_at' => prune_test_at( $now + HOUR_IN_SECONDS ) ],
		[ 'id' => 7, 'state' => 'revoked', 'expires_at' => prune_test_at( $before ) ],
	];
};

// Counting changes nothing and runs no delete.
$GLOBALS['wpdb'] = new Prune_Test_Wpdb();
$GLOBALS['wpdb']->rows = $fixture();
WP_CLI::$lines = [];
IARF_Email_Reply_Token_Prune::cli( [], [], $now );
prune_test_assert( in_array( 'Reply tokens that expired before ' . prune_test_at( $before ) . ' UTC: 4', WP_CLI::$lines, true ), 'The count did not report the four tokens that expired more than 90 days ago.' );
prune_test_assert( in_array( 'Counted only. Run again with --apply to remove them.', WP_CLI::$lines, true ), 'The count did not say that it changes nothing.' );
prune_test_assert( count( $GLOBALS['wpdb']->rows ) === 7, 'Counting changed stored rows.' );
prune_test_assert( ! array_filter( $GLOBALS['wpdb']->statements, static fn( string $sql ): bool => str_starts_with( $sql, 'DELETE' ) ), 'Counting issued a delete.' );

// With --apply, exactly the expired-long-ago tokens go: the boundary, the recent and the unexpired stay.
$GLOBALS['wpdb'] = new Prune_Test_Wpdb();
$GLOBALS['wpdb']->rows = $fixture();
WP_CLI::$lines = [];
IARF_Email_Reply_Token_Prune::cli( [], [ 'apply' => true ], $now );
prune_test_assert( in_array( 'Removed reply tokens: 4', WP_CLI::$lines, true ), 'The apply run did not report four removed tokens.' );
prune_test_assert( array_column( $GLOBALS['wpdb']->rows, 'id' ) === [ 5, 6, 7 ], 'The apply run removed the wrong tokens.' );

// A large backlog goes in batches of 500 until one comes back short.
$GLOBALS['wpdb'] = new Prune_Test_Wpdb();
$GLOBALS['wpdb']->rows = array_map(
	static fn( int $id ): array => [ 'id' => $id, 'state' => 'issued', 'expires_at' => prune_test_at( $old ) ],
	range( 1, 1200 )
);
WP_CLI::$lines = [];
IARF_Email_Reply_Token_Prune::cli( [], [ 'apply' => true ], $now );
$deletes = array_values( array_filter( $GLOBALS['wpdb']->statements, static fn( string $sql ): bool => str_starts_with( $sql, 'DELETE' ) ) );
prune_test_assert( count( $deletes ) === 3, 'A backlog of 1200 was not removed in three batches.' );
prune_test_assert( str_ends_with( $deletes[0], 'LIMIT 500' ), 'The first batch was not limited to 500 rows.' );
prune_test_assert( $GLOBALS['wpdb']->rows === [] && in_array( 'Removed reply tokens: 1200', WP_CLI::$lines, true ), 'The backlog was not fully removed.' );

// The command is registered under WP-CLI and reads the clock itself.
prune_test_assert( isset( WP_CLI::$commands['iarf-network reply-tokens prune'] ), 'The prune command is not registered with WP-CLI.' );
$GLOBALS['wpdb'] = new Prune_Test_Wpdb();
$GLOBALS['wpdb']->rows = [ [ 'id' => 9, 'state' => 'issued', 'expires_at' => prune_test_at( time() - 100 * DAY_IN_SECONDS ) ] ];
WP_CLI::$lines = [];
( WP_CLI::$commands['iarf-network reply-tokens prune'] )( [], [] );
prune_test_assert( preg_grep( '/^Reply tokens that expired before .* UTC: 1$/', WP_CLI::$lines ) !== [], 'The registered command did not count the one expired token.' );

echo "Reply token prune test passed ({$GLOBALS['prune_test_assertions']} assertions).\n";
