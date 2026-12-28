<?php
/**
 * Participant writes on course-participant routes must not be classed as
 * instructor-only edit/delete writes.
 *
 * Saving an attempt response (PUT .../responses/{item_uuid}) and removing an
 * uploaded assignment artifact (DELETE .../artifacts/{artifact_id}) are the
 * enrolled learner's own writes. The generic inventory rules class them as
 * `edit`/`delete`, which the policy kernel refuses to anyone but instructors
 * before reaching its participant branch. The reviewed contract classes
 * exactly these two tuples as `create`, scope unchanged.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable WordPress.WP.AlternativeFunctions -- This standalone fixture has no WordPress filesystem or JSON wrappers.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$root              = dirname( __DIR__ );
$inventory_path    = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$cache_matrix_path = $root . '/wp-content/plugins/iarf-network/config/cache-classification-matrix.json';
$security_path     = $root . '/wp-content/plugins/iarf-network/inc/security/';
foreach (
	array(
		'class-policy-action.php',
		'class-access-context.php',
		'class-resource-reference.php',
		'class-policy-decision.php',
		'class-policy-kernel.php',
		'class-service-authentication-context.php',
		'class-policy-repository.php',
		'class-route-policy-inventory.php',
		'class-cache-classification-matrix.php',
	) as $file
) {
	require_once $security_path . $file;
}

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
$find            = static function ( array $routes, array $identity ): ?array {
	foreach ( $routes as $entry ) {
		if (
			( $entry['namespace'] ?? null ) === $identity['namespace']
			&& ( $entry['methods'] ?? null ) === $identity['methods']
			&& ( $entry['path'] ?? null ) === $identity['path']
			&& ( $entry['callback'] ?? null ) === $identity['callback']
			&& ( $entry['permission_callback'] ?? null ) === $identity['permission_callback']
		) {
			return $entry;
		}
	}
	return null;
};

$temp_dir = sys_get_temp_dir() . '/lms-course-participant-write-policy-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $temp_dir, 0700 ) ) {
	fwrite( STDERR, "FAIL: Could not create isolated synthetic route export directory.\n" );
	exit( 1 );
}

$run_builder = static function ( array $routes ) use ( $root, $temp_dir ): array {
	$runtime_path = $temp_dir . '/runtime-' . bin2hex( random_bytes( 6 ) ) . '.json';
	if ( file_put_contents( $runtime_path, json_encode( array( 'routes' => $routes ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ) === false ) {
		throw new RuntimeException( 'Could not write the synthetic route export.' );
	}
	$output = array();
	$status = 1;
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute the fixed local builder against this owned synthetic export.
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $runtime_path ) . ' 2>&1', $output, $status );
	if ( ! unlink( $runtime_path ) ) {
		throw new RuntimeException( 'Owned route export cleanup failed.' );
	}
	$stdout  = implode( PHP_EOL, $output );
	$decoded = json_decode( $stdout, true );
	if ( 0 !== $status || ! is_array( $decoded ) ) {
		throw new RuntimeException( 'Synthetic route builder failed: ' . $stdout ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Captured synthetic CLI diagnostic only.
	}
	return $decoded;
};

// A request as WordPress hands it to the enforcer: get_param() reads the merged bag.
$request = static fn( array $body ) => new class( $body ) {
	/**
	 * Merged parameters.
	 *
	 * @var array<string,mixed>
	 */
	private array $body;

	/**
	 * Keep the parameters.
	 *
	 * @param array<string,mixed> $body Parameters.
	 */
	public function __construct( array $body ) {
		$this->body = $body;
	}

	/**
	 * Read one parameter.
	 *
	 * @param string $name Parameter name.
	 * @return mixed
	 */
	public function get_param( string $name ) {
		return $this->body[ $name ] ?? null;
	}
};

$course_id   = 74;
$member_id   = 8;
$outsider_id = 9;
// The enrolled learner is user 8; the course adapter reports enrolment only for them.
$repository = static fn( string $account_state = 'approved', int $user_id = 8 ) => new IARF_Policy_Repository(
	array(
		'current_user_id' => static fn() => $user_id,
		'account_state'   => static fn() => $account_state,
		'capabilities'    => static fn() => array(),
		'course'          => static fn( int $id, int $user ) => array(
			'exists'     => true,
			'visibility' => 'member',
			'student'    => $user === $member_id,
			'instructor' => false,
		),
	)
);

