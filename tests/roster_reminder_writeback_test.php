<?php
/**
 * The duty reminder's notified marks, written through the real roster repository over a
 * small in-memory table. A mark lands only on a role still held by the person who was
 * reminded, and only if the item has not changed since it was read.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

function absint( $value ): int { return abs( (int) $value ); }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function wp_json_encode( $value ) { return json_encode( $value ); }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/class-events-repository.php';

function writeback_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Roster write-back test failed: {$message}\n" );
        exit( 1 );
    }
}

/** Roster item rows keyed by id, with the few statements the repository runs for a mark. */
final class RosterWriteDb {
    public string $prefix = 'wp_';
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];
    /** Runs once after the next read, as a sign-up made meanwhile would. */
    public ?Closure $after_read = null;

    public function prepare( $sql, ...$args ) { return [ (string) $sql, $args ]; }

    public function get_var( $prepared ) {
        [ $sql, $args ] = $prepared;
        return str_contains( $sql, 'SHOW TABLES' ) ? (string) $args[0] : null;
    }

    public function get_row( $prepared ) {
        [ , $args ] = $prepared;
        $row = $this->rows[ (int) $args[0] ] ?? null;
        if ( null === $row ) return null;
        $read = (object) $row;
        if ( $this->after_read ) {
            $change = $this->after_read;
            $this->after_read = null;
            $change( $this );
        }
        return $read;
    }

    /** @param array<string,mixed> $data @param array<string,mixed> $where */
    public function update( $table, $data, $where, $formats = null, $where_formats = null ) {
        $row = $this->rows[ (int) $where['id'] ] ?? null;
        if ( null === $row ) return 0;
        foreach ( $where as $column => $value ) {
            if ( (string) ( $row[ $column ] ?? '' ) !== (string) $value ) return 0;
        }
        foreach ( $data as $column => $value ) {
            $this->rows[ (int) $where['id'] ][ $column ] = $value;
        }
        return 1;
    }
}

$GLOBALS['wpdb'] = new RosterWriteDb();

/** @return array<string, array<string, mixed>> */
function writeback_participants( int $item_id ): array {
    return json_decode( (string) $GLOBALS['wpdb']->rows[ $item_id ]['participants'], true ) ?: [];
}

function writeback_reset( array $participants ): void {
    $GLOBALS['wpdb']->rows = [
        5 => [
            'id' => 5,
            'participants' => json_encode( $participants ),
            'updated_at' => '2026-12-01 10:00:00',
        ],
    ];
    $GLOBALS['wpdb']->after_read = null;
}

$start_key = '2027-01-05T09:00:00Z';
$held = [
    'Coordinator' => [ 'id' => 7, 'name' => 'Ada', 'email' => 'ada@example.test' ],
    'Assistant' => [ 'id' => 8, 'name' => 'Ben', 'email' => 'ben@example.test' ],
];

// Both roles are still held by the people who were reminded: both are marked for this start, and the
// entries keep their other fields.
writeback_reset( $held );
writeback_assert(
    IARF_Events_Repository::mark_roster_roles_notified( 5, [ 'Coordinator' => 7, 'Assistant' => 8 ], $start_key ),
    'marks are written when the duties are still held'
);
$marked = writeback_participants( 5 );
writeback_assert( ( $marked['Coordinator']['notified'] ?? false ) === true && ( $marked['Coordinator']['notified_for'] ?? '' ) === $start_key, 'the coordinator is marked for the start' );
writeback_assert( ( $marked['Assistant']['notified'] ?? false ) === true, 'the assistant is marked for the start' );
writeback_assert( ( $marked['Coordinator']['email'] ?? '' ) === 'ada@example.test', 'the entry keeps the person it names' );

// A role handed to someone else before the write is not marked for the person who was reminded; the
// new holder and the other role are untouched.
writeback_reset( [
    'Coordinator' => [ 'id' => 7, 'name' => 'Ada', 'email' => 'ada@example.test' ],
    'Assistant' => [ 'id' => 9, 'name' => 'Cem', 'email' => 'cem@example.test' ],
] );
IARF_Events_Repository::mark_roster_roles_notified( 5, [ 'Coordinator' => 7, 'Assistant' => 8 ], $start_key );
$handed_over = writeback_participants( 5 );
writeback_assert( ( $handed_over['Coordinator']['notified'] ?? false ) === true, 'a role still held by the reminded person is marked' );
writeback_assert( ! isset( $handed_over['Assistant']['notified'] ) && ( $handed_over['Assistant']['id'] ?? 0 ) === 9, 'a role now held by someone else is not marked for the earlier person' );

// The item changes between the read and the write: the write does not apply, and the other person's sign-up stays.
writeback_reset( $held );
$GLOBALS['wpdb']->after_read = static function ( RosterWriteDb $db ): void {
    $db->rows[5]['participants'] = json_encode( [
        'Coordinator' => [ 'id' => 11, 'name' => 'Dee', 'email' => 'dee@example.test' ],
        'Assistant' => [ 'id' => 8, 'name' => 'Ben', 'email' => 'ben@example.test' ],
    ] );
    $db->rows[5]['updated_at'] = '2026-12-02 09:00:00';
};
IARF_Events_Repository::mark_roster_roles_notified( 5, [ 'Coordinator' => 7, 'Assistant' => 8 ], $start_key );
$after_change = writeback_participants( 5 );
writeback_assert( ( $after_change['Coordinator']['id'] ?? 0 ) === 11 && ! isset( $after_change['Coordinator']['notified'] ), 'a sign-up made while the reminders were sent is not overwritten' );

// Nothing reminded is still held: nothing is written.
writeback_reset( $held );
$before = $GLOBALS['wpdb']->rows[5]['updated_at'];
writeback_assert(
    IARF_Events_Repository::mark_roster_roles_notified( 5, [ 'Coordinator' => 99 ], $start_key ) === true
        && $GLOBALS['wpdb']->rows[5]['updated_at'] === $before
        && ! isset( writeback_participants( 5 )['Coordinator']['notified'] ),
    'a role reminded for someone who no longer holds it is not marked'
);

echo "Roster reminder write-back test passed.\n";
