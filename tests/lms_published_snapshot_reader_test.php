<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

class Snapshot_Reader_Test_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $courses = [];
    public $revisions = [];
    public $prepare_calls = 0;
    public $get_var_calls = 0;
    public $get_results_calls = 0;
    public $writes = 0;
    public $prepared_calls = [];
    public $result_modes = [];

    public function prepare( $query, ...$arguments ) {
        ++$this->prepare_calls;
        if ( 1 === count( $arguments ) && is_array( $arguments[0] ) ) $arguments = $arguments[0];
        $source_query = $query;
        $argument_index = 0;
        $prepared_query = preg_replace_callback( '/%([id])/', function ( $match ) use ( &$arguments, &$argument_index ) {
            if ( ! array_key_exists( $argument_index, $arguments ) ) throw new RuntimeException( 'wpdb prepare received too few arguments.' );
            $value = $arguments[$argument_index++];
            if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            return (string) (int) $value;
        }, $query );
        if ( $argument_index !== count( $arguments ) ) throw new RuntimeException( 'wpdb prepare received an unexpected argument.' );
        $this->prepared_calls[] = [ 'source_query' => $source_query, 'arguments' => $arguments, 'query' => $prepared_query ];
        return $prepared_query;
    }

    public function get_var( $query ) {
        ++$this->get_var_calls;
        if ( false === strpos( $query, 'SELECT r.payload FROM' ) ) throw new RuntimeException( 'Unexpected scalar query shape.' );
        if ( ! preg_match( '/WHERE c\.id = (\d+)/', $query, $match ) ) throw new RuntimeException( 'Scalar query did not bind a course ID.' );
        $row = $this->visible_revision( (int) $match[1], false !== strpos( $query, "c.status = 'published'" ) );
        return $row['payload'] ?? null;
    }

    public function get_results( $query, $output = OBJECT ) {
        ++$this->get_results_calls;
        $this->result_modes[] = $output;
        if ( ! preg_match( '/IN \(([0-9,]+)\)/', $query, $match ) ) throw new RuntimeException( 'Bulk query did not contain numeric bound IDs.' );
        $rows = [];
        foreach ( explode( ',', $match[1] ) as $course_id ) {
            $row = $this->visible_revision( (int) $course_id, true );
            if ( null !== $row ) $rows[] = $row;
        }
        return $rows;
    }

    public function query( $query ) {
        ++$this->writes;
        return false;
    }

    public function insert( ...$arguments ) {
        ++$this->writes;
        return false;
    }

    public function update( ...$arguments ) {
        ++$this->writes;
        return false;
    }

    public function delete( ...$arguments ) {
        ++$this->writes;
        return false;
    }

    public function reset_read_counters() {
        $this->prepare_calls = 0;
        $this->get_var_calls = 0;
        $this->get_results_calls = 0;
        $this->prepared_calls = [];
        $this->result_modes = [];
    }

    private function visible_revision( $course_id, $require_active_course ) {
        $course = $this->courses[$course_id] ?? null;
        if ( ! $course ) return null;
        if ( $require_active_course && 'published' !== (string) ( $course['status'] ?? '' ) ) return null;
        $revision_id = (int) ( $course['published_revision_id'] ?? 0 );
        if ( $revision_id < 1 ) return null;
        $revision = $this->revisions[$revision_id] ?? null;
        if ( ! $revision || 'published' !== (string) ( $revision['revision_state'] ?? '' ) ) return null;
        return [ 'course_id' => (int) $course_id, 'payload' => $revision['payload'] ?? null ];
    }
}

function snapshot_reader_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Published snapshot reader test failed: {$message}\n" );
        exit( 1 );
    }
}

function snapshot_reader_seed( Snapshot_Reader_Test_Wpdb $wpdb, int $course_id, string $status, int $revision_id, string $revision_state, string $payload, string $checksum = '' ): void {
    $wpdb->courses[$course_id] = [ 'id' => $course_id, 'status' => $status, 'published_revision_id' => $revision_id ];
    if ( $revision_id > 0 ) {
        $wpdb->revisions[$revision_id] = [
            'id' => $revision_id,
            'revision_state' => $revision_state,
            'payload' => $payload,
            'checksum' => $checksum,
        ];
    }
}

