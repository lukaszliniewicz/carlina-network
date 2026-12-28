<?php
/**
 * Learning-operations controllers must address route resources from the URL
 * segments only.
 *
 * WordPress merges URL, query and JSON body parameters, with the body
 * winning. A body (or query) `id` must never override the course named in
 * the route, and the same holds for every secondary segment (assessment,
 * attempt, placement, template, artifact, staff user). These fixtures drive
 * the real controllers with recording service doubles and assert the ids
 * each service actually receives.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Service doubles mirror the real signatures.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

final class WP_Error {
	/**
	 * @param string $code Code.
	 * @param string $message Message.
	 * @param mixed $data Data.
	 */
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	/**
	 * @return string
	 */
	public function get_error_code(): string { return $this->code; }
	/**
	 * @return string
	 */
	public function get_error_message(): string { return $this->message; }
	/**
	 * @return mixed
	 */
	public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; } // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP parity signature.

/**
 * @param mixed $data Data.
 * @return array{response:mixed}
 */
function rest_ensure_response( $data ): array { return array( 'response' => $data ); }

function get_current_user_id(): int { return 8; }

/**
 * @param mixed $value Value.
 * @return int
 */
function absint( $value ): int { return abs( (int) $value ); }

/**
 * @param mixed $value Value.
 * @return string
 */
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }

/**
 * @param mixed $value Value.
 * @return bool
 */
function rest_sanitize_boolean( $value ): bool { return (bool) $value; }

/**
 * Request double with WordPress merging: get_param() reads JSON first, then
 * query, then URL — so a body or query value wins over the URL segment,
 * exactly the collision the controllers must not fall for.
 */
final class WP_REST_Request {
	/**
	 * @param array<string,mixed> $url URL parameters.
	 * @param array<string,mixed> $query Query parameters.
	 * @param array<string,mixed> $json JSON body parameters.
	 */
	public function __construct(
		private array $url = array(),
		private array $query = array(),
		private array $json = array(),
	) {}

	/**
	 * @param string $name Parameter name.
	 * @return mixed
	 */
	public function get_param( string $name ) {
		if ( array_key_exists( $name, $this->json ) ) return $this->json[ $name ];
		if ( array_key_exists( $name, $this->query ) ) return $this->query[ $name ];
		return $this->url[ $name ] ?? null;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function get_url_params(): array { return $this->url; }

	/**
	 * @return array<string,mixed>
	 */
	public function get_json_params(): array { return $this->json; }

	/**
	 * @return array<string,mixed>
	 */
	public function get_params(): array { return array_merge( $this->url, $this->query, $this->json ); }

	/**
	 * @return array<string,mixed>
	 */
	public function get_file_params(): array { return array(); }
}

$GLOBALS['lms_route_params_calls'] = array();

/**
 * Record one service double invocation.
 *
 * @param string $service Service name.
 * @param array<int,mixed> $args Arguments.
 * @return array{ok:bool}
 */
function lms_route_params_record( string $service, array $args ): array {
	$GLOBALS['lms_route_params_calls'][] = array( 'service' => $service, 'args' => $args );
	return array( 'ok' => true );
}

final class IARF_LMS_Assessment_Service {
	/**
	 * @param int $course_id Course id.
	 * @param int $assessment_id Assessment id.
	 * @param array<string,mixed> $params Body.
	 * @param int $user_id Actor.
	 * @return array{ok:bool}
	 */
	public function update( $course_id, $assessment_id, $params, $user_id ) {
		return lms_route_params_record( 'assessment.update', func_get_args() );
	}
}

final class IARF_LMS_Assessment_Attempt_Service {
	/**
	 * @param int $course_id Course id.
	 * @param int $attempt_id Attempt id.
	 * @param string $item_uuid Item uuid.
	 * @param array<string,mixed> $params Body.
	 * @param int $user_id Actor.
	 * @return array{ok:bool}
	 */
	public function save_response( $course_id, $attempt_id, $item_uuid, $params, $user_id ) {
		return lms_route_params_record( 'attempt.save_response', func_get_args() );
	}
}

final class IARF_LMS_Assessment_Placement_Service {
	/**
	 * @param int $course_id Course id.
	 * @param int $placement_id Placement id.
	 * @param array<string,mixed> $params Body.
	 * @param int $user_id Actor.
	 * @return array{ok:bool}
	 */
	public function update( $course_id, $placement_id, $params, $user_id ) {
		return lms_route_params_record( 'placement.update', func_get_args() );
	}
}

final class IARF_LMS_Assessment_Artifact_Service {
	/**
	 * @param int $course_id Course id.
	 * @param int $attempt_id Attempt id.
	 * @param int $artifact_id Artifact id.
	 * @param int $expected_revision Expected revision.
	 * @param int $user_id Actor.
	 * @return array{ok:bool}
	 */
	public function remove( $course_id, $attempt_id, $artifact_id, $expected_revision, $user_id ) {
		return lms_route_params_record( 'artifact.remove', func_get_args() );
	}
}

final class IARF_LMS_Certificate_Service {
	/**
	 * @param int $course_id Course id.
	 * @param int $template_id Template id.
	 * @param array<string,mixed> $params Body.
	 * @param int $user_id Actor.
	 * @return array{ok:bool}
	 */
	public function revise_template( $course_id, $template_id, $params, $user_id ) {
		return lms_route_params_record( 'certificate.revise_template', func_get_args() );
	}
}

final class IARF_LMS_Course_Staff_Service {
	/**
	 * @param int $course_id Course id.
	 * @param int $user_id Staff user id.
	 * @param array<string,mixed> $params Body.
	 * @param int $actor_id Actor.
	 * @return array{ok:bool}
	 */
	public function save( $course_id, $user_id, $params, $actor_id ) {
		return lms_route_params_record( 'staff.save', func_get_args() );
	}
}

final class IARF_LMS_Learning_Feature_Gate {
	/**
	 * @param string $feature Feature.
	 * @param int $course_id Course id.
	 * @return bool
	 */
	public static function enabled( $feature, $course_id ): bool {
		$GLOBALS['lms_route_params_calls'][] = array( 'service' => 'gate.enabled', 'args' => func_get_args() );
		return true;
	}
}

final class IARF_LMS_Access_Policy {
	/**
	 * @param int $course_id Course id.
	 * @return array{id:int}
	 */
	public static function course( $course_id ): array {
		$GLOBALS['lms_route_params_calls'][] = array( 'service' => 'access.course', 'args' => func_get_args() );
		return array( 'id' => (int) $course_id );
	}