// The exact registrations as the runtime exporter reports them, with the
// registered args the committed rows carry.
$routes = array(
	'save_response' => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'PUT' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/attempts/(?P<attempt_id>\\d+)/responses/(?P<item_uuid>[A-Fa-f0-9-]{36})',
		'callback'            => 'IARF_LMS_Assessment_Attempt_Controller::save_response',
		'permission_callback' => 'Closure',
		'args'                => array(
			'expected_attempt_revision' => array(
				'required' => true,
				'type'     => 'integer',
				'minimum'  => 1,
			),
			'response' => array(
				'required' => true,
				'type'     => null,
			),
		),
	),
	'remove_artifact' => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'DELETE' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/attempts/(?P<attempt_id>\\d+)/artifacts/(?P<artifact_id>\\d+)',
		'callback'            => 'IARF_LMS_Assessment_Artifact_Controller::remove',
		'permission_callback' => 'Closure',
		'args'                => array(
			'expected_attempt_revision' => array(
				'required' => true,
				'type'     => 'integer',
				'minimum'  => 1,
			),
		),
	),
);

$generic_actions = array(
	'save_response'   => 'edit',
	'remove_artifact' => 'delete',
);

$failure = null;
try {
	$generated          = $run_builder( array_values( $routes ) );
	$inventory_document = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
	$inventory          = IARF_Route_Policy_Inventory::from_file( $inventory_path );
	$assert_same( array(), $inventory->validate(), 'The full committed inventory must pass validation.' );
	$assert_same( array(), IARF_Cache_Classification_Matrix::from_file( $cache_matrix_path )->validate_inventory( $inventory ), 'The cache matrix must cover the full committed inventory.' );

	$entries = array();
	foreach ( $routes as $name => $route ) {
		$generated_entry = $find( $generated['routes'] ?? array(), $route );
		$committed_entry = $find( $inventory_document['routes'] ?? array(), $route );
		$assert( is_array( $generated_entry ), "The builder must emit the exact {$name} registration." );
		$assert_same( $generated_entry, $committed_entry, "The committed {$name} row must equal the builder output." );
		$assert_same( 'create', $generated_entry['action'] ?? null, "The {$name} row must carry its reviewed action." );
		$assert_same( 'course_participant', $generated_entry['resource']['scope'] ?? null, "The {$name} row must keep its participant scope." );
		$assert_same( 'course', $generated_entry['resource']['type'] ?? null, "The {$name} row must keep its course resource." );
		$entries[ $name ] = $generated_entry;

		// A registration that differs in its handler is not the reviewed route.
		$near_miss       = array_replace( $route, array( 'callback' => $route['callback'] . '_changed' ) );
		$near_miss_entry = $find( $run_builder( array( $near_miss ) )['routes'] ?? array(), $near_miss );
		$assert_same( $generic_actions[ $name ], $near_miss_entry['action'] ?? null, "A {$name} near-miss must keep the generic action." );
	}

	$kernel = new IARF_Policy_Kernel();
	$decide = static function ( array $entry, array $body, ?IARF_Policy_Repository $policy_repository = null ) use ( $kernel, $repository, $request ): IARF_Policy_Decision {
		[ $actor, $resource ] = ( $policy_repository ?? $repository() )->resolve( $request( $body ), $entry );
		return $kernel->decide( $actor, $resource, (string) $entry['action'] );
	};

	// Learner saves an answer: PUT attempts/{id}/responses/{item_uuid}.
	$save_body = array(
		'id'                        => $course_id,
		'attempt_id'                => 5,
		'item_uuid'                 => '01234567-89ab-cdef-0123-456789abcdef',
		'response'                  => array( 'selected_option_uuid' => 'option-1' ),
		'expected_attempt_revision' => 3,
	);
	$decision = $decide( $entries['save_response'], $save_body );
	$assert( $decision->is_allowed(), 'An enrolled participant must be able to save an answer.' );
	$assert_same( 'course_participant', $decision->reason(), 'An answer save must be admitted as a course participant write.' );
	$assert( ! $decide( $entries['save_response'], $save_body, $repository( 'approved', $outsider_id ) )->is_allowed(), 'A non-participant must not save an answer.' );
	$assert( ! $decide( $entries['save_response'], $save_body, $repository( 'pending', $member_id ) )->is_allowed(), 'A pending account must still not save an answer.' );

	// Learner deletes their uploaded assignment file: DELETE artifacts/{id}.
	$remove_body = array(
		'id'                        => $course_id,
		'attempt_id'                => 5,
		'artifact_id'               => 12,
		'expected_attempt_revision' => 4,
	);
	$decision = $decide( $entries['remove_artifact'], $remove_body );
	$assert( $decision->is_allowed(), 'An enrolled participant must be able to delete their uploaded file.' );
	$assert_same( 'course_participant', $decision->reason(), 'An artifact removal must be admitted as a course participant write.' );
	$assert( ! $decide( $entries['remove_artifact'], $remove_body, $repository( 'approved', $outsider_id ) )->is_allowed(), 'A non-participant must not delete an artifact.' );
	$assert( ! $decide( $entries['remove_artifact'], $remove_body, $repository( 'pending', $member_id ) )->is_allowed(), 'A pending account must still not delete an artifact.' );

	// Course staff of any role read a published course and its discussion
	// (the course owner's decision of 14 December 2026) but take part in
	// nothing through these scopes: reads pass, learner writes and edits do not.
	$staff_id         = 10;
	$staff_repository = static fn( bool $staff_reader = true ) => new IARF_Policy_Repository(
		array(
			'current_user_id' => static fn() => $staff_id,
			'account_state'   => static fn() => 'approved',
			'capabilities'    => static fn() => array(),
			'course'          => static fn( int $id, int $user ) => array(
				'exists'       => true,
				'visibility'   => 'relationship',
				'student'      => false,
				'instructor'   => false,
				'staff_reader' => $staff_reader,
			),
		)
	);
	$inventory_rows = json_decode( (string) file_get_contents( $inventory_path ), true );
	$discussion     = null;
	foreach ( (array) ( $inventory_rows['routes'] ?? array() ) as $row ) {
		if ( '/iarf-lms/v1/courses/(?P<id>\\d+)/activity' === ( $row['path'] ?? '' ) && array( 'GET' ) === ( $row['methods'] ?? array() ) ) {
			$discussion = $row;
		}
	}
	$assert( is_array( $discussion ), 'The course discussion read row must exist in the committed inventory.' );
	$assert_same( 'course_participant', $discussion['resource']['scope'] ?? null, 'The course discussion read keeps its participant scope.' );
	$decision = $decide( $discussion, array( 'id' => $course_id ), $staff_repository() );
	$assert( $decision->is_allowed(), 'Course staff must read the course discussion.' );
	$assert_same( 'course_staff_reader', $decision->reason(), 'Course staff reads are admitted as staff reads, not as participation.' );
	$assert( ! $decide( $discussion, array( 'id' => $course_id ), $staff_repository( false ) )->is_allowed(), 'Without a staff row (or on a draft) the discussion stays hidden.' );
	$assert( ! $decide( $entries['save_response'], $save_body, $staff_repository() )->is_allowed(), 'Course staff must not save a learner answer.' );
	$assert( ! $decide( $entries['remove_artifact'], $remove_body, $staff_repository() )->is_allowed(), 'Course staff must not delete a learner artifact.' );
	$content_read = array_replace( $discussion, array( 'resource' => array( 'type' => 'course', 'resolver' => 'course:id' ) ) );
	$assert( $decide( $content_read, array( 'id' => $course_id ), $staff_repository() )->is_allowed(), 'Course staff must read an enrolment course\'s content.' );
	foreach ( array( 'edit', 'delete', 'manage', 'create' ) as $staff_write ) {
		$write_entry = array_replace( $content_read, array( 'action' => $staff_write ) );
		$assert( ! $decide( $write_entry, array( 'id' => $course_id ), $staff_repository() )->is_allowed(), "Course staff reads must not open a {$staff_write}." );
	}

	// The generic classifications really were refusals for the same participant.
	foreach ( $generic_actions as $name => $generic_action ) {
		$generic_entry = array_replace( $entries[ $name ], array( 'action' => $generic_action ) );
		$body          = 'save_response' === $name ? $save_body : $remove_body;
		$assert( ! $decide( $generic_entry, $body )->is_allowed(), "The generic {$generic_action} classification must refuse the enrolled participant ({$name})." );
	}
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	foreach ( glob( $temp_dir . '/*' ) ?: array() as $temporary_file ) {
		unlink( $temporary_file );
	}
	rmdir( $temp_dir );
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL LMS course participant write policy: ' . $failure->getMessage() . "\n" );
	exit( 1 );
}

echo "PASS LMS course participant write policy ({$assertion_count} assertions).\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI-only assertion receipt.
