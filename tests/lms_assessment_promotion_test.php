<?php
declare(strict_types=1);

// A published course promotes the quizzes it names. The writes run in one transaction and a failure
// is only logged, so the stand-in keeps real tables: a write that names a column the table does not
// have fails here as it does in MySQL.
date_default_timezone_set( 'Europe/Warsaw' );

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';

function absint( mixed $value ): int { return abs( (int) $value ); }
function add_action( mixed ...$arguments ): void {}
function add_filter( mixed ...$arguments ): void {}
function current_time( string $type, bool $gmt = false ): string { return gmdate( 'Y-m-d H:i:s', time() + ( $gmt ? 0 : 3600 ) ); }

/** Stands in for wpdb over SQLite, with the tables as the installer defines them. */
final class Assessment_Promotion_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    private PDO $connection;

    public function __construct( string $installer ) {
        $this->connection = new PDO( 'sqlite::memory:' );
        $source = (string) file_get_contents( $installer );
        foreach ( [ 'revisions' => 'iarf_lms_course_revisions', 'assessments' => 'iarf_lms_assessments', 'assessment_revisions' => 'iarf_lms_assessment_revisions', 'placements' => 'iarf_lms_assessment_placements' ] as $variable => $table ) {
            if ( ! preg_match( '/CREATE TABLE \$table_' . $variable . ' \((.*?)\n\s*\) \$charset_collate/s', $source, $match ) ) throw new RuntimeException( "The installer does not define {$table}." );
            preg_match_all( '/^\s*(\w+) (?:bigint|int|tinyint|varchar|char|text|longtext|datetime|decimal)/m', $match[1], $columns );
            $this->connection->exec( "CREATE TABLE wp_{$table} (" . implode( ',', $columns[1] ) . ')' );
        }
    }

    public function prepare( string $sql, mixed ...$values ): string {
        return vsprintf( str_replace( '%s', "'%s'", $sql ), $values );
    }

    public function query( string $sql ): int|bool {
        try {
            return (int) $this->connection->exec( 'START TRANSACTION' === $sql ? 'BEGIN' : $sql );
        } catch ( PDOException $error ) {
            $this->last_error = $error->getMessage();
            return false;
        }
    }

    public function insert( string $table, array $data ): int|bool {
        return $this->query( "INSERT INTO {$table} (" . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( $this->quote( ... ), $data ) ) . ')' );
    }

    public function update( string $table, array $data, array $where ): int|bool {
        $pairs = fn( array $values ): array => array_map( fn( $column, $value ) => $column . '=' . $this->quote( $value ), array_keys( $values ), $values );
        return $this->query( "UPDATE {$table} SET " . implode( ',', $pairs( $data ) ) . ' WHERE ' . implode( ' AND ', $pairs( $where ) ) );
    }

    public function get_var( string $sql ): mixed {
        $value = $this->connection->query( $sql )->fetchColumn();
        return false === $value ? null : $value;
    }

    private function quote( mixed $value ): string { return is_int( $value ) ? (string) $value : $this->connection->quote( (string) $value ); }
}

require_once $plugin . '/assessments/class-assessment-service.php';

$failures = [];
function promotion_check( bool $passed, string $message ): void { if ( ! $passed ) $GLOBALS['failures'][] = $message; }

$wpdb = new Assessment_Promotion_Wpdb( $plugin . '/helpers/lms-db-installer.php' );
$wpdb->insert( 'wp_iarf_lms_assessments', [ 'id' => 3, 'course_id' => 7, 'status' => 'draft', 'published_revision_id' => 10 ] );
$wpdb->insert( 'wp_iarf_lms_assessment_revisions', [ 'id' => 10, 'assessment_id' => 3, 'revision_state' => 'published' ] );
$wpdb->insert( 'wp_iarf_lms_assessment_revisions', [ 'id' => 11, 'assessment_id' => 3, 'revision_state' => 'candidate' ] );
$wpdb->insert( 'wp_iarf_lms_assessment_placements', [ 'id' => 5, 'course_id' => 7, 'assessment_id' => 3, 'status' => 'draft' ] );
$wpdb->insert( 'wp_iarf_lms_course_revisions', [ 'id' => 21, 'course_id' => 7, 'revision_state' => 'published', 'payload' => json_encode( [ 'learning_operations' => [
    'assessments' => [ [ 'assessment_id' => 3, 'assessment_revision_id' => 11 ] ],
    'placements'  => [ [ 'id' => 5 ] ],
] ] ) ] );
promotion_check( '' === $wpdb->last_error, 'the fixture could not be written: ' . $wpdb->last_error );

ini_set( 'error_log', '/dev/null' );
IARF_LMS_Assessment_Service::promote_published_assessments( 7, 21 );

$is_utc_now = static fn( mixed $stamp ): bool => is_string( $stamp ) && abs( (int) strtotime( $stamp . ' UTC' ) - time() ) <= 120;
promotion_check( '' === $wpdb->last_error, 'the promotion names something the tables do not have: ' . $wpdb->last_error );
promotion_check( 'published' === $wpdb->get_var( 'SELECT revision_state FROM wp_iarf_lms_assessment_revisions WHERE id=11' ), 'the quiz revision of the published course was not promoted' );
promotion_check( 'retired' === $wpdb->get_var( 'SELECT revision_state FROM wp_iarf_lms_assessment_revisions WHERE id=10' ), 'the earlier quiz revision was not retired' );
promotion_check( 'published' === $wpdb->get_var( 'SELECT status FROM wp_iarf_lms_assessments WHERE id=3' ) && 11 === (int) $wpdb->get_var( 'SELECT published_revision_id FROM wp_iarf_lms_assessments WHERE id=3' ), 'the quiz does not point at its new revision' );
promotion_check( 'active' === $wpdb->get_var( 'SELECT status FROM wp_iarf_lms_assessment_placements WHERE id=5' ), 'the quiz was not placed in the course' );
foreach ( [ 'published_at of the revision' => 'SELECT published_at FROM wp_iarf_lms_assessment_revisions WHERE id=11', 'updated_at of the quiz' => 'SELECT updated_at FROM wp_iarf_lms_assessments WHERE id=3', 'updated_at of the placement' => 'SELECT updated_at FROM wp_iarf_lms_assessment_placements WHERE id=5' ] as $name => $sql ) {
    promotion_check( $is_utc_now( $wpdb->get_var( $sql ) ), "{$name} is not the UTC time" );
}

if ( $failures ) {
    fwrite( STDERR, 'FAIL: ' . implode( PHP_EOL . 'FAIL: ', $failures ) . PHP_EOL );
    exit( 1 );
}
echo "Assessment promotion passed.\n";
