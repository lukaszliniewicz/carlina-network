<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
require_once $root . '/ops/route-inventory-schema.php';
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $root . '/' );

final class LmsCoverWiringWpError {}
if ( ! class_exists( 'WP_Error' ) ) class_alias( LmsCoverWiringWpError::class, 'WP_Error' );
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ): int { return abs( (int) $value ); }
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
}

require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-document-resource-resolver.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-contract.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-cover-mutation-service.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-cover-upload-service.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-cover-controller.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-cover-upload-controller.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php';

$assertion_count = 0;
$assert = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) throw new RuntimeException( $message );
};
$normalize_schema = static function ( $value ) use ( &$normalize_schema ) {
	if ( ! is_array( $value ) ) return $value;
	if ( array_is_list( $value ) ) return array_map( $normalize_schema, $value );
	ksort( $value, SORT_STRING );
	foreach ( $value as &$entry ) $entry = $normalize_schema( $entry );
	unset( $entry );
	return $value;
};
$schema_matches = static fn( $actual, $expected ): bool => $normalize_schema( $actual ) === $normalize_schema( $expected );
$reverse_schema_map_keys = static function ( $value ) use ( &$reverse_schema_map_keys ) {
	if ( ! is_array( $value ) ) return $value;
	if ( array_is_list( $value ) ) return array_map( $reverse_schema_map_keys, $value );
	$value = array_reverse( $value, true );
	foreach ( $value as &$entry ) $entry = $reverse_schema_map_keys( $entry );
	unset( $entry );
	return $value;
};

$schema_fixture = [
	'required' => false,
	'type' => 'object',
	'description' => 'Omitted export detail.',
	'default' => [ 'ignored' => true ],
	'validate_callback' => static fn() => true,
	'sanitize_callback' => static fn() => 'sanitized',
	'properties' => [
		'sections' => [
			'type' => 'array',
			'minItems' => 1,
			'maxItems' => 4,
			'items' => [
				'type' => 'object',
				'properties' => [
					'state' => [
						'type' => 'string',
						'enum' => [ 'draft', 'published' ],
						'description' => 'Also omitted.',
						'default' => 'draft',
					],
					'position' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 20 ],
				],
				'required' => [ 'position', 'state' ],
				'description' => 'Nested export detail.',
			],
		],
	],
];
$compacted_schema = iarf_inventory_compact_argument_schema( $schema_fixture );
$expected_compacted_schema = [
	'required' => false,
	'type' => 'object',
	'properties' => [
		'sections' => [
			'type' => 'array',
			'minItems' => 1,
			'maxItems' => 4,
			'items' => [
				'required' => [ 'position', 'state' ],
				'type' => 'object',
				'properties' => [
					'state' => [ 'type' => 'string', 'enum' => [ 'draft', 'published' ] ],
					'position' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 20 ],
				],
			],
		],
	],
];
$assert( $compacted_schema === $expected_compacted_schema, 'The real exporter compactor preserves nested required names, types, and validation constraints.' );
$assert(
	! array_key_exists( 'description', $compacted_schema )
		&& ! array_key_exists( 'default', $compacted_schema )
		&& ! array_key_exists( 'validate_callback', $compacted_schema )
		&& ! array_key_exists( 'sanitize_callback', $compacted_schema )
		&& ! array_key_exists( 'description', $compacted_schema['properties']['sections']['items'] )
		&& ! array_key_exists( 'default', $compacted_schema['properties']['sections']['items']['properties']['state'] ),
	'The real exporter compactor intentionally drops descriptions, defaults, and callbacks.'
);
$assert(
	$schema_matches( $compacted_schema, $reverse_schema_map_keys( $compacted_schema ) ),
	'Schema comparison ignores associative key order recursively.'
);
$changed_schema = $compacted_schema;
$changed_schema['properties']['sections']['items']['properties']['position']['minimum'] = 1;
$assert( ! $schema_matches( $compacted_schema, $changed_schema ), 'A changed validation constraint fails the exact schema comparison.' );
$changed_schema = $compacted_schema;
$changed_schema['properties']['sections']['items']['required'] = [ 'state', 'position' ];
$assert( ! $schema_matches( $compacted_schema, $changed_schema ), 'Schema list ordering remains significant.' );

