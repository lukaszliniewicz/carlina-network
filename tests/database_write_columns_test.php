<?php

declare(strict_types=1);

// Every column a database write of the plugin names must be a column of its table, and a write must not leave a time to
// the database, which would fill it in the server's zone while the readers take it for UTC. The stand-ins of the other
// tests accept any column, so this test compares the writes in the source with the table definitions in the source.
//
// A write is checked when its table and at least one of its columns can be read from the source. The rest is counted.
// When the count of checked writes drops, a new way of writing has appeared that tests/fixtures/database_write_scanner.php
// does not follow: teach it that way, or lower the number below when the writes themselves are gone.

const EXPECTED_CHECKED_WRITES = 540;

ini_set( 'memory_limit', '1G' );
define( 'ABSPATH', __DIR__ . '/' );

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require_once __DIR__ . '/fixtures/database_write_scanner.php';
require_once $plugin . '/inc/contacts/class-group-contacts-schema.php';
require_once $plugin . '/inc/localization/class-activity-translation-schema.php';

// Writes that leave a time to the database on purpose, by file and table.
$own_stamp = [
    'class-contributor-service.php iarf_lms_courses' => 'the next statement stamps the course, only when this one changed a value',
];
// Tables that WordPress, BuddyPress and the Library define.
$foreign_table = '/^(?:bp_|free_library_|(?:options|posts|postmeta|users|usermeta|comments|signups)$)/';

/**
 * @param array<string,array<string,string>> $tables
 * @param list<array{kind:string,at:string,table:?string,data:list<string>,where:list<string>,whole:bool}> $writes
 * @param array<string,string> $own_stamp
 * @return array{checked:int,whole:int,foreign:int,unread:int,problems:list<string>}
 */
function database_write_columns_report( array $tables, array $writes, array $own_stamp, string $foreign_table ): array {
    $report = [ 'checked' => 0, 'whole' => 0, 'foreign' => 0, 'unread' => 0, 'problems' => [] ];
    foreach ( $writes as $write ) {
        $table = (string) $write['table'];
        if ( '' !== $table && preg_match( $foreign_table, $table ) ) {
            ++$report['foreign'];
            continue;
        }
        if ( ! isset( $tables[ $table ] ) || [] === $write['data'] ) {
            ++$report['unread'];
            continue;
        }
        ++$report['checked'];
        foreach ( array_diff( array_merge( $write['data'], $write['where'] ), array_keys( $tables[ $table ] ) ) as $column ) {
            $report['problems'][] = "{$write['at']} writes {$table}.{$column}, which is no column of that table";
        }
        if ( ! $write['whole'] ) continue;
        ++$report['whole'];
        if ( isset( $own_stamp[ preg_replace( '/:\d+$/', '', basename( $write['at'] ) ) . ' ' . $table ] ) ) continue;
        $automatic = 'insert' === $write['kind'] ? '/\bDEFAULT\s+CURRENT_TIMESTAMP/i' : '/\bON\s+UPDATE\s+CURRENT_TIMESTAMP/i';
        foreach ( array_diff( array_keys( preg_grep( $automatic, $tables[ $table ] ) ), $write['data'] ) as $column ) {
            $report['problems'][] = "{$write['at']} leaves {$table}.{$column} to the database, which fills it in the server's zone: write it in UTC";
        }
    }
    return $report;
}

// The check itself, on a table and three writes of which two are wrong.
$sample = (string) tempnam( sys_get_temp_dir(), 'write-columns-' );
file_put_contents( $sample, <<<'SOURCE'
<?php
final class Write_Columns_Sample {
    private function table() { global $wpdb; return $wpdb->prefix . 'sample_rows'; }
    public function install() { return "CREATE TABLE {$this->table()} (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        title varchar(20) NOT NULL DEFAULT '',
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id)
    )"; }
    public function good( $title ) { global $wpdb; $data = [ 'title' => $title ]; $data['updated_at'] = gmdate( 'Y-m-d H:i:s' ); $wpdb->update( $this->table(), $data, [ 'id' => 1 ] ); }
    public function wrong_column() { global $wpdb; $wpdb->update( $this->table(), [ 'name' => 'a', 'updated_at' => '' ], [ 'id' => 1 ] ); }
    public function no_time() { global $wpdb; $wpdb->query( "UPDATE {$this->table()} SET title = 'a' WHERE id = 1" ); }
}
SOURCE );
$scanner = new Database_Write_Scanner( [ $sample ] );
$report  = database_write_columns_report( $scanner->tables(), $scanner->writes(), [], $foreign_table );
unlink( $sample );
if ( 3 !== $report['checked'] || 2 !== count( $report['problems'] ) || ! str_contains( $report['problems'][0], 'sample_rows.name' ) || ! str_contains( $report['problems'][1], 'sample_rows.updated_at' ) ) {
    fwrite( STDERR, "FAIL: the check did not find the two wrong writes of its sample:\n" . print_r( $report, true ) );
    exit( 1 );
}

$paths = [];
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
    if ( 'php' === $file->getExtension() && ! preg_match( '#/(?:vendor|node_modules|assets|tests)/#', substr( (string) $file, strlen( $plugin ) ) ) ) $paths[] = (string) $file;
}
sort( $paths );
$scanner = new Database_Write_Scanner( $paths );
$tables  = $scanner->tables();

// Two schemas build their statements from lists of columns, which are read from the classes.
$contacts = new ReflectionClass( 'IARF_Group_Contacts_Schema' );
$names    = $contacts->getConstant( 'TABLES' );
foreach ( $contacts->getMethod( 'definitions' )->invoke( null ) as $key => $definition ) $tables[ $names[ $key ] ] = $scanner->columns( $definition );
$translations = new ReflectionClass( 'IARF_Activity_Translation_Schema' );
$lists        = [ 'translations' => 'TRANSLATION_COLUMNS', 'runs' => 'RUN_COLUMNS', 'batches' => 'BATCH_COLUMNS', 'versions' => 'VERSION_COLUMNS', 'suggestions' => 'SUGGESTION_COLUMNS' ];
foreach ( IARF_Activity_Translation_Schema::tables( (object) [ 'prefix' => '' ] ) as $key => $table ) $tables[ $table ] = array_map( static fn( array $definition ): string => $definition[0], $translations->getConstant( $lists[ $key ] ) );

$report = database_write_columns_report( $tables, $scanner->writes(), $own_stamp, $foreign_table );
$counts = "{$report['checked']} writes to " . count( $tables ) . " tables checked, {$report['whole']} of them with every column; {$report['unread']} could not be read, {$report['foreign']} go to tables of WordPress, BuddyPress or the Library";
if ( $report['checked'] < EXPECTED_CHECKED_WRITES ) $report['problems'][] = 'only ' . $report['checked'] . ' writes could be checked, expected at least ' . EXPECTED_CHECKED_WRITES;
if ( [] !== $report['problems'] ) {
    foreach ( $report['problems'] as $problem ) fwrite( STDERR, 'FAIL: ' . str_replace( dirname( __DIR__ ) . '/', '', $problem ) . "\n" );
    fwrite( STDERR, $counts . ".\n" );
    exit( 1 );
}
echo "Database write columns test passed: {$counts}.\n";
