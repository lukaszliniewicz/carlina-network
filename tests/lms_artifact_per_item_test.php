<?php
/**
 * The same file may be attached to two questions of one attempt.
 *
 * A duplicate used to be looked up across the whole attempt, so a file already
 * attached to the first question was reported as a success and nothing was
 * stored for the second question, which then could not be submitted. The
 * duplicate check now asks about the question the file is being attached to.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';

if ( ! defined( 'MB_IN_BYTES' ) ) {
	define( 'MB_IN_BYTES', 1048576 );
}
if ( ! defined( 'WP_CLI' ) ) {
	// The temporary file is written by this test, so the upload-origin check does not apply.
	define( 'WP_CLI', true );
}

function sanitize_file_name( $name ) {
	return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( (string) $name ) );
}
function sanitize_key( $key ) {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}
function sanitize_mime_type( $mime ) {
	return strtolower( trim( (string) $mime ) );
}
function has_filter( $hook ) {
	return 'iarf_lms_assessment_artifact_scan' === $hook;
}
function apply_filters( $hook, $value, ...$args ) {
	unset( $args );
	return 'iarf_lms_assessment_artifact_scan' === $hook ? [ 'status' => 'clean' ] : $value;
}

/** Records what the media store was asked to keep. */
final class IARF_Protected_Media_Ingest_Service {
	public static array $calls = [];
	public static function ingest_file( $path, array $args ) {
		unset( $path );
		self::$calls[] = $args;
		return [ 'object' => [ 'id' => 700 + count( self::$calls ) ], 'reference_id' => count( self::$calls ) ];
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-artifact-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-artifact-service.php';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

$wpdb             = new Quiz_Fake_Wpdb();
$wpdb->course_row = [ 'id' => 74, 'status' => 'published', 'published_revision_id' => 12, 'slug' => 'course', 'title' => 'Course' ];
$GLOBALS['wpdb']  = $wpdb;
$attempts         = new Quiz_Fake_Attempts();
$assessments      = new Quiz_Fake_Assessments();
$learning         = new Quiz_Fake_Learning();
$artifacts        = new Quiz_Fake_Artifacts();
$service          = new IARF_LMS_Assessment_Attempt_Service( $attempts, $assessments, $learning, $artifacts );
$uploads          = new IARF_LMS_Assessment_Artifact_Service( $attempts, $artifacts );

$first_question  = quiz_fake_item( 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'file_submission', 5 );
$second_question = quiz_fake_item( 'cccccccc-cccc-cccc-cccc-cccccccccccc', 'file_submission', 5 );
$published       = quiz_fake_publish( [ 'attempt_policy' => [ 'max_attempts' => 1, 'time_limit_minutes' => 0 ], 'evaluation_mode' => 'graded' ], [ $first_question, $second_question ] );
$assessments->revisions[9] = $published['revision'];

$started    = $service->start( 74, 3, [ 'idempotency_key' => 'artifact-start-0001' ], 8 );
$attempt_id = (int) $started['id'];

$tmp = tempnam( sys_get_temp_dir(), 'quiz-artifact' );
file_put_contents( $tmp, "The same notes, attached twice.\n" );
$file = [ 'name' => 'notes.txt', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize( $tmp ), 'type' => 'text/plain' ];

$uploads->upload( 74, $attempt_id, $first_question['item_uuid'], 1, $file, 8 );
$assert( 1 === count( IARF_Protected_Media_Ingest_Service::$calls ), 'The file is stored for the first question.' );

$uploads->upload( 74, $attempt_id, $second_question['item_uuid'], 2, $file, 8 );
$assert( 2 === count( IARF_Protected_Media_Ingest_Service::$calls ), 'The same file is stored again for the second question.' );
$held_by_second = array_filter( $artifacts->rows, static fn( $row ) => $row['item_uuid'] === $second_question['item_uuid'] );
$assert( 1 === count( $held_by_second ), 'The second question holds its own copy.' );

$uploads->upload( 74, $attempt_id, $first_question['item_uuid'], 3, $file, 8 );
$assert( 2 === count( IARF_Protected_Media_Ingest_Service::$calls ), 'A file already on the same question is not stored twice.' );

@unlink( $tmp );
fwrite( STDOUT, "lms_artifact_per_item_test: {$assertion_count} assertions passed\n" );
