<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$inventory = json_decode( (string) file_get_contents( $inventory_path ), true );
$assertion_count = 0;

$assert = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$find = static function ( array $routes, string $method, string $path, string $callback, string $permission ): ?array {
	foreach ( $routes as $entry ) {
		if (
			( $entry['namespace'] ?? null ) === 'iarf-lms/v1'
			&& ( $entry['methods'] ?? null ) === [ $method ]
			&& ( $entry['path'] ?? null ) === $path
			&& ( $entry['callback'] ?? null ) === $callback
			&& ( $entry['permission_callback'] ?? null ) === $permission
		) {
			return $entry;
		}
	}
	return null;
};

$receiver_identity = [
	'method' => 'PUT',
	'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/uploads/(?P<upload_id>[a-f0-9]{64})/bytes',
	'callback' => 'IARF_LMS_API_Controller::receive_course_cover_upload',
	'permission' => '__return_true',
];
$receiver = $find( $inventory['routes'] ?? [], $receiver_identity['method'], $receiver_identity['path'], $receiver_identity['callback'], $receiver_identity['permission'] );
$assert( is_array( $receiver ), 'The exact anonymous cover byte receiver is missing from the committed inventory.' );
$assert(
	$receiver['auth_class'] === 'public'
		&& $receiver['permission_model'] === 'public'
		&& $receiver['action'] === 'create'
		&& $receiver['public_mutation'] === true
		&& $receiver['data_class'] === 'private'
		&& $receiver['cache_policy'] === 'no-store'
		&& $receiver['rate_policy'] === 'public-write'
		&& $receiver['idempotency'] === 'required-upload-ticket-and-byte-checksum'
		&& ( $receiver['schema']['request']['upload_id']['required'] ?? false ) === true,
	'The exact byte receiver must be the sole public create mutation, private, non-storable, rate-limited, and ticket/checksum-bound.'
);
$assert(
	( $receiver['schema']['response'] ?? '' ) === 'projection:course.public'
		&& ! str_contains( json_encode( $receiver['schema'], JSON_THROW_ON_ERROR ), 'upload_token' ),
	'The anonymous byte receipt policy must expose only its safe projection, never the bearer upload token.'
);