/** Split a source call on commas at its outer argument depth. */
$parse_call = static function ( array $tokens, int $open_index ): array {
	$parts = [];
	$current = '';
	$stack = [ ')' ];
	$token_text = static fn( $token ): string => is_array( $token ) ? $token[1] : $token;
	for ( $i = $open_index + 1, $n = count( $tokens ); $i < $n; ++$i ) {
		$token = $tokens[ $i ];
		$text = $token_text( $token );
		if ( ! is_array( $token ) ) {
			if ( $text === '(' ) $stack[] = ')';
			elseif ( $text === '[' ) $stack[] = ']';
			elseif ( $text === '{' ) $stack[] = '}';
			elseif ( $text === end( $stack ) ) {
				array_pop( $stack );
				if ( $stack === [] ) {
					$parts[] = $current;
					return [ $parts, $i ];
				}
			} elseif ( $text === ',' && count( $stack ) === 1 ) {
				$parts[] = $current;
				$current = '';
				continue;
			}
		}
		$current .= $text;
	}
	throw new RuntimeException( 'Unbalanced register_rest_route source call.' );
};

$extract_balanced_expression = static function ( array $tokens, int $open_index, string $opening, string $closing ): array {
	$token_text = static fn( $token ): string => is_array( $token ) ? $token[1] : $token;
	if ( ! isset( $tokens[ $open_index ] ) || $token_text( $tokens[ $open_index ] ) !== $opening ) {
		throw new RuntimeException( "Expected {$opening} at the start of a source schema expression." );
	}
	$expected = [];
	$expression = '';
	for ( $i = $open_index, $n = count( $tokens ); $i < $n; ++$i ) {
		$token = $tokens[ $i ];
		$text = $token_text( $token );
		if ( ! is_array( $token ) ) {
			if ( $text === '(' ) $expected[] = ')';
			elseif ( $text === '[' ) $expected[] = ']';
			elseif ( $text === '{' ) $expected[] = '}';
			elseif ( $text === end( $expected ) ) {
				array_pop( $expected );
				if ( $expected === [] ) {
					$expression .= $text;
					return [ $expression, $i ];
				}
			} elseif ( in_array( $text, [ ')', ']', '}' ], true ) ) {
				throw new RuntimeException( 'Mismatched delimiter while reading a source schema expression.' );
			}
		}
		$expression .= $text;
	}
	throw new RuntimeException( "Unbalanced {$opening} source schema expression." );
};