	/**
	 * @param array{id:int} $course Course.
	 * @param int $user_id Actor.
	 * @return bool
	 */
	public static function can_manage_assessments( $course, $user_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP parity signature.
		return 74 === (int) $course['id'];
	}
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/';
require_once $plugin . 'trait-iarf-lms-route-params.php';
require_once $plugin . 'assessments/class-assessment-controller.php';
require_once $plugin . 'assessments/class-assessment-attempt-controller.php';
require_once $plugin . 'assessments/class-assessment-placement-controller.php';
require_once $plugin . 'assessments/class-assessment-artifact-controller.php';
require_once $plugin . 'certificates/class-certificate-controller.php';
require_once $plugin . 'staff/class-course-staff-controller.php';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};
$assert_same     = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};
$last_call       = static function ( string $service ) {
	$calls = array_values( array_filter( $GLOBALS['lms_route_params_calls'], static fn( $call ) => $call['service'] === $service ) );
	return $calls ? end( $calls ) : null;
};

$failure = null;
try {
	// Assessment update: the editor sends the whole assessment back, id included;
	// a query id collides too. The route's course and assessment must win.
	$body = array( 'id' => 999, 'assessment_id' => 888, 'title' => 'Quiz' );
	$result = ( new IARF_LMS_Assessment_Controller() )->update_assessment(
		new WP_REST_Request( array( 'id' => '74', 'assessment_id' => '11' ), array( 'id' => '555', 'assessment_id' => '444' ), $body )
	);
	$call = $last_call( 'assessment.update' );
	$assert_same( 74, $call['args'][0] ?? null, 'Assessment update must address the route course, not the body or query id.' );
	$assert_same( 11, $call['args'][1] ?? null, 'Assessment update must address the route assessment, not the body assessment_id.' );
	$assert_same( $body, $call['args'][2] ?? null, 'Assessment update must still receive the whole body.' );
	$assert_same( 8, $call['args'][3] ?? null, 'Assessment update must keep the current actor.' );
	$assert_same( array( 'ok' => true ), $result['response'] ?? null, 'Assessment update must return the service result.' );

	// Permission callbacks run before handlers on the same merged request, so
	// they must resolve the route course the same way.
	$gate_calls_before = count( array_filter( $GLOBALS['lms_route_params_calls'], static fn( $call ) => 'gate.enabled' === $call['service'] ) );
	$permission = ( new IARF_LMS_Assessment_Controller() )->can_manage(
		new WP_REST_Request( array( 'id' => '74' ), array(), array( 'id' => 999 ) )
	);
	$assert_same( true, $permission, 'Assessment permission must be decided for the route course.' );
	$gate_calls = array_values( array_filter( $GLOBALS['lms_route_params_calls'], static fn( $call ) => 'gate.enabled' === $call['service'] ) );
	$assert_same( 74, $gate_calls[ $gate_calls_before ]['args'][1] ?? null, 'The feature gate must be asked about the route course.' );

	// Attempt response save: body attempt_id and item_uuid collide with the route.
	$item_uuid = '01234567-89ab-cdef-0123-456789abcdef';
	$body = array(
		'id' => 999,
		'attempt_id' => 666,
		'item_uuid' => 'ffffffff-ffff-ffff-ffff-ffffffffffff',
		'response' => array( 'text' => 'answer' ),
		'expected_attempt_revision' => 2,
	);
	( new IARF_LMS_Assessment_Attempt_Controller() )->save_response(
		new WP_REST_Request( array( 'id' => '74', 'attempt_id' => '5', 'item_uuid' => $item_uuid ), array(), $body )
	);
	$call = $last_call( 'attempt.save_response' );
	$assert_same( 74, $call['args'][0] ?? null, 'Response save must address the route course.' );
	$assert_same( 5, $call['args'][1] ?? null, 'Response save must address the route attempt, not the body attempt_id.' );
	$assert_same( $item_uuid, $call['args'][2] ?? null, 'Response save must address the route item_uuid, not the body item_uuid.' );

	// Placement update: body id and placement_id collide with the route.
	( new IARF_LMS_Assessment_Placement_Controller() )->update_placement(
		new WP_REST_Request( array( 'id' => '74', 'placement_id' => '3' ), array(), array( 'id' => 999, 'placement_id' => 777, 'required' => true ) )
	);
	$call = $last_call( 'placement.update' );
	$assert_same( 74, $call['args'][0] ?? null, 'Placement update must address the route course.' );
	$assert_same( 3, $call['args'][1] ?? null, 'Placement update must address the route placement, not the body placement_id.' );

	// Certificate template revise: body id and template_id collide with the route.
	( new IARF_LMS_Certificate_Controller() )->revise_template(
		new WP_REST_Request( array( 'id' => '74', 'template_id' => '9' ), array(), array( 'id' => 999, 'template_id' => 888, 'title' => 'Award' ) )
	);
	$call = $last_call( 'certificate.revise_template' );
	$assert_same( 74, $call['args'][0] ?? null, 'Template revise must address the route course.' );
	$assert_same( 9, $call['args'][1] ?? null, 'Template revise must address the route template, not the body template_id.' );

	// Artifact removal: every segment collides with the body.
	( new IARF_LMS_Assessment_Artifact_Controller() )->remove(
		new WP_REST_Request(
			array( 'id' => '74', 'attempt_id' => '5', 'artifact_id' => '12' ),
			array(),
			array( 'id' => 999, 'attempt_id' => 888, 'artifact_id' => 777, 'expected_attempt_revision' => 4 )
		)
	);
	$call = $last_call( 'artifact.remove' );
	$assert_same( array( 74, 5, 12, 4, 8 ), $call['args'] ?? null, 'Artifact removal must address the route ids and keep the body revision guard.' );

	// Staff save on the member route: the URL user_id wins over the body.
	( new IARF_LMS_Course_Staff_Controller() )->save_staff(
		new WP_REST_Request( array( 'id' => '74', 'user_id' => '21' ), array(), array( 'id' => 999, 'user_id' => 99, 'role' => 'grader' ) )
	);
	$call = $last_call( 'staff.save' );
	$assert_same( 74, $call['args'][0] ?? null, 'Staff save must address the route course.' );
	$assert_same( 21, $call['args'][1] ?? null, 'Staff save must address the route user, not the body user_id.' );

	// Staff save on the collection route has no user segment: the genuine
	// body user_id still applies.
	( new IARF_LMS_Course_Staff_Controller() )->save_staff(
		new WP_REST_Request( array( 'id' => '74' ), array(), array( 'id' => 999, 'user_id' => 33, 'role' => 'grader' ) )
	);
	$call = $last_call( 'staff.save' );
	$assert_same( 33, $call['args'][1] ?? null, 'Collection staff save must keep the body user_id.' );

	// A segment supplied only by the body is not a route address at all.
	$calls_before = count( $GLOBALS['lms_route_params_calls'] );
	$result = ( new IARF_LMS_Assessment_Controller() )->update_assessment(
		new WP_REST_Request( array( 'id' => '74' ), array(), array( 'id' => 999, 'assessment_id' => 11 ) )
	);
	$assert( $result instanceof WP_Error, 'A body-only assessment_id must be refused.' );
	$assert_same( 'lms_route_segment_invalid', $result->get_error_code(), 'A body-only segment must give the route segment error.' );
	$assert_same( 'assessment_id', $result->get_error_data()['field'] ?? null, 'The segment error must name the missing segment.' );
	$assert_same( $calls_before, count( $GLOBALS['lms_route_params_calls'] ), 'A refused segment must not reach any service.' );

	// Likewise for a uuid segment supplied only by the body.
	$result = ( new IARF_LMS_Assessment_Attempt_Controller() )->save_response(
		new WP_REST_Request( array( 'id' => '74', 'attempt_id' => '5' ), array(), array( 'item_uuid' => $item_uuid ) )
	);
	$assert( $result instanceof WP_Error, 'A body-only item_uuid must be refused.' );
	$assert_same( 'item_uuid', $result->get_error_data()['field'] ?? null, 'The segment error must name the uuid segment.' );
} catch ( Throwable $error ) {
	$failure = $error;
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL LMS route params controllers: ' . $failure->getMessage() . "\n" );
	exit( 1 );
}

echo "PASS LMS route params controllers ({$assertion_count} assertions).\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI-only assertion receipt.