$authenticated_routes = [
	[ 'GET', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers', 'IARF_LMS_API_Controller::get_course_covers' ],
	[ 'PATCH', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers', 'IARF_LMS_API_Controller::update_course_covers' ],
	[ 'GET', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/schema', 'IARF_LMS_API_Controller::get_course_cover_schema' ],
	[ 'POST', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/import', 'IARF_LMS_API_Controller::import_course_cover' ],
	[ 'POST', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/uploads', 'IARF_LMS_API_Controller::start_course_cover_upload' ],
	[ 'POST', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/uploads/complete', 'IARF_LMS_API_Controller::complete_course_cover_upload' ],
	[ 'GET', '/iarf-lms/v1/courses/(?P<id>\\d+)/publication/schema', 'IARF_LMS_API_Controller::get_publication_schema' ],
	[ 'POST', '/iarf-lms/v1/courses/(?P<id>\\d+)/syllabus/items', 'IARF_LMS_API_Controller::create_syllabus_item' ],
];
foreach ( $authenticated_routes as [ $method, $path, $callback ] ) {
	$entry = $find( $inventory['routes'] ?? [], $method, $path, $callback, 'IARF_LMS_API_Controller::check_edit_permission' );
	$assert( is_array( $entry ), "Missing exact authenticated course route {$method} {$path}." );
	$assert(
		$entry['auth_class'] === 'relationship'
			&& $entry['permission_model'] === 'resource'
			&& $entry['resource']['type'] === 'course'
			&& $entry['resource']['resolver'] === 'course:id'
			&& $entry['resource']['scope'] === 'course_management'
			&& $entry['data_class'] === 'relationship'
			&& $entry['cache_policy'] === 'no-store',
		"{$method} {$path} must retain resource authorization and the narrow course_management relationship scope."
	);
}

$mutation_idempotency = [
	[ 'PATCH', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers', 'IARF_LMS_API_Controller::update_course_covers', 'required-concurrency-token' ],
	[ 'POST', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/import', 'IARF_LMS_API_Controller::import_course_cover', 'caller-or-server-derived-source-key-and-concurrency-token-when-attaching' ],
	[ 'POST', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/uploads', 'IARF_LMS_API_Controller::start_course_cover_upload', 'required-caller-key-and-concurrency-token-when-assigning' ],
	[ 'POST', '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/uploads/complete', 'IARF_LMS_API_Controller::complete_course_cover_upload', 'required-upload-id-with-frozen-concurrency-token' ],
	[ 'POST', '/iarf-lms/v1/courses/(?P<id>\\d+)/syllabus/items', 'IARF_LMS_API_Controller::create_syllabus_item', 'required-concurrency-token' ],
];
foreach ( $mutation_idempotency as [ $method, $path, $callback, $policy ] ) {
	$entry = $find( $inventory['routes'] ?? [], $method, $path, $callback, 'IARF_LMS_API_Controller::check_edit_permission' );
	$assert( is_array( $entry ) && $entry['idempotency'] === $policy, "{$method} {$path} must retain its explicit idempotency contract." );
}

$tmp_dir = sys_get_temp_dir() . '/iarf-lms-cover-policy-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $tmp_dir, 0700 ) ) {
	fwrite( STDERR, "FAIL: Could not create isolated policy fixture directory.\n" );
	exit( 1 );
}
$run_builder = static function ( array $route ) use ( $root, $tmp_dir ): array {
	$runtime_path = $tmp_dir . '/runtime-' . bin2hex( random_bytes( 5 ) ) . '.json';
	$encoded = json_encode( [ 'routes' => [ $route ] ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
	if ( file_put_contents( $runtime_path, $encoded ) === false ) throw new RuntimeException( 'Could not write the bounded route fixture.' );
	$output = [];
	$status = 1;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $runtime_path ) . ' 2>&1', $output, $status );
	@unlink( $runtime_path );
	$decoded = json_decode( implode( PHP_EOL, $output ), true );
	if ( $status !== 0 || ! is_array( $decoded ) ) throw new RuntimeException( 'Route-policy builder fixture failed: ' . implode( PHP_EOL, $output ) );
	return $decoded;
};

try {
	$runtime_route = [
		'namespace' => $receiver['namespace'],
		'methods' => $receiver['methods'],
		'path' => $receiver['path'],
		'callback' => $receiver['callback'],
		'permission_callback' => $receiver['permission_callback'],
		'args' => $receiver['schema']['request'],
	];
	$near_misses = [
		'namespace' => array_replace( $runtime_route, [ 'namespace' => 'iarf-lms/v2' ] ),
		'path' => array_replace( $runtime_route, [ 'path' => $receiver['path'] . '/near-miss' ] ),
		'method' => array_replace( $runtime_route, [ 'methods' => [ 'POST' ] ] ),
		'callback' => array_replace( $runtime_route, [ 'callback' => 'IARF_LMS_API_Controller::receive_other_upload' ] ),
		'permission' => array_replace( $runtime_route, [ 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission' ] ),
	];
	foreach ( $near_misses as $identity_part => $near_miss ) {
		$generated = $run_builder( $near_miss );
		if ( $identity_part === 'namespace' ) {
			$assert( ( $generated['routes'] ?? [] ) === [], 'An unmanaged near-miss namespace must not generate an inventory entry.' );
			continue;
		}
		$near_entry = $generated['routes'][0] ?? null;
		$assert( is_array( $near_entry ), "The managed {$identity_part} near-miss did not reach the exact-tuple test." );
		$assert(
			$near_entry['public_mutation'] === false
				&& $near_entry['idempotency'] !== 'required-upload-ticket-and-byte-checksum'
				&& $near_entry['resource']['scope'] !== 'course_management',
			"A {$identity_part} near-miss inherited the byte receiver capability or authenticated cover scope."
		);
	}

	if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $root . '/' );
	require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-access-context.php';
	require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-resource-reference.php';
	require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-policy-decision.php';
	require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-policy-action.php';
	require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-policy-kernel.php';
	$decision = ( new IARF_Policy_Kernel() )->decide(
		new IARF_Access_Context( 0, 'anonymous' ),
		new IARF_Resource_Reference( 'course', 63, [ 'auth_class' => $receiver['auth_class'], 'visibility' => 'private', 'public_mutation' => $receiver['public_mutation'] ] ),
		IARF_Policy_Action::CREATE
	);
	$assert( $decision->is_allowed() && $decision->reason() === 'public_mutation' && $decision->cache_policy() === 'no-store', 'The policy kernel must allow only the explicitly classified anonymous CREATE with no-store.' );

	fwrite( STDOUT, "PASS: LMS cover route policy ({$assertion_count} assertions)\n" );
} catch ( Throwable $exception ) {
	fwrite( STDERR, 'FAIL: ' . $exception->getMessage() . "\n" );
	exit( 1 );
} finally {
	foreach ( glob( $tmp_dir . '/*' ) ?: [] as $path ) {
		if ( is_file( $path ) ) unlink( $path );
	}
	rmdir( $tmp_dir );
}