/** Extract only the named literal registrations and evaluate their schema expressions. */
$capture_routes = static function () use ( $root, $parse_call, $extract_balanced_expression ): array {
	$source = (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
	$tokens = token_get_all( $source );
	$course_args_expression = null;
	for ( $i = 0, $n = count( $tokens ); $i < $n; ++$i ) {
		if ( ! is_array( $tokens[ $i ] ) || $tokens[ $i ][0] !== T_VARIABLE || $tokens[ $i ][1] !== '$course_args' ) continue;
		$assignment = $i + 1;
		while ( $assignment < $n && is_array( $tokens[ $assignment ] ) && in_array( $tokens[ $assignment ][0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) ++$assignment;
		if ( $assignment >= $n || ( is_array( $tokens[ $assignment ] ) ? $tokens[ $assignment ][1] : $tokens[ $assignment ] ) !== '=' ) continue;
		$open = $assignment + 1;
		while ( $open < $n && is_array( $tokens[ $open ] ) && in_array( $tokens[ $open ][0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) ++$open;
		if ( $open >= $n || ( is_array( $tokens[ $open ] ) ? $tokens[ $open ][1] : $tokens[ $open ] ) !== '[' ) continue;
		[ $course_args_expression ] = $extract_balanced_expression( $tokens, $open, '[', ']' );
		break;
	}
	if ( ! is_string( $course_args_expression ) ) throw new RuntimeException( 'Could not capture the source course argument schema.' );
	$course_args = eval( 'return ' . $course_args_expression . ';' );
	if ( ! is_array( $course_args ) ) throw new RuntimeException( 'The source course argument schema did not evaluate to an array.' );
	$ns = 'iarf-lms/v1';
	$controller = IARF_LMS_API_Controller::class;
	$schema_args = static function ( $schema ): array {
		$args = (array) ( $schema['properties'] ?? [] );
		foreach ( $args as &$arg ) unset( $arg['required'] );
		unset( $arg );
		foreach ( (array) ( $schema['required'] ?? [] ) as $field ) $args[ $field ]['required'] = true;
		return $args;
	};
	$publication_args = $schema_args( IARF_LMS_API_Controller::publication_request_schema() );
	$syllabus_args = IARF_LMS_Syllabus_Contract::replacement_transport_args();
	$create_item_args = IARF_LMS_Syllabus_Contract::create_schema_document();
	$create_item_args['item'] = [ 'type' => 'object', 'additionalProperties' => true, 'required' => true ];
	$targets = [
		'/courses/(?P<id>\\d+)/covers',
		'/courses/(?P<id>\\d+)/covers/schema',
		'/courses/(?P<id>\\d+)/covers/import',
		'/courses/(?P<id>\\d+)/covers/uploads',
		'/courses/(?P<id>\\d+)/covers/uploads/(?P<upload_id>[a-f0-9]{64})/bytes',
		'/courses/(?P<id>\\d+)/covers/uploads/complete',
		'/courses/(?P<id>\\d+)/image-import',
		'/courses/(?P<id>\\d+)/publication/schema',
		'/courses/(?P<id>\\d+)/publication-requests',
		'/courses/(?P<id>\\d+)/publication-preview',
		'/courses/(?P<id>\\d+)/syllabus/schema',
		'/courses/(?P<id>\\d+)/syllabus/items',
		'/courses/(?P<id>\\d+)/syllabus/order',
		'/courses/(?P<id>\\d+)/syllabus/preview',
	];
	$routes = [];
	for ( $i = 0, $n = count( $tokens ); $i < $n; ++$i ) {
		if ( ! is_array( $tokens[ $i ] ) || $tokens[ $i ][0] !== T_STRING || strtolower( $tokens[ $i ][1] ) !== 'register_rest_route' ) continue;
		$open = $i + 1;
		while ( $open < $n && is_array( $tokens[ $open ] ) && in_array( $tokens[ $open ][0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) ++$open;
		if ( $open >= $n || ( is_array( $tokens[ $open ] ) ? $tokens[ $open ][1] : $tokens[ $open ] ) !== '(' ) continue;
		[ $args, $end ] = $parse_call( $tokens, $open );
		if ( count( $args ) < 3 || ! preg_match( '/^\s*[\'\"]/', $args[1] ) || str_contains( $args[1], '$' ) ) {
			$i = $end;
			continue;
		}
		$call_namespace = eval( 'return (' . $args[0] . ');' );
		$relative_path = eval( 'return (' . $args[1] . ');' );
		if ( $call_namespace !== $ns || ! in_array( $relative_path, $targets, true ) ) {
			$i = $end;
			continue;
		}
		$definition = eval( 'return (' . $args[2] . ');' );
		if ( ! is_array( $definition ) ) throw new RuntimeException( 'Registered route definition did not evaluate to an array.' );
		$definitions = array_is_list( $definition ) ? $definition : [ $definition ];
		foreach ( $definitions as $row ) {
			if ( ! is_array( $row ) ) throw new RuntimeException( 'Registered route handler did not evaluate to an array.' );
			$callback = $row['callback'] ?? null;
			if ( is_array( $callback ) && count( $callback ) === 2 && $callback[0] === $controller ) $callback = $controller . '::' . $callback[1];
			$permission = $row['permission_callback'] ?? null;
			if ( is_array( $permission ) && count( $permission ) === 2 && $permission[0] === $controller ) $permission = $controller . '::' . $permission[1];
			$methods = is_string( $row['methods'] ?? null ) ? [ $row['methods'] ] : array_values( (array) ( $row['methods'] ?? [] ) );
			$routes[] = [
				'namespace' => $call_namespace,
				'methods' => array_map( 'strtoupper', $methods ),
				'path' => '/' . $call_namespace . $relative_path,
				'callback' => $callback,
				'permission_callback' => $permission,
				'args' => is_array( $row['args'] ?? null ) ? $row['args'] : [],
			];
		}
		$i = $end;
	}
	return $routes;
};

$registered = $capture_routes();
$assert( count( $registered ) === 16, 'Expected the focused cover/image-import/publication/syllabus source capture to contain 16 route handlers.' );
$find_registered = static function ( string $method, string $concrete_path ) use ( $registered ): ?array {
	foreach ( $registered as $route ) {
		if ( $route['methods'] !== [ $method ] ) continue;
		$pattern = preg_replace_callback(
			'/\(\?P<[A-Za-z0-9_]+>([^)]+)\)/',
			static fn( array $match ): string => '(?:' . $match[1] . ')',
			$route['path']
		);
		if ( preg_match( '#^' . $pattern . '$#', $concrete_path ) === 1 ) return $route;
	}
	return null;
};

$assert( is_file( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-cover-controller.php' ), 'Course cover callback class is missing.' );
$assert( is_file( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-cover-upload-controller.php' ), 'Cover upload callback class is missing.' );
$loader = (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-loader.php' );
foreach ( [ 'class-course-cover-controller.php', 'class-cover-upload-controller.php' ] as $controller_file ) {
	$assert( str_contains( $loader, $controller_file ), "LMS loader does not include {$controller_file}." );
}
foreach ( [
	'get_course_covers', 'get_course_cover_schema', 'update_course_covers', 'import_course_cover',
	'start_course_cover_upload', 'receive_course_cover_upload', 'complete_course_cover_upload',
	'get_publication_schema', 'create_syllabus_item',
] as $callback ) {
	$assert( method_exists( IARF_LMS_API_Controller::class, $callback ), "Registered callback {$callback} is not callable on the API controller class." );
}

$image_import_source = $find_registered( 'POST', '/iarf-lms/v1/courses/63/image-import' );
$assert(
	is_array( $image_import_source )
		&& $image_import_source['callback'] === 'IARF_LMS_API_Controller::import_course_image'
		&& $image_import_source['permission_callback'] === 'IARF_LMS_API_Controller::check_edit_permission',
	'Legacy image-import registration was not captured from its exact source callback and permission.'
);
$inventory = json_decode( (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true );
$image_import_policy = null;
foreach ( (array) ( $inventory['routes'] ?? [] ) as $entry ) {
	if (
		( $entry['namespace'] ?? null ) === 'iarf-lms/v1'
		&& ( $entry['methods'] ?? null ) === [ 'POST' ]
		&& ( $entry['path'] ?? null ) === '/iarf-lms/v1/courses/(?P<id>\\d+)/image-import'
		&& ( $entry['callback'] ?? null ) === $image_import_source['callback']
		&& ( $entry['permission_callback'] ?? null ) === $image_import_source['permission_callback']
	) {
		$image_import_policy = $entry;
		break;
	}
}
$assert( is_array( $image_import_policy ), 'Legacy image-import source registration is missing from the reviewed route inventory.' );
if ( is_array( $image_import_policy ) ) {
	$compacted_image_import_args = [];
	foreach ( $image_import_source['args'] as $field => $schema ) {
		$compacted_image_import_args[ $field ] = iarf_inventory_compact_argument_schema( $schema );
		$assert(
			array_key_exists( $field, $image_import_policy['schema']['request'] ?? [] )
				&& $schema_matches( $compacted_image_import_args[ $field ], $image_import_policy['schema']['request'][ $field ] ),
			"Legacy image-import registered argument {$field} matches its compact inventory schema."
		);
	}
	$assert(
		$schema_matches( $compacted_image_import_args, $image_import_policy['schema']['request'] ),
		'Legacy image-import inventory has exactly the registered compact argument schema.'
	);
}
foreach ( [ 'assignment_target', 'syllabus_id', 'image_position' ] as $field ) {
	$assert(
		array_key_exists( $field, $image_import_source['args'] )
			&& array_key_exists( $field, $image_import_policy['schema']['request'] ?? [] ),
		"Legacy image-import registered schema retains the expected {$field} field."
	);
}

$tool_actions = ( new ReflectionClass( IARF_MCP_LMS_Tools::class ) )->getReflectionConstant( 'TOOL_ACTIONS' )->getValue();
$assert( in_array( 'iarf_lms_covers', array_keys( $tool_actions ), true ), 'First-class cover tool is not registered.' );
$assert( ! in_array( 'upload_bytes', $tool_actions['iarf_lms_covers'], true ), 'Raw byte transfer must not be a generic MCP cover action.' );
$assert( ! in_array( 'receive_upload', $tool_actions['iarf_lms_covers'], true ), 'The anonymous byte receiver must not be exposed as a generic MCP cover action.' );

$resolve = static function ( string $tool, string $action, array $extra = [] ) use ( $assert ): array {
	$result = IARF_MCP_LMS_Tools::resolve( $tool, [ 'action' => $action ] + $extra );
	$assert( is_array( $result ), "MCP {$tool}.{$action} did not resolve to a REST operation." );
	return $result;
};
$operation_matches_route = static function ( array $operation, string $expected_path ) use ( $assert, $find_registered ): void {
	$path = $operation['arguments']['path'] ?? '';
	$assert( $path === $expected_path, "Expected MCP path {$expected_path}, got {$path}." );
	$method = $operation['method'] ?? '';
	$assert( is_array( $find_registered( $method, $path ) ), "MCP {$method} {$path} does not match an actual registered route and method." );
};

$cover_actions = [
	'get' => [ 'GET', '/iarf-lms/v1/courses/63/covers' ],
	'schema' => [ 'GET', '/iarf-lms/v1/courses/63/covers/schema' ],
	'update' => [ 'PATCH', '/iarf-lms/v1/courses/63/covers' ],
	'import_image' => [ 'POST', '/iarf-lms/v1/courses/63/covers/import' ],
	'start_upload' => [ 'POST', '/iarf-lms/v1/courses/63/covers/uploads' ],
	'complete_upload' => [ 'POST', '/iarf-lms/v1/courses/63/covers/uploads/complete' ],
];
foreach ( $cover_actions as $action => [ $method, $path ] ) {
	$operation = $resolve( 'iarf_lms_covers', $action, [
		'course_id' => 63,
		'body' => [ 'assignment_target' => 'course_cover', 'expected_revision' => 12, 'idempotency_key' => 'cover-upload-start-12', 'upload_id' => str_repeat( 'a', 64 ) ],
	] );
	$assert( $operation['method'] === $method, "Cover action {$action} uses the wrong method." );
	$operation_matches_route( $operation, $path );
	if ( in_array( $action, [ 'start_upload', 'complete_upload' ], true ) ) {
		$assert( ( $operation['route_capability'] ?? null ) === 'lms_cover_upload', "Cover action {$action} is missing its restricted route capability." );
	}
}

$syllabus_body = [ 'expected_revision' => 12, 'item' => [ 'title' => 'New session' ] ];
$create_item = $resolve( 'iarf_lms_syllabus', 'create_item', [ 'course_id' => 63, 'body' => $syllabus_body ] );
$preview_item = $resolve( 'iarf_lms_syllabus', 'preview_create_item', [ 'course_id' => 63, 'body' => $syllabus_body ] );
$operation_matches_route( $create_item, '/iarf-lms/v1/courses/63/syllabus/items' );
$operation_matches_route( $preview_item, '/iarf-lms/v1/courses/63/syllabus/items' );
$assert( $create_item['method'] === 'POST' && ! array_key_exists( 'dry_run', $create_item['arguments']['body'] ), 'Syllabus create_item must remain a real POST without an implicit dry-run.' );
$assert( $preview_item['method'] === 'POST' && ( $preview_item['arguments']['body']['dry_run'] ?? false ) === true, 'Syllabus preview_create_item must set dry_run=true on the same POST route.' );

$reorder_body = [ 'expected_revision' => 12, 'item_ids' => [ 12, 11 ] ];
$reorder = $resolve( 'iarf_lms_syllabus', 'reorder', [ 'course_id' => 63, 'body' => $reorder_body ] );
$preview_reorder = $resolve( 'iarf_lms_syllabus', 'preview_reorder', [ 'course_id' => 63, 'body' => $reorder_body ] );
$operation_matches_route( $reorder, '/iarf-lms/v1/courses/63/syllabus/order' );
$operation_matches_route( $preview_reorder, '/iarf-lms/v1/courses/63/syllabus/order' );
$assert( $reorder['method'] === 'POST' && ! array_key_exists( 'dry_run', $reorder['arguments']['body'] ), 'Syllabus reorder must remain a real POST without an implicit dry-run.' );
$assert( $preview_reorder['method'] === 'POST' && ( $preview_reorder['arguments']['body']['dry_run'] ?? false ) === true, 'Syllabus preview_reorder must set dry_run=true on the same POST route.' );

$policy = [ 'announcements' => 'suppress', 'reminders' => 'inherit' ];
$publication_actions = [
	'publication_schema' => [ 'GET', '/iarf-lms/v1/courses/63/publication/schema' ],
	'publication_preview' => [ 'GET', '/iarf-lms/v1/courses/63/publication-preview' ],
	'publication_request' => [ 'POST', '/iarf-lms/v1/courses/63/publication-requests' ],
];
foreach ( $publication_actions as $action => [ $method, $path ] ) {
	$operation = $resolve( 'iarf_lms_courses', $action, [
		'course_id' => 63,
		'body' => [ 'expected_revision' => 12, 'zoom_policy' => 'defer', 'notification_policy' => $policy ],
	] );
	$assert( $operation['method'] === $method, "Course action {$action} uses the wrong method." );
	$operation_matches_route( $operation, $path );
	if ( $action !== 'publication_schema' ) {
		$assert( ( $operation['arguments']['body']['notification_policy'] ?? null ) === $policy, "Course action {$action} dropped notification_policy." );
	}
}

$update_route = $find_registered( 'PATCH', '/iarf-lms/v1/courses/63/covers' );
$start_route = $find_registered( 'POST', '/iarf-lms/v1/courses/63/covers/uploads' );
$complete_route = $find_registered( 'POST', '/iarf-lms/v1/courses/63/covers/uploads/complete' );
$publication_request_route = $find_registered( 'POST', '/iarf-lms/v1/courses/63/publication-requests' );
$publication_preview_route = $find_registered( 'GET', '/iarf-lms/v1/courses/63/publication-preview' );
$cover_schema_route = $find_registered( 'GET', '/iarf-lms/v1/courses/63/covers/schema' );
$syllabus_schema_route = $find_registered( 'GET', '/iarf-lms/v1/courses/63/syllabus/schema' );
$create_route = $find_registered( 'POST', '/iarf-lms/v1/courses/63/syllabus/items' );
$assert( ( $update_route['args']['expected_revision']['required'] ?? false ) === true, 'Course cover update schema must require the target revision.' );
$assert( ( $start_route['args']['idempotency_key']['required'] ?? false ) === true, 'Upload start schema must require the caller idempotency key.' );
$assert( array_key_exists( 'expected_revision', $start_route['args'] ), 'Upload start schema must carry the target revision when the selected target mutates the draft.' );
$assert( ( $complete_route['args']['upload_id']['required'] ?? false ) === true, 'Upload completion must be keyed by the staged upload_id.' );
$assert( ( $publication_request_route['args']['notification_policy']['type'] ?? null ) === 'object', 'Publication request route schema is missing notification_policy.' );
$assert( ( $publication_preview_route['args']['notification_policy']['type'] ?? null ) === 'object', 'Publication preview route schema is missing notification_policy.' );
$assert( in_array( 'create_item', $syllabus_schema_route['args']['operation']['enum'] ?? [], true ), 'Syllabus focused schema must advertise create_item.' );
$assert( ( $create_route['args']['dry_run']['type'] ?? null ) === 'boolean' && ( $create_route['args']['expected_revision']['required'] ?? false ) === true, 'Syllabus create route must register dry_run and a required course revision.' );

$full_update_schema = IARF_LMS_Course_Cover_Controller::schema_document( 'update' );
$start_schema = IARF_LMS_Cover_Upload_Controller::start_schema();
$complete_schema = IARF_LMS_Cover_Upload_Controller::complete_schema();
$publication_schema = IARF_LMS_API_Controller::publication_request_schema();
$syllabus_create_schema = IARF_LMS_Syllabus_Contract::create_schema_document();
$assert( in_array( 'expected_revision', $full_update_schema['required'] ?? [], true ), 'Pure cover update schema must retain its revision guard.' );
$assert( in_array( 'idempotency_key', $start_schema['required'] ?? [], true ), 'Pure upload-start schema must retain its caller key.' );
$assert( in_array( 'upload_id', $complete_schema['required'] ?? [], true ), 'Pure upload-completion schema must retain upload_id.' );
$assert( isset( $publication_schema['properties']['notification_policy'] ), 'Pure publication schema must expose notification_policy.' );
$assert( ( $syllabus_create_schema['expected_revision']['required'] ?? false ) === true, 'Pure syllabus create schema must require expected_revision.' );

$server_path_check = new ReflectionMethod( IARF_MCP_Server::class, 'is_allowed_path' );
$server_path_check->setAccessible( true );
$assert( $server_path_check->invoke( null, '/iarf-lms/v1/courses/63/covers/uploads', 'lms_cover_upload' ), 'MCP must permit upload-ticket creation with its dedicated capability.' );
$assert( $server_path_check->invoke( null, '/iarf-lms/v1/courses/63/covers/uploads/complete', 'lms_cover_upload' ), 'MCP must permit ticket completion with its dedicated capability.' );
$assert( ! $server_path_check->invoke( null, '/iarf-lms/v1/courses/63/covers/uploads/' . str_repeat( 'a', 64 ) . '/bytes', 'lms_cover_upload' ), 'MCP must keep the raw-byte receiver outside generic route dispatch.' );

fwrite( STDOUT, "PASS: LMS cover route wiring ({$assertion_count} assertions)\n" );
