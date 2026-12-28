<?php
declare( strict_types = 1 );

/*
 * Doubled indexes: a non-unique index that a longer index on the same table already serves. Three checks:
 * the detection on the indexes an existing install has; the CREATE statements, which must no longer declare
 * them, because dbDelta would add them back on the next upgrade; and the command, which drops them only with --apply.
 */

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $inc . 'class-doubled-index-audit.php';

final class WP_CLI {
    /** @var string[] */
    public static array $lines = [];
    public static function line( string $text ): void {
        self::$lines[] = $text;
    }
    public static function success( string $text ): void {
        self::$lines[] = 'Success: ' . $text;
    }
}

final class Doubled_Index_Stub_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var string[] */
    public array $queries = [];
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $tables = [];

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace( '/%s/', "'" . (string) $arg . "'", $query, 1 );
        }
        return $query;
    }
    public function get_var( string $query ) {
        return preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $m ) && isset( $this->tables[ $m[1] ] ) ? $m[1] : null;
    }
    public function get_results( string $query, $output = null ): array {
        return preg_match( '/SHOW INDEX FROM `([^`]+)`/', $query, $m ) ? ( $this->tables[ $m[1] ] ?? [] ) : [];
    }
    public function query( string $statement ): bool {
        $this->queries[] = $statement;
        return true;
    }
}

/** SHOW INDEX rows for one table, from [name => [unique, columns]]. */
function index_rows( array $indexes ): array {
    $rows = [];
    foreach ( $indexes as $name => [ $unique, $columns ] ) {
        foreach ( $columns as $seq => $column ) {
            $rows[] = [
                'Key_name'     => $name,
                'Non_unique'   => $unique ? 0 : 1,
                'Seq_in_index' => $seq + 1,
                'Column_name'  => $column,
                'Index_type'   => 'BTREE',
                'Sub_part'     => null,
            ];
        }
    }
    return $rows;
}

/** The indexes an existing install has, as the earlier CREATE statements declared them. */
$existing = [
    'participants' => [ 'PRIMARY' => [ true, [ 'thread_id', 'user_id' ] ], 'user_id' => [ false, [ 'user_id' ] ], 'user_deleted' => [ false, [ 'user_id', 'is_deleted' ] ] ],
    'messages'     => [ 'PRIMARY' => [ true, [ 'id' ] ], 'thread_id' => [ false, [ 'thread_id' ] ], 'thread_id_id' => [ false, [ 'thread_id', 'id' ] ], 'thread_created' => [ false, [ 'thread_id', 'created_at' ] ], 'sender_id' => [ false, [ 'sender_id' ] ] ],
    'artifacts'    => [ 'PRIMARY' => [ true, [ 'id' ] ], 'meeting_id' => [ false, [ 'meeting_id' ] ], 'meeting_sort' => [ false, [ 'meeting_id', 'sort_order', 'id' ] ], 'group_id' => [ false, [ 'group_id' ] ], 'kind' => [ false, [ 'kind' ] ], 'media_object_uuid' => [ false, [ 'media_object_uuid' ] ] ],
    'types'        => [ 'PRIMARY' => [ true, [ 'id' ] ], 'group_slug' => [ true, [ 'group_id', 'slug' ] ], 'group_id' => [ false, [ 'group_id' ] ] ],
    'daily'        => [ 'PRIMARY' => [ true, [ 'id' ] ], 'unique_daily_entry' => [ true, [ 'date', 'user_id', 'metric' ] ], 'date' => [ false, [ 'date' ] ], 'metric' => [ false, [ 'metric' ] ] ],
    'search'       => [ 'PRIMARY' => [ true, [ 'id' ] ], 'unique_term_day' => [ true, [ 'date', 'term' ] ], 'date' => [ false, [ 'date' ] ] ],
];

$expected = [
    'participants' => [ 'user_id' ],
    'messages'     => [ 'thread_id' ],
    'artifacts'    => [ 'meeting_id' ],
    'types'        => [ 'group_id' ],
    'daily'        => [ 'date' ],
    'search'       => [ 'date' ],
];

$failures = [];
$expect   = static function ( bool $ok, string $message ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $message;
    }
};

// 1. The detection on the indexes an existing install has.
foreach ( $existing as $table => $indexes ) {
    $found = array_map( static fn( array $index ): string => $index['name'], IARF_Doubled_Index_Audit::redundant( index_rows( $indexes ) ) );
    sort( $found );
    $want = $expected[ $table ];
    sort( $want );
    $expect( $found === $want, "{$table}: doubled indexes were " . implode( ',', $found ) . '; expected ' . implode( ',', $want ) );
}