$wpdb = new Snapshot_Reader_Test_Wpdb();
global $wpdb;

snapshot_reader_seed( $wpdb, 1, 'published', 101, 'published', '{"course_id":1,"generation":1}', 'deliberately-wrong-checksum' );
snapshot_reader_seed( $wpdb, 2, 'archived', 102, 'published', '{"course_id":2}' );
snapshot_reader_seed( $wpdb, 3, 'withdrawn', 103, 'published', '{"course_id":3}' );
snapshot_reader_seed( $wpdb, 4, 'draft', 104, 'published', '{"course_id":4}' );
snapshot_reader_seed( $wpdb, 5, 'published', 105, 'candidate', '{"course_id":5}' );
$wpdb->courses[6] = [ 'id' => 6, 'status' => 'published', 'published_revision_id' => 0 ];
$wpdb->courses[7] = [ 'id' => 7, 'status' => 'published', 'published_revision_id' => 107 ];
snapshot_reader_seed( $wpdb, 8, 'published', 108, 'published', '{"course_id":8}', 'mismatched-checksum' );
snapshot_reader_seed( $wpdb, 9, 'published', 109, 'published', '{malformed' );
snapshot_reader_seed( $wpdb, 10, 'published', 110, 'published', '42' );
snapshot_reader_seed( $wpdb, 11, 'published', 111, 'published', '0' );
snapshot_reader_seed( $wpdb, 12, 'published', 112, 'published', 'false' );
snapshot_reader_seed( $wpdb, 13, 'published', 113, 'published', '[]' );
snapshot_reader_seed( $wpdb, 14, 'published', 114, 'published', '{"course_id":14,"title":"Reader fixture"}' );

if ( ! function_exists( 'add_filter' ) ) { function add_filter( ...$arguments ) { return true; } }
if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( $hook, $value, ...$arguments ) { return $value; } }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/avatar-privacy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
$publication = new IARF_LMS_Publication_Service();

$wpdb->reset_read_counters();
snapshot_reader_assert( [ 'course_id' => 1, 'generation' => 1 ] === $publication->get_published_snapshot( 1 ), 'active published snapshot did not decode as an associative array' );
snapshot_reader_assert( 1 === $wpdb->get_var_calls && 0 === $wpdb->get_results_calls && 1 === $wpdb->prepare_calls, 'scalar facade did not use exactly one prepared scalar query' );
$scalar_query = $wpdb->prepared_calls[0]['query'];
snapshot_reader_assert( false !== strpos( $wpdb->prepared_calls[0]['source_query'], 'SELECT r.payload FROM' ), 'scalar facade changed the compatibility SELECT r.payload query shape' );
snapshot_reader_assert( false !== strpos( $scalar_query, "c.status = 'published'" ) && false !== strpos( $scalar_query, "r.revision_state = 'published'" ) && false !== strpos( $scalar_query, 'r.id = c.published_revision_id' ), 'active scalar query omitted a pointer or publication fence' );

foreach ( [ 2, 3, 4 ] as $course_id ) {
    snapshot_reader_assert( null === $publication->get_published_snapshot( $course_id ), "active read exposed non-active course {$course_id}" );
    snapshot_reader_assert( [ 'course_id' => $course_id ] === $publication->get_last_published_snapshot( $course_id ), "retained history read lost archived/withdrawn/draft course {$course_id}" );
}
snapshot_reader_assert( null === $publication->get_published_snapshot( 5 ), 'active read exposed an unpublished candidate revision' );
snapshot_reader_assert( null === $publication->get_published_snapshot( 6 ), 'active read accepted a missing published pointer' );
snapshot_reader_assert( null === $publication->get_published_snapshot( 7 ), 'active read accepted a missing revision row' );
snapshot_reader_assert( [ 'course_id' => 8 ] === $publication->get_published_snapshot( 8 ), 'legacy scalar reader unexpectedly rejected a checksum mismatch' );
snapshot_reader_assert( null === $publication->get_published_snapshot( 9 ), 'malformed JSON did not decode to null' );
snapshot_reader_assert( null === $publication->get_published_snapshot( 10 ), 'scalar JSON unexpectedly decoded as a snapshot array' );
snapshot_reader_assert( null === $publication->get_published_snapshot( 11 ), 'falsey JSON payload did not preserve the legacy null result' );
snapshot_reader_assert( null === $publication->get_published_snapshot( 12 ), 'boolean JSON unexpectedly decoded as a snapshot array' );
snapshot_reader_assert( [] === $publication->get_published_snapshot( 13 ), 'valid empty JSON array was not preserved' );
snapshot_reader_assert( [ 'course_id' => 14, 'title' => 'Reader fixture' ] === $publication->get_published_snapshot( 14 ), 'JSON object did not decode associatively' );
snapshot_reader_assert( null === $publication->get_published_snapshot( 999 ), 'missing course did not return null' );

