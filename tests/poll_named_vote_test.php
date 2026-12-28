<?php
/**
 * A named ballot is decided under the poll row's lock. The test runs the real cast_vote() over SQLite rows,
 * with a second ballot from the same member committed after this request's first check and before its
 * transaction, as a parallel request would commit it. SQLite has no row locks, so the lock is checked by
 * the order of the statements it relies on.
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ );
}

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function __( string $text, string $domain = 'default' ): string {
    return $text;
}

/** The fake $wpdb: the calls cast_vote() makes, over SQLite. FOR UPDATE is recorded and then ignored. */
final class PollVoteTestDb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var string[] Every statement in the order it ran, as written. */
    public array $statements = [];
    public ?Closure $before_transaction = null;
    public PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:' );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->pdo->sqliteCreateFunction( 'GREATEST', static fn( $a, $b ) => max( (int) $a, (int) $b ), 2 );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_activity_polls (id INTEGER PRIMARY KEY, is_multiple INTEGER NOT NULL DEFAULT 0, max_choices INTEGER NOT NULL DEFAULT 0, is_anonymous INTEGER NOT NULL DEFAULT 0, allow_vote_change INTEGER NOT NULL DEFAULT 0)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_activity_poll_options (id INTEGER PRIMARY KEY, poll_id INTEGER NOT NULL, vote_count INTEGER NOT NULL DEFAULT 0)' );
        // No unique key on the ballots, as in the tables the owner's data sits in.
        $this->pdo->exec( 'CREATE TABLE wp_iarf_activity_poll_votes (poll_id INTEGER NOT NULL, option_id INTEGER NOT NULL, user_id INTEGER NOT NULL, voted_at TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_activity_poll_tracking (poll_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (poll_id, user_id))' );
    }

    /** Fills the %s and %d placeholders in order, as wpdb::prepare() does, quoting the values. */
    public function prepare( string $query, ...$args ): string {
        if ( isset( $args[0] ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $position = 0;
        return preg_replace_callback(
            '/%([sd])/',
            function ( array $match ) use ( &$position, $args ): string {
                $value = $args[ $position++ ];
                return 'd' === $match[1] ? (string) (int) $value : $this->pdo->quote( (string) $value );
            },
            $query
        );
    }

    public function query( string $sql ) {
        $this->statements[] = $sql;
        if ( 'START TRANSACTION' === $sql && $this->before_transaction ) {
            $callback = $this->before_transaction;
            $this->before_transaction = null;
            $callback( $this );
        }
        if ( in_array( $sql, [ 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ], true ) ) {
            return true;
        }
        return $this->pdo->exec( str_replace( ' FOR UPDATE', '', $sql ) );
    }

    public function get_var( string $sql ) {
        $this->statements[] = $sql;
        $value = $this->pdo->query( str_replace( ' FOR UPDATE', '', $sql ) )->fetchColumn();
        return false === $value ? null : $value;
    }

    public function get_row( string $sql ) {
        $this->statements[] = $sql;
        $row = $this->pdo->query( str_replace( ' FOR UPDATE', '', $sql ) )->fetch( PDO::FETCH_OBJ );
        return false === $row ? null : $row;
    }

    public function get_col( string $sql ): array {
        $this->statements[] = $sql;
        return $this->pdo->query( str_replace( ' FOR UPDATE', '', $sql ) )->fetchAll( PDO::FETCH_COLUMN );
    }

    public function insert( string $table, array $data, array $formats = [] ) {
        $this->statements[] = "INSERT INTO {$table}";
        $columns = array_keys( $data );
        $sql = "INSERT INTO {$table} (" . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', array_fill( 0, count( $columns ), '?' ) ) . ')';
        try {
            $this->pdo->prepare( $sql )->execute( array_values( $data ) );
            return 1;
        } catch ( PDOException $error ) {
            return false;
        }
    }

    public function delete( string $table, array $where, array $formats = [] ) {
        $this->statements[] = "DELETE FROM {$table}";
        $clauses = [];
        $values = [];
        foreach ( $where as $column => $value ) {
            $clauses[] = "{$column} = ?";
            $values[] = $value;
        }
        $statement = $this->pdo->prepare( "DELETE FROM {$table} WHERE " . implode( ' AND ', $clauses ) );
        $statement->execute( $values );
        return $statement->rowCount();
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php';

/** The service with the visibility check stood in for: it is not what the ballot rules are about. */
final class PollVoteTestService extends IARF_Polls_Service {
    public function get_poll_response( $poll_id, $user_id ) {
        return [ 'id' => (int) $poll_id ];
    }
}

$GLOBALS['poll_vote_failures'] = [];
$GLOBALS['poll_vote_checks'] = 0;

function poll_vote_expect( bool $condition, string $label ): void {
    $GLOBALS['poll_vote_checks']++;
    if ( ! $condition ) {
        $GLOBALS['poll_vote_failures'][] = $label;
    }
}

function seed_poll( PollVoteTestDb $db, int $id, array $flags, array $option_ids ): void {
    $db->pdo->prepare( 'INSERT INTO wp_iarf_activity_polls (id, is_multiple, max_choices, is_anonymous, allow_vote_change) VALUES (?, ?, ?, ?, ?)' )
        ->execute( [ $id, $flags['is_multiple'] ?? 0, $flags['max_choices'] ?? 0, $flags['is_anonymous'] ?? 0, $flags['allow_vote_change'] ?? 0 ] );
    foreach ( $option_ids as $option_id ) {
        $db->pdo->prepare( 'INSERT INTO wp_iarf_activity_poll_options (id, poll_id, vote_count) VALUES (?, ?, 0)' )
            ->execute( [ $option_id, $id ] );
    }
}

/** A ballot that is already recorded, as an earlier request left it. */
function seed_ballot( PollVoteTestDb $db, int $poll_id, int $option_id, int $user_id ): void {
    $db->pdo->exec( "INSERT INTO wp_iarf_activity_poll_votes (poll_id, option_id, user_id) VALUES ({$poll_id}, {$option_id}, {$user_id})" );
    $db->pdo->exec( "UPDATE wp_iarf_activity_poll_options SET vote_count = vote_count + 1 WHERE id = {$option_id}" );
}

function ballots_of( PollVoteTestDb $db, int $poll_id, int $user_id ): int {
    return (int) $db->pdo->query( "SELECT COUNT(*) FROM wp_iarf_activity_poll_votes WHERE poll_id = {$poll_id} AND user_id = {$user_id}" )->fetchColumn();
}

function count_of_option( PollVoteTestDb $db, int $option_id ): int {
    return (int) $db->pdo->query( "SELECT vote_count FROM wp_iarf_activity_poll_options WHERE id = {$option_id}" )->fetchColumn();
}

function new_service_and_db(): array {
    $db = new PollVoteTestDb();
    $GLOBALS['wpdb'] = $db;
    return [ $db, new PollVoteTestService() ];
}

// 1. A first ballot on a named poll with nobody else voting is counted once. The statement order is checked.
[ $db, $service ] = new_service_and_db();
seed_poll( $db, 1, [], [ 11, 12 ] );
$result = $service->cast_vote( 1, [ 11 ], 7 );
poll_vote_expect( ! is_wp_error( $result ), 'a first ballot on a named poll is accepted' );
poll_vote_expect( 1 === ballots_of( $db, 1, 7 ) && 1 === count_of_option( $db, 11 ), 'a first ballot is counted once' );
$voted_at = (string) $db->pdo->query( 'SELECT voted_at FROM wp_iarf_activity_poll_votes WHERE poll_id = 1' )->fetchColumn();
poll_vote_expect( '' !== $voted_at && abs( (int) strtotime( $voted_at . ' UTC' ) - time() ) <= 120, 'a ballot carries the UTC time' );
$begin = array_search( 'START TRANSACTION', $db->statements, true );
$lock = false;
foreach ( $db->statements as $index => $statement ) {
    if ( str_contains( $statement, 'FOR UPDATE' ) && str_contains( $statement, 'iarf_activity_polls' ) ) {
        $lock = $index;
        break;
    }
}
$insert = false;
foreach ( $db->statements as $index => $statement ) {
    if ( str_starts_with( $statement, 'INSERT INTO wp_iarf_activity_poll_votes' ) ) {
        $insert = $index;
        break;
    }
}
poll_vote_expect(
    false !== $begin && false !== $lock && false !== $insert && $begin < $lock && $lock < $insert,
    'the poll row is locked after the transaction starts and before the ballot is written'
);

// 2. Another ballot from the same member commits after this request's first check and before its transaction.
//    The second ballot is refused, and only the first one is counted.
[ $db, $service ] = new_service_and_db();
seed_poll( $db, 2, [], [ 21, 22 ] );
$db->before_transaction = static function ( PollVoteTestDb $db ): void {
    seed_ballot( $db, 2, 22, 7 );
};
$result = $service->cast_vote( 2, [ 21 ], 7 );
poll_vote_expect(
    is_wp_error( $result ) && 'already_voted' === $result->get_error_code(),
    'a second ballot from the same member is refused when the first was committed before the lock'
);
poll_vote_expect( 1 === ballots_of( $db, 2, 7 ), 'a member has one ballot on a named poll after parallel requests' );
poll_vote_expect( 0 === count_of_option( $db, 21 ) && 1 === count_of_option( $db, 22 ), 'the refused ballot leaves the counts as they were' );

// 3. A change of ballot on a poll that allows changes reads the previous ballot under the lock, so the counts follow it.
[ $db, $service ] = new_service_and_db();
seed_poll( $db, 3, [ 'allow_vote_change' => 1 ], [ 31, 32 ] );
$db->before_transaction = static function ( PollVoteTestDb $db ): void {
    seed_ballot( $db, 3, 32, 7 );
};
$result = $service->cast_vote( 3, [ 31 ], 7 );
poll_vote_expect( ! is_wp_error( $result ), 'a changed ballot is accepted when the poll allows changes' );
poll_vote_expect( 1 === ballots_of( $db, 3, 7 ), 'a changed ballot replaces the earlier one' );
poll_vote_expect( 1 === count_of_option( $db, 31 ) && 0 === count_of_option( $db, 32 ), 'the counts follow the changed ballot' );

// 4. A ballot already cast cannot be cast again on a poll that does not allow changes.
[ $db, $service ] = new_service_and_db();
seed_poll( $db, 4, [], [ 41, 42 ] );
seed_ballot( $db, 4, 41, 8 );
$result = $service->cast_vote( 4, [ 42 ], 8 );
poll_vote_expect( is_wp_error( $result ) && 'already_voted' === $result->get_error_code(), 'a second ballot is refused on a poll without changes' );
poll_vote_expect( 1 === ballots_of( $db, 4, 8 ) && 0 === count_of_option( $db, 42 ), 'the refused ballot is not counted' );

if ( ! empty( $GLOBALS['poll_vote_failures'] ) ) {
    foreach ( $GLOBALS['poll_vote_failures'] as $failure ) {
        fwrite( STDERR, "FAIL: {$failure}\n" );
    }
    exit( 1 );
}

echo "Named poll vote checks passed ({$GLOBALS['poll_vote_checks']} assertions).\n";
