<?php
/**
 * Deleting a course takes its Pandrator bindings with it, in the same transaction.
 *
 * The deletion service is loaded without its require of the real lifecycle
 * transaction, as the structure deletion test does. The database stand-in
 * applies the deletes, so the rows that remain can be checked.
 */
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code = '', $message = '', $data = [] ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function do_action( ...$args ) { $GLOBALS['pd_actions'][] = $args[0]; }

function pd_assert( bool $condition, string $message ): void {
	if ( ! $condition ) { fwrite( STDERR, "LMS course Pandrator deletion test failed: {$message}\n" ); exit( 1 ); }
}

class IARF_LMS_Course_Lifecycle_Transaction {
	public static $log = [];
	public function __construct( $database ) {}
	public function start( $operation ) { self::$log[] = 'start:' . $operation; return true; }
	public function commit() { self::$log[] = 'commit'; return true; }
	public function rollback() { self::$log[] = 'rollback'; return true; }
	public function learning_schema_ready() { return false; }
	public function structure_schema_ready() { return false; }
	public function sections_schema_ready() { return false; }
}

/** An in-memory stand-in for the parts of $wpdb that the deletion and the import claim use. */
final class PD_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $tables = [];
	public $queries = [];
	public $deletes = [];

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$i = 0;
		return preg_replace_callback( '/%[dsi]/', static function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			if ( '%d' === $m[0] ) return (string) (int) $v;
			if ( '%i' === $m[0] ) return '`' . $v . '`';
			return "'" . addslashes( (string) $v ) . "'";
		}, $query );
	}

	/** The rows a read names: "FROM table WHERE column = n" or "WHERE column IN (n,m)". */
	private function matching( string $sql ): array {
		if ( ! preg_match( '/FROM (\S+) WHERE (\w+) (?:= (\d+)|IN \(([\d,]+)\))/', $sql, $m ) ) {
			throw new RuntimeException( 'Unexpected read: ' . $sql );
		}
		$values = isset( $m[4] ) && '' !== $m[4] ? array_map( 'intval', explode( ',', $m[4] ) ) : [ (int) $m[3] ];
		$rows = [];
		foreach ( $this->tables[ trim( $m[1], '`' ) ] ?? [] as $row ) {
			if ( in_array( (int) ( $row[ $m[2] ] ?? -1 ), $values, true ) ) $rows[] = $row;
		}
		return $rows;
	}

	public function get_row( $sql, $output = null ) {
		$this->last_error = '';
		$rows = $this->matching( $sql );
		if ( ! $rows ) return null;
		return ARRAY_A === $output ? $rows[0] : (object) $rows[0];
	}

	public function get_results( $sql, $output = null ) {
		$this->last_error = '';
		return array_map( static fn( $row ) => (object) $row, $this->matching( $sql ) );
	}

	public function get_col( $sql ) {
		$this->last_error = '';
		return array_map( static fn( $row ) => (int) $row['id'], $this->matching( $sql ) );
	}

	public function get_var( $sql ) {
		$this->last_error = '';
		if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $sql, $m ) ) return isset( $this->tables[ $m[1] ] ) ? $m[1] : null;
		return '0';
	}

	/** Remove the rows of one table that the test predicate matches; returns how many. */
	private function remove( string $table, callable $matches ): int {
		if ( ! isset( $this->tables[ $table ] ) ) return 0;
		$removed = 0;
		$kept = [];
		foreach ( $this->tables[ $table ] as $row ) {
			if ( $matches( $row ) ) ++$removed; else $kept[] = $row;
		}
		$this->tables[ $table ] = $kept;
		return $removed;
	}

	public function delete( $table, $where ) {
		$this->last_error = '';
		$this->deletes[] = [ $table, $where ];
		return $this->remove( $table, static function ( $row ) use ( $where ) {
			foreach ( $where as $column => $value ) {
				if ( (string) ( $row[ $column ] ?? '' ) !== (string) $value ) return false;
			}
			return true;
		} );
	}

	public function query( $sql ) {
		$this->last_error = '';
		$this->queries[] = $sql;
		if ( ! preg_match( '/^DELETE FROM (\S+) WHERE (\w+) IN \(([\d,]+)\)$/', trim( $sql ), $m ) ) {
			throw new RuntimeException( 'Unexpected query: ' . $sql );
		}
		$values = array_map( 'intval', explode( ',', $m[3] ) );
		return $this->remove( trim( $m[1], '`' ), static fn( $row ) => in_array( (int) ( $row[ $m[2] ] ?? -1 ), $values, true ) );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-pandrator-subtitle-store.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-pandrator-subtitle-import-service.php';
$source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-deletion-service.php' );
$source = preg_replace( '/^<\?php\s*/', '', $source );
$source = str_replace( "require_once __DIR__ . '/class-course-lifecycle-transaction.php';", '', $source, $replaced );
pd_assert( 1 === $replaced, 'service no longer requires the lifecycle transaction in the expected form' );
eval( $source );

/** Course 5 owns binding 31 (with item 1, import 7 and an outbox entry); course 6 keeps its own, as binding 32. */
function pd_seed( bool $import_running = false, bool $pandrator = true ): PD_DB {
	$db = new PD_DB();
	$db->tables['wp_iarf_lms_courses'] = [
		[ 'id' => 5, 'published_revision_id' => 0, 'status' => 'draft', 'publication_state' => 'working' ],
		[ 'id' => 6, 'published_revision_id' => 0, 'status' => 'draft', 'publication_state' => 'working' ],
	];
	if ( ! $pandrator ) return $db;
	$db->tables['wp_iarf_lms_pandrator_bindings']          = [ [ 'id' => 31, 'course_id' => 5 ], [ 'id' => 32, 'course_id' => 6 ] ];
	$db->tables['wp_iarf_lms_pandrator_binding_languages'] = [ [ 'id' => 1, 'binding_id' => 31, 'language_code' => 'pl' ], [ 'id' => 2, 'binding_id' => 32, 'language_code' => 'pl' ] ];
	$db->tables['wp_iarf_lms_pandrator_items']             = [ [ 'id' => 1, 'binding_id' => 31, 'course_id' => 5 ], [ 'id' => 2, 'binding_id' => 32, 'course_id' => 6 ] ];
	$db->tables['wp_iarf_lms_pandrator_passage_cache']     = [ [ 'id' => 1, 'item_id' => 1 ], [ 'id' => 2, 'item_id' => 2 ] ];
	$db->tables['wp_iarf_lms_pandrator_versions']          = [ [ 'id' => 1, 'item_id' => 1, 'binding_id' => 31 ], [ 'id' => 2, 'item_id' => 2, 'binding_id' => 32 ] ];
	$db->tables['wp_iarf_lms_pandrator_outbox']            = [ [ 'id' => 1, 'item_id' => 1, 'binding_id' => 31, 'state' => 'waiting' ], [ 'id' => 2, 'item_id' => 2, 'binding_id' => 32, 'state' => 'waiting' ] ];
	$db->tables['wp_iarf_lms_pandrator_imports']           = [
		[ 'id' => 7, 'binding_id' => 31, 'item_id' => 1, 'language_code' => 'pl', 'branch_id' => 'branch-31', 'state' => $import_running ? 'running' : 'waiting', 'attempts' => 0 ],
		[ 'id' => 8, 'binding_id' => 32, 'item_id' => 2, 'language_code' => 'pl', 'branch_id' => 'branch-32', 'state' => 'waiting', 'attempts' => 0 ],
	];
	return $db;
}

function pd_ids( PD_DB $db, string $table ): array {
	return array_map( static fn( $row ) => (int) $row['id'], $db->tables[ $table ] ?? [] );
}

IARF_Pandrator_Subtitle_Store::reset_cache();

/* Deleting the course removes its bindings, languages, queue, passage and import rows in one transaction. */
$db = pd_seed();
$GLOBALS['wpdb'] = $db;
IARF_LMS_Course_Lifecycle_Transaction::$log = [];
$import_before = IARF_Pandrator_Subtitle_Store::import_entry( 7 );
pd_assert( is_array( $import_before ), 'the waiting import is there before the deletion' );
$result = ( new IARF_LMS_Course_Deletion_Service() )->delete( 5 );
pd_assert( true === $result, 'deleting the course succeeds: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
pd_assert( [ 32 ] === pd_ids( $db, 'wp_iarf_lms_pandrator_bindings' ), 'the course\'s binding is deleted and the other course\'s kept: ' . json_encode( pd_ids( $db, 'wp_iarf_lms_pandrator_bindings' ) ) );
pd_assert( [ 2 ] === pd_ids( $db, 'wp_iarf_lms_pandrator_binding_languages' ), 'the binding\'s languages are deleted' );
pd_assert( [ 2 ] === pd_ids( $db, 'wp_iarf_lms_pandrator_items' ), 'the course\'s subtitle items are deleted' );
pd_assert( [ 2 ] === pd_ids( $db, 'wp_iarf_lms_pandrator_passage_cache' ), 'the passage cache of the course\'s items is deleted' );
pd_assert( [ 2 ] === pd_ids( $db, 'wp_iarf_lms_pandrator_versions' ), 'the versions of the course\'s items are deleted' );
pd_assert( [ 2 ] === pd_ids( $db, 'wp_iarf_lms_pandrator_outbox' ), 'the queued entries of the course are deleted' );
pd_assert( [ 8 ] === pd_ids( $db, 'wp_iarf_lms_pandrator_imports' ), 'the course\'s imports are deleted' );
pd_assert( [ 6 ] === pd_ids( $db, 'wp_iarf_lms_courses' ), 'the course row is deleted' );
pd_assert( [ 'start:delete', 'commit' ] === IARF_LMS_Course_Lifecycle_Transaction::$log, 'the Pandrator rows go inside the one transaction' );

/* An import that was waiting cannot claim or write once the course is gone. */
$writes = [];
$track_writer = static function ( $course_id, $params ) use ( &$writes ) { $writes[] = [ $course_id, $params ]; return true; };
$after = ( new IARF_Pandrator_Subtitle_Import_Service( null, null, $track_writer ) )->attempt_import( $import_before );
pd_assert( 'waiting' === ( $after['status'] ?? '' ) && 0 === (int) ( $after['calls'] ?? -1 ) && [] === $writes, 'an import that was waiting cannot write after the course is deleted: ' . json_encode( $after ) );
pd_assert( null === IARF_Pandrator_Subtitle_Store::import_entry( 7 ), 'the import row is gone' );

/* A running import writes into the course, so the deletion is refused and rolled back. */
$db = pd_seed( true );
$GLOBALS['wpdb'] = $db;
IARF_LMS_Course_Lifecycle_Transaction::$log = [];
$blocked = ( new IARF_LMS_Course_Deletion_Service() )->delete( 5 );
pd_assert( is_wp_error( $blocked ) && 'course_import_active' === $blocked->get_error_code() && 409 === (int) ( $blocked->get_error_data()['status'] ?? 0 ), 'a running import blocks the deletion: ' . ( is_wp_error( $blocked ) ? $blocked->get_error_code() : 'no error' ) );
pd_assert( [ 'start:delete', 'rollback' ] === IARF_LMS_Course_Lifecycle_Transaction::$log, 'the blocked deletion is rolled back' );
pd_assert( [ 31, 32 ] === pd_ids( $db, 'wp_iarf_lms_pandrator_bindings' ) && [ 7, 8 ] === pd_ids( $db, 'wp_iarf_lms_pandrator_imports' ), 'a blocked deletion leaves the Pandrator rows in place' );

/* A site without the Pandrator schema deletes the course as before and touches no Pandrator table. */
$db = pd_seed( false, false );
$GLOBALS['wpdb'] = $db;
IARF_LMS_Course_Lifecycle_Transaction::$log = [];
$plain = ( new IARF_LMS_Course_Deletion_Service() )->delete( 5 );
pd_assert( true === $plain, 'a site without the Pandrator tables still deletes the course' );
$pandrator_touches = array_filter( array_merge( array_column( $db->deletes, 0 ), $db->queries ), static fn( $statement ) => str_contains( (string) $statement, 'pandrator' ) );
pd_assert( [] === $pandrator_touches, 'no Pandrator table is touched without its schema' );

echo "LMS course Pandrator deletion test passed.\n";