$wpdb->reset_read_counters();
snapshot_reader_assert( [] === $publication->get_published_snapshots( [] ), 'empty bulk request did not return an empty map' );
snapshot_reader_assert( 0 === $wpdb->prepare_calls && 0 === $wpdb->get_var_calls && 0 === $wpdb->get_results_calls, 'empty bulk request issued a database query' );

$wpdb->reset_read_counters();
snapshot_reader_assert( [] === $publication->get_published_snapshots( [ 0, -8, 'invalid' ] ), 'invalid-only bulk IDs were converted into visible positive IDs' );
snapshot_reader_assert( 0 === $wpdb->prepare_calls && 0 === $wpdb->get_results_calls, 'invalid-only bulk input issued SQL' );

$wpdb->reset_read_counters();
$injection_like_id = "abc'); DROP TABLE wp_iarf_lms_courses; --";
$bulk = $publication->get_published_snapshots( array_merge( range( 1, 14 ), [ 3, 3, 0, -3, $injection_like_id ] ) );
snapshot_reader_assert( range( 1, 14 ) === array_keys( $bulk ), 'bulk result map did not preserve unique positive integer IDs' );
foreach ( [ 2, 3, 4, 5, 6, 7 ] as $course_id ) snapshot_reader_assert( null === $bulk[$course_id], "bulk result did not retain a null entry for unavailable course {$course_id}" );
snapshot_reader_assert( [ 'course_id' => 8 ] === $bulk[8], 'bulk read unexpectedly rejected a checksum mismatch' );
snapshot_reader_assert( null === $bulk[9] && null === $bulk[10] && null === $bulk[11] && null === $bulk[12], 'bulk decoder did not map malformed/falsey/scalar JSON to null' );
snapshot_reader_assert( [] === $bulk[13] && [ 'course_id' => 14, 'title' => 'Reader fixture' ] === $bulk[14], 'bulk decoder changed valid empty arrays or objects' );
snapshot_reader_assert( 1 === $wpdb->prepare_calls && 0 === $wpdb->get_var_calls && 1 === $wpdb->get_results_calls, 'bulk request did not use exactly one prepared result query' );
snapshot_reader_assert( [ ARRAY_A ] === $wpdb->result_modes, 'bulk query did not request ARRAY_A rows' );
$bulk_prepare = $wpdb->prepared_calls[0];
snapshot_reader_assert( array_merge( [ 'wp_iarf_lms_courses', 'wp_iarf_lms_course_revisions' ], range( 1, 14 ) ) === $bulk_prepare['arguments'], 'bulk query did not bind table identifiers and normalized unique IDs as parameters' );
snapshot_reader_assert( false !== strpos( $bulk_prepare['source_query'], 'FROM %i c INNER JOIN %i r' ) && false !== strpos( $bulk_prepare['source_query'], "AND c.status = 'published' AND r.revision_state = 'published'" ), 'bulk query source omitted safe table placeholders or publication fences' );
snapshot_reader_assert( false !== strpos( $bulk_prepare['query'], 'FROM `wp_iarf_lms_courses` c INNER JOIN `wp_iarf_lms_course_revisions` r' ) && false !== strpos( $bulk_prepare['query'], 'c.id IN (1,2,3,4,5,6,7,8,9,10,11,12,13,14)' ), 'bulk query did not prepare numeric IDs and quoted table names' );
snapshot_reader_assert( false === strpos( $bulk_prepare['query'], $injection_like_id ) && false === strpos( $bulk_prepare['source_query'], $injection_like_id ), 'injection-like input appeared in SQL text' );
snapshot_reader_assert( false === strpos( $bulk_prepare['query'], '-3' ) && false === strpos( $bulk_prepare['query'], 'IN (0' ), 'zero or negative bulk IDs were included in SQL' );
snapshot_reader_assert( false !== strpos( $bulk_prepare['source_query'], 'r.id = c.published_revision_id' ), 'bulk read lost its published revision pointer join' );
$missing_map = $publication->get_published_snapshots( [ 999 ] );
snapshot_reader_assert( array_key_exists( 999, $missing_map ) && null === $missing_map[999], 'missing positive course ID was not retained as a null map entry' );

