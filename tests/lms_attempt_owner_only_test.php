<?php
/**
 * The learner attempt route serves only the learner's own attempt.
 *
 * From Network 1.1.847 course staff pass the gateway on course reads, and the
 * attempt service handed a grader another learner's attempt through
 * GET /iarf-lms/v1/courses/{id}/attempts/{attempt}, past the participant
 * identity block of /management/grading/attempts/{id}. Staff grade through the
 * management route; here another person's attempt is not found, for a grader
 * as for anyone else, and the access policy is not asked who may grade.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test doubles live beside the test.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

/** Minimal WordPress error double. */
final class WP_Error {
	/**
	 * @param string $code Code.
	 * @param string $message Message.
	 * @param mixed  $data Data.
	 */
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	/** @return string */
	public function get_error_code(): string {
		return $this->code;
	}
	/** @return mixed */
	public function get_error_data(): mixed {
		return $this->data;
	}
}

/**
 * @param mixed $thing Value.
 * @return bool
 */
function is_wp_error( mixed $thing ): bool {
	return $thing instanceof WP_Error;
}

/** Would let user 9 grade course 74, if anything still asked. */
final class IARF_LMS_Access_Policy {
	/** @var int */
	public static int $asked = 0;
	/**
	 * @param int $course_id Course.
	 * @return array<string,int>
	 */
	public static function course( int $course_id ): array {
		++self::$asked;
		return array( 'id' => $course_id );
	}
	/**
	 * @param array<string,int> $course Course.
	 * @param int               $user_id User.
	 * @return bool
	 */
	public static function can_grade_assessments( array $course, int $user_id ): bool {
		++self::$asked;
		return 9 === $user_id;
	}
	/**
	 * No site filter is registered here, so nobody is refused.
	 *
	 * @param int $course_id Course.
	 * @param int $user_id   User.
	 * @return WP_Error|null
	 */
	public static function learner_view_refusal( int $course_id, int $user_id ): ?WP_Error {
		unset( $course_id, $user_id );
		return null;
	}
}

/** Attempt repository double holding one attempt of user 8 on course 74. */
final class Attempt_Owner_Only_Attempts {
	/**
	 * @param array<string,mixed> $attempt Attempt.
	 */
	public function __construct( private array $attempt ) {}
	/**
	 * @param int $course_id Course.
	 * @param int $attempt_id Attempt.
	 * @return array<string,mixed>|null
	 */
	public function get( int $course_id, int $attempt_id ): ?array {
		return 74 === $course_id && 5 === $attempt_id ? $this->attempt : null;
	}
	/**
	 * @param int $attempt_id Attempt.
	 * @return array<int,array<string,mixed>>
	 */
	public function responses( int $attempt_id ): array {
		return 5 === $attempt_id ? array(
			array(
				'item_uuid' => '11111111-1111-1111-1111-111111111111',
				'response' => array( 'selected_option_uuid' => 'option-1' ),
				'last_saved_at' => '2026-12-09 10:04:00',
				'grader_feedback' => '',
				'auto_points' => 10.0,
				'manual_points' => 0.0,
			),
		) : array();
	}
	/**
	 * @param int $attempt_id Attempt.
	 * @return array<int,mixed>
	 */
	public function rubric_scores( int $attempt_id ): array {
		unset( $attempt_id );
		return array();
	}
}

/** Artifact repository double: no files. */
final class Attempt_Owner_Only_Artifacts {
	/**
	 * @param int $attempt_id Attempt.
	 * @return array<int,mixed>
	 */
	public function list_for_attempt( int $attempt_id ): array {
		unset( $attempt_id );
		return array();
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

$attempt = array(
	'id' => 5,
	'course_id' => 74,
	'assessment_placement_id' => 3,
	'user_id' => 8,
	'attempt_number' => 1,
	'attempt_revision' => 4,
	'status' => 'auto_graded',
	'started_at' => '2026-12-09 10:00:00',
	'submitted_at' => '2026-12-09 10:05:00',
	'graded_at' => '2026-12-09 10:05:00',
	'returned_at' => null,
	'server_deadline_at' => null,
	'points_earned' => 10.0,
	'points_possible' => 10.0,
	'passed' => true,
	'attempt_snapshot' => array(
		'assessment' => array(
			'id' => 20,
			'assessment_type' => 'quiz',
			'evaluation_mode' => 'graded',
			'title' => 'Quiz',
			'instructions' => '',
			'items' => array(
				array(
					'item_uuid' => '11111111-1111-1111-1111-111111111111',
					'item_type' => 'single_choice',
					'prompt' => 'Choose one.',
					'points' => 10,
					'options' => array(
						array(
							'option_uuid' => 'option-1',
							'option_text' => 'The first',
						),
					),
					'settings' => array( 'required' => true ),
				),
			),
		),
		'policy' => array( 'feedback_mode' => 'after_grading' ),
		'rubric' => array(),
	),
);

$service = new IARF_LMS_Assessment_Attempt_Service(
	new Attempt_Owner_Only_Attempts( $attempt ),
	new stdClass(),
	new stdClass(),
	new Attempt_Owner_Only_Artifacts()
);

$not_found = static function ( mixed $result ): bool {
	return $result instanceof WP_Error
		&& 'assessment_attempt_not_found' === $result->get_error_code()
		&& array( 'status' => 404 ) === $result->get_error_data();
};

$failure = null;
try {
	$own = $service->get( 74, 5, 8 );
	$assert( is_array( $own ), 'The learner must read their own attempt.' );
	$assert( 5 === ( $own['id'] ?? null ), 'The learner reads the attempt they asked for.' );
	$assert( ! array_key_exists( 'idempotency_key', $own ), 'The learner projection carries no write key.' );

	$assert( $not_found( $service->get( 74, 5, 9 ) ), 'A grader must not read another learner\'s attempt through the learner route.' );
	$assert( $not_found( $service->get( 74, 5, 10 ) ), 'Another member must not read the attempt either.' );
	$assert( $not_found( $service->get( 74, 6, 8 ) ), 'A missing attempt is not found.' );
	$assert( $not_found( $service->get( 75, 5, 8 ) ), 'An attempt is found only on its own course.' );
	$assert( 0 === IARF_LMS_Access_Policy::$asked, 'The learner route must not ask who may grade.' );

	$source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php' );
	$assert( ! str_contains( $source, 'grading_projection' ), 'The attempt service must not keep a staff projection of another person\'s attempt.' );
} catch ( Throwable $error ) {
	$failure = $error;
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL lms attempt owner only: ' . $failure->getMessage() . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI diagnostics.
	exit( 1 );
}

echo 'PASS lms attempt owner only: ' . $assertion_count . ' assertions' . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI diagnostics.