// 2. The CREATE statements in the source must declare no doubled index. The parsed block is checked first, so an empty result cannot pass by accident.
function create_block( string $source, string $variable ): string {
    $start = strpos( $source, 'CREATE TABLE $' . $variable . ' (' );
    $end   = false === $start ? false : strpos( $source, ') $charset_collate;', $start );
    return false === $end ? '' : substr( $source, $start, $end - $start );
}
function declared_rows( string $block ): array {
    $rows = [];
    foreach ( preg_split( '/\R/', $block ) ?: [] as $line ) {
        if ( ! preg_match( '/^\s*(UNIQUE\s+)?KEY\s+(\w+)\s*\(([^)]*)\)/i', $line, $m ) ) {
            continue;
        }
        foreach ( array_map( 'trim', explode( ',', $m[3] ) ) as $seq => $column ) {
            $rows[ $m[2] ][ 'unique' ] = ! empty( $m[1] );
            $rows[ $m[2] ][ 'columns' ][ $seq + 1 ] = $column;
        }
    }
    $flat = [];
    foreach ( $rows as $name => $index ) {
        $flat = array_merge( $flat, index_rows( [ $name => [ $index['unique'], array_values( $index['columns'] ) ] ] ) );
    }
    return $flat;
}
$declared = [
    'chat-core.php'      => [ 'table_participants', 'table_messages' ],
    'meetings-core.php'  => [ 'artifacts', 'types' ],
    'analytics-core.php' => [ 'table_daily', 'table_search' ],
];
foreach ( $declared as $file => $variables ) {
    $source = (string) file_get_contents( $inc . $file );
    foreach ( $variables as $variable ) {
        $block = create_block( $source, $variable );
        $expect( '' !== $block, "{$file}: the CREATE statement for \${$variable} was not found" );
        $rows = declared_rows( $block );
        $expect( count( $rows ) > 0, "{$file}: no keys were parsed for \${$variable}" );
        $found = array_map( static fn( array $index ): string => $index['name'], IARF_Doubled_Index_Audit::redundant( $rows ) );
        $expect( [] === $found, "{$file}: \${$variable} still declares doubled indexes: " . implode( ',', $found ) );
    }
}

// 3. The command: nothing changes without --apply; with it, exactly the reported statements run.
require $inc . 'class-doubled-index-command.php';
$db = new Doubled_Index_Stub_DB();
foreach ( [
    'iarf_chat_participants'         => $existing['participants'],
    'iarf_chat_messages'             => $existing['messages'],
    'iarf_group_meeting_artifacts'   => $existing['artifacts'],
    'iarf_group_meeting_types'       => $existing['types'],
    'iarf_analytics_daily'           => $existing['daily'],
    'iarf_analytics_search'          => $existing['search'],
] as $name => $indexes ) {
    $db->tables[ 'wp_' . $name ] = index_rows( $indexes );
}
$GLOBALS['wpdb'] = $db;

$statements = [
    'ALTER TABLE `wp_iarf_chat_participants` DROP INDEX `user_id`;',
    'ALTER TABLE `wp_iarf_chat_messages` DROP INDEX `thread_id`;',
    'ALTER TABLE `wp_iarf_group_meeting_artifacts` DROP INDEX `meeting_id`;',
    'ALTER TABLE `wp_iarf_group_meeting_types` DROP INDEX `group_id`;',
    'ALTER TABLE `wp_iarf_analytics_daily` DROP INDEX `date`;',
    'ALTER TABLE `wp_iarf_analytics_search` DROP INDEX `date`;',
];

WP_CLI::$lines = [];
( new IARF_Doubled_Index_Command() )( [], [] );
$expect( [] === $db->queries, 'the command changed a table without --apply' );
foreach ( $statements as $statement ) {
    $listed = array_filter( WP_CLI::$lines, static fn( string $line ): bool => str_starts_with( $line, $statement . ' -- ' ) );
    $expect( 1 === count( $listed ), "the report does not list exactly one line for: {$statement}" );
}
$expect( str_contains( (string) end( WP_CLI::$lines ), 'Nothing was changed' ), 'the report does not say that nothing was changed' );

WP_CLI::$lines = [];
( new IARF_Doubled_Index_Command() )( [], [ 'apply' => true ] );
$expect( $statements === $db->queries, 'with --apply the command ran: ' . implode( ' | ', $db->queries ) );

if ( [] !== $failures ) {
    fwrite( STDERR, "Doubled index audit failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "Doubled index audit passed.\n";