for ( $course_id = 200; $course_id < 250; ++$course_id ) {
    $revision_id = 1200 + $course_id;
    snapshot_reader_seed( $wpdb, $course_id, 'published', $revision_id, 'published', json_encode( [ 'course_id' => $course_id ] ) );
}
foreach ( [ [ 200, 10 ], [ 210, 25 ], [ 200, 50 ] ] as [ $first_id, $size ] ) {
    $wpdb->reset_read_counters();
    $ids = range( $first_id, $first_id + $size - 1 );
    $batch = $publication->get_published_snapshots( $ids );
    snapshot_reader_assert( $size === count( $batch ), "bulk size {$size} did not return all requested map entries" );
    foreach ( $ids as $id ) snapshot_reader_assert( [ 'course_id' => $id ] === $batch[$id], 'bulk response lost a requested snapshot payload' );
    snapshot_reader_assert( 1 === $wpdb->prepare_calls && 1 === $wpdb->get_results_calls && 0 === $wpdb->get_var_calls, "bulk size {$size} did not stay at one database query" );
}

$wpdb->last_error = 'preserve this prior database error';
snapshot_reader_assert( [ 'course_id' => 1, 'generation' => 1 ] === $publication->get_published_snapshot( 1 ), 'first freshness read was incorrect' );
$wpdb->courses[1]['published_revision_id'] = 115;
$wpdb->courses[1]['status'] = 'archived';
$wpdb->revisions[115] = [ 'id' => 115, 'revision_state' => 'published', 'payload' => '{"course_id":1,"generation":2}', 'checksum' => 'unused' ];
snapshot_reader_assert( [ 'course_id' => 1, 'generation' => 2 ] === $publication->get_last_published_snapshot( 1 ), 'fresh retained-history read did not observe pointer and payload changes' );
snapshot_reader_assert( null === $publication->get_published_snapshot( 1 ), 'fresh active read did not observe the course status change' );
$wpdb->courses[1]['status'] = 'published';
$wpdb->revisions[115]['revision_state'] = 'candidate';
snapshot_reader_assert( null === $publication->get_published_snapshot( 1 ), 'fresh active read did not observe revision-state change' );
$wpdb->revisions[115]['revision_state'] = 'published';
$photo_at = static fn( string $address ): string => (string) json_encode( [ 'course_id' => 1, 'contributors' => [ [ 'name' => 'Ada', 'photo_url' => $address ] ] ] );
$wpdb->revisions[115]['payload'] = $photo_at( '//www.gravatar.com/avatar/0123456789abcdef0123456789abcdef?s=96' );
snapshot_reader_assert( '' === $publication->get_published_snapshot( 1 )['contributors'][0]['photo_url'], 'a published course handed on a Gravatar address stored with it' );
$wpdb->revisions[115]['payload'] = $photo_at( 'https://example.test/ada.jpg' );
snapshot_reader_assert( 'https://example.test/ada.jpg' === $publication->get_published_snapshot( 1 )['contributors'][0]['photo_url'], 'a published course lost an uploaded photo' );
$wpdb->revisions[115]['payload'] = '{"course_id":1,"generation":3}';
snapshot_reader_assert( [ 'course_id' => 1, 'generation' => 3 ] === $publication->get_published_snapshot( 1 ), 'fresh scalar read did not observe current payload after state change' );
snapshot_reader_assert( [ 1 => [ 'course_id' => 1, 'generation' => 3 ] ] === $publication->get_published_snapshots( [ 1 ] ), 'fresh bulk read reused a prior pointer or payload' );
snapshot_reader_assert( 'preserve this prior database error' === $wpdb->last_error, 'snapshot reader cleared the existing database error' );
snapshot_reader_assert( 0 === $wpdb->writes, 'snapshot reader performed a database write' );

echo "Published snapshot reader test passed.\n";
